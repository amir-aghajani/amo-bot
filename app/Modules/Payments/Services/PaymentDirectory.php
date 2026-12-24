<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Database\Page;
use App\Core\Database\PageRequest;
use App\Modules\Auth\Services\Reviewers;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderDirectory;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Rewards\DTO\GiftsBack;
use App\Modules\Rewards\Models\Cashback;
use App\Modules\Rewards\Services\GiftRefunds;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserDirectory;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Expression;

/**
 * The payments screen («پرداخت‌ها»): a searchable page of payments with what a review needs, who decided each (Reviewers:
 * the owner's login reads «پشتیبانی» to anyone but the owner; one of the shop's admins with their name too) and the
 * operations allowed now (`actions`, PaymentActions::allowed()).
 */
final class PaymentDirectory
{
    /** What a row shows, loaded with it. */
    public const RELATIONS = ['order.user', 'order.plan', 'order.planWas', 'order.server', 'order.subscription.server', 'method', 'card'];

    /** The tab that is not a status: online payments held for support and still waiting (Payment::whereHeld()). */
    public const HELD = 'held';

    public function __construct(
        private readonly PaymentActions $actions,
        private readonly GatewayRegistry $gateways,
        private readonly Reviewers $reviewers,
    ) {}

    /**
     * A page filtered by status (or the HELD queue), customer and days, searched by number or customer, newest first or by
     * amount; with the review and held queues' counts, the list's paid count and total, and the moment it was read: what
     * «رد همه رسیدهای در انتظار» is held to (ReceiptDismissals).
     */
    public function search(PageRequest $list): Page
    {
        // Before the first query: a receipt that comes meanwhile is after it.
        $asOf = now()->toIso8601String();
        $query = $list->text('status') === self::HELD ? Payment::whereHeld(Payment::query()) : Payment::query();
        $status = $list->enum('status', PaymentStatus::class);
        if ($status !== null) {
            $query->where('status', $status->value);
        }
        $user = $list->id('user');
        if ($user !== null) {
            $query->whereRelation('order', 'user_id', $user);
        }
        $list->dates()->apply($query, 'created_at');
        $list->search($query, self::applySearch(...));
        // What came in: a payment asked in another currency counts what it was worth (Payment::takings()).
        [$paid, $amount] = Page::tally((clone $query)->where('status', PaymentStatus::Paid->value), new Expression(Payment::takings($query->getQuery()->getGrammar(), 'payments')));

        return Page::fetchTogether($query->with(self::RELATIONS), $list, $this->presentAll(...), $list->sort(['created' => 'id', 'amount' => 'amount'], 'created'))
            ->with([
                'as_of' => $asOf,
                'awaiting_review' => Payment::query()->where('status', PaymentStatus::AwaitingReview->value)->count(),
                'held' => Payment::whereHeld(Payment::query())->count(),
                'paid' => $paid,
                'paid_amount' => $amount,
            ]);
    }

    /**
     * One row of the screen. `description` is the note of its latest verdict; `refund_note` the same, on a refund. An
     * online payment's page closes at `link_expires_at`, and `checked_at` is when its gateway was last asked.
     *
     * @return array<string, mixed>
     */
    public function present(Payment $payment): array
    {
        return $this->presentAll(new Collection([$payment]))[0];
    }

    /**
     * Rows of the screen, what they need beyond their own relations read once for them all: the names of the shop's
     * admins who decided them (Reviewers::names()), the renewals each row's renewal replaced (OrderDirectory::replaced()),
     * the cashback each row's order earned and still holds (what a refund takes back first), what a refund would do with
     * its gifts (GiftRefunds::quotes()), the commission it takes back (ReferralService::refundTakesBack()), the order
     * whose gift it is itself (OrderDirectory::giftOf()), and the other payment its receipt's picture was sent for
     * (Payment::samePictures()).
     *
     * @param Collection<int, Payment> $payments
     * @return list<array<string, mixed>>
     */
    private function presentAll(Collection $payments): array
    {
        $names = $this->reviewers->names($payments->pluck('reviewer'));
        $orders = $payments->map(static fn(Payment $payment): Order => $payment->order)->all();
        $replaced = OrderDirectory::replaced($orders);
        $giftOf = OrderDirectory::giftOf($orders);
        /** @var array<int, string> $cashbacks */
        $cashbacks = Cashback::query()->whereIn('order_id', $payments->pluck('order_id')->unique()->all())->whereNull('reversed_at')->pluck('amount', 'order_id')->all();

        $paid = $payments->filter(static fn(Payment $payment): bool => $payment->status === PaymentStatus::Paid);
        $gifts = GiftRefunds::quotes(array_values($paid->map(static fn(Payment $payment): int => $payment->order_id)->all()));
        $topUps = $paid->filter(static fn(Payment $payment): bool => ReferralService::refundTakesBack($payment->order));
        /** @var array<int, string> $commissions */
        $commissions = $topUps->isEmpty() ? [] : ReferralCommission::query()->whereIn('payment_id', $topUps->modelKeys())->pluck('commission', 'payment_id')->all();

        $samePictures = Payment::samePictures($payments);

        return array_values($payments->map(fn(Payment $payment): array => $this->row(
            $payment,
            $names[$payment->reviewer ?? ''] ?? null,
            $replaced[$payment->order_id] ?? [],
            $cashbacks[$payment->order_id] ?? null,
            $payment->status === PaymentStatus::Paid ? $gifts[$payment->order_id] ?? null : null,
            $giftOf[$payment->order_id] ?? null,
            $commissions[$payment->id] ?? null,
            $samePictures[$payment->id] ?? null,
        ))->all());
    }

    /**
     * present(), with the name of the admin who decided it (`$reviewerName`), the renewals its order replaced
     * (`$replaced`, their ids oldest first), the cashback its order holds (`$cashback`, null for none), what a refund
     * would do with its order's gifts (`$gifts`, null for none), the order whose gift its own is (`$giftOf`), the
     * commission a refund takes back (`$commission`, null for none) and the other payment its receipt's picture was sent
     * for (`$samePicture`, null for none), each read for the whole page.
     *
     * @param list<int> $replaced
     * @return array<string, mixed>
     */
    private function row(Payment $payment, ?string $reviewerName, array $replaced, ?string $cashback, ?GiftsBack $gifts, ?int $giftOf, ?string $commission, ?int $samePicture): array
    {
        $order = $payment->order;
        $method = $payment->method;

        return [
            'id' => $payment->id,
            'status' => $payment->status->value,
            'amount' => $payment->amount,
            // What its gateway was asked in another currency than Toman (NOWPayments' dollars): the order's exact price
            // in it, or its Toman at the rate beside it; nulls for Toman. `amount` is always Toman.
            'currency' => $payment->currency?->value,
            'currency_amount' => $payment->currency_amount,
            'currency_rate' => $payment->currency_rate,
            // What it was worth in Toman: its amount, or its sum in `currency` at `currency_rate` — never more.
            'worth' => $payment->worth(),
            // The cashback its order earned and still holds: a refund takes it back first.
            'cashback' => $cashback === null ? null : Money::normalize($cashback),
            // What a refund would do with its order's gifts: `wallet` more kept back of `worth`, and each taken back or
            // standing, with why.
            'gifts' => $gifts?->toArray(),
            // What a refund would put in the customer's wallet, worked out as the refund does; null for a payment with
            // none to give: not paid, or its money in the wallet already.
            'refund_amount' => $payment->isPaid() && !$payment->wentToWallet() ? PaymentService::givesBack($payment, $cashback ?? '0', $gifts->wallet ?? '0') : null,
            // What that refund does, named in short: sent back with its yes, which a refund that does otherwise by then
            // refuses (PaymentActions::refund()).
            'refund_fingerprint' => $payment->isPaid() && !$payment->wentToWallet() ? RefundTerms::of($payment, $cashback, $gifts, $commission) : null,
            // What a top-up's refund takes back out of its customer's referrer's wallet: the commission it earned them.
            'commission_back' => $commission === null ? null : Money::normalize($commission),
            'gateway' => $method->driver,
            'gateway_label' => $this->gateways->find($method->driver)?->describe()->label,
            'kind' => $this->gateways->kind($method->driver)?->value,
            'method' => $method->label,
            // A card transfer's card — the one it was shown, among its method's — or, shown none, support's private chat;
            // else its driver's line.
            'summary' => $payment->card?->summary() ?? ($this->gateways->isManual($method) ? Payment::TO_SUPPORT : $this->gateways->summary($method)),
            'reference' => $payment->reference,
            'description' => $payment->note,
            'user' => UserDirectory::presentRef($order->user),
            'order' => [
                'id' => $order->id,
                'type' => $order->type->value,
                'status' => $order->status->value,
                // Its plan's name — or a service the customer built, in words (Order::packageName()).
                'plan' => $order->packageName(),
                // A renewal, and extras, name no server of their own: they are where their service is (as on the
                // orders screen, OrderDirectory::present()).
                'server' => ($order->server ?? $order->subscription?->server)?->name,
                'subscription_id' => $order->subscription_id,
                // What it brings in traffic (an agent's, a service's extra), in days (a service's extra time) or in
                // devices.
                'traffic_bytes' => $order->traffic_bytes,
                'days' => $order->days,
                'devices' => $order->devices,
                // Why its delivery failed, as whoever reads the screen may read it.
                'notes' => $order->status === OrderStatus::Failed ? OrderDirectory::notes($order) : null,
                // A renewal replaced by a newer one before its period began (its days and traffic taken off then, its
                // money kept unless refunded since), the renewals one replaced so — refunding it leaves them replaced —,
                // and the plan a renewal moved its service from: as the orders screen says them.
                'replaced_by' => $order->replaced_by,
                'replaced' => $replaced,
                'plan_was' => $order->planWas?->name,
                // A free service that came with an order as its gift: that order.
                'gift_of' => $giftOf,
                // What its discounts took off what is paid.
            ] + OrderDirectory::discounts($order),
            // Sent in the bot or uploaded from the website: GET /payments/{id}/receipt serves either (Receipts::fetch()).
            'receipt' => $payment->receipt_at === null ? null : [
                'name' => $payment->receipt_name,
                'note' => $payment->receipt_note,
                'sent_at' => $payment->receipt_at->toIso8601String(),
            ],
            // The other payment the same picture was sent for: whoever reviews either is told.
            'same_receipt' => $samePicture,
            'auto_approved' => $payment->wasAutoApproved(),
            'reviewer' => $this->reviewers->present($payment->reviewer),
            'reviewer_name' => $reviewerName,
            'refund_note' => $payment->status === PaymentStatus::Refunded ? $payment->note : null,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'link_expires_at' => $payment->link_expires_at?->toIso8601String(),
            'checked_at' => $payment->checked_at?->toIso8601String(),
            'to_wallet' => $payment->wentToWallet(),
            // A renewal's, gone to the wallet as not delivered: another renewal of its service came after its checkout,
            // which its customer was not shown — its order cancelled, nothing to retry or refund.
            'not_renewed' => $payment->notRenewed(),
            'held' => OnlinePayments::isHeld($payment),
            'created_at' => $payment->created_at?->toIso8601String(),
            'actions' => $this->actions->allowed($payment),
        ];
    }

    /**
     * A search by a bare number (the payment's or its order's) or by the customer: their orders found once
     * (Page::matches()), as the customers are.
     *
     * @param Builder<Payment> $query
     */
    private static function applySearch(Builder $query, string $term, ?int $number): void
    {
        $orders = Page::matches(Order::query()->select('id')->whereIn('user_id', User::idsMatching($term)));

        $query->where(static function (Builder $q) use ($orders, $number): void {
            $q->whereIn('order_id', $orders);
            if ($number !== null) {
                $q->orWhere('id', $number)->orWhere('order_id', $number);
            }
        });
    }
}
