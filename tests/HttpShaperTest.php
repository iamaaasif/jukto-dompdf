<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Tests;

use Jukto\Dompdf\Exception\JuktoConfigurationException;
use Jukto\Dompdf\Exception\ShaperException;
use Jukto\Dompdf\Font\Font;
use Jukto\Dompdf\Pdf\DocumentFonts;
use Jukto\Dompdf\Shaper\HttpShaper;
use Jukto\Dompdf\Shaper\Shaper;
use Jukto\Dompdf\Shaper\ShapingOptions;
use Jukto\Dompdf\Tests\Support\Corpus;
use Jukto\Dompdf\Text\Utf16;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** `tools/test-php.sh` starts the server for these tests. */
#[RequiresPhpExtension('curl')]
final class HttpShaperTest extends CorpusShaperTestCase
{
    private static ?HttpShaper $shaper = null;
    /** @var resource|null */
    private static $fake = null;
    private static string $counter = '';
    private static string $address = '';

    protected static function shaper(): Shaper
    {
        $server = getenv('JUKTO_TEST_SERVER');
        if ($server === false) {
            self::markTestSkipped('JUKTO_TEST_SERVER is not set');
        }

        return self::$shaper ??= new HttpShaper($server, getenv('JUKTO_TEST_TOKEN') ?: null);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$fake !== null) {
            proc_terminate(self::$fake);
            proc_close(self::$fake);
            self::$fake = null;
            array_map(unlink(...), glob(self::$counter . '*') ?: []);
        }
    }

    /** The font objects of the JavaScript packages, byte for byte. */
    #[DataProviderExternal(Corpus::class, 'ids')]
    public function testBuildsTheFontObjectsOfTheCorpus(string $id): void
    {
        $size = Corpus::cases()[$id]['size'];
        $document = new DocumentFonts();
        foreach (Corpus::expected($id)['lines'] as $line) {
            $shaped = Corpus::shaped($line);
            $document->write($shaped, 0, 0, $size, static fn (string $id): string => $id);
        }
        $actual = [];
        $objects = $document->objects(
            static fn (Font $font, array $glyphs): ?string => self::shaper()->subset($font, $glyphs),
            static fn (string $id): string => "$id R",
        );
        foreach ($objects as $object) {
            $actual[$object->id] = substr(hash('sha256', "$object->dictionary\n$object->stream"), 0, 16);
        }
        self::assertSame(Corpus::objects($id), $actual);
    }

    public function testSplitsLargeRequests(): void
    {
        $texts = array_map(static fn (int $i): string => "পাতা $i", range(1, 1500));
        $results = self::shaper()->shape($texts, [Corpus::font('Noto Sans Bengali')], new ShapingOptions('bn'));
        self::assertCount(1500, $results);
        self::assertSame('পাতা 1500', Utf16::toUtf8($results[1499]->text));

        $long = str_repeat('ক', 60_000);
        self::assertCount(2, self::shaper()->shape([$long, $long], [Corpus::font('Noto Sans Bengali')], new ShapingOptions()));
    }

    public function testExplainsTheLimitForOneText(): void
    {
        $this->expectException(ShaperException::class);
        $this->expectExceptionMessage('100001 characters');
        self::shaper()->shape([str_repeat('ক', 100_001)], [Corpus::font('Noto Sans Bengali')], new ShapingOptions());
    }

    private static function fake(string $how, float $timeout = 5.0): HttpShaper
    {
        if (self::$fake === null) {
            self::$counter = sys_get_temp_dir() . '/jukto-fake-' . bin2hex(random_bytes(6));
            $probe = stream_socket_server('tcp://127.0.0.1:0');
            \assert($probe !== false);
            self::$address = (string) stream_socket_get_name($probe, false);
            fclose($probe);
            $process = proc_open(
                [PHP_BINARY, '-S', self::$address, __DIR__ . '/Support/fake-server.php'],
                [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
                $pipes,
                null,
                ['JUKTO_FAKE_COUNTER' => self::$counter, 'PHP_CLI_SERVER_WORKERS' => '4'] + getenv(),
            );
            \assert($process !== false);
            self::$fake = $process;
            for ($i = 0; $i < 100 && @stream_socket_client('tcp://' . self::$address) === false; $i++) {
                usleep(50_000);
            }
        }

        return new HttpShaper('http://' . self::$address . "/$how/", null, $timeout);
    }

    private static function requests(string $how): int
    {
        return (int) file_get_contents(self::$counter . "-$how");
    }

    private function shapeSomething(HttpShaper $shaper): void
    {
        $shaper->shape(['ক'], [Corpus::font('Noto Sans Bengali')], new ShapingOptions());
    }

    public function testTriesAgainWhenTheServerIsBusy(): void
    {
        $this->shapeSomething(self::fake('recovers'));
        self::assertSame(3, self::requests('recovers'));
    }

    /** @return array<string, array{string, string, int}> */
    public static function failures(): array
    {
        return [
            'down' => ['down', 'answered with status 503: Out of order.', 4],
            'limited' => ['limited', 'status 429: Too many requests. Raise JUKTO_REQUESTS_PER_MINUTE', 1],
            'locked' => ['locked', 'status 401: The bearer token is missing or wrong. Set "token"', 1],
            'garbage' => ['garbage', 'does not understand', 1],
            'strange' => ['strange', 'does not understand', 1],
            'elsewhere' => ['elsewhere', 'status 302.', 1],
        ];
    }

    #[DataProvider('failures')]
    public function testExplainsFailures(string $how, string $message, int $requests): void
    {
        try {
            $this->shapeSomething(self::fake($how));
            self::fail('It should have failed');
        } catch (ShaperException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
        self::assertSame($requests, self::requests($how));
    }

    public function testGivesUpOnASlowServer(): void
    {
        $start = microtime(true);
        try {
            $this->shapeSomething(self::fake('slow', 0.2));
            self::fail('It should have failed');
        } catch (ShaperException $error) {
            self::assertStringContainsString('cannot be reached', $error->getMessage());
            self::assertStringContainsString('npx @jukto/server', $error->getMessage());
        }
        self::assertLessThan(5, microtime(true) - $start);
    }

    public function testRefusesAnAddressThatIsNotHttp(): void
    {
        foreach (['127.0.0.1:8787', 'file:///etc/passwd', 'http://', 'http://host?x=1'] as $address) {
            try {
                new HttpShaper($address);
                self::fail("$address was accepted");
            } catch (JuktoConfigurationException $error) {
                self::assertStringContainsString('"server" must be an address', $error->getMessage());
            }
        }
    }
}
