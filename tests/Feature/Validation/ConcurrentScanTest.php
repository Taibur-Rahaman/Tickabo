<?php

namespace Tests\Feature\Validation;

use App\Modules\Identity\Models\Role;
use App\Modules\Validation\Models\ValidationEvent;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Support\RunsConcurrently;
use Tests\TestCase;

/** Real race: the same QR is scanned at two gates (and more) at the same instant. */
class ConcurrentScanTest extends TestCase
{
    use DatabaseMigrations, RunsConcurrently;

    public function test_simultaneous_scans_at_different_gates_yield_exactly_one_entry(): void
    {
        $this->requireServerDatabase();
        [$event, $gateA, $type, $gateB] = $this->publishedEvent();
        [$ticket, $cred] = $this->paidTicket($type);

        $jobs = [];
        foreach (range(1, 8) as $i) {
            $gate = $i % 2 ? $gateA : $gateB;
            $staff = $this->user(Role::STAFF);
            $dev = $this->device();
            $this->assign($staff, $event, $gate, $dev['device']);
            $jobs[] = ['staff_id' => $staff->id, 'device_id' => $dev['device']->id, 'event_id' => $event->id, 'gate_id' => $gate->id, 'credential' => $cred];
        }

        $results = collect($this->runConcurrently('scan', $jobs));

        $this->assertSame(8, $results->where('ok', true)->count(), $results->toJson());
        $this->assertSame(1, $results->where('result', 'valid')->count(), $results->toJson());
        $this->assertSame(7, $results->where('result', 'already_used')->count(), $results->toJson());
        $this->assertSame(1, ValidationEvent::query()->where('authoritative_ticket_id', $ticket->id)->count());
        $this->assertSame(8, ValidationEvent::query()->where('ticket_id', $ticket->id)->count(), 'every attempt is recorded');
    }
}
