<?php

declare(strict_types=1);

// Draws every case of the corpus with dompdf's own canvas, a page each, for
// the tests that compare all adapters with the golden images:
//
//   php tests/draw-corpus.php <file.pdf>
//
// Uses the server in JUKTO_TEST_SERVER if it is set, FFI otherwise.

use Dompdf\Dompdf;
use Dompdf\Options;
use Jukto\Dompdf\Jukto;
use Jukto\Dompdf\JuktoCanvas;
use Jukto\Dompdf\Tests\Support\Corpus;
use Jukto\Dompdf\Text\Utf16;

require __DIR__ . '/../vendor/autoload.php';

// The page of `tests/support/corpus.ts`.
[$pageWidth, $pageHeight, $left, $baseline] = [500, 320, 40, 270];
$server = getenv('JUKTO_TEST_SERVER') ?: null;
$directory = sys_get_temp_dir() . '/jukto-corpus-' . bin2hex(random_bytes(6));
mkdir($directory);
$files = [];

foreach (Corpus::cases() as $id => $case) {
    $fonts = [];
    foreach ($case['font'] as $name) {
        $fonts[$name] = Corpus::fontPath($name);
    }
    Jukto::configure([
        'shaper' => $server === null ? 'ffi' : 'http',
        'server' => $server,
        'token' => getenv('JUKTO_TEST_TOKEN') ?: null,
        'fonts' => $fonts,
        'language' => $case['language'],
        'features' => $case['features'] ?? [],
        'onWarning' => static function (string $message) use ($id): void {
            throw new RuntimeException("$id: $message");
        },
    ]);
    $dompdf = new Dompdf(new Options([
        'pdfBackend' => JuktoCanvas::class,
        'defaultPaperSize' => [0, 0, $pageWidth, $pageHeight],
        'fontCache' => $directory,
    ]));
    $canvas = $dompdf->getCanvas();
    if (!$canvas instanceof JuktoCanvas) {
        throw new RuntimeException('dompdf did not take the backend');
    }
    $size = (float) $case['size'];
    $draw = static function (string $text, float $x, float $y, string $font, float $word) use ($canvas, $case, $size, $pageHeight): float {
        $path = (string) realpath(Corpus::fontPath($font));
        $spacing = (float) ($case['letterSpacing'] ?? 0);
        // The canvas counts from the top of the text, down the page.
        $top = $pageHeight - $y - $canvas->get_font_baseline($path, $size);
        $canvas->text($x, $top, $text, $path, $size, [0, 0, 0], $word, $spacing);

        return $canvas->get_text_width($text, $path, $size, $word, $spacing);
    };

    $lines = Corpus::expected($id)['lines'];
    foreach ($lines as $i => $line) {
        $x = $left + $line['x'];
        $y = $baseline + $line['y'];
        // dompdf chooses the font for every piece of text itself.
        $byFont = count(array_unique(array_column($line['runs'], 'font'))) > 1;
        $parts = $byFont
            ? array_map(static fn (array $run): array => [
                Utf16::toUtf8(Utf16::slice(Utf16::fromUtf8($line['text']), $run['start'], $run['end'])),
                $run['font'],
            ], $line['runs'])
            : [[$line['text'], $line['runs'][0]['font'] ?? $case['font'][0]]];
        foreach ($parts as [$text, $font]) {
            $word = 0.0;
            $spaces = substr_count($text, ' ');
            if (($case['align'] ?? '') === 'justify' && $i < count($lines) - 1 && $spaces > 0) {
                $path = (string) realpath(Corpus::fontPath($font));
                $word = ($case['maxWidth'] - $canvas->get_text_width($text, $path, $size)) / $spaces;
            }
            $x += $draw($text, $x, $y, $font, $word);
        }
    }
    $files[] = $file = "$directory/$id.pdf";
    file_put_contents($file, (string) $canvas->output());
}

$command = ['qpdf', '--empty', '--pages', ...$files, '--', $argv[1]];
exec(implode(' ', array_map(escapeshellarg(...), $command)), result_code: $status);
array_map(unlink(...), glob("$directory/*") ?: []);
rmdir($directory);
exit($status);
