<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests;

use Jukto\Dompdf\Exception\ShaperException;
use Jukto\Dompdf\Shaper\FfiShaper;
use Jukto\Dompdf\Shaper\Shaper;
use Jukto\Dompdf\Tests\Support\Corpus;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('ffi')]
final class FfiShaperTest extends CorpusShaperTestCase
{
    private static ?FfiShaper $shaper = null;

    protected static function shaper(): Shaper
    {
        return self::$shaper ??= new FfiShaper();
    }

    public function testSaysWhyItCannotStart(): void
    {
        $this->expectException(ShaperException::class);
        $this->expectExceptionMessage('/nowhere/libharfbuzz.so.0');
        new FfiShaper('/nowhere/libharfbuzz.so.0');
    }

    public function testWorksWithoutTheSubsettingLibrary(): void
    {
        $shaper = new FfiShaper(null, '/nowhere/libharfbuzz-subset.so.0');
        self::assertNull($shaper->subset(Corpus::font('Noto Sans Bengali'), [5]));
        self::assertFalse($shaper->prefersBatches());
        self::assertMatchesRegularExpression('/^\d+\.\d+/', $shaper->version());
    }
}
