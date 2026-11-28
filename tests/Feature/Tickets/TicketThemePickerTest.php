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

    private Event $event;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, $gate, $type] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        [$this->ticket] = $this->paidTicket($type);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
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
        // General is the pure theme gradient: primary -> accent.
        $this->assertSame('linear-gradient(135deg, #7C3AED, #A855F7)', $gradients['General']['css']);
        $this->assertSame('#7C3AED', $gradients['General']['from']);
        $this->assertSame('#A855F7', $gradients['General']['to']);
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
        $this->assertSame('linear-gradient(135deg, #123456, #ABCDEF)', TicketThemes::gradientForClass('General', $theme)['css']);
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
        [$vipTicket] = $this->paidTicket($vip);
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-stub'])->assertOk();
        $expected = TicketThemes::gradientForClass('VIP', TicketThemes::resolve('purple-stub', null))['css'];
        $html = $this->as(User::findOrFail($vipTicket->holder_user_id))->get("/api/tickets/{$vipTicket->public_code}/view")
            ->assertOk()->getContent();
        $this->assertStringContainsString('data-class="VIP"', $html);
        $this->assertStringContainsString($expected, $html);
        $this->assertStringNotContainsString('linear-gradient(135deg, #7C3AED, #A855F7)', $html, 'VIP is not the General gradient');
    }

    public function test_organizer_preview_uses_the_general_gradient(): void
    {
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-stub'])->assertOk();
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")
            ->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();
        $this->assertStringContainsString('linear-gradient(135deg, #7C3AED, #A855F7)', $html);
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
            ->assertJsonPath('data.themes.1.class_gradients.General.css', 'linear-gradient(135deg, #4C1D95, #A855F7)')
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
        $this->assertStringContainsString('linear-gradient(135deg, #7C3AED, #A855F7)', $html);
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
        $this->assertStringContainsString('id="themeGrid"', $html);
        $this->assertStringContainsString('id="backgroundUpload"', $html);
        $this->assertStringContainsString('id="headerUpload"', $html);
        $this->assertStringContainsString('id="printBtn"', $html);
        $this->assertStringContainsString('id="saveDesignBtn"', $html);
        $this->assertStringContainsString('id="saveClass"', $html);
        $this->assertStringContainsString('id="displayForm"', $html);
        $this->assertStringContainsString('id="displayTextColor"', $html);
        $this->assertStringContainsString('id="displayFit"', $html);
        $this->assertStringContainsString('id="displayPageSize"', $html);
        $this->assertStringContainsString('id="glassOpacity"', $html);
        $this->assertStringContainsString('id="backgroundFit"', $html);
        $this->assertStringContainsString('id="backgroundPosition"', $html);
        $this->assertStringContainsString('id="headerPosition"', $html);
        $this->assertStringContainsString('id="customForm"', $html);
        $this->assertStringContainsString('id="previewBox"', $html);
        // FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06, authoritative): the Studio panel is
        // 11 steps — Background → Theme → Glass opacity → Header image → Crop, fit and
        // positioning → Text colour → Page size → Ticket category → Full-page preview →
        // Print preview and print → Save template, exactly in that order.
        $order = ['1 · Background', '2 · Theme', '3 · Glass opacity', '4 · Header image', '5 · Crop, fit and positioning', '6 · Text colour', '7 · Page size', '8 · Ticket category', '9 · Full-page preview', '10 · Print preview and print', '11 · Save template'];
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
        $this->assertStringContainsString("'backgroundUpload'", $js);
        $this->assertStringContainsString("'glassOpacity'", $js);
        $this->assertStringContainsString("'backgroundFit'", $js);
        $this->assertStringContainsString("'backgroundPosition'", $js);
        $this->assertStringContainsString("'headerPosition'", $js);
        $this->assertStringContainsString("'/background'", $js, 'the admin background upload path is wired');
        $this->assertStringContainsString('uploadBackground', $js);
        $this->assertStringContainsString("'headerUpload'", $js);
        $this->assertStringContainsString("'printBtn'", $js);
        $this->assertStringContainsString("'saveDesignBtn'", $js);
        $this->assertStringContainsString("'/preview?class='", $js);
        $this->assertStringContainsString('printPreview', $js);
        $this->assertStringContainsString('saveForCategory', $js);
        $this->assertStringContainsString("'displayForm'", $js);
        $this->assertStringContainsString("'tickabo-event'", $js);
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
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'maroon-gold', 'text_color' => 'white', 'fit' => 'page', 'page_size' => 'A3'])->assertOk()
            ->assertJsonPath('data.display_options.text_color', 'white')
            ->assertJsonPath('data.display_options.fit', 'page')
            ->assertJsonPath('data.display_options.page_size', 'A3')
            ->assertJsonPath('data.text_color_resolved', '#FFFFFF');
        // A theme change without options keeps them.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'red-black'])->assertOk()
            ->assertJsonPath('data.display_options.text_color', 'white')
            ->assertJsonPath('data.display_options.page_size', 'A3');
        // Invalid values are rejected and land nothing.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'red-black', 'text_color' => 'pink'])->assertUnprocessable();
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'red-black', 'fit' => 'stretch'])->assertUnprocessable();
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'red-black', 'page_size' => 'A5'])->assertUnprocessable();
        $this->assertSame('red-black', $this->event->fresh()->ticket_theme);
    }

    public function test_text_colour_auto_adapts_and_the_guard_never_matches_the_background(): void
    {
        // No banner, dark page (maroon-gold): auto is white.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'maroon-gold'])->assertOk()
            ->assertJsonPath('data.text_color_resolved', '#FFFFFF');
        // No banner, light page (purple-full, white page): auto is black.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-full'])->assertOk()
            ->assertJsonPath('data.text_color_resolved', '#000000');
        // Manual white on a light page is flipped to black by the guard (never white-on-white).
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-full', 'text_color' => 'white'])->assertOk()
            ->assertJsonPath('data.text_color_resolved', '#000000');
        // Manual black on a dark page is flipped to white (never black-on-black).
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'maroon-gold', 'text_color' => 'black'])->assertOk()
            ->assertJsonPath('data.text_color_resolved', '#FFFFFF');
        // Manual white on a dark page stays white.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'maroon-gold', 'text_color' => 'white'])->assertOk()
            ->assertJsonPath('data.text_color_resolved', '#FFFFFF');
    }

    public function test_text_colour_follows_an_uploaded_banner(): void
    {
        // Light theme page, then a solid black banner: auto text turns white.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-full'])->assertOk()
            ->assertJsonPath('data.text_color_resolved', '#000000');
        $this->as($this->host)->post("/api/organizer/events/{$this->event->id}/ticket-theme/banner", ['banner' => $this->png(100, 100, 0, 0, 0)], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/ticket-theme")->assertOk()
            ->assertJsonPath('data.text_color_resolved', '#FFFFFF');
        // And a solid white banner turns it back to black.
        $this->as($this->host)->post("/api/organizer/events/{$this->event->id}/ticket-theme/banner", ['banner' => $this->png(100, 100, 255, 255, 255)], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/ticket-theme")->assertOk()
            ->assertJsonPath('data.text_color_resolved', '#000000');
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
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-stub'])->assertOk();
        $stub = $this->as(User::findOrFail($this->ticket->holder_user_id))->get("/api/tickets/{$this->ticket->public_code}/view")->assertOk()->getContent();
        $this->assertStringContainsString('ADMIT ONE', $stub);
        $this->assertStringContainsString('data-layout="stub"', $stub);
        $this->assertStringContainsString('Terms &amp; Conditions', $stub);
        $this->assertStringContainsString('Ticketing Partner: <b>Tickabo</b>', $stub);

        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-full'])->assertOk();
        $banner = $this->as(User::findOrFail($this->ticket->holder_user_id))->get("/api/tickets/{$this->ticket->public_code}/view")->assertOk()->getContent();
        $this->assertStringNotContainsString('ADMIT ONE', $banner);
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
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'red-black', 'class' => 'VIP'])->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'red-black')
            ->assertJsonPath('data.classes', ['General', 'VIP', 'VVIP', 'Premium', 'Early Bird']);
        $this->assertNull($this->event->fresh()->ticket_theme, 'a per-category save does not touch the event theme');
        // Premium gets maroon-gold; VIP keeps red-black.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'maroon-gold', 'class' => 'Premium'])->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'red-black')
            ->assertJsonPath('data.class_designs.Premium.theme', 'maroon-gold');
        // Unknown class is rejected.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'red-black', 'class' => 'Student'])->assertUnprocessable();
        // Render: VIP sees red-black, Premium sees maroon-gold, General sees the event default.
        $fresh = $this->event->fresh();
        $this->assertSame('red-black', TicketThemes::forEvent($fresh, 'VIP')['key']);
        $this->assertSame('maroon-gold', TicketThemes::forEvent($fresh, 'Premium')['key']);
        $this->assertSame('purple-full', TicketThemes::forEvent($fresh, 'General')['key']);
        // The VIP preview shows the VIP gradient, not the General one.
        $vipCss = TicketThemes::gradientForClass('VIP', TicketThemes::resolve('red-black', null))['css'];
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview?class=VIP")->assertOk()->getContent();
        $this->assertStringContainsString($vipCss, $html);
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
        $this->assertStringContainsString('@page { size: A4', $html);
        $this->assertStringContainsString('margin: 0 10mm', $html, 'the page is widened towards the sides (10mm side space)');
        $this->assertStringContainsString('@media print', $html);
        $this->assertStringContainsString('page-break-inside: avoid', $html, 'rows never split — nothing cut off at the bottom');
        // Legal is selectable and sizes the page; the design specs are published in the picker.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-full', 'page_size' => 'Legal'])->assertOk();
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")->assertOk()->getContent();
        $this->assertStringContainsString('@page { size: Legal', $html);
        $picker = $this->get("/organizer/events/{$this->event->id}/theme")->assertOk()->getContent();
        $this->assertStringContainsString('header 1400×560', $picker);
        $this->assertStringContainsString('footer 1400×100', $picker);
        $this->assertStringContainsString('background A4', $picker);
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
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'maroon-gold', 'glass_opacity' => 45, 'background_fit' => 'contain', 'background_position' => 'top', 'header_position' => 'top'])->assertOk()
            ->assertJsonPath('data.display_options.glass_opacity', 45)
            ->assertJsonPath('data.display_options.background_fit', 'contain')
            ->assertJsonPath('data.display_options.background_position', 'top')
            ->assertJsonPath('data.display_options.header_position', 'top');
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'red-black'])->assertOk()
            ->assertJsonPath('data.display_options.glass_opacity', 45, 'a theme change never wipes the glass/crop choices')
            ->assertJsonPath('data.display_options.background_fit', 'contain');
        // Out-of-range and unknown values are rejected, never stored.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-full', 'glass_opacity' => 101])->assertUnprocessable();
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-full', 'glass_opacity' => -1])->assertUnprocessable();
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-full', 'background_fit' => 'stretch'])->assertUnprocessable();
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'purple-full', 'background_position' => 'left'])->assertUnprocessable();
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
        $this->assertStringContainsString('data:image/png;base64,', $html, 'the background is embedded, never linked');
        $this->assertStringContainsString('rgba(255,255,255,0.12)', $html, 'the glass veil at the default 12% opacity');
        $this->assertStringContainsString('max-width:720px', $html, 'the ticket spans the usable width (~190 mm)');
        $this->assertStringNotContainsString('backdrop-filter', $html, 'glass is a translucent fill, never backdrop-filter');
        $this->assertStringNotContainsString('max-width:640px', $html, 'the old narrow container is gone');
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
        $this->assertStringContainsString('max-width:720px', $html);
        $this->assertStringContainsString('width="100%"', $html, 'the ticket stays pinned at full width — width never narrows');
        $css = file_get_contents(public_path('organizer-assets/event-theme.css'));
        $this->assertStringNotContainsString('transform', $css);
        $this->assertStringNotContainsString('zoom', $css);
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertStringNotContainsString('transform', $js);
    }

    public function test_per_category_template_keeps_its_own_glass_and_fit_options(): void
    {
        // VIP gets its own glass + fit; General keeps the event defaults.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-theme", ['theme' => 'red-black', 'class' => 'VIP', 'glass_opacity' => 80, 'background_fit' => 'contain', 'page_size' => 'A3'])->assertOk()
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
}
