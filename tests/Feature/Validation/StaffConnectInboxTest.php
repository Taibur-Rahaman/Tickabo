<?php

namespace Tests\Feature\Validation;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\StaffConnectRequest;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Phase 4 (D-O10): the organizer dashboard's Staff Connection Requests inbox.
 *
 * GET /api/organizer/connect-requests — read-only. The same StaffConnectRequest rows as the per-event Staff tab
 * and the admin list, across ALL of the organizer's own events, under the same visibility rule (OD-047):
 * addressed to one of their events, from someone who worked for them, or found with the SC- code. DECISION-1
 * is still undecided, so a first-timer from plain /scanner — no event, no prior work, no code — stays invisible
 * here; only the admin list sees them. Answering (approve/decline) is NOT part of this inbox: it still lives
 * in the event's Staff tab.
 */
class StaffConnectInboxTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private Event $event;

    private Event $event2;

    private Gate $gate;

    private Gate $gate2;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, $this->gate] = $this->publishedEvent($org);
        [$this->event2, $this->gate2] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();
        app(AccessControl::class)->forget($u); // its memo is per request; one test shares one app instance

        return $this->actingAs($u, 'sanctum');
    }

    /** A phone: its own keypair, generated locally. */
    private function phone(): array
    {
        $kp = sodium_crypto_sign_keypair();

        return ['pk' => base64_encode(sodium_crypto_sign_publickey($kp)), 'sk' => base64_encode(sodium_crypto_sign_secretkey($kp))];
    }

    private function ask(User $who, ?array $phone, array $extra = [])
    {
        return $this->as($who)->postJson('/api/scanner/connect-requests', ($phone ? ['public_key' => $phone['pk']] : []) + $extra);
    }

    private function inbox(?User $who = null, string $query = '')
    {
        return $this->as($who ?? $this->host)->getJson('/api/organizer/connect-requests'.$query);
    }

    public function test_inbox_lists_requests_across_the_organizers_own_events_and_no_one_elses(): void
    {
        $first = $this->user(Role::CUSTOMER);
        $second = $this->user(Role::CUSTOMER);
        $id1 = $this->ask($first, $this->phone(), ['event_id' => $this->event->id, 'device_name' => 'Gate phone 1'])->assertCreated()->json('data.id');
        $id2 = $this->ask($second, $this->phone(), ['event_id' => $this->event2->id, 'device_name' => 'Gate phone 2'])->assertCreated()->json('data.id');

        // Another organizer's request, and a first-timer stranger's, are not in this inbox (DECISION-1).
        $otherOrg = $this->organizer('Other Org');
        [$otherEvent] = $this->publishedEvent($otherOrg);
        $this->ask($this->user(Role::CUSTOMER), $this->phone(), ['event_id' => $otherEvent->id])->assertCreated();
        $this->ask($this->user(Role::CUSTOMER), $this->phone())->assertCreated();

        $res = $this->inbox()->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.code_found', null);
        $this->assertEqualsCanonicalizing([$id1, $id2], array_column($res->json('data'), 'id'));
        $byId = collect($res->json('data'))->keyBy('id');
        $this->assertSame($this->event->public_code, $byId[$id1]['requested_event']['code']);
        $this->assertSame($this->event2->public_code, $byId[$id2]['requested_event']['code']);
        $this->assertSame('Gate phone 1', $byId[$id1]['device_name']);
        $this->assertSame('pending', $byId[$id1]['status']);
        $this->assertArrayNotHasKey('public_key', $byId[$id1]);

        // A rival organizer's inbox holds only their own request.
        $rival = $this->user(Role::ORGANIZER, $otherOrg->id);
        $this->inbox($rival)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.requested_event.code', $otherEvent->public_code);
    }

    public function test_a_known_persons_request_without_an_event_is_listed_with_no_event_yet(): void
    {
        $known = $this->user(Role::STAFF);
        $this->assign($known, $this->event, $this->gate, $this->device()['device'])->forceFill(['status' => 'revoked'])->save(); // an old, ended shift is enough
        $id = $this->ask($known, $this->phone())->assertCreated()->json('data.id');

        $this->inbox()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.requested_event', null)->assertJsonPath('data.0.event', null);
    }

    public function test_code_lookup_finds_a_stranger_across_events_and_wrong_codes_find_nothing(): void
    {
        $stranger = $this->user(Role::CUSTOMER);
        $asked = $this->ask($stranger, $this->phone())->assertCreated()->json('data');

        $this->inbox()->assertOk()->assertJsonCount(0, 'data');
        $this->inbox(null, '?code=SC-AAAAAA')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.code_found', false);
        $this->inbox(null, '?code=nonsense')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.code_found', false);
        // Typed the way people type: lower case, without the prefix, with spaces.
        $typed = strtolower(substr($asked['code'], 3, 3).' '.substr($asked['code'], 6));
        $this->inbox(null, '?code='.urlencode($typed))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $asked['id'])->assertJsonPath('meta.code_found', true);
    }

    public function test_an_approved_request_stays_listed_until_the_phone_finishes(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $id = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/approve", ['gate_id' => $this->gate->id])->assertOk();

        $this->inbox()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.status', 'approved')->assertJsonPath('data.0.event.code', $this->event->public_code)
            ->assertJsonPath('data.0.gate.name', 'Gate A');

        $proof = base64_encode(sodium_crypto_sign_detached("tickabo-staff-connect:v1\n{$id}\n{$person->id}", base64_decode($phone['sk'])));
        $this->as($person)->postJson('/api/scanner/connect-requests/current/complete', ['public_key' => $phone['pk'], 'proof' => $proof])->assertCreated();
        $this->inbox()->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(StaffConnectRequest::STATUS_CONNECTED, StaffConnectRequest::query()->findOrFail($id)->status);
    }

    public function test_a_request_nobody_answers_expires_out_of_the_inbox(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $this->ask($person, $this->phone(), ['event_id' => $this->event->id])->assertCreated();
        $this->inbox()->assertOk()->assertJsonCount(1, 'data');

        $this->travel(25)->hours();
        $this->inbox()->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_inbox_refuses_everyone_who_is_not_an_organizer_of_these_events(): void
    {
        $this->getJson('/api/organizer/connect-requests')->assertUnauthorized();
        foreach (['staff' => $this->user(Role::STAFF), 'customer' => $this->user(Role::CUSTOMER)] as $who => $user) {
            $this->inbox($user)->assertForbidden($who);
        }
        // An admin without the organizer grant is refused too; the admin list is their surface, not this inbox.
        $this->inbox($this->user(Role::ADMIN, null, ['orders.view']))->assertForbidden();
        $this->assertSame(3, \App\Modules\Audit\Models\AuditLog::query()->where('action', 'organizer.access_denied')
            ->where('metadata->action', 'staff.connect.inbox')->where('result', 'denied')->count());
    }

    public function test_the_inbox_route_is_rate_limited_like_the_per_event_list(): void
    {
        $routes = collect(Route::getRoutes()->getRoutesByName());
        $this->assertContains('throttle:60,1', $routes['organizer.connect-requests.inbox']->gatherMiddleware());
        $this->assertSame('GET', $routes['organizer.connect-requests.inbox']->methods()[0] ?? null);
        $this->assertSame('api/organizer/connect-requests', $routes['organizer.connect-requests.inbox']->uri());
    }
}
