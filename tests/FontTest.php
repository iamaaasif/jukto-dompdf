<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests;

use Jukto\Dompdf\Exception\DamagedFontException;
use Jukto\Dompdf\Font\Bytes;
use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Font\Sfnt;
use Jukto\Dompdf\Pdf\Composite;
use Jukto\Dompdf\Pdf\GlyphPart;
use Jukto\Dompdf\Pdf\TrueTypeComposites;
use Jukto\Dompdf\Tests\Support\Corpus;
use Jukto\Dompdf\Tests\Support\CraftedFont;
use PHPUnit\Framework\TestCase;

final class FontTest extends TestCase
{
    public function testManyGroupsOfCharactersDoNotFillTheMemory(): void
    {
        $count = 200_000;
        $data = CraftedFont::manyGroups((string) file_get_contents(Corpus::fontPath('Noto Sans')), $count);
        memory_reset_peak_usage_if_there();
        $before = memory_get_usage();
        $font = new Font($data, 'Crafted');
        // One closure for each group took 180 MB.
        self::assertLessThan(100 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame(1, $font->glyph(0x20));
        self::assertSame(1 + 98_765 % 100, $font->glyph(0x20 + 98_765));
        self::assertSame(0, $font->glyph(0x20 + $count));
        self::assertSame(0, $font->glyph(0x1F));
    }

    public function testOutlinesThatAreNotThereDoNotFillTheMemory(): void
    {
        $data = (string) file_get_contents(Corpus::fontPath('Noto Sans Bengali'));
        [$at, $length] = Sfnt::tables(new Bytes($data))['loca'];
        // The last outline is said to end at 64 MB; the table has 160 KB.
        $data = substr_replace($data, pack('N', 0x4000000), $at + $length - 4, 4);
        $this->expectException(DamagedFontException::class);
        TrueTypeComposites::add($data, [new Composite([new GlyphPart(1, 0, 0), new GlyphPart(2, 0, 0)], 500)]);
    }
}

/** PHP 8.1 cannot reset it; the peak is then that of the whole run so far. */
function memory_reset_peak_usage_if_there(): void
{
    if (\function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
}
