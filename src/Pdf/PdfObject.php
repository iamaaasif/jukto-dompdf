<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

/**
 * One indirect object. The stream is uncompressed and the dictionary has no
 * `Length` yet.
 *
 * @internal
 */
final class PdfObject
{
    public function __construct(
        /** Unique in the document. */
        public readonly string $id,
        /** In PDF syntax. */
        public readonly string $dictionary,
        public readonly ?string $stream = null,
    ) {
    }
}
