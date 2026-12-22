<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Text;

/**
 * Sorted, non-overlapping code point ranges with a small number attached.
 *
 * @internal
 */
final class RangeTable
{
    /** @var list<int> */
    private array $starts = [];
    /** @var list<int> */
    private array $ends = [];
    /** @var list<int> */
    private array $values = [];
    private int $last = 0;

    public function __construct(string $encoded)
    {
        $at = 0;
        foreach (explode(';', $encoded) as $row) {
            [$gap, $length, $value] = explode(',', $row);
            $this->starts[] = $at += (int) base_convert($gap, 36, 10);
            $this->ends[] = $at += (int) base_convert($length, 36, 10);
            $this->values[] = (int) base_convert($value, 36, 10);
        }
    }

    /** The value for a code point, or -1 outside every range. */
    public function get(int $codePoint): int
    {
        // Text stays inside one block most of the time.
        $last = $this->last;
        if ($codePoint >= $this->starts[$last] && $codePoint <= $this->ends[$last]) {
            return $this->values[$last];
        }
        $low = 0;
        $high = \count($this->starts) - 1;
        while ($low <= $high) {
            $middle = ($low + $high) >> 1;
            if ($codePoint < $this->starts[$middle]) {
                $high = $middle - 1;
            } elseif ($codePoint > $this->ends[$middle]) {
                $low = $middle + 1;
            } else {
                $this->last = $middle;

                return $this->values[$middle];
            }
        }

        return -1;
    }
}
