<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\WgDashboard;

use App\Core\Scheduling\Budget;
use App\Core\Support\Sleeper;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardApiException;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardClient;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardProvider;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\PanelFailures;

/**
 * The generic ProviderInterface on a WGDashboard that behaves as its source does (FakeDashboard): peers found by a name
 * the panel does not keep unique; a quota and an end held by the panel's jobs, and kept in the peer's notes for when
 * those are gone; the panel's own clock; changes of several writes that break off at each of them; and peers that are
 * shut out, which no route of the panel changes.
 */
final class WgDashboardProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const NOW = '2026-12-28 12:00:00';
    private const GIB = 1024 ** 3;
    private const DAY = 86400;

    private FakeDashboard $panel;

    /**
     * The pauses the provider made last took before it asked again.
     *
     * @var \ArrayObject<int, int>
     */
    private \ArrayObject $pauses;

    /**
     * What was logged, as "level: message" with its context in place.
     *
     * @var \ArrayObject<int, string>
     */
    private \ArrayObject $logged;

    private LoggerInterface $log;

    protected function setUp(): void
    {
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
        $this->panel = new FakeDashboard();
        $this->pauses = new \ArrayObject();
        $this->logged = new \ArrayObject();
        $this->log = new class ($this->logged) extends AbstractLogger {
            /** @param \ArrayObject<int, string> $logged */
            public function __construct(private readonly \ArrayObject $logged) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $words = [];
                foreach ($context as $key => $value) {
                    $words['{' . $key . '}'] = is_scalar($value) ? (string) $value : '';
                }
                $this->logged->append((is_string($level) ? $level : '') . ': ' . strtr((string) $message, $words));
            }
        };
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Budget::setTestNow(null);
    }

    // --- the connection --------------------------------------------------------------------------------------------

    public function testTheConnectionTestProvesTheKeyTheVersionAndSomethingToSell(): void
    {
        foreach (['v4.3.5', '4.3.5', 'v4.3.6', 'v4.10.0', 'v4.3.5.1', 'v5.0'] as $version) {
            $this->panel->version = $version;
            $this->panel->forget();
            $this->provider()->testConnection();
            self::assertSame(['GET getDashboardVersion', 'GET getWireguardConfigurations', 'GET getDashboardConfiguration'], $this->panel->calls(), $version);
        }
        foreach (['v4.3.4', 'v4.2.5', 'v3.0', 'dev', ''] as $version) {
            $this->panel->version = $version;
            $failure = self::failure(fn() => $this->provider()->testConnection(), $version);
            self::assertInstanceOf(WgDashboardApiException::class, $failure);
            self::assertTrue($failure->unavailable(), "{$version}: nothing is sold on it");
            self::assertStringContainsString(WgDashboardClient::FLOOR, $failure->hint);
            self::assertStringContainsString('ایراد امنیتی', $failure->hint, 'why');
        }

        $this->panel->version = 'v4.3.5';
        $this->panel->configurations = [];
        $failure = self::failure(fn() => $this->provider()->testConnection());
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('Configuration', $failure->hint);
        self::assertFalse($failure->unavailable());
    }

    public function testAWrongKeyAndAPanelThatTakesNoneAreToldApart(): void
    {
        $failure = self::failure(fn() => $this->provider(str_repeat('a', 43))->testConnection());
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Token, $failure->failure);
        self::assertStringContainsString('Never Expire', $failure->hint);
        self::assertStringNotContainsString('خاموش است', $failure->hint);

        // Its version is told to a stranger, so the first answer is no proof of the key.
        $this->panel->takesKeys = false;
        $failure = self::failure(fn() => $this->provider()->testConnection());
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertStringContainsString('خاموش است', $failure->hint);
    }

    public function testAnotherPanelsJsonIsNoConnection(): void
    {
        foreach (['GET getDashboardVersion', 'GET getWireguardConfigurations', 'GET getDashboardConfiguration'] as $call) {
            foreach ([['status' => 'ok'], ['success' => true], [['id' => 1]], ['status' => true, 'message' => null, 'data' => null], ['status' => true, 'data' => ['a' => 1]], ['status' => true, 'data' => [['id' => 1]]]] as $body) {
                $this->panel->failing($call, FakeDashboard::json(200, $body));
                $failure = self::failure(fn() => $this->provider()->testConnection());
                self::assertInstanceOf(UnexpectedResponseException::class, $failure);
                self::assertSame(WgDashboardClient::HINT_NOT_API, $failure->hint);
            }
        }
    }

    public function testTheHostsReadings(): void
    {
        $this->panel->put('amir_1', ['status' => 'running']);
        $status = $this->provider()->status();

        self::assertSame([12.5, 2, 8, 30, 100, 1], [$status->cpuPercent, $status->memoryUsedBytes, $status->memoryTotalBytes, $status->diskUsedBytes, $status->diskTotalBytes, $status->connections]);
        self::assertSame([CoreState::Running, 'WGDashboard', 'v4.3.5'], [$status->coreState, $status->coreName, $status->coreVersion]);

        $this->panel->configurations['wg0']['Status'] = false;
        self::assertSame(CoreState::Stopped, $this->provider()->status()->coreState);

        $this->panel->failing('GET systemStatus', FakeDashboard::json(200, ['status' => true, 'data' => ['a' => 1]]));
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->provider()->status()));
    }

    public function testConfigurationsAreWhatAPlanPicksFrom(): void
    {
        $this->panel->configurations['wg1'] = ['Protocol' => 'wg', 'Status' => false, 'Info' => ['Description' => ' Germany ']];
        $this->panel->put('amir_1');
        [$wg, $down] = $this->provider()->listInbounds();

        self::assertSame(['wg0', 'wg0 (WireGuard)', 'wireguard', true, 51820, 1], [$wg->key, $wg->remark, $wg->protocol, $wg->enabled, $wg->port, $wg->clientCount]);
        self::assertSame(['wg1', 'Germany (wg1, WireGuard)', false], [$down->key, $down->remark, $down->enabled]);
    }

    /** The panel loses the jobs of an AmneziaWG tunnel's peers, and may give a new one an address already sold. */
    public function testAnAmneziaTunnelIsListedOffAndSoldOnByNothing(): void
    {
        $this->panel->configurations['awg0'] = ['Protocol' => 'awg'] + $this->panel->configurations['wg0'];
        [, $awg] = $this->provider()->listInbounds();
        self::assertSame(['awg0', false, 'amneziawg'], [$awg->key, $awg->enabled, $awg->protocol]);
        self::assertStringContainsString('فروخته نمی‌شود', $awg->remark);
        $this->provider()->testConnection();

        $this->panel->forget();
        $failure = self::failure(fn() => $this->provider()->createClient(['awg0'], new ClientSpec('amir_1')));
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('WireGuard', $failure->hint);
        self::assertSame([false, []], [$failure->mayHaveBeenDone(), $this->panel->writes()]);

        // A peer there is no client: its list may be half empty as it is read.
        $this->panel->put('sara', configuration: 'awg0');
        self::assertNull($this->provider()->findClient('sara'));

        unset($this->panel->configurations['wg0']);
        $failure = self::failure(fn() => $this->provider()->testConnection());
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('AmneziaWG', $failure->hint);
        self::assertFalse($failure->unavailable());
    }

    /** One tunnel nobody outside reaches is no reason to refuse the others. */
    public function testATunnelWhoseFilesConnectNobodyIsListedOffAndRefusedOnlyWhenThereIsNoOther(): void
    {
        $inside = ['10.0.0.5', '10.0.0.5:51820', '192.168.1.2', '127.0.0.1', '169.254.1.1', '100.64.0.1', '100.127.255.254:51820', 'localhost', '', 'fd00::1', '[::1]', '[fe80::1]:51820'];
        $outside = ['8.8.8.8', '8.8.8.8:51820', '100.63.255.255', '100.128.0.1', 'vpn.example.com', 'vpn.local:51820', '2a01:4f8::1'];
        foreach ([...array_fill_keys($inside, false), ...array_fill_keys($outside, true)] as $endpoint => $sells) {
            $this->panel->endpoint = (string) $endpoint;
            self::assertSame($sells, $this->provider()->listInbounds()[0]->enabled, (string) $endpoint);
        }

        $this->panel->endpoint = '10.0.0.5';
        $failure = self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1')));
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('Peer Remote Endpoint', $failure->hint);
        self::assertSame([false, []], [$failure->mayHaveBeenDone(), $this->panel->writes()], 'it was public when the server was saved');
        $failure = self::failure(fn() => $this->provider()->testConnection());
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('Peer Remote Endpoint', $failure->hint);

        // A tunnel's own address goes before the panel's.
        $this->panel->configurations['wg1'] = ['Protocol' => 'wg', 'Status' => true, 'Info' => ['Description' => '', 'OverridePeerSettings' => ['PeerRemoteEndpoint' => '8.8.8.8']]];
        $this->provider()->testConnection();
        [$off, $on] = $this->provider()->listInbounds();
        self::assertSame([false, true], [$off->enabled, $on->enabled]);
        self::assertStringContainsString('آدرس اتصال داخلی', $off->remark);
        self::assertSame('wg1 (WireGuard)', $on->remark);
    }

    /** The panel makes a peer with these and then refuses every change of it, so no sale would ever be finished. */
    public function testATunnelWhosePeersThePanelWillNotChangeIsListedOff(): void
    {
        $cases = ['MTU' => ['peer_mtu', '1500'], 'Endpoint Allowed IPs' => ['peer_endpoint_allowed_ip', '']];
        foreach ($cases as $names => [$setting, $value]) {
            $this->panel = new FakeDashboard();
            $this->panel->defaults[$setting] = $value;
            [$tunnel] = $this->provider()->listInbounds();
            self::assertFalse($tunnel->enabled);
            self::assertStringContainsString($names, $tunnel->remark);
            $failure = self::failure(fn() => $this->provider()->testConnection());
            self::assertInstanceOf(WgDashboardApiException::class, $failure);
            self::assertStringContainsString($names, $failure->hint);

            // A sale before the shop read its inbounds again: refused by what the panel says now, and nothing is made.
            $failure = self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', self::GIB)));
            self::assertInstanceOf(WgDashboardApiException::class, $failure);
            self::assertStringContainsString($names, $failure->hint);
            self::assertSame([false, []], [$failure->mayHaveBeenDone(), $this->panel->writes()]);
        }

        // Its check of the DNS refuses nothing, a blank one neither (ValidateDNSAddress() answers a pair).
        $this->panel = new FakeDashboard();
        $this->panel->defaults['peer_global_dns'] = '';
        $this->provider()->testConnection();
        self::assertTrue($this->provider()->createClient(['wg0'], new ClientSpec('amir_1'))->enabled);
    }

    public function testThereIsNoLinkAndNoNewKey(): void
    {
        self::assertFalse($this->provider()->servesSubscriptions());
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(fn() => $this->provider()->rotateClientCredentials('amir_1')));
        self::assertNull($this->provider()->findClientByLink(ClientLink::find('vless://3f0c1a52-9d1e-4c55-8a7b-0123456789ab@vpn.test:443') ?? self::fail('no link')));
        self::assertSame([], $this->panel->calls());
    }

    // --- making a client ------------------------------------------------------------------------------------------

    public function testAClientIsAPeerWithAJobForItsQuotaAndOneForItsEndAndBothInItsNotes(): void
    {
        $client = $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', 30 * self::GIB, self::at('2027-01-23 12:00:00'), 2, 42, "42 | amir\nsecond line"));

        self::assertSame(['GET getWireguardConfigurations', 'GET getDashboardConfiguration', 'GET getWireguardConfigurationInfo', 'POST addPeers', 'POST PeerScheduleJob', 'POST PeerScheduleJob', 'POST updatePeerSettings', 'GET getWireguardConfigurationInfo'], $this->panel->calls(), 'the clock is measured by the first job, so the second is right at once');
        self::assertSame([['total_data', '30'], ['date', '2027-01-23 12:00:00']], $this->jobs());
        self::assertMatchesRegularExpression('/^\[shop:1 quota=32212254720 end=2027-01-23T12:00:00Z until=2027-01-23T12:00:00 jobs=[0-9a-f]{16},[0-9a-f]{16} state=on\] 42 \| amir second line\z/', $this->notes(), 'one line: the panel edits notes in a field of one');
        self::assertSame(['amir_1', true, 30 * self::GIB, 0, null, null], [$client->name, $client->enabled, $client->totalBytes, $client->usedBytes(), $client->ipLimit, $client->subscriptionUrl]);
        self::assertSame('2027-01-23T12:00:00+00:00', $client->expiry->deadline()?->format('c'));
        self::assertArrayNotHasKey('allowed_ips', $this->panel->sent('POST addPeers'), 'the panel picks the address');
        self::assertArrayNotHasKey('private_key', $this->panel->sent('POST addPeers'), '… and makes the keys');
    }

    public function testAnEndlessClientWithoutAQuotaHasNoJobs(): void
    {
        $client = $this->provider()->createClient(['wg0'], new ClientSpec('amir_1'));

        self::assertSame([], $this->jobs());
        self::assertSame('[shop:1 quota=0 end=never until=- jobs=-,- state=on]', $this->notes());
        self::assertSame([true, 0, null, null], [$client->enabled, $client->totalBytes, $client->expiry->deadline(), $client->expiry->pendingSeconds()]);
    }

    public function testATermFromTheFirstConnectionIsADeadlineThatFarFromNow(): void
    {
        $client = $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', expiry: Expiry::afterFirstUse(30 * self::DAY)));

        self::assertSame('2027-01-27T12:00:00+00:00', $client->expiry->deadline()?->format('c'));
        self::assertNull($client->expiry->pendingSeconds());
    }

    public function testOneMadeSwitchedOffOrEndedAlreadyIsShutOutAndHeldByNoJob(): void
    {
        $off = $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', self::GIB, self::at('2027-01-23 12:00:00'), enabled: false));
        self::assertSame(['POST addPeers', 'POST restrictPeers'], $this->panel->writes());
        self::assertSame([false, self::GIB, '2027-01-23'], [$off->enabled, $off->totalBytes, $off->expiry->deadline()?->format('Y-m-d')]);

        $ended = $this->provider()->createClient(['wg0'], new ClientSpec('sara', self::GIB, self::at('2026-12-28 11:59:59')));
        self::assertTrue($ended->enabled, 'on, and its numbers say it ended');
        self::assertCount(2, $this->panel->restricted['wg0']);
        self::assertSame([], $this->panel->jobs);
    }

    public function testATakenNameIsRefusedBeforeAnythingIsSentWhereverThePeerIs(): void
    {
        $this->panel->configurations['wg1'] = $this->panel->configurations['wg0'];
        $places = ['in' => ['wg0', false], 'shut out' => ['wg0', true], 'in another tunnel' => ['wg1', false]];
        foreach ($places as $case => [$configuration, $restricted]) {
            $this->panel->peers = $this->panel->restricted = [];
            $this->panel->put('amir_1', configuration: $configuration, restricted: $restricted);
            $failure = self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1')), $case);
            self::assertInstanceOf(WgDashboardApiException::class, $failure);
            self::assertSame([409, false], [$failure->httpStatus, $failure->mayHaveBeenDone()], $case);
        }
        $this->panel->put('amir_10');
        $this->panel->put('AMIR_2');
        $this->provider()->createClient(['wg0'], new ClientSpec('amir_2'));
        self::assertSame(1, count(array_keys($this->panel->writes(), 'POST addPeers', true)));
    }

    public function testATunnelThatIsGoneIsRefusedBeforeAnythingIsSent(): void
    {
        $failure = self::failure(fn() => $this->provider()->createClient(['wg9'], new ClientSpec('amir_1')));
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('اینباندهای این سرور', $failure->hint);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame([], $this->panel->writes());

        foreach ([[], ['wg0', 'wg1']] as $keys) {
            $refused = false;
            try {
                $this->provider()->createClient($keys, new ClientSpec('amir_1'));
            } catch (\InvalidArgumentException) {
                $refused = true;
            }
            self::assertTrue($refused, 'one configuration, no more, no fewer');
        }
    }

    public function testATunnelWithoutAFreeAddressSaysSo(): void
    {
        $this->panel->failing('POST addPeers', FakeDashboard::said('Allowed IPs entry format is incorrect'));
        $failure = self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1')));
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('Address', $failure->hint);
        self::assertFalse($failure->mayHaveBeenDone());
    }

    /** Two requests of the panel's may pick one address: the later takes it, and the earlier's row says "N/A". */
    public function testAClientMadeAtTheSameMomentAsAnotherOnOneAddressIsTakenBack(): void
    {
        $clash = static function (string $address, string $others): \Closure {
            return static function (FakeDashboard $panel, string $call) use ($address, $others): void {
                if ($call === 'POST updatePeerSettings') {
                    $id = (string) array_key_last($panel->peers['wg0']);
                    $panel->put('sara', ['allowed_ip' => $others]);
                    $panel->meanwhile = static function (FakeDashboard $panel, string $call) use ($id, $address): void {
                        if (str_starts_with($call, 'GET') && isset($panel->peers['wg0'][$id])) {
                            $panel->peers['wg0'][$id]['allowed_ip'] = $address;
                        }
                    };
                }
            };
        };
        foreach (['shared' => $clash('10.8.0.9/32, fd00::9/128', 'fd00::9/128'), 'lost' => $clash('N/A', '10.8.0.9/32')] as $case => $meanwhile) {
            $this->panel = new FakeDashboard();
            $this->panel->meanwhile = $meanwhile;
            $failure = self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', self::GIB)), $case);

            self::assertInstanceOf(WgDashboardApiException::class, $failure);
            self::assertNotSame(409, $failure->httpStatus, 'its name is not taken');
            self::assertFalse($failure->mayHaveBeenDone(), "{$case}: nothing of it is left");
            self::assertSame(['sara'], array_values(array_column($this->panel->peers['wg0'], 'name')));
            self::assertSame([], $this->panel->jobs);
        }
    }

    public function testAClientMadeAtTheSameMomentAsAnotherByItsNameIsTakenBack(): void
    {
        foreach (['wg0', 'wg1'] as $configuration) {
            $this->panel = new FakeDashboard();
            $this->panel->configurations['wg1'] = $this->panel->configurations['wg0'];
            $this->panel->meanwhile = static function (FakeDashboard $panel, string $call) use ($configuration): void {
                if ($call === 'POST addPeers') {
                    $panel->put('amir_1', configuration: $configuration);
                }
            };
            $failure = self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1')), $configuration);
            self::assertInstanceOf(WgDashboardApiException::class, $failure);
            self::assertSame([409, false], [$failure->httpStatus, $failure->mayHaveBeenDone()]);
            self::assertCount(1, $this->panel->peers[$configuration], 'the other\'s stays');
        }
    }

    /** Whatever fails once the peer is there: it is deleted, or — where that fails too — it reads as no finished sale. */
    public function testANewClientWhoseMakingBreaksOffIsTakenBack(): void
    {
        $spec = new ClientSpec('amir_1', self::GIB, self::at('2027-01-23 12:00:00'));
        foreach (['POST PeerScheduleJob', 'POST updatePeerSettings'] as $call) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                foreach ([false, true] as $done) {
                    $this->panel = new FakeDashboard();
                    $this->panel->failing($call, $failure, $done);
                    self::assertFalse(self::failure(fn() => $this->provider()->createClient(['wg0'], $spec), "{$call}: {$case}")->mayHaveBeenDone(), "{$call}: {$case}");
                    self::assertSame([[], []], [$this->panel->peers['wg0'], $this->panel->jobs], "{$call}: {$case}");
                }
            }

            $this->panel = new FakeDashboard();
            $this->panel->failing($call, PanelFailures::curl(PanelFailures::TIMEOUT));
            $this->panel->failing('POST deletePeers', PanelFailures::curl(PanelFailures::TIMEOUT));
            self::assertTrue(self::failure(fn() => $this->provider()->createClient(['wg0'], $spec), $call)->mayHaveBeenDone(), 'it is there still');
            $left = $this->read();
            self::assertSame([false, self::GIB, '2027-01-23'], [$left->enabled, $left->totalBytes, $left->expiry->deadline()?->format('Y-m-d')], 'switched otherwise than asked, so the shop takes it back; never one without limits');
        }

        // The same of a peer whose making gave no answer at all.
        $this->panel = new FakeDashboard();
        $this->panel->failing('POST addPeers', PanelFailures::curl(PanelFailures::TIMEOUT), done: true);
        self::assertTrue(self::failure(fn() => $this->provider()->createClient(['wg0'], $spec))->mayHaveBeenDone());
        self::assertFalse($this->read()->enabled);

        // One to be switched off that never was shut out reads as on, which is not what was asked either.
        $this->panel = new FakeDashboard();
        $this->panel->failing('POST restrictPeers', PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panel->failing('POST deletePeers', PanelFailures::curl(PanelFailures::TIMEOUT));
        self::assertTrue(self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', enabled: false)))->mayHaveBeenDone());
        self::assertTrue($this->read()->enabled);

        // Shut out, and its answer lost: the panel deletes none that is, so it is let in for that.
        $this->panel = new FakeDashboard();
        $this->panel->failing('POST restrictPeers', PanelFailures::curl(PanelFailures::TIMEOUT), done: true);
        self::assertFalse(self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', enabled: false)))->mayHaveBeenDone());
        self::assertSame([[], []], [$this->panel->peers['wg0'], $this->panel->restricted['wg0']]);
    }

    /** The panel writes its row, then its tunnel, and undoes neither: the row is listed some seconds later. */
    public function testAPeerThePanelBrokeOffMakingIsSweptOnceItShows(): void
    {
        $broke = FakeDashboard::said('Internal server error');
        $this->panel->failing('POST addPeers', $broke, done: true);
        self::assertFalse(self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1')))->mayHaveBeenDone());
        self::assertSame(['POST addPeers', 'POST deletePeers'], $this->panel->writes());
        self::assertSame([], $this->panel->peers['wg0']);
        self::assertCount(3, $this->pauses);

        $this->panel->failing('POST addPeers', $broke, done: true);
        $this->panel->failing('POST deletePeers', FakeDashboard::fault());
        self::assertTrue(self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1')))->mayHaveBeenDone());

        // Its tunnel is down, so the row shows once that is up: it may be there, and then it is no finished sale.
        $this->panel = new FakeDashboard();
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
            if ($call === 'POST addPeers') {
                $panel->configurations['wg0']['Status'] = false;
            }
        };
        $this->panel->failing('POST addPeers', $broke, done: true);
        self::assertTrue(self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1')))->mayHaveBeenDone());
        $this->panel->configurations['wg0']['Status'] = true;
        $this->panel->pass(10_000_000);
        self::assertFalse($this->read()->enabled);
    }

    /** Somebody made a peer by the same name in those seconds: it is not the shop's to delete. */
    public function testOnlyThePeerThisCallMadeIsSwept(): void
    {
        $this->panel->failing('POST addPeers', FakeDashboard::said('Internal server error'), done: true);
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
            if ($call === 'POST addPeers') {
                $panel->meanwhile = static function (FakeDashboard $panel): void {
                    $panel->meanwhile = null;
                    $panel->put('amir_1', ['notes' => '[shop:1 quota=5 end=never until=- jobs=-,- state=on]']);
                };
            }
        };
        self::assertFalse(self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', self::GIB)))->mayHaveBeenDone());
        self::assertSame(['[shop:1 quota=5 end=never until=- jobs=-,- state=on]'], array_values(array_column($this->panel->peers['wg0'], 'notes')));
    }

    // --- the panel's clock ----------------------------------------------------------------------------------------

    public function testAnEndIsWrittenByTheHostsOwnClockAndReadBackAsItWasSold(): void
    {
        foreach ([0, 3600, 12600, -18000, 20700, 32400] as $offset) {
            $this->panel = new FakeDashboard();
            $this->panel->offset = $offset;
            // Without a quota nothing measures the clock before: the first try is put right.
            $client = $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', expiry: self::at('2027-01-23 12:00:00')));

            self::assertSame([['date', gmdate('Y-m-d H:i:s', self::at('2027-01-23 12:00:00')->deadline()?->getTimestamp() + $offset)]], $this->jobs(), (string) $offset);
            self::assertContains('PUT PeerScheduleJob', $this->panel->calls());
            self::assertSame('2027-01-23 12:00:00', $client->expiry->deadline()?->format('Y-m-d H:i:s'));
        }
    }

    /** The clock is known for as long as the client lives, and measured again by every job all the same. */
    public function testAClockThatChangedIsPutRight(): void
    {
        $provider = $this->provider();
        $spec = static fn(string $name): ClientSpec => new ClientSpec($name, expiry: self::at('2027-01-23 12:00:00'));
        $provider->createClient(['wg0'], $spec('a'));
        $this->panel->forget();
        $provider->createClient(['wg0'], $spec('b'));
        self::assertNotContains('PUT PeerScheduleJob', $this->panel->calls());

        $this->panel->offset = 12600;
        $provider->createClient(['wg0'], $spec('c'));
        self::assertSame('2027-01-23 15:30:00', $this->jobs()[2][1]);
    }

    /** The answer's own `Date` says when it was: a shop's clock that is wrong does not move the panel's. */
    public function testTheClockIsMeasuredAgainstTheAnswersOwnDate(): void
    {
        Carbon::setTestNow(new Carbon('2026-12-28 12:40:00', 'UTC'));
        $made = static fn(string $id): Response => FakeDashboard::json(200, ['status' => true, 'data' => [['JobID' => $id, 'Value' => '1', 'CreationDate' => '2026-12-28 13:00:02']]])->withHeader('Date', 'Mon, 28 Dec 2026 12:00:01 GMT');
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call) use ($made): void {
            $request = $panel->requests[array_key_last($panel->requests)];
            $body = json_decode((string) $request->getBody(), true);
            if ($call === 'POST PeerScheduleJob' && is_array($body) && $body['Field'] === 'total_data' && is_string($body['JobID'])) {
                $panel->failing($call, $made($body['JobID']), done: true);
            }
        };
        $this->panel->offset = 1200; // what the shop's clock alone would make of the panel's hour
        $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', self::GIB, self::at('2027-01-23 12:00:00')));

        self::assertSame('2027-01-23 13:00:00', self::text($this->panel->requests[5]->getBody(), 'Value'));
    }

    /** A host whose clock is ahead would end everyone early: its ends are written later by as much. One behind ends late. */
    public function testAHostWhoseClockIsWrongEndsNobodyEarly(): void
    {
        foreach ([0 => '15:30:00', 170 => '15:30:00', 1201 => '15:55:00', 7200 => '17:30:00', -7200 => '15:30:00'] as $wrongBy => $time) {
            $this->panel = new FakeDashboard();
            $this->panel->offset = 12600;
            $this->panel->wrongBy = $wrongBy;
            $client = $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', expiry: self::at('2027-01-23 12:00:00')));
            self::assertSame([['date', "2027-01-23 {$time}"]], $this->jobs(), "{$wrongBy} seconds");
            self::assertSame('2027-01-23 12:00:00', $client->expiry->deadline()?->format('Y-m-d H:i:s'));
            self::assertCount(abs($wrongBy) > 180 ? 1 : 0, $this->logged, 'once, either way');
            self::assertStringContainsString(match (true) {
                abs($wrongBy) <= 180 => '',
                $wrongBy > 0 => "{$wrongBy} seconds ahead",
                default => abs($wrongBy) . ' seconds behind',
            }, $this->logged[0] ?? '');
            $this->logged->exchangeArray([]);
        }
    }

    public function testAJobWithoutTheMomentItWasMadeCannotEndAnyone(): void
    {
        $this->panel->offset = 40 * 3600;
        $failure = self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', expiry: self::at('2027-01-23 12:00:00'))));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertFalse($failure->mayHaveBeenDone(), 'taken back');

        // Nor is anything but a moment one: it is the panel's failure, whatever it wrote there.
        foreach (["2026-12-28 12:00:00\0", "2026-12-28 12:00:00\n", '20261228120000000000', '', null, -1, 1.5] as $moment) {
            $this->panel = new FakeDashboard();
            $this->panel->meanwhile = static function (FakeDashboard $panel, string $call) use ($moment): void {
                $sent = json_decode((string) $panel->requests[array_key_last($panel->requests)]->getBody(), true);
                if ($call === 'POST PeerScheduleJob' && is_array($sent)) {
                    $panel->failing($call, FakeDashboard::json(200, ['status' => true, 'message' => null, 'data' => [['CreationDate' => $moment] + $sent]]), done: true);
                }
            };
            $failure = self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1', self::GIB, self::at('2027-01-23 12:00:00'))));
            self::assertInstanceOf(UnexpectedResponseException::class, $failure);
            self::assertSame([false, []], [$failure->mayHaveBeenDone(), $this->panel->peers['wg0']]);
        }
    }

    // --- changing one ---------------------------------------------------------------------------------------------

    public function testARenewalMakesNewJobsRecordsThemAndDropsTheOld(): void
    {
        $provider = $this->sold(30 * self::GIB, '2027-01-23 12:00:00');
        $this->panel->use('amir_1', 1.5, 2.25);
        $client = $provider->updateClient(new ClientSpec('amir_1', 50 * self::GIB, self::at('2027-02-23 12:00:00'), comment: 'renewed'));

        self::assertSame(['GET getWireguardConfigurationInfo', 'POST PeerScheduleJob', 'POST PeerScheduleJob', 'POST updatePeerSettings', 'DELETE PeerScheduleJob', 'DELETE PeerScheduleJob', 'GET getWireguardConfigurationInfo'], $this->panel->calls());
        self::assertSame([['total_data', '50'], ['date', '2027-02-23 12:00:00']], $this->jobs());
        self::assertStringEndsWith('state=on] renewed', $this->notes());
        self::assertSame([50 * self::GIB, (int) (1.5 * self::GIB), (int) (2.25 * self::GIB)], [$client->totalBytes, $client->uploadBytes, $client->downloadBytes], 'its counters stay');
        $sent = $this->panel->sent('POST updatePeerSettings');
        self::assertSame(['id', 'name', 'private_key', 'preshared_key', 'DNS', 'allowed_ip', 'endpoint_allowed_ip', 'mtu', 'keepalive', 'notes'], array_keys($sent), 'the panel fails on a field left out');
        self::assertSame([1420, 21, '10.8.0.2/32'], [$sent['mtu'], $sent['keepalive'], $sent['allowed_ip']]);
    }

    public function testOnlyWhatChangesIsWritten(): void
    {
        $provider = $this->sold(30 * self::GIB, '2027-01-23 12:00:00', 'amir');
        $same = new ClientSpec('amir_1', 30 * self::GIB, self::at('2027-01-23 12:00:00'));

        $provider->updateClient($same);
        self::assertSame([], $this->panel->writes());
        self::assertStringEndsWith('] amir', $this->notes(), 'no comment leaves the panel\'s');

        $provider->updateClient(new ClientSpec('amir_1', 30 * self::GIB, self::at('2027-01-23 12:00:00'), comment: 'sara'));
        self::assertSame(['POST updatePeerSettings'], $this->panel->writes());
        $this->panel->forget();
        $provider->updateClient(new ClientSpec('amir_1', 30 * self::GIB, self::at('2027-01-24 12:00:00')));
        self::assertSame(['POST PeerScheduleJob', 'POST updatePeerSettings', 'DELETE PeerScheduleJob'], $this->panel->writes(), 'its quota\'s job is right');
        $this->panel->forget();
        $provider->updateClient(new ClientSpec('amir_1'));
        self::assertSame(['POST updatePeerSettings', 'DELETE PeerScheduleJob', 'DELETE PeerScheduleJob'], $this->panel->writes());
        self::assertSame([], $this->panel->jobs);
    }

    /** Ended by the panel, whose jobs then forget it: what it was sold is in its notes, and it is on by its numbers. */
    public function testOneUsedUpIsNeverReadAsUnlimitedAndARenewalLetsItIn(): void
    {
        $provider = $this->sold(self::GIB, '2027-01-23 12:00:00');
        $this->panel->use('amir_1', 0.5, 0.75);
        $this->panel->runJobs();
        $this->panel->dropStaleJobs();
        self::assertSame([], $this->panel->jobs);

        $client = $this->read();
        self::assertSame([true, self::GIB, '2027-01-23'], [$client->enabled, $client->totalBytes, $client->expiry->deadline()?->format('Y-m-d')]);

        $this->panel->forget();
        $client = $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB, self::at('2027-02-23 12:00:00')));
        self::assertSame(['POST allowAccessPeers', 'POST PeerScheduleJob', 'POST PeerScheduleJob', 'POST updatePeerSettings'], $this->panel->writes());
        self::assertSame([true, []], [$client->enabled, $this->panel->restricted['wg0']]);
        self::assertSame([['total_data', '2'], ['date', '2027-02-23 12:00:00']], $this->jobs());
    }

    /** The panel counts each round a job found its peer shut out, and drops it by that count: such a job is not kept. */
    public function testAJobOfOneThatWasShutOutIsMadeAnew(): void
    {
        $provider = $this->sold(self::GIB, '2027-01-23 12:00:00');
        $old = array_keys($this->panel->jobs);
        $provider->setClientEnabled('amir_1', false);
        self::assertCount(2, $this->panel->jobs, 'not dropped yet');
        $provider->setClientEnabled('amir_1', true);

        self::assertSame([], array_intersect($old, array_keys($this->panel->jobs)));
        self::assertSame([['total_data', '1'], ['date', '2027-01-23 12:00:00']], $this->jobs());
    }

    public function testAChangeOfOneThatStaysOutLetsItInForItAndShutsItOutAgain(): void
    {
        $provider = $this->sold(self::GIB, '2027-01-23 12:00:00');
        $provider->setClientEnabled('amir_1', false);
        $this->panel->forget();

        $client = $provider->updateClient(new ClientSpec('amir_1', 3 * self::GIB, self::at('2027-03-01 00:00:00'), enabled: false));
        self::assertSame(['POST allowAccessPeers', 'POST updatePeerSettings', 'POST restrictPeers'], $this->panel->writes());
        self::assertSame([false, 3 * self::GIB, '2027-03-01'], [$client->enabled, $client->totalBytes, $client->expiry->deadline()?->format('Y-m-d')]);

        $this->panel->forget();
        $provider->updateClient(new ClientSpec('amir_1', 3 * self::GIB, self::at('2027-03-01 00:00:00'), enabled: false));
        self::assertSame([], $this->panel->writes(), 'as asked already: its customer is not let in for nothing');
    }

    public function testASwitchKeepsWhatWasSoldAndSaysWhoseItWas(): void
    {
        $provider = $this->sold(self::GIB, '2027-01-23 12:00:00');
        $provider->setClientEnabled('amir_1', false);
        self::assertSame(['POST updatePeerSettings', 'POST restrictPeers'], $this->panel->writes());
        self::assertStringContainsString('state=off', $this->notes());
        self::assertFalse($this->read()->enabled);

        // Off by the shop's hand though used up: not "ended by its numbers".
        $this->panel->use('amir_1', 1, 1);
        self::assertFalse($this->read()->enabled);
        $this->panel->use('amir_1', 0, 0);

        $this->panel->dropStaleJobs();
        $this->panel->forget();
        $provider->setClientEnabled('amir_1', true);
        self::assertSame(['POST allowAccessPeers', 'POST PeerScheduleJob', 'POST PeerScheduleJob', 'POST updatePeerSettings'], $this->panel->writes());
        self::assertSame([true, self::GIB], [$this->read()->enabled, $this->read()->totalBytes]);

        $this->panel->forget();
        $provider->setClientEnabled('amir_1', true);
        self::assertSame([], $this->panel->writes());

        // Let in by the owner's own hand: on, as the panel has it; switching it on makes its jobs again.
        $provider->setClientEnabled('amir_1', false);
        $this->panel->dropStaleJobs();
        $this->panel->peers['wg0'] = $this->panel->restricted['wg0'];
        $this->panel->restricted['wg0'] = [];
        self::assertTrue($this->read()->enabled);
        $provider->setClientEnabled('amir_1', true);
        self::assertCount(2, $this->panel->jobs);
        // … and one the owner shut out is off, its record saying it should be on.
        $this->panel->restricted['wg0'] = $this->panel->peers['wg0'];
        $this->panel->peers['wg0'] = [];
        self::assertFalse($this->read()->enabled);
    }

    public function testOneUsedUpThatIsSwitchedOnStaysOut(): void
    {
        $provider = $this->sold(self::GIB, '2027-01-23 12:00:00');
        $this->panel->use('amir_1', 1, 1);
        $this->panel->runJobs();
        $this->panel->forget();
        $provider->setClientEnabled('amir_1', true);
        self::assertSame([], $this->panel->writes());

        $provider->setClientEnabled('amir_1', false);
        self::assertFalse($this->read()->enabled, 'switched off is said, though it is out already');
        $provider->setClientEnabled('amir_1', true);
        self::assertTrue($this->read()->enabled);
        self::assertCount(1, $this->panel->restricted['wg0'], 'its traffic is used up all the same');
    }

    public function testADeleteLetsInOneThatIsShutOutFirst(): void
    {
        $this->sold(self::GIB, null)->deleteClient('amir_1');
        self::assertSame(['POST deletePeers'], $this->panel->writes());
        self::assertSame([[], []], [$this->panel->peers['wg0'], $this->panel->jobs]);

        $provider = $this->sold(self::GIB, null);
        $provider->setClientEnabled('amir_1', false);
        $this->panel->forget();
        $provider->deleteClient('amir_1');
        self::assertSame(['POST allowAccessPeers', 'POST deletePeers'], $this->panel->writes());
        self::assertSame([[], []], [$this->panel->peers['wg0'], $this->panel->restricted['wg0']]);
        self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $provider->deleteClient('amir_1')));

        // Not deleted then, it is shut out again.
        $provider = $this->sold(self::GIB, null);
        $provider->setClientEnabled('amir_1', false);
        $this->panel->failing('POST deletePeers', FakeDashboard::said('No.'));
        self::assertFalse(self::failure(fn() => $provider->deleteClient('amir_1'))->mayHaveBeenDone());
        self::assertCount(1, $this->panel->restricted['wg0']);
    }

    public function testAResetEmptiesTheCountersAndLetsInOneThatHadUsedItsTrafficUp(): void
    {
        $provider = $this->sold(self::GIB, '2027-01-23 12:00:00');
        $provider->resetClientTraffic('amir_1');
        self::assertSame([], $this->panel->writes(), 'nothing used');

        $this->panel->use('amir_1', 0.1, 0.2);
        $provider->resetClientTraffic('amir_1');
        self::assertSame(['POST resetPeerData'], $this->panel->writes());
        self::assertSame([0, 'total'], [$this->read()->usedBytes(), $this->panel->sent('POST resetPeerData')['type']]);

        $this->panel->use('amir_1', 1, 1);
        $this->panel->runJobs();
        $this->panel->forget();
        $provider->resetClientTraffic('amir_1');
        self::assertSame([true, 0], [$this->read()->enabled, $this->read()->usedBytes()]);
        self::assertCount(1, $this->panel->peers['wg0'], 'it runs again');
        self::assertSame([['total_data', '1'], ['date', '2027-01-23 12:00:00']], $this->jobs());

        // Switched off, or ended by its time too: counted afresh, and out still.
        $this->panel->use('amir_1', 0.1, 0.2);
        $provider->setClientEnabled('amir_1', false);
        $provider->resetClientTraffic('amir_1');
        self::assertCount(1, $this->panel->restricted['wg0']);
        self::assertSame([false, 0], [$this->read()->enabled, $this->read()->usedBytes()]);
    }

    /** The panel shuts a peer out and lets it in again for a reset, and does not say when it could not. */
    public function testAResetThatLeftThePeerOutOrAsItWasIsSeen(): void
    {
        $provider = $this->sold(self::GIB, null);
        $this->panel->use('amir_1', 0.1, 0.2);
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
            if ($call === 'GET getWireguardConfigurationInfo' && in_array('POST resetPeerData', $panel->calls(), true) && $panel->peers['wg0'] !== []) {
                $panel->restricted['wg0'] = $panel->peers['wg0'];
                $panel->peers['wg0'] = [];
                $panel->meanwhile = null;
            }
        };
        $provider->resetClientTraffic('amir_1');
        self::assertCount(1, $this->panel->peers['wg0']);

        $this->panel->use('amir_1', 0.1, 0.2);
        $this->panel->failing('POST resetPeerData', FakeDashboard::json(200, ['status' => true, 'message' => null, 'data' => null]));
        self::assertTrue(self::failure(fn() => $provider->resetClientTraffic('amir_1'))->mayHaveBeenDone());
    }

    // --- writes that fail -----------------------------------------------------------------------------------------

    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        foreach (self::operations() as $operation => [$prepare, $call, $first]) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $this->panel = new FakeDashboard();
                $prepare($this->panel, $this->provider());
                $this->panel->forget();
                $this->panel->failing($first, $failure);

                self::assertSame($mayHave, self::failure(fn() => $call($this->provider()), "{$operation}: {$case}")->mayHaveBeenDone(), "{$operation}: {$case}");
                // One let in for a change that stops there is shut out again, as it may be in.
                $after = $first === 'POST allowAccessPeers' && $mayHave ? ['POST restrictPeers'] : [];
                self::assertSame([$first, ...$after], $this->panel->writes(), "{$operation}: {$case}: sent once, and nothing of the change after it");

            }
        }
    }

    public function testOneLetInByACallWithoutAnAnswerIsShutOutAgain(): void
    {
        foreach (self::operations() as $operation => [$prepare, $call, $first]) {
            if ($first === 'POST allowAccessPeers') {
                $this->panel = new FakeDashboard();
                $prepare($this->panel, $this->provider());
                $this->panel->failing($first, PanelFailures::curl(PanelFailures::TIMEOUT), done: true);

                self::assertTrue(self::failure(fn() => $call($this->provider()), $operation)->mayHaveBeenDone());
                self::assertCount(1, $this->panel->restricted['wg0'], "{$operation}: nobody runs without limits");
            }
        }
    }

    public function testAReadBeforeAWriteThatFailsSentNoWrite(): void
    {
        foreach (self::operations() as $operation => [$prepare, $call]) {
            foreach (['GET getWireguardConfigurations', 'GET getWireguardConfigurationInfo', ...($operation === 'create' ? ['GET getDashboardConfiguration'] : [])] as $read) {
                foreach (PanelFailures::all() as $case => [$failure]) {
                    $this->panel = new FakeDashboard();
                    $prepare($this->panel, $this->provider());
                    $this->panel->forget();
                    $this->panel->failing($read, $failure);

                    self::assertFalse(self::failure(fn() => $call($this->provider()), "{$operation}: {$case}")->mayHaveBeenDone(), "{$operation}: {$case}");
                    self::assertSame([], $this->panel->writes());
                }
            }
        }
    }

    /**
     * A change that broke off at any of its writes, done or not: marked as one that may be there, and until its record is
     * written — the last thing — the peer reads as it was, so it is made again whole. A renewal tried again then leaves
     * exactly its own jobs.
     */
    public function testAChangeThatBreaksOffReadsAsItWasAndIsMadeWholeByTheNextTry(): void
    {
        $spec = new ClientSpec('amir_1', 2 * self::GIB, self::at('2027-02-23 12:00:00'));
        $steps = ['POST PeerScheduleJob', 'DELETE PeerScheduleJob', 'POST updatePeerSettings', 'GET getWireguardConfigurationInfo'];
        foreach ([false, true] as $wasOut) {
            foreach ($steps as $step) {
                foreach (PanelFailures::all() as $case => [$failure, $open]) {
                    foreach ([false, true] as $done) {
                        $this->panel = new FakeDashboard();
                        $provider = $this->sold(self::GIB, '2027-01-23 12:00:00');
                        if ($wasOut) {
                            $this->panel->use('amir_1', 1, 0.5);
                            $this->panel->runJobs();
                        }
                        $this->panel->forget();
                        $failing = false;
                        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call) use ($step, $failure, $done, &$failing): void {
                            $written = $panel->writes() !== [] && $panel->writes() !== [$call];
                            if (!$failing && $call === $step && $written) {
                                $failing = true;
                                $panel->failing($call, $failure, $done);
                            }
                        };
                        $at = "{$step}: {$case}" . ($done ? ', done' : '') . ($wasOut ? ', was out' : '');
                        self::assertTrue(self::failure(fn() => $provider->updateClient($spec), $at)->mayHaveBeenDone(), $at);
                        $this->panel->meanwhile = null;

                        $client = $this->read();
                        $recorded = in_array($step, ['GET getWireguardConfigurationInfo', 'DELETE PeerScheduleJob'], true) || ($step === 'POST updatePeerSettings' && $done);
                        self::assertSame($recorded ? 2 * self::GIB : self::GIB, $client->totalBytes, $at);
                        self::assertSame($recorded ? '2027-02-23' : '2027-01-23', $client->expiry->deadline()?->format('Y-m-d'), $at);
                        self::assertCount($wasOut ? 1 : 0, $this->panel->restricted['wg0'] ?? [], "{$at}: not left in without its limits");

                        $client = $this->provider()->updateClient($spec);
                        self::assertSame([true, 2 * self::GIB], [$client->enabled, $client->totalBytes], $at);
                        self::assertSame([['total_data', '2'], ['date', '2027-02-23 12:00:00']], $this->jobs(), $at);
                        self::assertCount(1, $this->panel->peers['wg0']);
                    }
                }
            }
        }
    }

    public function testAnAnswerWithoutWhatWasMadeIsAFailureAfterTheWrite(): void
    {
        $empty = FakeDashboard::json(200, ['status' => true, 'message' => null, 'data' => []]);
        $this->panel->failing('POST addPeers', $empty, done: true);
        $failure = self::failure(fn() => $this->provider()->createClient(['wg0'], new ClientSpec('amir_1')));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());

        $this->panel = new FakeDashboard();
        $provider = $this->sold(self::GIB, null);
        $this->panel->failing('POST PeerScheduleJob', $empty, done: true);
        self::assertTrue(self::failure(fn() => $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB)))->mayHaveBeenDone());
    }

    /** A job the panel ran, or dropped, between the read and its deletion is as gone as one deleted. */
    public function testAnOldJobGoneMeanwhileIsNoFailure(): void
    {
        $provider = $this->sold(self::GIB, null);
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
            if ($call === 'DELETE PeerScheduleJob') {
                array_shift($panel->jobs);
            }
        };
        $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB));
        self::assertSame([['total_data', '2']], $this->jobs());
    }

    public function testAChangeSomeoneElseMadeAtTheSameMomentIsSeen(): void
    {
        $provider = $this->sold(self::GIB, null);
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
            if ($call === 'GET getWireguardConfigurationInfo' && $panel->writes() !== []) {
                $panel->jobs = [];
            }
        };
        $failure = self::failure(fn() => $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB)));
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());
        self::assertNotSame('', $failure->hint);
    }

    public function testNoWriteBeginsThatTheTimeOfTheCallCannotHold(): void
    {
        $provider = $this->sold(self::GIB, null);
        Budget::setTestNow(1000.0);
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
            if ($call === 'POST PeerScheduleJob') {
                Budget::setTestNow(1000.0 + 7 * 12 + 1);
            }
        };
        $failure = self::failure(fn() => $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB)));
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('تایم‌اوت', $failure->hint);
        self::assertTrue($failure->mayHaveBeenDone());
        self::assertSame(['POST PeerScheduleJob'], $this->panel->writes());
        self::assertSame(self::GIB, $this->read()->totalBytes);
    }

    // --- reading --------------------------------------------------------------------------------------------------

    public function testAClientIsReadWithItsCountersAndItsLastHandshake(): void
    {
        $this->panel->put('amir_1', ['total_receive' => 0.25, 'total_sent' => 1, 'cumu_receive' => 0.5, 'cumu_sent' => 2, 'status' => 'running', 'latest_handshake' => '1 day, 2:00:05']);
        $client = $this->provider()->findClient('amir_1', presence: true);
        self::assertNotNull($client);
        self::assertSame([(int) (0.75 * self::GIB), 3 * self::GIB, true, '2026-12-27 09:59:55'], [$client->uploadBytes, $client->downloadBytes, $client->online, $client->lastOnlineAt?->format('Y-m-d H:i:s')]);
        self::assertNull($this->provider()->findClient('amir_1')?->online, 'not asked');

        foreach (['N/A', 'No Handshake', '', '26:0'] as $never) {
            $this->panel->peers['wg0'][FakeDashboard::peerKey(1)]['latest_handshake'] = $never;
            self::assertNull($this->read()->lastOnlineAt, $never);
        }
        $this->panel->peers['wg0'][FakeDashboard::peerKey(1)] = ['total_sent' => 1e30, 'total_receive' => 1e30, 'cumu_sent' => null] + $this->panel->peers['wg0'][FakeDashboard::peerKey(1)];
        self::assertGreaterThan(0, $this->read()->usedBytes(), 'an absurd counter breaks no arithmetic');

        // Nor does anything else an answer may hold where a number, a moment or a word is read.
        $absurd = ['-1', '1e999', '-1e999', '99999999999999999999', 1.5, -5, "1\0", "1\n", '', null, [], true];
        $moment = "2027-01-23 12:00:00\0";
        $good = '[shop:1 quota=1073741824 end=2027-01-23T12:00:00Z until=2027-01-23T12:00:00 jobs=aaaaaaaaaaaaaaaa,bbbbbbbbbbbbbbbb state=on]';
        foreach ($absurd as $i => $value) {
            $this->panel->peers['wg0'][FakeDashboard::peerKey(1)] = ['total_sent' => $value, 'cumu_sent' => '-1e999', 'total_receive' => $value, 'cumu_receive' => $value, 'latest_handshake' => $value, 'mtu' => $value, 'keepalive' => $value, 'allowed_ip' => $value, 'notes' => $good] + $this->panel->peers['wg0'][FakeDashboard::peerKey(1)];
            $this->panel->jobs = [];
            foreach (['shop-aaaaaaaaaaaaaaaa' => ['total_data', is_scalar($value) ? (string) $value : null], 'shop-bbbbbbbbbbbbbbbb' => ['date', $i % 2 === 0 ? $moment : (is_scalar($value) ? (string) $value : null)]] as $id => [$field, $set]) {
                $this->panel->putJob(FakeDashboard::peerKey(1), ['JobID' => $id, 'Field' => $field, 'Value' => $set]);
            }
            $client = $this->read();
            self::assertGreaterThanOrEqual(0, $client->usedBytes(), (string) $i);
            self::assertGreaterThan(0, $client->totalBytes, "{$i}: never unlimited");
            self::assertSame('2027-01-23', $client->expiry->deadline()?->format('Y-m-d'));
        }
    }

    /** The owner raised the quota or moved the end in the panel: the panel holds the peer to that, so it is so read. */
    public function testAJobItsOwnerChangedIsWhatThePanelHoldsThePeerTo(): void
    {
        $this->panel->offset = 12600;
        $this->sold(self::GIB, '2027-01-23 12:00:00');
        foreach ($this->panel->jobs as $id => $job) {
            $this->panel->jobs[$id]['Value'] = $job['Field'] === 'date' ? '2027-01-25 15:30:00' : '2.5';
        }
        $client = $this->read();
        self::assertSame([(int) (2.5 * self::GIB), '2027-01-25 12:00:00'], [$client->totalBytes, $client->expiry->deadline()?->format('Y-m-d H:i:s')]);

        foreach (['0' => 1, 'abc' => self::GIB, '1e40' => self::GIB] as $value => $bytes) {
            $id = (string) array_key_first($this->panel->jobs);
            $this->panel->jobs[$id]['Value'] = (string) $value;
            self::assertSame($bytes, $this->read()->totalBytes, "{$value}: never unlimited");
        }
        // Jobs the shop's record does not name say nothing here.
        $this->panel->putJob(FakeDashboard::peerKey(1), ['Field' => 'date', 'Value' => '2026-12-31 00:00:00']);
        self::assertSame('2027-01-25', $this->read()->expiry->deadline()?->format('Y-m-d'));
    }

    public function testARecordThatWasChangedIsNotGuessedAt(): void
    {
        $provider = $this->sold(self::GIB, '2027-01-23 12:00:00');
        $id = FakeDashboard::peerKey(1);
        $good = $this->notes();
        $broken = [
            str_replace('quota=1073741824', 'quota=1GB', $good),
            str_replace('2027-01-23T12:00:00Z', '2027-02-31T12:00:00Z', $good),
            str_replace('until=2027-01-23', 'until=2027-02-31', $good),
            str_replace('state=on]', '', $good),
            str_replace('shop:1', 'shop:2', $good),
            "{$good} {$good}",
        ];
        foreach ($broken as $notes) {
            $this->panel->peers['wg0'][$id]['notes'] = $notes;
            $failure = self::failure(fn() => $this->read(), $notes);
            self::assertInstanceOf(WgDashboardApiException::class, $failure);
            self::assertFalse($failure->unavailable(), 'about this peer alone');
            self::assertStringContainsString('Notes', $failure->hint);
            self::assertSame([], $this->provider()->listClients(), 'left out, so the sync asks for the name and is told');
        }
        // Words around it are the owner's to write, and a renewal writes a broken one anew.
        $this->panel->peers['wg0'][$id]['notes'] = "vip {$good}, pays late";
        self::assertSame(self::GIB, $this->read()->totalBytes);
        $this->panel->peers['wg0'][$id]['notes'] = $broken[array_key_last($broken)] . ' vip';
        $renewed = $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB, self::at('2027-01-23 12:00:00')));
        self::assertSame(2 * self::GIB, $renewed->totalBytes);
        self::assertStringEndsWith('state=on] vip', $this->notes());
    }

    /** A service brought in from another bot has no record until its first change; "gone" would be final. */
    public function testAPeerTheShopDidNotMakeIsReadByItsJobsAndRecordedByItsFirstChange(): void
    {
        $id = $this->panel->put('amir_1', ['notes' => 'by hand']);
        self::assertSame([true, 0, null], [$this->read()->enabled, $this->read()->totalBytes, $this->read()->expiry->deadline()]);
        $this->panel->putJob($id, ['Field' => 'total_data', 'Value' => '20']);
        $this->panel->putJob($id, ['Field' => 'total_data', 'Value' => '30']);
        $this->panel->putJob($id, ['Field' => 'total_sent', 'Value' => '1']);
        $this->panel->putJob($id, ['Field' => 'total_data', 'Value' => '1', 'Action' => 'reset_total_data_usage']);
        self::assertSame(20 * self::GIB, $this->read()->totalBytes);

        // An end by a clock the shop never measured is not made up, nor are the limits of one that is out.
        $this->panel->putJob($id, ['JobID' => 'end', 'Field' => 'date', 'Value' => '2027-01-23 12:00:00']);
        $failure = self::failure(fn() => $this->read());
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('تمدید', $failure->hint);

        $this->provider()->updateClient(new ClientSpec('amir_1', 40 * self::GIB, self::at('2027-02-01 00:00:00')));
        self::assertSame([['total_sent', '1'], ['total_data', '1'], ['total_data', '40'], ['date', '2027-02-01 00:00:00']], $this->jobs(), 'the limits it had are replaced; what else its owner set stays');
        self::assertStringEndsWith('state=on] by hand', $this->notes());

        $this->panel->put('sara', restricted: true);
        self::assertInstanceOf(WgDashboardApiException::class, self::failure(fn() => $this->provider()->findClient('sara')));

        $this->panel->put('reza');
        $this->panel->forget();
        $this->provider()->setClientEnabled('reza', true);
        self::assertSame([], $this->panel->writes(), 'on already');
    }

    public function testOfTwoPeersByOneNameTheShopsIsTheOneItRecorded(): void
    {
        $this->sold(self::GIB, null);
        $this->panel->put('amir_1');
        self::assertSame(self::GIB, $this->read()->totalBytes);
        self::assertCount(1, $this->provider()->listClients());

        $this->panel->put('amir_1', ['notes' => $this->notes()]);
        $failure = self::failure(fn() => $this->read());
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('نام یکی', $failure->hint);
        self::assertSame([], $this->provider()->listClients());
    }

    /** "Gone" is final to the shop, and the panel empties its lists as it fills them again. */
    public function testAPeerIsGoneOnlyOnceThePanelListsTheSamePeersTwice(): void
    {
        $this->sold(self::GIB, null);
        $this->panel->put('sara');
        $whole = $this->panel->peers['wg0'];
        $reads = 0;
        $lists = [[], array_slice($whole, 1), $whole];
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call) use (&$reads, &$lists): void {
            if ($call === 'GET getWireguardConfigurationInfo') {
                $panel->peers['wg0'] = $lists[$reads++] ?? $lists[array_key_last($lists)];
            }
        };
        self::assertNotNull($this->provider()->findClient('amir_1'));
        self::assertSame([3, 2], [$reads, count($this->pauses)]);

        $reads = 0;
        $lists = [$whole, $whole];
        self::assertNull($this->provider()->findClient('nobody'));
        self::assertSame(2, $reads);

        // Never the same twice: nobody is gone from it.
        $reads = 0;
        $lists = [$whole, [], $whole, []];
        $failure = self::failure(fn() => $this->provider()->findClient('nobody'));
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('کامل نبود', $failure->hint);
    }

    /** The panel lists a tunnel only once it loaded its file: one that is missing holds peers nobody saw. */
    public function testATunnelThePanelDidNotLoadIsNeverOneWithoutPeers(): void
    {
        $this->panel->configurations['wg1'] = $this->panel->configurations['wg0'];
        $this->sold(self::GIB, null);
        $this->panel->put('sara', configuration: 'wg1');
        $loaded = $this->panel->configurations;
        $calls = [
            'a read' => static fn(ProviderInterface $p) => $p->findClient('amir_1'),
            'its own screen' => static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true),
            'its file' => static fn(ProviderInterface $p) => $p->configsOf('amir_1'),
            'a renewal' => static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', 2 * self::GIB)),
            'a switch' => static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false),
            'a delete' => static fn(ProviderInterface $p) => $p->deleteClient('amir_1'),
            'a reset' => static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'),
        ];
        foreach (['one of two' => ['wg1' => $loaded['wg1']], 'none at all' => []] as $which => $configurations) {
            $this->panel->configurations = $configurations;
            foreach ($calls as $call => $do) {
                $failure = self::failure(fn() => $do($this->provider(known: ['wg0', 'wg1'])), "{$which}: {$call}");
                self::assertInstanceOf(WgDashboardApiException::class, $failure, "{$which}: {$call}");
                self::assertSame([false, $configurations === []], [$failure->mayHaveBeenDone(), $failure->unavailable()], "{$which}: {$call}");
            }
        }
        foreach (['listClients', 'listInbounds'] as $list) {
            self::assertInstanceOf(WgDashboardApiException::class, self::failure(fn() => $this->provider()->{$list}(), $list), 'no tunnel at all is no list of them');
        }

        // The others' clients are read all the same, and the failure names the tunnel.
        $this->panel->configurations = ['wg1' => $loaded['wg1']];
        $provider = $this->provider(known: ['wg0', 'wg1']);
        self::assertSame(['sara'], array_map(static fn(ClientInfo $client): string => $client->name, $provider->listClients()));
        self::assertNotNull($provider->findClient('sara'));
        $failure = self::failure(fn() => $provider->findClient('amir_1'));
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('wg0', $failure->hint);
        self::assertStringContainsString('یک بار هم «به‌روزرسانی از پنل»', $failure->hint, 'or the shop would not know a renamed one by its new name');

        // Deleted by its owner, who made one by its name again: its clients are not there.
        [$this->panel->configurations, $peers, $this->panel->peers['wg0']] = [$loaded, $this->panel->peers['wg0'], []];
        self::assertNull($provider->findClient('amir_1'));
        $this->panel->peers['wg0'] = $peers;

        $this->panel->configurations = $loaded;
        self::assertSame(self::GIB, $this->read()->totalBytes);
    }

    /** The panel keeps a list it built cut short, and answers it again and again: the tunnel's own file says who is in. */
    public function testAListThatLacksPeersOfItsTunnelsFileIsNotTakenForWhole(): void
    {
        $this->sold(self::GIB, null);
        $this->panel->put('sara');
        $this->panel->buildsWrong(static fn(array $peers): array => array_slice($peers, 1));
        $failure = self::failure(fn() => $this->provider()->findClient('amir_1'));
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('کامل نبود', $failure->hint);
        $this->panel->pass(10_000_000);
        self::assertSame(self::GIB, $this->read()->totalBytes);

        $this->panel->failing('GET getWireguardConfigurationRawFile', FakeDashboard::json(200, ['status' => true, 'message' => null, 'data' => ['path' => '', 'content' => '']]));
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->provider()->findClient('nobody')), 'a file that is none says nothing');

        // Lines the panel itself passes over are no peers.
        $file = "[Interface]\n#PublicKey = x\n\n[Peer]\n#Name# = y\n;PublicKey = z\nPublicKey = " . FakeDashboard::peerKey(1) . "\r\n";
        $this->panel->failing('GET getWireguardConfigurationRawFile', FakeDashboard::json(200, ['status' => true, 'message' => null, 'data' => ['path' => '', 'content' => $file]]));
        self::assertNull($this->provider()->findClient('nobody'));
    }

    /** Its service is on somebody's screen: nothing is waited for or written, and what was not seen once is not "gone". */
    public function testAReadForAPersonsScreenNeitherWaitsNorWrites(): void
    {
        $provider = $this->sold(self::GIB, '2027-01-23 12:00:00');
        $this->panel->jobs = [];
        $failure = self::failure(fn() => $this->provider()->findClient('amir_1', presence: true));
        self::assertInstanceOf(WgDashboardApiException::class, $failure, 'nothing ends it: it is told as no client');
        self::assertSame([false, false], [$failure->unavailable(), $failure->mayHaveBeenDone()]);
        self::assertInstanceOf(WgDashboardApiException::class, self::failure(fn() => $this->provider()->findClient('nobody', presence: true)));
        self::assertSame([[], []], [$this->panel->writes(), (array) $this->pauses]);

        $this->provider()->listClients();
        self::assertSame([['total_data', '1'], ['date', '2027-01-23 12:00:00']], $this->jobs(), 'the sync\'s read puts them back');

        // Renewed before any sync: it has the jobs of its new terms, once.
        $this->panel->jobs = [];
        $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB, self::at('2027-02-23 12:00:00')));
        self::assertSame([['total_data', '2'], ['date', '2027-02-23 12:00:00']], $this->jobs());
    }

    /** What is compared between two looks is the peers' keys: a second list beside the first would not fit a small host. */
    public function testLookingAgainForAPeerTakesNoMoreMemoryThanFindingOne(): void
    {
        $tunnel = ['Name' => 'wg0', 'Protocol' => 'wg', 'Status' => true, 'PostUp' => str_repeat('iptables -A FORWARD; ', 5), 'Info' => ['Description' => '', 'OverridePeerSettings' => array_fill_keys(['DNS', 'EndpointAllowedIPs', 'MTU', 'PersistentKeepalive', 'PeerRemoteEndpoint', 'ListenPort'], '')], 'DataUsage' => ['Total' => 1.5, 'Sent' => 1, 'Receive' => 0.5]];
        $list = tmpfile();
        self::assertIsResource($list);
        fwrite($list, '{"status":true,"message":null,"data":{"configurationInfo":{},"configurationRestrictedPeers":[],"configurationPeers":[');
        for ($i = 0; $i < 2000; $i++) {
            $mark = sprintf('%016x', $i + 1);
            $id = FakeDashboard::peerKey($i);
            $jobs = $i === 7 ? [] : [['JobID' => "shop-{$mark}", 'Configuration' => 'wg0', 'Peer' => $id, 'Field' => 'total_data', 'Operator' => 'lgt', 'Value' => '30', 'CreationDate' => '2026-12-01 00:00:00', 'ExpireDate' => null, 'Action' => 'restrict']];
            fwrite($list, ($i > 0 ? ',' : '') . json_encode(['id' => $id, 'name' => "user_{$i}", 'private_key' => $id, 'DNS' => '1.1.1.1', 'endpoint_allowed_ip' => '0.0.0.0/0', 'allowed_ip' => '10.0.0.2/32', 'total_receive' => 1.5, 'total_sent' => 1.5, 'total_data' => 3, 'cumu_receive' => 0, 'cumu_sent' => 0, 'cumu_data' => 0, 'endpoint' => '1.2.3.4:5', 'status' => 'running', 'latest_handshake' => '0:01:02', 'mtu' => 1420, 'keepalive' => 21, 'notes' => "[shop:1 quota=32212254720 end=never until=- jobs={$mark},- state=on]", 'remote_endpoint' => 'vpn.example.com', 'preshared_key' => '', 'jobs' => $jobs, 'ShareLink' => [], 'configuration' => $tunnel]));
        }
        fwrite($list, ']}}');
        $at = stream_get_meta_data($list)['uri'] ?? self::fail('no file');
        $handler = static fn(RequestInterface $request): PromiseInterface => Create::promiseFor(match (basename($request->getUri()->getPath())) {
            'getWireguardConfigurations' => FakeDashboard::json(200, ['status' => true, 'message' => null, 'data' => [$tunnel]]),
            'getWireguardConfigurationRawFile' => FakeDashboard::json(200, ['status' => true, 'message' => null, 'data' => ['path' => '', 'content' => "[Interface]\n"]]),
            'getWireguardConfigurationInfo' => new Response(200, ['Content-Type' => 'application/json'], Utils::streamFor(Utils::tryFopen($at, 'rb'))),
            default => FakeDashboard::said('No.'),
        });
        $peak = function (\Closure $read) use ($handler): int {
            $provider = $this->provider(client: new Client(['handler' => HandlerStack::create($handler)]));
            gc_collect_cycles();
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $read($provider);

            return memory_get_peak_usage() - $before;
        };

        $found = $peak(static fn(ProviderInterface $p) => self::assertNotNull($p->findClient('user_1')));
        self::assertLessThan($found * 1.15, $peak(static fn(ProviderInterface $p) => self::assertNull($p->findClient('nobody'))), 'one that is gone');
        self::assertLessThan($found * 1.5, $peak(static fn(ProviderInterface $p) => self::assertCount(1999, $p->listClients())), 'the list, one of whose peers lacks its job');
        self::assertCount(1, $this->logged, 'and is looked at again');
    }

    /** One list read as it was filled anew does not fail a change that is there. */
    public function testAPeerMissingFromTheListReadBackIsAskedForAgain(): void
    {
        $provider = $this->sold(self::GIB, null);
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
            static $kept = null;
            if ($call === 'GET getWireguardConfigurationInfo' && $panel->writes() !== [] && $kept === null) {
                [$kept, $panel->peers['wg0']] = [$panel->peers['wg0'], []];
            } elseif (is_array($kept)) {
                $panel->peers['wg0'] = $kept;
            }
        };
        self::assertSame(2 * self::GIB, $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB))->totalBytes);
        self::assertCount(1, $this->pauses);
    }

    public function testAKnownPeerIsReadFromItsOwnTunnelUntilItIsNotThere(): void
    {
        $this->panel->configurations['wg1'] = $this->panel->configurations['wg0'];
        $id = $this->panel->put('amir_1', configuration: 'wg1');
        $provider = $this->provider();
        $provider->findClient('amir_1');
        self::assertCount(3, $this->panel->calls());
        $this->panel->forget();
        $provider->findClient('amir_1');
        self::assertCount(1, $this->panel->calls());

        // Its tunnel renamed: found again under the new name.
        $this->panel->configurations['wg2'] = $this->panel->configurations['wg1'];
        $this->panel->peers['wg2'] = $this->panel->peers['wg1'];
        unset($this->panel->configurations['wg1'], $this->panel->peers['wg1']);
        self::assertNotNull($provider->findClient('amir_1'));

        $this->panel->peers['wg2'][$id]['name'] = 'renamed';
        self::assertNull($provider->findClient('amir_1'));
    }

    public function testEveryPeerWithANameIsListedOnce(): void
    {
        $this->panel->configurations['wg1'] = $this->panel->configurations['wg0'];
        $this->sold(self::GIB, null);
        $this->panel->put('');
        $this->panel->put('123', ['notes' => '[shop:1 quota=0 end=never until=- jobs=-,- state=on]'], configuration: 'wg1');
        $this->panel->put('the owner\'s own', ['notes' => 'router']);
        // On its way out as it is listed: in both lists, and restricted.
        $id = $this->panel->put('sara', ['notes' => '[shop:1 quota=0 end=never until=- jobs=-,- state=off]']);
        $this->panel->restricted['wg0'][$id] = $this->panel->peers['wg0'][$id];
        $clients = $this->provider()->listClients();

        self::assertSame([['amir_1', true], ["the owner's own", true], ['sara', false], ['123', true]], array_map(static fn(ClientInfo $client): array => [$client->name, $client->enabled], $clients));
        $this->panel = new FakeDashboard();
        self::assertSame([], $this->provider()->listClients());
    }

    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        $reads = [
            'a client' => static fn(ProviderInterface $p) => $p->findClient('amir_1'),
            'every client' => static fn(ProviderInterface $p) => $p->listClients(),
            'its file' => static fn(ProviderInterface $p) => $p->configsOf('amir_1'),
        ];
        $answers = [['status' => 'ok'], ['status' => true, 'data' => null], ['status' => true, 'data' => ['configurationPeers' => []]], ['status' => true, 'data' => ['configurationPeers' => 'none', 'configurationRestrictedPeers' => []]], ['status' => true, 'data' => ['configurationPeers' => [['name' => 'x']], 'configurationRestrictedPeers' => []]]];
        foreach ($reads as $what => $read) {
            foreach ($answers as $answer) {
                $this->panel->failing('GET getWireguardConfigurationInfo', FakeDashboard::json(200, $answer));
                self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $read($this->provider()), $what), $what);
            }
        }
    }

    /** The peers are found in their tunnel's list alone: one too long for the host is every client's failure. */
    public function testAListTooLongForTheHostPutsTheServerOutOfReach(): void
    {
        $this->panel->put('amir_1', ['notes' => str_repeat('a', 5000)]);
        $failure = self::failure(fn() => $this->provider(most: 4000)->findClient('amir_1'));
        self::assertInstanceOf(ResponseTooLargeException::class, $failure);
        self::assertTrue($failure->unavailable());
    }

    // --- what a read puts back ------------------------------------------------------------------------------------

    /** The panel drops a job once it missed its peer ten times over: a peer in without its jobs would run for good. */
    public function testAReadPutsBackTheJobsThePanelLost(): void
    {
        foreach (['findClient', 'listClients'] as $read) {
            $this->panel = new FakeDashboard();
            $this->panel->offset = 12600;
            $this->sold(self::GIB, '2027-01-23 12:00:00');
            $this->panel->use('amir_1', 5, 5);
            $this->panel->jobs = [];
            $this->logged->exchangeArray([]);

            $client = $this->reading($read);
            self::assertSame([true, self::GIB, 10 * self::GIB, '2027-01-23 12:00:00'], [$client->enabled, $client->totalBytes, $client->usedBytes(), $client->expiry->deadline()?->format('Y-m-d H:i:s')], 'as its record says');
            self::assertSame(['POST PeerScheduleJob', 'POST PeerScheduleJob'], $this->panel->writes(), 'its notes are left alone');
            self::assertSame([['total_data', '1'], ['date', '2027-01-23 15:30:00']], $this->jobs());
            self::assertCount(1, $this->logged);
            self::assertStringStartsWith('warning: Peer amir_1 of wg0', $this->logged[0]);

            $this->panel->forget();
            self::assertSame('2027-01-23 12:00:00', $this->reading($read)->expiry->deadline()?->format('Y-m-d H:i:s'));
            self::assertSame([], $this->panel->writes(), 'once');
            $this->panel->runJobs();
            self::assertCount(1, $this->panel->restricted['wg0'], 'the panel ends it');

            // Dropped again: put back under another id, as the panel takes none twice.
            $this->panel = new FakeDashboard();
            $this->sold(self::GIB, null);
            for ($time = 0; $time < 2; $time++) {
                Carbon::setTestNow(Carbon::now()->addHour());
                $this->panel->jobs = [];
                $this->reading($read);
                self::assertSame([['total_data', '1']], $this->jobs());
            }
        }
    }

    /** An end put back by a clock not measured before is made right, under an id that tells what it was given. */
    public function testAnEndIsPutBackByTheClockMeasuredThen(): void
    {
        $this->panel->offset = 3600;
        $this->sold(0, '2027-01-23 12:00:00');
        $this->panel->jobs = [];
        $this->read();
        self::assertSame([['date', '2027-01-23 13:00:00']], $this->jobs());

        // Its owner moves it: that is told from what the shop wrote.
        $id = (string) array_key_first($this->panel->jobs);
        $this->panel->jobs[$id]['Value'] = '2027-01-24 13:00:00';
        self::assertSame('2027-01-24 12:00:00', $this->read()->expiry->deadline()?->format('Y-m-d H:i:s'));
        self::assertCount(1, $this->panel->jobs);
    }

    /**
     * The clock is not known as the first job is sent, so that one is written for the clock furthest ahead: whatever breaks
     * off after it, it never stands for the job that was lost, and a later read makes the right one alone.
     */
    public function testAnEndPutBackByAGuessedClockNeverStaysThoughThePutRightBreaksOff(): void
    {
        foreach (['POST PeerScheduleJob' => 2, 'DELETE PeerScheduleJob' => 1, 'GET getWireguardConfigurationInfo' => 3] as $call => $nth) {
            foreach ([false, true] as $done) {
                $case = "{$call} {$nth}" . ($done ? ', done' : '');
                Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
                $this->panel = new FakeDashboard();
                $this->panel->offset = -18000;
                $this->sold(0, '2027-01-27 12:00:00');
                $this->panel->jobs = [];
                $count = 0;
                $this->panel->meanwhile = static function (FakeDashboard $panel, string $made) use ($call, $nth, $done, &$count): void {
                    if ($made === $call && ++$count === $nth) {
                        $panel->failing($call, PanelFailures::curl(PanelFailures::TIMEOUT), $done);
                    }
                };
                $this->provider()->listClients();
                $this->panel->meanwhile = null;
                self::assertGreaterThanOrEqual($nth, $count, "{$case}: it broke off");
                for ($read = 0; $read < 2; $read++) {
                    Carbon::setTestNow(Carbon::now()->addMinutes(10));
                    self::assertSame('2027-01-27 12:00:00', $this->read()->expiry->deadline()?->format('Y-m-d H:i:s'), $case);
                }
                self::assertSame([['date', '2027-01-27 07:00:00']], $this->jobs(), $case);
            }
        }
    }

    /**
     * The panel may show a peer without the jobs it has for as long as it keeps a list (ten seconds), longer than a read
     * waits: they are made a second time, to the same limits, and the extra ones go once no change can be at work.
     */
    public function testJobsMissingFromAListThePanelKeepsAreMadeTwiceForAWhileAndHoldThePeerToTheSame(): void
    {
        $this->sold(self::GIB, '2027-01-23 12:00:00');
        $sold = [['total_data', '1'], ['date', '2027-01-23 12:00:00']];
        $this->panel->buildsWrong(static fn(array $peers): array => array_map(static fn(array $peer): array => ['jobs' => []] + $peer, $peers));
        $this->provider()->listClients();
        self::assertSame([...$sold, ...$sold], $this->jobs());

        $this->panel->pass(10_000_000);
        Carbon::setTestNow(Carbon::now()->addMinutes(10));
        $this->provider()->listClients();
        self::assertSame($sold, $this->jobs());
    }

    /** Let in by the panel's «Allow Access» after its jobs were gone: whoever let it in, it is held to what it was sold. */
    public function testOneLetInByHandIsHeldToItsLimitsAgain(): void
    {
        $provider = $this->sold(self::GIB, '2027-01-23 12:00:00');
        $provider->setClientEnabled('amir_1', false);
        $this->panel->dropStaleJobs();
        [$this->panel->peers, $this->panel->restricted] = [$this->panel->restricted, []];

        self::assertTrue($this->read()->enabled, 'it is in');
        self::assertSame([['total_data', '1'], ['date', '2027-01-23 12:00:00']], $this->jobs());
        $this->panel->forget();
        $this->read();
        self::assertSame([], $this->panel->writes());
        $this->panel->restricted['wg0'] ??= [];

        $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB));
        self::assertSame([['total_data', '2']], $this->jobs());
    }

    /** What a renewal that broke off left: gone once no change can be at work any more, and not before. */
    public function testWhatAChangeLeftIsTakenAwayOnceItIsLongOver(): void
    {
        $provider = $this->sold(self::GIB, null);
        $this->panel->failing('POST updatePeerSettings', PanelFailures::curl(PanelFailures::TIMEOUT));
        self::assertTrue(self::failure(fn() => $provider->updateClient(new ClientSpec('amir_1', 5 * self::GIB)))->mayHaveBeenDone());
        self::assertSame(self::GIB, $this->read()->totalBytes, 'as it was, and its old job holds it to that');
        self::assertSame([['total_data', '1'], ['total_data', '5']], $this->jobs(), 'maybe a change at work');

        Carbon::setTestNow(Carbon::now()->addSeconds(12 * 8 + 121));
        $this->read();
        self::assertSame([['total_data', '1']], $this->jobs());

        // The owner's own job stays.
        $this->panel->putJob(FakeDashboard::peerKey(1), ['Field' => 'total_data', 'Value' => '3']);
        $this->read();
        self::assertCount(2, $this->panel->jobs);
    }

    /** A change lets a peer in before it makes its jobs: for that moment it looks as if they were lost. */
    public function testAPeerAChangeIsAtWorkOnIsLeftAlone(): void
    {
        $this->sold(self::GIB, null);
        $id = FakeDashboard::peerKey(1);
        $whole = $this->panel->jobs;
        $cases = [
            'its jobs came' => static fn(FakeDashboard $panel) => $panel->jobs = $whole,
            'another change of it' => static fn(FakeDashboard $panel) => $panel->peers['wg0'][$id]['notes'] = '[shop:1 quota=0 end=never until=- jobs=-,- state=on]',
            'shut out again' => static function (FakeDashboard $panel): void {
                [$panel->restricted, $panel->peers] = [$panel->peers, ['wg0' => []]];
            },
        ];
        foreach ($cases as $case => $change) {
            [$this->panel->jobs, $peers] = [[], $this->panel->peers];
            $this->panel->forget();
            $this->panel->meanwhile = static function (FakeDashboard $panel, string $call) use ($change): void {
                if ($call === 'GET getWireguardConfigurationInfo' && count($panel->requests) > 2) {
                    $change($panel);
                }
            };
            $this->read();
            self::assertSame([], $this->panel->writes(), $case);
            $this->panel->meanwhile = null;
            [$this->panel->peers, $this->panel->restricted] = [$peers, []];
        }
        // One whose making is not finished is the shop's to take back.
        $this->panel->peers['wg0'][$id]['notes'] = '[shop:1 quota=5 end=never until=- jobs=-,- state=new]';
        $this->read();
        self::assertSame([], $this->panel->writes());
    }

    /** The peer runs with nothing to end it, so it is told as no client; the others' read goes on. */
    public function testAPeerWhoseLimitsWereNotPutBackIsNoClientAndIsTriedAgain(): void
    {
        foreach (PanelFailures::all() as $case => [$failure]) {
            foreach (['findClient', 'listClients'] as $read) {
                $this->panel = new FakeDashboard();
                $this->sold(self::GIB, null);
                $this->panel->jobs = [];
                $this->panel->put('sara', ['notes' => '[shop:1 quota=0 end=never until=- jobs=-,- state=on]']);
                $this->logged->exchangeArray([]);
                $this->panel->failing('POST PeerScheduleJob', $failure);

                $provider = $this->provider();
                if ($read === 'listClients') {
                    self::assertSame(['sara'], array_map(static fn(ClientInfo $client): string => $client->name, $provider->listClients()), $case);
                    $this->panel->forget();
                }
                $lost = self::failure(fn() => $provider->findClient('amir_1'), $case);
                self::assertInstanceOf(WgDashboardApiException::class, $lost);
                self::assertFalse($lost->unavailable(), 'about this peer alone');
                self::assertStringContainsString('هنوز نتوانسته', $lost->hint);
                if ($read === 'listClients') {
                    self::assertSame([], $this->panel->calls(), 'the list has just tried');
                }
                self::assertStringStartsWith('error: Peer amir_1 of wg0', $this->logged[0] ?? '', $case);
                self::assertSame([], $this->panel->jobs);
                self::assertSame(self::GIB, $provider->findClient('amir_1')?->totalBytes, $case);
                self::assertCount(1, $this->panel->jobs, "{$case}: tried again");
            }
        }
        // The look before it, too.
        $this->panel->jobs = [];
        $this->panel->forget();
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
            if (count($panel->requests) === 3) {
                $panel->failing($call, PanelFailures::curl(PanelFailures::TIMEOUT));
            }
        };
        self::assertInstanceOf(WgDashboardApiException::class, self::failure(fn() => $this->read()));
        self::assertSame([], $this->panel->writes());
    }

    /** A renewal makes the peer's jobs anew: what a list said of it before that holds no longer. */
    public function testAPeerRenewedAfterItsLimitsWereNotPutBackIsReadAtOnce(): void
    {
        $provider = $this->sold(self::GIB, null);
        $this->panel->jobs = [];
        $this->panel->failing('POST PeerScheduleJob', PanelFailures::curl(PanelFailures::TIMEOUT));
        self::assertSame([], $provider->listClients());

        $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB));
        self::assertSame(2 * self::GIB, $provider->findClient('amir_1')?->totalBytes);
    }

    /** Bounded by its time: the rest is for the next read. Those who run unpaid come first. */
    public function testAReadMendsForAWhileThoseWhoOweFirst(): void
    {
        $record = '[shop:1 quota=1073741824 end=never until=- jobs=aaaaaaaaaaaaaaaa,- state=on]';
        for ($i = 1; $i <= 60; $i++) {
            $this->panel->put("amir_{$i}", ['notes' => $record, 'total_data' => $i % 6 === 0 ? 2 : 0, 'total_sent' => $i % 6 === 0 ? 2 : 0]);
        }
        $owe = array_keys(array_filter($this->panel->peers['wg0'], static fn(array $peer): bool => $peer['total_sent'] === 2));
        $clock = 1000.0;
        Budget::setTestNow($clock);
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call) use (&$clock): void {
            if ($call === 'POST PeerScheduleJob') {
                Budget::setTestNow($clock += 0.5);
            }
        };
        self::assertCount(20, $this->provider()->listClients(), 'those it came to');
        $first = array_column($this->panel->jobs, 'Peer');
        self::assertCount(20, $first, 'ten seconds of them');
        self::assertSame([], array_diff($owe, array_slice($first, 0, 10)), 'the ten who are past their traffic, before anyone');
        self::assertSame(1 + 7 + 1, count(array_keys($this->panel->calls(), 'GET getWireguardConfigurationInfo', true)), 'no word on a peer older than a second or so');
        self::assertCount(40, $this->provider()->listClients());
        self::assertCount(60, $this->provider()->listClients());
        self::assertCount(60, array_unique(array_column($this->panel->jobs, 'Peer')));

        // A panel that is gone is not asked for the rest.
        $this->panel->meanwhile = null;
        $this->panel->jobs = [];
        $this->panel->forget();
        $this->panel->failing('POST PeerScheduleJob', PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->provider()->listClients();
        self::assertCount(1, $this->panel->writes());
    }

    /** Peers the panel refuses every job of hold up nobody. */
    public function testThoseThatKeepFailingStarveNobody(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->panel->put("amir_{$i}", ['notes' => '[shop:1 quota=1073741824 end=never until=- jobs=aaaaaaaaaaaaaaaa,- state=on]']);
        }
        for ($i = 0; $i < 25; $i++) {
            $this->panel->failing('POST PeerScheduleJob', FakeDashboard::said('No.'));
        }
        $this->provider()->listClients();
        self::assertCount(5, $this->panel->jobs);
    }

    /**
     * A renewal that runs whole while the repair of others is at work, wherever it lands: its customer keeps the new
     * terms, and only those. The sync that repairs holds no service, so nothing keeps the two apart.
     */
    public function testARenewalDuringARepairKeepsItsNewTermsWhereverItLands(): void
    {
        $landings = [
            'before the look, after the first read' => ['GET getWireguardConfigurationInfo', 2],
            'between the look and the first repair' => ['POST PeerScheduleJob', 1],
            'in the middle of a repair' => ['POST PeerScheduleJob', 2],
            'after one repair' => ['POST PeerScheduleJob', 3],
            'in the middle of the second' => ['POST PeerScheduleJob', 4],
            'between the last repair and the last look' => ['GET getWireguardConfigurationInfo', 3],
        ];
        foreach ($landings as $case => [$at, $nth]) {
            foreach (['b', 'a'] as $renewed) {
                foreach ([[false, 5], [true, 5], [false, 1], [true, 1]] as [$fires, $quota]) {
                    $which = "{$case}, {$renewed}, {$quota} GiB" . ($fires ? ', and the old limits ran' : '');
                    $this->panel = new FakeDashboard();
                    Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
                    foreach (['a', 'b'] as $name) {
                        $this->provider()->createClient(['wg0'], new ClientSpec($name, self::GIB, self::at('2026-12-28 13:00:00')));
                        $this->panel->use($name, $quota === 1 ? 0.1 : 1, $quota === 1 ? 0.1 : 1);
                    }
                    $this->panel->jobs = [];
                    $this->panel->forget();
                    Carbon::setTestNow(Carbon::now()->addHours(3));
                    $count = 0;
                    $spec = new ClientSpec($renewed, $quota * self::GIB, self::at('2027-01-27 15:00:00'));
                    $this->panel->meanwhile = function (FakeDashboard $panel, string $call) use (&$count, $at, $nth, $spec, $fires, $which): void {
                        if ($call !== $at || ++$count !== $nth) {
                            return;
                        }
                        $panel->meanwhile = null;
                        self::assertSame($spec->totalBytes, $this->provider()->updateClient($spec)->totalBytes, $which);
                        if ($fires) {
                            // The panel's thread runs just before the last look, whatever is on the peers by then.
                            $panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
                                if ($call === 'GET getWireguardConfigurationInfo') {
                                    $panel->meanwhile = null;
                                    $panel->runJobs();
                                }
                            };
                        }
                    };
                    $this->provider()->listClients();
                    $this->panel->meanwhile = null;
                    self::assertGreaterThanOrEqual($nth, $count, "{$which}: it landed");
                    $this->panel->runJobs();
                    $jobs = $this->panel->jobs; // As that one read left them.

                    $client = $this->provider()->findClient($renewed);
                    self::assertSame([true, $quota * self::GIB, '2027-01-27'], [$client?->enabled, $client?->totalBytes, $client?->expiry->deadline()?->format('Y-m-d')], $which);
                    $in = array_column($this->panel->peers['wg0'], 'id', 'name');
                    self::assertSame([$renewed], array_keys($in), "{$which}: it runs, and the other, who did not pay, does not");
                    $its = array_filter($jobs, static fn(array $job): bool => $job['Peer'] === $in[$renewed]);
                    self::assertEqualsCanonicalizing([['total_data', (string) $quota], ['date', '2027-01-27 15:00:00']], array_values(array_map(static fn(array $job): array => [$job['Field'], $job['Value']], $its)), $which);
                }
            }
        }
    }

    /** One deleted while it was mended is said to be gone, once, and looked for no longer than that takes. */
    public function testAPeerDeletedDuringItsRepairIsSaidToBeGone(): void
    {
        $this->sold(self::GIB, '2027-01-23 12:00:00');
        $this->panel->jobs = [];
        $this->panel->meanwhile = function (FakeDashboard $panel, string $call): void {
            if ($call === 'GET getWireguardConfigurationInfo' && $panel->jobs !== []) {
                $panel->meanwhile = null;
                $this->provider()->deleteClient('amir_1');
            }
        };
        $this->provider()->listClients();
        self::assertCount(2, $this->logged, 'its limits put back, and that');
        self::assertSame('info: Peer amir_1 of wg0 on WGDashboard was deleted while its limits were put back', $this->logged[1]);
    }

    /** What was put back on a peer renewed meanwhile is taken off by a later look when the first cannot. */
    public function testOldLimitsAreTakenOffARenewedPeerThoughThePanelFailsAtFirst(): void
    {
        foreach (['DELETE PeerScheduleJob', 'GET getWireguardConfigurationInfo'] as $failing) {
            $this->panel = new FakeDashboard();
            $this->sold(self::GIB, null);
            $this->panel->jobs = [];
            $this->panel->meanwhile = function (FakeDashboard $panel, string $call) use ($failing): void {
                if ($call === 'POST PeerScheduleJob') {
                    $panel->meanwhile = null;
                    $this->provider()->updateClient(new ClientSpec('amir_1', 5 * self::GIB));
                    $panel->failing($failing, PanelFailures::curl(PanelFailures::TIMEOUT));
                }
            };
            $this->read();
            self::assertSame([['total_data', '5']], $this->jobs(), $failing);
        }
        // Nobody can say in the end: that is told by its name.
        $this->panel->jobs = [];
        $this->logged->exchangeArray([]);
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
            if ($call === 'POST PeerScheduleJob') {
                $panel->meanwhile = null;
                for ($i = 0; $i < 4; $i++) {
                    $panel->failing('GET getWireguardConfigurationInfo', PanelFailures::curl(PanelFailures::TIMEOUT));
                }
            }
        };
        $this->read();
        self::assertStringStartsWith('error: Peer amir_1 of wg0 on WGDashboard was given back', $this->logged[count($this->logged) - 1] ?? '');
    }

    /** An old end that is due runs in the middle of its own renewal: the customer paid, and is not left out. */
    public function testAnOldLimitThatRunsDuringARenewalDoesNotShutItsCustomerOut(): void
    {
        foreach (['POST PeerScheduleJob' => 2, 'POST updatePeerSettings' => 1, 'DELETE PeerScheduleJob' => 2, 'GET getWireguardConfigurationInfo' => 2] as $call => $nth) {
            for ($n = 1; $n <= $nth; $n++) {
                $this->panel = new FakeDashboard();
                Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
                $this->sold(self::GIB, '2026-12-28 13:00:00');
                Carbon::setTestNow(Carbon::now()->addHours(3));
                $count = 0;
                $this->panel->meanwhile = static function (FakeDashboard $panel, string $made) use ($call, $n, &$count): void {
                    if ($made === $call && ++$count === $n && $panel->writes() !== []) {
                        $panel->runJobs();
                    }
                };
                $client = $this->provider()->updateClient(new ClientSpec('amir_1', 5 * self::GIB, self::at('2027-01-27 15:00:00')));
                $this->panel->meanwhile = null;
                self::assertSame([true, 5 * self::GIB], [$client->enabled, $client->totalBytes], "{$call} {$n}");
                self::assertCount(1, $this->panel->peers['wg0'], "{$call} {$n}");
                self::assertSame([['total_data', '5'], ['date', '2027-01-27 15:00:00']], $this->jobs(), "{$call} {$n}");
            }
        }
        // Shut out again all the same: once more is enough, and it is a failure after the write.
        $this->panel = new FakeDashboard();
        $provider = $this->sold(self::GIB, null);
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
            if ($call === 'GET getWireguardConfigurationInfo' && $panel->writes() !== [] && ($panel->peers['wg0'] ?? []) !== []) {
                $panel->restricted['wg0'] = $panel->peers['wg0'];
                $panel->peers['wg0'] = [];
            }
        };
        self::assertTrue(self::failure(fn() => $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB)))->mayHaveBeenDone());
        self::assertSame(1, count(array_keys($this->panel->writes(), 'POST allowAccessPeers', true)));
    }

    /** No jobs and no record is "nothing holds it now", not "sold without a limit": it is listed so, and never mended. */
    public function testThoseWithoutARecordAreListedAsTheyAreAndWarnedOf(): void
    {
        $this->panel->put('amir_1');
        $id = $this->panel->put('sara');
        $this->panel->putJob($id, ['Field' => 'total_data', 'Value' => '2']);
        self::assertSame([['amir_1', 0], ['sara', 2 * self::GIB]], array_map(static fn(ClientInfo $client): array => [$client->name, $client->totalBytes], $this->provider()->listClients()));
        self::assertCount(1, $this->logged, 'one line for a list');
        self::assertStringStartsWith('warning: 2 peers on WGDashboard have no record', $this->logged[0]);

        self::assertSame(0, $this->read()->totalBytes);
        self::assertStringStartsWith('warning: Peer amir_1 of wg0 on WGDashboard has no record', $this->logged[1]);
        self::assertSame([[], []], [$this->panel->writes(), (array) $this->pauses]);
    }

    /** The panel gives a job its owner deleted no other sign than one it lost: it is put back. */
    public function testAJobItsOwnerDeletedOrGaveAnotherActionIsPutBack(): void
    {
        $this->sold(self::GIB, null);
        $id = (string) array_key_first($this->panel->jobs);
        $this->panel->jobs[$id]['Action'] = 'delete';
        self::assertSame(self::GIB, $this->read()->totalBytes);
        self::assertCount(2, $this->panel->jobs);
        $this->panel->jobs = [];
        $this->read();
        self::assertSame([['total_data', '1']], $this->jobs());
    }

    // --- switching off, whatever is in the way ---------------------------------------------------------------------

    public function testOneIsSwitchedOffThoughItsRecordIsBrokenOrItsNotesRefused(): void
    {
        $spoil = [
            'broken' => static fn(FakeDashboard $panel, string $id) => $panel->peers['wg0'][$id]['notes'] = '[shop:1 quota=oh]',
            'of a moment there is not' => static fn(FakeDashboard $panel, string $id) => $panel->peers['wg0'][$id]['notes'] = '[shop:1 quota=5 end=2027-01-27T12:00:00Z until=2027-01-27T25:00:00 jobs=-,- state=on]',
            'none, and an end nobody can read' => static function (FakeDashboard $panel, string $id): void {
                $panel->peers['wg0'][$id]['notes'] = '';
                $panel->putJob($id, ['Field' => 'date', 'Value' => '2027-01-23 12:00:00']);
            },
            'an MTU the panel refuses' => static fn(FakeDashboard $panel, string $id) => $panel->peers['wg0'][$id]['mtu'] = 1500,
        ];
        foreach ($spoil as $case => $change) {
            $this->panel = new FakeDashboard();
            $provider = $this->sold(self::GIB, null);
            $change($this->panel, FakeDashboard::peerKey(1));
            $provider->setClientEnabled('amir_1', false);
            self::assertCount(1, $this->panel->restricted['wg0'], $case);
            $provider->setClientEnabled('amir_1', false);
            self::assertCount(1, $this->panel->restricted['wg0'], "{$case}: asked again");
        }
        self::assertFalse($this->read()->enabled);

        $this->panel = new FakeDashboard();
        $provider = $this->sold(self::GIB, null);
        $this->panel->peers['wg0'][FakeDashboard::peerKey(1)]['notes'] = '[shop:';
        $this->panel->failing('POST restrictPeers', FakeDashboard::said('No.'));
        self::assertFalse(self::failure(fn() => $provider->setClientEnabled('amir_1', false))->mayHaveBeenDone(), 'and says so when it was not');
    }

    /** The panel may say of a job that is there that it has none, as another of its threads fills the list it looks in. */
    public function testARenewalNeverLeavesAnOldJobInForce(): void
    {
        $none = FakeDashboard::said('Job does not exist');
        $provider = $this->sold(self::GIB, '2027-01-02 12:00:00');
        $this->panel->failing('DELETE PeerScheduleJob', $none);
        $this->panel->failing('DELETE PeerScheduleJob', $none);
        $provider->updateClient(new ClientSpec('amir_1', 2 * self::GIB, self::at('2027-02-02 12:00:00')));
        self::assertSame([['total_data', '2'], ['date', '2027-02-02 12:00:00']], $this->jobs(), 'asked once more');

        for ($i = 0; $i < 4; $i++) {
            $this->panel->failing('DELETE PeerScheduleJob', $none);
        }
        $failure = self::failure(fn() => $provider->updateClient(new ClientSpec('amir_1', 3 * self::GIB, self::at('2027-03-02 12:00:00'))));
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone(), 'recorded, and the old jobs are there still');
        self::assertCount(4, $this->panel->jobs);
        Carbon::setTestNow(Carbon::now()->addMinutes(10));
        self::assertSame(3 * self::GIB, $this->read()->totalBytes);
        self::assertSame([['total_data', '3'], ['date', '2027-03-02 12:00:00']], $this->jobs(), 'a read takes them away');
    }

    public function testOneLeftInByAChangeThatFailedIsSaidSo(): void
    {
        $provider = $this->sold(self::GIB, null);
        $provider->setClientEnabled('amir_1', false);
        $this->panel->dropStaleJobs();
        $this->panel->failing('POST PeerScheduleJob', PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panel->failing('POST restrictPeers', PanelFailures::curl(PanelFailures::TIMEOUT));
        self::failure(fn() => $provider->setClientEnabled('amir_1', true));
        self::assertStringStartsWith('error: Peer amir_1 of wg0 on WGDashboard was let in', $this->logged[0] ?? '');

        self::assertSame(self::GIB, $this->read()->totalBytes);
        self::assertSame([['total_data', '1']], $this->jobs(), 'the next read puts its limits back');
    }

    // --- the file -------------------------------------------------------------------------------------------------

    public function testAClientsConfigIsItsFileAsThePanelWritesIt(): void
    {
        $provider = $this->sold(self::GIB, null);
        [$line] = $provider->configsOf('amir_1');
        $file = ConfigFile::read($line);
        self::assertSame('amir_1.conf', $file?->name);
        self::assertStringStartsWith("[Interface]\nPrivateKey = ", $file->text);
        $request = $this->panel->requests[array_key_last($this->panel->requests)];
        self::assertSame('id=' . rawurlencode(FakeDashboard::peerKey(1)), $request->getUri()->getQuery(), 'a key\'s + and / and = are encoded');

        $provider->setClientEnabled('amir_1', false);
        self::assertSame([], $provider->configsOf('amir_1'), 'the panel gives none to one that is shut out');
        $this->panel->put('sara', ['private_key' => '']);
        self::assertSame([], $provider->configsOf('sara'), 'a file without its key connects nobody');
        self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $provider->configsOf('nobody')));
    }

    public function testAFileThatCannotBeHandedOverWholeIsAFailure(): void
    {
        $provider = $this->sold(self::GIB, null);
        $file = static fn(mixed $text): Response => FakeDashboard::json(200, ['status' => true, 'message' => null, 'data' => ['fileName' => 'amir_1', 'file' => $text]]);

        $this->panel->failing('GET downloadPeer', $file("[Interface]\nPrivateKey = a\n[Peer]\nAllowedIPs = " . str_repeat('10.0.0.0/8, ', 300)));
        $failure = self::failure(fn() => $provider->configsOf('amir_1'));
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertStringContainsString('Endpoint Allowed IPs', $failure->hint);

        foreach (['', null, 'a page', "[Interface]\nPrivateKey = \n"] as $text) {
            $this->panel->failing('GET downloadPeer', $file($text));
            $failure = self::failure(fn() => $provider->configsOf('amir_1'));
            self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        }
    }

    /** A tunnel's file, and a peer's, are private keys: whatever shape one comes in, a failure says it in its own words. */
    public function testNoFailureQuotesAFileOfKeys(): void
    {
        $file = "# wg0\n[Interface]\nPrivateKey = SERVERKEY\n";
        $answers = [
            'the bare file' => new Response(200, ['Content-Type' => 'text/plain'], $file),
            'the same as an error' => new Response(502, ['Content-Type' => 'text/plain'], $file),
            'a refusal that quotes it' => FakeDashboard::said("Could not parse: {$file}"),
            'one with a status' => FakeDashboard::said("Could not parse: {$file}", 404),
            'a key refused' => FakeDashboard::said($file, 401),
            'a redirect' => new Response(302, ['Location' => 'https://vpn.test/?file=SERVERKEY']),
            'JSON cut short' => new Response(200, ['Content-Type' => 'application/json'], '{"status":true,"data":{"content":"' . $file),
            'JSON of another shape' => FakeDashboard::json(200, ['content' => $file]),
            'its envelope without the file' => FakeDashboard::json(200, ['status' => true, 'message' => $file, 'data' => ['text' => $file]]),
        ];
        $calls = [
            'GET getWireguardConfigurationRawFile' => static fn(ProviderInterface $p) => $p->findClient('nobody'),
            'GET downloadPeer' => static fn(ProviderInterface $p) => $p->configsOf('amir_1'),
        ];
        $this->sold(self::GIB, null);
        foreach ($calls as $call => $read) {
            foreach ($answers as $case => $answer) {
                $this->panel->failing($call, $answer);
                self::assertQuotesNoKey(self::failure(fn() => $read($this->provider()), "{$call}: {$case}"), "{$call}: {$case}");
            }
        }

        // The peers' list holds keys too: neither cut short nor too long is it quoted.
        $this->panel->failing('GET getWireguardConfigurationInfo', new Response(200, ['Content-Type' => 'application/json'], '{"status":true,"data":{"configurationInfo":{"PrivateKey":"SERVERKEY"'));
        self::assertQuotesNoKey(self::failure(fn() => $this->provider()->listClients()), 'a list cut short');
        $this->panel->put('sara', ['private_key' => str_repeat('SERVERKEY', 1000)]);
        self::assertQuotesNoKey(self::failure(fn() => $this->provider(most: 4000)->listClients()), 'a list too long');
        self::assertSame([], (array) $this->logged);
    }

    // --- helpers --------------------------------------------------------------------------------------------------

    /** Neither the failure's message nor anything it carries for the owner or the log holds a line of the file. */
    private static function assertQuotesNoKey(ProviderException $failure, string $case): void
    {
        for ($e = $failure; $e !== null; $e = $e->getPrevious()) {
            $said = implode("\n", array_filter([$e->getMessage(), ...array_values(get_object_vars($e))], is_string(...)));
            self::assertDoesNotMatchRegularExpression('/SERVERKEY|PrivateKey|\[Interface\]|# wg0/', $said, $case);
        }
    }


    /**
     * Each operation that writes: what must be there before it, the call, and the first write it sends.
     *
     * @return array<string, array{\Closure(FakeDashboard, ProviderInterface): void, \Closure(ProviderInterface): mixed, string}>
     */
    private static function operations(): array
    {
        $sold = static function (FakeDashboard $panel, ProviderInterface $provider): void {
            $provider->createClient(['wg0'], new ClientSpec('amir_1', self::GIB, self::at('2027-01-23 12:00:00')));
            $panel->use('amir_1', 0.1, 0.2);
        };
        $off = static function (FakeDashboard $panel, ProviderInterface $provider) use ($sold): void {
            $sold($panel, $provider);
            $provider->setClientEnabled('amir_1', false);
        };
        $renewed = new ClientSpec('amir_1', 2 * self::GIB, self::at('2027-02-23 12:00:00'));

        return [
            'create' => [static function (): void {}, static fn(ProviderInterface $p) => $p->createClient(['wg0'], $renewed), 'POST addPeers'],
            'update' => [$sold, static fn(ProviderInterface $p) => $p->updateClient($renewed), 'POST PeerScheduleJob'],
            'update of one that is out' => [$off, static fn(ProviderInterface $p) => $p->updateClient($renewed), 'POST allowAccessPeers'],
            'switch off' => [$sold, static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), 'POST updatePeerSettings'],
            'switch on' => [$off, static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), 'POST allowAccessPeers'],
            'delete' => [$sold, static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), 'POST deletePeers'],
            'delete of one that is out' => [$off, static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), 'POST allowAccessPeers'],
            'reset' => [$sold, static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), 'POST resetPeerData'],
            'reset of one that is out' => [$off, static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), 'POST allowAccessPeers'],
        ];
    }

    /** A client `amir_1` sold on wg0, the requests so far forgotten; the provider that sold it. */
    private function sold(int $quota, ?string $end, ?string $comment = null): ProviderInterface
    {
        $provider = $this->provider();
        $provider->createClient(['wg0'], new ClientSpec('amir_1', $quota, $end !== null ? self::at($end) : null, comment: $comment));
        $this->panel->forget();

        return $provider;
    }

    /** The client as the shop's next request reads it. */
    private function read(): ClientInfo
    {
        return $this->provider()->findClient('amir_1') ?? self::fail('the client is gone');
    }

    /** The client `amir_1` by one read or the other. */
    private function reading(string $read): ClientInfo
    {
        return $read === 'findClient' ? $this->read() : $this->provider()->listClients()[0] ?? self::fail('the client is not listed');
    }

    /** @return list<array{string|null, string|null}> The field and value of each job on the panel, in the order made */
    private function jobs(): array
    {
        return array_values(array_map(static fn(array $job): array => [$job['Field'], $job['Value']], $this->panel->jobs));
    }

    /** The notes of the first peer there is. */
    private function notes(): string
    {
        $peers = ($this->panel->peers['wg0'] ?? []) + ($this->panel->restricted['wg0'] ?? []);
        $notes = $peers[FakeDashboard::peerKey(1)]['notes'] ?? null;

        return is_string($notes) ? $notes : self::fail('no such peer');
    }

    private static function text(\Stringable $body, string $field): mixed
    {
        $json = json_decode((string) $body, true);

        return is_array($json) ? $json[$field] ?? null : null;
    }

    private static function at(string $utc): Expiry
    {
        return Expiry::at(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));
    }

    /**
     * @param int|null $most The most of an answer read
     * @param list<string> $known The tunnels the shop knows of the panel
     * @param Client|null $client Another panel than the one played
     */
    private function provider(string $key = FakeDashboard::KEY, ?int $most = null, array $known = [], ?Client $client = null): ProviderInterface
    {
        $connection = new PanelConnection('https://vpn.test:10086', timeout: 12, secrets: [$key]);
        $this->pauses = new \ArrayObject();
        $sleeper = new class ($this->pauses, $this->panel) implements Sleeper {
            /** @param \ArrayObject<int, int> $pauses */
            public function __construct(private readonly \ArrayObject $pauses, private readonly FakeDashboard $panel) {}

            public function sleep(int $seconds): void
            {
                $this->usleep($seconds * 1_000_000);
            }

            public function usleep(int $microseconds): void
            {
                $this->pauses->append($microseconds);
                $this->panel->pass($microseconds);
            }
        };

        return new WgDashboardProvider(new WgDashboardClient(new PanelHttp($client ?? $this->panel->client(), new NullLogger(), $most), $connection, new PanelCredentials(AuthMode::Token, token: $key)), $connection, $this->log, $sleeper, static fn(): array => $known);
    }
}
