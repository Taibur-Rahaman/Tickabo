<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief H, H-F1b: the event description ENTRY field — the follow-up to H-F1, which added the
 * column and the public-page section but no way to enter a description anywhere. The organizer
 * enters it in step 1 of the 5-step Create Event flow and edits it later from the event page;
 * both go through the existing create/update API. There is no admin event-edit form in the
 * codebase (the admin panel has only the platform-fee editor and the approval queue), so no
 * admin path is added here. Optional throughout: an event never fails validation for lacking
 * a description, and a blank description stores null so the public page renders nothing.
 */
class EventDescriptionTest extends TestCase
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

    public function test_an_organizer_sets_the_description_when_creating_an_event(): void
    {
        $this->actingAs($this->host, 'sanctum')->postJson('/api/organizer/events', $this->body([
            'description' => "  Three days of winter music.\nGates open at 5pm.  ",
        ]))->assertCreated()->assertJsonPath('data.description', "Three days of winter music.\nGates open at 5pm.");

        $this->assertSame(
            "Three days of winter music.\nGates open at 5pm.",
            Event::query()->sole()->description
        );
    }

    public function test_a_missing_or_blank_description_stays_null_and_the_event_still_creates(): void
    {
        $this->actingAs($this->host, 'sanctum')->postJson('/api/organizer/events', $this->body())
            ->assertCreated()->assertJsonPath('data.description', null);
        $this->actingAs($this->host, 'sanctum')->postJson('/api/organizer/events', $this->body([
            'title' => 'Blank Description', 'description' => "  \n  ",
        ]))->assertCreated()->assertJsonPath('data.description', null);

        $this->assertSame([null, null], Event::query()->orderBy('title')->pluck('description')->all());
    }

    public function test_a_description_over_the_limit_is_refused(): void
    {
        $this->actingAs($this->host, 'sanctum')->postJson('/api/organizer/events', $this->body([
            'description' => str_repeat('a', 5001),
        ]))->assertUnprocessable()->assertJsonValidationErrors('description');
        $this->assertSame(0, Event::query()->count());
    }

    public function test_an_organizer_changes_and_clears_the_description_through_the_existing_update(): void
    {
        $id = $this->actingAs($this->host, 'sanctum')->postJson('/api/organizer/events', $this->body())->assertCreated()->json('data.id');

        $this->patchJson("/api/organizer/events/{$id}", ['description' => '  Winter music, three nights.  '])
            ->assertOk()->assertJsonPath('data.description', 'Winter music, three nights.');
        $this->getJson("/api/organizer/events/{$id}")->assertOk()->assertJsonPath('data.description', 'Winter music, three nights.');
        $this->patchJson("/api/organizer/events/{$id}", ['title' => 'Renamed'])->assertOk()->assertJsonPath('data.description', 'Winter music, three nights.');
        $this->patchJson("/api/organizer/events/{$id}", ['description' => str_repeat('b', 5001)])
            ->assertUnprocessable()->assertJsonValidationErrors('description');
        $this->patchJson("/api/organizer/events/{$id}", ['description' => "  \n  "])->assertOk()->assertJsonPath('data.description', null);
        $this->assertNull(Event::findOrFail($id)->description);
        $this->patchJson("/api/organizer/events/{$id}", ['description' => 'Back again'])->assertOk();
        $this->patchJson("/api/organizer/events/{$id}", ['description' => null])->assertOk()->assertJsonPath('data.description', null);
        $this->assertNull(Event::findOrFail($id)->description);
    }

    public function test_another_organizer_cannot_change_it(): void
    {
        $id = $this->actingAs($this->host, 'sanctum')->postJson('/api/organizer/events', $this->body(['description' => 'Ours']))->assertCreated()->json('data.id');
        $other = $this->user(Role::ORGANIZER, $this->organizer('Other')->id);
        $this->app['auth']->forgetGuards();
        $this->actingAs($other, 'sanctum')->patchJson("/api/organizer/events/{$id}", ['description' => 'Theirs'])->assertForbidden();
        $this->assertSame('Ours', Event::findOrFail($id)->description);
    }

    public function test_a_description_saved_from_the_form_renders_on_the_public_event_page(): void
    {
        $starts = now()->addDays(3);
        $event = MarketplaceFixtures::event([
            'organizer_id' => $this->orgId, 'title' => 'Described Live', 'venue' => 'Test Venue, Dhaka',
            'starts_at' => $starts, 'ends_at' => $starts->copy()->addHours(3),
        ]);

        // The organizer edits the description on the event page (the PATCH the description form sends).
        $this->actingAs($this->host, 'sanctum')->patchJson("/api/organizer/events/{$event->id}", [
            'description' => "Three days of winter music.\nGates open at 5pm.",
        ])->assertOk()->assertJsonPath('data.description', "Three days of winter music.\nGates open at 5pm.");

        $this->get('/events/'.$event->public_code)->assertOk()
            ->assertSeeInOrder(['Test Venue, Dhaka', 'About this event', 'Three days of winter music.', 'Ticket types and prices'], false); // Brief K: English default

        // Clearing it removes the description; the section shows the honest empty note (Brief K).
        $this->actingAs($this->host, 'sanctum')->patchJson("/api/organizer/events/{$event->id}", ['description' => null])->assertOk();
        $this->get('/events/'.$event->public_code)->assertOk()->assertDontSee('Three days of winter music.', false)
            ->assertSee('The organizer has not added a description for this event yet.', false);
    }

    public function test_the_description_can_still_change_after_tickets_are_sold(): void
    {
        [$event, , $type] = $this->publishedEvent(Organizer::findOrFail($this->orgId));
        $this->paidTicket($type);
        $this->app['auth']->forgetGuards();

        // A term of sale is locked once tickets are sold; the description is display copy, not a term of sale.
        $this->actingAs($this->host, 'sanctum')->patchJson("/api/organizer/events/{$event->id}", ['title' => 'New Title'])->assertUnprocessable();
        $this->patchJson("/api/organizer/events/{$event->id}", ['description' => 'Updated after sales'])
            ->assertOk()->assertJsonPath('data.description', 'Updated after sales');
        $this->assertSame('Updated after sales', Event::findOrFail($event->id)->description);
    }

    public function test_the_organizer_dashboard_offers_the_description_on_create_and_on_the_event(): void
    {
        // PATCH-13: the textareas are panel markup, so they come with an organizer's bearer token (the anonymous
        // shell has none of them).
        $this->assertStringNotContainsString('id="createDescription"', $this->get('/organizer')->assertOk()->getContent());
        $html = $this->panelPage('/organizer', $this->user(Role::ORGANIZER, $this->organizer()->id))->assertOk()->getContent();
        foreach (['createDescription', 'evDescription'] as $id) {
            $this->assertSame(1, preg_match('#<textarea id="'.$id.'"[^>]*>#', $html), $id);
        }
        $this->assertStringContainsString('id="descriptionForm"', $html);
        $js = (string) file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString("description: \$('createDescription').value.trim() || null", $js);
        $this->assertStringContainsString("method: 'PATCH', body: { description: \$('evDescription').value.trim() || null }", $js);
        $this->assertStringContainsString("on('descriptionForm', 'submit', saveDescription)", $js); // Brief K guarded binder
    }

    public function test_a_failed_description_save_keeps_what_the_organizer_typed(): void
    {
        // Brief H, H-F1b v2 (F1b-1): a failed save must NOT reset the textarea to the stored
        // description — fail() already shows the error banner, and the typed text stays put.
        $js = (string) file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringNotContainsString("\$('evDescription').value = S.ev.data.description", $js);
        $this->assertStringContainsString("if (fail(r)) return;", $js);

        // Brief H, H-F1b v2 (F1b-3, F1b-4): the edit form is stacked (not a flex row) and sits
        // OUTSIDE the Advanced settings details, so it is always visible on the event page.
        $html = $this->panelPage('/organizer', $this->user(Role::ORGANIZER, $this->organizer()->id))->assertOk()->getContent();
        $this->assertStringContainsString('id="descriptionForm" class="card"', $html);
        $this->assertStringNotContainsString('id="descriptionForm" class="card inline"', $html);
        $posDetails = strpos($html, 'id="advancedSettings"');
        $posClose = $posDetails === false ? false : strpos($html, '</details>', $posDetails);
        $posForm = strpos($html, 'id="descriptionForm"');
        $this->assertTrue($posDetails !== false && $posClose !== false && $posForm !== false && $posClose < $posForm);

        // Brief H, H-F1b v2 (F1b-5): both description fields carry a "1,240 / 5,000" counter.
        $this->assertStringContainsString('id="createDescriptionCount"', $html);
        $this->assertStringContainsString('id="evDescriptionCount"', $html);
        $this->assertStringContainsString('bindDescriptionCounts()', $js);
        $this->assertStringContainsString('refreshDescriptionCounts()', $js);
    }
}
