<?php

namespace App\Support;

use Closure;
use RuntimeException;

/**
 * Random, non-sequential public codes (EV-XXXXXX, OR-XXXXXXXXXX, TK-XXXXXXXXXX).
 * Display identifiers only: they are NOT secrets and never authorize anything.
 * Alphabet excludes look-alike characters (0/O, 1/I/L) so codes read well over the phone.
 */
final class PublicCode
{
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function generate(string $prefix, int $length): string
    {
        $max = strlen(self::ALPHABET) - 1;
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $prefix.'-'.$code;
    }

    /** Generates a code that $exists() reports as unused. The column's unique index is the final guard. */
    public static function unique(string $prefix, int $length, Closure $exists): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = self::generate($prefix, $length);
            if (! $exists($code)) {
                return $code;
            }
        }
        throw new RuntimeException("Could not allocate a unique {$prefix} code.");
    }

    public static function isValid(string $prefix, int $length, string $value): bool
    {
        return (bool) preg_match('/^'.preg_quote($prefix, '/').'-['.self::ALPHABET.']{'.$length.'}$/', $value);
    }
}
