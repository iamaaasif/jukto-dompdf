<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Font;

/**
 * The `cmap` table: which glyph a character has.
 *
 * @internal
 */
final class CharacterMap
{
    /** Platform and encoding of the subtables, best first; the order HarfBuzz uses. */
    private const PREFERRED = ['3,0', '3,10', '0,6', '0,4', '3,1', '0,3', '0,2', '0,1', '0,0', '1,0'];

    /** @var list<int> */
    private array $starts = [];
    /** @var list<int> */
    private array $ends = [];
    /** @var list<\Closure(int): int> */
    private array $glyphs = [];
    private bool $symbol = false;

    public function __construct(string $data)
    {
        $table = new Bytes($data);
        $offsets = [];
        $count = $table->u16(2);
        for ($i = 0; $i < $count; $i++) {
            $record = 4 + $i * 8;
            $offsets[$table->u16($record) . ',' . $table->u16($record + 2)] ??= $table->u32($record + 4);
        }
        foreach (self::PREFERRED as $encoding) {
            if (isset($offsets[$encoding])) {
                $this->symbol = $encoding === '3,0';
                $this->read($table, $offsets[$encoding]);

                return;
            }
        }
    }

    /** @param \Closure(int): int $glyph */
    private function add(int $start, int $end, \Closure $glyph): void
    {
        $this->starts[] = $start;
        $this->ends[] = $end;
        $this->glyphs[] = $glyph;
    }

    private function read(Bytes $table, int $at): void
    {
        $format = $table->u16($at);
        if ($format === 4) {
            $count = $table->u16($at + 6) >> 1;
            $ends = $table->u16s($at + 14, $count);
            $starts = $table->u16s($at + 16 + $count * 2, $count);
            $deltas = $table->u16s($at + 16 + $count * 4, $count);
            $rangesAt = $at + 16 + $count * 6;
            $ranges = $table->u16s($rangesAt, $count);
            foreach ($starts as $i => $start) {
                if ($start === 0xFFFF) {
                    continue;
                }
                $delta = $deltas[$i];
                $range = $ranges[$i];
                $this->add($start, $ends[$i], $range === 0
                    ? static fn (int $cp): int => ($cp + $delta) & 0xFFFF
                    : static function (int $cp) use ($table, $rangesAt, $i, $range, $start, $delta): int {
                        $position = $rangesAt + $i * 2 + $range + ($cp - $start) * 2;
                        $glyph = $position + 2 <= $table->length ? $table->u16($position) : 0;

                        return $glyph === 0 ? 0 : ($glyph + $delta) & 0xFFFF;
                    });
            }
        } elseif ($format === 12 || $format === 13) {
            $count = $table->u32($at + 12);
            $groups = $table->u32s($at + 16, $count * 3);
            for ($i = 0; $i < $count * 3; $i += 3) {
                [$start, $glyph] = [$groups[$i], $groups[$i + 2]];
                $step = $format === 12 ? 1 : 0;
                $this->add($start, $groups[$i + 1], static fn (int $cp): int => $glyph + ($cp - $start) * $step);
            }
        } elseif ($format === 6) {
            $start = $table->u16($at + 6);
            $glyphs = $table->u16s($at + 10, $table->u16($at + 8));
            $this->add($start, $start + \count($glyphs) - 1, static fn (int $cp): int => $glyphs[$cp - $start]);
        } elseif ($format === 0) {
            $this->add(0, 255, static fn (int $cp): int => $table->u8($at + 6 + $cp));
        }
    }

    /** The glyph of a character, or 0. */
    public function glyph(int $codePoint): int
    {
        $glyph = $this->find($codePoint);

        // Symbol fonts keep their characters in the private use area.
        return $glyph === 0 && $this->symbol && $codePoint <= 0xFF ? $this->find(0xF000 + $codePoint) : $glyph;
    }

    private function find(int $codePoint): int
    {
        $low = 0;
        $high = \count($this->ends) - 1;
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($this->ends[$middle] < $codePoint) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        if (!isset($this->ends[$low]) || $codePoint < $this->starts[$low] || $codePoint > $this->ends[$low]) {
            return 0;
        }

        return $this->glyphs[$low]($codePoint);
    }
}
