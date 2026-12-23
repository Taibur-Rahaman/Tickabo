<?php

namespace App\Modules\Orders\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\CheckoutDraft;
use App\Modules\Orders\Models\Order;
use App\Support\BdMobile;
use Illuminate\Database\QueryException;

/**
 * Brief N item 5: capture, link and convert incomplete-checkout draft leads.
 *
 * Capture is an allow-list: the controller validates ONLY name/phone/email/event/items/locale
 * (+ the session token) and hands those here; anything else in the request (card number, CVV,
 * payment fields) is dropped before it can be stored. The session token is stored hashed.
 *
 * Conversion: when an order COMPLETES (status paid — free order at placement, or verified
 * payment), every still-incomplete draft for that event matching the buyer by linked session
 * order, phone or email is marked converted. A pending/failed payment leaves the draft
 * incomplete, which is exactly the lead worth following back.
 */
final class CheckoutDraftService
{
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Upsert the draft for (session, event). Non-empty fields overwrite; an emptied field keeps
     * the last entered value (the lead is what was typed, even if later cleared). Returns null
     * when nothing worth storing was entered yet (no contact field and no quantity).
     *
     * @param  array{name?: ?string, phone?: ?string, email?: ?string, locale?: ?string,
     *               items?: list<array{ticket_type_id: string, quantity: int|string}>}  $fields
     */
    public function capture(string $sessionToken, Event $event, array $fields): ?CheckoutDraft
    {
        $name = self::clean($fields['name'] ?? null, 100);
        $phone = self::cleanPhone($fields['phone'] ?? null);
        $email = self::cleanEmail($fields['email'] ?? null);
        $items = $this->resolveItems($event, $fields['items'] ?? []);
        $quantity = array_sum(array_column($items, 'quantity'));

        if ($name === null && $phone === null && $email === null && $quantity === 0) {
            return null;
        }

        $hash = self::hashToken($sessionToken);
        for ($attempt = 0; ; $attempt++) {
            $draft = CheckoutDraft::query()->firstOrNew([
                'session_token_hash' => $hash,
                'event_id' => $event->id,
            ]);
            $draft->organizer_id = $event->organizer_id;
            $draft->status ??= CheckoutDraft::STATUS_INCOMPLETE;
            if ($name !== null) {
                $draft->name = $name;
            }
            if ($phone !== null) {
                $draft->phone = $phone;
            }
            if ($email !== null) {
                $draft->email = $email;
            }
            if (($fields['items'] ?? null) !== null) {
                $draft->items = $items;
                $draft->quantity = $quantity;
            }
            if (! empty($fields['locale'])) {
                $draft->locale = $fields['locale'];
            }
            $draft->last_seen_at = now();
            try {
                $draft->save();

                return $draft;
            } catch (QueryException $e) {
                // Two debounced posts raced the unique (session, event) key: reload and update.
                if ($attempt >= 1 || ! str_contains(strtolower($e->getMessage()), 'unique')) {
                    throw $e;
                }
            }
        }
    }

    /** Link the session's draft to the order it just placed (converted only once that order pays). */
    public function linkOrder(?string $sessionToken, Order $order): void
    {
        if ($sessionToken === null || $sessionToken === '') {
            return;
        }
        CheckoutDraft::query()
            ->where('session_token_hash', self::hashToken($sessionToken))
            ->where('event_id', $order->event_id)
            ->where('status', CheckoutDraft::STATUS_INCOMPLETE)
            ->update(['order_id' => $order->id, 'updated_at' => now()]);
        if ($order->status === Order::STATUS_PAID) {
            $this->markConvertedForOrder($order);
        }
    }

    /** Mark matching incomplete drafts converted. Called on every transition to paid. */
    public function markConvertedForOrder(Order $order): int
    {
        if ($order->status !== Order::STATUS_PAID) {
            return 0;
        }
        [$phone, $email] = self::orderContact($order);

        return CheckoutDraft::query()
            ->where('event_id', $order->event_id)
            ->where('status', CheckoutDraft::STATUS_INCOMPLETE)
            ->where(function ($w) use ($order, $phone, $email) {
                $w->where('order_id', $order->id);
                if ($phone !== null) {
                    $w->orWhere('phone', $phone);
                }
                if ($email !== null) {
                    $w->orWhere('email', $email);
                }
            })
            ->update([
                'status' => CheckoutDraft::STATUS_CONVERTED,
                'order_id' => $order->id,
                'converted_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /** @return array{0: ?string, 1: ?string} normalized phone, lower-cased email of the buyer */
    public static function orderContact(Order $order): array
    {
        $phone = $order->buyer_phone ?: $order->contact_phone ?: $order->issued_for_phone;
        $email = $order->buyer_email ?: $order->issued_for_email;
        if (($phone === null || $email === null) && $order->user_id !== null) {
            $user = User::query()->find($order->user_id);
            $phone = $phone ?: $user?->phone;
            $email = $email ?: $user?->email;
        }

        return [self::cleanPhone($phone), self::cleanEmail($email)];
    }

    public static function cleanPhone(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $normalized = BdMobile::normalize($raw);
        if ($normalized !== null) {
            return $normalized;
        }
        // Half-typed number: keep the digits as entered (full number once complete), nothing else.
        $digits = preg_replace('/[^0-9+]/', '', trim($raw)) ?? '';

        return $digits === '' ? null : substr($digits, 0, 20);
    }

    public static function cleanEmail(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        return substr(strtolower(trim($raw)), 0, 255);
    }

    private static function clean(?string $raw, int $max): ?string
    {
        if ($raw === null) {
            return null;
        }
        $value = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');

        return $value === '' ? null : substr($value, 0, $max);
    }

    /**
     * Category/qty snapshot: only ticket types of THIS event, names from the database,
     * quantities clamped. Unknown/foreign types are dropped, never stored as sent.
     *
     * @param  list<array{ticket_type_id: string, quantity: int|string}>  $lines
     * @return list<array{ticket_type_id: string, name: string, quantity: int}>
     */
    private function resolveItems(Event $event, array $lines): array
    {
        $wanted = [];
        foreach ($lines as $line) {
            $qty = max(0, min(100, (int) ($line['quantity'] ?? 0)));
            if ($qty > 0 && is_string($line['ticket_type_id'] ?? null)) {
                $wanted[$line['ticket_type_id']] = $qty;
            }
        }
        if ($wanted === []) {
            return [];
        }
        $types = TicketType::query()->where('event_id', $event->id)
            ->whereIn('id', array_keys($wanted))->get()->keyBy('id');
        $items = [];
        foreach ($wanted as $id => $qty) {
            if (isset($types[$id])) {
                $items[] = ['ticket_type_id' => $id, 'name' => $types[$id]->name, 'quantity' => $qty];
            }
        }

        return $items;
    }
}
