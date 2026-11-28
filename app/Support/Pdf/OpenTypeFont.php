<?php

namespace App\Support\Pdf;

use RuntimeException;

/**
 * Reads the parts of a TrueType font that PdfDocument needs to draw shaped Unicode text: the character map,
 * advance widths, glyph classes (GDEF), the substitution and positioning lookups (GSUB / GPOS) and the glyph
 * outlines, which it can copy into a smaller font program for embedding.
 *
 * Phase 4 (Bengali in the PDF entry pass). Written for the bundled Hind Siliguri subset, so it understands
 * the table formats that font uses and nothing else:
 *  - GSUB: single (1), ligature (4) and chaining-context format 3 (6) substitutions, also through extension (7);
 *  - GPOS: mark-to-base (4) and mark-to-mark (6) attachment, also through extension (9);
 *  - every lookup must have lookup flag 0, because the shaper never skips glyphs while matching.
 * Anything else throws instead of being ignored: a font this class cannot read fully must never be drawn
 * half-shaped. Pure PHP, no extension beyond what PdfDocument already needs.
 */
final class OpenTypeFont
{
    public readonly int $glyphCount;

    public readonly int $unitsPerEm;

    public readonly int $ascent;

    public readonly int $descent;

    public readonly int $capHeight;

    /** @var array{0: int, 1: int, 2: int, 3: int} xMin, yMin, xMax, yMax */
    public readonly array $bbox;

    /** @var array<string, array{0: int, 1: int}> table tag => offset, length */
    private array $tables = [];

    /** @var array<int, int> code point => glyph id */
    private array $cmap = [];

    /** @var array<int, int> glyph id => GDEF class (1 base, 2 ligature, 3 mark) */
    private array $classes = [];

    /** @var array<string, array<int, array{type: int, subtables: list<array<string, mixed>>}>> */
    private array $lookups = ['GSUB' => [], 'GPOS' => []];

    private int $hMetrics;

    public function __construct(private readonly string $data)
    {
        if (strlen($data) < 12 || $this->u32(0) !== 0x00010000) {
            throw new RuntimeException('Not a TrueType font.');
        }
        for ($i = 0, $n = $this->u16(4); $i < $n; $i++) {
            $record = 12 + 16 * $i;
            $this->tables[substr($data, $record, 4)] = [$this->u32($record + 8), $this->u32($record + 12)];
        }
        $head = $this->table('head');
        $hhea = $this->table('hhea');
        $this->unitsPerEm = $this->u16($head + 18);
        $this->bbox = [$this->s16($head + 36), $this->s16($head + 38), $this->s16($head + 40), $this->s16($head + 42)];
        $this->ascent = $this->s16($hhea + 4);
        $this->descent = $this->s16($hhea + 6);
        $this->hMetrics = $this->u16($hhea + 34);
        $this->glyphCount = $this->u16($this->table('maxp') + 4);
        $os2 = $this->tables['OS/2'] ?? null;
        $this->capHeight = $os2 !== null && $os2[1] >= 90 && $this->u16($os2[0]) >= 2 ? $this->s16($os2[0] + 88) : $this->ascent;
        $this->readCmap();
        if (isset($this->tables['GDEF']) && ($classDef = $this->u16($this->tables['GDEF'][0] + 4)) !== 0) {
            $this->classes = $this->classDef($this->tables['GDEF'][0] + $classDef);
        }
    }

    /** The font program stored as base64 of raw-deflated bytes (how the bundled fonts are kept in the repo). */
    public static function fromPacked(string $base64): self
    {
        $raw = base64_decode((string) preg_replace('/\s+/', '', $base64), true);
        $data = $raw === false ? false : @gzinflate($raw);
        if ($data === false) {
            throw new RuntimeException('Bundled font data is damaged.');
        }

        return new self($data);
    }

    /** Glyph id for a code point, or null when the font has no glyph for it. */
    public function glyph(int $codepoint): ?int
    {
        return $this->cmap[$codepoint] ?? null;
    }

    /** Advance width in font units. */
    public function advance(int $glyph): int
    {
        return $this->u16($this->table('hmtx') + 4 * min($glyph, $this->hMetrics - 1));
    }

    public function isMark(int $glyph): bool
    {
        return ($this->classes[$glyph] ?? 0) === 3;
    }

    /**
     * The features of one script's default language system.
     *
     * @param  'GSUB'|'GPOS'  $table
     * @return array<string, list<int>> feature tag => lookup indices
     */
    public function features(string $table, string $script): array
    {
        $base = $this->table($table);
        $scripts = $base + $this->u16($base + 4);
        $features = $base + $this->u16($base + 6);
        for ($i = 0, $n = $this->u16($scripts); $i < $n; $i++) {
            $record = $scripts + 2 + 6 * $i;
            if (substr($this->data, $record, 4) !== $script) {
                continue;
            }
            $scriptTable = $scripts + $this->u16($record + 4);
            if (($default = $this->u16($scriptTable)) === 0) {
                return [];
            }
            $langSys = $scriptTable + $default;
            $out = [];
            for ($f = 0, $count = $this->u16($langSys + 4); $f < $count; $f++) {
                $record = $features + 2 + 6 * $this->u16($langSys + 6 + 2 * $f);
                $feature = $features + $this->u16($record + 4);
                $tag = substr($this->data, $record, 4);
                for ($l = 0, $lookups = $this->u16($feature + 2); $l < $lookups; $l++) {
                    $out[$tag][] = $this->u16($feature + 4 + 2 * $l);
                }
            }

            return $out;
        }

        return [];
    }

    /**
     * The characters each glyph stands for, for a PDF's glyph-to-text map: its own character if it has one,
     * else the characters of the glyphs a ligature is made of, else those of the glyph it replaces.
     *
     * @return array<int, list<int>> glyph id => code points
     */
    public function characters(): array
    {
        $map = [];
        $cmap = $this->cmap;
        ksort($cmap);
        foreach ($cmap as $codepoint => $glyph) {
            $map[$glyph] ??= [$codepoint];
        }
        $gsub = $this->tables['GSUB'][0] ?? null;
        $count = $gsub === null ? 0 : $this->u16($gsub + $this->u16($gsub + 8));
        do {
            $before = count($map);
            for ($index = 0; $index < $count; $index++) {
                $lookup = $this->lookup('GSUB', $index);
                foreach ($lookup['subtables'] as $subtable) {
                    foreach ($subtable['map'] ?? [] as $from => $to) {
                        if (isset($map[$from]) && ! isset($map[$to])) {
                            $map[$to] = $map[$from];
                        }
                    }
                    foreach ($subtable['ligatures'] ?? [] as $first => $ligatures) {
                        foreach ($ligatures as [$rest, $ligature]) {
                            $parts = array_map(fn (int $g) => $map[$g] ?? null, [$first, ...$rest]);
                            if (! isset($map[$ligature]) && ! in_array(null, $parts, true)) {
                                $map[$ligature] = array_merge(...$parts);
                            }
                        }
                    }
                }
            }
        } while (count($map) > $before);

        return $map;
    }

    /**
     * One lookup, parsed. Subtable shapes:
     *  GSUB 1: ['map' => [glyph => glyph]]
     *  GSUB 4: ['ligatures' => [first glyph => list<[list<int> other components, int ligature]>]]
     *  GSUB 6: ['back' => list<set>, 'input' => list<set>, 'ahead' => list<set>, 'records' => list<[int sequence index, int lookup]>]
     *  GPOS 4, 6: ['marks' => [glyph => [class, x, y]], 'bases' => [glyph => [class => [x, y]]]]
     * A "set" is a coverage table as [glyph => true].
     *
     * @param  'GSUB'|'GPOS'  $table
     * @return array{type: int, subtables: list<array<string, mixed>>}
     */
    public function lookup(string $table, int $index): array
    {
        return $this->lookups[$table][$index] ??= $this->readLookup($table, $index);
    }

    /**
     * A TrueType font program with the outlines of the given glyphs only (plus the parts composite glyphs
     * are built from). Glyph ids stay the same, so text written with the full font's ids still draws. It holds
     * the six tables a PDF CIDFontType2 needs: glyf, head, hhea, hmtx, loca, maxp.
     *
     * @param  list<int>  $glyphs
     */
    public function subset(array $glyphs): string
    {
        $glyf = $this->table('glyf');
        $loca = $this->table('loca');
        $long = $this->s16($this->table('head') + 50) === 1;
        $offset = fn (int $g): int => $long ? $this->u32($loca + 4 * $g) : 2 * $this->u16($loca + 2 * $g);
        $outline = fn (int $g): string => substr($this->data, $glyf + $offset($g), $offset($g + 1) - $offset($g));

        $keep = [0 => true];
        $queue = array_values(array_filter($glyphs, fn (int $g) => $g > 0 && $g < $this->glyphCount));
        while ($queue !== []) {
            $g = array_pop($queue);
            if (isset($keep[$g])) {
                continue;
            }
            $keep[$g] = true;
            $bytes = $outline($g);
            if (strlen($bytes) < 10 || ord($bytes[0]) < 0x80) {
                continue; // empty or simple glyph
            }
            // Composite glyph: follow its component records.
            $pos = 10;
            do {
                $flags = (ord($bytes[$pos]) << 8) | ord($bytes[$pos + 1]);
                $queue[] = (ord($bytes[$pos + 2]) << 8) | ord($bytes[$pos + 3]);
                $pos += 4 + (($flags & 0x0001) ? 4 : 2) + (($flags & 0x0008) ? 2 : (($flags & 0x0040) ? 4 : (($flags & 0x0080) ? 8 : 0)));
            } while ($flags & 0x0020);
        }

        $newGlyf = '';
        $newLoca = '';
        for ($g = 0; $g < $this->glyphCount; $g++) {
            $newLoca .= pack('N', strlen($newGlyf));
            if (isset($keep[$g])) {
                $bytes = $outline($g);
                $newGlyf .= $bytes.str_repeat("\0", (4 - strlen($bytes) % 4) % 4);
            }
        }
        $newLoca .= pack('N', strlen($newGlyf));

        $head = substr($this->data, $this->table('head'), $this->tables['head'][1]);
        $head = substr_replace($head, "\0\0\0\0", 8, 4);  // checkSumAdjustment, filled in below
        $head = substr_replace($head, "\0\1", 50, 2);     // indexToLocFormat: long offsets
        $tables = [
            'glyf' => $newGlyf, 'head' => $head, 'hhea' => $this->raw('hhea'),
            'hmtx' => $this->raw('hmtx'), 'loca' => $newLoca, 'maxp' => $this->raw('maxp'),
        ];

        $checksum = function (string $bytes): int {
            $sum = 0;
            foreach (unpack('N*', $bytes.str_repeat("\0", (4 - strlen($bytes) % 4) % 4)) ?: [] as $word) {
                $sum = ($sum + $word) & 0xFFFFFFFF;
            }

            return $sum;
        };
        $directory = pack('Nnnnn', 0x00010000, 6, 64, 2, 32);
        $body = '';
        $at = 12 + 16 * count($tables);
        $headAt = 0;
        foreach ($tables as $tag => $bytes) {
            if ($tag === 'head') {
                $headAt = $at + strlen($body);
            }
            $directory .= $tag.pack('NNN', $checksum($bytes), $at + strlen($body), strlen($bytes));
            $body .= $bytes.str_repeat("\0", (4 - strlen($bytes) % 4) % 4);
        }
        $font = $directory.$body;

        return substr_replace($font, pack('N', (0xB1B0AFBA - $checksum($font)) & 0xFFFFFFFF), $headAt + 8, 4);
    }

    private function readCmap(): void
    {
        $cmap = $this->table('cmap');
        $best = null;
        for ($i = 0, $n = $this->u16($cmap + 2); $i < $n; $i++) {
            $record = $cmap + 4 + 8 * $i;
            $platform = $this->u16($record);
            $encoding = $this->u16($record + 2);
            $subtable = $cmap + $this->u32($record + 4);
            $format = $this->u16($subtable);
            $unicode = $platform === 0 || ($platform === 3 && ($encoding === 1 || $encoding === 10));
            if ($unicode && ($format === 12 || ($format === 4 && $best === null))) {
                $best = $subtable;
            }
        }
        if ($best === null) {
            throw new RuntimeException('Font has no Unicode character map.');
        }
        if ($this->u16($best) === 12) {
            for ($i = 0, $n = $this->u32($best + 12); $i < $n; $i++) {
                $group = $best + 16 + 12 * $i;
                for ($cp = $this->u32($group), $end = $this->u32($group + 4), $g = $this->u32($group + 8); $cp <= $end; $cp++, $g++) {
                    $this->cmap[$cp] = $g;
                }
            }

            return;
        }
        $segments = $this->u16($best + 6) >> 1;
        $ends = $best + 14;
        $starts = $ends + 2 * $segments + 2;
        $deltas = $starts + 2 * $segments;
        $ranges = $deltas + 2 * $segments;
        for ($i = 0; $i < $segments; $i++) {
            $start = $this->u16($starts + 2 * $i);
            $end = $this->u16($ends + 2 * $i);
            $delta = $this->u16($deltas + 2 * $i);
            $range = $this->u16($ranges + 2 * $i);
            for ($cp = $start; $cp <= $end && $cp !== 0xFFFF; $cp++) {
                $g = $range === 0 ? $cp : $this->u16($ranges + 2 * $i + $range + 2 * ($cp - $start));
                if ($range === 0 || $g !== 0) {
                    $g = ($g + $delta) & 0xFFFF;
                }
                if ($g !== 0) {
                    $this->cmap[$cp] = $g;
                }
            }
        }
    }

    /** @return array{type: int, subtables: list<array<string, mixed>>} */
    private function readLookup(string $table, int $index): array
    {
        $base = $this->table($table);
        $list = $base + $this->u16($base + 8);
        if ($index >= $this->u16($list)) {
            throw new RuntimeException("{$table} lookup {$index} does not exist.");
        }
        $lookup = $list + $this->u16($list + 2 + 2 * $index);
        $type = $this->u16($lookup);
        if ($this->u16($lookup + 2) !== 0) {
            throw new RuntimeException("{$table} lookup {$index} uses lookup flags, which this shaper does not support.");
        }
        $extension = $table === 'GSUB' ? 7 : 9;
        $subtables = [];
        for ($i = 0, $n = $this->u16($lookup + 4); $i < $n; $i++) {
            $at = $lookup + $this->u16($lookup + 6 + 2 * $i);
            $kind = $type;
            if ($kind === $extension) {
                $kind = $this->u16($at + 2);
                $at += $this->u32($at + 4);
            }
            $subtables[] = [$kind, $at];
        }
        $kinds = array_unique(array_column($subtables, 0));
        if (count($kinds) !== 1) {
            throw new RuntimeException("{$table} lookup {$index} mixes subtable types.");
        }
        $read = match ($table.$kinds[0]) {
            'GSUB1' => $this->singleSubst(...),
            'GSUB4' => $this->ligatureSubst(...),
            'GSUB6' => $this->chainSubst(...),
            'GPOS4', 'GPOS6' => $this->markAttachment(...),
            default => throw new RuntimeException("{$table} lookup type {$kinds[0]} is not supported."),
        };

        return ['type' => $kinds[0], 'subtables' => array_map(fn (array $s) => $read($s[1]), $subtables)];
    }

    /** @return array{map: array<int, int>} */
    private function singleSubst(int $at): array
    {
        $coverage = array_keys($this->coverage($at + $this->u16($at + 2)));
        $map = [];
        foreach ($coverage as $i => $glyph) {
            $map[$glyph] = match ($this->u16($at)) {
                1 => ($glyph + $this->u16($at + 4)) & 0xFFFF,
                2 => $this->u16($at + 6 + 2 * $i),
                default => throw new RuntimeException('Unsupported single substitution format.'),
            };
        }

        return ['map' => $map];
    }

    /** @return array{ligatures: array<int, list<array{0: list<int>, 1: int}>>} */
    private function ligatureSubst(int $at): array
    {
        if ($this->u16($at) !== 1) {
            throw new RuntimeException('Unsupported ligature substitution format.');
        }
        $ligatures = [];
        foreach (array_keys($this->coverage($at + $this->u16($at + 2))) as $i => $first) {
            $set = $at + $this->u16($at + 6 + 2 * $i);
            for ($l = 0, $n = $this->u16($set); $l < $n; $l++) {
                $ligature = $set + $this->u16($set + 2 + 2 * $l);
                $rest = [];
                for ($c = 0, $count = $this->u16($ligature + 2) - 1; $c < $count; $c++) {
                    $rest[] = $this->u16($ligature + 4 + 2 * $c);
                }
                $ligatures[$first][] = [$rest, $this->u16($ligature)];
            }
        }

        return ['ligatures' => $ligatures];
    }

    /** @return array{back: list<array<int, true>>, input: list<array<int, true>>, ahead: list<array<int, true>>, records: list<array{0: int, 1: int}>} */
    private function chainSubst(int $at): array
    {
        if ($this->u16($at) !== 3) {
            throw new RuntimeException('Unsupported chaining context format.');
        }
        $pos = $at + 2;
        $out = [];
        foreach (['back', 'input', 'ahead'] as $part) {
            $out[$part] = [];
            for ($i = 0, $n = $this->u16($pos); $i < $n; $i++) {
                $out[$part][] = $this->coverage($at + $this->u16($pos + 2 + 2 * $i));
            }
            $pos += 2 + 2 * $n;
        }
        $out['records'] = [];
        for ($i = 0, $n = $this->u16($pos); $i < $n; $i++) {
            $out['records'][] = [$this->u16($pos + 2 + 4 * $i), $this->u16($pos + 4 + 4 * $i)];
        }
        if ($out['input'] === []) {
            throw new RuntimeException('Chaining context without input.');
        }

        return $out;
    }

    /**
     * Mark-to-base and mark-to-mark attachment share one layout: a coverage + array of marks (class, anchor)
     * and a coverage + array of attachment targets (one anchor per mark class).
     *
     * @return array{marks: array<int, array{0: int, 1: int, 2: int}>, bases: array<int, array<int, array{0: int, 1: int}>>}
     */
    private function markAttachment(int $at): array
    {
        if ($this->u16($at) !== 1) {
            throw new RuntimeException('Unsupported mark attachment format.');
        }
        $classes = $this->u16($at + 6);
        $markArray = $at + $this->u16($at + 8);
        $baseArray = $at + $this->u16($at + 10);
        $marks = [];
        foreach (array_keys($this->coverage($at + $this->u16($at + 2))) as $i => $glyph) {
            $record = $markArray + 2 + 4 * $i;
            $marks[$glyph] = [$this->u16($record), ...$this->anchor($markArray + $this->u16($record + 2))];
        }
        $bases = [];
        foreach (array_keys($this->coverage($at + $this->u16($at + 4))) as $i => $glyph) {
            $bases[$glyph] = [];
            for ($class = 0; $class < $classes; $class++) {
                if (($anchor = $this->u16($baseArray + 2 + 2 * ($i * $classes + $class))) !== 0) {
                    $bases[$glyph][$class] = $this->anchor($baseArray + $anchor);
                }
            }
        }

        return ['marks' => $marks, 'bases' => $bases];
    }

    /** @return array{0: int, 1: int} x, y in font units (device and variation adjustments are not used) */
    private function anchor(int $at): array
    {
        return [$this->s16($at + 2), $this->s16($at + 4)];
    }

    /** @return array<int, true> glyph => true, in coverage-index order */
    private function coverage(int $at): array
    {
        $out = [];
        $format = $this->u16($at);
        if ($format === 1) {
            for ($i = 0, $n = $this->u16($at + 2); $i < $n; $i++) {
                $out[$this->u16($at + 4 + 2 * $i)] = true;
            }
        } elseif ($format === 2) {
            for ($i = 0, $n = $this->u16($at + 2); $i < $n; $i++) {
                for ($g = $this->u16($at + 4 + 6 * $i), $end = $this->u16($at + 6 + 6 * $i); $g <= $end; $g++) {
                    $out[$g] = true;
                }
            }
        } else {
            throw new RuntimeException('Unsupported coverage format.');
        }

        return $out;
    }

    /** @return array<int, int> glyph => class */
    private function classDef(int $at): array
    {
        $out = [];
        $format = $this->u16($at);
        if ($format === 1) {
            for ($i = 0, $start = $this->u16($at + 2), $n = $this->u16($at + 4); $i < $n; $i++) {
                $out[$start + $i] = $this->u16($at + 6 + 2 * $i);
            }
        } elseif ($format === 2) {
            for ($i = 0, $n = $this->u16($at + 2); $i < $n; $i++) {
                for ($g = $this->u16($at + 4 + 6 * $i), $end = $this->u16($at + 6 + 6 * $i); $g <= $end; $g++) {
                    $out[$g] = $this->u16($at + 8 + 6 * $i);
                }
            }
        } else {
            throw new RuntimeException('Unsupported class definition format.');
        }

        return $out;
    }

    private function table(string $tag): int
    {
        return ($this->tables[$tag] ?? throw new RuntimeException("Font has no {$tag} table."))[0];
    }

    private function raw(string $tag): string
    {
        return substr($this->data, $this->table($tag), $this->tables[$tag][1]);
    }

    private function u16(int $at): int
    {
        return (ord($this->data[$at]) << 8) | ord($this->data[$at + 1]);
    }

    private function s16(int $at): int
    {
        $v = $this->u16($at);

        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }

    private function u32(int $at): int
    {
        return ($this->u16($at) << 16) | $this->u16($at + 2);
    }
}
