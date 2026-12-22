<?php

declare(strict_types=1);

namespace Jukto\Dompdf;

use Dompdf\Helpers;
use Jukto\Dompdf\Exception\JuktoConfigurationException;
use Jukto\Dompdf\Exception\ShaperException;
use Jukto\Dompdf\Shaper\FfiShaper;
use Jukto\Dompdf\Shaper\HttpShaper;
use Jukto\Dompdf\Shaper\Shaper;
use Jukto\Dompdf\Shaper\ShapingOptions;

/**
 * Sets up Jukto for dompdf:
 *
 *     Jukto::configure(['fonts' => ['Noto Sans Bengali' => '/fonts/NotoSansBengali-Regular.ttf']]);
 *     $options = new \Dompdf\Options();
 *     $options->setPdfBackend(JuktoCanvas::class);
 *     $dompdf = new \Dompdf\Dompdf($options);
 *
 * @phpstan-type FontFile string|array{file: string, index?: int}
 */
final class Jukto
{
    /** Names of font weights and styles in dompdf, with the CSS weight and whether they are italic. */
    private const VARIANTS = [
        'normal' => [400, false],
        'bold' => [700, false],
        'italic' => [400, true],
        'bold_italic' => [700, true],
    ];

    private const DEFAULTS = [
        'shaper' => 'auto',
        'server' => null,
        'token' => null,
        'timeout' => 10.0,
        'fonts' => [],
        'language' => 'und',
        'features' => [],
        'takeOver' => true,
        'library' => null,
        'subsetLibrary' => null,
        'onWarning' => null,
    ];

    /** @var array<string, mixed> */
    private static array $settings = self::DEFAULTS;
    /** @var array<string, array{file: string, name: string, index: int}> by the path dompdf knows a font by */
    private static array $files = [];
    /** @var array<string, array<int|string, string>> paths by variant and lower-case family name */
    private static array $families = [];
    private static ?Engine $engine = null;
    /** @var array<string, array<int|string, string>> every family of this process, with its first files */
    private static array $history = [];

    /**
     * Sets the options for every dompdf instance created afterwards.
     *
     * - `shaper`: `ffi`, `http` or `auto` (FFI if it works, else the server)
     * - `server`: address of a Jukto server, for example `http://127.0.0.1:8787`
     * - `token`: the server's bearer token
     * - `timeout`: seconds one request to the server may take
     * - `fonts`: font files by family name. A family can also be a list by
     *   variant: `normal`, `bold`, `italic`, `bold_italic`, `300`, `300_italic`…
     *   Missing variants use the closest one. For a `.ttc` file give
     *   `['file' => …, 'index' => 1]`.
     * - `language`: BCP 47 tag of the text, for fonts with language-specific shapes
     * - `features`: OpenType features, for example `['ss01' => true]`
     * - `takeOver`: whether text that needs shaping is also drawn by Jukto when
     *   its font was loaded by dompdf (`@font-face`); on by default
     * - `library`, `subsetLibrary`: paths of libharfbuzz and libharfbuzz-subset
     *   when the system does not find them by itself
     * - `onWarning`: called with a message when a character has no glyph or a
     *   font cannot be subset; dompdf's warning list gets it otherwise
     *
     * @param array{
     *     shaper?: 'auto'|'ffi'|'http',
     *     server?: string|null,
     *     token?: string|null,
     *     timeout?: int|float,
     *     fonts?: array<string, string|array<int|string, mixed>>,
     *     language?: string,
     *     features?: array<string, bool|int>,
     *     takeOver?: bool,
     *     library?: string|null,
     *     subsetLibrary?: string|null,
     *     onWarning?: (callable(string): void)|null,
     * } $options
     */
    public static function configure(array $options = []): void
    {
        $unknown = array_diff_key($options, self::DEFAULTS);
        if ($unknown !== []) {
            throw self::bad(\sprintf(
                'Unknown option "%s"; Jukto knows %s',
                array_key_first($unknown),
                implode(', ', array_keys(self::DEFAULTS)),
            ));
        }
        $settings = $options + self::DEFAULTS;
        self::check($settings);
        [$files, $families] = self::readFonts($settings['fonts']);

        self::$settings = $settings;
        // dompdf remembers paths, so the files of earlier calls stay available.
        self::$files = $files + self::$files;
        self::$families = $families;
        foreach ($families as $family => $variants) {
            self::$history[$family] ??= $variants;
        }
        self::$engine = null;
        // dompdf looks the backend up without autoloading.
        class_exists(JuktoCanvas::class);
    }

    /** @param array<string, mixed> $settings */
    private static function check(array $settings): void
    {
        if (!\in_array($settings['shaper'], ['auto', 'ffi', 'http'], true)) {
            throw self::bad('"shaper" must be "auto", "ffi" or "http"');
        }
        foreach (['server', 'token', 'library', 'subsetLibrary'] as $key) {
            if ($settings[$key] !== null && !\is_string($settings[$key])) {
                throw self::bad("\"$key\" must be a string");
            }
        }
        if ($settings['shaper'] === 'http' && $settings['server'] === null) {
            throw self::bad('"shaper" is "http", so "server" must be the address of a Jukto server');
        }
        if (!is_numeric($settings['timeout']) || $settings['timeout'] <= 0) {
            throw self::bad('"timeout" must be a positive number of seconds');
        }
        if (!\is_bool($settings['takeOver'])) {
            throw self::bad('"takeOver" must be true or false');
        }
        if (!\is_string($settings['language']) || preg_match('/^[A-Za-z0-9-]{1,64}$/', $settings['language']) !== 1) {
            throw self::bad('"language" must be a BCP 47 tag such as "bn"');
        }
        if (!\is_array($settings['features'])) {
            throw self::bad('"features" must be an array of OpenType features');
        }
        foreach ($settings['features'] as $tag => $value) {
            if (preg_match('/^[\x20-\x7E]{4}$/', (string) $tag) !== 1 || !(\is_bool($value) || (\is_int($value) && $value >= 0))) {
                throw self::bad(\sprintf('Feature "%s" must be a four-letter tag with true, false or a number', $tag));
            }
        }
        if ($settings['onWarning'] !== null && !\is_callable($settings['onWarning'])) {
            throw self::bad('"onWarning" must be callable');
        }
    }

    private static function bad(string $message): JuktoConfigurationException
    {
        return new JuktoConfigurationException($message);
    }

    /**
     * @return array{
     *     array<string, array{file: string, name: string, index: int}>,
     *     array<string, array<int|string, string>>,
     * }
     */
    private static function readFonts(mixed $fonts): array
    {
        if (!\is_array($fonts)) {
            throw self::bad('"fonts" must be an array of font files by family name');
        }
        $files = [];
        $families = [];
        foreach ($fonts as $family => $variants) {
            $family = (string) $family;
            if (!\is_array($variants) || isset($variants['file'])) {
                $variants = ['normal' => $variants];
            }
            $given = [];
            foreach ($variants as $variant => $font) {
                $file = \is_array($font) ? $font['file'] ?? null : $font;
                $index = \is_array($font) ? $font['index'] ?? 0 : 0;
                if (!\is_string($file) || !\is_int($index)) {
                    throw self::bad(\sprintf('The font file of "%s" must be a path', $family));
                }
                $real = realpath($file);
                if ($real === false || !is_file($real)) {
                    throw self::bad(\sprintf('The font file "%s" of "%s" does not exist', $file, $family));
                }
                $path = $real . ($index === 0 ? '' : "#$index");
                $files[$path] = ['file' => $real, 'name' => $family, 'index' => $index];
                $given[] = [...self::variant((string) $variant, $family), $path];
            }
            if ($given === []) {
                throw self::bad(\sprintf('Font "%s" has no files', $family));
            }
            $families[mb_strtolower($family, 'UTF-8')] = self::fillVariants($given);
        }

        return [$files, $families];
    }

    /** @return array{int, bool} weight and whether it is italic */
    private static function variant(string $name, string $family): array
    {
        if (isset(self::VARIANTS[$name])) {
            return self::VARIANTS[$name];
        }
        if (preg_match('/^([1-9]00)(_italic)?$/', $name, $match) === 1) {
            return [(int) $match[1], isset($match[2])];
        }

        throw self::bad(\sprintf(
            'Font "%s" has the unknown variant "%s"; use normal, bold, italic, bold_italic, or a weight like 300 or'
            . ' 300_italic',
            $family,
            $name,
        ));
    }

    /**
     * Headings and table headers are bold by default. Without a bold file
     * dompdf would change to another family there, which has no Bangla.
     *
     * @param non-empty-list<array{int, bool, string}> $given weight, italic and path
     *
     * @return array<int|string, string> a path for every variant
     */
    private static function fillVariants(array $given): array
    {
        $all = [];
        foreach ([false, true] as $italic) {
            for ($weight = 100; $weight <= 900; $weight += 100) {
                $best = null;
                $least = PHP_INT_MAX;
                foreach ($given as [$own, $ownItalic, $path]) {
                    // The right slant matters more than the weight; between two
                    // weights at the same distance, bold text takes the bolder.
                    $distance = abs($own - $weight) * 2
                        + ($ownItalic === $italic ? 0 : 10_000)
                        + (($own > $weight) === ($weight > 500) ? 0 : 1);
                    if ($distance < $least) {
                        $least = $distance;
                        $best = $path;
                    }
                }
                $name = match ($weight) {
                    400 => $italic ? 'italic' : 'normal',
                    700 => $italic ? 'bold_italic' : 'bold',
                    default => $weight . ($italic ? '_italic' : ''),
                };
                $all[$name] = (string) $best;
            }
        }

        return $all;
    }

    /**
     * Font families to add to dompdf.
     *
     * @internal
     *
     * @return array<string, array<int|string, string>>
     */
    public static function families(): array
    {
        return self::$families;
    }

    /**
     * Variants that had another file in an earlier call. dompdf looks a family
     * up only once per process.
     *
     * @internal
     *
     * @return list<array{string, string, string}> family as configured, variant and path
     */
    public static function changedVariants(): array
    {
        $changed = [];
        foreach (self::$families as $family => $variants) {
            foreach (array_diff_assoc($variants, self::$history[$family]) as $variant => $path) {
                // dompdf's memory depends on upper and lower case.
                $changed[] = [self::$files[$path]['name'], (string) $variant, $path];
            }
        }

        return $changed;
    }

    /** @internal */
    public static function engine(): Engine
    {
        if (self::$engine === null) {
            $features = array_map(intval(...), self::$settings['features']);
            ksort($features, SORT_STRING);
            $onWarning = self::$settings['onWarning'];
            self::$engine = new Engine(
                self::createShaper(),
                self::$files,
                new ShapingOptions(self::$settings['language'], $features),
                self::$settings['takeOver'],
                $onWarning === null
                    ? static fn (string $message) => Helpers::record_warnings(E_USER_WARNING, $message, __FILE__, (string) __LINE__)
                    : $onWarning(...),
            );
        }

        return self::$engine;
    }

    private static function createShaper(): Shaper
    {
        ['shaper' => $kind, 'server' => $server, 'library' => $library, 'subsetLibrary' => $subset] = self::$settings;
        if ($kind !== 'http') {
            try {
                return new FfiShaper($library, $subset);
            } catch (ShaperException $error) {
                if ($kind === 'ffi' || $server === null) {
                    throw new JuktoConfigurationException(
                        "Jukto needs HarfBuzz to shape text, in one of two ways:\n"
                        . "1. On this machine: install the PHP extension \"ffi\" and the library (on Debian and Ubuntu:\n"
                        . "   apt install libharfbuzz0b libharfbuzz-subset0) and set ffi.enable=true in php.ini.\n"
                        . "   That failed with: {$error->getMessage()}\n"
                        . "2. With a server: run \"npx @jukto/server\" and pass its address, for example\n"
                        . "   Jukto::configure(['server' => 'http://127.0.0.1:8787']).",
                        0,
                        $error,
                    );
                }
            }
        }

        return new HttpShaper((string) $server, self::$settings['token'], (float) self::$settings['timeout']);
    }
}
