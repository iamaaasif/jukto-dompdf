<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Shaper;

/**
 * One positioned glyph, in font units.
 *
 * @internal
 */
final class Glyph
{
    public function __construct(
        /** Glyph index in the font. */
        public readonly int $id,
        /** Offset in the text, in UTF-16 units, of the character this glyph starts at. */
        public readonly int $cluster,
        public readonly int|float $advance,
        public readonly int $x,
        public readonly int $y,
    ) {
    }

    public function widened(float $extra): self
    {
        return new self($this->id, $this->cluster, $this->advance + $extra, $this->x, $this->y);
    }
}
