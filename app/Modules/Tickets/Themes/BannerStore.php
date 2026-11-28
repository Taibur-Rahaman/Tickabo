<?php

namespace App\Modules\Tickets\Themes;

use App\Modules\Events\Models\Event;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * OD-031: the custom theme's banner/logo image. The client's filename and MIME type are ignored: the
 * file must be a real PNG, JPEG or WebP by its own header, within size and pixel limits, and it is
 * decoded and RE-ENCODED with GD (PNG stays PNG for transparency, the rest become JPEG). Only the
 * re-encoded copy is stored, under a random name on a private disk, so metadata, scripts or polyglot
 * payloads never survive. Images are embedded into the rendered ticket, never served from a URL.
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
     * ['background_path'] (same JSON column as the other theme options, no migration) so a
     * per-category design can override it; other stored keys survive. Admin + Moderator only —
     * the organizer route does not exist (see AdminTicketThemeController::uploadBackground).
     */
    public function storeBackground(Event $event, UploadedFile $file): string
    {
        $old = TicketThemes::backgroundPath(is_array($event->ticket_theme_colors) ? $event->ticket_theme_colors : null);
        $name = $this->storeImage($event, $file, 'background', 'ticket-backgrounds');
        $colors = is_array($event->ticket_theme_colors) ? $event->ticket_theme_colors : [];
        $colors['background_path'] = $name;
        $event->forceFill(['ticket_theme_colors' => $colors])->save();
        if ($old && $old !== $name) {
            Storage::disk(config('ticket_themes.background.disk'))->delete($old);
        }

        return $name;
    }

    public function removeBackground(Event $event): bool
    {
        $colors = is_array($event->ticket_theme_colors) ? $event->ticket_theme_colors : [];
        $path = $colors['background_path'] ?? null;
        if (! is_string($path) || ! TicketThemes::isBackgroundPath($path)) {
            return false;
        }
        Storage::disk(config('ticket_themes.background.disk'))->delete($path);
        unset($colors['background_path']);
        $event->forceFill(['ticket_theme_colors' => $colors === [] ? null : $colors])->save();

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
        if (! $path || ! preg_match('#^'.preg_quote($prefix, '#').'/[0-9a-f-]{36}/[A-Za-z0-9]{32}\.(png|jpg)$#', $path)) {
            return null;
        }
        $disk = Storage::disk(config('ticket_themes.banner.disk'));
        if (! $disk->exists($path)) {
            return null;
        }

        return 'data:image/'.(str_ends_with($path, '.png') ? 'png' : 'jpeg').';base64,'.base64_encode((string) $disk->get($path));
    }

    public function store(Event $event, UploadedFile $file): string
    {
        $name = $this->storeImage($event, $file, 'banner', 'ticket-banners');
        $old = $event->ticket_banner_path;
        $event->forceFill(['ticket_banner_path' => $name])->save();
        if ($old && $old !== $name) {
            Storage::disk(config('ticket_themes.banner.disk'))->delete($old);
        }

        return $name;
    }

    /** Shared GD validate + re-encode + store; returns the stored path (does not touch the model). */
    private function storeImage(Event $event, UploadedFile $file, string $cfgKey, string $prefix): string
    {
        $cfg = (array) config('ticket_themes.'.$cfgKey);
        $fail = fn (string $m) => throw ValidationException::withMessages(['banner' => $m]);
        // Re-encoding needs GD. Without it, refuse cleanly (422) instead of failing with a PHP error (500).
        $gd = $this->gdAvailable ?? (function_exists('imagecreatetruecolor') && function_exists('imagecopyresampled')
            && function_exists('imagecreatefrompng') && function_exists('imagecreatefromjpeg') && function_exists('imagejpeg') && function_exists('imagepng'));
        if (! $gd) {
            $fail('Image uploads are not available on this server right now (the GD image extension is missing).');
        }

        if (! $file->isValid() || $file->getSize() > $cfg['max_kb'] * 1024) {
            $fail("The image must be at most {$cfg['max_kb']} KB.");
        }
        $path = $file->getRealPath();
        $info = $path ? @getimagesize($path) : false;
        if (! $info || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            $fail('The image must be a PNG, JPEG or WebP file.');
        }
        [$w, $h] = $info;
        if (min($w, $h) < $cfg['min_px'] || max($w, $h) > $cfg['max_px'] || $w * $h > $cfg['max_pixels']) {
            $fail("The image must be between {$cfg['min_px']} and {$cfg['max_px']} pixels on each side.");
        }
        if ($info[2] === IMAGETYPE_WEBP && ! function_exists('imagecreatefromwebp')) {
            $fail('This server cannot read WebP images. Upload a PNG or JPEG instead.');
        }
        $src = match ($info[2]) {
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
        };
        if (! $src) {
            $fail('The image could not be read.');
        }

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
        ob_start();
        $png ? imagepng($out, null, 9) : imagejpeg($out, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($out);

        $name = $prefix.'/'.$event->id.'/'.Str::random(32).($png ? '.png' : '.jpg');
        Storage::disk($cfg['disk'])->put($name, $bytes);

        return $name;
    }

    public function remove(Event $event): bool
    {
        if (! $event->ticket_banner_path) {
            return false;
        }
        Storage::disk(config('ticket_themes.banner.disk'))->delete($event->ticket_banner_path);
        $event->forceFill(['ticket_banner_path' => null])->save();

        return true;
    }
}
