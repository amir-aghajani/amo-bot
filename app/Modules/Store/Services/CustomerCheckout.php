<?php

declare(strict_types=1);

namespace App\Modules\Store\Services;

use App\Core\Exceptions\DomainRuleException;
use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Catalog\DTO\CustomPrice;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Enums\CustomQuantity;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\CustomServices;
use App\Modules\Catalog\Services\CustomServiceSettings;
use App\Modules\Catalog\Services\PlanCategoryService;
use App\Modules\Catalog\Services\SellingCurrencies;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Catalog\Support\ShownGbPrice;
use App\Modules\Discounts\Exceptions\DiscountCodeRefusedException;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Discounts\Services\Perks;
use App\Modules\Metering\MeteredGates;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\RenewalUnderWayException;
use App\Modules\Orders\Exceptions\RequestKeyReusedException;
use App\Modules\Orders\Exceptions\TooManyUnpaidOrdersException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\RequestKey;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Payments\Deposits\Services\DepositSettings;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Exceptions\GiftsChangedException;
use App\Modules\Rewards\Services\GiftGiving;
use App\Modules\Rewards\Services\GiftPromises;
use App\Modules\Rewards\Services\OrderGifts;
use App\Modules\Store\Contracts\Door;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Store\Presenters\GiftPresenter;
use App\Modules\Store\Presenters\OrderPresenter;
use App\Modules\Store\Presenters\PlanPresenter;
use App\Modules\Store\Presenters\SubscriptionPresenter;
use App\Modules\Subscriptions\DTO\RenewalPreview;
use App\Modules\Subscriptions\Enums\ClientNameMode;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\RenewalRefusal;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\RenewalAheadUnseenException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ClientNaming;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ExtrasSettings;
use App\Modules\Telegram\BotSettings;
use App\Modules\Users\Models\User;
use App\Support\Input;
use App\Support\Money;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Unit;
use App\Support\Validation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The website's checkout. It goes through the shop's one checkout (Payments\Services\Checkout), which the bot uses too,
 * under the bot's rules: a plan on sale on a server that sells it, a renewal the customer may make (CustomerRenewal: on
 * the service's own plan or another of its server it may change to, or — one without a plan — on a plan they pick among
 * those on sale on its server, or with a package they build; replacing only the renewals ahead the website showed it
 * replaces), extras the service may take (CustomerExtras), a top-up within the wallet's bounds, a way to pay that may
 * pay that kind of order.
 *
 * Idempotency: every ordering request carries a key (the Idempotency-Key header), served one at a time (CheckoutTurns).
 * A request made again is answered by the order that key came to, as it stands now, before any rule is asked again
 * (Checkout::replayed()), since the rules may say otherwise a moment later; a key reused for something else is refused.
 * Once that order is paid or closed, it is the answer for the same plan, package, service or amount whatever else is
 * asked now — another way to pay (the first emptied the wallet), a code (the first used it up), the service's name or
 * location, a renewal's method —: an answer that was lost never costs a second payment. While it may still be paid, the
 * request must be the one it was made by, its way to pay included.
 *
 * The price shown: a purchase (of a plan, or of a service built), a renewal or an extra may name the amount the website
 * showed (`expected_amount`), and is then paid at that amount alone — another now (a sale over, a first purchase paid
 * elsewhere) is refused, nothing ordered (asShown()), as the bot pays only the checkout on screen at the amount it
 * showed. Left out, it is paid at the price of the moment. A top-up is paid at the amount it names. A usage plan («پرداخت
 * به ازای مصرف») is bought only by a request that names the price per GB the website showed (`expected_gb_price`,
 * ShownGbPrice): one written before those plans would sell it as free and unlimited.
 *
 * The gifts shown («هدیه همراه خرید»): a plan's purchase or renewal takes the gifts picked where an offer lets the
 * customer choose (`gift_picks`) and the promise the website showed (`expected_gifts`, GiftPromise::key()): another now
 * is refused, nothing ordered (GiftsChangedException). Left out, the order gets what holds at that moment, of a choice
 * the first (GiftAsk).
 *
 * Limits: a customer sends CHECKOUTS ordering requests per CHECKOUT_WINDOW and keeps OrderService::UNPAID_MAX unpaid
 * orders at most. While the bot's master switch is off the website takes no orders either (takingOrders()).
 */
final class CustomerCheckout
{
    public const NOT_ON_SALE = 'این پلن الان فروخته نمی‌شود.';
    public const NOT_RENEWABLE = 'این سرویس را الان نمی‌شود تمدید کرد؛ به پشتیبانی پیام بدهید.';

    /** A service whose server's services are frozen, and one whose server's renewals are closed. */
    public const RENEWALS_FROZEN = 'سرویس‌های این سرور فعلا متوقف‌اند؛ وقتی دوباره راه افتادند می‌توانید تمدید کنید.';
    public const RENEWALS_CLOSED = 'تمدید سرویس‌های این سرور فعلا بسته است؛ بعدا دوباره امتحان کنید یا به پشتیبانی پیام بدهید.';

    /** A service without a plan renews on one its customer picks (CustomerRenewal::choices()): none picked, or another. */
    public const PICK_A_PLAN = 'یک پلن برای تمدید این سرویس انتخاب کنید.';
    public const PLAN_NOT_OFFERED = 'این پلن برای تمدید این سرویس در دسترس نیست.';

    /**
     * … or with a package they build (`gb` and `days`, CustomerRenewal::buildable()): nothing picked while it may be, both
     * sent, or a package for a service renewed on its own plan.
     */
    public const PICK_A_PLAN_OR_PACKAGE = 'یک پلن برای تمدید این سرویس انتخاب کنید، یا حجم و مدت دلخواه را.';
    public const PLAN_OR_PACKAGE = 'برای تمدید یا یک پلن انتخاب کنید یا حجم و مدت دلخواه را، نه هر دو.';
    public const RENEWS_ON_ITS_PLAN = 'این سرویس با پلن خودش تمدید می‌شود.';

    /** A renewal before its window opens (%s: from when, RenewalWindow::when()), and a method the shop does not offer. */
    public const NOT_YET = 'تمدید این سرویس %s ممکن است.';
    public const METHOD_NOT_OFFERED = 'این روش تمدید در این فروشگاه نیست.';

    /** An extra's amount that is no whole number (%s: its unit, «گیگابایت», «روز» or «کاربر»). */
    public const NOT_A_QUANTITY = 'تعداد %s را با عدد و بدون اعشار بنویسید.';

    /** Ordering requests a customer sends per CHECKOUT_WINDOW seconds, repeats included. */
    public const CHECKOUTS = 30;
    public const CHECKOUT_WINDOW = 600;

    /** What GET /payment-methods takes as `for` (an agent's traffic is bought in the bot only). */
    private const KINDS = [OrderType::Purchase, OrderType::Renewal, OrderType::WalletTopUp, OrderType::ExtraTraffic, OrderType::ExtraTime, OrderType::ExtraDevices];

    /** A `for` that is none of the kinds taken (%s: them, OrderType::valuesInWords()). */
    private const NO_KIND = 'نوع سفارش (for) باید %s باشد.';
    private const NO_CODE = 'کد تخفیف را بنویسید.';
    private const NO_SERVER = 'سرور را انتخاب کنید.';
    private const NO_NAME_MODE = 'روش نام‌گذاری سرویس (name_mode) باید sequential، random یا custom باشد.';
    private const NO_METHOD = 'روش پرداخت را انتخاب کنید.';
    private const NOT_PAYABLE = 'این روش پرداخت برای این سفارش در دسترس نیست.';
    private const WALLET_TOP_UP = 'کیف پول با خودش شارژ نمی‌شود؛ روش دیگری انتخاب کنید.';

    /** A usage plan's price per GB (%s) not shown by the page it is bought on, or another than it showed (ShownGbPrice). */
    public const GB_PRICE_UNSEEN = 'این پلن «پرداخت به ازای مصرف» است و هر گیگابایت مصرفش با قیمت %s از کیف پول شما برداشته می‌شود، ولی این صفحه آن را نشان نداده است. صفحه را تازه کنید؛ اگر باز همین پیام آمد، این پلن را از ربات فروشگاه بخرید.';
    public const GB_REPRICED = 'قیمت هر گیگابایت این پلن تغییر کرده و الان %s است؛ پلن را دوباره ببینید و اگر هنوز می‌خواهید، دوباره سفارش دهید.';

    public function __construct(
        private readonly Checkout $checkout,
        private readonly OrderService $orders,
        private readonly Pricing $pricing,
        private readonly PaymentMethods $methods,
        private readonly ServerSelector $selector,
        private readonly CustomServices $custom,
        private readonly CustomerRenewal $renewals,
        private readonly PlanCategoryService $categories,
        private readonly CustomerExtras $extras,
        private readonly ClientNaming $naming,
        private readonly CustomerOrders $customerOrders,
        private readonly CustomerSubscriptions $subscriptions,
        private readonly OrderPresenter $presenter,
        private readonly RateLimiter $limiter,
        private readonly BotSettings $bot,
        private readonly DiscountCodes $codes,
        private readonly DepositSettings $deposits,
        private readonly CustomerGates $gates,
        private readonly SellingCurrencies $currencies,
        private readonly CustomServiceSettings $customSettings,
        private readonly ExtrasSettings $extrasSettings,
        private readonly GiftPromises $promises,
        private readonly GiftGiving $giving,
        private readonly Perks $perks,
        private readonly CheckoutTurns $turns,
    ) {}

    /**
     * Refuse while the bot's master switch is off: the website then takes no orders, renewals, extras, top-ups or
     * receipts, as the bot refuses every customer.
     *
     * @throws CheckoutRefusedException 503
     */
    public function takingOrders(): void
    {
        if (!$this->bot->enabled()) {
            throw CheckoutRefusedException::paused();
        }
    }

    /**
     * The ways to pay a kind of order (`for`), in checkout order: the bot's (PaymentMethods::forOrder()) — those the
     * customer may use now (switched on and their account old enough, or on its allow list; never on its block list), but
     * never the wallet for a top-up —, and with `amount` (read as the bot reads one) only those that take it: within their
     * bounds, a card method with a card that has room for it today (or the customer's own open payment of such an order,
     * shown again). An `amount` of 0 (a free order) lists every way switched on or allowed, whatever their block list,
     * account age or bounds (never a card method with no card on): the wallet settles it. Each says the currency its
     * gateway is asked in and, with `amount`, what it would ask for it there (OrderPresenter::method()).
     *
     * @param array<string, mixed> $query
     * @return list<array{id: int, label: string, kind: string|null, min_amount: string|null, max_amount: string|null, currency: string, currency_amount: string|null}>
     * @throws ValidationException 422 on `for` or `amount`
     */
    public function methods(User $customer, array $query): array
    {
        $kind = OrderType::tryFrom(is_string($query['for'] ?? null) ? $query['for'] : '');
        if ($kind === null || !in_array($kind, self::KINDS, true)) {
            throw ValidationException::on('for', sprintf(self::NO_KIND, OrderType::valuesInWords(self::KINDS)));
        }
        $amount = null;
        if (($query['amount'] ?? '') !== '') {
            $amount = Money::normalize(Input::amountOf($query['amount'], Unit::Toman) ?? throw ValidationException::on('amount', Validation::notWholeToman('مبلغ (amount)')));
        }

        return array_map(fn(PaymentMethod $method): array => $this->presenter->method($method, $amount), $this->methods->forOrder($kind, $amount, $customer));
    }

    /**
     * Buy `plan_id` on `server_id`, paid with `method_id`: the plan on sale now (onSale()), a server it sells on today
     * (ServerSelector::resolve()), at the customer's price (Pricing: a first-purchase or agent price when theirs); its
     * service named as `name_mode` asks (clientName()); through the mini app, held to the bot's gates for how it is paid
     * once it is priced (CustomerGates::holdBackPayment()); at the amount the website showed, when it says (asShown()),
     * a usage plan at the price per GB it showed, which it must say (ShownGbPrice); with the gifts it asks for (GiftAsk).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `plan_id`, `server_id`, `expected_gb_price`, `name_mode`, `client_name`,
     *                             `gift_picks`, `method_id` or `expected_amount`; on `status` the number the bot asks at a
     *                             card payment
     * @throws NoServerAvailableException 422 on `server_id`: another server of the plan sells, not this one
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws MethodUnavailableException 422 on `method_id`: the method not open to the customer (switched off, an older
     *                                    account asked, their block list), the price outside its bounds, or its cards
     *                                    full today
     * @throws TooManyUnpaidOrdersException 422
     * @throws TooManyAttemptsException 429
     * @throws CheckoutRefusedException 409 on `expected_amount`: another price now; 503: the shop takes no orders while
     *                                  its bot is switched off
     * @throws GiftsChangedException 409 on `expected_gifts`: other gifts now
     */
    public function purchase(Door $door, User $customer, array $input, string $key): CheckoutResult
    {
        $this->ordering($customer);
        $gifts = GiftAsk::read($input);
        $plan = Plan::query()->find(Input::integerOf($input['plan_id'] ?? null) ?? 0);
        $serverId = Input::integerOf($input['server_id'] ?? null);
        $made = $this->turns->decided($customer, $key);
        $server = $made->server ?? ($serverId === null ? null : Server::query()->find($serverId));
        $replayed = $plan === null || $server === null ? null : $this->replayed($customer, $key, $input, fn(?OrderKey $keyed): Order => $this->orders->openPurchase($customer, $plan, $server, $keyed, clientName: $made === null ? $this->clientName($customer, $key, $input, $server) : $made->client_name, gifts: $gifts));
        if ($replayed !== null) {
            return $this->withServices($replayed);
        }

        $plan = $this->onSale($plan);
        if ($serverId === null) {
            throw ValidationException::on('server_id', self::NO_SERVER);
        }
        $server = $this->selector->resolve($plan, $serverId)['server'];
        ShownGbPrice::hold($plan, $input, self::GB_PRICE_UNSEEN, self::GB_REPRICED, CustomerPriceStyle::orCanonical()->format(...));
        $name = $this->clientName($customer, $key, $input, $server);
        $method = $this->method($customer, $input, OrderType::Purchase);
        $quote = $this->quote($customer, $key, $input, fn(?string $code): Quote => $this->pricing->purchase($customer, $plan, $server, $code));
        $this->holdToPrice($door, $customer, OrderType::Purchase, $method, $key, $input, $quote->amount());

        return $this->withServices($this->checkout->pay($customer, $method, OrderType::Purchase, $quote->amount(), fn(?OrderKey $key): Order => $this->orders->openPurchase($customer, $plan, $server, $key, $quote, $name, $gifts), $key));
    }

    /**
     * The checkout as it came out, the free services its delivered order came with as gifts sent to the customer, each by
     * its own card and notice (GiftGiving::sendServices(), once: a request made again sends what the first could not): the
     * page shows the order's own service alone.
     */
    private function withServices(CheckoutResult $result): CheckoutResult
    {
        if ($result->outcome === CheckoutOutcome::Settled) {
            $this->giving->sendServices($result->order());
        }

        return $result;
    }

    /**
     * The name a purchase asks for its service on `$server` — `name_mode`, with `client_name` the name typed for `custom`
     * — as ClientNaming::requested() judges it; null for the shop's pattern. A random name is worked out from the key, so
     * two requests sent with one key at once ask the same. Made again with its key, the request asks what its order was
     * made with, judged no more: a random name is not drawn anew, nor a typed one refused for the service carrying it —
     * read as its order keeps it (ClientNaming::asTyped(): Persian digits as Latin ones, lowered for a panel of lower case).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `name_mode` or `client_name`
     */
    private function clientName(User $customer, string $key, array $input, Server $server): ?string
    {
        $mode = Input::text($input, 'name_mode');
        $mode = $mode === '' ? ClientNameMode::Sequential : ClientNameMode::tryFrom($mode) ?? throw ValidationException::on('name_mode', self::NO_NAME_MODE);
        $typed = Input::text($input, 'client_name');
        $keyed = $this->orders->keyed($customer, $key);
        if ($keyed === null) {
            return $this->naming->requested($mode, $typed, $server, $customer->id . '|' . $key);
        }

        return match ($mode) {
            ClientNameMode::Sequential => null,
            ClientNameMode::Random => $keyed->client_name,
            ClientNameMode::Custom => $this->naming->asTyped($typed, $server),
        };
    }

    /**
     * What a service the customer builds («سرویس دلخواه») would cost them, nothing ordered: `gb` GB for `days` days (on
     * `server_id` once picked) — the GB's and the days' prices by their tiers, the customer's discounts as lines, with
     * `discount_code` as their order would take it (held to their budget of codes that do not hold), and what is left.
     *
     * @param array<string, mixed> $input
     * @return array{gb: int, days: int, devices: int, server_id: int|null, traffic_price: string, days_price: string, base: string, discounts: list<array{source: string, label: string, amount: string, percent: int|null}>, amount: string, priced: \stdClass}
     * @throws ValidationException 422 on `status` while the builder is not offered; on `gb`, `days` or `server_id`
     * @throws DiscountCodeRefusedException 422 on `discount_code`
     * @throws TooManyAttemptsException 429: too many codes that did not hold
     */
    public function customQuote(User $customer, array $input): array
    {
        $serverId = Input::integerOf($input['server_id'] ?? null);
        // A server named is looked up among those offered, which refuses a builder not offered at all.
        $server = $serverId === null ? null : $this->builderServer($serverId);
        $price = $this->builtPrice($input, offered: $server !== null);
        $priced = fn(?string $code): Quote => $this->pricing->custom($customer, $price, $server, $code);
        $code = Input::text($input, 'discount_code');
        $quote = $code === '' ? $priced(null) : $this->codes->tried($customer, static fn(): Quote => $priced($code));

        return [
            'gb' => $price->gb,
            'days' => $price->days,
            'devices' => $this->custom->devices(),
            'server_id' => $server?->id,
            'traffic_price' => $price->traffic,
            'days_price' => $price->time,
        ] + OrderPresenter::quote($quote);
    }

    /**
     * Buy a service the customer builds: `gb` GB for `days` days on `server_id` (it may be left out while the builder
     * sells on one server), paid with `method_id` — while the builder is offered, within its bounds, at the customer's
     * price (Pricing::custom()), a purchase without a plan (OrderService::openCustomPurchase()); its service named as
     * `name_mode` asks, as a plan's purchase (clientName()); held to the bot's gates for how it is paid as a plan's
     * purchase is; at the amount the website showed, when it says (asShown()).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `status` while the builder is not offered; on `gb`, `days`, `server_id`,
     *                             `name_mode`, `client_name`, `method_id` or `expected_amount`
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws MethodUnavailableException 422 on `method_id`: the method not open to the customer (switched off, an older
     *                                    account asked, their block list), the price outside its bounds, or its cards
     *                                    full today
     * @throws TooManyUnpaidOrdersException 422
     * @throws TooManyAttemptsException 429
     * @throws CheckoutRefusedException 409 on `expected_amount`: another price now; 503: the shop takes no orders while
     *                                  its bot is switched off
     */
    public function buildService(Door $door, User $customer, array $input, string $key): CheckoutResult
    {
        $this->ordering($customer);
        [$gb, $days] = self::package($input);
        $serverId = Input::integerOf($input['server_id'] ?? null);
        $made = $this->turns->decided($customer, $key);
        // Made again without a server named: the one its order was made on.
        $server = $made->server ?? ($serverId !== null ? Server::query()->find($serverId) : $this->orders->keyed($customer, $key)?->server);
        $replayed = $gb === null || $days === null || $server === null ? null : $this->replayed($customer, $key, $input, fn(?OrderKey $keyed): Order => $this->orders->openCustomPurchase($customer, $gb, $days, $server, $keyed, clientName: $made === null ? $this->clientName($customer, $key, $input, $server) : $made->client_name));
        if ($replayed !== null) {
            return $replayed;
        }

        // The server among those offered, which refuses a builder not offered at all.
        $server = $this->builderServer($serverId);
        $price = $this->builtPrice($input, offered: true);
        $name = $this->clientName($customer, $key, $input, $server);
        $method = $this->method($customer, $input, OrderType::Purchase);
        $quote = $this->quote($customer, $key, $input, fn(?string $code): Quote => $this->pricing->custom($customer, $price, $server, $code));
        $this->holdToPrice($door, $customer, OrderType::Purchase, $method, $key, $input, $quote->amount());

        return $this->checkout->pay($customer, $method, OrderType::Purchase, $quote->amount(), fn(?OrderKey $key): Order => $this->orders->openCustomPurchase($customer, $price->gb, $price->days, $server, $key, $quote, $name), $key);
    }

    /**
     * The renewal of the customer's service before it is paid (CustomerRenewal::preview()): what it renews with, its
     * price, what it replaces (the renewals ahead) and the service as the renewal would leave it by `method` (the first
     * the shop offers when none is named) — while it may be renewed, its window is open, and no renewal of it is under
     * way. A service without a plan renews on the one `plan_id` picks among its choices, or — while the builder is
     * offered — with the package `gb` and `days` build; one with a plan on that plan, or on another `plan_id` names among
     * its choices while plans may change on renewal — any other plan (or a package) is refused (a page drawn before its
     * first renewal), never quietly renewed on what was not shown. The gifts the customer picked (`gift_picks`) are in
     * what it leaves; one no longer offered is passed over, its offer's first in its place.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `method`: one the shop does not offer; on `status`: it may not be renewed now, or
     *                             not yet (from when), or the builder is not offered; on `plan_id`: none picked, not a
     *                             choice, or sent with a package; on `gb` or `days` as the builder refuses them, or for
     *                             a service renewed on its own plan; on `gift_picks`: no list of ids
     * @throws RenewalUnderWayException 422 on `status`: a receipt with support, or paid and being delivered
     */
    public function renewal(Subscription $subscription, array $input = []): RenewalPreview
    {
        $method = $this->renewalMethod($input);
        $with = $this->renewsWith($input);

        return $this->renewals->preview($subscription, $with, $method, GiftAsk::read($input)) ?? throw $this->refused($subscription, $this->renewals->refusal($subscription, $with, $method), $with);
    }

    /**
     * What the customer's service may be renewed on now (CustomerRenewal::picks()): the plans — a service without a plan,
     * its choices; one with a plan, its own (`current`) and those it may change to on its server —, each at their renewal
     * price today (Pricing::renewalOffers(), the customer read once) and the gifts that come with it
     * (GiftPromises::renewals(), read once too), with the category it is listed under, in the catalogue's order
     * (PlanCategoryService::group()) but its own plan first; and whether a package they build may renew it instead.
     * Nothing while it may not be renewed now: not at all, not yet (its window), or a renewal of it under way.
     *
     * @return array{plans: list<array<string, mixed>>, custom_services: bool}
     */
    public function renewalChoices(User $customer, Subscription $subscription): array
    {
        ['plans' => $plans, 'builds' => $builds] = $this->renewals->picks($subscription);
        $quotes = $this->pricing->renewalOffers($customer, ...$plans);
        $gifts = GiftPresenter::renewals($subscription, $this->promises->renewals($customer, $subscription, $plans, $quotes));

        $presented = [];
        foreach ($this->categories->group(new Collection($plans)) as $group) {
            foreach ($group['plans'] as $plan) {
                $presented[] = PlanPresenter::renewal($plan, $quotes[$plan->id], $group['category'], $plan->id === (int) $subscription->plan_id, $gifts[$plan->id]);
            }
        }
        // Its own plan first, whichever category files it (a sort that keeps the rest in their order).
        usort($presented, static fn(array $one, array $other): int => $other['current'] <=> $one['current']);

        return ['plans' => $presented, 'custom_services' => $builds];
    }

    /**
     * Renew the customer's service as renewal() previews it — by `method`, on a plan or with a package built
     * (OrderService::openPreviewed()) —, paid with `method_id`, held to the bot's gates for how it is paid as a purchase
     * is; at the amount the website showed, when it says (asShown()); replacing the renewals ahead the website showed it
     * replaces, and no others (asSeen(): the order keeps them, its delivery replaces those alone). A renewal paid and not
     * delivered for one ahead it did not show is refused in words of its own, its money — if it cost any — in the wallet
     * (landed()). With the gifts it asks for (GiftAsk) — a package built comes with none.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `method`, `status`, `plan_id`, `gb`, `days`, `gift_picks`, `method_id` or
     *                             `expected_amount`
     * @throws RenewalUnderWayException 422 on `status`
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws MethodUnavailableException 422 on `method_id`: the method not open to the customer (switched off, an older
     *                                    account asked, their block list), the price outside its bounds, or its cards
     *                                    full today
     * @throws TooManyUnpaidOrdersException 422
     * @throws TooManyAttemptsException 429
     * @throws CheckoutRefusedException 409 on `expected_amount`: another price now; on `expected_replaces`: other renewals
     *                                  ahead now; 409: paid and not delivered, its money (if any) in the wallet; 503: the
     *                                  shop takes no orders while its bot is switched off
     * @throws GiftsChangedException 409 on `expected_gifts`: other gifts now
     */
    public function renew(Door $door, User $customer, Subscription $subscription, array $input, string $key): CheckoutResult
    {
        $this->ordering($customer);
        $gifts = GiftAsk::read($input);
        // The order a key made is with what the request names — a package built; a plan, which its delivery then makes
        // the service's own —, else on the plan that order was made on (the service's own then, which a renewal onto
        // another may have moved since) or, a new request, on the service's own plan; by the method it names, offered
        // now or not — once that order is paid or closed, by its own.
        [$gb, $days] = self::package($input);
        $keyed = $this->orders->keyed($customer, $key);
        $named = Input::integerOf($input['plan_id'] ?? null);
        if ($named === null && $gb === null && $days === null && $keyed?->plan_id !== null) {
            $input['plan_id'] = $named = (int) $keyed->plan_id;
        }
        $plan = $named !== null ? Plan::query()->find($named) : $subscription->plan;
        $by = $this->turns->decided($customer, $key)->renewal_method ?? RenewalMethod::tryFrom(Input::text($input, 'method')) ?? $this->renewals->methods()[0];
        $open = match (true) {
            $gb !== null && $days !== null => fn(?OrderKey $key): Order => $this->orders->openCustomRenewal($customer, $subscription, $gb, $days, $by, $key),
            $plan !== null => fn(?OrderKey $key): Order => $this->orders->openRenewal($customer, $subscription, $plan, $by, $key, gifts: $gifts),
            default => null,
        };
        $replayed = $open === null ? null : $this->replayed($customer, $key, $input, $open);
        if ($replayed !== null) {
            return $this->landed($keyed, $this->withServices($replayed));
        }

        $preview = $this->renewal($subscription, $input);
        if ($gifts->picks !== [] && $preview->with instanceof CustomPrice) {
            throw ValidationException::on('gift_picks', OrderGifts::NOT_OFFERED);
        }
        $method = $this->method($customer, $input, OrderType::Renewal);
        $quote = $this->quote($customer, $key, $input, fn(?string $code): Quote => $this->renewals->priced($subscription, $preview, $code));
        $this->asSeen($subscription, $input, $preview, $keyed);
        $this->holdToPrice($door, $customer, OrderType::Renewal, $method, $key, $input, $quote->amount());
        $seen = $preview->replaces->ids();

        $result = $this->withServices($this->checkout->pay($customer, $method, OrderType::Renewal, $quote->amount(), fn(?OrderKey $key): Order => $this->orders->openPreviewed($customer, $subscription, $preview, $key, $quote, $seen === [] ? null : $seen, $gifts), $key));

        return $this->landed($this->orders->keyed($customer, $key), $result);
    }

    /**
     * Refuse to renew the service replacing other renewals ahead than the website showed: `expected_replaces` — the
     * fingerprint of the preview's `replaces` it drew, blank for none — must be that of what the renewal replaces now
     * (CustomerRenewal::replaces()); and a request made again with the key of a renewal still open, which is paid as it
     * was opened, must find it opened with each of them shown (its delivery replaces those alone, never one unseen).
     *
     * @param array<string, mixed> $input
     * @throws CheckoutRefusedException 409 on `expected_replaces`
     */
    private function asSeen(Subscription $subscription, array $input, RenewalPreview $preview, ?Order $keyed): void
    {
        $replaces = $preview->replaces;
        $opened = $keyed !== null && $keyed->type === OrderType::Renewal && (int) $keyed->subscription_id === $subscription->id;
        if (Input::text($input, 'expected_replaces') !== $replaces->fingerprint || ($opened && array_diff($replaces->ids(), $keyed->replaces_seen ?? []) !== [])) {
            throw CheckoutRefusedException::replacesChanged();
        }
    }

    /**
     * A renewal's checkout as it came out: cancelled — or closed, when it was settled within this very request (a page
     * of it found paid before another was opened, Payments\Services\OnlinePayments::paidBefore(), or the same request
     * paying it in that moment) — for a paid renewal its delivery would not make — a renewal ahead its checkout did not
     * show was delivered before it, so it went to the wallet (OrderService, RenewalAheadUnseenException) — is refused in
     * words of its own (CheckoutRefusedException::notRenewed(): where its money is, by the payment that paid it — marked
     * so, Payment::notRenewed() —), not as an order cancelled unpaid or closed elsewhere. `$order` is the one the
     * request's key came to.
     *
     * @throws CheckoutRefusedException 409
     */
    private function landed(?Order $order, CheckoutResult $result): CheckoutResult
    {
        if ($order === null || !in_array($result->outcome, [CheckoutOutcome::Cancelled, CheckoutOutcome::Closed], true)) {
            return $result;
        }
        $payment = $order->refresh()->load('payments.method')->payments->first(static fn(Payment $payment): bool => $payment->notRenewed());
        if ($payment !== null || $order->notes === RenewalAheadUnseenException::REASON) {
            throw CheckoutRefusedException::notRenewed($payment);
        }

        return $result;
    }

    /**
     * The extra traffic, time and devices the customer's service may buy now, as the website shows them: at its plan's
     * prices or the shop's (devices prorated to what it has left), each beside what the order is charged for it — less
     * the customer's largest automatic discount (Pricing::extraOffer(), the customer read once), as the bot's buttons
     * show it — and what each comes to in its list's currency, as its order would keep it (Pricing::extraExact()); a kind
     * is null when none may be bought (CustomerExtras::offersFor()).
     *
     * @return array{traffic: array<string, mixed>|null, time: array<string, mixed>|null, devices: array<string, mixed>|null}
     */
    public function extras(User $customer, Subscription $subscription): array
    {
        $automatic = $this->pricing->automatic($customer);

        return SubscriptionPresenter::extras(
            $this->extras->offersFor([$subscription])[$subscription->id],
            static fn(ExtraKind $kind, string $price): Quote => Pricing::extraOffer($automatic, $subscription, $kind, $price),
            fn(ExtraKind $kind, int $quantity): array => $this->pricing->extraExact($subscription, $kind, $quantity),
        );
    }

    /**
     * Why the extras the service could take are not offered now for their price list's currency (ExtrasSettings::
     * listFor(): its plan's own, else the shop's), in the customer's words: its rate not usable (SellingCurrencies::
     * refusal()), or a price of it past the most at the rate now (CustomerExtras::TOO_MUCH) — as a quote of them would
     * refuse (CustomerExtras::quote()). Null otherwise: extras switched off, its shop selling nothing, none the service
     * may take (CustomerExtras::refusal()) or none sold in the list — a kind simply not sold has no word —, or all sold.
     */
    public function extrasPaused(Subscription $subscription): ?string
    {
        if (!$this->extrasSettings->enabled() || !$subscription->shop()->sells()) {
            return null;
        }
        $list = $this->extrasSettings->listFor($subscription->plan);
        $takes = array_filter(ExtraKind::cases(), fn(ExtraKind $kind): bool => $list->of($kind)->sells() && $this->extras->refusal($subscription, $kind) === null);
        if ($takes === []) {
            return null;
        }
        $paused = $this->currencies->refusal($list->currency);
        if ($paused !== null) {
            return $paused->getMessage();
        }
        foreach ($takes as $kind) {
            if (!$list->currency->isBase() && !$list->of($kind)->within(Package::PRICE_MAX)) {
                return CustomerExtras::TOO_MUCH;
            }
        }

        return null;
    }

    /**
     * Buy extra traffic, time or devices for the customer's service — the amount under the kind's field (`gb`, `days`,
     * `devices`, a whole number as typed) — at what it costs now (CustomerExtras::quote()), paid with `method_id`, held to
     * the bot's gates for how it is paid as a purchase is; at the amount the website showed, when it says (asShown()).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `status` while the service cannot take it; on `gb`/`days`/`devices` for an
     *                             amount that is no whole number or not on sale; on `method_id` or `expected_amount`
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws MethodUnavailableException 422 on `method_id`: the method not open to the customer (switched off, an older
     *                                    account asked, their block list), the price outside its bounds, or its cards
     *                                    full today
     * @throws TooManyUnpaidOrdersException 422
     * @throws TooManyAttemptsException 429
     * @throws CheckoutRefusedException 409 on `expected_amount`: another price now; 503: the shop takes no orders while
     *                                  its bot is switched off
     */
    public function extra(Door $door, User $customer, Subscription $subscription, ExtraKind $kind, array $input, string $key): CheckoutResult
    {
        $this->ordering($customer);
        $typed = Input::wholeOf($input[$kind->field()] ?? null);
        $replayed = $typed === null ? null : $this->replayed($customer, $key, $input, fn(?OrderKey $key): Order => $this->keyedExtra($customer, $subscription, $kind, $typed, $key));
        if ($replayed !== null) {
            return $replayed;
        }

        $quantity = $this->quantity($subscription, $kind, $input);
        $price = $this->extras->quote($subscription, $kind, $quantity);
        $method = $this->method($customer, $input, $kind->orderType());
        $quote = $this->quote($customer, $key, $input, fn(?string $code): Quote => $this->pricing->extra($customer, $subscription, $kind, $price, $code, quantity: $quantity));
        $this->holdToPrice($door, $customer, $kind->orderType(), $method, $key, $input, $quote->amount());

        return $this->checkout->pay($customer, $method, $kind->orderType(), $quote->amount(), fn(?OrderKey $key): Order => $this->orders->openExtra($customer, $subscription, $kind, $quantity, $price, $key, $quote), $key);
    }

    /**
     * Charge the customer's wallet by `amount` (read as the bot reads one: Persian digits, separators, «تومان», and the
     * API's own "50000.00"), within the wallet's bounds, paid with any way but the wallet — through the mini app, held to
     * the bot's gates for how it is paid (CustomerGates::holdBackPayment()).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `amount` or `method_id`; on `status` the number the bot asks at a card payment
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws MethodUnavailableException 422 on `method_id`: the method not open to the customer (switched off, an older
     *                                    account asked, their block list), the price outside its bounds, or its cards
     *                                    full today
     * @throws TooManyUnpaidOrdersException 422
     * @throws TooManyAttemptsException 429
     * @throws CheckoutRefusedException 503: the shop takes no orders while its bot is switched off
     */
    public function topUp(Door $door, User $customer, array $input, string $key): CheckoutResult
    {
        $this->ordering($customer);
        $amount = Input::amountOf($input['amount'] ?? null, Unit::Toman);
        $replayed = $amount === null ? null : $this->replayed($customer, $key, $input, fn(?OrderKey $key): Order => $this->orders->openTopUp($customer, $amount, $key));
        if ($replayed !== null) {
            return $replayed;
        }

        if ($amount === null || !$this->orders->topUpAllowed($amount)) {
            throw ValidationException::on('amount', $this->orders->topUpBounds());
        }
        $method = $this->method($customer, $input, OrderType::WalletTopUp);
        $this->gates->holdBackPayment($door, $customer, OrderType::WalletTopUp, $method, Money::normalize($amount));

        return $this->checkout->pay($customer, $method, OrderType::WalletTopUp, Money::normalize($amount), fn(?OrderKey $key): Order => $this->orders->openTopUp($customer, $amount, $key), $key);
    }

    /**
     * What a checkout came to, as the website is answered: the outcome, the order as it stands (support's notes never),
     * a card transfer's details or an online gateway's page (OrderPresenter::link()), and the service once delivered
     * (delivered()). A checkout that paid nothing is refused instead — an online gateway that would not open the payment
     * among them, in the payment's note.
     *
     * @return array{outcome: string, order: array<string, mixed>, transfer: array{payment_id: int, amount: string, amount_rial: string, card: string|null, holder: string|null, bank: string|null, instructions: string|null, contact: array{text: string, url: string|null}|null, auto_confirmed: bool}|null, link: array<string, mixed>|null, subscription: array<string, mixed>|null}
     * @throws CheckoutRefusedException 422 the wallet short, or its refusal; 409 paid or closed elsewhere a moment ago, or — made again — cancelled since
     */
    public function answer(User $customer, CheckoutResult $result): array
    {
        // Paid, and refused at its delivery by the shop's own rule: why, and where the money is.
        $refused = CheckoutRefusedException::notDelivered($result->closedOrder());
        if ($refused !== null) {
            throw $refused;
        }
        $order = match ($result->outcome) {
            CheckoutOutcome::Short => throw CheckoutRefusedException::short($result->shortfall()),
            CheckoutOutcome::Closed => throw CheckoutRefusedException::closed(),
            CheckoutOutcome::Cancelled => throw CheckoutRefusedException::cancelled(),
            CheckoutOutcome::Refused => throw CheckoutRefusedException::refused($this->presenter->note($result->payment())),
            default => $this->customerOrders->find($customer, $result->order()->id),
        };

        return [
            'outcome' => $result->outcome->value,
            'order' => $this->presenter->present($order),
            'transfer' => $result->outcome !== CheckoutOutcome::Transfer ? null : $this->transfer($result),
            'link' => $result->outcome !== CheckoutOutcome::Link ? null : $this->presenter->link($result->payment(), $result->payLink()),
            'subscription' => $this->delivered($customer, $order),
        ];
    }

    /**
     * The service the customer's order delivered — a purchase's, or the one renewed or given extras — while it is still
     * theirs; null before it is delivered, and once they handed it on.
     *
     * @return array<string, mixed>|null
     */
    public function delivered(User $customer, Order $order): ?array
    {
        if (!($order->type === OrderType::Purchase || $order->type->forService()) || $order->fulfilled_at === null || $order->subscription_id === null) {
            return null;
        }

        try {
            return $this->subscriptions->present($this->subscriptions->find($customer, $order->subscription_id));
        } catch (ModelNotFoundException) {
            // Handed to another customer (or removed) since it was delivered: the order stays theirs, the service not.
            return null;
        }
    }

    /**
     * A card transfer's details, as the bot shows them (CheckoutScreen): the payment the receipt is for, the amount (and,
     * in Rial, the digits a banking app takes: Money::rials()), the card and the method's note — or, for a payment shown
     * no card, taken in support's private chat (PaymentCards::toSupport()), the way to support instead (`contact`: as
     * written in the bot's settings, and as a link when it is one). `auto_confirmed` while its own bank SMS approves it
     * (DepositSettings::approvesItself()): the exact sum approves itself, no receipt needed unless it does not.
     *
     * @return array{payment_id: int, amount: string, amount_rial: string, card: string|null, holder: string|null, bank: string|null, instructions: string|null, contact: array{text: string, url: string|null}|null, auto_confirmed: bool}
     */
    private function transfer(CheckoutResult $result): array
    {
        $card = $result->card();

        return [
            'payment_id' => $result->payment()->id,
            'amount' => $result->payment()->amount,
            'amount_rial' => Money::rials($result->payment()->amount),
            'card' => $card->card,
            'holder' => $card->holder,
            // The owner's word for the card (its bank), when they gave one.
            'bank' => $card->bank,
            'instructions' => $card->instructions !== '' ? $card->instructions : null,
            'contact' => $card->card === null ? ['text' => $this->bot->supportContact(), 'url' => $this->bot->supportUrl()] : null,
            'auto_confirmed' => $this->deposits->approvesItself($result->payment()),
        ];
    }

    /**
     * What a discount code takes off what the customer means to buy, nothing ordered: the same quote their order would
     * be made at (base, each discount line, what is left). `for` names what: purchase (`plan_id`, `server_id` once
     * picked), renewal (`subscription_id`), extra_traffic, extra_time or extra_devices (`subscription_id` and `gb`,
     * `days` or `devices`). Held to the customer's budget of codes that do not hold, so codes cannot be guessed. With the
     * gifts that come with it at that price («هدیه همراه خرید»: a percent of what is paid follows the code) — a purchase
     * with no server named, those of every server it may be picked on (GiftPresenter::plan()).
     *
     * @param array<string, mixed> $input
     * @return array{base: string, discounts: list<array{source: string, label: string, amount: string, percent: int|null}>, amount: string, priced: \stdClass, gifts: list<array<string, mixed>>, gifts_key: string|null}
     * @throws ValidationException 422 on `code`, `for`, `plan_id`, `server_id`, `status`, `gb`, `days` or `devices`
     * @throws NoServerAvailableException 422 on `server_id`
     * @throws RenewalUnderWayException 422 on `status`
     * @throws ModelNotFoundException 404: no service of theirs
     * @throws TooManyAttemptsException 429
     */
    public function checkCode(User $customer, array $input): array
    {
        $code = Input::text($input, 'code');
        if ($code === '') {
            throw ValidationException::on('code', self::NO_CODE);
        }
        $kind = OrderType::tryFrom(Input::text($input, 'for'));
        if ($kind === null || !$kind->forThemselves()) {
            throw ValidationException::on('for', sprintf(self::NO_KIND, OrderType::valuesInWords(array_map(OrderType::from(...), OrderType::FOR_THEMSELVES))));
        }

        [$price, $gifts] = match ($kind) {
            OrderType::Purchase => $this->purchasePrice($customer, $input),
            OrderType::Renewal => $this->renewalPrice($customer, $input),
            default => $this->extraPrice($customer, $input, ExtraKind::of($kind) ?? throw new \LogicException("{$kind->value} is no extra.")),
        };
        try {
            $quote = $this->codes->tried($customer, static fn(): Quote => $price($code));

            return OrderPresenter::quote($quote) + $gifts($quote);
        } catch (DiscountCodeRefusedException $e) {
            throw ValidationException::on('code', $e->getMessage());
        }
    }

    /**
     * The customer's own gift codes («هدیه همراه خرید» gave them: DiscountCodes::ownOf()) that still hold, as own() words
     * them: those for their own next order first — none while the perks are withheld from them, whose checkouts refuse
     * every code (Perks) —, then those for a friend's first purchase.
     *
     * @return list<array{code: string, words: string, type: string, value: string|null, max_discount: string|null, for_friend: bool, ends_at: string|null}>
     */
    public function ownCodes(User $customer): array
    {
        $style = CustomerPriceStyle::orCanonical();
        $codes = $this->codes->ownOf($customer);
        if ($codes !== [] && $this->perks->withheld($customer)) {
            $codes = array_values(array_filter($codes, static fn(DiscountCode $code): bool => $code->user_id === null));
        }

        return array_map(static fn(DiscountCode $code): array => DiscountCodes::own($code, $style), $codes);
    }

    /**
     * The order an extra's key came to, made again: OrderService answers it by the key at the price it was made at. If
     * the key was forgotten that very moment (a week old), a new order at what the amount costs now.
     *
     * @throws ValidationException 422 on `status` or the kind's field: no order for the key, and the amount not sold now
     * @throws RequestKeyReusedException the key came to an order of something else, or with another way to pay
     * @throws TooManyUnpaidOrdersException
     */
    private function keyedExtra(User $customer, Subscription $subscription, ExtraKind $kind, int $quantity, ?OrderKey $key): Order
    {
        $price = ($key === null ? null : $this->orders->keyed($customer, $key->key)?->amount) ?? $this->extras->quote($subscription, $kind, $quantity);

        return $this->orders->openExtra($customer, $subscription, $kind, $quantity, $price, $key);
    }

    /**
     * How checkCode() prices a purchase, and the gifts that come with it at a quote: the plan on sale, on the server named
     * once picked — none named, refused as that server would refuse a plan that does not sell now for its currency
     * (ServerSelector::resolve()), on `plan_id`.
     *
     * @param array<string, mixed> $input
     * @return array{\Closure(?string): Quote, \Closure(Quote): array{gifts: list<array<string, mixed>>, gifts_key: string|null}}
     */
    private function purchasePrice(User $customer, array $input): array
    {
        $plan = $this->onSale(Plan::query()->find(Input::integerOf($input['plan_id'] ?? null) ?? 0));
        $serverId = Input::integerOf($input['server_id'] ?? null);
        $paused = $serverId === null ? $this->currencies->planRefusal($plan) : null;
        if ($paused !== null) {
            throw ValidationException::on('plan_id', $paused->getMessage());
        }
        $server = $serverId === null ? null : $this->selector->resolve($plan, $serverId)['server'];

        return [
            fn(?string $code): Quote => $this->pricing->purchase($customer, $plan, $server, $code),
            fn(Quote $quote): array => $server === null
                ? GiftPresenter::plan($this->promises->browse($customer, [$plan], [$plan->id => $quote], [$plan->id => $this->selector->choices($plan)])[$plan->id])
                : GiftPresenter::promise($this->promises->purchase($customer, $plan, $server, $quote)),
        ];
    }

    /**
     * How checkCode() prices a renewal of the customer's service, while they may renew it — on the plan `plan_id` picks
     * for one without a plan, or with the package `gb` and `days` build —, by the `method` named (one the shop offers);
     * and the gifts that come with it at a quote (none with a package built).
     *
     * @param array<string, mixed> $input
     * @return array{\Closure(?string): Quote, \Closure(Quote): array{gifts: list<array<string, mixed>>, gifts_key: string|null}}
     */
    private function renewalPrice(User $customer, array $input): array
    {
        $subscription = $this->subscriptions->find($customer, Input::integerOf($input['subscription_id'] ?? null) ?? 0);
        $preview = $this->renewal($subscription, $input);
        $with = $preview->with;

        return [
            fn(?string $code): Quote => $this->renewals->priced($subscription, $preview, $code),
            fn(Quote $quote): array => GiftPresenter::renewal($subscription, $with instanceof Plan ? $this->promises->renewal($customer, $subscription, $with, $quote, replaces: $preview->replaces) : GiftPromise::none()),
        ];
    }

    /**
     * How checkCode() prices extra traffic, time or devices for the customer's service: that amount, as it is sold now —
     * and as its list writes it in its currency (`priced` of the quote, as the order of it would keep it). No gifts come
     * with an extra.
     *
     * @param array<string, mixed> $input
     * @return array{\Closure(?string): Quote, \Closure(Quote): array{gifts: list<array<string, mixed>>, gifts_key: string|null}}
     */
    private function extraPrice(User $customer, array $input, ExtraKind $kind): array
    {
        $subscription = $this->subscriptions->find($customer, Input::integerOf($input['subscription_id'] ?? null) ?? 0);
        $quantity = $this->quantity($subscription, $kind, $input);
        $base = $this->extras->quote($subscription, $kind, $quantity);

        return [
            fn(?string $code): Quote => $this->pricing->extra($customer, $subscription, $kind, $base, $code, quantity: $quantity),
            static fn(Quote $quote): array => ['gifts' => [], 'gifts_key' => null],
        ];
    }

    /**
     * The plan while it is on sale: switched on, not kept from sale by the owner and in the purchase lists (Plan::onSale():
     * not a plan only renewed), covered by an agent's traffic, and on a server that can deliver it now.
     *
     * @throws ValidationException 422 on `plan_id`
     */
    private function onSale(?Plan $plan): Plan
    {
        if ($plan === null || !$plan->onSale() || !$this->selector->covers($plan) || $this->selector->choices($plan) === []) {
            throw ValidationException::on('plan_id', self::NOT_ON_SALE);
        }

        return $plan;
    }

    /**
     * What the `gb` and `days` asked for cost, while the builder is offered (CustomServices::quote()) — `$offered` when
     * the caller knows it is already (a server of it found), or that it renews the service they are for.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `status` while it is not offered; on `gb` or `days`: no whole number, or out of bounds
     */
    private function builtPrice(array $input, bool $offered = false): CustomPrice
    {
        if (!$offered && !$this->custom->offered()) {
            throw $this->builderOff();
        }
        [$gb, $days] = self::package($input);

        return $this->custom->quote(
            $gb ?? throw ValidationException::on(CustomQuantity::Traffic->field(), sprintf(self::NOT_A_QUANTITY, CustomQuantity::Traffic->unit())),
            $days ?? throw ValidationException::on(CustomQuantity::Days->field(), sprintf(self::NOT_A_QUANTITY, CustomQuantity::Days->unit())),
        );
    }

    /**
     * The package a request asks for — `gb` and `days` —, each null when it is no whole number.
     *
     * @param array<string, mixed> $input
     * @return array{int|null, int|null}
     */
    private static function package(array $input): array
    {
        return [Input::wholeOf($input[CustomQuantity::Traffic->field()] ?? null), Input::wholeOf($input[CustomQuantity::Days->field()] ?? null)];
    }

    /**
     * What a renewal request renews with: the package `gb` and `days` build (CustomServices::quote(), while the builder
     * renews), the plan `plan_id` names, or — neither sent — the service's own plan (null).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `status` while the builder renews nothing; on `gb` or `days`; on `plan_id` sent
     *                             with them
     */
    private function renewsWith(array $input): int|CustomPrice|null
    {
        $planId = Input::integerOf($input['plan_id'] ?? null);
        if (($input['gb'] ?? null) === null && ($input['days'] ?? null) === null) {
            return $planId;
        }
        if ($planId !== null) {
            throw ValidationException::on('plan_id', self::PLAN_OR_PACKAGE);
        }

        return $this->builtPrice($input, $this->custom->renews());
    }

    /**
     * Why the service has no renewal (CustomerRenewal::refusal()) with `$with` (what the request renews with: a plan's id,
     * a package built, or null for the service's own plan), in the website's words under its field: its server's services
     * are frozen, or its renewals closed, it may not be renewed now, or not yet — from when said —, or the builder is
     * offered no more (on `status`); a renewal of it is under way (RenewalUnderWayException, on `status`); one renewed on
     * its own plan was named another (on `plan_id`) or a package (on `gb`); one renewed on what its customer picks had
     * nothing picked, or a plan not among its choices (on `plan_id`); a method the shop does not offer (on `method`). The
     * service's own plan not renewed now for its currency — its rate not usable (Catalog\Services\SellingCurrencies) — is
     * said so in the customer's words under the same field (pausedPlan()), as is the builder whose tiers' currency is not
     * (builderOff()).
     */
    private function refused(Subscription $subscription, ?RenewalRefusal $refusal, int|CustomPrice|null $with = null): DomainRuleException
    {
        // Its own plan not sold for its currency, the core finds nothing else to renew it on — or other plans to pick, which
        // a service renewed on its own plan is not offered (StoreSubscription's `picks_plan`): the currency is why.
        $paused = in_array($refusal, [RenewalRefusal::NotRenewable, RenewalRefusal::PlanNotOffered, RenewalRefusal::PickAPlan, null], true) ? $this->pausedPlan($subscription, $with) : null;
        if ($paused !== null) {
            return ValidationException::on($refusal === RenewalRefusal::PlanNotOffered ? 'plan_id' : 'status', $paused);
        }

        return match ($refusal) {
            RenewalRefusal::MethodNotOffered => ValidationException::on('method', self::METHOD_NOT_OFFERED),
            RenewalRefusal::SellingSuspended => SellingSuspendedException::onStatus(),
            RenewalRefusal::Frozen => ValidationException::on('status', self::RENEWALS_FROZEN),
            RenewalRefusal::Closed => ValidationException::on('status', self::RENEWALS_CLOSED),
            RenewalRefusal::RenewsOnItsPlan => ValidationException::on(CustomQuantity::Traffic->field(), self::RENEWS_ON_ITS_PLAN),
            RenewalRefusal::PlanNotOffered => ValidationException::on('plan_id', self::PLAN_NOT_OFFERED),
            RenewalRefusal::NotYet => ValidationException::on('status', sprintf(self::NOT_YET, $this->renewals->window($subscription)->when())),
            RenewalRefusal::UnderWay => new RenewalUnderWayException($subscription),
            RenewalRefusal::BuilderOff => $this->builderOff(),
            RenewalRefusal::PickAPlan => ValidationException::on('plan_id', self::PICK_A_PLAN),
            RenewalRefusal::PickAPlanOrPackage => ValidationException::on('plan_id', self::PICK_A_PLAN_OR_PACKAGE),
            // Null: it was renewable a moment ago, and is not now. One the wallet pays as it is used never is.
            RenewalRefusal::NotRenewable, null => ValidationException::on('status', $subscription->isMetered() ? MeteredGates::RENEWAL : self::NOT_RENEWABLE),
        };
    }

    /**
     * Why the service is not renewed on its own plan — what the request renews with when it names nothing, or names that
     * plan — while that plan does not sell now for its currency, in the customer's words (SellingCurrencies::
     * planRefusal()): a while later it renews again. Null for anything else: a package or another plan named (refused for
     * what the service may pick), no plan, a test account, a service in no state to renew or a plan not offered in
     * renewals (refused whatever its currency), or a plan that sells as far as its currency goes (refused for something
     * else).
     */
    private function pausedPlan(Subscription $subscription, int|CustomPrice|null $with): ?string
    {
        $plan = $subscription->plan;
        $own = $with === null || $with === $plan?->id;
        if ($plan === null || !$own || $subscription->is_test || !$plan->for_renewal || !in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Expired], true)) {
            return null;
        }

        return $this->currencies->planRefusal($plan)?->getMessage();
    }

    /**
     * Why the builder («سرویس دلخواه») is not offered now for its tiers' currency, in the customer's words: while it is
     * switched on in the main shop and that currency has no usable rate (SellingCurrencies::refusal(): a while later it
     * sells again); null otherwise — switched off, an agent's shop, or a currency usable (a price past the most at the
     * rate now is its quote's refusal, CustomServices::TOO_MUCH: the builder is offered meanwhile).
     */
    public function builderPaused(): ?string
    {
        return CurrentBot::isMain() && $this->customSettings->enabled() ? $this->currencies->refusal($this->custom->currency())?->getMessage() : null;
    }

    /** The builder not offered now, on `status`: why, when it is its currency (builderPaused()); otherwise CustomServices::OFF. */
    private function builderOff(): ValidationException
    {
        return ValidationException::on('status', $this->builderPaused() ?? CustomServices::OFF);
    }

    /**
     * The builder's server `$serverId` names among those it may build on now (CustomServices::server(): the only one,
     * none named) — refused as it refuses, the builder not offered said as builderOff() says it.
     *
     * @throws ValidationException 422 on `status` while the builder is not offered; on `server_id`
     */
    private function builderServer(?int $serverId): Server
    {
        try {
            return $this->custom->server($serverId);
        } catch (ValidationException $e) {
            throw $e->errors() === ['status' => [CustomServices::OFF]] ? $this->builderOff() : $e;
        }
    }

    /**
     * The renewal method `method` names while the shop offers it; the first it offers when none is named
     * (CustomerRenewal::resolveMethod()).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `method`
     */
    private function renewalMethod(array $input): RenewalMethod
    {
        $named = Input::text($input, 'method');
        $method = $named === '' ? null : RenewalMethod::tryFrom($named) ?? throw ValidationException::on('method', self::METHOD_NOT_OFFERED);

        return $this->renewals->resolveMethod($method) ?? throw ValidationException::on('method', self::METHOD_NOT_OFFERED);
    }

    /**
     * The extra's amount typed under the kind's field. When it is no whole number, the service's own state is said first
     * (what quote() would say), then that the amount is none.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `status` or the kind's field
     */
    private function quantity(Subscription $subscription, ExtraKind $kind, array $input): int
    {
        $quantity = Input::wholeOf($input[$kind->field()] ?? null);
        if ($quantity !== null) {
            return $quantity;
        }
        $problem = $this->extras->refusal($subscription, $kind);

        throw $problem !== null ? ValidationException::on('status', $problem) : ValidationException::on($kind->field(), sprintf(self::NOT_A_QUANTITY, $kind->unit()));
    }

    /**
     * What the order costs: `$price` with the request's `discount_code`, held to the customer's budget of codes that do
     * not hold (DiscountCodes::tried()). The code is ignored when the key already came to an order: a repeat is answered
     * by that order, whatever its code says now.
     *
     * @param array<string, mixed> $input
     * @param \Closure(?string): Quote $price
     * @throws DiscountCodeRefusedException 422 on `discount_code`
     * @throws TooManyAttemptsException 429: too many codes that did not hold
     */
    private function quote(User $customer, string $key, array $input, \Closure $price): Quote
    {
        $code = Input::text($input, 'discount_code');
        if ($code === '' || $this->orders->keyed($customer, $key) !== null) {
            return $price(null);
        }

        return $this->codes->tried($customer, static fn(): Quote => $price($code));
    }

    /**
     * Hold the request to what it would be charged — the order its key came to at its own amount (Checkout::pay() pays
     * that one), else `$price` —, before anything is ordered: the number the bot asks at a card payment
     * (CustomerGates::holdBackPayment()), then the amount the website showed (asShown()).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `status`: the number; on `expected_amount`: no whole Toman
     * @throws CheckoutRefusedException 409 on `expected_amount`: another price now
     */
    private function holdToPrice(Door $door, User $customer, OrderType $type, PaymentMethod $method, string $key, array $input, string $price): void
    {
        $charged = $this->orders->keyed($customer, $key)->amount ?? $price;
        $this->gates->holdBackPayment($door, $customer, $type, $method, $charged);
        self::asShown($input, $charged);
    }

    /**
     * Refuse to charge what the website did not show: with `expected_amount` (read as the API's amounts are, null or
     * blank for none), `$charged` must be that amount, or nothing is ordered. Sent before a sale ended or a first
     * purchase was paid elsewhere, the request is told the price now.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `expected_amount`: no whole Toman
     * @throws CheckoutRefusedException 409 on `expected_amount`: another price now
     */
    private static function asShown(array $input, string $charged): void
    {
        $sent = $input['expected_amount'] ?? null;
        if ($sent === null || (is_string($sent) && trim($sent) === '')) {
            return;
        }
        $shown = Input::amountOf($sent, Unit::Toman) ?? throw ValidationException::on('expected_amount', Validation::notWholeToman('مبلغ نمایش‌داده‌شده (expected_amount)'));
        if (Money::compare($shown, $charged) !== 0) {
            throw CheckoutRefusedException::repriced($charged);
        }
    }

    /**
     * The order a repeated request's key came to, answered as it stands (Checkout::replayed()) — paid or closed, whatever
     * way to pay is asked now —; null for a new request, or one without a `method_id` to key it by.
     *
     * @param array<string, mixed> $input
     * @param \Closure(?OrderKey): Order $open How the request would open its order
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     */
    private function replayed(User $customer, string $key, array $input, \Closure $open): ?CheckoutResult
    {
        $methodId = $this->turns->decided($customer, $key) === null
            ? Input::integerOf($input['method_id'] ?? null)
            : (int) RequestKey::query()->where('user_id', $customer->id)->where('key', $key)->value('payment_method_id');

        return $methodId === null ? null : $this->checkout->replayed($customer, new OrderKey($key, $methodId), $open);
    }

    /**
     * The way to pay `method_id` names, while it may pay that kind of order at all (PaymentMethods::pickable()) — the
     * rest is asked by the checkout itself with the price (Checkout::pay(), PaymentMethods::allow()): who may use it (its
     * switch, the account age it asks, the customer's own rule on it — a free order whatever their rules: the wallet
     * settles it) and what it takes (its bounds, a card with room — a card method `$customer` holds an open payment of is
     * theirs to ask again —, a Telegram account), each refused in words of its own under `method_id`.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `method_id`
     */
    private function method(User $customer, array $input, OrderType $type): PaymentMethod
    {
        $id = Input::integerOf($input['method_id'] ?? null) ?? throw ValidationException::on('method_id', self::NO_METHOD);
        $method = $this->methods->pickable($id, $type);
        if ($method !== null) {
            return $method;
        }

        $wallet = $type === OrderType::WalletTopUp && PaymentMethod::query()->find($id)?->isWallet() === true;
        throw ValidationException::on('method_id', $wallet ? self::WALLET_TOP_UP : self::NOT_PAYABLE);
    }

    /**
     * Start an ordering request: refused while the shop takes no orders — nor, an agent's shop whose selling is
     * suspended (Bot::sells()), any order: a receipt for one made before is still taken —, then counted against
     * the customer's window.
     *
     * @throws CheckoutRefusedException 503
     * @throws TooManyAttemptsException 429
     */
    private function ordering(User $customer): void
    {
        $this->takingOrders();
        if (!CurrentBot::get()->sells()) {
            throw CheckoutRefusedException::suspended();
        }
        $this->limiter->enforce([['checkout|' . $customer->id, self::CHECKOUTS, self::CHECKOUT_WINDOW]], 'درخواست‌های پرداخت زیادی فرستاده‌اید');
    }
}
