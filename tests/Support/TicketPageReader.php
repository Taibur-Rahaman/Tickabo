<?php

namespace Tests\Support;

/**
 * Brief I test helper: reads the on-screen ticket / Studio preview document — the page TicketPageSvg paints
 * from a TicketPage — back into what a test wants to know: what the page says, how a named part is filled,
 * which images it carries. It reads the HTML the browser gets, so it tests the real output, not the
 * composer's intermediate drawing.
 */
final class TicketPageReader
{
    /**
     * Every text line on the page, in painting order (the real, selectable text that sits under each drawn
     * line), optionally only the lines of one part ('title', 'grid.label', 'terms.item', ...).
     *
     * @return list<string>
     */
    public static function lines(string $html, ?string $part = null): array
    {
        preg_match_all('#<g(?: data-part="([^"]*)")? transform="[^"]*" fill="[^"]*"[^>]*><g aria-hidden="true">.*?</g><text [^>]*>(.*?)</text></g>#s', $html, $m, PREG_SET_ORDER);
        $lines = [];
        foreach ($m as [, $name, $text]) {
            if ($part === null || $name === $part || str_starts_with($name, $part.'.')) {
                $lines[] = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $lines;
    }

    /**
     * Every text line with HOW it is drawn, in painting order: its part, the start of its baseline (x, y in
     * page points), how far it is turned, its size, colour and opacity, and the glyphs it is made of as
     * [face index (FontBook::faces()), glyph id] — the outlines the page really paints, so a line here can
     * be checked glyph for glyph against the same line in the PDF.
     *
     * @return list<array{part: ?string, text: string, x: float, y: float, rotate: float, size: float, colour: string, opacity: float, glyphs: list<array{0: int, 1: int}>}>
     */
    public static function texts(string $html): array
    {
        preg_match_all('#<g(?: data-part="([^"]*)")? transform="translate\(([-0-9.]+) ([-0-9.]+)\)(?: rotate\(([-0-9.]+)\))?" fill="(\#[0-9A-Fa-f]{6})"(?: fill-opacity="([0-9.]+)")?>'
            .'<g aria-hidden="true">(.*?)</g><text font-family="sans-serif" font-size="([0-9.]+)"[^>]*>(.*?)</text></g>#s', $html, $m, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $out = [];
        foreach ($m as [, $part, $x, $y, $rotate, $colour, $opacity, $drawn, $size, $text]) {
            preg_match_all('#<use href="\#[A-Za-z0-9]+-(\d+)-(\d+)"#', (string) $drawn, $u, PREG_SET_ORDER);
            $out[] = ['part' => $part, 'text' => html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'x' => (float) $x, 'y' => (float) $y,
                'rotate' => (float) ($rotate ?? 0), 'size' => (float) $size, 'colour' => strtoupper((string) $colour), 'opacity' => (float) ($opacity ?? 1),
                'glyphs' => array_map(fn (array $g) => [(int) $g[1], (int) $g[2]], $u)];
        }

        return $out;
    }

    /**
     * Every image on the page, in painting order: its role ('qr', 'header', 'background') and where it is
     * placed (x, y, width, height in page points).
     *
     * @return list<array{role: string, x: float, y: float, w: float, h: float}>
     */
    public static function placements(string $html): array
    {
        preg_match_all('#<image data-part="([^"]*)" x="([^"]*)" y="([^"]*)" width="([^"]*)" height="([^"]*)"#', $html, $m, PREG_SET_ORDER);

        return array_map(fn (array $i) => ['role' => $i[1], 'x' => (float) $i[2], 'y' => (float) $i[3], 'w' => (float) $i[4], 'h' => (float) $i[5]], $m);
    }

    /**
     * Where every shape of the page starts — the first point of each drawn path and of each clip outline,
     * [x, y] in page points, in document order. (Glyph outlines are not shapes of the page and are left out.)
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function starts(string $html): array
    {
        preg_match_all('#<path(?: data-part="[^"]*")? d="M([-0-9.]+) ([-0-9.]+)#', $html, $m, PREG_SET_ORDER);

        return array_map(fn (array $p) => [(float) $p[1], (float) $p[2]], $m);
    }

    /** The colour a part's text is drawn in (#RRGGBB), or null when the page has no such line. */
    public static function ink(string $html, string $part): ?string
    {
        return preg_match('#<g data-part="'.preg_quote($part, '#').'" transform="[^"]*" fill="(\#[0-9A-Fa-f]{6})"#', $html, $m) ? strtoupper($m[1]) : null;
    }

    /**
     * How every shape of a part is painted, in painting order: fill (#RRGGBB or null), the two colours of a
     * gradient fill (from / to, else null), fill opacity, stroke and dash.
     *
     * @return list<array{fill: ?string, from: ?string, to: ?string, opacity: float, stroke: ?string, dash: ?string, d: string}>
     */
    public static function shapes(string $html, string $part): array
    {
        preg_match_all('#<path data-part="'.preg_quote($part, '#').'" d="([^"]*)"([^>]*)/>#', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $d, $attrs]) {
            $attr = fn (string $name): ?string => preg_match('# '.$name.'="([^"]*)"#', $attrs, $a) ? $a[1] : null;
            $fill = $attr('fill');
            $from = $to = null;
            if ($fill !== null && preg_match('#^url\(\#([^)]+)\)$#', $fill, $ref)
                && preg_match('#<linearGradient id="'.preg_quote($ref[1], '#').'"[^>]*><stop offset="0" stop-color="([^"]+)"/><stop offset="1" stop-color="([^"]+)"/>#', $html, $g)) {
                [$fill, $from, $to] = [null, strtoupper($g[1]), strtoupper($g[2])];
            }
            $out[] = ['fill' => $fill === null || $fill === 'none' ? null : strtoupper($fill), 'from' => $from, 'to' => $to,
                'opacity' => (float) ($attr('fill-opacity') ?? 1.0), 'stroke' => $attr('stroke') === null ? null : strtoupper((string) $attr('stroke')),
                'dash' => $attr('stroke-dasharray'), 'd' => $d];
        }

        return $out;
    }

    /**
     * A part's fill as one comparable string: "#FROM>#TO" for a gradient, "#RRGGBB" for a flat colour, ''
     * when the part is not drawn or not filled. TicketThemes::gradientForClass() gives the same two colours.
     */
    public static function band(string $html, string $part = 'header'): string
    {
        $shape = self::shape($html, $part);
        if ($shape === null) {
            return '';
        }

        return $shape['from'] !== null ? $shape['from'].'>'.$shape['to'] : (string) $shape['fill'];
    }

    /** The same string for a TicketThemes::gradientForClass() result (a gradient whose stops are equal is flat). */
    public static function bandOf(array $gradient): string
    {
        return strtoupper($gradient['from']).'>'.strtoupper($gradient['to']);
    }

    /** The box a part's first shape covers: [left, top, right, bottom] in page points, or null. */
    public static function bounds(string $html, string $part): ?array
    {
        $shape = self::shape($html, $part);
        if ($shape === null || ! preg_match_all('/-?[0-9]+(?:\.[0-9]+)?/', $shape['d'], $n) || count($n[0]) < 2) {
            return null;
        }
        $xs = $ys = [];
        foreach ($n[0] as $i => $v) {
            $i % 2 === 0 ? $xs[] = (float) $v : $ys[] = (float) $v;
        }

        return [min($xs), min($ys), max($xs), max($ys)];
    }

    /** The first shape of a part, or null when the page does not draw it. */
    public static function shape(string $html, string $part): ?array
    {
        return self::shapes($html, $part)[0] ?? null;
    }

    /**
     * The embedded images of one role ('qr', 'header', 'background'), as raw bytes, in painting order.
     *
     * @return list<string>
     */
    public static function images(string $html, string $role): array
    {
        preg_match_all('#<image data-part="'.preg_quote($role, '#').'"[^>]* href="data:image/[a-z]+;base64,([A-Za-z0-9+/=]+)"/>#', $html, $m);

        return array_map(fn (string $b64) => (string) base64_decode($b64), $m[1]);
    }

    /** The placement of the first image of a role: [x, y, width, height] in page points, or null. */
    public static function box(string $html, string $role): ?array
    {
        if (! preg_match('#<image data-part="'.preg_quote($role, '#').'" x="([^"]*)" y="([^"]*)" width="([^"]*)" height="([^"]*)"#', $html, $m)) {
            return null;
        }

        return [(float) $m[1], (float) $m[2], (float) $m[3], (float) $m[4]];
    }

    /** The page's size in design points, from the viewBox: [width, height]. */
    public static function size(string $html): array
    {
        preg_match('#<svg data-ticket-page data-paper="[^"]*" viewBox="0 0 ([0-9.]+) ([0-9.]+)"#', $html, $m);

        return [(float) ($m[1] ?? 0), (float) ($m[2] ?? 0)];
    }
}
