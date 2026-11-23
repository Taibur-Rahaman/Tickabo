<?php

namespace Tests\Feature\Events;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\TicketType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Organizer A against every Task 3 endpoint of Organizer B's event: 403, audited, nothing changed. */
class OrganizerScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_organizer_a_gets_403_on_every_task3_endpoint_of_organizer_b(): void
    {
        $orgA = $this->organizer('A');
        $orgB = $this->organizer('B');
        [$event, $gate, $type] = $this->publishedEvent($orgB);
        $a = $this->user(Role::ORGANIZER, $orgA->id);
        $e = "/api/organizer/events/{$event->id}";

        $calls = [
            ['patchJson', $e, ['title' => 'Hijacked']],
            ['postJson', "{$e}/publish", []],
            ['postJson', "{$e}/unpublish", []],
            ['postJson', "{$e}/cancel", []],
            ['getJson', "{$e}/ticket-types", []],
            ['patchJson', "{$e}/ticket-types/{$type->id}", ['total_quantity' => 1]],
            ['postJson', "{$e}/ticket-types/{$type->id}/deactivate", []],
            ['getJson', "{$e}/inventory", []],
            ['getJson', "{$e}/gates", []],
            ['postJson', "{$e}/gates", ['name' => 'Back door']],
            ['patchJson', "{$e}/gates/{$gate->id}", ['name' => 'Renamed']],
            ['postJson', "{$e}/gates/{$gate->id}/deactivate", []],
            ['deleteJson', "{$e}/gates/{$gate->id}", []],
        ];
        foreach ($calls as [$method, $url, $body]) {
            $this->actingAs($a, 'sanctum')->{$method}($url, $body)->assertForbidden();
        }

        $this->assertSame(count($calls), AuditLog::query()->where('action', 'organizer.access_denied')->where('actor_user_id', $a->id)->where('resource_id', $event->id)->count());
        $event->refresh();
        $this->assertSame('Dhaka Live', $event->title);
        $this->assertSame('published', $event->status);
        $this->assertSame(100, $type->fresh()->total_quantity);
        $this->assertSame(TicketType::STATUS_ON_SALE, $type->fresh()->status);
        $this->assertSame('Gate A', $gate->fresh()->name);
        $this->assertSame(Gate::STATUS_ACTIVE, $gate->fresh()->status);
        $this->assertSame(2, Gate::query()->where('event_id', $event->id)->count());
    }

    public function test_customers_staff_and_unscoped_admins_are_denied_and_owner_and_super_admin_allowed(): void
    {
        $org = $this->organizer();
        [$event] = $this->publishedEvent($org);
        $url = "/api/organizer/events/{$event->id}/inventory";

        foreach ([$this->user(Role::CUSTOMER), $this->user(Role::STAFF), $this->user(Role::ADMIN)] as $u) {
            $this->actingAs($u, 'sanctum')->getJson($url)->assertForbidden();
        }
        $this->actingAs($this->user(Role::ORGANIZER, $org->id), 'sanctum')->getJson($url)->assertOk();
        $this->actingAs($this->user(Role::SUPER_ADMIN), 'sanctum')->getJson($url)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_ticket_type_or_gate_id_from_another_event_is_404_even_for_the_owner(): void
    {
        $org = $this->organizer();
        [$event1] = $this->publishedEvent($org);
        [, $gate2, $type2] = $this->publishedEvent($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);

        $this->actingAs($owner, 'sanctum')->patchJson("/api/organizer/events/{$event1->id}/ticket-types/{$type2->id}", ['max_per_order' => 2])->assertNotFound();
        $this->actingAs($owner, 'sanctum')->patchJson("/api/organizer/events/{$event1->id}/gates/{$gate2->id}", ['name' => 'X gate'])->assertNotFound();
    }
}
