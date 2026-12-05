<?php

namespace Tests\Feature\Language;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/**
 * Phase 4 language workstream (owner decision 2026-11-30 ~14:28 — default English, Bengali
 * switchable from settings): the covered surface is the public home page plus the persistence
 * behind the switch. Default is English for a fresh user; switching to Bengali is stored on
 * the user record and survives sign-out/sign-in; each page renders fully in one language.
 */
final class LocaleSwitchTest extends TestCase
{
    use RefreshDatabase;

    public function test_fresh_user_defaults_to_english(): void
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Rafi Ahmed',
            'email' => 'rafi@example.test',
            'password' => 'Dhaka-Concert-2026',
        ])->assertCreated();

        $res->assertJsonPath('data.locale', 'en');
        $this->assertDatabaseHas('users', ['email' => 'rafi@example.test', 'locale' => 'en']);
    }

    public function test_home_page_defaults_to_english_with_no_bengali_chrome(): void
    {
        $content = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<html lang="en">', $content);
        $this->assertStringContainsString('Find events.', $content);
        $this->assertStringContainsString('lang="bn">বাংলা</a>', $content);
        $this->assertStringNotContainsString('ইভেন্ট খুঁজুন', $content);
        // No Bengali character anywhere on the page when there are no events — except the
        // switch label itself, which must read "বাংলা" in its own script so a Bengali reader
        // can find it. The chrome, the card/calendar strings and the script messages are English.
        $stripped = str_replace('>বাংলা</a>', '>SWITCH</a>', $content);
        $this->assertDoesNotMatchRegularExpression('/[\x{0980}-\x{09FF}]/u', $stripped);
    }

    public function test_switch_to_bengali_persists_across_sign_in(): void
    {
        $user = $this->user(Role::CUSTOMER);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/auth/me/locale', ['locale' => 'bn'])
            ->assertOk()
            ->assertJsonPath('data.locale', 'bn');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'locale' => 'bn']);

        // A fresh sign-in (new token) still reports Bengali: the choice lives on the record.
        $token = $this->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password',
        ])->assertOk()->json('token');
        $this->getJson('/api/auth/me', ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('data.locale', 'bn');

        // And the home page renders Bengali once the preference cookie carries the choice.
        $content = $this->withUnencryptedCookie('tickabo_locale', 'bn')->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="bn">', $content);
        $this->assertStringContainsString('ইভেন্ট খুঁজুন', $content);
        $this->assertStringContainsString('lang="en">English</a>', $content);
        $this->assertStringNotContainsString('Find events.', $content);
    }

    public function test_guest_switch_route_sets_the_cookie_and_returns(): void
    {
        $this->get('/locale/bn?next=/')
            ->assertRedirect('/')
            ->assertCookie('tickabo_locale', 'bn', false);

        $this->get('/locale/bn?next=https://example.test/')->assertRedirect('/');
        $this->get('/locale/bn?next=//example.test/')->assertRedirect('/');
    }

    public function test_unknown_locale_is_rejected_by_the_api_and_by_the_route(): void
    {
        $user = $this->user(Role::CUSTOMER);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/auth/me/locale', ['locale' => 'fr'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('locale');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'locale' => 'en']);

        $this->get('/locale/fr')->assertNotFound();
    }

    public function test_locale_update_requires_sign_in(): void
    {
        $this->putJson('/api/auth/me/locale', ['locale' => 'bn'])->assertUnauthorized();
    }

    public function test_lang_query_param_wins_for_one_request(): void
    {
        $content = $this->withUnencryptedCookie('tickabo_locale', 'en')->get('/?lang=bn')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="bn">', $content);
        $this->assertStringContainsString('ইভেন্ট খুঁজুন', $content);
    }

    public function test_english_homepage_file_covers_every_config_text(): void
    {
        $en = Lang::get('homepage', [], 'en');
        $this->assertIsArray($en);
        $this->assertSame(
            array_keys((array) config('homepage.texts', [])),
            array_keys($en),
            'lang/en/homepage.php must carry every config/homepage.php text, or the English page silently drops copy',
        );
        foreach ($en as $key => $value) {
            $this->assertIsString($value, "homepage text {$key} must be a string");
        }
    }

    public function test_bengali_homepage_keeps_the_existing_copy(): void
    {
        $content = $this->withUnencryptedCookie('tickabo_locale', 'bn')->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('Tickabo — ইভেন্ট খুঁজুন। টিকিট কাটুন।', $content);
        $this->assertStringContainsString('আসন্ন ইভেন্টসমূহ', $content);
    }
}
