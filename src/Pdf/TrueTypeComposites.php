<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

use Jukto\Dompdf\Exception\DamagedFontException;
use Jukto\Dompdf\Font\Bytes;
use Jukto\Dompdf\Font\Sfnt;

/**
 * Adds glyphs made of existing ones to a TrueType font. A port of
 * `truetype.ts` in @jukto/core.
 *
 * @internal
 */
final class TrueTypeComposites
{
    /** Tables PDF uses of a TrueType font (ISO 32000-1, 9.9). */
    private const KEEP = ['cvt ', 'fpgm', 'glyf', 'head', 'hhea', 'hmtx', 'loca', 'maxp', 'prep'];

    private const ARGS_ARE_WORDS = 0x0001;
    private const ARGS_ARE_XY = 0x0002;
    private const MORE_COMPONENTS = 0x0020;

    /** @var list<int> */
    private array $offsets;

    private function __construct(private readonly Bytes $glyf, Bytes $loca, bool $long, private readonly int $glyphCount)
    {
        $this->offsets = $long
            ? $loca->u32s(0, $glyphCount + 1)
            : array_map(static fn (int $half): int => $half * 2, $loca->u16s(0, $glyphCount + 1));
    }

    /**
     * Drops every table PDF does not use and appends the composites.
     *
     * @param string                    $file       a font file with one face
     * @param non-empty-list<Composite> $composites
     *
     * @return array{string, int, array{int, int, int, int}} the file, the ID of the first new glyph, the font's box
     */
    public static function add(string $file, array $composites): array
    {
        $source = new Bytes($file);
        $tables = [];
        foreach (Sfnt::tables($source) as $tag => [$at, $length]) {
            if (\in_array($tag, self::KEEP, true)) {
                $tables[$tag] = $source->slice($at, $length);
            }
        }
        $head = new Bytes($tables['head'] ?? '');
        $hhea = new Bytes($tables['hhea'] ?? '');
        $maxp = new Bytes($tables['maxp'] ?? '');
        $hmtx = new Bytes($tables['hmtx'] ?? '');
        $first = $maxp->u16(4);
        $glyf = new Bytes($tables['glyf'] ?? '');
        $builder = new self($glyf, new Bytes($tables['loca'] ?? ''), $head->i16(50) === 1, $first);

        // Metrics: spelled out for every glyph, because the short form only
        // works when all glyphs at the end share one advance.
        $metricCount = min($hhea->u16(34), $first);
        $metrics = $hmtx->slice(0, $metricCount * 4);
        if ($metricCount < $first) {
            $advance = $hmtx->slice(($metricCount - 1) * 4, 2);
            $metrics .= $advance . implode(
                $advance,
                str_split($hmtx->slice($metricCount * 4, ($first - $metricCount) * 2), 2),
            );
        }

        $offsets = $builder->offsets;
        $end = $offsets[$first] + ($offsets[$first] & 1);
        // Tables are padded to four bytes, and some fonts leave that out of the
        // length. Anything more is damage, and would reserve up to 4 GB.
        if ($end > \strlen($glyf->data) + 4) {
            throw new DamagedFontException('The font is damaged: its outlines end after their table');
        }
        $offsets[$first] = $end;
        $outlines = str_pad(substr($glyf->data, 0, $end), $end, "\0");
        $mostParts = $maxp->u16(28);
        $box = [$head->i16(36), $head->i16(38), $head->i16(40), $head->i16(42)];
        $unitsPerEm = $head->u16(18);
        foreach ($composites as $composite) {
            $metrics .= pack('n', min((int) floor($composite->width * $unitsPerEm / 1000 + 0.5), 0xFFFF));
            $glyph = $builder->composite($composite->parts);
            if ($glyph === null) {
                $metrics .= "\0\0";
            } else {
                [$data, $own] = $glyph;
                $outlines .= $data;
                $end += \strlen($data);
                $metrics .= pack('n', $own[0] & 0xFFFF);
                $mostParts = max($mostParts, \count($composite->parts));
                $box = self::union($box, $own);
            }
            $offsets[] = $end;
        }

        // The short format stores half offsets, so it needs even ones below 128 KB.
        $short = $end < 0x20000;
        foreach ($offsets as $offset) {
            $short = $short && ($offset & 1) === 0;
        }
        $total = $first + \count($composites);
        $tables['glyf'] = $outlines;
        $tables['loca'] = $short
            ? pack('n*', ...array_map(static fn (int $offset): int => $offset >> 1, $offsets))
            : pack('N*', ...$offsets);
        $tables['hmtx'] = $metrics;
        $tables['head'] = self::patch($head->data, [
            8 => "\0\0\0\0",
            36 => pack('n4', ...array_map(static fn (int $n): int => $n & 0xFFFF, $box)),
            50 => $short ? "\0\0" : "\0\1",
        ]);
        $tables['hhea'] = self::patch($hhea->data, [34 => pack('n', $total)]);
        // Upper bounds are enough for these limits.
        $tables['maxp'] = self::patch($maxp->data, [
            4 => pack('n', $total),
            10 => pack('n', min(max($maxp->u16(6), $maxp->u16(10)) * $mostParts, 0xFFFF)),
            12 => pack('n', min(max($maxp->u16(8), $maxp->u16(12)) * $mostParts, 0xFFFF)),
            28 => pack('n', $mostParts),
            30 => pack('n', ($maxp->u16(30) + 1) & 0xFFFF),
        ]);

        return [Sfnt::build($source->u32(0), $tables), $first, $box];
    }

    /** @param array<int, string> $changes by offset */
    private static function patch(string $table, array $changes): string
    {
        foreach ($changes as $at => $value) {
            $table = substr_replace($table, $value, $at, \strlen($value));
        }

        return $table;
    }

    /**
     * @param array{int, int, int, int} $a
     * @param array{int, int, int, int} $b
     *
     * @return array{int, int, int, int}
     */
    private static function union(array $a, array $b): array
    {
        return [min($a[0], $b[0]), min($a[1], $b[1]), max($a[2], $b[2]), max($a[3], $b[3])];
    }

    /** @return array{int, int, int, int}|null */
    private function box(int $glyph): ?array
    {
        if ($glyph >= $this->glyphCount || $this->offsets[$glyph + 1] <= $this->offsets[$glyph]) {
            return null;
        }
        $at = $this->offsets[$glyph];

        return [$this->glyf->i16($at + 2), $this->glyf->i16($at + 4), $this->glyf->i16($at + 6), $this->glyf->i16($at + 8)];
    }

    /**
     * Encodes a composite glyph that places existing glyphs side by side.
     *
     * @param non-empty-list<GlyphPart> $parts
     *
     * @return array{string, array{int, int, int, int}}|null `null` when nothing is visible
     */
    private function composite(array $parts): ?array
    {
        $visible = [];
        foreach ($parts as $part) {
            $box = $this->box($part->id);
            if ($box !== null) {
                $visible[] = [$part, $box];
            }
        }
        if ($visible === []) {
            return null;
        }
        $box = [32767, 32767, -32768, -32768];
        $data = '';
        $last = \count($visible) - 1;
        foreach ($visible as $i => [$part, $own]) {
            [$x, $y] = [$part->x, $part->y];
            $box = self::union($box, [$own[0] + $x, $own[1] + $y, $own[2] + $x, $own[3] + $y]);
            $words = min($x, $y) < -128 || max($x, $y) > 127;
            $flags = self::ARGS_ARE_XY | ($words ? self::ARGS_ARE_WORDS : 0) | ($i < $last ? self::MORE_COMPONENTS : 0);
            $data .= pack('nn', $flags, $part->id)
                . ($words ? pack('nn', $x & 0xFFFF, $y & 0xFFFF) : pack('CC', $x & 0xFF, $y & 0xFF));
        }

        return [
            "\xFF\xFF" . pack('n4', ...array_map(static fn (int $n): int => $n & 0xFFFF, $box)) . $data,
            $box,
        ];
    }
}
