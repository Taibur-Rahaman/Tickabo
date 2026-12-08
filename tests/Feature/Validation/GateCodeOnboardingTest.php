<?php

namespace Tests\Feature\Validation;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\GateCode;
use App\Modules\Events\Models\StaffAssignment;
use App\Modules\Events\Services\GateCodeService;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\CredentialService;
use App\Modules\Validation\Services\OfflineSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Str;
use Tests\TestCase;

/** OD-030 (Task 14): one-code gate staff onboarding. */
class GateCodeOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private Event $event;

    private Gate $gate;

    private Gate $gate2;

    private Ticket $ticket;

    private string $credential;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, $this->gate, $type, $this->gate2] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        [$this->ticket] = $this->paidTicket($type);
        $this->credential = app(CredentialService::class)->reveal($this->ticket);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function issue(?Gate $gate = null, array $extra = []): array
    {
        $gate ??= $this->gate;

        return $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/gate-codes", ['gate_id' => $gate->id] + $extra)
            ->assertCreated()->json('data');
    }

    /** A phone: its own keypair, generated locally. */
    private function phone(): array
    {
        $kp = sodium_crypto_sign_keypair();

        return ['pk' => base64_encode(sodium_crypto_sign_publickey($kp)), 'sk' => sodium_crypto_sign_secretkey($kp)];
    }

    private function join(User $who, string $code, array $phone, array $extra = [], array $headers = [])
    {
        return $this->as($who)->postJson('/api/scanner/join', ['code' => $code, 'public_key' => $phone['pk']] + $extra, $headers);
    }

    /** Device credentials in the shape the helpers use, from a join response. */
    private function deviceFrom($res, array $phone): array
    {
        return ['device' => Device::findOrFail($res->json('data.device.id')), 'token' => $res->json('data.device_token'), 'sk' => $phone['sk']];
    }

    private function offlineEvent(array $dev, array $snap, User $staff, Gate $gate, int $seq): array
    {
        $data = json_decode(base64_decode($snap['payload']), true);
        $e = [
            'client_event_id' => (string) Str::uuid(), 'event_id' => $this->event->id, 'gate_id' => $gate->id,
            'staff_user_id' => $staff->id, 'credential_hash' => hash('sha256', $this->credential), 'local_result' => 'accepted',
            'device_sequence' => $seq, 'device_occurred_at' => now()->toIso8601ZuluString('millisecond'),
        ];
        $e['signature'] = base64_encode(sodium_crypto_sign_detached(OfflineSyncService::canonical($dev['device']->id, $data['snapshot_id'], $e), $dev['sk']));

        return $e;
    }

    private function sync(User $staff, array $dev, array $snap, array $event)
    {
        return $this->as($staff)->postJson('/api/scanner/sync', [
            'client_batch_id' => (string) Str::uuid(),
            'snapshot' => ['payload' => $snap['payload'], 'signature' => $snap['signature']],
            'events' => [$event],
        ], $this->deviceHeaders($dev))->assertOk();
    }

    public function test_one_code_one_step_then_staff_can_scan_at_once(): void
    {
        $issued = $this->issue();
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{5}-[0-9A-HJKMNP-TV-Z]{5}$/', $issued['code']);
        $this->assertSame($this->event->ends_at->toIso8601ZuluString(), $issued['expires_at']);
        $this->assertSame('active', $issued['status']);

        // A brand-new account (registered as a customer) with no staff role, no device, no assignment.
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();
        $res = $this->join($person, strtolower(str_replace('-', ' ', $issued['code'])), $phone) // forgiving typing
            ->assertCreated()
            ->assertJsonPath('data.event.id', $this->event->id)
            ->assertJsonPath('data.gate.id', $this->gate->id)
            ->assertJsonPath('data.device.status', Device::STATUS_APPROVED)
            ->assertJsonPath('data.already_joined', false);
        $this->assertNotEmpty($res->json('data.device_token'));

        $device = Device::findOrFail($res->json('data.device.id'));
        $this->assertSame([$this->event->organizer_id, $phone['pk'], $this->host->id], [$device->organizer_id, $device->public_key, $device->approved_by]);
        $a = StaffAssignment::findOrFail($res->json('data.assignment_id'));
        $this->assertSame([$person->id, $this->event->id, $this->gate->id, $device->id, 'active'], [$a->user_id, $a->event_id, $a->gate_id, $a->device_id, $a->status]);

        // The snapshot came back with the join and holds the event's tickets.
        $snap = $res->json('data.snapshot');
        $data = json_decode(base64_decode($snap['payload']), true);
        $this->assertSame([$this->event->id, $device->id], [$data['event_id'], $data['device_id']]);
        $this->assertContains(hash('sha256', $this->credential), array_column($data['tickets'], 'h'));
        $this->assertTrue((bool) sodium_crypto_sign_verify_detached(base64_decode($snap['signature']), base64_decode($snap['payload']), base64_decode($snap['public_key'])));

        // First scan is valid; the second is already_used.
        $dev = $this->deviceFrom($res, $phone);
        $this->scan($person, $dev, $this->event, $this->gate, $this->credential)->assertOk()->assertJson(['result' => 'valid', 'entry_allowed' => true]);
        $this->scan($person, $dev, $this->event, $this->gate, $this->credential)->assertJson(['result' => 'already_used']);
        // ...but only at that gate.
        $this->scan($person, $dev, $this->event, $this->gate2, $this->credential)->assertStatus(403);

        // Entering the code again is harmless: same assignment, no new device, no token.
        $again = $this->join($person, $issued['code'], $phone, [], $this->deviceHeaders($dev))->assertOk()
            ->assertJsonPath('data.already_joined', true)->assertJsonPath('data.assignment_id', $a->id)
            ->assertJsonPath('data.device.id', $device->id)->assertJsonPath('data.device_token', null);
        $this->assertSame(1, Device::query()->where('organizer_id', $this->event->organizer_id)->count());
        $this->assertSame(1, GateCode::findOrFail($issued['id'])->join_count);
    }

    public function test_a_server_without_a_snapshot_key_still_hands_the_phone_its_device(): void
    {
        // OD-050 (OD-047 "found, not changed", fixed): online-only deployments have no signing key. The join
        // is saved before the ticket list is built, and the device token exists nowhere else, so the answer
        // must still be a success: without a ticket list — never a 500 after the join.
        config(['tickabo.offline.snapshot_signing_secret_key' => null]);
        $issued = $this->issue();
        $person = $this->user(Role::CUSTOMER);
        $phone = $this->phone();

        $res = $this->join($person, $issued['code'], $phone)->assertCreated()->assertJsonPath('data.snapshot', null);
        $this->assertNotEmpty($res->json('data.device_token'));
        $this->assertSame(1, AuditLog::query()->where('action', 'snapshot.issue_failed')->where('result', 'failure')->count());
        $this->assertSame(1, StaffAssignment::query()->where('user_id', $person->id)->where('status', 'active')->count());

        // The phone scans online straight away.
        $dev = $this->deviceFrom($res, $phone);
        $this->scan($person, $dev, $this->event, $this->gate, $this->credential)->assertOk()->assertJsonPath('result', 'valid');
    }

    public function test_the_phone_keeps_its_device_for_a_second_gate_and_the_key_is_verified_offline(): void
    {
        $code1 = $this->issue()['code'];
        $code2 = $this->issue($this->gate2)['code'];
        $staff = $this->user(Role::STAFF);
        $phone = $this->phone();
        $r1 = $this->join($staff, $code1, $phone)->assertCreated();
        $dev = $this->deviceFrom($r1, $phone);
        $r2 = $this->join($staff, $code2, $phone, [], $this->deviceHeaders($dev))->assertCreated()->assertJsonPath('data.device.id', $dev['device']->id);
        $this->assertNull($r2->json('data.device_token'));

        // Offline: an event signed by the phone's own key is accepted; a different key is not.
        $snap = $r1->json('data.snapshot');
        $this->sync($staff, $dev, $snap, $this->offlineEvent($dev, $snap, $staff, $this->gate, 1))->assertJsonPath('results.0.outcome', 'accepted');
        $forged = $this->offlineEvent(['sk' => $this->phone()['sk']] + $dev, $snap, $staff, $this->gate, 2);
        $this->sync($staff, $dev, $snap, $forged)->assertJsonPath('results.0.reason', 'bad_device_signature');
    }

    public function test_a_code_only_ever_assigns_its_own_event_and_gate(): void
    {
        $code = $this->issue()['code'];
        [$other] = $this->publishedEvent($this->organizer('Other'));
        $staff = $this->user(Role::STAFF);

        $this->join($staff, $code, $this->phone(), ['event_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('event_id');
        $this->join($staff, $code, $this->phone(), ['gate_id' => $this->gate2->id])->assertUnprocessable()->assertJsonValidationErrors('gate_id');
        $this->assertSame(0, StaffAssignment::query()->count());
        $this->assertSame(0, Device::query()->whereNotNull('approved_at')->where('name', 'like', "%'s phone")->count(), 'refused joins roll back the device too');

        $ok = $this->join($staff, $code, $this->phone(), ['event_id' => $this->event->id, 'gate_id' => $this->gate->id])->assertCreated();
        $this->assertSame([[$this->event->id, $this->gate->id]], StaffAssignment::query()->get()->map(fn ($a) => [$a->event_id, $a->gate_id])->all());

        // The device it registered belongs to this organizer, so it can never scan another organizer's event.
        $this->scan($staff, $this->deviceFrom($ok, $this->phone()), $other, $other->gates()->first(), $this->credential)->assertStatus(403);
    }

    public function test_expired_revoked_replaced_and_unknown_codes_are_refused_with_one_message(): void
    {
        config(['tickabo.gate_codes.join_per_user_per_minute' => 100]); // this test makes many attempts on purpose
        $staff = $this->user(Role::STAFF);
        $msg = 'This gate code is not valid. Check it, or ask the organizer for a new one.';

        $expiring = $this->issue(null, ['expires_at' => now()->addHour()->toIso8601String()])['code'];
        $this->travel(61)->minutes();
        $this->join($staff, $expiring, $this->phone())->assertUnprocessable()->assertJsonPath('errors.code.0', $msg);
        $this->travelBack();

        $revoked = $this->issue();
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/gate-codes/{$revoked['id']}/revoke", ['reason' => 'Leaked'])->assertOk();
        $this->join($staff, $revoked['code'], $this->phone())->assertUnprocessable()->assertJsonPath('errors.code.0', $msg);

        $first = $this->issue($this->gate2);
        $this->issue($this->gate2); // a new code for the gate retires the old one for new joins
        $this->join($staff, $first['code'], $this->phone())->assertUnprocessable()->assertJsonPath('errors.code.0', $msg);

        foreach (['', 'ABCDE-FGHJK', 'not a code at all', '12345-67890'] as $guess) {
            $this->join($staff, $guess, $this->phone())->assertUnprocessable();
        }
        $this->assertSame(0, StaffAssignment::query()->count());
        $reasons = DB::table('audit_logs')->where('action', 'gate_code.join_failed')->pluck('metadata')->map(fn ($m) => json_decode($m, true)['reason'])->all();
        foreach (['code_expired', 'code_revoked', 'code_replaced', 'unknown_code'] as $r) {
            $this->assertContains($r, $reasons);
        }

        // Expiry rules at issuance: never after the event ends, never in the past.
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/gate-codes", ['gate_id' => $this->gate->id, 'expires_at' => $this->event->ends_at->copy()->addHour()->toIso8601String()])->assertUnprocessable();
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/gate-codes", ['gate_id' => $this->gate->id, 'expires_at' => now()->subMinute()->toIso8601String()])->assertUnprocessable();
    }

    public function test_revoking_the_code_stops_staff_who_joined_with_it_immediately(): void
    {
        $issued = $this->issue();
        $staff = $this->user(Role::STAFF);
        $phone = $this->phone();
        $res = $this->join($staff, $issued['code'], $phone)->assertCreated();
        $dev = $this->deviceFrom($res, $phone);
        $snap = $res->json('data.snapshot');

        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/gate-codes/{$issued['id']}/revoke", ['reason' => 'Shift over'])
            ->assertOk()->assertJsonPath('data.status', 'revoked')->assertJsonPath('data.assignments_revoked', 1);

        $this->scan($staff, $dev, $this->event, $this->gate, $this->credential)->assertStatus(403);
        $this->as($staff)->getJson("/api/scanner/snapshot?event_id={$this->event->id}&gate_id={$this->gate->id}", $this->deviceHeaders($dev))->assertStatus(403);
        // Even with the still-valid signed snapshot on the phone, the server will not let an offline scan consume the ticket.
        $this->sync($staff, $dev, $snap, $this->offlineEvent($dev, $snap, $staff, $this->gate, 1))
            ->assertJsonPath('results.0.outcome', 'rejected')->assertJsonPath('results.0.reason', 'out_of_scope');
        $this->assertSame(Ticket::STATUS_ISSUED, $this->ticket->fresh()->status);
    }

    public function test_a_removed_staff_member_cannot_validate_even_with_a_valid_snapshot_or_rejoin_with_the_same_code(): void
    {
        $issued = $this->issue();
        $staff = $this->user(Role::STAFF);
        $phone = $this->phone();
        $res = $this->join($staff, $issued['code'], $phone)->assertCreated();
        $dev = $this->deviceFrom($res, $phone);
        $snap = $res->json('data.snapshot');

        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/staff/{$res->json('data.assignment_id')}/revoke", ['reason' => 'Removed'])->assertOk();

        $this->scan($staff, $dev, $this->event, $this->gate, $this->credential)->assertStatus(403)->assertJsonPath('reason', 'no_assignment_for_event');
        $this->sync($staff, $dev, $snap, $this->offlineEvent($dev, $snap, $staff, $this->gate, 1))
            ->assertJsonPath('results.0.outcome', 'rejected')->assertJsonPath('results.0.reason', 'out_of_scope');
        $this->assertSame(Ticket::STATUS_ISSUED, $this->ticket->fresh()->status);

        // The same code does not bring them back; other staff can still use it.
        $this->join($staff, $issued['code'], $phone, [], $this->deviceHeaders($dev))->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertSame('revoked', StaffAssignment::findOrFail($res->json('data.assignment_id'))->status);
        $this->join($this->user(Role::STAFF), $issued['code'], $this->phone())->assertCreated();
    }

    public function test_without_a_code_nobody_can_self_assign(): void
    {
        $staff = $this->user(Role::STAFF);
        $dev = $this->device(Device::STATUS_APPROVED, $this->event->organizer_id);

        $this->as($staff)->postJson("/api/organizer/events/{$this->event->id}/staff", ['user_id' => $staff->id, 'gate_id' => $this->gate->id, 'device_id' => $dev['device']->id])->assertForbidden();
        $this->as($staff)->postJson("/api/organizer/events/{$this->event->id}/gate-codes", ['gate_id' => $this->gate->id])->assertForbidden();
        $this->as($staff)->postJson('/api/scanner/join', ['code' => '', 'public_key' => $this->phone()['pk']])->assertUnprocessable();
        $this->scan($staff, $dev, $this->event, $this->gate, $this->credential)->assertStatus(403);
        $this->assertSame(0, StaffAssignment::query()->count());

        // Another organizer cannot issue codes for this event (Task 5 convention for this resource: 403, audited).
        $other = $this->user(Role::ORGANIZER, $this->organizer('Rival')->id);
        $this->as($other)->postJson("/api/organizer/events/{$this->event->id}/gate-codes", ['gate_id' => $this->gate->id])->assertForbidden();
        $this->as($other)->getJson("/api/organizer/events/{$this->event->id}/gate-codes")->assertForbidden();
        $this->assertSame(0, GateCode::query()->count());
        $this->app['auth']->forgetGuards();
        $this->app['auth']->forgetUser();
        $this->flushHeaders()->postJson('/api/scanner/join', ['code' => 'X'])->assertUnauthorized();
    }

    public function test_every_step_is_in_the_organizers_activity_history(): void
    {
        $issued = $this->issue();
        $staff = $this->user(Role::CUSTOMER);
        $res = $this->join($staff, $issued['code'], $this->phone())->assertCreated();
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/gate-codes/{$issued['id']}/revoke", ['reason' => 'Done'])->assertOk();

        $rows = collect($this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/activity?per_page=100")->assertOk()->json('data'));
        $all = collect($this->as($this->host)->getJson('/api/organizer/activity?per_page=100')->assertOk()->json('data'));
        $find = fn ($c, string $action) => $c->firstWhere('action', $action);

        $this->assertSame([$this->host->id, true, $issued['id']], [$find($rows, 'gate_code.issued')['actor']['id'], $find($rows, 'gate_code.issued')['is_approval'], $find($rows, 'gate_code.issued')['resource_id']]);
        $this->assertSame([$staff->id, true], [$find($rows, 'gate_code.joined')['actor']['id'], $find($rows, 'gate_code.joined')['metadata']['staff_role_granted']]);
        $this->assertSame(['gate_code', $this->host->id], [$find($rows, 'staff.assigned')['metadata']['via'], $find($rows, 'staff.assigned')['metadata']['approved_by']]);
        $this->assertSame([1, true], [$find($rows, 'gate_code.revoked')['metadata']['assignments_revoked'], $find($rows, 'gate_code.revoked')['is_approval']]);
        $this->assertSame('gate_code_revoked', $find($rows, 'staff.revoked')['metadata']['reason']);
        // Device rows are organizer-level (not event-level), so they are in the organizer-wide history.
        $this->assertSame($res->json('data.device.id'), $find($all, 'device.registered')['resource_id']);
        $this->assertTrue($find($all, 'device.approved')['metadata']['automatic']);
        foreach (['gate_code.issued', 'gate_code.joined', 'staff.assigned', 'gate_code.revoked'] as $a) {
            $this->assertSame($this->event->id, $find($rows, $a)['event_id'], $a);
        }
    }

    public function test_the_plain_code_is_never_stored_logged_or_audited(): void
    {
        $logged = [];
        Events::listen(MessageLogged::class, function (MessageLogged $m) use (&$logged) {
            $logged[] = $m->message.json_encode($m->context);
        });
        $issued = $this->issue();
        $plain = $issued['code'];
        $normalized = str_replace('-', '', $plain);
        $this->join($this->user(Role::STAFF), $plain, $this->phone())->assertCreated();
        $this->join($this->user(Role::STAFF), $normalized.'X', $this->phone())->assertUnprocessable();
        config(['tickabo.gate_codes.join_per_user_per_minute' => 1]);
        $u = $this->user(Role::STAFF);
        $this->join($u, $plain, $this->phone());
        $this->join($u, $plain, $this->phone())->assertStatus(429); // throttled requests are logged; the code is not

        $row = DB::table('gate_codes')->where('id', $issued['id'])->first();
        $this->assertSame(GateCodeService::hash($normalized), $row->code_hash);
        $this->assertNotSame(hash('sha256', $normalized), $row->code_hash, 'keyed hash, not a bare SHA-256');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $row->code_hash);

        // Scan this connection's own database only. Laravel's unscoped table listing returns every schema on a
        // MySQL/MariaDB server, so on a shared server it named other databases' tables, which do not exist here.
        $connection = DB::connection();
        $schema = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true) ? $connection->getDatabaseName() : null;
        $tables = $connection->getSchemaBuilder()->getTableListing($schema, false);
        $this->assertContains('gate_codes', $tables, 'the scan covers this database');
        foreach ($tables as $table) {
            foreach (DB::table($table)->get() as $r) {
                $dump = json_encode($r);
                $this->assertStringNotContainsString($normalized, $dump, $table);
                $this->assertStringNotContainsString($plain, $dump, $table);
            }
        }
        $this->assertNotEmpty($logged);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString($normalized, $line);
        }
        // Brief E §7: the organizer (and only the organizer, through the authenticated list) sees the active code
        // again at any time. It is stored encrypted, so the plain code is still in no table, log or audit row above.
        $this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/gate-codes")->assertOk()
            ->assertJsonPath('data.0.code', GateCodeService::display($normalized))
            ->assertJsonMissingPath('data.0.code_hash')->assertJsonMissingPath('data.0.code_encrypted')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_the_admin_device_approval_path_is_unchanged(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $kp = sodium_crypto_sign_keypair();
        $id = $this->as($admin)->postJson('/api/admin/devices', ['name' => 'Spare phone', 'organizer_id' => $this->event->organizer_id, 'public_key' => base64_encode(sodium_crypto_sign_publickey($kp))])
            ->assertCreated()->assertJsonPath('data.status', Device::STATUS_PENDING)->json('data.id');
        $this->as($admin)->postJson("/api/admin/devices/{$id}/approve")->assertOk()->assertJsonPath('data.status', Device::STATUS_APPROVED);
        $staff = $this->user(Role::STAFF);
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/staff", ['user_id' => $staff->id, 'gate_id' => $this->gate->id, 'device_id' => $id])->assertCreated();
        $this->assertNull(StaffAssignment::query()->where('device_id', $id)->value('gate_code_id'));
        $this->assertSame(0, GateCode::query()->count());

        // Organizers still cannot approve devices themselves.
        $pending = $this->as($admin)->postJson('/api/admin/devices', ['name' => 'Another', 'organizer_id' => $this->event->organizer_id])->json('data.id');
        $this->as($this->host)->postJson("/api/admin/devices/{$pending}/approve")->assertForbidden();
    }
}
