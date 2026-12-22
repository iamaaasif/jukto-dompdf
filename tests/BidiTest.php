<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests;

use Jukto\Dompdf\Tests\Support\Corpus;
use Jukto\Dompdf\Text\Bidi;
use PHPUnit\Framework\TestCase;

final class BidiTest extends TestCase
{
    /** Unicode's own test for the algorithm. */
    public function testPassesBidiCharacterTest(): void
    {
        $file = Corpus::ROOT . '/tools/ucd/BidiCharacterTest.txt';
        $tested = 0;
        $wrong = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            [$characters, $direction, $base, $levels] = explode(';', $line);
            $codePoints = array_map(static fn (string $hex): int => (int) hexdec($hex), explode(' ', $characters));
            if (\in_array(0x2029, $codePoints, true)) {
                // Jukto shapes single lines, so there is never a second paragraph.
                continue;
            }
            [$actual, $actualBase] = Bidi::levels($codePoints, ['ltr', 'rtl', 'auto'][(int) $direction]);
            $right = $actualBase === (int) $base;
            foreach (explode(' ', $levels) as $i => $level) {
                $right = $right && ($level === 'x' || (int) $level === $actual[$i]);
            }
            if (!$right) {
                $wrong[] = $line;
            }
            $tested++;
        }
        self::assertSame([], $wrong);
        self::assertGreaterThan(90_000, $tested);
    }
}
