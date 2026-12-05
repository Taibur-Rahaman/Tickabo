<?php

namespace Tests\Feature\Validation;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\EntryPassBuilder;
use App\Modules\Validation\Models\ValidationEvent;
use App\Modules\Validation\Services\OfflineSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PdfReader;
use Tests\TestCase;

/** OD-049: gate–category binding — publish gate, organizer API, online/offline enforcement, entry pass. */
class GateCategoryBindingTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    /** @return array{0: User, 1: Event} a draft event created through the API */
    private function draftEvent(): array
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $id = $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/events', [
            'organizer_id' => $org->id, 'title' => 'Dhaka Jazz Night', 'venue' => 'ICCB',
            'starts_at' => now()->addDays(30)->toIso8601String(), 'ends_at' => now()->addDays(30)->addHours(4)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        return [$owner, Event::findOrFail($id)];
    }

    /** A free sellable type, so publish never trips the paid-gateway check (Task 27). */
    private function addFreeType(User $owner, Event $event, string $name): TicketType
    {
        $id = $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/ticket-types", [
            'name' => $name, 'price_minor' => 0, 'total_quantity' => 10,
            'sale_starts_at' => now()->subDay()->toIso8601String(), 'sale_ends_at' => now()->addDays(29)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        return TicketType::findOrFail($id);
    }

    private function createGate(User $owner, Event $event, string $name): Gate
    {
        $id = $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/gates", ['name' => $name])->assertCreated()->json('data.id');

        return Gate::findOrFail($id);
    }

    /** @param list<array{ticket_type_id: string, gate_ids: list<string>}> $bindings */
    private function putBindings(User $owner, Event $event, array $bindings)
    {
        return $this->actingAs($owner, 'sanctum')->putJson("/api/organizer/events/{$event->id}/ticket-type-gates", ['bindings' => $bindings]);
    }

    private function vipType(Event $event): TicketType
    {
        return TicketType::create([
            'event_id' => $event->id, 'name' => 'VIP', 'price_minor' => 250000, 'currency' => 'BDT',
            'total_quantity' => 10, 'max_per_order' => 10, 'status' => 'on_sale',
        ]);
    }

    private function snapshotFor(User $staff, array $dev, Event $event, Gate $gate): array
    {
        return $this->actingAs($staff, 'sanctum')
            ->getJson("/api/scanner/snapshot?event_id={$event->id}&gate_id={$gate->id}", $this->deviceHeaders($dev))
            ->assertOk()->json();
    }

    private function offlineEvent(array $dev, array $snapshot, User $staff, Event $event, Gate $gate, string $credential, string $local = 'accepted'): array
    {
        $snapshotId = json_decode(base64_decode($snapshot['payload']), true)['snapshot_id'];
        $e = [
            'client_event_id' => (string) Str::uuid(),
            'event_id' => $event->id,
            'gate_id' => $gate->id,
            'staff_user_id' => $staff->id,
            'credential_hash' => hash('sha256', $credential), // scanner hashes the QR locally
            'local_result' => $local,
            'device_sequence' => ++$this->seq,
            'device_occurred_at' => now()->toIso8601ZuluString('millisecond'),
        ];
        $e['signature'] = base64_encode(sodium_crypto_sign_detached(OfflineSyncService::canonical($dev['device']->id, $snapshotId, $e), $dev['sk']));

        return $e;
    }

    private function sync(User $staff, array $dev, array $snapshot, array $events)
    {
        return $this->actingAs($staff, 'sanctum')->postJson('/api/scanner/sync', [
            'client_batch_id' => (string) Str::uuid(),
            'snapshot' => ['payload' => $snapshot['payload'], 'signature' => $snapshot['signature']],
            'events' => $events,
        ], $this->deviceHeaders($dev));
    }

    public function test_publish_is_blocked_until_every_category_has_a_gate(): void
    {
        [$owner, $event] = $this->draftEvent();
        $general = $this->addFreeType($owner, $event, 'General');
        $vip = $this->addFreeType($owner, $event, 'VIP');
        $this->requestAndApprove($owner, $event);
        $url = "/api/organizer/events/{$event->id}/publish";

        $this->actingAs($owner, 'sanctum')->postJson($url)
            ->assertStatus(422)->assertJsonValidationErrors('ticket_type_gates');

        $gate = $this->createGate($owner, $event, 'Gate A');
        $this->putBindings($owner, $event, [['ticket_type_id' => $general->id, 'gate_ids' => [$gate->id]]])->assertOk();

        // Only General is bound: publish still refuses and names the missing category.
        $resp = $this->actingAs($owner, 'sanctum')->postJson($url)->assertStatus(422);
        $resp->assertJsonValidationErrors('ticket_type_gates');
        $this->assertStringContainsString('VIP', $resp->json('errors.ticket_type_gates.0'));

        $this->putBindings($owner, $event, [
            ['ticket_type_id' => $general->id, 'gate_ids' => [$gate->id]],
            ['ticket_type_id' => $vip->id, 'gate_ids' => [$gate->id]],
        ])->assertOk();
        $this->actingAs($owner, 'sanctum')->postJson($url)->assertOk()->assertJsonPath('data.status', 'published');
    }

    public function test_organizer_put_and_get_bindings_rejects_a_gate_from_another_event_and_an_inactive_gate(): void
    {
        [$event, $gateA, $general, $gateB] = $this->publishedEvent();
        $owner = $this->user(Role::ORGANIZER, $event->organizer_id);
        $vip = $this->vipType($event);
        $url = "/api/organizer/events/{$event->id}/ticket-type-gates";

        $this->actingAs($owner, 'sanctum')->getJson($url)->assertOk()
            ->assertJsonPath('data.0.ticket_type.name', 'General')
            ->assertJsonPath('data.0.gates', [])
            ->assertJsonPath('data.1.ticket_type.name', 'VIP');

        $this->putBindings($owner, $event, [
            ['ticket_type_id' => $general->id, 'gate_ids' => [$gateA->id]],
            ['ticket_type_id' => $vip->id, 'gate_ids' => [$gateB->id]],
        ])->assertOk()
            ->assertJsonPath('data.0.gates.0.id', $gateA->id)
            ->assertJsonPath('data.1.gates.0.id', $gateB->id);
        $this->actingAs($owner, 'sanctum')->getJson($url)->assertOk()
            ->assertJsonPath('data.0.gates.0.name', 'Gate A')
            ->assertJsonPath('data.1.gates.0.name', 'Gate B');
        $this->assertDatabaseHas('audit_logs', ['action' => 'ticket_type_gates.updated', 'resource_id' => $event->id]);

        // A gate from another event is refused.
        [$otherEvent, $foreignGate] = $this->publishedEvent();
        $this->putBindings($owner, $event, [['ticket_type_id' => $general->id, 'gate_ids' => [$foreignGate->id]]])
            ->assertStatus(422);

        // An inactive gate is refused.
        $closed = $this->createGate($owner, $event, 'Closed Gate');
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/gates/{$closed->id}/deactivate")->assertOk();
        $this->putBindings($owner, $event, [['ticket_type_id' => $general->id, 'gate_ids' => [$closed->id]]])
            ->assertStatus(422);

        // A ticket type from another event is refused.
        $foreignType = TicketType::query()->where('event_id', $otherEvent->id)->firstOrFail();
        $this->putBindings($owner, $event, [['ticket_type_id' => $foreignType->id, 'gate_ids' => [$gateA->id]]])
            ->assertStatus(422);

        // The refused PUTs changed nothing: the good bindings are still there.
        $this->actingAs($owner, 'sanctum')->getJson($url)->assertOk()
            ->assertJsonPath('data.0.gates.0.id', $gateA->id)
            ->assertJsonPath('data.1.gates.0.id', $gateB->id);
    }

    public function test_vip_ticket_is_rejected_at_the_general_gate_and_admitted_at_the_vip_gate(): void
    {
        [$event, $gateA, $general, $gateB] = $this->publishedEvent();
        $owner = $this->user(Role::ORGANIZER, $event->organizer_id);
        $vip = $this->vipType($event);
        $this->putBindings($owner, $event, [
            ['ticket_type_id' => $general->id, 'gate_ids' => [$gateA->id]],
            ['ticket_type_id' => $vip->id, 'gate_ids' => [$gateB->id]],
        ])->assertOk();

        [$ticket, $credential] = $this->paidTicket($vip);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gateA, $dev['device']);
        $this->assign($staff, $event, $gateB, $dev['device']);

        $this->scan($staff, $dev, $event, $gateA, $credential)->assertOk()
            ->assertJson(['result' => 'invalid', 'entry_allowed' => false])
            ->assertJsonPath('scan.reason', 'wrong_gate');
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status, 'a wrong-gate scan must not consume the ticket');

        $this->scan($staff, $dev, $event, $gateB, $credential)->assertOk()
            ->assertJson(['result' => 'valid', 'entry_allowed' => true]);
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
    }

    public function test_general_ticket_is_rejected_at_the_vip_gate(): void
    {
        [$event, $gateA, $general, $gateB] = $this->publishedEvent();
        $owner = $this->user(Role::ORGANIZER, $event->organizer_id);
        $vip = $this->vipType($event);
        $this->putBindings($owner, $event, [
            ['ticket_type_id' => $general->id, 'gate_ids' => [$gateA->id]],
            ['ticket_type_id' => $vip->id, 'gate_ids' => [$gateB->id]],
        ])->assertOk();

        [$ticket, $credential] = $this->paidTicket($general);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gateA, $dev['device']);
        $this->assign($staff, $event, $gateB, $dev['device']);

        $this->scan($staff, $dev, $event, $gateB, $credential)->assertOk()
            ->assertJson(['result' => 'invalid', 'entry_allowed' => false])
            ->assertJsonPath('scan.reason', 'wrong_gate');
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
    }

    public function test_one_gate_bound_to_two_categories_admits_both(): void
    {
        [$event, $gateA, $general] = $this->publishedEvent();
        $owner = $this->user(Role::ORGANIZER, $event->organizer_id);
        $vip = $this->vipType($event);
        $this->putBindings($owner, $event, [
            ['ticket_type_id' => $general->id, 'gate_ids' => [$gateA->id]],
            ['ticket_type_id' => $vip->id, 'gate_ids' => [$gateA->id]],
        ])->assertOk();

        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gateA, $dev['device']);

        [, $generalCred] = $this->paidTicket($general);
        $this->scan($staff, $dev, $event, $gateA, $generalCred)->assertOk()->assertJson(['result' => 'valid']);

        [, $vipCred] = $this->paidTicket($vip);
        $this->scan($staff, $dev, $event, $gateA, $vipCred)->assertOk()->assertJson(['result' => 'valid']);
    }

    public function test_legacy_event_with_no_bindings_still_scans(): void
    {
        [$event, $gateA, $type, $gateB] = $this->publishedEvent();
        [, $credential] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gateA, $dev['device']);
        $this->assign($staff, $event, $gateB, $dev['device']);

        // No bindings at all: the old behaviour — every gate admits the ticket.
        $this->scan($staff, $dev, $event, $gateB, $credential)->assertOk()->assertJson(['result' => 'valid']);
    }

    public function test_snapshot_carries_gate_map_and_wrong_gate_offline_scan_is_rejected_on_sync(): void
    {
        [$event, $gateA, $general, $gateB] = $this->publishedEvent();
        $owner = $this->user(Role::ORGANIZER, $event->organizer_id);
        $vip = $this->vipType($event);
        $this->putBindings($owner, $event, [
            ['ticket_type_id' => $general->id, 'gate_ids' => [$gateA->id]],
            ['ticket_type_id' => $vip->id, 'gate_ids' => [$gateB->id]],
        ])->assertOk();

        [$ticket, $credential] = $this->paidTicket($vip);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gateA, $dev['device']);

        $snap = $this->snapshotFor($staff, $dev, $event, $gateA);
        $data = json_decode(base64_decode($snap['payload']), true);
        $this->assertSame(1, $data['v'], 'payload version stays 1');
        $this->assertSame([$gateA->id], $data['gate_map'][$general->id]);
        $this->assertSame([$gateB->id], $data['gate_map'][$vip->id]);
        $entry = collect($data['tickets'])->firstWhere('code', $ticket->public_code);
        $this->assertNotNull($entry);
        $this->assertSame($vip->id, $entry['type_id']);

        // The device accepted the VIP ticket at the General gate while offline; the server refuses it.
        $e = $this->offlineEvent($dev, $snap, $staff, $event, $gateA, $credential, 'accepted');
        $this->sync($staff, $dev, $snap, [$e])->assertOk()
            ->assertJsonPath('results.0.outcome', 'rejected')
            ->assertJsonPath('results.0.reason', 'offline_accepted_wrong_gate')
            ->assertJsonPath('results.0.result', 'invalid');
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status, 'the rejected offline scan consumes nothing');
        $row = ValidationEvent::query()->where('client_event_id', $e['client_event_id'])->firstOrFail();
        $this->assertSame('rejected', $row->reconciliation_status);
        $this->assertTrue($row->needs_review);
    }

    public function test_entry_pass_prints_the_gate_names(): void
    {
        [$event, $gateA, $general, $gateB] = $this->publishedEvent();
        $owner = $this->user(Role::ORGANIZER, $event->organizer_id);
        $vip = $this->vipType($event);
        $this->putBindings($owner, $event, [
            ['ticket_type_id' => $general->id, 'gate_ids' => [$gateA->id]],
            ['ticket_type_id' => $vip->id, 'gate_ids' => [$gateB->id]],
        ])->assertOk();

        $customer = $this->user(Role::CUSTOMER);
        [$ticket] = $this->paidTicket($vip, $customer);
        $order = Order::findOrFail($ticket->order_id);

        $pass = app(EntryPassBuilder::class)->forOrder($order);
        $this->assertNotNull($pass);
        $this->assertSame('Gate B', $pass->tickets[0]->gate);

        Sanctum::actingAs($customer);
        $pdf = $this->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        $text = (new PdfReader($pdf))->pages()[0]['text'];
        $this->assertStringContainsString('Gate B', $text, 'the PDF gate cell shows the bound gate');
    }

    public function test_gate_with_bindings_cannot_be_deleted(): void
    {
        [$event, $gateA, $general, $gateB] = $this->publishedEvent();
        $owner = $this->user(Role::ORGANIZER, $event->organizer_id);
        $this->putBindings($owner, $event, [
            ['ticket_type_id' => $general->id, 'gate_ids' => [$gateA->id]],
        ])->assertOk();

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/organizer/events/{$event->id}/gates/{$gateA->id}")->assertStatus(422);
        $this->assertNotNull(Gate::find($gateA->id));

        // The unbound gate can still be deleted.
        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/organizer/events/{$event->id}/gates/{$gateB->id}")->assertOk();
        $this->assertNull(Gate::find($gateB->id));
    }
}
