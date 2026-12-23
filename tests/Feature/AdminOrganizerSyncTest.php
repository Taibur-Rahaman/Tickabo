<?php

namespace Tests\Feature;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventApprovalRequest;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\StaffConnectRequest;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\PayoutRequest;
use App\Modules\Orders\Models\RefundRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin–organizer sync (Phase 4, p4-4; Brief B §3c): ONE workflow, SAME state in both dashboards.
 *
 * The four shared workflows — event approval + fee, staff connect requests, refund requests,
 * payout requests — already read one shared row each; these tests prove a state change made
 * through one role's API is visible through the other role's API (admin -> organizer and
 * organizer -> admin), and that the panel scripts re-fetch the shared state instead of showing
 * a stale list until reload (MISMATCH-030). No demo data: every row is created through the
 * real APIs. The fee is shown only on the organizer's approval page and in the admin queue —
 * never in the organizer dashboard script, which forbids fee wording by test.
 */
class AdminOrganizerSyncTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private Gate $gate;

    private User $owner;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, $this->gate] = $this->publishedEvent($org);
        $this->owner = $this->user(Role::ORGANIZER, $org->id);
        $this->super = $this->user(Role::SUPER_ADMIN);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();
        app(AccessControl::class)->forget($u); // its memo is per request; one test shares one app instance

        return $this->actingAs($u, 'sanctum');
    }

    /** A draft event created through the API, so its approval request is auto-filed. */
    private function draftEvent(): Event
    {
        $id = $this->as($this->owner)->postJson('/api/organizer/events', [
            'organizer_id' => $this->event->organizer_id, 'title' => 'Sync Gig', 'venue' => 'ICCB',
            'starts_at' => now()->addDays(30)->toIso8601String(), 'ends_at' => now()->addDays(30)->addHours(4)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        return Event::findOrFail($id);
    }

    private function organizerEventRow(Event $event): array
    {
        $listed = $this->as($this->owner)->getJson('/api/organizer/events')->assertOk()->json('data');

        return collect($listed)->firstWhere('id', $event->id);
    }

    private function adminApprovalRow(Event $event): array
    {
        $queue = $this->as($this->super)->getJson('/api/admin/event-approval-requests')->assertOk()->json('data');

        return collect($queue)->firstWhere('event.id', $event->id);
    }

    /** A phone: its own keypair, generated locally. */
    private function phone(): array
    {
        $kp = sodium_crypto_sign_keypair();

        return ['pk' => base64_encode(sodium_crypto_sign_publickey($kp))];
    }

    // ------------------------------------------------------------------ event approval + fee

    public function test_admin_records_the_fee_and_the_organizer_approval_page_shows_it(): void
    {
        // The fee is shown ONLY on the organizer's approval page and to admins — never in the
        // organizer dashboard script (OrganizerDashboardTest forbids fee wording there). Both
        // sides read the same EventApprovalRequest row.
        $this->as($this->super)->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 2500])->assertOk();
        $event = $this->draftEvent();

        // Before the admin acts, the organizer's approval page shows the fee amount, unpaid.
        $this->as($this->owner)->getJson("/api/organizer/events/{$event->id}/approval-request")
            ->assertOk()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.fee_amount_bdt', 2500)
            ->assertJsonPath('data.fee_paid_at', null)
            ->assertJsonPath('data.fee_payment_note', null);

        // The admin records the manual payment on the same row.
        $id = EventApprovalRequest::query()->where('event_id', $event->id)->firstOrFail()->id;
        $this->as($this->super)->postJson("/api/admin/event-approval-requests/{$id}/record-payment",
            ['fee_payment_note' => 'bKash TrxID 9AB1234567'])->assertOk()
            ->assertJsonPath('data.fee_amount_bdt', 2500)
            ->assertJsonPath('data.fee_payment_note', 'bKash TrxID 9AB1234567');

        // The organizer's approval page now carries the same fee state — no second source.
        $own = $this->as($this->owner)->getJson("/api/organizer/events/{$event->id}/approval-request")
            ->assertOk()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.fee_amount_bdt', 2500)
            ->assertJsonPath('data.fee_payment_note', 'bKash TrxID 9AB1234567')->json('data');
        $this->assertNotNull($own['fee_paid_at']);

        // And the admin queue agrees on the same row.
        $adminRow = $this->adminApprovalRow($event);
        $this->assertSame('pending', $adminRow['status']);
        $this->assertSame(2500, $adminRow['fee_amount_bdt']);
        $this->assertSame($own['fee_paid_at'], $adminRow['fee_paid_at']);
        $this->assertSame('bKash TrxID 9AB1234567', $adminRow['fee_payment_note']);
    }

    public function test_admin_approves_and_both_sides_show_approved(): void
    {
        $event = $this->draftEvent();
        $this->requestAndApprove($this->owner, $event, $this->super);

        $this->assertSame('approved', $this->organizerEventRow($event)['approval_request']['status']);
        $this->assertSame('approved', $this->adminApprovalRow($event)['status']);
        $this->as($this->owner)->getJson("/api/organizer/events/{$event->id}/approval-request")
            ->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_organizer_re_requests_after_rejection_and_the_admin_queue_shows_the_new_request(): void
    {
        $event = $this->draftEvent();
        $id = EventApprovalRequest::query()->where('event_id', $event->id)->firstOrFail()->id;
        $this->as($this->super)->postJson("/api/admin/event-approval-requests/{$id}/reject", ['reason' => 'Venue not verified'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        // The organizer sees the rejection on their own list, then files again.
        $this->assertSame('rejected', $this->organizerEventRow($event)['approval_request']['status']);
        $this->as($this->owner)->postJson("/api/organizer/events/{$event->id}/approval-request")
            ->assertCreated()->assertJsonPath('data.status', 'pending');

        // The admin queue shows the new pending request, and the organizer list agrees.
        $adminRow = $this->adminApprovalRow($event);
        $this->assertSame('pending', $adminRow['status']);
        $this->assertSame('pending', $this->organizerEventRow($event)['approval_request']['status']);
        $this->assertSame(2, EventApprovalRequest::query()->where('event_id', $event->id)->count());
    }

    // ------------------------------------------------------------------ staff connect requests

    public function test_admin_approves_a_connect_request_and_the_organizer_sees_it_approved(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $id = $this->as($person)->postJson('/api/scanner/connect-requests',
            ['public_key' => $this->phone()['pk'], 'event_id' => $this->event->id, 'device_name' => 'Rahim phone'])
            ->assertCreated()->json('data.id');

        // The organizer sees it waiting for their event.
        $this->as($this->owner)->getJson("/api/organizer/events/{$this->event->id}/connect-requests")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.status', 'pending');

        // The admin approves it for the same event + gate.
        $this->as($this->super)->postJson("/api/admin/staff-connect-requests/{$id}/approve",
            ['event' => $this->event->public_code, 'gate_id' => $this->gate->id])
            ->assertOk()->assertJsonPath('data.status', 'approved');

        // The organizer's inbox now shows the same approved state, event and gate.
        $this->as($this->owner)->getJson("/api/organizer/events/{$this->event->id}/connect-requests")
            ->assertOk()->assertJsonPath('data.0.status', 'approved')
            ->assertJsonPath('data.0.event.code', $this->event->public_code)
            ->assertJsonPath('data.0.gate.name', $this->gate->name);

        // And the admin list agrees.
        $this->as($this->super)->getJson('/api/admin/staff-connect-requests')
            ->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'approved');
    }

    public function test_organizer_approves_a_connect_request_and_the_admin_list_shows_it(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $id = $this->as($person)->postJson('/api/scanner/connect-requests',
            ['public_key' => $this->phone()['pk'], 'event_id' => $this->event->id, 'device_name' => 'Rahim phone'])
            ->assertCreated()->json('data.id');

        $this->as($this->owner)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/approve",
            ['gate_id' => $this->gate->id])->assertOk()->assertJsonPath('data.status', 'approved');

        $this->as($this->super)->getJson('/api/admin/staff-connect-requests')
            ->assertOk()->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.status', 'approved')
            ->assertJsonPath('data.0.event.code', $this->event->public_code)
            ->assertJsonPath('data.0.gate.name', $this->gate->name);
    }

    // ------------------------------------------------------------------ payout requests

    public function test_admin_moves_a_payout_to_sent_and_the_organizer_list_follows(): void
    {
        $paid = Order::create(['event_id' => $this->event->id, 'status' => 'paid', 'buyer_name' => 'Buyer', 'buyer_email' => 'buyer@example.com', 'buyer_phone' => '01711000111', 'currency' => 'BDT', 'total_minor' => 2000000]);
        $paid->forceFill(['paid_at' => now()])->save();
        $id = $this->as($this->owner)->postJson('/api/organizer/payout-requests', [
            'amount_minor' => 500000, 'method' => 'bKash 01711000111', 'event_id' => $this->event->id,
        ])->assertCreated()->json('data.id');

        // The admin sees the organizer's new request at once.
        $this->as($this->super)->getJson('/api/admin/payout-requests')
            ->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'pending');

        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/processing")
            ->assertOk()->assertJsonPath('data.status', 'processing');
        $this->as($this->owner)->getJson('/api/organizer/payout-requests')
            ->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'processing');

        $this->as($this->super)->postJson("/api/admin/payout-requests/{$id}/sent")
            ->assertOk()->assertJsonPath('data.status', 'sent');
        $this->as($this->owner)->getJson('/api/organizer/payout-requests')
            ->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'sent');
        $this->assertSame(PayoutRequest::STATUS_SENT, PayoutRequest::query()->findOrFail($id)->status);
    }

    // ------------------------------------------------------------------ refund requests

    private function refundRequestFor(Order $order): RefundRequest
    {
        $this->postJson('/api/refund-requests', [
            'order_code' => $order->public_code, 'name' => 'Rahim Uddin', 'mobile' => '01712345678',
            'event' => $this->event->title, 'ticket_price' => '500', 'bkash_trxid' => 'ABC1234567',
            'reason' => 'Event date moved, I cannot attend.',
        ])->assertCreated();

        return RefundRequest::query()->where('order_id', $order->id)->firstOrFail();
    }

    public function test_organizer_and_admin_refund_decisions_are_visible_to_each_other(): void
    {
        [$ticketA] = $this->paidTicket($this->publishedType());
        $orderA = Order::findOrFail($ticketA->order_id);
        $requestA = $this->refundRequestFor($orderA);

        // The organizer approves: the admin queue shows approved and the order refunded.
        $this->as($this->owner)->postJson("/api/organizer/refund-requests/{$requestA->id}/approve", [])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $adminRows = $this->as($this->super)->getJson('/api/admin/refund-requests')->assertOk()->json('data');
        $rowA = collect($adminRows)->firstWhere('id', $requestA->id);
        $this->assertSame('approved', $rowA['status']);
        $this->assertSame('refunded', $rowA['order_status']);

        // A second request, decided by the admin, shows rejected on the organizer side.
        [$ticketB] = $this->paidTicket($this->publishedType());
        $requestB = $this->refundRequestFor(Order::findOrFail($ticketB->order_id));
        $this->as($this->super)->postJson("/api/admin/refund-requests/{$requestB->id}/reject",
            ['reason' => 'Outside the refund window.'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $organizerRows = $this->as($this->owner)->getJson('/api/organizer/refund-requests')->assertOk()->json('data');
        $rowB = collect($organizerRows)->firstWhere('id', $requestB->id);
        $this->assertSame('rejected', $rowB['status']);
        $this->assertSame('paid', $rowB['order_status']);
    }

    private function publishedType(): \App\Modules\Inventory\Models\TicketType
    {
        return \App\Modules\Inventory\Models\TicketType::query()->where('event_id', $this->event->id)->firstOrFail();
    }

    // ------------------------------------------------------------------ the panels re-fetch (MISMATCH-030)

    /** The shared-state views poll instead of going stale until reload; no token in Web Storage. */
    public function test_the_shared_panel_scripts_poll_the_shared_state(): void
    {
        $polling = [
            // file => [stop function, extra needles...]
            'organizer-assets/dashboard.js' => ['stopConnectPoll', 'loadConnect', 'visibilitychange'],
            'admin-assets/admin-dashboard.js' => ['stopSyncPoll', 'loadConnect', 'loadQueues', 'No event requested yet'],
            'approval-assets/event-approval.js' => ['stopSyncPoll', 'loadStatus', 'visibilitychange'],
            'approval-assets/event-approvals.js' => ['stopSyncPoll', 'loadQueue', 'visibilitychange'],
            'refund-assets/refund-queue.js' => ['stopSyncPoll', 'loadQueue', 'visibilitychange'],
            'payout-assets/payout-requests.js' => ['stopSyncPoll', 'loadList', 'visibilitychange'],
        ];
        foreach ($polling as $file => $needles) {
            $js = file_get_contents(public_path($file));
            $this->assertStringContainsString('setInterval', $js, "{$file}: polls");
            $this->assertStringContainsString('30000', $js, "{$file}: every 30 s");
            $this->assertStringContainsString('clearInterval', $js, "{$file}: the timer is cleared");
            foreach ($needles as $needle) {
                $this->assertStringContainsString($needle, $js, "{$file}: {$needle}");
            }
            $this->assertDoesNotMatchRegularExpression('/(localStorage|sessionStorage)\s*\./', $js, "{$file}: the token never goes to Web Storage");
        }
        $this->assertStringNotContainsString('No event named', file_get_contents(public_path('admin-assets/admin-dashboard.js')), 'MISMATCH-050: the dead label is gone');
    }

    // ------------------------------------------------------------------ the payout queue is reachable from the admin nav

    public function test_the_admin_nav_links_the_payout_queue_and_the_organizer_nav_does_not(): void
    {
        $adminHtml = $this->as($this->super)->get('/refund-requests')->assertOk()->getContent();
        // Brief F point 14: the payout queue lives inside /admin now.
        $this->assertStringContainsString('<a class="panel-nav__link" href="/admin/payout-requests"', $adminHtml, 'admin nav links the payout queue');

        $organizerHtml = $this->as($this->owner)->get('/refund-requests')->assertOk()->getContent();
        $this->assertStringNotContainsString('href="/payout-requests"', $organizerHtml, 'the admin-only payout page is never linked into the organizer nav');
        $this->assertStringNotContainsString('href="/admin/payout-requests"', $organizerHtml, 'the admin-only payout page is never linked into the organizer nav');
    }
}
