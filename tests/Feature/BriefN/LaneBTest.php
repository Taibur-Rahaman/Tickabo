<?php

namespace Tests\Feature\BriefN;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\PayoutRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Brief N Lane B items 3, 6, 9. */
class LaneBTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private $orgA; private $orgB;
    private User $ownerA; private User $ownerB;
    private $eventA; private $eventB;
    private TicketType $typeA; private TicketType $typeB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orgA = $this->organizer('Alpha Events');
        $this->orgB = $this->organizer('Bravo Shows');
        [$this->eventA, , $this->typeA] = $this->publishedEvent($this->orgA, 100, 50000);
        [$this->eventB, , $this->typeB] = $this->publishedEvent($this->orgB, 100, 50000);
        $this->eventA->update(['title' => 'Alpha Night']);
        $this->eventB->update(['title' => 'Bravo Night']);
        $this->admin = $this->user(Role::SUPER_ADMIN);
        $this->ownerA = $this->user(Role::ORGANIZER, $this->orgA->id);
        $this->ownerA->update(['name' => 'Alice Alpha', 'email' => 'alice@alpha.example']);
        $this->ownerB = $this->user(Role::ORGANIZER, $this->orgB->id);
        $this->ownerB->update(['name' => 'Bob Bravo', 'email' => 'bob@bravo.example']);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'sanctum');
    }

    private function pay(TicketType $t, int $qty = 1): void
    {
        $order = $this->order($this->user(Role::CUSTOMER), $t, $qty);
        $this->payCallback($order)->assertOk();
    }

    // Item 3
    public function test_admin_events_organizer_dropdown_and_search_filter(): void
    {
        $all = $this->as($this->admin)->getJson('/api/admin/events?per_page=50')->assertOk();
        $this->assertSame(2, $all->json('meta.total'));
        $opts = collect($all->json('organizers'))->keyBy('id');
        $this->assertSame('alice@alpha.example', $opts[$this->orgA->id]['email']);

        $onlyA = $this->as($this->admin)->getJson('/api/admin/events?organizer_id='.$this->orgA->id)->assertOk();
        $this->assertSame(['Alpha Night'], array_column($onlyA->json('data'), 'title'));

        // Typed search by organizer name, account name, and email each narrow events + dropdown.
        foreach (['Alpha', 'Alice', 'bob@bravo'] as $q) {
            $res = $this->as($this->admin)->getJson('/api/admin/events?organizer_q='.urlencode($q))->assertOk();
            $this->assertSame(1, $res->json('meta.total'), $q);
            $this->assertCount(1, $res->json('organizers'), $q);
        }
        $none = $this->as($this->admin)->getJson('/api/admin/events?organizer_q=zzz-no-match')->assertOk();
        $this->assertSame(0, $none->json('meta.total'));
        $this->assertSame([], $none->json('organizers'));

        // Clear filter = plain call again returns everything; UI carries search+dropdown+clear.
        $html = $this->panelPage('/admin', $this->admin)->assertOk()->getContent();
        foreach (['fEventOrganizerQ', 'fEventOrganizer', 'eventsClear'] as $id) {
            $this->assertStringContainsString($id, $html);
        }
        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $this->assertStringContainsString("p.set('organizer_id', $('fEventOrganizer').value)", $js);
    }

    // Item 6
    public function test_admin_balance_search_eventwise_and_payment_history(): void
    {
        $this->pay($this->typeA, 2); // gross 100000, fee 10000, net 90000
        $this->pay($this->typeB, 1);
        PayoutRequest::create(['organizer_id' => $this->orgA->id, 'event_id' => $this->eventA->id,
            'amount_minor' => 40000, 'currency' => 'BDT', 'method' => 'bank', 'status' => 'sent',
            'requested_at' => now()->subDays(3), 'processed_at' => now()->subDays(3), 'sent_at' => now()->subDays(2)]);
        PayoutRequest::create(['organizer_id' => $this->orgA->id, 'event_id' => $this->eventA->id,
            'amount_minor' => 10000, 'currency' => 'BDT', 'method' => 'bank', 'status' => 'sent',
            'requested_at' => now()->subDay(), 'processed_at' => now()->subDay(), 'sent_at' => now()->subDay()]);
        PayoutRequest::create(['organizer_id' => $this->orgA->id, 'event_id' => $this->eventA->id,
            'amount_minor' => 99900, 'currency' => 'BDT', 'method' => 'bank', 'status' => 'pending',
            'requested_at' => now()]);

        $res = $this->as($this->admin)->getJson('/api/admin/balance?organizer_q='.urlencode('alice@alpha'))->assertOk();
        $this->assertSame([$this->orgA->id], array_column($res->json('data.organizer_options'), 'id'));

        $detail = $this->as($this->admin)->getJson('/api/admin/balance?organizer_id='.$this->orgA->id)->assertOk()->json('data');
        $row = collect($detail['events'])->firstWhere('event.id', $this->eventA->id);
        $this->assertSame(100000, $row['gross_minor']);
        $this->assertSame(10000, $row['commission_minor']);
        $this->assertSame(90000, $row['net_minor']);
        $this->assertSame(50000, $row['payouts_sent_minor']);
        $this->assertSame(40000, $row['remaining_minor']);
        // Brief N item 10 synced math: available = net 90000 - disbursed 50000 - pending reserved 99900.
        $this->assertSame(50000, $detail['totals']['payouts_disbursed_minor']);
        $this->assertSame(99900, $detail['totals']['pending_reserved_minor']);
        $this->assertSame(-59900, $detail['totals']['available_minor']);
        $this->assertSame(-59900, $detail['totals']['balance_minor']);

        $history = $detail['payment_history'];
        $this->assertSame([10000, 40000], array_column($history, 'amount_minor')); // newest first, pending excluded
        $this->assertNotEmpty($history[0]['cleared_at']);
        $this->assertSame($this->eventA->id, $history[0]['event']['id']);

        $html = $this->panelPage('/admin', $this->admin)->assertOk()->getContent();
        foreach (['fBalanceOrganizerQ', 'balanceHistoryBody', 'Payment history (cleared)'] as $s) {
            $this->assertStringContainsString($s, $html);
        }
    }

    // Item 9
    public function test_organizer_orders_only_own_events_two_organizers(): void
    {
        $this->pay($this->typeA);
        $this->pay($this->typeB);
        $orderA = \App\Modules\Orders\Models\Order::where('event_id', $this->eventA->id)->value('public_code');
        $orderB = \App\Modules\Orders\Models\Order::where('event_id', $this->eventB->id)->value('public_code');

        $a = $this->as($this->ownerA)->getJson('/api/organizer/orders?per_page=50')->assertOk();
        $this->assertSame([$orderA], array_column($a->json('data'), 'code'));
        $b = $this->as($this->ownerB)->getJson('/api/organizer/orders?per_page=50')->assertOk();
        $this->assertSame([$orderB], array_column($b->json('data'), 'code'));

        // Other organizer's event filter and order-code search never return it.
        $this->as($this->ownerA)->getJson('/api/organizer/orders?event='.$this->eventB->id)->assertForbidden();
        $search = $this->as($this->ownerA)->getJson('/api/organizer/orders?q='.$orderB)->assertOk();
        $this->assertSame([], $search->json('data'));

        // Even a Super Admin / platform grant on the organizer endpoint sees no orders
        // (no own organizer scope) — platform list is /api/admin/orders only.
        $this->as($this->admin)->getJson('/api/organizer/orders')->assertForbidden();
        $this->as($this->admin)->getJson('/api/organizer/orders?event='.$this->eventA->id)->assertForbidden();
    }
}
