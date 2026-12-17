<?php

namespace Tests\Feature\BriefI;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Render\TicketPageComposer;
use App\Modules\Tickets\Render\TicketPageSvg;
use App\Modules\Tickets\Services\EntryPassBuilder;
use App\Modules\Tickets\Services\EntryPassPdfRenderer;
use App\Modules\Tickets\Services\TicketRenderer;
use App\Support\Pdf\FontBook;
use App\Support\Pdf\PdfDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PdfReader;
use Tests\Support\QrImageReader;
use Tests\Support\TicketPageReader;
use Tests\TestCase;

/**
 * Brief I — the ticket PDF must match the Studio preview exactly ("same-to-same").
 *
 * The owner's evidence was one event (EV-EWBFTH "Michale Jackson Live in Dhaka", category Gorib, ৳1,
 * Gate001, Purple Stub): the Studio preview and the downloaded PDF were two different layouts. These tests
 * use that event's data and prove, on the REAL outputs (the HTML the browser gets and the PDF bytes the
 * customer downloads), that there is now one renderer:
 *
 *   - the on-screen ticket and the PDF page are the same drawing: every text line at the same place, in
 *     the same size and colour, made of the same glyphs of the same embedded fonts; every image and every
 *     shape at the same place — in all five presets, with and without header artwork, with and without a
 *     full-page background, glass on and off, on A4 / Legal / A3;
 *   - the Studio preview is that same drawing too: with the sample fields set to a real ticket's values
 *     it differs from the ticket only by its QR and by the label that says it is a preview;
 *   - one field set (TicketPageComposer::FIELDS), one QR caption, no ticket number under any QR, a page
 *     filled from margin to margin, real price and gate on the preview, the sale-time design kept.
 */
final class TicketSameToSameTest extends TestCase
{
    use RefreshDatabase;

    private const PRESETS = ['purple-stub', 'purple-full', 'maroon-gold', 'red-black', 'white-red'];

    /** The stub layouts: the header carries the QR stub (config/ticket_themes.php). */
    private const STUBS = ['purple-stub', 'maroon-gold', 'red-black', 'white-red'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    // ------------------------------------------------------------ the on-screen ticket IS the PDF page

    public static function designs(): array
    {
        $cases = [];
        foreach (self::PRESETS as $theme) {
            $cases[$theme.', theme band'] = [$theme, false, false, 12];
            $cases[$theme.', header artwork'] = [$theme, true, false, 12];
            $cases[$theme.', background + glass'] = [$theme, false, true, 35];
            $cases[$theme.', artwork + background, glass off'] = [$theme, true, true, 0];
        }

        return $cases;
    }

    #[DataProvider('designs')]
    public function test_the_on_screen_ticket_and_the_downloaded_pdf_are_the_same_drawing(string $theme, bool $banner, bool $background, int $glass): void
    {
        [$event, $type] = $this->event($theme, $banner, $background, $glass, lines: true);
        [$owner, $order, $ticket] = $this->sale($type);

        $html = $this->actingAs($owner, 'sanctum')->get('/api/tickets/'.$ticket->public_code.'/view')->assertOk()->getContent();
        $pdf = $this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        $pages = (new PdfReader($pdf))->pages();
        $this->assertCount(1, $pages, 'one ticket, one page');

        $this->assertSameDrawing($html, $pdf, $pages[0], 595.28, 841.89);

        // The design really is the one asked for: artwork, background and glass are on the page (or not).
        $this->assertCount($banner ? 1 : 0, TicketPageReader::images($html, 'header'));
        $this->assertCount($background ? 1 : 0, TicketPageReader::images($html, 'background'));
        // The glass veil: a white fill over the ticket area (inside the 10 mm margins), translucent.
        $veil = TicketPageReader::shape($html, 'veil');
        $veilInPdf = preg_match('#q /GS\d+ gs 1 1 1 rg 28\.35 813\.54 m 566\.93 813\.54 l 566\.93 28\.35 l 28\.35 28\.35 l 28\.35 813\.54 l h f Q#', $pages[0]['content']) === 1;
        if ($glass === 0) {
            $this->assertNull($veil, 'glass off: no veil on the screen');
            $this->assertFalse($veilInPdf, 'glass off: no veil in the PDF');
        } else {
            $this->assertEqualsWithDelta($glass / 100, $veil['opacity'], 0.0001, 'the glass veil at its stored strength');
            $this->assertSame('#FFFFFF', $veil['fill']);
            $this->assertTrue($veilInPdf, 'the same veil in the PDF');
            $this->assertTrue(str_contains($pdf, '<< /Type /ExtGState /ca '.$this->n($glass / 100).' /CA 1 >>'), 'at the same strength');
        }
    }

    public static function papers(): array
    {
        return ['A4' => ['A4'], 'Legal' => ['Legal'], 'A3' => ['A3']];
    }

    #[DataProvider('papers')]
    public function test_every_paper_size_is_one_filled_page_and_still_the_same_drawing(string $paper): void
    {
        [$w, $h] = PdfDocument::sizeFor($paper);
        foreach (['purple-stub', 'purple-full'] as $theme) {
            [$event, $type] = $this->event($theme, false, false, 12, lines: true, paper: $paper);
            [$owner, $order, $ticket] = $this->sale($type);

            $html = app(TicketRenderer::class)->render($ticket->fresh());
            $pdf = $this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
            $this->assertTrue(str_contains($pdf, '/MediaBox [0 0 '.$this->n($w).' '.$this->n($h).']'), $paper.': the sheet is '.$paper);
            $pages = (new PdfReader($pdf))->pages();
            $this->assertCount(1, $pages, $paper.': never a second page');
            $this->assertSameDrawing($html, $pdf, $pages[0], $w, $h);
            $this->assertFillsThePage($html, $theme.' on '.$paper);
        }
    }

    public function test_the_on_screen_ticket_is_the_painting_of_the_very_page_the_pdf_paints(): void
    {
        [$event, $type] = $this->event('purple-stub', true, true, 20, lines: true);
        [$owner, $order] = $this->sale($type, 3);

        // What the download is made of: the order's pass, composed into pages by the ONE template.
        $pass = app(EntryPassBuilder::class)->forOrder($order);
        $pages = app(EntryPassPdfRenderer::class)->pages($pass);
        $this->assertCount(3, $pages);
        $download = $this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        $this->assertSame(app(EntryPassPdfRenderer::class)->render($pass), $download, 'the download is those pages, painted');

        // What the screen shows for each ticket: the same page object, painted as SVG — byte for byte.
        $fingerprints = [];
        foreach ($this->tickets($order) as $i => $ticket) {
            $html = app(TicketRenderer::class)->render($ticket);
            $this->assertStringContainsString(TicketPageSvg::paint($pages[$i], 'tk', $pass->eventTitle.' · '.$ticket->public_code), $html,
                'ticket '.($i + 1).': the screen paints the page the PDF paints');
            $this->assertSame([($i + 1).' of 3'], array_map(fn ($l) => substr($l, -6), TicketPageReader::lines($html, 'pill')), 'numbered as in the PDF');
            $fingerprints[] = $pages[$i]->fingerprint();
        }
        $this->assertCount(3, array_unique($fingerprints), 'three tickets, three different pages');
    }

    public function test_no_class_but_the_composer_lays_a_ticket_out(): void
    {
        // The two old layouts are gone: the HTML table of the preview / on-screen ticket and the hand-drawn
        // PDF page. What is left around the composer only repeats its drawing.
        $view = (string) file_get_contents(resource_path('views/tickets/themed.blade.php'));
        $this->assertStringNotContainsString('<table', $view, 'the ticket view is a shell around the page, not a layout');
        $this->assertStringContainsString('{!! $svg !!}', $view);
        foreach (['Services/EntryPassPdfRenderer.php', 'Services/TicketRenderer.php', 'Render/TicketPagePdf.php', 'Render/TicketPageSvg.php'] as $file) {
            $source = (string) file_get_contents(app_path('Modules/Tickets/'.$file));
            foreach (['FontBook::wrap(', 'FontBook::fit(', '->textWidth(', '->wrap('] as $measuring) {
                $this->assertStringNotContainsString($measuring, $source, $file.' measures or wraps nothing: it has no layout of its own');
            }
        }
        foreach (['Services/EntryPassPdfRenderer.php', 'Services/TicketRenderer.php'] as $file) {
            $this->assertStringContainsString('TicketPageComposer', (string) file_get_contents(app_path('Modules/Tickets/'.$file)), $file.' draws through the one template');
        }
    }

    // ------------------------------------------------------------ the Studio preview is the same page

    #[DataProvider('presets')]
    public function test_the_studio_preview_is_the_ticket_page_with_sample_values(string $theme): void
    {
        [$event, $type] = $this->event($theme, true, false, 12, lines: true);
        [$owner, $order, $ticket] = $this->sale($type);
        $credential = $this->actingAs($owner, 'sanctum')->getJson('/api/tickets/'.$ticket->public_code)->json('data.qr.value');
        $this->asGuest($order); // the evidence ticket's buyer: a name and a phone on the order
        $admin = $this->user(Role::SUPER_ADMIN);

        // The preview, with its sample fields set to this ticket's own values.
        $query = http_build_query(['class' => 'Gorib', 'sample_name' => 'Md Taibur Rahaman', 'sample_phone' => '01822222833',
            'sample_ticket' => $ticket->public_code, 'sample_order' => $order->public_code]);
        $preview = $this->actingAs($admin, 'sanctum')->get("/api/admin/events/{$event->id}/ticket-theme/preview?{$query}")->assertOk()->getContent();
        $real = app(TicketRenderer::class)->render($ticket->fresh());

        // Same text, line for line, at the same places, in the same sizes, colours and glyphs — the label apart.
        $own = fn (array $lines): array => array_values(array_filter($lines, fn (array $l) => $l['part'] !== 'label'));
        $this->assertSame($own(TicketPageReader::texts($real)), $own(TicketPageReader::texts($preview)), $theme.': the preview draws the ticket');
        $this->assertContains('Md Taibur Rahaman · 01822222833', TicketPageReader::lines($real, 'grid.value'), 'the holder as the preview has always shown it');
        // Same shapes at the same places, same artwork, same image boxes (the label's pill apart).
        $this->assertSame(TicketPageReader::starts($real), array_slice(TicketPageReader::starts($preview), 0, count(TicketPageReader::starts($real))));
        $this->assertCount(count(TicketPageReader::starts($real)) + 1, TicketPageReader::starts($preview), 'one more shape: the preview label');
        $this->assertSame(TicketPageReader::placements($real), TicketPageReader::placements($preview));
        $this->assertSame(TicketPageReader::images($real, 'header'), TicketPageReader::images($preview, 'header'), 'the same header artwork');

        // What differs: the page says it is a preview, and its QR is a marker, never this ticket's credential.
        $this->assertSame([TicketPageComposer::PREVIEW_LABEL], TicketPageReader::lines($preview, 'label'));
        $this->assertSame([], TicketPageReader::lines($real, 'label'), 'a real ticket carries no preview label');
        foreach (TicketPageReader::images($real, 'qr') as $png) {
            $this->assertSame($credential, QrImageReader::decode($png), 'the real ticket: its own credential');
        }
        foreach (TicketPageReader::images($preview, 'qr') as $png) {
            $this->assertSame('TICKABO-PREVIEW-NOT-A-TICKET', QrImageReader::decode($png), 'the preview: a marker, not a credential');
        }
    }

    public static function presets(): array
    {
        return array_combine(self::PRESETS, array_map(fn (string $t) => [$t], self::PRESETS));
    }

    public function test_the_preview_shows_the_categorys_real_price_and_gate_never_a_sample(): void
    {
        [$event, $type] = $this->event('purple-stub', false, false, 12);
        $admin = $this->user(Role::SUPER_ADMIN);

        $preview = $this->actingAs($admin, 'sanctum')->get("/api/admin/events/{$event->id}/ticket-theme/preview?class=Gorib")->assertOk()->getContent();
        $cells = array_combine(TicketPageReader::lines($preview, 'grid.label'), $this->cells($preview));
        $this->assertSame('৳1', $cells['PRICE'], 'the category costs ৳1: that is what the preview shows');
        $this->assertSame('Gate001', $cells['GATE'], 'the gate bound to the category (OD-049)');
        $this->assertStringNotContainsString('1,500', implode(' ', TicketPageReader::lines($preview)), 'the old sample price is gone');
        // Real event data everywhere else; nothing the event does not have.
        $this->assertStringStartsWith('Fri 1 Jan 2027, 7:30 PM (Asia/Dhaka)', $cells['DATE & VENUE']);
        $this->assertStringContainsString('Dhaka Army Stadium', $cells['DATE & VENUE']);
        $this->assertSame(['Michale Jackson Live in Dhaka'], TicketPageReader::lines($preview, 'title'));
        foreach (['season', 'tagline', 'with', 'artists'] as $part) {
            $this->assertSame([], TicketPageReader::lines($preview, $part), 'the event has no '.$part.' line, so the preview invents none');
        }
        $this->assertStringNotContainsString('Artist One', $preview);
        // Samples only where nothing real can exist before a sale — and the page says so.
        $this->assertSame('TK-PREVIEW00', $cells['TICKET ID']);
        $this->assertSame('OR-PREVIEW00', $cells['ORDER ID']);
        $this->assertSame('Sample Holder · 01XXXXXXXXX', $cells['NAME']);
        $this->assertSame([TicketPageComposer::PREVIEW_LABEL], TicketPageReader::lines($preview, 'label'));

        // A price change shows on the next preview: it is read from the category every time.
        $type->update(['price_minor' => 250000]);
        $this->assertSame('৳2,500', $this->cell($this->previewOf($admin, $event, 'Gorib'), 'PRICE'));
        // A category the event does not have has no price and no gate to show: a dash, never a made-up value.
        $other = $this->previewOf($admin, $event, 'Platinum');
        $this->assertSame(['—', '—'], [$this->cell($other, 'PRICE'), $this->cell($other, 'GATE')]);
    }

    public function test_the_preview_shows_the_stored_header_lines_exactly_as_the_ticket_prints_them(): void
    {
        [$event, $type] = $this->event('purple-stub', false, false, 12, lines: true);
        $admin = $this->user(Role::SUPER_ADMIN);
        $preview = $this->previewOf($admin, $event, 'Gorib');
        [, , $ticket] = $this->sale($type);
        $real = app(TicketRenderer::class)->render($ticket->fresh());
        foreach (['title' => ['Michale Jackson Live in Dhaka'], 'season' => ['SEASON 01'], 'tagline' => ['A night under the lights'],
            'with' => ['with'], 'artists' => ['Artist One • Artist Two'], 'date-pill' => ['JAN 1 • 2027']] as $part => $expected) {
            $this->assertSame($expected, TicketPageReader::lines($preview, $part), 'preview: '.$part);
            $this->assertSame($expected, TicketPageReader::lines($real, $part), 'ticket: '.$part);
        }
        // The title is the serif italic of the design, the date sits in a rounded pill, in both.
        $title = fn (string $html) => array_values(array_filter(TicketPageReader::texts($html), fn ($l) => $l['part'] === 'title'))[0];
        $serif = array_search(FontBook::SERIF_BOLD_ITALIC, FontBook::faces(), true);
        $this->assertSame([$serif], array_values(array_unique(array_column($title($preview)['glyphs'], 0))));
        $this->assertSame($title($real), $title($preview));
        $this->assertStringContainsString('C', TicketPageReader::shape($preview, 'date-pill.outline')['d'], 'a rounded pill');
        $this->assertSame(TicketPageReader::shape($real, 'date-pill.outline'), TicketPageReader::shape($preview, 'date-pill.outline'));
    }

    // ------------------------------------------------------------ one field set, one caption, QR rules

    #[DataProvider('presets')]
    public function test_one_field_set_in_the_preview_the_on_screen_ticket_and_the_pdf(string $theme): void
    {
        [$event, $type] = $this->event($theme, false, false, 12);
        [$owner, $order, $ticket] = $this->sale($type);
        $admin = $this->user(Role::SUPER_ADMIN);

        $this->assertSame(['TICKET ID', 'DATE & VENUE', 'ORDER ID', 'GATE', 'NAME', 'PRICE'], TicketPageComposer::FIELDS, 'the canonical set, decided once');
        $preview = $this->previewOf($admin, $event, 'Gorib');
        $real = app(TicketRenderer::class)->render($ticket->fresh());
        $page = (new PdfReader($this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->getContent()))->pages()[0];

        $this->assertSame(TicketPageComposer::FIELDS, TicketPageReader::lines($preview, 'grid.label'), 'preview');
        $this->assertSame(TicketPageComposer::FIELDS, TicketPageReader::lines($real, 'grid.label'), 'on-screen ticket');
        $labels = array_values(array_filter(array_column($page['ops'], 'text'), fn (string $t) => in_array($t, TicketPageComposer::FIELDS, true)));
        $this->assertSame(TicketPageComposer::FIELDS, $labels, 'PDF: the same labels in the same order');
        foreach (['TICKET HOLDER', 'VENUE', 'CLASS'] as $old) {
            $this->assertNotContains($old, array_column($page['ops'], 'text'), 'the PDF\'s old label "'.$old.'" is gone');
            $this->assertNotContains($old, TicketPageReader::lines($preview, 'grid.label'));
        }

        // And the same values under them, on the ticket and in the PDF: gate, holder and price included.
        $cells = array_combine(TicketPageComposer::FIELDS, $this->cells($real));
        $this->assertSame($ticket->public_code, $cells['TICKET ID']);
        $this->assertSame($order->public_code, $cells['ORDER ID']);
        $this->assertSame('Gate001', $cells['GATE']);
        $this->assertSame('Md Taibur Rahaman', $cells['NAME']);
        $this->assertSame('৳1', $cells['PRICE']);
        $this->assertSame('Fri 1 Jan 2027, 7:30 PM (Asia/Dhaka) Dhaka Army Stadium', $cells['DATE & VENUE']);
        $text = preg_replace('/\s+/', ' ', str_replace("\n", ' ', implode("\n", array_column($page['ops'], 'text'))));
        foreach (['Gate001', 'Md Taibur Rahaman', $ticket->public_code, $order->public_code, 'Fri 1 Jan 2027, 7:30 PM (Asia/Dhaka)', 'Dhaka Army Stadium'] as $value) {
            $this->assertStringContainsString($value, (string) $text, 'PDF: '.$value);
        }
    }

    #[DataProvider('presets')]
    public function test_one_qr_caption_and_no_ticket_number_under_any_qr(string $theme): void
    {
        [$event, $type] = $this->event($theme, false, false, 12);
        [$owner, $order, $ticket] = $this->sale($type);
        $admin = $this->user(Role::SUPER_ADMIN);
        $code = $ticket->public_code;

        $preview = $this->previewOf($admin, $event, 'Gorib');
        $real = app(TicketRenderer::class)->render($ticket->fresh());
        $page = (new PdfReader($this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->getContent()))->pages()[0];

        // One caption, word for word, in all three; the PDF's old one is gone.
        $this->assertSame('Show this QR at the gate. Do not share it.', TicketPageComposer::CAPTION);
        $this->assertSame(TicketPageComposer::CAPTION, implode(' ', TicketPageReader::lines($preview, 'terms.caption')));
        $this->assertSame(TicketPageComposer::CAPTION, implode(' ', TicketPageReader::lines($real, 'terms.caption')));
        $pdfText = preg_replace('/\s+/', ' ', implode(' ', array_column($page['ops'], 'text')));
        $this->assertStringContainsString(TicketPageComposer::CAPTION, (string) $pdfText);
        $this->assertStringNotContainsString('Scan at the gate', (string) $pdfText);

        // The QR is the opaque credential and nothing else (hash-only: no ticket number, no order, no name in it).
        $credential = $this->actingAs($owner, 'sanctum')->getJson('/api/tickets/'.$code)->json('data.qr.value');
        $qrs = TicketPageReader::images($real, 'qr');
        $this->assertCount(in_array($theme, self::STUBS, true) ? 2 : 1, $qrs, 'the terms QR, and the stub QR on a stub design');
        foreach ($qrs as $png) {
            $decoded = QrImageReader::decode($png);
            $this->assertSame($credential, $decoded);
            foreach ([$code, $order->public_code, 'Taibur'] as $leak) {
                $this->assertStringNotContainsString($leak, $decoded, 'the QR carries no readable ticket data');
            }
        }

        // Owner rule: no ticket number under any QR. Under a QR means: a line of text that shows the code,
        // starts below the QR's bottom edge and overlaps the QR's width. Checked on the screen and in the PDF.
        foreach (['preview' => [$preview, 'TK-PREVIEW00'], 'ticket' => [$real, $code]] as $where => [$html, $shown]) {
            $numbered = array_values(array_filter(TicketPageReader::texts($html), fn (array $l) => str_contains($l['text'], $shown)));
            $this->assertNotSame([], $numbered, $where.': the ticket ID is on the page');
            foreach (array_filter(TicketPageReader::placements($html), fn (array $i) => $i['role'] === 'qr') as $qr) {
                foreach ($numbered as $line) {
                    $this->assertFalse($this->isUnder($line, $qr), $where.': "'.$line['text'].'" is under a QR');
                }
            }
            // (The rule catches what the old PDF did: the code printed upright, centred, just below the stub QR.)
            $stubQr = TicketPageReader::placements($html)[0];
            $this->assertTrue($this->isUnder(['x' => $stubQr['x'] - 4, 'y' => $stubQr['y'] + $stubQr['h'] + 12, 'rotate' => 0.0, 'size' => 7.0, 'text' => $shown], $stubQr));
            if (in_array($theme, self::STUBS, true)) {
                // In the stub the number runs down BESIDE the QR, to its right, as the preview has always shown it.
                $stubNumber = array_values(array_filter($numbered, fn (array $l) => $l['part'] === 'stub.ticket-no'));
                $this->assertCount(1, $stubNumber, $where.': the stub shows the ticket number once');
                $this->assertSame(90.0, $stubNumber[0]['rotate'], 'reading top to bottom');
                $stubQr = TicketPageReader::placements($html)[0];
                $this->assertSame('qr', $stubQr['role']);
                $this->assertGreaterThan($stubQr['x'] + $stubQr['w'], $stubNumber[0]['x'], 'to the right of the stub QR');
                $this->assertSame(['TICKET NO.'], TicketPageReader::lines($html, 'stub.ticket-no.label'));
                $this->assertContains('ADMIT ONE', TicketPageReader::lines($html, 'stub.admit'));
            }
        }
        // The same in the PDF: the only upright line that shows the code is the TICKET ID cell, left of both QRs.
        $upright = array_values(array_filter($page['ops'], fn (array $op) => $op['text'] === $code && ! $op['turned']));
        $this->assertCount(1, $upright, 'PDF: upright, the code is printed once — in its grid cell');
        $this->assertLessThan(595.28 / 2, $upright[0]['x'], 'the TICKET ID cell is in the left column; both QRs are on the right');
        $turned = array_values(array_filter($page['ops'], fn (array $op) => $op['text'] === $code && $op['turned']));
        $this->assertCount(in_array($theme, self::STUBS, true) ? 1 : 0, $turned, 'PDF: and once down the stub, on a stub design');
    }

    #[DataProvider('presets')]
    public function test_corners_are_rounded_and_the_content_fills_the_page(string $theme): void
    {
        [$event, $type] = $this->event($theme, false, false, 12, lines: true);
        [$owner, $order, $ticket] = $this->sale($type);
        $real = app(TicketRenderer::class)->render($ticket->fresh());
        $pdf = $this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->getContent();

        // Rounded everywhere the preview is rounded: a curve in each outline, and the PDF draws curves too.
        foreach (['header.outline', 'pill', 'grid.outline', 'terms.outline', 'footer', 'date-pill.outline'] as $part) {
            $shape = TicketPageReader::shape($real, $part);
            $this->assertNotNull($shape, $theme.': '.$part.' is drawn');
            $this->assertStringContainsString('C', $shape['d'], $theme.': '.$part.' has rounded corners');
        }
        $content = (new PdfReader($pdf))->pages()[0]['content'];
        $this->assertGreaterThan(40, preg_match_all('/ c\b/', $content), 'the PDF draws the same curves');
        $this->assertSame(0, preg_match_all('/ re\b/', $content), 'and not one plain rectangle operator of the old layout');

        // The class pill is the design's own: outlined (stroke, no fill) or solid — never a bar with side lines.
        $pill = TicketPageReader::shape($real, 'pill');
        $outlined = TicketPageReader::shape($this->previewOf($this->user(Role::SUPER_ADMIN), $event, 'Gorib'), 'pill');
        $this->assertSame([$pill['fill'], $pill['stroke']], [$outlined['fill'], $outlined['stroke']], 'the same pill on the preview');
        $this->assertTrue(($pill['fill'] === null) !== ($pill['stroke'] === null), 'either an outline or a fill');

        $this->assertFillsThePage($real, $theme);
    }

    public function test_the_fonts_are_embedded_and_the_same_in_both(): void
    {
        [$event, $type] = $this->event('purple-stub', false, false, 12, lines: true);
        [$owner, $order, $ticket] = $this->sale($type);
        $real = app(TicketRenderer::class)->render($ticket->fresh());
        $page = (new PdfReader($this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->getContent()))->pages()[0];

        // Every line of the PDF is set in an embedded face; nothing falls back to a viewer's own font.
        $used = array_values(array_unique(array_column($page['ops'], 'font')));
        foreach ($used as $resource) {
            $this->assertSame('Type0/CIDFontType2', $page['fonts'][$resource]['type'], $resource.' is an embedded TrueType face');
            $this->assertNotNull($page['fonts'][$resource]['program'], $resource.' carries its font program');
        }
        $names = array_map(fn (string $r) => preg_replace('/^[A-Z]{6}\+/', '', $page['fonts'][$r]['name']), $used);
        sort($names);
        $this->assertSame(['HindSiliguri-Bold', 'TickaboMono-Bold', 'TickaboSans-Bold', 'TickaboSans-Regular', 'TickaboSerif-BoldItalic', 'TickaboSerif-Italic', 'TickaboSerif-Regular'], $names,
            'sans, mono and serif faces of the design, and Bengali for the taka sign');

        // The screen names no font at all for what it draws: every glyph is an outline taken from those same
        // faces (assertSameDrawing checks them one by one), so no browser can substitute another typeface.
        $this->assertSame(0, preg_match_all('/font-family:(?!\s*sans-serif)/', $real));
        $this->assertDoesNotMatchRegularExpression('/@font-face|<link|<style[^>]*>[^<]*font-family:\s*(?:Arial|Georgia|Courier)/i', $real);
        $faces = array_values(array_unique(array_merge(...array_map(fn (array $l) => array_column($l['glyphs'], 0), TicketPageReader::texts($real)))));
        sort($faces);
        $expected = array_map(fn (string $face) => array_search($face, FontBook::faces(), true),
            [FontBook::SANS, FontBook::SANS_BOLD, FontBook::MONO_BOLD, FontBook::SERIF, FontBook::SERIF_ITALIC, FontBook::SERIF_BOLD_ITALIC, FontBook::BENGALI_BOLD]);
        sort($expected);
        $this->assertSame($expected, $faces, 'the screen draws from the same seven faces');
    }

    // ------------------------------------------------------------ the sale-time design is kept

    public function test_an_issued_ticket_keeps_its_sale_time_design_on_screen_and_in_the_pdf(): void
    {
        [$event, $type] = $this->event('purple-stub', true, false, 12, lines: true);
        [$owner, $order, $ticket] = $this->sale($type);
        $admin = $this->user(Role::SUPER_ADMIN);
        $screenAtSale = app(TicketRenderer::class)->render($ticket->fresh());
        $pdfAtSale = $this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->getContent();

        // After the sale: another design, another paper size, other header lines, other terms, no artwork.
        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/events/{$event->id}/ticket-theme", ['theme' => 'white-red', 'page_size' => 'A3'])->assertOk();
        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/events/{$event->id}/ticket-header-lines",
            ['season_line' => 'SEASON 02', 'tagline' => 'Something else entirely', 'artists_line' => 'Nobody'])->assertOk();
        $event->refresh();
        $event->forceFill(['ticket_banner_path' => null, 'terms' => "A new rule.\nAnother new rule."])->save();

        // The issued ticket is unchanged — on screen and in the PDF, which still are the same drawing.
        $this->assertSame($screenAtSale, app(TicketRenderer::class)->render($ticket->fresh()), 'the on-screen ticket is the one that was sold');
        $pdfNow = $this->actingAs($owner, 'sanctum')->get('/api/orders/'.$order->public_code.'/tickets.pdf')->getContent();
        $this->assertSame($pdfAtSale, $pdfNow, 'the PDF is the one that was sold, byte for byte');
        $this->assertSameDrawing($screenAtSale, $pdfNow, (new PdfReader($pdfNow))->pages()[0], 595.28, 841.89);
        $this->assertSame(['SEASON 01'], TicketPageReader::lines($screenAtSale, 'season'));

        // A ticket sold now gets the new design, and the preview shows exactly that.
        [$owner2, $order2, $ticket2] = $this->sale($type);
        $later = app(TicketRenderer::class)->render($ticket2->fresh());
        $this->assertSame(['SEASON 02'], TicketPageReader::lines($later, 'season'));
        $this->assertSame(['A new rule.', 'Another new rule.'], TicketPageReader::lines($later, 'terms.item'));
        $this->assertSame([841.89, 1190.55], array_map(fn ($v) => round($v * 841.89 / 595.28, 2), TicketPageReader::size($later)), 'A3: the A4 design, enlarged');
        $preview = $this->previewOf($admin, $event->fresh(), 'Gorib');
        $this->assertSame(TicketPageReader::lines($later, 'terms.item'), TicketPageReader::lines($preview, 'terms.item'));
        $this->assertSame(TicketPageReader::band($later), TicketPageReader::band($preview), 'the same header band');
        $this->assertSame(TicketPageReader::size($later), TicketPageReader::size($preview));
    }

    // ------------------------------------------------------------ the comparison

    /**
     * The on-screen page ($html) and one PDF page are the same drawing: the same sheet; every text line of
     * the screen is in the PDF, in the same order, starting at the same point, at the same size, in the same
     * colour, turned the same way and made of the same glyphs of the same face; every image is placed in
     * the same box; every shape starts at the same point. Positions agree to 1/50 point.
     */
    private function assertSameDrawing(string $html, string $pdf, array $page, float $paperW, float $paperH): void
    {
        [$w, $h] = TicketPageReader::size($html);
        $this->assertEqualsWithDelta(595.28, $w, 0.001, 'the design space is the A4 width');
        $s = $paperW / $w;
        $this->assertEqualsWithDelta($paperH, $h * $s, 0.02, 'the same sheet');
        $faces = FontBook::faces();
        $byResource = [];
        foreach ($faces as $index => $face) {
            $byResource[FontBook::definition($face)[1]] = $index;
        }

        // Text.
        $lines = TicketPageReader::texts($html);
        $ops = $page['ops'];
        $this->assertGreaterThan(40, count($lines), 'the page has its text');
        $at = 0;
        foreach ($lines as $line) {
            $said = '';
            $glyphs = [];
            $first = null;
            while ($said !== $line['text']) {
                $this->assertArrayHasKey($at, $ops, 'the PDF ends before "'.$line['text'].'"');
                $op = $ops[$at++];
                $first ??= $op;
                $said .= $op['text'];
                $this->assertStringStartsWith($said, $line['text'], 'the PDF draws "'.$said.'" where the screen draws "'.$line['text'].'"');
                $this->assertArrayHasKey($op['font'], $byResource, $op['font'].' is one of the ticket faces');
                $font = FontBook::font($faces[$byResource[$op['font']]]);
                foreach ($op['glyphs'] as $glyph) {
                    if ($font->outline($glyph) !== '') { // the screen draws only glyphs that have a shape (a space has none)
                        $glyphs[] = [$byResource[$op['font']], $glyph];
                    }
                }
            }
            $label = '"'.$line['text'].'"';
            $this->assertEqualsWithDelta($line['x'] * $s, $first['x'], 0.02, $label.': x');
            $this->assertEqualsWithDelta($paperH - $line['y'] * $s, $first['y'], 0.02, $label.': y');
            $this->assertEqualsWithDelta($line['size'] * $s, $first['size'], 0.02, $label.': size');
            $this->assertSame($line['colour'], $first['colour'], $label.': colour');
            $this->assertSame($line['rotate'] !== 0.0, $first['turned'], $label.': turned');
            $this->assertSame($line['glyphs'], $glyphs, $label.': the same glyphs of the same faces');
        }
        $this->assertCount($at, $ops, 'the PDF draws no text the screen does not');

        // Images: the same boxes, in the same order (PDF y runs up from the bottom edge).
        preg_match_all('#q ([0-9.]+) 0 0 ([0-9.]+) ([0-9.-]+) ([0-9.-]+) cm /Im\d+ Do Q#', $page['content'], $placed, PREG_SET_ORDER);
        $images = TicketPageReader::placements($html);
        $this->assertCount(count($images), $placed, 'the same number of images');
        foreach ($images as $i => $image) {
            [, $pw, $ph, $px, $py] = $placed[$i];
            $this->assertEqualsWithDelta([$image['x'] * $s, $paperH - ($image['y'] + $image['h']) * $s, $image['w'] * $s, $image['h'] * $s],
                [(float) $px, (float) $py, (float) $pw, (float) $ph], 0.02, $image['role'].' image '.$i.': the same box');
        }
        // The QR on the screen is the very image the PDF embeds (the PDF stores it as the PNG's own data).
        $pdfQrs = array_values(array_filter($page['images'], fn (array $i) => $i['width'] === $i['height'] && $i['colors'] === 1));
        foreach (TicketPageReader::images($html, 'qr') as $i => $png) {
            $this->assertSame(QrImageReader::decode($png), QrImageReader::decode(PdfReader::imageAsPng($pdfQrs[$i])), 'QR '.$i.' says the same on the screen and in the PDF');
        }

        // Shapes: each starts where the PDF starts one, and the PDF starts none anywhere else.
        preg_match_all('/(?<![\w.\/])(-?\d+(?:\.\d+)?) (-?\d+(?:\.\d+)?) m\b/', $page['content'], $moved, PREG_SET_ORDER);
        $pdfStarts = array_map(fn (array $p) => [(float) $p[1], (float) $p[2]], $moved);
        $screenStarts = array_map(fn (array $p) => [$p[0] * $s, $paperH - $p[1] * $s], TicketPageReader::starts($html));
        $this->assertGreaterThan(10, count($screenStarts), 'the page has its shapes');
        $near = fn (array $p, array $set): bool => (bool) array_filter($set, fn (array $q) => abs($p[0] - $q[0]) <= 0.02 && abs($p[1] - $q[1]) <= 0.02);
        foreach ($screenStarts as $point) {
            $this->assertTrue($near($point, $pdfStarts), sprintf('the screen has a shape at %.2f, %.2f that the PDF lacks', $point[0], $point[1]));
        }
        foreach ($pdfStarts as $point) {
            $this->assertTrue($near($point, $screenStarts), sprintf('the PDF has a shape at %.2f, %.2f that the screen lacks', $point[0], $point[1]));
        }
        // Colours: every fill the screen paints is in the PDF as exactly that colour.
        preg_match_all('#<path data-part="[^"]*" d="[^"]*" fill="(\#[0-9A-Fa-f]{6})"#', $html, $fills);
        foreach (array_unique($fills[1]) as $hex) {
            $this->assertStringContainsString(PdfReader::fill($hex), $page['content'], 'the fill '.$hex);
        }
    }

    /**
     * Owner rule: no ticket number under any QR. A line is "under" a QR when it begins below the QR's
     * bottom edge, close to it (within 60 pt), and overlaps the QR's width. An upright line runs right from
     * its start; a line turned 90° runs down from its start and is one line-height wide.
     */
    private function isUnder(array $line, array $qr): bool
    {
        $upright = $line['rotate'] === 0.0;
        $top = $upright ? $line['y'] - $line['size'] : $line['y'];
        $from = $upright ? $line['x'] : $line['x'] - $line['size'];
        $to = $upright ? $line['x'] + mb_strlen($line['text']) * $line['size'] * 0.6 : $line['x'] + $line['size'];
        $bottom = $qr['y'] + $qr['h'];

        return $top >= $bottom - 1.0 && $top <= $bottom + 60.0 && $from < $qr['x'] + $qr['w'] && $to > $qr['x'];
    }

    /** The content runs from the top margin to the bottom margin of the sheet (10 mm each), and nothing leaves it. */
    private function assertFillsThePage(string $html, string $label): void
    {
        [$w, $h] = TicketPageReader::size($html);
        $m = TicketPageComposer::MARGIN;
        $header = TicketPageReader::bounds($html, 'header.outline');
        $this->assertEqualsWithDelta($m, $header[1], 0.01, $label.': the header starts on the top margin');
        $this->assertEqualsWithDelta($m, $header[0], 0.01, $label.': and on the left margin');
        $lines = TicketPageReader::texts($html);
        $lowest = max(array_map(fn (array $l) => $l['rotate'] === 0.0 ? $l['y'] : 0.0, $lines));
        $this->assertGreaterThan($h - $m - 6.0, $lowest, $label.': the last line sits on the bottom margin — no empty band under the ticket');
        $this->assertLessThanOrEqual($h - $m, $lowest, $label.': and inside it');
        foreach (TicketPageReader::starts($html) as [$x, $y]) {
            $this->assertTrue($x >= -0.01 && $x <= $w + 0.01 && $y >= -0.01 && $y <= $h + 0.01, $label.': a shape starts off the page');
        }
        foreach ($lines as $line) {
            $this->assertTrue($line['x'] >= $m - 0.01 && $line['x'] <= $w - $m && $line['y'] <= $h - $m + 0.01, $label.': "'.$line['text'].'" is outside the margins');
        }
        // The blocks share the sheet: the footer strip is at the bottom, the terms box reaches well down the page.
        $this->assertGreaterThan($h * 0.85, TicketPageReader::bounds($html, 'footer')[1], $label.': the footer strip is at the bottom');
        $this->assertGreaterThan($h * 0.7, TicketPageReader::bounds($html, 'terms.outline')[3], $label.': the terms reach well down the page');
    }

    // ------------------------------------------------------------ fixtures

    /**
     * The evidence event: "Michale Jackson Live in Dhaka", Dhaka Army Stadium, 1 Jan 2027 7:30 PM (Dhaka),
     * category "Gorib" at ৳1 bound to Gate001.
     *
     * @return array{0: Event, 1: TicketType}
     */
    private function event(string $theme, bool $banner, bool $background, int $glass, bool $lines = false, string $paper = 'A4'): array
    {
        $event = Event::create([
            'organizer_id' => $this->organizer('Dhaka Live')->id, 'title' => 'Michale Jackson Live in Dhaka', 'venue' => 'Dhaka Army Stadium', 'timezone' => 'Asia/Dhaka',
            'starts_at' => '2027-01-01 13:30:00', 'ends_at' => '2027-01-01 17:30:00', 'status' => Event::STATUS_PUBLISHED,
        ]);
        $colors = ['glass_opacity' => $glass] + ($paper === 'A4' ? [] : ['page_size' => $paper]);
        if ($background) {
            $path = 'ticket-backgrounds/'.$event->id.'/'.Str::random(32).'.png';
            Storage::disk('local')->put($path, $this->artwork(620, 877, [36, 12, 80], [90, 40, 150]));
            $colors['background_path'] = $path;
        }
        $fill = ['ticket_theme' => $theme, 'ticket_theme_colors' => $colors];
        if ($banner) {
            $fill['ticket_banner_path'] = 'ticket-banners/'.$event->id.'/'.Str::random(32).'.png';
            Storage::disk('local')->put($fill['ticket_banner_path'], $this->artwork(1200, 400, [20, 30, 90], [180, 60, 140]));
        }
        if ($lines) {
            $fill += ['season_line' => 'SEASON 01', 'tagline' => 'A night under the lights', 'artists_line' => 'Artist One • Artist Two'];
        }
        $event->forceFill($fill)->save();
        $gate = Gate::create(['event_id' => $event->id, 'name' => 'Gate001', 'status' => 'active']);
        $type = TicketType::create([
            'event_id' => $event->id, 'name' => 'Gorib', 'price_minor' => 100, 'currency' => 'BDT',
            'total_quantity' => 100, 'max_per_order' => 10, 'status' => 'on_sale',
        ]);
        DB::table('ticket_type_gates')->insert(['id' => (string) Str::uuid(), 'event_id' => $event->id, 'ticket_type_id' => $type->id, 'gate_id' => $gate->id,
            'created_at' => now(), 'updated_at' => now()]);

        return [$event->fresh(), $type];
    }

    /** @return array{0: User, 1: Order, 2: Ticket} a paid order of $quantity tickets, and its first ticket */
    private function sale(TicketType $type, int $quantity = 1): array
    {
        $owner = $this->user(Role::CUSTOMER);
        $owner->forceFill(['name' => 'Md Taibur Rahaman'])->save();
        $order = $this->order($owner, $type, $quantity);
        $this->payCallback($order)->assertOk();
        $order = $order->fresh();

        return [$owner, $order, $this->tickets($order)[0]];
    }

    /**
     * Makes a paid order the evidence ticket's kind of order: a guest purchase, which carries the buyer's
     * name and phone on the order (an account stores no phone). TK-6XCRUYGT3T printed "Md Taibur Rahaman"
     * and "01822222833".
     */
    private function asGuest(Order $order): void
    {
        DB::table('tickets')->where('order_id', $order->id)->update(['holder_user_id' => null]);
        DB::table('orders')->where('id', $order->id)->update(['user_id' => null, 'buyer_name' => 'Md Taibur Rahaman',
            'buyer_email' => 'buyer@example.com', 'buyer_phone' => '01822222833']);
    }

    /** @return list<Ticket> the order's tickets in page order */
    private function tickets(Order $order): array
    {
        return Ticket::query()->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('sequence')->orderBy('id')->get()->all();
    }

    private function previewOf(User $admin, Event $event, string $class): string
    {
        return $this->actingAs($admin, 'sanctum')->get("/api/admin/events/{$event->id}/ticket-theme/preview?".http_build_query(['class' => $class]))->assertOk()->getContent();
    }

    /**
     * What each grid cell says under its label, in FIELDS order: the cell's value lines and the line under
     * them (the venue under the date), joined by a space. Cells are told apart by where they are drawn.
     *
     * @return list<string>
     */
    private function cells(string $html): array
    {
        $labels = array_values(array_filter(TicketPageReader::texts($html), fn (array $l) => $l['part'] === 'grid.label'));
        $cells = array_fill(0, count($labels), []);
        foreach (TicketPageReader::texts($html) as $line) {
            if (! in_array($line['part'], ['grid.value', 'grid.sub'], true)) {
                continue;
            }
            // The cell whose label is the nearest one above this line, in the same column.
            $best = null;
            foreach ($labels as $i => $label) {
                if (abs($label['x'] - $line['x']) < 1.0 && $label['y'] < $line['y'] && ($best === null || $label['y'] > $labels[$best]['y'])) {
                    $best = $i;
                }
            }
            $cells[$best][] = $line['text'];
        }

        return array_map(fn (array $lines) => implode(' ', $lines), $cells);
    }

    private function cell(string $html, string $label): string
    {
        return array_combine(TicketPageReader::lines($html, 'grid.label'), $this->cells($html))[$label];
    }

    /** A PNG with a left-to-right colour ramp and a lighter band, so a crop, a stretch or a shift would show. */
    private function artwork(int $w, int $h, array $from, array $to): string
    {
        $img = imagecreatetruecolor($w, $h);
        for ($x = 0; $x < $w; $x++) {
            $t = $x / max(1, $w - 1);
            imageline($img, $x, 0, $x, $h, imagecolorallocate($img, (int) ($from[0] + ($to[0] - $from[0]) * $t), (int) ($from[1] + ($to[1] - $from[1]) * $t), (int) ($from[2] + ($to[2] - $from[2]) * $t)));
        }
        imagefilledrectangle($img, 0, (int) ($h * 0.45), $w, (int) ($h * 0.55), imagecolorallocate($img, min(255, $to[0] + 40), min(255, $to[1] + 40), min(255, $to[2] + 40)));
        ob_start();
        imagepng($img);
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    private function n(float $v): string
    {
        return rtrim(rtrim(sprintf('%.2F', $v), '0'), '.');
    }
}
