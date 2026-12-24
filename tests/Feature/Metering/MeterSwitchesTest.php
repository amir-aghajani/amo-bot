<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Core\Scheduling\Budget;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * The meter's switches on several panels, one of them in trouble: every service is decided whatever its panel does, a
 * panel that refuses its switches, does nothing for them or takes the run's whole time keeps no other panel's services
 * on, it is asked again soon but not every client every minute, and the log says so once a run; a switch taken without
 * an answer is told of once it is seen, whoever sees it.
 */
final class MeterSwitchesTest extends DatabaseTestCase
{
    use MeteredServices;

    private Server $bad;
    private Server $good;
    private Plan $plan;

    /** @var list<array{int, string}> The switches asked of the panels: the server's id, and the client's or the call's name */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->logs();
        $this->bad = $this->sellingServer('Bad');
        $this->good = $this->sellingServer('Good');
        $this->plan = $this->usagePlan($this->bad);
        $this->planEntry($this->plan, $this->good);
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0]);
    }

    protected function tearDown(): void
    {
        $this->service(Budget::class)->turn(null);

        parent::tearDown();
    }

    public function testAPanelThatRefusesItsSwitchesKeepsNoOtherPanelsServicesOn(): void
    {
        $theirs = array_map(fn(int $i): Subscription => $this->sold($this->bad, "bad_{$i}"), range(1, 10));
        $others = array_map(fn(int $i): Subscription => $this->sold($this->good, "good_{$i}"), range(1, 5));
        FakeProvider::$refusing = [$this->bad->id => ['setClientEnabled']];
        $this->recordSwitches();

        $this->minute();

        foreach ([...$theirs, ...$others] as $service) {
            self::assertSame('12:00', $service->refresh()->meter_off_at?->format('H:i'), 'decided, whatever its panel does');
        }
        foreach ($others as $service) {
            self::assertFalse($this->client($service)->enabled, 'switched in the same run');
        }
        self::assertSame(3, $this->askedOf($this->bad), 'left for the next run once it failed three in a row');
        self::assertLessThanOrEqual(1, count(array_filter(array_slice($this->calls, 0, 6), fn(array $call): bool => $call[0] === $this->bad->id)), 'one failure, and it goes after the others');
        self::assertSame(1, $this->warnings(), 'one line for the panel, not one a client');

        // It takes them again: every one not waited with is switched at once, the others within a few minutes.
        FakeProvider::$refusing = [];
        $this->minute();
        self::assertGreaterThanOrEqual(7, $this->off($theirs));
        $this->minute();
        self::assertSame(10, $this->off($theirs));
        self::assertSame(1, $this->warnings());
        self::assertSame(15, $this->notices(NoticeType::UsageOff), 'each told as its panel took it, once');
    }

    public function testAPanelThatTakesTheRunsWholeTimeGoesLastInTheNext(): void
    {
        $theirs = array_map(fn(int $i): Subscription => $this->sold($this->bad, "bad_{$i}"), range(1, 5));
        $others = array_map(fn(int $i): Subscription => $this->sold($this->good, "good_{$i}"), range(1, 4));
        FakeProvider::$refusing = [$this->bad->id => ['setClientEnabled']];
        // Read faster — the task measures it in real time, so by more than a machine's own delay —, it is asked first; each
        // of its refusals comes when the run's time is over.
        $this->recordSwitches(function (int $server, string $call): void {
            if ($server === $this->good->id && $call === 'listClients') {
                usleep(300_000);
            }
            if ($server === $this->bad->id && $call === 'setClientEnabled') {
                $this->service(Budget::class)->turn(0.0);
            }
        });

        $this->minute();
        self::assertSame([[$this->bad->id, 'setClientEnabled']], $this->calls);
        self::assertSame(9, Subscription::query()->whereNotNull('meter_off_at')->count(), 'every one decided before any panel was asked');
        $this->minute();

        self::assertSame(4, $this->off($others), 'the panel that failed one before goes last');
        self::assertSame(0, $this->off($theirs));
    }

    public function testWhatIsNewlyDecidedGoesBeforeWhatWasAskedBefore(): void
    {
        $before = array_map(fn(int $i): Subscription => $this->sold($this->bad, "bad_{$i}"), range(1, 2));
        FakeProvider::$refusing = [$this->bad->id => ['setClientEnabled']];
        $this->minute();

        FakeProvider::$refusing = [];
        $new = $this->sold($this->bad, 'bad_9');
        $order = [];
        $this->recordSwitches(function () use ($before, $new, &$order): void {
            $order[] = array_map(fn(Subscription $service): bool => $this->client($service)->enabled, [...$before, $new]);
        });
        $this->minute();

        self::assertSame([false, false, false], array_map(fn(Subscription $service): bool => $this->client($service)->enabled, [...$before, $new]));
        self::assertContains([true, true, false], $order, 'the new one first');
    }

    public function testATopUpPaidWhileAnotherPanelIsWaitedForKeepsTheServiceOn(): void
    {
        $first = $this->sold($this->bad, 'bad_1');
        $second = $this->sold($this->bad, 'bad_2');
        // Every service is decided by now; the first one's switch takes a while, and the second one's customer pays.
        $this->recordSwitches(function (int $server, string $call) use ($second): void {
            if ($call === 'setClientEnabled' && count($this->calls) === 1) {
                $this->wallet($second->user, '50000');
            }
        });

        $this->minute();

        self::assertSame([false, true], [$this->client($first)->enabled, $this->client($second)->enabled]);
        self::assertSame([null, false], [$second->refresh()->meter_off_at, $second->meter_panel_off]);
        self::assertSame([1, 1, 0], [count($this->calls), $this->notices(NoticeType::UsageOff), $this->notices(NoticeType::UsageOn)], 'told nothing: it never went off');
    }

    public function testAWalletEmptiedByTheLastChargeIsToldThoughTheRunsTimeIsOver(): void
    {
        $bot = $this->agentBot(traffic: 1);
        [$sara, $service] = CurrentBot::run($bot, function () use ($bot): array {
            $plan = $this->usagePlan($this->bad, ['bot_id' => $bot->id]);
            $sara = $this->wallet($this->customer(['telegram_id' => 700_900, 'username' => 'sara']), '3000');
            $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0]);

            return [$sara, $this->meteredService($sara, $plan, $this->bad, 'sara_1')];
        });
        // The agent's traffic is over; what she used up to the switch-off for it is more than her wallet has.
        $this->service(TrafficPool::class)->meter($bot, 2 * Traffic::GIGABYTE, 'sara_0');
        $this->recordSwitches(function (int $server, string $call) use ($service): void {
            if ($call === 'setClientEnabled' && count($this->calls) === 1) {
                $this->clientUsed($service, Traffic::GIGABYTE);
                $this->service(Budget::class)->turn(0.0);
            }
        });

        $this->minute();
        $this->minute();

        self::assertSame(Meter::WALLET, $service->refresh()->meter_off_reason);
        $told = Notification::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('user_id', $sara->id)->where('type', NoticeType::UsageOff->value)->orderBy('id')->pluck('text')->all();
        self::assertCount(2, $told, 'first that nothing need be paid, then that the wallet is empty');
        self::assertStringContainsString('لازم نیست کیف پول را شارژ کنید', $told[0]);
        self::assertStringNotContainsString('لازم نیست کیف پول را شارژ کنید', $told[1]);
        self::assertCount(1, $this->calls, 'its client is off already: no panel is asked again');
    }

    /** Asked for after the others, a client that came back would work on unmetered while they take each run's whole time. */
    public function testAClientThatCameBackIsAskedForBeforeTheOthers(): void
    {
        FakeProvider::$lists = false;
        $services = array_map(fn(int $i): Subscription => $this->sold($this->bad, "bad_{$i}"), range(1, 6));
        foreach ($services as $service) {
            $this->wallet($service->user, '100000');
        }
        $client = $this->client($services[0]);
        unset(FakeProvider::$clients[$this->bad->id]['bad_1']);
        $this->minute();
        self::assertSame(SubscriptionStatus::Deleted, $services[0]->refresh()->status);

        FakeProvider::put($this->bad, $client);
        $asked = [];
        FakeProvider::$onCall = static function (int $server, string $call, ?string $client = null) use (&$asked): void {
            if ($call === 'findClient') {
                $asked[] = $client;
            }
        };
        $this->minute();

        self::assertSame(['bad_1', 'bad_2', 'bad_3', 'bad_4', 'bad_5', 'bad_6'], $asked);
        self::assertSame(SubscriptionStatus::Active, $services[0]->refresh()->status);
    }

    public function testATopUpIsFollowedAtOnceWhateverItsPanelDidBefore(): void
    {
        $service = $this->sold($this->bad, 'bad_1');
        $this->wallet($service->user, '100000');
        // Its panel switches it off again time after time: left alone for longer and longer.
        for ($run = 0; $run < 20; $run++) {
            FakeProvider::mirror($service->refresh(), enabled: false);
            $this->minute();
        }
        self::assertFalse($this->client($service)->enabled);

        $this->wallet($service->user, '0');
        $this->minute();
        $this->wallet($service->user, '100000');
        $this->minute();

        self::assertTrue($this->client($service)->enabled);
    }

    public function testAWalletEmptiedAgainIsFollowedAtOnceThoughItsPanelRefusedBefore(): void
    {
        $service = $this->sold($this->bad, 'bad_1');
        FakeProvider::$refusing = [$this->bad->id => ['setClientEnabled']];
        for ($run = 0; $run < 4; $run++) {
            $this->minute();
        }
        FakeProvider::$refusing = [];
        $this->wallet($service->user, '100000');
        $this->minute();
        self::assertTrue($this->client($service)->enabled);

        $this->wallet($service->user, '0');
        $this->minute();

        self::assertFalse($this->client($service)->enabled);
    }

    public function testOneSwitchedOnByHandWhileItsPanelWasLeftAloneIsToldOnceItIsRead(): void
    {
        $service = $this->sold($this->bad, 'bad_1');
        $this->minute();
        FakeProvider::$down = [$this->bad->id];
        $this->minute();
        $this->wallet($service->user, '100000');
        $this->minute();
        self::assertSame([null, true], [$service->refresh()->meter_off_at, $service->meter_panel_off], 'paid for, its panel out of reach');

        FakeProvider::$down = [];
        FakeProvider::mirror($service);
        Carbon::setTestNow(Carbon::now()->addMinutes(12));
        $this->minute();
        $this->minute();

        self::assertSame(1, $this->notices(NoticeType::UsageOn));
    }

    public function testAPanelWhoseReadTookLongIsAskedItsSwitchesLast(): void
    {
        array_map(fn(int $i): Subscription => $this->sold($this->bad, "bad_{$i}"), range(1, 5));
        array_map(fn(int $i): Subscription => $this->sold($this->good, "good_{$i}"), range(1, 5));
        // Real time, as the task measures it: more than a machine's own delay in reading the other.
        $this->recordSwitches(function (int $server, string $call): void {
            if ($server === $this->bad->id && $call === 'listClients') {
                usleep(300_000);
            }
        });

        $this->minute();

        self::assertSame([$this->good->id, $this->good->id, $this->good->id, $this->good->id, $this->good->id], array_column(array_slice($this->calls, 0, 5), 0));
        self::assertCount(10, $this->calls);
    }

    public function testASwitchOffThatDoesNotHoldIsAskedAgainAfterAFewMinutesAtMost(): void
    {
        $service = $this->sold($this->bad, 'bad_1');
        // The panel says yes, and its client works on.
        $this->recordSwitches(function (int $server, string $call) use ($service): void {
            if ($call === 'findClient') {
                $client = $this->client($service);
                FakeProvider::put($this->bad, new ClientInfo(name: $client->name, enabled: true, downloadBytes: $client->downloadBytes, subscriptionUrl: $client->subscriptionUrl));
            }
        });
        $asked = [];
        for ($minute = 0; $minute < 20; $minute++) {
            $before = count($this->calls);
            $this->minute();
            if (count($this->calls) > $before) {
                $asked[] = $minute;
            }
        }

        self::assertSame([0, 1, 3, 6, 9, 12, 15, 18], $asked);
        self::assertSame(8, $this->warnings(), 'said each time it is asked');
        self::assertSame(0, $this->notices(NoticeType::UsageOff), 'its customer is told once it is off');

        // Switched on again by hand once it took one: off again at once, whatever came before.
        FakeProvider::$onCall = null;
        Carbon::setTestNow(Carbon::now()->addMinutes(3));
        $this->minute();
        self::assertFalse($this->client($service)->enabled);
        FakeProvider::mirror($service->refresh());
        $this->minute();
        self::assertFalse($this->client($service)->enabled);
        self::assertSame(1, $this->notices(NoticeType::UsageOff));
    }

    public function testASwitchOnThePanelTookWithoutAnAnswerIsToldOnceItIsSeen(): void
    {
        [$byTheMeter, $byAnother] = [$this->sold($this->bad, 'bad_1'), $this->sold($this->good, 'good_1')];
        $this->minute();
        self::assertSame([2, 0], [$this->notices(NoticeType::UsageOff), $this->notices(NoticeType::UsageOn)]);

        $this->wallet($byTheMeter->user, '100000');
        $this->wallet($byAnother->user, '100000');
        FakeProvider::$unanswered = [$this->bad->id => ['updateClient'], $this->good->id => ['updateClient']];
        $this->minute();
        FakeProvider::$unanswered = [];
        self::assertTrue($this->client($byTheMeter)->enabled && $this->client($byAnother)->enabled);
        self::assertSame(0, $this->notices(NoticeType::UsageOn), 'their panels never said so');

        // One is read by the meter, the other by its own page first.
        Carbon::setTestNow(Carbon::now()->addMinutes(12));
        $this->service(ProvisioningService::class)->inspect($byAnother->refresh());
        self::assertFalse($byAnother->refresh()->meter_panel_off);
        $this->minute();
        $this->minute();

        self::assertSame(2, $this->notices(NoticeType::UsageOn), 'each told once');
        self::assertFalse($byTheMeter->refresh()->meter_panel_off);
    }

    public function testATopUpBeforeAPanelTookTheSwitchOffIsNoNews(): void
    {
        $service = $this->sold($this->bad, 'bad_1');
        FakeProvider::$down = [$this->bad->id];
        $this->minute();
        self::assertNotNull($service->refresh()->meter_off_at);

        $this->wallet($service->user, '100000');
        $this->minute();

        self::assertNull($service->refresh()->meter_off_at);
        self::assertSame([0, 0], [$this->notices(NoticeType::UsageOff), $this->notices(NoticeType::UsageOn)], 'it never went off');
    }

    /** A metered service on the server of a customer of its own whose wallet is empty. */
    private function sold(Server $server, string $name): Subscription
    {
        static $id = 700_000;

        return $this->meteredService($this->wallet($this->customer(['username' => $name, 'telegram_id' => ++$id]), '0'), $this->plan, $server, $name);
    }

    /** @param (\Closure(int, string): void)|null $also Run at every call of a panel */
    private function recordSwitches(?\Closure $also = null): void
    {
        FakeProvider::$onCall = function (int $server, string $call) use ($also): void {
            if ($call === 'setClientEnabled') {
                $this->calls[] = [$server, $call];
            }
            if ($also !== null && ($call !== 'findClient' || $this->calls !== [])) {
                $also($server, $call);
            }
        };
    }

    private function askedOf(Server $server): int
    {
        return count(array_filter($this->calls, static fn(array $call): bool => $call[0] === $server->id));
    }

    /** @param list<Subscription> $services */
    private function off(array $services): int
    {
        return count(array_filter($services, fn(Subscription $service): bool => !$this->client($service)->enabled));
    }

    private function client(Subscription $service): ClientInfo
    {
        return FakeProvider::$clients[$service->server_id][$service->remote_name] ?? self::fail("No client {$service->remote_name} on its panel.");
    }

    private function notices(NoticeType $type): int
    {
        return Notification::query()->where('type', $type->value)->count();
    }

    private function warnings(): int
    {
        return count(array_filter($this->logs()->getRecords(), static fn(LogRecord $record): bool => $record->level === Level::Warning));
    }

    /** A run of the meter with the time a run is given, a minute after what was before it. */
    private function minute(): void
    {
        $this->service(Budget::class)->turn(20.0);
        $this->service(MeterUsageTask::class)->run();
        self::assertFalse($this->logs()->hasErrorRecords(), 'nothing failed and was logged');
        Carbon::setTestNow(Carbon::now()->addMinute());
    }
}
