<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Task 16 (OD-032): the per-event validation grace is set by the organizer and stored on the event. */
class ValidationGraceTest extends TestCase
{
    use RefreshDatabase;

    private function create(array $extra = [])
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $starts = now()->addDays(30)->startOfHour();

        return [$owner, $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/events', $extra + [
            'organizer_id' => $org->id, 'title' => 'Dhaka Jazz Night', 'venue' => 'ICCB',
            'starts_at' => $starts->toIso8601String(), 'ends_at' => $starts->copy()->addHours(4)->toIso8601String(),
        ]), $starts];
    }

    public function test_default_grace_is_120_minutes_when_nothing_is_set(): void
    {
        [, $res, $starts] = $this->create();
        $res->assertCreated()->assertJsonPath('data.validation_grace_minutes', 120);

        $event = Event::findOrFail($res->json('data.id'));
        $this->assertSame(120, $event->validation_grace_minutes);
        $this->assertTrue($event->validationCutoff()->equalTo($starts->copy()->addHours(4)->addMinutes(120)));
        $this->assertTrue($starts->copy()->addHours(6)->equalTo($res->json('data.validation_cutoff_at')));
    }

    public function test_organizer_sets_the_grace_on_create_and_changes_it_on_edit(): void
    {
        [$owner, $res] = $this->create(['validation_grace_minutes' => 30]);
        $res->assertCreated()->assertJsonPath('data.validation_grace_minutes', 30);
        $id = $res->json('data.id');

        $this->actingAs($owner, 'sanctum')->patchJson("/api/organizer/events/{$id}", ['validation_grace_minutes' => 300])
            ->assertOk()->assertJsonPath('data.validation_grace_minutes', 300);
        $this->assertSame(300, Event::findOrFail($id)->validation_grace_minutes);
        $this->assertDatabaseHas('audit_logs', ['action' => 'event.updated', 'resource_id' => $id]);
        $this->actingAs($owner, 'sanctum')->getJson("/api/organizer/events/{$id}")->assertOk()->assertJsonPath('data.validation_grace_minutes', 300);
    }

    public function test_grace_must_be_a_whole_number_of_minutes_between_0_and_1440(): void
    {
        [, $res] = $this->create(['validation_grace_minutes' => -1]);
        $res->assertStatus(422)->assertJsonValidationErrors('validation_grace_minutes');
        [, $res] = $this->create(['validation_grace_minutes' => 1441]);
        $res->assertStatus(422)->assertJsonValidationErrors('validation_grace_minutes');
        [, $res] = $this->create(['validation_grace_minutes' => 'two hours']);
        $res->assertStatus(422)->assertJsonValidationErrors('validation_grace_minutes');
        [, $res] = $this->create(['validation_grace_minutes' => 0]);
        $res->assertCreated()->assertJsonPath('data.validation_grace_minutes', 0);
    }

    public function test_grace_stays_editable_after_tickets_are_sold_while_times_do_not(): void
    {
        [$event, , $type] = $this->publishedEvent();
        $this->paidTicket($type);
        $owner = $this->user(Role::ORGANIZER, $event->organizer_id);

        $this->actingAs($owner, 'sanctum')->patchJson("/api/organizer/events/{$event->id}", ['validation_grace_minutes' => 45])
            ->assertOk()->assertJsonPath('data.validation_grace_minutes', 45);
        $this->actingAs($owner, 'sanctum')->patchJson("/api/organizer/events/{$event->id}", ['ends_at' => now()->addDays(20)->toIso8601String()])
            ->assertStatus(422);
    }

    public function test_another_organizer_cannot_change_the_grace(): void
    {
        [$event] = $this->publishedEvent();
        $other = $this->user(Role::ORGANIZER, $this->organizer('Other')->id);

        $this->actingAs($other, 'sanctum')->patchJson("/api/organizer/events/{$event->id}", ['validation_grace_minutes' => 5])->assertForbidden();
        $this->assertSame(120, $event->fresh()->validation_grace_minutes);
    }
}
