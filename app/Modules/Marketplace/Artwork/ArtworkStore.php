<?php

namespace App\Modules\Marketplace\Artwork;

use App\Modules\Events\Models\Event;
use App\Support\ImageUploads;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * OD-046: home page artwork.
 *
 * Per event (organizer for own events, admin for any event): header 1400x560, footer strip 1400x100,
 * promo poster 1600x1000, kept in events.artwork_{slot}_path.
 * For the site (admin only, /admin/homepage): the hero background, and the image each of the three
 * event slots falls back to; those paths are kept by HomepageContent.
 *
 * Modelled on the ticket BannerStore (OD-031), with the same file discipline: the client's filename and
 * MIME type are ignored; the bytes must be a real PNG, JPEG or WebP by their own header, within the size
 * limit (config homepage.artwork.max_kb) and the banner's pixel limits (config/ticket_themes.php); the
 * image is decoded and RE-ENCODED with GD (PNG stays PNG for transparency, the rest become WebP when
 * GD supports it, JPEG otherwise) and only that copy is kept, under a random name:
 *   event-artwork/{event-uuid}/{slot}/{random32}.png|jpg|webp
 *   site-artwork/{slot}/{random32}.png|jpg|webp
 *
 * Unlike the ticket banner this artwork is public: GET /artwork/{code}/{slot} serves it for published
 * events and GET /artwork/site/{slot} serves the site images. The recommended slot sizes are advice
 * only; any valid image is accepted (the uploader sees a size note).
 */
final class ArtworkStore
{
    /** Per-event slots. */
    public const SLOTS = ['header', 'footer', 'promo'];

    /** Site slots. */
    public const SITE_SLOTS = ['hero_background', 'header', 'footer', 'promo'];

    /** @param  bool|null  $gdAvailable  null = detect (tests pass false to simulate a host without GD) */
    public function __construct(private readonly ?bool $gdAvailable = null) {}

    public static function column(string $slot): string
    {
        if (! in_array($slot, self::SLOTS, true)) {
            throw new InvalidArgumentException('Unknown artwork slot.');
        }

        return 'artwork_'.$slot.'_path';
    }

    public static function disk(): string
    {
        return (string) config('homepage.artwork.disk', 'local');
    }

    /** True only for a path this store could have written for this event and slot. No traversal, no other files. */
    public static function isValidPath(Event $event, string $slot, ?string $path): bool
    {
        return $path !== null && in_array($slot, self::SLOTS, true)
            && preg_match('#^event-artwork/([0-9a-f-]{36})/(header|footer|promo)/[A-Za-z0-9]{32}\.(png|jpg|webp)$#', $path, $m) === 1
            && hash_equals((string) $event->id, $m[1]) && $m[2] === $slot;
    }

    /** True only for a path this store could have written for this site slot. */
    public static function isValidSitePath(string $slot, ?string $path): bool
    {
        return $path !== null && in_array($slot, self::SITE_SLOTS, true)
            && preg_match('#^site-artwork/(hero_background|header|footer|promo)/[A-Za-z0-9]{32}\.(png|jpg|webp)$#', $path, $m) === 1
            && $m[1] === $slot;
    }

    /** Stores an event's artwork for one slot and returns the stored path. The previous file is deleted. */
    public function store(Event $event, string $slot, UploadedFile $file): string
    {
        $column = self::column($slot);
        [$bytes, $ext] = $this->encode($file, (int) config("homepage.artwork.slots.{$slot}.store_max_width", 1600));
        $name = 'event-artwork/'.$event->id.'/'.$slot.'/'.Str::random(32).'.'.$ext;
        Storage::disk(self::disk())->put($name, $bytes);
        $old = $event->{$column};
        $event->forceFill([$column => $name])->save();
        if ($old && $old !== $name && self::isValidPath($event, $slot, $old)) {
            Storage::disk(self::disk())->delete($old);
        }

        return $name;
    }

    public function remove(Event $event, string $slot): bool
    {
        $column = self::column($slot);
        $old = $event->{$column};
        if (! $old) {
            return false;
        }
        if (self::isValidPath($event, $slot, $old)) {
            Storage::disk(self::disk())->delete($old);
        }
        $event->forceFill([$column => null])->save();

        return true;
    }

    /** Writes a site image and returns its path. The caller (HomepageContent) records it and deletes the old file. */
    public function storeSite(string $slot, UploadedFile $file): string
    {
        if (! in_array($slot, self::SITE_SLOTS, true)) {
            throw new InvalidArgumentException('Unknown site artwork slot.');
        }
        [$bytes, $ext] = $this->encode($file, (int) config("homepage.artwork.site_slots.{$slot}.store_max_width", 1920));
        $name = 'site-artwork/'.$slot.'/'.Str::random(32).'.'.$ext;
        Storage::disk(self::disk())->put($name, $bytes);

        return $name;
    }

    public function deleteSite(string $slot, ?string $path): void
    {
        if (self::isValidSitePath($slot, $path)) {
            Storage::disk(self::disk())->delete($path);
        }
    }

    /**
     * Validates the upload from its bytes and returns the re-encoded image.
     *
     * @return array{0: string, 1: string} [bytes, extension png|webp|jpg]
     */
    private function encode(UploadedFile $file, int $storeMaxWidth): array
    {
        $limits = (array) config('ticket_themes.banner');
        $maxKb = (int) config('homepage.artwork.max_kb', 2048);
        $fail = fn (string $m) => throw ValidationException::withMessages(['image' => $m]);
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
        if (($message = ImageUploads::uploadErrorMessage($file, $maxKb)) !== null) {
            $fail($message);
        }
        $size = (int) $file->getSize();
        if ($size > $maxKb * 1024) {
            $fail('The image is '.ImageUploads::humanSize($size)." — it must be at most {$maxKb} KB.");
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
        if (min($w, $h) < $limits['min_px'] || max($w, $h) > $limits['max_px']) {
            $fail("The image is {$w}×{$h} pixels — each side must be between {$limits['min_px']} and {$limits['max_px']} pixels.");
        }
        if ($w * $h > $limits['max_pixels']) {
            $fail('The image is '.$w.'×'.$h.' pixels ('.round($w * $h / 1_000_000, 1).' megapixels) — images must be at most '.($limits['max_pixels'] / 1_000_000).' megapixels.');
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
        // proportionally to the slot's store_max_width, never cover-cropped to a fixed shape.
        $targetW = min($w, max(1, $storeMaxWidth));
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

        return [$bytes, $png ? 'png' : ($webp ? 'webp' : 'jpg')];
    }

    /** Public URL of an event's artwork for a slot, versioned by the stored name (a new upload busts caches); null if none. */
    public static function url(string $code, string $slot, ?string $path): ?string
    {
        if (! $path || ! in_array($slot, self::SLOTS, true)) {
            return null;
        }

        return url('/artwork/'.$code.'/'.$slot).'?v='.substr(hash('sha256', $path), 0, 12);
    }

    /** Public URL of a site image; null when nothing is uploaded for the slot. */
    public static function siteUrl(string $slot, ?string $path): ?string
    {
        if (! self::isValidSitePath($slot, $path)) {
            return null;
        }

        return url('/artwork/site/'.$slot).'?v='.substr(hash('sha256', (string) $path), 0, 12);
    }

    /** The built-in image for a slot (shipped in public/), or null when the slot has none (hero background). */
    public static function builtInUrl(string $slot): ?string
    {
        $file = config('homepage.artwork.defaults.'.$slot);

        return is_string($file) && $file !== '' ? '/'.ltrim($file, '/') : null;
    }

    /** Recommended pixel size of a slot, for the uploader's size note. @return array{width: int, height: int} */
    public static function recommended(string $slot, bool $site = false): array
    {
        $cfg = (array) config('homepage.artwork.'.($site ? 'site_slots' : 'slots').'.'.$slot, []);

        return ['width' => (int) ($cfg['width'] ?? 0), 'height' => (int) ($cfg['height'] ?? 0)];
    }
}
