<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests;

use Jukto\Dompdf\Exception\JuktoException;
use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Shaper\Glyph;
use Jukto\Dompdf\Shaper\Shaper;
use Jukto\Dompdf\Shaper\ShapingOptions;
use Jukto\Dompdf\Tests\Support\Corpus;
use Jukto\Dompdf\Tests\Support\CraftedFont;
use Jukto\Dompdf\Text\Utf16;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

/** What every shaper has to do. */
abstract class CorpusShaperTestCase extends TestCase
{
    abstract protected static function shaper(): Shaper;

    #[DataProviderExternal(Corpus::class, 'ids')]
    public function testShapesTheCorpusLikeTheJavaScriptPackages(string $id): void
    {
        $case = Corpus::cases()[$id];
        $fonts = Corpus::fonts($id);
        $options = new ShapingOptions($case['language'], array_map(intval(...), $case['features'] ?? []));
        if (isset($case['letterSpacing'])) {
            $options = $options->withoutLigatures();
        }
        // Spacing and justifying change the advances afterwards.
        $spaced = isset($case['letterSpacing']) || ($case['align'] ?? '') === 'justify';

        $lines = Corpus::expected($id)['lines'];
        $results = static::shaper()->shape(array_column($lines, 'text'), $fonts, $options);
        self::assertCount(\count($lines), $results);
        foreach ($lines as $i => $line) {
            $shaped = $results[$i];
            self::assertSame($line['text'], Utf16::toUtf8($shaped->text));
            self::assertSame([], $shaped->missing);
            $actual = [];
            foreach ($shaped->runs as $run) {
                $actual[] = [
                    'font' => $run->font->name,
                    'start' => $run->start,
                    'end' => $run->end,
                    'script' => $run->script,
                    'rtl' => $run->rtl,
                    'glyphs' => array_map(static fn (Glyph $g): array => [
                        $g->id, $g->cluster, $spaced ? 0 : $g->advance, $g->x, $g->y,
                    ], $run->glyphs),
                ];
            }
            if ($spaced) {
                foreach ($line['runs'] as &$run) {
                    foreach ($run['glyphs'] as &$glyph) {
                        $glyph[2] = 0;
                    }
                }
                unset($run, $glyph);
            }
            self::assertSame($line['runs'], $actual, $line['text']);
        }
    }

    public function testSaysWhichCharactersAreMissing(): void
    {
        $font = Corpus::font('Noto Sans Bengali');
        [$shaped] = static::shaper()->shape(["ক\u{D55C}\u{200D}한"], [$font], new ShapingOptions());
        self::assertSame([0xD55C], $shaped->missing);
        [$empty] = static::shaper()->shape([''], [$font], new ShapingOptions());
        self::assertSame([], $empty->runs);
    }

    public function testDoesNotMissWhatHarfBuzzMakesItself(): void
    {
        // Special spaces come from the normal one, and é from e and an accent.
        $font = Corpus::font('Hind Siliguri');
        self::assertFalse($font->has(0x2009) || $font->has(0x301));
        $texts = ["মোট\u{2009}মূল্য", "৳\u{202F}১২", "ক\u{A0}খ"];
        if (class_exists(\Normalizer::class)) {
            $texts[] = "cafe\u{301}s";
        }
        foreach (static::shaper()->shape($texts, [$font], new ShapingOptions()) as $i => $line) {
            self::assertSame([], $line->missing, $texts[$i]);
        }
    }

    public function testRefusesAFontThatMultipliesItsGlyphs(): void
    {
        $data = (string) file_get_contents(Corpus::fontPath('Noto Sans'));
        $glyph = Corpus::font('Noto Sans')->glyph(0x61);
        $font = new Font(CraftedFont::multiplying($data, $glyph), 'Crafted');
        $this->expectException(JuktoException::class);
        $this->expectExceptionMessageMatches('/turns 1 characters into \d+ glyphs/');
        static::shaper()->shape(['a'], [$font], new ShapingOptions());
    }

    public function testSubsetsToTheGlyphsAskedFor(): void
    {
        foreach (['Noto Sans Bengali', 'Baloo Da 2', 'Noto Sans KR'] as $name) {
            $font = Corpus::font($name);
            $glyph = $font->glyph($name === 'Noto Sans KR' ? 0xAC00 : 0x995);
            $file = static::shaper()->subset($font, [$glyph]);
            self::assertNotNull($file, $name);
            self::assertLessThan(\strlen($font->data()) / 2, \strlen($file), $name);
            self::assertStringNotContainsString('GSUB', substr($file, 0, 400));
            self::assertStringNotContainsString('gvar', substr($file, 0, 400));
        }
    }
}
