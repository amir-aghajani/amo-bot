<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Services\PlanRepricer;
use App\Modules\Catalog\Services\SellingCurrencies;
use App\Modules\Metering\MeteredGates;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Subscriptions\DTO\ExtraOffer;
use App\Modules\Subscriptions\DTO\ExtraPrices;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Traffic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * «حجم، زمان و کاربر اضافه»: extra traffic, time or devices a customer buys for one of their services, in the bot or on
 * the website, at the service plan's own prices or else the shop's (ExtrasSettings), while the shop sells them. Paid
 * through the checkout (OrderService::openExtra()) and delivered by ProvisioningService::addExtra(), which asks what the
 * service itself may take (undeliverable()) again of the panel's numbers.
 *
 * A running or ended service takes them — none while its server's services are frozen, and no time while that server's
 * renewals are closed (Server::renews()); one paid before is delivered all the same (undeliverable()). Traffic needs a
 * quota and time left, time a term and traffic left, devices a limit the panel holds a client to and both left; one ended
 * on both counts needs a renewal. A server that sells fixed packages sells time alone, where its panel adds days. In an
 * agent's shop traffic is held to the agent's pool, and nothing is sold while its selling is suspended (Bot::sells()),
 * though one paid before is still delivered.
 *
 * A list in a currency whose rate is not usable (SellingCurrencies), or with a price past Package::PRICE_MAX Toman at the
 * rate now (TOO_MUCH), sells nothing meanwhile.
 */
final class CustomerExtras
{
    public const NOT_RUNNING = 'این سرویس فعال نیست؛ به پشتیبانی پیام بدهید.';
    /** Its server's services are frozen (Server::isFrozen()), or its renewals closed: no time is sold there. */
    public const FROZEN = 'سرویس‌های این سرور فعلا متوقف‌اند؛ وقتی دوباره راه افتادند امتحان کنید.';
    public const TIME_CLOSED = 'تمدید و خرید زمان برای سرویس‌های این سرور فعلا بسته است.';
    public const UNLIMITED = 'حجم این سرویس نامحدود است.';
    public const NO_TERM = 'زمان این سرویس نامحدود است.';
    public const TIME_OVER = 'زمان این سرویس تمام شده است؛ اول زمانش را بخرید یا سرویس را تمدید کنید.';
    public const TRAFFIC_OVER = 'حجم این سرویس تمام شده است؛ اول حجمش را بخرید یا سرویس را تمدید کنید.';
    /** A free test account takes nothing: it is removed once it ends. */
    public const TEST = 'اکانت تست حجم، زمان یا کاربر اضافه نمی‌گیرد؛ برای ادامه یک پلن بخرید.';
    public const UNLIMITED_DEVICES = 'تعداد کاربر این سرویس نامحدود است.';
    /** The service's panel does not hold a client to its IP limit (Capabilities::$ipLimit). */
    public const NO_DEVICE_LIMIT = 'سرور این سرویس تعداد کاربر را محدود نمی‌کند؛ کاربر اضافه برایش فروخته نمی‌شود.';
    /** The service's server sells fixed packages (Capabilities::$packages): what it sells on top of one, and when. */
    public const PACKAGE_TRAFFIC = 'این سرور پکیجی است؛ برای سرویس‌هایش حجم اضافه فروخته نمی‌شود.';
    public const PACKAGE_DEVICES = 'این سرور پکیجی است؛ برای سرویس‌هایش کاربر اضافه فروخته نمی‌شود.';
    public const PACKAGE_TIME = 'این سرور پکیجی است؛ برای سرویس‌هایش زمان اضافه فروخته نمی‌شود.';

    /** The service's panel holds no client to a traffic limit (Capabilities::$quota): a customer is told of no panel. */
    public const NO_QUOTA = 'برای سرویس‌های این سرور حجم اضافه فروخته نمی‌شود.';

    /** A price past the most a price may be at the rate now: never ordered. */
    public const TOO_MUCH = 'قیمت این مورد به نرخ الان بیشتر از حد مجاز می‌شود و فروخته نمی‌شود؛ به پشتیبانی پیام بدهید.';

    /** The shop sells none of the kind for the service now: its prices offer none, or an agent's pool covers none. */
    public const NOT_SOLD = 'این فروشگاه برای این سرویس %s نمی‌فروشد.';

    /** The states a service may take an extra in: one frozen since it was paid for too. */
    private const STATES = [SubscriptionStatus::Active, SubscriptionStatus::Expired, SubscriptionStatus::Frozen];

    public function __construct(
        private readonly ExtrasSettings $settings,
        private readonly ProviderRegistry $providers,
        private readonly Pricing $pricing,
        private readonly SellingCurrencies $currencies,
    ) {}

    /**
     * What the customer may buy of `$kind` for the service now (traffic held to an agent's pool, devices prorated to
     * what is left of the period in use), while the service may take it (refusal()); null for nothing.
     */
    public function offer(Subscription $subscription, ExtraKind $kind): ?ExtraOffer
    {
        return $this->offersFor([$subscription])[$subscription->id][$kind->value];
    }

    /**
     * offer() for a page of services, by id, reading the shop's prices and an agent's pool once.
     *
     * @param iterable<Subscription> $subscriptions
     * @return array<int, array{traffic: ExtraOffer|null, time: ExtraOffer|null, devices: ExtraOffer|null}>
     */
    public function offersFor(iterable $subscriptions): array
    {
        $enabled = $this->settings->enabled();
        $shopPrices = null;
        $pools = [];
        $offers = [];
        foreach ($subscriptions as $subscription) {
            $offers[$subscription->id] = ['traffic' => null, 'time' => null, 'devices' => null];
            // An agent's shop whose selling is suspended sells no extra (its delivery of one paid before asks
            // undeliverable()).
            if (!$enabled || !$subscription->shop()->sells()) {
                continue;
            }

            $prices = $this->settings->listFor($subscription->plan, $shopPrices);
            if (!$this->currencies->usable($prices->currency)) {
                continue;
            }
            foreach (ExtraKind::cases() as $kind) {
                $offer = $this->held($subscription, $kind, $prices, $pools);
                $offers[$subscription->id][$kind->value] = $offer->sells() && $offer->within(Package::PRICE_MAX) && $this->refusal($subscription, $kind) === null ? $offer : null;
            }
        }

        return $offers;
    }

    /** Why the customer cannot buy `$kind` for the service now, worded for them; null when they can. */
    public function refusal(Subscription $subscription, ExtraKind $kind): ?string
    {
        $server = $subscription->server;

        return $this->undeliverable($subscription, $kind) ?? match (true) {
            // Until the service itself runs: its panel may take a while to, once the server is let run.
            $server->isFrozen() || $subscription->isFrozen() => self::FROZEN,
            $kind === ExtraKind::Time && !$server->renews() => self::TIME_CLOSED,
            default => null,
        };
    }

    /**
     * Why the service cannot take `$kind` itself, worded for the customer; null when it can. The one rule of a delivery
     * (ProvisioningService::addExtra(), by the panel's numbers then): what was paid for before its server's renewals were
     * closed, or its services frozen, is given.
     */
    public function undeliverable(Subscription $subscription, ExtraKind $kind): ?string
    {
        if (!in_array($subscription->status, self::STATES, true)) {
            return self::NOT_RUNNING;
        }
        if ($subscription->is_test) {
            return self::TEST;
        }
        if ($subscription->isMetered()) {
            return MeteredGates::EXTRAS;
        }
        $panel = $this->providers->capabilities($subscription->server);

        return match ($kind) {
            ExtraKind::Traffic => match (true) {
                $panel->packages => self::PACKAGE_TRAFFIC,
                $subscription->traffic_limit_bytes === 0 => self::UNLIMITED,
                !$panel->quota => self::NO_QUOTA,
                $subscription->isExpiredByTime() => self::TIME_OVER,
                default => null,
            },
            ExtraKind::Time => match (true) {
                $panel->packages && !$panel->addDays => self::PACKAGE_TIME,
                !$subscription->hasTerm() => self::NO_TERM,
                $subscription->isExpiredByTraffic() => self::TRAFFIC_OVER,
                default => null,
            },
            ExtraKind::Devices => match (true) {
                $panel->packages => self::PACKAGE_DEVICES,
                // None was sold, or more than its panel holds, which is no limit there though the row keeps the number.
                $panel->devicesHeld($subscription->ip_limit) === 0 => self::UNLIMITED_DEVICES,
                !$panel->ipLimit => self::NO_DEVICE_LIMIT,
                $subscription->isExpiredByTime() => self::TIME_OVER,
                $subscription->isExpiredByTraffic() => self::TRAFFIC_OVER,
                default => null,
            },
        };
    }

    /**
     * The days extra devices are charged for, of the 30 their prices are set for — the days they last: what is left of
     * the period in use (CustomerRenewal::periodInUseEnd(); a part of a day counts as one, at least 1), the whole term
     * of a service waiting for its first connection, or the full 30 for one that never ends.
     */
    public static function deviceDays(Subscription $subscription): int
    {
        $end = CustomerRenewal::periodInUseEnd($subscription);

        return match (true) {
            $end !== null => max(1, intdiv(max(0, $end->getTimestamp() - Carbon::now()->getTimestamp()) + ServiceTerms::DAY - 1, ServiceTerms::DAY)),
            $subscription->duration_hours > 0 => ServiceTerms::daysOf($subscription->duration_hours),
            default => ExtraOffer::PERIOD_DAYS,
        };
    }

    /**
     * The extra devices bought for the term of a service still waiting for its first connection — delivered since its
     * device limit last went back to a package's (`ip_limit_reset_at`), and not taken back —, which a renewal keeps on
     * top of its package's (ServiceTerms::renewal()): they were charged for all of that term, none of which has run — and,
     * just as well, the devices given with the order that set that limit (devicesGiven()). Its delivery and its checkout's
     * preview ask the same. 0 for any other service, without a query.
     *
     * @param list<int> $dropped The renewals ahead the renewal replaces, by id: what they gave is off the service already
     */
    public static function devicesBought(Subscription $subscription, array $dropped = []): int
    {
        if (!$subscription->awaitsFirstUse()) {
            return 0;
        }

        return self::devicesGiven($subscription, $dropped) + (int) Order::query()
            ->where('subscription_id', $subscription->id)
            ->where('type', OrderType::ExtraDevices->value)
            ->where('status', OrderStatus::Fulfilled->value)
            ->whereNull('taken_back_at')
            ->when($subscription->ip_limit_reset_at !== null, static fn(Builder $query) => $query->where('fulfilled_at', '>', $subscription->ip_limit_reset_at))
            ->sum('devices');
    }

    /**
     * The devices that came as gifts (Rewards\Models\OrderGift) with the order that set the service's device limit, but
     * the `$dropped`: the renewal that last put it back to its package's (`ip_limit_reset_at`) — at once, or as the period
     * it was queued for began: the last delivered before that, given back since or not (its gifts went with it then) —,
     * else its purchase, or for a service that came without one its first renewal. The devices of a renewal queued behind
     * it, or kept on top of it, are that renewal's own.
     *
     * @param list<int> $dropped
     */
    private static function devicesGiven(Subscription $subscription, array $dropped): int
    {
        $orders = Order::query()
            ->where('subscription_id', $subscription->id)
            ->whereIn('type', [OrderType::Purchase->value, OrderType::Renewal->value])
            ->whereNotNull('fulfilled_at')
            ->whereKeyNot($dropped)
            ->orderBy('fulfilled_at')->orderBy('id')
            ->withSum(['gifts as gift_devices' => static fn(Builder $gift) => $gift
                ->where('kind', GiftKind::Devices->value)
                ->whereIn('status', [OrderGiftStatus::Due->value, OrderGiftStatus::Given->value])], 'amount')
            ->get();
        $standing = $orders->filter(static fn(Order $order): bool => $order->status === OrderStatus::Fulfilled && $order->taken_back_at === null);
        $resetAt = $subscription->ip_limit_reset_at;
        $set = $resetAt === null
            ? $standing->first(static fn(Order $order): bool => $order->type === OrderType::Purchase) ?? $standing->first()
            : $orders->last(static fn(Order $order): bool => $order->type === OrderType::Renewal
                && ($order->fulfilled_at?->lt($resetAt) === true || ($order->reset_ip_limit && $standing->contains($order))));

        return (int) $set?->getAttribute('gift_devices');
    }

    /**
     * What `$quantity` of `$kind` costs for the service, as offered now (offer()).
     *
     * @throws ValidationException 422 on `status` while the service cannot take it (refusal()), its shop sells nothing
     *                             (an agent's whose selling is suspended) or its list's currency is not usable now (in
     *                             the customer's words); on the kind's field (`gb`, `days`, `devices`) while the shop
     *                             sells none of it for the service, or not that much
     */
    public function quote(Subscription $subscription, ExtraKind $kind, int $quantity): string
    {
        if (!$subscription->shop()->sells()) {
            throw SellingSuspendedException::onStatus();
        }
        $problem = $this->refusal($subscription, $kind);
        if ($problem !== null) {
            throw ValidationException::on('status', $problem);
        }
        if ($this->settings->enabled()) {
            $list = $this->settings->listFor($subscription->plan);
            $paused = $this->currencies->refusal($list->currency);
            if ($paused !== null) {
                throw ValidationException::on('status', $paused->getMessage());
            }
            if (!$list->of($kind)->within(Package::PRICE_MAX)) {
                throw ValidationException::on('status', self::TOO_MUCH);
            }
        }

        $offer = $this->offer($subscription, $kind) ?? throw ValidationException::on($kind->field(), sprintf(self::NOT_SOLD, $kind->label()));
        $price = $offer->priceOf($quantity) ?? throw ValidationException::on($kind->field(), $this->notOffered($subscription, $kind, $offer));

        return Money::compare($price, PlanRepricer::PRICE_MAX) > 0 ? throw ValidationException::on('status', self::TOO_MUCH) : $price;
    }

    /**
     * The offer at the service's prices: devices prorated to what is left of the period in use (deviceDays()), time held
     * to the days that keep its end by the last day the shop keeps (ServiceTerms::daysLeft()), traffic held to the
     * agent's pool (read once per shop into `$pools`, by bot id).
     *
     * @param array<int, int> $pools
     */
    private function held(Subscription $subscription, ExtraKind $kind, ExtraPrices $prices, array &$pools): ExtraOffer
    {
        $offer = $prices->of($kind);
        if ($kind === ExtraKind::Devices) {
            return $offer->prorated(self::deviceDays($subscription));
        }
        if ($kind === ExtraKind::Time) {
            $days = ServiceTerms::daysLeft($subscription);

            return $days === null ? $offer : $offer->upTo($days);
        }
        $shop = $subscription->shop();
        if ($shop->isMain()) {
            return $offer;
        }

        return $offer->upTo($pools[$shop->id] ??= intdiv(max(0, $shop->trafficBalance()), Traffic::GIGABYTE));
    }

    /**
     * The refusal of an amount not on offer, listing what may be bought instead — each at what its order charges the
     * service's customer, who buys it: less their automatic discount (Pricing::extraOffer()), as the bot's buttons and
     * the website's `offer_price` show it —, in the style of the customer the work answers (CustomerPriceStyle).
     */
    private function notOffered(Subscription $subscription, ExtraKind $kind, ExtraOffer $offer): string
    {
        $automatic = $this->pricing->automatic($subscription->user);
        $style = CustomerPriceStyle::orCanonical();
        $listed = implode('، ', array_map(static fn(array $choice): string => $kind->words($choice['quantity']) . ' (' . $style->format(Pricing::extraOffer($automatic, $subscription, $kind, $choice['price'])->amount()) . ')', $offer->choices()));

        return match (true) {
            $offer->typed() && $listed !== '' => sprintf('این مقدار فروخته نمی‌شود؛ %s بین %s تا %s %s بنویسید، یا یکی از این‌ها را بخرید: %s.', $kind->label(), Persian::number($offer->min), Persian::number($offer->max), $kind->unit(), $listed),
            $offer->typed() => sprintf('این مقدار فروخته نمی‌شود؛ %s بین %s تا %s %s بنویسید.', $kind->label(), Persian::number($offer->min), Persian::number($offer->max), $kind->unit()),
            default => sprintf('این مقدار فروخته نمی‌شود؛ یکی از این‌ها را بخرید: %s.', $listed),
        };
    }
}
