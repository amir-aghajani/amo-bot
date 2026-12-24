<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Fui;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Fui\FuiDriver;
use App\Modules\Providers\Drivers\Fui\FuiVariant;
use App\Modules\Providers\Drivers\Sui\SuiApiException;
use App\Modules\Providers\Drivers\Sui\SuiConfig;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;
use Tests\Unit\Providers\Sui\KeepingPanel;
use Tests\Unit\Providers\Sui\SuiPanel;

/**
 * The generic ProviderInterface on F-UI, whose client is S-UI's connector told what F-UI does otherwise: F-UI told from
 * S-UI and held to its own floor; the inbounds of the protocols it adds, but those with one key for everyone; a new
 * client's credentials for its three protocols beside S-UI's 15, renewed with a new link; a client's own Iran routing
 * kept by every change; the links it writes, a Telegram proxy's among them; and every failure in F-UI's name. What the
 * two share is tested in depth with S-UI (SuiProviderTest).
 */
final class FuiProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const TOKEN = 'Xk3pQ9vLm2Rt7Wz5Ab8Cd1Ef4Gh6Jk0N';
    private const GIB = 1024 ** 3;
    private const UUID = 'b1c0e3f4-1234-4abc-8def-0123456789ab';
    private const SECRET = '0123456789abcdef0123456789abcdef';
    private const SUB = 'https://sub.example.com/sub';

    /** A client the shop made: its name with a secret tail. */
    private const TAILED = 'amir_1~k3x9p2m7q8wz';

    /** S-UI's 15 protocols and F-UI's three. */
    private const PROTOCOLS = ['mixed', 'socks', 'http', 'shadowsocks', 'shadowsocks16', 'shadowtls', 'vmess', 'vless', 'anytls', 'trojan', 'naive', 'hysteria', 'tuic', 'hysteria2', 'snell', 'mieru', 'mtproto', 'trusttunnel'];

    /** A client's columns: S-UI's and `iranRule` (patches/fui2.patch), every one of which an edit sends. */
    private const COLUMNS = ['id', 'enable', 'name', 'config', 'inbounds', 'links', 'volume', 'expiry', 'down', 'up', 'desc', 'group', 'remark', 'createdAt', 'onlineAt', 'delayStart', 'autoReset', 'resetDays', 'nextReset', 'totalUp', 'totalDown', 'iranRule'];

    /** The panel's inbounds: F-UI lists users on all but the tun. */
    private const INBOUNDS = ['inbounds' => [
        ['id' => 1, 'type' => 'vless', 'tag' => 'vless-443', 'enable' => true, 'tls_id' => 1, 'listen_port' => 443, 'users' => []],
        ['id' => 2, 'type' => 'tun', 'tag' => 'tun-in', 'enable' => true, 'tls_id' => 0],
        ['id' => 3, 'type' => 'mieru', 'tag' => 'mieru-27459', 'enable' => true, 'tls_id' => 0, 'listen_port' => 27459, 'users' => ['sara_2']],
        ['id' => 4, 'type' => 'sudoku', 'tag' => 'sudoku-8080', 'enable' => true, 'tls_id' => 0, 'listen_port' => 8080, 'users' => ['sara_2']],
        ['id' => 5, 'type' => 'trusttunnel', 'tag' => 'tt-8443', 'enable' => true, 'tls_id' => 1, 'listen_port' => 8443, 'users' => []],
        ['id' => 6, 'type' => 'cottendns', 'tag' => 'cottendns-53', 'enable' => true, 'tls_id' => 0, 'listen_port' => 53, 'users' => []],
        ['id' => 7, 'type' => 'soar', 'tag' => 'soar-53', 'enable' => true, 'tls_id' => 0, 'listen_port' => 53, 'users' => []],
        ['id' => 8, 'type' => 'mtproto', 'tag' => 'mtproto-2053', 'enable' => true, 'tls_id' => 0, 'listen_port' => 2053, 'users' => []],
    ]];

    /** S-UI's settings, with F-UI's two. */
    private const SETTINGS = ['webPort' => '2095', 'webPath' => '/app/', 'subPort' => '2096', 'subPath' => '/sub/', 'subDomain' => 'sub.example.com', 'subCertFile' => '/root/cert.pem', 'subKeyFile' => '/root/key.pem', 'subURI' => '', 'fuiIranDomains' => 'none', 'fuiIranIps' => 'none'];

    private FakePanel $panel;

    /** @var list<string> What the provider logged, each line its message and context. */
    private array $logged = [];

    public function testTheConnectionTestTellsFuiFromSuiThenHoldsItsVersionToTheFloor(): void
    {
        foreach (['1.6.10.5', '1.6.11.0', 'v1.7.0', '2.0.0-beta.1'] as $version) {
            $provider = $this->provider();
            $this->panel->ok(self::SETTINGS, ['sys' => ['appVersion' => $version, 'coreVersion' => '1.13.4']]);

            $provider->testConnection();

            self::assertSame(['GET /app/apiv2/settings', 'GET /app/apiv2/status'], $this->panel->calls(), $version);
        }

        foreach (['1.6.10.4' => 'F-UI 1.6.10.4 is older than 1.6.10.5', '1.6.10' => 'F-UI 1.6.10 is older than 1.6.10.5', '' => 'F-UI did not say its version'] as $version => $said) {
            $provider = $this->provider();
            $this->panel->ok(self::SETTINGS, ['sys' => ['appVersion' => $version]]);

            $e = self::failure(static fn() => $provider->testConnection(), $version);
            self::assertInstanceOf(SuiApiException::class, $e);
            self::assertSame($said, $e->panelMessage);
            self::assertStringContainsString("\u{2068}1.6.10.5\u{2069} و بالاتر", $e->hint);
            self::assertStringContainsString('یا نسخه‌اش را نگفت؛ آخرین نسخه را نصب کنید', $e->hint, 'a release is built over under its own number');
        }
    }

    public function testASuiPanelIsRefusedWithoutAskingItsVersion(): void
    {
        $provider = $this->provider();
        $this->panel->ok(array_diff_key(self::SETTINGS, ['fuiIranDomains' => 0, 'fuiIranIps' => 0]));

        $e = self::failure(static fn() => $provider->testConnection(), 'a plain S-UI');

        self::assertInstanceOf(SuiApiException::class, $e);
        self::assertStringContainsString('not F-UI', $e->panelMessage);
        self::assertStringContainsString("«\u{2068}S-UI\u{2069}»", $e->hint, 'which connector to take');
        self::assertStringContainsString('آخرین نسخه آن را نصب کنید', $e->hint, 'or an early build of an F-UI');
        self::assertCount(1, $this->panel->calls());

        // The panel put right meanwhile: its settings are asked afresh, not kept from the test before.
        $this->panel->ok(self::SETTINGS, ['sys' => ['appVersion' => '1.6.10.5']]);
        $provider->testConnection();
        self::assertCount(3, $this->panel->calls());

        // Something else's answer is not read as an S-UI.
        $provider = $this->provider();
        $this->panel->ok(['status' => 'ok']);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->testConnection(), 'something else'));
    }

    public function testTheInboundsAreThoseWithALoginOfEachClientsOwn(): void
    {
        $provider = $this->provider();
        $this->panel->ok(self::INBOUNDS);

        $inbounds = $provider->listInbounds();

        self::assertSame(['1' => 'vless', '3' => 'mieru', '5' => 'trusttunnel', '8' => 'mtproto'], array_column(array_map(static fn($inbound): array => ['key' => $inbound->key, 'protocol' => $inbound->protocol], $inbounds), 'protocol', 'key'), 'no sudoku, cottendns or soar: one key for everyone, which no end of a service takes back');
        self::assertSame(['mieru-27459', 27459, 'none', 1], [$inbounds[1]->tag, $inbounds[1]->port, $inbounds[1]->security, $inbounds[1]->clientCount]);
    }

    public function testANewClientHasCredentialsForFuisProtocolsToo(): void
    {
        $provider = $this->provider();
        $this->panel->ok(
            self::INBOUNDS,
            ['clients' => [['id' => 7, 'name' => SuiPanel::NEW]], 'inbounds' => []],
            ['clients' => [self::row(['name' => SuiPanel::NEW, 'up' => 0, 'down' => 0])]],
            self::SETTINGS,
        );

        $client = $provider->createClient(['3', '8'], new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(30 * 86400), 2, 42, '42 | amir'));

        self::assertSame(['GET /app/apiv2/inbounds', 'POST /app/apiv2/save', 'GET /app/apiv2/clients', 'GET /app/apiv2/settings'], $this->panel->calls());
        $sent = $this->sent(1);
        self::assertSame([], array_diff(array_keys($sent), self::COLUMNS), 'only a client\'s columns');
        self::assertSame([[3, 8], true, 30], [$sent['inbounds'], $sent['delayStart'], $sent['resetDays']]);
        self::assertCredentials($sent['config'], $sent['name']);
        self::assertSame(['amir_1', "https://sub.example.com:2096/sub/{$sent['name']}", null], [$client->name, $client->subscriptionUrl, $client->ipLimit]);
        self::assertSame(30 * 86400, $client->expiry->pendingSeconds());
    }

    public function testEveryClientGetsSecretsOfItsOwn(): void
    {
        $variant = new FuiVariant();
        $first = $variant->credentials('amir_1');
        $second = $variant->credentials('amir_1');

        foreach ([['mieru', 'password'], ['mtproto', 'secret'], ['trusttunnel', 'password'], ['vless', 'uuid']] as [$protocol, $key]) {
            self::assertNotSame($first[$protocol][$key], $second[$protocol][$key], $protocol);
        }
        self::assertNotSame($first['mieru']['password'], $first['trusttunnel']['password']);
        self::assertContains($first['mtproto']['secret'], SuiConfig::secrets($first, 'amir_1'));
    }

    public function testAnInboundWithOneKeyForEveryoneIsNotSoldNothingSent(): void
    {
        foreach (['4', '6', '7', '2', '99'] as $key) {
            $provider = $this->provider();
            $this->panel->ok(self::INBOUNDS);

            $e = self::failure(static fn() => $provider->createClient(['1', $key], new ClientSpec('amir_1')), $key);

            self::assertInstanceOf(SuiApiException::class, $e);
            self::assertStringContainsString("inbound {$key}", $e->panelMessage);
            self::assertStringContainsString('F-UI', $e->hint);
            self::assertFalse($e->mayHaveBeenDone());
            self::assertSame(['GET /app/apiv2/inbounds'], $this->panel->calls());
        }
    }

    /** A column left out is emptied: the client's own Iran routing would fall back to the server's, and restart the core. */
    public function testAChangeKeepsTheClientsOwnIranRoutingAndTheInboundsAnAdminPutItOn(): void
    {
        $row = self::row(['iranRule' => 'direct', 'inbounds' => [3, 6]]);
        $changes = [
            'an update' => [['volume' => 60 * self::GIB, 'expiry' => 0, 'delayStart' => false], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', 60 * self::GIB, Expiry::never()))],
            'a switch' => [['enable' => false], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'a reset' => [['up' => 0, 'down' => 0, 'totalUp' => $row['totalUp'] + $row['up'], 'totalDown' => $row['totalDown'] + $row['down']], static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
            'a new link' => [['name' => SuiPanel::NEW], static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')],
        ];
        foreach ($changes as $change => [$left, $call]) {
            $provider = $this->provider(['subscription_url' => self::SUB]);
            $this->panel->ok(['clients' => [$row]], ['clients' => [$row]], ['clients' => []], ['clients' => [array_replace($row, $left)]], null);

            $call($provider);

            $sent = $this->sent(2);
            self::assertEqualsCanonicalizing(self::COLUMNS, array_keys($sent), $change);
            self::assertSame(['direct', [3, 6]], [$sent['iranRule'], $sent['inbounds']], $change);
        }
    }

    /**
     * A client made as an S-UI's, or through the API since the panel last started, has no login for F-UI's protocols: any
     * change that sends its row gives it those it lacks, and leaves the ones it has.
     */
    public function testAChangeGivesAClientTheLoginsItLacksAndLeavesTheOthers(): void
    {
        $changes = [
            'an update' => [['volume' => 0, 'delayStart' => false], [], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'a switch' => [['enable' => false], [], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'a traffic reset' => [['up' => 0, 'down' => 0], ['totalUp' => 1024 ** 2, 'totalDown' => self::GIB], static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ];
        $cases = [[], ['mieru'], ['mtproto'], ['mieru', 'trusttunnel'], ['mieru', 'mtproto', 'trusttunnel']];
        foreach ($changes as $change => [$changed, $counted, $call]) {
            foreach ($cases as $lacks) {
                $case = $change . ' of a client lacking ' . implode(', ', $lacks);
                $has = array_diff_key(self::credentials(), array_flip($lacks));
                $provider = $this->provider(['subscription_url' => self::SUB]);
                $row = self::row(['config' => $has]);
                $this->panel->ok(['clients' => [$row]], ['clients' => [$row]], ['clients' => []], ['clients' => [array_replace($row, $changed, $counted)]]);

                $call($provider);

                $sent = $this->sent(2);
                self::assertSame(array_replace($row, $changed, ['config' => 0]), array_replace($sent, ['config' => 0]), $case);
                self::assertSame($has, array_diff_key($sent['config'], array_flip($lacks)), "{$case}: what it has, as it was");
                self::assertSame(array_keys($has), array_values(array_diff(array_keys($sent['config']), $lacks)), $case);
                self::assertCount(18, $sent['config'], $case);
                foreach ($lacks as $protocol) {
                    self::assertMatchesRegularExpression($protocol === 'mtproto' ? '/^\{"name":"amir_1","secret":"[0-9a-f]{32}"\}\z/' : '/^\{"username":"amir_1","password":"[0-9A-Za-z]{16}"\}\z/', (string) json_encode($sent['config'][$protocol]), $case);
                }
            }
        }
    }

    /** The panel's start takes a key holding null for a login, and its inbounds skip it: only a change gives such a client one. */
    public function testASetThatIsNullIsOneTheClientLacks(): void
    {
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $config = array_replace(self::credentials(), ['mieru' => null, 'snell' => null]);
        $row = self::row(['config' => $config]);
        $this->panel->ok(['clients' => [$row]], ['clients' => [$row]], ['clients' => []], ['clients' => [array_replace($row, ['enable' => false])]]);

        $provider->setClientEnabled('amir_1', false);

        $sent = $this->sent(2)['config'];
        self::assertSame(['username', 'password'], array_keys($sent['mieru']));
        self::assertSame('amir_1', $sent['mieru']['username']);
        self::assertMatchesRegularExpression('/^[0-9A-Za-z]{16}\z/', $sent['mieru']['password']);
        self::assertSame(array_diff_key($config, ['mieru' => 0]), array_diff_key($sent, ['mieru' => 0]), 'all else as it was, a set of S-UI\'s that is null too');
    }

    public function testANewLinkRenewsFuisSecretsAndGivesAClientFromSuiTheSetsItLacks(): void
    {
        foreach (['its own sets' => self::credentials(), 'an S-UI client\'s' => array_diff_key(self::credentials(), ['mieru' => 0, 'mtproto' => 0, 'trusttunnel' => 0])] as $case => $config) {
            $provider = $this->provider(['subscription_url' => self::SUB]);
            $row = self::row(['name' => self::TAILED, 'config' => $config]);
            $this->panel->ok(['clients' => [$row]], ['clients' => [$row]], ['clients' => []], ['clients' => [self::row(['name' => SuiPanel::NEW])]], null);

            $client = $provider->rotateClientCredentials('amir_1');

            $sent = $this->sent(2);
            self::assertCredentials($sent['config'], $sent['name']);
            foreach ([['mieru', 'password'], ['mtproto', 'secret'], ['trusttunnel', 'password'], ['vless', 'uuid']] as [$protocol, $key]) {
                self::assertNotSame($config[$protocol][$key] ?? null, $sent['config'][$protocol][$key], "{$case}: {$protocol}, or its old link would still connect");
            }
            self::assertSame(self::SUB . "/{$sent['name']}", $client->subscriptionUrl);
            self::assertSame(['u' => self::TAILED], $this->panel->params(4), 'the old name\'s connections closed');
        }
    }

    public function testConfigsAreItsLinksATelegramProxysOpeningInTelegram(): void
    {
        $mieru = 'mierus://amir_1~k3x9p2m7q8wz:Mi3ru-Pass-16chr@s.example?multiplexing=MULTIPLEXING_LOW&port=27459&profile=mieru-27459&protocol=TCP#mieru-27459';
        $trust = 'tt://?AAEBAQlzLmV4YW1wbGUCDnMuZXhhbXBsZTo4NDQz';
        $dns = 'masterdns://c.example.com?encryption=aes-256-gcm&key=0123456789abcdef0123456789abcdef&resolvers=auto#cottendns-53';
        $telegram = 'server=s.example&port=2053&secret=ee' . self::SECRET . '7777772e6578616d706c652e636f6d';
        $local = static fn(string $tag, string $uri): array => ['remark' => $tag, 'type' => 'local', 'uri' => $uri];
        $links = [
            $local('mieru-27459', $mieru),
            $local('tt-8443', $trust),
            $local('mtproto-2053', "https://t.me/proxy?{$telegram}"),
            $local('cottendns-53', $dns),
            $local('soar-53', 'soar://s.example.com?country=ir&pk=abc&resolvers=auto#soar-53'),
            ['remark' => 'page', 'type' => 'external', 'uri' => 'https://t.me/some_channel'],
        ];
        $inbounds = self::INBOUNDS;
        $inbounds['inbounds'][6]['enable'] = false;
        $provider = $this->provider(['subscription_url' => self::SUB]);
        $row = self::row(['links' => $links]);
        $this->panel->ok(['clients' => [$row]], ['clients' => [$row]], $inbounds);

        self::assertSame([$mieru, $trust, "tg://proxy?{$telegram}", $dns], $provider->configsOf('amir_1'), 'an admin may put a client on a DNS tunnel by hand; an inbound switched off gives none; a web address is no config');
    }

    public function testALinkOfAnyOfItsPageFormsFindsItsClient(): void
    {
        $row = self::row(['name' => self::TAILED]);
        foreach (['', '?iran=direct', '?format=json&iran=block', '?format=clash&iran=none', '?format=links'] as $query) {
            $provider = $this->provider(['subscription_url' => self::SUB]);
            $this->panel->ok(['clients' => [$row]], ['clients' => [$row]]);

            self::assertSame('amir_1', $provider->findClientByLink(self::link(self::SUB . '/' . self::TAILED . $query))?->name, $query);
        }

        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(['clients' => [$row]], ['clients' => [$row]]);
        self::assertSame('amir_1', $provider->findClientByLink(self::link('vless://' . self::UUID . '@s.example:443#amir'))?->name, 'a config, by its credentials');

        self::assertNull(ClientLink::find('mierus://amir_1:Mi3ru-Pass-16chr@s.example?port=27459'), 'F-UI\'s own links are none the shop reads yet');
        self::assertNull(ClientLink::find('https://t.me/proxy?server=s.example&port=2053&secret=ee' . self::SECRET), 'a Telegram proxy claims nothing');
    }

    public function testItsFailuresAreSaidInItsName(): void
    {
        $refused = static fn(string $msg): Response => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['success' => false, 'msg' => $msg, 'obj' => null]));

        $provider = $this->provider(['subscription_url' => self::SUB]);
        $this->panel->ok(self::INBOUNDS);
        $this->panel->raw($refused('save: client name "amir_1~k3x9p2m7q8wz" is already in use'));
        $e = self::failure(static fn() => $provider->createClient(['1'], new ClientSpec('amir_1')), 'a name taken');
        self::assertInstanceOf(SuiApiException::class, $e);
        self::assertSame(409, $e->httpStatus);
        self::assertStringContainsString('F-UI', $e->getMessage());
        self::assertStringNotContainsString('S-UI', $e->getMessage());

        $provider = $this->provider();
        $this->panel->ok(['clients' => []]);
        $e = self::failure(static fn() => $provider->setClientEnabled('amir_1', false), 'no such client');
        self::assertInstanceOf(NotFoundException::class, $e);
        self::assertStringContainsString('F-UI has no client', $e->getMessage());

        $provider = $this->provider();
        $this->panel->raw($refused(': invalid token'));
        self::assertInstanceOf(AuthenticationException::class, self::failure(static fn() => $provider->testConnection(), 'a token refused'));

        foreach ([403 => 'F-UI', 404 => '1.6.10.5'] as $status => $word) {
            $provider = $this->provider();
            $this->panel->raw(new Response($status));
            $e = self::failure(static fn() => $provider->testConnection(), (string) $status);
            self::assertInstanceOf(UnexpectedResponseException::class, $e);
            self::assertStringContainsString($word, $e->hint);
            self::assertStringNotContainsString('%s', $e->hint);
        }

        $provider = $this->provider(['subscription_url' => self::SUB]);
        $row = self::row();
        $this->panel->ok(['clients' => [$row]], ['clients' => [$row]], ['clients' => []], ['clients' => [self::row(['name' => SuiPanel::NEW])]]);
        $this->panel->raw($refused('closeSessions: core is not running'));
        $provider->rotateClientCredentials('amir_1');
        self::assertStringContainsString('"panel":"F-UI"', $this->logged[0] ?? '');
    }

    public function testASignInLockedIsSaidInItsName(): void
    {
        $this->app();
        $this->panel = new FakePanel();
        $server = new Server(['name' => 'FU', 'driver' => 'f-ui', 'base_url' => 'https://s.example:2095/app', 'username' => 'admin', 'password' => 'pw']);
        $provider = (new FuiDriver())->connect($server, new PanelHttp($this->panel->client(), $this->logger()));
        $this->panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"msg":": too many failed attempts","obj":null}'));

        $e = self::failure(static fn() => $provider->testConnection(), 'locked');

        self::assertInstanceOf(AuthenticationException::class, $e);
        self::assertSame(['POST /app/api/login'], $this->panel->calls());
        self::assertStringStartsWith('F-UI', $e->hint);
    }

    public function testEveryHintIsPlainPersian(): void
    {
        $variant = new FuiVariant();
        $refused = static function (array $settings) use ($variant): string {
            $e = self::failure(static fn() => $variant->check(static fn(): string => '1.6.10.4', static fn(): array => $settings), 'refused');
            self::assertInstanceOf(SuiApiException::class, $e);

            return $e->hint;
        };
        foreach ([$refused([]), $refused(self::SETTINGS), SuiApiException::notKept('edit', 'F-UI')->hint, SuiApiException::missingInbound('4', 'F-UI')->hint] as $hint) {
            self::assertStringContainsString('F-UI', $hint);
            self::assertStringNotContainsString('%s', $hint);
            self::assertSame(0, preg_match('/[\x{064B}-\x{0652}\x{0654}\x{0670}\x{06C0}\x{06C2}\x{064A}\x{0643}]/u', $hint), $hint);
        }
    }

    /** Each write, met by every failure, is sent once and says whether the panel may have done it. */
    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $client = [['clients' => [self::row()]], ['clients' => [self::row()]]];
        $writes = [
            'create' => [[self::INBOUNDS], static fn(ProviderInterface $p) => $p->createClient(['3'], new ClientSpec('amir_1'))],
            'update' => [$client, static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'new link' => [$client, static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')],
            'switch' => [$client, static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'delete' => [$client, static fn(ProviderInterface $p) => $p->deleteClient('amir_1')],
            'reset' => [$client, static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ];
        foreach ($writes as $write => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $provider = $this->provider(['subscription_url' => self::SUB]);
                $this->panel->ok(...$before);
                PanelFailures::queue($this->panel, $failure);

                $e = self::failure(static fn() => $call($provider), "{$write}: {$case}");
                self::assertSame($mayHave, $e->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertCount(count($before) + 1, $this->panel->calls(), "{$write}: {$case}: sent once");
            }
        }
    }

    /** A service's life on a panel that keeps what it is sent, by actions of F-UI's API alone. */
    public function testAServiceLivesFromItsSaleToItsEnd(): void
    {
        $this->app();
        $keeping = new KeepingPanel(self::SETTINGS, self::INBOUNDS['inbounds']);
        $server = new Server(['name' => 'FU', 'driver' => 'f-ui', 'base_url' => 'https://s.example:2095/app', 'api_token' => self::TOKEN]);
        $provider = (new FuiDriver())->connect($server, new PanelHttp(self::clientOf($keeping), $this->logger()));

        $made = $provider->createClient(['3', '5', '8'], new ClientSpec('amir_1', 10 * self::GIB, Expiry::afterFirstUse(3600), telegramId: 42));
        self::assertSame(86400, $made->expiry->pendingSeconds(), 'an hour is F-UI\'s whole day');
        $keeping->row = array_replace($keeping->row ?? [], ['iranRule' => 'block', 'up' => 5, 'down' => 7]);

        self::assertSame([5, 7], [$provider->findClient('amir_1')?->uploadBytes, $provider->findClient('amir_1')->downloadBytes]);
        $moved = $provider->rotateClientCredentials('amir_1');
        self::assertNotSame($made->subscriptionUrl, $moved->subscriptionUrl);
        $deadline = new \DateTimeImmutable('2030-01-01 00:00:00 UTC');
        self::assertEquals($deadline, $provider->updateClient(new ClientSpec('amir_1', 20 * self::GIB, Expiry::at($deadline)))->expiry->deadline());
        $provider->resetClientTraffic('amir_1');
        self::assertSame(0, $provider->findClient('amir_1')?->downloadBytes);
        $provider->setClientEnabled('amir_1', false);
        self::assertFalse($provider->findClient('amir_1')?->enabled);
        self::assertSame(['block', [3, 5, 8]], [$keeping->row['iranRule'], $keeping->row['inbounds']]);
        $provider->deleteClient('amir_1');
        self::assertNull($keeping->row);

        self::assertSame(['new', 'edit', 'edit', 'edit', 'edit', 'del'], array_column($keeping->saves, 'action'));
        self::assertEqualsCanonicalizing(['GET /app/apiv2/inbounds', 'GET /app/apiv2/clients', 'GET /app/apiv2/settings', 'POST /app/apiv2/save', 'POST /app/apiv2/closeSessions'], array_values(array_unique($keeping->calls)), 'never the reset of every client');
    }

    /** The 18 credential sets, F-UI's three as its own page makes them, each with the client's name on the panel. */
    private static function assertCredentials(mixed $config, string $name): void
    {
        self::assertIsArray($config);
        self::assertEqualsCanonicalizing(self::PROTOCOLS, array_keys($config));
        self::assertMatchesRegularExpression('/^amir_1~[a-z0-9]{12}\z/', $name);
        foreach ($config as $protocol => $set) {
            self::assertSame($name, $set['name'] ?? $set['username'] ?? null, $protocol);
        }
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\z/', $config['mtproto']['secret'], 'or F-UI refuses the save');
        self::assertSame(['name', 'secret'], array_keys($config['mtproto']));
        foreach (['mieru', 'trusttunnel'] as $protocol) {
            self::assertSame(['username', 'password'], array_keys($config[$protocol]));
            self::assertMatchesRegularExpression('/^[0-9A-Za-z]{16}\z/', $config[$protocol]['password'], $protocol);
        }
    }

    /** @param array<string, mixed> $meta */
    private function provider(array $meta = []): ProviderInterface
    {
        $this->app(); // registers the encrypter the Server casts need

        $this->panel = new FakePanel();
        $this->logged = [];
        $server = new Server(['name' => 'FU', 'driver' => 'f-ui', 'base_url' => 'https://s.example:2095/app', 'api_token' => self::TOKEN, 'meta' => $meta]);

        return (new FuiDriver())->connect($server, new PanelHttp((new SuiPanel($this->panel))->client(), $this->logger()));
    }

    private static function clientOf(KeepingPanel $panel): ClientInterface
    {
        return new Client(['handler' => HandlerStack::create($panel)]);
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
     * A client as F-UI reads one by id: every column, its config and links; its term waiting 30 days.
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
            'inbounds' => [3, 8],
            'links' => [],
            'volume' => 30 * self::GIB,
            'expiry' => 0,
            'down' => self::GIB,
            'up' => 1024 ** 2,
            'desc' => '42 | amir',
            'group' => '',
            'remark' => '',
            'createdAt' => 1764000000,
            'onlineAt' => 1764500000,
            'delayStart' => true,
            'autoReset' => false,
            'resetDays' => 30,
            'nextReset' => 0,
            'totalUp' => 0,
            'totalDown' => 0,
            'iranRule' => '',
        ];
    }

    /** @return array<string, array<string, string|int>> */
    private static function credentials(): array
    {
        return array_replace((new FuiVariant())->credentials('amir_1'), [
            'vless' => ['name' => 'amir_1', 'uuid' => self::UUID, 'flow' => ''],
            'mieru' => ['username' => 'amir_1', 'password' => 'Mi3ru-Pass-16chr'],
            'mtproto' => ['name' => 'amir_1', 'secret' => self::SECRET],
            'trusttunnel' => ['username' => 'amir_1', 'password' => 'Tru5t-Pass-16chr'],
        ]);
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in {$text}.");
    }
}
