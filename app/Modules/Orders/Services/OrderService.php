<?php

declare(strict_types=1);

namespace App\Modules\Orders\Services;

use App\Core\Database\Ledger;
use App\Core\Database\Transitions;
use App\Core\Exceptions\DomainRuleException;
use App\Core\Exceptions\RequestCrossedException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Agency\Exceptions\TrafficShortException;
use App\Modules\Agency\Services\AgencySettings;
use App\Modules\Agency\Services\AgencyStanding;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Catalog\DTO\CustomPrice;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\CustomServices;
use App\Modules\Discounts\Exceptions\DiscountCodeRefusedException;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\DTO\ManualOrder;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\ManualPayment;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\DeliveryTakenOverException;
use App\Modules\Orders\Exceptions\FirstPurchaseUsedException;
use App\Modules\Orders\Exceptions\RenewalUnderWayException;
use App\Modules\Orders\Exceptions\RequestKeyReusedException;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Orders\Exceptions\TooManyUnpaidOrdersException;
use App\Modules\Orders\Exceptions\UsageServiceOffException;
use App\Modules\Orders\Exceptions\WalletInDebtException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\RequestKey;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Exceptions\GiftsChangedException;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Services\GiftPromises;
use App\Modules\Rewards\Services\OrderGifts;
use App\Modules\Rewards\Services\OrderRewards;
use App\Modules\Subscriptions\DTO\RenewalPreview;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\RenewalAheadUnseenException;
use App\Modules\Subscriptions\Exceptions\SaleUnsureException;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceTerms;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use App\Modules\Subscriptions\Services\TakeBacks;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Users\Exceptions\InsufficientBalanceException;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Modules\Users\Services\WalletSettings;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Prices\PriceStyle;
use App\Support\Traffic;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * The order lifecycle: pending → paid → processing → fulfilled | failed, or cancelled unpaid.
 *
 * An order is made when the customer picks how to pay; picking again finds the same open order (open()). It keeps the
 * price it was made at (a Pricing quote), and the gifts its checkout showed (Rewards\Services\OrderGifts). Every move is
 * a compare-and-swap (Transitions): one payment pays the order, and only the process that claims it for delivery
 * (paid → processing) delivers it, so two approvals or two retries never deliver twice; a delivery whose process died
 * is resumed (resume()). Delivery makes or renews a service, adds extra
 * traffic, time or devices, credits the wallet or adds an agent's traffic; in an agent's shop it first draws the
 * traffic from the agent's pool and gives it back if the delivery fails. Outcomes go to the report group in the same
 * transaction. An agent's shop whose selling is suspended (Bot::sellsNow(), read afresh) orders nothing new — the
 * agent's own traffic is the main shop's —, while what was paid is still delivered.
 */
final class OrderService
{
    /** `orders.notes` of a cancelled order: support's cancel without a note, and an unpaid order that expired. */
    public const NOTE_CANCELLED_BY_SUPPORT = 'پشتیبانی این سفارش را لغو کرد';
    public const NOTE_EXPIRED = 'پرداخت در مهلت کامل نشد';

    /** A paid order nobody claimed for delivery this long was left by a process that died before it began. */
    public const STALE_PAID_MINUTES = 10;

    /**
     * A processing claim untouched for this long belongs to a process that died; the admin may retry it. A delivery
     * touches its order on the way to its panel calls (ProvisioningService::delivering()), so this is the longest it
     * leaves it untouched (ProvisioningService::LONGEST_SILENCE: about one call on the slowest panel), in whole minutes
     * and one more: taken over sooner, a delivery still under way would be stopped for the second, which gives it again.
     */
    public const STALE_PROCESSING_MINUTES = (ProvisioningService::LONGEST_SILENCE - ProvisioningService::LONGEST_SILENCE % 60) / 60 + 1;

    /** A retry that found the order taken: another process is delivering it, or just did. */
    public const DELIVERY_TAKEN = 'تحویل این سفارش همین حالا جای دیگری انجام شد یا در حال انجام است.';

    /** `orders.notes` of a delivery that broke on a bug rather than a panel's or a rule's refusal (the log has the detail). */
    public const DELIVERY_BROKEN = 'تحویل با خطای داخلی برنامه متوقف شد؛ جزئیات در لاگ برنامه است.';

    /** An order for a service whose row is gone since the screen it is ordered from was drawn (holding()). */
    public const SERVICE_GONE = 'این سرویس دیگر وجود ندارد.';

    /** A top-up the customer's wallet has no room for (WalletService::BALANCE_MAX). */
    public const WALLET_FULL = 'با این مبلغ، موجودی کیف پول از سقف ممکن آن بیشتر می‌شود؛ مبلغ کمتری وارد کنید.';

    /** The wallet line of a paid renewal not delivered (notRenewed()): «برگشت مبلغ سفارش تمدید #12 (تمدید انجام نشد)». */
    public const LINE_NOT_RENEWED = 'برگشت مبلغ سفارش تمدید #%d (تمدید انجام نشد)';

    /** The wallet line of a paid order the shop's own rule refused at its delivery (toWallet()). */
    public const LINE_NOT_DELIVERED = 'برگشت مبلغ سفارش #%d (سفارش انجام نشد)';

    /** What a delivery reads of an order, for a list of orders delivered one after another to read with them. */
    public const DELIVERY_RELATIONS = ['payments.method', 'user.ownBot', 'plan', 'server', 'subscription.server', 'subscription.user', 'subscription.plan'];

    /** The most unpaid orders a website customer may have open (each may hold a receipt picture on the host). */
    public const UNPAID_MAX = 5;

    /** The most times open() looks for the checkout's order again: each means another request of theirs just made one. */
    private const OPEN_TRIES = 10;

    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly TakeBacks $takeBacks,
        private readonly WalletService $wallet,
        private readonly TrafficPool $pool,
        private readonly WalletSettings $walletSettings,
        private readonly AgencySettings $agencySettings,
        private readonly AgencyStanding $standing,
        private readonly ShopReports $reports,
        private readonly CustomerNotifier $notifier,
        private readonly Pricing $pricing,
        private readonly CustomServices $custom,
        private readonly DiscountCodes $codes,
        private readonly GiftPromises $promises,
        private readonly OrderGifts $gifts,
        private readonly OrderRewards $rewards,
        private readonly ReferralService $referrals,
        private readonly MeteringSettings $metering,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The customer's purchase of the plan on the chosen server, at `$quote` (the checkout's, with its code) or else at
     * Pricing::purchase() without a code — or, made again with its key, the order that key came to. `$clientName` is
     * the name its buyer asked for (Subscriptions\Services\ClientNaming::requested()); null for the shop's pattern. A
     * «پرداخت به ازای مصرف» plan's price is its creation fee (0: a free order), and it is not bought while what the
     * wallet can pay is below zero (User::spendable(): an agent's credit counted) — its charges would grow the debt —, nor
     * while one of the customer's usage services is switched off for their wallet: the new one would be born off too.
     *
     * It is promised the shop's gifts that hold for it now (GiftPromises::purchase()), with `$gifts` what its checkout says
     * of them: the gifts picked, and the promise it showed (GiftAsk) — null from one that shows none, which takes what
     * holds. An open order found takes the gifts of this checkout, its latest.
     *
     * @throws RequestKeyReusedException the key came to an order of something else
     * @throws TooManyUnpaidOrdersException
     * @throws DiscountCodeRefusedException the code's last use was taken meanwhile
     * @throws TermTooLongException the plan's term would end the service past the last day the shop keeps
     * @throws WalletInDebtException a usage plan, while what the customer's wallet can pay is below zero
     * @throws UsageServiceOffException a usage plan, while one of the customer's usage services is off for their wallet
     * @throws GiftsChangedException the gifts it would get are no longer those `$gifts` says the checkout showed
     * @throws ValidationException 422 on `gift_picks`: a gift picked that no offer lets the customer pick for it
     */
    public function openPurchase(User $user, Plan $plan, Server $server, ?OrderKey $key = null, ?Quote $quote = null, ?string $clientName = null, ?GiftAsk $gifts = null): Order
    {
        return $this->open($user, OrderType::Purchase, fn(): Quote => $quote ?? $this->pricing->purchase($user, $plan, $server), ['plan_id' => $plan->id, 'server_id' => $server->id, 'client_name' => $clientName], static fn() => self::inTime($plan->duration_hours), $key, promises: fn(Quote $priced): GiftPromise => $this->promises->purchase($user, $plan, $server, $priced, $gifts), ask: $gifts, behind: !$plan->isUsage() ? null : function () use ($user): void {
            if (Money::compare($user->spendable(), 0) < 0) {
                throw new WalletInDebtException();
            }
            $off = $this->usageOffForWallet($user);
            if ($off !== null) {
                throw new UsageServiceOffException($off);
            }
        });
    }

    /**
     * The newest of `$user`'s «پرداخت به ازای مصرف» services switched off for their wallet (MeterState::OffForBalance: not
     * one switched off by support or frozen with its server, which no top-up switches on, nor one paused for an agent's
     * traffic); null for none.
     */
    private function usageOffForWallet(User $user): ?Subscription
    {
        $spendable = $user->spendable();

        return Subscription::query()
            ->where('user_id', $user->id)
            ->where('metered', true)
            ->where('status', SubscriptionStatus::Active->value)
            ->whereNotNull('meter_off_at')
            ->latest('id')
            ->get()
            ->first(fn(Subscription $service): bool => $this->metering->stateOf($service, $spendable) === MeterState::OffForBalance);
    }

    /**
     * The customer's purchase of a service they built («سرویس دلخواه»): `$gb` GB for `$days` days on the server picked,
     * with the builder's devices — an order of no plan carrying its own package (Order::package()) — at `$quote` or else
     * Pricing::custom() without a code; made again with its key, the order that key came to. `$clientName` as for
     * openPurchase().
     *
     * @throws ValidationException 422 on `gb` or `days` outside the builder's bounds, when it is priced here
     * @throws RequestKeyReusedException the key came to an order of something else
     * @throws TooManyUnpaidOrdersException
     * @throws DiscountCodeRefusedException the code's last use was taken meanwhile
     * @throws TermTooLongException the days would end the service past the last day the shop keeps
     */
    public function openCustomPurchase(User $user, int $gb, int $days, Server $server, ?OrderKey $key = null, ?Quote $quote = null, ?string $clientName = null): Order
    {
        $shape = ['server_id' => $server->id] + self::built($gb, $days) + ['client_name' => $clientName];

        return $this->open($user, OrderType::Purchase, fn(): Quote => $quote ?? $this->pricing->custom($user, $this->custom->quote($gb, $days), $server), $shape, static fn() => self::inTime($days * ServiceTerms::HOURS_A_DAY), $key, $this->builtDevices());
    }

    /**
     * A free service of the plan as a prize or gift (Rewards\Services\Rewards): always a new order at no price, `pricing`
     * gift (so it is no purchase of the customer's), settled by the wallet row and delivered as any purchase.
     *
     * @throws SellingSuspendedException in an agent's shop whose selling is suspended
     * @throws TermTooLongException the plan's term would end the service past the last day the shop keeps
     */
    public function openGift(User $user, Plan $plan, Server $server): Order
    {
        // Read afresh, as the gift's eligibility and Rewards::give() read the shop.
        SellingSuspendedException::unlessSelling($user->shop());
        self::inTime($plan->duration_hours);

        return Order::query()->create([
            'user_id' => $user->id,
            'type' => OrderType::Purchase,
            'status' => OrderStatus::Pending,
            'plan_id' => $plan->id,
            'server_id' => $server->id,
            'amount' => '0.00',
            'pricing' => OrderPricing::Gift,
        ]);
    }

    /**
     * A purchase support makes by hand for the customer (ManualOrders): `$manual`'s plan, or support's own numbers carried
     * on the order as a built one's are (Order::package()), on its server, at its amount — a free one at no price and
     * `pricing` gift, as openGift() makes one (no purchase of the customer's) —, with who made it and their note. Never an
     * open order of the same thing found, as open() finds one: each is made anew, its key kept with it in the same
     * transaction — or, made again with its key, the order that key came to, whatever became of it. A paid one of a plan is
     * promised the shop's gifts as a purchase of the customer's own at that amount is, unless support left them out
     * (ManualOrder::takesGifts()).
     *
     * @throws GiftsChangedException the gifts it would get are no longer those support's screen showed
     * @throws RequestKeyReusedException the key came to an order of something else, or was first sent with another way to pay
     * @throws TermTooLongException its term would end the service past the last day the shop keeps
     * @throws ValidationException 422 on `gift_picks`: a gift picked that no offer lets the customer pick for it
     */
    public function openManual(User $user, ManualOrder $manual, OrderKey $key): Order
    {
        $shape = $manual->shape();
        $ask = $manual->takesGifts() ? $manual->gifts : new GiftAsk();
        $asked = $shape + ['gift_picks' => $ask->text()];
        $keyed = $this->keyed($user, $key->key);
        if ($keyed !== null) {
            return self::same($user, $keyed, $key, OrderType::Purchase, $asked);
        }
        self::inTime($manual->package()->hours);
        $promise = $manual->plan !== null && $manual->takesGifts()
            ? $this->manualGifts($user, $manual->plan, $manual->server, Money::normalize($manual->amount), $ask)
            : GiftPromise::none();

        try {
            return $this->db->transaction(function () use ($user, $manual, $key, $shape, $promise, $ask): Order {
                OrderGifts::lock($promise->offerIds(capped: true));
                $order = Order::query()->create([
                    'user_id' => $user->id,
                    'type' => OrderType::Purchase,
                    'status' => OrderStatus::Pending,
                    'amount' => Money::normalize($manual->amount),
                    'pricing' => $manual->payment === ManualPayment::Free ? OrderPricing::Gift : OrderPricing::Regular,
                    'created_by' => $manual->by,
                    'support_note' => $manual->note,
                ] + $shape);
                $this->gifts->keep($order, $promise, $ask);
                RequestKey::query()->create(['user_id' => $user->id, 'key' => $key->key, 'order_id' => $order->id, 'payment_method_id' => $key->method]);

                return $order;
            }, Ledger::ATTEMPTS);
        } catch (UniqueConstraintViolationException $e) {
            // The same request made at the same moment kept its key first: its order is the answer.
            $keyed = $this->keyed($user, $key->key) ?? throw $e;

            return self::same($user, $keyed, $key, OrderType::Purchase, $asked);
        }
    }

    /**
     * The gifts a paid order support makes by hand of the plan, at that amount, gets if it is made now: what its screen
     * shows and openManual() keeps.
     *
     * @param numeric-string $amount
     */
    public function manualGifts(User $user, Plan $plan, Server $server, string $amount, GiftAsk $ask): GiftPromise
    {
        return $this->promises->purchase($user, $plan, $server, new Quote($amount, OrderPricing::Regular), $ask);
    }

    /** Whether a top-up of `$amount` Toman is within the wallet settings' bounds. */
    public function topUpAllowed(int $amount): bool
    {
        return $amount >= $this->walletSettings->topUpMin() && $amount <= WalletSettings::TOPUP_MAX;
    }

    /**
     * The top-up bounds (topUpAllowed()) worded for the customer: in `$style`, else in the style of the customer the work
     * answers (CustomerPriceStyle), full Toman outside one.
     */
    public function topUpBounds(?PriceStyle $style = null): string
    {
        $style ??= CustomerPriceStyle::orCanonical();

        return 'مبلغ شارژ باید بین ' . $style->format($this->walletSettings->topUpMin()) . ' و ' . $style->format(WalletSettings::TOPUP_MAX) . ' باشد.';
    }

    /**
     * A wallet top-up of `$amount` Toman, never discounted — or, made again with its key, the order that key came to
     * (the bounds are only checked for a new order).
     *
     * @throws ValidationException 422 on `amount` outside the bot settings' bounds
     * @throws RequestKeyReusedException the key came to an order of something else
     * @throws TooManyUnpaidOrdersException
     */
    public function openTopUp(User $user, int $amount, ?OrderKey $key = null): Order
    {
        return $this->open($user, OrderType::WalletTopUp, static fn(): Quote => new Quote(Money::normalize($amount), OrderPricing::Regular), ['amount' => $amount], function () use ($amount): void {
            if (!$this->topUpAllowed($amount)) {
                throw ValidationException::on('amount', $this->topUpBounds());
            }
        }, $key, behind: static function () use ($user, $amount): void {
            if (!WalletService::hasRoom($user, $amount)) {
                throw ValidationException::on('amount', self::WALLET_FULL);
            }
        });
    }

    /** Whether an agent may buy `$gb` GB of traffic at once (the agency settings' bounds). */
    public function trafficAllowed(int $gb): bool
    {
        return $gb >= $this->agencySettings->trafficMin() && $gb <= AgencySettings::TRAFFIC_MAX_GB;
    }

    /**
     * `$gb` GB of traffic an agent buys for their bot, at their level's price per GB (never discounted).
     *
     * @throws ValidationException 422 on `gb` outside the agency program's bounds
     */
    public function openTraffic(User $agent, int $gb): Order
    {
        $level = $agent->agencyLevel ?? throw new \LogicException("User #{$agent->id} is not an agent.");
        if (!$this->trafficAllowed($gb)) {
            throw ValidationException::on('gb', 'حجم باید بین ' . Persian::number($this->agencySettings->trafficMin()) . ' و ' . Persian::number(AgencySettings::TRAFFIC_MAX_GB) . ' گیگابایت باشد.');
        }

        return $this->open($agent, OrderType::Traffic, static fn(): Quote => new Quote($level->priceOf($gb), OrderPricing::Regular), ['traffic_bytes' => Traffic::bytesOfGb($gb)]);
    }

    /**
     * The renewal `$preview` shows (CustomerRenewal::preview()), ordered by its method: on its plan (openRenewal()) or
     * with the package built (openCustomRenewal()), at `$quote` (the checkout's, with its code) or else its own — with
     * `$replacesSeen`, the renewals ahead the checkout warned of (its `replaces`, RenewalReplaces::ids(), once the door
     * found them the ones it drew: their fingerprint), as openRenewalOf() keeps them; on its plan, with the gifts `$gifts`
     * asks for (openRenewal()).
     *
     * @param list<int>|null $replacesSeen
     * @throws ValidationException 422 on `status`: the service is no longer the customer's
     * @throws RenewalUnderWayException
     * @throws RequestKeyReusedException the key came to an order of something else
     * @throws TooManyUnpaidOrdersException
     * @throws DiscountCodeRefusedException the code's last use was taken meanwhile
     */
    public function openPreviewed(User $user, Subscription $subscription, RenewalPreview $preview, ?OrderKey $key = null, ?Quote $quote = null, ?array $replacesSeen = null, ?GiftAsk $gifts = null): Order
    {
        $with = $preview->with;
        $quote ??= $preview->quote;

        return $with instanceof CustomPrice
            ? $this->openCustomRenewal($user, $subscription, $with->gb, $with->days, $preview->method, $key, $quote, $replacesSeen)
            : $this->openRenewal($user, $subscription, $with, $preview->method, $key, $quote, $replacesSeen, $gifts);
    }

    /**
     * The customer's renewal of the service on `$plan` (its own, another of its server it may change to, or one picked
     * for a service without one) by `$method`, at `$quote` or else Pricing::renewal() — locked, refused while another
     * renewal is under way or the service is no longer theirs, and made again with its key as openRenewalOf() says;
     * keeping the renewals ahead its checkout showed (`$replacesSeen`) as openRenewalOf() does. It is promised the shop's
     * gifts that hold for it (GiftPromises::renewal()), `$gifts` as for openPurchase().
     *
     * @param list<int>|null $replacesSeen
     * @throws ValidationException 422 on `status`: the service is no longer the customer's
     * @throws RenewalUnderWayException
     * @throws RequestKeyReusedException the key came to an order of something else
     * @throws TooManyUnpaidOrdersException
     * @throws DiscountCodeRefusedException the code's last use was taken meanwhile
     * @throws GiftsChangedException the gifts it would get are no longer those `$gifts` says the checkout showed
     */
    public function openRenewal(User $user, Subscription $subscription, Plan $plan, RenewalMethod $method, ?OrderKey $key = null, ?Quote $quote = null, ?array $replacesSeen = null, ?GiftAsk $gifts = null): Order
    {
        $promises = fn(Quote $priced): GiftPromise => $this->promises->renewal($user, $subscription, $plan, $priced, $gifts);

        return $this->openRenewalOf($user, $subscription, ['plan_id' => $plan->id], $method, fn(): Quote => $quote ?? $this->pricing->renewal($user, $subscription, $plan), $key, ['replaces_seen' => self::seen($replacesSeen)], $promises, $gifts);
    }

    /**
     * The customer's renewal of a service without a plan with a package they build («سرویس دلخواه»): `$gb` GB for
     * `$days` days with the builder's devices, by `$method` — an order of no plan carrying its own package
     * (Order::package()), so the service keeps having none — at `$quote` or else Pricing::renewal() of the builder's
     * price — locked, refused while another renewal is under way or the service is no longer theirs, and made again with
     * its key as openRenewalOf() says. The builder's devices are what a new order carries, not what tells it apart
     * (builtDevices()), and so are the renewals ahead its checkout showed (`$replacesSeen`, openRenewalOf()).
     *
     * @param list<int>|null $replacesSeen
     * @throws ValidationException 422 on `gb` or `days` outside the builder's bounds, when it is priced here; on
     *                             `status`: the service is no longer the customer's
     * @throws RenewalUnderWayException
     * @throws RequestKeyReusedException the key came to an order of something else
     * @throws TooManyUnpaidOrdersException
     * @throws DiscountCodeRefusedException the code's last use was taken meanwhile
     */
    public function openCustomRenewal(User $user, Subscription $subscription, int $gb, int $days, RenewalMethod $method, ?OrderKey $key = null, ?Quote $quote = null, ?array $replacesSeen = null): Order
    {
        $price = fn(): Quote => $quote ?? $this->pricing->renewal($user, $subscription, $this->custom->quote($gb, $days));

        return $this->openRenewalOf($user, $subscription, ['plan_id' => null] + self::built($gb, $days), $method, $price, $key, $this->builtDevices() + ['replaces_seen' => self::seen($replacesSeen)]);
    }

    /**
     * `$quantity` GB, days or devices of an extra for the customer's service, at `$quote` or else `$price` less the
     * automatic discount (Pricing::extra()) — its price as written in other currencies taken with it here
     * (Pricing::extraExact(): only this knows the quantity a door's quote is of) — under the service's row lock, while
     * it is still theirs (holding()).
     *
     * @throws ValidationException 422 on `status`: the service is no longer the customer's
     * @throws RequestKeyReusedException the key came to an order of something else
     * @throws TooManyUnpaidOrdersException
     * @throws DiscountCodeRefusedException the code's last use was taken meanwhile
     */
    public function openExtra(User $user, Subscription $subscription, ExtraKind $kind, int $quantity, string $price, ?OrderKey $key = null, ?Quote $quote = null): Order
    {
        // The service tells the order apart; its plan (none for a service added by its link or built) is only shown
        // with the order (Order::packageName()), so a request made again after the service got a plan is the same one.
        $shape = ['subscription_id' => $subscription->id] + $kind->columns($quantity);

        $priced = fn(): Quote => ($quote ?? $this->pricing->extra($user, $subscription, $kind, $price))->withExact($this->pricing->extraExact($subscription, $kind, $quantity));

        return $this->open($user, $kind->orderType(), $priced, $shape, static fn() => self::holding($user, $subscription), $key, ['plan_id' => $subscription->plan_id]);
    }

    /**
     * Whether a renewal of the service by its owner is under way: its receipt with support, paid and being delivered, or
     * failed and waiting for support's retry. A renewal still payable (Order::payable()) is not under way, nor one a
     * previous owner left — it is never delivered onto a service that changed hands (Order::serviceChangedHands()).
     */
    public function renewalUnderWay(Subscription $subscription): bool
    {
        return $this->renewalsUnderWay([$subscription])[$subscription->id];
    }

    /**
     * renewalUnderWay() for a page of services, by id, in one query.
     *
     * @param iterable<Subscription> $subscriptions
     * @return array<int, bool>
     */
    public function renewalsUnderWay(iterable $subscriptions): array
    {
        $owners = [];
        foreach ($subscriptions as $subscription) {
            $owners[$subscription->id] = (int) $subscription->user_id;
        }
        $orders = $owners === [] ? [] : Order::query()
            ->whereIn('subscription_id', array_keys($owners))
            ->whereIn('user_id', array_values(array_unique($owners)))
            ->where('type', OrderType::Renewal->value)
            ->where(static function (Builder $query): void {
                $query->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Processing->value, OrderStatus::Failed->value])
                    ->orWhere(static fn(Builder $pending) => $pending
                        ->where('status', OrderStatus::Pending->value)
                        ->whereHas('payments', static fn(Builder $payment) => $payment->where('status', PaymentStatus::AwaitingReview->value)));
            })
            ->distinct()
            ->get(['subscription_id', 'user_id']);
        $underWay = array_fill_keys(array_keys($owners), false);
        foreach ($orders as $order) {
            $id = (int) $order->subscription_id;
            $underWay[$id] = $underWay[$id] || $owners[$id] === (int) $order->user_id;
        }

        return $underWay;
    }

    /**
     * An automatic renewal's order (AutoRenewal::claim()) by `$method` — the shop's default for automatic renewal
     * (RenewalSettings::defaultMethod()) —, at Pricing::renewal() without a code, with the gifts that hold for it — of an
     * offer that lets the customer choose, the first. In the caller's transaction (AutoRenewal::claim()), which locked
     * those with a cap of the running offers of a renewal it read (`$offers`; null: read here) before anything else.
     *
     * @param Collection<int, GiftOffer>|null $offers
     * @throws SellingSuspendedException in an agent's shop whose selling is suspended (AutoRenewal::due() lists none there)
     */
    public function createRenewal(User $user, Subscription $subscription, Plan $plan, RenewalMethod $method = RenewalMethod::Extend, ?Collection $offers = null): Order
    {
        SellingSuspendedException::unlessSelling($user->shop());
        $quote = $this->pricing->renewal($user, $subscription, $plan);

        $order = Order::query()->create([
            'user_id' => $user->id,
            'type' => OrderType::Renewal,
            'status' => OrderStatus::Pending,
            'plan_id' => $plan->id,
            'subscription_id' => $subscription->id,
            'renewal_method' => $method,
        ] + $quote->attributes());
        $this->gifts->keep($order, $this->promises->renewal($user, $subscription, $plan, $quote, offers: $offers), new GiftAsk());

        return $order;
    }

    /**
     * Claims the order for a payment that succeeded (pending → paid). False when it is no longer pending; PaymentService
     * then rolls the payment back. Delivery is a separate step (deliver()) after the commit. A purchase takes its place
     * among its customer's here, inside the settlement's transaction (User::takePaidTurn()): which one is their first is
     * settled with the payment, not by a clock (boughtBefore()). Their row is locked after the order's and the payment's,
     * as a refund's wallet line and a referral's commission take it.
     */
    public function markPaid(Order $order): bool
    {
        return Transitions::move($order, 'status', [OrderStatus::Pending], OrderStatus::Paid, $order->type === OrderType::Purchase ? ['paid_turn' => User::takePaidTurn($order->user_id)] : []);
    }

    /**
     * Delivers a paid order, a failed one again (support's retry), or a stale claim. The claim → processing makes two
     * deliveries impossible. True when this call delivered (to fulfilled or failed); false when another process has it.
     *
     * The order is fulfilled in the same transaction that writes what it delivered. A panel's or a rule's refusal fails
     * the order with that reason; any other exception fails it with DELIVERY_BROKEN and is rethrown.
     */
    public function deliver(Order $order): bool
    {
        // One that failed had what its referral earns looked at as it failed.
        $failed = $order->status === OrderStatus::Failed;

        return $this->claim($order, [OrderStatus::Paid, OrderStatus::Failed]) && ($failed ? $this->carryOut($order) : $this->carryOutEarning($order));
    }

    /**
     * Delivers an order a dead process left behind (isStale()), as deliver() would — never a failed one, which waits for
     * support. True when this call delivered.
     */
    public function resume(Order $order): bool
    {
        return self::isStale($order) && $this->claim($order, [OrderStatus::Paid]) && $this->carryOutEarning($order);
    }

    /**
     * Records a renewal or an extra that reached its panel without being recorded, found by another change of its service
     * (ProvisioningService::settle()) — by its retry's path: claimed from failed, or from a dead process's processing
     * (claim()), delivered by `$record` (the change as kept, recorded under that change's hold) with the pool, report,
     * rewards and standing of any delivery (carryOut()), and its customer told as a retry tells them
     * (OrderActions::retry(): CustomerNotifier::paymentSettled()). False when it cannot be claimed: a delivery of it may
     * still be under way.
     *
     * @param \Closure(\Closure(Subscription, array<int, int>): void): void $record
     */
    public function settle(Order $order, \Closure $record): bool
    {
        $failed = $order->status === OrderStatus::Failed;
        if (!$this->claim($order, [OrderStatus::Failed])) {
            return false;
        }
        $failed ? $this->carryOut($order, $record) : $this->carryOutEarning($order, $record);
        $payment = $order->refresh()->load('payments')->paidBy();
        if ($order->status === OrderStatus::Fulfilled && $payment !== null) {
            $this->notifier->paymentSettled($payment->setRelation('order', $order));
        }

        return true;
    }

    /** Cancels an unpaid order with `$reason` as its notes. True when this call cancelled it. */
    public function cancel(Order $order, string $reason): bool
    {
        return Transitions::move($order, 'status', [OrderStatus::Pending], OrderStatus::Cancelled, ['notes' => $reason]);
    }

    /**
     * Paid and untouched for STALE_PAID_MINUTES, or processing and untouched for STALE_PROCESSING_MINUTES: its process
     * died (Order::stale() as a query, which no order without `updated_at` matches either).
     */
    public static function isStale(Order $order): bool
    {
        $minutes = match ($order->status) {
            OrderStatus::Paid => self::STALE_PAID_MINUTES,
            OrderStatus::Processing => self::STALE_PROCESSING_MINUTES,
            default => null,
        };

        return $minutes !== null && $order->updated_at?->lessThanOrEqualTo(now()->subMinutes($minutes)) === true;
    }

    /** The order the customer's Idempotency-Key came to; null for none. */
    public function keyed(User $user, string $key): ?Order
    {
        return Order::query()->whereIn('id', RequestKey::query()->select('order_id')->where('user_id', $user->id)->where('key', $key))->first();
    }

    /**
     * A renewal of the service by `$method`, of `$shape` (what it renews with: a plan, or a built package), at `$price`.
     * The method is part of the order's shape: an open renewal by another method is not this one. The service's row is
     * locked first (holding()), as automatic renewal locks it (AutoRenewal::claim()), and none is opened while another
     * renewal is under way — it would be paid twice. Made again with its key: the key's order, under way or not. The
     * renewals ahead its checkout showed (`replaces_seen`, among `$attributes`) are no part of its shape: an open order
     * found takes the ones its latest checkout showed — its delivery replaces those alone (ProvisioningService::renew()).
     *
     * @param array<string, int|string|null> $shape
     * @param \Closure(): Quote $price
     * @param array<string, int|list<int>|null> $attributes What a new order carries besides its shape (open())
     * @param (\Closure(Quote): GiftPromise)|null $promises The gifts it is promised (open())
     * @throws ValidationException 422 on `status`: the service is no longer the customer's
     * @throws RenewalUnderWayException
     * @throws RequestKeyReusedException
     * @throws TooManyUnpaidOrdersException
     * @throws DiscountCodeRefusedException
     */
    private function openRenewalOf(User $user, Subscription $subscription, array $shape, RenewalMethod $method, \Closure $price, ?OrderKey $key, array $attributes = [], ?\Closure $promises = null, ?GiftAsk $ask = null): Order
    {
        $shape += ['subscription_id' => $subscription->id, 'renewal_method' => $method->value];

        return $this->open($user, OrderType::Renewal, $price, $shape, function () use ($user, $subscription): void {
            self::holding($user, $subscription);
            if ($this->renewalUnderWay($subscription)) {
                throw new RenewalUnderWayException($subscription);
            }
        }, $key, $attributes, $promises, $ask);
    }

    /**
     * Lock the service's row — as automatic renewal (AutoRenewal::claim()) and a transfer (ServiceTransfers::transfer())
     * lock it, so a transfer sees an order opened at the same moment — and refuse while it is no longer the customer's
     * since the screen it is ordered from was drawn: given away or handed over by support (MOVED_ON), or gone
     * (SERVICE_GONE).
     *
     * @throws ValidationException 422 on `status`
     */
    private static function holding(User $user, Subscription $subscription): void
    {
        $owner = Subscription::query()->whereKey($subscription->id)->lockForUpdate()->value('user_id');
        if ($owner === null) {
            throw ValidationException::on('status', self::SERVICE_GONE);
        }
        if ((int) $owner !== (int) $user->id) {
            throw ValidationException::on('status', ServiceTransfers::MOVED_ON);
        }
    }

    /**
     * The renewals ahead a checkout showed, as an order keeps them: their ids, each once, in order; null for none.
     *
     * @param list<int>|null $ids
     * @return list<int>|null
     */
    private static function seen(?array $ids): ?array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids ?? [])));
        sort($ids);

        return $ids === [] ? null : $ids;
    }

    /**
     * What tells an order of a built package apart (Order::package()): its traffic and its days.
     *
     * @return array{traffic_bytes: int, days: int}
     */
    private static function built(int $gb, int $days): array
    {
        return ['traffic_bytes' => Traffic::bytesOfGb($gb), 'days' => $days];
    }

    /**
     * Refuse a purchase whose term of `$hours` would end its service past the last day the shop keeps, before anything is
     * ordered or paid (ServiceTerms::startsInTime(); its delivery asks again, ProvisioningService::provision()).
     *
     * @throws TermTooLongException
     */
    private static function inTime(int $hours): void
    {
        if (!ServiceTerms::startsInTime($hours)) {
            throw new TermTooLongException();
        }
    }

    /**
     * What a new order of a built package carries besides: the builder's devices as they are now. A setting, not the
     * customer's choice, so no part of what the order is — a request made again after the admin changed it is the same
     * request, and an open order of the same package is still found.
     *
     * @return array{devices: int}
     */
    private function builtDevices(): array
    {
        return ['devices' => $this->custom->devices()];
    }

    /**
     * Finds the customer's payable order of this shape at the same price and code — its amounts in other currencies
     * (`priced`, Quote::priced()) and which price it is (`pricing`) too —, touched so its expiry restarts, or makes one:
     * never one support made (`created_by`). Under a lock on the open order, then on the customer's row (openLocked()),
     * so two taps make one order, and while an agent's shop still sells as the database has it then (Bot::sellsNow()). A new order with a code takes one of its uses
     * (DiscountCodes::reserve()), the code's row locked before anything is read. `$first` runs next in the same
     * transaction (a lock and a check of its own). It is database work alone, what it counts read inside, so a deadlock
     * that aborts it — a refund taking the code back meanwhile — tries it again (Ledger::ATTEMPTS), as a ledger's
     * transaction is.
     *
     * With an Idempotency-Key, the key's order comes first whatever became of it, as long as it is the same request (type,
     * shape and method — never the price, which may have moved); otherwise RequestKeyReusedException. A new key is kept
     * for the order the request comes to, in the same transaction; of two requests with one key at once, the key's unique
     * row turns the second away and it gets the first's order. A keyed request makes no new order while the customer has
     * UNPAID_MAX unpaid ones.
     *
     * `$promises` says what gifts an order at that price is promised (GiftPromises), asked once, before the transaction,
     * and kept with the order in it (OrderGifts::keep(), the offers with a cap locked first of all) — a new one's and, in
     * place of those it had, an open one's found: another gift picked is no other order. Made again with its key while its order may still be paid, a request must ask the same gifts (sameGifts()). Null for
     * an order that gets none.
     *
     * @param array<string, int|string|null> $shape What tells two orders of the type apart, and what a key's order must
     *                                              have too: the plan and its server or its service, a top-up's amount
     *                                              (what it buys), the traffic or the days, a purchase's client name, a
     *                                              renewal's method
     * @param \Closure(): Quote $price What it costs; not asked when the key's order answers the request
     * @param (\Closure(): void)|null $first
     * @param array<string, int|list<int>|null> $attributes What the order carries besides its shape, as it is now (a
     *                                                      built package's devices, an extra's service plan, the
     *                                                      renewals ahead a renewal's checkout showed): a new order is
     *                                                      made with it, an open one found takes it
     * @param (\Closure(Quote): GiftPromise)|null $promises
     * @param (\Closure(): void)|null $behind A check of what the customer's row guards (their wallet), run behind its lock
     * @param-immediately-invoked-callable $price
     * @param-immediately-invoked-callable $first
     * @param-immediately-invoked-callable $promises
     * @param-immediately-invoked-callable $behind
     * @throws RequestCrossedException the order to find kept changing as it was opened: nothing ordered
     * @throws RequestKeyReusedException
     * @throws TooManyUnpaidOrdersException
     * @throws GiftsChangedException
     * @throws ValidationException 422 on `gift_picks`
     * @throws DiscountCodeRefusedException the quote's code has no use left for a new order
     * @throws SellingSuspendedException in an agent's shop whose selling is suspended (never for an agent's traffic)
     */
    private function open(User $user, OrderType $type, \Closure $price, array $shape = [], ?\Closure $first = null, ?OrderKey $key = null, array $attributes = [], ?\Closure $promises = null, ?GiftAsk $ask = null, ?\Closure $behind = null): Order
    {
        // An agent's shop whose selling is suspended orders nothing — but its agent's traffic, which the main shop sells
        // (read afresh; asked again under the customer's lock below).
        if ($type !== OrderType::Traffic) {
            SellingSuspendedException::unlessSelling($user->shop());
        }
        $ask ??= new GiftAsk();
        // Kept with its gifts, a key's order is asked for them too.
        $again = static fn(Order $keyed, OrderKey $key): Order => $promises === null ? self::same($user, $keyed, $key, $type, $shape) : self::sameGifts(self::same($user, $keyed, $key, $type, $shape), $ask);
        $keyed = $key === null ? null : $this->keyed($user, $key->key);
        if ($keyed !== null) {
            return $again($keyed, $key);
        }
        $quote = $price();
        $priced = $quote->attributes();
        $promise = $promises === null ? null : $promises($quote);

        // The same price is the same Toman, code and amounts in other currencies — an order whose dollars moved while its
        // Toman stayed is another price (null matches only null) — of the same kind: one at the first-purchase price is
        // refused at its delivery once another purchase came first. Never one support made.
        $find = static fn(): ?int => Order::payable()
            ->where(['user_id' => $user->id, 'type' => $type->value, 'amount' => $priced['amount']] + $shape)
            ->where('pricing', $priced['pricing']->value)
            ->where('discount_code_id', $priced['discount_code_id'])
            ->where('priced', $priced['priced'])
            ->whereNull('created_by')
            ->latest('id')->value('id');

        try {
            for ($try = 1; $try <= self::OPEN_TRIES; $try++) {
                $order = $this->openLocked($user, $type, $priced, $shape, $first, $behind, $key, $attributes, $promise, $ask, $find, $find());
                if ($order !== null) {
                    return $order;
                }
            }

            throw new RequestCrossedException();
        } catch (UniqueConstraintViolationException $e) {
            // The same request made at the same moment kept its key first: its order is the answer.
            $keyed = $key === null ? null : $this->keyed($user, $key->key);
            if ($keyed === null || $key === null) {
                throw $e;
            }

            return $again($keyed, $key);
        }
    }

    /**
     * open()'s transaction. The open order `$seen` — found before it — is locked ahead of the customer's row, as every
     * settlement and delivery takes the two: a change of `orders.status` shares the customer's row by itself, since the
     * foreign key's index holds the status. Looked for again behind both locks: null, nothing written, when the order of
     * this checkout is another by then (a request of theirs made it meanwhile), which is to be locked first in its turn.
     *
     * @param array<string, mixed> $priced
     * @param array<string, int|string|null> $shape
     * @param (\Closure(): void)|null $first
     * @param (\Closure(): void)|null $behind
     * @param array<string, int|list<int>|null> $attributes
     * @param \Closure(): (int|null) $find
     */
    private function openLocked(User $user, OrderType $type, array $priced, array $shape, ?\Closure $first, ?\Closure $behind, ?OrderKey $key, array $attributes, ?GiftPromise $promise, GiftAsk $ask, \Closure $find, ?int $seen): ?Order
    {
        return $this->db->transaction(function () use ($user, $type, $priced, $shape, $first, $behind, $key, $attributes, $promise, $ask, $find, $seen): ?Order {
            OrderGifts::lock($promise?->offerIds(capped: true) ?? []);
            // Ahead of every plain read, `$first`'s too: under MySQL's repeatable read the first one fixes what the later
            // ones see, so only behind this lock does reserve()'s plain count see each order made with the code. A
            // locking count would hold the gap beside an unused code's orders, where another code's first order goes.
            if ($priced['discount_code_id'] !== null) {
                DiscountCodes::lock($priced['discount_code_id']);
            }
            if ($first !== null) {
                $first();
            }
            if ($seen !== null) {
                Order::query()->whereKey($seen)->lockForUpdate()->value('id');
            }
            User::query()->whereKey($user->id)->lockForUpdate()->value('id');
            if ($behind !== null) {
                $behind();
            }
            // The shop as the database has it now (Bot::sellsNow(), no lock: a free test locks the shop's row before
            // its customer's, the reverse of this transaction) — the request's copy may be older than a suspension.
            if ($type !== OrderType::Traffic && !$user->shop()->sellsNow()) {
                throw new SellingSuspendedException();
            }

            // Found plainly: a locking search holds the gap beside the customer's orders, where another new customer's
            // goes (their row's lock lets no second request look at the same time).
            $open = $find();
            if ($open !== null && $open !== $seen) {
                return null;
            }
            $order = $open === null ? null : Order::payable()->whereKey($open)->lockForUpdate()->first();
            if ($order !== null) {
                // Touched, its expiry restarts. How its price came about is what this checkout showed: its discounts, and
                // whether its code is for a first purchase alone (assertFirstPurchase()).
                $order->forceFill(['discount_amount' => $priced['discount_amount'], 'discounts' => $priced['discounts']] + $attributes)->touch();
            } elseif ($key !== null && Order::query()->where('user_id', $user->id)->where('status', OrderStatus::Pending->value)->count() >= self::UNPAID_MAX) {
                throw new TooManyUnpaidOrdersException();
            } else {
                if ($priced['discount_code_id'] !== null) {
                    $this->codes->reserve($priced['discount_code_id'], $user);
                }
                $order = Order::query()->create(['user_id' => $user->id, 'type' => $type, 'status' => OrderStatus::Pending] + $priced + $shape + $attributes);
            }
            if ($promise !== null) {
                $this->gifts->keep($order, $promise, $ask);
            }
            if ($key !== null) {
                RequestKey::query()->create(['user_id' => $user->id, 'key' => $key->key, 'order_id' => $order->id, 'payment_method_id' => $key->method]);
            }

            return $order;
        }, Ledger::ATTEMPTS);
    }

    /**
     * The key's order, when it comes with the gifts the request asks (`$ask`): those picked as it was first sent
     * (RequestKeyReusedException else) and the promise its checkout showed (`orders.gifts_key`), when it says one — an
     * open order found by a later checkout took that one's. Asked only while the order may still be paid: paid or closed,
     * it is the answer whatever is asked now, so a request whose answer was lost never pays twice.
     *
     * @throws RequestKeyReusedException
     * @throws GiftsChangedException
     */
    private static function sameGifts(Order $order, GiftAsk $ask): Order
    {
        $picked = $order->gift_picks === $ask->text();
        $shown = $ask->seen === null || $ask->seen === ($order->gifts_key ?? GiftPromise::none()->key());
        if (($picked && $shown) || !Order::payable()->whereKey($order->id)->exists()) {
            return $order;
        }

        throw $picked ? new GiftsChangedException() : new RequestKeyReusedException();
    }

    /**
     * The key's order, when the request asks the same thing again: the same type and shape (never the price; its gifts are
     * sameGifts()'s) and the same payment method as the key was first sent with. A column of the shape is compared as the
     * database keeps it, as open() finds an order by it: a number as that number (a top-up's amount kept with its
     * decimals), anything else — a name, a method, none — as it is.
     *
     * @param array<string, int|string|null> $shape
     * @throws RequestKeyReusedException
     */
    private static function same(User $user, Order $order, OrderKey $key, OrderType $type, array $shape): Order
    {
        $same = $order->type === $type;
        foreach ($shape as $column => $value) {
            $kept = $order->getRawOriginal($column);
            $same = $same && (is_int($value) ? is_numeric($kept) && (int) $kept === $value : $kept === $value);
        }
        if (!$same) {
            throw new RequestKeyReusedException();
        }

        $method = RequestKey::query()->where('user_id', $user->id)->where('key', $key->key)->value('payment_method_id');

        return $method === null || (int) $method === $key->method ? $order : throw RequestKeyReusedException::otherMethod();
    }

    /**
     * Claims the order for delivery (→ processing) from one of `$from`, or takes over a stale claim — tried again on a
     * deadlock, so a paid order is not left waiting for one. Its customer is then whoever it belongs to now: their account
     * may have been merged since the order was read (Order::belongsNow()). True when this call took it.
     *
     * @param list<OrderStatus> $from
     */
    private function claim(Order $order, array $from): bool
    {
        $claimed = $this->db->transaction(static function () use ($order, $from): bool {
            $claimed = Transitions::move($order, 'status', $from, OrderStatus::Processing, ['notes' => null, 'diagnosis' => null])
                || Transitions::reclaim($order, 'status', OrderStatus::Processing, self::STALE_PROCESSING_MINUTES * 60, ['notes' => null, 'diagnosis' => null]);
            if ($claimed) {
                $order->belongsNow();
            }

            return $claimed;
        }, Ledger::ATTEMPTS);
        if (!$claimed) {
            $this->logger->info('Order {id} was not claimed for delivery: it is {status}', ['id' => $order->id, 'status' => $order->status->value]);
        }

        return $claimed;
    }

    /**
     * carryOut() with what the payment that paid the order earns its customer's referrer: the commission before the
     * delivery, the first purchase's gifts once it ended, however it did — a panel's refusal and a bug too, since a failed
     * order is still their purchase. Every delivery of an order that never failed goes through here — the settlement's own,
     * and the one that finishes what a dead process left, which cannot know how far that one came —, so each step says by
     * itself that it was done before: the commission by its row (one a payment, ReferralService::reward()), the start gift
     * by its row (one a newcomer) and the plan reward by its mark on the payment (ReferralGifts::purchased()). A step that
     * fails is logged, marked as owed for a later run to give (ReferralService::owe()), and never stands in the delivery's
     * way.
     *
     * @param (\Closure(\Closure(Subscription, array<int, int>): void): void)|null $recorded
     */
    private function carryOutEarning(Order $order, ?\Closure $recorded = null): bool
    {
        $payment = $order->load('payments')->paidBy();
        if ($payment === null) {
            return $this->carryOut($order, $recorded);
        }
        try {
            $this->referrals->reward($payment);
        } catch (\Throwable $e) {
            $this->logger->error('The referral commission of payment {id} failed: {message}', ['id' => $payment->id, 'message' => $e->getMessage(), 'exception' => $e]);
            $this->referrals->owe($payment);
        }
        try {
            return $this->carryOut($order, $recorded);
        } finally {
            try {
                $this->referrals->purchased($payment);
            } catch (\Throwable $e) {
                $this->logger->error('The referral gifts of payment {id} failed: {message}', ['id' => $payment->id, 'message' => $e->getMessage(), 'exception' => $e]);
                $this->referrals->owe($payment);
            }
        }
    }

    /**
     * Delivers an order this process claimed; true once it is fulfilled or failed with its reason, false when another
     * process took the claim over meanwhile (DeliveryTakenOverException). A renewal or an extra whose service was handed
     * to another since it was ordered fails, adding nothing to someone else's service. `$recorded`: a renewal or an extra
     * its panel holds already, recorded by it rather than sent (settle()).
     *
     * @param (\Closure(\Closure(Subscription, array<int, int>): void): void)|null $recorded
     */
    private function carryOut(Order $order, ?\Closure $recorded = null): bool
    {
        // Refused before the delivery's failure handling, which would fail it.
        if ($order->type === OrderType::Usage) {
            throw OrderType::usageNotDelivered();
        }
        try {
            if ($order->serviceChangedHands()) {
                throw new ServiceChangedHandsException();
            }
            self::assertFirstPurchase($order);
            // Its gifts judged and a lucky box drawn before the agent's traffic is drawn and the panel asked for them.
            $this->gifts->decide($order);
            match ($order->type) {
                // The panel is talked to outside any transaction: a slow panel must not hold locks.
                // What a sale handed over without (configs its panel did not give, beside the link) is the owner's to know.
                OrderType::Purchase => $this->withTraffic($order, fn() => $this->provisioning->provision($order, fn(Subscription $subscription, ?string $shortfall = null) => $this->fulfilled($order, $shortfall))),
                OrderType::Renewal => $this->withTraffic($order, function () use ($order, $recorded): void {
                    $complete = fn(Subscription $renewed, array $unused) => $this->renewed($order, $unused);
                    $recorded !== null ? $recorded($complete) : $this->provisioning->renew($order, $complete);
                }, given: $recorded !== null),
                OrderType::ExtraTraffic => $this->withTraffic($order, fn() => $this->extra($order, $recorded), given: $recorded !== null),
                // Days and devices cost an agent's pool nothing (as support's extension of a service does not).
                OrderType::ExtraTime, OrderType::ExtraDevices => $this->extra($order, $recorded),
                OrderType::WalletTopUp => $this->db->transaction(function () use ($order): void {
                    // Their account may have been merged into another since the claim. Its lock comes ahead of the customer's.
                    $order->belongsNow();
                    // The whole sum of the payment that paid it — a card transfer's asks a few Toman more than the order
                    // (Payments\Services\PaymentCards); one in another currency what it was worth (Payment::worth()) —, never
                    // one an online gateway took after it, which went to the wallet itself.
                    $paid = $order->load('payments')->paidBy()?->worth();
                    $this->wallet->credit($order->user, $paid ?? $order->amount, WalletService::describeTopUp($order));
                    $this->fulfilled($order);
                }, Ledger::ATTEMPTS),
                OrderType::Traffic => $this->db->transaction(function () use ($order): void {
                    $bot = $order->user->ownBot ?? throw new \LogicException("The agent of traffic order #{$order->id} has no bot.");
                    $this->pool->add($bot, (int) $order->traffic_bytes, $order);
                    $this->fulfilled($order);
                }, Ledger::ATTEMPTS),
                OrderType::Usage => throw OrderType::usageNotDelivered(),
            };
        } catch (DeliveryTakenOverException $e) {
            // Its claim went to another process while this one was quiet: the order is that one's to fulfil or fail.
            $this->logger->warning('Delivery of order {id} stopped: {message}', ['id' => $order->id, 'message' => $e->getMessage()]);

            return false;
        } catch (RenewalAheadUnseenException $e) {
            $this->logger->info('Renewal order {id} is not delivered: {message}', ['id' => $order->id, 'message' => $e->getMessage()]);
            $this->notRenewed($order);

            return true;
        } catch (FirstPurchaseUsedException|ServiceChangedHandsException $e) {
            // The shop's own rule, certain and for good: no retry would deliver it. One an earlier try may have sent to its
            // panel already is not certain — support looks there first.
            if ($order->sending !== null || $recorded !== null) {
                $this->failed($order, $e->leftToSupport(), $e);

                return true;
            }
            $this->logger->info('Order {id} is not delivered: {message}', ['id' => $order->id, 'message' => $e->getMessage()]);
            $closed = $this->toWallet($order, $e->getMessage(), [], sprintf(self::LINE_NOT_DELIVERED, $order->id), fn(Payment $payment) => $this->reports->orderNotDelivered($order, $payment));
            if ($closed) {
                $this->notifier->orderNotDelivered($order);
            }

            return true;
        } catch (ProviderException $e) {
            $this->logger->warning('Delivery of order {id} failed: {message}', ['id' => $order->id, 'message' => $e->getMessage()]);
            // A safe summary for any reader of the order, and the owner's diagnosis (the panel's address) kept apart.
            $this->failed($order, ProviderErrorPresenter::summary($e), $e, ProviderErrorPresenter::describe($e));

            return true;
        } catch (DomainRuleException $e) {
            $this->logger->warning('Delivery of order {id} failed: {message}', ['id' => $order->id, 'message' => $e->getMessage()]);
            // A panel's failure behind the shop's reason (a server that gave no configs, its client taken back): the reason,
            // then the panel's words, are the owner's diagnosis.
            $panel = $e->getPrevious();
            $this->failed($order, $e->getMessage(), $e, match (true) {
                $e instanceof SaleUnsureException => $e->diagnosis,
                $panel instanceof ProviderException => $e->getMessage() . ' ' . ProviderErrorPresenter::describe($panel),
                default => null,
            });

            return true;
        } catch (\Throwable $e) {
            $this->failed($order, self::DELIVERY_BROKEN, $e);

            throw $e;
        }
        // Cashback and loyalty after the delivery's commit; they never affect it. An agent's traffic that meets their monthly
        // minimum lets a shop suspended for it sell again at once.
        if ($order->status === OrderStatus::Fulfilled) {
            $this->rewards->delivered($order);
            $this->standing->bought($order);
        }

        return true;
    }

    /**
     * Delivers an extra — or records the one its panel holds already (`$recorded`, carryOut()).
     *
     * @param (\Closure(\Closure(Subscription, array<int, int>): void): void)|null $recorded
     */
    private function extra(Order $order, ?\Closure $recorded): void
    {
        $complete = fn() => $this->fulfilled($order);
        $recorded !== null ? $recorded($complete) : $this->provisioning->addExtra($order, $complete);
    }

    /**
     * An order made for the customer's first purchase — at the first-purchase price, or with a code for a first purchase
     * only (DiscountLine::$firstOnly) — is not delivered when another purchase of theirs was paid before it (two ordered so before
     * either was paid: only the first paid is the first purchase); a retry of a failed one still counts as first,
     * whatever was bought since, and one paid after a purchase refunded since is the first all the same.
     *
     * @throws FirstPurchaseUsedException
     */
    private static function assertFirstPurchase(Order $order): void
    {
        $code = $order->codeLine();
        $byPrice = $order->pricing === OrderPricing::FirstPurchase;
        if (($byPrice || $code?->firstOnly === true) && self::boughtBefore($order)) {
            throw $byPrice ? new FirstPurchaseUsedException() : FirstPurchaseUsedException::code((string) $code?->code);
        }
    }

    /**
     * Whether another purchase of the customer's was paid before this one and not given back: any purchase
     * (Order::bought(), the first-purchase price's rule), or with `$withPrice` one with a price (Order::keptPurchases(),
     * which purchase is a referral's first — ReferralGifts). By the place each took as it was paid (`paid_turn`, see
     * markPaid()), so of any number paid at once every one but the first finds the first here, whichever is asked first;
     * two paid in one second before the places were kept go by id. A customer who bought in the bot the shop came from
     * (User::boughtElsewhere()) bought before whatever they buy here.
     */
    public static function boughtBefore(Order $order, bool $withPrice = false): bool
    {
        if (User::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($order->user_id)->whereNotNull('bought_elsewhere_at')->exists()) {
            return true;
        }
        // One without a place was paid as the shop was being updated to keep them: before every one that has it.
        $place = new Expression('COALESCE(paid_turn, 0)');
        $turn = (int) Order::query()->whereKey($order->id)->value('paid_turn');
        $purchases = $withPrice ? Order::keptPurchases() : Order::bought();

        return $purchases->where('user_id', $order->user_id)->whereKeyNot($order->id)
            ->where(static fn(Builder $earlier) => $earlier
                ->where($place, '<', $turn)
                ->orWhere(static fn(Builder $tie) => $tie->where($place, $turn)->where('id', '<', $order->id)))
            ->exists();
    }

    /**
     * Inside the transaction that wrote what was delivered: marks the order fulfilled, and the gifts delivered with it
     * given, and reports it — with the owner's `$diagnosis` of what it was delivered without, when it was
     * (ProvisioningService::provision()).
     */
    private function fulfilled(Order $order, ?string $diagnosis = null): void
    {
        if (!Transitions::move($order, 'status', [OrderStatus::Processing], OrderStatus::Fulfilled, ['fulfilled_at' => now()] + ($diagnosis === null ? [] : ['diagnosis' => $diagnosis]))) {
            throw new \LogicException("Order #{$order->id} left processing while it was being delivered.");
        }
        $this->gifts->onDelivered($order);
        $this->reports->orderDelivered($order);
    }

    /**
     * fulfilled() of a renewal, inside the transaction that wrote what it delivered — and in an agent's shop each renewal
     * it replaced (ProvisioningService::renew() marked them `replaced_by` in that transaction) gives the agent's pool back
     * the traffic it drew less what the customer used of it (`$unused`, by order: TakeBacks::dropped()).
     *
     * @param array<int, int> $unused
     */
    private function renewed(Order $order, array $unused): void
    {
        $this->fulfilled($order);
        $bot = $order->shop();
        if ($bot->isMain()) {
            return;
        }
        foreach (Order::query()->where('replaced_by', $order->id)->get() as $replaced) {
            if (($unused[$replaced->id] ?? 0) > 0) {
                $this->pool->giveBackLeft($replaced, $bot, $unused[$replaced->id], TrafficPool::LINE_REPLACED);
            }
        }
    }

    /**
     * A paid renewal whose service holds a renewal ahead its checkout never showed (RenewalAheadUnseenException: nothing
     * renewed, nothing changed — the traffic it drew given back already, withTraffic()): not delivered (toWallet()). Then
     * the customer is told, to renew again from what is ahead now.
     */
    private function notRenewed(Order $order): void
    {
        $landed = $this->toWallet($order, RenewalAheadUnseenException::REASON, ['not_renewed' => true], sprintf(self::LINE_NOT_RENEWED, $order->id), fn(Payment $payment) => $this->reports->renewalNotDelivered($order, $payment));
        if ($landed) {
            $this->notifier->renewalNotDelivered($order);
        }
    }

    /**
     * Closes a claimed order that is never to be delivered, by a rule of the shop's own, nothing of it given: in one
     * transaction it is cancelled with `$reason`, its gifts void, and what paid it goes to the customer's wallet (`$line`),
     * its payment marked so (and with `$marks`), as one an online gateway confirmed after its order closed is (Payment::
     * wentToWallet(): it paid nothing of the order); money back in the wallet is no sale, so the referral commission it
     * earned comes back out of the referrer's wallet, as a refund takes one back (ReferralService::takeBack() — left
     * standing, and logged, once the referrer spent it; its wallet line says which payment); the report group hears it
     * (`$report`). True when this call closed it.
     *
     * @param array<string, true> $marks
     * @param \Closure(Payment): void $report
     * @param-immediately-invoked-callable $report
     */
    private function toWallet(Order $order, string $reason, array $marks, string $line, \Closure $report): bool
    {
        return $this->db->transaction(function () use ($order, $reason, $marks, $line, $report): bool {
            // The order's row, then its customer's, before its status moves: the move only shares theirs (openLocked()), and
            // two of their orders closed at once would each wait for the other to credit them.
            $order->belongsNow();
            User::lockAll($order->user_id);
            if (!Transitions::move($order, 'status', [OrderStatus::Processing], OrderStatus::Cancelled, ['notes' => $reason, 'sending' => null])) {
                return false;
            }
            $this->gifts->closed($order);
            $payment = $order->load('payments')->paidBy();
            if ($payment === null) {
                return true;
            }
            $payment->forceFill(['note' => $reason, 'invoice' => ['to_wallet' => true] + $marks + ($payment->invoice ?? [])])->save();
            // What it was worth: a payment in another currency never more than its sum there at its rate (Payment::worth()).
            $worth = $payment->worth();
            if (Money::isPositive($worth)) {
                $this->wallet->credit($order->user, $worth, $line);
            }
            try {
                $this->referrals->takeBack($payment);
            } catch (InsufficientBalanceException) {
                $this->logger->warning('The referral commission of payment {id} stands: its referrer spent it', ['id' => $payment->id]);
            }
            $report($payment);

            return true;
        }, Ledger::ATTEMPTS);
    }

    /**
     * Fails the claimed delivery with a reason anyone may read and the owner's `$diagnosis`, reported in the same
     * transaction; an agent short of traffic is notified. The order is read again first — the delivery's transaction was
     * rolled back, and what it wrote is in memory still — but for the mark of a change its panel refused, of a package's
     * purchase said to support, or of a sale's client the panel does not have, or may have, which is written with it
     * (`sending`, ProvisioningService::sendKept(), bought(), KeptClients).
     */
    private function failed(Order $order, string $reason, \Throwable $cause, ?string $diagnosis = null): void
    {
        $its = ['notes' => $reason, 'diagnosis' => $diagnosis] + ($order->isDirty('sending') ? ['sending' => $order->sending] : []);
        $order->refresh();
        $failed = $this->db->transaction(function () use ($order, $its): bool {
            if (!Transitions::move($order, 'status', [OrderStatus::Processing], OrderStatus::Failed, $its)) {
                return false;
            }
            $this->reports->orderFailed($order);

            return true;
        }, Ledger::ATTEMPTS);
        if (!$failed) {
            return;
        }
        if ($cause instanceof TrafficShortException) {
            $this->notifier->agencyTrafficShort($order);
        }
    }

    /**
     * In an agent's shop, draws the order's traffic from the agent's pool before delivering and gives it back if the
     * delivery fails (TrafficPool::draw() never draws twice for one order) — not when another process took it over: what
     * was drawn is that delivery's. A pool another sale drew from since the order's gifts were judged has them judged
     * once more, so the order goes without what no longer fits rather than fail. What the service has on its panel already
     * — `$given`, or a pool too short for it has the panel asked (ProvisioningService::hasAlready()) — is drawn whatever the
     * pool has: refused, it would stay unrecorded, and be given again.
     *
     * @param \Closure(): mixed $deliver
     */
    private function withTraffic(Order $order, \Closure $deliver, bool $given = false): void
    {
        $bot = $order->shop();
        if ($bot->isMain()) {
            $deliver();

            return;
        }

        // A renewal's draw counts what the renewals it replaces give back in the same delivery (renewed()).
        $freed = $order->type === OrderType::Renewal && $order->subscription !== null ? $this->takeBacks->freed($order->subscription) : 0;
        try {
            $this->pool->draw($order, $bot, $freed, $given);
        } catch (TrafficShortException) {
            $this->gifts->decide($order);
            $this->pool->draw($order, $bot, $freed, $this->provisioning->hasAlready($order));
        }
        try {
            $deliver();
        } catch (DeliveryTakenOverException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->pool->giveBack($order, $bot);
            throw $e;
        }
    }
}
