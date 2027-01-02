<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Discounts\Services\Perks;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftDeal;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Support\GiftRoom;
use App\Modules\Rewards\Support\GiftUses;
use App\Modules\Subscriptions\DTO\RenewalReplaces;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ServiceTerms;
use App\Modules\Subscriptions\Services\TakeBacks;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Database\Eloquent\Collection;

/**
 * The gifts an order gets if it is made now («هدیه همراه خرید»): of every offer of the shop that runs and holds for its
 * plan and its customer (running()), the gifts that can really be given with it (GiftRoom) — a percent worked out, what
 * cannot be given left out —, all of them together. The one answer every door shows, an order keeps (OrderGifts::keep())
 * and a renewal's preview counts on (Subscriptions\Services\CustomerRenewal::preview()). While no offer runs it costs one
 * query and changes nothing. Asked in the current shop.
 *
 * Only a plan's purchase or renewal is promised gifts: not a service the customer builds, an extra, a top-up, an agent's
 * traffic, a plan the wallet pays as it is used, nor anything given free. A customer who goes without the shop's perks
 * (Perks) gets none.
 */
final class GiftPromises
{
    public function __construct(
        private readonly ServerSelector $selector,
        private readonly ProviderRegistry $providers,
        private readonly Perks $perks,
    ) {}

    /**
     * What a purchase of the plan on the server at that quote is promised — by a visitor (null) as by a newcomer; with the
     * gifts `$ask` picks where an offer lets the customer choose, else the first of each.
     */
    public function purchase(?User $user, Plan $plan, Server $server, Quote $quote, ?GiftAsk $ask = null): GiftPromise
    {
        return $this->purchases($user, [$plan], [$plan->id => $quote], [$plan->id => [$server]], $ask)[$plan->id][$server->id];
    }

    /**
     * purchase() for a page of plans as the reader browses them: each plan's promise on each server it can be picked on, by
     * plan id and server id — the running offers, the reader and an agent's pool read once for them all.
     *
     * @param iterable<Plan> $plans
     * @param array<int, Quote> $quotes What the reader pays for each, by plan id
     * @param array<int, list<array{server: Server, inbounds: mixed}>> $choices ServerSelector's, by plan id
     * @return array<int, array<int, GiftPromise>>
     */
    public function browse(?User $user, iterable $plans, array $quotes, array $choices): array
    {
        return $this->purchases($user, $plans, $quotes, array_map(static fn(array $servers): array => array_column($servers, 'server'), $choices), null);
    }

    /**
     * What a renewal of the service on the plan at that quote is promised, picked as purchase() says — whatever the
     * renewal's method: the days it is promised fit the longest term it may come to. `$replaces`: the renewals ahead it
     * replaces (CustomerRenewal::replaces()), and `$offers`: the running offers of a renewal (offers()), when the caller
     * read them already.
     *
     * @param Collection<int, GiftOffer>|null $offers
     */
    public function renewal(User $user, Subscription $subscription, Plan $plan, Quote $quote, ?GiftAsk $ask = null, ?RenewalReplaces $replaces = null, ?Collection $offers = null): GiftPromise
    {
        return $this->onRenewals($user, [$subscription], [$subscription->id => [$plan]], [$plan->id => $quote], $ask, $replaces === null ? [] : [$subscription->id => $replaces], $offers)[$subscription->id][$plan->id];
    }

    /**
     * renewal() for the plans a service may be renewed on, by plan id: the offers, the customer, the renewals ahead and an
     * agent's pool read once for them all.
     *
     * @param iterable<Plan> $plans
     * @param array<int, Quote> $quotes What the customer pays for each, by plan id
     * @return array<int, GiftPromise>
     */
    public function renewals(User $user, Subscription $subscription, iterable $plans, array $quotes): array
    {
        return $this->onRenewals($user, [$subscription], [$subscription->id => $plans], $quotes, null, [], null)[$subscription->id];
    }

    /**
     * renewals() for a page of one customer's services, by service id and plan id, the offers, the customer and an agent's
     * pool read once for them all.
     *
     * @param iterable<Subscription> $subscriptions
     * @param array<int, iterable<Plan>> $plans Those each is asked on, by service id
     * @param array<int, Quote> $quotes What the customer pays for each, by plan id
     * @param array<int, RenewalReplaces> $replaces The renewals ahead a renewal of each replaces, by service id
     * @param Collection<int, GiftOffer> $offers The shop's running offers of a renewal (offers())
     * @return array<int, array<int, GiftPromise>>
     */
    public function renewalsFor(User $user, iterable $subscriptions, array $plans, array $quotes, array $replaces, Collection $offers): array
    {
        return $this->onRenewals($user, $subscriptions, $plans, $quotes, null, $replaces, $offers);
    }

    /**
     * The shop's offers of a purchase (`on_purchase`) or a renewal (`on_renewal`) running now, in the shop's order: one
     * query, their gifts not read yet.
     *
     * @param 'on_purchase'|'on_renewal' $when
     * @return Collection<int, GiftOffer>
     */
    public static function offers(string $when): Collection
    {
        return GiftOffer::running()->where($when, true)->oldest('id')->get();
    }

    /**
     * The whole days left of the period in use while the service runs, its clock started; else 0. What an early renewal
     * («تمدید زودهنگام») is judged by, once nothing is ahead of that period (standing()).
     */
    public static function daysLeft(Subscription $subscription): int
    {
        $end = CustomerRenewal::periodInUseEnd($subscription);
        $runs = $subscription->isInForce() && !$subscription->isExpiredByTime() && !$subscription->isExpiredByTraffic();

        return $runs && $end !== null ? max(0, intdiv($end->getTimestamp() - now()->getTimestamp(), ServiceTerms::DAY)) : 0;
    }

    /**
     * The room an order whose delivery begins leaves its gifts now, as it had when it was promised them; null when it has
     * nothing to deliver (its plan, server or service gone).
     */
    public function room(Order $order): ?GiftRoom
    {
        $order->loadMissing(['plan', 'server', 'subscription.server']);
        [$plan, $server, $subscription] = [$order->plan, $order->server, $order->subscription];
        if ($plan === null) {
            return null;
        }
        if ($order->type === OrderType::Purchase) {
            return $server === null ? null : $this->roomOn($server, $plan, $order->amount, self::pool($plan->shop()), null, $this->delivers(promised: true));
        }
        if ($subscription === null) {
            return null;
        }
        [$row, $pool] = $this->standing($subscription, null, self::pool($subscription->shop()));

        return $this->roomOn($subscription->server, $plan, $order->amount, $pool, $row, $this->delivers(promised: true));
    }

    /**
     * @param iterable<Plan> $plans
     * @param array<int, Quote> $quotes
     * @param array<int, list<Server>> $servers By plan id
     * @return array<int, array<int, GiftPromise>>
     */
    private function purchases(?User $user, iterable $plans, array $quotes, array $servers, ?GiftAsk $ask): array
    {
        $offers = null;
        $promises = [];
        $pools = [];
        $delivers = $this->delivers();
        foreach ($plans as $plan) {
            $promises[$plan->id] = [];
            $quote = $quotes[$plan->id] ?? null;
            foreach ($servers[$plan->id] ?? [] as $server) {
                $promises[$plan->id][$server->id] = GiftPromise::none();
                if ($quote === null || $plan->isUsage()) {
                    continue;
                }
                $offers ??= $this->held($user, 'on_purchase', self::offers('on_purchase'));
                if ($offers === []) {
                    continue;
                }
                $shop = $plan->shop();
                $pools[$shop->id] ??= [self::pool($shop)];
                $room = $this->roomOn($server, $plan, $quote->amount(), $pools[$shop->id][0], null, $delivers);
                $promises[$plan->id][$server->id] = self::promise($offers, $plan, $room, $quote->amount(), $ask);
            }
        }

        return $promises;
    }

    /**
     * @param iterable<Subscription> $subscriptions
     * @param array<int, iterable<Plan>> $plans By service id
     * @param array<int, Quote> $quotes
     * @param array<int, RenewalReplaces> $replaces By service id; those left out are read
     * @param Collection<int, GiftOffer>|null $offers Those of a renewal running now; null to read them
     * @return array<int, array<int, GiftPromise>>
     */
    private function onRenewals(User $user, iterable $subscriptions, array $plans, array $quotes, ?GiftAsk $ask, array $replaces, ?Collection $offers): array
    {
        $promises = [];
        $held = null;
        $pools = [];
        $delivers = $this->delivers();
        foreach ($subscriptions as $subscription) {
            $promises[$subscription->id] = [];
            $renewed = [];
            foreach ($plans[$subscription->id] ?? [] as $plan) {
                $promises[$subscription->id][$plan->id] = GiftPromise::none();
                if (isset($quotes[$plan->id]) && !$plan->isUsage() && !$subscription->isMetered()) {
                    $renewed[$plan->id] = $plan;
                }
            }
            if ($renewed === []) {
                continue;
            }
            $held ??= $this->held($user, 'on_renewal', $offers ?? self::offers('on_renewal'));
            if ($held === []) {
                continue;
            }
            $subscription->loadMissing('server');
            $shop = $subscription->shop();
            $pools[$shop->id] ??= [self::pool($shop)];
            [$row, $pool, $early] = $this->standing($subscription, $replaces[$subscription->id] ?? null, $pools[$shop->id][0]);
            $holding = array_values(array_filter($held, static fn(GiftOffer $offer): bool => $offer->early_days === null || $early >= $offer->early_days));
            foreach ($renewed as $id => $plan) {
                $amount = $quotes[$id]->amount();
                $promises[$subscription->id][$id] = self::promise($holding, $plan, $this->roomOn($subscription->server, $plan, $amount, $pool, $row, $delivers), $amount, $ask);
            }
        }

        return $promises;
    }

    /**
     * Of the shop's offers running now (offers()), those that hold for the customer's purchase or renewal, with their
     * gifts, whatever its plan: none for one who goes without the shop's perks; one for a first purchase only while they
     * bought nothing — a visitor is a newcomer, a renewal never a first purchase —; one with a cap only while it has a use
     * left for them (GiftUses::left()).
     *
     * @param 'on_purchase'|'on_renewal' $when
     * @param Collection<int, GiftOffer> $offers
     * @return list<GiftOffer>
     */
    private function held(?User $user, string $when, Collection $offers): array
    {
        if ($offers->isEmpty() || $this->perks->withheld($user)) {
            return [];
        }
        $offers->loadMissing('items.plan');
        if ($offers->contains(static fn(GiftOffer $offer): bool => $offer->first_purchase_only)) {
            $newcomer = $when === 'on_purchase' && ($user === null || (!$user->boughtElsewhere() && !Order::boughtBy($user->id)->exists()));
            $offers = $newcomer ? $offers : $offers->reject(static fn(GiftOffer $offer): bool => $offer->first_purchase_only);
        }
        $left = GiftUses::left($offers, $user?->id);

        return array_values($offers->filter(static fn(GiftOffer $offer): bool => $left[$offer->id])->all());
    }

    /**
     * What a renewal of the service goes on from: its row once the renewals ahead it replaces are taken off it, what the
     * agent's pool (`$pool`: null in the main shop) has with the traffic they give back, and the whole days left of the
     * period in use (daysLeft()) — 0 while a renewal is ahead: what an early renewal («تمدید زودهنگام») is judged by.
     *
     * @return array{Subscription, int|null, int}
     */
    private function standing(Subscription $subscription, ?RenewalReplaces $replaces, ?int $pool): array
    {
        $packages = $this->providers->sellsPackages($subscription->server);
        $ahead = match (true) {
            $packages => new Collection(),
            $replaces !== null => new Collection($replaces->orders),
            default => CustomerRenewal::ahead($subscription),
        };
        [$row, , , $unused] = $ahead->isEmpty() ? [$subscription, [], [], []] : TakeBacks::dropped($subscription, $ahead, $replaces?->standing());

        return [$row, $pool === null ? null : $pool + array_sum($unused), $ahead->isEmpty() ? self::daysLeft($subscription) : 0];
    }

    /**
     * The room an order of the plan on the server leaves: `$pool` is what an agent has before it draws its own traffic
     * (null in the main shop), `$row` the service a renewal goes on from (standing(); null for a purchase).
     *
     * @param \Closure(Plan): bool $delivers
     */
    private function roomOn(Server $server, Plan $plan, string $amount, ?int $pool, ?Subscription $row, \Closure $delivers): GiftRoom
    {
        $capabilities = $this->providers->capabilities($server);

        return new GiftRoom($plan->package(), !$capabilities->packages, $capabilities->ipLimit, self::daysMost($plan->duration_hours, $row), $pool === null ? null : $pool - $plan->trafficBytes(), $amount, $delivers);
    }

    /**
     * How many days more a term of `$hours` takes — a new service's, or added to what `$row` has left, the longest a
     * renewal of it may come to — before it would end past the last day the shop keeps (ServiceTerms::daysLeft()).
     */
    private static function daysMost(int $hours, ?Subscription $row): int
    {
        $left = $row === null ? null : ServiceTerms::daysLeft($row);

        return $left === null
            ? ServiceTerms::daysLeft((new Subscription())->forceFill(['duration_hours' => $hours])) ?? 0
            : max(0, intdiv($left * Package::HOURS_A_DAY - $hours, Package::HOURS_A_DAY));
    }

    /** What the agent of the shop has left to sell, bytes; null in the main shop. */
    private static function pool(Bot $shop): ?int
    {
        return $shop->isMain() ? null : $shop->trafficBalance();
    }

    /**
     * Whether a plan can be given as a free service now — on sale or not: it is one that may be (Rewards::givesPlan())
     * and a server delivers it; for an order already paid (`$promised`) as it does for that (ServerSelector::promised()),
     * or will once its services run again (awaited()): the gift waits for it —, each plan asked once.
     *
     * @return \Closure(Plan): bool
     */
    private function delivers(bool $promised = false): \Closure
    {
        $delivers = [];

        return function (Plan $plan) use (&$delivers, $promised): bool {
            return $delivers[$plan->id] ??= Rewards::givesPlan($plan)
                && ($promised ? $this->selector->promised($plan) !== [] || $this->selector->awaited($plan) : $this->selector->choices($plan) !== []);
        };
    }

    /**
     * The gifts of `$offers` that hold for the plan and fit the order, offer by offer: each takes up its room, a lucky
     * box and a choice the most any of their gifts takes — so what is promised does not hang on what is drawn or picked.
     *
     * @param list<GiftOffer> $offers
     */
    private static function promise(array $offers, Plan $plan, GiftRoom $room, string $amount, ?GiftAsk $ask): GiftPromise
    {
        $deals = [];
        foreach ($offers as $offer) {
            if (!$offer->takesPlan($plan->id, $plan->category_id)) {
                continue;
            }
            $lines = [];
            foreach ($offer->items as $item) {
                $line = $room->fit(self::line($item, $plan, $amount), $item->plan);
                if ($line === null) {
                    continue;
                }
                $lines[] = $line;
                if ($offer->mode === GiftMode::All) {
                    $room->take($line);
                }
            }
            if ($lines === []) {
                continue;
            }
            if ($offer->mode !== GiftMode::All) {
                $room->take(...$lines);
            }
            $deals[] = new GiftDeal($offer->id, $offer->name, $offer->mode, $lines, $offer->mode === GiftMode::Choice ? self::picked($lines, $ask) : null, $offer->first_purchase_only, $offer->capped(), $offer->ends_at);
        }

        return new GiftPromise($deals);
    }

    /**
     * The gift picked among a choice's, the first when none of them is.
     *
     * @param non-empty-list<GiftLine> $lines
     */
    private static function picked(array $lines, ?GiftAsk $ask): ?int
    {
        foreach ($lines as $line) {
            if (in_array($line->itemId, $ask->picks ?? [], true)) {
                return $line->itemId;
            }
        }

        return $lines[0]->itemId;
    }

    /**
     * What a wallet gift comes to for an order that pays `$amount`: a percent of it in whole Toman, rounded down and no
     * more than its ceiling, or the Toman written.
     *
     * @return numeric-string
     */
    public static function credit(GiftItem $item, string $amount): string
    {
        $written = $item->amount ?? '0';
        if (!$item->percent) {
            return Money::normalize($written);
        }
        $toman = Money::percentOf($amount, (int) $written);

        return $item->max_amount !== null && Money::compare($toman, $item->max_amount) > 0 ? Money::normalize($item->max_amount) : $toman;
    }

    /**
     * A gift of an offer worked out for an order of the plan that pays `$amount`: a percent of the plan's traffic to 0.01
     * GB, wallet credit as credit() says. What cannot be given is GiftRoom's to say.
     */
    private static function line(GiftItem $item, Plan $plan, string $amount): GiftLine
    {
        $written = $item->amount ?? '0.00';
        if ($item->kind === GiftKind::Wallet) {
            $toman = self::credit($item, $amount);

            return new GiftLine(GiftKind::Wallet, $item->id, $toman, weight: $item->weight, worth: $toman);
        }

        return match ($item->kind) {
            GiftKind::Days, GiftKind::Devices => new GiftLine($item->kind, $item->id, $written, weight: $item->weight),
            GiftKind::Traffic => new GiftLine(GiftKind::Traffic, $item->id, bytes: Traffic::bytesOfGb($item->percent ? round($plan->traffic_gb * (int) $written / 100, 2) : $written), weight: $item->weight),
            GiftKind::Service => new GiftLine(GiftKind::Service, $item->id, planId: $item->plan_id, planName: $item->plan?->name, weight: $item->weight, worth: $item->plan?->price),
            GiftKind::Code => new GiftLine(GiftKind::Code, $item->id, $written, percent: $item->percent, maxAmount: $item->max_amount, codeDays: $item->code_days, codeForFriend: $item->code_for_friend, weight: $item->weight),
        };
    }
}
