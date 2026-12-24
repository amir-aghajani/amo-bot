<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Core\Scheduling\Budget;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Providers\Models\Server;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Rewards\Enums\WheelRefusal;
use App\Modules\Rewards\Exceptions\WheelRefusedException;
use App\Modules\Rewards\Models\WheelSpin;
use App\Modules\Rewards\Services\LuckyWheel;
use App\Modules\Store\Services\CustomerWalletTransfers;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Tasks\AutoRenewTask;
use App\Modules\Telegram\Messages;
use App\Modules\Users\Contracts\UnpaidUsage;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Models\WalletTransfer;
use App\Modules\Users\Services\WalletService;
use App\Modules\Users\Services\WalletTransfers;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * Money never leaves a wallet past what its customer's metered services used and it has not paid yet (Users' UnpaidUsage,
 * Metering's UnpaidUsageCharges): the usage is charged first — once, on lines of its own, before the transaction that
 * moves the money —, so a transfer, a purchase, a manual order, a top-up's refund and the wheel's cost are refused by the
 * balance that is left, with nothing half made; an automatic renewal leaves aside what is owed. What the charge leaves
 * the wallet unable to pay for is switched off by the meter's next minute, as ever. A customer who owes nothing costs one
 * read; an agent's shop charges its own price and draws its agent's traffic.
 */
final class UnpaidUsageTest extends DatabaseTestCase
{
    use MeteredServices;

    private const GB = Traffic::GIGABYTE;

    private User $ali;
    private Server $server;
    private Plan $usage;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->usage = $this->usagePlan($this->server);
        $this->ali = $this->customer(['username' => 'ali']);
        $this->charging();
        $this->walletTransfersOn();
    }

    protected function tearDown(): void
    {
        $this->service(Budget::class)->turn(null);

        parent::tearDown();
    }

    public function testATransferSendsNoMoreThanTheUsageLeaves(): void
    {
        $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
        $this->wallet($this->ali, '100000');
        $service = $this->owing($this->ali, 'ali_1');

        $refused = $this->refusedWith(fn() => $this->transfers()->transfer($this->ali, $sara, '100000'));

        self::assertSame(['amount' => [sprintf(WalletTransfers::SHORT, Money::format('55000'))]], $refused);
        self::assertSame(['55000.00', '0.00', 0], [$this->ali->balance(), $sara->balance(), WalletTransfer::query()->count()], 'the usage charged, nothing sent');
        self::assertSame(sprintf(Meter::LINE, 'ali_1', Messages::bytes(9 * self::GB)), $this->lastLine($this->ali)->description, 'their history says what took it');

        $this->transfers()->transfer($this->ali, $sara, '55000');
        self::assertSame(['0.00', '55000.00'], [$this->ali->balance(), $sara->balance()]);

        // The minute after: nothing more to charge, and the service its wallet pays for no more goes off, its customer told.
        $this->minute();
        $this->minute();
        self::assertSame(['0.00', 1], [$this->ali->balance(), UsageCharge::query()->count()], 'never a debt, never charged twice');
        $service->refresh();
        self::assertSame([Meter::WALLET, true, 0], [$service->meter_off_reason, $service->meter_panel_off, $service->meter_unbilled_bytes]);
        self::assertSame([['name' => 'ali_1', 'enabled' => false]], FakeProvider::$enabled);
        self::assertSame(1, $this->notices(NoticeType::UsageOff));
    }

    public function testWhatMayBeSentIsWhatTheUsageLeaves(): void
    {
        $this->wallet($this->ali, '100000');
        $this->owing($this->ali, 'ali_1');
        self::assertSame('55000.00', $this->transfers()->most($this->ali));
        self::assertSame('55000.00', $this->service(CustomerWalletTransfers::class)->offer($this->ali)['most'] ?? null);
        self::assertSame(['100000.00', 0], [$this->ali->balance(), UsageCharge::query()->count()], 'the website\'s wallet page only reads: nothing charged by opening it');

        // 5,000 left of the wallet once the next 10 GB are charged: under the shop's least transfer.
        $this->owing($this->ali, 'ali_2', 10);
        $refused = $this->refusedWith(fn() => $this->transfers()->check($this->ali));

        self::assertSame(['amount' => [sprintf(WalletTransfers::TOO_LITTLE, Money::format('10000'))]], $refused);
        self::assertSame(['100000.00', 0], [$this->ali->balance(), UsageCharge::query()->count()], 'nor by asking whom to send to');
    }

    public function testAPurchaseTheUsageLeavesTooLittleForOrdersNothing(): void
    {
        $this->wallet($this->ali, '100000');
        $this->owing($this->ali, 'ali_1');
        $month = $this->plan(['price' => '100000.00'], $this->server);

        $short = $this->pay($this->ali, $month, 'key-1');

        self::assertSame(CheckoutOutcome::Short, $short->outcome);
        self::assertSame(['55000.00', '45000.00'], [$short->shortfall()->balance, $short->shortfall()->missing], 'what a top-up must bring, the usage counted');
        self::assertSame([0, 0, '55000.00'], [Order::query()->count(), Payment::query()->count(), $this->ali->balance()], 'no order left half made');

        // Topped up by what it said, the same request pays.
        $this->service(WalletService::class)->credit($this->ali, '45000', 'شارژ');
        $paid = $this->pay($this->ali, $month, 'key-1');

        self::assertSame([CheckoutOutcome::Settled, OrderStatus::Fulfilled], [$paid->outcome, $paid->order()->status]);
        self::assertSame(['0.00', 1], [$this->ali->balance(), UsageCharge::query()->count()]);
    }

    public function testOnlyTheWalletsMoneyBringsTheCharge(): void
    {
        $this->wallet($this->ali, '100000');
        $this->owing($this->ali, 'ali_1');

        $this->pay($this->ali, $this->plan(['price' => '90000.00'], $this->server), 'key-1', $this->cardMethod());
        $this->pay($this->ali, $this->plan(['name' => 'رایگان', 'price' => '0.00'], $this->server), 'key-2');

        self::assertSame(['100000.00', 0], [$this->ali->balance(), UsageCharge::query()->count()], 'a card pays, or nothing does: the usage waits for its least charge');
    }

    public function testAManualOrderFromTheWalletIsRefusedByWhatTheUsageLeaves(): void
    {
        $this->wallet($this->ali, '100000');
        $this->owing($this->ali, 'ali_1');
        $input = ['plan_id' => $this->plan([], $this->server)->id, 'server_id' => $this->server->id, 'payment' => 'wallet', 'amount' => '80000'];

        $refused = $this->refusedWith(fn() => $this->service(ManualOrders::class)->make($this->ali, $this->panelActor(), $input, 'manual-1'));

        self::assertSame(['amount' => [sprintf(ManualOrders::WALLET_SHORT, Messages::balance('55000.00'), Money::format('25000'))]], $refused);
        self::assertSame([0, '55000.00'], [Order::query()->count(), $this->ali->balance()]);
    }

    public function testAnAutomaticRenewalLeavesWhatTheUsageOwes(): void
    {
        $service = $this->renewing('ali_term');
        $this->owing($this->ali, 'ali_1');
        $this->wallet($this->ali, '164999');

        $this->service(AutoRenewTask::class)->run();
        $this->service(AutoRenewTask::class)->run();

        self::assertSame(0, Order::query()->count(), 'a Toman short of the price and the usage: no order');
        self::assertSame([1, '119999.00', 1], [$this->notices(NoticeType::AutoRenewShort), $this->ali->balance(), UsageCharge::query()->count()], 'told once, by the balance the usage left');

        $this->wallet($this->ali, '120000');
        $this->service(AutoRenewTask::class)->run();
        self::assertSame([OrderStatus::Fulfilled, $service->id], [Order::query()->sole()->status, Order::query()->sole()->subscription_id]);
        self::assertSame('0.00', $this->ali->balance());
    }

    public function testAnAutomaticRenewalTheWalletPaysBesideTheUsageChargesNoneOfIt(): void
    {
        $this->renewing('ali_term');
        $service = $this->owing($this->ali, 'ali_1');
        $this->wallet($this->ali, '165000');

        $this->service(AutoRenewTask::class)->run();

        self::assertSame(OrderStatus::Fulfilled, Order::query()->sole()->status);
        self::assertSame(['45000.00', 0], [$this->ali->balance(), UsageCharge::query()->count()], 'what the usage owes is there still');
        self::assertSame(9 * self::GB, $service->refresh()->meter_unbilled_bytes);
    }

    public function testATopUpSpentOnUsageIsNotRefunded(): void
    {
        $payment = $this->paidByCard($this->topUpOrder($this->ali, '100000.00'));
        $this->owing($this->ali, 'ali_1');

        $this->assertRefundRefused(RefundRefusedException::topUpSpent('55000.00'), $payment);
        self::assertSame(['55000.00', 1], [$this->ali->balance(), UsageCharge::query()->count()]);

        $this->service(WalletService::class)->credit($this->ali, '45000', 'شارژ');
        $this->service(PaymentActions::class)->refund($payment, $this->panelActor(), null);
        self::assertSame([PaymentStatus::Refunded, '0.00'], [$payment->refresh()->status, $this->ali->balance()], 'all of it there again: it goes back');
    }

    public function testACommissionItsReferrerSpentOnUsageIsNotTakenBack(): void
    {
        $this->referralProgram();
        $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara', 'referred_by' => $this->ali->id]);
        $payment = $this->paidByCard($this->topUpOrder($sara, '500000.00'));
        self::assertSame('50000.00', $this->ali->balance(), 'the commission it earned');
        $this->owing($this->ali, 'ali_1');

        $this->assertRefundRefused(RefundRefusedException::commissionSpent('5000.00'), $payment);

        self::assertSame(['5000.00', '500000.00', 1], [$this->ali->balance(), $sara->balance(), ReferralCommission::query()->count()], 'the usage charged, nothing refunded');
    }

    public function testTheWheelsCostIsNotPaidWithWhatTheUsageOwes(): void
    {
        $this->wheelOn(['wheel_cost' => 60_000]);
        $this->wheelPrize();
        $this->wallet($this->ali, '100000');
        $this->owing($this->ali, 'ali_1');

        try {
            $this->service(LuckyWheel::class)->spin($this->ali);
            self::fail('a short wallet spins nothing');
        } catch (WheelRefusedException $e) {
            self::assertSame([WheelRefusal::Short, '55000.00'], [$e->reason, $e->balance]);
        }
        self::assertSame(0, WheelSpin::query()->count());

        $this->wheelOn();
        $this->owing($this->ali, 'ali_2');
        $this->service(LuckyWheel::class)->spin($this->ali);
        self::assertSame(1, UsageCharge::query()->count(), 'a free spin takes nothing, and brings no charge');
    }

    public function testEachServiceIsChargedOnceInATransactionOfItsOwnBeforeTheMoneyMoves(): void
    {
        $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
        $payment = $this->paidByCard($this->topUpOrder($this->ali, '500000.00'));
        $ground = $this->db()->transactionLevel();
        $this->wheelOn(['wheel_cost' => 1_000]);
        $this->wheelPrize();
        $doors = [
            'a transfer' => fn() => $this->transfers()->transfer($this->ali, $sara, '10000'),
            'a purchase' => fn() => $this->pay($this->ali, $this->plan(['price' => '10000.00'], $this->server), 'key-1'),
            'a spin' => fn() => $this->service(LuckyWheel::class)->spin($this->ali),
            'a refund' => fn() => $this->assertRefundRefused(null, $payment),
        ];

        $used = 0;
        foreach ($doors as $door => $open) {
            $this->owing($this->ali, "ali_{$used}_1", 1);
            $this->owing($this->ali, "ali_{$used}_2", 1);
            $levels = [];
            $this->whileListening('eloquent.created: ' . UsageCharge::class, function () use (&$levels): void {
                $levels[] = $this->db()->transactionLevel();
            }, $open);
            $used += 2;

            self::assertSame([$ground + 1, $ground + 1], $levels, "{$door}: two services, two charges, neither inside its transaction");
            self::assertSame($used, UsageCharge::query()->count(), $door);
        }

        $this->service(UnpaidUsage::class)->charge($this->ali);
        $this->minute();
        self::assertSame($used, UsageCharge::query()->count());
        self::assertSame($used * 5000, (int) WalletTransaction::query()->where('description', 'like', 'مصرف سرویس%')->sum('amount'), 'every GB once');
        self::assertSame(0, (int) Subscription::query()->sum('meter_unbilled_bytes'));
    }

    public function testACustomerWhoOwesNothingCostsOneRead(): void
    {
        $this->wallet($this->ali, '100000');
        $this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_term');
        $queries = $this->read(fn() => $this->unpaid()->charge($this->ali));
        self::assertCount(1, $queries, implode("\n", $queries));

        $service = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_1');
        self::assertCount(1, $this->read(fn() => $this->unpaid()->charge($this->ali)), 'nothing used');

        // Under a Toman: its plan's price is read, no row is locked, and it waits for the next charge.
        $service->forceFill(['meter_unbilled_bytes' => 1000])->save();
        $queries = $this->read(fn() => $this->unpaid()->charge($this->ali));
        self::assertCount(2, $queries, implode("\n", $queries));
        self::assertSame(['0', 0, 1000], [$this->unpaid()->owed($this->ali), UsageCharge::query()->count(), $service->refresh()->meter_unbilled_bytes]);
        self::assertSame('100000.00', $this->ali->balance());
    }

    public function testNoPanelIsAskedAndALowWalletIsTold(): void
    {
        $this->charging(['payg_warn_gb' => 12]);
        $this->wallet($this->ali, '100000');
        $this->owing($this->ali, 'ali_1');
        $asked = [];
        FakeProvider::$onCall = static function (int $server, string $call) use (&$asked): void {
            $asked[] = $call;
        };
        try {
            $this->unpaid()->charge($this->ali);
            $this->unpaid()->charge($this->ali);
        } finally {
            FakeProvider::$onCall = null;
        }
        self::assertSame([], $asked, 'no panel asked');

        self::assertSame(['55000.00', 1], [$this->ali->balance(), $this->notices(NoticeType::UsageLow)], '11 GB left: told once, as after any charge');
    }

    public function testInAnAgentsShopItsOwnPriceIsChargedAndItsAgentsTrafficGivesTheBytes(): void
    {
        $bot = $this->agentBot(traffic: 100);
        $this->wallet($this->ali, '100000');
        $mine = $this->owing($this->ali, 'ali_1');
        [$sara, $reza, $theirs] = CurrentBot::run($bot, function () use ($bot): array {
            $this->charging();
            $this->walletTransfersOn();
            $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
            $this->wallet($sara, '100000');
            $plan = $this->usagePlan($this->server, ['bot_id' => $bot->id, 'gb_price' => '7000.00']);

            return [$sara, $this->customer(['telegram_id' => 7002, 'username' => 'reza']), $this->owing($sara, 'sara_1', plan: $plan)];
        });

        $refused = CurrentBot::run($bot, fn() => $this->refusedWith(fn() => $this->transfers()->transfer($sara, $reza, '100000')));

        self::assertSame(['amount' => [sprintf(WalletTransfers::SHORT, Money::format('37000'))]], $refused);
        self::assertSame(['37000.00', 0], [$sara->balance(), $theirs->refresh()->meter_unbilled_bytes], 'at the shop\'s price');
        self::assertSame(91 * self::GB, Bot::query()->findOrFail($bot->id)->trafficBalance(), 'the agent\'s traffic gave the 9 GB');
        self::assertSame(['100000.00', 9 * self::GB], [$this->ali->balance(), $mine->refresh()->meter_unbilled_bytes], 'nobody else\'s usage is charged');

        // Their own shop's rows, whichever shop asks (a panel of the main shop's).
        $theirs->forceFill(['meter_unbilled_bytes' => self::GB])->save();
        CurrentBot::run(Bot::MAIN, fn() => $this->unpaid()->charge($sara));
        self::assertSame('30000.00', $sara->balance());
        self::assertSame(90 * self::GB, Bot::query()->findOrFail($bot->id)->trafficBalance());
    }

    public function testAnAgentsCreditPaysForUsageAndPurchasesAlike(): void
    {
        $agent = $this->agent(credit: '50000', overrides: ['telegram_id' => 7001, 'username' => 'agent']);
        $this->wallet($agent, '20000');
        $this->owing($agent, 'agent_1');
        $quote = $this->plan(['price' => '30000.00'], $this->server);

        $short = $this->pay($agent, $quote, 'key-1', price: '30000');
        self::assertSame([CheckoutOutcome::Short, '-25000.00', '5000.00'], [$short->outcome, $short->shortfall()->balance, $short->shortfall()->missing]);
        self::assertSame(0, Order::query()->count());
    }

    /**
     * The shop's «پرداخت به ازای مصرف» on, a service charged from 50,000 Toman on — unless `$values` say otherwise.
     *
     * @param array<string, mixed> $values
     */
    private function charging(array $values = []): void
    {
        $this->botSettings('payg', $values + ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '50000', 'payg_warn_gb' => 0]);
    }

    /** A running metered service of `$user`'s that used `$gb` GB, read and not charged: 45,000 Toman for the 9 by default. */
    private function owing(User $user, string $name, int $gb = 9, ?Plan $plan = null): Subscription
    {
        $service = $this->meteredService($user, $plan ?? $this->usage, $this->server, $name);
        $service->forceFill(['meter_counter_bytes' => $gb * self::GB, 'meter_unbilled_bytes' => $gb * self::GB])->save();

        return $service;
    }

    /** A service by the term of Ali's, due today and renewed from the wallet: 120,000 Toman. */
    private function renewing(string $name): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $this->plan(['price' => '120000.00'], $this->server), $this->server, $name, ['auto_renew' => true, 'expires_at' => now()->addDay()]));
    }

    private function pay(User $user, Plan $plan, string $key, ?PaymentMethod $method = null, ?string $price = null): CheckoutResult
    {
        return $this->service(Checkout::class)->pay(
            $user,
            $method ?? $this->walletMethod(),
            OrderType::Purchase,
            $price ?? (string) $plan->price,
            fn(?OrderKey $request): Order => $this->service(OrderService::class)->openPurchase($user, $plan, $this->server, $request),
            $key,
        );
    }

    private function transfers(): WalletTransfers
    {
        return $this->service(WalletTransfers::class);
    }

    private function unpaid(): UnpaidUsage
    {
        return $this->service(UnpaidUsage::class);
    }

    private function minute(): void
    {
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->service(Budget::class)->turn(null);
        $this->service(MeterUsageTask::class)->run();
    }

    private function notices(NoticeType $type): int
    {
        return Notification::query()->where('type', $type->value)->count();
    }

    private function lastLine(User $user): WalletTransaction
    {
        return WalletTransaction::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    /**
     * The queries `$work` runs.
     *
     * @param \Closure(): mixed $work
     * @return list<string>
     */
    private function read(\Closure $work): array
    {
        // The change feed's word of the test's own writes goes out with the next query: not `$work`'s.
        $this->db()->select('select 1');
        $queries = [];
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        }, $work);

        return $queries;
    }

    /** Support's refund of the payment is refused, in `$why`'s words when given, the payment left paid. */
    private function assertRefundRefused(?RefundRefusedException $why, Payment $payment): void
    {
        try {
            $this->service(PaymentActions::class)->refund($payment, $this->panelActor(), null);
            self::fail('refused');
        } catch (RefundRefusedException $e) {
            if ($why !== null) {
                self::assertSame($why->getMessage(), $e->getMessage());
            }
        }
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status, 'nothing refunded');
    }
}
