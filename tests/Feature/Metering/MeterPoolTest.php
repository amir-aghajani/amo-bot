<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Accounts\Services\AccountMerger;
use App\Modules\Agency\Exceptions\TrafficShortException;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Users\Services\WalletService;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * An agent's traffic driven below zero by its shop's «پرداخت به ازای مصرف» services (TrafficPool::meter()): a sale or
 * renewal of a plan by the term finds it short and is refused for its traffic — never as «unlimited» —, while a usage
 * plan's sale, which draws nothing at delivery, is still delivered once paid, its client made switched off until the
 * agent buys traffic again.
 */
final class MeterPoolTest extends DatabaseTestCase
{
    use MeteredServices;

    private const GB = Traffic::GIGABYTE;

    private Server $server;
    private Bot $bot;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->server = $this->sellingServer();
        $this->bot = $this->agentBot(traffic: 40);
    }

    public function testATermRenewalInAPoolUsageDroveBelowZeroIsRefusedForItsTraffic(): void
    {
        CurrentBot::run($this->bot, function (): void {
            $this->botSettings('payg', ['payg_enabled' => true]);
            $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
            $plan = $this->plan(['traffic_gb' => 30], $this->server);
            $service = $this->buy($reza, $plan, $this->server)->subscription ?? self::fail('No service delivered.');
            // Its shop's metered services used 15 GB more than the 10 left.
            $this->service(TrafficPool::class)->meter($this->bot, 15 * self::GB, 'sara_1');
            self::assertSame(-5 * self::GB, $this->bot->trafficBalance());

            $this->service(WalletService::class)->credit($reza, $plan->price, 'test');
            try {
                $order = $this->service(OrderService::class)->openRenewal($reza, $service->refresh(), $plan, RenewalMethod::Extend, replacesSeen: CustomerRenewal::ahead($service)->modelKeys());
                $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
                self::assertSame(OrderStatus::Failed, $order->refresh()->status);
                $reason = (string) $order->notes;
            } catch (TrafficShortException $e) {
                $reason = $e->getMessage();
            }

            self::assertStringStartsWith('حجم نمایندگی کافی نیست', $reason, 'refused for its traffic');
            self::assertStringNotContainsString(TrafficShortException::UNLIMITED, $reason);
            self::assertSame(-5 * self::GB, $this->bot->trafficBalance(), 'nothing drawn');
        });
    }

    public function testAUsageSaleDeliveredOnceThePoolHitZeroIsMadeSwitchedOffAndDrawsNothing(): void
    {
        CurrentBot::run($this->bot, function (): void {
            $this->botSettings('payg', ['payg_enabled' => true]);
            $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
            $this->wallet($sara, '50000');
            $plan = $this->usagePlan($this->server);
            // Sold while the agent had traffic; paid once the shop's usage had taken it below zero.
            $order = $this->service(OrderService::class)->openPurchase($sara, $plan, $this->server);
            $this->service(TrafficPool::class)->meter($this->bot, 41 * self::GB, 'sara_0');

            $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

            self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
            $service = $order->subscription ?? self::fail('No service delivered.');
            self::assertTrue($service->isMetered());
            self::assertNotNull($service->meter_off_at, 'the agent\'s traffic is used up: made switched off');
            self::assertSame(Meter::POOL, $service->meter_off_reason);
            self::assertFalse(FakeProvider::$created[0]['spec']->enabled);
            self::assertSame(-self::GB, $this->bot->trafficBalance(), 'a usage sale draws nothing at delivery');
        });
    }

    public function testAChargeDrawsTheAgentsTrafficBeforeItWritesTheWalletLine(): void
    {
        $order = CurrentBot::run($this->bot, function (): array {
            $this->botSettings('payg', ['payg_enabled' => true]);
            $sara = $this->wallet($this->customer(['telegram_id' => 7001, 'username' => 'sara']), '50000');
            $plan = $this->usagePlan($this->server);
            $service = $this->subscription($sara, $plan, $this->server, 'sara_1', ['metered' => true, 'meter_gb_price' => '5000.00']);
            $service->forceFill(['meter_unbilled_bytes' => self::GB])->save();
            $written = [];
            $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$written): void {
                foreach (['traffic_transactions', 'wallet_transactions'] as $table) {
                    if (str_starts_with($query->sql, 'insert into ' . self::sqlTable($table))) {
                        $written[] = $table;
                    }
                }
            }, fn() => $this->service(Meter::class)->settle($service));

            return $written;
        });

        // The other way round, two charges in one shop each hold a share of the bot's row the other's draw waits for.
        self::assertSame(['traffic_transactions', 'wallet_transactions'], $order);
    }

    public function testTheAgentsTrafficGivesEachByteOnceThroughAMergeOfItsCustomersAndADeleteOfAService(): void
    {
        CurrentBot::run($this->bot, function (): void {
            $this->botSettings('payg', ['payg_enabled' => true, 'payg_least_charge' => '1000000']);
            [$sara, $twin] = [$this->customer(['telegram_id' => 7001, 'username' => 'sara']), $this->customer(['telegram_id' => null, 'username' => 'twin', 'email' => 'twin@example.test'])];
            $this->wallet($sara, '500000');
            $this->wallet($twin, '500000');
            $plan = $this->usagePlan($this->server);
            $meter = $this->service(Meter::class);
            $services = [];
            foreach (['twin_1' => $twin, 'sara_1' => $sara] as $name => $user) {
                $services[$name] = $this->subscription($user, $plan, $this->server, $name, ['metered' => true, 'meter_gb_price' => '5000.00']);
                $services[$name]->forceFill(['meter_unbilled_bytes' => 2 * self::GB])->save();
                self::assertSame([0, 2 * self::GB], [($charge = $meter->settle($services[$name]->refresh()))?->bytes, $charge?->pool_bytes], 'no money due, but the agent\'s traffic gives a GB or more at once');
            }
            self::assertNull($meter->settle($services['twin_1']->refresh()), 'given once');

            // The two accounts made one: the service's charges stay its own, whoever it belongs to.
            $this->service(AccountMerger::class)->merge($sara->refresh(), $twin->refresh(), AccountMerger::BY_CUSTOMER);
            // The other's row goes, its charges stay with no service.
            $services['sara_1']->delete();
            self::assertSame(1, UsageCharge::query()->whereNull('subscription_id')->count());

            $kept = $services['twin_1']->refresh();
            $kept->forceFill(['meter_unbilled_bytes' => $kept->meter_unbilled_bytes + 3 * self::GB])->save();
            self::assertSame([5 * self::GB, 3 * self::GB], [($charge = $meter->settle($kept, forced: true))?->bytes, $charge?->pool_bytes], 'every byte charged, only the new ones given');
            self::assertSame(40 * self::GB - 7 * self::GB, Bot::query()->findOrFail($this->bot->id)->trafficBalance());
            self::assertSame(7 * self::GB, (int) UsageCharge::query()->sum('pool_bytes'));
        });
    }
}
