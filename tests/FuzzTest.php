<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests;

use Dompdf\Dompdf;
use Dompdf\Options;
use Jukto\Dompdf\Exception\JuktoException;
use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Jukto;
use Jukto\Dompdf\JuktoCanvas;
use Jukto\Dompdf\Pdf\DocumentFonts;
use Jukto\Dompdf\Shaper\FfiShaper;
use Jukto\Dompdf\Shaper\ShapingOptions;
use Jukto\Dompdf\Tests\Support\Corpus;
use Jukto\Dompdf\Tests\Support\Pdf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Random text and damaged fonts, as tests/fuzz.test.ts does for JavaScript.
 * FUZZ_RUNS=1 is the full budget: 10,000 texts per script, 1,000 fonts.
 */
#[RequiresPhpExtension('ffi')]
final class FuzzTest extends TestCase
{
    private const PER_DOCUMENT = 100;

    private static function runs(int $all): int
    {
        return (int) ceil($all * (float) (getenv('FUZZ_RUNS') ?: 0.02));
    }

    /** Seeds the random numbers and returns what to put into failure messages. */
    private static function seed(): string
    {
        $seed = (int) (getenv('FUZZ_SEED') ?: random_int(1, 1_000_000));
        mt_srand($seed);

        return "FUZZ_SEED=$seed";
    }

    /** @return array<string, array{string, int, int}> */
    public static function scripts(): array
    {
        return [
            'Bengali' => ['Noto Sans Bengali', 0x980, 0x9FF],
            'Bengali (CFF)' => ['Noto Sans Bengali OTF', 0x980, 0x9FF],
            'Devanagari' => ['Noto Sans Devanagari', 0x900, 0x97F],
            'Tamil' => ['Noto Sans Tamil', 0xB80, 0xBFF],
            'Arabic' => ['Noto Naskh Arabic', 0x600, 0x6FF],
            'Hebrew' => ['Noto Sans Hebrew', 0x590, 0x5FF],
            'Thai' => ['Noto Sans Thai', 0xE00, 0xE7F],
            'Latin' => ['Noto Sans', 0x20, 0x24F],
            'Any' => ['Noto Sans', 0x20, 0x1FFFF],
        ];
    }

    private static function text(int $from, int $to): string
    {
        $extras = [
            "\u{200C}", "\u{200D}", "\u{AD}", "\u{2060}", "\u{301}", ' ', ' ', ' ', "\n", "\u{A0}", "\u{2028}",
            '1', '(', ')', '-', 'a', 'অ', 'ب', '😀', '\\', '<', '&',
        ];
        $text = '';
        for ($i = mt_rand(0, 30); $i > 0; $i--) {
            if (mt_rand(0, 3) === 0) {
                $text .= $extras[mt_rand(0, \count($extras) - 1)];
                continue;
            }
            $codePoint = mt_rand($from, $to);
            $text .= $codePoint >= 0xD800 && $codePoint < 0xE000 ? '' : mb_chr($codePoint);
        }

        return $text;
    }

    #[DataProvider('scripts')]
    public function testRandomTextAlwaysGivesAValidPdf(string $font, int $from, int $to): void
    {
        $seed = self::seed();
        Jukto::configure([
            'fonts' => ["Fuzz $font" => Corpus::fontPath($font), 'Fuzz Fallback' => Corpus::fontPath('Noto Sans')],
            'onWarning' => static function (): void {
            },
        ]);
        for ($run = self::runs(intdiv(10_000, self::PER_DOCUMENT)); $run > 0; $run--) {
            $body = '';
            for ($i = 0; $i < self::PER_DOCUMENT; $i++) {
                $style = \sprintf(
                    'font-size: %dpt; text-align: %s; letter-spacing: %dpt; word-spacing: %dpt; width: %dpt',
                    mt_rand(1, 60),
                    ['left', 'right', 'center', 'justify'][mt_rand(0, 3)],
                    mt_rand(0, 4) === 0 ? mt_rand(-2, 9) : 0,
                    mt_rand(0, 4) === 0 ? mt_rand(-2, 9) : 0,
                    mt_rand(5, 500),
                );
                $body .= "<p style=\"$style\">" . htmlspecialchars(self::text($from, $to)) . '</p>';
            }
            $dompdf = new Dompdf(new Options([
                'pdfBackend' => JuktoCanvas::class,
                'fontCache' => sys_get_temp_dir(),
                'fontDir' => sys_get_temp_dir(),
            ]));
            $dompdf->loadHtml("<body style=\"font-family: 'Fuzz $font', 'Fuzz Fallback'\">$body</body>", 'UTF-8');
            try {
                $dompdf->render();
                Pdf::check((string) $dompdf->output());
            } catch (\Throwable $error) {
                self::fail("$seed: " . $error::class . ": {$error->getMessage()} in {$error->getFile()}:{$error->getLine()}");
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testDamagedFontsAreRefusedOrWork(): void
    {
        $seed = self::seed();
        $shaper = new FfiShaper();
        $worked = $refused = 0;
        for ($run = self::runs(1000); $run > 0; $run--) {
            $name = ['Noto Sans Bengali', 'Noto Sans Bengali OTF', 'Noto Naskh Arabic', 'Inter'][mt_rand(0, 3)];
            $data = Corpus::font($name)->data();
            for ($i = mt_rand(1, 60); $i > 0; $i--) {
                $data[mt_rand(0, mt_rand(0, 59) === 0 ? 400 : \strlen($data) - 1)] = \chr(mt_rand(0, 255));
            }
            if (mt_rand(0, 7) === 0) {
                $data = substr($data, 0, mt_rand(0, \strlen($data)));
            }
            $whole = mt_rand(0, 1) === 0;
            try {
                $font = new Font($data, 'Damaged');
                [$shaped] = $shaper->shape(['ক্ষুদ্র উদ্যোক্তার চালান, AVA 123 سلام'], [$font], new ShapingOptions('bn'));
                $document = new DocumentFonts();
                $operators = $document->write($shaped, 10, 10, 12, static fn (string $id): string => $id);
                $objects = $document->objects(
                    static fn (Font $font, array $glyphs): ?string => $whole ? null : $shaper->subset($font, $glyphs),
                    static fn (string $id): string => "$id R",
                );
                self::assertNotSame('', $operators);
                self::assertNotSame([], $objects);
                $worked++;
            } catch (JuktoException) {
                $refused++;
            } catch (\Throwable $error) {
                self::fail("$seed: " . $error::class . ": {$error->getMessage()} in {$error->getFile()}:{$error->getLine()}");
            }
        }
        self::assertGreaterThan(0, $worked);
        self::assertGreaterThanOrEqual(0, $refused);
    }

    public function testMemoryStopsGrowingInAQueueWorker(): void
    {
        Jukto::configure(['fonts' => ['Worker' => Corpus::fontPath('Noto Sans Bengali')]]);
        $words = explode(' ', 'ক্ষুদ্র উদ্যোক্তার চালান হোসেন স্বাস্থ্য পরীক্ষা মোট বাংলাদেশ প্রতিষ্ঠানের বার্ষিক');
        $draw = static function () use ($words): void {
            // The same lines every time: what stays is what documents leave behind.
            mt_srand(1);
            $body = '';
            for ($i = 0; $i < 30; $i++) {
                shuffle($words);
                $body .= '<p>' . implode(' ', $words) . '</p>';
            }
            $dompdf = new Dompdf(new Options(['pdfBackend' => JuktoCanvas::class]));
            $dompdf->loadHtml("<body style=\"font-family: Worker\">$body</body>", 'UTF-8');
            $dompdf->render();
            $dompdf->output();
            unset($dompdf);
            gc_collect_cycles();
        };
        for ($i = 0; $i < 5; $i++) {
            $draw();
        }
        $before = memory_get_usage();
        for ($i = 0; $i < 25; $i++) {
            $draw();
        }
        self::assertLessThan(200_000, memory_get_usage() - $before);
    }

    public function testMemoryStopsGrowing(): void
    {
        $shaper = new FfiShaper();
        $draw = static function () use ($shaper): void {
            $font = new Font((string) file_get_contents(Corpus::fontPath('Noto Sans Bengali')), 'Memory');
            [$shaped] = $shaper->shape([str_repeat('ক্ষুদ্র উদ্যোক্তার চালান ', 20)], [$font], new ShapingOptions('bn'));
            $document = new DocumentFonts();
            $document->write($shaped, 10, 10, 12, static fn (string $id): string => $id);
            $document->objects($shaper->subset(...), static fn (string $id): string => "$id R");
        };
        $resident = static function (): int {
            preg_match('/^VmRSS:\s+(\d+)/m', (string) file_get_contents('/proc/self/status'), $match);

            return (int) ($match[1] ?? 0);
        };
        for ($i = 0; $i < 50; $i++) {
            $draw();
        }
        $before = $resident();
        for ($i = 0; $i < 300; $i++) {
            $draw();
        }
        // In KB; 300 fonts of 137 KB each would be 40 MB.
        self::assertLessThan(8000, $resident() - $before);
    }
}
