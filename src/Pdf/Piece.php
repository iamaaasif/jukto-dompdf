<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

/**
 * Something drawn with a single character ID. Positions are font units from
 * the start of the run.
 *
 * @internal
 */
final class Piece
{
    /** @param non-empty-list<GlyphPart> $parts one glyph, or several to be joined into a composite */
    public function __construct(
        /** UTF-16BE. */
        public readonly string $text,
        public readonly int|float $x,
        public readonly int $y,
        public readonly array $parts,
    ) {
    }

    public function copiedAs(string $text): self
    {
        return new self($text, $this->x, $this->y, $this->parts);
    }
}
