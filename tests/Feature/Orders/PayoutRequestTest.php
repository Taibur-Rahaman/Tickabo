<?php

namespace Tests\Feature\Orders;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Models\PayoutRequest;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Task 13 (Phase 4, minimal): payout requests (OD-029). The organizer asks for an amount; the admin sends the
 * money by hand outside this system and records pending -> processing -> sent. A record and a status, nothing
 * else: no balance, no money movement, no reject/cancel/edit/delete.
 */
class PayoutRequestTest extends TestCase
{
    use RefreshDatabase;

    /** Typed by the organizer; must never leave the admin detail endpoint. */
    private const DETAILS = 'bKash personal 01711-000111, name Rahim Uddin';

    private Organizer $orgA;

    private Organizer $orgB;

    private Event $eventA;

    private Event $eventB;

    private User $hostA;

    private User $hostB;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->eventA] = $this->publishedEvent($this->orgA = $this->organizer('Dhaka Live'));
        [$this->eventB] = $this->publishedEvent($this->orgB = $this->organizer('Other Org'));
        $this->hostA = $this->user(Role::ORGANIZER, $this->orgA->id);
        $this->hostB = $this->user(Role::ORGANIZER, $this->orgB->id);
        $this->super = $this->user(Role::SUPER_ADMIN);
        $this->super->forceFill(['name' => 'Platform Admin'])->save();
        // Brief N item 10: requests are capped by available balance, so seed paid earnings.
        foreach ([$this->eventA, $this->eventB] as $ev) {
            $o = \App\Modules\Orders\Models\Order::create(['event_id' => $ev->id, 'status' => 'paid', 'buyer_name' => 'Buyer', 'buyer_email' => 'buyer@example.com', 'buyer_phone' => '01711000111', 'currency' => 'BDT', 'total_minor' => 200000000]);
            $o->forceFill(['paid_at' => now()])->save();
        }
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function guest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    private function ask(User $u, array $body = []): TestResponse
    {
        return $this->as($u)->postJson('/api/organizer/payout-requests', $body + [
            'amount_minor' => 500000, 'method' => 'bKash 01711000111', 'details' => self::DETAILS,
        ]);
    }

    private function created(User $u, array $body = []): PayoutRequest
    {
        return PayoutRequest::query()->findOrFail($this->ask($u, $body)->assertCreated()->json('data.id'));
    }

    // ------------------------------------------------------------------ organizer: create

    public function test_organizer_creates_a_request_for_its_own_organizer_and_it_is_audited(): void
    {
        // The body tries to name another organizer (and a status, and an admin): all ignored.
        $res = $this->ask($this->hostA, [
            'organizer_id' => $this->orgB->id, 'status' => 'sent', 'processed_by' => $this->super->id, 'currency' => 'USD',
        ])->assertCreated()
            ->assertJsonPath('data.organizer_id', $this->orgA->id)
            ->assertJsonPath('data.event', null)
            ->assertJsonPath('data.amount_minor', 500000)
            ->assertJsonPath('data.currency', 'BDT')
            ->assertJsonPath('data.method', 'bKash 01711000111')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.processed_at', null)
            ->assertJsonPath('data.sent_at', null);
        $this->assertNotNull($res->json('data.requested_at'));
        $this->assertStringNotContainsString('01711-000111', $res->getContent(), 'details are not echoed back');
        $this->assertArrayNotHasKey('details', $res->json('data'));
        $this->assertArrayNotHasKey('processed_by', $res->json('data'));

        $row = PayoutRequest::query()->sole();
        $this->assertSame($this->orgA->id, $row->organizer_id);
        $this->assertNull($row->event_id);
        $this->assertSame([500000, 'BDT', 'pending', self::DETAILS], [$row->amount_minor, $row->currency, $row->status, $row->details]);
        $this->assertNotNull($row->requested_at);
        $this->assertNull($row->processed_at);
        $this->assertNull($row->sent_at);
        $this->assertNull($row->processed_by);

        $log = AuditLog::query()->where('action', 'payout.requested')->sole();
        $this->assertSame(['success', $this->hostA->id, 'organizer', $this->orgA->id], [$log->result, $log->actor_user_id, $log->resource_type, $log->resource_id]);
        // assertEquals: MySQL's JSON type does not keep key order.
        $this->assertEquals(
            ['payout_request_id' => $row->id, 'amount_minor' => 500000, 'currency' => 'BDT', 'status' => 'pending'],
            $log->metadata,
            'amount, currency and status only: never the method or the details',
        );
    }

    public function test_a_request_can_be_tied_to_one_of_the_organizers_own_events(): void
    {
        $this->ask($this->hostA, ['event_id' => $this->eventA->id])->assertCreated()
            ->assertJsonPath('data.organizer_id', $this->orgA->id)
            ->assertJsonPath('data.event.id', $this->eventA->id)
            ->assertJsonPath('data.event.code', $this->eventA->public_code);
        $this->assertSame($this->eventA->id, PayoutRequest::query()->sole()->event_id);
        $this->assertSame($this->eventA->id, AuditLog::query()->where('action', 'payout.requested')->sole()->metadata['event_id']);
    }

    public function test_there_is_no_minimum_amount_and_details_are_optional(): void
    {
        $res = $this->as($this->hostA)->postJson('/api/organizer/payout-requests', ['amount_minor' => 1, 'method' => 'Bank transfer'])
            ->assertCreated()->assertJsonPath('data.amount_minor', 1);
        $this->assertNull(PayoutRequest::query()->findOrFail($res->json('data.id'))->details);
    }

    public function test_amount_must_be_a_positive_json_integer(): void
    {
        // Nine requests in all: under the 10/min limit, which counts refused attempts too.
        foreach ([0, -500, 10.5, '500', 'abc', null, true, [500]] as $bad) {
            $res = $this->ask($this->hostA, ['amount_minor' => $bad]);
            $this->assertSame(422, $res->status(), 'accepted: '.var_export($bad, true));
            $res->assertJsonValidationErrors('amount_minor');
        }
        $this->as($this->hostA)->postJson('/api/organizer/payout-requests', ['method' => 'bKash'])
            ->assertStatus(422)->assertJsonValidationErrors('amount_minor');
        $this->assertSame(0, PayoutRequest::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'payout.requested')->count());
    }

    public function test_method_is_required_free_text(): void
    {
        $this->as($this->hostA)->postJson('/api/organizer/payout-requests', ['amount_minor' => 500000])
            ->assertStatus(422)->assertJsonValidationErrors('method');
        foreach (['', '   ', null, ['bKash']] as $bad) {
            $this->ask($this->hostA, ['method' => $bad])->assertStatus(422)->assertJsonValidationErrors('method');
        }
        $this->assertSame(0, PayoutRequest::query()->count());

        // No method list: anything non-empty is taken as typed.
        $this->ask($this->hostA, ['method' => 'Bank — City Bank, Gulshan branch'])->assertCreated()
            ->assertJsonPath('data.method', 'Bank — City Bank, Gulshan branch');
    }

    public function test_event_id_must_be_one_of_the_organizers_own_events(): void
    {
        // Another organizer's event: 403 and an audit row, like every organizer endpoint.
        $this->ask($this->hostA, ['event_id' => $this->eventB->id])->assertForbidden();
        $denied = AuditLog::query()->where('action', 'organizer.access_denied')->where('actor_user_id', $this->hostA->id)->sole();
        $this->assertSame(['denied', 'event', $this->eventB->id], [$denied->result, $denied->resource_type, $denied->resource_id]);

        $this->ask($this->hostA, ['event_id' => (string) Str::uuid()])->assertStatus(422)->assertJsonValidationErrors('event_id');
        $this->ask($this->hostA, ['event_id' => 'not-a-uuid'])->assertStatus(422)->assertJsonValidationErrors('event_id');
        $this->assertSame(0, PayoutRequest::query()->count());
    }

    public function test_a_login_in_several_organizers_must_name_the_event(): void
    {
        UserRoleAssignment::create([
            'user_id' => $this->hostA->id, 'role_id' => Role::idFor(Role::ORGANIZER),
            'scope_type' => UserRoleAssignment::SCOPE_ORGANIZER, 'scope_id' => $this->orgB->id,
        ]);
        app(AccessControl::class)->forget($this->hostA);

        $this->ask($this->hostA)->assertStatus(422)->assertJsonValidationErrors('event_id');
        $this->assertSame(0, PayoutRequest::query()->count());

        $this->ask($this->hostA, ['event_id' => $this->eventB->id])->assertCreated()->assertJsonPath('data.organizer_id', $this->orgB->id);
        $this->ask($this->hostA, ['event_id' => $this->eventA->id])->assertCreated()->assertJsonPath('data.organizer_id', $this->orgA->id);
    }

    public function test_only_an_organizer_account_can_ask(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $staff = $this->user(Role::STAFF);
        $admin = $this->user(Role::ADMIN, null, ['payouts.manage', 'orders.refund']);

        foreach ([$customer, $staff, $admin, $this->super] as $u) {
            $this->ask($u)->assertForbidden();
            // Naming an event does not turn a platform account into "the organizer".
            $this->ask($u, ['event_id' => $this->eventA->id])->assertForbidden();
            $this->as($u)->postJson('/api/organizer/payout-requests', [])->assertForbidden(); // refused before validation
        }
        $this->assertSame(0, PayoutRequest::query()->count());
        $this->assertSame(12, AuditLog::query()->where('action', 'organizer.access_denied')->count());

        // Suspended organizer accounts are stopped by the `active` middleware like everywhere else.
        $this->hostA->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $this->assertContains($this->ask($this->hostA->fresh())->status(), [401, 403]);
        $this->assertSame(0, PayoutRequest::query()->count());
    }

    public function test_requests_are_rate_limited_per_account(): void
    {
        $limit = (int) config('tickabo.rate_limits.payout_request_per_minute');
        $this->assertSame(10, $limit);
        for ($i = 0; $i < $limit; $i++) {
            $this->ask($this->hostA)->assertCreated();
        }
        $this->ask($this->hostA)->assertStatus(429)->assertJsonPath('message', 'Too Many Attempts.');
        $this->assertSame($limit, PayoutRequest::query()->count());

        // Per account, not per IP: another organizer on the same address is not blocked.
        $this->ask($this->hostB)->assertCreated();
        $this->assertContains('throttle:payout-request', Route::getRoutes()->getByName('organizer.payout-requests.store')->gatherMiddleware());
    }

    // ------------------------------------------------------------------ organizer: list

    public function test_organizer_list_shows_only_its_own_requests_newest_first_without_details(): void
    {
        $first = $this->created($this->hostA, ['amount_minor' => 100000]);
        $this->travel(1)->minutes();
        $second = $this->created($this->hostA, ['amount_minor' => 200000, 'event_id' => $this->eventA->id]);
        $this->travel(1)->minutes();
        $foreign = $this->created($this->hostB, ['amount_minor' => 999900]);

        $res = $this->as($this->hostA)->getJson('/api/organizer/payout-requests')->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.0.event.code', $this->eventA->public_code)
            ->assertJsonPath('data.1.id', $first->id)
            ->assertJsonPath('data.1.event', null);
        $this->assertSame(
            ['id', 'organizer_id', 'event', 'amount_minor', 'disbursed_minor', 'remaining_minor', 'currency', 'method', 'status', 'admin_note', 'requested_at', 'processed_at', 'sent_at', 'rejected_at', 'disbursements'],
            array_keys($res->json('data.0')),
            'the request itself and nothing else',
        );
        $this->assertStringNotContainsString($foreign->id, $res->getContent());
        $this->assertStringNotContainsString('01711-000111', $res->getContent());

        // The other organizer sees its own request and none of A's.
        $other = $this->as($this->hostB)->getJson('/api/organizer/payout-requests')->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertSame([$foreign->id], collect($other->json('data'))->pluck('id')->all());

        // The balance belongs to the organizer, not to one login: a second login of organizer A sees the same two.
        $coHost = $this->user(Role::ORGANIZER, $this->orgA->id);
        $this->as($coHost)->getJson('/api/organizer/payout-requests')->assertOk()->assertJsonPath('meta.total', 2);

        // A brand-new organizer has an empty list, not somebody else's.
        $fresh = $this->user(Role::ORGANIZER, $this->organizer('Fresh Org')->id);
        $this->as($fresh)->getJson('/api/organizer/payout-requests')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
    }

    public function test_organizer_list_is_refused_for_customers_and_staff(): void
    {
        $this->created($this->hostA);
        foreach ([$this->user(Role::CUSTOMER), $this->user(Role::STAFF), $this->user(Role::ADMIN)] as $u) {
            $this->as($u)->getJson('/api/organizer/payout-requests')->assertForbidden();
        }
    }

    public function test_the_organizer_cannot_move_edit_or_delete_a_request(): void
    {
        $payout = $this->created($this->hostA);

        $this->as($this->hostA)->postJson("/api/admin/payout-requests/{$payout->id}/processing")->assertForbidden();
        $this->as($this->hostA)->postJson("/api/admin/payout-requests/{$payout->id}/sent")->assertForbidden();
        $this->as($this->hostA)->getJson("/api/admin/payout-requests/{$payout->id}")->assertForbidden();
        $this->as($this->hostA)->getJson('/api/admin/payout-requests')->assertForbidden();
        foreach (['patchJson', 'putJson', 'deleteJson'] as $verb) {
            $this->assertContains($this->as($this->hostA)->{$verb}("/api/organizer/payout-requests/{$payout->id}", ['amount_minor' => 1])->status(), [404, 405]);
            $this->assertContains($this->as($this->super)->{$verb}("/api/admin/payout-requests/{$payout->id}", ['amount_minor' => 1])->status(), [404, 405]);
        }
        $this->assertSame(['pending', 500000], [$payout->fresh()->status, $payout->fresh()->amount_minor]);

        // The whole surface: two organizer routes, four admin routes, two pages. No reject, cancel, edit or delete.
        $routes = collect(Route::getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'payout-requests'))
            ->map(fn ($r) => implode('|', array_diff($r->methods(), ['HEAD'])).' '.$r->uri())->sort()->values()->all();
        $this->assertSame([
            'GET admin/payout-requests', // Brief F point 14: the list inside /admin, in the console shell
            'GET api/admin/payout-requests',
            'GET api/admin/payout-requests/{payoutRequest}',
            'GET api/organizer/payout-requests',
            'GET payout-requests',
            'POST api/admin/payout-requests/{payoutRequest}/disburse',
            'POST api/admin/payout-requests/{payoutRequest}/processing',
            'POST api/admin/payout-requests/{payoutRequest}/reject',
            'POST api/admin/payout-requests/{payoutRequest}/sent',
            'POST api/organizer/payout-requests',
        ], $routes);
    }

    // ------------------------------------------------------------------ admin

    public function test_admin_list_shows_everything_newest_first_and_filters_by_status_and_organizer(): void
    {
        $a = $this->created($this->hostA, ['amount_minor' => 100000]);
        $this->travel(1)->minutes();
        $b = $this->created($this->hostB, ['amount_minor' => 200000, 'event_id' => $this->eventB->id]);
        $this->travel(1)->minutes();
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$a->id}/processing")->assertOk();

        $res = $this->as($this->super)->getJson('/api/admin/payout-requests')->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $b->id)
            ->assertJsonPath('data.0.organizer.id', $this->orgB->id)
            ->assertJsonPath('data.0.organizer.name', 'Other Org')
            ->assertJsonPath('data.0.event.code', $this->eventB->public_code)
            ->assertJsonPath('data.0.amount_minor', 200000)
            ->assertJsonPath('data.0.method', 'bKash 01711000111')
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.processed_by', null)
            ->assertJsonPath('data.1.id', $a->id)
            ->assertJsonPath('data.1.organizer.name', 'Dhaka Live')
            ->assertJsonPath('data.1.status', 'processing')
            ->assertJsonPath('data.1.processed_by.name', 'Platform Admin');
        $this->assertStringNotContainsString('01711-000111', $res->getContent(), 'details are not part of any list');
        $this->assertArrayNotHasKey('details', $res->json('data.0'));

        $ids = fn (string $query) => collect($this->as($this->super)->getJson('/api/admin/payout-requests?'.$query)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$b->id], $ids('status=pending'));
        $this->assertSame([$a->id], $ids('status=processing'));
        $this->assertSame([], $ids('status=sent'));
        $this->assertSame([$a->id], $ids('organizer_id='.$this->orgA->id));
        $this->assertSame([], $ids('organizer_id='.$this->orgA->id.'&status=pending'));
        $this->assertSame([$b->id], $ids('per_page=1'));

        $this->as($this->super)->getJson('/api/admin/payout-requests?status=bogus')->assertStatus(422)->assertJsonValidationErrors('status');
        $this->as($this->super)->getJson('/api/admin/payout-requests?organizer_id=nope')->assertStatus(422)->assertJsonValidationErrors('organizer_id');
        $this->as($this->super)->getJson('/api/admin/payout-requests?organizer_id='.Str::uuid())->assertNotFound();
    }

    public function test_only_the_admin_detail_view_returns_the_details(): void
    {
        $payout = $this->created($this->hostA, ['event_id' => $this->eventA->id]);

        $this->as($this->super)->getJson("/api/admin/payout-requests/{$payout->id}")->assertOk()
            ->assertJsonPath('data.id', $payout->id)
            ->assertJsonPath('data.details', self::DETAILS)
            ->assertJsonPath('data.method', 'bKash 01711000111')
            ->assertJsonPath('data.organizer.name', 'Dhaka Live')
            ->assertJsonPath('data.event.id', $this->eventA->id);

        $this->as($this->super)->getJson('/api/admin/payout-requests/not-a-uuid')->assertNotFound();
        $this->as($this->super)->getJson('/api/admin/payout-requests/'.Str::uuid())->assertNotFound();

        // Moving the status answers with the list row: still no details.
        $moved = $this->as($this->super)->postJson("/api/admin/payout-requests/{$payout->id}/processing")->assertOk();
        $this->assertArrayNotHasKey('details', $moved->json('data'));
        $this->assertStringNotContainsString('01711-000111', $moved->getContent());
        $this->assertStringNotContainsString('01711-000111', json_encode(PayoutRequest::query()->findOrFail($payout->id)), 'hidden on the model too');
    }

    public function test_admin_moves_a_request_from_pending_to_processing_to_sent(): void
    {
        $payout = $this->created($this->hostA);
        $this->travelTo(now()->addHour()->startOfSecond());
        $takenAt = now();

        $this->as($this->super)->postJson("/api/admin/payout-requests/{$payout->id}/processing")->assertOk()
            ->assertJsonPath('data.id', $payout->id)
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.processed_at', $takenAt->toIso8601String())
            ->assertJsonPath('data.sent_at', null)
            ->assertJsonPath('data.processed_by.id', $this->super->id);
        $row = $payout->fresh();
        $this->assertSame(['processing', $this->super->id], [$row->status, $row->processed_by]);
        $this->assertTrue($row->processed_at->equalTo($takenAt));
        $this->assertNull($row->sent_at);

        // A second admin (explicit grant) records the send; processed_by stays the admin who took the request.
        $granted = $this->user(Role::ADMIN, null, ['payouts.manage']);
        $this->travelTo(now()->addHours(2));
        $sentAt = now();
        $this->as($granted)->postJson("/api/admin/payout-requests/{$payout->id}/sent")->assertOk()
            ->assertJsonPath('data.status', 'sent')
            ->assertJsonPath('data.processed_at', $takenAt->toIso8601String())
            ->assertJsonPath('data.sent_at', $sentAt->toIso8601String())
            ->assertJsonPath('data.processed_by.id', $this->super->id);
        $row = $payout->fresh();
        $this->assertSame(['sent', $this->super->id, 500000], [$row->status, $row->processed_by, $row->amount_minor]);
        $this->assertTrue($row->processed_at->equalTo($takenAt), 'processed_at is set once, when the status first leaves pending');
        $this->assertTrue($row->sent_at->equalTo($sentAt));
        $this->assertTrue($row->requested_at->lessThan($takenAt), 'requested_at never moves');

        $processing = AuditLog::query()->where('action', 'payout.processing')->sole();
        $this->assertSame(['success', $this->super->id, 'organizer', $this->orgA->id], [$processing->result, $processing->actor_user_id, $processing->resource_type, $processing->resource_id]);
        $this->assertEquals(['payout_request_id' => $payout->id, 'amount_minor' => 500000, 'currency' => 'BDT', 'status' => 'processing'], $processing->metadata);
        $sent = AuditLog::query()->where('action', 'payout.sent')->sole();
        $this->assertSame(['success', $granted->id, 'organizer', $this->orgA->id], [$sent->result, $sent->actor_user_id, $sent->resource_type, $sent->resource_id]);
        $this->assertEquals(['payout_request_id' => $payout->id, 'amount_minor' => 500000, 'currency' => 'BDT', 'status' => 'sent'], $sent->metadata);
    }

    public function test_any_other_transition_is_a_422_and_changes_nothing(): void
    {
        $payout = $this->created($this->hostA);
        $snapshot = fn () => DB::table('payout_requests')->where('id', $payout->id)->first(['status', 'processed_at', 'sent_at', 'processed_by', 'updated_at']);

        // pending -> sent directly is refused: it must go through processing.
        $before = $snapshot();
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$payout->id}/sent")
            ->assertStatus(422)->assertJsonValidationErrors('payout_request');
        $this->assertEquals($before, $snapshot());
        $this->assertSame('pending', $payout->fresh()->status);
        $this->assertSame(0, AuditLog::query()->whereIn('action', ['payout.processing', 'payout.sent'])->count());

        // processing -> processing again.
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$payout->id}/processing")->assertOk();
        $this->travel(5)->minutes();
        $before = $snapshot();
        $this->as($this->user(Role::SUPER_ADMIN))->postJson("/api/admin/payout-requests/{$payout->id}/processing")
            ->assertStatus(422)->assertJsonValidationErrors('payout_request');
        $this->assertEquals($before, $snapshot(), 'the first admin and the first time stay');

        // sent -> anything.
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$payout->id}/sent")->assertOk();
        $this->travel(5)->minutes();
        $before = $snapshot();
        foreach (['processing', 'sent'] as $step) {
            $this->as($this->super)->postJson("/api/admin/payout-requests/{$payout->id}/{$step}")
                ->assertStatus(422)->assertJsonValidationErrors('payout_request');
        }
        $this->assertEquals($before, $snapshot());
        $this->assertSame('sent', $payout->fresh()->status);
        $this->assertSame(1, AuditLog::query()->where('action', 'payout.processing')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'payout.sent')->count());

        // There is no other step to call.
        foreach (['pending', 'rejected', 'cancel', 'approve'] as $step) { // Brief N: reject/disburse are real steps now
            $this->as($this->super)->postJson("/api/admin/payout-requests/{$payout->id}/{$step}")->assertNotFound();
        }
        $this->as($this->super)->postJson('/api/admin/payout-requests/not-a-uuid/processing')->assertNotFound();
        $this->as($this->super)->postJson('/api/admin/payout-requests/'.Str::uuid().'/sent')->assertNotFound();
    }

    public function test_non_admins_get_403_on_every_admin_endpoint(): void
    {
        $payout = $this->created($this->hostA);
        $plainAdmin = $this->user(Role::ADMIN);
        // The refund grant is not the payout grant.
        $refundAdmin = $this->user(Role::ADMIN, null, ['orders.refund', 'admin.activity.view']);

        foreach ([$this->user(Role::CUSTOMER), $this->user(Role::STAFF), $this->hostA, $this->hostB, $plainAdmin, $refundAdmin] as $u) {
            $this->as($u)->getJson('/api/admin/payout-requests')->assertForbidden();
            $this->as($u)->getJson("/api/admin/payout-requests/{$payout->id}")->assertForbidden();
            $this->as($u)->postJson("/api/admin/payout-requests/{$payout->id}/processing")->assertForbidden();
            $this->as($u)->postJson("/api/admin/payout-requests/{$payout->id}/sent")->assertForbidden();
            // No difference between a real id and an unknown one for someone who may not look.
            $this->as($u)->getJson('/api/admin/payout-requests/'.Str::uuid())->assertForbidden();
        }
        $this->assertSame('pending', $payout->fresh()->status);
        $this->assertSame(0, AuditLog::query()->whereIn('action', ['payout.processing', 'payout.sent'])->count());

        $denied = AuditLog::query()->where('action', 'admin.payout_request')->where('actor_user_id', $plainAdmin->id)->get();
        $this->assertCount(5, $denied);
        $this->assertTrue($denied->every(fn ($l) => $l->result === 'denied' && $l->metadata['reason'] === 'missing_permission'));
        $this->assertContains('payout-requests.processing', $denied->pluck('metadata.action')->all());

        // Admin with the explicit platform-wide grant: allowed (same grant style as the refund queue).
        $granted = $this->user(Role::ADMIN, null, ['payouts.manage']);
        $this->as($granted)->getJson('/api/admin/payout-requests')->assertOk()->assertJsonPath('meta.total', 1);
        $this->as($granted)->getJson("/api/admin/payout-requests/{$payout->id}")->assertOk()->assertJsonPath('data.details', self::DETAILS);
        $this->as($granted)->postJson("/api/admin/payout-requests/{$payout->id}/processing")->assertOk();
    }

    public function test_the_payout_grant_is_assignable_to_an_admin_but_the_organizer_permission_is_not(): void
    {
        $target = User::factory()->create();
        $this->as($this->super)->postJson("/api/admin/users/{$target->id}/roles", [
            'action' => 'assign', 'role' => Role::ADMIN, 'permissions' => ['payouts.request'],
        ])->assertStatus(422);
        $this->as($target)->getJson('/api/admin/payout-requests')->assertForbidden();

        $this->as($this->super)->postJson("/api/admin/users/{$target->id}/roles", [
            'action' => 'assign', 'role' => Role::ADMIN, 'permissions' => ['payouts.manage'],
        ])->assertSuccessful();
        $this->as($target)->getJson('/api/admin/payout-requests')->assertOk();
        // The grant manages payouts; it does not let the admin file one.
        $this->ask($target, ['event_id' => $this->eventA->id])->assertForbidden();
    }

    public function test_guests_get_401_everywhere(): void
    {
        $payout = $this->created($this->hostA);

        $this->guest()->postJson('/api/organizer/payout-requests', ['amount_minor' => 500000, 'method' => 'bKash'])->assertUnauthorized();
        $this->guest()->getJson('/api/organizer/payout-requests')->assertUnauthorized();
        $this->guest()->getJson('/api/admin/payout-requests')->assertUnauthorized();
        $this->guest()->getJson("/api/admin/payout-requests/{$payout->id}")->assertUnauthorized();
        $this->guest()->postJson("/api/admin/payout-requests/{$payout->id}/processing")->assertUnauthorized();
        $this->guest()->postJson("/api/admin/payout-requests/{$payout->id}/sent")->assertUnauthorized();
        $this->assertSame(1, PayoutRequest::query()->count());
        $this->assertSame('pending', $payout->fresh()->status);
    }

    // ------------------------------------------------------------------ history

    public function test_requested_processing_and_sent_show_under_money_in_the_organizer_history(): void
    {
        $payout = $this->created($this->hostA, ['amount_minor' => 1250000]);
        $this->travel(1)->minutes();
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$payout->id}/processing")->assertOk();
        $this->travel(1)->minutes();
        $this->as($this->super)->postJson("/api/admin/payout-requests/{$payout->id}/sent")->assertOk();
        $this->created($this->hostB, ['amount_minor' => 99900]);

        $res = $this->as($this->hostA)->getJson('/api/organizer/history?group=money&per_page=100')->assertOk();
        $rows = collect($res->json('data'));
        $this->assertSame(['payout.sent', 'payout.processing', 'payout.requested'], $rows->pluck('action')->all());
        $this->assertSame(['money'], $rows->pluck('category')->unique()->all());
        $this->assertSame([1250000], $rows->pluck('amount_minor')->unique()->all());
        $this->assertSame(['BDT'], $rows->pluck('currency')->unique()->all());
        $this->assertSame(['BDT 12,500.00'], $rows->pluck('amount')->unique()->all());
        $this->assertSame(['Sent', 'Processing', 'Pending'], $rows->pluck('status')->all());
        $this->assertSame(['Payout request sent.', 'Payout request processing.', 'Payout request requested.'], $rows->pluck('summary')->all());
        $this->assertSame(['Platform Admin', 'Platform Admin', $this->hostA->name], $rows->pluck('actor')->all());

        // They are in the unfiltered history too, and only the owning organizer sees them.
        $all = collect($this->as($this->hostA)->getJson('/api/organizer/history?per_page=100')->assertOk()->json('data'));
        $this->assertSame(3, $all->filter(fn ($r) => str_starts_with($r['action'], 'payout.'))->count());
        $other = collect($this->as($this->hostB)->getJson('/api/organizer/history?group=money&per_page=100')->assertOk()->json('data'));
        $this->assertSame([['payout.requested', 99900]], $other->map(fn ($r) => [$r['action'], $r['amount_minor']])->all());

        // The account details never reach the history, its CSV export, the raw activity feed or the audit table.
        $csv = $this->as($this->hostA)->get('/organizer/history.csv?group=money', ['Accept' => 'application/json'])->assertOk()->streamedContent();
        $this->assertStringContainsString('Payout request sent.', $csv);
        $activity = $this->as($this->super)->getJson('/api/admin/activity?per_page=100')->assertOk()->getContent();
        $audit = json_encode(DB::table('audit_logs')->get()->all());
        foreach ([$res->getContent(), $csv, $activity, $audit] as $haystack) {
            $this->assertStringNotContainsString('01711-000111', $haystack);
            $this->assertStringNotContainsString('01711000111', $haystack, 'the method is not audited either');
        }
    }

    // ------------------------------------------------------------------ database + page

    public function test_the_database_refuses_a_zero_amount_and_a_send_that_skipped_processing(): void
    {
        $payout = $this->created($this->hostA);

        try {
            DB::table('payout_requests')->where('id', $payout->id)->update(['amount_minor' => 0]);
            $this->fail('A zero amount should be refused by the database.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_payout_requests_amount_positive', $e->getMessage());
        }
        try {
            DB::table('payout_requests')->where('id', $payout->id)->update(['status' => 'sent', 'sent_at' => now()]);
            $this->fail('sent_at without processed_at should be refused by the database.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_payout_requests_sent_after_processing', $e->getMessage());
        }
        $this->assertSame(['pending', 500000], [$payout->fresh()->status, $payout->fresh()->amount_minor]);
    }

    public function test_the_admin_page_renders_the_shell_with_no_data_in_it(): void
    {
        $this->created($this->hostA);

        $res = $this->guest()->get('/payout-requests')->assertOk();
        $html = $res->getContent();
        $this->assertStringContainsString('id="loginForm"', $html);
        // PATCH-13: an anonymous visitor gets the login shell only; the table comes with an admin's bearer token.
        $this->assertStringNotContainsString('id="payoutTable"', $html, 'no panel markup in the anonymous shell');
        $signedIn = $this->panelPage('/payout-requests', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        $this->assertStringContainsString('id="payoutTable"', $signedIn);
        $this->assertStringNotContainsString('Dhaka Live', $signedIn, 'the panel markup holds no data either: it comes from the API');
        $this->assertStringNotContainsString('01711', $signedIn);
        $this->assertStringContainsString('/payout-assets/payout-requests.js', $html);
        $this->assertStringContainsString('/payout-assets/payout-requests.css', $html);
        $this->assertStringContainsString('Forgot your password?', $html);
        $this->assertStringNotContainsString('Dhaka Live', $html);
        $this->assertStringNotContainsString('01711', $html);
        $this->assertStringContainsString("script-src 'self'", $res->headers->get('Content-Security-Policy'));
        $this->assertSame('DENY', $res->headers->get('X-Frame-Options'));
        $this->assertNull($res->headers->get('Set-Cookie'), 'no session or cookie on the shell');

        $js = file_get_contents(public_path('payout-assets/payout-requests.js'));
        $this->assertStringContainsString("'/admin/payout-requests'", $js);
        $this->assertStringContainsString("'processing'", $js);
        $this->assertStringContainsString("'disburse'", $js);
        $this->assertStringContainsString("'reject'", $js);
        $this->assertStringNotContainsString('/organizer/payout-requests', $js, 'admin page only; the organizer page is Phase 3');
        $this->assertDoesNotMatchRegularExpression('/(localStorage|sessionStorage)\s*\./', $js);
        $this->assertFileExists(public_path('payout-assets/payout-requests.css'));
    }
}
