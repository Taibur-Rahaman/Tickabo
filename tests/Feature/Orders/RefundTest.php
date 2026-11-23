<?php

namespace Tests\Feature\Orders;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\Role;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\CredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RefundTest extends TestCase
{
    use RefreshDatabase;

    /** Paid 2-ticket order on an event of $org. */
    private function paidOrder($org, int $qty = 2): array
    {
        [$event, $gate, $type] = $this->publishedEvent($org, capacity: 10);
        $customer = $this->user(Role::CUSTOMER);
        $order = $this->order($customer, $type, $qty);
        $this->payCallback($order)->assertJson(['outcome' => 'paid']);

        return [$event, $gate, $type, $order->fresh(), $customer];
    }

    public function test_organizer_a_cannot_list_or_refund_organizer_b_orders_and_tickets(): void
    {
        $orgA = $this->organizer('A');
        $orgB = $this->organizer('B');
        [$eventB, , $typeB, $orderB] = $this->paidOrder($orgB);
        $a = $this->user(Role::ORGANIZER, $orgA->id);

        $this->actingAs($a, 'sanctum')->getJson("/api/organizer/orders?event={$eventB->id}")->assertForbidden();
        $this->actingAs($a, 'sanctum')->getJson("/api/organizer/events/{$eventB->id}/tickets")->assertForbidden();
        $this->actingAs($a, 'sanctum')->postJson("/api/organizer/events/{$eventB->id}/orders/{$orderB->public_code}/refund", ['reason' => 'mine now'])->assertForbidden();
        $this->actingAs($a, 'sanctum')->postJson("/api/admin/orders/{$orderB->public_code}/refund", ['reason' => 'via admin route'])->assertForbidden();
        $this->assertSame([], $this->actingAs($a, 'sanctum')->getJson('/api/organizer/orders')->json('data')); // unfiltered list: own events only

        $this->assertSame(3, AuditLog::query()->where('action', 'organizer.access_denied')->where('actor_user_id', $a->id)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.order_refund', 'result' => 'denied', 'actor_user_id' => $a->id]);
        $this->assertSame(Order::STATUS_PAID, $orderB->fresh()->status);
        $this->assertSame(2, $typeB->fresh()->sold_quantity);
    }

    public function test_organizer_lists_own_orders_and_tickets_without_any_credential(): void
    {
        $org = $this->organizer();
        [$event, , , $order, $customer] = $this->paidOrder($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $hashes = DB::table('ticket_credentials')->pluck('credential_hash')->all();
        $raws = Ticket::query()->where('order_id', $order->id)->get()->map(fn ($t) => app(CredentialService::class)->reveal($t))->all();

        $orders = $this->actingAs($owner, 'sanctum')->getJson("/api/organizer/orders?event={$event->id}&status=paid")->assertOk()
            ->assertJsonPath('data.0.code', $order->public_code)->assertJsonPath('data.0.total_minor', 100000)->assertJsonPath('data.0.customer.email', $customer->email);
        $tickets = $this->actingAs($owner, 'sanctum')->getJson("/api/organizer/events/{$event->id}/tickets")->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.holder.email', $customer->email)->assertJsonPath('data.0.status', 'issued');

        foreach (array_merge($hashes, $raws) as $secret) {
            $this->assertStringNotContainsString($secret, $orders->getContent());
            $this->assertStringNotContainsString($secret, $tickets->getContent());
        }
    }

    public function test_organizer_refunds_own_paid_order(): void
    {
        $org = $this->organizer();
        [$event, $gate, $type, $order] = $this->paidOrder($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $tickets = Ticket::query()->where('order_id', $order->id)->get();
        $qr = app(CredentialService::class)->reveal($tickets->first());
        $url = "/api/organizer/events/{$event->id}/orders/{$order->public_code}/refund";

        $this->actingAs($owner, 'sanctum')->postJson($url, [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($owner, 'sanctum')->postJson($url, ['reason' => 'Customer cannot attend'])->assertOk()
            ->assertJsonPath('data.status', 'refunded')->assertJsonPath('data.tickets_refunded', 2)->assertJsonPath('data.units_released', 2);

        $this->assertSame(Order::STATUS_REFUNDED, $order->fresh()->status);
        $this->assertSame(Payment::STATUS_REFUNDED, Payment::query()->where('order_id', $order->id)->value('status'));
        $this->assertSame([Ticket::STATUS_REFUNDED], $tickets->map->fresh()->pluck('status')->unique()->values()->all());
        $this->assertSame(0, DB::table('ticket_credentials')->whereIn('ticket_id', $tickets->pluck('id'))->where('status', 'active')->count());
        $this->assertSame(0, $type->fresh()->sold_quantity);
        $audit = DB::table('audit_logs')->where('action', 'order.refunded')->where('resource_id', $order->id)->first();
        $this->assertSame('Customer cannot attend', json_decode($audit->metadata, true)['reason']);
        $this->assertStringNotContainsString($qr, json_encode($audit));

        // Refunded ticket cannot be validated or get a new QR.
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        $this->scan($staff, $dev, $event, $gate, $qr)->assertJson(['entry_allowed' => false]);
        $this->assertSame(Ticket::STATUS_REFUNDED, $tickets->first()->fresh()->status);
        $this->actingAs(\App\Modules\Identity\Models\User::find($order->user_id), 'sanctum')
            ->postJson("/api/tickets/{$tickets->first()->public_code}/rotate")->assertStatus(422);

        // And it cannot be refunded twice.
        $this->actingAs($owner, 'sanctum')->postJson($url, ['reason' => 'again'])->assertStatus(422);
    }

    public function test_used_ticket_is_refunded_but_its_seat_stays_counted(): void
    {
        $org = $this->organizer();
        [$event, $gate, $type, $order] = $this->paidOrder($org);
        $first = Ticket::query()->where('order_id', $order->id)->orderBy('sequence')->first();
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        $this->scan($staff, $dev, $event, $gate, app(CredentialService::class)->reveal($first))->assertJson(['result' => 'valid']);

        $this->actingAs($this->user(Role::ORGANIZER, $org->id), 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/orders/{$order->public_code}/refund", ['reason' => 'Left early, goodwill'])
            ->assertOk()->assertJsonPath('data.tickets_refunded', 2)->assertJsonPath('data.units_released', 1);
        $this->assertSame(1, $type->fresh()->sold_quantity); // the person who entered still occupies a place
    }

    public function test_admin_refunds_any_paid_order_only_with_platform_grant_and_never_twice(): void
    {
        [, , $type, $order] = $this->paidOrder($this->organizer());
        [, , , $pending] = [null, null, null, $this->order($this->user(Role::CUSTOMER), $type, 1)];

        $this->actingAs($this->user(Role::ADMIN), 'sanctum')->postJson("/api/admin/orders/{$order->public_code}/refund", ['reason' => 'test'])->assertForbidden();
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);

        $admin = $this->user(Role::ADMIN, null, ['orders.refund']);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/orders/{$pending->public_code}/refund", ['reason' => 'not paid'])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/orders/{$order->public_code}/refund", ['reason' => 'Event moved, customer asked'])->assertOk();
        $this->assertSame(Order::STATUS_REFUNDED, $order->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.refunded', 'actor_user_id' => $admin->id, 'resource_id' => $order->id]);

        $this->actingAs($this->user(Role::SUPER_ADMIN), 'sanctum')->postJson("/api/admin/orders/{$order->public_code}/refund", ['reason' => 'again'])->assertStatus(422);
    }

    public function test_organizer_cannot_refund_an_order_through_a_different_own_event(): void
    {
        $org = $this->organizer();
        [, , , $order] = $this->paidOrder($org);
        [$otherEvent] = $this->publishedEvent($org);

        $this->actingAs($this->user(Role::ORGANIZER, $org->id), 'sanctum')
            ->postJson("/api/organizer/events/{$otherEvent->id}/orders/{$order->public_code}/refund", ['reason' => 'wrong event'])->assertNotFound();
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
    }
}
