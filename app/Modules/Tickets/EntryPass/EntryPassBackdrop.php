<?php

namespace App\Modules\Tickets\EntryPass;

/**
 * Phase 6 (FINAL A4 SPEC, layers 1 + 2): the page backdrop of a ticket that has a full-page background.
 *
 * Tickabo's PdfDocument has no transparency (no ExtGState, PNGs without alpha), so the translucent parts of
 * the layered design are pre-flattened here with GD into ONE opaque RGB image that the renderer places over
 * the whole page:
 *   layer 1  the background artwork, covering the page (cover or contain, positioned);
 *   layer 2  the glass veil: the ticket area lightened toward white by the glass opacity (a 12% veil is
 *            exactly a 12%-white fill over the artwork — the same thing a PDF alpha fill would print);
 *   panels   the translucent info containers (grid, terms, footer strip) blended over that at 86–92%.
 * Text, lines, the QR and the header artwork are then drawn as vectors/images on top by the renderer.
 *
 * Coordinates are PDF points with the origin at the top-left (the renderer's system), mapped to pixels.
 * Deterministic: the same inputs give the same PNG bytes. Holds no credentials.
 */
final class EntryPassBackdrop
{
    /** Backdrop resolution: 150 DPI on A4 — sharp in print, a few hundred KB as PNG. */
    public const WIDTH_PX = 1240;

    public const HEIGHT_PX = 1754;

    private const PAGE_W = 595.28;

    private const PAGE_H = 841.89;

    /** @var \GdImage */
    private $img;

    private float $scale;

    private function __construct($img, float $pageWidth = self::PAGE_W)
    {
        $this->img = $img;
        $this->scale = imagesx($img) / $pageWidth;
    }

    public static function available(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagecreatetruecolor') && function_exists('imagepng');
    }

    /**
     * Layer 1: an uploaded background image flattened to an opaque RGB PNG at the page aspect. `cover` fills
     * the page and crops the overflow, keeping the part named by $position (center | top | bottom);
     * `contain` fits the whole image and fills the rest with $pageBg; `stretch` fills the page exactly,
     * distorting the aspect (the Layered Ticket demo's Stretch fit). $pageAspect is the page's
     * height/width (A4 and A3 share it; Legal is taller) — without it a Legal backdrop would be
     * flattened at the A4 aspect and stretched on the page. Null when GD is missing or the bytes
     * are not an image — the caller then renders the solid-colour page.
     */
    public static function flatten(string $bytes, string $fit = 'cover', string $position = 'center', string $pageBg = '#FFFFFF', ?float $pageAspect = null): ?string
    {
        if (! self::available()) {
            return null;
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        if ($w <= 0 || $h <= 0) {
            imagedestroy($src);

            return null;
        }
        $tw = self::WIDTH_PX;
        $th = $pageAspect !== null && $pageAspect > 0 ? (int) round($tw * $pageAspect) : self::HEIGHT_PX;
        $out = imagecreatetruecolor($tw, $th);
        [$r, $g, $b] = self::rgb($pageBg);
        imagefilledrectangle($out, 0, 0, $tw, $th, imagecolorallocate($out, $r, $g, $b));
        imagealphablending($out, true);
        if ($fit === 'stretch') {
            // Stretch: fill the page exactly, distorting the aspect (the demo's Stretch fit).
            imagecopyresampled($out, $src, 0, 0, 0, 0, $tw, $th, $w, $h);
        } elseif ($fit === 'contain') {
            $scale = min($tw / $w, $th / $h);
            $dw = (int) round($w * $scale);
            $dh = (int) round($h * $scale);
            $dx = (int) round(($tw - $dw) / 2);
            $dy = match ($position) {
                'top' => 0,
                'bottom' => $th - $dh,
                default => (int) round(($th - $dh) / 2),
            };
            imagecopyresampled($out, $src, $dx, $dy, 0, 0, $dw, $dh, $w, $h);
        } else {
            $scale = max($tw / $w, $th / $h);
            $cw = (int) round($tw / $scale);
            $ch = (int) round($th / $scale);
            $sx = (int) round(($w - $cw) / 2);
            $sy = match ($position) {
                'top' => 0,
                'bottom' => $h - $ch,
                default => (int) round(($h - $ch) / 2),
            };
            imagecopyresampled($out, $src, 0, 0, max(0, $sx), max(0, $sy), $tw, $th, $cw, $ch);
        }
        imagedestroy($src);

        return self::encode($out);
    }

    /** Opens a flattened layer-1 PNG for the veil and panels. Null if it cannot be read. $pageWidth is the
     *  page the backdrop was flattened for (A4 by default) — the veil/panel rectangles are mapped from
     *  PDF points to pixels at that width. */
    public static function open(string $png, float $pageWidth = self::PAGE_W): ?self
    {
        if (! self::available()) {
            return null;
        }
        $img = @imagecreatefromstring($png);
        if ($img === false) {
            return null;
        }
        if (! imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }
        imagealphablending($img, true);

        return new self($img, $pageWidth);
    }

    /**
     * Layer 2, the glass veil: every pixel in the rectangle moves toward white by $opacity percent
     * (0 = no veil, 100 = white). Exactly what a white fill at that alpha would print.
     */
    public function veil(float $x, float $y, float $w, float $h, int $opacity): void
    {
        $opacity = max(0, min(100, $opacity));
        if ($opacity === 0) {
            return;
        }
        $this->blend($x, $y, $w, $h, '#FFFFFF', $opacity);
    }

    /** A translucent info container: $hex blended over the rectangle at $opacity percent. */
    public function panel(float $x, float $y, float $w, float $h, string $hex, int $opacity): void
    {
        $this->blend($x, $y, $w, $h, $hex, max(0, min(100, $opacity)));
    }

    /**
     * Average relative luminance (0 black – 1 white) of the backdrop inside a rectangle, sampled on a
     * grid: the contrast guard reads it to pick white or black text for what is drawn there.
     */
    public function luminance(float $x, float $y, float $w, float $h): float
    {
        [$x0, $y0, $x1, $y1] = $this->px($x, $y, $w, $h);
        $sum = 0.0;
        $n = 0;
        $stepX = max(1, (int) (($x1 - $x0) / 24));
        $stepY = max(1, (int) (($y1 - $y0) / 12));
        for ($py = $y0; $py < $y1; $py += $stepY) {
            for ($px = $x0; $px < $x1; $px += $stepX) {
                $c = imagecolorat($this->img, $px, $py);
                $sum += self::relLum(($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF);
                $n++;
            }
        }

        return $n > 0 ? $sum / $n : 1.0;
    }

    /** The finished backdrop: opaque 8-bit RGB, non-interlaced (what PdfDocument embeds). */
    public function png(): string
    {
        return self::encode($this->img, false);
    }

    public function __destruct()
    {
        if ($this->img) {
            imagedestroy($this->img);
        }
    }

    private function blend(float $x, float $y, float $w, float $h, string $hex, int $opacity): void
    {
        if ($opacity <= 0) {
            return;
        }
        [$x0, $y0, $x1, $y1] = $this->px($x, $y, $w, $h);
        [$r, $g, $b] = self::rgb($hex);
        // GD alpha: 0 = opaque, 127 = transparent.
        $alpha = (int) round(127 * (1 - $opacity / 100));
        $colour = imagecolorallocatealpha($this->img, $r, $g, $b, $alpha);
        imagefilledrectangle($this->img, $x0, $y0, $x1 - 1, $y1 - 1, $colour);
    }

    /** @return array{0:int,1:int,2:int,3:int} pixel box, clamped to the image */
    private function px(float $x, float $y, float $w, float $h): array
    {
        $W = imagesx($this->img);
        $H = imagesy($this->img);
        $x0 = max(0, min($W, (int) round($x * $this->scale)));
        $y0 = max(0, min($H, (int) round($y * $this->scale)));
        $x1 = max($x0, min($W, (int) round(($x + $w) * $this->scale)));
        $y1 = max($y0, min($H, (int) round(($y + $h) * $this->scale)));

        return [$x0, $y0, $x1, $y1];
    }

    private static function encode($img, bool $destroy = true): string
    {
        imagesavealpha($img, false);
        imageinterlace($img, false);
        ob_start();
        imagepng($img, null, 6);
        $png = (string) ob_get_clean();
        if ($destroy) {
            imagedestroy($img);
        }

        return $png;
    }

    /** @return array{0:int,1:int,2:int} */
    private static function rgb(string $hex): array
    {
        if (! preg_match('/^#([0-9A-Fa-f]{2})([0-9A-Fa-f]{2})([0-9A-Fa-f]{2})$/', $hex, $m)) {
            return [255, 255, 255];
        }

        return [hexdec($m[1]), hexdec($m[2]), hexdec($m[3])];
    }

    private static function relLum(int $r, int $g, int $b): float
    {
        $lin = fn (int $v) => ($c = $v / 255) <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;

        return 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
    }
}
