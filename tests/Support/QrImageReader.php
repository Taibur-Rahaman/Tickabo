<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Test-only QR reader for the PNGs App\Support\Qr\QrPng writes (8-bit greyscale, unfiltered rows, clean
 * synthetic image). It samples the modules, reads the format information to learn the mask and level,
 * un-masks, de-interleaves and parses byte mode. No error correction: a clean image needs none, and any
 * wrong module therefore fails the test instead of being silently corrected.
 *
 * Written from the standard, not from QrEncoder, so a test that round-trips through it is a real check.
 * (The encoder itself was also checked against OpenCV, ZXing and python-qrcode; see docs/TICKET_SYSTEM_SPEC.md §7.1.)
 */
final class QrImageReader
{
    // [ecc per block, g1 blocks, g1 data, g2 blocks, g2 data] — ISO/IEC 18004 table 9, versions 1-10.
    private const BLOCKS = [
        1 => ['L' => [7, 1, 19, 0, 0], 'M' => [10, 1, 16, 0, 0], 'Q' => [13, 1, 13, 0, 0], 'H' => [17, 1, 9, 0, 0]],
        2 => ['L' => [10, 1, 34, 0, 0], 'M' => [16, 1, 28, 0, 0], 'Q' => [22, 1, 22, 0, 0], 'H' => [28, 1, 16, 0, 0]],
        3 => ['L' => [15, 1, 55, 0, 0], 'M' => [26, 1, 44, 0, 0], 'Q' => [18, 2, 17, 0, 0], 'H' => [22, 2, 13, 0, 0]],
        4 => ['L' => [20, 1, 80, 0, 0], 'M' => [18, 2, 32, 0, 0], 'Q' => [26, 2, 24, 0, 0], 'H' => [16, 4, 9, 0, 0]],
        5 => ['L' => [26, 1, 108, 0, 0], 'M' => [24, 2, 43, 0, 0], 'Q' => [18, 2, 15, 2, 16], 'H' => [22, 2, 11, 2, 12]],
        6 => ['L' => [18, 2, 68, 0, 0], 'M' => [16, 4, 27, 0, 0], 'Q' => [24, 4, 19, 0, 0], 'H' => [28, 4, 15, 0, 0]],
        7 => ['L' => [20, 2, 78, 0, 0], 'M' => [18, 4, 31, 0, 0], 'Q' => [18, 2, 14, 4, 15], 'H' => [26, 4, 13, 1, 14]],
        8 => ['L' => [24, 2, 97, 0, 0], 'M' => [22, 2, 38, 2, 39], 'Q' => [22, 4, 18, 2, 19], 'H' => [26, 4, 14, 2, 15]],
        9 => ['L' => [30, 2, 116, 0, 0], 'M' => [22, 3, 36, 2, 37], 'Q' => [20, 4, 16, 4, 17], 'H' => [24, 4, 12, 4, 13]],
        10 => ['L' => [18, 2, 68, 2, 69], 'M' => [26, 4, 43, 1, 44], 'Q' => [24, 6, 19, 2, 20], 'H' => [28, 6, 15, 2, 16]],
    ];

    private const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34],
        7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

    public static function decode(string $png): string
    {
        return self::decodeMatrix(self::modules($png));
    }

    /** @return list<list<bool>> */
    public static function modules(string $png): array
    {
        [$w, $h, $pixels] = self::pixels($png);
        // First dark pixel on the image's diagonal is the top-left corner of the top-left finder.
        $start = null;
        for ($i = 0; $i < min($w, $h); $i++) {
            if ($pixels[$i][$i] < 128) {
                $start = $i;
                break;
            }
        }
        if ($start === null) {
            throw new RuntimeException('No QR symbol found.');
        }
        $run = 0;
        while ($start + $run < $w && $pixels[$start][$start + $run] < 128) {
            $run++;
        }
        $scale = intdiv($run, 7); // finder top edge is 7 dark modules
        if ($scale < 1 || $run % 7 !== 0) {
            throw new RuntimeException('Could not measure module size.');
        }
        $size = intdiv($w - 2 * $start, $scale);
        if (($size - 17) % 4 !== 0) {
            throw new RuntimeException("Unexpected symbol size {$size}.");
        }
        $m = [];
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $m[$y][$x] = $pixels[$start + $y * $scale + intdiv($scale, 2)][$start + $x * $scale + intdiv($scale, 2)] < 128;
            }
        }

        return $m;
    }

    /** @param  list<list<bool>>  $m */
    public static function decodeMatrix(array $m): string
    {
        $size = count($m);
        $version = intdiv($size - 17, 4);
        if ($version < 1 || $version > 10) {
            throw new RuntimeException("Unsupported version {$version}.");
        }

        // Format information, copy 1 (around the top-left finder), most significant bit first.
        $coords = [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]];
        $read = 0;
        foreach ($coords as $i => [$x, $y]) {
            $read |= ($m[$y][$x] ? 1 : 0) << $i; // bit i = format bit i (LSB first along this path)
        }
        [$ecc, $mask] = self::matchFormat($read);

        $func = self::functionModules($size, $version);
        $bits = [];
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                $y = (($right + 1) & 2) === 0 ? $size - 1 - $vert : $vert;
                foreach ([$right, $right - 1] as $x) {
                    if (! $func[$y][$x]) {
                        $bits[] = ($m[$y][$x] xor self::maskBit($mask, $x, $y)) ? 1 : 0;
                    }
                }
            }
        }
        $codewords = [];
        for ($i = 0; $i + 8 <= count($bits); $i += 8) {
            $codewords[] = bindec(implode('', array_slice($bits, $i, 8)));
        }

        // De-interleave the data codewords (ECC codewords follow; they are not needed for a clean image).
        [, $b1, $d1, $b2, $d2] = self::BLOCKS[$version][$ecc];
        $lengths = array_merge(array_fill(0, $b1, $d1), array_fill(0, $b2, $d2));
        $blocks = array_fill(0, count($lengths), []);
        $k = 0;
        for ($i = 0; $i < max($lengths); $i++) {
            foreach ($lengths as $b => $len) {
                if ($i < $len) {
                    $blocks[$b][] = $codewords[$k++];
                }
            }
        }
        $data = array_merge(...$blocks);

        $stream = '';
        foreach ($data as $cw) {
            $stream .= str_pad(decbin($cw), 8, '0', STR_PAD_LEFT);
        }
        if (substr($stream, 0, 4) !== '0100') {
            throw new RuntimeException('Not a byte-mode QR.');
        }
        $countBits = $version < 10 ? 8 : 16;
        $len = bindec(substr($stream, 4, $countBits));
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= chr(bindec(substr($stream, 4 + $countBits + 8 * $i, 8)));
        }

        return $out;
    }

    /** @return array{0: string, 1: int} */
    private static function matchFormat(int $read): array
    {
        foreach (['L' => 1, 'M' => 0, 'Q' => 3, 'H' => 2] as $level => $levelBits) {
            for ($mask = 0; $mask < 8; $mask++) {
                $data = ($levelBits << 3) | $mask;
                $rem = $data;
                for ($i = 0; $i < 10; $i++) {
                    $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
                }
                if (((($data << 10) | $rem) ^ 0x5412) === $read) {
                    return [$level, $mask];
                }
            }
        }
        throw new RuntimeException('Format information unreadable.');
    }

    private static function maskBit(int $mask, int $x, int $y): bool
    {
        // i = row (y), j = column (x), as in the standard.
        return match ($mask) {
            0 => ($y + $x) % 2 === 0,
            1 => $y % 2 === 0,
            2 => $x % 3 === 0,
            3 => ($y + $x) % 3 === 0,
            4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
            5 => (($y * $x) % 2) + (($y * $x) % 3) === 0,
            6 => ((($y * $x) % 2) + (($y * $x) % 3)) % 2 === 0,
            7 => ((($y + $x) % 2) + (($y * $x) % 3)) % 2 === 0,
        };
    }

    /** @return list<list<bool>> true where a module belongs to a function pattern or format/version area */
    private static function functionModules(int $size, int $version): array
    {
        $f = array_fill(0, $size, array_fill(0, $size, false));
        $mark = function (int $x0, int $y0, int $w, int $h) use (&$f, $size): void {
            for ($y = max(0, $y0); $y < min($size, $y0 + $h); $y++) {
                for ($x = max(0, $x0); $x < min($size, $x0 + $w); $x++) {
                    $f[$y][$x] = true;
                }
            }
        };
        $mark(0, 0, 9, 9);              // finder + separator + format (top-left)
        $mark($size - 8, 0, 8, 9);      // top-right finder + format row
        $mark(0, $size - 8, 9, 8);      // bottom-left finder + format column (incl. dark module)
        $pos = self::ALIGN[$version];
        foreach ($pos as $cy) {
            foreach ($pos as $cx) {
                if (! $f[$cy][$cx]) { // only finders are marked so far: skip the three overlapping them
                    $mark($cx - 2, $cy - 2, 5, 5);
                }
            }
        }
        $mark(6, 0, 1, $size);          // timing
        $mark(0, 6, $size, 1);
        if ($version >= 7) {
            $mark($size - 11, 0, 3, 6);
            $mark(0, $size - 11, 6, 3);
        }

        return $f;
    }

    /** @return array{0: int, 1: int, 2: list<list<int>>} */
    private static function pixels(string $png): array
    {
        if (substr($png, 0, 8) !== "\x89PNG\r\n\x1A\n") {
            throw new RuntimeException('Not a PNG.');
        }
        $pos = 8;
        $idat = '';
        $w = $h = 0;
        while ($pos < strlen($png)) {
            $len = unpack('N', substr($png, $pos, 4))[1];
            $type = substr($png, $pos + 4, 4);
            $body = substr($png, $pos + 8, $len);
            if (unpack('N', substr($png, $pos + 8 + $len, 4))[1] !== crc32($type.$body)) {
                throw new RuntimeException("Bad CRC in {$type}.");
            }
            if ($type === 'IHDR') {
                $hdr = unpack('Nw/Nh/Cdepth/Ccolor/Ccomp/Cfilter/Cinterlace', $body);
                if ($hdr['depth'] !== 8 || $hdr['color'] !== 0 || $hdr['interlace'] !== 0) {
                    throw new RuntimeException('Reader supports 8-bit greyscale, non-interlaced PNG only.');
                }
                [$w, $h] = [$hdr['w'], $hdr['h']];
            } elseif ($type === 'IDAT') {
                $idat .= $body;
            }
            $pos += 12 + $len;
        }
        $raw = gzuncompress($idat);
        $rows = [];
        for ($y = 0; $y < $h; $y++) {
            $line = substr($raw, $y * ($w + 1), $w + 1);
            if ($line[0] !== "\x00") {
                throw new RuntimeException('Reader supports PNG filter type 0 only.');
            }
            $rows[] = array_values(unpack('C*', substr($line, 1)));
        }

        return [$w, $h, $rows];
    }
}
