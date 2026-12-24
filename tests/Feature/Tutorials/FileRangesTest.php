<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Core\Http\FileResponder;
use App\Core\Http\FileSlice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\ResponseEmitter;

/**
 * A file on disk as an answer (Core\Http\FileResponder) — a guide's video above all, which iOS plays only with working
 * byte ranges: one range a 206 with its Content-Range, one past the end a 416, the rest the whole file; its ETag a 304;
 * a download never rendered; and its bytes streamed from disk from where the range starts, as Slim's emitter sends them.
 */
final class FileRangesTest extends TestCase
{
    /** The file's bytes: 0123456789, ten times. */
    private const BYTES = '0123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789';

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/amobot-range-' . bin2hex(random_bytes(6)) . '.mp4';
        file_put_contents($this->path, self::BYTES);
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testTheWholeFileWithEverythingAPlayerNeeds(): void
    {
        $response = $this->serve();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::BYTES, (string) $response->getBody());
        $headers = array_intersect_key(self::headers($response), array_flip(['Content-Type', 'Content-Length', 'Accept-Ranges', 'Cache-Control', 'X-Content-Type-Options']));
        ksort($headers);
        self::assertSame([
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'public, max-age=60',
            'Content-Length' => '100',
            'Content-Type' => 'video/mp4',
            'X-Content-Type-Options' => 'nosniff',
        ], $headers);
        self::assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $response->getHeaderLine('ETag'));
        self::assertFalse($response->hasHeader('Content-Range'));
        self::assertFalse($response->hasHeader('Content-Disposition'), 'a video is shown, never a download');
    }

    public function testARangeOfAnotherVersionIsTheWholeFile(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/file')->withHeader('Range', 'bytes=10-19');
        $status = fn(string $of): ?int => FileResponder::serve($request->withHeader('If-Range', $of), (new ResponseFactory())->createResponse(), $this->path, 'video/mp4', 'no-store')?->getStatusCode();

        self::assertSame(206, $status($this->serve()->getHeaderLine('ETag')), 'the version its reader holds');
        self::assertSame(200, $status('"another"'), 'a download resumed never joins two files');
        self::assertSame(200, $status('Wed, 21 Oct 2026 07:28:00 GMT'), 'no date is told, so none can match');
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function ranges(): iterable
    {
        yield 'from a byte to its end' => ['bytes=0-', 0, 99];
        yield 'the middle' => ['bytes=10-19', 10, 19];
        yield 'one byte' => ['bytes=99-99', 99, 99];
        yield 'past the end is to the end' => ['bytes=90-500', 90, 99];
        yield 'the last bytes' => ['bytes=-5', 95, 99];
        yield 'more last bytes than the file has' => ['bytes=-500', 0, 99];
        yield 'from the middle to the end' => ['bytes=50-', 50, 99];
        yield 'spaces and capitals' => [' Bytes = 2 - 3 ', 2, 3];
        yield 'an end past any number' => ['bytes=10-99999999999999999999999', 10, 99];
        yield 'more last bytes than any number' => ['bytes=-99999999999999999999999', 0, 99];
    }

    #[DataProvider('ranges')]
    public function testOneRangeIsA206OfItsBytes(string $range, int $first, int $last): void
    {
        $response = $this->serve(['Range' => $range]);

        self::assertSame(206, $response->getStatusCode(), $range);
        self::assertSame(substr(self::BYTES, $first, $last - $first + 1), (string) $response->getBody());
        self::assertSame("bytes {$first}-{$last}/100", $response->getHeaderLine('Content-Range'));
        self::assertSame((string) ($last - $first + 1), $response->getHeaderLine('Content-Length'));
        self::assertSame('bytes', $response->getHeaderLine('Accept-Ranges'));
        self::assertNotSame('', $response->getHeaderLine('ETag'));
    }

    /**
     * A range open at its end — a player's `bytes=N-` — of a file shown inline is answered with OPEN_RANGE bytes at most,
     * the file's true length in its Content-Range: a player that stops reading holds no PHP process for the whole video. A
     * range closed at both ends, and the whole file asked with no range, go as asked; and a download goes whole from N, so
     * one resumed is not cut short.
     */
    public function testARangeOpenAtItsEndGetsAPartOfTheFileAtMost(): void
    {
        $size = FileResponder::OPEN_RANGE * 2 + 123;
        file_put_contents($this->path, str_repeat('v', $size));

        $open = $this->serve(['Range' => 'bytes=0-']);
        self::assertSame([206, 'bytes 0-' . (FileResponder::OPEN_RANGE - 1) . "/{$size}", (string) FileResponder::OPEN_RANGE], [$open->getStatusCode(), $open->getHeaderLine('Content-Range'), $open->getHeaderLine('Content-Length')]);
        self::assertSame(FileResponder::OPEN_RANGE, strlen((string) $open->getBody()));

        $next = $this->serve(['Range' => 'bytes=' . FileResponder::OPEN_RANGE . '-']);
        self::assertSame('bytes ' . FileResponder::OPEN_RANGE . '-' . (2 * FileResponder::OPEN_RANGE - 1) . "/{$size}", $next->getHeaderLine('Content-Range'));
        $last = $this->serve(['Range' => 'bytes=' . (2 * FileResponder::OPEN_RANGE) . '-']);
        self::assertSame(['bytes ' . (2 * FileResponder::OPEN_RANGE) . '-' . ($size - 1) . "/{$size}", '123'], [$last->getHeaderLine('Content-Range'), $last->getHeaderLine('Content-Length')], 'the end of the file');

        $closed = $this->serve(['Range' => 'bytes=0-' . ($size - 1)]);
        self::assertSame([206, (string) $size], [$closed->getStatusCode(), $closed->getHeaderLine('Content-Length')], 'a closed range as asked');
        $whole = $this->serve();
        self::assertSame([200, (string) $size], [$whole->getStatusCode(), $whole->getHeaderLine('Content-Length')], 'no range: the whole file');
        self::assertSame([[0, FileResponder::OPEN_RANGE - 1], [0, $size - 1]], [FileResponder::range('bytes=0-', $size, FileResponder::OPEN_RANGE), FileResponder::range('bytes=0-', $size)]);

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/file')->withHeader('Range', 'bytes=1000-');
        $resumed = FileResponder::serve($request, (new ResponseFactory())->createResponse(), $this->path, 'application/octet-stream', 'private', 'v2rayNG.apk') ?? self::fail('No answer.');
        self::assertSame([206, 'bytes 1000-' . ($size - 1) . "/{$size}", (string) ($size - 1000)], [$resumed->getStatusCode(), $resumed->getHeaderLine('Content-Range'), $resumed->getHeaderLine('Content-Length')], 'a download resumed goes to its end');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsatisfiable(): iterable
    {
        yield 'starting at the end' => ['bytes=100-'];
        yield 'starting past it' => ['bytes=150-200'];
        yield 'a number past any file' => ['bytes=99999999999999999999999-'];
        yield 'the last nothing' => ['bytes=-0'];
    }

    #[DataProvider('unsatisfiable')]
    public function testARangeItCannotServeIsA416WithNoBody(string $range): void
    {
        $response = $this->serve(['Range' => $range]);

        self::assertSame(416, $response->getStatusCode(), $range);
        self::assertSame('bytes */100', $response->getHeaderLine('Content-Range'));
        self::assertSame('', (string) $response->getBody());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'), 'never kept for the address');
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'), 'no file type on no body');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        yield 'no numbers' => ['bytes=-'];
        yield 'backwards' => ['bytes=20-10'];
        yield 'several ranges' => ['bytes=0-1,5-6'];
        yield 'another unit' => ['items=0-5'];
        yield 'nonsense' => ['bytes=abc'];
        yield 'negative' => ['bytes=-5-10'];
    }

    #[DataProvider('malformed')]
    public function testAMalformedRangeGetsTheWholeFile(string $range): void
    {
        $response = $this->serve(['Range' => $range]);

        self::assertSame([200, self::BYTES, ''], [$response->getStatusCode(), (string) $response->getBody(), $response->getHeaderLine('Content-Range')], $range);
    }

    public function testAnEmptyFileHasNoRange(): void
    {
        file_put_contents($this->path, '');

        self::assertSame(200, $this->serve()->getStatusCode());
        self::assertSame('0', $this->serve()->getHeaderLine('Content-Length'));
        self::assertSame([416, 416], [$this->serve(['Range' => 'bytes=0-'])->getStatusCode(), $this->serve(['Range' => 'bytes=-5'])->getStatusCode()]);
    }

    public function testItsETagIsA304UntilTheFileChanges(): void
    {
        $etag = $this->serve()->getHeaderLine('ETag');

        foreach ([$etag, "W/{$etag}", "\"other\", {$etag}", '*'] as $held) {
            $response = $this->serve(['If-None-Match' => $held, 'Range' => 'bytes=0-1']);
            self::assertSame([304, '', $etag], [$response->getStatusCode(), (string) $response->getBody(), $response->getHeaderLine('ETag')], $held);
        }
        self::assertSame(200, $this->serve(['If-None-Match' => '"other"'])->getStatusCode());

        file_put_contents($this->path, self::BYTES . 'more');
        touch($this->path, time() + 10);
        self::assertSame(200, $this->serve(['If-None-Match' => $etag])->getStatusCode(), 'another file is another version');
    }

    public function testADownloadIsAnAttachmentNeverRendered(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/file');
        $response = FileResponder::serve($request, (new ResponseFactory())->createResponse(), $this->path, 'text/html', 'private', "راهنما \"v2\"\r\n.apk");
        self::assertNotNull($response);

        self::assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame("attachment; filename=\"_______v2.apk\"; filename*=UTF-8''" . rawurlencode('راهنما v2.apk'), $response->getHeaderLine('Content-Disposition'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));

        // A long name loses the end of its name, never its extension: an app saved without `.apk` does not install.
        $long = FileResponder::serve($request, (new ResponseFactory())->createResponse(), $this->path, 'text/html', 'private', str_repeat('ب', 200) . '.apk');
        self::assertNotNull($long);
        self::assertStringEndsWith(rawurlencode(str_repeat('ب', 116) . '.apk'), $long->getHeaderLine('Content-Disposition'));
    }

    public function testAFileThatIsNotThereIsNoAnswer(): void
    {
        unlink($this->path);

        self::assertNull(FileResponder::serve((new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/file'), (new ResponseFactory())->createResponse(), $this->path, 'video/mp4', 'public'));
    }

    public function testSlimsEmitterSendsTheRangesBytesFromItsStart(): void
    {
        // The emitter rewinds the body, then sends Content-Length bytes of it: the range's, from its first byte.
        $response = $this->serve(['Range' => 'bytes=30-44']);
        ob_start();
        (new ResponseEmitter(4))->emit($response);
        $sent = (string) ob_get_clean();

        self::assertSame(substr(self::BYTES, 30, 15), $sent);
    }

    public function testASliceReadsNoFurtherThanItsEndAndStopsWhereTheFileEnds(): void
    {
        $slice = FileSlice::open($this->path, 95, 10);
        self::assertNotNull($slice);
        self::assertSame(10, $slice->getSize());
        self::assertSame('56789', $slice->read(100), 'the file ends first');
        self::assertTrue($slice->eof());
        self::assertSame('', $slice->read(100));

        $slice->rewind();
        self::assertSame('567', $slice->read(3));
        self::assertSame(3, $slice->tell());
        $slice->close();

        self::assertNull(FileSlice::open($this->path . '.missing', 0, 1));
    }

    /** @param array<string, string> $headers */
    private function serve(array $headers = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/file');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return FileResponder::serve($request, (new ResponseFactory())->createResponse(), $this->path, 'video/mp4', 'public, max-age=60') ?? self::fail('No answer.');
    }

    /** @return array<string, string> */
    private static function headers(ResponseInterface $response): array
    {
        return array_map(static fn(array $values): string => implode(', ', $values), $response->getHeaders());
    }
}
