<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Core\Database\Page;
use App\Core\Database\PageRequest;
use App\Modules\Discounts\Enums\DiscountSource;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderDirectory;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserDirectory;
use App\Support\LocalTime;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Carbon;

/**
 * What the shop's gifts («هدیه همراه خرید») came to: the orders that got them and what those kept, what the gifts cost
 * where that is known in Toman, and how often each was given, picked or drawn (summary()); and the gifts themselves, one
 * by one (given()). A gift counts from when it was given, and no longer once a refund took it back.
 */
final class GiftReport
{
    /** The spans the report is read for, in days up to today on the shop's calendar; anything else asked is DEFAULT_RANGE. */
    public const RANGES = ['7' => 7, '30' => 30, '90' => 90];
    public const ALL = 'all';
    private const DEFAULT_RANGE = '30';

    /** given()'s `status` that is no status of its own: given up on after days of trying, for support to give again (waiting()). */
    public const FAILED = 'failed';

    /**
     * @param string $range One of RANGES, or ALL
     * @return array<string, mixed>
     */
    public function summary(string $range): array
    {
        $range = $range === self::ALL || isset(self::RANGES[$range]) ? $range : self::DEFAULT_RANGE;
        $since = $range === self::ALL ? null : LocalTime::midnight(days: 1 - self::RANGES[$range]);

        [$orders, $sales] = $this->sold($since);
        $offers = $this->offers($since);
        $totals = $this->totals($since);
        $codes = Money::normalize(array_reduce($offers, static fn(string $sum, array $offer): string => Money::add($sum, $offer['code_cost']), '0'));
        $wallet = $totals[GiftKind::Wallet->value]['worth'] ?? Money::normalize(0);
        $services = $totals[GiftKind::Service->value]['worth'] ?? Money::normalize(0);

        return [
            'range' => $range,
            'from' => $since === null ? null : LocalTime::of($since)->format('Y-m-d'),
            'orders' => $orders,
            'sales' => $sales,
            'cost' => Money::add(Money::add($wallet, $services), $codes),
            'wallet_cost' => $wallet,
            'service_cost' => $services,
            'code_cost' => $codes,
            'traffic_gb' => round(($totals[GiftKind::Traffic->value]['bytes'] ?? 0) / Traffic::GIGABYTE, 2),
            'days' => $totals[GiftKind::Days->value]['count'] ?? 0,
            'devices' => $totals[GiftKind::Devices->value]['count'] ?? 0,
            'failed' => self::waiting(OrderGift::query())->count(),
            'offers' => $this->presentOffers($offers),
        ];
    }

    /**
     * The gifts of orders, newest first, each with its order and customer: an offer's (`offer`), of a kind, in a status —
     * FAILED too; none asked: every one whose order's delivery began —, one customer's (`user`), searched by order number
     * and customer.
     */
    public function given(PageRequest $list): Page
    {
        $query = OrderGift::query();
        $status = $list->enum('status', OrderGiftStatus::class);
        match (true) {
            $list->text('status') === self::FAILED => self::waiting($query),
            // An order dropped unpaid keeps the rows of what it was promised: nobody waits for those.
            $status === OrderGiftStatus::Promised => $query->where('status', $status)
                ->whereIn('order_id', Order::query()->select('id')->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Refunded])),
            $status !== null => $query->where('status', $status),
            default => $query->where('status', '!=', OrderGiftStatus::Promised),
        };
        $offer = $list->id('offer');
        if ($offer !== null) {
            $query->where('gift_offer_id', $offer);
        }
        $kind = $list->enum('kind', GiftKind::class);
        if ($kind !== null) {
            $query->where('kind', $kind);
        }
        $user = $list->id('user');
        if ($user !== null) {
            $query->whereIn('order_id', Order::query()->select('id')->where('user_id', $user));
        }
        $list->search($query, static function (Builder $query, string $term, ?int $number): void {
            $orders = Page::matches(Order::query()->select('id')->whereIn('user_id', User::idsMatching($term)));
            $query->where(static function (Builder $query) use ($orders, $number): void {
                $query->whereIn('order_id', $orders);
                if ($number !== null) {
                    $query->orWhere('order_id', $number);
                }
            });
        }, 'order_id');

        return Page::fetch($query->with(['order.user', 'discountCode'])->orderByDesc('id'), $list, self::presentGiven(...));
    }

    /**
     * Of `$gifts`, those that wait for support: given up on after days of trying, while support can still give them
     * (GiftGiving::mayGive()) — a kind given after the delivery, its order still delivered and nothing of it paid back.
     * The rest stays among the void ones.
     *
     * @param Builder<OrderGift> $gifts
     * @return Builder<OrderGift>
     */
    private static function waiting(Builder $gifts): Builder
    {
        return $gifts->where('status', OrderGiftStatus::Void)
            ->where('reason', GiftVoid::Failed)
            ->whereIn('kind', GiftGiving::KINDS)
            ->whereIn('order_id', Order::query()->select('id')->where('status', OrderStatus::Fulfilled)->whereNull('refunded_amount'));
    }

    /** @return array<string, mixed> */
    private static function presentGiven(OrderGift $gift): array
    {
        $order = $gift->order;

        return [
            'gift' => OrderDirectory::gift($gift, $order),
            'order' => ['id' => $order->id, 'type' => $order->type->value, 'status' => $order->status->value, 'amount' => $order->amount],
            'customer' => UserDirectory::presentRef($order->user),
            'created_at' => $gift->created_at?->toIso8601String(),
        ];
    }

    /**
     * The gifts given since `$since` (null: ever) and not taken back, through (bot_id, status, given_at).
     *
     * @return Builder<OrderGift>
     */
    private static function rows(?Carbon $since): Builder
    {
        $query = OrderGift::query()->where('order_gifts.status', OrderGiftStatus::Given);
        if ($since !== null) {
            $query->where('order_gifts.given_at', '>=', $since);
        }

        return $query;
    }

    /**
     * How many orders got gifts, each once, and what they kept in all — a refunded or cancelled one nothing.
     *
     * @return array{int, numeric-string}
     */
    private function sold(?Carbon $since): array
    {
        $orders = Order::query()->whereIn('id', self::rows($since)->select('order_id'));
        $count = (clone $orders)->count();
        $kept = $orders->whereIn('status', Order::KEPT);
        [, $sales] = Page::tally($kept, new Expression(Order::keptAmount($kept->getQuery()->getGrammar(), 'orders')));

        return [$count, $sales];
    }

    /**
     * What was given in all, by kind: the Toman it cost, the traffic, and the days or devices.
     *
     * @return array<string, array{worth: numeric-string, bytes: int, count: int}>
     */
    private function totals(?Carbon $since): array
    {
        $totals = [];
        $rows = self::rows($since)->toBase()
            ->select('kind')
            ->selectRaw('SUM(worth) AS worth, SUM(bytes) AS bytes, SUM(amount) AS amount')
            ->groupBy('kind')
            ->get();
        foreach ($rows as $row) {
            $totals[(string) $row->kind] = ['worth' => self::money($row->worth), 'bytes' => (int) $row->bytes, 'count' => (int) $row->amount];
        }

        return $totals;
    }

    /**
     * What each offer gave, the most orders first: an offer's rows whatever it was named as each was promised, and a
     * deleted one's by the name it had.
     *
     * @return list<array{id: int|null, name: string, mode: string, orders: int, sales: numeric-string, worth: numeric-string, code_cost: numeric-string, items: array<string, array{item: int|null, kind: string, given: int, orders: int}>}>
     */
    private function offers(?Carbon $since): array
    {
        $offers = [];
        // Rows of one offer in groups of (offer, name, mode): an order's rows of it all share those, so each order is in
        // one group and the groups add up.
        $keyOf = static fn(\stdClass $row): string => $row->gift_offer_id !== null ? "#{$row->gift_offer_id}" : "{$row->mode}:{$row->offer_name}";
        $groups = ['order_gifts.gift_offer_id', 'order_gifts.offer_name', 'order_gifts.mode'];

        foreach ($this->soldByOffer($since) as $row) {
            $offer = $offers[$keyOf($row)] ?? [
                'id' => $row->gift_offer_id === null ? null : (int) $row->gift_offer_id,
                'name' => (string) $row->offer_name,
                'mode' => (string) $row->mode,
                'orders' => 0,
                'sales' => Money::normalize(0),
                'worth' => Money::normalize(0),
                'code_cost' => Money::normalize(0),
                'items' => [],
            ];
            $offer['orders'] += (int) $row->orders;
            $offer['sales'] = Money::add($offer['sales'], self::money($row->sales));
            $offers[$keyOf($row)] = $offer;
        }

        $gifts = self::rows($since)->toBase()
            ->select([...$groups, 'order_gifts.gift_item_id', 'order_gifts.kind'])
            ->selectRaw('COUNT(*) AS given, COUNT(DISTINCT order_id) AS orders, SUM(worth) AS worth')
            ->groupBy([...$groups, 'order_gifts.gift_item_id', 'order_gifts.kind'])
            ->get();
        foreach ($gifts as $row) {
            $key = $keyOf($row);
            if (!isset($offers[$key])) {
                continue;
            }
            $offers[$key]['worth'] = Money::add($offers[$key]['worth'], self::money($row->worth));
            $item = $row->gift_item_id === null ? null : (int) $row->gift_item_id;
            $sum = $offers[$key]['items']["{$item}:{$row->kind}"] ?? ['given' => 0, 'orders' => 0];
            $offers[$key]['items']["{$item}:{$row->kind}"] = ['item' => $item, 'kind' => (string) $row->kind, 'given' => $sum['given'] + (int) $row->given, 'orders' => $sum['orders'] + (int) $row->orders];
        }

        foreach ($this->codesByOffer($since) as $row) {
            $key = $keyOf($row);
            if (isset($offers[$key])) {
                $offers[$key]['code_cost'] = Money::add($offers[$key]['code_cost'], self::money($row->taken));
            }
        }
        $offers = array_values($offers);
        usort($offers, static fn(array $a, array $b): int => [$b['orders'], $b['id'] ?? 0] <=> [$a['orders'], $a['id'] ?? 0]);

        return $offers;
    }

    /**
     * How many orders each group of an offer's rows is of, each once, and what they kept.
     *
     * @return iterable<\stdClass>
     */
    private function soldByOffer(?Carbon $since): iterable
    {
        // Each order once an offer, however many of its gifts it got: their amounts add up only then.
        $each = self::rows($since)->select(['order_id', 'gift_offer_id', 'offer_name', 'mode'])->distinct();
        $query = Order::query()->joinSub($each, 'got', 'got.order_id', '=', 'orders.id');
        $grammar = $query->getQuery()->getGrammar();
        $kept = implode(', ', array_fill(0, count(Order::KEPT), '?'));

        return $query->toBase()
            ->select(['got.gift_offer_id', 'got.offer_name', 'got.mode'])
            ->selectRaw("COUNT(*) AS orders, SUM(CASE WHEN {$grammar->wrap('orders.status')} IN ({$kept}) THEN " . Order::keptAmount($grammar, 'orders') . ' ELSE 0 END) AS sales', Order::KEPT)
            ->groupBy(['got.gift_offer_id', 'got.offer_name', 'got.mode'])
            ->get();
    }

    /**
     * What the codes each offer gave took off the orders they were used on, those paid and not given back: a code's own
     * line of `orders.discounts` — the last of the two an order can have (DTO\DiscountLine; an automatic one goes first).
     *
     * @return iterable<\stdClass>
     */
    private function codesByOffer(?Carbon $since): iterable
    {
        $query = self::rows($since)
            ->where('order_gifts.kind', GiftKind::Code)
            ->join('orders as used', 'used.discount_code_id', '=', 'order_gifts.discount_code_id')
            ->whereIn('used.status', Order::KEPT);
        $grammar = $query->getQuery()->getGrammar();
        $taken = '';
        foreach ([1, 0] as $line) {
            $taken .= " WHEN {$grammar->wrap("used.discounts->[{$line}]->source")} = ? THEN CAST({$grammar->wrap("used.discounts->[{$line}]->amount")} AS DECIMAL(14, 2))";
        }

        return $query->toBase()
            ->select(['order_gifts.gift_offer_id', 'order_gifts.offer_name', 'order_gifts.mode'])
            ->selectRaw("SUM(CASE{$taken} ELSE 0 END) AS taken", [DiscountSource::Code->value, DiscountSource::Code->value])
            ->groupBy(['order_gifts.gift_offer_id', 'order_gifts.offer_name', 'order_gifts.mode'])
            ->get();
    }

    /**
     * The offers as the screen shows them: each by its name and gifts as they are now — those nobody got too, in the
     * owner's order, then what it gave of gifts it no longer has, together by kind. A gift's share is of the offer's
     * orders, each counted once however many of a kind it got.
     *
     * @param list<array{id: int|null, name: string, mode: string, orders: int, sales: numeric-string, worth: numeric-string, code_cost: numeric-string, items: array<string, array{item: int|null, kind: string, given: int, orders: int}>}> $offers
     * @return list<array<string, mixed>>
     */
    private function presentOffers(array $offers): array
    {
        $ids = array_values(array_filter(array_column($offers, 'id')));
        /** @var Collection<int, GiftOffer> $now */
        $now = $ids === [] ? new Collection() : GiftOffer::query()->with('items.plan')->whereIn('id', $ids)->get()->keyBy('id');

        return array_map(static function (array $offer) use ($now): array {
            $kept = $offer['id'] === null ? null : $now->get($offer['id']);
            $share = static fn(int $orders): float => $offer['orders'] === 0 ? 0.0 : round(min($orders, $offer['orders']) * 100 / $offer['orders'], 1);
            $left = $offer['items'];
            $items = [];
            foreach ($kept->items ?? [] as $item) {
                $key = "{$item->id}:{$item->kind->value}";
                $got = $left[$key] ?? ['given' => 0, 'orders' => 0];
                unset($left[$key]);
                $items[] = ['item_id' => $item->id, 'kind' => $item->kind->value, 'words' => GiftOffers::words($item), 'given' => $got['given'], 'share' => $share($got['orders'])];
            }
            foreach (GiftKind::cases() as $kind) {
                $gone = array_filter($left, static fn(array $item): bool => $item['kind'] === $kind->value);
                if ($gone !== []) {
                    $items[] = ['item_id' => null, 'kind' => $kind->value, 'words' => $kind->label(), 'given' => array_sum(array_column($gone, 'given')), 'share' => $share(array_sum(array_column($gone, 'orders')))];
                }
            }

            return [
                'offer_id' => $offer['id'],
                'name' => $kept->name ?? $offer['name'],
                'mode' => $kept?->mode->value ?? GiftMode::from($offer['mode'])->value,
                'orders' => $offer['orders'],
                'sales' => $offer['sales'],
                'cost' => Money::add($offer['worth'], $offer['code_cost']),
                'given' => array_sum(array_column($offer['items'], 'given')),
                'items' => $items,
            ];
        }, $offers);
    }

    /**
     * A sum the database gave, as Money keeps it; 0 for none.
     *
     * @return numeric-string
     */
    private static function money(mixed $sum): string
    {
        return Money::normalize(is_numeric($sum) ? (string) $sum : '0');
    }
}
