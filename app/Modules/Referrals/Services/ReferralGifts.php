<?php

declare(strict_types=1);

namespace App\Modules\Referrals\Services;

use App\Core\Database\Ledger;
use App\Core\Database\Unreachable;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Referrals\Enums\StartGiftTrigger;
use App\Modules\Referrals\Models\ReferralBonus;
use App\Modules\Referrals\Models\ReferralReward;
use App\Modules\Rewards\DTO\Given;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Exceptions\RewardUnavailableException;
use App\Modules\Rewards\Services\Rewards;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * What a referral brings beyond the commission, given through Rewards:
 * - the start gift («هدیه شروع»): Toman to both referrer and newcomer, when the newcomer joins or makes their first
 *   purchase with a price (the admin's choice). Decided once per newcomer: the ReferralBonus row's unique invitee
 *   settles a race.
 * - the plan reward («جایزه دعوت»): each time the referrer's referrals who bought something with a price reach another
 *   multiple of the admin's number, the referrer gets the plan's service free. Each referral's first purchase takes the
 *   next milestone its count reached, above every one claimed so far — one ReferralReward row a milestone, claimed under
 *   a lock on the referrer with its service's order, which is settled after —, so two first purchases at once that cross
 *   two milestones give both, and lowering the number never pays out several at once.
 * "Bought" here is Order::keptPurchases(): neither a free plan nor a purchase refunded since unlocks these.
 * While an alert on the referrer stands (ReferralAlerts), both are withheld and recorded as decided, so clearing the
 * alert never pays them later.
 */
final class ReferralGifts
{
    /** The referrer's wallet line, with the newcomer's number. */
    public const LINE_REFERRER = 'هدیه شروع زیرمجموعه‌گیری (کاربر #%d)';

    /** The newcomer's wallet line. */
    public const LINE_INVITEE = 'هدیه شروع (عضویت با لینک دعوت)';

    /** `orders.notes` of a plan reward's order that could not be settled. */
    public const NOTE_NOT_MADE = 'سرویس این جایزه دعوت ساخته نشد؛ با اولین خرید زیرمجموعه بعدی دوباره داده می‌شود';

    /** The mark (`payments.invoice`) of a first purchase's payment that took its milestone, or found none to take. */
    private const COUNTED = 'milestone_counted';

    public function __construct(
        private readonly ReferralSettings $settings,
        private readonly ReferralAlerts $alerts,
        private readonly Rewards $rewards,
        private readonly CustomerNotifier $notifier,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * A newcomer joined through the referrer's link (their registration committed): checks for fake referrals first — so
     * the join that raises an alert brings no gift —, then gives the start gift when it is paid on joining. Never throws.
     */
    public function joined(User $newcomer, User $referrer): void
    {
        try {
            $this->alerts->check($referrer, $newcomer);
            if ($this->settings->enabled() && $this->settings->startWhen() === StartGiftTrigger::Join) {
                $this->startGift($newcomer, $referrer, StartGiftTrigger::Join);
            }
        } catch (\Throwable $e) {
            $this->logger->error('The arrival of user {invitee} through a referral link failed: {message}', ['invitee' => $newcomer->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * A payment settled, its order's delivery ended — asked again by whoever finishes a delivery a dead process left
     * (OrderService), so each gift says by itself that it was decided: when it paid a referred customer's first purchase with
     * a price (Order::keptPurchases(), paid any way) — a free plan neither counts nor uses the gift up, and one refunded
     * since leaves the next purchase their first — gives the start gift (when paid on purchase) and the plan reward.
     */
    public function purchased(Payment $payment): void
    {
        $order = $payment->order;
        if (!$this->settings->enabled() || !$payment->isPaid() || !Order::keptPurchases()->whereKey($order->id)->exists()) {
            return;
        }
        $customer = $order->user;
        $referrer = $customer->referrer;
        if ($referrer === null || $referrer->isBanned() || OrderService::boughtBefore($order, withPrice: true)) {
            return;
        }

        if ($this->settings->startWhen() === StartGiftTrigger::Purchase) {
            $this->startGift($customer, $referrer, StartGiftTrigger::Purchase);
        }
        $this->planReward($referrer, $payment);
    }

    /** Decides the newcomer's start gift once; pays and announces it unless an alert withholds it. */
    private function startGift(User $invitee, User $referrer, StartGiftTrigger $trigger): void
    {
        $forReferrer = $this->settings->startReferrer();
        $forInvitee = $this->settings->startInvitee();
        if (!Money::isPositive($forReferrer) && !Money::isPositive($forInvitee)) {
            return;
        }
        $withheld = $this->alerts->flagged($referrer);

        try {
            $this->db->transaction(function () use ($invitee, $referrer, $trigger, $forReferrer, $forInvitee, $withheld): void {
                User::lockAll($invitee->id, $referrer->id);
                ReferralBonus::query()->create([
                    'invitee_id' => $invitee->id,
                    'referrer_id' => $referrer->id,
                    'referrer_amount' => $withheld ? '0' : $forReferrer,
                    'invitee_amount' => $withheld ? '0' : $forInvitee,
                    'trigger' => $trigger,
                ]);
                if ($withheld) {
                    return;
                }
                if (Money::isPositive($forReferrer)) {
                    $this->rewards->give($referrer, Reward::wallet($forReferrer), sprintf(self::LINE_REFERRER, $invitee->id));
                }
                if (Money::isPositive($forInvitee)) {
                    $this->rewards->give($invitee, Reward::wallet($forInvitee), self::LINE_INVITEE);
                }
            }, Ledger::ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            return; // the newcomer's start gift was decided already
        }
        if ($withheld) {
            $this->logger->info('The start gift of user {invitee} withheld: an alert on their referrer {referrer} stands', ['invitee' => $invitee->id, 'referrer' => $referrer->id]);

            return;
        }

        if (Money::isPositive($forReferrer)) {
            $this->notifier->referralStartGift($referrer, $forReferrer, $invitee);
        }
        if (Money::isPositive($forInvitee)) {
            $this->notifier->referralStartGift($invitee, $forInvitee, null);
        }
    }

    /** Gives the referrer's plan reward when their referrals who bought reached a milestone not given yet. */
    private function planReward(User $referrer, Payment $payment): void
    {
        $every = $this->settings->rewardEvery();
        $planId = $this->settings->rewardPlanId();
        if ($every === 0 || $planId === null) {
            return;
        }
        $plan = Plan::query()->find($planId);
        if ($plan === null) {
            $this->logger->warning('The referral reward plan {plan} is gone: no reward given', ['plan' => $planId]);

            return;
        }

        try {
            [$reward, $order] = $this->claimMilestone($referrer, $every, $plan, $payment);
        } catch (RewardUnavailableException $e) {
            // Nothing claimed: the milestone is left for the next referral's first purchase.
            $this->logger->warning('The referral reward of user {referrer} could not be given: {reason}', ['referrer' => $referrer->id, 'reason' => $e->getMessage()]);

            return;
        }
        if ($reward === null) {
            return;
        }
        if ($order === null) {
            $this->logger->info('The referral reward of user {referrer} at {milestone} withheld: an alert on them stands', ['referrer' => $referrer->id, 'milestone' => $reward->milestone]);

            return;
        }
        $this->deliver($reward, $order, $referrer, $plan);
    }

    /**
     * Claims the milestone this first purchase brings the referrer: the lowest multiple of `$every` above the highest one
     * claimed so far that their referrals who bought (Order::keptPurchases()) have reached — null for none. Its service's
     * order is made with it, in one transaction: both, or neither — none while an alert on the referrer withholds it.
     * Under a lock on the referrer, so first purchases settled at once take their milestones one after the other, each the
     * next: none is lost when two cross two at once, nor taken twice. One purchase claims once, whatever it brought: its
     * payment, locked first as its commission locks it (ReferralService::reward()), is marked in the same transaction
     * (COUNTED) — where the count stands ahead, asking again would claim another.
     *
     * @return array{ReferralReward|null, Order|null}
     * @throws RewardUnavailableException the plan cannot be given now
     */
    private function claimMilestone(User $referrer, int $every, Plan $plan, Payment $payment): array
    {
        return $this->db->transaction(function () use ($referrer, $every, $plan, $payment): array {
            $invoice = Payment::query()->whereKey($payment->id)->lockForUpdate()->first(['id', 'invoice'])->invoice ?? [];
            if (isset($invoice[self::COUNTED])) {
                return [null, null];
            }
            // Written whole: a JSON path set in an empty column stays empty on MySQL. No news of the payment (its updated_at).
            Payment::query()->whereKey($payment->id)->toBase()->update(['invoice' => json_encode([self::COUNTED => true] + $invoice, JSON_THROW_ON_ERROR)]);
            User::query()->whereKey($referrer->id)->lockForUpdate()->value('id');
            // A referral who bought in the bot the shop came from bought there first: no milestone of theirs here.
            $buyers = Order::keptPurchases()->whereIn('user_id', $referrer->referrals()->whereNull('bought_elsewhere_at')->select('id'))->distinct()->count('user_id');
            $claimed = (int) ReferralReward::query()->where('referrer_id', $referrer->id)->max('milestone');
            $milestone = (intdiv($claimed, $every) + 1) * $every;
            if ($milestone > $buyers) {
                return [null, null];
            }
            $order = $this->alerts->flagged($referrer) ? null : $this->rewards->openPlan($referrer, $plan);

            return [ReferralReward::query()->create(['referrer_id' => $referrer->id, 'milestone' => $milestone, 'order_id' => $order?->id]), $order];
        }, Ledger::ATTEMPTS);
    }

    /**
     * Settles the claimed milestone's order and delivers it, the referrer told what it is for, then sent it. An order that
     * cannot be settled is cancelled and the milestone freed: the next referral's first purchase claims it — unless one
     * above it was claimed meanwhile.
     */
    private function deliver(ReferralReward $reward, Order $order, User $referrer, Plan $plan): void
    {
        $payment = $this->rewards->settleOpened($order, self::NOTE_NOT_MADE, static fn(): ?bool => $reward->delete());
        $this->logger->info('Referral reward given to user {referrer} at {milestone}: order {order}', ['referrer' => $referrer->id, 'milestone' => $reward->milestone, 'order' => $order->id]);
        $this->notifier->referralRewarded($referrer, PremiumText::plan($plan), $reward->milestone);
        $this->rewards->sendService(new Given(Reward::plan($plan), subscription: $order->subscription, order: $order, payment: $payment));
    }

    /**
     * The current shop's milestones whose service's order was made and never settled — the process died in between
     * (Rewards::leftOpen()) —, until `$until` (microtime): settled, delivered and told now (Rewards\Tasks\GiveGiftsTask).
     */
    public function resume(float $until): void
    {
        foreach (Rewards::leftOpen(ReferralReward::query()->whereNotNull('order_id')->select('order_id'))->load(['user', 'plan']) as $order) {
            if (microtime(true) >= $until) {
                return;
            }
            try {
                $reward = ReferralReward::query()->where('order_id', $order->id)->first();
                if ($reward === null || $order->plan === null) {
                    continue;
                }
                $this->deliver($reward, $order, $order->user, $order->plan);
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->logger->error('The referral reward of order {order}, left by a process that died, failed: {message}', ['order' => $order->id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }
}
