<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Events\Models\PlatformSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Brief E §3: the site's colours, set by a Super Admin / Admin from the admin panel and used by EVERY page (home
 * page, admin, organizer, customer account, scanner, every sign-in page, the Ticket Studio).
 *
 * Stored as one JSON row in `platform_settings` (key `brand_theme`); no row = the default design tokens
 * (config/design_tokens.php: Primary #101828, Accent #6941C6, Accent Soft #F4F3FF, Background #F8FAFC, Surface
 * #FFFFFF). GET /theme.css turns the colours into CSS variables (--tk-*); every stylesheet reads its brand
 * colours from those variables, with the default as the fallback, so a page still looks right if /theme.css
 * cannot load. Ticket designs are NOT touched: issued tickets keep their own theme snapshot.
 */
final class BrandTheme
{
    public const KEY = 'brand_theme';

    private const CACHE_KEY = 'tickabo.brand_theme.v1';

    /** The colours an admin can change, with their default (the current home page theme). */
    public const DEFAULTS = [
        'accent' => '#6941C6',      // main colour: buttons, links, highlights (the purple today)
        'primary' => '#101828',     // text colour: headings, dark text and dark buttons
        'accent_soft' => '#F4F3FF', // soft colour: light highlights, selected rows, badges
        'background' => '#F8FAFC',  // page background
        'surface' => '#FFFFFF',     // card and header background
    ];

    /** Plain labels for the admin screen and error messages. */
    public const LABELS = [
        'accent' => 'Main colour',
        'primary' => 'Text colour',
        'accent_soft' => 'Soft colour',
        'background' => 'Page background',
        'surface' => 'Card background',
    ];

    /** @return array<string, string> the colours in use now (stored ones over the defaults) */
    public static function colors(): array
    {
        $stored = Cache::remember(self::CACHE_KEY, 300, function () {
            $row = PlatformSetting::query()->where('key', self::KEY)->value('value');
            $decoded = is_string($row) ? json_decode($row, true) : null;

            return is_array($decoded) ? $decoded : [];
        });
        $out = self::DEFAULTS;
        foreach (self::DEFAULTS as $key => $default) {
            $value = $stored[$key] ?? null;
            if (is_string($value) && self::isHex($value)) {
                $out[$key] = strtoupper($value);
            }
        }

        return $out;
    }

    public static function isDefault(): bool
    {
        return self::colors() === self::DEFAULTS;
    }

    /**
     * Validates and stores a full or partial set of colours. Throws 422 for a colour that is not #RRGGBB, or for a
     * text colour that cannot be read on the page or card background (WCAG AA, 4.5:1).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string> the colours now in use
     */
    public static function save(array $input): array
    {
        $next = self::colors();
        $errors = [];
        foreach ($input as $key => $value) {
            if (! array_key_exists($key, self::DEFAULTS)) {
                $errors[$key] = 'Unknown colour.';

                continue;
            }
            if (! is_string($value) || ! self::isHex($value)) {
                $errors[$key] = self::LABELS[$key].' must be a colour like #6941C6.';

                continue;
            }
            $next[$key] = strtoupper($value);
        }
        if ($errors === []) {
            foreach (['background', 'surface'] as $bg) {
                if (self::contrast($next['primary'], $next[$bg]) < 4.5) {
                    $errors['primary'] = 'The text colour is too hard to read on the '.strtolower(self::LABELS[$bg]).'. Pick a darker text colour or a lighter background.';
                }
            }
            if (self::contrast($next['accent'], $next['surface']) < 3.0) {
                $errors['accent'] = 'The main colour is too pale to see on the card background. Pick a stronger colour.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        PlatformSetting::query()->updateOrCreate(['key' => self::KEY], ['value' => json_encode($next)]);
        Cache::forget(self::CACHE_KEY);

        return self::colors();
    }

    /** Back to the default colours. */
    public static function reset(): array
    {
        PlatformSetting::query()->where('key', self::KEY)->delete();
        Cache::forget(self::CACHE_KEY);

        return self::colors();
    }

    /** A short version string that changes whenever the colours change (cache-busting ?v= on /theme.css). */
    public static function version(): string
    {
        return substr(hash('sha256', json_encode(self::colors())), 0, 10);
    }

    /** The /theme.css body: CSS variables only, no rules. */
    public static function css(): string
    {
        $c = self::colors();
        // With the default main colour, the exact shades the home page was designed with (so the reference page
        // looks exactly as before); with another colour, shades worked out from it.
        $defaultAccent = $c['accent'] === self::DEFAULTS['accent'];
        $defaultSoft = $c['accent_soft'] === self::DEFAULTS['accent_soft'] && $defaultAccent;
        $vars = [
            '--tk-primary' => $c['primary'],
            '--tk-accent' => $c['accent'],
            '--tk-accent-dark' => $defaultAccent ? '#53389E' : self::mix($c['accent'], '#000000', 0.20),
            '--tk-accent-deep' => $defaultAccent ? '#42307D' : self::mix($c['accent'], '#000000', 0.38),
            '--tk-accent-light' => $defaultAccent ? '#9E77ED' : self::mix($c['accent'], '#FFFFFF', 0.35),
            '--tk-accent-soft' => $c['accent_soft'],
            '--tk-accent-wash' => $defaultSoft ? '#F4F0FF' : $c['accent_soft'],
            '--tk-accent-soft-2' => $defaultSoft ? '#F9F5FF' : self::mix($c['accent_soft'], '#FFFFFF', 0.45),
            '--tk-accent-soft-3' => $defaultSoft ? '#EBE4FF' : self::mix($c['accent_soft'], $c['accent'], 0.10),
            '--tk-accent-rgb' => implode(', ', self::rgb($c['accent'])),
            '--tk-on-accent' => self::contrast('#FFFFFF', $c['accent']) >= 4.5 ? '#FFFFFF' : $c['primary'],
            '--tk-bg' => $c['background'],
            '--tk-surface' => $c['surface'],
            // The names config/design_tokens.php and design-tokens.css already use.
            '--color-primary' => 'var(--tk-primary)',
            '--color-accent' => 'var(--tk-accent)',
            '--color-accent-soft' => 'var(--tk-accent-soft)',
            '--color-background' => 'var(--tk-bg)',
            '--color-surface' => 'var(--tk-surface)',
        ];
        $lines = [];
        foreach ($vars as $k => $v) {
            $lines[] = '  '.$k.': '.$v.';';
        }

        return "/* Tickabo site colours (Brief E §3). Set by an admin in the admin panel; generated, do not edit. */\n:root {\n".implode("\n", $lines)."\n}\n";
    }

    // ---------------------------------------------------------------- colour maths

    public static function isHex(string $value): bool
    {
        return preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    private static function mix(string $a, string $b, float $t): string
    {
        [$r1, $g1, $b1] = self::rgb($a);
        [$r2, $g2, $b2] = self::rgb($b);

        return sprintf('#%02X%02X%02X', (int) round($r1 + ($r2 - $r1) * $t), (int) round($g1 + ($g2 - $g1) * $t), (int) round($b1 + ($b2 - $b1) * $t));
    }

    private static function luminance(string $hex): float
    {
        $ch = array_map(function (int $v) {
            $s = $v / 255;

            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));

        return 0.2126 * $ch[0] + 0.7152 * $ch[1] + 0.0722 * $ch[2];
    }

    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }
}
