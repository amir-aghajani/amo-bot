<?php

declare(strict_types=1);

namespace App\Modules\Metering\Services;

use App\Core\Database\Ledger;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Telegram\Messages;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserActions;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * «پرداخت به ازای مصرف»: the meter of a service the wallet pays as it is used (Subscription::isMetered()). Every read of
 * its client moves it on (advance(), called by ProvisioningService): what the panel's count grew by waits, in bytes.
 * settle() turns the bytes into a wallet line in whole Toman, never refused (a debt the next top-up pays); in an agent's
 * shop the agent's traffic gives them too. decide() switches the service off while the wallet, or the agent's traffic,
 * cannot pay, and on again once it can; follow() brings its client on its panel to that.
 *
 * One wallet pays for all of a customer's services, and one agent's traffic for all of a shop's: what switches a service
 * is what is left once everything they owe, or used, is taken (walletsLeft(), poolsLeft()) — each alone may owe too little
 * to be charged for, and together more than there is.
 *
 * Each byte is charged once: the cursor only moves forward over what was metered, a count that goes back gives nothing
 * back, and the bytes a charge turns into money leave `meter_unbilled_bytes` in the transaction that writes the line.
 */
final class Meter
{
    /**
     * The wallet line of a charge: the service's client name — Latin, set apart as one piece so the Persian line around it
     * keeps its order wherever the line is shown —, and the traffic it charges for.
     */
    public const LINE = "مصرف سرویس \u{2068}%s\u{2069} (%s)";

    /** How old a service's last charge may get while what it owes stays under the least charge: a day (a wallet's lines). */
    public const CHARGE_EVERY_SECONDS = 24 * 3600;

    /** The most a service uses before its shop's agent's traffic gives it, whatever its charges in money wait for. */
    public const DRAW_EVERY_BYTES = Traffic::GIGABYTE;

    /** The most a client uses in a second: 10 Gbit/s. A count that grew faster is held until it is read again (advance()). */
    public const MOST_A_SECOND = 1_250_000_000;

    /** The least time a count's growth is weighed over: panels bring their counts up to date in steps. */
    private const STEP_SECONDS = 60;

    /**
     * How long after the reading before it a count bears a held one out: the sync and the meter may read a panel seconds
     * apart, and one passing error of its would then stand for two.
     */
    private const CONFIRM_SECONDS = 30;

    /** How far ahead of now a time kept may be; further, it was written while the clock was wrong (ahead()). */
    public const CLOCK_SLACK = 300;

    /**
     * Why a metered service is switched off (`meter_off_reason`): its customer's wallet pays for it no more, or its shop's
     * agent's traffic is used up.
     */
    public const WALLET = 'wallet';
    public const POOL = 'pool';

    /** What decide() decided: switched off, on again, or off still for another reason. */
    public const TURNED_OFF = 'off';
    public const TURNED_ON = 'on';
    public const REASON_CHANGED = 'reason';

    /** How many rows a bulk read asks for by id at a time. */
    private const BATCH = 500;

    public function __construct(
        private readonly MeteringSettings $settings,
        private readonly WalletService $wallet,
        private readonly TrafficPool $pool,
        private readonly ProvisioningService $provisioning,
        private readonly UsageWarnings $warnings,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Every shop's metered services still on their panels: running, or switched off — by support, or for the balance.
     *
     * @return Builder<Subscription>
     */
    public static function services(): Builder
    {
        return Subscription::acrossShops()->where('metered', true)->where('status', '!=', SubscriptionStatus::Deleted->value);
    }

    /**
     * A metered service's cursor and bytes unbilled once its panel reads `$reading` bytes used in all, `$seconds` after
     * the reading before, `$previous` (the row's counters):
     * - nothing, or less: a panel that lost its count — nothing is used, the cursor stays;
     * - at the cursor or above: what it grew by is used — unless no client could use that much in the time
     *   (MOST_A_SECOND): then nothing yet, until a second reading, half a minute later or more, is as high; a panel's
     *   passing error costs nothing, and since the cursor never moved, what it counts next is ordinary growth;
     * - below half the cursor, twice in a row and grown: another count now, that started afresh or came back with an older
     *   backup of the panel. The two cannot be told apart, so what it had counted when first read is billed to nobody — it
     *   may have been, before —: only what it grew by between the two is used. Seen once, or twice the same, it may be a dip;
     * - below the cursor otherwise: a panel counting in rounded GB; nothing is used, the cursor stays.
     *
     * @return array{meter_counter_bytes: int, meter_unbilled_bytes: int}
     */
    public static function advance(int $cursor, int $unbilled, int $reading, int $previous, int $seconds): array
    {
        // The reading before was held, and this one goes on from it: it stands.
        $from = $previous > $cursor && $reading >= $previous && $seconds >= self::CONFIRM_SECONDS ? $previous : $cursor;
        $most = self::MOST_A_SECOND * max(self::STEP_SECONDS, $seconds);
        $used = match (true) {
            $reading <= 0 => null,
            $reading >= $cursor => $reading - $from <= $most ? $reading - $cursor : null,
            $reading * 2 < $cursor && $previous > 0 && $reading > $previous && $reading - $previous <= $most => $reading - $previous,
            default => null,
        };

        return $used === null
            ? ['meter_counter_bytes' => $cursor, 'meter_unbilled_bytes' => $unbilled]
            : ['meter_counter_bytes' => $reading, 'meter_unbilled_bytes' => $unbilled + $used];
    }

    /**
     * What `$bytes` cost at `$gbPrice` Toman a GB, in whole Toman, rounded down: what a charge takes for them.
     *
     * @param numeric-string $gbPrice
     * @return numeric-string
     */
    public static function owed(int $bytes, string $gbPrice): string
    {
        return bcdiv(bcmul((string) max(0, $bytes), $gbPrice, Money::SCALE), (string) Traffic::GIGABYTE, 0);
    }

    /**
     * What the metered service owes for its bytes unbilled at its price now (priceOf()); '0' without one.
     *
     * @return numeric-string
     */
    public static function owes(Subscription $subscription): string
    {
        $price = $subscription->meter_unbilled_bytes > 0 ? self::priceOf($subscription) : null;

        return $price !== null ? self::owed($subscription->meter_unbilled_bytes, $price) : '0';
    }

    /**
     * The bytes a charge of `$amount` whole Toman (owed() of `$unbilled`) takes off the bytes unbilled at `$gbPrice` a
     * GB: what that amount pays for, rounded up — a customer never pays for part of a byte twice — and never more than
     * `$unbilled`; what is left is worth less than a Toman, and waits for the next charge.
     *
     * @param numeric-string $amount
     * @param numeric-string $gbPrice
     */
    public static function paidBytes(string $amount, string $gbPrice, int $unbilled): int
    {
        if (!Money::isPositive($gbPrice)) {
            return 0;
        }
        $worth = bcmul($amount, (string) Traffic::GIGABYTE, Money::SCALE);
        $bytes = bcdiv($worth, $gbPrice, 0);
        if (bccomp(bcmul($bytes, $gbPrice, Money::SCALE), $worth, Money::SCALE) < 0) {
            $bytes = bcadd($bytes, '1', 0);
        }

        return min(max(0, $unbilled), (int) $bytes);
    }

    /**
     * Whether what a service owes (`$owed`) is charged now: it comes to the least charge, its last charge (`$last`; when
     * it was made, before any) is a day old, or taking it leaves its customer's wallet (`$spendable`) at or below the
     * line the service stops at.
     *
     * @param numeric-string $owed
     * @param numeric-string $spendable
     * @param numeric-string $stop
     * @param numeric-string $least
     */
    public static function due(string $owed, ?Carbon $last, string $spendable, string $stop, string $least): bool
    {
        return Money::isPositive($owed) && (
            Money::compare($owed, $least) >= 0
            || ($last !== null && ($last->getTimestamp() <= Carbon::now()->getTimestamp() - self::CHARGE_EVERY_SECONDS || self::ahead($last)))
            || Money::compare(Money::subtract($spendable, $owed), $stop) <= 0
        );
    }

    /**
     * Whether a time the meter kept lies ahead of now: written while the server's clock was wrong. Taken as it stands, it
     * would hold up what counts from it until the clock came to it again, maybe months later.
     */
    public static function ahead(?Carbon $at): bool
    {
        return $at !== null && $at->getTimestamp() > Carbon::now()->getTimestamp() + self::CLOCK_SLACK;
    }

    /**
     * Whether an agent's traffic, `$left` of it, gives `$bytes` a service used though no charge in money is due: once they
     * come to what is left, or to DRAW_EVERY_BYTES; every byte once nothing is left.
     */
    public static function draws(int $bytes, int $left): bool
    {
        return $bytes > 0 && $bytes >= min(max(0, $left), self::DRAW_EVERY_BYTES);
    }

    /**
     * Whether settle() may charge the metered service now, by its row, its plan and its customer as a list read them:
     * due(), or enough for its agent's traffic (`$pool`; null in the main shop) to give. What keeps a quiet minute from
     * locking every service's row; settle() decides again under the locks.
     *
     * @param numeric-string $spendable
     * @param numeric-string $stop
     * @param numeric-string $least
     */
    public static function mayCharge(Subscription $subscription, string $spendable, ?int $pool, string $stop, string $least, bool $moved = true): bool
    {
        $unbilled = $subscription->meter_unbilled_bytes;

        // Off and nothing new: its agent's traffic gave all of it at the switch-off (settle(), forced).
        return $unbilled > 0 && (
            self::due(self::owes($subscription), $subscription->meter_charged_at ?? $subscription->created_at, $spendable, $stop, $least)
            || ($pool !== null && ($moved || !$subscription->meter_panel_off) && self::draws($unbilled, $pool))
        );
    }

    /**
     * What each customer's wallet can pay once all that their metered services owe is taken, by their id: what every rule
     * of theirs goes by (offFor(), stateOf(), resumeNeed(), UsageWarnings). Two queries, however many they are.
     *
     * @param iterable<User> $customers Their balances read with them (User::balanceColumn())
     * @return array<int, numeric-string>
     */
    public static function walletsLeft(iterable $customers): array
    {
        $left = [];
        foreach ($customers as $customer) {
            $left[$customer->id] = Money::normalize($customer->spendable());
        }
        foreach (array_chunk(array_keys($left), self::BATCH) as $ids) {
            $owing = self::services()->whereIn('user_id', $ids)->where('meter_unbilled_bytes', '>', 0)->with('plan')->get(['id', 'user_id', 'plan_id', 'meter_unbilled_bytes', 'meter_gb_price']);
            foreach ($owing as $service) {
                $left[$service->user_id] = Money::subtract($left[$service->user_id], self::owes($service));
            }
        }

        return $left;
    }

    /**
     * walletsLeft() of one customer.
     *
     * @return numeric-string
     */
    public static function walletLeft(User $customer): string
    {
        return self::walletsLeft([$customer])[$customer->id];
    }

    /**
     * What is left of the agents' traffic in the shops of `$bots`, as their ledgers say now, by bot id; the main shop, which
     * has none, is not in it.
     *
     * @param array<int> $bots
     * @return array<int, int>
     */
    public static function pools(array $bots): array
    {
        $bots = array_values(array_diff(array_unique($bots), [Bot::MAIN]));
        if ($bots === []) {
            return [];
        }
        $pools = array_fill_keys($bots, 0);
        foreach (Bot::query()->whereKey($bots)->select('bots.*')->addSelect(Bot::trafficBalanceColumn())->get() as $bot) {
            $pools[$bot->id] = $bot->trafficBalance() ?? 0;
        }

        return $pools;
    }

    /**
     * `$pools` (pools()) once every byte their shops' metered services used is drawn. The bytes unbilled are never fewer
     * than those not drawn yet (post()): only where they come to what is left are the charges added up to know which.
     *
     * @param array<int, int> $pools
     * @return array<int, int>
     */
    public static function poolsLeft(array $pools): array
    {
        $some = array_keys(array_filter($pools, static fn(int $left): bool => $left > 0));
        $used = $some === [] ? [] : self::services()->whereIn('bot_id', $some)->toBase()->groupBy('bot_id')->selectRaw('bot_id, SUM(meter_unbilled_bytes) AS bytes')->pluck('bytes', 'bot_id')->all();
        $near = array_keys(array_filter($used, static fn(mixed $bytes, int $bot): bool => (int) $bytes >= $pools[$bot], ARRAY_FILTER_USE_BOTH));
        if ($near === []) {
            return $pools;
        }
        foreach (self::services()->whereIn('bot_id', $near)->where('meter_unbilled_bytes', '>', 0)->get(['id', 'bot_id', 'meter_billed_bytes', 'meter_unbilled_bytes'])->chunk(self::BATCH) as $services) {
            $drawn = self::drawn($services->modelKeys());
            foreach ($services as $service) {
                $pools[(int) $service->bot_id] -= max(0, $service->meteredBytes() - ($drawn[$service->id] ?? 0));
            }
        }

        return $pools;
    }

    /**
     * What the agents' traffic gave each of the services so far, by their id: on their charges, which stay as long as they do.
     *
     * @param array<int> $ids
     * @return array<int, int>
     */
    private static function drawn(array $ids): array
    {
        return array_map('intval', UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereIn('subscription_id', $ids)->toBase()->groupBy('subscription_id')->selectRaw('subscription_id, SUM(pool_bytes) AS bytes')->pluck('bytes', 'subscription_id')->all());
    }

    /**
     * Why a metered service is to be switched off — null to run —, from why it is off now (`$reason`; null while it runs),
     * its customer's wallet (`$left`: walletsLeft()) and its shop's agent's traffic (`$pool`: poolsLeft(); null in the main
     * shop):
     * - running, it goes off once the wallet is at or below `$stop`, or the agent's traffic is used up;
     * - off for the wallet, it stays so until the wallet is `$stop` and `$least` or more (a little credit never switches it
     *   on for a minute) — above `$stop` whatever `$least` is, so no balance switches it both on and off —, then it is off
     *   for the pool while that is used up;
     * - off for the pool, it comes on once the pool has traffic and the wallet is above `$stop`, no margin: the wallet
     *   never stopped paying.
     *
     * @param numeric-string $left
     * @param numeric-string $stop
     * @param numeric-string $least
     */
    public static function offFor(?string $reason, string $left, ?int $pool, string $stop, string $least): ?string
    {
        if ($reason === self::WALLET && Money::compare($left, Money::add($stop, $least)) < 0) {
            return self::WALLET;
        }

        return Money::compare($left, $stop) <= 0 ? self::WALLET : ($pool !== null && $pool <= 0 ? self::POOL : null);
    }

    /** Why the metered service is switched off now: null while it runs; with no reason kept, the wallet's. */
    public static function reasonOf(Subscription $subscription): ?string
    {
        return $subscription->meter_off_at === null ? null : ($subscription->meter_off_reason === self::POOL ? self::POOL : self::WALLET);
    }

    /**
     * Where a metered service stands, as every screen says it: switched off by support, frozen with its server, on, off
     * while its customer's wallet does not pay for it, else off though the wallet would pay (Paused: the agent's traffic
     * — poolOut() tells —, or a top-up the next run follows).
     *
     * @param numeric-string $left What is left of its customer's wallet (walletsLeft())
     * @param numeric-string $stop MeteringSettings::stopBalance()
     * @param numeric-string $least MeteringSettings::leastCharge()
     */
    public static function stateOf(Subscription $subscription, string $left, string $stop, string $least): MeterState
    {
        return match (true) {
            $subscription->status === SubscriptionStatus::Disabled => MeterState::Disabled,
            $subscription->isFrozen() => MeterState::Frozen,
            $subscription->meter_off_at === null => MeterState::Running,
            self::offFor(self::reasonOf($subscription), $left, null, $stop, $least) === self::WALLET => MeterState::OffForBalance,
            default => MeterState::Paused,
        };
    }

    /**
     * stateOf() by what its customer's wallet can pay (`$spendable`: User::spendable()). What their services owe is read
     * only where it may tell otherwise — the wallet switched this one off, and by itself would switch it on again —, so a
     * list costs no query a row.
     *
     * @param numeric-string $spendable
     * @param numeric-string $stop
     * @param numeric-string $least
     */
    public static function standsAt(Subscription $subscription, string $spendable, string $stop, string $least): MeterState
    {
        $state = self::stateOf($subscription, $spendable, $stop, $least);

        return $state === MeterState::Paused && $subscription->meter_off_reason === self::WALLET
            ? self::stateOf($subscription, self::customerLeft($subscription) ?? $spendable, $stop, $least)
            : $state;
    }

    /**
     * Whether the agent's traffic of the shop of bot `$bot` is used up, which keeps its metered services off whatever their
     * wallets; never in the main shop. What tells a paused service's why apart (MeterState::asSupport()).
     */
    public static function poolOut(int $bot): bool
    {
        $pool = self::pools([$bot])[$bot] ?? null;

        return $pool !== null && $pool <= 0;
    }

    /**
     * The price per GB a metered service is charged at, in Toman: its plan's as last worked out (Plan::gbPrice(): while a
     * currency's rate is stale, the last one stands), else the last it was charged at; null for none.
     *
     * @return numeric-string|null
     */
    public static function priceOf(Subscription $subscription): ?string
    {
        $kept = $subscription->meter_gb_price;

        return $subscription->plan?->gbPrice() ?? ($kept !== null && Money::isPositive($kept) ? Money::normalize($kept) : null);
    }

    /**
     * Since when its customer's wallet keeps the metered service switched off, as the wallet stands now — what the days of
     * «حذف سرویس خاموش‌شده» count from —; null while it is not off for the wallet: a pause never counts. `$left`: the
     * wallet as a list worked it out (walletsLeft()), else worked out here where it may tell otherwise (standsAt()).
     *
     * @param numeric-string $stop
     * @param numeric-string $least
     * @param numeric-string|null $left
     */
    public static function offForBalanceSince(Subscription $subscription, User $customer, string $stop, string $least, ?string $left = null): ?Carbon
    {
        if (self::reasonOf($subscription) !== self::WALLET) {
            return null;
        }
        $state = $left !== null ? self::stateOf($subscription, $left, $stop, $least) : self::standsAt($subscription, Money::normalize($customer->spendable()), $stop, $least);

        return $state === MeterState::OffForBalance ? $subscription->meter_off_at?->copy() : null;
    }

    /**
     * The least top-up, in whole Toman, that switches the metered service on again: what brings its customer's wallet, less
     * all that their services owe, to the stop line and the least charge (offFor()) — one frozen with its server, once
     * that runs again. '0' while it is not off for the wallet: no top-up of theirs helps. `$left`: their wallet as a list
     * worked it out (walletsLeft()).
     *
     * @param numeric-string|null $left
     * @return numeric-string
     */
    public function resumeNeed(Subscription $subscription, ?string $left = null): string
    {
        if (!$subscription->isMetered() || $subscription->meter_off_at === null || !$subscription->isInForce()) {
            return '0';
        }

        return CurrentBot::run((int) $subscription->bot_id, function () use ($subscription, $left): string {
            $left ??= self::customerLeft($subscription);
            [$stop, $least] = [$this->settings->stopBalance(), $this->settings->leastCharge()];
            if ($left === null || self::offFor(self::reasonOf($subscription), $left, null, $stop, $least) !== self::WALLET) {
                return '0';
            }
            $gap = Money::subtract(Money::add($stop, $least), $left);

            // The gap in whole Toman, a part of one counted as one.
            return Money::isPositive($gap) ? bcdiv(bcadd($gap, '0.99', Money::SCALE), '1', 0) : '0';
        });
    }

    /**
     * walletLeft() of the service's customer, read now; null once they are gone.
     *
     * @return numeric-string|null
     */
    public static function customerLeft(Subscription $subscription): ?string
    {
        $customer = User::query()->withoutGlobalScope(CurrentBot::SCOPE)->find($subscription->user_id);

        return $customer === null ? null : self::walletLeft($customer);
    }

    /** Why a metered service bought now by `$user` starts switched off (offFor()): their wallet, or their shop's agent's traffic; null when it starts on. */
    public function startsOff(User $user): ?string
    {
        return CurrentBot::run((int) $user->bot_id, fn(): ?string => self::offFor(null, self::walletLeft($user), self::poolLeft(CurrentBot::id()), $this->settings->stopBalance(), $this->settings->leastCharge()));
    }

    /**
     * Charge the metered service, in its own shop, what it owes for the bytes unbilled: when it is due(), or `$forced` (it
     * is deleted or switched off; or everything its customer, or its shop, used comes to what is left). The wallet line is
     * never refused (UserActions::DEBT_MAX: the next top-up pays a debt). In an agent's shop the agent's traffic gives, on
     * the same charge, every byte metered and not given yet; one of no money draws it alone, once it is enough (draws()).
     * The row given takes the meter as it now is. Null when nothing was charged.
     *
     * One transaction of database work alone, tried again on a deadlock, that locks the service's row, then its
     * customer's, then the agent's bot. A charge in money not `$forced` may then bring the low-balance reminder — not with
     * `$warns` false: Tasks\MeterUsageTask asks for it once it knows which services its charges switched off.
     */
    public function settle(Subscription $subscription, bool $forced = false, bool $warns = true): ?UsageCharge
    {
        if (!$subscription->isMetered() || (!$forced && $subscription->meter_unbilled_bytes <= 0)) {
            return null;
        }

        return CurrentBot::run((int) $subscription->bot_id, function () use ($subscription, $forced, $warns): ?UsageCharge {
            $charge = $this->db->transaction(fn(): ?UsageCharge => $this->post($subscription, $forced), Ledger::ATTEMPTS);
            if ($charge !== null && $warns && !$forced && Money::isPositive($charge->amount)) {
                $this->warnings->check($subscription);
            }

            return $charge;
        });
    }

    /**
     * Decide whether the metered service is on, by its customer's wallet and its shop's agent's traffic (offFor()):
     * `meter_off_at` with `meter_off_reason` set under its row's lock, database work alone — no panel is waited for; its
     * client follows (follow()). TURNED_OFF, TURNED_ON or REASON_CHANGED (off still, its clock started again); null when
     * nothing changed but, quietly, a reason never kept or a time of a clock that was ahead.
     */
    public function decide(Subscription $subscription): ?string
    {
        return !$subscription->isMetered() ? null : CurrentBot::run((int) $subscription->bot_id, fn(): ?string => $this->db->transaction(fn(): ?string => $this->decided($subscription), Ledger::ATTEMPTS));
    }

    /**
     * The service's client brought on its panel to what was decided (ProvisioningService::followMeter()), where the panel's
     * last word differs; what it used up to a switch-off is charged. `$turned`: what decide() just decided, null when that
     * was earlier, or nothing.
     *
     * Its customer is told as its panel takes the switch — off and why, or on again —, and of a new reason while it stays
     * off; never of one support switched off, or frozen with its server (Subscriptions\Services\ServerFreezes tells of
     * that), nor of a panel's own switch put right, which no decision here made. True when the charge at the switch moved
     * its customer's wallet, or its agent's traffic (their other services may follow).
     *
     * @throws ProviderException when its panel fails the switch: to be tried again, the decision stands
     */
    public function follow(Subscription $subscription, ?string $turned = null): bool
    {
        return CurrentBot::run((int) $subscription->bot_id, function () use ($subscription, $turned): bool {
            $switched = $this->provisioning->followMeter($subscription);
            // Off now on its panel: by this switch, or already so (by hand there) as the shop decided it.
            $off = $switched === true || ($turned === self::TURNED_OFF && $subscription->meter_panel_off);
            $charged = $off && $this->lastCharge($subscription);
            if ($subscription->status === SubscriptionStatus::Active) {
                // On again and on already on its panel, which may never have taken the switch-off: news only to one told of it.
                $on = $turned === self::TURNED_ON && $switched === null && !$subscription->meter_panel_off;
                $this->tell($subscription, match (true) {
                    $off, $turned === self::REASON_CHANGED && $subscription->meter_panel_off => true,
                    $switched === false, $on => false,
                    default => null,
                }, decided: $turned !== null && !$on);
            }

            return $charged;
        });
    }

    /**
     * A read found the service's client as its balance had it to be: its panel took the switch though the answer never
     * came, or it was switched there by hand after its panel failed the switch. What follow() does once a panel takes a
     * switch: off, what it used is charged; its customer is told, unless they were.
     */
    public function found(Subscription $subscription): void
    {
        CurrentBot::run((int) $subscription->bot_id, function () use ($subscription): void {
            $off = $subscription->meter_off_at !== null;
            if ($off) {
                $this->lastCharge($subscription);
            }
            $this->tell($subscription, $off, decided: false);
        });
    }

    /** What the service used up to its switch-off charged at once; false when nothing was — one that breaks is logged. */
    private function lastCharge(Subscription $subscription): bool
    {
        try {
            return $this->settle($subscription, forced: true) !== null;
        } catch (\Throwable $e) {
            $this->logger->error('Metered subscription {id} ({name}) was switched off, but what it used could not be charged: {message}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'message' => $e->getMessage(), 'exception' => $e]);

            return false;
        }
    }

    /**
     * Its customer told it is off (`$off` true: why, as it is now) or on again (false); nothing for null. `$decided`:
     * decided just now, so it is news whatever they were told last.
     */
    private function tell(Subscription $subscription, ?bool $off, bool $decided): void
    {
        if ($off === null) {
            return;
        }
        // Their wallet as it stands now, not as a list read it.
        $subscription->load('user');
        $off ? $this->warnings->switchedOff($subscription, $decided) : $this->warnings->switchedOn($subscription, $decided);
    }

    /** settle()'s work in its transaction: the row and its customer locked and read afresh, then the charge posted when it is due. */
    private function post(Subscription $subscription, bool $forced): ?UsageCharge
    {
        $row = Subscription::acrossShops()->whereKey($subscription->id)->lockForUpdate()->first();
        if ($row === null || !$row->isMetered()) {
            return null;
        }
        self::takes($subscription, $row, ['meter_counter_bytes', 'meter_unbilled_bytes', 'meter_billed_bytes', 'meter_spent', 'meter_charged_at', 'meter_gb_price']);
        $unbilled = $row->meter_unbilled_bytes;
        if ($unbilled <= 0) {
            return null;
        }
        $user = User::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($row->user_id)->lockForUpdate()->first();
        if ($user === null) {
            return null;
        }
        $price = self::priceOf($row->load('plan'));
        $owed = self::owes($row);
        if ($price === null) {
            $this->logger->warning('Metered subscription {id} ({name}) has no price per GB to be charged at', ['id' => $row->id, 'name' => $row->remote_name]);
        }
        $due = Money::isPositive($owed) && ($forced || self::due($owed, $row->meter_charged_at ?? $row->created_at, Money::normalize($user->spendable()), $this->settings->stopBalance(), $this->settings->leastCharge()));
        $bytes = $due && $price !== null ? self::paidBytes($owed, $price, $unbilled) : 0;
        $paid = $bytes > 0;
        $shop = CurrentBot::get();
        $drawn = $shop->isMain() ? 0 : $this->poolDue($row, $shop, $forced || $paid);
        if (!$paid && $drawn === 0) {
            return null;
        }

        // The agent's traffic first: it locks their bot's row for itself, which a wallet line's foreign key only shares — the
        // other way round, two charges in one shop would each wait for the other's share.
        if ($drawn > 0) {
            $this->pool->meter($shop, $drawn, $row->remote_name);
        }
        $line = $paid ? $this->wallet->debit($user, $owed, sprintf(self::LINE, $row->remote_name, Messages::bytes($bytes)), UserActions::DEBT_MAX) : null;
        $charge = (new UsageCharge())->forceFill([
            'bot_id' => $row->bot_id,
            'user_id' => $row->user_id,
            'subscription_id' => $row->id,
            'server_id' => $row->server_id,
            'bytes' => $bytes,
            'amount' => $paid ? $owed : '0',
            'gb_price' => $price ?? '0',
            'wallet_transaction_id' => $line?->id,
            'pool_bytes' => $drawn,
        ]);
        $charge->save();
        if (!$paid) {
            return $charge;
        }

        $values = [
            'meter_unbilled_bytes' => $unbilled - $bytes,
            'meter_billed_bytes' => $row->meter_billed_bytes + $bytes,
            'meter_spent' => Money::add($row->meter_spent, $owed),
            'meter_charged_at' => Carbon::now(),
            'meter_gb_price' => $price,
        ];
        // Plain values over the meter as read under the lock — never arithmetic in SQL.
        $written = $row->newModelQuery()->whereKey($row->id)
            ->where('meter_unbilled_bytes', $unbilled)
            ->where('meter_billed_bytes', $row->meter_billed_bytes)
            ->update($values);
        if ($written !== 1) {
            throw new \RuntimeException("Subscription #{$row->id}'s meter moved under its lock.");
        }
        $subscription->forceFill($values)->syncOriginalAttributes(array_keys($values));

        return $charge;
    }

    /**
     * In an agent's shop: the bytes of the service, read under its lock, the agent's traffic is to give now — all it has
     * not given yet, once they are enough (draws()) or `$always` —; 0 for none. Every charge in money gives all the bytes
     * metered by then, so what is not given yet is never more than the bytes unbilled: too few of those, and the charges
     * are not added up.
     */
    private function poolDue(Subscription $row, Bot $shop, bool $always): int
    {
        $left = $always ? 0 : (self::pools([$shop->id])[$shop->id] ?? 0);
        if (!$always && !self::draws($row->meter_unbilled_bytes, $left)) {
            return 0;
        }
        $due = $row->meteredBytes() - (self::drawn([$row->id])[$row->id] ?? 0);

        return self::draws($due, $left) ? $due : 0;
    }

    /**
     * decide()'s work in its transaction, the row and its customer locked and read afresh. The row given takes its switches
     * as read, and as decided.
     */
    private function decided(Subscription $subscription): ?string
    {
        $row = Subscription::acrossShops()->whereKey($subscription->id)->lockForUpdate()->first();
        if ($row === null || !$row->isMetered() || $row->status === SubscriptionStatus::Deleted) {
            return null;
        }
        self::takes($subscription, $row, ['status', 'meter_off_at', 'meter_off_reason', 'meter_panel_off', 'meter_unbilled_bytes']);
        $user = User::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($row->user_id)->lockForUpdate()->first();
        if ($user === null) {
            return null;
        }
        $now = self::reasonOf($row);
        $wanted = self::offFor($now, self::walletLeft($user), self::poolLeft((int) $row->bot_id), $this->settings->stopBalance(), $this->settings->leastCharge());
        $restarts = $wanted !== $now || self::ahead($row->meter_off_at);
        if (!$restarts && $row->meter_off_reason === $wanted) {
            return null;
        }
        $values = ['meter_off_reason' => $wanted] + ($restarts ? ['meter_off_at' => $wanted === null ? null : Carbon::now()] : []);
        $query = $row->newModelQuery()->whereKey($row->id);
        foreach (['meter_off_at' => $row->getRawOriginal('meter_off_at'), 'meter_off_reason' => $row->meter_off_reason] as $column => $was) {
            $was === null ? $query->whereNull($column) : $query->where($column, $was);
        }
        if ($query->update($values) !== 1) {
            return null;
        }
        $subscription->forceFill($values)->syncOriginalAttributes(array_keys($values));

        return match (true) {
            $wanted === $now => null,
            $now === null => self::TURNED_OFF,
            $wanted === null => self::TURNED_ON,
            default => self::REASON_CHANGED,
        };
    }

    /** poolsLeft() of the shop of bot `$bot`; null in the main shop, which has no agent's traffic. */
    private static function poolLeft(int $bot): ?int
    {
        return self::poolsLeft(self::pools([$bot]))[$bot] ?? null;
    }

    /**
     * The row given takes `$columns` as `$row` — the same row, read under its lock — has them, kept as the database has
     * them (the next guarded write of it goes over them).
     *
     * @param list<string> $columns
     */
    private static function takes(Subscription $subscription, Subscription $row, array $columns): void
    {
        $values = [];
        foreach ($columns as $column) {
            $values[$column] = $row->getAttributes()[$column] ?? null;
        }
        $subscription->setRawAttributes(array_replace($subscription->getAttributes(), $values));
        $subscription->syncOriginalAttributes($columns);
    }
}
