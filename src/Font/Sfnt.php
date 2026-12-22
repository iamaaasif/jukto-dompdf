<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Font;

/**
 * Tables of TrueType and OpenType files. A port of `sfnt.ts` in @jukto/core.
 *
 * @internal
 */
final class Sfnt
{
    /**
     * Where the tables of one face are.
     *
     * @return array<string, array{int, int}> offset and length by tag
     */
    public static function tables(Bytes $font, int $index = 0): array
    {
        $directory = $font->slice(0, 4) === 'ttcf' ? $font->u32(12 + $index * 4) : 0;
        $tables = [];
        $count = $font->u16($directory + 4);
        for ($i = 0; $i < $count; $i++) {
            $record = $directory + 12 + $i * 16;
            $tables[$font->slice($record, 4)] ??= [$font->u32($record + 8), $font->u32($record + 12)];
        }

        return $tables;
    }

    /** Copies one face of a `.ttc` into a file of its own; other files pass through. */
    public static function extractFace(string $data, int $index): string
    {
        if (!str_starts_with($data, 'ttcf')) {
            return $data;
        }
        $font = new Bytes($data);
        $directory = $font->u32(12 + $index * 4);
        $count = $font->u16($directory + 4);
        $headerSize = 12 + $count * 16;
        $header = $font->slice($directory, $headerSize);
        $body = '';
        for ($i = 0; $i < $count; $i++) {
            $record = 12 + $i * 16;
            $table = $font->slice($font->u32($directory + $record + 8), $font->u32($directory + $record + 12));
            $header = substr_replace($header, pack('N', $headerSize + \strlen($body)), $record + 8, 4);
            $body .= self::pad($table);
        }

        return $header . $body;
    }

    /** Fills a table up to a multiple of four bytes. */
    public static function pad(string $table): string
    {
        return $table . str_repeat("\0", -\strlen($table) & 3);
    }

    public static function checksum(string $data): int
    {
        $sum = 0;
        // In parts, because unpacking takes many times the memory of the data.
        foreach (str_split(self::pad($data), 0x10000) as $part) {
            /** @var array<int, int> $words */
            $words = unpack('N*', $part);
            $sum = ($sum + array_sum($words)) & 0xFFFFFFFF;
        }

        return (int) $sum;
    }

    /**
     * Writes a font file from its tables.
     *
     * @param non-empty-array<string, string> $tables
     */
    public static function build(int $version, array $tables): string
    {
        ksort($tables, SORT_STRING);
        $count = \count($tables);
        $log = (int) floor(log($count, 2));
        $header = pack('Nnnnn', $version, $count, 16 << $log, $log, $count * 16 - (16 << $log));
        $at = 12 + $count * 16;
        $body = '';
        $head = 0;
        foreach ($tables as $tag => $table) {
            if ($tag === 'head') {
                $head = $at;
            }
            $header .= $tag . pack('NNN', self::checksum($table), $at, \strlen($table));
            $padded = self::pad($table);
            $body .= $padded;
            $at += \strlen($padded);
        }
        $file = $header . $body;

        return substr_replace($file, pack('N', (0xB1B0AFBA - self::checksum($file)) & 0xFFFFFFFF), $head + 8, 4);
    }
}
