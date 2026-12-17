<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\EntryPass\EntryPassBackdrop;
use App\Modules\Tickets\EntryPass\EntryPassTicket;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\EntryPassPdfRenderer;
use App\Modules\Tickets\Themes\TicketThemes;
use App\Support\Pdf\PdfDocument;
use App\Support\Qr\QrPng;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\PdfReader;
use Tests\Support\QrImageReader;
use Tests\TestCase;

/**
 * Phase 6 (Brief D, FINAL A4 SPEC): the REAL PDF entry pass of a ticket with a full-page background.
 *
 * Checked on the actual generated PDF, not the HTML preview: one A4 page per ticket; layer 1 (the
 * background) is the first thing drawn and covers the whole page; layer 2 (the glass veil) lightens the
 * ticket area by exactly the frozen opacity while the margins keep the raw artwork (Brief I: the veil is a
 * true translucent white fill over the artwork now, not baked into it — PdfDocument has transparency, and
 * the on-screen page paints the very same fill); the header sits on the
 * background with no solid panel over it; the info is readable (contrast guard); the footer and the
 * "Ticketing Partner: Tickabo" line are on the page; nothing is cut — with a long holder name, a long event
 * title and the full ten-item terms. Per-category backgrounds follow the frozen snapshot, and a theme or
 * background change after purchase never alters an issued ticket.
 */
final class LayeredEntryPassPdfTest extends TestCase
{
    use RefreshDatabase;

    /** The ten standard terms from the five designs. */
    private const TERMS = [
        'One ticket admits one person only.',
        'Age limit: 16+. Valid ticket and photo ID required.',
        'Tickets are non-transferable, non-refundable & non-resalable.',
        'Weapons, alcohol, drugs, tobacco/vapes, outside food & drinks are prohibited.',
        'Bags, power banks, chargers & Bluetooth speakers are not allowed.',
        'Security checks may be conducted at entry.',
        'No refund unless the event is cancelled.',
        'Management reserves the right to refuse entry or remove anyone causing disturbance or posing a security risk.',
        'CCTV, photography and videography will be in operation at the venue.',
        'Tickabo is responsible only for ticketing services. All event-related matters, including event management and decisions, are the responsibility of the Event Management Company.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_real_order_pdf_has_one_a4_page_with_the_background_over_the_whole_page_and_the_glass_veil(): void
    {
        [$event, $type] = $this->eventWithType('purple-stub', 'VIP');
        $this->setBackground($event, [40, 10, 90]);
        $this->setDisplay($event, ['glass_opacity' => 20]);
        $owner = $this->user(Role::CUSTOMER);
        $order = $this->paidOrder($owner, [$type->id => 1]);

        $pdf = $this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();

        $this->assertSame(1, preg_match_all('#/Type /Page\b(?!s)#', $pdf), 'exactly one page for one ticket');
        $this->assertStringContainsString('/MediaBox [0 0 595.28 841.89]', $pdf, 'A4');
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(1, $pages);
        $page = $pages[0];

        // Layer 1: the first operator of the page places an image over the whole page (no solid page fill first).
        $this->assertMatchesRegularExpression('#^q 595\.28 0 0 841\.89 0 0 cm /Im\d+ Do Q\n#', $page['content']);
        $this->assertStringNotContainsString('0 0 595.28 841.89 re f', $page['content'], 'no solid panel covers the page');
        $backdrop = $this->imageOfSize($page, EntryPassBackdrop::WIDTH_PX, EntryPassBackdrop::HEIGHT_PX);
        $this->assertNotNull($backdrop, 'the full-page backdrop is embedded at page aspect');
        $img = imagecreatefromstring(PdfReader::imageAsPng($backdrop));

        // Layer 1 is the raw artwork, edge to edge: nothing is baked into it any more.
        $this->assertRgbNear([40, 10, 90], $this->pixelAt($img, 8, 420), 2, 'side margin: the artwork');
        $this->assertRgbNear([40, 10, 90], $this->pixelAt($img, 60, 40), 2, 'header area: the same artwork');
        // Layer 2: the second thing drawn is the glass veil — white at exactly the frozen 20%, over the
        // ticket area only (inside the 10 mm margins), so the margins keep the raw artwork.
        $this->assertMatchesRegularExpression('#^q [^\n]+ Do Q\nq /(GS\d+) gs 1 1 1 rg 28\.35 813\.54 m 566\.93 813\.54 l 566\.93 28\.35 l 28\.35 28\.35 l 28\.35 813\.54 l h f Q\n#', $page['content']);
        $this->assertStringContainsString('<< /Type /ExtGState /ca 0.2 /CA 1 >>', $pdf, 'the veil is a 20% fill');
        // Layer 3: the header and the stub are outlines on the background, never a solid panel over it.
        // (The header's shape starts at 39.15 / 813.54: the left margin plus its corner radius, on the top margin.)
        $this->assertMatchesRegularExpression('#RG 0\.75 w 39\.15 813\.54 m [^\n]* S\n#', $page['content'], 'the header outline is drawn');
        $this->assertDoesNotMatchRegularExpression('#39\.15 813\.54 m [^\n]*(?: f|/Sh\d+ sh)\b#', $page['content'], 'no solid or gradient header panel');

        // The ticket info, the server QR and the branding are on the page.
        $text = $page['text'];
        foreach (['VIP - ENTRY PASS - 1 of 1', 'TICKET ID', 'ORDER ID', $order->public_code, 'ADMIT ONE', 'Terms & Conditions', 'Ticketing Partner:', 'Tickabo'] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        $ticket = Ticket::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertStringContainsString($ticket->public_code, $text);
        $qrs = array_values(array_filter($page['images'], fn ($i) => $i['width'] === $i['height'] && $i['colors'] === 1));
        $this->assertCount(2, $qrs, 'the stub QR and the terms QR');
        $credential = $this->actingAs($owner, 'sanctum')->getJson('/api/tickets/'.$ticket->public_code)->json('data.qr.value');
        $this->assertSame($credential, QrImageReader::decode(PdfReader::imageAsPng($qrs[0])));
        // Contrast guard: the title over the dark artwork is white.
        $this->assertSame('#FFFFFF', $this->titleColour($page, 'Dhaka Live'));
    }

    public function test_long_names_long_title_and_the_full_terms_fit_on_one_page_with_nothing_cut_or_off_page(): void
    {
        foreach (['purple-stub', 'purple-full', 'maroon-gold', 'red-black', 'white-red'] as $key) {
            foreach ([false, true] as $withBanner) {
                $pass = $this->pass(TicketThemes::resolve($key, null), $this->solidPng(2480, 3508, [30, 30, 60]), 12, $withBanner,
                    holder: 'Mohammad Abdur Rahman Chowdhury Khandaker Siddiqui of Old Dhaka Bangladesh',
                    title: 'Dhaka International Rock & Folk Festival 2026 with Special Guests, an Unusually Long Opening Ceremony and a Closing Night Gala');
                $pdf = (new EntryPassPdfRenderer)->render($pass);
                $label = $key.($withBanner ? ' + banner' : '');
                $pages = (new PdfReader($pdf))->pages();
                $this->assertCount(2, $pages, $label.': one page per ticket, no extra page');
                foreach ($pages as $i => $page) {
                    $text = $page['text'];
                    foreach (self::TERMS as $term) {
                        // Every term is printed in full (wrapped lines joined back).
                        $flat = preg_replace('/\s+/', ' ', str_replace(["\n   ", "\n"], ' ', $text));
                        $this->assertStringContainsString($term, (string) $flat, "{$label} p".($i + 1).': term printed in full');
                    }
                    $termsText = substr($text, (int) strpos($text, 'Terms & Conditions'));
                    $termsOnly = substr($termsText, 0, (int) strpos($termsText, 'Show this QR'));
                    $this->assertStringNotContainsString(' ...', $termsOnly, $label.': no term cut');
                    $this->assertStringNotContainsString('…', $termsOnly, $label.': no term cut');
                    $this->assertStringContainsString('ENTRY PASS - '.($i + 1).' of 2', $text);
                    $this->assertStringContainsString('Ticketing Partner:', $text);
                    $ys = [];
                    foreach ($page['ops'] as $op) {
                        $this->assertGreaterThanOrEqual(0, $op['x'], $label);
                        $this->assertLessThan(PdfDocument::A4_WIDTH, $op['x'], $label.': '.$op['text']);
                        $this->assertGreaterThan(14, $op['y'], $label.': '.$op['text'].' stays above the bottom edge');
                        $this->assertLessThan(PdfDocument::A4_HEIGHT, $op['y'], $label);
                        $ys[$op['text']] = $op['y'];
                    }
                    // The last term line sits above the footer strip, and the partner line is the lowest text.
                    $lastTerm = null;
                    foreach ($page['ops'] as $op) {
                        if (str_contains($op['text'], 'Event Management Company') || str_contains($op['text'], 'Company.')) {
                            $lastTerm = $op['y'];
                        }
                    }
                    $this->assertNotNull($lastTerm, $label);
                    $this->assertGreaterThan($ys['Ticketing Partner: '] + 30, $lastTerm, $label.': terms end above the footer');
                    // Under the partner line sits only the small theme line (Brief I: the preview's footer,
                    // whole), on the bottom margin: the content fills the sheet from margin to margin.
                    $small = array_values(array_filter($page['ops'], fn (array $op) => str_contains($op['text'], 'Valid once.')))[0] ?? null;
                    $this->assertNotNull($small, $label.': the small footer line is printed');
                    $this->assertSame(min(array_values($ys)), $small['y'], $label.': the small line is the lowest text');
                    $this->assertGreaterThan($small['y'], $ys['Ticketing Partner: '], $label.': the partner line is just above it');
                    $this->assertEqualsWithDelta(28.35, $small['y'], 4.0, $label.': the footer sits on the 10 mm bottom margin');
                    // A long holder name wraps inside its cell and never runs past the page.
                    $this->assertStringContainsString('Mohammad Abdur Rahman', $text);
                    foreach ($page['ops'] as $op) {
                        if (str_contains($op['text'], 'Mohammad')) {
                            $this->assertLessThan(PdfDocument::A4_WIDTH / 2, $op['x'], $label.': the name starts in its own (left) cell');
                        }
                    }
                }
            }
        }
    }

    public function test_contrast_guard_never_prints_white_on_a_white_background_even_when_white_is_chosen(): void
    {
        $theme = TicketThemes::resolve('white-red', null);
        $theme['display_options'] = ['text_color' => 'white'];
        $pdf = (new EntryPassPdfRenderer)->render($this->pass($theme, $this->solidPng(800, 1131, [250, 250, 250]), 12, false));
        // Text that sits straight on the artwork: the header title, the notice under the grid, the partner line.
        $page = (new PdfReader($pdf))->pages()[0];
        $this->assertSame('#000000', $this->titleColour($page, 'Sample Night'), 'the title is black on the light background');
        foreach (['The entry pass is not transferable', 'Ticketing Partner: '] as $needle) {
            $this->assertSame('#000000', $this->titleColour($page, $needle), '"'.$needle.'": white was chosen, but it flips to black on the light background');
        }

        $theme['display_options'] = ['text_color' => 'black'];
        $dark = (new PdfReader((new EntryPassPdfRenderer)->render($this->pass($theme, $this->solidPng(800, 1131, [10, 10, 10]), 0, false))))->pages()[0];
        $this->assertSame('#FFFFFF', $this->titleColour($dark, 'Sample Night'), 'the title is white on the dark background');
        foreach (['The entry pass is not transferable', 'Ticketing Partner: '] as $needle) {
            $this->assertSame('#FFFFFF', $this->titleColour($dark, $needle), '"'.$needle.'": black flips to white on black');
        }
    }

    /** The colour of the first text line that starts with $text (#RRGGBB), or null when the page has none. */
    private function titleColour(array $page, string $text): ?string
    {
        foreach ($page['ops'] as $op) {
            if (str_starts_with($op['text'], $text)) {
                return $op['colour'];
            }
        }

        return null;
    }

    public function test_the_background_is_embedded_once_for_a_multi_ticket_order(): void
    {
        $pdf = (new EntryPassPdfRenderer)->render($this->pass(TicketThemes::resolve('purple-stub', null), $this->solidPng(800, 1131, [60, 20, 90]), 12, true));
        $this->assertSame(1, preg_match_all('#/Width '.EntryPassBackdrop::WIDTH_PX.' /Height '.EntryPassBackdrop::HEIGHT_PX.'#', $pdf), 'one backdrop object shared by both pages');
        $this->assertSame(1, preg_match_all('#/Width 1200 /Height 533#', $pdf), 'one header artwork object shared by both pages');
    }

    public function test_per_category_backgrounds_follow_each_tickets_frozen_snapshot_in_a_mixed_order(): void
    {
        [$event, $general] = $this->eventWithType('purple-stub', 'General');
        $vip = TicketType::create(['event_id' => $event->id, 'name' => 'VIP', 'price_minor' => 250000, 'currency' => 'BDT',
            'total_quantity' => 10, 'max_per_order' => 10, 'status' => 'on_sale']);
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($admin, 'sanctum')->post("/api/admin/events/{$event->id}/ticket-theme/background",
            ['background' => $this->upload([200, 30, 30])], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($admin, 'sanctum')->post("/api/admin/events/{$event->id}/ticket-theme/background",
            ['background' => $this->upload([20, 160, 60]), 'class' => 'VIP'], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/events/{$event->id}/ticket-theme",
            ['theme' => 'white-red', 'class' => 'VIP', 'glass_opacity' => 0])->assertOk();

        $owner = $this->user(Role::CUSTOMER);
        $order = $this->paidOrder($owner, [$general->id => 1, $vip->id => 1]);
        $pdf = $this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(2, $pages);
        $byTier = [];
        foreach ($pages as $page) {
            $tier = str_contains($page['text'], 'VIP - ENTRY PASS') ? 'VIP' : 'General';
            $byTier[$tier] = imagecreatefromstring(PdfReader::imageAsPng($this->imageOfSize($page, EntryPassBackdrop::WIDTH_PX, EntryPassBackdrop::HEIGHT_PX)));
            $byTier[$tier.'-content'] = $page['content'];
        }
        $this->assertRgbNear([200, 30, 30], $this->pixelAt($byTier['General'], 8, 420), 3, 'General page: the event background');
        $this->assertRgbNear([20, 160, 60], $this->pixelAt($byTier['VIP'], 8, 420), 3, 'VIP page: the VIP background');
        $this->assertRgbNear([20, 160, 60], $this->pixelAt($byTier['VIP'], 60, 40), 3, 'VIP design saved with no glass');
        $this->assertStringContainsString(PdfReader::fill('#DC2626'), $byTier['VIP-content'], 'the VIP page uses the VIP design (White & Red primary)');
        $this->assertStringNotContainsString(PdfReader::fill('#DC2626'), $byTier['General-content'], 'the General page keeps the event design');
    }

    public function test_a_theme_or_background_change_after_purchase_never_alters_an_issued_ticket(): void
    {
        [$event, $type] = $this->eventWithType('maroon-gold', 'General');
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($admin, 'sanctum')->post("/api/admin/events/{$event->id}/ticket-theme/background",
            ['background' => $this->upload([200, 30, 30])], ['Accept' => 'application/json'])->assertCreated();
        $soldWith = TicketThemes::backgroundPath($event->fresh()->ticket_theme_colors);
        $owner = $this->user(Role::CUSTOMER);
        $order = $this->paidOrder($owner, [$type->id => 1]);
        $before = $this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();

        // After the sale: a new background, a different theme and another glass level; then the background is removed.
        $this->actingAs($admin, 'sanctum')->post("/api/admin/events/{$event->id}/ticket-theme/background",
            ['background' => $this->upload([20, 40, 200])], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/events/{$event->id}/ticket-theme",
            ['theme' => 'white-red', 'glass_opacity' => 70, 'text_color' => 'black'])->assertOk();
        $after = $this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        $this->assertSame($before, $after, 'the issued ticket renders byte-for-byte as sold');
        $this->assertTrue(Storage::disk('local')->exists($soldWith), 'the image it was sold with is kept');

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/events/{$event->id}/ticket-theme/background")->assertOk();
        $this->assertSame($before, $this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->getContent(),
            'still unchanged after the background is removed');

        // A ticket sold now gets the new look.
        $later = $this->paidOrder($this->user(Role::CUSTOMER), [$type->id => 1]);
        $laterPdf = (new PdfReader($this->actingAs($later->user_id ? User::find($later->user_id) : $owner, 'sanctum')
            ->get('/api/orders/'.$later->public_code.'/tickets.pdf')->assertOk()->getContent()))->pages()[0];
        $this->assertNull($this->imageOfSize($laterPdf, EntryPassBackdrop::WIDTH_PX, EntryPassBackdrop::HEIGHT_PX), 'the background was removed before this sale');
        $this->assertStringContainsString(PdfReader::fill('#DC2626'), $laterPdf['content'], 'and it uses the new theme');
    }

    public function test_an_unused_background_is_still_deleted_when_replaced(): void
    {
        [$event] = $this->eventWithType('purple-stub', 'General');
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($admin, 'sanctum')->post("/api/admin/events/{$event->id}/ticket-theme/background",
            ['background' => $this->upload([1, 2, 3])], ['Accept' => 'application/json'])->assertCreated();
        $first = TicketThemes::backgroundPath($event->fresh()->ticket_theme_colors);
        $this->actingAs($admin, 'sanctum')->post("/api/admin/events/{$event->id}/ticket-theme/background",
            ['background' => $this->upload([4, 5, 6])], ['Accept' => 'application/json'])->assertCreated();
        $this->assertFalse(Storage::disk('local')->exists($first), 'no ticket was sold with it, so it is removed');
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{0: Event, 1: TicketType} */
    private function eventWithType(string $theme, string $typeName): array
    {
        [$event, , $type] = $this->publishedEvent();
        $type->update(['name' => $typeName]);
        $event->forceFill(['ticket_theme' => $theme])->save();

        return [$event->fresh(), $type->fresh()];
    }

    private function setBackground(Event $event, array $rgb): void
    {
        $path = 'ticket-backgrounds/'.$event->id.'/'.Str::random(32).'.png';
        Storage::disk('local')->put($path, $this->solidPng(1240, 1754, $rgb));
        $colors = is_array($event->ticket_theme_colors) ? $event->ticket_theme_colors : [];
        $event->forceFill(['ticket_theme_colors' => ['background_path' => $path] + $colors])->save();
    }

    private function setDisplay(Event $event, array $options): void
    {
        $colors = is_array($event->fresh()->ticket_theme_colors) ? $event->fresh()->ticket_theme_colors : [];
        $event->forceFill(['ticket_theme_colors' => $options + $colors])->save();
    }

    private function paidOrder(User $owner, array $lines): Order
    {
        $order = app(\App\Modules\Orders\Services\OrderService::class)->create($owner, $lines);
        $this->payCallback($order)->assertOk();

        return $order->fresh();
    }

    private function pass(array $theme, string $background, int $glass, bool $banner, string $holder = 'Rahim Uddin', string $title = 'Sample Night'): EntryPass
    {
        $qr = QrPng::render('TICKABO-TEST-NOT-A-TICKET');
        $bannerPng = $banner ? $this->solidPng(1200, 533, [120, 40, 160]) : null;

        return new EntryPass('OR-LAYER001', $holder, '+880 1711-000000', $title,
            'Bashundhara International Convention City, Hall 4, Kuril, Dhaka', 'Saturday, 26 September 2026, 2:00 PM (Asia/Dhaka)',
            implode("\n", self::TERMS),
            [new EntryPassTicket('TK-LAYER001', 'VIP', 'Gate 2', $qr), new EntryPassTicket('TK-LAYER002', 'VIP', 'Gate 2', $qr)],
            $theme, $bannerPng, '26 Sep 2026, 2:00 PM (Asia/Dhaka)', 'Dhaka',
            EntryPassBackdrop::flatten($background, 'cover', 'center', '#000000'), $glass);
    }

    private function solidPng(int $w, int $h, array $rgb): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefilledrectangle($img, 0, 0, $w, $h, imagecolorallocate($img, ...$rgb));
        ob_start();
        imagepng($img);
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    private function upload(array $rgb): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bg').'.png';
        file_put_contents($path, $this->solidPng(620, 877, $rgb));

        return new UploadedFile($path, 'background.png', 'image/png', null, true);
    }

    private function imageOfSize(array $page, int $w, int $h): ?array
    {
        foreach ($page['images'] as $image) {
            if ($image['width'] === $w && $image['height'] === $h) {
                return $image;
            }
        }

        return null;
    }

    /** The backdrop pixel under a point given in PDF points from the top-left. */
    private function pixelAt($img, float $xPt, float $yPt): array
    {
        $scale = imagesx($img) / PdfDocument::A4_WIDTH;
        $c = imagecolorat($img, (int) round($xPt * $scale), (int) round($yPt * $scale));

        return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
    }

    private function assertRgbNear(array $expected, array $actual, int $tolerance, string $message): void
    {
        foreach ([0, 1, 2] as $i) {
            $this->assertEqualsWithDelta($expected[$i], $actual[$i], $tolerance, $message.' ('.json_encode($actual).')');
        }
    }
}
