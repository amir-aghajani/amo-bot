<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Custom;

use App\Core\Security\Encrypter;
use App\Core\Support\Files;
use App\Modules\Providers\Drivers\Custom\Answer;
use App\Modules\Providers\Drivers\Custom\CustomApiException;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\CustomProvider;
use App\Modules\Providers\Drivers\Custom\Exchange;
use App\Modules\Providers\Drivers\Custom\Reader;
use App\Modules\Providers\Drivers\Custom\Recipe\BalanceMap;
use App\Modules\Providers\Drivers\Custom\Recipe\Flag;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\PackageTerms;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelTokens;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * The contract on «پنل سفارشی», against a fake panel speaking a Marzban-like API as the fixture's recipe describes it:
 * a create read back with get, every write on a user read first, a switch without its own request sent as the update,
 * a name taken, a write whose answer never came, a get held to the name asked, a list past its total, configs from the
 * user or their own request, and a sign-in by password kept across requests and renewed once when the panel refuses it.
 */
final class CustomProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const TOKEN = 'tok-3f9a1c7e2b8d6a3f';
    private const NOW = '2026-12-07 10:00:00';
    private const GIB = 1024 ** 3;

    private FakePanel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
    }

    public function testACreateSendsItsRequestThenReadsTheUserWithGet(): void
    {
        $deadline = Carbon::now()->getTimestamp() + 30 * 86400;
        $provider = $this->provider([self::json(200, ['ignored' => true]), self::json(200, self::user(['expire' => $deadline]))]);

        $client = $provider->createClient([], new ClientSpec('ali_1', 10 * self::GIB, Expiry::at(new \DateTimeImmutable("@{$deadline}")), comment: 'tg:42'));

        self::assertSame(['POST /api/user', 'GET /api/user/ali_1'], $this->panel->calls());
        self::assertSame('Bearer ' . self::TOKEN, $this->panel->request(0)->getHeaderLine('Authorization'));
        self::assertSame(['username' => 'ali_1', 'proxies' => ['vless' => []], 'inbounds' => [], 'expire' => $deadline, 'data_limit' => 10 * self::GIB, 'data_limit_reset_strategy' => 'no_reset', 'status' => 'active', 'note' => 'tg:42'], $this->panel->params(0));
        self::assertStringContainsString('"inbounds":{}', (string) $this->panel->request(0)->getBody(), 'an empty object stays one');
        self::assertSame('ali_1', $client->name);
        self::assertTrue($client->enabled);
        self::assertSame(self::GIB, $client->totalBytes, 'the client is get\'s');
        self::assertSame('https://panel.example/sub/abc', $client->subscriptionUrl);
        self::assertSame($deadline, $client->expiry->deadline()?->getTimestamp());
    }

    public function testATermFromTheFirstConnectionGoesByTheOnHoldCreate(): void
    {
        $provider = $this->provider([self::json(200, []), self::json(200, self::user(['status' => 'on_hold', 'expire' => null, 'on_hold_expire_duration' => 86400]))]);

        $client = $provider->createClient([], new ClientSpec('ali_1', 0, Expiry::afterFirstUse(86400)));

        self::assertSame(['username' => 'ali_1', 'proxies' => ['vless' => []], 'inbounds' => [], 'data_limit' => 0, 'status' => 'on_hold', 'on_hold_expire_duration' => 86400, 'note' => ''], $this->panel->params(0));
        self::assertSame(86400, $client->expiry->pendingSeconds());
        self::assertTrue($client->enabled, 'on hold reads as switched on');
    }

    public function testAClientWantedOffThatThePanelMadeOnIsSwitchedOffRightAfter(): void
    {
        $provider = $this->provider([self::json(200, []), self::json(200, self::user()), self::json(200, []), self::json(200, self::user(['status' => 'disabled']))]);

        $client = $provider->createClient([], new ClientSpec('ali_1', self::GIB, enabled: false));

        self::assertSame(['POST /api/user', 'GET /api/user/ali_1', 'PUT /api/user/ali_1', 'GET /api/user/ali_1'], $this->panel->calls());
        self::assertSame('disabled', $this->panel->params(2)['status']);
        self::assertFalse($client->enabled);
    }

    public function testANameTakenIsTheConflictTheShopTriesItsNextNameOn(): void
    {
        $provider = $this->provider([self::json(409, ['detail' => 'User already exists'])]);

        $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec('ali_1')));
        self::assertInstanceOf(CustomApiException::class, $failure);
        self::assertSame(409, $failure->httpStatus);
        self::assertSame('User already exists', $failure->panelMessage);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertFalse($failure->hidesAnothersClient());
        self::assertSame(['POST /api/user'], $this->panel->calls(), 'nothing read after');
    }

    public function testAWriteWhoseAnswerNeverCameMayHaveBeenDone(): void
    {
        $provider = $this->provider([]);
        $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec('ali_1')));
        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());

        // The panel's own 5xx to a write, and a read after a write that failed, may have come after it was done too.
        $provider = $this->provider([self::json(502, ['detail' => 'database is locked'])]);
        $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec('ali_1')));
        self::assertInstanceOf(CustomApiException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());
        self::assertSame('database is locked', $failure->panelMessage);

        $provider = $this->provider([self::json(200, []), self::json(500, ['detail' => 'oops'])]);
        self::assertTrue(self::failure(static fn() => $provider->createClient([], new ClientSpec('ali_1')))->mayHaveBeenDone());
    }

    public function testAnUpdateReadsTheUserFirstThenSendsItAndReadsItBack(): void
    {
        $deadline = Carbon::now()->getTimestamp() + 86400;
        $provider = $this->provider([self::json(200, self::user()), self::json(200, []), self::json(200, self::user(['data_limit' => 2 * self::GIB, 'expire' => $deadline]))]);

        $client = $provider->updateClient(new ClientSpec('ali_1', 2 * self::GIB, Expiry::at(new \DateTimeImmutable("@{$deadline}"))));

        self::assertSame(['GET /api/user/ali_1', 'PUT /api/user/ali_1', 'GET /api/user/ali_1'], $this->panel->calls());
        self::assertSame(['expire' => $deadline, 'data_limit' => 2 * self::GIB, 'data_limit_reset_strategy' => 'no_reset', 'status' => 'active', 'note' => ''], $this->panel->params(1));
        self::assertSame(2 * self::GIB, $client->totalBytes);

        // A user the panel has not: no update sent.
        $provider = $this->provider([self::json(404, ['detail' => 'User not found'])]);
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->updateClient(new ClientSpec('ali_1'))));
        self::assertSame(['GET /api/user/ali_1'], $this->panel->calls());

        // A read before the write that timed out sent no write.
        $provider = $this->provider([]);
        $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        self::assertFalse(self::failure(static fn() => $provider->updateClient(new ClientSpec('ali_1')))->mayHaveBeenDone());
    }

    public function testASwitchWithoutItsOwnRequestIsTheUpdateWithTheUsersValues(): void
    {
        $expire = Carbon::now()->getTimestamp() + 5 * 86400;
        $provider = $this->provider([self::json(200, self::user(['expire' => $expire])), self::json(200, [])]);

        $provider->setClientEnabled('ali_1', false);

        self::assertSame(['GET /api/user/ali_1', 'PUT /api/user/ali_1'], $this->panel->calls());
        self::assertSame(['expire' => $expire, 'data_limit' => self::GIB, 'data_limit_reset_strategy' => 'no_reset', 'status' => 'disabled'], $this->panel->params(1), 'the note the shop never read is left out, not blanked');

        // Already off: nothing sent.
        $provider = $this->provider([self::json(200, self::user(['status' => 'disabled']))]);
        $provider->setClientEnabled('ali_1', false);
        self::assertSame(['GET /api/user/ali_1'], $this->panel->calls());

        // With its own request.
        $recipe = self::recipe();
        $recipe['requests']['disable'] = ['method' => 'POST', 'path' => '/api/user/{{username}}/disable', 'query' => [], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $provider = $this->provider([self::json(200, self::user()), self::json(200, [])], $recipe);
        $provider->setClientEnabled('ali_1', false);
        self::assertSame(['GET /api/user/ali_1', 'POST /api/user/ali_1/disable'], $this->panel->calls());
    }

    public function testDeleteResetAndRotateReadTheUserFirst(): void
    {
        $provider = $this->provider([self::json(200, self::user()), self::json(200, [])]);
        $provider->deleteClient('ali_1');
        self::assertSame(['GET /api/user/ali_1', 'DELETE /api/user/ali_1'], $this->panel->calls());

        $provider = $this->provider([self::json(200, self::user()), self::json(200, [])]);
        $provider->resetClientTraffic('ali_1');
        self::assertSame(['GET /api/user/ali_1', 'POST /api/user/ali_1/reset'], $this->panel->calls());

        $provider = $this->provider([self::json(200, self::user()), self::json(200, []), self::json(200, self::user(['subscription_url' => '/sub/new']))]);
        self::assertSame('https://panel.example/sub/new', $provider->rotateClientCredentials('ali_1')->subscriptionUrl);
        self::assertSame(['GET /api/user/ali_1', 'POST /api/user/ali_1/revoke_sub', 'GET /api/user/ali_1'], $this->panel->calls());

        // Gone already: what a delete's caller takes for done.
        $provider = $this->provider([self::json(404, ['detail' => 'User not found'])]);
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->deleteClient('ali_1')));

        $recipe = self::recipe();
        unset($recipe['requests']['rotate'], $recipe['requests']['reset']);
        $provider = $this->provider([], $recipe);
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->rotateClientCredentials('ali_1')));
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->resetClientTraffic('ali_1')));
        self::assertNull($provider->findClientByLink(ClientLink::find('https://sub.example/x/abcdefghijklmnop') ?? self::fail()), 'a link finds no client: nothing to claim');
        self::assertSame([], $this->panel->calls());
    }

    public function testARequestThatNeedsAnIdGetDidNotReadIsNeverSent(): void
    {
        $recipe = self::recipe();
        $recipe['user']['id'] = 'uid';
        $recipe['requests']['delete']['path'] = '/api/users/{{id}}';
        $provider = $this->provider([self::json(200, self::user())], $recipe);

        $failure = self::failure(static fn() => $provider->deleteClient('ali_1'));

        self::assertNotInstanceOf(CustomApiException::class, $failure, 'no panel refused anything');
        self::assertStringContainsString('شناسه کاربر', $failure->getMessage());
        self::assertStringContainsString('حذف کاربر', $failure->getMessage());
        self::assertFalse($failure->mayHaveBeenDone(), 'nothing was sent');
        self::assertSame(['GET /api/user/ali_1'], $this->panel->calls(), 'never DELETE /api/users/');
    }

    public function testARequestAValueWouldBreakIsNeverSent(): void
    {
        $recipe = self::recipe();
        $recipe['requests']['create']['headers'] = [['X-Note', '{{comment}}']];
        $provider = $this->provider([], $recipe);

        $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec('ali_1', comment: "line one\r\nX-Evil: 1")));

        self::assertNotInstanceOf(CustomApiException::class, $failure);
        self::assertStringContainsString('«ساخت کاربر»', $failure->getMessage());
        self::assertStringContainsString('«هدرها»', $failure->getMessage());
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame([], $this->panel->calls());

        // A JSON body a value cannot be written into (bytes that are no UTF-8): named by the editor's label of the part.
        $provider = $this->provider([]);
        $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec('ali_1', comment: "tg:\xff")));
        self::assertStringContainsString('«بدنه درخواست»', $failure->getMessage());
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame([], $this->panel->calls());
    }

    public function testAnUpdateThatLeftTheUserSwitchedOtherwiseSwitchesIt(): void
    {
        // An update that sends no switch, on a user switched off: a renewal must leave it on.
        $recipe = self::recipe();
        $recipe['requests']['update']['body']['json'] = '{"expire": "{{expire_unix}}", "data_limit": "{{traffic_bytes}}"}';
        $recipe['requests']['enable'] = ['method' => 'POST', 'path' => '/api/user/{{username}}/enable', 'query' => [], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $off = self::user(['status' => 'disabled']);
        $provider = $this->provider([self::json(200, $off), self::json(200, []), self::json(200, $off), self::json(200, []), self::json(200, self::user())], $recipe);

        $client = $provider->updateClient(new ClientSpec('ali_1', self::GIB, Expiry::at(new \DateTimeImmutable('@' . (Carbon::now()->getTimestamp() + 86400)))));

        self::assertTrue($client->enabled);
        self::assertSame(['GET /api/user/ali_1', 'PUT /api/user/ali_1', 'GET /api/user/ali_1', 'POST /api/user/ali_1/enable', 'GET /api/user/ali_1'], $this->panel->calls());

        // A switch that fails then comes after the write.
        $provider = $this->provider([self::json(200, $off), self::json(200, []), self::json(200, $off), self::json(400, ['detail' => 'no'])], $recipe);
        self::assertTrue(self::failure(static fn() => $provider->updateClient(new ClientSpec('ali_1')))->mayHaveBeenDone());
    }

    public function testAWebPageIsNoWordOfThePanelsNotEvenItsNotFound(): void
    {
        $page = static fn(int $status): Response => new Response($status, ['Content-Type' => 'text/html'], '<html><head><title>' . $status . '</title></head><body><h1>Not Found</h1><p>token tok-3f9a1c7e2b8d6a3f</p></body></html>');
        $recipe = self::recipe();
        $recipe['errors']['not_found'] = ['path' => 'detail', 'contains' => 'not found'];

        // The get answered by a web server's 404: never "no such user" — the panel out of reach.
        $failure = self::failure(fn() => $this->provider([$page(404)], $recipe)->findClient('ali_1'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertTrue($failure->unavailable());
        self::assertSame(404, $failure->httpStatus);
        self::assertStringNotContainsString(self::TOKEN, $failure->excerpt, 'what it quotes is masked');
        self::assertStringContainsString('••••', $failure->excerpt);

        // A proxy's page to a write: the panel may have taken it.
        $failure = self::failure(fn() => $this->provider([self::json(200, self::user()), $page(502)])->updateClient(new ClientSpec('ali_1')));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());

        // The panel's own words, in JSON, stay a refusal — masked too.
        $failure = self::failure(fn() => $this->provider([self::json(200, self::user()), self::json(400, ['detail' => 'token tok-3f9a1c7e2b8d6a3f may not do that'])])->updateClient(new ClientSpec('ali_1')));
        self::assertInstanceOf(CustomApiException::class, $failure);
        self::assertSame('token •••• may not do that', $failure->panelMessage);
    }

    public function testAWriteIsAWriteWhateverMethodThePanelTakesItBy(): void
    {
        $recipe = self::recipe();
        $recipe['requests']['disable'] = ['method' => 'GET', 'path' => '/api/user/{{username}}/disable', 'query' => [], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $provider = $this->provider([self::json(200, self::user()), self::json(502, ['detail' => 'upstream timed out'])], $recipe);

        $failure = self::failure(static fn() => $provider->setClientEnabled('ali_1', false));

        self::assertInstanceOf(CustomApiException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone(), 'a 5xx to a write, sent as a GET');
        self::assertFalse(self::failure(fn() => $this->provider([self::json(502, ['detail' => 'upstream timed out'])])->findClient('ali_1'))->mayHaveBeenDone(), 'a read is no write');
    }

    public function testTheConnectionTestOfAGetThatListsUsersPassesOnAListWithoutTheName(): void
    {
        $recipe = self::recipe();
        $recipe['requests']['get'] = ['method' => 'GET', 'path' => '/api/users', 'query' => [['search', '{{username}}']], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $recipe['user']['root'] = 'users';
        $recipe['user']['many'] = true;

        $this->provider([self::json(200, ['users' => []])], $recipe)->testConnection();
        $this->provider([self::json(200, ['users' => [self::user()]])], $recipe)->testConnection();
        self::assertSame(['GET /api/users'], $this->panel->calls(), 'one get of a name no user has');
        self::assertStringStartsWith('search=amonone', $this->panel->request(0)->getUri()->getQuery());

        // An answer that is no list where the recipe says is still a failure.
        self::assertInstanceOf(CustomApiException::class, self::failure(fn() => $this->provider([self::json(200, ['users' => ['a' => 1]])], $recipe)->testConnection()));
    }

    public function testTheListIsReadAtOnceUnlessItHasMoreThanItGave(): void
    {
        $provider = $this->provider([self::json(200, ['users' => [self::user(), self::user(['username' => 'sara_2'])], 'total' => 2])]);
        self::assertSame(['ali_1', 'sara_2'], array_map(static fn($client) => $client->name, $provider->listClients()));
        self::assertSame('offset=0&limit=500', $this->panel->request(0)->getUri()->getQuery());

        $provider = $this->provider([self::json(200, ['users' => [self::user()], 'total' => 900])]);
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->listClients()), 'the sync then asks client by client');

        $recipe = self::recipe();
        unset($recipe['requests']['list'], $recipe['list']);
        $provider = $this->provider([], $recipe);
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->listClients()));
    }

    public function testAListsTotalIsAWholeCountThatNeverOverflows(): void
    {
        // A number past what an integer holds (1e20 in the JSON): more than any list gives, never a warning and garbage.
        $huge = self::json(200, ['users' => [self::user()], 'total' => 1e20]);
        $provider = $this->provider([$huge, $huge]);
        self::assertSame(PHP_INT_MAX, $provider->listed()['total']);
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->listClients()), 'the sync asks client by client');

        foreach ([[-3, 0], ['12', 12], [2.9, 2], ['many', null]] as [$written, $read]) {
            self::assertSame($read, $this->provider([self::json(200, ['users' => [], 'total' => $written])])->listed()['total'], (string) json_encode($written));
        }
    }

    public function testConfigsComeFromTheUserOrTheirOwnRequest(): void
    {
        $provider = $this->provider([self::json(200, self::user())]);
        self::assertSame(['vless://u@h.example:443#a'], $provider->configsOf('ali_1'));

        $recipe = self::recipe();
        unset($recipe['user']['configs']);
        $recipe['user']['id'] = 'id';
        $recipe['requests']['configs'] = ['method' => 'GET', 'path' => '/sub/{{id}}', 'query' => [], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $recipe['configs_answer'] = ['path' => '', 'format' => 'text'];
        $provider = $this->provider([self::json(200, self::user()), new Response(200, ['Content-Type' => 'text/plain'], base64_encode("vless://u@h.example:443#a\ntrojan://p@h.example:443#b"))], $recipe);
        self::assertSame(['vless://u@h.example:443#a', 'trojan://p@h.example:443#b'], $provider->configsOf('ali_1'));
        self::assertSame(['GET /api/user/ali_1', 'GET /sub/17'], $this->panel->calls(), 'its id read by get first');

        $recipe = self::recipe();
        unset($recipe['user']['configs']);
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(fn() => $this->provider([], $recipe)->configsOf('ali_1')));
    }

    public function testAGetIsHeldToTheNameAskedAndAListToOneUserOfIt(): void
    {
        self::assertNull($this->provider([self::json(404, ['detail' => 'User not found'])])->findClient('ali_1'));

        $provider = $this->provider([self::json(200, self::user(['username' => 'other']))]);
        self::assertInstanceOf(CustomApiException::class, self::failure(static fn() => $provider->findClient('ali_1')));

        $recipe = self::recipe();
        $recipe['requests']['get'] = ['method' => 'GET', 'path' => '/api/users', 'query' => [['search', '{{username}}']], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $recipe['user']['root'] = 'users';
        $recipe['user']['many'] = true;
        self::assertSame('ali_1', $this->provider([self::json(200, ['users' => [self::user(['username' => 'ali_10']), self::user()]])], $recipe)->findClient('ali_1')?->name);
        self::assertNull($this->provider([self::json(200, ['users' => [self::user(['username' => 'ali_10'])]])], $recipe)->findClient('ali_1'), 'none of its name is none');

        $provider = $this->provider([self::json(200, ['users' => [self::user(), self::user()]])], $recipe);
        $failure = self::failure(static fn() => $provider->findClient('ali_1'));
        self::assertInstanceOf(CustomApiException::class, $failure);
        self::assertFalse($failure->unavailable(), 'no server down for it');
        self::assertStringContainsString('دو کاربر', $failure->hint);
    }

    public function testABalanceIsReadOneWayWhoeverReadsIt(): void
    {
        $map = new BalanceMap('credit.left', new Flag('blocked', [true]));

        self::assertSame(['available' => '240000.5', 'blocked' => true], Reader::balance($map, ['credit' => ['left' => 240000.5], 'blocked' => 'true']));
        self::assertSame(['available' => null, 'blocked' => false], Reader::balance($map, ['credit' => ['left' => ' '], 'blocked' => 0]), 'a blank is none');
        self::assertSame(64, mb_strlen((string) Reader::balance($map, ['credit' => ['left' => str_repeat('9', 100)]])['available']), 'cut to its column');
        self::assertSame(['available' => null, 'blocked' => false], Reader::balance(new BalanceMap(blocked: new Flag('b', [1])), []));

        $recipe = self::packaged();
        self::assertSame(['available' => '5000', 'blocked' => false], $this->provider([self::json(200, ['available_credit' => 5000, 'is_blocked_by_unpaid_invoice' => false])], $recipe)->balance());
        unset($recipe['requests']['balance'], $recipe['balance']);
        self::assertNull($this->provider([], $recipe)->balance(), 'without the request');
        self::assertSame([], $this->panel->calls());
    }

    public function testAUserMissingFromAListCutShortIsNeverTakenForOneGone(): void
    {
        $cut = static fn(int $total): Response => self::json(200, ['clients' => ['data' => [self::packageUser(['name' => 'ali_10'])], 'total' => $total]]);

        $failure = self::failure(fn() => $this->provider([$cut(250)], self::packaged())->findClient('ali_1'));
        self::assertNotInstanceOf(NotFoundException::class, $failure);
        self::assertStringContainsString('نمی‌شود گفت کاربر حذف شده است', $failure->getMessage());
        self::assertFalse($failure->unavailable());

        self::assertNull($this->provider([$cut(1)], self::packaged())->findClient('ali_1'), 'the total no more than it holds: not there');
        $untold = self::packaged();
        unset($untold['user']['total']);
        self::assertNull($this->provider([$cut(250)], $untold)->findClient('ali_1'), 'no total mapped: as before');
    }

    public function testARefusalInASuccessIsReadByItsOkTest(): void
    {
        $recipe = self::recipe();
        $recipe['requests']['update']['ok'] = ['path' => 'success', 'equals' => true];
        $provider = $this->provider([self::json(200, self::user()), self::json(200, ['success' => false, 'detail' => 'over the seller\'s quota'])], $recipe);

        $failure = self::failure(static fn() => $provider->updateClient(new ClientSpec('ali_1')));
        self::assertInstanceOf(CustomApiException::class, $failure);
        self::assertSame('over the seller\'s quota', $failure->panelMessage);
        self::assertStringContainsString('ویرایش کاربر', $failure->hint);
    }

    public function testTheConnectionTestIsItsRequestOrTheGetOfANameNoUserHas(): void
    {
        $provider = $this->provider([self::json(404, ['detail' => 'User not found'])]);
        $provider->testConnection();
        self::assertMatchesRegularExpression('#^GET /api/user/amonone[0-9a-f]{12}\z#', $this->panel->calls()[0]);

        $provider = $this->provider([self::json(200, self::user())]);
        $failure = self::failure(static fn() => $provider->testConnection());
        self::assertInstanceOf(CustomApiException::class, $failure);
        self::assertStringContainsString('کاربر پیدا نشد', $failure->hint);

        $provider = $this->provider([new Response(401, [], 'Unauthorized')]);
        $failure = self::failure(static fn() => $provider->testConnection());
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Token, $failure->failure);

        $recipe = self::recipe();
        $recipe['requests']['test'] = ['method' => 'GET', 'path' => '/api/system', 'query' => [], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $provider = $this->provider([self::json(200, ['version' => '0.8.4'])], $recipe);
        $provider->testConnection();
        self::assertSame(['GET /api/system'], $this->panel->calls());
    }

    public function testASignInByPasswordIsKeptAcrossRequestsAndRenewedOnceWhenRefused(): void
    {
        $tokens = new PanelTokens($this->service(Encrypter::class), $this->scratchDir() . '/panel-tokens');
        $this->panel = new FakePanel();
        $driver = new CustomDriver($tokens, $this->service(CustomPass::class));
        $provider = fn(): CustomProvider => $driver->connectWith(self::saved(), new PanelHttp($this->panel->client(), new NullLogger()), Recipe::parse(RecipeTest::marzban()));

        $this->panel->raw(self::json(200, ['access_token' => 'jwt-1', 'token_type' => 'bearer']), self::json(200, self::user()), self::json(200, self::user()));
        $provider()->findClient('ali_1');
        $provider()->findClient('ali_1');
        self::assertSame(['POST /api/admin/token', 'GET /api/user/ali_1', 'GET /api/user/ali_1'], $this->panel->calls(), 'the next request signs in no more');
        self::assertSame(['username' => 'admin', 'password' => 'Secret-Pass1'], $this->panel->params(0));
        self::assertSame('Bearer jwt-1', $this->panel->request(2)->getHeaderLine('Authorization'));
        $kept = Files::in($this->scratchDirOf($tokens));
        self::assertCount(1, $kept);
        self::assertStringNotContainsString('jwt-1', (string) file_get_contents($kept[0]), 'kept encrypted');

        // Refused: forgotten, signed in to once more, sent again.
        $this->panel->reset();
        $this->panel->raw(new Response(401, [], '{"detail": "Could not validate credentials"}'), self::json(200, ['access_token' => 'jwt-2']), self::json(200, self::user()));
        self::assertSame('ali_1', $provider()->findClient('ali_1')?->name);
        self::assertSame(['GET /api/user/ali_1', 'POST /api/admin/token', 'GET /api/user/ali_1'], $this->panel->calls());
        self::assertSame('Bearer jwt-2', $this->panel->request(2)->getHeaderLine('Authorization'));

        // Its minutes up: signed in again.
        Carbon::setTestNow(Carbon::now()->addMinutes(61));
        $this->panel->reset();
        $this->panel->raw(self::json(200, ['access_token' => 'jwt-3']), self::json(200, self::user()));
        $provider()->findClient('ali_1');
        self::assertSame(['POST /api/admin/token', 'GET /api/user/ali_1'], $this->panel->calls());
    }

    public function testASessionOfCookiesIsSentBackAndATestRunSeesNoSecret(): void
    {
        $recipe = RecipeTest::marzban();
        $recipe['auth']['login']['token_path'] = '';
        $this->panel = new FakePanel();
        $this->panel->raw(new Response(302, ['Set-Cookie' => ['session=s3cr3t-cookie; Path=/; HttpOnly'], 'Location' => '/panel']), self::json(200, self::user(['note' => 'cookie s3cr3t-cookie'])));
        $provider = $this->service(CustomDriver::class)->connectWith(self::saved(exists: false), new PanelHttp($this->panel->client(), new NullLogger()), Recipe::parse($recipe));
        $seen = [];
        $provider->client()->record(static function (Exchange $exchange) use (&$seen): void {
            $seen[] = $exchange;
        });

        $provider->findClient('ali_1');

        self::assertSame('session=s3cr3t-cookie', $this->panel->request(1)->getHeaderLine('Cookie'));
        self::assertCount(2, $seen);
        $shown = (string) json_encode(array_map(static fn(Exchange $exchange): array => $exchange->toArray(), $seen), JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('s3cr3t-cookie', $shown);
        self::assertStringNotContainsString('Secret-Pass1', $shown);
        self::assertStringContainsString('session=••••', $shown);
        self::assertStringContainsString('password=••••', $shown);
    }

    /** Two spellings of one header would go as one of both values ("application/json, text/json"). */
    public function testARecipesHeaderTakesThePlaceOfTheSameOneInAnyCase(): void
    {
        $recipe = RecipeTest::marzban();
        $recipe['auth']['login']['token_path'] = '';
        $recipe['requests']['get']['headers'] = [['accept', 'text/json'], ['cookie', 'lang=fa']];
        $this->panel = new FakePanel();
        $this->panel->raw(new Response(200, ['Set-Cookie' => 'session=abc; Path=/']), self::json(200, self::user()));
        $this->service(CustomDriver::class)->connectWith(self::saved(exists: false), new PanelHttp($this->panel->client(), new NullLogger()), Recipe::parse($recipe))->findClient('ali_1');

        self::assertSame('text/json', $this->panel->request(1)->getHeaderLine('Accept'));
        self::assertSame('lang=fa; session=abc', $this->panel->request(1)->getHeaderLine('Cookie'));

        $recipe['auth'] = ['mode' => 'token', 'token' => ['in' => 'header', 'name' => 'Authorization', 'value' => 'Bearer {{token}}']];
        $recipe['requests']['get']['headers'] = [['authorization', 'none']];
        $this->panel = new FakePanel();
        $this->panel->raw(self::json(200, self::user()));
        $server = self::saved(exists: false);
        $server->api_token = 'tok-123456';
        $this->service(CustomDriver::class)->connectWith($server, new PanelHttp($this->panel->client(), new NullLogger()), Recipe::parse($recipe))->findClient('ali_1');

        self::assertSame('Bearer tok-123456', $this->panel->request(0)->getHeaderLine('Authorization'), 'the sign-in wins');
    }

    public function testASignInIsHeldToItsOkTestAndA404OrA5xxIsNoRefusalOfThePassword(): void
    {
        $recipe = RecipeTest::marzban();
        $recipe['auth']['login']['request']['ok'] = ['path' => 'success', 'equals' => true];
        $signIn = function (Response $answer) use ($recipe): ProviderException {
            $this->panel = new FakePanel();
            $this->panel->raw($answer, self::json(200, self::user()));
            $provider = $this->service(CustomDriver::class)->connectWith(self::saved(exists: false), new PanelHttp($this->panel->client(), new NullLogger()), Recipe::parse($recipe));

            return self::failure(static fn() => $provider->findClient('ali_1'));
        };

        // A 200 that says no, with a cookie all the same: no sign-in.
        $refused = $signIn(new Response(200, ['Content-Type' => 'application/json', 'Set-Cookie' => 'session=abc; Path=/'], '{"success": false, "access_token": "", "detail": "wrong password"}'));
        self::assertInstanceOf(AuthenticationException::class, $refused);
        self::assertSame(AuthenticationFailure::Login, $refused->failure);
        self::assertSame('wrong password', $refused->panelMessage);
        self::assertSame(['POST /api/admin/token'], $this->panel->calls(), 'nothing sent with it');

        foreach ([404 => self::json(404, ['detail' => 'Not Found']), 502 => self::json(502, ['detail' => 'Bad Gateway']), 403 => new Response(403, ['Content-Type' => 'text/html'], '<html><body>Forbidden</body></html>')] as $status => $answer) {
            $failure = $signIn($answer);
            self::assertInstanceOf(UnexpectedResponseException::class, $failure, "HTTP {$status}: the address or the path, not the password");
            self::assertSame($status, $failure->httpStatus);
            self::assertFalse($failure->mayHaveBeenDone());
        }
    }

    public function testWhatASignInGaveBesideItsTokenIsNeverShown(): void
    {
        $this->panel = new FakePanel();
        $this->panel->raw(self::json(200, ['access_token' => 'jwt-abcdef-1', 'refresh_token' => 'refresh-secret-998877', 'token_type' => 'bearer', 'detail' => 'welcome']), self::json(200, self::user()));
        $provider = $this->service(CustomDriver::class)->connectWith(self::saved(exists: false), new PanelHttp($this->panel->client(), new NullLogger()), Recipe::parse(RecipeTest::marzban()));
        $seen = [];
        $provider->client()->record(static function (Exchange $exchange) use (&$seen): void {
            $seen[] = $exchange;
        });

        $provider->findClient('ali_1');

        $shown = (string) json_encode($seen[0]->toArray(), JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('jwt-abcdef-1', $shown);
        self::assertStringNotContainsString('refresh-secret-998877', $shown);
        self::assertStringContainsString('welcome', $shown, 'what is no credential stays readable');
    }

    public function testASessionOfCookiesTheSignInPageRedirectsFromIsRenewedOnce(): void
    {
        $tokens = new PanelTokens($this->service(Encrypter::class), $this->scratchDir() . '/panel-tokens');
        $driver = new CustomDriver($tokens, $this->service(CustomPass::class));
        $recipe = RecipeTest::marzban();
        $recipe['auth']['login']['token_path'] = '';
        unset($recipe['auth']['login']['send']);
        $this->panel = new FakePanel();
        $provider = fn(): CustomProvider => $driver->connectWith(self::saved(), new PanelHttp($this->panel->client(), new NullLogger()), Recipe::parse($recipe));

        $this->panel->raw(new Response(200, ['Set-Cookie' => 'session=one; Path=/']), self::json(200, self::user()));
        $provider()->findClient('ali_1');

        // Its session ended on the panel: a page panel sends the next request to its sign-in page.
        $this->panel->reset();
        $this->panel->raw(new Response(302, ['Location' => '/login']), new Response(200, ['Set-Cookie' => 'session=two; Path=/']), self::json(200, self::user()));
        self::assertSame('ali_1', $provider()->findClient('ali_1')?->name);
        self::assertSame(['GET /api/user/ali_1', 'POST /api/admin/token', 'GET /api/user/ali_1'], $this->panel->calls());
        self::assertSame('session=two', $this->panel->request(2)->getHeaderLine('Cookie'));
    }

    /**
     * A panel of pages answers a write it did with a redirect too: on a session of cookies as on any other, the write is
     * sent once, and looked for before anyone sends it again. A package would be bought twice otherwise.
     */
    public function testAWriteAnsweredWithARedirectIsSentOnceAndMayHaveBeenDone(): void
    {
        $recipe = RecipeTest::marzban();
        $recipe['auth']['login']['token_path'] = '';
        unset($recipe['auth']['login']['send']);
        $moved = static fn(): Response => new Response(302, ['Location' => '/users?created=1']);
        $calls = [
            'a create' => [static fn(CustomProvider $p) => $p->createClient([], new ClientSpec('ali_1')), ['POST /api/user']],
            'an update' => [static fn(CustomProvider $p) => $p->updateClient(new ClientSpec('ali_1')), ['GET /api/user/ali_1', 'PUT /api/user/ali_1']],
            'a delete' => [static fn(CustomProvider $p) => $p->deleteClient('ali_1'), ['GET /api/user/ali_1', 'DELETE /api/user/ali_1']],
        ];
        foreach ($calls as $case => [$call, $sent]) {
            $this->panel = new FakePanel();
            $this->panel->raw(new Response(200, ['Set-Cookie' => 'session=one; Path=/']), self::json(200, self::user()));
            $provider = $this->service(CustomDriver::class)->connectWith(self::saved(exists: false), new PanelHttp($this->panel->client(), new NullLogger()), Recipe::parse($recipe));
            $provider->findClient('ali_1'); // the session is held by now
            $this->panel->reset();
            $this->panel->raw(...[...array_fill(0, count($sent) - 1, self::json(200, self::user())), $moved()]);

            $failure = self::failure(static fn() => $call($provider));

            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $case);
            self::assertTrue($failure->mayHaveBeenDone(), $case);
            self::assertSame($sent, $this->panel->calls(), $case);
        }

        // Signed in with a token: the same.
        self::assertTrue(self::failure(fn() => $this->provider([$moved()])->createClient([], new ClientSpec('ali_1')))->mayHaveBeenDone());
        self::assertFalse(self::failure(fn() => $this->provider([$moved()])->findClient('ali_1'))->mayHaveBeenDone(), 'a read changes nothing');
    }

    /**
     * A success the `ok` test cannot be held to says neither yes nor no: the write is looked for. One that holds another
     * value there, or words where the recipe says the panel's are, is the panel's refusal.
     */
    public function testAWritesSuccessItsTestCannotReadMayHaveBeenDone(): void
    {
        $terms = self::recipe();
        $terms['requests']['create']['ok'] = ['path' => 'success', 'equals' => true];
        $packages = self::packaged();
        $packages['requests']['renew']['ok'] = ['path' => 'success', 'equals' => true];
        $words = (string) $packages['errors']['message'];
        $body = static fn(string $raw, string $type = 'application/json'): Response => new Response(200, ['Content-Type' => $type], $raw);

        foreach ([
            'cut short' => [$body('{"success":true,"user":{"na'), true],
            'a page' => [$body('<html><body>Users</body></html>', 'text/html'), true],
            'nothing' => [$body(''), true],
            'JSON of another shape' => [$body('{"status":"ok"}'), true],
            'its no' => [$body('{"success":false}'), false],
            'its words' => [$body((string) json_encode(['detail' => 'limit reached', $words => 'limit reached'])), false],
        ] as $case => [$answer, $maybe]) {
            $created = self::failure(fn() => $this->provider([$answer], $terms)->createClient([], new ClientSpec('ali_1')));
            self::assertSame($maybe, $created->mayHaveBeenDone(), "a create: {$case}");
            self::assertCount(1, $this->panel->calls(), "a create: {$case}: sent once");

            $renewed = self::failure(fn() => $this->provider([self::listing(self::packageUser()), $answer], $packages)->renewClient('ali_1', 'p-1'));
            self::assertSame($maybe, $renewed->mayHaveBeenDone(), "a package bought again: {$case}");
            self::assertCount(2, $this->panel->calls(), "a package bought again: {$case}: sent once");
        }
    }

    /** What came cut short may begin with a customer's password or the token a sign-in gave, which no mask knows yet. */
    public function testNothingOfJsonCutShortOrOfASignInsUnreadAnswerIsQuotedOrShown(): void
    {
        $read = self::failure(fn() => $this->provider([new Response(200, ['Content-Type' => 'application/json'], '{"username":"ali_1","password":"cust-P4ss-word","links":["vless://3f1c')])->findClient('ali_1'));
        self::assertStringNotContainsString('cust-P4ss-word', $read->getMessage());

        $recipe = RecipeTest::marzban();
        $recipe['auth']['login']['request']['ok'] = ['path' => 'ok', 'equals' => true];
        foreach ([
            'JSON cut short' => new Response(200, ['Content-Type' => 'application/json'], '{"ok":true,"access_token":"eyJ.admin-token'),
            'the token alone' => new Response(200, ['Content-Type' => 'text/plain'], 'eyJ.admin-token'),
            'a refusal cut short' => new Response(400, ['Content-Type' => 'application/json'], '{"was":"eyJ.admin-token'),
        ] as $case => $answer) {
            $this->panel = new FakePanel();
            $this->panel->raw($answer);
            $provider = $this->service(CustomDriver::class)->connectWith(self::saved(exists: false), new PanelHttp($this->panel->client(), new NullLogger()), Recipe::parse($recipe));
            $seen = [];
            $provider->client()->record(static function (Exchange $exchange) use (&$seen): void {
                $seen[] = $exchange->toArray();
            });

            $failure = self::failure(static fn() => $provider->findClient('ali_1'));

            self::assertStringNotContainsString('admin-token', $failure->getMessage(), $case);
            self::assertSame(['••••'], array_column($seen, 'answer'), "{$case}: nor does a test run show it");
        }
    }

    /** A password the shop made for a user, where the cut of the panel's words falls in it. */
    public function testAMadePasswordTheCutFallsInIsHiddenWhole(): void
    {
        foreach (range(186, 199, 3) as $before) {
            foreach (['its words' => true, 'plain text' => false] as $case => $json) {
                $echo = static function (RequestInterface $request) use ($before, $json): Response {
                    self::assertSame(1, preg_match('/name="password"\s+(\S+)/', (string) $request->getBody(), $sent), 'the password it was sent');
                    $said = str_repeat('x', $before) . " {$sent[1]}";

                    return $json ? self::json(400, ['message' => $said]) : new Response(400, ['Content-Type' => 'text/plain'], $said);
                };
                $recipe = Recipe::parse(self::packaged());
                $server = new Server(['name' => 'CP', 'driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => self::TOKEN, 'meta' => ['recipe' => $recipe->toArray()]]);
                $provider = $this->service(CustomDriver::class)->connectWith($server, new PanelHttp(new Client(['handler' => HandlerStack::create(new MockHandler([$echo]))]), new NullLogger()), $recipe);

                $failure = self::failure(static fn() => $provider->createClient(['p-1'], new ClientSpec('ali_1')));

                self::assertInstanceOf(CustomApiException::class, $failure);
                self::assertMatchesRegularExpression('/\Ax+ ?•*\z/u', $failure->panelMessage, "{$case}, {$before} characters in");
            }
        }
    }

    public function testALongAnswerIsShownShortAndMaskedWithNoSecretInPart(): void
    {
        $secret = 'tok-3f9a1c7e2b8d6a3f';
        $request = new Exchange('GET', 'https://panel.example/api/users', [], null);
        // Three megabytes of users, as a list and as an object by their names: cut before they are masked, their strings
        // only once masked.
        $users = array_map(static fn(int $i): array => ['username' => "user_{$i}", 'note' => str_repeat('x', 1990) . $secret . str_repeat('y', 50)], range(1, 1500));
        foreach (['a list' => $users, 'an object by name' => array_combine(array_column($users, 'username'), $users)] as $case => $long) {
            $answer = Answer::of(self::json(200, ['users' => $long]));
            $before = memory_get_usage();
            memory_reset_peak_usage();

            $shown = $request->answered($answer, [$secret])->toArray();

            // Masked and written out whole first, the answer would take its megabytes over again (about 8 and 16).
            self::assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $before, "{$case}: cut before it is masked");
            self::assertTrue($shown['cut'], $case);
            self::assertNotNull($shown['answer']);
            self::assertLessThanOrEqual(Exchange::ANSWER_MOST, strlen($shown['answer']), $case);
            self::assertIsArray(json_decode($shown['answer'], true), "{$case}: still JSON");
            self::assertStringNotContainsString(substr($secret, 0, 6), $shown['answer'], "{$case}: no secret, not even its start");
        }

        // One that only reads long: shown whole once re-encoded.
        $pretty = (string) json_encode(['users' => array_fill(0, 500, ['username' => 'ali'])], JSON_PRETTY_PRINT);
        self::assertGreaterThan(Exchange::ANSWER_MOST, strlen($pretty));
        self::assertFalse($request->answered(Answer::of(new Response(200, [], $pretty)), [])->toArray()['cut']);
    }

    public function testASecretOfDigitsIsMaskedWhereAnAnswerWritesItAsANumberOrAKey(): void
    {
        $request = new Exchange('GET', 'https://panel.example/api/user/ali', [], null);
        $answer = Answer::of(self::json(200, ['password' => 48213377, 'used' => 482133770, 'by_password' => ['48213377' => 'ali'], 'list' => ['a', 'b']]));

        $shown = $request->answered($answer, ['48213377'])->toArray()['answer'];

        self::assertSame(['password' => '••••', 'used' => 482133770, 'by_password' => ['••••' => 'ali'], 'list' => ['a', 'b']], json_decode((string) $shown, true), 'the number that is the secret alone, a list still a list');
    }

    public function testASecretAnAnswerWritesInAnotherCaseIsMaskedAsAFailuresIs(): void
    {
        $secret = 'Tok/3F9A1c7E2b8D';
        $request = new Exchange('GET', 'https://panel.example/api/users', [], null);

        $json = $request->answered(Answer::of(self::json(200, ['key' => strtolower($secret), 'next' => '/login?key=tok%2f3F9A1c7E2b8D'])), [$secret])->toArray()['answer'];
        self::assertSame(['key' => '••••', 'next' => '/login?key=••••'], json_decode((string) $json, true));

        $text = $request->answered(Answer::of(new Response(200, ['Content-Type' => 'text/plain'], 'bad key ' . strtoupper($secret))), [$secret])->toArray()['answer'];
        self::assertSame('bad key ••••', $text);

        // And no start of one the cut of a long text went through.
        $body = str_repeat('a', 100) . $secret . str_repeat('b', Exchange::ANSWER_MOST + 4 - 100 - strlen($secret)) . strtoupper($secret) . str_repeat('c', 1024 * 1024 + 10);
        $long = (string) $request->answered(Answer::of(new Response(200, ['Content-Type' => 'text/plain'], $body)), [$secret])->toArray()['answer'];
        self::assertStringEndsWith('b', $long);
    }

    public function testALongTextAnswerShowsNoPartOfASecretItsCutWentThrough(): void
    {
        $secret = 'tok-0123456789abcdef0123456789abcdef0123';
        // Past a megabyte of text: the secret near the start, and again just past what is shown — masking the first
        // shortens the text, so the start of the second comes into it.
        $body = str_repeat('a', 100) . $secret . str_repeat('b', Exchange::ANSWER_MOST + 10 - 100 - strlen($secret)) . $secret . str_repeat('c', 1024 * 1024 + 10);

        $shown = (new Exchange('GET', 'https://panel.example/api/users', [], null))->answered(Answer::of(new Response(200, ['Content-Type' => 'text/plain'], $body)), [$secret])->toArray();

        self::assertTrue($shown['cut']);
        self::assertLessThanOrEqual(Exchange::ANSWER_MOST, strlen((string) $shown['answer']));
        self::assertStringContainsString(Exchange::MASK, (string) $shown['answer']);
        self::assertStringNotContainsString(substr($secret, 0, 6), (string) $shown['answer'], 'not even its start');
        self::assertStringEndsWith('b', (string) $shown['answer']);
    }

    public function testAListThatPagesIsAskedPageAfterPageUntilItsEnd(): void
    {
        $recipe = self::recipe();
        $recipe['requests']['list']['query'] = [['offset', '{{offset}}'], ['limit', '{{page_size}}']];
        $recipe['list'] = ['items' => 'users', 'page_size' => 2];
        $page = static fn(string ...$names): Response => self::json(200, ['users' => array_map(static fn(string $name): array => self::user(['username' => $name]), $names)]);

        // A page shorter than the size is the last.
        $provider = $this->provider([$page('a_1', 'b_1'), $page('c_1')], $recipe);
        self::assertSame(['a_1', 'b_1', 'c_1'], array_map(static fn($client) => $client->name, $provider->listClients()));
        self::assertSame(['offset=0&limit=2', 'offset=2&limit=2'], [$this->panel->request(0)->getUri()->getQuery(), $this->panel->request(1)->getUri()->getQuery()]);

        // The total reached: no page more.
        $recipe['list']['total'] = 'total';
        $full = static fn(string ...$names): Response => self::json(200, ['users' => array_map(static fn(string $name): array => self::user(['username' => $name]), $names), 'total' => 4]);
        $provider = $this->provider([$full('a_1', 'b_1'), $full('c_1', 'd_1')], $recipe);
        self::assertCount(4, $provider->listClients());
        self::assertCount(2, $this->panel->calls());

        // Past 100 full pages without a total: the sync asks client by client.
        unset($recipe['list']['total']);
        $provider = $this->provider(array_fill(0, 100, $page('a_1', 'b_1')), $recipe);
        self::assertSame(PHP_INT_MAX, $provider->listed()['total']);
        self::assertCount(100, $this->panel->calls());
    }

    public function testACatalogueIsItsPackagesReadPageByPageAndNeverInPart(): void
    {
        $recipe = self::packaged();
        $recipe['requests']['packages']['query'] = [['page', '{{page}}'], ['per', '{{page_size}}']];
        $recipe['packages']['page_size'] = 2;
        $plans = static fn(array ...$plans): Response => self::json(200, ['plans' => $plans]);
        $plan = static fn(string $id, mixed $traffic = 10): array => ['id' => $id, 'title' => "Plan {$id}", 'traffic_amount' => $traffic, 'full_period_days' => 30, 'count_of_devices' => 2, 'sell_price' => 50000.5];

        $provider = $this->provider([$plans($plan('p1'), $plan('p2')), $plans($plan('p2'), ['title' => 'no key'] + $plan('')), $plans()], $recipe);
        $packages = $provider->listInbounds();

        self::assertSame(['p1', 'p2'], array_map(static fn($inbound) => $inbound->key, $packages), 'each once; one without a key none');
        self::assertSame(['page=1&per=2', 'page=2&per=2', 'page=3&per=2'], array_map(fn(int $i): string => $this->panel->request($i)->getUri()->getQuery(), [0, 1, 2]));
        self::assertEquals(new PackageTerms('Plan p1', 10 * self::GIB, 30, 2, '50000.5'), $packages[0]->package);
        self::assertSame('Plan p1', $packages[0]->remark);

        $bare = self::packaged();
        unset($bare['packages']['devices'], $bare['packages']['price']);
        $read = $this->provider([$plans(['id' => 'u', 'title' => 'U', 'traffic_amount' => 'unlimited', 'full_period_days' => 7], ['id' => 'v', 'title' => 'V', 'full_period_days' => 1e30])], $bare)->listInbounds();
        self::assertEquals([new PackageTerms('U', 0, 7), new PackageTerms('V', 0, 0)], array_map(static fn($inbound) => $inbound->package, $read), 'an unlimited word in any case; no traffic, devices or price; days past the year 9999');

        $failure = self::failure(fn() => $this->provider(array_fill(0, 100, $plans($plan('p1'), $plan('p2'))), $recipe)->listInbounds());
        self::assertInstanceOf(CustomApiException::class, $failure);
        self::assertStringContainsString('۱۰۰ صفحه', $failure->hint);
        self::assertSame([], $this->provider([], self::recipe())->listInbounds(), 'a terms panel\'s server is sold whole');
        self::assertSame([], $this->panel->calls());
    }

    public function testAMultipartBodyGoesWithTheShopsBoundary(): void
    {
        $recipe = self::recipe();
        $recipe['values']['unlimited_traffic'] = 'omit';
        $recipe['requests']['create']['headers'] = [['Content-Type', 'application/json']];
        $recipe['requests']['create']['body'] = ['type' => 'multipart', 'json' => '', 'form' => [['username', '{{username}}'], ['limit', '{{traffic_bytes}}'], ['note', '{{comment}}']]];
        $provider = $this->provider([self::json(200, []), self::json(200, self::user())], $recipe);

        $provider->createClient([], new ClientSpec('ali_1', 0, comment: 'tg:"42"'));

        $sent = $this->panel->request(0);
        self::assertMatchesRegularExpression('/^multipart\/form-data; boundary=amo[0-9a-f]{24}\z/', $sent->getHeaderLine('Content-Type'), 'the recipe\'s type gives way');
        $boundary = substr($sent->getHeaderLine('Content-Type'), strlen('multipart/form-data; boundary='));
        self::assertSame("--{$boundary}\r\nContent-Disposition: form-data; name=\"username\"\r\n\r\nali_1\r\n--{$boundary}\r\nContent-Disposition: form-data; name=\"note\"\r\n\r\ntg:\"42\"\r\n--{$boundary}--\r\n", (string) $sent->getBody(), 'no limit sent by omission: the field left out');
    }

    public function testHttpBasicCarriesTheFormsUsernameAndPasswordOnEveryRequest(): void
    {
        $recipe = self::recipe();
        $recipe['auth'] = ['mode' => 'basic'];
        $recipe['requests']['get']['headers'] = [['Authorization', 'Bearer x']];
        $basic = function (array $responses, string $password) use ($recipe): CustomProvider {
            $this->panel = new FakePanel();
            $this->panel->raw(...$responses);
            $parsed = Recipe::parse($recipe);
            $server = new Server(['name' => 'CP', 'driver' => 'custom', 'base_url' => 'https://panel.example', 'username' => 'admin', 'password' => $password, 'meta' => ['recipe' => $parsed->toArray()]]);

            return $this->service(CustomDriver::class)->connectWith($server, new PanelHttp($this->panel->client(), new NullLogger()), $parsed);
        };
        $provider = $basic([self::json(200, self::user())], 'Secret-Pass1');
        $seen = [];
        $provider->client()->record(static function (Exchange $exchange) use (&$seen): void {
            $seen[] = $exchange;
        });

        self::assertSame('ali_1', $provider->findClient('ali_1')?->name);
        self::assertSame(['Basic ' . base64_encode('admin:Secret-Pass1')], $this->panel->request(0)->getHeader('Authorization'), 'the recipe\'s own gives way');
        $shown = (string) json_encode($seen[0]->toArray(), JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Basic ••••', $shown);
        self::assertStringNotContainsString(base64_encode('admin:Secret-Pass1'), $shown);

        $refused = self::failure(static fn() => $basic([self::json(401, ['detail' => 'bad credentials'])], 'Secret-Pass1')->findClient('ali_1'));
        self::assertInstanceOf(AuthenticationException::class, $refused);
        self::assertSame(AuthenticationFailure::Login, $refused->failure);
        self::assertSame('bad credentials', $refused->panelMessage);

        // A blank password: nothing sent.
        $blank = self::failure(static fn() => $basic([], '')->createClient([], new ClientSpec('ali_1')));
        self::assertInstanceOf(AuthenticationException::class, $blank);
        self::assertSame(AuthenticationFailure::Missing, $blank->failure);
        self::assertFalse($blank->mayHaveBeenDone());
        self::assertSame([], $this->panel->calls());
    }

    public function testASecretTheShopMakesIsTheUsersPasswordUntilThePanelShowsOne(): void
    {
        $recipe = self::recipe();
        $recipe['secret'] = ['length' => 10, 'chars' => '0-9'];
        $recipe['requests']['create']['body']['json'] = '{"username": "{{username}}", "password": "{{secret}}", "expire": "{{expire_unix}}", "data_limit": "{{traffic_bytes}}", "status": "{{status}}"}';
        $recipe['requests']['rotate']['body'] = ['type' => 'json', 'json' => '{"password": "{{secret}}"}', 'form' => []];
        $provider = $this->provider([self::json(200, []), self::json(200, self::user()), self::json(200, self::user()), self::json(200, self::user()), self::json(200, []), self::json(200, self::user())], $recipe);

        $made = $provider->createClient([], new ClientSpec('ali_1', self::GIB));
        $sent = $this->panel->params(0)['password'];
        self::assertIsString($sent);
        self::assertMatchesRegularExpression('/^\d{10}\z/', $sent);
        self::assertEquals(new Credentials('ali_1', $sent), $made->credentials, 'the shop\'s name, the secret it sent');

        self::assertEquals(new Credentials('ali_1', null), $provider->findClient('ali_1')?->credentials, 'read later: the shop keeps the password it has');

        $rotated = $provider->rotateClientCredentials('ali_1');
        self::assertSame($this->panel->params(4)['password'], $rotated->credentials?->password, 'a new secret, sent and handed over');
        self::assertNotSame($sent, $rotated->credentials?->password);

        // Where the panel shows the password, it is the one read.
        $recipe['user']['credentials'] = ['username' => 'login', 'password' => 'pass'];
        $provider = $this->provider([self::json(200, []), self::json(200, self::user(['login' => 'ali-on-panel', 'pass' => 'panel-pass']))], $recipe);
        self::assertEquals(new Credentials('ali-on-panel', 'panel-pass'), $provider->createClient([], new ClientSpec('ali_1'))->credentials);
        $recipe['user']['credentials'] = ['username' => '', 'password' => 'pass'];
        $provider = $this->provider([self::json(200, self::user())], $recipe);
        self::assertEquals(new Credentials('ali_1', null), $provider->findClient('ali_1')?->credentials, 'a username without a path the shop\'s name; a password read blank, none');
        $plain = $this->provider([self::json(200, self::user())]);
        self::assertNull($plain->findClient('ali_1')?->credentials, 'a recipe that gives none');
    }

    public function testARequestThatNeedsASecondIdGetDidNotReadIsNeverSent(): void
    {
        $recipe = self::recipe();
        $recipe['user']['second_id'] = 'plan.id';
        $recipe['requests']['delete']['path'] = '/api/user/{{username}}/plans/{{second_id}}';
        $provider = $this->provider([self::json(200, self::user(['plan' => null]))], $recipe);

        $failure = self::failure(static fn() => $provider->deleteClient('ali_1'));

        self::assertNotInstanceOf(CustomApiException::class, $failure);
        self::assertStringContainsString('شناسه دوم', $failure->getMessage());
        self::assertStringContainsString('حذف کاربر', $failure->getMessage());
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame(['GET /api/user/ali_1'], $this->panel->calls());

        // Read, it goes; and a configs request that needs it reads the user first.
        unset($recipe['user']['configs']);
        $recipe['requests']['configs'] = ['method' => 'GET', 'path' => '/sub/{{second_id}}', 'query' => [], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $recipe['configs_answer'] = ['path' => '', 'format' => 'text'];
        $provider = $this->provider([self::json(200, self::user(['plan' => ['id' => 'p-5']])), new Response(200, ['Content-Type' => 'text/plain'], 'vless://u@h.example:443#a')], $recipe);
        self::assertSame(['vless://u@h.example:443#a'], $provider->configsOf('ali_1'));
        self::assertSame(['GET /api/user/ali_1', 'GET /sub/p-5'], $this->panel->calls());
        self::assertSame('p-5', $this->provider([self::json(200, self::user(['plan' => ['id' => 'p-5']]))], $recipe)->read('ali_1')?->read['second_id']);
    }

    public function testAPackageIsBoughtAgainAndDaysAddedEachReadFirstAndAfter(): void
    {
        $provider = $this->provider([self::listing(self::packageUser()), self::json(200, ['message' => 'plan has been added']), self::listing(self::packageUser())], self::packaged());
        self::assertSame('ali_1', $provider->renewClient('ali_1', 'plan-45')->name);
        self::assertSame(['GET /clients', 'POST /clients/add-plan', 'GET /clients'], $this->panel->calls());
        self::assertSame(['id' => 'c-1', 'plan_id' => 'plan-45'], $this->panel->params(1));

        $provider = $this->provider([self::listing(self::packageUser()), self::json(200, []), self::listing(self::packageUser())], self::packaged());
        $provider->addDays('ali_1', 3);
        self::assertSame(['id' => 'c-1', 'client_plan_id' => 'cp-1', 'extend_days' => 3], $this->panel->params(1));

        // A terms panel has neither.
        $terms = $this->provider([], self::recipe());
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $terms->renewClient('ali_1', 'p')));
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $terms->addDays('ali_1', 1)));
        $noDays = self::packaged();
        unset($noDays['requests']['add_days']);
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(fn() => $this->provider([], $noDays)->addDays('ali_1', 1)));
        self::assertSame([], $this->panel->calls());
    }

    public function testANoCreditRefusalBoughtNothingWhileAPurchasesOwnErrorMayHave(): void
    {
        $recipe = self::packaged();
        $recipe['errors']['no_credit'] = ['status' => [402, 503], 'path' => 'message', 'contains' => 'credit'];

        $failure = self::failure(fn() => $this->provider([self::listing(self::packageUser()), self::json(503, ['message' => 'Not enough credit'])], $recipe)->renewClient('ali_1', 'plan-45'));
        self::assertInstanceOf(CustomApiException::class, $failure);
        self::assertFalse($failure->mayHaveBeenDone(), 'even a 5xx, read as no credit');
        self::assertSame(CustomApiException::NO_CREDIT, $failure->hint);
        $days = self::failure(fn() => $this->provider([self::listing(self::packageUser()), self::json(503, ['message' => 'Not enough credit'])], $recipe)->addDays('ali_1', 1));
        self::assertTrue($days instanceof CustomApiException && $days->hint !== CustomApiException::NO_CREDIT, 'days added buy nothing: never read as no credit');

        foreach (['renew' => static fn(CustomProvider $provider) => $provider->renewClient('ali_1', 'plan-45'), 'add days' => static fn(CustomProvider $provider) => $provider->addDays('ali_1', 1)] as $case => $call) {
            $provider = $this->provider([self::listing(self::packageUser()), self::json(502, ['message' => 'Bad Gateway'])], $recipe);
            $failure = self::failure(static fn() => $call($provider));
            self::assertTrue($failure instanceof CustomApiException && $failure->hint !== CustomApiException::NO_CREDIT, $case);
            self::assertTrue($failure->mayHaveBeenDone(), "{$case}: a 5xx to a purchase may have bought it");
        }
    }

    public function testAPackagePanelsUpdateSendsItsDetailsOrReadsAndSwitches(): void
    {
        $recipe = self::packaged();
        unset($recipe['requests']['update']);

        $provider = $this->provider([self::listing(self::packageUser())], $recipe);
        self::assertTrue($provider->updateClient(new ClientSpec('ali_1', comment: 'x'))->enabled);
        self::assertSame(['GET /clients'], $this->panel->calls(), 'nothing to send: a read');

        $provider = $this->provider([self::listing(self::packageUser()), self::json(200, []), self::listing(self::packageUser(['is_active' => false]))], $recipe);
        self::assertFalse($provider->updateClient(new ClientSpec('ali_1', enabled: false))->enabled);
        self::assertSame(['GET /clients', 'POST /clients/update-is-active', 'GET /clients'], $this->panel->calls());
        self::assertSame(['id' => 'c-1', 'is_active' => false], $this->panel->params(1));

        // Neither terms nor a traffic reset on a package panel; without its details request, no update to send.
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(fn() => $this->provider([], $recipe)->update(new ClientSpec('ali_1'), 'c-1')));
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(fn() => $this->provider([], self::packaged())->resetClientTraffic('ali_1')));
        self::assertSame([], $this->panel->calls());

        $read = $this->provider([self::listing(self::packageUser())], self::packaged())->read('ali_1')->read ?? [];
        self::assertSame(['cp-1', false, 'amoqwert', 'pass1234'], [$read['second_id'], $read['ended'], $read['username'], $read['password']]);
    }

    /**
     * A provider of the fixture's recipe — signing in with a token unless `$recipe` says otherwise — on a fake panel
     * answering `$responses` in order.
     *
     * @param list<Response> $responses
     * @param array<string, mixed>|null $recipe
     */
    private function provider(array $responses, ?array $recipe = null): CustomProvider
    {
        $this->app();
        $this->panel = new FakePanel();
        $this->panel->raw(...$responses);
        $parsed = Recipe::parse($recipe ?? self::recipe());
        $server = new Server(['name' => 'CP', 'driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => self::TOKEN, 'meta' => ['recipe' => $parsed->toArray()]]);

        return $this->service(CustomDriver::class)->connectWith($server, new PanelHttp($this->panel->client(), new NullLogger()), $parsed);
    }

    /** @return array<string, mixed> The fixture's recipe, signing in with the form's token */
    private static function recipe(): array
    {
        $recipe = RecipeTest::marzban();
        $recipe['auth'] = ['mode' => 'token', 'token' => ['in' => 'header', 'name' => 'Authorization', 'value' => 'Bearer {{token}}']];

        return $recipe;
    }

    /** A saved server signing in by password, as the fixture's recipe does. */
    private static function saved(bool $exists = true): Server
    {
        $server = new Server(['name' => 'CP', 'driver' => 'custom', 'base_url' => 'https://panel.example', 'username' => 'admin', 'password' => 'Secret-Pass1', 'api_token' => null, 'proxy_enabled' => false, 'proxy_host' => null, 'proxy_port' => null, 'proxy_username' => null, 'proxy_password' => null, 'meta' => ['recipe' => Recipe::parse(RecipeTest::marzban())->toArray()]]);
        $server->id = 7;
        $server->exists = $exists;

        return $server;
    }

    private function scratchDirOf(PanelTokens $tokens): string
    {
        $directory = (new \ReflectionProperty($tokens, 'directory'))->getValue($tokens);
        self::assertIsString($directory);

        return $directory;
    }

    /**
     * A Marzban-like user.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function user(array $with = []): array
    {
        return $with + [
            'id' => 17,
            'username' => 'ali_1',
            'status' => 'active',
            'used_traffic' => 1024,
            'data_limit' => self::GIB,
            'expire' => Carbon::now()->getTimestamp() + 86400,
            'on_hold_expire_duration' => null,
            'subscription_url' => '/sub/abc',
            'links' => ['vless://u@h.example:443#a'],
            'online_at' => null,
        ];
    }

    /** @return array<string, mixed> The package panel's recipe of the fixtures */
    private static function packaged(): array
    {
        $recipe = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/custom-panel-package.json'), true);
        self::assertIsArray($recipe);

        return $recipe;
    }

    /**
     * A user of the package panel (its Client schema), its plan in use.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function packageUser(array $with = []): array
    {
        return $with + [
            'id' => 'c-1',
            'username' => 'amoqwert',
            'password' => 'pass1234',
            'name' => 'ali_1',
            'is_active' => true,
            'is_expired' => false,
            'count_of_devices' => 1,
            'expire_date' => Carbon::now()->addDays(30)->format('Y-m-d\TH:i:s.u\Z'),
            'subscription_link' => 'https://sub.example/s/abc',
            'active_plan' => ['id' => 'cp-1', 'used_traffic' => 1.5, 'traffic_amount' => 15],
        ];
    }

    /**
     * The package panel's list of users answering a read by name.
     *
     * @param array<string, mixed> ...$users
     */
    private static function listing(array ...$users): Response
    {
        return self::json(200, ['total_clients' => count($users), 'clients' => ['data' => $users]]);
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
