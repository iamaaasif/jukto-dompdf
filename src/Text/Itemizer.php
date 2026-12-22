<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Text;

use Jukto\Dompdf\Font\Font;

/**
 * Splits a line into runs that can each be shaped with a single font, script
 * and direction. A port of `itemize.ts` in @jukto/core.
 *
 * @internal
 */
final class Itemizer
{
    /**
     * @param array<int, int> $codePoints by offset
     *
     * @return array<int, string> the script by offset, with shared characters resolved from their neighbours
     */
    private static function scripts(array $codePoints): array
    {
        $data = Script::get();
        $out = [];
        $current = Script::COMMON;
        /** @var list<int> $pending */
        $pending = [];
        foreach ($codePoints as $offset => $codePoint) {
            $script = $data->of($codePoint);
            if ($script === Script::COMMON) {
                $allowed = $current === Script::COMMON ? null : $data->extensions($codePoint);
                // A danda after a Latin word still belongs to an Indic script.
                $script = $allowed !== null && !\in_array($current, $allowed, true) ? $allowed[0] : $current;
                if ($current === Script::COMMON) {
                    $pending[] = $offset;
                }
            } else {
                // Leading shared characters take the first real script.
                foreach ($pending as $earlier) {
                    $out[$earlier] = $script;
                }
                $pending = [];
                $current = $script;
            }
            $out[$offset] = $script;
        }

        return $out;
    }

    /**
     * The font for one user-perceived character.
     *
     * @param list<int>            $visible the characters that draw something
     * @param non-empty-list<Font> $fonts   in order of preference
     */
    private static function font(array $visible, array $fonts, ?Font $previous): Font
    {
        // Invisible characters and spaces do not justify a font switch.
        if ($previous !== null) {
            $isSpace = \count($visible) === 1 && Characters::isSeparator($visible[0]);
            if ($visible === [] || ($isSpace && $previous->shows($visible[0]))) {
                return $previous;
            }
        }
        foreach ($fonts as $font) {
            if (self::showsAll($font, $visible)) {
                return $font;
            }
        }
        foreach ($fonts as $font) {
            if ($font->shows($visible[0])) {
                return $font;
            }
        }

        return $fonts[0];
    }

    /**
     * Whether a font has all of the characters. HarfBuzz joins a letter and
     * its accent, or takes them apart, as the font needs.
     *
     * @param list<int> $visible
     */
    private static function showsAll(Font $font, array $visible): bool
    {
        $all = static function (array $codePoints) use ($font): bool {
            foreach ($codePoints as $codePoint) {
                if (!$font->shows($codePoint)) {
                    return false;
                }
            }

            return true;
        };
        if ($all($visible)) {
            return true;
        }
        if (!class_exists(\Normalizer::class)) {
            return false;
        }
        $text = implode('', array_map(static fn (int $codePoint): string => mb_chr($codePoint, 'UTF-8'), $visible));
        foreach ([\Normalizer::FORM_C, \Normalizer::FORM_D] as $form) {
            $other = \Normalizer::normalize($text, $form);
            if (\is_string($other) && $all(array_map(mb_ord(...), mb_str_split($other, 1, 'UTF-8')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string               $text  UTF-16BE
     * @param non-empty-list<Font> $fonts in order of preference
     *
     * @return array{list<TextRun>, list<int>} the runs from left to right, and the characters no font has
     */
    public static function runs(string $text, array $fonts): array
    {
        $codePoints = Utf16::codePoints($text);
        $offsets = array_keys($codePoints);
        $levels = [];
        if (Bidi::hasRightToLeft(Utf16::toUtf8($text))) {
            [$list] = Bidi::levels(array_values($codePoints));
            $levels = array_combine($offsets, $list);
        }
        $scripts = self::scripts($codePoints);
        $clusters = Script::get()->clusters($codePoints);
        $length = Utf16::length($text);

        /** @var list<TextRun> $runs */
        $runs = [];
        $missing = [];
        $font = null;
        foreach ($clusters as $i => $start) {
            $end = $clusters[$i + 1] ?? $length;
            $visible = [];
            for ($at = $start; $at < $end; $at++) {
                if (isset($codePoints[$at]) && !Script::isInvisible($codePoints[$at])) {
                    $visible[] = $codePoints[$at];
                }
            }
            $font = self::font($visible, $fonts, $font);
            if (!self::showsAll($font, $visible)) {
                foreach ($visible as $codePoint) {
                    if (!$font->shows($codePoint)) {
                        $missing[$codePoint] = $codePoint;
                    }
                }
            }
            $level = $levels[$start] ?? 0;
            $script = $scripts[$start];
            $last = $runs[\count($runs) - 1] ?? null;
            if ($last !== null && $last->font === $font && $last->script === $script && $last->level === $level) {
                $last->end = $end;
            } else {
                $runs[] = new TextRun($start, $end, $font, $script, $level);
            }
        }

        return [self::reorder($runs), array_values($missing)];
    }

    /**
     * Rule L2 of the bidirectional algorithm, applied to whole runs.
     *
     * @param list<TextRun> $runs
     *
     * @return list<TextRun>
     */
    private static function reorder(array $runs): array
    {
        $highest = 0;
        $lowestOdd = PHP_INT_MAX;
        foreach ($runs as $run) {
            $highest = max($highest, $run->level);
            if (($run->level & 1) === 1) {
                $lowestOdd = min($lowestOdd, $run->level);
            }
        }
        $count = \count($runs);
        for ($level = $highest; $level >= $lowestOdd; $level--) {
            for ($i = 0; $i < $count; $i++) {
                if ($runs[$i]->level < $level) {
                    continue;
                }
                $end = $i;
                while ($end < $count && $runs[$end]->level >= $level) {
                    $end++;
                }
                array_splice($runs, $i, $end - $i, array_reverse(\array_slice($runs, $i, $end - $i)));
                $i = $end;
            }
        }

        return $runs;
    }
}
