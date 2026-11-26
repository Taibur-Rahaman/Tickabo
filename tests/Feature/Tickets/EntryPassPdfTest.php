<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\SimulatedPaymentGateway;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\PaymentService;
use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\EntryPassPdfRenderer;
use App\Support\Qr\QrPng;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Tests\Support\PdfReader;
use Tests\Support\QrImageReader;
use Tests\TestCase;

/**
 * Task 19 (OD-004 / A2): PDF entry pass. One PDF per order, one page per ticket, the same QR as the account
 * page and the email; downloadable by the order owner only and attached to the ticket email. A PDF failure
 * never blocks issuance or the email.
 */
final class EntryPassPdfTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> every log line written during the test, message + JSON context */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['events']->listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logs[] = $e->message.' '.json_encode($e->context);
        });
    }

    public function test_order_with_three_tickets_downloads_as_three_pages_each_with_its_code_and_the_account_page_qr(): void
    {
        $owner = User::factory()->create(['name' => 'Rahim Uddin']);
        $order = $this->pendingOrder($owner, ['General' => 2, 'VIP' => 1]);
        $this->assertSame('paid', $this->pay($order));
        $tickets = $this->orderTickets($order);
        $this->assertCount(3, $tickets);

        Sanctum::actingAs($owner);
        $response = $this->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk();
        $this->assertStringStartsWith('application/pdf', (string) $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="'.EntryPass::filename($order->public_code).'"', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $pdf = $response->getContent();

        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(3, $pages, 'exactly one page per ticket');
        $credentials = [];
        foreach ($tickets as $i => $ticket) {
            $text = $pages[$i]['text'];
            $this->assertStringContainsString($ticket->public_code, $text);
            foreach ($tickets as $other) {
                if ($other->id !== $ticket->id) {
                    $this->assertStringNotContainsString($other->public_code, $text, 'each page shows only its own ticket');
                }
            }
            $this->assertStringContainsString(($i + 1).' of 3', $text);
            $this->assertStringContainsString($order->public_code, $text);
            $this->assertStringContainsString('Delivery Test Night', $text);
            $this->assertStringContainsString('Bashundhara Hall', $text);
            $this->assertStringContainsString('Asia/Dhaka', $text);
            $this->assertStringContainsString($i < 2 ? 'General' : 'VIP', $text);
            $this->assertStringContainsString('Rahim Uddin', $text);
            $this->assertStringContainsString('Entry is subject to', $text, 'generic terms line: the event carries no terms');
            $this->assertStringNotContainsString('Phone', $text, 'no phone on the account, so no phone line');
            $this->assertStringNotContainsString('Gate', $text, 'no gate assigned, so no gate line');

            $this->assertCount(1, $pages[$i]['images'], 'one QR per page');
            $png = PdfReader::imageAsPng($pages[$i]['images'][0]);
            $accountValue = $this->accountPageCredential($owner, $ticket->public_code);
            $this->assertSame($accountValue, QrImageReader::decode($png), 'PDF QR decodes to the account page credential');
            $this->assertSame(QrPng::render($accountValue), $png, 'same QR image as the email');
            $this->assertStringNotContainsString($accountValue, $text, 'the credential is only inside the QR image');
            $credentials[] = $accountValue;
        }

        $this->assertNoCredentialLeak($credentials);
    }

    public function test_download_is_owner_only_404_for_another_customer_and_401_for_a_guest(): void
    {
        $owner = User::factory()->create();
        $order = $this->pendingOrder($owner, ['General' => 1]);
        $this->assertSame('paid', $this->pay($order));
        $url = '/api/orders/'.$order->public_code.'/tickets.pdf';

        $this->getJson($url)->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson($url)->assertNotFound();
        $this->getJson('/api/orders/OR-NOTAREAL1/tickets.pdf')->assertNotFound();
        $this->getJson('/api/orders/not-a-code/tickets.pdf')->assertNotFound();

        // The owner of an order with nothing usable (still unpaid) gets a clear 422, not an empty PDF.
        $unpaid = $this->pendingOrder($owner, ['General' => 1]);
        Sanctum::actingAs($owner);
        $this->getJson('/api/orders/'.$unpaid->public_code.'/tickets.pdf')->assertStatus(422);
        $this->get($url)->assertOk();

        $ticket = Ticket::query()->where('order_id', $order->id)->sole();
        $this->assertNoCredentialLeak([$this->accountPageCredential($owner, $ticket->public_code)]);
    }

    public function test_ticket_email_carries_exactly_one_pdf_attachment_with_every_ticket_identical_to_the_download(): void
    {
        $this->useArrayMailer();
        $owner = User::factory()->create(['email' => 'pdf@example.test']);
        $order = $this->pendingOrder($owner, ['General' => 2, 'VIP' => 1]);
        $this->assertSame('paid', $this->pay($order));

        $email = $this->onlySentEmail();
        $this->assertSame(['pdf@example.test'], array_map(fn ($a) => $a->getAddress(), $email->getTo()));
        $attached = $this->pdfAttachments($email);
        $this->assertCount(1, $attached, 'exactly one PDF attachment');
        $this->assertSame(EntryPass::filename($order->public_code), $attached[0]->getFilename());
        $this->assertCount(3, $this->inlineQrs($email), 'the inline QR images are still there');
        $pdf = $attached[0]->getBody();

        $tickets = $this->orderTickets($order);
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(3, $pages);
        $credentials = [];
        foreach ($tickets as $i => $ticket) {
            $accountValue = $this->accountPageCredential($owner, $ticket->public_code);
            $credentials[] = $accountValue;
            $this->assertStringContainsString($ticket->public_code, $pages[$i]['text']);
            $this->assertSame($accountValue, QrImageReader::decode(PdfReader::imageAsPng($pages[$i]['images'][0])));
        }
        $this->assertSame(Ticket::EMAIL_SENT, $tickets[0]->email_status);

        Sanctum::actingAs($owner);
        $this->assertSame($pdf, $this->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent(),
            'the attachment is the same PDF as the download');

        $this->assertNoCredentialLeak($credentials);
    }

    public function test_pdf_failure_never_blocks_payment_issuance_or_the_email(): void
    {
        $this->useArrayMailer();
        $this->useFailingRenderer();
        $owner = User::factory()->create();
        $order = $this->pendingOrder($owner, ['General' => 2]);

        $this->assertSame('paid', $this->pay($order)); // must not throw

        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $tickets = $this->orderTickets($order);
        $this->assertCount(2, $tickets);
        $email = $this->onlySentEmail();
        $this->assertCount(0, $this->pdfAttachments($email), 'email sent without the attachment');
        $this->assertCount(2, $this->inlineQrs($email));
        $credentials = [];
        foreach ($tickets as $t) {
            $this->assertSame(Ticket::STATUS_ISSUED, $t->status);
            $this->assertSame(Ticket::EMAIL_SENT, $t->email_status);
            $credentials[] = $this->accountPageCredential($owner, $t->public_code); // still on the account page
        }
        $failures = array_values(array_filter($this->logs, fn ($l) => str_contains($l, 'Ticket PDF could not be generated')));
        $this->assertCount(1, $failures);
        $this->assertStringContainsString($order->public_code, $failures[0]);
        $this->assertStringContainsString('[redacted]', $failures[0], 'credential-shaped text in the error is scrubbed');
        $this->assertSame([], array_filter($this->logs, fn ($l) => str_contains($l, 'Ticket email could not be sent')));

        $this->assertNoCredentialLeak($credentials);
    }

    public function test_pdf_failure_on_a_complimentary_order_still_pays_issues_and_emails(): void
    {
        $this->useArrayMailer();
        $this->useFailingRenderer();
        $owner = User::factory()->create();
        $type = $this->ticketType($this->event(), 'Guest list', 0);

        $order = app(OrderService::class)->create($owner, [$type->id => 1]); // must not throw

        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $ticket = Ticket::query()->where('order_id', $order->id)->sole();
        $this->assertSame(Ticket::EMAIL_SENT, $ticket->email_status);
        $this->assertCount(0, $this->pdfAttachments($this->onlySentEmail()));
        $this->assertNoCredentialLeak([$this->accountPageCredential($owner, $ticket->public_code)]);
    }

    // ---------------------------------------------------------------- helpers (Task 19)

    /** @return list<Ticket> in page order */
    private function orderTickets(Order $order): array
    {
        return Ticket::query()->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('sequence')->get()->all();
    }

    private function useArrayMailer(): void
    {
        config(['mail.default' => 'array', 'mail.from.address' => 'noreply@tickabo.test']);
    }

    /** Every render throws, with a credential-shaped string in the message to prove the log scrubbing. */
    private function useFailingRenderer(): void
    {
        $this->app->instance(EntryPassPdfRenderer::class, new class extends EntryPassPdfRenderer
        {
            public function render(EntryPass $pass): string
            {
                throw new RuntimeException('PDF engine failed near '.str_repeat('Ab3_-', 9));
            }
        });
    }

    private function onlySentEmail(): Email
    {
        $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        return $messages->first()->getOriginalMessage();
    }

    /** @return list<DataPart> */
    private function pdfAttachments(Email $email): array
    {
        return array_values(array_filter($email->getAttachments(),
            fn (DataPart $p) => $p->getDisposition() === 'attachment' && $p->getMediaType().'/'.$p->getMediaSubtype() === 'application/pdf'));
    }

    /** @return list<DataPart> */
    private function inlineQrs(Email $email): array
    {
        return array_values(array_filter($email->getAttachments(), fn (DataPart $p) => $p->getDisposition() === 'inline'));
    }

    // ---------------------------------------------------------------- helpers (same as TicketEmailDeliveryTest)

    /** The `qr.value` the account page (GET /api/tickets/{code}) shows the owner. */
    private function accountPageCredential(User $owner, string $code): string
    {
        Sanctum::actingAs($owner);
        $value = $this->getJson('/api/tickets/'.$code)->assertOk()->json('data.qr.value');
        $this->assertIsString($value);

        return $value;
    }

    /** Raw credentials must appear in no log line and nowhere in the database (audit rows included). */
    private function assertNoCredentialLeak(array $credentials): void
    {
        $this->assertNotEmpty($credentials);
        foreach ($this->logs as $line) {
            foreach ($credentials as $c) {
                $this->assertStringNotContainsString($c, $line, 'raw credential found in a log line');
            }
        }
        $driver = DB::getDriverName();
        $database = in_array($driver, ['mysql', 'mariadb'], true) ? DB::connection()->getDatabaseName() : null;
        foreach (Schema::getTables() as $table) {
            // Laravel 12+ lists every schema; scan only this connection's database.
            $schema = $table['schema'] ?? null;
            if (($database !== null && $schema !== null && $schema !== $database)
                || ($driver === 'sqlite' && ($schema !== null && $schema !== 'main' || str_starts_with($table['name'], 'sqlite_')))) {
                continue;
            }
            $rows = json_encode(DB::table($table['name'])->get());
            foreach ($credentials as $c) {
                $this->assertStringNotContainsString($c, (string) $rows, "raw credential found in table {$table['name']}");
            }
        }
    }

    /** Runs a signed simulated "succeeded" callback through the same path as the public webhook. */
    private function pay(Order $order): string
    {
        $gateway = app(PaymentGateway::class);
        $this->assertInstanceOf(SimulatedPaymentGateway::class, $gateway);
        $payment = Payment::query()->where('order_id', $order->id)->latest()->firstOrFail();
        [$payload, $signature] = $gateway->buildCallback($payment->provider_payment_ref, 'succeeded', $payment->amount_minor, $payment->currency);
        $header = 'HTTP_'.str_replace('-', '_', strtoupper(SimulatedPaymentGateway::SIGNATURE_HEADER));
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json', $header => $signature], content: json_encode($payload));

        return app(PaymentService::class)->apply($gateway->verifyCallback($request));
    }

    /** @param  array<string,int>  $lines  ticket type name => quantity */
    private function pendingOrder(User $customer, array $lines, ?Event $event = null): Order
    {
        $event ??= $this->event();
        $byId = [];
        foreach ($lines as $name => $qty) {
            $type = TicketType::query()->where('event_id', $event->id)->where('name', $name)->first()
                ?? $this->ticketType($event, $name, $name === 'VIP' ? 250000 : 50000);
            $byId[$type->id] = $qty;
        }

        return app(OrderService::class)->create($customer, $byId);
    }

    private function ticketType(Event $event, string $name, int $priceMinor): TicketType
    {
        return TicketType::create([
            'event_id' => $event->id, 'name' => $name, 'price_minor' => $priceMinor,
            'is_complimentary' => $priceMinor === 0, 'currency' => 'BDT', 'total_quantity' => 100,
            'max_per_order' => 10, 'status' => TicketType::STATUS_ON_SALE,
        ]);
    }

    /**
     * A published event. PM NOTE: if tests/Support/BuildsTickabo.php has an event/organizer builder, use it
     * here instead; this fallback fills any other required organizer/event columns generically.
     */
    private function event(): Event
    {
        $creator = User::factory()->create();
        $organizerId = $this->insertWithRequiredColumns('organizers', []);
        $event = new Event;
        $event->forceFill($this->requiredColumns('events', [
            'organizer_id' => $organizerId, 'title' => 'Delivery Test Night', 'venue' => 'Bashundhara Hall',
            'timezone' => 'Asia/Dhaka', 'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(10)->addHours(4),
            'status' => Event::STATUS_PUBLISHED, 'created_by' => $creator->id,
        ], ['public_code']))->save();

        return $event;
    }

    private function insertWithRequiredColumns(string $table, array $known): string
    {
        $row = $this->requiredColumns($table, $known);
        DB::table($table)->insert($row);

        return $row['id'];
    }

    /** $known plus a placeholder for every NOT NULL column without a default. */
    private function requiredColumns(string $table, array $known, array $skip = []): array
    {
        $row = $known;
        foreach (Schema::getColumns($table) as $col) {
            $name = $col['name'];
            if (array_key_exists($name, $row) || in_array($name, $skip, true) || $col['nullable'] || $col['default'] !== null || ($col['auto_increment'] ?? false)) {
                continue;
            }
            $type = strtolower((string) $col['type_name']);
            $row[$name] = match (true) {
                $name === 'id' => (string) Str::uuid(),
                in_array($name, ['created_at', 'updated_at'], true) || str_contains($type, 'time') || $type === 'date' => now(),
                str_contains($type, 'int') || str_contains($type, 'bool') || in_array($type, ['decimal', 'numeric', 'float', 'double', 'real'], true) => 0,
                default => 'Test '.Str::random(6),
            };
        }
        $row['id'] ??= (string) Str::uuid();

        return $row;
    }
}
