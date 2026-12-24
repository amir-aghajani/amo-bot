<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Core\Database\Transitions;
use App\Modules\Bots\CurrentBot;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rewards\DTO\GiftBack;
use App\Modules\Rewards\DTO\GiftsBack;
use App\Modules\Rewards\DTO\GiftsTakenBack;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Subscriptions\Services\RefundedDeliveries;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;

/**
 * What an order's full refund takes back of its gifts («هدیه همراه خرید»): the wallet credit out of the money it gives, as
 * cashback is (takeBack()); a discount code, switched off; a free service, deleted before the money moves (Subscriptions\
 * Services\RefundedDeliveries, by services()); the days, traffic and devices with the service or the term they were added
 * to. What was not given yet never is. What a code used took off its order, and a free service paid for since or handed to
 * another customer, stand — quote() says so before the refund is confirmed.
 *
 * A prorated refund, with its service's delete, takes back none of them (left()): the free services and the codes stand.
 */
final class GiftRefunds
{
    public const CODE_USED = 'استفاده شده و پس گرفته نمی‌شود';
    public const SERVICE_PAID = 'بعد از هدیه برایش پول داده شده (تمدید یا افزودنی) و می‌ماند';
    public const SERVICE_HANDED_ON = 'به مشتری دیگری منتقل شده و می‌ماند';

    /** Of a free service deleted since it was given. */
    public const GONE = 'دیگر نیست';

    /** Why a prorated refund leaves a gift standing, and what it says of wallet credit still to be given. */
    public const STANDS = 'با حذف سرویس پس گرفته نمی‌شود و برای مشتری می‌ماند';
    public const WALLET_COMING = 'هنوز داده نشده و داده می‌شود؛ از مبلغ برگشتی کم شده است';

    public function __construct(
        private readonly DiscountCodes $codes,
    ) {}

    /** What a refund of the order would do with its gifts now; nothing saved. */
    public function quote(Order $order): GiftsBack
    {
        return self::quotes([$order->id])[$order->id] ?? new GiftsBack();
    }

    /**
     * quote() of many orders of the current shop at once (a page of them), by order id; one with no gift is left out.
     *
     * @param list<int> $orders
     * @return array<int, GiftsBack>
     */
    public static function quotes(array $orders): array
    {
        $gifts = $orders === [] ? new Collection() : OrderGift::query()
            ->whereIn('order_id', array_values(array_unique($orders)))
            ->whereIn('status', [OrderGiftStatus::Promised->value, OrderGiftStatus::Due->value, OrderGiftStatus::Given->value])
            ->orderBy('id')
            ->get();
        $onTerms = $gifts->filter(static fn(OrderGift $gift): bool => $gift->status === OrderGiftStatus::Given && $gift->kind?->onTerms() === true);
        $replaced = $onTerms->isEmpty() ? [] : array_map(intval(...), Order::query()->whereIn('id', $onTerms->pluck('order_id')->unique()->all())->whereNotNull('replaced_by')->pluck('id')->all());
        $items = [];
        foreach (self::items($gifts, $replaced) as $item) {
            $items[$item->gift->order_id][] = $item;
        }

        return array_map(static fn(array $its): GiftsBack => new GiftsBack(self::credit(array_filter($its, static fn(GiftBack $item): bool => $item->given())), $its), $items);
    }

    /**
     * What a prorated refund (Subscriptions\Services\RefundQuotes) does with the gifts of the orders it counts, given or
     * due: it gives that much less for their wallet credit — one still due is given all the same —, the days, traffic and
     * devices go with the service, a free service and a code stand, and anything else not given yet never is
     * (GiftGiving::settle()). What the customer has no more — a free service deleted or handed on, a code used — is left
     * out.
     *
     * @param Collection<int, OrderGift> $gifts
     */
    public static function left(Collection $gifts): GiftsBack
    {
        $items = [];
        foreach (self::items($gifts) as $item) {
            $gift = $item->gift;
            if ($item->given() && ($item->gone || $item->stands === self::CODE_USED || $item->stands === self::SERVICE_HANDED_ON)) {
                continue;
            }
            $items[] = match (true) {
                $gift->kind === GiftKind::Wallet && !$item->given() => new GiftBack($gift, self::WALLET_COMING),
                ($gift->kind === GiftKind::Service || $gift->kind === GiftKind::Code) && $item->given() => new GiftBack($gift, $item->stands ?? self::STANDS),
                default => $item,
            };
        }

        return new GiftsBack(self::credit($items), $items);
    }

    /**
     * Each gift as its order's full refund would leave it.
     *
     * @param Collection<int, OrderGift> $gifts
     * @param list<int> $replaced The orders among theirs that are renewals a newer one replaced
     * @return list<GiftBack>
     */
    private static function items(Collection $gifts, array $replaced = []): array
    {
        $gifts->loadMissing('giftOrder.subscription');
        $used = DiscountCodes::usedAmong(array_values($gifts->pluck('discount_code_id')->filter()->map(intval(...))->all()));
        $paidFor = self::paidFor(array_values($gifts->map(static fn(OrderGift $gift): ?int => $gift->giftOrder?->subscription_id)->filter()->unique()->all()));

        return array_values($gifts->map(static function (OrderGift $gift) use ($replaced, $used, $paidFor): GiftBack {
            $service = $gift->giftOrder?->subscription;

            return new GiftBack(
                $gift,
                match (true) {
                    $gift->discount_code_id !== null => in_array($gift->discount_code_id, $used, true) ? self::CODE_USED : null,
                    $service === null => null,
                    (int) $service->user_id !== (int) $gift->giftOrder?->user_id => self::SERVICE_HANDED_ON,
                    in_array($service->id, $paidFor, true) => self::SERVICE_PAID,
                    default => null,
                },
                $gift->status === OrderGiftStatus::Given && $gift->kind?->onTerms() === true && in_array($gift->order_id, $replaced, true),
                $gift->kind === GiftKind::Service && $gift->giftOrder?->status === OrderStatus::Fulfilled && $service === null,
            );
        })->all());
    }

    /**
     * The wallet credit among the gifts, in all.
     *
     * @param array<GiftBack> $items
     * @return numeric-string
     */
    private static function credit(array $items): string
    {
        return array_reduce($items, static fn(string $sum, GiftBack $item): string => $item->gift->kind === GiftKind::Wallet ? Money::add($sum, $item->gift->amount ?? '0') : $sum, Money::normalize(0));
    }

    /**
     * Takes the order's gifts back in its refund's transaction, under its lock on the order, and answers the wallet credit
     * they had given, for the refund to give that much less. The free services that do not stand were deleted and their
     * own orders refunded before it (RefundedDeliveries). A free service's own order refunded marks its gift alone.
     *
     * @return numeric-string
     * @throws RefundRefusedException a free service's order was paid meanwhile: refunding again takes it first
     */
    public function takeBack(Order $order): string
    {
        return CurrentBot::run($order->shop(), function () use ($order): string {
            if ($order->pricing === OrderPricing::Gift) {
                OrderGift::query()->where('gift_order_id', $order->id)->whereIn('status', [OrderGiftStatus::Due->value, OrderGiftStatus::Given->value])->update(['status' => OrderGiftStatus::TakenBack->value]);

                return Money::normalize(0);
            }
            // Locking reads: the gifts given while the refund waited for the order's lock are seen (Cashback::takeBack()).
            $gifts = OrderGift::query()->where('order_id', $order->id)->whereIn('status', [OrderGiftStatus::Due->value, OrderGiftStatus::Given->value])->orderBy('id')->lockForUpdate()->get();
            $standing = $gifts->contains(static fn(OrderGift $gift): bool => $gift->gift_order_id !== null) ? $this->standingServices($order) : [];
            $back = Money::normalize(0);
            foreach ($gifts as $gift) {
                if (in_array($gift->id, $standing, true)) {
                    continue;
                }
                if (GiftGiving::servicePaid($gift)) {
                    throw RefundRefusedException::giftRunning((int) $gift->gift_order_id);
                }
                if ($gift->status !== OrderGiftStatus::Given
                    || ($gift->kind === GiftKind::Code && $gift->discount_code_id !== null && !$this->codes->takeBack($gift->discount_code_id))) {
                    continue;
                }
                if (Transitions::move($gift, 'status', [OrderGiftStatus::Given], OrderGiftStatus::TakenBack) && $gift->kind === GiftKind::Wallet) {
                    $back = Money::add($back, $gift->amount ?? '0');
                }
            }
            GiftGiving::close($order);

            return $back;
        });
    }

    /**
     * What the order's refund took back, for its notice: the wallet credit as one sum, the codes and the free services each
     * (the days, traffic and devices went with the service the notice names) — but a free service refunded by itself
     * before, which its own notice said.
     */
    public static function taken(Order $order): GiftsTakenBack
    {
        $gifts = OrderGift::query()->where('order_id', $order->id)->where('status', OrderGiftStatus::TakenBack->value)->orderBy('id')->get();
        $money = Money::normalize(0);
        foreach ($gifts->where('kind', GiftKind::Wallet) as $gift) {
            $money = Money::add($money, $gift->amount ?? '0');
        }
        $services = array_values($gifts->where('kind', GiftKind::Service)->pluck('gift_order_id')->filter()->all());
        $withIt = $services === [] ? [] : array_map(intval(...), Payment::query()->whereIn('order_id', $services)->where('note', sprintf(RefundedDeliveries::GIFT_NOTE, $order->id))->pluck('order_id')->all());

        return new GiftsTakenBack($money, array_values($gifts->filter(static fn(OrderGift $gift): bool => $gift->kind === GiftKind::Code
            || ($gift->kind === GiftKind::Service && in_array($gift->gift_order_id, $withIt, true)))->all()));
    }

    /**
     * The ids of the order's gifts whose free service stands.
     *
     * @return list<int>
     */
    private function standingServices(Order $order): array
    {
        return array_values(array_map(static fn(GiftBack $item): int => $item->gift->id, array_filter($this->quote($order)->services(), static fn(GiftBack $item): bool => $item->stands !== null)));
    }

    /**
     * Which of the services an order with a price was paid for and not refunded since — a renewal or an extra: a free
     * service's own order has none.
     *
     * @param list<int> $services
     * @return list<int>
     */
    private static function paidFor(array $services): array
    {
        return $services === [] ? [] : array_values(array_unique(array_map(intval(...), Order::query()
            ->whereIn('subscription_id', $services)
            ->whereIn('status', Order::KEPT)
            ->where('amount', '>', 0)
            ->pluck('subscription_id')
            ->all())));
    }
}
