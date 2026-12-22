<?php

declare(strict_types=1);

namespace Jukto\Dompdf;

use Dompdf\Cpdf;
use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Pdf\DocumentFonts;
use Jukto\Dompdf\Pdf\Number;
use Jukto\Dompdf\Text\Script;

/**
 * dompdf's PDF writer with Jukto's text. Everything that is not text, and text
 * that dompdf draws well by itself, goes to the original methods.
 *
 * @internal
 */
class JuktoCpdf extends Cpdf
{
    private Engine $engine;
    private DocumentFonts $documentFonts;
    /** @var array<string, int> object numbers by Jukto's ids */
    private array $objectNumbers = [];

    /** Makes a writer that goes on where another one is. */
    public static function adopt(Cpdf $original, Engine $engine): self
    {
        $writer = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        \Closure::bind(static function (Cpdf $from, Cpdf $to): void {
            // Runs as a method of Cpdf, so it reaches the private properties.
            foreach (array_keys(get_object_vars($from)) as $property) {
                $to->$property = $from->$property;
            }
        }, null, Cpdf::class)($original, $writer);
        $writer->engine = $engine;
        $writer->documentFonts = new DocumentFonts();

        return $writer;
    }

    /**
     * @param string       $fontName
     * @param string|mixed $encoding
     * @param bool         $set
     * @param bool         $isSubsetting
     *
     * @return int
     */
    public function selectFont($fontName, $encoding = '', $set = true, $isSubsetting = true)
    {
        $fontName = (string) $fontName;
        if (!isset($this->fonts[$fontName])) {
            $font = $this->engine->registered($fontName);
            if ($font !== null) {
                // There is no metrics file for it, so dompdf cannot load it.
                $this->fonts[$fontName] = self::metrics($font) + ['fontNum' => ++$this->numFonts];
            }
        }

        return parent::selectFont($fontName, $encoding, $set, $isSubsetting);
    }

    /**
     * The metrics as dompdf's font library would write them, so that a font
     * takes the same room whoever loads it.
     *
     * @return array<string, mixed>
     */
    private static function metrics(Font $font): array
    {
        $scale = static fn (int $value): int => (int) round($value * 1000 / $font->unitsPerEm);
        $box = static function (string $letter) use ($font): ?array {
            $glyph = $font->glyph(\ord($letter));

            return $glyph === 0 ? null : $font->glyphBox($glyph);
        };

        return [
            'isUnicode' => true,
            'isSubsetting' => false,
            'fileSuffix' => '',
            'FontName' => $font->postScriptName,
            'Ascender' => $scale($box('d')[3] ?? $font->ascent),
            'Descender' => $scale($box('p')[1] ?? $font->descent),
            'FontHeightOffset' => $scale($font->lineGap),
            'CapHeight' => $scale($box('H')[3] ?? $font->capHeight),
            'XHeight' => $scale($box('x')[3] ?? (int) ($font->capHeight * 0.7)),
            'UnderlinePosition' => $scale($font->underlinePosition),
            'UnderlineThickness' => $scale($font->underlineThickness),
            'FontBBox' => array_map($scale, $font->box),
            'ItalicAngle' => $font->italicAngle,
            'C' => [0x20 => $scale($font->advance($font->glyph(0x20)))],
        ];
    }

    /**
     * @param float  $x
     * @param float  $y
     * @param float  $size
     * @param string $text
     * @param float  $angle
     * @param float  $wordSpaceAdjust
     * @param float  $charSpaceAdjust
     * @param bool   $smallCaps
     *
     * @return void
     */
    public function addText(
        $x,
        $y,
        $size,
        $text,
        $angle = 0,
        $wordSpaceAdjust = 0,
        $charSpaceAdjust = 0,
        $smallCaps = false,
    ) {
        if (Script::isBlank((string) $text)) {
            return;
        }
        $font = $this->engine->fontFor($this->currentFont, (string) $text);
        if ($font === null) {
            parent::addText($x, $y, $size, $text, $angle, $wordSpaceAdjust, $charSpaceAdjust, $smallCaps);

            return;
        }
        $line = $this->engine->line((string) $text, $font, (float) $size, (float) $wordSpaceAdjust, (float) $charSpaceAdjust);
        $this->engine->reportMissing($line, $font);
        $turned = (float) $angle !== 0.0;
        $operators = $this->documentFonts->write(
            $line,
            $turned ? 0.0 : (float) $x,
            $turned ? 0.0 : (float) $y,
            (float) $size,
            $this->resourceName(...),
        );
        if ($turned && $operators !== '') {
            $a = deg2rad((float) $angle);
            $matrix = \sprintf('%.6F %.6F %.6F %.6F', cos($a), -sin($a), sin($a), cos($a));
            $operators = "q\n$matrix " . Number::format((float) $x) . ' ' . Number::format((float) $y)
                . " cm\n{$operators}Q\n";
        }
        $this->objects[$this->currentContents]['c'] .= "\n$operators";
    }

    /**
     * @param float  $size
     * @param string $text
     * @param float  $wordSpacing
     * @param float  $charSpacing
     */
    public function getTextWidth(float $size, string $text, float $wordSpacing = 0.0, float $charSpacing = 0.0): float
    {
        if (Script::isBlank($text)) {
            return 0.0;
        }
        $font = $this->engine->fontFor($this->currentFont, $text);
        if ($font === null) {
            return parent::getTextWidth($size, $text, $wordSpacing, $charSpacing);
        }

        return $this->engine->width($text, $font, $size, $wordSpacing, $charSpacing);
    }

    /** The name of a font in content streams; the first use adds it to the pages. */
    private function resourceName(string $id): string
    {
        $name = 'J' . substr($id, \strlen('font'));
        if (!isset($this->objectNumbers[$id])) {
            $number = $this->objectNumber($id);
            // @phpstan-ignore argument.type (dompdf documents only the string that other actions take)
            $this->o_pages($this->currentNode, 'font', ['fontNum' => $name, 'objNum' => $number]);
        }

        return "F$name";
    }

    /** dompdf numbers its objects in the order they are in, without gaps. */
    private function objectNumber(string $id): int
    {
        if (!isset($this->objectNumbers[$id])) {
            $this->numObj++;
            $this->objectNumbers[$id] = $this->numObj;
            $this->objects[$this->numObj] = ['t' => 'jukto', 'dictionary' => '<<>>', 'stream' => null];
        }

        return $this->objectNumbers[$id];
    }

    /**
     * Writes one object; dompdf calls this for objects of the type `jukto`.
     *
     * @param int    $id
     * @param string $action
     */
    protected function o_jukto($id, $action): ?string
    {
        if ($action !== 'out') {
            return null;
        }
        ['dictionary' => $dictionary, 'stream' => $stream] = $this->objects[$id];
        if ($this->encrypted) {
            $this->encryptInit($id);
            // The only strings are the names of the character collection.
            $dictionary = (string) preg_replace_callback(
                '/\((\w+)\)/',
                fn (array $match): string => '<' . bin2hex($this->ARC4($match[1])) . '>',
                $dictionary,
            );
        }
        if ($stream === null) {
            return "\n$id 0 obj\n$dictionary\nendobj";
        }
        $filter = '';
        if ($this->compressionReady && $this->options['compression']) {
            $filter = '/Filter /FlateDecode ';
            $stream = (string) gzcompress($stream, 6);
        }
        if ($this->encrypted) {
            $stream = $this->ARC4($stream);
        }
        $dictionary = substr($dictionary, 0, -2) . " $filter/Length " . \strlen($stream) . '>>';

        return "\n$id 0 obj\n$dictionary\nstream\n$stream\nendstream\nendobj";
    }

    /**
     * @param bool $debug
     *
     * @return string
     */
    public function output($debug = false)
    {
        $objects = $this->documentFonts->objects(
            $this->engine->subset(...),
            fn (string $id): string => $this->objectNumber($id) . ' 0 R',
        );
        foreach ($objects as $object) {
            $number = $this->objectNumber($object->id);
            $this->objects[$number]['dictionary'] = $object->dictionary;
            $this->objects[$number]['stream'] = $object->stream;
        }

        return parent::output($debug);
    }
}
