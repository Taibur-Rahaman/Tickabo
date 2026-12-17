<?php

namespace App\Modules\Tickets\Render;

use App\Support\Pdf\FontBook;

/**
 * Brief I: repeats a TicketPage as one inline <svg> — the page the Studio preview and the on-screen ticket
 * show. A painter, not a renderer: it has no layout of its own; the viewBox is the page in design points,
 * so the element IS the sheet at its true proportions, whatever width the browser gives it.
 *
 * Text is not left to the browser's fonts. Every glyph is drawn from the outline of the same font program
 * the PDF embeds (OpenTypeFont::outline), at the position the page gives it, so the letters on screen are
 * the letters in the download — on a phone with no Arial, on a desktop with no Georgia, anywhere. Under
 * each drawn line sits the same line as real, invisible, selectable text, so the ticket can still be
 * read by a screen reader, searched and copied.
 *
 * Self-contained: no scripts, no external fonts, no links; images are embedded data URIs. It satisfies the
 * ticket page's Content-Security-Policy (default-src 'none'; img-src data:; style-src 'unsafe-inline').
 */
final class TicketPageSvg
{
    /**
     * @param  string  $id  prefix for the ids inside this <svg> (two tickets on one HTML page need two)
     * @param  string  $label  what the page is, for assistive technology
     */
    public static function paint(TicketPage $page, string $id = 'tk', string $label = 'Ticket'): string
    {
        $defs = '';
        $glyphDefs = [];
        $body = '';
        $n = 0;
        $faceIndex = array_flip(FontBook::faces());
        foreach ($page->ops() as $op) {
            if ($op['op'] === 'path') {
                $attrs = '';
                if ($op['gradient'] !== null) {
                    $g = $op['gradient'];
                    $gid = $id.'-g'.(++$n);
                    $defs .= '<linearGradient id="'.$gid.'" gradientUnits="userSpaceOnUse" x1="'.self::n($g['x1']).'" y1="'.self::n($g['y1']).'" x2="'.self::n($g['x2']).'" y2="'.self::n($g['y2']).'">'
                        .'<stop offset="0" stop-color="'.$g['from'].'"/><stop offset="1" stop-color="'.$g['to'].'"/></linearGradient>';
                    $attrs .= ' fill="url(#'.$gid.')"';
                } else {
                    $attrs .= ' fill="'.($op['fill'] ?? 'none').'"';
                }
                if ($op['opacity'] < 1.0 && ($op['gradient'] !== null || $op['fill'] !== null)) {
                    $attrs .= ' fill-opacity="'.self::n($op['opacity']).'"';
                }
                if ($op['stroke'] !== null && $op['strokeWidth'] > 0) {
                    $attrs .= ' stroke="'.$op['stroke'].'" stroke-width="'.self::n($op['strokeWidth']).'"';
                    if ($op['strokeOpacity'] < 1.0) {
                        $attrs .= ' stroke-opacity="'.self::n($op['strokeOpacity']).'"';
                    }
                    if ($op['dash'] !== null) {
                        $attrs .= ' stroke-dasharray="'.self::n($op['dash'][0]).' '.self::n($op['dash'][1]).'"';
                    }
                }
                $body .= '<path'.($op['part'] !== null ? ' data-part="'.self::e($op['part']).'"' : '').' d="'.self::d($op['segments']).'"'.$attrs.'/>';
            } elseif ($op['op'] === 'image') {
                $clip = '';
                if ($op['clip'] !== null) {
                    $cid = $id.'-c'.(++$n);
                    $defs .= '<clipPath id="'.$cid.'"><path d="'.self::d($op['clip']).'"/></clipPath>';
                    $clip = ' clip-path="url(#'.$cid.')"';
                }
                // A QR stays a lossless PNG with hard module edges; artwork is re-encoded as JPEG to keep the page light.
                $body .= '<image data-part="'.$op['role'].'" x="'.self::n($op['x']).'" y="'.self::n($op['y']).'" width="'.self::n($op['w']).'" height="'.self::n($op['h']).'" preserveAspectRatio="none"'
                    .($op['role'] === 'qr' ? ' style="image-rendering:pixelated"' : '').$clip.' href="'.self::dataUri($op['png'], $op['role'] !== 'qr').'"/>';
            } elseif ($op['op'] === 'text') {
                $turn = 'translate('.self::n($op['x']).' '.self::n($op['y']).')'.($op['rotate'] !== 0.0 ? ' rotate('.self::n($op['rotate']).')' : '');
                $body .= '<g'.($op['part'] !== null ? ' data-part="'.self::e($op['part']).'"' : '').' transform="'.$turn.'" fill="'.$op['colour'].'"'
                    .($op['opacity'] < 1.0 ? ' fill-opacity="'.self::n($op['opacity']).'"' : '').'><g aria-hidden="true">';
                $pen = 0.0;
                $advanced = false;
                foreach (FontBook::shape($op['text'], $op['face']) as $run) {
                    $font = FontBook::font($run['face']);
                    $unit = $op['size'] / $font->unitsPerEm;
                    $gap = $op['spacing'] / $unit; // letter-spacing in this font's units
                    $uses = '';
                    $cursor = 0.0;
                    foreach ($run['glyphs'] as [$glyph, $advance, $dx, $dy]) {
                        if ($advance > 0) {
                            $cursor += $advanced ? $gap : 0.0;
                            $advanced = true;
                        }
                        $ref = $id.'-'.$faceIndex[$run['face']].'-'.$glyph;
                        if (! array_key_exists($ref, $glyphDefs)) {
                            $glyphDefs[$ref] = $font->outline($glyph);
                        }
                        if ($glyphDefs[$ref] !== '') {
                            $uses .= '<use href="#'.$ref.'"'.($cursor + $dx != 0 ? ' x="'.self::n($cursor + $dx).'"' : '').($dy !== 0 ? ' y="'.$dy.'"' : '').'/>';
                        }
                        $cursor += $advance;
                    }
                    if ($uses !== '') {
                        $body .= '<g transform="'.($pen != 0.0 ? 'translate('.self::n($pen).' 0) ' : '').'scale('.self::n6($unit).' '.self::n6(-$unit).')">'.$uses.'</g>';
                    }
                    $pen += $cursor * $unit;
                }
                // The same line as real text: invisible, but there for screen readers, search and copy.
                $body .= '</g><text font-family="sans-serif" font-size="'.self::n($op['size']).'" textLength="'.self::n(max(0.01, $op['width'])).'" lengthAdjust="spacingAndGlyphs" fill-opacity="0">'
                    .self::e($op['text']).'</text></g>';
            }
        }
        foreach ($glyphDefs as $ref => $d) {
            if ($d !== '') {
                $defs .= '<path id="'.$ref.'" d="'.$d.'"/>';
            }
        }

        // No xmlns: this is always an element of an HTML document (as QrEncoder::svg is), never a file.
        return '<svg data-ticket-page data-paper="'.self::e($page->paper).'" viewBox="0 0 '.self::n($page->width).' '.self::n($page->height).'"'
            .' width="100%" preserveAspectRatio="xMidYMin meet" role="img" aria-label="'.self::e($label).'" style="display:block;width:100%;height:auto;">'
            .'<defs>'.$defs.'</defs>'.$body.'</svg>';
    }

    /** Path data for a list of segments (the same segments the PDF painter draws). */
    private static function d(array $segments): string
    {
        $d = '';
        foreach ($segments as $s) {
            $d .= $s[0];
            for ($i = 1, $n = count($s); $i < $n; $i++) {
                $d .= ($i > 1 ? ' ' : '').self::n((float) $s[$i]);
            }
        }

        return $d;
    }

    /**
     * An image as a data URI. Artwork (a header banner, a page background) is a large opaque PNG in the
     * page — fine inside a PDF, heavy inside HTML — so it is re-encoded as JPEG when GD can do it. The
     * pixels are the same picture; the QR is never touched.
     */
    private static function dataUri(string $png, bool $photo): string
    {
        static $cache = [];
        if (! $photo) {
            return 'data:image/png;base64,'.base64_encode($png);
        }
        $key = sha1($png);
        if (! isset($cache[$key])) {
            if (count($cache) > 8) {
                $cache = [];
            }
            $uri = null;
            if (function_exists('imagecreatefromstring') && function_exists('imagejpeg') && ($img = @imagecreatefromstring($png)) !== false) {
                ob_start();
                imagejpeg($img, null, 88);
                $jpeg = (string) ob_get_clean();
                imagedestroy($img);
                if ($jpeg !== '' && strlen($jpeg) < strlen($png)) {
                    $uri = 'data:image/jpeg;base64,'.base64_encode($jpeg);
                }
            }
            $cache[$key] = $uri ?? 'data:image/png;base64,'.base64_encode($png);
        }

        return $cache[$key];
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function n(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.2F', $v), '0'), '.');

        return $s === '-0' || $s === '' ? '0' : $s;
    }

    private static function n6(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.6F', $v), '0'), '.');

        return $s === '-0' || $s === '' ? '0' : $s;
    }
}
