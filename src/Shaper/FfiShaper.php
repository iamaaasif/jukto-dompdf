<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Shaper;

use Jukto\Dompdf\Exception\FontException;
use Jukto\Dompdf\Exception\ShaperException;
use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Text\Itemizer;
use Jukto\Dompdf\Text\Script;
use Jukto\Dompdf\Text\TextRun;
use Jukto\Dompdf\Text\Utf16;

/**
 * Shapes with the HarfBuzz library installed on this machine.
 *
 * @internal
 */
final class FfiShaper implements Shaper
{
    /** How far HarfBuzz looks outside a run for joining context. */
    private const CONTEXT = 5;
    /**
     * BOT | EOT | REMOVE_DEFAULT_IGNORABLES: joiners shape the text but leave no
     * glyph behind, so their characters stay with the previous cluster.
     */
    private const BUFFER_FLAGS = 0x1 | 0x2 | 0x8;
    private const MONOTONE_CHARACTERS = 1;
    private const LEFT_TO_RIGHT = 4;
    private const RIGHT_TO_LEFT = 5;
    private const MEMORY_READONLY = 1;
    /** Glyphs a font may make of one character. A crafted one could fill the memory. */
    private const MAX_EXPANSION = 8;

    /** NO_HINTING | RETAIN_GIDS | NOTDEF_OUTLINE */
    private const SUBSET_FLAGS = 0x1 | 0x2 | 0x40;
    private const SET_DROP_TABLES = 3;
    /** A PDF viewer positions glyphs by ID, so it needs outlines and metrics only. */
    private const DROP = [
        'GSUB', 'GPOS', 'GDEF', 'BASE', 'JSTF', 'MATH', 'STAT', 'name', 'meta', 'cmap', 'post', 'OS/2',
    ];

    private readonly \FFI $hb;
    private readonly \FFI\CData $buffer;
    /** @var array{\FFI, ?\FFI}|false|null `false` when the library is not installed */
    private array|false|null $subsetter = null;
    /** @var \WeakMap<Font, array{font: \FFI\CData, face: \FFI\CData, blob: \FFI\CData, data: \FFI\CData}> */
    private \WeakMap $opened;
    /** @var array<string, \FFI\CData> */
    private array $languages = [];

    /**
     * @param string|null $library       path of libharfbuzz, when the system does not find it by itself
     * @param string|null $subsetLibrary the same for libharfbuzz-subset
     */
    public function __construct(?string $library = null, private readonly ?string $subsetLibrary = null)
    {
        $this->hb = HarfBuzz::shaping($library);
        $this->buffer = $this->call('hb_buffer_create');
        $this->opened = new \WeakMap();
    }

    public function __destruct()
    {
        foreach ($this->opened as ['font' => $font, 'face' => $face, 'blob' => $blob]) {
            $this->hb->hb_font_destroy($font);
            $this->hb->hb_face_destroy($face);
            $this->hb->hb_blob_destroy($blob);
        }
        $this->hb->hb_buffer_destroy($this->buffer);
    }

    /** Calls a function that returns a pointer. */
    private function call(string $function, mixed ...$arguments): \FFI\CData
    {
        $result = $this->hb->{$function}(...$arguments);
        if (!$result instanceof \FFI\CData || \FFI::isNull($result)) {
            throw new ShaperException('HarfBuzz ran out of memory');
        }

        return $result;
    }

    public function version(): string
    {
        $version = $this->hb->hb_version_string();

        return \is_string($version) ? $version : \FFI::string($version);
    }

    public function prefersBatches(): bool
    {
        return false;
    }

    private static function tag(string $tag): int
    {
        /** @var array{1: int} $value */
        $value = unpack('N', $tag);

        return $value[1];
    }

    /** Copies bytes to memory that HarfBuzz can keep pointing to. */
    private function copy(string $data): \FFI\CData
    {
        $length = max(1, \strlen($data));
        $memory = $this->hb->new("char[$length]");
        if ($memory === null) {
            throw new ShaperException('FFI ran out of memory');
        }
        \FFI::memcpy($memory, $data, \strlen($data));

        return $memory;
    }

    /** @return array{font: \FFI\CData, face: \FFI\CData, blob: \FFI\CData, data: \FFI\CData} */
    private function open(Font $font): array
    {
        if (!isset($this->opened[$font])) {
            $data = $this->copy($font->data());
            $blob = $this->call('hb_blob_create', $data, \strlen($font->data()), self::MEMORY_READONLY, null, null);
            $face = $this->call('hb_face_create', $blob, $font->index);
            $this->opened[$font] = [
                'font' => $this->call('hb_font_create', $face),
                'face' => $face,
                'blob' => $blob,
                'data' => $data,
            ];
        }

        return $this->opened[$font];
    }

    public function shape(array $texts, array $fonts, ShapingOptions $options): array
    {
        $out = [];
        foreach ($texts as $text) {
            $wide = Utf16::fromUtf8($text);
            [$items, $missing] = Itemizer::runs($wide, $fonts);
            $native = unpack('n*', $wide);
            $memory = $this->copy($native === false ? '' : pack('S*', ...$native));
            $runs = array_map(fn (TextRun $run): GlyphRun => $this->run($memory, $wide, $run, $options), $items);
            $out[] = new ShapedText($wide, $runs, $missing);
        }

        return $out;
    }

    private function run(\FFI\CData $text, string $wide, TextRun $run, ShapingOptions $options): GlyphRun
    {
        $hb = $this->hb;
        $buffer = $this->buffer;
        $rtl = ($run->level & 1) === 1;
        // Only joining scripts look at their surroundings; keep the rest equal
        // wherever the run is.
        $context = isset(Script::JOINING[$run->script]) ? self::CONTEXT : 0;
        $from = max(0, $run->start - $context);
        $to = min(Utf16::length($wide), $run->end + $context);

        $hb->hb_buffer_clear_contents($buffer);
        $hb->hb_buffer_set_flags($buffer, self::BUFFER_FLAGS);
        $hb->hb_buffer_set_cluster_level($buffer, self::MONOTONE_CHARACTERS);
        $hb->hb_buffer_add_utf16(
            $buffer,
            \FFI::addr($text[$from * 2]),
            $to - $from,
            $run->start - $from,
            $run->end - $run->start,
        );
        $hb->hb_buffer_set_direction($buffer, $rtl ? self::RIGHT_TO_LEFT : self::LEFT_TO_RIGHT);
        $hb->hb_buffer_set_script($buffer, self::tag($run->script));
        $hb->hb_buffer_set_language($buffer, $this->languages[$options->language]
            ??= $this->call('hb_language_from_string', $options->language, \strlen($options->language)));

        $count = \count($options->features);
        $features = null;
        if ($count > 0) {
            $features = $hb->new("hb_feature_t[$count]");
            \assert($features !== null);
            $i = 0;
            foreach ($options->features as $tag => $value) {
                $features[$i]->tag = self::tag($tag);
                $features[$i]->value = $value;
                $features[$i]->start = 0;
                $features[$i]->end = 0xFFFFFFFF;
                $i++;
            }
        }
        $hb->hb_shape($this->open($run->font)['font'], $buffer, $features, $count);

        return new GlyphRun($run->font, $run->start, $run->end, $run->script, $rtl, $this->glyphs($from, $run));
    }

    /** @return list<Glyph> what is in the buffer */
    private function glyphs(int $offset, TextRun $run): array
    {
        $length = $this->hb->new('unsigned int');
        \assert($length !== null);
        $infos = $this->hb->hb_buffer_get_glyph_infos($this->buffer, \FFI::addr($length));
        $positions = $this->hb->hb_buffer_get_glyph_positions($this->buffer, null);
        $count = max(0, (int) $length->cdata);
        if ($count === 0) {
            return [];
        }
        $characters = $run->end - $run->start;
        if ($count > $characters * self::MAX_EXPANSION + 64) {
            throw new FontException(\sprintf(
                'Font "%s" cannot be used: it turns %d characters into %d glyphs',
                $run->font->name,
                $characters,
                $count,
            ));
        }
        // Both are arrays of structures of five 32-bit numbers.
        /** @var array<int, int> $info */
        $info = unpack('L*', \FFI::string($infos, $count * 20));
        /** @var array<int, int> $position */
        $position = unpack('l*', \FFI::string($positions, $count * 20));
        $glyphs = [];
        for ($i = 0, $k = 1; $i < $count; $i++, $k += 5) {
            $glyphs[] = new Glyph($info[$k], $info[$k + 2] + $offset, $position[$k], $position[$k + 2], $position[$k + 3]);
        }

        return $glyphs;
    }

    public function subset(Font $font, array $glyphs): ?string
    {
        if ($this->subsetter === null) {
            try {
                $this->subsetter = HarfBuzz::subsetting($this->subsetLibrary);
            } catch (ShaperException) {
                $this->subsetter = false;
            }
        }
        if ($this->subsetter === false) {
            return null;
        }
        [$library, $pinning] = $this->subsetter;
        if ($font->axes !== [] && $pinning === null) {
            return null;
        }

        $face = $this->open($font)['face'];
        $input = $library->hb_subset_input_create_or_fail();
        if ($input === null) {
            throw new ShaperException('HarfBuzz ran out of memory');
        }
        $result = null;
        $output = null;
        try {
            $set = $this->cast('hb_set_t *', $library->hb_subset_input_glyph_set($input));
            foreach ([0, ...$glyphs] as $glyph) {
                $this->hb->hb_set_add($set, $glyph);
            }
            $drop = $this->cast('hb_set_t *', $library->hb_subset_input_set($input, self::SET_DROP_TABLES));
            foreach (self::DROP as $tag) {
                $this->hb->hb_set_add($drop, self::tag($tag));
            }
            $library->hb_subset_input_set_flags($input, self::SUBSET_FLAGS);
            if ($pinning !== null) {
                $this->pinAxes($pinning, $input, $face, $font->axes);
            }
            $result = $library->hb_subset_or_fail($library->cast('hb_face_t *', $face), $input);
            if ($result === null) {
                throw new ShaperException(\sprintf('HarfBuzz could not subset font "%s"', $font->name));
            }
            $output = $this->call('hb_face_reference_blob', $this->cast('hb_face_t *', $result));
            $length = $this->hb->new('unsigned int');
            \assert($length !== null);
            $data = $this->hb->hb_blob_get_data($output, \FFI::addr($length));

            return \FFI::string($data, max(0, (int) $length->cdata));
        } finally {
            if ($output !== null) {
                $this->hb->hb_blob_destroy($output);
            }
            if ($result !== null) {
                $this->hb->hb_face_destroy($this->cast('hb_face_t *', $result));
            }
            $library->hb_subset_input_destroy($input);
        }
    }

    /**
     * Makes a variable font an ordinary one, with the default shapes.
     *
     * @param list<string> $axes
     */
    private function pinAxes(\FFI $library, \FFI\CData $input, \FFI\CData $face, array $axes): void
    {
        foreach ($axes as $axis) {
            $library->hb_subset_input_pin_axis_to_default(
                $library->cast('hb_subset_input_t *', $input),
                $library->cast('hb_face_t *', $face),
                self::tag($axis),
            );
        }
    }

    /** Every `cdef` has types of its own, so pointers need a cast between them. */
    private function cast(string $type, \FFI\CData $pointer): \FFI\CData
    {
        $cast = $this->hb->cast($type, $pointer);
        \assert($cast !== null);

        return $cast;
    }
}
