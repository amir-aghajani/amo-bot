<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Core\Exceptions\ValidationException;
use App\Modules\Agency\Enums\TrafficTransactionType;
use App\Modules\Agency\Models\TrafficTransaction;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\MeteredGates;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\MoveException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Users\Enums\WalletTransactionType;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * A seeded random walk of «پرداخت به ازای مصرف» against an oracle the test keeps of what each client truly used: usage
 * growing in bursts and trickles, or a little on every service of a customer whose money is nearly gone, counters reset on
 * the panel, or back at an older backup's count, panels answering a wrong count once (nothing, below zero, a dip, or far more than any client could use),
 * GB-rounding panels reading a little less, panels out of reach for minutes or hours, or refusing to switch a client,
 * clients gone from their panels and there again, using on, clients switched on by hand on their panels, changes that
 * outlast their hold (written by the row's key), the meter's minute run at random gaps — and a refresh, a sync or a charge
 * landing in the middle of its read —, top-ups (tiny credits too), sales, moves (rescues from a panel down too), support's
 * switch, deletes (refused while their panel is down), price changes, an agent's traffic hitting zero and bought again, a
 * cap, an end date or the switch set by hand on a client that runs — cut off by its panel once past them. After every run
 * the books must hold:
 * - each service is metered exactly what its client used, but what is not read yet and what no read could have found (used
 *   and gone unread: a reset, a rescue from a panel down, a rounded last read; a reset grown past the cursor before it was
 *   read twice) and, of a count that started afresh or went back, just what it had grown by when first seen — each byte at
 *   most once, never for a count going back;
 * - each service's charges add up to what it shows as charged, in bytes and Toman; each charge's Toman is what its bytes
 *   are worth at its price (the Toman oracle: never more, less by under a Toman a charge);
 * - every charge in money has its wallet debit of the same amount, and there are no other usage debits;
 * - an agent's pool gave exactly the bytes its shop's charges record, never more than a service used;
 * - the switch rule holds still for every service — its wallet less what all its customer's services owe, its agent's
 *   traffic less what all its shop's used, why it is off —, so many small debts never keep a service on; a panel that
 *   answers has each client switched as the service runs — but for one it did not switch, or keeps switching off, waited
 *   with —; support's switch is never undone;
 * - no service has a cap or an end, nor ever ends, whatever its panel says of its client.
 * At the end, every panel up and read twice, nothing is left unread (but what a reset idle since counted).
 */
final class MeterWalkTest extends DatabaseTestCase
{
    private const GB = Traffic::GIGABYTE;
    private const MB = Traffic::MEGABYTE;

    /** How far a GB-rounding panel's reading may fall below its count. */
    private const JITTER = 50 * self::MB;

    private const STEPS = 100;

    private const OPS = [
        'grow' => 30,
        'burst' => 4,
        'sips' => 4,
        'reset' => 2,
        'rewind' => 3,
        'jitter' => 3,
        'outage' => 4,
        'refuses' => 2,
        'time' => 12,
        'minute' => 18,
        'concurrent' => 6,
        'topup' => 8,
        'sell' => 2,
        'delete' => 2,
        'price' => 2,
        'move' => 3,
        'support' => 3,
        'pool' => 2,
        'glitch' => 3,
        'absurd' => 3,
        'vanish' => 3,
        'handOn' => 2,
        'handOff' => 3,
        'lostHold' => 2,
    ];

    private Randomizer $random;
    private int $seed = 0;
    private int $step = 0;
    private ProvisioningService $provisioning;
    private Meter $meter;
    private Bot $agentShop;

    /** @var list<Server> */
    private array $servers = [];

    /** @var array<int, Plan> The usage plan of each shop, by bot id */
    private array $plans = [];

    /** @var list<User> */
    private array $customers = [];

    /**
     * What each live service's client truly used, by id: `truth` in all, `counter` on its panel now, `lost` to the meter
     * for good (used and gone before any read: a reset, a rescue; or a reset the meter made out, up to its first reading),
     * and `reset`, the cursor a count reset on its panel, or gone back to an older one, left behind, while the meter has not
     * made it out, with the count it went on from (`base`) and the counts its panel `shown` since.
     *
     * @var array<int, array{truth: int, counter: int, lost: int, reset: int|null, base: int, shown: list<int>}>
     */
    private array $oracle = [];

    /** @var array<int, array{int, int, bool, bool}> The switches asked of the panels as the last run of the meter began (asked()) */
    private array $askedBefore = [];

    /** @var list<int> The servers in backoff as the last run of the meter began: it passed them by */
    private array $passedBy = [];

    /** @var array<int, bool> The servers whose panel reads a little less than its count, by id */
    private array $jittery = [];

    /**
     * Two that between them meet every step's rule: several small debts on one wallet and on one pool, a client gone and
     * there again, a count no client could use, one that went back.
     *
     * @return iterable<string, array{int}>
     */
    public static function seeds(): iterable
    {
        foreach ([2, 20] as $seed) {
            yield "seed {$seed}" => [$seed];
        }
    }

    #[DataProvider('seeds')]
    public function testARandomWalkBillsEachByteAtMostOnceAndKeepsTheBooks(int $seed): void
    {
        $this->seed = $seed;
        $this->random = new Randomizer(new Mt19937($seed));
        $this->shops();

        for ($this->step = 1; $this->step <= self::STEPS; $this->step++) {
            $op = $this->pick();
            $this->{$op}();
        }

        $this->settleDown();
    }

    /** Three panels, the main shop's usage plan and an agent's on each, customers of both, services spread over them. */
    private function shops(): void
    {
        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        // What the meter's task and its notices swallow and log must not hide a failure.
        $this->logs();
        $this->provisioning = $this->service(ProvisioningService::class);
        $this->meter = $this->service(Meter::class);
        foreach (['S1', 'S2', 'S3'] as $name) {
            $server = $this->sellingServer($name);
            $this->servers[] = $server;
            $this->jittery[$server->id] = false;
        }
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 1]);
        $this->plans[Bot::MAIN] = $this->usagePlan('5000.00');
        $ali = $this->customer(['telegram_id' => 5001, 'username' => 'ali']);
        $reza = $this->customer(['telegram_id' => 5002, 'username' => 'reza']);
        $this->wallet($ali, '20000');
        $this->wallet($reza, '3000');
        $this->customers = [$ali, $reza];

        $this->agentShop = $this->agentBot(traffic: 3);
        CurrentBot::run($this->agentShop, function (): void {
            $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 1]);
            $this->plans[$this->agentShop->id] = $this->usagePlan('7000.00');
            $sara = $this->customer(['telegram_id' => 5003, 'username' => 'sara']);
            $this->wallet($sara, '50000');
            $this->customers[] = $sara;
        });

        [$s1, $s2, $s3] = $this->servers;
        foreach ([[$ali, $s1], [$ali, $s1], [$ali, $s1], [$ali, $s2], [$reza, $s1], [$reza, $s3], [$reza, $s2], [$this->customers[2], $s1], [$this->customers[2], $s2], [$this->customers[2], $s3]] as $i => [$user, $server]) {
            CurrentBot::run((int) $user->bot_id, function () use ($user, $server, $i): void {
                $plan = $this->plans[(int) $user->bot_id];
                $service = $this->subscription($user, $plan, $server, "{$user->username}_{$i}", ['metered' => true, 'meter_gb_price' => $plan->gb_price]);
                FakeProvider::mirror($service);
                $this->oracle[$service->id] = ['truth' => 0, 'counter' => 0, 'lost' => 0, 'reset' => null, 'base' => 0, 'shown' => []];
            });
        }
    }

    /** A usage plan of the current shop at `$gbPrice` a GB, sold on every server. */
    private function usagePlan(string $gbPrice): Plan
    {
        return $this->plan(['name' => 'مصرفی', 'billing' => PlanBilling::Usage, 'gb_price' => $gbPrice, 'price' => '0.00', 'duration_hours' => 0, 'traffic_gb' => 0, 'for_renewal' => false], $this->servers);
    }

    private function pick(): string
    {
        $roll = $this->random->getInt(1, array_sum(self::OPS));
        foreach (self::OPS as $op => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return $op;
            }
        }

        return 'minute';
    }

    // —— The walk's steps ——

    private function grow(): void
    {
        $this->use($this->pickOf([[1024, self::MB], [self::MB, 200 * self::MB], [200 * self::MB, self::GB]]));
    }

    private function burst(): void
    {
        $this->use([self::GB, 4 * self::GB]);
    }

    /** @param array{int, int} $range */
    private function use(array $range): void
    {
        $service = $this->live();
        if ($service === null) {
            return;
        }
        $client = $this->clientOf($service);
        if ($client === null || !self::works($client)) {
            return; // off on its panel: nothing goes through it
        }
        $this->grew($service, $this->random->getInt($range[0], $range[1]));
    }

    /**
     * Every service of one customer uses a little — less than the least charge by itself — while their wallet, or their
     * agent's traffic, is nearly empty: what they owe together decides.
     */
    private function sips(): void
    {
        $user = $this->pickOf($this->customers);
        if ((int) $user->bot_id === Bot::MAIN) {
            $spent = Money::subtract($user->balance(), (string) $this->random->getInt(300, 2500));
            if (Money::isPositive($spent)) {
                $this->service(WalletService::class)->debit($user, $spent, 'خرید آزمایشی');
            }
        } else {
            $sold = $this->agentShop->trafficBalance() - $this->undrawn() - $this->random->getInt(50, 500) * self::MB;
            if ($sold > 0) {
                $this->service(TrafficPool::class)->adjust($this->agentShop, $this->panelActor(), -$sold, 'فروش آزمایشی');
            }
        }
        foreach (Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->with('server')->whereKey(array_keys($this->oracle))->where('user_id', $user->id)->orderBy('id')->get() as $service) {
            $client = $this->clientOf($service);
            if ($client !== null && self::works($client)) {
                $this->grew($service, $this->random->getInt(10 * self::MB, 190 * self::MB));
            }
        }
        $this->minute();
    }

    /** The service's client used `$bytes` more. */
    private function grew(Subscription $service, int $bytes): void
    {
        $this->oracle[$service->id]['truth'] += $bytes;
        $this->oracle[$service->id]['counter'] += $bytes;
        $this->publish($service);
    }

    private function reset(): void
    {
        $service = $this->live();
        if ($service !== null) {
            $this->countsFrom($service, 0);
        }
    }

    /** A panel put back from an older backup that has the client: at a count billed before, whatever part of it. */
    private function rewind(): void
    {
        $used = array_values(array_filter($this->liveOn($this->pickOf($this->servers)), function (Subscription $service): bool {
            $client = $this->clientOf($service);

            return $client !== null && self::works($client) && $this->oracle[$service->id]['reset'] === null && $service->meter_counter_bytes > 0;
        }));
        if ($used !== []) {
            $service = $this->pickOf($used);
            $this->countsFrom($service, $this->random->getInt(1, $service->meter_counter_bytes));
        }
    }

    /**
     * The service's client counts on from `$base`: what it counted since its last read goes, unread; what it counts after
     * is the meter's to make out. Now and then it is used on at once, read twice.
     */
    private function countsFrom(Subscription $service, int $base): void
    {
        $this->oracle[$service->id]['lost'] += $this->unread($service->id);
        $this->oracle[$service->id]['reset'] ??= $service->meter_counter_bytes > 0 ? $service->meter_counter_bytes : null;
        $this->oracle[$service->id] = ['counter' => $base, 'base' => $base] + $this->oracle[$service->id];
        $this->publish($service);
        for ($read = $this->random->getInt(0, 1); $read > 0 && $read < 3; $read++) {
            $client = $this->clientOf($service->refresh());
            if ($client !== null && self::works($client)) {
                $this->grew($service, $this->random->getInt(1, 20 * self::MB));
            }
            Carbon::setTestNow(Carbon::now()->addMinute());
            $this->minute();
        }
    }

    private function jitter(): void
    {
        $server = $this->pickOf($this->servers);
        $this->jittery[$server->id] = !$this->jittery[$server->id];
        foreach ($this->liveOn($server) as $service) {
            $this->publish($service);
        }
    }

    private function outage(): void
    {
        $server = $this->pickOf($this->servers);
        FakeProvider::$down = in_array($server->id, FakeProvider::$down, true)
            ? array_values(array_diff(FakeProvider::$down, [$server->id]))
            : [...FakeProvider::$down, $server->id];
    }

    /** A panel that answers but refuses to switch a client, or does so again. */
    private function refuses(): void
    {
        $server = $this->pickOf($this->servers);
        if (isset(FakeProvider::$refusing[$server->id])) {
            unset(FakeProvider::$refusing[$server->id]);
        } else {
            FakeProvider::$refusing[$server->id] = ['setClientEnabled', 'updateClient'];
        }
    }

    private function time(): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($this->pickOf([1, 1, 2, 5, 15, 60, 180])));
    }

    private function minute(): void
    {
        $this->passedBy = array_values(array_map(static fn(Server $server): int => $server->id, array_filter($this->servers, static fn(Server $server): bool => $server->refresh()->isBackingOff())));
        $this->askedBefore = $this->asked();
        $this->service(MeterUsageTask::class)->run();
        self::assertSame([], self::errors($this->logs()->getRecords()), $this->at('nothing failed and was logged'));
        $this->checkBooks();
        $this->checkLevels();
    }

    /** A run of the meter with another read, a sync or a charge landing in the middle of its own read. */
    private function concurrent(): void
    {
        $service = $this->live();
        if ($service === null) {
            return;
        }
        $then = $this->random->getInt(1, 3);
        $race = function () use ($service, $then): void {
            FakeProvider::$whileListing = null;
            FakeProvider::$onCall = null;
            $client = $this->clientOf($service);
            if ($client !== null && self::works($client)) {
                $this->grew($service, $this->random->getInt(1, 300 * self::MB));
            }
            $fresh = Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->find($service->id);
            if ($fresh === null) {
                return;
            }
            try {
                match ($then) {
                    1 => $this->provisioning->inspect($fresh, presence: true),
                    2 => $this->provisioning->syncServer($fresh->server),
                    default => $this->meter->settle($fresh, forced: $this->random->getInt(0, 1) === 1),
                };
            } catch (ProviderException) {
                // Its panel is down: the race read nothing.
            }
        };
        FakeProvider::$whileListing = $race;
        // Where the meter asks for each client, the race lands on its first ask instead.
        FakeProvider::$onCall = static function (int $server, string $call) use ($race): void {
            if ($call === 'findClient') {
                $race();
            }
        };
        $this->minute();
        FakeProvider::$whileListing = null;
        FakeProvider::$onCall = null;
    }

    private function topup(): void
    {
        $user = $this->pickOf($this->customers);
        $amount = match ($this->random->getInt(1, 3)) {
            1 => (string) $this->random->getInt(1, 50),
            2 => (string) $this->random->getInt(500, 5000),
            default => (string) $this->random->getInt(10_000, 80_000),
        };
        $this->service(WalletService::class)->credit($user, $amount, 'شارژ آزمایشی');
    }

    private function sell(): void
    {
        $user = $this->pickOf($this->customers);
        $server = $this->pickOf($this->servers);
        if (in_array($server->id, FakeProvider::$down, true)) {
            return;
        }
        CurrentBot::run((int) $user->bot_id, function () use ($user, $server): void {
            $order = $this->purchaseOrder($user, $this->plans[(int) $user->bot_id], $server, ['status' => OrderStatus::Processing]);
            try {
                $service = $this->provisioning->provision($order, static function (): void {});
            } catch (NoServerAvailableException|ProviderException) {
                return;
            }
            self::assertTrue($service->isMetered(), $this->at('a sale of a usage plan is metered'));
            $this->oracle[$service->id] = ['truth' => 0, 'counter' => 0, 'lost' => 0, 'reset' => null, 'base' => 0, 'shown' => []];
        });
    }

    private function delete(): void
    {
        $service = $this->live();
        if ($service === null) {
            return;
        }
        $server = $service->server;
        $down = in_array($server->id, FakeProvider::$down, true) || $server->refresh()->isBackingOff();
        $unread = $this->unread($service->id);
        $allowed = $this->mayLose($service);
        $charged = (int) UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('subscription_id', $service->id)->sum('bytes');
        $last = (int) UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->max('id');
        $price = (string) $service->plan?->gb_price;
        try {
            $deleted = $this->provisioning->delete($service);
        } catch (ValidationException $e) {
            self::assertTrue($down, $this->at('only a panel that does not answer refuses the delete'));
            self::assertSame(['status' => [MeteredGates::PANEL_DOWN]], $e->errors());
            self::assertNotNull(Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->find($service->id), $this->at('the service stays'));

            return;
        } catch (ServiceBusyException) {
            return;
        }
        self::assertTrue($deleted && !$down, $this->at('deleted while its panel answers'));
        $billed = $charged + (int) UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('id', '>', $last)->sum('bytes');
        $oracle = $this->oracle[$service->id];
        $left = $oracle['truth'] - $oracle['lost'] - $billed;
        self::assertGreaterThanOrEqual(0, $left, $this->at('a deleted service was charged no more than it used'));
        self::assertSame('0', Meter::owed(max(0, $left - min($allowed, $unread)), $price), $this->at('its last usage read and charged but under a Toman'));
        unset($this->oracle[$service->id]);
        $this->checkBooks();
    }

    private function price(): void
    {
        $plan = $this->pickOf(array_values($this->plans));
        $plan->forceFill(['gb_price' => $this->pickOf(['3000.00', '5000.50', '7000.00', '12000.00'])])->save();
    }

    private function move(bool $stealHold = false): void
    {
        $service = $this->live();
        if ($service === null) {
            return;
        }
        $source = $service->server;
        $targets = array_values(array_filter($this->servers, static fn(Server $server): bool => $server->id !== $source->id && !in_array($server->id, FakeProvider::$down, true)));
        if ($targets === []) {
            return;
        }
        $target = $this->pickOf($targets);
        $rescue = in_array($source->id, FakeProvider::$down, true);
        if ($stealHold && !$rescue) {
            // Another change takes the service while the old client is deleted: the move is written by its key.
            $this->stealsAt($service, 'deleteClient');
        }
        $unread = $this->unread($service->id);
        $allowed = $rescue ? $unread : $this->mayLose($service);
        $metered = $this->metered($service->id);
        try {
            $this->provisioning->move($service, $target, leavePrevious: $rescue, switchedOff: true);
        } catch (MoveException|NoServerAvailableException|ServiceBusyException) {
            return;
        } finally {
            FakeProvider::$onCall = null;
        }
        // The old client is read before it goes: nothing it used is lost, but what mayLose() says — all of it at a rescue.
        $lost = $unread - ($this->metered($service->id) - $metered);
        self::assertGreaterThanOrEqual(0, $lost, $this->at('a move meters no more than the old client used'));
        self::assertLessThanOrEqual($allowed, $lost, $this->at('a move loses nothing the old client used'));
        $this->oracle[$service->id] = ['truth' => $this->oracle[$service->id]['truth'], 'counter' => 0, 'lost' => $this->oracle[$service->id]['lost'] + $lost, 'reset' => null, 'base' => 0, 'shown' => []];
        $this->publish($service->refresh());
        $client = $this->clientOf($service);
        self::assertSame([0, null, null], [$client?->totalBytes, $client?->expiry->deadline(), $client?->expiry->pendingSeconds()], $this->at('its new client has no cap and no end'));
    }

    /**
     * A panel that answers a wrong count once — nothing, below zero, or a dip — then its own again: nothing billed for it.
     * (Two dips in a row, the second higher, are what a reset looks like: a panel that answers so is billed as one — a dip
     * just after it went back to an older count, too.)
     */
    private function glitch(): void
    {
        $service = $this->live();
        if ($service === null || $this->clientOf($service) === null || $this->oracle[$service->id]['base'] > 0) {
            return;
        }
        $this->publish($service, $this->pickOf([0, -4096, intdiv($this->oracle[$service->id]['counter'], 4)]));
        $this->minute();
        $this->publish($service->refresh());
        $this->minute();
    }

    /**
     * A panel that says for a minute that a client used far more than any could, then its own count again: nothing billed
     * for it — nor for a delete or a move asked of it meanwhile, which wait —, and the growth that follows is no reset.
     */
    private function absurd(): void
    {
        $service = $this->live();
        if ($service === null || $this->clientOf($service) === null || $this->oracle[$service->id]['reset'] !== null) {
            return;
        }
        // Past what a client could use since it was last read, however long ago.
        $since = Carbon::now()->getTimestamp() - ($service->last_synced_at ?? $service->created_at)?->getTimestamp();
        $this->publish($service, $this->oracle[$service->id]['counter'] + Meter::MOST_A_SECOND * ($since + 60) + $this->random->getInt(1, 5000) * self::GB);
        $this->minute();
        if (!in_array($service->server_id, FakeProvider::$down, true) && !$service->server->refresh()->isBackingOff()) {
            self::assertSame(['status' => [MeteredGates::PANEL_DOWN]], $this->refusedWith(fn() => $this->provisioning->delete($service->refresh())), $this->at('a count that cannot be is no last usage to delete on'));
        }
        $this->publish($service->refresh());
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->minute();
    }

    /**
     * A client gone from its panel for a while — a run finds it gone and charges what it owed —, then there again (a
     * backup restored on the panel), using on before the next run: taken back, all it used metered.
     */
    private function vanish(): void
    {
        $service = $this->live();
        $client = $service !== null ? $this->clientOf($service) : null;
        if ($service === null || $client === null || in_array($service->server_id, FakeProvider::$down, true) || $service->server->isBackingOff()) {
            return;
        }
        $gone = $this->oracle[$service->id];
        unset(FakeProvider::$clients[$service->server_id][$service->remote_name], $this->oracle[$service->id]);
        $this->minute();
        self::assertSame(SubscriptionStatus::Deleted, $service->refresh()->status, $this->at('its panel no longer has it'));
        Carbon::setTestNow(Carbon::now()->addMinutes($this->pickOf([1, 60, 24 * 60, 60 * 60])));
        $this->oracle[$service->id] = $gone;
        FakeProvider::put($service->server, $client);
        if (self::works($client)) {
            $this->grew($service, $this->random->getInt(1, self::GB));
        }
        $this->minute();
        if (!$service->server->refresh()->isBackingOff()) {
            self::assertNotSame(SubscriptionStatus::Deleted, $service->refresh()->status, $this->at('there again: taken back'));
        }
    }

    /** A client switched on by hand on its panel while the shop keeps it off: the meter switches it off again. */
    private function handOn(): void
    {
        $service = $this->live();
        $client = $service !== null ? $this->clientOf($service) : null;
        if ($service === null || $client === null || $client->enabled) {
            return;
        }
        FakeProvider::put($service->server, new ClientInfo(
            name: $client->name,
            enabled: true,
            uploadBytes: $client->uploadBytes,
            downloadBytes: $client->downloadBytes,
            totalBytes: $client->totalBytes,
            expiry: $client->expiry,
            subscriptionUrl: $client->subscriptionUrl,
            ipLimit: $client->ipLimit,
        ));
    }

    /** A client that runs given a cap — used up already, or soon — or an end date by hand on its panel, or switched off there. */
    private function handOff(): void
    {
        $service = $this->live();
        $client = $service !== null ? $this->clientOf($service) : null;
        if ($service === null || $client === null || !self::works($client)) {
            return;
        }
        $how = $this->random->getInt(1, 5);
        $used = $client->uploadBytes + $client->downloadBytes;
        FakeProvider::put($service->server, new ClientInfo(
            name: $client->name,
            enabled: $how !== 1,
            uploadBytes: $client->uploadBytes,
            downloadBytes: $client->downloadBytes,
            totalBytes: match ($how) {
                2 => max(1, $used),
                3 => $used + 500 * self::MB,
                default => $client->totalBytes,
            },
            expiry: match ($how) {
                4 => Expiry::at(Carbon::now()->subMinute()->toDateTimeImmutable()),
                5 => Expiry::at(Carbon::now()->addMinutes(30)->toDateTimeImmutable()),
                default => $client->expiry,
            },
            subscriptionUrl: $client->subscriptionUrl,
            ipLimit: $client->ipLimit,
        ));
        $this->publish($service);
    }

    /** Whether the client's traffic goes through: switched on, and within the cap and the end date it has on its panel. */
    private static function works(ClientInfo $client): bool
    {
        $deadline = $client->expiry->deadline();

        return $client->enabled
            && ($client->totalBytes <= 0 || $client->uploadBytes + $client->downloadBytes < $client->totalBytes)
            && ($deadline === null || $deadline->getTimestamp() > Carbon::now()->getTimestamp());
    }

    /** A change that outlasts its hold — a new link, a move — written by the row's key: the meter goes on from its cursor. */
    private function lostHold(): void
    {
        $service = $this->live();
        if ($service === null || in_array($service->server_id, FakeProvider::$down, true)) {
            return;
        }
        if ($this->random->getInt(0, 1) === 0 || !$this->provisioning->rotatable($service)) {
            $this->move(stealHold: true);

            return;
        }
        $this->stealsAt($service, 'rotateClientCredentials');
        try {
            $this->provisioning->rotateLink($service);
        } catch (ValidationException|ServiceBusyException|ProviderException) {
            // Nothing rotated.
        } finally {
            FakeProvider::$onCall = null;
        }
    }

    /** Another change takes the service's hold as its panel is asked `$call` (its time ran out meanwhile). */
    private function stealsAt(Subscription $service, string $call): void
    {
        FakeProvider::$onCall = static function (int $server, string $asked) use ($service, $call): void {
            if ($asked === $call) {
                FakeProvider::$onCall = null;
                Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($service->id)->update(['lease_token' => str_repeat('b', 32), 'leased_until' => Carbon::now()->subSecond()]);
            }
        };
    }

    /** The bytes the meter counts of the service: charged, and not charged yet. */
    private function metered(int $id): int
    {
        $service = Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($id);

        return $service->meter_billed_bytes + $service->meter_unbilled_bytes;
    }

    /**
     * What the service's client used that the meter has not read: past its cursor — or, its count reset and the meter
     * waiting to make that out (its cursor where it was), all it counted since. The meter made it out once its cursor
     * moved: down, it took the reset, and what the count had grown by when first read — one of those its panel showed since
     * — is lost; up, it grew past the cursor before it was read twice below half of it, and what it counted up to there is.
     */
    private function unread(int $id): int
    {
        $cursor = (int) Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($id)->value('meter_counter_bytes');
        ['truth' => $truth, 'counter' => $counter, 'lost' => $lost, 'reset' => $reset, 'base' => $base, 'shown' => $shown] = $this->oracle[$id];
        if ($reset !== null && $cursor !== $reset) {
            $gone = $truth - $lost - ($counter - $cursor) - $this->metered($id);
            self::assertContains($base + $gone, $cursor > $reset ? [...$shown, $reset] : $shown, $this->at("service #{$id}: of the count that went on from {$base}, just what it had grown by at its first reading is lost"));
            self::assertTrue($base + $gone > 0 && $base + $gone < $cursor && $gone >= -self::JITTER, $this->at("service #{$id}: what it grew by since is metered, and that alone"));
            $this->oracle[$id] = ['lost' => $lost + $gone, 'reset' => null, 'base' => 0, 'shown' => []] + $this->oracle[$id];
            $reset = null;
        }

        return $reset !== null ? $counter - $base : $counter - $cursor;
    }

    /** The most a last read of the service's client (a move, a delete) may miss: what a rounded read is below its count, or a reset not made out yet. */
    private function mayLose(Subscription $service): int
    {
        return $this->oracle[$service->id]['reset'] !== null ? $this->oracle[$service->id]['counter'] - $this->oracle[$service->id]['base'] : ($this->jittery[$service->server_id] ? self::JITTER : 0);
    }

    private function support(): void
    {
        $service = $this->live();
        if ($service === null || in_array($service->server_id, FakeProvider::$down, true)) {
            return;
        }
        try {
            $this->provisioning->setEnabled($service, $service->status === SubscriptionStatus::Disabled);
        } catch (ProviderException|ServiceBusyException) {
            // A panel that failed it: nothing switched.
        }
    }

    private function pool(): void
    {
        $this->service(TrafficPool::class)->adjust($this->agentShop, $this->panelActor(), $this->random->getInt(1, 4) * self::GB, 'خرید آزمایشی');
    }

    /** Every panel up, reading its count, past any backoff, read twice: the books, and each service's use exactly. */
    private function settleDown(): void
    {
        $this->step = 0;
        FakeProvider::$down = [];
        FakeProvider::$refusing = [];
        foreach ($this->servers as $server) {
            $this->jittery[$server->id] = false;
        }
        foreach (array_keys($this->oracle) as $id) {
            $this->publish(Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($id));
        }
        Carbon::setTestNow(Carbon::now()->addMinutes(30));
        $this->minute();
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->minute();

        foreach (array_keys($this->oracle) as $id) {
            // A count reset and idle since is not made out yet: it is, once it grows.
            $unread = $this->unread($id);
            self::assertSame($this->oracle[$id]['reset'] !== null ? $this->oracle[$id]['counter'] - $this->oracle[$id]['base'] : 0, $unread, $this->at("service #{$id} is read to its last byte"));
        }
        self::assertGreaterThan(0, UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->count(), $this->at('the walk charged something'));
    }

    // —— The books ——

    private function checkBooks(): void
    {
        foreach (array_keys($this->oracle) as $id) {
            $service = Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($id);
            $metered = $service->meter_billed_bytes + $service->meter_unbilled_bytes;
            $unread = $this->unread($id);
            self::assertSame($this->oracle[$id]['truth'] - $this->oracle[$id]['lost'] - $unread, $metered, $this->at("service {$service->remote_name} is metered exactly what it used, but what is unread or lost"));
            $charges = UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('subscription_id', $id)->get();
            self::assertSame($service->meter_billed_bytes, (int) $charges->sum('bytes'), $this->at("service {$service->remote_name}'s charges add up to its bytes charged"));
            self::assertSame(Money::normalize($service->meter_spent), self::sum($charges->pluck('amount')->all()), $this->at("service {$service->remote_name}'s charges add up to its Toman"));
            self::assertLessThanOrEqual($metered, (int) $charges->sum('pool_bytes'), $this->at("service {$service->remote_name}: no more bytes drawn from an agent than it used"));
            // The Toman oracle: what the customer paid is what the bytes charged are worth at each charge's price, rounded
            // down by less than a Toman a charge — never more.
            $worth = '0';
            foreach ($charges as $charge) {
                $worth = bcadd($worth, bcdiv(bcmul((string) $charge->bytes, Money::normalize($charge->gb_price), 2), (string) self::GB, 6), 6);
            }
            $paid = self::sum($charges->pluck('amount')->all());
            self::assertLessThanOrEqual(0, bccomp($paid, $worth, 6), $this->at("service {$service->remote_name} paid no more than its bytes are worth"));
            if ($charges->isNotEmpty()) {
                self::assertLessThan(0, bccomp($worth, bcadd($paid, (string) $charges->count(), 6), 6), $this->at("service {$service->remote_name} paid what its bytes are worth, within a Toman a charge"));
            }
        }

        $charges = UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->get();
        $lines = WalletTransaction::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($charges->pluck('wallet_transaction_id')->filter()->all())->get()->keyBy('id');
        $paidCharges = 0;
        foreach ($charges as $charge) {
            if ($charge->wallet_transaction_id === null) {
                // The agent's traffic given alone: no money, no bytes charged.
                self::assertSame(['0.00', 0], [Money::normalize($charge->amount), $charge->bytes], $this->at("charge #{$charge->id} without a wallet line moves no money"));
                self::assertGreaterThan(0, $charge->pool_bytes, $this->at("charge #{$charge->id} without a wallet line gives an agent's traffic"));
                continue;
            }
            $paidCharges++;
            $line = $lines->get($charge->wallet_transaction_id);
            self::assertInstanceOf(WalletTransaction::class, $line, $this->at("charge #{$charge->id} has its wallet line"));
            self::assertSame([WalletTransactionType::Debit, Money::normalize($charge->amount), $charge->user_id], [$line->type, Money::normalize($line->amount), $line->user_id], $this->at("charge #{$charge->id}'s line"));
            self::assertSame(Money::normalize($charge->amount), Money::normalize(Meter::owed($charge->bytes, Money::normalize($charge->gb_price))), $this->at("charge #{$charge->id}'s Toman is what its bytes are worth"));
            if ((int) $charge->bot_id === Bot::MAIN) {
                self::assertSame(0, $charge->pool_bytes, $this->at("charge #{$charge->id} of the main shop draws no agent's traffic"));
            }
        }
        $usageLines = WalletTransaction::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('type', WalletTransactionType::Debit->value)->where('description', 'like', 'مصرف سرویس %')->count();
        self::assertSame($paidCharges, $usageLines, $this->at('no usage debit without its charge'));
        self::assertSame(self::sum($charges->pluck('amount')->all()), self::sum(WalletTransaction::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('description', 'like', 'مصرف سرویس %')->pluck('amount')->all()), $this->at('the usage debits are the charges'));

        $drawn = -(int) TrafficTransaction::query()->where('bot_id', $this->agentShop->id)->where('type', TrafficTransactionType::Usage->value)->sum('bytes');
        self::assertSame((int) $charges->where('bot_id', $this->agentShop->id)->sum('pool_bytes'), $drawn, $this->at('the agent\'s pool gave exactly the bytes its shop\'s charges record'));
    }

    /**
     * After a run: the switch rule holds still for every service — its wallet less what it owes, its shop's agent's
     * traffic, its reason (Meter::offFor()) leave it as it is —, why it is off is kept with when, and each panel that
     * answers (from the run's start: one in backoff then is asked the next time) and does what it is asked has each client
     * as the service runs, support's switch never undone.
     */
    private function checkLevels(): void
    {
        $asked = $this->asked();
        foreach (array_keys($this->oracle) as $id) {
            $service = Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->with(['user', 'server', 'plan'])->findOrFail($id);
            $user = User::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($service->user_id);
            $wallet = $user->spendable();
            foreach (Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->with('plan')->whereKey(array_keys($this->oracle))->where('user_id', $user->id)->get() as $theirs) {
                $wallet = Money::subtract($wallet, Meter::owes($theirs));
            }
            $pool = (int) $service->bot_id === Bot::MAIN ? null : $this->agentShop->trafficBalance() - $this->undrawn();
            $reason = Meter::reasonOf($service);
            self::assertSame($reason, Meter::offFor($reason, $wallet, $pool, '0', '1000'), $this->at("{$service->remote_name}: a wallet of {$wallet} (pool {$pool}) leaves it as it is"));
            self::assertSame($service->meter_off_at === null, $service->meter_off_reason === null, $this->at("{$service->remote_name}: off, and why, together"));
            self::assertSame([0, null, 0, null], [$service->traffic_limit_bytes, $service->expires_at, $service->duration_hours, $service->ended_at], $this->at("{$service->remote_name}: no cap, no end"));
            self::assertNotSame(SubscriptionStatus::Expired, $service->status, $this->at("{$service->remote_name} never ends"));
            $client = $this->clientOf($service);
            $server = $service->server;
            if ($client === null || in_array($server->id, FakeProvider::$down, true) || $server->isBackingOff() || in_array($server->id, $this->passedBy, true) || isset(FakeProvider::$refusing[$server->id])) {
                continue;
            }
            if ($service->status === SubscriptionStatus::Disabled) {
                self::assertFalse(self::works($client), $this->at("{$service->remote_name}: support's switch stands"));
            }
            $runs = $service->runs();
            if ($runs && !self::works($client) && $client->totalBytes > 0 && $client->uploadBytes + $client->downloadBytes > $service->upload_bytes + $service->download_bytes) {
                continue; // past a cap set by hand after this run read it: the next one sees it
            }
            if (self::works($client) !== $runs && isset($asked[$id]) && $asked[$id] === ($this->askedBefore[$id] ?? null)) {
                // Not switched when last asked, or switched off again since: this run left it for a while.
                self::assertSame(!$runs, $asked[$id][2], $this->at("{$service->remote_name}: asked at once for the other switch"));
                self::assertLessThan($runs ? 3600 : 180, Carbon::now()->getTimestamp() - $asked[$id][1], $this->at("{$service->remote_name}: waited with for so long at most"));
                self::assertSame($runs, $service->meter_panel_off, $this->at("{$service->remote_name}: the row knows its panel"));
                continue;
            }
            self::assertSame($service->runs(), self::works($client), $this->at("{$service->remote_name}: its client is switched as it runs"));
            self::assertSame(!$service->runs(), $service->meter_panel_off, $this->at("{$service->remote_name}: the row knows its panel"));
        }
    }

    /** The bytes the agent's shop's live services used and its agent's traffic has not given yet. */
    private function undrawn(): int
    {
        $services = Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey(array_keys($this->oracle))->where('bot_id', $this->agentShop->id)->get();
        $drawn = (int) UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereIn('subscription_id', $services->modelKeys())->sum('pool_bytes');

        return (int) $services->sum(static fn(Subscription $service): int => $service->meteredBytes()) - $drawn;
    }

    // —— The walk's helpers ——

    /** @return array<int, array{int, int, bool, bool}> What the meter keeps of the switches it asked of the panels (MeterUsageTask::waits()) */
    private function asked(): array
    {
        $kept = $this->service(Settings::class)->get('metering.switches_asked', [], Bot::MAIN);
        self::assertIsArray($kept);

        return $kept;
    }

    /** A live service, read afresh; null when none is left. */
    private function live(): ?Subscription
    {
        if ($this->oracle === []) {
            return null;
        }

        return Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->with(['user', 'server', 'plan'])->findOrFail($this->pickOf(array_keys($this->oracle)));
    }

    /** @return list<Subscription> The live services on the server */
    private function liveOn(Server $server): array
    {
        return Subscription::query()->withoutGlobalScope(CurrentBot::SCOPE)->with('server')->whereKey(array_keys($this->oracle))->where('server_id', $server->id)->orderBy('id')->get()->all();
    }

    private function clientOf(Subscription $service): ?ClientInfo
    {
        return FakeProvider::$clients[$service->server_id][$service->remote_name] ?? null;
    }

    /**
     * The service's client on its panel reads its count — a little less, now and then, on a GB-rounding panel —, or the
     * wrong `$reading` a panel answers once (a glitch). A client past its cap or its end date is switched off by its panel
     * — S3 says it by its numbers alone.
     */
    private function publish(Subscription $service, ?int $reading = null): void
    {
        $client = $this->clientOf($service);
        if ($client === null) {
            return;
        }
        $counter = $this->oracle[$service->id]['counter'];
        $reading ??= $this->jittery[$service->server_id] && $counter > 4 * self::JITTER ? $counter - $this->random->getInt(0, self::JITTER) : $counter;
        $published = static fn(bool $enabled): ClientInfo => new ClientInfo(
            name: $client->name,
            enabled: $enabled,
            uploadBytes: $reading < 0 ? 0 : intdiv($reading, 3),
            downloadBytes: $reading < 0 ? $reading : $reading - intdiv($reading, 3),
            totalBytes: $client->totalBytes,
            expiry: $client->expiry,
            subscriptionUrl: $client->subscriptionUrl,
            ipLimit: $client->ipLimit,
        );
        if ($this->oracle[$service->id]['reset'] !== null) {
            $this->oracle[$service->id]['shown'][] = $reading;
        }
        FakeProvider::put($service->server, $published($client->enabled && ($service->server->name === 'S3' || self::works($published(true)))));
    }

    /**
     * @template T
     * @param list<T> $items
     * @return T
     */
    private function pickOf(array $items): mixed
    {
        return $items[$this->random->getInt(0, count($items) - 1)];
    }

    /**
     * What was logged as an error, with its exception's message: a panel out of reach is a warning, a failure is not.
     *
     * @param list<LogRecord> $records
     * @return list<string>
     */
    private static function errors(array $records): array
    {
        $errors = [];
        foreach ($records as $record) {
            if ($record->level->isHigherThan(Level::Warning)) {
                $exception = $record->context['exception'] ?? null;
                $errors[] = $record->message . ($exception instanceof \Throwable ? ' — ' . $exception->getMessage() : '');
            }
        }

        return $errors;
    }

    /** @param list<mixed> $amounts */
    private static function sum(array $amounts): string
    {
        return array_reduce($amounts, static fn(string $sum, mixed $amount): string => Money::add($sum, (string) $amount), '0.00');
    }

    private function at(string $what): string
    {
        return "seed {$this->seed}, step {$this->step}: {$what}";
    }
}
