<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

use Jukto\Dompdf\Font\Font;

/**
 * Hands out character IDs for one font in one document. A port of `cids.ts`
 * in @jukto/core.
 *
 * @internal
 */
final class FontUsage
{
    private const MAX_CID = 0xFFFF;
    private const MAX_GLYPHS = 0xFFFF;
    private const MISSING = "\xFF\xFD";

    /** @var list<array<int, CidEntry>> CID tables, one per Type0 font resource */
    public array $resources = [];
    /** @var array<int, true> every glyph drawn, for subsetting */
    public array $glyphs = [];
    /** @var list<Composite> */
    public array $composites = [];

    /** @var array<string, int> */
    private array $compositeIds = [];
    /** @var array<string, array{int, int}> resource and CID */
    private array $codes = [];
    private readonly bool $composable;
    /** How many composite glyphs the font can still take. */
    private int $room;

    public function __construct(private readonly Font $font)
    {
        // A licence that forbids subsetting asks for the file as it is.
        $this->composable = $font->trueType && $font->subsettable;
        $this->room = self::MAX_GLYPHS - $font->glyphCount;
    }

    /**
     * Whether these glyphs can be joined into one. `true` sets a place aside,
     * so the caller has to follow up with {@see code()}.
     */
    public function canCompose(): bool
    {
        if (!$this->composable || $this->room <= 0) {
            return false;
        }
        $this->room--;

        return true;
    }

    /**
     * @param non-empty-list<GlyphPart> $parts
     * @param string                    $text  UTF-16BE
     * @param int                       $width the advance to give the glyphs, in 1/1000 em
     * @param int                       $own   the advance a single glyph has in the font
     *
     * @return array{int, int} the resource and the CID in it
     */
    public function code(array $parts, string $text, int $width, int $own): array
    {
        $glyph = $parts[0]->id;
        // A CFF glyph can only be drawn under one CID per resource. Missing
        // characters all use glyph 0, so they share one text.
        if (!$this->font->trueType && $glyph === 0) {
            $text = self::MISSING;
        }
        $shape = '';
        foreach ($parts as $part) {
            $shape .= "$part->id,$part->x,$part->y;";
        }
        $shape .= $width;
        $key = "$shape|$text";
        if (isset($this->codes[$key])) {
            if (\count($parts) > 1) {
                $this->room++;
            }

            return $this->codes[$key];
        }
        foreach ($parts as $part) {
            $this->glyphs[$part->id] = true;
        }
        $composite = null;
        // The PDF must not state a width that the font file contradicts: PDF/A
        // forbids it and some readers only look at the font.
        if (\count($parts) > 1 || ($width !== $own && $this->canCompose())) {
            $composite = $this->compose($shape, $parts, $width);
        }
        $entry = new CidEntry($glyph, $composite, $text, $width);

        return $this->codes[$key] = $this->font->trueType ? $this->append($entry) : $this->place($entry);
    }

    /** @param non-empty-list<GlyphPart> $parts */
    private function compose(string $shape, array $parts, int $width): int
    {
        if (isset($this->compositeIds[$shape])) {
            $this->room++;

            return $this->compositeIds[$shape];
        }
        $this->composites[] = new Composite($parts, $width);

        return $this->compositeIds[$shape] = \count($this->composites) - 1;
    }

    /** @return array{int, int} */
    private function append(CidEntry $entry): array
    {
        $resource = \count($this->resources) - 1;
        if ($resource < 0 || \count($this->resources[$resource]) >= self::MAX_CID) {
            $this->resources[] = [];
            $resource++;
        }
        $cid = \count($this->resources[$resource]) + 1;
        $this->resources[$resource][$cid] = $entry;

        return [$resource, $cid];
    }

    /** @return array{int, int} */
    private function place(CidEntry $entry): array
    {
        $cid = $this->font->cids === null ? $entry->glyph : $this->font->cids[$entry->glyph] ?? 0;
        $resource = 0;
        while (isset($this->resources[$resource][$cid])) {
            $resource++;
        }
        if (!isset($this->resources[$resource])) {
            $this->resources[] = [];
        }
        $this->resources[$resource][$cid] = $entry;

        return [$resource, $cid];
    }
}
