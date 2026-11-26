<?php

namespace App\Support\Qr;

use InvalidArgumentException;

/**
 * Minimal QR Code (ISO/IEC 18004) encoder: byte mode only, versions 1-10, all four error-correction levels.
 *
 * Task 10. Tickabo only ever encodes one kind of payload: the 43-character ticket credential (A6), which is
 * version 4 at level Q. This class exists so the ticket email can carry a QR image without adding a
 * composer dependency or requiring GD/Imagick on shared hosting. It is deterministic: the same payload and
 * level always produce the same matrix (the mask is chosen by the standard penalty rules, ties go to the
 * lowest mask number), so a QR rendered for the email is identical to one rendered from the account page value.
 *
 * Structure follows the standard: data codewords -> Reed-Solomon (GF(256), poly 0x11D) per block ->
 * interleave -> zigzag placement -> mask -> format/version information.
 */
final class QrEncoder
{
    public const ECC_L = 'L';
    public const ECC_M = 'M';
    public const ECC_Q = 'Q';
    public const ECC_H = 'H';

    /** Format-information bits for each level. */
    private const ECC_FORMAT_BITS = ['L' => 1, 'M' => 0, 'Q' => 3, 'H' => 2];

    /**
     * Per version and level: [ecc codewords per block, group-1 blocks, group-1 data codewords, group-2 blocks, group-2 data codewords].
     */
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

    private const ALIGNMENT = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
        6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    /** @var array<int,int> */
    private static array $exp = [];

    /** @var array<int,int> */
    private static array $log = [];

    /** @var list<list<bool>> */
    private array $modules = [];

    /** @var list<list<bool>> */
    private array $isFunction = [];

    private int $size = 0;

    /**
     * @return list<list<bool>> matrix[row][column], true = dark. No quiet zone.
     */
    public static function encode(string $data, string $ecc = self::ECC_Q, ?int $forceMask = null): array
    {
        if (! isset(self::ECC_FORMAT_BITS[$ecc])) {
            throw new InvalidArgumentException("Unknown QR error-correction level {$ecc}.");
        }
        if ($forceMask !== null && ($forceMask < 0 || $forceMask > 7)) {
            throw new InvalidArgumentException('QR mask must be 0-7.');
        }

        return (new self)->build($data, $ecc, $forceMask);
    }

    /**
     * Task 15: crisp inline SVG of a matrix from encode(): black modules on white with a 4-module quiet zone
     * (same quiet zone as QrPng). For web views; email keeps using QrPng (most mail apps drop inline SVG).
     *
     * @param  list<list<bool>>  $matrix
     */
    public static function svg(array $matrix, int $px = 240): string
    {
        $quiet = QrPng::QUIET_ZONE;
        $n = count($matrix) + 2 * $quiet;
        $path = '';
        foreach ($matrix as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $path .= 'M'.($x + $quiet).','.($y + $quiet).'h1v1h-1z';
                }
            }
        }

        return '<svg viewBox="0 0 '.$n.' '.$n.'" width="'.$px.'" height="'.$px.'" shape-rendering="crispEdges" role="img" aria-label="Ticket QR code">'
            .'<rect width="'.$n.'" height="'.$n.'" fill="#ffffff"/><path d="'.$path.'" fill="#000000"/></svg>';
    }

    /** @return list<list<bool>> */
    private function build(string $data, string $ecc, ?int $forceMask): array
    {
        $version = $this->pickVersion(strlen($data), $ecc);
        $this->size = $version * 4 + 17;
        $row = array_fill(0, $this->size, false);
        $this->modules = array_fill(0, $this->size, $row);
        $this->isFunction = array_fill(0, $this->size, $row);

        $this->drawFunctionPatterns($version);
        $this->drawCodewords($this->interleave($this->dataCodewords($data, $version, $ecc), $version, $ecc));

        $best = $forceMask;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $forceMask === null && $mask < 8; $mask++) {
            $this->applyMask($mask);
            $this->drawFormatBits($ecc, $mask);
            $penalty = $this->penalty();
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $best = $mask;
            }
            $this->applyMask($mask); // XOR again = undo
        }
        $this->applyMask($best);
        $this->drawFormatBits($ecc, $best);

        return $this->modules;
    }

    private function pickVersion(int $length, string $ecc): int
    {
        foreach (self::BLOCKS as $version => $levels) {
            [, $b1, $d1, $b2, $d2] = $levels[$ecc];
            $capacityBits = ($b1 * $d1 + $b2 * $d2) * 8;
            $countBits = $version < 10 ? 8 : 16;
            if (4 + $countBits + $length * 8 <= $capacityBits) {
                return $version;
            }
        }
        throw new InvalidArgumentException('QR payload too long for this encoder (versions 1-10).');
    }

    /** @return list<int> */
    private function dataCodewords(string $data, int $version, string $ecc): array
    {
        [, $b1, $d1, $b2, $d2] = self::BLOCKS[$version][$ecc];
        $capacityBits = ($b1 * $d1 + $b2 * $d2) * 8;

        $bits = [];
        $put = function (int $value, int $count) use (&$bits): void {
            for ($i = $count - 1; $i >= 0; $i--) {
                $bits[] = ($value >> $i) & 1;
            }
        };
        $put(0b0100, 4); // byte mode
        $put(strlen($data), $version < 10 ? 8 : 16);
        foreach (unpack('C*', $data) ?: [] as $byte) {
            $put($byte, 8);
        }
        $put(0, min(4, $capacityBits - count($bits))); // terminator
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }

        $codewords = [];
        foreach (array_chunk($bits, 8) as $byteBits) {
            $codewords[] = (int) bindec(implode('', $byteBits));
        }
        for ($pad = 0xEC; count($codewords) < $capacityBits / 8; $pad ^= 0xEC ^ 0x11) {
            $codewords[] = $pad;
        }

        return $codewords;
    }

    /**
     * @param  list<int>  $data
     * @return list<int>
     */
    private function interleave(array $data, int $version, string $ecc): array
    {
        [$eccLen, $b1, $d1, $b2, $d2] = self::BLOCKS[$version][$ecc];
        $generator = self::generator($eccLen);
        $blocks = [];
        $offset = 0;
        foreach ([[$b1, $d1], [$b2, $d2]] as [$count, $len]) {
            for ($i = 0; $i < $count; $i++) {
                $block = array_slice($data, $offset, $len);
                $offset += $len;
                $blocks[] = [$block, self::remainder($block, $generator)];
            }
        }

        $out = [];
        for ($i = 0, $max = max($d1, $d2); $i < $max; $i++) {
            foreach ($blocks as [$block]) {
                if ($i < count($block)) {
                    $out[] = $block[$i];
                }
            }
        }
        for ($i = 0; $i < $eccLen; $i++) {
            foreach ($blocks as [, $eccBlock]) {
                $out[] = $eccBlock[$i];
            }
        }

        return $out;
    }

    private function drawFunctionPatterns(int $version): void
    {
        $n = $this->size;
        for ($i = 0; $i < $n; $i++) { // timing
            $this->setFunction(6, $i, $i % 2 === 0);
            $this->setFunction($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$n - 4, 3], [3, $n - 4]] as [$cx, $cy]) { // finders + separators
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $n && $y >= 0 && $y < $n) {
                        $dist = max(abs($dx), abs($dy));
                        $this->setFunction($x, $y, $dist !== 2 && $dist !== 4);
                    }
                }
            }
        }
        $pos = self::ALIGNMENT[$version];
        $last = count($pos) - 1;
        foreach ($pos as $i => $cy) {
            foreach ($pos as $j => $cx) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue; // overlaps a finder
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->setFunction($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->drawFormatBits(self::ECC_L, 0); // reserve the format areas; overwritten after masking
        if ($version >= 7) {
            $rem = $version;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = ($version << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $dark = (($bits >> $i) & 1) === 1;
                $a = $n - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->setFunction($a, $b, $dark);
                $this->setFunction($b, $a, $dark);
            }
        }
    }

    private function drawFormatBits(string $ecc, int $mask): void
    {
        $data = (self::ECC_FORMAT_BITS[$ecc] << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = fn (int $i): bool => (($bits >> $i) & 1) === 1;
        $n = $this->size;

        for ($i = 0; $i <= 5; $i++) {
            $this->setFunction(8, $i, $bit($i));
        }
        $this->setFunction(8, 7, $bit(6));
        $this->setFunction(8, 8, $bit(7));
        $this->setFunction(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->setFunction(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->setFunction($n - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->setFunction(8, $n - 15 + $i, $bit($i));
        }
        $this->setFunction(8, $n - 8, true); // dark module
    }

    /** @param  list<int>  $codewords */
    private function drawCodewords(array $codewords): void
    {
        $n = $this->size;
        $total = count($codewords) * 8;
        $i = 0;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5; // skip the vertical timing column
            }
            $upward = (($right + 1) & 2) === 0;
            for ($vert = 0; $vert < $n; $vert++) {
                $y = $upward ? $n - 1 - $vert : $vert;
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    if (! $this->isFunction[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->isFunction[$y][$x]) {
                    continue;
                }
                $flip = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    7 => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
                };
                if ($flip) {
                    $this->modules[$y][$x] = ! $this->modules[$y][$x];
                }
            }
        }
    }

    /** Standard mask penalty (rules N1-N4). */
    private function penalty(): int
    {
        $n = $this->size;
        $m = $this->modules;
        $score = 0;
        $finderA = [true, false, true, true, true, false, true, false, false, false, false];
        $finderB = array_reverse($finderA);

        for ($pass = 0; $pass < 2; $pass++) { // rows, then columns
            for ($a = 0; $a < $n; $a++) {
                $line = [];
                for ($b = 0; $b < $n; $b++) {
                    $line[] = $pass === 0 ? $m[$a][$b] : $m[$b][$a];
                }
                $run = 1;
                for ($b = 1; $b <= $n; $b++) {
                    if ($b < $n && $line[$b] === $line[$b - 1]) {
                        $run++;

                        continue;
                    }
                    if ($run >= 5) {
                        $score += 3 + ($run - 5);
                    }
                    $run = 1;
                }
                for ($b = 0; $b + 11 <= $n; $b++) {
                    $window = array_slice($line, $b, 11);
                    if ($window === $finderA || $window === $finderB) {
                        $score += 40;
                    }
                }
            }
        }

        $dark = 0;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $dark += $m[$y][$x] ? 1 : 0;
                if ($y + 1 < $n && $x + 1 < $n) {
                    $c = $m[$y][$x];
                    if ($m[$y][$x + 1] === $c && $m[$y + 1][$x] === $c && $m[$y + 1][$x + 1] === $c) {
                        $score += 3;
                    }
                }
            }
        }
        $score += 10 * intdiv(abs($dark * 100 - 50 * $n * $n), 5 * $n * $n);

        return $score;
    }

    private function setFunction(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    /** @return list<int> generator polynomial coefficients (highest degree first, leading 1 omitted) */
    private static function generator(int $degree): array
    {
        self::tables();
        $poly = [1];
        for ($i = 0; $i < $degree; $i++) { // multiply by (x - a^i)
            $next = array_fill(0, count($poly) + 1, 0);
            foreach ($poly as $j => $c) {
                $next[$j] ^= $c;
                $next[$j + 1] ^= self::mul($c, self::$exp[$i]);
            }
            $poly = $next;
        }

        return array_slice($poly, 1);
    }

    /**
     * @param  list<int>  $data
     * @param  list<int>  $generator
     * @return list<int>
     */
    private static function remainder(array $data, array $generator): array
    {
        $rem = array_fill(0, count($generator), 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($rem);
            $rem[] = 0;
            foreach ($generator as $i => $g) {
                $rem[$i] ^= self::mul($g, $factor);
            }
        }

        return $rem;
    }

    private static function mul(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }

        return self::$exp[(self::$log[$a] + self::$log[$b]) % 255];
    }

    private static function tables(): void
    {
        if (self::$exp !== []) {
            return;
        }
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            self::$exp[$i] = $x;
            self::$log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
    }
}
