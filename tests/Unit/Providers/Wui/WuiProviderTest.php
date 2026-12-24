<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Wui;

use App\Core\Scheduling\Budget;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Wui\WuiApiException;
use App\Modules\Providers\Drivers\Wui\WuiClient;
use App\Modules\Providers\Drivers\Wui\WuiDriver;
use App\Modules\Providers\Drivers\Wui\WuiProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * The generic ProviderInterface on W-UI: its customers found by a name the panel does not keep unique, and written by
 * their id; its tunnels, several for one customer; a term as a deadline or whole days waiting for the first connection,
 * which it grants once; a plan's users as its files; new keys and a new link, with what the panel's own change leaves
 * working; its links by one prefix; and an operator's token beside the owner's.
 */
final class WuiProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const OWNER = 'wui_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM';
    private const OPERATOR = 'wuo_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM';
    private const TOKEN = 'k9Zt3XvQm1Lr8Yw2Ns6Pb0Hd4Gf7Jc5A';
    private const NOW = '2026-12-24 12:00:00';
    private const GIB = 1024 ** 3;
    private const DAY = 86400;

    private FakePanel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app(); // registers the encrypter the Server casts need
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Budget::setTestNow(null);
        parent::tearDown();
    }

    // --- the connection --------------------------------------------------------------------------------------------

    public function testTheConnectionTestProvesThePanelItsTokenAndItsVersion(): void
    {
        foreach (['v3.4.3', '3.3.0', 'v3.10.0', 'v3.4.4-dev.2'] as $version) {
            $this->provider([self::json(self::meta($version)), self::page([])])->testConnection();
            self::assertSame(['GET /k3x9/api/meta', 'GET /k3x9/api/clients'], $this->panel->calls(), $version);
            self::assertSame('page=1&perPage=1', $this->query(1));
        }

        foreach (['v3.2.0', 'v2.9.9', 'dev', ''] as $version) {
            $provider = $this->provider([self::json(self::meta($version)), self::page([])]);
            $failure = self::failure(static fn() => $provider->testConnection(), $version);
            self::assertInstanceOf(WuiApiException::class, $failure);
            self::assertTrue($failure->unavailable(), "{$version}: nothing is sold on it");
            self::assertStringContainsString(WuiClient::FLOOR, $failure->hint);
        }
    }

    /** /api/meta answers a stranger too, without the version: it is the token that is wrong then, not the panel's age. */
    public function testATokenThePanelDoesNotTakeIsSaidSoAndNotAnOldPanel(): void
    {
        $provider = $this->provider([self::json(self::meta('')), self::refusal(401, 'that access token is not valid')]);
        $failure = self::failure(static fn() => $provider->testConnection());

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Token, $failure->failure);

        $provider = $this->provider([self::json(self::meta()), self::refusal(403, 'this page is not one of yours')], self::OPERATOR);
        $failure = self::failure(static fn() => $provider->testConnection());
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Scope, $failure->failure, 'an admin the owner keeps from the customers');
    }

    public function testAnotherPanelsJsonIsNoConnection(): void
    {
        foreach ([['status' => 'ok'], ['protocols' => ['vless']], [['id' => 1]], ['success' => true, 'obj' => null]] as $body) {
            $provider = $this->provider([self::json($body)]);
            $failure = self::failure(static fn() => $provider->testConnection());
            self::assertInstanceOf(UnexpectedResponseException::class, $failure);
            self::assertSame(WuiClient::HINT_NOT_API, $failure->hint);
        }
    }

    public function testTheHostsVitalsAreTheOwnersToRead(): void
    {
        $status = $this->provider([self::json(self::overview())])->status();

        self::assertSame(['GET /k3x9/api/overview/full'], $this->panel->calls());
        self::assertSame([12.5, 2, 8, 30, 100, 3600, 41], [$status->cpuPercent, $status->memoryUsedBytes, $status->memoryTotalBytes, $status->diskUsedBytes, $status->diskTotalBytes, $status->uptimeSeconds, $status->connections]);
        self::assertSame([CoreState::Running, 'W-UI', 'v3.4.3', ''], [$status->coreState, $status->coreName, $status->coreVersion, $status->coreError]);

        $broken = $this->provider([self::json(self::overview(['enforcementActive' => false, 'enforcementMessage' => 'nft: not found']))])->status();
        self::assertSame([CoreState::Error, 'nft: not found'], [$broken->coreState, $broken->coreError], 'nobody is held to their traffic');

        $provider = $this->provider([self::json(['clients' => []])]);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->status()));

        $provider = $this->provider([], self::OPERATOR);
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->status()));
        self::assertSame([], $this->panel->calls());
    }

    // --- the tunnels -----------------------------------------------------------------------------------------------

    public function testTheTunnelsAreWhatAPlanPicksFrom(): void
    {
        $inbounds = $this->provider([self::json([
            self::tunnel(1, 'wg0', ['clients' => 7]),
            self::tunnel(2, 'awg0', ['mode' => 'amnezia', 'nodeName' => 'frankfurt', 'nodeLocal' => false]),
            self::tunnel(3, 'ovpn', ['protocol' => 'openvpn', 'enabled' => false]),
            self::tunnel(4, 'reality', ['protocol' => 'xray-native', 'listenPort' => 443, 'xray' => ['variant' => 'vless', 'transport' => 'tcp', 'security' => 'reality']]),
            self::tunnel(5, 'de-trojan', ['protocol' => 'xray', 'xui' => ['kind' => 'trojan', 'network' => 'ws', 'security' => 'tls', 'enabled' => false, 'customers' => true]]),
            self::tunnel(6, 'de-mixed', ['protocol' => 'xray', 'xui' => ['kind' => 'mixed', 'enabled' => true, 'customers' => false]]),
            self::tunnel(7, 'de-gone', ['protocol' => 'xray', 'xui' => ['kind' => 'vless', 'enabled' => true, 'customers' => true, 'gone' => true]]),
            self::tunnel(8, 'spent', ['overCapacity' => true]),
            self::tunnel(9, 'ended', ['expired' => true]),
            ['name' => 'no id'],
        ])])->listInbounds();

        self::assertSame(['1', '2', '3', '4', '5', '8', '9'], array_column($inbounds, 'key'), 'an inbound that takes no customers, or is gone from its node, is not sold');
        self::assertSame(['wg0', 'awg0 (frankfurt)', 'ovpn', 'reality', 'de-trojan', 'spent', 'ended'], array_column($inbounds, 'remark'));
        self::assertSame(['wireguard', 'amneziawg', 'openvpn', 'vless', 'trojan', 'wireguard', 'wireguard'], array_column($inbounds, 'protocol'));
        self::assertSame([true, true, false, true, false, false, false], array_column($inbounds, 'enabled'));
        self::assertSame([[443, 'tcp', 'reality'], [51820, 'ws', 'tls'], [51820, null, null]], array_map(static fn(InboundInfo $i): array => [$i->port, $i->network, $i->security], [$inbounds[3], $inbounds[4], $inbounds[0]]));
        self::assertSame([7, 0], [$inbounds[0]->clientCount, $inbounds[1]->clientCount]);
    }

    /** An admin who sees every customer is listed every tunnel, those it may not sell too: what it sells on narrows them. */
    public function testAnOperatorIsShownTheTunnelsItSellsOnWithItsOwnCustomersCounted(): void
    {
        $inbounds = $this->provider([
            self::json([['id' => 2, 'name' => 'wg1', 'protocol' => 'wireguard', 'status' => 'up', 'clients' => 4, 'online' => 1]]),
            self::json([self::tunnel(1, 'wg0', ['clients' => 90]), self::tunnel(2, 'wg1', ['clients' => 0])]),
        ], self::OPERATOR)->listInbounds();

        self::assertSame(['GET /k3x9/api/operator/servers', 'GET /k3x9/api/interfaces'], $this->panel->calls());
        self::assertSame([['2', 4]], array_map(static fn(InboundInfo $i): array => [$i->key, $i->clientCount], $inbounds));
    }

    public function testNoTunnelsIsNoneAndAnObjectIsNoList(): void
    {
        self::assertSame([], $this->provider([self::json([])])->listInbounds());

        $provider = $this->provider([self::json(['status' => 'ok'])]);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->listInbounds()));
    }

    // --- making a customer ----------------------------------------------------------------------------------------

    public function testACustomerIsMadeOnEveryTunnelOfItsPlanOnceItsNameIsFree(): void
    {
        $provider = $this->provider([
            self::page([]),
            self::json(self::customer(['quotaBytes' => 30 * self::GIB, 'deviceLimit' => 2, 'startOnFirstUse' => true, 'durationDays' => 30, 'telegramId' => 42, 'note' => '42 | amir']), 201),
            self::page([self::customer()]),
            self::link(),
        ]);

        $client = $provider->createClient(['1', '3', '1'], new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(30 * self::DAY), 2, 42, '42 | amir'));

        self::assertSame(['GET /k3x9/api/clients', 'POST /k3x9/api/clients', 'GET /k3x9/api/clients', 'GET /k3x9/api/clients/7/subscription'], $this->panel->calls());
        self::assertSame(array_fill(0, 2, 'search=amir_1&page=1&perPage=200&sort=oldest'), [$this->query(0), $this->query(2)], 'looked up before, and once more after: another sale of the name may have found it free too');
        self::assertBody([
            'name' => 'amir_1',
            'interfaceIds' => [1, 3],
            'quotaBytes' => 30 * self::GIB,
            'deviceLimit' => 2,
            'resetCycle' => 'none',
            'enabled' => true,
            'startOnFirstUse' => true,
            'durationDays' => 30,
            'note' => '42 | amir',
            'telegramId' => 42,
        ], $this->panel->params(1));
        self::assertSame(['amir_1', true, 30 * self::GIB, 2, 30 * self::DAY], [$client->name, $client->enabled, $client->totalBytes, $client->ipLimit, $client->expiry->pendingSeconds()]);
        self::assertSame('https://vpn.test:2053/subscribe/' . self::TOKEN, $client->subscriptionUrl);
    }

    public function testEndlessUnlimitedAndSwitchedOffAreSaidAsTheyAre(): void
    {
        $provider = $this->provider([self::page([]), self::json(self::customer(['status' => 'disabled']), 201), self::page([]), self::link()]);

        $client = $provider->createClient(['1'], new ClientSpec('amir_1', enabled: false));

        self::assertBody(['name' => 'amir_1', 'interfaceIds' => [1], 'quotaBytes' => 0, 'deviceLimit' => 0, 'resetCycle' => 'none', 'enabled' => false, 'startOnFirstUse' => false, 'expiresAt' => null], $this->panel->params(1));
        self::assertFalse($client->enabled, 'made switched off in the one write');
        self::assertSame([0, 0, null, null], [$client->totalBytes, $client->ipLimit, $client->expiry->deadline(), $client->expiry->pendingSeconds()]);
    }

    /** The panel lets two customers share a name: the shop refuses the second itself, as the taken name a sale steps over. */
    public function testATakenNameIsRefusedBeforeAnythingIsSentAndANameOrNoteThatHoldsItIsNot(): void
    {
        $provider = $this->provider([self::page([self::customer(['id' => 3, 'name' => 'amir_10']), self::customer()])]);
        $failure = self::failure(static fn() => $provider->createClient(['1'], new ClientSpec('amir_1')));

        self::assertInstanceOf(WuiApiException::class, $failure);
        self::assertSame(409, $failure->httpStatus);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame(['GET /k3x9/api/clients'], $this->panel->calls());

        $others = [self::customer(['id' => 3, 'name' => 'amir_10']), self::customer(['id' => 4, 'name' => 'sara', 'note' => 'friend of amir_1']), self::customer(['id' => 5, 'name' => 'AMIR_1'])];
        $this->provider([self::page($others), self::json(self::customer(), 201), self::page([]), self::link()])->createClient(['1'], new ClientSpec('amir_1'));
        self::assertCount(4, $this->panel->calls());

        // Several by the name are as much of a taken one: which is whose is no question of a sale's.
        $provider = $this->provider([self::page([self::customer(), self::customer(['id' => 8])])]);
        $failure = self::failure(static fn() => $provider->createClient(['1'], new ClientSpec('amir_1')));
        self::assertInstanceOf(WuiApiException::class, $failure);
        self::assertSame(409, $failure->httpStatus);
    }

    /** Two sales of one name at once both find it free: the customer made first keeps it, and the other goes by its own id. */
    public function testOfTwoCustomersMadeAtOnceTheFirstKeepsTheName(): void
    {
        $made = self::json(self::customer(), 201);
        $create = static fn(ProviderInterface $p) => $p->createClient(['1'], new ClientSpec('amir_1'));

        $first = $this->provider([self::page([]), $made, self::page([self::customer(), self::customer(['id' => 8])]), self::link()]);
        self::assertSame('amir_1', $create($first)->name);

        $rival = self::page([self::customer(['id' => 6]), self::customer()]);
        $second = $this->provider([self::page([]), $made, $rival, new Response(204)]);
        $failure = self::failure(static fn() => $create($second));
        self::assertInstanceOf(WuiApiException::class, $failure);
        self::assertSame([409, false], [$failure->httpStatus, $failure->mayHaveBeenDone()], 'the next name is tried');
        self::assertSame('DELETE /k3x9/api/clients/7', $this->panel->calls()[3], 'its own, never the other\'s');

        foreach (['not taken back' => [$rival, self::refusal(500, 'the panel could not finish this', 'internal')], 'not looked up' => [self::refusal(500, 'the panel could not finish this', 'internal')]] as $case => $answers) {
            $provider = $this->provider([self::page([]), $made, ...$answers]);
            self::assertTrue(self::failure(static fn() => $create($provider), $case)->mayHaveBeenDone(), "{$case}: it is there");
        }
    }

    /** What is taken back right after a sale is the customer just made, by its id: its name may be another's too. */
    public function testACustomerJustMadeIsAskedForByItsId(): void
    {
        $provider = $this->provider([self::page([]), self::json(self::customer(), 201), self::page([self::customer()]), self::link(), self::json(self::customer()), new Response(204)]);

        $provider->createClient(['1'], new ClientSpec('amir_1'));
        $provider->deleteClient('amir_1');

        self::assertSame(['GET /k3x9/api/clients/7', 'DELETE /k3x9/api/clients/7'], array_slice($this->panel->calls(), 4));
    }

    /** One known by its id is asked for by it; deleted since, or renamed, its name is looked for again. */
    public function testAKnownCustomerIsReadByItsIdUntilItIsNotThere(): void
    {
        foreach (['deleted' => self::refusal(404, 'Client 7', 'notFound'), 'renamed' => self::json(self::customer(['name' => 'sara']))] as $case => $answer) {
            $provider = $this->provider([self::page([self::customer()]), self::link(), self::json(self::customer(['usedBytes' => 5])), $answer, self::page([])]);

            $provider->findClient('amir_1');
            self::assertSame(5, $provider->findClient('amir_1')?->usedBytes());
            self::assertNull($provider->findClient('amir_1'), $case);
            self::assertSame(['GET /k3x9/api/clients/7', 'GET /k3x9/api/clients/7', 'GET /k3x9/api/clients'], array_slice($this->panel->calls(), 2), $case);
        }

        $provider = $this->provider([self::page([self::customer()]), self::link(), self::json(['status' => 'ok'])]);
        $provider->findClient('amir_1');
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->findClient('amir_1')), 'not understood is not renamed');
    }

    public function testATermFromTheFirstConnectionIsWholeDaysRoundedUp(): void
    {
        foreach ([1 => 1, 3600 => 1, self::DAY => 1, self::DAY + 1 => 2, 3650 * self::DAY => 3650] as $seconds => $days) {
            $provider = $this->provider([self::page([]), self::json(self::customer(['startOnFirstUse' => true, 'durationDays' => $days]), 201), self::page([]), self::link()]);

            $client = $provider->createClient(['1'], new ClientSpec('amir_1', expiry: Expiry::afterFirstUse($seconds)));

            self::assertSame([true, $days], [$this->panel->params(1)['startOnFirstUse'], $this->panel->params(1)['durationDays']]);
            self::assertArrayNotHasKey('expiresAt', $this->panel->params(1));
            self::assertSame($days * self::DAY, $client->expiry->pendingSeconds());
        }
    }

    /** The panel makes no customer already ended; a service moved here after its end is made to end at once instead. */
    public function testADeadlineIsSentInUtcAndOneGoneByIsPutJustAhead(): void
    {
        foreach (['2027-01-23T12:00:00Z' => '2027-01-23T15:30:00+03:30', '2026-12-24T12:02:00Z' => '2026-12-20T00:00:00Z'] as $sent => $deadline) {
            $provider = $this->provider([self::page([]), self::json(self::customer(['expiresAt' => $sent]), 201), self::page([]), self::link()]);
            $client = $provider->createClient(['1'], new ClientSpec('amir_1', expiry: Expiry::at(new \DateTimeImmutable($deadline))));

            self::assertSame([false, $sent], [$this->panel->params(1)['startOnFirstUse'], $this->panel->params(1)['expiresAt']]);
            self::assertSame((new \DateTimeImmutable($sent))->getTimestamp(), $client->expiry->deadline()?->getTimestamp());
        }
    }

    public function testANewCustomerWithOtherLimitsThanWereSentIsTakenBack(): void
    {
        $spec = new ClientSpec('amir_1', self::GIB, Expiry::at(new \DateTimeImmutable('2027-01-23T12:00:00Z')), 2);
        $right = ['quotaBytes' => self::GIB, 'deviceLimit' => 2, 'expiresAt' => '2027-01-23T12:00:00Z'];
        foreach (['quotaBytes' => 5, 'deviceLimit' => 1, 'expiresAt' => '2027-01-01T00:00:00Z'] as $field => $other) {
            $made = self::json(self::customer([$field => $other] + $right), 201);
            $provider = $this->provider([self::page([]), $made, new Response(204)]);
            $failure = self::failure(static fn() => $provider->createClient(['1'], $spec), $field);
            self::assertInstanceOf(WuiApiException::class, $failure);
            self::assertFalse($failure->mayHaveBeenDone(), "{$field}: nothing of it is left");
            self::assertSame('DELETE /k3x9/api/clients/7', $this->panel->calls()[2]);

            $provider = $this->provider([self::page([]), $made, self::refusal(500, 'the panel could not finish this', 'internal')]);
            self::assertTrue(self::failure(static fn() => $provider->createClient(['1'], $spec), $field)->mayHaveBeenDone(), "{$field}: there still");
        }
    }

    public function testATunnelsKeyIsItsId(): void
    {
        foreach ([[], ['wg0'], ['0'], ['-1']] as $keys) {
            $provider = $this->provider([]);
            try {
                $provider->createClient($keys, new ClientSpec('amir_1'));
                self::fail('no tunnel to put the customer on');
            } catch (\InvalidArgumentException) {
                self::assertSame([], $this->panel->calls());
            }
        }
    }

    // --- changing one ---------------------------------------------------------------------------------------------

    public function testAnUpdateSendsTheLimitsAndLeavesTheNameTunnelsAndLinkAlone(): void
    {
        $before = self::customer(['deviceLimit' => 2, 'telegramId' => 42, 'usedBytes' => 5, 'resetCycle' => 'monthly']);
        $after = self::customer(['quotaBytes' => 50 * self::GIB, 'deviceLimit' => 2, 'expiresAt' => '2027-01-23T12:00:00Z', 'usedBytes' => 5]);
        $provider = $this->provider([self::page([$before]), self::json($after), self::link()]);

        $client = $provider->updateClient(new ClientSpec('amir_1', 50 * self::GIB, Expiry::at(new \DateTimeImmutable('2027-01-23T12:00:00Z')), 2, 42, 'renewed'));

        self::assertSame('PATCH /k3x9/api/clients/7', $this->panel->calls()[1]);
        self::assertBody(['quotaBytes' => 50 * self::GIB, 'startOnFirstUse' => false, 'expiresAt' => '2027-01-23T12:00:00Z', 'resetCycle' => 'none', 'status' => 'active', 'note' => 'renewed'], $this->panel->params(1), 'the users as they are: sent again, the panel would drop files the owner added');
        self::assertSame(5, $client->usedBytes());
    }

    public function testUsersAndTheTelegramIdAreSentWhereTheyChange(): void
    {
        $before = self::customer(['deviceLimit' => 1, 'telegramId' => 42]);
        $this->provider([self::page([$before]), self::json(self::customer(['deviceLimit' => 3])), self::link()])->updateClient(new ClientSpec('amir_1', ipLimit: 3));

        self::assertSame([3, 0], [$this->panel->params(1)['deviceLimit'], $this->panel->params(1)['telegramId']], 'handed to a customer without Telegram: no trace of the one before');
        self::assertArrayNotHasKey('note', $this->panel->params(1), 'no comment leaves the panel\'s alone');
    }

    /** A plan whose clock has started waits no more on this panel, whatever it is sent: its next term is a deadline. */
    public function testAWaitIsGivenOnceAndAfterItTheSameDaysAreADeadline(): void
    {
        $spec = new ClientSpec('amir_1', expiry: Expiry::afterFirstUse(self::DAY + 5));

        $client = $this->provider([self::page([self::customer()]), self::json(self::customer(['startOnFirstUse' => true, 'durationDays' => 2])), self::link()])->updateClient($spec);
        self::assertSame([true, 2], [$this->panel->params(1)['startOnFirstUse'], $this->panel->params(1)['durationDays']]);
        self::assertSame(2 * self::DAY, $client->expiry->pendingSeconds());

        $started = self::customer(['startOnFirstUse' => true, 'durationDays' => 30, 'activatedAt' => '2026-11-20T08:00:00.123456789Z', 'expiresAt' => '2026-12-20T08:00:00.123456789Z', 'status' => 'expired']);
        $client = $this->provider([self::page([$started]), self::json(self::customer(['activatedAt' => '2026-11-20T08:00:00Z', 'expiresAt' => '2026-12-26T12:00:00Z'])), self::link()])->updateClient($spec);
        self::assertSame([false, '2026-12-26T12:00:00Z', 'active'], [$this->panel->params(1)['startOnFirstUse'], $this->panel->params(1)['expiresAt'], $this->panel->params(1)['status']]);
        self::assertSame('2026-12-26T12:00:00+00:00', $client->expiry->deadline()?->format('c'));
    }

    /** The hours an owner added to a plan still waiting stay with it: the API sets its days alone. */
    public function testHoursAddedToAWaitAreKept(): void
    {
        $waiting = self::customer(['startOnFirstUse' => true, 'durationDays' => 30, 'durationHours' => 5]);

        $client = $this->provider([self::page([$waiting]), self::json($waiting), self::link()])->updateClient(new ClientSpec('amir_1', expiry: Expiry::afterFirstUse(30 * self::DAY)));

        self::assertSame(30 * self::DAY + 5 * 3600, $client->expiry->pendingSeconds());
    }

    /**
     * On again where its new limits let it run or it was off; one still ended by them is left for the panel to say; and
     * one that was out of traffic is started for a plan without a limit, which the panel does not do by itself.
     */
    public function testAnUpdateSwitchesOnOnlyWhatRuns(): void
    {
        $spent = ['status' => 'exhausted', 'quotaBytes' => 100, 'usedBytes' => 100];
        $cases = [
            'unlimited now' => [$spent, new ClientSpec('amir_1'), 'active'],
            'more traffic' => [$spent, new ClientSpec('amir_1', 101), 'active'],
            'no more traffic' => [$spent, new ClientSpec('amir_1', 100), null],
            'ended still' => [['status' => 'expired'], new ClientSpec('amir_1', expiry: Expiry::at(new \DateTimeImmutable('2026-12-24T11:59:59Z'))), null],
            'off, and its limits passed' => [['status' => 'disabled', 'usedBytes' => 100], new ClientSpec('amir_1', 100), 'active'],
            'to be off' => [[], new ClientSpec('amir_1', enabled: false), 'disabled'],
        ];
        foreach ($cases as $case => [$before, $spec, $status]) {
            $after = self::customer(['quotaBytes' => $spec->totalBytes, 'expiresAt' => $spec->expiry->deadline()?->format('Y-m-d\TH:i:s\Z')]);
            $this->provider([self::page([self::customer($before)]), self::json($after), self::link()])->updateClient($spec);

            self::assertSame($status, $this->panel->params(1)['status'] ?? null, $case);
        }
    }

    public function testAnUpdateIsHeldToTheLimitsItSent(): void
    {
        $spec = new ClientSpec('amir_1', self::GIB, Expiry::afterFirstUse(self::DAY), 2);
        $right = ['quotaBytes' => self::GIB, 'deviceLimit' => 2, 'startOnFirstUse' => true, 'durationDays' => 1];
        $connected = ['activatedAt' => '2026-12-24T12:00:00Z', 'expiresAt' => '2027-01-23T12:00:00Z'];
        foreach ([['quotaBytes' => 1], ['deviceLimit' => 1], ['durationDays' => 2], $connected] as $other) {
            $provider = $this->provider([self::page([self::customer()]), self::json(self::customer($other + $right))]);
            $failure = self::failure(static fn() => $provider->updateClient($spec));

            self::assertInstanceOf(WuiApiException::class, $failure);
            self::assertTrue($failure->mayHaveBeenDone(), 'it is on the panel');
        }
    }

    public function testASwitchIsSentOnlyWhenNotAsAsked(): void
    {
        $cases = [['active', true, null], ['disabled', false, null], ['expired', true, null], ['exhausted', true, null], ['active', false, 'disabled'], ['exhausted', false, 'disabled'], ['disabled', true, 'active']];
        foreach ($cases as [$status, $enabled, $sent]) {
            $this->provider([self::page([self::customer(['status' => $status])]), self::json(self::customer())])->setClientEnabled('amir_1', $enabled);

            self::assertSame($sent === null ? 1 : 2, count($this->panel->calls()), $status);
            if ($sent !== null) {
                self::assertSame(['status' => $sent], $this->panel->params(1));
            }
        }
    }

    public function testADeleteAndAResetGoByTheCustomersId(): void
    {
        $this->provider([self::page([self::customer()]), new Response(204)])->deleteClient('amir_1');
        self::assertSame(['GET /k3x9/api/clients', 'DELETE /k3x9/api/clients/7'], $this->panel->calls());

        $this->provider([self::page([self::customer(['usedBytes' => 9])]), self::json(self::customer())])->resetClientTraffic('amir_1');
        self::assertSame(['GET /k3x9/api/clients', 'POST /k3x9/api/clients/7/reset'], $this->panel->calls());
        self::assertSame('', (string) $this->panel->request(1)->getBody());

        $this->provider([self::page([self::customer()])])->resetClientTraffic('amir_1');
        self::assertCount(1, $this->panel->calls(), 'nothing used: to a capped operator a reset is a sale');

        // Out of traffic by the panel's word though its count is at nothing: the reset is what starts it again.
        $this->provider([self::page([self::customer(['status' => 'exhausted'])]), self::json(self::customer())])->resetClientTraffic('amir_1');
        self::assertSame('POST /k3x9/api/clients/7/reset', $this->panel->calls()[1] ?? null);
    }

    // --- a new link -----------------------------------------------------------------------------------------------

    /** The user of a plan for one may have been given a link of its own too: it is renewed with the rest. */
    public function testNewKeysAndANewLinkAreOneChangeAndTheUsersOwnLinkGoesWithIt(): void
    {
        $provider = $this->provider([self::page([self::customer(['usedBytes' => 9, 'accounts' => [self::file(11), self::signIn(12)]])]), self::link(), self::json([self::tunnel(1, 'wg0'), self::tunnel(3, 'ovpn', ['protocol' => 'openvpn'])]), self::rotated(2), self::json([])]);

        $client = $provider->rotateClientCredentials('amir_1');

        self::assertSame(['GET /k3x9/api/clients', 'GET /k3x9/api/clients/7/subscription', 'GET /k3x9/api/interfaces', 'POST /k3x9/api/clients/7/rotate-keys', 'POST /k3x9/api/clients/7/subscription/users/1/rotate'], $this->panel->calls(), 'nothing left to read once it is done');
        self::assertSame(['subToken' => true], $this->panel->params(3));
        self::assertSame(['https://vpn.test:2053/subscribe/new-token-1', 9, true], [$client->subscriptionUrl, $client->usedBytes(), $client->enabled]);
    }

    public function testEachUsersOwnLinkIsRenewedOnAPlanForSeveral(): void
    {
        $files = [self::file(11, 'device-1'), self::file(12, 'user-2'), self::file(13, 'Device-1', tunnel: 2), self::file(14, 'user-2', tunnel: 2)];
        $this->provider([self::page([self::customer(['accounts' => $files])]), self::link(), self::rotated(4), self::json([]), self::json([])])->rotateClientCredentials('amir_1');

        self::assertSame(['POST /k3x9/api/clients/7/rotate-keys', 'POST /k3x9/api/clients/7/subscription/users/1/rotate', 'POST /k3x9/api/clients/7/subscription/users/2/rotate'], array_slice($this->panel->calls(), 2));
    }

    /**
     * The panel has no new keys for an Xray, sing-box or MASQUE file and says nothing of it: each user gets new files on
     * every tunnel and the old are deleted, its own link with them.
     */
    public function testFilesThePanelHasNoNewKeysForAreMadeAnew(): void
    {
        $files = [self::file(11, 'user-3'), self::xray(12, 'user-3'), self::file(13, 'user-4'), self::xray(14, 'user-4')];
        $made = self::json([self::file(21, 'user-5')], 201);
        $gone = new Response(204);
        $this->provider([self::page([self::customer(['deviceLimit' => 2, 'accounts' => $files])]), self::link(), self::tunnels(), self::rotated(2), $made, $gone, $gone, $made, $gone, $gone])->rotateClientCredentials('amir_1');

        self::assertSame([
            'POST /k3x9/api/clients/7/rotate-keys',
            'POST /k3x9/api/clients/7/devices',
            'DELETE /k3x9/api/devices/11',
            'DELETE /k3x9/api/devices/12',
            'POST /k3x9/api/clients/7/devices',
            'DELETE /k3x9/api/devices/13',
            'DELETE /k3x9/api/devices/14',
        ], array_slice($this->panel->calls(), 3));
        self::assertSame(['user-5', 'user-6'], [$this->panel->params(4)['name'], $this->panel->params(7)['name']], 'names no other user has');
    }

    /**
     * New keys change an IKEv2 file's password alone, and its device may sign in with its certificate, which stays: the
     * file is made anew, under another username, and the old one deleted. An operator is told what its tunnels speak too.
     */
    public function testAnIkev2FileIsMadeAnewSinceItsCertificateOutlivesItsPassword(): void
    {
        $files = [self::file(11), self::xray(12), self::signIn(13)];
        foreach ([self::OWNER, self::OPERATOR] as $token) {
            $gone = new Response(204);
            $this->provider([self::page([self::customer(['deviceLimit' => 1, 'accounts' => $files])]), self::link(), self::json([['id' => 1, 'name' => 'wg0', 'protocol' => 'wireguard'], ['id' => 3, 'name' => 'ike', 'protocol' => 'ikev2'], ['id' => 4, 'name' => 'reality', 'protocol' => 'xray-native']]), self::rotated(2), self::json([], 201), $gone, $gone, $gone], $token)->rotateClientCredentials('amir_1');

            self::assertSame([
                'GET /k3x9/api/clients',
                'GET /k3x9/api/clients/7/subscription',
                'GET /k3x9/api/interfaces',
                'POST /k3x9/api/clients/7/rotate-keys',
                'POST /k3x9/api/clients/7/devices',
                'DELETE /k3x9/api/devices/11',
                'DELETE /k3x9/api/devices/12',
                'DELETE /k3x9/api/devices/13',
            ], $this->panel->calls());
        }

        $this->provider([self::page([self::customer(['accounts' => [self::signIn(13)]])]), self::link(), self::json([['id' => 3, 'protocol' => 'ikev2']]), self::rotated(1), self::json([], 201), new Response(204)])->rotateClientCredentials('amir_1');
        self::assertSame('DELETE /k3x9/api/devices/13', $this->panel->calls()[5], 'with nothing else to make anew');
    }

    /** What a login's tunnel speaks must be known, and nothing is sent until it is. */
    public function testALoginOnATunnelThatIsNotListedIsRefusedBeforeAnyWrite(): void
    {
        foreach (['not listed' => [self::json([self::tunnel(1, 'wg0')]), WuiApiException::class], 'not read' => [self::refusal(500, 'the panel could not finish this', 'internal'), WuiApiException::class], 'no list' => [self::json(['status' => 'ok']), UnexpectedResponseException::class]] as $case => [$answer, $class]) {
            $provider = $this->provider([self::page([self::customer(['accounts' => [self::signIn(12)]])]), self::link(), $answer]);
            $failure = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'), $case);

            self::assertInstanceOf($class, $failure);
            self::assertSame([false, false], [$failure->mayHaveBeenDone(), $failure->maybeInPart()], $case);
            self::assertCount(3, $this->panel->calls());
            if ($case === 'not listed') {
                self::assertInstanceOf(WuiApiException::class, $failure);
                self::assertStringContainsString('Resellers', $failure->hint, 'who gives the tunnel back, and where');
                self::assertStringNotContainsString('پلن', $failure->hint, 'a service there is: no plan to change');
            }
        }
    }

    /**
     * A new file goes on every tunnel of the customer's, and the panel refuses it for one it cannot go on — once its keys
     * and link are new, at every try. Each such tunnel is refused before anything is sent, saying what to do about it.
     */
    public function testFilesThatCannotBeMadeAnewAreRefusedBeforeAnyWrite(): void
    {
        $native = self::tunnel(4, 'reality', ['protocol' => 'xray-native']);
        $inbound = static fn(array $xui): array => self::tunnel(4, 'de', ['protocol' => 'xray', 'xui' => $xui + ['kind' => 'vless', 'enabled' => true, 'customers' => true]]);
        $narrowed = [['id' => 1, 'name' => 'wg0', 'protocol' => 'wireguard', 'nodeName' => '', 'enabled' => true]];
        $cases = [
            'the Xray tunnel taken back' => [self::OPERATOR, [$narrowed], 'Access'],
            'the WireGuard tunnel taken back' => [self::OPERATOR, [[['id' => 4, 'protocol' => 'xray', 'nodeName' => '']]], 'Access'],
            'an admin listed all it may not sell' => [self::OPERATOR, [[self::tunnel(1, 'wg0'), $native], [['id' => 1, 'protocol' => 'wireguard']]], 'Access'],
            'the tunnel deleted' => [self::OWNER, [[self::tunnel(1, 'wg0')]], 'Servers this customer can use'],
            'the inbound gone from its node' => [self::OWNER, [[self::tunnel(1, 'wg0'), $inbound(['gone' => true])]], '3x-ui'],
            'the inbound taking no customers' => [self::OWNER, [[self::tunnel(1, 'wg0'), $inbound(['customers' => false])]], '3x-ui'],
        ];
        foreach ($cases as $case => [$token, $lists, $says]) {
            $provider = $this->provider([self::page([self::customer(['accounts' => [self::file(11), self::xray(12)]])]), self::link(), ...array_map(self::json(...), $lists)], $token);
            $failure = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'), $case);

            self::assertInstanceOf(WuiApiException::class, $failure, $case);
            self::assertSame([false, false], [$failure->mayHaveBeenDone(), $failure->maybeInPart()], $case);
            self::assertStringContainsString($says, $failure->hint, $case);
            self::assertSame([], array_filter($this->panel->calls(), static fn(string $call): bool => !str_starts_with($call, 'GET ')), "{$case}: no write");
        }

        // Sold on both, and an inbound a narrowed operator is told nothing more of: made anew.
        $both = [['id' => 1, 'protocol' => 'wireguard'], ['id' => 4, 'protocol' => 'xray']];
        foreach (['narrowed' => [$both], 'told all' => [[self::tunnel(1, 'wg0'), $inbound([])], $both]] as $case => $lists) {
            $gone = new Response(204);
            $this->provider([self::page([self::customer(['accounts' => [self::file(11), self::xray(12)]])]), self::link(), ...array_map(self::json(...), $lists), ...[self::rotated(1), self::json([], 201), $gone, $gone]], self::OPERATOR)->rotateClientCredentials('amir_1');
            self::assertCount(6 + count($lists), $this->panel->calls(), $case);
        }
    }

    /** What is read before the new link — the link's prefix, the tunnels, what an operator sells on —, lost: nothing was sent. */
    public function testAReadBeforeTheNewLinkThatFailsSentNothing(): void
    {
        $reads = [self::page([self::customer(['accounts' => [self::xray(11)]])]), self::link(), self::tunnels(), self::json([['id' => 4]])];
        foreach (['the prefix' => 1, 'the tunnels' => 2, 'the operator\'s servers' => 3] as $case => $before) {
            $provider = $this->provider([...array_slice($reads, 0, $before), PanelFailures::curl(PanelFailures::TIMEOUT)], self::OPERATOR);
            $failure = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'), $case);

            self::assertSame([false, false], [$failure->mayHaveBeenDone(), $failure->maybeInPart()], $case);
            self::assertCount($before + 1, $this->panel->calls(), $case);
        }
    }

    /** The oldest user first, however the panel lists the files: of a user too many, the newest is the one not made anew. */
    public function testFilesAreTakenInTheOrderTheyWereIssued(): void
    {
        $gone = new Response(204);
        $listed = [self::xray(31, 'phone'), self::xray(12, 'laptop'), self::xray(11, 'laptop')];
        $this->provider([self::page([self::customer(['deviceLimit' => 1, 'accounts' => $listed])]), self::link(), self::tunnels(), self::rotated(0), self::json([], 201), $gone, $gone, $gone])->rotateClientCredentials('amir_1');

        self::assertSame(['POST /k3x9/api/clients/7/devices', 'DELETE /k3x9/api/devices/11', 'DELETE /k3x9/api/devices/12', 'DELETE /k3x9/api/devices/31'], array_slice($this->panel->calls(), 4));
    }

    /** A try stopped between a new file and the old one's end leaves one user too many: the next makes the plan's alone. */
    public function testARetryLeavesNoUserBeyondThePlans(): void
    {
        $gone = new Response(204);
        $left = [self::xray(11, 'device-1'), self::xray(21, 'user-2')];
        $this->provider([self::page([self::customer(['deviceLimit' => 1, 'accounts' => $left])]), self::link(), self::tunnels(), self::rotated(0), self::json([], 201), $gone, $gone])->rotateClientCredentials('amir_1');
        self::assertSame(['POST /k3x9/api/clients/7/devices', 'DELETE /k3x9/api/devices/11', 'DELETE /k3x9/api/devices/21'], array_slice($this->panel->calls(), 4));
        self::assertSame('user-3', $this->panel->params(4)['name']);

        $this->provider([self::page([self::customer(['deviceLimit' => 0, 'accounts' => $left])]), self::link(), self::tunnels(), self::rotated(0), self::json([], 201), $gone, self::json([], 201), $gone])->rotateClientCredentials('amir_1');
        self::assertCount(8, $this->panel->calls(), 'without a limit there is none too many');
    }

    public function testACustomerWithoutAFileHasItsLinkAloneRenewed(): void
    {
        $answers = [self::page([self::customer(['accounts' => []])]), self::link()];
        $client = $this->provider([...$answers, self::rotated(0)])->rotateClientCredentials('amir_1');

        self::assertSame('POST /k3x9/api/clients/7/subscription/rotate', $this->panel->calls()[2], 'the panel refuses new keys for no files');
        self::assertStringEndsWith('/new-token-1', (string) $client->subscriptionUrl);

        // It is the whole of the change: its answer lost, the link found there says whether it was made.
        $provider = $this->provider([...$answers, PanelFailures::curl(PanelFailures::TIMEOUT)]);
        $failure = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'));
        self::assertSame([true, false], [$failure->mayHaveBeenDone(), $failure->maybeInPart()]);
    }

    /**
     * The first step's answer lost: its new link may be there, and is then no word on the files it leaves working — nor is
     * the panel's «No client 7», which it says of any error of its database once the keys were kept.
     */
    public function testAFirstStepWithoutAnAnswerMayBeThereInPart(): void
    {
        $lost = ['no link said' => [self::json(['rotated' => 1]), true], 'its link not read back' => [self::refusal(404, 'No client 7', 'notFound'), true]] + PanelFailures::all();
        foreach (['a WireGuard file' => self::file(11), 'an Xray file' => self::xray(11)] as $kind => $file) {
            foreach ($lost as $case => [$answer, $mayHave]) {
                $provider = $this->provider([self::page([self::customer(['accounts' => [$file]])]), self::link(), ...(isset($file['publicKey']) ? [] : [self::tunnels()]), $answer]);
                $failure = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'), $case);

                self::assertSame([$mayHave, $mayHave], [$failure->mayHaveBeenDone(), $failure->maybeInPart()], "{$kind}: {$case}");
                self::assertNotInstanceOf(NotFoundException::class, $failure);
            }
        }
    }

    public function testAFailureAfterTheNewLinkLeavesTheChangeThereInPart(): void
    {
        $refused = self::refusal(400, 'Every address on wg0 is in use', 'interface.addressesExhausted');
        $lost = self::refusal(404, 'No client 7', 'notFound');
        foreach (['a user\'s link' => [self::file(11), [$refused]], 'a user\'s link, by a fault' => [self::file(11), [$lost]], 'a new file' => [self::xray(11), [$refused]], 'an old file' => [self::xray(11), [self::json([], 201), $refused]]] as $case => [$file, $answers]) {
            $provider = $this->provider([self::page([self::customer(['accounts' => [$file]])]), self::link(), ...(isset($file['publicKey']) ? [] : [self::tunnels()]), self::rotated(1), ...$answers]);
            $failure = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'), $case);

            self::assertTrue($failure->mayHaveBeenDone() && $failure->maybeInPart(), "{$case}: the new link is no word on the rest");
            self::assertNotInstanceOf(NotFoundException::class, $failure, $case);
        }
    }

    /** What the shop holds a service by is time, eight of the panel's timeouts: a plan of many users is not refused, a slow panel is not waited for past it. */
    public function testANewLinkBeginsNothingItsTimeCannotHold(): void
    {
        $users = array_map(static fn(int $i): array => self::xray($i, "user-{$i}"), range(1, 20));
        $steps = array_merge(...array_fill(0, 20, [self::json([], 201), new Response(204)]));
        $this->provider([self::page([self::customer(['deviceLimit' => 20, 'accounts' => $users])]), self::link(), self::tunnels(), self::rotated(0), ...$steps])->rotateClientCredentials('amir_1');
        self::assertCount(44, $this->panel->calls());

        // Once the answer that uses the time up has come, no other request is begun: before a new file, before an old
        // one's end, before each user's link.
        $xray = [[self::xray(11)], [self::tunnels(), self::rotated(0), self::json([], 201), new Response(204)]];
        $links = [[self::file(11, 'user-1'), self::file(12, 'user-2')], [self::rotated(2), self::json([]), self::json([])]];
        foreach (['a new file' => [$xray, 4], 'an old file' => [$xray, 5], 'a user\'s link' => [$links, 3], 'the next user\'s link' => [$links, 4]] as $case => [[$files, $steps], $answers]) {
            Budget::setTestNow(1000.0);
            $this->provider([self::page([self::customer(['accounts' => $files])]), self::link(), ...$steps]);
            $slowly = function (RequestInterface $request, array $options) use ($answers): PromiseInterface {
                // A timeout of ten seconds: seven of them are the most a request may begin after.
                Budget::setTestNow(count($this->panel->history) + 1 < $answers ? 1070.0 : 1070.5);

                return ($this->panel)($request, $options);
            };
            $connection = new PanelConnection('https://vpn.test:2053/k3x9', timeout: 10);
            $slow = new WuiProvider(new WuiClient(new PanelHttp(new Client(['handler' => HandlerStack::create($slowly)]), new NullLogger()), $connection, new PanelCredentials(AuthMode::Token, token: self::OWNER)), $connection);
            $failure = self::failure(static fn() => $slow->rotateClientCredentials('amir_1'), $case);

            self::assertInstanceOf(WuiApiException::class, $failure, $case);
            self::assertTrue($failure->maybeInPart(), $case);
            self::assertCount($answers, $this->panel->calls(), "{$case}: not begun");
        }
    }

    // --- a customer brought in from a node ------------------------------------------------------------------------

    /** W-UI neither renews nor removes, on a 3x-ui or Pasarguard node, a user it found there: its config would work on. */
    public function testANewLinkIsRefusedForACustomerBroughtInFromANode(): void
    {
        $provider = $this->provider([self::page([self::customer(['accounts' => [self::file(11), ['adopted' => 'alice@node'] + self::xray(12)]])])]);
        $failure = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'));

        self::assertInstanceOf(WuiApiException::class, $failure);
        self::assertSame([false, false], [$failure->mayHaveBeenDone(), $failure->unavailable()]);
        self::assertStringContainsString('3x-ui', $failure->hint);
        self::assertSame(['GET /k3x9/api/clients'], $this->panel->calls(), 'before any write');
    }

    /**
     * Its delete is a switch-off first, failing as not done yet, and a delete once the node has had the time to hear: the
     * panel took its limits off on the node, and a user deleted here alone would work there for nothing.
     */
    public function testACustomerBroughtInFromANodeIsSwitchedOffBeforeItIsDeleted(): void
    {
        $brought = static fn(string $status, ?string $changed = null): Response => self::page([self::customer(['status' => $status, 'updatedAt' => $changed, 'accounts' => [['adopted' => 'alice@node', 'nodeId' => 3] + self::xray(12)]])]);
        $node = static fn(?string $seen, array $overrides = []): Response => self::json([['id' => 1, 'enabled' => true, 'reachable' => false, 'lastSeenAt' => null], $overrides + ['id' => 3, 'enabled' => true, 'reachable' => true, 'lastSeenAt' => $seen]]);

        $provider = $this->provider([$brought('active', '2026-12-20T00:00:00Z'), self::json(self::customer(['status' => 'disabled']))]);
        $failure = self::failure(static fn() => $provider->deleteClient('amir_1'));
        self::assertInstanceOf(WuiApiException::class, $failure, 'no NotFoundException, which counts as deleted');
        self::assertSame([true, false], [$failure->mayHaveBeenDone(), $failure->unavailable()], 'the shop looks, finds it off, and keeps it to delete later');
        self::assertSame(['status' => 'disabled'], $this->panel->params(1));
        self::assertCount(2, $this->panel->calls());

        // Both moments are the panel's, however far its clock is from the shop's: hours behind, right, hours ahead.
        foreach (['2026-12-24T03:00:' => 'disabled', '2026-12-24T12:00:' => 'expired', '2026-12-24T21:00:' => 'exhausted'] as $minute => $status) {
            $provider = $this->provider([$brought($status, "{$minute}00Z"), $node("{$minute}49.9Z"), new Response(204)]);
            self::assertFalse(self::failure(static fn() => $provider->deleteClient('amir_1'), $minute)->mayHaveBeenDone());
            self::assertSame(['GET /k3x9/api/clients', 'GET /k3x9/api/nodes'], $this->panel->calls(), "{$minute}: its node may not have heard yet");

            $this->provider([$brought($status, "{$minute}00Z"), $node("{$minute}50Z"), new Response(204)])->deleteClient('amir_1');
            self::assertSame('DELETE /k3x9/api/clients/7', $this->panel->calls()[2], "{$minute}: off on its node");
        }

        // However long ago: a node that is down, switched off in the panel, not listed or never seen was told nothing.
        foreach (['down' => ['reachable' => false], 'switched off' => ['enabled' => false], 'not listed' => ['id' => 4], 'never seen' => ['lastSeenAt' => null]] as $case => $other) {
            $provider = $this->provider([$brought('disabled', '2026-12-20T00:00:00Z'), $node('2026-12-24T12:00:00Z', $other), new Response(204)]);
            $failure = self::failure(static fn() => $provider->deleteClient('amir_1'), $case);
            self::assertInstanceOf(WuiApiException::class, $failure);
            self::assertFalse($failure->mayHaveBeenDone());
            self::assertStringContainsString('Nodes', $failure->hint);
            self::assertStringContainsString('دست‌کم یک دقیقه بعد از در دسترس شدن نود', $failure->hint);
            self::assertSame(['GET /k3x9/api/clients', 'GET /k3x9/api/nodes'], $this->panel->calls(), $case);
        }
        $provider = $this->provider([$brought('disabled', '2026-12-20T00:00:00Z'), PanelFailures::curl(PanelFailures::TIMEOUT)]);
        self::assertFalse(self::failure(static fn() => $provider->deleteClient('amir_1'))->mayHaveBeenDone(), 'the nodes unread: no delete was sent');

        // An operator's token may not ask of a node: the wait is all there is, by a clock that may be up to an hour ahead.
        foreach (['2026-12-24T11:59:20Z', '2026-12-24T12:01:00Z', '2026-12-24T12:59:59Z'] as $changed) {
            $provider = $this->provider([$brought('disabled', $changed), new Response(204)], self::OPERATOR);
            self::assertFalse(self::failure(static fn() => $provider->deleteClient('amir_1'), $changed)->mayHaveBeenDone());
            self::assertCount(1, $this->panel->calls(), "{$changed}: nothing sent");
        }
        foreach (['2026-12-24T11:59:10Z', '2026-12-24T13:00:00Z'] as $changed) {
            $this->provider([$brought('disabled', $changed), new Response(204)], self::OPERATOR)->deleteClient('amir_1');
            self::assertSame('DELETE /k3x9/api/clients/7', $this->panel->calls()[1], $changed);
        }
    }

    // --- writes that fail -----------------------------------------------------------------------------------------

    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $there = self::customer(['usedBytes' => 5]);
        foreach (self::writes() as $write => $call) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $before = [self::page($write === 'create' ? [] : [$there]), ...($write === 'rotate' ? [self::link()] : [])];
                $provider = $this->provider([...$before, $failure]);

                self::assertSame($mayHave, self::failure(static fn() => $call($provider), "{$write}: {$case}")->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertCount(count($before) + 1, $this->panel->calls(), "{$write}: {$case}: sent once");
            }
        }
    }

    public function testAReadBeforeAWriteThatFailsSentNoWrite(): void
    {
        foreach (self::writes() as $write => $call) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider([$failure]);

                self::assertFalse(self::failure(static fn() => $call($provider), "{$write}: {$case}")->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertCount(1, $this->panel->calls());
            }
        }
    }

    /** The panel's word for a database another change held: nothing was changed, though it is a 5xx. */
    public function testABusyDatabaseChangedNothing(): void
    {
        foreach (self::writes() as $write => $call) {
            $provider = $this->provider([self::page($write === 'create' ? [] : [self::customer(['usedBytes' => 5])]), ...($write === 'rotate' ? [self::link()] : []), self::refusal(503, 'the panel\'s database was busy writing another change', 'database.busy')]);

            self::assertFalse(self::failure(static fn() => $call($provider), $write)->mayHaveBeenDone(), $write);
        }
    }

    public function testAWriteAnsweredWithoutTheCustomerOrWhoseLinkCannotBeReadMayHaveBeenDone(): void
    {
        $spec = new ClientSpec('amir_1');
        $writes = ['create' => [[], static fn(ProviderInterface $p) => $p->createClient(['1'], $spec)], 'update' => [[self::customer()], static fn(ProviderInterface $p) => $p->updateClient($spec)]];
        foreach ($writes as $write => [$rows, $call]) {
            foreach ([[], ['status' => 'ok'], self::customer(['name' => 'sara'])] as $answer) {
                $provider = $this->provider([self::page($rows), self::json($answer)]);
                self::assertTrue(self::failure(static fn() => $call($provider), $write)->mayHaveBeenDone(), $write);
            }
            $provider = $this->provider([self::page($rows), self::json(self::customer()), ...($write === 'create' ? [self::page([])] : []), PanelFailures::curl('cURL error 7: Failed to connect to vpn.test port 2053: Connection refused')]);
            self::assertTrue(self::failure(static fn() => $call($provider), $write)->mayHaveBeenDone(), "{$write}: the link unread");
        }
    }

    public function testEveryWriteOnACustomerThePanelDoesNotHaveIsNotFound(): void
    {
        foreach (array_diff_key(self::writes(), ['create' => true]) as $write => $call) {
            $provider = $this->provider([self::page([self::customer(['name' => 'amir_10'])])]);
            self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider), $write));
            self::assertCount(1, $this->panel->calls(), $write);

            $provider = $this->provider([self::page([self::customer(['usedBytes' => 5])]), ...($write === 'rotate' ? [self::link()] : []), self::refusal(404, 'Client 7', 'notFound')]);
            self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider), $write), "{$write}: deleted meanwhile");
        }
    }

    // --- reading --------------------------------------------------------------------------------------------------

    public function testACustomerIsReadWithItsCountersTermLinkAndPresence(): void
    {
        $client = $this->provider([self::page([self::customer(['quotaBytes' => 100, 'usedBytes' => 30, 'upBytes' => 10, 'downBytes' => 15, 'deviceLimit' => 2, 'onlineNow' => 1, 'expiresAt' => '2027-01-23T12:00:00.5Z', 'accounts' => [self::file(11, seen: '2026-12-24T11:00:00Z'), self::file(12, seen: '2026-12-24T11:30:00.25Z'), self::file(13)]])]), self::link()])->findClient('amir_1', presence: true);

        self::assertNotNull($client);
        self::assertSame([10, 20, 30], [$client->uploadBytes, $client->downloadBytes, $client->usedBytes()], 'what has no direction counts as received');
        self::assertSame('2027-01-23T12:00:00+00:00', $client->expiry->deadline()?->format('c'));
        self::assertSame('2026-12-24T11:30:00+00:00', $client->lastOnlineAt?->format('c'));
        self::assertSame([true, 2, true], [$client->online, $client->ipLimit, $client->enabled]);

        self::assertNull($this->provider([self::page([])])->findClient('amir_1'));
        self::assertNull($this->provider([self::page([self::customer()]), self::link()])->findClient('amir_1')?->online, 'not asked');
    }

    /** The panel counts no connection on its own Xray, sing-box and MASQUE tunnels: a file seen lately says it there. */
    public function testPresenceIsAConnectionOrAFileSeenLatelyOfACustomerWhoIsServed(): void
    {
        $lately = ['accounts' => [self::xray(11, seen: '2026-12-24T11:57:00Z')]];
        $cases = [[$lately, true], [['accounts' => [self::xray(11, seen: '2026-12-24T11:56:59Z')]], false], [['accounts' => null], false], [['status' => 'disabled'] + $lately, false], [['ownerPaused' => 'termEnded'] + $lately, false]];
        foreach ($cases as [$customer, $online]) {
            self::assertSame($online, $this->provider([self::page([self::customer($customer)]), self::link()])->findClient('amir_1', presence: true)?->online);
        }
    }

    public function testOneEndedByItsTimeOrTrafficIsStillSwitchedOn(): void
    {
        foreach (['active' => true, 'expired' => true, 'exhausted' => true, 'disabled' => false] as $status => $enabled) {
            self::assertSame($enabled, $this->provider([self::page([self::customer(['status' => $status])]), self::link()])->findClient('amir_1')?->enabled, $status);
        }
    }

    public function testTwoCustomersByOneNameAreNeverGuessedBetween(): void
    {
        $two = [self::customer(), self::customer(['id' => 8])];
        $provider = $this->provider([self::page($two)]);
        $failure = self::failure(static fn() => $provider->findClient('amir_1'));

        self::assertInstanceOf(WuiApiException::class, $failure);
        self::assertFalse($failure->unavailable(), 'about this name alone');
        self::assertStringContainsString('Clients', $failure->hint);

        $clients = $this->provider([self::page([...$two, self::customer(['id' => 9, 'name' => 'sara'])]), self::link()])->listClients();
        self::assertSame(['sara'], array_column($clients, 'name'), 'left out of the list, so the sync asks for the name and is told');
    }

    public function testEveryCustomerIsListedPageByPageWithOneReadOfTheLinksPrefix(): void
    {
        $many = array_map(static fn(int $i): array => self::customer(['id' => $i, 'name' => "amir_{$i}", 'subId' => "token-of-{$i}"]), range(1, 201));
        $clients = $this->provider([self::page(array_slice($many, 0, 200), 201), self::link('token-of-1'), self::page(array_slice($many, 200), 201)])->listClients();

        self::assertCount(201, $clients);
        self::assertSame(['GET /k3x9/api/clients', 'GET /k3x9/api/clients/1/subscription', 'GET /k3x9/api/clients'], $this->panel->calls());
        self::assertSame(['page=1&perPage=200&sort=oldest', 'page=2&perPage=200&sort=oldest'], [$this->query(0), $this->query(2)]);
        self::assertSame('https://vpn.test:2053/subscribe/token-of-201', $clients[200]->subscriptionUrl);

        self::assertSame([], $this->provider([self::page([])])->listClients());
    }

    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        $reads = [
            'a customer' => static fn(ProviderInterface $p) => $p->findClient('amir_1'),
            'every customer' => static fn(ProviderInterface $p) => $p->listClients(),
            'a link\'s' => static fn(ProviderInterface $p) => $p->findClientByLink(self::claimed('https://vpn.test/subscribe/' . self::TOKEN)),
            'the tunnels' => static fn(ProviderInterface $p) => $p->listInbounds(),
            'the configs' => static fn(ProviderInterface $p) => $p->configsOf('amir_1'),
            'the link service' => static fn(ProviderInterface $p) => $p->servesSubscriptions(),
            'the status' => static fn(ProviderInterface $p) => $p->status(),
            'the connection test' => static fn(ProviderInterface $p) => $p->testConnection(),
        ];
        foreach ($reads as $read => $call) {
            foreach ([...array_map(static fn(array $case): NetworkException|Response => $case[0], array_values(PanelFailures::all())), self::json(['status' => 'ok']), self::json(['items' => [['name' => 'amir_1']], 'total' => 1])] as $failure) {
                $provider = $this->provider([$failure]);

                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider), $read), $read);
            }
        }
    }

    // --- links ----------------------------------------------------------------------------------------------------

    /**
     * The panel writes plain http before its own address unless its settings name another, on HTTPS too, where that opens
     * nothing: the same host and port is given as the shop reaches it. Any other address is the owner's own choice.
     */
    public function testALinkOnThePanelsOwnAddressIsGivenAsThePanelIsReached(): void
    {
        $links = [
            ['https://vpn.test:2053/k3x9', 'http://vpn.test:2053/subscribe/', 'https://vpn.test:2053/subscribe/'],
            ['https://vpn.test/k3x9', 'http://VPN.test/subscribe/', 'https://vpn.test/subscribe/'],
            ['https://vpn.test:2053', 'http://vpn.test:2096/subscribe/', 'http://vpn.test:2096/subscribe/'],
            ['https://vpn.test:2053', 'https://sub.example.com/s/', 'https://sub.example.com/s/'],
            ['http://10.0.0.5:2053/k3x9', 'http://10.0.0.5:2053/subscribe/', 'http://10.0.0.5:2053/subscribe/'],
        ];
        foreach ($links as [$address, $said, $given]) {
            $client = $this->provider([self::page([self::customer()]), self::link(prefix: $said)], address: $address)->findClient('amir_1');
            self::assertSame($given . self::TOKEN, $client?->subscriptionUrl, $address);
        }

        $own = $this->provider([self::page([self::customer()]), self::link()], meta: ['subscription_url' => 'https://sub.example.com/s/'])->findClient('amir_1');
        self::assertSame('https://sub.example.com/s/' . self::TOKEN, $own?->subscriptionUrl);
    }

    public function testNoLinkIsGivenWhileThePanelServesNone(): void
    {
        self::assertNull($this->provider([self::page([self::customer()]), self::link(enabled: false)])->findClient('amir_1')?->subscriptionUrl);

        foreach ([true, false] as $on) {
            self::assertSame($on, $this->provider([self::json(['enabled' => $on, 'path' => '/subscribe/'])])->servesSubscriptions());
            self::assertSame(['GET /k3x9/api/subscription'], $this->panel->calls());

            self::assertSame($on, $this->provider([self::page([self::customer()], 40), self::link(enabled: $on)], self::OPERATOR)->servesSubscriptions(), 'the settings are the owner\'s to read');
            self::assertSame(['GET /k3x9/api/clients', 'GET /k3x9/api/clients/7/subscription'], $this->panel->calls());
        }
        self::assertTrue($this->provider([self::page([])], self::OPERATOR)->servesSubscriptions(), 'no customer to ask by yet');
    }

    /** A yes holds for the names one sale tries; a no, and the links read under it, only until it is asked again. */
    public function testThePanelsWordOnItsLinksIsKeptAMoment(): void
    {
        $on = static fn(bool $on): Response => self::json(['enabled' => $on, 'path' => '/subscribe/']);
        $provider = $this->provider([$on(true), $on(false), $on(false)]);
        self::assertSame([true, true], [$provider->servesSubscriptions(), $provider->servesSubscriptions()]);
        self::assertCount(1, $this->panel->calls());
        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        self::assertSame([false, false], [$provider->servesSubscriptions(), $provider->servesSubscriptions()]);

        $provider = $this->provider([self::page([self::customer()]), self::link(enabled: false), $on(true), self::json(self::customer()), self::link()]);
        self::assertNull($provider->findClient('amir_1')?->subscriptionUrl);
        self::assertTrue($provider->servesSubscriptions());
        self::assertNotNull($provider->findClient('amir_1')?->subscriptionUrl, 'switched on meanwhile');
    }

    /** The panel says «No client 7» of any error as it reads a link: never that the customer it just listed is gone. */
    public function testALinkThatCannotBeReadIsNoCustomerGone(): void
    {
        $provider = $this->provider([self::page([self::customer()]), self::refusal(404, 'No client 7', 'notFound')]);

        self::assertInstanceOf(WuiApiException::class, self::failure(static fn() => $provider->findClient('amir_1')));
    }

    /** A node's inbound has no link until the node's next round: the panel's bare fault then is said for what it is. */
    public function testConfigsThePanelCannotRenderYetSayWhatToDeliverInstead(): void
    {
        $provider = $this->provider([self::page([self::customer(['accounts' => [self::xray(11)]])]), self::refusal(500, 'the panel could not finish this: an unexpected fault, logged under reference 1a2b3c4d', 'internal')]);
        $failure = self::failure(static fn() => $provider->configsOf('amir_1'));

        self::assertInstanceOf(WuiApiException::class, $failure);
        self::assertSame([500, false], [$failure->httpStatus, $failure->unavailable()]);
        self::assertStringContainsString('«تحویل سرویس»', $failure->hint);
        self::assertStringContainsString('1a2b3c4d', $failure->panelMessage, 'the reference in the panel\'s log');
    }

    public function testACustomerWithoutATokenIsGivenOneAndALinkThatIsNotItsIsAFailure(): void
    {
        // Go leaves an empty id out of its answer.
        $client = $this->provider([self::page([array_diff_key(self::customer(), ['subId' => true])]), self::link('fresh-token-1')])->findClient('amir_1');
        self::assertSame('https://vpn.test:2053/subscribe/fresh-token-1', $client?->subscriptionUrl);

        foreach ([['link' => 'http://vpn.test/subscribe/x', 'token' => 'y', 'enabled' => true], ['link' => '', 'token' => '', 'enabled' => true], ['link' => 'http://vpn.test/s/abc', 'token' => 'abc'], []] as $answer) {
            $provider = $this->provider([self::page([self::customer()]), self::json($answer)]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->findClient('amir_1')));
        }
    }

    public function testACustomerIsClaimedByItsLinksTokenAlone(): void
    {
        $customers = self::page([self::customer(['id' => 3, 'name' => 'sara', 'subId' => 'another-token-1']), self::customer()]);

        $client = $this->provider([$customers, self::link()])->findClientByLink(self::claimed('https://old.example/subscribe/' . self::TOKEN));
        self::assertSame('amir_1', $client?->name);
        self::assertNull($this->provider([$customers])->findClientByLink(self::claimed('https://vpn.test/subscribe/' . strtolower(self::TOKEN))), 'a token is matched as it is');
        self::assertNull($this->provider([])->findClientByLink(self::claimed('vless://b1c0e3f4-1234-4abc-8def-0123456789ab@vpn.test:443')), 'a config is asked nothing of');
        self::assertSame([], $this->panel->calls());
    }

    /** An operator may type the id of a link: one that is the customer's name would give it to whoever guesses that. */
    public function testALinkWhoseTokenIsOnlyTheCustomersNameClaimsNothing(): void
    {
        foreach (['ali_reza1', 'Ali_Reza1'] as $token) {
            self::assertNull($this->provider([self::page([self::customer(['name' => 'ali_reza1', 'subId' => $token])]), self::link($token)])->findClientByLink(self::claimed("https://anything.example/{$token}")), $token);
        }
        self::assertNotNull($this->provider([self::page([self::customer(['name' => 'ali_reza1', 'subId' => 'ali_reza1-x7Kq'])]), self::link('ali_reza1-x7Kq')])->findClientByLink(self::claimed('https://anything.example/ali_reza1-x7Kq')));
    }

    /** A number no plan has must not break the read of everyone else: the panel's longest is what it is taken for. */
    public function testAnAbsurdWaitIsTheLongestThereIs(): void
    {
        foreach ([['durationDays' => 200_000_000_000_000], ['durationDays' => 9_000_000_000_000_000_000, 'durationHours' => 9_000_000_000_000_000_000]] as $wait) {
            $clients = $this->provider([self::page([self::customer(['startOnFirstUse' => true] + $wait), self::customer(['id' => 8, 'name' => 'sara'])]), self::link()])->listClients();

            self::assertCount(2, $clients);
            self::assertGreaterThanOrEqual(36_000 * self::DAY, $clients[0]->expiry->pendingSeconds());
        }
    }

    /** What a panel says its version is may be anything, the token it was sent among it: it is shown as a version alone. */
    public function testAVersionIsShownMaskedAndCut(): void
    {
        $provider = $this->provider([self::json(self::meta('build ' . self::OWNER . ' ' . str_repeat('x<b>', 1200))), self::page([])]);
        $failure = self::failure(static fn() => $provider->testConnection());

        self::assertInstanceOf(WuiApiException::class, $failure);
        foreach ([$failure->getMessage(), $failure->panelMessage, $failure->hint] as $said) {
            self::assertStringNotContainsString(substr(self::OWNER, 0, 12), $said);
            self::assertStringNotContainsString('<', $said);
            self::assertLessThan(300, mb_strlen($said));
        }

        // The token split by characters no version has: dropping them makes it whole again.
        foreach ([' ', '<', '•', "\u{200C}"] as $between) {
            $provider = $this->provider([self::json(self::meta('v1-' . implode($between, str_split(self::OWNER, 9)))), self::page([])]);
            $failure = self::failure(static fn() => $provider->testConnection());
            self::assertInstanceOf(WuiApiException::class, $failure);
            foreach ([$failure->getMessage(), $failure->panelMessage, $failure->hint] as $said) {
                self::assertStringNotContainsString(substr(self::OWNER, 0, 8), $said);
            }
        }
    }

    public function testConfigsAreTheLinksThePanelMakesOfItsFiles(): void
    {
        $links = ['wireguard://cHJpdmF0ZQ%3D%3D@vpn.test:51820?publickey=cHVi&address=10.66.0.2%2F32#wg0', 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@vpn.test:443?security=reality#reality'];
        $configs = $this->provider([self::page([self::customer()]), new Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], base64_encode(implode("\n", $links)))])->configsOf('amir_1');

        self::assertSame($links, $configs);
        self::assertSame(['GET /k3x9/api/clients/7/configs', 'format=links'], [$this->panel->calls()[1], $this->query(1)]);
    }

    public function testACustomerWithNoFileThatIsALinkHasNoConfigs(): void
    {
        $none = self::refusal(404, 'Nothing on this subscription has a link a proxy app imports: amir_1', 'notFound');
        self::assertSame([], $this->provider([self::page([self::customer()]), $none])->configsOf('amir_1'));

        foreach ([[self::page([])], [self::page([self::customer()]), self::refusal(404, 'No such client', 'notFound')]] as $answers) {
            $provider = $this->provider($answers);
            self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->configsOf('amir_1')));
        }
        foreach (['', 'aGVsbG8=', '{"links":[]}', '<html>vless://x</html>'] as $body) {
            $provider = $this->provider([self::page([self::customer()]), new Response(200, [], $body)]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->configsOf('amir_1'), $body));
        }
    }

    // --- helpers --------------------------------------------------------------------------------------------------

    /** @return array<string, \Closure(ProviderInterface): mixed> Each write, after one read of the customer */
    private static function writes(): array
    {
        return [
            'create' => static fn(ProviderInterface $p) => $p->createClient(['1'], new ClientSpec('amir_1')),
            'update' => static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1')),
            'rotate' => static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'),
            'switch' => static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false),
            'delete' => static fn(ProviderInterface $p) => $p->deleteClient('amir_1'),
            'reset' => static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'),
        ];
    }

    /**
     * A W-UI server under its secret path, the panel queued with `$answers`.
     *
     * @param list<Response|NetworkException> $answers
     * @param array<string, mixed> $meta
     */
    private function provider(array $answers, string $token = self::OWNER, array $meta = [], string $address = 'https://vpn.test:2053/k3x9'): ProviderInterface
    {
        $this->panel = new FakePanel();
        foreach ($answers as $answer) {
            PanelFailures::queue($this->panel, $answer);
        }
        $server = new Server(['name' => 'W', 'driver' => 'w-ui', 'base_url' => $address, 'api_token' => $token, 'meta' => $meta]);
        $provider = (new WuiDriver())->connect($server, new PanelHttp($this->panel->client(), new NullLogger()));
        self::assertInstanceOf(WuiProvider::class, $provider);

        return $provider;
    }

    /**
     * A body sent, field by field, whatever their order.
     *
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $sent
     */
    private static function assertBody(array $expected, array $sent, string $message = ''): void
    {
        ksort($expected);
        ksort($sent);
        self::assertSame($expected, $sent, $message);
    }

    private function query(int $index): string
    {
        return $this->panel->request($index)->getUri()->getQuery();
    }

    /** @return array<string, mixed> What GET /api/meta answers; without a version, what it tells a stranger */
    private static function meta(string $version = 'v3.4.3'): array
    {
        return ($version !== '' ? ['version' => $version] : []) + ['protocols' => ['openvpn', 'wireguard'], 'locales' => ['en', 'fa'], 'defaultLocale' => 'en', 'enforcementActive' => $version !== '', 'shapingActive' => false];
    }

    /**
     * @param array<string, mixed> $panel
     * @return array<string, mixed>
     */
    private static function overview(array $panel = []): array
    {
        return [
            'system' => ['cpu' => ['percent' => 12.5, 'cores' => 4], 'memory' => ['used' => 2, 'total' => 8], 'disk' => ['used' => 30, 'total' => 100], 'host' => ['uptimeSec' => 3600], 'network' => ['tcpConns' => 41, 'udpConns' => 9]],
            'panel' => $panel + ['version' => 'v3.4.3', 'enforcementActive' => true],
            'clients' => [],
            'interfaces' => [],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function tunnel(int $id, string $name, array $overrides = []): array
    {
        return $overrides + ['id' => $id, 'name' => $name, 'protocol' => 'wireguard', 'mode' => 'standard', 'enabled' => true, 'listenPort' => 51820, 'overCapacity' => false, 'expired' => false, 'nodeName' => 'local', 'nodeLocal' => true, 'nodeUp' => true, 'running' => true, 'clients' => 0];
    }

    /**
     * A customer as the panel answers one: active, endless, unlimited, on one WireGuard tunnel.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function customer(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'name' => 'amir_1',
            'note' => '',
            'protocol' => 'wireguard',
            'telegramId' => 0,
            'quotaBytes' => 0,
            'usedBytes' => 0,
            'upBytes' => 0,
            'downBytes' => 0,
            'expiresAt' => null,
            'startOnFirstUse' => false,
            'durationDays' => 0,
            'durationHours' => 0,
            'activatedAt' => null,
            'deviceLimit' => 0,
            'onlineNow' => 0,
            'resetCycle' => 'none',
            'status' => 'active',
            'subId' => self::TOKEN,
            'accounts' => [self::file(11)],
        ];
    }

    /** @return array<string, mixed> A user's WireGuard file */
    private static function file(int $id, string $user = 'device-1', int $tunnel = 1, ?string $seen = null): array
    {
        return ['id' => $id, 'interfaceId' => $tunnel, 'deviceName' => $user, 'publicKey' => 'cHVibGljLWtleQ==', 'lastHandshake' => $seen];
    }

    /** @return array<string, mixed> A user's file on a tunnel that signs in with a username */
    private static function signIn(int $id, string $user = 'device-1'): array
    {
        return ['id' => $id, 'interfaceId' => 3, 'deviceName' => $user, 'username' => 's7-device-1', 'lastHandshake' => null];
    }

    /** @return array<string, mixed> A user's file on an Xray tunnel: the panel tells neither a key nor a username of it */
    private static function xray(int $id, string $user = 'device-1', ?string $seen = null): array
    {
        return ['id' => $id, 'interfaceId' => 4, 'deviceName' => $user, 'lastHandshake' => $seen];
    }

    /** GET /api/interfaces: the tunnels the files of these tests are on. */
    private static function tunnels(): Response
    {
        return self::json([self::tunnel(1, 'wg0'), self::tunnel(2, 'wg1'), self::tunnel(3, 'ovpn', ['protocol' => 'openvpn']), self::tunnel(4, 'reality', ['protocol' => 'xray-native'])]);
    }

    /** @param list<array<string, mixed>> $customers */
    private static function page(array $customers, ?int $total = null): Response
    {
        return self::json(['items' => $customers, 'total' => $total ?? count($customers), 'page' => 1, 'perPage' => 200]);
    }

    /** What the panel answers of one customer's link. */
    private static function link(string $token = self::TOKEN, bool $enabled = true, string $prefix = 'http://vpn.test:2053/subscribe/'): Response
    {
        return self::json(['link' => $prefix . $token, 'token' => $token, 'enabled' => $enabled]);
    }

    private static function rotated(int $files): Response
    {
        return self::json(['rotated' => $files, 'link' => 'http://vpn.test:2053/subscribe/new-token-1', 'token' => 'new-token-1']);
    }

    private static function refusal(int $status, string $error, string $code = ''): Response
    {
        return self::json(['error' => $error] + ($code !== '' ? ['code' => $code] : []), $status);
    }

    private static function json(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], (string) json_encode($body));
    }

    private static function claimed(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in {$text}.");
    }
}
