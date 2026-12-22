<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

/**
 * A glyph made of others, added to the embedded copy of the font.
 *
 * @internal
 */
final class Composite
{
    /** @param non-empty-list<GlyphPart> $parts */
    public function __construct(
        public readonly array $parts,
        /** Advance in 1/1000 em. */
        public readonly int $width,
    ) {
    }
}
