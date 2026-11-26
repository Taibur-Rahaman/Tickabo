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
     * @return list<array{text: string, images: list<array{width: int, height: int, colors: int, filter: string, predictor: ?int, data: string}>}>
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
            $pages[] = ['text' => $this->text($content), 'images' => $images];
        }

        return $pages;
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
