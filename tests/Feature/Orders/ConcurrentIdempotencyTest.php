<?php

namespace Tests\Feature\Orders;

use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Support\RunsConcurrently;
use Tests\TestCase;

/** Task 18 (OD-033): real races, separate processes and connections. MariaDB/MySQL only (skipped on SQLite). */
class ConcurrentIdempotencyTest extends TestCase
{
    use DatabaseMigrations, RunsConcurrently;

    /**
     * DatabaseMigrations rolls every migration back after the test, and the Task 11 migration's down() refuses on
     * purpose while complimentary types exist. Turn them into ordinary priced rows first (test data only).
     */
    protected function tearDown(): void
    {
        if (isset($this->app) && in_array(config('database.default'), ['mysql', 'mariadb'], true)) {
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

    public function test_concurrent_duplicates_with_one_key_create_one_free_order_and_issue_once(): void
    {
        $this->requireServerDatabase();
        [$event] = $this->publishedEvent();
        $free = $this->freeType($event->id);
        $customer = $this->user(Role::CUSTOMER);

        $results = $this->runConcurrently('reserve', array_fill(0, 8,
            ['user_id' => $customer->id, 'ticket_type_id' => $free->id, 'qty' => 2, 'idempotency_key' => 'same-tap']));

        $this->assertSame(8, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertCount(1, collect($results)->pluck('order')->unique(), json_encode($results));
        $this->assertSame(7, collect($results)->where('replayed', true)->count(), json_encode($results));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(2, Ticket::query()->count());
        $free->refresh();
        $this->assertSame([0, 2], [$free->reserved_quantity, $free->sold_quantity]);
        $this->assertSame(1, DB::table('order_idempotency_keys')->count());
        $this->assertSame(7, DB::table('audit_logs')->where('action', 'order.replayed')->count());
    }

    public function test_concurrent_duplicates_with_one_key_create_one_paid_order_and_one_hold(): void
    {
        $this->requireServerDatabase();
        [, , $paid] = $this->publishedEvent();
        $customer = $this->user(Role::CUSTOMER);

        $results = $this->runConcurrently('reserve', array_fill(0, 8,
            ['user_id' => $customer->id, 'ticket_type_id' => $paid->id, 'qty' => 3, 'idempotency_key' => 'same-tap']));

        $this->assertSame(8, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertCount(1, collect($results)->pluck('order')->unique(), json_encode($results));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(3, $paid->fresh()->reserved_quantity);
    }

    /**
     * When the request holding the key fails and rolls back, the waiting duplicates contend for the same unique
     * slot (InnoDB may pick a deadlock victim). Each must still end cleanly: sold out, never a database error.
     */
    public function test_concurrent_duplicates_whose_attempts_all_fail_leave_no_key_and_no_error(): void
    {
        $this->requireServerDatabase();
        [, , $paid] = $this->publishedEvent(capacity: 1);
        $customer = $this->user(Role::CUSTOMER);

        $results = $this->runConcurrently('reserve', array_fill(0, 8,
            ['user_id' => $customer->id, 'ticket_type_id' => $paid->id, 'qty' => 2, 'idempotency_key' => 'same-tap']));

        $this->assertSame(8, collect($results)->where('error', 'sold_out')->count(), json_encode($results));
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, DB::table('order_idempotency_keys')->count());
        $this->assertSame(0, $paid->fresh()->reserved_quantity);
    }

    public function test_concurrent_free_orders_without_keys_never_cross_the_per_customer_cap(): void
    {
        $this->requireServerDatabase();
        [$event] = $this->publishedEvent();
        $free = $this->freeType($event->id, total: 50, maxPerOrder: 4);
        $customer = $this->user(Role::CUSTOMER);

        $results = $this->runConcurrently('reserve', array_fill(0, 10,
            ['user_id' => $customer->id, 'ticket_type_id' => $free->id, 'qty' => 1]));

        $this->assertSame(4, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertSame(6, collect($results)->where('error', 'capped')->count(), json_encode($results));
        $this->assertSame(4, Ticket::query()->where('holder_user_id', $customer->id)->count());
        $free->refresh();
        $this->assertSame([0, 4], [$free->reserved_quantity, $free->sold_quantity]);
    }
}
