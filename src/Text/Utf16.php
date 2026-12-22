<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Text;

/**
 * Text as UTF-16BE bytes. HarfBuzz clusters, PDF strings and the JavaScript
 * packages all count in UTF-16 units, so offsets mean the same everywhere.
 *
 * @internal
 */
final class Utf16
{
    public static function fromUtf8(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    }

    public static function toUtf8(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-8', 'UTF-16BE');
    }

    /** Number of UTF-16 units. */
    public static function length(string $text): int
    {
        return \strlen($text) >> 1;
    }

    public static function slice(string $text, int $start, int $end): string
    {
        return substr($text, $start * 2, ($end - $start) * 2);
    }

    /**
     * Splits text into code points.
     *
     * @return array<int, int> code points by their offset
     */
    public static function codePoints(string $text): array
    {
        $out = [];
        if ($text === '') {
            return $out;
        }
        /** @var array<int, int> $units */
        $units = unpack('n*', $text);
        $count = \count($units);
        for ($i = 1; $i <= $count; $i++) {
            $unit = $units[$i];
            if ($unit >= 0xD800 && $unit <= 0xDBFF && $i < $count && ($units[$i + 1] & 0xFC00) === 0xDC00) {
                $out[$i - 1] = 0x10000 + (($unit - 0xD800) << 10) + ($units[$i + 1] - 0xDC00);
                $i++;
            } else {
                $out[$i - 1] = $unit;
            }
        }

        return $out;
    }

    /** The characters of a text in the opposite order. */
    public static function reverse(string $text): string
    {
        $out = '';
        $length = \strlen($text);
        for ($i = 0; $i < $length; $i += 2) {
            $high = \ord($text[$i]);
            $size = $high >= 0xD8 && $high <= 0xDB && $i + 4 <= $length ? 4 : 2;
            $out = substr($text, $i, $size) . $out;
            $i += $size - 2;
        }

        return $out;
    }
}
