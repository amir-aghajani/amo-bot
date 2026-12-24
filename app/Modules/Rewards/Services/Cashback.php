<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Core\Database\Ledger;
use App\Core\Database\Transitions;
use App\Modules\Bots\CurrentBot;
use App\Modules\Discounts\Services\Loyalty;
use App\Modules\Discounts\Services\Perks;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\Cashback as CashbackRow;
use App\Modules\Rewards\Models\CashbackRule;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Cashback («کش‌بک»): part of what a delivered order paid comes back to the customer's wallet. While the switch is on, an
 * order bought for themselves — or a month of «پرداخت به ازای مصرف» charges, as a purchase (Order::SPENDING) — earns the
 * highest percent of the enabled rules it matches plus their loyalty tier's percent (100 at most), rounded down to whole
 * Toman — never more than is left of what was paid after the order's wallet gifts («هدیه همراه خرید», GiftGiving), given
 * or still to be given. Earned once per order (`cashbacks.order_id` is unique) under the order's row lock, which a refund takes
 * too; a refund takes it back (takeBack()) by giving that much less. One who goes without the customers' perks (Perks)
 * earns none.
 */
final class Cashback
{
    /** The wallet line of a cashback: «کش‌بک سفارش #12». */
    public const LINE = 'کش‌بک سفارش #%d';

    public function __construct(
        private readonly CashbackSettings $settings,
        private readonly Loyalty $loyalty,
        private readonly Perks $perks,
        private readonly WalletService $wallet,
        private readonly CustomerNotifier $notifier,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * The percent the delivered order earns (0: none): the best matching rule — its kind, the customer's group, the
     * method that paid — plus the customer's tier, 100 at most. Read in the order's shop.
     */
    public function percentFor(Order $order): int
    {
        return CurrentBot::run($order->shop(), function () use ($order): int {
            if (!$this->settings->enabled() || !$order->spends() || !Money::isPositive($order->amount)) {
                return 0;
            }

            $order->loadMissing(['payments', 'user']);
            if ($this->perks->withheld($order->user)) {
                return 0;
            }
            $method = $order->paidBy()?->payment_method_id;
            $groups = $order->user->groups()->pluck('customer_groups.id')->all();
            $rule = 0;
            $kind = self::ruleKind($order->type)->value;
            foreach (CashbackRule::query()->where('enabled', true)->get() as $candidate) {
                if (in_array($kind, $candidate->types(), true)
                    && ($candidate->customer_group_id === null || in_array($candidate->customer_group_id, $groups, true))
                    && ($candidate->payment_method_id === null || $candidate->payment_method_id === $method)) {
                    $rule = max($rule, $candidate->percent);
                }
            }

            return min(100, $rule + ($this->loyalty->tierOf($order->user, $this->loyalty->tiers())->cashback_percent ?? 0));
        });
    }

    /** The kind of order a rule is matched by: its own — but a month of usage, which no rule lists, as a purchase. */
    public static function ruleKind(OrderType $type): OrderType
    {
        return $type === OrderType::Usage ? OrderType::Purchase : $type;
    }

    /**
     * Credits the delivered order's cashback and tells the customer; null when it earns none, earned it already, or was
     * refunded meanwhile. Called after the delivery's commit, so the wallet's lock never holds a delivery up.
     */
    public function earn(Order $order): ?CashbackRow
    {
        $percent = $this->percentFor($order);
        // Nothing to earn: what it was paid is not read.
        $amount = $percent === 0 ? '0.00' : Money::percentOf(self::paid($order), $percent);
        if (!Money::isPositive($amount)) {
            return null;
        }

        $cashback = CurrentBot::run($order->shop(), function () use ($order, $percent, $amount): ?CashbackRow {
            try {
                return $this->db->transaction(function () use ($order, $percent, $amount): ?CashbackRow {
                    // Still delivered: a refund in the same moment holds this lock first, and then there is nothing to earn.
                    if (Order::query()->whereKey($order->id)->lockForUpdate()->value('status') !== OrderStatus::Fulfilled) {
                        return null;
                    }
                    $room = Money::subtract(self::paid($order), self::walletGifts($order));
                    $amount = Money::compare($room, $amount) < 0 ? $room : $amount;
                    if (!Money::isPositive($amount)) {
                        return null;
                    }
                    // Their row first: the cashback's only shares it, and two of their orders delivered at once would deadlock.
                    User::lockAll($order->user_id);
                    $row = CashbackRow::query()->create(['order_id' => $order->id, 'user_id' => $order->user_id, 'percent' => $percent, 'amount' => $amount]);
                    $this->wallet->credit($order->user, $amount, sprintf(self::LINE, $order->id));

                    return $row;
                }, Ledger::ATTEMPTS);
            } catch (UniqueConstraintViolationException) {
                return null;
            }
        });
        if ($cashback !== null) {
            $this->notifier->cashbackEarned($cashback, $order);
        }

        return $cashback;
    }

    /**
     * What the order was really paid, its cashback's base and the most its wallet gifts and its cashback may come to
     * together: its amount — or less, paid in another currency worth less at the rate its payment kept
     * (Payment::worth()). Its payments read afresh — the one that paid it may be newer than those read with it —, in the
     * order's shop, as percentFor() reads it.
     *
     * @return numeric-string
     */
    public static function paid(Order $order): string
    {
        $worth = CurrentBot::run($order->shop(), static fn(): ?string => $order->load('payments')->paidBy()?->worth());

        return $worth !== null && Money::compare($worth, $order->amount) < 0 ? Money::normalize($worth) : Money::normalize($order->amount);
    }

    /**
     * The wallet credit the order's gifts gave it, or are still to give: that much of what was paid is no cashback's.
     *
     * @return numeric-string
     */
    private static function walletGifts(Order $order): string
    {
        return Money::normalize(OrderGift::query()
            ->where('order_id', $order->id)
            ->where('kind', GiftKind::Wallet->value)
            ->whereIn('status', [OrderGiftStatus::Due->value, OrderGiftStatus::Given->value])
            ->sum('amount'));
    }

    /**
     * The cashback the order earned and still holds; "0.00" for none.
     *
     * @return numeric-string
     */
    public static function standing(Order $order): string
    {
        return Money::normalize(CashbackRow::query()->where('order_id', $order->id)->whereNull('reversed_at')->value('amount') ?? 0);
    }

    /**
     * Marks the order's cashback as taken back (once) and returns its amount, for the refund to give that much less;
     * "0.00" when it earned none. Runs inside the refund's transaction, under its lock on the order — read by a locking
     * read, as ReferralService::takeBack() reads a commission: under MySQL's repeatable read a plain one could read a
     * snapshot the refund took before that lock, without the cashback earn() committed while the refund waited for it.
     */
    public function takeBack(Order $order): string
    {
        return CurrentBot::run($order->shop(), static function () use ($order): string {
            $row = CashbackRow::query()->where('order_id', $order->id)->whereNull('reversed_at')->lockForUpdate()->first();

            return $row !== null && Transitions::claim($row, 'reversed_at') ? Money::normalize($row->amount) : '0.00';
        });
    }
}
