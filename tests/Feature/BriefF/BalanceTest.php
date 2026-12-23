<?php

namespace Tests\Feature\BriefF;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\PayoutRequest;
use App\Modules\Orders\Services\BalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Brief F point 25 (Group E): balance dashboard — organizer + admin, after the 10% commission. */
class BalanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner1;

    private User $owner2;

    private Event $event1;

    private Event $event2;

    private TicketType $general1;

    private TicketType $vip1;

    private TicketType $general2;

    protected function setUp(): void
    {
        parent::setUp();
        $org1 = $this->organizer('Org One');
        $org2 = $this->organizer('Org Two');
        [$this->event1] = $this->publishedEvent($org1);
        [$this->event2] = $this->publishedEvent($org2);
        $this->general1 = TicketType::query()->where('event_id', $this->event1->id)->firstOrFail();
        $this->vip1 = TicketType::create([
            'event_id' => $this->event1->id, 'name' => 'VIP', 'price_minor' => 100000, 'currency' => 'BDT',
            'total_quantity' => 50, 'max_per_order' => 10, 'status' => 'on_sale',
        ]);
        $this->general2 = TicketType::query()->where('event_id', $this->event2->id)->firstOrFail();
        $this->admin = $this->user(Role::SUPER_ADMIN);
        $this->owner1 = $this->user(Role::ORGANIZER, $org1->id);
        $this->owner2 = $this->user(Role::ORGANIZER, $org2->id);

        // Org 1: 2 x General ৳500 + 1 x VIP ৳1000 = ৳2000 gross. Org 2: 1 x General = ৳500 gross.
        $this->pay($this->general1, 2);
        $this->pay($this->vip1, 1);
        $this->pay($this->general2, 1);
        // An UNPAID (pending) order adds nothing to any balance figure.
        $this->order($this->user(Role::CUSTOMER), $this->general1, 1);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function pay(TicketType $type, int $qty): Order
    {
        $order = $this->order($this->user(Role::CUSTOMER), $type, $qty);
        $this->payCallback($order)->assertOk();

        return $order->fresh();
    }

    /**
     * Combine note: Group E wrote this test for a tree WITHOUT Group D, asserting the
     * resolver class did not exist. In the combined tree D is always present, so the
     * premise is gone — but the numbers it proves are the same: an event with no
     * discount still pays the flat 10% through the resolver (20000 on 200000, 10.0%).
     */
    public function test_commission_helper_returns_flat_ten_percent_for_an_event_without_a_discount(): void
    {
        $service = app(BalanceService::class);
        $this->assertSame(20000, $service->commissionFor($this->event1, 200000));
        $this->assertSame(10.0, $service->effectiveFeePercent($this->event1));
    }

    public function test_admin_totals_and_per_organizer_rows(): void
    {
        $this->as($this->admin)->getJson('/api/admin/balance')
            ->assertOk()
            ->assertJsonPath('data.range', 'lifetime')
            ->assertJsonPath('data.totals.gross_minor', 250000)
            ->assertJsonPath('data.totals.commission_minor', 25000)
            ->assertJsonPath('data.totals.net_minor', 225000)
            ->assertJsonPath('data.totals.payouts_sent_minor', 0)
            ->assertJsonPath('data.totals.balance_minor', 225000)
            ->assertJsonPath('data.totals.orders_paid', 3)
            ->assertJsonPath('data.totals.tickets_sold', 4)
            ->assertJsonPath('data.organizers.0.organizer.name', 'Org One')
            ->assertJsonPath('data.organizers.0.gross_minor', 200000)
            ->assertJsonPath('data.organizers.0.commission_minor', 20000)
            ->assertJsonPath('data.organizers.0.balance_minor', 180000)
            ->assertJsonPath('data.organizers.1.organizer.name', 'Org Two')
            ->assertJsonPath('data.organizers.1.gross_minor', 50000)
            ->assertJsonPath('data.organizers.1.commission_minor', 5000)
            ->assertJsonPath('data.organizers.1.balance_minor', 45000);
    }

    public function test_admin_drill_down_organizer_then_event_then_categories(): void
    {
        $orgId = $this->event1->organizer_id;
        $this->as($this->admin)->getJson('/api/admin/balance?organizer_id='.$orgId)
            ->assertOk()
            ->assertJsonPath('data.totals.gross_minor', 200000)
            ->assertJsonPath('data.totals.commission_minor', 20000)
            ->assertJsonPath('data.events.0.event.title', 'Dhaka Live')
            ->assertJsonPath('data.events.0.gross_minor', 200000)
            ->assertJsonPath('data.events.0.commission_minor', 20000)
            ->assertJsonPath('data.events.0.net_minor', 180000)
            ->assertJsonPath('data.events.0.categories.0.ticket_type.name', 'General')
            ->assertJsonPath('data.events.0.categories.0.tickets_sold', 2)
            ->assertJsonPath('data.events.0.categories.0.gross_minor', 100000)
            ->assertJsonPath('data.events.0.categories.1.ticket_type.name', 'VIP')
            ->assertJsonPath('data.events.0.categories.1.tickets_sold', 1)
            ->assertJsonPath('data.events.0.categories.1.gross_minor', 100000);

        $this->as($this->admin)->getJson('/api/admin/balance?event_id='.$this->event1->id)
            ->assertOk()
            ->assertJsonPath('data.totals.gross_minor', 200000)
            ->assertJsonPath('data.totals.commission_minor', 20000)
            ->assertJsonCount(2, 'data.categories');
    }

    /** Brief G item 11 (§H4): the Balance organizer filter — selecting one organizer scopes the
     * summary-card totals AND the per-event/per-category breakdown to that organizer only, and
     * "All" (no organizer_id) restores the full platform view. The page wires the same
     * ?organizer_id= drill-down the "Events" button already used; the dropdown is the new control. */
    public function test_admin_organizer_filter_scopes_totals_and_breakdown_and_all_restores_full_view(): void
    {
        $org1Id = $this->event1->organizer_id;

        // Selecting one organizer: ONLY that organizer's totals + per-event breakdown.
        $res = $this->as($this->admin)->getJson('/api/admin/balance?organizer_id='.$org1Id)->assertOk();
        $res->assertJsonPath('data.totals.gross_minor', 200000)
            ->assertJsonPath('data.totals.commission_minor', 20000)
            ->assertJsonPath('data.totals.net_minor', 180000)
            ->assertJsonPath('data.totals.balance_minor', 180000)
            ->assertJsonPath('data.totals.orders_paid', 2)
            ->assertJsonPath('data.totals.tickets_sold', 3)
            ->assertJsonCount(1, 'data.events')
            ->assertJsonPath('data.events.0.event.title', 'Dhaka Live')
            ->assertJsonPath('data.events.0.gross_minor', 200000)
            ->assertJsonPath('data.events.0.categories.0.ticket_type.name', 'General')
            ->assertJsonPath('data.events.0.categories.0.tickets_sold', 2)
            ->assertJsonPath('data.events.0.categories.0.gross_minor', 100000)
            ->assertJsonPath('data.events.0.categories.1.ticket_type.name', 'VIP')
            ->assertJsonPath('data.events.0.categories.1.tickets_sold', 1)
            ->assertJsonPath('data.events.0.categories.1.gross_minor', 100000);
        // Nothing of the other organizer leaks into the filtered view.
        $this->assertStringNotContainsString('Org Two', $res->getContent());
        $this->assertArrayNotHasKey('organizers', $res->json('data'));

        // The filter composes with the date range: Org One has nothing in a future range.
        $from = now()->addDay()->format('Y-m-d');
        $to = now()->addDays(2)->format('Y-m-d');
        $this->as($this->admin)->getJson("/api/admin/balance?organizer_id={$org1Id}&range=custom&from={$from}&to={$to}")
            ->assertOk()
            ->assertJsonPath('data.totals.gross_minor', 0)
            ->assertJsonPath('data.totals.orders_paid', 0);

        // "All" (no organizer_id) restores the full platform view: both organizers, platform totals.
        $this->as($this->admin)->getJson('/api/admin/balance')
            ->assertOk()
            ->assertJsonPath('data.totals.gross_minor', 250000)
            ->assertJsonPath('data.totals.orders_paid', 3)
            ->assertJsonCount(2, 'data.organizers')
            ->assertJsonPath('data.organizers.0.organizer.name', 'Org One')
            ->assertJsonPath('data.organizers.1.organizer.name', 'Org Two')
            ->assertJsonPath('data.organizers.1.gross_minor', 50000);
    }

    public function test_admin_balance_page_has_the_organizer_filter_wired_like_orders(): void
    {
        $html = $this->panelPage('/admin', $this->admin)->assertOk()->getContent();
        $this->assertStringContainsString('id="fBalanceOrganizer"', $html);
        $js = (string) file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $this->assertStringContainsString('fillBalanceOrganizerFilter', $js);
        $this->assertStringContainsString("on('fBalanceOrganizer', 'change'", $js);
        $this->assertStringContainsString("S.balanceOrganizer = $('fBalanceOrganizer').value || null", $js);
    }

    public function test_admin_date_filter_this_month_lifetime_and_custom(): void
    {
        $this->as($this->admin)->getJson('/api/admin/balance?range=this_month')
            ->assertOk()->assertJsonPath('data.totals.gross_minor', 250000);
        $from = now()->addDay()->format('Y-m-d');
        $to = now()->addDays(2)->format('Y-m-d');
        $this->as($this->admin)->getJson("/api/admin/balance?range=custom&from={$from}&to={$to}")
            ->assertOk()
            ->assertJsonPath('data.totals.gross_minor', 0)
            ->assertJsonPath('data.totals.commission_minor', 0)
            ->assertJsonPath('data.organizers', []);
        $this->as($this->admin)->getJson('/api/admin/balance?range=custom&from='.$to.'&to='.$from)
            ->assertStatus(422);
    }

    public function test_custom_range_missing_a_date_is_rejected_with_the_toast_message(): void
    {
        // Brief G item 8 (§H1): the client clears this banner once the range
        // becomes valid, so the server message must stay exactly this — the
        // 422 fires only while a custom range is genuinely incomplete.
        $from = now()->format('Y-m-d');
        $this->as($this->admin)->getJson("/api/admin/balance?range=custom&from={$from}")
            ->assertStatus(422)
            ->assertJsonPath('message', 'A custom range needs both from and to dates.');
        $this->as($this->admin)->getJson('/api/admin/balance?range=custom&to='.$from)
            ->assertStatus(422)
            ->assertJsonPath('message', 'A custom range needs both from and to dates.');
    }

    public function test_disbursed_and_pending_reserved_both_reduce_available_balance(): void
    {
        PayoutRequest::create([
            'organizer_id' => $this->event1->organizer_id, 'event_id' => $this->event1->id,
            'amount_minor' => 30000, 'currency' => 'BDT', 'method' => 'bKash',
            'status' => PayoutRequest::STATUS_SENT, 'requested_at' => now(), 'processed_at' => now(), 'sent_at' => now(),
        ]);
        PayoutRequest::create([
            'organizer_id' => $this->event1->organizer_id, 'event_id' => $this->event1->id,
            'amount_minor' => 99999, 'currency' => 'BDT', 'method' => 'bKash',
            'status' => PayoutRequest::STATUS_PENDING, 'requested_at' => now(),
        ]);

        $this->as($this->admin)->getJson('/api/admin/balance?organizer_id='.$this->event1->organizer_id)
            ->assertOk()
            ->assertJsonPath('data.totals.net_minor', 180000)
            ->assertJsonPath('data.totals.payouts_sent_minor', 30000)
            ->assertJsonPath('data.totals.payouts_disbursed_minor', 30000)
            ->assertJsonPath('data.totals.pending_reserved_minor', 99999)
            ->assertJsonPath('data.totals.available_minor', 50001)
            ->assertJsonPath('data.totals.balance_minor', 50001);
    }

    public function test_organizer_sees_only_own_events_after_platform_share(): void
    {
        $res = $this->as($this->owner1)->getJson('/api/organizer/balance')
            ->assertOk()
            ->assertJsonPath('data.totals.gross_minor', 200000)
            ->assertJsonPath('data.totals.platform_share_minor', 20000)
            ->assertJsonPath('data.totals.balance_minor', 180000)
            ->assertJsonCount(1, 'data.events')
            ->assertJsonPath('data.events.0.event.title', 'Dhaka Live')
            ->assertJsonPath('data.events.0.platform_share_minor', 20000)
            ->assertJsonPath('data.events.0.categories.0.tickets_sold', 2)
            ->assertJsonPath('data.events.0.categories.1.tickets_sold', 1);
        $this->assertStringNotContainsString('Org Two', $res->getContent());
        // Owner rule (2026-11-26): no pricing-terms wording reaches the organizer panel.
        $this->assertStringNotContainsString('commission', $res->getContent());
        $this->assertStringNotContainsString('fee_percent', $res->getContent());

        $this->as($this->owner2)->getJson('/api/organizer/balance')
            ->assertOk()
            ->assertJsonPath('data.totals.gross_minor', 50000)
            ->assertJsonPath('data.totals.balance_minor', 45000)
            ->assertJsonCount(1, 'data.events');
    }

    public function test_balance_endpoints_refuse_the_wrong_role(): void
    {
        $this->as($this->owner1)->getJson('/api/admin/balance')->assertForbidden();
        $this->as($this->user(Role::CUSTOMER))->getJson('/api/organizer/balance')->assertForbidden();
        $this->as($this->user(Role::CUSTOMER))->getJson('/api/admin/balance')->assertForbidden();
    }

    public function test_empty_platform_reads_as_zeros(): void
    {
        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        \Illuminate\Support\Facades\DB::table('validation_events')->delete();
        \Illuminate\Support\Facades\DB::table('ticket_credentials')->delete();
        \Illuminate\Support\Facades\DB::table('tickets')->delete();
        \Illuminate\Support\Facades\DB::table('payments')->delete();
        \Illuminate\Support\Facades\DB::table('order_items')->delete();
        \Illuminate\Support\Facades\DB::table('inventory_reservations')->delete();
        Order::query()->delete();
        \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();
        $this->as($this->admin)->getJson('/api/admin/balance')
            ->assertOk()
            ->assertJsonPath('data.totals.gross_minor', 0)
            ->assertJsonPath('data.totals.balance_minor', 0)
            ->assertJsonPath('data.organizers', []);
        $this->as($this->owner1)->getJson('/api/organizer/balance')
            ->assertOk()
            ->assertJsonPath('data.totals.gross_minor', 0);
    }
}
