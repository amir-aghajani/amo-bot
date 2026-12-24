<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Zagros;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Zagros\ZagrosApiException;
use App\Modules\Providers\Drivers\Zagros\ZagrosClient;
use App\Modules\Providers\Drivers\Zagros\ZagrosDriver;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * The generic ProviderInterface on Zagros: users as clients; the inbounds of every core as inbounds — a user made with
 * a proxy of each protocol of its Xray inbounds, and a grant for each inbound of another core —; a term from the first
 * connection started as it is written, since Zagros gives a user on hold nothing to connect with; the limit its server
 * chose as its plan's devices; and the signed link made absolute. Every case signs in first (Zagros's API has no keys);
 * the calls below are the ones after it. The clock stands at NOW.
 */
final class ZagrosProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const MONTH = 30 * 86400;

    private const NOW = '2026-12-24 12:00:00 UTC';

    /** NOW, in unix seconds. */
    private const STARTED = 1798113600;

    /** A month from NOW: where a term of a month from the first connection ends, written then. */
    private const ENDS = self::STARTED + self::MONTH;

    /** A user's proxies with every protocol on: each one's secret, a vless flow and a Shadowsocks method beside them. */
    private const PROXIES = [
        'vless' => ['id' => 'b1c0e3f4-1234-4abc-8def-0123456789ab', 'flow' => 'xtls-rprx-vision'],
        'vmess' => ['id' => 'c2d1f4a5-1234-4abc-8def-0123456789ab'],
        'trojan' => ['password' => 'Tr0jan-Pass-1', 'flow' => ''],
        'shadowsocks' => ['password' => 'Sh4dow-Pass', 'method' => 'chacha20-ietf-poly1305'],
    ];

    private const CATALOG = '/api/zagros/access-catalog';

    private FakePanel $panel;

    /** What the provider logged. */
    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
    }

    public function testANewClientOnXrayInboundsIsAnActiveUserWithAProxyOfEachProtocolAndNoOtherGrant(): void
    {
        $provider = $this->provider([self::json(200, self::catalog()), self::json(200, self::user(['expire' => self::ENDS]))]);

        $client = $provider->createClient(['xray:VLESS TCP REALITY', 'xray:VMess WS', 'xray:VLESS TCP REALITY'], new ClientSpec(
            name: 'amir_1',
            totalBytes: 30 * 1024 ** 3,
            expiry: Expiry::afterFirstUse(self::MONTH),
            ipLimit: 2,
            telegramId: 42,
            comment: '42 | amir',
        ));

        self::assertSame(['GET ' . self::CATALOG, 'POST /api/user'], $this->sent());
        self::assertSame(
            '{"username":"amir_1","proxies":{"vless":{},"vmess":{}},"inbounds":{"vless":["VLESS TCP REALITY"],"vmess":["VMess WS"]},"core_access":{},"data_limit":32212254720,"data_limit_reset_strategy":"no_reset","ip_limit":2,"device_limit":0,"auto_delete_in_days":-1,"status":"active","expire":1800705600,"note":"42 | amir"}',
            (string) $this->call(1)->getBody(),
            'settings left for the panel to mint, each protocol an object; no grant on another core, said so — left out, the panel would add its default ones; never deleted by the panel\'s own clean-up; and a term from the first connection started now, a month away: on hold, Zagros gives a user nothing to connect with',
        );

        self::assertSame('amir_1', $client->name);
        self::assertTrue($client->enabled);
        self::assertSame(30 * 1024 ** 3, $client->totalBytes);
        self::assertSame([self::ENDS, null], [$client->expiry->deadline()?->getTimestamp(), $client->expiry->pendingSeconds()], 'the deadline the shop mirrors');
        self::assertSame('https://zg.example:8000/sub/dGVzdC10b2tlbi1zaWduZWQx', $client->subscriptionUrl, 'a path is resolved against the panel');
        self::assertNull($client->online);
        self::assertSame(2, $client->ipLimit);
    }

    /** Each inbound of another core is a grant on it, core by core; the term is the same whatever the cores. */
    public function testANewClientWithAnInboundOfAnotherCoreIsGrantedIt(): void
    {
        $made = self::user(['expire' => self::ENDS, 'core_access' => ['sing-box' => ['hy2-main', 'tuic-main'], 'wireguard' => ['wireguard']]]);
        $provider = $this->provider([
            self::json(200, self::catalog()), self::json(200, $made),
            self::json(200, self::catalog()), self::json(200, ['proxies' => [], 'inbounds' => [], 'links' => []] + $made),
            self::json(200, self::catalog()), self::json(200, $made),
        ]);
        $spec = new ClientSpec('amir_1', 10, Expiry::afterFirstUse(self::MONTH));

        $mixed = $provider->createClient(['sing-box:tuic-main', 'xray:VLESS TCP REALITY', 'wireguard:wireguard', 'sing-box:hy2-main', 'sing-box:hy2-main'], $spec);
        $provider->createClient(['wireguard:wireguard'], $spec);
        $provider->createClient(['xray:Shadowsocks TCP', 'xray:VLESS TCP REALITY'], $spec);

        self::assertSame(['GET ' . self::CATALOG, 'POST /api/user', 'GET ' . self::CATALOG, 'POST /api/user', 'GET ' . self::CATALOG, 'POST /api/user'], $this->sent());
        $body = $this->body(1);
        self::assertSame(['vless' => []], $body['proxies']);
        self::assertSame(['vless' => ['VLESS TCP REALITY']], $body['inbounds']);
        self::assertSame(['sing-box' => ['tuic-main', 'hy2-main'], 'wireguard' => ['wireguard']], $body['core_access'], 'each core\'s tags, once each, as the plan lists them');
        self::assertSame(['active', self::ENDS], [$body['status'], $body['expire']]);
        self::assertArrayNotHasKey('on_hold_expire_duration', $body);
        self::assertSame([self::ENDS, null], [$mixed->expiry->deadline()?->getTimestamp(), $mixed->expiry->pendingSeconds()]);

        self::assertStringContainsString('"proxies":{},"inbounds":{},"core_access":{"wireguard":["wireguard"]}', (string) $this->call(3)->getBody(), 'a user of no Xray inbound: each map an object all the same');
        self::assertSame(['active', self::ENDS], [$this->body(3)['status'], $this->body(3)['expire']]);

        self::assertStringContainsString('"proxies":{"shadowsocks":{},"vless":{}},"inbounds":{"shadowsocks":["Shadowsocks TCP"],"vless":["VLESS TCP REALITY"]},"core_access":{}', (string) $this->call(5)->getBody(), 'a Shadowsocks proxy as any other: its password and method the panel\'s to mint');
    }

    public function testAnInboundThePanelNoLongerHasIsRefusedBeforeAnythingIsMade(): void
    {
        foreach ([
            'an Xray inbound gone' => [['xray:VLESS TCP REALITY', 'xray:Old WS'], "Inbound Old WS doesn't exist"],
            'another core\'s inbound gone' => [['sing-box:old-hy2'], "core 'sing-box' has no inbound 'old-hy2'"],
            'a core the panel no longer runs' => [['openvpn:ovpn-1194-udp'], "core 'openvpn' has no inbound 'ovpn-1194-udp'"],
            'a key of no core' => [['VLESS TCP REALITY'], "Inbound VLESS TCP REALITY doesn't exist"],
            'an Xray inbound no user speaks' => [['xray:API'], "Inbound API doesn't exist"],
        ] as $case => [$keys, $said]) {
            $provider = $this->provider([self::json(200, self::catalog())]);

            $failure = self::failure(static fn() => $provider->createClient($keys, new ClientSpec('amir_1')), $case);

            self::assertInstanceOf(ZagrosApiException::class, $failure, $case);
            self::assertSame($said, $failure->panelMessage, "{$case}: in Zagros's own words");
            self::assertStringContainsString('اینباندهای این سرور را دوباره بخوانید', $failure->hint, $case);
            self::assertFalse($failure->mayHaveBeenDone(), $case);
            self::assertSame(['GET ' . self::CATALOG], $this->sent(), "{$case}: nothing was sent to make");
        }
    }

    public function testADeadlineIsAnExpireInUnixSecondsNoTermIsExpireZeroAndNoDevicesIsNoIpLimit(): void
    {
        $deadline = new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC'));
        $provider = $this->provider([
            self::json(200, self::catalog()),
            self::json(200, self::user(['status' => 'active', 'expire' => $deadline->getTimestamp(), 'on_hold_expire_duration' => null])),
            self::json(200, self::catalog()),
            self::json(200, self::user(['username' => 'amir_2', 'status' => 'active', 'on_hold_expire_duration' => null, 'ip_limit' => null])),
        ]);

        $fixed = $provider->createClient(['xray:VLESS TCP REALITY', 'wireguard:wireguard'], new ClientSpec('amir_1', expiry: Expiry::at($deadline), ipLimit: 3));
        $never = $provider->createClient(['xray:VLESS TCP REALITY'], new ClientSpec('amir_2'));

        self::assertSame(['ip_limit' => 3, 'status' => 'active', 'expire' => $deadline->getTimestamp()], array_intersect_key($this->body(1), ['status' => 1, 'expire' => 1, 'ip_limit' => 1]), 'a deadline is the same whatever the cores');
        self::assertArrayNotHasKey('on_hold_expire_duration', $this->body(1));
        self::assertEquals($deadline, $fixed->expiry->deadline());
        self::assertSame([0, 0], [$this->body(3)['expire'], $this->body(3)['ip_limit']], 'none of either');
        self::assertArrayNotHasKey('note', $this->body(3), 'nothing to say leaves the note alone');
        self::assertSame([null, null], [$never->expiry->deadline(), $never->expiry->pendingSeconds()]);
        self::assertSame(0, $never->ipLimit, 'the panel keeps the limit, and null there is none');
        self::assertSame([-1, -1], [$this->body(1)['auto_delete_in_days'], $this->body(3)['auto_delete_in_days']], 'never removed by the panel\'s own clean-up of ended users: the shop removes them itself');
        foreach ([1, 3] as $write) {
            self::assertSame(0, $this->body($write)['device_limit'], 'the limit a server without a choice does not use is written as none');
        }
    }

    public function testANoteIsCutToWhatZagrosKeeps(): void
    {
        $provider = $this->provider([self::json(200, self::catalog()), self::json(200, self::user())]);

        $provider->createClient(['xray:VLESS TCP REALITY'], new ClientSpec('amir_1', comment: str_repeat('ی', 600)));

        self::assertSame(500, mb_strlen($this->body(1)['note']));
    }

    public function testAClientWantedSwitchedOffIsSwitchedOffAsItIsMade(): void
    {
        $made = self::user(['expire' => self::ENDS, 'core_access' => ['wireguard' => ['wireguard']]]);
        $provider = $this->provider([self::json(200, self::catalog()), self::json(200, $made), self::json(200, ['status' => 'disabled'] + $made)]);

        $client = $provider->createClient(['xray:VLESS TCP REALITY', 'wireguard:wireguard'], new ClientSpec('amir_1', 10, Expiry::afterFirstUse(self::MONTH), enabled: false));

        self::assertSame(['GET ' . self::CATALOG, 'POST /api/user', 'PUT /api/user/amir_1'], $this->sent(), 'Zagros makes a user active or on hold only');
        self::assertSame(['active', self::ENDS], [$this->body(1)['status'], $this->body(1)['expire']]);
        self::assertSame(['status' => 'disabled'], $this->body(2), 'its term and its grants left on it');
        self::assertFalse($client->enabled);
        self::assertSame(self::ENDS, $client->expiry->deadline()?->getTimestamp());
    }

    public function testAUserThePanelWillNotSwitchOffIsTakenBackOrElseFailsAsMade(): void
    {
        $provider = $this->provider([self::json(200, self::catalog()), self::json(200, self::user()), self::plainError(), self::json(200, ['detail' => 'User successfully deleted'])]);
        $taken = self::failure(static fn() => $provider->createClient(['xray:VLESS TCP REALITY'], new ClientSpec('amir_1', enabled: false)));
        self::assertSame(['GET ' . self::CATALOG, 'POST /api/user', 'PUT /api/user/amir_1', 'DELETE /api/user/amir_1'], $this->sent());
        self::assertFalse($taken->mayHaveBeenDone(), 'taken back: nothing was made');

        $provider = $this->provider([self::json(200, self::catalog()), self::json(200, self::user()), self::json(422, ['detail' => ['status' => 'bad']]), self::json(422, ['detail' => ['username' => 'bad']])]);
        $left = self::failure(static fn() => $provider->createClient(['xray:VLESS TCP REALITY'], new ClientSpec('amir_1', enabled: false)));
        self::assertTrue($left->mayHaveBeenDone(), 'still there, switched on: whoever asked looks at it');
    }

    /**
     * A user made switched on, whose switch-off meets the token refused and a sign-in that times out: that sent nothing —
     * yet the user is there, unless the panel takes it back.
     */
    public function testASignInThatFailsAfterTheClientWasMadeLeavesItMaybeMade(): void
    {
        $made = [self::json(200, self::catalog()), self::json(200, self::user(['status' => 'active'])), new Response(401), PanelFailures::curl(PanelFailures::TIMEOUT)];

        $provider = $this->provider([...$made, PanelFailures::curl(PanelFailures::TIMEOUT)]);
        $left = self::failure(static fn() => $provider->createClient(['xray:VLESS TCP REALITY'], new ClientSpec('amir_1', enabled: false)));
        self::assertTrue($left->mayHaveBeenDone(), 'not taken back, so there');

        $provider = $this->provider([...$made, self::json(200, ['access_token' => 'jwt-2']), new Response(204)]);
        $taken = self::failure(static fn() => $provider->createClient(['xray:VLESS TCP REALITY'], new ClientSpec('amir_1', enabled: false)));
        self::assertFalse($taken->mayHaveBeenDone(), 'taken back, so gone');
        self::assertSame('DELETE /api/user/amir_1', $this->panel->calls()[count($this->panel->calls()) - 1]);
    }

    public function testCreateClientWithoutAnInboundIsACallerMistake(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->provider([])->createClient([], new ClientSpec('amir_1'));
    }

    public function testAnUpdateReadsTheUserThenReplacesTheLimitsAndTermInOnePut(): void
    {
        $longer = self::STARTED + 2 * self::MONTH;
        $provider = $this->provider([
            self::json(200, self::user(['expire' => self::ENDS, 'core_access' => ['wireguard' => ['wireguard']]])),
            self::json(200, self::user(['data_limit' => 60 * 1024 ** 3, 'ip_limit' => 3, 'expire' => $longer])),
            self::json(200, self::waiting()),
            self::json(200, self::user(['data_limit' => null, 'ip_limit' => null, 'on_hold_expire_duration' => -1])),
        ]);

        $client = $provider->updateClient(new ClientSpec('amir_1', 60 * 1024 ** 3, Expiry::afterFirstUse(2 * self::MONTH), ipLimit: 3, comment: '42 | amir'));
        $unlimited = $provider->updateClient(new ClientSpec('amir_1'));

        self::assertSame(['GET /api/user/amir_1', 'PUT /api/user/amir_1', 'GET /api/user/amir_1', 'PUT /api/user/amir_1'], $this->sent());
        self::assertSame(
            ['data_limit' => 60 * 1024 ** 3, 'data_limit_reset_strategy' => 'no_reset', 'ip_limit' => 3, 'device_limit' => 0, 'status' => 'active', 'expire' => $longer, 'note' => '42 | amir'],
            $this->body(1),
            'a term from the first connection started now; the proxies, inbounds and grants of a user active already left alone: left out, the panel keeps them',
        );
        self::assertSame([60 * 1024 ** 3, 3, $longer], [$client->totalBytes, $client->ipLimit, $client->expiry->deadline()?->getTimestamp()]);
        // Unlimited, endless and for any number of devices: 0 for each, the month the panel left it waiting with
        // overwritten; no comment leaves the note alone.
        self::assertSame(['data_limit' => 0, 'data_limit_reset_strategy' => 'no_reset', 'ip_limit' => 0, 'device_limit' => 0, 'status' => 'active', 'expire' => 0, 'on_hold_expire_duration' => -1], $this->body(3));
        self::assertSame(0, $unlimited->ipLimit);
        self::assertSame([null, null], [$unlimited->expiry->deadline(), $unlimited->expiry->pendingSeconds()]);
    }

    /**
     * Each choice, and a server saved without one: every create and update writes both limits, the one not chosen 0, and
     * reads the devices back from the chosen one.
     *
     * @param array<string, mixed> $meta
     */
    #[DataProvider('choices')]
    public function testEachCreateAndUpdateWritesBothLimitsAsTheServerChose(array $meta, int $addresses, int $enrolled): void
    {
        $limits = ['ip_limit' => $addresses, 'device_limit' => $enrolled];
        $kept = self::user(['expire' => self::ENDS, 'ip_limit' => $addresses ?: null, 'device_limit' => $enrolled ?: null]);
        $none = self::user(['ip_limit' => null]);
        $provider = $this->provider([
            self::json(200, self::catalog()), self::json(200, $kept),
            // As the server's other choice had left it: both limits set, neither the plan's.
            self::json(200, self::user(['ip_limit' => 7, 'device_limit' => 8])), self::json(200, $kept),
            self::json(200, $kept), self::json(200, $none),
        ], $meta);
        $spec = new ClientSpec('amir_1', 10, Expiry::at(new \DateTimeImmutable('@' . self::ENDS)), ipLimit: 3);

        $made = $provider->createClient(['xray:VLESS TCP REALITY'], $spec);
        $changed = $provider->updateClient($spec);
        $unlimited = $provider->updateClient(new ClientSpec('amir_1'));

        self::assertSame(
            '{"username":"amir_1","proxies":{"vless":{}},"inbounds":{"vless":["VLESS TCP REALITY"]},"core_access":{},"data_limit":10,"data_limit_reset_strategy":"no_reset","ip_limit":' . $addresses . ',"device_limit":' . $enrolled . ',"auto_delete_in_days":-1,"status":"active","expire":' . self::ENDS . '}',
            (string) $this->call(1)->getBody(),
        );
        self::assertSame(['data_limit' => 10, 'data_limit_reset_strategy' => 'no_reset'] + $limits + ['status' => 'active', 'expire' => self::ENDS], $this->body(3), 'no stale limit is left');
        self::assertSame(['data_limit' => 0, 'data_limit_reset_strategy' => 'no_reset', 'ip_limit' => 0, 'device_limit' => 0, 'status' => 'active', 'expire' => 0], $this->body(5));
        self::assertSame([3, 3, 0], [$made->ipLimit, $changed->ipLimit, $unlimited->ipLimit]);
    }

    /** @return iterable<string, array{array<string, mixed>, int, int}> The server's meta, then the `ip_limit` and `device_limit` of a plan of 3 devices. */
    public static function choices(): iterable
    {
        yield 'saved before the choice existed' => [[], 3, 0];
        yield 'a choice the shop does not know' => [['limit_devices_by' => 'mac'], 3, 0];
        yield 'the IP limit' => [['limit_devices_by' => 'ip'], 3, 0];
        yield 'the device limit' => [['limit_devices_by' => 'hwid'], 0, 3];
        yield 'both' => [['limit_devices_by' => 'both'], 3, 3];
    }

    /**
     * The devices a user is held to are read from the chosen limit, else from the other: one that is there is never
     * hidden, or a claimed or imported user — or every service after the owner changes the choice — would lose its
     * devices. Null, "the panel does not say", only for an answer that names neither.
     */
    public function testTheDevicesAreReadFromTheChosenLimitElseFromTheOther(): void
    {
        foreach ([
            // [the choice, ip_limit, device_limit, the devices read]; '-' is an answer without the field.
            ['ip', 2, null, 2], ['ip', 5, 2, 5], ['ip', null, null, 0], ['ip', '-', 5, 5], ['ip', 2, '-', 2], ['ip', 0, '-', 0], ['ip', null, 5, 5], ['ip', '-', '-', null],
            ['hwid', null, 2, 2], ['hwid', 2, 5, 5], ['hwid', null, null, 0], ['hwid', 5, '-', 5], ['hwid', '-', 2, 2], ['hwid', '-', 0, 0], ['hwid', 5, null, 5], ['hwid', '-', '-', null],
            ['both', 2, 2, 2], ['both', null, 0, 0], ['both', 2, 3, 2], ['both', 3, 2, 2], ['both', 2, null, 2], ['both', '-', 2, 2], ['both', 0, '-', 0], ['both', '-', '-', null],
        ] as [$choice, $addresses, $enrolled, $devices]) {
            $user = array_filter(['ip_limit' => $addresses, 'device_limit' => $enrolled] + self::user(), static fn(mixed $value): bool => $value !== '-');

            self::assertSame($devices, $this->provider([self::json(200, $user)], ['limit_devices_by' => $choice])->findClient('amir_1')?->ipLimit, "{$choice}: " . json_encode([$addresses, $enrolled]));
        }
    }

    public function testASwitchBackOnAndAResetWriteNoLimitWhateverTheChoice(): void
    {
        $limited = ['core_access' => ['wireguard' => ['wireguard']], 'status' => 'limited'];
        $provider = $this->provider([
            self::json(200, self::user(['status' => 'disabled'])), self::json(200, self::user()),
            self::json(200, self::user($limited)), self::json(200, self::catalog()), self::json(200, self::user()), self::json(200, self::user()),
        ], ['limit_devices_by' => 'both']);

        $provider->setClientEnabled('amir_1', true);
        $provider->resetClientTraffic('amir_1');

        self::assertSame(['status' => 'active'], $this->body(1));
        self::assertSame(['core_access' => ['wireguard' => ['wireguard']]], $this->body(5));
    }

    /**
     * Zagros switches a user's accounts on the other cores back on without their settings when a write that names no
     * grants makes the user active again — which leaves a sing-box account that fails the core's every later change, and
     * a WireGuard one with new keys. So such a write sends back the grants the user was read with; any other leaves them
     * out, for the panel to keep.
     */
    public function testAnUpdateThatMakesAUserActiveAgainSendsBackItsGrantsOnTheOtherCores(): void
    {
        $grants = ['sing-box' => ['hy2-main', 'tuic-main'], 'wireguard' => ['wireguard']];
        $spec = static fn(bool $enabled): ClientSpec => new ClientSpec('amir_1', 10, Expiry::at(new \DateTimeImmutable('@1893456000')), enabled: $enabled);
        foreach ([
            'out of traffic' => ['limited', $grants, true, $grants],
            'ended' => ['expired', $grants, true, $grants],
            'switched off' => ['disabled', $grants, true, $grants],
            'waiting, as the panel made it' => ['on_hold', $grants, true, $grants],
            'a core of no inbound is no grant' => ['expired', ['sing-box' => [], 'wireguard' => ['wireguard']], true, ['wireguard' => ['wireguard']]],
            'active already: nothing is switched on' => ['active', $grants, true, null],
            'kept switched off: nothing is switched on' => ['expired', $grants, false, null],
            'on Xray alone' => ['expired', null, true, null],
            'grants of no inbound' => ['expired', ['sing-box' => []], true, null],
        ] as $case => [$status, $has, $enabled, $sent]) {
            $before = self::user(['status' => $status, 'expire' => 1893456000, 'core_access' => $has]);
            $provider = $this->provider([self::json(200, $before), ...($sent !== null ? [self::json(200, self::catalog())] : []), self::json(200, $before)]);

            $provider->updateClient($spec($enabled));

            self::assertSame(['GET /api/user/amir_1', ...($sent !== null ? ['GET ' . self::CATALOG] : []), 'PUT /api/user/amir_1'], $this->sent(), "{$case}: the cores are asked about only where grants go back");
            $body = $this->body($sent !== null ? 2 : 1);
            self::assertSame($sent, $body['core_access'] ?? null, $case);
            self::assertSame([], array_intersect_key($body, ['proxies' => 1, 'inbounds' => 1]), "{$case}: its Xray inbounds are never sent with a change");
        }

        // Grants the panel could not read are not sent back as none: that would take every account away.
        $unread = self::user(['status' => 'expired', 'expire' => 1893456000, 'core_access' => null, 'core_access_error' => true]);
        $provider = $this->provider([self::json(200, $unread), self::json(200, $unread)]);
        $provider->updateClient($spec(true));
        self::assertArrayNotHasKey('core_access', $this->body(1));
    }

    /**
     * A core switched off keeps its accounts, so the panel still lists it among a user's grants — and refuses them back
     * once it wrote the user active, before it told Xray. The panel's catalog does not list it: its grants go last, so the
     * accounts on the other cores are written whole first, and the change goes once more without the map. Where the answer
     * is lost — an error page, an answer that is none, no answer at all —, the same map goes again first: the change may
     * never have arrived. A refusal of the panel's, or no connection, wrote nothing: it fails as any other.
     */
    public function testACoreThatIsOffTakesTheGrantsLastAndTheChangeGoesOnceMoreWithoutThem(): void
    {
        [$listed, $user] = self::coreOff();
        $spec = new ClientSpec('amir_1', 10, Expiry::at(new \DateTimeImmutable('@1893456000')));
        $off = self::json(502, ['detail' => "core 'sing-box' is not available (not installed/enabled)"]);
        // What each PUT is answered with before the one that is taken; whether the change is made in the end.
        $answers = ['the core\'s refusal' => [[$off], true]];
        foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
            $lost = $mayHave || $case === 'another site\'s page';
            $answers[$case] = [[$failure], false];
            if ($lost) {
                $answers["{$case}, then the core's refusal"] = [[$failure, $off], true];
                $answers["{$case}, twice"] = [[$failure, $failure], true];
                unset($answers[$case]);
            }
        }
        $limiter = self::json(503, ['detail' => 'bandwidth limiter could not apply user state: tc failed']);
        $answers['lost, then the speed limiter'] = [[PanelFailures::curl(PanelFailures::TIMEOUT), $limiter], true];
        foreach ([
            'an update' => ['expired', static fn(ProviderInterface $p) => $p->updateClient($spec)],
            'a switch back on' => ['disabled', static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true)],
        ] as $change => [$status, $call]) {
            foreach ($answers as $case => [$failures, $again]) {
                $provider = $this->provider([self::json(200, ['status' => $status] + $user), self::json(200, $listed), ...$failures, self::json(200, ['status' => 'active'] + $user)]);

                $thrown = null;
                try {
                    $call($provider);
                } catch (ProviderException $thrown) {
                    self::assertFalse($thrown->mayHaveBeenDone(), "{$change}, {$case}: nothing was written");
                }

                self::assertSame($again, $thrown === null, "{$change}, {$case}");
                $puts = count($failures) + ($again ? 1 : 0);
                self::assertSame(['GET /api/user/amir_1', 'GET ' . self::CATALOG, ...array_fill(0, $puts, 'PUT /api/user/amir_1')], $this->sent(), "{$change}, {$case}");
                $first = $this->body(2);
                self::assertSame(['wireguard' => ['wireguard'], 'sing-box' => ['hy2-main']], $first['core_access'], "{$change}: every core, the one that is off last");
                if (count($failures) === 2) {
                    self::assertSame($first, $this->body(3), "{$change}, {$case}: the same again, its grants too");
                }
                if ($again) {
                    unset($first['core_access']);
                    self::assertSame($first, $this->body(1 + $puts), "{$change}, {$case}: at last the same but for the grants");
                }
                self::assertCount($again ? 1 : 0, $this->warned(), "{$change}, {$case}");
                if (end($failures) === $off) {
                    self::assertSame([['host' => 'zg.example', 'name' => 'amir_1', 'core' => 'sing-box', 'why' => 'off or without inbounds']], $this->warned(), "{$change}, {$case}");
                }
            }

            // Lost, and taken the second time: there is nothing to send without the grants.
            $provider = $this->provider([self::json(200, ['status' => $status] + $user), self::json(200, $listed), PanelFailures::curl(PanelFailures::TIMEOUT), self::json(200, ['status' => 'active'] + $user)]);
            $call($provider);
            self::assertCount(4, $this->sent(), $change);
            self::assertSame($this->body(2), $this->body(3), $change);

            // Lost each time: three PUTs, no more, and a failure after the write.
            $provider = $this->provider([self::json(200, ['status' => $status] + $user), self::json(200, $listed), ...array_fill(0, 3, PanelFailures::curl(PanelFailures::TIMEOUT))]);
            self::assertTrue(self::failure(static fn() => $call($provider), $change)->mayHaveBeenDone(), $change);
            self::assertCount(5, $this->sent(), $change);

            // An enabled core without inbounds is not listed either, and refuses nothing.
            $provider = $this->provider([self::json(200, ['status' => $status] + $user), self::json(200, $listed), self::json(200, ['status' => 'active'] + $user)]);
            $call($provider);
            self::assertCount(3, $this->sent(), "{$change}: taken at once");
            self::assertSame([], $this->warned(), $change);
        }
    }

    /**
     * After a reset the refusal of the core that is off is the end of it: the other cores' accounts are written by then,
     * and the reset itself told Xray. Another failure is tried once more, and then only logged: the reset is done.
     */
    public function testAResetWithACoreThatIsOffWritesTheOtherCoresAccountsAndIsDone(): void
    {
        [, $user] = self::coreOff();
        $catalog = self::catalog();
        // Listed and marked off, which reads the same as left out.
        $listed = ['groups' => array_map(static fn(array $group): array => ['enabled' => $group['core_id'] !== 'sing-box'] + $group, $catalog['groups'])] + $catalog;
        $off = self::json(502, ['detail' => "core 'sing-box' is not available (not installed/enabled)"]);
        $answers = [self::json(200, ['status' => 'limited'] + $user), self::json(200, $listed), self::json(200, ['status' => 'active'] + $user)];
        foreach (['refused by the core that is off' => [$off], 'cut off, then refused so' => [PanelFailures::curl(PanelFailures::TIMEOUT), $off], 'failed twice' => [self::json(500, []), self::json(500, [])]] as $case => $failures) {
            $provider = $this->provider([...$answers, ...$failures]);

            $provider->resetClientTraffic('amir_1');

            self::assertSame(['GET /api/user/amir_1', 'GET ' . self::CATALOG, 'POST /api/user/amir_1/reset', ...array_fill(0, count($failures), 'PUT /api/user/amir_1')], $this->sent(), $case);
            self::assertSame(['core_access' => ['wireguard' => ['wireguard'], 'sing-box' => ['hy2-main']]], $this->body(3), $case);
            self::assertCount(1, $this->warned(), $case);
        }
    }

    /**
     * The catalog of a panel whose sing-box is off, left out of it as Zagros does, and a user with an account there and
     * one on WireGuard, sing-box's first.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private static function coreOff(): array
    {
        $catalog = self::catalog();

        return [
            ['groups' => array_values(array_filter($catalog['groups'], static fn(array $group): bool => $group['core_id'] !== 'sing-box'))] + $catalog,
            self::user(['expire' => 1893456000, 'core_access' => ['sing-box' => ['hy2-main'], 'wireguard' => ['wireguard']]]),
        ];
    }

    /**
     * An admin limited to some inbounds is shown a core of none of them no more than one that is off: the catalog, which
     * says it is limited, then says nothing of that core, and the grants go — for the panel to refuse before it writes.
     */
    public function testACoreAnAdminsPermissionsHideIsNotTakenForOneThatIsOff(): void
    {
        $user = self::user(['status' => 'disabled', 'core_access' => ['wireguard' => ['wireguard']]]);
        $catalog = self::catalog();
        $restricted = ['groups' => [$catalog['groups'][0]], 'restricted' => true];
        $provider = $this->provider([self::json(200, $user), self::json(200, $restricted), self::json(422, ['detail' => 'Selected inbounds are not permitted for your account'])]);

        $failure = self::failure(static fn() => $provider->setClientEnabled('amir_1', true));

        self::assertSame(['wireguard' => ['wireguard']], $this->body(2)['core_access']);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertCount(3, $this->sent(), 'a refusal is no core failing: not sent again');
        self::assertSame([], $this->warned());

        // Nothing is expected of a core missing there: the grants go in the order read, and a lost answer is any write's.
        $user = self::user(['core_access' => ['sing-box' => ['hy2-main'], 'wireguard' => ['wireguard']]]);
        $restricted = ['groups' => array_values(array_filter($catalog['groups'], static fn(array $group): bool => $group['core_id'] !== 'sing-box')), 'restricted' => true];
        foreach ([
            'an update' => ['expired', static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'a switch back on' => ['disabled', static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true)],
        ] as $change => [$status, $call]) {
            foreach (PanelFailures::all() as $case => [$lost, $mayHave]) {
                $provider = $this->provider([self::json(200, ['status' => $status] + $user), self::json(200, $restricted), $lost]);

                self::assertSame($mayHave, self::failure(static fn() => $call($provider), $case)->mayHaveBeenDone(), "{$change}: {$case}");
                self::assertSame(['sing-box' => ['hy2-main'], 'wireguard' => ['wireguard']], $this->body(2)['core_access'], "{$change}: {$case}");
                self::assertCount(3, $this->sent(), "{$change}: {$case}: not sent again");
            }
        }
    }

    /**
     * A change that stopped at a core — switched off since the catalog was read, hidden from the admin and off, or
     * failing — or at the panel's speed limiter stopped once the user's row was written and before Xray was told: it goes
     * once more without the grants, which tells Xray. That one failing too is a failure after the write, whatever it
     * says, and the log says what to do: the shop will read the user back as changed.
     */
    public function testAChangeThatStoppedAtACoreIsSentOnceMoreWithoutTheGrants(): void
    {
        $grants = ['wireguard' => ['wireguard']];
        $user = self::user(['status' => 'disabled', 'expire' => 1893456000, 'core_access' => $grants]);
        $spec = new ClientSpec('amir_1', 10, Expiry::at(new \DateTimeImmutable('@1893456000')));
        foreach ([
            "core 'wireguard' is not available (not installed/enabled)" => [502, 'wireguard'],
            "core 'wireguard' failed to provision account: wg set failed" => [502, 'wireguard'],
            "core 'softether' failed to batch-provision accounts: vpncmd" => [502, 'softether'],
            "core 'sing-box' failed to delete account: gone" => [502, 'sing-box'],
            'Zagros platform runtime is not initialized; core access cannot be provisioned' => [503, '*'],
            'bandwidth limiter could not apply user state: tc failed' => [503, '*'],
        ] as $said => [$status, $core]) {
            foreach ([
                'an update' => static fn(ProviderInterface $p) => $p->updateClient($spec),
                'a switch back on' => static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true),
            ] as $change => $call) {
                $answers = [self::json(200, $user), self::json(200, self::catalog()), self::json($status, ['detail' => $said])];
                $provider = $this->provider([...$answers, self::json(200, ['status' => 'active'] + $user)]);

                $call($provider);

                self::assertSame(['GET /api/user/amir_1', 'GET ' . self::CATALOG, 'PUT /api/user/amir_1', 'PUT /api/user/amir_1'], $this->sent(), "{$change}: {$said}");
                $first = $this->body(2);
                self::assertSame($grants, $first['core_access']);
                unset($first['core_access']);
                self::assertSame($first, $this->body(3), "{$change}: the same but for the grants");
                self::assertSame([$core], array_column($this->warned(), 'core'));
                self::assertStringContainsString($said, (string) ($this->warned()[0]['why'] ?? ''));

                foreach (PanelFailures::all() as $case => [$failure]) {
                    $provider = $this->provider([...$answers, $failure]);

                    self::assertTrue(self::failure(static fn() => $call($provider), $case)->mayHaveBeenDone(), "{$change}: {$case}: the first write is there");
                    self::assertCount(4, $this->sent(), "{$change}: {$case}");
                    $last = $this->log->getRecords()[1] ?? self::fail("{$change}: {$case}: the second failure is logged too");
                    self::assertSame(['amir_1', 'Warning'], [$last->context['name'], $last->level->name]);
                    self::assertStringContainsString('switch the service off and on', $last->message);
                }
            }
        }
    }

    /** The speed limiter fails a change without grants at the same point: a user on Xray alone, or one switched off. */
    public function testAChangeWithoutGrantsThatStoppedBeforeXrayIsSentOnceMoreToo(): void
    {
        $stopped = self::json(503, ['detail' => 'bandwidth limiter could not apply user state: tc failed']);
        $provider = $this->provider([self::json(200, self::user()), $stopped, self::json(200, self::user(['status' => 'disabled']))]);

        $provider->setClientEnabled('amir_1', false);

        self::assertSame(['GET /api/user/amir_1', 'PUT /api/user/amir_1', 'PUT /api/user/amir_1'], $this->sent());
        self::assertSame([['status' => 'disabled'], ['status' => 'disabled']], [$this->body(1), $this->body(2)]);

        $provider = $this->provider([self::json(200, self::user()), $stopped, $stopped]);
        self::assertTrue(self::failure(static fn() => $provider->setClientEnabled('amir_1', false))->mayHaveBeenDone());
        self::assertCount(2, $this->warned());
    }

    /**
     * An admin whose own account ends may have its users' ends cut to that day, without a word: a user made or changed
     * with another end than was sent is not what its customer paid for.
     */
    public function testAUserThePanelGaveAnotherEndThanWasSentIsTakenBackOrFailsAfterTheWrite(): void
    {
        $cut = self::user(['expire' => self::ENDS - 86400]);
        $spec = new ClientSpec('amir_1', 10, Expiry::afterFirstUse(self::MONTH));

        $provider = $this->provider([self::json(200, self::catalog()), self::json(200, $cut), self::json(200, ['detail' => 'User successfully deleted'])]);
        $taken = self::failure(static fn() => $provider->createClient(['xray:VLESS TCP REALITY'], $spec));
        self::assertSame(['GET ' . self::CATALOG, 'POST /api/user', 'DELETE /api/user/amir_1'], $this->sent());
        self::assertInstanceOf(ZagrosApiException::class, $taken);
        self::assertFalse($taken->mayHaveBeenDone(), 'taken back: nothing was made');
        self::assertStringContainsString('همان لحظه حذف شد', $taken->hint);

        $provider = $this->provider([self::json(200, self::catalog()), self::json(200, $cut), self::plainError()]);
        $left = self::failure(static fn() => $provider->createClient(['xray:VLESS TCP REALITY'], $spec));
        self::assertInstanceOf(ZagrosApiException::class, $left);
        self::assertTrue($left->mayHaveBeenDone(), 'not taken back: still there');
        self::assertStringContainsString('سرویس را در پنل بررسی کنید', $left->hint);

        $provider = $this->provider([self::json(200, self::user(['expire' => self::ENDS])), self::json(200, $cut)]);
        $changed = self::failure(static fn() => $provider->updateClient($spec));
        self::assertSame(['GET /api/user/amir_1', 'PUT /api/user/amir_1'], $this->sent(), 'a change is not undone');
        self::assertInstanceOf(ZagrosApiException::class, $changed);
        self::assertTrue($changed->mayHaveBeenDone());
        self::assertStringContainsString('تاریخ انقضای کاربران به انقضای خود این ادمین محدود شود', $changed->hint);

        // An endless user given an end, and one with an end made endless, are not what was sent either.
        foreach (['an end where none was sent' => [new ClientSpec('amir_1'), self::user(['expire' => self::ENDS])], 'no end where one was sent' => [$spec, self::user()]] as $case => [$asked, $answered]) {
            $provider = $this->provider([self::json(200, self::user()), self::json(200, $answered)]);

            self::assertTrue(self::failure(static fn() => $provider->updateClient($asked), $case)->mayHaveBeenDone(), $case);
        }
    }

    public function testAnUpdateDropsAResetScheduleThePanelKept(): void
    {
        // An adopted user, its quota reset every month by the panel: the shop's quota is once a term.
        $monthly = self::user(['status' => 'active', 'expire' => 1893456000, 'on_hold_expire_duration' => null, 'data_limit_reset_strategy' => 'month']);
        $provider = $this->provider([self::json(200, $monthly), self::json(200, ['data_limit_reset_strategy' => 'no_reset'] + $monthly)]);

        $provider->updateClient(new ClientSpec('amir_1', 10, Expiry::at(new \DateTimeImmutable('@1893456000')), ipLimit: 2));

        self::assertSame(['data_limit' => 10, 'data_limit_reset_strategy' => 'no_reset', 'ip_limit' => 2, 'device_limit' => 0, 'status' => 'active', 'expire' => 1893456000], $this->body(1), 'the panel\'s monthly reset replaced by none');
    }

    /**
     * No term the shop writes waits: one from the first connection is a deadline that far from now. Zagros's API cannot
     * clear the duration a user was waiting with (its validator reads 0 as "no change"), and its share code skips a
     * negative one: a duration the read user has is overwritten with -1 — and only then.
     */
    public function testNoTermWaitsAndADurationTheUserHadIsOverwrittenWithMinusOne(): void
    {
        $deadline = Expiry::at(new \DateTimeImmutable('@1893456000'));
        $waiting = Expiry::afterFirstUse(2 * self::MONTH);
        $longer = self::STARTED + 2 * self::MONTH;
        foreach ([
            'a deadline, a month left from a term on hold' => [self::waiting(), $deadline, 1893456000, -1],
            'endless, a month left on a user switched off' => [self::waiting(['status' => 'disabled']), Expiry::never(), 0, -1],
            'a deadline, the user active with a leftover' => [self::user(['expire' => 1890000000, 'on_hold_expire_duration' => self::MONTH]), $deadline, 1893456000, -1],
            'from the first connection, on a user waiting' => [self::waiting(), $waiting, $longer, -1],
            'from the first connection, no duration on the user' => [self::user(['expire' => 1890000000]), $waiting, $longer, null],
            'a duration of 0 is none' => [self::user(['expire' => 1890000000, 'on_hold_expire_duration' => 0]), $deadline, 1893456000, null],
            'overwritten already' => [self::user(['expire' => 1890000000, 'on_hold_expire_duration' => -1]), $deadline, 1893456000, null],
        ] as $case => [$before, $expiry, $expire, $duration]) {
            $provider = $this->provider([self::json(200, $before), self::json(200, ['status' => 'active', 'expire' => $expire === 0 ? null : $expire, 'on_hold_expire_duration' => -1] + $before)]);

            $client = $provider->updateClient(new ClientSpec('amir_1', 10, $expiry));

            self::assertSame(['GET /api/user/amir_1', 'PUT /api/user/amir_1'], $this->sent(), $case);
            self::assertSame(['active', $expire, $duration], [$this->body(1)['status'], $this->body(1)['expire'], $this->body(1)['on_hold_expire_duration'] ?? null], $case);
            self::assertNull($client->expiry->pendingSeconds(), $case);
        }
    }

    public function testEveryUpdateSendsBackTheNextPlanZagrosWouldOtherwiseDrop(): void
    {
        $plan = ['data_limit' => 10 * 1024 ** 3, 'expire' => 2_592_000, 'add_remaining_traffic' => true, 'fire_on_either' => false];
        $planned = self::user(['status' => 'active', 'expire' => 1893456000, 'on_hold_expire_duration' => null, 'next_plan' => $plan]);
        $provider = $this->provider([
            self::json(200, $planned), self::json(200, $planned),                               // updateClient
            self::json(200, $planned), self::json(200, $planned + ['status' => 'disabled']),    // setClientEnabled(off)
        ]);

        $provider->updateClient(new ClientSpec('amir_1', 1, Expiry::at(new \DateTimeImmutable('@1893456000'))));
        $provider->setClientEnabled('amir_1', false);

        self::assertSame($plan, $this->body(1)['next_plan'], 'the plan as it was read');
        self::assertSame(['status' => 'disabled', 'next_plan' => $plan], $this->body(3));
    }

    public function testAnUpdateOfAUserKeptOffSendsItDisabledWithItsTerm(): void
    {
        $provider = $this->provider([
            self::json(200, self::waiting(['core_access' => ['wireguard' => ['wireguard']]])),
            self::json(200, self::user(['status' => 'disabled', 'expire' => self::ENDS])),
            self::json(200, self::user(['status' => 'disabled', 'expire' => self::ENDS])),
            self::json(200, self::user(['status' => 'disabled', 'expire' => 1793491200])),
        ]);

        $client = $provider->updateClient(new ClientSpec('amir_1', 10, Expiry::afterFirstUse(self::MONTH), enabled: false));
        $provider->updateClient(new ClientSpec('amir_1', 10, Expiry::at(new \DateTimeImmutable('2026-11-01 00:00:00', new \DateTimeZone('UTC'))), enabled: false));

        // Kept off, a term from the first connection starts all the same — switched back on, the panel would put it on
        // hold —, and its grants are left as they are: nothing is switched on.
        self::assertSame(['data_limit' => 10, 'data_limit_reset_strategy' => 'no_reset', 'ip_limit' => 0, 'device_limit' => 0, 'status' => 'disabled', 'expire' => self::ENDS, 'on_hold_expire_duration' => -1], $this->body(1));
        self::assertFalse($client->enabled);
        self::assertSame(self::ENDS, $client->expiry->deadline()?->getTimestamp());
        self::assertSame(['data_limit' => 10, 'data_limit_reset_strategy' => 'no_reset', 'ip_limit' => 0, 'device_limit' => 0, 'status' => 'disabled', 'expire' => 1793491200], $this->body(3));
    }

    public function testUpdatingAUserThePanelDoesNotHaveIsNotFound(): void
    {
        $provider = $this->provider([self::json(404, ['detail' => 'User not found'])]);

        $this->expectException(NotFoundException::class);

        $provider->updateClient(new ClientSpec('gone_1'));
    }

    public function testFindClientReadsTheCountersTheTermTheIpLimitAndWhetherItWasSeenOnAnyCoreLately(): void
    {
        Carbon::setTestNow('2026-10-05 12:00:00');
        $provider = $this->provider([
            self::json(200, self::user(['status' => 'active', 'used_traffic' => 5 * 1024 ** 3, 'expire' => 1791115140, 'on_hold_expire_duration' => null, 'online_at' => '2026-10-05T11:59:30Z'])),
            self::json(200, self::waiting(['status' => 'disabled', 'data_limit' => null, 'ip_limit' => null])),
            self::json(200, self::user(['status' => 'active', 'expire' => 1791115140, 'on_hold_expire_duration' => null, 'online_at' => '2026-10-05T11:58:20.123456'])),
            self::json(200, self::user(['status' => 'expired', 'expire' => 1790812800, 'on_hold_expire_duration' => null])),
            self::json(200, self::user(['status' => 'limited', 'used_traffic' => 30 * 1024 ** 3, 'expire' => 1791115140, 'on_hold_expire_duration' => null])),
            self::json(200, array_diff_key(self::user(), ['ip_limit' => 0, 'device_limit' => 0])),
        ]);

        $running = $provider->findClient('amir_1', presence: true);
        self::assertNotNull($running);
        self::assertSame('GET /api/user/amir_1', $this->sent()[0]);
        self::assertSame([0, 5 * 1024 ** 3], [$running->uploadBytes, $running->downloadBytes], 'one total over every core: Zagros has no upload/download split');
        self::assertSame(1791115140, $running->expiry->deadline()?->getTimestamp());
        self::assertTrue($running->online);
        self::assertSame('2026-10-05 11:59:30', $running->lastOnlineAt?->format('Y-m-d H:i:s'));
        self::assertSame(2, $running->ipLimit);

        $switchedOff = $provider->findClient('amir_1', presence: true);
        self::assertNotNull($switchedOff);
        self::assertFalse($switchedOff->enabled);
        self::assertSame(0, $switchedOff->totalBytes, 'no data limit = unlimited');
        self::assertSame(0, $switchedOff->ipLimit, 'no IP limit = any number');
        self::assertSame(self::MONTH, $switchedOff->expiry->pendingSeconds(), 'switched off before its first connection, the term still waits for it');
        self::assertFalse($switchedOff->online, 'never seen');

        self::assertFalse($provider->findClient('amir_1', presence: true)?->online, 'a hundred seconds ago is not online');

        $ended = $provider->findClient('amir_1');
        self::assertNotNull($ended);
        self::assertTrue($ended->enabled, 'expired is ended by its term, not switched off');
        self::assertSame('2026-10-01', $ended->expiry->deadline()?->format('Y-m-d'));
        self::assertNull($ended->online, 'presence not asked: nobody can tell');

        $limited = $provider->findClient('amir_1');
        self::assertTrue($limited?->enabled, 'limited is ended by its traffic, not switched off');

        $unsaid = $provider->findClient('amir_1');
        self::assertNotNull($unsaid);
        self::assertNull($unsaid->ipLimit, 'an answer that names no limit says none of it');

        foreach (['2026-10-05T11:58:30' => true, '2026-10-05T11:58:29' => false] as $seen => $online) {
            self::assertSame($online, $this->provider([self::json(200, self::user(['online_at' => $seen]))])->findClient('amir_1', presence: true)?->online, "seen at {$seen}: ninety seconds, Zagros's own window, is the edge");
        }
    }

    public function testAUserThePanelDoesNotHaveIsNoClientAndAnotherAdminsIsARefusalThatHidesIt(): void
    {
        $provider = $this->provider([self::json(404, ['detail' => 'User not found']), self::json(403, ['detail' => "You're not allowed"])]);

        self::assertNull($provider->findClient('gone_1'));

        $hidden = self::failure(static fn() => $provider->findClient('zed_9'));
        self::assertInstanceOf(ZagrosApiException::class, $hidden);
        self::assertTrue($hidden->hidesAnothersClient(), 'its name is taken all the same');
    }

    public function testAnAnswerWithoutTheUserAskedForIsNoClient(): void
    {
        foreach (['another user' => self::user(['username' => 'amir_2']), 'no user at all' => ['detail' => 'ok'], 'an empty object' => []] as $case => $answer) {
            $provider = $this->provider([self::json(200, (object) $answer)]);

            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->findClient('amir_1')), $case);
        }

        // Its database compares names whatever their case.
        self::assertSame('Amir_1', $this->provider([self::json(200, self::user(['username' => 'Amir_1']))])->findClient('amir_1')?->name);
    }

    /**
     * Switched on, a user is sent its own limit or deadline only where the panel has to judge it: Zagros cuts a deadline
     * it is sent, an unchanged one too, to the admin's own end, refuses one past the admin's longest term, and refuses a
     * quota past its traffic budget.
     */
    public function testSwitchingReadsTheUserAndSwitchingOnGoesBackToItsTermWithItsGrants(): void
    {
        $off = ['status' => 'disabled'];
        $grants = ['core_access' => ['wireguard' => ['wireguard']]];
        foreach ([
            'off' => [self::user($grants), false, ['status' => 'disabled']],
            'on, its deadline ahead and traffic left: neither sent, each kept as it is' => [self::user($off + ['expire' => 1893456000, 'used_traffic' => 30 * 1024 ** 3 - 1]), true, ['status' => 'active']],
            'on, its deadline a second ahead' => [self::user($off + ['expire' => self::STARTED + 1]), true, ['status' => 'active']],
            'on, its deadline come: sent, for the panel to judge at once' => [self::user($off + ['expire' => self::STARTED]), true, ['status' => 'active', 'expire' => self::STARTED]],
            'on, its traffic used up: its limit sent' => [self::user($off + ['expire' => 1893456000, 'used_traffic' => 30 * 1024 ** 3]), true, ['status' => 'active', 'data_limit' => 30 * 1024 ** 3]],
            'on, both over' => [self::user($off + ['expire' => 1790000000, 'used_traffic' => 31 * 1024 ** 3]), true, ['status' => 'active', 'data_limit' => 30 * 1024 ** 3, 'expire' => 1790000000]],
            'on, with another core: its grants sent back, so no account is switched on without its settings' => [self::user($off + $grants + ['expire' => 1893456000]), true, ['status' => 'active'] + $grants],
            'on, a term the panel left waiting: started now, its duration overwritten' => [self::waiting($off), true, ['status' => 'active', 'expire' => self::ENDS, 'on_hold_expire_duration' => -1]],
            'on, unlimited and endless' => [self::user($off + ['data_limit' => null, 'used_traffic' => 5, 'on_hold_expire_duration' => -1]), true, ['status' => 'active']],
        ] as $case => [$before, $enabled, $sent]) {
            $asked = isset($sent['core_access']);
            $provider = $this->provider([self::json(200, $before), ...($asked ? [self::json(200, self::catalog())] : []), self::json(200, $before)]);

            $provider->setClientEnabled('amir_1', $enabled);

            self::assertSame(['GET /api/user/amir_1', ...($asked ? ['GET ' . self::CATALOG] : []), 'PUT /api/user/amir_1'], $this->sent(), $case);
            self::assertSame($sent, $this->body($asked ? 2 : 1), $case);
        }

        foreach (['already off' => [self::user($off), false], 'already on' => [self::user(), true], 'ended is not off' => [self::user(['status' => 'expired']), true], 'waiting is not off' => [self::waiting(), true]] as $case => [$before, $enabled]) {
            $provider = $this->provider([self::json(200, $before)]);

            $provider->setClientEnabled('amir_1', $enabled);

            self::assertSame(['GET /api/user/amir_1'], $this->sent(), "{$case}: nothing to switch");
        }
    }

    public function testADeleteIsOneCallAndAUserGoneAlreadyIsNotFound(): void
    {
        $provider = $this->provider([self::json(200, ['detail' => 'User successfully deleted']), self::json(404, ['detail' => 'User not found']), self::json(403, ['detail' => "You're not allowed"])]);

        $provider->deleteClient('amir_1');
        self::assertSame(['DELETE /api/user/amir_1'], $this->sent(), 'the user and its account on every core, by the panel');

        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->deleteClient('amir_1')), 'gone already: done, to whoever asked');

        $refused = self::failure(static fn() => $provider->deleteClient('zed_9'));
        self::assertInstanceOf(ZagrosApiException::class, $refused);
        self::assertFalse($refused->mayHaveBeenDone(), 'the panel\'s own no');
    }

    public function testAResetReadsTheUserThenIsThePanelsOwnAndAnAnswerThatIsNotTheUserFailsAfterTheWrite(): void
    {
        $provider = $this->provider([
            self::json(200, self::user(['used_traffic' => 5])), self::json(200, self::user()),
            self::json(200, self::user()), self::json(200, ['detail' => 'ok']),
            self::json(404, ['detail' => 'User not found']),
        ]);

        $provider->resetClientTraffic('amir_1');
        self::assertSame(['GET /api/user/amir_1', 'POST /api/user/amir_1/reset'], $this->sent());
        self::assertSame('', (string) $this->call(1)->getBody());

        $unsaid = self::failure(static fn() => $provider->resetClientTraffic('amir_1'));
        self::assertInstanceOf(UnexpectedResponseException::class, $unsaid);
        self::assertTrue($unsaid->mayHaveBeenDone(), 'a success that names no user: the panel may have reset it');

        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->resetClientTraffic('gone_1')));
    }

    /**
     * Zagros's reset makes a user out of traffic active again, and switches its accounts on the other cores back on
     * without their settings: the grants it was read with are written back right after, which writes each account whole.
     */
    public function testAResetThatMakesAUserActiveAgainWritesItsGrantsBackRightAfter(): void
    {
        $grants = ['sing-box' => ['hy2-main'], 'wireguard' => ['wireguard']];
        $limited = self::user(['status' => 'limited', 'used_traffic' => 30 * 1024 ** 3, 'core_access' => $grants]);
        $reset = ['status' => 'active', 'used_traffic' => 0] + $limited;
        $provider = $this->provider([self::json(200, $limited), self::json(200, self::catalog()), self::json(200, $reset), self::json(200, $reset)]);

        $provider->resetClientTraffic('amir_1');

        self::assertSame(['GET /api/user/amir_1', 'GET ' . self::CATALOG, 'POST /api/user/amir_1/reset', 'PUT /api/user/amir_1'], $this->sent());
        self::assertSame(['core_access' => $grants], $this->body(3), 'its grants alone: nothing else of the user changes');

        foreach ([
            'active: the reset switches nothing on' => self::user(['core_access' => $grants]),
            'ended: left ended' => self::user(['status' => 'expired', 'core_access' => $grants]),
            'switched off: left off' => self::user(['status' => 'disabled', 'core_access' => $grants]),
            'out of traffic on Xray alone' => self::user(['status' => 'limited']),
            'out of traffic, its grants not read by the panel' => self::user(['status' => 'limited', 'core_access' => null, 'core_access_error' => true]),
        ] as $case => $before) {
            $provider = $this->provider([self::json(200, $before), self::json(200, $before)]);

            $provider->resetClientTraffic('amir_1');

            self::assertSame(['GET /api/user/amir_1', 'POST /api/user/amir_1/reset'], $this->sent(), $case);
        }

        // The grants refused or lost after the reset are sent once more — nothing would send them later —; lost again,
        // the reset is done all the same.
        $before = [self::json(200, $limited), self::json(200, self::catalog()), self::json(200, $reset)];
        foreach (PanelFailures::all() as $case => [$failure]) {
            $provider = $this->provider([...$before, $failure, self::json(200, $reset)]);
            $provider->resetClientTraffic('amir_1');
            self::assertSame(['PUT /api/user/amir_1', 'PUT /api/user/amir_1'], array_slice($this->sent(), 3), $case);
            self::assertSame(['core_access' => $grants], $this->body(4), $case);
            self::assertSame([], $this->warned(), $case);

            $provider = $this->provider([...$before, $failure, $failure]);
            self::assertTrue(self::failure(static fn() => $provider->resetClientTraffic('amir_1'), $case)->mayHaveBeenDone(), $case);
            self::assertCount(5, $this->sent(), "{$case}: twice, no more");
            self::assertSame('amir_1', $this->warned()[0]['name'] ?? null, "{$case}: logged");
        }
    }

    public function testRotatingRevokesTheSubscriptionAndAnswersTheNewLink(): void
    {
        $provider = $this->provider([self::json(200, self::user(['subscription_url' => 'https://sub.zg.example/sub/test/bmV3LXRva2VuLXNpZ25lZDI'])), self::json(200, ['detail' => 'ok'])]);

        $client = $provider->rotateClientCredentials('amir_1');

        self::assertSame(['POST /api/user/amir_1/revoke_sub'], $this->sent());
        self::assertSame('', (string) $this->call(0)->getBody());
        self::assertSame('https://sub.zg.example/sub/test/bmV3LXRva2VuLXNpZ25lZDI', $client->subscriptionUrl, 'as the panel\'s «Subscriptions» settings shape it: a domain and a path of its own');

        $unsaid = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'));
        self::assertInstanceOf(UnexpectedResponseException::class, $unsaid);
        self::assertTrue($unsaid->mayHaveBeenDone(), 'a success that names no user: the link may have been revoked');
    }

    /** A name goes into the path as one segment, whatever it holds; an answer to a write that is not the user is a failure after it. */
    public function testANameIsOneSegmentOfThePathAndAnUpdateAnsweredWithoutTheUserFailsAfterTheWrite(): void
    {
        $provider = $this->provider([self::json(404, ['detail' => 'User not found']), self::json(200, self::user()), self::json(200, ['detail' => 'ok'])]);

        self::assertNull($provider->findClient('a b/c?d'));
        self::assertSame('/api/user/a%20b%2Fc%3Fd', $this->call(0)->getUri()->getPath());

        $unsaid = self::failure(static fn() => $provider->updateClient(new ClientSpec('amir_1')));
        self::assertInstanceOf(UnexpectedResponseException::class, $unsaid);
        self::assertTrue($unsaid->mayHaveBeenDone());
    }

    public function testTheServersPrefixReplacesWhateverComesBeforeTheToken(): void
    {
        $provider = $this->provider([self::json(200, self::user(['subscription_url' => 'https://sub.zg.example:2096/sub/test/dGVzdC10b2tlbi1zaWduZWQx']))], ['subscription_url' => 'https://cdn.example.com/s']);

        self::assertSame('https://cdn.example.com/s/dGVzdC10b2tlbi1zaWduZWQx', $provider->findClient('amir_1')?->subscriptionUrl);
    }

    public function testListClientsPagesThroughEveryUserByTheirUniqueName(): void
    {
        $page = static fn(int $from, int $count): array => array_map(static fn(int $i): array => self::user(['username' => "user_{$i}", 'ip_limit' => $i % 3]), range($from, $from + $count - 1));
        $provider = $this->provider([
            self::admin(true),
            self::json(200, ['users' => $page(1, 250), 'total' => 252]),
            self::json(200, ['users' => [...$page(251, 1), array_diff_key(self::user(), ['username' => 0])], 'total' => 252]),
        ]);

        $clients = $provider->listClients();

        self::assertSame(['GET /api/admin', 'GET /api/users', 'GET /api/users'], $this->sent());
        self::assertSame(['offset=0&limit=250&sort=username', 'offset=250&limit=250&sort=username'], [$this->call(1)->getUri()->getQuery(), $this->call(2)->getUri()->getQuery()]);
        self::assertCount(251, $clients, 'a row without its name is no client');
        self::assertSame(['user_1', 1, 'user_251', 2], [$clients[0]->name, $clients[0]->ipLimit, $clients[250]->name, $clients[250]->ipLimit]);
        self::assertNull($clients[0]->online, 'presence is asked of one client at a time');
    }

    public function testANonSudoAdminsPanelIsNotListedAtOnceAndIsAskedOnce(): void
    {
        $provider = $this->provider([self::admin(false)]);

        foreach ([1, 2] as $try) {
            self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->listClients()), "try {$try}");
        }
        self::assertSame(['GET /api/admin'], $this->sent(), 'whether it is a sudo admin is asked once for the client\'s life');
    }

    public function testAConfigIsTheUserWhoseXrayProxiesHoldItsCredentialThenReadByName(): void
    {
        $users = ['users' => [self::user(['username' => 'zed_9']), self::user(['username' => 'amir_1', 'proxies' => self::PROXIES])], 'total' => 2];
        foreach ([
            'a trojan password' => 'trojan://Tr0jan-Pass-1@zg.example:443?security=tls#x',
            'a vless id' => 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@zg.example:443?security=reality#x',
            'a vmess id' => 'vmess://c2d1f4a5-1234-4abc-8def-0123456789ab@zg.example:443',
            'a Shadowsocks password' => 'ss://' . rtrim(strtr(base64_encode('chacha20-ietf-poly1305:Sh4dow-Pass'), '+/', '-_'), '=') . '@zg.example:8388#x',
        ] as $case => $config) {
            // A non-sudo admin lists the users it made: a config is looked for among them all the same.
            $provider = $this->provider([self::json(200, $users), self::json(200, self::user(['proxies' => self::PROXIES]))]);

            self::assertSame('amir_1', $provider->findClientByLink(self::link($config))?->name, $case);
            self::assertSame(['GET /api/users', 'GET /api/user/amir_1'], $this->sent(), $case);
        }

        foreach (['a flow' => 'vless://xtls-rprx-vision@zg.example:443', 'a cipher' => 'trojan://chacha20-ietf-poly1305@zg.example:443', 'nobody\'s' => 'trojan://Someone-Elses-Pass@zg.example:443'] as $case => $config) {
            $provider = $this->provider([self::json(200, $users)]);

            self::assertNull($provider->findClientByLink(self::link($config)), $case);
            self::assertSame(['GET /api/users'], $this->sent(), $case);
        }
    }

    /**
     * A subscription link's token names a user, but only the panel's own secret tells a token it signed from one written
     * by hand, and Zagros has no route that says whose a token is: the link claims nothing, and nothing is asked of it.
     */
    public function testASubscriptionLinkClaimsNothingAndAsksThePanelNothing(): void
    {
        foreach (['https://sub.zg.example/sub/YW1pcl8xLDE3NjAyNjI0MDA4f3Kq1ZbXy', 'https://zg.example:8000/sub/test/YW1pcl8xLDE3NjAyNjI0MDA4f3Kq1ZbXy'] as $link) {
            $provider = $this->provider([]);

            self::assertNull($provider->findClientByLink(self::link($link)), $link);
            self::assertSame([], $this->panel->calls(), "{$link}: not even a sign-in");
        }
    }

    public function testTheConfigsAreTheUsersXrayLinksAsThePanelGivesThem(): void
    {
        $links = ['vless://b1c0e3f4-0000-4000-8000-000000000000@zg.example:443?security=reality#amir_1', 'vmess://eyJhZGQiOiJ6Zy5leGFtcGxlIiwiaWQiOiJjMmQxZjRhNS0xMjM0LTRhYmMtOGRlZi0wMTIzNDU2Nzg5YWIiLCJwb3J0Ijo4MDgwLCJwcyI6ImFtaXJfMSJ9', 'https://example.com/an-external-subscription'];
        $provider = $this->provider([
            self::json(200, self::user(['links' => $links])),
            self::json(200, self::user(['proxies' => [], 'inbounds' => [], 'links' => [], 'core_access' => ['wireguard' => ['wireguard']]])),
            self::json(200, array_diff_key(self::user(), ['links' => 0])),
            self::json(404, ['detail' => 'User not found']),
        ]);

        self::assertSame([$links[0], $links[1]], $provider->configsOf('amir_1'), 'a web address is no config');
        self::assertSame(['GET /api/user/amir_1'], $this->sent(), 'an admin\'s read of the user, never its subscription');
        self::assertSame([], $provider->configsOf('amir_1'), 'a user of no Xray inbound: what its cores give is in its subscription alone');
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->configsOf('amir_1')), 'an answer without its links is a failure, never a user without configs');
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->configsOf('gone_1')));
    }

    public function testThePanelAlwaysServesSubscriptionsWithoutBeingAsked(): void
    {
        self::assertTrue($this->provider([])->servesSubscriptions());
        self::assertSame([], $this->panel->calls());
    }

    public function testTheInboundsOfEveryCoreAreTheInboundsAPlanSellsEachKeyedByItsCore(): void
    {
        $provider = $this->provider([self::json(200, self::catalog()), self::json(200, self::running())]);

        $inbounds = $provider->listInbounds();

        self::assertSame(['GET ' . self::CATALOG, 'GET /api/inbounds'], $this->sent());
        self::assertEquals([
            new InboundInfo(key: 'xray:VLESS TCP REALITY', tag: 'VLESS TCP REALITY', remark: 'VLESS TCP REALITY', enabled: true, protocol: 'vless', port: 443, network: 'tcp', security: 'reality'),
            new InboundInfo(key: 'xray:VMess WS', tag: 'VMess WS', remark: 'VMess WS', enabled: true, protocol: 'vmess', port: 8080, network: 'ws', security: 'none'),
            new InboundInfo(key: 'xray:Shadowsocks TCP', tag: 'Shadowsocks TCP', remark: 'Shadowsocks TCP', enabled: true, protocol: 'shadowsocks', port: 1080, network: 'tcp', security: 'none'),
            new InboundInfo(key: 'sing-box:hy2-main', tag: 'hy2-main', remark: 'hy2-main (sing-box)', enabled: true, protocol: 'hysteria2', security: 'tls'),
            new InboundInfo(key: 'sing-box:tuic-main', tag: 'tuic-main', remark: 'tuic-main (sing-box)', enabled: true, protocol: 'tuic'),
            new InboundInfo(key: 'wireguard:wireguard', tag: 'wireguard', remark: 'WireGuard', enabled: true, protocol: 'wireguard'),
        ], $inbounds, 'Xray\'s as its running config has them — the studio\'s draft and the inbound no user speaks left out —, the other cores\' as the catalog names them, each with its core');
    }

    /**
     * A tag is whatever the panel's owner wrote: digits alone (a number as an array's key), or with a colon in it. A core
     * the panel switched off is listed so; one the catalog lists twice is one; and a row of the Xray config is read
     * however it writes its port, with a transport or a security it leaves empty said as none.
     */
    public function testAnInboundIsListedAndSoldWhateverItsTagAndHoweverItsRowIsWritten(): void
    {
        $catalog = ['groups' => [
            ['core_id' => 'xray', 'name' => 'Xray (built-in)', 'enabled' => true, 'inbounds' => [
                ['tag' => '443', 'protocol' => 'vless', 'security_class' => null],
                ['tag' => 'ws:8080', 'protocol' => 'vmess', 'security_class' => null],
                ['tag' => 'Range', 'protocol' => 'trojan', 'security_class' => null],
            ]],
            ['core_id' => 'sing-box', 'enabled' => false, 'inbounds' => [['tag' => 'hy2:8443', 'protocol' => 'hysteria2', 'security_class' => 'tls'], ['tag' => '8443', 'protocol' => '', 'security_class' => '']]],
            ['core_id' => 'sing-box', 'name' => 'listed again', 'enabled' => true, 'inbounds' => [['tag' => 'tuic-main', 'protocol' => 'tuic']]],
        ], 'restricted' => false];
        $running = [
            'vless' => [['tag' => '443', 'network' => '', 'tls' => '', 'port' => '443']],
            'vmess' => [['tag' => 'ws:8080', 'protocol' => 'vmess', 'network' => 'ws', 'tls' => 'none', 'port' => 8080]],
            'trojan' => [['tag' => 'Range', 'protocol' => 'trojan', 'network' => 'tcp', 'tls' => 'tls', 'port' => '1000-2000']],
        ];
        $provider = $this->provider([self::json(200, $catalog), self::json(200, $running), self::json(200, $catalog), self::json(200, self::user())]);

        self::assertEquals([
            new InboundInfo(key: 'xray:443', tag: '443', remark: '443', enabled: true, protocol: 'vless', port: 443),
            new InboundInfo(key: 'xray:ws:8080', tag: 'ws:8080', remark: 'ws:8080', enabled: true, protocol: 'vmess', port: 8080, network: 'ws', security: 'none'),
            new InboundInfo(key: 'xray:Range', tag: 'Range', remark: 'Range', enabled: true, protocol: 'trojan', network: 'tcp', security: 'tls'),
            new InboundInfo(key: 'sing-box:hy2:8443', tag: 'hy2:8443', remark: 'hy2:8443 (sing-box)', enabled: false, protocol: 'hysteria2', security: 'tls'),
            new InboundInfo(key: 'sing-box:8443', tag: '8443', remark: '8443 (sing-box)', enabled: false),
            new InboundInfo(key: 'sing-box:tuic-main', tag: 'tuic-main', remark: 'tuic-main (sing-box)', enabled: false, protocol: 'tuic'),
        ], $provider->listInbounds(), 'the protocol of a row that names none is the one it is listed under; a range of ports is no one port; a core without a name goes by its id');

        $provider->createClient(['xray:443', 'xray:ws:8080', 'sing-box:hy2:8443', 'sing-box:8443'], new ClientSpec('amir_1'));

        self::assertSame(['vless' => ['443'], 'vmess' => ['ws:8080']], $this->body(3)['inbounds'], 'a key is its core, then its tag — whatever the tag holds');
        self::assertSame(['sing-box' => ['hy2:8443', '8443']], $this->body(3)['core_access']);
    }

    /** An admin the panel lets give only some inbounds is listed those alone, though it reads the whole Xray config. */
    public function testOnlyWhatTheAdminMayGiveIsListedAndAPanelWithoutXrayAsksNoXrayConfig(): void
    {
        $restricted = ['groups' => [['core_id' => 'xray', 'name' => 'Xray (built-in)', 'enabled' => true, 'inbounds' => [['tag' => 'VMess WS', 'protocol' => 'vmess', 'security_class' => null]]]], 'restricted' => true];
        $provider = $this->provider([self::json(200, $restricted), self::json(200, self::running())]);
        self::assertSame(['xray:VMess WS'], array_map(static fn(InboundInfo $inbound): string => $inbound->key, $provider->listInbounds()));

        $others = ['groups' => [['core_id' => 'openvpn', 'name' => 'OpenVPN', 'enabled' => true, 'inbounds' => [['tag' => 'ovpn-1194-udp', 'protocol' => 'ovpn'], ['tag' => '', 'protocol' => 'ovpn']]], ['name' => 'no id', 'inbounds' => [['tag' => 'x', 'protocol' => 'y']]]], 'restricted' => false];
        $provider = $this->provider([self::json(200, $others)]);
        self::assertEquals([new InboundInfo(key: 'openvpn:ovpn-1194-udp', tag: 'ovpn-1194-udp', remark: 'ovpn-1194-udp (OpenVPN)', enabled: true, protocol: 'ovpn')], $provider->listInbounds());
        self::assertSame(['GET ' . self::CATALOG], $this->sent());

        $provider = $this->provider([self::json(200, ['groups' => [], 'restricted' => true])]);
        self::assertSame([], $provider->listInbounds(), 'an admin that may give none');
    }

    public function testStatusIsTheHostsVitalsAndItsXrayCore(): void
    {
        $provider = $this->provider([
            self::json(200, ['version' => '1.1.6', 'mem_total' => 8 * 1024 ** 3, 'mem_used' => 2 * 1024 ** 3, 'cpu_cores' => 4, 'cpu_usage' => 12.5, 'total_user' => 10, 'online_users' => 2]),
            self::json(200, ['version' => '25.10.31', 'started' => true, 'logs_websocket' => '/api/core/logs']),
            self::json(200, ['version' => '1.1.6', 'mem_total' => 1, 'mem_used' => 1, 'cpu_usage' => 0]),
            self::json(200, ['version' => '25.10.31', 'started' => false]),
        ]);

        $status = $provider->status();

        self::assertSame(['GET /api/system', 'GET /api/core'], $this->sent());
        self::assertSame([12.5, 2 * 1024 ** 3, 8 * 1024 ** 3, 0, 0], [$status->cpuPercent, $status->memoryUsedBytes, $status->memoryTotalBytes, $status->diskUsedBytes, $status->diskTotalBytes]);
        self::assertSame([CoreState::Running, 'Xray', '25.10.31'], [$status->coreState, $status->coreName, $status->coreVersion]);
        self::assertSame(CoreState::Stopped, $provider->status()->coreState);
    }

    public function testTheConnectionTestIsHeldToZagrosItsVersionAndAnAdminThatCanSell(): void
    {
        $system = static fn(string $version): Response => self::json(200, ['version' => $version, 'mem_total' => 1, 'mem_used' => 1, 'cpu_cores' => 1, 'cpu_usage' => 0.0]);

        foreach ([
            'a sudo admin' => [ZagrosClient::FLOOR, ['is_sudo' => true]],
            'a sudo admin, whatever permissions were kept for it from before: the panel does not hold it to them' => [ZagrosClient::FLOOR, ['is_sudo' => true, 'permissions' => ['v' => 1, 'sections' => ['users' => 'view'], 'inbounds' => null]]],
            'a later release' => ['1.2.0', ['is_sudo' => true]],
            'a release written with its v' => ['v1.1.6', ['is_sudo' => true]],
            'an admin with no permissions set: the panel\'s default, everything' => [ZagrosClient::FLOOR, ['is_sudo' => false, 'permissions' => null]],
            'an admin whose permissions do not name users: edit' => [ZagrosClient::FLOOR, ['is_sudo' => false, 'permissions' => ['v' => 1, 'sections' => ['cores' => 'hidden'], 'inbounds' => null]]],
            'an admin that may edit users, whatever else it may not' => [ZagrosClient::FLOOR, ['is_sudo' => false, 'permissions' => ['v' => 1, 'sections' => ['users' => 'edit', 'inbounds' => 'hidden'], 'inbounds' => ['VMess WS']]]],
            'a level the panel does not know: its default, edit' => [ZagrosClient::FLOOR, ['is_sudo' => false, 'permissions' => ['v' => 1, 'sections' => ['users' => 'own'], 'inbounds' => null]]],
            'an admin held to no templates' => [ZagrosClient::FLOOR, ['is_sudo' => false, 'permissions' => null, 'allowed_template_ids' => []]],
        ] as $case => [$version, $admin]) {
            $provider = $this->provider([self::json(200, self::catalog()), $system($version), self::json(200, ['username' => 'admin'] + $admin)]);

            $provider->testConnection();

            self::assertSame(['GET ' . self::CATALOG, 'GET /api/system', 'GET /api/admin'], $this->sent(), $case);
        }

        foreach ([
            '1.1.5' => 'Zagros 1.1.5 is older than 1.1.6',
            '1.0.4' => 'Zagros 1.0.4 is older than 1.1.6',
            '' => 'Zagros did not say its version',
            'dev' => 'Zagros dev is not known to be 1.1.6 or later',
            '1.2' => 'Zagros 1.2 is not known to be 1.1.6 or later',
        ] as $version => $said) {
            $provider = $this->provider([self::json(200, self::catalog()), $system((string) $version)]);

            $old = self::failure(static fn() => $provider->testConnection(), (string) $version);

            self::assertInstanceOf(ZagrosApiException::class, $old, (string) $version);
            self::assertSame($said, $old->panelMessage);
            self::assertTrue($old->unavailable(), "{$version}: refused now, not at a sale");
        }

        // An admin that may only look at users is refused by what its own account says.
        $provider = $this->provider([self::json(200, self::catalog()), $system(ZagrosClient::FLOOR), self::json(200, ['username' => 'reseller', 'is_sudo' => false, 'permissions' => ['v' => 1, 'sections' => ['users' => 'view'], 'inbounds' => null]])]);
        $readOnly = self::failure(static fn() => $provider->testConnection());
        self::assertInstanceOf(AuthenticationException::class, $readOnly);
        self::assertSame([AuthenticationFailure::Scope, 'users: view', ZagrosApiException::HINT_PERMISSION], [$readOnly->failure, $readOnly->panelMessage, $readOnly->hint]);

        // One kept from users altogether is refused the catalog itself, the first thing asked.
        $provider = $this->provider([self::json(403, ['detail' => "You're not allowed"])]);
        $hidden = self::failure(static fn() => $provider->testConnection());
        self::assertInstanceOf(ZagrosApiException::class, $hidden);
        self::assertSame(ZagrosApiException::HINT_PERMISSION, $hidden->hint);
        self::assertSame(['GET ' . self::CATALOG], $this->sent());

        // One that makes users from its templates only can sell nothing: the shop names no template.
        $provider = $this->provider([self::json(200, self::catalog()), $system(ZagrosClient::FLOOR), self::json(200, ['username' => 'reseller', 'is_sudo' => false, 'permissions' => null, 'allowed_template_ids' => [3, 4]])]);
        $templates = self::failure(static fn() => $provider->testConnection());
        self::assertInstanceOf(AuthenticationException::class, $templates);
        self::assertSame([AuthenticationFailure::Scope, 'allowed_template_ids', ZagrosApiException::HINT_TEMPLATES_ONLY], [$templates->failure, $templates->panelMessage, $templates->hint]);
    }

    /** A Marzban panel answers every route Zagros kept from it: what only Zagros has is asked first, so it connects nothing. */
    public function testAMarzbanPanelOrAnotherSitesJsonConnectsNothingAndListsNoInbounds(): void
    {
        foreach (['the connection test' => static fn(ProviderInterface $p) => $p->testConnection(), 'the inbounds' => static fn(ProviderInterface $p) => $p->listInbounds()] as $case => $call) {
            foreach (['Marzban\'s 404' => self::json(404, ['detail' => 'Not Found']), 'another site\'s JSON' => self::json(200, ['status' => 'ok']), 'groups that are no list' => self::json(200, ['groups' => 'none'])] as $answer => $response) {
                $provider = $this->provider([$response]);

                self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $call($provider)), "{$case}: {$answer}");
                self::assertSame(['GET ' . self::CATALOG], $this->sent(), "{$case}: {$answer}");
            }
        }

        // The Xray config's inbounds are lists by protocol: anything else there is not Zagros's.
        $provider = $this->provider([self::json(200, self::catalog()), self::json(200, ['vless' => 'none'])]);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->listInbounds()));
    }

    /**
     * A read made before a write — the catalog before a new user, the user before an update, a switch or a reset — that
     * times out sent no write: never one that may have landed, so a sale looks for no client of that name and a gift
     * waits for the panel instead of counting the service failed.
     */
    public function testAReadBeforeAWriteThatTimesOutSaysNothingWasWritten(): void
    {
        foreach ([
            'the catalog before a new user' => static function (ProviderInterface $panel): void {
                $panel->createClient(['xray:VLESS TCP REALITY'], new ClientSpec('amir_1'));
            },
            'the user before an update' => static function (ProviderInterface $panel): void {
                $panel->updateClient(new ClientSpec('amir_1', 10 * 1024 ** 3));
            },
            'the user before a switch' => static function (ProviderInterface $panel): void {
                $panel->setClientEnabled('amir_1', false);
            },
            'the user before a reset' => static function (ProviderInterface $panel): void {
                $panel->resetClientTraffic('amir_1');
            },
        ] as $case => $write) {
            $provider = $this->provider([PanelFailures::curl(PanelFailures::TIMEOUT)]);

            $thrown = self::failure(static fn() => $write($provider), $case);

            self::assertFalse($thrown->mayHaveBeenDone(), "{$case}: no write was sent");
            self::assertTrue($thrown->unavailable(), "{$case}: the panel out of reach, tried again later");
            self::assertCount(1, $this->sent(), "{$case}: the read alone");
        }

        // The catalog before a write that sends grants back: the second read.
        $user = self::user(['core_access' => ['wireguard' => ['wireguard']]]);
        foreach ([
            'before an update' => ['expired', static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'before a switch back on' => ['disabled', static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true)],
            'before a reset' => ['limited', static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ] as $case => [$status, $write]) {
            foreach ([PanelFailures::curl(PanelFailures::TIMEOUT), self::json(200, ['detail' => 'ok'])] as $answer) {
                $provider = $this->provider([self::json(200, ['status' => $status] + $user), $answer]);

                self::assertFalse(self::failure(static fn() => $write($provider), $case)->mayHaveBeenDone(), "the catalog {$case}: no write was sent");
                self::assertCount(2, $this->sent(), $case);
            }
        }
    }

    /** Every write, met by every failure: whether it may have been done is said right, and it is never sent twice. */
    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $writes = [
            'create' => [[self::catalog()], static fn(ProviderInterface $p) => $p->createClient(['xray:VLESS TCP REALITY', 'wireguard:wireguard'], new ClientSpec('amir_1'))],
            'update' => [[self::user()], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'rotate' => [[], static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')],
            'switch' => [[self::user()], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'delete' => [[], static fn(ProviderInterface $p) => $p->deleteClient('amir_1')],
            'reset' => [[self::user()], static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ];
        foreach ($writes as $write => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $provider = $this->provider([...array_map(static fn(array $answer): Response => self::json(200, $answer), $before), $failure]);

                self::assertSame($mayHave, self::failure(static fn() => $call($provider))->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertCount(count($before) + 1, $this->sent(), "{$write}: {$case}: sent once");
            }
        }
    }

    /** A read that fails is thrown, whatever failed it: never "no such user", nor an empty panel. */
    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        $reads = [
            'a user' => static fn(ProviderInterface $p) => $p->findClient('amir_1'),
            'every user' => static fn(ProviderInterface $p) => $p->listClients(),
            'a config\'s' => static fn(ProviderInterface $p) => $p->findClientByLink(self::link('trojan://Tr0jan-Pass-1@zg.example:443')),
            'the inbounds' => static fn(ProviderInterface $p) => $p->listInbounds(),
            'the configs' => static fn(ProviderInterface $p) => $p->configsOf('amir_1'),
            'the status' => static fn(ProviderInterface $p) => $p->status(),
            'the connection test' => static fn(ProviderInterface $p) => $p->testConnection(),
        ];
        foreach ($reads as $read => $call) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider([$failure]);

                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider)), "{$read}: {$case}");
            }
        }
    }

    /** Bytes as they are and seconds as a deadline that far from now, at the smallest and the largest a plan has. */
    public function testAQuotaAndATermGoAndComeBackUnchangedAtTheirEdges(): void
    {
        foreach ([1, (int) (1.5 * 1024 ** 3), 1_000_000 * 1024 ** 3] as $bytes) {
            foreach ([1, 3600, 3650 * 86400] as $seconds) {
                $ends = self::STARTED + $seconds;
                $user = self::user(['data_limit' => $bytes, 'expire' => $ends]);
                $provider = $this->provider([self::json(200, self::catalog()), self::json(200, $user), self::json(200, $user), self::json(200, $user)]);
                $spec = new ClientSpec('amir_1', $bytes, Expiry::afterFirstUse($seconds));

                $made = $provider->createClient(['xray:VLESS TCP REALITY'], $spec);
                $updated = $provider->updateClient($spec);

                foreach ([1, 3] as $write) {
                    self::assertSame([$bytes, $ends], [$this->body($write)['data_limit'], $this->body($write)['expire']]);
                }
                foreach ([$made, $updated] as $client) {
                    self::assertSame([$bytes, $ends], [$client->totalBytes, $client->expiry->deadline()?->getTimestamp()]);
                }
            }
        }
    }

    /**
     * A Zagros server signed in to with an admin's username and password, the panel queued with the sign-in's token and
     * then `$answers`.
     *
     * @param list<Response|NetworkException> $answers
     * @param array<string, mixed> $meta
     */
    private function provider(array $answers, array $meta = []): ProviderInterface
    {
        $this->app(); // registers the encrypter the Server casts need

        $this->log = new TestHandler();
        $this->panel = new FakePanel();
        $this->panel->raw(self::json(200, ['access_token' => 'jwt-1', 'token_type' => 'bearer']));
        foreach ($answers as $answer) {
            PanelFailures::queue($this->panel, $answer);
        }

        $server = new Server([
            'name' => 'ZG',
            'driver' => 'zagros',
            'base_url' => 'https://zg.example:8000',
            'username' => 'admin',
            'password' => 'pw',
            'meta' => $meta,
        ]);

        return $this->service(ZagrosDriver::class)->connect($server, new PanelHttp($this->panel->client(), new Logger('test', [$this->log])));
    }

    /** @return list<string> The calls after the sign-in, as "METHOD /path". */
    private function sent(): array
    {
        $calls = $this->panel->calls();
        self::assertSame('POST /api/admin/token', $calls[0] ?? null, 'signed in first');

        return array_slice($calls, 1);
    }

    /** @return list<array<mixed>> What each warning logged says. */
    private function warned(): array
    {
        return array_map(static fn(LogRecord $record): array => $record->context, array_values(array_filter($this->log->getRecords(), static fn(LogRecord $record): bool => $record->level->name === 'Warning')));
    }

    /** The n-th request after the sign-in. */
    private function call(int $index): RequestInterface
    {
        return $this->panel->request($index + 1);
    }

    /**
     * The body of the n-th request after the sign-in.
     *
     * @return array<string, mixed>
     */
    private function body(int $index): array
    {
        return $this->panel->params($index + 1);
    }

    /**
     * What GET /api/zagros/access-catalog answers a sudo admin: the built-in Xray's inbounds — three a user speaks, one the
     * studio made that its running config does not have yet, and its API inbound —, sing-box's and WireGuard's.
     *
     * @return array{groups: list<array<string, mixed>>, restricted: bool}
     */
    private static function catalog(): array
    {
        return ['groups' => [
            ['core_id' => 'xray', 'name' => 'Xray (built-in)', 'enabled' => true, 'inbounds' => [
                ['tag' => 'VLESS TCP REALITY', 'protocol' => 'vless', 'security_class' => null],
                ['tag' => 'VMess WS', 'protocol' => 'vmess', 'security_class' => null],
                ['tag' => 'Shadowsocks TCP', 'protocol' => 'shadowsocks', 'security_class' => null],
                ['tag' => 'Studio Draft', 'protocol' => 'trojan', 'security_class' => null],
                ['tag' => 'API', 'protocol' => 'dokodemo-door', 'security_class' => null],
            ]],
            ['core_id' => 'sing-box', 'name' => 'sing-box', 'enabled' => true, 'inbounds' => [
                ['tag' => 'hy2-main', 'protocol' => 'hysteria2', 'security_class' => 'tls'],
                ['tag' => 'tuic-main', 'protocol' => 'tuic', 'security_class' => null],
            ]],
            ['core_id' => 'wireguard', 'name' => 'WireGuard', 'enabled' => true, 'inbounds' => [
                ['tag' => 'wireguard', 'protocol' => 'wireguard', 'security_class' => null],
            ]],
        ], 'restricted' => false];
    }

    /**
     * The inbounds of the running Xray config as GET /api/inbounds answers them, grouped by protocol: one more than the
     * catalog lets this admin give, and one whose port is written as text.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function running(): array
    {
        return [
            'vless' => [['tag' => 'VLESS TCP REALITY', 'protocol' => 'vless', 'network' => 'tcp', 'tls' => 'reality', 'port' => 443]],
            'vmess' => [['tag' => 'VMess WS', 'protocol' => 'vmess', 'network' => 'ws', 'tls' => 'none', 'port' => 8080]],
            'trojan' => [['tag' => 'Trojan WS', 'protocol' => 'trojan', 'network' => 'ws', 'tls' => 'tls', 'port' => 8443]],
            'shadowsocks' => [['tag' => 'Shadowsocks TCP', 'protocol' => 'shadowsocks', 'network' => 'tcp', 'tls' => 'none', 'port' => '1080']],
        ];
    }

    /**
     * A user as Zagros answers one: active, endless, never connected, on one Xray inbound and no other core, held to two
     * addresses at once, its link a path, owned by the sudo admin.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function user(array $overrides = []): array
    {
        return $overrides + [
            'proxies' => ['vless' => ['id' => 'b1c0e3f4-0000-4000-8000-000000000000', 'flow' => '']],
            'expire' => null,
            'data_limit' => 30 * 1024 ** 3,
            'data_limit_reset_strategy' => 'no_reset',
            'ip_limit' => 2,
            'device_limit' => null,
            'download_limit_mbps' => 0,
            'upload_limit_mbps' => 0,
            'inbounds' => ['vless' => ['VLESS TCP REALITY']],
            'note' => '42 | amir',
            'sub_updated_at' => null,
            'sub_last_user_agent' => null,
            'online_at' => null,
            'on_hold_expire_duration' => null,
            'on_hold_timeout' => null,
            'auto_delete_in_days' => -1,
            'next_plan' => null,
            'core_access' => null,
            'template_id' => null,
            'core_access_error' => false,
            'username' => 'amir_1',
            'status' => 'active',
            'used_traffic' => 0,
            'lifetime_used_traffic' => 0,
            'created_at' => '2026-10-05T10:00:00',
            'links' => ['vless://b1c0e3f4-0000-4000-8000-000000000000@zg.example:443?security=reality#amir_1'],
            'subscription_url' => '/sub/dGVzdC10b2tlbi1zaWduZWQx',
            'excluded_inbounds' => ['vless' => []],
            'admin' => ['id' => 1, 'username' => 'admin', 'is_sudo' => true],
        ];
    }

    /**
     * A user the panel's owner made by hand to wait for its first connection: on hold, a month from then. The shop makes
     * none so — Zagros gives such a user nothing to connect with — but reads one, and starts its term at its next write.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function waiting(array $overrides = []): array
    {
        return self::user($overrides + ['status' => 'on_hold', 'on_hold_expire_duration' => self::MONTH]);
    }

    /** The admin signed in with, as GET /api/admin answers it. */
    private static function admin(bool $sudo): Response
    {
        return self::json(200, ['username' => 'admin', 'is_sudo' => $sudo, 'permissions' => null, 'telegram_id' => null, 'discord_webhook' => null, 'users_usage' => 0]);
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /** Zagros's own 500: no JSON, the framework's plain text (Starlette's ServerErrorMiddleware). */
    private static function plainError(): Response
    {
        return new Response(500, ['Content-Type' => 'text/plain; charset=utf-8'], 'Internal Server Error');
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in {$text}.");
    }
}
