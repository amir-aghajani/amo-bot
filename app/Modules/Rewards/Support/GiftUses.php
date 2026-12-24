<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Support;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;
use Illuminate\Database\Eloquent\Builder;

/**
 * How many orders take a gift offer that has a cap (GiftOffer::$max_uses, $per_user): each order it gave its gifts, or is
 * giving them, and each it is promised to while that order is neither cancelled nor refunded — once, however many of its
 * gifts it has. A customer's own unpaid orders are never counted against themselves: they may pay only one of them, and
 * the first delivered takes the use (taken()).
 */
final class GiftUses
{
    /**
     * Whether each offer still has a use for the customer (null: a visitor, whom only the cap in all may keep out), by its
     * id — a query for those with a cap in all, whose uses end at it, and one for those with the customer's alone, which
     * reads their own orders only: everybody's grow without end. None when no offer has a cap. As an order is made the
     * caller locked the offers' rows before anything was read (OrderGifts::lock()), so the uses are read as they are now, no
     * other customer's order locked.
     *
     * @param iterable<GiftOffer> $offers
     * @return array<int, bool>
     */
    public static function left(iterable $offers, ?int $userId): array
    {
        $left = [];
        $capped = [];
        foreach ($offers as $offer) {
            $left[$offer->id] = true;
            if ($offer->capped()) {
                $capped[$offer->id] = $offer;
            }
        }
        $inAll = array_keys(array_filter($capped, static fn(GiftOffer $offer): bool => $offer->max_uses !== null));
        $uses = self::uses($inAll, $userId, everyones: true);
        if ($userId !== null) {
            $uses += self::uses(array_values(array_diff(array_keys($capped), $inAll)), $userId, everyones: false);
        }
        foreach ($capped as $id => $offer) {
            [$all, $own] = $uses[$id] ?? [0, 0];
            $left[$id] = ($offer->max_uses === null || $all < $offer->max_uses) && ($offer->per_user === null || $own < $offer->per_user);
        }

        return $left;
    }

    /**
     * What each offer's uses come to for left(), by its id: in all — of the customer's own orders alone without
     * `$everyones` — and the customer's own; their unpaid orders in neither.
     *
     * @param list<int> $offerIds
     * @return array<int, array{int, int}>
     */
    private static function uses(array $offerIds, ?int $userId, bool $everyones): array
    {
        if ($offerIds === []) {
            return [];
        }
        $query = self::live($offerIds)
            ->when(!$everyones, static fn(Builder $gift) => $gift->where('orders.user_id', $userId))
            ->where(static fn(Builder $gift) => $gift
                ->where('order_gifts.status', '!=', OrderGiftStatus::Promised->value)
                ->orWhere('orders.status', '!=', OrderStatus::Pending->value)
                ->orWhere('orders.user_id', '!=', $userId ?? 0))
            ->groupBy('order_gifts.gift_offer_id')
            ->toBase();
        [$offerId, $order, $user] = array_map($query->getGrammar()->wrap(...), ['order_gifts.gift_offer_id', 'order_gifts.order_id', 'orders.user_id']);
        $uses = [];
        foreach ($query->selectRaw("{$offerId} AS offer_id, COUNT(DISTINCT {$order}) AS in_all, COUNT(DISTINCT CASE WHEN {$user} = ? THEN {$order} END) AS own", [$userId ?? 0])->get() as $row) {
            $uses[(int) $row->offer_id] = [(int) $row->in_all, (int) $row->own];
        }

        return $uses;
    }

    /**
     * Whether the offer's last use went to another order of the same customer before `$order`'s delivery began: only their
     * own unpaid orders were left out of the count as this one was made. A customer's orders take their uses in the turns
     * they were promised them, whichever of theirs is paid first: after `$own` of them the next goes by the turn of the
     * order after as many, and is there while those — with, of each other customer, what they took or what they were
     * promised before that turn — are fewer than the cap. So the cap is never passed, nobody loses a use to one promised
     * later, and a cap lowered since takes nothing from an order whose customer had no other. The offer's row is locked
     * by the caller before anything was read, so the uses are read as they are now.
     */
    public static function taken(GiftOffer $offer, Order $order): bool
    {
        if (!$offer->capped()) {
            return false;
        }
        $query = self::live([$offer->id])->where('orders.user_id', $order->user_id)->groupBy('order_gifts.order_id')->toBase();
        [$gift, $status, $orderId] = array_map($query->getGrammar()->wrap(...), ['order_gifts.id', 'order_gifts.status', 'order_gifts.order_id']);
        $promised = OrderGiftStatus::Promised->value;
        $theirs = $query->selectRaw("{$orderId} AS order_id, MIN({$gift}) AS turn, MAX(CASE WHEN {$status} = ? THEN 0 ELSE 1 END) AS took", [$promised])->orderBy('turn')->get();
        $own = $theirs->filter(static fn(\stdClass $row): bool => (int) $row->took === 1 && (int) $row->order_id !== $order->id)->count();
        if ($own === 0) {
            return false;
        }
        if ($offer->per_user !== null && $own >= $offer->per_user) {
            return true;
        }
        if ($offer->max_uses === null) {
            return false;
        }
        $others = self::live([$offer->id])
            ->where('orders.user_id', '!=', $order->user_id)
            ->groupBy('orders.user_id')
            ->toBase()
            ->selectRaw("COUNT(DISTINCT CASE WHEN {$status} <> ? THEN {$orderId} END) AS took, COUNT(DISTINCT CASE WHEN {$gift} < ? THEN {$orderId} END) AS sooner", [$promised, (int) $theirs[$own]->turn])
            ->get();

        return $own + $others->sum(static fn(\stdClass $row): int => max((int) $row->took, (int) $row->sooner)) >= $offer->max_uses;
    }

    /**
     * How many orders take each offer, with a cap or not, by its id (none: left out) — for its owner to read.
     *
     * @param list<int> $offerIds
     * @return array<int, int>
     */
    public static function counts(array $offerIds): array
    {
        if ($offerIds === []) {
            return [];
        }
        $query = self::live($offerIds)->groupBy('order_gifts.gift_offer_id')->toBase();
        [$offerId, $order] = array_map($query->getGrammar()->wrap(...), ['order_gifts.gift_offer_id', 'order_gifts.order_id']);
        $uses = [];
        foreach ($query->selectRaw("{$offerId} AS offer_id, COUNT(DISTINCT {$order}) AS uses")->get() as $row) {
            $uses[(int) $row->offer_id] = (int) $row->uses;
        }

        return $uses;
    }

    /**
     * The gifts that hold a use of the offers: given or being given, or promised to an order neither cancelled nor
     * refunded.
     *
     * @param list<int> $offerIds
     * @return Builder<OrderGift>
     */
    private static function live(array $offerIds): Builder
    {
        return OrderGift::query()
            ->join('orders', 'orders.id', '=', 'order_gifts.order_id')
            ->whereIn('order_gifts.gift_offer_id', $offerIds)
            ->where(static fn(Builder $gift) => $gift
                ->whereIn('order_gifts.status', [OrderGiftStatus::Due->value, OrderGiftStatus::Given->value])
                ->orWhere(static fn(Builder $promised) => $promised
                    ->where('order_gifts.status', OrderGiftStatus::Promised->value)
                    ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::Refunded->value])));
    }
}
