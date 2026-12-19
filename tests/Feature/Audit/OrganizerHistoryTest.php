<?php

namespace Tests\Feature\Audit;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\ActivityQuery;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Audit\Services\HistoryPresenter;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/**
 * Task 17: the organizer's readable history over the OD-027 audit log.
 * Organizer A must never see organizer B's entries: not on the page API, the scan summary or the CSV, through any filter.
 */
class OrganizerHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $hostA;

    private User $hostB;

    private Event $eventA;

    private Event $eventB;

    private Gate $gateA;

    private TicketType $typeA;

    private string $orgA;

    private string $orgB;

    private string $orderB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->superAdmin = $this->user(Role::SUPER_ADMIN);
        $this->superAdmin->forceFill(['name' => 'Platform Admin'])->save();

        [$this->eventA, $this->gateA, $this->typeA] = $this->publishedEvent($a = $this->organizer('Host A'));
        [$this->eventB, , $typeB] = $this->publishedEvent($b = $this->organizer('Host B'));
        $this->eventA->forceFill(['title' => 'Alpha Night'])->save();
        $this->eventB->forceFill(['title' => 'Bravo Fest'])->save();
        [$this->orgA, $this->orgB] = [$a->id, $b->id];
        $this->hostA = $this->user(Role::ORGANIZER, $a->id);
        $this->hostA->forceFill(['name' => 'Anika Host'])->save();
        $this->hostB = $this->user(Role::ORGANIZER, $b->id);
        $this->hostB->forceFill(['name' => 'Bashir Host'])->save();

        // Organizer A: an edit, a gate, a device approved by the platform, a sale.
        $this->as($this->hostA)->patchJson("/api/organizer/events/{$this->eventA->id}", ['venue' => 'Bashundhara'])->assertOk();
        $this->as($this->hostA)->postJson("/api/organizer/events/{$this->eventA->id}/gates", ['name' => 'North'])->assertCreated();
        $device = $this->as($this->hostA)->postJson('/api/admin/devices', ['name' => 'A scanner', 'organizer_id' => $this->orgA])->assertCreated()->json('data.id');
        $this->as($this->superAdmin)->postJson("/api/admin/devices/{$device}/approve")->assertOk();
        $this->paidTicket($this->typeA);

        // Organizer B: a ticket type, a sale, a refund.
        $this->as($this->hostB)->postJson("/api/organizer/events/{$this->eventB->id}/ticket-types", ['name' => 'B VIP', 'price_minor' => 90000, 'total_quantity' => 20])->assertCreated();
        [$ticketB] = $this->paidTicket($typeB);
        $this->orderB = Order::find($ticketB->order_id)->public_code;
        $this->as($this->hostB)->postJson("/api/organizer/events/{$this->eventB->id}/orders/{$this->orderB}/refund", ['reason' => 'B refund'])->assertOk();
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function history(User $u, string $query = ''): TestResponse
    {
        return $this->as($u)->getJson('/api/organizer/history?per_page=100'.($query !== '' ? '&'.$query : ''));
    }

    /** @return list<list<string>> CSV rows without the header, BOM stripped. */
    private function csv(User $u, string $query = ''): array
    {
        $res = $this->as($u)->get('/organizer/history.csv'.($query !== '' ? '?'.$query : ''), ['Accept' => 'application/json'])->assertOk();
        $body = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $lines = array_map(fn ($l) => str_getcsv($l, escape: ''), preg_split('/\r?\n/', trim(substr($body, 3))));
        $this->assertSame(array_values(HistoryPresenter::COLUMNS), array_shift($lines));

        return array_values(array_filter($lines, fn ($l) => $l !== [null] && $l !== ['']));
    }

    public function test_organizer_sees_only_own_history_through_every_route_and_filter(): void
    {
        $entries = collect($this->history($this->hostA)->assertOk()->json('data'));
        $this->assertNotEmpty($entries);
        $this->assertTrue($entries->pluck('action')->contains('event.updated'));
        $this->assertTrue($entries->pluck('action')->contains('gate.created'));
        $this->assertTrue($entries->pluck('action')->contains('device.approved'));
        $this->assertFalse($entries->pluck('action')->contains('order.refunded'), 'B refunded, not A');
        $this->assertFalse($entries->pluck('action')->contains('order.created'), 'customer checkout rows are not history');
        foreach ($entries as $e) {
            $this->assertNotSame($this->eventB->id, $e['event']['id'] ?? null);
        }
        $json = json_encode($entries);
        foreach ([$this->eventB->id, $this->eventB->public_code, 'Bravo Fest', 'B VIP', $this->orderB, 'Bashir Host'] as $needle) {
            $this->assertStringNotContainsString($needle, $json);
        }

        // Every filter only narrows A's own scope.
        foreach (['event_id='.$this->eventB->id] + array_map(fn ($g) => 'group='.$g, ['approvals', 'tickets', 'money', 'staff', 'scans']) as $q) {
            $rows = collect($this->history($this->hostA, $q)->assertOk()->json('data'));
            $this->assertStringNotContainsString($this->eventB->public_code, json_encode($rows), $q);
            $this->assertStringNotContainsString('Bravo Fest', json_encode($rows), $q);
        }
        $this->assertSame([], $this->history($this->hostA, 'event_id='.$this->eventB->id)->json('data'));

        // Scan summary: own events only; B's event id yields nothing.
        $summary = $this->as($this->hostA)->getJson('/api/organizer/history/scan-summary')->assertOk()->json('data');
        $this->assertSame([$this->eventA->id], array_column($summary, 'event_id'));
        $this->assertSame([], $this->as($this->hostA)->getJson('/api/organizer/history/scan-summary?event_id='.$this->eventB->id)->assertOk()->json('data'));

        // CSV: same scope.
        $csv = json_encode($this->csv($this->hostA));
        foreach ([$this->eventB->public_code, 'Bravo Fest', 'B VIP', $this->orderB, 'Bashir Host'] as $needle) {
            $this->assertStringNotContainsString($needle, $csv);
        }
        $this->assertStringContainsString($this->eventA->public_code, $csv);

        // And B sees B, never A.
        $b = json_encode($this->history($this->hostB)->assertOk()->json('data'));
        $this->assertStringContainsString('Bravo Fest', $b);
        $this->assertStringNotContainsString('Alpha Night', $b);
        $this->assertStringNotContainsString('Anika Host', $b);
    }

    public function test_super_admin_sees_platform_wide_history_and_admin_endpoint_is_unchanged(): void
    {
        $json = json_encode($this->history($this->superAdmin)->assertOk()->json('data'));
        $this->assertStringContainsString('Alpha Night', $json);
        $this->assertStringContainsString('Bravo Fest', $json);
        $this->assertCount(2, $this->as($this->superAdmin)->getJson('/api/organizer/history/scan-summary')->assertOk()->json('data'));

        // OD-027 admin endpoint: still platform-wide, raw rows, same shape.
        $rows = $this->as($this->superAdmin)->getJson('/api/admin/activity?per_page=100')->assertOk()->json('data');
        $this->assertArrayHasKey('organizer_id', $rows[0]);
        $this->assertArrayNotHasKey('summary', $rows[0]);
    }

    public function test_others_are_refused_and_guests_are_unauthenticated(): void
    {
        foreach ([$this->user(Role::CUSTOMER), $this->user(Role::STAFF)] as $u) {
            $this->as($u)->getJson('/api/organizer/history')->assertForbidden();
            $this->as($u)->getJson('/api/organizer/history/scan-summary')->assertForbidden();
            $this->as($u)->getJson('/organizer/history.csv')->assertForbidden();
        }
        $this->assertTrue(AuditLog::query()->where('action', 'organizer.access_denied')->where('metadata->action', 'history.export')->exists());

        // An organizer account with no organizer in scope sees an empty history (same rule as OD-027).
        $orphan = $this->user(Role::ORGANIZER, $this->organizer('Empty')->id);
        $this->assertSame([], $this->history($orphan)->assertOk()->json('data'));

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson('/api/organizer/history')->assertUnauthorized();
        $this->getJson('/api/organizer/history/scan-summary')->assertUnauthorized();
        $this->getJson('/organizer/history.csv')->assertUnauthorized();

        $mw = Route::getRoutes()->getByName('organizer.history.csv')->gatherMiddleware();
        $this->assertContains('auth:sanctum', $mw);
        $this->assertContains('active', $mw);
    }

    public function test_quantity_and_price_changes_show_old_to_new(): void
    {
        $type = $this->as($this->hostA)->postJson("/api/organizer/events/{$this->eventA->id}/ticket-types", ['name' => 'Early Bird', 'price_minor' => 50000, 'total_quantity' => 100])
            ->assertCreated()->json('data.id');
        $this->as($this->hostA)->patchJson("/api/organizer/events/{$this->eventA->id}/ticket-types/{$type}", ['total_quantity' => 150, 'price_minor' => 60000])->assertOk();
        $this->as($this->hostA)->patchJson("/api/organizer/events/{$this->eventA->id}/ticket-types/{$type}", ['total_quantity' => 120])->assertOk();

        $rows = collect($this->history($this->hostA, 'group=tickets')->assertOk()->json('data'));
        $this->assertSame(['ticket_type.created', 'ticket_type.updated'], $rows->pluck('action')->unique()->sort()->values()->all());
        $updates = $rows->where('action', 'ticket_type.updated')->values();
        // Newest first.
        $this->assertSame('quantity 150 → 120', $updates[0]['change']);
        $this->assertSame('quantity 100 → 150; price BDT 500.00 → BDT 600.00', $updates[1]['change']);
        $this->assertStringContainsString('"Early Bird"', $updates[1]['summary']);
        $this->assertSame('Anika Host', $updates[1]['actor']);
        $this->assertSame('Ticket change', $updates[1]['type']);

        $csv = $this->csv($this->hostA, 'group=tickets');
        $change = array_search('change', array_keys(HistoryPresenter::COLUMNS), true);
        $this->assertSame('quantity 150 → 120', $csv[0][$change]);
        $this->assertSame('quantity 100 → 150; price BDT 500.00 → BDT 600.00', $csv[1][$change]);
    }

    public function test_complimentary_type_creation_is_in_the_history(): void
    {
        $this->as($this->hostA)->postJson("/api/organizer/events/{$this->eventA->id}/ticket-types", ['name' => 'Press', 'price_minor' => 0, 'total_quantity' => 30])->assertCreated();

        $row = collect($this->history($this->hostA, 'group=tickets')->json('data'))->firstWhere('action', 'ticket_type.created');
        $this->assertSame('Created complimentary ticket type "Press": complimentary (free), 30 tickets.', $row['summary']);
        $this->assertSame($this->eventA->public_code, $row['event']['code']);
        $this->assertSame('Alpha Night', $row['event']['title']);
    }

    public function test_refund_shows_amount_and_status_and_money_filter_reads_payouts_from_the_log(): void
    {
        $rows = collect($this->history($this->hostB, 'group=money')->assertOk()->json('data'));
        $this->assertSame(['order.refunded'], $rows->pluck('action')->all());
        $refund = $rows[0];
        $this->assertSame([50000, 'BDT', 'BDT 500.00', 'Refunded', 'Bashir Host'], [$refund['amount_minor'], $refund['currency'], $refund['amount'], $refund['status'], $refund['actor']]);
        $this->assertStringContainsString($this->orderB, $refund['summary']);
        $this->assertStringContainsString('B refund', $refund['summary']);
        $this->assertTrue($refund['is_approval']);
        $this->assertSame('Bashir Host', $refund['approved_by']);

        // Payout requests (Task 13) are read from the audit log if present; none are invented.
        $this->assertSame([], collect($this->history($this->hostA, 'group=money')->json('data'))->all());
        app(AuditLogger::class)->record('payout.requested', 'success', $this->hostA->id, 'organizer', $this->orgA, ['amount_minor' => 1250000, 'currency' => 'BDT', 'status' => 'pending']);
        app(AuditLogger::class)->record('payout.requested', 'success', $this->hostB->id, 'organizer', $this->orgB, ['amount_minor' => 999, 'currency' => 'BDT', 'status' => 'pending']);
        $payouts = collect($this->history($this->hostA, 'group=money')->json('data'));
        $this->assertCount(1, $payouts);
        $this->assertSame(['payout.requested', 'BDT 12,500.00', 'Pending', 'money'], [$payouts[0]['action'], $payouts[0]['amount'], $payouts[0]['status'], $payouts[0]['category']]);
    }

    public function test_every_approval_shows_who_approved_it_including_gate_code_joins(): void
    {
        // A fresh draft event of A, published by its organizer: event.published is an approval.
        $draft = $this->as($this->hostA)->postJson('/api/organizer/events', [
            'organizer_id' => $this->orgA, 'title' => 'Draft Gig', 'starts_at' => now()->addDays(20)->toIso8601String(), 'ends_at' => now()->addDays(20)->addHours(3)->toIso8601String(),
        ])->assertCreated()->json('data.id');
        $this->as($this->hostA)->postJson("/api/organizer/events/{$draft}/ticket-types", ['name' => 'GA', 'price_minor' => 10000, 'total_quantity' => 10,
            'sale_starts_at' => now()->subHour()->toIso8601String(), 'sale_ends_at' => now()->addDays(19)->toIso8601String()])->assertCreated();
        $this->requestAndApprove($this->hostA, Event::findOrFail($draft));
        $this->bindGates($this->hostA, Event::findOrFail($draft)); // OD-049
        $this->as($this->hostA)->postJson("/api/organizer/events/{$draft}/publish")->assertOk();
        $issued = $this->as($this->hostA)->postJson("/api/organizer/events/{$this->eventA->id}/gate-codes", ['gate_id' => $this->gateA->id])->assertCreated()->json('data');
        $staff = $this->user(Role::CUSTOMER);
        $staff->forceFill(['name' => 'Sumi Staff'])->save();
        $pk = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        $this->as($staff)->postJson('/api/scanner/join', ['code' => $issued['code'], 'public_key' => $pk])->assertCreated();

        $rows = collect($this->history($this->hostA, 'group=approvals')->assertOk()->json('data'));
        $this->assertNotEmpty($rows);
        foreach ($rows as $r) {
            $this->assertContains($r['action'], ActivityQuery::APPROVAL_ACTIONS);
            $this->assertNotEmpty($r['approved_by'], $r['action'].' has no approver');
        }
        $by = fn (string $action) => $rows->firstWhere('action', $action);
        $this->assertSame('Platform Admin', collect($rows)->first(fn ($r) => $r['action'] === 'device.approved' && $r['actor'] === 'Platform Admin')['approved_by']);
        $this->assertSame('Anika Host', $by('event.published')['approved_by']);
        $this->assertSame('Anika Host', $by('gate_code.issued')['approved_by']);
        // The staff member joined (actor) but the organizer approved them by issuing the code.
        $join = $by('staff.assigned');
        $this->assertSame(['Sumi Staff', 'Anika Host'], [$join['actor'], $join['approved_by']]);
        $this->assertSame('Sumi Staff joined gate "Gate A" with a Gate Code.', $join['summary']);
        $auto = $rows->first(fn ($r) => $r['action'] === 'device.approved' && $r['actor'] === 'Sumi Staff');
        $this->assertSame('Anika Host', $auto['approved_by']);

        $staffRows = collect($this->history($this->hostA, 'group=staff')->json('data'))->pluck('action')->unique()->all();
        $this->assertContains('gate_code.issued', $staffRows);
        $this->assertContains('device.registered', $staffRows);
        $this->assertNotContains('event.published', $staffRows);
    }

    public function test_scan_summary_counts_sold_validated_and_unused_without_auditing_scans(): void
    {
        [, $credential] = $this->paidTicket($this->typeA);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device(organizerId: $this->orgA);
        $this->assign($staff, $this->eventA, $this->gateA, $dev['device']);
        $this->scan($staff, $dev, $this->eventA, $this->gateA, $credential)->assertOk()->assertJson(['result' => 'valid']);
        $this->scan($staff, $dev, $this->eventA, $this->gateA, $credential)->assertOk()->assertJson(['result' => 'already_used']);

        $s = $this->as($this->hostA)->getJson('/api/organizer/history/scan-summary?event_id='.$this->eventA->id)->assertOk()->json('data.0');
        $this->assertSame([2, 1, 1, 2], [$s['tickets_sold'], $s['tickets_validated'], $s['tickets_unused'], $s['total_scans']]);
        // Matches the existing validation-stats endpoint.
        $stats = $this->as($this->hostA)->getJson("/api/organizer/events/{$this->eventA->id}/validation-stats")->json('data');
        $this->assertSame([$stats['tickets_sold'], $stats['tickets_admitted']], [$s['tickets_sold'], $s['tickets_validated']]);

        // Scans stay out of the audit log and out of the history list.
        $this->assertSame([], collect($this->history($this->hostA, 'group=scans')->json('data'))->all());
    }

    public function test_date_filter_pagination_and_newest_first(): void
    {
        $this->travel(-3)->days();
        app(AuditLogger::class)->record('event.cancelled', 'success', $this->hostA->id, 'event', $this->eventA->id, ['reason' => 'old row']);
        $this->travelBack();

        $old = now()->subDays(3)->toDateString();
        $rows = collect($this->history($this->hostA, 'from='.$old.'&to='.$old)->json('data'));
        $this->assertSame(['event.cancelled'], $rows->pluck('action')->all());
        $this->assertSame('Cancelled the event. Reason: old row.', $rows[0]['summary']);
        $this->assertNotContains('event.cancelled', collect($this->history($this->hostA, 'from='.now()->toDateString())->json('data'))->pluck('action')->all());

        $all = collect($this->history($this->hostA)->json('data'));
        $times = $all->pluck('created_at')->all();
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times);

        $p1 = $this->as($this->hostA)->getJson('/api/organizer/history?per_page=2&page=1')->assertOk();
        $p2 = $this->as($this->hostA)->getJson('/api/organizer/history?per_page=2&page=2')->assertOk();
        $this->assertSame($all->count(), $p1->json('meta.total'));
        $this->assertCount(2, $p1->json('data'));
        $this->assertSame($all->slice(2, 2)->pluck('id')->values()->all(), array_column($p2->json('data'), 'id'));

        $this->as($this->hostA)->getJson('/api/organizer/history?group=everything')->assertUnprocessable();
        $this->as($this->hostA)->getJson('/api/organizer/history?event_id=not-a-uuid')->assertUnprocessable();
    }

    public function test_csv_has_the_page_columns_and_is_safe_to_open_in_a_spreadsheet(): void
    {
        // User-controlled text that a spreadsheet would run as a formula.
        $this->hostA->forceFill(['name' => '=HYPERLINK("http://x","y")'])->save();
        $this->as($this->hostA)->postJson("/api/organizer/events/{$this->eventA->id}/gates", ['name' => 'South'])->assertCreated();

        $res = $this->as($this->hostA)->get('/organizer/history.csv', ['Accept' => 'application/json'])->assertOk();
        $this->assertStringStartsWith('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="tickabo-history-', $res->headers->get('Content-Disposition'));
        $this->assertSame('0', $res->headers->get('X-Tickabo-Truncated'));

        $csv = $this->csv($this->hostA);
        $page = $this->history($this->hostA)->json('data');
        $this->assertCount(count($page), $csv);
        foreach ($csv as $line) {
            $this->assertCount(count(HistoryPresenter::COLUMNS), $line);
            foreach ($line as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+\-@]/', $cell);
            }
        }
        $actor = array_search('actor', array_keys(HistoryPresenter::COLUMNS), true);
        $this->assertSame('\'=HYPERLINK("http://x","y")', $csv[0][$actor]);
        // Row-for-row the same entries as the page, same order.
        $summary = array_search('summary', array_keys(HistoryPresenter::COLUMNS), true);
        $this->assertSame(array_column($page, 'summary'), array_map(fn ($l) => $l[$summary], $csv));
    }

    public function test_history_is_read_only_and_entries_cannot_be_changed(): void
    {
        $before = AuditLog::query()->count();
        $this->history($this->hostA)->assertOk();
        $this->csv($this->hostA);
        $this->as($this->hostA)->getJson('/api/organizer/history/scan-summary')->assertOk();
        $this->assertSame($before, AuditLog::query()->count(), 'reading the history writes nothing');

        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'history') || str_contains($route->uri(), 'activity')) {
                $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
            }
        }
        foreach (['put', 'patch', 'delete', 'post'] as $verb) {
            $this->as($this->hostA)->json($verb, '/api/organizer/history')->assertStatus(405);
        }

        $row = AuditLog::query()->firstOrFail();
        $this->expectException(LogicException::class);
        $row->delete();
    }

    public function test_page_is_a_shell_with_the_same_columns_and_no_data(): void
    {
        $res = $this->get('/organizer/history')->assertOk();
        $html = $res->getContent();
        foreach (HistoryPresenter::COLUMNS as $label) {
            $this->assertStringContainsString(e($label), $html);
        }
        $this->assertStringNotContainsString('Alpha Night', $html);
        $this->assertStringContainsString("script-src 'self'", $res->headers->get('Content-Security-Policy'));
        $this->assertFileExists(public_path('history-assets/history.js'));
        $this->assertFileExists(public_path('history-assets/history.css'));
    }

    /** P1 (panels audit finding 3): the sign-in block links to the reset page; a plain anchor, directly under the form. */
    public function test_the_sign_in_form_links_to_the_password_reset_page(): void
    {
        $html = $this->get('/organizer/history')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<section id="view-login" hidden>(.*?)</section>#s', $html, $signIn), 'the shell has one sign-in block');
        $this->assertMatchesRegularExpression(
            '#<form id="loginForm".*?</form>\s*<p[^>]*>\s*<a href="/reset-password">Forgot your password\?</a>\s*</p>\s*$#s',
            $signIn[1],
            'the link sits directly under the sign-in form'
        );
        $this->assertSame(1, preg_match_all('#<a\b[^>]*href="/reset-password"#', $html), 'exactly one reset link, nowhere else on the page');
    }
}
