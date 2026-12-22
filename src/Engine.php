<?php

declare(strict_types=1);

namespace Jukto\Dompdf;

use Jukto\Dompdf\Exception\FontException;
use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Shaper\ShapedText;
use Jukto\Dompdf\Shaper\Shaper;
use Jukto\Dompdf\Shaper\ShapingOptions;
use Jukto\Dompdf\Text\Characters;
use Jukto\Dompdf\Text\Script;
use Jukto\Dompdf\Text\Utf16;

/**
 * Decides which text Jukto draws, shapes it and remembers the result. One
 * engine serves every PDF of a process.
 *
 * @internal
 */
final class Engine
{
    private const SOFT_HYPHEN = "\u{AD}";
    private const HYPHEN = "\u{2010}";
    /** How many glyphs of shaped texts to remember; 100,000 take about 15 MB. */
    private const REMEMBERED = 100_000;
    /**
     * Bytes from which a text is measured word by word. No line is that long,
     * but dompdf measures all the text that is left before it breaks a line.
     */
    private const LONG = 1000;
    /** Odd input could give a warning for every character there is. */
    private const WARNINGS = 100;
    /** The files dompdf looks for next to its font metrics, and OpenType. */
    private const EXTENSIONS = ['ttf', 'TTF', 'otf', 'OTF'];

    /** @var array<string, ShapedText> the last used at the end */
    private array $shaped = [];
    /** @var array<string, array<string, float>> widths of the words of long texts in em, by font and options */
    private array $words = [];
    /** What the remembered texts add up to, in glyphs. */
    private int $weight = 0;
    /** @var array<string, Font> opened fonts by path */
    private array $registered = [];
    /** @var array<string, array{file: string, trueType: bool, font: ?Font}|false> fonts dompdf loads itself */
    private array $found = [];
    /** @var list<string> texts that will probably be asked for */
    private array $expected = [];
    /** @var array<int, true> fonts that the expected texts were shaped in */
    private array $prepared = [];
    /** @var array<string, true> */
    private array $warned = [];
    private readonly ShapingOptions $withoutLigatures;

    /**
     * @param array<string, array{file: string, name: string, index: int}> $fonts     registered fonts by the path dompdf
     *                                                                                knows them by
     * @param bool                                                         $takeOver  whether to draw text that needs
     *                                                                                shaping in dompdf's own fonts too
     * @param \Closure(string): void                                       $onWarning
     */
    public function __construct(
        private readonly Shaper $shaper,
        private readonly array $fonts,
        private readonly ShapingOptions $options,
        private readonly bool $takeOver,
        private readonly \Closure $onWarning,
    ) {
        $this->withoutLigatures = $options->withoutLigatures();
    }

    /** Reports a problem once, and no more than {@see self::WARNINGS} different ones. */
    public function warn(string $message): void
    {
        $count = \count($this->warned);
        if ($count > self::WARNINGS || isset($this->warned[$message])) {
            return;
        }
        $this->warned[$message] = true;
        ($this->onWarning)($count < self::WARNINGS ? $message : 'Jukto gives no further warnings in this process');
    }

    /** A font registered with {@see Jukto::configure()}, given the path dompdf knows it by. */
    public function registered(string $path): ?Font
    {
        if (!isset($this->fonts[$path])) {
            return null;
        }
        $font = $this->fonts[$path];

        return $this->registered[$path] ??= Font::open($font['file'], $font['name'], $font['index']);
    }

    /** The font to draw a text with, or `null` when dompdf does that well enough. */
    public function fontFor(string $path, string $text): ?Font
    {
        $font = $this->registered($path);
        if ($font !== null || !$this->takeOver) {
            return $font;
        }
        $found = $this->found[$path] ??= self::find($path);
        // dompdf cannot embed CFF outlines, whatever the text.
        if ($found === false || ($found['trueType'] && !Characters::needShaping($text))) {
            return null;
        }
        if ($found['font'] === null) {
            try {
                $found['font'] = Font::open($found['file'], basename($path));
            } catch (FontException $error) {
                $this->warn($error->getMessage());
                $found = false;
            }
            $this->found[$path] = $found;
        }

        return $found === false ? null : $found['font'];
    }

    /** @return array{file: string, trueType: bool, font: ?Font}|false */
    private static function find(string $path): array|false
    {
        foreach (self::EXTENSIONS as $extension) {
            $file = "$path.$extension";
            if (is_file($file)) {
                return [
                    'file' => $file,
                    'trueType' => file_get_contents($file, false, null, 0, 4) !== 'OTTO',
                    'font' => null,
                ];
            }
        }

        return false;
    }

    /**
     * Texts that will probably be measured soon. A shaper that prefers
     * batches gets them all at once.
     *
     * @param \Closure(): list<string> $texts
     */
    public function expect(\Closure $texts): void
    {
        if ($this->shaper->prefersBatches()) {
            $this->expected = $texts();
            $this->prepared = [];
        }
    }

    /** One line of text without spacing. */
    private function shape(string $text, Font $font, ShapingOptions $options): ShapedText
    {
        $prefix = spl_object_id($font) . "\0$options->key\0";
        $key = $prefix . $text;
        $shaped = $this->shaped[$key] ?? null;
        if ($shaped === null) {
            $texts = [$text];
            if ($this->expected !== [] && $options === $this->options && !isset($this->prepared[spl_object_id($font)])) {
                $this->prepared[spl_object_id($font)] = true;
                foreach ($this->expected as $expected) {
                    // Long texts are measured by their words.
                    if (\strlen($expected) > self::LONG) {
                        continue;
                    }
                    if ($expected !== $text && !isset($this->shaped[$prefix . $expected]) && $this->covers($font, $expected)) {
                        $texts[] = $expected;
                    }
                }
            }
            $results = $this->shaper->shape($texts, [$font], $options);
            foreach (\array_slice($texts, 1) as $i => $extra) {
                $this->shaped[$prefix . $extra] = $results[$i + 1];
                $this->weight += self::weigh($results[$i + 1]);
            }
            $shaped = $results[0];
            $this->weight += self::weigh($shaped);
        } else {
            unset($this->shaped[$key]);
        }
        $this->shaped[$key] = $shaped;
        while ($this->weight > self::REMEMBERED && \count($this->shaped) > 1) {
            $oldest = array_key_first($this->shaped);
            $this->weight -= self::weigh($this->shaped[$oldest]);
            unset($this->shaped[$oldest]);
        }

        return $shaped;
    }

    /** What a text costs to remember, in glyphs. */
    private static function weigh(ShapedText $text): int
    {
        $weight = 8;
        foreach ($text->runs as $run) {
            $weight += \count($run->glyphs);
        }

        return $weight;
    }

    private function covers(Font $font, string $text): bool
    {
        foreach (Utf16::codePoints(Utf16::fromUtf8($text)) as $codePoint) {
            if (!$font->shows($codePoint) && !Script::isInvisible($codePoint)) {
                return false;
            }
        }

        return true;
    }

    /** Leaves out what draws nothing, and shows the hyphen at the end of a broken word. */
    private static function clean(string $text, Font $font): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', mb_scrub($text, 'UTF-8'));
        if (str_ends_with($text, self::SOFT_HYPHEN)) {
            $text = substr($text, 0, -\strlen(self::SOFT_HYPHEN)) . ($font->has(0x2010) ? self::HYPHEN : '-');
        }

        return $text;
    }

    /**
     * A line ready to draw.
     *
     * @param float $size          in points
     * @param float $wordSpacing   points to add to every space
     * @param float $letterSpacing points to add between characters
     */
    public function line(string $text, Font $font, float $size, float $wordSpacing, float $letterSpacing): ShapedText
    {
        $text = self::clean($text, $font);
        $options = $letterSpacing === 0.0 ? $this->options : $this->withoutLigatures;
        $line = $this->shape($text, $font, $options);
        if ($size <= 0.0 || ($wordSpacing === 0.0 && $letterSpacing === 0.0)) {
            return $line;
        }

        return self::spaced($line, $wordSpacing / $size, $letterSpacing / $size);
    }

    /** The width of a text in points, with the spacing after its last character like dompdf. */
    public function width(string $text, Font $font, float $size, float $wordSpacing, float $letterSpacing): float
    {
        if ($letterSpacing === 0.0 && \strlen($text) > self::LONG) {
            return $this->widthOfWords(self::clean($text, $font), $font, $size, $wordSpacing);
        }
        $line = $this->line($text, $font, $size, $wordSpacing, $letterSpacing);
        $last = $line->runs[\count($line->runs) - 1] ?? null;
        $end = $last === null || isset(Script::JOINING[$last->script]) ? 0.0 : $letterSpacing;

        return $line->width() * $size / 1000 + $end;
    }

    /** The same without kerning between words and spaces. */
    private function widthOfWords(string $text, Font $font, float $size, float $wordSpacing): float
    {
        $key = spl_object_id($font) . "\0{$this->options->key}";
        if (\count($this->words[$key] ?? []) > self::REMEMBERED) {
            unset($this->words[$key]);
        }
        $known = &$this->words[$key];
        $width = 0.0;
        $words = explode(' ', $text);
        foreach ($words as $word) {
            $width += $known[$word] ??= $word === '' ? 0.0 : $this->shape($word, $font, $this->options)->width();
        }
        $space = $known[' '] ??= $this->shape(' ', $font, $this->options)->width();

        return ($width + (\count($words) - 1) * $space) * $size / 1000 + (\count($words) - 1) * $wordSpacing;
    }

    /**
     * Widens spaces, and the last glyph of every cluster except the line's
     * last one. The same rules as in `paragraph.ts` of @jukto/core, but
     * no-break spaces stay as they are, because dompdf does not count them
     * when it justifies a line. The amounts are in em.
     */
    private static function spaced(ShapedText $line, float $word, float $letter): ShapedText
    {
        $codePoints = Utf16::codePoints($line->text);
        $starts = [];
        foreach ($line->runs as $run) {
            $starts[$run->start] = true;
            foreach ($run->glyphs as $glyph) {
                $starts[$glyph->cluster] = true;
            }
        }
        // The character that each offset belongs to.
        $cluster = [];
        $current = 0;
        $boundaries = array_flip(Script::get()->clusters($codePoints));
        foreach ($codePoints as $offset => $_) {
            if (isset($boundaries[$offset], $starts[$offset])) {
                $current = $offset;
            }
            $cluster[$offset] = $current;
        }

        $runs = [];
        $lastRun = \count($line->runs) - 1;
        foreach ($line->runs as $r => $run) {
            $space = $word * $run->font->unitsPerEm;
            $extra = isset(Script::JOINING[$run->script]) ? 0.0 : $letter * $run->font->unitsPerEm;
            $glyphs = [];
            foreach ($run->glyphs as $i => $glyph) {
                $add = 0.0;
                $previous = $run->glyphs[$i - 1] ?? null;
                if ($codePoints[$glyph->cluster] === 0x20 && $previous?->cluster !== $glyph->cluster) {
                    $add += $space;
                }
                $next = $run->glyphs[$i + 1] ?? null;
                if ($next === null ? $r < $lastRun : $cluster[$next->cluster] !== $cluster[$glyph->cluster]) {
                    $add += $extra;
                }
                $glyphs[] = $add === 0.0 ? $glyph : $glyph->widened($add);
            }
            $runs[] = $run->with($glyphs);
        }

        return new ShapedText($line->text, $runs, $line->missing);
    }

    /** Warns about characters that will show as empty boxes. */
    public function reportMissing(ShapedText $line, Font $font): void
    {
        foreach ($line->missing as $codePoint) {
            $this->warn(\sprintf(
                'Font "%s" has no glyph for "%s" (U+%04X); add a font that has it to font-family',
                $font->name,
                mb_chr($codePoint, 'UTF-8'),
                $codePoint,
            ));
        }
    }

    /**
     * @param list<int> $glyphs
     *
     * @return string|null a font file, or `null` when the whole font has to be embedded
     */
    public function subset(Font $font, array $glyphs): ?string
    {
        $file = $this->shaper->subset($font, $glyphs);
        if ($file === null) {
            $this->warn(\sprintf(
                'Font "%s" is embedded whole, because the library libharfbuzz-subset is not installed or too old;'
                . ' PDFs get smaller with it',
                $font->name,
            ));
        }

        return $file;
    }
}
