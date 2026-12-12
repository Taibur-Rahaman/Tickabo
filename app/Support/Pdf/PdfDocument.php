<?php

namespace App\Support\Pdf;

use InvalidArgumentException;

/**
 * Minimal PDF 1.4 writer: pages, text (Helvetica, plus embedded Hind Siliguri for Bengali), lines, rectangles
 * and PNG images.
 *
 * Task 19. Tickabo needs one kind of PDF (the entry pass: a few lines of text and one QR image per page), so,
 * like App\Support\Qr, this is a small in-house class instead of a composer package. It needs only ext-zlib
 * (already required by QrPng) and works on any shared host: no GD/Imagick, no fonts on disk, no headless
 * browser, no shelling out.
 *
 * - Coordinates are in points (1/72 inch) with the origin at the TOP-left of the page; y grows downwards.
 *   Text y is the baseline.
 * - Text uses the PDF standard fonts (Helvetica, Helvetica-Bold) with WinAnsi encoding. Input is UTF-8.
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

    public function output(): string
    {
        if ($this->pages === []) {
            throw new InvalidArgumentException('A PDF needs at least one page.');
        }
        // Object numbers: 1 catalog, 2 page tree, 3-4 fonts, 5 info, then images, then (page, content) pairs,
        // then (Phase 4, only when Bengali text was drawn) five objects per embedded font.
        $firstImage = 6;
        $firstPage = $firstImage + count($this->images);
        $objects = [];
        $unicodeFonts = '';
        $unicodeObjects = [];
        foreach ([false, true] as $bold) {
            if (($this->unicode[(int) $bold]['used'] ?? []) !== []) {
                $first = $firstPage + 2 * count($this->pages) + count($unicodeObjects);
                $unicodeFonts .= ' /'.self::UNICODE_FONTS[$bold][0].' '.$first.' 0 R';
                $unicodeObjects += $this->unicodeFontObjects($first, $bold);
            }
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
            $objects[$firstPage + 2 * $i] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] /Resources << /Font << /F1 3 0 R /F2 4 0 R%s >>%s >> /Contents %d 0 R >>',
                self::n($this->width), self::n($this->height), $unicodeFonts, $xobjects === '' ? '' : ' /XObject <<'.$xobjects.' >>', $firstPage + 2 * $i + 1);
            $objects[$firstPage + 2 * $i + 1] = self::stream('', $page['content']);
        }
        $objects += $unicodeObjects;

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
            $first + 2 => sprintf('<< /Type /FontDescriptor /FontName /%s /Flags 4 /FontBBox [%s] /ItalicAngle 0 /Ascent %s /Descent %s /CapHeight %s /StemV %d /FontFile2 %d 0 R >>',
                $name, implode(' ', array_map(fn (int $v) => self::n($v * $scale), $font->bbox)), self::n($font->ascent * $scale), self::n($font->descent * $scale),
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
}
