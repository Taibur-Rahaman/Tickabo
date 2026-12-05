<?php

namespace Tests\Feature\Inventory;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Validation\Services\OfflineSyncService;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\CredentialService;
use App\Modules\Tickets\Services\TicketIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** OD-019: a complimentary ticket is a normal ticket whose type has price 0. Same rules everywhere, no payment. */
class ComplimentaryTicketTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private Event $event;

    private TicketType $comp;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer();
        [$this->event] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);

        $id = $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/ticket-types", [
            'name' => 'Guest list', 'price_minor' => 0, 'total_quantity' => 20, 'max_per_order' => 4,
        ])->assertCreated()->assertJsonPath('data.price_minor', 0)->assertJsonPath('data.is_complimentary', true)->json('data.id');
        $this->comp = TicketType::findOrFail($id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    /**
     * Any use of the payment module fails the test: with an unregistered PAYMENT_DRIVER, active() throws
     * UnknownPaymentDriver (OD-026, no fallback), so a free order can only succeed if it never asks.
     */
    private function forbidPaymentModule(): void
    {
        config(['tickabo.payments.driver' => 'not-configured']);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
    }

    private function buyFree(int $qty = 2, ?User $customer = null): array
    {
        $customer ??= $this->user(Role::CUSTOMER);
        $res = $this->as($customer)->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $this->comp->id, 'quantity' => $qty]]]);

        return [$res, $customer];
    }

    public function test_free_order_issues_immediately_with_no_payment_no_driver_and_no_redirect(): void
    {
        $this->forbidPaymentModule();
        [$res, $customer] = $this->buyFree(2);

        $res->assertCreated()
            ->assertJsonPath('data.status', Order::STATUS_PAID)
            ->assertJsonPath('data.total_minor', 0)
            ->assertJsonPath('data.payment', null)
            ->assertJsonMissingPath('data.payment.redirect_url');
        $order = Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail();
        $this->assertNotNull($order->paid_at);
        $this->assertSame(0, Payment::query()->count());

        $tickets = Ticket::query()->where('order_id', $order->id)->get();
        $this->assertCount(2, $tickets);
        $this->assertTrue($tickets->every(fn ($t) => $t->status === Ticket::STATUS_ISSUED && $t->holder_user_id === $customer->id));
        $this->assertSame(2, DB::table('ticket_credentials')->whereIn('ticket_id', $tickets->pluck('id'))->where('status', 'active')->count());
        $this->assertSame([0, 2], [$this->comp->fresh()->reserved_quantity, $this->comp->fresh()->sold_quantity]);
        $this->assertSame(0, DB::table('inventory_reservations')->where('order_id', $order->id)->where('status', 'active')->count());

        // The customer sees them exactly like paid tickets.
        $this->as($customer)->getJson("/api/orders/{$order->public_code}")->assertOk()->assertJsonCount(2, 'data.tickets');
        $this->as($customer)->getJson('/api/tickets')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_issuance_is_idempotent_and_a_second_order_never_touches_the_first(): void
    {
        [$res, $customer] = $this->buyFree(2);
        $order = Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail();
        $first = Ticket::query()->where('order_id', $order->id)->pluck('id')->sort()->values()->all();

        // Replaying the issuance step for the same order issues nothing and moves no inventory.
        DB::transaction(function () use ($order) {
            app(\App\Modules\Inventory\Services\InventoryService::class)->commit($order->id);
            $this->assertSame([], app(TicketIssuer::class)->issueForOrder($order));
        });
        $this->assertSame($first, Ticket::query()->where('order_id', $order->id)->pluck('id')->sort()->values()->all());
        $this->assertSame(2, $this->comp->fresh()->sold_quantity);

        // A second identical request is a second order (same as for paid types): its own tickets, its own stock.
        [$again] = $this->buyFree(2, $customer);
        $again->assertCreated();
        $this->assertNotSame($res->json('data.public_code'), $again->json('data.public_code'));
        $this->assertSame($first, Ticket::query()->where('order_id', $order->id)->pluck('id')->sort()->values()->all());
        $this->assertSame(4, Ticket::query()->where('ticket_type_id', $this->comp->id)->count());
        $this->assertSame(4, $this->comp->fresh()->sold_quantity);
    }

    public function test_free_orders_obey_quantity_limits_and_stock_like_paid_ones(): void
    {
        $this->buyFree(5)[0]->assertUnprocessable(); // max_per_order = 4
        $this->as($this->host)->patchJson("/api/organizer/events/{$this->event->id}/ticket-types/{$this->comp->id}", ['total_quantity' => 3])->assertOk();
        $this->buyFree(4)[0]->assertStatus(409);
        $this->assertSame(0, Ticket::query()->count());
        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_mixed_order_with_a_paid_line_goes_through_payment_as_before(): void
    {
        $paid = TicketType::query()->where('event_id', $this->event->id)->where('is_complimentary', false)->firstOrFail();
        $res = $this->as($this->user(Role::CUSTOMER))->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [
            ['ticket_type_id' => $this->comp->id, 'quantity' => 1], ['ticket_type_id' => $paid->id, 'quantity' => 1],
        ]])->assertCreated()->assertJsonPath('data.status', Order::STATUS_PENDING_PAYMENT)->assertJsonPath('data.payment.provider', 'simulated');
        $this->assertSame($paid->price_minor, $res->json('data.total_minor'));
        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_complimentary_ticket_validates_online_like_a_paid_ticket(): void
    {
        [$res, $customer] = $this->buyFree(1);
        $ticket = Ticket::query()->where('ticket_type_id', $this->comp->id)->firstOrFail();
        $cred = app(CredentialService::class)->reveal($ticket);
        $gate = $this->event->gates()->first();
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $this->event, $gate, $dev['device']);

        $this->scan($staff, $dev, $this->event, $gate, $cred)->assertJson(['result' => 'valid', 'entry_allowed' => true]);
        $this->scan($staff, $dev, $this->event, $gate, $cred)->assertJson(['result' => 'already_used', 'entry_allowed' => false]);
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
    }

    public function test_complimentary_ticket_is_in_the_gate_snapshot_and_validates_offline_once(): void
    {
        $this->buyFree(1);
        $ticket = Ticket::query()->where('ticket_type_id', $this->comp->id)->firstOrFail();
        $cred = app(CredentialService::class)->reveal($ticket);
        $gate = $this->event->gates()->first();
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $this->event, $gate, $dev['device']);

        $snap = $this->as($staff)->getJson("/api/scanner/snapshot?event_id={$this->event->id}&gate_id={$gate->id}", $this->deviceHeaders($dev))->assertOk()->json();
        $data = json_decode(base64_decode($snap['payload']), true);
        $this->assertContains(hash('sha256', $cred), array_column($data['tickets'], 'h'));

        $seq = 0;
        $event = function () use (&$seq, $dev, $data, $staff, $gate, $cred) {
            $e = [
                'client_event_id' => (string) Str::uuid(), 'event_id' => $this->event->id, 'gate_id' => $gate->id,
                'staff_user_id' => $staff->id, 'credential_hash' => hash('sha256', $cred), 'local_result' => 'accepted',
                'device_sequence' => ++$seq, 'device_occurred_at' => now()->toIso8601ZuluString('millisecond'),
            ];
            $e['signature'] = base64_encode(sodium_crypto_sign_detached(OfflineSyncService::canonical($dev['device']->id, $data['snapshot_id'], $e), $dev['sk']));

            return $e;
        };
        $sync = fn (array $e) => $this->as($staff)->postJson('/api/scanner/sync', [
            'client_batch_id' => (string) Str::uuid(),
            'snapshot' => ['payload' => $snap['payload'], 'signature' => $snap['signature']],
            'events' => [$e],
        ], $this->deviceHeaders($dev))->assertOk();

        $sync($event())->assertJsonPath('results.0.outcome', 'accepted');
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
        $this->assertNotSame('accepted', $sync($event())->json('results.0.outcome')); // second entry: conflict, never a second admit
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
    }

    public function test_customers_and_other_organizers_cannot_create_complimentary_types(): void
    {
        $body = ['name' => 'Sneaky', 'price_minor' => 0, 'total_quantity' => 100];
        // Existing convention for this endpoint (Task 1, EventPolicy::manageTicketTypes): denyAsNotFound => 404, for both.
        $this->as($this->user(Role::CUSTOMER))->postJson("/api/organizer/events/{$this->event->id}/ticket-types", $body)->assertNotFound();
        $other = $this->user(Role::ORGANIZER, $this->organizer('Other host')->id);
        $this->as($other)->postJson("/api/organizer/events/{$this->event->id}/ticket-types", $body)->assertNotFound();
        $this->as($other)->patchJson("/api/organizer/events/{$this->event->id}/ticket-types/{$this->comp->id}", ['price_minor' => 1000])->assertForbidden();

        $this->assertSame(0, TicketType::query()->where('name', 'Sneaky')->count());
        // A client cannot set the flag itself: it is derived from the price.
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/ticket-types", ['name' => 'Paid', 'price_minor' => 1000, 'total_quantity' => 5, 'is_complimentary' => true])
            ->assertCreated()->assertJsonPath('data.is_complimentary', false);
    }

    public function test_the_database_ties_price_zero_to_the_complimentary_flag(): void
    {
        foreach ([['price_minor' => 0, 'is_complimentary' => false], ['price_minor' => 500, 'is_complimentary' => true]] as $i => $bad) {
            try {
                TicketType::create(['event_id' => $this->event->id, 'name' => "Bad {$i}", 'currency' => 'BDT', 'total_quantity' => 1] + $bad);
                $this->fail('CHECK constraint should reject '.json_encode($bad));
            } catch (\Illuminate\Database\QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_price_lock_applies_in_both_directions(): void
    {
        $paid = TicketType::query()->where('event_id', $this->event->id)->where('is_complimentary', false)->firstOrFail();
        $this->paidTicket($paid);
        $this->buyFree(1);
        $url = fn (TicketType $t) => "/api/organizer/events/{$this->event->id}/ticket-types/{$t->id}";

        $this->as($this->host)->patchJson($url($paid), ['price_minor' => 0])->assertUnprocessable();
        $this->as($this->host)->patchJson($url($this->comp), ['price_minor' => 1000])->assertUnprocessable();
        $this->as($this->host)->patchJson($url($this->comp), ['sale_ends_at' => now()->addDays(2)->toIso8601String()])->assertUnprocessable();
        $this->assertSame([50000, false], [$paid->fresh()->price_minor, $paid->fresh()->is_complimentary]);
        $this->assertSame([0, true], [$this->comp->fresh()->price_minor, $this->comp->fresh()->is_complimentary]);

        // Even after every unit is refunded and released, a type that has had orders never switches kind.
        $order = Order::query()->whereHas('items', fn ($q) => $q->where('ticket_type_id', $this->comp->id))->firstOrFail();
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/orders/{$order->public_code}/refund", ['reason' => 'cleanup'])->assertOk();
        $this->assertSame(0, $this->comp->fresh()->sold_quantity);
        $this->as($this->host)->patchJson($url($this->comp), ['price_minor' => 1000])->assertUnprocessable()->assertJsonValidationErrors('price_minor');

        // Before any order, switching is allowed and the flag follows the price.
        $fresh = $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/ticket-types", ['name' => 'Press', 'price_minor' => 0, 'total_quantity' => 5])->json('data.id');
        $this->as($this->host)->patchJson($url(TicketType::find($fresh)), ['price_minor' => 2500])->assertOk()
            ->assertJsonPath('data.price_minor', 2500)->assertJsonPath('data.is_complimentary', false);
    }

    public function test_a_complimentary_type_alone_lets_an_event_publish_and_is_listed_publicly(): void
    {
        $event = Event::create([
            'organizer_id' => $this->event->organizer_id, 'title' => 'Free gig', 'venue' => 'TSC', 'timezone' => 'Asia/Dhaka',
            'starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(5)->addHours(3), 'status' => Event::STATUS_DRAFT,
        ]);
        $this->as($this->host)->postJson("/api/organizer/events/{$event->id}/ticket-types", [
            'name' => 'Entry', 'price_minor' => 0, 'total_quantity' => 50,
            'sale_starts_at' => now()->subHour()->toIso8601String(), 'sale_ends_at' => now()->addDays(4)->toIso8601String(),
        ])->assertCreated();
        $this->requestAndApprove($this->host, $event);
        $this->bindGates($this->host, $event); // OD-049
        $code = $this->as($this->host)->postJson("/api/organizer/events/{$event->id}/publish")->assertOk()->json('data.public_code');

        $this->getJson("/api/events/{$code}/ticket-types")->assertOk()
            ->assertJsonPath('data.0.price_minor', 0)->assertJsonPath('data.0.is_complimentary', true);
    }

    public function test_creation_and_zero_total_issuance_appear_in_the_organizers_activity(): void
    {
        [$res, $customer] = $this->buyFree(1);
        $order = Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail();

        $rows = collect($this->as($this->host)->getJson('/api/organizer/activity?per_page=100')->assertOk()->json('data'));
        $created = $rows->firstWhere(fn ($r) => $r['action'] === 'ticket_type.created' && $r['resource_id'] === $this->comp->id);
        $this->assertNotNull($created);
        $this->assertSame([0, true, $this->host->id], [$created['metadata']['price_minor'], $created['metadata']['is_complimentary'], $created['actor']['id']]);

        $issued = $rows->firstWhere(fn ($r) => $r['action'] === 'tickets.issued' && $r['resource_id'] === $order->id);
        $this->assertNotNull($issued);
        $this->assertSame([true, 'none', $customer->id], [$issued['metadata']['complimentary'], $issued['metadata']['payment'], $issued['actor']['id']]);
        $this->assertCount(1, $issued['metadata']['ticket_ids']);
        $this->assertSame($this->event->id, $issued['event_id']);

        $placed = $rows->firstWhere(fn ($r) => $r['action'] === 'order.created' && $r['resource_id'] === $order->id);
        $this->assertSame([0, true], [$placed['metadata']['total_minor'], $placed['metadata']['complimentary']]);
    }

    public function test_refunds_behave_like_paid_refunds(): void
    {
        [$res] = $this->buyFree(2);
        $order = Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail();
        [$used, $unused] = Ticket::query()->where('order_id', $order->id)->orderBy('sequence')->get()->all();
        $usedCred = app(CredentialService::class)->reveal($used);
        $unusedCred = app(CredentialService::class)->reveal($unused);
        $gate = $this->event->gates()->first();
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $this->event, $gate, $dev['device']);
        $this->scan($staff, $dev, $this->event, $gate, $usedCred)->assertJson(['result' => 'valid']);

        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/orders/{$order->public_code}/refund", ['reason' => 'Guest cancelled'])
            ->assertOk()->assertJsonPath('data.tickets_refunded', 2)->assertJsonPath('data.units_released', 1)->assertJsonPath('data.refund_mode', 'manual_record');
        $this->assertSame(1, $this->comp->fresh()->sold_quantity); // the guest who entered still counts
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.refunded', 'resource_id' => $order->id]);

        $r = $this->scan($staff, $dev, $this->event, $gate, $unusedCred)->assertJson(['entry_allowed' => false]);
        $this->assertNotSame('valid', $r->json('result'));
        $this->assertSame(Ticket::STATUS_REFUNDED, $unused->fresh()->status);
    }
}
