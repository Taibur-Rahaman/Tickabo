<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Payments\Drivers\PayStationGateway;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief L lane C: checkout/event trust + counts (CO-04/06/07/08/09, EV-05, HP-16,
 * FB-03/04). Payment facts are shown before the submit button, exact sold counts
 * never reach a public page, and remaining counts appear only when stock is low.
 */
class BriefLLaneCTest extends TestCase
{
    use RefreshDatabase;

    private function event(array $types): Event
    {
        $starts = now()->addDays(3);

        return MarketplaceFixtures::event([
            'title' => 'Lane C Night', 'venue' => 'Test Venue, Dhaka',
            'starts_at' => $starts, 'ends_at' => $starts->copy()->addHours(3),
        ], $types);
    }

    private function sold(Event $event, string $name, int $sold): void
    {
        TicketType::query()->where('event_id', $event->id)->where('name', $name)
            ->update(['sold_quantity' => $sold]);
    }

    public function test_single_paystation_gateway_still_shows_the_payment_row_before_the_button(): void
    {
        config([
            'tickabo.payments.driver' => 'paystation',
            'tickabo.payments.drivers.paystation' => [
                'class' => PayStationGateway::class, 'merchant_id' => 'test-merchant',
                'password' => 'test-password-not-real',
                'base_url' => 'https://sandbox.paystation.com.bd', 'timeout_seconds' => 5,
                'customer_pays_charge' => true, 'charge_percent' => 1.84,
            ],
        ]);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);

        $event = $this->event([['name' => 'General', 'price_minor' => 50000]]);
        $this->offerGateways($event, 'paystation');

        $html = $this->get('/events/'.$event->public_code.'/checkout')->assertOk()->getContent();

        // Steps, empty summary, cap once, placeholders, date not repeated as text.
        $this->assertStringContainsString('Tickets</span> → <span>Your details</span> → <span>Payment</span>', $html);
        $this->assertStringContainsString('id="co-empty">No tickets picked yet</li>', $html);
        $this->assertSame(1, substr_count($html, 'One order can hold up to 10 tickets'));
        $this->assertStringContainsString('placeholder="e.g. 01712345678"', $html);
        $this->assertStringContainsString('placeholder="e.g. you@example.com"', $html);
        $this->assertStringNotContainsString('class="card-when"', $html);

        // The Payment row: gateway, methods, secure redirect, customer-paid charge
        // with the configured reference rate, and the refund line — all before submit.
        $this->assertStringContainsString('id="co-payment"', $html);
        $this->assertStringContainsString('PayStation — pay with bKash, Nagad or a card.', $html);
        $this->assertStringContainsString('You will be taken to PayStation to pay securely', $html);
        $this->assertStringContainsString('PayStation adds its gateway charge on top of the ticket total, and you pay that charge.', $html);
        $this->assertStringContainsString('The reference rate for bKash is 1.84%.', $html);
        $this->assertStringContainsString('Refunds follow the organizer’s policy. <a href="/refund-request">Request a refund</a>', $html);
        $this->assertLessThan(strpos($html, 'id="co-submit"'), strpos($html, 'id="co-payment"'));
        $this->assertStringContainsString('>Continue to payment</button>', $html);
        // The platform share is never public.
        $this->assertStringNotContainsString('10%', $html);

        // Bengali twin of the same row.
        $bn = $this->withUnencryptedCookie('tickabo_locale', 'bn')
            ->get('/events/'.$event->public_code.'/checkout')->assertOk()->getContent();
        $this->assertStringContainsString('PayStation — bKash, Nagad বা কার্ডে পেমেন্ট করুন।', $bn);
        $this->assertStringContainsString('পেমেন্টে যান</button>', $bn);
        $this->assertStringContainsString('এখনো কোনো টিকিট বাছা হয়নি', $bn);
        $this->assertStringContainsString('href="/refund-request"', $bn);
    }

    public function test_no_sold_counts_and_remaining_only_when_low_on_event_and_checkout(): void
    {
        $event = $this->event([
            ['name' => 'General', 'price_minor' => 50000, 'total' => 100],
            ['name' => 'VIP', 'price_minor' => 250000, 'total' => 50],
        ]);
        $this->sold($event, 'General', 7);   // 93 left: not low, nothing shown
        $this->sold($event, 'VIP', 42);      // 8 left: low, exact remaining shown

        foreach (['/events/'.$event->public_code, '/events/'.$event->public_code.'/checkout'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('7 sold', $html, $url);
            $this->assertStringNotContainsString('42 sold', $html, $url);
            $this->assertStringNotContainsString('93 left', $html, $url);
            $this->assertStringContainsString('Only 8 left', $html, $url);
        }
    }

    public function test_few_left_threshold_is_absolute_or_share_of_total(): void
    {
        // 50 left of 1000 is low by share even though it is more than 20.
        $byShare = $this->event([['name' => 'General', 'price_minor' => 50000, 'total' => 1000]]);
        $this->sold($byShare, 'General', 950);
        $this->get('/events/'.$byShare->public_code.'/checkout')->assertOk()->assertSee('Only 50 left');

        // 25 left of 100 is neither: no exact count anywhere.
        $plenty = $this->event([['name' => 'General', 'price_minor' => 50000, 'total' => 100]]);
        $this->sold($plenty, 'General', 75);
        $html = $this->get('/events/'.$plenty->public_code.'/checkout')->assertOk()->getContent();
        $this->assertStringNotContainsString('25 left', $html);
        $this->assertStringNotContainsString('Only', $html);
    }

    public function test_homepage_card_shows_amber_few_left_instead_of_tickets_available(): void
    {
        $event = $this->event([['name' => 'General', 'price_minor' => 50000, 'total' => 100]]);
        $this->sold($event, 'General', 92); // 8 left

        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<span class="avail avail--soon">Few left</span>', $html);
        $this->assertStringNotContainsString('avail--ok">Tickets available', $html);
        // The exact remaining count stays off the card.
        $this->assertStringNotContainsString('Only 8 left', $html);
    }

    public function test_free_order_button_says_get_tickets_and_skips_the_payment_row(): void
    {
        $event = $this->event([['name' => 'Guest list', 'price_minor' => 0]]);

        $html = $this->get('/events/'.$event->public_code.'/checkout')->assertOk()->getContent();
        $this->assertStringContainsString('>Get tickets</button>', $html);
        $this->assertStringNotContainsString('id="co-payment"', $html);
        $this->assertStringContainsString('href="/refund-request"', $html);
    }
}
