<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Font;

use Jukto\Dompdf\Exception\DamagedFontException;

/**
 * Reads the little of a CFF table that PDF needs: the CID of every glyph in a
 * CID-keyed font (Adobe Technical Note 5176). A port of `cff.ts` in @jukto/core.
 *
 * @internal
 */
final class Cff
{
    private const OP_CHARSET = 15;
    private const OP_ROS = 0x0C1E;

    /**
     * The CID of each glyph, or `null` when the font is not CID-keyed.
     *
     * @return list<int>|null
     */
    public static function charset(string $table, int $glyphCount): ?array
    {
        $cff = new Bytes($table);
        try {
            [, $end] = self::index($cff, $cff->u8(2));
            [$items] = self::index($cff, $end);
            if ($items === []) {
                return null;
            }
            $dict = self::dict($cff->slice($items[0][0], $items[0][1] - $items[0][0]));
            if (!isset($dict[self::OP_ROS])) {
                return null;
            }
            $at = $dict[self::OP_CHARSET][0] ?? 0;
            // Predefined charsets do not exist for CID-keyed fonts; treat them as identity.
            if ($at <= 2) {
                return range(0, $glyphCount - 1);
            }
            $format = $cff->u8($at++);
            $cids = [0];
            while (\count($cids) < $glyphCount) {
                $first = $cff->u16($at);
                $at += 2;
                $left = 0;
                if ($format === 1) {
                    $left = $cff->u8($at++);
                } elseif ($format === 2) {
                    $left = $cff->u16($at);
                    $at += 2;
                }
                for ($k = 0; $k <= $left && \count($cids) < $glyphCount; $k++) {
                    $cids[] = ($first + $k) & 0xFFFF;
                }
            }

            return $cids;
        } catch (DamagedFontException) {
            return null;
        }
    }

    /**
     * Reads a CFF INDEX.
     *
     * @return array{list<array{int, int}>, int} where its items start and end, and its own end
     */
    private static function index(Bytes $cff, int $at): array
    {
        $count = $cff->u16($at);
        if ($count === 0) {
            return [[], $at + 2];
        }
        $size = $cff->u8($at + 2);
        if ($size < 1 || $size > 4) {
            throw new DamagedFontException('The font is damaged: bad offset size');
        }
        $offset = static function (int $i) use ($cff, $at, $size): int {
            $value = 0;
            for ($k = 0; $k < $size; $k++) {
                $value = $value * 256 + $cff->u8($at + 3 + $i * $size + $k);
            }

            return $value;
        };
        $base = $at + 3 + ($count + 1) * $size - 1;
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = [$base + $offset($i), $base + $offset($i + 1)];
        }

        return [$items, $base + $offset($count)];
    }

    /**
     * Integer operands per operator; real numbers count as 0, nothing here needs them.
     *
     * @return array<int, list<int>>
     */
    private static function dict(string $data): array
    {
        $out = [];
        $operands = [];
        $length = \strlen($data);
        $i = 0;
        $next = static function () use ($data, $length, &$i): int {
            return $i < $length ? \ord($data[$i++]) : 0;
        };
        while ($i < $length) {
            $b = $next();
            if ($b <= 21) {
                $out[$b === 12 ? 0x0C00 | $next() : $b] = $operands;
                $operands = [];
            } elseif ($b === 28) {
                $value = ($next() << 8) | $next();
                $operands[] = $value >= 0x8000 ? $value - 0x10000 : $value;
            } elseif ($b === 29) {
                $value = ($next() << 24) | ($next() << 16) | ($next() << 8) | $next();
                $operands[] = $value >= 0x80000000 ? $value - 0x100000000 : $value;
            } elseif ($b === 30) {
                while ($i < $length && ($next() & 0x0F) !== 0x0F) {
                    continue;
                }
                $operands[] = 0;
            } elseif ($b >= 32 && $b <= 246) {
                $operands[] = $b - 139;
            } elseif ($b >= 247 && $b <= 250) {
                $operands[] = ($b - 247) * 256 + $next() + 108;
            } elseif ($b >= 251 && $b <= 254) {
                $operands[] = -($b - 251) * 256 - $next() - 108;
            }
        }

        return $out;
    }
}
