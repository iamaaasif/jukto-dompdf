<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

use Jukto\Dompdf\Exception\DamagedFontException;
use Jukto\Dompdf\Exception\FontException;
use Jukto\Dompdf\Font\Bytes;
use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Font\Sfnt;
use Jukto\Dompdf\Shaper\ShapedText;

/**
 * The fonts of one PDF: collects the glyphs drawn and builds the font objects
 * at the end. A port of `document.ts` in @jukto/core.
 *
 * @internal
 */
final class DocumentFonts
{
    /** @var array<int, array{font: Font, id: string, usage: FontUsage}> by object ID */
    private array $fonts = [];

    /**
     * Writes a line and notes its glyphs.
     *
     * @param \Closure(string): string $key the page's resource name for a font object, given its id
     */
    public function write(ShapedText $line, float $x, float $y, float $size, \Closure $key): string
    {
        return LineWriter::write(
            $line,
            $x,
            $y,
            $size,
            fn (Font $font): FontUsage => $this->use($font)['usage'],
            fn (Font $font, int $resource): string => $key(self::root($this->use($font)['id'], $resource)),
        );
    }

    /** @return array{font: Font, id: string, usage: FontUsage} */
    private function use(Font $font): array
    {
        return $this->fonts[spl_object_id($font)] ??= [
            'font' => $font,
            'id' => 'font' . (\count($this->fonts) + 1),
            'usage' => new FontUsage($font),
        ];
    }

    private static function root(string $id, int $resource): string
    {
        return $resource === 0 ? $id : "{$id}_$resource";
    }

    /**
     * Everything to add to the PDF. Can be called again after drawing more.
     *
     * @param \Closure(Font, list<int>): ?string $subset    reduces a font to some glyphs, if it can
     * @param \Closure(string): string           $reference turns an object's id into a reference
     *
     * @return list<PdfObject>
     */
    public function objects(\Closure $subset, \Closure $reference): array
    {
        $builder = new FontObjects($reference);
        $out = [];
        foreach ($this->fonts as ['font' => $font, 'id' => $id, 'usage' => $usage]) {
            if ($usage->resources === []) {
                continue;
            }
            $glyphs = array_keys($usage->glyphs);
            sort($glyphs);
            $file = $font->subsettable ? $subset($font, $glyphs) : null;
            $baseFont = $font->postScriptName;
            if ($file === null) {
                $file = Sfnt::extractFace($font->data(), $font->index);
            } else {
                $baseFont = self::tag($baseFont, $glyphs, $usage) . "+$baseFont";
            }
            $tables = Sfnt::tables(new Bytes($file));
            $outlines = $tables[$font->trueType ? 'glyf' : 'CFF '] ?? null;
            if ($outlines === null) {
                throw new FontException(\sprintf('The subset of font "%s" came out without outlines', $font->name));
            }
            if (!$font->trueType) {
                $file = substr($file, ...$outlines);
            }
            $firstComposite = 0;
            $box = $font->box;
            if ($usage->composites !== []) {
                try {
                    [$file, $firstComposite, $box] = TrueTypeComposites::add($file, $usage->composites);
                } catch (DamagedFontException $error) {
                    $message = \sprintf('Font "%s" cannot be embedded: its outlines are damaged', $font->name);
                    throw new FontException($message, 0, $error);
                }
            }
            array_push($out, ...$builder->shared($font, $id, $baseFont, $file, $box));
            foreach ($usage->resources as $i => $table) {
                $root = self::root($id, $i);
                array_push($out, ...$builder->resource($font, $id, $root, $baseFont, $table, $firstComposite));
            }
        }

        return $out;
    }

    /**
     * A subset tag: six letters that depend only on the font and its glyphs.
     *
     * @param list<int> $glyphs sorted
     */
    private static function tag(string $name, array $glyphs, FontUsage $usage): string
    {
        $composites = [];
        foreach ($usage->composites as $composite) {
            $parts = [];
            foreach ($composite->parts as $part) {
                $parts[] = "$part->id,$part->x,$part->y";
            }
            $composites[] = $composite->width . ':' . implode(';', $parts);
        }
        // FNV-1a.
        $hash = 0x811C9DC5;
        foreach (str_split("$name:" . implode(',', $glyphs) . ':' . implode('|', $composites)) as $character) {
            $hash = (($hash ^ \ord($character)) * 0x01000193) & 0xFFFFFFFF;
        }
        $tag = '';
        for ($i = 0; $i < 6; $i++) {
            $tag .= \chr(65 + $hash % 26);
            $hash = intdiv($hash, 26);
        }

        return $tag;
    }
}
