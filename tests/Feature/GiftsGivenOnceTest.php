<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\ChangeFeed;
use App\Core\Database\Lease;
use App\Modules\Auth\Actor;
use App\Modules\Bots\CurrentBot;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Tasks\ResumeDeliveriesTask;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\PrizeState;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Enums\WheelRefusal;
use App\Modules\Rewards\Exceptions\WheelRefusedException;
use App\Modules\Rewards\Models\LotteryDraw;
use App\Modules\Rewards\Models\LotteryWinner;
use App\Modules\Rewards\Models\WheelPrize;
use App\Modules\Rewards\Models\WheelSpin;
use App\Modules\Rewards\Services\Lottery;
use App\Modules\Rewards\Services\LotteryBoard;
use App\Modules\Rewards\Services\LuckyWheel;
use App\Modules\Rewards\Tasks\GiveGiftsTask;
use App\Modules\Settings\Models\Setting;
use App\Modules\Subscriptions\Models\GrantPart;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\Grants;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Tasks\GrantsTask;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\Asleep;

/**
 * Days and traffic given as a gift — by the wheel, the nightly draw, a grant — are given once, whatever the panel does: a
 * gift the panel may have taken without saying so, or one its process died with, is neither given again nor taken for not
 * given (Subscriptions\Services\KeptGifts), and a later look on the panel settles it either way. What a prize is and who
 * gets one are LuckyWheelTest's, NightlyDrawTest's and ServerGrantsTest's.
 */
final class GiftsGivenOnceTest extends DatabaseTestCase
{
    use Asleep;

    private const GB = Traffic::GIGABYTE;

    /** What each spin costs here. */
    private const COST = '5000.00';

    private Server $server;
    private User $ali;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(self::shopTime('2026-10-10 22:30:00'));
        $this->withoutQr();
        $this->telegram();
        $this->reportGroup();
        $this->server = $this->sellingServer();
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), self::COST);
        $this->service = $this->running($this->ali, 'ali_1');
        $this->wheelOn(['wheel_cost' => 5000]);
        $this->wheelPrize('۵ گیگ', ['kind' => RewardKind::Traffic, 'amount' => '5']);
    }

    /** @return iterable<string, array{string}> How the panel takes the change and leaves the shop without a word of it */
    public static function silences(): iterable
    {
        yield 'no answer' => ['timeout'];
        yield 'a proxy\'s 504 after it acted' => ['504'];
    }

    #[DataProvider('silences')]
    public function testAPrizeThePanelTookWithoutSayingSoIsNeitherRefundedNorWonAgain(string $how): void
    {
        $this->silent(took: true, how: $how);

        $spun = $this->service(LuckyWheel::class)->spin($this->ali);

        self::assertSame(['0.00', false], [$this->ali->balance(), $spun->refunded], 'the cost stays');
        self::assertSame(35 * self::GB, $this->quota(), 'the panel has it');
        self::assertSame(WheelRefusal::TooSoon, $this->refusal(), 'nor may they spin again');
        $spin = WheelSpin::query()->sole();
        self::assertSame([PrizeState::Unsure, $this->service->id], [$spin->state(), $spin->subscription_id]);
        self::assertSame(1, $this->reports('معلوم نیست جایزه گردونه شانس رسیده باشد'));

        $this->answersAgain();
        $this->service(GiveGiftsTask::class)->run();

        self::assertSame(PrizeState::Given, $spin->refresh()->state());
        self::assertSame([35 * self::GB, 35 * self::GB, '0.00'], [$this->quota(), $this->service->refresh()->traffic_limit_bytes, $this->ali->balance()], 'once, and the shop knows it');
        self::assertSame([self::text(BotText::PrizeAdded, ['extra' => '۵ گیگابایت حجم', 'client' => 'ali_1'])], $this->notices($this->ali));
        self::assertSame(1, $this->reports('جایزه گردونه شانس رسیده بود'));
        $this->assertNothingKept();
    }

    public function testAPrizeThePanelNeverGotIsFoundOutAndTheSpinGivenBackOnce(): void
    {
        $this->silent(took: false);
        $this->service(LuckyWheel::class)->spin($this->ali);
        self::assertSame(['0.00', WheelRefusal::TooSoon], [$this->ali->balance(), $this->refusal()], 'nobody knows yet');

        // Silent still: nothing is decided.
        Carbon::setTestNow(now()->addMinutes(6));
        $this->service(GiveGiftsTask::class)->run();
        self::assertSame(PrizeState::Unsure, WheelSpin::query()->sole()->state());

        $this->answersAgain();
        $this->service(GiveGiftsTask::class)->run();
        $this->service(GiveGiftsTask::class)->run();

        self::assertSame([PrizeState::NotGiven, self::COST, 30 * self::GB], [WheelSpin::query()->sole()->state(), $this->ali->balance(), $this->quota()], 'the cost back, once');
        self::assertSame([self::text(BotText::WheelNotAdded, ['prize' => '۵ گیگ', 'refund' => self::text(BotText::WheelRefunded)])], $this->notices($this->ali));
        $this->assertNothingKept();
        self::assertNotNull($this->service(LuckyWheel::class)->spin($this->ali)->given, 'and their turn again');
    }

    #[TestWith([true], 'the panel took them')]
    #[TestWith([false], 'the panel never got them')]
    public function testDaysWonThatThePanelSaidNothingOfAreGivenOnceOrGivenBack(bool $took): void
    {
        WheelPrize::query()->update(['enabled' => false]);
        $this->wheelPrize('۳ روز', ['kind' => RewardKind::Days, 'amount' => '3']);
        $end = $this->service->expires_at?->addDays($took ? 3 : 0)->getTimestamp();

        $this->silent($took);
        self::assertTrue($this->service(LuckyWheel::class)->spin($this->ali)->unsure());
        $this->answersAgain();
        $this->service(GiveGiftsTask::class)->run();
        $this->service(GiveGiftsTask::class)->run();

        self::assertSame([$took ? PrizeState::Given : PrizeState::NotGiven, $took ? '0.00' : self::COST], [WheelSpin::query()->sole()->state(), $this->ali->balance()]);
        self::assertSame([$end, $end], [FakeProvider::$clients[$this->server->id]['ali_1']->expiry->deadline()?->getTimestamp(), $this->service->refresh()->expires_at?->getTimestamp()], 'on the panel, and in the shop');
        self::assertCount(1, $this->notices($this->ali));
        $this->assertNothingKept();
    }

    public function testAPrizeOnItsWayIsNoSettingOfTheShop(): void
    {
        $settings = Setting::query()->withoutGlobalScopes()->count();
        $version = $this->service(ChangeFeed::class)->versions()['settings'] ?? 0;

        $this->silent(took: false);
        $this->service(LuckyWheel::class)->spin($this->ali);

        self::assertSame([1, 'unsure'], [$this->db()->table('kept_gifts')->count(), $this->db()->table('kept_gifts')->value('state')]);
        self::assertSame($settings, Setting::query()->withoutGlobalScopes()->count());
        self::assertSame($version, $this->service(ChangeFeed::class)->versions()['settings'] ?? 0, 'no settings page open somewhere is told of a change');
    }

    public function testAServiceDeletedMeanwhileStillGivesTheSpinsCostBack(): void
    {
        $this->silent(took: false);
        $this->service(LuckyWheel::class)->spin($this->ali);
        $this->answersAgain();
        $this->service->delete();

        $this->service(GiveGiftsTask::class)->run();

        self::assertSame([PrizeState::NotGiven, self::COST], [WheelSpin::query()->sole()->state(), $this->ali->balance()]);
        $this->assertNothingKept();
    }

    public function testASpinWhoseProcessDiedAfterThePanelTookItIsHeldThenFoundGiven(): void
    {
        $this->dies(fn() => $this->service(LuckyWheel::class)->spin($this->ali), afterPanel: true);

        self::assertSame([35 * self::GB, PrizeState::Unsure], [$this->quota(), WheelSpin::query()->sole()->state()], 'not said to be given, nor not');
        self::assertSame(WheelRefusal::TooSoon, $this->refusal());
        $this->service(GiveGiftsTask::class)->run();
        self::assertSame(PrizeState::Unsure, WheelSpin::query()->sole()->state(), 'its process may be at it still');

        Carbon::setTestNow(now()->addSeconds(ProvisioningService::LONGEST_SILENCE));
        $this->service(GiveGiftsTask::class)->run();

        $spin = WheelSpin::query()->sole();
        self::assertSame([PrizeState::Given, $this->service->id, '0.00'], [$spin->state(), $spin->subscription_id, $this->ali->balance()]);
        self::assertSame([35 * self::GB, 35 * self::GB], [$this->quota(), $this->service->refresh()->traffic_limit_bytes]);
        self::assertCount(1, FakeProvider::$updated);
        $this->assertNothingKept();
    }

    public function testASpinWhoseProcessDiedBeforeThePanelGotItIsHeldThenGivenBack(): void
    {
        $this->dies(fn() => $this->service(LuckyWheel::class)->spin($this->ali), afterPanel: false);
        self::assertSame(PrizeState::Unsure, WheelSpin::query()->sole()->state());

        Carbon::setTestNow(now()->addSeconds(ProvisioningService::LONGEST_SILENCE));
        $this->service(GiveGiftsTask::class)->run();

        self::assertSame([PrizeState::NotGiven, self::COST, 30 * self::GB], [WheelSpin::query()->sole()->state(), $this->ali->balance(), $this->quota()]);
    }

    /** @return iterable<string, array{RewardKind, bool}> What the wheel gives, and whether in an agent's shop */
    public static function prizes(): iterable
    {
        foreach ([RewardKind::Traffic, RewardKind::Days, RewardKind::Wallet, RewardKind::Plan] as $kind) {
            yield "{$kind->value}, the main shop" => [$kind, false];
            yield "{$kind->value}, an agent's shop" => [$kind, true];
        }
    }

    /** A spin's process may die before any statement of it: whichever, the prize is given once or its cost comes back once. */
    #[DataProvider('prizes')]
    public function testASpinCutShortAtAnyMomentIsGivenOnceOrGivenBackOnce(RewardKind $kind, bool $agents): void
    {
        $bot = $agents ? $this->agentBot(traffic: 100_000) : null;
        CurrentBot::run($bot ?? CurrentBot::get(), function () use ($kind, $bot): void {
            WheelPrize::query()->delete();
            $this->wheelOn(['wheel_cost' => 5000]);
            $plan = $this->plan(['traffic_gb' => 7], $this->server);
            $this->wheelPrize('جایزه', ['kind' => $kind] + match ($kind) {
                RewardKind::Plan => ['amount' => null, 'plan_id' => $plan->id],
                RewardKind::Wallet => ['amount' => '20000'],
                default => ['amount' => '5'],
            });
            $came = [];
            for ($moment = 1; ; $moment++) {
                $player = $this->wallet($this->customer(['telegram_id' => 50_000 + $moment, 'username' => "player{$moment}"]), self::COST);
                $service = $this->running($player, "player_{$moment}");
                $end = $service->expires_at?->getTimestamp() ?? 0;
                [$clients, $pool] = [count(FakeProvider::$created), $bot?->trafficBalance()];

                if (!$this->cutBefore($moment, fn() => $this->service(LuckyWheel::class)->spin($player))) {
                    break;
                }
                $this->longAfter();

                $spin = WheelSpin::query()->where('user_id', $player->id)->first();
                $given = $spin?->state() === PrizeState::Given;
                $when = "cut before statement {$moment}";
                self::assertNotSame(PrizeState::Unsure, $spin?->state(), $when);
                $client = FakeProvider::$clients[$this->server->id][$service->remote_name];
                self::assertSame([
                    'balance' => $given ? ($kind === RewardKind::Wallet ? '20000.00' : '0.00') : self::COST,
                    'quota' => ($given && $kind === RewardKind::Traffic ? 35 : 30) * self::GB,
                    'end' => $end + ($given && $kind === RewardKind::Days ? 5 * 86_400 : 0),
                    'services' => $given && $kind === RewardKind::Plan ? 2 : 1,
                    'made' => $given && $kind === RewardKind::Plan ? 1 : 0,
                    'pool' => $pool === null ? null : $pool - ($given ? ['traffic' => 5, 'plan' => 7][$kind->value] ?? 0 : 0) * self::GB,
                ], [
                    'balance' => $player->balance(),
                    'quota' => $client->totalBytes,
                    'end' => $client->expiry->deadline()?->getTimestamp(),
                    'services' => Subscription::query()->where('user_id', $player->id)->count(),
                    'made' => count(FakeProvider::$created) - $clients,
                    'pool' => $bot?->trafficBalance(),
                ], $when);
                $this->assertNothingKept();
                $came[$spin?->state()->value ?? 'none'] = true;
            }
            self::assertArrayHasKey('none', $came, 'cut before the spin was made');
            self::assertArrayHasKey('given', $came);
            self::assertSame($kind->onService(), isset($came['not_given']), 'only what goes to a panel may be known not to have');
        });
    }

    /** So may one whose panel refused the prize, while it gives back what was spent on it. */
    public function testAPrizeThePanelRefusedCutShortAtAnyMomentGivesTheCostAndTheAgentsTrafficBackOnce(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, function () use ($bot): void {
            $this->wheelOn(['wheel_cost' => 5000]);
            $this->wheelPrize('۵ گیگ', ['kind' => RewardKind::Traffic, 'amount' => '5']);
            FakeProvider::$refusing = [$this->server->id => ['updateClient']];
            for ($moment = 1; ; $moment++) {
                $player = $this->wallet($this->customer(['telegram_id' => 50_000 + $moment, 'username' => "player{$moment}"]), self::COST);
                $this->running($player, "player_{$moment}");
                $cut = $this->cutBefore($moment, fn() => $this->service(LuckyWheel::class)->spin($player));
                $this->longAfter();

                self::assertContains(WheelSpin::query()->where('user_id', $player->id)->first()?->state(), [null, PrizeState::NotGiven], "cut before statement {$moment}");
                self::assertSame([self::COST, 100 * self::GB], [$player->balance(), $bot->trafficBalance()], "cut before statement {$moment}");
                $this->assertNothingKept();
                if (!$cut) {
                    break;
                }
            }
        });
    }

    #[TestWith([RewardKind::Traffic])]
    #[TestWith([RewardKind::Wallet])]
    #[TestWith([RewardKind::Plan])]
    public function testADrawCutShortAtAnyMomentLeavesNoWinnerUnsure(RewardKind $kind): void
    {
        $this->entries();
        $plan = $this->plan(['traffic_gb' => 7], $this->server);
        $this->lotteryOn(['lottery_prize' => $kind->value, 'lottery_wallet' => '20000', 'lottery_traffic_gb' => '5', 'lottery_plan_id' => $plan->id, 'lottery_winners' => 1]);
        // How many times it was given, in all: what the panel and the wallets hold more of.
        $given = fn(): int => match ($kind) {
            RewardKind::Traffic => intdiv((int) array_sum(array_map(static fn(ClientInfo $client): int => $client->totalBytes - 30 * self::GB, FakeProvider::$clients[$this->server->id])), 5 * self::GB),
            RewardKind::Wallet => intdiv((int) User::query()->get()->sum(static fn(User $user): float => (float) $user->balance()) - (int) self::COST, 20_000),
            default => count(FakeProvider::$created),
        };
        $tonight = now();
        $stood = [];
        for ($moment = 1; ; $moment++) {
            Carbon::setTestNow($tonight);
            LotteryWinner::query()->delete();
            LotteryDraw::query()->delete();
            // The same night again: a service the last process died holding is free.
            Subscription::query()->toBase()->update(Lease::FREE);
            $before = $given();
            if (!$this->cutBefore($moment, fn() => $this->service(Lottery::class)->drawIfDue())) {
                break;
            }
            $this->longAfter();

            $state = LotteryWinner::query()->first()?->state();
            self::assertNotSame(PrizeState::Unsure, $state, "cut before statement {$moment}");
            self::assertSame($state === PrizeState::Given ? 1 : 0, $given() - $before, "cut before statement {$moment}");
            $this->assertNothingKept();
            $stood[$state->value ?? 'none'] = true;
        }
        self::assertArrayHasKey('given', $stood);
    }

    public function testAWinOfTomanFinishedLaterIsToldAsAnyWin(): void
    {
        $this->winsInstead(['kind' => RewardKind::Wallet, 'amount' => '20000']);
        $this->cutAfterTheSpin();
        self::assertSame(['0.00', PrizeState::Unsure, WheelRefusal::TooSoon], [$this->ali->balance(), WheelSpin::query()->sole()->state(), $this->refusal()]);

        $this->longAfter();

        self::assertSame(['20000.00', PrizeState::Given], [$this->ali->balance(), WheelSpin::query()->sole()->state()]);
        $won = Notification::query()->where('user_id', $this->ali->id)->sole();
        self::assertSame(NoticeType::WheelWon, $won->type);
        self::assertStringContainsString('۲۰٬۰۰۰ تومان به کیف پول شما اضافه شد', $won->text);
        self::assertSame(1, $this->reports('جایزه گردونه شانس با تاخیر داده شد'));
    }

    public function testAFreeServiceNoServerCanMakeByThenGivesTheSpinsCostBack(): void
    {
        $plan = $this->plan([], $this->server);
        $this->winsInstead(['kind' => RewardKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);
        $this->cutAfterTheSpin();
        $plan->servers()->delete();

        $this->longAfter();

        $spin = WheelSpin::query()->sole();
        self::assertSame([self::COST, PrizeState::NotGiven, 0], [$this->ali->balance(), $spin->state(), Order::query()->count()]);
        self::assertSame([self::text(BotText::WheelFailed, ['prize' => 'جایزه', 'reason' => $spin->outcome, 'refund' => self::text(BotText::WheelRefunded)])], $this->notices($this->ali));
        self::assertNull($this->service(LuckyWheel::class)->nextSpinAt($this->ali), 'their turn again');
    }

    /** Stalled at its first word after the spin, so long that the task took it for dead and finished the prize. */
    #[TestWith([RewardKind::Wallet])]
    #[TestWith([RewardKind::Plan])]
    public function testAProcessThatWakesAfterItsPrizeWasFinishedGivesNoSecond(RewardKind $kind): void
    {
        $this->winsInstead(['kind' => $kind, 'amount' => '20000', 'plan_id' => $kind === RewardKind::Plan ? $this->plan([], $this->server)->id : null]);
        $stalled = false;
        $this->db()->beforeExecuting(function () use (&$stalled): void {
            if (!$stalled && $this->db()->transactionLevel() === 1 && $this->owed()) {
                $stalled = true;
                $this->longAfter();
            }
        });

        $spun = $this->service(LuckyWheel::class)->spin($this->ali);

        self::assertTrue($stalled);
        self::assertSame($kind, $spun->given?->reward->kind, 'said as it came to');
        self::assertSame([$kind === RewardKind::Wallet ? '20000.00' : '0.00', $kind === RewardKind::Plan ? 1 : 0], [$this->ali->balance(), count(FakeProvider::$created)]);
        self::assertSame(PrizeState::Given, WheelSpin::query()->sole()->state());
        $this->assertNothingKept();
    }

    public function testAnotherChangeOfTheServiceFirstRecordsThePrizeThePanelTook(): void
    {
        $this->silent(took: true);
        $this->service(LuckyWheel::class)->spin($this->ali);
        $this->answersAgain();

        $this->service(ProvisioningService::class)->grant($this->service->refresh(), 0, 3 * self::GB);
        self::assertSame(38 * self::GB, $this->quota(), 'on top of the prize');
        $this->service(GiveGiftsTask::class)->run();

        self::assertSame([PrizeState::Given, 38 * self::GB], [WheelSpin::query()->sole()->state(), $this->service->refresh()->traffic_limit_bytes]);
    }

    public function testTheSameAmountAddedBySupportIsNotTakenForAPrizeThePanelNeverGot(): void
    {
        $this->silent(took: false);
        $this->service(LuckyWheel::class)->spin($this->ali);
        $this->answersAgain();

        $this->service(ProvisioningService::class)->grant($this->service->refresh(), 0, 5 * self::GB);
        $this->service(GiveGiftsTask::class)->run();

        self::assertSame([PrizeState::NotGiven, 35 * self::GB], [WheelSpin::query()->sole()->state(), $this->quota()], 'the five there are support\'s');
    }

    public function testAnAgentsTrafficGoesWithThePrizeAndComesBackOnlyOnceItIsKnownNotGiven(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, function () use ($bot): void {
            $reza = $this->agentsWinner();

            $this->silent(took: false);
            $this->service(LuckyWheel::class)->spin($reza);
            self::assertSame(95 * self::GB, $bot->trafficBalance(), 'the panel may have it');
            $this->answersAgain();
            $this->service(GiveGiftsTask::class)->run();
            self::assertSame(100 * self::GB, $bot->trafficBalance(), 'it has not: given back');

            $this->silent(took: true);
            $this->service(LuckyWheel::class)->spin($reza);
            $this->answersAgain();
            $this->service(GiveGiftsTask::class)->run();
            self::assertSame(95 * self::GB, $bot->trafficBalance());
        });
    }

    public function testAnAgentsTrafficDrawnByAProcessThatDiedAtOnceComesBack(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, function () use ($bot): void {
            $reza = $this->agentsWinner();
            $process = new \ArrayObject(['dead' => false]);
            $this->db()->beforeExecuting(static function () use ($process): void {
                if ($process['dead']) {
                    throw new \RuntimeException('the process died');
                }
            });
            // Dead right after the pool's line was written.
            $drawn = static function (QueryExecuted $query) use ($process): void {
                $process['dead'] = $process['dead'] || str_starts_with($query->sql, 'insert into ' . self::sqlTable('traffic_transactions'));
            };
            $this->whileListening(QueryExecuted::class, $drawn, function () use ($reza): void {
                try {
                    $this->service(LuckyWheel::class)->spin($reza);
                } catch (\RuntimeException) {
                    // Its last breath.
                }
            });
            self::assertTrue($process['dead'], 'nothing was cut short');
            $process['dead'] = false;

            Carbon::setTestNow(now()->addSeconds(ProvisioningService::LONGEST_SILENCE));
            $this->service(GiveGiftsTask::class)->run();
            self::assertSame([PrizeState::NotGiven, 100 * self::GB], [WheelSpin::query()->sole()->state(), $bot->trafficBalance()]);
        });
    }

    public function testAnAgentsTrafficComesBackOnceWhenAStalledProcessWakesAfterItsPrizeWasSettled(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, function () use ($bot): void {
            $reza = $this->agentsWinner();
            // Stalled as it takes the service, so long that the task takes it for dead, settles the prize and gives back.
            $stalled = false;
            $this->db()->beforeExecuting(function (string $query) use (&$stalled): void {
                if (!$stalled && str_starts_with($query, 'update ' . self::sqlTable('subscriptions')) && $this->db()->table('kept_gifts')->where('details', 'like', '%"pool"%')->exists()) {
                    $stalled = true;
                    Carbon::setTestNow(now()->addSeconds(ProvisioningService::LONGEST_SILENCE + 1));
                    $this->service(GiveGiftsTask::class)->run();
                }
            });

            $this->service(LuckyWheel::class)->spin($reza);

            self::assertTrue($stalled);
            self::assertSame([], FakeProvider::$updated, 'nothing sent once it was settled');
            self::assertSame([PrizeState::NotGiven, 100 * self::GB], [WheelSpin::query()->sole()->state(), $bot->trafficBalance()], 'back once, not twice');
            $this->assertNothingKept();
        });
    }

    public function testAPanelThatWasSilentForLongIsAskedOnlyAWhileAfterItFellSilent(): void
    {
        FakeProvider::$onCall = static function (int $server, string $call): void {
            if ($call === 'updateClient') {
                // Sixteen minutes at it before the shop gave up.
                Carbon::setTestNow(now()->addMinutes(16));
                throw new ConnectionException(ConnectionFailure::Timeout, 'Operation timed out');
            }
        };
        $this->service(LuckyWheel::class)->spin($this->ali);
        FakeProvider::$onCall = null;
        $this->server->refresh()->forceFill(['last_error' => null])->save();

        Carbon::setTestNow(now()->addMinutes(4));
        $this->service(GiveGiftsTask::class)->run();
        self::assertSame(PrizeState::Unsure, WheelSpin::query()->sole()->state(), 'the panel may be at it still');

        Carbon::setTestNow(now()->addMinute());
        $this->service(GiveGiftsTask::class)->run();
        self::assertSame(PrizeState::NotGiven, WheelSpin::query()->sole()->state());
    }

    public function testAnotherShopsRunLeavesAPrizeToItsOwn(): void
    {
        $this->silent(took: true);
        $this->service(LuckyWheel::class)->spin($this->ali);
        $this->answersAgain();

        CurrentBot::run($this->agentBot(), fn() => $this->service(GiveGiftsTask::class)->run());
        self::assertSame(PrizeState::Unsure, WheelSpin::query()->sole()->state());

        $this->service(GiveGiftsTask::class)->run();
        self::assertSame(PrizeState::Given, WheelSpin::query()->sole()->state());
    }

    #[DataProvider('silences')]
    public function testAWinnerWhosePanelSaidNothingStandsAndNobodyIsDrawnInTheirPlace(string $how): void
    {
        $this->silent(took: true, how: $how);
        $winner = $this->drawnAmongTwo();

        self::assertSame(PrizeState::Unsure, $winner->state());
        self::assertSame(1, $this->given(), 'one of the two has it, not both');
        self::assertStringContainsString('هنوز معلوم نیست جایزه‌اش رسیده باشد', ReportMessage::query()->latest('id')->firstOrFail()->text);
        self::assertSame([self::text(BotText::LotteryUnsure, ['draw_prize' => '۵ گیگابایت حجم'])], $this->notices($winner->user));

        $this->answersAgain();
        $this->service(GiveGiftsTask::class)->run();

        self::assertSame([PrizeState::Given, '۵ گیگابایت حجم'], [$winner->refresh()->state(), $winner->outcome]);
        self::assertSame([1, 1], [LotteryWinner::query()->count(), $this->given()]);
        self::assertCount(2, $this->notices($winner->user));
        $this->assertNothingKept();
    }

    public function testAWinnerFoundWithoutThePrizeIsLeftToSupport(): void
    {
        $this->silent(took: false);
        $winner = $this->drawnAmongTwo();
        self::assertSame([PrizeState::Unsure, 0], [$winner->state(), $this->given()]);

        $this->answersAgain();
        $this->service(GiveGiftsTask::class)->run();

        self::assertSame([PrizeState::NotGiven, 0], [$winner->refresh()->state(), $this->given()]);
        self::assertSame(self::text(BotText::LotteryNotAdded, ['draw_prize' => '۵ گیگابایت حجم']), $this->notices($winner->user)[1] ?? null);
        self::assertSame([], $this->service(LotteryBoard::class)->for($this->ali)['last_draw']['winners'] ?? null, 'no winner the customers read of');
        self::assertSame(1, $this->reports('جایزه قرعه‌کشی شبانه نرسیده بود'));
    }

    public function testAWinnerThePanelCertainlyDidNothingForIsReplaced(): void
    {
        $down = true;
        FakeProvider::$onCall = static function (int $server, string $call) use (&$down): void {
            if ($down && $call === 'updateClient') {
                $down = false;
                throw new ConnectionException(ConnectionFailure::Refused, 'Connection refused');
            }
        };

        $winner = $this->drawnAmongTwo();

        self::assertSame([PrizeState::Given, 1, 1], [$winner->state(), $this->given(), LotteryWinner::query()->count()], 'the other one won it');
        $this->assertNothingKept();
    }

    public function testADrawWhoseProcessDiedKeepsTheWinnerInHand(): void
    {
        $this->entries();
        $this->dies(fn() => $this->service(Lottery::class)->drawIfDue(), afterPanel: true);

        $winner = LotteryWinner::query()->sole();
        self::assertSame([PrizeState::Unsure, 1], [$winner->state(), $this->given()], 'who has it is on record');
        self::assertNull($this->service(Lottery::class)->drawIfDue(), 'the night is not drawn again');

        Carbon::setTestNow(now()->addSeconds(ProvisioningService::LONGEST_SILENCE));
        $this->service(GiveGiftsTask::class)->run();
        self::assertSame([PrizeState::Given, 1], [$winner->refresh()->state(), $this->given()]);
    }

    #[DataProvider('silences')]
    public function testAServiceAGrantCouldNotSayWasGivenIsCountedOnceItIsFoundThere(string $how): void
    {
        $this->silent(took: true, how: $how);
        $part = $this->granted();
        self::assertSame([0, 1], [$part->granted, $part->failed]);
        self::assertStringContainsString('شاید زمان یا حجم اضافه شده باشد', (string) $part->last_failure);
        self::assertSame([], $this->notices($this->ali));

        $this->answersAgain();
        $this->service(GrantsTask::class)->run();

        self::assertSame([1, 0, null], [$part->refresh()->granted, $part->failed, $part->last_failure]);
        self::assertSame([35 * self::GB, 35 * self::GB], [$this->quota(), $this->service->refresh()->traffic_limit_bytes], 'once');
        self::assertCount(1, $this->notices($this->ali), 'and its customer told');
        $this->assertNothingKept();
    }

    public function testAServiceAGrantNeverReachedStaysFailedAndNamed(): void
    {
        $this->silent(took: false);
        $part = $this->granted();
        $this->answersAgain();
        $this->service(GrantsTask::class)->run();

        self::assertSame([0, 1, 30 * self::GB], [$part->refresh()->granted, $part->failed, $this->quota()]);
        self::assertStringStartsWith('سرویس ali_1: زمان یا حجم به این سرویس اضافه نشد', (string) $part->last_failure);
        self::assertSame([], $this->notices($this->ali));
        $this->assertNothingKept();
    }

    /** @return iterable<string, array{bool, int, int, int}> Whether the panel took it, then the quota in GB and what is counted: given, failed */
    public static function deaths(): iterable
    {
        yield 'after the panel took it' => [true, 35, 1, 0];
        yield 'before the panel got it' => [false, 30, 0, 1];
    }

    #[DataProvider('deaths')]
    public function testAGrantWhoseProcessDiedWithAServiceInHandLeavesNoneUncounted(bool $took, int $quota, int $given, int $failed): void
    {
        $part = $this->grant();
        $this->dies(fn() => $this->service(GrantsTask::class)->run(), afterPanel: $took);
        self::assertSame([0, 0], [$part->refresh()->granted, $part->failed]);

        Carbon::setTestNow(now()->addSeconds(ProvisioningService::LONGEST_SILENCE));
        $this->service(GrantsTask::class)->run();

        self::assertSame([$given, $failed, $part->total], [$part->refresh()->granted, $part->failed, $part->granted + $part->skipped + $part->failed], 'every service counted');
        self::assertSame($quota * self::GB, $this->quota());
        self::assertSame($failed === 0, $part->last_failure === null);
        self::assertCount($given, $this->notices($this->ali));
        $this->assertNothingKept();
    }

    public function testAServiceSettledWhileItsWorkerSleptIsCountedAndItsCustomerToldOnce(): void
    {
        $sara = $this->customer(['telegram_id' => 2002, 'username' => 'sara']);
        $this->running($sara, 'sara_1');
        $part = $this->grant();
        // Asleep once the panel took Ali's: the task finds it there, counts it, and gives Sara hers.
        $slept = $this->asleepOn('updateClient', fn() => $this->service(GrantsTask::class)->run());

        $this->service(Grants::class)->runPart($part);

        self::assertTrue($slept());
        self::assertSame([2, 0, 0, 2], [$part->refresh()->granted, $part->skipped, $part->failed, $part->total]);
        self::assertSame([1, 1], [count($this->notices($this->ali)), count($this->notices($sara))]);
        self::assertSame([2, 35 * self::GB], [$this->given(), $this->service->refresh()->traffic_limit_bytes]);
        $this->assertNothingKept();
    }

    /** The scheduler runs without its lock where it cannot make the file: two of its runs settle the same service. */
    public function testAServiceTwoRunsSettleAtOnceIsTakenFromTheFailedOnce(): void
    {
        $this->silent(took: true);
        $part = $this->granted();
        self::assertSame([0, 1], [$part->granted, $part->failed]);
        $this->answersAgain();
        $level = $this->db()->transactionLevel();
        $met = false;
        // The other run settles it once this one has its answer, before this one writes the part's numbers.
        $this->db()->beforeExecuting(function (string $query) use (&$met, $level): void {
            if (!$met && $this->db()->transactionLevel() > $level && str_starts_with($query, 'select * from ' . self::sqlTable('grant_parts'))) {
                $met = true;
                $this->service(GrantsTask::class)->run();
            }
        });

        $this->service(GrantsTask::class)->run();

        self::assertTrue($met);
        self::assertSame([1, 0, null], [$part->refresh()->granted, $part->failed, $part->last_failure]);
        self::assertCount(1, $this->notices($this->ali));
        $this->assertNothingKept();
    }

    public function testAServiceDeletedSinceIsPassedByOnceThoughTwoRunsSettleIt(): void
    {
        $part = $this->grant();
        $this->dies(fn() => $this->service(GrantsTask::class)->run(), afterPanel: false);
        $this->service->delete();
        Carbon::setTestNow(now()->addSeconds(ProvisioningService::LONGEST_SILENCE));
        $met = false;
        $this->db()->beforeExecuting(function (string $query) use (&$met): void {
            if (!$met && str_starts_with($query, 'select * from ' . self::sqlTable('subscriptions'))) {
                $met = true;
                $this->service(GrantsTask::class)->run();
            }
        });

        $this->service(GrantsTask::class)->run();

        self::assertTrue($met);
        self::assertSame([0, 1, 0], [$part->refresh()->granted, $part->skipped, $part->failed]);
        $this->assertNothingKept();
    }

    public function testAWinnerSettledWhileTheDrawSleptIsToldOnce(): void
    {
        $slept = $this->asleepOn('updateClient', fn() => $this->service(GiveGiftsTask::class)->run());

        $winner = $this->drawnAmongTwo();

        self::assertTrue($slept());
        self::assertSame([PrizeState::Given, 1], [$winner->state(), $this->given()]);
        self::assertSame([self::text(BotText::PrizeAdded, ['extra' => '۵ گیگابایت حجم', 'client' => $winner->subscription?->remote_name])], $this->notices($winner->user));
        $this->assertNothingKept();
    }

    /** Asleep once the free service was delivered, before the spin says so. */
    public function testAServiceWonIsSentOnceThoughItsSpinWasSettledMeanwhile(): void
    {
        $this->winsInstead(['kind' => RewardKind::Plan, 'plan_id' => $this->plan([], $this->server)->id]);
        $slept = false;
        $this->db()->beforeExecuting(function (string $query) use (&$slept): void {
            if (!$slept && str_starts_with($query, 'select * from ' . self::sqlTable('kept_gifts')) && Order::query()->where('status', OrderStatus::Fulfilled->value)->exists()) {
                $slept = true;
                $this->longAfter();
                $this->telegram()->reset();
            }
        });

        $spun = $this->service(LuckyWheel::class)->spin($this->ali);

        self::assertTrue($slept);
        self::assertSame([RewardKind::Plan, 1], [$spun->given?->reward->kind, count(FakeProvider::$created)]);
        self::assertSame([], $this->telegram()->calls(), 'sent by whoever settled the spin');
        $this->assertNothingKept();
    }

    /** A customer of the current agent's shop with a running service, the shop's wheel giving 5 GB. */
    private function agentsWinner(): User
    {
        $reza = $this->customer(['telegram_id' => 7003]);
        $this->running($reza, 'reza_1');
        $this->wheelOn();
        $this->wheelPrize('۵ گیگ', ['kind' => RewardKind::Traffic, 'amount' => '5']);

        return $reza;
    }

    /** A running service of 30 GB on the server, its panel mirroring it. */
    private function running(User $owner, string $name): Subscription
    {
        return $this->mirrored($this->subscription($owner, $this->plan([], $this->server), $this->server, $name, ['expires_at' => now()->addDays(20)]));
    }

    /**
     * The panel falls silent at the next change of a client: the change made there (`$took`) or not, its answer never
     * comes, and nor does any after it.
     */
    private function silent(bool $took, string $how = 'timeout'): void
    {
        $asked = false;
        FakeProvider::$onCall = static function (int $server, string $call, ?string $name = null) use (&$asked, $took): void {
            if ($asked) {
                throw new ConnectionException(ConnectionFailure::Timeout, 'Operation timed out');
            }
            if ($call !== 'updateClient') {
                return;
            }
            $asked = true;
            if (!$took) {
                throw new ConnectionException(ConnectionFailure::Timeout, 'Operation timed out');
            }
        };
        if ($took) {
            FakeProvider::$unanswered[$this->server->id] = ['updateClient'];
            FakeProvider::$silence = $how === '504' ? new UnexpectedResponseException(504, 'Gateway Time-out') : null;
        }
    }

    /** The panel answers again, some minutes later. */
    private function answersAgain(): void
    {
        FakeProvider::$onCall = null;
        FakeProvider::$unanswered = [];
        Carbon::setTestNow(now()->addMinutes(Server::BACKOFF_MINUTES + 1));
    }

    /**
     * `$work` in a process that dies as its change goes to the panel: before the panel gets it, or once it took it
     * (`$afterPanel`). Nothing of it reaches the database from then on.
     *
     * @param \Closure(): mixed $work
     */
    private function dies(\Closure $work, bool $afterPanel): void
    {
        /** @var \ArrayObject<string, bool> $process */
        $process = new \ArrayObject(['dead' => false, 'cut' => false]);
        $die = static fn() => throw new \RuntimeException('the process died');
        $this->db()->beforeExecuting(static function () use ($process, $die): void {
            if ($process['dead']) {
                $die();
            }
        });
        FakeProvider::$onCall = static function (int $server, string $call) use ($process, $afterPanel, $die): void {
            if ($call === 'updateClient') {
                $process['dead'] = $process['cut'] = true;
                if (!$afterPanel) {
                    $die();
                }
            }
        };
        try {
            $work();
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        } finally {
            $process['dead'] = false;
            FakeProvider::$onCall = null;
        }
        self::assertTrue($process['cut'], 'Nothing was cut short.');
    }

    /**
     * `$work` in a process that dies before its `$statement`-th word to the database: nothing of it reaches the database
     * from then on, nor the panel. False when it ended before that.
     *
     * @param \Closure(): mixed $work
     */
    private function cutBefore(int $statement, \Closure $work): bool
    {
        /** @var \ArrayObject<string, int|bool> $process */
        $process = new \ArrayObject(['at' => 0, 'over' => false]);
        $die = static fn() => throw new \RuntimeException('the process died');
        $this->db()->beforeExecuting(static function () use ($process, $statement, $die): void {
            if (!$process['over'] && ++$process['at'] >= $statement) {
                $die();
            }
        });
        FakeProvider::$onCall = static function () use ($process, $statement, $die): void {
            if ($process['at'] >= $statement) {
                $die();
            }
        };
        try {
            $work();
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        } finally {
            $process['over'] = true;
            FakeProvider::$onCall = null;
        }

        return $process['at'] >= $statement;
    }

    /**
     * The wheel gives this alone.
     *
     * @param array<string, mixed> $prize
     */
    private function winsInstead(array $prize): void
    {
        WheelPrize::query()->delete();
        $this->wheelPrize('جایزه', $prize);
    }

    /** Ali's spin, its process dead the moment it was made. */
    private function cutAfterTheSpin(): void
    {
        /** @var \ArrayObject<string, bool> $process */
        $process = new \ArrayObject(['dead' => false, 'over' => false]);
        $this->db()->beforeExecuting(function () use ($process): void {
            if ($process['over']) {
                return;
            }
            $process['dead'] = $process['dead'] || ($this->db()->transactionLevel() === 1 && $this->owed());
            if ($process['dead']) {
                throw new \RuntimeException('the process died');
            }
        });
        try {
            $this->service(LuckyWheel::class)->spin($this->ali);
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        }
        $process['over'] = true;
        self::assertTrue($process['dead'], 'nothing was cut short');
    }

    /** Whether a prize is owed, asked beside the queries the test listens to. */
    private function owed(): bool
    {
        return $this->db()->getPdo()->query('SELECT COUNT(*) FROM ' . self::sqlTable('kept_gifts'))->fetchColumn() > 0;
    }

    /** What a dead process left is taken up: its deliveries, then its prizes. */
    private function longAfter(): void
    {
        Carbon::setTestNow(now()->addSeconds(ProvisioningService::LONGEST_SILENCE + 60));
        $this->service(ResumeDeliveriesTask::class)->run();
        $this->service(GiveGiftsTask::class)->run();
    }

    /** Ali and Sara each with an order paid today, and a prize of 5 GB for one winner. */
    private function entries(): void
    {
        $sara = $this->customer(['telegram_id' => 2002, 'username' => 'sara']);
        $this->running($sara, 'sara_1');
        foreach ([$this->ali, $sara] as $buyer) {
            $order = $this->purchaseOrder($buyer, $this->plan(['price' => '120000.00'], $this->server), $this->server, ['status' => OrderStatus::Fulfilled, 'fulfilled_at' => now()->subHours(10)]);
            $this->cardPayment($order, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()->subHours(10)]);
        }
        $this->lotteryOn(['lottery_prize' => 'traffic', 'lottery_traffic_gb' => '5', 'lottery_winners' => 1]);
    }

    /** Tonight's draw among the two: its one winner. */
    private function drawnAmongTwo(): LotteryWinner
    {
        $this->entries();
        self::assertNotNull($this->service(Lottery::class)->drawIfDue());

        return LotteryWinner::query()->with('user')->sole();
    }

    /** How many of the panel's clients have the 5 GB. */
    private function given(): int
    {
        return count(array_filter(FakeProvider::$clients[$this->server->id], static fn(ClientInfo $client): bool => $client->totalBytes === 35 * self::GB));
    }

    /** A grant of 5 GB to the server's services: Ali's. */
    private function grant(): GrantPart
    {
        return $this->service(Grants::class)->startOn($this->server, ['days' => '', 'traffic_gb' => '5', 'notify' => true], Actor::system());
    }

    private function granted(): GrantPart
    {
        $part = $this->grant();
        $this->service(GrantsTask::class)->run();

        return $part->refresh();
    }

    /** The quota of Ali's client on the panel. */
    private function quota(): int
    {
        return FakeProvider::$clients[$this->server->id]['ali_1']->totalBytes;
    }

    private function refusal(): ?WheelRefusal
    {
        try {
            $this->service(LuckyWheel::class)->spin($this->ali);
        } catch (WheelRefusedException $e) {
            return $e->reason;
        }

        return null;
    }

    /** @return list<string> */
    private function notices(User $user): array
    {
        return array_values(Notification::query()->where('user_id', $user->id)->orderBy('id')->pluck('text')->all());
    }

    private function reports(string $words): int
    {
        return ReportMessage::query()->where('text', 'like', "%{$words}%")->count();
    }

    private function assertNothingKept(): void
    {
        self::assertSame(0, $this->db()->table('kept_gifts')->count(), 'every gift settled');
    }
}
