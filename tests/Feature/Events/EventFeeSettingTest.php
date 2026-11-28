<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\PlatformSetting;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3.1 (OD-037) slice 1: the event-opening fee setting. Super Admin only; the fee
 * amount is TBD by the admin, default 0 until set (approval still required, no fee charged).
 */
class EventFeeSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_gets_default_fee_zero_and_can_set_it(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);

        $this->actingAs($super, 'sanctum')->getJson('/api/admin/platform-settings')
            ->assertOk()->assertJsonPath('data.event_opening_fee_bdt', 0);

        $this->actingAs($super, 'sanctum')->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 5000])
            ->assertOk()->assertJsonPath('data.event_opening_fee_bdt', 5000);

        $this->actingAs($super, 'sanctum')->getJson('/api/admin/platform-settings')
            ->assertOk()->assertJsonPath('data.event_opening_fee_bdt', 5000);
        $this->assertSame(5000, PlatformSetting::feeBdt());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'platform_setting.updated', 'actor_user_id' => $super->id, 'result' => 'success',
        ]);
        $this->assertDatabaseHas('platform_settings', ['key' => 'event_opening_fee_bdt', 'value' => '5000']);
    }

    public function test_fee_must_be_a_non_negative_integer(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);

        $this->actingAs($super, 'sanctum')->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => -1])
            ->assertStatus(422);
        $this->actingAs($super, 'sanctum')->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 'five'])
            ->assertStatus(422);
        $this->actingAs($super, 'sanctum')->putJson('/api/admin/platform-settings', [])
            ->assertStatus(422);
        $this->assertSame(0, PlatformSetting::feeBdt());
    }

    public function test_admin_without_grant_and_admin_with_grant_get_403(): void
    {
        $plain = $this->user(Role::ADMIN);
        $granted = $this->user(Role::ADMIN, null, ['orders.refund']);

        foreach ([$plain, $granted] as $admin) {
            $this->actingAs($admin, 'sanctum')->getJson('/api/admin/platform-settings')->assertForbidden();
            $this->actingAs($admin, 'sanctum')->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 100])
                ->assertForbidden();
            $this->assertDatabaseHas('audit_logs', [
                'action' => 'platform_setting', 'result' => 'denied', 'actor_user_id' => $admin->id,
            ]);
        }
        $this->assertSame(0, PlatformSetting::feeBdt());
    }

    public function test_organizer_gets_403(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);

        $this->actingAs($owner, 'sanctum')->getJson('/api/admin/platform-settings')->assertForbidden();
        $this->actingAs($owner, 'sanctum')->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 100])
            ->assertForbidden();
    }

    public function test_config_fallback_applies_when_no_row_exists_and_db_wins_over_config(): void
    {
        config(['tickabo.event_opening_fee_bdt' => 2500]);
        $this->assertSame(2500, PlatformSetting::feeBdt());

        PlatformSetting::query()->create(['key' => PlatformSetting::FEE_KEY, 'value' => '7000']);
        $this->assertSame(7000, PlatformSetting::feeBdt());
    }
}
