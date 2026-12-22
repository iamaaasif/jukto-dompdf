<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

/**
 * What a character ID draws and copies as.
 *
 * @internal
 */
final class CidEntry
{
    public function __construct(
        /** The font's glyph; for a composite its first part. */
        public readonly int $glyph,
        /** Index into {@see FontUsage::$composites}. */
        public readonly ?int $composite,
        /** UTF-16BE. */
        public readonly string $text,
        /** Advance in 1/1000 em. */
        public readonly int $width,
    ) {
    }
}
