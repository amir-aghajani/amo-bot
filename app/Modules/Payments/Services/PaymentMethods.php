<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Database\OpenedRow;
use App\Core\Database\Sorting;
use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Drivers\Outside\OutsideGateway;
use App\Modules\Payments\Drivers\Wallet\WalletGateway;
use App\Modules\Payments\DTO\MethodAmount;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Exceptions\BuiltinMethodException;
use App\Modules\Payments\Exceptions\MethodInUseException;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\MethodSettings;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Rates\Exceptions\CurrencyUnavailableException;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Support\Converter;
use App\Modules\Users\Models\User;
use App\Support\Input;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Prices\PriceStyle;
use App\Support\Text;
use App\Support\Validation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The payment-method rows: kept by the panels (a row's settings are its driver's form, a card method's cards a list of
 * their own — PaymentCards) and offered at checkout for the amounts within their bounds. A built-in method (the wallet,
 * the outside row) has one row per shop, never added or deleted; a row with payments is never deleted either. The outside
 * row is support's alone: never offered, nor listed. A method whose gateway is asked in another currency than Toman
 * (GatewayDriver::currency(): NOWPayments' dollars) asks each order in it (asks()), and is offered only while it can:
 * its currency's rate usable now («نرخ ارز»), or a rate of its own (Contracts\OwnRate).
 */
final class PaymentMethods
{
    private const LABEL_MAX = 60;

    /** The most days of account age a method may ask («حداقل عمر حساب (روز)»): ten years. */
    public const ACCOUNT_DAYS_MAX = 3650;

    /** A method whose driver this installation no longer has: its form is not saved again, nor is it switched on. */
    public const NOT_INSTALLED = 'درایور این روش نصب نیست؛ فقط می‌شود آن را خاموش یا حذف کرد.';

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly PaymentCards $cards,
        private readonly MethodSettings $settings,
        private readonly MethodAccess $access,
        private readonly ConnectionInterface $db,
        private readonly ExchangeRates $rates,
    ) {}

    /** @return list<array<string, mixed>> Every row in checkout order, for the admin screen — never the outside row, support's alone. */
    public function all(): array
    {
        return $this->present(self::listed()->withCount(self::counted())->oldest('sort')->oldest('id')->get()->all());
    }

    /**
     * One of the screen's rows (all()) by id, to edit, switch or delete: the outside row is no more found here than listed.
     *
     * @throws ModelNotFoundException 404
     */
    public function find(int $id): PaymentMethod
    {
        return self::listed()->findOrFail($id);
    }

    /**
     * The methods offered for this kind of order at `$amount`, in checkout order: those `$customer` may use now
     * (MethodAccess: switched on and their account old enough, or on its allow list — never on its block list; for a
     * guest, on and asking no age), with an installed driver, able to pay it (pays()), able to ask in their gateway's
     * currency now (pricesNow(): Toman, a usable rate, or one of their own), the amount within their bounds (within())
     * and — a card method — with a card `$customer` may be shown (one limited to customer groups to their
     * members alone; a guest, the cards for everyone) that has room for it today — or one `$customer` holds a payment of
     * waiting on such an order, which asking again shows them; any while the shop takes card payments in support's
     * private chat (PaymentCards::offers()) —; never one whose gateway's payer is a Telegram account to a `$customer`
     * without one (Rialit to a website customer signed in by SMS). A null amount is any: the bounds and the caps are not
     * asked. Nothing to pay (a free order) is taken by any method switched on — or that `$customer` is on the allow list
     * of — whatever their block list and their account's age (MethodAccess::offeredFree()), and whatever its bounds (as
     * for any amount: still never a card method with no card on): the wallet settles it, whichever way it names
     * (Checkout::pay()).
     *
     * @return list<PaymentMethod>
     */
    public function forOrder(OrderType $type, ?string $amount, ?User $customer = null): array
    {
        [$methods, $rules] = MethodAccess::withRules(PaymentMethod::query()->oldest('sort')->oldest('id'), $customer);

        return array_values(array_filter($methods, fn(PaymentMethod $method): bool => $this->offeredNow($method, $type, $amount, $customer, $rules)));
    }

    /**
     * One of forOrder()'s methods by id; null when it is not offered for that kind of order at that amount (null: any;
     * nothing to pay: a free order, as forOrder() takes it).
     */
    public function payable(int $id, OrderType $type, ?string $amount, ?User $customer = null): ?PaymentMethod
    {
        [$found, $rules] = MethodAccess::withRules(PaymentMethod::query()->whereKey($id), $customer);
        $method = $found[0] ?? null;

        return $method !== null && $this->offeredNow($method, $type, $amount, $customer, $rules) ? $method : null;
    }

    /**
     * The method `$id` while it may pay a `$type` order at all (offers(): its driver installed, never the outside row, nor
     * the wallet for its own top-up), whoever may use it and whatever it takes — for a checkout that picks its way to pay
     * before its price is known (the website's, Store\Services\CustomerCheckout): Checkout::pay() asks the rest with the
     * price (allow()), refusing in words of its own a customer the method is not open to (MethodAccess) and letting a free
     * order through. Null for no such method, or one that never pays that kind of order.
     */
    public function pickable(int $id, OrderType $type): ?PaymentMethod
    {
        $method = PaymentMethod::query()->find($id);

        return $method !== null && $this->offers($method, $type) ? $method : null;
    }

    /**
     * Whether `$customer` is on the block list of the method `$id` — the bot's checkout's refusal of it said apart (its
     * popup, CheckoutScreen): false for no such method.
     */
    public function blocks(int $id, User $customer): bool
    {
        return $this->access->blocks($id, $customer->id);
    }

    /**
     * Refuse a `$type` order of `$amount` the method does not take now (takes()), in the customer's words: the one check
     * of every checkout (Checkout::pay()), the bot's and the website's.
     *
     * @throws MethodUnavailableException 422 on `method_id`: the customer on its block list, it switched off or asking an
     *                                    older account (and they not on its allow list), asking in a currency whose rate
     *                                    is not usable now, outside its bounds, no card of it with room today, or a
     *                                    gateway whose payer is a Telegram account and a customer without one
     */
    public function allow(PaymentMethod $method, OrderType $type, string $amount, ?User $customer = null): void
    {
        $refusal = $this->refusal($method, $type, $amount, $customer);
        if ($refusal !== null) {
            throw $refusal;
        }
    }

    /**
     * What the method asks for `$order` in its gateway's currency (asksFor()): its exact price in it, or its Toman
     * converted; null for a method asked in Toman.
     *
     * @throws CurrencyUnavailableException while it cannot ask in its currency (pricesNow())
     */
    public function asks(PaymentMethod $method, Order $order): ?MethodAmount
    {
        return $this->asksFor($method, $order->amount, $order->pricedIn());
    }

    /**
     * What the method would ask for `$toman` in its gateway's currency — `$priced`'s amount in it, when the price was
     * written exactly in it (the order's, or a quote's before it is ordered: Orders\DTO\Quote::priced()), else the Toman
     * converted, rounded up to its scale —, with the rate beside it: the method's own (Contracts\OwnRate), else the
     * currency's payment rate («نرخ ارز» without the owner's markup, ExchangeRates::paymentRate(): the markup raises
     * prices written in a currency, never lowers what a payment in it asks). For an exact price that rate is what it was
     * worth (Payment::worth()). Null for a method asked in Toman, whose amount is the Toman itself. A Tether price is no
     * dollars: a dollar method converts it. What a checkout shows beside a method before anything is ordered.
     *
     * @param array<string, string> $priced By currency code
     * @throws CurrencyUnavailableException while it cannot ask in its currency (pricesNow())
     */
    public function asksFor(PaymentMethod $method, string $toman, array $priced = []): ?MethodAmount
    {
        $currency = $this->gateways->currency($method);
        if ($currency->isBase()) {
            return null;
        }
        $rate = $this->gateways->ownRate($method) ?? $this->rates->paymentRate($currency) ?? throw new CurrencyUnavailableException($this->rates->state($currency));
        $exact = $priced[$currency->value] ?? null;
        if ($exact !== null && Money::isDecimal($exact)) {
            return new MethodAmount($currency, $exact, $rate);
        }

        return new MethodAmount($currency, Converter::fromToman(Money::atLeastZero(Money::normalize($toman)), $currency, $rate), $rate);
    }

    /**
     * asksFor() for a screen that shows the amount beside the method and has nothing to refuse: null too while the method
     * cannot ask in its currency — its rate gone a moment after it was offered.
     *
     * @param array<string, string> $priced By currency code
     */
    public function wouldAsk(PaymentMethod $method, string $toman, array $priced = []): ?MethodAmount
    {
        try {
            return $this->asksFor($method, $toman, $priced);
        } catch (CurrencyUnavailableException) {
            return null;
        }
    }

    /**
     * Whether the method can ask an order in its gateway's currency now: Toman always; another while its rate is usable
     * («نرخ ارز») or the method has a rate of its own (Contracts\OwnRate).
     */
    private function pricesNow(PaymentMethod $method): bool
    {
        $currency = $this->gateways->currency($method);

        return $currency->isBase() || $this->gateways->ownRate($method) !== null || $this->rates->usable($currency);
    }

    /**
     * Whether `$amount` is within the method's bounds (`min_amount`, `max_amount`). Nothing to pay is within any: a free
     * order is settled whatever was picked (Checkout::pay()).
     */
    public static function within(PaymentMethod $method, string $amount): bool
    {
        return !Money::isPositive($amount)
            || (($method->min_amount === null || Money::compare($amount, $method->min_amount) >= 0)
                && ($method->max_amount === null || Money::compare($amount, $method->max_amount) <= 0));
    }

    /**
     * The method's bounds in the customer's words: «برای مبلغ‌های بین ۱۰٬۰۰۰ تومان و ۵۰۰٬۰۰۰ تومان است» — in `$style`, else
     * in the style of the customer the work answers (CustomerPriceStyle), full Toman outside one.
     */
    public static function boundsInWords(PaymentMethod $method, ?PriceStyle $style = null): string
    {
        $style ??= CustomerPriceStyle::orCanonical();

        return match (true) {
            $method->min_amount !== null && $method->max_amount !== null => sprintf('برای مبلغ‌های بین %s و %s است', $style->format($method->min_amount), $style->format($method->max_amount)),
            $method->min_amount !== null => sprintf('برای مبلغ‌های از %s به بالا است', $style->format($method->min_amount)),
            $method->max_amount !== null => sprintf('برای مبلغ‌های تا %s است', $style->format($method->max_amount)),
            default => 'برای هر مبلغی است',
        };
    }

    /**
     * Whether `$customer` is offered the method for a `$type` order of `$amount` now — forOrder()'s whole rule for one row.
     * A free order is asked of what it takes as any amount is: neither its bounds nor its caps.
     *
     * @param array<int, MethodRule> $rules
     */
    private function offeredNow(PaymentMethod $method, OrderType $type, ?string $amount, ?User $customer, array $rules): bool
    {
        return $this->open($method, $amount, $customer, $rules)
            && $this->offers($method, $type)
            && $this->asksNow($method, $amount)
            && $this->takes($method, $type, self::free($amount) ? null : $amount, $customer);
    }

    /**
     * Whether the method takes a `$type` order of `$amount` (null: any): within its bounds, — a card method — a card of
     * it `$customer` may be shown with room for it today (PaymentCards::offers()), and — a gateway whose payer is a
     * Telegram account (GatewayRegistry::lacksPayer(): Rialit) — a `$customer` who has one. Who may use it at all
     * (MethodAccess) is forOrder()'s and payable()'s, and refusal()'s for an amount; so is whether it can ask in its
     * currency now (asksNow()). Nothing to pay it takes whatever it is: the wallet settles a free order (Checkout::pay()).
     */
    private function takes(PaymentMethod $method, OrderType $type, ?string $amount, ?User $customer = null): bool
    {
        return $amount === null
            ? !$this->gateways->lacksPayer($method, $customer) && (!$this->gateways->isManual($method) || $this->cards->offers($method, $type, null, $customer))
            : $this->limit($method, $type, $amount, $customer) === null;
    }

    /**
     * Whether the method may be offered for `$amount` (null: any) as far as its currency goes: it can ask in it now
     * (pricesNow()) — or there is nothing to pay, which the wallet settles whatever was picked (Checkout::pay()).
     */
    private function asksNow(PaymentMethod $method, ?string $amount): bool
    {
        return self::free($amount) || $this->pricesNow($method);
    }

    /**
     * Why `$customer` may not pay a `$type` order of `$amount` with the method now; null when they may. Nothing to pay is
     * never refused — the wallet settles it, whoever the customer is —; then who may use the method (MethodAccess), then
     * what it takes (limit()).
     */
    private function refusal(PaymentMethod $method, OrderType $type, string $amount, ?User $customer): ?MethodUnavailableException
    {
        if (!Money::isPositive($amount)) {
            return null;
        }

        return $this->access->refusal($method, $customer) ?? $this->limit($method, $type, $amount, $customer);
    }

    /**
     * Whether `$customer` may use the method for an order of `$amount` (MethodAccess): offered now (state()), or — nothing
     * to pay — offered for a free order (offeredFree()).
     *
     * @param array<int, MethodRule> $rules
     */
    private function open(PaymentMethod $method, ?string $amount, ?User $customer, array $rules): bool
    {
        return self::free($amount)
            ? $this->access->offeredFree($method, $customer, $rules)
            : $this->access->state($method, $customer, $rules)->offered();
    }

    /** Whether `$amount` is nothing to pay (a free order) — not null, which is any amount. */
    private static function free(?string $amount): bool
    {
        return $amount !== null && !Money::isPositive($amount);
    }

    /** Why the method does not take a `$type` order of `$amount` now (takes()), whoever may use it; null when it does. */
    private function limit(PaymentMethod $method, OrderType $type, string $amount, ?User $customer): ?MethodUnavailableException
    {
        return match (true) {
            !Money::isPositive($amount) => null,
            !$this->pricesNow($method) => MethodUnavailableException::currency($method, $this->gateways->currency($method)),
            $this->gateways->lacksPayer($method, $customer) => MethodUnavailableException::noTelegram($method),
            !self::within($method, $amount) => MethodUnavailableException::outOfBounds($method),
            $this->gateways->isManual($method) && !$this->cards->offers($method, $type, $amount, $customer) => MethodUnavailableException::noCard($method),
            default => null,
        };
    }

    /** Whether the method may pay that kind of order: any, except the wallet paying its own top-up. */
    public static function pays(PaymentMethod $method, OrderType $type): bool
    {
        return !($method->isWallet() && $type === OrderType::WalletTopUp);
    }

    /**
     * Whether an enabled method is offered for that kind of order: its driver is installed and it pays it. Never the
     * outside row: support records money taken outside the shop with it, no customer picks it.
     */
    private function offers(PaymentMethod $method, OrderType $type): bool
    {
        return $this->gateways->find($method->driver) !== null && !$method->isOutside() && self::pays($method, $type);
    }

    /** @return Builder<PaymentMethod> The rows the payment methods screen keeps: every one but the outside row. */
    private static function listed(): Builder
    {
        return PaymentMethod::query()->where('driver', '!=', OutsideGateway::key());
    }

    /** The built-in wallet, while it is switched on — what an automatic renewal pays with. */
    public function enabledWallet(): ?PaymentMethod
    {
        return PaymentMethod::enabled()->where('driver', WalletGateway::key())->first();
    }

    /** The built-in wallet, switched on or not: what settles a free order (Checkout::pay()). */
    public function wallet(): PaymentMethod
    {
        return PaymentMethod::query()->where('driver', WalletGateway::key())->firstOrFail();
    }

    /** The built-in outside row: money support took outside the shop for an order it made (Orders\Services\ManualOrders). */
    public function outside(): PaymentMethod
    {
        return PaymentMethod::query()->where('driver', OutsideGateway::key())->firstOrFail();
    }

    /** @return list<array<string, mixed>> The drivers for the "add method" picker, each described with its form — never the outside one. */
    public function drivers(): array
    {
        $listed = array_filter($this->gateways->all(), static fn(GatewayDriver $driver): bool => $driver->key() !== OutsideGateway::key());

        return array_values(array_map(static fn(GatewayDriver $driver): array => $driver->describe()->toArray(), $listed));
    }

    /**
     * Creates the built-in methods (the wallet, the outside row) in the current shop, when an agent's shop opens (the main
     * shop's come with database/schema.php).
     */
    public function createBuiltins(): void
    {
        foreach ($this->gateways->all() as $driver) {
            if ($this->gateways->builtin($driver->key())) {
                PaymentMethod::query()->create(['driver' => $driver->key(), 'label' => $driver->describe()->label, 'config' => [], 'enabled' => true, 'sort' => Sorting::next(PaymentMethod::class)]);
            }
        }
    }

    /**
     * @param array<string, mixed> $input `driver`, `label`, `enabled` + the driver's own fields
     * @throws ValidationException
     */
    public function create(array $input): PaymentMethod
    {
        $key = Input::text($input, 'driver');
        $driver = $this->gateways->find($key) ?? throw ValidationException::on('driver', 'این نوع روش پرداخت وجود ندارد.');
        if ($this->gateways->builtin($key)) {
            throw ValidationException::on('driver', 'این روش داخلی است و یک بار بیشتر وجود ندارد.');
        }

        [$attributes, $cards] = $this->form($driver, $input, null);

        return $this->db->transaction(function () use ($attributes, $key, $cards): PaymentMethod {
            $method = PaymentMethod::query()->create($attributes + [
                'driver' => $key,
                'enabled' => true,
                'sort' => Sorting::next(PaymentMethod::class),
            ]);
            if ($cards !== null) {
                $this->cards->keep($method, $cards);
            }

            return $method;
        });
    }

    /**
     * The whole form again: label, bounds, the driver's fields (a card method's cards too), the switch when sent. The
     * method's cards are locked before they are read: a payment shown one of them at this moment (PaymentCards::pick())
     * is made before the form is judged — so its card keeps its number and stays — or after the edit, shown it as saved. The
     * method's own row is locked after them, as a payment locks the two. Saved on the method as its form was opened
     * (OpenedRow), and touched whatever changed: its cards alone are a save of it too.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    public function update(PaymentMethod $method, array $input): PaymentMethod
    {
        $driver = $this->gateways->find($method->driver) ?? throw ValidationException::on('driver', self::NOT_INSTALLED);
        $this->db->transaction(function () use ($method, $driver, $input): void {
            // A gateway has no cards: the read would lock the gap where they would be, and another method's new card waits on it.
            if ($this->gateways->isManual($method)) {
                $method->cards()->lockForUpdate()->get();
            }
            OpenedRow::save($method, $input, function () use ($method, $driver, $input): void {
                [$attributes, $cards] = $this->form($driver, $input, $method);
                $method->fill($attributes)->touch();
                if ($cards !== null) {
                    $this->cards->keep($method, $cards);
                }
            });
        });

        return $method;
    }

    /**
     * The method's switch. One whose driver is no longer installed is only switched off: switched on it would still be
     * offered to nobody (offers()).
     *
     * @throws ValidationException 422 on `enabled`: switching on a method whose driver is no longer installed
     */
    public function setEnabled(PaymentMethod $method, bool $enabled): PaymentMethod
    {
        if ($enabled && $this->gateways->find($method->driver) === null) {
            throw ValidationException::on('enabled', self::NOT_INSTALLED);
        }
        $method->forceFill(['enabled' => $enabled])->save();

        return $method;
    }

    /**
     * @throws BuiltinMethodException
     * @throws MethodInUseException once payments were made with it — switch it off instead
     */
    public function delete(PaymentMethod $method): void
    {
        if ($this->gateways->builtin($method->driver)) {
            throw new BuiltinMethodException($method);
        }
        $payments = $method->payments()->count();
        if ($payments > 0) {
            throw new MethodInUseException($method, $payments);
        }

        $method->delete();
    }

    /**
     * New checkout order: the ids as they should appear; rows left out keep their place after the listed ones.
     *
     * @param list<int> $ids
     */
    public function reorder(array $ids): void
    {
        Sorting::reorder(PaymentMethod::class, $ids);
    }

    /** @return array<string, mixed> One row of the screen (all()), after an edit: its payments and lists counted now. */
    public function presentOne(PaymentMethod $method): array
    {
        return $this->present([$method->loadCount(self::counted())])[0];
    }

    /**
     * What a row of the screen counts beside it: its payments, and the customers on its allow list and its block list.
     *
     * @return array{0: 'payments', 'rules as allowed_count': \Closure(Builder<PaymentMethodUser>): Builder<PaymentMethodUser>, 'rules as blocked_count': \Closure(Builder<PaymentMethodUser>): Builder<PaymentMethodUser>}
     */
    private static function counted(): array
    {
        return [
            'payments',
            'rules as allowed_count' => static fn(Builder $rules): Builder => $rules->where('rule', MethodRule::Allow->value),
            'rules as blocked_count' => static fn(Builder $rules): Builder => $rules->where('rule', MethodRule::Block->value),
        ];
    }

    /**
     * The screen's rows of `$methods`, their payments and their lists counted with them (counted()), and the account age
     * each asks (`min_account_days`). A row's settings are shown as its driver's form presents them — none for a driver no
     * longer installed, since nothing then says which are secrets —; a card method's cards beside them
     * (PaymentCards::present(), read for every method at once), with whether a card is shown at all now (`to_support`: not
     * while the shop takes card payments in support's private chat, PaymentCards::toSupport()).
     *
     * @param list<PaymentMethod> $methods
     * @return list<array<string, mixed>>
     */
    private function present(array $methods): array
    {
        $manual = array_values(array_filter($methods, $this->gateways->isManual(...)));
        $cards = $this->cards->present($manual);
        $toSupport = $manual !== [] && $this->cards->toSupport();

        return array_map(function (PaymentMethod $method) use ($cards, $toSupport): array {
            $driver = $this->gateways->find($method->driver);
            $descriptor = $driver?->describe();
            $config = $driver === null ? [] : $this->settings->read($driver, $method->config);

            return [
                'id' => $method->id,
                'driver' => $method->driver,
                'driver_label' => $descriptor->label ?? $method->driver,
                'kind' => $this->gateways->kind($method->driver)?->value,
                'builtin' => $this->gateways->builtin($method->driver),
                // Whether the shop sets its gateway's webhook address itself (GatewayWebhooks): the screens offer it then.
                'registers_webhook' => $this->gateways->registersWebhook($method->driver),
                'label' => $method->label,
                'summary' => $this->gateways->summary($method),
                // An object even when empty (the wallet's): JSON would make an empty PHP array a list.
                'config' => (object) ($descriptor?->form->present(static fn(Field $field): mixed => $config[$field->key] ?? null) ?? []),
                'min_amount' => $method->min_amount,
                'max_amount' => $method->max_amount,
                'min_account_days' => $method->min_account_days,
                'enabled' => $method->enabled,
                'sort' => $method->sort,
                'counts' => [
                    'payments' => (int) $method->getAttribute('payments_count'),
                    'allowed' => (int) $method->getAttribute('allowed_count'),
                    'blocked' => (int) $method->getAttribute('blocked_count'),
                ],
                'created_at' => $method->created_at?->toIso8601String(),
                'updated_at' => $method->updated_at?->toIso8601String(),
            ] + ($this->gateways->isManual($method) ? ['cards' => $cards[$method->id] ?? [], 'to_support' => $toSupport] : []);
        }, $methods);
    }

    /**
     * The method's form as it would leave it — its row's attributes, and a card method's cards (null for another
     * driver's) —, every refusal at once.
     *
     * @param array<string, mixed> $input
     * @return array{array<string, mixed>, list<array{id: int|null, number: string, holder: string, bank: string|null, enabled: bool, daily_cap: string|null, group_ids: list<int>|null}>|null}
     * @throws ValidationException
     */
    private function form(GatewayDriver $driver, array $input, ?PaymentMethod $existing): array
    {
        $errors = [];
        $attributes = [];
        $cards = null;
        try {
            $attributes = $this->attributes($driver, $input, $existing);
        } catch (ValidationException $e) {
            $errors = $e->errors();
        }
        if (($driver->describe()->traits[GatewayDriver::KIND] ?? null) === GatewayKind::Manual->value) {
            try {
                $cards = $this->cards->read($input, $existing);
            } catch (ValidationException $e) {
                $errors += $e->errors();
            }
        }
        ValidationException::ifAny($errors);

        return [$attributes, $cards];
    }

    /**
     * The label, the bounds, the settings as the driver's form checks them (a blank secret keeps the stored one), its
     * secrets encrypted to be kept (MethodSettings), and the switch when sent; every refusal at once. A label or a bound
     * left out keeps the stored one.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws ValidationException
     */
    private function attributes(GatewayDriver $driver, array $input, ?PaymentMethod $existing): array
    {
        $label = array_key_exists('label', $input) ? Input::text($input, 'label') : ($existing->label ?? '');

        $errors = [];
        if (Text::blank($label)) {
            $errors['label'][] = 'نامی بنویسید که مشتری هنگام پرداخت می‌بیند؛ مثلا «کارت به کارت (ملت)».';
        } elseif (mb_strlen($label) > self::LABEL_MAX) {
            $errors['label'][] = Validation::tooLong('نام', self::LABEL_MAX);
        }
        $switch = array_key_exists('enabled', $input) ? $input['enabled'] : null;
        if ($switch !== null && !Input::isBoolean($switch)) {
            $errors['enabled'][] = Validation::NOT_A_SWITCH;
        }
        $min = self::bound($input, 'min_amount', 'کمترین مبلغ', $existing?->min_amount, $errors);
        $max = self::bound($input, 'max_amount', 'بیشترین مبلغ', $existing?->max_amount, $errors);
        if ($min !== null && $max !== null && Money::compare($min, $max) > 0) {
            $errors['max_amount'][] = 'بیشترین مبلغ نباید از کمترین مبلغ کمتر باشد.';
        }
        $builtin = $this->gateways->builtin($driver->key());
        $days = self::accountDays($input, $existing?->min_account_days, $builtin, $errors);

        $kept = $this->settings->read($driver, $existing->config ?? []);
        try {
            $config = $driver->describe()->form->check($input, static fn(Field $field): mixed => $kept[$field->key] ?? null) + $kept;
        } catch (ValidationException $e) {
            throw new ValidationException($errors + $e->errors());
        }
        ValidationException::ifAny($errors);

        return ['label' => $label, 'config' => $this->settings->write($driver, $config), 'min_amount' => $min, 'max_amount' => $max]
            + ($builtin ? [] : ['min_account_days' => $days])
            + ($switch === null ? [] : ['enabled' => Input::truthy($switch)]);
    }

    /**
     * The account age the form sends («حداقل عمر حساب (روز)»): whole days, 0 to ACCOUNT_DAYS_MAX — blank, 0 or null for
     * no age rule (kept as null) —; left out, `$kept`. A built-in method (the wallet) asks no age: anything but none is
     * refused.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function accountDays(array $input, ?int $kept, bool $builtin, array &$errors): ?int
    {
        if (!array_key_exists('min_account_days', $input)) {
            return $kept;
        }
        $value = $input['min_account_days'];
        $days = $value === null || (is_string($value) && trim($value) === '') ? 0 : Input::wholeOf($value);
        if ($days === null || $days > self::ACCOUNT_DAYS_MAX) {
            $errors['min_account_days'][] = sprintf('حداقل عمر حساب باید عددی از ۰ تا %s روز باشد؛ خالی یا ۰ یعنی بدون شرط.', Persian::number(self::ACCOUNT_DAYS_MAX));

            return $kept;
        }
        if ($builtin && $days > 0) {
            $errors['min_account_days'][] = 'کیف پول شرط عمر حساب ندارد؛ این شرط فقط برای روش‌های دیگر است.';

            return null;
        }

        return $days === 0 ? null : $days;
    }

    /**
     * A bound the form sends: whole Toman from 1 up, blank or null for none (Input::optionalAmountOf()); left out, `$kept`.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function bound(array $input, string $field, string $label, ?string $kept, array &$errors): ?string
    {
        if (!array_key_exists($field, $input)) {
            return $kept;
        }
        $amount = Input::optionalAmountOf($input[$field], 1, Money::AMOUNT_MAX);
        if ($amount === false) {
            $errors[$field][] = Validation::notWholeToman($label, 'بدون محدودیت');

            return null;
        }

        return $amount;
    }
}
