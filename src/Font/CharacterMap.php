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
    /** @var list<int> glyph of the first character, or where the table has it */
    private array $firsts = [];
    /** @var list<int|null> what to add to a glyph from the table; `null` when the glyphs follow each other */
    private array $deltas = [];
    /** Bytes of a glyph in the table. */
    private int $size = 2;
    /** 0 when all characters of a range have the same glyph. */
    private int $step = 1;
    private int $mask = 0xFFFF;
    private Bytes $table;
    private bool $symbol = false;

    public function __construct(string $data)
    {
        $table = $this->table = new Bytes($data);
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

    private function add(int $start, int $end, int $first, ?int $delta = null): void
    {
        $this->starts[] = $start;
        $this->ends[] = $end;
        $this->firsts[] = $first;
        $this->deltas[] = $delta;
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
                if ($ranges[$i] === 0) {
                    $this->add($start, $ends[$i], $start + $deltas[$i]);
                } else {
                    $this->add($start, $ends[$i], $rangesAt + $i * 2 + $ranges[$i], $deltas[$i]);
                }
            }
        } elseif ($format === 12 || $format === 13) {
            $this->step = $format === 12 ? 1 : 0;
            $this->mask = 0xFFFFFFFF;
            $count = $table->u32($at + 12);
            $groups = $table->u32s($at + 16, $count * 3);
            for ($i = 0; $i < $count * 3; $i += 3) {
                $this->add($groups[$i], $groups[$i + 1], $groups[$i + 2]);
            }
        } elseif ($format === 6) {
            $start = $table->u16($at + 6);
            $this->add($start, $start + $table->u16($at + 8) - 1, $at + 10, 0);
        } elseif ($format === 0) {
            $this->size = 1;
            $this->add(0, 255, $at + 6, 0);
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

        $offset = $codePoint - $this->starts[$low];
        $delta = $this->deltas[$low];
        if ($delta === null) {
            return ($this->firsts[$low] + $offset * $this->step) & $this->mask;
        }
        $position = $this->firsts[$low] + $offset * $this->size;
        if ($position + $this->size > $this->table->length) {
            return 0;
        }
        $glyph = $this->size === 1 ? $this->table->u8($position) : $this->table->u16($position);

        return $glyph === 0 ? 0 : ($glyph + $delta) & 0xFFFF;
    }
}
