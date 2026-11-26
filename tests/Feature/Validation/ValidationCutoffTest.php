<?php

namespace Tests\Feature\Validation;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Validation\Models\ValidationEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Task 16 (OD-032): online validation stops after ends_at + the event's validation grace. */
class ValidationCutoffTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A published event whose times are moved so that ends_at = now + $endsInMinutes, with a paid ticket and an
     * assigned staff member. Times are moved after purchase so the sale itself is never affected.
     *
     * @return array{0: Event, 1: \App\Modules\Events\Models\Gate, 2: Ticket, 3: string, 4: \App\Modules\Identity\Models\User, 5: array}
     */
    private function world(int $endsInMinutes, ?int $grace = null): array
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket, $cred] = $this->paidTicket($type);
        $event->forceFill(array_filter([
            'starts_at' => now()->addMinutes($endsInMinutes)->subHours(4),
            'ends_at' => now()->addMinutes($endsInMinutes),
            'validation_grace_minutes' => $grace,
        ], fn ($v) => $v !== null))->save();
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);

        return [$event->fresh(), $gate, $ticket, $cred, $staff, $dev];
    }

    public function test_scan_before_the_event_ends_validates_normally(): void
    {
        [$event, $gate, $ticket, $cred, $staff, $dev] = $this->world(endsInMinutes: 60);

        $this->scan($staff, $dev, $event, $gate, $cred)->assertOk()->assertJson(['result' => 'valid', 'entry_allowed' => true]);
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
    }

    public function test_scan_inside_the_default_grace_validates_normally(): void
    {
        // Ended 119 minutes ago, default grace 120.
        [$event, $gate, $ticket, $cred, $staff, $dev] = $this->world(endsInMinutes: -119);
        $this->assertSame(120, $event->validation_grace_minutes);

        $this->scan($staff, $dev, $event, $gate, $cred)->assertOk()->assertJson(['result' => 'valid', 'entry_allowed' => true]);
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
    }

    public function test_scan_after_ends_at_plus_default_grace_returns_event_ended_and_leaves_the_ticket_alone(): void
    {
        [$event, $gate, $ticket, $cred, $staff, $dev] = $this->world(endsInMinutes: -121);

        $res = $this->scan($staff, $dev, $event, $gate, $cred)->assertOk()
            ->assertJson(['result' => 'event_ended', 'entry_allowed' => false])
            ->assertJsonPath('scan.result', 'event_ended')
            ->assertJsonPath('scan.reason', 'event_ended')
            ->assertJsonPath('ticket.status', Ticket::STATUS_ISSUED);

        // No silent consumption, no status change, but the attempt is on record and linked to the ticket.
        $fresh = $ticket->fresh();
        $this->assertSame(Ticket::STATUS_ISSUED, $fresh->status);
        $this->assertNull($fresh->consumed_at);
        $this->assertNull($fresh->consumed_validation_event_id);
        $row = ValidationEvent::query()->findOrFail($res->json('scan.scan_id'));
        $this->assertSame(ValidationEvent::RESULT_EVENT_ENDED, $row->result);
        $this->assertSame($ticket->id, $row->ticket_id);
        $this->assertNull($row->authoritative_ticket_id);
        $this->assertSame(['event_ended'], array_column($res->json('ticket_scan_history'), 'result'));
    }

    public function test_a_used_ticket_scanned_after_the_cutoff_is_event_ended_not_already_used(): void
    {
        [$event, $gate, $ticket, $cred, $staff, $dev] = $this->world(endsInMinutes: 30);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertJson(['result' => 'valid']);

        $this->travel(30 + 121)->minutes();
        $this->scan($staff, $dev, $event, $gate, $cred)->assertOk()->assertJson(['result' => 'event_ended', 'entry_allowed' => false]);
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
        $this->assertSame(1, ValidationEvent::query()->where('authoritative_ticket_id', $ticket->id)->count());
    }

    public function test_an_organizer_configured_short_grace_is_respected(): void
    {
        [$event, $gate, , $cred, $staff, $dev] = $this->world(endsInMinutes: -29, grace: 30);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertJson(['result' => 'valid']);

        [$event, $gate, , $cred, $staff, $dev] = $this->world(endsInMinutes: -31, grace: 30);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertJson(['result' => 'event_ended']);
    }

    public function test_an_organizer_configured_long_grace_is_respected(): void
    {
        [$event, $gate, , $cred, $staff, $dev] = $this->world(endsInMinutes: -299, grace: 300);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertJson(['result' => 'valid']);

        [$event, $gate, , $cred, $staff, $dev] = $this->world(endsInMinutes: -301, grace: 300);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertJson(['result' => 'event_ended']);
    }

    public function test_zero_grace_cuts_off_right_after_ends_at(): void
    {
        [$event, $gate, , $cred, $staff, $dev] = $this->world(endsInMinutes: -1, grace: 0);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertJson(['result' => 'event_ended']);
    }

    public function test_an_unknown_credential_after_the_cutoff_is_still_invalid(): void
    {
        [$event, $gate, , , $staff, $dev] = $this->world(endsInMinutes: -500);
        $this->scan($staff, $dev, $event, $gate, 'TK1.'.str_repeat('A', 43))->assertOk()->assertJson(['result' => 'invalid']);
    }

    public function test_past_event_scan_history_stays_readable_by_organizer_and_super_admin(): void
    {
        [$event, $gate, $ticket, $cred, $staff, $dev] = $this->world(endsInMinutes: 10);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertJson(['result' => 'valid']);
        $this->travel(10 + 121)->minutes();
        $this->scan($staff, $dev, $event, $gate, $cred)->assertJson(['result' => 'event_ended']);
        // Long after the event: history is still there.
        $this->travel(30)->days();

        $url = "/api/organizer/events/{$event->id}/scans";
        foreach ([$this->user(Role::ORGANIZER, $event->organizer_id), $this->user(Role::SUPER_ADMIN)] as $reader) {
            $rows = $this->actingAs($reader, 'sanctum')->getJson($url)->assertOk()->json('data');
            $this->assertSame(['event_ended', 'valid'], array_column($rows, 'result'));
            $this->assertSame(['event_ended'], array_column($this->actingAs($reader, 'sanctum')->getJson("{$url}?result=event_ended")->json('data'), 'result'));
            $stats = $this->actingAs($reader, 'sanctum')->getJson("/api/organizer/events/{$event->id}/validation-stats")->assertOk()->json('data');
            $this->assertSame(1, $stats['event_ended']);
            $this->assertSame(1, $stats['admitted']);
        }
        $this->actingAs($this->user(Role::ORGANIZER, $event->organizer_id), 'sanctum')->getJson("/api/organizer/events/{$event->id}")
            ->assertOk()->assertJsonPath('data.id', $event->id);
        $this->assertSame(2, ValidationEvent::query()->where('ticket_id', $ticket->id)->count());
    }

    public function test_an_event_without_an_end_time_has_no_cutoff(): void
    {
        [$event, $gate, , $cred, $staff, $dev] = $this->world(endsInMinutes: -1000);
        $event->forceFill(['ends_at' => null])->save();

        $this->scan($staff, $dev, $event->fresh(), $gate, $cred)->assertJson(['result' => 'valid']);
    }
}
