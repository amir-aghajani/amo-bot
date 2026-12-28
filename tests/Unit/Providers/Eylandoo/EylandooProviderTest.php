<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Eylandoo;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Eylandoo\EylandooApiException;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\PanelFailures;

/**
 * The Eylandoo connector's operations, held to what its reference and its maker's bot show — and, where they are silent,
 * to a read-back: what the panel keeps is what was sent, or the shop hears of it.
 */
final class EylandooProviderTest extends TestCase
{
    use AsksEylandoo;
    use CatchesPanelFailures;

    private const GIB = 1024 ** 3;
    private const MONTH = 30 * 86400;
    private const USER = '/api/v1/users/amir_1';

    protected function setUp(): void
    {
        Carbon::setTestNow(new Carbon('2026-12-28 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    public function testANewClientIsMadeWithEverySwitchSaidOnEveryNodeThenReadBack(): void
    {
        $provider = $this->provider([self::stats(), self::made(), self::user(['activation_type' => 'flexible_days', 'pending_activation_days' => 30, 'total_traffic_bytes' => 0, 'enable_wg1' => true, 'allowed_wg_instances' => ['wg1', 'wg2']]), self::sub()]);

        $client = $provider->createClient(['wg:1', 'wg:2', 'sb:4', 'openvpn'], new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(self::MONTH), 2, 42, '42 | amir'));

        self::assertSame(['GET /api/v1/users/stats', 'POST /api/v1/users', 'GET ' . self::USER, 'GET ' . self::USER . '/sub'], $this->panel->calls());
        self::assertEquals([
            'username' => 'amir_1', 'max_clients' => 2, 'data_limit' => 30, 'data_limit_unit' => 'GB',
            'activation_type' => 'flexible_days', 'pending_activation_days' => 30, 'nodes' => [1, 4],
            'enable_openvpn' => true, 'enable_l2tp' => false, 'enable_cisco' => false,
            'enable_wg1' => true, 'wg_instances' => ['wg2'], 'enable_singbox' => true, 'singbox_inbounds' => ['reality-main'], 'notes' => '42 | amir',
        ], $this->panel->params(1), 'no password is sent: the panel makes them');
        self::assertSame(['amir_1', true, 30 * self::GIB, self::MONTH, 2, 'https://sub.eylan.test:2083/sub/' . self::TOKEN . '/amir_1'], [$client->name, $client->enabled, $client->totalBytes, $client->expiry->pendingSeconds(), $client->ipLimit, $client->subscriptionUrl]);
    }

    /** OpenVPN is on when it is left out; no limit is a hundred devices, never 0; and nothing is said of what has no limit. */
    public function testAPlanWithoutLimitsAndWithoutOpenVpnSaysSo(): void
    {
        $provider = $this->provider([self::stats(['nodes' => []]), self::made(), self::user(['max_clients' => 100, 'data_limit' => null, 'data_limit_unit' => null, 'enable_openvpn' => false, 'enable_l2tp' => true, 'enable_cisco' => true]), self::sub()]);

        $client = $provider->createClient(['l2tp', 'cisco'], new ClientSpec('amir_1'));

        self::assertEquals([
            'username' => 'amir_1', 'max_clients' => 100, 'activation_type' => 'fixed_date',
            'enable_openvpn' => false, 'enable_l2tp' => true, 'enable_cisco' => true,
            'enable_wg1' => false, 'wg_instances' => [], 'enable_singbox' => false, 'singbox_inbounds' => [],
        ], $this->panel->params(1));
        self::assertSame([0, 0, null, null], [$client->totalBytes, $client->ipLimit, $client->expiry->deadline(), $client->expiry->pendingSeconds()]);
    }

    public function testAnInboundTheKeyMayNoLongerGiveIsRefusedBeforeAnythingIsMade(): void
    {
        foreach (['wg:9', 'sb:9', 'sb:', 'vless', 'wg'] as $key) {
            $provider = $this->provider([self::stats()]);
            $failure = self::failure(static fn() => $provider->createClient(['openvpn', $key], new ClientSpec('amir_1')), $key);

            self::assertInstanceOf(EylandooApiException::class, $failure, $key);
            self::assertNotSame(409, $failure->httpStatus, 'no name taken');
            self::assertFalse($failure->mayHaveBeenDone());
            self::assertStringContainsString('اینباند', $failure->hint);
            self::assertSame(['GET /api/v1/users/stats'], $this->panel->calls());
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->provider([])->createClient([], new ClientSpec('amir_1'));
    }

    /** To a reseller's key a name taken is a success under another name: that user is no one's, and goes. */
    public function testAUserMadeUnderAnotherNameIsDeletedAndTheNameIsTaken(): void
    {
        foreach (['deleted' => self::done(), 'gone already' => self::gone()] as $case => $answer) {
            $provider = $this->provider([self::stats(), self::made('amir_1482'), $answer]);
            $failure = self::failure(static fn() => $provider->createClient(['openvpn'], new ClientSpec('amir_1')), $case);

            self::assertInstanceOf(EylandooApiException::class, $failure);
            self::assertSame([409, false], [$failure->httpStatus, $failure->mayHaveBeenDone()], $case);
            self::assertSame('DELETE /api/v1/users/amir_1482', $this->panel->calls()[2], 'the one it made, never the one asked for');
        }

        $provider = $this->provider([self::stats(), self::made('amir_1482'), PanelFailures::curl(PanelFailures::TIMEOUT)]);
        $stray = self::failure(static fn() => $provider->createClient(['openvpn'], new ClientSpec('amir_1')));
        self::assertInstanceOf(EylandooApiException::class, $stray);
        self::assertTrue($stray->mayHaveBeenDone());
        self::assertNotSame(409, $stray->httpStatus);
        self::assertStringContainsString('amir_1482', $stray->hint);
    }

    /** The main admin's key gets a refusal in words the reference does not show: no 409 is guessed from them. */
    public function testARefusedCreateIsLeftToTheShopToLookFor(): void
    {
        $provider = $this->provider([self::stats(), self::refusal('This username is already registered', 400)]);
        $failure = self::failure(static fn() => $provider->createClient(['openvpn'], new ClientSpec('amir_1')));

        self::assertInstanceOf(EylandooApiException::class, $failure);
        self::assertSame([400, false], [$failure->httpStatus, $failure->mayHaveBeenDone()]);
    }

    /** `/users/stats` and `/users/list_all` are routes of the panel's: a user by that name could never be read. */
    public function testANameThatIsARouteIsTaken(): void
    {
        foreach (['stats', 'list_all', 'Stats'] as $name) {
            $provider = $this->provider([]);
            $failure = self::failure(static fn() => $provider->createClient(['openvpn'], new ClientSpec($name)));

            self::assertInstanceOf(EylandooApiException::class, $failure);
            self::assertSame([409, false, []], [$failure->httpStatus, $failure->mayHaveBeenDone(), $this->panel->calls()]);
        }
    }

    public function testANewUserMadeOtherwiseThanWasSentIsTakenBack(): void
    {
        $spec = new ClientSpec('amir_1', 30 * self::GIB, Expiry::at(new \DateTimeImmutable('2027-01-05 20:30:00 UTC')), 2);
        $right = ['expiry_date_actual_iso' => '2027-01-06T00:00:00'];
        foreach ([
            'less traffic' => ['data_limit' => 20],
            'the unit dropped' => ['data_limit' => 30, 'data_limit_unit' => 'MB'],
            'no quota' => ['data_limit' => null],
            'one device' => ['max_clients' => 1],
            'an earlier end' => ['expiry_date_actual_iso' => '2027-01-05T00:00:00'],
            'no end' => ['expiry_date_actual_iso' => null],
            'a protocol withheld' => ['enable_openvpn' => false],
            'an inbound withheld' => ['allowed_singbox_inbounds' => []],
        ] as $case => $with) {
            $answers = [self::stats(), self::made(), self::user($with + $right)];
            $provider = $this->provider([...$answers, self::done()]);
            $failure = self::failure(static fn() => $provider->createClient(['openvpn', 'sb:4'], $spec), $case);

            self::assertInstanceOf(EylandooApiException::class, $failure, $case);
            self::assertFalse($failure->mayHaveBeenDone(), "{$case}: nothing of it is left");
            self::assertSame('DELETE ' . self::USER, $this->panel->calls()[3], $case);

            $provider = $this->provider([...$answers, self::refusal('No.', 500)]);
            self::assertTrue(self::failure(static fn() => $provider->createClient(['openvpn', 'sb:4'], $spec), $case)->mayHaveBeenDone(), "{$case}: it stands");
        }
    }

    public function testAClientWantedSwitchedOffIsSwitchedOffRightAfterOrTakenBack(): void
    {
        $spec = new ClientSpec('amir_1', 30 * self::GIB, ipLimit: 2, enabled: false);
        $provider = $this->provider([self::stats(), self::made(), self::user(), self::done(), self::user(['is_active' => false]), self::sub()]);

        self::assertFalse($provider->createClient(['openvpn'], $spec)->enabled);
        self::assertSame(['PUT ' . self::USER, ['is_disabled' => true]], [$this->panel->calls()[3], $this->panel->params(3)]);

        foreach (['refused' => [self::refusal('No.', 400)], 'not done' => [self::done(), self::user()], 'no answer' => [PanelFailures::curl(PanelFailures::TIMEOUT)]] as $case => $off) {
            $provider = $this->provider([self::stats(), self::made(), self::user(), ...$off, self::done()]);
            $failure = self::failure(static fn() => $provider->createClient(['openvpn'], $spec), $case);
            self::assertFalse($failure->mayHaveBeenDone(), "{$case}: taken back");
            $calls = $this->panel->calls();
            self::assertSame('DELETE ' . self::USER, end($calls), $case);

            $provider = $this->provider([self::stats(), self::made(), self::user(), ...$off, self::refusal('No.', 400)]);
            self::assertTrue(self::failure(static fn() => $provider->createClient(['openvpn'], $spec), $case)->mayHaveBeenDone(), "{$case}: there still");
        }

        // Used up already (a service moved after its end), its answer says nothing of the switch: written all the same.
        $ended = ['is_active' => false, 'is_expired' => true, 'expiry_date_actual_iso' => '2026-12-20T00:00:00'];
        $provider = $this->provider([self::stats(), self::made(), self::user($ended), self::done(), self::user($ended), self::sub()]);
        self::assertFalse($provider->createClient(['openvpn'], new ClientSpec('amir_1', 30 * self::GIB, Expiry::at(new \DateTimeImmutable('2026-12-20 12:00:00 UTC')), 2, enabled: false))->enabled);
    }

    public function testAnUpdateReadsTheUserWritesItsLimitsInOnePutAndReadsItAgain(): void
    {
        $provider = $this->provider([self::user(), self::done(), self::user(['data_limit' => 51200.5, 'data_limit_unit' => 'MB', 'max_clients' => 3, 'expiry_date_actual_iso' => '2027-01-29T00:00:00'])]);

        $client = $provider->updateClient(new ClientSpec('amir_1', 50 * self::GIB + 524288, Expiry::at(new \DateTimeImmutable('2027-01-28 10:00:00 UTC')), 3, 42, 'renewed'));

        self::assertSame(['GET ' . self::USER, 'PUT ' . self::USER, 'GET ' . self::USER], $this->panel->calls());
        self::assertEquals(['data_limit' => 51200.5, 'data_limit_unit' => 'MB', 'max_clients' => 3, 'activation_type' => 'fixed_date', 'expiry_date_str' => '2027-01-29', 'notes' => 'renewed'], $this->panel->params(1), 'neither its protocols, nor its nodes, nor the switch it has');
        self::assertSame([50 * self::GIB + 524288, 3, '2027-01-28 20:30', 1000, null], [$client->totalBytes, $client->ipLimit, $client->expiry->deadline()?->format('Y-m-d H:i'), $client->usedBytes(), $client->subscriptionUrl]);
    }

    public function testAnUpdateToNoLimitsClearsThem(): void
    {
        $provider = $this->provider([self::user(), self::done(), self::user(['data_limit' => 0, 'max_clients' => 100])]);
        $client = $provider->updateClient(new ClientSpec('amir_1'));

        $sent = $this->panel->params(1);
        self::assertSame([null, null, 100], [$sent['data_limit'], $sent['expiry_date_str'], $sent['max_clients']]);
        self::assertArrayHasKey('expiry_date_str', $sent, 'null clears an end; left out, it would stay');
        self::assertArrayNotHasKey('notes', $sent);
        self::assertSame([0, 0, null], [$client->totalBytes, $client->ipLimit, $client->expiry->deadline()]);
    }

    /** A term that waits for the first connection again is started over, which empties the traffic: only where none was used. */
    public function testATermThatWaitsAgainIsStartedOverOnlyWhereNoTrafficIsLost(): void
    {
        $spec = new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(self::MONTH), 2);
        $began = ['activation_type' => 'flexible_days', 'pending_activation_days' => 30, 'first_connection_at_iso' => '2026-11-20T09:00:00', 'expiry_date_actual_iso' => '2026-12-20T09:00:00', 'total_traffic_bytes' => 0];
        $waits = ['first_connection_at_iso' => null, 'expiry_date_actual_iso' => null] + $began;

        $provider = $this->provider([self::user($began), self::done(), self::user($waits)]);
        self::assertSame(self::MONTH, $provider->updateClient($spec)->expiry->pendingSeconds());
        self::assertTrue($this->panel->params(1)['reset_activation']);

        $provider = $this->provider([self::user($waits), self::done(), self::user($waits)]);
        $provider->updateClient($spec);
        self::assertArrayNotHasKey('reset_activation', $this->panel->params(1), 'waiting still: nothing to start over');

        $provider = $this->provider([self::user($began), self::done(), self::user($began)]);
        self::assertTrue(self::failure(static fn() => $provider->updateClient($spec))->mayHaveBeenDone(), 'the panel left it as it was');
    }

    /** A day bought after the time ran out keeps the traffic used: the day starts now, to the midnight after its end. */
    public function testATermThatWouldWaitAgainStartsNowForAUserThatUsedTraffic(): void
    {
        $began = ['activation_type' => 'flexible_days', 'pending_activation_days' => 30, 'first_connection_at_iso' => '2026-11-20T09:00:00', 'expiry_date_actual_iso' => '2026-12-20T09:00:00', 'data_limit' => 50, 'total_traffic_bytes' => 45 * self::GIB];
        foreach ([[86400, '2026-12-30'], [36 * 3600, '2026-12-31'], [self::MONTH, '2027-01-28']] as [$seconds, $date]) {
            $provider = $this->provider([self::user($began), self::done(), self::user(['activation_type' => 'fixed_date', 'expiry_date_actual_iso' => "{$date}T00:00:00"] + $began)]);

            $client = $provider->updateClient(new ClientSpec('amir_1', 50 * self::GIB, Expiry::afterFirstUse($seconds), 2));

            $sent = $this->panel->params(1);
            self::assertArrayNotHasKey('reset_activation', $sent);
            self::assertSame(['fixed_date', $date], [$sent['activation_type'], $sent['expiry_date_str']]);
            self::assertSame(45 * self::GIB, $client->usedBytes());
            $lasts = $client->expiry->deadline()?->getTimestamp() - now()->getTimestamp();
            $days = (int) ceil($seconds / 86400) * 86400;
            self::assertTrue($lasts >= $days && $lasts < $days + 86400, 'as long as the shop allows a panel of whole days');
        }
    }

    /** The reference calls an edit form-like in one revision: what it was not sent must be as it was. */
    public function testAWriteThatChangedWhatTheUserReachesFailsNamingIt(): void
    {
        $user = ['is_active' => true, 'enable_l2tp' => false, 'enable_wg1' => true, 'allowed_wg_instances' => ['wg2'], 'allowed_singbox_inbounds' => ['reality-main'], 'allowed_nodes' => ['1', '4']];
        foreach ([
            'enable_openvpn' => false, 'enable_l2tp' => true, 'enable_wg1' => false, 'enable_singbox' => false,
            'allowed_wg_instances' => [], 'allowed_singbox_inbounds' => ['reality-main', 'ss-main'], 'allowed_nodes' => [],
        ] as $field => $now) {
            $provider = $this->provider([self::user($user), self::done(), self::user([$field => $now] + $user)]);
            $update = self::failure(static fn() => $provider->updateClient(new ClientSpec('amir_1', 30 * self::GIB, ipLimit: 2)), $field);
            self::assertTrue($update->mayHaveBeenDone(), $field);
            self::assertStringContainsString($field, $update->getMessage());

            $provider = $this->provider([self::user($user), self::done(), self::user([$field => $now, 'is_active' => false] + $user)]);
            self::assertStringContainsString($field, self::failure(static fn() => $provider->setClientEnabled('amir_1', false), $field)->getMessage(), 'a switch sends less still');
        }
        // In another order, or as numbers, it is what it was.
        $provider = $this->provider([self::user($user), self::done(), self::user(['allowed_nodes' => [4, 1]] + $user)]);
        self::assertTrue($provider->updateClient(new ClientSpec('amir_1', 30 * self::GIB, ipLimit: 2))->enabled);
    }

    /** A switch is sent alone: limits lost on the way would leave a user without any. */
    public function testASwitchThatChangedALimitFailsAfterTheWrite(): void
    {
        foreach (['quota' => ['data_limit' => null], 'device limit' => ['max_clients' => 1], 'end' => ['expiry_date_actual_iso' => '2027-01-06T00:00:00']] as $what => $with) {
            $provider = $this->provider([self::user(), self::done(), self::user(['is_active' => false] + $with)]);
            $failure = self::failure(static fn() => $provider->setClientEnabled('amir_1', false), $what);
            self::assertTrue($failure->mayHaveBeenDone());
            self::assertStringContainsString($what, $failure->getMessage());
        }
    }

    /** No node named is every node, as the maker's bot shows it; one left out is a location the customer paid for. */
    public function testANewUserWithoutItsNodesIsTakenBack(): void
    {
        $spec = new ClientSpec('amir_1', 30 * self::GIB, ipLimit: 2);
        foreach ([['1', '4'], [4, 1, 9], ['main', 'node_1', 'node_4'], [], ['Germany']] as $nodes) {
            self::assertSame('amir_1', $this->provider([self::stats(), self::made(), self::user(['allowed_nodes' => $nodes]), self::sub()])->createClient(['openvpn'], $spec)->name);
        }
        $provider = $this->provider([self::stats(), self::made(), self::user(['allowed_nodes' => ['1']]), self::done()]);
        $failure = self::failure(static fn() => $provider->createClient(['openvpn'], $spec));
        self::assertStringContainsString('allowed_nodes', $failure->getMessage());
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame('DELETE ' . self::USER, $this->panel->calls()[3]);
    }

    public function testAnUpdateThePanelKeptOtherwiseFailsAfterTheWrite(): void
    {
        $spec = new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(self::MONTH), 2);
        $right = ['activation_type' => 'flexible_days', 'pending_activation_days' => 30];
        foreach (['quota' => ['data_limit' => 29.99], 'device limit' => ['max_clients' => 1], 'end' => ['pending_activation_days' => 7]] as $what => $with) {
            $provider = $this->provider([self::user(), self::done(), self::user($with + $right)]);
            $failure = self::failure(static fn() => $provider->updateClient($spec), $what);

            self::assertInstanceOf(EylandooApiException::class, $failure, $what);
            self::assertTrue($failure->mayHaveBeenDone(), $what);
            self::assertStringContainsString($what, $failure->getMessage());
            self::assertCount(3, $this->panel->calls(), 'nothing is undone');
        }
    }

    /** Raised limits switch a user back on by themselves. */
    public function testAUserKeptOffIsSwitchedOffOnceMoreAfterAnUpdateThatTurnedItOn(): void
    {
        $spec = new ClientSpec('amir_1', 30 * self::GIB, ipLimit: 2, enabled: false);
        $provider = $this->provider([self::user(['is_active' => false]), self::done(), self::user(), self::done(), self::user(['is_active' => false])]);

        self::assertFalse($provider->updateClient($spec)->enabled);
        self::assertArrayNotHasKey('is_disabled', $this->panel->params(1), 'off already');
        self::assertSame(['is_disabled' => true], $this->panel->params(3));

        $provider = $this->provider([self::user(['is_active' => false]), self::done(), self::user(), self::refusal('No.', 400)]);
        self::assertTrue(self::failure(static fn() => $provider->updateClient($spec))->mayHaveBeenDone(), 'the limits are there');
    }

    public function testSwitchingWritesTheSwitchItselfAndIsHeldToIt(): void
    {
        $provider = $this->provider([self::user(), self::done(), self::user(['is_active' => false])]);
        $provider->setClientEnabled('amir_1', false);
        self::assertSame(['GET ' . self::USER, 'PUT ' . self::USER, 'GET ' . self::USER], $this->panel->calls(), 'never the toggle, which a second try would undo');
        self::assertSame(['is_disabled' => true], $this->panel->params(1));

        foreach ([[true, []], [false, ['is_active' => false]], [false, ['is_active' => true, 'is_disabled' => true]]] as [$enabled, $as]) {
            $provider = $this->provider([self::user($as)]);
            $provider->setClientEnabled('amir_1', $enabled);
            self::assertCount(1, $this->panel->calls(), 'as asked already');
        }

        $provider = $this->provider([self::user(), self::done(), self::user()]);
        self::assertTrue(self::failure(static fn() => $provider->setClientEnabled('amir_1', false))->mayHaveBeenDone());
    }

    /**
     * `is_active` is false for one out of time or traffic too. Where the answer does not say `is_disabled`, such a user
     * reads as off: it may be off by hand as well, and never reads as running then.
     */
    public function testAUserNeverReadsAsOnWhenAHandMayHaveSwitchedItOff(): void
    {
        foreach ([
            'on' => [[], true],
            'off by hand' => [['is_active' => false], false],
            'ended, still active' => [['is_expired' => true], true],
            'ended' => [['is_active' => false, 'is_expired' => true], false],
            'out of days' => [['is_active' => false, 'remaining_days' => 0], false],
            'limited' => [['is_active' => false, 'is_data_limited' => true], false],
            'past its quota' => [['is_active' => false, 'total_traffic_bytes' => 30 * self::GIB], false],
            'said off' => [['is_active' => true, 'is_disabled' => true], false],
            'ended and said off' => [['is_active' => false, 'is_expired' => true, 'is_disabled' => true], false],
            'ended and said on' => [['is_active' => false, 'is_expired' => true, 'is_disabled' => false], true],
        ] as $case => [$with, $enabled]) {
            self::assertSame($enabled, $this->provider([self::user($with), self::sub()])->findClient('amir_1')?->enabled, $case);
        }
    }

    /**
     * The shop sends a user back as it was read when only its owner changed: the switch is then not written, or the panel's
     * own cut would become a hand's. Asked on, a run-out user is.
     */
    public function testAnUpdateWritesTheSwitchOnlyWhenItChangesIt(): void
    {
        $ended = ['is_active' => false, 'is_expired' => true];
        foreach ([
            'ran out, sent back' => [$ended, false, null],
            'ran out, renewed' => [$ended, true, false],
            'off, sent back' => [['is_active' => false], false, null],
            'off, renewed' => [['is_active' => false], true, false],
            'on, sent back' => [[], true, null],
            'on, to be off' => [[], false, true],
        ] as $case => [$as, $enabled, $sent]) {
            $provider = $this->provider([self::user($as), self::done(), self::user(['is_active' => $enabled] + $as)]);
            self::assertSame($enabled, $provider->updateClient(new ClientSpec('amir_1', 30 * self::GIB, ipLimit: 2, enabled: $enabled))->enabled, $case);
            self::assertSame($sent, $this->panel->params(1)['is_disabled'] ?? null, $case);
        }
    }

    /** An end the panel writes as its day's last minute, sent back as it was read, is the date it had. */
    public function testAnEndOfTheDaySentBackIsTheSameDate(): void
    {
        $user = self::user(['expiry_date_actual_iso' => '2027-01-05T23:59:59']);
        $provider = $this->provider([$user, self::sub(), $user, self::done(), $user]);
        $read = $provider->findClient('amir_1') ?? self::fail('no user');

        $after = $provider->updateClient(new ClientSpec('amir_1', $read->totalBytes, $read->expiry, 2));

        self::assertSame('2027-01-05', $this->panel->params(3)['expiry_date_str']);
        self::assertEquals($read->expiry, $after->expiry);
    }

    /** What stopped a used-up user cannot be told, so its switch is written whatever is asked, and taken as written. */
    public function testTheSwitchOfAUsedUpUserIsWrittenAllTheSame(): void
    {
        $ended = ['is_active' => false, 'is_expired' => true];
        foreach ([true, false] as $enabled) {
            $provider = $this->provider([self::user($ended), self::done(), self::user($ended)]);
            $provider->setClientEnabled('amir_1', $enabled);
            self::assertSame(['is_disabled' => !$enabled], $this->panel->params(1));

            $provider = $this->provider([self::user($ended), self::done(), self::user($ended)]);
            self::assertSame($enabled, $provider->updateClient(new ClientSpec('amir_1', 30 * self::GIB, ipLimit: 2, enabled: $enabled))->enabled);
        }
        // Off on its last day, with time left by the panel's word: a hand's doing.
        $provider = $this->provider([self::user(['is_active' => false, 'is_expired' => false, 'remaining_days' => 0])]);
        $provider->setClientEnabled('amir_1', false);
        self::assertCount(1, $this->panel->calls());
    }

    public function testFindClientReadsTheCountersThatAddUpToThePanelsTotal(): void
    {
        $client = $this->provider([self::user(['is_online' => true]), self::sub()])->findClient('amir_1', presence: true);
        self::assertNotNull($client);
        self::assertSame([300, 700, 1000, true, 2], [$client->uploadBytes, $client->downloadBytes, $client->usedBytes(), $client->online, $client->ipLimit]);

        self::assertNull($this->provider([self::user(), self::sub()])->findClient('amir_1')?->online, 'not asked');
        // The reference's own example says the total alone; an older one may count more than up and down.
        self::assertSame(5000, $this->provider([self::json(array_diff_key(['success' => true, 'total_traffic_bytes' => 5000] + self::row(), ['upload_bytes' => 1, 'download_bytes' => 1])), self::sub()])->findClient('amir_1')?->usedBytes());
        self::assertSame(1000, $this->provider([self::json(array_diff_key(['success' => true] + self::row(), ['total_traffic_bytes' => 1])), self::sub()])->findClient('amir_1')?->usedBytes());
        self::assertSame([0, 0, 99], array_map(fn(int $devices): ?int => $this->provider([self::user(['max_clients' => $devices]), self::sub()])->findClient('amir_1')?->ipLimit, [100, 250, 99]));
    }

    public function testAMissingUserIsNoClientOnlyOnThePanelsWordOrItsWholeList(): void
    {
        self::assertNull($this->provider([self::gone()])->findClient('amir_1'));

        $odd = self::refusal('No such account', 404);
        $list = static fn(array $body): Response => self::json(['success' => true] + $body);
        self::assertNull($this->provider([$odd, $list(['users' => [self::row(['username' => 'sara_2'])]])])->findClient('amir_1'));
        self::assertNull($this->provider([$odd, $list(['main_admin_users' => [], 'sub_admins' => [['id' => 1, 'users' => []]]])])->findClient('amir_1'));
        foreach ([
            'listed all the same' => $list(['users' => [self::row()]]),
            'a reseller\'s user' => $list(['main_admin_users' => [], 'sub_admins' => [['id' => 1, 'users' => [self::row()]]]]),
            'a list without the resellers\' users' => $list(['main_admin_users' => [], 'sub_admins' => [['id' => 1]]]),
        ] as $case => $answer) {
            $provider = $this->provider([self::refusal('No such account', 404), $answer]);
            self::assertInstanceOf(EylandooApiException::class, self::failure(static fn() => $provider->findClient('amir_1'), $case), $case);
        }
    }

    /** Without its quota or its end a user would read as unlimited; by another name, as another's. */
    public function testAnAnswerThatDoesNotSayAllOfTheUserIsNoUser(): void
    {
        foreach (['data_limit', 'expiry_date_actual_iso', 'activation_type', 'is_active', 'username'] as $field) {
            $provider = $this->provider([self::json(array_diff_key(['success' => true] + self::row(), [$field => 1]))]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->findClient('amir_1'), $field), $field);
        }
        $provider = $this->provider([self::user(['username' => 'amir_12'])]);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->findClient('amir_1')));
    }

    /** No number a panel writes breaks the shop, nor reads as none: one out of range is an answer not understood. */
    public function testANumberOutOfRangeIsNotUnderstood(): void
    {
        $waits = ['activation_type' => 'flexible_days', 'pending_activation_days' => 30];
        $began = ['first_connection_at_iso' => '2026-12-20T09:00:00'] + $waits;
        $absurd = ['99999999999999999999', '1e999', '-5'];
        foreach ([
            'days waiting' => [$waits, 'pending_activation_days', ['200000000000000', '1e17', '30.5']],
            'days started' => [$began, 'pending_activation_days', ['200000000000000', '1e17']],
            'the quota' => [[], 'data_limit', ['200000000000000', '1e17']],
            'the traffic' => [['upload_bytes' => null], 'total_traffic_bytes', []],
        ] as $what => [$user, $field, $more]) {
            foreach ([...$absurd, ...$more] as $number) {
                // As JSON writes it, no quotes around it: 1e999 is read as infinite.
                $body = str_replace('"@"', $number, (string) json_encode(['success' => true] + [$field => '@'] + self::row($user)));
                $provider = $this->provider([new Response(200, ['Content-Type' => 'application/json'], $body)]);
                self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->findClient('amir_1'), "{$what}: {$number}"), "{$what}: {$number}");
            }
        }
        // A device limit is not required of an answer: one below zero is not said, one past any is none.
        self::assertSame([null, 0], array_map(fn(int|float $devices): ?int => $this->provider([self::user(['max_clients' => $devices]), self::sub()])->findClient('amir_1')?->ipLimit, [-1, 1e30]));
        self::assertNull($this->provider([self::stats(['wg_instances' => [['id' => 1, 'name' => 'wg1', 'port' => 1e15]]])])->listInbounds()[3]->port);
    }

    /** One such row leaves the list unread, not the server's sync broken: each service is asked for on its own. */
    public function testAListedUserWithANumberOutOfRangeLeavesTheListUnread(): void
    {
        $row = self::row(['activation_type' => 'flexible_days', 'pending_activation_days' => 200_000_000_000_000]);
        $provider = $this->provider([self::json(['success' => true, 'users' => [$row, self::row(['username' => 'sara_2'])]])]);

        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->listClients()));
    }

    public function testAListTooLargeForTheHostIsNoListOfItsUsers(): void
    {
        $provider = $this->provider([self::json(['success' => true, 'users' => [self::row()]])], most: 100);

        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->listClients()));
    }

    /** Left out, such a row would say that a user is gone, or that there is none. */
    public function testAListWithARowNotUnderstoodIsNoList(): void
    {
        $nameless = array_diff_key(self::row(), ['username' => 1]);
        foreach ([
            'a row without its username' => ['users' => [self::row(['username' => 'sara_2']), $nameless]],
            'an empty username' => ['users' => [self::row(['username' => ''])]],
            'a row that is a word' => ['users' => ['amir_1']],
            'a reseller\'s row' => ['main_admin_users' => [], 'sub_admins' => [['id' => 1, 'users' => [$nameless]]]],
            'resellers that are words' => ['main_admin_users' => [], 'sub_admins' => ['agent1']],
        ] as $case => $body) {
            $list = self::json(['success' => true] + $body);
            $odd = self::refusal('No such account', 404);
            foreach ([
                'the sync' => [[$list], static fn(ProviderInterface $p) => $p->listClients()],
                'a user missing in other words' => [[$odd, $list], static fn(ProviderInterface $p) => $p->findClient('amir_1')],
                'a claim' => [[$list], static fn(ProviderInterface $p) => $p->findClientByLink(self::link('trojan://nobodys-password@example.com:443'))],
                'the connection test' => [[self::stats(), $list], static fn(ProviderInterface $p) => $p->testConnection()],
            ] as $who => [$answers, $call]) {
                $provider = $this->provider($answers);
                self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $call($provider), "{$case}: {$who}"), "{$case}: {$who}");
            }
        }
    }

    public function testDeletingReadsTheUserFirst(): void
    {
        $this->provider([self::user(), self::done()])->deleteClient('amir_1');
        self::assertSame(['GET ' . self::USER, 'DELETE ' . self::USER], $this->panel->calls());

        foreach (['before' => [self::gone()], 'meanwhile' => [self::user(), self::gone()]] as $case => $answers) {
            $provider = $this->provider($answers);
            self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->deleteClient('amir_1'), $case), $case);
        }
    }

    public function testAResetLeavesAUserThatWasOffSwitchedOff(): void
    {
        $empty = ['total_traffic_bytes' => 0];
        $this->provider([self::user($empty)])->resetClientTraffic('amir_1');
        self::assertCount(1, $this->panel->calls(), 'nothing used, nothing sent');

        $off = self::user(['is_active' => false]);
        $this->provider([$off, self::done(), self::user($empty), self::done(), self::user(['is_active' => false] + $empty)])->resetClientTraffic('amir_1');
        self::assertSame(['PUT ' . self::USER, ['is_disabled' => true]], [$this->panel->calls()[3], $this->panel->params(3)]);

        $provider = $this->provider([self::user(['is_active' => false]), self::done(), self::user($empty), self::refusal('No.', 400)]);
        self::assertTrue(self::failure(static fn() => $provider->resetClientTraffic('amir_1'))->mayHaveBeenDone(), 'the counters are empty');

        // Limited, not switched off: the reset is what lets it back on.
        $this->provider([self::user(['is_active' => false, 'is_data_limited' => true]), self::done(), self::user($empty)])->resetClientTraffic('amir_1');
        self::assertCount(3, $this->panel->calls());
    }

    public function testAResetThatLeftTheTrafficAsItWasFailsAfterTheWrite(): void
    {
        foreach ([0, 400] as $since) {
            $this->provider([self::user(), self::done(), self::user(['total_traffic_bytes' => $since])])->resetClientTraffic('amir_1');
            self::assertSame(['GET ' . self::USER, 'POST ' . self::USER . '/reset_traffic', 'GET ' . self::USER], $this->panel->calls(), 'used since, it is reset all the same');
        }
        foreach ([1000, 1200] as $still) {
            $provider = $this->provider([self::user(), self::done(), self::user(['total_traffic_bytes' => $still])]);
            $failure = self::failure(static fn() => $provider->resetClientTraffic('amir_1'), (string) $still);
            self::assertInstanceOf(EylandooApiException::class, $failure);
            self::assertTrue($failure->mayHaveBeenDone());
            self::assertStringContainsString('صفر نکرد', $failure->hint);
        }
    }

    /** More than 99 is no limit on this panel: sent as one, read back as one, and never refused. */
    public function testADeviceLimitPastNinetyNineIsNoLimit(): void
    {
        foreach ([[1, 1, 1], [99, 99, 99], [100, 100, 0], [150, 100, 0], [1000, 100, 0], [0, 100, 0]] as [$limit, $sent, $read]) {
            $spec = new ClientSpec('amir_1', 30 * self::GIB, ipLimit: $limit);
            $user = self::user(['max_clients' => $sent]);

            self::assertSame($read, $this->provider([self::stats(), self::made(), $user, self::sub()])->createClient(['openvpn'], $spec)->ipLimit, "a new client of {$limit}");
            self::assertSame($sent, $this->panel->params(1)['max_clients']);

            self::assertSame($read, $this->provider([self::user(['max_clients' => 5]), self::done(), $user])->updateClient($spec)->ipLimit, "an update to {$limit}");
            self::assertSame($sent, $this->panel->params(1)['max_clients']);
        }

        // 250 given by hand on the panel is no limit to the shop, which writes its own word for that.
        $theirs = self::user(['max_clients' => 250]);
        $provider = $this->provider([$theirs, self::sub(), $theirs, self::done(), self::user(['max_clients' => 100])]);
        $read = $provider->findClient('amir_1')?->ipLimit;
        self::assertSame(0, $read);
        self::assertSame(0, $provider->updateClient(new ClientSpec('amir_1', 30 * self::GIB, ipLimit: $read))->ipLimit);
        self::assertSame(100, $this->panel->params(3)['max_clients']);
    }

    public function testRotatingRevokesTheLinkAndIsHeldToAnotherOne(): void
    {
        $provider = $this->provider([self::user(), self::sub(), self::done(), self::user(), self::sub('0a1b2c3d4e5f6071')]);

        self::assertSame('https://sub.eylan.test:2083/sub/0a1b2c3d4e5f6071/amir_1', $provider->rotateClientCredentials('amir_1')->subscriptionUrl);
        self::assertSame('POST ' . self::USER . '/revoke', $this->panel->calls()[2]);

        $provider = $this->provider([self::user(), self::sub(), self::done(), self::user(), self::sub()]);
        self::assertTrue(self::failure(static fn() => $provider->rotateClientCredentials('amir_1'))->mayHaveBeenDone());

        $provider = $this->provider([self::user(['is_active' => false]), self::sub(), self::done(), self::user(), self::done(), self::user(['is_active' => false]), self::sub('0a1b2c3d4e5f6071')]);
        self::assertFalse($provider->rotateClientCredentials('amir_1')->enabled, 'off as it was');
    }

    public function testTheServersPrefixComesBeforeTheTokenAndTheName(): void
    {
        $link = fn(string $url, ?string $prefix): ?string => $this->provider([self::user(), self::json(['success' => true, 'sub_url' => $url])], $prefix)->findClient('amir_1')?->subscriptionUrl;

        self::assertSame('https://my.example/s/' . self::TOKEN . '/amir_1', $link('https://sub.eylan.test/sub/' . self::TOKEN . '/amir_1', 'https://my.example/s'));
        self::assertSame('https://my.example/s/amir_1?token=abc', $link('http://sub.eylan.test/sub/amir_1?token=abc', 'https://my.example/s'), 'an older panel\'s');
        self::assertSame(self::BASE . '/sub/' . self::TOKEN . '/amir_1', $link('/sub/' . self::TOKEN . '/amir_1', null));

        foreach (['', 'https://sub.eylan.test/'] as $none) {
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $link($none, null)));
        }
    }

    public function testEveryDocumentedShapeOfTheListIsRead(): void
    {
        $sara = self::row(['username' => 'sara_2', 'is_active' => false]);
        foreach ([
            'a reseller\'s, or the reference\'s' => ['users' => [self::row(), $sara]],
            'the maker\'s bot\'s' => ['main_admin_users' => [self::row()], 'sub_admins' => [['id' => 1, 'username' => 'agent', 'users' => [$sara]]]],
            'January\'s' => ['main_admin' => ['users' => [self::row()]], 'sub_admins' => [['id' => 1, 'users' => [$sara]]]],
        ] as $case => $body) {
            $clients = $this->provider([self::json(['success' => true] + $body)])->listClients();
            self::assertSame([['amir_1', true, null], ['sara_2', false, null]], array_map(static fn($client): array => [$client->name, $client->enabled, $client->subscriptionUrl], $clients), $case);
            self::assertSame(['GET /api/v1/users/list_all'], $this->panel->calls());
        }
        self::assertSame([], $this->provider([self::json(['success' => true, 'users' => []])])->listClients());

        foreach ([['success' => true], ['success' => true, 'users' => 'none'], ['success' => true, 'main_admin' => []], ['success' => true, 'sub_admins' => []]] as $body) {
            $provider = $this->provider([self::json($body)]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->listClients()), (string) json_encode($body));
        }
        // The reference's own example of a row says no end: the shop asks for each service on its own.
        $provider = $this->provider([self::json(['success' => true, 'users' => [['username' => 'user123', 'active_connections' => 0, 'data_limit' => 50, 'download_bytes' => 10240, 'is_active' => true]]])]);
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->listClients()));
    }

    public function testALinkIsItsUsersOnlyWithItsWholeToken(): void
    {
        foreach (['amir_1', 'amir_reza', 'x'] as $name) {
            $link = self::link('https://any.example/sub/' . self::TOKEN . "/{$name}");
            $provider = $this->provider([self::sub(name: $name), self::user(['username' => $name]), self::sub(name: $name)]);
            self::assertSame($name, $provider->findClientByLink($link)?->name);
            self::assertSame(["GET /api/v1/users/{$name}/sub", "GET /api/v1/users/{$name}", "GET /api/v1/users/{$name}/sub"], $this->panel->calls());

            foreach (['another-token-1', self::TOKEN . '0', substr(self::TOKEN, 0, 12), strtoupper(self::TOKEN)] as $token) {
                self::assertNull($this->provider([self::sub($token, $name)])->findClientByLink($link), "{$name}: a revoked link, or a guess ({$token})");
            }
            self::assertNull($this->provider([self::gone()])->findClientByLink($link), 'no such user');
        }
        // An older panel's link has its token in the query, which is not read: the name alone proves nothing.
        self::assertNull($this->provider([])->findClientByLink(self::link('https://any.example/sub/amir_reza?token=abc')), 'nor is the panel asked');
        foreach (['subscribe', 'Subscribe', 'user-links'] as $folder) {
            self::assertNull($this->provider([])->findClientByLink(self::link("https://any.example/{$folder}/amir_1")), 'a folder is no token: nothing to prove the claim by');
        }
        $old = 'https://sub.eylan.test/subscribe7/amir_1?token=';
        self::assertNull($this->provider([self::json(['success' => true, 'sub_url' => "{$old}real"])])->findClientByLink(self::link("{$old}guess")), 'the folder before the name is no token');
        self::assertNull($this->provider([])->findClientByLink(self::link('https://any.example/sub/' . self::TOKEN . '/list_all')), 'a route is no user');
    }

    public function testAConfigIsTheUserWhoseIdOrPasswordItCarries(): void
    {
        $sara = self::row(['username' => 'sara_2', 'singbox_uuid' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', 'singbox_password' => 'another-password']);
        $list = self::json(['success' => true, 'users' => [$sara, self::row()]]);
        foreach (['vless://' . strtoupper(self::UUID) . '@example.com:20001?security=reality#x', 'trojan://' . rawurlencode(self::SB_PASSWORD) . '@example.com:443'] as $config) {
            self::assertSame('amir_1', $this->provider([$list, self::user(), self::sub()])->findClientByLink(self::link($config))?->name, $config);
        }
        self::assertNull($this->provider([$list])->findClientByLink(self::link('trojan://nobodys-password@example.com:443')));
        self::assertNull($this->provider([self::json(['success' => true, 'users' => [self::row(['username' => 'sara_2']), self::row()]])])->findClientByLink(self::link('vless://' . self::UUID . '@example.com:1')), 'two users: no claim');
    }

    public function testAListWithoutTheSingBoxCredentialsCannotSayAConfigIsNoOnes(): void
    {
        $bare = array_diff_key(self::row(), ['singbox_uuid' => 1, 'singbox_password' => 1]);
        $link = self::link('vless://' . self::UUID . '@example.com:20001');
        foreach ([
            'said of nobody' => ['users' => [$bare]],
            'the resellers\' users left out' => ['main_admin_users' => [self::row(['username' => 'sara_2', 'singbox_uuid' => null])], 'sub_admins' => [['id' => 1]]],
        ] as $case => $body) {
            $provider = $this->provider([self::json(['success' => true] + $body)]);
            self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->findClientByLink($link), $case), $case);
        }
        foreach ([[], [['singbox_uuid' => null] + $bare]] as $users) {
            self::assertNull($this->provider([self::json(['success' => true, 'users' => $users])])->findClientByLink($link));
        }
    }

    /** The last part of another panel's link may be its customer's secret: this panel is not asked for it. */
    public function testAnotherPanelsLinkIsNotAskedAbout(): void
    {
        foreach ([
            'Marzneshin' => 'https://marz.example/sub/reza_2024/0123456789abcdef0123456789abcdef',
            '3x-ui' => 'https://xui.example:2096/x8Fk2Lq9Zp/hd83kfh2k9s0qpwo',
            'Hiddify' => 'https://hd.example/Ad7Pq2Lm9Xc4Rt8Vb1/a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d',
            'a signed token' => 'https://marz.example/customers/YW1pcl8xLDE3MzUzODA-MDAw_Xk29bQ',
            'characters no username has' => 'https://any.example/' . self::TOKEN . '/amir.reza',
            'longer than a username' => 'https://any.example/' . self::TOKEN . '/' . str_repeat('a', 81),
        ] as $case => $url) {
            self::assertNull($this->provider([])->findClientByLink(self::link($url)), $case);
            self::assertSame([], $this->panel->calls(), $case);
        }
        // A name of the shop's own that looks drawn, beside this panel's token.
        $name = 'alirezamohk7m2qx';
        self::assertSame($name, $this->provider([self::sub(name: $name), self::user(['username' => $name]), self::sub(name: $name)])->findClientByLink(self::link('https://any.example/sub/' . self::TOKEN . "/{$name}"))?->name);
    }

    public function testAFailureOfAClaimDoesNotSayTheNameTheLinkCarried(): void
    {
        $name = 'k7m2qxhd83kfh2k9';
        foreach ([self::refusal("Database is locked at {$name}", 500), new Response(502, ['Content-Type' => 'text/html'], "<p>No answer for {$name}</p>"), new Response(302, ['Location' => "/login?next={$name}"])] as $answer) {
            $provider = $this->provider([$answer]);
            $failure = self::failure(static fn() => $provider->findClientByLink(self::link('https://any.example/' . self::TOKEN . "/{$name}")));

            self::assertStringNotContainsString($name, $failure->getMessage());
            self::assertStringNotContainsString($name, implode(' ', ProviderErrorPresenter::explain($failure)));
        }
    }

    public function testServersThatAllSayNoShareLinkAreNotUnderstood(): void
    {
        $provider = $this->provider([self::json(['success' => true, 'singbox_inbounds' => [['tag' => 'reality-main', 'servers' => [['name' => 'Main', 'link' => 'vless://x']]]]])]);

        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->configsOf('amir_1')));
    }

    public function testTheConfigsAreTheSingBoxShareLinksAlone(): void
    {
        $config = 'vless://' . self::UUID . '@example.com:20001?type=tcp&security=reality#amir_1-Reality%20Main';
        $answer = ['success' => true,
            'download_links' => [['url' => 'https://eylan.test:5000/download/amir_1/main.ovpn']],
            'wireguard_config' => ['enabled' => true, 'servers' => [['full_config_text' => '[Interface]']]],
            'singbox_inbounds' => [['tag' => 'reality-main', 'servers' => [['name' => 'Main', 'share_link' => $config], ['name' => 'Node']]], ['tag' => 'ss-main', 'servers' => null]],
        ];

        self::assertSame([$config], $this->provider([self::json($answer)])->configsOf('amir_1'));
        self::assertSame(['GET ' . self::USER . '/all_ovpn_links'], $this->panel->calls());
        self::assertSame([], $this->provider([self::json(['singbox_inbounds' => []] + $answer)])->configsOf('amir_1'));
        foreach ([[self::gone(), NotFoundException::class], [self::json(['success' => true]), UnexpectedResponseException::class]] as [$response, $expected]) {
            $provider = $this->provider([$response]);
            self::assertInstanceOf($expected, self::failure(static fn() => $provider->configsOf('amir_1')));
        }
    }

    public function testItsInboundsAreTheProtocolsTheWireGuardsAndTheSingBoxInbounds(): void
    {
        $inbounds = $this->provider([self::stats()])->listInbounds();

        self::assertSame([
            ['openvpn', 'OpenVPN', 'openvpn', null], ['l2tp', 'L2TP', 'l2tp', null], ['cisco', 'Cisco', 'cisco', null],
            ['wg:1', 'WireGuard Default', 'wireguard', 51821], ['wg:2', 'Fast WG', 'wireguard', 6556],
            ['sb:4', 'Reality Main', 'vless', 20001], ['sb:5', 'ss-main', 'shadowsocks', 20002],
        ], array_map(static fn($inbound): array => [$inbound->key, $inbound->remark, $inbound->protocol, $inbound->port], $inbounds));
        self::assertSame(['wg2', 'reality-main'], [$inbounds[4]->tag, $inbounds[5]->tag]);
    }

    /** Left out, an inbound would be taken for gone from the panel, and a node would silently not be sold on. */
    public function testAnInboundOrANodeWithoutItsIdOrNameIsNotUnderstood(): void
    {
        foreach ([
            'a WireGuard without its id' => ['wg_instances' => [['instance_id' => 2, 'name' => 'wg2']]],
            'a WireGuard without its name' => ['wg_instances' => [['id' => 2]]],
            'a sing-box inbound without its tag' => ['singbox_inbounds' => [['id' => 4, 'type' => 'vless']]],
            'two by one id' => ['singbox_inbounds' => [['id' => 4, 'tag' => 'a'], ['id' => 4, 'tag' => 'b']]],
            'a node without its id' => ['nodes' => [['node_id' => 1]]],
            'nodes by name alone' => ['nodes' => ['eylan1']],
        ] as $case => $resources) {
            foreach ([
                static fn(ProviderInterface $p) => $p->listInbounds(),
                static fn(ProviderInterface $p) => $p->createClient(['openvpn'], new ClientSpec('amir_1')),
            ] as $call) {
                $provider = $this->provider([self::stats($resources)]);
                $failure = self::failure(static fn() => $call($provider), $case);
                self::assertInstanceOf(UnexpectedResponseException::class, $failure, $case);
                self::assertFalse($failure->mayHaveBeenDone());
            }
        }
    }

    public function testTheConnectionTestRefusesAListWithoutTheUsersThePanelCounts(): void
    {
        foreach ([['users' => []], ['main_admin_users' => [], 'sub_admins' => []]] as $body) {
            $provider = $this->provider([self::stats(), self::json(['success' => true] + $body)]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->testConnection()));
        }
        // They may be a reseller's, whose users this list leaves out.
        $this->provider([self::stats(), self::json(['success' => true, 'main_admin_users' => [], 'sub_admins' => [['id' => 1]]])])->testConnection();
        self::assertCount(2, $this->panel->calls());
    }

    public function testTheConnectionTestIsHeldToThisPanelAndItsRelease(): void
    {
        $list = self::json(['success' => true, 'users' => [['username' => 'stats'], ['username' => 'amir_1'], ['username' => 'sara_2']]]);
        $this->provider([self::stats(), $list, self::user(), self::sub()])->testConnection();
        self::assertSame(['GET /api/v1/users/stats', 'GET /api/v1/users/list_all', 'GET ' . self::USER, 'GET ' . self::USER . '/sub'], $this->panel->calls(), 'one user is read as a sale reads it');

        $empty = self::json(['success' => true, 'total_users' => 0, 'allowed_resources' => ['nodes' => [], 'wg_instances' => [], 'singbox_inbounds' => []]]);
        $this->provider([$empty])->testConnection();
        self::assertCount(1, $this->panel->calls(), 'no user to read');
        $this->provider([self::stats(), $list, self::gone()])->testConnection(); // deleted meanwhile

        // A release that no longer says a user's limits, term or link: refused here, not after a sale.
        foreach (['data_limit', 'expiry_date_actual_iso', 'activation_type', 'is_active'] as $field) {
            $provider = $this->provider([self::stats(), $list, self::json(array_diff_key(['success' => true] + self::row(), [$field => 1]))]);
            $changed = self::failure(static fn() => $provider->testConnection(), $field);
            self::assertInstanceOf(UnexpectedResponseException::class, $changed, $field);
            self::assertStringContainsString('به‌روز', $changed->hint);
        }
        foreach ([[self::json(['success' => true])], [$list, self::user(), self::json(['success' => true])]] as $answers) {
            $provider = $this->provider([self::stats(), ...$answers]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->testConnection()));
        }

        // Before the route, "stats" was read as a user's name.
        foreach (['no route' => self::gone(), 'no resources' => self::json(['success' => true, 'total_users' => 3])] as $case => $answer) {
            $provider = $this->provider([$answer]);
            $old = self::failure(static fn() => $provider->testConnection(), $case);
            self::assertInstanceOf(EylandooApiException::class, $old, $case);
            self::assertTrue($old->unavailable(), $case);
            self::assertStringContainsString('به‌روز', $old->hint);
        }
        foreach ([['success' => true], ['success' => true, 'total_users' => 3, 'allowed_resources' => ['nodes' => []]]] as $body) {
            $provider = $this->provider([self::json($body)]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->testConnection()));
        }
    }

    public function testItServesLinksAndHasNoVitals(): void
    {
        $provider = $this->provider([]);

        self::assertTrue($provider->servesSubscriptions());
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->status()));
        self::assertSame([], $this->panel->calls());
    }

    /** Every write against every way a call fails: whether it may have been done, and never sent twice. */
    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $user = self::user(...);
        $writes = [
            'create' => [[self::stats(...)], static fn(ProviderInterface $p) => $p->createClient(['openvpn'], new ClientSpec('amir_1'))],
            'update' => [[$user], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'rotate' => [[$user, self::sub(...)], static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')],
            'switch' => [[$user], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'delete' => [[$user], static fn(ProviderInterface $p) => $p->deleteClient('amir_1')],
            'reset' => [[$user], static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ];
        foreach ($writes as $write => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $provider = $this->provider([...array_map(static fn(\Closure $answer): Response => $answer(), $before), $failure]);
                self::assertSame($mayHave, self::failure(static fn() => $call($provider), "{$write}: {$case}")->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertCount(count($before) + 1, $this->panel->calls(), "{$write}: {$case}: sent once");

                // The read before it: nothing was sent.
                $provider = $this->provider([$failure]);
                self::assertFalse(self::failure(static fn() => $call($provider), "{$write}: {$case}")->mayHaveBeenDone(), "{$write}, its read: {$case}");
                self::assertCount(1, $this->panel->calls());
            }
        }
        // The read after a write the panel took: it is there, however the read failed.
        foreach (['create' => [self::stats(...), self::made(...)], 'update' => [$user, self::done(...)], 'switch' => [$user, self::done(...)], 'reset' => [$user, self::done(...)]] as $write => $answers) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider([...array_map(static fn(\Closure $answer): Response => $answer(), $answers), $failure]);
                self::assertTrue(self::failure(static fn() => $writes[$write][1]($provider))->mayHaveBeenDone(), "{$write}, its read after: {$case}");
            }
        }
        foreach (['no name' => ['success' => true], 'two' => ['success' => true, 'created_users' => ['a', 'b']]] as $case => $body) {
            $provider = $this->provider([self::stats(), self::json($body)]);
            self::assertTrue(self::failure(static fn() => $provider->createClient(['openvpn'], new ClientSpec('amir_1')), $case)->mayHaveBeenDone(), $case);
        }
    }

    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        $reads = [
            'a user' => static fn(ProviderInterface $p) => $p->findClient('amir_1'),
            'every user' => static fn(ProviderInterface $p) => $p->listClients(),
            'a link\'s' => static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://sub.eylan.test/sub/' . self::TOKEN . '/amir_1')),
            'a config\'s' => static fn(ProviderInterface $p) => $p->findClientByLink(self::link('trojan://Tr0jan-Pass-1@example.com:443')),
            'the inbounds' => static fn(ProviderInterface $p) => $p->listInbounds(),
            'the configs' => static fn(ProviderInterface $p) => $p->configsOf('amir_1'),
        ];
        foreach ($reads as $read => $call) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider([$failure]);
                $thrown = self::failure(static fn() => $call($provider), "{$read}: {$case}");
                self::assertNotInstanceOf(NotFoundException::class, $thrown, "{$read}: {$case}");
                self::assertInstanceOf(ProviderException::class, $thrown);
            }
        }
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("no link in {$text}");
    }
}
