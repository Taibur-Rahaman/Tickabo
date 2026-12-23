<?php

namespace Tests\Feature\Validation;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\StaffAssignment;
use App\Modules\Events\Models\StaffConnectRequest;
use App\Modules\Events\Services\StaffConnectService;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * OD-047: "connect me as staff" from the scanner app. A person asks, an organizer (own event) or an admin answers
 * with an event + gate, and only the phone that asked can finish the setup.
 */
class StaffConnectRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private Event $event;

    private Gate $gate;

    private Gate $gate2;

    private string $credential;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, $this->gate, $type, $this->gate2] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        [, $this->credential] = $this->paidTicket($type);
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

        return ['pk' => base64_encode(sodium_crypto_sign_publickey($kp)), 'sk' => sodium_crypto_sign_secretkey($kp)];
    }

    private function ask(User $who, ?array $phone, array $extra = [])
    {
        return $this->as($who)->postJson('/api/scanner/connect-requests', ($phone ? ['public_key' => $phone['pk']] : []) + $extra);
    }

    /** What the app signs: three lines, no trailing newline. Built literally here, like the PWA does. */
    private function proof(string $requestId, User $who, array $phone): string
    {
        return base64_encode(sodium_crypto_sign_detached("tickabo-staff-connect:v1\n".$requestId."\n".$who->id, $phone['sk']));
    }

    private function finish(User $who, array $phone, string $requestId, array $headers = [])
    {
        return $this->as($who)->postJson('/api/scanner/connect-requests/current/complete',
            ['public_key' => $phone['pk'], 'proof' => $this->proof($requestId, $who, $phone)], $headers);
    }

    private function approve(string $requestId, ?Gate $gate = null, array $extra = [])
    {
        return $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$requestId}/approve",
            ['gate_id' => ($gate ?? $this->gate)->id] + $extra);
    }

    private function listed(?User $who = null, ?Event $event = null, string $query = '')
    {
        return $this->as($who ?? $this->host)->getJson('/api/organizer/events/'.($event ?? $this->event)->id.'/connect-requests'.$query);
    }

    private function audits(string $action): int
    {
        return AuditLog::query()->where('action', $action)->count();
    }

    // ------------------------------------------------------------------ asking

    public function test_asking_opens_one_request_and_grants_nothing(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();

        $res = $this->ask($person, $phone, ['device_name' => 'Rahim phone'])->assertCreated()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.has_device_key', true)
            ->assertJsonPath('data.event', null)->assertJsonPath('data.gate', null);
        $this->assertMatchesRegularExpression('/^SC-[A-HJKMNP-Z2-9]{6}$/', $res->json('data.code'));
        $this->assertSame(['id', 'code', 'status', 'has_device_key', 'event', 'gate', 'created_at', 'expires_at'], array_keys($res->json('data')), 'the phone gets no key, token or other people back');

        // Tapping again returns the same request; it does not open a second one.
        $this->ask($person, $phone)->assertOk()->assertJsonPath('data.id', $res->json('data.id'));
        $this->assertSame(1, StaffConnectRequest::query()->count());
        $this->assertSame(1, $this->audits('staff.connect_requested'));
        $this->as($person)->getJson('/api/scanner/connect-requests/current')->assertOk()->assertJsonPath('data.id', $res->json('data.id'));

        // Asking grants nothing at all.
        $this->assertFalse(UserRoleAssignment::query()->where('user_id', $person->id)->where('role_id', Role::idFor(Role::STAFF))->exists());
        $this->assertSame(0, StaffAssignment::query()->where('user_id', $person->id)->count());
        $this->assertSame(0, Device::query()->where('name', 'Rahim phone')->count());
        $this->as($person)->getJson('/api/scanner/assignments')->assertOk()->assertExactJson(['data' => []]);

        // The stored key is the phone's PUBLIC key; nothing else of the phone is kept.
        $row = StaffConnectRequest::query()->firstOrFail();
        $this->assertSame($phone['pk'], $row->public_key);
        $this->assertSame($person->id, $row->open_user_id);
    }

    public function test_asking_needs_a_sign_in_and_a_real_public_key(): void
    {
        $this->postJson('/api/scanner/connect-requests', [])->assertUnauthorized();
        $this->getJson('/api/scanner/connect-requests/current')->assertUnauthorized();
        $this->postJson('/api/scanner/connect-requests/current/complete', [])->assertUnauthorized();
        $this->deleteJson('/api/scanner/connect-requests/current')->assertUnauthorized();

        $person = $this->user(Role::CUSTOMER);
        $this->as($person)->postJson('/api/scanner/connect-requests', ['public_key' => 'not-a-key'])->assertUnprocessable()->assertJsonValidationErrors('public_key');
        $this->as($person)->postJson('/api/scanner/connect-requests', ['public_key' => base64_encode(random_bytes(31))])->assertUnprocessable();
        $this->assertSame(0, StaffConnectRequest::query()->count());

        // A browser without Ed25519 sends no key; it can still ask. A hint that is not an open event is ignored, not an error.
        $this->as($person)->postJson('/api/scanner/connect-requests', ['event_id' => 'whatever'])->assertCreated()->assertJsonPath('data.has_device_key', false);
        $this->as($person)->getJson('/api/scanner/connect-requests/current')->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertNull(StaffConnectRequest::query()->firstOrFail()->requested_event_id);

        // Someone who never asked has no request.
        $this->as($this->user(Role::CUSTOMER))->getJson('/api/scanner/connect-requests/current')->assertOk()->assertExactJson(['data' => null]);
    }

    // ------------------------------------------------------------------ who sees a request

    public function test_a_request_sent_from_the_events_staff_link_is_listed_for_that_organizer_only(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $id = $this->ask($person, $this->phone(), ['event_id' => $this->event->id, 'device_name' => 'Gate phone 1'])->assertCreated()->json('data.id');

        $res = $this->listed()->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.user.name', $person->name)->assertJsonPath('data.0.user.email', $person->email)
            ->assertJsonPath('data.0.device_name', 'Gate phone 1')->assertJsonPath('data.0.has_device_key', true)
            ->assertJsonPath('data.0.requested_event.code', $this->event->public_code)
            ->assertJsonPath('meta.code_found', null);
        $this->assertStringEndsWith('/scanner?event='.$this->event->id, $res->json('meta.staff_link'));
        $this->assertArrayNotHasKey('public_key', $res->json('data.0'));

        // Another organizer does not see it on their own event, and cannot answer it even with its id.
        $otherOrg = $this->organizer('Other Org');
        [$otherEvent, $otherGate] = $this->publishedEvent($otherOrg);
        $rival = $this->user(Role::ORGANIZER, $otherOrg->id);
        $this->listed($rival, $otherEvent)->assertOk()->assertExactJson(['data' => [], 'meta' => ['code_found' => null, 'staff_link' => $this->app['config']['app.url'].'/scanner?event='.$otherEvent->id]]);
        $this->as($rival)->postJson("/api/organizer/events/{$otherEvent->id}/connect-requests/{$id}/approve", ['gate_id' => $otherGate->id])->assertNotFound();
        $this->as($rival)->postJson("/api/organizer/events/{$otherEvent->id}/connect-requests/{$id}/decline", [])->assertNotFound();
        // ...and is refused outright on an event that is not theirs (403 + audit, the usual organizer rule).
        $this->listed($rival)->assertForbidden();
        $this->as($rival)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/approve", ['gate_id' => $this->gate->id])->assertForbidden();
        $this->assertSame(2, AuditLog::query()->where('action', 'organizer.access_denied')->where('result', 'denied')->count());
        $this->assertSame(StaffConnectRequest::STATUS_PENDING, StaffConnectRequest::query()->findOrFail($id)->status);
    }

    public function test_someone_who_worked_for_the_organizer_before_is_listed_without_a_link(): void
    {
        $known = $this->user(Role::STAFF);
        $this->assign($known, $this->event, $this->gate, $this->device()['device'])->forceFill(['status' => 'revoked'])->save(); // an old, ended shift is enough
        $stranger = $this->user(Role::CUSTOMER);

        $knownId = $this->ask($known, $this->phone())->assertCreated()->json('data.id');
        $strangerId = $this->ask($stranger, $this->phone())->assertCreated()->json('data.id');

        // Brief H H-D1: BOTH unaddressed requests are listed — the known person's, and the first-timer
        // stranger's (no event, no code). What still distinguishes them is the addressed case below.
        $this->listed()->assertOk()->assertJsonCount(2, 'data');
        $this->assertEqualsCanonicalizing([$knownId, $strangerId], array_column($this->listed()->json('data'), 'id'));
        $byId = collect($this->listed()->json('data'))->keyBy('id');
        $this->assertSame(null, $byId[$knownId]['requested_event']);

        // If that person asked for ANOTHER organizer's event, it is theirs to answer, not this organizer's.
        $otherOrg = $this->organizer('Other Org');
        [$otherEvent] = $this->publishedEvent($otherOrg);
        $this->as($known)->deleteJson('/api/scanner/connect-requests/current')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->ask($known, $this->phone(), ['event_id' => $otherEvent->id])->assertCreated();
        $this->listed()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $strangerId);
    }

    /**
     * Brief H H-D1 (DECISION-1 decided): a stranger's request from plain /scanner is listed for the organizer
     * WITHOUT the code — the code is no longer the only way in. The organizer approves it for their own event
     * (with or without the code; the code now only confirms the match), and the phone finishes the setup.
     */
    public function test_a_first_timer_from_plain_scanner_is_listed_without_a_code_and_can_be_approved(): void
    {
        $stranger = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $asked = $this->ask($stranger, $phone)->assertCreated()->json('data');

        $this->listed()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $asked['id'])
            ->assertJsonPath('data.0.requested_event', null);

        // The code still reads forgivingly and still confirms the match — but it is not required any more.
        $typed = strtolower(substr($asked['code'], 3, 3).' '.substr($asked['code'], 6));
        $this->listed(null, null, '?code='.urlencode($typed))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $asked['id'])->assertJsonPath('meta.code_found', true);
        $this->listed(null, null, '?code=SC-AAAAAA')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.code_found', false);

        // Approve with a wrong code, or with no code at all: the request is visible either way.
        $this->approve($asked['id'], null, ['code' => 'SC-AAAAAA'])->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.gate.name', 'Gate A')->assertJsonPath('data.decided_by', $this->host->name);

        // Once approved for this event it is listed there (waiting for the phone), no code needed.
        $this->listed()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'approved')->assertJsonPath('data.0.event.code', $this->event->public_code);
        $this->finish($stranger, $phone, $asked['id'])->assertCreated();
        $this->listed()->assertOk()->assertJsonCount(0, 'data');
    }

    /**
     * Brief H H-D1 v2 (guard 2): the per-event Staff tab masks an unaddressed request the same way the
     * inbox does — name + masked email, no device — while an addressed request shows the full details.
     */
    public function test_the_per_event_list_masks_an_unaddressed_request_but_not_an_addressed_one(): void
    {
        $stranger = $this->user(Role::CUSTOMER);
        $strangerId = $this->ask($stranger, $this->phone(), ['device_name' => 'Stranger phone'])->assertCreated()->json('data.id');
        $known = $this->user(Role::CUSTOMER);
        $knownId = $this->ask($known, $this->phone(), ['event_id' => $this->event->id, 'device_name' => 'Known phone'])->assertCreated()->json('data.id');

        $rows = $this->listed()->assertOk()->assertJsonCount(2, 'data')->json('data');
        $byId = collect($rows)->keyBy('id');
        $this->assertSame(mb_substr($stranger->email, 0, 1).'***@'.substr(strrchr($stranger->email, '@'), 1), $byId[$strangerId]['user']['email']);
        $this->assertSame($stranger->name, $byId[$strangerId]['user']['name']);
        $this->assertNull($byId[$strangerId]['device_name']);
        $this->assertFalse($byId[$strangerId]['has_device_key']);
        $this->assertSame($known->email, $byId[$knownId]['user']['email']);
        $this->assertSame('Known phone', $byId[$knownId]['device_name']);
        $this->assertTrue($byId[$knownId]['has_device_key']);
    }

    public function test_reference_codes_are_read_forgivingly_and_nothing_else_is_a_code(): void
    {
        $this->assertSame('SC-K7P3QX', StaffConnectService::normalizeCode('sc-k7p 3qx'));
        $this->assertSame('SC-K7P3QX', StaffConnectService::normalizeCode(' K7P-3QX '));
        $this->assertSame('SC-SCABCD', StaffConnectService::normalizeCode('SCABCD'), 'six characters are always the code itself');
        foreach ([null, '', 'K7P3Q', 'K7P3QXX1', 'SC-K7P3Q0', 'K7P3QI', "K7P3QX' OR 1=1"] as $bad) {
            $this->assertNull(StaffConnectService::normalizeCode($bad));
        }
    }

    // ------------------------------------------------------------------ approve, then the phone finishes

    public function test_approve_then_the_phone_sets_itself_up_and_can_scan_at_once(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $id = $this->ask($person, $phone, ['event_id' => $this->event->id, 'device_name' => 'Rahim phone'])->assertCreated()->json('data.id');

        $this->approve($id, $this->gate2)->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.event.id', $this->event->id)->assertJsonPath('data.gate.id', $this->gate2->id);
        // The approval alone grants nothing: no role, no device, no assignment yet.
        $this->assertFalse(UserRoleAssignment::query()->where('user_id', $person->id)->where('role_id', Role::idFor(Role::STAFF))->exists());
        $this->assertSame(0, StaffAssignment::query()->where('user_id', $person->id)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'staff.connect_approved')->where('actor_user_id', $this->host->id)->count());

        // The phone learns the answer by polling.
        $this->as($person)->getJson('/api/scanner/connect-requests/current')->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.event.title', 'Dhaka Live')->assertJsonPath('data.gate.name', 'Gate B');

        $this->assertSame(StaffConnectService::proofText($id, $person->id), "tickabo-staff-connect:v1\n{$id}\n{$person->id}", 'documented format == server format');
        $res = $this->finish($person, $phone, $id)->assertCreated()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.already_joined', false)
            ->assertJsonPath('data.event.id', $this->event->id)->assertJsonPath('data.gate.id', $this->gate2->id)
            ->assertJsonPath('data.device.status', 'approved')->assertJsonPath('data.device.name', 'Rahim phone');
        $this->assertNotEmpty($res->json('data.device_token'));
        $this->assertNotEmpty($res->json('data.snapshot.payload'));
        $this->assertSame($this->event->ends_at->toIso8601ZuluString(), $res->json('data.assignment_ends_at'));

        // What was granted, all at once: staff role, a device bound to this organizer with the phone's own key, one assignment.
        $this->assertTrue(UserRoleAssignment::query()->where('user_id', $person->id)->where('role_id', Role::idFor(Role::STAFF))->whereNull('revoked_at')->exists());
        $device = Device::query()->findOrFail($res->json('data.device.id'));
        $this->assertSame($this->event->organizer_id, $device->organizer_id);
        $this->assertSame($phone['pk'], $device->public_key);
        $this->assertSame($this->host->id, $device->approved_by);
        $this->assertSame(hash('sha256', $res->json('data.device_token')), $device->token_hash);
        $assignment = StaffAssignment::query()->findOrFail($res->json('data.assignment_id'));
        $this->assertSame([$person->id, $this->event->id, $this->gate2->id, $device->id, 'active', $this->host->id],
            [$assignment->user_id, $assignment->event_id, $assignment->gate_id, $assignment->device_id, $assignment->status, $assignment->assigned_by]);
        $this->assertNull($assignment->gate_code_id);

        $row = StaffConnectRequest::query()->findOrFail($id);
        $this->assertSame([StaffConnectRequest::STATUS_CONNECTED, null, $assignment->id, $device->id], [$row->status, $row->open_user_id, $row->assignment_id, $row->device_id]);

        // The app lists the assignment, and the very next scan at that gate is let in.
        $this->as($person)->getJson('/api/scanner/assignments')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.gate.name', 'Gate B');
        $dev = ['device' => $device, 'token' => $res->json('data.device_token'), 'sk' => $phone['sk']];
        $this->app['auth']->forgetGuards();
        $this->scan($person, $dev, $this->event, $this->gate2, $this->credential)->assertOk()->assertJsonPath('result', 'valid');
        // Only at the approved gate.
        $this->scan($person, $dev, $this->event, $this->gate, $this->credential)->assertForbidden()->assertJsonPath('reason', 'no_assignment_for_gate');

        // The audit trail says how each thing came about and who approved it. No token anywhere in it.
        foreach (['staff.role_granted', 'device.registered', 'device.approved', 'staff.assigned'] as $action) {
            $log = AuditLog::query()->where('action', $action)->where('actor_user_id', $person->id)->latest('id')->firstOrFail();
            $this->assertSame('connect_request', $log->metadata['via'], $action);
            $this->assertSame($id, $log->metadata['connect_request_id'], $action);
        }
        $this->assertSame($this->host->id, AuditLog::query()->where('action', 'staff.assigned')->firstOrFail()->metadata['approved_by']);
        $this->assertSame(1, $this->audits('staff.connect_completed'));
        $this->assertSame(1, AuditLog::query()->where('action', 'snapshot.issued')->where('metadata->via', 'connect_request')->count());
        $this->assertStringNotContainsString($res->json('data.device_token'), AuditLog::query()->get()->toJson());

        // A finished request is finished: it cannot be used a second time.
        $this->finish($person, $phone, $id)->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->assertSame(1, Device::query()->where('name', 'Rahim phone')->count());
    }

    public function test_a_server_without_a_snapshot_key_still_hands_the_phone_its_device(): void
    {
        // Online-only deployments have no signing key. The setup is saved before the ticket list is built, and the
        // device token exists nowhere else, so the answer must still be a success: without a ticket list.
        config(['tickabo.offline.snapshot_signing_secret_key' => null]);
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $id = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');
        $this->approve($id)->assertOk();

        $res = $this->finish($person, $phone, $id)->assertCreated()->assertJsonPath('data.snapshot', null)->assertJsonPath('data.event.status', 'published');
        $this->assertNotEmpty($res->json('data.device_token'));
        $this->assertSame(1, AuditLog::query()->where('action', 'snapshot.issue_failed')->where('result', 'failure')->count());
        $this->assertSame(StaffConnectRequest::STATUS_CONNECTED, StaffConnectRequest::query()->findOrFail($id)->status);

        // The phone scans online straight away.
        $dev = ['device' => Device::findOrFail($res->json('data.device.id')), 'token' => $res->json('data.device_token'), 'sk' => $phone['sk']];
        $this->app['auth']->forgetGuards();
        $this->scan($person, $dev, $this->event, $this->gate, $this->credential)->assertOk()->assertJsonPath('result', 'valid');
    }

    public function test_only_the_phone_that_asked_can_finish(): void
    {
        config(['tickabo.staff_connect.request_per_user_per_minute' => 100]); // this test tries many times within one minute
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $other = $this->phone();
        $id = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');
        $this->approve($id)->assertOk();

        // Another phone signed in to the same account: its own key and its own valid signature are not enough.
        $this->finish($person, $other, $id)->assertUnprocessable()->assertJsonValidationErrors('public_key');
        // The right key copied from somewhere, but no signature, or a signature by another key, or over another text.
        $this->as($person)->postJson('/api/scanner/connect-requests/current/complete', ['public_key' => $phone['pk']])->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->as($person)->postJson('/api/scanner/connect-requests/current/complete', ['public_key' => $phone['pk'], 'proof' => $this->proof($id, $person, $other)])
            ->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->as($person)->postJson('/api/scanner/connect-requests/current/complete', ['public_key' => $phone['pk'], 'proof' => $this->proof((string) \Illuminate\Support\Str::uuid(), $person, $phone)])
            ->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->as($person)->postJson('/api/scanner/connect-requests/current/complete', ['public_key' => $phone['pk'], 'proof' => 'AAAA'])->assertUnprocessable();
        // No key at all.
        $this->as($person)->postJson('/api/scanner/connect-requests/current/complete', [])->assertUnprocessable()->assertJsonValidationErrors('public_key');

        // Nothing was granted by any of those, each refusal is on record, and the approval is still good for the right phone.
        $this->assertSame(0, StaffAssignment::query()->where('user_id', $person->id)->count());
        $this->assertFalse(UserRoleAssignment::query()->where('user_id', $person->id)->where('role_id', Role::idFor(Role::STAFF))->exists());
        $this->assertSame(6, AuditLog::query()->where('action', 'staff.connect_complete_failed')->where('result', 'denied')->count());
        $this->assertSame(StaffConnectRequest::STATUS_APPROVED, StaffConnectRequest::query()->findOrFail($id)->status);
        $this->finish($person, $phone, $id)->assertCreated();
    }

    public function test_nobody_can_finish_for_someone_else(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $id = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');
        $this->approve($id)->assertOk();

        // Another account has no approved request of its own, whatever it sends. There is no id in the URL to point at someone else's.
        $thief = $this->user(Role::STAFF);
        $this->finish($thief, $phone, $id)->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->as($thief)->getJson('/api/scanner/connect-requests/current')->assertOk()->assertExactJson(['data' => null]);
        $this->as($thief)->deleteJson('/api/scanner/connect-requests/current')->assertOk()->assertExactJson(['data' => null]);
        $this->assertSame(0, StaffAssignment::query()->count());
        $this->assertSame(StaffConnectRequest::STATUS_APPROVED, StaffConnectRequest::query()->findOrFail($id)->status);
    }

    public function test_a_phone_that_already_has_this_organizers_device_keeps_it(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $first = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');
        $this->approve($first, $this->gate)->assertOk();
        $one = $this->finish($person, $phone, $first)->assertCreated();
        $headers = ['X-Device-Id' => $one->json('data.device.id'), 'X-Device-Token' => $one->json('data.device_token')];

        // Second request, another gate, same phone (same key, valid device headers): no new device, no new token.
        $second = $this->ask($person, $phone, ['event_id' => $this->event->id])->assertCreated()->json('data.id');
        $this->assertNotSame($first, $second);
        $this->approve($second, $this->gate2)->assertOk();
        $two = $this->finish($person, $phone, $second, $headers)->assertCreated()
            ->assertJsonPath('data.device.id', $one->json('data.device.id'))->assertJsonPath('data.device_token', null);
        $this->assertSame(1, Device::query()->where('organizer_id', $this->event->organizer_id)->count());
        $this->assertSame(2, StaffAssignment::query()->where('user_id', $person->id)->where('status', 'active')->count());
        $this->assertSame(1, $this->audits('staff.role_granted'), 'the staff role is granted once');
        $this->assertNotEmpty($two->json('data.snapshot.payload'));

        // Wrong device token in the headers: not trusted, so a new device is registered instead of reusing one.
        $third = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');
        $this->approve($third, $this->gate2)->assertOk();
        $this->finish($person, $phone, $third, ['X-Device-Id' => $one->json('data.device.id'), 'X-Device-Token' => 'wrong'])->assertCreated()
            ->assertJsonPath('data.already_joined', false);
        $this->assertSame(2, Device::query()->where('organizer_id', $this->event->organizer_id)->count());
    }

    // ------------------------------------------------------------------ declining, withdrawing, expiring

    public function test_declining_and_taking_an_approval_back(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $id = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');

        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/decline", ['reason' => 'x'])->assertUnprocessable();
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/decline", ['reason' => 'Not on my crew'])
            ->assertOk()->assertJsonPath('data.status', 'declined');
        $this->listed()->assertOk()->assertJsonCount(0, 'data');
        // The phone is told it was declined; the organizer's note stays with the organizer.
        $current = $this->as($person)->getJson('/api/scanner/connect-requests/current')->assertOk()->assertJsonPath('data.status', 'declined');
        $this->assertStringNotContainsString('Not on my crew', $current->getContent());
        $this->assertSame('Not on my crew', AuditLog::query()->where('action', 'staff.connect_declined')->firstOrFail()->metadata['reason']);
        $this->finish($person, $phone, $id)->assertUnprocessable();
        $this->approve($id)->assertNotFound(); // closed requests are gone from the organizer's view

        // The person may ask again. This time it is approved, then taken back before the phone finished.
        $again = $this->ask($person, $phone, ['event_id' => $this->event->id])->assertCreated()->json('data.id');
        $this->assertNotSame($id, $again);
        $this->approve($again)->assertOk();
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$again}/decline", [])->assertOk()->assertJsonPath('data.status', 'declined');
        $this->finish($person, $phone, $again)->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->assertSame(0, StaffAssignment::query()->where('user_id', $person->id)->count());
        $this->assertSame(2, $this->audits('staff.connect_declined'));
    }

    public function test_the_person_can_withdraw_before_or_after_the_approval(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $id = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');
        $this->as($person)->deleteJson('/api/scanner/connect-requests/current')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->listed()->assertOk()->assertJsonCount(0, 'data');
        $this->approve($id)->assertNotFound();

        $again = $this->ask($person, $phone, ['event_id' => $this->event->id])->assertCreated()->json('data.id');
        $this->approve($again)->assertOk();
        $this->as($person)->deleteJson('/api/scanner/connect-requests/current')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->finish($person, $phone, $again)->assertUnprocessable();
        $this->assertSame(2, $this->audits('staff.connect_cancelled'));
        $this->assertSame(0, StaffAssignment::query()->count());
    }

    public function test_a_request_nobody_answers_expires_and_asking_again_starts_fresh(): void
    {
        config(['tickabo.staff_connect.pending_ttl_hours' => 24]);
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $asked = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data');
        $this->listed()->assertJsonCount(1, 'data');

        $this->travel(25)->hours();
        $this->as($person)->getJson('/api/scanner/connect-requests/current')->assertOk()->assertJsonPath('data.status', 'expired');
        $this->listed()->assertOk()->assertJsonCount(0, 'data');
        $this->listed(null, null, '?code='.$asked['code'])->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.code_found', false);
        $this->approve($asked['id'])->assertNotFound();

        $fresh = $this->ask($person, $phone, ['event_id' => $this->event->id])->assertCreated()->json('data');
        $this->assertNotSame($asked['id'], $fresh['id']);
        $this->assertNotSame($asked['code'], $fresh['code']);
        $this->assertSame(StaffConnectRequest::STATUS_EXPIRED, StaffConnectRequest::query()->findOrFail($asked['id'])->status);
        $this->assertSame(1, StaffConnectRequest::query()->whereNotNull('open_user_id')->count());
    }

    public function test_an_approval_for_another_phone_is_replaced_when_a_new_phone_asks(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $old = $this->phone();
        $new = $this->phone();
        $id = $this->ask($person, $old, ['event_id' => $this->event->id])->json('data.id');
        $this->approve($id)->assertOk();
        // The same phone asking again just gets the approval back, ready to finish.
        $this->ask($person, $old)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.status', 'approved');

        // A different phone (new key) could never finish that approval, so asking from it starts a new request that needs a new answer.
        $second = $this->ask($person, $new, ['event_id' => $this->event->id])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertSame(StaffConnectRequest::STATUS_CANCELLED, StaffConnectRequest::query()->findOrFail($id)->status);
        $this->finish($person, $old, $id)->assertUnprocessable();
        $this->approve($second)->assertOk();
        $this->finish($person, $new, $second)->assertCreated();
    }

    // ------------------------------------------------------------------ rules of the approval

    public function test_an_approval_needs_an_active_gate_of_an_open_event(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $id = $this->ask($person, $this->phone(), ['event_id' => $this->event->id])->json('data.id');
        $url = "/api/organizer/events/{$this->event->id}/connect-requests/{$id}/approve";

        $this->as($this->host)->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('gate_id');
        [$otherEvent, $otherGate] = $this->publishedEvent($this->organizer('Other Org'));
        $this->as($this->host)->postJson($url, ['gate_id' => $otherGate->id])->assertUnprocessable()->assertJsonValidationErrors('gate_id');
        $this->gate->forceFill(['status' => Gate::STATUS_INACTIVE])->save();
        $this->as($this->host)->postJson($url, ['gate_id' => $this->gate->id])->assertUnprocessable()->assertJsonValidationErrors('gate_id');

        $this->event->forceFill(['status' => Event::STATUS_CANCELLED])->save();
        $this->as($this->host)->postJson($url, ['gate_id' => $this->gate2->id])->assertUnprocessable()->assertJsonValidationErrors('event');
        $this->event->forceFill(['status' => Event::STATUS_PUBLISHED, 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()])->save();
        $this->as($this->host)->postJson($url, ['gate_id' => $this->gate2->id])->assertUnprocessable()->assertJsonValidationErrors('event');

        $this->assertSame(StaffConnectRequest::STATUS_PENDING, StaffConnectRequest::query()->findOrFail($id)->status);
        $this->assertSame(0, $this->audits('staff.connect_approved'));

        // A suspended account cannot be approved either.
        $this->event->forceFill(['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)])->save();
        $person->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $this->as($this->host)->postJson($url, ['gate_id' => $this->gate2->id])->assertUnprocessable()->assertJsonValidationErrors('request');
    }

    public function test_finishing_fails_closed_when_the_gate_the_event_or_the_approver_changed(): void
    {
        $cases = [
            'gate closed' => fn () => $this->gate->forceFill(['status' => Gate::STATUS_INACTIVE])->save(),
            'event cancelled' => fn () => $this->event->forceFill(['status' => Event::STATUS_CANCELLED])->save(),
            'approver lost the role' => fn () => UserRoleAssignment::query()->where('user_id', $this->host->id)->update(['revoked_at' => now()]),
            'approver suspended' => fn () => $this->host->forceFill(['status' => User::STATUS_SUSPENDED])->save(),
        ];
        foreach ($cases as $label => $change) {
            $person = $this->user(Role::CUSTOMER);
            $phone = $this->phone();
            $id = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');
            $this->approve($id)->assertOk();
            $change();
            app(AccessControl::class)->forget($this->host); // a real request starts with no memo; one test shares one app instance

            $this->assertSame(422, $this->finish($person, $phone, $id)->assertJsonValidationErrors('request')->status(), $label);
            $this->assertSame(0, StaffAssignment::query()->where('user_id', $person->id)->count(), $label);
            $this->assertFalse(UserRoleAssignment::query()->where('user_id', $person->id)->where('role_id', Role::idFor(Role::STAFF))->exists(), $label);
            $this->assertSame(0, Device::query()->where('organizer_id', $this->event->organizer_id)->count(), $label);
            // The dead approval is closed, so the phone is not stuck on it: it can ask again.
            $row = StaffConnectRequest::query()->findOrFail($id);
            $this->assertSame([StaffConnectRequest::STATUS_EXPIRED, null], [$row->status, $row->open_user_id], $label);

            // Undo for the next case.
            $this->gate->forceFill(['status' => Gate::STATUS_ACTIVE])->save();
            $this->event->forceFill(['status' => Event::STATUS_PUBLISHED])->save();
            UserRoleAssignment::query()->where('user_id', $this->host->id)->update(['revoked_at' => null]);
            $this->host->forceFill(['status' => User::STATUS_ACTIVE])->save();
            app(AccessControl::class)->forget($this->host);
        }
        $this->assertSame(4, AuditLog::query()->where('action', 'staff.connect_complete_failed')->count());
    }

    public function test_an_approval_ends_with_the_event(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $id = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');
        $this->approve($id)->assertOk();
        $this->assertSame($this->event->ends_at->toIso8601ZuluString(), StaffConnectRequest::query()->findOrFail($id)->expires_at->toIso8601ZuluString());

        $this->travelTo($this->event->ends_at->copy()->addMinute());
        $this->as($person)->getJson('/api/scanner/connect-requests/current')->assertOk()->assertJsonPath('data.status', 'expired');
        $this->finish($person, $phone, $id)->assertUnprocessable();
        $this->assertSame(0, StaffAssignment::query()->count());
    }

    // ------------------------------------------------------------------ cancelling a staff member afterwards

    public function test_the_organizer_and_an_admin_can_each_cancel_a_connected_staff_member(): void
    {
        $connect = function (Gate $gate): array {
            $person = $this->user(Role::CUSTOMER);
            $phone = $this->phone();
            $id = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');
            $this->approve($id, $gate)->assertOk();
            $res = $this->finish($person, $phone, $id)->assertCreated();

            return [$person, $phone, $id, $res->json('data.assignment_id'), ['device' => Device::findOrFail($res->json('data.device.id')), 'token' => $res->json('data.device_token'), 'sk' => $phone['sk']]];
        };

        // Organizer removes the first one in the Staff tab's own endpoint.
        [$a, $phoneA, $idA, $assignmentA, $devA] = $connect($this->gate);
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/staff/{$assignmentA}/revoke", ['reason' => 'Left early'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->app['auth']->forgetGuards();
        $this->scan($a, $devA, $this->event, $this->gate, $this->credential)->assertForbidden()->assertJsonPath('reason', 'no_assignment_for_event');
        $this->as($a)->getJson('/api/scanner/assignments')->assertOk()->assertExactJson(['data' => []]);
        // The old request cannot bring the person back; a new request needs a new approval.
        $this->finish($a, $phoneA, $idA)->assertUnprocessable();
        $this->ask($a, $phoneA, ['event_id' => $this->event->id])->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->app['auth']->forgetGuards();
        $this->scan($a, $devA, $this->event, $this->gate, $this->credential)->assertForbidden();

        // An admin with the platform-wide grant removes the second one.
        [$b, , , $assignmentB, $devB] = $connect($this->gate2);
        $admin = $this->user(Role::ADMIN, null, ['staff.manage']);
        $this->as($admin)->postJson("/api/admin/staff-assignments/{$assignmentB}/revoke", ['reason' => 'Complaint'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->app['auth']->forgetGuards();
        $this->scan($b, $devB, $this->event, $this->gate2, $this->credential)->assertForbidden();
    }

    // ------------------------------------------------------------------ the request ends with the assignment

    public function test_revoking_a_connected_staff_member_marks_its_connect_request_revoked(): void
    {
        $connect = function (Gate $gate): array {
            $person = $this->user(Role::CUSTOMER);
            $phone = $this->phone();
            $id = $this->ask($person, $phone, ['event_id' => $this->event->id])->json('data.id');
            $this->approve($id, $gate)->assertOk();
            $res = $this->finish($person, $phone, $id)->assertCreated();

            return [$person, $phone, $id, $res->json('data.assignment_id')];
        };

        // The organizer removes the first one: the request itself turns revoked, the phone sees it, and the audit trail names it.
        [$a, , $idA, $assignmentA] = $connect($this->gate);
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/staff/{$assignmentA}/revoke", ['reason' => 'Left early'])->assertOk();
        $this->assertSame(StaffConnectRequest::STATUS_REVOKED, StaffConnectRequest::query()->findOrFail($idA)->status);
        $this->as($a)->getJson('/api/scanner/connect-requests/current')->assertOk()->assertJsonPath('data.status', 'revoked');
        $revoked = AuditLog::query()->where('action', 'staff.connect_revoked')->where('resource_id', $idA)->firstOrFail();
        $this->assertSame($assignmentA, $revoked->metadata['assignment_id']);
        $this->assertSame('Left early', $revoked->metadata['reason']);
        $this->assertSame($this->host->id, $revoked->actor_user_id);
        // The old request stays revoked; asking again starts a fresh pending one.
        $this->ask($a, $this->phone(), ['event_id' => $this->event->id])->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->assertSame(StaffConnectRequest::STATUS_REVOKED, StaffConnectRequest::query()->findOrFail($idA)->status);
        // Revoking the same assignment again is refused and records nothing more.
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/staff/{$assignmentA}/revoke", ['reason' => 'Again'])->assertUnprocessable();
        $this->assertSame(1, AuditLog::query()->where('action', 'staff.connect_revoked')->count());

        // An admin with the platform-wide grant removes the second one the same way.
        [$b, , $idB, $assignmentB] = $connect($this->gate2);
        $admin = $this->user(Role::ADMIN, null, ['staff.manage']);
        $this->as($admin)->postJson("/api/admin/staff-assignments/{$assignmentB}/revoke", ['reason' => 'Complaint'])->assertOk();
        $this->assertSame(StaffConnectRequest::STATUS_REVOKED, StaffConnectRequest::query()->findOrFail($idB)->status);
        $this->as($b)->getJson('/api/scanner/connect-requests/current')->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->assertSame(2, AuditLog::query()->where('action', 'staff.connect_revoked')->count());
    }

    // ------------------------------------------------------------------ admin

    public function test_an_admin_with_the_platform_grant_sees_every_request_and_approves_by_event_code(): void
    {
        $stranger = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $asked = $this->ask($stranger, $phone, ['device_name' => 'Hall phone'])->json('data');
        $admin = $this->user(Role::ADMIN, null, ['staff.manage']);

        $this->as($admin)->getJson('/api/admin/staff-connect-requests')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $asked['id'])->assertJsonPath('data.0.code', $asked['code'])
            ->assertJsonPath('data.0.user.email', $stranger->email)->assertJsonPath('data.0.device_name', 'Hall phone')
            ->assertJsonPath('meta.total', 1);

        // The admin looks the event up by its public code and picks one of its gates.
        $gates = $this->as($admin)->getJson('/api/admin/staff-connect-requests/gates?event='.strtolower($this->event->public_code))->assertOk()
            ->assertJsonPath('data.event.id', $this->event->id)->assertJsonCount(2, 'data.gates')->json('data.gates');
        $this->assertEqualsCanonicalizing(['Gate A', 'Gate B'], array_column($gates, 'name'));
        $this->as($admin)->getJson('/api/admin/staff-connect-requests/gates?event=EV-ZZZZZZ')->assertNotFound();
        $this->as($admin)->getJson('/api/admin/staff-connect-requests/gates')->assertUnprocessable();

        $url = "/api/admin/staff-connect-requests/{$asked['id']}/approve";
        $this->as($admin)->postJson($url, ['event' => 'EV-ZZZZZZ', 'gate_id' => $this->gate->id])->assertNotFound();
        $this->as($admin)->postJson($url, ['event' => $this->event->public_code])->assertUnprocessable()->assertJsonValidationErrors('gate_id');
        $this->as($admin)->postJson($url, ['event' => $this->event->public_code, 'gate_id' => $this->gate->id])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.event.code', $this->event->public_code)->assertJsonPath('data.decided_by', $admin->name);
        $this->assertTrue(AuditLog::query()->where('action', 'staff.connect_approved')->where('actor_user_id', $admin->id)->firstOrFail()->metadata['by_admin']);

        // The phone finishes; the admin is on record as the approver.
        $res = $this->finish($stranger, $phone, $asked['id'])->assertCreated();
        $this->assertSame($admin->id, StaffAssignment::query()->findOrFail($res->json('data.assignment_id'))->assigned_by);
        $this->as($admin)->getJson('/api/admin/staff-connect-requests')->assertOk()->assertJsonCount(0, 'data');

        // Declining works the same way; an unknown id is a 404.
        $second = $this->ask($this->user(Role::CUSTOMER), $this->phone())->json('data.id');
        $this->as($admin)->postJson("/api/admin/staff-connect-requests/{$second}/decline", ['reason' => 'Unknown person'])->assertOk()->assertJsonPath('data.status', 'declined');
        $this->as($admin)->postJson("/api/admin/staff-connect-requests/{$second}/decline", [])->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->as($admin)->postJson('/api/admin/staff-connect-requests/'.\Illuminate\Support\Str::uuid().'/decline', [])->assertNotFound();
        $this->as($admin)->postJson('/api/admin/staff-connect-requests/not-an-id/decline', [])->assertNotFound();
    }

    public function test_admin_routes_refuse_everyone_without_the_platform_wide_grant(): void
    {
        $id = $this->ask($this->user(Role::CUSTOMER), $this->phone(), ['event_id' => $this->event->id])->json('data.id');
        $actors = [
            'admin without the grant' => $this->user(Role::ADMIN, null, ['orders.view']),
            'the organizer (scoped staff.manage only)' => $this->host,
            'staff' => $this->user(Role::STAFF),
            'customer' => $this->user(Role::CUSTOMER),
        ];
        foreach ($actors as $who => $user) {
            $this->as($user)->getJson('/api/admin/staff-connect-requests')->assertForbidden();
            $this->as($user)->getJson('/api/admin/staff-connect-requests/gates?event='.$this->event->public_code)->assertForbidden();
            $this->as($user)->postJson("/api/admin/staff-connect-requests/{$id}/approve", ['event' => $this->event->public_code, 'gate_id' => $this->gate->id])->assertForbidden();
            $this->as($user)->postJson("/api/admin/staff-connect-requests/{$id}/decline", [])->assertForbidden();
        }
        $this->assertSame(16, AuditLog::query()->where('action', 'like', 'admin.staff.connect.%')->where('result', 'denied')->count());
        $this->assertSame(StaffConnectRequest::STATUS_PENDING, StaffConnectRequest::query()->findOrFail($id)->status);

        // Staff and customers cannot use the organizer routes either.
        foreach ([$actors['staff'], $actors['customer']] as $user) {
            $this->listed($user)->assertForbidden();
            $this->as($user)->postJson("/api/organizer/events/{$this->event->id}/connect-requests/{$id}/approve", ['gate_id' => $this->gate->id])->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/organizer/events/{$this->event->id}/connect-requests")->assertUnauthorized();
        $this->getJson('/api/admin/staff-connect-requests')->assertUnauthorized();
    }

    // ------------------------------------------------------------------ history + limits

    public function test_the_organizers_history_says_how_the_person_was_connected_and_who_approved(): void
    {
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $id = $this->ask($person, $phone, ['event_id' => $this->event->id, 'device_name' => 'Rahim phone'])->json('data.id');
        $this->approve($id)->assertOk();
        $this->finish($person, $phone, $id)->assertCreated();

        $entries = collect($this->as($this->host)->getJson('/api/organizer/history?group=staff')->assertOk()->json('data'));
        $assigned = $entries->firstWhere('action', 'staff.assigned');
        $this->assertSame($person->name.' was connected to gate "Gate A" with a staff connect request.', $assigned['summary']);
        $this->assertSame($this->host->name, $assigned['approved_by']);
        $approved = $entries->firstWhere('action', 'device.approved');
        $this->assertSame('Scanner device "Rahim phone" was approved automatically by a staff connect request.', $approved['summary']);
        $this->assertSame($this->host->name, $approved['approved_by']);
        $this->assertSame('Registered scanner device "Rahim phone" (staff connect request).', $entries->firstWhere('action', 'device.registered')['summary']);
    }

    public function test_the_phones_routes_are_rate_limited(): void
    {
        $routes = collect(Route::getRoutes()->getRoutesByName());
        $expect = [
            'scanner.connect.store' => 'throttle:staff-connect', 'scanner.connect.complete' => 'throttle:staff-connect',
            'scanner.connect.cancel' => 'throttle:staff-connect', 'scanner.connect.current' => 'throttle:staff-connect-poll',
            'organizer.connect-requests.index' => 'throttle:organizer-connect-read',
        ];
        foreach ($expect as $name => $throttle) {
            $this->assertContains($throttle, $routes[$name]->gatherMiddleware(), $name);
        }
        foreach (['admin.connect-requests.index', 'admin.connect-requests.gates', 'admin.connect-requests.approve', 'admin.connect-requests.decline'] as $name) {
            $this->assertContains('throttle:admin', $routes[$name]->gatherMiddleware(), $name);
        }

        config(['cache.default' => 'array', 'tickabo.staff_connect.request_per_user_per_minute' => 2]);
        $person = $this->user(Role::CUSTOMER);
        $this->ask($person, $this->phone())->assertCreated();
        $this->as($person)->deleteJson('/api/scanner/connect-requests/current')->assertOk();
        $this->ask($person, $this->phone())->assertStatus(429)->assertJsonPath('message', 'Too Many Attempts.');
    }
}
