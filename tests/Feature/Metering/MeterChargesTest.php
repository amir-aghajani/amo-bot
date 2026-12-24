<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Agency\Enums\TrafficTransactionType;
use App\Modules\Agency\Models\TrafficTransaction;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Messages;
use App\Modules\Users\Enums\WalletTransactionType;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * What the meter charges (Meter::settle()): whole Toman at the plan's price per GB as last worked out, when what is owed
 * comes to the least charge, the last charge is a day old, the balance would reach the stop line, or it is forced —
 * the rest of a Toman kept as bytes; never refused, the wallet going into debt; a `usage_charges` row per wallet line;
 * in an agent's shop the agent's traffic drawn by the same bytes, below zero if it comes to that.
 */
final class MeterChargesTest extends DatabaseTestCase
{
    use MeteredServices;

    private const GB = Traffic::GIGABYTE;

    private User $ali;
    private Server $server;
    private Plan $plan;
    private Meter $meter;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->server = $this->sellingServer();
        $this->plan = $this->usagePlan($this->server);
        $this->ali = $this->customer(['username' => 'ali']);
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0]);
        $this->meter = $this->service(Meter::class);
        $this->wallet($this->ali, '100000');
    }

    public function testWhatComesToTheLeastChargeIsChargedOnALineOfItsOwn(): void
    {
        $service = $this->metered($this->ali, 'ali_1', ['meter_unbilled_bytes' => intdiv(self::GB, 4)]);

        $charge = $this->meter->settle($service);

        self::assertNotNull($charge);
        self::assertSame([intdiv(self::GB, 4), '1250.00', '5000.00', 0, $service->id, $this->server->id], [$charge->bytes, $charge->amount, $charge->gb_price, $charge->pool_bytes, $charge->subscription_id, $charge->server_id]);
        $line = WalletTransaction::query()->findOrFail($charge->wallet_transaction_id);
        self::assertSame([WalletTransactionType::Debit, '1250.00', sprintf(Meter::LINE, 'ali_1', Messages::bytes(intdiv(self::GB, 4)))], [$line->type, $line->amount, $line->description]);
        self::assertSame("مصرف سرویس \u{2068}ali_1\u{2069} (۲۵۶ مگابایت)", $line->description, 'its Latin client name set apart in the Persian line');
        $service->refresh();
        self::assertSame([0, intdiv(self::GB, 4), '1250.00', '5000.00'], [$service->meter_unbilled_bytes, $service->meter_billed_bytes, $service->meter_spent, $service->meter_gb_price]);
        self::assertSame('2026-12-12 12:00:00', $service->meter_charged_at?->format('Y-m-d H:i:s'));
        self::assertSame('98750.00', $this->ali->refresh()->balance());
    }

    public function testLessThanTheLeastChargeWaitsUntilTheLastChargeIsADayOld(): void
    {
        $service = $this->metered($this->ali, 'ali_1', ['meter_unbilled_bytes' => intdiv(self::GB, 8), 'meter_charged_at' => Carbon::now()->subHours(23)->subMinutes(59)]);

        self::assertNull($this->meter->settle($service), '625 Toman, the last charge less than a day ago: it waits');
        self::assertSame(intdiv(self::GB, 8), $service->refresh()->meter_unbilled_bytes);

        Carbon::setTestNow(Carbon::now()->addMinute());
        self::assertSame('625.00', $this->meter->settle($service)?->amount, 'a day on, whatever is owed is charged');

        $new = $this->metered($this->ali, 'ali_2', ['meter_unbilled_bytes' => intdiv(self::GB, 8)]);
        self::assertNull($this->meter->settle($new), 'a service never charged counts its day from when it was made');
        Carbon::setTestNow(Carbon::now()->addDay());
        self::assertNotNull($this->meter->settle($new));
    }

    public function testNothingUnbilledIsNoChargeAndAsksTheDatabaseNothing(): void
    {
        $service = $this->metered($this->ali, 'ali_1');
        $queries = 0;
        $this->whileListening(QueryExecuted::class, static function () use (&$queries): void {
            $queries++;
        }, fn() => self::assertNull($this->meter->settle($service)));

        self::assertSame(0, $queries);
    }

    public function testABalanceThatWouldReachTheStopLineIsChargedAtOnce(): void
    {
        $this->wallet($this->ali, '600');
        $service = $this->metered($this->ali, 'ali_1', ['meter_unbilled_bytes' => intdiv(self::GB, 8)]);

        self::assertSame('625.00', $this->meter->settle($service)?->amount, 'the wallet goes below the line: charged now, so the service stops on time');
        self::assertSame('-25.00', $this->ali->refresh()->balance(), 'never refused: a debt the next top-up pays');
    }

    public function testAForcedChargeTakesAnythingOwedButNeverAFractionOfAToman(): void
    {
        $service = $this->metered($this->ali, 'ali_1', ['meter_unbilled_bytes' => 300_000]);

        self::assertSame('1.00', $this->meter->settle($service, forced: true)?->amount);
        self::assertSame(300_000 - 214_749, $service->refresh()->meter_unbilled_bytes, 'the rest of a Toman stays, as bytes');
        self::assertNull($this->meter->settle($service, forced: true), 'under a Toman: nothing to charge');
    }

    public function testAnyGapBetweenReadsIsChargedExactlyOnTheTotal(): void
    {
        // Many small reads, each charged down to the Toman: the charges add up to what the bytes billed are worth.
        $this->botSettings('payg', ['payg_least_charge' => '1']);
        $service = $this->metered($this->ali, 'ali_1');
        $cursor = 0;
        foreach (range(1, 150) as $i) {
            $reading = $cursor + $i * 12_345 + 1;
            $service->forceFill(Meter::advance($service->meter_counter_bytes, $service->meter_unbilled_bytes, $reading, $cursor, 60))->save();
            $cursor = $reading;
            $this->meter->settle($service);
        }

        $service->refresh();
        $charges = UsageCharge::query()->where('subscription_id', $service->id)->get();
        self::assertSame($cursor, $service->meter_billed_bytes + $service->meter_unbilled_bytes, 'every byte metered is billed or waits');
        self::assertSame($service->meter_billed_bytes, (int) $charges->sum('bytes'));
        $spent = array_reduce($charges->all(), static fn(string $sum, UsageCharge $charge): string => Money::add($sum, $charge->amount), '0');
        self::assertSame($service->meter_spent, $spent);
        // Never more than the bytes it paid for are worth, and less than one byte's price under it a charge.
        $worth = bcdiv(bcmul((string) $service->meter_billed_bytes, '5000', 2), (string) self::GB, 6);
        self::assertLessThanOrEqual(0, bccomp($spent, $worth, 6));
        self::assertLessThan(0, bccomp($worth, bcadd($spent, bcdiv(bcmul((string) $charges->count(), '5000', 6), (string) self::GB, 6), 6), 6));
        foreach ($charges as $charge) {
            self::assertSame(Money::normalize(Meter::owed($charge->bytes, '5000.00')), $charge->amount, 'each charge is what its bytes are worth');
        }
        self::assertSame('0', Meter::owed($service->meter_unbilled_bytes, '5000.00'), 'under a Toman waits');
        self::assertSame(Money::subtract('100000', $spent), $this->ali->refresh()->balance());
    }

    public function testThePriceIsThePlansAsLastWorkedOutElseTheServicesLast(): void
    {
        $service = $this->metered($this->ali, 'ali_1', ['meter_unbilled_bytes' => self::GB]);
        $this->plan->forceFill(['gb_price' => '8000.00'])->save();

        self::assertSame(['8000.00', '8000.00'], [$this->meter->settle($service)?->amount, $service->refresh()->meter_gb_price], 'a new price counts at once');

        // A plan that is gone: the price it was last charged at.
        $service->forceFill(['meter_unbilled_bytes' => self::GB, 'plan_id' => null])->save();
        self::assertSame('8000.00', $this->meter->settle($service)?->gb_price);
    }

    public function testNothingIsChargedForAServiceNotMeteredNorWithoutAPrice(): void
    {
        $plain = $this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_9');
        $plain->forceFill(['meter_unbilled_bytes' => self::GB])->save();
        self::assertNull($this->meter->settle($plain));

        $unpriced = $this->metered($this->ali, 'ali_1', ['meter_unbilled_bytes' => self::GB, 'meter_gb_price' => null, 'plan_id' => null]);
        self::assertNull($this->meter->settle($unpriced, forced: true));
        self::assertSame(0, UsageCharge::query()->count());
    }

    public function testTheServiceGivenTakesTheMeterAsChargedSoItsNextGuardedWriteLands(): void
    {
        $service = $this->metered($this->ali, 'ali_1', ['meter_counter_bytes' => self::GB, 'meter_unbilled_bytes' => self::GB]);

        $this->meter->settle($service, forced: true);

        self::assertSame([0, self::GB], [$service->getRawOriginal('meter_unbilled_bytes'), (int) $service->getRawOriginal('meter_billed_bytes')]);
        self::assertFalse($service->isDirty());
    }

    public function testAnAgentsShopDrawsTheSameBytesFromTheAgentsTrafficBelowZeroIfNeeded(): void
    {
        $bot = $this->agentBot(traffic: 1);
        [$sara, $service] = CurrentBot::run($bot, function () use ($bot): array {
            $plan = $this->usagePlan($this->server, ['bot_id' => $bot->id]);
            $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
            $this->wallet($sara, '50000');
            $this->botSettings('payg', ['payg_enabled' => true, 'payg_least_charge' => '1000']);

            return [$sara, $this->metered($sara, 'sara_1', ['meter_unbilled_bytes' => 3 * self::GB], $plan)];
        });

        $charge = $this->meter->settle($service);

        self::assertSame([3 * self::GB, 3 * self::GB, '15000.00'], [$charge?->bytes, $charge?->pool_bytes, $charge?->amount]);
        $line = TrafficTransaction::query()->where('bot_id', $bot->id)->latest('id')->firstOrFail();
        self::assertSame([TrafficTransactionType::Usage, -3 * self::GB, -2 * self::GB, sprintf(TrafficPool::LINE_USAGE, 'sara_1'), null], [$line->type, $line->bytes, $line->balance_after, $line->description, $line->order_id]);
        self::assertSame(-2 * self::GB, Bot::query()->findOrFail($bot->id)->trafficBalance(), 'the pool goes below zero: a debt');
        self::assertSame('35000.00', $sara->refresh()->balance());

        // The agent's next traffic adds onto the debt, as an owner's adjustment does.
        $this->service(TrafficPool::class)->adjust($bot, $this->panelActor(), self::GB, 'test');
        self::assertSame(-self::GB, Bot::query()->findOrFail($bot->id)->trafficBalance());
        self::assertSame(['gb' => ['حجم باقی‌مانده نماینده از این کمتر است.']], $this->refusedWith(fn() => $this->service(TrafficPool::class)->adjust($bot, $this->panelActor(), -1, 'test')), 'a removal still never goes below zero');
    }

    public function testAnAgentsTrafficGivesTheBytesUsedOnceTheyComeToWhatIsLeftThoughNoMoneyIsDue(): void
    {
        $bot = $this->agentBot(traffic: 1);
        $service = CurrentBot::run($bot, function () use ($bot): Subscription {
            $plan = $this->usagePlan($this->server, ['bot_id' => $bot->id]);
            $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
            $this->wallet($sara, '500000');
            // The agent's own least charge: money waits for 100,000 Toman, or a day.
            $this->botSettings('payg', ['payg_enabled' => true, 'payg_least_charge' => '100000']);

            return $this->metered($sara, 'sara_1', ['meter_unbilled_bytes' => (int) (1.5 * self::GB)], $plan);
        });

        $charge = $this->meter->settle($service);
        self::assertSame([0, (int) (1.5 * self::GB), '0.00', null], [$charge?->bytes, $charge?->pool_bytes, $charge?->amount, $charge?->wallet_transaction_id], 'the agent\'s 1 GB is passed: its traffic gives all 1.5 GB, no money yet');
        self::assertSame(-intdiv(self::GB, 2), $bot->refresh()->trafficBalance());

        $service->refresh()->forceFill(['meter_unbilled_bytes' => (int) (1.6 * self::GB)])->save();
        self::assertSame((int) (1.6 * self::GB) - (int) (1.5 * self::GB), $this->meter->settle($service)?->pool_bytes, 'the pool used up: each new byte is given at once');
        $paid = $this->meter->settle($service->refresh(), forced: true);
        self::assertSame([0, '7999.00'], [$paid?->pool_bytes, $paid?->amount], 'the money comes later (1.6 GB, rounded down); the bytes were given already');
        self::assertSame((int) UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->sum('pool_bytes'), -(int) TrafficTransaction::query()->where('bot_id', $bot->id)->where('type', TrafficTransactionType::Usage->value)->sum('bytes'));
    }

    public function testAForcedChargeOfLessThanATomanStillTakesTheBytesFromTheAgentsTraffic(): void
    {
        $bot = $this->agentBot(traffic: 5);
        $service = CurrentBot::run($bot, function () use ($bot): Subscription {
            $plan = $this->usagePlan($this->server, ['bot_id' => $bot->id]);
            $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);

            return $this->metered($sara, 'sara_1', ['meter_unbilled_bytes' => 100], $plan);
        });

        $charge = $this->meter->settle($service, forced: true);

        self::assertSame([0, 100, '0.00'], [$charge?->bytes, $charge?->pool_bytes, $charge?->amount], 'a delete or a switch-off never leaves bytes the agent did not give');
        self::assertSame(5 * self::GB - 100, $bot->refresh()->trafficBalance());
        self::assertNull($this->meter->settle($service, forced: true), 'given once');
    }

    public function testAServiceWithNothingToChargeIsPassedByAndOneThatMayBeIsNot(): void
    {
        $service = static function (int $unbilled, bool $off = false, ?string $price = '5000.00'): Subscription {
            $row = (new Subscription())->forceFill(['metered' => true, 'meter_unbilled_bytes' => $unbilled, 'meter_gb_price' => $price, 'meter_charged_at' => Carbon::now(), 'meter_panel_off' => $off]);

            return $row->setRelation('plan', null);
        };
        $may = static fn(Subscription $row, string $wallet = '90000.00', ?int $pool = null, bool $moved = true): bool => Meter::mayCharge($row, $wallet, $pool, '0', '1000.00', $moved);

        self::assertFalse($may($service(0), '-5.00', 0), 'nothing unbilled');
        self::assertFalse($may($service(1000)), 'a part of a Toman');
        self::assertTrue($may($service(self::GB)));
        self::assertTrue($may($service(self::GB), '-90000.00'), 'whatever its wallet');
        self::assertFalse($may($service(self::GB, price: null)), 'no price: nothing to charge at');
        self::assertTrue($may($service(self::GB, price: null), pool: 50 * self::GB), 'but the agent gives its bytes');
        self::assertTrue($may($service(1000), pool: 0, moved: false), 'running with the agent\'s traffic used up');
        self::assertFalse($may($service(1000, off: true), pool: 0, moved: false), 'off, and nothing new: given at its switch-off');
        self::assertTrue($may($service(1000, off: true), pool: 0), 'off, but it used something since');
    }

    /**
     * A metered service of `$user`'s, the meter's columns as `$meter` says.
     *
     * @param array<string, mixed> $meter
     */
    private function metered(User $user, string $name, array $meter = [], ?Plan $plan = null): Subscription
    {
        $service = $this->subscription($user, $plan ?? $this->plan, $this->server, $name, ['metered' => true, 'meter_gb_price' => '5000.00']);
        $service->forceFill($meter)->save();

        return $service->refresh();
    }
}
