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
use App\Modules\Tickets\Mail\TicketsIssuedMail;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\TicketEmailDelivery;
use App\Modules\Tickets\Services\TicketPdfFiles;
use App\Support\Qr\QrPng;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Part\DataPart;
use Tests\Support\PdfReader;
use Tests\Support\QrImageReader;
use Tests\TestCase;

/**
 * Task 10 (OD-004 / A2): ticket email at issuance. Mail must never lose a ticket.
 */
final class TicketEmailDeliveryTest extends TestCase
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

    public function test_paid_order_sends_one_email_to_the_owner_with_every_ticket_and_a_qr_matching_the_account_page(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['email' => 'owner@example.test']);
        $order = $this->pendingOrder($owner, ['General' => 2, 'VIP' => 1]);

        $this->assertSame('paid', $this->pay($order));

        Mail::assertSentCount(1);
        Mail::assertSent(TicketsIssuedMail::class, fn (TicketsIssuedMail $m) => $m->hasTo('owner@example.test'));
        /** @var TicketsIssuedMail $mail */
        $mail = Mail::sent(TicketsIssuedMail::class)->first();
        $this->assertCount(1, $mail->to, 'exactly one recipient');
        $this->assertSame([], $mail->cc);
        $this->assertSame([], $mail->bcc);

        $tickets = Ticket::query()->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('sequence')->get();
        $this->assertCount(3, $tickets);
        $this->assertSame($tickets->pluck('public_code')->all(), $mail->ticketCodes());

        $html = $mail->render();
        $credentials = [];
        foreach ($tickets as $i => $t) {
            $accountValue = $this->accountPageCredential($owner, $t->public_code);
            $credentials[] = $accountValue;
            $entry = $mail->tickets[$i];
            $this->assertSame($t->public_code, $entry['code']);
            $this->assertSame($accountValue, QrImageReader::decode($entry['qr_png']), 'email QR decodes to the account page credential');
            $this->assertSame(QrPng::render($accountValue), $entry['qr_png']);
            $this->assertStringContainsString($t->public_code, $html);
            $this->assertSame(Ticket::EMAIL_SENT, $t->email_status);
            $this->assertNotNull($t->email_sent_at);
        }
        $this->assertStringContainsString('Delivery Test Night', $html);
        $this->assertStringContainsString('Asia/Dhaka', $html);
        $this->assertStringContainsString('General', $html);
        $this->assertStringContainsString('VIP', $html);

        // Brief J: no URL at all in the email (no verify-to-download link), so none can carry a credential or an
        // internal ticket id. The tickets are the attached PDFs.
        preg_match_all('/(?:href|src)\s*=\s*"([^"]*)"/i', $html, $m);
        $urls = array_filter($m[1], fn ($u) => ! str_starts_with($u, 'data:') && ! str_starts_with($u, 'cid:'));
        $this->assertSame([], array_values($urls));
        $this->assertCount(3, $mail->ticketPdfs);
        foreach ($urls as $url) {
            foreach ($credentials as $c) {
                $this->assertStringNotContainsString($c, $url);
            }
            foreach ($tickets as $t) {
                $this->assertStringNotContainsString($t->id, $url);
            }
        }
        foreach ($credentials as $c) {
            $this->assertStringNotContainsString($c, $html, 'the credential is only inside the QR image, never as text');
        }

        $this->assertNoCredentialLeak($credentials);
    }

    /** Brief J: the real message attaches one PDF per ticket; each one's QR is that ticket's account credential. */
    public function test_the_sent_mime_message_attaches_one_pdf_per_ticket(): void
    {
        config(['mail.default' => 'array']);
        config(['mail.from.address' => 'noreply@tickabo.test']);
        $owner = User::factory()->create(['email' => 'mime@example.test']);
        $order = $this->pendingOrder($owner, ['General' => 2]);
        $this->assertSame('paid', $this->pay($order));

        $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $this->assertSame(['mime@example.test'], array_map(fn ($a) => $a->getAddress(), $email->getTo()));

        $this->assertSame([], array_values(array_filter($email->getAttachments(), fn (DataPart $p) => $p->getDisposition() === 'inline')), 'no inline QR: the PDFs carry it');
        $pdfs = array_values(array_filter($email->getAttachments(), fn (DataPart $p) => $p->getMediaSubtype() === 'pdf'));
        $this->assertCount(2, $pdfs);
        $tickets = Ticket::query()->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('sequence')->get();
        $decoded = [];
        foreach ($pdfs as $i => $part) {
            $this->assertSame('attachment', $part->getDisposition());
            $this->assertSame(TicketPdfFiles::filename($tickets[$i]->public_code), $part->getFilename());
            $pages = (new PdfReader($part->getBody()))->pages();
            $this->assertCount(1, $pages);
            $decoded[] = QrImageReader::decode(PdfReader::imageAsPng($pages[0]['images'][0]));
        }
        $expected = $tickets->map(fn (Ticket $t) => $this->accountPageCredential($owner, $t->public_code))->all();
        $this->assertSame($expected, $decoded);
        $this->assertNoCredentialLeak($expected);
    }

    /** Phase 4: the HTML email sits in the shared mail layout; its content is what Task 10 sent. */
    public function test_html_email_uses_the_shared_tickabo_layout_and_keeps_its_content(): void
    {
        config([
            'mail.default' => 'array', 'mail.from.address' => 'noreply@tickabo.test',
            'app.url' => 'https://tickabo.test', 'tickabo.tickets.account_url' => null,
        ]);
        $owner = User::factory()->create(['email' => 'themed@example.test']);
        $order = $this->pendingOrder($owner, ['General' => 2]);
        $this->assertSame('paid', $this->pay($order));

        $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $html = (string) $email->getHtmlBody();
        $codes = Ticket::query()->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('sequence')->pluck('public_code')->all();
        $this->assertCount(2, $codes);

        // Shared chrome: text wordmark above the content, one footer line below it.
        $this->assertStringStartsWith('<!DOCTYPE html>', $html);
        $this->assertSame(1, preg_match('#<td[^>]*>Tickabo</td>#', $html, $header, PREG_OFFSET_CAPTURE), 'plain-text Tickabo wordmark header');
        $this->assertSame(1, substr_count($html, 'Tickabo — tickabo.replypilotai.shop'), 'footer line, once');
        $intro = 'Your tickets for <strong>Delivery Test Night</strong> are confirmed. Order '.$order->public_code.'.</p>';
        $this->assertStringContainsString($intro, $html);
        $this->assertLessThan(strpos($html, $intro), $header[0][1], 'header comes before the content');
        $this->assertGreaterThan(strpos($html, 'Your tickets are also under My tickets in your Tickabo account.</p>'), strpos($html, 'Tickabo — tickabo.replypilotai.shop'), 'footer comes after the content');

        // Brief J content: a short confirmation, the event once, one summary line per ticket, the PDFs attached.
        // No QR image and no link: nothing has to be opened or verified to get the tickets.
        $this->assertStringContainsString('<title>Your tickets</title>', $html);
        $this->assertStringContainsString('<meta name="referrer" content="no-referrer">', $html);
        $this->assertStringContainsString('<p>Each ticket is attached as its own PDF. Print it or keep it on your phone, and show the QR code at the gate.</p>', $html);
        $this->assertStringContainsString("<p>Each QR admits one person, once. Don't share it: whoever scans first gets in.</p>", $html);
        $this->assertSame(1, substr_count($html, '<p style="margin:0 0 4px 0;font-size:17px;"><strong>Delivery Test Night</strong></p>'));
        $this->assertSame(1, substr_count($html, '<p style="margin:0;">Bashundhara Hall</p>'));
        $this->assertSame(0, substr_count($html, '<img '));
        $this->assertSame(0, substr_count($html, '<a '));
        $this->assertStringNotContainsString('View this ticket in your account', $html);
        $urls = [];
        foreach ($codes as $code) {
            $this->assertStringContainsString('<p style="margin:8px 0 0 0;">Ticket '.$code.' · General</p>', $html);
        }

        $this->assertNoRemoteContent($html, $urls);

        // The text part does not use the layout.
        $text = (string) $email->getTextBody();
        $this->assertStringStartsWith('Your tickets for Delivery Test Night are confirmed. Order '.$order->public_code.'.', $text);
        $this->assertStringNotContainsString('tickabo.replypilotai.shop', $text);
        $this->assertStringNotContainsString('<', $text);
    }

    public function test_mail_transport_failure_never_fails_the_order_and_marks_tickets_failed(): void
    {
        $this->useBrokenMailer();
        $owner = User::factory()->create(['email' => 'unlucky.buyer@example.test']);
        $order = $this->pendingOrder($owner, ['General' => 2]);

        $outcome = $this->pay($order); // must not throw

        $this->assertSame('paid', $outcome);
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $tickets = Ticket::query()->where('order_id', $order->id)->get();
        $this->assertCount(2, $tickets);
        $credentials = [];
        foreach ($tickets as $t) {
            $this->assertSame(Ticket::STATUS_ISSUED, $t->status);
            $this->assertSame(Ticket::EMAIL_FAILED, $t->email_status);
            $this->assertNull($t->email_sent_at);
            $credentials[] = $this->accountPageCredential($owner, $t->public_code); // still on the account page
        }
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => Order::STATUS_PAID]);

        $failureLogs = array_filter($this->logs, fn ($l) => str_contains($l, 'Ticket email could not be sent'));
        $this->assertCount(1, $failureLogs);
        foreach ($this->logs as $line) {
            $this->assertStringNotContainsString('unlucky.buyer@example.test', $line, 'recipient address is scrubbed from our log line');
        }
        $this->assertNoCredentialLeak($credentials);
    }

    public function test_complimentary_order_with_failing_mail_is_still_paid_and_issued(): void
    {
        $this->useBrokenMailer();
        $owner = User::factory()->create();
        $type = $this->ticketType($this->event(), 'Guest list', 0);

        $order = app(OrderService::class)->create($owner, [$type->id => 1]); // must not throw

        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $ticket = Ticket::query()->where('order_id', $order->id)->sole();
        $this->assertSame(Ticket::EMAIL_FAILED, $ticket->email_status);
        $this->assertNoCredentialLeak([$this->accountPageCredential($owner, $ticket->public_code)]);
    }

    public function test_resend_after_failure_sends_once_and_never_again_for_sent_tickets(): void
    {
        $this->useBrokenMailer();
        $owner = User::factory()->create(['email' => 'retry@example.test']);
        $order = $this->pendingOrder($owner, ['General' => 2]);
        $this->assertSame('paid', $this->pay($order));
        $this->assertSame(2, Ticket::query()->where('order_id', $order->id)->where('email_status', Ticket::EMAIL_FAILED)->count());

        Mail::fake(); // mail works again
        $this->artisan('tickabo:resend-ticket-email', ['order' => $order->public_code])
            ->expectsOutput("{$order->public_code}: sent")->assertSuccessful();
        Mail::assertSentCount(1);
        Mail::assertSent(TicketsIssuedMail::class, fn (TicketsIssuedMail $m) => $m->hasTo('retry@example.test') && count($m->ticketCodes()) === 2);
        $this->assertSame(2, Ticket::query()->where('order_id', $order->id)->where('email_status', Ticket::EMAIL_SENT)->count());

        // Second resend, a sweep, and a duplicate trigger all find nothing to send.
        $this->artisan('tickabo:resend-ticket-email', ['order' => $order->public_code])
            ->expectsOutput("{$order->public_code}: nothing_to_send")->assertSuccessful();
        $this->artisan('tickabo:resend-ticket-email', ['--all-failed' => true])->assertSuccessful();
        $this->assertSame(TicketEmailDelivery::NOTHING_TO_SEND, app(TicketEmailDelivery::class)->deliver($order->id, 'issuance'));
        Mail::assertSentCount(1);

        $credentials = Ticket::query()->where('order_id', $order->id)->get()
            ->map(fn (Ticket $t) => $this->accountPageCredential($owner, $t->public_code))->all();
        $this->assertNoCredentialLeak($credentials);
    }

    public function test_sweep_resends_failed_orders_and_duplicate_payment_callback_sends_nothing(): void
    {
        $this->useBrokenMailer();
        $a = $this->pendingOrder(User::factory()->create(), ['General' => 1]);
        $b = $this->pendingOrder(User::factory()->create(), ['General' => 1]);
        $this->pay($a);
        $this->pay($b);

        Mail::fake();
        $this->artisan('tickabo:resend-ticket-email', ['--all-failed' => true])
            ->expectsOutput('Done. sent=2')->assertSuccessful();
        Mail::assertSentCount(2);

        $this->assertSame('duplicate', $this->pay($a)); // replayed provider callback
        Mail::assertSentCount(2);
    }

    public function test_resend_is_rate_limited_per_order(): void
    {
        config(['tickabo.tickets.email_resend_per_hour' => 2]);
        $this->useBrokenMailer();
        $order = $this->pendingOrder(User::factory()->create(), ['General' => 1]);
        $this->pay($order);
        $delivery = app(TicketEmailDelivery::class);

        $this->assertSame(TicketEmailDelivery::FAILED, $delivery->resend($order));
        $this->assertSame(TicketEmailDelivery::FAILED, $delivery->resend($order));
        $this->assertSame(TicketEmailDelivery::RATE_LIMITED, $delivery->resend($order));
        $this->artisan('tickabo:resend-ticket-email', ['order' => $order->public_code])
            ->expectsOutput("{$order->public_code}: rate_limited")->assertFailed();
    }

    public function test_each_email_goes_only_to_its_own_order_owner(): void
    {
        Mail::fake();
        $alice = User::factory()->create(['email' => 'alice@example.test']);
        $bob = User::factory()->create(['email' => 'bob@example.test']);
        $event = $this->event();
        $aliceOrder = $this->pendingOrder($alice, ['General' => 2], $event);
        $bobOrder = $this->pendingOrder($bob, ['General' => 1], $event);
        $this->pay($bobOrder);
        $this->pay($aliceOrder);

        Mail::assertSentCount(2);
        foreach ([[$alice, $aliceOrder, $bob], [$bob, $bobOrder, $alice]] as [$owner, $order, $other]) {
            $codes = Ticket::query()->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('sequence')->pluck('public_code')->all();
            $mails = Mail::sent(TicketsIssuedMail::class, fn (TicketsIssuedMail $m) => $m->orderCode === $order->public_code);
            $this->assertCount(1, $mails);
            $mail = $mails->first();
            $this->assertTrue($mail->hasTo($owner->email));
            $this->assertFalse($mail->hasTo($other->email));
            $this->assertCount(1, $mail->to);
            $this->assertSame($codes, $mail->ticketCodes());
        }

        // An operator resend of Alice's order can only ever reach Alice.
        Ticket::query()->where('order_id', $aliceOrder->id)->update(['email_status' => Ticket::EMAIL_FAILED]);
        $this->artisan('tickabo:resend-ticket-email', ['order' => $aliceOrder->public_code])->assertSuccessful();
        Mail::assertSentCount(3);
        $last = Mail::sent(TicketsIssuedMail::class)->last();
        $this->assertTrue($last->hasTo('alice@example.test'));
        $this->assertFalse($last->hasTo('bob@example.test'));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Phase 4: nothing in the HTML loads from the network. No stylesheet, <style>, script, CSS url() or
     * background image; every <img> is an inline cid: part; the only http(s) URLs are $allowedUrls.
     *
     * @param  list<string>  $allowedUrls
     */
    private function assertNoRemoteContent(string $html, array $allowedUrls): void
    {
        foreach (['<link', '<style', '<script', '<iframe', 'url(', '@import', ' background="', 'srcset'] as $needle) {
            $this->assertFalse(stripos($html, $needle), "email HTML must not contain {$needle}");
        }
        preg_match_all('/<img\b[^>]*>/i', $html, $imgs);
        foreach ($imgs[0] as $img) {
            $this->assertMatchesRegularExpression('/\ssrc="cid:[^"]+"/', $img, 'every image is an inline cid: part');
            $this->assertDoesNotMatchRegularExpression('#https?:|src\s*=\s*["\']?\s*//#i', $img, 'no remote image');
        }
        preg_match_all('#https?://[^\s"\'<>]+#i', $html, $found);
        $allowed = array_map(fn (string $u) => e($u), $allowedUrls);
        // Brief J: the ticket email has no link at all any more, so an empty list is the expected case.
        foreach ($found[0] as $url) {
            $this->assertContains($url, $allowed, 'only the links the email already had');
        }
    }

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

    /** Makes the default mailer throw on every send, the way an unreachable SMTP server does. */
    private function useBrokenMailer(): void
    {
        Mail::extend('tickabo-broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                $to = $message->getEnvelope()->getRecipients()[0]->getAddress();
                throw new TransportException("Expected response code \"250\" but got \"550\": mailbox <{$to}> unavailable.");
            }

            public function __toString(): string
            {
                return 'tickabo-broken://';
            }
        });
        config(['mail.mailers.broken' => ['transport' => 'tickabo-broken'], 'mail.default' => 'broken']);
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
