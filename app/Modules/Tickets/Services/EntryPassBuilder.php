<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\TicketTypeGateService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\EntryPass\EntryPassBackdrop;
use App\Modules\Tickets\EntryPass\EntryPassTicket;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Themes\TicketThemes;
use App\Support\Qr\QrPng;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Task 19 (OD-004 / A2): gathers the ticket data that the ticket email and the PDF entry pass both show.
 * One place, so the email, the PDF and the account page cannot drift apart.
 *
 * - The QR of every ticket is QrPng::render(CredentialService::reveal()), exactly what the account page
 *   returns as qr.value and what the Task 10 email embeds. QR construction (A6) is unchanged.
 * - The raw credential exists only in memory here; it goes into the PNG and nowhere else.
 * - Optional lines are filled only from data that exists: the holder's phone only if the account stores one,
 *   the ticket's frozen terms (sale-time snapshot, Phase 6) only if they exist, the gate only if the ticket's category is bound to one
 *   (OD-049: the comma-joined names of the ACTIVE gates bound to the ticket's type; null when none).
 * - Task 28 (OD-035): a guest order has no account, so the holder name and phone are the buyer's own
 *   (orders.buyer_name / buyer_phone). Everything else on the pass, the QR included, is built the same way.
 * - Brief I: the pass is the ONE view-model of a ticket. The on-screen ticket (forTicket) and the Studio
 *   preview (forPreview) are built here as well, through the same private steps, and drawn by the same
 *   TicketPageComposer as the PDF — the three can no longer show different fields or different data.
 */
final class EntryPassBuilder
{
    public function __construct(private readonly CredentialService $credentials, private readonly TicketTypeGateService $gates) {}

    /** The whole order's pass: every ticket that can still be used. Null when there is none (unpaid, refunded...). */
    public function forOrder(Order $order): ?EntryPass
    {
        if ($order->status !== Order::STATUS_PAID) {
            return null;
        }
        $tickets = $this->usableTickets($order);

        return $tickets === [] ? null : $this->build($order, $tickets);
    }

    /**
     * Tickets that belong on the pass: status `issued` (a consumed, refunded or cancelled ticket cannot get
     * anyone in, and has no QR on the account page either). Same order as the email.
     *
     * @return list<Ticket>
     */
    public function usableTickets(Order $order): array
    {
        // Brief K: once the event's validation window has closed (ends_at + grace, OD-032) an
        // unused ticket can no longer get anyone in — no QR on screen, no PDF, like a used one.
        if (self::validationClosed($order)) {
            return [];
        }

        return Ticket::query()->where('order_id', $order->id)->where('status', Ticket::STATUS_ISSUED)
            ->orderBy('order_item_id')->orderBy('sequence')->get()->all();
    }

    /** True when the order's event can no longer validate tickets (past ends_at + grace). */
    public static function validationClosed(Order $order): bool
    {
        $event = Event::query()->find($order->event_id);
        $cutoff = $event?->validationCutoff() ?? $event?->ends_at ?? $event?->starts_at;

        return $cutoff !== null && now()->gt($cutoff);
    }

    /**
     * @param  list<Ticket>  $tickets  tickets of $order, in page order
     *
     * @throws RuntimeException if a ticket has no active credential
     */
    public function build(Order $order, array $tickets): EntryPass
    {
        return $this->assemble($order, $tickets, false);
    }

    /**
     * Brief I: the pass behind the on-screen ticket, and which of its pages this ticket is.
     *
     * A usable ticket of a paid order is drawn from the order's own pass — the very pass the order's PDF is
     * rendered from — so the page on screen IS the page in the download: same data, same "N of M". A ticket
     * that can no longer be used (consumed, refunded, cancelled, revoked) is in no PDF; it is shown alone,
     * with its state as a label and no QR, numbered by its place among all of the order's tickets.
     *
     * @return array{0: EntryPass, 1: int} the pass and the index of this ticket's page
     *
     * @throws RuntimeException if a usable ticket has no active credential
     */
    public function forTicket(Ticket $ticket): array
    {
        $order = Order::query()->findOrFail($ticket->order_id);
        if ($ticket->status === Ticket::STATUS_ISSUED && $order->status === Order::STATUS_PAID) {
            $usable = $this->usableTickets($order);
            foreach ($usable as $i => $candidate) {
                if ($candidate->id === $ticket->id) {
                    return [$this->assemble($order, $usable, false), $i];
                }
            }
        }

        return [$this->assemble($order, [$ticket], true), 0];
    }

    /**
     * Brief I: the Studio preview's pass — one sample ticket for an event and a category, drawn by the same
     * composer as a real ticket. Everything that exists is REAL: the event's title, venue, date, terms and
     * stored header lines; the category's own price and its bound gates (OD-049); the saved (or draft)
     * design, banner and background. Only what cannot exist before a sale is a sample, and the page is
     * labelled a preview: the holder's name and phone, the ticket ID and the order ID. The QR encodes a
     * fixed marker, never a credential.
     *
     * $event may be an unsaved draft copy (ThemeSave::draft) or the Studio's Sample Fest (no database row:
     * it has no category, so its price and gate print as "—"). $images may replace the stored header /
     * background with data URIs (a preset being tried). $overrides are the Studio's sample fields — name,
     * phone, ticket, order — and the header lines being typed (season, tagline, artists; with
     * 'header_lines' => true they REPLACE the stored lines, an empty one meaning "no line").
     *
     * @param  array{banner?: ?string, background?: ?string}  $images
     * @param  array{name?: string, phone?: string, ticket?: string, order?: string, season?: string, tagline?: string, artists?: string, header_lines?: bool}  $overrides
     */
    public function forPreview(Event $event, string $class, array $images = [], array $overrides = []): EntryPass
    {
        $theme = TicketThemes::forEvent($event, $class);
        $pageSize = in_array($theme['page_size'] ?? null, ['A4', 'Legal', 'A3'], true) ? (string) $theme['page_size'] : 'A4';
        [$pageW, $pageH] = \App\Support\Pdf\PdfDocument::sizeFor($pageSize);
        $bannerBytes = array_key_exists('banner', $images) ? self::dataUriBytes($images['banner']) : $this->stored($event->ticket_banner_path, 'banner');
        $backgroundPath = is_string($theme['background_path'] ?? null) && TicketThemes::isBackgroundPath($theme['background_path']) ? $theme['background_path'] : null;
        $backgroundBytes = array_key_exists('background', $images) ? self::dataUriBytes($images['background']) : $this->stored($backgroundPath, 'background');

        // The category's own row, when the event has one by that name: its real price and gates.
        $type = $event->exists ? TicketType::query()->where('event_id', $event->id)->get()
            ->first(fn (TicketType $t) => mb_strtolower(trim((string) $t->name)) === mb_strtolower(trim($class))) : null;
        $gate = $type !== null ? ($this->gates->gateNamesByTicketType($event->id)[$type->id] ?? null) : null;
        $price = $type !== null ? TicketRenderer::price((int) $type->price_minor, (string) ($type->currency ?: 'BDT'), (bool) $type->is_complimentary) : '';

        $lines = TicketThemes::headerLines($event);
        $text = fn (string $key): ?string => isset($overrides[$key]) && trim((string) $overrides[$key]) !== '' ? trim((string) $overrides[$key]) : null;
        foreach (['season', 'tagline', 'artists'] as $key) {
            $lines[$key] = ($overrides['header_lines'] ?? false) ? $text($key) : ($text($key) ?? $lines[$key]);
        }
        $when = self::when($event);

        return new EntryPass(
            orderCode: $text('order') ?? 'OR-PREVIEW00',
            holderName: $text('name') ?? 'Sample Holder',
            holderPhone: $text('phone') ?? '01XXXXXXXXX',
            eventTitle: (string) $event->title,
            venue: (string) ($event->venue ?? ''),
            startsAt: $when['long'],
            terms: self::optional($event, 'terms'),
            tickets: [new EntryPassTicket(
                code: $text('ticket') ?? 'TK-PREVIEW00',
                ticketType: $class,
                gate: $gate,
                qrPng: QrPng::render('TICKABO-PREVIEW-NOT-A-TICKET'),
                price: $price,
            )],
            theme: $theme,
            bannerPng: self::bannerPng($bannerBytes, (string) ($theme['fit'] ?? 'image'), self::matte($theme, $backgroundBytes !== null)),
            shortDate: $when['short'],
            city: self::city($event->venue),
            backgroundPng: self::backgroundPng($backgroundBytes, $theme, $pageH / $pageW),
            glassOpacity: max(0, min(100, (int) ($theme['glass_opacity'] ?? TicketThemes::GLASS_OPACITY_DEFAULT))),
            season: $lines['season'],
            tagline: $lines['tagline'],
            artists: $lines['artists'],
            datePill: $when['pill'],
            pageSize: $pageSize,
            eventCode: (string) ($event->public_code ?? ''),
            preview: true,
        );
    }

    /**
     * @param  list<Ticket>  $tickets  tickets of $order, in page order
     * @param  bool  $screen  the on-screen view of a ticket that may no longer be usable: such a ticket gets
     *                        no QR, and is numbered by its place among all of the order's tickets
     *
     * @throws RuntimeException if a usable ticket has no active credential
     */
    private function assemble(Order $order, array $tickets, bool $screen): EntryPass
    {
        $event = Event::query()->findOrFail($order->event_id);
        $owner = $order->user_id === null ? null : User::query()->find($order->user_id);
        $guest = $order->user_id === null; // Task 28: no account; the buyer columns name the holder
        $types = TicketType::query()->whereIn('id', array_map(fn (Ticket $t) => $t->ticket_type_id, $tickets))->pluck('name', 'id');
        $tz = $event->timezone ?: config('app.timezone', 'UTC');
        $when = self::when($event);
        // Brief I: where this ticket stands among ALL of its order's tickets — the numbering of a ticket
        // shown on its own on screen.
        $orderTickets = $screen ? DB::table('tickets')->where('order_id', $order->id)
            ->orderBy('order_item_id')->orderBy('sequence')->orderBy('id')->pluck('id')->all() : [];

        $entries = [];
        // OD-049: the gate printed on the pass comes from the organizer's category–gate bindings —
        // one query for every ticket in the order, not one per ticket. Inactive gates are not shown.
        // Brief H, H-B1: the PRICE cell (same value + formatting as the HTML preview) needs the
        // order item's unit price and the type's complimentary flag, likewise one query each.
        $gateNames = $this->gates->gateNamesByTicketType($event->id);
        $unitPrices = \App\Modules\Orders\Models\OrderItem::query()->whereIn('id', array_map(fn (Ticket $t) => $t->order_item_id, $tickets))->pluck('unit_price_minor', 'id');
        $complimentary = TicketType::query()->whereIn('id', array_map(fn (Ticket $t) => $t->ticket_type_id, $tickets))->pluck('is_complimentary', 'id');
        $currency = (string) ($order->currency ?? 'BDT');
        foreach ($tickets as $t) {
            // A ticket that can no longer be used shows no QR (on screen only; it is never in a PDF).
            $usable = ! $screen || ($t->status === Ticket::STATUS_ISSUED && ! self::validationClosed($order));
            $raw = $usable ? $this->credentials->reveal($t) : null; // same value GET /api/tickets/{code} returns
            if ($usable && $raw === null) {
                throw new RuntimeException('Ticket has no active credential.');
            }
            $position = $screen ? array_search($t->id, $orderTickets, true) : false;
            $entries[] = new EntryPassTicket(
                code: (string) $t->public_code,
                ticketType: (string) ($types[$t->ticket_type_id] ?? ''),
                gate: $gateNames[$t->ticket_type_id] ?? null,
                qrPng: $raw === null ? null : QrPng::render($raw),
                price: TicketRenderer::price((int) ($unitPrices[$t->order_item_id] ?? 0), $currency, (bool) ($complimentary[$t->ticket_type_id] ?? false)),
                notice: self::notice($t, $event, $tz),
                number: $screen ? ($position === false ? 1 : $position + 1) : null,
                of: $screen ? max(1, count($orderTickets)) : null,
            );
            unset($raw);
        }

        // Portal QA #6: every page renders with its ticket's sale-time snapshot, not the event's live
        // theme — a later theme change must not alter already-issued tickets. Phase 6: the snapshot also
        // carries the full-page background (path + fit/position) and the glass opacity, so the layered page
        // is frozen too. The pass look is the first ticket's; a page whose frozen look differs (another
        // category of a mixed order: VIP next to General) carries its own look and is drawn in it.
        // Brief H, H-B1 (gap G3): the paper size is the first ticket's frozen page_size — one PDF
        // document has one size, so a mixed order shares the first ticket's. A3 has the A4 aspect,
        // Legal does not, so the background is flattened at the pass's page aspect.
        $first = $tickets[0] ?? null;
        $firstTheme = $first !== null ? TicketThemes::forTicket($first->theme_snapshot, $event, (string) ($types[$first->ticket_type_id] ?? ''))['theme'] : null;
        $pageSize = in_array($firstTheme['page_size'] ?? null, ['A4', 'Legal', 'A3'], true) ? (string) $firstTheme['page_size'] : 'A4';
        [$pageW, $pageH] = \App\Support\Pdf\PdfDocument::sizeFor($pageSize);
        $pageAspect = $pageH / $pageW;
        $looks = [];
        $lookOf = function (Ticket $t) use (&$looks, $event, $types, $pageAspect): array {
            $class = (string) ($types[$t->ticket_type_id] ?? '') !== '' ? (string) $types[$t->ticket_type_id] : null;
            $frozen = TicketThemes::forTicket($t->theme_snapshot, $event, $class);
            $key = sha1(json_encode($frozen) ?: '');
            if (! isset($looks[$key])) {
                $theme = $frozen['theme'];
                $backgroundPath = is_string($theme['background_path'] ?? null) && TicketThemes::isBackgroundPath($theme['background_path']) ? $theme['background_path'] : null;
                $background = self::backgroundPng($this->stored($backgroundPath, 'background'), $theme, $pageAspect);
                $looks[$key] = [
                    'key' => $key,
                    'theme' => $theme,
                    // Brief H, H-B1 (gap G2): the header fit rides with the banner — 'image' shows
                    // the whole artwork, 'page' fills the fixed slot (cover-crop, as before).
                    'banner' => self::bannerPng($this->stored($frozen['banner_path'], 'banner'), (string) ($theme['fit'] ?? 'image'), self::matte($theme, $background !== null)),
                    'background' => $background,
                    'glass' => max(0, min(100, (int) ($theme['glass_opacity'] ?? TicketThemes::GLASS_OPACITY_DEFAULT))),
                ];
            }

            return $looks[$key];
        };
        $passLook = $first !== null ? $lookOf($first) : ['key' => '', 'theme' => null, 'banner' => null, 'background' => null, 'glass' => TicketThemes::GLASS_OPACITY_DEFAULT];
        foreach ($entries as $i => $entry) {
            $look = $lookOf($tickets[$i]);
            if ($look['key'] !== $passLook['key']) {
                $entries[$i] = new EntryPassTicket($entry->code, $entry->ticketType, $entry->gate, $entry->qrPng,
                    ['theme' => $look['theme'], 'banner' => $look['banner'], 'background' => $look['background'], 'glass' => $look['glass']], $entry->price,
                    $entry->notice, $entry->number, $entry->of);
            }
        }

        // Portal QA #6 (Phase 6): the T&Cs come from the first ticket's sale-time snapshot, like the
        // theme — a later T&C edit must not alter already-issued tickets. Tickets issued before the
        // freeze fall back to the event's live terms (TicketThemes::termsForTicket). Brief H, H-B1:
        // the header lines are frozen the same way, and the date pill follows the shared rule.
        $passTerms = $first !== null ? TicketThemes::termsForTicket($first->theme_snapshot, $event) : self::optional($event, 'terms');
        $headerLines = $first !== null ? TicketThemes::headerLinesForTicket($first->theme_snapshot, $event) : TicketThemes::headerLines($event);

        return new EntryPass(
            orderCode: (string) $order->public_code,
            holderName: (string) ($guest ? $order->buyer_name : ($owner?->name ?? '')),
            holderPhone: $guest ? self::optional($order, 'buyer_phone') : ($owner ? self::optional($owner, 'phone') : null),
            eventTitle: (string) $event->title,
            venue: (string) ($event->venue ?? ''),
            startsAt: $when['long'],
            terms: $passTerms,
            tickets: $entries,
            // OD-042 (Fix 1 rebase): the theme resolves per ticket class — a per-category saved design wins
            // for that class. The pass is one order, so the first ticket's class decides the pass theme;
            // a multi-class order still renders every page in that one theme.
            theme: $passLook['theme'],
            bannerPng: $passLook['banner'],
            shortDate: $when['short'],
            city: self::city($event->venue),
            backgroundPng: $passLook['background'],
            glassOpacity: $passLook['glass'],
            season: $headerLines['season'],
            tagline: $headerLines['tagline'],
            artists: $headerLines['artists'],
            datePill: $when['pill'],
            pageSize: $pageSize,
            eventCode: (string) ($event->public_code ?? ''),
        );
    }

    /**
     * Brief I: the event's date, formatted ONCE for every ticket surface, in the event's timezone:
     *   long   "Saturday, 5 December 2026, 7:00 PM (Asia/Dhaka)"  (the ticket email)
     *   short  "Sat 5 Dec 2026, 7:00 PM (Asia/Dhaka)"             (the ticket's grid and footer — the Studio preview's format)
     *   pill   "DEC 5 • 2026"                                     (the header date pill)
     * An event without a start time has empty strings; nothing is invented.
     *
     * @return array{long: string, short: string, pill: string}
     */
    private static function when(Event $event): array
    {
        $tz = $event->timezone ?: config('app.timezone', 'UTC');
        if (! $event->starts_at) {
            return ['long' => '', 'short' => '', 'pill' => ''];
        }
        $startsAt = Carbon::parse($event->starts_at)->setTimezone($tz);

        return [
            'long' => $startsAt->format('l, j F Y, g:i A').' ('.$tz.')',
            'short' => $startsAt->format('D j M Y, g:i A').' ('.$tz.')',
            'pill' => TicketThemes::datePill($event->starts_at, $tz) ?? '',
        ];
    }

    /** Brief I: the label for a ticket that cannot (or can no longer) be used, or null for a usable one. */
    private static function notice(Ticket $ticket, Event $event, string $tz): ?string
    {
        return match ($ticket->status) {
            Ticket::STATUS_CONSUMED => 'Used'.($ticket->consumed_at ? ' at '.Carbon::parse($ticket->consumed_at)->setTimezone($tz)->format('D j M Y, g:i A').' ('.$tz.')' : '').'.',
            Ticket::STATUS_REFUNDED => 'Refunded. This ticket is no longer valid.',
            Ticket::STATUS_CANCELLED => 'Cancelled. This ticket is no longer valid.',
            Ticket::STATUS_REVOKED => 'Revoked. This ticket is no longer valid.',
            default => $event->status === Event::STATUS_CANCELLED
                ? 'This event has been cancelled.'
                : (($cutoff = $event->validationCutoff() ?? $event->ends_at ?? $event->starts_at) !== null && now()->gt($cutoff)
                    ? 'This event has ended. This ticket is no longer valid.'
                    : null),
        };
    }

    /** The city is the part of the venue after the last comma ("Test Hall, Dhaka" -> "Dhaka"). */
    private static function city(?string $venue): string
    {
        if ($venue === null || trim($venue) === '') {
            return '';
        }
        $parts = explode(',', $venue);

        return trim((string) end($parts));
    }

    /**
     * The bytes of a stored header banner / page background, or null when there is none or it cannot be
     * read. Only a path of the right shape on the theme disk is ever opened. Never throws.
     *
     * @param  'banner'|'background'  $kind
     */
    private function stored(?string $path, string $kind): ?string
    {
        if ($path === null || $path === '' || ($kind === 'background' && ! TicketThemes::isBackgroundPath($path))) {
            return null;
        }
        try {
            $disk = Storage::disk((string) config('ticket_themes.'.$kind.'.disk', 'local'));

            return $disk->exists($path) ? (string) $disk->get($path) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** The bytes inside an image data URI (a preset the Studio is trying), or null. */
    private static function dataUriBytes(?string $uri): ?string
    {
        if ($uri === null || ! preg_match('#^data:image/[a-z+]+;base64,(.+)$#s', $uri, $m)) {
            return null;
        }
        $bytes = base64_decode($m[1], true);

        return $bytes === false || $bytes === '' ? null : $bytes;
    }

    /**
     * Phase 6 (FINAL A4 SPEC, layer 1): a full-page background flattened to an opaque RGB PNG at the page
     * aspect, cover / contain / stretch + position applied (EntryPassBackdrop::flatten). Null when there is
     * none, it cannot be read, or GD is missing: the page is then drawn as the solid-colour design. Never throws.
     */
    private static function backgroundPng(?string $bytes, array $theme, float $pageAspect): ?string
    {
        if ($bytes === null || ! EntryPassBackdrop::available()) {
            return null;
        }
        try {
            $pageBg = (string) ($theme['page_bg'] ?? '#FFFFFF');

            return EntryPassBackdrop::flatten($bytes, (string) ($theme['background_fit'] ?? 'cover'), (string) ($theme['background_position'] ?? 'center'),
                preg_match(TicketThemes::HEX, $pageBg) ? $pageBg : '#FFFFFF', $pageAspect);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The colour a banner's transparent pixels are flattened onto (the ticket image has no alpha channel):
     * what is behind the artwork on the ticket — the page colour under a full-page background, otherwise the
     * header band — so a transparent logo sits on the header instead of in a white box.
     */
    private static function matte(array $theme, bool $overBackground): string
    {
        $pick = $overBackground ? ($theme['page_bg'] ?? null) : ($theme['head_bg'] ?? ($theme['primary'] ?? null));

        return is_string($pick) && preg_match(TicketThemes::HEX, $pick) ? $pick : '#FFFFFF';
    }

    /**
     * A header banner flattened to an opaque RGB PNG, or null when there is no banner, it cannot be read,
     * or GD is missing. Never throws: a banner that fails here falls back to the theme's band, and a PDF
     * failure must never block issuance or the email.
     *
     * Brief H, H-B1 (gap G2 — the header `fit`): 'page' cover-crops to the header slot's aspect
     * (1200 x 533, 2.25:1), as before; 'image' keeps the whole artwork, scaled to fit a 1200 x 1200 box
     * with its own aspect, so nothing is cropped. The composer draws each in the slot the fit asks for.
     */
    private static function bannerPng(?string $bytes, string $fit = 'image', string $matte = '#FFFFFF'): ?string
    {
        if ($bytes === null || ! function_exists('imagecreatefromstring')) {
            return null;
        }
        try {
            $src = @imagecreatefromstring($bytes);
            if ($src === false) {
                return null;
            }
            $w = imagesx($src);
            $h = imagesy($src);
            if ($w <= 0 || $h <= 0) {
                imagedestroy($src);

                return null;
            }
            [$r, $g, $b] = array_map(hexdec(...), str_split(ltrim($matte, '#'), 2));
            if ($fit === 'image') {
                // Fit to image: the whole artwork, scaled to fit a 1200 x 1200 box, aspect kept.
                $scale = min(1200 / $w, 1200 / $h);
                $targetW = max(1, (int) round($w * $scale));
                $targetH = max(1, (int) round($h * $scale));
                $out = imagecreatetruecolor($targetW, $targetH);
                imagefilledrectangle($out, 0, 0, $targetW, $targetH, imagecolorallocate($out, $r, $g, $b));
                imagecopyresampled($out, $src, 0, 0, 0, 0, $targetW, $targetH, $w, $h);
            } else {
                // Fit to page: cover-crop to the header slot's aspect (2.25:1).
                $targetW = 1200;
                $targetH = 533;
                $scale = max($targetW / $w, $targetH / $h);
                $cropW = (int) round($targetW / $scale);
                $cropH = (int) round($targetH / $scale);
                $out = imagecreatetruecolor($targetW, $targetH);
                imagefilledrectangle($out, 0, 0, $targetW, $targetH, imagecolorallocate($out, $r, $g, $b));
                imagecopyresampled($out, $src, 0, 0, (int) round(($w - $cropW) / 2), (int) round(($h - $cropH) / 2),
                    $targetW, $targetH, $cropW, $cropH);
            }
            imagedestroy($src);
            ob_start();
            imagepng($out);
            $png = (string) ob_get_clean();
            imagedestroy($out);

            return $png === '' ? null : $png;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A column that does not exist yet (users.phone, events.terms) reads as null. Raw attributes, so strict
     * mode (preventAccessingMissingAttributes) cannot turn a missing column into an exception.
     */
    private static function optional(\Illuminate\Database\Eloquent\Model $model, string $column): ?string
    {
        $value = $model->getAttributes()[$column] ?? null;
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
