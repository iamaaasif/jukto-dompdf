<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Shaper;

use Jukto\Dompdf\Exception\ShaperException;

/**
 * Opens the system's HarfBuzz libraries through FFI.
 *
 * @internal
 */
final class HarfBuzz
{
    private const TYPES = <<<'C'
        typedef struct hb_blob_t hb_blob_t;
        typedef struct hb_face_t hb_face_t;
        typedef struct hb_font_t hb_font_t;
        typedef struct hb_buffer_t hb_buffer_t;
        typedef struct hb_set_t hb_set_t;
        typedef struct hb_subset_input_t hb_subset_input_t;
        typedef struct { uint32_t tag; uint32_t value; unsigned int start; unsigned int end; } hb_feature_t;

        C;

    private const SHAPING = self::TYPES . <<<'C'
        const char *hb_version_string(void);
        hb_blob_t *hb_blob_create(const char *data, unsigned int length, int mode, void *user, void *destroy);
        void hb_blob_destroy(hb_blob_t *blob);
        const uint8_t *hb_blob_get_data(hb_blob_t *blob, unsigned int *length);
        hb_face_t *hb_face_create(hb_blob_t *blob, unsigned int index);
        void hb_face_destroy(hb_face_t *face);
        hb_blob_t *hb_face_reference_blob(hb_face_t *face);
        hb_font_t *hb_font_create(hb_face_t *face);
        void hb_font_destroy(hb_font_t *font);
        hb_buffer_t *hb_buffer_create(void);
        void hb_buffer_destroy(hb_buffer_t *buffer);
        void hb_buffer_clear_contents(hb_buffer_t *buffer);
        void hb_buffer_set_flags(hb_buffer_t *buffer, int flags);
        void hb_buffer_set_cluster_level(hb_buffer_t *buffer, int level);
        void hb_buffer_add_utf16(hb_buffer_t *buffer, const char *text, int length, unsigned int offset, int item);
        void hb_buffer_set_direction(hb_buffer_t *buffer, int direction);
        void hb_buffer_set_script(hb_buffer_t *buffer, uint32_t script);
        void hb_buffer_set_language(hb_buffer_t *buffer, const void *language);
        const void *hb_language_from_string(const char *text, int length);
        void hb_shape(hb_font_t *font, hb_buffer_t *buffer, const hb_feature_t *features, unsigned int count);
        const uint8_t *hb_buffer_get_glyph_infos(hb_buffer_t *buffer, unsigned int *length);
        const uint8_t *hb_buffer_get_glyph_positions(hb_buffer_t *buffer, unsigned int *length);
        void hb_set_add(hb_set_t *set, uint32_t value);
        C;

    private const SUBSETTING = self::TYPES . <<<'C'
        hb_subset_input_t *hb_subset_input_create_or_fail(void);
        void hb_subset_input_destroy(hb_subset_input_t *input);
        hb_set_t *hb_subset_input_glyph_set(hb_subset_input_t *input);
        hb_set_t *hb_subset_input_set(hb_subset_input_t *input, int kind);
        void hb_subset_input_set_flags(hb_subset_input_t *input, unsigned int flags);
        hb_face_t *hb_subset_or_fail(hb_face_t *face, const hb_subset_input_t *input);
        C;

    private const PINNING = self::TYPES . <<<'C'
        int hb_subset_input_pin_axis_to_default(hb_subset_input_t *input, hb_face_t *face, uint32_t axis);
        C;

    /**
     * The file names of a library, most likely first.
     *
     * @return list<string>
     */
    private static function names(string $library): array
    {
        return match (PHP_OS_FAMILY) {
            'Windows' => ["$library.dll", "$library-0.dll", 'lib' . "$library-0.dll"],
            'Darwin' => [
                "lib$library.0.dylib",
                "/opt/homebrew/lib/lib$library.0.dylib",
                "/usr/local/lib/lib$library.0.dylib",
            ],
            default => ["lib$library.so.0", "lib$library.so"],
        };
    }

    /** @param string|null $path the library's file, when the configuration names one */
    private static function open(string $declarations, string $library, ?string $path): \FFI
    {
        if (!\extension_loaded('ffi')) {
            throw new ShaperException('The PHP extension "ffi" is not installed');
        }
        $errors = [];
        foreach ($path === null ? self::names($library) : [$path] as $name) {
            try {
                return \FFI::cdef($declarations, $name);
            } catch (\FFI\Exception $error) {
                $errors[] = $error->getMessage();
            }
        }

        throw new ShaperException(implode('; ', array_unique($errors)));
    }

    public static function shaping(?string $path): \FFI
    {
        return self::open(self::SHAPING, 'harfbuzz', $path);
    }

    /**
     * The subsetting functions, and those for variable fonts if this version
     * has them.
     *
     * @return array{\FFI, ?\FFI}
     */
    public static function subsetting(?string $path): array
    {
        $subset = self::open(self::SUBSETTING, 'harfbuzz-subset', $path);
        try {
            // Since HarfBuzz 6.0.
            return [$subset, self::open(self::PINNING, 'harfbuzz-subset', $path)];
        } catch (ShaperException) {
            return [$subset, null];
        }
    }
}
