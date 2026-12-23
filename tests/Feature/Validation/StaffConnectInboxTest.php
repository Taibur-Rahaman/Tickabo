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
 * addressed to one of their events, from someone who worked for them, found with the SC- code, or — Brief H
 * H-D1, which decided DECISION-1 — a first-timer's request from plain /scanner with no event named, listed as
 * an unaddressed request the organizer answers by picking one of their own events + a gate. Answering
 * (approve/decline) is NOT part of this inbox: it still lives in the event's Staff tab endpoints, which the
 * inbox calls with the picked event.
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

        // Another organizer's request is not in this inbox — but a first-timer stranger's unaddressed request
        // IS (Brief H H-D1: plain /scanner, no event named, is listed for every organizer until answered).
        $otherOrg = $this->organizer('Other Org');
        [$otherEvent] = $this->publishedEvent($otherOrg);
        $otherId = $this->ask($this->user(Role::CUSTOMER), $this->phone(), ['event_id' => $otherEvent->id])->assertCreated()->json('data.id');
        $strangerId = $this->ask($this->user(Role::CUSTOMER), $this->phone())->assertCreated()->json('data.id');

        $res = $this->inbox()->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.code_found', null);
        $this->assertEqualsCanonicalizing([$id1, $id2, $strangerId], array_column($res->json('data'), 'id'));
        $byId = collect($res->json('data'))->keyBy('id');
        $this->assertSame($this->event->public_code, $byId[$id1]['requested_event']['code']);
        $this->assertSame($this->event2->public_code, $byId[$id2]['requested_event']['code']);
        $this->assertSame('Gate phone 1', $byId[$id1]['device_name']);
        $this->assertSame('pending', $byId[$id1]['status']);
        $this->assertArrayNotHasKey('public_key', $byId[$id1]);
        $this->assertSame(null, $byId[$strangerId]['requested_event'], 'unaddressed: no event yet');

        // A rival organizer's inbox holds their own request plus the same unaddressed stranger — not ours.
        $rival = $this->user(Role::ORGANIZER, $otherOrg->id);
        $this->assertEqualsCanonicalizing([$otherId, $strangerId], array_column($this->inbox($rival)->assertOk()->assertJsonCount(2, 'data')->json('data'), 'id'));
    }

    /**
     * Brief H H-D1 (the task's own test): a first-timer's connect request created from plain /scanner — no
     * event_id, no prior work, no code shown — appears in the organizer's inbox AND in the admin list, and the
     * organizer can approve it for one of their own events (no code needed); the phone then connects.
     */
    public function test_a_first_timer_from_plain_scanner_appears_in_the_organizer_inbox_and_the_admin_list_and_can_be_approved(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $id = $this->ask($person, $phone)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertNull(StaffConnectRequest::query()->findOrFail($id)->requested_event_id);

        // Organizer inbox: listed as an unaddressed request; admin list: listed too. Same record both sides.
        $this->inbox()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.requested_event', null)->assertJsonPath('data.0.event', null)
            ->assertJsonPath('data.0.status', 'pending');
        $admin = $this->user(Role::ADMIN, null, ['staff.manage']);
        $this->as($admin)->getJson('/api/admin/staff-connect-requests')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id);

        // The organizer claims it for their own event + gate, with no code — the inbox approve endpoint.
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/approve", ['gate_id' => $this->gate->id])
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.event.id', $this->event->id)
            ->assertJsonPath('data.gate.id', $this->gate->id);

        // Once approved for an event it belongs to that event's organizer: still in their inbox, as approved.
        $this->inbox()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.status', 'approved')->assertJsonPath('data.0.event.code', $this->event->public_code);

        // The phone finishes; the inbox empties and the staff member can scan at that gate.
        $proof = base64_encode(sodium_crypto_sign_detached("tickabo-staff-connect:v1\n{$id}\n{$person->id}", base64_decode($phone['sk'])));
        $this->as($person)->postJson('/api/scanner/connect-requests/current/complete', ['public_key' => $phone['pk'], 'proof' => $proof])->assertCreated();
        $this->inbox()->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(StaffConnectRequest::STATUS_CONNECTED, StaffConnectRequest::query()->findOrFail($id)->status);
    }

    /**
     * Brief H H-D1 v2 (guard 1): an organizer declining an unaddressed request declines only for their own
     * scope — the request stays pending, stays visible to every other organizer, and the other organizer
     * can still approve it for their own event.
     */
    public function test_a_decline_by_one_organizer_hides_the_request_only_for_that_organizer(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $id = $this->ask($person, $this->phone())->assertCreated()->json('data.id');

        $otherOrg = $this->organizer('Other Org');
        [$otherEvent, $otherGate] = $this->publishedEvent($otherOrg);
        $rival = $this->user(Role::ORGANIZER, $otherOrg->id);

        // Both organizers see the unaddressed request.
        $this->inbox()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->inbox($rival)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);

        // The host declines it from their own event's Staff tab.
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/decline", ['reason' => 'Not needed'])->assertOk();

        // Gone for the host — still pending in the database, still listed for the rival.
        $this->assertSame(StaffConnectRequest::STATUS_PENDING, StaffConnectRequest::query()->findOrFail($id)->status);
        $this->inbox()->assertOk()->assertJsonCount(0, 'data');
        $this->inbox($rival)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);

        // The rival can still claim it for their own event + gate.
        $this->as($rival)->postJson("/api/organizer/events/{$otherEvent->id}/connect-requests/{$id}/approve", ['gate_id' => $otherGate->id])
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.event.id', $otherEvent->id);
    }

    /**
     * Brief H H-D1 v2 (guard 1): declining a request addressed to the organizer's own event still closes
     * the shared record — the per-organizer decline is only for unaddressed requests.
     */
    public function test_declining_an_addressed_request_still_closes_it_for_everyone(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $id = $this->ask($person, $this->phone(), ['event_id' => $this->event->id])->assertCreated()->json('data.id');
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/decline", ['reason' => 'No need'])->assertOk()
            ->assertJsonPath('data.status', 'declined');
        $this->assertSame(StaffConnectRequest::STATUS_DECLINED, StaffConnectRequest::query()->findOrFail($id)->status);
        $this->inbox()->assertOk()->assertJsonCount(0, 'data');
    }

    /**
     * Brief H H-D1 v2 (guard 2): an unaddressed request shows the organizer the applicant's name and a
     * masked email and no device detail; the admin list still shows the full email and device.
     */
    public function test_an_unaddressed_request_shows_a_masked_email_and_no_device_to_organizers(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $id = $this->ask($person, $this->phone(), ['device_name' => 'Gate phone'])->assertCreated()->json('data.id');

        $row = $this->inbox()->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame($id, $row['id']);
        $this->assertSame($person->name, $row['user']['name']);
        $this->assertSame(mb_substr($person->email, 0, 1).'***@'.substr(strrchr($person->email, '@'), 1), $row['user']['email']);
        $this->assertNull($row['device_name']);
        $this->assertFalse($row['has_device_key']);

        // The admin list is untouched: full email, full device.
        $admin = $this->user(Role::ADMIN, null, ['staff.manage']);
        $adminRow = $this->as($admin)->getJson('/api/admin/staff-connect-requests')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame($person->email, $adminRow['user']['email']);
        $this->assertSame('Gate phone', $adminRow['device_name']);
        $this->assertTrue($adminRow['has_device_key']);
    }

    /**
     * Brief H H-D1 v2 (guard 2): once approved, the approving organizer sees the full email and device —
     * in the approve response and in the inbox row.
     */
    public function test_full_details_are_revealed_to_the_organizer_who_approves(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $id = $this->ask($person, $this->phone(), ['device_name' => 'Gate phone'])->assertCreated()->json('data.id');

        // Before approval: masked.
        $this->inbox()->assertOk()->assertJsonPath('data.0.user.email', mb_substr($person->email, 0, 1).'***@'.substr(strrchr($person->email, '@'), 1));

        // Approve for the host's own event + gate: the approve response already shows the full details.
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/approve", ['gate_id' => $this->gate->id])
            ->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.user.email', $person->email)->assertJsonPath('data.device_name', 'Gate phone');

        // And the inbox row, now approved, shows them too.
        $this->inbox()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.user.email', $person->email)
            ->assertJsonPath('data.0.device_name', 'Gate phone')->assertJsonPath('data.0.has_device_key', true);
    }

    /**
     * Brief H H-D1 v2 (guard 1): first approval still wins — once one organizer has approved an
     * unaddressed request, no other organizer can approve it, and a second approve is refused.
     */
    public function test_first_approval_wins_for_an_unaddressed_request(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $id = $this->ask($person, $this->phone())->assertCreated()->json('data.id');

        $otherOrg = $this->organizer('Other Org');
        [$otherEvent, $otherGate] = $this->publishedEvent($otherOrg);
        $rival = $this->user(Role::ORGANIZER, $otherOrg->id);

        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/approve", ['gate_id' => $this->gate->id])->assertOk();

        // The rival can no longer see it, so their approve answers 404 — exactly like a request that does not exist.
        $this->inbox($rival)->assertOk()->assertJsonCount(0, 'data');
        $this->as($rival)->postJson("/api/organizer/events/{$otherEvent->id}/connect-requests/{$id}/approve", ['gate_id' => $otherGate->id])->assertNotFound();

        // The approving organizer cannot approve it a second time either.
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/approve", ['gate_id' => $this->gate->id])
            ->assertStatus(422);
    }

    public function test_a_known_persons_request_without_an_event_is_listed_with_no_event_yet(): void
    {
        $known = $this->user(Role::STAFF);
        $this->assign($known, $this->event, $this->gate, $this->device()['device'])->forceFill(['status' => 'revoked'])->save(); // an old, ended shift is enough
        $id = $this->ask($known, $this->phone())->assertCreated()->json('data.id');

        $this->inbox()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.requested_event', null)->assertJsonPath('data.0.event', null);
    }

    public function test_code_lookup_still_finds_a_stranger_who_is_already_listed_without_a_code(): void
    {
        $stranger = $this->user(Role::CUSTOMER);
        $asked = $this->ask($stranger, $this->phone())->assertCreated()->json('data');

        // Brief H H-D1: the unaddressed stranger is listed without any code; the code only confirms the match.
        $this->inbox()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.code_found', null)
            ->assertJsonPath('data.0.id', $asked['id'])->assertJsonPath('data.0.requested_event', null);
        $this->inbox(null, '?code=SC-AAAAAA')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.code_found', false);
        $this->inbox(null, '?code=nonsense')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.code_found', false);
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
        $this->assertContains('throttle:organizer-connect-read', $routes['organizer.connect-requests.inbox']->gatherMiddleware());
        $this->assertSame('GET', $routes['organizer.connect-requests.inbox']->methods()[0] ?? null);
        $this->assertSame('api/organizer/connect-requests', $routes['organizer.connect-requests.inbox']->uri());
    }
}
