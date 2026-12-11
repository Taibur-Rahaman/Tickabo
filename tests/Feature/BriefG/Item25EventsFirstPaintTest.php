<?php

namespace Tests\Feature\BriefG;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * Brief G item 25 (§N defect 5): the All Events table body was briefly EMPTY on first paint —
 * the heading rendered, then the rows only arrived after the panel script fetched /api/admin/events.
 * The first page is server-rendered into the mounted HTML (same query as AdminSalesController::events,
 * page 1, per_page 25, no filters), so the rows are visible the moment the panel mounts.
 * Every value comes from real rows built in the test; no demo data.
 */
class Item25EventsFirstPaintTest extends TestCase
{
    use BuildsTickabo;
    use RefreshDatabase;

    public function test_admin_dashboard_server_renders_first_events_page(): void
    {
        $org = $this->organizer('Alpha');
        [$eventA] = $this->publishedEvent($org, 100, 250000);
        $eventB = Event::create([
            'organizer_id' => $org->id, 'title' => 'Chittagong Night', 'venue' => 'GEC Circle', 'timezone' => 'Asia/Dhaka',
            'starts_at' => now()->addDays(20), 'ends_at' => now()->addDays(20)->addHours(4), 'status' => Event::STATUS_PUBLISHED,
        ]);

        $super = $this->user(Role::SUPER_ADMIN);
        $res = $this->actingAs($super, 'sanctum')->get('/admin');
        $res->assertOk();
        $html = $res->getContent();

        // Both first-page rows are in the initial server response — no empty flash.
        $this->assertStringContainsString($eventA->title, $html);
        $this->assertStringContainsString($eventA->public_code, $html);
        $this->assertStringContainsString($eventB->title, $html);
        $this->assertStringContainsString($eventB->public_code, $html);
        $this->assertStringContainsString('Alpha · ICCB', $html);
        $this->assertStringContainsString('Alpha · GEC Circle', $html);
        $this->assertStringContainsString('0 sold of 100', $html);
        $this->assertStringContainsString('Page 1 of 1 · 2 events · 2 published now', $html);
        $this->assertStringContainsString('/admin/events/'.$eventA->id.'/theme', $html);
        // The server rows sit inside the events table body the script later replaces.
        $this->assertStringContainsString('<tbody id="eventsBody">', $html);
    }

    public function test_admin_role_with_events_grant_sees_server_rendered_rows(): void
    {
        // The gate is the API's, not super-admin-only: an Admin with the platform-wide events.search grant
        // gets the same server-rendered first page.
        $org = $this->organizer('Alpha');
        [$event] = $this->publishedEvent($org, 100, 250000);

        $admin = $this->user(Role::ADMIN, null, ['events.search']);
        $res = $this->actingAs($admin, 'sanctum')->get('/admin');
        $res->assertOk();
        $html = $res->getContent();

        $this->assertStringContainsString($event->title, $html);
        $this->assertStringContainsString($event->public_code, $html);
        $this->assertStringContainsString('Alpha · ICCB', $html);
        $this->assertStringContainsString('0 sold of 100', $html);
    }

    public function test_admin_with_grant_and_no_events_sees_honest_empty_state(): void
    {
        // Granted admin, zero events: an honest "No events match." row — never an empty body.
        $super = $this->user(Role::SUPER_ADMIN);
        $res = $this->actingAs($super, 'sanctum')->get('/admin');
        $res->assertOk();
        $html = $res->getContent();

        $this->assertStringContainsString('<tr><td colspan="7" class="muted">No events match.</td></tr>', $html);
    }

    public function test_anonymous_shell_has_no_event_rows(): void
    {
        $org = $this->organizer('Alpha');
        [$event] = $this->publishedEvent($org, 100, 250000);

        $res = $this->get('/admin');
        $res->assertOk();
        $html = $res->getContent();

        $this->assertStringNotContainsString($event->title, $html);
        $this->assertStringNotContainsString($event->public_code, $html);
        // The anonymous shell carries no dashboard at all — not even the events table.
        $this->assertStringNotContainsString('id="eventsBody"', $html);
    }

    public function test_account_without_events_grant_has_no_event_rows(): void
    {
        $org = $this->organizer('Alpha');
        [$event] = $this->publishedEvent($org, 100, 250000);

        $customer = $this->user(Role::CUSTOMER);
        $res = $this->actingAs($customer, 'sanctum')->get('/admin');
        $res->assertOk();
        $html = $res->getContent();

        $this->assertStringNotContainsString($event->title, $html);
        $this->assertStringNotContainsString($event->public_code, $html);
        // Skeleton rows stand in for a signed-in account without the events grant.
        $this->assertStringContainsString('skel-row', $html);
    }
}
