<?php

namespace Tests\Feature\Validation;

use App\Modules\Identity\Models\Role;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Validation\Models\ValidationEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScanHistoryAndLookupTest extends TestCase
{
    use RefreshDatabase;

    /** valid x2 (A, B), already_used x1 (B), invalid x1 (A) on a 3-ticket-sold event. */
    private function scannedEvent(): array
    {
        $org = $this->organizer();
        [$event, $gateA, $type, $gateB] = $this->publishedEvent($org);
        [, $c1] = $this->paidTicket($type);
        [, $c2] = $this->paidTicket($type);
        $this->paidTicket($type); // sold, never scanned
        $sa = $this->user(Role::STAFF);
        $sb = $this->user(Role::STAFF);
        $da = $this->device();
        $db = $this->device();
        $this->assign($sa, $event, $gateA, $da['device']);
        $this->assign($sb, $event, $gateB, $db['device']);

        $this->scan($sa, $da, $event, $gateA, $c1)->assertJson(['result' => 'valid']);
        $this->scan($sb, $db, $event, $gateB, $c2)->assertJson(['result' => 'valid']);
        $this->scan($sb, $db, $event, $gateB, $c1)->assertJson(['result' => 'already_used']);
        $this->scan($sa, $da, $event, $gateA, 'not-a-real-credential')->assertJson(['result' => 'invalid']);

        return [$org, $event, $gateA, $gateB, $sa, $sb, $da, $db, $type];
    }

    public function test_organizer_scan_list_shows_all_results_with_details_and_filters(): void
    {
        [$org, $event, $gateA, $gateB, , $sb, , $db] = $this->scannedEvent();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $url = "/api/organizer/events/{$event->id}/scans";

        $rows = $this->actingAs($owner, 'sanctum')->getJson($url)->assertOk()->assertJsonPath('meta.total', 4)->json('data');
        $this->assertSame(['invalid', 'already_used', 'valid', 'valid'], array_column($rows, 'result')); // newest first
        foreach ($rows as $r) {
            $this->assertNotEmpty($r['scanned_at']);
            $this->assertNotEmpty($r['gate']['name']);
            $this->assertNotEmpty($r['staff']['name']);
            $this->assertNotEmpty($r['device']['id']);
        }
        $this->assertSame($sb->id, $rows[1]['staff']['id']);
        $this->assertSame($db['device']->id, $rows[1]['device']['id']);
        $this->assertNotNull($rows[1]['ticket_code']);

        $this->assertSame(['already_used'], array_column($this->actingAs($owner, 'sanctum')->getJson("{$url}?result=already_used")->json('data'), 'result'));
        $this->assertSame(['already_used', 'valid'], array_column($this->actingAs($owner, 'sanctum')->getJson("{$url}?gate={$gateB->id}")->json('data'), 'result'));
        $this->assertSame(1, $this->actingAs($owner, 'sanctum')->getJson("{$url}?gate={$gateA->id}&result=valid")->json('meta.total'));
    }

    public function test_stats_match_the_scans_made(): void
    {
        [$org, $event, $gateA, $gateB] = $this->scannedEvent();

        $stats = $this->actingAs($this->user(Role::ORGANIZER, $org->id), 'sanctum')
            ->getJson("/api/organizer/events/{$event->id}/validation-stats")->assertOk()->json('data');

        $this->assertSame(4, $stats['total_scans']);
        $this->assertSame(2, $stats['admitted']);
        $this->assertSame(1, $stats['already_used']);
        $this->assertSame(1, $stats['invalid']);
        $this->assertSame(0, $stats['wrong_event']);
        $this->assertSame(0, $stats['ticket_not_active']);
        $this->assertSame(0, $stats['review_required']);
        $this->assertSame(2, $stats['tickets_admitted']);
        $this->assertSame(3, $stats['tickets_sold']);
        $perGate = collect($stats['per_gate'])->pluck('admitted', 'gate_id');
        $this->assertSame(1, $perGate[$gateA->id]);
        $this->assertSame(1, $perGate[$gateB->id]);
    }

    public function test_organizer_a_cannot_view_scans_or_stats_of_organizer_b(): void
    {
        [, $event] = $this->scannedEvent();
        $a = $this->user(Role::ORGANIZER, $this->organizer('A')->id);

        $this->actingAs($a, 'sanctum')->getJson("/api/organizer/events/{$event->id}/scans")->assertForbidden();
        $this->actingAs($a, 'sanctum')->getJson("/api/organizer/events/{$event->id}/validation-stats")->assertForbidden();
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'organizer.access_denied')->where('actor_user_id', $a->id)->count());
    }

    public function test_staff_lookup_is_read_only_scoped_and_never_returns_the_credential(): void
    {
        [$event, $gateA, $type, $gateB] = $this->publishedEvent();
        [$ticket, $cred] = $this->paidTicket($type);
        [$other, , $otherType] = $this->publishedEvent();
        [$otherTicket] = $this->paidTicket($otherType);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gateA, $dev['device']);
        $look = fn (string $code, $e, $g) => $this->actingAs($staff, 'sanctum')
            ->getJson("/api/scanner/tickets/{$code}?event_id={$e->id}&gate_id={$g->id}", $this->deviceHeaders($dev));

        $res = $look($ticket->public_code, $event, $gateA)->assertOk()
            ->assertJsonPath('data.code', $ticket->public_code)->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.ticket_type', 'General')->assertJsonPath('data.event.code', $event->public_code);
        $this->assertNotEmpty($res->json('data.holder_name'));
        $this->assertStringNotContainsString($cred, $res->getContent());
        $this->assertStringNotContainsString(hash('sha256', $cred), $res->getContent());
        $this->assertArrayNotHasKey('qr', $res->json('data'));

        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
        $this->assertSame(0, ValidationEvent::query()->count(), 'a lookup never creates a validation event');
        $this->assertDatabaseHas('audit_logs', ['action' => 'validation.ticket_lookup', 'resource_id' => $ticket->id, 'actor_user_id' => $staff->id]);

        // Outside the assignment: other gate, other event => scope denied.
        $look($ticket->public_code, $event, $gateB)->assertForbidden();
        $look($otherTicket->public_code, $other, $other->gates()->first())->assertForbidden();

        // Unknown code and another event's ticket get the same generic 404 (no oracle).
        $unknown = $look('TK-ABCDEFGHJK', $event, $gateA)->assertNotFound();
        $foreign = $look($otherTicket->public_code, $event, $gateA)->assertNotFound();
        $garbage = $look('hello', $event, $gateA)->assertNotFound();
        $this->assertSame($unknown->json(), $foreign->json());
        $this->assertSame($unknown->json(), $garbage->json());
    }

    public function test_lookup_needs_an_approved_device(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        $dev['token'] = 'forged';

        $this->actingAs($staff, 'sanctum')->getJson("/api/scanner/tickets/{$ticket->public_code}?event_id={$event->id}&gate_id={$gate->id}", $this->deviceHeaders($dev))->assertUnauthorized();
    }
}
