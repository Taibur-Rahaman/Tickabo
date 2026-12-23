<?php

namespace Tests\Feature\BriefG;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Brief G item 10 (§H defect 3): the admin Balance page showed amounts to ONE
 * decimal (৳1,500.2, ৳13,501.8) instead of two-decimal currency format
 * (৳1,500.20). The Balance renderers use a dedicated money2() formatter;
 * the shared money() (Orders totals, KPI revenue, analytics) keeps its
 * trimmed format and is untouched.
 */
final class BalanceCurrencyFormatTest extends TestCase
{
    private string $js;

    protected function setUp(): void
    {
        parent::setUp();
        $this->js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
    }

    public function test_balance_amounts_format_to_two_decimals(): void
    {
        if ((new ExecutableFinder)->find('node') === null) {
            $this->markTestIncomplete('node not installed: the formatter was not executed.');
        }
        $this->assertSame(1, preg_match('/function money2\(minor\) \{.*?\n    \}/s', $this->js, $m),
            'money2() is defined in admin-dashboard.js');
        // Verified live numbers from §H: Money in ৳15,002, Commission ৳1,500.2,
        // After commission / Balance held ৳13,501.8; per-event ৳0.2 / ৳1.8.
        $cases = [
            [1500200, '৳15,002.00'], [150020, '৳1,500.20'], [1350180, '৳13,501.80'],
            [150000, '৳1,500.00'], [20, '৳0.20'], [180, '৳1.80'],
            [100, '৳1.00'], [0, '৳0.00'], [null, '৳0.00'],
        ];
        $driver = $m[0]."\nconst cases = ".json_encode($cases, JSON_UNESCAPED_UNICODE).";\n"
            ."for (const [input, expected] of cases) {\n"
            ."  const got = money2(input);\n"
            ."  if (got !== expected) { console.error(input + ' => ' + got + ' (expected ' + expected + ')'); process.exit(1); }\n"
            ."}\nconsole.log('OK');\n";
        $p = new Process(['node', '-e', $driver]);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), 'money2() output: '.$p->getErrorOutput().$p->getOutput());
        $this->assertSame("OK\n", $p->getOutput());
    }

    public function test_every_balance_render_site_uses_the_two_decimal_formatter(): void
    {
        // Summary cards (5), per-category text (1), payment history (1), event drill-down
        // row (5), per-event rows (5), per-organizer rows (3) = 20 call sites + 1 definition.
        // (Brief N items 6/10 added history + paid-out/remaining columns.)
        $this->assertSame(21, substr_count($this->js, 'money2('), '20 Balance call sites + the definition');
        $start = strpos($this->js, 'function showBalanceTotals');
        $end = strpos($this->js, '// ---- custom ticket', $start);
        $this->assertNotFalse($start, 'showBalanceTotals exists');
        $this->assertNotFalse($end, 'Balance section ends before the custom-ticket section');
        $balance = substr($this->js, $start, $end - $start);
        $this->assertSame(0, preg_match('/\bmoney\(/', $balance),
            'no bare money() call remains in the Balance renderers');
    }

    public function test_shared_money_formatter_keeps_its_trimmed_format_elsewhere(): void
    {
        $this->assertStringContainsString(
            'maximumFractionDigits: taka % 1 ? 2 : 0', $this->js,
            'shared money() still trims trailing zeros (Orders totals stay ৳15,002)');
        // Orders totals, KPI revenue, analytics and custom-ticket prices still use it.
        foreach (['kpiRevenue', 'summary.gross_minor', 'a.revenue_minor', 'it.price_minor'] as $site) {
            $this->assertStringContainsString($site, $this->js, $site.' still renders through money()');
        }
    }
}
