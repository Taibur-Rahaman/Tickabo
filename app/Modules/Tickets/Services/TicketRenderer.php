<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Themes\BannerStore;
use App\Modules\Tickets\Themes\TicketThemes;
use App\Support\Qr\QrEncoder;
use App\Support\Qr\QrPng;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * OD-031 (Task 15): renders one ticket in its event's theme, for the holder's account view now and the
 * ticket email later (Task 10: call render($ticket, qrFormat: 'png') — most email apps do not show SVG).
 * Read-only. The QR encodes exactly CredentialService::reveal() for issued tickets and nothing for others.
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

    public function __construct(private readonly CredentialService $credentials) {}

    public function render(Ticket $ticket, string $qrFormat = 'svg'): string
    {
        $event = Event::query()->findOrFail($ticket->event_id);
        $raw = $ticket->status === Ticket::STATUS_ISSUED ? $this->credentials->reveal($ticket) : null;
        $details = $this->details($ticket, $event);

        // OD-042 (Fix 2): the ticket's own class gradient (General / VIP / …) rides in the theme.
        // FINAL A4 TICKET SPEC: the full-page background (layer 1) rides with it, embedded.
        // Portal QA #6: an issued ticket renders with its sale-time snapshot, not the event's
        // live theme — a later theme change must not alter it.
        $frozen = TicketThemes::forTicket($ticket->theme_snapshot, $event, $details['ticket_type']);
        $theme = $frozen['theme'];

        return $this->html($details, $theme, BannerStore::dataUri($frozen['banner_path']), BannerStore::backgroundDataUri($theme['background_path'] ?? null), $raw, $qrFormat);
    }

    /**
     * Organizer preview with sample data and a QR that is not a credential. Phase 6 (Ticket Studio):
     * $images may override the header / background with data URIs (a preset tried on Sample Fest, which
     * has no stored images); $event may be an unsaved draft copy (ThemeSave::draft) — read-only either way.
     * Layered Ticket parity: $overrides (from sampleOverrides(), the Studio's Ticket-info panel) replaces
     * the SAMPLE fields only — holder, phone, Ticket ID, Order ID, the displayed date & venue and the
     * class pill label. Nothing is stored and no real ticket is ever touched: a real ticket's name/phone/
     * numbers come from the buyer and the order, and this preview is the only place the overrides render.
     * Brief G item 4 (§D): season, tagline and artists ARE offered as preview-only sample fields too
     * (the demo overlays them on the artwork); a real ticket has no such data on the event, so it
     * renders them only when present — for now that is the preview alone.
     *
     * @param  array{banner?: ?string, background?: ?string}  $images
     * @param  array{name?: string, phone?: string, ticket?: string, order?: string, date?: string, class?: string, season?: string, tagline?: string, artists?: string}  $overrides
     */
    public function preview(Event $event, ?string $class = null, array $images = [], array $overrides = []): string
    {
        // Per-category preview (OD-042): the picker shows the saved design for the category
        // being saved; General when no class is given. Category names are the event's own
        // (OD-031), so any clean name is accepted; the controllers pass only names the event knows.
        $class = TicketThemes::cleanClassName($class) ?? 'General';
        // Brief H, H-B1: the event's own stored header lines are real data, so the preview shows
        // them when set; the demo sample values are only the fallback when nothing is stored.
        $stored = TicketThemes::headerLines($event);
        $sample = [
            'event_title' => $event->title, 'venue' => $event->venue, 'starts_at' => $this->when($event->starts_at, $event->timezone),
            'ticket_type' => $class, 'price' => '৳1,500', 'holder' => 'Sample Holder', 'phone' => '01XXXXXXXXX', 'code' => 'TK-PREVIEW00',
            'order_code' => 'OR-PREVIEW00', 'event_code' => $event->public_code ?? 'EV-DRAFT', 'notice' => 'Preview: this QR is not a ticket.',
            'terms' => self::termLines($event),
            // Brief G item 4 (§D) + Brief H, H-B1: the demo's Sample Fest header lines, preview-only
            // sample values — the same pattern as 'Sample Holder' / 'TK-PREVIEW00' above. They render
            // only when the event has no stored lines of its own (see details()).
            'season' => $stored['season'] ?? 'SEASON 01', 'tagline' => $stored['tagline'] ?? 'A night under the lights', 'artists' => $stored['artists'] ?? 'Artist One • Artist Two',
            'date_short' => $this->shortWhen($event->starts_at, $event->timezone),
            // One sample ticket: "1 of 1" — the numbering rule, not the demo's "1 of 2" (that order
            // really had two tickets; this preview has one).
            'ticket_index' => 1, 'ticket_total' => 1,
        ];
        // Preview-only overrides (Studio Ticket-info panel): an empty string means "keep the sample".
        foreach (['name' => 'holder', 'phone' => 'phone', 'ticket' => 'code', 'order' => 'order_code', 'date' => 'starts_at',
            'season' => 'season', 'tagline' => 'tagline', 'artists' => 'artists'] as $from => $to) {
            if (isset($overrides[$from]) && trim((string) $overrides[$from]) !== '') {
                $sample[$to] = trim((string) $overrides[$from]);
            }
        }
        // A parseable sample date also re-dates the header pill; free text keeps the event's short date.
        if (isset($overrides['date']) && trim((string) $overrides['date']) !== '') {
            $sample['date_short'] = $this->shortWhen($overrides['date'], $event->timezone) ?? $sample['date_short'];
        }
        // The class pill label only — the design lookup above still uses the real category name.
        if (isset($overrides['class']) && trim((string) $overrides['class']) !== '') {
            $sample['class_label'] = trim((string) $overrides['class']);
        }

        $theme = TicketThemes::forEvent($event, $class);
        $banner = array_key_exists('banner', $images) ? $images['banner'] : BannerStore::dataUri($event->ticket_banner_path);
        $background = array_key_exists('background', $images) ? $images['background'] : BannerStore::backgroundDataUri($theme['background_path'] ?? null);

        return $this->html($sample, $theme, $banner, $background, 'TICKABO-PREVIEW-NOT-A-TICKET', 'svg');
    }

    /**
     * The Studio Ticket-info panel's preview-only sample fields, validated from the query string.
     * Only the `sample_*` keys are read; anything else in the query is ignored. An absent or empty
     * value means "keep the sample default". Never saved, never rendered on a real ticket.
     *
     * @return array{name?: string, phone?: string, ticket?: string, order?: string, date?: string, class?: string, season?: string, tagline?: string, artists?: string}
     */
    public static function sampleOverrides(Request $request): array
    {
        $data = Validator::make($request->query(), [
            'sample_name' => ['nullable', 'string', 'max:120'],
            'sample_phone' => ['nullable', 'string', 'max:30'],
            'sample_ticket' => ['nullable', 'string', 'max:30'],
            'sample_order' => ['nullable', 'string', 'max:30'],
            'sample_date' => ['nullable', 'string', 'max:120'],
            'sample_class' => ['nullable', 'string', 'max:60'],
            'sample_season' => ['nullable', 'string', 'max:60'],
            'sample_tagline' => ['nullable', 'string', 'max:120'],
            'sample_artists' => ['nullable', 'string', 'max:120'],
        ])->validate();

        $out = [];
        foreach (['name' => 'sample_name', 'phone' => 'sample_phone', 'ticket' => 'sample_ticket', 'order' => 'sample_order', 'date' => 'sample_date', 'class' => 'sample_class',
            'season' => 'sample_season', 'tagline' => 'sample_tagline', 'artists' => 'sample_artists'] as $to => $from) {
            if (isset($data[$from]) && trim((string) $data[$from]) !== '') {
                $out[$to] = trim((string) $data[$from]);
            }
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

    public function details(Ticket $ticket, Event $event): array
    {
        $r = DB::table('tickets as t')
            ->join('order_items as oi', 'oi.id', '=', 't.order_item_id')
            ->join('ticket_types as tt', 'tt.id', '=', 't.ticket_type_id')
            ->join('orders as o', 'o.id', '=', 't.order_id')
            ->join('users as u', 'u.id', '=', 't.holder_user_id')
            ->where('t.id', $ticket->id)
            ->first(['oi.unit_price_minor', 'o.currency', 'tt.name as type', 'tt.is_complimentary', 'o.public_code as order_code', 'u.name as holder', 'o.buyer_phone as phone']);

        $notice = match ($ticket->status) {
            Ticket::STATUS_CONSUMED => 'Used'.($ticket->consumed_at ? ' at '.$this->when($ticket->consumed_at, $event->timezone) : '').'.',
            Ticket::STATUS_REFUNDED => 'Refunded. This ticket is no longer valid.',
            Ticket::STATUS_CANCELLED => 'Cancelled. This ticket is no longer valid.',
            Ticket::STATUS_REVOKED => 'Revoked. This ticket is no longer valid.',
            default => $event->status === Event::STATUS_CANCELLED ? 'This event has been cancelled.' : null,
        };

        // Brief G item 4 (§D): the header date pill shows the SHORT date ("19 DEC • 2026", no time or
        // timezone — the full date stays in the detail grid and footer). Brief H, H-B1: season /
        // tagline / artists now come from the event's own columns, frozen in the ticket's
        // sale-time snapshot — a real ticket carries them when the admin set them, and omits them
        // when empty (never sample values). The N-of-M numbering is this ticket's position among
        // its order's tickets, in the same order the entry pass lists them (order_item, sequence).
        $orderTickets = DB::table('tickets')->where('order_id', $ticket->order_id)
            ->orderBy('order_item_id')->orderBy('sequence')->orderBy('id')->pluck('id')->all();
        $position = array_search($ticket->id, $orderTickets, true);
        $lines = TicketThemes::headerLinesForTicket($ticket->theme_snapshot, $event);

        return [
            'event_title' => $event->title,
            'venue' => $event->venue,
            'starts_at' => $this->when($event->starts_at, $event->timezone),
            'date_short' => $this->shortWhen($event->starts_at, $event->timezone) ?? '',
            'season' => $lines['season'],
            'tagline' => $lines['tagline'],
            'artists' => $lines['artists'],
            'ticket_index' => $position === false ? 1 : $position + 1,
            'ticket_total' => max(1, count($orderTickets)),
            'ticket_type' => $r->type,
            'price' => self::price((int) $r->unit_price_minor, (string) $r->currency, (bool) $r->is_complimentary),
            'holder' => $r->holder,
            'phone' => $r->phone,
            'code' => $ticket->public_code,
            'order_code' => $r->order_code,
            'event_code' => $event->public_code,
            'notice' => $notice,
            // Portal QA #6 (Phase 6): the HTML ticket shows the terms the ticket was sold with
            // (frozen snapshot), not the event's live terms — a later T&C edit must not alter it.
            'terms' => self::termLinesFrom(TicketThemes::termsForTicket($ticket->theme_snapshot, $event)),
        ];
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

    private function when($at, ?string $tz): string
    {
        return Carbon::parse($at)->setTimezone($tz ?: 'Asia/Dhaka')->format('D j M Y, g:i A').' ('.($tz ?: 'Asia/Dhaka').')';
    }

    /**
     * Brief G item 4 (§D) + Brief H, H-B1: the header date pill — short date only, demo shape
     * "SEP 26 • 2026" (no time, no timezone). One rule for both renderers, in
     * TicketThemes::datePill. Null when the value does not parse (a free-text preview
     * override), so the caller can keep the event's short date instead. Never throws.
     */
    private function shortWhen(mixed $at, ?string $tz): ?string
    {
        return TicketThemes::datePill($at, $tz);
    }

    private function html(array $ticket, array $theme, ?string $banner, ?string $background, ?string $qrValue, string $qrFormat): string
    {
        $qr = null;
        if ($qrValue !== null) {
            $matrix = QrEncoder::encode($qrValue, QrEncoder::ECC_M);
            $markup = $qrFormat === 'png'
                ? '<img src="data:image/png;base64,'.base64_encode(QrPng::fromMatrix($matrix, 6)).'" width="240" height="240" alt="Ticket QR code" style="display:block;border:0;">'
                : QrEncoder::svg($matrix, 240);
            // Only the rendered image carries the credential; it is never put in the page as text.
            $qr = ['markup' => $markup];
        }

        // Brief H, H-B1 (gap G2): the header artwork's own aspect (height/width), read off the
        // banner data URI when it decodes — the preview's header slot follows it when fit is
        // 'image', so the whole artwork shows. Null = unknown, the fixed 180px slot stays.
        $bannerAspect = null;
        if ($banner !== null && preg_match('#^data:image/[a-z]+;base64,(.+)$#s', $banner, $m)) {
            $size = @getimagesizefromstring((string) base64_decode($m[1]));
            if ($size !== false && $size[0] > 0 && $size[1] > 0) {
                $bannerAspect = $size[1] / $size[0];
            }
        }

        // Phase 6 contrast guard: text sitting on a full-page background follows the background as seen
        // through the glass (not the theme's page colour, which the background covers).
        $onBackground = null;
        if ($background !== null && preg_match('#^data:image/[a-z]+;base64,(.+)$#s', $background, $m)) {
            $lum = TicketThemes::imageLuminance((string) base64_decode($m[1]), (int) ($theme['glass_opacity'] ?? 12));
            if ($lum !== null) {
                $onBackground = TicketThemes::guardText((string) ($theme['display_options']['text_color'] ?? 'auto'), $lum);
            }
        }

        return view('tickets.themed', ['ticket' => $ticket, 'theme' => $theme, 'banner' => $banner, 'background' => $background, 'qr' => $qr, 'onBackground' => $onBackground, 'bannerAspect' => $bannerAspect])->render();
    }
}
