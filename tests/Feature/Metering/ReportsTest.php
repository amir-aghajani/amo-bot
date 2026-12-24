<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Admin\Services\DashboardStats;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\DailyReport;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * «پرداخت به ازای مصرف» in the shop's figures: the daily report says the day's usage charges in a line of their own —
 * the traffic, what it took from wallets, the customers —, neither income nor a sale, nor is the month's `usage` order
 * that gathers them later (its customer no buyer); the main shop's report says the agents' shops' usage, an agent's
 * own report what it drew from the agency's traffic; and the dashboard's orders leave the months of usage out.
 */
final class ReportsTest extends DatabaseTestCase
{
    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        // 6 Azar 1405 just past midnight: the report is of 5 Azar (2026-11-26).
        Carbon::setTestNow(Carbon::parse('2026-11-27 00:05:00', 'Asia/Tehran')->utc());
        $this->ali = $this->customer(['username' => 'ali']);
    }

    public function testTheDaysUsageIsALineOfItsOwnNeitherIncomeNorASale(): void
    {
        $this->reportGroup();
        $sara = $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']);
        $this->charge($this->ali, 2, '10000', '2026-11-26 10:00');
        $this->charge($this->ali, 1, '5000', '2026-11-26 23:30');
        $this->charge($sara, 1, '5000', '2026-11-26 00:10');
        // The days around it count for neither.
        $this->charge($this->ali, 5, '25000', '2026-11-25 23:59');
        $this->charge($this->ali, 5, '25000', '2026-11-27 00:01');
        // Last month's usage gathered that day: no sale, nor its customer a buyer.
        $this->usageOrder($sara, '40000', '2026-11-26 09:00');
        $agent = $this->agentBot(traffic: 50);
        CurrentBot::run($agent, function () use ($agent): void {
            $this->charge($this->customer(['telegram_id' => 9292, 'first_name' => 'Reza']), 3, '15000', '2026-11-26 12:00', pool: true, bot: $agent);
        });

        self::assertTrue($this->service(DailyReport::class)->sendIfDue());

        $text = ReportMessage::query()->where('topic', Topic::Daily->value)->sole()->text;
        self::assertStringContainsString('📶 <b>پرداخت به ازای مصرف</b>: ' . Messages::bytes(4 * Traffic::GIGABYTE) . '، ' . Money::format('20000') . ' از کیف پول، ۲ مشتری', $text);
        self::assertStringContainsString('💰 <b>درآمد: ' . Money::format('0') . '</b>', $text, 'taken from wallets: no money came in');
        self::assertStringContainsString('💤 در این روز فروشی ثبت نشد.', $text, 'neither the charges nor the month\'s order are a sale');
        self::assertStringContainsString('خریداران: ۰', $text);
        self::assertStringContainsString('📶 پرداخت به ازای مصرف نماینده‌ها: ' . Messages::bytes(3 * Traffic::GIGABYTE) . '، ' . Money::format('15000') . ' از کیف پول، ۱ مشتری', $text, 'the agents\' shops at once');

        $figures = CurrentBot::run($agent, fn() => $this->service(DailyReport::class)->figures(Carbon::parse('2026-11-26 12:00', 'Asia/Tehran')));
        self::assertSame(['bytes' => 3 * Traffic::GIGABYTE, 'amount' => '15000.00', 'customers' => 1, 'pool' => 3 * Traffic::GIGABYTE], $figures->usage, 'the agent\'s own shop');
        self::assertNull($figures->agentsUsage);
        $own = CurrentBot::run($agent, function () use ($figures): string {
            $this->reportGroup(-1009876543210);
            $this->service(ShopReports::class)->daily($figures, 'daily:2026-11-26');

            return (string) ReportMessage::query()->where('topic', Topic::Daily->value)->value('text');
        });
        self::assertStringContainsString('📉 کم‌شده از آن با پرداخت به ازای مصرف: ' . Messages::bytes(3 * Traffic::GIGABYTE), $own, 'what it drew from the agency\'s traffic');
    }

    public function testTrafficDrawnFromTheAgentsAloneChargesNoCustomer(): void
    {
        $this->reportGroup();
        $agent = $this->agentBot(traffic: 50);
        [$reza, $mina] = CurrentBot::run($agent, fn(): array => [
            $this->customer(['telegram_id' => 9292, 'first_name' => 'Reza']),
            $this->customer(['telegram_id' => 9393, 'first_name' => 'Mina']),
        ]);
        // A charge of no money (Meter::settle()): the agent's traffic gave the bytes, no wallet paid.
        $this->charge($reza, 0, '0', '2026-11-26 12:00', bot: $agent, drawn: Traffic::GIGABYTE);
        $figures = fn() => $this->service(DailyReport::class)->figures(Carbon::parse('2026-11-26 12:00', 'Asia/Tehran'));
        $own = function () use ($agent, $figures): string {
            return CurrentBot::run($agent, function () use ($figures): string {
                ReportMessage::query()->delete();
                $this->reportGroup(-1009876543210);
                $this->service(ShopReports::class)->daily($figures(), 'daily:2026-11-26');

                return (string) ReportMessage::query()->where('topic', Topic::Daily->value)->value('text');
            });
        };

        $text = $own();
        self::assertStringNotContainsString('📶', $text, 'no customer charged: no line of theirs');
        self::assertStringContainsString('📉 کم‌شده از آن با پرداخت به ازای مصرف: ' . Messages::bytes(Traffic::GIGABYTE), $text, 'the agent\'s traffic all the same');
        self::assertTrue($this->service(DailyReport::class)->sendIfDue());
        self::assertStringNotContainsString('📶', ReportMessage::query()->where('topic', Topic::Daily->value)->sole()->text, 'nor in the main shop\'s');

        // Beside a charge in money: that customer alone is counted, and the traffic drawn once.
        $this->charge($mina, 1, '5000', '2026-11-26 13:00', pool: true, bot: $agent);
        $usage = CurrentBot::run($agent, $figures)->usage;
        self::assertSame(['bytes' => Traffic::GIGABYTE, 'amount' => '5000.00', 'customers' => 1, 'pool' => 2 * Traffic::GIGABYTE], $usage);
    }

    public function testADayWithoutUsageSaysNoneOfIt(): void
    {
        $this->reportGroup();
        $this->charge($this->ali, 1, '5000', '2026-11-25 12:00');

        self::assertTrue($this->service(DailyReport::class)->sendIfDue());

        $text = ReportMessage::query()->where('topic', Topic::Daily->value)->sole()->text;
        self::assertStringContainsString('💤 در این روز فروشی ثبت نشد.', $text, 'the day\'s report');
        self::assertStringNotContainsString('📶', $text);
    }

    public function testTheDashboardsOrdersLeaveTheMonthsOfUsageOut(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-26 15:00', 'Asia/Tehran')->utc());
        $server = $this->sellingServer();
        $placed = $this->purchaseOrder($this->ali, $this->plan([], $server), $server);
        $usage = $this->usageOrder($this->ali, '40000', '2026-11-26 14:00');

        $summary = $this->service(DashboardStats::class)->summary(7);

        self::assertSame(1, $summary['kpis']['orders']['value'], 'the order placed, not the month of usage');
        self::assertSame(1, array_column($summary['series'], 'orders', 'date')['2026-11-26']);
        self::assertSame([$placed->id], array_column($summary['recent_orders'], 'id'));
        self::assertNotContains($usage->id, array_column($summary['recent_orders'], 'id'));
    }

    /** A usage charge at `$at` on the shop's clock — drawn from the agent's traffic with `$pool`, or `$drawn` bytes of it. */
    private function charge(User $user, int $gb, string $amount, string $at, bool $pool = false, ?Bot $bot = null, int $drawn = 0): void
    {
        $charge = new UsageCharge();
        $charge->forceFill([
            'bot_id' => $bot->id ?? CurrentBot::id(),
            'user_id' => $user->id,
            'bytes' => $gb * Traffic::GIGABYTE,
            'amount' => $amount,
            'gb_price' => '5000.00',
            'pool_bytes' => $pool ? $gb * Traffic::GIGABYTE : $drawn,
            'created_at' => Carbon::parse($at, 'Asia/Tehran')->utc(),
        ])->save();
    }

    /** A month of usage gathered at `$at` (as UsageRollup makes it): fulfilled, paid by the wallet row. */
    private function usageOrder(User $user, string $amount, string $at): Order
    {
        $order = new Order();
        $order->forceFill([
            'user_id' => $user->id,
            'type' => OrderType::Usage,
            'status' => OrderStatus::Fulfilled,
            'amount' => $amount,
            'traffic_bytes' => 8 * Traffic::GIGABYTE,
            'fulfilled_at' => Carbon::parse($at, 'Asia/Tehran')->utc(),
            'created_at' => Carbon::parse($at, 'Asia/Tehran')->utc(),
        ])->save();
        $this->service(PaymentService::class)->recordUsage($order);

        return $order;
    }
}
