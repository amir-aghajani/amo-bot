<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Core\Database\Ledger;
use App\Core\Exceptions\DomainRuleException;
use App\Modules\Discounts\Services\Perks;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Rewards\DTO\Given;
use App\Modules\Rewards\DTO\Spun;
use App\Modules\Rewards\DTO\WheelState;
use App\Modules\Rewards\Enums\PrizeState;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Enums\WheelRefusal;
use App\Modules\Rewards\Exceptions\WheelRefusedException;
use App\Modules\Rewards\Models\WheelPrize;
use App\Modules\Rewards\Models\WheelSpin;
use App\Modules\Rewards\Support\WeightedDraw;
use App\Modules\Subscriptions\DTO\GiftFor;
use App\Modules\Subscriptions\Exceptions\GiftUnsureException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Contracts\UnpaidUsage;
use App\Modules\Users\Exceptions\InsufficientBalanceException;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * The lucky wheel («گردونه شانس»). A spin is checked, paid and drawn in one transaction under the customer's row lock, so
 * two taps never spin twice: the cooldown since their last given spin, the slices that can reach them now
 * (Eligibility), the cost from the wallet (an agent's credit does not count) — what their «پرداخت به ازای مصرف»
 * services used charged before it (UnpaidUsage). The prize is given after the commit; if that fails, the cost is
 * refunded and the spin keeps why, counting for no cooldown. A prize nobody can say was given (PrizeState::Unsure: its
 * panel did not answer, or the process died) is neither: the spin counts, its cost stays, and HeldPrizes settles it —
 * the prize is written down as owed with the spin itself (Rewards::owe()), so no moment leaves one nobody looks at.
 */
final class LuckyWheel
{
    /** The wallet line a prize's Toman is. */
    public const REASON = 'جایزه گردونه شانس';

    public const LINE_COST = 'چرخش گردونه شانس';

    public const LINE_REFUND = 'برگشت هزینه گردونه شانس';

    /** Why a prize was not given when what failed says nothing a customer may read. */
    private const NOT_GIVEN = 'خطایی پیش آمد.';

    /** What the customer is told of a prize whose panel did not say it took it (HeldPrizes looks for it later). */
    public const UNSURE = 'سرور هنوز جواب نداده است و معلوم نیست جایزه به سرویس شما اضافه شده باشد. نتیجه را بعد از بررسی به شما خبر می‌دهیم؛ اگر تا فردا خبری نشد، به پشتیبانی پیام بدهید.';

    /** The `outcome` column's room. */
    private const OUTCOME_MAX = 191;

    public function __construct(
        private readonly WheelSettings $settings,
        private readonly Perks $perks,
        private readonly Rewards $rewards,
        private readonly Eligibility $eligibility,
        private readonly WalletService $wallet,
        private readonly UnpaidUsage $usage,
        private readonly HeldPrizes $held,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The wheel as the customer finds it: its slices, cost, cooldown and their next spin.
     *
     * @throws WheelRefusedException switched off, or for buyers only and they have bought nothing
     */
    public function state(User $customer): WheelState
    {
        $this->admit($customer);

        return new WheelState($this->prizes(), $this->settings->cost(), $this->settings->cooldownHours(), $this->nextSpinAt($customer));
    }

    /**
     * Spins for the customer: where the wheel landed and what came of it.
     *
     * @param bool $tell Send a plan's service once delivered (the bot)
     * @param int|null $shown The cost the customer was shown, whole Toman; null: their screen says none
     * @throws WheelRefusedException nothing spent: switched off, buyers only, the cost no longer `$shown`, too soon, no slice
     *                               can reach them, a short wallet
     */
    public function spin(User $customer, bool $tell = true, ?int $shown = null): Spun
    {
        $this->admit($customer);
        $prizes = $this->prizes();
        $cost = $this->settings->cost();
        if ($shown !== null && $shown !== $cost) {
            throw WheelRefusedException::because(WheelRefusal::Repriced);
        }
        if ($cost > 0) {
            $this->usage->charge($customer);
        }

        [$spin, $landed, $reward, $for, $service] = $this->db->transaction(function () use ($customer, $prizes, $cost): array {
            User::query()->whereKey($customer->id)->lockForUpdate()->value('id');
            $next = $this->nextSpinAt($customer);
            if ($next !== null) {
                throw WheelRefusedException::tooSoon($next);
            }

            $rewards = [];
            foreach ($prizes as $index => $prize) {
                $reward = $prize->reward();
                if ($reward !== null) {
                    $rewards[$index] = $reward;
                }
            }
            $givable = $this->eligibility->givable($customer, $rewards);
            if ($givable === []) {
                throw WheelRefusedException::because(WheelRefusal::Empty);
            }

            if ($cost > 0) {
                try {
                    $this->wallet->debit($customer, $cost, self::LINE_COST);
                } catch (InsufficientBalanceException $e) {
                    throw WheelRefusedException::short($e->balance);
                }
            }

            $index = WeightedDraw::draw(array_map(static fn(WheelPrize $slice): int => max(1, $slice->weight), array_intersect_key($prizes, $givable)));
            $prize = $prizes[$index];
            $spin = WheelSpin::query()->create([
                'user_id' => $customer->id,
                'wheel_prize_id' => $prize->id,
                'kind' => $prize->kind,
                'label' => $prize->label,
                'amount' => $prize->amount,
                // Until its prize is known to be given: a process that dies in between leaves it so.
                'outcome' => $prize->kind === RewardKind::Nothing ? null : PrizeState::Unsure->value,
            ]);

            $reward = $givable[$index];
            $for = new GiftFor(GiftFor::SPIN, $spin->id, static function (?Subscription $service, ?Order $order) use ($spin): void {
                $spin->settle(null, $service?->id, $order?->id);
            }, array_filter(['cost' => $cost, 'plan' => $reward->plan->id ?? 0]));

            // Owed from the moment the spin is made: should this process die, HeldPrizes gives it or gives the cost back.
            return [$spin, $index, $reward, $for, $prize->kind === RewardKind::Nothing ? null : $this->rewards->owe($customer, $reward, $for)];
        }, Ledger::ATTEMPTS);
        $prize = $prizes[$landed];

        $slices = array_map(static fn(WheelPrize $slice): string => $slice->label, $prizes);

        try {
            // A plan's service is sent once the spin keeps it (below): a message that fails refunds nothing.
            $given = $this->rewards->give($customer, $reward, self::REASON, $service, tell: false, for: $for);
        } catch (GiftUnsureException $e) {
            // The panel may have it: the spin counts and its cost stays, until HeldPrizes finds it there or not.
            $this->held->hold($spin, $customer, $reward->words(), $e->subscription);
            $this->logger->warning('Whether user {user} was given the lucky wheel prize «{prize}» (spin {spin}) is not known: {why}', ['user' => $customer->id, 'prize' => $prize->label, 'spin' => $spin->id, 'why' => $e->getMessage(), 'exception' => $e]);

            return new Spun($spin, $slices, $landed, null, self::UNSURE);
        } catch (\Throwable $e) {
            $why = self::why($e);
            // The cost back and the spin kept as not given (no cooldown) together, or neither; once.
            if (!$this->held->notGiven($customer, $for, $service, static fn(): bool => $spin->settle($why))) {
                // Settled by HeldPrizes, which took this process for dead: the spin says how.
                $spin->refresh();

                return match ($spin->state()) {
                    PrizeState::Given => new Spun($spin, $slices, $landed, new Given($reward, subscription: $spin->subscription, order: $spin->order)),
                    PrizeState::Unsure => new Spun($spin, $slices, $landed, null, self::UNSURE),
                    PrizeState::NotGiven => new Spun($spin, $slices, $landed, null, $spin->outcome, $cost > 0),
                };
            }
            $this->logger->log(Rewards::failureLevel($e), 'The lucky wheel could not give user {user} its prize «{prize}» (spin {spin}): {why}', [
                'user' => $customer->id,
                'prize' => $prize->label,
                'spin' => $spin->id,
                'why' => $why,
                'exception' => $e,
            ]);

            return new Spun($spin, $slices, $landed, null, $why, $cost > 0);
        }

        $this->logger->info('User {user} spun the lucky wheel: «{prize}» (spin {spin})', ['user' => $customer->id, 'prize' => $prize->label, 'spin' => $spin->id]);
        if ($tell) {
            $this->rewards->sendQuietly($given, "lucky wheel spin {$spin->id}");
        }

        return new Spun($spin, $slices, $landed, $given);
    }

    /**
     * When the customer may spin next (their last spin whose prize was given, or may have been, plus the cooldown); null:
     * now, or that spin has no time.
     */
    public function nextSpinAt(User $customer): ?Carbon
    {
        $last = WheelSpin::query()
            ->where('user_id', $customer->id)
            ->where(static fn(Builder $spin) => $spin->whereNull('outcome')->orWhere('outcome', PrizeState::Unsure->value))
            ->latest('created_at')->latest('id')->first();
        $next = $last?->created_at?->copy()->addHours($this->settings->cooldownHours());

        return $next !== null && $next->isFuture() ? $next : null;
    }

    /**
     * @throws WheelRefusedException switched off — for one without the customers' perks too (Perks) —, or for buyers only
     *                               and the customer — no bot admin — has bought nothing
     */
    private function admit(User $customer): void
    {
        if (!$this->settings->enabled() || $this->perks->withheld($customer)) {
            throw WheelRefusedException::because(WheelRefusal::Off);
        }
        if ($this->settings->buyersOnly() && !$customer->isAdmin() && !Order::keptPurchases()->where('user_id', $customer->id)->exists()) {
            throw WheelRefusedException::because(WheelRefusal::BuyersOnly);
        }
    }

    /** @return list<WheelPrize> The enabled slices, in the admin's order. */
    private function prizes(): array
    {
        return array_values(WheelPrize::query()->with('plan')->where('enabled', true)->oldest('sort')->oldest('id')->get()->all());
    }

    /** Why a prize was not given, in words a customer may read (a panel failure only as its summary) and `outcome` holds. */
    public static function why(\Throwable $e): string
    {
        return mb_substr(match (true) {
            $e instanceof ProviderException => ProviderErrorPresenter::summary($e),
            $e instanceof DomainRuleException => $e->getMessage(),
            default => self::NOT_GIVEN,
        }, 0, self::OUTCOME_MAX);
    }
}
