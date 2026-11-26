<?php

namespace App\Modules\Tickets\Themes;

use App\Modules\Events\Models\Event;

/**
 * OD-031: resolves an event's ticket look. Presentation only: nothing here touches tickets, credentials,
 * validation or orders. An event with no theme (every event created before Task 15) gets the default.
 */
final class TicketThemes
{
    public const CUSTOM = 'custom';

    public const HEX = '/^#[0-9A-Fa-f]{6}$/';

    /** @return array<string, array{name:string, layout:string, primary:string, accent:string}> */
    public static function builtIn(): array
    {
        return (array) config('ticket_themes.themes', []);
    }

    public static function defaultKey(): string
    {
        return (string) config('ticket_themes.default', 'minimal');
    }

    /** @return list<string> */
    public static function layouts(): array
    {
        return (array) config('ticket_themes.layouts', []);
    }

    /** Resolved look for an event (or for raw columns), safe to put in inline styles. */
    public static function forEvent(?Event $event): array
    {
        return self::resolve($event?->ticket_theme, $event?->ticket_theme_colors, (bool) $event?->ticket_banner_path);
    }

    public static function resolve(?string $key, ?array $custom, bool $hasBanner = false): array
    {
        $themes = self::builtIn();
        if ($key === self::CUSTOM && is_array($custom)) {
            $base = ['name' => 'Custom', 'layout' => $custom['layout'] ?? 'band', 'primary' => $custom['primary'] ?? null, 'accent' => $custom['accent'] ?? null];
        } else {
            $key = isset($themes[$key]) ? $key : self::defaultKey();
            $base = $themes[$key] ?? ['name' => 'Minimal', 'layout' => 'minimal', 'primary' => '#111827', 'accent' => '#2563EB'];
        }
        // Defensive: anything not a valid hex/layout (e.g. a theme removed from config) falls back to the default look.
        $fallback = $themes[self::defaultKey()] ?? ['layout' => 'minimal', 'primary' => '#111827', 'accent' => '#2563EB'];
        $primary = is_string($base['primary']) && preg_match(self::HEX, $base['primary']) ? strtoupper($base['primary']) : $fallback['primary'];
        $accent = is_string($base['accent']) && preg_match(self::HEX, $base['accent']) ? strtoupper($base['accent']) : $fallback['accent'];
        $layout = in_array($base['layout'], self::layouts(), true) ? $base['layout'] : $fallback['layout'];

        return [
            'key' => $key ?? self::defaultKey(),
            'name' => (string) $base['name'],
            'layout' => $layout,
            'primary' => $primary,
            'accent' => $accent,
            'on_primary' => self::readableOn($primary),
            'on_accent' => self::readableOn($accent),
            'has_banner' => $hasBanner,
        ];
    }

    /** Black or white, whichever has the higher WCAG contrast on $hex (always at least 4.5:1). */
    public static function readableOn(string $hex): string
    {
        $l = self::luminance($hex);

        return (1.05 / ($l + 0.05)) >= (($l + 0.05) / 0.05) ? '#FFFFFF' : '#000000';
    }

    public static function contrast(string $a, string $b): float
    {
        [$x, $y] = [self::luminance($a), self::luminance($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $c = array_map(fn ($h) => hexdec($h) / 255, str_split(ltrim($hex, '#'), 2));
        $c = array_map(fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }
}
