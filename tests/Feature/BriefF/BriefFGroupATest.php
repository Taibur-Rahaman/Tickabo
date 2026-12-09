<?php

namespace Tests\Feature\BriefF;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Orders\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * Brief F Group A (reporting/data): points 1, 6, 13, 19, 21.
 * Every number comes from real rows built in the test; no demo data.
 */
class BriefFGroupATest extends TestCase
{
    use BuildsTickabo;
    use RefreshDatabase;

    // ---- Point 1: analytics — day-wise + event-wise, real numbers only ----

    public function test_organizer_sales_narrows_to_one_event_and_analytics_is_event_wise(): void
    {
        $org = $this->organizer('Alpha');
        [$eventA, , $typeA] = $this->publishedEvent($org, 100, 250000);
        $this->paidTicket($typeA);
        [$eventB, , $typeB] = $this->publishedEvent($org, 100, 100000);
        $this->paidTicket($typeB);

        $organizer = $this->user(Role::ORGANIZER, $org->id);

        // Day-wise, all events: both paid orders land in the total.
        $all = $this->actingAs($organizer, 'sanctum')->getJson('/api/organizer/sales?days=7')->assertOk();
        $this->assertSame(350000, $all->json('data.total_minor'));

        // Day-wise, one event: only that event's sales.
        $one = $this->actingAs($organizer, 'sanctum')->getJson('/api/organizer/sales?days=7&event='.$eventA->id)->assertOk();
        $this->assertSame(250000, $one->json('data.total_minor'));
        $this->assertSame($eventA->id, $one->json('data.event_id'));
        $this->assertTrue(collect($one->json('data.categories'))->every(fn ($c) => $c['event']['id'] === $eventA->id));

        // Another organizer's event is refused, an unknown event is rejected.
        $other = $this->organizer('Bravo');
        [, , $typeOther] = $this->publishedEvent($other, 100, 100000);
        $otherEvent = \App\Modules\Events\Models\Event::query()->where('organizer_id', $other->id)->firstOrFail();
        $this->actingAs($organizer, 'sanctum')->getJson('/api/organizer/sales?days=7&event='.$otherEvent->id)->assertForbidden();
        $this->actingAs($organizer, 'sanctum')->getJson('/api/organizer/sales?days=7&event='.(string) \Illuminate\Support\Str::uuid())->assertUnprocessable();

        // Event-wise: one row per own event, with real revenue; the other organizer's event is absent.
        $res = $this->actingAs($organizer, 'sanctum')->getJson('/api/organizer/analytics?per_page=50')->assertOk();
        $this->assertSame('event', $res->json('view'));
        $rows = collect($res->json('data'))->keyBy('event.code');
        $this->assertSame(250000, $rows[$eventA->public_code]['revenue_minor']);
        $this->assertSame(1, $rows[$eventA->public_code]['orders_paid']);
        $this->assertSame(100000, $rows[$eventB->public_code]['revenue_minor']);
        $this->assertFalse($rows->has($otherEvent->public_code));

        // A customer may not read organizer analytics at all.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')->getJson('/api/organizer/analytics')->assertForbidden();
    }

    // ---- Points 1/6: stats carry the total order count; orders filter by event ----

    public function test_organizer_stats_orders_total_and_orders_event_filter(): void
    {
        $org = $this->organizer('Alpha');
        [$eventA, , $typeA] = $this->publishedEvent($org, 100, 250000);
        $this->paidTicket($typeA);
        $customer = $this->user(Role::CUSTOMER);
        $this->order($customer, $typeA, 1); // pending
        [$eventB, , $typeB] = $this->publishedEvent($org, 100, 100000);
        $this->order($customer, $typeB, 1); // pending

        $organizer = $this->user(Role::ORGANIZER, $org->id);
        $stats = $this->actingAs($organizer, 'sanctum')->getJson('/api/organizer/stats')->assertOk()->json('data');
        $this->assertSame(3, $stats['orders_total'], 'badge count: every order, not just paid ones');
        $this->assertSame(1, $stats['orders_paid']);

        $all = $this->actingAs($organizer, 'sanctum')->getJson('/api/organizer/orders?per_page=50')->assertOk();
        $this->assertSame(3, $all->json('meta.total'));
        $onlyA = $this->actingAs($organizer, 'sanctum')->getJson('/api/organizer/orders?event='.$eventA->id.'&per_page=50')->assertOk();
        $this->assertSame(2, $onlyA->json('meta.total'));
        $this->assertTrue(collect($onlyA->json('data'))->every(fn ($o) => $o['event']['id'] === $eventA->id));
    }

    // ---- Point 13: admin orders — event + date filters, summary matches the rows ----

    public function test_admin_orders_event_and_date_filters_and_summary_matches_rows(): void
    {
        $alpha = $this->organizer('Alpha');
        [$eventA, , $typeA] = $this->publishedEvent($alpha, 100, 250000);
        $this->paidTicket($typeA); // 250000 paid
        $this->paidTicket($typeA); // 250000 paid
        $this->order($this->user(Role::CUSTOMER), $typeA, 1); // pending

        $bravo = $this->organizer('Bravo');
        [, , $typeB] = $this->publishedEvent($bravo, 100, 100000);
        $this->paidTicket($typeB); // 100000 paid

        $super = $this->user(Role::SUPER_ADMIN);

        // Unfiltered: the summary agrees with the rows.
        $all = $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?per_page=50')->assertOk();
        $this->assertSame(4, $all->json('meta.total'));
        $this->assertSame(
            ['orders' => 4, 'orders_paid' => 3, 'gross_minor' => 600000, 'tickets' => 4],
            $all->json('summary'));
        $this->assertSame(600000, collect($all->json('data'))->where('status', 'paid')->sum('total_minor'));

        // Organizer filter: the summary follows the rows (the old organizer_totals still cover
        // every organizer — that is what feeds the dropdown — and the summary is what must match).
        $onlyA = $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?organizer_id='.$alpha->id.'&per_page=50')->assertOk();
        $this->assertSame(3, $onlyA->json('meta.total'));
        $this->assertSame(['orders' => 3, 'orders_paid' => 2, 'gross_minor' => 500000, 'tickets' => 3], $onlyA->json('summary'));
        $this->assertCount(2, $onlyA->json('organizer_totals'));

        // Event filter: only that event's orders, summary to match.
        $onlyEvent = $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?event_id='.$eventA->id.'&per_page=50')->assertOk();
        $this->assertSame(3, $onlyEvent->json('meta.total'));
        $this->assertSame(500000, $onlyEvent->json('summary.gross_minor'));

        // Date filter: today covers everything; a far-future from-date covers nothing.
        $today = now('UTC')->format('Y-m-d');
        $dated = $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?from='.$today.'&to='.$today.'&per_page=50')->assertOk();
        $this->assertSame(4, $dated->json('meta.total'));
        $future = $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?from=2999-01-01&per_page=50')->assertOk();
        $this->assertSame(0, $future->json('meta.total'));
        $this->assertSame(['orders' => 0, 'orders_paid' => 0, 'gross_minor' => 0, 'tickets' => 0], $future->json('summary'));

        // Unknown event / bad date are rejected.
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?event_id='.(string) \Illuminate\Support\Str::uuid())->assertUnprocessable();
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?from=not-a-date')->assertUnprocessable();
    }

    // ---- Point 21: retention — payment fail/success, order-created, tickets.issued are not kept ----

    public function test_activity_log_keeps_security_entries_only(): void
    {
        $org = $this->organizer('Alpha');
        [$event, , $type] = $this->publishedEvent($org, 100, 250000);
        $customer = $this->user(Role::CUSTOMER);
        $this->paidTicket($type, $customer); // writes payment.succeeded + order.created + tickets.issued
        $failedOrder = $this->order($customer, $type, 1);
        $this->payCallback($failedOrder, 'failed')->assertOk(); // writes payment.failed

        $this->assertSame(0, AuditLog::query()->whereIn('action', ['payment.succeeded', 'payment.failed', 'order.created', 'tickets.issued'])->count());

        // The kept side: a failed sign-in, a role change and a callback rejection are still recorded.
        $super = $this->user(Role::SUPER_ADMIN);
        $this->postJson('/api/auth/login', ['email' => $super->email, 'password' => 'wrong-password'])->assertUnauthorized();
        $this->assertSame(1, AuditLog::query()->where('action', 'auth.login')->where('result', 'failure')->count());
        app(AuditLogger::class)->record('admin.role_change', 'success', $super->id, 'user', $customer->id, ['change' => 'assign']);
        app(AuditLogger::class)->record('payment.callback_rejected', 'denied', null, 'payment', null, ['reason' => 'paystation: transaction is not final (successful)']);
        $this->assertSame(1, AuditLog::query()->where('action', 'admin.role_change')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'payment.callback_rejected')->count());

        // …and the kept rows are visible in the admin activity listing with their reason, while rows
        // written before the change are hidden from the listing too.
        AuditLog::create(['action' => 'payment.failed', 'result' => 'failure', 'actor_user_id' => $customer->id, 'resource_type' => 'payment', 'resource_id' => 'x']);
        AuditLog::create(['action' => 'order.created', 'result' => 'success', 'actor_user_id' => $customer->id, 'resource_type' => 'order', 'resource_id' => 'y']);
        $rows = $this->actingAs($super, 'sanctum')->getJson('/api/admin/activity?per_page=100')->assertOk()->json('data');
        $actions = collect($rows)->pluck('action');
        $this->assertFalse($actions->contains('payment.failed'));
        $this->assertFalse($actions->contains('payment.succeeded'));
        $this->assertFalse($actions->contains('order.created'));
        $this->assertFalse($actions->contains('tickets.issued'));
        $this->assertTrue($actions->contains('auth.login'));
        $this->assertTrue($actions->contains('admin.role_change'));
        $this->assertTrue($actions->contains('payment.callback_rejected'));
        $rejected = collect($rows)->firstWhere('action', 'payment.callback_rejected');
        $this->assertSame('paystation: transaction is not final (successful)', $rejected['metadata']['reason']);
    }

    // ---- Point 21: per-user payment counts — own account + admin Users page ----

    public function test_per_user_payment_counts_on_own_account_and_admin_users(): void
    {
        $org = $this->organizer('Alpha');
        [, , $type] = $this->publishedEvent($org, 100, 250000);
        $customer = $this->user(Role::CUSTOMER);
        $this->paidTicket($type, $customer); // succeeded
        $failedOrder = $this->order($customer, $type, 1);
        $this->payCallback($failedOrder, 'failed')->assertOk(); // failed

        // Own account: GET /api/auth/me carries the counts.
        $me = $this->actingAs($customer, 'sanctum')->getJson('/api/auth/me')->assertOk()->json('data');
        $this->assertSame(['failed' => 1, 'succeeded' => 1], $me['payments']);

        // A second customer with no payments reads zeros, not nulls.
        $other = $this->user(Role::CUSTOMER);
        $meOther = $this->actingAs($other, 'sanctum')->getJson('/api/auth/me')->assertOk()->json('data');
        $this->assertSame(['failed' => 0, 'succeeded' => 0], $meOther['payments']);

        // Admin Users page: the same counts per row.
        $super = $this->user(Role::SUPER_ADMIN);
        $users = $this->actingAs($super, 'sanctum')->getJson('/api/admin/users?per_page=50')->assertOk()->json('data');
        $row = collect($users)->firstWhere('id', $customer->id);
        $this->assertSame(1, $row['payments_failed']);
        $this->assertSame(1, $row['payments_succeeded']);
        $rowOther = collect($users)->firstWhere('id', $other->id);
        $this->assertSame(0, $rowOther['payments_failed']);
        $this->assertSame(0, $rowOther['payments_succeeded']);

        // The customer's /account profile carries the counts too.
        $profile = app(\App\Modules\Tickets\Services\CustomerAccount::class)->profile($customer);
        $this->assertSame(1, $profile['payments_failed']);
        $this->assertSame(1, $profile['payments_succeeded']);
    }

    // ---- Point 19: the admin Activity log's first page is server-rendered ----

    public function test_admin_dashboard_server_renders_first_activity_page(): void
    {
        $org = $this->organizer('Alpha');
        [$event, $gate, $type] = $this->publishedEvent($org, 100, 250000);
        $super = $this->user(Role::SUPER_ADMIN);
        app(AuditLogger::class)->record('payment.callback_rejected', 'denied', null, 'payment', null, ['reason' => 'paystation: transaction is not final (successful)']);

        $res = $this->actingAs($super, 'sanctum')->get('/admin');
        $res->assertOk();
        // The mount request carries the token, so the first page is in the HTML itself — no blank table.
        $this->assertStringContainsString('payment.callback_rejected', $res->getContent());
        $this->assertStringContainsString('paystation: transaction is not final (successful)', $res->getContent());
        $this->assertStringContainsString('Page 1 of 1', $res->getContent());
    }
}
