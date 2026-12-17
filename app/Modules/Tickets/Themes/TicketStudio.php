<?php

namespace App\Modules\Tickets\Themes;

use App\Modules\Events\Models\Event;
use App\Modules\Tickets\Services\TicketRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Phase 6 (Ticket Studio, Brief D): what the Studio page needs beyond the per-event theme API, shared by the
 * organizer and the admin routes so neither side carries its own copy.
 *
 * - events(): the event dropdown — ACTIVE/UPCOMING events only (not cancelled, not over), limited to the
 *   organizers the caller may see (organizer: their own; admin: all). Sample Fest is NOT a database row:
 *   the page always adds it, so a brand-new organizer never sees an empty page.
 * - samplePreview(): Sample Fest — the themed sample ticket for no event at all, with the same validated
 *   draft body as a save plus a preset header / background to try. Nothing is stored; the ticket says
 *   "Preview: this QR is not a ticket." and its QR encodes no credential.
 */
final class TicketStudio
{
    public const SAMPLE_TITLE = 'Sample Fest';

    /**
     * @param  list<string>|null  $organizerIds  null = every organizer (super admin / platform grant)
     * @return list<array{id: string, title: string, status: string, starts_at: ?string, public_code: ?string}>
     */
    public static function events(?array $organizerIds): array
    {
        if ($organizerIds === []) {
            return [];
        }
        $now = now();
        $query = Event::query()
            ->where('status', '!=', Event::STATUS_CANCELLED)
            ->where(function ($q) use ($now) {
                $q->where('ends_at', '>=', $now)
                    ->orWhere(fn ($q) => $q->whereNull('ends_at')->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '>=', $now)));
            });
        if ($organizerIds !== null) {
            $query->whereIn('organizer_id', $organizerIds);
        }

        return $query->orderBy('starts_at')->orderBy('title')->limit(200)
            ->get(['id', 'title', 'status', 'starts_at', 'public_code'])
            ->map(fn (Event $e) => ['id' => $e->id, 'title' => $e->title, 'status' => $e->status,
                'starts_at' => $e->starts_at?->toIso8601String(), 'public_code' => $e->public_code])
            ->values()->all();
    }

    /** Sample Fest preview HTML for the draft in the query string (theme + options + class + presets). */
    public static function samplePreview(TicketRenderer $renderer, Request $request): string
    {
        $data = Validator::make($request->query(), self::sampleRules())->validate();
        $event = new Event;
        // Brief I: Sample Fest is the Studio's practice ticket — it is no event, so everything on it is
        // a sample, its header lines included (they show what the three lines look like). A REAL event's
        // preview never borrows these: it shows only the lines that event has stored, because that is
        // what its tickets print.
        $event->forceFill([
            'title' => self::SAMPLE_TITLE, 'venue' => 'Dhaka', 'timezone' => 'Asia/Dhaka',
            'starts_at' => now('Asia/Dhaka')->addDays(30)->setTime(18, 0)->utc(), 'public_code' => 'EV-SAMPLE',
            'season_line' => 'SEASON 01', 'tagline' => 'A night under the lights', 'artists_line' => 'Artist One • Artist Two',
        ]);
        $class = TicketThemes::cleanClassName($data['class'] ?? null) ?? 'General';
        if (isset($data['theme'])) {
            $event = ThemeSave::draft($event, $data);
        }
        $images = self::presetImages($data);

        return $renderer->preview($event, $class, $images, $renderer->sampleOverrides($request));
    }

    /** Validation rules for the preset picks a draft preview may carry (Sample Fest or a real event). */
    public static function presetRules(): array
    {
        return [
            'header_preset' => ['nullable', 'string', Rule::in(array_column(TicketThemes::headerBackgroundPresets(), 'key'))],
            'background_preset' => ['nullable', 'string', Rule::in(array_column(TicketThemes::backgroundPresets(), 'key'))],
        ];
    }

    /**
     * The preset picks in validated query data as renderer `$images` (data URIs, downscaled with GD).
     * Only files from the preset config are ever read. A key is present only when that preset was
     * asked for; an unreadable preset file leaves its key out so the stored image still shows.
     *
     * @return array{banner?: string, background?: string}
     */
    public static function presetImages(array $data): array
    {
        $images = [];
        if (isset($data['header_preset'])) {
            $uri = self::presetDataUri(self::presetFile(TicketThemes::headerBackgroundPresets(), $data['header_preset']), 1200);
            if ($uri !== null) {
                $images['banner'] = $uri;
            }
        }
        if (isset($data['background_preset'])) {
            $uri = self::presetDataUri(self::presetFile(TicketThemes::backgroundPresets(), $data['background_preset']), 900);
            if ($uri !== null) {
                $images['background'] = $uri;
            }
        }

        return $images;
    }

    public static function sampleRules(): array
    {
        $rules = ThemeSave::rules();
        $rules['theme'] = ['nullable', ...array_slice($rules['theme'], 1)];

        return $rules + self::presetRules();
    }

    private static function presetFile(array $presets, string $key): ?string
    {
        foreach ($presets as $p) {
            if ($p['key'] === $key) {
                return public_path(ltrim($p['url'], '/'));
            }
        }

        return null;
    }

    /**
     * A shipped preset image as a data URI for the preview, downscaled with GD (a 2 MB PNG would make every
     * preview slow). Only files from the preset config are ever read. Null when it cannot be read.
     */
    private static function presetDataUri(?string $file, int $width): ?string
    {
        if ($file === null || ! is_file($file) || ! function_exists('imagecreatefromstring')) {
            return null;
        }
        $src = @imagecreatefromstring((string) file_get_contents($file));
        if ($src === false) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $tw = min($width, $w);
        $th = max(1, (int) round($h * $tw / $w));
        $out = imagecreatetruecolor($tw, $th);
        imagecopyresampled($out, $src, 0, 0, 0, 0, $tw, $th, $w, $h);
        ob_start();
        imagejpeg($out, null, 82);
        $bytes = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($out);

        return 'data:image/jpeg;base64,'.base64_encode($bytes);
    }
}
