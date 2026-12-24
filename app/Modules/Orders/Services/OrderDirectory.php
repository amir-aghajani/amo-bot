<?php

declare(strict_types=1);

namespace App\Modules\Orders\Services;

use App\Core\Database\Page;
use App\Core\Database\PageRequest;
use App\Modules\Auth\CurrentPrincipal;
use App\Modules\Auth\PrincipalKind;
use App\Modules\Auth\Services\Reviewers;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Services\GiftGiving;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserDirectory;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Prices\PriceStyle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Expression;

/**
 * The orders screen («سفارش‌ها»): orders filtered by status (or the STUCK queue), type, customer and days, searched by
 * number, customer, plan or service, with the gifts each was promised (gifts()), the operations allowed now (`actions`,
 * OrderActions::allowed()), and what the listed orders sold: how many, and what they kept (a row says its order's whole
 * amount, and what a service's delete gave back of it). A renewal says which renewal replaced it before its period
 * began, or which it replaced, and the plan it moved its service from.
 */
final class OrderDirectory
{
    /** What a row shows, loaded with it. */
    public const RELATIONS = ['user', 'plan', 'planWas', 'server', 'subscription.server', 'payments.method', ...self::GIFTS];

    /** What gifts() reads of an order. */
    public const GIFTS = ['gifts.discountCode'];

    /** The tab that is not a status: orders paid and not delivered — the queue that waits on support (Order::stuck()). */
    public const STUCK = 'stuck';

    public function __construct(
        private readonly OrderActions $actions,
        private readonly Reviewers $reviewers,
    ) {}

    /** A page of orders, newest first or by amount, with the stuck count and the list's sales count and total. */
    public function search(PageRequest $list): Page
    {
        $query = $list->text('status') === self::STUCK ? Order::stuck() : Order::query();
        $status = $list->enum('status', OrderStatus::class);
        if ($status !== null) {
            $query->where('status', $status->value);
        }
        $type = $list->enum('type', OrderType::class);
        if ($type !== null) {
            $query->where('type', $type->value);
        }
        $user = $list->id('user');
        if ($user !== null) {
            $query->where('user_id', $user);
        }
        $list->dates()->apply($query, 'created_at');
        $list->search($query, self::applySearch(...));
        // Sold: paid and not given back (Order::KEPT), each at what it kept — as the daily report and loyalty count it.
        $sales = (clone $query)->whereIn('status', Order::KEPT);
        [$sold, $amount] = Page::tally($sales, new Expression(Order::keptAmount($sales->getQuery()->getGrammar(), 'orders')));

        return Page::fetchTogether($query->with(self::RELATIONS), $list, $this->presentAll(...), $list->sort(['created' => 'id', 'amount' => 'amount'], 'created'))
            ->with(['stuck' => Order::stuck()->count(), 'sold' => $sold, 'sold_amount' => $amount]);
    }

    /** @return array<string, mixed> One row of the screen. */
    public function present(Order $order): array
    {
        return $this->presentAll(new Collection([$order]))[0];
    }

    /**
     * Rows of the screen, what they need beyond their own relations read once for them all: the names of the shop's
     * admins who made orders by hand (Reviewers::names()), the renewals each renewal replaced (replaced()) and the orders
     * whose gifts its free services are (giftOf()).
     *
     * @param Collection<int, Order> $orders
     * @return list<array<string, mixed>>
     */
    private function presentAll(Collection $orders): array
    {
        $names = $this->reviewers->names($orders->pluck('created_by'));
        $replaced = self::replaced($orders);
        $giftOf = self::giftOf($orders);

        return array_values($orders->map(fn(Order $order): array => $this->row($order, $names, $replaced[$order->id] ?? [], $giftOf[$order->id] ?? null))->all());
    }

    /**
     * The orders whose gift («هدیه همراه خرید») a free service of `$orders` is, by its own order's id; none for a prize or
     * a gift code's.
     *
     * @param iterable<Order> $orders
     * @return array<int, int>
     */
    public static function giftOf(iterable $orders): array
    {
        $free = [];
        foreach ($orders as $order) {
            if ($order->pricing === OrderPricing::Gift) {
                $free[] = $order->id;
            }
        }

        return $free === [] ? [] : OrderGift::query()->whereIn('gift_order_id', $free)->pluck('order_id', 'gift_order_id')->all();
    }

    /**
     * The renewals each renewal of `$orders` replaced — delivered before their period began, taken off by it, their money
     * kept unless refunded since (ProvisioningService::renew()) —, by the replacing order's id, oldest first. One read
     * for them all, through `replaced_by`'s index — the payments screen's too (PaymentDirectory), for its rows' orders.
     *
     * @param iterable<Order> $orders
     * @return array<int, list<int>>
     */
    public static function replaced(iterable $orders): array
    {
        $renewals = [];
        foreach ($orders as $order) {
            if ($order->type === OrderType::Renewal) {
                $renewals[$order->id] = $order->id;
            }
        }
        if ($renewals === []) {
            return [];
        }
        $byReplacing = [];
        $rows = Order::query()
            ->whereIn('replaced_by', array_values($renewals))
            ->orderBy('id')
            ->get(['id', 'replaced_by']);
        foreach ($rows as $row) {
            $byReplacing[(int) $row->replaced_by][] = (int) $row->id;
        }

        return $byReplacing;
    }

    /**
     * present(), with the names of the admins who made orders by hand (`$names`, by reviewer), the renewals the order
     * replaced (`$replaced`, their ids oldest first) and the order whose gift it is, when it is one (`$giftOf`), each read
     * for the whole page.
     *
     * @param array<string, string> $names
     * @param list<int> $replaced
     * @return array<string, mixed>
     */
    private function row(Order $order, array $names, array $replaced, ?int $giftOf): array
    {
        $subscription = $order->subscription;
        // A renewal, and extras, name no server of their own: they are where their service is.
        $server = $order->server ?? $subscription?->server;

        return [
            'id' => $order->id,
            'type' => $order->type->value,
            'status' => $order->status->value,
            'amount' => $order->amount,
            // What a service's delete gave back of it (a prorated refund): the list's total counts the rest; 0 for none.
            'refunded_amount' => $order->refunded_amount ?? Money::normalize(0),
            // A purchase or a renewal made at its plan's first-purchase or agent price: less than the plan's price.
            'pricing' => $order->pricing->value,
        ] + self::discounts($order) + [
            // The gifts it was promised as it was made, and what became of each.
            'gifts' => self::gifts($order),
            // A free service that came with an order as its gift: that order.
            'gift_of' => $giftOf,
            // What it came to in currencies where its price was written exactly in them, by code — an object even when
            // empty: a payment in one of them was asked that (Payments\Services\PaymentMethods::asks()).
            'priced' => (object) $order->pricedIn(),
            'user' => UserDirectory::presentRef($order->user),
            'plan' => $order->plan === null ? null : ['id' => $order->plan->id, 'name' => $order->plan->name],
            // What a purchase or a renewal buys, in words: its plan's name, or a built service's GB and days.
            'package_name' => $order->packageName(),
            // How a renewal added its package; null for any other order.
            'renewal_method' => $order->renewal_method?->value,
            // A renewal whose period had not begun when a newer one was delivered: that one, which took its days and
            // traffic off; its money was kept (no refund) unless support refunded it since (`status` refunded: the
            // money alone). The renewals this one replaced so, oldest first.
            'replaced_by' => $order->replaced_by,
            'replaced' => $replaced,
            // The plan a renewal moved its service from onto its own («پلن: A ← B»); null when it changed none, or that
            // plan is gone.
            'plan_was' => $order->planWas === null ? null : ['id' => $order->planWas->id, 'name' => $order->planWas->name],
            'server' => $server === null ? null : ['id' => $server->id, 'name' => $server->name],
            'subscription' => $subscription === null ? null : ['id' => $subscription->id, 'name' => $subscription->remote_name, 'status' => $subscription->status->value],
            // What it brings in traffic (an agent's, a service's extra), in days (a service's extra time) or in
            // devices.
            'traffic_bytes' => $order->traffic_bytes,
            'days' => $order->days,
            'devices' => $order->devices,
            // Why it failed, or why it was cancelled — as whoever reads the screen may read it.
            'notes' => self::notes($order),
            // One support made by hand for its customer: who, how it was paid, and their note.
            'manual' => $this->manual($order, $names),
            'payments' => $order->payments->map(static fn(Payment $payment): array => [
                'id' => $payment->id,
                'status' => $payment->status->value,
                'amount' => $payment->amount,
                'gateway' => $payment->method->driver,
                'method' => $payment->method->label,
                'paid_at' => $payment->paid_at?->toIso8601String(),
                // Paid after the order closed: its money in the wallet, none of the order's.
                'to_wallet' => $payment->wentToWallet(),
                // Held for support: its gateway took money on it that does not fit, for support to settle.
                'held' => OnlinePayments::isHeld($payment),
                'created_at' => $payment->created_at?->toIso8601String(),
            ])->values()->all(),
            'paid_at' => $order->paidAt()?->toIso8601String(),
            'fulfilled_at' => $order->fulfilled_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
            'actions' => $this->actions->allowed($order),
        ];
    }

    /**
     * An order's discount fields, as every API presents them (the website's OrderPresenter too): the Toman in all, the
     * lines, and the code it was made with (its id null once the code was deleted).
     *
     * @return array{discount_amount: string, discounts: list<array{source: string, label: string, amount: string, percent: int|null}>, discount_code: array{id: int|null, code: string}|null}
     */
    public static function discounts(Order $order): array
    {
        $code = $order->codeLine();

        return [
            'discount_amount' => $order->discount_amount,
            'discounts' => DiscountLine::presentAll($order->discountLines()),
            'discount_code' => $code?->code === null ? null : ['id' => $order->discount_code_id, 'code' => $code->code],
        ];
    }

    /**
     * The gifts the order was promised as it was made («هدیه همراه خرید»), in their offers' order (GIFTS loaded), as the
     * panels list them.
     *
     * @return list<array<string, mixed>>
     */
    public static function gifts(Order $order): array
    {
        return array_values($order->gifts->map(static fn(OrderGift $gift): array => self::gift($gift, $order))->all());
    }

    /**
     * One gift of the order (its `discountCode` loaded), the one presenter of them: for the panels — full Toman, why it
     * was not given in the admin's words, with what it costs the shop, its offer and whether support can give it again —
     * and, with a place's price style (`$style`), for what its customer reads, without those three. A lucky box not drawn
     * yet has no kind: it is what it may be, in words (`options`). A cancelled order's gifts stay `promised` in the table;
     * they read as closed with it.
     *
     * @return array<string, mixed>
     */
    public static function gift(OrderGift $gift, Order $order, ?PriceStyle $style = null): array
    {
        $line = $gift->line();
        $options = $line === null ? array_map(static fn(GiftLine $option): string => $option->words($style), $gift->boxLines()) : [];
        $closed = $order->status === OrderStatus::Cancelled && $gift->status === OrderGiftStatus::Promised;
        [$status, $reason] = $closed ? [OrderGiftStatus::Void, GiftVoid::Closed] : [$gift->status, $gift->reason];
        $row = [
            'id' => $gift->id,
            'offer_name' => $gift->offer_name,
            'mode' => $gift->mode->value,
            'kind' => $line?->kind->value,
            'words' => $line?->words($style) ?? self::oneOf($options),
            'amount' => $line?->apiAmount(),
            'traffic_gb' => $line?->gb(),
            'percent' => $line !== null && $line->percent,
            'max_amount' => $line?->maxAmount,
            'plan_name' => $line?->planName,
            'code_days' => $line?->codeDays,
            'for_friend' => $line !== null && $line->codeForFriend,
            'options' => $options,
            'status' => $status->value,
            'reason' => $status !== OrderGiftStatus::Void ? null : ($style === null ? $reason?->label() : $reason?->words()),
            'given_at' => $gift->given_at?->toIso8601String(),
            'code' => $gift->discountCode?->code,
            'code_ends_at' => $gift->discountCode?->ends_at?->toIso8601String(),
            // A free service's own order, which its service is found through.
            'order_id' => $gift->gift_order_id,
        ];

        return $style !== null ? $row : $row + [
            'offer_id' => $gift->gift_offer_id,
            'worth' => $gift->worth,
            // Support's «دوباره بده» (GiftGiving::again()): an order delivered, its gift waiting still or given up on.
            'retry' => GiftGiving::mayGive($gift, $order),
        ];
    }

    /**
     * What a lucky box may be, in words: «یکی از این‌ها: ۵ روز زمان اضافه، ۱۰ گیگابایت حجم اضافه یا ۱ کاربر اضافه».
     *
     * @param list<string> $options
     */
    private static function oneOf(array $options): string
    {
        return (count($options) > 1 ? 'یکی از این‌ها: ' : '') . Persian::either($options);
    }

    /**
     * An order support made by hand (ManualOrders): who made it, as whoever reads the screen may see them (Reviewers), and
     * the name of the admin that is (`$names`, Reviewers::names()), how it was paid (Order::manualPayment()) and their
     * note; null for an order the customer made.
     *
     * @param array<string, string> $names
     * @return array{by: string|null, by_name: string|null, payment: string, note: string|null}|null
     */
    private function manual(Order $order, array $names): ?array
    {
        $payment = $order->manualPayment();

        return $payment === null ? null : [
            'by' => $this->reviewers->present($order->created_by),
            'by_name' => $names[$order->created_by ?? ''] ?? null,
            'payment' => $payment->value,
            'note' => $order->support_note,
        ];
    }

    /**
     * Why the order failed or was cancelled, for whoever reads it: the owner gets the panel's full diagnosis (address,
     * answer); anyone else (an agent, the website's admins) the safe summary.
     */
    public static function notes(Order $order): ?string
    {
        return CurrentPrincipal::get()?->kind === PrincipalKind::Owner ? $order->diagnosis ?? $order->notes : $order->notes;
    }

    /**
     * A search by order number, customer, plan name or the service's panel name. Each is matched once (Page::matches()),
     * so the orders are read through their indexes.
     *
     * @param Builder<Order> $query
     */
    private static function applySearch(Builder $query, string $term, ?int $number): void
    {
        $users = User::idsMatching($term);
        $plans = Page::matches(Page::whereContains(Plan::query()->select('id'), 'name', $term));
        $subscriptions = Page::matches(Page::whereContains(Subscription::query()->select('id'), 'remote_name', $term));

        $query->where(static function (Builder $q) use ($users, $plans, $subscriptions, $number): void {
            $q->whereIn('user_id', $users)->orWhereIn('plan_id', $plans)->orWhereIn('subscription_id', $subscriptions);
            if ($number !== null) {
                $q->orWhere('id', $number);
            }
        });
    }
}
