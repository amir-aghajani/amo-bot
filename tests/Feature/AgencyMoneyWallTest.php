<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Agency\Models\TrafficTransaction;
use App\Modules\Agency\Services\AgencyActions;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\EveryMoment;

/**
 * What an agent may spend and sell, to the last Toman and byte: traffic bought down to their credit and no further, their
 * customers' services out of their traffic and no further — whatever else is bought, sold or changed by the owner at the
 * same moment: the second is played whole at every moment of the first there is outside a transaction —, and nothing sold
 * from the very second their agency ends.
 */
final class AgencyMoneyWallTest extends DatabaseTestCase
{
    use EveryMoment;

    private Server $server;
    private User $agent;
    private Bot $bot;
    private PaymentMethod $wallet;

    /** The last Telegram id someone() gave. */
    private int $telegramId = 9000;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-08 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->server = $this->sellingServer();
        // 3,000 Toman a GB: 50 GB of credit.
        $this->agent = $this->agent(credit: '150000');
        $this->bot = $this->agentBot($this->agent, traffic: 0);
        $this->wallet = $this->walletMethod();
    }

    public function testTrafficIsBoughtDownToTheCreditAndNotATomanFurther(): void
    {
        $this->wallet($this->agent, '-1');
        self::assertSame(OrderStatus::Pending, $this->buysTraffic(50)->status, 'one Toman short: unpaid');
        self::assertSame(['-1.00', 0], [$this->agent->balance(), $this->bot->trafficBalance()], 'nothing moved');

        $this->wallet($this->agent, '0');
        self::assertSame(OrderStatus::Fulfilled, $this->buysTraffic(50)->status, 'to the last Toman of the credit');
        self::assertSame(['-150000.00', '0.00', Traffic::bytesOfGb(50)], [$this->agent->balance(), $this->agent->spendable(), $this->bot->trafficBalance()]);
        self::assertSame(OrderStatus::Pending, $this->buysTraffic(10)->status, 'and no more');
    }

    public function testTwoPurchasesOfTrafficThatEachFitTheCreditAndTogetherDoNotAreOne(): void
    {
        $this->atEveryMoment(function (): array {
            $agent = $this->agent(credit: '150000', overrides: ['telegram_id' => $this->someone()]);
            $bot = $agent->ownBot ?? self::fail('no shop');

            return [
                fn(): Order => $this->buysTraffic(30, $agent),
                fn(): Order => $this->buysTraffic(40, User::query()->findOrFail($agent->id)),
                static function (Order $one, Order $other, string $moment) use ($agent, $bot): void {
                    $paid = Order::query()->where('user_id', $agent->id)->where('status', OrderStatus::Fulfilled->value)->sole();
                    self::assertSame(["-{$paid->amount}", (int) $paid->traffic_bytes], [$agent->balance(), $bot->trafficBalance()], $moment);
                },
            ];
        });
    }

    /** The owner takes the credit away, or ends the agency, while the agent's purchase is on its way: judged by what it is as it is paid. */
    public function testCreditTakenAwayAsTheAgentBuysIsNotSpent(): void
    {
        foreach ([
            'the credit taken away' => static fn(User $agent) => User::query()->whereKey($agent->id)->update(['credit_limit' => 0]),
            'the agency ended' => fn(User $agent) => $this->service(AgencyActions::class)->revoke(User::query()->findOrFail($agent->id), null),
        ] as $case => $change) {
            $agent = $this->agent(credit: '150000', overrides: ['telegram_id' => $this->someone()]);
            $changed = false;
            // Ordered with the credit there; gone before the wallet pays.
            $order = $this->whileListening('eloquent.created: ' . Order::class, static function (Order $order) use ($change, $agent, &$changed): void {
                if (!$changed) {
                    $changed = true;
                    $change($agent);
                }
            }, fn(): Order => $this->buysTraffic(30, $agent));

            self::assertTrue($changed);
            self::assertSame([OrderStatus::Pending, '0.00'], [$order->status, $agent->balance()], $case);
        }
    }

    public function testTwoSalesThatEachFitTheTrafficAndTogetherDoNotAreOne(): void
    {
        $plan = CurrentBot::run($this->bot, fn(): Plan => $this->plan(['traffic_gb' => 30, 'price' => '90000'], $this->server));
        $this->atEveryMoment(function () use ($plan): array {
            $this->traffic($this->bot, 50);
            [$first, $second] = CurrentBot::run($this->bot, fn(): array => array_map(function () use ($plan): Order {
                $order = $this->service(OrderService::class)->openPurchase($this->customer(['telegram_id' => $this->someone()]), $plan, $this->server);
                $this->service(OrderService::class)->markPaid($order);

                return $order;
            }, [1, 2]));
            $deliver = fn(Order $order): \Closure => fn(): bool => CurrentBot::run($this->bot, fn(): bool => $this->service(OrderService::class)->deliver(Order::query()->findOrFail($order->id)));

            return [$deliver($first), $deliver($second), function (bool $one, bool $other, string $moment) use ($first, $second): void {
                self::assertEqualsCanonicalizing([OrderStatus::Fulfilled->value, OrderStatus::Failed->value], [$first->refresh()->status->value, $second->refresh()->status->value], $moment);
                self::assertSame(Traffic::bytesOfGb(20), $this->bot->trafficBalance(), $moment);
                self::assertSame(1, TrafficTransaction::query()->whereIn('order_id', [$first->id, $second->id])->count(), $moment);
            }];
        });
        self::assertSame(count(FakeProvider::$created), CurrentBot::run($this->bot, static fn(): int => Order::query()->where('status', OrderStatus::Fulfilled->value)->count()), 'a client for each one delivered, none for the other');
    }

    /** The end is a moment on the shop's clock, judged as it passes — before the hourly task writes it down. */
    public function testTheShopSellsUntilTheVerySecondItsAgencyEnds(): void
    {
        $this->traffic($this->bot, 100);
        $end = Carbon::parse('2026-10-09T00:00:00+03:30')->utc();
        $this->sellingTerms($this->bot, $end);
        $order = fn(): Order => CurrentBot::run(Bot::query()->findOrFail($this->bot->id), fn(): Order => $this->service(OrderService::class)->openTopUp($this->customer(['telegram_id' => $this->someone()]), 50000));

        Carbon::setTestNow($end->copy()->subSecond());
        self::assertSame(OrderStatus::Pending, $order()->status);

        Carbon::setTestNow($end);
        $this->expectException(SellingSuspendedException::class);
        $order();
    }

    /** `$gb` of traffic ordered by the agent and paid from their wallet, as it came out. */
    private function buysTraffic(int $gb, ?User $agent = null): Order
    {
        $order = $this->service(OrderService::class)->openTraffic($agent ?? $this->agent, $gb);
        $this->service(PaymentService::class)->createForOrder($order, $this->wallet);

        return $order->refresh();
    }

    /** A Telegram id nobody has. */
    private function someone(): int
    {
        return ++$this->telegramId;
    }
}
