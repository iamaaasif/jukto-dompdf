<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

use Jukto\Dompdf\Shaper\Glyph;
use Jukto\Dompdf\Text\Characters;
use Jukto\Dompdf\Text\Utf16;

/**
 * Which characters each glyph stands for. A PDF reader without ActualText
 * support rebuilds the text from these, glyph by glyph. A port of
 * `text-map.ts` in @jukto/core.
 *
 * @internal
 */
final class TextMap
{
    /**
     * Characters that must stay together; joiners never stand alone.
     *
     * @return list<string> UTF-16BE
     */
    private static function units(string $text): array
    {
        $out = [];
        $lead = '';
        foreach (Utf16::codePoints($text) as $offset => $codePoint) {
            $character = substr($text, $offset * 2, $codePoint > 0xFFFF ? 4 : 2);
            if (!Characters::isFormat($codePoint)) {
                $out[] = $lead . $character;
                $lead = '';
            } elseif ($out !== []) {
                $out[\count($out) - 1] .= $character;
            } else {
                $lead .= $character;
            }
        }
        if ($lead !== '') {
            $out[] = $lead;
        }

        return $out;
    }

    /**
     * Neighbouring glyphs that HarfBuzz built from the same characters, in
     * reading order, together covering all of the text of a run.
     *
     * @param list<Glyph> $glyphs
     *
     * @return list<array{int, int, int, int}> first and last glyph, start and end in the text
     */
    public static function clusters(array $glyphs, int $start, int $end, bool $rtl): array
    {
        $count = \count($glyphs);
        $out = [];
        for ($i = 0; $i < $count;) {
            $a = $rtl ? $count - 1 - $i : $i;
            $cluster = $glyphs[$a]->cluster;
            $b = $a;
            $next = $i + 1;
            $to = $end;
            for (; $next < $count; $next++) {
                $at = $rtl ? $count - 1 - $next : $next;
                if ($glyphs[$at]->cluster !== $cluster) {
                    $to = $glyphs[$at]->cluster;
                    break;
                }
                $b = $at;
            }
            // Characters that left no glyph belong to the cluster before them.
            $out[] = [min($a, $b), max($a, $b), $i === 0 ? $start : $cluster, $to];
            $i = $next;
        }

        return $out;
    }

    /**
     * Shares the text of every cluster between its glyphs, so that reading the
     * glyphs in order gives the original text. The first glyph takes what is
     * left over; when a cluster has more glyphs than characters (মো is three
     * glyphs), the last glyphs get an empty string.
     *
     * @param list<Glyph> $glyphs
     * @param string      $text   UTF-16BE
     *
     * @return array<int, string> UTF-16BE, by glyph
     */
    public static function glyphTexts(array $glyphs, string $text, int $start, int $end, bool $rtl): array
    {
        $out = array_fill(0, \count($glyphs), '');
        foreach (self::clusters($glyphs, $start, $end, $rtl) as [$first, $last, $from, $to]) {
            $units = self::units(Utf16::slice($text, $from, $to));
            $extra = max(0, \count($units) - ($last - $first + 1));
            for ($k = 0; $first + $k <= $last; $k++) {
                $out[$rtl ? $last - $k : $first + $k] = $k === 0
                    ? implode('', \array_slice($units, 0, $extra + 1))
                    : $units[$extra + $k] ?? '';
            }
        }

        return $out;
    }
}
