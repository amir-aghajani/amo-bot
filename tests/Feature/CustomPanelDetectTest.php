<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Config\Repository as Config;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\Middleware\JsonBodyMiddleware;
use App\Core\Http\Middleware\LargeJsonBodyMiddleware;
use App\Core\Security\RateLimiter;
use App\Modules\Providers\Drivers\Custom\Detect\ApiDescription;
use App\Modules\Providers\Drivers\Custom\Detect\CustomDetect;
use App\Modules\Providers\Drivers\Custom\Detect\DescriptionFinder;
use App\Modules\Providers\Drivers\Custom\Detect\KnownPanels;
use App\Modules\Providers\Drivers\Custom\Detect\LiveChecks;
use App\Modules\Providers\Drivers\Custom\Detect\Operation;
use App\Modules\Providers\Drivers\Custom\Detect\ServerAddress;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Drivers\Custom\Recipe\Request;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Door\PanelBridge;
use App\Support\Persian;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\HttpTestCase;
use Tests\Support\FakeCustomPanel;
use Tests\Support\FakePackagePanel;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * «ساخت خودکار» of a «پنل سفارشی» recipe (`POST /servers/custom/detect`), the owner's alone: from an uploaded API
 * description, or one found at the panel's address — the fakes behind a web server that serves a description at a
 * well-known place, asked without any credential —; the address its paths are joined to suggested; the shop's own
 * connector named for a panel it speaks; the built recipe's reads tried on the panel — never a write: the fakes'
 * calls hold only the sign-in and GETs, no user made, nothing bought —, a guessed list corrected by the real answer;
 * refusals (no description, none found, a panel that does not answer, too large); secrets never in the answer.
 */
final class CustomPanelDetectTest extends HttpTestCase
{
    private const DOCUMENTS = __DIR__ . '/../Fixtures/custom-detect/';

    /** @var list<array{line: string, credentials: bool}> Every request the panel's host was sent: "METHOD URL", and whether it carried a credential */
    private array $sent = [];

    public function testAFileOfAPackagePanelBuildsItsRecipeAndItsReadsPassOnThePanelWithoutAWrite(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakePackagePanel::class);
        $this->serving($panel, []);

        $response = $this->postJson('/api/admin/servers/custom/detect', self::packageForm(['source' => 'file', 'document' => self::document('package-panel.yaml')]));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $detected = $this->decode($response);

        self::assertSame(['kind' => 'file', 'url' => null], $detected['source']);
        self::assertSame(['title' => 'Partner Sales API', 'version' => '3.4.0', 'standard' => 'OpenAPI 3.0.3'], $detected['panel']);
        self::assertNull($detected['connector'], 'no connector of the shop speaks it');
        self::assertSame('https://panel.example' . FakePackagePanel::BASE, $detected['address']['suggested'], "the description's server, under the address given");
        self::assertIsArray($detected['recipe']);
        self::assertNotSame([], $detected['findings']);
        self::assertStringNotContainsString(FakePackagePanel::TOKEN, (string) $response->getBody(), 'the token never comes back');

        // Tried at the suggested address (the same origin), reads alone — every one passed.
        self::assertIsArray($detected['checks']);
        self::assertSame(['test', 'list', 'packages', 'balance'], array_column($detected['checks'], 'step'));
        self::assertSame([true, true, true, true], array_column($detected['checks'], 'ok'), (string) json_encode($detected['checks'], JSON_UNESCAPED_UNICODE));
        self::assertStringStartsWith(Persian::digits(3) . ' پکیج خوانده شد', $detected['checks'][2]['note']);
        foreach ($this->sent as ['line' => $line]) {
            self::assertStringStartsWith('GET https://panel.example' . FakePackagePanel::BASE . '/', $line, 'every request a GET, under the suggested address');
        }
        self::assertNotSame([], $panel->calls);
        self::assertSame([], array_filter($panel->calls, static fn(string $call): bool => !str_starts_with($call, 'GET ')), 'no write: GETs alone');
        self::assertSame([0, []], [$panel->purchases(), $panel->clients], 'nothing bought, no user made');
    }

    public function testTheAddressSourceFindsTheDescriptionAtAWellKnownPlaceAskedWithoutCredentials(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $this->serving($panel, ['/openapi.json' => ['application/json', self::document('terms-panel.json')]]);

        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address']));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $detected = $this->decode($response);

        self::assertSame(['kind' => 'address', 'url' => 'https://panel.example/openapi.json'], $detected['source'], 'FastAPI\'s place, the first one asked');
        self::assertSame(['GET https://panel.example/openapi.json', false], [$this->sent[0]['line'], $this->sent[0]['credentials']], 'the description asked for first, without the sign-in');
        self::assertSame('OpenAPI 3.1.0', $detected['panel']['standard']);
        self::assertNull($detected['connector'], 'a Marzban-like API, but none of the shop\'s connectors by its own routes');
        self::assertNull($detected['address']['suggested'], 'no server in the description: its paths go under the address given');

        $body = (string) $response->getBody();
        foreach ([FakeCustomPanel::PASSWORD, FakeCustomPanel::TOKEN] as $secret) {
            self::assertStringNotContainsString($secret, $body, 'secrets never come back');
        }
        self::assertIsArray($detected['checks']);
        self::assertSame('sign_in', $detected['checks'][0]['step']);
        self::assertTrue($detected['checks'][0]['ok'], (string) json_encode($detected['checks'], JSON_UNESCAPED_UNICODE));
        self::assertSame('POST /api/admin/token', $detected['checks'][0]['request']);
        self::assertContains('list', array_column($detected['checks'], 'step'));
        self::assertReadOnly($panel);
    }

    public function testASwagger2DescriptionIsFoundUnderTheAddressesOwnPath(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $this->serving($panel, ['/api/swagger.json' => ['application/json', self::document('terms-panel-swagger2.json')]]);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address', 'base_url' => 'https://panel.example/api'])));

        self::assertSame('https://panel.example/api/swagger.json', $detected['source']['url'], 'under the address\'s own path first');
        self::assertSame('Swagger 2.0', $detected['panel']['standard']);
        self::assertNull($detected['address']['suggested'], 'its basePath is the address given');
        $places = DescriptionFinder::places('https://panel.example/api');
        $read = (int) array_search('https://panel.example/api/swagger.json', $places, true);
        self::assertSame(array_map(static fn(string $place): string => "GET {$place}", array_slice($places, 0, $read + 1)), array_slice(array_column($this->sent, 'line'), 0, $read + 1), 'each place in order until one was read');
        self::assertReadOnly($panel);
    }

    public function testAPackagePanelsDescriptionIsFoundAtItsOriginAndItsReadsTriedAtTheAddressGiven(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakePackagePanel::class);
        $this->serving($panel, ['/docs/api.json' => ['application/yaml', self::document('package-panel.yaml')]]);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::packageForm(['source' => 'address', 'base_url' => 'https://panel.example' . FakePackagePanel::BASE])));

        self::assertSame('https://panel.example/docs/api.json', $detected['source']['url'], "Scramble's place, at the origin once none under the address's path answered");
        self::assertNull($detected['address']['suggested'], 'its server is the address given');
        self::assertSame([true, true, true, true], array_column((array) $detected['checks'], 'ok'), (string) json_encode($detected['checks'], JSON_UNESCAPED_UNICODE));
        self::assertSame([], array_filter($panel->calls, static fn(string $call): bool => !str_starts_with($call, 'GET ')));
        self::assertSame([0, []], [$panel->purchases(), $panel->clients]);
    }

    public function testARedirectIsFollowedOnTheSameOriginAlone(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $this->serving($panel, [
            '/openapi.json' => ['redirect', 'https://elsewhere.example/openapi.json'],
            '/docs/api.json' => ['redirect', 'http://panel.example/files/description.json'],
            '/docs' => ['redirect', 'https://panel.example:8443/files/description.json'],
            '/docs.openapi' => ['redirect', 'https://someone:secret@panel.example/files/description.json'],
            '/files/description.json' => ['application/json', self::document('terms-panel.json')],
        ]);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address', 'check' => false])));

        self::assertSame('https://panel.example/files/description.json', $detected['source']['url'], 'no login in it');
        self::assertSame(
            ['GET https://panel.example/openapi.json', 'GET https://panel.example/docs/api.json', 'GET https://panel.example/docs', 'GET https://panel.example/docs.openapi', 'GET https://panel.example/files/description.json'],
            array_column($this->sent, 'line'),
            'never to another host, down to http, or to another port',
        );
    }

    public function testAPlaceIsFollowedThroughThreeRedirectsAndNoMore(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $description = ['application/json', self::document('terms-panel.json')];
        // The first place turns in a ring; the second is a hop too far; the third three hops away.
        $this->serving($panel, [
            '/openapi.json' => ['redirect', '/openapi.json'],
            '/docs/api.json' => ['redirect', '/far/1'],
            '/far/1' => ['redirect', '/far/2'],
            '/far/2' => ['redirect', '3'],
            '/far/3' => ['redirect', '/far/4'],
            '/far/4' => $description,
            '/docs' => ['redirect', '/near/1'],
            '/near/1' => ['redirect', '//panel.example/near/2'],
            '/near/2' => ['redirect', '/near/3'],
            '/near/3' => $description,
        ]);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address', 'check' => false])));

        self::assertSame('https://panel.example/near/3', $detected['source']['url']);
        $asked = array_map(static fn(array $sent): string => (string) parse_url(substr($sent['line'], 4), PHP_URL_PATH), $this->sent);
        self::assertSame([...array_fill(0, 4, '/openapi.json'), '/docs/api.json', '/far/1', '/far/2', '/far/3', '/docs', '/near/1', '/near/2', '/near/3'], $asked);
    }

    /** The search of every place ends within its own time, whatever each of them takes. */
    public function testASlowPanelsSearchEndsWithinItsTimeAndSaysSo(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $panel->takes = 7;
        $this->serving($panel, []);
        $start = now();

        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address']));

        self::assertSame(422, $response->getStatusCode());
        $message = $this->decode($response)['errors']['source'][0];
        self::assertStringContainsString('وقت جستجو (' . Persian::digits(DescriptionFinder::SECONDS) . ' ثانیه) تمام شد', $message);
        self::assertStringContainsString('در ' . Persian::digits(4) . ' جای معمول', $message, 'three of seven seconds, and a fourth cut short');
        self::assertSame(DescriptionFinder::SECONDS, (int) $start->diffInSeconds(now()));
    }

    public function testAnHttpAddressOnAnotherPortIsNeverFollowedToHttps(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $this->serving($panel, [
            '/openapi.json' => ['redirect', 'https://panel.example/files/description.json'],
            '/files/description.json' => ['application/json', self::document('terms-panel.json')],
        ]);

        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address', 'base_url' => 'http://panel.example:8080', 'check' => false]));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], array_filter(array_column($this->sent, 'line'), static fn(string $line): bool => str_starts_with($line, 'GET https:')), 'from port 8080, not up to https:443');
    }

    public function testAnHttpAddressIsFollowedUpToHttpsOnItsHost(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $this->serving($panel, [
            '/openapi.json' => ['redirect', 'https://panel.example/files/description.json'],
            '/files/description.json' => ['application/json', self::document('terms-panel.json')],
        ]);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address', 'base_url' => 'http://panel.example', 'check' => false])));

        self::assertSame('https://panel.example/files/description.json', $detected['source']['url']);
        self::assertSame(['GET http://panel.example/openapi.json', 'GET https://panel.example/files/description.json'], array_column($this->sent, 'line'));
    }

    public function testNothingFoundAtTheAddressIsRefusedSayingHowManyPlacesWereTried(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $this->serving($panel, []);

        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address', 'base_url' => 'https://panel.example/api']));

        self::assertSame(422, $response->getStatusCode());
        $message = $this->decode($response)['errors']['source'][0];
        $tried = count(DescriptionFinder::places('https://panel.example/api'));
        self::assertStringContainsString(Persian::digits($tried) . ' جای معمول', $message);
        self::assertStringContainsString('ورود به پنل می‌خواست', $message, 'the fake answers 401 to every place');
        self::assertCount($tried, $this->sent);
        self::assertSame([], array_filter($this->sent, static fn(array $sent): bool => $sent['credentials']), 'no place asked with a credential');
        self::assertSame([], $panel->users);
    }

    public function testAPanelThatDoesNotAnswerEndsTheSearchAtOnce(): void
    {
        $this->loginAsAdmin();
        $this->outgoingFake(FakeCustomPanel::class);
        $this->serving(static fn(RequestInterface $request): PromiseInterface => new RejectedPromise(new ConnectException('cURL error 7: Failed to connect to panel.example port 443 after 3 ms: Could not connect to server', $request)), []);

        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address']));

        self::assertSame(422, $response->getStatusCode());
        $message = $this->decode($response)['errors']['source'][0];
        self::assertStringStartsWith('پنل روی این آدرس و پورت پاسخ نمی‌دهد', $message, "the presenter's words, said once");
        self::assertStringEndsWith('را بارگذاری کنید.', $message);
        self::assertCount(1, $this->sent, 'one place, not every place after it');
    }

    public function testAPlaceThatTimesOutOnceAnotherAnsweredIsCountedAndTheSearchGoesOn(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $this->serving(static fn(RequestInterface $request, array $options): PromiseInterface => $request->getUri()->getPath() === '/docs/api.json'
            ? new RejectedPromise(new ConnectException('cURL error 28: Operation timed out after 8001 milliseconds with 0 bytes received', $request))
            : $panel($request, $options), ['/swagger.json' => ['application/json', self::document('terms-panel.json')]]);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address', 'check' => false])));
        self::assertSame('https://panel.example/swagger.json', $detected['source']['url'], 'the slow place passed, the search went on');

        // A first place that times out: the panel's words, without advice to raise a timeout the search does not use.
        $this->again();
        $this->serving(static fn(RequestInterface $request): PromiseInterface => new RejectedPromise(new ConnectException('cURL error 28: Operation timed out after 8001 milliseconds with 0 bytes received', $request)), []);
        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address']));
        $message = $this->decode($response)['errors']['source'][0];
        self::assertStringStartsWith('پنل به اولین درخواست به‌موقع جواب نداد', $message);
        self::assertStringNotContainsString('تایم‌اوت اتصال', $message);

        // Places that do not answer, counted in the refusal.
        $this->again();
        $this->serving(static fn(RequestInterface $request, array $options): PromiseInterface => $request->getUri()->getPath() === '/openapi.json'
            ? $panel($request, $options)
            : new RejectedPromise(new ConnectException('cURL error 28: Operation timed out after 8001 milliseconds with 0 bytes received', $request)), []);
        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address']));
        self::assertStringContainsString(Persian::digits(count(DescriptionFinder::PATHS) - 1) . ' جا به‌موقع جواب نداد', $this->decode($response)['errors']['source'][0]);
    }

    public function testAnAnswerPastTwoMegabytesIsNeverReadAsTheDescription(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $this->serving($panel, ['/openapi.json' => ['application/json', '{"openapi": "3.0.3", "x": "' . str_repeat('a', ApiDescription::MOST_BYTES) . '"}']]);

        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'address']));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('۲ مگابایت', $this->decode($response)['errors']['source'][0]);
    }

    public function testAFileThatIsNoDescriptionIsRefusedAndOnePastTheBodysLimitToo(): void
    {
        $this->loginAsAdmin();
        $this->outgoingFake(FakeCustomPanel::class);
        $this->serving(static fn(): PromiseInterface => self::fail('a refused file asks the panel nothing'), []);

        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => "name: a shopping list\nitems: [milk, bread]\n"]));
        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('document', $this->decode($response)['errors']);

        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => '  ']));
        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('document', $this->decode($response)['errors']);

        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'base_url' => '', 'document' => str_repeat('#', ApiDescription::MOST_BYTES + 1)]));
        self::assertSame(422, $response->getStatusCode(), 'past 2 MiB: refused by the detect, not by the body\'s limit');
        self::assertStringContainsString('۲ مگابایت', $this->decode($response)['errors']['document'][0]);

        // Past the route's 3 MiB, the body itself is refused.
        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => str_repeat('#', 3_200_000)]));
        self::assertSame(413, $response->getStatusCode());
    }

    public function testTheDetectAloneTakesABodyOfATwoMegabyteDescription(): void
    {
        $this->loginAsAdmin();
        $this->outgoingFake(FakeCustomPanel::class);
        $padded = json_decode(self::document('terms-panel.json'), true);
        self::assertIsArray($padded);
        $padded['info']['x-padding'] = str_repeat('a', 1_900_000);
        $document = (string) json_encode($padded);
        self::assertGreaterThan(JsonBodyMiddleware::MAX_BYTES, strlen($document));

        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'base_url' => '', 'document' => $document]));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertIsArray($this->decode($response)['recipe']);

        // Every other route keeps the shop's 1 MiB.
        $response = $this->unchecked()->postJson('/api/admin/servers/custom/try', self::termsForm(['request' => 'test', 'recipe' => [], 'padding' => $document]));
        self::assertSame(413, $response->getStatusCode());
    }

    public function testADescriptionWithoutUsersBuildsNoRecipeAndTriesNothing(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $this->serving($panel, []);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => self::document('no-users.json')])));

        self::assertNull($detected['recipe']);
        self::assertNull($detected['checks']);
        self::assertSame([], $this->sent);
    }

    public function testAFileWithoutAnAddressIsBuiltAndNothingIsTried(): void
    {
        $this->loginAsAdmin();
        $this->outgoingFake(FakeCustomPanel::class);
        $this->serving(static fn(): PromiseInterface => self::fail('no address: nothing is asked'), []);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'base_url' => '', 'document' => self::document('package-panel.yaml')])));

        self::assertIsArray($detected['recipe']);
        self::assertNull($detected['checks']);
        self::assertNull($detected['address']['suggested'], 'a relative server and no address to put it under');
        self::assertStringContainsString('/api/v1', $detected['address']['note']);
        self::assertContains('بررسی‌های پنل اجرا نشد: «آدرس پنل» داده نشده است.', $detected['notes']);
    }

    public function testChecksLeftOutTryNothingAndMissingCredentialsAreSaid(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakePackagePanel::class);
        $this->serving($panel, []);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::packageForm(['source' => 'file', 'document' => self::document('package-panel.yaml'), 'check' => false])));
        self::assertNull($detected['checks']);
        self::assertSame([], $this->sent);

        $this->again();
        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::packageForm(['source' => 'file', 'document' => self::document('package-panel.yaml'), 'api_token' => ''])));
        self::assertNull($detected['checks'], 'the token its sign-in needs is not in the form');
        self::assertSame([], $this->sent);
        self::assertNotSame([], array_filter($detected['notes'], static fn(string $note): bool => str_starts_with($note, 'بررسی‌های پنل اجرا نشد: ')));
    }

    public function testOneRunEveryTenSecondsPerAdminAndARefusedFormCostsNone(): void
    {
        $this->loginAsAdmin();
        $this->outgoingFake(FakeCustomPanel::class);
        $this->serving(static fn(): PromiseInterface => self::fail('nothing is asked'), []);

        self::assertSame(422, $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => '']))->getStatusCode());
        self::assertSame(422, $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'base_url' => '', 'document' => "name: a shopping list\n"]))->getStatusCode(), 'a file that is no description');
        self::assertSame(200, $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'base_url' => '', 'document' => self::document('terms-panel.json')]))->getStatusCode(), 'neither refusal counted a run');

        $response = $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'base_url' => '', 'document' => self::document('terms-panel.json')]));
        self::assertSame(429, $response->getStatusCode());
        self::assertNotSame('', $response->getHeaderLine('Retry-After'));
    }

    public function testOnlyTheOwnerHasIt(): void
    {
        self::assertSame(401, $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => self::document('terms-panel.json')]))->getStatusCode(), 'signed out');

        $this->telegram();
        $bot = $this->agentBot();
        $this->loginAsAgent($bot);
        self::assertSame(404, $this->postJson('/api/agent/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => self::document('terms-panel.json')]))->getStatusCode(), "not in an agent's panel at all");
        self::assertSame(401, $this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => self::document('terms-panel.json')]))->getStatusCode(), "an agent's session opens nothing of the owner's");

        $website = $this->website();
        $this->loginAsStaff($website, $this->customer());
        self::assertSame(404, $this->postJson($this->storeApi($website, '/admin/servers/custom/detect'), self::termsForm(['source' => 'file', 'document' => self::document('terms-panel.json')]))->getStatusCode(), "not among the website admins' operations");
    }

    public function testAnUnsureSignInIsSentNoCredentialAndNoCheckRuns(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $this->serving($panel, []);
        $user = ['type' => 'object', 'properties' => ['username' => ['type' => 'string'], 'status' => ['type' => 'string', 'enum' => ['active', 'disabled']]]];
        $answer = ['200' => ['description' => 'The user', 'content' => ['application/json' => ['schema' => $user]]]];
        $name = [['name' => 'username', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]];
        // Its password flow's token URL is where admins are made: the builder can only guess it is a sign-in.
        $document = (string) json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Guessing', 'version' => '1'],
            'components' => ['securitySchemes' => ['password' => ['type' => 'oauth2', 'flows' => ['password' => ['tokenUrl' => '/api/admin', 'scopes' => (object) []]]]]],
            'security' => [['password' => []]],
            'paths' => [
                '/api/admin' => ['post' => ['summary' => 'Create Admin', 'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['username' => ['type' => 'string'], 'password' => ['type' => 'string']]]]]], 'responses' => ['200' => ['description' => 'The admin made']]]],
                '/api/user' => ['post' => ['summary' => 'Add User', 'requestBody' => ['content' => ['application/json' => ['schema' => $user]]], 'responses' => $answer]],
                '/api/user/{username}' => [
                    'get' => ['summary' => 'Get User', 'parameters' => $name, 'responses' => $answer + ['404' => ['description' => 'User not found']]],
                    'put' => ['summary' => 'Modify User', 'parameters' => $name, 'requestBody' => ['content' => ['application/json' => ['schema' => $user]]], 'responses' => $answer],
                    'delete' => ['summary' => 'Remove User', 'parameters' => $name, 'responses' => ['200' => ['description' => 'Removed']]],
                ],
            ],
        ]);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => $document])));

        self::assertIsArray($detected['recipe']);
        self::assertNull($detected['checks']);
        self::assertNotSame([], array_filter($detected['notes'], static fn(string $note): bool => str_starts_with($note, 'بررسی‌های پنل اجرا نشد')));
        self::assertSame([], $this->sent, 'not a request: no username or password went anywhere');
    }

    public function testCheckIsABooleanAndABrokenBuildIsAPlainRefusal(): void
    {
        $this->loginAsAdmin();
        $this->outgoingFake(FakeCustomPanel::class);
        $response = $this->unchecked()->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => self::document('terms-panel.json'), 'check' => 'false']));
        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('check', $this->decode($response)['errors']);

        // A bug of the builder (or the reader) is logged and said in plain words: never a 500, and the wait given back.
        $logs = $this->logs();
        $detect = new CustomDetect(
            $this->service(ServerService::class),
            $this->service(DescriptionFinder::class),
            $this->service(KnownPanels::class),
            $this->service(LiveChecks::class),
            $this->service(RateLimiter::class),
            $this->service(LoggerInterface::class),
            static fn(): never => throw new \TypeError('a bug'),
        );
        $form = self::termsForm(['source' => 'file', 'base_url' => '', 'document' => self::document('terms-panel.json')]);
        foreach ([1, 2] as $run) {
            try {
                $detect->run($form, 'admin');
                self::fail('refused');
            } catch (ValidationException $e) {
                self::assertSame(['document' => [sprintf(CustomDetect::BROKEN, "\u{2068}API\u{2069}")]], $e->errors(), "run {$run}: no 429 either");
            }
        }
        self::assertTrue($logs->hasErrorThatContains('a bug'));
    }

    public function testAListCorrectedByTheRealAnswerLeavesNoFindingThatSaysOtherwise(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $this->serving(static fn(RequestInterface $request, array $options): PromiseInterface => $request->getUri()->getPath() === '/api/users'
            ? new FulfilledPromise(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['data' => [['username' => 'alice', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0, 'online_at' => null, 'subscription_url' => '/sub/x', 'links' => []]], 'count' => 1])))
            : $panel($request, $options), []);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => self::document('terms-panel.json')])));

        self::assertSame('data', $detected['recipe']['list']['items'] ?? null);
        $list = array_values(array_filter($detected['findings'], static fn(array $finding): bool => $finding['part'] === 'list' || str_starts_with($finding['part'], 'list.items')));
        self::assertSame([['list.items', 'guessed']], array_map(static fn(array $finding): array => [$finding['part'], $finding['state']], $list), 'the real answer\'s word alone');
    }

    public function testASignedOutBodyOfMegabytesIsNeverDecoded(): void
    {
        $body = '[' . implode(',', array_fill(0, 780_000, '[0]')) . ']';
        self::assertGreaterThan(JsonBodyMiddleware::MAX_BYTES * 2, strlen($body));

        [$response, $rise] = $this->sendRaw($body);

        self::assertSame(401, $response->getStatusCode());
        self::assertLessThan(48 * 1_048_576, $rise, sprintf('held to its size, never decoded: %.1f MB', $rise / 1_048_576));
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $decoded = json_decode($body, true);
        self::assertGreaterThan(2 * $rise, memory_get_peak_usage() - $before, 'what decoding it would have cost');
        unset($decoded);
    }

    public function testASignedInBodyOfNestedListsIsRefusedCheaplyOnBothDoors(): void
    {
        $this->loginAsAdmin();
        $body = '[' . implode(',', array_fill(0, 780_000, '[0]')) . ']';
        $nested = '{"driver":"custom","source":"file","document":' . $body . '}';
        foreach ([$body, $nested] as $sent) {
            [$response, $rise] = $this->sendRaw($sent);

            self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame(LargeJsonBodyMiddleware::NOT_FLAT, $this->decode($response)['message']);
            self::assertLessThan(48 * 1_048_576, $rise, sprintf('refused before it was built: %.1f MB', $rise / 1_048_576));
        }

        // The bot's door: the same refusal for anything but a flat form.
        $seat = $this->ownersSeat();
        try {
            $this->service(PanelBridge::class)->for($seat)->post('/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => ['a' => ['b' => 1]]]));
            self::fail('refused');
        } catch (ApiRefusal $e) {
            self::assertSame([422, LargeJsonBodyMiddleware::NOT_FLAT], [$e->status, $e->getMessage()]);
        }
    }

    public function testTheBotsDoorTakesTheLargeBodyTooDecodedInside(): void
    {
        $this->loginAsAdmin();
        $this->outgoingFake(FakeCustomPanel::class);
        $seat = $this->ownersSeat();
        $padded = json_decode(self::document('terms-panel.json'), true);
        self::assertIsArray($padded);
        $padded['info']['x-padding'] = str_repeat('a', 1_900_000);

        $detected = $this->service(PanelBridge::class)->for($seat)->post('/servers/custom/detect', self::termsForm(['source' => 'file', 'base_url' => '', 'document' => (string) json_encode($padded)]));

        self::assertIsArray($detected['recipe'] ?? null);
    }

    public function testDescriptionsThatOnlyLookLikeAPanelNameNoConnector(): void
    {
        $known = $this->service(KnownPanels::class);
        $shaped = static fn(string $title, array $paths): ApiDescription => ApiDescription::read((string) json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => $title, 'version' => '1'],
            'paths' => array_fill_keys($paths, ['get' => ['responses' => ['200' => ['description' => 'ok']]]]),
        ]));

        foreach ([
            'a title alone' => $shaped('Marzban Reseller Bot API', ['/api/users', '/api/user/{username}']),
            'another title alone' => $shaped("Rebecca's VPN store", ['/products', '/orders']),
            'two client routes' => $shaped('Shop', ['/v1/clients/lookup', '/v1/clients/search']),
            'three subscription routes' => $shaped('Shop', ['/api/admins/token', '/api/services', '/api/subscriptions/{id}/links']),
            'two panel routes' => $shaped('Shop', ['/panel/info', '/users/bulk/{x}']),
        ] as $case => $description) {
            self::assertNull($known->recognize($description), $case);
        }
    }

    /**
     * A fork is told from the panel it came from by what only it has: F-UI's one route beside S-UI's. A description's
     * paths are compared in lower case (Operation::shape()), so every sign is written so — one that is not never holds.
     */
    public function testAForkIsToldFromThePanelItCameFromAndEverySignIsWrittenAsPathsAreCompared(): void
    {
        $known = $this->service(KnownPanels::class);
        self::assertInstanceOf(KnownPanels::class, $known);
        $described = static fn(string $title, array $paths): ApiDescription => ApiDescription::read((string) json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => $title, 'version' => '1'],
            'paths' => array_fill_keys($paths, ['get' => ['responses' => ['200' => ['description' => 'ok']]]]),
        ]));
        $sUi = ['/apiv2/save', '/apiv2/clients', '/apiv2/inbounds'];

        self::assertSame('f-ui', $known->recognize($described('F-UI API', [...$sUi, '/api/fuiIran']))['key'] ?? null, 'as F-UI writes the route, capitals and all');
        self::assertSame('f-ui', $known->recognize($described('Panel', [...$sUi, '/api/fuiIran']))['key'] ?? null, 'by its route alone, whatever the title');
        self::assertSame('s-ui', $known->recognize($described('S-UI API', $sUi))['key'] ?? null, 'without it, S-UI');

        foreach ((new \ReflectionClassConstant(KnownPanels::class, 'SIGNS'))->getValue() as [$key, , $signs]) {
            foreach ($signs as $sign) {
                self::assertSame(Operation::shape($sign), $sign, "{$key}: {$sign}");
            }
        }
    }

    public function testEveryRealPanelsDescriptionNamesItsConnectorAndADescribedPanelNone(): void
    {
        $known = $this->service(KnownPanels::class);
        self::assertInstanceOf(KnownPanels::class, $known);
        $expected = ['3x-ui' => '3x-ui', 'eylandoo' => 'eylandoo', 'guard' => 'guard', 'marzban' => 'marzban', 'marzneshin' => 'marzneshin', 'nxpanel' => 'nxpanel', 'rebecca' => 'rebecca', 'remnawave' => 'remnawave', 'vpn-ui' => 'vpn-ui', 'w-ui' => 'w-ui', 'wg-easy' => 'wg-easy', 'wgdashboard' => 'wgdashboard', 'x-panel' => 'x-panel', 'zagros' => 'zagros'];
        foreach ($expected as $file => $key) {
            $connector = $known->recognize(ApiDescription::read((string) file_get_contents(__DIR__ . "/../Fixtures/{$file}-openapi.json")));
            self::assertSame($key, $connector['key'] ?? null, $file);
            self::assertNotSame('', $connector['label'] ?? '', $file);
        }
        // Marzneshin is Marzban's fork and signs in where Guard does: their routes alone tell the three apart.
        foreach (['marzban', 'marzneshin', 'guard'] as $key) {
            $document = json_decode((string) file_get_contents(__DIR__ . "/../Fixtures/{$key}-openapi.json"), true);
            $document['info']['title'] = 'Panel';
            self::assertSame($key, $known->recognize(ApiDescription::read((string) json_encode($document)))['key'] ?? null, "{$key}, untitled");
        }
        self::assertSame(['key' => 'marzban', 'label' => 'Marzban'], $known->recognize(ApiDescription::read((string) file_get_contents(__DIR__ . '/../Fixtures/marzban-openapi.json'))), "the driver's own label");
        foreach (['terms-panel.json', 'terms-panel-swagger2.json', 'package-panel.yaml', 'no-users.json'] as $file) {
            self::assertNull($known->recognize(ApiDescription::read(self::document($file))), $file);
        }
    }

    public function testAKnownPanelsFileSaysItsConnectorAndIsBuiltAndCheckedAllTheSame(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => (string) file_get_contents(__DIR__ . '/../Fixtures/marzban-openapi.json')])));

        self::assertSame(['key' => 'marzban', 'label' => 'Marzban'], $detected['connector']);
        self::assertIsArray($detected['recipe'], 'recognition never stops the build');
        self::assertIsArray($detected['checks'], 'nor the checks');
        self::assertSame(['sign_in', true], [$detected['checks'][0]['step'], $detected['checks'][0]['ok']], (string) json_encode($detected['checks'], JSON_UNESCAPED_UNICODE));
        self::assertReadOnly($panel);
    }

    public function testASwagger2FilesAddressEndsInItsBasePathAndItsReadsAreTriedThere(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['source' => 'file', 'document' => self::document('terms-panel-swagger2.json')])));

        self::assertSame('https://panel.example/api', $detected['address']['suggested']);
        self::assertIsArray($detected['checks']);
        self::assertSame(['sign_in', 'POST /admin/token'], [$detected['checks'][0]['step'], $detected['checks'][0]['request']], 'under the suggested address');
        self::assertTrue($detected['checks'][0]['ok'], (string) json_encode($detected['checks'], JSON_UNESCAPED_UNICODE));
        self::assertReadOnly($panel);
    }

    public function testThePanelsWordsAreShownWithTheSecretsMasked(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakePackagePanel::class);
        $this->serving(static function (RequestInterface $request, array $options) use ($panel): PromiseInterface {
            // A panel that writes the token it was sent into its refusal, and into a package's title.
            if (str_ends_with($request->getUri()->getPath(), '/seller/balance')) {
                return new FulfilledPromise(new Response(500, ['Content-Type' => 'application/json'], (string) json_encode(['message' => 'Refused: ' . $request->getHeaderLine('Authorization')])));
            }
            if (str_ends_with($request->getUri()->getPath(), '/clients/get-enabled-plans')) {
                $plans = json_decode((string) $panel($request, $options)->wait()->getBody(), true);
                self::assertIsArray($plans);
                $plans['plans'][0]['title'] = 'For ' . $request->getHeaderLine('Authorization');

                return new FulfilledPromise(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($plans)));
            }

            return $panel($request, $options);
        }, []);

        $response = $this->postJson('/api/admin/servers/custom/detect', self::packageForm(['source' => 'file', 'document' => self::document('package-panel.yaml')]));

        self::assertStringNotContainsString(FakePackagePanel::TOKEN, (string) $response->getBody());
        $balance = array_values(array_filter((array) $this->decode($response)['checks'], static fn(array $check): bool => $check['step'] === 'balance'))[0] ?? self::fail('the balance was checked');
        self::assertFalse($balance['ok']);
        self::assertStringContainsString('Bearer ••••', (string) $balance['excerpt']);
        self::assertStringContainsString('••••', $balance['note']);
        $packages = array_values(array_filter((array) $this->decode($response)['checks'], static fn(array $check): bool => $check['step'] === 'packages'))[0] ?? self::fail('the packages were read');
        self::assertStringContainsString('For Bearer ••••', $packages['note'], "the panel's words in a note, masked too");
    }

    public function testASecretWrittenBackEncodedOrAsAKeyIsMaskedInATryAndADetect(): void
    {
        $this->loginAsAdmin();
        $token = 'k/9+z q&x=1';
        $forms = [$token, rawurlencode($token), urlencode($token), str_replace('/', '\\/', $token), htmlspecialchars($token, ENT_QUOTES), base64_encode($token)];
        $this->outgoingFake(FakePackagePanel::class);
        // A panel that writes the token it was sent back: URL-encoded, JSON-escaped in a page, as an object's key.
        $this->serving(static function (RequestInterface $request) use ($token): PromiseInterface {
            $sent = substr($request->getHeaderLine('Authorization'), 7);
            self::assertSame($token, $sent);

            return new FulfilledPromise(str_ends_with($request->getUri()->getPath(), '/seller/balance')
                ? new Response(500, ['Content-Type' => 'text/html'], '<pre>{"key":"' . str_replace('/', '\\/', $sent) . '"} sent ' . rawurlencode($sent) . ' or ' . urlencode($sent) . ' as ' . htmlspecialchars($sent, ENT_QUOTES) . ' (' . base64_encode($sent) . ')</pre>')
                : new Response(500, ['Content-Type' => 'application/json'], (string) json_encode([$sent => 'is not allowed', 'message' => 'saw ' . rawurlencode($sent) . ' and ' . urlencode($sent)])));
        }, []);
        $shows = static function (string $text) use ($forms): bool {
            foreach ($forms as $form) {
                if (str_contains($text, $form)) {
                    return true;
                }
            }

            return false;
        };

        $tried = $this->decode($this->postJson('/api/admin/servers/custom/try', self::packageForm(['base_url' => 'https://panel.example/api/v1', 'api_token' => $token, 'recipe' => RecipeTest::packagePanel(), 'request' => 'packages'])))['step'];
        self::assertFalse($tried['ok']);
        self::assertFalse($shows((string) $tried['answer']) || $shows((string) $tried['problem']), (string) $tried['answer']);
        self::assertStringContainsString('"••••":"is not allowed"', (string) $tried['answer'], 'the key masked');

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::packageForm(['source' => 'file', 'api_token' => $token, 'document' => self::document('package-panel.yaml')])));
        self::assertNotSame([], (array) $detected['checks']);
        foreach ((array) $detected['checks'] as $check) {
            self::assertFalse($shows($check['note']) || $shows((string) $check['excerpt']), $check['step'] . ': ' . $check['note'] . ' ' . $check['excerpt']);
        }

        // A username and password quoted back as the Basic header they make, after a sign-in by password.
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $basic = base64_encode(FakeCustomPanel::USERNAME . ':' . FakeCustomPanel::PASSWORD);
        $this->serving(static fn(RequestInterface $request, array $options): PromiseInterface => $request->getUri()->getPath() === '/api/users'
            ? new FulfilledPromise(new Response(500, ['Content-Type' => 'text/plain'], "Expected Authorization: Basic {$basic}"))
            : $panel($request, $options), []);
        $list = $this->checks(self::termsForm(), RecipeTest::marzban())['checks'][2] ?? self::fail('the list was checked');
        self::assertFalse($list['ok']);
        self::assertStringNotContainsString($basic, $list['note'] . $list['excerpt']);
        self::assertStringContainsString('Basic ••••', (string) $list['excerpt']);
    }

    public function testASavedServersKeptPasswordSignsInForTheChecks(): void
    {
        $this->loginAsAdmin();
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $created = $this->decode($this->postJson('/api/admin/servers', self::termsForm(['name' => 'Custom', 'recipe' => RecipeTest::marzban(), 'is_active' => true, 'delivery' => 'subscription'])));
        $panel->calls = [];

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', self::termsForm(['id' => $created['server']['id'], 'password' => '', 'source' => 'file', 'document' => self::document('terms-panel.json')])));

        self::assertSame(['sign_in', true], [$detected['checks'][0]['step'] ?? null, $detected['checks'][0]['ok'] ?? null], 'the stored password, blank in the form');
        self::assertReadOnly($panel);
    }

    /**
     * The acceptance: a recipe built from a description, as it came — its address the suggested one —, passes a full
     * test run on the panel it describes.
     */
    #[DataProvider('described')]
    public function testABuiltRecipePassesTheFullTestRunOnItsPanel(string $file): void
    {
        $this->loginAsAdmin();
        $packaged = $file === 'package-panel.yaml';
        $panel = $packaged ? $this->outgoingFake(FakePackagePanel::class) : $this->outgoingFake(FakeCustomPanel::class);
        $form = $packaged ? self::packageForm() : self::termsForm();

        $detected = $this->decode($this->postJson('/api/admin/servers/custom/detect', $form + ['source' => 'file', 'document' => self::document($file)]));
        self::assertIsArray($detected['recipe']);
        self::assertSame([], array_filter((array) $detected['checks'], static fn(array $check): bool => !$check['ok']), 'every read passed');

        $run = $this->postJson('/api/admin/servers/custom/trial', ['base_url' => $detected['address']['suggested'] ?? $form['base_url'], 'recipe' => $detected['recipe']] + $form + [
            'name' => 'Built', 'is_active' => true, 'delivery' => 'subscription',
        ] + ($packaged ? ['package' => FakePackagePanel::PLAN_15, 'confirm_cost' => true] : []));
        self::assertSame(200, $run->getStatusCode(), (string) $run->getBody());
        $steps = $this->decode($run)['steps'];
        self::assertTrue($this->decode($run)['ok'], (string) json_encode(array_filter($steps, static fn(array $step): bool => !$step['ok'] && !$step['skipped']), JSON_UNESCAPED_UNICODE));
        if ($panel instanceof FakeCustomPanel) {
            self::assertSame([], $panel->users, 'the test user deleted');
        }
    }

    /** @return array<string, array{string}> */
    public static function described(): array
    {
        return ['a package panel (YAML)' => ['package-panel.yaml'], 'a terms panel (OpenAPI 3.1)' => ['terms-panel.json'], 'a terms panel (Swagger 2.0)' => ['terms-panel-swagger2.json']];
    }

    /**
     * @param list<string> $servers
     * @param list<string> $paths
     */
    #[DataProvider('addresses')]
    public function testTheAddressIsTheDescriptionsServer(?string $given, array $servers, array $paths, ?string $foundAt, ?string $suggested): void
    {
        $address = ServerAddress::suggest($given, $servers, $paths, $foundAt);

        self::assertSame($suggested, $address['suggested']);
        self::assertNotSame('', $address['note']);
    }

    /** @return array<string, array{string|null, list<string>, list<string>, string|null, string|null}> */
    public static function addresses(): array
    {
        $paths = ['/api/users', '/api/user/{username}'];

        return [
            'no server: the address given stays' => ['https://panel.example', [], $paths, 'https://panel.example/openapi.json', null],
            'no server, paths carrying the given path: its origin' => ['https://panel.example/api', [], $paths, null, 'https://panel.example'],
            'no server, no address' => [null, [], $paths, null, null],
            'the root, relative, the paths carrying the typed path' => ['https://panel.example/api/v1', ['/'], ['/api/v1/users'], 'https://panel.example/openapi.json', 'https://panel.example'],
            'the root found under a typed path, the paths without it: the typed path stays' => ['https://panel.example/api/v1', ['/'], ['/users'], 'https://panel.example/api/v1/openapi.json', null],
            'a server path going on from the typed one' => ['https://panel.example/api', ['/api/v1'], $paths, null, 'https://panel.example/api/v1'],
            'another host and a typed path: the typed path stays' => ['https://panel.example/api/v1', ['https://api.vendor.example/external/v1'], ['/clients'], null, null],
            'a path, relative to where it was found' => ['https://panel.example', ['/ExamplePanelPath01'], $paths, 'https://panel.example/openapi.json', 'https://panel.example/ExamplePanelPath01'],
            'a path, relative to the address given' => ['https://panel.example', ['/api/v1'], $paths, null, 'https://panel.example/api/v1'],
            'a path without its slash, relative to the folder' => ['https://panel.example', ['v2'], $paths, 'https://panel.example/api/openapi.json', 'https://panel.example/api/v2'],
            'absolute, the same origin' => ['https://panel.example', ['https://panel.example/api/'], $paths, null, 'https://panel.example/api'],
            'the default port written: the same origin' => ['https://panel.example', ['https://panel.example:443/api'], $paths, null, 'https://panel.example/api'],
            'another port: the given origin keeps' => ['https://panel.example', ['https://panel.example:8443/api/'], $paths, null, 'https://panel.example/api'],
            'http for an https address: https keeps' => ['https://panel.example', ['http://panel.example/api'], $paths, null, 'https://panel.example/api'],
            'the first server not on a developer\'s machine' => ['https://panel.example', ['http://localhost:8000/api', 'https://panel.example/v2'], $paths, null, 'https://panel.example/v2'],
            'a path without its slash, an uploaded file: under the origin' => ['https://panel.example', ['api/v1'], $paths, null, 'https://panel.example/api/v1'],
            'a path without its slash, an uploaded file: never doubled' => ['https://panel.example/api/v1', ['api/v1'], ['/users'], null, null],
            'a backslash in the path: none' => ['https://panel.example', ['/\\evil.example/api'], $paths, null, null],
            'an @ in the path: none' => ['https://panel.example', ['/@evil.example/api'], $paths, null, null],
            'an @ in a relative path: none' => ['https://panel.example', ['@evil.example/api'], $paths, null, null],
            'a backslash before an @: none' => ['https://panel.example', ['https://panel.example\\@evil.example/api'], $paths, null, null],
            'absolute, another host: the given host keeps, with its path' => ['https://panel.example', ['https://api.vendor.example/v1'], $paths, null, 'https://panel.example/v1'],
            'localhost, the given host keeps' => ['https://panel.example', ['http://localhost:8000/api'], $paths, null, 'https://panel.example/api'],
            'localhost without an address: none' => [null, ['http://localhost:8000/api'], $paths, null, null],
            'absolute without an address' => [null, ['https://panel.example/api/v1/'], $paths, null, 'https://panel.example/api/v1'],
            'templated: none' => ['https://panel.example', ['{scheme}://{host}/api'], $paths, null, null],
            'a trailing slash, already the address' => ['https://panel.example/api/v1/', ['https://PANEL.example/api/v1/'], $paths, null, null],
            'relative, no address, no base' => [null, ['/api/v1'], $paths, null, null],
            'a host without a scheme: the address\'s' => ['http://panel.example', ['//panel.example/api'], $paths, null, 'http://panel.example/api'],
            'a host without a scheme, another host' => ['https://panel.example', ['//api.vendor.example/v2'], $paths, null, 'https://panel.example/v2'],
            'a host without a scheme, no address: https' => [null, ['//panel.example/api'], $paths, null, 'https://panel.example/api'],
        ];
    }

    public function testTheReadsOfAHandWrittenRecipePassOnItsPanelAndNothingIsWritten(): void
    {
        $panel = $this->outgoingFake(FakeCustomPanel::class);

        $run = $this->checks(self::termsForm(), RecipeTest::marzban());

        self::assertSame(['sign_in', 'test', 'list'], array_column((array) $run['checks'], 'step'));
        self::assertSame([true, true, true], array_column((array) $run['checks'], 'ok'), (string) json_encode($run['checks'], JSON_UNESCAPED_UNICODE));
        self::assertSame(['POST /api/admin/token', 'GET /api/users'], [$run['checks'][0]['request'] ?? null, explode('?', (string) ($run['checks'][2]['request'] ?? ''))[0]]);
        self::assertStringStartsWith('GET /api/user/amonone', (string) $run['checks'][1]['request'], 'the get of a made-up name');
        self::assertSame(404, $run['checks'][1]['status']);
        self::assertSame(RecipeTest::marzban(), $run['recipe'], 'nothing to correct');
        self::assertSame([], $run['findings']);
        self::assertReadOnly($panel);
    }

    public function testAPackagePanelsReadsPassAndNothingIsBought(): void
    {
        $panel = $this->outgoingFake(FakePackagePanel::class);

        $run = $this->checks(self::packageForm(['base_url' => 'https://panel.example' . FakePackagePanel::BASE]), RecipeTest::packagePanel());

        self::assertSame(['test', 'list', 'packages', 'balance'], array_column((array) $run['checks'], 'step'));
        self::assertSame([true, true, true, true], array_column((array) $run['checks'], 'ok'), (string) json_encode($run['checks'], JSON_UNESCAPED_UNICODE));
        self::assertStringContainsString('(1x) 15GB-1M + 3D', $run['checks'][2]['note']);
        self::assertStringStartsWith('اعتبار مانده: ', $run['checks'][3]['note']);
        self::assertSame([], array_filter($panel->calls, static fn(string $call): bool => !str_starts_with($call, 'GET ')));
        self::assertSame([0, []], [$panel->purchases(), $panel->clients]);
    }

    public function testARealAnswerCorrectsAGuessedListAndItsTotal(): void
    {
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $panel->users['alice'] = ['id' => 1, 'username' => 'alice', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0];
        $recipe = RecipeTest::marzban();
        $recipe['list'] = ['items' => 'data', 'total' => 'count'];

        $run = $this->checks(self::termsForm(), $recipe);

        self::assertTrue($run['checks'][2]['ok'] ?? false, (string) json_encode($run['checks'], JSON_UNESCAPED_UNICODE));
        self::assertSame(['items' => 'users', 'total' => 'total'], $run['recipe']['list'], 'the one list whose first item has a user\'s name');
        self::assertSame([['list.items', 'guessed', 'GET /api/users'], ['list.total', 'guessed', 'GET /api/users']], array_map(static fn(array $finding): array => [$finding['part'], $finding['state'], $finding['source']], $run['findings']));
        self::assertReadOnly($panel, ['alice']);

        // A package panel's catalogue: the packages where the list holds a package's key.
        $packaged = $this->outgoingFake(FakePackagePanel::class);
        $recipe = RecipeTest::packagePanel();
        $recipe['packages']['items'] = 'items';
        $run = $this->checks(self::packageForm(['base_url' => 'https://panel.example' . FakePackagePanel::BASE]), $recipe);
        self::assertSame('plans', $run['recipe']['packages']['items']);
        self::assertSame(['packages.items'], array_column($run['findings'], 'part'));
        self::assertSame(0, $packaged->purchases());
    }

    public function testAnEmptyListIsNeverAPlaceAndANullOneIsEmpty(): void
    {
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $answer = ['users' => null, 'admins' => [['username' => 'root']], 'errors' => []];
        $this->serving(static function (RequestInterface $request, array $options) use ($panel, &$answer): PromiseInterface {
            return $request->getUri()->getPath() === '/api/users'
                ? new FulfilledPromise(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($answer)))
                : $panel($request, $options);
        }, []);

        // Where the recipe says, a null is an empty list (a Go panel's): read so, nothing corrected.
        $run = $this->checks(self::termsForm(), RecipeTest::marzban());
        self::assertTrue($run['checks'][2]['ok'] ?? false, (string) json_encode($run['checks'], JSON_UNESCAPED_UNICODE));
        self::assertSame([], $run['findings']);

        // Where the recipe says, a false, a blank or a list of numbers is no list of users — and no reason to look elsewhere.
        foreach ([false, '', [1, 2]] as $odd) {
            $answer['users'] = $odd;
            $run = $this->checks(self::termsForm(), RecipeTest::marzban());
            self::assertFalse($run['checks'][2]['ok'] ?? true, (string) json_encode($odd));
            self::assertSame(['users', []], [$run['recipe']['list']['items'], $run['findings']], 'never corrected to the admins');
        }
        $answer['users'] = null;

        // A list whose items lack what the recipe reads of a user is no list of users: a slim one is never taken.
        $answer = ['admins' => [['username' => 'root']]];
        $run = $this->checks(self::termsForm(), $recipe = ['list' => ['items' => 'data', 'total' => 'total']] + RecipeTest::marzban());
        self::assertFalse($run['checks'][2]['ok'] ?? true);
        self::assertSame(['data', []], [$run['recipe']['list']['items'], $run['findings']]);
        $answer = ['admins' => [['username' => 'root']], 'data' => [['username' => 'alice', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0, 'status' => 'active']]];
        $run = $this->checks(self::termsForm(), $recipe);
        self::assertSame('data', $run['recipe']['list']['items'], 'the one holding every value the recipe reads');
        self::assertTrue($run['checks'][2]['ok'] ?? false);
        $answer = ['users' => null, 'admins' => [['username' => 'root']], 'errors' => []];

        // Elsewhere, no list without a user's name is taken for the users, nor an empty one.
        $recipe = RecipeTest::marzban();
        $recipe['list']['items'] = 'data';
        $recipe['user']['name'] = 'name';
        $run = $this->checks(self::termsForm(), $recipe);
        self::assertFalse($run['checks'][2]['ok'] ?? true);
        self::assertSame('data', $run['recipe']['list']['items']);
        self::assertSame([], $run['findings']);
    }

    public function testAReadTheDescriptionCallsAWriteIsNeverSent(): void
    {
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $recipe = RecipeTest::marzban();
        $none = ['type' => 'none', 'json' => '', 'form' => []];
        // A credit read that recharges, a catalogue that applies a discount — by their paths —, and a list the
        // description names a delete of everything.
        $recipe['requests']['balance'] = ['method' => 'GET', 'path' => '/api/wallet/recharge', 'query' => [], 'headers' => [], 'body' => $none];
        $recipe['balance'] = ['available' => 'balance'];
        $recipe['requests']['packages'] = ['method' => 'GET', 'path' => '/products/apply-discount', 'query' => [], 'headers' => [], 'body' => $none];
        $recipe['packages'] = ['items' => 'products', 'key' => 'id', 'title' => 'name', 'traffic' => ['path' => 'gb', 'unit' => 'gb'], 'unlimited' => [], 'days' => 'days'];
        $operations = [self::operation('GET', '/api/users', 'delete_all_users', 'Users')];

        $run = $this->service(LiveChecks::class)->run($this->draft(self::termsForm()), $recipe, $operations);

        self::assertSame(['sign_in', 'test'], array_column((array) $run['checks'], 'step'), 'the list, the packages and the credit passed over');
        self::assertCount(3, $run['notes']);
        self::assertSame([], array_filter($panel->calls, static fn(string $call): bool => in_array($call, ['GET /api/users', 'GET /api/wallet/recharge', 'GET /products/apply-discount'], true)));
        self::assertReadOnly($panel);

        // A sign-in the description calls the making of an admin: no credential sent at all.
        $panel->calls = [];
        $run = $this->service(LiveChecks::class)->run($this->draft(self::termsForm()), RecipeTest::marzban(), [self::operation('POST', '/api/admin/token', null, 'Create Admin')]);
        self::assertNull($run['checks']);
        self::assertSame([], $panel->calls);
        self::assertTrue(LiveChecks::mayTry(
            Request::read(['method' => 'POST', 'path' => '/api/admin/token', 'query' => [], 'headers' => [], 'body' => $none], 'login', new Problems()) ?? self::fail('a request'),
            [],
            [self::operation('POST', '/api/admin/token', 'createAccessToken', 'Create an access token')],
            signIn: true,
        ), "a sign-in's words may name a write beside a sign-in");
    }

    public function testAReadThatMayWriteIsNeverSent(): void
    {
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $recipe = RecipeTest::marzban();
        // A "test" the builder took for one, sent as a POST; a "list" whose path does something.
        $recipe['requests']['test'] = ['method' => 'POST', 'path' => '/api/core/restart', 'query' => [], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $recipe['requests']['list']['path'] = '/api/users/reset';

        $run = $this->checks(self::termsForm(), $recipe);

        self::assertSame(['sign_in', 'test'], array_column((array) $run['checks'], 'step'), 'the list passed over');
        self::assertTrue($run['checks'][1]['ok'], 'the test by the get of a made-up name instead');
        self::assertCount(2, $run['notes']);
        self::assertSame([], array_filter($panel->calls, static fn(string $call): bool => str_contains($call, 'restart') || str_contains($call, 'reset')));
        self::assertReadOnly($panel);

        $read = static fn(string $method, string $path, array $query = []): Request => Request::read(['method' => $method, 'path' => $path, 'query' => $query, 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]], 'list', new Problems()) ?? self::fail('a request');
        $writes = ['requests' => ['delete' => ['method' => 'GET', 'path' => '/clients/remove']]];
        self::assertTrue(LiveChecks::mayTry($read('GET', '/clients/get-enabled-plans'), $writes));
        self::assertFalse(LiveChecks::mayTry($read('POST', '/clients'), $writes), 'a POST');
        self::assertFalse(LiveChecks::mayTry($read('GET', '/clients/remove'), $writes), "one of the recipe's writes");
        self::assertFalse(LiveChecks::mayTry($read('GET', '/clients/deleteAll'), $writes), 'a write by its words');
        self::assertTrue(LiveChecks::mayTry($read('GET', '/clients', [['orderBy', 'name']]), $writes), "a query's names are no words of a write");
        self::assertFalse(LiveChecks::mayTry($read('GET', '/clients', [['action', 'remove']]), $writes), 'but its values are');
        self::assertTrue(LiveChecks::mayTry($read('POST', '/api/admin/token'), $writes, signIn: true), 'the sign-in, as it is sent');
        self::assertFalse(LiveChecks::mayTry($read('POST', '/clients/store'), ['requests' => ['create' => ['method' => 'POST', 'path' => '/clients/store']]], signIn: true), 'a sign-in that is the create');
    }

    /**
     * `$body` posted to the detect as it is, and how many bytes of memory answering it took at the most.
     *
     * @return array{ResponseInterface, int}
     */
    private function sendRaw(string $body): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/api/admin/servers/custom/detect')
            ->withHeader('Accept', 'application/json')
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Content-Length', (string) strlen($body))
            ->withBody((new StreamFactory())->createStream($body));

        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $response = $this->app()->http()->handle($request);

        return [$response, memory_get_peak_usage() - $before];
    }

    /** The owner's seat in the bot, taken by their link. */
    private function ownersSeat(): AdminSeat
    {
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $owner = $this->customer(['telegram_id' => 7001, 'first_name' => 'Amir']);
        $this->linkOwner(7001);

        return $this->service(AdminSeats::class)->of($owner) ?? self::fail('no seat');
    }

    /**
     * The checks of `$recipe` on the draft `$form` describes, run as the detect runs them.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $recipe
     * @return array{checks: list<array<string, mixed>>|null, recipe: array<string, mixed>, findings: list<array<string, mixed>>, notes: list<string>}
     */
    private function checks(array $form, array $recipe): array
    {
        return $this->service(LiveChecks::class)->run($this->draft($form), $recipe);
    }

    /**
     * The draft server `$form` describes, its connection checked as the detect checks it.
     *
     * @param array<string, mixed> $form
     */
    private function draft(array $form): Server
    {
        return $this->service(ServerService::class)->draft($form, whole: false, skip: ['recipe']);
    }

    /** An operation of a description, as the reader gives it: its method, path, name and summary. */
    private static function operation(string $method, string $path, ?string $operationId, string $summary): Operation
    {
        return new Operation($method, $path, $operationId, $summary, '', [], [], null, [], null, false);
    }

    /**
     * The panel `$panel` (a fake's handler) behind a web server that also serves `$documents` (by path: their type and
     * text, or `redirect` and where to), every request noted — a description's asked for without any credential.
     *
     * @param callable(RequestInterface, array<string, mixed>): PromiseInterface $panel
     * @param array<string, array{string, string}> $documents
     */
    private function serving(callable $panel, array $documents): void
    {
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler(function (RequestInterface $request, array $options) use ($panel, $documents): PromiseInterface {
            $credentials = $request->getHeaderLine('Authorization') !== '' || $request->getHeaderLine('Cookie') !== '';
            $this->sent[] = ['line' => $request->getMethod() . ' ' . $request->getUri(), 'credentials' => $credentials];
            $document = $documents[$request->getUri()->getPath()] ?? null;
            if ($request->getMethod() === 'GET' && $document !== null) {
                self::assertFalse($credentials, 'a description is asked for without a credential');
                self::assertSame([false, 'identity'], [$options['decode_content'] ?? null, $request->getHeaderLine('Accept-Encoding')], 'an answer read as it came, never inflated');

                return new FulfilledPromise($document[0] === 'redirect' ? new Response(302, ['Location' => $document[1]]) : new Response(200, ['Content-Type' => $document[0]], $document[1]));
            }

            return $panel($request, $options);
        });
    }

    /**
     * Hold the fake panel to reads: the sign-in and GETs alone, no user made but `$users` (the test's own).
     *
     * @param list<string> $users
     */
    private static function assertReadOnly(FakeCustomPanel $panel, array $users = []): void
    {
        self::assertNotSame([], $panel->calls, 'the checks ran');
        self::assertSame([], array_filter($panel->calls, static fn(string $call): bool => $call !== 'POST /api/admin/token' && !str_starts_with($call, 'GET ')), 'no write: the sign-in and GETs alone');
        self::assertSame($users, array_keys($panel->users), 'no user made');
    }

    /** A run more within the admin's ten seconds: the wait forgotten. */
    private function again(): void
    {
        $limiter = $this->service(RateLimiter::class);
        $config = $this->service(Config::class);
        self::assertInstanceOf(RateLimiter::class, $limiter);
        self::assertInstanceOf(Config::class, $config);
        $limiter->clear('custom-panel-detect|' . $config->get('admin.username'));
        $this->sent = [];
    }

    private static function document(string $name): string
    {
        return (string) file_get_contents(self::DOCUMENTS . $name);
    }

    /**
     * The connection of a server form on the terms panel (FakeCustomPanel), and `$with`.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function termsForm(array $with = []): array
    {
        return $with + [
            'driver' => 'custom', 'base_url' => 'https://panel.example', 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD,
            'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false,
        ];
    }

    /**
     * The connection of a server form on the package panel (FakePackagePanel), at its origin, and `$with`.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function packageForm(array $with = []): array
    {
        return $with + ['driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => FakePackagePanel::TOKEN, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false];
    }
}
