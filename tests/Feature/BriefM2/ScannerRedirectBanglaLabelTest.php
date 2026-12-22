<?php

namespace Tests\Feature\BriefM2;

use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Brief M2 (A-Z QA 2026-12-23): signed-out /scanner server-redirects, বাংলা header label. */
class ScannerRedirectBanglaLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_out_scanner_server_redirects_with_no_shell(): void
    {
        $res = $this->get('/scanner');
        $res->assertStatus(302)->assertRedirect('/login?tab=staff&next=/scanner');
        $this->assertStringNotContainsString('loginEmail', (string) $res->getContent());
        $this->assertStringNotContainsString('scanner-assets', (string) $res->getContent());
    }

    public function test_staff_flag_cookie_and_connect_link_and_staff_bearer_get_shell(): void
    {
        $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk();
        $this->get('/scanner?event=00000000-0000-4000-8000-000000000001')->assertOk();

        $staff = $this->user(Role::STAFF);
        $token = $staff->createToken('m2')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->get('/scanner')->assertOk();

    }

    public function test_customer_bearer_alone_does_not_open_scanner(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $ctoken = $customer->createToken('m2')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($ctoken)->get('/scanner')->assertRedirect('/login?tab=staff&next=/scanner');
    }

    public function test_bangla_homepage_organizer_login_button_translated_desktop_and_mobile(): void
    {
        $html = $this->withUnencryptedCookie('tickabo_locale', 'bn')->get('/')->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'অর্গানাইজার লগইন'), 'desktop + mobile buttons');
        $this->assertStringNotContainsString('>Organizer Login<', $html);
    }
}
