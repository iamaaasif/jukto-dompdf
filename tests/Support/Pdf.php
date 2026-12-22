<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests\Support;

/** Looks into a PDF with the tools people use. */
final class Pdf
{
    /** @param list<string> $command */
    private static function run(array $command, string $pdf): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'jukto');
        file_put_contents($file, $pdf);
        try {
            $line = implode(' ', array_map(escapeshellarg(...), str_replace('{}', $file, $command)));
            exec("$line 2>&1", $output, $status);
            $output = implode("\n", $output);
            if ($status !== 0) {
                throw new \RuntimeException("$line failed: $output");
            }

            return $output;
        } finally {
            unlink($file);
        }
    }

    /** Throws when qpdf finds an error or has a warning. */
    public static function check(string $pdf, string $password = ''): void
    {
        self::run(['qpdf', '--password=' . $password, '--check', '{}'], $pdf);
    }

    public static function text(string $pdf, string $password = ''): string
    {
        $text = self::run(['pdftotext', '-layout', ...($password === '' ? [] : ['-upw', $password]), '{}', '-'], $pdf);

        // pdftotext marks right-to-left lines with U+202B and U+202C.
        return trim(str_replace(["\u{202B}", "\u{202C}"], '', $text));
    }

    /** The text with every run of white space as one space. */
    public static function words(string $pdf, string $password = ''): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::text($pdf, $password)));
    }

    /** Fonts as pdffonts lists them. */
    public static function fonts(string $pdf): string
    {
        return self::run(['pdffonts', '{}'], $pdf);
    }

    /** The first page as a grey image: width, height and one byte per pixel. */
    public static function render(string $pdf, int $resolution = 72): string
    {
        return self::run(['sh', '-c', "pdftoppm -gray -r $resolution -f 1 -l 1 {} | base64 -w0"], $pdf);
    }

    /** All page content, uncompressed. */
    public static function content(string $pdf): string
    {
        return self::run(['qpdf', '--qdf', '--object-streams=disable', '{}', '-'], $pdf);
    }
}
