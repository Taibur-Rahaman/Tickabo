<?php

namespace App\Modules\Tickets\Render;

use App\Support\Pdf\FontBook;

/**
 * Brief I: one ticket page as a finished drawing — an ordered list of shapes, images and text lines with
 * every position, size, colour and line break already decided.
 *
 * This is the whole point of the single renderer: TicketPageComposer (the ONE template) produces a
 * TicketPage, and the two painters only repeat it — TicketPagePdf into the PDF the customer downloads,
 * TicketPageSvg into the page the Studio preview and the on-screen ticket show. Neither painter measures,
 * wraps, hides, adds or chooses anything, so the two outputs cannot drift apart: a difference between them
 * would have to be a difference in this list, and there is only one list.
 *
 * Units are design points with the origin at the top-left, y down. The design space is always 595.28 wide
 * (the A4 width); `scale` maps it onto the real paper (1 for A4, about 1.414 for A3, about 1.029 for
 * Legal), so A3 is the A4 ticket enlarged and Legal is the same width with a taller page.
 *
 * Holds QR images, which encode raw credentials: in memory only, never serialized, cached or logged.
 */
final class TicketPage
{
    /** Bézier handle length for a quarter circle of radius 1. */
    private const KAPPA = 0.5522847498;

    /** @var list<array<string, mixed>> */
    private array $ops = [];

    public function __construct(
        public readonly float $width,
        public readonly float $height,
        public readonly float $scale = 1.0,
        public readonly string $paper = 'A4',
    ) {}

    /**
     * A rectangle, optionally rounded. Style keys (all optional): fill (#RRGGBB), gradient
     * (['x1','y1','x2','y2','from','to']), opacity (fill, 0-1), stroke (#RRGGBB), strokeWidth,
     * strokeOpacity, radius (one number or [top-left, top-right, bottom-right, bottom-left]), dash
     * ([on, off]), part (a name for what this is — tests and readers only).
     */
    public function rect(float $x, float $y, float $w, float $h, array $style = []): void
    {
        $this->ops[] = ['op' => 'path', 'segments' => self::roundedRect($x, $y, $w, $h, $style['radius'] ?? 0.0)] + self::paint($style);
    }

    /** A free path (segments as in PdfDocument::path), with the same style keys as rect(). */
    public function path(array $segments, array $style = []): void
    {
        $this->ops[] = ['op' => 'path', 'segments' => $segments] + self::paint($style);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $stroke, float $width = 0.75, ?array $dash = null, ?string $part = null): void
    {
        $this->ops[] = ['op' => 'path', 'segments' => [['M', $x1, $y1], ['L', $x2, $y2]]]
            + self::paint(['stroke' => $stroke, 'strokeWidth' => $width, 'dash' => $dash, 'part' => $part]);
    }

    /**
     * An opaque PNG placed at ($x, $y), $w x $h. $clip is a path it is visible inside (rounded corners, a
     * cover-crop); $shared stores identical bytes once per PDF (the page background of a 10-ticket order).
     * $role: 'qr' | 'header' | 'background'.
     */
    public function image(string $png, float $x, float $y, float $w, float $h, string $role, ?array $clip = null, bool $shared = false): void
    {
        $this->ops[] = ['op' => 'image', 'png' => $png, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'role' => $role, 'clip' => $clip, 'shared' => $shared];
    }

    /**
     * One line of text starting at ($x, $y) on the baseline, and its width. Style keys (optional): spacing
     * (letter-spacing), rotate (degrees clockwise around the start; 90 reads top to bottom), opacity,
     * part (what this line is: 'title', 'grid.label', … — tests and readers only).
     */
    public function text(string $text, float $x, float $y, string $face, float $size, string $colour, array $style = []): float
    {
        $spacing = (float) ($style['spacing'] ?? 0.0);
        $width = FontBook::width($text, $face, $size, $spacing);
        if ($text === '') {
            return 0.0;
        }
        $this->ops[] = ['op' => 'text', 'text' => $text, 'x' => $x, 'y' => $y, 'face' => $face, 'size' => $size, 'colour' => $colour,
            'spacing' => $spacing, 'rotate' => (float) ($style['rotate'] ?? 0.0), 'opacity' => (float) ($style['opacity'] ?? 1.0),
            'width' => $width, 'part' => $style['part'] ?? null];

        return $width;
    }

    /** The same line centred on $cx. */
    public function textCentred(string $text, float $cx, float $y, string $face, float $size, string $colour, array $style = []): float
    {
        return $this->text($text, $cx - FontBook::width($text, $face, $size, (float) ($style['spacing'] ?? 0.0)) / 2, $y, $face, $size, $colour, $style);
    }

    /** @return list<array<string, mixed>> the drawing, in painting order */
    public function ops(): array
    {
        return $this->ops;
    }

    /**
     * Every text line on the page as [part => ..., text => ...], in painting order: what the page SAYS,
     * without how it looks. The PDF and the SVG of one page have, by construction, the same list.
     *
     * @return list<array{part: ?string, text: string}>
     */
    public function lines(): array
    {
        $lines = [];
        foreach ($this->ops as $op) {
            if ($op['op'] === 'text') {
                $lines[] = ['part' => $op['part'], 'text' => $op['text']];
            }
        }

        return $lines;
    }

    /** The texts of every line whose part is $part (or starts with "$part."), in painting order. @return list<string> */
    public function textsOf(string $part): array
    {
        $out = [];
        foreach ($this->lines() as $line) {
            if ($line['part'] === $part || ($line['part'] !== null && str_starts_with($line['part'], $part.'.'))) {
                $out[] = $line['text'];
            }
        }

        return $out;
    }

    /**
     * A fingerprint of the drawing: every operation with its numbers rounded to 1/100 point and its images
     * as hashes. Two pages with the same fingerprint draw the same thing. Carries no credential (a QR is in
     * it only as a hash of its PNG).
     */
    public function fingerprint(): string
    {
        $norm = function (mixed $v) use (&$norm) {
            if (is_float($v)) {
                return round($v, 2);
            }
            if (is_array($v)) {
                return array_map($norm, $v);
            }

            return $v;
        };
        $ops = [];
        foreach ($this->ops as $op) {
            if ($op['op'] === 'image') {
                $op['png'] = sha1($op['png']);
            }
            $ops[] = $norm($op);
        }

        return sha1((string) json_encode([$this->paper, round($this->width, 2), round($this->height, 2), $ops]));
    }

    /**
     * Path segments of a rectangle with rounded corners. $radius: one number, or
     * [top-left, top-right, bottom-right, bottom-left]. A radius is never larger than half the shorter side.
     *
     * @return list<array<int, string|float>>
     */
    public static function roundedRect(float $x, float $y, float $w, float $h, float|array $radius = 0.0): array
    {
        $r = is_array($radius) ? array_values($radius) + [0.0, 0.0, 0.0, 0.0] : [$radius, $radius, $radius, $radius];
        $max = max(0.0, min($w, $h) / 2);
        [$tl, $tr, $br, $bl] = array_map(fn ($v) => max(0.0, min((float) $v, $max)), array_slice($r, 0, 4));
        $k = self::KAPPA;
        $s = [['M', $x + $tl, $y], ['L', $x + $w - $tr, $y]];
        if ($tr > 0) {
            $s[] = ['C', $x + $w - $tr + $tr * $k, $y, $x + $w, $y + $tr - $tr * $k, $x + $w, $y + $tr];
        }
        $s[] = ['L', $x + $w, $y + $h - $br];
        if ($br > 0) {
            $s[] = ['C', $x + $w, $y + $h - $br + $br * $k, $x + $w - $br + $br * $k, $y + $h, $x + $w - $br, $y + $h];
        }
        $s[] = ['L', $x + $bl, $y + $h];
        if ($bl > 0) {
            $s[] = ['C', $x + $bl - $bl * $k, $y + $h, $x, $y + $h - $bl + $bl * $k, $x, $y + $h - $bl];
        }
        $s[] = ['L', $x, $y + $tl];
        if ($tl > 0) {
            $s[] = ['C', $x, $y + $tl - $tl * $k, $x + $tl - $tl * $k, $y, $x + $tl, $y];
        }
        $s[] = ['Z'];

        return $s;
    }

    /** @return array<string, mixed> the paint part of a path operation, defaults filled in */
    private static function paint(array $style): array
    {
        return [
            'fill' => $style['fill'] ?? null,
            'gradient' => $style['gradient'] ?? null,
            'opacity' => (float) ($style['opacity'] ?? 1.0),
            'stroke' => $style['stroke'] ?? null,
            'strokeWidth' => (float) ($style['strokeWidth'] ?? 0.75),
            'strokeOpacity' => (float) ($style['strokeOpacity'] ?? 1.0),
            'dash' => $style['dash'] ?? null,
            'part' => $style['part'] ?? null,
        ];
    }
}
