<?php

namespace App\Support\Pdf;

use InvalidArgumentException;

/**
 * Minimal PDF 1.4 writer: pages, text (Helvetica, plus embedded Hind Siliguri for Bengali), lines, rectangles
 * and PNG images. Brief I adds what the single ticket renderer draws with: paths (rounded shapes), true
 * transparency, two-colour gradients, clipped images and text in the embedded FontBook faces (see path(),
 * pngClipped() and glyphs() below).
 *
 * Task 19. Tickabo needs one kind of PDF (the entry pass: a few lines of text and one QR image per page), so,
 * like App\Support\Qr, this is a small in-house class instead of a composer package. It needs only ext-zlib
 * (already required by QrPng) and works on any shared host: no GD/Imagick, no fonts on disk, no headless
 * browser, no shelling out.
 *
 * - Coordinates are in points (1/72 inch) with the origin at the TOP-left of the page; y grows downwards.
 *   Text y is the baseline.
 * - text() / textUp() use the PDF standard fonts (Helvetica, Helvetica-Bold) with WinAnsi encoding. Input is
 *   UTF-8. (Brief I: the ticket draws none of its text this way any more; glyphs() sets it in the embedded
 *   FontBook faces, and a page that uses no Helvetica does not name it.)
 * - Bengali text (Phase 4) is drawn with Hind Siliguri Regular / Bold, shaped by BengaliShaper (conjuncts,
 *   vowel signs, reph, mark placement) and embedded as a subset holding only the glyphs the document uses.
 *   The fonts ship inside the repo (Fonts\HindSiliguri*), so nothing has to be installed on the server. A
 *   line may mix both: each stretch of Bengali goes to Hind Siliguri, everything else stays on Helvetica.
 *   Text without Bengali produces exactly the bytes it produced before Phase 4.
 * - Any other character outside Windows-1252 cannot be drawn and becomes '?'.
 * - PNG images (8-bit greyscale or RGB, no alpha, not interlaced) are embedded without decoding: the PNG's
 *   zlib data goes straight into the PDF with the PNG predictor, so the image is byte-for-byte the PNG's.
 * - Output is deterministic (no timestamps, no random ids): the same calls produce the same bytes.
 */
final class PdfDocument
{
    public const A4_WIDTH = 595.28;
    public const A4_HEIGHT = 841.89;

    /**
     * Brief H, H-B1 (gap G3): the paper sizes an issued ticket PDF can be printed at, in points
     * (mm × 72 / 25.4). The ticket Studio already lets an admin pick A4 / Legal / A3, but the
     * PDF was fixed A4 — the chosen size never reached it. A4 is the default; an unknown size
     * falls back to A4, never breaks a ticket.
     */
    public const PAGE_SIZES = [
        'A4' => [595.28, 841.89],
        'Legal' => [612.28, 1009.13],
        'A3' => [841.89, 1190.55],
    ];

    /** @return array{0: float, 1: float} [width, height] in points for a paper size. */
    public static function sizeFor(string $size): array
    {
        return self::PAGE_SIZES[$size] ?? self::PAGE_SIZES['A4'];
    }

    /** Helvetica and Helvetica-Bold advance widths (1/1000 em) for characters 32-126, from the Adobe AFM files. */
    private const WIDTHS = [
        false => [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584],
        true => [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584],
    ];

    /**
     * Phase 4: the embedded fonts for Bengali text, by weight: PDF resource name, PostScript name, class holding
     * the packed font, stem width for the font descriptor.
     */
    private const UNICODE_FONTS = [
        false => ['F3', 'HindSiliguri-Regular', Fonts\HindSiliguriRegular::class, 80],
        true => ['F4', 'HindSiliguri-Bold', Fonts\HindSiliguriBold::class, 140],
    ];

    /** Unicode code points that Windows-1252 places in 0x80-0x9F. */
    private const CP1252_EXTRA = [
        0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84, 0x2026 => 0x85, 0x2020 => 0x86, 0x2021 => 0x87,
        0x02C6 => 0x88, 0x2030 => 0x89, 0x0160 => 0x8A, 0x2039 => 0x8B, 0x0152 => 0x8C, 0x017D => 0x8E, 0x2018 => 0x91,
        0x2019 => 0x92, 0x201C => 0x93, 0x201D => 0x94, 0x2022 => 0x95, 0x2013 => 0x96, 0x2014 => 0x97, 0x02DC => 0x98,
        0x2122 => 0x99, 0x0161 => 0x9A, 0x203A => 0x9B, 0x0153 => 0x9C, 0x017E => 0x9E, 0x0178 => 0x9F,
    ];

    /** @var list<array{content: string, images: array<string,int>}> */
    private array $pages = [];

    /** @var list<array{width: int, height: int, colors: int, data: string}> */
    private array $images = [];

    /** @var array<string, int> sha1 of PNG bytes => image index, for pngShared() only */
    private array $shared = [];

    /** @var array<string, array<int, true>> Brief I: FontBook face => the glyphs drawn with glyphs() */
    private array $faces = [];

    /** @var array<string, string> Brief I: "fill stroke" opacity => graphics-state resource name */
    private array $alphas = [];

    /** @var list<array{x1: float, y1: float, x2: float, y2: float, from: string, to: string}> Brief I: gradients */
    private array $shadings = [];

    /**
     * Brief I: whether text() / textUp() drew anything, i.e. whether the standard Helvetica pair (F1 / F2,
     * which a PDF may name without embedding) is used at all. A ticket is drawn entirely in embedded faces,
     * so its pages do not list Helvetica: every font the file names is in the file.
     */
    private bool $standard = false;

    /**
     * Phase 4: loaded the first time Bengali text is measured or drawn, keyed by (int) bold. 'used' collects
     * the glyphs that were actually drawn, which are the only ones embedded.
     *
     * @var array<int, array{font: OpenTypeFont, shaper: BengaliShaper, used: array<int, true>}>
     */
    private array $unicode = [];

    public function __construct(
        private readonly float $width = self::A4_WIDTH,
        private readonly float $height = self::A4_HEIGHT,
        private readonly string $title = '',
    ) {}

    public function addPage(): void
    {
        $this->pages[] = ['content' => '', 'images' => []];
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    /** Draws one line of text. $grey: 0 = black, 1 = white. $hex replaces the grey with an RGB colour. */
    public function text(float $x, float $y, string $text, float $size = 11, bool $bold = false, float $grey = 0, ?string $hex = null): void
    {
        $font = $bold ? 'F2' : 'F1';
        $this->standard = true;
        $runs = $this->runs($text, $bold);
        foreach ($runs as [$bengali, $run]) {
            if ($bengali) {
                $x += $this->drawShaped($x, $y, $run, $size, $bold, $grey, $hex);

                continue;
            }
            $this->draw(sprintf("BT %s /%s %s Tf %s %s Td (%s) Tj ET\n",
                self::colour($grey, $hex), $font, self::n($size), self::n($x), self::n($this->height - $y), self::escape(self::winAnsi($run))));
            if (count($runs) > 1) {
                $x += $this->latinWidth($run, $size, $bold);
            }
        }
    }

    /** Parses #RRGGBB into 0–1 RGB components. */
    public static function rgb(string $hex): array
    {
        if (! preg_match('/^#([0-9A-Fa-f]{2})([0-9A-Fa-f]{2})([0-9A-Fa-f]{2})$/', $hex, $m)) {
            throw new InvalidArgumentException("Not a #RRGGBB colour: {$hex}");
        }

        return [hexdec($m[1]) / 255, hexdec($m[2]) / 255, hexdec($m[3]) / 255];
    }

    /** The non-stroking colour operator: a grey, or an RGB hex when one is given. */
    private static function colour(float $grey, ?string $hex): string
    {
        if ($hex === null) {
            return self::n($grey).' g';
        }
        [$r, $g, $b] = self::rgb($hex);

        return self::n($r).' '.self::n($g).' '.self::n($b).' rg';
    }

    /** Text width in points, for centring and wrapping. */
    public function textWidth(string $text, float $size = 11, bool $bold = false): float
    {
        $runs = $this->runs($text, $bold);
        if (count($runs) === 1 && ! $runs[0][0]) {
            return $this->latinWidth($text, $size, $bold);
        }
        $width = 0.0;
        foreach ($runs as [$bengali, $run]) {
            $width += $bengali ? $this->shapedWidth($run, $size, $bold) : $this->latinWidth($run, $size, $bold);
        }

        return $width;
    }

    /**
     * The first $length characters of $text, or fewer when that would cut through a Bengali syllable: a
     * conjunct is never split and a vowel sign never loses its consonant. Other text is cut exactly at $length.
     */
    public static function head(string $text, int $length): string
    {
        return mb_substr($text, 0, self::safeCut($text, $length));
    }

    /**
     * Splits text into lines no wider than $maxWidth, breaking at spaces (a single over-long word is cut).
     *
     * @return list<string>
     */
    public function wrap(string $text, float $maxWidth, float $size = 11, bool $bold = false): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;
                if ($this->textWidth($candidate, $size, $bold) <= $maxWidth) {
                    $line = $candidate;

                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                while ($this->textWidth($word, $size, $bold) > $maxWidth && mb_strlen($word) > 1) {
                    $cut = mb_strlen($word) - 1;
                    while ($cut > 1 && $this->textWidth(mb_substr($word, 0, $cut), $size, $bold) > $maxWidth) {
                        $cut--;
                    }
                    $cut = self::safeCut($word, $cut);
                    $lines[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $line = $word;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $lineWidth = 0.75, float $grey = 0, ?string $hex = null): void
    {
        $this->draw(sprintf("%s %s w %s %s m %s %s l S\n", self::strokeColour($grey, $hex), self::n($lineWidth),
            self::n($x1), self::n($this->height - $y1), self::n($x2), self::n($this->height - $y2)));
    }

    /** Dashed line (a ticket-stub perforation); same arguments as line(). */
    public function dashedLine(float $x1, float $y1, float $x2, float $y2, float $lineWidth = 0.75, float $grey = 0, ?string $hex = null): void
    {
        $this->draw(sprintf("[4 3] 0 d %s %s w %s %s m %s %s l S [] 0 d\n", self::strokeColour($grey, $hex), self::n($lineWidth),
            self::n($x1), self::n($this->height - $y1), self::n($x2), self::n($this->height - $y2)));
    }

    /** The stroking colour operator: a grey, or an RGB hex when one is given. */
    private static function strokeColour(float $grey, ?string $hex): string
    {
        if ($hex === null) {
            return self::n($grey).' G';
        }
        [$r, $g, $b] = self::rgb($hex);

        return self::n($r).' '.self::n($g).' '.self::n($b).' RG';
    }

    /**
     * One line of Latin text reading bottom-to-top, starting at ($x, $y) (the bottom end of the text).
     * Latin only: the stub's vertical labels (ADMIT ONE) are ASCII.
     */
    public function textUp(float $x, float $y, string $text, float $size = 11, bool $bold = false, float $grey = 0, ?string $hex = null): void
    {
        $font = $bold ? 'F2' : 'F1';
        $this->standard = true;
        $this->draw(sprintf("BT %s /%s %s Tf 0 1 -1 0 %s %s Tm (%s) Tj ET\n",
            self::colour($grey, $hex), $font, self::n($size), self::n($x), self::n($this->height - $y), self::escape(self::winAnsi($text))));
    }

    /** Outlined rectangle; (x, y) is the top-left corner. */
    public function rect(float $x, float $y, float $w, float $h, float $lineWidth = 0.75, float $grey = 0, ?string $hex = null): void
    {
        $this->draw(sprintf("%s %s w %s %s %s %s re S\n", self::strokeColour($grey, $hex), self::n($lineWidth),
            self::n($x), self::n($this->height - $y - $h), self::n($w), self::n($h)));
    }

    /** Filled rectangle in an RGB hex colour; (x, y) is the top-left corner. */
    public function fillRect(float $x, float $y, float $w, float $h, string $hex): void
    {
        [$r, $g, $b] = self::rgb($hex);
        $this->draw(sprintf("%s %s %s rg %s %s %s %s re f\n", self::n($r), self::n($g), self::n($b),
            self::n($x), self::n($this->height - $y - $h), self::n($w), self::n($h)));
    }

    /** Places a PNG (bytes) with its top-left corner at (x, y), scaled to $w x $h points. */
    public function png(string $png, float $x, float $y, float $w, float $h): void
    {
        $this->images[] = self::parsePng($png);
        $name = 'Im'.count($this->images);
        $this->pages[$this->currentPage()]['images'][$name] = count($this->images) - 1;
        $this->draw(sprintf("q %s 0 0 %s %s %s cm /%s Do Q\n", self::n($w), self::n($h), self::n($x), self::n($this->height - $y - $h), $name));
    }

    /**
     * Phase 6: like png(), but an image with exactly the same bytes as one already placed is stored once
     * and referenced again — a full-page background repeated on every page of a 10-ticket order stays one
     * image object, not ten. Opt-in, so documents that never call this keep exactly the bytes they had.
     */
    public function pngShared(string $png, float $x, float $y, float $w, float $h): void
    {
        $key = sha1($png);
        if (! isset($this->shared[$key])) {
            $this->images[] = self::parsePng($png);
            $this->shared[$key] = count($this->images) - 1;
        }
        $index = $this->shared[$key];
        $name = 'Im'.($index + 1);
        $this->pages[$this->currentPage()]['images'][$name] = $index;
        $this->draw(sprintf("q %s 0 0 %s %s %s cm /%s Do Q\n", self::n($w), self::n($h), self::n($x), self::n($this->height - $y - $h), $name));
    }

    // ------------------------------------------------------------------------------------------------
    // Brief I: what the single ticket renderer needs beyond straight lines and Helvetica — rounded shapes,
    // translucent fills, two-colour gradients, images clipped to a shape, and text drawn glyph by glyph in
    // a FontBook face. All additive: a document that calls none of these keeps exactly the bytes it had.
    // A path is a list of segments in page coordinates (points, origin top-left, y down):
    //   ['M', x, y]  ['L', x, y]  ['C', x1, y1, x2, y2, x, y]  ['Z']
    // ------------------------------------------------------------------------------------------------

    /**
     * Fills and/or strokes a path. $fill / $stroke are #RRGGBB or null; opacities are 0-1 (true PDF
     * transparency, so what is underneath shows through); $dash is [on, off] in points; $gradient replaces
     * the fill with a two-colour axial gradient ['x1', 'y1', 'x2', 'y2', 'from', 'to'] in page coordinates.
     *
     * @param  list<array<int, string|float|int>>  $segments
     * @param  array{x1: float, y1: float, x2: float, y2: float, from: string, to: string}|null  $gradient
     * @param  array{0: float, 1: float}|null  $dash
     */
    public function path(array $segments, ?string $fill = null, ?string $stroke = null, float $lineWidth = 0.75, float $fillOpacity = 1.0, float $strokeOpacity = 1.0, ?array $dash = null, ?array $gradient = null): void
    {
        $shape = $this->pathOps($segments);
        if ($shape === '') {
            return;
        }
        if ($gradient !== null) {
            $this->shadings[] = $gradient;
            $name = 'Sh'.count($this->shadings);
            $this->pages[$this->currentPage()]['shadings'][$name] = count($this->shadings) - 1;
            $this->draw('q '.$this->alpha($fillOpacity, 1.0).$shape.'W n /'.$name." sh Q\n");
        } elseif ($fill !== null) {
            $ops = self::exact($fill, 'rg').' '.$shape.'f';
            $this->draw($fillOpacity < 1.0 ? 'q '.$this->alpha($fillOpacity, 1.0).$ops." Q\n" : $ops."\n");
        }
        if ($stroke !== null && $lineWidth > 0) {
            $ops = self::exact($stroke, 'RG').' '.self::n($lineWidth).' w '
                .($dash !== null ? '['.self::n($dash[0]).' '.self::n($dash[1]).'] 0 d ' : '').$shape.'S'.($dash !== null ? ' [] 0 d' : '');
            $this->draw($strokeOpacity < 1.0 ? 'q '.$this->alpha(1.0, $strokeOpacity).$ops." Q\n" : $ops."\n");
        }
    }

    /**
     * Places a PNG like png() / pngShared(), visible only inside $clip (a path): a header artwork with
     * rounded corners, or one that covers its slot and is cropped by it. Null $clip places it whole.
     *
     * @param  list<array<int, string|float|int>>|null  $clip
     */
    public function pngClipped(string $png, float $x, float $y, float $w, float $h, ?array $clip = null, bool $shared = false): void
    {
        $key = sha1($png);
        if ($shared && isset($this->shared[$key])) {
            $index = $this->shared[$key];
        } else {
            $this->images[] = self::parsePng($png);
            $index = count($this->images) - 1;
            if ($shared) {
                $this->shared[$key] = $index;
            }
        }
        $name = 'Im'.($index + 1);
        $this->pages[$this->currentPage()]['images'][$name] = $index;
        $place = sprintf('q %s 0 0 %s %s %s cm /%s Do Q', self::n($w), self::n($h), self::n($x), self::n($this->height - $y - $h), $name);
        $shape = $clip === null ? '' : $this->pathOps($clip);
        $this->draw($shape === '' ? $place."\n" : 'q '.$shape.'W n '.$place." Q\n");
    }

    /**
     * Draws one run of glyphs of a FontBook face, starting at ($x, $y) on the baseline, and returns how far
     * the pen moved, in points. $glyphs is FontBook::shape()'s list ([glyph id, advance, x offset, y offset]
     * in font units); $text is what the run says, kept as /ActualText so copying and searching the PDF give
     * the real characters. $spacing (letter-spacing) is put BEFORE every advancing glyph except the first,
     * so a mark never drifts away from its letter; $leadingGap puts it before the first one too (a run that
     * continues a line). $rotate turns the run clockwise around its start, in degrees (90 = reading top to
     * bottom). Only the glyphs a document draws are embedded.
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: int}>  $glyphs
     */
    public function glyphs(string $face, array $glyphs, string $text, float $x, float $y, float $size, string $hex, float $spacing = 0.0, bool $leadingGap = false, float $rotate = 0.0, float $opacity = 1.0): float
    {
        $font = FontBook::font($face);
        $resource = FontBook::definition($face)[1];
        $scale = 1000 / $font->unitsPerEm;
        $gap = $spacing === 0.0 ? null : self::n(-$spacing / $size * 1000);
        $show = fn (array $items): string => $items === [] ? '' : '['.str_replace('> <', '', implode(' ', $items)).'] TJ ';
        $ops = '';
        $items = [];
        $rise = 0;
        $units = 0;
        $gaps = 0;
        $advanced = $leadingGap;
        foreach ($glyphs as [$glyph, $advance, $dx, $dy]) {
            $this->faces[$face][$glyph] = true;
            if ($dy !== $rise) {
                $ops .= $show($items).self::n($dy * $size / $font->unitsPerEm).' Ts ';
                $items = [];
                $rise = $dy;
            }
            if ($advance > 0) {
                if ($gap !== null && $advanced) {
                    $items[] = $gap;
                    $gaps++;
                }
                $advanced = true;
            }
            array_push($items, ...($dx === 0 ? [sprintf('<%04X>', $glyph)] : [self::n(-$dx * $scale), sprintf('<%04X>', $glyph), self::n($dx * $scale)]));
            $units += $advance;
        }
        $ops .= $show($items).($rise === 0 ? '' : '0 Ts ');
        $this->pages[$this->currentPage()]['compress'] = true;
        $turned = $rotate !== 0.0;
        $open = '';
        if ($opacity < 1.0 || $turned) {
            $open = 'q '.$this->alpha($opacity, 1.0);
            if ($turned) {
                $cos = cos(deg2rad($rotate));
                $sin = sin(deg2rad($rotate));
                $open .= sprintf('%s %s %s %s %s %s cm ', self::n4($cos), self::n4(-$sin), self::n4($sin), self::n4($cos), self::n($x), self::n($this->height - $y));
            }
        }
        $this->draw(sprintf("%s/Span << /ActualText <FEFF%s> >> BDC BT %s /%s %s Tf %s %s Td %sET EMC%s\n",
            $open, strtoupper(bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'))), self::exact($hex, 'rg'), $resource,
            self::n($size), $turned ? '0' : self::n($x), $turned ? '0' : self::n($this->height - $y), $ops, $open === '' ? '' : ' Q'));

        return $units * $size / $font->unitsPerEm + $spacing * $gaps;
    }

    /** The graphics-state operator for a fill / stroke opacity, or '' when both are opaque. */
    private function alpha(float $fill, float $stroke): string
    {
        $fill = max(0.0, min(1.0, $fill));
        $stroke = max(0.0, min(1.0, $stroke));
        if ($fill >= 1.0 && $stroke >= 1.0) {
            return '';
        }
        $key = self::n($fill).' '.self::n($stroke);
        if (! isset($this->alphas[$key])) {
            $this->alphas[$key] = 'GS'.(count($this->alphas) + 1);
        }
        $this->pages[$this->currentPage()]['alphas'][$this->alphas[$key]] = $key;

        return '/'.$this->alphas[$key].' gs ';
    }

    /** Path construction operators (no painting) for a list of segments; '' for an empty path. */
    private function pathOps(array $segments): string
    {
        $ops = '';
        foreach ($segments as $s) {
            $ops .= match ($s[0]) {
                'M' => self::n((float) $s[1]).' '.self::n($this->height - (float) $s[2]).' m ',
                'L' => self::n((float) $s[1]).' '.self::n($this->height - (float) $s[2]).' l ',
                'C' => self::n((float) $s[1]).' '.self::n($this->height - (float) $s[2]).' '.self::n((float) $s[3]).' '.self::n($this->height - (float) $s[4]).' '
                    .self::n((float) $s[5]).' '.self::n($this->height - (float) $s[6]).' c ',
                'Z' => 'h ',
                default => throw new InvalidArgumentException('Unknown path segment.'),
            };
        }

        return $ops;
    }

    public function output(): string
    {
        if ($this->pages === []) {
            throw new InvalidArgumentException('A PDF needs at least one page.');
        }
        // Object numbers: 1 catalog, 2 page tree, 3-4 fonts, 5 info, then images, then (page, content) pairs,
        // then (Phase 4, only when Bengali text was drawn) five objects per embedded font, then (Brief I, only
        // when used) the opacity states, the gradients and five objects per FontBook face.
        $firstImage = 6;
        $firstPage = $firstImage + count($this->images);
        $objects = [];
        $unicodeFonts = '';
        $unicodeObjects = [];
        // A Bengali run drawn through glyphs() and one drawn through text() share the same embedded font.
        foreach ([false => FontBook::BENGALI, true => FontBook::BENGALI_BOLD] as $bold => $face) {
            if (($this->faces[$face] ?? []) !== []) {
                $this->unicodeFont((bool) $bold);
                $this->unicode[(int) $bold]['used'] += $this->faces[$face];
            }
        }
        foreach ([false, true] as $bold) {
            if (($this->unicode[(int) $bold]['used'] ?? []) !== []) {
                $first = $firstPage + 2 * count($this->pages) + count($unicodeObjects);
                $unicodeFonts .= ' /'.self::UNICODE_FONTS[$bold][0].' '.$first.' 0 R';
                $unicodeObjects += $this->unicodeFontObjects($first, $bold);
            }
        }
        $next = $firstPage + 2 * count($this->pages) + count($unicodeObjects);
        $extraObjects = [];
        $alphaRefs = [];
        foreach ($this->alphas as $key => $name) {
            [$fill, $stroke] = explode(' ', $key);
            $alphaRefs[$name] = $next;
            $extraObjects[$next++] = '<< /Type /ExtGState /ca '.$fill.' /CA '.$stroke.' >>';
        }
        $shadingRefs = [];
        foreach ($this->shadings as $i => $g) {
            $shadingRefs[$i] = $next;
            $extraObjects[$next++] = sprintf('<< /ShadingType 2 /ColorSpace /DeviceRGB /Coords [%s %s %s %s] /Function << /FunctionType 2 /Domain [0 1] /C0 [%s] /C1 [%s] /N 1 >> /Extend [true true] >>',
                self::n((float) $g['x1']), self::n($this->height - (float) $g['y1']), self::n((float) $g['x2']), self::n($this->height - (float) $g['y2']),
                implode(' ', array_map(self::n4(...), self::rgb($g['from']))), implode(' ', array_map(self::n4(...), self::rgb($g['to']))));
        }
        foreach ($this->faces as $face => $used) {
            if ($used === [] || $face === FontBook::BENGALI || $face === FontBook::BENGALI_BOLD) {
                continue;
            }
            [, $resource, $name, $stem, $italic] = FontBook::definition($face);
            $unicodeFonts .= ' /'.$resource.' '.$next.' 0 R';
            $extraObjects += $this->embeddedFontObjects($next, FontBook::font($face), $used, $name, $stem, $italic);
            $next += 5;
        }
        $kids = [];
        foreach ($this->pages as $i => $_) {
            $kids[] = ($firstPage + 2 * $i).' 0 R';
        }
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($this->pages).' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[5] = '<< /Producer (Tickabo)'.($this->title !== '' ? ' /Title ('.self::escape(self::winAnsi($this->title)).')' : '').' >>';
        foreach ($this->images as $i => $img) {
            $objects[$firstImage + $i] = self::stream(sprintf(
                '/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /%s /BitsPerComponent 8 /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors %d /BitsPerComponent 8 /Columns %d >>',
                $img['width'], $img['height'], $img['colors'] === 1 ? 'DeviceGray' : 'DeviceRGB', $img['colors'], $img['width']), $img['data']);
        }
        foreach ($this->pages as $i => $page) {
            $xobjects = '';
            foreach ($page['images'] as $name => $index) {
                $xobjects .= ' /'.$name.' '.($firstImage + $index).' 0 R';
            }
            $states = '';
            foreach ($page['alphas'] ?? [] as $name => $_) {
                $states .= ' /'.$name.' '.$alphaRefs[$name].' 0 R';
            }
            $shadings = '';
            foreach ($page['shadings'] ?? [] as $name => $index) {
                $shadings .= ' /'.$name.' '.$shadingRefs[$index].' 0 R';
            }
            $objects[$firstPage + 2 * $i] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] /Resources << /Font <<%s%s >>%s%s%s >> /Contents %d 0 R >>',
                self::n($this->width), self::n($this->height), $this->standard || $unicodeFonts === '' ? ' /F1 3 0 R /F2 4 0 R' : '', $unicodeFonts, $xobjects === '' ? '' : ' /XObject <<'.$xobjects.' >>',
                $states === '' ? '' : ' /ExtGState <<'.$states.' >>', $shadings === '' ? '' : ' /Shading <<'.$shadings.' >>', $firstPage + 2 * $i + 1);
            // Brief I: a page drawn by the ticket renderer is a few thousand glyph operators; it is stored
            // deflated. A page that uses none of the new primitives stays uncompressed, byte for byte.
            $objects[$firstPage + 2 * $i + 1] = ($page['compress'] ?? false)
                ? self::stream('/Filter /FlateDecode', (string) gzcompress($page['content'], 9))
                : self::stream('', $page['content']);
        }
        $objects += $unicodeObjects;
        $objects += $extraObjects;

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($out);
            $out .= $num." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($out);
        $out .= 'xref'."\n".'0 '.(count($objects) + 1)."\n".'0000000000 65535 f '."\n";
        foreach ($offsets as $offset) {
            $out .= sprintf('%010d 00000 n '."\n", $offset);
        }

        return $out.'trailer'."\n".'<< /Size '.(count($objects) + 1).' /Root 1 0 R /Info 5 0 R >>'."\n".'startxref'."\n".$xref."\n%%EOF\n";
    }

    /**
     * Splits text into stretches of Bengali (drawn with the embedded font) and everything else (Helvetica).
     * A stretch of Bengali is made of Bengali-block characters and danda that the font has a glyph for, plus
     * ZWNJ / ZWJ / dotted circle when they touch such a character. Text without Bengali is one plain run, and
     * the font is not even loaded.
     *
     * @return list<array{0: bool, 1: string}> [is Bengali, text]
     */
    private function runs(string $text, bool $bold): array
    {
        if (preg_match('/[\x{0964}\x{0965}\x{0980}-\x{09FF}]/u', $text) !== 1) {
            return [[false, $text]];
        }
        $font = $this->unicodeFont($bold)['font'];
        $chars = mb_str_split($text, 1, 'UTF-8');
        $kinds = [];
        foreach ($chars as $i => $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            $kinds[$i] = match (true) {
                BengaliShaper::isBengali($cp) && $font->glyph($cp) !== null => 2,
                BengaliShaper::isJoining($cp) && $font->glyph($cp) !== null => 1,
                default => 0,
            };
        }
        for ($i = 1, $n = count($kinds); $i < $n; $i++) {
            $kinds[$i] = $kinds[$i] === 1 && $kinds[$i - 1] === 2 ? 2 : $kinds[$i];
        }
        for ($i = count($kinds) - 2; $i >= 0; $i--) {
            $kinds[$i] = $kinds[$i] === 1 && $kinds[$i + 1] === 2 ? 2 : $kinds[$i];
        }
        $runs = [];
        foreach ($chars as $i => $ch) {
            $bengali = $kinds[$i] === 2;
            if ($runs !== [] && $runs[count($runs) - 1][0] === $bengali) {
                $runs[count($runs) - 1][1] .= $ch;
            } else {
                $runs[] = [$bengali, $ch];
            }
        }

        return $runs;
    }

    /** @return array{font: OpenTypeFont, shaper: BengaliShaper, used: array<int, true>} */
    private function unicodeFont(bool $bold): array
    {
        if (! isset($this->unicode[(int) $bold])) {
            $font = OpenTypeFont::fromPacked(constant(self::UNICODE_FONTS[$bold][2].'::DATA'));
            $this->unicode[(int) $bold] = ['font' => $font, 'shaper' => new BengaliShaper($font), 'used' => []];
        }

        return $this->unicode[(int) $bold];
    }

    private function latinWidth(string $text, float $size, bool $bold): float
    {
        $units = 0;
        foreach (str_split(self::winAnsi($text)) as $ch) {
            $o = ord($ch);
            $units += ($o >= 32 && $o <= 126) ? self::WIDTHS[$bold][$o - 32] : 556;
        }

        return $units * $size / 1000;
    }

    private function shapedWidth(string $run, float $size, bool $bold): float
    {
        ['font' => $font, 'shaper' => $shaper] = $this->unicodeFont($bold);

        return array_sum(array_column($shaper->shape($run), 1)) * $size / $font->unitsPerEm;
    }

    /**
     * Draws one stretch of Bengali with the embedded font and returns its width in points. Glyphs are written
     * by glyph id (Identity-H). A mark's sideways offset is a TJ adjustment before and after it, its height a
     * text rise; /ActualText carries the original characters so copying and searching give the real text.
     */
    private function drawShaped(float $x, float $y, string $run, float $size, bool $bold, float $grey, ?string $hex = null): float
    {
        ['font' => $font, 'shaper' => $shaper] = $this->unicodeFont($bold);
        $scale = 1000 / $font->unitsPerEm;
        $show = fn (array $items): string => $items === [] ? '' : '['.str_replace('> <', '', implode(' ', $items)).'] TJ ';
        $ops = '';
        $items = [];
        $rise = 0;
        $units = 0;
        foreach ($shaper->shape($run) as [$glyph, $advance, $dx, $dy]) {
            $this->unicode[(int) $bold]['used'][$glyph] = true;
            if ($dy !== $rise) {
                $ops .= $show($items).self::n($dy * $size / $font->unitsPerEm).' Ts ';
                $items = [];
                $rise = $dy;
            }
            array_push($items, ...($dx === 0 ? [sprintf('<%04X>', $glyph)] : [self::n(-$dx * $scale), sprintf('<%04X>', $glyph), self::n($dx * $scale)]));
            $units += $advance;
        }
        $ops .= $show($items).($rise === 0 ? '' : '0 Ts ');
        $this->draw(sprintf("/Span << /ActualText <FEFF%s> >> BDC BT %s /%s %s Tf %s %s Td %sET EMC\n",
            strtoupper(bin2hex(mb_convert_encoding($run, 'UTF-16BE', 'UTF-8'))), self::colour($grey, $hex), self::UNICODE_FONTS[$bold][0],
            self::n($size), self::n($x), self::n($this->height - $y), $ops));

        return $units * $size / $font->unitsPerEm;
    }

    /**
     * The five PDF objects of one embedded font: Type0 font, CIDFontType2 descendant, descriptor, the font
     * program (a subset with only the glyphs drawn) and the glyph-to-text map.
     *
     * @return array<int, string> object number => body, starting at $first
     */
    private function unicodeFontObjects(int $first, bool $bold): array
    {
        ['font' => $font, 'used' => $used] = $this->unicode[(int) $bold];
        [, $name, , $stem] = self::UNICODE_FONTS[$bold];

        return $this->embeddedFontObjects($first, $font, $used, $name, $stem, 0);
    }

    /**
     * The same five objects for any font read by OpenTypeFont (Brief I: the FontBook faces use it too).
     *
     * @param  array<int, true>  $used  the glyphs drawn
     * @return array<int, string> object number => body, starting at $first
     */
    private function embeddedFontObjects(int $first, OpenTypeFont $font, array $used, string $name, int $stem, int $italicAngle): array
    {
        ksort($used);
        $glyphs = array_keys($used);
        // Subset tag: six letters that depend only on the glyphs used, so the same content gives the same bytes.
        $name = strtr(substr(md5($name.':'.implode(',', $glyphs)), 0, 6), '0123456789abcdef', 'ABCDEFGHIJKLMNOP').'+'.$name;
        $scale = 1000 / $font->unitsPerEm;
        $widths = '';
        $map = '';
        $characters = $font->characters();
        foreach ($glyphs as $i => $glyph) {
            $widths .= ($i > 0 && $glyphs[$i - 1] === $glyph - 1 ? ' ' : ($i > 0 ? '] ' : '').$glyph.' [').self::n($font->advance($glyph) * $scale);
            if (isset($characters[$glyph])) {
                $map .= sprintf("<%04X> <%s>\n", $glyph, strtoupper(bin2hex(mb_convert_encoding(implode('', array_map(fn (int $cp) => mb_chr($cp, 'UTF-8'), $characters[$glyph])), 'UTF-16BE', 'UTF-8'))));
            }
        }
        $toUnicode = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            ."/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        foreach (array_chunk(explode("\n", rtrim($map)), 100) as $chunk) {
            $toUnicode .= $map === '' ? '' : count($chunk)." beginbfchar\n".implode("\n", $chunk)."\nendbfchar\n";
        }
        $toUnicode .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
        $program = $font->subset($glyphs);

        return [
            $first => sprintf('<< /Type /Font /Subtype /Type0 /BaseFont /%s /Encoding /Identity-H /DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>', $name, $first + 1, $first + 4),
            $first + 1 => sprintf('<< /Type /Font /Subtype /CIDFontType2 /BaseFont /%s /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor %d 0 R /DW 1000 /W [%s]] /CIDToGIDMap /Identity >>',
                $name, $first + 2, $widths),
            $first + 2 => sprintf('<< /Type /FontDescriptor /FontName /%s /Flags %d /FontBBox [%s] /ItalicAngle %d /Ascent %s /Descent %s /CapHeight %s /StemV %d /FontFile2 %d 0 R >>',
                $name, $italicAngle === 0 ? 4 : 68, implode(' ', array_map(fn (int $v) => self::n($v * $scale), $font->bbox)), $italicAngle, self::n($font->ascent * $scale), self::n($font->descent * $scale),
                self::n($font->capHeight * $scale), $stem, $first + 3),
            $first + 3 => self::stream('/Filter /FlateDecode /Length1 '.strlen($program), (string) gzcompress($program, 9)),
            $first + 4 => self::stream('/Filter /FlateDecode', (string) gzcompress($toUnicode, 9)),
        ];
    }

    /**
     * A cut position not after $cut that does not fall inside a Bengali syllable: the character after the cut
     * must not be a sign, hasanta or joiner, and the one before it must not be a hasanta or ZWJ (which would
     * tear a conjunct apart). Text without Bengali always gets $cut back.
     */
    private static function safeCut(string $text, int $cut): int
    {
        $chars = mb_str_split($text, 1, 'UTF-8');
        for ($at = min($cut, count($chars)); $at > 0 && $at < count($chars); $at--) {
            $before = mb_ord($chars[$at - 1], 'UTF-8');
            if (! BengaliShaper::isDependent(mb_ord($chars[$at], 'UTF-8')) && $before !== 0x09CD && $before !== 0x200D) {
                return $at;
            }
        }

        return $cut;
    }

    private function draw(string $operators): void
    {
        $this->pages[$this->currentPage()]['content'] .= $operators;
    }

    private function currentPage(): int
    {
        if ($this->pages === []) {
            throw new InvalidArgumentException('Call addPage() before drawing.');
        }

        return count($this->pages) - 1;
    }

    private static function stream(string $dict, string $data): string
    {
        return '<< '.ltrim($dict.' /Length '.strlen($data))." >>\nstream\n".$data."\nendstream";
    }

    /** @return array{width: int, height: int, colors: int, data: string} */
    private static function parsePng(string $png): array
    {
        if (! str_starts_with($png, "\x89PNG\r\n\x1A\n")) {
            throw new InvalidArgumentException('Not a PNG image.');
        }
        $pos = 8;
        $header = null;
        $data = '';
        while ($pos + 8 <= strlen($png)) {
            $length = unpack('N', substr($png, $pos, 4))[1];
            $type = substr($png, $pos + 4, 4);
            $body = substr($png, $pos + 8, $length);
            $pos += 12 + $length;
            if ($type === 'IHDR') {
                $header = unpack('Nwidth/Nheight/Cdepth/Ccolor/Ccompression/Cfilter/Cinterlace', $body);
            } elseif ($type === 'IDAT') {
                $data .= $body;
            } elseif ($type === 'IEND') {
                break;
            }
        }
        if (! $header || $data === '' || $header['depth'] !== 8 || ! in_array($header['color'], [0, 2], true) || $header['interlace'] !== 0) {
            throw new InvalidArgumentException('Only 8-bit greyscale or RGB PNGs without alpha or interlacing are supported.');
        }

        return ['width' => $header['width'], 'height' => $header['height'], 'colors' => $header['color'] === 0 ? 1 : 3, 'data' => $data];
    }

    /** UTF-8 -> Windows-1252 bytes; anything the standard fonts cannot draw becomes '?'. */
    private static function winAnsi(string $text): string
    {
        $out = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            $out .= match (true) {
                $cp === false => '?',
                $cp === 0x09 || $cp === 0x0A || $cp === 0x0D => ' ',
                $cp >= 0x20 && $cp <= 0x7E, $cp >= 0xA0 && $cp <= 0xFF => chr($cp),
                isset(self::CP1252_EXTRA[$cp]) => chr(self::CP1252_EXTRA[$cp]),
                default => '?',
            };
        }

        return $out;
    }

    private static function escape(string $bytes): string
    {
        return strtr($bytes, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => ' ', "\n" => ' ']);
    }

    private static function n(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.2F', $v), '0'), '.');

        return $s === '-0' ? '0' : $s;
    }

    /**
     * A colour operator ('rg' fills, 'RG' strokes) for #RRGGBB at four decimals: every 8-bit channel comes
     * out of the PDF as exactly the value the on-screen page paints. (The older two-decimal operators can
     * be one step off, which is why the ticket's own drawing does not use them.)
     */
    private static function exact(string $hex, string $operator): string
    {
        [$r, $g, $b] = self::rgb($hex);

        return self::n4($r).' '.self::n4($g).' '.self::n4($b).' '.$operator;
    }

    /** Four decimals, for the sine and cosine of a rotation and for exact colours. */
    private static function n4(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.4F', $v), '0'), '.');

        return $s === '-0' ? '0' : $s;
    }
}
