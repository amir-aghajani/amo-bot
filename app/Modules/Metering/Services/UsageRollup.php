<?php

declare(strict_types=1);

namespace App\Modules\Metering\Services;

use App\Core\Database\Ledger;
use App\Modules\Bots\CurrentBot;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Rewards\Services\OrderRewards;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Support\JalaliMonth;
use App\Support\Money;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * «پرداخت به ازای مصرف»'s monthly bill: a customer's usage charges (UsageCharge) gathered into one `usage` order a Jalali
 * month of the shop's clock (JalaliMonth) once the month is over (due(), Tasks\RollupUsageTask) — or at once when their
 * last metered service is deleted (closeFor()). The order is made fulfilled and paid with nothing taken again: each
 * charge took its wallet line already.
 *
 * The charges not gathered yet are the state, no mark of a month: a month missed (the task stopped a while) is gathered
 * at the next run, and a charge is never gathered twice. A charge of no Toman — traffic drawn from an agent's alone —
 * never makes an order (toBill()), and is claimed with its customer's next one. An order earns what a purchase paid from
 * the wallet earns: its cashback, the loyalty tier it reached and — from a GB up (Order::USAGE_BUYS_FROM) — a draw entry
 * and a referral's gifts; never a referral commission.
 */
final class UsageRollup
{
    /** The most months one customer's call gathers: years of a stopped task, caught up over a few runs. */
    private const MONTHS_MOST = 24;

    public function __construct(
        private readonly PaymentService $payments,
        private readonly OrderRewards $rewards,
        private readonly ReferralService $referrals,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The current shop's months that are over, gathered for each customer with charges in them, one customer after
     * another until `$until` (microtime: the run's budget). One customer that breaks is logged and stops no other.
     *
     * @return list<Order> The orders made
     */
    public function due(?float $until = null): array
    {
        $before = JalaliMonth::now()->start;
        $customers = self::toBill(UsageCharge::query())->where('created_at', '<', $before)
            ->distinct()->orderBy('user_id')->pluck('user_id')->all();

        $made = [];
        foreach ($customers as $id) {
            if ($until !== null && microtime(true) >= $until) {
                break;
            }
            $customer = User::query()->find($id);
            if ($customer === null) {
                continue;
            }
            try {
                array_push($made, ...$this->gather($customer, $before));
            } catch (\Throwable $e) {
                $this->logger->error('The usage of customer {id} was not gathered: {message}', ['id' => $id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }

        return $made;
    }

    /**
     * Narrow to the charges a month's order is made for: in no order yet, and of some Toman. The rest — traffic drawn from
     * an agent's alone — wait for one without calling for it.
     *
     * @param Builder<UsageCharge> $charges
     * @return Builder<UsageCharge>
     */
    public static function toBill(Builder $charges): Builder
    {
        return $charges->whereNull('order_id')->where('amount', '>', 0);
    }

    /**
     * For any delete of a metered service to call after its commit: once its customer has none left, every charge of
     * theirs not gathered yet, this month's too. It never throws: what breaks is logged, and the month's run gathers the
     * charges.
     *
     * @return list<Order> The orders made
     */
    public function closeFor(User $customer): array
    {
        try {
            return CurrentBot::run($customer->shop(), function () use ($customer): array {
                $left = Subscription::query()->where('user_id', $customer->id)->where('metered', true)
                    ->where('status', '!=', SubscriptionStatus::Deleted->value)->exists();

                return $left ? [] : $this->gather($customer, null);
            });
        } catch (\Throwable $e) {
            $this->logger->error('The usage of customer {id} was not gathered at their last service\'s delete: {message}', ['id' => $customer->id, 'message' => $e->getMessage(), 'exception' => $e]);

            return [];
        }
    }

    /**
     * The customer's charges not gathered yet — from before `$before`; all of them for none —, an order for each month
     * they were charged in (its earliest first), each earning its rewards after its own commit.
     *
     * @return list<Order>
     */
    private function gather(User $customer, ?Carbon $before): array
    {
        $made = [];
        for ($month = 0; $month < self::MONTHS_MOST; $month++) {
            $first = self::toBill(self::open($customer, $before))->min('created_at');
            if ($first === null) {
                break;
            }
            $end = JalaliMonth::of(Carbon::parse((string) $first, 'UTC'))->end;
            $order = $this->bill($customer, $before === null || $end->lessThan($before) ? $end : $before);
            if ($order === null) {
                break;
            }
            $made[] = $order;
            $this->rewards->delivered($order);
            $this->gifts($order);
        }

        return $made;
    }

    /**
     * A referral's first purchase with a price may be this month of usage (Order::keptPurchases() counts it): their
     * referrer's start gift and plan reward follow, as after a purchase paid from the wallet (ReferralService::
     * purchased()) — never a commission. A failure is logged: the order stands.
     */
    private function gifts(Order $order): void
    {
        try {
            $payment = Payment::query()->where('order_id', $order->id)->first();
            if ($payment !== null) {
                $this->referrals->purchased($payment);
            }
        } catch (\Throwable $e) {
            $this->logger->error('The referral gifts of usage order {id} failed: {message}', ['id' => $order->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * The customer's charges before `$until` not gathered yet, made one fulfilled `usage` order paid by the wallet row,
     * in one transaction: the customer locked first (as the meter locks them before writing a charge), then the charges
     * read, summed in bcmath, and claimed — all of those read, or the whole is rolled back. The order names no service,
     * plan nor server, whatever its charges were of: an order on a service would hold it (a refund of its purchase
     * refuses a service another kept order is on), and one on a plan or a server would keep them from being deleted.
     * Null when they come to nothing: none, or none in money.
     */
    private function bill(User $customer, Carbon $until): ?Order
    {
        return $this->db->transaction(function () use ($customer, $until): ?Order {
            User::query()->whereKey($customer->id)->lockForUpdate()->value('id');

            $charges = self::open($customer, $until)->orderBy('id')->lockForUpdate()->toBase()->get(['id', 'bytes', 'amount']);
            $amount = '0.00';
            $bytes = 0;
            foreach ($charges as $charge) {
                $amount = Money::add($amount, (string) $charge->amount);
                $bytes += (int) $charge->bytes;
            }
            if (!Money::isPositive($amount)) {
                return null;
            }

            $order = Order::query()->create([
                'user_id' => $customer->id,
                'type' => OrderType::Usage,
                'status' => OrderStatus::Fulfilled,
                'traffic_bytes' => $bytes,
                'amount' => $amount,
                'paid_turn' => User::takePaidTurn($customer->id),
                'fulfilled_at' => now(),
            ]);
            $this->payments->recordUsage($order);

            $claimed = self::open($customer, $until)->where('id', '<=', (int) $charges->last()->id)->update(['order_id' => $order->id]);
            if ($claimed !== $charges->count()) {
                throw new \RuntimeException("Customer #{$customer->id}'s usage changed as it was gathered: {$claimed} of {$charges->count()} charges claimed.");
            }

            return $order;
        }, Ledger::ATTEMPTS);
    }

    /**
     * The customer's charges in the current shop not gathered into an order yet, from before `$before` (null: all).
     *
     * @return Builder<UsageCharge>
     */
    private static function open(User $customer, ?Carbon $before): Builder
    {
        return UsageCharge::query()->where('user_id', $customer->id)->whereNull('order_id')
            ->when($before !== null, static fn(Builder $query) => $query->where('created_at', '<', $before));
    }
}
