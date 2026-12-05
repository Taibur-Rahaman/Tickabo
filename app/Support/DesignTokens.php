<?php

namespace App\Support;

use App\Modules\Tickets\Themes\TicketThemes;
use InvalidArgumentException;

/**
 * Design Track Phase 1, Step 1 — design tokens (tokens.md / tokens.css).
 *
 * Read-only accessor over config/design_tokens.php. Presentation only:
 * nothing here touches tickets, credentials, validation or orders.
 *
 * The 5 theme palettes and the designer asset specs are NOT duplicated in
 * the token config — the merged picker catalogue (config/ticket_themes.php)
 * is their single source of truth (tokens.md §2–§3, §9), so theme() and
 * assetSpecs() delegate to TicketThemes. An unknown theme key resolves to
 * the default theme, exactly like the picker contract (OD-042).
 */
final class DesignTokens
{
    public const HEX = '/^#[0-9A-Fa-f]{6}$/';

    public static function tagline(): string
    {
        return (string) config('design_tokens.tagline', '');
    }

    /** @return array<string, string> */
    public static function brand(): array
    {
        return (array) config('design_tokens.brand', []);
    }

    /** @return array<string, string> */
    public static function semantic(): array
    {
        return (array) config('design_tokens.semantic', []);
    }

    /** Brand or semantic colour by key. Unknown keys fail loudly: a typo must never silently restyle a page. */
    public static function color(string $key): string
    {
        $colors = array_merge(self::brand(), self::semantic());
        if (! array_key_exists($key, $colors)) {
            throw new InvalidArgumentException("Unknown design token colour: {$key}.");
        }

        return (string) $colors[$key];
    }

    /** Font stack for `sans` (Inter) or `bengali` (Hind Siliguri). */
    public static function fontStack(string $key): string
    {
        $stack = (string) config("design_tokens.typography.{$key}", '');
        if ($stack === '') {
            throw new InvalidArgumentException("Unknown design token font: {$key}.");
        }

        return $stack;
    }

    /** Type size in px for `title` | `heading` | `body` | `label` | `tc` | `footer`. */
    public static function fontSize(string $key): int
    {
        $size = config("design_tokens.typography.sizes.{$key}");
        if (! is_numeric($size)) {
            throw new InvalidArgumentException("Unknown design token font size: {$key}.");
        }

        return (int) $size;
    }

    /** @return list<int> Spacing scale in px. */
    public static function spacing(): array
    {
        return array_values(array_map('intval', (array) config('design_tokens.spacing', [])));
    }

    /** Corner radius in px for `sm` | `md` | `lg`. */
    public static function radius(string $key): int
    {
        $radius = config("design_tokens.radii.{$key}");
        if (! is_numeric($radius)) {
            throw new InvalidArgumentException("Unknown design token radius: {$key}.");
        }

        return (int) $radius;
    }

    /** Box shadow for `card` | `elevated`. */
    public static function shadow(string $key): string
    {
        $shadow = (string) config("design_tokens.shadows.{$key}", '');
        if ($shadow === '') {
            throw new InvalidArgumentException("Unknown design token shadow: {$key}.");
        }

        return $shadow;
    }

    public static function focusRing(): string
    {
        return (string) config('design_tokens.focus_ring', '');
    }

    /** Glass-layer opacity (very low, so the background shows through). Default 0.12. */
    public static function glassOpacity(): float
    {
        return (float) config('design_tokens.glass.opacity', 0.12);
    }

    /** @return array{min: float, max: float} Studio glass-slider range. */
    public static function glassRange(): array
    {
        return [
            'min' => (float) config('design_tokens.glass.min', 0.0),
            'max' => (float) config('design_tokens.glass.max', 0.30),
        ];
    }

    /** WCAG minimum contrast ratio a resolved text colour must hold (4.5:1). */
    public static function contrastMinimum(): float
    {
        return (float) config('design_tokens.contrast.minimum', 4.5);
    }

    /** @return array<string, float|int> Numeric parameters of the text-colour resolution model. */
    public static function contrast(): array
    {
        return (array) config('design_tokens.contrast', []);
    }

    /** @return array<string, float|int> A4 ticket geometry (FINAL A4 SPEC). */
    public static function a4(): array
    {
        return (array) config('design_tokens.a4', []);
    }

    /** @return array<string, array{name: string, layout: string, primary: string, accent: string}> */
    public static function themes(): array
    {
        return TicketThemes::builtIn();
    }

    public static function defaultThemeKey(): string
    {
        return TicketThemes::defaultKey();
    }

    /**
     * One theme palette from the picker catalogue. An unknown key resolves to
     * the default theme (OD-042 contract) — a removed key never breaks a ticket.
     */
    public static function theme(string $key): array
    {
        $themes = self::themes();

        return $themes[$key] ?? $themes[self::defaultThemeKey()] ?? [];
    }

    /** Designer asset specs (300 DPI) from the picker catalogue. */
    public static function assetSpecs(): array
    {
        return TicketThemes::assetSpecs();
    }
}
