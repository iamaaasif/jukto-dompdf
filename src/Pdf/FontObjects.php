<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

use Jukto\Dompdf\Font\Font;

/**
 * The PDF objects of an embedded font. A port of `font-objects.ts` and
 * `tounicode.ts` in @jukto/core.
 *
 * @internal
 */
final class FontObjects
{
    private const FIXED_PITCH = 1;
    private const SYMBOLIC = 4;
    private const ITALIC = 64;
    /** A CMap allows at most this many mappings in one block (ISO 32000-1, 9.10.3). */
    private const BLOCK = 100;

    /** @param \Closure(string): string $reference turns an object's id into a reference such as `7 0 R` */
    public function __construct(private readonly \Closure $reference)
    {
    }

    /** @param array<string, string> $entries */
    private static function dictionary(array $entries): string
    {
        $out = [];
        foreach ($entries as $key => $value) {
            $out[] = "/$key $value";
        }

        return '<<' . implode(' ', $out) . '>>';
    }

    /**
     * The font file and descriptor that all resources of one font share.
     *
     * @param string                    $file the font file, or the bare CFF table
     * @param array{int, int, int, int} $box
     *
     * @return list<PdfObject>
     */
    public function shared(Font $font, string $id, string $baseFont, string $file, array $box): array
    {
        $scale = static fn (int $n): string => (string) Number::round($n * 1000 / $font->unitsPerEm);
        $flags = self::SYMBOLIC
            | ($font->fixedPitch ? self::FIXED_PITCH : 0)
            | ($font->italicAngle !== 0.0 ? self::ITALIC : 0);

        return [
            // ISO 32000-1, 9.9: embedded font programs. CFF outlines go in
            // without the OpenType file around them: viewers built on FreeType
            // (poppler, PDFium) would take the CIDs of a CID-keyed font for
            // glyph IDs.
            new PdfObject("$id:file", self::dictionary($font->trueType
                ? ['Length1' => Number::format(\strlen($file))]
                : ['Subtype' => '/CIDFontType0C']), $file),
            // ISO 32000-1, 9.8: font descriptors.
            new PdfObject("$id:descriptor", self::dictionary([
                'Type' => '/FontDescriptor',
                'FontName' => "/$baseFont",
                'Flags' => (string) $flags,
                'FontBBox' => '[' . implode(' ', array_map($scale, $box)) . ']',
                'ItalicAngle' => Number::format($font->italicAngle),
                'Ascent' => $scale($font->ascent),
                'Descent' => $scale($font->descent),
                'CapHeight' => $scale($font->capHeight),
                // No table stores the stem width; this is the usual estimate from the weight.
                'StemV' => (string) Number::round(50 + ($font->weight / 65) ** 2),
                $font->trueType ? 'FontFile2' : 'FontFile3' => ($this->reference)("$id:file"),
            ])),
        ];
    }

    /**
     * The objects of one Type0 font resource (ISO 32000-1, 9.7).
     *
     * @param array<int, CidEntry> $table
     *
     * @return list<PdfObject>
     */
    public function resource(
        Font $font,
        string $sharedId,
        string $id,
        string $baseFont,
        array $table,
        int $firstComposite,
    ): array {
        ksort($table);
        $objects = [];
        if ($font->trueType) {
            $map = array_fill(0, (int) array_key_last($table) + 1, 0);
            foreach ($table as $cid => $entry) {
                $map[$cid] = $entry->composite === null ? $entry->glyph : $firstComposite + $entry->composite;
            }
            $objects[] = new PdfObject("$id:gids", '<<>>', pack('n*', ...$map));
        }
        $objects[] = new PdfObject("$id:unicode", '<<>>', self::toUnicode($table));
        $objects[] = new PdfObject("$id:cidfont", self::dictionary([
            'Type' => '/Font',
            'Subtype' => $font->trueType ? '/CIDFontType2' : '/CIDFontType0',
            'BaseFont' => "/$baseFont",
            'CIDSystemInfo' => '<</Registry (Adobe) /Ordering (Identity) /Supplement 0>>',
            'FontDescriptor' => ($this->reference)("$sharedId:descriptor"),
            'W' => self::widths($table),
        ] + ($font->trueType ? ['CIDToGIDMap' => ($this->reference)("$id:gids")] : [])));
        $objects[] = new PdfObject($id, self::dictionary([
            'Type' => '/Font',
            'Subtype' => '/Type0',
            'BaseFont' => "/$baseFont",
            'Encoding' => '/Identity-H',
            'DescendantFonts' => '[' . ($this->reference)("$id:cidfont") . ']',
            'ToUnicode' => ($this->reference)("$id:unicode"),
        ]));

        return $objects;
    }

    /**
     * `W` array of a CIDFont: runs of neighbouring CIDs (ISO 32000-1, 9.7.4.3).
     *
     * @param array<int, CidEntry> $table sorted by CID
     */
    private static function widths(array $table): string
    {
        $groups = [];
        $first = -1;
        $previous = -2;
        foreach ($table as $cid => $entry) {
            if ($cid !== $previous + 1) {
                $first = $cid;
            }
            $groups[$first][] = $entry->width;
            $previous = $cid;
        }
        $out = [];
        foreach ($groups as $cid => $widths) {
            $out[] = "$cid [" . implode(' ', $widths) . ']';
        }

        return '[' . implode(' ', $out) . ']';
    }

    /**
     * Builds the ToUnicode CMap (ISO 32000-1, 9.10.3).
     *
     * @param array<int, CidEntry> $table sorted by CID
     */
    private static function toUnicode(array $table): string
    {
        $blocks = '';
        foreach (array_chunk($table, self::BLOCK, true) as $block) {
            $blocks .= \count($block) . " beginbfchar\n";
            foreach ($block as $cid => $entry) {
                $blocks .= \sprintf("<%04X> <%s>\n", $cid, strtoupper(bin2hex($entry->text)));
            }
            $blocks .= "endbfchar\n";
        }

        return <<<CMAP
            /CIDInit /ProcSet findresource begin
            12 dict begin
            begincmap
            /CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def
            /CMapName /Adobe-Identity-UCS def
            /CMapType 2 def
            1 begincodespacerange
            <0000> <FFFF>
            endcodespacerange
            {$blocks}endcmap
            CMapName currentdict /CMap defineresource pop
            end
            end

            CMAP;
    }
}
