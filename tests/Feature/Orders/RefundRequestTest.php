<?php

namespace Tests\Feature\Orders;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Models\RefundRequest;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Task 26: customer refund requests — a Pending record only, never a refund. */
class RefundRequestTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, $gate, $type] = $this->publishedEvent($org);
        [$ticket] = $this->paidTicket($type);
        $this->order = Order::findOrFail($ticket->order_id);
    }

    /** @return array<string, string> */
    private function valid(array $over = []): array
    {
        return array_merge([
            'order_code' => $this->order->public_code,
            'name' => 'Rahim Uddin',
            'mobile' => '01712345678',
            'event' => $this->event->title,
            'ticket_price' => '500',
            'bkash_trxid' => 'ABC1234567',
            'reason' => 'Event date moved, I cannot attend.',
        ], $over);
    }

    public function test_a_valid_request_creates_exactly_one_pending_record_and_changes_nothing_else(): void
    {
        $res = $this->postJson('/api/refund-requests', $this->valid())
            ->assertCreated()
            ->assertJsonPath('data.status', 'Pending')
            ->assertJsonPath('data.order_code', $this->order->public_code)
            ->assertJsonPath('data.already_requested', false);

        $this->assertSame(1, RefundRequest::query()->count());
        $req = RefundRequest::query()->firstOrFail();
        $this->assertSame($this->order->id, $req->order_id);
        $this->assertSame($this->event->id, $req->event_id);
        $this->assertSame('Rahim Uddin', $req->requester_name);
        $this->assertSame('01712345678', $req->mobile);
        $this->assertSame(50000, $req->ticket_price_minor);
        $this->assertSame('ABC1234567', $req->bkash_trxid);
        $this->assertSame('Event date moved, I cannot attend.', $req->reason);
        $this->assertSame(RefundRequest::STATUS_PENDING, $req->status);
        $this->assertNotNull($res->json('data.requested_at'));

        // Requesting is NOT refunding: order, tickets and payment are untouched, no money moves.
        $this->assertSame(Order::STATUS_PAID, $this->order->fresh()->status);
        $this->assertSame([Ticket::STATUS_ISSUED], Ticket::query()->where('order_id', $this->order->id)->pluck('status')->all());
        $this->assertSame(Payment::STATUS_SUCCEEDED, Payment::query()->where('order_id', $this->order->id)->firstOrFail()->status);
        $this->assertSame(0, AuditLog::query()->where('action', 'order.refunded')->count());
        $log = AuditLog::query()->where('action', 'refund.requested')->firstOrFail();
        $this->assertSame('success', $log->result);
        $this->assertSame($this->order->id, $log->resource_id);
        $this->assertStringNotContainsString('01712345678', json_encode($log->metadata ?? []), 'no PII in the audit metadata');
    }

    public function test_a_second_request_for_the_same_order_is_blocked_even_with_different_details(): void
    {
        $this->postJson('/api/refund-requests', $this->valid())->assertCreated();
        $this->postJson('/api/refund-requests', $this->valid([
            'name' => 'Someone Else', 'mobile' => '01987654321', 'ticket_price' => '999', 'reason' => 'Changed my mind.',
        ]))->assertOk()->assertJsonPath('data.already_requested', true)
            ->assertJsonPath('data.status', 'Pending');
        $this->assertSame(1, RefundRequest::query()->count());
        $this->assertSame('Rahim Uddin', RefundRequest::query()->firstOrFail()->requester_name, 'first request kept');
    }

    public function test_unknown_order_mismatched_price_bad_mobile_and_missing_trxid_create_nothing(): void
    {
        $this->postJson('/api/refund-requests', $this->valid(['order_code' => 'OR-AAAAAAAAAA']))->assertUnprocessable();
        $this->postJson('/api/refund-requests', $this->valid(['order_code' => 'not-a-code']))->assertUnprocessable();
        $this->postJson('/api/refund-requests', $this->valid(['ticket_price' => '400']))->assertUnprocessable();
        $this->postJson('/api/refund-requests', $this->valid(['ticket_price' => 'abc']))->assertUnprocessable();
        foreach (['12345', '02123456789', '0171234567', '017123456789'] as $bad) {
            $this->postJson('/api/refund-requests', $this->valid(['mobile' => $bad]))->assertUnprocessable();
        }
        $this->postJson('/api/refund-requests', $this->valid(['bkash_trxid' => '']))->assertUnprocessable();
        $this->postJson('/api/refund-requests', $this->valid(['reason' => 'no']))->assertUnprocessable();
        $this->assertSame(0, RefundRequest::query()->count());
    }

    public function test_mobile_and_price_formats_are_accepted_flexibly(): void
    {
        $this->postJson('/api/refund-requests', $this->valid(['mobile' => '+8801712345678', 'ticket_price' => '৳500']))->assertCreated();
        $req = RefundRequest::query()->firstOrFail();
        $this->assertSame('01712345678', $req->mobile);
        $this->assertSame(50000, $req->ticket_price_minor);
    }

    public function test_an_event_code_that_does_not_match_the_order_is_rejected(): void
    {
        [$otherEvent] = $this->publishedEvent($this->organizer('Other Org'));
        $this->postJson('/api/refund-requests', $this->valid(['event' => $otherEvent->public_code]))->assertUnprocessable();
        $this->assertSame(0, RefundRequest::query()->count());
        // The order's own event code is accepted.
        $this->postJson('/api/refund-requests', $this->valid(['event' => $this->event->public_code]))->assertCreated();
    }

    public function test_the_page_renders_the_form(): void
    {
        $html = $this->get('/refund-request')->assertOk()->getContent();
        $this->assertStringContainsString('id="refundForm"', $html);
        $this->assertStringContainsString('/refund-assets/refund-request.js', $html);
        $this->assertStringContainsString('/api/refund-requests', file_get_contents(public_path('refund-assets/refund-request.js')));
    }
}
