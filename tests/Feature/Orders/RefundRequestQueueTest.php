<?php

namespace Tests\Feature\Orders;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Models\RefundRequest;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Refund-request queue (panels audit §5 finding 2, §10 #2): the requests Task 26 collects can
 * finally be seen and decided. Approve executes RefundService; reject only marks the request.
 */
class RefundRequestQueueTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private Order $order;

    private RefundRequest $request;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, $gate, $type] = $this->publishedEvent($org);
        [$ticket] = $this->paidTicket($type);
        $this->order = Order::findOrFail($ticket->order_id);
        $this->request = $this->requestFor($this->order, $this->event);
    }

    private function requestFor(Order $order, Event $event): RefundRequest
    {
        $this->postJson('/api/refund-requests', [
            'order_code' => $order->public_code,
            'name' => 'Rahim Uddin',
            'mobile' => '01712345678',
            'event' => $event->title,
            'ticket_price' => '500',
            'bkash_trxid' => 'ABC1234567',
            'reason' => 'Event date moved, I cannot attend.',
        ])->assertCreated();

        return RefundRequest::query()->where('order_id', $order->id)->firstOrFail();
    }

    private function owner(): User
    {
        return $this->user(Role::ORGANIZER, $this->event->organizer_id);
    }

    public function test_organizer_lists_own_requests_with_full_details_and_no_credential(): void
    {
        $res = $this->actingAs($this->owner(), 'sanctum')->getJson('/api/organizer/refund-requests')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_code', $this->order->public_code)
            ->assertJsonPath('data.0.event.code', $this->event->public_code)
            ->assertJsonPath('data.0.requester_name', 'Rahim Uddin')
            ->assertJsonPath('data.0.mobile', '01712345678')
            ->assertJsonPath('data.0.ticket_price_minor', 50000)
            ->assertJsonPath('data.0.bkash_trxid', 'ABC1234567')
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('meta.total', 1);

        // The organizer needs the mobile/TrxID to verify and pay back by hand — but never a QR credential.
        $hashes = DB::table('ticket_credentials')->pluck('credential_hash')->all();
        foreach ($hashes as $hash) {
            $this->assertStringNotContainsString($hash, $res->getContent());
        }
    }

    public function test_status_and_event_filters_narrow_the_list(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner, 'sanctum')->getJson('/api/organizer/refund-requests?status=approved')
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($owner, 'sanctum')->getJson('/api/organizer/refund-requests?status=pending')
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($owner, 'sanctum')->getJson('/api/organizer/refund-requests?event_id='.$this->event->id)
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($owner, 'sanctum')->getJson('/api/organizer/refund-requests?status=bogus')->assertUnprocessable();
    }

    public function test_another_organizer_sees_nothing_and_cannot_decide(): void
    {
        $other = $this->user(Role::ORGANIZER, $this->organizer('Other Org')->id);

        $this->actingAs($other, 'sanctum')->getJson('/api/organizer/refund-requests')
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($other, 'sanctum')->getJson('/api/organizer/refund-requests?event_id='.$this->event->id)->assertForbidden();
        $this->actingAs($other, 'sanctum')->postJson('/api/organizer/refund-requests/'.$this->request->id.'/approve', [])
            ->assertForbidden();
        $this->actingAs($other, 'sanctum')->postJson('/api/organizer/refund-requests/'.$this->request->id.'/reject', ['reason' => 'No.'])
            ->assertForbidden();

        $this->assertSame(RefundRequest::STATUS_PENDING, $this->request->fresh()->status);
        $this->assertSame(Order::STATUS_PAID, $this->order->fresh()->status);
        $this->assertSame(3, AuditLog::query()->where('action', 'organizer.access_denied')->where('actor_user_id', $other->id)->count());
    }

    public function test_organizer_approve_refunds_the_order_and_a_second_decision_is_refused(): void
    {
        $res = $this->actingAs($this->owner(), 'sanctum')
            ->postJson('/api/organizer/refund-requests/'.$this->request->id.'/approve', ['reason' => 'Verified the bKash TrxID.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.order_code', $this->order->public_code)
            ->assertJsonPath('data.order_status', Order::STATUS_REFUNDED);

        $this->assertSame(RefundRequest::STATUS_APPROVED, $this->request->fresh()->status);
        $this->assertSame(Order::STATUS_REFUNDED, $this->order->fresh()->status);
        $this->assertSame([Ticket::STATUS_REFUNDED], Ticket::query()->where('order_id', $this->order->id)->pluck('status')->all());
        $this->assertSame(Payment::STATUS_REFUNDED, Payment::query()->where('order_id', $this->order->id)->firstOrFail()->status);
        $this->assertSame(1, AuditLog::query()->where('action', 'order.refunded')->count());
        $log = AuditLog::query()->where('action', 'refund.request.approved')->firstOrFail();
        $this->assertSame('success', $log->result);
        $this->assertSame($this->order->id, $log->resource_id);
        $this->assertSame('order', $log->resource_type);
        $meta = json_encode($log->metadata ?? []);
        $this->assertStringNotContainsString('01712345678', $meta, 'no PII in the audit metadata');
        $this->assertStringNotContainsString('Rahim Uddin', $meta, 'no PII in the audit metadata');

        // A decided request cannot be decided again, either way.
        $this->actingAs($this->owner(), 'sanctum')->postJson('/api/organizer/refund-requests/'.$this->request->id.'/approve', [])
            ->assertStatus(422)->assertJsonValidationErrors('refund_request');
        $this->actingAs($this->owner(), 'sanctum')->postJson('/api/organizer/refund-requests/'.$this->request->id.'/reject', ['reason' => 'Too late.'])
            ->assertStatus(422)->assertJsonValidationErrors('refund_request');
        $this->assertSame(1, AuditLog::query()->where('action', 'order.refunded')->count(), 'refunded exactly once');
    }

    public function test_organizer_approve_without_a_reason_uses_the_customer_reason(): void
    {
        $this->actingAs($this->owner(), 'sanctum')
            ->postJson('/api/organizer/refund-requests/'.$this->request->id.'/approve', [])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $log = AuditLog::query()->where('action', 'order.refunded')->firstOrFail();
        $this->assertStringContainsString('Event date moved, I cannot attend.', $log->metadata['reason']);
    }

    public function test_organizer_reject_leaves_the_order_paid_and_needs_a_reason(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/refund-requests/'.$this->request->id.'/reject', [])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/refund-requests/'.$this->request->id.'/reject', ['reason' => 'No'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/refund-requests/'.$this->request->id.'/reject', ['reason' => 'TrxID does not match any payment.'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->assertSame(RefundRequest::STATUS_REJECTED, $this->request->fresh()->status);
        $this->assertSame(Order::STATUS_PAID, $this->order->fresh()->status);
        $this->assertSame([Ticket::STATUS_ISSUED], Ticket::query()->where('order_id', $this->order->id)->pluck('status')->all());
        $this->assertSame(0, AuditLog::query()->where('action', 'order.refunded')->count());
        $log = AuditLog::query()->where('action', 'refund.request.rejected')->firstOrFail();
        $this->assertSame('TrxID does not match any payment.', $log->metadata['reason']);

        // Reject is final too.
        $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/refund-requests/'.$this->request->id.'/approve', [])
            ->assertStatus(422)->assertJsonValidationErrors('refund_request');
    }

    public function test_approve_on_an_order_refunded_directly_is_refused_and_the_request_stays_pending(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner, 'sanctum')->postJson(
            '/api/organizer/events/'.$this->event->id.'/orders/'.$this->order->public_code.'/refund',
            ['reason' => 'Refunded at the counter.']
        )->assertOk();

        $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/refund-requests/'.$this->request->id.'/approve', [])
            ->assertStatus(422);
        $this->assertSame(RefundRequest::STATUS_PENDING, $this->request->fresh()->status);
        $this->assertSame(0, AuditLog::query()->where('action', 'refund.request.approved')->count());

        // It can still be rejected with the real reason.
        $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/refund-requests/'.$this->request->id.'/reject', ['reason' => 'Already refunded at the counter.'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
    }

    public function test_super_admin_sees_everything_and_approves_while_unprivileged_admins_are_refused(): void
    {
        [$secondEvent, , $secondType] = $this->publishedEvent($this->organizer('Other Org'));
        [$secondTicket] = $this->paidTicket($secondType);
        $secondOrder = Order::findOrFail($secondTicket->order_id);
        $this->requestFor($secondOrder, $secondEvent);

        $admin = $this->user(Role::ADMIN);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/refund-requests')->assertForbidden();
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/refund-requests/'.$this->request->id.'/approve', [])
            ->assertForbidden();
        $this->assertSame(RefundRequest::STATUS_PENDING, $this->request->fresh()->status);

        $granted = $this->user(Role::ADMIN, null, ['orders.refund']);
        $this->actingAs($granted, 'sanctum')->getJson('/api/admin/refund-requests')
            ->assertOk()->assertJsonPath('meta.total', 2);

        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/refund-requests?status=pending')
            ->assertOk()->assertJsonPath('meta.total', 2);
        $this->actingAs($super, 'sanctum')->postJson('/api/admin/refund-requests/'.$this->request->id.'/approve', [])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(Order::STATUS_REFUNDED, $this->order->fresh()->status);
    }

    public function test_guests_are_unauthenticated_and_customers_are_refused(): void
    {
        $this->getJson('/api/organizer/refund-requests')->assertUnauthorized();
        $this->getJson('/api/admin/refund-requests')->assertUnauthorized();
        $this->postJson('/api/organizer/refund-requests/'.$this->request->id.'/approve', [])->assertUnauthorized();

        $customer = $this->user(Role::CUSTOMER);
        $this->actingAs($customer, 'sanctum')->getJson('/api/organizer/refund-requests')->assertForbidden();
        $this->actingAs($customer, 'sanctum')->getJson('/api/admin/refund-requests')->assertForbidden();
        $this->assertSame(RefundRequest::STATUS_PENDING, $this->request->fresh()->status);
    }

    public function test_unknown_request_and_malformed_id_are_404s(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/refund-requests/not-a-uuid/approve', [])->assertNotFound();
        $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/refund-requests/'.(string) Str::uuid().'/reject', ['reason' => 'No such request.'])->assertNotFound();
    }

    public function test_the_decision_shows_on_the_organizer_history_money_feed(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/refund-requests/'.$this->request->id.'/approve', ['reason' => 'Verified.'])
            ->assertOk();

        $res = $this->actingAs($owner, 'sanctum')->getJson('/api/organizer/history?group=money')->assertOk();
        $this->assertStringContainsString('Approved the refund request for order '.$this->order->public_code, $res->getContent());
        $this->assertStringContainsString('Refunded order '.$this->order->public_code, $res->getContent());
    }

    public function test_the_page_renders_the_queue_shell(): void
    {
        $html = $this->get('/refund-requests')->assertOk()->getContent();
        // PATCH-13: an anonymous visitor gets the login shell only; the queue comes with a bearer token.
        $this->assertStringContainsString('id="loginForm"', $html);
        $this->assertStringNotContainsString('id="queueTable"', $html, 'no panel markup in the anonymous shell');
        $html = $this->panelPage('/refund-requests', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        $this->assertStringContainsString('id="queueTable"', $html);
        $this->assertStringContainsString('/refund-assets/refund-queue.js', $html);
        $this->assertStringContainsString('/refund-assets/refund-queue.css', $html);
        $this->assertStringContainsString('Forgot your password?', $html);
        $this->assertStringContainsString("'/organizer/refund-requests'", file_get_contents(public_path('refund-assets/refund-queue.js')));
        $this->assertStringContainsString("'/admin/refund-requests'", file_get_contents(public_path('refund-assets/refund-queue.js')));
    }

    /** P1 (panels audit finding 3): the sign-in block links to the reset page; a plain anchor, directly under the form. */
    public function test_the_sign_in_form_links_to_the_password_reset_page(): void
    {
        $html = $this->get('/refund-requests')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<section id="view-login" hidden>(.*?)</section>#s', $html, $signIn), 'the shell has one sign-in block');
        $this->assertMatchesRegularExpression(
            '#<form id="loginForm".*?</form>\s*<p[^>]*>\s*<a href="/reset-password">Forgot your password\?</a>\s*</p>\s*$#s',
            $signIn[1],
            'the link sits directly under the sign-in form'
        );
        $this->assertSame(1, preg_match_all('#<a\b[^>]*href="/reset-password"#', $html), 'exactly one reset link, nowhere else on the page');
    }
}
