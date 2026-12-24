<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Sui;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Sui\SuiApiException;
use App\Modules\Providers\Drivers\Sui\SuiConfig;
use App\Modules\Providers\Drivers\Sui\SuiDriver;
use App\Modules\Providers\Drivers\Sui\SuiName;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * The generic ProviderInterface on S-UI: clients by the shop's name — on S-UI with a secret tail, or as they are —
 * through the client list, then by the id kept; a new client sent whole under a fresh tail with every protocol's
 * credentials made here, found by its name in the save's answer and read back; every change a read-modify-write of the
 * full row that keeps every column, its counters never sent as S-UI's reset but for a reset; a new link as a new tail
 * and new credentials; S-UI's term both ways; the link built from its settings; and a link's name or a config's
 * credentials found.
 */
final class SuiProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const TOKEN = 'Xk3pQ9vLm2Rt7Wz5Ab8Cd1Ef4Gh6Jk0N';
    private const GIB = 1024 ** 3;
    private const UUID = 'b1c0e3f4-1234-4abc-8def-0123456789ab';
    private const PASSWORD = 'Q7w2Er9Ty4';
    private const KEY32 = 'r7Q9w3E5t1Y8u2I6o4P0a9S7d5F3g1H8j6K4l2Z0x8c=';
    private const KEY16 = 'mN3bV5cX7zL9kJ1hG3fD5s==';
    private const SUB = 'https://sub.example.com/sub';

    /** A client the shop made: its name with a secret tail. */
    private const TAILED = 'amir_1~k3x9p2m7q8wz';

    /** The panel's inbounds: 1 and 3 take users. */
    private const INBOUNDS = ['inbounds' => [
        ['id' => 1, 'type' => 'vless', 'tag' => 'vless-443', 'enable' => true, 'tls_id' => 1, 'listen_port' => 443, 'users' => []],
        ['id' => 2, 'type' => 'tun', 'tag' => 'tun-in', 'enable' => true, 'tls_id' => 0],
        ['id' => 3, 'type' => 'trojan', 'tag' => 'trojan-8443', 'enable' => true, 'tls_id' => 1, 'listen_port' => 8443, 'users' => ['sara_2']],
    ]];

    /** S-UI's settings: its subscription server on its own domain, with a certificate. */
    private const SETTINGS = ['webPort' => '2095', 'webPath' => '/app/', 'subPort' => '2096', 'subPath' => '/sub/', 'subDomain' => 'sub.example.com', 'subCertFile' => '/root/cert.pem', 'subKeyFile' => '/root/key.pem', 'subURI' => '', 'subEncode' => 'true'];

    private FakePanel $panel;

    private SuiPanel $sui;

    /** @var list<string> What the provider logged, each line its message and context. */
    private array $logged = [];

    public function testTheConnectionTestReadsThePanelsVersionAndHoldsItToTheFloor(): void
    {
        foreach (['1.6.8', '1.6.9', 'v1.7.0', '2.0.0-beta.1'] as $version) {
            $provider = $this->provider();
            $this->panel->ok(['sys' => ['appVersion' => $version, 'coreVersion' => '1.13.4', 'cpuCount' => 2]]);

            $provider->testConnection();

            self::assertSame(['GET /app/apiv2/status'], $this->panel->calls(), $version);
            self::assertSame('r=sys', $this->panel->request(0)->getUri()->getQuery());
        }

        foreach (['1.6.7' => 'S-UI 1.6.7 is older than 1.6.8', '1.5.0' => 'S-UI 1.5.0 is older than 1.6.8', '' => 'S-UI did not say its version'] as $version => $said) {
            $provider = $this->provider();
            $this->panel->ok(['sys' => ['appVersion' => $version]]);
            try {
                $provider->testConnection();
                self::fail("{$version} is below the floor");
            } catch (SuiApiException $e) {
                self::assertSame($said, $e->panelMessage);
                self::assertStringContainsString('1.6.8', $e->hint);
            }
        }
    }

    public function testTheStatusIsTheHostsFiguresAndWhetherSingBoxRuns(): void
    {
        $provider = $this->provider();
        $this->panel->ok([
            'cpu' => 12.5,
            'mem' => ['current' => 512, 'total' => 2048],
            'dsk' => ['current' => 10, 'total' => 40],
            'sys' => ['appVersion' => '1.6.9', 'coreVersion' => '1.13.4', 'bootTime' => time() - 3600],
            'sbd' => ['running' => true, 'stats' => ['NumGoroutine' => 30, 'Alloc' => 1, 'Uptime' => 60]],
        ]);

        $status = $provider->status();

        self::assertSame(['GET /app/apiv2/status'], $this->panel->calls());
        self::assertSame('r=cpu%2Cmem%2Cdsk%2Csys%2Csbd', $this->panel->request(0)->getUri()->getQuery());
        self::assertSame([12.5, 512, 2048, 10, 40], [$status->cpuPercent, $status->memoryUsedBytes, $status->memoryTotalBytes, $status->diskUsedBytes, $status->diskTotalBytes]);
        self::assertSame([CoreState::Running, 'sing-box', '1.13.4'], [$status->coreState, $status->coreName, $status->coreVersion]);
        self::assertGreaterThanOrEqual(3600, $status->uptimeSeconds);
        self::assertLessThan(3700, $status->uptimeSeconds, 'the host\'s, since its boot');

        $this->panel->ok(['cpu' => 1, 'sbd' => ['running' => false]], ['cpu' => 1]);
        self::assertSame(CoreState::Stopped, $provider->status()->coreState);
        self::assertSame(CoreState::Unknown, $provider->status()->coreState, 'a panel that does not say');
    }

    public function testTheInboundsThatTakeClientsAreKeyedByIdNamedByTagAndCountTheirClients(): void
    {
        $provider = $this->provider();
        $this->panel->ok(['inbounds' => [
            ['id' => 1, 'type' => 'vless', 'tag' => 'vless-443', 'enable' => true, 'tls_id' => 2, 'listen' => '::', 'listen_port' => 443, 'users' => ['amir_1', 'sara_2']],
            ['id' => 2, 'type' => 'tun', 'tag' => 'tun-in', 'enable' => true, 'tls_id' => 0],
            ['id' => 3, 'type' => 'shadowsocks', 'tag' => 'ss-8388', 'enable' => false, 'tls_id' => 0, 'listen' => '::', 'listen_port' => 8388, 'users' => []],
            ['id' => 4, 'type' => 'direct', 'tag' => 'dns-in', 'enable' => true, 'tls_id' => 0, 'listen_port' => 53],
            ['id' => 5, 'type' => 'naive', 'tag' => 'naive', 'enable' => true, 'tls_id' => 1, 'users' => []],
            ['id' => 6, 'type' => 'cloudflared', 'tag' => 'tunnel', 'enable' => true, 'tls_id' => 0],
            ['id' => 7, 'type' => 'shadowtls', 'tag' => 'stls-v2', 'enable' => true, 'tls_id' => 1, 'listen_port' => 8444],
            ['id' => 8, 'type' => 'shadowsocks', 'tag' => 'ss-managed', 'enable' => true, 'tls_id' => 0, 'listen_port' => 8389],
        ]]);

        $inbounds = $provider->listInbounds();

        self::assertSame(['GET /app/apiv2/inbounds'], $this->panel->calls());
        self::assertSame(['1', '3', '5'], array_map(static fn($inbound): string => $inbound->key, $inbounds), 'only those S-UI lists users on, an empty list too: no tun, direct or cloudflared, no shadowtls before 3, no managed Shadowsocks');
        [$vless, $ss, $naive] = $inbounds;
        self::assertSame(['vless-443', 'vless-443', true, 'vless', 443, 'tls', null, 2], [$vless->tag, $vless->remark, $vless->enabled, $vless->protocol, $vless->port, $vless->security, $vless->network, $vless->clientCount]);
        self::assertSame([false, 'none', 0], [$ss->enabled, $ss->security, $ss->clientCount]);
        self::assertSame([null, 0], [$naive->port, $naive->clientCount], 'what the list does not say');
    }

    public function testThePanelAlwaysServesSubscriptionsWithoutBeingAsked(): void
    {
        self::assertTrue($this->provider()->servesSubscriptions());
        self::assertSame([], $this->panel->calls());
    }

    public function testANewClientIsSentWholeWithEveryProtocolsCredentialsThenFoundByNameAndReadBack(): void
    {
        $provider = $this->provider();
        $this->panel->ok(
            self::INBOUNDS,
            ['clients' => [self::slim(['id' => 6, 'name' => 'sara_2']), self::slim(['id' => 5, 'name' => 'amir_1~0ld0ld0ld0ld']), self::slim(['name' => SuiPanel::NEW, 'up' => 0, 'down' => 0])], 'inbounds' => []],
            ['clients' => [self::row(['name' => SuiPanel::NEW, 'up' => 0, 'down' => 0, 'totalUp' => 0, 'totalDown' => 0])]],
            self::SETTINGS,
        );

        $client = $provider->createClient(['1', '3', '1'], new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(30 * 86400), 2, 42, '42 | amir'));

        self::assertSame(['GET /app/apiv2/inbounds', 'POST /app/apiv2/save', 'GET /app/apiv2/clients', 'GET /app/apiv2/settings'], $this->panel->calls(), 'the inbounds asked first');
        self::assertSame('id=7', $this->panel->request(2)->getUri()->getQuery(), 'the new id, found by its own S-UI name in the save\'s answer');
        $form = $this->panel->params(1);
        self::assertSame(['object' => 'clients', 'action' => 'new'], ['object' => $form['object'], 'action' => $form['action']]);
        $sent = self::sent(1);
        $config = $sent['config'];
        unset($sent['config']);
        $suiName = $sent['name'];
        self::assertMatchesRegularExpression('/^amir_1~[a-z0-9]{12}\z/', $suiName, 'the shop\'s name with a secret tail');
        self::assertSame([
            'enable' => true,
            'name' => $suiName,
            'inbounds' => [1, 3],
            'links' => [],
            'volume' => 30 * self::GIB,
            'up' => 0,
            'down' => 0,
            'desc' => '42 | amir',
            'group' => '',
            'remark' => '',
            'autoReset' => false,
            'resetDays' => 30,
            'nextReset' => 0,
            'totalUp' => 0,
            'totalDown' => 0,
            'expiry' => 0,
            'delayStart' => true,
        ], $sent, 'every column, the term waiting 30 days for the first traffic; no device limit to send');
        self::assertCredentials($config, $suiName);

        self::assertSame(['amir_1', true, 0, 0, 30 * self::GIB, null], [$client->name, $client->enabled, $client->uploadBytes, $client->downloadBytes, $client->totalBytes, $client->ipLimit]);
        self::assertSame(30 * 86400, $client->expiry->pendingSeconds());
        self::assertSame("https://sub.example.com:2096/sub/{$suiName}", $client->subscriptionUrl, 'the link is the S-UI name');
        self::assertNull($client->online);
    }

    public function testEveryNewClientGetsATailOfItsOwnFromTheSecureGenerator(): void
    {
        $tails = [];
        for ($i = 0; $i < 50; $i++) {
            $name = SuiName::fresh('amir_1');
            self::assertMatchesRegularExpression('/^amir_1~[a-z0-9]{12}\z/', $name);
            $tails[] = substr($name, -12);
        }

        self::assertCount(50, array_unique($tails), 'never the same tail twice');
        self::assertGreaterThan(20, count(array_unique(str_split(implode('', $tails)))), 'drawn from the whole of a-z and 0-9');

        $provider = $this->provider(['subscription_url' => self::SUB]);
        $names = [];
        foreach ([1, 2] as $try) {
            $this->panel->ok(self::INBOUNDS, ['clients' => [self::slim(['name' => SuiPanel::NEW])]], ['clients' => [self::row(['name' => SuiPanel::NEW, 'volume' => 0, 'up' => 0, 'down' => 0, 'delayStart' => false, 'resetDays' => 0])]]);
            $provider->createClient(['1'], new ClientSpec('amir_1'));
            $names[] = $this->sui->sent;
        }
        self::assertNotSame($names[0], $names[1], 'the same shop\'s name, made twice, gets two tails');
    }

    public function testTheShopsNameIsWhatEveryAnswerSaysWhicheverWayItIsOnThePanel(): void
    {
        self::assertSame(['amir_1', 'amir_1', 'ali-989121234567', 'ali-989121234567', 'sara-2', '~abcdefghijkl'], [
            SuiName::shop(self::TAILED),
            SuiName::shop('amir_1'),
            SuiName::shop('ali-989121234567'),
            SuiName::shop('ali-989121234567~k3x9p2m7q8wz'),
            SuiName::shop('sara-2'),
            SuiName::shop('~abcdefghijkl'),
        ], 'only a ~-tail dropped, once, at the end; a hand-made name with a dash and twelve digits as it is; a name that would be nothing kept whole');
        self::assertSame([2, 1, 0, 0, 0, 0], [
            SuiName::rank(self::TAILED, 'amir_1'),
            SuiName::rank('amir_1', 'amir_1'),
            SuiName::rank('amir_1-k3x9p2m7q8wz', 'amir_1'),
            SuiName::rank('amir_1~K3X9P2M7Q8WZ', 'amir_1'),
            SuiName::rank('amir_1~k3x9p2m7q8w', 'amir_1'),
            SuiName::rank('amir_10~k3x9p2m7q8wz', 'amir_1'),
        ], 'a dash is no tail');
        self::assertSame(2, SuiName::rank('a.b~k3x9p2m7q8wz', 'a.b'), 'the name taken literally');
        self::assertSame(0, SuiName::rank('axb~k3x9p2m7q8wz', 'a.b'));

        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim(['name' => self::TAILED])]], ['clients' => [self::row(['name' => self::TAILED])]], ['user' => [self::TAILED]]);

        $client = $provider->findClient('amir_1', presence: true);

        self::assertSame(['amir_1', self::SUB . '/' . self::TAILED, true], [$client?->name, $client?->subscriptionUrl, $client?->online], 'online by its S-UI name');
    }

    public function testOfSeveralClientsForOneNameTheTailedThenTheNewestIsTheOne(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(
            ['clients' => [
                self::slim(['id' => 3, 'name' => 'amir_1']),
                self::slim(['id' => 9, 'name' => 'amir_1~aaaaaaaaaaaa']),
                self::slim(['id' => 4, 'name' => 'amir_1~bbbbbbbbbbbb']),
                self::slim(['id' => 12, 'name' => 'amir_12']),
            ]],
            ['clients' => [self::row(['id' => 9, 'name' => 'amir_1~aaaaaaaaaaaa'])]],
        );

        self::assertSame(self::SUB . '/amir_1~aaaaaaaaaaaa', $provider->findClient('amir_1')?->subscriptionUrl);
        self::assertSame('id=9', $this->panel->request(1)->getUri()->getQuery());

        // An older or claimed client, as it is: the one when nothing is tailed.
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim(['id' => 3, 'name' => 'amir_1']), self::slim(['id' => 12, 'name' => 'amir_12'])]], ['clients' => [self::row(['id' => 3])]]);
        self::assertSame(self::SUB . '/amir_1', $provider->findClient('amir_1')?->subscriptionUrl);

        // The list answers one client a name, the same.
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [
            self::slim(['id' => 3, 'name' => 'amir_1', 'expiry' => 1767225600]),
            self::slim(['id' => 9, 'name' => 'amir_1~aaaaaaaaaaaa', 'expiry' => 1767225600]),
            self::slim(['id' => 4, 'name' => 'amir_1~bbbbbbbbbbbb', 'expiry' => 1767225600]),
            self::slim(['id' => 12, 'name' => 'sara-2~cccccccccccc', 'expiry' => 1767225600]),
            self::slim(['id' => 13, 'name' => 'reza-123456789abc', 'expiry' => 1767225600]),
            self::slim(['id' => 14, 'name' => 'reza', 'expiry' => 1767225600]),
            self::slim(['id' => 15, 'name' => 'ali-989121234567', 'expiry' => 1767225600]),
        ]]);
        $clients = $provider->listClients();
        self::assertSame(['amir_1', 'sara-2', 'reza-123456789abc', 'reza', 'ali-989121234567'], array_map(static fn($client): string => $client->name, $clients), 'every client but those a ~-tail makes one; a hand-made name as it is');
        self::assertSame(self::SUB . '/amir_1~aaaaaaaaaaaa', $clients[0]->subscriptionUrl);
    }

    public function testEveryNewClientGetsCredentialsOfItsOwn(): void
    {
        $first = SuiConfig::fresh('amir_1');
        $second = SuiConfig::fresh('amir_1');

        foreach ([['vless', 'uuid'], ['trojan', 'password'], ['shadowsocks', 'password'], ['shadowsocks16', 'password'], ['snell', 'userkey']] as [$protocol, $key]) {
            self::assertNotSame($first[$protocol][$key], $second[$protocol][$key], "{$protocol} {$key}");
        }
        self::assertSame([], SuiConfig::secrets(['socks' => ['username' => 'amir_1', 'password' => 'AMIR_1']], 'amir_1'), 'a password that is the name is no secret');
        self::assertEqualsCanonicalizing(
            [self::UUID, self::PASSWORD, self::KEY32, self::KEY16, 'aB3dE5gH7jK9mN1pQ3sT5vX7zA9cE1gI'],
            SuiConfig::secrets(self::credentials(), 'amir_1'),
            'each secret once; never a username',
        );
    }

    /** The description says whose the client is: the comment, or the Telegram id alone; and a client lives on an inbound. */
    public function testAClientWithoutACommentIsDescribedByItsOwnersTelegramId(): void
    {
        foreach ([[42, '42'], [null, '']] as [$telegramId, $desc]) {
            $provider = $this->provider(['subscription_url' => self::SUB]);
            $row = self::row(['name' => SuiPanel::NEW, 'volume' => 0, 'delayStart' => false, 'resetDays' => 0]);
            $this->panel->ok(self::INBOUNDS, ['clients' => [self::slim($row)]], ['clients' => [$row]]);

            $provider->createClient(['1'], new ClientSpec('amir_1', telegramId: $telegramId));

            self::assertSame($desc, self::sent(1)['desc']);
        }

        $provider = $this->provider();
        try {
            $provider->createClient([], new ClientSpec('amir_1'));
            self::fail('on no inbound');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $this->panel->calls(), 'nothing asked, nothing sent');
        }
    }

    public function testATermIsSentAsSuisColumns(): void
    {
        $deadline = new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC'));
        $cases = [
            'a deadline' => [Expiry::at($deadline), ['expiry' => $deadline->getTimestamp(), 'delayStart' => false, 'resetDays' => 0], Expiry::at($deadline)],
            'never' => [Expiry::never(), ['expiry' => 0, 'delayStart' => false, 'resetDays' => 0], Expiry::never()],
            'an hour and a half from the first connection: a whole day' => [Expiry::afterFirstUse(5400), ['expiry' => 0, 'delayStart' => true, 'resetDays' => 1], Expiry::afterFirstUse(86400)],
            'a day and a second: two' => [Expiry::afterFirstUse(86401), ['expiry' => 0, 'delayStart' => true, 'resetDays' => 2], Expiry::afterFirstUse(2 * 86400)],
        ];
        foreach ($cases as $case => [$expiry, $columns, $read]) {
            $provider = $this->provider(['subscription_url' => self::SUB]);
            $row = self::row(['name' => SuiPanel::NEW, 'volume' => 0, 'up' => 0, 'down' => 0, 'enable' => false] + $columns);
            $this->panel->ok(self::INBOUNDS, ['clients' => [self::slim($row)]], ['clients' => [$row]]);

            $client = $provider->createClient(['1'], new ClientSpec('amir_1', 0, $expiry, enabled: false));

            self::assertEquals($columns + ['enable' => false], array_intersect_key(self::sent(1), $columns + ['enable' => true]), $case);
            self::assertEquals($read, $client->expiry, "{$case}: read back as S-UI keeps it");
        }
    }

    public function testANewClientMissingFromTheSavesAnswerIsAFailureAfterTheWrite(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(self::INBOUNDS, ['clients' => [self::slim(['id' => 6, 'name' => 'sara_2'])], 'inbounds' => []]);

        try {
            $provider->createClient(['1'], new ClientSpec('amir_1'));
            self::fail('S-UI may not have committed it');
        } catch (SuiApiException $e) {
            self::assertTrue($e->mayHaveBeenDone(), 'the caller asks the panel');
            self::assertStringContainsString('لاگ پنل', $e->hint);
        }
        self::assertSame(['GET /app/apiv2/inbounds', 'POST /app/apiv2/save'], $this->panel->calls());

        // In the answer but read back otherwise: it is there all the same, so never made again under the next name.
        $this->panel->ok(self::INBOUNDS, ['clients' => [self::slim(['name' => SuiPanel::NEW])], 'inbounds' => []], ['clients' => [self::row(['name' => SuiPanel::NEW, 'volume' => 1])]]);
        try {
            $provider->createClient(['1'], new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(30 * 86400)));
            self::fail('the client read back is not as sent');
        } catch (SuiApiException $e) {
            self::assertTrue($e->mayHaveBeenDone());
        }
    }

    /** S-UI would save the client on an inbound it does not have all the same, with an empty subscription. */
    public function testAClientOnAnInboundThePanelHasNotOrThatTakesNoUsersIsRefusedBeforeAnythingIsSent(): void
    {
        foreach (['5' => ['1', '5'], '2' => ['2']] as $missing => $keys) {
            $provider = $this->provider();
            $this->panel->ok(self::INBOUNDS);
            try {
                $provider->createClient($keys, new ClientSpec('amir_1'));
                self::fail("inbound {$missing} takes no client");
            } catch (SuiApiException $e) {
                self::assertSame("inbound {$missing} does not exist or takes no users", $e->panelMessage);
                self::assertStringContainsString('اینباندهای این سرور را دوباره بخوانید', $e->hint);
                self::assertFalse($e->mayHaveBeenDone());
            }
            self::assertSame(['GET /app/apiv2/inbounds'], $this->panel->calls(), 'nothing saved');
        }
    }

    public function testATakenNameIsTheConflictAndNothingMore(): void
    {
        $provider = $this->provider();
        $this->panel->ok(self::INBOUNDS);
        $this->panel->fail('save: client name "amir_1" is already in use');

        try {
            $provider->createClient(['1'], new ClientSpec('amir_1'));
            self::fail('the name is another client\'s');
        } catch (SuiApiException $e) {
            self::assertSame(409, $e->httpStatus);
            self::assertFalse($e->mayHaveBeenDone());
        }
    }

    /**
     * S-UI words a save it refuses before its commit `save: …` — rolled back, nothing done —, and one whose read of the
     * clients to answer with failed after the commit under the object's name, `clients: …`: done, maybe.
     */
    public function testASaveRefusedAfterSuiCommittedIsAFailureAfterTheWrite(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(self::INBOUNDS);
        $this->panel->fail("clients: database is locked\n");
        try {
            $provider->createClient(['1'], new ClientSpec('amir_1'));
            self::fail('committed, then its answer failed');
        } catch (SuiApiException $e) {
            self::assertTrue($e->mayHaveBeenDone(), 'the caller asks the panel');
            self::assertSame(['clients: database is locked', 200], [$e->panelMessage, $e->httpStatus]);
        }

        $calls = [
            'edit' => static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', 60 * self::GIB)),
            'rotation' => static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'),
            'delete' => static fn(ProviderInterface $p) => $p->deleteClient('amir_1'),
        ];
        foreach ($calls as $case => $call) {
            foreach (['clients: database is locked' => true, 'save: failed to update users for inbounds: inbound 3 not found' => false] as $said => $done) {
                $provider = $this->provider(['subscription_url' => self::SUB]);
                $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]]);
                $this->panel->fail($said);
                try {
                    $call($provider);
                    self::fail("{$case}: {$said}");
                } catch (SuiApiException $e) {
                    self::assertSame($done, $e->mayHaveBeenDone(), "{$case}: {$said}");
                    self::assertSame($said, $e->panelMessage);
                }
                self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients', 'POST /app/apiv2/save'], $this->panel->calls(), "{$case}: nothing read after it");
            }
        }
    }

    /**
     * A save that missed a row does not say whose: the client is gone once the panel shows none by its id. The same words
     * after the commit are a failure after the write, never the client gone.
     */
    public function testASaveThatMissedARowAsksForTheClientBeforeItIsGone(): void
    {
        $delete = function (string $said, \Closure $then): \Throwable {
            $provider = $this->provider(['subscription_url' => self::SUB]);
            $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]]);
            $this->panel->fail($said);
            $then();
            try {
                $provider->deleteClient('amir_1');
            } catch (ProviderException $e) {
                return $e;
            }
            self::fail($said);
        };

        self::assertInstanceOf(NotFoundException::class, $delete('save: record not found', fn() => $this->panel->ok(['clients' => []])));
        foreach (['still there' => fn() => $this->panel->ok(['clients' => [self::row()]]), 'not known' => fn() => $this->panel->fail('database is locked')] as $case => $then) {
            $refused = $delete('save: record not found', $then);
            self::assertInstanceOf(SuiApiException::class, $refused, $case);
            self::assertFalse($refused->mayHaveBeenDone(), "{$case}: rolled back");
        }
        $after = $delete('clients: record not found', static fn() => null);
        self::assertInstanceOf(SuiApiException::class, $after);
        self::assertTrue($after->mayHaveBeenDone(), 'after the commit');
    }

    public function testAnUpdateSendsTheWholeRowBackChangingOnlyItsTermsAndComment(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $deadline = new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC'));
        $updated = self::row(['volume' => 60 * self::GIB, 'expiry' => $deadline->getTimestamp(), 'delayStart' => false, 'desc' => '43 | sara']);
        $this->panel->ok(['clients' => [self::slim(['id' => 6, 'name' => 'sara_2']), self::slim()]], ['clients' => [self::row()]], ['clients' => [self::slim($updated)], 'inbounds' => []], ['clients' => [$updated]]);

        $client = $provider->updateClient(new ClientSpec('amir_1', 60 * self::GIB, Expiry::at($deadline), 3, 43, '43 | sara'));

        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients', 'POST /app/apiv2/save', 'GET /app/apiv2/clients'], $this->panel->calls());
        self::assertSame(['', 'id=7', '', 'id=7'], array_map(fn(int $i): string => $this->panel->request($i)->getUri()->getQuery(), [0, 1, 2, 3]));
        self::assertSame('edit', $this->panel->params(2)['action']);
        self::assertSame(array_replace(self::row(), ['volume' => 60 * self::GIB, 'expiry' => $deadline->getTimestamp(), 'delayStart' => false, 'desc' => '43 | sara']), self::sent(2), 'every other column as read: credentials, links, inbounds, counters, the admin\'s group and remark');

        self::assertSame([60 * self::GIB, 1024 ** 2, self::GIB], [$client->totalBytes, $client->uploadBytes, $client->downloadBytes]);
        self::assertEquals($deadline, $client->expiry->deadline());
        self::assertSame(self::SUB . '/amir_1', $client->subscriptionUrl);
        self::assertSame(1764500000, $client->lastOnlineAt?->getTimestamp());

        // Its id is kept: the next change reads the client by it, without the list.
        $this->panel->reset();
        $this->panel->ok(['clients' => [$updated]], ['clients' => [], 'inbounds' => []], ['clients' => [$updated]]);
        $provider->updateClient(new ClientSpec('amir_1', 60 * self::GIB, Expiry::at($deadline), comment: '43 | sara'));
        self::assertSame(['GET /app/apiv2/clients', 'POST /app/apiv2/save', 'GET /app/apiv2/clients'], $this->panel->calls());
        self::assertSame('id=7', $this->panel->request(0)->getUri()->getQuery());
    }

    /** A client an admin gave some protocols alone keeps them, and only them: a change sends its credentials as they were read. */
    public function testAChangeSendsAClientsCredentialsBackAsTheyWere(): void
    {
        $config = ['vless' => ['name' => 'amir_1', 'uuid' => self::UUID, 'flow' => ''], 'trojan' => ['name' => 'amir_1', 'password' => self::PASSWORD], 'snell' => null];
        $row = self::row(['config' => $config]);
        $changes = [
            'an update' => [['volume' => 0, 'delayStart' => false], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'a switch' => [['enable' => false], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'a traffic reset' => [['up' => 0, 'down' => 0, 'totalUp' => $row['totalUp'] + $row['up'], 'totalDown' => $row['totalDown'] + $row['down']], static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ];
        foreach ($changes as $change => [$left, $call]) {
            $provider = $this->provider(['subscription_url' => self::SUB]);
            $this->panel->ok(['clients' => [self::slim()]], ['clients' => [$row]], ['clients' => []], ['clients' => [array_replace($row, $left)]]);

            $call($provider);

            self::assertSame($config, $this->sent(2)['config'], $change);
        }
    }

    public function testNothingToSayLeavesThePanelsDescriptionAlone(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]], ['clients' => []], ['clients' => [self::row()]]);

        $provider->updateClient(new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(30 * 86400)));

        self::assertSame('42 | amir', self::sent(2)['desc']);
    }

    /** S-UI's edit takes both counters at 0 for its reset of the client's usage: a change that is none never sends them so. */
    public function testAClientWithoutTrafficYetIsNeverSentBothCountersAtZero(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $fresh = self::row(['up' => 0, 'down' => 0]);
        $this->panel->ok(['clients' => [self::slim($fresh)]], ['clients' => [$fresh]], ['clients' => []], ['clients' => [['enable' => false] + $fresh]]);

        $provider->setClientEnabled('amir_1', false);

        $sent = self::sent(2);
        self::assertSame([false, 1, 0], [$sent['enable'], $sent['up'], $sent['down']], 'an upload of 1, which S-UI ignores');
    }

    public function testAKeptIdThatNoLongerHasTheNameIsLookedUpAfresh(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]]);
        $kept = $provider->findClient('amir_1');
        self::assertSame('amir_1', $kept?->name);

        // Deleted and made again by hand: id 7 is now someone else's, amir_1 is 12.
        $this->panel->reset();
        $this->panel->ok(['clients' => [self::row(['name' => 'reza_9'])]], ['clients' => [self::slim(['id' => 12])]], ['clients' => [self::row(['id' => 12])]]);

        self::assertSame('amir_1', $provider->findClient('amir_1')?->name);
        self::assertSame(['id=7', '', 'id=12'], array_map(fn(int $i): string => $this->panel->request($i)->getUri()->getQuery(), [0, 1, 2]));
    }

    public function testAChangeOfAClientThePanelDoesNotHaveIsNotFoundAndWritesNothing(): void
    {
        foreach (['update' => static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1')), 'switch' => static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), 'reset' => static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), 'delete' => static fn(ProviderInterface $p) => $p->deleteClient('amir_1')] as $case => $call) {
            $provider = $this->provider();
            $this->panel->ok(['clients' => [self::slim(['id' => 6, 'name' => 'sara_2'])]]);
            try {
                $call($provider);
                self::fail("{$case}: no such client");
            } catch (NotFoundException) {
                self::assertSame(['GET /app/apiv2/clients'], $this->panel->calls(), $case);
            }
        }
    }

    /** A save S-UI's database failed to commit is still answered as done: the read-back is the real check. */
    public function testAChangeTheClientDoesNotHaveWhenReadBackWasNotKept(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]], ['clients' => []], ['clients' => [self::row()]]);

        try {
            $provider->updateClient(new ClientSpec('amir_1', 60 * self::GIB, Expiry::afterFirstUse(30 * 86400), comment: '42 | amir'));
            self::fail('the quota did not change');
        } catch (SuiApiException $e) {
            self::assertFalse($e->mayHaveBeenDone(), 'the panel has the client as it was');
            self::assertSame('S-UI POST save (edit) failed: answered as done, but its database does not have it', $e->getMessage());
        }

        // What S-UI's minute job does meanwhile is no failure: a term started by the first traffic, a client out of quota switched off.
        $deadline = time() + 30 * 86400;
        $started = self::row(['volume' => 60 * self::GIB, 'up' => 20 * self::GIB, 'down' => 41 * self::GIB, 'delayStart' => false, 'expiry' => $deadline, 'enable' => false]);
        $this->panel->ok(['clients' => [self::row()]], ['clients' => []], ['clients' => [$started]]);
        $client = $provider->updateClient(new ClientSpec('amir_1', 60 * self::GIB, Expiry::afterFirstUse(30 * 86400), comment: '42 | amir'));
        self::assertSame($deadline, $client->expiry->deadline()?->getTimestamp());
        self::assertFalse($client->enabled);

        // A client made by hand with a deadline and a start from the first traffic both: a switch leaves them as they were.
        $both = self::row(['delayStart' => true, 'resetDays' => 7, 'expiry' => 1767225600]);
        $this->panel->reset();
        $this->panel->ok(['clients' => [$both]], ['clients' => []], ['clients' => [['enable' => false] + $both]]);
        $provider->setClientEnabled('amir_1', false);
        self::assertSame([true, 7, 1767225600, false], [self::sent(1)['delayStart'], self::sent(1)['resetDays'], self::sent(1)['expiry'], self::sent(1)['enable']]);

        // A read-back that fails is a failure after the write.
        $this->panel->ok(['clients' => [self::row()]], ['clients' => []]);
        $this->panel->raw(new Response(502));
        try {
            $provider->updateClient(new ClientSpec('amir_1', 60 * self::GIB));
            self::fail('the read after the write failed');
        } catch (ProviderException $e) {
            self::assertTrue($e->mayHaveBeenDone());
        }
    }

    /**
     * S-UI's minute job switches off a client over its quota or past its deadline, and gives a term waiting a deadline at
     * the first traffic — nothing else: a client read back otherwise was not kept.
     */
    public function testAReadBackTheMinuteJobCannotHaveLeftWasNotKept(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $off = self::row(['enable' => false]);
        $notKept = function (\Closure $call, string $case) use ($provider): void {
            try {
                $call($provider);
                self::fail($case);
            } catch (SuiApiException $e) {
                self::assertFalse($e->mayHaveBeenDone(), $case);
                self::assertSame('answered as done, but its database does not have it', $e->panelMessage, $case);
            }
        };

        // Switched on, read back off within its quota and term.
        $this->panel->ok(['clients' => [self::slim($off)]], ['clients' => [$off]], ['clients' => []], ['clients' => [$off]]);
        $notKept(static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), 'switched on, still off');

        // Off again over its quota, or past its deadline: the minute job's doing.
        foreach (['over its quota' => ['up' => 20 * self::GIB, 'down' => 11 * self::GIB], 'past its deadline' => ['delayStart' => false, 'expiry' => time() - 60]] as $case => $columns) {
            $depleted = $columns + $off;
            $this->panel->reset();
            $this->panel->ok(['clients' => [$depleted]], ['clients' => []], ['clients' => [$depleted]]);
            $provider->setClientEnabled('amir_1', true);
            self::assertTrue(self::sent(1)['enable'], $case);
        }

        // A term from the first connection sent to a client without one, read back still without one — an admin's
        // periodic reset of the same days or not —, or still with the deadline it had.
        $waiting = static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(30 * 86400), comment: '42 | amir'));
        $dated = self::row(['delayStart' => false, 'expiry' => time() + 5 * 86400]);
        foreach ([
            'never' => self::row(['delayStart' => false, 'resetDays' => 0, 'expiry' => 0]),
            'a periodic reset every 30 days' => self::row(['delayStart' => false, 'autoReset' => true, 'resetDays' => 30, 'expiry' => 0]),
            'a deadline' => $dated,
        ] as $case => $before) {
            $this->panel->ok(['clients' => [$before]], ['clients' => []], ['clients' => [$before]]);
            $notKept($waiting, "a term waiting sent to a client with {$case}, which it still has");
        }

        // That deadline replaced by a term the first traffic started meanwhile: kept.
        $deadline = time() + 30 * 86400;
        $this->panel->ok(['clients' => [$dated]], ['clients' => []], ['clients' => [self::row(['delayStart' => false, 'expiry' => $deadline])]]);
        self::assertSame($deadline, $waiting($provider)->expiry->deadline()?->getTimestamp());

        // A client waiting with 7 days of its own, which the first traffic started while a save of 30 that S-UI never
        // committed was out: its own term, not the one sent.
        $own = self::row(['delayStart' => true, 'resetDays' => 7, 'expiry' => 0]);
        $this->panel->ok(['clients' => [$own]], ['clients' => []], ['clients' => [array_replace($own, ['delayStart' => false, 'expiry' => time() + 7 * 86400])]]);
        $notKept($waiting, 'its own term started meanwhile');

        // An admin's periodic reset from the first traffic, switched on and started meanwhile: the minute job sets its
        // next reset and leaves its deadline as it was — none.
        $periodic = self::row(['enable' => false, 'delayStart' => true, 'autoReset' => true, 'resetDays' => 30, 'expiry' => 0, 'nextReset' => 0]);
        $this->panel->reset();
        $this->panel->ok(['clients' => [$periodic]], ['clients' => []], ['clients' => [array_replace($periodic, ['enable' => true, 'delayStart' => false, 'nextReset' => time() + 30 * 86400])]]);
        $provider->setClientEnabled('amir_1', true);
        self::assertSame([true, true, true, 30, 0], [self::sent(1)['enable'], self::sent(1)['delayStart'], self::sent(1)['autoReset'], self::sent(1)['resetDays'], self::sent(1)['expiry']], 'its term sent back as it was');
    }

    public function testAResetSendsBothCountersAtZeroAndNeverThePanelsWholeReset(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $folded = self::row(['up' => 0, 'down' => 0, 'totalUp' => 5 * self::GIB + 1024 ** 2, 'totalDown' => 10 * self::GIB]);
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]], ['clients' => []], ['clients' => [$folded]]);

        $provider->resetClientTraffic('amir_1');

        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients', 'POST /app/apiv2/save', 'GET /app/apiv2/clients'], $this->panel->calls(), 'never apiv2/resetTraffic: it resets and switches on every client');
        self::assertSame(array_replace(self::row(), ['up' => 0, 'down' => 0]), self::sent(2), 'the rest as read: S-UI folds the counters into the totals itself');

        // Traffic counted between the read and the save is folded too, and the counters count again: done.
        $this->panel->ok(['clients' => [self::row()]], ['clients' => []], ['clients' => [self::row(['up' => 2048, 'down' => 4096, 'totalUp' => 5 * self::GIB + 2 * 1024 ** 2, 'totalDown' => 10 * self::GIB + 1024 ** 2])]]);
        $provider->resetClientTraffic('amir_1');

        // Answered as done, but read back with the totals as they were: S-UI did not commit it (the counters, which the
        // traffic count keeps moving, say nothing).
        foreach (['as read' => self::row(), 'counted on' => self::row(['up' => 2 * 1024 ** 2])] as $case => $kept) {
            $this->panel->ok(['clients' => [self::row()]], ['clients' => []], ['clients' => [$kept]]);
            try {
                $provider->resetClientTraffic('amir_1');
                self::fail("{$case}: the totals did not grow");
            } catch (SuiApiException $e) {
                self::assertFalse($e->mayHaveBeenDone(), $case);
                self::assertSame('answered as done, but its database does not have it', $e->panelMessage);
            }
        }
    }

    public function testADeleteSendsTheBareIdAndHoldsTheClientGone(): void
    {
        $provider = $this->provider();
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]], ['clients' => [], 'inbounds' => []], ['clients' => null]);

        $provider->deleteClient('amir_1');

        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients', 'POST /app/apiv2/save', 'GET /app/apiv2/clients'], $this->panel->calls());
        self::assertSame(['object' => 'clients', 'action' => 'del', 'data' => '7'], $this->panel->params(2));
        self::assertSame('id=7', $this->panel->request(3)->getUri()->getQuery());

        // Still there afterwards: S-UI did not commit it.
        $this->panel->reset();
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]], ['clients' => [self::slim()]], ['clients' => [self::row()]]);
        try {
            $provider->deleteClient('amir_1');
            self::fail('the client is still there');
        } catch (SuiApiException $e) {
            self::assertFalse($e->mayHaveBeenDone());
        }
    }

    public function testFindingAClientReadsItsFullRowAndPresenceOnlyWhenAsked(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim(['id' => 6, 'name' => 'sara_2'])]]);
        self::assertNull($provider->findClient('amir_1'));

        $this->panel->reset();
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]], ['inbound' => ['vless-443'], 'user' => ['sara_2', 'amir_1'], 'outbound' => ['direct']]);
        $client = $provider->findClient('amir_1', presence: true);
        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients', 'GET /app/apiv2/onlines'], $this->panel->calls());
        self::assertTrue($client?->online);
        self::assertSame(30 * 86400, $client->expiry->pendingSeconds());

        // S-UI leaves an empty list out.
        $this->panel->ok(['clients' => [self::row()]], (object) []);
        self::assertFalse($provider->findClient('amir_1', presence: true)?->online);
    }

    public function testATermIsReadFromSuisColumns(): void
    {
        $cases = [
            'waiting for the first traffic' => [['delayStart' => true, 'autoReset' => false, 'resetDays' => 7, 'expiry' => 0], 7 * 86400, null],
            'started by it' => [['delayStart' => false, 'resetDays' => 7, 'expiry' => 1767225600], null, 1767225600],
            'a deadline with a start not yet seen' => [['delayStart' => true, 'resetDays' => 7, 'expiry' => 1767225600], null, 1767225600],
            'a periodic reset from the first traffic, no end' => [['delayStart' => true, 'autoReset' => true, 'resetDays' => 30, 'expiry' => 0], null, null],
            'no days' => [['delayStart' => true, 'resetDays' => 0, 'expiry' => 0], null, null],
            'never' => [['delayStart' => false, 'resetDays' => 0, 'expiry' => 0], null, null],
        ];
        foreach ($cases as $case => [$columns, $pending, $deadline]) {
            $provider = $this->provider(['subscription_url' => self::SUB]);
            $this->panel->ok(['clients' => [self::slim()]], ['clients' => [$columns + self::row()]]);

            $expiry = $provider->findClient('amir_1')?->expiry;

            self::assertSame([$pending, $deadline], [$expiry?->pendingSeconds(), $expiry?->deadline()?->getTimestamp()], $case);
        }
    }

    /**
     * A number no one set — a corrupt row's — is read as the most the shop holds, never as more than an integer keeps: one
     * such client would otherwise break the reading of every other. All a panel really gives is read as it is.
     */
    public function testAnAbsurdNumberIsBoundedAndEveryRealOneReadAsItIs(): void
    {
        foreach ([1 => 1, 30 => 30, 3650 => 3650, 36500 => 36500, 2_932_896 => 2_932_896, 2_932_897 => 2_932_896, PHP_INT_MAX => 2_932_896] as $days => $read) {
            $provider = $this->provider(['subscription_url' => self::SUB]);
            $row = self::row(['delayStart' => true, 'resetDays' => $days, 'expiry' => 0]);
            $this->panel->ok(['clients' => [self::slim()]], ['clients' => [$row]]);

            self::assertSame($read * 86400, $provider->findClient('amir_1')?->expiry->pendingSeconds(), (string) $days);
        }

        $half = PHP_INT_MAX >> 1;
        foreach ([[0, 0, 0], [1, 5 * self::GIB, 5 * self::GIB + 1], [1024 ** 5, 1024 ** 6, 1024 ** 5 + 1024 ** 6], [$half, $half, 2 * $half], [PHP_INT_MAX, 7, $half + 7], [PHP_INT_MAX, PHP_INT_MAX, 2 * $half], [-PHP_INT_MAX, -PHP_INT_MAX, -2 * $half]] as [$up, $down, $used]) {
            $provider = $this->provider(['subscription_url' => self::SUB]);
            $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row(['up' => $up, 'down' => $down])]]);

            self::assertSame($used, $provider->findClient('amir_1')?->usedBytes(), "{$up} up, {$down} down");
        }
    }

    public function testTheListReadsFullRowsOnlyForClientsWithoutADeadlineAHundredAtATime(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $slim = [self::slim(['id' => 1, 'name' => 'dated', 'expiry' => 1767225600])];
        $full = [];
        for ($id = 2; $id <= 151; $id++) {
            $slim[] = self::slim(['id' => $id, 'name' => "c{$id}"]);
            $full[] = self::row(['id' => $id, 'name' => "c{$id}", 'resetDays' => $id === 2 ? 3 : 30]);
        }
        $this->panel->ok(['clients' => $slim], ['clients' => array_slice($full, 0, 100)], ['clients' => array_slice($full, 100)]);

        $clients = $provider->listClients();

        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients', 'GET /app/apiv2/clients'], $this->panel->calls());
        self::assertSame('id=' . implode('%2C', range(2, 101)), $this->panel->request(1)->getUri()->getQuery(), 'the dated one needs no full row');
        self::assertSame('id=' . implode('%2C', range(102, 151)), $this->panel->request(2)->getUri()->getQuery());
        self::assertCount(151, $clients);
        self::assertSame(1767225600, $clients[0]->expiry->deadline()?->getTimestamp());
        self::assertSame(3 * 86400, $clients[1]->expiry->pendingSeconds(), 'the term the list does not show');
        self::assertSame(self::SUB . '/c151', $clients[150]->subscriptionUrl);
        self::assertNull($clients[1]->online, 'no presence in a listing');
    }

    public function testTheSubscriptionLinkIsTheNameUnderTheAddressSuiBuildsItsLinksOn(): void
    {
        $cases = [
            'its domain, with a certificate' => [self::SETTINGS, 'https://sub.example.com:2096/sub/amir_1'],
            'the panel\'s host, plain, always with the port' => [['subPort' => '80', 'subPath' => '/s/', 'subDomain' => '', 'subCertFile' => '', 'subKeyFile' => ''], 'http://s.example:80/s/amir_1'],
            'at the root' => [['subPort' => '2096', 'subPath' => '/', 'subDomain' => 'sub.example.com'], 'http://sub.example.com:2096/amir_1'],
            'its own URI' => [['subURI' => 'https://cdn.example.com/feed/'] + self::SETTINGS, 'https://cdn.example.com/feed/amir_1'],
            'its own URI without the slash' => [['subURI' => 'https://cdn.example.com/feed'] + self::SETTINGS, 'https://cdn.example.com/feed/amir_1'],
        ];
        foreach ($cases as $case => [$settings, $link]) {
            $provider = $this->provider();
            $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]], $settings, ['clients' => [self::row()]]);

            $first = $provider->findClient('amir_1');
            $again = $provider->findClient('amir_1');
            self::assertSame([$link, $link], [$first?->subscriptionUrl, $again?->subscriptionUrl], $case);
            self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients', 'GET /app/apiv2/settings', 'GET /app/apiv2/clients'], $this->panel->calls(), "{$case}: the settings read once");
        }

        $provider = $this->provider(['subscription_url' => 'https://proxy.example.com/s/']);
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]]);
        self::assertSame('https://proxy.example.com/s/amir_1', $provider->findClient('amir_1')?->subscriptionUrl, 'the server\'s own prefix, without asking');
        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients'], $this->panel->calls());
    }

    public function testALinkFindsTheClientByItsNameUnderThePanelsSubscriptionFolder(): void
    {
        $provider = $this->provider(['subscription_url' => 'https://sub.example.com/feeds-all']);
        $named = self::row(['id' => 9, 'name' => 'customer_1~k3x9p2m7q8wz']);
        $this->panel->ok(['clients' => [self::slim(), self::slim($named)]], ['clients' => [$named]]);

        $client = $provider->findClientByLink(self::link('my link: https://sub.example.com/feeds-all/customer_1~k3x9p2m7q8wz?format=json'));

        self::assertSame('customer_1', $client?->name);
        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients'], $this->panel->calls());
        self::assertSame('id=9', $this->panel->request(1)->getUri()->getQuery());

        // The name under another folder is any word in a web address, not the panel's link.
        $this->panel->reset();
        $this->panel->ok(['clients' => [self::slim(), self::slim($named)]]);
        self::assertNull($provider->findClientByLink(self::link('https://shop.example.com/products/customer_1~k3x9p2m7q8wz')));
        self::assertSame(['GET /app/apiv2/clients'], $this->panel->calls(), 'no config to look for');

        // The default /sub/ is too short for ClientLink to keep: the tailed name alone then.
        $provider = $this->provider(['subscription_url' => 'https://sub.example.com/sub']);
        $this->panel->ok(['clients' => [self::slim($named)]], ['clients' => [$named]]);
        self::assertSame('customer_1', $provider->findClientByLink(self::link('https://sub.example.com:2096/sub/customer_1~k3x9p2m7q8wz'))?->name);

        // A name no client has finds nothing.
        $this->panel->ok(['clients' => [self::slim()]]);
        self::assertNull($provider->findClientByLink(self::link('https://sub.example.com:2096/sub/someone_else~k3x9p2m7q8wz')));
    }

    /**
     * A client made by hand has no tail: its name is no secret — any address ending in it would claim it, and its
     * claimer could then give it a new link and shut its own user out —, so its subscription link finds nothing, under
     * the default /sub/ or a folder of the panel's own. A config of it, whose credentials are, does.
     */
    public function testAClientMadeByHandIsFoundByAConfigAloneNeverByItsSubscriptionLink(): void
    {
        $hand = self::row(['id' => 9, 'name' => 'customer_1']);
        foreach (['https://sub.example.com/sub' => 'https://sub.example.com:2096/sub/customer_1', 'https://sub.example.com/feeds-all' => 'https://sub.example.com/feeds-all/customer_1?format=json'] as $prefix => $url) {
            $provider = $this->provider(['subscription_url' => $prefix]);
            $this->panel->ok(['clients' => [self::slim(['id' => 6, 'name' => 'sara_2~aaaaaaaaaaaa']), self::slim($hand)]]);

            self::assertNull($provider->findClientByLink(self::link($url)), $url);
            self::assertSame(['GET /app/apiv2/clients'], $this->panel->calls(), "{$url}: no config to look for");
        }

        $this->panel->ok(['clients' => [self::slim($hand)]], ['clients' => [$hand]]);
        self::assertSame('customer_1', $provider->findClientByLink(self::link('vless://' . self::UUID . '@s.example:443#customer_1'))?->name);
    }

    /**
     * The client a link finds counts only when it is the one its shop's name stands for — the tailed one, then the
     * newest —: every later call by that name (the claim's relabelling first) reaches that one, so another found would
     * hand the customer someone else's client. Such a link claims nothing.
     */
    public function testALinkToAClientItsNameDoesNotStandForClaimsNothing(): void
    {
        // Two tailed clients for one name — an older one left by a failed take-back or a move —: the older one's link.
        $provider = $this->provider(['subscription_url' => 'https://sub.example.com/sub']);
        $older = self::slim(['id' => 4, 'name' => 'alirezaxyz~aaaaaaaaaaaa']);
        $newer = self::row(['id' => 9, 'name' => 'alirezaxyz~bbbbbbbbbbbb']);
        $this->panel->ok(['clients' => [$older, self::slim($newer)]]);
        self::assertNull($provider->findClientByLink(self::link('https://sub.example.com:2096/sub/alirezaxyz~aaaaaaaaaaaa')));
        self::assertSame(['GET /app/apiv2/clients'], $this->panel->calls(), 'not read: the name stands for id 9');

        $this->panel->ok(['clients' => [$older, self::slim($newer)]], ['clients' => [$newer]]);
        $client = $provider->findClientByLink(self::link('https://sub.example.com:2096/sub/alirezaxyz~bbbbbbbbbbbb'));
        self::assertSame(['alirezaxyz', 'https://sub.example.com/sub/alirezaxyz~bbbbbbbbbbbb'], [$client?->name, $client?->subscriptionUrl]);

        // A client made by hand beside a tailed one the shop left, both "alirezaxyz": a config of the hand-made one.
        $provider = $this->provider(['subscription_url' => 'https://sub.example.com/sub']);
        $config = SuiConfig::fresh('alirezaxyz~k3x9p2m7q8wz');
        $orphan = self::row(['id' => 7, 'name' => 'alirezaxyz~k3x9p2m7q8wz', 'config' => $config]);
        $hand = self::row(['id' => 9, 'name' => 'alirezaxyz']);
        $this->panel->ok(['clients' => [self::slim($orphan), self::slim($hand)]], ['clients' => [$orphan, $hand]]);
        self::assertNull($provider->findClientByLink(self::link('vless://' . self::UUID . '@s.example:443#alirezaxyz')));

        // Its subscription link, no secret, finds nothing either; the shop's own client's config finds it.
        $this->panel->ok(['clients' => [self::slim($orphan), self::slim($hand)]]);
        self::assertNull($provider->findClientByLink(self::link('https://sub.example.com:2096/sub/alirezaxyz')));
        $this->panel->ok(['clients' => [self::slim($orphan), self::slim($hand)]], ['clients' => [$orphan, $hand]]);
        $client = $provider->findClientByLink(self::link("vless://{$config['vless']['uuid']}@s.example:443#alirezaxyz"));
        self::assertSame(['alirezaxyz', 'https://sub.example.com/sub/alirezaxyz~k3x9p2m7q8wz'], [$client?->name, $client?->subscriptionUrl]);
    }

    public function testAConfigFindsTheClientByItsCredentialsAmongTheFullRows(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $other = self::row(['id' => 6, 'name' => 'sara_2', 'config' => SuiConfig::fresh('sara_2')]);
        $this->panel->ok(['clients' => [self::slim(['id' => 6, 'name' => 'sara_2']), self::slim()]], ['clients' => [$other, self::row()]]);

        $client = $provider->findClientByLink(self::link('vless://' . strtoupper(self::UUID) . '@s.example:443?security=reality&type=tcp#amir'));

        self::assertSame('amir_1', $client?->name);
        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients'], $this->panel->calls());
        self::assertSame('id=6%2C7', $this->panel->request(1)->getUri()->getQuery());

        // A Shadowsocks 2022 config: the server's key, then the client's.
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]]);
        $userinfo = base64_encode('2022-blake3-aes-128-gcm:c2VydmVyLWtleS0xNmJ5dGU=:' . self::KEY16);
        self::assertSame('amir_1', $provider->findClientByLink(self::link("ss://{$userinfo}@s.example:8388#amir"))?->name);

        // A password that is the client's own name is no secret.
        $this->panel->ok(['clients' => [self::slim(['name' => 'amir_1234'])]], ['clients' => [self::row(['name' => 'amir_1234', 'config' => ['trojan' => ['name' => 'amir_1234', 'password' => 'amir_1234']]])]]);
        self::assertNull($provider->findClientByLink(self::link('trojan://amir_1234@s.example:443#x')));
    }

    public function testConfigsAreTheLinksOnTheClientsRowButThoseOfAnInboundSwitchedOff(): void
    {
        $vless = 'vless://' . self::UUID . '@s.example:443?security=reality&sni=www.speedtest.net&fp=chrome&pbk=Zx5Yc7Vb9Nm1Qw3Er5Ty7Ui9Op1As3Df5Gh7Jk9Lz1&sid=6ba85179&type=tcp&flow=xtls-rprx-vision#vless-443';
        $external = 'trojan://Ext-Pass-9@cdn.example.com:443?security=tls&sni=cdn.example.com#trojan-8443';
        $links = [
            ['remark' => 'trojan-8443', 'type' => 'external', 'uri' => $external],
            ['remark' => 'vless-443', 'type' => 'local', 'uri' => $vless],
            ['remark' => 'trojan-8443', 'type' => 'local', 'uri' => 'trojan://' . self::PASSWORD . '@s.example:8443?security=tls&sni=s.example#trojan-8443'],
            ['remark' => 'ss-managed', 'type' => 'local', 'uri' => 'ss://' . base64_encode('2022-blake3-aes-256-gcm:' . self::KEY32) . '@s.example:8388#ss-managed'],
            ['remark' => 'other', 'type' => 'sub', 'uri' => 'https://sub.other.example/s/k3x9p2m7'],
            ['remark' => 'odd', 'type' => 'sub', 'uri' => 'vless://' . self::UUID . '@odd.example:443#odd'],
            ['remark' => 'vless-443', 'type' => 'local', 'uri' => $vless],
        ];
        $inbounds = ['inbounds' => [
            ['id' => 1, 'type' => 'vless', 'tag' => 'vless-443', 'enable' => true, 'tls_id' => 1, 'listen_port' => 443, 'users' => ['amir_1']],
            ['id' => 3, 'type' => 'trojan', 'tag' => 'trojan-8443', 'enable' => false, 'tls_id' => 1, 'listen_port' => 8443, 'users' => ['amir_1']],
            ['id' => 4, 'type' => 'shadowsocks', 'tag' => 'ss-managed', 'enable' => false, 'tls_id' => 0, 'listen_port' => 8388],
        ]];
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row(['inbounds' => [1, 3, 4], 'links' => $links])]], $inbounds);

        $configs = $provider->configsOf('amir_1');

        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients', 'GET /app/apiv2/inbounds'], $this->panel->calls(), 'the full row, then the inbounds for those switched off');
        self::assertSame('id=7', $this->panel->request(1)->getUri()->getQuery());
        self::assertSame([$vless, $external], $configs, 'S-UI\'s own first, those of an inbound switched off (one it lists no users on too) left out as its subscription leaves them, then the admin\'s — even named as such an inbound —; an outside subscription is none');
    }

    public function testAClientWithoutLinksOfItsOwnHasNoInboundsAskedAndAPseudoConfigIsNone(): void
    {
        $external = 'hysteria2://Ext-Pass-9@cdn.example.com:8443?sni=cdn.example.com#cdn';
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row(['links' => [['remark' => 'cdn', 'type' => 'external', 'uri' => $external]]])]]);
        self::assertSame([$external], $provider->configsOf('amir_1'));
        self::assertCount(2, $this->panel->calls(), 'no local links: the inbounds are not asked');

        // S-UI leaves an empty list out.
        $this->panel->reset();
        $row = self::row();
        unset($row['links']);
        $this->panel->ok(['clients' => [$row]]);
        self::assertSame([], $provider->configsOf('amir_1'));
        self::assertSame(['GET /app/apiv2/clients'], $this->panel->calls(), 'by the id kept');

        // A panel the shop reaches on the loopback: S-UI writes that host into an inbound without an address.
        $this->panel->reset();
        $this->panel->ok(['clients' => [self::row(['links' => [['remark' => 'vless-443', 'type' => 'local', 'uri' => 'vless://' . self::UUID . '@127.0.0.1:443?type=tcp#vless-443']]])]], self::INBOUNDS);
        self::assertSame([], $provider->configsOf('amir_1'));
    }

    public function testConfigsOfAClientThePanelDoesNotHaveIsNotFound(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim(['id' => 6, 'name' => 'sara_2'])]]);

        try {
            $provider->configsOf('amir_1');
            self::fail('no such client');
        } catch (NotFoundException) {
            self::assertSame(['GET /app/apiv2/clients'], $this->panel->calls());
        }
    }

    public function testANewLinkIsANewTailAndNewCredentialsThenTheOldNamesConnectionsClosed(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $tailed = self::row(['name' => self::TAILED]);
        $this->panel->ok(['clients' => [self::slim($tailed)]], ['clients' => [$tailed]], ['clients' => [self::slim(['name' => SuiPanel::NEW])], 'inbounds' => []], ['clients' => [self::row(['name' => SuiPanel::NEW])]]);
        $this->panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"success":true,"msg":"closeSessions","obj":null}'));

        $client = $provider->rotateClientCredentials('amir_1');

        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients', 'POST /app/apiv2/save', 'GET /app/apiv2/clients', 'POST /app/apiv2/closeSessions'], $this->panel->calls());
        $sent = self::sent(2);
        $new = $sent['name'];
        self::assertSame('edit', $this->panel->params(2)['action']);
        self::assertMatchesRegularExpression('/^amir_1~[a-z0-9]{12}\z/', $new);
        self::assertNotSame(self::TAILED, $new, 'a new tail: a new link');
        self::assertRenewed(self::credentials(), $sent['config'], $new);
        self::assertSame(array_diff_key($tailed, ['name' => 0, 'config' => 0]), array_diff_key($sent, ['name' => 0, 'config' => 0]), 'limits, term, counters, links and inbounds as they were');
        self::assertSame('id=7', $this->panel->request(3)->getUri()->getQuery(), 'read back under its new name');
        self::assertSame(['u' => self::TAILED], $this->panel->params(4), 'the old name\'s open connections closed');
        self::assertSame(['amir_1', self::SUB . '/' . $new], [$client->name, $client->subscriptionUrl]);

        // The id is kept under the shop's name: the next call finds the client by it, its new name and all.
        $this->panel->reset();
        $this->panel->ok(['clients' => [self::row(['name' => $new])]]);
        self::assertSame(self::SUB . '/' . $new, $provider->findClient('amir_1')?->subscriptionUrl);
        self::assertSame(['GET /app/apiv2/clients'], $this->panel->calls());
    }

    public function testAClientMadeBeforeTheTailGetsOneWithItsNewLink(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [self::row()]], ['clients' => []], ['clients' => [self::row(['name' => SuiPanel::NEW])]], null);

        $client = $provider->rotateClientCredentials('amir_1');

        self::assertMatchesRegularExpression('#^https://sub\.example\.com/sub/amir_1~[a-z0-9]{12}\z#', (string) $client->subscriptionUrl);
        self::assertSame(['u' => 'amir_1'], $this->panel->params(4));
    }

    /** What an admin set beside the secrets stays; a set the client lacks is added whole. */
    public function testANewLinkRenewsOnlyTheSecretsAndAddsTheSetsTheClientLacks(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $config = ['vless' => ['name' => 'amir_1', 'uuid' => self::UUID, 'flow' => ''], 'vmess' => ['name' => 'amir_1', 'uuid' => self::UUID, 'alterId' => 0, 'security' => 'aes-128-gcm'], 'wireguard' => ['name' => 'amir_1', 'private_key' => 'kept']];
        $row = self::row(['config' => $config]);
        $this->panel->ok(['clients' => [self::slim()]], ['clients' => [$row]], ['clients' => []], ['clients' => [self::row(['name' => SuiPanel::NEW])]], null);

        $provider->rotateClientCredentials('amir_1');

        $renewed = self::sent(2)['config'];
        $new = self::sent(2)['name'];
        self::assertSame(['name' => $new, 'uuid' => $renewed['vless']['uuid'], 'flow' => ''], $renewed['vless'], 'a flow cleared on purpose stays cleared');
        self::assertNotSame(self::UUID, $renewed['vless']['uuid']);
        self::assertSame(['name' => $new, 'uuid' => $renewed['vless']['uuid'], 'alterId' => 0, 'security' => 'aes-128-gcm'], $renewed['vmess']);
        self::assertSame(['name' => 'amir_1', 'private_key' => 'kept'], $renewed['wireguard'], 'a set of no protocol the shop knows, as it was');
        self::assertCount(16, $renewed, 'the 15 sets, the missing ones added');
        self::assertSame(['name' => $new, 'password' => $renewed['trojan']['password']], $renewed['trojan']);
    }

    public function testANewLinkThePanelDidNotKeepOrCouldNotFinishIsSaidSo(): void
    {
        // The read-back still has the old name: S-UI did not commit it, nothing changed.
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $tailed = self::row(['name' => self::TAILED]);
        $this->panel->ok(['clients' => [self::slim($tailed)]], ['clients' => [$tailed]], ['clients' => []], ['clients' => [$tailed]]);
        try {
            $provider->rotateClientCredentials('amir_1');
            self::fail('the old name is still there');
        } catch (SuiApiException $e) {
            self::assertFalse($e->mayHaveBeenDone());
        }
        self::assertNotContains('POST /app/apiv2/closeSessions', $this->panel->calls());

        // Taken, but the connections could not be closed (sing-box down): the new link stands, the failure only noted —
        // the save made S-UI drop the old name already.
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim($tailed)]], ['clients' => [$tailed]], ['clients' => []], ['clients' => [self::row(['name' => SuiPanel::NEW])]]);
        $this->panel->fail('closeSessions: core is not running');
        $client = $provider->rotateClientCredentials('amir_1');
        self::assertSame(self::SUB . '/' . $this->sui->sent, $client->subscriptionUrl);
        self::assertCount(1, $this->logged);
        self::assertStringContainsString('did not close its old connections', $this->logged[0]);
        self::assertStringContainsString('core is not running', $this->logged[0]);
        self::assertStringNotContainsString(self::UUID, $this->logged[0]);

        // Taken, but its read failed: a failure after the write.
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [self::slim($tailed)]], ['clients' => [$tailed]], ['clients' => []]);
        $this->panel->raw(new Response(502));
        try {
            $provider->rotateClientCredentials('amir_1');
            self::fail('the read after the write failed');
        } catch (ProviderException $e) {
            self::assertTrue($e->mayHaveBeenDone());
        }
    }

    public function testATailedSubscriptionLinkFindsItsClientByTheShopsName(): void
    {
        $provider = $this->provider(['subscription_url' => 'https://sub.example.com/sub']);
        $tailed = self::row(['id' => 9, 'name' => self::TAILED]);
        $this->panel->ok(['clients' => [self::slim(['id' => 6, 'name' => 'sara_2~aaaaaaaaaaaa']), self::slim($tailed)]], ['clients' => [$tailed]]);

        $client = $provider->findClientByLink(self::link('my service: https://sub.example.com:2096/sub/' . self::TAILED . '?format=json'));

        self::assertSame(['amir_1', 'https://sub.example.com/sub/' . self::TAILED], [$client?->name, $client?->subscriptionUrl]);
        self::assertSame('id=9', $this->panel->request(1)->getUri()->getQuery());

        // The shop's name alone is no link to it.
        $this->panel->ok(['clients' => [self::slim($tailed)]]);
        self::assertNull($provider->findClientByLink(self::link('https://sub.example.com:2096/sub/amir_1~guessed')));

        // A hand-made client whose name looks like a tail with a dash is no tailed client: its link, no secret, finds
        // nothing; a config of it finds it as its own, not another's.
        $dashed = self::row(['id' => 6, 'name' => 'ali-989121234567']);
        $ali = self::row(['id' => 7, 'name' => 'ali', 'config' => SuiConfig::fresh('ali')]);
        $this->panel->ok(['clients' => [self::slim($dashed), self::slim($ali)]]);
        self::assertNull($provider->findClientByLink(self::link('https://sub.example.com:2096/sub/ali-989121234567')));
        $this->panel->ok(['clients' => [self::slim($dashed), self::slim($ali)]], ['clients' => [$dashed, $ali]]);
        self::assertSame('ali-989121234567', $provider->findClientByLink(self::link('vless://' . self::UUID . '@s.example:443#ali'))?->name);
    }

    /** Read as "no clients", every service on the panel would count as gone. */
    public function testAnAnswerWithoutTheClientsIsNoEmptyList(): void
    {
        foreach (['nothing' => null, 'something else' => ['inbounds' => []]] as $case => $answer) {
            foreach ([static fn(ProviderInterface $panel): mixed => $panel->listClients(), static fn(ProviderInterface $panel): mixed => $panel->findClient('amir_1')] as $call) {
                $provider = $this->provider();
                $this->panel->ok($answer);
                try {
                    $call($provider);
                    self::fail("{$case}: no clients were answered");
                } catch (UnexpectedResponseException $e) {
                    self::assertFalse($e->mayHaveBeenDone(), $case);
                }
            }
        }

        $provider = $this->provider();
        $this->panel->ok(['clients' => null]);
        self::assertSame([], $provider->listClients(), "a panel without a client answers Go's null");
    }

    /**
     * Every write, met by every failure: whether it may have been done is said right, and it is sent once. S-UI's own
     * refusal of a save (`save: …`) is one it rolled back; one it words otherwise comes after its commit.
     */
    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $said = static fn(string $msg): Response => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['success' => false, 'msg' => $msg, 'obj' => null]));
        $failures = PanelFailures::all() + ['its own refusal' => [$said('save: no'), false], 'its refusal after the commit' => [$said('clients: no'), true]];
        $client = [['clients' => [self::slim()]], ['clients' => [self::row()]]];
        $writes = [
            'create' => [[self::INBOUNDS], static fn(ProviderInterface $p) => $p->createClient(['1'], new ClientSpec('amir_1'))],
            'update' => [$client, static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'new link' => [$client, static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')],
            'switch' => [$client, static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'delete' => [$client, static fn(ProviderInterface $p) => $p->deleteClient('amir_1')],
            'reset' => [$client, static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ];
        foreach ($writes as $write => [$before, $call]) {
            foreach ($failures as $case => [$failure, $mayHave]) {
                $provider = $this->provider(['subscription_url' => self::SUB]);
                $this->panel->ok(...$before);
                PanelFailures::queue($this->panel, $failure);

                $e = self::failure(static fn() => $call($provider), "{$write}: {$case}");
                self::assertSame($mayHave, $e->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertNotInstanceOf(NotFoundException::class, $e, "{$write}: {$case}");
                self::assertCount(count($before) + 1, $this->panel->calls(), "{$write}: {$case}: sent once");
            }
        }
    }

    /**
     * What follows a save, met by every failure: the read of what it left says it may have been done, whatever failed it;
     * a new link's old connections that would not close leave the link given.
     */
    public function testAFailureAfterASaveNeverSaysItWasNotMade(): void
    {
        $client = [['clients' => [self::slim()]], ['clients' => [self::row()]], ['clients' => []]];
        $writes = [
            'create' => [[self::INBOUNDS, ['clients' => [self::slim(['name' => SuiPanel::NEW])]]], static fn(ProviderInterface $p) => $p->createClient(['1'], new ClientSpec('amir_1'))],
            'update' => [$client, static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'new link' => [$client, static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')],
            'switch' => [$client, static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'delete' => [$client, static fn(ProviderInterface $p) => $p->deleteClient('amir_1')],
            'reset' => [$client, static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ];
        foreach (PanelFailures::all() as $case => [$failure]) {
            foreach ($writes as $write => [$before, $call]) {
                $provider = $this->provider(['subscription_url' => self::SUB]);
                $this->panel->ok(...$before);
                PanelFailures::queue($this->panel, $failure);

                self::assertTrue(self::failure(static fn() => $call($provider), "{$write}: {$case}")->mayHaveBeenDone(), "{$write}: {$case}");
            }

            $provider = $this->provider(['subscription_url' => self::SUB]);
            $this->panel->ok(...$client, ...[['clients' => [self::row(['name' => SuiPanel::NEW])]]]);
            PanelFailures::queue($this->panel, $failure);
            $link = $provider->rotateClientCredentials('amir_1')->subscriptionUrl;
            self::assertSame(self::SUB . "/{$this->sui->sent}", $link, "the old connections: {$case}");
            self::assertCount(1, $this->logged, $case);
        }
    }

    /** A read that fails is thrown, whatever failed it: never "no such client", nor an empty panel. */
    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        foreach (self::reads() + ['the status' => [[], static fn(ProviderInterface $p) => $p->status()]] as $read => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider();
                $this->panel->ok(...$before);
                PanelFailures::queue($this->panel, $failure);

                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider), "{$read}: {$case}"), "{$read}: {$case}");
                self::assertCount(count($before) + 1, $this->panel->calls(), "{$read}: {$case}: asked once");
            }
        }
    }

    /**
     * A success with something else's content is a failure of each read: never no client, no inbounds, nor a link on
     * settings the panel never gave. Its onlines and a client's links are not among them: S-UI leaves an empty list out.
     *
     * @param list<array<string, mixed>> $before
     * @param \Closure(ProviderInterface): mixed $call
     */
    #[DataProvider('reads')]
    public function testASuccessWithoutWhatWasAskedForIsNeverNothingThere(array $before, \Closure $call): void
    {
        foreach (['something else' => ['status' => 'ok'], 'a bare word' => 'ok', 'nothing' => null] as $case => $content) {
            $provider = $this->provider();
            $this->panel->ok(...$before, ...[$content]);

            $e = self::failure(static fn() => $call($provider), $case);
            self::assertNotInstanceOf(NotFoundException::class, $e, $case);
            self::assertCount(count($before) + 1, $this->panel->calls(), $case);
        }
    }

    /** @return array<string, array{list<array<string, mixed>>, \Closure(ProviderInterface): mixed}> Every read a client or an inbound hangs on, by the answers before the one it is named after */
    public static function reads(): array
    {
        $list = ['clients' => [self::slim()]];
        $config = 'vless://' . self::UUID . '@s.example:443#amir';

        return [
            'the connection test' => [[], static fn(ProviderInterface $p) => $p->testConnection()],
            'the inbounds' => [[], static fn(ProviderInterface $p) => $p->listInbounds()],
            'a client, in the list' => [[], static fn(ProviderInterface $p) => $p->findClient('amir_1')],
            'a client, its row' => [[$list], static fn(ProviderInterface $p) => $p->findClient('amir_1')],
            'the settings for its link' => [[$list, ['clients' => [self::row()]]], static fn(ProviderInterface $p) => $p->findClient('amir_1')],
            'every client' => [[], static fn(ProviderInterface $p) => $p->listClients()],
            'the terms of every client' => [[$list], static fn(ProviderInterface $p) => $p->listClients()],
            'a config\'s' => [[], static fn(ProviderInterface $p) => $p->findClientByLink(self::link($config))],
            'the inbounds switched off, for the configs' => [[$list, ['clients' => [self::row()]]], static fn(ProviderInterface $p) => $p->configsOf('amir_1')],
        ];
    }

    /** Bytes and seconds as they are, at the smallest and the largest a plan has; a term from the first traffic in whole days. */
    public function testAQuotaAndATermGoAndComeBackUnchangedAtTheirEdges(): void
    {
        foreach ([1, (int) (1.5 * self::GIB), 1_000_000 * self::GIB] as $bytes) {
            foreach ([1 => 1, 86400 => 1, 3650 * 86400 => 3650] as $seconds => $days) {
                $provider = $this->provider(['subscription_url' => self::SUB]);
                $row = self::row(['name' => SuiPanel::NEW, 'volume' => $bytes, 'up' => 0, 'down' => 0, 'resetDays' => $days]);
                $this->panel->ok(self::INBOUNDS, ['clients' => [self::slim($row)]], ['clients' => [$row]]);

                $client = $provider->createClient(['1'], new ClientSpec('amir_1', $bytes, Expiry::afterFirstUse($seconds)));

                self::assertSame([$bytes, $days], [self::sent(1)['volume'], self::sent(1)['resetDays']]);
                self::assertSame([$bytes, $days * 86400], [$client->totalBytes, $client->expiry->pendingSeconds()], 'never shorter than paid');
            }
        }
    }

    /**
     * Sets renewed for the S-UI name `$name`: the 15, each with that name and new secrets, everything else as it was.
     *
     * @param array<string, array<string, string|int>> $old
     */
    private static function assertRenewed(array $old, mixed $renewed, string $name): void
    {
        self::assertIsArray($renewed);
        self::assertEqualsCanonicalizing(['mixed', 'socks', 'http', 'shadowsocks', 'shadowsocks16', 'shadowtls', 'vmess', 'vless', 'anytls', 'trojan', 'naive', 'hysteria', 'tuic', 'hysteria2', 'snell'], array_keys($renewed));
        foreach ($old as $protocol => $set) {
            foreach ($set as $key => $value) {
                $now = $renewed[$protocol][$key];
                match ($key) {
                    'name', 'username' => self::assertSame($name, $now, "{$protocol} {$key}"),
                    'uuid', 'password', 'auth_str', 'userkey' => self::assertNotSame($value, $now, "{$protocol} {$key}: new"),
                    default => self::assertSame($value, $now, "{$protocol} {$key}: kept"),
                };
            }
        }
    }

    /** The 15 credential sets, as S-UI's own page makes them, each with the client's S-UI name. */
    private static function assertCredentials(mixed $config, string $name): void
    {
        self::assertIsArray($config);
        self::assertSame(['mixed', 'socks', 'http', 'shadowsocks', 'shadowsocks16', 'shadowtls', 'vmess', 'vless', 'anytls', 'trojan', 'naive', 'hysteria', 'tuic', 'hysteria2', 'snell'], array_keys($config));
        $password = $config['trojan']['password'];
        $uuid = $config['vless']['uuid'];
        $key32 = $config['shadowsocks']['password'];
        self::assertMatchesRegularExpression('/^[0-9A-Za-z]{10}\z/', $password);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $uuid, 'a version 4 UUID');
        self::assertSame(32, strlen((string) base64_decode($key32, true)));
        self::assertSame(16, strlen((string) base64_decode($config['shadowsocks16']['password'], true)));
        self::assertMatchesRegularExpression('/^[0-9A-Za-z]{32}\z/', $config['snell']['userkey']);
        foreach (['mixed', 'socks', 'http', 'naive'] as $protocol) {
            self::assertSame(['username' => $name, 'password' => $password], $config[$protocol], $protocol);
        }
        foreach (['anytls', 'trojan', 'hysteria2'] as $protocol) {
            self::assertSame(['name' => $name, 'password' => $password], $config[$protocol], $protocol);
        }
        self::assertSame(['name' => $name, 'password' => $key32], $config['shadowtls']);
        self::assertSame(['name' => $name, 'uuid' => $uuid, 'alterId' => 0], $config['vmess']);
        self::assertSame(['name' => $name, 'uuid' => $uuid, 'flow' => 'xtls-rprx-vision'], $config['vless']);
        self::assertSame(['name' => $name, 'auth_str' => $password], $config['hysteria']);
        self::assertSame(['name' => $name, 'uuid' => $uuid, 'password' => $password], $config['tuic']);
    }

    /** @param array<string, mixed> $meta */
    private function provider(array $meta = []): ProviderInterface
    {
        $this->app(); // registers the encrypter the Server casts need

        $this->panel = new FakePanel();
        $this->sui = new SuiPanel($this->panel);
        $this->logged = [];
        $server = new Server(['name' => 'SU', 'driver' => 's-ui', 'base_url' => 'https://s.example:2095/app', 'api_token' => self::TOKEN, 'meta' => $meta]);

        return (new SuiDriver())->connect($server, new PanelHttp($this->sui->client(), $this->logger()));
    }

    /** A logger that keeps each line in `logged`. */
    private function logger(): LoggerInterface
    {
        return new class (function (string $line): void {
            $this->logged[] = $line;
        }) extends AbstractLogger {
            /** @param \Closure(string): void $keep */
            public function __construct(private readonly \Closure $keep) {}

            /** @param array<mixed> $context */
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                ($this->keep)($message . ' ' . json_encode($context));
            }
        };
    }

    /**
     * The client row the n-th request saved (its `data`, decoded).
     *
     * @return array<string, mixed>
     */
    private function sent(int $index): array
    {
        $data = json_decode((string) $this->panel->params($index)['data'], true);

        return is_array($data) ? $data : self::fail("Request #{$index} saved no row.");
    }

    /**
     * A client as S-UI reads one by id: every column, its config and links; its term waiting 30 days.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function row(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'enable' => true,
            'name' => 'amir_1',
            'config' => self::credentials(),
            'inbounds' => [1, 3],
            'links' => [
                ['remark' => 'vless-443', 'type' => 'local', 'uri' => 'vless://' . self::UUID . '@s.example:443?security=reality#vless-443'],
                ['remark' => 'cdn', 'type' => 'external', 'uri' => 'vless://' . self::UUID . '@cdn.example.com:443?security=tls#cdn'],
            ],
            'volume' => 30 * self::GIB,
            'expiry' => 0,
            'down' => self::GIB,
            'up' => 1024 ** 2,
            'desc' => '42 | amir',
            'group' => 'vip',
            'remark' => 'DE',
            'createdAt' => 1764000000,
            'onlineAt' => 1764500000,
            'delayStart' => true,
            'autoReset' => false,
            'resetDays' => 30,
            'nextReset' => 0,
            'totalUp' => 5 * self::GIB,
            'totalDown' => 9 * self::GIB,
        ];
    }

    /**
     * A client as S-UI's list has it: no config or links, and its term's columns as zeros.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function slim(array $overrides = []): array
    {
        $row = $overrides + self::row();

        return array_intersect_key($row, array_flip(['id', 'enable', 'name', 'desc', 'group', 'remark', 'inbounds', 'up', 'down', 'volume', 'expiry', 'createdAt', 'onlineAt']))
            + ['delayStart' => false, 'autoReset' => false, 'resetDays' => 0, 'nextReset' => 0, 'totalUp' => 0, 'totalDown' => 0];
    }

    /** @return array<string, array<string, string|int>> */
    private static function credentials(): array
    {
        $login = ['username' => 'amir_1', 'password' => self::PASSWORD];

        return [
            'anytls' => ['name' => 'amir_1', 'password' => self::PASSWORD],
            'http' => $login,
            'hysteria' => ['auth_str' => self::PASSWORD, 'name' => 'amir_1'],
            'hysteria2' => ['name' => 'amir_1', 'password' => self::PASSWORD],
            'mixed' => $login,
            'naive' => $login,
            'shadowsocks' => ['name' => 'amir_1', 'password' => self::KEY32],
            'shadowsocks16' => ['name' => 'amir_1', 'password' => self::KEY16],
            'shadowtls' => ['name' => 'amir_1', 'password' => self::KEY32],
            'snell' => ['name' => 'amir_1', 'userkey' => 'aB3dE5gH7jK9mN1pQ3sT5vX7zA9cE1gI'],
            'socks' => $login,
            'trojan' => ['name' => 'amir_1', 'password' => self::PASSWORD],
            'tuic' => ['name' => 'amir_1', 'password' => self::PASSWORD, 'uuid' => self::UUID],
            'vless' => ['flow' => 'xtls-rprx-vision', 'name' => 'amir_1', 'uuid' => self::UUID],
            'vmess' => ['alterId' => 0, 'name' => 'amir_1', 'uuid' => self::UUID],
        ];
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in {$text}.");
    }
}
