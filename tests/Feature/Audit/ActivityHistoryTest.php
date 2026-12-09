<?php

namespace Tests\Feature\Audit;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\ActivityQuery;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/** OD-027: Event Host activity history. Organizer A must never see organizer B's rows, by any route or filter. */
class ActivityHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $hostA;

    private User $hostB;

    private Event $eventA;

    private Event $eventB;

    private string $orgA;

    private string $orgB;

    private string $deviceA;

    private string $orderB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->superAdmin = $this->user(Role::SUPER_ADMIN);

        [$this->eventA, , $typeA] = $this->publishedEvent($a = $this->organizer('Host A'));
        [$this->eventB, , $typeB] = $this->publishedEvent($b = $this->organizer('Host B'));
        [$this->orgA, $this->orgB] = [$a->id, $b->id];
        $this->hostA = $this->user(Role::ORGANIZER, $a->id);
        $this->hostB = $this->user(Role::ORGANIZER, $b->id);

        // Organizer A: an edit, a gate, a device request approved by the platform, a sale.
        $this->as($this->hostA)->patchJson("/api/organizer/events/{$this->eventA->id}", ['title' => 'A edited'])->assertOk();
        $this->as($this->hostA)->postJson("/api/organizer/events/{$this->eventA->id}/gates", ['name' => 'North'])->assertCreated();
        $this->deviceA = $this->as($this->hostA)->postJson('/api/admin/devices', ['name' => 'A scanner', 'organizer_id' => $this->orgA])->assertCreated()->json('data.id');
        $this->as($this->superAdmin)->postJson("/api/admin/devices/{$this->deviceA}/approve")->assertOk();
        $this->paidTicket($typeA);

        // Organizer B: an edit, a sale, a refund.
        $this->as($this->hostB)->patchJson("/api/organizer/events/{$this->eventB->id}", ['title' => 'B edited'])->assertOk();
        [$ticketB] = $this->paidTicket($typeB);
        $this->orderB = Order::find($ticketB->order_id)->public_code;
        $this->as($this->hostB)->postJson("/api/organizer/events/{$this->eventB->id}/orders/{$this->orderB}/refund", ['reason' => 'B refund'])->assertOk();

        // A user-resource row about host A (a FAILED login — a failed access attempt, still recorded):
        // never shown to organizers. (Follow-up item 2: successful logins are no longer recorded at all.)
        $this->postJson('/api/auth/login', ['email' => $this->hostA->email, 'password' => 'wrong-password'])->assertUnauthorized();
        $this->app['auth']->forgetGuards();
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    /** Every row's resource id, plus the event ids it resolved to. */
    private function ids(TestResponse $r): array
    {
        return collect($r->json('data'))->flatMap(fn ($row) => [$row['resource_id'], $row['event_id']])->filter()->unique()->values()->all();
    }

    /** All ids belonging to organizer B (events, orders, payments, tickets, the organizer). */
    private function idsOfB(): array
    {
        $orders = DB::table('orders')->where('event_id', $this->eventB->id)->pluck('id');

        return collect([$this->orgB, $this->eventB->id])
            ->merge($orders)
            ->merge(DB::table('payments')->whereIn('order_id', $orders)->pluck('id'))
            ->merge(DB::table('tickets')->where('event_id', $this->eventB->id)->pluck('id'))
            ->merge(DB::table('gates')->where('event_id', $this->eventB->id)->pluck('id'))
            ->all();
    }

    public function test_organizer_sees_only_own_rows_including_through_every_filter(): void
    {
        $res = $this->as($this->hostA)->getJson('/api/organizer/activity?per_page=100')->assertOk();
        $actions = collect($res->json('data'))->pluck('action');
        $this->assertTrue($actions->contains('event.updated'));
        $this->assertTrue($actions->contains('gate.created'));
        $this->assertTrue($actions->contains('device.registered'));
        $this->assertTrue($actions->contains('device.approved'));
        // Brief F point 21: order-created and payment-succeeded are no longer kept in the log.
        $this->assertFalse($actions->contains('order.created'));
        $this->assertFalse($actions->contains('payment.succeeded'));
        $this->assertFalse($actions->contains('tickets.issued'));
        $this->assertFalse($actions->contains('order.refunded'), 'B refunded, not A');
        $this->assertFalse($actions->contains('auth.login'), 'user-resource rows are hidden from organizers');
        $this->assertEmpty(array_intersect($this->ids($res), $this->idsOfB()));
        $this->assertNotContains('user', collect($res->json('data'))->pluck('resource_type')->all());

        // Filters can only narrow the caller's own scope; none of them reaches B.
        foreach ([
            'event_id='.$this->eventB->id,
            'actor_user_id='.$this->hostB->id,
            'action=order.refunded',
            'approvals=1&action=order.refunded',
            'resource_type=order',
            'resource_type=organizer',
            'resource_type=user',
            'result=success&per_page=100',
        ] as $qs) {
            $r = $this->as($this->hostA)->getJson("/api/organizer/activity?{$qs}")->assertOk();
            $this->assertEmpty(array_intersect($this->ids($r), $this->idsOfB()), $qs);
            $this->assertNotContains('user', collect($r->json('data'))->pluck('resource_type')->all(), $qs);
        }
        $this->as($this->hostA)->getJson('/api/organizer/activity?event_id='.$this->eventB->id)->assertJsonCount(0, 'data');
        $this->as($this->hostA)->getJson('/api/organizer/activity?actor_user_id='.$this->hostB->id)->assertJsonCount(0, 'data');

        // And the other way round.
        $b = $this->as($this->hostB)->getJson('/api/organizer/activity?per_page=100')->assertOk();
        $this->assertContains('order.refunded', collect($b->json('data'))->pluck('action')->all());
        $this->assertNotContains($this->deviceA, $this->ids($b));
        $this->assertNotContains($this->eventA->id, $this->ids($b));
    }

    public function test_device_approval_shows_in_the_organizers_history_with_actor_action_result_and_time(): void
    {
        $row = collect($this->as($this->hostA)->getJson('/api/organizer/activity?action=device.approved')->assertOk()->json('data'))->sole();

        $this->assertSame('device.approved', $row['action']);
        $this->assertSame('success', $row['result']);
        $this->assertTrue($row['is_approval']);
        $this->assertSame(['id' => $this->superAdmin->id, 'name' => $this->superAdmin->name], $row['actor']);
        $this->assertSame(['device', $this->deviceA], [$row['resource_type'], $row['resource_id']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $row['created_at']);
        $this->assertArrayNotHasKey('email', $row['actor']);
        $this->assertArrayNotHasKey('ip_address', $row);
        $this->assertArrayNotHasKey('organizer_id', $row, 'organizer rows are already scoped; organizer_id is admin-only');
    }

    public function test_approval_filter_and_flag_use_only_recorded_actions(): void
    {
        foreach (ActivityQuery::APPROVAL_ACTIONS as $action) {
            $this->assertTrue(
                (bool) preg_match('/record\(\s*\''.preg_quote($action, '/').'\'/', $this->appSource()),
                "{$action} is not recorded by AuditLogger anywhere in app/",
            );
        }

        $rows = collect($this->as($this->hostA)->getJson('/api/organizer/activity?approvals=1&per_page=100')->assertOk()->json('data'));
        $this->assertSame(['device.approved'], $rows->pluck('action')->unique()->values()->all());
        $this->assertTrue($rows->every(fn ($r) => $r['is_approval']));

        $general = collect($this->as($this->hostA)->getJson('/api/organizer/activity?action=gate.created,event.updated')->json('data'));
        $this->assertEqualsCanonicalizing(['gate.created', 'event.updated'], $general->pluck('action')->all());
        $this->assertFalse($general->contains(fn ($r) => $r['is_approval']));
    }

    public function test_per_event_history_is_404_for_anyone_elses_event(): void
    {
        $own = $this->as($this->hostA)->getJson("/api/organizer/events/{$this->eventA->id}/activity?per_page=100")->assertOk();
        $this->assertTrue(collect($own->json('data'))->every(fn ($r) => $r['event_id'] === $this->eventA->id));
        // Brief F point 21: payment-succeeded rows are no longer kept, so no 'payment'-resource rows
        // remain in this fixture (a callback rejection would still appear as one).
        $this->assertEqualsCanonicalizing(
            ['event', 'gate', 'order'],
            collect($own->json('data'))->pluck('resource_type')->unique()->values()->all(),
        );
        $this->assertSame($this->eventA->public_code, $own->json('data.0.event_code'));

        $this->as($this->hostA)->getJson("/api/organizer/events/{$this->eventB->id}/activity")->assertNotFound();
        $this->as($this->hostA)->getJson('/api/organizer/events/'.Str::uuid().'/activity')->assertNotFound();
        $this->as($this->hostA)->getJson('/api/organizer/events/'.$this->eventB->public_code.'/activity')->assertNotFound();
        $this->as($this->hostB)->getJson("/api/organizer/events/{$this->eventA->id}/activity")->assertNotFound();
        $this->assertDatabaseHas('audit_logs', ['action' => 'organizer.access_denied', 'actor_user_id' => $this->hostA->id, 'resource_id' => $this->eventB->id]);

        $this->as($this->user(Role::CUSTOMER))->getJson("/api/organizer/events/{$this->eventA->id}/activity")->assertNotFound();
    }

    public function test_customers_staff_and_admins_without_the_grant_get_403(): void
    {
        foreach ([$this->user(Role::CUSTOMER), $this->user(Role::STAFF), $this->user(Role::ADMIN, null, ['devices.manage', 'orders.view'])] as $u) {
            $this->as($u)->getJson('/api/organizer/activity')->assertForbidden();
            $this->as($u)->getJson('/api/admin/activity')->assertForbidden();
        }
        $this->as($this->hostA)->getJson('/api/admin/activity')->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.activity_list', 'result' => 'denied', 'actor_user_id' => $this->hostA->id]);
        // Unauthenticated access to all three routes is covered by RouteProtectionTest.
    }

    public function test_organizer_role_with_no_organizer_in_scope_gets_an_empty_list(): void
    {
        config(['tickabo.role_permissions.organizer' => array_values(array_diff(config('tickabo.role_permissions.organizer'), ['activity.view']))]);

        $this->as($this->hostA)->getJson('/api/organizer/activity')->assertOk()->assertExactJson([
            'data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 0],
        ]);
    }

    public function test_admin_with_the_grant_sees_platform_wide_history_and_can_filter_by_organizer(): void
    {
        $admin = $this->user(Role::ADMIN, null, ['admin.activity.view']);
        $all = $this->as($admin)->getJson('/api/admin/activity?per_page=100')->assertOk();
        $actions = collect($all->json('data'))->pluck('action');
        foreach (['device.approved', 'order.refunded', 'auth.login', 'event.updated'] as $a) {
            $this->assertTrue($actions->contains($a), $a);
        }
        $this->assertSame(DB::table('audit_logs')->count(), $all->json('meta.total'));

        $onlyB = collect($this->as($admin)->getJson("/api/admin/activity?organizer_id={$this->orgB}&per_page=100")->assertOk()->json('data'));
        $this->assertNotEmpty($onlyB);
        $this->assertTrue($onlyB->every(fn ($r) => $r['organizer_id'] === $this->orgB));
        $this->assertTrue($onlyB->contains(fn ($r) => $r['action'] === 'order.refunded' && $r['is_approval']));

        $this->as($this->superAdmin)->getJson('/api/admin/activity')->assertOk();

        // The grant is assignable through the normal admin role endpoint (ADMIN_GRANTABLE).
        $target = User::factory()->create();
        $this->as($this->superAdmin)->postJson("/api/admin/users/{$target->id}/roles", ['action' => 'assign', 'role' => Role::ADMIN, 'permissions' => ['admin.activity.view']])->assertSuccessful();
        $this->as($target->fresh())->getJson('/api/admin/activity')->assertOk();
    }

    public function test_filters_and_pagination(): void
    {
        $total = $this->as($this->hostA)->getJson('/api/organizer/activity')->assertOk()->json('meta.total');
        $this->assertGreaterThan(4, $total);

        $p1 = $this->as($this->hostA)->getJson('/api/organizer/activity?per_page=2')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.per_page', 2)->assertJsonPath('meta.total', $total)->assertJsonPath('meta.current_page', 1);
        $p2 = $this->as($this->hostA)->getJson('/api/organizer/activity?per_page=2&page=2')->assertOk()->assertJsonPath('meta.current_page', 2);
        $this->assertEmpty(array_intersect(collect($p1->json('data'))->pluck('id')->all(), collect($p2->json('data'))->pluck('id')->all()));
        $this->assertSame(20, $this->as($this->hostA)->getJson('/api/organizer/activity')->json('meta.per_page'));

        // Newest first.
        $times = collect($this->as($this->hostA)->getJson('/api/organizer/activity?per_page=100')->json('data'))->pluck('created_at')->all();
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times);

        $this->as($this->hostA)->getJson('/api/organizer/activity?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->as($this->hostA)->getJson('/api/organizer/activity?resource_type=everything')->assertUnprocessable();
        $this->as($this->hostA)->getJson('/api/organizer/activity?action=DROP%20TABLE')->assertUnprocessable();
        $this->as($this->hostA)->getJson('/api/organizer/activity?result=maybe')->assertUnprocessable();
        $this->as($this->hostA)->getJson('/api/organizer/activity?event_id=EV-123')->assertUnprocessable();

        $gates = collect($this->as($this->hostA)->getJson('/api/organizer/activity?resource_type=gate')->json('data'));
        $this->assertSame(['gate.created'], $gates->pluck('action')->all());

        $byActor = collect($this->as($this->hostA)->getJson('/api/organizer/activity?actor_user_id='.$this->hostA->id.'&per_page=100')->json('data'));
        $this->assertNotEmpty($byActor);
        $this->assertTrue($byActor->every(fn ($r) => $r['actor']['id'] === $this->hostA->id));

        $eventFilter = collect($this->as($this->hostA)->getJson('/api/organizer/activity?event_id='.$this->eventA->id.'&per_page=100')->json('data'));
        $this->assertTrue($eventFilter->every(fn ($r) => $r['event_id'] === $this->eventA->id));
        $this->assertFalse($eventFilter->contains(fn ($r) => $r['resource_type'] === 'device'));

        // Time window. A date-only "to" covers the whole UTC day.
        $today = now('UTC')->toDateString();
        $this->as($this->hostA)->getJson("/api/organizer/activity?from={$today}&to={$today}")->assertJsonPath('meta.total', $total);
        $this->as($this->hostA)->getJson('/api/organizer/activity?to='.now('UTC')->subDay()->toDateString())->assertJsonPath('meta.total', 0);
        $this->as($this->hostA)->getJson('/api/organizer/activity?from='.urlencode(now('UTC')->addMinute()->toIso8601String()))->assertJsonPath('meta.total', 0);

        $denied = $this->as($this->hostA)->getJson('/api/organizer/activity?result=denied')->assertOk();
        $this->assertTrue(collect($denied->json('data'))->every(fn ($r) => $r['result'] === 'denied'));
    }

    public function test_metadata_is_redacted_again_on_read(): void
    {
        // A row written without the logger (e.g. before a redaction rule existed).
        AuditLog::create(['action' => 'gate.updated', 'result' => 'success', 'resource_type' => 'gate',
            'resource_id' => DB::table('gates')->where('event_id', $this->eventA->id)->value('id'),
            'metadata' => ['name' => 'East', 'api_secret' => 'leak', 'nested' => ['access_token' => 'leak', 'ok' => 1]]]);

        $row = collect($this->as($this->hostA)->getJson('/api/organizer/activity?action=gate.updated')->json('data'))->sole();
        $this->assertSame(['name' => 'East', 'nested' => ['ok' => 1]], $row['metadata']);
    }

    public function test_history_is_append_only_and_reading_it_writes_nothing(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'activity')) {
                $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
            }
        }
        $id = DB::table('audit_logs')->value('id');
        foreach (['patchJson', 'putJson', 'deleteJson', 'postJson'] as $verb) {
            $this->as($this->superAdmin)->{$verb}('/api/admin/activity/'.$id)->assertStatus(404);
            $this->as($this->superAdmin)->{$verb}('/api/admin/activity')->assertStatus(405);
        }

        $before = DB::table('audit_logs')->count();
        $this->as($this->hostA)->getJson('/api/organizer/activity')->assertOk();
        $this->as($this->hostA)->getJson("/api/organizer/events/{$this->eventA->id}/activity")->assertOk();
        $this->as($this->superAdmin)->getJson('/api/admin/activity')->assertOk();
        $this->assertSame($before, DB::table('audit_logs')->count(), 'successful reads are not re-audited');

        $log = AuditLog::query()->firstOrFail();
        $this->expectException(LogicException::class);
        $log->update(['result' => 'denied']);
    }

    public function test_audit_rows_cannot_be_deleted_through_the_model(): void
    {
        $this->expectException(LogicException::class);
        AuditLog::query()->firstOrFail()->delete();
    }

    private function appSource(): string
    {
        static $src;
        if ($src === null) {
            $src = '';
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'))) as $f) {
                if ($f->isFile() && $f->getExtension() === 'php') {
                    $src .= file_get_contents($f->getPathname());
                }
            }
        }

        return $src;
    }
}
