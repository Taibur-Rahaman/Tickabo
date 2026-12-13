<?php

namespace App\Modules\Tickets\Themes;

use App\Modules\Events\Models\Event;
use App\Support\ImageUploads;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * OD-031: the custom theme's banner/logo image. The client's filename and MIME type are ignored: the
 * file must be a real PNG, JPEG or WebP by its own header, within size and pixel limits, and it is
 * decoded and RE-ENCODED with GD (PNG stays PNG for transparency, the rest become WebP when GD
 * supports it, JPEG otherwise). Only the re-encoded copy is stored, under a random name on a private
 * disk, so metadata, scripts or polyglot payloads never survive. Images are embedded into the
 * rendered ticket, never served from a URL.
 */
final class BannerStore
{
    /** @param  bool|null  $gdAvailable  null = detect (tests pass false to simulate a host without GD) */
    public function __construct(private readonly ?bool $gdAvailable = null) {}

    /**
     * FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06, authoritative): the FULL-PAGE background
     * image (layer 1). Same validation + GD re-encode as the header banner, but the print-width
     * config (`ticket_themes.background`, store_max_width 2480 = A4 @ 300 DPI) and the
     * `ticket-backgrounds/` prefix. The path is stored in `events.ticket_theme_colors`
     * ['background_path'] (same JSON column as the other theme options, no migration); with $class
     * it is written to that category's own entry (`by_class[<class>]['background_path']`), which
     * wins for that category at render. Other stored keys survive. Admin + Moderator only — the
     * organizer route does not exist (see AdminTicketThemeController::uploadBackground).
     */
    public function storeBackground(Event $event, UploadedFile $file, ?string $class = null): string
    {
        // The image is validated and written first; the JSON column is then re-read under a row lock
        // and only the one path is changed, so a theme or per-category save made in between survives.
        $name = $this->storeImage($event, $file, 'background', 'ticket-backgrounds');
        $old = DB::transaction(function () use ($event, $class, $name) {
            $locked = Event::query()->lockForUpdate()->findOrFail($event->id);
            $colors = is_array($locked->ticket_theme_colors) ? $locked->ticket_theme_colors : [];
            if ($class !== null) {
                $previous = TicketThemes::classBackgroundPath($colors, $class);
                $colors = TicketThemes::mergeClassBackground($colors, $class, $name);
            } else {
                $previous = TicketThemes::backgroundPath($colors);
                $colors['background_path'] = $name;
            }
            $locked->forceFill(['ticket_theme_colors' => $colors])->save();

            return $previous;
        });
        $event->refresh();
        if ($old && $old !== $name) {
            self::deleteUnlessIssued(config('ticket_themes.background.disk'), $old);
        }

        return $name;
    }

    /** Removes the event-level background, or with $class that category's own background. */
    public function removeBackground(Event $event, ?string $class = null): bool
    {
        $path = DB::transaction(function () use ($event, $class) {
            $locked = Event::query()->lockForUpdate()->findOrFail($event->id);
            $colors = is_array($locked->ticket_theme_colors) ? $locked->ticket_theme_colors : [];
            if ($class !== null) {
                $path = TicketThemes::classBackgroundPath($colors, $class);
                if ($path === null) {
                    return null;
                }
                $colors = TicketThemes::mergeClassBackground($colors, $class, null);
            } else {
                $path = $colors['background_path'] ?? null;
                if (! is_string($path) || ! TicketThemes::isBackgroundPath($path)) {
                    return null;
                }
                unset($colors['background_path']);
            }
            $locked->forceFill(['ticket_theme_colors' => $colors === [] || $colors === null ? null : $colors])->save();

            return $path;
        });
        if ($path === null) {
            return false;
        }
        $event->refresh();
        self::deleteUnlessIssued(config('ticket_themes.background.disk'), $path);

        return true;
    }

    /** data: URI of a stored background image (for embedding), or null. */
    public static function backgroundDataUri(?string $path): ?string
    {
        return self::dataUriFor($path, 'ticket-backgrounds');
    }

    /** data: URI of the stored image (for embedding), or null. */
    public static function dataUri(?string $path): ?string
    {
        return self::dataUriFor($path, 'ticket-banners');
    }

    private static function dataUriFor(?string $path, string $prefix): ?string
    {
        if (! $path || ! preg_match('#^'.preg_quote($prefix, '#').'/[0-9a-f-]{36}/[A-Za-z0-9]{32}\.(png|jpg|webp)$#', $path)) {
            return null;
        }
        $disk = Storage::disk(config('ticket_themes.banner.disk'));
        if (! $disk->exists($path)) {
            return null;
        }

        $mime = str_ends_with($path, '.webp') ? 'webp' : (str_ends_with($path, '.png') ? 'png' : 'jpeg');

        return 'data:image/'.$mime.';base64,'.base64_encode((string) $disk->get($path));
    }

    public function store(Event $event, UploadedFile $file): string
    {
        $name = $this->storeImage($event, $file, 'banner', 'ticket-banners');
        $old = $event->ticket_banner_path;
        $event->forceFill(['ticket_banner_path' => $name])->save();
        if ($old && $old !== $name) {
            self::deleteUnlessIssued(config('ticket_themes.banner.disk'), $old);
        }

        return $name;
    }

    /**
     * Phase 6 (snapshot integrity): an image an already-issued ticket was sold with stays on disk. Every
     * ticket freezes its look at sale (theme_snapshot: the banner path and the background path), and its
     * PDF and HTML view draw that frozen look — so replacing or removing the event's image must never pull
     * it out from under an issued ticket. The file is deleted only when no ticket snapshot names it. The
     * stored names end in 32 random characters, so the file name alone identifies the image.
     */
    public static function deleteUnlessIssued(?string $disk, string $path): void
    {
        $file = basename($path);
        if ($file !== '' && preg_match('/^[A-Za-z0-9]{32}\.(png|jpg|webp)$/', $file)
            && \App\Modules\Tickets\Models\Ticket::query()->where('theme_snapshot', 'like', '%'.$file.'%')->exists()) {
            return;
        }
        Storage::disk($disk)->delete($path);
    }

    /** Shared GD validate + re-encode + store; returns the stored path (does not touch the model). */
    private function storeImage(Event $event, UploadedFile $file, string $cfgKey, string $prefix): string
    {
        $cfg = (array) config('ticket_themes.'.$cfgKey);
        // The error is filed under the request field that was uploaded ('banner' or 'background'),
        // so the caller — and its form — sees the failure on the right field.
        $fail = fn (string $m) => throw ValidationException::withMessages([$cfgKey => $m]);
        // Re-encoding needs GD. Without it, refuse cleanly (422) instead of failing with a PHP error (500).
        $gd = $this->gdAvailable ?? (function_exists('imagecreatetruecolor') && function_exists('imagecopyresampled')
            && function_exists('imagecreatefrompng') && function_exists('imagecreatefromjpeg') && function_exists('imagejpeg') && function_exists('imagepng'));
        if (! $gd) {
            $fail('Image uploads are not available on this server right now (the GD image extension is missing).');
        }

        // H-I1 ("image upload messy"): every refusal names the actual problem — a failed upload is
        // not a size problem, an oversize file is reported with its real size, a wrong format is
        // named, and dimensions are reported with the image's real pixel size. No raw PHP error or
        // bare field name ever reaches the uploader. (The wording lives in ImageUploads, shared
        // with the controllers so the same failure reads the same way from either side.)
        if (($message = ImageUploads::uploadErrorMessage($file, (int) $cfg['max_kb'])) !== null) {
            $fail($message);
        }
        $size = (int) $file->getSize();
        if ($size > $cfg['max_kb'] * 1024) {
            $fail('The image is '.ImageUploads::humanSize($size)." — it must be at most {$cfg['max_kb']} KB.");
        }
        $path = $file->getRealPath();
        $info = $path ? @getimagesize($path) : false;
        if (! $info) {
            $fail('The file is not a PNG, JPEG or WebP image.');
        }
        $format = ImageUploads::formatName($info[2]);
        if (! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            $fail("The file is a {$format} image — only PNG, JPEG and WebP are accepted.");
        }
        // Fail fast, naming the format, when this server cannot read WebP at all — before the
        // dimension checks blame the image's size instead.
        if ($info[2] === IMAGETYPE_WEBP && ! function_exists('imagecreatefromwebp')) {
            $fail('This server cannot read WebP images. Upload a PNG or JPEG instead.');
        }
        [$w, $h] = $info;
        if (min($w, $h) < $cfg['min_px'] || max($w, $h) > $cfg['max_px']) {
            $fail("The image is {$w}×{$h} pixels — each side must be between {$cfg['min_px']} and {$cfg['max_px']} pixels.");
        }
        if ($w * $h > $cfg['max_pixels']) {
            $fail('The image is '.$w.'×'.$h.' pixels ('.round($w * $h / 1_000_000, 1).' megapixels) — images must be at most '.($cfg['max_pixels'] / 1_000_000).' megapixels.');
        }
        $src = match ($info[2]) {
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
        };
        if (! $src) {
            $fail("The {$format} image could not be read — it may be damaged. Try a different file.");
        }

        // H-I1: the stored copy keeps the uploaded image's aspect ratio — it is scaled down
        // proportionally to store_max_width, never cover-cropped to a fixed shape. What the header
        // or page shows cropped is the renderer's fit (cover), applied the same way in the HTML
        // preview and the PDF, and the uploader is told so next to the upload control.
        $targetW = min($w, (int) $cfg['store_max_width']);
        $targetH = max(1, (int) round($h * $targetW / $w));
        $out = imagecreatetruecolor($targetW, $targetH);
        $png = $info[2] === IMAGETYPE_PNG;
        if ($png) {
            imagealphablending($out, false);
            imagesavealpha($out, true);
        } else {
            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        }
        imagecopyresampled($out, $src, 0, 0, 0, 0, $targetW, $targetH, $w, $h);
        // WebP when GD supports it (same quality 85 as the JPEG it replaces); PNG keeps
        // transparency, so it stays PNG. A GD without WebP falls back to JPEG.
        $webp = function_exists('imagewebp');
        ob_start();
        if ($png) {
            imagepng($out, null, 9);
        } elseif ($webp) {
            imagewebp($out, null, 85);
        } else {
            imagejpeg($out, null, 85);
        }
        $bytes = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($out);

        $name = $prefix.'/'.$event->id.'/'.Str::random(32).($png ? '.png' : ($webp ? '.webp' : '.jpg'));
        Storage::disk($cfg['disk'])->put($name, $bytes);

        return $name;
    }

    public function remove(Event $event): bool
    {
        if (! $event->ticket_banner_path) {
            return false;
        }
        self::deleteUnlessIssued(config('ticket_themes.banner.disk'), $event->ticket_banner_path);
        $event->forceFill(['ticket_banner_path' => null])->save();

        return true;
    }
}
