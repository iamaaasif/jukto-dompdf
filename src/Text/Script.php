<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Text;

/**
 * Scripts and user-perceived characters. A port of `script.ts` in @jukto/core.
 *
 * @internal
 */
final class Script
{
    /** Tag of characters shared between scripts: digits, punctuation, marks. */
    public const COMMON = 'Zyyy';

    /** Scripts whose letters join, so neighbouring runs change the shapes. */
    public const JOINING = [
        'Adlm' => true, 'Arab' => true, 'Chrs' => true, 'Mand' => true, 'Mani' => true, 'Mong' => true,
        'Nkoo' => true, 'Ougr' => true, 'Phag' => true, 'Phlp' => true, 'Rohg' => true, 'Sogd' => true,
        'Syrc' => true,
    ];

    private static ?self $instance = null;

    /** @var list<string> */
    private readonly array $tags;
    private readonly RangeTable $scripts;
    private readonly RangeTable $extensions;
    /** @var list<list<string>> */
    private readonly array $extensionSets;
    private readonly RangeTable $linkers;

    private function __construct()
    {
        $this->tags = explode(' ', UnicodeData::SCRIPT_TAGS);
        $this->scripts = new RangeTable(UnicodeData::SCRIPT_RANGES);
        $this->extensions = new RangeTable(UnicodeData::EXTENSION_RANGES);
        $this->extensionSets = array_map(
            fn (string $set): array => array_map(fn (string $i): string => $this->tags[(int) $i], explode('.', $set)),
            explode(' ', UnicodeData::EXTENSION_SETS),
        );
        $this->linkers = new RangeTable(UnicodeData::LINKER_RANGES);
    }

    public static function get(): self
    {
        return self::$instance ??= new self();
    }

    /** ISO 15924 tag of a code point; Common and Inherited both give `Zyyy`. */
    public function of(int $codePoint): string
    {
        $i = $this->scripts->get($codePoint);

        return $i < 0 ? self::COMMON : $this->tags[$i];
    }

    /**
     * Scripts a shared character is used with, when Unicode limits them.
     *
     * @return list<string>|null
     */
    public function extensions(int $codePoint): ?array
    {
        $i = $this->extensions->get($codePoint);

        return $i < 0 ? null : $this->extensionSets[$i];
    }

    /** Characters that never start a new cluster. */
    private static function isExtender(int $codePoint): bool
    {
        return $codePoint >= 0x300
            && ($codePoint === 0x200C
                || $codePoint === 0x200D
                || ($codePoint >= 0x1F3FB && $codePoint <= 0x1F3FF)
                || preg_match('/^\p{M}$/u', mb_chr($codePoint, 'UTF-8') ?: '') === 1);
    }

    /** Characters that draw nothing, so a font without them is not missing a glyph. */
    public static function isInvisible(int $cp): bool
    {
        return $cp < 0x20
            || ($cp >= 0x7F && $cp <= 0x9F)
            || $cp === 0xAD
            || $cp === 0x34F
            || $cp === 0x61C
            || $cp === 0x115F
            || $cp === 0x1160
            || $cp === 0x17B4
            || $cp === 0x17B5
            || ($cp >= 0x180B && $cp <= 0x180F)
            || ($cp >= 0x200B && $cp <= 0x200F)
            || ($cp >= 0x202A && $cp <= 0x202E)
            || ($cp >= 0x2060 && $cp <= 0x206F)
            || $cp === 0x3164
            || ($cp >= 0xFE00 && $cp <= 0xFE0F)
            || $cp === 0xFEFF
            || $cp === 0xFFA0
            || ($cp >= 0xFFF0 && $cp <= 0xFFF8)
            || ($cp >= 0x1BCA0 && $cp <= 0x1BCA3)
            || ($cp >= 0x1D173 && $cp <= 0x1D17A)
            || ($cp >= 0xE0000 && $cp <= 0xE0FFF);
    }

    /** Whether text has nothing but joiners and other characters that draw nothing. */
    public static function isBlank(string $utf8): bool
    {
        // Most text starts with something visible.
        if ($utf8 === '' || $utf8[0] >= ' ' && $utf8[0] < "\x7F") {
            return false;
        }
        foreach (Utf16::codePoints(Utf16::fromUtf8($utf8)) as $codePoint) {
            if (!self::isInvisible($codePoint) || $codePoint === 0xAD) {
                return false;
            }
        }

        return true;
    }

    /**
     * Offsets where a user-perceived character starts. Marks, joiners and
     * consonants joined by a virama (ক্ষু) stay with what comes before them.
     *
     * @param array<int, int> $codePoints by offset
     *
     * @return list<int>
     */
    public function clusters(array $codePoints): array
    {
        $starts = [];
        $joinNext = false;
        foreach ($codePoints as $offset => $codePoint) {
            $extender = self::isExtender($codePoint);
            if ($offset === 0 || !($extender || ($joinNext && $this->of($codePoint) !== self::COMMON))) {
                $starts[] = $offset;
            }
            if ($this->linkers->get($codePoint) >= 0 || $codePoint === 0x200D) {
                $joinNext = true;
            } elseif (!$extender) {
                $joinNext = false;
            }
        }

        return $starts;
    }
}
