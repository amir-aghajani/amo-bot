<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Core\Database\Ledger;
use App\Core\Exceptions\ValidationException;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftDeal;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Exceptions\GiftsChangedException;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Support\GiftRoom;
use App\Modules\Rewards\Support\GiftUses;
use App\Modules\Rewards\Support\WeightedDraw;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;

/**
 * The gifts an order keeps, from the checkout that showed them to its delivery (Models\OrderGift): what it was promised is
 * written with it (keep()); as its delivery begins each is judged and a lucky box drawn, once (decide()), so the service
 * is made with them in one panel call (Order::givenPackage()) and a delivery tried again gives the very same, but what no
 * longer fits; those that go into the service's terms are given with it (onDelivered()). The others are given after it
 * (Services\GiftGiving). A gift never fails its order: one that cannot be given is void, with its reason.
 */
final class OrderGifts
{
    /** A gift picked that the checkout does not offer, and two of one offer. */
    public const NOT_OFFERED = 'هدیه انتخاب‌شده برای این سفارش نیست؛ یکی از هدیه‌های همین صفحه را انتخاب کنید.';
    public const ONE_OF_EACH = 'از این هدیه‌ها فقط یکی را می‌شود انتخاب کرد.';

    /** The longest `orders.gift_picks` holds. */
    private const PICKS_MAX = 191;

    /** What tells two promised gifts apart. */
    private const PROMISED = ['gift_offer_id', 'gift_item_id', 'offer_name', 'mode', 'kind', 'amount', 'bytes', 'percent', 'max_amount', 'plan_id', 'plan_name', 'code_days', 'code_for_friend', 'options', 'capped', 'first_only', 'worth'];

    public function __construct(
        private readonly GiftPromises $promises,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The first statement of a transaction that keeps gifts (keep()), before it reads or locks anything: the rows of the
     * offers with a cap it may take, by id; no query when there are none. Every order takes its uses under that lock, so
     * under MySQL's repeatable read too what is read after it is as the last one left it.
     *
     * @param list<int> $capped
     */
    public static function lock(array $capped): void
    {
        if ($capped !== []) {
            GiftOffer::query()->whereKey($capped)->orderBy('id')->lockForUpdate()->pluck('id');
        }
    }

    /**
     * Keep what the order is promised, in the transaction that makes it or finds it open — safe to run again as that one
     * is tried again on a deadlock. An open order found takes what its latest checkout showed: its gifts are written anew
     * only when they are others. The use of an offer with a cap is taken here: its row locked first of all (lock()), its
     * uses counted as they are now (GiftUses). An offer used up or deleted in that moment is left out quietly for a
     * checkout that showed no gifts (`$ask->seen` null), and refused to one that did, as is any promise other than the one
     * it showed. What was promised is kept by its key too (`gifts_key`, null for nothing): a request made again with its
     * Idempotency-Key is held to it (OrderService::sameGifts()).
     *
     * @throws GiftsChangedException
     * @throws ValidationException 422 on `gift_picks`: not a gift of an offer that lets the customer choose, or two of one
     */
    public function keep(Order $order, GiftPromise $promise, GiftAsk $ask): void
    {
        if ($ask->seen !== null && $ask->seen !== $promise->key()) {
            throw new GiftsChangedException();
        }
        self::judgePicks($promise, $ask);
        $held = new GiftPromise(self::held($promise, (int) $order->user_id, strict: $ask->seen !== null));
        $gifts = self::rows($held->deals);
        $its = ['gift_picks' => $ask->text(), 'gifts_key' => $held->isEmpty() ? null : $held->key()];
        // An order just made has neither: Eloquent would write the two nulls of one without gifts.
        if ([$order->gift_picks, $order->gifts_key] !== array_values($its)) {
            $order->forceFill($its)->save();
        }
        $kept = $order->wasRecentlyCreated ? new Collection() : $order->gifts()->get();
        if (!self::same($kept, $gifts)) {
            // Not asked of an order without any: under MySQL a delete that finds nothing holds up others' new gifts.
            if ($kept->isNotEmpty()) {
                $order->gifts()->delete();
            }
            foreach ($gifts as $gift) {
                $gift->forceFill(['order_id' => $order->id, 'bot_id' => $order->bot_id])->save();
            }
        }
        $order->unsetRelation('gifts');
    }

    /**
     * Judge what the order was promised as its delivery begins, before its panel is asked, in one transaction: a gift for
     * a first purchase only while no other of theirs was paid before it, one of an offer with a cap while another order of
     * theirs did not take its last use, days, traffic and devices while the service can still be made with them; a lucky
     * box is drawn here among what can be given now, once and for all. Each is due from now on, or void with its reason.
     * A delivery tried again judges only the days, traffic and devices due once more: what no longer fits is void, and the
     * order goes with what was paid for — while a try before it may stand (mayStand()) they stay as they are. Nothing is
     * judged while an agent's traffic does not cover the order itself: it is not delivered now, and is judged when it is.
     * An error here is logged and voids the gifts not judged: it never stops the delivery.
     */
    public function decide(Order $order): void
    {
        if (!self::mayHave($order) || !$order->load('gifts')->gifts->contains(self::toJudge(...)) || self::mayStand($order)) {
            return;
        }
        try {
            CurrentBot::run($order->shop(), fn() => $this->db->transaction(fn() => $this->judge($order), Ledger::ATTEMPTS));
        } catch (\Throwable $e) {
            $this->logger->error('The gifts of order {id} could not be judged and are not given: {message}', ['id' => $order->id, 'message' => $e->getMessage(), 'exception' => $e]);
            $this->db->transaction(static fn(): int => OrderGift::query()->whereKey($order->gifts()->pluck('id')->all())->where('status', OrderGiftStatus::Promised->value)
                ->update(['status' => OrderGiftStatus::Void->value, 'reason' => GiftVoid::Failed->value]), Ledger::ATTEMPTS);
        }
        $order->load('gifts');
    }

    /**
     * The order is delivered, in the transaction that writes what it delivered: the days, traffic and devices the service
     * was made with are given. One not judged before it (the agent's traffic came in just as it was drawn) counts as
     * judged now — but a lucky box, which was not drawn into the service. The rows are read again: that transaction may be
     * tried again, and what its first try held in memory was rolled back.
     */
    public function onDelivered(Order $order): void
    {
        if (!self::mayHave($order) || $order->loadMissing('gifts')->gifts->isEmpty()) {
            return;
        }
        foreach ($order->gifts()->whereIn('status', [OrderGiftStatus::Promised->value, OrderGiftStatus::Due->value])->get() as $gift) {
            $gift->forceFill(match (true) {
                $gift->kind === null => self::void(GiftVoid::Failed),
                $gift->kind->onTerms() => ['status' => OrderGiftStatus::Given, 'given_at' => now()],
                default => ['status' => OrderGiftStatus::Due],
            })->save();
        }
        $order->unsetRelation('gifts');
    }

    /** The order is closed without its delivery (OrderService): what it was promised, or was to be given, is void. */
    public function closed(Order $order): void
    {
        $order->gifts()
            ->whereIn('status', [OrderGiftStatus::Promised->value, OrderGiftStatus::Due->value])
            ->update(['status' => OrderGiftStatus::Void->value, 'reason' => GiftVoid::Closed->value]);
        $order->unsetRelation('gifts');
    }

    /** Whether an order of its kind is promised gifts at all: a plan's purchase or renewal, not one given free. */
    public static function mayHave(Order $order): bool
    {
        return $order->plan_id !== null && ($order->type === OrderType::Purchase || $order->type === OrderType::Renewal) && $order->pricing !== OrderPricing::Gift;
    }

    /** Whether decide() judges the gift: promised still, or days, traffic and devices due. */
    private static function toJudge(OrderGift $gift): bool
    {
        return $gift->status === OrderGiftStatus::Promised || ($gift->status === OrderGiftStatus::Due && $gift->kind?->onTerms() === true);
    }

    /**
     * Whether a try before this one may have delivered the order with its gifts as they are: a renewal its panel was sent
     * and did not refuse, or a purchase whose client may be on its panel (`orders.sending`: recorded as it was sent once
     * the panel is found holding it), or in an agent's shop one whose traffic is still out of the pool, its process dead.
     */
    private static function mayStand(Order $order): bool
    {
        return ($order->sending !== null && !isset($order->sending['refused'])) || (!$order->shop()->isMain() && TrafficPool::drew($order));
    }

    /**
     * Refuse a pick that is no gift of an offer that lets the customer choose, and a second one of the same offer. From a
     * checkout that showed no gifts, one that merely left its offer since — still the shop's — is no matter: the first of
     * what the offer has now is given.
     *
     * @throws ValidationException
     */
    private static function judgePicks(GiftPromise $promise, GiftAsk $ask): void
    {
        $offerOf = [];
        foreach ($promise->deals as $deal) {
            foreach ($deal->mode === GiftMode::Choice ? $deal->lines : [] as $line) {
                $offerOf[(int) $line->itemId] = $deal->offerId;
            }
        }
        $unknown = array_values(array_filter($ask->picks, static fn(int $pick): bool => !isset($offerOf[$pick])));
        $offers = array_intersect_key($offerOf, array_flip($ask->picks));
        if (count($offers) !== count(array_unique($offers))) {
            throw ValidationException::on('gift_picks', self::ONE_OF_EACH);
        }
        $strange = $unknown !== [] && ($ask->seen !== null || GiftItem::query()->whereKey($unknown)->whereHas('offer')->count() !== count($unknown));
        if ($strange || strlen((string) $ask->text()) > self::PICKS_MAX) {
            throw ValidationException::on('gift_picks', self::NOT_OFFERED);
        }
    }

    /**
     * The promise's offers that still hold as the order is written, their rows locked by id — one with a cap for the
     * order alone, so two orders never both take its last use; any other only from being deleted meanwhile, with its gifts
     * and the plans they give.
     *
     * @return list<GiftDeal>
     * @throws GiftsChangedException when one no longer does and `$strict`
     */
    private static function held(GiftPromise $promise, int $userId, bool $strict): array
    {
        if ($promise->isEmpty()) {
            return [];
        }
        $offers = new Collection();
        foreach ([true, false] as $capped) {
            $ids = $promise->offerIds($capped);
            if ($ids !== []) {
                $rows = GiftOffer::query()->whereKey($ids)->orderBy('id');
                $offers = $offers->concat(($capped ? $rows->lockForUpdate() : $rows->sharedLock())->get());
            }
        }
        $left = GiftUses::left($offers, $userId);
        $planIds = [];
        foreach ($promise->deals as $deal) {
            foreach ($deal->lines as $line) {
                if ($line->planId !== null) {
                    $planIds[] = $line->planId;
                }
            }
        }
        $plans = $planIds === [] ? [] : array_flip(Plan::query()->whereKey(array_unique($planIds))->sharedLock()->pluck('id')->all());

        $held = array_values(array_filter($promise->deals, static fn(GiftDeal $deal): bool => ($left[$deal->offerId] ?? false)
            && array_filter($deal->lines, static fn(GiftLine $line): bool => $line->planId !== null && !isset($plans[$line->planId])) === []));

        return $strict && count($held) !== count($promise->deals) ? throw new GiftsChangedException() : $held;
    }

    /**
     * The gifts as the order keeps them, unsaved: one for each gift surely the order's, one for each lucky box with all it
     * may give.
     *
     * @param list<GiftDeal> $deals
     * @return list<OrderGift>
     */
    private static function rows(array $deals): array
    {
        $rows = [];
        foreach ($deals as $deal) {
            $offer = ['gift_offer_id' => $deal->offerId, 'offer_name' => $deal->name, 'mode' => $deal->mode, 'capped' => $deal->capped, 'first_only' => $deal->firstOnly];
            if ($deal->mode === GiftMode::Random) {
                $rows[] = new OrderGift($offer + ['options' => array_map(static fn(GiftLine $line): array => $line->columns() + ['weight' => $line->weight], $deal->lines)]);
            }
            foreach ($deal->certain() as $line) {
                $rows[] = new OrderGift($offer + $line->columns());
            }
        }

        return self::ofItems($rows);
    }

    /**
     * The gifts, each naming its offer's item only while that is there still: the owner may have taken it off the offer
     * since it was read, and the order keeps the gift it showed all the same.
     *
     * @param list<OrderGift> $rows
     * @return list<OrderGift>
     */
    private static function ofItems(array $rows): array
    {
        $ids = array_filter(array_map(static fn(OrderGift $row): ?int => $row->gift_item_id, $rows));
        $there = $ids === [] ? [] : GiftItem::query()->whereKey(array_unique($ids))->sharedLock()->pluck('id')->all();
        foreach ($rows as $row) {
            $row->gift_item_id = in_array($row->gift_item_id, $there, true) ? $row->gift_item_id : null;
        }

        return $rows;
    }

    /**
     * Whether the order keeps these very gifts already, none of them judged yet.
     *
     * @param Collection<int, OrderGift> $kept
     * @param list<OrderGift> $gifts
     */
    private static function same(Collection $kept, array $gifts): bool
    {
        if ($kept->count() !== count($gifts)) {
            return false;
        }
        foreach ($kept->values() as $i => $gift) {
            if ($gift->status !== OrderGiftStatus::Promised || $gift->only(self::PROMISED) != $gifts[$i]->only(self::PROMISED)) {
                return false;
            }
        }

        return true;
    }

    /**
     * decide()'s judgement, in its transaction. The offers with a cap are locked, by id, before anything is read, as they
     * are when an order is made (lock()), so their uses are read as they are now (GiftUses::taken()), no other customer's
     * order locked. Which purchase is the first was settled as each was paid (OrderService::boughtBefore()).
     */
    private function judge(Order $order): void
    {
        $capped = array_filter($order->gifts->map(static fn(OrderGift $gift): ?int => $gift->capped && $gift->status === OrderGiftStatus::Promised ? $gift->gift_offer_id : null)->all());
        $offers = $capped === [] ? new Collection() : GiftOffer::query()->whereKey(array_unique($capped))->orderBy('id')->lockForUpdate()->get();
        $room = $this->promises->room($order);
        if ($room === null || !$room->covered()) {
            return;
        }
        $gifts = $order->gifts()->lockForUpdate()->get()->filter(self::toJudge(...));
        $promised = $gifts->where('status', OrderGiftStatus::Promised);
        $used = $offers->filter(static fn(GiftOffer $offer): bool => GiftUses::taken($offer, $order))->modelKeys();
        $notFirst = $promised->contains(static fn(OrderGift $gift): bool => $gift->first_only) && OrderService::boughtBefore($order);
        foreach ($promised as $gift) {
            $reason = match (true) {
                $gift->first_only && $notFirst => GiftVoid::NotFirst,
                in_array($gift->gift_offer_id, $used, true) => GiftVoid::Used,
                default => null,
            };
            if ($reason !== null) {
                $gift->forceFill(self::void($reason))->save();
            }
        }

        // What is surely the order's takes up its room before anything is drawn: in an agent's shop the traffic of a free
        // service too, given after the order out of the same pool.
        [$boxes, $certain] = $gifts->where('status', '!=', OrderGiftStatus::Void)->partition(static fn(OrderGift $gift): bool => $gift->kind === null);
        foreach ($certain as $gift) {
            $gift->forceFill(self::certain($gift, $room))->save();
        }
        if ($boxes->isNotEmpty() && !$order->shop()->isMain()) {
            $room->setAside($certain->where('kind', GiftKind::Service)->load('plan')->sum(static fn(OrderGift $gift): int => $gift->plan?->trafficBytes() ?? 0));
        }
        foreach ($boxes as $box) {
            $box->forceFill(self::drawn($box, $room))->save();
        }
    }

    /**
     * What becomes of a gift that is surely the order's: days, traffic and devices only while the service can be made with
     * them — there is none to add to one without a limit of them —; a free service while its plan is there (its giving
     * looks for a server, for days if it must).
     *
     * @return array<string, mixed>
     */
    private static function certain(OrderGift $gift, GiftRoom $room): array
    {
        $line = $gift->line();
        if ($line === null || ($line->kind === GiftKind::Service && $line->planId === null)) {
            return self::void(GiftVoid::Gone);
        }
        if ($line->kind->onTerms()) {
            if ($room->fit($line) === null) {
                return self::void($room->needless($line) ? GiftVoid::Needless : GiftVoid::Failed);
            }
            $room->take($line);
        }

        return ['status' => OrderGiftStatus::Due];
    }

    /**
     * A lucky box's gift, drawn by weight among those it may give that can be given now, or once a server whose services
     * are frozen runs them again (GiftPromises::room()); nothing left of it, it is void.
     *
     * @return array<string, mixed>
     */
    private static function drawn(OrderGift $box, GiftRoom $room): array
    {
        $options = $box->boxLines();
        $planIds = array_filter(array_map(static fn(GiftLine $line): ?int => $line->planId, $options));
        $plans = $planIds === [] ? new Collection() : Plan::query()->whereKey(array_unique($planIds))->get()->keyBy('id');
        $lines = [];
        foreach ($options as $option) {
            $line = $room->fit($option, $plans->get((int) $option->planId));
            if ($line !== null) {
                $lines[] = $line;
            }
        }
        if ($lines === []) {
            return self::void(GiftVoid::Gone);
        }
        $line = $lines[WeightedDraw::draw(array_map(static fn(GiftLine $line): int => $line->weight, $lines))];
        $room->take($line);

        return ['status' => OrderGiftStatus::Due, 'gift_item_id' => GiftItem::query()->whereKey($line->itemId)->sharedLock()->exists() ? $line->itemId : null] + $line->columns();
    }

    /** @return array{status: OrderGiftStatus, reason: GiftVoid} */
    private static function void(GiftVoid $reason): array
    {
        return ['status' => OrderGiftStatus::Void, 'reason' => $reason];
    }
}
