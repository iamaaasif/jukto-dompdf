<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Shaper;

use Jukto\Dompdf\Font\Font;

/**
 * Glyphs of one font, script and direction, from left to right.
 *
 * @internal
 */
final class GlyphRun
{
    /** @param list<Glyph> $glyphs */
    public function __construct(
        public readonly Font $font,
        /** Offsets in UTF-16 units. */
        public readonly int $start,
        public readonly int $end,
        /** ISO 15924 tag. */
        public readonly string $script,
        public readonly bool $rtl,
        public readonly array $glyphs,
    ) {
    }

    /** @param list<Glyph> $glyphs */
    public function with(array $glyphs): self
    {
        return new self($this->font, $this->start, $this->end, $this->script, $this->rtl, $glyphs);
    }
}
