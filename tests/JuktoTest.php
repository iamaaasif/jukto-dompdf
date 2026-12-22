<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests;

use Jukto\Dompdf\Engine;
use Jukto\Dompdf\Exception\FontException;
use Jukto\Dompdf\Exception\JuktoConfigurationException;
use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Jukto;
use Jukto\Dompdf\JuktoCanvas;
use Jukto\Dompdf\Shaper\FfiShaper;
use Jukto\Dompdf\Shaper\Glyph;
use Jukto\Dompdf\Shaper\GlyphRun;
use Jukto\Dompdf\Shaper\ShapedText;
use Jukto\Dompdf\Shaper\Shaper;
use Jukto\Dompdf\Shaper\ShapingOptions;
use Jukto\Dompdf\Tests\Support\Corpus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JuktoTest extends TestCase
{
    public function testLoadsTheCanvasForDompdf(): void
    {
        // dompdf checks `class_exists($backend, false)`, so in a new process:
        $code = 'require $argv[1]; $class = "jukto\\\\dompdf\\\\juktocanvas";'
            . 'echo (int) class_exists($class, false); Jukto\Dompdf\Jukto::configure(); echo (int) class_exists($class, false);';
        $command = implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY, '-r', $code, '--', \dirname(__DIR__) . '/vendor/autoload.php',
        ]));
        self::assertSame('01', exec($command));
        self::assertTrue(class_exists(JuktoCanvas::class));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function mistakes(): array
    {
        return [
            'unknown option' => [['font' => []], 'Unknown option "font"; Jukto knows shaper, server'],
            'shaper' => [['shaper' => 'php'], '"shaper" must be'],
            'no server' => [['shaper' => 'http'], '"server" must be the address'],
            'timeout' => [['timeout' => 0], '"timeout" must be'],
            'language' => [['language' => 'bn BD'], '"language" must be'],
            'feature' => [['features' => ['ligature' => true]], 'Feature "ligature"'],
            'token' => [['token' => 5], '"token" must be a string'],
            'no such file' => [['fonts' => ['X' => '/nowhere.ttf']], 'The font file "/nowhere.ttf" of "X" does not exist'],
            'variant' => [['fonts' => ['X' => ['heavy' => '/nowhere.ttf']]], 'font file "/nowhere.ttf"'],
            'no files' => [['fonts' => ['X' => []]], 'Font "X" has no files'],
            'callback' => [['onWarning' => 'no such function'], '"onWarning" must be callable'],
        ];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('mistakes')]
    public function testExplainsMistakesInTheConfiguration(array $options, string $message): void
    {
        $this->expectException(JuktoConfigurationException::class);
        $this->expectExceptionMessage($message);
        Jukto::configure($options);
    }

    public function testRefusesUnknownVariants(): void
    {
        $this->expectException(JuktoConfigurationException::class);
        $this->expectExceptionMessage('unknown variant "heavy"');
        Jukto::configure(['fonts' => ['X' => ['heavy' => Corpus::fontPath('Inter')]]]);
    }

    public function testFillsInMissingVariants(): void
    {
        [$sans, $serif, $hind] = array_map(
            static fn (string $name): string => (string) realpath(Corpus::fontPath($name)),
            ['Noto Sans Bengali', 'Noto Serif Bengali', 'Hind Siliguri'],
        );
        Jukto::configure(['fonts' => ['Variants' => ['300' => $sans, 'normal' => $hind, 'bold' => $serif]]]);
        $family = Jukto::families()['variants']['variants'];
        self::assertCount(18, $family);
        $expected = [
            100 => $sans, 200 => $sans, 300 => $sans, 'normal' => $hind, 500 => $hind,
            600 => $serif, 'bold' => $serif, 900 => $serif, 'italic' => $hind, 'bold_italic' => $serif,
        ];
        foreach ($expected as $variant => $path) {
            self::assertSame($path, $family[$variant], (string) $variant);
        }
    }

    public function testFallsBackToTheServerWithoutFfi(): void
    {
        Jukto::configure(['library' => '/nowhere/libharfbuzz.so', 'server' => 'http://127.0.0.1:1']);
        self::assertInstanceOf(Engine::class, Jukto::engine());
    }

    public function testExplainsBothWaysWhenNothingCanShape(): void
    {
        Jukto::configure(['library' => '/nowhere/libharfbuzz.so']);
        try {
            Jukto::engine();
            self::fail('It should have failed');
        } catch (JuktoConfigurationException $error) {
            self::assertStringContainsString('libharfbuzz-subset0', $error->getMessage());
            self::assertStringContainsString('ffi.enable=true', $error->getMessage());
            self::assertStringContainsString('npx @jukto/server', $error->getMessage());
        }
    }

    /**
     * @param list<string> $warnings
     */
    private static function engine(?Shaper $shaper = null, array &$warnings = []): Engine
    {
        return new Engine(
            $shaper ?? new FfiShaper(),
            [],
            new ShapingOptions('bn'),
            true,
            static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            },
        );
    }

    /** Letter spacing has to give what @jukto/core gives. */
    public function testSpacesLettersLikeTheJavaScriptPackages(): void
    {
        $tested = 0;
        foreach (Corpus::cases() as $id => $case) {
            if (!isset($case['letterSpacing'])) {
                continue;
            }
            $font = Corpus::font($case['font'][0]);
            foreach (Corpus::expected($id)['lines'] as $line) {
                $shaped = self::engine()->line($line['text'], $font, $case['size'], 0.0, $case['letterSpacing']);
                self::assertCount(\count($line['runs']), $shaped->runs);
                foreach ($line['runs'] as $r => $run) {
                    foreach ($run['glyphs'] as $g => $glyph) {
                        self::assertSame($glyph[0], $shaped->runs[$r]->glyphs[$g]->id);
                        self::assertEqualsWithDelta($glyph[2], $shaped->runs[$r]->glyphs[$g]->advance, 1e-6, "$id, glyph $g");
                        $tested++;
                    }
                }
            }
        }
        self::assertGreaterThan(10, $tested);
    }

    public function testMeasuresSpacingLikeDompdf(): void
    {
        $engine = self::engine();
        $font = Corpus::font('Noto Sans Bengali');
        $plain = $engine->width('আমি ভাত', $font, 10, 0, 0);
        // One space, and five characters: আ মি space ভা ত.
        self::assertEqualsWithDelta($plain + 4, $engine->width('আমি ভাত', $font, 10, 4, 0), 1e-6);
        self::assertEqualsWithDelta($plain + 5 * 2, $engine->width('আমি ভাত', $font, 10, 0, 2), 1e-6);
        self::assertSame(0.0, $engine->width('', $font, 10, 4, 2));
    }

    public function testAsksForExpectedTextsInOneBatch(): void
    {
        $shaper = new class () implements Shaper {
            /** @var list<list<string>> */
            public array $requests = [];

            public function shape(array $texts, array $fonts, ShapingOptions $options): array
            {
                $this->requests[] = $texts;

                return array_map(static fn (string $text): ShapedText => new ShapedText($text, []), $texts);
            }

            public function subset(Font $font, array $glyphs): ?string
            {
                return null;
            }

            public function prefersBatches(): bool
            {
                return true;
            }
        };
        $warnings = [];
        $engine = self::engine($shaper, $warnings);
        $engine->expect(static fn (): array => ['এক', 'দুই', '한']);
        $font = Corpus::font('Noto Sans Bengali');
        foreach (['দুই', 'এক', 'দুই', 'তিন'] as $text) {
            $engine->width($text, $font, 10, 0, 0);
        }
        self::assertSame([['দুই', 'এক'], ['তিন']], $shaper->requests);

        self::assertNull($engine->subset($font, [1]));
        self::assertNull($engine->subset($font, [1]));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('libharfbuzz-subset is not installed', $warnings[0]);
    }

    public function testStopsWarningBeforeItFloodsTheLog(): void
    {
        $warnings = [];
        $engine = self::engine(null, $warnings);
        for ($i = 0; $i < 500; $i++) {
            $engine->warn("Message $i");
            $engine->warn("Message $i");
        }
        self::assertCount(101, $warnings);
        self::assertSame('Message 99', $warnings[99]);
        self::assertStringContainsString('no further warnings', $warnings[100]);
    }

    public function testForgetsLongTextsBeforeTheyFillTheMemory(): void
    {
        $font = Corpus::font('Noto Sans Bengali');
        $glyphs = array_fill(0, 1000, new Glyph(1, 0, 500, 0, 0));
        $shaper = new class ($font, $glyphs) implements Shaper {
            /** @var list<string> */
            public array $requests = [];

            /** @param list<Glyph> $glyphs */
            public function __construct(private readonly Font $font, private readonly array $glyphs)
            {
            }

            public function shape(array $texts, array $fonts, ShapingOptions $options): array
            {
                array_push($this->requests, ...$texts);

                return array_map(fn (string $text): ShapedText => new ShapedText($text, [
                    new GlyphRun($this->font, 0, 1, 'Beng', false, $this->glyphs),
                ]), $texts);
            }

            public function subset(Font $font, array $glyphs): ?string
            {
                return null;
            }

            public function prefersBatches(): bool
            {
                return false;
            }
        };
        $engine = self::engine($shaper);
        for ($i = 0; $i < 300; $i++) {
            $engine->width("text $i", $font, 10, 0, 0);
            $engine->width('often used', $font, 10, 0, 0);
        }
        self::assertCount(301, $shaper->requests);
        $engine->width('text 299', $font, 10, 0, 0);
        self::assertCount(301, $shaper->requests);
        $engine->width('text 0', $font, 10, 0, 0);
        self::assertCount(302, $shaper->requests);
    }

    /** @return array<string, array{string, string}> */
    public static function badFonts(): array
    {
        $bengali = (string) file_get_contents(Corpus::fontPath('Noto Sans Bengali'));

        return [
            'empty' => ['', 'empty or cut short'],
            'text' => ['This is not a font at all', 'not a TrueType or OpenType file'],
            'woff2' => ['wOF2' . str_repeat("\0", 40), 'is a WOFF file'],
            'cut short' => [substr($bengali, 0, 5000), 'damaged'],
            'no embedding' => [self::patch($bengali, 'OS/2', 8, "\0\2"), 'do not allow embedding'],
            'no glyphs' => [self::patch($bengali, 'maxp', 4, "\0\0"), 'no glyphs'],
        ];
    }

    private static function patch(string $font, string $tag, int $at, string $value): string
    {
        /** @var array{1: int} $offset */
        $offset = unpack('N', $font, (int) strpos($font, $tag) + 8);

        return substr_replace($font, $value, $offset[1] + $at, \strlen($value));
    }

    #[DataProvider('badFonts')]
    public function testExplainsWhatIsWrongWithAFont(string $data, string $message): void
    {
        $this->expectException(FontException::class);
        $this->expectExceptionMessage($message);
        new Font($data, 'Test');
    }

    public function testReadsTheSameCharactersAsHarfBuzz(): void
    {
        // The shaper reports what HarfBuzz itself draws as glyph 0.
        $shaper = new FfiShaper();
        foreach (array_keys(Corpus::FONTS) as $name) {
            $font = Corpus::font($name);
            foreach ([0x41, 0x995, 0x9CE, 0x20B9, 0x915, 0xB95, 0x627, 0x5D0, 0xE01, 0xAC00, 0x1F600] as $codePoint) {
                [$shaped] = $shaper->shape([mb_chr($codePoint)], [$font], new ShapingOptions());
                $drawn = ($shaped->runs[0]->glyphs[0]->id ?? 0) !== 0;
                self::assertSame($drawn, $font->has($codePoint), \sprintf('%s, U+%04X', $name, $codePoint));
            }
        }
    }
}
