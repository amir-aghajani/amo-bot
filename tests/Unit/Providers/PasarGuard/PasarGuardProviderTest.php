<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\PasarGuard;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\PasarGuard\PasarGuardApiException;
use App\Modules\Providers\Drivers\PasarGuard\PasarGuardDriver;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * The generic ProviderInterface on PasarGuard: users as clients, groups as inbounds, "on hold" for a term waiting for the
 * first connection, and the signed link made absolute.
 */
final class PasarGuardProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const KEY = 'pg_key_6f1c2a3b-4d5e-4f60-8a1b-2c3d4e5f6a7b';
    private const MONTH = 30 * 86400;

    /** A user's proxy settings with every protocol on: each one's secret, a vless flow and a Shadowsocks method beside them. */
    private const SETTINGS = [
        'vless' => ['id' => 'b1c0e3f4-1234-4abc-8def-0123456789ab', 'flow' => 'xtls-rprx-vision'],
        'vmess' => ['id' => 'c2d1f4a5-1234-4abc-8def-0123456789ab'],
        'trojan' => ['password' => 'Tr0jan-Pass-1'],
        'shadowsocks' => ['password' => 'Sh4dow-Pass', 'method' => 'chacha20-ietf-poly1305'],
        'hysteria2' => ['auth' => 'Hy2-Auth-Secret-1'],
    ];

    /** A user's proxy settings as PasarGuard 5.6 answers them (models/proxy.py ProxyTable): each protocol's secret. */
    private const PROXY_SETTINGS = [
        'vmess' => ['id' => 'c2d1f4a5-1234-4abc-8def-0123456789ab'],
        'vless' => ['id' => 'b1c0e3f4-1234-4abc-8def-0123456789ab', 'flow' => ''],
        'trojan' => ['password' => 'Tr0jan-Pass-1xYz'],
        'shadowsocks' => ['password' => 'q2W_e4R-t6Y8u0I2o4P6a8S0d2F4g6H8', 'method' => 'chacha20-ietf-poly1305'],
        'wireguard' => ['private_key' => 'mK3n+q0Zp/LkJ8w2vR7xT1yU5bN9cD4eF6gH0iJ2kL4=', 'public_key' => 'Pub1icKeyOfTheUserXyZ0123456789abcdefghijk=', 'peer_ips' => ['10.0.0.2/32']],
        'hysteria' => ['auth' => 'Hy-Auth-Secret-123'],
        'masque' => ['password' => 'Masque-Pass-12345', 'peer_ips' => []],
    ];

    /** A subscription token as PasarGuard signs one (a payload and its signature), and one it no longer takes. */
    private const TOKEN = 'YW1pcl8xLDE3NjAyNjI0MDA.c2lnbmF0dXJlLTE';
    private const REVOKED = 'cmV2b2tlZF8xLDE3NjAyNjI0MDA.c2lnbmF0dXJlLTI';

    private FakePanel $panel;

    public function testANewClientIsAUserOnHoldInTheEntrysGroupsWithItsLinkMadeAbsolute(): void
    {
        $provider = $this->provider([self::json(201, self::user())]);

        $client = $provider->createClient(['3', '5', '3'], new ClientSpec(
            name: 'amir_1',
            totalBytes: 30 * 1024 ** 3,
            expiry: Expiry::afterFirstUse(self::MONTH),
            ipLimit: 2,
            telegramId: 42,
            comment: '42 | amir',
        ));

        self::assertSame(['POST /api/user'], $this->panel->calls());
        self::assertSame([
            'username' => 'amir_1',
            'group_ids' => [3, 5],
            'data_limit' => 30 * 1024 ** 3,
            'data_limit_reset_strategy' => 'no_reset',
            'auto_delete_in_days' => -1,
            'status' => 'on_hold',
            'expire' => 0,
            'on_hold_expire_duration' => self::MONTH,
            'note' => '42 | amir',
        ], $this->panel->params(0), 'never deleted by the panel\'s own clean-up; no IP limit (the panel has none), no credentials (the panel mints them)');

        self::assertSame('amir_1', $client->name);
        self::assertTrue($client->enabled);
        self::assertSame(30 * 1024 ** 3, $client->totalBytes);
        self::assertSame(self::MONTH, $client->expiry->pendingSeconds());
        self::assertSame('https://pg.example:8000/sub/dGVzdA.sig', $client->subscriptionUrl, 'a path is resolved against the panel');
        self::assertNull($client->online);
    }

    public function testADeadlineIsAnExpireAndNoTermIsExpireZero(): void
    {
        $deadline = new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC'));
        $provider = $this->provider([
            self::json(201, self::user(['status' => 'active', 'expire' => '2030-01-01T00:00:00Z', 'on_hold_expire_duration' => null])),
            self::json(201, self::user(['username' => 'amir_2', 'status' => 'active', 'on_hold_expire_duration' => null])),
        ]);

        $fixed = $provider->createClient(['3'], new ClientSpec('amir_1', expiry: Expiry::at($deadline)));
        $never = $provider->createClient(['3'], new ClientSpec('amir_2'));

        self::assertSame(['status' => 'active', 'expire' => $deadline->getTimestamp()], array_intersect_key($this->panel->params(0), ['status' => 1, 'expire' => 1]));
        self::assertArrayNotHasKey('on_hold_expire_duration', $this->panel->params(0));
        self::assertEquals($deadline, $fixed->expiry->deadline());
        self::assertSame(0, $this->panel->params(1)['expire']);
        self::assertArrayNotHasKey('note', $this->panel->params(1), 'nothing to say leaves the note alone');
        self::assertSame([null, null], [$never->expiry->deadline(), $never->expiry->pendingSeconds()]);
        self::assertSame([-1, -1], [$this->panel->params(0)['auto_delete_in_days'], $this->panel->params(1)['auto_delete_in_days']], 'never removed by the panel\'s clean-up of ended users (crud.autodelete_expired_users skips a negative day count, whatever the panel\'s own setting): the shop removes them itself');
    }

    public function testANoteIsCutToWhatPasarGuardKeeps(): void
    {
        $provider = $this->provider([self::json(201, self::user()), self::json(200, self::user(['status' => 'active']))]);

        $provider->createClient(['3'], new ClientSpec('amir_1', comment: str_repeat('ی', 600)));
        $provider->updateClient(new ClientSpec('amir_1', comment: str_repeat('a', 501)));

        self::assertSame(500, mb_strlen($this->panel->params(0)['note']), 'PasarGuard refuses a note over 500 characters (its user models\' max_length)');
        self::assertSame(str_repeat('a', 500), $this->panel->params(1)['note']);
    }

    public function testAClientWantedSwitchedOffIsSwitchedOffAsItIsMade(): void
    {
        $provider = $this->provider([self::json(201, self::user()), self::json(200, self::user(['status' => 'disabled']))]);

        $client = $provider->createClient(['3'], new ClientSpec('amir_1', 10, Expiry::afterFirstUse(self::MONTH), enabled: false));

        self::assertSame(['POST /api/user', 'PUT /api/user/by-username/amir_1'], $this->panel->calls(), 'PasarGuard makes a user active or on hold only');
        self::assertSame('on_hold', $this->panel->params(0)['status']);
        self::assertSame(['status' => 'disabled'], $this->panel->params(1), 'its waiting term left on it');
        self::assertFalse($client->enabled);
        self::assertSame(self::MONTH, $client->expiry->pendingSeconds());
    }

    public function testAUserThePanelWillNotSwitchOffIsTakenBackOrElseFailsAsMade(): void
    {
        $refusal = static fn(): Response => self::json(500, ['detail' => 'database is locked']);
        $provider = $this->provider([self::json(201, self::user()), $refusal(), new Response(204)]);
        try {
            $provider->createClient(['3'], new ClientSpec('amir_1', enabled: false));
            self::fail('the switch was refused');
        } catch (ProviderException $e) {
            self::assertSame(['POST /api/user', 'PUT /api/user/by-username/amir_1', 'DELETE /api/user/by-username/amir_1'], $this->panel->calls());
            self::assertFalse($e->mayHaveBeenDone(), 'taken back: nothing was made');
        }

        $provider = $this->provider([self::json(201, self::user()), $refusal(), $refusal()]);
        try {
            $provider->createClient(['3'], new ClientSpec('amir_1', enabled: false));
            self::fail('the switch was refused');
        } catch (ProviderException $e) {
            self::assertTrue($e->mayHaveBeenDone(), 'still there, switched on: whoever asked looks at it');
        }
    }

    public function testCreateClientWithoutAGroupIsACallerMistake(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->provider([])->createClient([], new ClientSpec('amir_1'));
    }

    public function testAnUpdateReplacesTheLimitsAndTermInOnePutAndLeavesGroupsAlone(): void
    {
        $provider = $this->provider([
            self::json(200, self::user(['data_limit' => 60 * 1024 ** 3])),
            self::json(200, self::user(['data_limit' => 0, 'status' => 'active'])),
        ]);

        $client = $provider->updateClient(new ClientSpec('amir_1', 60 * 1024 ** 3, Expiry::afterFirstUse(2 * self::MONTH), comment: '42 | amir'));
        $provider->updateClient(new ClientSpec('amir_1'));

        self::assertSame(['PUT /api/user/by-username/amir_1', 'PUT /api/user/by-username/amir_1'], $this->panel->calls());
        self::assertSame(['data_limit' => 60 * 1024 ** 3, 'data_limit_reset_strategy' => 'no_reset', 'status' => 'on_hold', 'expire' => 0, 'on_hold_expire_duration' => 2 * self::MONTH, 'note' => '42 | amir'], $this->panel->params(0));
        self::assertSame(60 * 1024 ** 3, $client->totalBytes);
        // Unlimited and endless: 0 for each; no comment leaves the panel's note alone.
        self::assertSame(['data_limit' => 0, 'data_limit_reset_strategy' => 'no_reset', 'status' => 'active', 'expire' => 0], $this->panel->params(1));
    }

    public function testAnUpdateDropsAResetScheduleThePanelKept(): void
    {
        // An adopted user, its quota reset every month by the panel: the shop's quota is once a term.
        $monthly = self::user(['status' => 'active', 'expire' => '2030-01-01T00:00:00Z', 'on_hold_expire_duration' => null, 'data_limit_reset_strategy' => 'month']);
        $provider = $this->provider([self::json(200, ['data_limit_reset_strategy' => 'no_reset'] + $monthly)]);

        $provider->updateClient(new ClientSpec('amir_1', 10, Expiry::at(new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC')))));

        self::assertSame(['PUT /api/user/by-username/amir_1'], $this->panel->calls(), 'no read first: the strategy is sent whatever the user had');
        self::assertSame(['data_limit' => 10, 'data_limit_reset_strategy' => 'no_reset', 'status' => 'active', 'expire' => 1893456000], $this->panel->params(0), 'the panel\'s monthly reset replaced by none — which even a role that may not pick a strategy may send');
    }

    public function testAnUpdateOfAUserKeptOffSendsItDisabledWithItsTerm(): void
    {
        $provider = $this->provider([
            self::json(200, self::user(['status' => 'disabled'])),
            self::json(200, self::user(['status' => 'disabled', 'expire' => '2026-11-01T00:00:00Z', 'on_hold_expire_duration' => null])),
        ]);

        $client = $provider->updateClient(new ClientSpec('amir_1', 10, Expiry::afterFirstUse(self::MONTH), enabled: false));
        $provider->updateClient(new ClientSpec('amir_1', 10, Expiry::at(new \DateTimeImmutable('2026-11-01 00:00:00', new \DateTimeZone('UTC'))), enabled: false));

        // A term still waiting keeps its duration, for the switch to put it back on hold.
        self::assertSame(['data_limit' => 10, 'data_limit_reset_strategy' => 'no_reset', 'status' => 'disabled', 'expire' => 0, 'on_hold_expire_duration' => self::MONTH], $this->panel->params(0));
        self::assertFalse($client->enabled);
        self::assertSame(['data_limit' => 10, 'data_limit_reset_strategy' => 'no_reset', 'status' => 'disabled', 'expire' => 1793491200], $this->panel->params(1));
    }

    /**
     * PasarGuard's API cannot clear a duration (0 reads as "no change", and a negative one is refused: unlike Marzban's,
     * its field is `ge=0`), so one stays on a user whose waiting term was replaced; and PasarGuard 5.1+ puts a switched-off
     * user that keeps one back on hold when it is switched on. An unlimited service switched off and switched back on with
     * its term is put active from there: unlimited it stays.
     */
    public function testAnUnlimitedServiceSwitchedBackOnWithItsTermStaysUnlimited(): void
    {
        $leftover = ['expire' => null, 'on_hold_expire_duration' => self::MONTH];
        $provider = $this->provider([
            self::json(200, self::user($leftover + ['status' => 'on_hold'])),  // PasarGuard's reading of "active"
            self::json(200, self::user($leftover + ['status' => 'active'])),
        ]);

        $client = $provider->updateClient(new ClientSpec('amir_1', 0, Expiry::never()));

        self::assertSame(['PUT /api/user/by-username/amir_1', 'PUT /api/user/by-username/amir_1'], $this->panel->calls());
        self::assertSame(['data_limit' => 0, 'data_limit_reset_strategy' => 'no_reset', 'status' => 'active', 'expire' => 0], $this->panel->params(0), 'no duration sent: a negative one would be refused');
        self::assertSame(['status' => 'active'], $this->panel->params(1), 'from on hold, the panel takes "active" as asked');
        self::assertTrue($client->enabled);
        self::assertSame([null, null], [$client->expiry->deadline(), $client->expiry->pendingSeconds()], 'no end at all, the leftover no term');
    }

    /** The PUT that puts it active follows one the panel took: refused, the update may still be on the panel. */
    public function testARefusalOfThePutThatPutsItActiveIsOneAfterTheWrite(): void
    {
        $leftover = ['expire' => null, 'on_hold_expire_duration' => self::MONTH];
        $provider = $this->provider([
            self::json(200, self::user($leftover + ['status' => 'on_hold'])),
            self::json(403, ['detail' => 'Admin is limited — write actions blocked']),
        ]);

        try {
            $provider->updateClient(new ClientSpec('amir_1', 0, Expiry::never()));
            self::fail('refused');
        } catch (PasarGuardApiException $e) {
            self::assertTrue($e->mayHaveBeenDone(), 'the limits and term are on the panel: whoever asked looks before giving them again');
        }
        self::assertSame(['PUT /api/user/by-username/amir_1', 'PUT /api/user/by-username/amir_1'], $this->panel->calls());
    }

    public function testAFixedTermSwitchedBackOnKeepsItsDeadlineThoughTheLeftoverMadeThePanelHoldIt(): void
    {
        $deadline = ['expire' => '2030-01-01T00:00:00Z', 'on_hold_expire_duration' => self::MONTH];
        $provider = $this->provider([
            self::json(200, self::user($deadline + ['status' => 'disabled'])),
            self::json(200, self::user($deadline + ['status' => 'on_hold'])),  // held: its next connection would start the old month over the deadline
            self::json(200, self::user($deadline + ['status' => 'active'])),
        ]);

        $provider->setClientEnabled('amir_1', true);

        self::assertSame(['GET /api/user/by-username/amir_1', 'PUT /api/user/by-username/amir_1', 'PUT /api/user/by-username/amir_1'], $this->panel->calls());
        self::assertSame([['status' => 'active'], ['status' => 'active']], [$this->panel->params(1), $this->panel->params(2)]);
    }

    public function testAWaitingTermOrAnAnswerAlreadyActiveIsLeftAsThePanelGaveIt(): void
    {
        $provider = $this->provider([
            self::json(200, self::user(['status' => 'on_hold'])),
            self::json(200, self::user(['status' => 'active', 'on_hold_expire_duration' => null])),
            self::json(200, self::user(['status' => 'on_hold'])),
        ]);

        $provider->updateClient(new ClientSpec('amir_1', 0, Expiry::afterFirstUse(self::MONTH)));
        $provider->updateClient(new ClientSpec('amir_1', 0, Expiry::never()));
        $provider->updateClient(new ClientSpec('amir_1', 0, Expiry::never(), enabled: false));

        self::assertCount(3, $this->panel->calls(), 'one PUT each: a term waiting is on hold by right, and a user kept off is not switched on');
    }

    public function testUpdatingAUserThePanelDoesNotHaveIsNotFound(): void
    {
        $provider = $this->provider([self::json(404, ['detail' => 'User not found'])]);

        $this->expectException(NotFoundException::class);

        $provider->updateClient(new ClientSpec('gone_1'));
    }

    public function testFindClientReadsTheCountersTheTermAndWhetherItWasSeenInTheLastTwoMinutes(): void
    {
        Carbon::setTestNow('2026-10-05 12:00:00');
        $provider = $this->provider([
            self::json(200, self::user(['status' => 'active', 'used_traffic' => 5 * 1024 ** 3, 'expire' => '2026-11-04T11:59:00', 'on_hold_expire_duration' => null, 'online_at' => '2026-10-05T11:58:30Z'])),
            self::json(200, self::user(['status' => 'disabled', 'data_limit' => null, 'online_at' => '2026-10-05T11:57:00+00:00'])),
            self::json(200, self::user(['status' => 'expired', 'expire' => '2026-10-01T00:00:00Z', 'on_hold_expire_duration' => null])),
        ]);

        $running = $provider->findClient('amir_1', presence: true);
        self::assertNotNull($running);
        self::assertSame('GET /api/user/by-username/amir_1', $this->panel->calls()[0]);
        self::assertSame([0, 5 * 1024 ** 3], [$running->uploadBytes, $running->downloadBytes], 'one total: PasarGuard has no upload/download split');
        self::assertSame('2026-11-04 11:59:00', $running->expiry->deadline()?->format('Y-m-d H:i:s'), 'a moment without a zone is UTC');
        self::assertTrue($running->online);
        self::assertSame('2026-10-05 11:58:30', $running->lastOnlineAt?->format('Y-m-d H:i:s'));

        $switchedOff = $provider->findClient('amir_1', presence: true);
        self::assertNotNull($switchedOff);
        self::assertFalse($switchedOff->enabled);
        self::assertSame(0, $switchedOff->totalBytes, 'no data limit = unlimited');
        self::assertSame(self::MONTH, $switchedOff->expiry->pendingSeconds(), 'switched off before its first connection, the term still waits for it');
        self::assertFalse($switchedOff->online, 'three minutes ago is not online');

        $ended = $provider->findClient('amir_1');
        self::assertNotNull($ended);
        self::assertTrue($ended->enabled, 'expired is ended by its term, not switched off');
        self::assertSame('2026-10-01', $ended->expiry->deadline()?->format('Y-m-d'));
        self::assertNull($ended->online, 'presence not asked: nobody can tell');
    }

    /** A deadline written as unix seconds (as the shop sends it) reads as one, and `expire: 0` as none — never "no end". */
    public function testADeadlineAsUnixSecondsAndNoneAsZeroReadAsTheyAreMeant(): void
    {
        $provider = $this->provider([
            self::json(200, self::user(['status' => 'active', 'expire' => 1793491200, 'on_hold_expire_duration' => null])),
            self::json(200, self::user(['status' => 'on_hold', 'expire' => 0])),
            self::json(200, self::user(['status' => 'active', 'expire' => 0, 'on_hold_expire_duration' => null])),
        ]);

        [$fixed, $onHold, $never] = array_map(static fn(): ?ClientInfo => $provider->findClient('amir_1'), range(1, 3));
        self::assertNotNull($fixed);
        self::assertNotNull($onHold);
        self::assertNotNull($never);

        self::assertSame(1793491200, $fixed->expiry->deadline()?->getTimestamp());
        self::assertSame(self::MONTH, $onHold->expiry->pendingSeconds(), 'on hold with its duration: the term waits for the first connection');
        self::assertSame([null, null], [$never->expiry->deadline(), $never->expiry->pendingSeconds()], 'no end at all');
    }

    public function testAPageWithoutATotalPagesOnUntilAShortOne(): void
    {
        $full = self::json(200, ['users' => array_map(static fn(int $i): array => self::user(['username' => "user_{$i}"]), range(1, 500))]);
        $provider = $this->provider([$full, self::json(200, ['users' => [self::user(['username' => 'user_501'])]])]);

        self::assertCount(501, $provider->listClients(), 'no total is no "zero users": the next page is asked for');
        self::assertCount(2, $this->panel->calls());
    }

    public function testFindClientIsNullForAMissingUserButAWrongAddressIsNoAnswer(): void
    {
        $provider = $this->provider([self::json(404, ['detail' => 'User not found']), self::json(404, ['detail' => 'Not Found'])]);

        self::assertNull($provider->findClient('gone_1'));

        $this->expectException(UnexpectedResponseException::class);
        $provider->findClient('amir_1');
    }

    public function testListClientsPagesThroughEveryUserByTheirUniqueNameWithTheirLinks(): void
    {
        $first = array_map(static fn(int $i): array => self::user(['username' => "user_{$i}"]), range(1, 500));
        $provider = $this->provider([
            self::json(200, ['users' => $first, 'total' => 501]),
            self::json(200, ['users' => [self::user(['username' => 'user_501', 'subscription_url' => 'https://sub.example.com/sub/abc'])], 'total' => 501]),
        ]);

        $clients = $provider->listClients();

        self::assertCount(501, $clients);
        self::assertSame('offset=0&limit=500&sort=username&load_sub=true', $this->panel->request(0)->getUri()->getQuery());
        self::assertSame('offset=500&limit=500&sort=username&load_sub=true', $this->panel->request(1)->getUri()->getQuery());
        self::assertSame('user_501', $clients[500]->name);
        self::assertSame('https://sub.example.com/sub/abc', $clients[500]->subscriptionUrl, 'a panel with a URL prefix answers a full link: kept as it is');
        self::assertNull($clients[0]->online, 'a list says nothing about presence');
    }

    public function testAFullPageThatReachesTheReportedTotalIsTheLast(): void
    {
        $provider = $this->provider([self::json(200, ['users' => array_map(static fn(int $i): array => self::user(['username' => "user_{$i}"]), range(1, 500)), 'total' => 500])]);

        self::assertCount(500, $provider->listClients());
        self::assertCount(1, $this->panel->calls(), 'no page is asked for beyond the total');
    }

    public function testAPanelThatNeverStopsAnsweringFullPagesIsNotListedAtOnce(): void
    {
        // The same full page over and over, with a total that never comes: the listing gives up after its last page.
        $page = self::json(200, ['users' => array_map(static fn(int $i): array => ['username' => "user_{$i}", 'status' => 'active'], range(1, 500)), 'total' => 1_000_000]);
        $provider = $this->provider(array_fill(0, 100, $page));

        try {
            $provider->listClients();
            self::fail('expected UnsupportedOperationException');
        } catch (UnsupportedOperationException $e) {
            self::assertStringContainsString('50000 users', $e->getMessage());
        }

        self::assertCount(100, $this->panel->calls(), 'the sync then asks for each service instead');
    }

    public function testAShortPageIsTheLastEvenBelowTheReportedTotal(): void
    {
        // A total that counts users the page does not show (deleted meanwhile): the short page ends the listing.
        $provider = $this->provider([self::json(200, ['users' => [self::user(), self::user(['username' => 'amir_2'])], 'total' => 900])]);

        self::assertSame(['amir_1', 'amir_2'], array_map(static fn(ClientInfo $client): string => $client->name, $provider->listClients()));
        self::assertCount(1, $this->panel->calls());
    }

    public function testAConfigIsTheUserWhoseProxySettingsHoldItsCredentialPagedWithoutLinksThenReadByName(): void
    {
        $first = array_map(static fn(int $i): array => self::user(['username' => "user_{$i}", 'subscription_url' => null, 'proxy_settings' => ['vless' => ['id' => sprintf('00000000-0000-4000-8000-%012d', $i)]]]), range(1, 500));
        $provider = $this->provider([
            self::json(200, ['users' => $first, 'total' => 502]),
            self::json(200, ['users' => [self::user(['username' => 'amir_501', 'subscription_url' => null, 'proxy_settings' => self::SETTINGS]), self::user(['username' => 'amir_502', 'subscription_url' => null])], 'total' => 502]),
            self::json(200, self::user(['username' => 'amir_501'])), // the user found, read with its link
        ]);

        $client = $provider->findClientByLink(self::link('trojan://Tr0jan-Pass-1@pg.example:443?sni=pg.example#amir'));

        self::assertSame(['GET /api/users', 'GET /api/users', 'GET /api/user/by-username/amir_501'], $this->panel->calls(), 'the paging stops at the user found, then reads it');
        self::assertSame('offset=0&limit=500&sort=username&load_sub=false', $this->panel->request(0)->getUri()->getQuery(), 'no link signed for every user');
        self::assertSame('offset=500&limit=500&sort=username&load_sub=false', $this->panel->request(1)->getUri()->getQuery());
        self::assertSame('amir_501', $client?->name);
        self::assertSame('https://pg.example:8000/sub/dGVzdA.sig', $client->subscriptionUrl, 'its link from its own read');
        self::assertNull($client->ipLimit, 'PasarGuard keeps no IP limit');
    }

    public function testEveryProtocolsSecretIsACredentialButNothingElseOfItsSettings(): void
    {
        $sip002 = 'ss://' . rtrim(strtr(base64_encode('chacha20-ietf-poly1305:Sh4dow-Pass'), '+/', '-_'), '=') . '@pg.example:8388#amir';
        foreach ([
            'vless, its id' => ['vless://B1C0E3F4-1234-4ABC-8DEF-0123456789AB@pg.example:443?flow=xtls-rprx-vision', 'amir_1'],
            'vmess, its id' => ['vmess://c2d1f4a5-1234-4abc-8def-0123456789ab@pg.example:443', 'amir_1'],
            'trojan, its password' => ['trojan://Tr0jan-Pass-1@pg.example:443', 'amir_1'],
            'Shadowsocks, its password' => [$sip002, 'amir_1'],
            'hysteria2, its auth' => ['hysteria2://Hy2-Auth-Secret-1@pg.example:443', 'amir_1'],
            'a flow' => ['trojan://xtls-rprx-vision@pg.example:443', null],
            'a method' => ['trojan://chacha20-ietf-poly1305@pg.example:443', null],
        ] as $case => [$config, $name]) {
            $provider = $this->provider([self::json(200, ['users' => [self::user(['proxy_settings' => self::SETTINGS])], 'total' => 1]), self::json(200, self::user())]);

            self::assertSame($name, $provider->findClientByLink(self::link($config))?->name, $case);
            self::assertSame($name === null ? ['GET /api/users'] : ['GET /api/users', 'GET /api/user/by-username/amir_1'], $this->panel->calls(), $case);
        }
    }

    public function testAConfigNoUserHasIsNoneOnceTheReportedTotalIsRead(): void
    {
        $provider = $this->provider([self::json(200, ['users' => array_map(static fn(int $i): array => self::user(['username' => "user_{$i}"]), range(1, 500)), 'total' => 500])]);

        self::assertNull($provider->findClientByLink(self::link('trojan://Tr0jan-Pass-1@pg.example:443')));
        self::assertCount(1, $this->panel->calls(), 'no page beyond the total');
    }

    public function testASubscriptionLinksTokenIsShownToThePanelsOwnRouteWithoutTheApisCredentials(): void
    {
        $provider = $this->provider([
            // One user, read for the path its links live under.
            self::json(200, ['users' => [self::user(['username' => 'zed_9', 'subscription_url' => 'https://sub.example.com/sub/WnpaenphYmMsMTc2MDI2MjQwMA.c2ln'])], 'total' => 40]),
            self::json(200, ['username' => 'amir_1', 'status' => 'active', 'used_traffic' => 0]), // /sub/{token}/info
            self::json(200, self::user()),                                                        // the user it names
        ]);

        $client = $provider->findClientByLink(self::link('سرویسم: https://sub.example.com/sub/' . self::TOKEN . '/v2ray-json'));

        self::assertSame([
            'GET /api/users',
            'GET /sub/' . self::TOKEN . '/info',
            'GET /api/user/by-username/amir_1',
        ], $this->panel->calls(), 'the token alone: the format after it is too short to be one');
        self::assertSame('offset=0&limit=1&load_sub=true', $this->panel->request(0)->getUri()->getQuery());
        self::assertSame('pg.example', $this->panel->request(1)->getUri()->getHost(), 'the panel\'s own address, whatever host its links name');
        self::assertSame(self::KEY, $this->panel->request(0)->getHeaderLine('X-Api-Key'));
        self::assertFalse($this->panel->request(1)->hasHeader('X-Api-Key'), 'a client app\'s request carries no key');
        self::assertFalse($this->panel->request(1)->hasHeader('Authorization'), 'nor a token');
        self::assertSame('amir_1', $client?->name);
        self::assertSame('https://pg.example:8000/sub/dGVzdA.sig', $client->subscriptionUrl);
    }

    public function testAPrefixTheOwnerPutBeforeTheLinksIsNotThePanelsPath(): void
    {
        $own = 'dGVzdC10b2tlbi1zaWduZWQx.c2ln';
        $provider = $this->provider([
            // Links under the panel's subscription URL prefix with a path of its own: the panel serves them at /sub.
            self::json(200, ['users' => [self::user(['subscription_url' => "https://cdn.example.com/vpn/links/sub/{$own}"])], 'total' => 1]),
            self::json(404, ['detail' => 'Not Found']),  // /vpn/links/sub: the owner's prefix
            self::json(404, ['detail' => 'Not Found']),  // /links/sub
            self::json(200, ['username' => 'amir_1']),   // /sub: the user whose link it is
            self::json(200, ['username' => 'amir_1']),   // the customer's token
            self::json(200, self::user()),
        ]);

        self::assertSame('amir_1', $provider->findClientByLink(self::link('https://cdn.example.com/vpn/links/sub/' . self::TOKEN))?->name);
        self::assertSame([
            'GET /api/users',
            "GET /vpn/links/sub/{$own}/info",
            "GET /links/sub/{$own}/info",
            "GET /sub/{$own}/info",
            'GET /sub/' . self::TOKEN . '/info',
            'GET /api/user/by-username/amir_1',
        ], $this->panel->calls(), 'the folders before the token tried longest first, with the listed user\'s own token: the one answering with that user is the panel\'s');
        foreach ([1, 2, 3, 4] as $public) {
            self::assertFalse($this->panel->request($public)->hasHeader('X-Api-Key'), 'asked as a client app asks');
        }
    }

    public function testASubscriptionPathOfSeveralFoldersIsFound(): void
    {
        $own = 'dGVzdC10b2tlbi1zaWduZWQx.c2ln';
        $provider = $this->provider([
            // The panel's XRAY_SUBSCRIPTION_PATH is "my/subs", its links paths.
            self::json(200, ['users' => [self::user(['username' => 'zed_9', 'subscription_url' => "/my/subs/{$own}"])], 'total' => 1]),
            self::json(200, ['username' => 'zed_9']),
            self::json(200, ['username' => 'amir_1']),
            self::json(200, self::user()),
        ]);

        self::assertSame('amir_1', $provider->findClientByLink(self::link('https://pg.example:8000/my/subs/' . self::TOKEN))?->name);
        self::assertSame(['GET /api/users', "GET /my/subs/{$own}/info", 'GET /my/subs/' . self::TOKEN . '/info', 'GET /api/user/by-username/amir_1'], $this->panel->calls());

        // No folder answering with the listed user: no path, so no customer's token is shown anywhere.
        $provider = $this->provider([
            self::json(200, ['users' => [self::user(['subscription_url' => "/a/b/c/d/{$own}"])], 'total' => 1]),
            self::json(404, ['detail' => 'Not Found']),
            self::json(200, ['username' => 'someone_else']),
            self::json(403, ['detail' => 'Invalid subscription token']),
        ]);

        self::assertNull($provider->findClientByLink(self::link('https://pg.example:8000/a/b/c/d/' . self::TOKEN)));
        self::assertSame(['GET /api/users', "GET /b/c/d/{$own}/info", "GET /c/d/{$own}/info", "GET /d/{$own}/info"], $this->panel->calls(), 'the last three folders at most');
    }

    public function testAMessageWithALinkAndAConfigShowsTheLinksTokenFirst(): void
    {
        $provider = $this->provider([
            self::json(200, ['users' => [self::user()], 'total' => 1]), // the path
            self::json(200, ['username' => 'amir_1']),
            self::json(200, self::user()),
        ]);

        self::assertSame('amir_1', $provider->findClientByLink(self::link("vless://00000000-0000-4000-8000-000000000000@1.2.3.4:443\nhttps://pg.example:8000/sub/" . self::TOKEN))?->name);
        self::assertSame(['GET /api/users', 'GET /sub/' . self::TOKEN . '/info', 'GET /api/user/by-username/amir_1'], $this->panel->calls(), 'found by its token: no user listed for the config');
    }

    public function testTheConfigIsLookedForOnceTheLinksTokenIsNobodys(): void
    {
        $provider = $this->provider([
            self::json(200, ['users' => [self::user()], 'total' => 1]),                                     // the path
            self::json(404, ['detail' => 'Not Found']),                                                     // an old link's token
            self::json(200, ['users' => [self::user(['proxy_settings' => self::SETTINGS])], 'total' => 1]), // the users, for the config
            self::json(200, self::user()),
        ]);

        self::assertSame('amir_1', $provider->findClientByLink(self::link('https://pg.example:8000/sub/' . self::REVOKED . "\nvless://B1C0E3F4-1234-4ABC-8DEF-0123456789AB@1.2.3.4:443"))?->name);
        self::assertSame(['GET /api/users', 'GET /sub/' . self::REVOKED . '/info', 'GET /api/users', 'GET /api/user/by-username/amir_1'], $this->panel->calls());
        self::assertSame('offset=0&limit=500&sort=username&load_sub=false', $this->panel->request(2)->getUri()->getQuery());
    }

    public function testATokenThePanelRefusesIsNotThatUsersAndTheNextIsShown(): void
    {
        $provider = $this->provider([
            self::json(200, ['users' => [self::user()], 'total' => 1]),
            self::json(403, ['detail' => 'Invalid subscription token']),
        ]);

        self::assertNull($provider->findClientByLink(self::link('https://pg.example:8000/sub/' . self::REVOKED)));
        self::assertSame(['GET /api/users', 'GET /sub/' . self::REVOKED . '/info'], $this->panel->calls(), 'no config: no user listed');

        $provider = $this->provider([
            self::json(200, ['users' => [self::user()], 'total' => 1]),
            self::json(403, ['detail' => 'Invalid subscription token']),
            self::json(200, ['username' => 'amir_1']),
            self::json(200, self::user()),
        ]);

        self::assertSame('amir_1', $provider->findClientByLink(self::link('قدیمی: https://pg.example:8000/sub/' . self::REVOKED . ' جدید: https://pg.example:8000/sub/' . self::TOKEN))?->name);
        self::assertSame(['GET /api/users', 'GET /sub/' . self::REVOKED . '/info', 'GET /sub/' . self::TOKEN . '/info', 'GET /api/user/by-username/amir_1'], $this->panel->calls());
    }

    public function testThreeTokensAtMostAreShownToThePanelAcrossTheLinks(): void
    {
        [$a, $b, $c, $d] = array_map(static fn(string $letter): string => str_repeat($letter, 20), ['a', 'b', 'c', 'd']);
        $provider = $this->provider([
            self::json(200, ['users' => [self::user()], 'total' => 1]),
            self::json(404, ['detail' => 'Not Found']),
            self::json(404, ['detail' => 'Not Found']),
            self::json(404, ['detail' => 'Not Found']),
        ]);

        self::assertNull($provider->findClientByLink(self::link("https://pg.example:8000/{$a}/{$b}\nhttps://pg.example:8000/{$c}/{$d}")));
        self::assertSame(['GET /api/users', "GET /sub/{$b}/info", "GET /sub/{$a}/info", "GET /sub/{$d}/info"], $this->panel->calls(), 'each a request: the fourth is never asked');
    }

    public function testAPartThatCannotBeATokenIsNeverShownToThePanel(): void
    {
        foreach ([
            'shorter than sixteen' => 'https://pg.example:8000/sub/cmV2b2tlZA.c2ln',
            'four dotted parts' => 'https://pg.example:8000/sub/aaaaaa.bbbbbb.cccccc.dddddd',
            'padding' => 'https://pg.example:8000/sub/YWJjZGVmZ2hpamtsbW5vcA%3D%3D',
            'a slash inside' => 'https://pg.example:8000/sub/abcdefgh%2Fijklmnopqrst',
        ] as $case => $link) {
            $provider = $this->provider([]);

            self::assertNull($provider->findClientByLink(self::link($link)), $case);
            self::assertSame([], $this->panel->calls(), "{$case}: not even the path is read");
        }
    }

    public function testWithoutAUserToReadThereIsNoSubscriptionPathToAsk(): void
    {
        foreach ([
            'no user' => ['users' => [], 'total' => 0],
            'a link at the root' => ['users' => [self::user(['subscription_url' => '/dGVzdA.sig'])], 'total' => 1],
        ] as $case => $answer) {
            $provider = $this->provider([self::json(200, $answer)]);

            self::assertNull($provider->findClientByLink(self::link('https://pg.example:8000/sub/' . self::TOKEN)), $case);
            self::assertSame(['GET /api/users'], $this->panel->calls(), $case);
        }
    }

    public function testAnythingButAUserFromTheRouteIsNoAnswerAndNoFailure(): void
    {
        foreach ([
            'a server error' => self::json(500, ['detail' => 'Internal Server Error']),
            'a redirect' => new Response(302, ['Location' => 'https://pg.example:8000/dashboard/login']),
            'a web page' => new Response(200, ['Content-Type' => 'text/html'], '<html><body>Not here</body></html>'),
        ] as $case => $answer) {
            $provider = $this->provider([self::json(200, ['users' => [self::user()], 'total' => 1]), $answer]);

            self::assertNull($provider->findClientByLink(self::link('https://pg.example:8000/sub/' . self::TOKEN)), $case);
            self::assertCount(2, $this->panel->calls(), $case);
        }
    }

    public function testNothingAnsweringTheRouteFailsWithoutTheTokenInWhatItSays(): void
    {
        $address = 'https://pg.example:8000/sub/' . self::TOKEN . '/info';
        $provider = $this->provider([self::json(200, ['users' => [self::user()], 'total' => 1])]);
        $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT . " (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for {$address}"));

        $failure = self::failure(static fn() => $provider->findClientByLink(self::link('https://pg.example:8000/sub/' . self::TOKEN)));
        self::assertStringNotContainsString(self::TOKEN, $failure->getMessage());
        self::assertStringContainsString('timed out', $failure->getMessage());
    }

    /** Every write, met by every failure: whether it may have been done is said right, and it is never sent twice. */
    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $writes = [
            'create' => [[], static fn(ProviderInterface $p) => $p->createClient(['3'], new ClientSpec('amir_1'))],
            'update' => [[], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'rotate' => [[], static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')],
            'switch off' => [[], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'switch on' => [[self::user(['status' => 'disabled'])], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true)],
            'delete' => [[], static fn(ProviderInterface $p) => $p->deleteClient('amir_1')],
            'reset' => [[], static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ];
        foreach ($writes as $write => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $provider = $this->provider(array_map(static fn(array $answer): Response => self::json(200, $answer), $before));
                PanelFailures::queue($this->panel, $failure);

                self::assertSame($mayHave, self::failure(static fn() => $call($provider), "{$write}: {$case}")->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertCount(count($before) + 1, $this->panel->calls(), "{$write}: {$case}: sent once");
            }
        }
    }

    /** A read that fails is thrown, whatever failed it: never "no such user", nor an empty panel. */
    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        $denied = self::json(403, ['detail' => 'Permission denied: groups.read']);
        $active = self::json(200, self::user(['status' => 'active']));
        $reads = [
            'the connection test' => [[], static fn(ProviderInterface $p) => $p->testConnection()],
            'the status' => [[], static fn(ProviderInterface $p) => $p->status()],
            'the groups' => [[], static fn(ProviderInterface $p) => $p->listInbounds()],
            'the groups\' simple list' => [[$denied], static fn(ProviderInterface $p) => $p->listInbounds()],
            'a user' => [[], static fn(ProviderInterface $p) => $p->findClient('amir_1')],
            'every user' => [[], static fn(ProviderInterface $p) => $p->listClients()],
            'a link\'s' => [[], static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://pg.example:8000/sub/' . self::TOKEN))],
            'a config\'s' => [[], static fn(ProviderInterface $p) => $p->findClientByLink(self::link('trojan://Tr0jan-Pass-1@pg.example:443'))],
            'the configs\' user' => [[], static fn(ProviderInterface $p) => $p->configsOf('amir_1')],
            'the configs' => [[$active], static fn(ProviderInterface $p) => $p->configsOf('amir_1')],
        ];
        foreach ($reads as $read => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider($before);
                PanelFailures::queue($this->panel, $failure);

                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider), "{$read}: {$case}"), "{$read}: {$case}");
            }
        }
    }

    /** Bytes and seconds as they are, at the smallest and the largest a plan has: a byte left is never the 0 of no limit. */
    public function testAQuotaAndATermGoAndComeBackUnchangedAtTheirEdges(): void
    {
        foreach ([1, (int) (1.5 * 1024 ** 3), 1_000_000 * 1024 ** 3] as $bytes) {
            foreach ([1, 3600, 3650 * 86400] as $seconds) {
                $user = self::json(200, self::user(['data_limit' => $bytes, 'on_hold_expire_duration' => $seconds]));
                $provider = $this->provider([$user, $user]);
                $spec = new ClientSpec('amir_1', $bytes, Expiry::afterFirstUse($seconds));

                foreach ([$provider->createClient(['3'], $spec), $provider->updateClient($spec)] as $write => $client) {
                    self::assertSame([$bytes, $seconds, 0], [$this->panel->params($write)['data_limit'], $this->panel->params($write)['on_hold_expire_duration'], $this->panel->params($write)['expire']]);
                    self::assertSame([$bytes, $seconds], [$client->totalBytes, $client->expiry->pendingSeconds()]);
                }
            }
        }
    }

    public function testOnlineIsTrafficSeenInTheLastTwoMinutes(): void
    {
        foreach ([[120, true], [121, false]] as [$ago, $online]) {
            $provider = $this->provider([self::json(200, self::user(['online_at' => Carbon::now()->subSeconds($ago)->toIso8601ZuluString()]))]);

            self::assertSame($online, $provider->findClient('amir_1', presence: true)?->online, "{$ago} seconds ago");
        }
        self::assertFalse($this->provider([self::json(200, self::user())])->findClient('amir_1', presence: true)?->online, 'never seen');
    }

    public function testSwitchingOffIsOnePutAndSwitchingOnKeepsATermThatNeverStarted(): void
    {
        $provider = $this->provider([
            self::json(200, self::user(['status' => 'disabled'])),
            self::json(200, self::user(['status' => 'disabled'])),
            self::json(200, self::user()),
            self::json(200, self::user(['status' => 'disabled', 'expire' => '2026-11-01T00:00:00Z', 'on_hold_expire_duration' => null])),
            self::json(200, self::user(['status' => 'active'])),
            self::json(200, self::user(['status' => 'active'])),
        ]);

        $provider->setClientEnabled('amir_1', false);
        self::assertSame(['status' => 'disabled'], $this->panel->params(0));

        // Never connected: back on hold with its term — a panel before 5.1 would make plain "active" endless.
        $provider->setClientEnabled('amir_1', true);
        self::assertSame(['GET /api/user/by-username/amir_1', 'PUT /api/user/by-username/amir_1'], array_slice($this->panel->calls(), 1, 2));
        self::assertSame(['status' => 'on_hold', 'on_hold_expire_duration' => self::MONTH], $this->panel->params(2));

        // Its clock had started.
        $provider->setClientEnabled('amir_1', true);
        self::assertSame(['status' => 'active'], $this->panel->params(4));

        // Not switched off at all: nothing to do.
        $provider->setClientEnabled('amir_1', true);
        self::assertSame('GET /api/user/by-username/amir_1', $this->panel->calls()[5]);
        self::assertCount(6, $this->panel->calls());
    }

    /**
     * One DELETE by name, whoever owns the user: PasarGuard reads the user before it deletes it and takes it off its nodes
     * in the background, so it has no failure after a delete done (Marzban 0.8.2–0.8.4's 500 for a user no admin owns).
     */
    public function testDeleteIsOneCallByNameAndAUserThePanelDoesNotHaveIsNotFound(): void
    {
        $provider = $this->provider([new Response(204), self::json(404, ['detail' => 'User not found'])]);

        $provider->deleteClient('amir_1');
        self::assertSame(['DELETE /api/user/by-username/amir_1'], $this->panel->calls());
        self::assertSame('', (string) $this->panel->request(0)->getBody(), 'the delete takes no body');

        $this->expectException(NotFoundException::class);
        $provider->deleteClient('amir_1');
    }

    /**
     * Before 5.1 PasarGuard's reset makes every user but an expired or switched-off one active (crud.reset_user_data_usage:
     * `status not in [expired, disabled]`), so one on hold would run with no end at all: the update the shop sends right
     * after (ProvisioningService::applyTerms()) puts its term back. The reset itself is one call, whatever it left.
     */
    public function testAResetIsOnePostTheTermIsSentAfter(): void
    {
        $provider = $this->provider([self::json(200, self::user(['status' => 'active', 'used_traffic' => 0]))]);

        $provider->resetClientTraffic('amir_1');

        self::assertSame(['POST /api/user/by-username/amir_1/reset'], $this->panel->calls());
        self::assertSame('', (string) $this->panel->request(0)->getBody(), 'the reset takes no body');
    }

    public function testRotatingRevokesTheSubscriptionAndAnswersTheNewLink(): void
    {
        $provider = $this->provider([self::json(200, self::user(['subscription_url' => '/sub/bmV3.sig']))]);

        $client = $provider->rotateClientCredentials('amir_1');

        self::assertSame(['POST /api/user/by-username/amir_1/revoke_sub'], $this->panel->calls());
        self::assertSame('https://pg.example:8000/sub/bmV3.sig', $client->subscriptionUrl);
    }

    /**
     * The configs are the user's subscription as lines from the admin API (subscription.py user_subscription_by_id), its
     * header lines (5.5's body placement) left out — every kind the panel writes (links.py) kept by the credentials it
     * carries: a host's VLESS route in the id's third group, a Shadowsocks 2022 user key made of the password, a
     * WireGuard private key. The panel's EXTERNAL_CONFIG carries none of the user's: left out with the rest.
     */
    public function testTheConfigsAreTheUsersSubscriptionAsLinesFromTheAdminApi(): void
    {
        $links = self::configs();
        $body = "#profile-title: base64:QW1vQm90\n#subscription-userinfo: upload=0; download=0; total=32212254720; expire=0\n"
            . implode("\n", [...array_values($links), 'vless://99999999-8888-4777-8666-555555555555@ext.example:443?security=tls#External']);
        $provider = $this->provider([self::json(200, self::user(['status' => 'active', 'proxy_settings' => self::PROXY_SETTINGS])), self::lines($body)]);

        self::assertSame(array_values($links), $provider->configsOf('amir_1'));
        self::assertSame(['GET /api/user/by-username/amir_1', 'GET /api/user/7/subscription/links'], $this->panel->calls(), 'by the id its read gave, never the customer\'s link');
        self::assertSame(self::KEY, $this->panel->request(1)->getHeaderLine('X-Api-Key'), 'an admin route');
    }

    /**
     * From 5.4 the panel keeps a rendered subscription 15 seconds under a key without the credentials (config_cache.py):
     * right after a new link it may answer the old credentials' configs — none of which carries the user's now.
     */
    public function testConfigsOfCredentialsTheUserNoLongerHasAreLeftOut(): void
    {
        $old = "vless://0a0b0c0d-1111-4222-8333-444455556666@pg.example:443?security=reality&type=tcp#Germany\ntrojan://Old-Trojan-Pass-1@pg.example:8443?security=tls&type=ws#Trojan";
        $provider = $this->provider([self::json(200, self::user(['status' => 'active', 'proxy_settings' => self::PROXY_SETTINGS])), self::lines($old)]);

        self::assertSame([], $provider->configsOf('amir_1'));
    }

    /** A host may be shown to users of some statuses only (an admin's "service ended" notice): another status gives none. */
    public function testOnlyAnActiveOrOnHoldUsersConfigsAreAsked(): void
    {
        foreach (['limited', 'expired', 'disabled'] as $status) {
            $provider = $this->provider([self::json(200, self::user(['status' => $status, 'proxy_settings' => self::PROXY_SETTINGS]))]);

            self::assertSame([], $provider->configsOf('amir_1'), $status);
            self::assertSame(['GET /api/user/by-username/amir_1'], $this->panel->calls(), "{$status}: nothing more asked");
        }

        $config = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@pg.example:443?security=reality&type=tcp#Germany';
        $provider = $this->provider([self::json(200, self::user(['status' => 'on_hold', 'proxy_settings' => self::PROXY_SETTINGS])), self::lines($config . "\n")]);
        self::assertSame([$config], $provider->configsOf('amir_1'), 'a term waiting for its first connection is a service');
    }

    public function testAUserWithoutHostsHasNoConfigsAndAMissingOneIsNotFound(): void
    {
        $provider = $this->provider([self::json(200, self::user(['status' => 'active'])), self::lines('')]);
        self::assertSame([], $provider->configsOf('amir_1'));

        $provider = $this->provider([self::json(404, ['detail' => 'User not found'])]);
        try {
            $provider->configsOf('gone_1');
            self::fail('no such user');
        } catch (NotFoundException) {
            self::assertSame(['GET /api/user/by-username/gone_1'], $this->panel->calls());
        }

        // Deleted between the two reads.
        $provider = $this->provider([self::json(200, self::user(['status' => 'active'])), self::json(404, ['detail' => 'User not found'])]);
        $this->expectException(NotFoundException::class);
        $provider->configsOf('amir_1');
    }

    public function testAUserAnswerWithoutItsIdIsNoAnswerOfThePanel(): void
    {
        $user = self::user(['status' => 'active']);
        unset($user['id']);
        $provider = $this->provider([self::json(200, $user)]);

        $this->expectException(UnexpectedResponseException::class);
        $provider->configsOf('amir_1');
    }

    public function testAWebPageInPlaceOfTheLinesIsNoAnswerAndQuotesNothing(): void
    {
        $provider = $this->provider([self::json(200, self::user(['status' => 'active'])), new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<html><body>vless://b1c0e3f4-0000-4000-8000-000000000000@pg.example:443</body></html>')]);

        try {
            $provider->configsOf('amir_1');
            self::fail('a page is no subscription');
        } catch (UnexpectedResponseException $e) {
            self::assertSame(200, $e->httpStatus);
            self::assertStringNotContainsString('b1c0e3f4', $e->getMessage(), 'a body may hold the user\'s credentials');
        }
    }

    public function testTheServersPrefixReplacesWhateverComesBeforeTheToken(): void
    {
        $provider = $this->provider([self::json(201, self::user(['subscription_url' => 'http://10.0.0.5:8000/sub/dGVzdA.sig']))], ['subscription_url' => 'https://sub.example.com/s']);

        self::assertSame('https://sub.example.com/s/dGVzdA.sig', $provider->createClient(['3'], new ClientSpec('amir_1'))->subscriptionUrl);
    }

    public function testThePanelAlwaysServesSubscriptionsWithoutBeingAsked(): void
    {
        self::assertTrue($this->provider([])->servesSubscriptions());
        self::assertSame([], $this->panel->calls());
    }

    public function testGroupsAreTheInboundsAPlanSells(): void
    {
        $tags = array_map(static fn(int $i): string => "VLESS Reality {$i}", range(1, 12));
        $provider = $this->provider([self::json(200, ['groups' => [
            ['id' => 3, 'name' => 'VIP', 'inbound_tags' => ['VLESS TCP', 'Trojan WS'], 'is_disabled' => false, 'total_users' => 12],
            ['id' => 5, 'name' => 'Germany', 'inbound_tags' => $tags, 'is_disabled' => true, 'total_users' => 0],
            ['id' => 6, 'name' => 'Old', 'inbound_tags' => [], 'is_disabled' => 'true'],
        ], 'total' => 3])]);

        [$vip, $germany, $old] = $provider->listInbounds();

        self::assertSame(['GET /api/groups'], $this->panel->calls());
        self::assertSame(['3', 'VIP', 'VLESS TCP, Trojan WS', true, 12], [$vip->key, $vip->remark, $vip->tag, $vip->enabled, $vip->clientCount]);
        self::assertSame([null, null, null, null], [$vip->protocol, $vip->port, $vip->network, $vip->security], 'a group is no single protocol or port: nothing made up');
        self::assertFalse($germany->enabled);
        self::assertSame(implode(', ', $tags), $germany->tag, 'every tag, as the panel has them: the shop\'s copy cuts what it keeps');
        self::assertFalse($old->enabled, 'a switch as loosely typed as any');
    }

    /**
     * PasarGuard's built-in operator role — which every non-sudo admin became in 5.0 — may "View simple list" of groups
     * but not "View" them: its GET /api/groups is a 403. Its groups come from the simple list, ids and names alone, each
     * read as on; the same for a key whose own permissions give that list only.
     */
    public function testARoleThatSeesOnlyTheGroupsSimpleListSellsThoseGroups(): void
    {
        $simple = self::json(200, ['groups' => [['id' => 3, 'name' => 'VIP'], ['id' => 5, 'name' => 'Germany']], 'total' => 2]);
        foreach ([
            'an operator admin' => [['username' => 'reseller', 'password' => 'pw', 'api_token' => null], [self::json(200, ['access_token' => 'jwt', 'token_type' => 'bearer'])], ['POST /api/admin/token']],
            'a key with its own permissions' => [[], [], []],
        ] as $case => [$columns, $signIn, $signedIn]) {
            $provider = $this->provider([...$signIn, self::json(403, ['detail' => 'Permission denied: groups.read']), $simple], columns: $columns);

            $groups = $provider->listInbounds();

            self::assertSame([...$signedIn, 'GET /api/groups', 'GET /api/groups/simple'], $this->panel->calls(), $case);
            self::assertSame([['3', 'VIP', '', true, 0], ['5', 'Germany', '', true, 0]], array_map(static fn(InboundInfo $group): array => [$group->key, $group->remark, $group->tag, $group->enabled, $group->clientCount], $groups), "{$case}: no inbound tags, users or switch in the simple list");
        }
    }

    public function testAGroupsRefusalThatIsNoMissingPermissionIsNoReasonForTheSimpleList(): void
    {
        $provider = $this->provider([self::json(403, ['detail' => 'Admin is limited — all access blocked'])]);

        try {
            $provider->listInbounds();
            self::fail('the admin is out of traffic');
        } catch (PasarGuardApiException $e) {
            self::assertSame(403, $e->httpStatus);
            self::assertStringContainsString('limited', $e->hint);
        }
        self::assertSame(['GET /api/groups'], $this->panel->calls(), 'the simple list would be refused the same');
    }

    /**
     * Before 5.0 a non-sudo admin is refused another admin's user (403 "You're not allowed"): a refusal with what to do,
     * which the sync logs without marking the service deleted. From 5.0 a role that reads only its own users is told "User
     * not found" for it — the panel hides it —, so it reads as gone.
     */
    public function testAnotherAdminsUserIsRefusedBefore50AndHiddenFrom50(): void
    {
        $provider = $this->provider([self::json(403, ['detail' => "You're not allowed"]), self::json(404, ['detail' => 'User not found'])]);

        try {
            $provider->findClient('amir_1');
            self::fail('a non-sudo admin sees only its own users');
        } catch (PasarGuardApiException $e) {
            self::assertSame(403, $e->httpStatus, 'the code ProvisioningService::taken() reads as a name taken');
            self::assertStringContainsString('sudo', $e->hint);
        }

        self::assertNull($provider->findClient('amir_1'), 'hidden: nothing tells it from a user deleted');
    }

    public function testStatusIsTheHostsVitalsWithTheCoreUnknown(): void
    {
        $provider = $this->provider([self::json(200, [
            'version' => '5.4.1', 'uptime_seconds' => 3600, 'mem_total' => 4096, 'mem_used' => 1024, 'disk_total' => 8192, 'disk_used' => 2048,
            'cpu_cores' => 2, 'cpu_usage' => 12.5, 'total_user' => 3, 'online_users' => 1, 'active_users' => 2, 'on_hold_users' => 1,
            'disabled_users' => 0, 'expired_users' => 0, 'limited_users' => 0, 'incoming_bandwidth' => 0, 'outgoing_bandwidth' => 0,
        ])]);

        $status = $provider->status();

        self::assertSame(['GET /api/system'], $this->panel->calls());
        self::assertSame([12.5, 1024, 4096, 2048, 8192, 3600], [$status->cpuPercent, $status->memoryUsedBytes, $status->memoryTotalBytes, $status->diskUsedBytes, $status->diskTotalBytes, $status->uptimeSeconds]);
        self::assertSame(CoreState::Unknown, $status->coreState, 'the cores run on the nodes');
        self::assertNull($status->coreName);
    }

    public function testTheConnectionTestReadsOneUser(): void
    {
        $provider = $this->provider([self::json(200, ['users' => [], 'total' => 0])]);

        $provider->testConnection();

        self::assertSame('/api/users', $this->panel->request(0)->getUri()->getPath());
        self::assertSame('limit=1', $this->panel->request(0)->getUri()->getQuery());
    }

    /**
     * A success that names no user — an empty body, something in front of the panel — is no client: read as one, it would
     * be without a name, a limit or an end, which the sync would write onto the service.
     */
    public function testAnAnswerWithoutTheUserIsNoClient(): void
    {
        $cases = [
            'read' => [[self::json(200, [])], static fn(ProviderInterface $panel): mixed => $panel->findClient('amir_1'), false],
            'another user' => [[self::json(200, self::user(['username' => 'sara_2']))], static fn(ProviderInterface $panel): mixed => $panel->findClient('amir_1'), false],
            'configs' => [[self::json(200, [])], static fn(ProviderInterface $panel): mixed => $panel->configsOf('amir_1'), false],
            'created' => [[self::json(200, [])], static fn(ProviderInterface $panel): mixed => $panel->createClient(['3'], new ClientSpec('amir_1')), true],
            'revoked' => [[self::json(200, [])], static fn(ProviderInterface $panel): mixed => $panel->rotateClientCredentials('amir_1'), true],
        ];
        foreach ($cases as $case => [$answers, $call, $done]) {
            try {
                $call($this->provider($answers));
                self::fail("{$case}: no user was answered");
            } catch (UnexpectedResponseException $e) {
                self::assertSame($done, $e->mayHaveBeenDone(), "{$case}: a write may have gone through; a read changed nothing");
            }
        }
    }

    /**
     * @param list<Response> $responses
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $columns The server's own, over its API key (an admin's username and password instead)
     */
    private function provider(array $responses, array $meta = [], array $columns = []): ProviderInterface
    {
        $this->app(); // registers the encrypter the Server casts need

        $this->panel = new FakePanel();
        $this->panel->raw(...$responses);

        $server = new Server($columns + [
            'name' => 'PG',
            'driver' => 'pasarguard',
            'base_url' => 'https://pg.example:8000',
            'api_token' => self::KEY,
            'meta' => $meta,
        ]);

        return (new PasarGuardDriver())->connect($server, new PanelHttp($this->panel->client(), new NullLogger()));
    }

    /**
     * A user as PasarGuard answers one: on hold for a month, never connected, its link a path.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function user(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'username' => 'amir_1',
            'status' => 'on_hold',
            'used_traffic' => 0,
            'lifetime_used_traffic' => 0,
            'data_limit' => 30 * 1024 ** 3,
            'data_limit_reset_strategy' => 'no_reset',
            'expire' => null,
            'on_hold_expire_duration' => self::MONTH,
            'on_hold_timeout' => null,
            'note' => '42 | amir',
            'group_ids' => [3],
            'online_at' => null,
            'created_at' => '2026-10-05T10:00:00Z',
            'edit_at' => null,
            'subscription_url' => '/sub/dGVzdA.sig',
            'proxy_settings' => ['vless' => ['id' => 'b1c0e3f4-0000-4000-8000-000000000000']],
            'hwid_limit' => null,
            'next_plan' => null,
        ];
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /** A user's subscription as GET /api/user/{id}/subscription/links answers it: lines, not JSON. */
    private static function lines(string $body): Response
    {
        return new Response(200, ['Content-Type' => 'text/plain; charset=utf-8', 'Content-Disposition' => 'attachment; filename="amir_1.txt"'], $body);
    }

    /**
     * A config of each kind PasarGuard writes (links.py StandardLinks) for PROXY_SETTINGS, as it writes it.
     *
     * @return array<string, string>
     */
    private static function configs(): array
    {
        $settings = self::PROXY_SETTINGS;
        $hash = hash('sha256', $settings['shadowsocks']['password'], true);
        $vmess = ['add' => 'pg.example', 'aid' => '0', 'host' => '', 'id' => $settings['vmess']['id'], 'net' => 'ws', 'path' => '/ws', 'port' => 8080, 'ps' => '🇩🇪 Germany WS', 'scy' => 'auto', 'tls' => 'none', 'type' => 'none', 'v' => '2'];

        return [
            'vless' => 'vless://' . $settings['vless']['id'] . '@pg.example:443?encryption=none&security=reality&type=tcp&headerType=none&sni=www.speedtest.net&fp=chrome&pbk=pKey&sid=6ba85179#%F0%9F%87%A9%F0%9F%87%AA%20Germany',
            // A host's VLESS route ("1a2b") stands in the id's third group.
            'vless (routed)' => 'vless://b1c0e3f4-1234-1a2b-8def-0123456789ab@de2.example:443?encryption=none&security=tls&type=ws&path=%2Fvl#Routed',
            'vmess' => 'vmess://' . base64_encode((string) json_encode($vmess, JSON_UNESCAPED_UNICODE)),
            'trojan' => 'trojan://' . $settings['trojan']['password'] . '@pg.example:8443?security=tls&type=ws&path=%2Ftr&sni=pg.example#Trojan',
            'shadowsocks' => 'ss://' . base64_encode('chacha20-ietf-poly1305:' . $settings['shadowsocks']['password']) . '@pg.example:1080#SS',
            // 2022: the inbound's key, then the user's — a SHA-256 of its password, as long as the method's key.
            'shadowsocks 2022' => 'ss://' . base64_encode('2022-blake3-aes-256-gcm:c2VydmVyLWtleS1vZi10aGUtaW5ib3VuZC0zMmI=:' . base64_encode($hash)) . '@pg.example:1443#SS2022',
            'shadowsocks 2022 (128)' => 'ss://' . base64_encode('2022-blake3-aes-128-gcm:c2VydmVyLWtleS0xNmI=:' . base64_encode(substr($hash, 0, 16))) . '@pg.example:1444#SS2022-128',
            'hysteria' => 'hysteria2://' . $settings['hysteria']['auth'] . '@pg.example:8443?sni=pg.example&obfs=salamander&obfs-password=ob#Hysteria',
            'wireguard' => 'wireguard://' . rawurlencode($settings['wireguard']['private_key']) . '@pg.example:51820/?publickey=c2VydmVyLXB1YmxpYy1rZXk%3D&address=10.0.0.2%2F32#WireGuard',
        ];
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in {$text}.");
    }
}
