<?php

declare(strict_types=1);

namespace App\Modules\Store\Presenters;

use App\Modules\Catalog\DTO\CustomPrice;
use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\UsageWarnings;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Rewards\DTO\EarlyGifts;
use App\Modules\Subscriptions\DTO\ExtraOffer;
use App\Modules\Subscriptions\DTO\RenewalPreview;
use App\Modules\Subscriptions\DTO\RenewalReplaces;
use App\Modules\Subscriptions\DTO\RenewalWindow;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ServiceTerms;
use App\Modules\Subscriptions\Services\SubscriptionDirectory;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * A customer's service as their website shows it — as the shop last saw it on its panel (`synced_at`) — with what they
 * may do with it, its renewal's preview, and the extras it may buy. What it may do is judged by the caller for a whole
 * page at once (Store\Services\CustomerSubscriptions); its plan and server come loaded.
 */
final class SubscriptionPresenter
{
    /** What a renewal ahead of a package built, which names no plan, is called among the plans it replaces. */
    public const BUILT = 'سرویس دلخواه';

    /**
     * The service. The flags say what the customer may do now: `$autoRenewOffered` (its switch is offered, renewing
     * `$autoRenewDays` before its end), `$renewable` (on its own plan: CustomerRenewal::plansFor()), `$picksPlan` (one
     * without a plan, on a plan the customer picks or a package they build: CustomerRenewal::pickable()), `$planChange`
     * (one with a plan, onto another of its server too: CustomerRenewal::planChange()), `$renewalWindow` (whether any may
     * be renewed yet: CustomerRenewal::window()), `$extras` (each kind null when none may be bought), `$linkRotation`,
     * `$configsOffered` (its configs opened one by one: ServiceConfigs::offered()), `$configsInsideLink` (whether those
     * would be the ones inside its link: insideLink()), `$deletable` (SubscriptionActions::deleteOwn(): one metered, no
     * order of it open). `$removesAt` is when the shop removes it by itself (ServiceCleanup::removesAt(), a metered one's
     * MeteringSettings::removesAt()). `$ahead` is what a renewal of it replaces now — the renewals ahead of its period in
     * use (CustomerRenewal::replaces()). `$client` is what its panel was just asked, when it was (POST …/refresh): whether
     * it is connected. `$meter` is a metered service's meter (meter()), null for any other. `$early` is what renewing it
     * early brings now (EarlyRenewals), null for nothing.
     *
     * @param array{traffic: ExtraOffer|null, time: ExtraOffer|null, devices: ExtraOffer|null} $extras
     * @param array<string, mixed>|null $meter
     * @return array<string, mixed>
     */
    public static function present(Subscription $subscription, bool $autoRenewOffered, int $autoRenewDays, bool $renewable, bool $picksPlan, bool $planChange, RenewalReplaces $ahead, RenewalWindow $renewalWindow, array $extras, bool $linkRotation, bool $configsOffered, bool $configsInsideLink, ?Carbon $removesAt, ?ClientInfo $client = null, ?array $meter = null, bool $deletable = false, ?EarlyGifts $early = null): array
    {
        $plan = $subscription->plan;
        $server = $subscription->server;
        $deliverable = $subscription->deliverable();

        return [
            'id' => $subscription->id,
            'name' => $subscription->remote_name,
            'label' => $subscription->label,
            'status' => $subscription->status->value,
            // Frozen with its server: since when, and why, in the owner's words.
            'frozen' => $subscription->isFrozen() ? ['at' => $subscription->frozenSince()?->toIso8601String(), 'reason' => $server->freeze_reason] : null,
            'is_test' => $subscription->is_test,
            'claimed_at' => $subscription->claimed_at?->toIso8601String(),
            'plan' => $plan === null ? null : ['id' => $plan->id, 'name' => $plan->name],
            'server' => ['id' => $server->id, 'name' => $server->name],
            // What the customer is handed, as its server delivers: the link, the configs and the username and password
            // while the delivery has them — none once the panel no longer has the client, as what it handed out works no
            // more.
            'link' => $deliverable->link,
            'configs' => $deliverable->configs,
            // What it offers to open one by one (GET …/configs): those handed over, or — never in `configs` — the ones
            // inside its link, said only while they are offered.
            'configs_offered' => $configsOffered,
            'configs_inside_link' => $configsOffered && $configsInsideLink,
            'credentials' => SubscriptionDirectory::credentials($deliverable->credentials),
            'delivery' => $deliverable->delivery->value,
            'traffic' => self::traffic($subscription),
            'term' => self::term($subscription),
            'ended_at' => $subscription->ended_at?->toIso8601String(),
            'removes_at' => $removesAt?->toIso8601String(),
            'auto_renew' => ['on' => $subscription->auto_renew, 'offered' => $autoRenewOffered, 'days_before' => $autoRenewDays],
            'renewable' => $renewable,
            // Whether its server renews nothing now, or holds the service still: then none of the ways to renew it is
            // offered.
            'renewals_closed' => !$server->renews() || $subscription->isFrozen(),
            'picks_plan' => $picksPlan,
            'plan_change' => $planChange,
            'renewal_ahead' => self::ahead($subscription, $ahead),
            'renewal_window' => [
                'open' => $renewalWindow->open,
                'opens_at' => $renewalWindow->opensAt?->toIso8601String(),
                'days_before' => $renewalWindow->daysBefore,
                'traffic_percent' => $renewalWindow->percent,
            ],
            'early_renewal' => $early === null ? null : ['until' => $early->until->toIso8601String(), 'gifts' => GiftPresenter::early($early)],
            // How many devices may use it at once (0: no limit), what extra devices raise.
            'devices' => $subscription->ip_limit,
            'extras' => ['traffic' => $extras['traffic'] !== null, 'time' => $extras['time'] !== null, 'devices' => $extras['devices'] !== null],
            'link_rotation' => $linkRotation,
            'next_period' => self::nextPeriod($subscription),
            'next_devices' => SubscriptionDirectory::nextDevices($subscription),
            'metered' => $subscription->isMetered(),
            'meter' => $meter,
            'deletable' => $deletable,
            'presence' => $client === null ? null : [
                'online' => $client->online,
                'last_online_at' => $client->lastOnlineAt === null ? null : Carbon::instance($client->lastOnlineAt)->utc()->toIso8601String(),
            ],
            'synced_at' => $subscription->last_synced_at?->toIso8601String(),
            'created_at' => $subscription->created_at?->toIso8601String(),
        ];
    }

    /**
     * «پرداخت به ازای مصرف»: a metered service's meter as its customer reads it. `used_bytes` is what it used since it was
     * made, `unbilled_bytes` what of it is not charged yet, `spent` what was charged for it in all; `covered_bytes` about
     * how much more the wallet pays for at its price before it is switched off.
     *
     * @param numeric-string $room What its customer's wallet can pay above the balance it is switched off at
     * @param UsageCharge|null $last Its last charge in money
     * @param bool $low Whether the wallet is under the shop's low-balance reminder (UsageWarnings::isLow())
     * @param numeric-string $resume The least top-up that switches it on again (Meter::resumeNeed()); 0 for none
     * @return array{state: string, used_bytes: int, unbilled_bytes: int, spent: string, gb_price: string|null, last_charge: array{amount: string, bytes: int, at: string|null}|null, off_at: string|null, covered_bytes: int, low: bool, resume_amount: string|null}
     */
    public static function meter(Subscription $subscription, MeterState $state, string $room, ?UsageCharge $last, bool $low, string $resume): array
    {
        $price = Meter::priceOf($subscription);

        return [
            'state' => $state->value,
            'used_bytes' => $subscription->meteredBytes(),
            'unbilled_bytes' => $subscription->meter_unbilled_bytes,
            'spent' => Money::normalize($subscription->meter_spent),
            'gb_price' => $price,
            'last_charge' => $last === null ? null : ['amount' => Money::normalize($last->amount), 'bytes' => $last->bytes, 'at' => $last->created_at?->toIso8601String()],
            'off_at' => $subscription->meter_off_at?->toIso8601String(),
            'covered_bytes' => $price === null ? 0 : UsageWarnings::covered($room, $price),
            'low' => $low,
            'resume_amount' => Money::isPositive($resume) ? $resume : null,
        ];
    }

    /**
     * A renewal of the service before it is paid: the plan — or the package the customer built, with its two prices and the
     * devices it gives —, what it costs the customer today (their price less their largest automatic discount, each
     * discount a line) and what that comes to where its price is written exactly in other currencies (`priced`:
     * Quote::priced(), what a way to pay in one of them asks; `{}` for none), the method it is by among those the shop
     * offers, the service as the renewal would leave it by that method, what it replaces (replaces()) and the gifts that
     * come with it.
     *
     * @return array<string, mixed>
     */
    public static function renewal(Subscription $subscription, RenewalPreview $preview): array
    {
        $with = $preview->with;

        return [
            'method' => $preview->method->value,
            'methods' => array_map(static fn(RenewalMethod $method): string => $method->value, $preview->methods),
            'plan' => $with instanceof CustomPrice ? null : PlanPresenter::terms($with),
            'custom' => $with instanceof CustomPrice ? [
                'gb' => $with->gb,
                'days' => $with->days,
                'devices' => $preview->package->ipLimit,
                'traffic_price' => $with->traffic,
                'days_price' => $with->time,
            ] : null,
            'price' => $preview->quote->amount(),
            'discounts' => DiscountLine::presentAll($preview->quote->lines()),
            'after' => [
                'term' => self::term($preview->after),
                'traffic' => self::traffic($preview->after),
                'next_period' => self::nextPeriod($preview->after),
                'devices' => $preview->after->ip_limit,
                'next_devices' => SubscriptionDirectory::nextDevices($preview->after),
            ],
            'replaces' => self::replaces($preview->replaces),
            'priced' => (object) $preview->quote->priced(),
            // «هدیه همراه خرید»: `after` has the days, traffic and devices of those surely the order's.
        ] + GiftPresenter::renewal($subscription, $preview->gifts);
    }

    /**
     * The renewals of the service bought whose period has not begun (`$ahead`, latest last): from when the period they
     * renew it for runs — the end of the period in use (CustomerRenewal::periodInUseEnd()), unknown while it waits for
     * its first connection —, how many, and the latest's plan (none for a package built); null for none, and for a
     * service its panel lost (Deleted: nothing runs on it any more — as the bot's service screen leaves it out).
     *
     * @return array{starts_at: string|null, count: int, plan_name: string|null}|null
     */
    private static function ahead(Subscription $subscription, RenewalReplaces $ahead): ?array
    {
        $latest = $ahead->orders === [] || $subscription->status === SubscriptionStatus::Deleted ? null : $ahead->orders[array_key_last($ahead->orders)];

        return $latest === null ? null : [
            'starts_at' => $subscription->awaitsFirstUse() ? null : CustomerRenewal::periodInUseEnd($subscription)?->toIso8601String(),
            'count' => count($ahead->orders),
            'plan_name' => $latest->plan?->name,
        ];
    }

    /**
     * What a renewal replaces, for its checkout to warn of before it is paid: how many renewals ahead, the hours (and
     * whole days, rounded up) and the traffic they take off the service (RenewalReplaces::takenBytes()), their plans
     * oldest first (BUILT for a package built), and the fingerprint the renewal is sent with (`expected_replaces`);
     * null for none.
     *
     * @return array{count: int, hours: int, days: int, bytes: int, plans: list<string>, fingerprint: string}|null
     */
    private static function replaces(RenewalReplaces $replaces): ?array
    {
        $hours = max(0, $replaces->hours);

        return $replaces->orders === [] ? null : [
            'count' => count($replaces->orders),
            'hours' => $hours,
            'days' => ServiceTerms::daysOf($hours),
            'bytes' => $replaces->takenBytes(),
            'plans' => array_map(static fn(Order $order): string => $order->plan->name ?? self::BUILT, $replaces->orders),
            'fingerprint' => $replaces->fingerprint,
        ];
    }

    /**
     * Its quota and what of it is used and left, in bytes (`remaining_bytes` null for unlimited).
     *
     * @return array{limit_bytes: int, used_bytes: int, remaining_bytes: int|null}
     */
    private static function traffic(Subscription $subscription): array
    {
        return [
            'limit_bytes' => $subscription->traffic_limit_bytes,
            'used_bytes' => $subscription->usedBytes(),
            'remaining_bytes' => $subscription->remainingBytes(),
        ];
    }

    /**
     * Its term: how long, when its clock started and when it ends — or that it waits for the first connection.
     *
     * @return array{duration_days: int, duration_hours: int, starts_at: string|null, expires_at: string|null, awaits_first_use: bool}
     */
    private static function term(Subscription $subscription): array
    {
        return [
            'duration_days' => ServiceTerms::daysOf($subscription->duration_hours),
            'duration_hours' => $subscription->duration_hours,
            'starts_at' => $subscription->starts_at?->toIso8601String(),
            'expires_at' => $subscription->expires_at?->toIso8601String(),
            'awaits_first_use' => $subscription->awaitsFirstUse(),
        ];
    }

    /**
     * A renewal's traffic queued behind the period in use: when that period ends, and the most traffic left then; null
     * for none (a device limit may still wait for it: SubscriptionDirectory::nextDevices()).
     *
     * @return array{ends_at: string, bytes: int}|null
     */
    private static function nextPeriod(Subscription $subscription): ?array
    {
        return $subscription->period_ends_at === null || $subscription->next_period_bytes === null ? null : [
            'ends_at' => $subscription->period_ends_at->toIso8601String(),
            'bytes' => $subscription->next_period_bytes,
        ];
    }

    /**
     * What of each extra (GB of traffic, days of time, devices) may be bought now: the unit price, the amounts offered
     * with their prices, the least and most that may be typed while any amount may, and the days devices are charged
     * for (their prices prorated to them); null for a kind none of which may be bought. Each price is the shop's
     * (`price`) beside what the customer's order is charged for it (`offer_price`: `$priced`, less their automatic
     * discount), with that `discount` — and, where its list writes it in another currency than Toman, what that comes to
     * there after the same discount (`offer_priced` for a unit, `priced` for each amount: Quote::priced() of its price as
     * written — `$exact` for an amount, as its order keeps it; `{}` for none, devices always).
     *
     * @param array{traffic: ExtraOffer|null, time: ExtraOffer|null, devices: ExtraOffer|null} $offers
     * @param \Closure(ExtraKind, string): Quote $priced What a price of the kind comes to for the customer
     * @param \Closure(ExtraKind, int): array<string, string> $exact An amount of the kind's price as its list writes it in other currencies
     * @return array{traffic: array<string, mixed>|null, time: array<string, mixed>|null, devices: array<string, mixed>|null}
     */
    public static function extras(array $offers, \Closure $priced, \Closure $exact): array
    {
        return [
            'traffic' => self::offer($offers['traffic'], ExtraKind::Traffic, $priced, $exact),
            'time' => self::offer($offers['time'], ExtraKind::Time, $priced, $exact),
            'devices' => self::offer($offers['devices'], ExtraKind::Devices, $priced, $exact),
        ];
    }

    /**
     * One kind's offer, each price with what it comes to. Its `discount` is the one its largest price takes — every
     * price's, but where rounding to whole Toman leaves two discounts taking as much off a small one. A unit's price as
     * written is its list's own (ExtraOffer::$price, in ExtraOffer::$currency) — devices none: their Toman is prorated to
     * a service's period, which a written price is not (Catalog\Services\ExactPrices::extra()).
     *
     * @param \Closure(ExtraKind, string): Quote $priced
     * @param \Closure(ExtraKind, int): array<string, string> $exact
     * @return array{price: string|null, offer_price: string|null, discount: array{source: string, label: string, percent: int|null, ends_at: string|null}|null, options: list<array{quantity: int, price: string, offer_price: string, priced: \stdClass}>, custom: array{min: int, max: int}|null, days: int|null, offer_priced: \stdClass}|null
     */
    private static function offer(?ExtraOffer $offer, ExtraKind $kind, \Closure $priced, \Closure $exact): ?array
    {
        if ($offer === null) {
            return null;
        }
        $price = $offer->unitPrice();
        $written = $kind === ExtraKind::Devices || $offer->price === null || $offer->currency->isBase() ? [] : [$offer->currency->value => $offer->price];
        $unit = $price === null ? null : $priced($kind, $price)->withExact($written);
        $largest = $unit;
        $options = [];
        foreach ($offer->choices() as $choice) {
            $quote = $priced($kind, $choice['price'])->withExact($exact($kind, $choice['quantity']));
            $options[] = $choice + ['offer_price' => $quote->amount(), 'priced' => (object) $quote->priced()];
            $largest = $largest === null || Money::compare($quote->base, $largest->base) > 0 ? $quote : $largest;
        }

        return [
            'price' => $price,
            'offer_price' => $unit?->amount(),
            'discount' => PlanPresenter::discount($largest?->automatic),
            'options' => $options,
            'custom' => $offer->typed() ? ['min' => $offer->min, 'max' => $offer->max] : null,
            'days' => $offer->days,
            'offer_priced' => (object) ($unit?->priced() ?? []),
        ];
    }
}
