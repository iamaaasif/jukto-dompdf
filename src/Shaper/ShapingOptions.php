<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Shaper;

/**
 * What changes the shapes of a text besides its font.
 *
 * @internal
 */
final class ShapingOptions
{
    /** Identifies equal options. */
    public readonly string $key;

    /** @param array<string, int> $features OpenType features by tag */
    public function __construct(
        /** BCP 47 tag. */
        public readonly string $language = 'und',
        public readonly array $features = [],
    ) {
        $key = $language;
        foreach ($features as $tag => $value) {
            $key .= ",$tag=$value";
        }
        $this->key = $key;
    }

    /** Spaced-out letters must not stay joined in a ligature. */
    public function withoutLigatures(): self
    {
        $features = $this->features + ['liga' => 0, 'clig' => 0];
        ksort($features, SORT_STRING);

        return new self($this->language, $features);
    }
}
