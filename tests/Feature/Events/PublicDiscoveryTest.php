<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function event(string $title, string $status, string $startsIn, ?string $venue = 'ICCB'): Event
    {
        $org = $this->organizer();

        return Event::create([
            'organizer_id' => $org->id, 'title' => $title, 'venue' => $venue, 'status' => $status,
            'starts_at' => now()->add($startsIn), 'ends_at' => now()->add($startsIn)->addHours(4),
        ]);
    }

    public function test_only_published_upcoming_events_in_start_order(): void
    {
        $later = $this->event('Later Show', Event::STATUS_PUBLISHED, '20 days');
        $soon = $this->event('Soon Show', Event::STATUS_PUBLISHED, '2 days');
        $mid = $this->event('Mid Show', Event::STATUS_PUBLISHED, '10 days');
        $this->event('Draft Show', Event::STATUS_DRAFT, '3 days');
        $this->event('Cancelled Show', Event::STATUS_CANCELLED, '4 days');
        $this->event('Past Show', Event::STATUS_PUBLISHED, '-2 days');

        $res = $this->getJson('/api/events')->assertOk();
        $this->assertSame([$soon->public_code, $mid->public_code, $later->public_code], array_column($res->json('data'), 'public_code'));
        foreach (['Draft Show', 'Cancelled Show', 'Past Show'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $res->getContent());
        }
        // No internal ids or organizer data in the public list.
        $this->assertStringNotContainsString($soon->id, $res->getContent());
        $this->assertStringNotContainsString($soon->organizer_id, $res->getContent());
    }

    public function test_pagination_search_and_date_filters(): void
    {
        foreach (range(1, 5) as $i) {
            $this->event("Concert {$i}", Event::STATUS_PUBLISHED, "{$i} days", $i === 3 ? 'Bashundhara Arena' : 'ICCB');
        }
        $this->event('Hidden Concert', Event::STATUS_DRAFT, '1 day', 'Bashundhara Arena');

        $p1 = $this->getJson('/api/events?per_page=2')->assertOk()->assertJsonPath('meta.total', 5)->assertJsonPath('meta.last_page', 3);
        $this->assertSame(['Concert 1', 'Concert 2'], array_column($p1->json('data'), 'title'));
        $this->assertSame(['Concert 3', 'Concert 4'], array_column($this->getJson('/api/events?per_page=2&page=2')->json('data'), 'title'));

        $this->assertSame(['Concert 3'], array_column($this->getJson('/api/events?q=bashundhara')->json('data'), 'title')); // venue search, draft excluded
        $this->assertSame(['Concert 5'], array_column($this->getJson('/api/events?q=Concert%205')->json('data'), 'title'));
        $this->assertSame([], $this->getJson('/api/events?q=%25')->json('data')); // LIKE wildcard is literal

        $from = now()->addDays(2)->subHour()->toIso8601ZuluString();
        $to = now()->addDays(4)->toDateString();
        $this->assertSame(['Concert 2', 'Concert 3', 'Concert 4'], array_column($this->getJson("/api/events?from={$from}&to={$to}")->json('data'), 'title'));
    }

    public function test_public_ticket_types_only_for_published_events_and_only_active_types(): void
    {
        [$event, , $type] = $this->publishedEvent(capacity: 10);
        $inactive = TicketType::create(['event_id' => $event->id, 'name' => 'Old VIP', 'price_minor' => 100000, 'total_quantity' => 5, 'status' => TicketType::STATUS_INACTIVE]);
        $this->order($this->user('customer'), $type, 3);

        $res = $this->getJson("/api/events/{$event->public_code}/ticket-types")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $type->id)->assertJsonPath('data.0.available', 7)->assertJsonPath('data.0.price_minor', 50000);
        foreach (['reserved_quantity', 'sold_quantity', 'total_quantity'] as $secret) {
            $this->assertArrayNotHasKey($secret, $res->json('data.0'));
        }
        $this->assertStringNotContainsString($inactive->id, $res->getContent());
        $this->getJson("/api/events/{$event->public_code}")->assertOk()->assertJsonCount(1, 'data.ticket_types'); // Task 1 view agrees

        $event->forceFill(['status' => Event::STATUS_DRAFT])->save();
        $this->getJson("/api/events/{$event->public_code}/ticket-types")->assertNotFound();
        $this->getJson('/api/events/EV-NOPE/ticket-types')->assertNotFound();
    }
}
