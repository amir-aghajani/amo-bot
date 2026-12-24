<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Rewards\DTO\EarlyGifts;
use App\Modules\Rewards\DTO\GiftDeal;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Subscriptions\DTO\RenewalReplaces;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ServiceTerms;
use Illuminate\Support\Collection;

/**
 * «تمدید زودهنگام» told where a service is shown — the bot's screen of it and its expiry reminder, the Store API's
 * service —: the gifts renewing it now brings for being early, and until when. Judged by what the checkout and the order
 * are judged by (GiftPromises), so nothing is told that they would not give; while no such offer runs it costs one query.
 */
final class EarlyRenewals
{
    public function __construct(
        private readonly CustomerRenewal $renewals,
        private readonly GiftPromises $promises,
        private readonly OrderService $orders,
        private readonly Pricing $pricing,
    ) {}

    /** What renewing the service early brings now, in the current shop; null for nothing. */
    public function of(Subscription $subscription): ?EarlyGifts
    {
        return $this->among([$subscription])[$subscription->id];
    }

    /**
     * of() for a page of services, by id, in a few queries however many there are. A service with a plan renews on it; one
     * without is told what every plan its customer may pick brings alike — nothing while they may build its package
     * instead, which comes with no gifts. Nothing for one whose renewal is not open to its customer: a renewal of it is
     * ahead or under way, its window has not come, no plan renews it.
     *
     * @param iterable<Subscription> $subscriptions Read with their plan, server and customer
     * @param array<int, RenewalReplaces>|null $replaces By service id (CustomerRenewal::replacesFor()), when the caller read them
     * @param array<int, Plan|null>|null $plans The plan each renews on, by service id (CustomerRenewal::plansFor()), when the caller read them
     * @return array<int, EarlyGifts|null>
     */
    public function among(iterable $subscriptions, ?array $replaces = null, ?array $plans = null): array
    {
        $gifts = [];
        $days = [];
        $asked = [];
        foreach ($subscriptions as $subscription) {
            $gifts[$subscription->id] = null;
            $left = $subscription->isMetered() || $subscription->is_test ? 0 : GiftPromises::daysLeft($subscription);
            if ($left > 0) {
                $days[$subscription->id] = $left;
                $asked[$subscription->id] = $subscription;
            }
        }
        $offers = $asked === [] ? new Collection() : GiftPromises::offers('on_renewal');
        /** @var array<int, int> $early The days each early offer asks for, by offer id */
        $early = $offers->whereNotNull('early_days')->pluck('early_days', 'id')->all();
        $asked = $early === [] ? [] : array_filter($asked, static fn(Subscription $subscription): bool => $days[$subscription->id] >= min($early));
        if ($asked === []) {
            return $gifts;
        }

        $replaces ??= $this->renewals->replacesFor($asked);
        $asked = array_filter($asked, fn(Subscription $subscription): bool => $subscription->shop()->sells() && $replaces[$subscription->id]->orders === []
            && $this->renewals->window($subscription, $replaces[$subscription->id])->open);
        $plans ??= $this->renewals->plansFor($asked, $replaces);
        $picks = $this->renewals->picksFor(array_filter($asked, static fn(Subscription $subscription): bool => $plans[$subscription->id] === null));
        $on = [];
        foreach ($asked as $id => $subscription) {
            $own = $plans[$id];
            $on[$id] = $own !== null ? [$own] : ($picks[$id] ?? null)?->all() ?? [];
            if (!self::reached($on[$id], $offers, $days[$id])) {
                unset($asked[$id]);
            }
        }
        if ($asked === []) {
            return $gifts;
        }

        $underWay = $this->orders->renewalsUnderWay($asked);
        foreach ((new Collection($asked))->reject(static fn(Subscription $subscription): bool => $underWay[$subscription->id])->groupBy('user_id') as $theirs) {
            $user = $theirs->first()->user;
            $ids = $theirs->pluck('id')->all();
            $quotes = $this->pricing->renewalOffers($user, ...array_merge(...array_values(array_intersect_key($on, array_flip($ids)))));
            foreach ($this->promises->renewalsFor($user, $theirs, $on, $quotes, $replaces, $offers) as $id => $promised) {
                $gifts[$id] = self::told($asked[$id], self::alike(array_values($promised), $early), $early);
            }
        }

        return $gifts;
    }

    /**
     * Whether an early offer the service is early enough for names every plan it may be renewed on: only then is there
     * something to tell of it.
     *
     * @param array<Plan> $plans
     * @param Collection<int, GiftOffer> $offers
     */
    private static function reached(array $plans, Collection $offers, int $daysLeft): bool
    {
        return $plans !== [] && $offers->contains(static function (GiftOffer $offer) use ($plans, $daysLeft): bool {
            foreach ($plans as $plan) {
                if (!$offer->takesPlan($plan->id, $plan->category_id)) {
                    return false;
                }
            }

            return $offer->early_days !== null && $offer->early_days <= $daysLeft;
        });
    }

    /**
     * The early offers' gifts every one of the promises has alike: of an offer that gives all its gifts, those they share;
     * of a choice or a lucky box, the offer whole or not at all, as it is one of them that is given.
     *
     * @param list<GiftPromise> $promises
     * @param array<int, int> $early By offer id
     */
    private static function alike(array $promises, array $early): GiftPromise
    {
        $deals = [];
        foreach ($promises[0]->deals ?? [] as $deal) {
            $lines = isset($early[$deal->offerId]) ? $deal->lines : [];
            foreach (array_slice($promises, 1) as $other) {
                $same = (new Collection($other->deals))->firstWhere('offerId', $deal->offerId)->lines ?? [];
                $lines = $deal->mode === GiftMode::All
                    ? array_values(array_filter($lines, static fn(GiftLine $line): bool => in_array($line, $same, false)))
                    : ($lines == $same ? $lines : []);
            }
            if ($lines !== []) {
                $deals[] = $deal->only($lines);
            }
        }

        return new GiftPromise($deals);
    }

    /**
     * The gifts with the moment the first of their offers goes: the period in use no longer has the days it asks for
     * left, or it ends itself. Null when there are none.
     *
     * @param array<int, int> $early By offer id
     */
    private static function told(Subscription $subscription, GiftPromise $promise, array $early): ?EarlyGifts
    {
        $end = CustomerRenewal::periodInUseEnd($subscription);
        if ($promise->isEmpty() || $end === null) {
            return null;
        }
        $most = max(array_map(static fn(GiftDeal $deal): int => $early[$deal->offerId], $promise->deals));
        $until = $end->copy()->subSeconds($most * ServiceTerms::DAY);
        foreach ($promise->deals as $deal) {
            $until = $deal->endsAt !== null && $deal->endsAt->lessThan($until) ? $deal->endsAt->copy() : $until;
        }

        return new EarlyGifts($promise, $until);
    }
}
