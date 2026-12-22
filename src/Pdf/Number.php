<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

/**
 * Numbers in PDF syntax. A port of `number.ts` in @jukto/core: both must
 * round the same way (half towards positive infinity).
 *
 * @internal
 */
final class Number
{
    public static function round(int|float $value): int
    {
        return (int) floor($value + 0.5);
    }

    /** Writes a number with at most three decimals. */
    public static function format(int|float $value): string
    {
        if (abs($value) >= 1e12) {
            return number_format(floor($value + 0.5), 0, '', '');
        }
        $thousandths = self::round($value * 1000);
        if ($thousandths === 0) {
            return '0';
        }
        $digits = abs($thousandths);
        $whole = ($thousandths < 0 ? '-' : '') . intdiv($digits, 1000);
        $fraction = $digits % 1000;

        return $fraction === 0 ? $whole : $whole . '.' . rtrim(\sprintf('%03d', $fraction), '0');
    }
}
