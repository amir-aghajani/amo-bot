<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Scheduling\Budget;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Tasks\RollupUsageTask;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\RequestKey;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Tasks\AutoApproveReceiptsTask;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Referrals\Models\ReferralReward;
use App\Modules\Rewards\Enums\GiftCodeKind;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Tasks\GiveGiftsTask;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Subscriptions\Models\MigrationLeftover;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Tasks\MigrationsTask;
use App\Modules\Subscriptions\Tasks\SendRemindersTask;
use App\Modules\Subscriptions\Tasks\SyncSubscriptionsTask;
use App\Modules\Users\Models\User;
use App\Support\JalaliMonth;
use App\Support\Traffic;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\GiftRows;

/**
 * A scheduled task that walks many things: one that breaks on what nobody foresaw is logged and the ones after it are
 * still done in that run — nor does it take their place in the runs to come —; a database no connection can be made to
 * ends the run on the first.
 */
final class OneThatBreaksStopsNoOtherTest extends DatabaseTestCase
{
    use GiftRows;

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 09:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->fakePanel();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
    }

    public function testAnUnpaidOrder(): void
    {
        [$broken, $next] = [$this->topUpOrder($this->ali, '50000.00'), $this->topUpOrder($this->ali, '60000.00')];
        RequestKey::query()->create(['key' => 'an-old-key', 'user_id' => $this->ali->id, 'order_id' => $next->id]);
        RequestKey::query()->update(['created_at' => now()->subDays(RequestKey::KEEP_DAYS + 1)]);
        Carbon::setTestNow(now()->addMinutes(ScheduleSettings::ORDER_MINUTES));

        $this->breaking('update ' . self::sqlTable('orders'), 'id', $broken->id, fn() => $this->service(ExpireOrdersTask::class)->run());

        self::assertSame([OrderStatus::Pending, OrderStatus::Cancelled], [$broken->refresh()->status, $next->refresh()->status]);
        self::assertSame(0, RequestKey::query()->count(), 'and what the run does after the orders is done');
        $this->assertLogged("Unpaid order {$broken->id} could not be dropped");
    }

    public function testAnOnlinePayment(): void
    {
        $this->config(['app.url' => 'https://shop.example']);
        $zarinpal = $this->zarinpal();
        $method = $this->zarinpalMethod();
        [$broken, $next] = [$this->topUp($method), $this->topUp($method)];
        $zarinpal->pay((string) $next->reference);

        $this->breaking('select * from ' . self::sqlTable('payments'), 'id', $broken->id, fn() => $this->service(OnlinePaymentsTask::class)->run());

        self::assertSame([PaymentStatus::Pending, PaymentStatus::Paid], [$broken->refresh()->status, $next->refresh()->status]);
        self::assertNotNull($broken->checked_at, 'it waits its turn again like one asked');
        $this->assertLogged("online payment {$broken->id}");
    }

    /** More of them than a run asks about: never asked, they would come first in every run. */
    public function testOnlinePaymentsThatFillARunLeaveTheNextOneToTheOthers(): void
    {
        $this->config(['app.url' => 'https://shop.example']);
        $zarinpal = $this->zarinpal();
        $method = $this->zarinpalMethod();
        $batch = (int) (new \ReflectionClassConstant(OnlinePaymentsTask::class, 'BATCH'))->getValue();
        $broken = array_map(fn(): int => $this->topUp($method)->id, range(1, $batch));
        $next = $this->topUp($method);
        $zarinpal->pay((string) $next->reference);

        $this->breaking('select * from ' . self::sqlTable('payments'), 'id', $broken, function (): void {
            $this->service(OnlinePaymentsTask::class)->run();
            Carbon::setTestNow(now()->addMinute());
            $this->service(OnlinePaymentsTask::class)->run();
        });

        self::assertSame(PaymentStatus::Paid, $next->refresh()->status);
    }

    public function testACardMethod(): void
    {
        [$broken, $method] = [$this->cardMethod(autoApproveAfter: 30), $this->cardMethod('کارت دوم', autoApproveAfter: 30)];
        $waits = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $broken));
        $next = $this->receipt($this->cardPayment($this->topUpOrder($this->customer(['telegram_id' => 1002]), '60000.00'), $method), messageId: 2);
        // Another picture: one sent for two payments is support's to look at.
        $next->forceFill(['receipt_file_id' => 'receipt-2'])->save();
        Carbon::setTestNow(now()->addHour());

        $this->breaking('select * from ' . self::sqlTable('payments'), 'payment_method_id', $broken->id, fn() => $this->service(AutoApproveReceiptsTask::class)->run());

        self::assertSame([PaymentStatus::AwaitingReview, PaymentStatus::Paid], [$waits->refresh()->status, $next->refresh()->status]);
        $this->assertLogged("The receipts of payment method {$broken->id} could not be gone through");
    }

    /** One left unmarked behind it would be approved unseen once its block is lifted. */
    public function testABlockedReceiptThatCannotBeMarked(): void
    {
        $method = $this->cardMethod(autoApproveAfter: 30);
        $receipts = [];
        foreach ([1002, 1003] as $chat) {
            $customer = $this->customer(['telegram_id' => $chat]);
            $receipts[] = $this->receipt($this->cardPayment($this->topUpOrder($customer, '50000.00'), $method));
            PaymentMethodUser::query()->create(['payment_method_id' => $method->id, 'user_id' => $customer->id, 'rule' => MethodRule::Block, 'created_by' => 'admin']);
        }
        [$broken, $next] = $receipts;
        Carbon::setTestNow(now()->addHour());

        $this->breaking('update ' . self::sqlTable('payments'), 'id', $broken->id, fn() => $this->service(AutoApproveReceiptsTask::class)->run());

        self::assertSame([false, true], [$broken->refresh()->byHandOnly(), $next->refresh()->byHandOnly()]);
        self::assertSame([PaymentStatus::AwaitingReview, PaymentStatus::AwaitingReview], [$broken->status, $next->status], 'neither approved');
        $this->assertLogged("Payment {$broken->id} could not be marked");
    }

    public function testAShopsMonthOfUsage(): void
    {
        $bot = $this->agentBot(traffic: 0);
        $sara = CurrentBot::run($bot, function (): User {
            $this->walletMethod();

            return $this->customer(['telegram_id' => 9191]);
        });
        $this->charge($this->ali, Bot::MAIN);
        $this->charge($sara, $bot->id);

        $this->breaking('select distinct "user_id" from ' . self::sqlTable('usage_charges'), 'bot_id', Bot::MAIN, fn() => $this->service(RollupUsageTask::class)->run());

        self::assertSame([$bot->id], Order::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('type', OrderType::Usage->value)->pluck('bot_id')->all());
        $this->assertLogged('The usage housekeeping of shop #' . Bot::MAIN . ' broke');
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function reminders(): iterable
    {
        yield 'of its end' => ['expiry_reminded_at', []];
        yield 'of its traffic' => ['traffic_reminded_at', ['download_bytes' => 29 * Traffic::GIGABYTE]];
    }

    /** @param array<string, mixed> $columns */
    #[DataProvider('reminders')]
    public function testAReminder(string $mark, array $columns): void
    {
        $this->botSettings('reminders', ['expiry_reminder' => $mark === 'expiry_reminded_at', 'expiry_reminder_days' => 3, 'traffic_reminder' => $mark === 'traffic_reminded_at', 'traffic_reminder_percent' => 80]);
        [$broken, $next] = array_map(fn(string $name) => $this->subscription($this->ali, $this->plan, $this->server, $name, $columns + ['expires_at' => now()->addDays(2)]), ['ali_1', 'ali_2']);
        $this->telegram()->reset();

        $this->breaking('update ' . self::sqlTable('subscriptions'), 'id', $broken->id, fn() => $this->service(SendRemindersTask::class)->run());

        self::assertNull($broken->refresh()->getAttribute($mark));
        self::assertNotNull($next->refresh()->getAttribute($mark));
        self::assertCount(1, $this->telegram()->sentTo(self::TELEGRAM_ID), 'the next one is told');
        $this->assertLogged("of service {$broken->id} broke");
    }

    public function testAnOrdersGifts(): void
    {
        $orders = array_map(fn(): Order => $this->buy($this->ali, $this->plan, $this->server), [1, 2]);
        $item = $this->giftOfferRow(items: [['kind' => GiftKind::Wallet, 'amount' => '1000']])->items->first();
        [$broken, $next] = array_map(fn(Order $order): OrderGift => $this->orderGiftRow($order, $item, OrderGiftStatus::Due), $orders);
        Carbon::setTestNow(now()->addMinutes(5));

        $this->breaking('select * from ' . self::sqlTable('orders'), 'id', $orders[0]->id, fn() => $this->service(GiveGiftsTask::class)->run());

        self::assertSame([OrderGiftStatus::Due, OrderGiftStatus::Given], [$broken->refresh()->status, $next->refresh()->status]);
        $this->assertLogged("The gifts of order {$orders[0]->id} were not given");
    }

    public function testAGiftCodesService(): void
    {
        $orders = $this->leftOpen();
        foreach ($orders as $i => $order) {
            $this->giftCode("PLANGIFT234{$i}", ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $this->plan->id, 'redeemed_by' => $this->ali->id, 'redeemed_at' => now(), 'order_id' => $order->id]);
        }

        $this->breaking('select * from ' . self::sqlTable('gift_codes'), 'order_id', $orders[0]->id, fn() => $this->giveLater());

        self::assertSame([OrderStatus::Pending, OrderStatus::Fulfilled], [$orders[0]->refresh()->status, $orders[1]->refresh()->status]);
        $this->assertLogged("The service of a gift code, order {$orders[0]->id}");
    }

    public function testAReferralReward(): void
    {
        $orders = $this->leftOpen();
        foreach ($orders as $i => $order) {
            ReferralReward::query()->create(['referrer_id' => $this->ali->id, 'milestone' => $i + 1, 'order_id' => $order->id]);
        }

        $this->breaking('select * from ' . self::sqlTable('referral_rewards'), 'order_id', $orders[0]->id, fn() => $this->giveLater());

        self::assertSame([OrderStatus::Pending, OrderStatus::Fulfilled], [$orders[0]->refresh()->status, $orders[1]->refresh()->status]);
        $this->assertLogged("The referral reward of order {$orders[0]->id}");
    }

    public function testAServersLeftClients(): void
    {
        $other = $this->fakeServer('هلند');
        foreach ([$this->server, $other] as $server) {
            MigrationLeftover::query()->create(['server_id' => $server->id, 'remote_name' => 'left_1']);
        }

        $this->breaking('select * from ' . self::sqlTable('migration_leftovers'), 'server_id', $this->server->id, fn() => $this->service(MigrationsTask::class)->run());

        self::assertSame([$this->server->id], MigrationLeftover::pending()->pluck('server_id')->all());
        $this->assertLogged("The clients left on {$this->server->name} could not be removed");
    }

    /**
     * A service its server's sync cannot read, or finish the cut move of: the one after it is read — in that run and, where a
     * run has time for one alone, before it in the next. It is not said to have been read.
     */
    #[DataProvider('syncs')]
    public function testAServiceOfASyncedServer(bool $lists, bool $moving): void
    {
        FakeProvider::$lists = $lists;
        [$broken, $next] = $this->syncedPair();
        if ($moving) {
            Subscription::query()->whereKey($broken->id)->toBase()->update(['moving' => 'of-another-key']);
        }

        $this->breaking('update ' . self::sqlTable('subscriptions'), 'id', $broken->id, fn() => $this->service(SyncSubscriptionsTask::class)->run());

        self::assertSame([null, Traffic::GIGABYTE], [$broken->refresh()->last_synced_at, $next->refresh()->download_bytes]);
        $this->assertLogged("subscription {$broken->id} (ali_1)");
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function syncs(): iterable
    {
        yield 'a panel that lists its clients' => [true, false];
        yield 'a panel asked for each' => [false, false];
        yield 'a move cut short' => [true, true];
    }

    public function testAServiceThatFillsASyncsTimeLeavesTheNextRunToTheOthers(): void
    {
        FakeProvider::$lists = false;
        [$broken, $next] = $this->syncedPair();
        Budget::setTestNow(1000.0);
        $asked = [];
        FakeProvider::$onCall = static function (int $server, string $call, ?string $name) use (&$asked): void {
            if ($call !== 'findClient') {
                return;
            }
            $asked[] = $name;
            Budget::setTestNow(2000.0);
            if ($name === 'ali_1') {
                throw new \LogicException('nobody foresaw this');
            }
        };
        $this->logs();

        foreach ([1, 2] as $run) {
            Budget::setTestNow(1000.0);
            Carbon::setTestNow(now()->addMinutes(15));
            $this->service(ProvisioningService::class)->syncServer($this->server, 1500.0);
        }

        self::assertSame(['ali_1', 'ali_2'], $asked);
        self::assertSame([null, Traffic::GIGABYTE], [$broken->refresh()->last_synced_at, $next->refresh()->download_bytes]);
    }

    public function testADatabaseNoConnectionCanBeMadeToEndsTheRun(): void
    {
        [$first, $next] = [$this->topUpOrder($this->ali, '50000.00'), $this->topUpOrder($this->ali, '60000.00')];
        Carbon::setTestNow(now()->addMinutes(ScheduleSettings::ORDER_MINUTES));
        $gone = new QueryException('mysql', 'update `orders`', [], new \PDOException('SQLSTATE[HY000] [2002] Connection refused'));

        $thrown = null;
        try {
            $this->breaking('update ' . self::sqlTable('orders'), 'id', $first->id, fn() => $this->service(ExpireOrdersTask::class)->run(), with: $gone);
        } catch (QueryException $e) {
            $thrown = $e;
        }

        self::assertSame($gone, $thrown);
        self::assertSame(OrderStatus::Pending, $next->refresh()->status);
    }

    /**
     * `$work` done while every statement that begins with `$sql` and asks for a row whose `$column` is that id, or one of
     * those, fails on something no code expects.
     *
     * @param int|list<int> $id
     */
    private function breaking(string $sql, string $column, int|array $id, \Closure $work, ?\Throwable $with = null): void
    {
        $state = new \ArrayObject(['on' => true, 'met' => 0]);
        $this->logs();
        $this->db()->beforeExecuting(static function (string $query, array $bindings) use ($state, $sql, $column, $id, $with): void {
            $at = strpos($query, "\"{$column}\" = ?");
            if ($state['on'] && $at !== false && str_starts_with($query, $sql) && in_array($bindings[substr_count($query, '?', 0, $at)], (array) $id, true)) {
                $state['met']++;
                throw $with ?? new \LogicException('nobody foresaw this');
            }
        });
        try {
            $work();
        } finally {
            $state['on'] = false;
        }
        self::assertGreaterThan(0, $state['met'], 'nothing broke');
    }

    /** @return array{Subscription, Subscription} Two services never read yet; the second has used a gigabyte, by its panel */
    private function syncedPair(): array
    {
        [$first, $second] = array_map(fn(string $name): Subscription => $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, $name)), ['ali_1', 'ali_2']);
        FakeProvider::put($this->server, new ClientInfo('ali_2', true, downloadBytes: Traffic::GIGABYTE, totalBytes: $second->traffic_limit_bytes));

        return [$first, $second];
    }

    private function assertLogged(string $words): void
    {
        self::assertTrue($this->logs()->hasErrorThatContains($words), 'said in the log');
    }

    /** A new customer's payment opened on the method's gateway. */
    private function topUp(PaymentMethod $method): Payment
    {
        $orders = $this->service(OrderService::class);
        $customer = $this->customer(['telegram_id' => 5000 + User::query()->count()]);

        return $this->service(Checkout::class)->pay($customer, $method, OrderType::WalletTopUp, '50000', static fn(?OrderKey $key): Order => $orders->openTopUp($customer, 50000, $key), null)->payment()->refresh();
    }

    private function charge(User $user, int $bot): void
    {
        (new UsageCharge())->forceFill([
            'bot_id' => $bot,
            'user_id' => $user->id,
            'server_id' => $this->server->id,
            'bytes' => Traffic::GIGABYTE,
            'amount' => '5000',
            'gb_price' => '5000.00',
            'pool_bytes' => 0,
            'created_at' => JalaliMonth::now()->previous()->start->copy()->addDay(),
        ])->save();
    }

    /** @return array{Order, Order} Two free services' orders made and never settled */
    private function leftOpen(): array
    {
        $orders = $this->service(OrderService::class);

        return [$orders->openGift($this->ali, $this->plan, $this->server), $orders->openGift($this->ali, $this->plan, $this->server)];
    }

    /** The task's run once what was left open is a dead process's. */
    private function giveLater(): void
    {
        Carbon::setTestNow(now()->addMinutes(5));
        $this->service(GiveGiftsTask::class)->run();
        self::assertCount(1, FakeProvider::$created);
    }
}
