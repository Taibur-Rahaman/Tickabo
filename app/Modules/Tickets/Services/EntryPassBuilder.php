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
        return Ticket::query()->where('order_id', $order->id)->where('status', Ticket::STATUS_ISSUED)
            ->orderBy('order_item_id')->orderBy('sequence')->get()->all();
    }

    /**
     * @param  list<Ticket>  $tickets  tickets of $order, in page order
     *
     * @throws RuntimeException if a ticket has no active credential
     */
    public function build(Order $order, array $tickets): EntryPass
    {
        $event = Event::query()->findOrFail($order->event_id);
        $owner = $order->user_id === null ? null : User::query()->find($order->user_id);
        $guest = $order->user_id === null; // Task 28: no account; the buyer columns name the holder
        $types = TicketType::query()->whereIn('id', array_map(fn (Ticket $t) => $t->ticket_type_id, $tickets))->pluck('name', 'id');
        $tz = $event->timezone ?: config('app.timezone', 'UTC');
        $startsAt = $event->starts_at ? Carbon::parse($event->starts_at)->setTimezone($tz) : null;
        $endsAt = $event->ends_at ? Carbon::parse($event->ends_at)->setTimezone($tz) : null;
        // Short date for the detail grid, e.g. "5 Dec 2026, 7:00 PM – 11:00 PM (Asia/Dhaka)"; the end time
        // only when the event ends the same day it starts.
        $shortDate = $startsAt
            ? $startsAt->format('j M Y, g:i A').($endsAt && $endsAt->isSameDay($startsAt) ? ' – '.$endsAt->format('g:i A') : '').' ('.$tz.')'
            : '';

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
            $raw = $this->credentials->reveal($t); // same value GET /api/tickets/{code} returns
            if ($raw === null) {
                throw new RuntimeException('Ticket has no active credential.');
            }
            $entries[] = new EntryPassTicket(
                code: (string) $t->public_code,
                ticketType: (string) ($types[$t->ticket_type_id] ?? ''),
                gate: $gateNames[$t->ticket_type_id] ?? null,
                qrPng: QrPng::render($raw),
                price: TicketRenderer::price((int) ($unitPrices[$t->order_item_id] ?? 0), $currency, (bool) ($complimentary[$t->ticket_type_id] ?? false)),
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
                $looks[$key] = [
                    'key' => $key,
                    'theme' => $theme,
                    // Brief H, H-B1 (gap G2): the header fit rides with the banner — 'image' shows
                    // the whole artwork, 'page' fills the fixed slot (cover-crop, as before).
                    'banner' => $this->bannerPngFromPath($frozen['banner_path'], (string) ($theme['fit'] ?? 'image')),
                    'background' => $this->backgroundPngFromPath(is_string($theme['background_path'] ?? null) ? $theme['background_path'] : null,
                        (string) ($theme['background_fit'] ?? 'cover'), (string) ($theme['background_position'] ?? 'center'), (string) ($theme['page_bg'] ?? '#FFFFFF'), $pageAspect),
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
                    ['theme' => $look['theme'], 'banner' => $look['banner'], 'background' => $look['background'], 'glass' => $look['glass']], $entry->price);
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
            startsAt: $startsAt ? $startsAt->format('l, j F Y, g:i A').' ('.$tz.')' : '',
            terms: $passTerms,
            tickets: $entries,
            // OD-042 (Fix 1 rebase): the theme resolves per ticket class — a per-category saved design wins
            // for that class. The pass is one order, so the first ticket's class decides the pass theme;
            // a multi-class order still renders every page in that one theme.
            theme: $passLook['theme'],
            bannerPng: $passLook['banner'],
            shortDate: $shortDate,
            city: self::city($event->venue),
            backgroundPng: $passLook['background'],
            glassOpacity: $passLook['glass'],
            season: $headerLines['season'],
            tagline: $headerLines['tagline'],
            artists: $headerLines['artists'],
            datePill: TicketThemes::datePill($event->starts_at, $tz) ?? '',
            pageSize: $pageSize,
        );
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
     * Phase 6 (FINAL A4 SPEC, layer 1): the frozen full-page background flattened to an opaque RGB PNG at the
     * pass's page aspect, cover/contain + position applied (EntryPassBackdrop::flatten). Null when there is none, it
     * cannot be read, or GD is missing: the page is then drawn as the solid-colour design. Never throws.
     */
    private function backgroundPngFromPath(?string $path, string $fit, string $position, string $pageBg, float $pageAspect = 841.89 / 595.28): ?string
    {
        if ($path === null || ! TicketThemes::isBackgroundPath($path) || ! EntryPassBackdrop::available()) {
            return null;
        }
        try {
            $disk = Storage::disk((string) config('ticket_themes.background.disk', 'local'));
            if (! $disk->exists($path)) {
                return null;
            }

            return EntryPassBackdrop::flatten((string) $disk->get($path), $fit, $position, preg_match(TicketThemes::HEX, $pageBg) ? $pageBg : '#FFFFFF', $pageAspect);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The event banner flattened to an opaque RGB PNG, or null when there is no banner, it cannot be read,
     * or GD is missing. Never throws: a banner that fails here falls back to the theme's primary band,
     * and a PDF failure must never block issuance or the email.
     *
     * Brief H, H-B1 (gap G2 — the header `fit`): 'page' cover-crops to the header slot's aspect
     * (1200 x 533, 2.25:1 — the stub art panel is 405x180, the full header 595x264), as before;
     * 'image' keeps the whole artwork, scaled to fit a 1200 x 1200 box with its own aspect, so
     * nothing is cropped. The renderer draws each at the slot the fit asks for.
     */
    /** Same as bannerPngFromPath, from a frozen path (portal QA #6: the banner at sale time). */
    private function bannerPngFromPath(?string $path, string $fit = 'image'): ?string
    {
        if ($path === null || ! function_exists('imagecreatefromstring')) {
            return null;
        }
        try {
            $disk = Storage::disk((string) config('ticket_themes.banner.disk', 'local'));
            if (! $disk->exists($path)) {
                return null;
            }
            $src = @imagecreatefromstring((string) $disk->get($path));
            if ($src === false) {
                return null;
            }
            $w = imagesx($src);
            $h = imagesy($src);
            if ($w <= 0 || $h <= 0) {
                imagedestroy($src);

                return null;
            }
            if ($fit === 'image') {
                // Fit to image: the whole artwork, scaled to fit a 1200 x 1200 box, aspect kept.
                $scale = min(1200 / $w, 1200 / $h);
                $targetW = max(1, (int) round($w * $scale));
                $targetH = max(1, (int) round($h * $scale));
                $out = imagecreatetruecolor($targetW, $targetH);
                imagefilledrectangle($out, 0, 0, $targetW, $targetH, imagecolorallocate($out, 255, 255, 255));
                imagecopyresampled($out, $src, 0, 0, 0, 0, $targetW, $targetH, $w, $h);
            } else {
                // Fit to page: cover-crop to the header slot's aspect (2.25:1), flattened onto white
                // (the PDF image has no alpha channel).
                $targetW = 1200;
                $targetH = 533;
                $scale = max($targetW / $w, $targetH / $h);
                $cropW = (int) round($targetW / $scale);
                $cropH = (int) round($targetH / $scale);
                $out = imagecreatetruecolor($targetW, $targetH);
                imagefilledrectangle($out, 0, 0, $targetW, $targetH, imagecolorallocate($out, 255, 255, 255));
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
