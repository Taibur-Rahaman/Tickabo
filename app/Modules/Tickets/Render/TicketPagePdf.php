<?php

namespace App\Modules\Tickets\Render;

use App\Support\Pdf\FontBook;
use App\Support\Pdf\PdfDocument;

/**
 * Brief I: repeats a TicketPage on the current page of a PdfDocument. A painter, not a renderer: it has no
 * layout of its own — every number it writes comes from the page, multiplied by the paper scale.
 */
final class TicketPagePdf
{
    public static function paint(TicketPage $page, PdfDocument $pdf): void
    {
        $s = $page->scale;
        foreach ($page->ops() as $op) {
            if ($op['op'] === 'path') {
                $g = $op['gradient'];
                $pdf->path(
                    self::scaled($op['segments'], $s), $op['fill'], $op['stroke'], $op['strokeWidth'] * $s, $op['opacity'], $op['strokeOpacity'],
                    $op['dash'] === null ? null : [$op['dash'][0] * $s, $op['dash'][1] * $s],
                    $g === null ? null : ['x1' => $g['x1'] * $s, 'y1' => $g['y1'] * $s, 'x2' => $g['x2'] * $s, 'y2' => $g['y2'] * $s, 'from' => $g['from'], 'to' => $g['to']],
                );
            } elseif ($op['op'] === 'image') {
                $pdf->pngClipped($op['png'], $op['x'] * $s, $op['y'] * $s, $op['w'] * $s, $op['h'] * $s,
                    $op['clip'] === null ? null : self::scaled($op['clip'], $s), $op['shared']);
            } elseif ($op['op'] === 'text') {
                $cos = cos(deg2rad($op['rotate']));
                $sin = sin(deg2rad($op['rotate']));
                $pen = 0.0;
                $continues = false;
                foreach (FontBook::shape($op['text'], $op['face']) as $run) {
                    $pen += $pdf->glyphs($run['face'], $run['glyphs'], $run['text'], $op['x'] * $s + $cos * $pen, $op['y'] * $s + $sin * $pen,
                        $op['size'] * $s, $op['colour'], $op['spacing'] * $s, $continues, $op['rotate'], $op['opacity']);
                    $continues = $continues || $run['units'] > 0;
                }
            }
        }
    }

    /** @return list<array<int, string|float>> */
    private static function scaled(array $segments, float $s): array
    {
        if ($s === 1.0) {
            return $segments;
        }
        foreach ($segments as &$segment) {
            for ($i = 1, $n = count($segment); $i < $n; $i++) {
                $segment[$i] *= $s;
            }
        }

        return $segments;
    }
}
