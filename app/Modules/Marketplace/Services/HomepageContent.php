<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use App\Modules\Marketplace\Models\HomepageSetting;
use App\Support\PublicCode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;

/**
 * OD-046: everything on the home page that an admin can change without code, read and written in one place.
 *
 * Defaults come from config/homepage.php; an admin's change is one row in `homepage_settings`. The home page
 * reads through this class, so a saved change is on the page on the next request: every write drops the
 * cached row set. Nothing here is a secret and nothing here touches events, orders, tickets or money.
 */
final class HomepageContent
{
    private const CACHE_KEY = 'tickabo:homepage:settings:v1';

    private const CACHE_SECONDS = 300;

    /** Default length limit of a text. */
    private const TEXT_MAX = 160;

    // ---------------------------------------------------------------- storage

    /** @return array<string, ?string> every override row, key => value */
    private static function rows(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => HomepageSetting::query()->pluck('value', 'key')->all());
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private static function put(string $key, ?string $value, ?string $userId): void
    {
        HomepageSetting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $userId]);
    }

    private static function drop(string $key): void
    {
        HomepageSetting::query()->where('key', $key)->delete();
    }

    // ---------------------------------------------------------------- texts

    /** @return array<string, array{label: string, default: string, max?: int, multiline?: bool, optional?: bool}> */
    public static function definitions(): array
    {
        return (array) config('homepage.texts', []);
    }

    /** Every text as the page shows it: the admin's version when there is one, else the default. @return array<string, string> */
    public static function texts(): array
    {
        // Phase 4 language: in English the page renders the shipped English copy
        // (lang/en/homepage.php). An admin's override is the Bengali copy, authored in the
        // Bengali-first editor, so it must not leak onto the English page — that would be a
        // mixed-language page. Per-locale homepage editing is a Phase 4 follow-up.
        if (app()->getLocale() === 'en') {
            return self::englishTexts();
        }

        $rows = self::rows();
        $out = [];
        foreach (self::definitions() as $key => $def) {
            $out[$key] = array_key_exists('text:'.$key, $rows) ? (string) $rows['text:'.$key] : (string) $def['default'];
        }
        // Brief M2: an English override must not leak onto the বাংলা header.
        if (($out['nav.organizer_login'] ?? '') === 'Organizer Login') {
            $out['nav.organizer_login'] = 'অর্গানাইজার লগইন';
        }

        return $out;
    }

    /** The English copy, keyed exactly like definitions() — never a Bengali fallback (see texts()). */
    private static function englishTexts(): array
    {
        $en = Lang::get('homepage', [], 'en');
        $out = [];
        foreach (self::definitions() as $key => $def) {
            $out[$key] = is_array($en) ? (string) ($en[$key] ?? '') : '';
        }

        return $out;
    }

    public static function text(string $key): string
    {
        if (app()->getLocale() === 'en') {
            return (string) (self::englishTexts()[$key] ?? '');
        }

        $rows = self::rows();
        if (array_key_exists('text:'.$key, $rows)) {
            return (string) $rows['text:'.$key];
        }

        return (string) (self::definitions()[$key]['default'] ?? '');
    }

    /** The editor's field list, grouped as on the page. @return list<array<string, mixed>> */
    public static function editorGroups(): array
    {
        $rows = self::rows();
        $titles = (array) config('homepage.groups', []);
        $groups = [];
        foreach (self::definitions() as $key => $def) {
            $group = strstr($key, '.', true) ?: 'other';
            $overridden = array_key_exists('text:'.$key, $rows);
            $groups[$group] ??= ['key' => $group, 'title' => (string) ($titles[$group] ?? ucfirst($group)), 'fields' => []];
            $groups[$group]['fields'][] = [
                'key' => $key,
                'label' => (string) $def['label'],
                'value' => $overridden ? (string) $rows['text:'.$key] : (string) $def['default'],
                'default' => (string) $def['default'],
                'changed' => $overridden,
                'max' => (int) ($def['max'] ?? self::TEXT_MAX),
                'multiline' => (bool) ($def['multiline'] ?? false),
                'optional' => (bool) ($def['optional'] ?? false),
            ];
        }
        $order = array_keys($titles);
        uksort($groups, fn ($a, $b) => (array_search($a, $order, true) === false ? 999 : array_search($a, $order, true))
            <=> (array_search($b, $order, true) === false ? 999 : array_search($b, $order, true)));

        return array_values($groups);
    }

    /**
     * Checks one submitted text. Returns [clean value, null] or [null, error message]. A null $value means
     * "back to the default" and is always fine.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function checkText(string $key, mixed $value): array
    {
        $def = self::definitions()[$key] ?? null;
        if ($def === null) {
            return [null, 'This text does not exist.'];
        }
        if ($value === null) {
            return [null, null];
        }
        if (! is_string($value)) {
            return [null, 'The text must be plain text.'];
        }
        $multiline = (bool) ($def['multiline'] ?? false);
        $clean = str_replace(["\r\n", "\r"], "\n", $value);
        $clean = $multiline ? $clean : str_replace("\n", ' ', $clean);
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $clean)) {
            return [null, 'The text contains characters that cannot be shown.'];
        }
        $clean = trim(preg_replace('/[ \t]+/u', ' ', $clean) ?? '');
        $max = (int) ($def['max'] ?? self::TEXT_MAX);
        if (mb_strlen($clean) > $max) {
            return [null, "This text can be at most {$max} characters."];
        }
        if ($clean === '' && ! ($def['optional'] ?? false)) {
            return [null, 'This text cannot be empty. Use "Reset" to go back to the original.'];
        }
        foreach ((array) config('homepage.forbidden_terms', []) as $pattern) {
            if (preg_match($pattern, $clean)) {
                return [null, 'Commission and platform-charge wording is not shown on public pages. Remove it from this text.'];
            }
        }

        return [$clean, null];
    }

    /**
     * Stores checked texts. $changes: key => clean string, or null to go back to the default.
     *
     * @param  array<string, ?string>  $changes
     * @return list<string> the keys whose stored state changed
     */
    public static function saveTexts(array $changes, ?string $userId): array
    {
        $rows = self::rows();
        $defs = self::definitions();
        $changed = [];
        foreach ($changes as $key => $value) {
            if (! isset($defs[$key])) {
                continue;
            }
            $rowKey = 'text:'.$key;
            $had = array_key_exists($rowKey, $rows);
            // Saving the default text is the same as resetting: no row, so a later change of the default shows through.
            if ($value === null || $value === (string) $defs[$key]['default']) {
                if ($had) {
                    self::drop($rowKey);
                    $changed[] = $key;
                }

                continue;
            }
            if (! $had || (string) $rows[$rowKey] !== $value) {
                self::put($rowKey, $value, $userId);
                $changed[] = $key;
            }
        }
        if ($changed !== []) {
            self::flush();
        }

        return $changed;
    }

    // ---------------------------------------------------------------- social links

    /** @return array<string, array{label: string, url: string}> every platform; url '' = not shown */
    public static function social(): array
    {
        $rows = self::rows();
        $out = [];
        foreach ((array) config('homepage.social', []) as $name => $cfg) {
            $url = (string) ($rows['social:'.$name] ?? '');
            $out[$name] = ['label' => (string) $cfg['label'], 'url' => self::checkSocial($name, $url)[0] ?? ''];
        }

        return $out;
    }

    /**
     * Checks one social link. '' is fine (the icon is hidden). Otherwise it must be an https link on one of
     * the platform's own hosts, so the footer can never be pointed at an arbitrary site.
     *
     * @return array{0: ?string, 1: ?string} [clean url, null] or [null, error]
     */
    public static function checkSocial(string $name, mixed $value): array
    {
        $cfg = config('homepage.social.'.$name);
        if (! is_array($cfg)) {
            return [null, 'Unknown social platform.'];
        }
        if ($value === null || $value === '') {
            return ['', null];
        }
        if (! is_string($value) || mb_strlen($value) > 300 || preg_match('/[\x00-\x20\x7F"\'<>\\\\]/', $value)) {
            return [null, 'Enter the full link, without spaces.'];
        }
        $parts = parse_url($value);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return [null, 'The link must be a secure (https) link to the platform itself.'];
        }
        foreach ((array) $cfg['hosts'] as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return [$value, null];
            }
        }

        return [null, 'That is not a '.$cfg['label'].' link.'];
    }

    /** @param  array<string, string>  $links  checked links, name => url ('' removes) */
    public static function saveSocial(array $links, ?string $userId): void
    {
        foreach ($links as $name => $url) {
            if (config('homepage.social.'.$name) === null) {
                continue;
            }
            $url === '' ? self::drop('social:'.$name) : self::put('social:'.$name, $url, $userId);
        }
        self::flush();
    }

    // ---------------------------------------------------------------- sections

    /** @return array<string, bool> */
    public static function sections(): array
    {
        $rows = self::rows();
        $out = [];
        foreach ((array) config('homepage.sections', []) as $name => $cfg) {
            $out[$name] = array_key_exists('section:'.$name, $rows) ? $rows['section:'.$name] === '1' : (bool) $cfg['default'];
        }

        return $out;
    }

    /** @param  array<string, bool>  $sections */
    public static function saveSections(array $sections, ?string $userId): void
    {
        foreach ($sections as $name => $on) {
            if (config('homepage.sections.'.$name) !== null) {
                self::put('section:'.$name, $on ? '1' : '0', $userId);
            }
        }
        self::flush();
    }

    // ---------------------------------------------------------------- featured events

    /** The admin's featured events, as event codes in display order. @return list<string> */
    public static function featuredCodes(): array
    {
        $raw = self::rows()['featured'] ?? null;
        $codes = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($codes)) {
            return [];
        }

        return array_values(array_filter($codes, fn ($c) => is_string($c) && PublicCode::isValid('EV', 6, $c)));
    }

    /** @param  list<string>  $codes  already checked: valid, existing, no duplicates */
    public static function saveFeatured(array $codes, ?string $userId): void
    {
        $codes === [] ? self::drop('featured') : self::put('featured', json_encode(array_values($codes)), $userId);
        self::flush();
    }

    /**
     * The featured list for the editor: every picked event with what the admin needs to see about it.
     *
     * @return list<array{code: string, title: string, status: string, starts_at: ?string, shown: bool}>
     */
    public static function featuredForEditor(): array
    {
        $codes = self::featuredCodes();
        if ($codes === []) {
            return [];
        }
        $events = Event::query()->whereIn('public_code', $codes)->get(['public_code', 'title', 'status', 'starts_at'])->keyBy('public_code');
        $out = [];
        foreach ($codes as $code) {
            $e = $events->get($code);
            if ($e === null) {
                continue;
            }
            $out[] = [
                'code' => $code,
                'title' => (string) $e->title,
                'status' => (string) $e->status,
                'starts_at' => $e->starts_at?->toIso8601ZuluString(),
                // The slider only ever shows a published event that has not started yet.
                'shown' => $e->status === Event::STATUS_PUBLISHED && $e->starts_at !== null && $e->starts_at->isFuture(),
            ];
        }

        return $out;
    }

    // ---------------------------------------------------------------- site artwork

    public static function siteArtworkPath(string $slot): ?string
    {
        $path = self::rows()['artwork:'.$slot] ?? null;

        return ArtworkStore::isValidSitePath($slot, $path) ? $path : null;
    }

    /** Records (or with null clears) a site image and returns the path it replaced. */
    public static function setSiteArtwork(string $slot, ?string $path, ?string $userId): ?string
    {
        $old = self::siteArtworkPath($slot);
        $path === null ? self::drop('artwork:'.$slot) : self::put('artwork:'.$slot, $path, $userId);
        self::flush();

        return $old;
    }

    /**
     * The image the page shows for a site slot when no event supplies one: the admin's upload, else the
     * built-in image, else null (the hero background has no built-in image).
     */
    public static function siteArtworkUrl(string $slot): ?string
    {
        return ArtworkStore::siteUrl($slot, self::siteArtworkPath($slot)) ?? ArtworkStore::builtInUrl($slot);
    }

    // ---------------------------------------------------------------- cities

    /**
     * The city filter's key for a ?city= value: the key itself, or (so an older link still works) the
     * city's name in any of its spellings. Null when it is not a listed city.
     */
    public static function cityKey(mixed $value): ?string
    {
        if (! is_string($value) || ($value = trim($value)) === '') {
            return null;
        }
        $cities = (array) config('homepage.cities', []);
        if (isset($cities[$value])) {
            return $value;
        }
        $needle = mb_strtolower($value);
        foreach ($cities as $key => $spellings) {
            foreach ((array) $spellings as $spelling) {
                if (mb_strtolower((string) $spelling) === $needle) {
                    return (string) $key;
                }
            }
            if (mb_strtolower(self::text('city.'.$key)) === $needle) {
                return (string) $key;
            }
        }

        return null;
    }
}
