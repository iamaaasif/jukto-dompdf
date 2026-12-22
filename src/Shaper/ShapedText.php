<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Shaper;

/**
 * One line of text as positioned glyphs.
 *
 * @internal
 */
final class ShapedText
{
    /**
     * @param string         $text    UTF-16BE, in logical order
     * @param list<GlyphRun> $runs    from left to right
     * @param list<int>      $missing code points without a glyph
     */
    public function __construct(
        public readonly string $text,
        public readonly array $runs,
        public readonly array $missing = [],
    ) {
    }

    /** Width in 1/1000 of the font size. */
    public function width(): float
    {
        $width = 0.0;
        foreach ($this->runs as $run) {
            $advance = 0;
            foreach ($run->glyphs as $glyph) {
                $advance += $glyph->advance;
            }
            $width += $advance * 1000 / $run->font->unitsPerEm;
        }

        return $width;
    }
}
