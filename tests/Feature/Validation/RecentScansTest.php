<?php

namespace Tests\Feature\Validation;

use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Owner decision #3: show ALL scans with time — no 60-second window. */
class RecentScansTest extends TestCase
{
    use RefreshDatabase;

    public function test_scanner_lists_all_scans_with_time_ticket_gate_staff_device_and_result_without_time_cutoff(): void
    {
        [$event, $gateA, $type, $gateB] = $this->publishedEvent();
        [$ticket, $cred] = $this->paidTicket($type);
        $s1 = $this->user(Role::STAFF);
        $s2 = $this->user(Role::STAFF);
        $d1 = $this->device();
        $d2 = $this->device();
        $this->assign($s1, $event, $gateA, $d1['device']);
        $this->assign($s2, $event, $gateB, $d2['device']);

        $this->scan($s1, $d1, $event, $gateA, $cred);              // valid
        $this->travel(5)->minutes();                               // far outside any 60-second window
        $this->scan($s2, $d2, $event, $gateB, $cred);              // already_used at the other gate
        $this->travel(2)->hours();
        $this->scan($s1, $d1, $event, $gateA, $cred);              // already_used again, hours later
        $this->scan($s1, $d1, $event, $gateA, 'not-a-real-credential'); // invalid

        $res = $this->actingAs($s2, 'sanctum')
            ->getJson("/api/scanner/events/{$event->id}/scans", $this->deviceHeaders($d2))
            ->assertOk();

        $rows = $res->json('data');
        $this->assertCount(4, $rows, 'Every scan is listed, old ones included');
        $this->assertSame(['invalid', 'already_used', 'already_used', 'valid'], array_column($rows, 'result')); // newest first

        foreach ($rows as $row) {
            $this->assertNotEmpty($row['scanned_at']);
            $this->assertArrayHasKey('id', $row['gate']);
            $this->assertNotEmpty($row['gate']['name']);
            $this->assertNotEmpty($row['staff']['id']);
            $this->assertNotEmpty($row['device']['id']);
        }
        $this->assertSame($ticket->public_code, $rows[3]['ticket_code']);
        $this->assertSame('Gate A', $rows[3]['gate']['name']);
        $this->assertSame('Gate B', $rows[2]['gate']['name']);
        $this->assertSame($s2->id, $rows[2]['staff']['id']);
        $this->assertSame($d2['device']->id, $rows[2]['device']['id']);
        $this->assertNull($rows[0]['ticket_code']); // unknown credential: no ticket, still listed
    }

    public function test_list_is_paginated_by_cursor_not_truncated_by_time(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        [, $cred] = $this->paidTicket($type);
        for ($i = 0; $i < 5; $i++) {
            $this->scan($staff, $dev, $event, $gate, $cred);
            $this->travel(10)->minutes();
        }

        $page1 = $this->actingAs($staff, 'sanctum')->getJson("/api/scanner/events/{$event->id}/scans?per_page=3", $this->deviceHeaders($dev))->assertOk();
        $this->assertCount(3, $page1->json('data'));
        $page2 = $this->actingAs($staff, 'sanctum')->getJson("/api/scanner/events/{$event->id}/scans?per_page=3&cursor=".$page1->json('next_cursor'), $this->deviceHeaders($dev))->assertOk();
        $this->assertCount(2, $page2->json('data'));
        $this->assertNull($page2->json('next_cursor'));
    }

    public function test_staff_cannot_list_scans_of_an_event_they_are_not_assigned_to(): void
    {
        [$event, $gate] = $this->publishedEvent();
        [$other] = $this->publishedEvent();
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);

        $this->actingAs($staff, 'sanctum')->getJson("/api/scanner/events/{$other->id}/scans", $this->deviceHeaders($dev))->assertForbidden();
    }
}
