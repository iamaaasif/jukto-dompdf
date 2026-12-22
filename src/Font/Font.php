<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Font;

use Jukto\Dompdf\Exception\DamagedFontException;
use Jukto\Dompdf\Exception\FontException;
use Jukto\Dompdf\Text\Characters;

/**
 * A font file: metrics, coverage and embedding rights.
 *
 * @internal
 */
final class Font
{
    public readonly int $unitsPerEm;
    public readonly int $glyphCount;
    /** Whether the outlines are TrueType; otherwise they are CFF. */
    public readonly bool $trueType;
    /** @var list<string> tags of the axes of a variable font */
    public readonly array $axes;
    public readonly int $ascent;
    public readonly int $descent;
    public readonly int $lineGap;
    public readonly int $capHeight;
    public readonly int $weight;
    public readonly float $italicAngle;
    public readonly bool $fixedPitch;
    public readonly int $underlinePosition;
    public readonly int $underlineThickness;
    /** @var array{int, int, int, int} */
    public readonly array $box;
    /** `false` when the licence asks for the whole file. */
    public readonly bool $subsettable;
    public readonly string $postScriptName;
    /** @var list<int>|null the CID of each glyph in a CID-keyed CFF font */
    public readonly ?array $cids;

    private readonly Bytes $bytes;
    /** @var array<string, array{int, int}> */
    private readonly array $tables;
    private readonly CharacterMap $map;
    private readonly int $metricCount;
    private readonly bool $longOffsets;
    private ?string $hash = null;
    /** @var array<int, bool> */
    private array $coverage = [];

    public function __construct(string $data, public readonly string $name, public readonly int $index = 0)
    {
        $this->bytes = new Bytes($data);
        self::checkContainer($this->bytes, $name, $index);
        try {
            $this->tables = Sfnt::tables($this->bytes, $index);
            $head = $this->need('head', 54);
            $hhea = $this->need('hhea', 36);
            $maxp = $this->need('maxp', 6);
            $this->need('hmtx', 1);
            $this->map = new CharacterMap($this->need('cmap', 4)->data);

            $this->unitsPerEm = $head->u16(18);
            $this->glyphCount = $maxp->u16(4);
            if ($this->unitsPerEm < 16 || $this->unitsPerEm > 16384) {
                throw self::invalid($name, 'the units per em are out of range');
            }
            if ($this->glyphCount === 0) {
                throw self::invalid($name, 'it has no glyphs');
            }
            $this->longOffsets = $head->i16(50) === 1;
            $this->box = [$head->i16(36), $head->i16(38), $head->i16(40), $head->i16(42)];

            $this->trueType = $this->table('glyf') !== '';
            $cff = $this->table('CFF ');
            if (!$this->trueType && $cff === '') {
                throw new FontException(\sprintf(
                    'Font "%s" has no TrueType or CFF outlines (bitmap, colour-only and CFF2 fonts are not supported)',
                    $name,
                ));
            }
            $this->cids = $this->trueType ? null : Cff::charset($cff, $this->glyphCount);

            $this->ascent = $hhea->i16(4);
            $this->descent = $hhea->i16(6);
            $this->lineGap = $hhea->i16(8);
            $this->metricCount = $hhea->u16(34);
            if ($this->metricCount === 0) {
                throw self::invalid($name, 'it has no glyph widths');
            }

            $os2 = new Bytes($this->table('OS/2'));
            $rights = $os2->length >= 10 ? $os2->u16(8) : 0;
            if (($rights & 0xF) === 2 || ($rights & 0x200) !== 0) {
                throw new FontException(\sprintf(
                    'The licence settings in font "%s" do not allow embedding it in a PDF',
                    $name,
                ));
            }
            $this->subsettable = ($rights & 0x100) === 0;
            $this->weight = $os2->length >= 6 && $os2->u16(4) > 0 ? $os2->u16(4) : 400;
            $capHeight = $os2->length >= 90 && $os2->u16(0) >= 2 ? $os2->i16(88) : 0;
            $this->capHeight = $capHeight > 0 ? $capHeight : (int) floor($this->ascent * 0.7 + 0.5);

            $post = new Bytes($this->table('post'));
            $hasPost = $post->length >= 16;
            $this->italicAngle = $hasPost ? $post->i32(4) / 65536 : 0.0;
            $this->underlinePosition = $hasPost ? $post->i16(8) : 0;
            $this->underlineThickness = $hasPost ? $post->i16(10) : 0;
            $this->fixedPitch = $hasPost && $post->u32(12) !== 0;

            $this->axes = self::readAxes(new Bytes($this->table('fvar')));
            $this->postScriptName = self::pdfSafe(self::readName(new Bytes($this->table('name'))))
                ?: self::pdfSafe($name)
                ?: 'JuktoFont';
        } catch (DamagedFontException $error) {
            throw new FontException(\sprintf('Font "%s" cannot be used: the file is damaged', $name), 0, $error);
        }
    }

    public static function open(string $path, string $name, int $index = 0): self
    {
        $data = is_file($path) ? file_get_contents($path) : false;
        if ($data === false) {
            throw new FontException(\sprintf('The file "%s" of font "%s" cannot be read', $path, $name));
        }

        return new self($data, $name, $index);
    }

    private static function invalid(string $name, string $why): FontException
    {
        return new FontException(\sprintf('Font "%s" cannot be used: %s', $name, $why));
    }

    /** Gives a clear reason before anything tries to read the file. */
    private static function checkContainer(Bytes $bytes, string $name, int $index): void
    {
        if ($bytes->length < 12) {
            throw self::invalid($name, 'the file is empty or cut short');
        }
        $magic = $bytes->slice(0, 4);
        if ($magic === 'wOFF' || $magic === 'wOF2') {
            throw new FontException(\sprintf(
                'Font "%s" is a WOFF file, which PDF cannot embed. Use the .ttf or .otf version.',
                $name,
            ));
        }
        $count = 1;
        if ($magic === 'ttcf') {
            $count = $bytes->u32(8);
        } elseif ($magic !== 'OTTO' && $magic !== 'true' && $magic !== "\0\1\0\0") {
            throw self::invalid($name, 'it is not a TrueType or OpenType file');
        }
        if ($index < 0 || $index >= $count) {
            throw self::invalid($name, \sprintf('it has %d face(s), so index %d does not exist', $count, $index));
        }
    }

    private function need(string $tag, int $minimum): Bytes
    {
        $table = new Bytes($this->table($tag));
        if ($table->length < $minimum) {
            throw self::invalid($this->name, \sprintf('the "%s" table is missing or damaged', $tag));
        }

        return $table;
    }

    /** @return list<string> */
    private static function readAxes(Bytes $fvar): array
    {
        $axes = [];
        if ($fvar->length > 0) {
            for ($i = 0, $count = $fvar->u16(8); $i < $count; $i++) {
                $axes[] = $fvar->slice($fvar->u16(4) + $i * $fvar->u16(10), 4);
            }
        }

        return $axes;
    }

    private static function readName(Bytes $table): string
    {
        if ($table->length < 6) {
            return '';
        }
        $found = '';
        for ($i = 0, $count = $table->u16(2); $i < $count && 18 + $i * 12 <= $table->length; $i++) {
            $at = 6 + $i * 12;
            if ($table->u16($at + 6) !== 6) {
                continue;
            }
            $value = substr($table->data, $table->u16(4) + $table->u16($at + 10), $table->u16($at + 8));
            // Windows names are the ones every font has; prefer them over Macintosh.
            if ($table->u16($at) !== 1) {
                return implode('', array_map(static fn (string $pair): string => $pair[1] ?? '', str_split($value, 2)));
            }
            $found = $value;
        }

        return $found;
    }

    /** Keeps the characters a PDF name can hold without escaping. */
    private static function pdfSafe(string $name): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $name), 0, 63);
    }

    public function data(): string
    {
        return $this->bytes->data;
    }

    public function sha256(): string
    {
        return $this->hash ??= hash('sha256', $this->bytes->data);
    }

    /** One table, or an empty string. */
    public function table(string $tag): string
    {
        if (!isset($this->tables[$tag])) {
            return '';
        }

        return $this->bytes->slice(...$this->tables[$tag]);
    }

    public function glyph(int $codePoint): int
    {
        return $this->map->glyph($codePoint);
    }

    /** Whether the font has a glyph for this character. */
    /**
     * Whether text with a character can be drawn. HarfBuzz makes all spaces
     * from U+0020, and U+2011 from U+2010.
     */
    public function shows(int $codePoint): bool
    {
        return $this->has($codePoint)
            || ($codePoint === 0x2011 && $this->has(0x2010))
            || ($codePoint !== 0x20 && Characters::isSeparator($codePoint) && $this->has(0x20));
    }

    public function has(int $codePoint): bool
    {
        return $this->coverage[$codePoint] ??= $this->map->glyph($codePoint) !== 0;
    }

    /** The unshaped advance of a glyph in font units. */
    public function advance(int $glyph): int
    {
        if ($glyph >= $this->glyphCount) {
            return 0;
        }

        return $this->bytes->u16($this->tables['hmtx'][0] + min($glyph, $this->metricCount - 1) * 4);
    }

    /**
     * The bounding box of a TrueType glyph.
     *
     * @return array{int, int, int, int}|null
     */
    public function glyphBox(int $glyph): ?array
    {
        if (!$this->trueType || $glyph >= $this->glyphCount) {
            return null;
        }
        $loca = $this->tables['loca'][0] ?? $this->bytes->length;
        [$from, $to] = $this->longOffsets
            ? [$this->bytes->u32($loca + $glyph * 4), $this->bytes->u32($loca + $glyph * 4 + 4)]
            : [$this->bytes->u16($loca + $glyph * 2) * 2, $this->bytes->u16($loca + $glyph * 2 + 2) * 2];
        if ($to <= $from) {
            return null;
        }
        $at = $this->tables['glyf'][0] + $from;

        return [
            $this->bytes->i16($at + 2),
            $this->bytes->i16($at + 4),
            $this->bytes->i16($at + 6),
            $this->bytes->i16($at + 8),
        ];
    }
}
