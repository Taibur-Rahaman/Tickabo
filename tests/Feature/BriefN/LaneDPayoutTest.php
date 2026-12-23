<?php

namespace Tests\Feature\BriefN;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\PayoutDisbursement;
use App\Modules\Orders\Models\PayoutRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief N item 10 (Lane D): organizer #revenue + linked admin payout page.
 * available = net (gross − platform share) − disbursed − pending reserved,
 * one BalanceService formula behind organizer revenue, admin balance and
 * admin payout. Manual records only; no gateway payout.
 */
class LaneDPayoutTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $orgA;

    private Organizer $orgB;

    private Event $eventA;

    private Event $eventB;

    private User $hostA;

    private User $hostB;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->eventA] = $this->publishedEvent($this->orgA = $this->organizer('Alpha Org'));
        [$this->eventB] = $this->publishedEvent($this->orgB = $this->organizer('Beta Org'));
        $this->hostA = $this->user(Role::ORGANIZER, $this->orgA->id);
        $this->hostB = $this->user(Role::ORGANIZER, $this->orgB->id);
        $this->super = $this->user(Role::SUPER_ADMIN);
        // A: gross 200000, share 20000, net 180000. B: gross 100000, net 90000.
        $this->paid($this->eventA, 200000);
        $this->paid($this->eventB, 100000);
    }

    private function paid(Event $event, int $grossMinor): void
    {
        $o = Order::create(['event_id' => $event->id, 'status' => Order::STATUS_PAID, 'buyer_name' => 'Buyer', 'buyer_email' => 'buyer@example.com', 'buyer_phone' => '01711000111', 'currency' => 'BDT', 'total_minor' => $grossMinor]);
        $o->forceFill(['paid_at' => now()])->save();
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function request(User $u, int $amount): string
    {
        return $this->as($u)->postJson('/api/organizer/payout-requests', [
            'amount_minor' => $amount, 'method' => 'bKash', 'details' => '01711000111',
        ])->assertCreated()->json('data.id');
    }

    public function test_revenue_page_and_balance_load_with_available_math(): void
    {
        $html = $this->panelPage('/organizer', $this->hostA)->assertOk()->getContent();
        $this->assertStringContainsString('data-page="revenue"', $html);
        $this->assertStringContainsString('id="payoutAvailable"', $html);
        $js = (string) file_get_contents(public_path('organizer-assets/dashboard.js'));
        // Root-cause fix: opening #revenue refreshes payout history too, not balance alone.
        $this->assertStringContainsString("name === 'revenue') { await loadBalance(); await loadPayouts(); }", $js);

        $this->as($this->hostA)->getJson('/api/organizer/balance')->assertOk()
            ->assertJsonPath('data.totals.gross_minor', 200000)
            ->assertJsonPath('data.totals.platform_share_minor', 20000)
            ->assertJsonPath('data.totals.net_minor', 180000)
            ->assertJsonPath('data.totals.payouts_disbursed_minor', 0)
            ->assertJsonPath('data.totals.pending_reserved_minor', 0)
            ->assertJsonPath('data.totals.available_minor', 180000)
            ->assertJsonPath('data.totals.balance_minor', 180000);
    }

    public function test_request_above_available_is_refused_and_pending_reserves(): void
    {
        $this->as($this->hostA)->postJson('/api/organizer/payout-requests', ['amount_minor' => 180001, 'method' => 'bKash'])
            ->assertStatus(422)->assertJsonValidationErrors('amount_minor');
        $this->assertSame(0, PayoutRequest::count());

        $this->request($this->hostA, 100000);
        // Pending reserves: only 80000 remains available everywhere.
        $this->as($this->hostA)->getJson('/api/organizer/balance')->assertOk()
            ->assertJsonPath('data.totals.pending_reserved_minor', 100000)
            ->assertJsonPath('data.totals.available_minor', 80000);
        $this->as($this->super)->getJson('/api/admin/balance?organizer_id='.$this->orgA->id)->assertOk()
            ->assertJsonPath('data.totals.pending_reserved_minor', 100000)
            ->assertJsonPath('data.totals.available_minor', 80000)
            ->assertJsonPath('data.totals.balance_minor', 80000);
        $this->as($this->hostA)->postJson('/api/organizer/payout-requests', ['amount_minor' => 80001, 'method' => 'bKash'])
            ->assertStatus(422)->assertJsonValidationErrors('amount_minor');
        $this->request($this->hostA, 80000);
    }

    public function test_partial_then_full_disburse_math_and_history_notes(): void
    {
        $id = $this->request($this->hostA, 100000);

        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/disburse", [
            'amount_minor' => 40000, 'note' => 'First part sent by bKash.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'partial')
            ->assertJsonPath('data.disbursed_minor', 40000)
            ->assertJsonPath('data.remaining_minor', 60000)
            ->assertJsonPath('data.admin_note', 'First part sent by bKash.')
            ->assertJsonPath('data.disbursements.0.amount_minor', 40000)
            ->assertJsonPath('data.disbursements.0.note', 'First part sent by bKash.');

        // net 180000 − disbursed 40000 − reserved 60000 = 80000 available.
        $this->as($this->hostA)->getJson('/api/organizer/balance')->assertOk()
            ->assertJsonPath('data.totals.payouts_disbursed_minor', 40000)
            ->assertJsonPath('data.totals.pending_reserved_minor', 60000)
            ->assertJsonPath('data.totals.available_minor', 80000);
        // Admin payout detail carries the same numbers.
        $this->as($this->super)->getJson("/api/admin/payout-requests/{$id}")->assertOk()
            ->assertJsonPath('data.balance.net_minor', 180000)
            ->assertJsonPath('data.balance.payouts_disbursed_minor', 40000)
            ->assertJsonPath('data.balance.pending_reserved_minor', 60000)
            ->assertJsonPath('data.balance.available_minor', 80000)
            ->assertJsonPath('data.details', '01711000111');

        $this->travel(1)->days();
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/disburse", [
            'amount_minor' => 60000, 'note' => 'Rest cleared.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'sent')
            ->assertJsonPath('data.disbursed_minor', 100000)
            ->assertJsonPath('data.remaining_minor', 0)
            ->assertJsonCount(2, 'data.disbursements');
        $this->assertNotNull(PayoutRequest::findOrFail($id)->sent_at);
        $this->assertSame(2, PayoutDisbursement::count());

        // net 180000 − disbursed 100000 − reserved 0 = 80000.
        $this->as($this->super)->getJson('/api/admin/balance?organizer_id='.$this->orgA->id)->assertOk()
            ->assertJsonPath('data.totals.payouts_disbursed_minor', 100000)
            ->assertJsonPath('data.totals.pending_reserved_minor', 0)
            ->assertJsonPath('data.totals.available_minor', 80000);

        // Organizer history: requested date, cleared dates, amounts, notes.
        $row = $this->as($this->hostA)->getJson('/api/organizer/payout-requests')->assertOk()->json('data.0');
        $this->assertNotNull($row['requested_at']);
        $this->assertNotNull($row['sent_at']);
        $this->assertSame([40000, 60000], array_column($row['disbursements'], 'amount_minor'));
        $this->assertSame('Rest cleared.', $row['admin_note']);
        $this->assertNotNull($row['disbursements'][0]['disbursed_at']);
        $this->assertArrayNotHasKey('details', $row);
    }

    public function test_over_disburse_and_disburse_after_close_are_refused(): void
    {
        $id = $this->request($this->hostA, 50000);
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/disburse", ['amount_minor' => 50001])
            ->assertStatus(422)->assertJsonValidationErrors('amount_minor');
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/disburse", ['amount_minor' => '50000'])
            ->assertStatus(422)->assertJsonValidationErrors('amount_minor');
        $this->assertSame(0, PayoutDisbursement::count());
        $this->assertSame('pending', PayoutRequest::findOrFail($id)->status);

        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/disburse", ['amount_minor' => 50000])->assertOk();
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/disburse", ['amount_minor' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('payout_request');
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/reject", ['note' => 'too late'])
            ->assertStatus(422)->assertJsonValidationErrors('payout_request');
    }

    public function test_reject_with_note_releases_reservation_and_keeps_disbursed(): void
    {
        $id = $this->request($this->hostA, 100000);
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/reject", ['note' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('note');
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/disburse", ['amount_minor' => 30000])->assertOk();
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/reject", ['note' => 'Account details wrong for the rest.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.admin_note', 'Account details wrong for the rest.')
            ->assertJsonPath('data.disbursed_minor', 30000);
        $this->assertNotNull(PayoutRequest::findOrFail($id)->rejected_at);

        // net 180000 − disbursed 30000 − reserved 0 = 150000.
        $this->as($this->hostA)->getJson('/api/organizer/balance')->assertOk()
            ->assertJsonPath('data.totals.available_minor', 150000)
            ->assertJsonPath('data.totals.pending_reserved_minor', 0);
        $row = $this->as($this->hostA)->getJson('/api/organizer/payout-requests')->assertOk()->json('data.0');
        $this->assertSame('Account details wrong for the rest.', $row['admin_note']);
        $this->assertNotNull($row['rejected_at']);
    }

    public function test_other_organizer_isolation_and_admin_search(): void
    {
        $a = $this->request($this->hostA, 50000);
        $b = $this->request($this->hostB, 40000);

        $rowsB = $this->as($this->hostB)->getJson('/api/organizer/payout-requests')->assertOk()
            ->assertJsonPath('meta.total', 1)->json('data');
        $this->assertSame([$b], array_column($rowsB, 'id'));
        $this->as($this->hostB)->getJson('/api/organizer/balance')->assertOk()
            ->assertJsonPath('data.totals.available_minor', 50000); // B net 90000 − reserved 40000
        // Organizer cannot disburse/reject, even its own request.
        $this->as($this->hostA)->postJson("/api/admin/payout-requests/{$a}/disburse", ['amount_minor' => 1])->assertForbidden();
        $this->as($this->hostA)->postJson("/api/admin/payout-requests/{$a}/reject", ['note' => 'x'])->assertForbidden();

        // Admin list: organizer search narrows to Alpha only.
        $found = $this->as($this->super)->getJson('/api/admin/payout-requests?search=Alpha')->assertOk()
            ->assertJsonPath('meta.total', 1)->json('data');
        $this->assertSame([$a], array_column($found, 'id'));
        $this->as($this->super)->getJson('/api/admin/payout-requests?status=partial')->assertOk()
            ->assertJsonPath('meta.total', 0);
        // Admin payout page shell carries search + disburse wiring.
        $html = $this->panelPage('/admin/payout-requests', $this->super)->assertOk()->getContent();
        $this->assertStringContainsString('id="fSearch"', $html);
        $js = (string) file_get_contents(public_path('payout-assets/payout-requests.js'));
        $this->assertStringContainsString("'disburse'", $js);
        $this->assertStringContainsString("'reject'", $js);
    }
}
