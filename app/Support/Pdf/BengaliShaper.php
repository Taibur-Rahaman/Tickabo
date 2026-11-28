<?php

namespace App\Support\Pdf;

use RuntimeException;

/**
 * Turns Bengali text into positioned glyphs of one OpenTypeFont, the way a browser would draw it.
 *
 * Phase 4 (Bengali in the PDF entry pass). Bengali cannot be drawn one character = one glyph: letters join
 * into conjuncts (ক + ্ + ষ = ক্ষ), some vowel signs are written before the consonant they follow (কি), others
 * are in two halves around it (কো), র + ্ becomes a reph above the next letter, and marks are placed by anchor
 * points. This class follows the OpenType Bengali ("bng2") shaping model and applies the font's own GSUB and
 * GPOS data, step by step:
 *
 *  1. normalise: split two-part vowel signs, put nukta before hasanta, compose য + ় ;
 *  2. cut the text into syllables;
 *  3. inside each syllable find the base consonant and reorder (pre-base vowel signs to the front, ...);
 *  4. apply the basic features one after another: nukt, akhn, rphf, blwf, half, pstf, vatu, cjct;
 *  5. final reordering: move the reph and the pre-base vowel signs to their final place;
 *  6. apply the presentation features together: init, pres, abvs, blws, psts, haln;
 *  7. attach marks with GPOS: abvm, blwm.
 *
 * The rules (categories, syllable grammar, reordering, which glyphs a lookup may see) mirror HarfBuzz's Indic
 * shaper, which browsers use, and the output was compared with HarfBuzz glyph for glyph (see
 * docs/OPEN_DECISIONS.md, Task 19 / Phase 4). A font with a feature outside the lists above is refused:
 * it would need rules this class does not have.
 */
final class BengaliShaper
{
    // Character categories.
    private const X = 0;      // anything else

    private const C = 1;      // consonant

    private const V = 2;      // independent vowel

    private const N = 3;      // nukta

    private const H = 4;      // hasanta (virama)

    private const ZWNJ = 5;

    private const ZWJ = 6;

    private const M = 7;      // vowel sign

    private const SM = 8;     // candrabindu, anusvara, visarga

    private const PLACEHOLDER = 10; // digits and other letter-like bases

    private const DOTTED_CIRCLE = 11;

    private const RA = 15;

    private const SYMBOL = 17;

    // Visual positions inside a syllable, left to right.
    private const POS_START = 0;

    private const POS_RA_TO_BECOME_REPH = 1;

    private const POS_PRE_M = 2;

    private const POS_PRE_C = 3;

    private const POS_BASE_C = 4;

    private const POS_BELOW_C = 8;

    private const POS_AFTER_SUB = 9;

    private const POS_POST_C = 11;

    private const POS_AFTER_POST = 12;

    private const POS_SMVD = 13;

    private const POS_END = 14;

    // Feature masks. Features applied to the whole text use GLOBAL; the others only where reordering says so.
    private const GLOBAL = 1;

    private const RPHF = 2;

    private const BLWF = 4;

    private const HALF = 8;

    private const PSTF = 16;

    private const INIT = 32;

    private const BASIC_FEATURES = ['nukt' => self::GLOBAL, 'akhn' => self::GLOBAL, 'rphf' => self::RPHF, 'blwf' => self::BLWF,
        'half' => self::HALF, 'pstf' => self::PSTF, 'vatu' => self::GLOBAL, 'cjct' => self::GLOBAL];

    private const FINAL_FEATURES = ['init' => self::INIT, 'pres' => self::GLOBAL, 'abvs' => self::GLOBAL, 'blws' => self::GLOBAL,
        'psts' => self::GLOBAL, 'haln' => self::GLOBAL];

    private const POSITIONING_FEATURES = ['abvm', 'blwm'];

    /** Syllable grammar over category letters (see CATEGORY_LETTER); the longest match wins, then the first listed. */
    private const SYLLABLES = [
        'consonant' => '[CR]Z?N{0,2}(?:[Zz]?H(?:ZN?)?[CR]Z?N{0,2})*(?:[Zz]?H(?:ZN?)?|Hz|(?:[Zz]*MN?H?)*)(?:[Zz]?SS?z?)?',
        'vowel' => '(?:RH)?VN{0,2}(?:Z|(?:[Zz]?H(?:ZN?)?[CR]Z?N{0,2})*(?:[Zz]?H(?:ZN?)?|Hz|(?:[Zz]*MN?H?)*)(?:[Zz]?SS?z?)?)',
        'standalone' => '(?:P|(?:RH)?D)N{0,2}(?:[Zz]?H(?:ZN?)?[CR]Z?N{0,2})*(?:[Zz]?H(?:ZN?)?|Hz|(?:[Zz]*MN?H?)*)(?:[Zz]?SS?z?)?',
        'symbol' => 'YN?(?:[Zz]?SS?z?)?',
        'broken' => '(?:RH)?N{0,2}(?:[Zz]?H(?:ZN?)?[CR]Z?N{0,2})*(?:[Zz]?H(?:ZN?)?|Hz|(?:[Zz]*MN?H?)*)(?:[Zz]?SS?z?)?',
    ];

    /** No syllable is longer than what this matches from its first character (a cheap upper bound). */
    private const SYLLABLE_BOUND = '/\G(?:RH)?[CRVPDYNHZzMS](?:[NHZzMS]|(?<=H|HZ|HZN|HZNN)[CR])*/';

    private const CATEGORY_LETTER = [self::X => 'X', self::C => 'C', self::V => 'V', self::N => 'N', self::H => 'H', self::ZWNJ => 'z',
        self::ZWJ => 'Z', self::M => 'M', self::SM => 'S', self::PLACEHOLDER => 'P', self::DOTTED_CIRCLE => 'D', self::RA => 'R',
        self::SYMBOL => 'Y'];

    private readonly int $virama;

    private readonly int $dottedCircle;

    /** @var list<array{0: list<int>, 1: int}> basic features in order: lookup indices, mask */
    private array $basic = [];

    /** @var array<int, int> lookup index => mask, presentation features, ascending */
    private array $final = [];

    /** @var list<int> GPOS lookup indices, ascending */
    private array $positioning = [];

    /** @var array<string, list<int>> */
    private array $gsub;

    /** @var array<int, int> glyph => position class of a consonant, from the font */
    private array $consonantPosition = [];

    /** @var array<string, list<array{0: int, 1: int, 2: int, 3: int}>> */
    private array $cache = [];

    public function __construct(private readonly OpenTypeFont $font)
    {
        $this->gsub = $font->features('GSUB', 'bng2');
        $gpos = $font->features('GPOS', 'bng2');
        $unknown = array_merge(
            array_diff(array_keys($this->gsub), array_keys(self::BASIC_FEATURES), array_keys(self::FINAL_FEATURES)),
            array_diff(array_keys($gpos), self::POSITIONING_FEATURES),
        );
        if ($this->gsub === [] || $unknown !== []) {
            throw new RuntimeException('Font is not usable for Bengali shaping here'.($unknown === [] ? '.' : ': unsupported features '.implode(', ', $unknown).'.'));
        }
        foreach (self::BASIC_FEATURES as $tag => $mask) {
            if (isset($this->gsub[$tag])) {
                $lookups = $this->gsub[$tag];
                sort($lookups);
                $this->basic[] = [$lookups, $mask];
            }
        }
        foreach (self::FINAL_FEATURES as $tag => $mask) {
            foreach ($this->gsub[$tag] ?? [] as $lookup) {
                $this->final[$lookup] = ($this->final[$lookup] ?? 0) | $mask;
            }
        }
        ksort($this->final);
        foreach (self::POSITIONING_FEATURES as $tag) {
            $this->positioning = array_merge($this->positioning, $gpos[$tag] ?? []);
        }
        $this->positioning = array_values(array_unique($this->positioning));
        sort($this->positioning);
        $this->virama = $font->glyph(0x09CD) ?? throw new RuntimeException('Font has no Bengali hasanta.');
        $this->dottedCircle = $font->glyph(0x25CC) ?? throw new RuntimeException('Font has no dotted circle.');
    }

    /** True for the characters shape() is meant for: the Bengali block, danda and double danda. */
    public static function isBengali(int $codepoint): bool
    {
        return ($codepoint >= 0x0980 && $codepoint <= 0x09FF) || $codepoint === 0x0964 || $codepoint === 0x0965;
    }

    /** True for characters that belong to Bengali text only when they touch it: ZWNJ, ZWJ, dotted circle. */
    public static function isJoining(int $codepoint): bool
    {
        return $codepoint === 0x200C || $codepoint === 0x200D || $codepoint === 0x25CC;
    }

    /** True for characters that must stay with the character before them (signs, hasanta, joiners). */
    public static function isDependent(int $codepoint): bool
    {
        return in_array(self::classify($codepoint)[0], [self::N, self::H, self::M, self::SM, self::ZWJ, self::ZWNJ], true);
    }

    /**
     * Shapes one run of Bengali text (UTF-8). Returns the glyphs in drawing order.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: int}> glyph id, advance, x offset, y offset (font units)
     */
    public function shape(string $text): array
    {
        return $this->cache[$text] ??= $this->run($text);
    }

    /** @return list<array{0: int, 1: int, 2: int, 3: int}> */
    private function run(string $text): array
    {
        $buffer = [];
        foreach ($this->normalise(array_map(fn (string $ch) => mb_ord($ch, 'UTF-8'), mb_str_split($text, 1, 'UTF-8'))) as $cp) {
            [$category, $position] = self::classify($cp);
            $buffer[] = ['g' => $this->font->glyph($cp) ?? 0, 'cat' => $category, 'pos' => $position, 'mask' => self::GLOBAL,
                'syl' => 0, 'lig' => false, 'word' => self::isWordCharacter($cp)];
        }
        $this->findSyllables($buffer);
        foreach ($buffer as &$glyph) {
            if ($glyph['pos'] === self::POS_BASE_C) {
                $glyph['pos'] = $this->consonantPosition($glyph['g']);
            }
        }
        unset($glyph);
        foreach ($this->syllables($buffer) as [$start, $end]) {
            if ($buffer[$start]['type'] !== 'symbol' && $buffer[$start]['type'] !== 'other') {
                $this->initialReordering($buffer, $start, $end);
            }
        }
        foreach ($this->basic as [$lookups, $mask]) {
            foreach ($lookups as $lookup) {
                $this->substitute($buffer, $lookup, $mask);
            }
        }
        foreach ($this->syllables($buffer) as [$start, $end]) {
            $this->finalReordering($buffer, $start, $end);
        }
        foreach ($this->final as $lookup => $mask) {
            $this->substitute($buffer, $lookup, $mask);
        }

        return $this->position($buffer);
    }

    /**
     * @param  list<int>  $cps
     * @return list<int>
     */
    private function normalise(array $cps): array
    {
        $out = [];
        foreach ($cps as $i => $cp) {
            // Two-part vowel signs are drawn as their two halves; U+09DF is handled as ya + nukta.
            match ($cp) {
                0x09CB => array_push($out, 0x09C7, 0x09BE),
                0x09CC => array_push($out, 0x09C7, 0x09D7),
                0x09DF => array_push($out, 0x09AF, 0x09BC),
                default => $out[] = $cp,
            };
            // A vowel letter followed by the vowel sign that would turn it into another vowel letter is a
            // spelling error that looks like the other letter; a dotted circle makes it visible.
            $next = $cps[$i + 1] ?? 0;
            if (($cp === 0x0985 && $next === 0x09BE) || ($cp === 0x098B && $next === 0x09C3) || ($cp === 0x098C && $next === 0x09E2)) {
                $out[] = 0x25CC;
            }
        }
        // Canonical order inside a run of combining marks: nukta (class 7), hasanta (9), sandhi mark (230).
        $class = fn (int $cp): int => match ($cp) {
            0x09BC => 7, 0x09CD => 9, 0x09FE => 230, default => 0
        };
        for ($i = 0, $n = count($out); $i < $n; $i++) {
            for ($k = $i; $k < $n && $class($out[$k]) !== 0; $k++);
            if ($k - $i > 1 && $k - $i <= 32) {
                $marks = array_slice($out, $i, $k - $i);
                usort($marks, fn (int $a, int $b) => $class($a) <=> $class($b));
                array_splice($out, $i, $k - $i, $marks);
            }
            $i = max($i, $k - 1);
        }
        // ya + nukta is one letter.
        $composed = [];
        foreach ($out as $cp) {
            if ($cp === 0x09BC && $composed !== [] && $composed[count($composed) - 1] === 0x09AF) {
                $composed[count($composed) - 1] = 0x09DF;
            } else {
                $composed[] = $cp;
            }
        }

        return $composed;
    }

    /** @return array{0: int, 1: int} category, position */
    private static function classify(int $cp): array
    {
        return match (true) {
            $cp === 0x09B0 || $cp === 0x09F0 => [self::RA, self::POS_BASE_C],
            ($cp >= 0x0995 && $cp <= 0x09A8) || ($cp >= 0x09AA && $cp <= 0x09AF) || $cp === 0x09B2 || ($cp >= 0x09B6 && $cp <= 0x09B9)
                || $cp === 0x09CE || $cp === 0x09DC || $cp === 0x09DD || $cp === 0x09DF || $cp === 0x09F1 => [self::C, self::POS_BASE_C],
            ($cp >= 0x0985 && $cp <= 0x098C) || $cp === 0x098F || $cp === 0x0990 || $cp === 0x0993 || $cp === 0x0994
                || $cp === 0x09E0 || $cp === 0x09E1 => [self::V, self::POS_BASE_C],
            $cp === 0x09BF || $cp === 0x09C7 || $cp === 0x09C8 => [self::M, self::POS_PRE_M],
            ($cp >= 0x09C1 && $cp <= 0x09C4) || $cp === 0x09E2 || $cp === 0x09E3 => [self::M, self::POS_AFTER_SUB],
            $cp === 0x09BE || $cp === 0x09C0 || $cp === 0x09CB || $cp === 0x09CC || $cp === 0x09D7 => [self::M, self::POS_AFTER_POST],
            $cp === 0x09CD => [self::H, self::POS_BELOW_C],
            $cp === 0x09BC => [self::N, self::POS_END],
            ($cp >= 0x0981 && $cp <= 0x0983) || $cp === 0x09FE => [self::SM, self::POS_SMVD],
            $cp === 0x09BD => [self::SYMBOL, self::POS_SMVD],
            $cp === 0x0980 || ($cp >= 0x09E6 && $cp <= 0x09EF) || $cp === 0x09FC => [self::PLACEHOLDER, self::POS_BASE_C],
            $cp === 0x25CC => [self::DOTTED_CIRCLE, self::POS_BASE_C],
            $cp === 0x200C => [self::ZWNJ, self::POS_END],
            $cp === 0x200D => [self::ZWJ, self::POS_END],
            default => [self::X, self::POS_END],
        };
    }

    /** Letters, marks and joiners continue a word; digits, punctuation and symbols do not (for 'init'). */
    private static function isWordCharacter(int $cp): bool
    {
        return match (true) {
            $cp === 0x200C || $cp === 0x200D => true,
            $cp >= 0x09E6 && $cp <= 0x09EF, $cp >= 0x09F2 && $cp <= 0x09FB, $cp === 0x09FD, $cp < 0x0980, $cp > 0x09FF => false,
            default => true,
        };
    }

    /** Sets 'syl' (a number per syllable) and 'type' on every glyph and adds a dotted circle to broken syllables. */
    private function findSyllables(array &$buffer): void
    {
        $letters = '';
        foreach ($buffer as $glyph) {
            $letters .= self::CATEGORY_LETTER[$glyph['cat']];
        }
        $out = [];
        $serial = $lastBroken = 0;
        for ($at = 0, $n = strlen($letters); $at < $n;) {
            preg_match(self::SYLLABLE_BOUND, $letters, $m, 0, $at);
            $type = 'other';
            $length = 1;
            for ($try = strlen($m[0] ?? ''); $try >= 1 && $type === 'other'; $try--) {
                $part = substr($letters, $at, $try);
                foreach (self::SYLLABLES as $name => $pattern) {
                    if (preg_match('/^(?:'.$pattern.')$/', $part) === 1) {
                        $type = $name;
                        $length = $try;
                        break;
                    }
                }
            }
            // Syllables are numbered 1 to 15 round and round, and a broken one gets its dotted circle unless the
            // last circle went to a syllable with the same number: both exactly as HarfBuzz does it.
            $serial = $serial % 15 + 1;
            if ($type === 'broken' && $serial !== $lastBroken) {
                $lastBroken = $serial;
                $out[] = ['g' => $this->dottedCircle, 'cat' => self::DOTTED_CIRCLE, 'pos' => self::POS_END, 'mask' => self::GLOBAL,
                    'syl' => $serial, 'lig' => false, 'word' => false, 'type' => $type];
            }
            for ($i = $at; $i < $at + $length; $i++) {
                $out[] = $buffer[$i] + ['type' => $type];
                $out[count($out) - 1]['syl'] = $serial;
            }
            $at += $length;
        }
        $buffer = $out;
    }

    /** @return list<array{0: int, 1: int}> start, end (exclusive) of every syllable */
    private function syllables(array $buffer): array
    {
        $ranges = [];
        for ($start = 0, $n = count($buffer); $start < $n; $start = $end) {
            for ($end = $start + 1; $end < $n && $buffer[$end]['syl'] === $buffer[$start]['syl']; $end++);
            $ranges[] = [$start, $end];
        }

        return $ranges;
    }

    /** Below-base (ba-phala, ra-phala), post-base (ya-phala) or plain base, read from the font's own features. */
    private function consonantPosition(int $glyph): int
    {
        return $this->consonantPosition[$glyph] ??= match (true) {
            $this->wouldSubstitute('blwf', [$this->virama, $glyph]), $this->wouldSubstitute('blwf', [$glyph, $this->virama]),
            $this->wouldSubstitute('vatu', [$this->virama, $glyph]), $this->wouldSubstitute('vatu', [$glyph, $this->virama]) => self::POS_BELOW_C,
            $this->wouldSubstitute('pstf', [$this->virama, $glyph]), $this->wouldSubstitute('pstf', [$glyph, $this->virama]) => self::POS_POST_C,
            default => self::POS_BASE_C,
        };
    }

    /**
     * Would the feature replace exactly this glyph pair, without looking at its surroundings?
     *
     * @param  array{0: int, 1: int}  $glyphs
     */
    private function wouldSubstitute(string $feature, array $glyphs): bool
    {
        foreach ($this->gsub[$feature] ?? [] as $index) {
            $lookup = $this->font->lookup('GSUB', $index);
            foreach ($lookup['subtables'] as $subtable) {
                if ($lookup['type'] === 4) {
                    foreach ($subtable['ligatures'][$glyphs[0]] ?? [] as [$rest]) {
                        if ($rest === [$glyphs[1]]) {
                            return true;
                        }
                    }
                } elseif ($lookup['type'] === 6 && $subtable['back'] === [] && $subtable['ahead'] === [] && count($subtable['input']) === 2
                    && isset($subtable['input'][0][$glyphs[0]], $subtable['input'][1][$glyphs[1]])) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function is(array $glyph, int ...$categories): bool
    {
        return ! $glyph['lig'] && in_array($glyph['cat'], $categories, true); // a ligature is no longer what it started as
    }

    private static function isConsonant(array $glyph): bool
    {
        return self::is($glyph, self::C, self::RA, self::V, self::PLACEHOLDER, self::DOTTED_CIRCLE);
    }

    private static function isJoiner(array $glyph): bool
    {
        return self::is($glyph, self::ZWJ, self::ZWNJ);
    }

    /** Step 3: finds the base consonant, gives every glyph its position, sorts, and sets the feature masks. */
    private function initialReordering(array &$b, int $start, int $end): void
    {
        // A syllable that starts with ra + hasanta and has another consonant forms a reph.
        $base = $end;
        $hasReph = false;
        $limit = $start;
        if (isset($this->gsub['rphf']) && $start + 3 <= $end && ! self::isJoiner($b[$start + 2])
            && $this->wouldSubstitute('rphf', [$b[$start]['g'], $b[$start + 1]['g']])) {
            $limit += 2;
            while ($limit < $end && self::isJoiner($b[$limit])) {
                $limit++;
            }
            $base = $start;
            $hasReph = true;
        }

        // The base is the last consonant that has no below-base or post-base form.
        $i = $end;
        $seenBelow = false;
        do {
            $i--;
            if (self::isConsonant($b[$i])) {
                if ($b[$i]['pos'] !== self::POS_BELOW_C && ($b[$i]['pos'] !== self::POS_POST_C || $seenBelow)) {
                    $base = $i;
                    break;
                }
                if ($b[$i]['pos'] === self::POS_BELOW_C) {
                    $seenBelow = true;
                }
                $base = $i;
            } elseif ($start < $i && $b[$i]['cat'] === self::ZWJ && $b[$i - 1]['cat'] === self::H) {
                break; // hasanta + ZWJ asks for an explicit half form and stops the search
            }
        } while ($i > $limit);
        if ($hasReph && $base === $start && $limit - $base <= 2) {
            $hasReph = false; // no other consonant: ra stays the base
        }

        for ($i = $start; $i < $base; $i++) {
            $b[$i]['pos'] = min(self::POS_PRE_C, $b[$i]['pos']);
        }
        if ($base < $end) {
            $b[$base]['pos'] = self::POS_BASE_C;
        }
        if ($hasReph) {
            $b[$start]['pos'] = self::POS_RA_TO_BECOME_REPH;
        }

        // Nukta, hasanta and joiners travel with the glyph before them.
        $last = self::POS_START;
        for ($i = $start; $i < $end; $i++) {
            if (in_array($b[$i]['cat'], [self::ZWJ, self::ZWNJ, self::N, self::H], true)) {
                $b[$i]['pos'] = $last;
                if ($b[$i]['cat'] === self::H && $b[$i]['pos'] === self::POS_PRE_M) {
                    for ($j = $i; $j > $start; $j--) {
                        if ($b[$j - 1]['pos'] !== self::POS_PRE_M) {
                            $b[$i]['pos'] = $b[$j - 1]['pos'];
                            break;
                        }
                    }
                }
            } elseif ($b[$i]['pos'] !== self::POS_SMVD) {
                $last = $b[$i]['pos'];
            }
        }
        // A post-base consonant owns everything since the previous consonant or vowel sign.
        $last = $base;
        for ($i = $base + 1; $i < $end; $i++) {
            if (self::isConsonant($b[$i])) {
                for ($j = $last + 1; $j < $i; $j++) {
                    if ($b[$j]['pos'] < self::POS_SMVD) {
                        $b[$j]['pos'] = $b[$i]['pos'];
                    }
                }
                $last = $i;
            } elseif ($b[$i]['cat'] === self::M) {
                $last = $i;
            }
        }

        // Sort by position (stable), then put several pre-base vowel signs back in typing order.
        $syllable = array_slice($b, $start, $end - $start);
        usort($syllable, fn (array $x, array $y) => $x['pos'] <=> $y['pos']);
        array_splice($b, $start, $end - $start, $syllable);
        $firstLeft = $lastLeft = $base = $end;
        for ($i = $start; $i < $end; $i++) {
            if ($b[$i]['pos'] === self::POS_BASE_C) {
                $base = $i;
                break;
            }
            if ($b[$i]['pos'] === self::POS_PRE_M) {
                $firstLeft = $firstLeft === $end ? $i : $firstLeft;
                $lastLeft = $i;
            }
        }
        if ($firstLeft < $lastLeft) {
            self::reverse($b, $firstLeft, $lastLeft + 1);
            for ($i = $j = $firstLeft; $j <= $lastLeft; $j++) {
                if ($b[$j]['cat'] === self::M) {
                    self::reverse($b, $i, $j + 1);
                    $i = $j + 1;
                }
            }
        }

        // Masks: which glyphs each basic feature may touch.
        for ($i = $start; $i < $end && $b[$i]['pos'] === self::POS_RA_TO_BECOME_REPH; $i++) {
            $b[$i]['mask'] |= self::RPHF;
        }
        for ($i = $start; $i < $base; $i++) {
            $b[$i]['mask'] |= self::HALF | self::BLWF;
        }
        for ($i = $base + 1; $i < $end; $i++) {
            $b[$i]['mask'] |= self::BLWF | self::PSTF;
        }
        // ZWNJ after a hasanta keeps the consonant before it whole: no half form.
        for ($i = $start + 1; $i < $end; $i++) {
            if (self::isJoiner($b[$i]) && $b[$i]['cat'] === self::ZWNJ) {
                $j = $i;
                do {
                    $j--;
                    $b[$j]['mask'] &= ~self::HALF;
                } while ($j > $start && ! self::isConsonant($b[$j]));
            }
        }
    }

    /** Step 5: with the basic forms in place, moves pre-base vowel signs and the reph to where they are drawn. */
    private function finalReordering(array &$b, int $start, int $end): void
    {
        for ($base = $start; $base < $end; $base++) {
            if ($b[$base]['pos'] >= self::POS_BASE_C) {
                if ($start < $base && $b[$base]['pos'] > self::POS_BASE_C) {
                    $base--;
                }
                break;
            }
        }
        if ($base === $end && $start < $base && self::is($b[$base - 1], self::ZWJ)) {
            $base--;
        }
        if ($base < $end) {
            while ($start < $base && self::is($b[$base], self::N, self::H)) {
                $base--;
            }
        }

        // Pre-base vowel signs go after the last hasanta that is still standing before the base, if any.
        if ($start + 1 < $end && $start < $base) {
            $new = $base === $end ? $base - 2 : $base - 1;
            while (true) {
                while ($new > $start && ! self::is($b[$new], self::M, self::H)) {
                    $new--;
                }
                if (self::is($b[$new], self::H) && $b[$new]['pos'] !== self::POS_PRE_M) {
                    if ($new + 1 < $end && $b[$new + 1]['cat'] === self::ZWJ && $new > $start) {
                        $new--; // hasanta + ZWJ: the sign does not move behind this one, keep looking

                        continue;
                    }
                } else {
                    $new = $start; // no move
                }
                break;
            }
            if ($start < $new && $b[$new]['pos'] !== self::POS_PRE_M) {
                for ($i = $new; $i > $start; $i--) {
                    if ($b[$i - 1]['pos'] === self::POS_PRE_M) {
                        $old = $i - 1;
                        if ($old < $base && $base <= $new) {
                            $base--;
                        }
                        self::move($b, $old, $new);
                        $new--;
                    }
                }
            }
        }

        // The reph, if ra + hasanta did join into one, moves behind the base and its below-base forms.
        if ($start + 1 < $end && $b[$start]['pos'] === self::POS_RA_TO_BECOME_REPH && $b[$start]['lig']) {
            $new = $this->rephAfterHalant($b, $start, $base);
            if ($new === null) {
                $new = $base;
                while ($new + 1 < $end && ! in_array($b[$new + 1]['pos'], [self::POS_POST_C, self::POS_AFTER_POST, self::POS_SMVD], true)) {
                    $new++;
                }
                if ($new >= $end) {
                    $new = $this->rephAfterHalant($b, $start, $base);
                    if ($new === null) {
                        $new = $end - 1;
                        while ($new > $start && $b[$new]['pos'] === self::POS_SMVD) {
                            $new--;
                        }
                        if (self::is($b[$new], self::H)) {
                            for ($i = $base + 1; $i < $new; $i++) {
                                if ($b[$i]['cat'] === self::M) {
                                    $new--;
                                }
                            }
                        }
                    }
                }
            }
            self::move($b, $start, $new);
        }

        // A pre-base vowel sign at the start of a word takes its initial form.
        if ($b[$start]['pos'] === self::POS_PRE_M && ($start === 0 || ! $b[$start - 1]['word'])) {
            $b[$start]['mask'] |= self::INIT;
        }
    }

    /** Reph target: right after the first explicit hasanta between the reph and the base (and a joiner after it). */
    private function rephAfterHalant(array $b, int $start, int $base): ?int
    {
        $new = $start + 1;
        while ($new < $base && ! self::is($b[$new], self::H)) {
            $new++;
        }
        if ($new < $base && self::is($b[$new], self::H)) {
            return $new + 1 < $base && self::isJoiner($b[$new + 1]) ? $new + 1 : $new;
        }

        return null;
    }

    /** Moves the glyph at $from to $to (from <= to), shifting the glyphs between one place to the left. */
    private static function move(array &$b, int $from, int $to): void
    {
        $glyph = $b[$from];
        for ($i = $from; $i < $to; $i++) {
            $b[$i] = $b[$i + 1];
        }
        $b[$to] = $glyph;
    }

    private static function reverse(array &$b, int $start, int $end): void
    {
        array_splice($b, $start, $end - $start, array_reverse(array_slice($b, $start, $end - $start)));
    }

    /** Applies one GSUB lookup to the whole buffer, left to right, to glyphs that carry the feature's mask. */
    private function substitute(array &$b, int $index, int $mask): void
    {
        $lookup = $this->font->lookup('GSUB', $index);
        for ($i = 0; $i < count($b);) {
            $next = ($b[$i]['mask'] & $mask) !== 0 ? $this->substituteAt($b, $lookup, $i, $mask) : null;
            $i = $next ?? $i + 1;
        }
    }

    /**
     * Tries the lookup's subtables at one glyph. Matching never leaves the syllable and never skips a glyph;
     * only a ZWJ in the context around a match is stepped over. Returns the index to continue from, or null.
     *
     * @param  array{type: int, subtables: list<array<string, mixed>>}  $lookup
     */
    private function substituteAt(array &$b, array $lookup, int $i, int $mask): ?int
    {
        $glyph = $b[$i]['g'];
        $syllable = $b[$i]['syl'];
        foreach ($lookup['subtables'] as $subtable) {
            if ($lookup['type'] === 1) {
                if (isset($subtable['map'][$glyph])) {
                    $b[$i]['g'] = $subtable['map'][$glyph];

                    return $i + 1;
                }

                continue;
            }
            if ($lookup['type'] === 4) {
                foreach ($subtable['ligatures'][$glyph] ?? [] as [$rest, $ligature]) {
                    foreach ($rest as $k => $component) {
                        $other = $b[$i + 1 + $k] ?? null;
                        if ($other === null || $other['g'] !== $component || $other['syl'] !== $syllable || ($other['mask'] & $mask) === 0) {
                            continue 2;
                        }
                    }
                    $b[$i]['g'] = $ligature;
                    if ($rest !== []) {
                        $b[$i]['lig'] = true;
                        array_splice($b, $i + 1, count($rest));
                    }

                    return $i + 1;
                }

                continue;
            }
            // Chaining context: input glyphs, then the glyphs before (nearest first) and after.
            $count = count($subtable['input']);
            foreach ($subtable['input'] as $k => $coverage) {
                $other = $b[$i + $k] ?? null;
                if ($other === null || ! isset($coverage[$other['g']]) || ($k > 0 && ($other['syl'] !== $syllable || ($other['mask'] & $mask) === 0))) {
                    continue 2;
                }
            }
            foreach ([[-1, $i - 1, $subtable['back']], [1, $i + $count, $subtable['ahead']]] as [$step, $at, $context]) {
                foreach ($context as $coverage) {
                    while (isset($b[$at]) && $b[$at]['cat'] === self::ZWJ && ! ($b[$at]['syl'] === $syllable && isset($coverage[$b[$at]['g']]))) {
                        $at += $step;
                    }
                    if (! isset($b[$at]) || $b[$at]['syl'] !== $syllable || ! isset($coverage[$b[$at]['g']])) {
                        continue 3;
                    }
                    $at += $step;
                }
            }
            $positions = range($i, $i + $count - 1);
            $end = $i + $count;
            foreach ($subtable['records'] as [$sequence, $nested]) {
                if ($sequence >= $count || $positions[$sequence] >= count($b)) {
                    continue;
                }
                $before = count($b);
                if ($this->substituteAt($b, $this->font->lookup('GSUB', $nested), $positions[$sequence], $mask) === null) {
                    continue;
                }
                $delta = count($b) - $before; // a nested ligature removed glyphs: later positions move left
                if ($delta === 0) {
                    continue;
                }
                $end += $delta;
                if ($end < $positions[$sequence]) {
                    $delta += $positions[$sequence] - $end;
                    $end = $positions[$sequence];
                }
                $delta = max($delta, $sequence + 1 - $count);
                array_splice($positions, $sequence + 1, -$delta);
                $count += $delta;
                for ($k = $sequence + 1; $k < $count; $k++) {
                    $positions[$k] += $delta;
                }
            }

            return $end;
        }

        return null;
    }

    /**
     * Step 7: advances from the font, marks attached to their base (or to the mark before them) by anchor.
     * A mark's height is fixed when it is attached (anchor difference plus the height its target has at that
     * moment); its sideways offset follows the target's final place.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: int}>
     */
    private function position(array $b): array
    {
        $count = count($b);
        $target = $x = [];
        $y = array_fill(0, $count, 0);
        foreach ($this->positioning as $index) {
            $lookup = $this->font->lookup('GPOS', $index);
            for ($i = 0; $i < $count; $i++) {
                foreach ($lookup['subtables'] as $subtable) {
                    $mark = $subtable['marks'][$b[$i]['g']] ?? null;
                    if ($mark === null) {
                        continue;
                    }
                    // Target: the nearest glyph before it; joiners do not count, and for a base neither do marks.
                    $j = $i - 1;
                    while ($j >= 0 && (self::isJoiner($b[$j]) || ($lookup['type'] === 4 && $this->font->isMark($b[$j]['g'])))) {
                        $j--;
                    }
                    if ($j < 0 || ($lookup['type'] === 6 && ! $this->font->isMark($b[$j]['g']))) {
                        break;
                    }
                    $anchor = $subtable['bases'][$b[$j]['g']][$mark[0]] ?? null;
                    if ($anchor === null) {
                        continue; // this subtable has no anchor for the pair; the next one may
                    }
                    $target[$i] = $j;
                    $x[$i] = $anchor[0] - $mark[1];
                    $y[$i] = $anchor[1] - $mark[2] + $y[$j];
                    break;
                }
            }
        }

        $advances = array_map(fn (array $glyph) => $this->font->advance($glyph['g']), $b);
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            if (isset($target[$i])) {
                $j = $target[$i];
                $x[$i] += ($x[$j] ?? 0) - array_sum(array_slice($advances, $j, $i - $j));
            }
            if (! self::isJoiner($b[$i])) {
                $out[] = [$b[$i]['g'], $advances[$i], $x[$i] ?? 0, $y[$i]];
            }
        }

        return $out;
    }
}
