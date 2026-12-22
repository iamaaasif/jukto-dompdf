<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests;

use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Pdf\FontUsage;
use Jukto\Dompdf\Pdf\LineWriter;
use Jukto\Dompdf\Shaper\Glyph;
use Jukto\Dompdf\Shaper\GlyphRun;
use Jukto\Dompdf\Shaper\ShapedText;
use Jukto\Dompdf\Tests\Support\Corpus;
use Jukto\Dompdf\Text\Utf16;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

final class LineWriterTest extends TestCase
{
    /** The JavaScript writer and this one must agree on every byte. */
    #[DataProviderExternal(Corpus::class, 'ids')]
    public function testWritesTheOperatorsOfTheCorpus(string $id): void
    {
        $expected = Corpus::expected($id);
        $size = Corpus::cases()[$id]['size'];
        /** @var array<string, FontUsage> $usages */
        $usages = [];
        $usageOf = static function (Font $font) use (&$usages): FontUsage {
            return $usages[$font->name] ??= new FontUsage($font);
        };
        $keyOf = static fn (Font $font, int $resource): string => 'J'
            . array_search($font->name, array_keys(Corpus::FONTS), true)
            . ($resource === 0 ? '' : "_$resource");

        $operators = '';
        foreach ($expected['lines'] as $line) {
            $runs = array_map(static fn (array $run): GlyphRun => new GlyphRun(
                Corpus::font($run['font']),
                $run['start'],
                $run['end'],
                $run['script'],
                $run['rtl'],
                array_map(static fn (array $glyph): Glyph => new Glyph(...$glyph), $run['glyphs']),
            ), $line['runs']);
            $shaped = new ShapedText(Utf16::fromUtf8($line['text']), $runs);
            $operators .= LineWriter::write($shaped, 40 + $line['x'], 270 + $line['y'], $size, $usageOf, $keyOf);
        }

        self::assertSame($expected['operators'], $operators);
    }
}
