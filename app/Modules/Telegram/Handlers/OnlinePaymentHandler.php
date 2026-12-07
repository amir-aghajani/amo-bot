<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Core\Security\RateLimiter;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Update\CallbackData;

/**
 * `online:{payment}` — «🔄 بررسی پرداخت» under an online gateway's page (CheckoutScreen): the gateway is asked what came
 * of the customer's own payment (OnlinePayments::check(), which settles it and sends the notice of it), and the tap is
 * answered in a popup — paid, already paid, nothing yet, held for support, or the gateway out of reach (or, for a payment
 * opened under a merchant code or key its method no longer has, that the shop does not get its result by itself and a
 * customer who paid writes to support: GatewayRegistry::credentialMoved()). A page paid on
 * turns into a short line saying so, its buttons gone (the card, the copies, «پرداخت»); a page whose time ran out into
 * a word saying so, with «بازگشت» to the order's checkout («پرداخت دوباره»), where a new page is opened — or, its order
 * no longer open, into a word saying that. A gateway the shop had nothing to ask with (OnlineVerdict::$unasked: no return
 * from its page named anything) is never taken for its word: a popup says it was not asked while its page is open, and a
 * page whose time ran out turns into a word saying so — a customer who paid sent to support, not to pay again —, with
 * support's private chat, and «بازگشت» to the checkout while its order is open. The gateway is asked once in ASK_SECONDS
 * per payment: a tap sooner is told nothing came yet — or, for one its gateway would not be asked about either
 * (OnlinePayments::unaskedNow()), that it was not asked; for one of a code or key changed since, that the shop does not
 * get its result by itself. A payment held for support is never asked about: the customer is sent to support — told
 * the money is on its way back when its gateway hands it back. Anyone else's payment, or one that is no online
 * gateway's, is answered with nothing.
 */
final class OnlinePaymentHandler implements Handler
{
    public const PREFIX = 'online:';

    /** Seconds between two asks of a payment's gateway from the bot. */
    private const ASK_SECONDS = 5;

    public function __construct(
        private readonly OnlinePayments $online,
        private readonly GatewayRegistry $gateways,
        private readonly RateLimiter $limiter,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
    ) {}

    /** «🔄 بررسی پرداخت» of this payment. */
    public static function checkCallback(Payment $payment): string
    {
        return CallbackData::build(self::PREFIX, $payment->id);
    }

    public function handle(Context $ctx): void
    {
        $args = $ctx->update->callbackArgs(self::PREFIX) ?? [];
        $payment = count($args) === 1 ? Payment::query()->whereRelation('order', 'user_id', $ctx->user->id)->find((int) $args[0]) : null;
        if ($payment === null || !$this->gateways->isOnline($payment)) {
            return;
        }
        if ($payment->status->isSettled()) {
            $ctx->answer($this->texts->get(BotText::PayOnlineAlreadyPaid), alert: true);
            $this->done($ctx, $payment);

            return;
        }
        // Left to support — its order waiting, or closed since with money perhaps the customer's: its gateway is never asked
        // again, and the customer must not pay again meanwhile.
        if (OnlinePayments::awaitsDecision($payment)) {
            $ctx->answer($this->texts->get(self::held($payment)), alert: true);

            return;
        }
        if ($this->limiter->attempt([['online-check|' . $payment->id, 1, self::ASK_SECONDS]]) > 0) {
            // Not asked now: one its gateway would not be asked about either is never told nothing came.
            $ctx->answer($this->texts->get(match (true) {
                $this->online->unaskedNow($payment) => BotText::PayOnlineUnasked,
                $this->gateways->credentialMoved($payment) => BotText::PayOnlineCredentialMoved,
                default => self::waiting($payment),
            }), alert: true);

            return;
        }

        try {
            [$state, $asked] = $this->online->checkAsked($payment);
        } catch (GatewayUnavailableException $e) {
            // This very ask may be what held it: the gateway's answer did not fit the payment. One opened under a merchant
            // code or key its method no longer has is not asked with the one it has: no waiting will bring its result.
            $ctx->answer($this->texts->get(match (true) {
                $e->held => self::held($payment->refresh()),
                $this->gateways->credentialMoved($payment) => BotText::PayOnlineCredentialMoved,
                default => BotText::PayOnlineUnreachable,
            }), alert: true);

            return;
        }
        if ($state === OnlineState::Paid) {
            // The notice of what it brought comes on its own (CustomerNotifier), from whichever ask settled it.
            $ctx->answer($this->texts->get(BotText::PayOnlinePaid), alert: true);
            $this->done($ctx, $payment);

            return;
        }
        // Not asked at all: no word that nothing was paid — a customer who paid writes to support, whatever their order.
        if (!$asked) {
            $this->unasked($ctx, $payment, $state);

            return;
        }
        // Nothing paid, and its order closed meanwhile (paid another way, cancelled, expired): nothing to pay on that page,
        // nor a new page to open.
        if ($payment->order->refresh()->status !== OrderStatus::Pending) {
            $ctx->edit($this->texts->get(BotText::OrderNotPending), ['reply_markup' => $this->buttons->backOnly(MainMenu::HOME)]);

            return;
        }
        if ($state === OnlineState::Waiting) {
            $ctx->answer($this->texts->get(self::waiting($payment->refresh())), alert: true);

            return;
        }
        $ctx->edit(
            $this->texts->render(BotText::PayOnlineClosed, ['order' => $payment->order_id]),
            ['reply_markup' => $this->buttons->backOnly(PurchaseHandler::reopenCallback($payment->order_id))],
        );
    }

    /**
     * Its gateway not asked (OnlineVerdict::$unasked): while its page takes money, a popup saying so; its time up, the page
     * turns into a word saying so, with support's private chat and — its order still open — «بازگشت» to its checkout.
     */
    private function unasked(Context $ctx, Payment $payment, OnlineState $state): void
    {
        if ($state === OnlineState::Waiting) {
            $ctx->answer($this->texts->get(BotText::PayOnlineUnasked), alert: true);

            return;
        }
        $back = $payment->order->refresh()->status === OrderStatus::Pending ? PurchaseHandler::reopenCallback($payment->order_id) : MainMenu::HOME;
        $ctx->edit($this->texts->render(BotText::PayOnlineClosedUnasked, ['order' => $payment->order_id]), [
            'reply_markup' => InlineKeyboard::make()->row(...$this->buttons->supportChat())->row($this->buttons->back($back))->build(),
        ]);
    }

    /** The page of a paid payment: a short line saying so in its place, without the buttons to pay it again. */
    private function done(Context $ctx, Payment $payment): void
    {
        $ctx->edit($this->texts->render(BotText::PayOnlineDone, ['order' => $payment->order_id]), ['reply_markup' => ['inline_keyboard' => []]]);
    }

    /**
     * Held for support: its gateway handing the money back (PaymentService::NOTE_HELD_MONEY_BACK) says so, as its return
     * page and the checkout do; any other hold sends the customer to support.
     */
    private static function held(Payment $payment): BotText
    {
        return $payment->note === PaymentService::NOTE_HELD_MONEY_BACK ? BotText::PayOnlineHeldMoneyBack : BotText::PayOnlineHeld;
    }

    /** Not paid yet: nothing came, or — money in at the gateway, under its review — not to be paid again meanwhile. */
    private static function waiting(Payment $payment): BotText
    {
        return OnlinePayments::hasMoneyIn($payment) ? BotText::PayOnlineReviewing : BotText::PayOnlineWaiting;
    }
}
