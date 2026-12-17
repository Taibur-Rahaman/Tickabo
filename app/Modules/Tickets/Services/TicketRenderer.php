<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Render\TicketPageComposer;
use App\Modules\Tickets\Render\TicketPageSvg;
use App\Modules\Tickets\Themes\TicketThemes;
use App\Support\Pdf\PdfDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * OD-031 (Task 15): one ticket as a self-contained HTML page, for the holder's account view and for the
 * Studio preview. Read-only. The QR is exactly CredentialService::reveal() for an issued ticket and absent
 * for any other.
 *
 * Brief I: this class no longer has a layout of its own. The ticket used to be an HTML table here
 * (tickets/themed.blade.php) and a separately drawn PDF elsewhere, and the two never matched. Now the
 * ticket is built as an EntryPass (EntryPassBuilder — the same view-model the PDF is made from), composed
 * by TicketPageComposer (the ONE template) and painted as an inline SVG of the page (TicketPageSvg). The
 * view is only the HTML document around that page. What this returns is the PDF page, shown on screen.
 */
final class TicketRenderer
{
    /**
     * Brief H, H-B1 (gap G4/G12): the standard ten Rules & Regulations — the ONE server-side
     * source of truth. They used to live only in the Studio JS ("Fill in the standard terms")
     * and as a hardcoded fallback in the HTML ticket, while the PDF printed a different
     * 3-sentence generic line. Both renderers now read this list when an event has no custom
     * terms, so the buyer holds the same Rules in HTML and in PDF. Worded verbatim; do not
     * reword one copy — edit this list and both renderers follow.
     *
     * @var list<string>
     */
    public const STANDARD_TERMS = [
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

    public function __construct(private readonly EntryPassBuilder $passes) {}

    /**
     * The holder's ticket. A usable ticket is the page of its order's entry pass — the same page, from the
     * same pass, that the order's PDF holds. $qrFormat is kept for callers that pass it; the QR is always
     * the PNG the PDF embeds.
     */
    public function render(Ticket $ticket, string $qrFormat = 'svg'): string
    {
        [$pass, $index] = $this->passes->forTicket($ticket);

        return $this->html($pass, $index);
    }

    /**
     * The Studio preview: one sample ticket for an event and a category, the same template and the same
     * data path as a real ticket (EntryPassBuilder::forPreview). Phase 6 (Ticket Studio): $images may
     * override the header / background with data URIs (a preset being tried); $event may be an unsaved
     * draft copy (ThemeSave::draft) — read-only either way. Nothing is stored.
     *
     * Brief I: the preview shows what a ticket sold now would print. The event, the category's price and
     * gate, the terms and the stored header lines are real; only the holder, the ticket ID and the order ID
     * are samples ($overrides, from sampleOverrides()), and the page says it is a preview.
     *
     * @param  array{banner?: ?string, background?: ?string}  $images
     * @param  array{name?: string, phone?: string, ticket?: string, order?: string, season?: string, tagline?: string, artists?: string, header_lines?: bool}  $overrides
     */
    public function preview(Event $event, ?string $class = null, array $images = [], array $overrides = []): string
    {
        // Per-category preview (OD-042): the picker shows the saved design for the category
        // being saved; General when no class is given. Category names are the event's own
        // (OD-031), so any clean name is accepted; the controllers pass only names the event knows.
        $class = TicketThemes::cleanClassName($class) ?? 'General';

        return $this->html($this->passes->forPreview($event, $class, $images, $overrides), 0);
    }

    /**
     * The Studio Ticket-info panel's fields, validated from the query string. Only the `sample_*` keys are
     * read; anything else in the query is ignored. An absent or empty value means "keep the default".
     * Never saved here, never rendered on a real ticket.
     *
     * Brief I: a sample value is offered only where real data cannot exist before a sale — the holder's
     * name and phone, the ticket ID and the order ID. The category and the date are the event's own and are
     * no longer overridable (a preview that shows another date than the ticket will print is not a
     * preview). Season, tagline and artists are the event's header lines being typed: `sample_lines=1`
     * says the three values are the whole draft (an empty one = no line), so the preview shows exactly
     * what saving them would print.
     *
     * @return array{name?: string, phone?: string, ticket?: string, order?: string, season?: string, tagline?: string, artists?: string, header_lines?: bool}
     */
    public static function sampleOverrides(Request $request): array
    {
        $data = Validator::make($request->query(), [
            'sample_name' => ['nullable', 'string', 'max:120'],
            'sample_phone' => ['nullable', 'string', 'max:30'],
            'sample_ticket' => ['nullable', 'string', 'max:30'],
            'sample_order' => ['nullable', 'string', 'max:30'],
            'sample_season' => ['nullable', 'string', 'max:60'],
            'sample_tagline' => ['nullable', 'string', 'max:120'],
            'sample_artists' => ['nullable', 'string', 'max:120'],
            'sample_lines' => ['nullable', 'boolean'],
        ])->validate();

        $out = [];
        foreach (['name' => 'sample_name', 'phone' => 'sample_phone', 'ticket' => 'sample_ticket', 'order' => 'sample_order',
            'season' => 'sample_season', 'tagline' => 'sample_tagline', 'artists' => 'sample_artists'] as $to => $from) {
            if (isset($data[$from]) && trim((string) $data[$from]) !== '') {
                $out[$to] = trim((string) $data[$from]);
            }
        }
        if (filter_var($data['sample_lines'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $out['header_lines'] = true;
        }

        return $out;
    }

    /**
     * Phase 6: the event's own Terms & Conditions (admin-set, one per line), or the standard
     * ten when the event has none. Read from the raw attributes so an event without the column
     * never throws. Brief H, H-B1 (gap G4): the standard ten are no longer a null the callers
     * interpret differently — this returns the list itself, so the HTML ticket and the PDF
     * print the same Rules.
     *
     * @return list<string>
     */
    public static function termLines(Event $event): array
    {
        return self::termLinesFrom($event->getAttributes()['terms'] ?? null);
    }

    /**
     * Portal QA #6 (Phase 6): the same split, from a terms string already frozen in a ticket
     * snapshot — the HTML ticket view renders the terms the ticket was sold with, not the event's
     * live terms. Null/empty = the standard ten.
     *
     * @return list<string>
     */
    public static function termLinesFrom(mixed $raw): array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return self::STANDARD_TERMS;
        }
        $lines = array_values(array_filter(array_map(fn ($l) => trim(ltrim(trim($l), "•-* \t")), preg_split('/\R/u', $raw) ?: []), fn ($l) => $l !== ''));

        return $lines === [] ? self::STANDARD_TERMS : $lines;
    }

    public static function price(int $minor, string $currency, bool $complimentary): string
    {
        if ($minor === 0) {
            return $complimentary ? 'Complimentary' : 'Free';
        }
        $symbol = $currency === 'BDT' ? '৳' : $currency.' ';
        $whole = number_format(intdiv($minor, 100));

        return $symbol.$whole.($minor % 100 ? '.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT) : '');
    }

    /**
     * The HTML document around one composed page. The page itself is the inline SVG painted from the
     * TicketPage the PDF is painted from; the document adds nothing to it and has no layout to drift.
     */
    private function html(EntryPass $pass, int $index): string
    {
        $ticket = $pass->tickets[$index];
        $page = (new TicketPageComposer)->compose($pass, $index);
        $theme = ($ticket->look['theme'] ?? null) ?? $pass->theme ?? [];
        [$paperW, $paperH] = PdfDocument::sizeFor($page->paper);

        return view('tickets.themed', [
            'svg' => TicketPageSvg::paint($page, 'tk', $pass->eventTitle.' · '.$ticket->code),
            'title' => $pass->eventTitle,
            'code' => $ticket->code,
            'theme' => $theme,
            'class' => $ticket->ticketType,
            'paper' => $page->paper,
            // The sheet in millimetres, for @page: printing the preview prints the page itself.
            'sheet' => round($paperW * 25.4 / 72, 1).'mm '.round($paperH * 25.4 / 72, 1).'mm',
            'pageBg' => is_string($theme['page_bg'] ?? null) && preg_match(TicketThemes::HEX, $theme['page_bg']) ? $theme['page_bg'] : '#FFFFFF',
        ])->render();
    }
}
