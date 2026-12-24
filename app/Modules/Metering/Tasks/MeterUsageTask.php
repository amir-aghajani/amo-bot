<?php

declare(strict_types=1);

namespace App\Modules\Metering\Tasks;

use App\Core\Database\ChangeFeed;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Metering\Services\UsageWarnings;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Psr\Log\LoggerInterface;

/**
 * «پرداخت به ازای مصرف», every minute across every shop (Meter): the metered services read from their panels and
 * charged, then each switched by its customer's wallet.
 * - The servers with metered services, those read longest ago first — so a run cut short goes on from the ones it did not
 *   reach —: each read (ProvisioningService::meterServer()), then its services charged what each comes to by itself
 *   (Meter::mayCharge()), read or not, running or off: what an earlier read found, or one used up to its switch, is owed
 *   all the same. A quiet minute, nothing due, writes only when they were read. A server that breaks holds up no other.
 * - The metered services gone from their panels in the last day, charged what they owed.
 * - Every metered service's switch decided, by what its customer's wallet and its shop's agent's traffic have left once
 *   all their services owe, or used, is taken (Meter::walletsLeft(), poolsLeft()): nothing left, and each is charged
 *   whatever it comes to and off (decide()). No panel is waited for before all are decided.
 * - Then the clients brought to that on their panels (switches()), no panel's trouble taking the others' time.
 * - Last, the customers a charge brought near the end of their wallet reminded of it (UsageWarnings::check()): one whose
 *   service this very run switched off is told that alone.
 * The scheduler goes through it last, on the time the run has left; it always gets LEAST_SECONDS, however little that is.
 * The charges are written quietly (ChangeFeed::quietly()): each shop charged moves its screens once a run. They are
 * right whatever the gap between two runs — a shared host's cron every five minutes, a panel out of reach for hours —:
 * each read is measured against the service's cursor.
 */
final class MeterUsageTask implements Task
{
    /**
     * The least time a run works, whatever the scheduler has left for it: with many shops, each of their tasks may use its
     * whole share up, and the turn the meter is left with — last of the run — come to a fraction of a second, minute after
     * minute. On top of Scheduler::RUN_SECONDS it still ends within the minute between two ticks.
     */
    public const LEAST_SECONDS = 10;

    /**
     * The least time a server's charges, then the decisions, and the first switches after them, get however late a slow
     * panel's answer came: one that takes the run's whole time to answer, minute after minute, is still charged for, and
     * its services switched.
     */
    private const CHARGING_SECONDS = 2;
    private const DECIDING_SECONDS = 2;
    private const SWITCHING_SECONDS = 3;

    /** The part of its share of the scheduler's time the reads and charges may take: the rest is the switches'. */
    private const READING_SHARE = 0.7;

    /** How many metered services the decisions read at a time. */
    private const BATCH = 500;

    /** How many times the switches are gone through while a charge at a switch-off moved a wallet. */
    private const PASSES = 3;

    /** How many switches in a row a panel may fail before it is left for the next run. */
    private const GIVE_UP = 3;

    /** How long a metered service gone from its panel is still charged what it owed: a day. */
    private const GONE_SECONDS = 24 * 3600;

    /** Where the switches asked of the panels lately are kept between two runs (waits()): the main shop's settings. */
    private const ASKED = 'metering.switches_asked';

    /**
     * The longest wait before a switch is asked again of a panel that did not take it, or took it back: an hour for one to
     * be on; a few minutes for one to be off, which works on meanwhile with nobody paying. And how long that is remembered.
     */
    private const LONGEST_WAIT = 3600;
    private const LONGEST_WAIT_OFF = 180;
    private const REMEMBERED = 2 * self::LONGEST_WAIT;

    /** From which time on a client switched on again is logged: its panel has something against it the shop cannot take off. */
    private const TELLING = 3;

    /** The tables a charge writes that the panels show: the service, its customer's wallet, an agent's traffic. */
    private const CHARGED = ['subscriptions', 'wallet_transactions', 'traffic_transactions'];

    /** @var array<int, true> The shops this run charged in, by bot id (bump()) */
    private array $charged = [];

    /** @var array<int, Subscription> The services this run charged money for, by id: their customers may be reminded (remind()) */
    private array $paid = [];

    /** @var array<int, array{numeric-string, numeric-string}> Each shop's stop line and least charge as this run read them, by bot id (lines()) */
    private array $lines = [];

    /**
     * The switches asked of the panels lately, by service id: how many times, when last, whether off, and whether its
     * client was not seen so since.
     *
     * @var array<int, array{int, int, bool, bool}>
     */
    private array $asked = [];

    /**
     * The services whose client is to follow, as decide() found them, by id, with what it decided of each (null: earlier):
     * those no panel is asked for, and by server id those its panel is asked for the first time, and again.
     *
     * @var array<int, string|null>
     */
    private array $settled = [];

    /** @var array<int, array<int, string|null>> */
    private array $first = [];

    /** @var array<int, array<int, string|null>> */
    private array $later = [];

    /** @var array<int, float> The seconds this run waited for each panel, by server id */
    private array $waited = [];

    /** @var array<int, int> The switches each panel failed in a row, by server id; one in trouble before this run starts at 1 */
    private array $failed = [];

    /** @var array<int, array{server: string, id: int, name: string, message: string, more: int}> What the log is to say of each panel (complain()) */
    private array $trouble = [];

    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly Meter $meter,
        private readonly MeteringSettings $settings,
        private readonly UsageWarnings $warnings,
        private readonly Settings $store,
        private readonly Budget $budget,
        private readonly ChangeFeed $feed,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(): void
    {
        [$this->charged, $this->paid, $this->lines, $this->waited, $this->failed, $this->trouble] = [[], [], [], [], [], []];
        $this->asked = $kept = $this->remembered();
        $this->atLeast(self::LEAST_SECONDS);
        $start = microtime(true);
        $reading = fn(): float => $start + ($this->budget->deadline() - $start) * self::READING_SHARE;
        try {
            foreach ($this->servers() as $server) {
                if (microtime(true) >= $reading()) {
                    break;
                }
                try {
                    $this->meterServer($server, $reading());
                } catch (\Throwable $e) {
                    $this->logger->error('The meter could not go through {server}: {message}', ['server' => $server->name, 'message' => $e->getMessage(), 'exception' => $e]);
                }
            }
            $this->atLeast(self::SWITCHING_SECONDS);
            $this->gone();
            // A charge at a switch-off moves its customer's wallet: their services are decided again, in time or not.
            for ($pass = 1; $pass <= self::PASSES; $pass++) {
                $late = $pass > 1 && microtime(true) >= $this->budget->deadline();
                $this->atLeast(self::DECIDING_SECONDS);
                $this->decide();
                if (!$this->switches($late) || $late) {
                    break;
                }
            }
            $this->remind();
        } finally {
            $this->complain();
            if ($this->asked !== $kept) {
                $this->feed->quietly(fn() => $this->store->set(self::ASKED, $this->asked, Bot::MAIN));
            }
            $this->bump();
        }
    }

    /** The run's time from now on brought up to `$seconds`, where the scheduler left it less. */
    private function atLeast(int $seconds): void
    {
        if ($this->budget->seconds() < $seconds) {
            $this->budget->turn($seconds);
        }
    }

    /**
     * The servers with services to read (read()), those read longest ago first: by the latest read of any of them — one
     * client that cannot be read never holds its server first —, and last the ones whose services are all gone, which no
     * read moves on.
     *
     * @return list<Server>
     */
    private function servers(): array
    {
        $order = self::read()
            ->groupBy('server_id')
            ->select('server_id')
            ->selectRaw('MAX(last_synced_at) AS read_at')
            ->selectRaw('MIN(CASE WHEN status = ? THEN 1 ELSE 0 END) AS gone', [SubscriptionStatus::Deleted->value])
            ->orderBy('gone')
            ->orderBy('read_at')
            ->orderBy('server_id')
            ->toBase()
            ->pluck('server_id')
            ->map(static fn(mixed $id): int => (int) $id)
            ->all();
        $servers = Server::query()->whereKey($order)->get()->keyBy('id');

        return array_values(array_filter(array_map(static fn(int $id): ?Server => $servers->get($id), $order)));
    }

    /**
     * The server's metered services read from its panel — unless it is in backoff —, those looked at longest ago first
     * (`updated_at`, which moves for one that could not be read too, so none is first every minute) and none once `$until`
     * (microtime) has passed, and each that may owe a charge (Meter::mayCharge(), by its wallet and
     * its agent's traffic read for all of them at once) charged. A read that breaks holds up no charge of what is known.
     */
    private function meterServer(Server $server, float $until): void
    {
        $services = self::read()->where('server_id', $server->id)->with('plan')->oldest('updated_at')->oldest('id')->get();
        $before = [];
        $on = [];
        foreach ($services as $service) {
            $service->setRelation('server', $server);
            $before[$service->id] = $service->meter_unbilled_bytes;
            $on[$service->id] = !$service->meter_panel_off;
        }
        if (!$server->isBackingOff()) {
            $asked = microtime(true);
            try {
                $this->provisioning->meterServer($server, $services, $until);
            } catch (ProviderException $e) {
                $this->logger->warning('Could not read the metered services on {server}: {message}', ['server' => $server->name, 'message' => $e->getMessage()]);
            } catch (\Throwable $e) {
                $this->logger->error('The meter could not go through {server}: {message}', ['server' => $server->name, 'message' => $e->getMessage(), 'exception' => $e]);
            }
            $this->waited[$server->id] = microtime(true) - $asked;
        }

        foreach ($services as $service) {
            if ($on[$service->id] === $service->meter_panel_off && $service->status === SubscriptionStatus::Active && $service->meter_panel_off === !$service->runs()) {
                $this->found($service);
            }
        }

        // One gone from its panel is gone()'s to charge.
        $owing = $services->filter(static fn(Subscription $service): bool => $service->meter_unbilled_bytes > 0 && $service->status !== SubscriptionStatus::Deleted);
        $wallets = [];
        foreach ($owing->pluck('user_id')->unique()->chunk(self::BATCH) as $ids) {
            foreach (User::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($ids->all())->select('users.*')->addSelect(User::balanceColumn())->get() as $user) {
                $wallets[$user->id] = Money::normalize($user->spendable());
            }
        }
        $pools = Meter::pools(self::bots($owing));
        $stop = max($this->budget->deadline(), microtime(true) + self::CHARGING_SECONDS);
        foreach ($owing as $service) {
            if (microtime(true) >= $stop) {
                return;
            }
            $bot = (int) $service->bot_id;
            [$line, $least] = $this->lines($bot);
            $wallet = $wallets[$service->user_id] ?? '0.00';
            if (!Meter::mayCharge($service, $wallet, $pools[$bot] ?? null, $line, $least, moved: $service->meter_unbilled_bytes !== $before[$service->id])) {
                continue;
            }
            $charge = $this->charge($service, forced: false);
            if ($charge !== null) {
                // The customer's other services here are weighed against what it left.
                $wallets[$service->user_id] = Money::subtract($wallet, $charge->amount);
                if (isset($pools[$bot])) {
                    $pools[$bot] -= $charge->pool_bytes;
                }
            }
        }
    }

    /** The service charged what it owes (Meter::settle()), quietly, its customer not reminded yet (remind()); a failure logged. */
    private function charge(Subscription $service, bool $forced): ?UsageCharge
    {
        try {
            $charge = $this->feed->quietly(fn(): ?UsageCharge => $this->meter->settle($service, $forced, warns: false));
            if ($charge !== null) {
                $this->charged[(int) $service->bot_id] = true;
                if (!$forced && Money::isPositive($charge->amount)) {
                    $this->paid[$service->id] = $service;
                }
            }

            return $charge;
        } catch (\Throwable $e) {
            $this->logger->error('Could not charge metered subscription {id} ({name}): {message}', ['id' => $service->id, 'name' => $service->remote_name, 'message' => $e->getMessage(), 'exception' => $e]);

            return null;
        }
    }

    /** A service whose panel took its switch without an answer (Meter::found()): charged and told; a failure logged. */
    private function found(Subscription $service): void
    {
        try {
            $this->meter->found($service);
        } catch (\Throwable $e) {
            $this->logger->error('Could not charge metered subscription {id} ({name}): {message}', ['id' => $service->id, 'name' => $service->remote_name, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * The services charged this run, the switches gone through: their customers reminded of a wallet that runs low, while
     * time lasts — one not reached is reminded at the service's next charge.
     */
    private function remind(): void
    {
        foreach ($this->paid as $service) {
            if (microtime(true) >= $this->budget->deadline()) {
                break;
            }
            $this->warnings->check($service);
        }
        $this->paid = [];
    }

    /**
     * The stop line and the least charge of the shop of bot `$bot`, read once a run.
     *
     * @return array{numeric-string, numeric-string}
     */
    private function lines(int $bot): array
    {
        return $this->lines[$bot] ??= CurrentBot::run($bot, fn(): array => [$this->settings->stopBalance(), $this->settings->leastCharge()]);
    }

    /**
     * The shops of `$services`, by bot id.
     *
     * @param SupportCollection<int, Subscription> $services
     * @return list<int>
     */
    private static function bots(SupportCollection $services): array
    {
        return array_values($services->map(static fn(Subscription $service): int => (int) $service->bot_id)->unique()->all());
    }

    /**
     * Every metered service's switch decided (Meter::offFor()), a batch at a time while the run's time lasts, by what is
     * left of its customer's wallet and its shop's agent's traffic once all their services' unpaid use is taken — on
     * whatever servers, in whatever batch they are. Nothing left, each is charged what it owes, however little, whether or
     * not its panel then takes the switch. Database work alone: whose client is then to follow is kept for switches().
     */
    private function decide(): void
    {
        [$this->settled, $this->first, $this->later] = [[], [], []];
        // Each customer read once, their balance with them.
        $balance = static fn(Relation $user) => $user->select('users.*')->addSelect(User::balanceColumn());
        Meter::services()->with(['user' => $balance, 'server', 'plan'])->chunkById(self::BATCH, function (SupportCollection $services): bool {
            $wallets = Meter::walletsLeft($services->map(static fn(Subscription $service): User => $service->user)->unique('id'));
            $pools = Meter::pools(self::bots($services));
            $poolsLeft = Meter::poolsLeft($pools);
            foreach ($services as $service) {
                if (microtime(true) >= $this->budget->deadline()) {
                    return false;
                }
                $bot = (int) $service->bot_id;
                [$stop, $least] = $this->lines($bot);
                $wallet = $wallets[$service->user_id];
                $pool = $poolsLeft[$bot] ?? null;
                $spent = Money::compare($wallet, $stop) <= 0 && Money::isPositive(Meter::owes($service));
                if ($spent || ($pool !== null && $pool <= 0 && $pools[$bot] > 0 && $service->meter_unbilled_bytes > 0)) {
                    $this->charge($service, forced: true);
                }
                $now = Meter::reasonOf($service);
                $turned = null;
                if (Meter::offFor($now, $wallet, $pool, $stop, $least) !== $now || $service->meter_off_reason !== $now || Meter::ahead($service->meter_off_at)) {
                    try {
                        $turned = $this->meter->decide($service);
                    } catch (\Throwable $e) {
                        $this->logger->error('Could not switch metered subscription {id} ({name}) by its balance: {message}', ['id' => $service->id, 'name' => $service->remote_name, 'message' => $e->getMessage(), 'exception' => $e]);
                        continue;
                    }
                }
                $this->follows($service, $turned);
            }

            return true;
        });
        foreach ($this->later as &$services) {
            // Those left longest first.
            uksort($services, fn(int $a, int $b): int => $this->asked[$a][1] <=> $this->asked[$b][1]);
        }
    }

    /**
     * Kept for switches() where the service's client is to follow what decide() found: `$turned` just now, or on its panel
     * another way than it is to be — not while its panel is in backoff, or was asked lately (waits()). One seen as it was
     * asked to be since, by whatever read it, is told of like one the meter's own read found (Meter::found()).
     */
    private function follows(Subscription $service, ?string $turned): void
    {
        $id = $service->id;
        $off = !$service->runs();
        if ($turned !== null || ($this->asked[$id][2] ?? $off) !== $off) {
            // Decided another way since it was asked: its panel is asked at once, whatever it did before.
            unset($this->asked[$id]);
        }
        $open = $this->asked[$id][3] ?? false;
        if ($service->meter_panel_off === $off) {
            if ($open) {
                $this->asked[$id][3] = false;
                if ($service->status === SubscriptionStatus::Active) {
                    $this->found($service);
                }
            }
            if ($turned !== null) {
                $this->settled[$id] = $turned;
            }

            return;
        }
        if ($open) {
            $this->failed[$service->server_id] ??= 1;
        }
        if ($service->server->isBackingOff() || $this->waits($id, $off)) {
            return;
        }
        if (isset($this->asked[$id])) {
            $this->later[$service->server_id][$id] = $turned;
        } else {
            $this->first[$service->server_id][$id] = $turned;
        }
    }

    /**
     * Whether a client not as it is to be on its panel, though that was asked for already, is left as it is in this run:
     * it is asked for again after a minute, then two, four… up to LONGEST_WAIT — a panel that switches it off again every
     * time (a cap or an end date its connector cannot take off it) is not asked every minute for good —, or, to be off, up
     * to LONGEST_WAIT_OFF. Meanwhile the service's page says it (`meter_panel_off`); its customer is told nothing. One
     * left alone for REMEMBERED seconds starts afresh.
     */
    private function waits(int $id, bool $off): bool
    {
        [$times, $last] = $this->asked[$id] ?? [0, 0];

        // Half a minute early: two runs a minute apart are never quite that.
        return $times > 0 && Carbon::now()->getTimestamp() - $last < min($off ? self::LONGEST_WAIT_OFF : self::LONGEST_WAIT, 60 * 2 ** min($times - 1, 10)) - 30;
    }

    /**
     * The clients decide() kept brought on their panels to what was decided (Meter::follow()), while the run's time lasts:
     * those no panel is asked for, then those asked for the first time, then the others. The panels take turns, those that
     * failed one, and those waited for longest in this run, last; one that failed GIVE_UP in a row is left for the next run:
     * no panel's trouble keeps another's services on. `$late`: only those no panel is asked for, whose customers would be
     * told by no later run. True when a charge at a switch-off moved a wallet, or an agent's traffic: what is left is
     * another then, and the switches are to be decided again.
     */
    private function switches(bool $late): bool
    {
        $moved = false;
        foreach ($this->settled as $id => $turned) {
            $moved = $this->switch($id, $turned) || $moved;
        }
        foreach ($late ? [] : [$this->first, $this->later] as $queues) {
            while ($queues !== [] && microtime(true) < $this->budget->deadline()) {
                $servers = array_keys($queues);
                usort($servers, fn(int $a, int $b): int => [$this->failed[$a] ?? 0, $this->waited[$a] ?? 0.0] <=> [$this->failed[$b] ?? 0, $this->waited[$b] ?? 0.0]);
                $server = $servers[0];
                $id = array_key_first($queues[$server]);
                if ($id === null || ($this->failed[$server] ?? 0) >= self::GIVE_UP) {
                    unset($queues[$server]);
                    continue;
                }
                $turned = $queues[$server][$id];
                unset($queues[$server][$id]);
                $asked = microtime(true);
                $moved = $this->switch($id, $turned) || $moved;
                $this->waited[$server] = ($this->waited[$server] ?? 0.0) + microtime(true) - $asked;
            }
        }

        return $moved;
    }

    /**
     * One client brought to what was decided of its service (Meter::follow()), and what its panel made of it remembered
     * for the runs to come (waits()) — decided again first: other panels were waited for since, and a top-up paid
     * meanwhile counts. True when a charge moved a wallet, or an agent's traffic.
     */
    private function switch(int $id, ?string $turned): bool
    {
        $service = Subscription::acrossShops()->with(['user', 'server', 'plan'])->find($id);
        if ($service === null) {
            return false;
        }
        try {
            $again = $this->meter->decide($service);
            if ($again !== null) {
                unset($this->asked[$id]);
                // Off in this run, and for another reason by now: it still went off in this run.
                $turned = $again === Meter::REASON_CHANGED ? $turned ?? $again : $again;
            }
            $off = !$service->runs();
            $before = $this->asked[$id] ?? null;
            $times = ($before[0] ?? 0) + 1;
            if ($service->meter_panel_off !== $off) {
                $this->asked[$id] = [$times, Carbon::now()->getTimestamp(), $off, true];
            }
            $moved = $this->meter->follow($service, $turned);
        } catch (ProviderException $e) {
            // Out of reach, it is in backoff now: no other of its clients is asked for.
            $this->failed[$service->server_id] = $e->unavailable() ? self::GIVE_UP : ($this->failed[$service->server_id] ?? 0) + 1;
            $this->troubled($service, $e->getMessage());

            return false;
        } catch (\Throwable $e) {
            $this->logger->error('Could not switch metered subscription {id} ({name}) by its balance: {message}', ['id' => $service->id, 'name' => $service->remote_name, 'message' => $e->getMessage(), 'exception' => $e]);

            return false;
        }
        if (!isset($this->asked[$id])) {
            return $moved;
        }
        if ($service->meter_panel_off !== $off) {
            // Its panel was not asked: a change holds the service, or it is gone.
            if ($before === null) {
                unset($this->asked[$id]);
            } else {
                $this->asked[$id] = $before;
            }

            return $moved;
        }
        $this->failed[$service->server_id] = 0;
        if ($off) {
            unset($this->asked[$id]);

            return $moved;
        }
        $this->asked[$id][3] = false;
        if ($times >= self::TELLING) {
            $this->troubled($service, "its panel keeps switching it off ({$times} times lately): look at its limits on the panel");
        }

        return $moved;
    }

    /** What a service's panel did instead of its switch, for the log: one line a panel and run (complain()). */
    private function troubled(Subscription $service, string $message): void
    {
        $said = $this->trouble[$service->server_id] ?? null;
        $this->trouble[$service->server_id] = $said !== null
            ? ['more' => $said['more'] + 1] + $said
            : ['server' => $service->server->name, 'id' => $service->id, 'name' => $service->remote_name, 'message' => $message, 'more' => 0];
    }

    /** The panels that did not switch their clients as they were asked to, one line each; they are asked again (waits()). */
    private function complain(): void
    {
        foreach ($this->trouble as $trouble) {
            $this->logger->warning('{server} does not keep the client {name} of metered subscription {id}, and {more} more, switched as their balances say: {message}', $trouble);
        }
    }

    /** @return array<int, array{int, int, bool, bool}> What the runs before this one kept of the switches they asked for, those left alone since dropped */
    private function remembered(): array
    {
        $now = Carbon::now()->getTimestamp();
        $kept = [];
        foreach ((array) $this->store->get(self::ASKED, [], Bot::MAIN) as $id => $entry) {
            // One of a clock that was ahead would never be asked for again before that time came.
            if (is_array($entry) && is_int($entry[0] ?? null) && is_int($entry[1] ?? null) && $entry[1] > $now - self::REMEMBERED && $entry[1] <= $now + Meter::CLOCK_SLACK) {
                $kept[(int) $id] = [$entry[0], $entry[1], (bool) ($entry[2] ?? false), (bool) ($entry[3] ?? false)];
            }
        }

        return $kept;
    }

    /** The metered services gone from their panels in the last day: what they owed charged, at once, while time lasts. */
    private function gone(): void
    {
        $services = Subscription::acrossShops()
            ->where('metered', true)
            ->where('status', SubscriptionStatus::Deleted->value)
            ->where('meter_unbilled_bytes', '>', 0)
            ->where('last_synced_at', '>=', Carbon::now()->subSeconds(self::GONE_SECONDS))
            ->orderBy('id')
            ->get();
        foreach ($services as $service) {
            if (microtime(true) >= $this->budget->deadline()) {
                return;
            }
            $this->charge($service, forced: true);
        }
    }

    /**
     * Each shop this run charged in moves its screens once (the charges were written quietly): one statement per table a
     * charge writes that changes no row — the change feed counts the statement (ChangeFeed) — in that shop.
     */
    private function bump(): void
    {
        foreach (array_keys($this->charged) as $bot) {
            try {
                CurrentBot::run($bot, function (): void {
                    foreach (self::CHARGED as $table) {
                        $this->db->table($table)->whereRaw('1 = 0')->update(['id' => $this->db->raw('id')]);
                    }
                });
            } catch (\Throwable $e) {
                $this->logger->warning('The screens of shop #{bot} were not told of the meter\'s charges: {message}', ['bot' => $bot, 'message' => $e->getMessage()]);
            }
        }
        $this->charged = [];
    }

    /**
     * The metered services a run reads: those still on their panels, and those their panels said lately they no longer have
     * — a list that shows one again takes it back (ProvisioningService::BACK_WITHIN_SECONDS).
     *
     * @return Builder<Subscription>
     */
    private static function read(): Builder
    {
        return Subscription::acrossShops()->where('metered', true)->where(static fn(Builder $q) => $q->where('status', '!=', SubscriptionStatus::Deleted->value)
            ->orWhere('last_synced_at', '>=', Carbon::now()->subSeconds(ProvisioningService::BACK_WITHIN_SECONDS)));
    }
}
