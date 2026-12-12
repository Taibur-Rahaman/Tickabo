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

    /**
     * Phase 6 (Ticket Studio, Custom Theme builder): the per-element colours a custom theme may carry on top
     * of primary/accent/layout — border, theme (page) background, main text, header-box background,
     * info-box background, info-box text, terms-box background, terms text, pill/footer background and
     * the second accent (the ADMIT ONE strip's far end). All optional; a hand-picked text colour is used
     * only when it passes 4.5:1 on its box (guardedText), else the readable colour for that box — so a
     * custom theme can never print white on white or black on black. Built-in themes do not carry these
     * keys. Field order follows the Layered Ticket demo's Custom Theme builder.
     */
    public const CUSTOM_COLOR_KEYS = ['border', 'page_bg', 'wash_ink', 'head_bg', 'grid_bg', 'card_ink', 'terms_bg', 'terms_ink', 'pill_bg', 'accent2'];

    /** Every key a custom theme stores: the original three plus the per-element colours. */
    public const CUSTOM_KEYS = ['primary', 'accent', 'layout', 'border', 'page_bg', 'wash_ink', 'head_bg', 'grid_bg', 'card_ink', 'terms_bg', 'terms_ink', 'pill_bg', 'accent2'];

    /** Display options (OD-042, owner rules 2026-11-28): manual text colour, header fit, page size. */
    public const TEXT_COLORS = ['auto', 'white', 'black'];

    /** Header-text tone (Layered Ticket demo: Text tone Auto / light / dark) — the text over the header
     * artwork only, separate from the body text colour above. Auto measures the header artwork. */
    public const HEADER_TEXT_TONES = ['auto', 'light', 'dark'];

    public const FITS = ['image', 'page'];

    public const PAGE_SIZES = ['A4', 'Legal', 'A3'];

    /**
     * FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06, authoritative): glass opacity, image
     * crop/fit/positioning. Glass is a translucent fill over the full-page background (never
     * backdrop-filter — the PDF renderer cannot do it; the HTML view uses rgba fills too).
     * glass_opacity 0–100, default 12 (very low — the background shows through). background_fit
     * cover = fill the page (crop), contain = fit the whole image. Positions pick which part of a
     * cropped image stays visible. header_position places the header artwork in its band.
     */
    public const GLASS_OPACITY_DEFAULT = 12;

    public const BACKGROUND_FITS = ['cover', 'contain', 'stretch'];

    public const BACKGROUND_POSITIONS = ['center', 'top', 'bottom'];

    public const HEADER_POSITIONS = ['center', 'top'];

    /** Designer asset specs (FINAL A4 TICKET SPEC, 300 DPI) from config/ticket_themes.php. */
    public static function assetSpecs(): array
    {
        return (array) config('ticket_themes.asset_specs', []);
    }

    /**
     * Display options stored in `events.ticket_theme_colors` alongside the custom colours (same JSON
     * column, no new migration): text_color (auto = adapt to the header/background, white, black),
     * header_text_tone (auto = measure the header artwork, light, dark — the demo's Text tone, for the
     * header text only), fit (image = fit to image, page = fit to page), page_size (A4 | Legal | A3),
     * glass_opacity (0–100, default 12), background_fit (cover | contain | stretch — stretch fills the
     * page exactly, like the demo), background_position (center | top | bottom) and header_position
     * (center | top). Invalid or missing values fall back to the defaults — a bad value never breaks
     * a ticket.
     */
    public static function displayOptions(?array $stored): array
    {
        $stored = is_array($stored) ? $stored : [];
        $glass = $stored['glass_opacity'] ?? null;
        $glass = is_numeric($glass) ? (int) $glass : self::GLASS_OPACITY_DEFAULT;

        return [
            'text_color' => in_array($stored['text_color'] ?? null, self::TEXT_COLORS, true) ? $stored['text_color'] : 'auto',
            'header_text_tone' => in_array($stored['header_text_tone'] ?? null, self::HEADER_TEXT_TONES, true) ? $stored['header_text_tone'] : 'auto',
            'fit' => in_array($stored['fit'] ?? null, self::FITS, true) ? $stored['fit'] : 'image',
            'page_size' => in_array($stored['page_size'] ?? null, self::PAGE_SIZES, true) ? $stored['page_size'] : 'A4',
            'glass_opacity' => max(0, min(100, $glass)),
            'background_fit' => in_array($stored['background_fit'] ?? null, self::BACKGROUND_FITS, true) ? $stored['background_fit'] : 'cover',
            'background_position' => in_array($stored['background_position'] ?? null, self::BACKGROUND_POSITIONS, true) ? $stored['background_position'] : 'center',
            'header_position' => in_array($stored['header_position'] ?? null, self::HEADER_POSITIONS, true) ? $stored['header_position'] : 'center',
        ];
    }

    /** Option keys carried by displayOptions(), for the merge helpers below. */
    public const OPTION_KEYS = ['text_color', 'header_text_tone', 'fit', 'page_size', 'glass_opacity', 'background_fit', 'background_position', 'header_position'];

    /**
     * Full-page background image path (FINAL A4 TICKET SPEC, layer 1): stored in
     * `events.ticket_theme_colors['background_path']` (event level) or in the per-category design
     * (`by_class[<class>]['background_path']`, which wins for that class). Same JSON column, no
     * migration. Returns the stored path only when it matches the BannerStore background shape.
     */
    public static function backgroundPath(?array $stored, ?string $class = null): ?string
    {
        $stored = is_array($stored) ? $stored : [];
        if ($class !== null && $class !== '') {
            // The raw entry, not classDesign(): a category may hold only its own background (written
            // by the per-category background upload) before any design is saved for it.
            $entry = self::classEntry($stored, $class);
            if (is_string($entry['background_path'] ?? null) && self::isBackgroundPath($entry['background_path'])) {
                return $entry['background_path'];
            }
        }
        $path = $stored['background_path'] ?? null;

        return is_string($path) && self::isBackgroundPath($path) ? $path : null;
    }

    /** One category's OWN stored background path (never the event-level one), or null. */
    public static function classBackgroundPath(?array $stored, string $class): ?string
    {
        $entry = self::classEntry($stored, $class);
        $path = $entry['background_path'] ?? null;

        return is_string($path) && self::isBackgroundPath($path) ? $path : null;
    }

    /** Categories that carry their own full-page background, by stored name. @return list<string> */
    public static function classBackgrounds(?array $stored): array
    {
        $out = [];
        foreach (self::byClass($stored) as $name => $entry) {
            if (is_string($entry['background_path'] ?? null) && self::isBackgroundPath($entry['background_path'])) {
                $out[] = self::canonicalClass((string) $name);
            }
        }

        return $out;
    }

    /**
     * Writes (or with null clears) one category's own background path. Every other key of that
     * category's entry, every other category and all event-level keys survive.
     */
    public static function mergeClassBackground(?array $stored, string $class, ?string $path): ?array
    {
        $out = is_array($stored) ? $stored : [];
        $byClass = self::byClass($out);
        $key = self::classKey($out, $class);
        $entry = $byClass[$key] ?? [];
        if ($path !== null) {
            $entry['background_path'] = $path;
        } else {
            unset($entry['background_path']);
        }
        if ($entry === []) {
            unset($byClass[$key]);
        } else {
            $byClass[$key] = $entry;
        }
        if ($byClass === []) {
            unset($out['by_class']);
        } else {
            $out['by_class'] = $byClass;
        }

        return $out === [] ? null : $out;
    }

    public static function isBackgroundPath(string $path): bool
    {
        return (bool) preg_match('#^ticket-backgrounds/[0-9a-f-]{36}/[A-Za-z0-9]{32}\.(png|jpg|webp)$#', $path);
    }

    /**
     * Merge for `events.ticket_theme_colors` on a theme change: the stored display options survive
     * (a theme change must not wipe the text/fit/page choices), and so do the per-category designs
     * (`by_class`) and the full-page background (`background_path`). The custom colours are replaced
     * by $custom (or dropped when the new theme is built-in), and $options overrides the stored
     * ones. Returns null when nothing is left to store.
     */
    public static function mergeThemeColors(?array $stored, ?array $custom, array $options): ?array
    {
        $out = [];
        foreach (self::OPTION_KEYS as $k) {
            if (isset($stored[$k])) {
                $out[$k] = $stored[$k];
            }
        }
        // The saved per-category designs and the full-page background are not part of the theme
        // choice: changing the event theme (or its display options) must never drop them.
        if (self::byClass($stored) !== []) {
            $out['by_class'] = self::byClass($stored);
        }
        if (is_string($stored['background_path'] ?? null) && self::isBackgroundPath($stored['background_path'])) {
            $out['background_path'] = $stored['background_path'];
        }
        if (is_array($custom)) {
            foreach (self::CUSTOM_KEYS as $k) {
                if (isset($custom[$k])) {
                    $out[$k] = $custom[$k];
                }
            }
        }
        foreach (self::OPTION_KEYS as $k) {
            if (array_key_exists($k, $options) && $options[$k] !== null) {
                $out[$k] = $options[$k];
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * Per-category saved design (OD-042, owner rule 2026-11-28): a design is saved PER ticket
     * category — VIP buyers see the VIP design, Premium buyers the Premium one — applied
     * automatically at render. Stored in `events.ticket_theme_colors['by_class'][<class>]`
     * (same JSON column, no migration): theme key + optional custom colours + display options.
     * The event-level theme stays the default for classes without a saved design.
     */
    public static function classDesign(?array $stored, string $class): ?array
    {
        $entry = self::classEntry($stored, $class);
        if ($entry === null) {
            return null;
        }
        $key = $entry['theme'] ?? null;

        return ($key === self::CUSTOM || isset(self::builtIn()[$key])) ? $entry : null;
    }

    /** `by_class` as stored (array entries only). @return array<string, array> */
    private static function byClass(?array $stored): array
    {
        $byClass = (is_array($stored) && isset($stored['by_class']) && is_array($stored['by_class'])) ? $stored['by_class'] : [];

        return array_filter($byClass, 'is_array');
    }

    /** The raw stored entry for a category (names compare case-insensitively), or null. */
    private static function classEntry(?array $stored, string $class): ?array
    {
        $want = mb_strtolower(trim($class));
        foreach (self::byClass($stored) as $k => $entry) {
            if (mb_strtolower(trim((string) $k)) === $want) {
                return $entry;
            }
        }

        return null;
    }

    /** The key a category is (or will be) stored under: the existing key when one matches, else its canonical name. */
    private static function classKey(?array $stored, string $class): string
    {
        $want = mb_strtolower(trim($class));
        foreach (array_keys(self::byClass($stored)) as $k) {
            if (mb_strtolower(trim((string) $k)) === $want) {
                return (string) $k;
            }
        }

        return self::canonicalClass($class);
    }

    /** A seeded class keeps its seeded spelling ("vip" -> "VIP"); any other name is kept as typed, trimmed. */
    public static function canonicalClass(string $class): string
    {
        $class = trim($class);
        foreach (self::CLASSES as $seeded) {
            if (mb_strtolower($seeded) === mb_strtolower($class)) {
                return $seeded;
            }
        }

        return $class;
    }

    /**
     * Category names are decided by the organizer/admin, never fixed in code (OD-031): a name is any
     * short single-line label. Returns the cleaned name, or null when it cannot be one.
     */
    public static function cleanClassName(mixed $value): ?string
    {
        // One line of text: a tab, a line break or any other control character is refused outright.
        if (! is_string($value) || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            return null;
        }
        $name = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($name === '' || mb_strlen($name) > self::CLASS_NAME_MAX) {
            return null;
        }

        return self::canonicalClass($name);
    }

    /** Longest category name accepted (the same limit as a ticket type name). */
    public const CLASS_NAME_MAX = 100;

    /** Most per-category entries kept on one event, so the JSON column stays small. */
    public const CLASS_DESIGNS_MAX = 40;

    /** True when saving $class would add an entry beyond CLASS_DESIGNS_MAX. */
    public static function classLimitReached(?array $stored, string $class): bool
    {
        return self::classEntry($stored, $class) === null && count(self::byClass($stored)) >= self::CLASS_DESIGNS_MAX;
    }

    /**
     * Saved per-category designs, keyed by category name: the seeded classes first (seeded spelling),
     * then every custom-named category as it was saved.
     */
    public static function classDesigns(?array $stored): array
    {
        $out = [];
        foreach (self::CLASSES as $class) {
            $entry = self::classDesign($stored, $class);
            if ($entry !== null) {
                $out[$class] = $entry;
            }
        }
        foreach (array_keys(self::byClass($stored)) as $k) {
            $name = self::canonicalClass((string) $k);
            if (! isset($out[$name]) && ($entry = self::classDesign($stored, $name)) !== null) {
                $out[$name] = $entry;
            }
        }

        return $out;
    }

    /**
     * The category names a picker offers for one event: the seeded classes (unless $seeded is false), then the
     * event's own names ($extra — its ticket type names), then any name that already has something saved.
     *
     * @param  iterable<string>  $extra
     * @return list<string>
     */
    public static function classNames(?array $stored, iterable $extra = [], bool $seeded = true): array
    {
        $out = [];
        $seen = [];
        $add = function (mixed $name) use (&$out, &$seen) {
            $clean = self::cleanClassName($name);
            if ($clean !== null && ! isset($seen[mb_strtolower($clean)])) {
                $seen[mb_strtolower($clean)] = true;
                $out[] = $clean;
            }
        };
        if ($seeded) {
            foreach (self::CLASSES as $class) {
                $add($class);
            }
        }
        foreach ($extra as $name) {
            $add($name);
        }
        foreach (array_keys(self::byClass($stored)) as $k) {
            $add((string) $k);
        }

        return $out;
    }

    /**
     * Merge one per-category design into `events.ticket_theme_colors`: the event-level keys and
     * every other class's design survive. The class's own stored entry is the starting point, so
     * what this call does not send stays: its own background, and any display option not in
     * $options. The theme is replaced; custom colours follow the theme (kept for a custom theme,
     * dropped for a built-in one).
     */
    public static function mergeClassDesign(?array $stored, string $class, string $themeKey, ?array $custom, array $options): ?array
    {
        $out = is_array($stored) ? $stored : [];
        $byClass = self::byClass($out);
        $key = self::classKey($out, $class);
        $entry = $byClass[$key] ?? [];
        $entry['theme'] = $themeKey;
        foreach (self::CUSTOM_KEYS as $k) {
            unset($entry[$k]);
        }
        if (is_array($custom)) {
            foreach (self::CUSTOM_KEYS as $k) {
                if (isset($custom[$k])) {
                    $entry[$k] = $custom[$k];
                }
            }
        }
        foreach (self::OPTION_KEYS as $k) {
            if (isset($options[$k])) {
                $entry[$k] = $options[$k];
            }
        }
        $byClass[$key] = $entry;
        $out['by_class'] = $byClass;

        return $out;
    }

    /**
     * Resolved body-text colour (OD-042, owner rules 2026-11-28): the text MUST follow the header —
     * auto-adapt picks the readable colour from the uploaded header/background image (or the theme's
     * page colour when there is no banner), the manual white/black choice overrides it, and a final
     * CONTRAST GUARD flips the colour if it would match the background, so white-on-white and
     * black-on-black can never happen. Returns '#FFFFFF' or '#000000'. The HTML view + PDF (Phase 4
     * renderer) apply this; the picker exposes it so the organizer sees what the text will render as.
     */
    public static function resolveTextColor(array $theme, ?string $bannerPath, string $manual = 'auto'): string
    {
        $bgLuminance = null;
        if ($bannerPath) {
            $bgLuminance = self::bannerLuminance($bannerPath);
        }
        if ($bgLuminance === null) {
            $bgLuminance = self::luminance((string) ($theme['page_bg'] ?? '#FFFFFF'));
        }
        $darkBg = $bgLuminance < 0.5;
        $color = $manual === 'white' ? '#FFFFFF' : ($manual === 'black' ? '#000000' : ($darkBg ? '#FFFFFF' : '#000000'));
        // Contrast guard: the chosen colour must never match the background class.
        if ($color === '#FFFFFF' && ! $darkBg) {
            return '#000000';
        }
        if ($color === '#000000' && $darkBg) {
            return '#FFFFFF';
        }

        return $color;
    }

    /**
     * The colour of text over the header artwork (Layered Ticket demo: Text tone Auto / light / dark).
     * Auto measures the header artwork (or the page background when there is none); light/dark force
     * white/black, still guarded against the measured background so text never vanishes.
     */
    public static function resolveHeaderTextColor(array $theme, ?string $bannerPath, array $opts): string
    {
        $tone = $opts['header_text_tone'] ?? 'auto';
        $manual = $tone === 'light' ? 'white' : ($tone === 'dark' ? 'black' : 'auto');

        return self::resolveTextColor($theme, $bannerPath, $manual);
    }

    /**
     * Phase 6 contrast guard for text over artwork: white or black, whichever reads on $luminance; a manual
     * white/black choice is kept unless it would fall under 3:1 (white on white, black on black), then it
     * flips. Shared by the PDF renderer and the HTML ticket.
     */
    public static function guardText(string $manual, float $luminance): string
    {
        $onWhite = 1.05 / ($luminance + 0.05);
        $onBlack = ($luminance + 0.05) / 0.05;
        if ($manual === 'white') {
            return $onWhite >= 3.0 ? '#FFFFFF' : '#000000';
        }
        if ($manual === 'black') {
            return $onBlack >= 3.0 ? '#000000' : '#FFFFFF';
        }

        return $onWhite >= $onBlack ? '#FFFFFF' : '#000000';
    }

    /**
     * Phase 6: average relative luminance of image bytes as seen through a white glass veil of $glass
     * percent (sampled on a 20x20 grid), or null when it cannot be read.
     */
    public static function imageLuminance(string $bytes, int $glass = 0): ?float
    {
        if (! function_exists('imagecreatefromstring') || ($img = @imagecreatefromstring($bytes)) === false) {
            return null;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $k = max(0, min(100, $glass)) / 100;
        $lin = fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        $sum = 0.0;
        $n = 0;
        for ($x = 0; $x < $w; $x += max(1, (int) ($w / 20))) {
            for ($y = 0; $y < $h; $y += max(1, (int) ($h / 20))) {
                $rgb = imagecolorat($img, $x, $y);
                $c = array_map(fn ($v) => ($v + (255 - $v) * $k) / 255, [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF]);
                $sum += 0.2126 * $lin($c[0]) + 0.7152 * $lin($c[1]) + 0.0722 * $lin($c[2]);
                $n++;
            }
        }
        imagedestroy($img);

        return $n > 0 ? $sum / $n : null;
    }

    /** Average relative luminance of the stored banner image (0 = black, 1 = white), or null. */
    private static function bannerLuminance(string $path): ?float
    {
        if (! function_exists('imagecreatefromstring') || ! preg_match('#^ticket-banners/[0-9a-f-]{36}/[A-Za-z0-9]{32}\.(png|jpg|webp)$#', $path)) {
            return null;
        }
        $disk = \Illuminate\Support\Facades\Storage::disk(config('ticket_themes.banner.disk'));
        if (! $disk->exists($path)) {
            return null;
        }
        $img = @imagecreatefromstring((string) $disk->get($path));
        if (! $img) {
            return null;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $sum = 0.0;
        $n = 0;
        for ($x = 0; $x < $w; $x += max(1, (int) ($w / 20))) {
            for ($y = 0; $y < $h; $y += max(1, (int) ($h / 20))) {
                $rgb = imagecolorat($img, $x, $y);
                $r = (($rgb >> 16) & 0xFF) / 255;
                $g = (($rgb >> 8) & 0xFF) / 255;
                $b = ($rgb & 0xFF) / 255;
                $lin = fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
                $sum += 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
                $n++;
            }
        }
        imagedestroy($img);

        return $n > 0 ? $sum / $n : null;
    }

    /**
     * OD-042 (Fix 2): the seeded ticket classes. One theme per event, but each class gets its own
     * gradient in the same family (same two theme colours, different blend + angle). Category names
     * are decided by admin/moderator, not fixed in code (OD-031): a name outside this list still gets
     * a deterministic gradient (crc32 pick among the seeded blends), never an error.
     */
    public const CLASSES = ['General', 'VIP', 'VVIP', 'Premium', 'Early Bird'];

    /** [from-mix, to-mix, angle]: fraction of accent mixed into primary (from) / of primary into accent (to). */
    private const CLASS_BLENDS = [
        'general' => [0.0, 0.0, 135],
        'vip' => [0.25, 0.15, 120],
        'vvip' => [0.45, 0.0, 105],
        'premium' => [0.0, 0.30, 150],
        'early bird' => [0.15, 0.60, 90],
    ];

    /** @return array<string, array{name:string, layout:string, primary:string, accent:string}> */
    public static function builtIn(): array
    {
        return (array) config('ticket_themes.themes', []);
    }

    public static function defaultKey(): string
    {
        return (string) config('ticket_themes.default', 'purple-full');
    }

    /** @return list<string> */
    public static function layouts(): array
    {
        return (array) config('ticket_themes.layouts', []);
    }

    /**
     * Header-background presets (owner-supplied 2026-11-28): the preset header artworks for the
     * purple themes, served from public/ so the picker can show them. `for_themes` says which themes
     * each preset is offered for; the banner slot itself exists in every layout.
     *
     * @return list<array{key:string, name:string, url:string, for_themes:list<string>}>
     */
    public static function headerBackgroundPresets(): array
    {
        return collect((array) config('ticket_themes.header_background_presets', []))->map(fn ($p) => [
            'key' => (string) ($p['key'] ?? ''),
            'name' => (string) ($p['name'] ?? ''),
            'url' => '/'.ltrim((string) ($p['file'] ?? ''), '/'),
            'for_themes' => array_values((array) ($p['for_themes'] ?? [])),
        ])->values()->all();
    }

    /**
     * Phase 6 (Ticket Studio, panel 1): the full-page background presets, served from public/.
     *
     * @return list<array{key:string, name:string, url:string}>
     */
    public static function backgroundPresets(): array
    {
        return collect((array) config('ticket_themes.background_presets', []))->map(fn ($p) => [
            'key' => (string) ($p['key'] ?? ''),
            'name' => (string) ($p['name'] ?? ''),
            'url' => '/'.ltrim((string) ($p['file'] ?? ''), '/'),
        ])->values()->all();
    }

    /** Phase 6: the design-image thumbnail of a built-in theme for the picker, or null. */
    public static function previewUrl(string $key): ?string
    {
        $file = config('ticket_themes.theme_previews.'.$key);

        return is_string($file) && $file !== '' ? '/'.ltrim($file, '/') : null;
    }

    /**
     * Phase 6: the catalogue the Studio picker shows — every built-in theme resolved, with its per-class
     * gradients and its design thumbnail. One place for the organizer and admin responses.
     */
    public static function catalogue(): array
    {
        return collect(self::builtIn())->map(function ($t, $key) {
            $resolved = self::resolve($key, null);

            return $resolved + ['default' => $key === self::defaultKey(), 'class_gradients' => self::classGradients($resolved), 'preview_url' => self::previewUrl($key)];
        })->values()->all();
    }

    /** Resolved look for an event (or for raw columns), safe to put in inline styles. */
    public static function forEvent(?Event $event, ?string $class = null): array
    {
        $stored = $event?->ticket_theme_colors;
        $design = ($class !== null && $class !== '') ? self::classDesign($stored, $class) : null;
        $eventOpts = self::displayOptions($stored);
        if ($design !== null) {
            // Per-category saved design overrides the event theme for this class only.
            $theme = self::resolve($design['theme'] ?? null, $design, (bool) $event?->ticket_banner_path);
            $opts = $eventOpts;
            foreach (self::OPTION_KEYS as $k) {
                if (array_key_exists($k, $design)) {
                    $opts[$k] = self::displayOptions($design)[$k];
                }
            }
            $theme['display_options'] = $opts;
            $theme['page_size'] = $opts['page_size'];
            $theme['fit'] = $opts['fit'];
        } else {
            $theme = self::resolve($event?->ticket_theme, $stored, (bool) $event?->ticket_banner_path);
            $opts = $eventOpts;
            $theme['display_options'] = $opts;
        }
        // FINAL A4 TICKET SPEC: the resolved theme carries the full-page background path (layer 1,
        // per-category override wins) and the glass/crop/fit/position choices, so the HTML view and
        // the Phase 4 PDF renderer read the same values.
        $theme['glass_opacity'] = $opts['glass_opacity'];
        $theme['background_fit'] = $opts['background_fit'];
        $theme['background_position'] = $opts['background_position'];
        $theme['header_position'] = $opts['header_position'];
        $theme['background_path'] = self::backgroundPath($stored, $class);
        // Banner-aware text colour for text over the header image; the body colour
        // (text_color_resolved, from resolve()) follows the page background. The header tone is its
        // own control (Layered Ticket demo: Text tone Auto / light / dark) — the body text colour
        // no longer drives the header.
        $theme['text_color_on_header'] = self::resolveHeaderTextColor($theme, $event?->ticket_banner_path, $opts);
        if ($class !== null && $class !== '') {
            $theme['class'] = $class;
            $theme['class_gradient'] = self::gradientForClass($class, $theme);
        }

        return $theme;
    }

    /**
     * Portal QA #6: the theme a ticket was sold with, frozen at issuance (TicketIssuer stores this
     * on the ticket). The resolved theme + the banner path at that moment, so a later theme/banner
     * change cannot alter an already-issued ticket. Phase 6: the event's T&Cs ride in the same
     * snapshot — a later T&C edit must not alter already-issued tickets either. Brief H, H-B1:
     * the header lines ride in it too, for the same reason.
     *
     * @return array{theme: array, banner_path: ?string, terms: ?string, header_lines: array{season: ?string, tagline: ?string, artists: ?string}}
     */
    public static function snapshotFor(?Event $event, ?string $class): array
    {
        return ['theme' => self::forEvent($event, $class), 'banner_path' => $event?->ticket_banner_path, 'terms' => self::eventTerms($event),
            'header_lines' => self::headerLines($event)];
    }

    /**
     * Brief H, H-B1: the event's header lines (season / tagline / artists) as stored, read from
     * the raw attributes so an event without the columns (migration not run yet) reads as nulls
     * instead of throwing. Empty strings count as unset — nothing renders for them.
     *
     * @return array{season: ?string, tagline: ?string, artists: ?string}
     */
    public static function headerLines(?Event $event): array
    {
        $attrs = $event?->getAttributes() ?? [];
        $clean = fn (mixed $v): ?string => is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;

        return ['season' => $clean($attrs['season_line'] ?? null), 'tagline' => $clean($attrs['tagline'] ?? null),
            'artists' => $clean($attrs['artists_line'] ?? null)];
    }

    /**
     * Brief H, H-B1: the header lines one ticket was sold with — frozen in its snapshot, or the
     * event's live lines when the snapshot predates the header-lines field (or there is no
     * snapshot). A snapshot that HAS the key holds the sale-time values, even when they are null
     * (a later edit must not add lines to an issued ticket).
     *
     * @return array{season: ?string, tagline: ?string, artists: ?string}
     */
    public static function headerLinesForTicket(?array $snapshot, ?Event $event): array
    {
        if (is_array($snapshot) && array_key_exists('header_lines', $snapshot) && is_array($snapshot['header_lines'])) {
            $lines = $snapshot['header_lines'];
            $clean = fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null;

            return ['season' => $clean($lines['season'] ?? null), 'tagline' => $clean($lines['tagline'] ?? null),
                'artists' => $clean($lines['artists'] ?? null)];
        }

        return self::headerLines($event);
    }

    /**
     * Brief H, H-B1: the header date pill — the SHORT date only, demo shape "SEP 26 • 2026"
     * (no time, no timezone). One rule for both renderers: the HTML preview (TicketRenderer)
     * and the real PDF (EntryPassBuilder) print the same pill. Null when the value does not
     * parse, so the caller can keep the event's short date instead. Never throws.
     */
    public static function datePill(mixed $at, ?string $tz): ?string
    {
        try {
            $d = \Illuminate\Support\Carbon::parse($at)->setTimezone($tz ?: 'Asia/Dhaka');
        } catch (\Throwable) {
            return null;
        }

        return mb_strtoupper($d->format('M j').' • '.$d->format('Y'));
    }

    /**
     * The event's T&Cs as stored at sale time. Raw attributes, so an event without the `terms`
     * column (migration not run yet) reads as null instead of throwing.
     */
    private static function eventTerms(?Event $event): ?string
    {
        $attrs = $event?->getAttributes() ?? [];
        $value = $attrs['terms'] ?? null;
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    /**
     * Portal QA #6 (Phase 6): the T&Cs one ticket was sold with — frozen in its snapshot, or the
     * event's live terms when the snapshot predates the terms field (or there is no snapshot).
     * A snapshot that HAS the key but holds null means "no custom terms at sale", so it stays null
     * even if the event gains terms later.
     */
    public static function termsForTicket(?array $snapshot, ?Event $event): ?string
    {
        if (is_array($snapshot) && array_key_exists('terms', $snapshot)) {
            $value = $snapshot['terms'];

            return is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        return self::eventTerms($event);
    }

    /**
     * Portal QA #6: the look one ticket renders with — its sale-time snapshot when it has one,
     * otherwise the event's live theme (tickets issued before snapshots existed, or with a snapshot
     * that predates a field the renderer needs). Same shape as snapshotFor().
     *
     * @return array{theme: array, banner_path: ?string, terms: ?string, header_lines: array{season: ?string, tagline: ?string, artists: ?string}}
     */
    public static function forTicket(?array $snapshot, ?Event $event, ?string $class = null): array
    {
        if (is_array($snapshot['theme'] ?? null)) {
            return ['theme' => $snapshot['theme'], 'banner_path' => $snapshot['banner_path'] ?? $event?->ticket_banner_path, 'terms' => self::termsForTicket($snapshot, $event),
                'header_lines' => self::headerLinesForTicket($snapshot, $event)];
        }

        return self::snapshotFor($event, $class);
    }

    /**
     * OD-042 (Fix 2): the gradient for one ticket class, in the theme's own family — both stops are
     * mixes of the theme's primary + accent, so no class ever escapes the event's look. Shared by the
     * HTML ticket view and the PDF entry pass (Fix 1): both call this, so the download matches the view.
     * `on_gradient` reads at 4.5:1 or better across the whole gradient (see readableStops()).
     *
     * @return array{class:string, css:string, from:string, to:string, angle:int, on_gradient:string}
     */
    public static function gradientForClass(string $class, array $theme): array
    {
        $primary = (string) ($theme['primary'] ?? '#111827');
        $accent = (string) ($theme['accent'] ?? '#2563EB');
        $key = mb_strtolower(trim($class));
        $blend = self::CLASS_BLENDS[$key] ?? self::CLASS_BLENDS[self::seededKeyFor($key)];
        [$fromMix, $toMix, $angle] = $blend;
        $from = self::mix($primary, $accent, $fromMix);
        $to = self::mix($accent, $primary, $toMix);
        [$from, $to, $on] = self::readableStops($from, $to);

        return [
            'class' => $class,
            'css' => "linear-gradient({$angle}deg, {$from}, {$to})",
            'from' => $from,
            'to' => $to,
            'angle' => $angle,
            'on_gradient' => $on,
        ];
    }

    /** WCAG AA for normal-size text: the ratio the class label must reach everywhere on its gradient. */
    public const MIN_TEXT_CONTRAST = 4.5;

    /**
     * Contrast guard for the class gradient. The text colour is the one that reads best on the
     * gradient's midpoint, but text sits across the whole band, and on a wide gradient the far end
     * can drop well under 4.5:1 (white on the gold end of Maroon & Gold was 2.10:1). So the stops
     * are NARROWED, never recoloured: a stop that fails moves toward the midpoint, in 1/64 steps,
     * only as far as it takes for the text to reach 4.5:1 at both ends and at every sampled point
     * between them. Both stops stay mixes of the theme's own two colours, a gradient that already
     * passes is returned untouched, and the theme colours themselves are never changed.
     *
     * @return array{0: string, 1: string, 2: string} [from, to, text colour]
     */
    private static function readableStops(string $from, string $to): array
    {
        $mid = self::mix($from, $to, 0.5);
        $on = self::readableOn($mid);
        if (self::gradientReadable($from, $to, $on)) {
            return [$from, $to, $on];
        }
        $steps = 64;
        $fromFails = self::contrast($on, $from) < self::MIN_TEXT_CONTRAST;
        $toFails = self::contrast($on, $to) < self::MIN_TEXT_CONTRAST;
        if ($fromFails || $toFails) {
            for ($i = 1; $i <= $steps; $i++) {
                $f = $fromFails ? self::mix($from, $mid, $i / $steps) : $from;
                $t = $toFails ? self::mix($to, $mid, $i / $steps) : $to;
                if (self::gradientReadable($f, $t, $on)) {
                    return [$f, $t, $on];
                }
            }
        }
        // Both ends pass but a point between them does not (dark text can dip mid-gradient): pull both in.
        for ($i = 1; $i <= $steps; $i++) {
            $f = self::mix($from, $mid, $i / $steps);
            $t = self::mix($to, $mid, $i / $steps);
            if (self::gradientReadable($f, $t, $on)) {
                return [$f, $t, $on];
            }
        }

        return [$mid, $mid, $on]; // a flat midpoint always passes: readableOn() guarantees it
    }

    /** $on reaches MIN_TEXT_CONTRAST at both stops and at seven evenly spaced points between them. */
    private static function gradientReadable(string $from, string $to, string $on): bool
    {
        for ($i = 0; $i <= 8; $i++) {
            if (self::contrast($on, self::mix($from, $to, $i / 8)) < self::MIN_TEXT_CONTRAST) {
                return false;
            }
        }

        return true;
    }

    /** The seeded-class gradients for one resolved theme (picker preview chips + API responses). */
    public static function classGradients(array $theme): array
    {
        $out = [];
        foreach (self::CLASSES as $class) {
            $out[$class] = self::gradientForClass($class, $theme);
        }

        return $out;
    }

    private static function seededKeyFor(string $key): string
    {
        $keys = array_keys(self::CLASS_BLENDS);

        return $keys[abs(crc32($key)) % count($keys)];
    }

    private static function mix(string $a, string $b, float $fraction): string
    {
        $ca = array_map(fn ($h) => hexdec($h), str_split(ltrim($a, '#'), 2));
        $cb = array_map(fn ($h) => hexdec($h), str_split(ltrim($b, '#'), 2));
        $out = '';
        foreach ([0, 1, 2] as $i) {
            $out .= str_pad(dechex((int) round($ca[$i] + ($cb[$i] - $ca[$i]) * $fraction)), 2, '0', STR_PAD_LEFT);
        }

        return '#'.strtoupper($out);
    }

    /**
     * OD-042 (Fix 2, revised 2026-11-28): a resolved theme is the full layout, not just two colours.
     * Fields: key, name, layout (stub|banner), page (dark|light), page_bg, page_fg, grid (light|dark),
     * terms (dark|light), primary, accent, on_primary, on_accent, strip_from, strip_to, strip_fg,
     * strip_css (the ADMIT ONE strip gradient), title (serif-italic|sans-bold), pill (outline|solid),
     * has_banner. Plus the display choices the page actually renders with: text_color_resolved
     * (body text, follows the page background, manual choice + contrast guard applied),
     * text_color_on_header is added by forEvent() (banner-aware, for text over the header image),
     * page_size and fit (the true paper size / header fit from the stored display options).
     * A key that is not built in (e.g. a pre-revision key like 'concert') resolves to the
     * default theme — a removed key never breaks a ticket. Hex fields that fail validation fall back
     * to the default theme's value; enum fields that fail fall back to the default's value.
     */
    public static function resolve(?string $key, ?array $custom, bool $hasBanner = false): array
    {
        $themes = self::builtIn();
        $fallback = $themes[self::defaultKey()] ?? [];
        if ($key === self::CUSTOM && is_array($custom)) {
            $okHex = fn ($v) => is_string($v) && preg_match(self::HEX, $v) ? strtoupper($v) : null;
            $customPage = $okHex($custom['page_bg'] ?? null);
            $customGrid = $okHex($custom['grid_bg'] ?? null);
            $customTerms = $okHex($custom['terms_bg'] ?? null);
            $base = [
                'name' => 'Custom',
                'layout' => $custom['layout'] ?? 'stub',
                // Phase 6: a custom page / box colour decides dark or light for that part, so the text on it
                // follows (readableOn) — the contrast guard of the Custom Theme builder.
                'page' => $customPage !== null && self::readableOn($customPage) === '#FFFFFF' ? 'dark' : 'light',
                'page_bg' => $customPage ?? '#FFFFFF',
                'grid' => $customGrid !== null && self::readableOn($customGrid) === '#FFFFFF' ? 'dark' : 'light',
                'terms' => $customTerms !== null && self::readableOn($customTerms) === '#FFFFFF' ? 'dark' : 'light',
                'primary' => $custom['primary'] ?? null, 'accent' => $custom['accent'] ?? null,
                'strip_from' => $custom['primary'] ?? null, 'strip_to' => $okHex($custom['accent2'] ?? null) ?? ($custom['accent'] ?? null),
                'strip_fg' => null, 'title' => 'serif-italic', 'pill' => $okHex($custom['pill_bg'] ?? null) !== null ? 'solid' : 'outline',
            ];
            // Layered Ticket demo Custom Theme fields: a hand-picked text colour is used only when
            // it passes 4.5:1 on its own box (guardedText), else the readable colour for that box.
            $customCardInk = $okHex($custom['card_ink'] ?? null);
            $customTermsInk = $okHex($custom['terms_ink'] ?? null);
            $extra = array_filter([
                'border' => $okHex($custom['border'] ?? null),
                'grid_bg' => $customGrid,
                'terms_bg' => $customTerms,
                'pill_bg' => $okHex($custom['pill_bg'] ?? null),
                'wash_ink' => $okHex($custom['wash_ink'] ?? null),
                'head_bg' => $okHex($custom['head_bg'] ?? null),
                'card_ink' => $customCardInk !== null ? self::guardedText($customCardInk, $customGrid ?? '#FFFFFF') : null,
                'terms_ink' => $customTermsInk !== null ? self::guardedText($customTermsInk, $customTerms ?? '#FFFFFF') : null,
            ], fn ($v) => $v !== null);
        } else {
            $key = isset($themes[$key]) ? $key : self::defaultKey();
            $base = $themes[$key] ?? [];
            $extra = [];
        }
        $hex = fn ($v, $fb) => is_string($v) && preg_match(self::HEX, $v) ? strtoupper($v) : $fb;
        $enum = fn ($v, $allowed, $fb) => in_array($v, $allowed, true) ? $v : $fb;
        $primary = $hex($base['primary'] ?? null, $fallback['primary'] ?? '#7C3AED');
        $accent = $hex($base['accent'] ?? null, $fallback['accent'] ?? '#A855F7');
        $pageBg = $hex($base['page_bg'] ?? null, $fallback['page_bg'] ?? '#1E0A38');
        $stripFrom = $hex($base['strip_from'] ?? null, $primary);
        $stripTo = $hex($base['strip_to'] ?? null, $accent);
        $stripFg = $hex($base['strip_fg'] ?? null, self::readableOn(self::mix($stripFrom, $stripTo, 0.5)));
        $opts = self::displayOptions($custom);

        return [
            'key' => $key ?? self::defaultKey(),
            'name' => (string) ($base['name'] ?? 'Purple Stub'),
            'layout' => $enum($base['layout'] ?? null, self::layouts(), $fallback['layout'] ?? 'stub'),
            'page' => $enum($base['page'] ?? null, ['dark', 'light'], $fallback['page'] ?? 'dark'),
            'page_bg' => $pageBg,
            // A custom theme's hand-picked main text colour (wash_ink) wins when it passes 4.5:1 on the
            // page background; otherwise the readable colour — the same guard the HTML view and the
            // PDF renderer share, so a saved theme renders the same in both.
            'page_fg' => self::guardedText($extra['wash_ink'] ?? null, $pageBg),
            'grid' => $enum($base['grid'] ?? null, ['light', 'dark'], $fallback['grid'] ?? 'light'),
            'terms' => $enum($base['terms'] ?? null, ['dark', 'light'], $fallback['terms'] ?? 'dark'),
            'primary' => $primary,
            'accent' => $accent,
            'on_primary' => self::readableOn($primary),
            'on_accent' => self::readableOn($accent),
            'strip_from' => $stripFrom,
            'strip_to' => $stripTo,
            'strip_fg' => $stripFg,
            'strip_css' => "linear-gradient(180deg, {$stripFrom}, {$stripTo})",
            'title' => $enum($base['title'] ?? null, ['serif-italic', 'sans-bold'], $fallback['title'] ?? 'serif-italic'),
            'pill' => $enum($base['pill'] ?? null, ['outline', 'solid'], $fallback['pill'] ?? 'outline'),
            'has_banner' => $hasBanner,
            // Body-text colour (page-background based; manual choice + contrast guard applied)
            // and the true paper size / header fit the page renders at. A custom theme's hand-picked
            // main text colour (wash_ink) wins over the text-colour tone control when it is set.
            'text_color_resolved' => isset($extra['wash_ink'])
                ? self::guardedText($extra['wash_ink'], $pageBg)
                : self::resolveTextColor(['page_bg' => $pageBg], null, $opts['text_color']),
            'page_size' => $opts['page_size'],
            'fit' => $opts['fit'],
        ] + $extra;
    }

    /**
     * A hand-picked text colour for a box: used as-is when it passes 4.5:1 on that box, else the
     * readable colour for the box (black or white) — the demo's contrast guard. Null or an invalid
     * hex falls back to the readable colour too, so a bad value never breaks a ticket.
     */
    public static function guardedText(?string $manual, string $boxBg): string
    {
        if ($manual !== null && preg_match(self::HEX, $manual) && self::contrast($manual, $boxBg) >= 4.5) {
            return strtoupper($manual);
        }

        return self::readableOn($boxBg);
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
