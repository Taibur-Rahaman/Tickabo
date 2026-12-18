<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief K lane 1: the live checkout was dead (steppers/total/Buy did nothing) while the homepage
 * worked. The page must stay buyable even if guest.js never runs, assets must be versioned by
 * content (immutable year-long caching), and the header/footer "View tickets" links must lead home.
 */
class BriefKCheckoutFlowTest extends TestCase
{
    use RefreshDatabase;

    private function event(array $types = [['name' => 'General', 'price_minor' => 50000], ['name' => 'VIP', 'price_minor' => 125000]]): Event
    {
        $starts = now()->addDays(3);

        return MarketplaceFixtures::event([
            'title' => 'Brief K Night', 'venue' => 'Test Venue, Dhaka',
            'starts_at' => $starts, 'ends_at' => $starts->copy()->addHours(3),
        ], $types);
    }

    private function type(Event $event, string $name): TicketType
    {
        return TicketType::query()->where('event_id', $event->id)->where('name', $name)->sole();
    }

    public function test_checkout_form_works_without_javascript_and_assets_are_content_versioned(): void
    {
        $event = $this->event();
        $general = $this->type($event, 'General');

        $res = $this->get('/events/'.$event->public_code.'/checkout')->assertOk();
        $html = $res->getContent();

        // No-JS fallback: a real POST form with named quantity inputs and an enabled submit.
        $res->assertSee('method="post" action="/events/'.$event->public_code.'/checkout"', false)
            ->assertSee('name="qty['.$general->id.']"', false)
            ->assertSee('name="idempotency_key"', false);
        $this->assertDoesNotMatchRegularExpression('/id="co-submit"[^>]*\bdisabled\b/', $html, 'Buy must not be disabled in the HTML; guest.js disables it when it loads');
        $this->assertStringContainsString("form-action 'self'", (string) $res->headers->get('Content-Security-Policy'));

        // Content-hash version (16 hex chars), never a bare mtime that can stay put across deploys.
        $this->assertMatchesRegularExpression('/guest\.js\?v=[0-9a-f]{16}/', $html);
        $this->assertMatchesRegularExpression('/site\.js\?v=[0-9a-f]{16}/', $html);

        // Header "View tickets" and footer links lead back home from checkout/event pages.
        $res->assertSee('href="/#events"', false)->assertDontSee('href="#events"', false);
        $this->get('/events/'.$event->public_code)->assertOk()
            ->assertSee('href="/#events"', false)->assertDontSee('href="#events"', false);
    }

    public function test_no_js_submit_creates_a_free_guest_order_and_lands_on_the_complete_page(): void
    {
        $event = $this->event([['name' => 'Guest list', 'price_minor' => 0]]);
        $free = $this->type($event, 'Guest list');

        $res = $this->post('/events/'.$event->public_code.'/checkout', [
            'qty' => [$free->id => 2],
            'name' => 'Rahim Uddin', 'phone' => '01712345678', 'email' => 'rahim@example.test',
            'idempotency_key' => 'brief-k-test-key-1',
        ]);

        $order = Order::query()->sole();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertNull($order->user_id);
        $res->assertRedirect('/orders/'.$order->public_code.'/complete');

        // A double submit with the same key replays the same order, never a second one.
        $this->post('/events/'.$event->public_code.'/checkout', [
            'qty' => [$free->id => 2],
            'name' => 'Rahim Uddin', 'phone' => '01712345678', 'email' => 'rahim@example.test',
            'idempotency_key' => 'brief-k-test-key-1',
        ])->assertRedirect('/orders/'.$order->public_code.'/complete');
        $this->assertSame(1, Order::query()->count());
    }

    public function test_no_js_submit_bounces_back_with_a_fixed_error_and_creates_nothing(): void
    {
        $event = $this->event();
        $general = $this->type($event, 'General');
        $url = '/events/'.$event->public_code.'/checkout';

        // No quantity picked.
        $this->post($url, ['qty' => [$general->id => 0], 'name' => 'Rahim Uddin', 'phone' => '01712345678', 'email' => 'rahim@example.test'])
            ->assertRedirect($url.'?checkout_error=quantity');
        // Bad phone.
        $this->post($url, ['qty' => [$general->id => 1], 'name' => 'Rahim Uddin', 'phone' => '123', 'email' => 'rahim@example.test'])
            ->assertRedirect($url.'?checkout_error=buyer');
        // Another event's ticket type cannot be ordered from this page.
        $other = $this->event();
        $this->post($url, ['qty' => [$this->type($other, 'General')->id => 1], 'name' => 'Rahim Uddin', 'phone' => '01712345678', 'email' => 'rahim@example.test'])
            ->assertRedirect($url.'?checkout_error=quantity');

        $this->assertSame(0, Order::query()->count());
        // The bounced-back page shows the fixed sentence, and an unknown code shows nothing injected.
        $this->get($url.'?checkout_error=quantity')->assertOk()->assertSee('অন্তত একটি টিকিটের সংখ্যা লিখুন।');
        $this->get($url.'?checkout_error=%3Cscript%3E')->assertOk()->assertDontSee('<script>alert', false);
    }

    public function test_checkout_scripts_wait_for_the_dom_instead_of_depending_on_defer(): void
    {
        foreach (['guest.js', 'complete.js'] as $asset) {
            $js = (string) file_get_contents(public_path('marketplace-assets/'.$asset));
            $this->assertStringContainsString("document.readyState === 'loading'", $js, $asset);
            $this->assertStringContainsString('DOMContentLoaded', $js, $asset);
        }
        // Disabled Buy must look disabled (it was bright purple on the live page).
        $css = (string) file_get_contents(public_path('marketplace-assets/site.css'));
        $this->assertStringContainsString('.btn--primary:disabled', $css);
    }
}
