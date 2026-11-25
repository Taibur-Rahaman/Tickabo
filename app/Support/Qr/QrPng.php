<?php

namespace App\Support\Qr;

use RuntimeException;

/**
 * Renders a QrEncoder matrix as a black-on-white PNG (8-bit greyscale, 4-module quiet zone).
 * Needs only ext-zlib (gzcompress); no GD or Imagick, so it works on any shared host.
 */
final class QrPng
{
    public const QUIET_ZONE = 4;

    /** PNG bytes for $data. Deterministic: same input, same bytes. */
    public static function render(string $data, int $scale = 8, string $ecc = QrEncoder::ECC_Q): string
    {
        return self::fromMatrix(QrEncoder::encode($data, $ecc), $scale);
    }

    /** @param  list<list<bool>>  $matrix */
    public static function fromMatrix(array $matrix, int $scale = 8): string
    {
        if (! function_exists('gzcompress')) {
            throw new RuntimeException('ext-zlib is required to render QR images.');
        }
        $scale = max(1, $scale);
        $modules = count($matrix) + 2 * self::QUIET_ZONE;
        $px = $modules * $scale;

        $raw = '';
        for ($my = 0; $my < $modules; $my++) {
            $line = '';
            for ($mx = 0; $mx < $modules; $mx++) {
                $y = $my - self::QUIET_ZONE;
                $x = $mx - self::QUIET_ZONE;
                $dark = $y >= 0 && $x >= 0 && $y < count($matrix) && $x < count($matrix) && $matrix[$y][$x];
                $line .= str_repeat($dark ? "\x00" : "\xFF", $scale);
            }
            $raw .= str_repeat("\x00".$line, $scale); // filter type 0 (None) per scanline
        }

        return "\x89PNG\r\n\x1A\n"
            .self::chunk('IHDR', pack('NNCCCCC', $px, $px, 8, 0, 0, 0, 0))
            .self::chunk('IDAT', gzcompress($raw, 9))
            .self::chunk('IEND', '');
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }
}
