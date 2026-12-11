<?php

namespace Tests\Feature\BriefF;

use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Brief G item 9 (§H2): admin Balance page — after returning to Lifetime, the From/To fields
 * still displayed the previous custom range (11/01/2026–11/30/2026) although the subtitle said
 * "Range: lifetime" and the numbers were lifetime totals. The fields must clear when a
 * non-custom range is applied; a custom range must keep its dates.
 *
 * Runs the shipped admin-dashboard.js exactly as deployed, in Node, against a fake DOM and a
 * fake fetch (tests/Support/Dashboard/run-admin-balance.js) — the same style as the admin
 * sign-in script test (AdminLoginTest / run-admin-login.js).
 */
class BalanceStaleDateFieldsTest extends TestCase
{
    use RefreshDatabase;

    /** Runs the shipped page script through both filter scenarios and returns what it did. */
    private function runPage(): array
    {
        if ((new ExecutableFinder)->find('node') === null) {
            $this->markTestIncomplete('node not installed: the page script was not run.');
        }
        $p = new Process(['node', base_path('tests/Support/Dashboard/run-admin-balance.js')]);
        $p->setInput(json_encode([
            'script' => public_path('admin-assets/admin-dashboard.js'),
            'api' => rtrim(url('/api'), '/'),
        ]))->mustRun();

        return json_decode($p->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_returning_to_lifetime_clears_the_custom_from_and_to_fields(): void
    {
        $out = $this->runPage();

        // The §H2 defect: stale 11/01–11/30/2026 dates stayed visible under "Range: lifetime".
        $this->assertSame('', $out['lifetime']['from']);
        $this->assertSame('', $out['lifetime']['to']);
        // The lifetime request itself must not carry the stale custom dates either.
        $this->assertStringNotContainsString('from=', $out['lifetime']['call']);
        $this->assertStringNotContainsString('to=', $out['lifetime']['call']);
    }

    public function test_custom_range_keeps_its_from_and_to_fields(): void
    {
        $out = $this->runPage();

        // The fix must not clear dates that still belong to the applied range.
        $this->assertSame('2026-11-01', $out['custom']['from']);
        $this->assertSame('2026-11-30', $out['custom']['to']);
        $this->assertStringContainsString('from=2026-11-01', $out['custom']['call']);
        $this->assertStringContainsString('to=2026-11-30', $out['custom']['call']);
    }

    public function test_balance_shell_carries_the_range_fields_the_script_clears(): void
    {
        // The console markup is mounted client-side: the same URL, with the token and the
        // mount header, is what session.js sends (PanelLoginShellTest::mount).
        $super = $this->user(Role::SUPER_ADMIN);
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/auth/login', [
            'email' => $super->email, 'password' => 'password', 'portal' => 'admin',
        ])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $html = $this->withHeaders(['Authorization' => 'Bearer '.$token, 'X-Tickabo-Panel' => 'mount'])
            ->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('id="fBalanceRange"', $html);
        $this->assertStringContainsString('id="fBalanceFrom"', $html);
        $this->assertStringContainsString('id="fBalanceTo"', $html);
        $this->assertStringContainsString('id="balanceFilter"', $html);
    }
}
