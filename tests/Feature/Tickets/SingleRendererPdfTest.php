<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\EntryPass\EntryPassTicket;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\EntryPassPdfRenderer;
use App\Modules\Tickets\Services\TicketRenderer;
use App\Modules\Tickets\Themes\TicketThemes;
use App\Support\Pdf\PdfDocument;
use App\Support\Qr\QrPng;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PdfReader;
use Tests\Support\TicketPageReader;
use Tests\TestCase;

/**
 * Brief H, H-B1 — PDF vs preview, ONE renderer (plus the H-A2 gaps folded in: G2 `fit`,
 * G3 page size, G4 Rules text). Asserted on the real generated PDF, not the HTML preview.
 * Brief I made the claim true: there is one renderer now (TicketPageComposer), not one
 * view-model feeding two — see Tests\Feature\BriefI\TicketSameToSameTest for the parity
 * proof. These tests keep asserting what the PDF must show —
 * title on the artwork with the season / tagline / artists lines and the date pill, the
 * PRICE cell, the full standard ten terms (never the generic line, never cut), and the
 * chosen paper size. Header lines come from the event's columns, frozen at sale.
 */
final class SingleRendererPdfTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private Event $event;

    private TicketType $type;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $org = $this->organizer('Dhaka Live');
        [$this->event, , $this->type] = $this->publishedEvent($org);
        $this->admin = $this->user(Role::SUPER_ADMIN);
        $this->owner = $this->user(Role::CUSTOMER);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function paidOrder(User $owner, array $lines): Order
    {
        $order = app(OrderService::class)->create($owner, $lines);
        $this->payCallback($order)->assertOk();

        return $order->fresh();
    }

    private function downloadPdf(Order $order): string
    {
        return $this->as($this->owner)->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
    }

    private function solidPng(int $w, int $h, array $rgb = [120, 40, 160]): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefilledrectangle($img, 0, 0, $w, $h, imagecolorallocate($img, ...$rgb));
        ob_start();
        imagepng($img);
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    private function pass(array $theme, ?string $bannerPng = null, ?string $terms = null, string $pageSize = 'A4'): EntryPass
    {
        $qr = QrPng::render('TICKABO-TEST-NOT-A-TICKET');

        return new EntryPass('OR-SINGLE01', 'Rahim Uddin', '+880 1711-000000', 'Sample Night',
            'Bashundhara Hall, Dhaka', 'Saturday, 5 December 2026, 7:00 PM (Asia/Dhaka)', $terms,
            [new EntryPassTicket('TK-SINGLE01', 'General', 'Gate A', $qr, null, '৳500')],
            $theme, $bannerPng, '5 Dec 2026, 7:00 PM (Asia/Dhaka)', 'Dhaka', null, 12,
            null, null, null, '5 DEC • 2026', $pageSize);
    }

    private function datePill(): string
    {
        $d = Carbon::parse($this->event->starts_at)->setTimezone('Asia/Dhaka');

        return mb_strtoupper($d->format('M j').' • '.$d->format('Y'));
    }

    // ------------------------------------------------------------ header lines + pill + price

    public function test_real_pdf_draws_the_stored_header_lines_the_date_pill_and_the_price_cell(): void
    {
        $this->event->forceFill(['season_line' => 'SEASON 01', 'tagline' => 'A night under the lights', 'artists_line' => 'Artist One • Artist Two'])->save();
        $order = $this->paidOrder($this->owner, [$this->type->id => 1]);

        $pdf = $this->downloadPdf($order);
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(1, $pages, 'one page for one ticket');
        $text = $pages[0]['text'];

        // The header lines, exactly as the preview shows them.
        foreach (['SEASON 01', 'A night under the lights', 'Artist One • Artist Two', 'with'] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        // The date pill: short date only, no time or timezone.
        $this->assertStringContainsString($this->datePill(), $text);
        // The PRICE cell the preview has (the old CITY cell is gone).
        $this->assertStringContainsString('PRICE', $text);
        // ৳ is drawn with the embedded Bengali font (a TJ glyph array), so it
        // never appears in the reader's Tj-only page text; the ops carry the
        // real character via /ActualText, in draw order, next to the digits.
        $opsText = implode('', array_column($pages[0]['ops'], 'text'));
        $this->assertStringContainsString('৳500', $opsText);
        $this->assertStringNotContainsString('CITY', $text);
        // The gate cell stays (OD-049): the preview's price does not cost the gate.
        $this->assertStringContainsString('GATE', $text);

        // Title above the pill in the header (PdfReader ops use PDF-native y:
        // it grows upward from the bottom, so the higher text has the larger y).
        // The title is drawn twice (in the header, and inside the footer strip's line) — the
        // header one is the run in the title face (F10, serif bold italic).
        $titleY = null;
        $pillY = null;
        foreach ($pages[0]['ops'] as $op) {
            if ($op['text'] === 'Dhaka Live' && $op['font'] === 'F10' && $titleY === null) {
                $titleY = $op['y'];
            }
            if ($op['text'] === $this->datePill() && $pillY === null) {
                $pillY = $op['y'];
            }
        }
        $this->assertNotNull($titleY, 'the title is drawn');
        $this->assertNotNull($pillY, 'the pill is drawn');
        $this->assertGreaterThan($pillY, $titleY, 'the title sits above the date pill');
    }

    public function test_real_pdf_shows_no_header_lines_when_the_event_has_none(): void
    {
        $order = $this->paidOrder($this->owner, [$this->type->id => 1]);
        $text = (new PdfReader($this->downloadPdf($order)))->pages()[0]['text'];

        // No sample values leak onto a real ticket.
        foreach (['SEASON 01', 'A night under the lights', 'Artist One'] as $needle) {
            $this->assertStringNotContainsString($needle, $text);
        }
        // The pill still renders (it comes from the event date, not the stored lines).
        $this->assertStringContainsString($this->datePill(), $text);
    }

    public function test_header_lines_and_page_size_are_frozen_at_sale(): void
    {
        $this->event->forceFill(['season_line' => 'SEASON 01', 'tagline' => 'A night under the lights'])->save();
        $order = $this->paidOrder($this->owner, [$this->type->id => 1]);
        $before = $this->downloadPdf($order);

        // After the sale: new lines, a new page size — the issued ticket must not move.
        $this->event->forceFill(['season_line' => 'SEASON 99', 'tagline' => 'Changed later', 'artists_line' => 'Someone Else'])->save();
        $this->as($this->admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-full', 'page_size' => 'A3'])->assertOk();

        $this->assertSame($before, $this->downloadPdf($order), 'an issued ticket renders as sold');
        $this->assertStringContainsString('SEASON 01', (new PdfReader($before))->pages()[0]['text']);
    }

    public function test_admin_can_edit_the_header_lines_and_an_organizer_cannot(): void
    {
        $this->as($this->admin)->putJson("/api/admin/events/{$this->event->id}/ticket-header-lines",
            ['season_line' => 'SEASON 02', 'tagline' => 'Winter night', 'artists_line' => 'Solo Act'])->assertOk()
            ->assertJsonPath('data.header_lines.season', 'SEASON 02')
            ->assertJsonPath('data.header_lines.tagline', 'Winter night')
            ->assertJsonPath('data.header_lines.artists', 'Solo Act');
        $this->assertSame('SEASON 02', $this->event->fresh()->season_line);

        // Empty clears a line back to "nothing renders".
        $this->as($this->admin)->putJson("/api/admin/events/{$this->event->id}/ticket-header-lines",
            ['season_line' => '', 'tagline' => null, 'artists_line' => null])->assertOk();
        $this->assertNull($this->event->fresh()->season_line);

        $this->as($this->admin)->putJson("/api/admin/events/{$this->event->id}/ticket-header-lines",
            ['season_line' => str_repeat('x', 61)])->assertUnprocessable();

        $host = $this->user(Role::ORGANIZER, $this->event->organizer_id);
        $this->as($host)->putJson("/api/admin/events/{$this->event->id}/ticket-header-lines",
            ['season_line' => 'SEASON 03'])->assertForbidden();
    }

    public function test_html_preview_and_real_ticket_agree_on_the_stored_header_lines(): void
    {
        $this->event->forceFill(['season_line' => 'SEASON 01', 'tagline' => 'A night under the lights', 'artists_line' => 'Artist One • Artist Two'])->save();
        [$ticket] = $this->paidTicket($this->type, $this->owner);

        $html = app(TicketRenderer::class)->render($ticket);
        foreach (['SEASON 01', 'A night under the lights', 'Artist One • Artist Two'] as $needle) {
            $this->assertStringContainsString($needle, $html, 'HTML ticket shows the stored lines');
        }

        // And the preview shows them too (not the samples) when the event has them stored.
        $preview = app(TicketRenderer::class)->preview($this->event->fresh());
        $this->assertStringContainsString('SEASON 01', $preview);
        $this->assertStringContainsString('A night under the lights', $preview);
    }

    public function test_stub_pdf_prints_the_ticket_number_in_the_stub(): void
    {
        $this->event->forceFill(['ticket_theme' => 'purple-stub'])->save();
        $order = $this->paidOrder($this->owner, [$this->type->id => 1]);
        $ticket = Ticket::query()->where('order_id', $order->id)->firstOrFail();
        $text = (new PdfReader($this->downloadPdf($order)))->pages()[0]['text'];

        $this->assertGreaterThanOrEqual(2, substr_count($text, $ticket->public_code), 'stub + TICKET ID cell');
        $this->assertStringContainsString('ADMIT ONE', $text);
    }

    // ------------------------------------------------------------ G4: one Rules text

    public function test_pdf_without_custom_terms_prints_the_standard_ten_like_the_html_ticket(): void
    {
        $order = $this->paidOrder($this->owner, [$this->type->id => 1]);
        $text = (new PdfReader($this->downloadPdf($order)))->pages()[0]['text'];

        foreach (TicketRenderer::STANDARD_TERMS as $term) {
            $flat = (string) preg_replace('/\s+/', ' ', $text);
            $this->assertStringContainsString($term, $flat, 'standard term in the PDF: '.$term);
        }
        $this->assertStringNotContainsString('Entry is subject to', $text, 'the old generic line is gone');
    }

    public function test_long_custom_terms_print_in_full_on_one_page_without_truncation(): void
    {
        $terms = 'No re-entry. '.str_repeat('Doors close at 9 PM; latecomers wait for a break. ', 40).str_repeat('W', 140).' (end)';
        $pdf = (new EntryPassPdfRenderer)->render($this->pass(TicketThemes::resolve('purple-full', null), null, $terms));
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(1, $pages, 'still one page');
        $text = $pages[0]['text'];
        $this->assertStringContainsString('(end)', $text, 'the last term line is there in full');
        $this->assertStringNotContainsString(' ...', $text, 'no term is cut');
        foreach ($pages[0]['ops'] as $op) {
            $this->assertGreaterThanOrEqual(0, $op['x']);
            $this->assertLessThan(PdfDocument::A4_WIDTH, $op['x']);
            $this->assertGreaterThanOrEqual(0, $op['y']); // the partner line sits at y 7.89, inside the page
            $this->assertLessThan(PdfDocument::A4_HEIGHT, $op['y']);
        }
    }

    // ------------------------------------------------------------ G3: page size

    #[DataProvider('pageSizeProvider')]
    public function test_issued_pdf_uses_the_chosen_paper_size(string $size, string $mediaBox): void
    {
        $pdf = (new EntryPassPdfRenderer)->render($this->pass(TicketThemes::resolve('purple-full', null), null, null, $size));
        $this->assertStringContainsString('/MediaBox [0 0 '.$mediaBox.']', $pdf, $size.' MediaBox');
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(1, $pages, $size.': one page');
        $this->assertStringContainsString('Ticketing Partner:', $pages[0]['text'], $size.': footer on the page');
        foreach (TicketRenderer::STANDARD_TERMS as $term) {
            $flat = (string) preg_replace('/\s+/', ' ', $pages[0]['text']);
            $this->assertStringContainsString($term, $flat, $size.': standard term present: '.$term);
        }
    }

    public static function pageSizeProvider(): array
    {
        return [
            'A4' => ['A4', '595.28 841.89'],
            'Legal' => ['Legal', '612.28 1009.13'],
            'A3' => ['A3', '841.89 1190.55'],
        ];
    }

    public function test_real_order_pdf_uses_the_saved_a3_size(): void
    {
        $this->as($this->admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme",
            ['theme' => 'purple-full', 'page_size' => 'A3'])->assertOk()
            ->assertJsonPath('data.display_options.page_size', 'A3');
        $order = $this->paidOrder($this->owner, [$this->type->id => 1]);

        $pdf = $this->downloadPdf($order);
        $this->assertStringContainsString('/MediaBox [0 0 841.89 1190.55]', $pdf, 'the issued PDF is A3');
        $this->assertCount(1, (new PdfReader($pdf))->pages(), 'one A3 page');
    }

    // ------------------------------------------------------------ G2: fit

    public function test_fit_image_shows_the_whole_banner_and_fit_page_fills_the_fixed_slot(): void
    {
        // A 1200x300 banner (aspect 0.25) on the banner layout, no background.
        $banner = $this->solidPng(1200, 300);
        $themeImage = TicketThemes::resolve('purple-full', null);
        $themeImage['fit'] = 'image';
        $pdfImage = (new EntryPassPdfRenderer)->render($this->pass($themeImage, $banner));
        $placedImage = $this->bannerPlacement($pdfImage);
        $this->assertNotNull($placedImage, 'the banner is placed');
        // Slot height follows the artwork: 538.58pt wide x 0.25 ≈ 134.65pt — the whole image, uncropped.
        $this->assertEqualsWithDelta(538.58, $placedImage[0], 0.01, 'fit=image: full width');
        $this->assertEqualsWithDelta(134.65, $placedImage[1], 0.5, 'fit=image: height follows the artwork');

        // fit=page: the header keeps its own height and the artwork COVERS it — enlarged in proportion
        // (never stretched) and cropped by the slot's rounded outline.
        $themePage = TicketThemes::resolve('purple-full', null);
        $themePage['fit'] = 'page';
        $pdfPage = (new EntryPassPdfRenderer)->render($this->pass($themePage, $banner));
        $placedPage = $this->bannerPlacement($pdfPage);
        $this->assertNotNull($placedPage, 'the banner is placed');
        $this->assertGreaterThan(538.58, $placedPage[0], 'fit=page: the artwork is wider than the slot, so it is cropped at the sides');
        $this->assertEqualsWithDelta(0.25, $placedPage[1] / $placedPage[0], 0.001, 'fit=page: its own aspect, never stretched');
        $this->assertGreaterThan(160.0, $placedPage[1], 'fit=page: the slot is the header\'s own height, taller than the artwork alone');
        $this->assertMatchesRegularExpression('#W n q [0-9.]+ 0 0 [0-9.]+ [0-9.-]+ [0-9.]+ cm /Im\d+ Do Q Q#', (new PdfReader($pdfPage))->pages()[0]['content'], 'the artwork is clipped to the header');
    }

    /** The [width, height] of the first image placed that is not a square QR (the header banner). */
    private function bannerPlacement(string $pdf): ?array
    {
        $content = (new PdfReader($pdf))->pages()[0]['content'];
        if (! preg_match_all('#q ([0-9.]+) 0 0 ([0-9.]+) [0-9.-]+ [0-9.]+ cm /Im\d+ Do Q#', $content, $m, PREG_SET_ORDER)) {
            return null;
        }
        foreach ($m as [$whole, $w, $h]) {
            if (abs((float) $w - (float) $h) > 1.0) {
                return [(float) $w, (float) $h];
            }
        }

        return null;
    }

    public function test_html_header_slot_follows_the_artwork_when_fit_is_image(): void
    {
        $banner = 'data:image/png;base64,'.base64_encode($this->solidPng(1200, 300));
        $html = app(TicketRenderer::class)->preview($this->event, null, ['banner' => $banner]);
        // The preview is the same page as the PDF above: full width, height = width x 0.25.
        [, , $w, $h] = TicketPageReader::box($html, 'header');
        $this->assertEqualsWithDelta([538.58, 134.65], [$w, $h], 0.5, 'fit=image: slot follows the artwork');

        $this->as($this->admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme",
            ['theme' => 'purple-full', 'fit' => 'page'])->assertOk();
        $html = app(TicketRenderer::class)->preview($this->event->fresh(), null, ['banner' => $banner]);
        [, , $w, $h] = TicketPageReader::box($html, 'header');
        [$l, $t, $r, $b] = TicketPageReader::bounds($html, 'header.outline');
        $this->assertGreaterThan(160.0, $b - $t, 'fit=page: the header keeps its own height');
        $this->assertGreaterThanOrEqual($r - $l, $w, 'fit=page: the artwork covers the slot');
        $this->assertGreaterThanOrEqual($b - $t - 0.01, $h, 'fit=page: top to bottom');
    }
}
