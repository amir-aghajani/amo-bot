<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Scheduling\Budget;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\ServerFreezes;
use App\Modules\Subscriptions\Tasks\NextPeriodTask;
use App\Modules\Subscriptions\Tasks\ServerFreezesTask;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * What a service gives back once its server's services were frozen for a while («توقف سرویس‌ها») is what it would have given
 * back had they not been: the same history is played with days of freezes put in and without them, and what is left of
 * the service, what deleting it refunds and what refunding an order takes off come out the same.
 */
final class FrozenServiceRefundsTest extends HttpTestCase
{
    private User $ali;
    private Server $server;
    private Plan $plan;

    /** The days the service was frozen for so far: the moments of its history come that much later. */
    private int $frozen = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 12:00:00');
        Budget::setTestNow(microtime(true));
        $this->fakePanel();
        $this->telegram();
        $this->withoutQr();
        $this->extrasOnSale();
        $this->extraDevicesOnSale();
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
    }

    /** @param array<int, int> $freezes The day of each freeze => its days */
    #[DataProvider('freezes')]
    public function testDeletingItRefundsWhatItWouldHave(array $freezes): void
    {
        $play = fn(string $name, array $freezes): array => $this->history($name, $freezes, [
            8 => fn(Subscription $service) => $this->paidExtra($service, ExtraKind::Time, 7, '5000'),
            // Queued behind the period in use, which ends on day 37.
            15 => fn(Subscription $service) => $this->renewed($service, $this->plan),
            40 => fn(Subscription $service) => $this->paidExtra($service, ExtraKind::Devices, 1, '8000'),
            50 => fn(Subscription $service): array => $this->service(RefundQuotes::class)->quote($service)->toArray(),
        ]);

        $plain = $play('plain', []);
        self::assertSame(['0.0000', '0.0000', '0.5666', '0.6296'], array_column($plain['orders'], 'left'), '17 of the 30 days renewed, and of the 27 of the devices');
        $quote = $play('frozen', $freezes);
        self::assertSame(array_column($plain['orders'], 'worth'), array_column($quote['orders'], 'worth'));
        self::assertSame($plain['amount'], $quote['amount']);
    }

    /** @return iterable<string, array{array<int, int>}> */
    public static function freezes(): iterable
    {
        yield 'before the renewal' => [[10 => 9]];
        yield 'while it was queued' => [[20 => 9]];
        yield 'once its period began' => [[38 => 9]];
        yield 'since the devices' => [[45 => 9]];
        yield 'over and over' => [[3 => 2, 20 => 5, 39 => 11, 44 => 1]];
    }

    /** @param array<int, int> $freezes */
    #[DataProvider('freezesAfterTheRenewal')]
    public function testARefundedRenewalThatNeverEndedGivesTheDaysBack(array $freezes): void
    {
        $forever = $this->plan(['name' => 'بی‌زمان', 'duration_hours' => 0], $this->server);
        $left = $this->history('ali_1', $freezes, [
            10 => fn(Subscription $service) => $this->renewed($service, $forever),
            14 => fn(Subscription $service) => $this->renewed($service, $forever),
            20 => fn(Subscription $service) => $this->refunded($service, 0),
            25 => function (Subscription $service): string {
                self::assertFalse($service->hasTerm(), 'the other renewal stands');
                $this->refunded($service, 1);

                return (string) now()->diffInHours($service->refresh()->expires_at);
            },
        ]);

        self::assertSame('120', $left, 'five of the thirty days, whichever renewal was refunded first');
    }

    /** @return iterable<string, array{array<int, int>}> */
    public static function freezesAfterTheRenewal(): iterable
    {
        yield 'never frozen' => [[]];
        yield 'between the two' => [[12 => 9]];
        yield 'after both' => [[16 => 9]];
        yield 'between their refunds' => [[22 => 9]];
        yield 'each time' => [[5 => 1, 12 => 2, 16 => 3, 22 => 4]];
    }

    public function testARefundWhileItIsFrozenGivesTheDaysLeftAsItStopped(): void
    {
        $forever = $this->plan(['name' => 'بی‌زمان', 'duration_hours' => 0], $this->server);
        $service = $this->bought('ali_1');
        $this->day(10);
        $this->renewed($service, $forever);
        $this->day(12);
        $this->freezing(true);
        $this->frozen = 6;
        $this->day(12);
        $this->refunded($service->refresh(), 0);
        self::assertSame(18.0, now()->diffInDays($service->refresh()->expires_at), 'eighteen were left of the thirty');

        $this->frozen = 9;
        $this->day(12);
        $this->freezing(false);
        self::assertSame(18.0, now()->diffInDays($service->refresh()->expires_at));
    }

    /** @param int $on The day it is deleted on, its server frozen for nine days by then */
    #[DataProvider('daysItIsFrozenOn')]
    public function testDeletingItWhileItIsFrozenRefundsWhatItWouldHave(int $on): void
    {
        $quoted = fn(string $name, int $frozen): array => $this->history($name, [], [
            8 => fn(Subscription $service) => $this->paidExtra($service, ExtraKind::Time, 7, '5000'),
            // Queued behind the period in use, which ends on day 37.
            15 => fn(Subscription $service) => $this->renewed($service, $this->plan),
            $on => function (Subscription $service) use ($on, $frozen): array {
                if ($frozen > 0) {
                    $this->freezing(true);
                    $this->frozen = $frozen;
                    $this->day($on);
                }

                return $this->service(RefundQuotes::class)->quote($service->refresh())->toArray();
            },
        ]);

        $plain = $quoted('plain', 0);
        $frozen = $quoted('frozen', 9);
        self::assertSame([$plain['amount'], array_column($plain['orders'], 'left')], [$frozen['amount'], array_column($frozen['orders'], 'left')]);
    }

    /** @return iterable<string, array{int}> */
    public static function daysItIsFrozenOn(): iterable
    {
        yield 'in the period it was bought with' => [20];
        yield 'past the days of the period, by the clock' => [30];
        yield 'in the one renewed' => [50];
    }

    /**
     * @param array<int, string> $orders What is given on which day
     * @param array<int, int> $freezes
     */
    #[DataProvider('ordersAroundTheQueue')]
    public function testWhatIsGivenBeforeAndAfterAQueueBeganIsUsedInTheOrderItWas(array $orders, array $freezes): void
    {
        $events = array_map(fn(string $what): \Closure => fn(Subscription $service) => $what === 'renewal' ? $this->renewed($service, $this->plan) : $this->paidExtra($service, ExtraKind::Time, 7, '5000'), $orders)
            + [50 => fn(Subscription $service): array => $this->service(RefundQuotes::class)->quote($service)->toArray()];
        $left = fn(string $name, array $freezes): array => array_column($this->history($name, $freezes, $events)['orders'], 'left');
        self::assertSame($left('plain', []), $left('frozen', $freezes));
    }

    /** @return iterable<string, array{array<int, string>, array<int, int>}> */
    public static function ordersAroundTheQueue(): iterable
    {
        yield 'days bought while the renewal waited' => [[15 => 'renewal', 28 => 'days'], [45 => 9]];
        yield 'days bought once it began' => [[15 => 'renewal', 33 => 'days'], [45 => 9]];
    }

    public function testAServiceBroughtBackIsMeasuredFromThen(): void
    {
        $quoted = fn(string $name, array $freezes): array => $this->history($name, $freezes, [
            10 => function (Subscription $service): void {
                FakeProvider::mirror((clone $service)->forceFill(['download_bytes' => $service->traffic_limit_bytes]));
                $this->service(ProvisioningService::class)->inspect($service);
                self::assertSame(SubscriptionStatus::Expired, $service->status);
            },
            12 => fn(Subscription $service) => $this->renewed($service, $this->plan),
            20 => fn(Subscription $service): array => $this->service(RefundQuotes::class)->quote($service)->toArray(),
        ]);
        $plain = $quoted('plain', []);
        $frozen = $quoted('frozen', [15 => 9]);
        self::assertSame([$plain['amount'], array_column($plain['orders'], 'left')], [$frozen['amount'], array_column($frozen['orders'], 'left')]);
    }

    public function testAPeriodThatBeganLateForItsPanelRefundsWhatItWouldHave(): void
    {
        $quoted = fn(string $name, array $freezes): array => $this->history($name, $freezes, [
            10 => fn(Subscription $service) => $this->renewed($service, $this->plan),
            // The period in use ends on day 30, its panel down: the owner stops the services for that.
            29 => fn(Subscription $service) => FakeProvider::$down = [$this->server->id],
            33 => function (Subscription $service): void {
                FakeProvider::$down = [];
                $this->server->refresh()->forceFill(['last_error' => null])->save();
                $this->service(ServerFreezesTask::class)->run();
                $this->service(NextPeriodTask::class)->run();
                self::assertNull($service->refresh()->period_ends_at);
            },
            34 => fn(Subscription $service) => $this->service(ProvisioningService::class)->grant($service, 6, 0),
            45 => fn(Subscription $service): array => $this->service(RefundQuotes::class)->quote($service)->toArray(),
        ]);
        $plain = $quoted('plain', []);
        $frozen = $quoted('frozen', [33 => 10]);
        self::assertSame([$plain['amount'], array_column($plain['orders'], 'left')], [$frozen['amount'], array_column($frozen['orders'], 'left')]);
    }

    /**
     * A service bought on day 0 and what becomes of it: `$events` by the day they come on, each given the service, with
     * the server frozen for the days of `$freezes` on the day each has. What the last event gave is given back.
     *
     * @param array<int, int> $freezes
     * @param non-empty-array<int, \Closure(Subscription): mixed> $events
     */
    private function history(string $name, array $freezes, array $events): mixed
    {
        $this->frozen = 0;
        $service = $this->bought($name);
        $given = null;
        foreach (range(1, max(array_keys($events))) as $day) {
            $this->day($day);
            if (isset($freezes[$day])) {
                $this->freezing(true);
                $this->frozen += $freezes[$day];
                $this->day($day);
                $this->freezing(false);
            }
            $this->service(NextPeriodTask::class)->run();
            if (isset($events[$day])) {
                $given = $events[$day]($service->refresh());
            }
        }

        return $given;
    }

    /** The clock on the day `$day` of the service's history, its freezes aside. */
    private function day(int $day): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00')->addDays($day + $this->frozen));
    }

    private function bought(string $name): Subscription
    {
        $this->day(0);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, $name, ['starts_at' => now(), 'expires_at' => now()->addDays(30), 'download_bytes' => 0]));
        $this->purchaseOrder($this->ali, $this->plan, $this->server, [
            'type' => OrderType::Purchase, 'status' => OrderStatus::Fulfilled, 'subscription_id' => $service->id, 'amount' => $this->plan->price,
            'fulfilled_at' => now(), 'delivered_bytes' => $this->plan->trafficBytes(), 'delivered_hours' => $this->plan->duration_hours,
        ]);

        return $service;
    }

    private function renewed(Subscription $service, Plan $plan): void
    {
        $this->service(WalletService::class)->credit($service->user, $plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($service->user, $service, $plan, RenewalMethod::Extend);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
    }

    /** The service's renewal `$which` (0: its first) refunded. */
    private function refunded(Subscription $service, int $which): void
    {
        $order = Order::query()->where('subscription_id', $service->id)->where('type', OrderType::Renewal->value)->orderBy('id')->skip($which)->firstOrFail();
        $this->service(PaymentActions::class)->refund(Payment::query()->where('order_id', $order->id)->firstOrFail(), $this->panelActor(), null);
        self::assertNotNull($order->refresh()->taken_back_at);
    }

    /** The server's services frozen, or let run again, and their panel asked for each. */
    private function freezing(bool $frozen): void
    {
        $freezes = $this->service(ServerFreezes::class);
        $server = $this->server->refresh();
        $frozen ? $freezes->freeze($server, ['notify' => false], $this->panelActor()) : $freezes->unfreeze($server, $this->panelActor());
        $this->service(ServerFreezesTask::class)->run();
    }
}
