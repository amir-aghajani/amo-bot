<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\VpnUi;

use App\Core\Security\Encrypter;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\VpnUi\Secrets;
use App\Modules\Providers\Drivers\VpnUi\VpnUiApiException;
use App\Modules\Providers\Drivers\VpnUi\VpnUiDriver;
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
use App\Modules\Providers\Support\PanelTokens;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * The generic ProviderInterface on VPN-UI: accounts as clients, on inbounds of any protocol; a whole entry sent back on
 * one inbound at every change, and the others of Xray's told on their own where the panel tells its process of one alone;
 * a missing account believed only of a super admin. Every case signs in first; the calls below are the ones after it.
 */
final class VpnUiProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const NAME = VpnUiAnswers::NAME;
    private const UUID = VpnUiAnswers::UUID;
    private const MONTH = 30 * 86400;

    private const LIST = 'GET /panel/api/clients/list';
    private const SEATS = 'GET /panel/api/clients/assignable';
    private const SUPER = 'GET /panel/admins/permissions';
    private const SETTINGS = 'POST /panel/setting/defaultSettings';
    private const ADD = 'POST /panel/api/inbounds/addClient';
    private const UPDATE = 'POST /panel/api/inbounds/updateClient/';
    private const BULK = 'POST /panel/api/inbounds/bulkUpdateClients';
    private const RESTART = 'POST /panel/api/server/restartXrayService';
    private const COUNTERS = 'POST /panel/api/inbounds/updateClientTraffic/' . self::NAME;

    private FakePanel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-24 12:00:00 UTC');
    }

    public function testANewClientIsOneWriteCarryingItsLimitsAndEveryCredential(): void
    {
        $provider = $this->provider([VpnUiAnswers::assignable(), VpnUiAnswers::inbound(1), VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row([1], ['expiryTime' => -self::MONTH * 1000])), VpnUiAnswers::settings()]);

        $client = $provider->createClient(['1'], new ClientSpec(self::NAME, 1 << 30, Expiry::afterFirstUse(self::MONTH), 2, 42, '42 | amir'));

        self::assertSame([self::SEATS, self::get(1), self::ADD, self::LIST, self::SETTINGS], $this->sent());
        self::assertSame(['1'], $this->form(2)['id']);
        self::assertSame(['1'], $this->form(2)['inboundIds']);
        $entry = $this->entry(2);
        self::assertSame(
            [self::NAME, true, 1 << 30, -self::MONTH * 1000, 2, 2, 42, 0, '42 | amir'],
            [$entry['email'], $entry['enable'], $entry['totalGB'], $entry['expiryTime'], $entry['limitIp'], $entry['userLimitOverride'], $entry['tgId'], $entry['reset'], $entry['comment']],
            'bytes; a term the first connection starts; the devices in both of an account\'s limits; no renewal of the panel\'s own',
        );
        self::assertSame($entry['id'], $entry['uuid'], 'what VLESS knows it by, and the account\'s for its other inbounds');
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}\z/', $entry['id']);
        foreach (['subId', 'password', 'auth', 'secret'] as $secret) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}\z/', $entry[$secret], $secret);
        }
        self::assertSame(self::NAME, $entry['vpnUsername']);
        self::assertArrayNotHasKey('flow', $entry, 'this inbound gives none');

        self::assertSame([self::NAME, true, 1 << 30, 2, self::MONTH], [$client->name, $client->enabled, $client->totalBytes, $client->ipLimit, $client->expiry->pendingSeconds()]);
        self::assertSame('https://sub.example.com:2097/sub/sub0123456789abc', $client->subscriptionUrl);
        self::assertNull($client->online);
    }

    public function testNoDevicesNoEndAndNoCustomerAreTheInboundsLimitZeroAndZero(): void
    {
        $provider = $this->provider([VpnUiAnswers::assignable(), VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row([2], ['enable' => false, 'limitIp' => 0])), VpnUiAnswers::settings(on: false)]);

        $client = $provider->createClient(['2'], new ClientSpec(self::NAME, enabled: false));

        $entry = $this->entry(1);
        self::assertSame([false, 0, 0, 0, null, 0, ''], [$entry['enable'], $entry['totalGB'], $entry['expiryTime'], $entry['limitIp'], $entry['userLimitOverride'], $entry['tgId'], $entry['comment']], 'made switched off, by the one write');
        self::assertSame([false, 0, null, null], [$client->enabled, $client->ipLimit, $client->expiry->deadline(), $client->subscriptionUrl], 'no link while the panel serves none');

        $provider = $this->provider([VpnUiAnswers::assignable(), VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row([2], ['expiryTime' => 1893456000000])), VpnUiAnswers::settings()]);
        $client = $provider->createClient(['2'], new ClientSpec(self::NAME, expiry: Expiry::at(new \DateTimeImmutable('@1893456000'))));
        self::assertSame(1893456000000, $this->entry(1)['expiryTime']);
        self::assertSame(1893456000, $client->expiry->deadline()?->getTimestamp());
    }

    /** The panel puts a new client into Xray's process on the inbound it is addressed to alone, without the flow it needs there. */
    public function testOnSeveralXrayInboundsEachOtherOneIsWrittenOnItsOwnAndVisionsFlowIsSent(): void
    {
        $provider = $this->provider([
            VpnUiAnswers::assignable(), VpnUiAnswers::inbound(1, settings: ['flow' => 'xtls-rprx-vision-udp443']),
            VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row([1, 2, 6, 8])), VpnUiAnswers::ok(), VpnUiAnswers::ok(), VpnUiAnswers::ok(), VpnUiAnswers::settings(),
        ]);

        $provider->createClient(['6', '2', '1', '8', '1'], new ClientSpec(self::NAME, 1 << 30, ipLimit: 2));

        $made = $this->entry(2);
        self::assertSame([['1'], ['1', '8', '2', '6']], [$this->form(2)['id'], $this->form(2)['inboundIds']], 'each once; Shadowsocks last');
        self::assertSame('xtls-rprx-vision', $made['flow'], 'by the one name Xray takes');
        self::assertSame([self::SEATS, self::get(1), self::ADD, self::LIST, self::UPDATE . $made['uuid'], self::UPDATE . $made['password'], self::UPDATE . self::NAME, self::SETTINGS], $this->sent());

        [$vmess, $trojan, $shadowsocks] = [$this->entry(4), $this->entry(5), $this->entry(6)];
        self::assertSame([['8'], ['2'], ['6']], [$this->form(4)['id'], $this->form(5)['id'], $this->form(6)['id']]);
        self::assertArrayNotHasKey('inboundIds', $this->form(4), 'where the account is stays as it is');
        self::assertSame([$made['uuid'], 'auto'], [$vmess['id'], $vmess['security']]);
        self::assertSame($made['password'], $trojan['password']);
        self::assertSame(16, strlen((string) base64_decode($shadowsocks['password'], true)), 'a key of the cipher\'s length, that inbound\'s own');
        foreach ([$vmess, $trojan, $shadowsocks] as $entry) {
            self::assertSame([$made['subId'], 1 << 30, 2, true], [$entry['subId'], $entry['totalGB'], $entry['limitIp'], $entry['enable']]);
            self::assertArrayNotHasKey('flow', $entry);
            self::assertArrayNotHasKey('uuid', $entry, 'nothing carried twice');
        }
    }

    /** A flow is Vision's over plain TCP with TLS or Reality alone: the panel drops it elsewhere, and so is it here. */
    public function testAFlowTheInboundsTransportCannotCarryIsNotSent(): void
    {
        foreach (['{"network":"ws","security":"tls"}', '{"network":"tcp","security":"none"}', ''] as $stream) {
            $provider = $this->provider([VpnUiAnswers::assignable(), VpnUiAnswers::inbound(1, settings: ['flow' => 'xtls-rprx-vision'], stream: $stream), VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row()), VpnUiAnswers::settings()]);
            $provider->createClient(['1'], new ClientSpec(self::NAME));

            self::assertArrayNotHasKey('flow', $this->entry(2), $stream);
        }
    }

    /** The panel checks one inbound's login, pool and shared key: the one with the most to check; it restarts Xray by itself then. */
    public function testWithAVpnProtocolTheClientIsAddressedToItAndEveryOtherPoolIsAskedForRoom(): void
    {
        $provider = $this->provider([
            VpnUiAnswers::assignable(), VpnUiAnswers::addressing(4, used: 2, most: 253), VpnUiAnswers::addressing(5, used: 252, most: 253), VpnUiAnswers::inbound(1),
            VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row([1, 3, 4, 5, 9])), VpnUiAnswers::settings(),
        ]);

        $provider->createClient(['1', '9', '5', '4', '3'], new ClientSpec(self::NAME));

        self::assertSame([self::SEATS, 'GET /panel/api/inbounds/4/addressing', 'GET /panel/api/inbounds/5/addressing', self::get(1), self::ADD, self::LIST, self::SETTINGS], $this->sent());
        self::assertSame([['3'], ['3', '4', '5', '9', '1']], [$this->form(4)['id'], $this->form(4)['inboundIds']]);
        self::assertSame(self::NAME, $this->entry(4)['id'], 'the login its customer types is the name');

        $provider = $this->provider([VpnUiAnswers::assignable(), VpnUiAnswers::addressing(4, used: 253, most: 253)]);
        $failure = self::failure(static fn() => $provider->createClient(['3', '4'], new ClientSpec(self::NAME)));
        self::assertInstanceOf(VpnUiApiException::class, $failure);
        self::assertStringContainsString('User Limit', $failure->hint);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertCount(2, $this->sent(), 'nothing written');
    }

    public function testAnInboundThePanelNoLongerHasIsRefusedBeforeAnythingIsMade(): void
    {
        foreach (['gone' => ['1', '12'], 'no key of this panel\'s' => ['xray:VLESS'], 'Xray\'s WireGuard, which is not sold' => ['7']] as $case => $keys) {
            $provider = $this->provider([VpnUiAnswers::assignable()]);
            $failure = self::failure(static fn() => $provider->createClient($keys, new ClientSpec(self::NAME)));

            self::assertInstanceOf(VpnUiApiException::class, $failure, $case);
            self::assertStringContainsString('دوباره بخوانید', $failure->hint, $case);
            self::assertSame([200, false], [$failure->httpStatus, $failure->mayHaveBeenDone()], $case);
            self::assertSame([self::SEATS], $this->sent(), $case);
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->provider([])->createClient([], new ClientSpec(self::NAME));
    }

    public function testANameTakenAsAnEmailOrAsALoginIsThe409TheShopPassesBy(): void
    {
        foreach (['Duplicate email: "amir_1" is already used by another client.', "Duplicate username: amir_1\n"] as $reason) {
            $provider = $this->provider([VpnUiAnswers::assignable(), VpnUiAnswers::refused($reason)]);
            $failure = self::failure(static fn() => $provider->createClient(['3'], new ClientSpec(self::NAME)));

            self::assertInstanceOf(VpnUiApiException::class, $failure);
            self::assertSame([409, false], [$failure->httpStatus, $failure->mayHaveBeenDone()]);
        }
    }

    public function testAClientMadeSwitchedOffIsPutIntoNoProcess(): void
    {
        $provider = $this->provider([VpnUiAnswers::assignable(), VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row([2, 8], ['enable' => false])), VpnUiAnswers::settings()]);

        self::assertFalse($provider->createClient(['2', '8'], new ClientSpec(self::NAME, enabled: false))->enabled);
        self::assertSame([self::SEATS, self::ADD, self::LIST, self::SETTINGS], $this->sent());
    }

    /** The panel answers a success, and writes in its log alone that it made no account of the client on the first inbound. */
    public function testAClientThePanelMadeNoAccountOfIsTakenOffItsInboundOrElseFailsAsMade(): void
    {
        $answers = [VpnUiAnswers::assignable(), VpnUiAnswers::ok(), VpnUiAnswers::listed(), VpnUiAnswers::permissions()];
        foreach (['taken off' => VpnUiAnswers::ok(), 'not there' => VpnUiAnswers::refused('client with email amir_1 not found')] as $case => $answer) {
            $provider = $this->provider([...$answers, $answer]);
            $failure = self::failure(static fn() => $provider->createClient(['3', '2'], new ClientSpec(self::NAME)));
            self::assertInstanceOf(VpnUiApiException::class, $failure, $case);
            self::assertFalse($failure->mayHaveBeenDone(), "{$case}: nothing of it is left");
            self::assertStringContainsString('حذف شد', $failure->hint, $case);
            self::assertSame([self::SEATS, self::ADD, self::LIST, self::SUPER, self::delete(3)], $this->sent(), $case);
        }

        $provider = $this->provider([...$answers, VpnUiAnswers::refused('database is locked')]);
        $failure = self::failure(static fn() => $provider->createClient(['3', '2'], new ClientSpec(self::NAME)));
        self::assertInstanceOf(VpnUiApiException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());
        self::assertStringContainsString('Clients', $failure->hint);
    }

    public function testAClientOneOfItsXrayInboundsWouldNotTakeIsTakenBackOrElseFailsAsMade(): void
    {
        $answers = [VpnUiAnswers::assignable(), VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row([2, 8])), PanelFailures::curl(PanelFailures::TIMEOUT)];
        $make = static fn(ProviderInterface $p) => $p->createClient(['2', '8'], new ClientSpec(self::NAME));

        $provider = $this->provider([...$answers, VpnUiAnswers::ok(), VpnUiAnswers::refused('client with email amir_1 not found')]);
        self::assertFalse(self::failure(static fn() => $make($provider))->mayHaveBeenDone());
        self::assertSame([self::delete(2), self::delete(8)], array_slice($this->sent(), -2), 'one it is on no more is passed over');

        $provider = $this->provider([...$answers, PanelFailures::curl(PanelFailures::TIMEOUT), VpnUiAnswers::ok()]);
        self::assertTrue(self::failure(static fn() => $make($provider))->mayHaveBeenDone());
    }

    public function testAClientMadeWhoseReadFailsMayBeThere(): void
    {
        foreach (['the list lost' => [PanelFailures::curl(PanelFailures::TIMEOUT)], 'the settings lost' => [VpnUiAnswers::listed(VpnUiAnswers::row([2])), PanelFailures::curl('cURL error 7: Failed to connect')]] as $case => $answers) {
            $provider = $this->provider([VpnUiAnswers::assignable(), VpnUiAnswers::ok(), ...$answers]);
            $failure = self::failure(static fn() => $provider->createClient(['2'], new ClientSpec(self::NAME)));

            self::assertNotInstanceOf(NotFoundException::class, $failure, $case);
            self::assertTrue($failure->mayHaveBeenDone(), $case);
        }
    }

    public function testAnUpdateSendsTheWholeEntryBackWithItsLimitsAndNothingCarried(): void
    {
        $kept = ['flow' => 'xtls-rprx-vision', 'speedLimitDown' => 512, 'uuid' => 'an-old-one', 'password' => 'an-old-one', 'secret' => 'an-old-one', 'vpnUsername' => 'an-old-one', 'reset' => 30];
        $after = VpnUiAnswers::row([3, 1], ['totalGB' => 5, 'expiryTime' => 1893456000000, 'limitIp' => 3, 'up' => 7, 'down' => 8]);
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([3, 1])), VpnUiAnswers::inbound(1, $kept), VpnUiAnswers::ok(), VpnUiAnswers::listed($after), VpnUiAnswers::settings()]);

        $client = $provider->updateClient(new ClientSpec(self::NAME, 5, Expiry::at(new \DateTimeImmutable('@1893456000')), 3));

        self::assertSame([self::LIST, self::get(1), self::UPDATE . self::UUID, self::LIST, self::SETTINGS], $this->sent(), 'on its Xray inbound, whose process learns of it by that write alone');
        self::assertSame('page=1&size=500&sort=oldest&search=amir_1', $this->panel->request(1)->getUri()->getQuery());
        self::assertSame(['id', 'settings'], array_keys($this->form(2)), 'where the account is stays as it is');
        self::assertEquals([
            'id' => self::UUID, 'flow' => 'xtls-rprx-vision', 'speedLimitDown' => 512, 'email' => self::NAME, 'enable' => true, 'limitIp' => 3, 'userLimitOverride' => 3, 'totalGB' => 5, 'expiryTime' => 1893456000000,
            'tgId' => 0, 'subId' => 'sub0123456789abc', 'comment' => '42 | amir', 'reset' => 0, 'created_at' => 1798000000000, 'updated_at' => 1798000000000,
        ], $this->entry(2), 'what the panel keeps stays; an old credential carried for other inbounds would come back to the account; no renewal of the panel\'s own');
        self::assertSame([5, 15, 3, 1893456000], [$client->totalBytes, $client->usedBytes(), $client->ipLimit, $client->expiry->deadline()?->getTimestamp()]);
    }

    /** Xray's process has it on each already, and what changed is the account's: one write is all. */
    public function testAnUpdateOfAnAccountThatRunsOnSeveralXrayInboundsIsOneWrite(): void
    {
        $row = VpnUiAnswers::listed(VpnUiAnswers::row([1, 2]));
        $provider = $this->provider([$row, VpnUiAnswers::inbound(1), VpnUiAnswers::ok(), $row, VpnUiAnswers::settings()]);
        $provider->updateClient(new ClientSpec(self::NAME, 5));

        self::assertSame([self::LIST, self::get(1), self::UPDATE . self::UUID, self::LIST, self::SETTINGS], $this->sent());
    }

    public function testAWireGuardEntryKeepsItsDevicesKeys(): void
    {
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([5])), VpnUiAnswers::inbound(5), VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row([5])), VpnUiAnswers::settings()]);

        $provider->updateClient(new ClientSpec(self::NAME, comment: 'new'));

        self::assertSame(self::UPDATE . self::NAME, $this->sent()[2]);
        self::assertSame([[['privKey' => 'device-one', 'pubKey' => 'public-one']], 'device-one', 'new'], [$this->entry(2)['devices'], $this->entry(2)['privKey'], $this->entry(2)['comment']]);
    }

    /** One that ran out was taken out of Xray's process on every inbound; the panel puts it back on the one written. */
    public function testAnUpdateThatSwitchesAnAccountOnWritesEachOtherXrayInbound(): void
    {
        $off = VpnUiAnswers::row([1, 2, 3], ['enable' => false]);
        $provider = $this->provider([VpnUiAnswers::listed($off), VpnUiAnswers::inbound(1), VpnUiAnswers::ok(), VpnUiAnswers::inbound(2, ['auth' => 'an-old-one']), VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row([1, 2, 3])), VpnUiAnswers::settings()]);

        self::assertTrue($provider->updateClient(new ClientSpec(self::NAME, 5))->enabled);

        self::assertSame([self::LIST, self::get(1), self::UPDATE . self::UUID, self::get(2), self::UPDATE . 'Tr0jan-Pass-1', self::LIST, self::SETTINGS], $this->sent(), 'L2TP\'s daemon asks the panel at each sign-in');
        self::assertEquals(VpnUiAnswers::entry(2), $this->entry(4), 'as the panel keeps it');

        $provider = $this->provider([VpnUiAnswers::listed($off), VpnUiAnswers::inbound(1), VpnUiAnswers::ok(), PanelFailures::curl('cURL error 7: Failed to connect')]);
        self::assertTrue(self::failure(static fn() => $provider->updateClient(new ClientSpec(self::NAME, 5)))->mayHaveBeenDone(), 'the change was made');
    }

    /** The write that switches an account off takes it out of Xray's process on the inbound it names alone. */
    public function testSwitchingOffIsOneWriteOnOneXrayInboundAndARestartOfXrayOnSeveral(): void
    {
        $ok = VpnUiAnswers::ok();
        $applied = VpnUiAnswers::ok(['applied' => 3, 'skipped' => 0]);
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([1, 3])), VpnUiAnswers::inbound(1), $ok]);
        $provider->setClientEnabled(self::NAME, false);
        self::assertSame([self::LIST, self::get(1), self::UPDATE . self::UUID], $this->sent(), 'no other customer is cut');
        self::assertFalse($this->entry(2)['enable']);

        $three = VpnUiAnswers::listed(VpnUiAnswers::row([1, 2, 6]));
        $provider = $this->provider([$three, VpnUiAnswers::inbound(1), $applied, $ok]);
        $provider->setClientEnabled(self::NAME, false);
        self::assertSame([self::LIST, self::get(1), self::BULK, self::RESTART], $this->sent());
        self::assertSame(['op' => 'disable', 'targets' => array_map(static fn(int $id): array => ['inboundId' => $id, 'email' => self::NAME], [1, 2, 6])], json_decode($this->form(2)['data'][0], true));

        // With other limits besides, one write has them all.
        $off = VpnUiAnswers::row([1, 2], ['enable' => false]);
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([1, 2])), VpnUiAnswers::inbound(1), $ok, $ok, VpnUiAnswers::listed($off), VpnUiAnswers::settings()]);
        self::assertFalse($provider->updateClient(new ClientSpec(self::NAME, 5, enabled: false))->enabled);
        self::assertSame([self::LIST, self::get(1), self::UPDATE . self::UUID, self::RESTART, self::LIST, self::SETTINGS], $this->sent());
        self::assertSame([false, 5], [$this->entry(2)['enable'], $this->entry(2)['totalGB']]);

        // One an admin had switched off on its one Xray inbound may run on there: the write goes to its VPN.
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([1, 3])), VpnUiAnswers::inbound(1, ['enable' => false]), VpnUiAnswers::inbound(3), $ok, $ok]);
        $provider->setClientEnabled(self::NAME, false);
        self::assertSame([self::UPDATE . 'Tr0jan-Pass-1', self::RESTART], array_slice($this->sent(), 3));

        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([3, 4])), VpnUiAnswers::inbound(3), $ok]);
        $provider->setClientEnabled(self::NAME, false);
        self::assertCount(3, $this->sent(), 'on none of Xray\'s, Xray is left alone');
    }

    /** Off, and connected still: not done, unless the restart's answer was lost; and asked again Xray is restarted. */
    public function testASwitchOffWhoseRestartFailedIsRestartedWhenAskedAgain(): void
    {
        $two = VpnUiAnswers::listed(VpnUiAnswers::row([1, 2]));
        $off = VpnUiAnswers::listed(VpnUiAnswers::row([1, 2], ['enable' => false]));
        $failures = [...PanelFailures::all(), 'the panel\'s own refusal' => [VpnUiAnswers::refused('xray did not start'), false]];
        foreach ([
            'switched' => [VpnUiAnswers::ok(['applied' => 2, 'skipped' => 0]), static fn(ProviderInterface $p) => $p->setClientEnabled(self::NAME, false)],
            'updated' => [VpnUiAnswers::ok(), static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec(self::NAME, 5, enabled: false))],
        ] as $how => [$done, $call]) {
            foreach ($failures as $case => [$failure, $mayHave]) {
                foreach (['put back' => VpnUiAnswers::ok(), 'not even that' => VpnUiAnswers::refused('disk full')] as $undo => $answer) {
                    // Its first inbound is one an admin had switched off: it is put back on the other, which said on.
                    $provider = $this->provider([$two, VpnUiAnswers::inbound(1, ['enable' => false]), VpnUiAnswers::inbound(2), $done, $failure, ...match (true) {
                        $mayHave => [],
                        $undo === 'put back' => [$answer, VpnUiAnswers::inbound(1, ['enable' => false])],
                        default => [$answer, $off, VpnUiAnswers::refused('no start either')],
                    }]);
                    $thrown = self::failure(static fn() => $call($provider));

                    self::assertSame($mayHave || ($how === 'updated' && $undo !== 'put back'), $thrown->mayHaveBeenDone(), "{$how}: {$case}, {$undo}: limits that were written are there");
                    self::assertStringNotContainsString('disk full', $thrown->getMessage(), 'the restart\'s failure is the one told');
                    self::assertStringNotContainsString('no start either', $thrown->getMessage(), 'the first one');
                    self::assertSame([self::RESTART, ...match (true) {
                        $mayHave => [],
                        $undo === 'put back' => [self::UPDATE . 'Tr0jan-Pass-1', self::get(1)],
                        default => [self::UPDATE . 'Tr0jan-Pass-1', self::LIST, self::RESTART],
                    }], array_slice($this->sent(), 4), "{$how}: {$case}, {$undo}: a lost answer undoes nothing, and one that cannot be undone is tried once more");
                    if (!$mayHave) {
                        self::assertEquals(VpnUiAnswers::entry(2), $this->entry(5), "{$how}: {$case}: as it was, on and with the limits it had");
                    }
                }
            }
        }

        $provider = $this->provider([$off, VpnUiAnswers::ok()]);
        $provider->setClientEnabled(self::NAME, false);
        self::assertSame([self::LIST, self::RESTART], $this->sent());

        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([1, 3], ['enable' => false]))]);
        $provider->setClientEnabled(self::NAME, false);
        self::assertSame([self::LIST], $this->sent(), 'on one, the write took it out');
    }

    /** One made by hand on the panel, on one Xray inbound: no write can name it there, and the switch is made all the same. */
    public function testSwitchingOffOneNoPathCanNameGoesByTheBulkRouteAndARestart(): void
    {
        $on = VpnUiAnswers::row([2]);
        $on['memberships'][0]['clientId'] = 'c2l4/GVlbg==';
        $provider = $this->provider([VpnUiAnswers::listed($on), VpnUiAnswers::ok(['applied' => 1, 'skipped' => 0]), VpnUiAnswers::ok()]);
        $provider->setClientEnabled(self::NAME, false);
        self::assertSame([self::LIST, self::BULK, self::RESTART], $this->sent());

        $provider = $this->provider([VpnUiAnswers::listed($on), VpnUiAnswers::ok(['applied' => 1, 'skipped' => 0]), VpnUiAnswers::refused('xray did not start'), VpnUiAnswers::listed(['enable' => false] + $on), VpnUiAnswers::refused('nor now')]);
        self::assertFalse(self::failure(static fn() => $provider->setClientEnabled(self::NAME, false))->mayHaveBeenDone());
        self::assertSame([self::RESTART, self::LIST, self::RESTART], array_slice($this->sent(), 2), 'no write can put it back: the restart is tried once more');

        $provider = $this->provider([VpnUiAnswers::listed(['enable' => false] + $on), VpnUiAnswers::ok()]);
        $provider->setClientEnabled(self::NAME, false);
        self::assertSame([self::LIST, self::RESTART], $this->sent(), 'asked again');
    }

    /** Every credential the shop makes can be a part of an address, a Shadowsocks 2022 key too. */
    public function testNoCredentialOfTheShopsHoldsASlash(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $secrets = Secrets::mint();
            $made = [...array_values($secrets->carried()), $secrets->on('shadowsocks', '2022-blake3-aes-256-gcm')['password']];
            self::assertStringNotContainsString('/', implode(' ', $made));
            self::assertSame(32, strlen((string) base64_decode($made[4], true)));
        }
    }

    public function testSwitchingOnKeepsTheTermAndOneAsAskedIsLeftAlone(): void
    {
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([1], ['enable' => false])), VpnUiAnswers::inbound(1, ['enable' => false, 'expiryTime' => -5000]), VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row())]);

        $provider->setClientEnabled(self::NAME, true);
        self::assertSame([true, -5000], [$this->entry(2)['enable'], $this->entry(2)['expiryTime']]);

        $provider->setClientEnabled(self::NAME, true);
        self::assertSame([self::LIST, self::get(1), self::UPDATE . self::UUID, self::LIST], $this->sent());
    }

    public function testAnAccountOnNoInboundOrThatNoPathCanNameIsRefusedInWordsThatSayWhy(): void
    {
        $slashed = VpnUiAnswers::row([2]);
        $slashed['memberships'][0]['clientId'] = 'c2l4/GVlbg==';
        foreach (['No inbounds' => VpnUiAnswers::row([]), 'رمز دیگری' => $slashed] as $hint => $row) {
            foreach ([static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec(self::NAME)), static fn(ProviderInterface $p) => $p->rotateClientCredentials(self::NAME)] as $call) {
                $provider = $this->provider([VpnUiAnswers::listed($row)]);
                $failure = self::failure(static fn() => $call($provider));

                self::assertInstanceOf(VpnUiApiException::class, $failure);
                self::assertStringContainsString($hint, $failure->hint);
                self::assertFalse($failure->mayHaveBeenDone());
                self::assertSame([self::LIST], $this->sent());
            }
        }

        // One of its inbounds that can be named does for a change, its Xray inbound or not; the other waits for Xray's next restart.
        $both = VpnUiAnswers::row([2, 1], ['enable' => false]);
        $both['memberships'][0]['clientId'] = 'c2l4/GVlbg==';
        $provider = $this->provider([VpnUiAnswers::listed($both), VpnUiAnswers::inbound(1), VpnUiAnswers::ok()]);
        $provider->setClientEnabled(self::NAME, true);
        self::assertSame([self::LIST, self::get(1), self::UPDATE . self::UUID], $this->sent());
    }

    public function testAWriteThatFindsNoOneIsTheClientGoneOnlyWhenTheListSaysSo(): void
    {
        $answers = [VpnUiAnswers::listed(VpnUiAnswers::row()), VpnUiAnswers::inbound(1), VpnUiAnswers::refused("empty client ID\n")];
        $provider = $this->provider([...$answers, VpnUiAnswers::listed(), VpnUiAnswers::permissions()]);
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->updateClient(new ClientSpec(self::NAME))));

        $provider = $this->provider([...$answers, VpnUiAnswers::listed(VpnUiAnswers::row())]);
        $failure = self::failure(static fn() => $provider->updateClient(new ClientSpec(self::NAME)));
        self::assertInstanceOf(VpnUiApiException::class, $failure, 'its credential was changed meanwhile');
        self::assertFalse($failure->mayHaveBeenDone());

        $provider = $this->provider([...$answers, PanelFailures::curl('cURL error 7: Failed to connect')]);
        self::assertInstanceOf(VpnUiApiException::class, self::failure(static fn() => $provider->updateClient(new ClientSpec(self::NAME))), 'nobody said that it is gone');
    }

    public function testRotatingRenewsEveryCredentialOnEveryInboundThatKeepsOne(): void
    {
        $answers = [
            VpnUiAnswers::listed(VpnUiAnswers::row([1, 2, 3, 5, 6])), VpnUiAnswers::inbound(1, ['password' => 'an-old-one']), VpnUiAnswers::inbound(2), VpnUiAnswers::inbound(3), VpnUiAnswers::inbound(5), VpnUiAnswers::inbound(6),
            VpnUiAnswers::ok(), VpnUiAnswers::ok(), VpnUiAnswers::ok(), VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row([1, 2, 3, 5, 6])),
        ];
        $provider = $this->provider($answers);
        $failure = self::failure(static fn() => $provider->rotateClientCredentials(self::NAME));
        self::assertSame([true, true], [$failure->mayHaveBeenDone(), $failure->maybeInPart()], 'the panel lists the old subscription id: its log says why, its answers did not');

        [$vless, $trojan, $wireguard, $shadowsocks] = [$this->entry(6), $this->entry(7), $this->entry(8), $this->entry(9)];
        self::assertSame([self::LIST, self::get(1), self::get(2), self::get(3), self::get(5), self::get(6), self::UPDATE . self::UUID, self::UPDATE . $vless['password'], self::UPDATE . self::NAME, self::UPDATE . self::NAME, self::LIST], $this->sent(), 'each by what the write before made it; L2TP\'s password is the account\'s');
        self::assertSame($vless['id'], $vless['uuid']);
        self::assertNotSame(self::UUID, $vless['id']);
        self::assertNotSame('sub0123456789abc', $vless['subId']);
        foreach ([$trojan, $wireguard, $shadowsocks] as $entry) {
            self::assertSame([$vless['subId'], $vless['id']], [$entry['subId'], $entry['uuid']], 'the account has one of each, whichever inbound is written last');
        }
        self::assertSame($vless['password'], $trojan['password'], 'the account has one password');
        self::assertSame([], array_intersect(['privKey', 'pubKey', 'psk', 'devices'], array_keys($wireguard)), 'without its devices\' keys the panel makes new ones');
        self::assertSame([0, self::NAME], [$wireguard['slot'], $wireguard['id']]);
        self::assertSame(16, strlen((string) base64_decode($shadowsocks['password'], true)));
        self::assertNotSame(VpnUiAnswers::entry(6)['password'], $shadowsocks['password']);
        self::assertSame([1 << 30, true, 2], [$vless['totalGB'], $vless['enable'], $vless['limitIp']], 'its limits stay');
        self::assertArrayNotHasKey('vpnUsername', $vless, 'its login keeps its name');
    }

    /** Each write says of the whole account what its entry says: one switched off on an inbound alone is not the last. */
    public function testRotatingFinishesOnAnInboundThatHasTheAccountOn(): void
    {
        foreach ([
            'another off' => [[1, 2, 8], 2, ['1', '2', '8']],
            'the first off' => [[1, 2], 1, ['1', '2']],
            'the last off' => [[1, 2], 2, ['1', '2', '1']],
            'its one Xray inbound off, a VPN on' => [[1, 3], 1, ['1', '3']],
        ] as $case => [$on, $off, $written]) {
            $row = VpnUiAnswers::listed(VpnUiAnswers::row($on));
            $entries = array_map(static fn(int $id): Response => VpnUiAnswers::inbound($id, $id === $off ? ['enable' => false] : []), $on);
            $provider = $this->provider([$row, ...$entries, ...array_fill(0, count($written), VpnUiAnswers::ok()), $row]);
            self::failure(static fn() => $provider->rotateClientCredentials(self::NAME));

            $writes = array_keys(array_filter($this->sent(), static fn(string $call): bool => str_starts_with($call, self::UPDATE)));
            self::assertSame($written, array_map(fn(int $call): string => $this->form($call)['id'][0], $writes), $case);
            self::assertTrue($this->entry($writes[count($writes) - 1])['enable'], $case);
        }
    }

    public function testARotationCutInTheMiddleIsOneMadeInPart(): void
    {
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([1, 2])), VpnUiAnswers::inbound(1), VpnUiAnswers::inbound(2), VpnUiAnswers::ok(), PanelFailures::curl(PanelFailures::TIMEOUT)]);
        $failure = self::failure(static fn() => $provider->rotateClientCredentials(self::NAME));
        self::assertSame([true, true], [$failure->mayHaveBeenDone(), $failure->maybeInPart()]);

        // On Shadowsocks and a VPN, the account's own password is renewed through the VPN.
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([6, 3])), VpnUiAnswers::inbound(3), VpnUiAnswers::inbound(6), VpnUiAnswers::refused('no')]);
        $failure = self::failure(static fn() => $provider->rotateClientCredentials(self::NAME));
        self::assertSame([false, false], [$failure->mayHaveBeenDone(), $failure->maybeInPart()]);
        self::assertSame(self::get(3), $this->sent()[1]);
    }

    public function testADeleteIsOneCallForEachInboundAndEndsAVpnConnectionFirst(): void
    {
        $ok = VpnUiAnswers::ok();
        $two = VpnUiAnswers::listed(VpnUiAnswers::row([1, 2]));
        $provider = $this->provider([$two, VpnUiAnswers::inbound(1), VpnUiAnswers::inbound(2), $ok, $ok]);
        $provider->deleteClient(self::NAME);
        self::assertSame([self::LIST, self::get(1), self::get(2), self::delete(1), self::delete(2)], $this->sent());

        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([3])), $ok, $ok]);
        $provider->deleteClient(self::NAME);
        self::assertSame([self::LIST, self::BULK, self::delete(3)], $this->sent());

        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([3], ['enable' => false])), $ok]);
        $provider->deleteClient(self::NAME);
        self::assertSame([self::LIST, self::delete(3)], $this->sent());

        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([])), $ok]);
        $provider->deleteClient(self::NAME);
        self::assertSame([self::LIST, 'POST /panel/api/inbounds/delAccount/' . self::NAME], $this->sent(), 'on no inbound: off the panel itself');

        $provider = $this->provider([VpnUiAnswers::listed(), VpnUiAnswers::permissions()]);
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->deleteClient(self::NAME)));
    }

    public function testADeleteCutInTheMiddleMayHaveBeenDone(): void
    {
        $answers = [VpnUiAnswers::listed(VpnUiAnswers::row([1, 2])), VpnUiAnswers::inbound(1), VpnUiAnswers::inbound(2)];
        $refused = VpnUiAnswers::refused('disk full');
        foreach (['the second' => [VpnUiAnswers::ok(), $refused, true], 'the first' => [$refused, VpnUiAnswers::ok(), true], 'both' => [$refused, $refused, false]] as $case => [$first, $second, $begun]) {
            $provider = $this->provider([...$answers, $first, $second]);
            self::assertSame($begun, self::failure(static fn() => $provider->deleteClient(self::NAME))->mayHaveBeenDone(), $case);
            self::assertSame([self::delete(1), self::delete(2)], array_slice($this->sent(), 3), "{$case}: the other is tried, as the first takes the account's limits with it");
        }
    }

    /** Where its entry says off, a delete takes nothing out of Xray's process, in which the client may be all the same. */
    public function testADeleteOfAClientThatSaysOffOnAnXrayInboundRestartsXrayFirst(): void
    {
        $off = ['enable' => false];
        $row = VpnUiAnswers::listed(VpnUiAnswers::row([1, 2, 3], $off));
        $ok = VpnUiAnswers::ok();
        $deletes = [self::delete(1), self::delete(2), self::delete(3)];

        $provider = $this->provider([$row, VpnUiAnswers::inbound(1, $off), $ok, $ok, $ok, $ok]);
        $provider->deleteClient(self::NAME);
        self::assertSame([self::LIST, self::get(1), self::RESTART, ...$deletes], $this->sent(), 'never switched on for it');

        $provider = $this->provider([$row, VpnUiAnswers::inbound(1), VpnUiAnswers::inbound(2), $ok, $ok, $ok]);
        $provider->deleteClient(self::NAME);
        self::assertSame([self::LIST, self::get(1), self::get(2), ...$deletes], $this->sent(), 'one the panel ended says on, and runs nowhere');

        // Off on one of them alone, by an admin's hand; and one the settings do not have.
        foreach (['off' => $off, 'missing' => ['email' => 'someone']] as $case => $entry) {
            $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([1, 2])), VpnUiAnswers::inbound(1), VpnUiAnswers::inbound(2, $entry), $ok, $ok, $ok]);
            $provider->deleteClient(self::NAME);
            self::assertSame([self::RESTART, self::delete(1), self::delete(2)], array_slice($this->sent(), 3), $case);
        }

        foreach (PanelFailures::all() as $case => [$failure]) {
            $provider = $this->provider([$row, VpnUiAnswers::inbound(1, $off), $failure]);
            self::assertFalse(self::failure(static fn() => $provider->deleteClient(self::NAME))->mayHaveBeenDone(), $case);
            self::assertCount(3, $this->sent(), "{$case}: nothing is deleted, and it can be asked again");
        }

        $refused = VpnUiAnswers::refused('disk full');
        $provider = $this->provider([$row, VpnUiAnswers::inbound(1, $off), $ok, $ok, $refused, $ok]);
        self::assertTrue(self::failure(static fn() => $provider->deleteClient(self::NAME))->mayHaveBeenDone());
        self::assertSame($deletes, array_slice($this->sent(), 3));
    }

    public function testAResetZeroesTheCountersAndSwitchesOnOnlyWhatThePanelSwitchedOff(): void
    {
        $used = VpnUiAnswers::row([1], ['up' => 1 << 30]);
        $provider = $this->provider([VpnUiAnswers::listed($used), VpnUiAnswers::ok(), VpnUiAnswers::listed(VpnUiAnswers::row())]);
        $provider->resetClientTraffic(self::NAME);
        self::assertSame([self::LIST, self::COUNTERS, self::LIST], $this->sent());
        self::assertSame(['upload' => 0, 'download' => 0], $this->panel->params(2), 'the one route that takes JSON');

        $off = VpnUiAnswers::row([1], ['enable' => false]);
        $provider = $this->provider([VpnUiAnswers::listed($off), VpnUiAnswers::ok(), VpnUiAnswers::listed($off), VpnUiAnswers::inbound(1), VpnUiAnswers::inbound(1), VpnUiAnswers::ok()]);
        $provider->resetClientTraffic(self::NAME);
        self::assertSame(self::UPDATE . self::UUID, $this->sent()[5], 'out of traffic: its entry still says on');
        self::assertTrue($this->entry(5)['enable']);

        foreach ([
            'switched off by someone' => [$off, [VpnUiAnswers::inbound(1, ['enable' => false])]],
            'past its end' => [VpnUiAnswers::row([1], ['enable' => false, 'expiryTime' => 1700000000000]), []],
            'on no inbound' => [VpnUiAnswers::row([], ['enable' => false]), []],
        ] as $case => [$row, $more]) {
            $provider = $this->provider([VpnUiAnswers::listed($row), VpnUiAnswers::ok(), VpnUiAnswers::listed($row), ...$more]);
            $provider->resetClientTraffic(self::NAME);
            self::assertCount(3 + count($more), $this->sent(), "{$case}: left off");
        }

        $provider = $this->provider([VpnUiAnswers::listed($off), VpnUiAnswers::ok(), PanelFailures::curl('cURL error 7: Failed to connect')]);
        self::assertTrue(self::failure(static fn() => $provider->resetClientTraffic(self::NAME))->mayHaveBeenDone());
    }

    /** Out of traffic with days left: it comes back on, and Xray is told on each of its inbounds. */
    public function testAResetOfAnAccountWhoseEndIsStillToComeSwitchesItOnEverywhere(): void
    {
        $off = VpnUiAnswers::listed(VpnUiAnswers::row([1, 2], ['enable' => false, 'expiryTime' => 1893456000000]));
        $provider = $this->provider([$off, VpnUiAnswers::ok(), $off, VpnUiAnswers::inbound(1), VpnUiAnswers::inbound(1), VpnUiAnswers::ok(), VpnUiAnswers::inbound(2), VpnUiAnswers::ok()]);
        $provider->resetClientTraffic(self::NAME);

        self::assertSame([self::LIST, self::COUNTERS, self::LIST, self::get(1), self::get(1), self::UPDATE . self::UUID, self::get(2), self::UPDATE . 'Tr0jan-Pass-1'], $this->sent());
    }

    public function testAClientIsFoundByItsWholeNameWhateverItsCase(): void
    {
        $others = [VpnUiAnswers::row([1], ['email' => 'amir_10']), VpnUiAnswers::row([1], ['email' => 'zed', 'comment' => 'amir_1'])];
        $provider = $this->provider([VpnUiAnswers::page($others, 3), VpnUiAnswers::page([VpnUiAnswers::row([1], ['email' => 'Amir_1', 'up' => 5, 'down' => 6, 'expiryTime' => 1893456000999])], 3, 2), VpnUiAnswers::settings()]);
        $client = $provider->findClient(self::NAME);

        self::assertSame(['Amir_1', 5, 6, 1893456000, null, null], [$client?->name, $client?->uploadBytes, $client?->downloadBytes, $client?->expiry->deadline()?->getTimestamp(), $client?->online, $client?->lastOnlineAt]);
        self::assertSame([self::LIST, self::LIST, self::SETTINGS], $this->sent());
        self::assertStringContainsString('page=2', $this->panel->request(2)->getUri()->getQuery());
    }

    /** Asked of the route for everyone's: the one for a single account refuses one an admin took off the inbound it was made on. */
    public function testPresenceIsAskedForApart(): void
    {
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row()), VpnUiAnswers::ok(['zed_9', 'AMIR_1']), VpnUiAnswers::ok(['Amir_1' => 1798113590000, 'zed_9' => 5]), VpnUiAnswers::settings(), VpnUiAnswers::listed(VpnUiAnswers::row()), VpnUiAnswers::ok([]), VpnUiAnswers::ok([])]);

        $client = $provider->findClient(self::NAME, presence: true);
        self::assertSame([true, 1798113590], [$client?->online, $client?->lastOnlineAt?->getTimestamp()]);
        self::assertSame([self::LIST, 'POST /panel/api/inbounds/onlines', 'POST /panel/api/inbounds/lastOnline', self::SETTINGS], $this->sent());

        $client = $provider->findClient(self::NAME, presence: true);
        self::assertSame([false, null], [$client?->online, $client?->lastOnlineAt]);
    }

    /** The panel hides what an ordinary admin or a reseller has no claim to without a word: one missing would be one deleted. */
    public function testAMissingClientIsGoneForASuperAdminAlone(): void
    {
        self::assertNull($this->provider([VpnUiAnswers::listed(), VpnUiAnswers::permissions()])->findClient(self::NAME));
        self::assertSame([self::LIST, self::SUPER], $this->sent());

        foreach ([static fn(ProviderInterface $p) => $p->findClient(self::NAME), static fn(ProviderInterface $p) => $p->deleteClient(self::NAME)] as $call) {
            $provider = $this->provider([VpnUiAnswers::listed(), VpnUiAnswers::forbidden()]);
            $failure = self::failure(static fn() => $call($provider));
            self::assertInstanceOf(AuthenticationException::class, $failure);
            self::assertSame(AuthenticationFailure::Scope, $failure->failure);
            self::assertStringContainsString('Super Admin', $failure->hint);
        }

        $provider = $this->provider([VpnUiAnswers::forbidden()]);
        self::assertInstanceOf(AuthenticationException::class, self::failure(static fn() => $provider->listClients()));
        self::assertSame([self::SUPER], $this->sent());
    }

    public function testListClientsReadsEveryPageAndTakesNoPartForTheWhole(): void
    {
        $rows = array_map(static fn(int $i): array => VpnUiAnswers::row([1], ['email' => "user_{$i}"]), range(1, 3));
        $provider = $this->provider([VpnUiAnswers::permissions(), VpnUiAnswers::page(array_slice($rows, 0, 2), 3), VpnUiAnswers::settings(), VpnUiAnswers::page([$rows[2]], 3, 2)]);
        self::assertSame(['user_1', 'user_2', 'user_3'], array_map(static fn($client): string => $client->name, $provider->listClients()));

        self::assertSame([], $this->provider([VpnUiAnswers::permissions(), VpnUiAnswers::listed()])->listClients(), 'a new panel');

        $provider = $this->provider([VpnUiAnswers::permissions(), VpnUiAnswers::page(array_slice($rows, 0, 2), 3), VpnUiAnswers::settings(), VpnUiAnswers::page([], 2, 2)]);
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->listClients()), 'one deleted meanwhile may have moved another out of sight');

        foreach (['an empty page before the end' => VpnUiAnswers::page([], 3), 'no total' => VpnUiAnswers::ok(['rows' => []]), 'no rows' => VpnUiAnswers::ok(['total' => 0]), 'nothing' => VpnUiAnswers::ok(null)] as $case => $answer) {
            $provider = $this->provider([VpnUiAnswers::permissions(), $answer]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->listClients()), $case);
        }
    }

    /** A frozen account keeps its time, which its end's sign cannot be told from one that never started. */
    public function testAFrozenAccountIsOffWithItsTimeAndOneWithoutAnEndHasNone(): void
    {
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([1], ['enable' => false, 'expiryTime' => -1])), VpnUiAnswers::settings(), VpnUiAnswers::listed(VpnUiAnswers::row([1], ['enable' => false, 'expiryTime' => -86400000]))]);

        $endless = $provider->findClient(self::NAME);
        self::assertSame([false, null, null], [$endless?->enabled, $endless?->expiry->pendingSeconds(), $endless?->expiry->deadline()]);
        self::assertSame(86400, $provider->findClient(self::NAME)?->expiry->pendingSeconds());
    }

    public function testALinkIsTheAccountsBySubscriptionIdAndAConfigByItsCredential(): void
    {
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([1], ['email' => 'near', 'subId' => 'sub0123456789abcdef']), VpnUiAnswers::row()), VpnUiAnswers::settings()]);
        self::assertSame(self::NAME, $provider->findClientByLink(self::link('https://sub.example.com:2097/sub/sub0123456789abc?html=1'))?->name);
        self::assertStringContainsString('search=sub0123456789abc', $this->panel->request(1)->getUri()->getQuery());

        foreach (['vless://' . self::UUID . '@vu.example:443', 'trojan://Tr0jan-Pass-1@vu.example:443'] as $config) {
            $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([3], ['email' => 'zed_9']), VpnUiAnswers::row([1, 2, 5])), VpnUiAnswers::settings()]);
            self::assertSame(self::NAME, $provider->findClientByLink(self::link($config))?->name, $config);
        }
    }

    public function testALinkThatSaysNothingSureFindsNoOne(): void
    {
        $named = VpnUiAnswers::row([2], ['email' => 'amir_long_name', 'subId' => 'amir_long_name']);
        $named['memberships'][0]['clientId'] = 'amir_long_name';
        foreach ([
            'an id two accounts share' => ['https://x.example/sub/sub0123456789abc', [VpnUiAnswers::row(), VpnUiAnswers::row([1], ['email' => 'zed_9'])]],
            'an id that is the name' => ['https://x.example/sub/amir_long_name', [$named]],
            'a password that is the name' => ['trojan://amir_long_name@x.example:443', [$named]],
            'a Shadowsocks key, which the list does not give' => ['ss://' . base64_encode('aes-256-gcm:c2l4dGVlbi1ieXRlcy0wMQ==') . '@x.example:8388', [VpnUiAnswers::row([6])]],
            'another panel\'s' => ['https://x.example/sub/another-panel-id', []],
        ] as $case => [$text, $rows]) {
            self::assertNull($this->provider([VpnUiAnswers::listed(...$rows), VpnUiAnswers::listed(...$rows)])->findClientByLink(self::link($text)), $case);
        }
    }

    /** One message holds up to ten parts of links; the panel's search finds an inbound's every account by its name or protocol. */
    public function testAMessageOfManyLinksAsksForThreeIdsAndReadsNoLongList(): void
    {
        $provider = $this->provider([]);
        self::assertNull($provider->findClientByLink(self::link('https://x.example/shadowsocks/Shadowsocks https://x.example/openconnect/my-inbound')));
        self::assertSame([], $this->sent(), 'none is long enough for an id');

        $many = VpnUiAnswers::page(array_map(static fn(int $i): array => VpnUiAnswers::row([1], ['email' => "user_{$i}"]), range(1, 3)), 5000);
        $provider = $this->provider([$many, $many, $many]);
        $links = implode(' ', array_map(static fn(int $i): string => "https://x.example/vless-reality-germany-{$i}/vless-reality-france-{$i}", range(1, 5)));
        self::assertNull($provider->findClientByLink(self::link($links)));
        self::assertSame([self::LIST, self::LIST, self::LIST], $this->sent(), 'a page each: what so many accounts have is no id');

        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row()), VpnUiAnswers::settings()]);
        self::assertSame(self::NAME, $provider->findClientByLink(self::link('https://x.example/sub/sub0123456789abc/clash'))?->name, 'the panel\'s own ids are sixteen letters and digits');
    }

    public function testTheServersPrefixReplacesWhateverComesBeforeTheId(): void
    {
        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row()), VpnUiAnswers::settings()], ['subscription_url' => 'https://links.example/s/']);

        self::assertSame('https://links.example/s/sub0123456789abc', $provider->findClient(self::NAME)?->subscriptionUrl);
    }

    public function testWhetherSubscriptionsAreServedIsAskedAnew(): void
    {
        $provider = $this->provider([VpnUiAnswers::settings(on: false), VpnUiAnswers::settings(), VpnUiAnswers::ok(['pageSize' => 50])]);

        self::assertFalse($provider->servesSubscriptions());
        self::assertTrue($provider->servesSubscriptions());
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->servesSubscriptions()));
    }

    public function testTheInboundsOfEveryProtocolAreSoldButXraysWireGuard(): void
    {
        $inbounds = $this->provider([VpnUiAnswers::assignable()])->listInbounds();

        self::assertSame(['1' => 'vless', '2' => 'trojan', '3' => 'l2tp', '4' => 'openvpn', '5' => 'wg-c', '6' => 'shadowsocks', '8' => 'vmess', '9' => 'mtproto'], array_combine(array_map(static fn(InboundInfo $i): string => $i->key, $inbounds), array_map(static fn(InboundInfo $i): ?string => $i->protocol, $inbounds)));
        self::assertSame(['VLESS Reality', 443, true, null, null], [$inbounds[0]->remark, $inbounds[0]->port, $inbounds[0]->enabled, $inbounds[0]->network, $inbounds[0]->security]);
        self::assertSame('vmess:10001', $inbounds[6]->remark, 'one without a name, as the panel calls it');
        self::assertSame([self::SEATS], $this->sent());

        self::assertSame([], $this->provider([VpnUiAnswers::ok(null)])->listInbounds(), 'Go\'s empty list');
        foreach ([[['id' => 1]], ['a' => 1], 'text'] as $obj) {
            $provider = $this->provider([VpnUiAnswers::ok($obj)]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->listInbounds()));
        }
    }

    public function testStatusIsTheHostsVitalsAndItsXray(): void
    {
        $status = ['cpu' => 3.5, 'mem' => ['current' => 1, 'total' => 4], 'disk' => ['current' => 2, 'total' => 8], 'xray' => ['state' => 'running', 'version' => '25.10.31', 'errorMsg' => ''], 'uptime' => 99, 'tcpCount' => 3, 'udpCount' => 4];
        $provider = $this->provider([VpnUiAnswers::ok($status), VpnUiAnswers::ok(['xray' => ['state' => 'stop']] + $status), VpnUiAnswers::ok(['xray' => ['state' => 'error', 'errorMsg' => 'bad config']] + $status), VpnUiAnswers::ok(null)]);

        $read = $provider->status();
        self::assertSame([3.5, 1, 4, 2, 8, CoreState::Running, 'Xray', '25.10.31', 99, 7], [$read->cpuPercent, $read->memoryUsedBytes, $read->memoryTotalBytes, $read->diskUsedBytes, $read->diskTotalBytes, $read->coreState, $read->coreName, $read->coreVersion, $read->uptimeSeconds, $read->connections]);
        self::assertSame(CoreState::Stopped, $provider->status()->coreState);
        self::assertSame([CoreState::Error, 'bad config'], [($failed = $provider->status())->coreState, $failed->coreError]);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->status()), 'nothing measured yet');
    }

    /** Whatever a panel sends as a number is one the shop can add up. */
    public function testAbsurdNumbersAreHeldToWhatAnIntegerTakes(): void
    {
        $provider = $this->provider([VpnUiAnswers::ok(['xray' => ['state' => 'running'], 'tcpCount' => PHP_INT_MAX, 'udpCount' => PHP_INT_MAX]), VpnUiAnswers::ok(['xray' => ['state' => 'running'], 'tcpCount' => -5, 'udpCount' => 7])]);
        self::assertGreaterThan(1 << 60, $provider->status()->connections);
        self::assertSame(7, $provider->status()->connections);

        $provider = $this->provider([VpnUiAnswers::listed(VpnUiAnswers::row([1], ['up' => PHP_INT_MAX, 'down' => PHP_INT_MAX, 'expiryTime' => PHP_INT_MIN])), VpnUiAnswers::settings()]);
        $client = $provider->findClient(self::NAME);
        self::assertGreaterThan(1 << 60, $client?->usedBytes());
        self::assertGreaterThan(0, $client?->expiry->pendingSeconds());
    }

    /** What a panel says it runs is shown to the owner: of whatever wrote it, no more than a version is made of. */
    public function testAVersionIsShownAsNoMoreThanOne(): void
    {
        $hint = VpnUiApiException::tooOld("1.0 <b>call\u{202E} https://x.example/" . str_repeat('9', 90), '1.9.3')->hint;
        self::assertStringContainsString('1.0bcallhttpsx.example' . str_repeat('9', 18) . "\u{2069}", $hint, 'forty characters');
        self::assertStringContainsString('نسخه‌اش را نگفت', VpnUiApiException::tooOld('<>', '1.9.3')->hint);
        self::assertStringContainsString('1.9.2-rc.1+build_7', VpnUiApiException::tooOld('1.9.2-rc.1+build_7', '1.9.3')->hint);
    }

    public function testTheConnectionTestIsHeldToVpnUiASuperAdminAndItsVersion(): void
    {
        foreach (['1.9.3', '1.9.4', 'v2.0.0'] as $version) {
            $this->provider([VpnUiAnswers::assignable(), VpnUiAnswers::permissions(), VpnUiAnswers::version($version)])->testConnection();
            self::assertSame([self::SEATS, self::SUPER, 'GET /panel/api/server/checkUpdate'], $this->sent());
        }
        $this->provider([VpnUiAnswers::ok([]), VpnUiAnswers::permissions(), VpnUiAnswers::version('1.9.4')])->testConnection();

        foreach (['1.9.2', '', 'dev'] as $version) {
            $provider = $this->provider([VpnUiAnswers::assignable(), VpnUiAnswers::permissions(), VpnUiAnswers::version($version)]);
            $failure = self::failure(static fn() => $provider->testConnection());
            self::assertInstanceOf(VpnUiApiException::class, $failure, $version);
            self::assertTrue($failure->unavailable(), $version);
        }

        $provider = $this->provider([VpnUiAnswers::assignable(), VpnUiAnswers::forbidden()]);
        self::assertInstanceOf(AuthenticationException::class, self::failure(static fn() => $provider->testConnection()));

        // A 3x-ui, or a VPN-UI from before accounts: no such route, to a fresh session too.
        $provider = $this->provider([VpnUiAnswers::bare404()]);
        $failure = self::failure(static fn() => $provider->testConnection());
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertStringContainsString('3X-UI', $failure->hint);
    }

    public function testItsConfigsAreInItsSubscriptionAlone(): void
    {
        $provider = $this->provider([]);

        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->configsOf(self::NAME)));
    }

    public function testAReadBeforeAWriteThatTimesOutSaysNothingWasWritten(): void
    {
        $row = VpnUiAnswers::listed(VpnUiAnswers::row());
        foreach ([
            'create' => [[], static fn(ProviderInterface $p) => $p->createClient(['1'], new ClientSpec(self::NAME))],
            'create, its inbound' => [[VpnUiAnswers::assignable()], static fn(ProviderInterface $p) => $p->createClient(['1'], new ClientSpec(self::NAME))],
            'update' => [[], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec(self::NAME))],
            'update, its entry' => [[$row], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec(self::NAME))],
            'rotate' => [[], static fn(ProviderInterface $p) => $p->rotateClientCredentials(self::NAME)],
            'rotate, its entry' => [[$row], static fn(ProviderInterface $p) => $p->rotateClientCredentials(self::NAME)],
            'switch' => [[], static fn(ProviderInterface $p) => $p->setClientEnabled(self::NAME, false)],
            'switch off, its entry' => [[$row], static fn(ProviderInterface $p) => $p->setClientEnabled(self::NAME, false)],
            'switch off on several, an entry' => [[VpnUiAnswers::listed(VpnUiAnswers::row([1, 2]))], static fn(ProviderInterface $p) => $p->setClientEnabled(self::NAME, false)],
            'switch on, its entry' => [[VpnUiAnswers::listed(VpnUiAnswers::row([1], ['enable' => false]))], static fn(ProviderInterface $p) => $p->setClientEnabled(self::NAME, true)],
            'delete' => [[], static fn(ProviderInterface $p) => $p->deleteClient(self::NAME)],
            'delete, its entry' => [[$row], static fn(ProviderInterface $p) => $p->deleteClient(self::NAME)],
            'reset' => [[], static fn(ProviderInterface $p) => $p->resetClientTraffic(self::NAME)],
        ] as $case => [$before, $call]) {
            $provider = $this->provider([...$before, PanelFailures::curl(PanelFailures::TIMEOUT)]);

            self::assertFalse(self::failure(static fn() => $call($provider))->mayHaveBeenDone(), $case);
        }

        $elsewhere = $this->provider([$row, VpnUiAnswers::inbound(1, ['email' => 'someone'])]);
        $failure = self::failure(static fn() => $elsewhere->updateClient(new ClientSpec(self::NAME)));
        self::assertSame(ProviderException::class, $failure::class, 'the list and the inbound disagree: the server is fine');
        self::assertFalse($failure->mayHaveBeenDone());
    }

    /**
     * What fails after a write of the same change was made is one that may have been done, however sure it is that it was
     * not sent itself: a connection refused, a refusal of the panel's.
     */
    public function testAFailureAfterAWriteIsNeverOneOfNothingDone(): void
    {
        $ok = VpnUiAnswers::ok();
        $dead = PanelFailures::curl('cURL error 7: Failed to connect');
        $no = VpnUiAnswers::refused('disk full');
        $row = VpnUiAnswers::listed(VpnUiAnswers::row());
        $off = VpnUiAnswers::row([1, 2], ['enable' => false]);
        $create = static fn(ProviderInterface $p) => $p->createClient(['2', '8'], new ClientSpec(self::NAME));
        $rotate = static fn(ProviderInterface $p) => $p->rotateClientCredentials(self::NAME);
        foreach ([
            'made, its list unread' => [$create, [VpnUiAnswers::assignable(), $ok, $dead], false],
            'made, refused on the second inbound and not taken back' => [$create, [VpnUiAnswers::assignable(), $ok, VpnUiAnswers::listed(VpnUiAnswers::row([2, 8])), $no, $no, $no], false],
            'made, its link unread' => [$create, [VpnUiAnswers::assignable(), $ok, VpnUiAnswers::listed(VpnUiAnswers::row([2, 8])), $ok, $dead], false],
            'left with no account, and not taken off' => [$create, [VpnUiAnswers::assignable(), $ok, VpnUiAnswers::listed(), VpnUiAnswers::permissions(), $no], false],
            'updated, and read back no more' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec(self::NAME)), [$row, VpnUiAnswers::inbound(1), $ok, $dead], false],
            'switched on, the second inbound refused' => [static fn(ProviderInterface $p) => $p->setClientEnabled(self::NAME, true), [VpnUiAnswers::listed($off), VpnUiAnswers::inbound(1), $ok, VpnUiAnswers::inbound(2), $no], false],
            'counters zeroed, and not switched on' => [static fn(ProviderInterface $p) => $p->resetClientTraffic(self::NAME), [VpnUiAnswers::listed($off), $ok, VpnUiAnswers::listed($off), VpnUiAnswers::inbound(1), VpnUiAnswers::inbound(1), $no], false],
            'one inbound deleted, the other not' => [static fn(ProviderInterface $p) => $p->deleteClient(self::NAME), [VpnUiAnswers::listed(VpnUiAnswers::row([1, 2])), VpnUiAnswers::inbound(1), VpnUiAnswers::inbound(2), $ok, $no], false],
            'its VPN connection ended, and not deleted' => [static fn(ProviderInterface $p) => $p->deleteClient(self::NAME), [VpnUiAnswers::listed(VpnUiAnswers::row([3])), $ok, $no], false],
            'a new link, read back no more' => [$rotate, [$row, VpnUiAnswers::inbound(1), $ok, $dead], false],
            'a new link, the second inbound refused' => [$rotate, [VpnUiAnswers::listed(VpnUiAnswers::row([1, 2])), VpnUiAnswers::inbound(1), VpnUiAnswers::inbound(2), $ok, $no], true],
            'a new link, the old one listed' => [$rotate, [$row, VpnUiAnswers::inbound(1), $ok, $row], true],
        ] as $case => [$call, $answers, $inPart]) {
            $provider = $this->provider($answers);
            $failure = self::failure(static fn() => $call($provider));

            self::assertSame([true, $inPart], [$failure->mayHaveBeenDone(), $failure->maybeInPart()], $case);
            self::assertCount(count($answers), $this->sent(), "{$case}: that far");
        }
    }

    /** A name another took in the meantime: the subscription id says that the account listed is not this sale's. */
    public function testACreateWhoseAnswerWasLostTakesNoAccountButItsOwn(): void
    {
        $provider = $this->provider([VpnUiAnswers::assignable(), PanelFailures::curl(PanelFailures::TIMEOUT), VpnUiAnswers::listed(VpnUiAnswers::row([2, 8]))]);

        self::assertTrue(self::failure(static fn() => $provider->createClient(['2', '8'], new ClientSpec(self::NAME)))->mayHaveBeenDone());
        self::assertSame([self::SEATS, self::ADD, self::LIST], $this->sent(), 'nothing is written on another\'s');
    }

    /** A write that got no answer is believed done only when the panel's list shows what it alone gave. */
    public function testASwitchOnWhoseAnswerWasLostIsNotBelievedWhileTheListSaysOff(): void
    {
        $off = VpnUiAnswers::listed(VpnUiAnswers::row([1, 2], ['enable' => false]));
        $provider = $this->provider([$off, VpnUiAnswers::inbound(1), PanelFailures::curl(PanelFailures::TIMEOUT), $off]);

        self::assertTrue(self::failure(static fn() => $provider->setClientEnabled(self::NAME, true))->mayHaveBeenDone());
        self::assertSame([self::LIST, self::get(1), self::UPDATE . self::UUID, self::LIST], $this->sent(), 'its other inbound is not told');
    }

    /** The panel sends its address back in what it says of a failure: a customer's link is in it. */
    public function testALinksTokenIsInNoFailureOfItsSearch(): void
    {
        $token = 'sub0123456789abc';
        foreach ([PanelFailures::curl("cURL error 28: Operation timed out for https://vu.example:2083/aX9k2m/panel/api/clients/list?page=1&search={$token}"), VpnUiAnswers::refused("no such table for {$token}")] as $answer) {
            $provider = $this->provider([$answer]);
            $failure = self::failure(static fn() => $provider->findClientByLink(self::link("https://x.example/sub/{$token}")));

            self::assertStringNotContainsString($token, $failure->getMessage() . ($failure instanceof VpnUiApiException ? $failure->panelMessage : ''));
        }
    }

    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $row = VpnUiAnswers::listed(VpnUiAnswers::row());
        $writes = [
            'create' => [[VpnUiAnswers::assignable(), VpnUiAnswers::inbound(1)], static fn(ProviderInterface $p) => $p->createClient(['1'], new ClientSpec(self::NAME))],
            'update' => [[$row, VpnUiAnswers::inbound(1)], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec(self::NAME))],
            'rotate' => [[$row, VpnUiAnswers::inbound(1)], static fn(ProviderInterface $p) => $p->rotateClientCredentials(self::NAME)],
            'switch' => [[$row, VpnUiAnswers::inbound(1)], static fn(ProviderInterface $p) => $p->setClientEnabled(self::NAME, false)],
            'switch off on several' => [[VpnUiAnswers::listed(VpnUiAnswers::row([1, 2])), VpnUiAnswers::inbound(1)], static fn(ProviderInterface $p) => $p->setClientEnabled(self::NAME, false)],
            'delete' => [[$row, VpnUiAnswers::inbound(1)], static fn(ProviderInterface $p) => $p->deleteClient(self::NAME)],
            'reset' => [[$row], static fn(ProviderInterface $p) => $p->resetClientTraffic(self::NAME)],
        ];
        foreach ($writes as $write => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                // A switch-off that may have been done is looked for: found on still here, it was not.
                $looks = $mayHave && str_starts_with($write, 'switch');
                $provider = $this->provider([...$before, $failure, ...($looks ? [$row] : [])]);

                self::assertSame($mayHave, self::failure(static fn() => $call($provider))->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertSame($looks ? [self::LIST] : [], array_slice($this->sent(), count($before) + 1), "{$write}: {$case}: sent once");
            }
        }
    }

    /** A read that fails is thrown, whatever failed it: never "no such client", nor an empty panel. */
    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        foreach ([
            'a client' => static fn(ProviderInterface $p) => $p->findClient(self::NAME),
            'every client' => static fn(ProviderInterface $p) => $p->listClients(),
            'a link\'s' => static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://x.example/sub/sub0123456789abc')),
            'a config\'s' => static fn(ProviderInterface $p) => $p->findClientByLink(self::link('trojan://Tr0jan-Pass-1@x.example:443')),
            'the inbounds' => static fn(ProviderInterface $p) => $p->listInbounds(),
            'the subscriptions' => static fn(ProviderInterface $p) => $p->servesSubscriptions(),
            'the status' => static fn(ProviderInterface $p) => $p->status(),
            'the connection test' => static fn(ProviderInterface $p) => $p->testConnection(),
        ] as $read => $call) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider([$failure]);

                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider)), "{$read}: {$case}");
            }
        }
    }

    /** An empty success, a bare value or another site's JSON, in an envelope or out of one, says nothing of what was asked. */
    public function testAnAnswerThatSaysNothingOfWhatWasAskedIsAFailure(): void
    {
        $other = ['success' => true, 'obj' => ['status' => 'ok'], 'status' => 'ok'];
        $answers = ['nothing' => '', 'a bare value' => 'true', 'another site\'s' => '{"status":"ok"}', 'in an envelope' => (string) json_encode($other), 'a list in one' => (string) json_encode(['obj' => [['id' => 1, 'title' => 'hello']]] + $other)];
        foreach ($answers as $case => $body) {
            $answer = new Response(200, ['Content-Type' => 'application/json'], $body);
            foreach ([
                'a client' => [[], static fn(ProviderInterface $p) => $p->findClient(self::NAME)],
                'one missing' => [[VpnUiAnswers::listed()], static fn(ProviderInterface $p) => $p->findClient(self::NAME)],
                'every client' => [[], static fn(ProviderInterface $p) => $p->listClients()],
                'every client of a super admin' => [[VpnUiAnswers::permissions()], static fn(ProviderInterface $p) => $p->listClients()],
                'a link\'s' => [[], static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://x.example/sub/sub0123456789abc'))],
                'the inbounds' => [[], static fn(ProviderInterface $p) => $p->listInbounds()],
                'the subscriptions' => [[], static fn(ProviderInterface $p) => $p->servesSubscriptions()],
                'the status' => [[], static fn(ProviderInterface $p) => $p->status()],
                'the connection test' => [[], static fn(ProviderInterface $p) => $p->testConnection()],
                'an inbound to change' => [[VpnUiAnswers::listed(VpnUiAnswers::row())], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec(self::NAME))],
            ] as $read => [$before, $call]) {
                $provider = $this->provider([...$before, $answer]);

                self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $call($provider)), "{$read}: {$case}");
            }
        }
    }

    /**
     * A VPN-UI server signed in to with a super admin's username and password, the panel queued with the sign-in's
     * session and then `$answers`.
     *
     * @param list<Response|NetworkException> $answers
     * @param array<string, mixed> $meta
     */
    private function provider(array $answers, array $meta = []): ProviderInterface
    {
        $this->app(); // registers the encrypter the Server casts need

        $this->panel = new FakePanel();
        $this->panel->raw(VpnUiAnswers::signedIn());
        foreach ($answers as $answer) {
            PanelFailures::queue($this->panel, $answer);
        }
        $server = new Server(['driver' => 'vpn-ui', 'base_url' => 'https://vu.example:2083/aX9k2m', 'username' => 'admin', 'password' => 'S3cret pass', 'meta' => $meta]);

        return (new VpnUiDriver(new PanelTokens(new Encrypter(''), '')))->connect($server, new PanelHttp($this->panel->client(), new NullLogger()));
    }

    /** @return list<string> The calls after the sign-in, "METHOD /path" under the panel's base path. */
    private function sent(): array
    {
        return array_map(static fn(string $call): string => str_replace(' /aX9k2m/', ' /', $call), array_slice($this->panel->calls(), 1));
    }

    /**
     * The form fields of the n-th call after the sign-in.
     *
     * @return array<string, list<string>>
     */
    private function form(int $call): array
    {
        return VpnUiAnswers::form($this->panel->request($call + 1));
    }

    /**
     * The client's entry the n-th call after the sign-in sent.
     *
     * @return array<string, mixed>
     */
    private function entry(int $call): array
    {
        return VpnUiAnswers::sentEntry($this->panel->request($call + 1));
    }

    private static function get(int $inbound): string
    {
        return "GET /panel/api/inbounds/get/{$inbound}";
    }

    private static function delete(int $inbound): string
    {
        return "POST /panel/api/inbounds/{$inbound}/delClientByEmail/" . self::NAME;
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in {$text}.");
    }
}
