<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests\Support;

use Jukto\Dompdf\Font\Bytes;

/** Fonts that somebody made to do harm. */
final class CraftedFont
{
    /** @param array<string, string|null> $changes tables to replace, add, or leave out (`null`) */
    public static function with(string $font, array $changes): string
    {
        $tables = [];
        $bytes = new Bytes($font);
        for ($record = 12; $record < 12 + $bytes->u16(4) * 16; $record += 16) {
            $tables[substr($font, $record, 4)] = $bytes->slice($bytes->u32($record + 8), $bytes->u32($record + 12));
        }
        $tables = array_filter($changes + $tables, is_string(...));
        ksort($tables, SORT_STRING);
        $at = 12 + \count($tables) * 16;
        $directory = substr($font, 0, 4) . pack('n', \count($tables)) . substr($font, 6, 6);
        $body = '';
        foreach ($tables as $tag => $table) {
            $directory .= $tag . pack('N3', 0, $at + \strlen($body), \strlen($table));
            $body .= str_pad($table, (\strlen($table) + 3) & ~3, "\0");
        }

        return $directory . $body;
    }

    /** A font that turns one glyph into 128, and each of them again, three times over. */
    public static function multiplying(string $font, int $glyph): string
    {
        $rounds = [0, 1, 2];
        $lookup = pack('n*', 2, 0, 1, 8, 1, 8, 1, 14, 1, 1, $glyph, 128, ...array_fill(0, 128, $glyph));
        $lookups = pack('n*', 3, ...array_map(static fn (int $i): int => 8 + $i * \strlen($lookup), $rounds));
        $scripts = pack('n', 1) . 'DFLT' . pack('n*', 8, 4, 0, 0, 0xFFFF, 1, 0);
        $features = pack('n', 1) . 'ccmp' . pack('n*', 8, 0, 3, ...$rounds);
        $header = pack('n*', 1, 0, 10, 10 + \strlen($scripts), 10 + \strlen($scripts . $features));

        return self::with($font, [
            'GSUB' => $header . $scripts . $features . $lookups . str_repeat($lookup, 3),
            'GPOS' => null,
            'GDEF' => null,
            'kern' => null,
        ]);
    }

    /** A font whose `cmap` has a group of its own for each of `$count` characters. */
    public static function manyGroups(string $font, int $count): string
    {
        $groups = '';
        for ($i = 0; $i < $count; $i++) {
            $groups .= pack('N3', 0x20 + $i, 0x20 + $i, 1 + $i % 100);
        }

        return self::with($font, [
            'cmap' => pack('n2n2N', 0, 1, 3, 10, 12) . pack('n2N3', 12, 0, 16 + \strlen($groups), 0, $count) . $groups,
        ]);
    }
}
