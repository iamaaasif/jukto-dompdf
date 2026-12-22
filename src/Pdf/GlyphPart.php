<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

/**
 * A glyph placed inside a composite glyph, in font units.
 *
 * @internal
 */
final class GlyphPart
{
    public function __construct(public readonly int $id, public readonly int $x, public readonly int $y)
    {
    }
}
