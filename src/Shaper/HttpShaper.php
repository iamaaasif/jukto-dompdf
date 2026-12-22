<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Shaper;

use Jukto\Dompdf\Exception\JuktoConfigurationException;
use Jukto\Dompdf\Exception\ShaperException;
use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Text\Utf16;

/**
 * Shapes with a Jukto server (`@jukto/server`).
 *
 * Fonts are known to the server by their SHA-256. They are sent only when it
 * says that it does not have one, so usually not at all.
 *
 * @internal
 */
final class HttpShaper implements Shaper
{
    private const ATTEMPTS = 4;
    /** Seconds to wait before the second attempt; doubles each time. */
    private const BACKOFF = 0.1;
    /** Longest time to wait because the server asks for it. */
    private const PATIENCE = 5.0;
    private const RETRY = [0, 429, 500, 502, 503, 504];
    // Limits of the server for one request.
    private const MAX_TEXTS = 1000;
    private const MAX_LENGTH = 100_000;

    /** @var non-empty-string */
    private readonly string $url;
    private ?\CurlHandle $curl = null;

    /**
     * @param string $url     for example `http://127.0.0.1:8787`
     * @param float  $timeout seconds one request may take
     */
    public function __construct(
        string $url,
        #[\SensitiveParameter]
        private readonly ?string $token = null,
        private readonly float $timeout = 10.0,
    ) {
        if (!\extension_loaded('curl')) {
            throw new JuktoConfigurationException('Talking to a Jukto server needs the PHP extension "curl"');
        }
        if (preg_match('~^https?://[^\s/?#]+(/[^\s?#]*)?$~', $url) !== 1) {
            throw new JuktoConfigurationException(\sprintf(
                '"server" must be an address like http://127.0.0.1:8787, got "%s"',
                $url,
            ));
        }
        $this->url = rtrim($url, '/') ?: $url;
    }

    public function prefersBatches(): bool
    {
        return true;
    }

    private static function id(Font $font): string
    {
        return $font->sha256() . ($font->index === 0 ? '' : "#$font->index");
    }

    public function shape(array $texts, array $fonts, ShapingOptions $options): array
    {
        $byId = [];
        foreach ($fonts as $font) {
            $byId[self::id($font)] = $font;
        }
        $common = ['fonts' => array_keys($byId), 'language' => $options->language];
        if ($options->features !== []) {
            $common['features'] = $options->features;
        }

        $out = [];
        $batch = [];
        $length = 0;
        foreach ($texts as $text) {
            $wide = Utf16::fromUtf8($text);
            $size = Utf16::length($wide);
            if ($size > self::MAX_LENGTH) {
                throw new ShaperException(\sprintf(
                    'A line of text has %d characters, and the Jukto server takes %d at once',
                    $size,
                    self::MAX_LENGTH,
                ));
            }
            if ($batch !== [] && (\count($batch) === self::MAX_TEXTS || $length + $size > self::MAX_LENGTH)) {
                array_push($out, ...$this->batch($batch, $common, $byId));
                $batch = [];
                $length = 0;
            }
            $batch[] = [$text, $wide];
            $length += $size;
        }
        if ($batch !== []) {
            array_push($out, ...$this->batch($batch, $common, $byId));
        }

        return $out;
    }

    /**
     * @param non-empty-list<array{string, string}> $texts  in UTF-8 and UTF-16BE
     * @param array<string, mixed>                  $common
     * @param non-empty-array<string, Font>         $fonts  by the server's id
     *
     * @return list<ShapedText>
     */
    private function batch(array $texts, array $common, array $fonts): array
    {
        $items = array_map(static fn (array $text): array => ['text' => $text[0]] + $common, $texts);
        $answer = $this->withFonts('/v1/shape', ['texts' => $items], array_values($fonts));
        $decoded = json_decode($answer, true);
        $results = \is_array($decoded) ? $decoded['results'] ?? null : null;
        if (!\is_array($results) || \count($results) !== \count($texts)) {
            throw self::unexpected();
        }
        $out = [];
        foreach ($texts as $i => [, $wide]) {
            $out[] = self::read($wide, $results[$i], $fonts);
        }

        return $out;
    }

    /** @param non-empty-array<string, Font> $fonts by the server's id */
    private static function read(string $text, mixed $result, array $fonts): ShapedText
    {
        if (!\is_array($result) || !\is_array($result['runs'] ?? null) || !\is_array($result['missing'] ?? null)) {
            throw self::unexpected();
        }
        try {
            $runs = [];
            foreach ($result['runs'] as $run) {
                if (!isset($run['font'], $fonts[$run['font']], $run['start'], $run['end'], $run['script'], $run['rtl'])) {
                    throw self::unexpected();
                }
                $glyphs = [];
                foreach ($run['glyphs'] as $glyph) {
                    $glyphs[] = new Glyph(...$glyph);
                }
                $runs[] = new GlyphRun(
                    $fonts[$run['font']],
                    $run['start'],
                    $run['end'],
                    $run['script'],
                    $run['rtl'],
                    $glyphs,
                );
            }

            return new ShapedText($text, $runs, array_map(intval(...), array_values($result['missing'])));
        } catch (\TypeError|\ArgumentCountError $error) {
            throw self::unexpected($error);
        }
    }

    private static function unexpected(?\Throwable $previous = null): ShaperException
    {
        return new ShaperException(
            'The Jukto server gave an answer this version does not understand; check that both have the same version',
            0,
            $previous,
        );
    }

    public function subset(Font $font, array $glyphs): string
    {
        return $this->withFonts('/v1/subset', ['font' => self::id($font), 'glyphs' => $glyphs], [$font]);
    }

    /**
     * Sends a request, and the fonts first if the server does not know them.
     *
     * @param array<string, mixed> $body
     * @param list<Font>           $fonts
     */
    private function withFonts(string $path, array $body, array $fonts): string
    {
        try {
            $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $error) {
            throw new ShaperException('The text is not valid UTF-8', 0, $error);
        }
        [$status, $answer] = $this->send($path, 'application/json', $json);
        if ($status === 404 && self::error($answer)[0] === 'FONT_UNKNOWN') {
            foreach ($fonts as $font) {
                [$status, $answer] = $this->send('/v1/fonts', 'application/octet-stream', $font->data());
                if ($status !== 200 && $status !== 201) {
                    throw $this->failure($status, $answer);
                }
            }
            [$status, $answer] = $this->send($path, 'application/json', $json);
        }
        if ($status !== 200) {
            throw $this->failure($status, $answer);
        }

        return $answer;
    }

    /** @return array{string, string} code and message */
    private static function error(string $answer): array
    {
        $decoded = json_decode($answer, true);
        $error = \is_array($decoded) ? $decoded['error'] ?? null : null;
        $read = static fn (string $key): string => \is_array($error) && \is_string($error[$key] ?? null)
            ? $error[$key]
            : '';

        return [$read('code'), $read('message')];
    }

    private function failure(int $status, string $answer): ShaperException
    {
        [, $message] = self::error($answer);
        $hint = match ($status) {
            401 => ' Set "token" to the value of JUKTO_TOKEN on the server.',
            429 => ' Raise JUKTO_REQUESTS_PER_MINUTE on the server.',
            default => '',
        };

        return new ShaperException(\sprintf(
            'The Jukto server at %s answered with status %d%s%s',
            $this->url,
            $status,
            $message === '' ? '.' : ": $message.",
            $hint,
        ), $status);
    }

    /**
     * Sends one request, again if the failure may pass.
     *
     * @return array{int, string} status and body
     */
    private function send(string $path, string $type, string $body): array
    {
        $headers = ["Content-Type: $type", 'Expect:'];
        if ($this->token !== null) {
            $headers[] = "Authorization: Bearer $this->token";
        }
        // One handle for all requests keeps the connection open.
        $curl = $this->curl ??= curl_init();
        $headersReceived = '';
        $received = static function (\CurlHandle $curl, string $line) use (&$headersReceived): int {
            $headersReceived .= $line;

            return \strlen($line);
        };
        curl_setopt_array($curl, [
            CURLOPT_URL => $this->url . $path,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT_MS => (int) min(2000, $this->timeout * 1000),
            CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
            CURLOPT_HEADERFUNCTION => $received,
            // The address of an internal server must not go through a proxy.
            CURLOPT_NOPROXY => '*',
        ]);

        for ($attempt = 1; ; $attempt++) {
            $headersReceived = '';
            $answer = curl_exec($curl);
            $status = $answer === false ? 0 : curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if (!\in_array($status, self::RETRY, true)) {
                return [$status, (string) $answer];
            }
            $wait = preg_match('/^retry-after:\s*(\d+)/im', $headersReceived, $match) === 1 ? (float) $match[1] : 0.0;
            if ($attempt === self::ATTEMPTS || $wait > self::PATIENCE) {
                break;
            }
            // Some chance keeps many workers from coming back all at once.
            $pause = max($wait, self::BACKOFF * 2 ** ($attempt - 1) * (1 + mt_rand() / mt_getrandmax()));
            usleep((int) ($pause * 1_000_000));
        }
        if ($status !== 0) {
            throw $this->failure($status, (string) $answer);
        }

        throw new ShaperException(\sprintf(
            'The Jukto server at %s cannot be reached (%s). Start it with "npx @jukto/server", or install the PHP'
            . ' extension "ffi" and the HarfBuzz library to work without a server.',
            $this->url,
            curl_error($curl),
        ));
    }
}
