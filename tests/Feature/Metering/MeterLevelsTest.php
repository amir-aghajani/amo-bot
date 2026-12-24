<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Core\Database\ChangeFeed;
use App\Core\Scheduling\Budget;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use DI\Container;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * The meter's minute (MeterUsageTask, Meter::decide(), follow()): every metered service read and charged, then switched off on its
 * panel once its customer's wallet is at the stop line — the last bytes read and charged at the switch, the customer told
 * once — and on again only from the least charge above the line on; never one support switched off; an agent's shop's services
 * off once the agent's traffic is used up. A panel down is decided for and switched on a later run; a run cut short goes
 * on from the servers it did not reach; a service gone from its panel is charged what it owed. A cap, an end date or a
 * switch set by hand on its client is never the service's own: put right on its panel, its customer told nothing.
 */
final class MeterLevelsTest extends DatabaseTestCase
{
    use MeteredServices;

    private const GB = Traffic::GIGABYTE;

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        // What the task and its notices swallow and log must not hide a failure (minute()).
        $this->logs();
        $this->server = $this->sellingServer();
        $this->plan = $this->usagePlan($this->server);
        $this->ali = $this->customer(['username' => 'ali']);
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0]);
    }

    protected function tearDown(): void
    {
        $this->service(Budget::class)->turn(null);

        parent::tearDown();
    }

    public function testEveryScreensStateOfAMeteredServiceIsOneRule(): void
    {
        $row = static fn(array $values = []): Subscription => (new Subscription())->forceFill($values + ['status' => SubscriptionStatus::Active, 'meter_off_at' => null]);
        $state = static fn(Subscription $service, string $spendable): MeterState => Meter::stateOf($service, $spendable, '0', '1000');
        $off = $row(['meter_off_at' => now()]);

        self::assertSame(MeterState::Running, $state($row(), '-5000.00'), 'on, whatever the wallet: what its panel runs');
        self::assertSame([MeterState::OffForBalance, MeterState::OffForBalance, MeterState::OffForBalance], [$state($off, '-1.00'), $state($off, '0.00'), $state($off, '999.99')], 'off for the wallet under the least charge above the stop: a top-up that small switches nothing on');
        self::assertSame(MeterState::Paused, $state($off, '1000.00'), 'off though the wallet pays: the next run, or the agent\'s traffic');
        self::assertSame(MeterState::Disabled, $state($row(['status' => SubscriptionStatus::Disabled, 'meter_off_at' => now()]), '50000.00'), "support's switch, whatever the wallet");

        self::assertFalse(Meter::poolOut(Bot::MAIN), 'the main shop has no agent\'s traffic');
        $bot = $this->agentBot(traffic: 0);
        self::assertTrue(Meter::poolOut($bot->id));
        $this->service(TrafficPool::class)->add($bot, Traffic::GIGABYTE);
        self::assertFalse(Meter::poolOut($bot->id));
    }

    public function testAWalletAtTheStopLineSwitchesTheServiceOffChargesItsLastBytesAndTellsOnce(): void
    {
        $this->wallet($this->ali, '500');
        $service = $this->metered($this->ali, 'ali_1');
        $this->used('ali_1', intdiv(self::GB, 8));
        // Between the charge and the switch the customer goes on: the read at the switch catches it.
        FakeProvider::$onCall = function (int $server, string $call): void {
            if ($call === 'setClientEnabled') {
                FakeProvider::$onCall = null;
                $this->used('ali_1', intdiv(self::GB, 4));
            }
        };

        $this->minute();

        $service->refresh();
        self::assertSame([['name' => 'ali_1', 'enabled' => false]], FakeProvider::$enabled);
        self::assertNotNull($service->meter_off_at);
        self::assertTrue($service->meter_panel_off);
        self::assertFalse($service->runs());
        self::assertSame(SubscriptionStatus::Active, $service->status);
        self::assertSame(['625.00', '625.00'], UsageCharge::query()->orderBy('id')->pluck('amount')->all(), 'charged at once (the wallet would reach the line), then the bytes up to the switch');
        self::assertSame('-750.00', $this->ali->refresh()->balance());
        self::assertSame(1, $this->notices(NoticeType::UsageOff));

        $this->minute();
        self::assertCount(1, FakeProvider::$enabled, 'switched once');
        self::assertSame(1, $this->notices(NoticeType::UsageOff), 'told once');
    }

    public function testASmallTopUpKeepsItOffAndWhatItIsSaidToNeedSwitchesItOn(): void
    {
        $this->wallet($this->ali, '-200');
        $service = $this->metered($this->ali, 'ali_1', ['meter_off_at' => Carbon::now(), 'meter_panel_off' => true]);

        // A Toman under what its customer is told (Meter::resumeNeed()): still off; just that: on.
        $need = $this->service(Meter::class)->resumeNeed($service);
        self::assertSame('1200', $need);
        $this->wallet($this->ali, bcadd('-200', bcsub($need, '1')));
        $this->minute();
        self::assertNotNull($service->refresh()->meter_off_at);
        self::assertSame([[], []], [FakeProvider::$enabled, FakeProvider::$updated]);
        self::assertSame('1', $this->service(Meter::class)->resumeNeed($service), 'a Toman to go');

        $this->wallet($this->ali, bcadd('-200', $need));
        $this->minute();
        $service->refresh();
        self::assertNull($service->meter_off_at);
        self::assertFalse($service->meter_panel_off);
        self::assertSame(['ali_1'], FakeProvider::updatedNames());
        self::assertTrue(FakeProvider::lastUpdate('ali_1')->enabled);
        self::assertSame(1, $this->notices(NoticeType::UsageOn));
        self::assertSame(0, $this->notices(NoticeType::UsageOff));
    }

    public function testATopUpNeverSwitchesOnAServiceSupportSwitchedOff(): void
    {
        $service = $this->metered($this->ali, 'ali_1', ['status' => SubscriptionStatus::Disabled, 'disabled_at' => Carbon::now(), 'meter_off_at' => Carbon::now(), 'meter_panel_off' => true]);

        $this->wallet($this->ali, '50000');
        $this->minute();

        $service->refresh();
        self::assertNull($service->meter_off_at, 'the balance pays for it again');
        self::assertFalse($service->runs(), 'support\'s switch stands');
        self::assertSame([], FakeProvider::$enabled);
        self::assertSame(0, $this->notices(NoticeType::UsageOn));

        $this->wallet($this->ali, '0');
        $this->minute();
        self::assertNotNull($service->refresh()->meter_off_at);
        self::assertSame([], FakeProvider::$enabled, 'off already');
        self::assertSame(0, $this->notices(NoticeType::UsageOff), 'support switched it off: nothing to tell');
    }

    public function testAnAgentsShopSwitchesOffOnceItsTrafficIsUsedUpAndOnWhenTheAgentBuysMore(): void
    {
        $bot = $this->agentBot(traffic: 1);
        [$sara, $service] = CurrentBot::run($bot, function () use ($bot): array {
            $plan = $this->usagePlan($this->server, ['bot_id' => $bot->id]);
            $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
            $this->wallet($sara, '100000');
            $this->botSettings('payg', ['payg_enabled' => true, 'payg_least_charge' => '1000']);

            return [$sara, $this->metered($sara, 'sara_1', plan: $plan)];
        });
        $this->used('sara_1', 2 * self::GB);

        $this->minute();

        $service->refresh();
        self::assertNotNull($service->meter_off_at, 'her wallet has money, but the agent\'s traffic is used up');
        self::assertSame([['name' => 'sara_1', 'enabled' => false]], FakeProvider::$enabled);
        self::assertSame(-self::GB, $bot->refresh()->trafficBalance());
        self::assertSame('90000.00', $sara->refresh()->balance());

        $this->service(TrafficPool::class)->adjust($bot, $this->panelActor(), self::GB, 'test');
        $this->minute();
        self::assertNotNull($service->refresh()->meter_off_at, 'back to zero: still nothing to draw');

        $this->service(TrafficPool::class)->adjust($bot, $this->panelActor(), 5 * self::GB, 'test');
        $this->minute();
        self::assertNull($service->refresh()->meter_off_at);
        self::assertSame([['name' => 'sara_1', 'enabled' => false]], FakeProvider::$enabled);
        self::assertTrue(FakeProvider::lastUpdate('sara_1')->enabled);
    }

    public function testAnAgentShopsCustomerIsWarnedOfALowWalletByTheMinute(): void
    {
        $bot = $this->agentBot(traffic: 50);
        $sara = CurrentBot::run($bot, function () use ($bot): User {
            $plan = $this->usagePlan($this->server, ['bot_id' => $bot->id]);
            $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
            $this->wallet($sara, '12000');
            // Told below 2 GB at 5,000 Toman a GB: 10,000 Toman over the stop line.
            $this->botSettings('payg', ['payg_enabled' => true, 'payg_least_charge' => '1000', 'payg_warn_gb' => 2]);
            $this->metered($sara, 'sara_1', plan: $plan);
            $this->metered($sara, 'sara_2', plan: $plan);

            return $sara;
        });
        $this->used('sara_1', intdiv(self::GB, 4));
        $this->used('sara_2', intdiv(self::GB, 4));

        $this->minute();

        self::assertSame('9500.00', $sara->refresh()->balance());
        self::assertSame(2, $this->notices(NoticeType::UsageLow), 'told in her shop, once of each service');
        self::assertCount(2, $this->telegram()->sentTo(7001));

        $this->used('sara_1', intdiv(self::GB, 2));
        $this->minute();
        self::assertSame('8250.00', $sara->refresh()->balance());
        self::assertSame(2, $this->notices(NoticeType::UsageLow), 'and not again as it goes lower');
    }

    public function testAPanelDownIsDecidedForAndSwitchedOnALaterRun(): void
    {
        $this->wallet($this->ali, '0');
        $service = $this->metered($this->ali, 'ali_1');
        FakeProvider::$down = [$this->server->id];

        $this->minute();

        $service->refresh();
        self::assertNotNull($service->meter_off_at, 'decided');
        self::assertFalse($service->meter_panel_off, 'its panel has not taken it');
        self::assertSame([], FakeProvider::$enabled);
        self::assertSame(0, $this->notices(NoticeType::UsageOff), 'told once its panel takes it');

        FakeProvider::$down = [];
        $this->server->forceFill(['last_error' => null])->save();
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->minute();
        self::assertTrue($service->refresh()->meter_panel_off);
        self::assertSame([['name' => 'ali_1', 'enabled' => false]], FakeProvider::$enabled);
        self::assertSame(1, $this->notices(NoticeType::UsageOff));
    }

    public function testOffForTheAgentsTrafficItComesBackOnceTheAgentBuysWhateverTheMarginAndTheWalletsDropIsSaid(): void
    {
        $bot = $this->agentBot(traffic: 1);
        [$sara, $service] = CurrentBot::run($bot, function () use ($bot): array {
            $plan = $this->usagePlan($this->server, ['bot_id' => $bot->id]);
            $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
            // Between the stop line and the margin: never enough for a wallet-caused off to come back.
            $this->wallet($sara, '500');
            $this->botSettings('payg', ['payg_enabled' => true, 'payg_least_charge' => '1000']);

            return [$sara, $this->metered($sara, 'sara_1', plan: $plan)];
        });
        $this->service(TrafficPool::class)->meter($bot, 2 * self::GB, 'sara_0');

        $this->minute();
        $service->refresh();
        self::assertSame([Meter::POOL, true], [$service->meter_off_reason, $service->meter_panel_off], 'off for the agent\'s traffic');
        self::assertSame(MeterState::Paused, Meter::stateOf($service, '500.00', '0', '1000'));
        self::assertNull(Meter::offForBalanceSince($service, $sara, '0', '1000'), 'a pause never counts towards the delete');
        self::assertSame('0', $this->service(Meter::class)->resumeNeed($service), 'no top-up of hers helps');
        $paused = Notification::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('type', NoticeType::UsageOff->value)->sole();
        self::assertSame(self::text(BotText::UsagePaused, ['client' => 'sara_1']), $paused->text);

        // Her wallet drops to the line while it is off: the wallet's now — said once, with what a top-up must bring.
        $this->wallet($sara, '0');
        $this->minute();
        $service->refresh();
        self::assertSame(Meter::WALLET, $service->meter_off_reason);
        self::assertSame('2026-12-12 12:00:00', $service->meter_off_at?->format('Y-m-d H:i:s'), 'its days off for the wallet count from the change');
        self::assertSame(2, $this->notices(NoticeType::UsageOff));
        $this->minute();
        self::assertSame(2, $this->notices(NoticeType::UsageOff), 'once');

        // Topped up past the margin while the agent's traffic is still out: the pool's again.
        $this->wallet($sara, '2000');
        $this->minute();
        self::assertSame(Meter::POOL, $service->refresh()->meter_off_reason);
        self::assertSame(3, $this->notices(NoticeType::UsageOff));

        // The agent buys traffic: on, with the wallet at 500 — under the margin, which a pause never asks for.
        $this->wallet($sara, '500');
        $this->service(TrafficPool::class)->adjust($bot, $this->panelActor(), 5 * self::GB, 'test');
        $this->minute();
        $service->refresh();
        self::assertSame([null, null, false], [$service->meter_off_at, $service->meter_off_reason, $service->meter_panel_off]);
        self::assertSame(1, $this->notices(NoticeType::UsageOn));
    }

    public function testWhatTheServiceOwesCountsAgainstTheWallet(): void
    {
        // 500 Toman in the wallet, 625 owed and not charged yet (a debit that could not be written, say): off.
        $this->wallet($this->ali, '500');
        $service = $this->metered($this->ali, 'ali_1', ['meter_unbilled_bytes' => intdiv(self::GB, 8)]);

        self::assertSame(Meter::TURNED_OFF, $this->service(Meter::class)->decide($service));

        self::assertSame(Meter::WALLET, $service->refresh()->meter_off_reason);
    }

    public function testADayOffForTheWalletCountsFromItsSwitchOff(): void
    {
        $this->wallet($this->ali, '0');
        $service = $this->metered($this->ali, 'ali_1');
        $this->minute();

        Carbon::setTestNow(Carbon::now()->addDays(3));
        $service->refresh();
        self::assertSame('2026-12-12 12:00:00', Meter::offForBalanceSince($service, $this->ali, '0', '1000')?->format('Y-m-d H:i:s'));
        $this->wallet($this->ali, '5000');
        self::assertNull(Meter::offForBalanceSince($service, $this->ali, '0', '1000'), 'topped up: the next run switches it on');
    }

    public function testNoLowWarningOnceNothingIsLeftToPayWith(): void
    {
        $this->botSettings('payg', ['payg_warn_gb' => 2]);
        $this->wallet($this->ali, '1000');
        $service = $this->metered($this->ali, 'ali_1');
        $this->used('ali_1', intdiv(self::GB, 4));

        $this->minute();

        self::assertSame('-250.00', $this->ali->refresh()->balance());
        self::assertSame(0, $this->notices(NoticeType::UsageLow), 'the switch-off says it');
        self::assertNull($service->refresh()->meter_warned_at, 'nothing claimed');
        self::assertSame(1, $this->notices(NoticeType::UsageOff));
    }

    public function testASuspendedAgentShopsNoticesOfferNoTopUp(): void
    {
        $bot = $this->agentBot(traffic: 50);
        $service = CurrentBot::run($bot, function () use ($bot): Subscription {
            $plan = $this->usagePlan($this->server, ['bot_id' => $bot->id]);
            $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
            $this->wallet($sara, '0');
            $this->botSettings('payg', ['payg_enabled' => true]);

            return $this->metered($sara, 'sara_1', plan: $plan);
        });
        $this->sellingTerms($bot, Carbon::now()->subDay());

        $this->minute();

        self::assertNotNull($service->refresh()->meter_off_at);
        self::assertSame(1, $this->notices(NoticeType::UsageOff));
        self::assertSame([], $this->telegram()->buttonsSentTo(7001), 'its shop takes no top-ups now');
    }

    public function testTheRunsChargesMoveEachShopsScreensOnce(): void
    {
        $this->wallet($this->ali, '100000');
        foreach (['ali_1', 'ali_2', 'ali_3'] as $name) {
            $this->metered($this->ali, $name);
        }
        // A first read takes each row as its panel has it (the fixture's start of a term it does not have).
        $this->minute();
        foreach (['ali_1', 'ali_2', 'ali_3'] as $name) {
            $this->used($name, intdiv(self::GB, 4));
        }
        $versions = fn(): array => $this->service(ChangeFeed::class)->versions();
        $before = $versions();

        $this->minute();

        self::assertSame(3, UsageCharge::query()->count());
        $after = $versions();
        self::assertSame(($before['subscriptions'] ?? 0) + 1, $after['subscriptions'] ?? 0, 'once for the run');
        self::assertSame(($before['users'] ?? 0) + 1, $after['users'] ?? 0, 'once for the run');
    }

    public function testAServerThatBreaksHoldsUpNoOther(): void
    {
        $other = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $other);
        $this->wallet($this->ali, '100000');
        foreach (['ali_1', 'ali_2', 'ali_3', 'ali_4'] as $name) {
            $this->metered($this->ali, $name);
        }
        $fine = $this->metered($this->ali, 'ali_5', on: $other);
        $this->used('ali_5', self::GB, $other);
        $broken = $this->server->id;
        FakeProvider::$onCall = static function (int $server, string $call) use ($broken): void {
            if ($server === $broken && $call === 'listClients') {
                throw new \RuntimeException('the panel answered what no connector reads');
            }
        };

        $this->service(MeterUsageTask::class)->run();

        self::assertSame(self::GB, $fine->refresh()->meter_billed_bytes, 'the next server read and charged');
        self::assertTrue($this->logs()->hasErrorThatContains('The meter could not go through'));
        $this->logs()->clear();
    }

    public function testEveryServiceOfACustomerFollowsTheWalletWithinOneRun(): void
    {
        $other = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $other);
        $this->wallet($this->ali, '1000');
        $first = $this->metered($this->ali, 'ali_1');
        $second = $this->metered($this->ali, 'ali_2', on: $other);
        // The first server's service owes 625 Toman, left to wait (the wallet stays above the line); the second's 1,250 is
        // charged and takes the wallet below it.
        $this->used('ali_1', intdiv(self::GB, 8));
        $this->used('ali_2', intdiv(self::GB, 4), $other);

        $this->minute();

        self::assertSame('-875.00', $this->ali->refresh()->balance(), 'and the first\'s 625 at its switch');
        self::assertNotNull($first->refresh()->meter_off_at, 'the second service\'s charge took the wallet past the line: the first follows in the same run');
        self::assertNotNull($second->refresh()->meter_off_at);
        self::assertEqualsCanonicalizing([['name' => 'ali_1', 'enabled' => false], ['name' => 'ali_2', 'enabled' => false]], FakeProvider::$enabled);
    }

    public function testARunCutShortGoesOnFromTheServersItDidNotReach(): void
    {
        $other = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $other);
        $this->wallet($this->ali, '100000');
        $this->metered($this->ali, 'ali_1');
        $this->metered($this->ali, 'ali_2', on: $other);
        $this->minute();

        // The next run's time runs out as it reads its first server.
        Carbon::setTestNow(Carbon::now()->addMinute());
        $read = [];
        FakeProvider::$onCall = function (int $server, string $call) use (&$read): void {
            $read[] = $server;
            $this->service(Budget::class)->turn(0.0);
        };
        $this->minute();
        self::assertSame([$this->server->id], $read, 'cut short after the first server');

        $this->service(Budget::class)->turn(null);
        Carbon::setTestNow(Carbon::now()->addMinute());
        $read = [];
        FakeProvider::$onCall = static function (int $server, string $call) use (&$read): void {
            $read[] = $server;
        };
        $this->minute();
        self::assertSame([$other->id, $this->server->id], $read, 'the server read longest ago comes first');
    }

    public function testServicesSwitchedOffAreStillReadAndCharged(): void
    {
        $this->wallet($this->ali, '100000');
        $support = $this->metered($this->ali, 'ali_1', ['status' => SubscriptionStatus::Disabled, 'disabled_at' => Carbon::now(), 'meter_panel_off' => true]);
        $this->used('ali_1', self::GB);

        $this->minute();

        self::assertSame(self::GB, $support->refresh()->meter_billed_bytes, 'what it used before its switch is charged');
    }

    public function testAServiceGoneFromItsPanelIsChargedWhatItOwed(): void
    {
        $this->wallet($this->ali, '100000');
        $gone = $this->metered($this->ali, 'ali_1', ['status' => SubscriptionStatus::Deleted, 'meter_unbilled_bytes' => intdiv(self::GB, 8), 'last_synced_at' => Carbon::now()->subHours(2)]);
        $long = $this->metered($this->ali, 'ali_2', ['status' => SubscriptionStatus::Deleted, 'meter_unbilled_bytes' => intdiv(self::GB, 8), 'last_synced_at' => Carbon::now()->subDays(2)]);
        FakeProvider::$clients = [];

        $this->minute();

        self::assertSame(intdiv(self::GB, 8), $gone->refresh()->meter_billed_bytes);
        self::assertSame(0, $long->refresh()->meter_billed_bytes, 'gone for days: left alone');
    }

    public function testAQuietMinuteAsksTheDatabaseTheSameHoweverManyServicesThereAre(): void
    {
        $asked = [];
        $made = 0;
        foreach ([5, 45] as $count) {
            for (; $made < $count; $made++) {
                $user = $this->customer(['telegram_id' => 9000 + $made, 'username' => "user{$made}"]);
                $this->wallet($user, '100000');
                // What every charged service is left with: a part of a Toman.
                $this->metered($user, "user_{$made}", ['meter_unbilled_bytes' => 1000, 'meter_charged_at' => Carbon::now()]);
            }
            // A first read takes each row as its panel has it.
            $this->minute();
            Carbon::setTestNow(Carbon::now()->addMinute());
            $asked[$count] = 0;
            $this->whileListening(QueryExecuted::class, static function () use (&$asked, $count): void {
                $asked[$count]++;
            }, fn() => $this->minute());
        }

        self::assertSame($asked[5], $asked[45], 'no query of a service\'s own');
        self::assertLessThan(15, $asked[45]);
        self::assertSame(0, UsageCharge::query()->count());
        self::assertSame([Carbon::now()->format('Y-m-d H:i:s')], Subscription::query()->toBase()->distinct()->pluck('last_synced_at')->all(), 'each kept as read now');
    }

    public function testACustomerWhoseServicesThisRunSwitchesOffIsNotToldOfALowWalletFirst(): void
    {
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_least_charge' => '1000', 'payg_warn_gb' => 2]);
        $this->wallet($this->ali, '3000');
        $first = $this->metered($this->ali, 'ali_1');
        $second = $this->metered($this->ali, 'ali_2');
        // The first's 1,250 Toman leaves 1,750 (low); the second's 2,500 takes it below the line.
        $this->used('ali_1', intdiv(self::GB, 4));
        $this->used('ali_2', intdiv(self::GB, 2));

        $this->minute();

        self::assertSame('-750.00', $this->ali->refresh()->balance());
        self::assertSame([0, 2], [$this->notices(NoticeType::UsageLow), $this->notices(NoticeType::UsageOff)]);
        self::assertSame([null, null], [$first->refresh()->meter_warned_at, $second->refresh()->meter_warned_at]);
    }

    public function testAServiceAlreadySwitchedOffOnItsPanelByHandIsChargedAndToldAtTheSwitchOff(): void
    {
        $this->wallet($this->ali, '100');
        $service = $this->metered($this->ali, 'ali_1');
        FakeProvider::put($this->server, new ClientInfo(name: 'ali_1', enabled: false, downloadBytes: intdiv(self::GB, 100), totalBytes: 0, expiry: FakeProvider::$clients[$this->server->id]['ali_1']->expiry));
        $this->minute();
        self::assertNull($service->refresh()->meter_off_at, 'it runs: switched on again');
        FakeProvider::put($this->server, new ClientInfo(name: 'ali_1', enabled: false, downloadBytes: intdiv(self::GB, 49), totalBytes: 0, expiry: FakeProvider::$clients[$this->server->id]['ali_1']->expiry));
        FakeProvider::$enabled = [];

        $this->minute();

        self::assertNotNull($service->refresh()->meter_off_at);
        self::assertSame([], FakeProvider::$enabled, 'off already: nothing to switch');
        self::assertSame(1, $this->notices(NoticeType::UsageOff), 'its customer is told all the same');
        self::assertSame('0', Meter::owed($service->meter_unbilled_bytes, '5000.00'));
        $this->minute();
        self::assertSame(1, $this->notices(NoticeType::UsageOff), 'once');
    }

    public function testAChargeThatCannotBeWrittenStillSwitchesTheServiceOffAndTellsItsCustomer(): void
    {
        $this->wallet($this->ali, '1000');
        $service = $this->metered($this->ali, 'ali_1', plan: $this->usagePlan($this->server, ['name' => 'گران', 'gb_price' => '900000000.00']));
        // 1.8 billion Toman: past the deepest debt a wallet takes.
        $this->used('ali_1', 2 * self::GB);

        $this->service(MeterUsageTask::class)->run();

        self::assertSame([Meter::WALLET, true], [$service->refresh()->meter_off_reason, $service->meter_panel_off]);
        self::assertSame(1, $this->notices(NoticeType::UsageOff));
        self::assertSame('1000.00', $this->ali->refresh()->balance(), 'nothing half written');
        self::assertSame(2 * self::GB, $service->meter_unbilled_bytes, 'what it owes is kept');
        self::assertTrue($this->logs()->hasErrorThatContains('was switched off, but what it used could not be charged'));
        $this->logs()->clear();
    }

    public function testAPanelThatFailsOneSwitchIsNotWaitedOutForEveryService(): void
    {
        $this->wallet($this->ali, '0');
        foreach (range(1, 5) as $i) {
            $this->metered($this->ali, "ali_{$i}");
        }
        FakeProvider::$failing = [$this->server->id => ['setClientEnabled' => ConnectionFailure::Timeout]];
        $tried = 0;
        FakeProvider::$onCall = static function (int $server, string $call) use (&$tried): void {
            $tried += $call === 'setClientEnabled' ? 1 : 0;
        };

        $this->minute();

        self::assertSame(1, $tried, 'the panel is in backoff after the first');
        self::assertSame(5, Subscription::query()->whereNotNull('meter_off_at')->count(), 'every one is decided');
    }

    public function testASwitchOffThePanelTookWithoutAnAnswerIsToldAndChargedOnceARunReadsIt(): void
    {
        $this->wallet($this->ali, '100');
        $service = $this->metered($this->ali, 'ali_1');
        $this->used('ali_1', intdiv(self::GB, 49));
        FakeProvider::$failing = [$this->server->id => ['setClientEnabled' => ConnectionFailure::Timeout]];
        FakeProvider::$onCall = function (int $server, string $call): void {
            if ($call === 'setClientEnabled') {
                $client = FakeProvider::$clients[$server]['ali_1'];
                FakeProvider::put($this->server, new ClientInfo(name: 'ali_1', enabled: false, downloadBytes: $client->downloadBytes + self::GB, totalBytes: 0, expiry: $client->expiry, subscriptionUrl: $client->subscriptionUrl));
            }
        };
        $this->minute();
        self::assertSame([false, 0], [$service->refresh()->meter_panel_off, $this->notices(NoticeType::UsageOff)], 'its panel timed out: nothing known yet');

        FakeProvider::$failing = [];
        FakeProvider::$onCall = null;
        Carbon::setTestNow(Carbon::now()->addMinutes(30));
        $this->minute();
        $this->minute();

        self::assertSame([true, '0'], [$service->refresh()->meter_panel_off, Meter::owed($service->meter_unbilled_bytes, '5000.00')]);
        self::assertSame(1, $this->notices(NoticeType::UsageOff), 'told once');
        self::assertSame([], FakeProvider::$enabled, 'and never switched again');
    }

    public function testWhateverTimeTheRunHasLeftTheMeterReadsChargesAndSwitches(): void
    {
        $this->wallet($this->ali, '1000');
        $service = $this->metered($this->ali, 'ali_1');
        $this->used('ali_1', intdiv(self::GB, 4));
        $budget = $this->service(Budget::class);
        $budget->turn(0.0);
        $given = null;
        // The panel's answer takes the rest of the run's time.
        FakeProvider::$onCall = static function (int $server, string $call) use ($budget, &$given): void {
            if ($given === null) {
                $given = $budget->seconds();
                $budget->turn(0.0);
            }
        };

        $this->minute();

        // Of real seconds, a slow machine's own taken off.
        self::assertEqualsWithDelta(MeterUsageTask::LEAST_SECONDS, $given, 5.0);
        self::assertSame(['-250.00', true], [$this->ali->refresh()->balance(), $service->refresh()->meter_panel_off]);
    }

    public function testAnotherRunWhileThePanelAnswersChargesAndTellsOnce(): void
    {
        $this->wallet($this->ali, '1000');
        foreach (range(1, 4) as $i) {
            $this->metered($this->ali, "ali_{$i}");
        }
        $this->used('ali_1', intdiv(self::GB, 4));
        $container = $this->app()->container();
        self::assertInstanceOf(Container::class, $container);
        $other = $container->make(MeterUsageTask::class);
        self::assertNotSame($this->service(MeterUsageTask::class), $other);
        FakeProvider::$whileListing = static function () use ($other): void {
            FakeProvider::$whileListing = null;
            $other->run();
        };

        $this->minute();
        $this->minute();

        self::assertSame('-250.00', $this->ali->refresh()->balance());
        self::assertSame(intdiv(self::GB, 4), (int) UsageCharge::query()->sum('bytes'));
        self::assertSame(4, $this->notices(NoticeType::UsageOff), 'one of each service');
        self::assertCount(4, FakeProvider::$enabled);
    }

    public function testANewPriceIsWhatTheBytesNotChargedYetCost(): void
    {
        $this->wallet($this->ali, '100000');
        $service = $this->metered($this->ali, 'ali_1');
        $this->used('ali_1', intdiv(self::GB, 8));
        $this->minute();
        self::assertSame(0, UsageCharge::query()->count(), '625 Toman wait');

        $this->plan->forceFill(['gb_price' => '20000.00'])->save();
        $this->minute();

        $charge = UsageCharge::query()->sole();
        self::assertSame(['2500.00', '20000.00', intdiv(self::GB, 8)], [$charge->amount, $charge->gb_price, $charge->bytes]);
        self::assertSame('20000.00', $service->refresh()->meter_gb_price);
    }

    public function testATopUpWhileItsPanelIsSwitchedOffBringsTheServiceBackAtTheNextRun(): void
    {
        $this->wallet($this->ali, '0');
        $service = $this->metered($this->ali, 'ali_1');
        FakeProvider::$onCall = function (int $server, string $call): void {
            if ($call === 'setClientEnabled') {
                FakeProvider::$onCall = null;
                $this->wallet(User::query()->findOrFail($this->ali->id), '50000');
            }
        };

        $this->minute();
        $this->minute();

        self::assertSame([null, null, false], [$service->refresh()->meter_off_at, $service->meter_off_reason, $service->meter_panel_off]);
        self::assertTrue(FakeProvider::$clients[$this->server->id]['ali_1']->enabled);
        self::assertSame([1, 1], [$this->notices(NoticeType::UsageOff), $this->notices(NoticeType::UsageOn)]);
    }

    public function testAnAgentsCreditPaysForTheirOwnServiceDownToItsLimit(): void
    {
        $agent = $this->agent(credit: '3000', overrides: ['telegram_id' => 7100, 'username' => 'reza']);
        $service = $this->metered($agent, 'reza_1');
        $this->used('reza_1', intdiv(self::GB, 2));

        $this->minute();
        self::assertSame(['-2500.00', null], [$agent->refresh()->balance(), $service->refresh()->meter_off_at], 'on credit');

        $this->used('reza_1', intdiv(self::GB * 61, 100));
        $this->minute();
        self::assertSame([Meter::WALLET, true], [$service->refresh()->meter_off_reason, $service->meter_panel_off], 'the credit is used up: what is owed is charged at once, under the least charge');
        self::assertSame('-3049.00', $agent->refresh()->balance());
    }

    public function testADayLongOutageOfAHeavyUserIsChargedOnceAndSwitchedOff(): void
    {
        $this->wallet($this->ali, '20000');
        $service = $this->metered($this->ali, 'ali_1');
        FakeProvider::$down = [$this->server->id];
        $this->minute();
        $this->used('ali_1', 40_000 * self::GB);
        FakeProvider::$down = [];
        Carbon::setTestNow(Carbon::now()->addDays(9));

        $this->minute();
        $this->minute();

        self::assertSame([40_000 * self::GB, 0], [$service->refresh()->meter_billed_bytes, $service->meter_unbilled_bytes]);
        self::assertSame('-199980000.00', $this->ali->refresh()->balance());
        self::assertSame([1, 1, 0], [UsageCharge::query()->count(), $this->notices(NoticeType::UsageOff), $this->notices(NoticeType::UsageLow)]);
    }

    public function testACapOrAnEndDateSetByHandIsNeverTheServicesOwn(): void
    {
        $this->wallet($this->ali, '50000');
        $target = $this->sellingServer('Two');
        $capped = $this->metered($this->ali, 'ali_1');
        $ended = $this->metered($this->ali, 'ali_2');
        $this->limited('ali_1', bytes: 4 * self::GB, until: '+1 day');
        $this->limited('ali_2', bytes: 1024, until: '-1 day', used: self::GB);

        $this->minute();

        foreach ([$capped, $ended] as $service) {
            self::assertSame([SubscriptionStatus::Active, 0, null, null, 0, null], self::terms($service));
        }
        // Support switches it off and on, and moves it, as any service that runs: its new client has no cap and no end.
        $provisioning = $this->service(ProvisioningService::class);
        self::assertTrue($provisioning->setEnabled($capped->refresh(), false));
        self::assertTrue($provisioning->setEnabled($capped, true));
        $this->limited('ali_1', bytes: 4 * self::GB, until: '+1 day');
        $provisioning->move($capped->refresh(), $target, leavePrevious: false);
        $made = FakeProvider::$created[0]['spec'];
        self::assertEquals([$target->id, 0, Expiry::never(), true], [$capped->refresh()->server_id, $made->totalBytes, $made->expiry, $made->enabled]);
        self::assertSame([SubscriptionStatus::Active, 0, null, null, 0, null], self::terms($capped));

        // A new owner's name on its client, and a grant, leave none there either.
        $this->limited('ali_2', bytes: 4 * self::GB, until: '+1 day', used: self::GB);
        $provisioning->relabel($ended->refresh());
        self::assertEquals([0, Expiry::never()], [FakeProvider::lastUpdate('ali_2')->totalBytes, FakeProvider::lastUpdate('ali_2')->expiry]);
    }

    public function testARowThatKeptACapOrEndedHealsAtItsNextRead(): void
    {
        $this->wallet($this->ali, '50000');
        $stale = ['status' => SubscriptionStatus::Expired, 'traffic_limit_bytes' => 4 * self::GB, 'expires_at' => Carbon::now()->subDay(), 'starts_at' => Carbon::now()->subDays(2), 'duration_hours' => 24, 'ended_at' => Carbon::now()->subDay()];
        $service = $this->metered($this->ali, 'ali_1', $stale);
        $waiting = $this->metered($this->ali, 'ali_2', ['traffic_limit_bytes' => 4 * self::GB, 'duration_hours' => 24]);

        $this->minute();

        self::assertSame([SubscriptionStatus::Active, 0, null, null, 0, null], self::terms($service));
        self::assertSame([SubscriptionStatus::Active, 0, null, null, 0, null], self::terms($waiting));
        self::assertEquals(Expiry::never(), FakeProvider::$clients[$this->server->id]['ali_1']->expiry, 'its client, past its end date, was switched on without it');
        self::assertSame([0, 0], [$this->notices(NoticeType::UsageOff), $this->notices(NoticeType::UsageOn)]);
    }

    public function testAClientItsPanelCutOffForAHandSetLimitIsSwitchedOnWithoutItOnceAndNobodyIsTold(): void
    {
        $this->wallet($this->ali, '50000');
        $switched = $this->metered($this->ali, 'ali_1');
        $numbers = $this->metered($this->ali, 'ali_2');
        $dated = $this->metered($this->ali, 'ali_3');
        // One panel switches it off, another calls it on still, its numbers alone saying it is cut off.
        $this->limited('ali_1', bytes: self::GB, used: self::GB, enabled: false);
        $this->limited('ali_2', bytes: self::GB, used: self::GB);
        $this->limited('ali_3', until: '-1 minute');

        for ($run = 1; $run <= 3; $run++) {
            $this->minute();
            Carbon::setTestNow(Carbon::now()->addMinute());
        }

        self::assertSame(['ali_1', 'ali_2', 'ali_3'], FakeProvider::updatedNames(), 'one update each, in three runs');
        self::assertSame([], FakeProvider::$enabled);
        foreach ([$switched, $numbers, $dated] as $service) {
            $client = FakeProvider::$clients[$this->server->id][$service->remote_name];
            self::assertEquals([true, 0, Expiry::never()], [$client->enabled, $client->totalBytes, $client->expiry]);
            self::assertFalse($service->refresh()->meter_panel_off);
        }
        self::assertSame([0, 0], [$this->notices(NoticeType::UsageOff), $this->notices(NoticeType::UsageOn)], 'no news of the customer\'s');
    }

    public function testAPanelThatKeepsSwitchingAClientOffIsAskedLessAndLessOftenAndTheLogSaysSo(): void
    {
        $this->wallet($this->ali, '900000');
        $service = $this->metered($this->ali, 'ali_1');
        $asked = [];
        for ($minute = 0; $minute <= 180; $minute++) {
            // A cap its connector cannot take off: the panel switches it off again within the minute.
            $this->limited('ali_1', bytes: self::GB, used: self::GB, enabled: false);
            $before = count(FakeProvider::$updated);
            $this->minute();
            if (count(FakeProvider::$updated) > $before) {
                $asked[] = $minute;
            }
            Carbon::setTestNow(Carbon::now()->addMinute());
        }

        self::assertSame([0, 1, 3, 7, 15, 31, 63, 123], $asked, 'at once, then after 1, 2, 4… minutes, an hour at most');
        self::assertTrue($service->refresh()->meter_panel_off, 'the service\'s page says its panel has it off');
        $said = array_filter($this->logs()->getRecords(), static fn(LogRecord $record): bool => str_contains((string) ($record->context['message'] ?? ''), 'keeps switching it off'));
        self::assertCount(6, $said, 'logged from the third time on');
        self::assertSame([0, 0], [$this->notices(NoticeType::UsageOff), $this->notices(NoticeType::UsageOn)]);

        // The wallet runs out and is topped up: switched on at once, whatever its panel did before.
        $this->wallet($this->ali, '0');
        $this->minute();
        self::assertNotNull($service->refresh()->meter_off_at);
        $before = count(FakeProvider::$updated);
        $this->wallet($this->ali, '50000');
        $this->minute();
        self::assertCount($before + 1, FakeProvider::$updated);
        self::assertSame([1, 1], [$this->notices(NoticeType::UsageOff), $this->notices(NoticeType::UsageOn)]);

        // Left alone for a while, it starts afresh.
        Carbon::setTestNow(Carbon::now()->addHours(3));
        $this->limited('ali_1', bytes: self::GB, used: self::GB, enabled: false);
        $this->minute();
        self::assertCount($before + 2, FakeProvider::$updated);
    }

    public function testItsCustomerIsToldOfTheMetersOwnSwitchAloneOnceEach(): void
    {
        $this->wallet($this->ali, '0');
        $service = $this->metered($this->ali, 'ali_1');
        $told = fn(): array => [$this->notices(NoticeType::UsageOff), $this->notices(NoticeType::UsageOn)];
        $next = function (): void {
            Carbon::setTestNow(Carbon::now()->addMinutes(5));
            $this->minute();
        };
        $this->minute();
        self::assertSame([1, 0], $told());

        // Switched on by hand on its panel while the wallet is empty: off again, unsaid.
        $this->limited('ali_1');
        $next();
        self::assertFalse(FakeProvider::$clients[$this->server->id]['ali_1']->enabled);
        self::assertSame([1, 0], $told());

        // Topped up while its panel is down: on, and told, once its panel takes it.
        $this->wallet($this->ali, '50000');
        FakeProvider::$down = [$this->server->id];
        $next();
        self::assertNull($service->refresh()->meter_off_at);
        self::assertSame([1, 0], $told());
        FakeProvider::$down = [];
        $this->server->forceFill(['last_error' => null])->save();
        $next();
        self::assertSame([1, 1], $told());

        // Switched off by hand there: on again, unsaid.
        $this->limited('ali_1', enabled: false);
        $next();
        self::assertTrue(FakeProvider::$clients[$this->server->id]['ali_1']->enabled);
        self::assertSame([1, 1], $told());

        // The wallet runs out again: that is news.
        $this->wallet($this->ali, '0');
        $next();
        self::assertSame([2, 1], $told());
    }

    /** @return array{SubscriptionStatus, int, Carbon|null, Carbon|null, int, Carbon|null} What the service's row says of its cap and its end */
    private static function terms(Subscription $service): array
    {
        $service->refresh();

        return [$service->status, $service->traffic_limit_bytes, $service->expires_at, $service->starts_at, $service->duration_hours, $service->ended_at];
    }

    /** The client as somebody left it by hand on its panel: a cap, an end date, its count (as it was unless given), its switch. */
    private function limited(string $name, int $bytes = 0, ?string $until = null, ?int $used = null, bool $enabled = true): void
    {
        $client = FakeProvider::$clients[$this->server->id][$name] ?? self::fail("No client {$name} on the panel.");
        FakeProvider::put($this->server, new ClientInfo(
            name: $name,
            enabled: $enabled,
            downloadBytes: $used ?? $client->uploadBytes + $client->downloadBytes,
            totalBytes: $bytes,
            expiry: $until !== null ? Expiry::at(Carbon::now()->modify($until)->toDateTimeImmutable()) : Expiry::never(),
            subscriptionUrl: $client->subscriptionUrl,
            ipLimit: $client->ipLimit,
        ));
    }

    private function minute(): void
    {
        $this->service(MeterUsageTask::class)->run();
        $errors = array_map(static fn(LogRecord $record): string => $record->message . ' — ' . (($record->context['exception'] ?? null) instanceof \Throwable ? $record->context['exception']->getMessage() : ''), array_values(array_filter($this->logs()->getRecords(), static fn(LogRecord $record): bool => $record->level->isHigherThan(Level::Warning))));
        self::assertSame([], $errors, 'nothing failed and was logged');
    }

    private function notices(NoticeType $type): int
    {
        return Notification::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('type', $type->value)->count();
    }

    /**
     * A metered service of `$user`'s with nothing used, its client on the fake panel (switched as the meter left it), the
     * meter's columns as `$meter` says.
     *
     * @param array<string, mixed> $meter
     */
    private function metered(User $user, string $name, array $meter = [], ?Plan $plan = null, ?Server $on = null): Subscription
    {
        $server = $on ?? $this->server;
        $service = $this->subscription($user, $plan ?? $this->plan, $server, $name, ['metered' => true, 'meter_gb_price' => '5000.00']);
        $service->forceFill($meter)->save();
        $service->refresh();
        FakeProvider::mirror($service, enabled: !$service->meter_panel_off);

        return $service;
    }

    /** The client's count on its panel now: `$bytes` downloaded in all. */
    private function used(string $name, int $bytes, ?Server $on = null): void
    {
        $this->panelCounts($on ?? $this->server, $name, $bytes);
    }
}
