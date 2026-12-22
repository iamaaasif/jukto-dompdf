<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests;

use Dompdf\Dompdf;
use Dompdf\Options;
use Jukto\Dompdf\Jukto;
use Jukto\Dompdf\JuktoCanvas;
use Jukto\Dompdf\Tests\Support\Corpus;
use Jukto\Dompdf\Tests\Support\Pdf;
use PHPUnit\Framework\TestCase;

/** The whole way from HTML to a PDF. */
final class DompdfTest extends TestCase
{
    private const BANGLA = 'Noto Sans Bengali';

    /** @var list<string> */
    private array $warnings = [];
    private string $fontDirectory;

    protected function setUp(): void
    {
        $this->warnings = [];
        $this->fontDirectory = sys_get_temp_dir() . '/jukto-fonts-' . bin2hex(random_bytes(6));
        mkdir($this->fontDirectory);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob("$this->fontDirectory/*") ?: []);
        rmdir($this->fontDirectory);
    }

    /** @param array<string, mixed> $options */
    private function configure(array $options = []): void
    {
        Jukto::configure($options + [
            'fonts' => [self::BANGLA => Corpus::fontPath(self::BANGLA)],
            'onWarning' => function (string $message): void {
                $this->warnings[] = $message;
            },
        ]);
    }

    /** @param array<string, mixed> $options for dompdf */
    private function dompdf(string $html, array $options = []): Dompdf
    {
        $dompdf = new Dompdf(new Options($options + [
            'pdfBackend' => JuktoCanvas::class,
            'fontDir' => $this->fontDirectory,
            'fontCache' => $this->fontDirectory,
            'chroot' => realpath(Corpus::ROOT),
        ]));
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return $dompdf;
    }

    private static function page(string $body, string $css = ''): string
    {
        return "<html><head><style>body { font-family: 'Noto Sans Bengali'; } $css</style></head><body>$body</body></html>";
    }

    public function testDrawsBanglaThatReadsBackExactly(): void
    {
        $this->configure();
        $dompdf = $this->dompdf(self::page('<p>মোট: ৳ ১,২৩৪ — ব্রহ্মপুত্র নদী, ক্ষুদ্র র‍্যাম</p>'));
        self::assertInstanceOf(JuktoCanvas::class, $dompdf->getCanvas());
        $pdf = (string) $dompdf->output();
        Pdf::check($pdf);
        self::assertSame('মোট: ৳ ১,২৩৪ — ব্রহ্মপুত্র নদী, ক্ষুদ্র র‍্যাম', Pdf::words($pdf));
        self::assertMatchesRegularExpression('/[A-Z]{6}\+NotoSansBengali-Regular +CID TrueType +Identity-H +yes yes yes/', Pdf::fonts($pdf));
        self::assertLessThan(40_000, \strlen($pdf));
        self::assertSame([], $this->warnings);
    }

    public function testLeavesNoFilesInTheFontDirectory(): void
    {
        $this->configure();
        $this->dompdf(self::page('<p>আমার</p>'))->output();
        self::assertSame([], glob("$this->fontDirectory/*bengali*", GLOB_NOSORT));
        self::assertFileDoesNotExist("$this->fontDirectory/installed-fonts.json");
    }

    public function testWrapsLongTextAtWords(): void
    {
        $this->configure();
        $text = trim(str_repeat('আমাদের প্রতিষ্ঠানের বার্ষিক প্রতিবেদন প্রকাশিত হয়েছে। ', 12));
        $pdf = (string) $this->dompdf(self::page("<p>$text</p>"))->output();
        self::assertGreaterThan(3, substr_count(Pdf::text($pdf), "\n"));
        self::assertSame($text, Pdf::words($pdf));
    }

    public function testJustifiesLinesToTheSameEdge(): void
    {
        $this->configure();
        $text = trim(str_repeat('আমাদের প্রতিষ্ঠানের বার্ষিক প্রতিবেদন প্রকাশিত হয়েছে। ', 6));
        $html = self::page("<div style=\"width: 300pt; text-align: justify\">$text</div>", '@page { margin: 50pt }');
        $dompdf = $this->dompdf($html);
        $pdf = (string) $dompdf->output();
        self::assertSame($text, Pdf::words($pdf));

        // Every line but the last ends within a point of the right edge.
        $ink = self::ink($pdf);
        $edges = [];
        foreach ($ink as $columns) {
            $edges[] = max($columns);
        }
        sort($edges);
        self::assertGreaterThan(330, $edges[0] + 200);
        self::assertGreaterThanOrEqual(346, $edges[\count($edges) - 1]);
        self::assertLessThanOrEqual(351, $edges[\count($edges) - 1]);
    }

    /**
     * Dark columns by pixel row, at one pixel per point.
     *
     * @return array<int, non-empty-list<int>>
     */
    private static function ink(string $pdf): array
    {
        $image = (string) base64_decode(Pdf::render($pdf), true);
        [$type, $width, , $most, $pixels] = preg_split('/\s/', $image, 5) ?: [];
        self::assertSame(['P5', '255'], [$type, $most]);
        $rows = [];
        foreach (str_split((string) $pixels, max(1, (int) $width)) as $y => $row) {
            foreach (str_split($row) as $x => $value) {
                if (\ord($value) < 128) {
                    $rows[$y][] = $x;
                }
            }
        }

        return $rows;
    }

    public function testUsesTheClosestFileForAMissingVariant(): void
    {
        $this->configure();
        $pdf = (string) $this->dompdf(self::page('<h1>শিরোনাম</h1><p><b>মোটা</b> <i>বাঁকা</i> <b><i>দুটোই</i></b></p>'))->output();
        self::assertSame('শিরোনাম মোটা বাঁকা দুটোই', Pdf::words($pdf));

        $this->configure(['fonts' => ['Two Files' => [
            'normal' => Corpus::fontPath(self::BANGLA),
            'bold' => Corpus::fontPath('Noto Serif Bengali'),
        ]]]);
        $html = self::page('<h1>শিরোনাম</h1><p>লেখা</p>', "body { font-family: 'Two Files' }");
        $fonts = Pdf::fonts((string) $this->dompdf($html)->output());
        self::assertStringContainsString('NotoSerifBengali', $fonts);
        self::assertStringContainsString('NotoSansBengali', $fonts);
        self::assertSame([], $this->warnings);
    }

    public function testWarnsWhenDompdfKeepsUsingAnEarlierFile(): void
    {
        $html = self::page('<p>লেখা</p>', "body { font-family: 'Changing' }");
        $this->configure(['fonts' => ['Changing' => Corpus::fontPath(self::BANGLA)]]);
        $this->dompdf($html);
        $this->configure(['fonts' => ['Changing' => Corpus::fontPath('Tiro Bangla')]]);
        $pdf = (string) $this->dompdf($html)->output();
        self::assertSame('লেখা', Pdf::words($pdf));
        self::assertStringContainsString('dompdf remembers the font "Changing" as it was before', $this->warnings[0]);
    }

    public function testConfiguredFontsReplaceThoseThatDompdfKnows(): void
    {
        // A family of dompdf's own, and one that an earlier @font-face left behind.
        file_put_contents("$this->fontDirectory/installed-fonts.json", json_encode(['left behind' => ['normal' => 'nowhere']]));
        $file = Corpus::fontPath(self::BANGLA);
        $this->configure(['fonts' => ['DejaVu Serif' => $file, 'Left Behind' => $file]]);
        $pdf = (string) $this->dompdf(self::page(
            "<p style=\"font-family: 'DejaVu Serif'\">ক্ষুদ্র <b>মোটা</b></p><h1>শিরোনাম</h1>",
            "body { font-family: 'Left Behind' }",
        ))->output();
        self::assertSame('ক্ষুদ্র মোটা শিরোনাম', Pdf::words($pdf));
        self::assertStringNotContainsString('DejaVu', Pdf::fonts($pdf));
        self::assertSame([], $this->warnings);
    }

    public function testCanBeConfiguredAgainWhileADocumentExists(): void
    {
        $this->configure();
        $dompdf = new Dompdf(new Options([
            'pdfBackend' => JuktoCanvas::class,
            'fontDir' => $this->fontDirectory,
            'fontCache' => $this->fontDirectory,
        ]));
        $dompdf->loadHtml(self::page('<p>ক্ষুদ্র</p>'), 'UTF-8');
        $this->configure(['fonts' => ['Another' => Corpus::fontPath('Tiro Bangla')]]);
        $dompdf->render();
        $pdf = (string) $dompdf->output();
        self::assertSame('ক্ষুদ্র', Pdf::words($pdf));
        self::assertStringContainsString('NotoSansBengali', Pdf::fonts($pdf));
    }

    public function testMeasuresAgainWhenTheFeaturesChange(): void
    {
        $width = function (string $name, array $features): float {
            $this->configure(['fonts' => [$name => Corpus::fontPath('Noto Sans')], 'features' => $features]);
            $metrics = $this->dompdf("<p style=\"font-family: '$name'\">AVAVAV To</p>")->getFontMetrics();

            return $metrics->getTextWidth('AVAVAV To', (string) $metrics->getFont($name), 40.0);
        };
        $kerned = $width('Kerned', []);
        self::assertGreaterThan($kerned + 5, $width('Not kerned', ['kern' => false]));
        self::assertSame([], $this->warnings);
        $width('Kerned', ['kern' => false]);
        self::assertStringContainsString('dompdf remembers the font "Kerned"', $this->warnings[0]);
    }

    public function testTakesTheFileOfAConfiguredFontOnTheCanvas(): void
    {
        $this->configure(['language' => 'bn', 'features' => ['kern' => true]]);
        $canvas = $this->dompdf(self::page('<p>প্রথম</p>'))->getCanvas();
        $path = (string) realpath(Corpus::fontPath(self::BANGLA));
        self::assertGreaterThan(10, $canvas->get_text_width('ক্ষুদ্র', $path, 12));
        $canvas->text(50, 200, 'ক্ষুদ্র', $path, 12);
        self::assertSame('প্রথম ক্ষুদ্র', Pdf::words((string) $canvas->output()));
    }

    public function testDrawsVeryLongParagraphsInReasonableTime(): void
    {
        $this->configure();
        $text = trim(str_repeat('আমাদের প্রতিষ্ঠানের বার্ষিক প্রতিবেদন প্রকাশিত হয়েছে। ', 900));
        $start = microtime(true);
        $dompdf = $this->dompdf(self::page("<p style=\"font-size: 10pt\">$text</p>"));
        self::assertGreaterThan(5, $dompdf->getCanvas()->get_page_count());
        self::assertSame($text, Pdf::words((string) $dompdf->output()));
        // It took more than 20 seconds when dompdf measured all the rest for every line.
        self::assertLessThan(12.0, microtime(true) - $start);
    }

    public function testDrawsFontsThatDompdfLoadedItself(): void
    {
        $this->configure(['fonts' => []]);
        $css = "@font-face { font-family: 'Own'; src: url('file://" . realpath(Corpus::fontPath('Hind Siliguri')) . "') }"
            . " p { font-family: 'Own' }";
        $html = self::page('<p>ক্ষুদ্র শিক্ষা</p><p>Invoice</p>', $css);
        $pdf = (string) $this->dompdf($html)->output();
        Pdf::check($pdf);
        self::assertSame('ক্ষুদ্র শিক্ষা Invoice', Pdf::words($pdf));

        $this->configure(['fonts' => [], 'takeOver' => false]);
        self::assertStringNotContainsString('/FJ1 ', Pdf::content((string) $this->dompdf($html)->output()));
    }

    public function testLeavesLatinTextInDompdfsFontsAlone(): void
    {
        $this->configure();
        $html = '<h1 style="font-family: Helvetica">Invoice 42</h1><p style="font-family: DejaVu Sans">Ångström, Привет</p>';
        $plain = static function (string $pdf): string {
            return (string) preg_replace(['/\/(ID|CreationDate|ModDate) ?[(\[<].*/', '/%%.*/'], '', $pdf);
        };
        $own = $this->dompdf($html)->output(['compress' => 0]);
        $original = $this->dompdf($html, ['pdfBackend' => 'CPDF'])->output(['compress' => 0]);
        self::assertSame($plain((string) $original), $plain((string) $own));
    }

    public function testMixesFontsInOneLine(): void
    {
        $this->configure();
        $pdf = (string) $this->dompdf(self::page('<p style="font-family: Helvetica, \'Noto Sans Bengali\'">Total মোট 12 টাকা</p>'))->output();
        self::assertSame('Total মোট 12 টাকা', Pdf::words($pdf));
        self::assertStringContainsString('Helvetica', Pdf::fonts($pdf));
    }

    public function testKeepsJoinersWithTheirLetters(): void
    {
        $this->configure();
        // Helvetica comes first and has no ZWNJ or ZWJ.
        $pdf = (string) $this->dompdf(self::page('<p style="font-family: Helvetica, \'Noto Sans Bengali\'">র‍্যাব উদ্‌যাপন</p>'))->output();
        self::assertSame('র‍্যাব উদ্‌যাপন', Pdf::words($pdf));
    }

    public function testCanWriteThePdfTwice(): void
    {
        $this->configure();
        $dompdf = $this->dompdf(self::page('<p>আমার সোনার বাংলা</p>'));
        $first = (string) $dompdf->output();
        self::assertSame($first, $dompdf->output());
        $metrics = $dompdf->getFontMetrics();
        $font = (string) $metrics->getFont(self::BANGLA);
        $dompdf->getCanvas()->text(50, 300, 'পরে যোগ করা', $font, 14);
        $later = (string) $dompdf->output();
        Pdf::check($later);
        self::assertSame('আমার সোনার বাংলা পরে যোগ করা', Pdf::words($later));
    }

    public function testDrawsPageNumbersAndTurnedText(): void
    {
        $this->configure();
        $dompdf = $this->dompdf(self::page('<p>এক</p><p style="page-break-before: always">দুই</p>'));
        $font = (string) $dompdf->getFontMetrics()->getFont(self::BANGLA);
        $dompdf->getCanvas()->page_text(300, 700, 'পৃষ্ঠা {PAGE_NUM}/{PAGE_COUNT}', $font, 10);
        $dompdf->getCanvas()->page_text(100, 500, 'খসড়া', $font, 60, [0.8, 0.8, 0.8], 0.0, 0.0, -45);
        $pdf = (string) $dompdf->output();
        Pdf::check($pdf);
        $text = Pdf::words($pdf);
        self::assertStringContainsString('পৃষ্ঠা 1/2', $text);
        self::assertStringContainsString('পৃষ্ঠা 2/2', $text);
        self::assertSame(2, substr_count(Pdf::content($pdf), "\nq\n0.707107 0.707107 -0.707107 0.707107 "));
    }

    public function testWritesEncryptedPdfs(): void
    {
        $this->configure();
        $dompdf = $this->dompdf(self::page('<p>গোপন নথি</p>'));
        $canvas = $dompdf->getCanvas();
        self::assertInstanceOf(JuktoCanvas::class, $canvas);
        $canvas->get_cpdf()->setEncryption('user', 'owner', ['print', 'copy']);
        $pdf = (string) $dompdf->output();
        Pdf::check($pdf, 'user');
        self::assertSame('গোপন নথি', Pdf::words($pdf, 'user'));
        self::assertStringNotContainsString('(Adobe)', $pdf);
    }

    public function testWritesPdfA(): void
    {
        $this->configure();
        $pdf = (string) $this->dompdf(self::page('<p>সংরক্ষণ</p>'), ['isPdfAEnabled' => true])->output();
        Pdf::check($pdf);
        self::assertSame('সংরক্ষণ', Pdf::words($pdf));
        // PDF/A wants the fonts on every page, not inherited.
        self::assertMatchesRegularExpression('~/Type /Page\b(?:(?!endobj).)*?/FJ1 ~s', $pdf);
    }

    public function testDrawsAHyphenWhereAWordIsBroken(): void
    {
        $this->configure();
        $html = self::page('<div style="width: 60pt">আন্তর্জাতি&shy;কীকরণ</div>');
        $text = Pdf::text((string) $this->dompdf($html)->output());
        self::assertMatchesRegularExpression('/^আন্তর্জাতি[-‐]\s+কীকরণ$/u', $text);
    }

    public function testWarnsAboutCharactersWithoutAGlyph(): void
    {
        $this->configure();
        $this->dompdf(self::page('<p>ক 한 한</p>'))->output();
        self::assertSame(
            ['Font "Noto Sans Bengali" has no glyph for "한" (U+D55C); add a font that has it to font-family'],
            $this->warnings,
        );
    }

    public function testUnderlinesAndSpacesLetters(): void
    {
        $this->configure();
        $pdf = (string) $this->dompdf(self::page('<p style="letter-spacing: 3pt"><u>শিক্ষা মন্ত্রণালয়</u></p>'))->output();
        Pdf::check($pdf);
        self::assertSame('শিক্ষা মন্ত্রণালয়', Pdf::words($pdf));
    }

    public function testDrawsArabicFromRightToLeft(): void
    {
        $this->configure(['fonts' => ['Naskh' => Corpus::fontPath('Noto Naskh Arabic')]]);
        $pdf = (string) $this->dompdf('<p style="font-family: Naskh">فاتورة ضريبية مبسطة</p>')->output();
        self::assertSame('فاتورة ضريبية مبسطة', Pdf::words($pdf));
    }

    public function testDompdfHasTheMembersThatJuktoReliesOn(): void
    {
        $writer = new \ReflectionClass(\Dompdf\Cpdf::class);
        foreach (['fonts', 'objects', 'numObj', 'numFonts', 'currentFont', 'currentContents', 'currentNode', 'options'] as $name) {
            self::assertTrue($writer->getProperty($name)->isPublic(), $name);
        }
        foreach (['encrypted', 'compressionReady'] as $name) {
            self::assertFalse($writer->getProperty($name)->isPrivate(), $name);
        }
        foreach (['o_pages', 'encryptInit', 'ARC4', 'selectFont', 'addText', 'getTextWidth', 'output'] as $name) {
            $method = $writer->getMethod($name);
            self::assertFalse($method->isPrivate() || $method->isFinal(), $name);
        }
        self::assertFalse((new \ReflectionProperty(\Dompdf\Adapter\CPDF::class, '_pdf'))->isPrivate());
        self::assertTrue((new \ReflectionClass(\Dompdf\FontMetrics::class))->hasProperty('fontFamilies'));
    }
}
