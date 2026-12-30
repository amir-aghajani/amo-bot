<?php

declare(strict_types=1);

namespace App\Modules\Store\Presenters;

use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderFailure;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderDirectory;
use App\Modules\Payments\DTO\CoinTransfer;
use App\Modules\Payments\DTO\PayLink;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Enums\MoneyPlace;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\CoinTransfers;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PayDeadline;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Subscriptions\Exceptions\RenewalAheadUnseenException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Support\Money;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\QrSvg;
use Illuminate\Support\Carbon;

/**
 * An order as its customer's website shows it, with its payments. Support's own words on an order (`notes`,
 * `diagnosis`) are never shown — why a paid one failed is said in a word (`failure`, Orders\Enums\OrderFailure) —; a
 * payment's verdict note (a rejection's reason) is the customer's to read, as in the bot; an online payment's page is
 * shown while it takes money — unless the payment is held for support. Relations come loaded (Store\Services\
 * CustomerOrders).
 *
 * Money stays Toman everywhere; where a price was written exactly in other currencies, an order and a quote say what it
 * came to in them (`priced`), and a payment asked of its gateway in another currency (NOWPayments' dollars) says what it
 * was asked in it (`currency`, `currency_amount`: the payment's own columns, never worked out again).
 *
 * @phpstan-type CoinToSend array{currency: string, network: string, address: string, amount: string, memo: string|null, uri: string|null, qr: string}
 * @phpstan-type OpenPage array{payment_id: int, url: string, expires_at: string|null, amount: string, amount_rial: string, fee: string|null, card: array{number: string, holder: string|null, bank: string|null}|null, coin: CoinToSend|null, currency: string|null, currency_amount: string|null}
 * @phpstan-type WayToPay array{id: int, label: string, kind: string|null, min_amount: string|null, max_amount: string|null, currency: string, currency_amount: string|null}
 */
final class OrderPresenter
{
    /** A payment that reached its order after the order had closed, in its customer's words (note()). */
    public const LATE_TO_WALLET = 'سفارش پیش از رسیدن این پرداخت بسته شده بود؛ مبلغ به کیف پول شما واریز شد.';

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly CoinTransfers $coins,
        private readonly PayDeadline $deadline,
        private readonly PaymentMethods $methods,
        private readonly OnlinePayments $online,
    ) {}

    /**
     * A price before anything is ordered, as the website is answered it (StoreQuote): the base, each discount line and
     * what is left (Quote::present()), and what it comes to in the currencies its price was written exactly in
     * (Quote::priced(): a method in one of them asks exactly that) — a JSON object, `{}` for none.
     *
     * @return array{base: string, discounts: list<array{source: string, label: string, amount: string, percent: int|null}>, amount: string, priced: \stdClass}
     */
    public static function quote(Quote $quote): array
    {
        return $quote->present() + ['priced' => (object) $quote->priced()];
    }

    /**
     * The order: its plan, server and service each as `{id, name}` (a service by its panel name, as everywhere in the
     * API), what it brings in traffic, days or devices, the gifts it was promised and what became of each (gift()), —
     * unpaid — until when it may still be paid (PayDeadline), and what it came to in the currencies its price was written
     * exactly in (Order::pricedIn(); `{}` for none).
     *
     * @return array<string, mixed>
     */
    public function present(Order $order): array
    {
        return $this->presentAll([$order])[0];
    }

    /**
     * present() for a page of orders: the orders that gave its free services (OrderDirectory::giftOf()), the free services
     * its gifts gave (freeServices()) and which of the codes they gave were used (usedCodes()), read once for them all.
     *
     * @param iterable<Order> $orders
     * @return list<array<string, mixed>>
     */
    public function presentAll(iterable $orders): array
    {
        $giftOf = OrderDirectory::giftOf($orders);
        $services = self::freeServices($orders);
        $used = self::usedCodes($orders);
        $rows = [];
        foreach ($orders as $order) {
            $rows[] = $this->row($order, $giftOf[$order->id] ?? null, $services, $used);
        }

        return $rows;
    }

    /**
     * The free services the gifts of `$orders` gave, once delivered, by their own orders' ids.
     *
     * @param iterable<Order> $orders
     * @return array<int, array{id: int, name: string}>
     */
    private static function freeServices(iterable $orders): array
    {
        $free = [];
        foreach ($orders as $order) {
            foreach ($order->gifts as $gift) {
                $free[] = $gift->gift_order_id;
            }
        }
        $free = array_filter($free);
        $services = [];
        foreach ($free === [] ? [] : Order::query()->with('subscription')->whereKey($free)->get() as $order) {
            if ($order->subscription !== null) {
                $services[$order->id] = self::service($order->subscription);
            }
        }

        return $services;
    }

    /**
     * The discount codes the gifts of `$orders` gave that an order was paid with (DiscountCodes::usedAmong()), by id.
     *
     * @param iterable<Order> $orders
     * @return array<int, int>
     */
    private static function usedCodes(iterable $orders): array
    {
        $codes = [];
        foreach ($orders as $order) {
            foreach ($order->gifts as $gift) {
                $codes[] = $gift->discount_code_id;
            }
        }

        return array_flip(DiscountCodes::usedAmong(array_values(array_filter($codes))));
    }

    /**
     * A gift of the order (OrderDirectory::gift(), in the customer's words), with what its website does with it: the ids
     * to pick it again by, whether the code it gave was used (`$used`, by id), and its free service (`$services`, by its
     * order's id).
     *
     * @param array<int, array{id: int, name: string}> $services
     * @param array<int, int> $used
     * @return array<string, mixed>
     */
    private static function gift(OrderGift $gift, Order $order, array $services, array $used): array
    {
        $picked = $gift->mode === GiftMode::Choice && $gift->gift_offer_id !== null && $gift->gift_item_id !== null;

        return OrderDirectory::gift($gift, $order, CustomerPriceStyle::orCanonical()) + [
            'pick' => $picked ? ['offer_id' => $gift->gift_offer_id, 'gift_id' => $gift->gift_item_id] : null,
            'code_used' => isset($used[(int) $gift->discount_code_id]),
            'subscription' => $services[(int) $gift->gift_order_id] ?? null,
        ];
    }

    /** @return array{id: int, name: string} A service by its panel name, as everywhere in the API. */
    private static function service(Subscription $service): array
    {
        return ['id' => $service->id, 'name' => $service->remote_name];
    }

    /**
     * present(), with the order whose gift it is, when it is one (`$giftOf`), and the free services its own gifts gave
     * among `$services`, by their orders' ids, and the codes used among `$used`.
     *
     * @param array<int, array{id: int, name: string}> $services
     * @param array<int, int> $used
     * @return array<string, mixed>
     */
    private function row(Order $order, ?int $giftOf, array $services, array $used): array
    {
        $plan = $order->plan;
        $service = $order->subscription;
        // A renewal, and extras, name no server of their own: they are where their service is.
        $server = $order->server ?? $service?->server;

        return [
            'id' => $order->id,
            'type' => $order->type->value,
            'status' => $order->status->value,
            // Why a paid order failed, in a word the website words for its customer (support's own notes stay here).
            'failure' => OrderFailure::of($order)?->value,
            'amount' => $order->amount,
            // The price a purchase or a renewal was made at: the plan's own, its first-purchase price or its agent price.
            'pricing' => $order->pricing->value,
        ] + OrderDirectory::discounts($order) + [
            'created_at' => $order->created_at?->toIso8601String(),
            'fulfilled_at' => $order->fulfilled_at?->toIso8601String(),
            'plan' => $plan === null ? null : ['id' => $plan->id, 'name' => $plan->name],
            // What a purchase or a renewal buys, in words: its plan's name, or a built service's GB and days.
            'package_name' => $order->packageName(),
            'server' => $server === null ? null : ['id' => $server->id, 'name' => $server->name],
            'subscription' => $service === null ? null : self::service($service),
            'traffic_bytes' => $order->traffic_bytes,
            'days' => $order->days,
            'devices' => $order->devices,
            // One already past is none: the expiry drops the order at its next run.
            'pay_until' => $this->payUntil($order),
            'payments' => array_values($order->payments->map($this->payment(...))->all()),
            'priced' => (object) $order->pricedIn(),
            // «هدیه همراه خرید»: a free service among them has an order of its own (`order_id`), which names this one.
            'gifts' => array_values($order->gifts->map(static fn(OrderGift $gift): array => self::gift($gift, $order, $services, $used))->all()),
            'gift_of' => $giftOf,
        ];
    }

    /**
     * One attempt to pay an order: its way to pay, how it stands, whether a receipt was sent, its verdict's note, an
     * online payment's page while it waits on it (openLink()), its gateway's tracking code (`reference`), and whether
     * it is held for support, support's word on it not given yet (Payments\Services\OnlinePayments::awaitsDecision()),
     * whether its gateway has money on it that is not settled yet, unheld (OnlinePayments::awaitsMoney(): not to be paid
     * again) — for one made straight on a blockchain, whether that is less than it asked (cameShort()) — and whether its
     * payer may give the hash of the transfer they made (Payments\Services\CoinTransfers::takesHash()), or closed with its gateway never asked (OnlinePayments::closedUnasked()); whether its money went to the wallet
     * instead (Payment::wentToWallet()) — a renewal not delivered among them (Payment::notRenewed()); and, asked of its
     * gateway in another currency than Toman, what it was asked in it (asked()).
     *
     * @return array{id: int, method: WayToPay, status: string, amount: string, created_at: string|null, paid_at: string|null, receipt: array{sent_at: string}|null, note: string|null, reference: string|null, held: bool, money_in: bool, money_short: bool, takes_transaction: bool, unasked: bool, to_wallet: bool, not_renewed: bool, link: OpenPage|null, currency: string|null, currency_amount: string|null}
     */
    public function payment(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'method' => $this->method($payment->method),
            'status' => $payment->status->value,
            'amount' => $payment->amount,
            'created_at' => $payment->created_at?->toIso8601String(),
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'receipt' => $payment->receipt_at === null ? null : ['sent_at' => $payment->receipt_at->toIso8601String()],
            'note' => $this->note($payment),
            // The gateway's own — a removed gateway's too (GatewayRegistry::isOnline()): the shop's references of other payments
            // (a wallet line's) are no tracking code to quote.
            'reference' => $this->gateways->isOnline($payment) ? $payment->reference : null,
            'held' => OnlinePayments::awaitsDecision($payment),
            'money_in' => OnlinePayments::awaitsMoney($payment),
            // Final and less than the sum, so nothing to wait for: only the whole sum sent at once completes it, or support.
            'money_short' => OnlinePayments::awaitsMoney($payment) && OnlinePayments::cameShort($payment),
            'takes_transaction' => $this->coins->takesHash($payment),
            // Closed with its gateway never asked (OnlineVerdict::$unasked): no word that nothing was paid — as the bot says it.
            'unasked' => OnlinePayments::closedUnasked($payment),
            'to_wallet' => $payment->wentToWallet(),
            'not_renewed' => $payment->notRenewed(),
            'link' => $this->openLink($payment),
        ] + self::asked($payment);
    }

    /**
     * What the payment's gateway was asked in another currency than Toman, as the payment keeps it (its order's exact
     * price in it, or its Toman converted when it was made: Payments\Services\PaymentMethods::asks() — never worked out
     * again): `currency` and `currency_amount`, both null for Toman. `amount` stays the order's Toman.
     *
     * @return array{currency: string|null, currency_amount: string|null}
     */
    private static function asked(Payment $payment): array
    {
        $currency = $payment->currency;
        $amount = $payment->currency_amount;

        return $currency === null || $currency->isBase() || $amount === null ? ['currency' => null, 'currency_amount' => null] : ['currency' => $currency->value, 'currency_amount' => $amount];
    }

    /**
     * The payment's note as its customer reads it, a closed page's in the words of where it was paid (PaymentService::
     * noteWords()). A hold's note is support's: the customer reads that it is with support, not to be paid again — or that
     * its gateway hands the money back —, and nothing of it once support decided it and left no word of their own. A
     * renewal not delivered carries the core's reason, written for support (RenewalAheadUnseenException::REASON): the
     * customer reads why in their own words, and where its money is (CheckoutRefusedException::notRenewedWords()); so does
     * a payment that reached the order after it closed (PaymentService::NOTE_TO_WALLET, worded for support too), and one
     * whose order the shop's own rule refused at its delivery (CheckoutRefusedException::notDeliveredWords()). Support's
     * own word (a cancellation's note) replaces any of them once they settle it.
     */
    public function note(Payment $payment): ?string
    {
        return match (true) {
            in_array($payment->note, PaymentService::HELD_NOTES, true) => OnlinePayments::isHeld($payment) && !OnlinePayments::awaitsDecision($payment) ? null : PaymentHeldException::words($payment),
            $payment->note === RenewalAheadUnseenException::REASON => CheckoutRefusedException::notRenewedWords($payment),
            $payment->note === PaymentService::NOTE_TO_WALLET => self::LATE_TO_WALLET,
            default => CheckoutRefusedException::notDeliveredWords($payment->note, $payment) ?? PaymentService::noteWords($payment->note, MoneyPlace::of($payment->method->driver, $this->gateways)),
        };
    }

    /**
     * An online gateway's page to pay on (Payments\DTO\PayLink): the payment it is for, its address, until when it takes
     * money (the gateway's end, or the time the shop keeps its page when the gateway gives none), the exact sum it asks
     * — a gateway may add a few Toman to the payment's, and its fee when the customer pays it —, the same in Rial as a
     * banking app takes it (Money::rials(): the digits to copy for the card), and the card that sum goes to, when the
     * gateway gave one to show (its holder and bank when it named them); of that sum the gateway's fee; and — a gateway
     * asked in another currency (NOWPayments' dollars) — what its page asks in it, as the payment keeps it (asked()). A
     * payment made straight on a blockchain has no gateway's page: what to send, and where (coin()), its address being the
     * shop's own page of the same.
     *
     * @return OpenPage
     */
    public function link(Payment $payment, PayLink $link): array
    {
        $card = $link->card->card ?? '';

        return [
            'payment_id' => $payment->id,
            'url' => $link->url,
            'expires_at' => $link->expiresAt === null ? null : Carbon::instance($link->expiresAt)->utc()->toIso8601String(),
            'amount' => $link->amount,
            'amount_rial' => Money::rials($link->amount),
            'fee' => $link->fee,
            'card' => $card === '' ? null : ['number' => $card, 'holder' => self::words($link->card?->holder), 'bank' => self::words($link->card?->bank)],
            'coin' => $link->coin === null ? null : self::coin($link->coin),
        ] + self::asked($payment);
    }

    /**
     * What a payment made straight on a blockchain asks (CoinTransfers::present()), with the link that opens a wallet with
     * it (null for none) and the QR code of the address alone, as a `data:` picture.
     *
     * @return CoinToSend
     */
    private static function coin(CoinTransfer $coin): array
    {
        return CoinTransfers::present($coin) + ['uri' => $coin->uri, 'qr' => QrSvg::dataUri($coin->address)];
    }

    /**
     * The page of an online payment still waiting on it — its page open on its gateway, still taking money
     * (Payment::hasOpenPage()) —, as its gateway reads it off the payment (initiate() calls nothing); null for any other,
     * for one held for support (its order is paid no more meanwhile), for one its checkout would not show again —
     * opened in the other mode, test or live, or under another credential than its method has now (Payments\
     * GatewayRegistry::offersAgain()) —, and for one with money in — a transfer found on a blockchain, whose address and
     * amount are never offered to be sent to twice, among them — or, its page opening once, while its order waits for
     * another of its payments, held for support or with money in (OnlinePayments::awaitedBeside()): there is nothing more
     * to pay. With money in, a page stays only where it takes the rest of a sum paid in part (OnlinePayments::
     * takesRest()), or where a transfer of less has the whole sum still to be sent (sendsWhole()).
     *
     * @return OpenPage|null
     */
    private function openLink(Payment $payment): ?array
    {
        if (!$payment->hasOpenPage() || OnlinePayments::isHeld($payment) || $this->gateways->kind($payment->method->driver) !== GatewayKind::Online
            || (OnlinePayments::hasMoneyIn($payment) && !$this->online->takesRest($payment) && !OnlinePayments::sendsWhole($payment))
            || !$this->gateways->offersAgain($payment) || $this->online->awaitedBeside($payment) !== null) {
            return null;
        }
        $link = $this->gateways->forPayment($payment)->initiate($payment)->link;

        return $link === null ? null : $this->link($payment, $link);
    }

    /** Until when the unpaid order may still be paid (PayDeadline::of()), while that is still ahead; null otherwise. */
    private function payUntil(Order $order): ?string
    {
        $until = $this->deadline->of($order);

        return $until !== null && $until->isFuture() ? $until->utc()->toIso8601String() : null;
    }

    /** A card's holder or bank as the gateway gave it; null for none. */
    private static function words(?string $words): ?string
    {
        $words = trim((string) $words);

        return $words === '' ? null : $words;
    }

    /**
     * A way to pay: its label, how its driver settles — instant (the wallet), manual (a card transfer), online (the
     * gateway's own page), null for a driver no longer installed —, the amounts it is offered for (null: no bound), the
     * currency its gateway is asked in (GatewayRegistry::currency(): IRT for Toman) and — given `$amount` to pay, in
     * Toman, and a currency other than Toman — what it would ask for it (PaymentMethods::wouldAsk(): the Toman converted,
     * rounded up to the currency's scale; a quote's `priced` amount in that currency is what an order of it asks
     * instead). Nothing to pay asks nothing; neither does a method whose currency has no usable rate a moment later.
     *
     * @return WayToPay
     */
    public function method(PaymentMethod $method, ?string $amount = null): array
    {
        $currency = $this->gateways->currency($method);

        return [
            'id' => $method->id,
            'label' => $method->label,
            'kind' => $this->gateways->kind($method->driver)?->value,
            'min_amount' => $method->min_amount,
            'max_amount' => $method->max_amount,
            'currency' => $currency->value,
            'currency_amount' => $currency->isBase() || $amount === null || !Money::isPositive($amount) ? null : $this->methods->wouldAsk($method, $amount)?->amount,
        ];
    }
}
