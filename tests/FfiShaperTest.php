<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests;

use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Shaper\FfiShaper;
use Jukto\Dompdf\Shaper\Glyph;
use Jukto\Dompdf\Shaper\ShapingOptions;
use Jukto\Dompdf\Tests\Support\Corpus;
use Jukto\Dompdf\Text\Utf16;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('ffi')]
final class FfiShaperTest extends TestCase
{
    private static ?FfiShaper $shaper = null;

    private static function shaper(): FfiShaper
    {
        return self::$shaper ??= new FfiShaper();
    }

    #[DataProviderExternal(Corpus::class, 'ids')]
    public function testShapesTheCorpusLikeTheJavaScriptPackages(string $id): void
    {
        $case = Corpus::cases()[$id];
        $fonts = array_map(Corpus::font(...), $case['font']);
        $options = new ShapingOptions($case['language'], array_map(intval(...), $case['features'] ?? []));
        if (isset($case['letterSpacing'])) {
            $options = $options->withoutLigatures();
        }
        // Spacing and justifying change the advances afterwards.
        $spaced = isset($case['letterSpacing']) || ($case['align'] ?? '') === 'justify';

        foreach (Corpus::expected($id)['lines'] as $line) {
            [$shaped] = self::shaper()->shape([$line['text']], $fonts, $options);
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

    public function testSubsetsToTheGlyphsAskedFor(): void
    {
        foreach (['Noto Sans Bengali', 'Baloo Da 2', 'Noto Sans KR'] as $name) {
            $font = Corpus::font($name);
            $glyph = $font->glyph($name === 'Noto Sans KR' ? 0xAC00 : 0x995);
            $file = self::shaper()->subset($font, [$glyph]);
            self::assertNotNull($file, $name);
            self::assertLessThan(\strlen($font->data()) / 2, \strlen($file), $name);
            self::assertStringNotContainsString('GSUB', substr($file, 0, 400));
        }
    }
}
