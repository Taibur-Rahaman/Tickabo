<?php

namespace Tests\Feature\Orders;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\PlatformFeeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Brief F point 16: platform-fee discount per event only. Point 15 (admin Fee section: no defect) is
 * confirmed here too — the 10% default stays read-only after the point-16 change.
 */
class PlatformFeeDiscountTest extends TestCase
{
    use RefreshDatabase;

    private function super(): User
    {
        return $this->user(Role::SUPER_ADMIN);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    // --------------------------------------------------------------- the resolver

    public function test_default_fee_is_ten_percent(): void
    {
        $r = app(PlatformFeeResolver::class);
        $event = new Event(['platform_fee_percent_override' => null, 'platform_fee_discount_amount_minor' => null]);
        $this->assertSame(10.0, $r->defaultFeePercent());
        $this->assertSame(10.0, $r->effectiveFeePercent($event));
        $this->assertSame(25000, $r->feeFor($event, 250000)); // OD-029 example: ৳2,500 ticket -> ৳250 fee
        $this->assertSame(225000, $r->netFor($event, 250000));
        $this->assertFalse($r->hasDiscount($event));
    }

    public function test_discounted_percent_applies(): void
    {
        $r = app(PlatformFeeResolver::class);
        $event = new Event(['platform_fee_percent_override' => 5, 'platform_fee_discount_amount_minor' => null]);
        $this->assertSame(5.0, $r->effectiveFeePercent($event));
        $this->assertSame(12500, $r->feeFor($event, 250000));
        $this->assertSame(237500, $r->netFor($event, 250000));
        $this->assertTrue($r->hasDiscount($event));
    }

    public function test_fixed_amount_discount_and_zero_floor(): void
    {
        $r = app(PlatformFeeResolver::class);
        // 10% of ৳2,500 is ৳250; ৳50 off leaves ৳200.
        $event = new Event(['platform_fee_percent_override' => null, 'platform_fee_discount_amount_minor' => 5000]);
        $this->assertSame(10.0, $r->effectiveFeePercent($event));
        $this->assertSame(20000, $r->feeFor($event, 250000));
        // A discount bigger than the fee floors at zero — never negative.
        $huge = new Event(['platform_fee_percent_override' => null, 'platform_fee_discount_amount_minor' => 99999999]);
        $this->assertSame(0, $r->feeFor($huge, 250000));
        $this->assertSame(250000, $r->netFor($huge, 250000));
        // Zero percent override: the event is free of platform fee.
        $zero = new Event(['platform_fee_percent_override' => 0, 'platform_fee_discount_amount_minor' => null]);
        $this->assertSame(0, $r->feeFor($zero, 250000));
        // A zero gross never has a fee.
        $this->assertSame(0, $r->feeFor($event, 0));
    }

    public function test_discount_applies_to_that_event_only(): void
    {
        $r = app(PlatformFeeResolver::class);
        $org = $this->organizer();
        [$discounted] = $this->publishedEvent($org);
        [$other] = $this->publishedEvent($org);
        $discounted->forceFill(['platform_fee_percent_override' => 5])->save();
        $this->assertSame(5.0, $r->effectiveFeePercent($discounted->fresh()));
        // The SAME organizer's other event is unaffected.
        $this->assertSame(10.0, $r->effectiveFeePercent($other->fresh()));
        $this->assertSame(25000, $r->feeFor($other->fresh(), 250000));
    }

    // --------------------------------------------------------------- the admin API

    public function test_admin_can_set_clear_and_read_the_discount(): void
    {
        $admin = $this->super();
        [$event] = $this->publishedEvent();

        $this->as($admin)->getJson("/api/admin/events/{$event->id}/platform-fee")->assertOk()
            ->assertJsonPath('data.default_fee_percent', 10)
            ->assertJsonPath('data.effective_fee_percent', 10)
            ->assertJsonPath('data.has_discount', false)
            ->assertJsonPath('data.platform_fee_percent_override', null);

        $this->as($admin)->putJson("/api/admin/events/{$event->id}/platform-fee", ['platform_fee_percent_override' => 5])
            ->assertOk()->assertJsonPath('data.effective_fee_percent', 5)->assertJsonPath('data.has_discount', true);
        $this->assertSame('5.00', (string) $event->fresh()->platform_fee_percent_override);

        // Clearing both fields restores the default 10%.
        $this->as($admin)->putJson("/api/admin/events/{$event->id}/platform-fee",
            ['platform_fee_percent_override' => null, 'platform_fee_discount_amount_minor' => null])
            ->assertOk()->assertJsonPath('data.effective_fee_percent', 10)->assertJsonPath('data.has_discount', false);

        // Fixed-amount form works too (৳50 off = 5000 minor).
        $this->as($admin)->putJson("/api/admin/events/{$event->id}/platform-fee", ['platform_fee_discount_amount_minor' => 5000])
            ->assertOk()->assertJsonPath('data.platform_fee_discount_amount_minor', 5000);

        $this->assertSame(3, DB::table('audit_logs')->where('action', 'event.platform_fee_discount')
            ->where('result', 'success')->count());
    }

    public function test_discount_validation_rejects_both_forms_and_above_default(): void
    {
        $admin = $this->super();
        [$event] = $this->publishedEvent();

        // Both forms at once: 422.
        $this->as($admin)->putJson("/api/admin/events/{$event->id}/platform-fee",
            ['platform_fee_percent_override' => 5, 'platform_fee_discount_amount_minor' => 5000])->assertUnprocessable();
        // A percent above the default is a surcharge, not a discount: 422.
        $this->as($admin)->putJson("/api/admin/events/{$event->id}/platform-fee", ['platform_fee_percent_override' => 15])->assertUnprocessable();
        // A negative fixed amount: 422.
        $this->as($admin)->putJson("/api/admin/events/{$event->id}/platform-fee", ['platform_fee_discount_amount_minor' => -1])->assertUnprocessable();
        // Nothing was written.
        $this->assertNull($event->fresh()->platform_fee_percent_override);
        $this->assertNull($event->fresh()->platform_fee_discount_amount_minor);
    }

    public function test_only_super_admin_reaches_the_fee_endpoints(): void
    {
        [$event] = $this->publishedEvent();
        $others = [
            'organizer' => $this->user(Role::ORGANIZER),
            'customer' => $this->user(Role::CUSTOMER),
            'admin' => $this->user(Role::ADMIN),
        ];
        foreach ($others as $label => $u) {
            $this->as($u)->getJson("/api/admin/events/{$event->id}/platform-fee")->assertForbidden();
            $this->as($u)->putJson("/api/admin/events/{$event->id}/platform-fee", ['platform_fee_percent_override' => 5])->assertForbidden();
            $this->assertSame(2, DB::table('audit_logs')->where('action', 'event.platform_fee_discount')
                ->where('result', 'denied')->where('actor_user_id', $u->id)->count(), $label);
        }
        $this->as($this->super())->getJson('/api/admin/events/not-a-uuid/platform-fee')->assertNotFound();
    }

    // --------------------------------------------------------------- order snapshot + lists

    public function test_order_snapshots_the_discounted_fee_at_placement(): void
    {
        $org = $this->organizer();
        [$event, , $type] = $this->publishedEvent($org);
        $event->forceFill(['platform_fee_percent_override' => 5])->save();
        $customer = $this->user(Role::CUSTOMER);

        $order = $this->order($customer, $type, 1); // 1 × ৳500 = 50000 minor; 5% = 2500
        $this->assertSame(50000, $order->total_minor);
        $this->assertSame(2500, $order->fresh()->platform_fee_minor);

        // The discount changing later never rewrites the placed order.
        $event->forceFill(['platform_fee_percent_override' => null])->save();
        $this->assertSame(2500, $order->fresh()->platform_fee_minor);

        // The admin order list carries the fee per order.
        $row = $this->as($this->super())->getJson('/api/admin/orders?per_page=50')->assertOk()
            ->json('data.0');
        $this->assertSame(2500, $row['platform_fee_minor']);
        $this->assertSame(50000, $row['total_minor']);
    }

    public function test_order_without_discount_snapshots_ten_percent(): void
    {
        [, , $type] = $this->publishedEvent();
        $order = $this->order($this->user(Role::CUSTOMER), $type, 1);
        $this->assertSame(5000, $order->fresh()->platform_fee_minor); // 10% of 50000
    }

    // --------------------------------------------------------------- Brief G item 17 (§K1): discounted-events list

    public function test_discounted_events_list_returns_only_discounted_events_with_total(): void
    {
        $org = $this->organizer();
        [$percent] = $this->publishedEvent($org);
        $percent->forceFill(['title' => 'Michal Jackson Live', 'platform_fee_percent_override' => 2])->save();
        [$fixed] = $this->publishedEvent($org);
        $fixed->forceFill(['title' => 'Winter Gala', 'platform_fee_discount_amount_minor' => 5000])->save();
        [$plain] = $this->publishedEvent($org);
        $plain->forceFill(['title' => 'No Discount Night'])->save();
        [$zeroAmount] = $this->publishedEvent($org);
        // A stored fixed amount of zero is no discount (same rule as hasDiscount).
        $zeroAmount->forceFill(['title' => 'Zero Amount Show', 'platform_fee_discount_amount_minor' => 0])->save();

        $res = $this->as($this->super())->getJson('/api/admin/events/platform-fee-discounts')->assertOk();
        $res->assertJsonPath('total', 2);
        $codes = collect($res->json('data'))->pluck('event_code')->all();
        $this->assertContains($percent->public_code, $codes);
        $this->assertContains($fixed->public_code, $codes);
        $this->assertNotContains($plain->public_code, $codes);
        $this->assertNotContains($zeroAmount->public_code, $codes);

        $byCode = collect($res->json('data'))->keyBy('event_code');
        $this->assertEquals(2, $byCode[$percent->public_code]['platform_fee_percent_override']);
        $this->assertTrue($byCode[$percent->public_code]['has_discount']);
        $this->assertSame(5000, $byCode[$fixed->public_code]['platform_fee_discount_amount_minor']);
        $this->assertTrue($byCode[$fixed->public_code]['has_discount']);
        // The list is computed from stored data: clearing a discount drops the event from it.
        $this->as($this->super())->putJson("/api/admin/events/{$percent->id}/platform-fee",
            ['platform_fee_percent_override' => null, 'platform_fee_discount_amount_minor' => null])->assertOk();
        $this->as($this->super())->getJson('/api/admin/events/platform-fee-discounts')->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_discounted_events_list_is_empty_when_none_exist(): void
    {
        [$event] = $this->publishedEvent();
        $this->assertNull($event->fresh()->platform_fee_percent_override);

        $this->as($this->super())->getJson('/api/admin/events/platform-fee-discounts')->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonPath('data', []);
    }

    public function test_discounted_events_list_is_super_admin_only(): void
    {
        [$event] = $this->publishedEvent();
        $event->forceFill(['platform_fee_percent_override' => 2])->save();
        foreach (['organizer' => $this->user(Role::ORGANIZER), 'customer' => $this->user(Role::CUSTOMER), 'admin' => $this->user(Role::ADMIN)] as $label => $u) {
            $this->as($u)->getJson('/api/admin/events/platform-fee-discounts')->assertForbidden();
            $this->assertSame(1, DB::table('audit_logs')->where('action', 'event.platform_fee_discount')
                ->where('result', 'denied')->where('actor_user_id', $u->id)->count(), $label);
        }
        // A Super Admin still sees it.
        $this->as($this->super())->getJson('/api/admin/events/platform-fee-discounts')->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_fee_page_carries_the_discounted_events_section(): void
    {
        // The anonymous shell holds no panel markup at all.
        $this->assertStringNotContainsString('id="section-discounted-events"', $this->get('/admin')->assertOk()->getContent());
        $html = $this->panelPage('/admin', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        $this->assertStringContainsString('id="section-discounted-events"', $html);
        $this->assertStringContainsString('Discounted events', $html);
        $this->assertStringContainsString('id="discountedEventsCount"', $html);
        $this->assertStringContainsString('id="discountedEventsBody"', $html);
        $this->assertStringContainsString('id="discountedEventsEmpty"', $html);
        $this->assertStringContainsString('No events on discount.', $html);
        // The list sits at the BOTTOM of the fee page: after the discount form.
        $this->assertLessThan(
            strpos($html, 'id="section-discounted-events"'),
            strpos($html, 'id="section-event-fee"')
        );
    }

    // --------------------------------------------------------------- never public

    public function test_discount_never_appears_in_public_or_organizer_responses(): void
    {
        [$event, , $type] = $this->publishedEvent();
        $event->forceFill(['platform_fee_percent_override' => 5, 'platform_fee_discount_amount_minor' => null])->save();
        // The percent-override and fixed-amount forms are never both set; use the percent form here.
        $event->forceFill(['platform_fee_discount_amount_minor' => null])->save();

        $public = $this->getJson("/api/events/{$event->public_code}")->assertOk()->getContent();
        $this->assertStringNotContainsStringIgnoringCase('platform_fee', $public);
        $this->assertStringNotContainsStringIgnoringCase('discount', $public);
        $types = $this->getJson("/api/events/{$event->public_code}/ticket-types")->assertOk()->getContent();
        $this->assertStringNotContainsStringIgnoringCase('platform_fee', $types);
        $list = $this->getJson('/api/events')->assertOk()->getContent();
        $this->assertStringNotContainsStringIgnoringCase('platform_fee', $list);

        // The organizer's own event view carries no fee fields either.
        $owner = $this->user(Role::ORGANIZER, $event->organizer_id);
        $org = $this->as($owner)->getJson('/api/organizer/events')->assertOk()->getContent();
        $this->assertStringNotContainsStringIgnoringCase('platform_fee', $org);
    }

    // --------------------------------------------------------------- point 15: fee section unchanged

    public function test_point_15_fee_section_still_shows_ten_percent_read_only(): void
    {
        $admin = $this->super();
        $this->as($admin)->getJson('/api/admin/platform-settings')->assertOk()
            ->assertJsonPath('data.platform_fee_percent', 10)
            ->assertJsonPath('data.platform_fee_editable', false)
            ->assertJsonPath('data.event_opening_fee_bdt', 0);
        // Even a PUT that tries to change the percent cannot move it (DECISION-6).
        $this->as($admin)->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 0, 'platform_fee_percent' => 3])->assertOk();
        $this->as($admin)->getJson('/api/admin/platform-settings')->assertOk()->assertJsonPath('data.platform_fee_percent', 10);
    }
}
