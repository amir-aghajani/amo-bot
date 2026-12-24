<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\ThreeXui;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\ThreeXui\DTO\ClientPayload;
use App\Modules\Providers\Drivers\ThreeXui\DTO\ClientRecord;
use App\Modules\Providers\Drivers\ThreeXui\DTO\PanelSettings;
use App\Modules\Providers\Drivers\ThreeXui\Support\ExpiryTime;
use App\Modules\Providers\Drivers\ThreeXui\ThreeXuiDriver;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * The generic ProviderInterface on the 3x-ui v3 clients API, and the mapping it relies on.
 */
final class ThreeXuiProviderTest extends TestCase
{
    use CatchesPanelFailures;

    /** The subscription server as a healthy panel describes it: TLS on 2096 under /sub/. */
    private const SUB_SETTINGS = ['subEnable' => true, 'subDomain' => '', 'subPort' => 2096, 'subPath' => '/sub/', 'subCertFile' => '/c.pem', 'subKeyFile' => '/k.pem'];

    private FakePanel $panel;

    public function testCreateClientAttachesToTheInboundsAndReadsTheRowBack(): void
    {
        $expires = new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC'));
        $provider = $this->provider([
            self::ok(null), // clients/add
            self::ok(self::wrapped(self::record(['email' => 'amir_1']), inboundIds: [3, 5])), // clients/get: the row inside its envelope
            self::ok(['up' => 1024, 'down' => 4096, 'enable' => true]), // clients/traffic, since the envelope carries none
            self::ok(self::SUB_SETTINGS), // setting/all, for the link
        ]);

        $info = $provider->createClient(['3', '5', '3'], new ClientSpec(
            name: 'amir_1',
            totalBytes: 50 * 1024 ** 3,
            expiry: Expiry::at($expires),
            ipLimit: 2,
            telegramId: 4242,
            comment: 'Ali',
        ));

        $add = $this->panel->params(0);
        self::assertSame('/panel/api/clients/add', $this->panel->request(0)->getUri()->getPath());
        self::assertSame([3, 5], $add['inboundIds'], 'the keys are the panel\'s numeric ids, each once');
        self::assertSame('amir_1', $add['client']['email']);
        self::assertSame(50 * 1024 ** 3, $add['client']['totalGB']);
        self::assertSame($expires->getTimestamp() * 1000, $add['client']['expiryTime']);
        self::assertSame(2, $add['client']['limitIp']);
        self::assertSame(4242, $add['client']['tgId']);
        self::assertSame('Ali', $add['client']['comment']);
        self::assertSame('', $add['client']['subId'], 'the panel mints the subscription id');
        self::assertArrayNotHasKey('id', $add['client'], 'and the uuid');

        self::assertSame('/panel/api/clients/get/amir_1', $this->panel->request(1)->getUri()->getPath());
        self::assertCount(4, $this->panel->calls(), 'a read-back does not ask who is online');
        self::assertSame('amir_1', $info->name);
        self::assertSame([1024, 4096], [$info->uploadBytes, $info->downloadBytes]);
        self::assertSame('https://panel.test:2096/sub/sub-1', $info->subscriptionUrl, 'the link as the panel builds it, from its settings and the minted id');
        self::assertEquals($expires, $info->expiry->deadline());
        self::assertNull($info->online);
    }

    public function testATermFromTheFirstConnectionIsANegativeExpiryTime(): void
    {
        $provider = $this->provider([
            self::ok(null),
            self::ok(self::wrapped(self::record(['expiryTime' => -30 * 86400 * 1000]), inboundIds: [3])),
            self::ok(['up' => 0, 'down' => 0, 'enable' => true]),
            self::ok(self::SUB_SETTINGS),
        ]);

        $info = $provider->createClient(['3'], new ClientSpec(name: 'amir_1', expiry: Expiry::afterFirstUse(30 * 86400)));

        self::assertSame(-30 * 86400 * 1000, $this->panel->params(0)['client']['expiryTime'], 'the panel starts counting at the first traffic');
        self::assertNull($info->expiry->deadline(), 'no deadline yet');
        self::assertSame(30 * 86400, $info->expiry->pendingSeconds());
    }

    public function testAClientThePanelTookButCannotShowComesBackWithoutALink(): void
    {
        $provider = $this->provider([
            self::ok(null),
            new Response(200, [], '{"success":false,"msg":"client not found"}'),
        ]);

        $info = $provider->createClient(['3'], new ClientSpec(name: 'x', totalBytes: 7));

        self::assertSame('x', $info->name);
        self::assertSame(7, $info->totalBytes);
        self::assertNull($info->subscriptionUrl, 'only the panel knows the link it minted: no link, no sale');
        self::assertCount(2, $this->panel->calls(), 'nothing more is asked about a client the panel cannot show');
    }

    public function testAClientIsMadeSwitchedOnOrOffAsItsSpecSays(): void
    {
        $provider = $this->provider([
            self::ok(null),
            self::ok(self::wrapped(self::record(['email' => 'amir_1', 'enable' => false]), inboundIds: [3])),
            self::ok(['up' => 0, 'down' => 0, 'enable' => false]),
            self::ok(self::SUB_SETTINGS),
            self::ok(null),
            self::ok(self::wrapped(self::record(['email' => 'amir_2']), inboundIds: [3])),
            self::ok(['up' => 0, 'down' => 0, 'enable' => true]),
        ]);

        $off = $provider->createClient(['3'], new ClientSpec(name: 'amir_1', enabled: false));
        $provider->createClient(['3'], new ClientSpec(name: 'amir_2'));

        self::assertFalse($this->panel->params(0)['client']['enable'], 'one call: no switch after it');
        self::assertFalse($off->enabled);
        self::assertTrue($this->panel->params(4)['client']['enable']);
        self::assertSame(['POST /panel/api/clients/add', 'GET /panel/api/clients/get/amir_1', 'GET /panel/api/clients/traffic/amir_1', 'POST /panel/api/setting/all', 'POST /panel/api/clients/add', 'GET /panel/api/clients/get/amir_2', 'GET /panel/api/clients/traffic/amir_2'], $this->panel->calls());
    }

    public function testAReadAfterAWriteThePanelTookFailsAsOneAfterTheWrite(): void
    {
        $provider = $this->provider([self::ok(null)]);
        $this->panel->refuse(PanelFailures::curl('cURL error 7: Failed to connect to panel.test port 2053: Connection refused'));

        try {
            $provider->createClient(['3'], new ClientSpec(name: 'amir_1'));
            self::fail('the read after the add failed');
        } catch (ProviderException $e) {
            self::assertTrue($e->mayHaveBeenDone(), 'the client was made: whoever asked looks before making another');
        }

        // A traffic read the panel refuses, after an update.
        $provider = $this->provider([self::ok(self::wrapped(self::record(), inboundIds: [3])), self::ok(null), self::ok(self::wrapped(self::record(), inboundIds: [3])), new Response(200, [], '{"success":false,"msg":"database is locked"}')]);
        try {
            $provider->updateClient(new ClientSpec(name: 'alice', totalBytes: 7));
            self::fail('the read after the update failed');
        } catch (ProviderException $e) {
            self::assertTrue($e->mayHaveBeenDone());
            self::assertSame('POST /panel/api/clients/update/alice', $this->panel->calls()[1], 'the update went through');
        }

        // The write itself refused is no write.
        $provider = $this->provider([new Response(200, [], '{"success":false,"msg":"Duplicate email: amir_1"}')]);
        try {
            $provider->createClient(['3'], new ClientSpec(name: 'amir_1'));
            self::fail('the add was refused');
        } catch (PanelApiException $e) {
            self::assertFalse($e->mayHaveBeenDone());
        }
    }

    public function testCreatingAClientWithoutAnInboundIsTheCallersMistake(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->provider([])->createClient([], new ClientSpec(name: 'x'));
    }

    public function testFindClientAsksWhoIsOnlineOnlyWhenPresenceIsWanted(): void
    {
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(), inboundIds: [3])),
            self::ok(['bob', 'carol']), // onlines
            self::ok(['up' => 1, 'down' => 2, 'enable' => true, 'lastOnline' => 1735680000000]),
            self::ok(self::SUB_SETTINGS),
        ]);

        $info = $provider->findClient('alice', presence: true);

        self::assertSame('/panel/api/clients/onlines', $this->panel->request(1)->getUri()->getPath());
        self::assertNotNull($info);
        self::assertFalse($info->online);
        self::assertSame(1735680000, $info->lastOnlineAt?->getTimestamp());
        self::assertSame([1, 2], [$info->uploadBytes, $info->downloadBytes]);

        $provider = $this->provider([self::ok(self::wrapped(self::record(), inboundIds: [3])), self::ok(['up' => 0, 'down' => 0]), self::ok(self::SUB_SETTINGS)]);
        self::assertNull($provider->findClient('alice')?->online, 'not asked: nobody can tell');
        self::assertNotContains('POST /panel/api/clients/onlines', $this->panel->calls());
    }

    public function testTheLinkIsMissingWhenThePanelServesNoSubscriptions(): void
    {
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(), inboundIds: [3])),
            self::ok(['alice']), // onlines
            self::ok(['up' => 0, 'down' => 0, 'enable' => true]),
            self::ok(['subEnable' => false]),
        ]);

        $info = $provider->findClient('alice', presence: true);

        self::assertNotNull($info);
        self::assertNull($info->subscriptionUrl);
        self::assertTrue($info->online);
    }

    public function testFindClientIsNullWhenThePanelHasNone(): void
    {
        $provider = $this->provider([new Response(200, [], '{"success":false,"msg":"Client not found"}')]);

        self::assertNull($provider->findClient('ghost'));
    }

    public function testARefusedReadIsNoAnswerRatherThanAClientThatIsGone(): void
    {
        // Read as "gone", it would mark the customer's service deleted.
        $provider = $this->provider([new Response(200, [], '{"success":false,"msg":"database is locked"}')]);

        try {
            $provider->findClient('alice');
            self::fail('a refusal must surface');
        } catch (PanelApiException $e) {
            self::assertSame('database is locked', $e->panelMessage);
        }
    }

    public function testARowWhoseCountersThePanelKeepsNoneOfReadsAsUnused(): void
    {
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(), inboundIds: [3])),
            new Response(200, [], '{"success":false,"msg":"client traffic not found"}'),
            self::ok(self::SUB_SETTINGS),
        ]);

        $info = $provider->findClient('alice');

        self::assertSame([0, 0], [$info?->uploadBytes, $info?->downloadBytes]);
        self::assertSame('https://panel.test:2096/sub/sub-1', $info?->subscriptionUrl);
    }

    public function testACounterReadThePanelRefusesSurfaces(): void
    {
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(), inboundIds: [3])),
            new Response(200, [], '{"success":false,"msg":"database is locked"}'),
        ]);

        $this->expectException(PanelApiException::class);
        $provider->findClient('alice');
    }

    public function testARowWhoseNumbersComeAsTextReadsTheSame(): void
    {
        $provider = $this->provider([
            self::ok([self::record(['totalGB' => '53687091200', 'expiryTime' => '1893456000000', 'enable' => 'true', 'limitIp' => '2', 'traffic' => ['up' => '1024', 'down' => '4096', 'enable' => '1']])]),
            self::ok(self::SUB_SETTINGS),
        ]);

        [$client] = $provider->listClients();

        self::assertSame([53687091200, 1893456000, true, 1024, 4096], [$client->totalBytes, $client->expiry->deadline()?->getTimestamp(), $client->enabled, $client->uploadBytes, $client->downloadBytes]);
    }

    public function testUpdateClientKeepsWhatThePanelHasAndReplacesTheLimits(): void
    {
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(['flow' => 'xtls-rprx-vision', 'comment' => 'old', 'limitHwid' => 3, 'enable' => false]), inboundIds: [3])), // get
            self::ok(null),                                                                                                          // update
            self::ok(self::record(['totalGB' => 99])),                                                                               // read back (a flat row maps too)
            self::ok(self::SUB_SETTINGS),
        ]);

        $info = $provider->updateClient(new ClientSpec(name: 'alice', totalBytes: 99, ipLimit: 3));

        $sent = $this->panel->params(1);
        self::assertSame('/panel/api/clients/update/alice', $this->panel->request(1)->getUri()->getPath());
        self::assertSame('e18c9a96-71bf-48d4-933f-8b9a46d4290c', $sent['id'], 'the uuid survives the update');
        self::assertSame('sub-1', $sent['subId'], 'so does the subscription id');
        self::assertSame(99, $sent['totalGB']);
        self::assertSame(3, $sent['limitIp']);
        self::assertSame(3, $sent['limitHwid'], 'what the spec does not cover stays as the panel had it');
        self::assertTrue($sent['enable'], 'an update switches the client on (one the panel ended, renewed)');
        self::assertSame('xtls-rprx-vision', $sent['flow']);
        self::assertSame('old', $sent['comment']);
        self::assertSame(99, $info->totalBytes);
        self::assertSame('https://panel.test:2096/sub/sub-1', $info->subscriptionUrl);
    }

    public function testAnUpdateKeepsAClientSwitchedOffWhenItsSpecSaysSo(): void
    {
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(['enable' => false]), inboundIds: [3])), // get
            self::ok(null),                                                           // update
            self::ok(self::record(['enable' => false])),                              // read back
            self::ok(self::SUB_SETTINGS),
        ]);

        $info = $provider->updateClient(new ClientSpec(name: 'alice', totalBytes: 99, enabled: false));

        self::assertFalse($this->panel->params(1)['enable'], 'a relabel or a take-back never switches it on');
        self::assertFalse($info->enabled);
    }

    /** The Telegram id is the owner's: a new owner's, or none (0) for one without Telegram — never the previous owner's. */
    public function testAnUpdateGivesTheClientItsOwnersTelegramIdOrNone(): void
    {
        foreach ([[5151, 5151], [null, 0]] as [$telegramId, $sent]) {
            $provider = $this->provider([
                self::ok(self::wrapped(self::record(), inboundIds: [3])), // get: the previous owner's 4242
                self::ok(null),                                          // update
                self::ok(self::record()),                                // read back
                self::ok(self::SUB_SETTINGS),
            ]);

            $provider->updateClient(new ClientSpec(name: 'alice', telegramId: $telegramId));

            self::assertSame($sent, $this->panel->params(1)['tgId'], 'so 3x-ui\'s own bot tells no one else about it');
        }
    }

    public function testUpdatingAClientThatIsGoneIsNotFound(): void
    {
        $provider = $this->provider([new Response(200, [], '{"success":false,"msg":"Client not found"}')]);

        $this->expectException(NotFoundException::class);
        $provider->updateClient(new ClientSpec(name: 'ghost'));
    }

    public function testRotatingCredentialsSendsNewSecretsOnACopyOfTheRow(): void
    {
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(['flow' => 'xtls-rprx-vision']), inboundIds: [3, 5])), // get
            self::ok(null),                                                                            // update
            self::ok(self::record(['uuid' => '0b7c2b2e-4b1a-4f6c-9d2a-1c3e5f7a9b1d', 'subId' => '5d1f0c3a-7e2b-4a9c-8f6d-2b4e6a8c0e1f'])), // read back
            self::ok(self::SUB_SETTINGS),
        ]);

        $info = $provider->rotateClientCredentials('alice');

        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';
        $sent = $this->panel->params(1);
        self::assertSame('/panel/api/clients/update/alice', $this->panel->request(1)->getUri()->getPath());
        self::assertNotSame('e18c9a96-71bf-48d4-933f-8b9a46d4290c', $sent['id'], 'a new uuid');
        self::assertMatchesRegularExpression($uuid, $sent['id']);
        self::assertNotSame('pw', $sent['password'], 'a new password, since the row had one');
        self::assertSame(32, strlen((string) base64_decode($sent['password'], true)), 'valid as a 2022 key');
        self::assertMatchesRegularExpression($uuid, $sent['subId'], 'a new subscription id, a uuid as the panel mints them');
        self::assertNotSame('sub-1', $sent['subId']);
        self::assertArrayNotHasKey('auth', $sent, 'no hysteria auth to rotate on this row');
        // Everything else rides along untouched.
        self::assertSame(53687091200, $sent['totalGB']);
        self::assertSame(1893456000000, $sent['expiryTime']);
        self::assertSame([2, 4242, 'Ali', 'xtls-rprx-vision', true], [$sent['limitIp'], $sent['tgId'], $sent['comment'], $sent['flow'], $sent['enable']]);

        self::assertSame('https://panel.test:2096/sub/5d1f0c3a-7e2b-4a9c-8f6d-2b4e6a8c0e1f', $info->subscriptionUrl, 'the link carries the id the panel stored');
    }

    public function testRotatingAHysteriaClientGivesItANewAuthAndKeepsWhatThePanelDerives(): void
    {
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(['uuid' => '', 'password' => '', 'auth' => 'old-auth', 'secret' => 'ee1234']), inboundIds: [3])),
            self::ok(null),
            self::ok(self::record(['uuid' => '', 'password' => '', 'auth' => 'new-auth', 'subId' => 'sub-2'])),
            self::ok(self::SUB_SETTINGS),
        ]);

        $provider->rotateClientCredentials('alice');

        $sent = $this->panel->params(1);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\z/', (string) $sent['auth'], 'a new hysteria auth');
        self::assertArrayNotHasKey('id', $sent, 'no uuid on this row: none is made up');
        self::assertArrayNotHasKey('password', $sent);
        self::assertSame('ee1234', $sent['secret'], 'an mtproto secret is the panel\'s to derive: it stays');
    }

    public function testSwitchesAndDeleteUseTheClientEndpointsAndTheirRefusalsSurface(): void
    {
        $provider = $this->provider([
            self::ok(['changed' => 1, 'skipped' => []]),
            self::ok(['changed' => 0, 'skipped' => [['email' => 'alice', 'reason' => 'client not found']]]),
            self::ok(['changed' => 0, 'skipped' => [], 'errors' => ['inbound 3 is on an offline node']]),
            self::ok(null),
            new Response(200, [], '{"success":false,"msg":"client not found"}'),
        ]);

        $provider->setClientEnabled('alice', false);
        self::assertSame('/panel/api/clients/bulkDisable', $this->panel->request(0)->getUri()->getPath());
        self::assertSame(['emails' => ['alice']], $this->panel->params(0));

        try {
            $provider->setClientEnabled('alice', true);
            self::fail('a skipped client must surface');
        } catch (NotFoundException $e) {
            self::assertStringContainsString('alice', $e->getMessage());
        }

        try {
            $provider->setClientEnabled('alice', true);
            self::fail('an error must surface');
        } catch (PanelApiException $e) {
            self::assertSame('inbound 3 is on an offline node', $e->panelMessage);
        }

        $provider->deleteClient('alice');
        self::assertSame('/panel/api/clients/del/alice', $this->panel->request(3)->getUri()->getPath());

        $this->expectException(NotFoundException::class);
        $provider->deleteClient('alice'); // the panel no longer has it: the contract's "gone already"
    }

    public function testResettingTheCountersUsesTheClientsOwnEndpoint(): void
    {
        $provider = $this->provider([self::ok(null), new Response(200, [], '{"success":false,"msg":"Client not found"}')]);

        $provider->resetClientTraffic('alice');
        self::assertSame(['POST /panel/api/clients/resetTraffic/alice'], $this->panel->calls());

        $this->expectException(NotFoundException::class);
        $provider->resetClientTraffic('alice');
    }

    public function testListClientsReadsEveryRowWithItsCountersAtOnce(): void
    {
        $provider = $this->provider([
            self::ok([self::record(), self::record(['email' => 'bob', 'subId' => 'sub-2', 'traffic' => null])]), // clients/list
            self::ok(self::SUB_SETTINGS),                                                                      // setting/all, once for every link
            self::ok(['up' => 10, 'down' => 20, 'enable' => true]),                                            // clients/traffic: bob's row came without counters
        ]);

        $clients = $provider->listClients();

        self::assertSame('/panel/api/clients/list', $this->panel->request(0)->getUri()->getPath());
        self::assertCount(3, $this->panel->calls(), 'one read for the list, one for the links, one for the row without counters');
        self::assertSame(['alice', 'bob'], array_map(static fn(ClientInfo $client): string => $client->name, $clients));
        self::assertSame([5120, 30], array_map(static fn(ClientInfo $client): int => $client->uploadBytes + $client->downloadBytes, $clients));
        self::assertNull($clients[0]->online, 'presence is not asked for a list');
        self::assertSame('https://panel.test:2096/sub/sub-2', $clients[1]->subscriptionUrl);
    }

    public function testASubscriptionLinkIsTheRowWithItsSubscriptionIdFromOneReadOfTheList(): void
    {
        $provider = $this->provider([
            self::ok([self::record(['subId' => 'kq3xj8vr2mn9pl4w']), self::record(['email' => 'bob', 'uuid' => '0b0b0b0b-71bf-48d4-933f-8b9a46d4290c', 'subId' => 'zx5yc7vb9nm1qw3e', 'limitIp' => 3])]),
            self::ok(self::SUB_SETTINGS),
        ]);

        $client = $provider->findClientByLink(self::link('https://panel.test:2096/sub/zx5yc7vb9nm1qw3e?format=json'));

        self::assertSame(['GET /panel/api/clients/list', 'POST /panel/api/setting/all'], $this->panel->calls(), 'the list once, and the settings for its link');
        self::assertSame('bob', $client?->name);
        self::assertSame(3, $client->ipLimit, 'the row\'s IP limit');
        self::assertSame([1024, 4096], [$client->uploadBytes, $client->downloadBytes]);
        self::assertSame('https://panel.test:2096/sub/zx5yc7vb9nm1qw3e', $client->subscriptionUrl);
        self::assertNull($client->online, 'presence is not asked');
    }

    public function testAConfigIsTheRowWithItsIdPasswordOrAuth(): void
    {
        $rows = [
            self::record(['subId' => 'kq3xj8vr2mn9pl4w']),
            self::record(['email' => 'carol', 'uuid' => '', 'password' => 'Tr0jan-Pass-1', 'subId' => 'c4r0lc4r0lc4r0l1']),
            self::record(['email' => 'dave', 'uuid' => '', 'password' => '', 'auth' => 'Hy2-Auth-Secret', 'subId' => 'd4v3d4v3d4v3d4v3']),
            self::record(['email' => 'erin', 'uuid' => '', 'password' => 'Zx5Yc7Vb9Nm1Qw3Er5Ty7U==', 'subId' => '3r1n3r1n3r1n3r1n']),
        ];
        $sip2022 = 'ss://' . base64_encode('2022-blake3-aes-128-gcm:Kq3XJ8vR2mN9pL4wT6yB1A==:Zx5Yc7Vb9Nm1Qw3Er5Ty7U==') . '@panel.test:443#erin';

        foreach ([
            'vless, its id in capitals' => ['vless://E18C9A96-71BF-48D4-933F-8B9A46D4290C@panel.test:443?type=tcp#alice', 'alice'],
            'trojan, its password' => ['trojan://Tr0jan-Pass-1@panel.test:443#carol', 'carol'],
            'hysteria2, its auth' => ['hysteria2://Hy2-Auth-Secret@panel.test:443/?sni=x#dave', 'dave'],
            'Shadowsocks 2022, the user\'s half of the key' => [$sip2022, 'erin'],
        ] as $case => [$config, $name]) {
            $provider = $this->provider([self::ok($rows), self::ok(self::SUB_SETTINGS)]);

            self::assertSame($name, $provider->findClientByLink(self::link($config))?->name, $case);
        }
    }

    public function testASecretSetToTheClientsOwnNameFindsNothingButItsIdStillDoes(): void
    {
        // Support named the client and gave it its name as a subscription id and passwords: anyone who knows the name
        // could send them.
        $rows = [self::record(['email' => 'Manual-Client-1', 'subId' => 'manual-client-1', 'password' => 'MANUAL-CLIENT-1', 'auth' => 'manual-client-1'])];
        foreach ([
            'its name as its subscription id' => 'https://panel.test:2096/sub/manual-client-1',
            'its name as a trojan password, in another case' => 'trojan://MANUAL-CLIENT-1@panel.test:443',
            'its name as hysteria2\'s auth' => 'hysteria2://manual-client-1@panel.test:443',
        ] as $case => $link) {
            $provider = $this->provider([self::ok($rows)]);

            self::assertNull($provider->findClientByLink(self::link($link)), $case);
        }

        $provider = $this->provider([self::ok($rows), self::ok(self::SUB_SETTINGS)]);
        self::assertSame('Manual-Client-1', $provider->findClientByLink(self::link('vless://e18c9a96-71bf-48d4-933f-8b9a46d4290c@panel.test:443'))?->name, 'its id is the panel\'s own');
    }

    public function testALinkNoRowHasIsNoneAfterOneRead(): void
    {
        $rows = [self::record(['subId' => 'kq3xj8vr2mn9pl4w'])];
        foreach ([
            'another subscription id' => 'https://panel.test:2096/sub/zx5yc7vb9nm1qw3e',
            'a client\'s id where its subscription id goes' => 'https://panel.test:2096/sub/e18c9a96-71bf-48d4-933f-8b9a46d4290c',
            'a client\'s subscription id as a config\'s password' => 'trojan://kq3xj8vr2mn9pl4w@panel.test:443',
            'another id' => 'vless://0b0b0b0b-71bf-48d4-933f-8b9a46d4290c@panel.test:443',
        ] as $case => $link) {
            $provider = $this->provider([self::ok($rows)]);

            self::assertNull($provider->findClientByLink(self::link($link)), $case);
            self::assertSame(['GET /panel/api/clients/list'], $this->panel->calls(), $case);
        }
    }

    public function testConfigsAreTheLinksTheClientsSubscriptionServesReadByItsSubscriptionId(): void
    {
        $vmess = 'vmess://' . base64_encode((string) json_encode(['v' => '2', 'ps' => 'DE-alice', 'add' => 'panel.test', 'port' => 8080, 'id' => 'e18c9a96-71bf-48d4-933f-8b9a46d4290c', 'aid' => 0, 'net' => 'ws', 'type' => 'none', 'host' => '', 'path' => '/ws', 'tls' => 'none']));
        $reality = 'vless://e18c9a96-71bf-48d4-933f-8b9a46d4290c@panel.test:443?type=tcp&encryption=none&security=reality&pbk=Zx5Yc7Vb9Nm1Qw3Er5Ty7Ui9Op1As3Df5Gh7Jk9Lz1&fp=chrome&sni=www.speedtest.net&sid=6ba85179e30d4fc2&spx=%2F&flow=xtls-rprx-vision#DE-alice?serverDescription=R2VybWFueQ==';
        $external = 'trojan://Ext-Pass-9@cdn.example.com:443?security=tls&sni=cdn.example.com&type=ws&path=%2Ft#CDN';
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(['subId' => 'kq3xj8vr2mn9pl4w']), inboundIds: [3, 5])),
            self::ok([$reality, $vmess, '', $external, $reality]),
        ]);

        $configs = $provider->configsOf('alice');

        self::assertSame(['GET /panel/api/clients/get/alice', 'GET /panel/api/clients/subLinks/kq3xj8vr2mn9pl4w'], $this->panel->calls(), 'the row for its subscription id, then its links: no settings, no counters');
        self::assertSame([$reality, $vmess, $external], $configs, 'as the panel gives them — a remark\'s description tail too —, each once, an admin\'s outside link kept');
    }

    public function testAClientWithoutASubscriptionIdHasTheLinksOfEveryInboundItIsOn(): void
    {
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(['email' => 'amir+1', 'subId' => '']), inboundIds: [3])),
            self::ok(['vless://e18c9a96-71bf-48d4-933f-8b9a46d4290c@panel.test:443?type=tcp&security=none#amir%2B1']),
        ]);

        self::assertSame(['vless://e18c9a96-71bf-48d4-933f-8b9a46d4290c@panel.test:443?type=tcp&security=none#amir%2B1'], $provider->configsOf('amir+1'));
        self::assertSame('/panel/api/clients/links/amir%2B1', $this->panel->request(1)->getUri()->getPath(), 'by its email, as one path part: no subscription id to ask by');
        self::assertCount(2, $this->panel->calls());
    }

    public function testNoLinksAndPseudoConfigsAreNoConfigs(): void
    {
        // A subscription with nothing to serve answers null.
        $provider = $this->provider([self::ok(self::wrapped(self::record(), inboundIds: [3])), self::ok(null)]);
        self::assertSame([], $provider->configsOf('alice'));

        // An inbound without an address of its own on a panel the shop reaches by a loopback name: «localhost».
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(['subId' => '']), inboundIds: [3, 5])),
            self::ok([
                'vless://e18c9a96-71bf-48d4-933f-8b9a46d4290c@localhost:443?type=tcp&security=none#DE-alice',
                'socks://dXNlcjpwYXNz@192.0.2.1:1#%E2%84%B9%EF%B8%8F%20info',
                'hysteria2://Hy2-Auth-Secret@de.example.com:8443?sni=de.example.com#DE-hy2',
                'https://sub.example.com/sub/kq3xj8vr2mn9pl4w',
            ]),
        ]);
        self::assertSame(['hysteria2://Hy2-Auth-Secret@de.example.com:8443?sni=de.example.com#DE-hy2'], $provider->configsOf('alice'));
    }

    public function testConfigsOfAClientThePanelDoesNotHaveIsNotFound(): void
    {
        $provider = $this->provider([new Response(200, [], '{"success":false,"msg":"Client not found"}')]);
        try {
            $provider->configsOf('ghost');
            self::fail('no such client');
        } catch (NotFoundException) {
            self::assertCount(1, $this->panel->calls(), 'no links asked for a client the panel has not');
        }

        // Deleted between the row and its links: the links' "record not found", and the client's own read after it.
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(['subId' => '']), inboundIds: [3])),
            self::refused('Failed to obtain (record not found)'),
            self::refused('Failed to obtain (record not found)'),
        ]);
        $this->expectException(NotFoundException::class);
        $provider->configsOf('alice');
    }

    /** @return iterable<string, array{string}> Refusals that say nothing of the client, for all their "not found"s */
    public static function noWordOnTheClient(): iterable
    {
        yield 'its database without a table' => ['Failed to obtain (no such table: clients)'];
        yield 'or a column' => ['Failed to obtain (no such column: clients.reset_max)'];
        yield 'its database file unopened' => ['Failed to obtain (unable to open database file: no such file or directory)'];
        yield 'another database\'s table' => ['Failed to obtain (relation "clients" does not exist)'];
        yield 'an inbound' => ['Something went wrong (inbound not found)'];
        yield 'a page of its own' => ['404 page not found'];
        yield 'the client not in an inbound' => ['Client Not Found In Inbound For ID: 7'];
        yield 'nothing' => [''];
    }

    /** The client is gone only in the panel's own words for it: read as gone, its service would be marked deleted for good. */
    #[DataProvider('noWordOnTheClient')]
    public function testARefusalThatDoesNotNameTheClientMissingIsNeverTheClientGone(string $said): void
    {
        foreach ([200, 404] as $status) {
            $calls = [
                'read' => static fn(ProviderInterface $panel) => $panel->findClient('alice'),
                'switched' => static fn(ProviderInterface $panel) => $panel->setClientEnabled('alice', false),
                'reset' => static fn(ProviderInterface $panel) => $panel->resetClientTraffic('alice'),
                'deleted' => static fn(ProviderInterface $panel) => $panel->deleteClient('alice'),
            ];
            foreach ($calls as $case => $call) {
                try {
                    $call($this->provider([self::refused($said, $status)]));
                    self::fail("{$case}: a refusal must surface");
                } catch (PanelApiException $e) {
                    self::assertSame($said, $e->panelMessage, $case);
                }
            }
        }
        $this->expectException(PanelApiException::class);
        $this->provider([self::ok(['changed' => 0, 'skipped' => [['email' => 'alice', 'reason' => $said]]])])->setClientEnabled('alice', true);
    }

    /**
     * A write that missed a record, not said which, or the client's counters: the client is gone only when its own read
     * says so — an inbound of its may be what was missed.
     */
    public function testAWriteThatMissedARecordAsksForTheClientBeforeItIsGone(): void
    {
        foreach (['Something went wrong (record not found)', 'client traffic not found'] as $said) {
            $provider = $this->provider([self::refused($said), self::ok(self::wrapped(self::record(), inboundIds: [3]))]);
            try {
                $provider->deleteClient('alice');
                self::fail('still there: a refusal');
            } catch (PanelApiException $e) {
                self::assertSame([$said, false], [$e->panelMessage, $e->mayHaveBeenDone()]);
            }
            self::assertSame(['POST /panel/api/clients/del/alice', 'GET /panel/api/clients/get/alice'], $this->panel->calls());

            try {
                $this->provider([self::refused($said), self::refused('Failed to obtain (record not found)')])->deleteClient('alice');
                self::fail('gone');
            } catch (NotFoundException) {
            }

            try {
                $this->provider([self::refused($said), self::refused('database is locked')])->deleteClient('alice');
                self::fail('not known: the refusal as it was');
            } catch (PanelApiException $e) {
                self::assertSame($said, $e->panelMessage);
            }
        }
    }

    /** A gateway may answer in an envelope of its own: without 3x-ui's words, a 5xx to a write is no verdict of the panel's. */
    public function testAGatewaysErrorInAnEnvelopeOfItsOwnMayHaveComeAfterTheWrite(): void
    {
        foreach (['{"success":false,"errors":[{"code":504}]}' => true, '{"success":false,"msg":"port in use"}' => false] as $body => $maybe) {
            try {
                $this->provider([new Response(504, ['Content-Type' => 'application/json'], $body)])->createClient(['3'], new ClientSpec('alice'));
                self::fail($body);
            } catch (PanelApiException $e) {
                self::assertSame($maybe, $e->mayHaveBeenDone(), $body);
            }
        }
    }

    /** The panel lists its clients in one answer: one too large for the host leaves them to be asked for one by one. */
    public function testAListTooLargeForTheHostsMemoryIsLeftToBeReadClientByClient(): void
    {
        $this->expectException(UnsupportedOperationException::class);
        $this->provider([new Response(200, ['Content-Length' => (string) (PanelHttp::ANSWER_MOST + 1)], '{}')])->listClients();
    }

    private static function refused(string $said, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode(['success' => false, 'msg' => $said, 'obj' => null]));
    }

    public function testALinksReadThePanelRefusesSurfaces(): void
    {
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(), inboundIds: [3])),
            new Response(200, [], '{"success":false,"msg":"database is locked"}'),
        ]);

        try {
            $provider->configsOf('alice');
            self::fail('a refusal must surface');
        } catch (PanelApiException $e) {
            self::assertSame('database is locked', $e->panelMessage, 'no answer, rather than no configs or a client gone');
        }
    }

    public function testInboundsAreListedSlimWithTheirTransportAndClientCount(): void
    {
        $provider = $this->provider([self::ok([[
            'id' => 1,
            'tag' => 'in-443',
            'protocol' => 'vless',
            'port' => 443,
            'remark' => 'DE',
            'enable' => true,
            'settings' => ['clients' => [['email' => 'alice', 'enable' => true], ['email' => 'bob', 'enable' => false]]],
            'streamSettings' => '{"network":"tcp","security":"reality"}',
            'sniffing' => ['enabled' => true],
            'clientStats' => [],
        ]])]);

        $inbounds = $provider->listInbounds();

        self::assertSame('/panel/api/inbounds/list/slim', $this->panel->request(0)->getUri()->getPath(), 'no client secrets over the wire');
        self::assertCount(1, $inbounds);
        $inbound = $inbounds[0];
        self::assertSame('1', $inbound->key, 'the panel\'s id, as an opaque key');
        self::assertSame('reality', $inbound->security, 'JSON strings are decoded');
        self::assertSame('tcp', $inbound->network);
        self::assertSame(['vless', 443, 'DE', true, 2], [$inbound->protocol, $inbound->port, $inbound->remark, $inbound->enabled, $inbound->clientCount]);
    }

    public function testStatusMapsToThePanelAgnosticShape(): void
    {
        $provider = $this->provider([self::ok([
            'cpu' => 12.5,
            'mem' => ['current' => 2, 'total' => 8],
            'disk' => ['current' => 50, 'total' => 200],
            'xray' => ['state' => 'running', 'version' => 'v25.10.31'],
            'tcpCount' => 42,
            'udpCount' => 3,
            'uptime' => 86400,
        ])]);

        $status = $provider->status();

        self::assertSame(12.5, $status->cpuPercent);
        self::assertSame([2, 8, 50, 200], [$status->memoryUsedBytes, $status->memoryTotalBytes, $status->diskUsedBytes, $status->diskTotalBytes]);
        self::assertSame(CoreState::Running, $status->coreState);
        self::assertSame('Xray', $status->coreName);
        self::assertSame('v25.10.31', $status->coreVersion);
        self::assertSame(45, $status->connections);
        self::assertSame(86400, $status->uptimeSeconds);
    }

    public function testTheConnectionCheckNeedsAnAdminsRights(): void
    {
        $provider = $this->provider([self::ok([])]);

        $provider->testConnection();

        self::assertSame(['GET /panel/api/inbounds/options'], $this->panel->calls(), 'a monitor-only token fails here, not at the first sale');
    }

    public function testServesSubscriptionsFollowsThePanelsSettingsAndTheLinkPrefixOverride(): void
    {
        self::assertTrue($this->provider([self::ok(self::SUB_SETTINGS)])->servesSubscriptions());
        self::assertFalse($this->provider([self::ok(['subEnable' => false])])->servesSubscriptions());

        // Behind a reverse proxy the panel's settings do not describe: the owner's prefix wins.
        $provider = $this->provider([
            self::ok(self::wrapped(self::record(), inboundIds: [3])),
            self::ok(['up' => 0, 'down' => 0]),
            self::ok(['subEnable' => true]),
        ], meta: ['subscription_url' => 'https://sub.example.com/s']);

        self::assertSame('https://sub.example.com/s/sub-1', $provider->findClient('alice')?->subscriptionUrl);
    }

    public function testTheSubscriptionBaseIsBuiltAsThePanelBuildsIt(): void
    {
        self::assertSame('https://x.example.com/sub/', (new PanelSettings(['subURI' => 'https://x.example.com/sub', 'subPort' => 2096]))->subscriptionBase('ignored'));
        self::assertSame('http://[2001:db8::1]:2096/sub/', (new PanelSettings(['subPort' => 2096, 'subPath' => '/sub/']))->subscriptionBase('2001:db8::1'));
        self::assertSame('https://sub.example.com:443/feed/', (new PanelSettings(['subDomain' => 'sub.example.com', 'subPort' => 443, 'subPath' => 'feed', 'subCertFile' => 'c', 'subKeyFile' => 'k']))->subscriptionBase('panel.test'));
        foreach (['/', ''] as $root) {
            self::assertSame('http://panel.test:2096/', (new PanelSettings(['subPort' => 2096, 'subPath' => $root]))->subscriptionBase('panel.test'), "a path of «{$root}»: the links at the root, never «//»");
        }
    }

    public function testAClientPayloadLeavesOutWhatItHasNotAndRoundTripsARow(): void
    {
        $payload = (new ClientPayload(email: 'a', totalBytes: 5))->toArray();
        self::assertSame(['email', 'enable', 'totalGB', 'expiryTime', 'limitIp', 'limitHwid', 'tgId', 'subId', 'comment', 'reset', 'resetDay', 'resetMax'], array_keys($payload));

        $record = ClientRecord::fromArray(self::record(['password' => '', 'allowedIPs' => '10.0.0.2/32, 10.0.0.3/32', 'reverse' => ['tag' => 'r']]));
        $again = ClientPayload::fromRecord($record)->with(['totalBytes' => 7])->toArray();

        self::assertSame($record->uuid, $again['id']);
        self::assertSame(7, $again['totalGB']);
        self::assertSame(['10.0.0.2/32', '10.0.0.3/32'], $again['allowedIPs']);
        self::assertSame(['tag' => 'r'], $again['reverse']);
        self::assertArrayNotHasKey('password', $again);
    }

    public function testExpiryRoundTripsThroughThePanelsExpiryTime(): void
    {
        self::assertSame(0, ExpiryTime::of(Expiry::never()));
        self::assertSame(-86400000, ExpiryTime::of(Expiry::afterFirstUse(86400)));
        self::assertSame(1893456000000, ExpiryTime::of(Expiry::at(new \DateTimeImmutable('@1893456000'))));

        $never = ExpiryTime::toExpiry(0);
        self::assertSame([null, null], [$never->deadline(), $never->pendingSeconds()]);
        self::assertSame(86400, ExpiryTime::toExpiry(-86400000)->pendingSeconds());
        self::assertSame(1893456000, ExpiryTime::toExpiry(1893456000000)->deadline()?->getTimestamp());
    }

    /** Read as a client, a row that names none would be one without limit or end — and an update would send its blanks back. */
    public function testARowWithoutTheClientsNameIsNoClient(): void
    {
        foreach ([['client' => ['totalGB' => 5], 'inboundIds' => [3]], ['status' => 'ok']] as $answer) {
            try {
                $this->provider([self::ok($answer)])->updateClient(new ClientSpec('amir_1'));
                self::fail('no client was answered');
            } catch (UnexpectedResponseException $e) {
                self::assertFalse($e->mayHaveBeenDone());
                self::assertCount(1, $this->panel->calls(), 'nothing is written');
            }
        }
    }

    /**
     * Every write, met by every failure: whether it may have been done is said right, and it is sent once. A refusal in
     * the panel's envelope is its verdict whatever its status (ThreeXuiApiException).
     */
    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $refusal = static fn(int $status): Response => new Response($status, ['Content-Type' => 'application/json'], '{"success":false,"msg":"No.","obj":null}');
        $failures = PanelFailures::all() + ['a refusal in its envelope' => [$refusal(200), false], 'one with a 500' => [$refusal(500), false]];
        $row = self::ok(self::wrapped(self::record(), inboundIds: [3]));
        $writes = [
            'create' => [[], static fn(ProviderInterface $p) => $p->createClient(['3'], new ClientSpec('alice'))],
            'update' => [[$row], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('alice'))],
            'new link' => [[$row], static fn(ProviderInterface $p) => $p->rotateClientCredentials('alice')],
            'switch' => [[], static fn(ProviderInterface $p) => $p->setClientEnabled('alice', false)],
            'delete' => [[], static fn(ProviderInterface $p) => $p->deleteClient('alice')],
            'reset' => [[], static fn(ProviderInterface $p) => $p->resetClientTraffic('alice')],
        ];
        foreach ($writes as $write => [$before, $call]) {
            foreach ($failures as $case => [$failure, $mayHave]) {
                $provider = $this->provider($before);
                PanelFailures::queue($this->panel, $failure);

                $e = self::failure(static fn() => $call($provider), "{$write}: {$case}");
                self::assertSame($mayHave, $e->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertNotInstanceOf(NotFoundException::class, $e, "{$write}: {$case}");
                self::assertCount(count($before) + 1, $this->panel->calls(), "{$write}: {$case}: sent once");
            }
        }
    }

    /** The read a write is followed by, met by every failure: the write was taken, so none of them says it was not. */
    public function testAReadBackThatFailsIsAlwaysAFailureAfterTheWrite(): void
    {
        $row = self::ok(self::wrapped(self::record(), inboundIds: [3]));
        $writes = [
            'create' => [[self::ok(null)], static fn(ProviderInterface $p) => $p->createClient(['3'], new ClientSpec('alice'))],
            'update' => [[$row, self::ok(null)], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('alice'))],
            'new link' => [[$row, self::ok(null)], static fn(ProviderInterface $p) => $p->rotateClientCredentials('alice')],
        ];
        foreach ($writes as $write => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider($before);
                PanelFailures::queue($this->panel, $failure);

                self::assertTrue(self::failure(static fn() => $call($provider), "{$write}: {$case}")->mayHaveBeenDone(), "{$write}: {$case}");
            }
        }
    }

    /** A read that fails is thrown, whatever failed it: never "no such client", nor an empty panel. */
    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        foreach (self::reads() + ['the status' => [[], static fn(ProviderInterface $p) => $p->status()]] as $read => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider($before);
                PanelFailures::queue($this->panel, $failure);

                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider), "{$read}: {$case}"), "{$read}: {$case}");
                self::assertCount(count($before) + 1, $this->panel->calls(), "{$read}: {$case}: asked once");
            }
        }
    }

    /**
     * A success whose content is not what was asked for — another product's in the same envelope, a bare word, no content
     * at all — is a failure of each read: never no clients, no traffic used, nobody online, no configs, nor a panel
     * without a subscription server. The status is figures to look at, and says nothing of a client.
     *
     * @param list<Response> $before
     * @param \Closure(ProviderInterface): mixed $call
     */
    #[DataProvider('reads')]
    public function testASuccessWithoutWhatWasAskedForIsNeverNothingThere(array $before, \Closure $call): void
    {
        $json = static fn(string $body): Response => new Response(200, ['Content-Type' => 'application/json'], $body);
        $answers = [
            'something else' => $json('{"success":true,"msg":"","obj":{"status":"ok"}}'),
            'a bare word' => $json('{"success":true,"msg":"","obj":"ok"}'),
            'no content' => $json('{"success":true}'),
        ];
        foreach ($answers as $case => $answer) {
            $provider = $this->provider([...$before, $answer]);

            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $call($provider), $case), $case);
        }
    }

    /** Go writes an empty list as null or []: a panel without an inbound or a client is one all the same. */
    public function testAPanelWithNothingOnItIsConnectedAndEmpty(): void
    {
        foreach ([null, []] as $empty) {
            $provider = $this->provider([self::ok($empty), self::ok($empty), self::ok($empty)]);

            $provider->testConnection();

            self::assertSame([[], []], [$provider->listInbounds(), $provider->listClients()]);
        }
    }

    /** Bytes and milliseconds as they are, at the smallest and the largest a plan has: a byte left is never the 0 of no limit. */
    public function testAQuotaAndATermGoAndComeBackUnchangedAtTheirEdges(): void
    {
        foreach ([1, (int) (1.5 * 1024 ** 3), 1_000_000 * 1024 ** 3] as $bytes) {
            foreach ([1, 3600, 3650 * 86400] as $seconds) {
                $row = self::ok(self::wrapped(self::record(['totalGB' => $bytes, 'expiryTime' => -$seconds * 1000]), inboundIds: [3]));
                $none = self::ok(['up' => 0, 'down' => 0]);
                $provider = $this->provider([self::ok(null), $row, $none, self::ok(self::SUB_SETTINGS), self::ok(self::wrapped(self::record(), inboundIds: [3])), self::ok(null), $row, $none]);
                $spec = new ClientSpec('alice', $bytes, Expiry::afterFirstUse($seconds));

                $made = $provider->createClient(['3'], $spec);
                $updated = $provider->updateClient($spec);

                foreach ([[$made, $this->panel->params(0)['client']], [$updated, $this->panel->params(5)]] as [$client, $sent]) {
                    self::assertSame([$bytes, -$seconds * 1000], [$sent['totalGB'], $sent['expiryTime']]);
                    self::assertSame([$bytes, $seconds], [$client->totalBytes, $client->expiry->pendingSeconds()]);
                }
            }
        }
    }

    /** @return array<string, array{list<Response>, \Closure(ProviderInterface): mixed}> Every read, by the answers before the one it is named after */
    public static function reads(): array
    {
        $row = self::ok(self::wrapped(self::record(), inboundIds: [3]));

        return [
            'the connection test' => [[], static fn(ProviderInterface $p) => $p->testConnection()],
            'the inbounds' => [[], static fn(ProviderInterface $p) => $p->listInbounds()],
            'whether it serves links' => [[], static fn(ProviderInterface $p) => $p->servesSubscriptions()],
            'a client' => [[], static fn(ProviderInterface $p) => $p->findClient('alice')],
            'who is online' => [[$row], static fn(ProviderInterface $p) => $p->findClient('alice', presence: true)],
            'a client\'s traffic' => [[$row], static fn(ProviderInterface $p) => $p->findClient('alice')],
            'the settings for its link' => [[$row, self::ok(['up' => 1, 'down' => 2])], static fn(ProviderInterface $p) => $p->findClient('alice')],
            'every client' => [[], static fn(ProviderInterface $p) => $p->listClients()],
            'a link\'s' => [[], static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://panel.test:2096/sub/zx5yc7vb9nm1qw3e'))],
            'the configs' => [[$row], static fn(ProviderInterface $p) => $p->configsOf('alice')],
            'the configs by its name' => [[self::ok(self::wrapped(self::record(['subId' => '']), inboundIds: [3]))], static fn(ProviderInterface $p) => $p->configsOf('alice')],
        ];
    }

    /**
     * @param list<Response> $answers
     * @param array<string, mixed> $meta
     */
    private function provider(array $answers, array $meta = []): ProviderInterface
    {
        $this->app(); // the encrypter the Server's casts need

        $this->panel = new FakePanel();
        $this->panel->raw(...$answers);

        $server = new Server(['name' => 'DE-1', 'driver' => '3x-ui', 'base_url' => 'https://panel.test:2053', 'api_token' => 'tok', 'meta' => $meta]);

        return (new ThreeXuiDriver())->connect($server, new PanelHttp($this->panel->client(), new NullLogger()));
    }

    /**
     * What GET /clients/get/{email} really answers: the row under `client`, the attachments beside it.
     *
     * @param array<string, mixed> $row
     * @param list<int> $inboundIds
     * @return array<string, mixed>
     */
    private static function wrapped(array $row, array $inboundIds): array
    {
        unset($row['inboundIds'], $row['traffic']);

        return ['client' => $row, 'externalLinks' => [], 'inboundIds' => $inboundIds, 'tunnelAllowedIPs' => [], 'usedTraffic' => 0];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function record(array $overrides = []): array
    {
        return $overrides + [
            'id' => 14825,
            'email' => 'alice',
            'uuid' => 'e18c9a96-71bf-48d4-933f-8b9a46d4290c',
            'password' => 'pw',
            'subId' => 'sub-1',
            'enable' => true,
            'totalGB' => 53687091200,
            'expiryTime' => 1893456000000,
            'limitIp' => 2,
            'limitHwid' => 0,
            'tgId' => 4242,
            'comment' => 'Ali',
            'flow' => '',
            'reset' => 0,
            'inboundIds' => [3],
            'traffic' => ['up' => 1024, 'down' => 4096, 'enable' => true],
            'createdAt' => 1735000000000,
        ];
    }

    private static function ok(mixed $obj): Response
    {
        return FakePanel::success($obj);
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in {$text}.");
    }
}
