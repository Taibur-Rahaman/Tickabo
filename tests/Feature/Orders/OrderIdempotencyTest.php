<?php

namespace Tests\Feature\Orders;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Payments\FakeGateway;
use Tests\TestCase;

/** Task 18 (OD-033): Idempotency-Key on POST /api/orders. */
class OrderIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private Event $event;

    private TicketType $paid;

    private TicketType $free;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer();
        [$this->event, , $this->paid] = $this->publishedEvent($org, capacity: 50);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        $this->free = TicketType::create([
            'event_id' => $this->event->id, 'name' => 'Guest list', 'price_minor' => 0, 'is_complimentary' => true, 'currency' => 'BDT',
            'total_quantity' => 50, 'max_per_order' => 4, 'status' => 'on_sale',
        ]);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function buy(User $customer, TicketType $type, int $qty, ?string $key = null): TestResponse
    {
        $headers = $key === null ? [] : ['Idempotency-Key' => $key];

        return $this->as($customer)->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => $qty]]], $headers);
    }

    public function test_same_key_twice_returns_the_same_free_order_and_moves_stock_and_issues_tickets_once(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $key = (string) Str::uuid();

        $first = $this->buy($customer, $this->free, 2, $key)->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $again = $this->buy($customer, $this->free, 2, $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json('data'), $again->json('data'));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(2, Ticket::query()->count());
        $this->assertSame([0, 2], [$this->free->fresh()->reserved_quantity, $this->free->fresh()->sold_quantity]);
        $this->assertSame(1, DB::table('order_idempotency_keys')->count());
        $this->assertDatabaseMissing('order_idempotency_keys', ['key_hash' => $key]); // only the hash is stored
    }

    public function test_same_key_twice_on_a_paid_type_returns_the_same_pending_order_with_one_payment_and_one_hold(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $first = $this->buy($customer, $this->paid, 3, 'retry-1')->assertCreated();
        $again = $this->buy($customer, $this->paid, 3, 'retry-1')->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json('data.public_code'), $again->json('data.public_code'));
        $this->assertSame($first->json('data.payment.reference'), $again->json('data.payment.reference'));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, DB::table('inventory_reservations')->count());
        $this->assertSame(3, $this->paid->fresh()->reserved_quantity);
    }

    public function test_a_replay_returns_the_original_hosted_checkout_url(): void
    {
        config(['tickabo.payments.drivers.fakepay' => ['class' => FakeGateway::class, 'secret' => bin2hex(random_bytes(32))], 'tickabo.payments.driver' => 'fakepay']);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
        $customer = $this->user(Role::CUSTOMER);

        $url = $this->buy($customer, $this->paid, 1, 'k')->assertCreated()->json('data.payment.redirect_url');
        $this->assertNotEmpty($url);
        $this->buy($customer, $this->paid, 1, 'k')->assertCreated()->assertJsonPath('data.payment.redirect_url', $url);
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_a_different_key_or_no_key_creates_a_new_order_as_before(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $a = $this->buy($customer, $this->paid, 1, 'key-a')->assertCreated()->json('data.public_code');
        $b = $this->buy($customer, $this->paid, 1, 'key-b')->assertCreated()->json('data.public_code');
        $c = $this->buy($customer, $this->paid, 1)->assertCreated()->assertHeaderMissing('Idempotent-Replayed')->json('data.public_code');
        $d = $this->buy($customer, $this->paid, 1)->assertCreated()->json('data.public_code');

        $this->assertCount(4, array_unique([$a, $b, $c, $d]));
        $this->assertSame(4, $this->paid->fresh()->reserved_quantity);
        $this->assertSame(2, DB::table('order_idempotency_keys')->count()); // no rows for keyless requests
    }

    public function test_a_key_from_one_customer_never_returns_another_customers_order(): void
    {
        [$alice, $bob] = [$this->user(Role::CUSTOMER), $this->user(Role::CUSTOMER)];
        $aliceOrder = $this->buy($alice, $this->free, 1, 'shared-key')->assertCreated()->json('data.public_code');
        $bobRes = $this->buy($bob, $this->free, 1, 'shared-key')->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

        $this->assertNotSame($aliceOrder, $bobRes->json('data.public_code'));
        $this->assertSame($bob->id, Order::query()->where('public_code', $bobRes->json('data.public_code'))->value('user_id'));
        $this->assertSame(2, Order::query()->count());
    }

    public function test_the_same_key_with_different_items_is_refused_and_creates_nothing(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $orderCode = $this->buy($customer, $this->paid, 1, 'k1')->assertCreated()->json('data.public_code');
        $this->buy($customer, $this->paid, 2, 'k1')->assertStatus(422)->assertJsonValidationErrors('idempotency_key');

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, $this->paid->fresh()->reserved_quantity);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.idempotency_key_reused', 'result' => 'denied',
            'resource_id' => Order::query()->where('public_code', $orderCode)->value('id')]);
    }

    public function test_a_malformed_key_is_refused(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $this->buy($customer, $this->paid, 1, str_repeat('x', 256))->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->buy($customer, $this->paid, 1, 'has space')->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_failed_attempt_does_not_use_up_the_key(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $this->as($this->host)->patchJson("/api/organizer/events/{$this->event->id}/ticket-types/{$this->paid->id}", ['total_quantity' => 1])->assertOk();
        $this->buy($customer, $this->paid, 2, 'k')->assertStatus(409);
        $this->assertSame(0, DB::table('order_idempotency_keys')->count());

        $this->as($this->host)->patchJson("/api/organizer/events/{$this->event->id}/ticket-types/{$this->paid->id}", ['total_quantity' => 5])->assertOk();
        $this->buy($customer, $this->paid, 2, 'k')->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(1, Order::query()->count());
    }

    public function test_a_key_expires_after_its_ttl_and_is_pruned(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $first = $this->buy($customer, $this->paid, 1, 'k')->assertCreated()->json('data.public_code');

        $this->travel(23)->hours();
        $this->assertSame($first, $this->buy($customer, $this->paid, 1, 'k')->assertCreated()->json('data.public_code'));

        $this->travel(2)->hours(); // 25 h after the first request
        $this->artisan('tickabo:expire-reservations')->assertSuccessful(); // releases the stale hold, as in production
        $second = $this->buy($customer, $this->paid, 1, 'k')->assertCreated()->assertHeaderMissing('Idempotent-Replayed')->json('data.public_code');
        $this->assertNotSame($first, $second);
        $this->assertSame(1, DB::table('order_idempotency_keys')->count()); // the expired row was replaced, not duplicated

        $this->travel(25)->hours();
        $this->artisan('tickabo:prune-idempotency-keys')->assertSuccessful();
        $this->assertSame(0, DB::table('order_idempotency_keys')->count());
    }

    public function test_a_replay_still_returns_the_order_after_the_type_sells_out(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $code = $this->buy($customer, $this->free, 1, 'k')->assertCreated()->json('data.public_code');
        $this->as($this->host)->patchJson("/api/organizer/events/{$this->event->id}/ticket-types/{$this->free->id}", ['total_quantity' => 1])->assertOk();

        $this->buy($customer, $this->free, 1, 'k')->assertCreated()->assertJsonPath('data.public_code', $code);
    }

    public function test_replays_are_in_the_organizers_activity_history_and_distinct_from_new_orders(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $code = $this->buy($customer, $this->free, 1, 'k')->assertCreated()->json('data.public_code');
        $this->buy($customer, $this->free, 1, 'k')->assertCreated();
        $orderId = Order::query()->where('public_code', $code)->value('id');

        $rows = collect($this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/activity?action=order.replayed")
            ->assertOk()->json('data'));
        $replayed = $rows->where('action', 'order.replayed')->values();
        $this->assertCount(1, $replayed);
        $this->assertSame($orderId, $replayed[0]['resource_id']);
        $this->assertSame('info', $replayed[0]['result']);
        $this->assertSame($customer->id, $replayed[0]['actor']['id']);
        // The replay carries the short idempotency fingerprint; the raw key is never logged.
        $this->assertNotEmpty($replayed[0]['metadata']['idempotency_key']);
        // Brief F point 21: order-created is no longer kept, so the replay stands alone — the
        // listing must not contain an order.created row for the same order.
        $this->assertFalse($rows->contains('action', 'order.created'));
        $this->assertStringNotContainsString('"k"', (string) AuditLog::query()->pluck('metadata')->toJson());
    }
}
