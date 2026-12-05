<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** OD-046: the public discovery category of an event, set by the organizer through the existing create/update API. */
class EventCategoryTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private string $orgId;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        $this->orgId = $org->id;
        $this->host = $this->user(Role::ORGANIZER, $org->id);
    }

    private function body(array $extra = []): array
    {
        return $extra + [
            'organizer_id' => $this->orgId, 'title' => 'Jazz Night', 'venue' => 'ICCB, Dhaka',
            'starts_at' => now()->addDays(10)->toIso8601String(), 'ends_at' => now()->addDays(10)->addHours(3)->toIso8601String(),
        ];
    }

    public function test_the_allowed_categories_are_the_eight_decided_ones(): void
    {
        $this->assertSame(['concert', 'show', 'meetup', 'workshop', 'conference', 'run', 'theatre', 'other'], Event::CATEGORIES);
    }

    public function test_an_organizer_sets_the_category_when_creating_an_event(): void
    {
        $this->actingAs($this->host, 'sanctum')->postJson('/api/organizer/events', $this->body(['category' => 'concert']))
            ->assertCreated()->assertJsonPath('data.category', 'concert');
        // Optional: an event without one is uncategorised.
        $this->actingAs($this->host, 'sanctum')->postJson('/api/organizer/events', $this->body(['title' => 'No Category']))
            ->assertCreated()->assertJsonPath('data.category', null);
        $this->assertSame(['concert', null], Event::query()->orderBy('title')->pluck('category')->all());
    }

    public function test_a_category_outside_the_list_is_refused(): void
    {
        foreach (['opera', 'Concert', 'concerts', 5, ['concert']] as $bad) {
            $this->actingAs($this->host, 'sanctum')->postJson('/api/organizer/events', $this->body(['category' => $bad]))
                ->assertUnprocessable()->assertJsonValidationErrors('category');
        }
        $this->assertSame(0, Event::query()->count());
    }

    public function test_an_organizer_changes_and_clears_the_category_through_the_existing_update(): void
    {
        $id = $this->actingAs($this->host, 'sanctum')->postJson('/api/organizer/events', $this->body())->assertCreated()->json('data.id');

        $this->patchJson("/api/organizer/events/{$id}", ['category' => 'theatre'])->assertOk()->assertJsonPath('data.category', 'theatre');
        $this->getJson("/api/organizer/events/{$id}")->assertOk()->assertJsonPath('data.category', 'theatre');
        $this->patchJson("/api/organizer/events/{$id}", ['title' => 'Renamed'])->assertOk()->assertJsonPath('data.category', 'theatre');
        $this->patchJson("/api/organizer/events/{$id}", ['category' => 'opera'])->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->patchJson("/api/organizer/events/{$id}", ['category' => null])->assertOk()->assertJsonPath('data.category', null);
        $this->assertNull(Event::findOrFail($id)->category);
    }

    public function test_another_organizer_cannot_change_it(): void
    {
        $id = $this->actingAs($this->host, 'sanctum')->postJson('/api/organizer/events', $this->body(['category' => 'run']))->assertCreated()->json('data.id');
        $other = $this->user(Role::ORGANIZER, $this->organizer('Other')->id);
        $this->app['auth']->forgetGuards();
        $this->actingAs($other, 'sanctum')->patchJson("/api/organizer/events/{$id}", ['category' => 'show'])->assertForbidden();
        $this->assertSame('run', Event::findOrFail($id)->category);
    }

    public function test_the_category_can_still_change_after_tickets_are_sold(): void
    {
        [$event, , $type] = $this->publishedEvent(\App\Modules\Identity\Models\Organizer::findOrFail($this->orgId));
        $this->paidTicket($type);
        $this->app['auth']->forgetGuards();

        // A term of sale is locked once tickets are sold; where the event is listed is not a term of sale.
        $this->actingAs($this->host, 'sanctum')->patchJson("/api/organizer/events/{$event->id}", ['title' => 'New Title'])->assertUnprocessable();
        $this->patchJson("/api/organizer/events/{$event->id}", ['category' => 'conference'])->assertOk()->assertJsonPath('data.category', 'conference');
    }

    public function test_the_public_listing_filters_by_category_without_exposing_a_new_field(): void
    {
        [$event] = $this->publishedEvent();
        $event->forceFill(['category' => 'workshop'])->save();
        [$plain] = $this->publishedEvent();

        $rows = $this->getJson('/api/events?category=workshop')->assertOk()->json('data');
        $this->assertSame([$event->public_code], array_column($rows, 'public_code'));
        // The row shape of the public list is unchanged (it is cached and pinned elsewhere).
        $this->assertArrayNotHasKey('category', $rows[0]);
        $this->assertCount(2, $this->getJson('/api/events')->assertOk()->json('data'));
        $this->assertSame([], $this->getJson('/api/events?category=run')->assertOk()->json('data'));
        $this->assertNotSame($event->public_code, $plain->public_code);
    }

    public function test_the_organizer_dashboard_offers_the_category_on_create_and_on_the_event(): void
    {
        // PATCH-13: the selects are panel markup, so they come with an organizer's bearer token (the anonymous
        // shell has none of them).
        $this->assertStringNotContainsString('id="createCategory"', $this->get('/organizer')->assertOk()->getContent());
        $html = $this->panelPage('/organizer', $this->user(Role::ORGANIZER, $this->organizer()->id))->assertOk()->getContent();
        foreach (['createCategory', 'evCategory'] as $id) {
            $this->assertSame(1, preg_match('#<select id="'.$id.'"[^>]*>(.*?)</select>#s', $html, $m), $id);
            preg_match_all('#<option value="([^"]*)"#', $m[1], $values);
            $this->assertSame(['', ...Event::CATEGORIES], $values[1]);
        }
        $js = (string) file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString("category: \$('createCategory').value || null", $js);
        $this->assertStringContainsString("method: 'PATCH', body: { category: \$('evCategory').value || null }", $js);
    }
}
