<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Discounts\Exceptions\DiscountCodeRefusedException;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Discounts\Services\Perks;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Orders\Exceptions\UsageServiceOffException;
use App\Modules\Orders\Exceptions\WalletInDebtException;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Deposits\Services\DepositSettings;
use App\Modules\Payments\Drivers\Stars\StarsGateway;
use App\Modules\Payments\DTO\CardTransfer;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\DTO\CoinTransfer;
use App\Modules\Payments\DTO\PayLink;
use App\Modules\Payments\DTO\Shortfall;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\MoneyPlace;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Exceptions\PaymentConfirmingException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\Exceptions\ReceiptInReviewException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\CoinTransfers;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PayDeadline;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\PaymentSettings;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Exceptions\CurrencyUnavailableException;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftDeal;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Exceptions\GiftsChangedException;
use App\Modules\Rewards\Services\GiftGiving;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Subscriptions\Enums\ClientNameMode;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Services\ClientNameSettings;
use App\Modules\Telegram\BotSettings;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Gates\PhoneAsk;
use App\Modules\Telegram\Gates\PhoneMoment;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\GiftLines;
use App\Modules\Telegram\Notifications\OwedMessage;
use App\Modules\Telegram\Notifications\OwedMessages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\ForeignAmount;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Texts\PlainWording;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Persian;
use Psr\Log\LoggerInterface;

/**
 * The bot's checkout screen, shared by every purchase in the bot (a plan, a renewal, extra traffic, time or devices, a
 * wallet top-up, an agent's traffic). show() draws what is being bought with a button per way to pay; buy() runs the
 * shop's one checkout (Payments\Services\Checkout, the website's too) and renders the outcome — through pay() at a
 * discountable checkout. Nothing is ordered until a way to pay is picked, and an unpaid order expires on its own.
 *
 * What the customer chose under a checkout — a discount code, the service's name, a gift — is kept in the chat's session
 * for that checkout alone (keep()) and judged again as it is paid. Amounts read in the shop's message price style, but a
 * sum to pay exactly, which stays full Toman.
 */
final class CheckoutScreen
{
    /**
     * The chat's state while a checkout is on screen, `checkout.{amount}.{checkout}` naming the amount it showed and the
     * checkout it is — its callback data, what it sells (stateFor()): a wallet payment claims it, so a double tap pays
     * once, and only that checkout at that amount (repriced()). A chat at the old `checkout.{amount}` is a checkout
     * redrawn once.
     */
    private const STATE = 'checkout';

    /** The session fact holding the discount code kept for one checkout: `{at: its callback data, code}`. */
    private const CODE = '_discount_code';

    /** The session fact holding the client name kept for one purchase's checkout: `{at: its callback data, mode, name}`. */
    private const NAME = '_client_name';

    /** The session fact holding the gifts picked at one checkout: `{at: its callback data, picks: "12,45"}` (GiftAsk::text()). */
    private const GIFTS = '_gift_choice';

    /** A pay button's word of the gifts shown: the promise's key (GiftPromise::key()), then so much of what was picked. */
    private const GIFTS_KEY = 8;
    private const GIFTS_PICKED = 4;

    /** Each way to name a service, and its button. */
    private const NAME_BUTTONS = [
        ClientNameMode::Sequential->value => BotText::CheckoutNameSequential,
        ClientNameMode::Random->value => BotText::CheckoutNameRandom,
        ClientNameMode::Custom->value => BotText::CheckoutNameCustom,
    ];

    public function __construct(
        private readonly PaymentMethods $methods,
        private readonly Checkout $checkout,
        private readonly ServiceCard $card,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
        private readonly PaymentSettings $cardSettings,
        private readonly BotSettings $bot,
        private readonly DiscountCodes $codes,
        private readonly ClientNameSettings $names,
        private readonly PhoneAsk $phone,
        private readonly DepositSettings $deposits,
        private readonly Perks $perks,
        private readonly PayDeadline $deadline,
        private readonly PriceDisplay $prices,
        private readonly GiftLines $gifts,
        private readonly GiftGiving $giving,
        private readonly OwedMessages $owed,
        private readonly CoinTransfers $coins,
        private readonly OnlinePayments $online,
        private readonly GatewayRegistry $gateways,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The way to pay `$methodId` while `$customer` may pay a `$type` order with it (PaymentMethods::payable(): its switch,
     * the account age it asks and their own rule on it, what it pays, a usable rate of its gateway's currency); null for
     * one they may not — after a popup saying so when support put them on its block list (CheckoutMethodBlocked), or its
     * gateway's currency has no usable rate now (currencyLost()): the caller draws its checkout again, without it. A
     * `$free` order is taken whatever their block list and account age, as show() lists its ways: the wallet settles it.
     */
    public function method(Context $ctx, int $methodId, OrderType $type, User $customer, bool $free = false): ?PaymentMethod
    {
        $method = $this->methods->payable($methodId, $type, $free ? '0' : null, $customer);
        if ($method === null && !$free) {
            if ($this->methods->blocks($methodId, $customer)) {
                $this->blocked($ctx);
            } else {
                $this->currencyLost($ctx, PaymentMethod::query()->find($methodId));
            }
        }

        return $method;
    }

    /**
     * The client name kept for the purchase's checkout `$checkout` (its callback data), while the shop still offers the
     * way it was drawn or typed by; null for the shop's pattern.
     */
    public function requestedName(Context $ctx, string $checkout): ?string
    {
        $kept = $this->kept($ctx, self::NAME, $checkout);
        $mode = ClientNameMode::tryFrom((string) ($kept['mode'] ?? ''));

        return $mode !== null && is_string($kept['name'] ?? null) && in_array($mode, $this->names->modes(), true) ? $kept['name'] : null;
    }

    /** Keep the name `$mode` gave (drawn or typed) for the checkout `$checkout`, or (null) drop the kept name. */
    public function keepName(Context $ctx, string $checkout, ?ClientNameMode $mode, ?string $name = null): void
    {
        $this->keep($ctx, self::NAME, $checkout, $mode !== null && $name !== null ? ['mode' => $mode->value, 'name' => $name] : null);
    }

    /**
     * Keep the name an unpaid purchase asked for (`$name`, null for the shop's pattern) for its checkout `$checkout` —
     * «پرداخت دوباره» draws it so, and paying finds that very order. The name is kept as one typed while the shop takes
     * typed names, else as one drawn while it draws them; once it names by its pattern alone, by the pattern, as any
     * checkout drawn since.
     */
    public function keepOrderName(Context $ctx, string $checkout, ?string $name): void
    {
        $modes = $this->names->modes();
        $mode = match (true) {
            in_array(ClientNameMode::Custom, $modes, true) => ClientNameMode::Custom,
            in_array(ClientNameMode::Random, $modes, true) => ClientNameMode::Random,
            default => null,
        };
        $this->keepName($ctx, $checkout, $mode, $name);
    }

    /** Keep `$code` for the checkout `$checkout`, or (null) drop the kept code — any other checkout's goes too. */
    public function keepCode(Context $ctx, string $checkout, ?string $code): void
    {
        $this->keep($ctx, self::CODE, $checkout, $code === null ? null : ['code' => $code]);
    }

    /**
     * Keep the discount code an unpaid order was made with (none: drop the kept code) for its checkout `$checkout` —
     * «پرداخت دوباره» draws it so: judged again as any kept code (quote()), it stays while it still holds, so paying finds
     * that very order at its price; one that no longer does is dropped and the checkout says why.
     */
    public function keepOrderCode(Context $ctx, string $checkout, Order $order): void
    {
        $this->keepCode($ctx, $checkout, $order->codeLine()?->code);
    }

    /**
     * Keep the gifts an unpaid order was made with picked (none: drop the kept ones) for its checkout `$checkout`:
     * «پرداخت دوباره» draws it so, while their offers still give them (picked()).
     */
    public function keepOrderGifts(Context $ctx, string $checkout, Order $order): void
    {
        $this->keep($ctx, self::GIFTS, $checkout, $order->gift_picks === null ? null : ['picks' => $order->gift_picks]);
    }

    /**
     * What the checkout `$checkout` brings (`$promise`), as the customer picked at it: of each offer that lets them choose,
     * `$pick` just tapped when it is one of its gifts, else the one kept, else its first. What an offer no longer gives is
     * forgotten.
     */
    public function picked(Context $ctx, string $checkout, GiftPromise $promise, ?int $pick = null): GiftPromise
    {
        $kept = $this->picks($ctx, $checkout);
        $wanted = $pick === null ? $kept->picks : [$pick, ...$kept->picks];
        $picks = [];
        $deals = [];
        foreach ($promise->deals as $deal) {
            $gifts = array_map(static fn(GiftLine $line): ?int => $line->itemId, $deal->lines);
            $chosen = $deal->mode === GiftMode::Choice ? array_values(array_intersect($wanted, $gifts))[0] ?? null : null;
            if ($chosen === null) {
                $deals[] = $deal;
                continue;
            }
            $picks[] = $chosen;
            $deals[] = $deal->picking($chosen);
        }
        $now = (new GiftAsk($picks))->text();
        if ($now !== $kept->text()) {
            $this->keep($ctx, self::GIFTS, $checkout, $now === null ? null : ['picks' => $now]);
        }

        return new GiftPromise($deals);
    }

    /** The gifts picked at the checkout `$checkout` and kept for it. */
    public function picks(Context $ctx, string $checkout): GiftAsk
    {
        $picks = $this->kept($ctx, self::GIFTS, $checkout)['picks'] ?? null;

        return GiftAsk::picksOf(is_string($picks) ? $picks : null);
    }

    /**
     * What the pay buttons of the checkout `$checkout` carry of the gifts it shows (`$promise`, picked()): the promise and
     * what was picked of it; null for none, so a button of a checkout that brings nothing is as it always was.
     */
    public function giftsArg(Context $ctx, string $checkout, GiftPromise $promise): ?string
    {
        return $promise->isEmpty() ? null : $promise->key() . self::pickedKey($this->picks($ctx, $checkout));
    }

    /**
     * The gifts the order of a pay button is to bring: those picked at its checkout, and the promise it showed (`$shown`,
     * giftsArg(); null: none, as for a button drawn before there were gifts), which the order is refused without
     * (OrderGifts::keep()).
     *
     * @throws GiftsChangedException another gift is picked at the checkout now than the button's screen showed, or none is
     */
    public function giftsAsked(Context $ctx, string $checkout, ?string $shown): GiftAsk
    {
        if ($shown === null) {
            return new GiftAsk([], GiftPromise::none()->key());
        }
        $picked = $this->picks($ctx, $checkout);
        if (substr($shown, self::GIFTS_KEY) !== self::pickedKey($picked)) {
            throw new GiftsChangedException();
        }

        return new GiftAsk($picked->picks, substr($shown, 0, self::GIFTS_KEY));
    }

    /**
     * Said in a popup when the checkout about to be drawn again in answer to a pay button shows other gifts
     * (`$promise`, picked()) than the button's screen did (`$tapped`, its giftsArg(), '' for none; null: no pay button).
     */
    public function sayGiftsMoved(Context $ctx, string $checkout, ?string $tapped, GiftPromise $promise): void
    {
        // The gift given when none was picked is on the screen as well as one picked is.
        $shown = $promise->isEmpty() ? [''] : [$this->giftsArg($ctx, $checkout, $promise), $promise->key() . self::pickedKey(self::asShown($promise))];
        if ($tapped !== null && !in_array($tapped, $shown, true)) {
            $ctx->answer($this->texts->get(BotText::CheckoutGiftsChanged), alert: true);
        }
    }

    /** The gift each offer of `$promise` that lets the customer choose gives as it is shown: the one picked, or its first. */
    public static function asShown(GiftPromise $promise): GiftAsk
    {
        return new GiftAsk(array_values(array_filter(array_map(static fn(GiftDeal $deal): ?int => $deal->picked, $promise->deals))));
    }

    private static function pickedKey(GiftAsk $picks): string
    {
        return $picks->text() === null ? '' : substr(sha1($picks->text()), 0, self::GIFTS_PICKED);
    }

    /**
     * What the checkout costs to show it: with the code just typed (`$typed`, kept once it holds), else with the kept
     * code. A kept code that no longer holds is dropped, and the reason comes back for priced() to show.
     *
     * @param \Closure(?string): Quote $price The price with a given code (null: none)
     * @return array{Quote, string|null} The quote, and why a kept code was dropped
     * @throws DiscountCodeRefusedException when `$typed` does not hold
     */
    public function quote(Context $ctx, string $checkout, \Closure $price, ?string $typed = null): array
    {
        if ($typed !== null) {
            $quote = $price($typed);
            $this->keepCode($ctx, $checkout, $quote->code?->code);

            return [$quote, null];
        }
        $code = $this->code($ctx, $checkout);
        if ($code === null) {
            return [$price(null), null];
        }

        try {
            return [$price($code), null];
        } catch (DiscountCodeRefusedException $e) {
            $this->keepCode($ctx, $checkout, null);

            return [$price(null), $e->getMessage()];
        }
    }

    /** The checkout's text with a line per discount and the amount before them under it — and why a kept code was dropped. */
    public function priced(string $text, Quote $quote, ?string $dropped = null): string
    {
        $style = $this->prices->messages();
        $lines = array_map(fn(DiscountLine $line): Html => $this->texts->part(BotText::CheckoutDiscount, [
            'discount' => $line->label,
            'amount' => $style->format($line->amount),
        ]), $quote->lines());
        if ($lines !== []) {
            $lines[] = $this->texts->part(BotText::CheckoutBeforeDiscount, ['regular' => $style->format($quote->base)]);
        }

        return BotTexts::paragraphs(
            $text,
            Html::lines(...$lines),
            $dropped === null ? '' : $this->texts->part(BotText::DiscountCodeDropped, ['reason' => $dropped]),
        );
    }

    /** A plan's checkout with the gifts its order brings under its price (GiftLines::ofOrder()), when it brings any. */
    public function withGifts(string $text, GiftPromise $promise): string
    {
        return BotTexts::paragraphs($text, $this->gifts->ofOrder($promise, $this->prices->messages(), $text));
    }

    /** A plan's checkout (purchase or renewal) with the plan's «یادداشت پیش‌فاکتور» under it, when it has one. */
    public function withNote(string $text, Plan $plan): string
    {
        $note = trim((string) $plan->checkout_note);

        return $note === '' ? $text : BotTexts::paragraphs($text, $this->texts->part(BotText::CheckoutPlanNote, ['plan_note' => $note]));
    }

    /**
     * Draw the checkout `$checkout` (its callback data: what it sells, the one buy() is told) in place of the tapped
     * message: `$text`, a button per way to pay `$type` at `$amount` (`$pay` makes each callback;
     * PaymentMethods::forOrder() — a method whose bounds or cards cannot take the amount is left out, but not one the
     * customer's own open payment of it waits on, and when none is left the customer is told so) — under the text, what
     * each way asked in another currency asks for it (asked(): `$quote`'s exact prices, else the amount converted) —, the
     * row `$instead` (other things to buy) and «بازگشت» to `$back`. Something `$free` gets one «🎁 دریافت رایگان» button instead,
     * through the first way that takes nothing to pay (PaymentMethods::forOrder(): any switched on, or on the customer's
     * allow list, whatever their block list or account age — never a card method with no card on; pay() takes it the
     * same): the checkout settles a free order whichever is picked — labelled `$freeButton` (a service the wallet pays as it
     * is used, whose creation is all that is free, says «✅ ساخت سرویس»: CheckoutUsageFree). With a `$quote`,
     * «🏷 کد تخفیف دارم» — or «❌ حذف کد تخفیف» while a code is applied — is offered while the shop has codes, something
     * is left to pay and the customer may use one (not Perks::withheld()). Of the gifts it brings (`$gifts`), each of an offer
     * that lets the customer choose is a row to tap, the one picked marked. A purchase's checkout says its service's name
     * under the text, with a button per way the shop lets buyers name it (nameRow()). The row `$choices` (a renewal's
     * methods, each redrawing the checkout) comes above `$instead`, and the row `$also` (a renewal's «🔁 تمدید با پلن
     * دیگر») between them, whether or not a way to pay is left. The rows read in order, the first on the right.
     * Showing it leaves whatever flow the chat was in.
     *
     * @param \Closure(PaymentMethod): string $pay
     * @param list<array<string, mixed>> $instead
     * @param list<array<string, mixed>> $choices
     * @param list<array<string, mixed>> $also
     */
    public function show(Context $ctx, string $text, OrderType $type, string $amount, \Closure $pay, string $back, string $checkout, array $instead = [], bool $free = false, ?Quote $quote = null, array $choices = [], array $also = [], BotText $freeButton = BotText::CheckoutFree, ?GiftPromise $gifts = null): void
    {
        $ctx->session->enter(self::stateFor($checkout, $amount));

        $methods = $this->methods->forOrder($type, $free ? '0' : $amount, $ctx->user);
        $keyboard = InlineKeyboard::make();
        if ($free && $methods !== []) {
            $keyboard->row(InlineKeyboard::callback($this->texts->get($freeButton), $pay($methods[0])));
        } else {
            foreach ($methods as $method) {
                $keyboard->row(InlineKeyboard::callback($method->label, $pay($method)));
            }
            // What a way asked in another currency asks for it, under the text: the customer sees the sum before choosing.
            $text = BotTexts::paragraphs($text, $this->asked($methods, $amount, $quote?->priced() ?? []));
        }
        if ($quote !== null && $methods !== [] && ($quote->code !== null || (Money::isPositive($quote->afterAutomatic()) && $this->codes->offered($ctx->user) && !$this->perks->withheld($ctx->user)))) {
            $keyboard->row($quote->code !== null
                ? InlineKeyboard::callback($this->texts->get(BotText::DiscountCodeRemove), DiscountCodeHandler::removeCallback($checkout))
                : InlineKeyboard::callback($this->texts->get(BotText::DiscountCodeButton), DiscountCodeHandler::askCallback($checkout)));
        }
        foreach ($methods === [] || $gifts === null ? [] : $this->giftButtons($gifts, $checkout) as $button) {
            $keyboard->row($button);
        }
        if ($type === OrderType::Purchase && $methods !== []) {
            $named = $this->nameRow($ctx, $checkout);
            if ($named !== null) {
                [$line, $buttons] = $named;
                $text = BotTexts::paragraphs($text, $line);
                $keyboard->row(...array_reverse($buttons));
            }
        }
        $keyboard->row(...$methods === [] ? [] : array_reverse($choices))->row(...array_reverse($also))->row(...$instead)->row($this->buttons->back($back));

        if ($methods === []) {
            // None for this amount, while some take another — of those this customer may use —: that is what they are told.
            $text = BotTexts::paragraphs($text, $this->texts->get($this->methods->forOrder($type, null, $ctx->user) !== [] ? BotText::CheckoutNoMethodForAmount : BotText::CheckoutNoGateway));
        }
        $ctx->edit($text, ['reply_markup' => $keyboard->build()]);
    }

    /**
     * A way to pay picked at a discountable checkout (`$checkout`, its callback data): the way `$methodId` while it still
     * pays `$type` — else the checkout drawn again by `$redraw`, with the ways that are left —, the price as it is paid
     * with the code kept for it (priceToPay(); for `$codeFor` when kept for another, a renewal's whatever its method),
     * and what `$open` orders at it paid (buy(): `$service`, a renewal's) — a way that no longer takes that price (its
     * bounds, a card with room) drawn again too.
     *
     * @param \Closure(?string): Quote $price
     * @param \Closure(?OrderKey, Quote): Order $open
     * @param \Closure(): void $redraw
     */
    public function pay(Context $ctx, int $methodId, OrderType $type, string $checkout, \Closure $price, \Closure $open, \Closure $redraw, ?string $codeFor = null, ?int $service = null): void
    {
        // The way read first, then the price: what is paid is priced as it is now (a purchase of theirs paid elsewhere).
        $method = $this->methods->payable($methodId, $type, null, $ctx->user);
        $quote = null;
        if ($method === null) {
            // Not open to them at a price — a free order still takes it, whatever their rules on it (method()).
            $quote = $this->priceToPay($ctx, $codeFor ?? $checkout, $checkout, $price);
            if ($quote === null) {
                return;
            }
            $method = $this->method($ctx, $methodId, $type, $ctx->user, free: !Money::isPositive($quote->amount()));
            if ($method === null) {
                // Switched off since the checkout was drawn — or the customer put on its block list, told so in a popup.
                $redraw();

                return;
            }
        }
        $quote ??= $this->priceToPay($ctx, $codeFor ?? $checkout, $checkout, $price);
        if ($quote === null) {
            return;
        }
        $this->buy($ctx, $method, $type, $quote->amount(), static fn(?OrderKey $key): Order => $open($key, $quote), $checkout, $redraw, $service);
    }

    /**
     * Pay `$price` with `$method` for the `$type` order `$open` makes (or finds open), and show what came of it in place
     * of the checkout. `$checkout` is the checkout's callback data (as show() drew it), where «بازگشت» leads from here.
     * A way that does not take the price now (its bounds, or its cards' room for today: Checkout::pay()) orders nothing:
     * the checkout is drawn again by `$redraw`, with the ways that are left. A purchase whose term would end its service
     * past the last day the shop keeps orders nothing either (TermTooLongException): the refusal in its place. Nor does a
     * customer the shop asks their number before it — a purchase, a renewal or an extra, a card-to-card payment
     * (PhoneMoment::ofOrder(); nothing to pay is no card payment) —: the ask in place of the checkout (PhoneAsk::before()).
     *
     * The wallet (and a free order) claims the checkout state first, so a second tap — or a tap on a checkout the chat
     * left — charges nothing; and it pays only the checkout on screen, at the amount it showed: one priced otherwise since
     * (a sale over, a first purchase paid elsewhere) — or an older checkout's message tapped, whatever it costs now — is
     * drawn again by `$redraw` first, as nothing the customer did not see is taken from their wallet — and so is
     * «🎁 دریافت رایگان» no longer free, whichever way to pay it went through. A
     * card needs no such guard: the same card finds the same payment, and its amount is shown before anything is paid.
     * Nor does an online gateway: a tap finds the same page while it takes money a few minutes yet
     * (PaymentService::LINK_SPARE_MINUTES), else a new one, and two taps at once both show the one page the shop keeps
     * (OnlineInvoices::open()). An order whose online payment is held for support is paid no other way meanwhile: the
     * customer is sent to support (held()). One its gateway has money on, not settled yet, and whose page is not shown
     * again gets no other page with that way: the customer is told not to pay again (PayOnlineConfirming). Gifts that
     * changed since the checkout showed them (giftsAsked()) stop every way to pay alike: nothing is ordered, and the
     * checkout is drawn again. A renewal paid that its delivery would not replace a renewal ahead by — one its checkout did
     * not show, delivered meanwhile — is cancelled, its money in the wallet and the customer told why in a notice of its
     * own: in place of the checkout, that it went to the wallet (toWallet(), with the way to `$service`).
     *
     * @param \Closure(?OrderKey): Order $open
     * @param \Closure(): void $redraw
     */
    public function buy(Context $ctx, PaymentMethod $method, OrderType $type, string $price, \Closure $open, string $checkout, \Closure $redraw, ?int $service = null): void
    {
        if ($this->phone->before($ctx, ...PhoneMoment::ofOrder($type, Money::isPositive($price) ? $method : null))) {
            return;
        }
        $this->leaveOtherStep($ctx);
        $instant = $method->isWallet() || !Money::isPositive($price);
        if (($instant || $this->shownFree($ctx, $checkout)) && $this->repriced($ctx, $checkout, $price)) {
            $redraw();

            return;
        }
        $claim = $instant ? static fn(): bool => $ctx->session->claim(self::stateFor($checkout, $price)) : null;
        // The order this tap opened (or found open): a renewal that went to the wallet is told by what paid it.
        $opened = null;
        $opening = static function (?OrderKey $key) use ($open, &$opened): Order {
            return $opened = $open($key);
        };
        try {
            $result = $this->checkout->pay($ctx->user, $method, $type, $price, $opening, guard: $claim);
        } catch (DiscountCodeRefusedException $e) {
            $this->codeLost($ctx, $checkout, $e->getMessage());

            return;
        } catch (GiftsChangedException) {
            // What it brings is not what the checkout showed, or the gift picked at it is another: seen before anything is paid.
            $ctx->answer($this->texts->get(BotText::CheckoutGiftsChanged), alert: true);
            $redraw();

            return;
        } catch (ReceiptInReviewException $e) {
            // One receipt at a time: nothing ordered while their last is with support.
            $ctx->edit($this->texts->render(BotText::ReceiptInReview, ['order' => $e->inReview->order_id]), ['reply_markup' => $this->buttons->backOnly($checkout)]);

            return;
        } catch (PaymentHeldException $e) {
            $this->held($ctx, $checkout, $e);

            return;
        } catch (PaymentConfirmingException $e) {
            // Its gateway has their money on a page that is not shown again: no other is opened beside it. One opened under
            // a code or key changed since is not asked about, so support is who can say.
            $words = match (true) {
                $e->moved => $this->texts->message(BotText::PayOnlineCredentialMoved),
                $e->onNetwork => PlainWording::html(OnlinePaymentHandler::found($e->payment, $this->texts)),
                default => $this->texts->render(BotText::PayOnlineConfirming, ['order' => $e->payment->order_id]),
            };
            $ctx->edit($words, ['reply_markup' => $e->moved ? $this->buttons->supportOrBack($checkout) : InlineKeyboard::make()
                ->row($this->checkButton($e->payment))
                ->row(...$e->onNetwork && OnlinePayments::cameShort($e->payment) ? $this->buttons->supportChat() : [])
                ->row($this->buttons->back($checkout))
                ->build()]);

            return;
        } catch (MethodUnavailableException $e) {
            // Its bounds, or its cards' room for today, changed since the checkout was drawn — or who may use it (its switch,
            // the customer's account age or rule on it; their block list said in a popup), or its gateway's currency lost
            // its rate (said in a popup too): nothing paid.
            if ($e->isBlocked()) {
                $this->blocked($ctx);
            } else {
                $this->currencyLost($ctx, $method);
            }
            $redraw();

            return;
        } catch (SellingSuspendedException) {
            // The main shop suspended this agent's selling since the checkout was drawn: nothing ordered.
            $this->paused($ctx, $checkout);

            return;
        } catch (TermTooLongException $e) {
            // Its term would end the service past the last day the shop keeps: nothing ordered.
            $ctx->edit($e->getMessage(), ['reply_markup' => $this->buttons->backOnly($checkout)]);

            return;
        } catch (WalletInDebtException) {
            $this->topUpFirst($ctx, $checkout, BotText::PlanUsageInDebt, ['balance' => Messages::balance($ctx->user->balance(), $this->prices->messages())]);

            return;
        } catch (UsageServiceOffException $e) {
            $this->topUpFirst($ctx, $checkout, BotText::PlanUsageServiceOff, ['client' => $e->service->shownAs(), 'need' => $this->card->resumeNeed($e->service)]);

            return;
        } catch (\Throwable $e) {
            $result = self::paidAllTheSame($opened);
            if ($result === null) {
                throw $e;
            }
            $this->logger->error('The delivery of order {order} broke after it was paid: {message}', ['order' => $result->order()->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
        // Paid: the code, the name and the gift picked served their checkout.
        if (in_array($result->outcome, [CheckoutOutcome::Settled, CheckoutOutcome::Processing], true)) {
            $ctx->done(match ($result->order()->status) {
                OrderStatus::Fulfilled => OwedMessages::unsentText($result->order()),
                OrderStatus::Failed => BotText::PayProvisionFailed,
                default => BotText::MessageComing,
            });
            $this->keepCode($ctx, $checkout, null);
            $this->keepName($ctx, $checkout, null);
            $this->keep($ctx, self::GIFTS, $checkout, null);
        }

        match ($result->outcome) {
            CheckoutOutcome::Short => $this->short($ctx, $result->shortfall(), $checkout),
            // Closed by another tap or another payment first: nothing was charged.
            CheckoutOutcome::Closed => $ctx->edit($this->texts->get(BotText::OrderNotPending), ['reply_markup' => $this->buttons->backOnly($checkout)]),
            // Paid, but cancelled at its delivery: a renewal whose service holds a renewal ahead its checkout did not show,
            // its money in the wallet. (A website's request made again with its key is answered so too; the bot sends none.)
            // Or an order the shop's own rule refused: why, and where its money is, came on its own (ServiceCard::
            // notDeliveredText()).
            CheckoutOutcome::Cancelled => $type === OrderType::Renewal && !ServiceChangedHandsException::says($result->closedOrder()?->notes)
                ? $this->toWallet($ctx, $service, $checkout, $opened)
                : $ctx->edit($this->texts->get(BotText::OrderNotPending), ['reply_markup' => $this->buttons->backOnly($checkout)]),
            CheckoutOutcome::Transfer => $this->transfer($ctx, $result->payment(), $result->card(), $checkout),
            CheckoutOutcome::Link => $this->link($ctx, $result->payment(), $result->payLink(), $checkout),
            // Settled by the wallet: the outcome arrives as a fresh message, like the notification it is.
            CheckoutOutcome::Settled => $result->order()->status === OrderStatus::Fulfilled
                ? $this->delivered($ctx, $result->order())
                : $this->undelivered($ctx, $result->order()),
            CheckoutOutcome::Refused => $this->failed($ctx, $result->payment(), $checkout),
            CheckoutOutcome::Processing => $this->paid($ctx, $result->order()),
        };
    }

    /**
     * What came of the order a tap opened when its checkout broke after the money was taken (its delivery met a bug, or the
     * database a deadlock): the order as it stands, told as any paid one; null when nothing was paid.
     */
    private static function paidAllTheSame(?Order $opened): ?CheckoutResult
    {
        $order = $opened?->fresh();

        return match ($order?->status) {
            OrderStatus::Fulfilled, OrderStatus::Failed => CheckoutResult::settled($order),
            OrderStatus::Paid, OrderStatus::Processing => CheckoutResult::processing($order),
            default => null,
        };
    }

    /**
     * A renewal paid that went to the customer's wallet instead of renewing their service (Orders\Services\OrderService:
     * a renewal ahead its checkout did not show was delivered first; the notice of it, RenewalNotDelivered, goes on its
     * own): RenewalToWallet in place of the screen — never that the order cannot be paid —, or its sibling by what paid
     * the order `$renewal` (ServiceCard::notRenewedTexts(): paid into the wallet by card or online, nothing of money for
     * a free one), with the way to the service (`$service`) to renew it again, else «بازگشت» to `$back`.
     */
    public function toWallet(Context $ctx, ?int $service, string $back, ?Order $renewal = null): void
    {
        $ctx->session->clear();
        $text = $renewal === null ? BotText::RenewalToWallet : ServiceCard::notRenewedTexts($renewal)[1];
        $ctx->edit($this->texts->get($text), ['reply_markup' => $service === null ? $this->buttons->backOnly($back) : $this->buttons->serviceOnly($service)]);
    }

    /**
     * An agent's shop whose selling is suspended (Bot::sells()) sells nothing at this step: SellingPaused — a message's
     * text, the agent's HTML in it, never a popup's — in place of the screen (a message of its own for something typed),
     * with «بازگشت» to `$back`; the step is over.
     */
    public function paused(Context $ctx, string $back): void
    {
        $ctx->session->clear();
        $ctx->edit($this->texts->get(BotText::SellingPaused), ['reply_markup' => $this->buttons->backOnly($back)]);
    }

    /**
     * A button for each gift of the offers among `$gifts` that let the customer choose one, the picked one marked, each
     * drawing the checkout `$checkout` again with it.
     *
     * @return list<array<string, mixed>>
     */
    private function giftButtons(GiftPromise $gifts, string $checkout): array
    {
        $style = $this->prices->buttons();
        $buttons = [];
        foreach ($gifts->deals as $deal) {
            // With one left there is nothing to choose.
            foreach ($deal->mode === GiftMode::Choice && count($deal->lines) > 1 ? $deal->lines : [] as $line) {
                $buttons[] = InlineKeyboard::callback(
                    $this->texts->render($line->itemId === $deal->picked ? BotText::CheckoutGiftChosen : BotText::CheckoutGiftButton, ['gift_words' => GiftLines::say($line, $style)]),
                    GiftChoiceHandler::pickCallback((int) $line->itemId, $checkout),
                );
            }
        }

        return $buttons;
    }

    /**
     * A purchase's name under its checkout — the one kept for it (requestedName()), else «ترتیبی» — and a button per way
     * the shop lets buyers name a service; null while the shop's pattern is the only one.
     *
     * @return array{Html, list<array<string, mixed>>}|null
     */
    private function nameRow(Context $ctx, string $checkout): ?array
    {
        $modes = $this->names->modes();
        if (count($modes) < 2) {
            return null;
        }
        $name = $this->requestedName($ctx, $checkout);
        $line = $name === null ? $this->texts->part(BotText::CheckoutNamePattern) : $this->texts->part(BotText::CheckoutName, ['client' => $name]);

        return [$line, array_map(fn(ClientNameMode $mode): array => InlineKeyboard::callback(
            $this->texts->get(self::NAME_BUTTONS[$mode->value]),
            ClientNameHandler::modeCallback($mode, $checkout),
        ), $modes)];
    }

    /**
     * A pay button of an older message tapped while the chat awaits something of another screen (an amount, a receipt):
     * that step is left, so what is typed next is not its answer. A checkout on screen stays, for repriced() and the
     * claim.
     */
    private function leaveOtherStep(Context $ctx): void
    {
        if (!$ctx->session->inState(self::STATE)) {
            $ctx->session->leave();
        }
    }

    /**
     * Whether the checkout on screen (the chat's state) is another than `$checkout` at `$price`: another amount, or
     * another checkout — an older one's message tapped. A chat that left it is no repricing: its claim fails, and nothing
     * is charged.
     */
    private function repriced(Context $ctx, string $checkout, string $price): bool
    {
        return $ctx->session->inState(self::STATE) && $ctx->session->state() !== self::stateFor($checkout, $price);
    }

    /** Whether the checkout on screen is `$checkout` showing «🎁 دریافت رایگان»: nothing to pay (show()'s `$free`). */
    private function shownFree(Context $ctx, string $checkout): bool
    {
        return $ctx->session->state() === self::stateFor($checkout, '0');
    }

    /**
     * The state of the checkout `$checkout` on screen showing `$amount`: within the session's 128 characters, the amount
     * at most fifteen and the callback data 64 bytes (CallbackData::MAX_BYTES).
     */
    private static function stateFor(string $checkout, string $amount): string
    {
        return self::STATE . '.' . Money::normalize($amount) . '.' . $checkout;
    }

    /** The discount code kept for the checkout `$checkout` (its callback data); null for none. */
    private function code(Context $ctx, string $checkout): ?string
    {
        $code = $this->kept($ctx, self::CODE, $checkout)['code'] ?? null;

        return is_string($code) ? $code : null;
    }

    /**
     * What the checkout `$checkout` costs as it is paid, with the code kept for `$codeFor` (the checkout itself, or a
     * renewal's whatever its method); null after telling the customer the code no longer holds (codeLost(), «بازگشت» to
     * `$checkout` as it was drawn) — nothing is ordered then.
     *
     * @param \Closure(?string): Quote $price
     */
    private function priceToPay(Context $ctx, string $codeFor, string $checkout, \Closure $price): ?Quote
    {
        try {
            return $price($this->code($ctx, $codeFor));
        } catch (DiscountCodeRefusedException $e) {
            $this->codeLost($ctx, $checkout, $e->getMessage());

            return null;
        }
    }

    /** The kept discount code no longer holds as the checkout is paid: dropped, why said, «بازگشت» to the checkout without it. */
    private function codeLost(Context $ctx, string $checkout, string $reason): void
    {
        $this->leaveOtherStep($ctx);
        $this->keepCode($ctx, $checkout, null);
        $ctx->edit($this->texts->render(BotText::DiscountCodeLost, ['reason' => $reason]), ['reply_markup' => $this->buttons->backOnly($checkout)]);
    }

    /**
     * The session fact `$fact` (`{at: a checkout's callback data, …}`) while it is kept for the checkout `$checkout`; null
     * for none, or another checkout's.
     *
     * @return array<string, mixed>|null
     */
    private function kept(Context $ctx, string $fact, string $checkout): ?array
    {
        $kept = $ctx->session->get($fact);

        return is_array($kept) && ($kept['at'] ?? null) === $checkout ? $kept : null;
    }

    /**
     * Keep `$values` as the session fact `$fact` for the checkout `$checkout` alone, or (null) drop it — any other
     * checkout's goes too.
     *
     * @param array<string, string>|null $values
     */
    private function keep(Context $ctx, string $fact, string $checkout, ?array $values): void
    {
        if ($values !== null) {
            $ctx->session->put($fact, ['at' => $checkout] + $values);
        } elseif ($ctx->session->get($fact) !== null) {
            $ctx->session->put($fact, null);
        }
    }

    /**
     * The payment was refused — the wallet's, or an online gateway's that would not open it —, its note the reason: the
     * customer's words (an online gateway's own reason is the owner's, in the log), of the way it was to be paid
     * (PaymentService::noteWords()). The order stays open.
     */
    private function failed(Context $ctx, Payment $refused, string $checkout): void
    {
        $ctx->replace($this->texts->render(BotText::PayFailed, [
            'reason' => PaymentService::noteWords($refused->note, MoneyPlace::of($refused->method->driver, $this->gateways)) ?? $this->texts->part(BotText::ServiceUnknown),
        ]), ['reply_markup' => $this->buttons->backOnly($checkout)]);
    }

    /**
     * The order's online payment is held for support (Payments\Exceptions\PaymentHeldException): nothing is paid, and the
     * customer is told what «بررسی پرداخت» tells them (OnlinePaymentHandler::held()): to write to support and not to pay
     * again, or that the gateway gives the money back — with the button to support's chat and «بازگشت».
     */
    private function held(Context $ctx, string $checkout, PaymentHeldException $held): void
    {
        $ctx->edit($this->texts->message(OnlinePaymentHandler::held($held->payment)), [
            'reply_markup' => $this->buttons->supportOrBack($checkout),
        ]);
    }

    /** Paid, but another process is delivering the order right now: say so, with what it brings once delivered. */
    private function paid(Context $ctx, Order $order): void
    {
        $words = $this->texts->render(BotText::PayProcessing, [
            'order' => $order->id,
            'outcome' => $this->texts->part(ReceiptHandler::outcome($order->type)),
        ]);
        $this->owed->tell($ctx, null, static fn(): array => $ctx->replace($words), $words, coming: strip_tags($words));
    }

    /** Paid, its delivery failed: support finishes it. Said whatever Telegram takes, so nobody pays again for it. */
    private function undelivered(Context $ctx, Order $order): void
    {
        $words = $this->card->failedText($order);
        $ctx->done($words);
        $this->owed->tell($ctx, OwedMessage::order($order), static fn(): array => $ctx->replace($words), $words, coming: strip_tags($words));
    }

    /**
     * The card to transfer to — its number, holder and bank (when the owner named it) —, with buttons that copy its number
     * and the amount (in Rial, the digits a banking app takes: Money::rials()); the chat now waits for the receipt
     * (ReceiptHandler). While its own bank SMS approves it (DepositSettings::approvesItself()) the line under it says to
     * pay exactly that sum, which approves itself, the receipt only should it not (PayInstructionsAuto). Under it, until
     * when the order may be paid, while that is within a day (deadlineLine()). It is protected while the shop protects
     * cards (showCard()). A payment shown no card, taken in support's private chat (PaymentCards::toSupport()), gets the
     * way there instead (toSupport()) — no deadline: support's chat keeps the order (PayDeadline).
     */
    private function transfer(Context $ctx, Payment $payment, CardTransfer $transfer, string $checkout): void
    {
        $number = $transfer->card;
        if ($number === null) {
            $this->toSupport($ctx, $payment, $transfer->instructions, $checkout);

            return;
        }

        $ctx->session->enter(ReceiptHandler::stateFor($payment));
        $rials = Money::rials($payment->amount);
        $instructions = trim($this->texts->render(BotText::CardInstructions, [
            'amount' => Money::format($payment->amount),
            'amount_digits' => Money::digits($payment->amount),
            'amount_rial' => $rials,
            'card' => $number,
            'holder' => (string) $transfer->holder,
            'bank' => $this->bank($transfer),
            'instructions' => $transfer->instructions,
        ]));
        $keyboard = InlineKeyboard::make()->row(...$this->copyRow($rials, $number))->row($this->buttons->back($checkout));

        $suffix = $this->deposits->approvesItself($payment) ? BotText::PayInstructionsAuto : BotText::PayInstructionsSuffix;

        $this->showCard($ctx, BotTexts::paragraphs($instructions, $this->texts->part($suffix), $this->deadlineLine($payment->order)), $keyboard);
    }

    /**
     * Until when the order may still be paid (OrderDeadline, «⏳ مهلت پرداخت: تا ساعت ۱۴:۳۰»), while its expiry is within a
     * day (PayDeadline::soon()); empty otherwise.
     */
    private function deadlineLine(Order $order): Html|string
    {
        $until = $this->deadline->soon($order);

        return $until === null ? '' : $this->texts->part(BotText::OrderDeadline, ['until' => PayDeadline::words($until)]);
    }

    /** The customer is on the picked method's block list (CheckoutMethodBlocked): said in a popup on the button tapped. */
    private function blocked(Context $ctx): void
    {
        $ctx->answer($this->texts->get(BotText::CheckoutMethodBlocked), alert: true);
    }

    /**
     * The picked way to pay cannot ask in its gateway's currency now — its rate not usable, and none of its own
     * (PaymentMethods::asksFor()) —: said in a popup on the button tapped, in the words a refusal of it has
     * (MethodUnavailableException::currency()). Nothing for any other reason, nor for a method switched off or gone.
     */
    private function currencyLost(Context $ctx, ?PaymentMethod $method): void
    {
        if ($method === null || !$method->enabled) {
            return;
        }
        try {
            $this->methods->asksFor($method, '0');
        } catch (CurrencyUnavailableException $e) {
            $ctx->answer(MethodUnavailableException::currency($method, $e->state->currency)->getMessage(), alert: true);
        }
    }

    /**
     * A line per way to pay of `$methods` whose gateway is asked in another currency (CheckoutMethodCurrency): what it
     * asks for `$amount` — the price written exactly in its currency (`$priced`, a quote's: Orders\DTO\Quote::priced()),
     * else the Toman converted (PaymentMethods::wouldAsk()) —, as a payment with it would be made now; none for a way asked
     * in Toman, nor one whose rate went this very moment (the tap is refused then, its words said: currencyLost()).
     *
     * @param list<PaymentMethod> $methods
     * @param array<string, string> $priced By currency code
     */
    private function asked(array $methods, string $amount, array $priced): Html
    {
        $lines = [];
        foreach ($methods as $method) {
            $asks = $this->methods->wouldAsk($method, $amount, $priced);
            if ($asks !== null) {
                $lines[] = $this->texts->part(BotText::CheckoutMethodCurrency, [
                    'payment_method' => PremiumText::name($method->label, null),
                    'currency_amount' => ForeignAmount::value($asks->currency, $asks->amount),
                ]);
            }
        }

        return Html::lines(...$lines);
    }

    /**
     * What the payment's gateway asks in its own currency (PayOnlineCurrency), as the payment keeps it (`currency`,
     * `currency_amount`: asked once, never worked out again); '' for one asked in Toman.
     */
    private function inCurrency(Payment $payment): Html|string
    {
        $currency = $payment->currency;
        $amount = $payment->currency_amount;
        if ($currency === null || $currency->isBase() || $amount === null || $amount === '') {
            return '';
        }

        return $this->texts->part(BotText::PayOnlineCurrency, ['currency' => $currency->title(), 'currency_amount' => ForeignAmount::value($currency, $amount)]);
    }

    /**
     * An online gateway's page to pay on (PayOnline): the order's number, the exact sum the page asks (a gateway may add a
     * few Toman to the order's, and its fee when the customer pays it), until when it takes money and what comes once
     * paid — under it, for a gateway asked in another currency, the sum its page asks in it (inCurrency()), for Telegram
     * Stars that paying accepts the shop's terms (StarsGateway::TERMS: no text of the admin's, who could empty it), and for
     * a gateway asked with what the customer's return names that they are to come back once they paid (PayOnlineReturn) —,
     * with «💳 پرداخت» to the page, «🔄 بررسی پرداخت» (OnlinePaymentHandler) and «بازگشت» to the checkout. Nothing is
     * awaited in the chat: the gateway's word settles it, and the notice of it comes as any settled payment's. A gateway
     * that gave a card to show in the bot gets it under the page (PayOnlineCard: its holder and bank when the gateway named
     * them) with the copy buttons, protected as a card transfer is (showCard()). A payment made straight on a blockchain
     * has no gateway's page: coin() shows it. One with money in already is reviewing()'s.
     */
    private function link(Context $ctx, Payment $payment, PayLink $link, string $checkout): void
    {
        $ctx->session->clear();
        if ($link->coin !== null) {
            $this->coin($ctx, $payment, $link, $link->coin, $checkout);

            return;
        }
        if (OnlinePayments::hasMoneyIn($payment)) {
            $this->reviewing($ctx, $payment, $link, $checkout);

            return;
        }
        $text = $this->texts->render(BotText::PayOnline, [
            'order' => $payment->order_id,
            'amount' => Money::format($link->amount),
            'gateway_fee' => $link->fee === null ? '' : $this->texts->part(BotText::PayOnlineFee, ['fee' => Money::format($link->fee)]),
            'deadline' => $this->until($link),
            'outcome' => $this->texts->part(ReceiptHandler::outcome($payment->order->type)),
        ]);
        // A gateway asked in another currency: the sum its page asks in it, under the page's words (a reworded PayOnline too).
        // Paid in Telegram Stars, what paying accepts under that; confirmed by the customer's return, that they come back.
        $text = BotTexts::paragraphs(
            $text,
            $this->inCurrency($payment),
            $payment->currency === Currency::XTR ? StarsGateway::TERMS : '',
            $this->gateways->namedByReturn($payment->method->driver) ? $this->texts->part(BotText::PayOnlineReturn) : '',
        );
        $keyboard = InlineKeyboard::make()->row(InlineKeyboard::url($this->texts->get(BotText::PayOnlineButton), $link->url));
        // A card only with its number.
        $transfer = (string) $link->card?->card === '' ? null : $link->card;
        if ($transfer !== null) {
            $card = (string) $transfer->card;
            $rials = Money::rials($link->amount);
            $holder = trim((string) $transfer->holder);
            $text = BotTexts::paragraphs($text, $this->texts->part(BotText::PayOnlineCard, [
                'card' => $card,
                'card_holder' => $holder === '' ? '' : $this->texts->part(BotText::PayOnlineCardHolder, ['holder' => $holder]),
                'bank' => $this->bank($transfer),
                'amount_digits' => Money::digits($link->amount),
                'amount_rial' => $rials,
            ]));
            $keyboard->row(...$this->copyRow($rials, $card));
        }
        $keyboard->row($this->checkButton($payment))->row($this->buttons->back($checkout));

        if ($transfer === null) {
            $ctx->edit($text, ['reply_markup' => $keyboard->build()]);
        } else {
            $this->showCard($ctx, $text, $keyboard);
        }
    }

    /**
     * An online payment its gateway has money on, not settled yet (OnlinePayments::hasMoneyIn()), in place of its page:
     * under its gateway's review, not to be paid again (OnlinePaymentHandler::reviewing()). While its page takes the rest
     * of a sum paid in part (OnlinePayments::takesRest()) it stays a tap away, for one who paid a part to pay the rest
     * there (PayOnlineRest) — never the whole sum, nor the card, as if nothing came.
     */
    private function reviewing(Context $ctx, Payment $payment, PayLink $link, string $checkout): void
    {
        $open = $this->online->takesRest($payment);
        $text = BotTexts::paragraphs($this->texts->message(OnlinePaymentHandler::reviewing($payment, $this->gateways)), $open ? $this->texts->part(BotText::PayOnlineRest, ['deadline' => $this->until($link)]) : '');

        $ctx->edit($text, ['reply_markup' => InlineKeyboard::make()
            ->row(...$open ? [InlineKeyboard::url($this->texts->get(BotText::PayOnlineButton), $link->url)] : [])
            ->row($this->checkButton($payment))
            ->row($this->buttons->back($checkout))
            ->build()]);
    }

    /** Until when an online payment's page takes money (PayOnlineDeadline); '' when its gateway gave no end. */
    private function until(PayLink $link): Html|string
    {
        return $link->expiresAt === null ? '' : $this->texts->part(BotText::PayOnlineDeadline, ['until' => Persian::date($link->expiresAt, withTime: true)]);
    }

    /** @return array<string, mixed> «🔄 بررسی پرداخت» of the payment (OnlinePaymentHandler) */
    private function checkButton(Payment $payment): array
    {
        return InlineKeyboard::callback($this->texts->get(BotText::PayOnlineCheck), OnlinePaymentHandler::checkCallback($payment));
    }

    /**
     * A payment made straight on a blockchain (PayCoin): the order and its Toman, the coin and its network, the exact
     * amount, the shop's address and — where the transfer must carry one — the comment, each with a button that copies it;
     * until when, and what comes once it arrived. The amount is the payment's own, never the rounder sum its order comes
     * to in the coin (inCurrency()): it is how the transfer is told apart. Under it the shop's page with the address's QR
     * code, «🔄 بررسی پرداخت» and, where the payer may give the transfer's hash, «🔎 ثبت هش تراکنش»
     * (TransactionHashHandler). Nothing is awaited in the chat until that is tapped. One whose transfer was found does not
     * come here: its checkout is refused (PaymentConfirmingException, buy()) — but for a transfer of less, the whole sum
     * still to be sent (OnlinePayments::sendsWhole()): PayCoinShort stands above it all then, with support's chat below.
     */
    private function coin(Context $ctx, Payment $payment, PayLink $link, CoinTransfer $coin, string $checkout): void
    {
        $byHash = $this->coins->takesHash($payment);
        $short = OnlinePayments::sendsWhole($payment);
        $text = BotTexts::paragraphs($short ? $this->texts->message(BotText::PayCoinShort) : '', $this->texts->render(BotText::PayCoin, [
            'order' => $payment->order_id,
            'amount' => Money::format($link->amount),
            'deadline' => $this->until($link),
            'coin' => sprintf('%s (%s)', $coin->coin->title(), $coin->coin->unit()),
            'network' => PremiumText::name($coin->network, null),
            'coin_amount' => $coin->amount,
            'coin_address' => $coin->address,
            'memo_line' => $coin->memo === null ? '' : $this->texts->part(BotText::PayCoinMemo, ['memo' => $coin->memo]),
            'outcome' => $this->texts->part(ReceiptHandler::outcome($payment->order->type)),
        ]), $byHash ? $this->texts->part(BotText::PayCoinHashHint) : '');

        $ctx->edit($text, ['reply_markup' => InlineKeyboard::make()
            // In reading order: the amount first, on the right.
            ->row(
                InlineKeyboard::copy($this->texts->get(BotText::PayCoinCopyAddress), $coin->address),
                InlineKeyboard::copy($this->texts->get(BotText::PayCoinCopyAmount), $coin->amount),
            )
            ->row(...$coin->memo === null ? [] : [InlineKeyboard::copy($this->texts->get(BotText::PayCoinCopyMemo), $coin->memo)])
            ->row(InlineKeyboard::url($this->texts->get(BotText::PayCoinPage), $link->url))
            ->row($this->checkButton($payment))
            ->row(...$byHash ? [InlineKeyboard::callback($this->texts->get(BotText::PayCoinHash), TransactionHashHandler::stateFor($payment))] : [])
            ->row(...$short ? $this->buttons->supportChat() : [])
            ->row($this->buttons->back($checkout))
            ->build()]);
    }

    /** The card's bank line (CardBank) when its owner or its gateway named one; empty otherwise. */
    private function bank(CardTransfer $transfer): Html|string
    {
        $bank = trim((string) $transfer->bank);

        return $bank === '' ? '' : $this->texts->part(BotText::CardBank, ['bank_name' => $bank]);
    }

    /**
     * The buttons copying a card's number and the sum to transfer to it, in Rial (`$rials`: the digits a banking app takes)
     * — in reading order, the number first, on the right.
     *
     * @return list<array<string, mixed>>
     */
    private function copyRow(string $rials, string $card): array
    {
        return [InlineKeyboard::copy($this->texts->get(BotText::CardCopyAmount), $rials), InlineKeyboard::copy($this->texts->get(BotText::CardCopyNumber), $card)];
    }

    /**
     * A message showing a card, in place of the checkout. While the shop protects cards (PaymentSettings::protectsCard())
     * it comes as a message of its own, which cannot be forwarded or saved — Telegram protects a message only as it is
     * sent (Context::resend()) —; else it is edited in.
     */
    private function showCard(Context $ctx, string $text, InlineKeyboard $keyboard): void
    {
        if ($this->cardSettings->protectsCard()) {
            $ctx->resend($text, ['reply_markup' => $keyboard->build(), 'protect_content' => true]);
        } else {
            $ctx->edit($text, ['reply_markup' => $keyboard->build()]);
        }
    }

    /**
     * A card payment taken in support's private chat (PaymentCards::toSupport()): no card, but the order's number and the
     * amount, the way to support, what comes once they approve it and the method's note (as the website's answer gives
     * it), with a button to their chat (Buttons::supportChat()). No receipt is awaited here: the payment stays pending
     * for support to approve in the panels — or, while its own bank SMS approves it (DepositSettings::approvesItself()),
     * for the exact sum's SMS to approve (CardToSupportAuto: in Rial too, the receipt to support only should it not).
     */
    private function toSupport(Context $ctx, Payment $payment, string $instructions, string $checkout): void
    {
        $ctx->session->clear();
        $order = $payment->order;
        $listening = $this->deposits->approvesItself($payment);

        $ctx->edit(trim($this->texts->render($listening ? BotText::CardToSupportAuto : BotText::CardToSupport, [
            'order' => $order->id,
            'amount' => Money::format($payment->amount),
            'contact' => $this->bot->supportContact(),
            'outcome' => $this->texts->part(ReceiptHandler::outcome($order->type)),
            'instructions' => $instructions,
        ] + ($listening ? ['amount_rial' => Money::rials($payment->amount)] : []))), ['reply_markup' => $this->buttons->supportOrBack($checkout)]);
    }

    /**
     * What the paid order delivered, as a fresh message, with the way on that fits what it was — then the free services it
     * came with as gifts, each by its own card (GiftGiving::sendServices()). It is paid and done by now: a message Telegram
     * does not take is owed, never a failure to try again (OwedMessages).
     */
    private function delivered(Context $ctx, Order $order): void
    {
        $service = ['reply_markup' => $this->buttons->serviceOnly((int) $order->subscription_id)];
        $options = match ($order->type) {
            OrderType::Traffic => ['reply_markup' => $this->buttons->backOnly(MainMenu::AGENCY)],
            OrderType::WalletTopUp => ['reply_markup' => $this->buttons->backOnly(MainMenu::WALLET)],
            OrderType::Renewal, OrderType::ExtraTraffic, OrderType::ExtraTime, OrderType::ExtraDevices => $service,
            OrderType::Purchase => [],
            OrderType::Usage => throw OrderType::usageNotDelivered(),
        };
        $ctx->delete();
        try {
            $this->owed->tell(
                $ctx,
                OwedMessage::order($order),
                fn(): array => $this->card->sendSettled($ctx->chatId(), $order, $options),
                $this->texts->get(OwedMessages::unsentText($order)),
                $order->type === OrderType::Purchase ? $service : $options,
            );
        } finally {
            $this->giving->sendServices($order);
        }
    }

    /**
     * Nothing ordered while the wallet must be topped up first — it cannot cover the price, or, for a «پرداخت به ازای
     * مصرف» plan, is in debt or keeps another usage service of theirs switched off —: why (`$text`), with the top-up and
     * «بازگشت».
     *
     * @param array<string, string|Html> $values
     */
    private function topUpFirst(Context $ctx, string $checkout, BotText $text, array $values): void
    {
        $ctx->edit($this->texts->render($text, $values), ['reply_markup' => InlineKeyboard::make()->row($this->buttons->topUp())->row($this->buttons->back($checkout))->build()]);
    }

    /** The wallet cannot cover it: its balance, the price and what is missing. */
    private function short(Context $ctx, Shortfall $shortfall, string $checkout): void
    {
        $style = $this->prices->messages();
        $this->topUpFirst($ctx, $checkout, BotText::PayInsufficient, [
            'balance' => Messages::balance($shortfall->balance, $style),
            'amount' => $style->format($shortfall->price),
            'missing' => $style->format($shortfall->missing),
        ]);
    }
}
