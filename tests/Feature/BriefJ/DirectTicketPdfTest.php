<?php

namespace Tests\Feature\BriefJ;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\CheckoutToken;
use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\Mail\TicketsIssuedMail;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\EntryPassPdfRenderer;
use App\Modules\Tickets\Services\TicketPdfFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\PdfReader;
use Tests\TestCase;
use ZipArchive;

/**
 * Brief J: direct ticket PDFs.
 *  1. Admin Custom Ticket: a batch gives full ticket PDFs (one per ticket, view + download) and one ZIP, and
 *     every order's tickets open from the admin console.
 *  2. Post-purchase: the browser that placed a guest order downloads each ticket's PDF straight away with its
 *     checkout token: no code entry, no email check, and never another order's tickets.
 *  3. Email: the ticket PDFs are attached (ZIP above the cap); no verify-to-download link.
 *  Addendum: Generate only on the button; the Studio opens on the console's own sign-in.
 */
class DirectTicketPdfTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = ['name' => 'Karim Ahmed', 'phone' => '01812345678', 'email' => 'karim@example.test'];

    private User $admin;

    private Event $event;

    private TicketType $vip;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer();
        [$this->event] = $this->publishedEvent($org);
        $this->vip = TicketType::create([
            'event_id' => $this->event->id, 'name' => 'VIP', 'price_minor' => 100000, 'currency' => 'BDT',
            'total_quantity' => 200, 'max_per_order' => 10, 'status' => 'on_sale',
        ]);
        $this->admin = $this->user(Role::SUPER_ADMIN);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function generate(int $quantity, array $over = []): TestResponse
    {
        return $this->as($this->admin)->postJson('/api/admin/complimentary-tickets', array_merge([
            'organizer_id' => $this->event->organizer_id, 'event_id' => $this->event->id,
            'ticket_type_id' => $this->vip->id, 'quantity' => $quantity,
        ], $over));
    }

    /** The path + query of a signed URL, as the test client needs it. */
    private function path(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }

    private function freeType(int $max = 6, string $name = 'Guest list'): TicketType
    {
        return TicketType::create([
            'event_id' => $this->event->id, 'name' => $name, 'price_minor' => 0, 'is_complimentary' => true, 'currency' => 'BDT',
            'total_quantity' => 100, 'max_per_order' => $max, 'status' => 'on_sale',
        ]);
    }

    private function guestOrder(TicketType $type, int $qty): TestResponse
    {
        return $this->postJson('/api/guest/orders', ['items' => [['ticket_type_id' => $type->id, 'quantity' => $qty]], 'buyer' => self::BUYER]);
    }

    private function checkoutTickets(string $code, string $token): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/checkout/orders/'.$code.'/tickets', ['token' => $token]);
    }

    /** @return list<array{text: string}> */
    private function pdfPages(string $bytes): array
    {
        return (new PdfReader($bytes))->pages();
    }

    /** @return array<string, string> file name => bytes */
    private function unzip(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'tzt');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        return $out;
    }

    // ------------------------------------------------------------------ 1. admin batch

    public function test_admin_batch_returns_one_full_pdf_per_ticket_and_a_zip(): void
    {
        $res = $this->generate(5)->assertCreated()->assertJsonPath('data.quantity', 5)->assertJsonCount(5, 'data.files.tickets');
        $order = Order::query()->where('public_code', $res->json('data.order_code'))->firstOrFail();
        $codes = Ticket::query()->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('sequence')->pluck('public_code')->all();
        $this->assertSame($codes, array_column($res->json('data.files.tickets'), 'public_code'));

        foreach ($res->json('data.files.tickets') as $i => $row) {
            $this->assertSame('VIP', $row['ticket_type']);
            $pdf = $this->get($this->path($row['pdf_url']))->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('Content-Disposition', 'attachment; filename="'.TicketPdfFiles::filename($row['public_code']).'"');
            $pages = $this->pdfPages($pdf->getContent());
            $this->assertCount(1, $pages, 'one A4 page per ticket file');
            $this->assertStringContainsString($row['public_code'], $pages[0]['text']);
            $this->assertStringContainsString(($i + 1).' of 5', $pages[0]['text'], 'numbered against the whole batch');
            foreach (array_diff($codes, [$row['public_code']]) as $other) {
                $this->assertStringNotContainsString($other, $pages[0]['text']);
            }
            $view = $this->get($this->path($row['view_url']))->assertOk();
            $this->assertStringStartsWith('inline;', (string) $view->headers->get('Content-Disposition'));
            $this->assertSame($pdf->getContent(), $view->getContent());
        }

        $zip = $this->get($this->path($res->json('data.files.zip_url')))->assertOk()->assertHeader('Content-Type', 'application/zip');
        $files = $this->unzip($zip->getContent());
        $this->assertSame(array_map(fn ($c) => TicketPdfFiles::filename($c), $codes), array_keys($files));
        foreach ($files as $bytes) {
            $this->assertCount(1, $this->pdfPages($bytes));
        }
    }

    public function test_single_generation_still_works_as_quantity_one(): void
    {
        $res = $this->generate(1)->assertCreated()->assertJsonPath('data.quantity', 1)->assertJsonCount(1, 'data.files.tickets');
        $this->assertNull($res->json('data.files.zip_url'), 'one ticket needs no ZIP');
        $pages = $this->pdfPages($this->get($this->path($res->json('data.files.tickets.0.pdf_url')))->assertOk()->getContent());
        $this->assertStringContainsString('1 of 1', $pages[0]['text']);
    }

    public function test_signed_links_cannot_be_pointed_elsewhere_or_used_after_expiry(): void
    {
        $res = $this->generate(2)->assertCreated();
        [$a, $b] = $res->json('data.files.tickets');
        // Swap the ticket code under A's signature.
        $tampered = str_replace($a['public_code'], $b['public_code'], $this->path($a['pdf_url']));
        $this->get($tampered)->assertForbidden();
        // Drop the signature.
        $this->get((string) parse_url($a['pdf_url'], PHP_URL_PATH))->assertForbidden();
        // Turn a download into a view without re-signing.
        $this->get($this->path($a['pdf_url']).'&inline=1')->assertForbidden();
        $this->travel(config('tickabo.tickets.file_link_ttl_minutes') + 1)->minutes();
        $this->get($this->path($a['pdf_url']))->assertForbidden();
        $this->get($this->path($res->json('data.files.zip_url')))->assertForbidden();
    }

    public function test_every_order_opens_from_the_admin_console_and_others_cannot(): void
    {
        $code = $this->generate(3)->assertCreated()->json('data.order_code');

        $res = $this->as($this->admin)->getJson('/api/admin/orders/'.$code.'/tickets')->assertOk()
            ->assertJsonPath('data.public_code', $code)->assertJsonPath('data.status', Order::STATUS_PAID)
            ->assertJsonCount(3, 'data.tickets');
        $this->get($this->path($res->json('data.tickets.2.pdf_url')))->assertOk();
        $this->assertNotNull($res->json('data.zip_url'));
        $this->assertSame(1, AuditLog::query()->where('action', 'admin.order_tickets.viewed')->count());

        $owner = $this->user(Role::ORGANIZER, $this->event->organizer_id);
        $this->as($owner)->getJson('/api/admin/orders/'.$code.'/tickets')->assertForbidden();
        $this->as($this->user(Role::CUSTOMER))->getJson('/api/admin/orders/'.$code.'/tickets')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/admin/orders/'.$code.'/tickets')->assertUnauthorized();
        $this->as($this->admin)->getJson('/api/admin/orders/OR-NOTREAL00/tickets')->assertNotFound();
    }

    public function test_a_ticket_that_cannot_be_used_has_no_file(): void
    {
        $res = $this->generate(2)->assertCreated();
        $code = $res->json('data.files.tickets.0.public_code');
        Ticket::query()->where('public_code', $code)->update(['status' => Ticket::STATUS_CONSUMED]);
        $this->get($this->path($res->json('data.files.tickets.0.pdf_url')))->assertStatus(422);
        $again = $this->as($this->admin)->getJson('/api/admin/orders/'.$res->json('data.order_code').'/tickets')->assertOk();
        $this->assertNull($again->json('data.tickets.0.pdf_url'));
        $this->assertNotNull($again->json('data.tickets.1.pdf_url'));
        $this->assertNull($again->json('data.zip_url'), 'a ZIP of one ticket is not offered');
    }

    public function test_custom_ticket_generates_only_on_the_generate_button(): void
    {
        $html = $this->panelPage('/admin', $this->admin)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<button id="ctGenerateBtn" class="btn primary" type="button">Generate tickets</button>#', $html);
        preg_match('#<form id="customTicketForm".*?</form>#s', $html, $form);
        $this->assertStringNotContainsString('type="submit"', $form[0], 'no submit button: the browser never submits the form by itself');
        foreach (['ctZipBtn', 'ctResultBody', 'section-order-tickets', 'otBody', 'otZipBtn'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html);
        }

        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $this->assertStringContainsString("on('ctGenerateBtn', 'click', generateCustomTicket);", $js);
        $this->assertStringContainsString("on('customTicketForm', 'submit', (ev) => { ev.preventDefault(); });", $js);
        $this->assertStringNotContainsString("addEventListener('submit', generateCustomTicket)", $js);
        // A category pick only clears the last result.
        $this->assertStringContainsString("on('ctType', 'change', clearCustomTicketResult);", $js);
    }

    // ------------------------------------------------------------------ 2. post-purchase

    public function test_guest_gets_direct_pdfs_with_the_checkout_token_and_nothing_else(): void
    {
        Mail::fake();
        $free = $this->freeType();
        $res = $this->guestOrder($free, 3)->assertCreated()->assertJsonPath('data.status', Order::STATUS_PAID);
        $code = $res->json('data.public_code');
        $token = $res->json('data.checkout_token');
        $this->assertIsString($token);
        $this->assertSame(url('/orders/'.$code.'/complete'), $res->json('data.complete_url'));

        $out = $this->checkoutTickets($code, $token)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.status', Order::STATUS_PAID)->assertJsonCount(3, 'data.tickets')
            ->assertJsonPath('data.event.title', $this->event->title);
        foreach ($out->json('data.tickets') as $i => $t) {
            $pages = $this->pdfPages($this->get($this->path($t['pdf_url']))->assertOk()->getContent());
            $this->assertCount(1, $pages);
            $this->assertStringContainsString($t['public_code'], $pages[0]['text']);
            $this->assertStringContainsString(($i + 1).' of 3', $pages[0]['text']);
        }
        $this->assertCount(3, $this->unzip($this->get($this->path($out->json('data.zip_url')))->assertOk()->getContent()));
        // No QR credential, no buyer data in the answer.
        $body = $out->getContent();
        $this->assertStringNotContainsString(self::BUYER['email'], $body);
        $this->assertStringNotContainsString(self::BUYER['phone'], $body);

        // The page itself: a shell, no lookup form, no email field, no token in it.
        $page = $this->get('/orders/'.$code.'/complete')->assertOk();
        $html = $page->getContent();
        $this->assertStringContainsString('data-code="'.$code.'"', $html);
        $this->assertStringContainsString('/marketplace-assets/complete.js', $html);
        $this->assertStringNotContainsString('lk-form', $html);
        $this->assertStringNotContainsString('type="email"', $html);
        $this->assertStringNotContainsString($token, $html);
        $this->assertStringContainsString("script-src 'self'", (string) $page->headers->get('Content-Security-Policy'));
        $this->get('/orders/not-a-code/complete')->assertNotFound();
    }

    public function test_the_token_opens_its_own_order_only(): void
    {
        Mail::fake();
        $free = $this->freeType();
        $a = $this->guestOrder($free, 1)->assertCreated();
        $b = $this->postJson('/api/guest/orders', ['items' => [['ticket_type_id' => $free->id, 'quantity' => 1]], 'buyer' => ['email' => 'other@example.test'] + self::BUYER])->assertCreated();

        $this->checkoutTickets($a->json('data.public_code'), $b->json('data.checkout_token'))->assertNotFound()->assertJsonMissingPath('data');
        $this->checkoutTickets($b->json('data.public_code'), $a->json('data.checkout_token'))->assertNotFound();
        $this->checkoutTickets($a->json('data.public_code'), 'x'.$a->json('data.checkout_token'))->assertNotFound();
        $this->checkoutTickets('OR-NOTREAL00', $a->json('data.checkout_token'))->assertNotFound();
        $this->postJson('/api/checkout/orders/'.$a->json('data.public_code').'/tickets', [])->assertStatus(422);
        $this->assertGreaterThanOrEqual(4, AuditLog::query()->where('action', 'checkout.tickets')->where('result', 'failure')->count());

        // An idempotent replay gets the same token (derived, not stored).
        $this->assertSame(CheckoutToken::for(Order::query()->where('public_code', $a->json('data.public_code'))->firstOrFail()), $a->json('data.checkout_token'));

        // The token expires with the order's age.
        $this->travel(config('tickabo.tickets.checkout_token_ttl_hours') + 1)->hours();
        $this->checkoutTickets($a->json('data.public_code'), $a->json('data.checkout_token'))->assertNotFound();
    }

    public function test_account_orders_never_open_here(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $order = $this->order($customer, $this->freeType());
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->checkoutTickets($order->public_code, CheckoutToken::for($order))->assertNotFound();
        $res = $this->as($customer)->postJson('/api/orders', ['items' => [['ticket_type_id' => $this->vip->id, 'quantity' => 1]], 'buyer' => ['phone' => '01712345678']])->assertCreated();
        $this->assertNull($res->json('data.checkout_token'), 'an account order gets no checkout token');
    }

    public function test_unpaid_guest_order_waits_and_paid_return_lands_on_the_page(): void
    {
        Mail::fake();
        $res = $this->guestOrder($this->vip, 2)->assertCreated()->assertJsonPath('data.status', Order::STATUS_PENDING_PAYMENT);
        $order = Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail();
        $wait = $this->checkoutTickets($order->public_code, $res->json('data.checkout_token'))->assertOk()
            ->assertJsonPath('data.status', Order::STATUS_PENDING_PAYMENT);
        $this->assertNull($wait->json('data.zip_url'));
        $this->assertSame([], array_filter(array_column($wait->json('data.tickets'), 'pdf_url')));

        $this->payCallback($order)->assertOk()->assertJson(['outcome' => 'paid']);
        $paid = $this->checkoutTickets($order->public_code, $res->json('data.checkout_token'))->assertOk()
            ->assertJsonPath('data.status', Order::STATUS_PAID)->assertJsonCount(2, 'data.tickets');
        $this->get($this->path($paid->json('data.tickets.1.pdf_url')))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_checkout_script_keeps_the_token_in_this_tab_only_and_goes_to_the_page(): void
    {
        $guest = file_get_contents(public_path('marketplace-assets/guest.js'));
        $this->assertStringContainsString("sessionStorage.setItem('tickabo.checkout.' + code, token)", $guest);
        $this->assertStringContainsString('window.location.assign(order.complete_url)', $guest);
        $this->assertStringNotContainsString("localStorage.setItem('tickabo.checkout", $guest);
        $page = file_get_contents(public_path('marketplace-assets/complete.js'));
        $this->assertStringContainsString('sessionStorage.getItem(STORE + code)', $page);
        $this->assertStringContainsString('body: JSON.stringify({ token: t })', $page);
        $this->assertStringNotContainsString('?token=', $page, 'the token never goes in a URL');
        $this->assertStringNotContainsString('innerHTML', $page);
    }

    // ------------------------------------------------------------------ 3. email

    public function test_email_attaches_one_pdf_per_ticket_and_has_no_verify_link(): void
    {
        Mail::fake();
        $res = $this->guestOrder($this->freeType(), 3)->assertCreated();
        /** @var TicketsIssuedMail $mail */
        $mail = Mail::sent(TicketsIssuedMail::class)->first();
        $this->assertNotNull($mail);
        $codes = $mail->ticketCodes();
        $this->assertCount(3, $codes);
        $this->assertSame(array_map(fn ($c) => TicketPdfFiles::filename($c), $codes), $mail->attachmentNames());
        $this->assertNull($mail->ticketZip);
        foreach ($codes as $i => $code) {
            $pages = $this->pdfPages($mail->ticketPdfs[$code]);
            $this->assertCount(1, $pages);
            $this->assertStringContainsString($code, $pages[0]['text']);
            $this->assertStringContainsString(($i + 1).' of 3', $pages[0]['text']);
        }
        // The attached file is the very file the post-purchase page downloads.
        $out = $this->checkoutTickets($res->json('data.public_code'), $res->json('data.checkout_token'))->assertOk();
        $this->assertSame($mail->ticketPdfs[$codes[0]], $this->get($this->path($out->json('data.tickets.0.pdf_url')))->getContent());

        $html = $mail->render();
        $this->assertStringContainsString('Each ticket is attached as its own PDF.', $html);
        $this->assertStringNotContainsString('href=', $html, 'no link at all: nothing to verify, nothing to look up');
        $this->assertStringNotContainsString('cid:', $html, 'the QR travels in the PDFs');
        foreach ($codes as $code) {
            $this->assertStringContainsString('Ticket '.$code.' · Guest list', $html);
        }
    }

    public function test_the_real_message_carries_the_pdf_files(): void
    {
        config(['mail.default' => 'array', 'mail.from.address' => 'noreply@tickabo.test']);
        $this->guestOrder($this->freeType(), 2)->assertCreated();
        $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $this->assertSame([self::BUYER['email']], array_map(fn ($a) => $a->getAddress(), $email->getTo()));
        $pdfs = array_values(array_filter($email->getAttachments(), fn ($a) => $a->getMediaSubtype() === 'pdf'));
        $this->assertCount(2, $pdfs);
        foreach ($pdfs as $part) {
            $this->assertStringStartsWith('tickabo-ticket-TK-', (string) $part->getFilename());
            $this->assertStringStartsWith('%PDF-', $part->getBody());
        }
    }

    public function test_above_the_cap_the_email_attaches_one_zip(): void
    {
        Mail::fake();
        config(['tickabo.tickets.email_pdf_attachment_cap' => 2]);
        $this->guestOrder($this->freeType(), 3)->assertCreated();
        /** @var TicketsIssuedMail $mail */
        $mail = Mail::sent(TicketsIssuedMail::class)->first();
        $this->assertSame([], $mail->ticketPdfs);
        $this->assertNotNull($mail->ticketZip);
        $files = $this->unzip($mail->ticketZip);
        $this->assertSame(array_map(fn ($c) => TicketPdfFiles::filename($c), $mail->ticketCodes()), array_keys($files));
        $this->assertStringContainsString('one ZIP file', $mail->render());
    }

    public function test_admin_batch_email_goes_to_the_guest_with_the_pdfs(): void
    {
        Mail::fake();
        $this->generate(2, ['email' => 'vip.guest@example.test', 'name' => 'VIP Guest'])->assertCreated();
        /** @var TicketsIssuedMail $mail */
        $mail = Mail::sent(TicketsIssuedMail::class)->first();
        $this->assertTrue($mail->hasTo('vip.guest@example.test'));
        $this->assertCount(2, $mail->ticketPdfs);
    }

    public function test_pdf_failure_still_sends_a_usable_ticket(): void
    {
        Mail::fake();
        $this->app->instance(EntryPassPdfRenderer::class, new class extends EntryPassPdfRenderer
        {
            public function render(EntryPass $pass): string
            {
                throw new RuntimeException('engine down');
            }

            public function renderTicket(EntryPass $pass, int $index): string
            {
                throw new RuntimeException('engine down');
            }
        });
        $this->guestOrder($this->freeType(), 2)->assertCreated();
        /** @var TicketsIssuedMail $mail */
        $mail = Mail::sent(TicketsIssuedMail::class)->first();
        $this->assertFalse($mail->hasTicketPdfs());
        $this->assertSame([], $mail->attachmentNames());
        $this->assertSame(2, substr_count($mail->render(), 'alt="QR code for ticket '), 'each ticket QR inline instead');
        $this->assertSame(1, AuditLog::query()->where('action', 'tickets.pdf_failed')->count());
    }

    // ------------------------------------------------------------------ addendum: Studio sign-in

    public function test_studio_opens_on_the_console_sign_in(): void
    {
        $session = file_get_contents(public_path('panel-assets/session.js'));
        // No Web Crypto (an http:// origin): the token still goes to IndexedDB, so a navigation keeps it.
        $this->assertStringContainsString('await kvSet(keyFor(portal), { plain: token, exp: expiresAt || null });', $session);
        $this->assertStringContainsString("if (typeof box.plain === 'string') return { token: box.plain, exp: box.exp || null };", $session); // Brief K: expiry travels with the token
        // No IndexedDB at all: an open console of the same portal hands its sign-in over.
        $this->assertStringContainsString("what: 'need-token'", $session);
        $this->assertStringContainsString('persistent() { return persisted; }', $session);
        $code = preg_replace('#/\*.*?\*/#s', '', $session);
        $this->assertDoesNotMatchRegularExpression('/localStorage|sessionStorage|document\.cookie/', $code);

        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $this->assertStringContainsString("openStudioUrl('/admin/events/' + encodeURIComponent(id) + '/theme');", $js);
        $this->assertStringContainsString('TickaboSession.persistent()', $js);

        // The admin portal sign-in mounts the admin Studio; no second sign-in is asked for by the server.
        $html = $this->panelPage('/admin/events/'.$this->event->id.'/theme', $this->admin)->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="tickabo-session" content="signed-in">', $html);
        $this->assertStringContainsString('<meta name="tickabo-portal" content="admin">', $html);
    }
}
