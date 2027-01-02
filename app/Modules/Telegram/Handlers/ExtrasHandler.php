<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Services\SellingCurrencies;
use App\Modules\Discounts\Exceptions\DiscountCodeRefusedException;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Subscriptions\DTO\ExtraOffer;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\ExtrasSettings;
use App\Modules\Subscriptions\Services\ServiceTerms;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Update\CallbackData;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Traffic;

/**
 * «حجم، زمان و کاربر اضافه»: extra traffic (GB), time (days) or devices a customer buys for one of their services,
 * through the shared checkout. What a service may take and at what price is CustomerExtras' (devices prorated to what
 * it has left):
 *   extra:{service}:{kind}              → the kind's screen: a button per amount offered with its price; while the
 *                                         shop prices any amount, one typed is awaited too (state `extra.{kind}`)
 *   extra:{service}:{kind}:{q}          → the checkout of `q` of the kind, with the service as it would leave it
 *   extra:{service}:{kind}:{q}:{method} → pay at what it costs now: ordered, or the open order of the same found
 * A service that cannot take the kind now gets a popup saying why (an agent's shop whose selling is suspended, its
 * words in place of the screen); an amount no longer sold shows the kind's screen.
 */
final class ExtrasHandler implements Handler, RedrawableCheckout
{
    public const PREFIX = 'extra:';
    public const STATE = 'extra';

    /** The scratch key of the service while an amount typed is awaited. */
    private const SERVICE = 'service';

    /** Each kind's button under a service, in the row's order: «حجم اضافه» on the right. */
    private const BUTTONS = [
        ExtraKind::Devices->value => BotText::ServiceExtraDevices,
        ExtraKind::Time->value => BotText::ServiceExtraTime,
        ExtraKind::Traffic->value => BotText::ServiceExtraTraffic,
    ];

    public function __construct(
        private readonly CustomerExtras $extras,
        private readonly OrderService $orders,
        private readonly Pricing $pricing,
        private readonly CheckoutScreen $screen,
        private readonly CustomerServices $services,
        private readonly TypedAmounts $amounts,
        private readonly ServiceCard $card,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
        private readonly PriceDisplay $prices,
        private readonly ExtrasSettings $settings,
        private readonly SellingCurrencies $currencies,
    ) {}

    /** The kind's screen for the service. */
    public static function screenCallback(int $subscriptionId, ExtraKind $kind): string
    {
        return CallbackData::build(self::PREFIX, $subscriptionId, $kind->value);
    }

    /** The checkout of `$quantity` GB, days or devices of the kind for the service. */
    public static function checkoutCallback(int $subscriptionId, ExtraKind $kind, int $quantity): string
    {
        return CallbackData::build(self::PREFIX, $subscriptionId, $kind->value, $quantity);
    }

    /**
     * The row «حجم اضافه» | «زمان اضافه» | «کاربر اضافه» for the service, each while the shop sells it for that service
     * now (asked once for all); «حجم اضافه» on the right. Under the service's screen and under its renewal's checkout.
     *
     * @return list<array<string, mixed>>
     */
    public function buttons(Subscription $subscription): array
    {
        $offers = $this->extras->offersFor([$subscription])[$subscription->id];
        $buttons = [];
        foreach (self::BUTTONS as $kind => $text) {
            if ($offers[$kind] !== null) {
                $buttons[] = InlineKeyboard::callback($this->texts->get($text), self::screenCallback($subscription->id, ExtraKind::from($kind)));
            }
        }

        return $buttons;
    }

    public function handle(Context $ctx): void
    {
        if (!$ctx->update->isCallback()) {
            $this->typed($ctx);

            return;
        }

        $args = $ctx->update->callbackArgs(self::PREFIX) ?? [];
        $kind = ExtraKind::tryFrom($args[1] ?? '');
        if ($kind === null || count($args) > 4) {
            $ctx->notUnderstood($this->texts->get(BotText::Unknown));

            return;
        }
        $subscription = $this->services->find($ctx, (int) ($args[0] ?? 0));
        if ($subscription === null) {
            return;
        }

        match (count($args)) {
            2 => $this->show($ctx, $subscription, $kind),
            3 => $this->checkout($ctx, $subscription, $kind, (int) $args[2]),
            default => $this->buy($ctx, $subscription, $kind, (int) $args[2], (int) $args[3]),
        };
    }

    /** The checkout `extra:{service}:{kind}:{q}` drawn again, for Checkouts. An extra comes with no gift. */
    public function drawCheckout(Context $ctx, array $args, ?string $code = null, ?int $gift = null): void
    {
        $kind = ExtraKind::tryFrom($args[1] ?? '');
        if ($kind === null || count($args) !== 3) {
            $ctx->notUnderstood($this->texts->get(BotText::Unknown));

            return;
        }
        $subscription = $this->services->find($ctx, (int) $args[0]);
        if ($subscription !== null) {
            $this->checkout($ctx, $subscription, $kind, (int) $args[2], $code);
        }
    }

    /** An extra makes no new service: none, for Checkouts. */
    public function serverOf(array $args): ?int
    {
        return null;
    }

    /**
     * The checkout of `$quantity` of the kind: what it costs now with its discount lines (devices for the days the
     * service has left), and the service's traffic left, devices and end as it would leave them; nothing ordered yet.
     * An amount no longer sold shows the kind's screen instead.
     *
     * @throws DiscountCodeRefusedException when `$typed` does not hold
     */
    public function checkout(Context $ctx, Subscription $subscription, ExtraKind $kind, int $quantity, ?string $typed = null): void
    {
        $offer = $this->offer($ctx, $subscription, $kind);
        if ($offer === null) {
            return;
        }
        $base = $offer->priceOf($quantity);
        if ($base === null) {
            $this->menu($ctx, $subscription, $kind, $offer);

            return;
        }
        $at = self::checkoutCallback($subscription->id, $kind, $quantity);
        [$quote, $dropped] = $this->screen->quote($ctx, $at, $this->price($ctx, $subscription, $kind, $quantity, $base), $typed);
        $price = $quote->amount();

        $terms = match ($kind) {
            ExtraKind::Traffic => ServiceTerms::extra($subscription, 0, Traffic::bytesOfGb($quantity)),
            ExtraKind::Time => ServiceTerms::extra($subscription, $quantity, 0),
            ExtraKind::Devices => ServiceTerms::extra($subscription, 0, 0, $quantity),
        };
        $after = $this->card->values($terms->preview($subscription));
        $amount = $this->prices->messages()->format($price);
        $text = match ($kind) {
            ExtraKind::Traffic => $this->texts->render(BotText::ExtraTrafficCheckout, [
                'client' => $subscription->shownAs(),
                'extra_traffic' => $kind->words($quantity),
                'amount' => $amount,
                'remaining' => $after['remaining'],
                'expires' => $after['expires'],
            ]),
            ExtraKind::Time => $this->texts->render(BotText::ExtraTimeCheckout, [
                'client' => $subscription->shownAs(),
                'extra_time' => $kind->words($quantity),
                'amount' => $amount,
                'expires' => $after['expires'],
                'remaining' => $after['remaining'],
            ]),
            ExtraKind::Devices => $this->texts->render(BotText::ExtraDevicesCheckout, [
                'client' => $subscription->shownAs(),
                'extra_devices' => $kind->words($quantity),
                'amount' => $amount,
                'days_left' => self::daysLeft($offer),
                'devices' => Messages::devices($terms->ipLimit),
                'expires' => $after['expires'],
            ]),
        };

        $pay = static fn(PaymentMethod $method): string => CallbackData::build(self::PREFIX, $subscription->id, $kind->value, $quantity, $method->id);
        $this->screen->show($ctx, $this->screen->priced($text, $quote, $dropped), $kind->orderType(), $price, $pay, self::screenCallback($subscription->id, $kind), free: !Money::isPositive($price), quote: $quote, checkout: $at);
    }

    /** The kind's screen, while the service may take the kind now. */
    private function show(Context $ctx, Subscription $subscription, ExtraKind $kind): void
    {
        $offer = $this->offer($ctx, $subscription, $kind);
        if ($offer !== null) {
            $this->menu($ctx, $subscription, $kind, $offer);
        }
    }

    /**
     * The kind's screen: the service's traffic left and end, a button per amount offered at the customer's price (less
     * their automatic discount, as its checkout charges it: Pricing::extraOffer()) — and the unit price of an amount
     * typed so too —, two a row, and «بازگشت» to the service. While any amount may be typed, the chat awaits one (state
     * `extra.{kind}`); otherwise it awaits nothing.
     */
    private function menu(Context $ctx, Subscription $subscription, ExtraKind $kind, ExtraOffer $offer): void
    {
        $automatic = $this->pricing->automatic($ctx->user);
        $charged = static fn(string $price): string => Pricing::extraOffer($automatic, $subscription, $kind, $price)->amount();
        $values = $this->card->values($subscription);
        $typed = $this->typedHint($kind, $offer, $charged);
        $text = match ($kind) {
            ExtraKind::Traffic => $this->texts->render(BotText::ExtraTrafficMenu, [
                'client' => $values['client'],
                'remaining' => $values['remaining'],
                'expires' => $values['expires'],
                'typed' => $typed,
            ]),
            ExtraKind::Time => $this->texts->render(BotText::ExtraTimeMenu, [
                'client' => $values['client'],
                'expires' => $values['expires'],
                'remaining' => $values['remaining'],
                'restart' => $subscription->isExpiredByTime() ? $this->texts->part(BotText::ExtraTimeRestart) : '',
                'typed' => $typed,
            ]),
            ExtraKind::Devices => $this->texts->render(BotText::ExtraDevicesMenu, [
                'client' => $values['client'],
                'devices' => Messages::devices($subscription->ip_limit),
                'expires' => $values['expires'],
                'days_left' => self::daysLeft($offer),
                'typed' => $typed,
            ]),
        };

        $style = $this->prices->buttons();
        $options = array_map(fn(array $choice): array => InlineKeyboard::callback($this->texts->render(BotText::ExtraOption, [
            'extra' => $kind->words($choice['quantity']),
            'amount' => $style->format($charged($choice['price'])),
        ]), self::checkoutCallback($subscription->id, $kind, $choice['quantity'])), $offer->choices());
        $keyboard = InlineKeyboard::make()->grid($options, 2)->row($this->buttons->back(SubscriptionHandler::serviceCallback($subscription->id)));

        if ($offer->typed()) {
            $ctx->session->enter(self::STATE . '.' . $kind->value, [self::SERVICE => $subscription->id]);
        } else {
            $ctx->session->clear();
        }
        $ctx->edit($text, ['reply_markup' => $keyboard->build()]);
    }

    /**
     * State `extra.{kind}`: the amount typed («۲۰ گیگ» is fine) — its checkout, as a new message. One not sold is refused
     * and another awaited; once no amount may be typed any more (the prices changed), the kind's screen comes again.
     */
    private function typed(Context $ctx): void
    {
        $kind = ExtraKind::tryFrom(substr((string) $ctx->session->state(), strlen(self::STATE) + 1));
        if ($kind === null) {
            $ctx->session->clear();
            $ctx->reply($this->texts->get(BotText::Unknown));

            return;
        }
        $subscription = $this->services->find($ctx, (int) $ctx->session->get(self::SERVICE, 0));
        if ($subscription === null) {
            return;
        }
        $offer = $this->offer($ctx, $subscription, $kind);
        if ($offer === null) {
            return;
        }
        if (!$offer->typed()) {
            $this->menu($ctx, $subscription, $kind, $offer);

            return;
        }

        $quantity = $this->amounts->read(
            $ctx,
            $kind->typedUnit(),
            static fn(int $quantity): bool => $offer->priceOf($quantity) !== null,
            $this->texts->render(BotText::ExtraInvalid, ['least' => Persian::number($offer->min), 'most' => Persian::number($offer->max)]),
            self::screenCallback($subscription->id, $kind),
        );
        if ($quantity !== null) {
            $this->checkout($ctx, $subscription, $kind, $quantity);
        }
    }

    /**
     * A way to pay picked: the extra ordered (or the open order of the same found) and paid at what it costs now
     * (CustomerExtras::quote()). A service that cannot take it now gets a popup saying why; an amount no longer sold
     * shows the kind's screen; a way to pay switched off since shows the checkout again; a service given away or gone
     * meanwhile is said so (CustomerServices::movedOn()), nothing ordered.
     */
    private function buy(Context $ctx, Subscription $subscription, ExtraKind $kind, int $quantity, int $methodId): void
    {
        try {
            $base = $this->extras->quote($subscription, $kind, $quantity);
        } catch (ValidationException $e) {
            array_key_exists('status', $e->errors()) ? $this->unavailable($ctx, $subscription, $kind) : $this->show($ctx, $subscription, $kind);

            return;
        }

        try {
            $this->screen->pay(
                $ctx,
                $methodId,
                $kind->orderType(),
                self::checkoutCallback($subscription->id, $kind, $quantity),
                $this->price($ctx, $subscription, $kind, $quantity, $base),
                fn(?OrderKey $key, Quote $quote): Order => $this->orders->openExtra($ctx->user, $subscription, $kind, $quantity, $base, $key, $quote),
                fn() => $this->checkout($ctx, $subscription, $kind, $quantity),
            );
        } catch (ValidationException $e) {
            $this->services->movedOn($ctx, $e);
        }
    }

    /**
     * The extra's price for the customer, from the shop's `$base` for `$quantity`, with a given code — and its price as
     * written in another currency for that quantity (Pricing::extra()): what its checkout shows a way asked in that
     * currency asks, and what its order keeps.
     *
     * @return \Closure(?string): Quote
     */
    private function price(Context $ctx, Subscription $subscription, ExtraKind $kind, int $quantity, string $base): \Closure
    {
        return fn(?string $code): Quote => $this->pricing->extra($ctx->user, $subscription, $kind, $base, $code, quantity: $quantity);
    }

    /** What the customer may buy of the kind for the service now; null after saying they may not (unavailable()). */
    private function offer(Context $ctx, Subscription $subscription, ExtraKind $kind): ?ExtraOffer
    {
        $offer = $this->extras->offer($subscription, $kind);
        if ($offer === null) {
            $this->unavailable($ctx, $subscription, $kind);
        }

        return $offer;
    }

    /**
     * The service cannot take the kind now: a popup on the button pressed, nothing else changes — or, for an amount
     * typed (no button to answer), a message with the way back to the service, the amount no longer awaited. Its words
     * are ExtraUnavailable's — or, where it is the server or the kind's price that stops it for now, what those are
     * (paused()); for a service the wallet pays as it is used («پرداخت به ازای مصرف»), which takes none, MeteredGates'
     * (UsageExtrasRefused). An agent's shop whose selling is suspended sells no extra: it says so in place of the screen
     * (CheckoutScreen::paused()).
     */
    private function unavailable(Context $ctx, Subscription $subscription, ExtraKind $kind): void
    {
        $back = SubscriptionHandler::serviceCallback($subscription->id);
        if (!$subscription->shop()->sells()) {
            $this->screen->paused($ctx, $back);

            return;
        }
        $words = $subscription->isMetered() ? $this->texts->get(BotText::UsageExtrasRefused) : $this->paused($subscription, $kind) ?? $this->texts->get(BotText::ExtraUnavailable);
        $ctx->alert($words, ['reply_markup' => $this->buttons->backOnly($back)]);
    }

    /**
     * Why `$kind` is not sold for the service for now, in the customer's words, as CustomerExtras::quote() refuses it: its
     * server's services are frozen, or its renewals — and time with them — closed; the extras list it is sold from (its
     * plan's own, else the shop's: ExtrasSettings::listFor()) is priced in a currency whose rate is not usable now
     * (SellingCurrencies::refusal()); or a price of the kind comes past the most one may be at the rate now
     * (CustomerExtras::TOO_MUCH). Null for any other reason, which ExtraUnavailable says: the shop sells no extras, or the
     * service itself cannot take that kind now (CustomerExtras::refusal()).
     */
    private function paused(Subscription $subscription, ExtraKind $kind): ?string
    {
        if (!$this->settings->enabled()) {
            return null;
        }
        $refusal = $this->extras->refusal($subscription, $kind);
        if ($refusal !== null) {
            return in_array($refusal, [CustomerExtras::FROZEN, CustomerExtras::TIME_CLOSED], true) ? $refusal : null;
        }
        $list = $this->settings->listFor($subscription->plan);
        $paused = $this->currencies->refusal($list->currency);
        if ($paused !== null) {
            return $paused->getMessage();
        }

        return $list->of($kind)->within(Package::PRICE_MAX) ? null : CustomerExtras::TOO_MUCH;
    }

    /**
     * The hint at an amount typed — its range and the unit price as charged (prorated, then `$charged`: less the
     * customer's automatic discount, as the buttons beside it) —; '' while no amount may be typed.
     *
     * @param \Closure(string): string $charged
     */
    private function typedHint(ExtraKind $kind, ExtraOffer $offer, \Closure $charged): Html|string
    {
        $unitPrice = $offer->unitPrice();
        if (!$offer->typed() || $unitPrice === null) {
            return '';
        }

        return $this->texts->part(match ($kind) {
            ExtraKind::Traffic => BotText::ExtraTrafficTyped,
            ExtraKind::Time => BotText::ExtraTimeTyped,
            ExtraKind::Devices => BotText::ExtraDevicesTyped,
        }, [
            'least' => Persian::number($offer->min),
            'most' => Persian::number($offer->max),
            'unit_price' => $this->prices->messages()->format($charged($unitPrice)),
        ]);
    }

    /** The days devices are charged for, in words: «۱۸ روز». */
    private static function daysLeft(ExtraOffer $offer): string
    {
        return ExtraKind::Time->words($offer->days ?? ExtraOffer::PERIOD_DAYS);
    }
}
