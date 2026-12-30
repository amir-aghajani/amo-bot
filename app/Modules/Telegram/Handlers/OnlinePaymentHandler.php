<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Core\Security\RateLimiter;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Payments\Enums\HeldMoney;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\CoinTransfers;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\PlainWording;
use App\Modules\Telegram\Update\CallbackData;

/**
 * `online:{payment}` — «🔄 بررسی پرداخت» under an online gateway's page (CheckoutScreen): the gateway is asked what came
 * of the customer's own payment (OnlinePayments, which settles it and sends the notice of it), and the tap is answered in
 * a popup — in a message when its gateway answered too late for one (say()) —; a page paid on, closed, or whose order
 * closed turns into a word saying so. A gateway not asked is never taken for its word, and a payment held for support is
 * never asked about: a customer who may have paid is sent to support, never told to pay again. A payment made straight on
 * a blockchain is asked of its network, in words of its own, and one found unpaid keeps the way to give the transfer's
 * hash (TransactionHashHandler). Anyone else's payment, or one that is no online gateway's, is answered with nothing.
 */
final class OnlinePaymentHandler implements Handler
{
    public const PREFIX = 'online:';

    /** Seconds between two asks of a payment's gateway from the bot. */
    private const ASK_SECONDS = 5;

    public function __construct(
        private readonly OnlinePayments $online,
        private readonly GatewayRegistry $gateways,
        private readonly CoinTransfers $coins,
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
            $this->paid($ctx, $payment, BotText::PayOnlineAlreadyPaid);

            return;
        }
        // Left to support — its order waiting, or closed since with money perhaps the customer's: its gateway is never asked
        // again, and the customer must not pay again meanwhile.
        if (OnlinePayments::awaitsDecision($payment)) {
            $this->say($ctx, $this->texts->get(self::held($payment)));

            return;
        }
        if ($this->limiter->attempt([['online-check|' . $payment->id, 1, self::ASK_SECONDS]]) > 0) {
            // Not asked now: one its gateway would not be asked about either is never told nothing came.
            $this->say($ctx, match (true) {
                $this->online->unaskedNow($payment) => $this->texts->get(BotText::PayOnlineUnasked),
                $this->gateways->credentialMoved($payment) => $this->texts->get(BotText::PayOnlineCredentialMoved),
                default => $this->waiting($payment),
            });

            return;
        }

        try {
            [$state, $asked] = $this->online->checkAsked($payment);
        } catch (GatewayUnavailableException $e) {
            // This very ask may be what held it: the gateway's answer did not fit the payment. One opened under a merchant
            // code or key its method no longer has is not asked with the one it has: no waiting will bring its result. One
            // with money in, said by this ask or before, is not to be paid again, whether its gateway answers now or not —
            // but one a transfer of less came for: whether the whole sum has come since is not known now.
            $this->say($ctx, match (true) {
                $e->held => $this->texts->get(self::held($payment->refresh())),
                $this->gateways->credentialMoved($payment) => $this->texts->get(BotText::PayOnlineCredentialMoved),
                OnlinePayments::sendsWhole($payment) => $this->texts->get(BotText::PayCoinShortUnread),
                OnlinePayments::hasMoneyIn($payment) => $this->waiting($payment),
                default => $this->texts->get($this->coins->of($payment) === null ? BotText::PayOnlineUnreachable : BotText::PayCoinUnreachable),
            });

            return;
        }
        if ($state === OnlineState::Paid) {
            // The notice of what it brought comes on its own (CustomerNotifier), from whichever ask settled it.
            $this->paid($ctx, $payment, BotText::PayOnlinePaid);

            return;
        }
        // Not asked at all: no word that nothing was paid — a customer who paid writes to support, whatever their order.
        if (!$asked) {
            $this->unasked($ctx, $payment, $state);

            return;
        }
        // Money in, not settled yet: waited for, whatever became of its order — it goes to the wallet, or to support.
        if ($state === OnlineState::Waiting && OnlinePayments::hasMoneyIn($payment)) {
            $this->say($ctx, $this->waiting($payment));

            return;
        }
        // Nothing paid, and its order closed meanwhile (paid another way, cancelled, expired): nothing to pay on that page,
        // nor a new page to open.
        if ($payment->order->refresh()->status !== OrderStatus::Pending) {
            $ctx->edit($this->orHash($payment, $this->texts->get(BotText::OrderNotPending)), ['reply_markup' => $this->hashOrBack($payment, MainMenu::HOME)]);

            return;
        }
        if ($state === OnlineState::Waiting) {
            $this->say($ctx, $this->waiting($payment->refresh()));

            return;
        }
        $closed = $this->coins->of($payment) === null
            ? $this->texts->render(BotText::PayOnlineClosed, ['order' => $payment->order_id])
            : $this->orHash($payment, $this->texts->render(BotText::PayCoinClosed, ['order' => $payment->order_id]));
        $ctx->edit($closed, ['reply_markup' => $this->hashOrBack($payment, PurchaseHandler::reopenCallback($payment->order_id))]);
    }

    /**
     * Its gateway not asked (OnlineVerdict::$unasked): while its page takes money, a popup saying so; its time up, the page
     * turns into a word saying so, with support's private chat and — its order still open — «بازگشت» to its checkout.
     */
    private function unasked(Context $ctx, Payment $payment, OnlineState $state): void
    {
        if ($state === OnlineState::Waiting) {
            $this->say($ctx, $this->texts->get(BotText::PayOnlineUnasked));

            return;
        }
        $back = $payment->order->refresh()->status === OrderStatus::Pending ? PurchaseHandler::reopenCallback($payment->order_id) : MainMenu::HOME;
        $ctx->edit($this->texts->render(BotText::PayOnlineClosedUnasked, ['order' => $payment->order_id]), [
            'reply_markup' => $this->buttons->supportOrBack($back),
        ]);
    }

    /**
     * `$words` — what came of the check, plain as a popup shows them — in a popup on the tap; or, Telegram taking none any
     * more (a gateway or a network may answer later than it waits), in a message under the payment's own, whose buttons
     * they speak of: one who may have paid is never left with no answer.
     */
    private function say(Context $ctx, string $words): void
    {
        if (!$ctx->answer($words, alert: true)) {
            $ctx->reply(PlainWording::html($words), ['reply_parameters' => ['message_id' => $ctx->update->messageId(), 'allow_sending_without_reply' => true]]);
        }
    }

    /** `$text` that nothing more is paid there, and — where the payer may give the transfer's hash — when to give it. */
    private function orHash(Payment $payment, string $text): string
    {
        return BotTexts::paragraphs($text, $this->coins->takesHash($payment) ? $this->texts->part(BotText::PayCoinHashHint) : '');
    }

    /**
     * «🔎 ثبت هش تراکنش» where the payment's gateway takes it from its payer — a transfer made late, or for another
     * amount, is found so —, over «بازگشت» to `$screen`.
     *
     * @return array{inline_keyboard: list<list<array<string, mixed>>>}
     */
    private function hashOrBack(Payment $payment, string $screen): array
    {
        return InlineKeyboard::make()
            ->row(...$this->coins->takesHash($payment) ? [InlineKeyboard::callback($this->texts->get(BotText::PayCoinHash), TransactionHashHandler::stateFor($payment))] : [])
            ->row($this->buttons->back($screen))
            ->build();
    }

    /**
     * A payment that is paid: `$popup` says so, and its page turns into a short line saying it, without the buttons to pay
     * it again — the line one reads too when either breaks (Context::done()), never to try again.
     */
    private function paid(Context $ctx, Payment $payment, BotText $popup): void
    {
        $words = $this->texts->render(BotText::PayOnlineDone, ['order' => $payment->order_id]);
        $ctx->done($words);
        $ctx->answer($this->texts->get($popup), alert: true);
        $ctx->edit($words, ['reply_markup' => ['inline_keyboard' => []]]);
    }

    /** Held for support, by where its money is (HeldMoney): what a check of it says, and its order's checkout. */
    public static function held(Payment $payment): BotText
    {
        return match (HeldMoney::of($payment)) {
            HeldMoney::WithSupport => BotText::PayOnlineHeld,
            HeldMoney::ToAccount => BotText::PayOnlineHeldMoneyBack,
            HeldMoney::ByEmail => BotText::PayOnlineHeldMoneyBackEmail,
        };
    }

    /**
     * A transfer found for a payment made straight on a blockchain, which it has not settled: its network has not made it
     * final — or it is, and less than was asked (OnlinePayments::cameShort()): the whole sum to be sent anew while its page
     * is open (sendsWhole()), support's after. In a popup's words: a message takes them through PlainWording::html().
     */
    public static function found(Payment $payment, BotTexts $texts): string
    {
        return match (true) {
            OnlinePayments::sendsWhole($payment) => $texts->get(BotText::PayCoinShort),
            OnlinePayments::cameShort($payment) => $texts->render(BotText::PayCoinShortOver, ['order' => $payment->order_id]),
            default => $texts->get(BotText::PayCoinConfirming),
        };
    }

    /**
     * Money in at a payment's gateway, under its review — or, of a gateway asked with what its customer's return names
     * (GatewayRegistry::namedByReturn()), waiting for one while none is kept: they are to come back by the gateway's page.
     */
    public static function reviewing(Payment $payment, GatewayRegistry $gateways): BotText
    {
        return $gateways->namedByReturn($payment->method->driver) && OnlinePayments::named($payment) === [] ? BotText::PayOnlineReviewingReturn : BotText::PayOnlineReviewing;
    }

    /**
     * Not paid yet: nothing came, or — money in at the gateway under its review, or a transfer its network has not made
     * final — not to be paid again meanwhile, but for the rest of a sum paid in part, while the gateway's page takes it.
     */
    private function waiting(Payment $payment): string
    {
        $moneyIn = OnlinePayments::hasMoneyIn($payment);
        if ($this->coins->of($payment) !== null) {
            return $moneyIn ? self::found($payment, $this->texts) : $this->texts->get(BotText::PayCoinWaiting);
        }

        return $this->texts->get(match (true) {
            !$moneyIn => BotText::PayOnlineWaiting,
            $this->online->takesRest($payment) => BotText::PayOnlineReviewingRest,
            default => self::reviewing($payment, $this->gateways),
        });
    }
}
