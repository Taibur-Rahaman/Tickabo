<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Services\PaymentService;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\CredentialService;
use App\Modules\Tickets\Services\EntryPassBuilder;
use App\Modules\Tickets\Services\TicketRenderer;
use App\Modules\Tickets\Themes\TicketThemes;
use App\Modules\Tickets\Themes\BannerStore;
use App\Support\Qr\QrEncoder;
use App\Support\Qr\QrPng;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\PdfReader;
use Tests\Support\QrImageReader;
use Tests\Support\TicketPageReader;
use Tests\TestCase;

/** OD-031 (Task 15): ticket themes are presentation only. */
class TicketThemeTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private User $admin;

    private Event $event;

    private Ticket $ticket;

    private User $holder;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $org = $this->organizer('Dhaka Live');
        [$this->event, $gate, $type] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        $this->admin = $this->user(Role::SUPER_ADMIN);
        [$this->ticket] = $this->paidTicket($type);
        $this->holder = User::findOrFail($this->ticket->holder_user_id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    // DECISION-5 (Brief E fix): theme saves go through the admin endpoint — the organizer
    // PUT refuses everyone without the `events.theme` grant. Same ThemeSave path, same body.
    private function setTheme(array $body)
    {
        return $this->as($this->admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", $body);
    }

    private function viewHtml(?Ticket $t = null): string
    {
        $t ??= $this->ticket;

        return $this->as(User::findOrFail($t->holder_user_id))->get("/api/tickets/{$t->public_code}/view")
            ->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();
    }

    private function png(int $w, int $h, string $extra = ''): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 90));
        ob_start();
        imagepng($img);
        $bytes = ob_get_clean().$extra;
        $path = tempnam(sys_get_temp_dir(), 'tb');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'logo.png', 'image/png', null, true);
    }

    private function webp(int $w, int $h): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 90, 200));
        ob_start();
        imagewebp($img);
        $bytes = (string) ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'tb');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'logo.webp', 'image/webp', null, true);
    }

    private function fakeFile(string $name, string $mime, string $bytes): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'tb');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $mime, null, true);
    }

    /**
     * The QR module matrix of the on-screen ticket (quiet zone removed), as rows of '0' / '1'. Brief I: the
     * on-screen ticket carries the very PNG the PDF embeds (QrPng::render), not a separate SVG drawing — so
     * the matrix is read back from that image.
     */
    private function matrixFromHtml(string $html): array
    {
        $qrs = TicketPageReader::images($html, 'qr');
        $this->assertNotEmpty($qrs, 'the ticket shows a QR');
        foreach ($qrs as $png) {
            $this->assertSame($qrs[0], $png, 'every QR on the ticket is the same image');
        }

        return array_map(fn (array $row) => implode('', array_map(fn (bool $dark) => $dark ? '1' : '0', $row)), QrImageReader::modules($qrs[0]));
    }

    public function test_a_built_in_theme_renders_on_the_customer_ticket(): void
    {
        $this->setTheme(['theme' => 'purple-stub'])->assertOk()->assertJsonPath('data.theme.key', 'purple-stub')->assertJsonPath('data.theme.layout', 'stub');

        // Portal QA #6: the theme is frozen at sale, so the ticket sold after the change renders
        // the new theme — while the ticket sold before it (setUp) keeps the default.
        $type = TicketType::query()->where('event_id', $this->event->id)->firstOrFail();
        [$ticket] = $this->paidTicket($type, $this->holder);
        $this->assertStringContainsString('data-theme="purple-full"', $this->viewHtml());

        $html = $this->viewHtml($ticket);
        $this->assertStringContainsString('data-theme="purple-stub"', $html);
        // OD-042 (Fix 2): the header is the General-class gradient now, not a solid primary.
        $gradient = TicketThemes::gradientForClass('General', TicketThemes::resolve('purple-stub', null));
        $header = TicketPageReader::shape($html, 'header');
        $this->assertSame([$gradient['from'], $gradient['to']], [$header['from'], $header['to']], 'the header band is the class gradient');
        $this->assertSame('#7C3AED', $header['from'], 'the gradient still starts at the theme primary');
        foreach ([$this->event->title, $ticket->public_code, '৳500', $this->holder->name, $this->event->public_code] as $detail) {
            $this->assertStringContainsString(e($detail), $html);
        }
        // Brief G item 4 (§D) supersedes Portal QA #7's no-duplicate rule for the stub: the demo
        // prints the ticket number vertically in the stub (QR + barcode + TICKET NO. + ADMIT ONE),
        // so the code now appears there as well as in the detail grid's TICKET ID cell.
        $this->assertSame(['TICKET NO.', $ticket->public_code], TicketPageReader::lines($html, 'stub.ticket-no'));
        $this->as($this->holder)->getJson("/api/tickets/{$ticket->public_code}")->assertOk()
            ->assertJsonPath('data.theme.key', 'purple-stub')->assertJsonPath('data.theme.primary', '#7C3AED')->assertJsonPath('data.theme.on_primary', '#FFFFFF');
    }

    /** Buys and pays $qty tickets in one order, in pass order (order_item, sequence). */
    private function paidTickets(TicketType $type, int $qty): array
    {
        $order = $this->order($this->holder, $type, $qty);
        /** @var PaymentGateway $gw */
        $gw = app(PaymentGateway::class);
        $payment = Payment::query()->where('order_id', $order->id)->firstOrFail();
        [$payload, $sig] = $gw->buildCallback($payment->provider_payment_ref, 'succeeded', $payment->amount_minor, $payment->currency);
        $req = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIMULATED_SIGNATURE' => $sig], content: json_encode($payload));
        app(PaymentService::class)->apply($gw->verifyCallback($req));

        return Ticket::query()->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('sequence')->orderBy('id')->get()->all();
    }

    /**
     * Brief G item 4 (§D): a real ticket's header overlays the title on the artwork — no separate
     * title band below it — with a short-date pill, N-of-M numbering and the demo's stub contents
     * (QR + barcode + vertical ticket number + ADMIT ONE). A real ticket has no season/tagline/
     * artists data, so no sample lines leak onto it.
     */
    public function test_brief_g_item_4_real_ticket_header_overlays_title_on_artwork(): void
    {
        $this->setTheme(['theme' => 'purple-stub'])->assertOk();
        $type = TicketType::query()->where('event_id', $this->event->id)->firstOrFail();
        [$ticket] = $this->paidTicket($type, $this->holder);
        $html = $this->viewHtml($ticket);

        // One overlaid header block on the artwork: the title is a header line, drawn before the class
        // pill (Brief I: both are lines of the one composed page, in painting order).
        $lines = TicketPageReader::lines($html);
        $this->assertSame([$this->event->title], TicketPageReader::lines($html, 'title'), 'the title sits inside the artwork header');
        $this->assertLessThan(array_search('GENERAL - ENTRY PASS - 1 of 1', $lines, true), array_search($this->event->title, $lines, true), 'the header comes before the class pill');

        // Date pill: short date only, with the calendar mark; the full date stays in the grid/footer.
        $short = mb_strtoupper(Carbon::parse($this->event->starts_at)->setTimezone('Asia/Dhaka')->format('M j').' • '.Carbon::parse($this->event->starts_at)->setTimezone('Asia/Dhaka')->format('Y'));
        $this->assertSame([$short], TicketPageReader::lines($html, 'date-pill'));
        $this->assertCount(2, TicketPageReader::shapes($html, 'date-pill.icon'), 'the calendar mark');
        $this->assertStringContainsString('(Asia/Dhaka)', implode("\n", TicketPageReader::lines($html, 'grid.value')), 'the full date with time and timezone is still shown below');

        // N-of-M numbering on the class pill (a one-ticket order).
        $this->assertSame(['GENERAL - ENTRY PASS - 1 of 1'], TicketPageReader::lines($html, 'pill'));

        // Stub: vertical ticket number + decorative barcode + ADMIT ONE.
        $this->assertSame(['TICKET NO.', $ticket->public_code], TicketPageReader::lines($html, 'stub.ticket-no'));
        $bars = TicketPageReader::shapes($html, 'stub.barcode.bar');
        $this->assertGreaterThan(10, count($bars), 'the stub barcode bars');
        $this->assertSame(['#000000'], array_values(array_unique(array_column($bars, 'fill'))));
        $this->assertSame(['ADMIT ONE'], TicketPageReader::lines($html, 'stub.admit'));

        // No preview sample lines on a real ticket.
        $this->assertStringNotContainsString('SEASON 01', $html);
        $this->assertStringNotContainsString('A night under the lights', $html);
        $this->assertStringNotContainsString('Artist One', $html);
        $this->assertSame([], TicketPageReader::lines($html, 'label'), 'a real, usable ticket carries no preview label');
    }

    /** Brief G item 4 (§D): each ticket of a two-ticket order carries its own number. */
    public function test_brief_g_item_4_two_ticket_order_numbers_each_ticket(): void
    {
        $type = TicketType::query()->where('event_id', $this->event->id)->firstOrFail();
        [$first, $second] = $this->paidTickets($type, 2);
        $this->assertStringContainsString('GENERAL - ENTRY PASS - 1 of 2', $this->viewHtml($first));
        $this->assertStringContainsString('GENERAL - ENTRY PASS - 2 of 2', $this->viewHtml($second));
    }

    public function test_a_custom_theme_with_colours_and_a_banner_renders(): void
    {
        $this->setTheme(['theme' => 'custom', 'primary' => '#ffd400', 'accent' => '#0a7c3e', 'layout' => 'stub'])->assertOk()
            ->assertJsonPath('data.theme.primary', '#FFD400')->assertJsonPath('data.theme.on_primary', '#000000');
        $res = $this->as($this->host)->post("/api/organizer/events/{$this->event->id}/ticket-theme/banner",
            ['banner' => $this->png(1600, 400, '<?php echo "pwn"; ?>')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.theme.has_banner', true);

        $stored = $this->event->fresh()->ticket_banner_path;
        $this->assertMatchesRegularExpression('#^ticket-banners/'.$this->event->id.'/[A-Za-z0-9]{32}\.png$#', $stored);
        $this->assertStringNotContainsString('logo', $stored, 'client filename ignored');
        $bytes = Storage::disk('local')->get($stored);
        $this->assertStringNotContainsString('<?php', $bytes, 're-encoded: appended payload is gone');
        $this->assertSame([1200, 300], array_slice(getimagesizefromstring($bytes), 0, 2), 'resized to the stored max width');

        // Portal QA #6: the theme is frozen at sale — view a ticket sold after the custom theme
        // and the banner were set, not the one sold before them (setUp).
        $type = TicketType::query()->where('event_id', $this->event->id)->firstOrFail();
        [$ticket] = $this->paidTicket($type, $this->holder);
        $html = $this->viewHtml($ticket);
        $this->assertStringContainsString('data-theme="custom"', $html);
        $this->assertStringContainsString('data-layout="stub"', $html);
        // OD-042 (Fix 2): the stub is the General-class gradient now, not a solid primary.
        // Its stops are the two custom colours, narrowed only where the label would not read (contrast guard).
        $custom = TicketThemes::resolve(TicketThemes::CUSTOM, ['primary' => '#FFD400', 'accent' => '#0A7C3E', 'layout' => 'stub']);
        $gradient = TicketThemes::gradientForClass('General', $custom);
        $header = TicketPageReader::shape($html, 'header');
        $this->assertSame([$gradient['from'], $gradient['to']], [$header['from'], $header['to']]);
        $this->assertSame('#FFD400', $header['from']);
        // The banner is on the ticket as the header artwork: the stored 1200 x 300 image, whole (fit to image).
        $art = TicketPageReader::images($html, 'header');
        $this->assertCount(1, $art);
        $this->assertSame([1200, 300], array_slice((array) getimagesizefromstring($art[0]), 0, 2));

        // Replace, then remove. Phase 6 (snapshot integrity): the banner the ticket above was SOLD with
        // stays on disk — its frozen snapshot draws it — while an image no ticket was sold with is deleted,
        // so unused files still do not pile up.
        $this->as($this->host)->post("/api/organizer/events/{$this->event->id}/ticket-theme/banner", ['banner' => $this->png(300, 300)], ['Accept' => 'application/json'])->assertCreated();
        $replacement = $this->event->fresh()->ticket_banner_path;
        $this->assertTrue(Storage::disk('local')->exists($stored), 'the issued ticket still has its banner');
        $this->assertSame($art, TicketPageReader::images($this->viewHtml($ticket), 'header'), 'and still shows it');
        $this->as($this->host)->deleteJson("/api/organizer/events/{$this->event->id}/ticket-theme/banner")->assertOk()->assertJsonPath('data.theme.has_banner', false);
        $this->assertFalse(Storage::disk('local')->exists($replacement), 'an image no ticket was sold with is deleted');
        $this->assertSame([$stored], Storage::disk('local')->allFiles('ticket-banners'));
    }

    public function test_invalid_themes_colours_and_uploads_are_rejected(): void
    {
        foreach ([
            ['theme' => 'neon'], ['theme' => ''], [], ['theme' => 'custom'],
            ['theme' => 'custom', 'primary' => 'red', 'accent' => '#000000'],
            ['theme' => 'custom', 'primary' => '#12345', 'accent' => '#000000'],
            ['theme' => 'custom', 'primary' => '#GGGGGG', 'accent' => '#000000'],
            ['theme' => 'custom', 'primary' => '#000000', 'accent' => '#FFF'],
            ['theme' => 'custom', 'primary' => '#000000', 'accent' => '#FFFFFF', 'layout' => 'diagonal'],
            ['theme' => 'custom', 'primary' => '#000000;background:url(x)', 'accent' => '#FFFFFF'],
        ] as $bad) {
            $this->setTheme($bad)->assertUnprocessable();
        }
        $this->assertNull($this->event->fresh()->ticket_theme);

        $url = "/api/organizer/events/{$this->event->id}/ticket-theme/banner";
        $gif = $this->fakeFile('a.gif', 'image/gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
        foreach ([
            'not an image named .png' => $this->fakeFile('evil.png', 'image/png', '<?php system($_GET[1]);'),
            'svg' => $this->fakeFile('logo.svg', 'image/svg+xml', '<svg onload="alert(1)"></svg>'),
            'gif' => $gif,
            'too small' => $this->png(20, 20),
            'too wide' => $this->png(4100, 100),
            'too big' => $this->png(100, 100, str_repeat('x', 3100 * 1024)),
        ] as $label => $file) {
            $this->as($this->host)->post($url, ['banner' => $file], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('banner');
        }
        $this->as($this->host)->post($url, [], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertNull($this->event->fresh()->ticket_banner_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_themed_qr_still_decodes_to_the_same_credential(): void
    {
        $raw = app(CredentialService::class)->reveal($this->ticket);
        foreach (['purple-stub', 'maroon-gold', 'red-black'] as $theme) {
            $this->setTheme(['theme' => $theme])->assertOk();
            $html = $this->viewHtml();
            $this->assertStringNotContainsString($raw, $html, 'the credential is only in the QR image, never as text');
            $this->assertStringNotContainsString('data-qr', $html);
            $matrix = $this->matrixFromHtml($html);
            // Brief I: on screen and in the PDF it is one image — QrPng::render() of the credential.
            $this->assertSame(QrPng::render($raw), TicketPageReader::images($html, 'qr')[0], 'the on-screen QR is the PDF\'s QR image');
            $this->assertSame(array_map(fn ($r) => implode('', array_map(fn ($b) => $b ? '1' : '0', $r)), QrEncoder::encode($raw)), $matrix);
            $this->assertSame($raw, QrImageReader::decode(TicketPageReader::images($html, 'qr')[0]));
        }
        $this->setTheme(['theme' => 'custom', 'primary' => '#000000', 'accent' => '#FFFFFF', 'layout' => 'banner'])->assertOk();
        $matrix = $this->matrixFromHtml($this->viewHtml());

        // Real decode with the scanner's own decoder (needs Node; the matrix comparison above runs everywhere).
        if ((new ExecutableFinder)->find('node') === null) {
            $this->markTestIncomplete('node not installed: jsQR decode skipped; matrix equality was checked.');
        }
        $p = new Process(['node', base_path('tests/Support/Qr/decode.js')]);
        $p->setInput(json_encode(['m' => $matrix]))->mustRun();
        $this->assertSame($raw, json_decode($p->getOutput(), true)['data']);
    }

    public function test_the_png_qr_for_email_has_the_same_modules(): void
    {
        if (! function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('GD is only used here to read the PNG back; QrPng itself does not need it.');
        }
        $raw = app(CredentialService::class)->reveal($this->ticket);
        $matrix = QrEncoder::encode($raw, QrEncoder::ECC_M);
        $scale = 6;
        $img = imagecreatefromstring(QrPng::fromMatrix($matrix, $scale));
        $n = count($matrix);
        for ($i = 0; $i < QrPng::QUIET_ZONE * $scale; $i++) { // quiet zone is white
            $this->assertSame([255, 255, 255], array_values(array_slice(imagecolorsforindex($img, imagecolorat($img, $i, $i)), 0, 3)));
        }
        foreach ($matrix as $y => $row) {
            foreach ($row as $x => $dark) {
                $c = imagecolorsforindex($img, imagecolorat($img, (int) (($x + 4.5) * $scale), (int) (($y + 4.5) * $scale)));
                $this->assertSame($dark ? 0 : 255, $c['red']);
            }
        }
        $this->assertGreaterThan(0, $n);
    }

    public function test_old_tickets_use_the_default_and_a_theme_change_changes_nothing_else(): void
    {
        $this->assertNull($this->event->ticket_theme);
        // Coordinator correction 2026-11-28: theme-less events render the default, purple-full
        // (the approved 05:57 sample is the Full-Page design), not purple-stub.
        $this->assertStringContainsString('data-theme="purple-full"', $this->viewHtml());

        $credBefore = DB::table('ticket_credentials')->where('ticket_id', $this->ticket->id)->get()->toArray();
        $ticketBefore = DB::table('tickets')->where('id', $this->ticket->id)->first();
        $priceBefore = DB::table('order_items')->where('id', $this->ticket->order_item_id)->value('unit_price_minor');
        $raw = app(CredentialService::class)->reveal($this->ticket);

        $this->setTheme(['theme' => 'white-red'])->assertOk();
        $this->setTheme(['theme' => 'custom', 'primary' => '#123456', 'accent' => '#ABCDEF'])->assertOk();

        $this->assertEquals($credBefore, DB::table('ticket_credentials')->where('ticket_id', $this->ticket->id)->get()->toArray());
        $this->assertEquals($ticketBefore, DB::table('tickets')->where('id', $this->ticket->id)->first());
        $this->assertSame($priceBefore, DB::table('order_items')->where('id', $this->ticket->order_item_id)->value('unit_price_minor'));
        $this->assertSame($raw, app(CredentialService::class)->reveal($this->ticket->fresh()));

        // ...and it still validates exactly once.
        $staff = $this->user(Role::STAFF);
        $dev = $this->device(\App\Modules\Identity\Models\Device::STATUS_APPROVED, $this->event->organizer_id);
        $gate = $this->event->gates()->first();
        $this->assign($staff, $this->event, $gate, $dev['device']);
        $this->scan($staff, $dev, $this->event, $gate, $raw)->assertJson(['result' => 'valid']);
        $this->scan($staff, $dev, $this->event, $gate, $raw)->assertJson(['result' => 'already_used']);

        // A used ticket renders without any QR and says so.
        $html = $this->viewHtml($this->ticket->fresh());
        $this->assertSame([], TicketPageReader::images($html, 'qr'));
        $this->assertStringNotContainsString($raw, $html);
        $this->assertStringStartsWith('Used', TicketPageReader::lines($html, 'label')[0] ?? '');
    }

    public function test_a_theme_change_after_sale_does_not_alter_the_issued_ticket_but_new_tickets_use_it(): void
    {
        // Sold under the default: the snapshot freezes purple-full at issuance.
        $this->assertSame('purple-full', $this->ticket->fresh()->theme_snapshot['theme']['key']);
        $this->assertStringContainsString('data-theme="purple-full"', $this->viewHtml());

        $this->setTheme(['theme' => 'white-red'])->assertOk();

        // The issued ticket keeps its sale-time theme everywhere it renders: the HTML view,
        // the ticket API, and the order PDF (white-red is a stub layout, so its ADMIT ONE strip
        // would show if the change leaked through).
        $this->assertStringContainsString('data-theme="purple-full"', $this->viewHtml($this->ticket->fresh()));
        $this->as($this->holder)->getJson("/api/tickets/{$this->ticket->public_code}")->assertOk()
            ->assertJsonPath('data.theme.key', 'purple-full');
        $order = Order::findOrFail($this->ticket->order_id);
        $pdf = $this->as($this->holder)->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        $this->assertStringNotContainsString('ADMIT ONE', (new PdfReader($pdf))->pages()[0]['text']);

        // A ticket sold after the change gets the new theme.
        $type = \App\Modules\Inventory\Models\TicketType::query()->where('event_id', $this->event->id)->firstOrFail();
        [$ticket2] = $this->paidTicket($type);
        $this->assertSame('white-red', $ticket2->fresh()->theme_snapshot['theme']['key']);
        $this->assertStringContainsString('data-theme="white-red"', $this->viewHtml($ticket2->fresh()));
    }

    public function test_a_ticket_without_a_snapshot_falls_back_to_the_live_theme(): void
    {
        // Tickets issued before snapshots existed have a NULL snapshot: they keep the old
        // behaviour and follow the event's live theme.
        DB::table('tickets')->where('id', $this->ticket->id)->update(['theme_snapshot' => null]);
        $this->setTheme(['theme' => 'white-red'])->assertOk();
        $this->assertStringContainsString('data-theme="white-red"', $this->viewHtml($this->ticket->fresh()));
    }

    public function test_only_an_admin_with_the_theme_grant_can_set_a_theme(): void
    {
        $url = "/api/organizer/events/{$this->event->id}/ticket-theme";
        // DECISION-5 (Brief E fix): theme create/change is moderator/admin/super-admin only.
        // The event's OWN organizer is refused too — the UI hides the save, and this gate
        // stops a direct API call from bypassing it.
        $this->as($this->host)->putJson($url, ['theme' => 'purple-stub'])->assertForbidden();
        $this->assertNull($this->event->fresh()->ticket_theme, 'the refused save did not land');
        $this->assertDatabaseHas('audit_logs', ['action' => 'ticket_theme', 'result' => 'denied', 'actor_user_id' => $this->host->id]);
        // Customers and other organizers are refused as before (organizer-scope check first).
        $this->as($this->holder)->putJson($url, ['theme' => 'purple-stub'])->assertForbidden();
        $other = $this->user(Role::ORGANIZER, $this->organizer('Rival')->id);
        $this->as($other)->putJson($url, ['theme' => 'purple-stub'])->assertForbidden();
        $this->as($other)->post($url.'/banner', ['banner' => $this->png(200, 200)], ['Accept' => 'application/json'])->assertForbidden();
        $this->as($other)->get($url.'/preview')->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'organizer.access_denied', 'actor_user_id' => $other->id]);
        // And the admin side still saves the same body.
        $this->as($this->admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-stub'])->assertOk();
        $this->assertSame('purple-stub', $this->event->fresh()->ticket_theme);

        // Holders only see their own ticket.
        $this->as($this->user(Role::CUSTOMER))->get("/api/tickets/{$this->ticket->public_code}/view")->assertNotFound();
    }

    public function test_preview_catalogue_audit_and_contrast(): void
    {
        $this->as($this->host)->getJson('/api/organizer/ticket-themes')->assertOk()->assertJsonCount(5, 'data.themes')
            ->assertJsonPath('data.custom.banner.max_kb', 3072); // raised 2048 → 3072: the sunset preset is ~2.1 MB
        $this->setTheme(['theme' => 'maroon-gold'])->assertOk();
        $preview = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")->assertOk()
            ->assertHeader('Content-Security-Policy')->getContent();
        $this->assertStringContainsString('data-theme="maroon-gold"', $preview);
        $this->assertStringContainsString('not a ticket', $preview);

        $rows = collect($this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/activity")->json('data'));
        $this->assertSame('maroon-gold', $rows->firstWhere('action', 'event.ticket_theme_updated')['metadata']['theme']);

        // Any colour gets readable text on it (WCAG AA, 4.5:1).
        mt_srand(7);
        for ($i = 0; $i < 300; $i++) {
            $hex = sprintf('#%06X', mt_rand(0, 0xFFFFFF));
            $this->assertGreaterThanOrEqual(4.5, TicketThemes::contrast($hex, TicketThemes::readableOn($hex)), $hex);
        }
        foreach (array_keys(TicketThemes::builtIn()) as $key) {
            $t = TicketThemes::resolve($key, null);
            $this->assertGreaterThanOrEqual(4.5, TicketThemes::contrast($t['primary'], $t['on_primary']), $key);
        }
    }

    public function test_a_host_without_gd_gets_a_clean_422_for_uploads(): void
    {
        $this->app->instance(BannerStore::class, new BannerStore(gdAvailable: false));
        $this->as($this->host)->post("/api/organizer/events/{$this->event->id}/ticket-theme/banner", ['banner' => $this->png(300, 300)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('banner');
        $this->assertNull($this->event->fresh()->ticket_banner_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
        // Rendering never needs GD (SVG on the web, QrPng for email).
        $this->assertStringContainsString('<svg', $this->viewHtml());
    }

    /** H-I1 ("image upload messy"): every refusal names the actual problem, never a raw error. */
    public function test_image_upload_failures_name_the_problem(): void
    {
        $url = "/api/organizer/events/{$this->event->id}/ticket-theme/banner";
        $gif = $this->fakeFile('a.gif', 'image/gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
        $this->as($this->host)->post($url, ['banner' => $gif], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.banner.0', 'The file is a GIF image — only PNG, JPEG and WebP are accepted.');
        // Oversize: the message names the file's real size, not just the limit.
        $this->as($this->host)->post($url, ['banner' => $this->png(100, 100, str_repeat('x', 3100 * 1024))], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.banner.0', 'The image is 3 MB — it must be at most 3072 KB.');
        // Dimensions: the message names the image's real pixel size.
        $this->as($this->host)->post($url, ['banner' => $this->png(20, 20)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.banner.0', 'The image is 20×20 pixels — each side must be between 64 and 4000 pixels.');
        $this->as($this->host)->post($url, ['banner' => $this->png(4100, 100)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.banner.0', 'The image is 4100×100 pixels — each side must be between 64 and 4000 pixels.');
        // Not an image at all, and no file at all: plain words, never a bare field name.
        $this->as($this->host)->post($url, ['banner' => $this->fakeFile('evil.png', 'image/png', '<?php system($_GET[1]);')], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.banner.0', 'The file is not a PNG, JPEG or WebP image.');
        $this->as($this->host)->post($url, [], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.banner.0', 'No image was received. Choose a PNG, JPEG or WebP image and try again.');
        // An interrupted upload is not a size problem.
        $good = $this->png(200, 200);
        $partial = new UploadedFile((string) $good->getRealPath(), 'logo.png', 'image/png', UPLOAD_ERR_PARTIAL, true);
        $this->as($this->host)->post($url, ['banner' => $partial], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.banner.0', 'The upload was interrupted before the whole image arrived. Please try uploading it again.');
        // A PNG whose header is fine but whose data is truncated: the decode failure names the format.
        $bytes = (string) file_get_contents((string) $good->getRealPath());
        $truncated = $this->fakeFile('logo.png', 'image/png', substr($bytes, 0, 60));
        $this->as($this->host)->post($url, ['banner' => $truncated], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.banner.0', 'The PNG image could not be read — it may be damaged. Try a different file.');
        $this->assertNull($this->event->fresh()->ticket_banner_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /** H-I1: WebP is accepted where the server supports it, and the background path shares the messages. */
    public function test_webp_banner_is_accepted_and_background_failures_name_the_problem(): void
    {
        $url = "/api/organizer/events/{$this->event->id}/ticket-theme/banner";
        $this->as($this->host)->post($url, ['banner' => $this->webp(800, 400)], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.has_banner', true);
        $this->assertMatchesRegularExpression('#^ticket-banners/'.$this->event->id.'/[A-Za-z0-9]{32}\\.webp$#', (string) $this->event->fresh()->ticket_banner_path);

        $bg = "/api/admin/events/{$this->event->id}/ticket-theme/background";
        $gif = $this->fakeFile('a.gif', 'image/gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
        $this->as($this->admin)->post($bg, ['background' => $gif], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.background.0', 'The file is a GIF image — only PNG, JPEG and WebP are accepted.');
        $this->as($this->admin)->post($bg, [], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.background.0', 'No image was received. Choose a PNG, JPEG or WebP image and try again.');
    }

    /** H-I1: the stored copy keeps the uploaded aspect ratio — scaled down, never cover-cropped. */
    public function test_a_wide_banner_keeps_its_aspect_ratio_when_stored(): void
    {
        $this->as($this->host)->post("/api/organizer/events/{$this->event->id}/ticket-theme/banner", ['banner' => $this->png(2400, 600)], ['Accept' => 'application/json'])
            ->assertCreated();
        $path = (string) $this->event->fresh()->ticket_banner_path;
        $info = @getimagesizefromstring((string) Storage::disk('local')->get($path));
        $this->assertSame([1200, 300], [$info[0], $info[1]], '2400x600 scaled to the 1200 store width keeps 4:1, not cropped');
    }

    public function test_later_terms_edit_does_not_change_an_issued_tickets_terms(): void
    {
        // Portal QA #6 (Phase 6): T&Cs freeze in the ticket snapshot at sale, like the theme.
        DB::table('events')->where('id', $this->event->id)->update(['terms' => "Frozen line one\nFrozen line two"]);
        $type = TicketType::query()->where('event_id', $this->event->id)->firstOrFail();
        [$ticket] = $this->paidTicket($type);

        // The ticket was sold with the frozen terms.
        $this->assertSame("Frozen line one\nFrozen line two", $ticket->fresh()->theme_snapshot['terms']);

        // The admin edits the event's terms afterwards.
        DB::table('events')->where('id', $this->event->id)->update(['terms' => 'Changed line']);

        // The PDF entry pass still carries the frozen terms, not the edited ones.
        $order = Order::findOrFail($ticket->order_id);
        $pass = app(EntryPassBuilder::class)->forOrder($order);
        $this->assertNotNull($pass);
        $this->assertStringContainsString('Frozen line one', $pass->terms ?? '');
        $this->assertStringNotContainsString('Changed line', $pass->terms ?? '');

        // The on-screen ticket shows the frozen lines too (it is drawn from that same pass).
        $terms = TicketPageReader::lines(app(TicketRenderer::class)->render($ticket->fresh()), 'terms.item');
        $this->assertSame(['Frozen line one', 'Frozen line two'], $terms);
    }

    public function test_a_ticket_whose_snapshot_predates_terms_falls_back_to_the_live_terms(): void
    {
        // A snapshot from before the freeze has no 'terms' key: live terms apply, like the theme fallback.
        $snapshot = $this->ticket->fresh()->theme_snapshot ?? [];
        unset($snapshot['terms']);
        DB::table('tickets')->where('id', $this->ticket->id)->update(['theme_snapshot' => json_encode($snapshot)]);
        DB::table('events')->where('id', $this->event->id)->update(['terms' => 'Live line one']);

        $this->assertSame(['Live line one'], TicketPageReader::lines(app(TicketRenderer::class)->render($this->ticket->fresh()), 'terms.item'));
    }
}
