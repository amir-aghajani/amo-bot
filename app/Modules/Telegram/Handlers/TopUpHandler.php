<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Modules\Bots\CurrentBot;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Users\Services\TopUpAmounts;
use App\Modules\Users\Services\WalletSettings;
use App\Support\Money;

/**
 * «افزایش موجودی», charging the wallet:
 *   topup:start                → the preset amounts, amounts drawn at random and «مبلغ دلخواه»; an amount typed right
 *                                away is taken too
 *   topup:custom               → an amount awaited (state `topup.amount`), read in the unit the bot's messages show
 *                                («۸۸۰», «۸۸۰ هزار تومان»: PriceStyle::read())
 *   topup:amt:{toman}[:{method}] → the checkout (every way to pay but the wallet itself), then pay
 * The bounds are the bot settings' (WalletSettings, OrderService::topUpAllowed()). An agent's shop whose selling is
 * suspended takes none: every step, tapped or typed, says so with «بازگشت» to the wallet (paused()). Every amount is
 * shown in the shop's message price style («نمایش قیمت»), the preset buttons' too — the unit an amount typed is read
 * in —; the checkout states the full Toman too where the style does not show it (Messages::moved()).
 */
final class TopUpHandler implements Handler
{
    public const CALLBACK = 'topup:';
    public const STATE = 'topup';
    /** The top-up's first screen — the wallet's «افزایش موجودی» (Keyboard\Buttons::topUp()). */
    public const START = 'topup:start';

    private const AMOUNT = 'amt';
    private const CUSTOM = 'custom';
    private const AMOUNT_STATE = 'topup.amount';

    public function __construct(
        private readonly WalletSettings $settings,
        private readonly TopUpAmounts $random,
        private readonly OrderService $orders,
        private readonly CheckoutScreen $screen,
        private readonly TypedAmounts $amounts,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
        private readonly PriceDisplay $prices,
    ) {}

    /** The checkout of a top-up of `$amount` Toman. */
    public static function checkoutCallback(int $amount): string
    {
        return CallbackData::build(self::CALLBACK, self::AMOUNT, $amount);
    }

    public function handle(Context $ctx): void
    {
        if ($this->paused($ctx)) {
            return;
        }
        $args = $ctx->update->callbackArgs(self::CALLBACK);

        match (true) {
            $args === null => $this->typed($ctx),
            $ctx->update->callbackData() === self::START => $this->start($ctx),
            $args === [self::CUSTOM] => $this->askAmount($ctx),
            count($args) === 2 && $args[0] === self::AMOUNT => $this->checkout($ctx, (int) $args[1]),
            count($args) === 3 && $args[0] === self::AMOUNT => $this->buy($ctx, (int) $args[1], (int) $args[2]),
            default => $ctx->notUnderstood($this->texts->get(BotText::Unknown)),
        };
    }

    /**
     * The checkout of a top-up of `$amount` Toman — also «پرداخت دوباره»'s, of one ordered before; the presets instead
     * when the amount is out of bounds now.
     */
    public function checkout(Context $ctx, int $amount): void
    {
        if ($this->paused($ctx)) {
            return;
        }
        if (!$this->orders->topUpAllowed($amount)) {
            $this->start($ctx);

            return;
        }

        $this->screen->show(
            $ctx,
            $this->texts->render(BotText::TopupCheckout, ['amount' => Messages::moved($amount, $this->prices->messages())]),
            OrderType::WalletTopUp,
            Money::normalize($amount),
            static fn(PaymentMethod $method): string => CallbackData::build(self::CALLBACK, self::AMOUNT, $amount, $method->id),
            self::START,
            self::checkoutCallback($amount),
        );
    }

    /**
     * The preset amounts, the amounts drawn at random for this screen (TopUpAmounts) and «مبلغ دلخواه»; as the screen
     * invites, an amount typed right away is awaited too — so its buttons say their amounts in the messages' style, the
     * one a typed amount is read in: a button's number typed back is the amount it charges.
     */
    private function start(Context $ctx): void
    {
        $style = $this->prices->messages();
        $button = static fn(int $amount): array => InlineKeyboard::callback($style->format($amount), self::checkoutCallback($amount));
        $keyboard = InlineKeyboard::make()
            ->grid(array_map($button, $this->settings->topUpPresets()), 2)
            ->grid(array_map($button, $this->random->random()), 2)
            ->row(InlineKeyboard::callback($this->texts->get(BotText::TopupCustom), CallbackData::build(self::CALLBACK, self::CUSTOM)))
            ->row($this->buttons->back(MainMenu::WALLET));

        $ctx->session->enter(self::AMOUNT_STATE);
        $ctx->edit($this->texts->render(BotText::TopupPick, $this->minimum()), ['reply_markup' => $keyboard->build()]);
    }

    private function askAmount(Context $ctx): void
    {
        $ctx->session->enter(self::AMOUNT_STATE);
        $ctx->edit($this->texts->render(BotText::TopupAsk, $this->minimum()), ['reply_markup' => $this->buttons->backOnly(self::START)]);
    }

    /** State `topup.amount`: the amount typed — its checkout, or why it is refused. */
    private function typed(Context $ctx): void
    {
        $amount = $this->amounts->read($ctx, $this->prices->messages(), $this->orders->topUpAllowed(...), $this->texts->render(BotText::TopupInvalid, $this->minimum()), self::START);
        if ($amount !== null) {
            $this->checkout($ctx, $amount);
        }
    }

    /**
     * A way to pay picked: the top-up ordered — or the open one of that amount found — and paid; the checkout as it
     * stands now once the way was switched off, the wallet's bounds moved, or the way no longer takes the amount.
     */
    private function buy(Context $ctx, int $amount, int $methodId): void
    {
        $method = $this->screen->method($ctx, $methodId, OrderType::WalletTopUp, $ctx->user);
        if ($method === null || !$this->orders->topUpAllowed($amount)) {
            $this->checkout($ctx, $amount);

            return;
        }

        $this->screen->buy($ctx, $method, OrderType::WalletTopUp, Money::normalize($amount), fn(): Order => $this->orders->openTopUp($ctx->user, $amount), self::checkoutCallback($amount), fn() => $this->checkout($ctx, $amount));
    }

    /**
     * Whether the shop takes no top-up now — an agent's whose selling is suspended (Bot::sells()), whatever screen was
     * tapped or amount typed —, after saying so with «بازگشت» to the wallet (CheckoutScreen::paused()).
     */
    private function paused(Context $ctx): bool
    {
        if (CurrentBot::get()->sells()) {
            return false;
        }
        $this->screen->paused($ctx, MainMenu::WALLET);

        return true;
    }

    /** @return array{min: string} The smallest charge the bot takes, for the texts that mention it. */
    private function minimum(): array
    {
        return ['min' => $this->prices->messages()->format($this->settings->topUpMin())];
    }
}
