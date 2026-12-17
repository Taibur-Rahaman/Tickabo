<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Task 19 test helper: a small, independent PDF reader for the entry-pass tests. It walks the file object by
 * object (streams are skipped by their /Length, so binary data is never mistaken for structure), checks every
 * xref offset, follows the page tree in order, and returns each page's text and its images.
 *
 * Handles what an uncompressed-or-Flate PDF with Type1 text and image XObjects contains; it is not a general
 * PDF parser.
 *
 * Phase 4: every page also lists its text operators in drawing order ('ops': font, position, text and, for
 * text drawn by glyph id with an embedded font, the glyph ids) and the fonts it can use ('fonts').
 *
 * Brief I: the ticket is drawn entirely in embedded faces (TJ glyph arrays that carry their characters as
 * /ActualText), so a page's 'text' is what ALL of its text operators say, one line per operator, in drawing
 * order — Helvetica "(..) Tj" strings and embedded-font runs alike. A line that mixes two fonts (Latin and
 * Bengali) is several operators; join 'ops' text with '' to read such a line whole.
 */
final class PdfReader
{
    /** @var array<int, array{dict: string, stream: ?string}> */
    private array $objects = [];

    public function __construct(private readonly string $pdf)
    {
        if (! str_starts_with($pdf, '%PDF-')) {
            throw new RuntimeException('Not a PDF.');
        }
        $this->parseObjects();
        $this->checkXref();
    }

    /**
     * Pages in page-tree order.
     *
     * @return list<array{text: string, content: string, images: list<array{width: int, height: int, colors: int, filter: string, predictor: ?int, data: string}>, ops: list<array{font: string, size: float, x: float, y: float, text: string, glyphs: list<int>, body: string}>, fonts: array<string, array{name: string, type: string, program: ?string, toUnicode: ?string}>}>
     */
    public function pages(): array
    {
        $root = $this->ref($this->trailer(), 'Root');
        $tree = $this->ref($this->objects[$root]['dict'], 'Pages');
        preg_match('/\/Kids\s*\[([^\]]*)\]/', $this->objects[$tree]['dict'], $m) || throw new RuntimeException('No /Kids.');
        preg_match_all('/(\d+)\s+0\s+R/', $m[1], $kids);

        $pages = [];
        foreach ($kids[1] as $id) {
            $dict = $this->objects[(int) $id]['dict'];
            if (! preg_match('/\/Type\s*\/Page\b(?!s)/', $dict)) {
                throw new RuntimeException('Kid is not a page.');
            }
            $content = $this->streamData($this->ref($dict, 'Contents'));
            $images = [];
            if (preg_match('/\/XObject\s*<<(.*?)>>/s', $dict, $x)) {
                preg_match_all('/\/\w+\s+(\d+)\s+0\s+R/', $x[1], $refs);
                foreach ($refs[1] as $ref) {
                    $images[] = $this->image((int) $ref);
                }
            }
            $ops = $this->ops($content);
            $pages[] = ['text' => implode("\n", array_column($ops, 'text')), 'content' => $content, 'images' => $images, 'ops' => $ops, 'fonts' => $this->fonts($dict)];
        }

        return $pages;
    }

    /**
     * Brief I: the fill operator the ticket's drawing writes for a #RRGGBB colour ("0.4863 0.2275 0.9294 rg").
     * Four decimals, so the PDF's colour is exactly the hex the on-screen page paints, to the 8-bit value.
     */
    public static function fill(string $hex): string
    {
        $n = fn (int $v): string => ($s = rtrim(rtrim(sprintf('%.4F', $v / 255), '0'), '.')) === '' ? '0' : $s;
        [$r, $g, $b] = array_map(hexdec(...), str_split(ltrim($hex, '#'), 2));

        return $n($r).' '.$n($g).' '.$n($b).' rg';
    }

    /** Rebuilds a PNG from a Flate + PNG-predictor image XObject (its data is exactly a PNG's IDAT stream). */
    public static function imageAsPng(array $image): string
    {
        if ($image['filter'] !== 'FlateDecode' || $image['predictor'] !== 15) {
            throw new RuntimeException('Image is not stored as PNG-predicted Flate data.');
        }
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n"
            .$chunk('IHDR', pack('NNCCCCC', $image['width'], $image['height'], 8, $image['colors'] === 1 ? 0 : 2, 0, 0, 0))
            .$chunk('IDAT', $image['data'])
            .$chunk('IEND', '');
    }

    private function parseObjects(): void
    {
        $pos = 0;
        $len = strlen($this->pdf);
        while ($pos < $len && preg_match('/(\d+)\s+0\s+obj\b/', $this->pdf, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $num = (int) $m[1][0];
            $start = $m[0][1] + strlen($m[0][0]);
            $streamAt = strpos($this->pdf, 'stream', $start);
            $endAt = strpos($this->pdf, 'endobj', $start);
            if ($endAt === false) {
                throw new RuntimeException("Object {$num} has no endobj.");
            }
            if ($streamAt !== false && $streamAt < $endAt) {
                $dict = substr($this->pdf, $start, $streamAt - $start);
                preg_match('/\/Length\s+(\d+)/', $dict, $l) || throw new RuntimeException("Stream {$num} has no direct /Length.");
                $dataStart = $streamAt + 6;
                $dataStart += substr($this->pdf, $dataStart, 2) === "\r\n" ? 2 : 1;
                $stream = substr($this->pdf, $dataStart, (int) $l[1]);
                $after = $dataStart + (int) $l[1];
                if (! preg_match('/\G\s*endstream\s*endobj/', $this->pdf, $e, 0, $after)) {
                    throw new RuntimeException("Stream {$num}: /Length does not end at endstream.");
                }
                $pos = $after + strlen($e[0]);
            } else {
                $dict = substr($this->pdf, $start, $endAt - $start);
                $stream = null;
                $pos = $endAt + 6;
            }
            $this->objects[$num] = ['dict' => trim($dict), 'stream' => $stream, 'offset' => $m[0][1]];
        }
    }

    private function checkXref(): void
    {
        preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $this->pdf, $m) || throw new RuntimeException('No startxref.');
        $xref = (int) $m[1];
        if (substr($this->pdf, $xref, 4) !== 'xref') {
            throw new RuntimeException('startxref does not point at the xref table.');
        }
        preg_match('/\Gxref\s+0\s+(\d+)\s+/', $this->pdf, $h, 0, $xref) || throw new RuntimeException('Bad xref header.');
        preg_match_all('/(\d{10}) (\d{5}) ([nf])/', substr($this->pdf, $xref, 20 * (int) $h[1] + 40), $rows, PREG_SET_ORDER);
        foreach (array_slice($rows, 1, (int) $h[1] - 1) as $i => $row) {
            $num = $i + 1;
            if ($row[3] !== 'n' || ! isset($this->objects[$num]) || $this->objects[$num]['offset'] !== (int) $row[1]) {
                throw new RuntimeException("xref entry for object {$num} is wrong.");
            }
        }
    }

    private function trailer(): string
    {
        $at = strrpos($this->pdf, 'trailer');

        return $at === false ? throw new RuntimeException('No trailer.') : substr($this->pdf, $at);
    }

    private function ref(string $dict, string $key): int
    {
        preg_match('/\/'.$key.'\s+(\d+)\s+0\s+R/', $dict, $m) || throw new RuntimeException("No /{$key} reference.");

        return (int) $m[1];
    }

    private function streamData(int $num): string
    {
        $obj = $this->objects[$num] ?? throw new RuntimeException("Missing object {$num}.");
        $data = $obj['stream'] ?? throw new RuntimeException("Object {$num} is not a stream.");

        return preg_match('/\/Filter\s*\/FlateDecode/', $obj['dict']) ? (string) gzuncompress($data) : $data;
    }

    private function image(int $num): array
    {
        $obj = $this->objects[$num];
        $d = $obj['dict'];
        if (! preg_match('/\/Subtype\s*\/Image/', $d)) {
            throw new RuntimeException("XObject {$num} is not an image.");
        }
        $int = fn (string $k) => preg_match('/\/'.$k.'\s+(\d+)/', $d, $m) ? (int) $m[1] : null;

        return [
            'width' => (int) $int('Width'), 'height' => (int) $int('Height'),
            'colors' => str_contains($d, '/DeviceGray') ? 1 : 3,
            'filter' => preg_match('/\/Filter\s*\/(\w+)/', $d, $f) ? $f[1] : '',
            'predictor' => $int('Predictor'),
            'data' => (string) $obj['stream'],
        ];
    }

    /**
     * Phase 4: every text operator of a page, in order. Helvetica text is "(string) Tj" (glyphs = []). Text in an
     * embedded font is a TJ array of glyph ids inside a /Span that carries the original characters as /ActualText;
     * 'body' is everything between Td and ET, for assertions on the exact operators.
     *
     * Brief I: 'colour' is the fill colour the text is drawn in (#RRGGBB). A line drawn turned (the stub's
     * vertical labels) is written at 0,0 inside its own "q a b c d e f cm ... Q"; its 'x' / 'y' are then where
     * it starts on the page (e, f) and 'turned' is true.
     *
     * @return list<array{font: string, size: float, x: float, y: float, text: string, glyphs: list<int>, body: string, colour: string, turned: bool}>
     */
    private function ops(string $content): array
    {
        preg_match_all('/(?:q\s+(?:\/GS\d+\s+gs\s+)?(?:(?<a>\S+)\s+(?<b>\S+)\s+(?<c>\S+)\s+(?<d>\S+)\s+(?<e>\S+)\s+(?<f>\S+)\s+cm\s+)?)?'
            .'(?:\/Span\s*<<\s*\/ActualText\s*<(?<actual>[0-9A-F]*)>\s*>>\s*BDC\s+)?BT\s+(?<colour>\S+\s+g|\S+\s+\S+\s+\S+\s+rg)\s+\/(?<font>\w+)\s+(?<size>\S+)\s+Tf\s+(?<x>\S+)\s+(?<y>\S+)\s+Td\s+'
            .'(?:(?<string>\((?:[^\\\\()]|\\\\.)*\))\s*Tj|(?<body>[^()]*?))\s*ET/s',
            $content, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $ops = [];
        foreach ($matches as $m) {
            $glyphs = [];
            if (($m['string'] ?? '') === '') {
                preg_match_all('/<([0-9A-F]+)>/', (string) $m['body'], $hex);
                foreach ($hex[1] as $h) {
                    $glyphs = array_merge($glyphs, array_map(hexdec(...), str_split($h, 4)));
                }
                $text = mb_convert_encoding((string) hex2bin(substr((string) $m['actual'], 4)), 'UTF-8', 'UTF-16BE');
            } else {
                $text = $this->text($m['string'].' Tj');
            }
            $parts = preg_split('/\s+/', trim((string) $m['colour'])) ?: [];
            $rgb = count($parts) === 2 ? [(float) $parts[0], (float) $parts[0], (float) $parts[0]] : [(float) $parts[0], (float) $parts[1], (float) $parts[2]];
            $turned = $m['e'] !== null;
            $ops[] = ['font' => $m['font'], 'size' => (float) $m['size'], 'x' => $turned ? (float) $m['e'] : (float) $m['x'], 'y' => $turned ? (float) $m['f'] : (float) $m['y'],
                'text' => $text, 'glyphs' => $glyphs, 'body' => trim((string) ($m['body'] ?? '')),
                'colour' => sprintf('#%02X%02X%02X', (int) round($rgb[0] * 255), (int) round($rgb[1] * 255), (int) round($rgb[2] * 255)), 'turned' => $turned];
        }

        return $ops;
    }

    /**
     * Phase 4: the fonts in a page's resources. For an embedded (Type0 / CIDFontType2) font, 'program' is the
     * decompressed font file and 'toUnicode' its glyph-to-text map.
     *
     * @return array<string, array{name: string, type: string, program: ?string, toUnicode: ?string}>
     */
    private function fonts(string $pageDict): array
    {
        preg_match('/\/Font\s*<<(.*?)>>/s', $pageDict, $m) || throw new RuntimeException('Page has no fonts.');
        preg_match_all('/\/(\w+)\s+(\d+)\s+0\s+R/', $m[1], $refs, PREG_SET_ORDER);
        $name = fn (string $dict, string $key) => preg_match('/\/'.$key.'\s*\/([^\s\/<>\[\]]+)/', $dict, $n) ? $n[1] : '';
        $fonts = [];
        foreach ($refs as [, $resource, $id]) {
            $dict = $this->objects[(int) $id]['dict'] ?? throw new RuntimeException("Missing font object {$id}.");
            $font = ['name' => $name($dict, 'BaseFont'), 'type' => $name($dict, 'Subtype'), 'program' => null, 'toUnicode' => null];
            if ($font['type'] === 'Type0') {
                preg_match('/\/DescendantFonts\s*\[\s*(\d+)\s+0\s+R\s*\]/', $dict, $d) || throw new RuntimeException('Type0 font without descendant.');
                $descendant = $this->objects[(int) $d[1]]['dict'];
                $font['type'] .= '/'.$name($descendant, 'Subtype');
                $descriptor = $this->objects[$this->ref($descendant, 'FontDescriptor')]['dict'];
                $font['program'] = $this->streamData($this->ref($descriptor, 'FontFile2'));
                $font['toUnicode'] = $this->streamData($this->ref($dict, 'ToUnicode'));
            }
            $fonts[$resource] = $font;
        }

        return $fonts;
    }

    /** Text shown with Tj, one line per operator, decoded from WinAnsi to UTF-8. */
    private function text(string $content): string
    {
        preg_match_all('/\((?:[^\\\\()]|\\\\.)*\)\s*Tj/s', $content, $m);
        $lines = [];
        foreach ($m[0] as $op) {
            $raw = substr(rtrim(substr($op, 0, -2)), 1, -1);
            $raw = preg_replace_callback('/\\\\(.)/s', fn ($c) => match ($c[1]) { 'n' => "\n", 'r' => "\r", 't' => "\t", default => $c[1] }, $raw);
            $lines[] = mb_convert_encoding((string) $raw, 'UTF-8', 'Windows-1252');
        }

        return implode("\n", $lines);
    }
}
