<?php

namespace Tests\Feature\Tickets;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Inventory\Models\TicketTypeGate;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Phase 5 / Brief C: /account as an e-commerce profile — the read-only Profile, My Tickets (upcoming / past) and
 * Order History (brief §3.1.2–§3.1.4, §4.1), with OD-038 intact (§3.1.6).
 *
 * DECISION-9 is NOT an owner answer here. The build follows the recorded defaults under the blanket "all" approval
 * of 2026-12-06 — (b) no profile editing in v1, (c) no guest-order claim entry point — which the owner may correct
 * later. The tests pin those defaults, so changing them is a visible, deliberate change. MISMATCH-013 fix
 * (PM decision 2026-12-08): (c) now also carries a hint that verification unlocks guest orders — a hint
 * only, not an entry point — and the claim preserves the guest phone in contact_phone.
 */
class CustomerProfilePageTest extends TestCase
{
    use RefreshDatabase;

    /** The signed-in answer of /account, exactly as session.js mounts it (bearer token + mount header). */
    private function account(User $user): string
    {
        return $this->panelPage('/account', $user)->assertOk()->getContent();
    }

    /** One of the three views of the signed-in page (they hold no nested <section>). */
    private function tab(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('#<section id="'.$id.'" class="acct-tab" data-tab="'.$id.'"[^>]*>(.*?)</section>#s', $html, $m), "#{$id} is on the page");

        return $m[1];
    }

    /** The one card (order or ticket) that carries $code. */
    private function card(string $html, string $code): string
    {
        preg_match_all('#<article class="card [a-z]+"[^>]*>.*?</article>#s', $html, $cards);
        $mine = array_values(array_filter($cards[0], fn (string $c) => str_contains($c, $code)));
        $this->assertCount(1, $mine, "exactly one card carries {$code}");

        return $mine[0];
    }

    private function freeType(string $eventId): TicketType
    {
        return TicketType::create([
            'event_id' => $eventId, 'name' => 'Guest list', 'price_minor' => 0, 'is_complimentary' => true, 'currency' => 'BDT',
            'total_quantity' => 50, 'max_per_order' => 4, 'status' => 'on_sale',
        ]);
    }

    // ------------------------------------------------------------------ Profile (§3.1.2)

    public function test_profile_shows_the_auth_me_fields_verification_state_newest_checkout_phone_and_totals(): void
    {
        [, , $type] = $this->publishedEvent($this->organizer('Dhaka Live'));
        $customer = $this->user(Role::CUSTOMER);
        $customer->forceFill(['name' => 'Rahim Uddin', 'email_verified_at' => now()])->save();
        [$older] = $this->paidTicket($type, $customer);
        [$newer] = $this->paidTicket($type, $customer);
        // OD-043: an account has no phone of its own; each order carries the one given at its checkout.
        Order::query()->whereKey($older->order_id)->update(['contact_phone' => '01711111111']);
        Order::query()->whereKey($newer->order_id)->update(['contact_phone' => '01822222222']);

        $me = $this->actingAs($customer, 'sanctum')->getJson('/api/auth/me')->assertOk()->json('data');
        $this->app['auth']->forgetGuards();
        $profile = $this->tab($this->account($customer->fresh()), 'profile');

        // Name, email, verification state and member-since are exactly what GET /api/auth/me says.
        $this->assertStringContainsString('<dd>'.e($me['name']).'</dd>', $profile);
        $this->assertStringContainsString(e($me['email']), $profile);
        $this->assertNotNull($me['email_verified_at']);
        $this->assertStringContainsString('data-email-verified="yes">Verified</span>', $profile);
        $this->assertStringContainsString(Carbon::parse($me['created_at'])->setTimezone('Asia/Dhaka')->format('j M Y'), $profile);
        $this->assertStringContainsString('01822222222', $profile, 'the phone of the newest checkout');
        $this->assertStringNotContainsString('01711111111', $profile);
        $this->assertStringContainsString('<b data-stat="orders">2</b><span>Orders (all time)</span>', $profile);
        $this->assertStringContainsString('<b data-stat="tickets">2</b><span>Tickets (all time)</span>', $profile);
    }

    public function test_an_unverified_new_account_says_so_and_every_empty_view_is_honest(): void
    {
        $customer = $this->user(Role::CUSTOMER); // a fresh account: email not verified, nothing bought
        $html = $this->account($customer);

        $profile = $this->tab($html, 'profile');
        $this->assertStringContainsString('data-email-verified="no">Not verified</span>', $profile);
        $this->assertStringContainsString('None yet. A phone number is asked for at checkout.', $profile);
        $this->assertStringContainsString('<b data-stat="orders">0</b>', $profile);
        $this->assertStringContainsString('<b data-stat="tickets">0</b>', $profile);
        $this->assertStringContainsString('No orders yet.', $this->tab($html, 'orders'));
        $tickets = $this->tab($html, 'tickets');
        $this->assertStringContainsString('No upcoming tickets.', $tickets);
        $this->assertStringContainsString('No past tickets.', $tickets);
        $this->assertStringNotContainsString('class="count"', $html, 'no upcoming-ticket count when there is none');
    }

    public function test_decision_9_recorded_defaults_read_only_profile_no_claim_entry_point_but_a_guest_orders_hint(): void
    {
        [, , $type] = $this->publishedEvent($this->organizer('Dhaka Live'));
        $customer = $this->user(Role::CUSTOMER);
        $this->paidTicket($type, $customer);
        $html = $this->account($customer);
        $this->assertSame(1, preg_match('#<section id="view-account" data-panel-part hidden>(.*)</section>\s*</main>#s', $html, $m));
        $signedIn = $m[1];

        // (b) default: no edit form; name, phone and password are not editable, the password-change API is not used.
        foreach (['<form', '<input', '<textarea', '<select', 'contenteditable'] as $control) {
            $this->assertStringNotContainsString($control, $signedIn, "no {$control} in the profile");
        }
        $this->assertDoesNotMatchRegularExpression('/password|\bedit\b|\bchange\b/i', $signedIn);
        // (c) default: no claim entry point (and no "verify to unlock" prompt that starts a claim).
        // MISMATCH-013 fix (PM decision 2026-12-08): the profile DOES hint that verification unlocks
        // guest orders bought with this email — a hint only, the claim still happens on verification.
        // Brief K (owner UI analysis 2026-12-19): "Not verified" now has a resend button; still no claim entry point.
        $this->assertDoesNotMatchRegularExpression('/claim/i', $signedIn);
        $this->assertStringContainsString('id="verifyEmailBtn"', $signedIn);
        $this->assertStringContainsString('data-guest-orders-hint', $signedIn);
        $this->assertStringContainsString('Verify your email to see orders you bought as a guest with this email address.', $signedIn);
        $js = (string) file_get_contents(public_path('account-assets/account.js'));
        foreach (['password/change', 'claim'] as $api) {
            $this->assertStringNotContainsString($api, $js);
        }
    }

    // ------------------------------------------------------------------ My Tickets (§3.1.3)

    public function test_my_tickets_split_upcoming_then_past_with_status_order_date_gate_venue_and_ticket_page_link(): void
    {
        $org = $this->organizer('Dhaka Live');
        [$soon, $gateA, $soonType] = $this->publishedEvent($org);
        $soon->update(['title' => 'Winter Concert', 'venue' => 'ICCB Hall 4']);
        TicketTypeGate::create(['event_id' => $soon->id, 'ticket_type_id' => $soonType->id, 'gate_id' => $gateA->id]);
        [$later, , $laterType] = $this->publishedEvent($org);
        $later->update(['title' => 'Spring Fest', 'starts_at' => now()->addDays(30), 'ends_at' => now()->addDays(30)->addHours(4)]);
        [$live, , $liveType] = $this->publishedEvent($org);
        $live->update(['title' => 'On Now']);
        [$gone, , $goneType] = $this->publishedEvent($org);
        $gone->update(['title' => 'Last Year Gala']);

        $customer = $this->user(Role::CUSTOMER);
        [$tSoon] = $this->paidTicket($soonType, $customer);
        [$tLater] = $this->paidTicket($laterType, $customer);
        [$tLive] = $this->paidTicket($liveType, $customer);
        [$tGone] = $this->paidTicket($goneType, $customer);
        // In progress (started, not ended): still upcoming. Over (past its end) and used at the gate: past.
        $live->forceFill(['starts_at' => now()->subHour(), 'ends_at' => now()->addHours(2)])->save();
        $gone->forceFill(['starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(3)->addHours(4)])->save();
        $tGone->forceFill(['status' => Ticket::STATUS_CONSUMED, 'consumed_at' => now()->subDays(3)->addHour()])->save();

        $tickets = $this->tab($this->account($customer), 'tickets');
        [$upcoming, $past] = explode('data-ticket-group="past"', $tickets);

        // Upcoming first (soonest first), then past.
        $this->assertStringContainsString('data-ticket-group="upcoming"', $upcoming);
        $this->assertTrue(strpos($upcoming, $tLive->public_code) < strpos($upcoming, $tSoon->public_code), 'in progress first');
        $this->assertTrue(strpos($upcoming, $tSoon->public_code) < strpos($upcoming, $tLater->public_code), 'soonest first');
        $this->assertStringNotContainsString($tGone->public_code, $upcoming);
        $this->assertStringContainsString($tGone->public_code, $past);
        $this->assertStringContainsString('No past tickets.', $this->tab($this->account($this->user(Role::CUSTOMER)), 'tickets'));

        $card = $this->card($upcoming, $tSoon->public_code);
        $this->assertStringContainsString('<span class="tag">General</span>', $card, 'category');
        $this->assertStringContainsString('<span class="tag tag--issued">Valid — not used yet</span>', $card, 'status');
        $this->assertStringContainsString('<dd>'.Order::findOrFail($tSoon->order_id)->public_code.' <button class="copy-btn"', $card, 'order reference with copy button');
        $this->assertStringContainsString('Winter Concert', $card);
        $this->assertStringContainsString('<dd>ICCB Hall 4</dd>', $card, 'venue');
        $this->assertStringContainsString($soon->fresh()->starts_at->copy()->setTimezone('Asia/Dhaka')->format('D, j M Y · g:i A'), $card, 'date/time, event time zone');
        $this->assertStringContainsString('<dt>Gate</dt><dd>Gate A</dd>', $card, 'gate from the OD-049 binding');
        $this->assertStringContainsString('<a href="/account/tickets/'.$tSoon->public_code.'">Show QR ticket</a>', $card, 'QR: the existing ticket page');
        $this->assertStringNotContainsString('<dt>Gate</dt>', $this->card($upcoming, $tLater->public_code), 'no binding: every gate admits it, none is named');

        $used = $this->card($past, $tGone->public_code);
        $this->assertStringContainsString('<span class="tag tag--consumed">Used</span>', $used);
        $this->assertStringContainsString('<a href="/account/tickets/'.$tGone->public_code.'">View ticket</a>', $used, 'no QR once used');
    }

    // ------------------------------------------------------------------ Order History (§3.1.4)

    public function test_order_history_newest_first_each_naming_its_own_event_tickets_payment_total_status_and_actions(): void
    {
        $org = $this->organizer('Dhaka Live');
        [$first, , $firstType] = $this->publishedEvent($org);
        $first->update(['title' => 'Paid Concert']);
        [$second, , $secondType] = $this->publishedEvent($org);
        $second->update(['title' => 'Unpaid Workshop']);
        [$third] = $this->publishedEvent($org);
        $third->update(['title' => 'Free Meetup']);
        $customer = $this->user(Role::CUSTOMER);

        [$paidTicket] = $this->paidTicket($firstType, $customer);
        $paid = Order::findOrFail($paidTicket->order_id);
        $pending = $this->order($customer, $secondType, 2); // awaiting payment: no ticket exists yet
        $free = $this->order($customer, $this->freeType($third->id), 1); // OD-019: nothing to pay

        $orders = $this->tab($this->account($customer), 'orders');
        $this->assertTrue(strpos($orders, $free->public_code) < strpos($orders, $pending->public_code), 'newest first');
        $this->assertTrue(strpos($orders, $pending->public_code) < strpos($orders, $paid->public_code), 'newest first');

        $p = $this->card($orders, $paid->public_code);
        $this->assertStringContainsString('<p class="order-event">Paid Concert</p>', $p);
        $this->assertStringContainsString('<dd>1 ticket(s)</dd>', $p);
        $this->assertStringContainsString('<dt>Payment</dt><dd>simulated</dd>', $p, 'the payment method GET /api/orders reports (GatewaySettings::displayName)');
        $this->assertStringContainsString('<dd>500.00 BDT</dd>', $p);
        $this->assertStringContainsString('<span class="tag tag--paid">Paid</span>', $p);
        $this->assertStringContainsString($paid->created_at->copy()->setTimezone('Asia/Dhaka')->format('j M Y, g:i A'), $p, 'order date');
        $this->assertStringContainsString('<a href="#tickets/'.$paid->public_code.'" data-view-tickets>View tickets</a>', $p, 'jumps to this order\'s tickets');
        $this->assertSame(1, preg_match('#<a href="([^"]+/tickets\.pdf/signed\?[^"]+)">Download tickets \(PDF\)</a>#', $p, $link));

        // MISMATCH-036: an order names its own event even before it has a ticket.
        $q = $this->card($orders, $pending->public_code);
        $this->assertStringContainsString('<p class="order-event">Unpaid Workshop</p>', $q);
        $this->assertStringContainsString('<dd>2 ticket(s)</dd>', $q);
        $this->assertStringContainsString('<span class="tag tag--pending_payment">Awaiting payment</span>', $q);
        $this->assertStringNotContainsString('tickets.pdf', $q, 'no download before payment');
        $this->assertStringNotContainsString('View tickets', $q, 'nothing to jump to yet');

        $f = $this->card($orders, $free->public_code);
        $this->assertStringContainsString('<dt>Payment</dt><dd>Free (no payment)</dd>', $f);
        $this->assertStringContainsString('<dd>0.00 BDT</dd>', $f);

        // PATCH-04: the per-order PDF downloads for the owner from a plain anchor (no bearer token), no 401.
        $this->app['auth']->forgetGuards();
        $pdf = $this->get(html_entity_decode($link[1]))->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
    }

    // ------------------------------------------------------------------ OD-038 (§3.1.6) — non-negotiable

    public function test_od038_a_guest_order_stays_invisible_until_the_same_email_is_verified_then_appears(): void
    {
        [$event] = $this->publishedEvent($this->organizer('Dhaka Live'));
        $event->update(['title' => 'Guest Night']);
        $code = $this->postJson('/api/guest/orders', [
            'items' => [['ticket_type_id' => $this->freeType($event->id)->id, 'quantity' => 1]],
            'buyer' => ['name' => 'Rahim Uddin', 'phone' => '+880 1712-345678', 'email' => 'Rahim@Example.test'],
        ])->assertCreated()->json('data.public_code');
        $order = Order::query()->where('public_code', $code)->firstOrFail();
        $ticket = Ticket::query()->where('order_id', $order->id)->firstOrFail();
        $this->postJson('/api/auth/register', ['name' => 'Rahim Uddin', 'email' => 'rahim@example.test', 'password' => 'Dhaka-Concert-2026'])->assertCreated();
        $user = User::query()->where('email', 'rahim@example.test')->firstOrFail();
        $this->assertNull($user->email_verified_at);

        // Same email, not verified: no trace of the guest order itself — not listed, not counted.
        // MISMATCH-013: the profile DOES hint that verification unlocks guest orders bought with this email.
        $before = $this->account($user);
        foreach ([$code, $ticket->public_code, 'Guest Night'] as $needle) {
            $this->assertStringNotContainsString($needle, $before);
        }
        $this->assertStringContainsString('data-guest-orders-hint', $before);
        $this->assertStringContainsString('Verify your email to see orders you bought as a guest with this email address.', $before);
        $this->assertStringContainsString('<b data-stat="orders">0</b>', $before);
        $this->assertStringContainsString('<b data-stat="tickets">0</b>', $before);
        $this->assertStringContainsString('data-email-verified="no"', $before);
        $menu = $this->withToken($user->createToken('t')->plainTextToken)->get('/account/menu?lang=en', ['X-Tickabo-Panel' => 'mount'])->assertOk()->getContent();
        $this->withoutToken();
        $this->app['auth']->forgetGuards();
        $this->assertStringContainsString('content="signed-in"', $menu);
        $this->assertStringNotContainsString('account-count', $menu, 'the guest ticket is not counted either');

        // Verification claims it (GuestOrderClaim on Verified, PR #39 unchanged): now it is the account's own order.
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->get(parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY))->assertOk();
        $after = $this->account($user->fresh());
        $this->assertStringContainsString('data-email-verified="yes"', $after);
        $this->assertStringContainsString('<p class="order-event">Guest Night</p>', $this->card($this->tab($after, 'orders'), $code));
        $this->assertStringContainsString($code, $this->card($this->tab($after, 'tickets'), $ticket->public_code));
        $this->assertStringContainsString('<b data-stat="orders">1</b>', $after);
        // MISMATCH-013, fixed (PM decision 2026-12-08): the claim preserves the guest phone in
        // contact_phone, so the profile shows it instead of saying no phone is on file.
        $this->assertStringContainsString('01712345678', $this->tab($after, 'profile'));
        $this->assertStringNotContainsString('None yet. A phone number is asked for at checkout.', $this->tab($after, 'profile'));
    }

    public function test_another_customers_orders_and_tickets_never_appear_and_a_visitor_sees_no_profile_markup(): void
    {
        [, , $type] = $this->publishedEvent($this->organizer('Dhaka Live'));
        $mine = $this->user(Role::CUSTOMER);
        $theirs = $this->user(Role::CUSTOMER);
        [$t1] = $this->paidTicket($type, $mine);
        [$t2] = $this->paidTicket($type, $theirs);

        $html = $this->account($mine);
        $this->assertStringContainsString($t1->public_code, $html);
        $this->assertStringNotContainsString($t2->public_code, $html);
        $this->assertStringNotContainsString(Order::findOrFail($t2->order_id)->public_code, $html);
        $this->assertStringNotContainsString(e($theirs->email), $html);

        $shell = $this->get('/account')->assertOk()->getContent();
        foreach (['id="profile"', 'id="tickets"', 'id="orders"', 'acct-side', 'data-tab=', e($mine->email)] as $needle) {
            $this->assertStringNotContainsString($needle, $shell, 'nothing of the profile for a visitor');
        }
    }

    public function test_the_account_script_switches_views_from_the_hash_and_returns_home_only_after_a_home_sign_in(): void
    {
        $js = (string) file_get_contents(public_path('account-assets/account.js'));
        $this->assertStringContainsString("const VIEWS = ['profile', 'tickets', 'orders'];", $js);
        $this->assertStringContainsString("window.addEventListener('hashchange'", $js);
        $this->assertStringContainsString('const ORDER_CODE = /^OR-[A-Z0-9]{10}$/;', $js, '#tickets/<order> filters by a real order code only');
        // ?next= is not a general redirect: the one accepted value is the home page.
        $this->assertStringContainsString("new URLSearchParams(location.search).get('next') === '/'", $js);
        $this->assertSame(1, substr_count($js, 'location.assign('));
        $this->assertStringContainsString("location.assign('/')", $js);
    }
}
