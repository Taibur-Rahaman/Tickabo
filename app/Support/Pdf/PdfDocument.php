<?php

namespace App\Support\Pdf;

use InvalidArgumentException;

/**
 * Minimal PDF 1.4 writer: pages, text in the two standard Helvetica fonts, lines, rectangles and PNG images.
 *
 * Task 19. Tickabo needs one kind of PDF (the entry pass: a few lines of text and one QR image per page), so,
 * like App\Support\Qr, this is a small in-house class instead of a composer package. It needs only ext-zlib
 * (already required by QrPng) and works on any shared host: no GD/Imagick, no fonts on disk, no headless
 * browser, no shelling out.
 *
 * - Coordinates are in points (1/72 inch) with the origin at the TOP-left of the page; y grows downwards.
 *   Text y is the baseline.
 * - Text uses the PDF standard fonts (Helvetica, Helvetica-Bold) with WinAnsi encoding. Input is UTF-8;
 *   characters outside Windows-1252 (e.g. Bengali script) cannot be drawn by these fonts and become '?'.
 * - PNG images (8-bit greyscale or RGB, no alpha, not interlaced) are embedded without decoding: the PNG's
 *   zlib data goes straight into the PDF with the PNG predictor, so the image is byte-for-byte the PNG's.
 * - Output is deterministic (no timestamps, no random ids): the same calls produce the same bytes.
 */
final class PdfDocument
{
    public const A4_WIDTH = 595.28;
    public const A4_HEIGHT = 841.89;

    /** Helvetica and Helvetica-Bold advance widths (1/1000 em) for characters 32-126, from the Adobe AFM files. */
    private const WIDTHS = [
        false => [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584],
        true => [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584],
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

    /** Draws one line of text. $grey: 0 = black, 1 = white. */
    public function text(float $x, float $y, string $text, float $size = 11, bool $bold = false, float $grey = 0): void
    {
        $font = $bold ? 'F2' : 'F1';
        $this->draw(sprintf("BT %s g /%s %s Tf %s %s Td (%s) Tj ET\n",
            self::n($grey), $font, self::n($size), self::n($x), self::n($this->height - $y), self::escape(self::winAnsi($text))));
    }

    /** Text width in points, for centring and wrapping. */
    public function textWidth(string $text, float $size = 11, bool $bold = false): float
    {
        $units = 0;
        foreach (str_split(self::winAnsi($text)) as $ch) {
            $o = ord($ch);
            $units += ($o >= 32 && $o <= 126) ? self::WIDTHS[$bold][$o - 32] : 556;
        }

        return $units * $size / 1000;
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
                    $lines[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $line = $word;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $lineWidth = 0.75, float $grey = 0): void
    {
        $this->draw(sprintf("%s G %s w %s %s m %s %s l S\n", self::n($grey), self::n($lineWidth),
            self::n($x1), self::n($this->height - $y1), self::n($x2), self::n($this->height - $y2)));
    }

    /** Outlined rectangle; (x, y) is the top-left corner. */
    public function rect(float $x, float $y, float $w, float $h, float $lineWidth = 0.75, float $grey = 0): void
    {
        $this->draw(sprintf("%s G %s w %s %s %s %s re S\n", self::n($grey), self::n($lineWidth),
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

    public function output(): string
    {
        if ($this->pages === []) {
            throw new InvalidArgumentException('A PDF needs at least one page.');
        }
        // Object numbers: 1 catalog, 2 page tree, 3-4 fonts, 5 info, then images, then (page, content) pairs.
        $firstImage = 6;
        $firstPage = $firstImage + count($this->images);
        $objects = [];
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
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>%s >> /Contents %d 0 R >>',
                self::n($this->width), self::n($this->height), $xobjects === '' ? '' : ' /XObject <<'.$xobjects.' >>', $firstPage + 2 * $i + 1);
            $objects[$firstPage + 2 * $i + 1] = self::stream('', $page['content']);
        }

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
