<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\VpnUi;

use App\Core\Scheduling\Budget;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\VpnUi\VpnUiClient;
use App\Modules\Providers\Drivers\VpnUi\VpnUiProvider;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\TestCase;

/**
 * Switching off and on, and deleting, against a panel that keeps what it is told (VpnUiPanel): after each, whom Xray's
 * process still lets in is what counts, not what the panel's pages say.
 */
final class VpnUiSwitchesTest extends TestCase
{
    use CatchesPanelFailures;

    private const NAME = VpnUiAnswers::NAME;
    private const LIST = 'GET /panel/api/clients/list';
    private const BULK = 'POST /panel/api/inbounds/bulkUpdateClients';
    private const RESTART = 'POST /panel/api/server/restartXrayService';

    private VpnUiPanel $panel;

    protected function tearDown(): void
    {
        Budget::setTestNow(null);

        parent::tearDown();
    }

    public function testSwitchedOffOnThreeXrayInboundsItsConfigsOpenNowhereAndOnAgainOpenEverywhere(): void
    {
        $provider = $this->sold(new VpnUiPanel(VpnUiPanel::SHADOWSOCKS_FIRST), ['1', '2', '3']);
        foreach (['made since Xray started' => false, 'in the config it started with' => true] as $case => $started) {
            if ($started) {
                $this->panel->startXray();
            }
            $configs = $this->panel->configs(self::NAME);
            self::assertSame([1, 2, 3], $this->panel->opens($configs), $case);
            $this->panel->reset();

            $provider->setClientEnabled(self::NAME, false);
            self::assertSame([self::LIST, 'GET /panel/api/inbounds/get/1', self::BULK, self::RESTART], $this->panel->calls, $case);
            self::assertSame([[], $configs], [$this->panel->opens($configs), $this->panel->configs(self::NAME)], "{$case}: off, its credentials its own, the Shadowsocks key too");

            $restarts = $this->panel->restarts;
            $provider->setClientEnabled(self::NAME, true);
            self::assertSame([[1, 2, 3], $restarts], [$this->panel->opens($configs), $this->panel->restarts], "{$case}: on again");
        }
    }

    /**
     * The panel refuses a restart before it stops Xray, or once it could not start it again: its customer is connected
     * still, or everyone is out until Xray is started. The account is on again whichever it was, the switch said as one not
     * made, and made when asked again.
     */
    public function testASwitchOffWhoseRestartFailedLeavesTheAccountOnAsItsCustomerIs(): void
    {
        foreach (['made since Xray started' => [false, false], 'in the config it started with' => [true, false], 'made since, Xray left down' => [false, true], 'in the config, Xray left down' => [true, true]] as $case => [$started, $down]) {
            foreach ([static fn(ProviderInterface $p) => $p->setClientEnabled(self::NAME, false), static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec(self::NAME, 5, ipLimit: 3, enabled: false))] as $how => $off) {
                $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
                if ($started) {
                    $this->panel->startXray();
                }
                $configs = $this->panel->configs(self::NAME);
                $entries = $this->panel->entries;
                if ($down) {
                    $this->panel->failsToStart = 1;
                } else {
                    $this->panel->refuse('restartXrayService', 'xray did not start');
                }

                self::assertFalse(self::failure(static fn() => $off($provider))->mayHaveBeenDone());
                self::assertSame([1, 2], $this->panel->opens($configs), "{$case}, {$how}");
                self::assertTrue($provider->findClient(self::NAME)?->enabled, "{$case}, {$how}: read as it is");
                self::assertEquals($entries[2], $this->panel->entries[2], "{$case}, {$how}: its limits too, and no device limit where it had none");

                $off($provider);
                self::assertSame([], $this->panel->opens($configs), "{$case}, {$how}");
                $provider->setClientEnabled(self::NAME, true);
                self::assertSame([1, 2], $this->panel->opens($configs), 'the customer\'s own configs, as before');
            }
        }
    }

    public function testAnInboundAnAdminSwitchedOffIsNotPutBackOn(): void
    {
        foreach ([1 => [2], 2 => [1]] as $inbound => $works) {
            $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
            $this->panel->startXray();
            $this->panel->switchOffOn($inbound, self::NAME);
            $this->panel->refuse('restartXrayService', 'xray did not start');

            self::failure(static fn() => $provider->setClientEnabled(self::NAME, false));
            self::assertSame([$works, false], [$this->panel->worksOn(self::NAME), $this->panel->entries[$inbound][self::NAME]['enable']]);
            self::assertTrue($provider->findClient(self::NAME)?->enabled);
        }
    }

    /** Neither the restart nor the write that puts it back: off on the panel, where nobody would ask again, so it is tried once more. */
    public function testASwitchOffThatCouldNotBePutBackIsRestartedOnceMore(): void
    {
        $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
        $configs = $this->panel->configs(self::NAME);
        $this->panel->refuse('restartXrayService', 'xray did not start');
        $this->panel->refuse('updateClient/', 'database is locked');
        $provider->setClientEnabled(self::NAME, false);
        self::assertSame([[], false], [$this->panel->opens($configs), $provider->findClient(self::NAME)?->enabled], 'made after all');

        $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
        $configs = $this->panel->configs(self::NAME);
        $this->panel->refuse('restartXrayService', 'xray did not start');
        $this->panel->refuse('restartXrayService', 'nor now');
        $this->panel->refuse('updateClient/', 'database is locked');
        self::assertStringContainsString('xray did not start', self::failure(static fn() => $provider->setClientEnabled(self::NAME, false))->getMessage());
        self::assertSame([[1, 2], false], [$this->panel->opens($configs), $provider->findClient(self::NAME)?->enabled]);

        $provider->setClientEnabled(self::NAME, false);
        self::assertSame([], $this->panel->opens($configs), 'asked again');
    }

    /** A gift, a new owner's name: what is written of a service that is off cuts no customer of the server, and fails for no restart. */
    public function testAnUpdateThatLeavesAnAccountOffRestartsNothing(): void
    {
        $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
        $provider->setClientEnabled(self::NAME, false);
        $this->panel->reset();

        $client = $provider->updateClient(new ClientSpec(self::NAME, 40, enabled: false));
        self::assertSame([40, false], [$client->totalBytes, $client->enabled]);
        self::assertNotContains(self::RESTART, $this->panel->calls);
    }

    /** The panel did it and its answer never came: the account is found off, and the restart is still to come. */
    public function testASwitchOffWhoseFirstAnswerWasLostIsFinished(): void
    {
        foreach (['bulkUpdateClients' => static fn(ProviderInterface $p) => $p->setClientEnabled(self::NAME, false), 'updateClient/' => static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec(self::NAME, 5, enabled: false))] as $write => $off) {
            foreach (['made since Xray started' => false, 'in the config it started with' => true] as $case => $started) {
                $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
                if ($started) {
                    $this->panel->startXray();
                }
                $configs = $this->panel->configs(self::NAME);
                $this->panel->reset();
                $this->panel->loseTheAnswerTo($write);

                $off($provider);
                self::assertContains(self::RESTART, $this->panel->calls, "{$write}: {$case}");
                self::assertSame([[], false], [$this->panel->opens($configs), $provider->findClient(self::NAME)?->enabled], "{$write}: {$case}");
            }
        }
    }

    /** The bulk route passes over entries that say off already, and the account stays on: a write of one switches it off. */
    public function testAnAccountWhoseEveryInboundAnAdminSwitchedOffIsSwitchedOffOnce(): void
    {
        $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
        $configs = $this->panel->configs(self::NAME);
        $this->panel->switchOffOn(1, self::NAME);
        $this->panel->switchOffOn(2, self::NAME);
        self::assertTrue($provider->findClient(self::NAME)?->enabled, 'the panel lists the account as on');
        $this->panel->reset();

        $provider->setClientEnabled(self::NAME, false);
        self::assertSame([self::LIST, 'GET /panel/api/inbounds/get/1', 'GET /panel/api/inbounds/get/2', 'POST /panel/api/inbounds/updateClient/' . $configs[1][0], self::RESTART], $this->panel->calls);
        self::assertSame([[], false], [$this->panel->opens($configs), $provider->findClient(self::NAME)?->enabled]);
    }

    /**
     * The shop holds a service for eight of the panel's timeouts. A new link stops after seven, there in part. What is left
     * of a switch-on or a sale by then is telling Xray, which one restart does for every inbound.
     */
    public function testAChangeOnAPanelThatAnswersSlowlyStopsWithinTheShopsHold(): void
    {
        $provider = $this->sold(new VpnUiPanel(VpnUiPanel::SHADOWSOCKS_FIRST), ['1', '2', '3']);
        $this->slow(1.3);
        $failure = self::failure(static fn() => $provider->rotateClientCredentials(self::NAME));
        self::assertSame([true, true, 6], [$failure->mayHaveBeenDone(), $failure->maybeInPart(), count($this->panel->calls)]);
        self::assertStringContainsString('too slowly', $failure->getMessage());

        foreach (['switched on' => null, 'refused' => 'refused', 'its answer lost' => 'lost'] as $case => $restart) {
            $provider = $this->sold(new VpnUiPanel(VpnUiPanel::SHADOWSOCKS_FIRST), ['1', '2', '3']);
            $configs = $this->panel->configs(self::NAME);
            $provider->setClientEnabled(self::NAME, false);
            $this->slow(1.3);
            $on = static fn() => $provider->setClientEnabled(self::NAME, true);
            if ($restart === null) {
                $on();
                self::assertSame([1, 2, 3], $this->panel->opens($configs), $case);
            } else {
                $restart === 'lost' ? $this->panel->loseTheAnswerTo('restartXray') : $this->panel->refuse('restartXray', 'xray did not start');
                self::assertTrue(self::failure($on)->mayHaveBeenDone(), $case);
            }
            self::assertSame([7, self::RESTART], [count($this->panel->calls), $this->panel->calls[6]], $case);
        }

        $provider = $this->connected(new VpnUiPanel(VpnUiPanel::SHADOWSOCKS_FIRST));
        $this->slow(1.5);
        $provider->createClient(['1', '2', '3'], new ClientSpec(self::NAME, 1 << 30));
        self::assertSame(self::RESTART, $this->panel->calls[5]);
        self::assertSame([1, 2, 3], $this->panel->opens($this->panel->configs(self::NAME)), 'made on all, in Xray too');

        $provider = $this->connected(new VpnUiPanel(VpnUiPanel::SHADOWSOCKS_FIRST));
        $this->slow(1.5);
        $this->panel->refuse('restartXray', 'xray did not start');
        self::assertTrue(self::failure(static fn() => $provider->createClient(['1', '2', '3'], new ClientSpec(self::NAME, 1 << 30)))->mayHaveBeenDone(), 'made, and Xray not told');

        // Slower still, what could not be left in order is not begun: a sale, a switch-off, a delete.
        $provider = $this->connected(new VpnUiPanel(VpnUiPanel::SHADOWSOCKS_FIRST));
        $this->slow(2.6);
        self::assertFalse(self::failure(static fn() => $provider->createClient(['1', '2', '3'], new ClientSpec(self::NAME)))->mayHaveBeenDone());
        self::assertSame([], $this->panel->accounts);
        foreach ([static fn(ProviderInterface $p) => $p->setClientEnabled(self::NAME, false), static fn(ProviderInterface $p) => $p->deleteClient(self::NAME)] as $change) {
            $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
            $account = $this->panel->accounts;
            $this->slow(2.6);
            self::assertFalse(self::failure(static fn() => $change($provider))->mayHaveBeenDone());
            self::assertSame($account, $this->panel->accounts);
        }
    }

    /** Its write was on an inbound an admin had switched off, which switches nothing on: a restart would cut everyone for nothing. */
    public function testASwitchOnStoppedBeforeAnyEntrySaysOnRestartsNothing(): void
    {
        $provider = $this->sold(new VpnUiPanel(VpnUiPanel::SHADOWSOCKS_FIRST), ['1', '2', '3']);
        $this->panel->switchOffOn(1, self::NAME);
        $provider->setClientEnabled(self::NAME, false);
        $this->slow(1.5);

        $failure = self::failure(static fn() => $provider->setClientEnabled(self::NAME, true));
        self::assertStringContainsString('too slowly', $failure->getMessage());
        self::assertSame([true, false], [$failure->mayHaveBeenDone(), $failure->maybeInPart()]);
        self::assertNotContains(self::RESTART, $this->panel->calls);
        self::assertCount(5, $this->panel->calls, 'the write was the last');
    }

    /** Once an entry says on, the account is on wherever it is to be: one restart tells Xray of all. */
    public function testASwitchOnStoppedAfterAnEntrySaidOnRestartsXrayOnce(): void
    {
        $provider = $this->sold(new VpnUiPanel(VpnUiPanel::SHADOWSOCKS_FIRST), ['1', '2', '3']);
        $configs = $this->panel->configs(self::NAME);
        $provider->setClientEnabled(self::NAME, false);
        $this->slow(1.3);

        $provider->setClientEnabled(self::NAME, true);
        self::assertCount(1, array_keys($this->panel->calls, self::RESTART, true));
        self::assertSame([1, 2, 3], $this->panel->opens($configs));
    }

    /** The first takes the account's counters and limits with it: a delete that has begun is made on every inbound, and an undo is made whole. */
    public function testADeleteAndAnUndoAreNeverStoppedHalfWay(): void
    {
        $provider = $this->sold(new VpnUiPanel(VpnUiPanel::SHADOWSOCKS_FIRST), ['1', '2', '3']);
        $configs = $this->panel->configs(self::NAME);
        $this->slow(1.5);
        $provider->deleteClient(self::NAME);
        self::assertSame([[], []], [$this->panel->accounts, $this->panel->opens($configs)]);
        self::assertGreaterThan(1_000.0 + 8 * PanelConnection::DEFAULT_TIMEOUT, Budget::now());

        // A sale one of its inbounds refused, late: taken back from each.
        $provider = $this->connected(new VpnUiPanel(VpnUiPanel::SHADOWSOCKS_FIRST));
        $this->slow(1.5);
        $this->panel->refuse('updateClient/', 'database is locked');
        self::assertFalse(self::failure(static fn() => $provider->createClient(['1', '2', '3'], new ClientSpec(self::NAME, 1 << 30)))->mayHaveBeenDone());
        self::assertSame([], $this->panel->accounts);

        // A switch-off whose restart was refused, late: put back.
        $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
        $configs = $this->panel->configs(self::NAME);
        $this->panel->startXray();
        $this->slow(2.0);
        $this->panel->refuse('restartXray', 'xray did not start');
        self::assertFalse(self::failure(static fn() => $provider->setClientEnabled(self::NAME, false))->mayHaveBeenDone());
        self::assertSame([[1, 2], true], [$this->panel->opens($configs), $this->panel->accounts[self::NAME]['on']]);
    }

    /** From now on each answer takes `$timeouts` of the panel's timeouts. */
    private function slow(float $timeouts): void
    {
        $this->panel->reset();
        $this->panel->takes = PanelConnection::DEFAULT_TIMEOUT * $timeouts;
        Budget::setTestNow(1_000.0);
    }

    public function testDeletedWhileOffItsConfigsOpenNowhere(): void
    {
        foreach (['by the shop' => null, 'by an admin on the first\'s page' => 1, 'by one on the second\'s' => 2] as $case => $page) {
            $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
            $configs = $this->panel->configs(self::NAME);
            $page === null ? $provider->setClientEnabled(self::NAME, false) : $this->panel->switchOff(self::NAME, $page);

            $provider->deleteClient(self::NAME);
            self::assertSame([[], []], [$this->panel->accounts, $this->panel->opens($configs)], $case);
        }
    }

    /** An admin's switch on one inbound, on it or on the whole account besides: no delete puts the customer back there. */
    public function testDeletedWithAnInboundAnAdminSwitchedOffItsConfigsOpenNowhere(): void
    {
        foreach ([1, 2] as $inbound) {
            foreach (['on elsewhere' => false, 'off everywhere' => true] as $case => $off) {
                foreach (['in Xray\'s config' => true, 'made since' => false] as $since => $started) {
                    $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
                    $configs = $this->panel->configs(self::NAME);
                    if ($started) {
                        $this->panel->startXray();
                    }
                    $this->panel->switchOffOn($inbound, self::NAME);
                    if ($off) {
                        $provider->setClientEnabled(self::NAME, false);
                    }

                    $provider->deleteClient(self::NAME);
                    self::assertSame([[], []], [$this->panel->accounts, $this->panel->opens($configs)], "{$inbound}: {$case}, {$since}");
                }
            }
        }
    }

    public function testADeleteThatFailedLeavesAnAccountNoMoreOnThanItWas(): void
    {
        foreach (['every inbound' => ['/1/del', '/2/del'], 'the first' => ['/1/del'], 'the last' => ['/2/del']] as $case => $refused) {
            $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
            $configs = $this->panel->configs(self::NAME);
            $provider->setClientEnabled(self::NAME, false);
            foreach ($refused as $part) {
                $this->panel->refuse($part, 'database is locked');
            }

            self::failure(static fn() => $provider->deleteClient(self::NAME));
            self::assertSame([], $this->panel->opens($configs), $case);
            self::assertFalse($this->panel->accounts[self::NAME]['enable'], $case);

            $provider->deleteClient(self::NAME);
            self::assertSame([[], []], [$this->panel->accounts, $this->panel->opens($configs)], "{$case}: asked again");
        }
    }

    /** Without the restart the client could run on with no account: nothing is deleted then, and asked again it goes. */
    public function testADeleteWhoseRestartFailedLeavesTheAccountAsItWas(): void
    {
        $provider = $this->sold(new VpnUiPanel(), ['1', '2']);
        $configs = $this->panel->configs(self::NAME);
        $this->panel->switchOff(self::NAME, 1);
        $account = $this->panel->accounts[self::NAME];
        $this->panel->refuse('restartXrayService', 'xray did not start');

        self::assertFalse(self::failure(static fn() => $provider->deleteClient(self::NAME))->mayHaveBeenDone());
        self::assertSame([$account, $configs], [$this->panel->accounts[self::NAME], $this->panel->configs(self::NAME)]);

        $provider->deleteClient(self::NAME);
        self::assertSame([[], []], [$this->panel->accounts, $this->panel->opens($configs)]);
    }

    /** @param list<string> $inbounds */
    private function sold(VpnUiPanel $panel, array $inbounds): ProviderInterface
    {
        $provider = $this->connected($panel);
        $provider->createClient($inbounds, new ClientSpec(self::NAME, 1 << 30));

        return $provider;
    }

    /** Signed in to the panel. */
    private function connected(VpnUiPanel $panel): ProviderInterface
    {
        $this->panel = $panel;
        $connection = new PanelConnection('https://vu.test:2083/aX9k2m');
        $http = new PanelHttp(new Client(['handler' => HandlerStack::create($panel)]), new NullLogger());
        $provider = new VpnUiProvider(new VpnUiClient($http, $connection, new PanelCredentials(AuthMode::Password, username: 'admin', password: 'S3cret pass')), $connection);
        $provider->listInbounds();

        return $provider;
    }
}
