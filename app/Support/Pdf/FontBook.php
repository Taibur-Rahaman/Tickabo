<?php

namespace App\Support\Pdf;

use InvalidArgumentException;

/**
 * Brief I: the faces the ticket is drawn in, and the one place text is measured and turned into glyphs.
 *
 * The ticket used to be drawn twice: as HTML in whatever fonts the browser had (Georgia, Arial, Courier New)
 * and as a PDF in the standard Helvetica. Two engines, two sets of metrics, two results. Now every face is a
 * font that ships in the repo (Fonts\*), and BOTH outputs take their glyphs from here: the PDF embeds the
 * subset of each face it used, and the on-screen ticket draws the very same outlines as SVG paths
 * (OpenTypeFont::outline). Same glyph ids, same advances, same line breaks, on every device, with no font
 * installed anywhere and nothing fetched.
 *
 * - Latin faces cover Windows-1252, exactly what the standard PDF fonts could draw before; a character that
 *   is neither there nor Bengali still becomes '?'.
 * - A stretch of Bengali inside any face is drawn with Hind Siliguri (Regular, or Bold for a bold face),
 *   shaped by BengaliShaper, as PdfDocument has always done.
 * - No kerning and no ligatures: a glyph's place is the sum of the advances before it, in both outputs.
 *
 * Presentation only. Holds no ticket data.
 */
final class FontBook
{
    public const SANS = 'sans';

    public const SANS_BOLD = 'sans-bold';

    public const MONO_BOLD = 'mono-bold';

    public const SERIF = 'serif';

    public const SERIF_ITALIC = 'serif-italic';

    public const SERIF_BOLD_ITALIC = 'serif-bold-italic';

    public const BENGALI = 'bengali';

    public const BENGALI_BOLD = 'bengali-bold';

    /**
     * face => [class holding the packed font, PDF resource name, PostScript name, stem width, italic angle,
     * bold (which Hind Siliguri weight draws its Bengali)]. F1-F4 are PdfDocument's own names (Helvetica, listed
     * only on pages that use it, and the two Hind Siliguri weights), so the Bengali faces keep their F3 / F4.
     */
    private const FACES = [
        self::SANS => [Fonts\TicketSansRegular::class, 'F5', 'TickaboSans-Regular', 88, 0, false],
        self::SANS_BOLD => [Fonts\TicketSansBold::class, 'F6', 'TickaboSans-Bold', 140, 0, true],
        self::MONO_BOLD => [Fonts\TicketMonoBold::class, 'F7', 'TickaboMono-Bold', 140, 0, true],
        self::SERIF => [Fonts\TicketSerifRegular::class, 'F8', 'TickaboSerif-Regular', 88, 0, false],
        self::SERIF_ITALIC => [Fonts\TicketSerifItalic::class, 'F9', 'TickaboSerif-Italic', 88, -12, false],
        self::SERIF_BOLD_ITALIC => [Fonts\TicketSerifBoldItalic::class, 'F10', 'TickaboSerif-BoldItalic', 140, -12, true],
        self::BENGALI => [Fonts\HindSiliguriRegular::class, 'F3', 'HindSiliguri-Regular', 80, 0, false],
        self::BENGALI_BOLD => [Fonts\HindSiliguriBold::class, 'F4', 'HindSiliguri-Bold', 140, 0, true],
    ];

    /** @var array<string, OpenTypeFont> */
    private static array $fonts = [];

    /** @var array<string, BengaliShaper> */
    private static array $shapers = [];

    /** @var array<string, list<array{face: string, text: string, glyphs: list<array{0: int, 1: int, 2: int, 3: int}>, units: int}>> */
    private static array $shaped = [];

    /** @return list<string> every face, Latin first */
    public static function faces(): array
    {
        return array_keys(self::FACES);
    }

    public static function font(string $face): OpenTypeFont
    {
        return self::$fonts[$face] ??= OpenTypeFont::fromPacked(constant(self::definition($face)[0].'::DATA'));
    }

    /** @return array{0: class-string, 1: string, 2: string, 3: int, 4: int, 5: bool} */
    public static function definition(string $face): array
    {
        return self::FACES[$face] ?? throw new InvalidArgumentException("Unknown face: {$face}");
    }

    public static function isBold(string $face): bool
    {
        return self::definition($face)[5];
    }

    /**
     * $text as runs of glyphs, in order. Each run is one font: the face itself, or Hind Siliguri for a
     * stretch of Bengali. A glyph is [glyph id, advance, x offset, y offset] in that font's units (offsets
     * are non-zero only for Bengali marks). `units` is the run's total advance.
     *
     * @return list<array{face: string, text: string, glyphs: list<array{0: int, 1: int, 2: int, 3: int}>, units: int}>
     */
    public static function shape(string $text, string $face): array
    {
        $key = $face."\0".$text;
        if (isset(self::$shaped[$key])) {
            return self::$shaped[$key];
        }
        if (count(self::$shaped) > 4000) {
            self::$shaped = []; // a long-running worker never grows this without bound
        }
        $runs = [];
        foreach (self::split($text, $face) as [$bengali, $part]) {
            $runFace = $bengali ? (self::isBold($face) ? self::BENGALI_BOLD : self::BENGALI) : $face;
            $glyphs = $bengali ? self::shaper($runFace)->shape($part) : self::latin($part, $face);
            $runs[] = ['face' => $runFace, 'text' => $part, 'glyphs' => $glyphs, 'units' => (int) array_sum(array_column($glyphs, 1))];
        }

        return self::$shaped[$key] = $runs;
    }

    /** Width of $text in points. $spacing (letter-spacing) is added after every glyph that advances but the last. */
    public static function width(string $text, string $face, float $size, float $spacing = 0.0): float
    {
        $width = 0.0;
        $advancing = 0;
        foreach (self::shape($text, $face) as $run) {
            $width += $run['units'] * $size / self::font($run['face'])->unitsPerEm;
            if ($spacing !== 0.0) {
                foreach ($run['glyphs'] as $glyph) {
                    $advancing += $glyph[1] > 0 ? 1 : 0;
                }
            }
        }

        return $width + $spacing * max(0, $advancing - 1);
    }

    /**
     * Splits text into lines no wider than $maxWidth, breaking at spaces; a single word that is too long is
     * cut, never through a Bengali syllable. Line breaks in the text are kept.
     *
     * @return list<string>
     */
    public static function wrap(string $text, string $face, float $size, float $maxWidth, float $spacing = 0.0): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;
                if (self::width($candidate, $face, $size, $spacing) <= $maxWidth) {
                    $line = $candidate;

                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                while (self::width($word, $face, $size, $spacing) > $maxWidth && mb_strlen($word) > 1) {
                    $cut = mb_strlen($word) - 1;
                    while ($cut > 1 && self::width(mb_substr($word, 0, $cut), $face, $size, $spacing) > $maxWidth) {
                        $cut--;
                    }
                    $head = PdfDocument::head($word, $cut);
                    $head = $head === '' ? mb_substr($word, 0, $cut) : $head;
                    $lines[] = $head;
                    $word = mb_substr($word, mb_strlen($head));
                }
                $line = $word;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /** $text, or $text cut with an ellipsis so that it is no wider than $maxWidth. */
    public static function fit(string $text, string $face, float $size, float $maxWidth, float $spacing = 0.0): string
    {
        if (self::width($text, $face, $size, $spacing) <= $maxWidth) {
            return $text;
        }
        $cut = mb_strlen($text);
        while ($cut > 1 && self::width(rtrim(PdfDocument::head($text, $cut)).'…', $face, $size, $spacing) > $maxWidth) {
            $cut--;
        }

        return rtrim(PdfDocument::head($text, $cut)).'…';
    }

    private static function shaper(string $face): BengaliShaper
    {
        return self::$shapers[$face] ??= new BengaliShaper(self::font($face));
    }

    /**
     * One glyph per character from the face's own character map. Line breaks and tabs are spaces, the soft
     * hyphen is not drawn, and a character the face does not have becomes '?', as it always did.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: int}>
     */
    private static function latin(string $text, string $face): array
    {
        $font = self::font($face);
        $glyphs = [];
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            if ($cp === 0xAD) {
                continue;
            }
            if ($cp === 0x09 || $cp === 0x0A || $cp === 0x0D) {
                $cp = 0x20;
            }
            $glyph = $font->glyph((int) $cp) ?? $font->glyph(0x3F) ?? 0;
            $glyphs[] = [$glyph, $font->advance($glyph), 0, 0];
        }

        return $glyphs;
    }

    /**
     * Stretches of Bengali (Bengali-block characters and danda that Hind Siliguri has a glyph for, plus a
     * ZWNJ / ZWJ / dotted circle touching one) and everything else. The same rule as PdfDocument::runs().
     *
     * @return list<array{0: bool, 1: string}> [is Bengali, text]
     */
    private static function split(string $text, string $face): array
    {
        if (preg_match('/[\x{0964}\x{0965}\x{0980}-\x{09FF}]/u', $text) !== 1) {
            return $text === '' ? [] : [[false, $text]];
        }
        $font = self::font(self::isBold($face) ? self::BENGALI_BOLD : self::BENGALI);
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
}
