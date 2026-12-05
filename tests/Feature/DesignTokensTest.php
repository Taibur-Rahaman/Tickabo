<?php

namespace Tests\Feature;

use App\Support\DesignTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Design Track Phase 1, Step 1: design tokens resolve in PHP and in CSS, from one source of truth each. */
class DesignTokensTest extends TestCase
{
    use RefreshDatabase;

    public function test_brand_and_semantic_tokens_match_the_decided_values(): void
    {
        $this->assertSame('Discover. Book. Experience.', DesignTokens::tagline());

        $this->assertSame([
            'primary' => '#101828',
            'accent' => '#6941C6',
            'accent_soft' => '#F4F3FF',
            'background' => '#F8FAFC',
            'surface' => '#FFFFFF',
            'border' => '#E4E7EC',
            'text_muted' => '#667085',
        ], DesignTokens::brand());

        // Semantic colours stay as-is — never re-tinted purple (tokens.md §1).
        $this->assertSame([
            'success' => '#067647',
            'error' => '#B42318',
            'warning' => '#B54708',
        ], DesignTokens::semantic());

        foreach (array_merge(DesignTokens::brand(), DesignTokens::semantic()) as $key => $hex) {
            $this->assertMatchesRegularExpression(DesignTokens::HEX, $hex, "token {$key} is a hex colour");
            $this->assertSame($hex, DesignTokens::color($key));
        }
    }

    public function test_typography_spacing_radii_shadows_and_a4_geometry(): void
    {
        $this->assertStringContainsString('Inter', DesignTokens::fontStack('sans'));
        $this->assertStringContainsString('Hind Siliguri', DesignTokens::fontStack('bengali'));

        $this->assertSame([
            'title' => 20, 'heading' => 16, 'body' => 14,
            'label' => 13, 'tc' => 11, 'footer' => 10,
        ], [
            'title' => DesignTokens::fontSize('title'),
            'heading' => DesignTokens::fontSize('heading'),
            'body' => DesignTokens::fontSize('body'),
            'label' => DesignTokens::fontSize('label'),
            'tc' => DesignTokens::fontSize('tc'),
            'footer' => DesignTokens::fontSize('footer'),
        ]);

        $this->assertSame([4, 8, 12, 16, 24, 32, 48], DesignTokens::spacing());
        $this->assertSame(6, DesignTokens::radius('sm'));
        $this->assertSame(10, DesignTokens::radius('md'));
        $this->assertSame(16, DesignTokens::radius('lg'));
        $this->assertStringContainsString('rgba(16, 24, 40, .08)', DesignTokens::shadow('card'));
        $this->assertStringContainsString('#F4F3FF', DesignTokens::focusRing());

        // Glass: very low opacity, Studio slider 0–0.30 (tokens.md §7).
        $this->assertSame(0.12, DesignTokens::glassOpacity());
        $this->assertSame(['min' => 0.0, 'max' => 0.30], DesignTokens::glassRange());

        // Contrast model (tokens.md §8) and A4 geometry (tokens.md §6, FINAL A4 SPEC).
        $this->assertSame(4.5, DesignTokens::contrastMinimum());
        $this->assertSame(11, DesignTokens::contrast()['gradient_samples']);
        $this->assertSame([
            'width_mm' => 210,
            'height_mm' => 297,
            'margin_mm' => 10,
            'content_width_mm' => 190,
            'header_slot_ratio' => 2.5,
            'footer_slot_ratio' => 14,
        ], DesignTokens::a4());
    }

    public function test_unknown_token_keys_fail_loudly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DesignTokens::color('nope');
    }

    public function test_theme_tokens_come_from_the_picker_catalogue(): void
    {
        // The picker catalogue is the single source of truth (tokens.md §2–§3):
        // the token layer reads it, it never re-declares the palettes.
        $this->assertSame('purple-full', DesignTokens::defaultThemeKey());
        $this->assertSame(
            ['purple-stub', 'purple-full', 'maroon-gold', 'red-black', 'white-red'],
            array_keys(DesignTokens::themes()),
        );

        $catalogue = (array) config('ticket_themes.themes');
        foreach ($catalogue as $key => $theme) {
            $resolved = DesignTokens::theme($key);
            $this->assertSame($theme['primary'], $resolved['primary'], "{$key} primary");
            $this->assertSame($theme['page_bg'], $resolved['page_bg'], "{$key} page_bg");
            $this->assertSame($theme['accent'], $resolved['accent'], "{$key} accent");
        }

        // An unknown key resolves to the default theme (OD-042 contract).
        $this->assertSame($catalogue['purple-full'], DesignTokens::theme('minimal'));
        $this->assertSame($catalogue['purple-full'], DesignTokens::theme(''));
    }

    public function test_asset_specs_come_from_the_picker_catalogue(): void
    {
        $this->assertSame((array) config('ticket_themes.asset_specs'), DesignTokens::assetSpecs());
        $this->assertSame(['width' => 2480, 'height' => 3508], [
            'width' => DesignTokens::assetSpecs()['background_a4']['width'],
            'height' => DesignTokens::assetSpecs()['background_a4']['height'],
        ]);
    }

    public function test_css_file_carries_the_same_tokens(): void
    {
        $path = public_path('css/design-tokens.css');
        $this->assertFileExists($path);
        $css = (string) file_get_contents($path);
        $this->assertStringContainsString(':root', $css);

        // Every brand + semantic hex in the config appears in the CSS.
        foreach (array_merge(DesignTokens::brand(), DesignTokens::semantic()) as $key => $hex) {
            $this->assertStringContainsString($hex, $css, "CSS carries brand/semantic token {$key}");
        }

        $this->assertStringContainsString('--glass-opacity: 0.12;', $css);
        $this->assertStringContainsString('--contrast-min: 4.5;', $css);
        $this->assertStringContainsString('--text-zone-gradient-samples: 11;', $css);
        $this->assertStringContainsString("--font-sans: 'Inter', system-ui, sans-serif;", $css);
        $this->assertStringContainsString("--font-bengali: 'Hind Siliguri', 'Inter', sans-serif;", $css);
        $this->assertStringContainsString('--ticket-content-width-mm: 190;', $css);

        // Theme vars in the CSS match the picker catalogue: primary + page_bg
        // direct, gradient from/to the General blend (primary -> accent).
        foreach ((array) config('ticket_themes.themes') as $key => $theme) {
            $this->assertStringContainsString("--theme-{$key}-primary: {$theme['primary']};", $css);
            $this->assertStringContainsString("--theme-{$key}-page: {$theme['page_bg']};", $css);
            $this->assertStringContainsString("--theme-{$key}-gradient-from: {$theme['primary']};", $css);
            $this->assertStringContainsString("--theme-{$key}-gradient-to: {$theme['accent']};", $css);
        }
    }

    public function test_homepage_loads_the_token_stylesheet(): void
    {
        $this->get('/')->assertOk()->assertSee('/css/design-tokens.css', false);
    }
}
