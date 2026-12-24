<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Wui;

use App\Modules\Providers\Drivers\Wui\WuiApiException;
use App\Modules\Providers\Drivers\Wui\WuiClient;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;

/**
 * The W-UI transport: an API token as a bearer on every call, and every way the panel, or something in front of it, can
 * answer, as a typed failure — its refusals by their code, field and sentence, each with what the owner changes there.
 */
final class WuiClientTest extends TestCase
{
    use CatchesPanelFailures;

    private const TOKEN = 'wui_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM';

    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
    }

    public function testTheTokenGoesAsABearerWithEveryCallUnderThePanelsPath(): void
    {
        $this->panel->raw(self::json(200, ['a' => 1]), self::json(201, ['b' => 2]), self::json(200, ['c' => 3]), new Response(204), self::json(200, ['revoked' => true]));
        $client = $this->client();

        self::assertSame(['a' => 1], $client->get('/api/clients', ['page' => 1, 'search' => 'amir 1']));
        self::assertSame(['b' => 2], $client->post('/api/clients', ['name' => 'amir_1']));
        self::assertSame(['c' => 3], $client->patch('/api/clients/7', ['status' => 'disabled']));
        $client->delete('/api/clients/7');
        $client->post('/api/clients/7/reset');

        self::assertSame(['GET /k3x9/api/clients', 'POST /k3x9/api/clients', 'PATCH /k3x9/api/clients/7', 'DELETE /k3x9/api/clients/7', 'POST /k3x9/api/clients/7/reset'], $this->panel->calls());
        self::assertSame('page=1&search=amir%201', $this->panel->request(0)->getUri()->getQuery());
        self::assertSame([['name' => 'amir_1'], ['status' => 'disabled']], [$this->panel->params(1), $this->panel->params(2)]);
        self::assertSame(['', ''], [(string) $this->panel->request(3)->getBody(), (string) $this->panel->request(4)->getBody()]);
        foreach ($this->panel->history as $entry) {
            self::assertSame(['Bearer ' . self::TOKEN, 'application/json'], [$entry['request']->getHeaderLine('Authorization'), $entry['request']->getHeaderLine('Accept')]);
            self::assertSame([false, 12.0], [$entry['options']['allow_redirects'], $entry['options']['timeout']]);
        }
    }

    public function testWhoseATokenIsShowsInHowItBegins(): void
    {
        self::assertFalse($this->client()->isOperators());
        self::assertTrue($this->client('wuo_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM')->isOperators());
    }

    public function testATokenThatIsNotThereIsSaidSoBeforeAnyCall(): void
    {
        $failure = self::failure(fn() => $this->client('')->post('/api/clients', ['name' => 'a']));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame([], $this->panel->calls());
    }

    /** A 401 is a token not taken — the owner's on the operators' port too — or an operator paused, each its own remedy. */
    public function testATokenRefusedAndAnOperatorPausedSayWhatToDo(): void
    {
        foreach (['that access token is not valid', 'session expired, sign in again', 'your session has ended; sign in again'] as $said) {
            $failure = $this->answered(401, ['error' => $said]);
            self::assertInstanceOf(AuthenticationException::class, $failure);
            self::assertSame([AuthenticationFailure::Token, $said], [$failure->failure, $failure->panelMessage]);
            self::assertStringContainsString('API Token', $failure->hint);
        }
        foreach (['your account has been switched off', 'your account\'s term has ended', 'your data allowance is used up', 'your admin\'s account is paused'] as $said) {
            $failure = $this->answered(401, ['error' => $said]);
            self::assertInstanceOf(AuthenticationException::class, $failure);
            self::assertStringContainsString('Resellers', $failure->hint, $said);
            self::assertTrue($failure->unavailable(), 'every customer of its is off');
        }
    }

    public function testAPageThatIsNotTheTokensIsAMissingRight(): void
    {
        foreach (['this page is not one of yours', 'this part of the panel is the owner\'s'] as $said) {
            $failure = $this->answered(403, ['error' => $said], 'POST');
            self::assertInstanceOf(AuthenticationException::class, $failure);
            self::assertSame(AuthenticationFailure::Scope, $failure->failure);
            self::assertStringContainsString('Customers', $failure->hint);
            self::assertFalse($failure->mayHaveBeenDone());
        }
    }

    /** "Gone" is final to the shop: the panel's words for a customer, whole, and none for anything else it lacks. */
    public function testOnlyThePanelsWordsForACustomerMeanNoSuchCustomer(): void
    {
        foreach (['Client 7', 'No such client'] as $said) {
            self::assertInstanceOf(NotFoundException::class, $this->answered(404, ['error' => $said, 'code' => 'notFound']), $said);
        }
        foreach (['No client 7', 'Interface 7', 'Device 7', 'Client 7 is on no tunnel', 'Operator not found', 'Nothing on this subscription has a link a proxy app imports: Client 7'] as $said) {
            self::assertInstanceOf(WuiApiException::class, $this->answered(404, ['error' => $said, 'code' => 'notFound']), $said);
        }
        // A route the panel does not have, or a path outside its secret one: Go's own plain text.
        $failure = self::failure(fn() => $this->with(new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], "404 page not found\n"))->get('/api/clients/7'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertStringContainsString('k3x9', $failure->hint);
        self::assertStringContainsString(WuiClient::FLOOR, $failure->hint);
    }

    public function testARefusalCarriesWhatToChangeByItsCodeItsFieldOrItsWords(): void
    {
        $refusals = [
            [['error' => 'This needs 2 users at once and 0 of your 10 are free; remove or let a customer end, or ask for more', 'code' => 'capacity.insufficient'], 'Admins'],
            [['error' => 'Every address on wg0 is in use. Give it a wider subnet, or remove devices that are no longer needed', 'code' => 'interface.addressesExhausted'], 'Subnet'],
            [['error' => 'Each sale of yours is held to 30 days; this gives 60', 'code' => 'invalid', 'field' => 'expiresAt'], 'Sales rules'],
            [['error' => 'Each sale of yours is held to 50 GB of traffic, so a customer needs a traffic limit', 'code' => 'invalid', 'field' => 'quotaBytes'], 'Sales rules'],
            [['error' => 'That server is not one of yours', 'code' => 'invalid', 'field' => 'interfaceIds'], 'اینباندهای این سرور'],
            [['error' => 'Interface 9', 'code' => 'notFound'], 'اینباندهای این سرور'],
            [['error' => 'The inbound "de" was removed on its 3x-ui panel', 'code' => 'invalid', 'field' => 'interfaceIds'], 'اینباندهای این سرور'],
            [['error' => 'Device limit must be between 0 and 50', 'code' => 'invalid', 'field' => 'deviceLimit'], '50'],
            [['error' => 'Device limit must be between 0 and 50', 'code' => 'invalid'], '50'],
            [['error' => 'Your customers are counted in users, so each is for a number of users: give 1 or more', 'code' => 'invalid', 'field' => 'deviceLimit'], '50'],
            [['error' => 'Expiry is in the past', 'code' => 'invalid', 'field' => 'expiresAt'], ''],
        ];
        foreach ($refusals as [$body, $says]) {
            $failure = $this->answered(400, $body, 'POST');
            self::assertInstanceOf(WuiApiException::class, $failure);
            self::assertSame([400, $body['error']], [$failure->httpStatus, $failure->panelMessage]);
            $says === '' ? self::assertSame('', $failure->hint) : self::assertStringContainsString($says, $failure->hint, $body['error']);
            self::assertFalse($failure->mayHaveBeenDone());
            self::assertFalse($failure->unavailable());
            self::assertFalse($failure->hidesAnothersClient());
        }
    }

    /** The panel's own fault may have come after its write; its word that the database was busy says that none was made. */
    public function testAServerErrorLeavesAWriteMaybeDoneButForABusyDatabase(): void
    {
        $fault = ['error' => 'the panel could not finish this: an unexpected fault, logged under reference 1a2b3c4d.', 'code' => 'internal'];
        self::assertTrue($this->answered(500, $fault, 'POST')->mayHaveBeenDone());
        self::assertFalse($this->answered(500, $fault)->mayHaveBeenDone(), 'a read');

        $busy = $this->answered(503, ['error' => 'the panel\'s database was busy writing another change', 'code' => 'database.busy'], 'POST');
        self::assertInstanceOf(WuiApiException::class, $busy);
        self::assertFalse($busy->mayHaveBeenDone());
        self::assertNotSame('', $busy->hint);

        self::assertTrue($this->answered(503, ['message' => 'upstream request timeout'], 'POST')->mayHaveBeenDone(), 'a gateway\'s, not the panel\'s');
    }

    public function testAnswersThatAreNotTheApiAreUnexpectedAndLeadToTheAddress(): void
    {
        $cases = [
            [new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><title>W-UI</title>'), 'مسیر مخفی'],
            [new Response(301, ['Location' => 'https://vpn.test:2053/k3x9/']), 'https'],
            [self::json(404, ['detail' => 'Not Found']), 'مسیر مخفی'],
            [self::json(200, true), 'مسیر مخفی'],
        ];
        foreach ($cases as [$answer, $says]) {
            $failure = self::failure(fn() => $this->with($answer)->get('/api/clients'));
            self::assertInstanceOf(UnexpectedResponseException::class, $failure);
            self::assertStringContainsString($says, $failure->hint);
        }

        $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $failure = self::failure(fn() => $this->client()->get('/api/clients'));
        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(ConnectionFailure::Timeout, $failure->failure);
    }

    public function testAListOfLinksIsGivenAsItCameAndAnythingElseIsNeverQuoted(): void
    {
        $body = base64_encode("wireguard://key@vpn.test:51820\nvless://id@vpn.test:443");
        self::assertSame($body, $this->with(new Response(200, [], "{$body}\n"))->links('/api/clients/7/configs', ['format' => 'links']));

        foreach (['[Interface] PrivateKey = c2VjcmV0', base64_encode('[Interface] PrivateKey = c2VjcmV0'), '{"key":"c2VjcmV0"}', ''] as $other) {
            $failure = self::failure(fn() => $this->with(new Response(200, [], $other))->links('/api/clients/7/configs', ['format' => 'links']), $other);
            self::assertInstanceOf(UnexpectedResponseException::class, $failure);
            self::assertStringNotContainsString('c2VjcmV0', $failure->getMessage() . $failure->excerpt);
        }

        $none = self::failure(fn() => $this->with(self::json(404, ['error' => 'Nothing on this subscription has a link a proxy app imports: amir_1', 'code' => 'notFound']))->links('/api/clients/7/configs', ['format' => 'links']));
        self::assertInstanceOf(WuiApiException::class, $none);
        self::assertTrue($none->saysNoLinks());
        self::assertFalse(WuiApiException::refused('GET', '/api/clients/7/configs', 500, 'Nothing on this subscription has a link')->saysNoLinks());
    }

    public function testNoFailureQuotesTheToken(): void
    {
        foreach ([self::json(400, ['error' => 'bad header Bearer ' . self::TOKEN]), new Response(502, ['Content-Type' => 'text/html'], '<p>Authorization: Bearer ' . self::TOKEN . '</p>')] as $answer) {
            $failure = self::failure(fn() => $this->with($answer)->get('/api/clients'));
            self::assertStringNotContainsString(substr(self::TOKEN, 4), $failure->getMessage());
        }
    }

    public function testEveryHintIsPlainPersian(): void
    {
        $hints = [];
        foreach ([WuiApiException::class, WuiClient::class] as $class) {
            foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
                if (str_starts_with($constant->getName(), 'HINT_')) {
                    $hints[$class . '::' . $constant->getName()] = $constant->getValue();
                }
            }
        }
        self::assertGreaterThanOrEqual(14, count($hints), 'each class\'s hints, private ones too');
        foreach (['v3.2.0', ''] as $version) {
            $hints["tooOld({$version})"] = WuiApiException::tooOld($version, WuiClient::FLOOR)->hint;
        }

        self::assertGreaterThanOrEqual(20, count($hints));
        self::assertSame([], array_keys(array_filter($hints, static fn(mixed $hint): bool => is_string($hint) && str_contains($hint, 'اپراتور'))), 'an admin or a reseller, as the card calls them');
        foreach ($hints as $name => $hint) {
            self::assertIsString($hint, $name);
            self::assertNotSame('', $hint, $name);
            self::assertSame(0, preg_match('/[\x{064B}-\x{0655}\x{0670}\x{06C0}\x{06C2}\x{064A}\x{0643}]/u', $hint), $name);
            self::assertSame(substr_count($hint, "\u{2068}"), substr_count($hint, "\u{2069}"), "{$name}: each Latin word closed off");
            self::assertDoesNotMatchRegularExpression('/[A-Za-z]/', (string) preg_replace('/\x{2068}[^\x{2069}]*\x{2069}/u', '', $hint), "{$name}: no Latin word outside them");
        }
    }

    /** @param array<string, mixed> $body */
    private function answered(int $status, array $body, string $method = 'GET'): ProviderException
    {
        $client = $this->with(self::json($status, $body));

        return self::failure(static fn() => $method === 'GET' ? $client->get('/api/clients/7') : $client->post('/api/clients', ['name' => 'amir_1']), (string) json_encode($body));
    }

    private function with(Response $answer): WuiClient
    {
        $this->panel = new FakePanel();
        $this->panel->raw($answer);

        return $this->client();
    }

    private function client(string $token = self::TOKEN): WuiClient
    {
        return new WuiClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection('https://vpn.test:2053/k3x9', timeout: 12, secrets: [self::TOKEN]), new PanelCredentials(AuthMode::Token, token: $token));
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], (string) json_encode($body));
    }
}
