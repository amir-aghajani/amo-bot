<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Scheduling\Scheduler;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Models\LotteryDraw;
use App\Modules\Rewards\Models\LotteryWinner;
use App\Modules\Rewards\Services\Lottery;
use App\Modules\Rewards\Services\LotteryBoard;
use App\Modules\Rewards\Support\WeightedDraw;
use App\Modules\Rewards\Tasks\NightlyDrawTask;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Support\LocalTime;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * The nightly draw: due once a day from the shop's time to the end of that day — a time late in it past midnight until
 * an hour or its task's interval after it (and a few minutes' slack), at the jump for one a spring-forward skips, once
 * for one a fall-back repeats, never for a day before one drawn —, entries paid since the draw before it — the hour
 * moved earlier or later entering none twice and skipping none — (per order or per buyer), never admins, banned
 * customers or (optionally) agents; distinct weighted winners given the prize (one who cannot be given it passed over),
 * told and reported; a draw without entries tells nobody.
 */
final class NightlyDrawTest extends DatabaseTestCase
{
    private Server $server;
    private Plan $plan;
    private User $ali;
    private User $sara;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutQr();
        $this->telegram();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(['price' => '120000.00'], $this->server);
        $this->ali = $this->customer(['username' => 'ali']);
        $this->sara = $this->customer(['telegram_id' => 2002, 'username' => 'sara']);
        $this->lotteryOn();
        self::clockShows('2026-10-10 22:30:00');
    }

    public function testNothingIsDrawnBeforeTheHourNorWhileSwitchedOff(): void
    {
        $this->entry($this->ali, '2026-10-10 12:00:00');

        self::clockShows('2026-10-10 21:59:00');
        self::assertNull($this->draw());

        self::clockShows('2026-10-10 22:30:00');
        $this->lotteryOn(['lottery_enabled' => false]);
        self::assertNull($this->draw());
        self::assertSame(0, LotteryDraw::query()->count());
    }

    public function testTheDrawIsDueFromTheMinuteSet(): void
    {
        $this->entry($this->ali, '2026-10-10 12:00:00');
        $this->lotteryOn(['lottery_time' => '22:45']);

        self::clockShows('2026-10-10 22:44:00');
        self::assertNull($this->draw(), 'a minute before it');
        self::clockShows('2026-10-10 22:45:00');
        self::assertSame('2026-10-10', ($this->draw() ?? self::fail('due from its minute'))->day);
    }

    public function testADrawLateInTheDayIsMadeByTheFirstRunAfterItPastMidnight(): void
    {
        $this->lotteryOn(['lottery_time' => '23:55']);
        $this->entry($this->ali, '2026-10-10 12:00:00');
        // The task looks every 10 minutes from 00:00: its last run of a day is at 23:50, its next at midnight.
        self::assertSame(self::shopTime('2026-10-10 23:50:00')->getTimestamp(), Scheduler::slot(self::shopTime('2026-10-10 23:59:59')->getTimestamp(), 0, Lottery::CHECK_MINUTES, LocalTime::zone()));

        self::clockShows('2026-10-10 23:50:00');
        self::assertNull($this->draw(), 'five minutes before it');
        self::clockShows('2026-10-11 00:00:00');
        self::assertSame('2026-10-10', ($this->draw() ?? self::fail('due at the first run after it'))->day, "the 10th's draw, past midnight");
        self::clockShows('2026-10-11 00:10:00');
        self::assertNull($this->draw(), 'once');

        // The next night, the 11th's: the 10th's draw, made on the 11th, takes nothing from it.
        $this->entry($this->sara, '2026-10-11 12:00:00');
        self::clockShows('2026-10-11 23:50:00');
        self::assertNull($this->draw());
        self::clockShows('2026-10-12 00:00:00');
        $next = $this->draw() ?? self::fail("the 11th's draw was due");
        self::assertSame(['2026-10-11', [$this->sara->id]], [$next->day, $next->winners()->pluck('user_id')->all()]);
    }

    public function testTodaysDrawIsMadeHoursLateButTheDayBeforesOnlyAnHourOrTheTasksIntervalPastMidnight(): void
    {
        // Switched on at 15:00, or the scheduler back after a stop: today's 10:00 draw is still made.
        $this->lotteryOn(['lottery_time' => '10:00']);
        self::clockShows('2026-10-10 15:00:00');
        self::assertSame('2026-10-10', ($this->draw() ?? self::fail('the same day, hours late: due'))->day);
        self::clockShows('2026-10-11 09:59:00');
        self::assertNull($this->draw(), "the next morning before its time: the 10th's drawn, the 11th's to come");

        // A time late in the day, past midnight: an hour after it and five minutes' slack, to the minute, and no later.
        $this->lotteryOn(['lottery_time' => '23:30']);
        self::clockShows('2026-10-12 00:36:00');
        self::assertNull($this->draw(), "the 11th's 23:30, an hour and six minutes ago: not drawn late");
        self::clockShows('2026-10-13 00:35:59');
        self::assertSame('2026-10-12', ($this->draw() ?? self::fail("the 12th's 23:30, an hour and five minutes ago to the minute: due"))->day);

        // Looked at every two hours, the day before's stays due as long.
        $this->service(Settings::class)->set('schedule.nightly_draw.minutes', 120, Bot::MAIN);
        self::clockShows('2026-10-14 01:35:00');
        self::assertSame('2026-10-13', ($this->draw() ?? self::fail('two hours after it, and the slack'))->day);
        self::clockShows('2026-10-15 01:36:00');
        self::assertNull($this->draw());
    }

    public function testATimeMovedLateJustAfterMidnightNeverGoesBackToTheDayBeforeOneDrawn(): void
    {
        $this->lotteryOn(['lottery_time' => '00:10']);
        self::clockShows('2026-10-11 00:10:00');
        self::assertSame('2026-10-11', ($this->draw() ?? self::fail("the 11th's, at its time"))->day);

        // Moved to 23:55 at 00:20: the 10th's 23:55 came 25 minutes ago — due by the clock, but a later day is drawn.
        $this->lotteryOn(['lottery_time' => '23:55']);
        self::clockShows('2026-10-11 00:20:00');
        self::assertSame('2026-10-10', $this->lottery()->due()['day'] ?? null);
        self::assertNull($this->draw(), 'never back to the 10th');
        self::assertSame(['2026-10-11'], LotteryDraw::query()->pluck('day')->all());
        $board = $this->service(LotteryBoard::class)->for($this->ali) ?? self::fail('the draw is on');
        self::assertSame('2026-10-12T20:25:00+00:00', $board['next_draw_at'], "the board says the next to come, the 12th's 23:55 — never the 10th's, gone");
    }

    public function testOnTehransClockChangesOfOldEachDayIsDrawnOnce(): void
    {
        // 22 March 2021: at 00:00 the clock went to 01:00. A draw at 00:30 is due at the jump.
        $this->lotteryOn(['lottery_time' => '00:30']);
        Carbon::setTestNow('2021-03-21 20:29:00');
        self::assertSame('2021-03-21', ($this->draw() ?? self::fail("23:59 on the 21st: the 21st's, late"))->day);
        self::assertNull($this->draw());
        Carbon::setTestNow('2021-03-21 20:30:00');
        self::assertSame('2021-03-22', ($this->draw() ?? self::fail('01:00 on the 22nd: due'))->day);

        // 21 September 2021: at midnight the clock went back to 23:00, so 23:00 to 23:59 came twice. A draw at 23:05
        // is made at the first 23:10, and not again at the second.
        $this->lotteryOn(['lottery_time' => '23:05']);
        Carbon::setTestNow('2021-09-21 18:40:00');
        self::assertSame('2021-09-21', ($this->draw() ?? self::fail('the first 23:10: due'))->day);
        Carbon::setTestNow('2021-09-21 19:40:00');
        self::assertNull($this->draw(), 'the second 23:10');

        // 21 September 2022, the same night: a draw at 23:55, past both 23:50s, is made at midnight, for the 21st.
        $this->lotteryOn(['lottery_time' => '23:55']);
        foreach (['19:20' => 'the first 23:50', '19:30' => '23:00 again', '20:20' => 'the second 23:50'] as $utc => $said) {
            Carbon::setTestNow("2022-09-21 {$utc}:00");
            self::assertNull($this->draw(), $said);
        }
        Carbon::setTestNow('2022-09-21 20:30:00');
        self::assertSame('2022-09-21', ($this->draw() ?? self::fail('00:00 on the 22nd: due'))->day);
        Carbon::setTestNow('2022-09-21 20:40:00');
        self::assertNull($this->draw(), 'once');
        self::assertSame(['2021-03-21', '2021-03-22', '2021-09-21', '2022-09-21'], LotteryDraw::query()->orderBy('id')->pluck('day')->all());
    }

    public function testADayIsDrawnOnceHoweverManyRunsAsk(): void
    {
        $this->entry($this->ali, '2026-10-10 12:00:00');

        $draw = $this->draw() ?? self::fail('the draw was due');
        self::assertSame(['2026-10-10', 1], [$draw->day, $draw->entries]);
        self::assertNull($this->draw(), 'drawn already');
        $this->service(NightlyDrawTask::class)->run();
        self::assertSame(1, LotteryDraw::query()->count());
        self::assertSame(1, LotteryWinner::query()->count());

        self::clockShows('2026-10-11 22:00:00');
        self::assertNotNull($this->draw(), 'the next day draws again');
    }

    public function testTwoRunsAtOnceDrawOnce(): void
    {
        $this->entry($this->ali, '2026-10-10 12:00:00');

        // Another run inserts the day's draw between this one's look and its insert: the row's unique index decides.
        $drawn = $this->whileListening(
            'eloquent.creating: ' . LotteryDraw::class,
            static fn(LotteryDraw $draw) => LotteryDraw::query()->insert(['bot_id' => 1, 'day' => $draw->day, 'entries' => 0, 'prize_kind' => 'wallet', 'created_at' => now()]),
            fn() => $this->draw(),
        );

        self::assertNull($drawn);
        self::assertSame(1, LotteryDraw::query()->count());
        self::assertSame(0, LotteryWinner::query()->count(), 'nobody given anything twice');
    }

    public function testTheEntriesAreTheOrdersPaidInTheWindow(): void
    {
        $this->entry($this->ali, '2026-10-09 21:59:59');
        $this->entry($this->ali, '2026-10-09 22:00:00');
        $this->entry($this->sara, '2026-10-10 21:59:59');
        $this->entry($this->sara, '2026-10-10 22:10:00');
        $this->entry($this->sara, '2026-10-10 12:00:00', ['status' => OrderStatus::Refunded]);
        $this->entry($this->sara, '2026-10-10 12:00:00', ['amount' => '0', 'pricing' => OrderPricing::Gift]);
        $this->entry($this->sara, '2026-10-10 12:00:00', ['type' => OrderType::WalletTopUp, 'plan_id' => null, 'server_id' => null]);

        self::assertSame([$this->ali->id => 1, $this->sara->id => 1], $this->dayBefore(), 'within the window, paid and kept, a purchase at a price — a refund, a gift and a top-up are none');
    }

    public function testEachDrawCountsWhatWasPaidSinceTheOneBeforeWhereverTheHourMoved(): void
    {
        $reza = $this->customer(['telegram_id' => 3003, 'username' => 'reza']);
        $this->entry($this->ali, '2026-10-09 12:00:00');
        $this->entry($this->ali, '2026-10-10 21:00:00');
        $first = $this->draw() ?? self::fail('the draw was due');
        self::assertSame(1, $first->entries, "the shop's first: the day before it");

        // The time moved earlier, to 20:00: what the last draw counted is not counted again.
        $this->lotteryOn(['lottery_time' => '20:00']);
        $this->entry($this->sara, '2026-10-11 10:00:00');
        self::clockShows('2026-10-11 20:10:00');
        $second = $this->draw() ?? self::fail('due at 20');
        self::assertSame([[$this->sara->id], 1], [$second->winners()->pluck('user_id')->all(), $second->entries], "Ali's order of 21:00 entered last night's draw, not this one too");

        // Then later, to 23:00: what was paid between this one and 23:00 yesterday is not skipped.
        $this->lotteryOn(['lottery_time' => '23:00']);
        $this->entry($reza, '2026-10-11 21:00:00');
        self::clockShows('2026-10-12 23:05:00');
        $third = $this->draw() ?? self::fail('due at 23');
        self::assertSame([[$reza->id], 1], [$third->winners()->pluck('user_id')->all(), $third->entries]);
    }

    public function testAPaymentSettlingAsTheDrawIsMadeEntersTheNextOne(): void
    {
        $this->entry($this->ali, '2026-10-10 22:28:59');
        $this->entry($this->sara, '2026-10-10 22:29:30');

        self::assertSame(1, ($this->draw() ?? self::fail('the draw was due'))->entries, 'its window ends a minute before the draw');

        self::clockShows('2026-10-11 22:30:00');
        $next = $this->draw() ?? self::fail('the next day is due');
        self::assertSame([[$this->sara->id], 1], [$next->winners()->pluck('user_id')->all(), $next->entries], 'in the next window, never neither');
    }

    public function testAfterDrawsStoppedAWhileTheWindowReachesTwoDaysBack(): void
    {
        $this->entry($this->ali, '2026-10-10 12:00:00');
        self::assertNotNull($this->draw());
        $this->entry($this->ali, '2026-10-12 12:00:00');
        $this->entry($this->sara, '2026-10-19 12:00:00');

        self::clockShows('2026-10-20 22:30:00');
        $draw = $this->draw() ?? self::fail('the draw was due');

        self::assertSame([[$this->sara->id], 1], [$draw->winners()->pluck('user_id')->all(), $draw->entries], 'a week without draws: only what was paid in the two days before this one');
    }

    public function testADrawBeforeWithoutATimeLeavesTheWindowTwoDaysBack(): void
    {
        // Written outside AmoBot, the draw before has no time for this one's window to begin at.
        LotteryDraw::query()->insert(['bot_id' => 1, 'day' => '2026-10-09', 'entries' => 0, 'prize_kind' => 'wallet', 'created_at' => null]);
        $this->entry($this->ali, '2026-10-08 22:00:00');
        $this->entry($this->sara, '2026-10-09 12:00:00');

        $draw = $this->draw() ?? self::fail('the draw was due');

        self::assertSame([[$this->sara->id], 1], [$draw->winners()->pluck('user_id')->all(), $draw->entries], 'only what was paid in the two days before this one');
    }

    public function testBotAdminsBannedCustomersAndAgentsDoNotEnter(): void
    {
        $admin = $this->admin(['telegram_id' => 4004]);
        $banned = $this->customer(['telegram_id' => 5005, 'status' => UserStatus::Banned]);
        $agent = $this->agent(overrides: ['telegram_id' => 6006]);
        foreach ([$this->ali, $admin, $banned, $agent] as $buyer) {
            $this->entry($buyer, '2026-10-10 12:00:00');
        }

        self::assertSame([$this->ali->id], array_keys($this->dayBefore()));

        $this->lotteryOn(['lottery_exclude_agents' => false]);
        self::assertSame([$this->ali->id, $agent->id], array_keys($this->dayBefore()), 'agents in, while the settings let them');
    }

    public function testWhileThoseWhoPayAgentPricesGoWithoutPerksNeitherAgentsNorColleaguesEnter(): void
    {
        $this->lotteryOn(['lottery_exclude_agents' => false]);
        $agent = $this->agent(overrides: ['telegram_id' => 6006]);
        $colleague = $this->customer(['telegram_id' => 7007]);
        $this->customerGroup('همکاران', [$colleague], ['agent_pricing' => true]);
        foreach ([$this->ali, $agent, $colleague] as $buyer) {
            $this->entry($buyer, '2026-10-10 12:00:00');
        }
        self::assertSame([$this->ali->id, $agent->id, $colleague->id], array_keys($this->dayBefore()));

        $this->botSettings('agent_perks', ['agents_without_perks' => true]);
        self::assertSame([$this->ali->id], array_keys($this->dayBefore()), '«همکارها فقط با قیمت همکاری» outweighs the draw\'s own switch');
    }

    public function testEveryOrderIsAnEntryOrEveryBuyerOne(): void
    {
        foreach (['10:00', '11:00', '12:00'] as $at) {
            $this->entry($this->ali, "2026-10-10 {$at}:00");
        }
        $this->entry($this->sara, '2026-10-10 12:00:00');

        self::assertSame([$this->ali->id => 3, $this->sara->id => 1], $this->dayBefore());
        $this->lotteryOn(['lottery_entries' => 'buyer']);
        self::assertSame([$this->ali->id => 1, $this->sara->id => 1], $this->dayBefore());

        // A roll of 1 to 4 lands on Ali's three entries, then on Sara's one.
        $entries = [$this->ali->id => 3, $this->sara->id => 1];
        self::assertSame([$this->ali->id, $this->ali->id, $this->ali->id, $this->sara->id], array_map(static fn(int $roll): int => WeightedDraw::pick($entries, $roll), [1, 2, 3, 4]));
    }

    public function testWinnersAreDistinctAndEachIsGivenThePrizeAndTold(): void
    {
        $this->entry($this->ali, '2026-10-10 10:00:00');
        $this->entry($this->ali, '2026-10-10 11:00:00');
        $this->entry($this->sara, '2026-10-10 12:00:00');
        $this->lotteryOn(['lottery_winners' => 5, 'lottery_wallet' => '30000']);

        $draw = $this->draw() ?? self::fail('the draw was due');

        self::assertSame(3, $draw->entries);
        $winners = LotteryWinner::query()->where('lottery_draw_id', $draw->id)->pluck('user_id')->all();
        self::assertEqualsCanonicalizing([$this->ali->id, $this->sara->id], $winners, 'two buyers, two winners — a customer once');
        foreach ([$this->ali, $this->sara] as $winner) {
            self::assertSame('30000.00', $winner->balance());
            self::assertSame(Lottery::REASON, WalletTransaction::query()->where('user_id', $winner->id)->value('description'));
            self::assertSame(self::text(BotText::LotteryWon, ['draw_prize' => Money::format('30000') . ' شارژ کیف پول']), Notification::query()->where('user_id', $winner->id)->where('type', NoticeType::LotteryWon->value)->sole()->text);
        }
        self::assertSame(Money::format('30000') . ' شارژ کیف پول', LotteryWinner::query()->value('outcome'));
    }

    public function testTheWinnerIsToldThePrizeInTheBotsMessageStyleWhileTheDrawKeepsItInFullToman(): void
    {
        $this->entry($this->ali, '2026-10-10 10:00:00');
        $this->lotteryOn(['lottery_winners' => 1, 'lottery_wallet' => '30000']);
        $this->botSettings('prices', ['price_custom_zeros' => 3, 'price_custom_unit' => 'ت', 'price_bot_messages' => 'custom']);

        $this->draw() ?? self::fail('the draw was due');

        self::assertSame([self::text(BotText::LotteryWon, ['draw_prize' => '۳۰ ت شارژ کیف پول'])], $this->telegram()->sentTo(self::TELEGRAM_ID));
        self::assertSame(Money::format('30000') . ' شارژ کیف پول', LotteryWinner::query()->value('outcome'), 'kept as the panels show it');
    }

    public function testAWinnerWhoCannotBeGivenThePrizeIsPassedOver(): void
    {
        $this->entry($this->ali, '2026-10-10 10:00:00');
        $this->entry($this->sara, '2026-10-10 11:00:00');
        $service = $this->subscription($this->sara, $this->plan, $this->server, 'sara_1', ['expires_at' => now()->addDays(10)]);
        FakeProvider::mirror($service);
        $this->lotteryOn(['lottery_prize' => 'traffic', 'lottery_traffic_gb' => 5]);

        $draw = $this->draw() ?? self::fail('the draw was due');

        self::assertSame([$this->sara->id], $draw->winners()->pluck('user_id')->all(), 'Ali has no running service to take the traffic: the next drawn wins');
        self::assertSame(Traffic::bytesOfGb(35), $service->refresh()->traffic_limit_bytes);
        self::assertSame($service->id, LotteryWinner::query()->value('subscription_id'));
        self::assertSame(0, Notification::query()->where('user_id', $this->ali->id)->where('type', NoticeType::LotteryWon->value)->count());
    }

    public function testBuyersWithNoServiceToTakeThePrizeCostTheDrawNoQueryEach(): void
    {
        $this->lotteryOn(['lottery_prize' => 'traffic', 'lottery_traffic_gb' => 5]);
        $buyers = function (int $from, int $to, string $paidAt): void {
            foreach (range($from, $to) as $id) {
                $this->entry($this->customer(['telegram_id' => $id]), $paidAt);
            }
        };
        $drawn = function (): int {
            $queries = 0;
            $draw = $this->whileListening(QueryExecuted::class, static function () use (&$queries): void {
                $queries++;
            }, fn(): ?LotteryDraw => $this->draw());
            self::assertSame(0, $draw?->winners()->count());

            return $queries;
        };

        $buyers(3001, 3001, '2026-10-10 10:00:00');
        $one = $drawn();
        Carbon::setTestNow(now()->addDay());
        $buyers(3002, 3011, '2026-10-11 19:30:00');

        self::assertLessThanOrEqual($one, $drawn(), 'ten cost no more than one');
    }

    public function testDaysAndAPlansServiceArePrizesToo(): void
    {
        $this->entry($this->ali, '2026-10-10 10:00:00');
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_1', ['expires_at' => now()->addDays(10)]);
        FakeProvider::mirror($service);
        $this->lotteryOn(['lottery_prize' => 'days', 'lottery_days' => 7]);

        $this->draw();
        self::assertSame(now()->addDays(17)->startOfMinute()->toIso8601String(), $service->refresh()->expires_at?->startOfMinute()->toIso8601String());

        self::clockShows('2026-10-11 22:30:00');
        $this->entry($this->ali, '2026-10-11 10:00:00');
        $this->lotteryOn(['lottery_prize' => 'plan', 'lottery_plan_id' => $this->plan->id]);
        $draw = $this->draw() ?? self::fail('the draw was due');

        self::assertSame([RewardKind::Plan, $this->plan->id], [$draw->prize_kind, $draw->prize_plan_id]);
        $winner = $draw->winners()->sole();
        $order = $winner->order ?? self::fail('a plan is given by an order');
        self::assertSame([OrderStatus::Fulfilled, '0.00', OrderPricing::Gift], [$order->status, $order->amount, $order->pricing]);
        self::assertSame($order->subscription_id, $winner->subscription_id);
    }

    public function testAPlansServiceWhoseDeliveryBrokeIsWonOnceNeverDrawnAgain(): void
    {
        $this->entry($this->ali, '2026-10-10 10:00:00');
        $this->entry($this->sara, '2026-10-10 11:00:00');
        $this->lotteryOn(['lottery_prize' => 'plan', 'lottery_plan_id' => $this->plan->id]);
        FakeProvider::$onCall = static fn() => throw new \RuntimeException('A fault of the shop\'s own.');

        $draw = $this->draw() ?? self::fail('the draw was due');

        $winner = $draw->winners()->sole();
        self::assertSame(OrderStatus::Failed, $winner->order?->status, 'won: the service waits for support\'s retry');
        self::assertSame(1, Order::query()->where('pricing', OrderPricing::Gift->value)->count(), 'one winner, one service — nobody drawn in their place');
    }

    public function testAWinnerWhoseMessagesFailIsKeptAndNobodyIsDrawnInTheirPlace(): void
    {
        $this->entry($this->ali, '2026-10-10 10:00:00');
        $this->entry($this->sara, '2026-10-10 11:00:00');
        $this->lotteryOn(['lottery_prize' => 'plan', 'lottery_plan_id' => $this->plan->id, 'lottery_winners' => 1]);

        // Every notice to a customer cannot be kept (the database refused it): the service delivered, the winner not told.
        $draw = $this->whileListening('eloquent.creating: ' . Notification::class, static fn() => throw new \RuntimeException('The notice broke.'), fn() => $this->draw()) ?? self::fail('the draw was due');

        $winner = $draw->winners()->sole();
        self::assertSame(OrderStatus::Fulfilled, $winner->order?->status, 'won and kept');
        self::assertSame(1, Order::query()->where('pricing', OrderPricing::Gift->value)->count(), 'one winner, one service — nobody drawn in their place');
    }

    public function testADrawWithoutEntriesTellsNobody(): void
    {
        $this->reportGroup();
        $this->entry($this->ali, '2026-10-09 12:00:00');

        $draw = $this->draw() ?? self::fail('the draw was due');

        self::assertSame(0, $draw->entries);
        self::assertSame(0, LotteryWinner::query()->count());
        self::assertSame(0, Notification::query()->count());
        self::assertSame(0, ReportMessage::query()->where('topic', Topic::Purchases->value)->count());
    }

    public function testTheReportGroupHearsOfTheDrawUnderPurchases(): void
    {
        $this->reportGroup();
        $this->entry($this->ali, '2026-10-10 10:00:00');

        $this->draw();

        $report = ReportMessage::query()->where('topic', Topic::Purchases->value)->latest('id')->firstOrFail();
        self::assertStringContainsString('قرعه‌کشی شبانه', $report->text);
        self::assertStringContainsString('@ali', $report->text);
        self::assertStringContainsString(Money::format('50000'), $report->text);
    }

    public function testTheReportOfADrawMadePastMidnightSaysTheDayItWasDrawnFor(): void
    {
        $this->reportGroup();
        $this->lotteryOn(['lottery_time' => '23:55']);
        $this->entry($this->ali, '2026-10-10 12:00:00');

        self::clockShows('2026-10-11 00:00:00');
        self::assertSame('2026-10-10', $this->draw()?->day);

        $report = ReportMessage::query()->where('topic', Topic::Purchases->value)->latest('id')->firstOrFail();
        self::assertStringContainsString('قرعه‌کشی شبانه</b> · ۱۸ مهر ۱۴۰۵', $report->text, "the 10th's, as the panels' list of draws says — not the day after");
    }

    public function testTheHourIsTheShopsOwn(): void
    {
        $this->entry($this->ali, '2026-10-10 12:00:00');

        Carbon::setTestNow('2026-10-10 18:20:00');
        self::assertNull($this->draw(), '21:50 in Tehran');

        Carbon::setTestNow('2026-10-10 18:40:00');
        $draw = $this->draw() ?? self::fail('22:10 in Tehran: due');
        self::assertSame('2026-10-10', $draw->day);
        self::assertSame(1, $draw->entries, 'the window ends just before the draw, at 18:39 UTC');

        Carbon::setTestNow('2026-10-10 21:00:00');
        self::assertNull($this->draw(), '00:30 of the next day in Tehran: not its hour yet');
    }

    public function testAnAgentsShopDrawsAmongItsOwnBuyers(): void
    {
        $this->entry($this->ali, '2026-10-10 12:00:00');
        $bot = $this->agentBot(traffic: 500);
        self::assertNotNull($this->draw());

        CurrentBot::run($bot, function (): void {
            $reza = $this->customer(['telegram_id' => 3003]);
            $boss = $this->admin(['telegram_id' => 4004]);
            self::assertNull($this->draw(), "switched off in the agent's shop: the main shop's settings are not theirs");

            $this->lotteryOn(['lottery_winners' => 2]);
            $this->entry($reza, '2026-10-10 12:00:00');
            $this->entry($boss, '2026-10-10 12:00:00');
            $draw = $this->draw() ?? self::fail("the agent's shop draws its own day");
            self::assertSame([$reza->id], $draw->winners()->pluck('user_id')->all(), "its own customers — never its bot's admins");
            self::assertSame('50000.00', $reza->balance());
        });
    }

    /** The shop's clock shows `$local`, as every time of these tests is written unless its test says UTC. */
    private static function clockShows(string $local): void
    {
        Carbon::setTestNow(self::shopTime($local));
    }

    /**
     * A purchase the customer paid when the shop's clock showed `$paidAt` and was delivered — `$overrides` the order's
     * columns.
     *
     * @param array<string, mixed> $overrides
     */
    private function entry(User $user, string $paidAt, array $overrides = []): void
    {
        $paidAt = self::shopTime($paidAt);
        $order = $this->purchaseOrder($user, $this->plan, $this->server, $overrides + ['status' => OrderStatus::Fulfilled, 'fulfilled_at' => $paidAt]);
        $this->cardPayment($order, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => $paidAt]);
    }

    /**
     * The current shop's draw of today, when due (Lottery::drawIfDue()).
     *
     * @phpstan-impure
     */
    private function draw(): ?LotteryDraw
    {
        return $this->lottery()->drawIfDue();
    }

    private function lottery(): Lottery
    {
        return $this->service(Lottery::class);
    }

    /**
     * The entries of a window from 22:00 on 9 October to 22:00 on the 10th.
     *
     * @return array<int, int>
     */
    private function dayBefore(): array
    {
        return $this->lottery()->entries(self::shopTime('2026-10-09 22:00:00'), self::shopTime('2026-10-10 22:00:00'));
    }
}
