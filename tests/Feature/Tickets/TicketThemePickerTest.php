<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Themes\TicketThemes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TicketPageReader;
use Tests\TestCase;

/**
 * OD-042 (Fix 2): theme-select picker — per-class gradients, admin override, picker page.
 * The picker UI is the gap Task 15 left: the organizer API existed, but no page ever let an
 * organizer pick a theme, and no admin could change one. One theme per event; each ticket class
 * (General / VIP / VVIP / Premium / Early Bird) gets its own gradient in the same family.
 * Revised 2026-11-28 (owner clarification): the 5 themes are 5 distinct full layouts, 1:1 with
 * the 5 design images — Purple Stub, Purple Full-Page, Maroon & Gold, Red & Black, White & Red.
 */
class TicketThemePickerTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private User $admin;

    private Event $event;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, $gate, $type] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        $this->admin = $this->user(Role::SUPER_ADMIN);
        [$this->ticket] = $this->paidTicket($type);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    // DECISION-5 (Brief E fix): theme saves go through the admin endpoint — the organizer
    // PUT refuses everyone without the `events.theme` grant. Same ThemeSave path, same body.
    private function saveTheme(array $body)
    {
        return $this->as($this->admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", $body);
    }

    private function adminShow(User $u)
    {
        return $this->as($u)->getJson("/api/admin/events/{$this->event->id}/ticket-theme");
    }

    private function auditRows(string $action)
    {
        return DB::table('audit_logs')->where('action', $action)->get();
    }

    public function test_seeded_class_gradients_are_distinct_but_in_the_same_family(): void
    {
        $theme = TicketThemes::resolve('purple-stub', null);
        $gradients = TicketThemes::classGradients($theme);
        $this->assertSame(TicketThemes::CLASSES, array_keys($gradients));
        $css = array_column($gradients, 'css');
        $this->assertSame(5, count(array_unique($css)), 'every class gets its own gradient');
        foreach ($gradients as $g) {
            $this->assertMatchesRegularExpression('/^linear-gradient\(\d+deg, #[0-9A-F]{6}, #[0-9A-F]{6}\)$/', $g['css']);
            $this->assertMatchesRegularExpression(TicketThemes::HEX, $g['from']);
            $this->assertMatchesRegularExpression(TicketThemes::HEX, $g['to']);
            $this->assertGreaterThanOrEqual(4.5, TicketThemes::contrast($this->mid($g), $g['on_gradient']), 'text on the gradient midpoint stays readable');
        }
        // General starts at the theme's primary. Its far stop is the accent pulled toward the midpoint,
        // only as far as white text needs to reach 4.5:1 there (on the pure accent it was 3.96:1).
        $this->assertSame('#7C3AED', $gradients['General']['from']);
        $this->assertSame('#984CF3', $gradients['General']['to']);
        $this->assertSame('linear-gradient(135deg, #7C3AED, #984CF3)', $gradients['General']['css']);
        // A gradient that already passes is left exactly as it was: the pure primary -> accent.
        $this->assertSame('linear-gradient(135deg, #DC2626, #111827)', TicketThemes::gradientForClass('General', TicketThemes::resolve('white-red', null))['css']);
    }

    /**
     * Known issue 3: the text colour was chosen from the gradient's midpoint only, so one end fell under
     * WCAG 4.5:1 in 14 of the 25 theme x class blends (white on the gold end of Maroon & Gold: 2.10:1).
     * The stops are narrowed, never recoloured, and the five themes' own colours are untouched.
     */
    public function test_class_text_reaches_wcag_aa_across_the_whole_gradient_in_every_theme_and_class(): void
    {
        $colours = [
            'purple-stub' => ['#7C3AED', '#A855F7'], 'purple-full' => ['#4C1D95', '#A855F7'], 'maroon-gold' => ['#6B0F1A', '#D4AF37'],
            'red-black' => ['#B91C1C', '#FACC15'], 'white-red' => ['#DC2626', '#111827'],
        ];
        $this->assertSame(array_keys($colours), array_keys(TicketThemes::builtIn()));
        $checked = 0;
        foreach ($colours as $key => [$primary, $accent]) {
            $theme = TicketThemes::resolve($key, null);
            $this->assertSame([$primary, $accent], [$theme['primary'], $theme['accent']], "{$key}: the theme colours are not changed");
            foreach (TicketThemes::classGradients($theme) as $class => $g) {
                $this->assertContains($g['on_gradient'], ['#FFFFFF', '#000000']);
                foreach (range(0, 16) as $i) {
                    $point = $this->between($g['from'], $g['to'], $i / 16);
                    $this->assertGreaterThanOrEqual(4.5, TicketThemes::contrast($g['on_gradient'], $point), "{$key} / {$class}: {$g['on_gradient']} on {$point}");
                }
                foreach ([$g['from'], $g['to']] as $stop) {
                    $this->assertTrue($this->inFamily($stop, $primary, $accent), "{$key} / {$class}: {$stop} stays a mix of the theme's two colours");
                }
                $checked++;
            }
        }
        $this->assertSame(25, $checked);
        // The worst case named in the report: white text now reads on both ends, and the maroon end is untouched.
        $worst = TicketThemes::gradientForClass('General', TicketThemes::resolve('maroon-gold', null));
        $this->assertSame(['#6B0F1A', '#FFFFFF'], [$worst['from'], $worst['on_gradient']]);
        $this->assertGreaterThanOrEqual(4.5, TicketThemes::contrast('#FFFFFF', $worst['to']));
        $this->assertNotSame('#D4AF37', $worst['to']);
    }

    private function between(string $a, string $b, float $t): string
    {
        $x = array_map('hexdec', str_split(ltrim($a, '#'), 2));
        $y = array_map('hexdec', str_split(ltrim($b, '#'), 2));
        $out = '';
        foreach ([0, 1, 2] as $i) {
            $out .= str_pad(dechex((int) round($x[$i] + ($y[$i] - $x[$i]) * $t)), 2, '0', STR_PAD_LEFT);
        }

        return '#'.strtoupper($out);
    }

    /** Every channel of $hex lies between the same channel of the two theme colours. */
    private function inFamily(string $hex, string $a, string $b): bool
    {
        $h = array_map('hexdec', str_split(ltrim($hex, '#'), 2));
        $x = array_map('hexdec', str_split(ltrim($a, '#'), 2));
        $y = array_map('hexdec', str_split(ltrim($b, '#'), 2));
        foreach ([0, 1, 2] as $i) {
            if ($h[$i] < min($x[$i], $y[$i]) || $h[$i] > max($x[$i], $y[$i])) {
                return false;
            }
        }

        return true;
    }

    private function mid(array $g): string
    {
        $a = array_map(fn ($h) => hexdec($h), str_split(ltrim($g['from'], '#'), 2));
        $b = array_map(fn ($h) => hexdec($h), str_split(ltrim($g['to'], '#'), 2));
        $out = '';
        foreach ([0, 1, 2] as $i) {
            $out .= str_pad(dechex((int) round(($a[$i] + $b[$i]) / 2)), 2, '0', STR_PAD_LEFT);
        }

        return '#'.strtoupper($out);
    }

    public function test_unknown_class_gets_a_stable_deterministic_gradient(): void
    {
        $theme = TicketThemes::resolve('white-red', null);
        $a = TicketThemes::gradientForClass('Student', $theme);
        $b = TicketThemes::gradientForClass('Student', $theme);
        $c = TicketThemes::gradientForClass('student', $theme);
        $this->assertSame($a['css'], $b['css'], 'same name, same gradient');
        $this->assertSame($a['css'], $c['css'], 'case-insensitive');
        $this->assertMatchesRegularExpression('/^linear-gradient\(\d+deg, #[0-9A-F]{6}, #[0-9A-F]{6}\)$/', $a['css']);
        // It is one of the seeded blends, never an invented colour.
        $seeded = array_column(TicketThemes::classGradients($theme), 'css');
        $this->assertContains($a['css'], $seeded);
    }

    public function test_custom_theme_gradients_follow_the_custom_colours(): void
    {
        $theme = TicketThemes::resolve(TicketThemes::CUSTOM, ['primary' => '#123456', 'accent' => '#ABCDEF', 'layout' => 'stub']);
        // Dark navy to pale blue is too wide for one text colour, so the dark stop is pulled in: the
        // gradient still ends on the custom accent, stays between the two custom colours, and reads.
        $g = TicketThemes::gradientForClass('General', $theme);
        $this->assertSame('#ABCDEF', $g['to']);
        $this->assertNotSame('#123456', $g['from']);
        $this->assertTrue($this->inFamily($g['from'], '#123456', '#ABCDEF'));
        $this->assertMatchesRegularExpression('/^linear-gradient\(135deg, #[0-9A-F]{6}, #ABCDEF\)$/', $g['css']);
        foreach ([$g['from'], $g['to']] as $stop) {
            $this->assertGreaterThanOrEqual(4.5, TicketThemes::contrast($g['on_gradient'], $stop));
        }
        // A custom pair that is already readable end to end is used exactly as chosen.
        $plain = TicketThemes::resolve(TicketThemes::CUSTOM, ['primary' => '#123456', 'accent' => '#1F4E79', 'layout' => 'stub']);
        $this->assertSame('linear-gradient(135deg, #123456, #1F4E79)', TicketThemes::gradientForClass('General', $plain)['css']);
        $this->assertNotSame(
            TicketThemes::gradientForClass('General', $theme)['css'],
            TicketThemes::gradientForClass('VIP', $theme)['css'],
        );
    }

    public function test_vip_ticket_renders_its_own_gradient_in_the_html_view(): void
    {
        $vip = TicketType::create([
            'event_id' => $this->event->id, 'name' => 'VIP', 'price_minor' => 150000, 'currency' => 'BDT',
            'total_quantity' => 20, 'max_per_order' => 2, 'status' => 'on_sale',
        ]);
        $this->saveTheme(['theme' => 'purple-stub'])->assertOk();
        // Portal QA #6: the theme is frozen at sale — the VIP ticket must be sold after the
        // theme is set for the new gradient to be its sale-time theme.
        [$vipTicket] = $this->paidTicket($vip);
        $expected = TicketThemes::gradientForClass('VIP', TicketThemes::resolve('purple-stub', null));
        $html = $this->as(User::findOrFail($vipTicket->holder_user_id))->get("/api/tickets/{$vipTicket->public_code}/view")
            ->assertOk()->getContent();
        $this->assertStringContainsString('data-class="VIP"', $html);
        $this->assertSame(TicketPageReader::bandOf($expected), TicketPageReader::band($html, 'header'), 'the header is the VIP gradient');
        $this->assertSame(TicketPageReader::bandOf($expected), TicketPageReader::band($html, 'footer'), 'and so is the footer strip');
        $this->assertNotSame('#7C3AED>#A855F7', TicketPageReader::band($html, 'header'), 'VIP is not the General gradient');
    }

    public function test_organizer_preview_uses_the_general_gradient(): void
    {
        $this->saveTheme(['theme' => 'purple-stub'])->assertOk();
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")
            ->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();
        $this->assertSame(TicketPageReader::bandOf(TicketThemes::gradientForClass('General', TicketThemes::resolve('purple-stub', null))), TicketPageReader::band($html, 'header'));
        $this->assertSame('#7C3AED>#984CF3', TicketPageReader::band($html, 'header'));
    }

    public function test_organizer_show_returns_the_catalogue_and_class_gradients(): void
    {
        $this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/ticket-theme")->assertOk()
            ->assertJsonPath('data.theme.key', 'purple-full')
            ->assertJsonCount(5, 'data.themes')
            ->assertJsonPath('data.themes.1.key', 'purple-full')
            ->assertJsonPath('data.themes.1.layout', 'banner')
            ->assertJsonPath('data.themes.1.page', 'light')
            ->assertJsonPath('data.themes.1.grid', 'dark')
            ->assertJsonPath('data.themes.1.class_gradients.General.css', 'linear-gradient(135deg, #4C1D95, #9B4DE9)')
            ->assertJsonPath('data.themes.1.class_gradients.General.on_gradient', '#FFFFFF')
            ->assertJsonCount(5, 'data.class_gradients');
    }

    public function test_super_admin_can_change_the_theme_and_it_is_audited(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->adminShow($admin)->assertOk()->assertJsonPath('data.theme.key', 'purple-full');
        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", ['theme' => 'maroon-gold'])->assertOk()
            ->assertJsonPath('data.theme.key', 'maroon-gold');
        $this->assertSame('maroon-gold', $this->event->fresh()->ticket_theme);
        $row = $this->auditRows('event.ticket_theme_updated')->firstWhere('resource_id', $this->event->id);
        $this->assertNotNull($row);
        $this->assertTrue(json_decode($row->metadata, true)['by_admin']);
    }

    public function test_admin_with_the_grant_can_change_it_plain_admin_cannot(): void
    {
        $granted = $this->user(Role::ADMIN, null, ['events.theme']);
        $this->as($granted)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", ['theme' => 'red-black'])->assertOk()
            ->assertJsonPath('data.theme.key', 'red-black');

        $plain = $this->user(Role::ADMIN);
        $this->as($plain)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", ['theme' => 'white-red'])->assertForbidden();
        $this->assertSame('red-black', $this->event->fresh()->ticket_theme, 'denied change did not land');
        $denied = $this->auditRows('ticket_theme')->firstWhere('result', 'denied');
        $this->assertNotNull($denied);
    }

    public function test_organizer_and_customer_cannot_use_the_admin_routes(): void
    {
        $this->adminShow($this->host)->assertForbidden();
        $this->as($this->host)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", ['theme' => 'red-black'])->assertForbidden();
        $customer = $this->user(Role::CUSTOMER);
        $this->adminShow($customer)->assertForbidden();
    }

    public function test_admin_preview_uses_the_general_gradient(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-stub'])->assertOk();
        $html = $this->as($admin)->get("/api/admin/events/{$this->event->id}/ticket-theme/preview")
            ->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();
        $this->assertSame(TicketPageReader::bandOf(TicketThemes::gradientForClass('General', TicketThemes::resolve('purple-stub', null))), TicketPageReader::band($html, 'header'));
    }

    public function test_picker_page_renders_a_shell_with_no_data_no_cookie_and_strict_headers(): void
    {
        $res = $this->get("/organizer/events/{$this->event->id}/theme")->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $csp = $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("connect-src 'self'", $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $res->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertEmpty($res->headers->getCookies(), 'the page sets no cookies (bearer token only)');

        $html = $res->getContent();
        $this->assertStringContainsString('id="loginForm"', $html);
        // PATCH-13: an anonymous visitor gets the login shell only; the panel markup comes with a bearer token.
        $this->assertStringContainsString('<meta name="tickabo-session" content="shell">', $html);
        $this->assertStringNotContainsString('id="themeGrid"', $html, 'no panel markup in the anonymous shell');
        $html = $this->panelPage("/organizer/events/{$this->event->id}/theme", $this->host)->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="tickabo-session" content="signed-in">', $html);
        $this->assertStringContainsString('id="themeGrid"', $html);
        // The layered rebuild's controls (Brief E follow-up item 5 replaces the old Brief D panel:
        // background/header uploads are now preset rows + dropzone/file inputs, and the old display
        // form is the text-tone / fit / page-size segments).
        $this->assertStringContainsString('id="bgPresets"', $html);
        $this->assertStringContainsString('id="bgDropZone"', $html);
        $this->assertStringContainsString('id="bgFile"', $html);
        $this->assertStringContainsString('id="headerPresets"', $html);
        $this->assertStringContainsString('id="headFile"', $html);
        $this->assertStringContainsString('id="printBtn"', $html);
        $this->assertStringContainsString('id="saveDesignBtn"', $html);
        $this->assertStringContainsString('id="saveClass"', $html);
        $this->assertStringContainsString('id="textToneSeg"', $html);
        $this->assertStringContainsString('id="fitSeg"', $html);
        $this->assertStringContainsString('id="pageSeg"', $html);
        $this->assertStringContainsString('id="glassOpacity"', $html);
        $this->assertStringContainsString('id="backgroundPosition"', $html);
        $this->assertStringContainsString('id="headerPosition"', $html);
        $this->assertStringContainsString('id="customForm"', $html);
        $this->assertStringContainsString('id="previewBox"', $html);
        // The layered Studio's panels, in order (the old 11-step Brief D order went with that panel).
        $order = ['Event &amp; category', 'Page customise', '01 — Page Background', '02 — Theme &amp; Glass Effect', '03 — Header Artwork', '04 — Page Size', 'Ticket info', '05 — Print &amp; Save'];
        $pos = -1;
        foreach ($order as $step) {
            $p = strpos($html, $step);
            $this->assertNotFalse($p, "step '{$step}' is labelled in the panel");
            $this->assertGreaterThan($pos, $p, "step '{$step}' comes after the previous step");
            $pos = $p;
        }
        $this->assertStringContainsString('name="tickabo-event" content="'.$this->event->id.'"', $html);
        $this->assertStringContainsString('/organizer-assets/event-theme.js', $html);
        $this->assertStringContainsString('/organizer-assets/event-theme.css', $html);
        $this->assertStringContainsString('Forgot your password?', $html);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
        $this->assertStringNotContainsString('href="/admin', $html, 'no static link into the admin panel (the back link is set by role in JS)');
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertStringNotContainsString('localStorage', $js);
        $this->assertStringNotContainsString('sessionStorage', $js);
        $this->assertStringContainsString("'/organizer/events/'", $js);
        $this->assertStringContainsString("'/admin/events/'", $js);
        $this->assertStringContainsString("'/ticket-theme'", $js);
        $this->assertStringContainsString("'/banner/preset'", $js);
        $this->assertStringContainsString("'bgFile'", $js);
        $this->assertStringContainsString("'glassOpacity'", $js);
        $this->assertStringContainsString("'fitSeg'", $js);
        $this->assertStringContainsString("'backgroundPosition'", $js);
        $this->assertStringContainsString("'headerPosition'", $js);
        $this->assertStringContainsString("'/background'", $js, 'the admin background upload path is wired');
        $this->assertStringContainsString('uploadBackground', $js);
        $this->assertStringContainsString("'headFile'", $js);
        $this->assertStringContainsString("'printBtn'", $js);
        $this->assertStringContainsString("'saveDesignBtn'", $js);
        $this->assertStringContainsString("'/preview?class='", $js);
        $this->assertStringContainsString('printPreview', $js);
        $this->assertStringContainsString('saveForCategory', $js);
        $this->assertStringContainsString("'textToneSeg'", $js);
        $this->assertStringContainsString("'tickabo-event'", $js);
    }

    /** The colour at the centre of an embedded image, as [r, g, b]. */
    private function centreColour(string $bytes): array
    {
        $img = imagecreatefromstring($bytes);
        $c = imagecolorat($img, intdiv(imagesx($img), 2), intdiv(imagesy($img), 2));
        imagedestroy($img);

        return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
    }

    private function png(int $w, int $h, int $r = 200, int $g = 30, int $b = 90): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, $r, $g, $b));
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'tb');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'logo.png', 'image/png', null, true);
    }

    public function test_display_options_persist_and_survive_a_theme_change(): void
    {
        $this->saveTheme(['theme' => 'maroon-gold', 'text_color' => 'white', 'header_text_tone' => 'light', 'fit' => 'page', 'page_size' => 'A3'])->assertOk()
            ->assertJsonPath('data.display_options.text_color', 'white')
            ->assertJsonPath('data.display_options.header_text_tone', 'light')
            ->assertJsonPath('data.display_options.fit', 'page')
            ->assertJsonPath('data.display_options.page_size', 'A3')
            ->assertJsonPath('data.header_text_color', '#FFFFFF');
        // A theme change without options keeps them.
        $this->saveTheme(['theme' => 'red-black'])->assertOk()
            ->assertJsonPath('data.display_options.text_color', 'white')
            ->assertJsonPath('data.display_options.header_text_tone', 'light')
            ->assertJsonPath('data.display_options.page_size', 'A3');
        // Invalid values are rejected and land nothing.
        $this->saveTheme(['theme' => 'red-black', 'text_color' => 'pink'])->assertUnprocessable();
        $this->saveTheme(['theme' => 'red-black', 'header_text_tone' => 'bright'])->assertUnprocessable();
        $this->saveTheme(['theme' => 'red-black', 'fit' => 'stretch'])->assertUnprocessable();
        $this->saveTheme(['theme' => 'red-black', 'page_size' => 'A5'])->assertUnprocessable();
        $this->assertSame('red-black', $this->event->fresh()->ticket_theme);
    }

    public function test_text_colour_auto_adapts_and_the_guard_never_matches_the_background(): void
    {
        // No banner, dark page (maroon-gold): auto is white.
        $this->saveTheme(['theme' => 'maroon-gold'])->assertOk()
            ->assertJsonPath('data.header_text_color', '#FFFFFF');
        // No banner, light page (purple-full, white page): auto is black.
        $this->saveTheme(['theme' => 'purple-full'])->assertOk()
            ->assertJsonPath('data.header_text_color', '#000000');
        // Manual white on a light page is flipped to black by the guard (never white-on-white).
        $this->saveTheme(['theme' => 'purple-full', 'text_color' => 'white'])->assertOk()
            ->assertJsonPath('data.header_text_color', '#000000');
        // Manual black on a dark page is flipped to white (never black-on-black).
        $this->saveTheme(['theme' => 'maroon-gold', 'text_color' => 'black'])->assertOk()
            ->assertJsonPath('data.header_text_color', '#FFFFFF');
        // Manual white on a dark page stays white.
        $this->saveTheme(['theme' => 'maroon-gold', 'text_color' => 'white'])->assertOk()
            ->assertJsonPath('data.header_text_color', '#FFFFFF');
    }

    public function test_text_colour_follows_an_uploaded_banner(): void
    {
        // Light theme page, then a solid black banner: auto text turns white.
        $this->saveTheme(['theme' => 'purple-full'])->assertOk()
            ->assertJsonPath('data.header_text_color', '#000000');
        $this->as($this->host)->post("/api/organizer/events/{$this->event->id}/ticket-theme/banner", ['banner' => $this->png(100, 100, 0, 0, 0)], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/ticket-theme")->assertOk()
            ->assertJsonPath('data.header_text_color', '#FFFFFF');
        // And a solid white banner turns it back to black.
        $this->as($this->host)->post("/api/organizer/events/{$this->event->id}/ticket-theme/banner", ['banner' => $this->png(100, 100, 255, 255, 255)], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/ticket-theme")->assertOk()
            ->assertJsonPath('data.header_text_color', '#000000');
    }

    public function test_admin_can_set_display_options_and_upload_a_header_banner(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", ['theme' => 'white-red', 'text_color' => 'black', 'fit' => 'page', 'page_size' => 'Legal'])->assertOk()
            ->assertJsonPath('data.display_options.text_color', 'black')
            ->assertJsonPath('data.display_options.fit', 'page')
            ->assertJsonPath('data.display_options.page_size', 'Legal');
        $this->as($admin)->post("/api/admin/events/{$this->event->id}/ticket-theme/banner", ['banner' => $this->png(100, 100, 20, 20, 60)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.has_banner', true);
        $this->assertNotNull($this->event->fresh()->ticket_banner_path);
        $plain = $this->user(Role::ADMIN);
        $this->as($plain)->post("/api/admin/events/{$this->event->id}/ticket-theme/banner", ['banner' => $this->png(100, 100)], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_catalogue_and_show_carry_the_header_background_presets(): void
    {
        $this->as($this->host)->getJson('/api/organizer/ticket-themes')->assertOk()
            ->assertJsonPath('data.header_background_presets.0.key', 'header-background-purple')
            ->assertJsonPath('data.header_background_presets.1.key', 'header-background-sunset')
            ->assertJsonPath('data.header_background_presets.0.url', '/ticket-assets/header-backgrounds/header-background-purple.png')
            ->assertJsonPath('data.header_background_presets.0.for_themes', ['purple-stub', 'purple-full']);
        $this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/ticket-theme")->assertOk()
            ->assertJsonPath('data.header_background_presets.1.key', 'header-background-sunset')
            ->assertJsonPath('data.has_banner', false);
    }

    public function test_organizer_applies_a_preset_header_background_and_it_is_audited(): void
    {
        // The sunset preset is ~2.1 MB — it must pass BannerStore (max_kb raised for the presets).
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/ticket-theme/banner/preset", ['preset' => 'header-background-sunset'])
            ->assertCreated()
            ->assertJsonPath('data.has_banner', true);
        $path = $this->event->fresh()->ticket_banner_path;
        $this->assertNotNull($path);
        $this->assertTrue(Storage::disk(config('ticket_themes.banner.disk'))->exists($path));
        $row = $this->auditRows('event.ticket_banner_preset')->firstWhere('resource_id', $this->event->id);
        $this->assertNotNull($row);
        $this->assertSame('header-background-sunset', json_decode($row->metadata, true)['preset']);
    }

    public function test_preset_rejects_an_unknown_key_and_another_organizer(): void
    {
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/ticket-theme/banner/preset", ['preset' => 'no-such-preset'])
            ->assertUnprocessable();
        $this->assertNull($this->event->fresh()->ticket_banner_path, 'rejected preset landed nothing');
        $other = $this->user(Role::ORGANIZER, $this->organizer('Other Org')->id);
        $this->as($other)->postJson("/api/organizer/events/{$this->event->id}/ticket-theme/banner/preset", ['preset' => 'header-background-purple'])
            ->assertForbidden();
        $this->assertNull($this->event->fresh()->ticket_banner_path, 'denied preset landed nothing');
    }

    public function test_admin_can_apply_a_preset_header_background_and_plain_admin_cannot(): void
    {
        // Header upload belongs to moderator + organizer + admin ("moderator" is the admin panel:
        // no separate moderator role exists). The full-background upload is moderator + admin only
        // and does not exist yet (no background slot in code) — see OD-042.
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->adminShow($admin)->assertOk()
            ->assertJsonPath('data.header_background_presets.0.key', 'header-background-purple')
            ->assertJsonPath('data.has_banner', false);
        $this->as($admin)->postJson("/api/admin/events/{$this->event->id}/ticket-theme/banner/preset", ['preset' => 'header-background-purple'])
            ->assertCreated()
            ->assertJsonPath('data.has_banner', true);
        $this->assertNotNull($this->event->fresh()->ticket_banner_path);
        $row = $this->auditRows('event.ticket_banner_preset')->firstWhere('resource_id', $this->event->id);
        $this->assertNotNull($row);
        $this->assertTrue(json_decode($row->metadata, true)['by_admin']);
        $plain = $this->user(Role::ADMIN);
        $this->as($plain)->postJson("/api/admin/events/{$this->event->id}/ticket-theme/banner/preset", ['preset' => 'header-background-purple'])
            ->assertForbidden();
    }


    public function test_catalogue_is_exactly_the_five_design_layouts_in_order(): void
    {
        $themes = TicketThemes::builtIn();
        $this->assertSame(['purple-stub', 'purple-full', 'maroon-gold', 'red-black', 'white-red'], array_keys($themes));
        $this->assertSame('stub', TicketThemes::resolve('purple-stub', null)['layout']);
        $this->assertSame('banner', TicketThemes::resolve('purple-full', null)['layout']);
        $this->assertSame('stub', TicketThemes::resolve('maroon-gold', null)['layout']);
        $this->assertSame('stub', TicketThemes::resolve('red-black', null)['layout']);
        $this->assertSame('stub', TicketThemes::resolve('white-red', null)['layout']);
        $this->assertSame('dark', TicketThemes::resolve('purple-stub', null)['page']);
        $this->assertSame('light', TicketThemes::resolve('purple-full', null)['page']);
        $this->assertSame('light', TicketThemes::resolve('purple-stub', null)['grid']);
        $this->assertSame('dark', TicketThemes::resolve('purple-full', null)['grid']);
        $this->assertSame('dark', TicketThemes::resolve('maroon-gold', null)['terms']);
        $this->assertSame('light', TicketThemes::resolve('white-red', null)['terms']);
        $this->assertSame('sans-bold', TicketThemes::resolve('white-red', null)['title']);
        $this->assertSame('serif-italic', TicketThemes::resolve('purple-stub', null)['title']);
        $this->assertSame('solid', TicketThemes::resolve('purple-full', null)['pill']);
        $this->assertSame('outline', TicketThemes::resolve('purple-stub', null)['pill']);
    }

    public function test_stub_theme_renders_admit_one_and_banner_theme_does_not(): void
    {
        // Portal QA #6: the theme is frozen at sale — each layout is checked on a ticket sold
        // after that theme was set, not on the ticket sold before either change (setUp).
        $type = TicketType::query()->where('event_id', $this->event->id)->firstOrFail();
        $this->saveTheme(['theme' => 'purple-stub'])->assertOk();
        [$stubTicket] = $this->paidTicket($type);
        $stub = $this->as(User::findOrFail($stubTicket->holder_user_id))->get("/api/tickets/{$stubTicket->public_code}/view")->assertOk()->getContent();
        $this->assertSame(['ADMIT ONE'], TicketPageReader::lines($stub, 'stub.admit'));
        $this->assertStringContainsString('data-layout="stub"', $stub);
        $this->assertSame(['Terms & Conditions'], TicketPageReader::lines($stub, 'terms.heading'));
        $this->assertSame(['Ticketing Partner: ', 'Tickabo'], TicketPageReader::lines($stub, 'partner'));

        $this->saveTheme(['theme' => 'purple-full'])->assertOk();
        [$bannerTicket] = $this->paidTicket($type);
        $banner = $this->as(User::findOrFail($bannerTicket->holder_user_id))->get("/api/tickets/{$bannerTicket->public_code}/view")->assertOk()->getContent();
        $this->assertStringNotContainsString('ADMIT ONE', $banner);
        $this->assertSame([], TicketPageReader::shapes($banner, 'stub.outline'), 'a banner layout has no stub');
        $this->assertStringContainsString('data-layout="banner"', $banner);
        $this->assertStringContainsString('data-theme="purple-full"', $banner);
    }

    public function test_legacy_theme_keys_fall_back_to_the_default_layout(): void
    {
        // Coordinator correction 2026-11-28: the default is purple-full (the approved 05:57 sample
        // is the Full-Page design), not purple-stub.
        $this->assertSame('purple-full', TicketThemes::resolve('concert', null)['key']);
        $this->assertSame('purple-full', TicketThemes::resolve('minimal', null)['key']);
        $this->assertSame('purple-full', TicketThemes::resolve('wedding', null)['key']);
        $this->assertSame('banner', TicketThemes::resolve('concert', null)['layout']);
    }

    public function test_no_theme_text_anywhere_on_any_public_page(): void
    {
        [$event] = $this->publishedEvent();
        $home = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('ticket-theme', $home);
        $this->assertStringNotContainsString('Ticket theme', $home);
    }

    public function test_design_saves_per_ticket_category_and_renders_per_class(): void
    {
        // VIP gets red-black; the event theme stays the default for everyone else.
        $this->saveTheme(['theme' => 'red-black', 'class' => 'VIP'])->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'red-black')
            ->assertJsonPath('data.classes', ['General', 'VIP']); // Brief E §8: the event's own + saved names only
        $this->assertNull($this->event->fresh()->ticket_theme, 'a per-category save does not touch the event theme');
        // Premium gets maroon-gold; VIP keeps red-black.
        $this->saveTheme(['theme' => 'maroon-gold', 'class' => 'Premium'])->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'red-black')
            ->assertJsonPath('data.class_designs.Premium.theme', 'maroon-gold');
        // A name that cannot be a category name is rejected, and nothing is stored for it.
        foreach (["Stu\ndent", "Tab\there", str_repeat('x', 101)] as $bad) {
            $this->saveTheme(['theme' => 'red-black', 'class' => $bad])->assertUnprocessable();
        }
        $this->assertSame(['VIP', 'Premium'], array_keys($this->event->fresh()->ticket_theme_colors['by_class']));
        // Render: VIP sees red-black, Premium sees maroon-gold, General sees the event default.
        $fresh = $this->event->fresh();
        $this->assertSame('red-black', TicketThemes::forEvent($fresh, 'VIP')['key']);
        $this->assertSame('maroon-gold', TicketThemes::forEvent($fresh, 'Premium')['key']);
        $this->assertSame('purple-full', TicketThemes::forEvent($fresh, 'General')['key']);
        // The VIP preview shows the VIP gradient, not the General one.
        $vipBand = TicketPageReader::bandOf(TicketThemes::gradientForClass('VIP', TicketThemes::resolve('red-black', null)));
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview?class=VIP")->assertOk()->getContent();
        $this->assertSame($vipBand, TicketPageReader::band($html, 'header'));
        // The admin can save a per-category design too, and it is audited with the class.
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", ['theme' => 'white-red', 'class' => 'VVIP'])->assertOk()
            ->assertJsonPath('data.class_designs.VVIP.theme', 'white-red');
        $rows = $this->auditRows('event.ticket_theme_updated');
        $this->assertTrue($rows->contains(fn ($r) => str_contains((string) $r->metadata, 'VVIP')), 'the admin per-category save is audited');
    }

    public function test_preview_page_is_a_true_a4_page_by_default_with_side_space_and_no_clipping(): void
    {
        // A4 is the default page size; the full ticket fits inside one A4 page.
        $this->assertSame('A4', TicketThemes::displayOptions(null)['page_size']);
        $this->assertSame('A4', TicketThemes::resolve('purple-full', null)['page_size']);
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")->assertOk()->getContent();
        // Brief I: the preview is the sheet itself — the page drawing at the A4 size, printed edge to edge,
        // with the 10 mm margins INSIDE the drawing (exactly as in the PDF).
        $this->assertStringContainsString('@page { size: 210mm 297mm; margin: 0; }', $html);
        $this->assertStringContainsString('data-paper="A4"', $html);
        $this->assertEqualsWithDelta([595.28, 841.89], TicketPageReader::size($html), 0.01, 'the page is A4, in points');
        [$left, $top, $right, $bottom] = TicketPageReader::bounds($html, 'veil');
        $this->assertEqualsWithDelta([28.35, 28.35, 566.93, 813.54], [$left, $top, $right, $bottom], 0.01, 'the ticket runs margin to margin: 10 mm on every side, nothing cut off at the bottom');
        $this->assertStringContainsString('@media print', $html);
        $this->assertStringContainsString('page-break-inside: avoid', $html, 'the page never splits when printed');
        // Legal is selectable and sizes the page. The picker shows no fixed-size labels — the demo
        // has none; the designer specs stay in the API (asset_specs) instead.
        $this->saveTheme(['theme' => 'purple-full', 'page_size' => 'Legal'])->assertOk();
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")->assertOk()->getContent();
        $this->assertStringContainsString('@page { size: 216mm 356mm; margin: 0; }', $html);
        $this->assertStringContainsString('data-paper="Legal"', $html);
        $picker = $this->get("/organizer/events/{$this->event->id}/theme")->assertOk()->getContent();
        $this->assertStringNotContainsString('header 1400×560', $picker);
        $this->assertStringNotContainsString('footer 1400×100', $picker);
        $this->assertStringNotContainsString('2480×3508', $picker);
        // The panel preview box itself never clips the page.
        $css = file_get_contents(public_path('organizer-assets/event-theme.css'));
        preg_match('/\.preview-box\s*\{[^}]*\}/', $css, $m);
        $this->assertNotEmpty($m, 'a .preview-box rule exists');
        $this->assertStringNotContainsString('overflow', $m[0]);
        $this->assertStringNotContainsString('max-height', $m[0]);
    }

    public function test_glass_opacity_and_crop_fit_position_options_persist_with_defaults(): void
    {
        // Defaults: glass 12 (very low), background cover + centre, header centre.
        $opts = TicketThemes::displayOptions(null);
        $this->assertSame(12, $opts['glass_opacity']);
        $this->assertSame('cover', $opts['background_fit']);
        $this->assertSame('center', $opts['background_position']);
        $this->assertSame('center', $opts['header_position']);
        $this->assertSame(2480, TicketThemes::assetSpecs()['background_a4']['width']);
        $this->assertSame(3508, TicketThemes::assetSpecs()['background_a4']['height']);
        // Persisted through the organizer route, and they survive a theme change.
        $this->saveTheme(['theme' => 'maroon-gold', 'glass_opacity' => 45, 'background_fit' => 'contain', 'background_position' => 'top', 'header_position' => 'top'])->assertOk()
            ->assertJsonPath('data.display_options.glass_opacity', 45)
            ->assertJsonPath('data.display_options.background_fit', 'contain')
            ->assertJsonPath('data.display_options.background_position', 'top')
            ->assertJsonPath('data.display_options.header_position', 'top');
        $this->saveTheme(['theme' => 'red-black'])->assertOk()
            ->assertJsonPath('data.display_options.glass_opacity', 45, 'a theme change never wipes the glass/crop choices')
            ->assertJsonPath('data.display_options.background_fit', 'contain');
        // Out-of-range and unknown values are rejected, never stored. Stretch is a valid background
        // fit (the demo's Stretch) and persists like cover/contain.
        $this->saveTheme(['theme' => 'purple-full', 'glass_opacity' => 101])->assertUnprocessable();
        $this->saveTheme(['theme' => 'purple-full', 'glass_opacity' => -1])->assertUnprocessable();
        $this->saveTheme(['theme' => 'purple-full', 'background_fit' => 'stretch'])->assertOk()
            ->assertJsonPath('data.display_options.background_fit', 'stretch');
        $this->saveTheme(['theme' => 'purple-full', 'background_position' => 'left'])->assertUnprocessable();
    }

    public function test_asset_specs_are_the_300dpi_designer_sizes(): void
    {
        $specs = TicketThemes::assetSpecs();
        $this->assertSame(['width' => 2480, 'height' => 3508], ['width' => $specs['background_a4']['width'], 'height' => $specs['background_a4']['height']]);
        $this->assertSame(['width' => 3508, 'height' => 4961], ['width' => $specs['background_a3']['width'], 'height' => $specs['background_a3']['height']]);
        $this->assertSame(['width' => 2550, 'height' => 4200], ['width' => $specs['background_legal']['width'], 'height' => $specs['background_legal']['height']]);
        $this->assertSame(['width' => 1400, 'height' => 560], ['width' => $specs['header']['width'], 'height' => $specs['header']['height']]);
        $this->assertSame(['width' => 1400, 'height' => 100], ['width' => $specs['footer']['width'], 'height' => $specs['footer']['height']]);
        $this->assertSame(['width' => 1600, 'height' => 1000], ['width' => $specs['poster']['width'], 'height' => $specs['poster']['height']]);
        $this->as($this->host)->getJson('/api/organizer/ticket-themes')->assertOk()
            ->assertJsonPath('data.asset_specs.background_a4.width', 2480)
            ->assertJsonPath('data.asset_specs.header.width', 1400);
    }

    public function test_full_page_background_upload_is_admin_only_and_renders_as_layer_one(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        // The organizer side has NO background endpoint at all — not even a 403, a 404.
        $this->as($this->host)->post("/api/organizer/events/{$this->event->id}/ticket-theme/background", ['background' => $this->png(200, 200)], ['Accept' => 'application/json'])
            ->assertNotFound();
        // A plain Admin without the grant is refused server-side (403 + audit row).
        $plain = $this->user(Role::ADMIN);
        $this->as($plain)->post("/api/admin/events/{$this->event->id}/ticket-theme/background", ['background' => $this->png(200, 200)], ['Accept' => 'application/json'])
            ->assertForbidden();
        // Super Admin uploads: stored, embedded, and reported.
        $this->as($admin)->post("/api/admin/events/{$this->event->id}/ticket-theme/background", ['background' => $this->png(200, 200, 10, 60, 120)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.has_background', true)
            ->assertJsonPath('data.can_upload_background', true);
        $path = TicketThemes::backgroundPath($this->event->fresh()->ticket_theme_colors);
        $this->assertNotNull($path);
        $this->assertTrue(Storage::disk(config('ticket_themes.background.disk'))->exists($path));
        $row = $this->auditRows('event.ticket_background_uploaded')->firstWhere('resource_id', $this->event->id);
        $this->assertNotNull($row);
        // The organizer sees it, but cannot upload one.
        $this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/ticket-theme")->assertOk()
            ->assertJsonPath('data.has_background', true)
            ->assertJsonPath('data.can_upload_background', false);
        // The ticket renders the background as a full-page layer with the glass veil at the
        // default opacity — and the header no longer hides it behind a solid panel.
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")->assertOk()->getContent();
        $this->assertCount(1, TicketPageReader::images($html, 'background'), 'the background is embedded, never linked');
        $this->assertEqualsWithDelta([0.0, 0.0, 595.28, 841.89], TicketPageReader::box($html, 'background'), 0.01, 'layer 1 covers the whole page');
        $veil = TicketPageReader::shape($html, 'veil');
        $this->assertSame(['#FFFFFF', 0.12], [$veil['fill'], $veil['opacity']], 'the glass veil at the default 12% opacity');
        [$left, , $right] = TicketPageReader::bounds($html, 'grid');
        $this->assertEqualsWithDelta(538.58, $right - $left, 0.01, 'the ticket spans the usable width (~190 mm)');
        $this->assertStringNotContainsString('backdrop-filter', $html, 'glass is a translucent fill, never backdrop-filter');
        $this->assertSame([], TicketPageReader::shapes($html, 'header'), 'the header no longer hides the background behind a solid panel');
        $this->assertSame([], TicketPageReader::shapes($html, 'stub'), 'nor does the stub');
        // Remove it again (admin only).
        $this->as($this->host)->delete("/api/organizer/events/{$this->event->id}/ticket-theme/background")->assertNotFound();
        $this->as($admin)->delete("/api/admin/events/{$this->event->id}/ticket-theme/background")->assertOk()
            ->assertJsonPath('data.has_background', false);
        $this->assertNull(TicketThemes::backgroundPath($this->event->fresh()->ticket_theme_colors));
    }

    public function test_ticket_html_has_no_height_shrink_scaling_and_no_dev_text(): void
    {
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")->assertOk()->getContent();
        // No height-shrink scaling: only text-transform (letter casing) may appear, never a
        // scale/translate/rotate/zoom transform.
        $this->assertDoesNotMatchRegularExpression('/transform\s*:\s*(scale|translate|rotate|zoom)/i', $html);
        $this->assertStringNotContainsString('zoom:', $html);
        $this->assertStringNotContainsString('backdrop-filter', $html);
        $this->assertStringNotContainsString('ChatGPT', $html);
        $this->assertStringNotContainsString('debug', strtolower($html));
        [$left, , $right] = TicketPageReader::bounds($html, 'grid');
        $this->assertEqualsWithDelta(538.58, $right - $left, 0.01, 'the ticket is 190 mm wide on the 210 mm sheet');
        $this->assertStringContainsString('width="100%"', $html, 'the page stays pinned at full width — width never narrows');
        $css = file_get_contents(public_path('organizer-assets/event-theme.css'));
        $this->assertStringNotContainsString('zoom', $css);
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertStringNotContainsString('zoom', $js);
        // Brief H-A1 v2 (A1-3): the ONE transform allowed in the Studio assets is the preview
        // frame scaling — transform: scale(columnWidth / 794) on the preview iframe element
        // only, so the on-screen render matches the printed ticket. The ticket HTML itself
        // is never scaled (the regex above), and no translate/rotate/zoom transform is used
        // anywhere in the Studio assets. (fitFrame itself is pinned by StudioUiRedesignTest.)
        $this->assertDoesNotMatchRegularExpression('/transform\\s*:\\s*(translate|rotate|zoom)/i', $css.$js);
        $this->assertStringContainsString('function fitFrame', $js);
    }

    public function test_per_category_template_keeps_its_own_glass_and_fit_options(): void
    {
        // VIP gets its own glass + fit; General keeps the event defaults.
        $this->saveTheme(['theme' => 'red-black', 'class' => 'VIP', 'glass_opacity' => 80, 'background_fit' => 'contain', 'page_size' => 'A3'])->assertOk()
            ->assertJsonPath('data.class_designs.VIP.glass_opacity', 80)
            ->assertJsonPath('data.class_designs.VIP.background_fit', 'contain');
        $fresh = $this->event->fresh();
        $vip = TicketThemes::forEvent($fresh, 'VIP');
        $this->assertSame(80, $vip['glass_opacity']);
        $this->assertSame('contain', $vip['background_fit']);
        $this->assertSame('A3', $vip['page_size']);
        $general = TicketThemes::forEvent($fresh, 'General');
        $this->assertSame(12, $general['glass_opacity']);
        $this->assertSame('cover', $general['background_fit']);
        $this->assertSame('A4', $general['page_size']);
    }

    // ---------------------------------------------------------------- known issue 4: picker gaps

    /** Gap: a theme change (or a display-options save) used to drop `by_class` and `background_path`. */
    public function test_a_theme_change_keeps_the_saved_category_designs_and_the_background(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $url = "/api/organizer/events/{$this->event->id}/ticket-theme";
        $this->saveTheme(['theme' => 'red-black', 'class' => 'VIP', 'glass_opacity' => 60])->assertOk();
        $this->as($admin)->post("/api/admin/events/{$this->event->id}/ticket-theme/background", ['background' => $this->png(200, 200)], ['Accept' => 'application/json'])->assertCreated();
        $background = TicketThemes::backgroundPath($this->event->fresh()->ticket_theme_colors);
        $this->assertNotNull($background);

        // The organizer changes the event theme, then its display options, then picks a custom theme.
        $this->saveTheme(['theme' => 'maroon-gold'])->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'red-black')->assertJsonPath('data.has_background', true);
        $this->saveTheme(['theme' => 'maroon-gold', 'page_size' => 'A3', 'text_color' => 'white'])->assertOk();
        $this->saveTheme(['theme' => 'custom', 'primary' => '#112233', 'accent' => '#445566', 'layout' => 'stub'])->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'red-black')
            ->assertJsonPath('data.class_designs.VIP.glass_opacity', 60)
            ->assertJsonPath('data.has_background', true)
            ->assertJsonPath('data.display_options.page_size', 'A3');

        $stored = $this->event->fresh()->ticket_theme_colors;
        $this->assertSame($background, TicketThemes::backgroundPath($stored), 'the same stored background, not a new or missing one');
        $this->assertTrue(Storage::disk(config('ticket_themes.background.disk'))->exists($background));
        $this->assertSame('red-black', TicketThemes::forEvent($this->event->fresh(), 'VIP')['key']);
        $this->assertSame('custom', TicketThemes::forEvent($this->event->fresh(), 'General')['key']);
        // Back to a built-in theme: the custom colours go, everything else stays.
        $this->saveTheme(['theme' => 'white-red'])->assertOk();
        $stored = $this->event->fresh()->ticket_theme_colors;
        $this->assertArrayNotHasKey('primary', $stored);
        $this->assertSame(['VIP'], array_keys($stored['by_class']));
        $this->assertSame($background, $stored['background_path']);
    }

    /** Gap: a per-category save replaced that category's whole entry; it now merges onto what is stored. */
    public function test_a_per_category_save_merges_onto_the_stored_entry(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $url = "/api/organizer/events/{$this->event->id}/ticket-theme";
        $this->saveTheme(['theme' => 'custom', 'primary' => '#102030', 'accent' => '#405060', 'layout' => 'stub', 'class' => 'VIP', 'glass_opacity' => 70, 'page_size' => 'A3'])->assertOk();
        $this->as($admin)->post("/api/admin/events/{$this->event->id}/ticket-theme/background", ['background' => $this->png(200, 200), 'class' => 'VIP'], ['Accept' => 'application/json'])->assertCreated();
        $own = TicketThemes::classBackgroundPath($this->event->fresh()->ticket_theme_colors, 'VIP');
        $this->assertNotNull($own);

        // A later save for VIP sends only a new theme and one option. The rest of the entry is still there.
        $this->saveTheme(['theme' => 'red-black', 'class' => 'vip', 'background_fit' => 'contain'])->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'red-black')
            ->assertJsonPath('data.class_designs.VIP.glass_opacity', 70)
            ->assertJsonPath('data.class_designs.VIP.page_size', 'A3')
            ->assertJsonPath('data.class_designs.VIP.background_fit', 'contain')
            ->assertJsonPath('data.class_designs.VIP.background_path', $own)
            ->assertJsonMissingPath('data.class_designs.VIP.primary')   // custom colours follow the theme: gone with a built-in one
            ->assertJsonMissingPath('data.class_designs.vip');           // "vip" is the same category, not a second entry
        $this->assertSame(['VIP'], array_keys($this->event->fresh()->ticket_theme_colors['by_class']));
        $vip = TicketThemes::forEvent($this->event->fresh(), 'VIP');
        $this->assertSame(['red-black', 70, 'A3', 'contain', $own], [$vip['key'], $vip['glass_opacity'], $vip['page_size'], $vip['background_fit'], $vip['background_path']]);
    }

    /** Gap: `by_class[<class>]['background_path']` was read at render but nothing could write it. */
    public function test_admin_can_upload_and_remove_a_background_for_one_category_only(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $base = "/api/admin/events/{$this->event->id}/ticket-theme/background";
        $json = ['Accept' => 'application/json'];
        $this->as($admin)->post($base, ['background' => $this->png(200, 200, 10, 10, 10)], $json)->assertCreated();
        $eventLevel = TicketThemes::backgroundPath($this->event->fresh()->ticket_theme_colors);

        $this->as($admin)->post($base, ['background' => $this->png(220, 220, 250, 250, 250), 'class' => 'VVIP'], $json)->assertCreated()
            ->assertJsonPath('data.class_backgrounds', ['VVIP'])
            ->assertJsonPath('data.has_background', true);
        $stored = $this->event->fresh()->ticket_theme_colors;
        $own = TicketThemes::classBackgroundPath($stored, 'VVIP');
        $this->assertNotNull($own);
        $this->assertNotSame($eventLevel, $own);
        $this->assertSame($eventLevel, TicketThemes::backgroundPath($stored), 'the event-level background is untouched');
        $this->assertSame($own, TicketThemes::backgroundPath($stored, 'VVIP'), 'the category background wins for that category');
        $this->assertSame($eventLevel, TicketThemes::backgroundPath($stored, 'General'), 'every other category keeps the event background');
        $this->assertNull(TicketThemes::classDesign($stored, 'VVIP'), 'a background alone is not a design: VVIP still follows the event theme');
        $this->assertSame($own, TicketThemes::forEvent($this->event->fresh(), 'VVIP')['background_path']);
        $row = $this->auditRows('event.ticket_background_uploaded')->last();
        $this->assertSame('VVIP', json_decode($row->metadata, true)['class']);

        // Replacing it deletes the old file; the previews embed two different images.
        $this->as($admin)->post($base, ['background' => $this->png(240, 240, 0, 90, 0), 'class' => 'VVIP'], $json)->assertCreated();
        $disk = Storage::disk(config('ticket_themes.background.disk'));
        $this->assertFalse($disk->exists($own));
        $own2 = TicketThemes::classBackgroundPath($this->event->fresh()->ticket_theme_colors, 'VVIP');
        $this->assertTrue($disk->exists($own2));
        $vvip = $this->as($admin)->get("/api/admin/events/{$this->event->id}/ticket-theme/preview?class=VVIP")->assertOk()->getContent();
        $general = $this->as($admin)->get("/api/admin/events/{$this->event->id}/ticket-theme/preview")->assertOk()->getContent();
        // Brief I: the preview carries the background as the page's own layer 1 (flattened to the sheet,
        // as the PDF embeds it), so each preview is told apart by the artwork it shows.
        $this->assertSame([0, 90, 0], $this->centreColour(TicketPageReader::images($vvip, 'background')[0]), 'VVIP shows its own background');
        $this->assertSame([10, 10, 10], $this->centreColour(TicketPageReader::images($general, 'background')[0]), 'General shows the event background');

        // Remove only the category's background: the event-level one stays.
        $this->as($admin)->deleteJson($base, ['class' => 'VVIP'])->assertOk()
            ->assertJsonPath('data.class_backgrounds', [])->assertJsonPath('data.has_background', true);
        $this->assertFalse($disk->exists($own2));
        $this->assertArrayNotHasKey('by_class', $this->event->fresh()->ticket_theme_colors);
        $this->assertSame($eventLevel, TicketThemes::backgroundPath($this->event->fresh()->ticket_theme_colors, 'VVIP'));
        // Still admin-only: the organizer has no background route, with or without a class.
        $this->as($this->host)->post("/api/organizer/events/{$this->event->id}/ticket-theme/background", ['background' => $this->png(200, 200), 'class' => 'VVIP'], $json)->assertNotFound();
        $this->as($this->user(Role::ADMIN))->post($base, ['background' => $this->png(200, 200), 'class' => 'VVIP'], $json)->assertForbidden();
    }

    /** Gap: only the five seeded names could be saved. Category names are the organizer's own (OD-031). */
    public function test_a_custom_named_category_can_be_saved_and_is_used_for_tickets_of_that_type(): void
    {
        $student = TicketType::create([
            'event_id' => $this->event->id, 'name' => 'Student Pass', 'price_minor' => 20000, 'currency' => 'BDT',
            'total_quantity' => 20, 'max_per_order' => 2, 'status' => 'on_sale',
        ]);
        $url = "/api/organizer/events/{$this->event->id}/ticket-theme";
        // Brief E §8: the picker offers this event's own ticket type names only (no built-in list, no other event's).
        $this->as($this->host)->getJson($url)->assertOk()
            ->assertJsonPath('data.classes', ['General', 'Student Pass']);

        $this->saveTheme(['theme' => 'maroon-gold', 'class' => '  student   pass ', 'page_size' => 'Legal'])->assertOk()
            ->assertJsonPath('data.class_designs.student pass.theme', 'maroon-gold')
            ->assertJsonPath('data.classes.1', 'Student Pass');
        // A name nobody has as a ticket type can be saved too, and then shows up in the list.
        $this->saveTheme(['theme' => 'white-red', 'class' => 'Backstage'])->assertOk()
            ->assertJsonPath('data.class_designs.Backstage.theme', 'white-red')
            ->assertJsonPath('data.classes.2', 'Backstage');
        $this->assertNull($this->event->fresh()->ticket_theme, 'the event theme itself was not touched');

        // Render: the holder of a Student Pass ticket gets the saved design; General keeps the default.
        // Portal QA #6: the theme is frozen at sale — the Student Pass ticket is sold after the
        // category design was saved, not before it.
        [$ticket] = $this->paidTicket($student);
        $html = $this->as(User::findOrFail($ticket->holder_user_id))->get("/api/tickets/{$ticket->public_code}/view")->assertOk()->getContent();
        $this->assertStringContainsString('data-theme="maroon-gold"', $html);
        $this->assertStringContainsString('data-class="Student Pass"', $html);
        $this->assertSame('maroon-gold', TicketThemes::forEvent($this->event->fresh(), 'STUDENT PASS')['key']);
        $this->assertSame('Legal', TicketThemes::forEvent($this->event->fresh(), 'Student Pass')['page_size']);
        $this->assertSame('purple-full', TicketThemes::forEvent($this->event->fresh(), 'General')['key']);
        // The preview follows a custom name; a name this event does not know falls back to General.
        $this->assertStringContainsString('data-class="Backstage"', $this->as($this->host)->get($url.'/preview?class=backstage')->assertOk()->getContent());
        $this->assertStringContainsString('data-class="General"', $this->as($this->host)->get($url.'/preview?class=Nobody')->assertOk()->getContent());
        // The admin side takes the same names. A name is text, never markup: it is escaped where it is shown.
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", ['theme' => 'red-black', 'class' => 'Kids <12'])->assertOk()
            ->assertJsonPath('data.class_designs.Kids <12.theme', 'red-black');
        $kids = $this->as($admin)->get("/api/admin/events/{$this->event->id}/ticket-theme/preview?class=".rawurlencode('Kids <12'))->assertOk()->getContent();
        $this->assertStringContainsString('data-class="Kids &lt;12"', $kids);
        $this->assertStringNotContainsString('Kids <12', $kids);
    }

    public function test_the_number_of_saved_category_entries_is_capped(): void
    {
        $byClass = [];
        for ($i = 1; $i <= TicketThemes::CLASS_DESIGNS_MAX; $i++) {
            $byClass["Tier {$i}"] = ['theme' => 'white-red'];
        }
        $this->event->forceFill(['ticket_theme_colors' => ['by_class' => $byClass]])->save();
        $url = "/api/organizer/events/{$this->event->id}/ticket-theme";
        $this->saveTheme(['theme' => 'red-black', 'class' => 'One More'])->assertUnprocessable()->assertJsonValidationErrors('class');
        // Changing an existing one is still allowed.
        $this->saveTheme(['theme' => 'red-black', 'class' => 'tier 7'])->assertOk()->assertJsonPath('data.class_designs.Tier 7.theme', 'red-black');
        $this->assertCount(TicketThemes::CLASS_DESIGNS_MAX, $this->event->fresh()->ticket_theme_colors['by_class']);
    }

    /** Gap: `present()` and `resolve()` both called a different colour `text_color_resolved`. */
    public function test_body_text_colour_and_header_text_colour_have_their_own_names(): void
    {
        // Light page (purple-full) under a solid black header image: body text black, header text white.
        $this->saveTheme(['theme' => 'purple-full'])->assertOk();
        $this->as($this->host)->post("/api/organizer/events/{$this->event->id}/ticket-theme/banner", ['banner' => $this->png(100, 100, 0, 0, 0)], ['Accept' => 'application/json'])->assertCreated();
        foreach ([$this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/ticket-theme"), $this->adminShow($this->user(Role::SUPER_ADMIN))] as $res) {
            $res->assertOk()
                ->assertJsonPath('data.theme.text_color_resolved', '#000000')
                ->assertJsonPath('data.header_text_color', '#FFFFFF')
                ->assertJsonPath('data.theme.text_color_on_header', '#FFFFFF')
                ->assertJsonMissingPath('data.text_color_resolved');
        }
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertStringContainsString('d.header_text_color', $js);
        $this->assertStringNotContainsString('d.text_color_resolved', $js);
    }

    public function test_the_picker_page_offers_no_fixed_category_list_and_only_real_layouts(): void
    {
        // PATCH-13: the picker markup comes with the organizer's bearer token (the anonymous shell has none of it).
        $html = $this->panelPage("/organizer/events/{$this->event->id}/theme", $this->host)->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<select id="saveClass"[^>]*>(.*?)</select>#s', $html, $m));
        $this->assertSame(['General'], array_map('trim', array_map('strip_tags', preg_split('#(?=<option)#', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY))), 'only the placeholder; the list comes from the API');
        $this->assertStringContainsString('id="saveClassCustom"', $html);
        $this->assertSame(1, preg_match('#<select id="customLayout"[^>]*>(.*?)</select>#s', $html, $m));
        preg_match_all('#<option value="([^"]+)"#', $m[1], $values);
        $this->assertSame(TicketThemes::layouts(), $values[1], 'the custom layout choices are exactly the layouts the API accepts');
    }
}
