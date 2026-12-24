<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Core\Scheduling\Budget;
use App\Modules\Accounts\Services\AccountMerger;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Enums\SellingSuspension;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Metering\Services\UsageRollup;
use App\Modules\Metering\Tasks\RollupUsageTask;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Subscriptions\Tasks\CleanupServicesTask;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Support\JalaliMonth;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * «پرداخت به ازای مصرف»'s monthly bill (Metering\Services\UsageRollup, Tasks\RollupUsageTask): once the shop's Jalali month
 * is over, each customer's charges of it are one fulfilled `usage` order paid by the wallet row — no second debit —, its
 * on no service, a deleted service's charges among them; claimed once, a missed month
 * caught up a month at a time, an agent's shop that is suspended or stopped too; a customer's last metered service gone,
 * their charges gathered at once; and a service its customer's wallet kept switched off past the shop's days deleted —
 * its customer told, the shop's «حذف سرویس‌ها» too —, never one paused nor one support switched off.
 */
final class RollupTest extends DatabaseTestCase
{
    use MeteredServices;

    private Server $server;
    private Plan $plan;
    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        // 21 Azar 1405, noon: Aban 1405 (2026-10-23 to 2026-11-22) is the month before.
        Carbon::setTestNow(Carbon::parse('2026-12-12 12:00:00', 'Asia/Tehran')->utc());
        $this->telegram();
        $this->fakePanel();
        $this->server = $this->fakeServer();
        $this->plan = $this->usagePlan($this->server);
        $this->ali = $this->customer(['username' => 'ali']);
    }

    public function testAMonthOverIsOneOrderOfItsChargesPaidByTheWalletRowAsTheyWereTaken(): void
    {
        $first = $this->meteredService($this->ali, $this->plan, $this->server, 'ali_1');
        $second = $this->meteredService($this->ali, $this->plan, $this->server, 'ali_2');
        $aban = JalaliMonth::now()->previous();
        $this->charge($this->ali, $first, 2, '10000', $aban->start->copy()->addDays(2));
        $this->charge($this->ali, $second, 1, '5000', $aban->start->copy()->addDays(10));
        // A service deleted since: its charges stay the customer's.
        $this->charge($this->ali, null, 1, '5000', $aban->end->copy()->subMinute());
        $thisMonth = $this->charge($this->ali, $first, 1, '5000', JalaliMonth::now()->start->copy()->addHour());
        $this->wallet($this->ali, '-15000');
        $lines = WalletTransaction::query()->count();

        $this->rollUp();

        $order = Order::query()->where('type', OrderType::Usage->value)->sole();
        self::assertSame([$this->ali->id, OrderStatus::Fulfilled, '20000.00', 4 * Traffic::GIGABYTE], [$order->user_id, $order->status, $order->amount, $order->traffic_bytes]);
        self::assertSame([null, null, null], [$order->subscription_id, $order->plan_id, $order->server_id], 'several services: none of them');
        self::assertNotNull($order->fulfilled_at);
        $payment = Payment::query()->where('order_id', $order->id)->sole();
        self::assertSame([PaymentStatus::Paid, $this->walletMethod()->id, '20000.00'], [$payment->status, $payment->payment_method_id, $payment->amount], 'paid by the wallet row');
        self::assertNotNull($payment->paid_at);
        self::assertSame(3, UsageCharge::query()->where('order_id', $order->id)->count(), 'the month\'s three charges, the deleted service\'s too');
        self::assertNull($thisMonth->refresh()->order_id, 'this month is not over');
        self::assertSame('-15000.00', $this->ali->balance(), 'each charge took its line already: nothing is taken again');
        self::assertSame($lines, WalletTransaction::query()->count());

        $this->rollUp();
        $this->service(UsageRollup::class)->due();

        self::assertSame(1, Order::query()->where('type', OrderType::Usage->value)->count(), 'a charge is gathered once');
        self::assertSame(1, Payment::query()->count());
    }

    public function testAMissedMonthIsCaughtUpAMonthAtATimeOnNoServiceEvenOneServicesMonth(): void
    {
        $service = $this->meteredService($this->ali, $this->plan, $this->server, 'ali_1');
        $aban = JalaliMonth::now()->previous();
        $mehr = $aban->previous();
        $this->charge($this->ali, $service, 3, '15000', $aban->start->copy()->addDay());
        $this->charge($this->ali, $service, 1, '5000', $mehr->start->copy()->addDays(5));
        $this->charge($this->ali, $service, 1, '5000', $mehr->end->copy()->subSecond());

        $this->rollUp();

        $orders = Order::query()->where('type', OrderType::Usage->value)->orderBy('id')->get();
        self::assertSame(['10000.00', '15000.00'], $orders->pluck('amount')->all(), 'Mehr, then Aban');
        self::assertSame([2 * Traffic::GIGABYTE, 3 * Traffic::GIGABYTE], $orders->pluck('traffic_bytes')->all());
        foreach ($orders as $order) {
            self::assertSame([null, null, null], [$order->subscription_id, $order->plan_id, $order->server_id], 'on no service: it would hold the service (its purchase\'s refund) and its plan and server');
            $claimed = array_reduce(UsageCharge::query()->where('order_id', $order->id)->pluck('amount')->all(), static fn(string $sum, string $amount): string => Money::add($sum, $amount), '0.00');
            self::assertSame($order->amount, $claimed, 'an order is its charges');
        }
        self::assertSame(0, UsageCharge::query()->whereNull('order_id')->count());
    }

    public function testASuspendedOrStoppedAgentsShopGathersItsCustomersInItsOwnShop(): void
    {
        $bot = $this->agentBot(traffic: 0, overrides: ['token' => null, 'selling_suspended_at' => now(), 'suspension_reason' => SellingSuspension::Manual]);
        [$sara, $service, $wallet] = CurrentBot::run($bot, function (): array {
            $sara = $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']);
            $plan = $this->usagePlan($this->server, ['name' => 'مصرفی نماینده']);

            return [$sara, $this->meteredService($sara, $plan, $this->server, 'sara_1'), $this->walletMethod()];
        });
        $this->charge($sara, $service, 2, '12000', JalaliMonth::now()->previous()->start->copy()->addDay(), $bot->id);

        $this->rollUp();

        $order = Order::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('type', OrderType::Usage->value)->sole();
        self::assertSame([$bot->id, $sara->id, '12000.00'], [$order->bot_id, $order->user_id, $order->amount], 'in the agent\'s shop, its bot stopped and its selling suspended');
        self::assertSame($wallet->id, Payment::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('order_id', $order->id)->value('payment_method_id'), 'its own wallet row');
    }

    public function testTheLastMeteredServiceGoneGathersTheChargesAtOnce(): void
    {
        $first = $this->meteredService($this->ali, $this->plan, $this->server, 'ali_1');
        $second = $this->meteredService($this->ali, $this->plan, $this->server, 'ali_2');
        $this->charge($this->ali, $first, 1, '5000', JalaliMonth::now()->previous()->start->copy()->addDay());
        $this->charge($this->ali, $first, 2, '10000', now()->subHour());
        // The delete's last charge, written in the same second.
        $this->charge($this->ali, $second, 1, '5000', now());
        $rollup = $this->service(UsageRollup::class);

        Subscription::query()->whereKey($first->id)->delete();
        self::assertSame([], $rollup->closeFor($this->ali), 'one metered service left: its month ends as every month does');
        self::assertSame(0, Order::query()->count());

        Subscription::query()->whereKey($second->id)->delete();
        $orders = $rollup->closeFor($this->ali);

        self::assertSame(['5000.00', '15000.00'], array_map(static fn(Order $order): string => $order->amount, $orders), 'Aban, then this month, its last charge too');
        self::assertSame(0, UsageCharge::query()->whereNull('order_id')->count());
        self::assertSame([], $rollup->closeFor($this->ali), 'nothing left');
    }

    public function testAServiceSwitchedOffForTheBalancePastTheShopsDaysIsDeleted(): void
    {
        $sara = $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']);
        $old = $this->meteredService($this->ali, $this->plan, $this->server, 'ali_1', ['meter_off_at' => now()->subDays(4), 'meter_panel_off' => true]);
        $recent = $this->meteredService($sara, $this->plan, $this->server, 'sara_1', ['meter_off_at' => now()->subDays(2), 'meter_panel_off' => true]);
        $this->charge($this->ali, $old, 1, '5000', now()->subDays(5));
        $this->reportGroup();

        $this->rollUp();

        self::assertNotNull(Subscription::query()->find($old->id), 'kept by default');

        $this->botSettings('payg', ['payg_delete_after_days' => 3]);
        $settings = $this->service(MeteringSettings::class);
        $offSince = Meter::offForBalanceSince($old->refresh(), $this->ali, $settings->stopBalance(), $settings->leastCharge());
        self::assertNotNull($offSince);
        $this->rollUp();

        self::assertNull(Subscription::query()->find($old->id), 'off for the balance over three days: deleted');
        self::assertNotNull(Subscription::query()->find($recent->id), 'two days: kept');
        $order = Order::query()->where('type', OrderType::Usage->value)->sole();
        self::assertSame([$this->ali->id, '5000.00'], [$order->user_id, $order->amount], 'their last metered service: its month gathered at once');

        $notice = Notification::query()->where('type', NoticeType::UsageDeleted->value)->sole();
        self::assertSame([$this->ali->id, null], [$notice->user_id, $notice->subject_id], 'about their account: the service is gone');
        self::assertSame(self::text(BotText::UsageDeleted, ['client' => 'ali_1', 'days' => '۳']), $notice->text);
        self::assertStringStartsWith("\u{1F5D1}\u{FE0F} ", $notice->text, 'the wastebasket as an emoji, as the catalog writes it elsewhere');
        self::assertContains($notice->text, $this->telegram()->sentTo(self::TELEGRAM_ID));
        self::assertSame(0, Notification::query()->where('user_id', $sara->id)->count(), 'the one kept: nothing');

        $report = ReportMessage::query()->where('topic', Topic::Deletions->value)->sole()->text;
        self::assertStringContainsString("🗑 <b>سرویس خاموش‌مانده به‌خاطر موجودی حذف شد</b> · اشتراک \u{200E}#{$old->id}", $report, 'the shop\'s own removal');
        self::assertStringContainsString('<code>ali_1</code>', $report);
        self::assertStringContainsString('خاموش به‌خاطر موجودی کیف پول از ' . Persian::date($offSince, withTime: true) . '؛ «حذف سرویس خاموش‌شده»: ۳ روز', $report, 'since when the meter judges its wallet kept it off');
        self::assertStringNotContainsString('پشتیبانی', $report, 'no one of support did it');
    }

    public function testEachOfSeveralDeletedInOneRunIsReported(): void
    {
        $this->botSettings('payg', ['payg_delete_after_days' => 3]);
        $this->reportGroup();
        foreach (['ali_1', 'ali_2'] as $name) {
            $this->meteredService($this->ali, $this->plan, $this->server, $name, ['meter_off_at' => now()->subDays(4), 'meter_panel_off' => true]);
        }

        $this->rollUp();

        self::assertSame(0, Subscription::query()->count());
        self::assertSame(2, ReportMessage::query()->where('topic', Topic::Deletions->value)->count());
    }

    public function testAPanelOutOfReachIsAskedOnceARunHoweverManyOfItsServicesAreToGo(): void
    {
        $this->botSettings('payg', ['payg_delete_after_days' => 3]);
        $paris = $this->fakeServer('پاریس');
        $off = ['meter_off_at' => now()->subDays(4), 'meter_panel_off' => true];
        $waiting = [$this->meteredService($this->ali, $this->plan, $this->server, 'ali_1', $off)->id, $this->meteredService($this->ali, $this->plan, $this->server, 'ali_2', $off)->id];
        $this->meteredService($this->ali, $this->usagePlan($paris, ['name' => 'مصرفی پاریس']), $paris, 'ali_3', $off);
        $asked = [];
        FakeProvider::$onCall = static function (int $server) use (&$asked): void {
            $asked[] = $server;
        };
        FakeProvider::$down = [$this->server->id];

        $this->rollUp();

        self::assertSame(1, array_count_values($asked)[$this->server->id], 'the second does not wait out another timeout');
        self::assertSame($waiting, Subscription::query()->orderBy('id')->pluck('id')->all(), 'both wait for a later run; the other server\'s is gone');
    }

    public function testOnlyTheDaysItsWalletKeptItOffCountNeverAPauseNorSupportsSwitch(): void
    {
        $this->botSettings('payg', ['payg_delete_after_days' => 3]);
        $off = ['meter_off_at' => now()->subDays(4), 'meter_panel_off' => true];
        // Off four days while the wallet pays for it (paused: an agent's traffic out, say).
        $paused = $this->meteredService($this->wallet($this->ali, '50000'), $this->plan, $this->server, 'ali_1', $off + ['meter_off_reason' => Meter::POOL]);
        // Off four days, paused first: its wallet emptied only yesterday, when the meter made it off for the wallet (a
        // change of reason starts the count afresh: `meter_off_at` with it).
        $sara = $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']);
        $emptied = $this->meteredService($sara, $this->plan, $this->server, 'sara_1', ['meter_off_at' => now()->subDay(), 'meter_off_reason' => Meter::WALLET, 'meter_panel_off' => true]);
        // Off four days for an empty wallet, but switched off by support.
        $reza = $this->customer(['telegram_id' => 9292, 'first_name' => 'Reza']);
        $disabled = $this->meteredService($reza, $this->plan, $this->server, 'reza_1', $off + ['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()->subDays(4)]);

        $this->rollUp();

        self::assertSame(3, Subscription::query()->whereKey([$paused->id, $emptied->id, $disabled->id])->count(), 'none of the three');
        self::assertSame(0, Notification::query()->where('type', NoticeType::UsageDeleted->value)->count());

        // Three days after Sara's wallet emptied: hers goes; the other two still never.
        Carbon::setTestNow(now()->addDays(2)->addMinute());
        $this->rollUp();

        self::assertNull(Subscription::query()->find($emptied->id), 'off for the wallet three days');
        self::assertNotNull(Subscription::query()->find($paused->id), 'paused: never');
        self::assertNotNull(Subscription::query()->find($disabled->id), 'support\'s switch: never');
        self::assertSame([$sara->id], Notification::query()->where('type', NoticeType::UsageDeleted->value)->pluck('user_id')->all());
    }

    public function testAServicePausedByTheAgentsTrafficIsNeverDeletedWhileItsCustomersWalletPays(): void
    {
        $bot = $this->agentBot(traffic: 0);
        [$paused, $broke] = CurrentBot::run($bot, function (): array {
            $this->botSettings('payg', ['payg_delete_after_days' => 3]);
            $plan = $this->usagePlan($this->server, ['name' => 'مصرفی نماینده']);
            $off = ['meter_off_at' => now()->subDays(4), 'meter_panel_off' => true];
            $sara = $this->wallet($this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']), '50000');
            $reza = $this->customer(['telegram_id' => 9292, 'first_name' => 'Reza']);

            return [$this->meteredService($sara, $plan, $this->server, 'sara_1', $off), $this->meteredService($reza, $plan, $this->server, 'reza_1', $off)];
        });

        $this->rollUp();

        $kept = static fn(Subscription $service): bool => Subscription::acrossShops()->whereKey($service->id)->exists();
        self::assertTrue($kept($paused), "the agent's traffic out, the customer's wallet full: never deleted");
        self::assertFalse($kept($broke), "the customer's own wallet empty four days: deleted, the agent's traffic out or not");
    }

    public function testAShopThatDoesNotSellNowDeletesNothingItsCustomersCannotTopUpThere(): void
    {
        $bot = $this->agentBot(traffic: 50, overrides: ['selling_suspended_at' => now(), 'suspension_reason' => SellingSuspension::Manual]);
        $broke = CurrentBot::run($bot, function (): Subscription {
            $this->botSettings('payg', ['payg_delete_after_days' => 3]);
            $plan = $this->usagePlan($this->server, ['name' => 'مصرفی نماینده']);

            return $this->meteredService($this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']), $plan, $this->server, 'sara_1', ['meter_off_at' => now()->subDays(4), 'meter_panel_off' => true]);
        });
        $kept = static fn(): bool => Subscription::acrossShops()->whereKey($broke->id)->exists();

        $this->rollUp();
        self::assertTrue($kept(), 'its selling suspended: kept');

        $bot->forceFill(['selling_suspended_at' => null, 'suspension_reason' => null])->save();
        $this->rollUp();
        self::assertFalse($kept(), 'selling again: deleted');
    }

    public function testARunWithNothingToDoIsOneProbe(): void
    {
        $this->meteredService($this->ali, $this->plan, $this->server, 'ali_1');
        $this->charge($this->ali, null, 1, '5000', now()->subHour());

        self::assertCount(1, $this->queriesOf(fn() => $this->rollUp()), 'this month\'s charges and a service running: the shops probed, nothing else');
        self::assertSame(0, Order::query()->count());
    }

    public function testTrafficOfTheAgentsAloneBillsNobodyNorCallsForARun(): void
    {
        $bot = $this->agentBot(traffic: 50);
        $aban = JalaliMonth::now()->previous();
        [$sara, $reza, $theirs] = CurrentBot::run($bot, function () use ($aban): array {
            $plan = $this->usagePlan($this->server, ['name' => 'مصرفی نماینده']);
            $sara = $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']);
            $reza = $this->customer(['telegram_id' => 9292, 'first_name' => 'Reza']);
            $theirs = $this->meteredService($reza, $plan, $this->server, 'reza_1');
            // Bytes under a Toman, drawn from the agent's traffic: no money (Meter::settle(), forced).
            $this->charge($sara, null, 0, '0', $aban->start->copy()->addDay(), pool: 4096);
            $this->charge($reza, $theirs, 0, '0', $aban->previous()->start->copy()->addDay(), pool: 4096);
            $this->charge($reza, $theirs, 0, '0', $aban->start->copy()->addDay(), pool: 4096);

            return [$sara, $reza, $theirs];
        });
        $orders = static fn(): array => Order::query()->withoutGlobalScope(CurrentBot::SCOPE)->pluck('amount', 'user_id')->all();

        self::assertCount(1, $this->queriesOf(fn() => $this->rollUp()), 'no month to bill: the probe alone');
        self::assertSame([], CurrentBot::run($bot, fn() => $this->service(UsageRollup::class)->due()));
        self::assertSame([], $this->service(UsageRollup::class)->closeFor($sara), 'nor at their last service\'s delete');
        self::assertSame([], $orders(), 'never an order of nothing');

        // A charge in money that month: its order takes the others up to it along, an earlier month's too.
        $this->charge($reza, $theirs, 1, '5000', $aban->start->copy()->addDays(2), $bot->id);
        $this->rollUp();

        self::assertSame([$reza->id => '5000.00'], $orders(), 'one order, for the month with money in it');
        self::assertSame([$sara->id], UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereNull('order_id')->pluck('user_id')->all());
        self::assertCount(1, $this->queriesOf(fn() => $this->rollUp()), 'and nothing left to find');
    }

    public function testAnAgentsCustomersLastBytesUnderATomanLeaveNoOrderBehind(): void
    {
        $bot = $this->agentBot(traffic: 50);
        $pool = $bot->trafficBalance();
        [$sara, $service] = CurrentBot::run($bot, function (): array {
            $this->reportGroup(-1009876543210);
            $sara = $this->wallet($this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']), '20000');

            return [$sara, $this->meteredService($sara, $this->usagePlan($this->server, ['name' => 'مصرفی نماینده']), $this->server, 'sara_1')];
        });
        // 4 KB since its last reading: under a Toman, so its delete charges the agent's traffic alone.
        FakeProvider::put($this->server, new ClientInfo('sara_1', true, downloadBytes: 4096, subscriptionUrl: 'https://fake.test/sub/sara_1'));

        CurrentBot::run($bot, function () use ($sara, $service): void {
            $this->service(SubscriptionActions::class)->deleteOwn($service, $sara);
            self::assertSame([], $this->service(UsageRollup::class)->closeFor($sara));

            $charge = UsageCharge::query()->sole();
            self::assertSame(['0.00', 0, 4096, null], [$charge->amount, $charge->bytes, $charge->pool_bytes, $charge->order_id]);
            self::assertSame(0, Order::query()->count(), 'no order of nothing');
            self::assertSame('20000.00', $sara->refresh()->balance());
            $report = ReportMessage::query()->where('topic', Topic::Deletions->value)->sole()->text;
            self::assertStringContainsString('📊 مصرف: ' . Messages::bytes(4096) . ' · 💳 هزینه: ' . Money::format('0'), $report, 'what it used, charged nobody');
        });
        self::assertSame($pool - 4096, $bot->refresh()->trafficBalance(), 'drawn once from the agent\'s traffic');
    }

    public function testOfTwoRunsAtOnceOneGathersTheMonth(): void
    {
        $this->charge($this->ali, null, 1, '5000', JalaliMonth::now()->previous()->start->copy()->addDay());
        $other = null;
        // The other process bills the month between this one's finding it and its transaction.
        $between = function (QueryExecuted $query) use (&$other): void {
            if ($other === null && preg_match('/min\(\Wcreated_at\W\)/', $query->sql) === 1) {
                $other = [];
                $other = $this->service(UsageRollup::class)->due();
            }
        };

        $made = $this->whileListening(QueryExecuted::class, $between, fn(): array => $this->service(UsageRollup::class)->due());

        self::assertSame([1, 0], [count($other ?? []), count($made)], 'one order, the later run none');
        self::assertSame(['5000.00'], Order::query()->pluck('amount')->all());
        self::assertSame(1, Payment::query()->count());
    }

    public function testAMonthTurningWhileTheirLastServiceGoesIsTwoOrdersAndNothingIsLeft(): void
    {
        $service = $this->meteredService($this->ali, $this->plan, $this->server, 'ali_1');
        $turn = JalaliMonth::now()->start;
        $this->charge($this->ali, $service, 1, '5000', $turn->copy()->subSecond());
        $this->charge($this->ali, $service, 1, '4000', $turn->copy());
        Subscription::query()->whereKey($service->id)->delete();
        Carbon::setTestNow($turn);

        // The delete's door and the task's run, one after the other within the turn's first second.
        $closed = $this->service(UsageRollup::class)->closeFor($this->ali);
        $this->rollUp();

        self::assertSame(['5000.00', '4000.00'], array_map(static fn(Order $order): string => $order->amount, $closed), 'each month its own');
        self::assertSame(2, Order::query()->count());
        self::assertSame(0, UsageCharge::query()->whereNull('order_id')->count());
    }

    public function testAMergedAccountsUsageIsGatheredForTheOneThatStays(): void
    {
        $website = $this->customer(['telegram_id' => null, 'username' => null, 'first_name' => 'Ali']);
        $theirs = $this->meteredService($website, $this->plan, $this->server, 'web_1');
        $aban = JalaliMonth::now()->previous()->start;
        $this->charge($website, $theirs, 1, '5000', $aban->copy()->addDay());
        $this->charge($this->ali, null, 2, '10000', $aban->copy()->addDays(2));

        $stays = $this->service(AccountMerger::class)->merge($this->ali, $website, 'test');

        self::assertSame([], $this->service(UsageRollup::class)->closeFor($website), 'a delete\'s door still holding the merged account');
        $this->rollUp();

        $order = Order::query()->where('type', OrderType::Usage->value)->sole();
        self::assertSame([$stays->id, '15000.00'], [$order->user_id, $order->amount], 'both accounts\' charges in one order');
    }

    public function testAServiceOfTheirsInAnotherShopHoldsNothingHere(): void
    {
        $bot = $this->agentBot(traffic: 50);
        $there = CurrentBot::run($bot, function (): User {
            $same = $this->customer(['username' => 'ali']);
            $this->meteredService($same, $this->usagePlan($this->server, ['name' => 'مصرفی نماینده']), $this->server, 'ali_there');

            return $same;
        });
        $this->charge($this->ali, null, 1, '5000', now()->subHour());
        $this->charge($there, null, 1, '7000', now()->subHour(), $bot->id);

        self::assertCount(1, $this->service(UsageRollup::class)->closeFor($this->ali), 'their last one in this shop');
        self::assertSame([], CurrentBot::run($bot, fn() => $this->service(UsageRollup::class)->closeFor($there)), 'the other shop\'s runs on');
        self::assertSame(['5000.00'], Order::query()->withoutGlobalScope(CurrentBot::SCOPE)->pluck('amount')->all());
    }

    public function testAShopWithMuchToCatchUpNeverEatsTheOthersTime(): void
    {
        $day = JalaliMonth::now()->previous()->start->copy()->addDay();
        for ($i = 1; $i <= 12; $i++) {
            $this->charge($this->customer(['telegram_id' => 5000 + $i, 'username' => "busy{$i}"]), null, 1, '5000', $day);
        }
        $bot = $this->agentBot(traffic: 50);
        $sara = CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']));
        $this->charge($sara, null, 1, '7000', $day, $bot->id);
        // Each order of the main shop takes a fifth of a second — real time, as the budget is —, all twelve the whole run:
        // half of it is the other shop's, a second for its one order.
        $slow = static function (Order $order): void {
            if ($order->bot_id === Bot::MAIN) {
                usleep(200_000);
            }
        };
        $budget = $this->service(Budget::class);
        $budget->turn(2.4);
        try {
            $this->whileListening('eloquent.created: ' . Order::class, $slow, fn() => $this->rollUp());
        } finally {
            $budget->turn(null);
        }

        $orders = Order::query()->withoutGlobalScope(CurrentBot::SCOPE)->pluck('bot_id')->countBy()->all();
        self::assertSame(1, $orders[$bot->id] ?? 0, 'the agent\'s shop has its turn');
        self::assertLessThan(12, $orders[Bot::MAIN] ?? 0, 'the main shop stopped at its share');

        $this->rollUp();
        self::assertSame(13, Order::query()->withoutGlobalScope(CurrentBot::SCOPE)->count(), 'the rest at the next run');
    }

    public function testTheCleanUpRemovesAMeteredServiceOnlyOnceGoneFromItsPanel(): void
    {
        $this->reportGroup();
        $this->botSettings('expired_services', ['expired_cleanup' => true, 'expired_cleanup_hours' => 0]);
        $ended = ['ended_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)];
        // Marked ended by hand on its panel: a metered service never ends — kept.
        $expired = $this->meteredService($this->ali, $this->plan, $this->server, 'ali_1', $ended + ['status' => SubscriptionStatus::Expired]);
        $sara = $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']);
        $gone = $this->meteredService($sara, $this->plan, $this->server, 'sara_1', $ended + ['status' => SubscriptionStatus::Deleted]);
        $this->charge($sara, $gone, 1, '5000', now()->subHours(3));
        $termPlan = $this->plan(['name' => 'یک‌ماهه'], $this->server);
        $over = $this->subscription($sara, $termPlan, $this->server, 'sara_2', $ended + ['status' => SubscriptionStatus::Expired]);

        $this->service(CleanupServicesTask::class)->run();

        self::assertNotNull(Subscription::query()->find($expired->id), 'a metered service is never removed for having ended');
        self::assertNull(Subscription::query()->find($gone->id), 'gone from its panel: removed');
        self::assertNull(Subscription::query()->find($over->id), 'an ended service by the term: removed, as ever');
        self::assertSame(['5000.00'], Order::query()->where('type', OrderType::Usage->value)->pluck('amount')->all(), 'her last metered service: its month gathered at once');
        $reports = ReportMessage::query()->where('topic', Topic::Deletions->value)->orderBy('id')->pluck('text')->all();
        self::assertCount(2, $reports);
        self::assertStringContainsString('🧹 <b>۱ سرویس منقضی‌شده خودکار حذف شد</b>', $reports[0]);
        self::assertStringContainsString('sara_2', $reports[0]);
        self::assertStringContainsString('🧹 <b>۱ سرویس پرداخت به ازای مصرف که کلاینتش روی پنل نبود خودکار حذف شد</b>', $reports[1], 'in words of its own');
        self::assertStringContainsString('sara_1', $reports[1]);
        self::assertStringNotContainsString('منقضی', $reports[1]);
    }

    private function rollUp(): void
    {
        $this->service(RollupUsageTask::class)->run();
    }

    /** @return list<array<string, mixed>> What `$work` asked the database. */
    private function queriesOf(\Closure $work): array
    {
        $db = $this->db();
        $db->flushQueryLog();
        $db->enableQueryLog();
        try {
            $work();

            return array_values($db->getQueryLog());
        } finally {
            $db->disableQueryLog();
            $db->flushQueryLog();
        }
    }

    /** A usage charge of `$gb` GB at `$amount` Toman, written at `$at` (as the meter writes it), `$pool` bytes of it the agent's. */
    private function charge(User $user, ?Subscription $service, int $gb, string $amount, Carbon $at, ?int $bot = null, int $pool = 0): UsageCharge
    {
        $charge = new UsageCharge();
        $charge->forceFill([
            'bot_id' => $bot ?? CurrentBot::id(),
            'user_id' => $user->id,
            'subscription_id' => $service?->id,
            'server_id' => $this->server->id,
            'bytes' => $gb * Traffic::GIGABYTE,
            'amount' => $amount,
            'gb_price' => '5000.00',
            'pool_bytes' => $pool,
            'created_at' => $at,
        ])->save();

        return $charge;
    }
}
