<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Text;

use Jukto\Dompdf\Font\Font;

/**
 * Text with one font, script and direction, in logical order.
 *
 * @internal
 */
final class TextRun
{
    public function __construct(
        /** Offsets in UTF-16 units. */
        public readonly int $start,
        public int $end,
        public readonly Font $font,
        /** ISO 15924 tag. */
        public readonly string $script,
        /** Bidi embedding level; odd means right to left. */
        public readonly int $level,
    ) {
    }
}
