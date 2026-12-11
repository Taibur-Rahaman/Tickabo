<?php

namespace Tests\Feature\BriefF;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\CredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Brief F point 24 (Group E): admin-only exceptional (complimentary) tickets. */
class AdminComplimentaryTicketTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private Event $event;

    private TicketType $general;

    private TicketType $vip;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer();
        [$this->event] = $this->publishedEvent($org);
        $this->general = TicketType::query()->where('event_id', $this->event->id)->firstOrFail();
        $this->vip = TicketType::create([
            'event_id' => $this->event->id, 'name' => 'VIP', 'price_minor' => 100000, 'currency' => 'BDT',
            'total_quantity' => 50, 'max_per_order' => 10, 'status' => 'on_sale',
        ]);
        $this->admin = $this->user(Role::SUPER_ADMIN);
        $this->owner = $this->user(Role::ORGANIZER, $org->id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function payload(array $over = []): array
    {
        return array_merge([
            'organizer_id' => $this->event->organizer_id,
            'event_id' => $this->event->id,
            'ticket_type_id' => $this->vip->id,
            'quantity' => 3,
            'name' => 'VVIP Guest',
            'phone' => '01712345678',
            'email' => 'guest@example.test',
        ], $over);
    }

    public function test_admin_generates_paid_category_tickets_at_zero_with_no_payment(): void
    {
        $res = $this->as($this->admin)->postJson('/api/admin/complimentary-tickets', $this->payload());

        $res->assertCreated()
            ->assertJsonPath('data.status', Order::STATUS_PAID)
            ->assertJsonPath('data.total_minor', 0)
            ->assertJsonPath('data.quantity', 3)
            ->assertJsonPath('data.ticket_type.name', 'VIP')
            ->assertJsonCount(3, 'data.tickets');

        $order = Order::query()->where('public_code', $res->json('data.order_code'))->firstOrFail();
        $this->assertTrue($order->admin_complimentary);
        $this->assertSame('VVIP Guest', $order->issued_for_name);
        $this->assertSame('01712345678', $order->issued_for_phone);
        $this->assertSame('guest@example.test', $order->issued_for_email);
        $this->assertNotNull($order->paid_at);
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(0, DB::table('payments')->count());

        $tickets = Ticket::query()->where('order_id', $order->id)->get();
        $this->assertCount(3, $tickets);
        $this->assertTrue($tickets->every(fn ($t) => $t->status === Ticket::STATUS_ISSUED));
        $this->assertSame(3, DB::table('ticket_credentials')->whereIn('ticket_id', $tickets->pluck('id'))->where('status', 'active')->count());
        $this->assertSame(3, $this->vip->fresh()->sold_quantity);
        $this->assertSame(0, $this->vip->fresh()->reserved_quantity);

        // Audit: who generated, for which organizer/event/category, how many — no contact values.
        $audit = AuditLog::query()->where('action', 'admin.complimentary_tickets.generated')->firstOrFail();
        $this->assertSame($this->admin->id, $audit->actor_user_id);
        $this->assertSame(3, $audit->metadata['quantity']);
        $this->assertSame($this->event->id, $audit->metadata['event_id']);
        $this->assertSame($this->vip->id, $audit->metadata['ticket_type_id']);
        $this->assertArrayNotHasKey('email', $audit->metadata);
        $this->assertArrayNotHasKey('phone', $audit->metadata);
    }

    public function test_blank_name_phone_and_email_all_work(): void
    {
        $res = $this->as($this->admin)->postJson('/api/admin/complimentary-tickets', $this->payload([
            'name' => null, 'phone' => null, 'email' => null,
        ]));

        $res->assertCreated()->assertJsonPath('data.quantity', 3)->assertJsonCount(3, 'data.tickets');
        $order = Order::query()->where('public_code', $res->json('data.order_code'))->firstOrFail();
        $this->assertNull($order->issued_for_name);
        $this->assertNull($order->issued_for_phone);
        $this->assertNull($order->issued_for_email);
        $this->assertCount(3, Ticket::query()->where('order_id', $order->id)->get());
    }

    public function test_organizer_and_customer_cannot_generate(): void
    {
        $this->as($this->owner)->postJson('/api/admin/complimentary-tickets', $this->payload())->assertForbidden();
        $this->as($this->user(Role::CUSTOMER))->postJson('/api/admin/complimentary-tickets', $this->payload())->assertForbidden();
        $this->assertSame(0, Order::query()->count());
    }

    public function test_any_category_including_zero_price_complimentary_type(): void
    {
        $free = TicketType::create([
            'event_id' => $this->event->id, 'name' => 'Guest list', 'price_minor' => 0, 'is_complimentary' => true, 'currency' => 'BDT',
            'total_quantity' => 20, 'max_per_order' => 4, 'status' => 'on_sale',
        ]);

        $this->as($this->admin)->postJson('/api/admin/complimentary-tickets', $this->payload([
            'ticket_type_id' => $free->id, 'quantity' => 2, 'name' => null, 'phone' => null, 'email' => null,
        ]))->assertCreated()->assertJsonPath('data.quantity', 2);
        $this->assertSame(2, $free->fresh()->sold_quantity);
    }

    public function test_more_than_available_is_refused_and_nothing_is_issued(): void
    {
        $small = TicketType::create([
            'event_id' => $this->event->id, 'name' => 'Tiny', 'price_minor' => 50000, 'currency' => 'BDT',
            'total_quantity' => 2, 'max_per_order' => 10, 'status' => 'on_sale',
        ]);

        $this->as($this->admin)->postJson('/api/admin/complimentary-tickets', $this->payload([
            'ticket_type_id' => $small->id, 'quantity' => 3,
        ]))->assertStatus(409);
        $this->assertSame(0, Ticket::query()->where('ticket_type_id', $small->id)->count());
        $this->assertSame(0, $small->fresh()->sold_quantity);
    }

    public function test_draft_event_and_wrong_organizer_are_refused(): void
    {
        $draft = Event::create([
            'organizer_id' => $this->event->organizer_id, 'title' => 'Draft', 'venue' => 'ICCB', 'timezone' => 'Asia/Dhaka',
            'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(10)->addHours(5), 'status' => Event::STATUS_DRAFT,
        ]);
        $draftType = TicketType::create([
            'event_id' => $draft->id, 'name' => 'General', 'price_minor' => 50000, 'currency' => 'BDT',
            'total_quantity' => 10, 'max_per_order' => 10, 'status' => 'on_sale',
        ]);
        $this->as($this->admin)->postJson('/api/admin/complimentary-tickets', $this->payload([
            'event_id' => $draft->id, 'ticket_type_id' => $draftType->id,
        ]))->assertStatus(422);

        $otherOrg = $this->organizer('Other');
        $this->as($this->admin)->postJson('/api/admin/complimentary-tickets', $this->payload([
            'organizer_id' => $otherOrg->id,
        ]))->assertStatus(422);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_generated_ticket_scans_valid_once_and_wrong_gate_is_rejected(): void
    {
        [$event, $gateA, $type, $gateB] = $this->publishedEvent();
        $owner = $this->user(Role::ORGANIZER, $event->organizer_id);
        $boundGate = $this->bindGates($owner, $event, 'Main Gate'); // every type bound to this gate only
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $boundGate, $dev['device']);
        $this->assign($staff, $event, $gateB, $dev['device']);

        $res = $this->as($this->admin)->postJson('/api/admin/complimentary-tickets', [
            'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
            'ticket_type_id' => $type->id, 'quantity' => 1,
        ])->assertCreated();
        $ticket = Ticket::query()->where('order_id', Order::query()->where('public_code', $res->json('data.order_code'))->firstOrFail()->id)->firstOrFail();
        $credential = app(CredentialService::class)->rotate($ticket);

        // OD-049: the bound gate admits it; the unbound gate refuses it as wrong_gate.
        $this->scan($staff, $dev, $event, $gateB, $credential)
            ->assertOk()->assertJson(['result' => 'invalid', 'entry_allowed' => false])
            ->assertJsonPath('scan.reason', 'wrong_gate');
        $this->scan($staff, $dev, $event, $boundGate, $credential)
            ->assertOk()->assertJson(['result' => 'valid', 'entry_allowed' => true]);
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
        // No double entry: a second scan of the same ticket is already_used.
        $this->scan($staff, $dev, $event, $boundGate, $credential)
            ->assertOk()->assertJson(['result' => 'already_used', 'entry_allowed' => false]);
    }

    public function test_options_offers_only_categories_that_can_be_generated(): void
    {
        // Brief G item 14 (§I3): off-sale and sold-out categories must not be offered —
        // the form used to show them (e.g. "1 left") and generation then refused with 409.
        TicketType::create([
            'event_id' => $this->event->id, 'name' => 'Ended', 'price_minor' => 1000, 'currency' => 'BDT',
            'total_quantity' => 5, 'max_per_order' => 10, 'status' => 'on_sale',
            'sale_starts_at' => now()->subDays(3), 'sale_ends_at' => now()->subDay(),
        ]);
        TicketType::create([
            'event_id' => $this->event->id, 'name' => 'Not started', 'price_minor' => 1000, 'currency' => 'BDT',
            'total_quantity' => 5, 'max_per_order' => 10, 'status' => 'on_sale',
            'sale_starts_at' => now()->addDay(), 'sale_ends_at' => now()->addDays(3),
        ]);
        $inactive = TicketType::create([
            'event_id' => $this->event->id, 'name' => 'Deactivated', 'price_minor' => 1000, 'currency' => 'BDT',
            'total_quantity' => 5, 'max_per_order' => 10,
        ]);
        $inactive->forceFill(['status' => TicketType::STATUS_INACTIVE])->save();
        TicketType::create([
            'event_id' => $this->event->id, 'name' => 'Sold out', 'price_minor' => 1000, 'currency' => 'BDT',
            'total_quantity' => 0, 'max_per_order' => 10, 'status' => 'on_sale',
        ]);

        $types = $this->as($this->admin)->getJson('/api/admin/complimentary-tickets/options?event_id='.$this->event->id)
            ->assertOk()->json('data.ticket_types');
        $this->assertSame(['General', 'VIP'], array_column($types, 'name'));
    }

    public function test_off_sale_and_insufficient_stock_refusals_carry_the_server_reason(): void
    {
        // Brief G item 14 (§I3): the 409s carry a real message — the admin toast now shows
        // this instead of only the status code.
        $ended = TicketType::create([
            'event_id' => $this->event->id, 'name' => 'Ended', 'price_minor' => 1000, 'currency' => 'BDT',
            'total_quantity' => 5, 'max_per_order' => 10, 'status' => 'on_sale',
            'sale_starts_at' => now()->subDays(3), 'sale_ends_at' => now()->subDay(),
        ]);
        $this->as($this->admin)->postJson('/api/admin/complimentary-tickets', $this->payload([
            'ticket_type_id' => $ended->id, 'quantity' => 1,
        ]))->assertStatus(409)
            ->assertJsonPath('message', 'This ticket type is no longer available on the same terms. Please reload and try again.');
        $this->assertSame(0, Order::query()->count());

        $small = TicketType::create([
            'event_id' => $this->event->id, 'name' => 'Tiny', 'price_minor' => 50000, 'currency' => 'BDT',
            'total_quantity' => 2, 'max_per_order' => 10, 'status' => 'on_sale',
        ]);
        $this->as($this->admin)->postJson('/api/admin/complimentary-tickets', $this->payload([
            'ticket_type_id' => $small->id, 'quantity' => 3,
        ]))->assertStatus(409)->assertJsonPath('message', 'Not enough tickets available.');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_options_lists_organizers_events_and_categories(): void
    {
        $this->as($this->admin)->getJson('/api/admin/complimentary-tickets/options')
            ->assertOk()->assertJsonPath('data.organizers.0.name', 'Org');
        $this->as($this->admin)->getJson('/api/admin/complimentary-tickets/options?organizer_id='.$this->event->organizer_id)
            ->assertOk()->assertJsonPath('data.events.0.title', 'Dhaka Live');
        $this->as($this->admin)->getJson('/api/admin/complimentary-tickets/options?event_id='.$this->event->id)
            ->assertOk()->assertJsonCount(2, 'data.ticket_types');
        $this->as($this->owner)->getJson('/api/admin/complimentary-tickets/options')->assertForbidden();
    }
}
