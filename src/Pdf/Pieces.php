<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

use Jukto\Dompdf\Shaper\GlyphRun;
use Jukto\Dompdf\Text\Characters;
use Jukto\Dompdf\Text\Utf16;

/**
 * Cuts a run into the pieces that get a character ID each. A port of
 * `pieces.ts` in @jukto/core.
 *
 * Left to right, a piece is a syllable: every reader then sees one glyph with
 * the right text and width, whatever HarfBuzz used to build it. Right to left,
 * a piece is a letter with its marks. Readers reverse such lines character by
 * character, so its characters are listed in visual order.
 *
 * @internal
 */
final class Pieces
{
    /** What surplus glyphs copy as when they cannot be joined to a neighbour: U+200B. */
    private const NOTHING = "\x20\x0B";

    /** @var array<int, int|float> where each glyph starts */
    private array $pens = [];

    private function __construct(private readonly GlyphRun $run, private readonly FontUsage $usage)
    {
        $pen = 0;
        foreach ($run->glyphs as $glyph) {
            $this->pens[] = $pen;
            $pen += $glyph->advance;
        }
    }

    /**
     * @param string $text of the whole line, in UTF-16BE
     *
     * @return list<Piece>
     */
    public static function of(GlyphRun $run, string $text, FontUsage $usage): array
    {
        $pieces = new self($run, $usage);

        return $run->rtl ? $pieces->rightToLeft($text) : $pieces->leftToRight($text);
    }

    private function single(int $i, string $copied): Piece
    {
        $glyph = $this->run->glyphs[$i];

        return new Piece($copied, $this->pens[$i] + $glyph->x, $glyph->y, [new GlyphPart($glyph->id, 0, 0)]);
    }

    private function joined(int $first, int $last, string $copied): ?Piece
    {
        if ($first === $last) {
            return $this->single($first, $copied);
        }
        if (!$this->usage->canCompose()) {
            return null;
        }
        $origin = $this->pens[$first];
        $parts = [];
        $i = $first;
        do {
            $glyph = $this->run->glyphs[$i];
            $parts[] = new GlyphPart($glyph->id, Number::round($this->pens[$i] - $origin + $glyph->x), $glyph->y);
        } while (++$i <= $last);

        return new Piece($copied, $origin, 0, $parts);
    }

    /** @return list<Piece> */
    private function leftToRight(string $text): array
    {
        $run = $this->run;
        $groups = [];
        foreach (TextMap::clusters($run->glyphs, $run->start, $run->end, false) as [$first, $last, $from, $to]) {
            $previous = \count($groups) - 1;
            if ($previous >= 0 && self::startsWithMark(Utf16::slice($text, $from, $to))) {
                $groups[$previous] = [$groups[$previous][0], $last, $groups[$previous][2], $to];
            } else {
                $groups[] = [$first, $last, $from, $to];
            }
        }
        $out = [];
        foreach ($groups as [$first, $last, $from, $to]) {
            $piece = $this->joined($first, $last, Utf16::slice($text, $from, $to));
            if ($piece !== null) {
                $out[] = $piece;
                continue;
            }
            $glyphs = \array_slice($run->glyphs, $first, $last - $first + 1);
            foreach (TextMap::glyphTexts($glyphs, $text, $from, $to, false) as $k => $copied) {
                $out[] = $this->single($first + $k, $copied === '' ? self::NOTHING : $copied);
            }
        }

        return $out;
    }

    /** @return list<Piece> */
    private function rightToLeft(string $text): array
    {
        $run = $this->run;
        // Readers reverse the characters of a ligature along with everything else.
        $texts = array_map(
            Utf16::reverse(...),
            TextMap::glyphTexts($run->glyphs, $text, $run->start, $run->end, true),
        );
        $out = [];
        $count = \count($run->glyphs);
        for ($i = 0; $i < $count; $i++) {
            // Marks and surplus glyphs sit to the left of their letter.
            $last = $i;
            while ($last < $count - 1 && self::hasOnlyMarks($texts[$last])) {
                $last++;
            }
            $piece = $this->joined($i, $last, implode('', \array_slice($texts, $i, $last - $i + 1)));
            if ($piece !== null) {
                $i = $last;
            }
            $out[] = $piece ?? $this->single($i, $texts[$i] === '' ? self::NOTHING : $texts[$i]);
        }

        return self::basesFirst($out);
    }

    /**
     * Draws right-to-left letters that could not be joined before their marks.
     * HarfBuzz puts marks first, which makes the position step back, and
     * readers that go by position would see two words there. The characters
     * stay in place.
     *
     * @param list<Piece> $pieces
     *
     * @return list<Piece>
     */
    private static function basesFirst(array $pieces): array
    {
        $order = [];
        $marks = [];
        foreach ($pieces as $piece) {
            if ($piece->text !== '' && self::hasOnlyMarks($piece->text)) {
                $marks[] = $piece;
            } else {
                array_push($order, $piece, ...$marks);
                $marks = [];
            }
        }
        array_push($order, ...$marks);

        return array_map(
            static fn (Piece $piece, Piece $place): Piece => $piece === $place ? $piece : $piece->copiedAs($place->text),
            $order,
            $pieces,
        );
    }

    /** Whether a mark comes first, not counting joiners. */
    private static function startsWithMark(string $text): bool
    {
        foreach (Utf16::codePoints($text) as $codePoint) {
            if (!Characters::isFormat($codePoint)) {
                return Characters::isMark($codePoint);
            }
        }

        return false;
    }

    private static function hasOnlyMarks(string $text): bool
    {
        foreach (Utf16::codePoints($text) as $codePoint) {
            if (!Characters::isNonspacing($codePoint)) {
                return false;
            }
        }

        return true;
    }
}
