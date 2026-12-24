<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Metering\Services\UsageWarnings;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * One wallet pays for all of a customer's metered services, and one agent's traffic for all of a shop's: what they owe,
 * or used, is weighed together (Meter::walletsLeft(), poolsLeft()). Each alone may owe less than the least charge while
 * together they owe more than there is: then everything is charged and all go off in that very run; and every rule that
 * goes by the wallet — a switch on, a sale's start, the reminder, what a top-up must bring — goes by what is left of it.
 */
final class MeterSumsTest extends DatabaseTestCase
{
    use MeteredServices;

    private const GB = Traffic::GIGABYTE;
    private const MB = Traffic::MEGABYTE;

    private User $ali;
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->logs();
        $this->server = $this->sellingServer();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0]);
    }

    public function testManyServicesOfOneWalletAreWeighedTogether(): void
    {
        $this->wallet($this->ali, '1000');
        $services = $this->services($this->ali, 20);

        // 8 MB each is 39 Toman each, 780 in all: the wallet has it still, and nothing is worth a line of its own.
        $this->eachUsed($services, 8 * self::MB);
        $this->minute();
        self::assertSame(0, UsageCharge::query()->count());
        self::assertSame(0, $this->off($services));

        // 11 MB each is 53 Toman each, 1,060 in all: more than the wallet, though each owes far less than the least charge.
        $this->eachUsed($services, 11 * self::MB);
        $this->minute();
        self::assertSame(20, UsageCharge::query()->count());
        self::assertSame(20, $this->off($services), 'all off in the run that found it');
        self::assertSame('-60.00', $this->ali->refresh()->balance());
        self::assertCount(20, array_filter(FakeProvider::$enabled, static fn(array $switch): bool => !$switch['enabled']));

        $this->minute();
        self::assertSame(20, UsageCharge::query()->count(), 'charged once');
    }

    public function testAnotherCustomersServicesAreTheirOwn(): void
    {
        $this->wallet($this->ali, '1000');
        $reza = $this->wallet($this->customer(['telegram_id' => 5002, 'username' => 'reza']), '1000');
        $mine = $this->services($this->ali, 20);
        $theirs = $this->services($reza, 5);
        $this->eachUsed($mine, 11 * self::MB);
        $this->eachUsed($theirs, 11 * self::MB);

        $this->minute();

        self::assertSame([20, 0], [$this->off($mine), $this->off($theirs)]);
        self::assertSame('1000.00', $reza->refresh()->balance());
    }

    public function testAnAgentsTrafficIsWeighedOverTheWholeShop(): void
    {
        [$bot, $services] = $this->shop(traffic: 2, services: 30);

        // 60 MB each is 1.76 GB of the agent's 2: nothing drawn yet.
        $this->eachUsed($services, 60 * self::MB);
        $this->minute();
        self::assertSame([0, 0], [$this->off($services), UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->count()]);

        // 70 MB each is 2.05 GB: all of it drawn at once, and every service off.
        $this->eachUsed($services, 70 * self::MB);
        $this->minute();
        self::assertSame(2 * self::GB - 30 * 70 * self::MB, $bot->refresh()->trafficBalance());
        self::assertSame(30, $this->off($services));
        self::assertSame([Meter::POOL], array_values(array_unique($services->map(static fn(Subscription $service): ?string => $service->refresh()->meter_off_reason)->all())));

        $this->service(TrafficPool::class)->adjust($bot, $this->panelActor(), self::GB, 'test');
        $this->minute();
        self::assertSame(0, $this->off($services), 'the agent bought more: on again');
    }

    public function testAnAgentsTrafficIsDrawnThoughThePriceIsTooLowToChargeAnything(): void
    {
        [$bot, $services] = $this->shop(traffic: 1, services: 3, price: '1.00');
        // 400 MB each at a Toman a GB is not one Toman, and none is a GB by itself; together they are past the agent's.
        $this->eachUsed($services, 400 * self::MB);

        $this->minute();

        self::assertSame(self::GB - 3 * 400 * self::MB, $bot->refresh()->trafficBalance());
        self::assertSame(3, $this->off($services));
    }

    public function testTrafficGivenAlreadyIsNotWeighedAgain(): void
    {
        [$bot, $services] = $this->shop(traffic: 3, services: 2, price: '100.00');
        // The agent gives the first GB of each alone, for no money: the bytes stay unbilled, and are not used twice.
        $this->eachUsed($services, self::GB);
        $this->minute();
        self::assertSame(self::GB, $bot->refresh()->trafficBalance());
        self::assertSame(2 * self::GB, (int) $services->sum(static fn(Subscription $service): int => $service->refresh()->meter_unbilled_bytes));

        $this->minute();
        self::assertSame(0, $this->off($services), 'a GB is left, whatever the bytes unbilled come to');
        self::assertSame([$bot->id => self::GB], Meter::poolsLeft(Meter::pools([Bot::MAIN, $bot->id])));
    }

    public function testEveryRuleOfTheWalletGoesByWhatIsLeftOfItOnceAllOfThemArePaid(): void
    {
        $this->botSettings('payg', ['payg_warn_gb' => 1]);
        [$first, $second] = $this->services($this->ali, 2)->all();
        $meter = $this->service(Meter::class);
        $warnings = $this->service(UsageWarnings::class);
        // The second owes 625 Toman.
        $second->forceFill(['meter_unbilled_bytes' => intdiv(self::GB, 8)])->save();

        $this->wallet($this->ali, '5600');
        self::assertSame('4975.00', Meter::walletLeft($this->ali));
        self::assertTrue($warnings->isLow($first), 'less than a GB is left once the other is paid');
        $this->wallet($this->ali, '5700');
        self::assertFalse($warnings->isLow($first));

        // A sale to them starts off when nothing is left, whatever the wallet itself says.
        $this->wallet($this->ali, '625');
        self::assertSame(Meter::WALLET, $meter->startsOff($this->ali));
        $this->wallet($this->ali, '626');
        self::assertNull($meter->startsOff($this->ali));

        // Off, a top-up must pay the other's debt too: at a Toman short of it the run leaves it off.
        $first->forceFill(['meter_off_at' => Carbon::now(), 'meter_off_reason' => Meter::WALLET, 'meter_panel_off' => true])->save();
        $this->mirrored($first->refresh());
        $this->wallet($this->ali, '1000');
        self::assertSame('625', $meter->resumeNeed($first));
        $settings = $this->service(MeteringSettings::class);
        self::assertSame(MeterState::OffForBalance, $settings->stateOf($first, $this->ali->spendable()), 'what every screen says of it');
        self::assertNotNull(Meter::offForBalanceSince($first, $this->ali, '0', '1000'), 'and its days off go on');
        $this->wallet($this->ali, '1624');
        $this->minute();
        self::assertNotNull($first->refresh()->meter_off_at);
        self::assertSame('1', $meter->resumeNeed($first));
        $this->wallet($this->ali, '1625');
        $this->minute();
        self::assertNull($first->refresh()->meter_off_at);
        self::assertSame(0, UsageCharge::query()->count(), 'nothing charged for it: the 625 wait still');
    }

    /** @return array{Bot, Collection<int, Subscription>} An agent's shop with `$traffic` GB, and `$services` of one customer of it with money enough */
    private function shop(int $traffic, int $services, string $price = '5000.00'): array
    {
        $bot = $this->agentBot(traffic: $traffic);

        return [$bot, CurrentBot::run($bot, function () use ($services, $price): Collection {
            $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0]);

            return $this->services($this->wallet($this->customer(['telegram_id' => 7001, 'username' => 'sara']), '1000000'), $services, $price);
        })];
    }

    /** @return Collection<int, Subscription> `$count` metered services of the customer's with nothing used, each read once */
    private function services(User $user, int $count, string $price = '5000.00'): Collection
    {
        $plan = $this->usagePlan($this->server, ['gb_price' => $price]);

        return collect(range(1, $count))->map(fn(int $i): Subscription => $this->meteredService($user, $plan, $this->server, "{$user->username}_{$i}"));
    }

    /** @param Collection<int, Subscription> $services */
    private function eachUsed(Collection $services, int $bytes): void
    {
        foreach ($services as $service) {
            $this->clientUsed($service, $bytes);
        }
        Carbon::setTestNow(Carbon::now()->addMinute());
    }

    /**
     * How many of the services are switched off, and their clients with them.
     *
     * @param Collection<int, Subscription> $services
     */
    private function off(Collection $services): int
    {
        $off = $services->filter(static fn(Subscription $service): bool => $service->refresh()->meter_off_at !== null);
        foreach ($services as $service) {
            self::assertSame($service->meter_off_at === null, FakeProvider::$clients[$this->server->id][$service->remote_name]->enabled, $service->remote_name);
        }

        return $off->count();
    }

    private function minute(): void
    {
        $this->service(MeterUsageTask::class)->run();
        self::assertFalse($this->logs()->hasErrorRecords(), 'nothing failed and was logged');
    }
}
