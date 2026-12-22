<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Pdf;

use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Shaper\ShapedText;
use Jukto\Dompdf\Text\Characters;
use Jukto\Dompdf\Text\Utf16;

/**
 * Writes one line: a marked-content span with the logical text, and `TJ`
 * operators with every glyph where HarfBuzz put it. See ISO 32000-1, 9.4 (text
 * operators) and 14.9.4 (ActualText).
 *
 * Readers guess spaces from gaps and backward steps between glyphs. So each
 * piece is as wide as the distance to the next one, and only spaces leave a gap.
 *
 * This is a port of `writeLine` in `packages/core/src/pdf/operators.ts`. Both
 * must produce the same bytes; the corpus checks that.
 *
 * @internal
 */
final class LineWriter
{
    /** Moves this small (1/1000 em) are rounding noise, not kerning. */
    private const NOISE = 1;
    /** A CFF width may differ this much from the shaped one before it costs a new resource. */
    private const CFF_TOLERANCE = 100;

    private string $body = '';
    private string $array = '';
    private string $hex = '';

    /**
     * @param \Closure(Font): FontUsage   $usageOf
     * @param \Closure(Font, int): string $keyOf   the resource name of a font and resource number
     */
    public static function write(
        ShapedText $line,
        float $x,
        float $y,
        float $size,
        \Closure $usageOf,
        \Closure $keyOf,
    ): string {
        return (new self())->line($line, $x, $y, $size, $usageOf, $keyOf);
    }

    private function closeString(): void
    {
        if ($this->hex !== '') {
            $this->array .= ($this->array === '' ? '' : ' ') . "<$this->hex>";
        }
        $this->hex = '';
    }

    private function closeArray(): void
    {
        $this->closeString();
        if ($this->array !== '') {
            $this->body .= "[$this->array] TJ\n";
        }
        $this->array = '';
    }

    /**
     * @param \Closure(Font): FontUsage   $usageOf
     * @param \Closure(Font, int): string $keyOf
     */
    private function line(
        ShapedText $line,
        float $x,
        float $y,
        float $size,
        \Closure $usageOf,
        \Closure $keyOf,
    ): string {
        $points = Number::format($size);
        $resourceKey = '';
        $rise = '0';
        $rtl = false;
        // Positions along the line in 1/1000 em: where the next run starts by
        // HarfBuzz's count, and where the PDF text position is.
        $pen = 0;
        $current = 0;

        foreach ($line->runs as $run) {
            $rtl = $rtl || $run->rtl;
            $font = $run->font;
            $em = $font->unitsPerEm;
            $milli = 1000 / $em;
            $usage = $usageOf($font);
            $pieces = Pieces::of($run, $line->text, $usage);
            $targets = [];
            foreach ($pieces as $piece) {
                $targets[] = $pen + $piece->x * $milli;
            }
            $advance = 0;
            foreach ($run->glyphs as $glyph) {
                $advance += $glyph->advance;
            }
            $pen += $advance * $milli;

            foreach ($pieces as $i => $piece) {
                $target = $targets[$i];
                $own = Number::round($font->advance($piece->parts[0]->id) * 1000 / $em);
                // Never 0: pdf.js does not see such a glyph and adds a space after it.
                $reach = max(1, Number::round(($targets[$i + 1] ?? $pen) - $target));
                [$resource, $cid] = $usage->code($piece->parts, $piece->text, self::width($font, $piece, $own, $reach), $own);
                $key = $keyOf($font, $resource);
                if ($key !== $resourceKey) {
                    $this->closeArray();
                    $this->body .= $resourceKey === ''
                        ? "/$key $points Tf 0 Tc 0 Tw 100 Tz 0 Ts\n1 0 0 1 "
                            . Number::format($x) . ' ' . Number::format($y) . " Tm\n"
                        : "/$key $points Tf\n";
                    $resourceKey = $key;
                }
                $pieceRise = Number::format($piece->y * $size / $em);
                if ($pieceRise !== $rise) {
                    $this->closeArray();
                    $this->body .= "$pieceRise Ts\n";
                    $rise = $pieceRise;
                }
                $move = Number::round($current - $target);
                if (abs($move) > self::NOISE) {
                    $this->closeString();
                    $this->array .= ($this->array === '' ? '' : ' ') . $move;
                    $current -= $move;
                }
                $this->hex .= \sprintf('%04X', $cid);
                $current += $usage->resources[$resource][$cid]->width;
            }
        }
        if ($resourceKey === '') {
            return '';
        }
        $this->closeArray();
        if ($rise !== '0') {
            $this->body .= "0 Ts\n";
        }
        $block = "BT\n{$this->body}ET\n";
        // Readers put right-to-left text in order themselves, going by position.
        // poppler and PDFium do that to ActualText too and end up reversing it.
        if ($rtl) {
            return $block;
        }

        return '/Span <</ActualText <FEFF' . strtoupper(bin2hex($line->text)) . ">>> BDC\n{$block}EMC\n";
    }

    /** The width a piece gets in `W`, in 1/1000 em, given its own one. */
    private static function width(Font $font, Piece $piece, int $own, int $reach): int
    {
        if (\count($piece->parts) > 1) {
            return $reach;
        }
        if (self::isBlank($piece->text)) {
            return $own;
        }

        // CFF fonts need a resource per width, so small differences become moves.
        return !$font->trueType && abs($reach - $own) <= self::CFF_TOLERANCE ? $own : $reach;
    }

    private static function isBlank(string $text): bool
    {
        foreach (Utf16::codePoints($text) as $codePoint) {
            if (!Characters::isSpace($codePoint)) {
                return false;
            }
        }

        return $text !== '';
    }
}
