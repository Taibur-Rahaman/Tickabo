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
use App\Modules\Tickets\EntryPass\EntryPassTicket;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\EntryPassPdfRenderer;
use App\Modules\Tickets\Services\TicketPdfFiles;
use App\Modules\Tickets\Render\TicketPageComposer;
use App\Support\Pdf\BengaliShaper;
use App\Support\Pdf\FontBook;
use App\Support\Pdf\Fonts\HindSiliguriBold;
use App\Support\Pdf\Fonts\HindSiliguriRegular;
use App\Support\Pdf\OpenTypeFont;
use App\Support\Pdf\PdfDocument;
use App\Support\Qr\QrPng;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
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
 *
 * Phase 4: Bengali on the pass is drawn with the embedded Hind Siliguri font and properly shaped (conjuncts,
 * vowel signs, reph).
 *
 * Brief I: the pass is drawn by the single ticket renderer (TicketPageComposer), entirely in embedded
 * faces — the same page the Studio preview and the on-screen ticket show. No ticket text uses Helvetica
 * (F1 / F2) any more, so a ticket's pages do not list it: every font the PDF names is embedded in it.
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
            $this->assertStringContainsString(($i < 2 ? 'GENERAL' : 'VIP').' - ENTRY PASS - '.($i + 1).' of 3', $text, 'the designed title line');
            $this->assertStringContainsString($order->public_code, $text);
            $this->assertStringContainsString('Delivery Test Night', $text);
            $this->assertStringContainsString('Bashundhara Hall', $text);
            $this->assertStringContainsString('Asia/Dhaka', $text);
            $this->assertStringContainsString($i < 2 ? 'GENERAL' : 'VIP', $text);
            $this->assertStringContainsString('Rahim Uddin', $text);
            $this->assertStringContainsString('TICKET ID', $text, 'the detail grid');
            // Brief I: the one canonical field set, in reading order — the Studio preview's own labels.
            $this->assertSame(TicketPageComposer::FIELDS, array_values(array_intersect(explode("\n", $text), TicketPageComposer::FIELDS)));
            $this->assertStringNotContainsString('TICKET HOLDER', $text, 'the holder cell is labelled NAME, as in the preview');
            // The partner line is two runs ("Ticketing Partner: " + bold "Tickabo"), so it is split
            // across two text operators in the page text.
            $this->assertStringContainsString('Ticketing Partner:', $text, 'the partner line');
            $this->assertStringContainsString('Tickabo', $text);
            $this->assertStringContainsString('One ticket admits one person only.', $text, 'standard terms: the event carries no custom terms');
            $this->assertStringNotContainsString('Phone', $text, 'no phone on the account, so no phone line');
            $this->assertStringContainsString('GATE', $text, 'the grid always shows the gate cell');
            $this->assertStringContainsString('—', $text, 'no gate assigned, so the gate cell shows an em dash');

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

    // ---------------------------------------------------------------- Portal QA #10: signed PDF download

    public function test_signed_pdf_link_downloads_for_the_owner_with_no_bearer_token(): void
    {
        $owner = User::factory()->create();
        $order = $this->pendingOrder($owner, ['General' => 1]);
        $this->assertSame('paid', $this->pay($order));

        // The link as the owner's own order list hands it out: signed, expiring, relative.
        Sanctum::actingAs($owner);
        $pdfUrl = $this->getJson('/api/orders')->assertOk()->json('data.0.pdf_url');
        $this->assertNotNull($pdfUrl);
        $this->assertStringContainsString('/api/orders/'.$order->public_code.'/tickets.pdf/signed?expires=', $pdfUrl);
        $this->assertStringContainsString('signature=', $pdfUrl);

        // No bearer token at all on the download itself — a plain anchor click, like /account.
        $this->app['auth']->forgetGuards();
        $this->get($pdfUrl)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="'.EntryPass::filename($order->public_code).'"');
        // And the PDF is the same one the bearer-token download returns.
        Sanctum::actingAs($owner);
        $this->assertSame($this->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent(), $this->get($pdfUrl)->getContent());
    }

    public function test_signed_pdf_link_needs_a_valid_signature_and_never_opens_a_guest_order(): void
    {
        $owner = User::factory()->create();
        $order = $this->pendingOrder($owner, ['General' => 1]);
        $this->assertSame('paid', $this->pay($order));

        // No signature at all.
        $this->get('/api/orders/'.$order->public_code.'/tickets.pdf/signed')->assertForbidden();
        // A signature for another order code does not open this one.
        $other = $this->pendingOrder($owner, ['General' => 1]);
        $wrong = \Illuminate\Support\Facades\URL::temporarySignedRoute('orders.tickets.pdf.signed', now()->addHours(2), ['code' => $other->public_code], absolute: false);
        $this->get(str_replace($other->public_code, $order->public_code, $wrong))->assertForbidden();

        // A guest order answers 404 on the account signed route whatever the signature says.
        $guest = $this->postJson('/api/guest/orders', [
            'items' => [['ticket_type_id' => TicketType::query()->where('event_id', $order->event_id)->where('name', 'General')->firstOrFail()->id, 'quantity' => 1]],
            'buyer' => ['name' => 'Guest Buyer', 'email' => 'guest@example.com', 'phone' => '+880 1712-345678'],
        ])->assertCreated()->json('data');
        $guestUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute('orders.tickets.pdf.signed', now()->addHours(2), ['code' => $guest['public_code']], absolute: false);
        $this->get($guestUrl)->assertNotFound();
    }

    public function test_order_list_carries_no_pdf_url_for_an_unpaid_order(): void
    {
        $owner = User::factory()->create();
        $this->pendingOrder($owner, ['General' => 1]);

        Sanctum::actingAs($owner);
        $this->getJson('/api/orders')->assertOk()->assertJsonPath('data.0.pdf_url', null);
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

    /**
     * Brief J: the email carries each ticket as its OWN PDF (one attachment per ticket). Each file is that
     * ticket's page of the order download, drawn from the same pass: same text, same QR, same "N of M".
     */
    public function test_ticket_email_carries_one_pdf_per_ticket_each_identical_to_its_page_of_the_download(): void
    {
        $this->useArrayMailer();
        $owner = User::factory()->create(['email' => 'pdf@example.test']);
        $order = $this->pendingOrder($owner, ['General' => 2, 'VIP' => 1]);
        $this->assertSame('paid', $this->pay($order));

        $email = $this->onlySentEmail();
        $this->assertSame(['pdf@example.test'], array_map(fn ($a) => $a->getAddress(), $email->getTo()));
        $attached = $this->pdfAttachments($email);
        $tickets = $this->orderTickets($order);
        $this->assertCount(3, $attached, 'one PDF attachment per ticket');
        $this->assertSame(array_map(fn (Ticket $t) => TicketPdfFiles::filename($t->public_code), $tickets),
            array_map(fn ($a) => $a->getFilename(), $attached));
        $this->assertCount(0, $this->inlineQrs($email), 'the QR travels in the PDFs, not inline');

        Sanctum::actingAs($owner);
        $download = (new PdfReader($this->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent()))->pages();
        $credentials = [];
        foreach ($tickets as $i => $ticket) {
            $pages = (new PdfReader($attached[$i]->getBody()))->pages();
            $this->assertCount(1, $pages);
            $accountValue = $this->accountPageCredential($owner, $ticket->public_code);
            $credentials[] = $accountValue;
            $this->assertStringContainsString($ticket->public_code, $pages[0]['text']);
            $this->assertStringContainsString(($i + 1).' of 3', $pages[0]['text']);
            $this->assertSame($download[$i]['text'], $pages[0]['text'], 'the attachment is that ticket\'s page of the download');
            $this->assertSame($accountValue, QrImageReader::decode(PdfReader::imageAsPng($pages[0]['images'][0])));
        }
        $this->assertSame(Ticket::EMAIL_SENT, $tickets[0]->email_status);

        $this->assertNoCredentialLeak($credentials);
    }

    // ---------------------------------------------------------------- OD-039: the five designs

    public function test_stub_theme_renders_the_stub_header_with_a_qr_and_admit_one_but_no_ticket_number_under_it(): void
    {
        $owner = User::factory()->create(['name' => 'Rahim Uddin']);
        $order = $this->pendingOrder($owner, ['General' => 1], $this->event(['ticket_theme' => 'purple-stub']));
        $this->assertSame('paid', $this->pay($order));
        $ticket = $this->orderTickets($order)[0];

        Sanctum::actingAs($owner);
        $pdf = $this->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(1, $pages);
        $this->assertCount(2, $pages[0]['images'], 'the header QR and the terms QR');
        foreach ($pages[0]['images'] as $image) {
            $this->assertSame($this->accountPageCredential($owner, $ticket->public_code),
                QrImageReader::decode(PdfReader::imageAsPng($image)), 'both QRs decode to the account page credential');
        }
        $this->assertStringContainsString('ADMIT ONE', $pages[0]['text']);
        $this->assertStringContainsString('GENERAL - ENTRY PASS - 1 of 1', $pages[0]['text']);
        $this->assertStringContainsString(PdfReader::fill('#1E0A38'), $pages[0]['content'], 'the dark purple page background');

        // Owner rule (Portal QA #7, Brief I): NO ticket number under a QR. The stub does carry the number,
        // as the Studio preview always showed it: running DOWN its own column BESIDE the QR.
        preg_match_all('#q ([0-9.]+) 0 0 ([0-9.]+) ([0-9.]+) ([0-9.]+) cm /Im\d+ Do Q#', $pages[0]['content'], $placed, PREG_SET_ORDER);
        $this->assertCount(2, $placed);
        $numbers = array_values(array_filter($pages[0]['ops'], fn (array $op) => $op['text'] === $ticket->public_code));
        $this->assertCount(2, $numbers, 'the number is printed twice: in the stub and in the TICKET ID cell');
        foreach ($placed as [, $w, $h, $x, $y]) { // PDF coordinates: y is the image's BOTTOM edge, growing upwards
            foreach ($numbers as $op) {
                $under = $op['x'] > $x - 2 && $op['x'] < $x + $w + 2 && $op['y'] < $y && $op['y'] > $y - 60;
                $this->assertFalse($under, 'no ticket number under a QR');
            }
        }
        $stubQr = $placed[0];
        $label = array_values(array_filter($pages[0]['ops'], fn (array $op) => $op['text'] === 'TICKET NO.'))[0] ?? null;
        $down = array_values(array_filter($numbers, fn (array $op) => $op['turned']))[0] ?? null;
        $this->assertNotNull($label, 'the stub labels its number');
        $this->assertNotNull($down, 'the stub number reads down the stub');
        $this->assertTrue($label['turned']);
        $this->assertGreaterThan($stubQr[3] + $stubQr[1], $down['x'], 'the number column is to the right of the stub QR, beside it');
        $this->assertEqualsWithDelta($label['x'], $down['x'], 0.01, 'label and number share one column');
        $this->assertLessThan($label['y'], $down['y'], 'the number follows its label down the column');
        $this->assertNoCredentialLeak([$this->accountPageCredential($owner, $ticket->public_code)]);
    }

    public function test_full_page_theme_has_no_stub_parts_and_a_white_page(): void
    {
        $owner = User::factory()->create();
        $order = $this->pendingOrder($owner, ['General' => 1], $this->event(['ticket_theme' => 'purple-full']));
        $this->assertSame('paid', $this->pay($order));

        Sanctum::actingAs($owner);
        $pdf = $this->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(1, $pages);
        $this->assertCount(1, $pages[0]['images'], 'only the terms QR: a full header has no stub QR');
        $this->assertStringNotContainsString('ADMIT ONE', $pages[0]['text']);
        $this->assertStringNotContainsString('TICKET NO.', $pages[0]['text']);
        $this->assertStringContainsString('1 1 1 rg', $pages[0]['content'], 'the white page background');
    }

    public function test_each_of_the_five_designs_renders_with_its_own_primary(): void
    {
        $themes = [
            'purple-full' => PdfReader::fill('#4C1D95'), // OD-042
            'purple-stub' => PdfReader::fill('#7C3AED'), // OD-042
            'maroon-gold' => PdfReader::fill('#6B0F1A'), // OD-042
            'red-black' => PdfReader::fill('#B91C1C'), // OD-042
            'white-red' => PdfReader::fill('#DC2626'),
        ];
        foreach ($themes as $key => $primaryOp) {
            $owner = User::factory()->create();
            $order = $this->pendingOrder($owner, ['General' => 1], $this->event(['ticket_theme' => $key]));
            $this->assertSame('paid', $this->pay($order));
            Sanctum::actingAs($owner);
            $pdf = $this->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
            $pages = (new PdfReader($pdf))->pages();
            $this->assertCount(1, $pages, $key);
            $this->assertStringContainsString($primaryOp, $pages[0]['content'], $key.' draws its primary');
            $this->assertStringContainsString('GENERAL - ENTRY PASS - 1 of 1', $pages[0]['text'], $key);
            $this->assertStringContainsString('Ticketing Partner:', $pages[0]['text'], $key);
        }
    }

    public function test_event_banner_is_drawn_as_the_header_artwork(): void
    {
        $owner = User::factory()->create();
        $event = $this->event(['ticket_theme' => 'purple-full']);
        $img = imagecreatetruecolor(1200, 500);
        imagefilledrectangle($img, 0, 0, 1200, 500, imagecolorallocate($img, 90, 20, 120));
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);
        $path = 'ticket-banners/'.$event->id.'/'.Str::random(32).'.png';
        Storage::disk('local')->put($path, $bytes);
        $event->forceFill(['ticket_banner_path' => $path])->save();

        $order = $this->pendingOrder($owner, ['General' => 1], $event);
        $this->assertSame('paid', $this->pay($order));
        $ticket = $this->orderTickets($order)[0];

        Sanctum::actingAs($owner);
        $pdf = $this->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(2, $pages[0]['images'], 'the banner and the QR');
        [$banner, $qr] = $pages[0]['images'];
        // H-B1 / G2: the stored default fit is 'image' (fit to image), so the whole
        // artwork is kept — the old always-cover-crop 1200x533 is only the 'page' fit.
        $this->assertSame([1200, 500], [$banner['width'], $banner['height']], 'fit to image keeps the whole artwork');
        $this->assertSame($this->accountPageCredential($owner, $ticket->public_code),
            QrImageReader::decode(PdfReader::imageAsPng($qr)));
        $this->assertStringContainsString('Delivery Test Night', $pages[0]['text'], 'the title is drawn');

        // 'page' fit fills the fixed header slot: the same artwork is cover-cropped to 1200x533.
        // A new order is needed: the first order's snapshot froze fit=image at sale time.
        $event->forceFill(['ticket_theme_colors' => array_merge($event->ticket_theme_colors ?? [], ['fit' => 'page'])])->save();
        $order2 = $this->pendingOrder($owner, ['General' => 1], $event);
        $this->assertSame('paid', $this->pay($order2));
        $pdf2 = $this->get('/api/orders/'.$order2->public_code.'/tickets.pdf')->assertOk()->getContent();
        [$banner2] = (new PdfReader($pdf2))->pages()[0]['images'];
        $this->assertSame([1200, 533], [$banner2['width'], $banner2['height']], 'fit to page fills the header slot');
    }

    public function test_download_contains_no_placeholder_or_sample_text(): void
    {
        $owner = User::factory()->create();
        $order = $this->pendingOrder($owner, ['General' => 1]);
        $this->assertSame('paid', $this->pay($order));

        Sanctum::actingAs($owner);
        $pdf = $this->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        $text = (new PdfReader($pdf))->pages()[0]['text'];
        foreach (['Sample test PDF', 'not a real ticket', 'Modern Event Pass', 'Design version', 'Template:',
            'SAMPLE TICKET', 'NOT VALID FOR ENTRY', 'SAMPLE ONLY'] as $banned) {
            $this->assertStringNotContainsString($banned, $text, 'the placeholder test PDF is not what the download serves');
        }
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
        $this->assertCount(2, $this->inlineQrs($email), 'Brief J fallback: each ticket QR inline, so the email still holds a usable ticket');
        $credentials = [];
        foreach ($tickets as $t) {
            $this->assertSame(Ticket::STATUS_ISSUED, $t->status);
            $this->assertSame(Ticket::EMAIL_SENT, $t->email_status);
            $credentials[] = $this->accountPageCredential($owner, $t->public_code); // still on the account page
        }
        $failures = array_values(array_filter($this->logs, fn ($l) => str_contains($l, 'Ticket PDFs could not be generated')));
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

    // ---------------------------------------------------------------- Phase 4: Bengali

    private const BENGALI_TITLE = 'শিক্ষার্থীদের বৈশাখী কনসার্ট ও লোকসঙ্গীত সন্ধ্যা';

    /**
     * What HarfBuzz 15.0.0 (the shaping engine browsers use) returns for the bundled Hind Siliguri Regular:
     * "glyph id:advance:x offset:y offset" per glyph, in drawing order, font units. Made with uharfbuzz 0.57 on
     * the same font file (script Beng, language bn, left to right, default features, default-ignorable glyphs
     * removed). The shaper must reproduce it exactly.
     */
    private const HARFBUZZ_REGULAR = [
        'শিক্ষার্থীদের' => '54:263:0:0 47:684:0:0 98:1042:0:0 53:263:0:0 35:640:0:0 55:263:0:0 487:0:-261:20 60:287:0:0 36:529:0:0 45:525:0:0',
        'বৈশাখী' => '485:287:0:0 41:525:0:0 47:684:0:0 53:263:0:0 20:626:0:0 55:263:0:0',
        'কনসার্ট' => '19:745:0:0 38:566:0:0 49:579:0:0 53:263:0:0 29:543:0:0 101:0:-201:74',
        'লোকসঙ্গীত' => '484:287:0:0 46:723:0:0 53:263:0:0 19:745:0:0 49:579:0:0 152:688:0:0 55:263:0:0 34:670:0:0',
        'সন্ধ্যা' => '49:579:0:0 216:714:0:0 103:308:0:0 53:263:0:0',
        'বঙ্গবন্ধু' => '41:525:0:0 152:688:0:0 41:525:0:0 216:714:0:0 56:0:-175:-10',
        'আন্তর্জাতিক' => '8:1150:0:0 199:656:0:0 26:831:0:0 101:0:-302:0 53:263:0:0 54:263:0:0 34:670:0:0 19:745:0:0',
        'সম্মেলন' => '49:579:0:0 60:287:0:0 258:829:0:0 46:723:0:0 38:566:0:0',
        'কেন্দ্র' => '484:287:0:0 19:745:0:0 342:787:0:0',
        'বিশ্ববিদ্যালয়' => '54:263:0:0 41:525:0:0 375:684:0:0 54:263:0:0 41:525:0:0 36:529:0:0 103:308:0:0 53:263:0:0 46:723:0:0 69:566:0:0',
        'স্বাধীনতা' => '377:617:0:0 53:263:0:0 37:569:0:0 55:263:0:0 38:566:0:0 34:670:0:0 53:263:0:0',
        'রাষ্ট্রপতি' => '45:525:0:0 53:263:0:0 327:614:0:0 39:574:0:0 54:263:0:0 34:670:0:0',
        'কৃষ্ণচূড়া' => '19:745:0:0 58:0:-218:0 195:828:0:0 24:533:0:0 57:0:-113:-45 67:652:0:0 53:263:0:0',
        'উজ্জ্বল' => '11:652:0:0 381:1207:0:0 46:723:0:0',
        'ব্রাহ্মণবাড়িয়া' => '306:580:0:0 53:263:0:0 263:925:0:0 33:561:0:0 41:525:0:0 53:263:0:0 54:263:0:0 67:652:0:0 69:566:0:0 53:263:0:0',
        'লক্ষ্মীপুর' => '46:723:0:0 264:1166:0:0 55:263:0:0 39:574:0:0 56:0:0:0 45:525:0:0',
        'জ্ঞান' => '99:939:0:0 53:263:0:0 38:566:0:0',
        "র\u{200D}্যাব" => '45:525:0:0 103:308:0:0 53:263:0:0 41:525:0:0',           // ZWJ: ra keeps its shape, ya-phala follows
        'অ্যাপ' => '7:887:0:0 103:308:0:0 53:263:0:0 39:574:0:0',
        'উৎসব' => '11:652:0:0 65:538:0:0 49:579:0:0 41:525:0:0',
        'চাঁদ' => '24:533:0:0 4:0:-271:0 53:263:0:0 36:529:0:0',
        'গুঁড়ি' => '438:724:0:0 4:0:-184:0 54:263:0:0 67:652:0:0',
        'রূপসী' => '45:525:0:0 483:211:0:0 39:574:0:0 49:579:0:0 55:263:0:0',
        'শুরু' => '439:789:0:0 45:525:0:0 482:226:0:0',
        'হৃদয়' => '460:659:0:0 36:529:0:0 69:566:0:0',
        'দুর্গাপূজা' => '36:529:0:0 56:0:13:0 21:573:0:0 101:0:-5:35 53:263:0:0 39:574:0:0 57:0:0:0 26:831:0:0 53:263:0:0',
        'ঈদুল' => '10:653:0:0 36:529:0:0 56:0:13:0 46:723:0:0',
        '৳৫০০' => '86:578:0:0 79:577:0:0 74:574:0:0 74:574:0:0',
        'খ্রিস্টাব্দ' => '54:263:0:0 285:618:0:0 181:639:0:0 53:263:0:0 212:794:0:0',
        "উদ্\u{200C}যাপন" => '11:652:0:0 36:529:0:0 64:0:0:0 44:566:0:0 53:263:0:0 39:574:0:0 38:566:0:0', // ZWNJ: visible hasanta, no conjunct
        'কর্তৃপক্ষ' => '19:745:0:0 34:670:0:0 58:0:-156:-1 101:0:-148:0 39:574:0:0 98:1042:0:0',
        'স্ট্রিট' => '405:878:0:0 29:543:0:0',
        'নির্ঝর' => '54:263:0:0 38:566:0:0 27:780:0:0 101:0:-6:37 45:525:0:0',
        'দৌড়' => '484:287:0:0 36:529:0:0 66:263:0:0 67:652:0:0',
        'পৌষ' => '484:287:0:0 39:574:0:0 486:263:0:0 48:566:0:0',
        'ভিআইপি' => '54:263:0:0 42:644:0:0 8:1150:0:0 9:455:0:0 54:263:0:0 39:574:0:0',
        'গ্যালারি' => '21:573:0:0 103:308:0:0 53:263:0:0 46:723:0:0 53:263:0:0 54:263:0:0 45:525:0:0',
        'ঢাকা।' => '32:543:0:0 53:263:0:0 19:745:0:0 53:263:0:0 1:311:0:0',
        // Not valid Bengali: a sign with nothing to sit on gets a dotted circle (glyph 97), as in a browser.
        'িক' => '54:263:0:0 97:660:0:0 19:745:0:0',
    ];

    /** The same for Hind Siliguri Bold (the event title is drawn bold): same glyph ids, other widths and offsets. */
    private const HARFBUZZ_BOLD = [
        'শিক্ষার্থীদের' => '54:270:0:0 47:677:0:0 98:1081:0:0 53:270:0:0 35:676:0:0 55:270:0:0 487:0:-270:10 60:309:0:0 36:540:0:0 45:540:0:0',
        'বৈশাখী' => '485:309:0:0 41:540:0:0 47:677:0:0 53:270:0:0 20:679:0:0 55:270:0:0',
        'কনসার্ট' => '19:780:0:0 38:589:0:0 49:615:0:0 53:270:0:0 29:565:0:0 101:0:-213:90',
        'লোকসঙ্গীত' => '484:309:0:0 46:760:0:0 53:270:0:0 19:780:0:0 49:615:0:0 152:690:0:0 55:270:0:0 34:665:0:0',
        'সন্ধ্যা' => '49:615:0:0 216:769:0:0 103:281:0:0 53:270:0:0',
        'বঙ্গবন্ধু' => '41:540:0:0 152:690:0:0 41:540:0:0 216:769:0:0 56:0:-205:-48',
        'কৃষ্ণচূড়া' => '19:780:0:0 58:0:-236:0 195:897:0:0 24:535:0:0 57:0:-128:-39 67:678:0:0 53:270:0:0',
        'গুঁড়ি' => '438:752:0:0 4:0:-218:0 54:270:0:0 67:678:0:0',
        'দুর্গাপূজা' => '36:540:0:0 56:0:14:0 21:621:0:0 101:0:-13:41 53:270:0:0 39:628:0:0 57:0:0:0 26:887:0:0 53:270:0:0',
    ];

    /** A 4x4 greyscale PNG as fixed bytes, so the golden PDF below does not depend on the zlib that builds QR images. */
    private const TINY_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAQAAAAECAAAAACMmsGiAAAAE0lEQVR42mNg+A+FQPD/PwgxAABPxAf5DNrrvgAAAABJRU5ErkJggg==';

    public function test_bengali_event_title_and_tier_name_are_drawn_with_the_embedded_font_not_as_question_marks(): void
    {
        $this->useArrayMailer();
        $venue = 'বঙ্গবন্ধু আন্তর্জাতিক সম্মেলন কেন্দ্র, ঢাকা';
        $tier = 'ভিআইপি গ্যালারি';
        $owner = User::factory()->create(['name' => 'রহিম উদ্দিন']);
        $order = $this->pendingOrder($owner, [$tier => 2], $this->event(['title' => self::BENGALI_TITLE, 'venue' => $venue]));
        $this->assertSame('paid', $this->pay($order));
        $tickets = $this->orderTickets($order);

        Sanctum::actingAs($owner);
        $pdf = $this->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        // Brief J: the email attaches each ticket's own PDF; it is that ticket's page of the download.
        $attached = $this->pdfAttachments($this->onlySentEmail());
        $this->assertCount(2, $attached);
        $downloadPages = (new PdfReader($pdf))->pages();
        foreach ($attached as $i => $part) {
            $this->assertSame($downloadPages[$i]['text'], (new PdfReader($part->getBody()))->pages()[0]['text'], 'the emailed PDF is that ticket\'s page of the download');
        }

        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(2, $pages);
        foreach ($pages as $i => $page) {
            // The Bengali strings are on the page, whole and in reading order...
            $shown = implode('', array_column($page['ops'], 'text'));
            foreach ([self::BENGALI_TITLE, $venue, $tier, 'রহিম উদ্দিন', $tickets[$i]->public_code, 'Asia/Dhaka'] as $expected) {
                $this->assertStringContainsString($expected, $shown);
            }
            // ...and not one of their characters became '?': every Bengali character is drawn with Hind
            // Siliguri (F3 / F4), every other one with a Latin ticket face — nothing goes through Helvetica.
            $this->assertStringNotContainsString('?', $page['text']);
            foreach ($page['ops'] as $op) {
                $this->assertNotContains($op['font'], ['F1', 'F2'], 'no ticket text in Helvetica: "'.$op['text'].'"');
                $this->assertNotSame([], $op['glyphs'], 'every line is drawn by glyph id in an embedded face');
                $this->assertNotContains(0, $op['glyphs'], 'no missing-glyph box in "'.$op['text'].'"');
                $this->assertSame((bool) preg_match('/[\x{0980}-\x{09FF}]/u', $op['text']), in_array($op['font'], ['F3', 'F4'], true), 'Bengali, and only Bengali, is in Hind Siliguri: "'.$op['text'].'"');
            }
            $bengali = array_values(array_filter($page['ops'], fn (array $op) => in_array($op['font'], ['F3', 'F4'], true)));
            $this->assertNotEmpty($bengali);
            // The title is bold, like an English title, and so are the tier in the class pill ("<TIER> -
            // ENTRY PASS - N of M"), the bold grid values (the holder's name, the price's taka sign) and the
            // title again in the footer strip; the venue under the date is regular.
            $bold = array_column(array_filter($bengali, fn (array $op) => $op['font'] === 'F4'), 'text');
            $this->assertSame([...explode(' ', self::BENGALI_TITLE), 'ভিআইপি', 'গ্যালারি', 'রহিম', 'উদ্দিন', '৳', ...explode(' ', self::BENGALI_TITLE)], array_values($bold));
            $this->assertContains('বঙ্গবন্ধু', array_column(array_filter($bengali, fn (array $op) => $op['font'] === 'F3'), 'text'));

            // The two fonts are Hind Siliguri, embedded in the file as TrueType: nothing has to be installed.
            foreach (['F3' => 'HindSiliguri-Regular', 'F4' => 'HindSiliguri-Bold'] as $resource => $name) {
                $font = $page['fonts'][$resource];
                $this->assertMatchesRegularExpression('/^[A-Z]{6}\+'.$name.'$/', $font['name']);
                $this->assertSame('Type0/CIDFontType2', $font['type']);
                $this->assertStringStartsWith("\x00\x01\x00\x00", (string) $font['program']);
                $this->assertLessThan(20000, strlen((string) $font['program']), 'only the glyphs in use are embedded');
            }
            $this->assertArrayNotHasKey('F1', $page['fonts'], 'Helvetica is not used, so the page does not name it');
            $this->assertArrayNotHasKey('F2', $page['fonts']);

            // Nothing else about the page changed: one QR, and it is still the account page credential.
            $this->assertCount(1, $page['images']);
            $this->assertSame($this->accountPageCredential($owner, $tickets[$i]->public_code),
                QrImageReader::decode(PdfReader::imageAsPng($page['images'][0])));
        }
    }

    /**
     * The important one: Bengali must be SHAPED. One glyph per character, in typing order, is wrong Bengali, and
     * this test fails on such an implementation.
     *
     * How the expected glyphs were derived: from the GSUB table of the bundled Hind Siliguri Regular (script
     * bng2). The glyph ids in the comments are that font's. The helpers below read the same lookups out of the
     * font file at run time, so the numbers are tied to the font, not typed in by hand:
     *  - ক ্ ষ  -> one conjunct glyph: feature akhn, lookup 10, ligature [19 ক, 64 ্, 48 ষ] -> 98;
     *  - র ্    -> reph: feature rphf, lookup 12, ligature [45 র, 64 ্] -> 101; the shaper then moves it behind
     *             the consonant it sits on (OpenType Bengali rule, reph position "after sub");
     *  - ে at the start of a word -> its initial form: feature init, lookup 16, single 60 -> 484;
     *  - reph next to ী -> feature pres, lookup 17, context [101 reph, 55 ী] swapped through lookup 0 to
     *             [55 ী, 487 reph drawn over the ী];
     *  - ি ে ৈ are typed after their consonant and drawn before it; ো is ে before plus া after (reordering
     *             and the split are shaping rules, not font data).
     * The whole sequences were then checked against HarfBuzz (HARFBUZZ_REGULAR above).
     */
    public function test_bengali_is_shaped_with_the_fonts_gsub_data_not_one_glyph_per_character(): void
    {
        $font = OpenTypeFont::fromPacked(HindSiliguriRegular::DATA);
        [$ka, $ssa, $sha, $tha, $da, $ra, $la, $hasanta, $aa, $i, $ii, $e] = array_map(
            fn (int $cp) => $font->glyph($cp), [0x0995, 0x09B7, 0x09B6, 0x09A5, 0x09A6, 0x09B0, 0x09B2, 0x09CD, 0x09BE, 0x09BF, 0x09C0, 0x09C7]);
        $kssa = $this->gsubLigature($font, 'akhn', [$ka, $hasanta, $ssa]);
        $reph = $this->gsubLigature($font, 'rphf', [$ra, $hasanta]);
        $eInitial = $this->gsubSingle($font, 'init', $e);
        $rephOverIi = $this->gsubSingle($font, 'pres', $ii, nested: true);
        $this->assertSame([98, 101, 484, 487], [$kssa, $reph, $eInitial, $rephOverIi], 'the ids quoted in the comment above');

        $expected = [
            'ক্ষ' => [$kssa],                              // conjunct: 3 characters, 1 glyph
            'কি' => [$i, $ka],                              // vowel sign before its consonant
            'কো' => [$eInitial, $ka, $aa],                  // two-part vowel sign around its consonant
            'র্ক' => [$ka, $reph],                          // reph after the consonant it is drawn over
            'শিক্ষার্থীদের' => [$i, $sha, $kssa, $aa, $tha, $ii, $rephOverIi, $e, $da, $ra],
            'লোকসঙ্গীত' => [$eInitial, $la, $aa, $ka, $font->glyph(0x09B8), 152, $ii, $font->glyph(0x09A4)], // 152 = ঙ্গ
        ];
        $pdf = new PdfDocument;
        $pdf->addPage();
        $y = 100;
        foreach (array_keys($expected) as $text) {
            $pdf->text(50, $y += 20, $text, 10);
        }
        $ops = (new PdfReader($pdf->output()))->pages()[0]['ops'];
        $this->assertSame(array_keys($expected), array_column($ops, 'text'));
        foreach (array_values($expected) as $n => $glyphs) {
            $text = $ops[$n]['text'];
            $naive = array_map(fn (string $ch) => $font->glyph(mb_ord($ch)), mb_str_split($text));
            $this->assertSame($glyphs, $ops[$n]['glyphs'], "glyphs written to the PDF for {$text}");
            $this->assertNotSame($naive, $ops[$n]['glyphs'], "{$text} must not be drawn one glyph per character");
            $this->assertSame('F3', $ops[$n]['font']);
        }

        // Marks are placed by the font's anchors (GPOS): the reph of র্থী goes 261 units left and 20 up
        // (0.2pt at 10pt): TJ moves left by 261, draws glyph 0x01E7 (487), moves back; Ts lifts the baseline.
        $this->assertSame('[<0036002F0062003500230037>] TJ 0.2 Ts [261 <01E7> -261] TJ 0 Ts [<003C0024002D>] TJ', $ops[4]['body']);
        $this->assertEqualsWithDelta(44.96, $pdf->textWidth('শিক্ষার্থীদের', 10), 0.0001, 'width = sum of the glyph advances');

        // The glyph-to-text map of the embedded font gives the conjunct back as its three characters.
        $toUnicode = (new PdfReader($pdf->output()))->pages()[0]['fonts']['F3']['toUnicode'];
        $this->assertStringContainsString('<0062> <099509CD09B7>', (string) $toUnicode);
    }

    public function test_shaped_glyphs_and_positions_equal_harfbuzz_for_real_words(): void
    {
        foreach ([[HindSiliguriRegular::DATA, self::HARFBUZZ_REGULAR], [HindSiliguriBold::DATA, self::HARFBUZZ_BOLD]] as [$data, $expected]) {
            $shaper = new BengaliShaper(OpenTypeFont::fromPacked($data));
            foreach ($expected as $word => $glyphs) {
                $this->assertSame($glyphs, implode(' ', array_map(fn (array $g) => implode(':', $g), $shaper->shape($word))), $word);
            }
        }
    }

    public function test_an_all_english_pass_embeds_no_bengali_font_and_renders_the_same_bytes_every_time(): void
    {
        // Until Brief I this was a byte-for-byte golden of the Helvetica layout (9247, then 14334, 14634 and
        // 14564 bytes as that layout was redesigned). The single ticket renderer draws every line in an
        // embedded face, so the file now holds deflated font programs whose bytes depend on the zlib that
        // packs them: a fixed hash would test the server's zlib, not the ticket. What the golden protected is
        // asserted directly instead: the same pass gives the same bytes; a pass without Bengali embeds no
        // Bengali font; and characters outside Windows-1252 still print as '?'. The pass is unchanged: two
        // tickets, a very long title, a 140-letter word that must be broken, and Chinese, Hindi, a ZWNJ and a
        // dotted circle that touch no Bengali.
        $pass = new EntryPass(
            orderCode: 'OR-GOLDEN01', holderName: 'Rahim Uddin', holderPhone: '+880 1711-000000',
            eventTitle: 'Dhaka International Rock & Folk Festival 2026 with Special Guests, an Unusually Long Opening Ceremony and a Closing Night Gala (Day 2)',
            venue: "Bashundhara Hall \u{2013} Caf\u{E9} entrance, \u{20AC}5 parking", startsAt: 'Saturday, 5 December 2026, 7:00 PM (Asia/Dhaka)',
            terms: 'No re-entry. '.str_repeat('Doors close at 9 PM; latecomers wait for a break. ', 40).str_repeat('W', 140)." \u{4E2D}\u{6587} \u{200C} \u{25CC} \u{0915} (end)",
            tickets: [
                new EntryPassTicket('TK-GOLD0001', 'General', null, (string) base64_decode(self::TINY_PNG)),
                new EntryPassTicket('TK-GOLD0002', 'VIP (Front Row)', 'Gate 3', (string) base64_decode(self::TINY_PNG)),
            ],
        );

        $pdf = (new EntryPassPdfRenderer)->render($pass);

        $this->assertSame($pdf, (new EntryPassPdfRenderer)->render($pass), 'same pass, same bytes');
        $this->assertStringNotContainsString('HindSiliguri', $pdf, 'no Bengali, so no Bengali font is embedded');
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(2, $pages, 'one page per ticket: the long terms do not spill onto a third');
        // The ticket is drawn in the four Latin faces it uses here: sans, sans bold, mono bold for the IDs, and
        // the serif bold italic title.
        $this->assertEqualsCanonicalizing(['F5', 'F6', 'F7', 'F10'], array_keys($pages[0]['fonts']), 'only the embedded faces it draws with: no Helvetica, no Bengali');
        foreach ($pages as $page) {
            $shown = implode(' ', array_column($page['ops'], 'text'));
            $this->assertStringContainsString("Bashundhara Hall \u{2013} Caf\u{E9} entrance, \u{20AC}5 parking", $shown, 'Windows-1252 characters are drawn');
            // Characters outside Windows-1252 that touch no Bengali are DRAWN as question marks (five of them:
            // two Chinese, the ZWNJ, the dotted circle, the Hindi letter); /ActualText keeps what was typed.
            $last = array_values(array_filter($page['ops'], fn (array $op) => str_ends_with($op['text'], '(end)')))[0] ?? null;
            $this->assertNotNull($last, 'the terms are printed to their last word');
            $question = FontBook::font(FontBook::SANS)->glyph(0x3F);
            $this->assertSame(5, count(array_keys($last['glyphs'], $question, true)), 'drawn as ?? ? ? ? (end)');
            foreach ($page['ops'] as $op) {
                $this->assertGreaterThan(0, $op['x']);
                $this->assertLessThan(PdfDocument::A4_WIDTH, $op['x']);
                $this->assertGreaterThan(0, $op['y']);
                $this->assertLessThan(PdfDocument::A4_HEIGHT, $op['y']);
            }
        }
    }

    public function test_mixed_english_and_bengali_are_drawn_on_the_same_page_each_in_its_own_font(): void
    {
        $pass = new EntryPass(
            orderCode: 'OR-MIXED001', holderName: 'Rahim Uddin', holderPhone: null,
            eventTitle: 'Dhaka Rock Fest 2026 - ঢাকা রক ফেস্ট (Live)', venue: 'Bashundhara Hall (বসুন্ধরা)',
            startsAt: 'Saturday, 5 December 2026, 7:00 PM (Asia/Dhaka)', terms: null,
            tickets: [new EntryPassTicket('TK-MIXED001', 'VIP - ভিআইপি', null, (string) base64_decode(self::TINY_PNG))],
        );

        $pdf = (new EntryPassPdfRenderer)->render($pass);
        $this->assertSame($pdf, (new EntryPassPdfRenderer)->render($pass), 'same pass, same bytes');
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(1, $pages);
        $ops = $pages[0]['ops'];

        // The title is two centred lines made of six pieces: English in the title face (F10, serif bold
        // italic), Bengali in Hind Siliguri Bold (F4).
        $start = array_search('Dhaka Rock Fest 2026 - ', array_column($ops, 'text'), true);
        $this->assertNotFalse($start);
        $title = array_slice($ops, $start, 6);
        $this->assertSame(['Dhaka Rock Fest 2026 - ', 'ঢাকা', ' ', 'রক', 'ফেস্ট', ' (Live)'], array_column($title, 'text'));
        $this->assertSame(['F10', 'F4', 'F10', 'F4', 'F4', 'F10'], array_column($title, 'font'));
        $size = $title[0]['size'];
        $piece = fn (array $op): float => FontBook::width($op['text'], $op['font'] === 'F4' ? FontBook::BENGALI_BOLD : FontBook::SERIF_BOLD_ITALIC, $size);
        foreach ([array_slice($title, 0, 4), array_slice($title, 4)] as $line) {
            foreach ($line as $n => $op) {
                $this->assertSame($line[0]['y'], $op['y'], 'one baseline');
                $this->assertSame($size, $op['size']);
                $this->assertNotSame([], $op['glyphs'], 'every piece is drawn by glyph id in an embedded face');
                if ($n > 0) { // every piece starts where the one before it ends
                    $this->assertEqualsWithDelta($line[$n - 1]['x'] + $piece($line[$n - 1]), $op['x'], 0.011);
                }
            }
            // A line is centred on the page: what is left of it equals what is right of it.
            $last = $line[count($line) - 1];
            $this->assertEqualsWithDelta($line[0]['x'], PdfDocument::A4_WIDTH - ($last['x'] + $piece($last)), 0.02, 'the pieces add up to the measured, centred line');
        }
        $this->assertGreaterThan($title[4]['y'], $title[0]['y'], 'the second line is below the first');

        // Regular weight too, and the English around it is untouched.
        $shown = implode('', array_column($ops, 'text'));
        foreach (['Bashundhara Hall (বসুন্ধরা)', 'VIP - ভিআইপি', 'Rahim Uddin', 'TK-MIXED001', 'One ticket admits one person only.'] as $expected) {
            $this->assertStringContainsString($expected, $shown);
        }
        $this->assertStringNotContainsString('?', $pages[0]['text']);
        // The two Hind Siliguri weights and the Latin ticket faces in use.
        $this->assertEqualsCanonicalizing(['F3', 'F4', 'F5', 'F6', 'F7', 'F10'], array_keys($pages[0]['fonts']));
    }

    public function test_long_bengali_text_is_wrapped_and_cut_only_between_syllables(): void
    {
        $pdf = new PdfDocument;
        $dottedCircle = OpenTypeFont::fromPacked(HindSiliguriRegular::DATA)->glyph(0x25CC);

        // One 200-character "word" with conjuncts, reph and vowel signs: it must be broken, but never so that
        // a line starts with a sign or hasanta or ends in the middle of a conjunct.
        $word = str_repeat('শিক্ষার্থীদের', 12).'সন্ধ্যা';
        $lines = $pdf->wrap($word, 120, 12);
        $this->assertGreaterThan(3, count($lines));
        $this->assertSame($word, implode('', $lines));
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(120, $pdf->textWidth($line, 12));
            $this->assertFalse(BengaliShaper::isDependent(mb_ord(mb_substr($line, 0, 1))), "line starts inside a syllable: {$line}");
            $this->assertNotSame('্', mb_substr($line, -1), "line ends inside a conjunct: {$line}");
        }

        // The title cut ("first line + shortened second line ...") keeps whole syllables as well.
        $this->assertSame('সন্ধ্যা', PdfDocument::head('সন্ধ্যা', 7));
        $this->assertSame('স', PdfDocument::head('সন্ধ্যা', 6));       // not "সন্ধ্য" + a stray sign later
        $this->assertSame('শিক্ষা', PdfDocument::head('শিক্ষার্থী', 8)); // not "শিক্ষার্" with a bare hasanta
        $this->assertSame('Delivery Test', PdfDocument::head('Delivery Test Night', 13));

        $pass = new EntryPass(
            orderCode: 'OR-LONG0001', holderName: 'কৃষ্ণচূড়া শ্রীবাস্তব', holderPhone: null,
            eventTitle: 'আন্তর্জাতিক মাতৃভাষা দিবস উপলক্ষে বিশ্ববিদ্যালয়ের শিক্ষার্থীদের অংশগ্রহণে আয়োজিত বর্ণাঢ্য সাংস্কৃতিক অনুষ্ঠান, আবৃত্তি, নৃত্য ও সঙ্গীত সন্ধ্যা',
            venue: 'কেন্দ্রীয় শহীদ মিনার প্রাঙ্গণ', startsAt: '', terms: str_repeat('প্রতিটি কিউআর কোড একবারই ব্যবহার করা যাবে। ', 60),
            tickets: [new EntryPassTicket('TK-LONG0001', 'প্রিমিয়াম', null, (string) base64_decode(self::TINY_PNG))],
        );
        $pages = (new PdfReader((new EntryPassPdfRenderer)->render($pass)))->pages();
        $this->assertCount(1, $pages, 'sixty Bengali sentences of terms still fit the one page');
        $ops = $pages[0]['ops'];
        // The title is long, so it is set smaller and takes three lines — whole, with nothing cut off.
        $shown = implode('', array_column($ops, 'text'));
        $this->assertStringContainsString(str_replace(' ', '', $pass->eventTitle), str_replace(' ', '', $shown), 'the whole title is printed');
        $this->assertNotContains('…', array_slice(array_column($ops, 'text'), 0, 40), 'the header title needed no ellipsis');
        foreach ($ops as $op) {
            $this->assertNotContains($dottedCircle, $op['glyphs'], 'a cut through a syllable would show as a dotted circle: '.$op['text']);
            $this->assertNotContains(0, $op['glyphs']);
        }
    }

    // ---------------------------------------------------------------- helpers (Phase 4)

    /**
     * The glyph that one of the feature's ligature lookups makes of exactly these glyphs, read from the font's GSUB.
     *
     * @param  list<int>  $glyphs
     */
    private function gsubLigature(OpenTypeFont $font, string $feature, array $glyphs): int
    {
        foreach ($font->features('GSUB', 'bng2')[$feature] ?? [] as $index) {
            foreach ($font->lookup('GSUB', $index)['subtables'] as $subtable) {
                foreach ($subtable['ligatures'][$glyphs[0]] ?? [] as [$rest, $ligature]) {
                    if ($rest === array_slice($glyphs, 1)) {
                        return $ligature;
                    }
                }
            }
        }
        $this->fail("GSUB feature {$feature} has no ligature for glyphs ".implode(' ', $glyphs));
    }

    /**
     * The glyph a single substitution of the feature turns $glyph into. With $nested, the substitution is looked
     * for in the lookups that the feature's contextual lookups call.
     */
    private function gsubSingle(OpenTypeFont $font, string $feature, int $glyph, bool $nested = false): int
    {
        foreach ($font->features('GSUB', 'bng2')[$feature] ?? [] as $index) {
            foreach ($font->lookup('GSUB', $index)['subtables'] as $subtable) {
                $maps = $nested
                    ? array_map(fn (array $record) => $font->lookup('GSUB', $record[1])['subtables'][0]['map'] ?? [], $subtable['records'] ?? [])
                    : [$subtable['map'] ?? []];
                foreach ($maps as $map) {
                    if (isset($map[$glyph])) {
                        return $map[$glyph];
                    }
                }
            }
        }
        $this->fail("GSUB feature {$feature} has no single substitution for glyph {$glyph}");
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

            public function renderTicket(EntryPass $pass, int $index): string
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
     * Phase 4: $attributes replaces the default title / venue.
     */
    private function event(array $attributes = []): Event
    {
        $creator = User::factory()->create();
        $organizerId = $this->insertWithRequiredColumns('organizers', []);
        $event = new Event;
        $event->forceFill($this->requiredColumns('events', $attributes + [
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
