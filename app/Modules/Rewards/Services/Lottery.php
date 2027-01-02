<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Core\Database\Ledger;
use App\Core\Scheduling\Intervals;
use App\Core\Scheduling\Scheduler;
use App\Modules\Discounts\Services\DiscountSettings;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\PrizeState;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Exceptions\RewardUnavailableException;
use App\Modules\Rewards\Models\LotteryDraw;
use App\Modules\Rewards\Models\LotteryWinner;
use App\Modules\Rewards\Support\WeightedDraw;
use App\Modules\Rewards\Tasks\NightlyDrawTask;
use App\Modules\Subscriptions\DTO\GiftFor;
use App\Modules\Subscriptions\Exceptions\GiftUnsureException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use App\Support\LocalTime;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * The nightly draw («قرعه‌کشی شبانه») of the current shop, once per day of the shop's clock (due()). The day's row is
 * inserted first (unique per shop and day), so two runs never draw twice; one draw's window ends where the next one's
 * begins (window()), so a late run or a moved hour enters no order twice and skips none. Winners are drawn by weight
 * among those entries() lets in, each customer once; one who cannot be given the prize is passed over, and a plan no
 * server can deliver ends the draw. One nobody can say was given it (PrizeState::Unsure) stays a winner, for HeldPrizes to
 * settle.
 */
final class Lottery
{
    /** The wallet line a prize's Toman is, and the word a prize is given with. */
    public const REASON = 'جایزه قرعه‌کشی شبانه';

    /**
     * A draw's window ends this long before it is made: a payment settling at that moment — its time written a moment
     * before its commit — enters the next draw, never neither.
     */
    private const SETTLING_SECONDS = 60;

    /** The furthest back a window reaches: the draw before it — or, the shop's first, or after draws stopped a while, this. */
    private const WINDOW_MAX_HOURS = 48;

    /** A shop's first draw: the day before it. */
    private const FIRST_WINDOW_HOURS = 24;

    /** How often NightlyDrawTask looks by default, in minutes (bootstrap/schedule.php): the owner may set another. */
    public const CHECK_MINUTES = 10;

    public function __construct(
        private readonly LotterySettings $settings,
        private readonly DiscountSettings $discounts,
        private readonly Rewards $rewards,
        private readonly HeldPrizes $held,
        private readonly CustomerNotifier $notifier,
        private readonly ShopReports $reports,
        private readonly Intervals $intervals,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The current shop's draw of the day due (due()), when nobody drew it yet — nor a later day: a time moved late in the
     * day just after midnight makes the day before's due again after today's was drawn, and draws never go back. Null
     * otherwise.
     */
    public function drawIfDue(): ?LotteryDraw
    {
        if (!$this->settings->enabled()) {
            return null;
        }

        $due = $this->due();
        if ($due === null || LotteryDraw::query()->where('day', '>=', $due['day'])->exists()) {
            return null;
        }

        return $this->draw($due['day']);
    }

    /**
     * The day whose draw is due now and the moment it came due (Scheduler::dailyDue()): the latest time the shop's clock
     * read «ساعت قرعه‌کشی» — today's for the rest of the day; before it, the day before's (a draw at 23:55 made by the
     * first run after midnight) while no older than NightlyDrawTask's interval or an hour, and a few minutes' slack —;
     * null otherwise. Drawn or not.
     *
     * @return array{day: string, at: int}|null
     */
    public function due(): ?array
    {
        $interval = $this->intervals->minutes(Scheduler::key(NightlyDrawTask::class), self::CHECK_MINUTES);

        return Scheduler::dailyDue(now()->getTimestamp(), $this->settings->minute(), $interval, LocalTime::zone());
    }

    /**
     * The entries of a draw whose window is `$since` (inclusive) to `$until` (exclusive), UTC, by customer: their orders
     * paid in it (months of usage one entry at most), or one per buyer — `$only` that customer's alone. Bot admins and
     * banned customers never enter, nor agents where the settings leave them out or they go without the customers' perks.
     *
     * @return array<int, int>
     */
    public function entries(Carbon $since, Carbon $until, ?User $only = null): array
    {
        $paid = Payment::query()->select('order_id')->whereNotNull('paid_at')->where('paid_at', '>=', $since)->where('paid_at', '<', $until);
        $withheld = $this->discounts->agentsWithoutPerks();
        $users = User::query()->select('id')
            ->where('role', '!=', UserRole::Admin->value)
            ->where('status', '!=', UserStatus::Banned->value)
            ->when($this->settings->excludesAgents() || $withheld, static fn(Builder $query) => $query->whereNull('agency_level_id'))
            // Perks::withheld() for many at once: nobody in a «همکار» group either.
            ->when($withheld, static fn(Builder $query) => $query->whereDoesntHave('groups', static fn(Builder $group) => $group->where('agent_pricing', true)));

        $spending = Order::spending()
            ->when($only !== null, static fn(Builder $query) => $query->where('user_id', $only?->id))
            ->toBase();
        // Months of usage are one entry at most: each delete of a customer's last metered service closes one, so deleting
        // and buying again would buy entries.
        $type = $spending->getGrammar()->wrap('type');
        $orders = $spending
            ->selectRaw("user_id, SUM(CASE WHEN {$type} = ? THEN 0 ELSE 1 END) + MAX(CASE WHEN {$type} = ? THEN 1 ELSE 0 END) AS entries", [OrderType::Usage->value, OrderType::Usage->value])
            ->whereIn('id', $paid)
            // A few MB of usage buy no entry (Order::USAGE_BUYS_FROM).
            ->where(static fn(QueryBuilder $kind) => $kind->where('type', '!=', OrderType::Usage->value)->orWhere('traffic_bytes', '>=', Order::USAGE_BUYS_FROM))
            // What it kept (Order::keptAmount()): one a prorated refund gave all back is no entry.
            ->whereRaw(Order::keptAmount($spending->getGrammar()) . ' > 0')
            ->whereIn('user_id', $users)
            ->groupBy('user_id')
            ->orderBy('user_id')
            ->pluck('entries', 'user_id');

        $entries = [];
        foreach ($orders as $user => $count) {
            $entries[(int) $user] = $this->settings->perBuyer() ? 1 : (int) $count;
        }

        return $entries;
    }

    /**
     * Where the window of a draw made at `$at` begins, UTC: where `$before`, the draw before it, ended — but never further
     * back than WINDOW_MAX_HOURS (all of them when `$before` has no time: written outside AmoBot); a shop's first draw
     * (`$before` null), FIRST_WINDOW_HOURS. A draw to come is judged by the moment it is due (LotteryBoard).
     */
    public static function opens(Carbon $at, ?LotteryDraw $before): Carbon
    {
        $until = self::closes($at);
        if ($before === null) {
            return $until->copy()->subHours(self::FIRST_WINDOW_HOURS);
        }
        $furthest = $until->copy()->subHours(self::WINDOW_MAX_HOURS);

        return $before->created_at?->copy()->subSeconds(self::SETTLING_SECONDS)->utc()->max($furthest) ?? $furthest;
    }

    /**
     * The window of `$draw`, just made: from where the draw before it ended (opens()) to SETTLING_SECONDS before this one.
     *
     * @return array{Carbon, Carbon} From (inclusive), until (exclusive), UTC
     */
    private static function window(LotteryDraw $draw): array
    {
        $at = $draw->created_at ?? now();
        $before = LotteryDraw::query()->where('id', '<', $draw->id)->latest('id')->first();

        return [self::opens($at, $before), self::closes($at)];
    }

    /** Where the window of a draw made at `$at` ends (exclusive): SETTLING_SECONDS before it, UTC. */
    private static function closes(Carbon $at): Carbon
    {
        return $at->copy()->startOfSecond()->subSeconds(self::SETTLING_SECONDS)->utc();
    }

    /** The draw of `$day`, made now; null when another run drew it first. */
    private function draw(string $day): ?LotteryDraw
    {
        $prize = $this->settings->prize();
        try {
            $draw = LotteryDraw::query()->create([
                'day' => $day,
                'entries' => 0,
                'prize_kind' => $prize->kind ?? RewardKind::Plan,
                'prize_amount' => $prize?->amount,
                'prize_plan_id' => $prize?->plan?->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        $entries = $this->entries(...self::window($draw));
        $draw->forceFill(['entries' => array_sum($entries)])->save();
        if ($entries === []) {
            $this->logger->info('The nightly draw of {day} had no entries', ['day' => $day]);

            return $draw;
        }
        if ($prize === null) {
            $this->logger->warning('The nightly draw of {day} gave nothing: its prize plan is not there any more', ['day' => $day]);
            $this->reports->lotteryDrawn($draw, []);

            return $draw;
        }

        $winners = $this->winners($draw, $prize, $entries);
        $this->reports->lotteryDrawn($draw, $winners);
        $this->logger->info('The nightly draw of {day}: {entries} entries, {winners} winners', ['day' => $day, 'entries' => $draw->entries, 'winners' => count($winners)]);

        return $draw;
    }

    /**
     * Draws winners by weight, each customer once, until enough were given the prize or nobody is left.
     *
     * @param array<int, int> $entries
     * @return list<LotteryWinner>
     */
    private function winners(LotteryDraw $draw, Reward $prize, array $entries): array
    {
        if ($prize->kind->onService()) {
            // Days and traffic go on a service: those with none (one frozen with its server is one) that may take them
            // (Rewards::serviceFor()) are left out at once, as each would be passed over once drawn — the others' chances
            // are the same.
            $running = Subscription::inForce(Subscription::query())->where('is_test', false)->where('metered', false)->whereIn('user_id', array_keys($entries))->distinct()->pluck('user_id')->all();
            $entries = array_intersect_key($entries, array_flip($running));
        }
        $customers = User::query()->whereIn('id', array_keys($entries))->get()->keyBy('id');
        $winners = [];
        while (count($winners) < $this->settings->winners() && $entries !== []) {
            $id = WeightedDraw::draw($entries);
            unset($entries[$id]);
            $customer = $customers->get($id);
            if ($customer === null) {
                continue;
            }

            $words = self::kept($prize);
            // Kept, and owed the prize, before it is given, unsure until it is: a process that dies at any moment after
            // leaves the winner standing, and the prize to HeldPrizes.
            [$winner, $for, $service] = $this->db->transaction(function () use ($draw, $customer, $prize, $words): array {
                $winner = LotteryWinner::query()->create([
                    'lottery_draw_id' => $draw->id,
                    'user_id' => $customer->id,
                    'outcome' => PrizeState::Unsure->value,
                ]);
                $for = new GiftFor(GiftFor::WINNER, $winner->id, static function (?Subscription $service, ?Order $order) use ($winner, $words): void {
                    $winner->settle($words, $service?->id, $order?->id);
                });

                return [$winner, $for, $this->rewards->owe($customer, $prize, $for)];
            }, Ledger::ATTEMPTS);
            $winner->setRelation('user', $customer);

            try {
                // A plan's service is sent once the winner is kept (below): a message that fails draws nobody else.
                $given = $this->rewards->give($customer, $prize, self::REASON, $service, tell: false, for: $for);
            } catch (GiftUnsureException $e) {
                // The panel may have it: a winner still, held until HeldPrizes finds it there or not, nobody drawn instead.
                $this->held->hold($winner, $customer, $words, $e->subscription);
                $this->logger->warning('Whether a winner of the nightly draw of {day} was given the prize is not known: {reason}', ['day' => $draw->day, 'user' => $id, 'reason' => $e->getMessage(), 'exception' => $e]);
                $winners[] = $winner;
                $this->told($draw, $customer, fn() => $this->notifier->lotteryUnsure($customer, $prize));

                continue;
            } catch (\Throwable $e) {
                // Not given for certain: the draw goes on with the next one drawn.
                if (!$this->held->notGiven($customer, $for, $service, static fn(): bool => LotteryWinner::query()->whereKey($winner->id)->delete() === 1)) {
                    // Settled by HeldPrizes, which took this process for dead: a winner still, as it was settled.
                    $winners[] = $winner->refresh();

                    continue;
                }
                if ($e instanceof RewardUnavailableException) {
                    if ($prize->kind === RewardKind::Plan) {
                        // No server delivers the plan today: nobody drawn next can be given it either.
                        $this->logger->warning('The nightly draw of {day} stopped: {reason}', ['day' => $draw->day, 'reason' => $e->getMessage()]);

                        break;
                    }

                    continue;
                }
                $this->logger->log(Rewards::failureLevel($e), 'A winner of the nightly draw of {day} was passed over: {reason}', ['day' => $draw->day, 'user' => $id, 'reason' => $e->getMessage(), 'exception' => $e]);

                continue;
            }

            $winners[] = $winner;
            $this->rewards->sendQuietly($given, "the nightly draw of {$draw->day}");
            $this->told($draw, $customer, fn() => $this->notifier->lotteryWon($customer, $prize));
        }

        return $winners;
    }

    /**
     * The prize as a winner's row keeps it: in full Toman, as the panels and the board show it; the winner's notice words it
     * in their style.
     */
    public static function kept(Reward $prize): string
    {
        return mb_substr($prize->words(), 0, 191);
    }

    /**
     * Tell a winner; one who cannot be told is kept all the same, and the draw goes on.
     *
     * @param \Closure(): void $tell
     */
    private function told(LotteryDraw $draw, User $customer, \Closure $tell): void
    {
        try {
            $tell();
        } catch (\Throwable $e) {
            $this->logger->error('A winner of the nightly draw of {day} was not told: {message}', ['day' => $draw->day, 'user' => $customer->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }
}
