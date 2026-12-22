<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Text;

/**
 * Remembers what kind of character a code point is.
 *
 * @internal
 */
final class Characters
{
    /** @var array<int, bool> */
    private static array $format = [];
    /** @var array<int, bool> */
    private static array $mark = [];
    /** @var array<int, bool> */
    private static array $nonspacing = [];

    private static function matches(string $pattern, int $codePoint): bool
    {
        return preg_match($pattern, mb_chr($codePoint, 'UTF-8') ?: '') === 1;
    }

    /** Joiners and other characters without a shape. */
    public static function isFormat(int $codePoint): bool
    {
        return self::$format[$codePoint] ??= self::matches('/^\p{Cf}$/u', $codePoint);
    }

    public static function isMark(int $codePoint): bool
    {
        return self::$mark[$codePoint] ??= self::matches('/^\p{M}$/u', $codePoint);
    }

    public static function isNonspacing(int $codePoint): bool
    {
        return self::$nonspacing[$codePoint] ??= self::matches('/^\p{Mn}$/u', $codePoint);
    }

    /** What `\s` matches in JavaScript. */
    public static function isSpace(int $codePoint): bool
    {
        return $codePoint === 0x20
            || ($codePoint >= 0x09 && $codePoint <= 0x0D)
            || $codePoint === 0xA0
            || $codePoint === 0x1680
            || ($codePoint >= 0x2000 && $codePoint <= 0x200A)
            || $codePoint === 0x2028
            || $codePoint === 0x2029
            || $codePoint === 0x202F
            || $codePoint === 0x205F
            || $codePoint === 0x3000
            || $codePoint === 0xFEFF;
    }

    /** Characters of the category Zs. */
    public static function isSeparator(int $codePoint): bool
    {
        return $codePoint === 0x20
            || $codePoint === 0xA0
            || $codePoint === 0x1680
            || ($codePoint >= 0x2000 && $codePoint <= 0x200A)
            || $codePoint === 0x202F
            || $codePoint === 0x205F
            || $codePoint === 0x3000;
    }

    /**
     * Whether text needs more than one glyph per character placed side by
     * side, which is all that dompdf does.
     */
    public static function needShaping(string $utf8): bool
    {
        return preg_match(
            '/[^\p{Latin}\p{Greek}\p{Cyrillic}\p{Armenian}\p{Georgian}\p{Han}\p{Hiragana}\p{Katakana}'
            . '\p{Hangul}\p{Bopomofo}\p{Common}\p{Inherited}]|\p{M}/u',
            $utf8,
        ) === 1;
    }
}
