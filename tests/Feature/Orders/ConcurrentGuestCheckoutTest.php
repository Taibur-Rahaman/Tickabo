<?php

namespace Tests\Feature\Orders;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\RunsConcurrently;
use Tests\TestCase;

/**
 * Task 28 (OD-035): the Task 18 races, for guests. Real races: separate processes and connections, each calling
 * OrderService::createGuest for the same buyer email. MariaDB/MySQL only (skipped on SQLite).
 */
class ConcurrentGuestCheckoutTest extends TestCase
{
    use DatabaseMigrations, RunsConcurrently;

    /**
     * DatabaseMigrations rolls every migration back after the test. Two down() methods refuse on purpose while
     * their data exists: Task 11's (complimentary types) and Task 28's (guest orders cannot get a user_id back).
     * Clear this test's rows first (test data only).
     */
    protected function tearDown(): void
    {
        if (isset($this->app) && in_array(config('database.default'), ['mysql', 'mariadb'], true)) {
            Schema::disableForeignKeyConstraints();
            foreach (['ticket_credentials', 'tickets', 'payments', 'inventory_reservations', 'order_items', 'order_idempotency_keys', 'orders'] as $table) {
                DB::table($table)->delete();
            }
            Schema::enableForeignKeyConstraints();
            DB::table('ticket_types')->where('is_complimentary', true)->update(['is_complimentary' => false, 'price_minor' => 1]);
        }
        parent::tearDown();
    }

    private function freeType(string $eventId, int $total = 50, int $maxPerOrder = 4): TicketType
    {
        return TicketType::create([
            'event_id' => $eventId, 'name' => 'Guest list', 'price_minor' => 0, 'is_complimentary' => true, 'currency' => 'BDT',
            'total_quantity' => $total, 'max_per_order' => $maxPerOrder, 'status' => 'on_sale',
        ]);
    }

    public function test_concurrent_guest_duplicates_with_one_key_create_one_free_order_and_issue_once(): void
    {
        $this->requireServerDatabase();
        [$event] = $this->publishedEvent();
        $free = $this->freeType($event->id);

        // The same buyer, typed with different case: one buyer email.
        $results = $this->runConcurrently('reserve_guest', array_map(fn (int $i) => [
            'email' => $i % 2 ? 'Race.Buyer@Example.test' : 'race.buyer@example.test',
            'ticket_type_id' => $free->id, 'qty' => 2, 'idempotency_key' => 'same-tap',
        ], range(0, 7)));

        $this->assertSame(8, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertCount(1, collect($results)->pluck('order')->unique(), json_encode($results));
        $this->assertSame(7, collect($results)->where('replayed', true)->count(), json_encode($results));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(2, Ticket::query()->whereNull('holder_user_id')->count());
        $free->refresh();
        $this->assertSame([0, 2], [$free->reserved_quantity, $free->sold_quantity]);
        $this->assertSame(1, DB::table('order_idempotency_keys')->whereNull('user_id')->count());
        $this->assertSame(1, DB::table('order_guest_locks')->count());
        $this->assertSame(7, DB::table('audit_logs')->where('action', 'order.replayed')->count());
        $this->assertSame(0, User::query()->count());
    }

    public function test_concurrent_guest_duplicates_with_one_key_create_one_paid_order_and_one_hold(): void
    {
        $this->requireServerDatabase();
        [, , $paid] = $this->publishedEvent();

        $results = $this->runConcurrently('reserve_guest', array_fill(0, 8,
            ['email' => 'race.buyer@example.test', 'ticket_type_id' => $paid->id, 'qty' => 3, 'idempotency_key' => 'same-tap']));

        $this->assertSame(8, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertCount(1, collect($results)->pluck('order')->unique(), json_encode($results));
        $this->assertSame(1, Order::query()->whereNull('user_id')->count());
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(3, $paid->fresh()->reserved_quantity);
    }

    public function test_concurrent_guest_duplicates_whose_attempts_all_fail_leave_no_key_and_no_error(): void
    {
        $this->requireServerDatabase();
        [, , $paid] = $this->publishedEvent(capacity: 1);

        $results = $this->runConcurrently('reserve_guest', array_fill(0, 8,
            ['email' => 'race.buyer@example.test', 'ticket_type_id' => $paid->id, 'qty' => 2, 'idempotency_key' => 'same-tap']));

        $this->assertSame(8, collect($results)->where('error', 'sold_out')->count(), json_encode($results));
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, DB::table('order_idempotency_keys')->count());
        $this->assertSame(0, $paid->fresh()->reserved_quantity);
    }

    public function test_concurrent_free_guest_orders_without_keys_never_cross_the_per_email_cap(): void
    {
        $this->requireServerDatabase();
        [$event] = $this->publishedEvent();
        $free = $this->freeType($event->id, total: 50, maxPerOrder: 4);

        // Ten at once from one buyer email, and three from another buyer who must not be affected.
        $results = $this->runConcurrently('reserve_guest', array_merge(
            array_fill(0, 10, ['email' => 'race.buyer@example.test', 'ticket_type_id' => $free->id, 'qty' => 1]),
            array_fill(0, 3, ['email' => 'other.buyer@example.test', 'ticket_type_id' => $free->id, 'qty' => 1]),
        ));

        $this->assertSame(7, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertSame(6, collect($results)->where('error', 'capped')->count(), json_encode($results));
        $held = fn (string $email) => (int) DB::table('order_items as oi')->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->whereNull('o.user_id')->where('o.buyer_email', $email)->sum('oi.quantity');
        $this->assertSame([4, 3], [$held('race.buyer@example.test'), $held('other.buyer@example.test')]);
        $free->refresh();
        $this->assertSame([0, 7], [$free->reserved_quantity, $free->sold_quantity]);
    }
}
