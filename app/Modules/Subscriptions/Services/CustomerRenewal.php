<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\DTO\CustomPrice;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanServer;
use App\Modules\Catalog\Services\CustomServices;
use App\Modules\Catalog\Services\SellingCurrencies;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Services\GiftPromises;
use App\Modules\Subscriptions\DTO\RenewalPreview;
use App\Modules\Subscriptions\DTO\RenewalReplaces;
use App\Modules\Subscriptions\DTO\RenewalWindow;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\RenewalRefusal;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;

/**
 * «♻️ تمدید سرویس»: a renewal the customer starts in the bot or on the website, on the service's own plan at today's
 * price for them (Pricing), paid through the checkout (OrderService::openPreviewed()) and delivered like every renewal
 * (ProvisioningService::renew()).
 *
 * A service may be renewed while active or ended (renewable()): on its own plan (planFor()); on another of its server,
 * while the admin lets plans change on renewal; or, without a plan — claimed by its link, or built —, on one its customer
 * picks (choices()) or a package they build (buildable()). In an agent's bot the agent's traffic must cover the plan, as
 * for a sale, since the delivery draws it. It replaces the renewals delivered whose period has not begun (ahead()).
 *
 * preview() is the one door every renewal checkout goes through: it holds to the shop's window (window()) and methods
 * (methods()), and shows what the delivery will do, what it replaces included. When it opens none, refusal() says why
 * (Enums\RenewalRefusal), which the bot and the website only put in their words. The rules in full:
 * docs/Internals-Services.md, «Renewals, extras and reminders».
 */
final class CustomerRenewal
{
    /** The states a service may be renewed in by its customer. */
    private const RENEWABLE = [SubscriptionStatus::Active, SubscriptionStatus::Expired];

    public function __construct(
        private readonly ServerSelector $selector,
        private readonly RenewalSettings $settings,
        private readonly Pricing $pricing,
        private readonly CustomServices $custom,
        private readonly OrderService $orders,
        private readonly ProviderRegistry $providers,
        private readonly TakeBacks $takeBacks,
        private readonly SellingCurrencies $currencies,
        private readonly GiftPromises $gifts,
    ) {}

    /**
     * The plan the service renews on (its own) while its customer may renew it now; null otherwise — and for a free test,
     * whatever plan it has (one brought from another bot: choices()).
     */
    public function planFor(Subscription $subscription): ?Plan
    {
        return $this->plansFor([$subscription])[$subscription->id];
    }

    /**
     * The plans the service may be renewed on now, in the catalogue's order: for one without a plan (picksPlan()), the
     * active plans offered in renewals sold on its server (sold()); for one with a plan, its own (planFor()) first, then
     * — while plans may change on renewal (RenewalSettings::planChange()) — the others on sale on its server that its
     * client may take where it is (compatible()); none for any other service.
     *
     * @return Collection<int, Plan>
     */
    public function choices(Subscription $subscription): Collection
    {
        if (!self::renewable($subscription)) {
            return new Collection();
        }
        $server = $subscription->server;
        if (self::picksPlan($subscription)) {
            return $this->onSale([$server->id => $server], $subscription)[$server->id];
        }
        $own = $this->planFor($subscription);
        $others = [];
        if ($this->settings->planChange()) {
            $entry = $this->ownEntries([$subscription->id => $subscription])[$subscription->id] ?? null;
            $others = $this->compatible($server, $entry, $this->onSale([$server->id => $server], $subscription)[$server->id]);
        }

        return new Collection(array_values(array_filter([$own, ...array_filter($others, static fn(Plan $plan): bool => $plan->id !== (int) $subscription->plan_id)])));
    }

    /** Whether the service, which has a plan, may be renewed now onto another plan as well as its own (choices()). */
    public function planChange(Subscription $subscription): bool
    {
        return $subscription->plan_id !== null && $this->choices($subscription)->contains(static fn(Plan $plan): bool => $plan->id !== (int) $subscription->plan_id);
    }

    /**
     * planChange() for a page of services, by id, in a few queries however many there are: the shop's switch read once,
     * the plans offered in renewals on all their servers once (sold()), the entries of their own plans there once
     * (ownEntries()) — and an agent's traffic short of a plan counted with what the renewals a service's renewal replaces
     * give back (coveredWith()) only where it does not cover the plan as it stands, from `$replaces` (replacesFor()) when
     * the caller read them, and `$freed` (by service id) where a call for the same page worked it out already
     * (plansFor()), what it works out kept there for the next.
     *
     * @param iterable<Subscription> $subscriptions Read with their server
     * @param array<int, RenewalReplaces> $replaces By service id
     * @param array<int, int> $freed By service id
     * @param-out array<int, int> $freed
     * @return array<int, bool>
     */
    public function planChanges(iterable $subscriptions, array $replaces = [], array &$freed = []): array
    {
        $changes = [];
        $asked = [];
        $servers = [];
        foreach ($subscriptions as $subscription) {
            $changes[$subscription->id] = false;
            if ($subscription->plan_id !== null && self::renewable($subscription)) {
                $asked[$subscription->id] = $subscription;
                $servers[(int) $subscription->server_id] = $subscription->server;
            }
        }
        if ($asked === [] || !$this->settings->planChange()) {
            return $changes;
        }
        [$byServer, $covered] = $this->sold($servers);
        $own = $this->ownEntries($asked);
        $balances = [];
        foreach ($asked as $id => $subscription) {
            foreach ($this->compatible($subscription->server, $own[$id] ?? null, $byServer[(int) $subscription->server_id]) as $plan) {
                if ($plan->id !== (int) $subscription->plan_id
                    && ($covered[$plan->id] || $this->coveredWith($plan, $freed[$id] ??= $this->freed($subscription, $replaces[$id] ?? null), $balances))) {
                    $changes[$id] = true;
                    break;
                }
            }
        }

        return $changes;
    }

    /**
     * The renewals of the service delivered whose period has not begun — what a renewal now replaces —, latest last; the
     * service's whoever paid for them (one handed to another customer comes with its renewals ahead, which the new
     * owner's checkout shows and replaces as their own). Of those since the period that began last began
     * (`ip_limit_reset_at`) and since its term last started afresh (an order's `reset_term`): a running service's, those
     * queued behind the period in use (`period_ends_at` ahead, `ip_limit_queued`) — or, with none queued, those bought
     * while it waited for its first connection (before its clock started: ProvisioningService::firstPeriod() ended its
     * first period their hours before the deadline) —; one still waiting for it: every renewal since its term started
     * (its purchase, or the last order that started it afresh), its first term being the period in use — never the whole
     * of the term, so once the order that started it is gone (refunded) the earliest stays as that period. None for one
     * that ended — its time passed, its traffic used up —, never ends, or has nothing queued. The row decides, read with
     * the orders as they stand: the delivery asks under the service's hold (ProvisioningService::renew()). On a panel
     * that sells packages the panel queues them itself, none of the shop's: its callers ask it of the others alone
     * (replaces()).
     *
     * @return Collection<int, Order>
     */
    public static function ahead(Subscription $subscription): Collection
    {
        return self::aheadFor([$subscription])[$subscription->id];
    }

    /**
     * ahead() for a page of services, by id: the orders of them all read in one query — none for a service whose row
     * holds no renewal ahead (holdsAhead()) —, then ahead()'s rules for each (aheadAmong()).
     *
     * @param iterable<Subscription> $subscriptions
     * @return array<int, Collection<int, Order>>
     */
    public static function aheadFor(iterable $subscriptions): array
    {
        $ahead = [];
        $asked = [];
        foreach ($subscriptions as $subscription) {
            $ahead[$subscription->id] = new Collection();
            if (self::holdsAhead($subscription)) {
                $asked[$subscription->id] = $subscription;
            }
        }
        foreach (self::standing($asked) as $id => $standing) {
            $ahead[$id] = self::aheadAmong($asked[$id], $standing);
        }

        return $ahead;
    }

    /**
     * The renewals and extra time delivered and standing (not taken back) of each of the services, by id, in the order
     * they were delivered — read in one query for them all, with their plans, their gifts (what each drew from an agent's
     * pool: TrafficPool::bytesFor()) and the plan a renewal onto another replaced (in any shop: what taking it off puts
     * back while it exists, TakeBacks::dropped()).
     *
     * @param array<int, Subscription> $subscriptions By id
     * @return array<int, Collection<int, Order>>
     */
    private static function standing(array $subscriptions): array
    {
        if ($subscriptions === []) {
            return [];
        }
        $standing = array_fill_keys(array_keys($subscriptions), []);
        $orders = Order::query()
            ->whereIn('subscription_id', array_keys($subscriptions))
            ->whereIn('type', [OrderType::Renewal->value, OrderType::ExtraTime->value])
            ->where('status', OrderStatus::Fulfilled->value)
            ->whereNull('taken_back_at')
            ->with(['plan', 'gifts', 'planWas' => static fn(Relation $plan) => $plan->withoutGlobalScope(CurrentBot::SCOPE)])
            ->orderBy('fulfilled_at')->orderBy('id')
            ->get();
        foreach ($orders as $order) {
            $standing[(int) $order->subscription_id][] = $order;
        }

        return array_map(static fn(array $orders): Collection => new Collection($orders), $standing);
    }

    /**
     * Whether the service's row may hold renewals ahead at all: its term waits for the first connection, or a period is
     * queued behind the one in use while it runs (`period_ends_at` and its deadline ahead, traffic left).
     */
    private static function holdsAhead(Subscription $subscription): bool
    {
        return $subscription->awaitsFirstUse()
            || ($subscription->period_ends_at?->isFuture() === true && $subscription->expires_at?->isFuture() === true && !$subscription->isExpiredByTraffic());
    }

    /**
     * ahead()'s rules for a service whose row holds renewals ahead (holdsAhead()), nothing read: of `$orders` — its
     * renewals and extra time delivered and standing, in the order they were delivered —, those ahead of its period in
     * use, latest last.
     *
     * @param Collection<int, Order> $orders
     * @return Collection<int, Order>
     */
    private static function aheadAmong(Subscription $subscription, Collection $orders): Collection
    {
        $waiting = $subscription->awaitsFirstUse();
        $orders = $orders->values();
        // Where the term last started afresh, and when the period that began last began: what is before either is used.
        $since = $orders->filter(static fn(Order $order): bool => $order->reset_term)->keys()->last() ?? -1;
        $began = $subscription->ip_limit_reset_at;
        $renewals = $orders->filter(static fn(Order $order, int $i): bool => $i > $since && $order->type === OrderType::Renewal
            && ($began === null || $order->deliveredAt()?->gte($began) === true))->values();
        if ($waiting) {
            while ($renewals->isNotEmpty() && RenewalReplaces::of($renewals)->hours >= $subscription->duration_hours) {
                $renewals->shift();
            }

            return $renewals->values();
        }
        $behind = $renewals->filter(static fn(Order $order): bool => $order->ip_limit_queued)->values();
        $started = $subscription->starts_at;

        return $behind->isNotEmpty() || $started === null ? $behind : $renewals->filter(static function (Order $order) use ($subscription, $started): bool {
            // Its clock's start moved on by the time it stood frozen since.
            $at = $order->deliveredAt();

            return $at !== null && $at->copy()->addSeconds($subscription->frozenSeconds($at))->lt($started);
        })->values();
    }

    /**
     * When the service's period in use ends: the period a renewal is queued behind (`period_ends_at`, while ahead), else
     * its deadline; null while its term waits for the first connection, or for one that never ends.
     */
    public static function periodInUseEnd(Subscription $subscription): ?Carbon
    {
        $queued = $subscription->period_ends_at;

        return $queued !== null && $queued->isFuture() ? $queued : $subscription->expires_at;
    }

    /** What a renewal of the service replaces now (ahead()): nothing on a panel that sells packages. */
    public function replaces(Subscription $subscription): RenewalReplaces
    {
        return $this->replacesFor([$subscription])[$subscription->id];
    }

    /**
     * replaces() for a page of services, by id: their renewals ahead read together (aheadFor()) — each with the orders
     * standing read with them (RenewalReplaces::standing()), so what an agent's pool gets back of them (freed()) asks
     * nothing more.
     *
     * @param iterable<Subscription> $subscriptions Read with their server
     * @return array<int, RenewalReplaces>
     */
    public function replacesFor(iterable $subscriptions): array
    {
        $replaces = [];
        $asked = [];
        foreach ($subscriptions as $subscription) {
            $replaces[$subscription->id] = RenewalReplaces::none();
            if (!$this->providers->sellsPackages($subscription->server) && self::holdsAhead($subscription)) {
                $asked[$subscription->id] = $subscription;
            }
        }
        foreach (self::standing($asked) as $id => $standing) {
            $replaces[$id] = RenewalReplaces::of(self::aheadAmong($asked[$id], $standing), $standing);
        }

        return $replaces;
    }

    /**
     * The fingerprint of what a renewal of the service replaces now (replaces()): what a door's pay button carries from
     * the checkout it drew, to find it changed at the tap.
     */
    public function fingerprint(Subscription $subscription): string
    {
        return $this->replaces($subscription)->fingerprint;
    }

    /**
     * The renewal's checkout while the service may be renewed, its window open (window()) and no renewal of it under way,
     * with `$with`: on its own plan (null, planFor()); or on the plan of that id when it is among its choices() — a
     * service with a plan: another on its server, sold on the same inbounds —; or, a service without one, with the
     * package built at that price (CustomServices::quote()) while it is buildable(). What is named is what it renews
     * with or nothing: a plan or a package named for a service that may not be renewed with it now (a page drawn before
     * its first renewal) gives no preview, so nobody pays for what they did not see. By `$method` (resolveMethod()).
     *
     * It says what it renews with and gives, today's price for the customer (Pricing::renewal(), what OrderService orders
     * at without a code), what it replaces (replaces()) and the service as the renewal would leave it with them taken off
     * (TakeBacks::renewed(), as its delivery works it out) — from the row's last copy of the panel's numbers,
     * nothing saved and no panel asked — with the gifts a renewal on a plan is promised at that price
     * (GiftPromises::renewal(), those `$ask` picks). Null while there is none: refusal() says why.
     *
     * @throws TermTooLongException when the renewal would end the service past the last day the shop keeps
     */
    public function preview(Subscription $subscription, int|CustomPrice|null $with = null, ?RenewalMethod $method = null, ?GiftAsk $ask = null): ?RenewalPreview
    {
        $method = $this->resolveMethod($method);
        $renewsWith = $method === null ? RenewalRefusal::MethodNotOffered : $this->renewsWith($subscription, $with)[0];
        if ($renewsWith instanceof RenewalRefusal) {
            return null;
        }

        $package = $renewsWith instanceof Plan ? $renewsWith->package() : $this->custom->package($renewsWith->gb, $renewsWith->days);
        $packages = $this->providers->sellsPackages($subscription->server);
        $replaces = $this->replaces($subscription);
        $quote = $this->pricing->renewal($subscription->user, $subscription, $renewsWith);
        $gifts = $renewsWith instanceof Plan ? $this->gifts->renewal($subscription->user, $subscription, $renewsWith, $quote, $ask, $replaces) : GiftPromise::none();
        if ($packages) {
            $after = ServiceTerms::packagePreview($subscription, $package);
        } else {
            // With the devices a service waiting for its first connection keeps on top, as its delivery adds them.
            [$terms, $base] = TakeBacks::renewed($subscription, new Collection($replaces->orders), $gifts->added($package), $this->settings->carriesTraffic(), $method);
            $after = $terms->preview($base);
        }

        // A package bought again is one way to renew, whatever the shop's methods: nothing to pick among there.
        return new RenewalPreview($renewsWith, $package, $after, $quote, $method, $packages ? [$method] : $this->methods(), $replaces, $gifts);
    }

    /**
     * What the customer may renew the service on now, to pick from: its choices() — its own plan first, for one with a
     * plan — and whether a package they build may renew it instead (buildable()); nothing while it may not be renewed
     * now (refusal(): not at all, not yet, or a renewal under way). Nothing is priced: the caller prices the plans once.
     *
     * @return array{plans: list<Plan>, builds: bool}
     */
    public function picks(Subscription $subscription): array
    {
        [$renewsWith, $choices] = $this->renewsWith($subscription, null);

        return match (true) {
            $renewsWith instanceof Plan => ['plans' => $this->choices($subscription)->all(), 'builds' => false],
            $renewsWith instanceof RenewalRefusal && $renewsWith->picking() => ['plans' => $choices->all(), 'builds' => $renewsWith === RenewalRefusal::PickAPlanOrPackage],
            default => ['plans' => [], 'builds' => false],
        };
    }

    /**
     * The renewal `$preview` shows priced with the discount code its customer typed — refused as Pricing::renewal()
     * refuses one that does not hold —; none, its own quote.
     */
    public function priced(Subscription $subscription, RenewalPreview $preview, ?string $code): Quote
    {
        return $code === null ? $preview->quote : $this->pricing->renewal($subscription->user, $subscription, $preview->with, $code);
    }

    /**
     * Why preview() gives the service no checkout with `$with` by `$method`, in RenewalRefusal's order; null when it gives
     * one. Asked without pricing anything.
     */
    public function refusal(Subscription $subscription, int|CustomPrice|null $with = null, ?RenewalMethod $method = null): ?RenewalRefusal
    {
        if ($this->resolveMethod($method) === null) {
            return RenewalRefusal::MethodNotOffered;
        }
        $renewsWith = $this->renewsWith($subscription, $with)[0];

        return $renewsWith instanceof RenewalRefusal ? $renewsWith : null;
    }

    /**
     * The method a renewal checkout is by: `$named` while the shop offers it, the first it offers when none is named;
     * null for one it does not offer.
     */
    public function resolveMethod(?RenewalMethod $named): ?RenewalMethod
    {
        $offered = $this->methods();

        return $named === null ? $offered[0] : (in_array($named, $offered, true) ? $named : null);
    }

    /**
     * Whether the service may be renewed now with a package its customer builds («سرویس دلخواه»): one without a plan
     * (picksPlan()) while the builder renews (CustomServices::renews()), on a server that renews services now
     * (Server::renews()) and where one may be built (CustomServices::never()).
     */
    public function buildable(Subscription $subscription): bool
    {
        return self::picksPlan($subscription) && $subscription->server->renews() && $this->custom->renews() && CustomServices::never($subscription->server, $this->providers) === null;
    }

    /**
     * The ways the shop lets a customer renew by (RenewalSettings::methods()), the one a checkout starts on first.
     *
     * @return non-empty-list<RenewalMethod>
     */
    public function methods(): array
    {
        return $this->settings->methods();
    }

    /**
     * Whether the shop's window lets the customer renew the service now (RenewalSettings::windowDays(), windowPercent()),
     * and what opens it otherwise. All of it is asked of the period in use (periodInUseEnd()): what the renewals ahead
     * gave is left out, since a renewal now replaces them. Open:
     *
     * - any time once the service has ended — also before a sync said so —, or while the shop holds none back (both 0);
     * - once the period's end is within the window's days, or at most the window's percent of its traffic is left — for one
     *   whose clock has not started, the traffic alone;
     * - for one that never ends, by its traffic alone — at once when no percent holds it (none set, or no quota);
     * - for unlimited traffic with no days set, once at most the percent of the period's term is left (at once when the
     *   term is not known).
     *
     * A service switched off or gone is no matter of the window (planFor() refuses it), and automatic renewal goes by its
     * own days. `$replaces` is what a renewal of it replaces (replaces()), when the caller read it already.
     */
    public function window(Subscription $subscription, ?RenewalReplaces $replaces = null): RenewalWindow
    {
        $days = $this->settings->windowDays();
        $percent = $this->settings->windowPercent();
        $runs = $subscription->isInForce() && !$subscription->isExpiredByTime() && !$subscription->isExpiredByTraffic();
        $limit = $subscription->traffic_limit_bytes;
        $byDays = $days > 0 && $subscription->hasTerm();
        $byTraffic = $percent > 0 && $limit > 0;
        $deadline = self::periodInUseEnd($subscription);
        // The hours queued behind the period in use are no part of its term.
        $queued = $deadline !== null && $subscription->expires_at !== null ? intdiv($subscription->expires_at->getTimestamp() - $deadline->getTimestamp(), ServiceTerms::HOUR) : 0;
        // Unlimited traffic leaves the percent nothing to count but the term: its share, in seconds before the deadline.
        $termShare = $percent > 0 && $limit === 0 && $days === 0 ? intdiv(max(0, $subscription->duration_hours - $queued) * ServiceTerms::HOUR * $percent, 100) : 0;
        if (!$runs || (!$byDays && !$byTraffic && $termShare === 0)) {
            return new RenewalWindow(true);
        }

        $opensAt = match (true) {
            $deadline === null => null,
            $byDays => $deadline->copy()->subDays($days),
            $termShare > 0 => $deadline->copy()->subSeconds($termShare),
            default => null,
        };
        // The traffic queued behind the period in use is no part of it either.
        $ahead = $byTraffic ? min($limit, ($replaces ?? $this->replaces($subscription))->takenBytes()) : 0;
        if (($opensAt !== null && $opensAt->lessThanOrEqualTo(now())) || ($byTraffic && max(0, ($subscription->remainingBytes() ?? 0) - $ahead) * 100 <= ($limit - $ahead) * $percent)) {
            return new RenewalWindow(true);
        }

        // Waiting for its first connection: so many days before the deadline it will have — the term's share in whole
        // days, rounded down, so it is never said to open before it does.
        $daysBefore = match (true) {
            !$subscription->awaitsFirstUse() => null,
            $byDays => $days,
            default => $termShare >= ServiceTerms::DAY ? intdiv($termShare, ServiceTerms::DAY) : null,
        };

        return new RenewalWindow(false, $opensAt, $daysBefore, $byTraffic ? $percent : null);
    }

    /**
     * planFor() for a page of services, by id, reading an agent's traffic once — and their servers once: only a plan that
     * renews there at all (ServerSelector::renewalProblem(): a package server's, one whose panel holds no traffic limit)
     * —; never a plan taken out of renewals («در تمدید» off: its customers pick another, renewsWith()), nor for a free
     * test. `$replaces` is what a renewal of each replaces (replacesFor()), when the caller read it already: an agent's
     * traffic short of the plan counts what they give back — `$freed` (by service id) where a call for the same page
     * worked it out already (planChanges()), what it works out kept there for the next.
     *
     * @param iterable<Subscription> $subscriptions
     * @param array<int, RenewalReplaces> $replaces By service id
     * @param array<int, int> $freed By service id
     * @param-out array<int, int> $freed
     * @return array<int, Plan|null>
     */
    public function plansFor(iterable $subscriptions, array $replaces = [], array &$freed = []): array
    {
        $plans = [];
        $on = [];
        $byId = [];
        foreach ($subscriptions as $subscription) {
            $byId[$subscription->id] = $subscription;
            $plan = $subscription->plan;
            $plans[$subscription->id] = $plan !== null && $plan->for_renewal && self::renewable($subscription) && self::renewsSomething($plan) && $this->currencies->sells($plan) ? $plan : null;
            $on[$subscription->id] = (int) $subscription->server_id;
        }
        $servers = self::serversOf(array_values(array_unique(array_intersect_key($on, array_filter($plans)))));
        foreach ($plans as $id => $plan) {
            $server = $servers[$on[$id]] ?? null;
            if ($plan !== null && ($server === null || $this->selector->renewalProblem($plan, $server) !== null)) {
                $plans[$id] = null;
            }
        }
        // In an agent's bot the agent's traffic must cover it, as for a sale: the delivery draws it — with what the renewals
        // it replaces give back counted.
        $covered = $this->selector->coverage(array_filter($plans));
        $balances = [];
        foreach ($plans as $id => $plan) {
            $plans[$id] = $plan !== null && ($covered[$plan->id] || $this->coveredWith($plan, $freed[$id] ??= $this->freed($byId[$id], $replaces[$id] ?? null), $balances)) ? $plan : null;
        }

        return $plans;
    }

    /**
     * What a renewal of the service gives back to an agent's pool of the renewals it replaces (TakeBacks::freed()):
     * from `$replaces` when the caller read them, with the orders standing read with them — nothing to work
     * out when there are none.
     */
    private function freed(Subscription $subscription, ?RenewalReplaces $replaces): int
    {
        return $this->takeBacks->freed($subscription, $replaces === null ? null : new Collection($replaces->orders), $replaces?->standing());
    }

    /**
     * Whether an agent's traffic covers `$plan` once `$freed` bytes are counted as there — what the renewals a renewal of
     * the service replaces give back to the pool in the same delivery (TakeBacks::freed(), OrderService) —,
     * each shop's traffic read once into `$balances` (by bot id).
     *
     * @param array<int, int> $balances
     */
    private function coveredWith(Plan $plan, int $freed, array &$balances = []): bool
    {
        if ($freed <= 0) {
            return false;
        }
        $bot = $plan->shop();

        return $bot->sells() && Bot::trafficRefusal($plan->trafficBytes(), ($balances[$bot->id] ??= $bot->trafficBalance()) + $freed) === null;
    }

    /**
     * Whether each service may be renewed now on what its customer picks, by id: one without a plan (picksPlan()) while
     * a plan on sale is sold on its server (choices()) or the builder is offered (buildable()) — the plans and the
     * builder read once for the page. A service renewed on its own plan is plansFor()'s.
     *
     * @param iterable<Subscription> $subscriptions
     * @return array<int, bool>
     */
    public function pickable(iterable $subscriptions): array
    {
        return array_map(static fn(?Collection $plans): bool => $plans === null || $plans->isNotEmpty(), $this->picksFor($subscriptions));
    }

    /**
     * The plans each of a page of services renews on when its customer picks one (picksPlan()), by service id, read once
     * for the page: null while a package they build may renew it as well (buildable()), none for any other service.
     *
     * @param iterable<Subscription> $subscriptions
     * @return array<int, Collection<int, Plan>|null>
     */
    public function picksFor(iterable $subscriptions): array
    {
        $picking = [];
        $picks = [];
        foreach ($subscriptions as $subscription) {
            $picks[$subscription->id] = new Collection();
            if (self::picksPlan($subscription)) {
                $picking[$subscription->id] = (int) $subscription->server_id;
            }
        }
        $servers = self::serversOf(array_values(array_unique($picking)));
        // Where nothing is ever built (fixed packages, no traffic limit), or renewed now, its services pick a plan whatever
        // the builder.
        $builds = $picking !== [] && $this->custom->renews()
            ? array_filter($servers, fn(Server $server): bool => $server->renews() && CustomServices::never($server, $this->providers) === null)
            : [];
        $onSale = $this->onSale(array_diff_key($servers, $builds));
        foreach ($picking as $id => $serverId) {
            $picks[$id] = isset($builds[$serverId]) ? null : $onSale[$serverId] ?? new Collection();
        }

        return $picks;
    }

    /**
     * The customer's services the bot's «♻️ تمدید سرویس» lists, newest first: active or ended, no free test and none the
     * wallet pays as it is used — on a plan, or without one, to pick one. Whether its own plan still renews it, another
     * of its server may (a plan that gives nothing any more picks among the others: renewsWith()), an agent's traffic
     * covers one, or a plan is on sale for one to pick, is checked when its renewal is opened.
     *
     * @return Builder<Subscription>
     */
    public static function candidates(int $userId): Builder
    {
        return Subscription::query()
            ->where('user_id', $userId)
            ->whereIn('status', array_map(static fn(SubscriptionStatus $status): string => $status->value, [...self::RENEWABLE, SubscriptionStatus::Frozen]))
            ->where('is_test', false)
            ->where('metered', false)
            ->latest('id');
    }

    /**
     * Whether the service renews on a plan its customer picks: it has none, and may be renewed (renewable()).
     */
    public static function picksPlan(Subscription $subscription): bool
    {
        return $subscription->plan_id === null && self::renewable($subscription);
    }

    /**
     * Whether its customer may renew the service at all, as candidates() asks the database: active or ended — not switched
     * off by support, which a renewal would undo, nor gone from its panel —, no free test, and none the wallet pays as it
     * is used, which has no term.
     */
    private static function renewable(Subscription $subscription): bool
    {
        return in_array($subscription->status, self::RENEWABLE, true) && !$subscription->is_test && !$subscription->isMetered();
    }

    /**
     * What keeps a service that may be renewed (renewable()) from it now, whatever its plan: its server's services frozen —
     * the service with them, or still to run again —, or the owner having closed its server's renewals. Null for nothing,
     * and for one that is not renewed at all.
     */
    private static function heldBack(Subscription $subscription): ?RenewalRefusal
    {
        $frozen = $subscription->isFrozen() && !$subscription->is_test;

        return match (true) {
            !$frozen && !self::renewable($subscription) => null,
            $frozen || $subscription->server->isFrozen() => RenewalRefusal::Frozen,
            !$subscription->server->renews() => RenewalRefusal::Closed,
            default => null,
        };
    }

    /**
     * The active plans offered in renewals that give one something, by each of the servers given that they are sold on —
     * read once (sold()). In an agent's shop the agent's traffic must cover the plan, as for any renewal
     * (ServerSelector::coverage()) — with what the renewals a renewal of `$for` replaces give back counted (coveredWith()).
     *
     * @param array<int, Server> $servers By id
     * @return array<int, Collection<int, Plan>>
     */
    private function onSale(array $servers, ?Subscription $for = null): array
    {
        [$byServer, $covered] = $this->sold($servers);
        $freed = null;
        foreach ($byServer as $serverId => $plans) {
            $byServer[$serverId] = $plans->filter(function (Plan $plan) use ($covered, $for, &$freed): bool {
                return $covered[$plan->id] || ($for !== null && $this->coveredWith($plan, $freed ??= $this->takeBacks->freed($for)));
            })->values();
        }

        return $byServer;
    }

    /**
     * The active plans offered in renewals («در تمدید») that give one something — none the wallet pays as used —, by each
     * of the servers given that they are sold on, with their entry there — read once for them all —, and whether an
     * agent's traffic covers each as it stands, by plan id (ServerSelector::coverage()). A plan only renewed («در خرید»
     * off) is among them. Whether a server could take a new sale now (its room, its switch, its inbounds) is no matter: a
     * renewal makes no new client — but on a package server only a plan whose package there still renews it, and on one
     * whose panel holds no traffic limit only a plan without one (ServerSelector::renewalProblem()).
     *
     * @param array<int, Server> $servers By id
     * @return array{array<int, Collection<int, Plan>>, array<int, bool>}
     */
    private function sold(array $servers): array
    {
        if ($servers === []) {
            return [[], []];
        }
        $serverIds = array_keys($servers);
        $plans = Plan::active()
            ->where('for_renewal', true)
            ->whereHas('servers', static fn(Builder $entry) => $entry->whereIn('server_id', $serverIds))
            ->with(['servers' => static fn(Relation $entry) => $entry->whereIn('server_id', $serverIds)->with('inbounds')])
            ->get()
            ->filter(fn(Plan $plan): bool => self::renewsSomething($plan) && !$plan->isUsage() && $this->currencies->sells($plan));

        $byServer = [];
        foreach ($servers as $serverId => $server) {
            $byServer[$serverId] = $plans->filter(function (Plan $plan) use ($serverId, $server): bool {
                $entry = $plan->servers->first(static fn(PlanServer $entry): bool => (int) $entry->server_id === $serverId);

                return $entry !== null && $this->selector->renewalProblem($plan, $server, $entry) === null;
            })->values();
        }

        return [$byServer, $this->selector->coverage($plans)];
    }

    /**
     * Of `$plans` (on sale on `$server`), those a service there may be renewed onto with its client where it is: on a
     * server that sells fixed packages, any (each a package of the panel's, bought again: ProvisioningService::
     * renewPackage()); on one without inbounds (sold whole), any; else those whose entry there takes the same inbounds
     * as `$own`, the entry of the service's own plan there (ownEntries()) — both the whole server, or the same inbounds
     * picked. None while its own plan has no entry there: which inbounds its client is on is not known.
     *
     * @param Collection<int, Plan> $plans
     * @return list<Plan>
     */
    private function compatible(Server $server, ?PlanServer $own, Collection $plans): array
    {
        if ($this->soldWhole($server)) {
            return $plans->all();
        }
        if ($own === null) {
            return [];
        }
        $same = self::inboundsOf($own);

        return $plans->filter(static function (Plan $plan) use ($server, $same): bool {
            $entry = $plan->servers->first(static fn(PlanServer $entry): bool => (int) $entry->server_id === $server->id);

            return $entry !== null && self::inboundsOf($entry) === $same;
        })->values()->all();
    }

    /**
     * Whether any plan on the server is one its services may be renewed onto (compatible()): it sells fixed packages,
     * or has no inbounds (sold whole).
     */
    private function soldWhole(Server $server): bool
    {
        return $this->providers->sellsPackages($server) || !$this->providers->capabilities($server)->inbounds;
    }

    /**
     * The entries of the services' own plans on their servers, by service id, in one query — none asked for a server
     * whose every plan is one to renew onto (soldWhole()).
     *
     * @param array<int, Subscription> $subscriptions By id, each with a plan and read with its server
     * @return array<int, PlanServer>
     */
    private function ownEntries(array $subscriptions): array
    {
        $pairs = [];
        foreach ($subscriptions as $id => $subscription) {
            if (!$this->soldWhole($subscription->server)) {
                $pairs[$id] = [(int) $subscription->plan_id, (int) $subscription->server_id];
            }
        }
        if ($pairs === []) {
            return [];
        }
        $found = [];
        $entries = PlanServer::query()
            ->where(static function (Builder $query) use ($pairs): void {
                foreach (array_unique($pairs, SORT_REGULAR) as [$plan, $server]) {
                    $query->orWhere(static fn(Builder $pair) => $pair->where('plan_id', $plan)->where('server_id', $server));
                }
            })
            ->with('inbounds')
            ->orderBy('id')
            ->get();
        foreach ($entries as $entry) {
            $found[$entry->plan_id . ':' . $entry->server_id] ??= $entry;
        }
        $own = [];
        foreach ($pairs as $id => [$plan, $server]) {
            if (isset($found["{$plan}:{$server}"])) {
                $own[$id] = $found["{$plan}:{$server}"];
            }
        }

        return $own;
    }

    /**
     * The inbounds an entry sells on: null for the whole server, else the ids picked, in order.
     *
     * @return list<int>|null
     */
    private static function inboundsOf(PlanServer $entry): ?array
    {
        if ($entry->all_inbounds) {
            return null;
        }
        $ids = $entry->inbounds->map(static fn(ServerInbound $inbound): int => $inbound->id)->all();
        sort($ids);

        return $ids;
    }

    /**
     * The servers of these ids, by id, read in one go: a page of services is read without them.
     *
     * @param list<int> $ids
     * @return array<int, Server>
     */
    private static function serversOf(array $ids): array
    {
        return $ids === [] ? [] : Server::query()->whereKey($ids)->get()->keyBy('id')->all();
    }

    /**
     * What the renewal's checkout renews with (preview()) — the service's own plan, the plan named among its choices, or
     * the package named — or why there is none (refusal()), asked in RenewalRefusal's order after the method (its
     * callers' first question): whether its shop sells at all (an agent's whose selling is suspended renews nothing),
     * whether the wallet pays it as it is used (never renewed), whether its server renews any now (heldBack()), what is
     * named against the service's own plan (another plan only while plans may change on renewal), whether it may be
     * renewed now at all, its window, a renewal under way, then what is named among what it may pick — a service with a
     * plan whose own does not renew it now picks among the others. Nothing is priced. The builder and the plans on sale
     * are read once, and only when asked; the plans read come with it (picks()' list), none when unread.
     *
     * @return array{Plan|CustomPrice|RenewalRefusal, Collection<int, Plan>}
     */
    private function renewsWith(Subscription $subscription, int|CustomPrice|null $with): array
    {
        if (!$subscription->shop()->sells()) {
            return [RenewalRefusal::SellingSuspended, new Collection()];
        }
        if ($subscription->isMetered()) {
            return [RenewalRefusal::NotRenewable, new Collection()];
        }
        $held = self::heldBack($subscription);
        if ($held !== null) {
            return [$held, new Collection()];
        }
        $own = $this->planFor($subscription);
        if ($own !== null && $with instanceof CustomPrice) {
            return [RenewalRefusal::RenewsOnItsPlan, new Collection()];
        }
        $another = $own !== null && $with !== null && $with !== $own->id;
        if ($another && !$this->settings->planChange()) {
            return [RenewalRefusal::PlanNotOffered, new Collection()];
        }
        $builds = $own === null && $this->buildable($subscription);
        // The plans on sale are not read for a package the builder takes, nor for the own plan: nothing else is asked of
        // them then.
        $choices = ($own === null || $another) && !($builds && $with instanceof CustomPrice) ? $this->choices($subscription) : new Collection();

        return [match (true) {
            $own === null && !$builds && $choices->isEmpty() => RenewalRefusal::NotRenewable,
            !$this->window($subscription)->open => RenewalRefusal::NotYet,
            $this->orders->renewalUnderWay($subscription) => RenewalRefusal::UnderWay,
            $own !== null && !$another => $own,
            $with instanceof CustomPrice => $builds ? $with : RenewalRefusal::BuilderOff,
            $with === null => $builds ? RenewalRefusal::PickAPlanOrPackage : RenewalRefusal::PickAPlan,
            default => $choices->firstWhere('id', $with) ?? RenewalRefusal::PlanNotOffered,
        }, $choices];
    }

    /** A plan that gives a renewal something: a term or traffic. */
    private static function renewsSomething(Plan $plan): bool
    {
        return $plan->duration_hours > 0 || $plan->trafficBytes() > 0;
    }
}
