<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Support\RunsConcurrently;
use Tests\TestCase;

/** Real race: 10 buyers and the organizer's cancel hit the same event at the same instant. */
class ConcurrentCancelTest extends TestCase
{
    use DatabaseMigrations, RunsConcurrently;

    public function test_cancel_and_purchases_never_leave_reservations_on_a_cancelled_event(): void
    {
        $this->requireServerDatabase();
        $org = $this->organizer();
        [$event, , $type] = $this->publishedEvent($org, capacity: 50);
        $owner = $this->user(Role::ORGANIZER, $org->id);

        $jobs = collect(range(1, 10))->map(fn () => ['user_id' => $this->user(Role::CUSTOMER)->id, 'ticket_type_id' => $type->id, 'qty' => 1])->all();
        array_splice($jobs, 5, 0, [['_op' => 'cancel', 'event_id' => $event->id, 'user_id' => $owner->id]]);

        $results = collect($this->runConcurrently('reserve', $jobs));
        $this->assertSame(0, $results->filter(fn ($r) => ! $r['ok'] && ! in_array($r['error'], ['refused', 'sold_out'], true))->count(), $results->toJson());

        $type->refresh();
        if ($event->fresh()->status === Event::STATUS_CANCELLED) {
            $this->assertSame(0, $type->reserved_quantity + $type->sold_quantity, 'cancelled event must hold no reservations: '.$results->toJson());
            $this->assertSame(10, $results->where('error', 'refused')->count());
        } else {
            $this->assertSame($results->where('ok', true)->count(), $type->reserved_quantity);
            $this->assertGreaterThan(0, $type->reserved_quantity, 'cancel may only be refused because a purchase got in first');
        }
    }
}
