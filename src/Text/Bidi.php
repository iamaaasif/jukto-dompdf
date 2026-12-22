<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Text;

/**
 * Embedding levels by the Unicode Bidirectional Algorithm (UAX #9), for text
 * without paragraph separators.
 *
 * @internal
 */
final class Bidi
{
    private const MAX_DEPTH = 125;
    private const MAX_BRACKETS = 63;
    private const ISOLATES = ['LRI' => true, 'RLI' => true, 'FSI' => true];
    /** Rule X9: these take no part in the rules after it. */
    private const REMOVED = ['LRE' => true, 'RLE' => true, 'LRO' => true, 'RLO' => true, 'PDF' => true, 'BN' => true];
    private const NEUTRAL = [
        'B' => true, 'S' => true, 'WS' => true, 'ON' => true,
        'LRI' => true, 'RLI' => true, 'FSI' => true, 'PDI' => true,
    ];

    private static ?RangeTable $classes = null;
    /** @var list<string> */
    private static array $classNames = [];
    /** @var array<int, array{int, string}>|null */
    private static ?array $brackets = null;

    /** Whether the text needs the algorithm at all. */
    public static function hasRightToLeft(string $utf8): bool
    {
        return preg_match(
            '/[\x{0590}-\x{08FF}\x{200F}\x{202B}\x{202E}\x{2067}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}'
            . '\x{10800}-\x{10FFF}\x{1E800}-\x{1EFFF}]/u',
            $utf8,
        ) === 1;
    }

    private static function classOf(int $codePoint): string
    {
        if (self::$classes === null) {
            self::$classes = new RangeTable(UnicodeData::BIDI_RANGES);
            self::$classNames = explode(' ', UnicodeData::BIDI_CLASSES);
        }
        $i = self::$classes->get($codePoint);

        return $i < 0 ? 'L' : self::$classNames[$i];
    }

    /**
     * The bracket a code point pairs with, in canonical form, and whether it
     * opens or closes.
     *
     * @return array{int, string}|null
     */
    private static function bracket(int $codePoint): ?array
    {
        if (self::$brackets === null) {
            self::$brackets = [];
            foreach (explode(';', UnicodeData::BIDI_BRACKETS) as $row) {
                [$from, $to, $type] = explode(',', $row);
                $own = (int) base_convert($from, 36, 10);
                $pair = (int) base_convert($to, 36, 10);
                // An opening bracket is known by its closing partner.
                self::$brackets[$own] = [self::canonical($type === 'o' ? $pair : $own), $type];
            }
        }

        return self::$brackets[$codePoint] ?? null;
    }

    /** U+2329 and U+232A are canonically equivalent to U+3008 and U+3009. */
    private static function canonical(int $codePoint): int
    {
        return match ($codePoint) {
            0x2329 => 0x3008,
            0x232A => 0x3009,
            default => $codePoint,
        };
    }

    /**
     * @param list<int> $codePoints
     * @param string    $direction  `auto`, `ltr` or `rtl`
     *
     * @return array{list<int>, int} the level of every code point, and the paragraph's own
     */
    public static function levels(array $codePoints, string $direction = 'auto'): array
    {
        $count = \count($codePoints);
        $original = array_map(self::classOf(...), $codePoints);
        $matching = self::matchIsolates($original);
        $base = match ($direction) {
            'ltr' => 0,
            'rtl' => 1,
            default => self::firstStrong($original, $matching, 0, $count) === 1 ? 1 : 0,
        };

        [$explicit, $types] = self::explicit($original, $matching, $base);
        $levels = $explicit;
        foreach (self::isolatingRuns($original, $explicit, $matching) as $run) {
            foreach (self::resolveRun($run, $codePoints, $original, $types, $explicit, $matching, $base) as $i => $level) {
                $levels[$i] = $level;
            }
        }

        // Rule L1, and removed characters follow their neighbour.
        $reset = true;
        for ($i = $count - 1; $i >= 0; $i--) {
            $type = $original[$i];
            if ($type === 'B' || $type === 'S') {
                $levels[$i] = $base;
                $reset = true;
            } elseif ($type === 'WS' || isset(self::ISOLATES[$type]) || $type === 'PDI') {
                if ($reset) {
                    $levels[$i] = $base;
                }
            } elseif (!isset(self::REMOVED[$type])) {
                $reset = false;
            }
        }
        foreach ($original as $i => $type) {
            if (isset(self::REMOVED[$type])) {
                $levels[$i] = $i > 0 ? $levels[$i - 1] : $base;
            }
        }

        return [array_values($levels), $base];
    }

    /**
     * Rule BD9: the PDI of every isolate initiator and the other way round.
     *
     * @param list<string> $types
     *
     * @return array<int, int>
     */
    private static function matchIsolates(array $types): array
    {
        $matching = [];
        $open = [];
        foreach ($types as $i => $type) {
            if (isset(self::ISOLATES[$type])) {
                $open[] = $i;
            } elseif ($type === 'PDI' && $open !== []) {
                $start = array_pop($open);
                $matching[$start] = $i;
                $matching[$i] = $start;
            }
        }

        return $matching;
    }

    /**
     * Rules P2 and P3: 1 for right to left, 0 for left to right, -1 without a
     * strong character.
     *
     * @param list<string>    $types
     * @param array<int, int> $matching
     */
    private static function firstStrong(array $types, array $matching, int $from, int $to): int
    {
        for ($i = $from; $i < $to; $i++) {
            $type = $types[$i];
            if ($type === 'L') {
                return 0;
            }
            if ($type === 'R' || $type === 'AL') {
                return 1;
            }
            if (isset(self::ISOLATES[$type])) {
                $i = $matching[$i] ?? $to;
            }
        }

        return -1;
    }

    /**
     * Rules X1 to X8.
     *
     * @param list<string>    $original
     * @param array<int, int> $matching
     *
     * @return array{list<int>, list<string>} levels and types
     */
    private static function explicit(array $original, array $matching, int $base): array
    {
        $levels = [];
        $types = $original;
        /** @var non-empty-list<array{int, ?string, bool}> $stack level, override, isolate */
        $stack = [[$base, null, false]];
        $overflowIsolates = 0;
        $overflowEmbeddings = 0;
        $validIsolates = 0;
        $count = \count($original);

        foreach ($original as $i => $type) {
            [$level, $override] = $stack[\count($stack) - 1];
            switch ($type) {
                case 'RLE':
                case 'LRE':
                case 'RLO':
                case 'LRO':
                    $levels[$i] = $level;
                    $next = $type[0] === 'R' ? ($level + 1) | 1 : ($level + 2) & ~1;
                    if ($next <= self::MAX_DEPTH && $overflowIsolates === 0 && $overflowEmbeddings === 0) {
                        $stack[] = [$next, $type === 'RLO' ? 'R' : ($type === 'LRO' ? 'L' : null), false];
                    } elseif ($overflowIsolates === 0) {
                        $overflowEmbeddings++;
                    }
                    break;

                case 'RLI':
                case 'LRI':
                case 'FSI':
                    $levels[$i] = $level;
                    $types[$i] = $override ?? $type;
                    $rtl = $type === 'RLI'
                        || ($type === 'FSI' && self::firstStrong($original, $matching, $i + 1, $matching[$i] ?? $count) === 1);
                    $next = $rtl ? ($level + 1) | 1 : ($level + 2) & ~1;
                    if ($next <= self::MAX_DEPTH && $overflowIsolates === 0 && $overflowEmbeddings === 0) {
                        $validIsolates++;
                        $stack[] = [$next, null, true];
                    } else {
                        $overflowIsolates++;
                    }
                    break;

                case 'PDI':
                    if ($overflowIsolates > 0) {
                        $overflowIsolates--;
                    } elseif ($validIsolates > 0) {
                        $overflowEmbeddings = 0;
                        while (!$stack[\count($stack) - 1][2]) {
                            array_pop($stack);
                        }
                        array_pop($stack);
                        $validIsolates--;
                    }
                    [$level, $override] = $stack[\count($stack) - 1];
                    $levels[$i] = $level;
                    $types[$i] = $override ?? $type;
                    break;

                case 'PDF':
                    $levels[$i] = $level;
                    if ($overflowIsolates === 0) {
                        if ($overflowEmbeddings > 0) {
                            $overflowEmbeddings--;
                        } elseif (!$stack[\count($stack) - 1][2] && \count($stack) >= 2) {
                            array_pop($stack);
                        }
                    }
                    break;

                case 'BN':
                    $levels[$i] = $level;
                    break;

                default:
                    $levels[$i] = $level;
                    $types[$i] = $override ?? $type;
            }
        }

        return [array_values($levels), array_values($types)];
    }

    /**
     * Rule X10: level runs, joined across isolates.
     *
     * @param list<string>    $original
     * @param list<int>       $levels
     * @param array<int, int> $matching
     *
     * @return list<non-empty-list<int>> offsets of the characters in each sequence
     */
    private static function isolatingRuns(array $original, array $levels, array $matching): array
    {
        $runs = [];
        $runOf = [];
        $previous = -1;
        foreach ($original as $i => $type) {
            if (isset(self::REMOVED[$type])) {
                continue;
            }
            if ($previous < 0 || $levels[$i] !== $levels[$previous]) {
                $runs[] = [];
            }
            $runs[\count($runs) - 1][] = $i;
            $runOf[$i] = \count($runs) - 1;
            $previous = $i;
        }

        $out = [];
        foreach ($runs as $run) {
            \assert($run !== []);
            if ($original[$run[0]] === 'PDI' && isset($matching[$run[0]])) {
                continue;
            }
            $sequence = $run;
            while (true) {
                $last = $sequence[\count($sequence) - 1];
                if (!isset(self::ISOLATES[$original[$last]]) || !isset($matching[$last])) {
                    break;
                }
                array_push($sequence, ...$runs[$runOf[$matching[$last]]]);
            }
            $out[] = $sequence;
        }

        return $out;
    }

    /**
     * Rules W1 to W7, N0 to N2, I1 and I2 for one isolating run sequence.
     *
     * @param non-empty-list<int> $run
     * @param list<int>           $codePoints
     * @param list<string>        $original
     * @param list<string>        $types      after the explicit rules
     * @param list<int>           $levels     after the explicit rules
     * @param array<int, int>     $matching
     *
     * @return array<int, int> the final level by offset
     */
    private static function resolveRun(
        array $run,
        array $codePoints,
        array $original,
        array $types,
        array $levels,
        array $matching,
        int $base,
    ): array {
        $level = $levels[$run[0]];
        $count = \count($run);
        $first = $run[0];
        $last = $run[$count - 1];

        $before = $base;
        for ($i = $first - 1; $i >= 0; $i--) {
            if (!isset(self::REMOVED[$original[$i]])) {
                $before = $levels[$i];
                break;
            }
        }
        $after = $base;
        if (!isset(self::ISOLATES[$original[$last]]) || isset($matching[$last])) {
            for ($i = $last + 1, $n = \count($codePoints); $i < $n; $i++) {
                if (!isset(self::REMOVED[$original[$i]])) {
                    $after = $levels[$i];
                    break;
                }
            }
        }
        $sos = (max($level, $before) & 1) === 1 ? 'R' : 'L';
        $eos = (max($level, $after) & 1) === 1 ? 'R' : 'L';
        $t = array_map(static fn (int $i): string => $types[$i], $run);

        // W1 to W3.
        $previous = $sos;
        $strong = $sos;
        foreach ($t as $k => $type) {
            if ($type === 'NSM') {
                $type = isset(self::ISOLATES[$previous]) || $previous === 'PDI' ? 'ON' : $previous;
            }
            $previous = $type;
            if ($type === 'L' || $type === 'R' || $type === 'AL') {
                $strong = $type;
            } elseif ($type === 'EN' && $strong === 'AL') {
                $type = 'AN';
            }
            $t[$k] = $type;
        }
        foreach ($t as $k => $type) {
            if ($type === 'AL') {
                $t[$k] = 'R';
            }
        }
        // W4.
        for ($k = 1; $k < $count - 1; $k++) {
            if ($t[$k] === 'ES' && $t[$k - 1] === 'EN' && $t[$k + 1] === 'EN') {
                $t[$k] = 'EN';
            } elseif ($t[$k] === 'CS' && $t[$k - 1] === $t[$k + 1] && ($t[$k - 1] === 'EN' || $t[$k - 1] === 'AN')) {
                $t[$k] = $t[$k - 1];
            }
        }
        // W5 and W6.
        for ($k = 0; $k < $count; $k++) {
            if ($t[$k] === 'ET') {
                $end = $k;
                while ($end < $count && $t[$end] === 'ET') {
                    $end++;
                }
                $number = ($k > 0 && $t[$k - 1] === 'EN') || ($end < $count && $t[$end] === 'EN');
                for (; $k < $end; $k++) {
                    $t[$k] = $number ? 'EN' : 'ON';
                }
                $k--;
            } elseif ($t[$k] === 'ES' || $t[$k] === 'CS') {
                $t[$k] = 'ON';
            }
        }
        // W7.
        $strong = $sos;
        foreach ($t as $k => $type) {
            if ($type === 'L' || $type === 'R') {
                $strong = $type;
            } elseif ($type === 'EN' && $strong === 'L') {
                $t[$k] = 'L';
            }
        }

        $embedding = ($level & 1) === 1 ? 'R' : 'L';
        self::resolveBrackets($run, $codePoints, $original, $t, $sos, $embedding);

        // N1 and N2.
        for ($k = 0; $k < $count; $k++) {
            if (!isset(self::NEUTRAL[$t[$k]])) {
                continue;
            }
            $end = $k;
            while ($end < $count && isset(self::NEUTRAL[$t[$end]])) {
                $end++;
            }
            $left = $k === 0 ? $sos : ($t[$k - 1] === 'L' ? 'L' : 'R');
            $right = $end === $count ? $eos : ($t[$end] === 'L' ? 'L' : 'R');
            for (; $k < $end; $k++) {
                $t[$k] = $left === $right ? $left : $embedding;
            }
            $k--;
        }

        // I1 and I2.
        $resolved = [];
        foreach ($run as $k => $i) {
            if (($level & 1) === 0) {
                $resolved[$i] = $level + ($t[$k] === 'R' ? 1 : ($t[$k] === 'L' ? 0 : 2));
            } else {
                $resolved[$i] = $level + ($t[$k] === 'R' ? 0 : 1);
            }
        }

        return $resolved;
    }

    /**
     * Rule N0: paired brackets take the direction of what they enclose.
     *
     * @param list<int>          $run
     * @param list<int>          $codePoints
     * @param list<string>       $original
     * @param array<int, string> $t          by position in the run
     */
    private static function resolveBrackets(
        array $run,
        array $codePoints,
        array $original,
        array &$t,
        string $sos,
        string $embedding,
    ): void {
        $pairs = [];
        $open = [];
        foreach ($run as $k => $i) {
            $bracket = $t[$k] === 'ON' ? self::bracket($codePoints[$i]) : null;
            if ($bracket === null) {
                continue;
            }
            if ($bracket[1] === 'o') {
                if (\count($open) === self::MAX_BRACKETS) {
                    break;
                }
                $open[] = [$bracket[0], $k];
                continue;
            }
            for ($depth = \count($open) - 1; $depth >= 0; $depth--) {
                if ($open[$depth][0] === $bracket[0]) {
                    $pairs[] = [$open[$depth][1], $k];
                    array_splice($open, $depth);
                    break;
                }
            }
        }
        sort($pairs);

        $directionOf = static fn (string $type): ?string => match ($type) {
            'L' => 'L',
            'R', 'EN', 'AN' => 'R',
            default => null,
        };
        $opposite = $embedding === 'L' ? 'R' : 'L';
        foreach ($pairs as [$from, $to]) {
            $found = null;
            for ($k = $from + 1; $k < $to; $k++) {
                $direction = $directionOf($t[$k]);
                if ($direction === $embedding) {
                    $found = $embedding;
                    break;
                }
                $found = $direction ?? $found;
            }
            if ($found === null) {
                continue;
            }
            if ($found === $opposite) {
                $context = $sos;
                for ($k = $from - 1; $k >= 0; $k--) {
                    $direction = $directionOf($t[$k]);
                    if ($direction !== null) {
                        $context = $direction;
                        break;
                    }
                }
                $found = $context === $opposite ? $opposite : $embedding;
            }
            foreach ([$from, $to] as $k) {
                $t[$k] = $found;
                // Marks on a bracket follow it.
                for ($n = $k + 1; $n < \count($run) && $original[$run[$n]] === 'NSM'; $n++) {
                    $t[$n] = $found;
                }
            }
        }
    }
}
