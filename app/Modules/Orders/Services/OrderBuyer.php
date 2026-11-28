<?php

namespace App\Modules\Orders\Services;

use App\Modules\Identity\Models\User;

/**
 * Task 28 (OD-035): who is buying. Either an account (orders.user_id) or a guest (buyer contact columns, no
 * users row, ever). OrderService runs one order path for both; everything that differs is answered here:
 * what is written on the order, which rows count as "this buyer's orders", and what the Task 18
 * Idempotency-Key and the per-buyer mutex are scoped to.
 *
 * Holds a guest's name, email and phone: never log it, never put it in audit metadata or a URL.
 * OD-043: an account order also carries a per-order phone (contact_phone), collected at checkout;
 * accounts still store no phone on the users row.
 */
final class OrderBuyer
{
    private function __construct(
        public readonly ?string $userId,
        public readonly ?string $name = null,
        public readonly ?string $email = null,
        public readonly ?string $phone = null,
    ) {}

    public static function account(User $customer, ?string $phone = null): self
    {
        return new self((string) $customer->id, phone: $phone);
    }

    /** @param  string  $phone  already normalized (BdMobile::normalize) */
    public static function guest(string $name, string $email, string $phone): self
    {
        return new self(null, trim($name), self::normalizeEmail($email), $phone);
    }

    /** How a guest's email is stored and compared: trimmed, lower-cased. */
    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function isGuest(): bool
    {
        return $this->userId === null;
    }

    /** @return array<string, ?string> the buyer columns of a new order */
    public function orderColumns(): array
    {
        return $this->isGuest()
            ? ['user_id' => null, 'buyer_name' => $this->name, 'buyer_email' => $this->email, 'buyer_phone' => $this->phone]
            // OD-043: the account's per-order phone lives in contact_phone, not the guest-only buyer columns
            // (chk_orders_buyer keeps buyer_* NULL on account orders).
            : ['user_id' => $this->userId, 'contact_phone' => $this->phone];
    }

    /**
     * Restricts an orders query to this buyer's own orders. A guest never matches an account's orders and an
     * account never matches a guest's, even when the email is the same.
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  T  $query
     * @return T
     */
    public function scopeOrders($query, string $alias = '')
    {
        $col = fn (string $c) => ($alias === '' ? '' : $alias.'.').$c;

        return $this->isGuest()
            ? $query->whereNull($col('user_id'))->where($col('buyer_email'), $this->email)
            : $query->where($col('user_id'), $this->userId);
    }

    /**
     * Where an Idempotency-Key of this buyer lives in order_idempotency_keys. Accounts: per customer (Task 18).
     * Guests: per buyer email per event, so the event must be known first.
     *
     * @return array<string, string>
     */
    public function keyScope(?string $eventId = null): array
    {
        if (! $this->isGuest()) {
            return ['user_id' => $this->userId];
        }
        if ($eventId === null) {
            throw new \LogicException('A guest idempotency scope needs the event.');
        }

        return ['guest_scope' => hash('sha256', "guest\n".$this->email."\n".$eventId)];
    }

    /**
     * The buyer's mutex row: [table, key column, key]. Accounts keep order_customer_locks (Task 18). Guests use
     * order_guest_locks, keyed by a hash of the email alone, so one address's keyed and complimentary orders
     * run one at a time across all events.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function lock(): array
    {
        return $this->isGuest()
            ? ['order_guest_locks', 'buyer_hash', hash('sha256', "guest\n".$this->email)]
            : ['order_customer_locks', 'user_id', $this->userId];
    }

    /** Audit metadata that marks a guest's rows. Never the contact details. */
    public function auditMeta(): array
    {
        return $this->isGuest() ? ['guest' => true] : [];
    }
}
