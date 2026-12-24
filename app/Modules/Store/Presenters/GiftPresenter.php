<?php

declare(strict_types=1);

namespace App\Modules\Store\Presenters;

use App\Modules\Discounts\Services\DiscountForm;
use App\Modules\Rewards\DTO\EarlyGifts;
use App\Modules\Rewards\DTO\GiftDeal;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Support\Prices\CustomerPriceStyle;
use Illuminate\Support\Carbon;

/**
 * «هدیه همراه خرید» as the website and the mini app show it before anything is ordered: what an order made now would be
 * promised (Rewards\DTO\GiftPromise), offer by offer, each gift structured and in words — Toman in the style the Store API
 * answers its customer in (CustomerPriceStyle). What an order was promised is OrderPresenter's to say.
 */
final class GiftPresenter
{
    /**
     * A promise with its key (GiftPromise::key()), which the order that shows it sends back as `expected_gifts`.
     *
     * @return array{gifts: list<array<string, mixed>>, gifts_key: string}
     */
    public static function promise(GiftPromise $promise): array
    {
        return ['gifts' => self::gifts([$promise]), 'gifts_key' => $promise->key()];
    }

    /**
     * promise() for a renewal of the service.
     *
     * @return array{gifts: list<array<string, mixed>>, gifts_key: string}
     */
    public static function renewal(Subscription $subscription, GiftPromise $promise): array
    {
        return self::renewals($subscription, [$promise])[0];
    }

    /**
     * renewal() on each plan the service may be renewed on (GiftPromises::renewals()), by plan id: an offer for early
     * renewals («تمدید زودهنگام») says until when the renewal is early enough for it (`renew_by`) — those read once for
     * all the plans.
     *
     * @template K of array-key
     * @param array<K, GiftPromise> $promises
     * @return array<K, array{gifts: list<array<string, mixed>>, gifts_key: string}>
     */
    public static function renewals(Subscription $subscription, array $promises): array
    {
        $offers = array_unique(array_merge(...array_map(static fn(GiftPromise $promise): array => array_map(static fn(GiftDeal $deal): int => $deal->offerId, $promise->deals), array_values($promises))));
        $end = $offers === [] ? null : CustomerRenewal::periodInUseEnd($subscription);
        $renewBy = $end === null ? [] : GiftOffer::query()->whereKey($offers)->whereNotNull('early_days')->pluck('early_days', 'id')
            ->map(static fn(int $days): Carbon => $end->copy()->subDays($days))->all();

        return array_map(static fn(GiftPromise $promise): array => ['gifts' => self::gifts([$promise], $renewBy), 'gifts_key' => $promise->key()], $promises);
    }

    /**
     * The gifts a service's page tells of renewing it early (EarlyRenewals), each until the moment that brings them all.
     *
     * @return list<array<string, mixed>>
     */
    public static function early(EarlyGifts $early): array
    {
        return self::gifts([$early->promise], array_fill_keys(array_map(static fn(GiftDeal $deal): int => $deal->offerId, $early->promise->deals), $early->until));
    }

    /**
     * What a plan promises before its server is picked: the gifts of every server it may be picked on, each naming those
     * that give it (`location_ids`) when not all do; and the key, null while the servers' promises are not one.
     *
     * @param array<int, GiftPromise> $promises By server id, in the plan's order (GiftPromises::browse())
     * @return array{gifts: list<array<string, mixed>>, gifts_key: string|null}
     */
    public static function plan(array $promises): array
    {
        $keys = array_unique(array_map(static fn(GiftPromise $promise): string => $promise->key(), $promises));

        return ['gifts' => self::gifts($promises), 'gifts_key' => count($keys) === 1 ? array_values($keys)[0] : null];
    }

    /**
     * The offers of the promises together, in the shop's order, each with every gift any of them has. Of a choice, the
     * gift `picked` is the one given as things are — the first, while nobody picked —; a server that gives not that one
     * gives the first of those it does.
     *
     * @param array<int, GiftPromise> $promises By server id
     * @param array<int, Carbon> $renewBy Until when a renewal gets an offer for early ones, by offer id
     * @return list<array<string, mixed>>
     */
    public static function gifts(array $promises, array $renewBy = []): array
    {
        $offers = self::woven(array_map(static fn(GiftPromise $promise): array => $promise->deals, $promises), static fn(GiftDeal $one, GiftDeal $other): bool => $one->offerId === $other->offerId);

        return array_map(static function (array $offer) use ($promises, $renewBy): array {
            $deal = $offer['item'];
            $lines = self::woven(array_map(static fn(GiftDeal $each): array => $each->lines, $offer['by']), static fn(GiftLine $one, GiftLine $other): bool => $one == $other);
            $picks = array_map(static fn(GiftDeal $each): ?int => $each->picked, $offer['by']);
            $picked = null;
            foreach ($lines as $i => $line) {
                $picked ??= $line['item']->itemId !== null && in_array($line['item']->itemId, $picks, true) ? $i : null;
            }

            return [
                'offer_id' => $deal->offerId,
                'name' => $deal->name,
                'mode' => $deal->mode->value,
                'first_purchase' => $deal->firstOnly,
                'ends_at' => DiscountForm::moment($deal->endsAt),
                'renew_by' => DiscountForm::moment($renewBy[$deal->offerId] ?? null),
                'gifts' => array_map(static fn(int $i, array $line): array => self::line(
                    $line['item'],
                    $i === $picked,
                    count($line['by']) === count($promises) ? null : array_keys($line['by']),
                ), array_keys($lines), $lines),
            ];
        }, $offers);
    }

    /**
     * One gift: `picked`, of a choice, when it is the one given; `$locationIds` the servers that give it, null for all.
     *
     * @param list<int>|null $locationIds
     * @return array<string, mixed>
     */
    private static function line(GiftLine $line, bool $picked, ?array $locationIds): array
    {
        return [
            'id' => $line->itemId,
            'kind' => $line->kind->value,
            'amount' => $line->apiAmount(),
            'traffic_gb' => $line->gb(),
            'percent' => $line->percent,
            'max_amount' => $line->maxAmount,
            'plan_name' => $line->planName,
            'code_days' => $line->codeDays,
            'for_friend' => $line->codeForFriend,
            'words' => $line->words(CustomerPriceStyle::orCanonical()),
            'picked' => $picked,
            'location_ids' => $locationIds,
        ];
    }

    /**
     * Lists of one order made one, nothing twice (`$same`), each thing where its own list has it among the others, and —
     * by the lists' keys — which of them have it, as they do.
     *
     * @template T
     * @param array<int, list<T>> $lists
     * @param \Closure(T, T): bool $same
     * @return list<array{item: T, by: array<int, T>}>
     */
    private static function woven(array $lists, \Closure $same): array
    {
        $all = [];
        foreach ($lists as $key => $list) {
            $at = 0;
            foreach ($list as $item) {
                $found = null;
                foreach ($all as $i => $each) {
                    if ($same($each['item'], $item)) {
                        $found = $i;
                        break;
                    }
                }
                if ($found === null) {
                    $all = [...array_slice($all, 0, $at), ['item' => $item, 'by' => [$key => $item]], ...array_slice($all, $at)];
                    $at++;
                } else {
                    $all[$found]['by'][$key] = $item;
                    $at = $found + 1;
                }
            }
        }

        return $all;
    }
}
