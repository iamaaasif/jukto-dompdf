<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests\Support;

use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Shaper\Glyph;
use Jukto\Dompdf\Shaper\GlyphRun;
use Jukto\Dompdf\Shaper\ShapedText;
use Jukto\Dompdf\Text\Utf16;

/** Reads the corpus that the JavaScript packages are tested with too. */
final class Corpus
{
    public const ROOT = __DIR__ . '/../../../..';

    /** The fonts by the name the corpus uses, in the order of `tests/support/fonts.ts`. */
    public const FONTS = [
        'Noto Sans Bengali' => 'NotoSansBengali-Regular.ttf',
        'Noto Sans Bengali OTF' => 'NotoSansBengali-Regular.otf',
        'Noto Serif Bengali' => 'NotoSerifBengali-Regular.ttf',
        'Hind Siliguri' => 'HindSiliguri-Regular.ttf',
        'Tiro Bangla' => 'TiroBangla-Regular.ttf',
        'Baloo Da 2' => 'BalooDa2-VF.ttf',
        'Noto Sans Devanagari' => 'NotoSansDevanagari-Regular.ttf',
        'Noto Sans Tamil' => 'NotoSansTamil-Regular.ttf',
        'Noto Naskh Arabic' => 'NotoNaskhArabic-Regular.ttf',
        'Noto Sans Hebrew' => 'NotoSansHebrew-Regular.ttf',
        'Noto Sans Thai' => 'NotoSansThai-Regular.ttf',
        'Noto Sans' => 'NotoSans-Regular.ttf',
        'Noto Sans KR' => 'NotoSansKR-Subset-CID.otf',
        'Inter' => 'Inter-VF.ttf',
    ];

    /** @var array<string, Font> */
    private static array $fonts = [];
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $cases = null;

    public static function fontPath(string $name): string
    {
        return self::ROOT . '/fonts/' . self::FONTS[$name];
    }

    public static function font(string $name): Font
    {
        return self::$fonts[$name] ??= Font::open(self::fontPath($name), $name);
    }

    /** @return array<string, array<string, mixed>> the cases by id, with every default filled in */
    public static function cases(): array
    {
        if (self::$cases === null) {
            self::$cases = [];
            foreach (glob(self::ROOT . '/corpus/cases/*.json') ?: [] as $file) {
                $set = self::json($file);
                foreach ($set['cases'] as $case) {
                    $case['font'] = (array) ($case['font'] ?? $set['font'] ?? 'Noto Sans Bengali');
                    self::$cases[$case['id']] = $case + ['size' => 18, 'language' => $set['language']];
                }
            }
        }

        return self::$cases;
    }

    /** @return array<string, mixed> */
    public static function expected(string $id): array
    {
        return self::json(self::ROOT . "/corpus/expected/$id.json");
    }

    /** @param array<string, mixed> $line of an expected case */
    public static function shaped(array $line): ShapedText
    {
        $runs = [];
        foreach ($line['runs'] as $run) {
            $glyphs = [];
            foreach ($run['glyphs'] as $glyph) {
                $glyphs[] = new Glyph(...$glyph);
            }
            $font = self::font($run['font']);
            $runs[] = new GlyphRun($font, $run['start'], $run['end'], $run['script'], $run['rtl'], $glyphs);
        }

        return new ShapedText(Utf16::fromUtf8($line['text']), $runs);
    }

    /**
     * The fonts of a case, in order of preference.
     *
     * @return non-empty-list<Font>
     */
    public static function fonts(string $id): array
    {
        $names = self::cases()[$id]['font'];
        $fonts = [self::font($names[0])];
        foreach (\array_slice($names, 1) as $name) {
            $fonts[] = self::font($name);
        }

        return $fonts;
    }

    /** @return array<string, string> fingerprints of the font objects by their ids */
    public static function objects(string $id): array
    {
        return self::json(self::ROOT . '/corpus/objects.json')[$id];
    }

    /** @return array<string, array{string}> a PHPUnit data set per case */
    public static function ids(): array
    {
        $ids = array_keys(self::cases());

        return array_combine($ids, array_map(static fn (string $id): array => [$id], $ids));
    }

    /** @return array<string, mixed> */
    private static function json(string $file): array
    {
        return json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
    }
}
