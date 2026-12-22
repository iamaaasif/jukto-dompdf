<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Shaper;

use Jukto\Dompdf\Font\Font;

/**
 * Turns text into glyphs with HarfBuzz, wherever that runs.
 *
 * @internal
 */
interface Shaper
{
    /**
     * @param list<string>         $texts single lines in UTF-8
     * @param non-empty-list<Font> $fonts in order of preference
     *
     * @return list<ShapedText> one per text
     */
    public function shape(array $texts, array $fonts, ShapingOptions $options): array;

    /**
     * Reduces a font to some of its glyphs, which keep their numbers.
     *
     * @param list<int> $glyphs
     *
     * @return string|null a font file, or `null` when this shaper cannot subset
     */
    public function subset(Font $font, array $glyphs): ?string;

    /** Whether several texts at once are much cheaper than one after the other. */
    public function prefersBatches(): bool;
}
