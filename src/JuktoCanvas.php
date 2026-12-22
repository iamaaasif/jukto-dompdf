<?php

declare(strict_types=1);

namespace Jukto\Dompdf;

use Dompdf\Adapter\CPDF;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Jukto\Dompdf\Text\Script;

/**
 * The drawing backend to give to dompdf:
 *
 *     $options->setPdfBackend(JuktoCanvas::class);
 *
 * Call {@see Jukto::configure()} first, also without options: dompdf looks for
 * the class without autoloading and would silently use its own backend.
 */
class JuktoCanvas extends CPDF
{
    /** Where dompdf breaks lines, from `Dompdf\FrameReflower\Text`. */
    private const WORD_BREAK = '/([^\S\xA0\x{202F}\x{2007}\n]+|\R|\-+|\xAD+)/u';

    private readonly Engine $engine;
    /** @var array<string, array{name: string, variants: array<int|string, string>}> the fonts the engine knows */
    private readonly array $families;
    private ?int $readDocument = null;
    /** The font that had the last character dompdf asked about. */
    private string $lastFont = '';

    /**
     * @param string|float[] $paper
     */
    public function __construct($paper = 'letter', string $orientation = 'portrait', ?Dompdf $dompdf = null)
    {
        parent::__construct($paper, $orientation, $dompdf);
        $this->engine = Jukto::engine();
        $this->families = Jukto::families();
        $this->_pdf = JuktoCpdf::adopt($this->_pdf, $this->engine);
        $this->addFamilies();
    }

    /**
     * Tells dompdf about the registered fonts. Its public method for that
     * would also save them to a file in its font directory.
     */
    private function addFamilies(): void
    {
        /** @var FontMetrics|null $metrics not there yet while dompdf creates its first canvas */
        $metrics = $this->_dompdf->getFontMetrics();
        if ($metrics === null) {
            return;
        }
        $known = $metrics->getFontFamilies();
        $new = array_filter(
            $this->families,
            static fn (array $family, string $key): bool => ($known[$key] ?? null) !== $family['variants'],
            ARRAY_FILTER_USE_BOTH,
        );
        if ($new === []) {
            return;
        }
        $variants = array_map(static fn (array $family): array => $family['variants'], $new);
        \Closure::bind(static function (FontMetrics $metrics, array $families): void {
            $metrics->fontFamilies = $families + $metrics->fontFamilies;
        }, null, FontMetrics::class)($metrics, $variants);
        // dompdf looks a family up only once per process.
        foreach ($new as ['name' => $name, 'variants' => $paths]) {
            foreach ($paths as $variant => $path) {
                if ($metrics->getFont($name, (string) $variant) !== $path) {
                    $this->engine->warn(\sprintf(
                        'dompdf remembers the font "%s" as it was before, until this process ends; give the new one'
                        . ' a name of its own',
                        $name,
                    ));
                    break;
                }
            }
        }
    }

    /**
     * dompdf asks for this when it starts to render, before it looks up any
     * font, so it is the moment to add ours.
     *
     * @return float
     */
    public function get_width()
    {
        $this->addFamilies();
        /** @var \DOMDocument|null $document */
        $document = $this->_dompdf->getDom();
        if ($document !== null && $this->readDocument !== spl_object_id($document)) {
            $this->readDocument = spl_object_id($document);
            $this->engine->expect(static fn (): array => self::textsOf($document));
        }

        return parent::get_width();
    }

    /**
     * What dompdf is going to measure: every text, and each of its words.
     *
     * @return list<string>
     */
    private static function textsOf(\DOMDocument $document): array
    {
        $texts = [];
        foreach ((new \DOMXPath($document))->query('//body//text()') ?: [] as $node) {
            $text = trim((string) preg_replace('/\s+/', ' ', (string) $node->nodeValue));
            $texts[$text] = true;
            foreach (array_chunk(preg_split(self::WORD_BREAK, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [], 2) as $chunk) {
                $separator = $chunk[1] ?? '';
                $texts[$separator === ' ' ? $chunk[0] : $chunk[0] . $separator] = true;
            }
        }
        unset($texts['']);

        return array_map(strval(...), array_keys($texts));
    }

    public function font_supports_char(string $font, string $char): bool
    {
        if ($char === '') {
            return true;
        }
        $codePoint = (int) mb_ord($char, 'UTF-8');
        // dompdf goes through a text, tries its fonts in order for every
        // character and starts a new piece where the font changes. Joiners must
        // not do that: they belong to the letter before them.
        if ($codePoint !== 0xAD && Script::isInvisible($codePoint)) {
            return $font === $this->lastFont;
        }
        $registered = $this->engine->registered($font);
        $supported = $registered === null
            ? parent::font_supports_char($font, $char)
            : $registered->shows($codePoint) || $codePoint === 0xAD;
        if ($supported) {
            $this->lastFont = $font;
        }

        return $supported;
    }
}
