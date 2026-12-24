<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Modules\Tutorials\Models\TutorialPlatform;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\HttpTestCase;

/**
 * A page of another site, open in the browser of a signed-in owner, sends what a browser lets it send without asking: a
 * form, a text body holding JSON, a link's GET that names another method. The session's cookie may go with it; without
 * the header no such page can send (X-Requested-With: JsonCsrfMiddleware) nothing changes. (Every route without the
 * header: RouteGuardsTest.)
 */
final class WritesFromElsewhereTest extends HttpTestCase
{
    private const PATH = '/api/admin/tutorials/platforms';

    private const JSON = '{"name": "از جای دیگر"}';

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    public function testNoBodyABrowserSendsFromAnotherSiteWithoutAskingChangesAnything(): void
    {
        $before = TutorialPlatform::query()->count();

        foreach ([
            'a form' => ['application/x-www-form-urlencoded', 'name=x&X-Requested-With=XMLHttpRequest'],
            'a form with files' => ['multipart/form-data; boundary=b', "--b\r\nContent-Disposition: form-data; name=\"name\"\r\n\r\nx\r\n--b--\r\n"],
            'JSON called text' => ['text/plain', self::JSON],
            'JSON called text, and JSON in a parameter' => ['text/plain; application/json', self::JSON],
            'JSON called nothing' => ['', self::JSON],
            'JSON, were it let through' => ['application/json', self::JSON],
        ] as $what => [$type, $body]) {
            self::assertSame(403, $this->fromElsewhere('POST', self::PATH, $body, ['Content-Type' => $type])->getStatusCode(), $what);
        }
        foreach (['', ' ', 'fetch', 'XMLHttpRequest2', 'XMLHttpRequest, fetch', '1'] as $value) {
            self::assertSame(403, $this->fromElsewhere('POST', self::PATH, self::JSON, ['Content-Type' => 'application/json', 'X-Requested-With' => $value])->getStatusCode(), "the header as «{$value}»");
        }

        self::assertSame($before, TutorialPlatform::query()->count(), 'nothing made');
        self::assertSame(201, $this->fromElsewhere('POST', self::PATH, self::JSON, ['Content-Type' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])->getStatusCode(), 'the panel\'s own request, the same otherwise');
    }

    /** A GET is let through without the header, so it must stay one: no header and no parameter makes it another method. */
    public function testAGetThatNamesAnotherMethodIsAGet(): void
    {
        $platform = TutorialPlatform::query()->orderBy('id')->firstOrFail();
        $before = TutorialPlatform::query()->count();

        foreach (['X-HTTP-Method-Override', 'X-HTTP-Method', 'X-Method-Override'] as $header) {
            self::assertSame(405, $this->fromElsewhere('GET', self::PATH . "/{$platform->id}", '', [$header => 'DELETE'])->getStatusCode(), $header);
            self::assertSame(405, $this->fromElsewhere('GET', self::PATH, self::JSON, [$header => 'POST', 'Content-Type' => 'application/json'])->getStatusCode(), $header);
        }
        foreach (['_method=DELETE', '_METHOD=DELETE'] as $query) {
            self::assertSame(405, $this->fromElsewhere('GET', self::PATH . "/{$platform->id}?{$query}", '')->getStatusCode(), $query);
            self::assertSame(405, $this->fromElsewhere('POST', self::PATH . "/{$platform->id}", $query, ['Content-Type' => 'application/x-www-form-urlencoded'])->getStatusCode(), "a form of {$query}");
        }

        self::assertSame($before, TutorialPlatform::query()->count(), 'nothing deleted, nothing made');
    }

    /** @param array<string, string> $headers */
    private function fromElsewhere(string $method, string $path, string $body, array $headers = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost' . $path)
            ->withHeader('Origin', 'https://evil.example')
            ->withHeader('Referer', 'https://evil.example/')
            ->withBody((new StreamFactory())->createStream($body));
        foreach (array_filter($headers, static fn(string $value): bool => $value !== '') as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        parse_str($request->getUri()->getQuery(), $query);

        return $this->app()->http()->handle($request->withQueryParams($query));
    }
}
