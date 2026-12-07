<?php

declare(strict_types=1);

namespace App\Modules\Store\Presenters;

use App\Modules\Orders\Enums\OrderFailure;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderDirectory;
use App\Modules\Payments\DTO\PayLink;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PayDeadline;
use App\Modules\Payments\Services\PaymentService;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * An order as its customer's website shows it, with its payments. Support's own words on an order (`notes`,
 * `diagnosis`) are never shown — why a paid one failed is said in a word (`failure`, Orders\Enums\OrderFailure) —; a
 * payment's verdict note (a rejection's reason) is the customer's to read, as in the bot; an online payment's page is
 * shown while it takes money — unless the payment is held for support. Relations come loaded (Store\Services\
 * CustomerOrders).
 */
final class OrderPresenter
{
    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly PayDeadline $deadline,
    ) {}

    /**
     * The order: its plan, server and service each as `{id, name}` (a service by its panel name, as everywhere in the
     * API), what it brings in traffic, days or devices, and — unpaid — until when it may still be paid (PayDeadline).
     *
     * @return array<string, mixed>
     */
    public function present(Order $order): array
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
            'subscription' => $service === null ? null : ['id' => $service->id, 'name' => $service->remote_name],
            'traffic_bytes' => $order->traffic_bytes,
            'days' => $order->days,
            'devices' => $order->devices,
            // One already past is none: the expiry drops the order at its next run.
            'pay_until' => $this->payUntil($order),
            'payments' => array_values($order->payments->map($this->payment(...))->all()),
        ];
    }

    /**
     * One attempt to pay an order: its way to pay, how it stands, whether a receipt was sent, its verdict's note, an
     * online payment's page while it waits on it (openLink()), its gateway's tracking code (`reference`), and whether
     * it is held for support, support's word on it not given yet (Payments\Services\OnlinePayments::awaitsDecision()),
     * or closed with its gateway never asked (OnlinePayments::closedUnasked()).
     *
     * @return array{id: int, method: array{id: int, label: string, kind: string|null, min_amount: string|null, max_amount: string|null}, status: string, amount: string, created_at: string|null, paid_at: string|null, receipt: array{sent_at: string}|null, note: string|null, reference: string|null, held: bool, unasked: bool, link: array{payment_id: int, url: string, expires_at: string|null, amount: string, amount_rial: string, fee: string|null, card: array{number: string, holder: string|null, bank: string|null}|null}|null}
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
            // A hold's note is support's: the customer reads that it is with support, not to be paid again — or that its
            // gateway hands the money back. Support's own word (a cancellation's note) replaces it once they settle it.
            'note' => in_array($payment->note, PaymentService::HELD_NOTES, true) ? PaymentHeldException::words($payment) : $payment->note,
            // The gateway's own — a removed gateway's too (GatewayRegistry::isOnline()): the shop's references of other payments
            // (a wallet line's) are no tracking code to quote.
            'reference' => $this->gateways->isOnline($payment) ? $payment->reference : null,
            'held' => OnlinePayments::awaitsDecision($payment),
            // Closed with its gateway never asked (OnlineVerdict::$unasked): no word that nothing was paid — as the bot says it.
            'unasked' => OnlinePayments::closedUnasked($payment),
            'link' => $this->openLink($payment),
        ];
    }

    /**
     * An online gateway's page to pay on (Payments\DTO\PayLink): the payment it is for, its address, until when it takes
     * money (the gateway's end, or the time the shop keeps its page when the gateway gives none), the exact sum it asks
     * — a gateway may add a few Toman to the payment's, and its fee when the customer pays it —, the same in Rial as a
     * banking app takes it (Money::rials(): the digits to copy for the card), and the card that sum goes to, when the
     * gateway gave one to show (its holder and bank when it named them); and of that sum the gateway's fee.
     *
     * @return array{payment_id: int, url: string, expires_at: string|null, amount: string, amount_rial: string, fee: string|null, card: array{number: string, holder: string|null, bank: string|null}|null}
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
        ];
    }

    /**
     * The page of an online payment still waiting on it — its page open on its gateway, still taking money
     * (Payment::hasOpenPage()) —, as its gateway reads it off the payment (initiate() calls nothing); null for any other,
     * for one held for support (its order is paid no more meanwhile), and for one its checkout would not show again —
     * opened in the other mode, test or live, or under another credential than its method has now (Payments\
     * GatewayRegistry::offersAgain()).
     *
     * @return array{payment_id: int, url: string, expires_at: string|null, amount: string, amount_rial: string, fee: string|null, card: array{number: string, holder: string|null, bank: string|null}|null}|null
     */
    private function openLink(Payment $payment): ?array
    {
        if (!$payment->hasOpenPage() || OnlinePayments::isHeld($payment) || $this->gateways->kind($payment->method->driver) !== GatewayKind::Online
            || !$this->gateways->offersAgain($payment)) {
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
     * gateway's own page), null for a driver no longer installed — and the amounts it is offered for (null: no bound).
     *
     * @return array{id: int, label: string, kind: string|null, min_amount: string|null, max_amount: string|null}
     */
    public function method(PaymentMethod $method): array
    {
        return [
            'id' => $method->id,
            'label' => $method->label,
            'kind' => $this->gateways->kind($method->driver)?->value,
            'min_amount' => $method->min_amount,
            'max_amount' => $method->max_amount,
        ];
    }
}
