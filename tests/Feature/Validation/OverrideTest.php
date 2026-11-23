<?php

namespace Tests\Feature\Validation;

use App\Modules\Identity\Models\Role;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Validation\Models\ValidationEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OverrideTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'Holder showed ID; scanner glitch at Gate A';

    /** A disputed already_used scan whose ticket is, in fact, still issued (e.g. a scanner fault). */
    private function dispute(): array
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket, $cred] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        $original = ValidationEvent::create([
            'client_event_id' => (string) Str::uuid(), 'event_id' => $event->id, 'gate_id' => $gate->id,
            'device_id' => $dev['device']->id, 'staff_user_id' => $staff->id, 'ticket_id' => $ticket->id,
            'presented_credential_hash' => hash('sha256', $cred), 'mode' => 'online',
            'result' => ValidationEvent::RESULT_ALREADY_USED, 'reason' => 'already_consumed', 'server_received_at' => now(),
        ]);

        return [$original, $ticket, $cred, $event, $gate, $staff, $dev];
    }

    private function override(string $id, $actor, array $body = [])
    {
        return $this->actingAs($actor, 'sanctum')->postJson("/api/admin/validation-events/{$id}/override", $body + ['decision' => 'admit', 'reason' => self::REASON]);
    }

    public function test_admit_override_consumes_once_and_references_the_untouched_original(): void
    {
        [$original, $ticket, $cred, $event, $gate, $staff, $dev] = $this->dispute();
        $before = DB::table('validation_events')->where('id', $original->id)->first();
        $admin = $this->user(Role::ADMIN, null, ['validation.override']);

        $res = $this->override($original->id, $admin)->assertCreated()->assertJsonPath('data.result', 'valid')
            ->assertJsonPath('data.mode', 'override')->assertJsonPath('data.override_of', $original->id);

        $new = ValidationEvent::findOrFail($res->json('data.scan_id'));
        $this->assertSame($original->id, $new->override_of);
        $this->assertSame($ticket->id, $new->authoritative_ticket_id);
        $this->assertSame($admin->id, $new->staff_user_id);
        $this->assertEquals($before, DB::table('validation_events')->where('id', $original->id)->first(), 'original is never edited');
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
        $this->assertSame($new->id, $ticket->fresh()->consumed_validation_event_id);

        $audit = DB::table('audit_logs')->where('action', 'validation.override_admit')->where('result', 'success')->first();
        $meta = json_decode($audit->metadata, true);
        $this->assertSame([$original->id, $new->id, self::REASON], [$meta['original_validation_event_id'], $meta['override_validation_event_id'], $meta['reason']]);
        $this->assertSame($admin->id, $audit->actor_user_id);

        // First-scan-wins still holds after an override: the next scan is already_used.
        $this->scan($staff, $dev, $event, $gate, $cred)->assertJson(['result' => 'already_used']);
        // And the same dispute cannot be overridden twice.
        $this->override($original->id, $this->user(Role::SUPER_ADMIN))->assertStatus(422);
        $this->assertSame(1, ValidationEvent::query()->where('authoritative_ticket_id', $ticket->id)->count());
    }

    public function test_override_of_a_consumed_or_refunded_ticket_fails_and_changes_nothing(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);

        // Real already_used dispute: the ticket really was consumed by an earlier scan.
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket, $cred] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertJson(['result' => 'valid']);
        $usedId = $this->scan($staff, $dev, $event, $gate, $cred)->assertJson(['result' => 'already_used'])->json('scan.scan_id');
        $count = ValidationEvent::query()->count();
        $this->override($usedId, $super)->assertStatus(422);
        $this->assertSame($count, ValidationEvent::query()->count());

        // Refunded ticket.
        [$o2, $t2] = $this->dispute();
        $t2->forceFill(['status' => Ticket::STATUS_REFUNDED])->save();
        $this->override($o2->id, $super)->assertStatus(422);
        $this->assertSame(Ticket::STATUS_REFUNDED, $t2->fresh()->status);
        $this->assertSame(0, ValidationEvent::query()->where('override_of', $o2->id)->count());

        // A valid scan is not overridable; a decision other than admit is rejected.
        $validId = ValidationEvent::query()->where('result', 'valid')->value('id');
        $this->override($validId, $super)->assertStatus(422);
        [$o3] = $this->dispute();
        $this->override($o3->id, $super, ['decision' => 'unconsume'])->assertStatus(422)->assertJsonValidationErrors('decision');
        $this->override($o3->id, $super, ['reason' => 'too short'])->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_override_needs_the_explicit_grant_and_denials_are_audited(): void
    {
        [$original, $ticket] = $this->dispute();
        $org = DB::table('events')->where('id', $original->event_id)->value('organizer_id');

        foreach ([$this->user(Role::ADMIN), $this->user(Role::ADMIN, null, ['staff.manage']), $this->user(Role::ORGANIZER, $org), $this->user(Role::STAFF)] as $u) {
            $this->override($original->id, $u)->assertForbidden();
            $this->assertDatabaseHas('audit_logs', ['action' => 'validation.override_admit', 'result' => 'denied', 'actor_user_id' => $u->id]);
        }
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);

        $this->override($original->id, $this->user(Role::SUPER_ADMIN))->assertCreated();
    }

    public function test_wrong_event_override_is_refused_because_it_would_consume_another_events_ticket(): void
    {
        [$event, $gate] = $this->publishedEvent();
        [, , $otherType] = $this->publishedEvent();
        [$otherTicket, $otherCred] = $this->paidTicket($otherType);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        $id = $this->scan($staff, $dev, $event, $gate, $otherCred)->assertJson(['result' => 'wrong_event'])->json('scan.scan_id');

        $this->override($id, $this->user(Role::SUPER_ADMIN))->assertStatus(422);
        $this->assertSame(Ticket::STATUS_ISSUED, $otherTicket->fresh()->status);
    }
}
