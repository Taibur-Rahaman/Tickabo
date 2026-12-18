<?php

namespace Tests\Feature\Admin;

use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief G item 6 (§F defect 2): the Admin Orders deep link /admin#orders rendered a BLANK
 * main area on first load and after reload, and only rendered after navigating to /admin
 * and clicking Orders in the sidebar — while the #analytics deep link rendered fully live.
 *
 * Root cause (verified by replaying the real cold load in jsdom against the shipped
 * scripts): loadOrders() awaited fillOrderEventFilter() — GET /admin/events?per_page=100 —
 * BEFORE fetching its own list. Whenever that prefetch stalled or failed on the cold-load
 * burst, the orders table never populated (a rejected prefetch even killed loadOrders with
 * an unhandled rejection: empty table, no error, no banner), while every other console page
 * fetches its own data straight away. The fix decouples the list from the prefetch: the
 * orders fetch runs at once and the event options refill in the background.
 *
 * A PHP test cannot run the console's JavaScript, so — in the same static-assertion style
 * as AdminDashboardTest — the regression is pinned on the shipped script plus the markup
 * the deep link needs from the signed-in mount.
 */
class AdminOrdersDeepLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_orders_view_markup_ships_in_the_signed_in_mount(): void
    {
        $html = $this->panelPage('/admin', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();

        // Everything the #orders deep link needs to show on arrival: the page shell, the
        // heading/info line, the filter form (incl. the event filter), and the table body
        // the list fills — all present in the mounted markup, not fetched later.
        $this->assertStringContainsString('data-page="orders"', $html);
        $this->assertStringContainsString('id="ordersInfo"', $html);
        $this->assertStringContainsString('id="ordersFilter"', $html);
        $this->assertStringContainsString('id="fOrderEvent"', $html);
        $this->assertStringContainsString('id="ordersBody"', $html);
        $this->assertStringContainsString('id="section-orders"', $html);

        // The anonymous shell holds none of it (PATCH-13: panel markup comes with a token).
        $shell = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="ordersBody"', $shell);
        $this->assertStringNotContainsString('id="ordersFilter"', $shell);
    }

    public function test_orders_list_is_not_gated_on_the_event_filter_prefetch(): void
    {
        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $body = $this->loadOrdersBody($js);

        // The list fetch must not wait for the event-filter prefetch: nothing between the
        // start of loadOrders() and its own /admin/orders fetch may await fillOrderEventFilter.
        $beforeFetch = strstr($body, "api('/admin/orders?", true);
        $this->assertNotFalse($beforeFetch, 'loadOrders fetches /admin/orders');
        $this->assertStringNotContainsString('await fillOrderEventFilter', $beforeFetch);

        // The prefetch still runs (the Event dropdown fills), but in the background — and a
        // dead prefetch must not reject into the list load.
        $this->assertStringContainsString('fillOrderEventFilter().catch(', $body);
        // A network failure fetching the list itself says so plainly instead of dying silent.
        $this->assertStringContainsString("api('/admin/orders?'", $body);
        $this->assertStringContainsString('Orders could not be loaded. Open Orders again to retry.', $body);
    }

    public function test_event_filter_prefetch_fails_silent_without_failing_the_list(): void
    {
        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $start = strpos($js, 'async function fillOrderEventFilter()');
        $this->assertNotFalse($start);
        $fn = substr($js, $start, 1200);

        // A rejected /admin/events call returns early (dropdown stays on "All events") and
        // the cached options are only ever an array, so the refill cannot throw either.
        $this->assertStringContainsString("try {", $fn);
        $this->assertStringContainsString("} catch (e) { return; }", $fn);
        $this->assertStringContainsString('Array.isArray(r.data.data)', $fn);
    }

    public function test_deep_link_routing_runs_on_sign_in_and_on_hash_change(): void
    {
        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));

        // Cold load: enter() routes from the URL hash as soon as the sign-in lands, so
        // /admin#orders opens the Orders page without a sidebar click.
        $enter = strstr($js, 'async function enter(token)');
        $this->assertNotFalse($enter);
        $this->assertStringContainsString('routeFromHash();', $enter);

        // Later navigation: a hash change routes while signed in.
        $this->assertStringContainsString("window.addEventListener('hashchange', () => { if (S.token) routeFromHash(); });", $js);

        // The router knows the orders page at all.
        $this->assertStringContainsString("'orders'", $js);
        $this->assertStringContainsString("if (name === 'orders') run(loadOrders);", $js);
    }

    /** The body of loadOrders() in the shipped script (up to the next top-level function). */
    private function loadOrdersBody(string $js): string
    {
        $start = strpos($js, 'async function loadOrders()');
        $this->assertNotFalse($start, 'loadOrders exists');
        $next = strpos($js, "\n    function topSearch(", $start);
        $this->assertNotFalse($next, 'loadOrders ends before topSearch');

        return substr($js, $start, $next - $start);
    }
}
