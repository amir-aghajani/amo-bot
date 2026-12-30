<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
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
 * `txhash:{payment}` — «🔎 ثبت هش تراکنش» under a payment made straight on a blockchain (CheckoutScreen), and the chat's
 * state while the hash is awaited: the hash, or an explorer's link with it, is kept on the customer's own payment and its
 * network asked with it (CoinTransfers::name(), which believes nothing typed), and what came of it is told in a message —
 * not found yet, or its network silent, the shop asks on for a day (OnlinePayments::NAMED_HOURS) and tells what it finds.
 * What is no hash, or one too many, is refused with why and another is awaited; a hash taken ends the step — that step
 * alone, never one the customer began while the network was asked. The payment's own message stays above, its address to
 * be read again; a chat that leaves the step loses nothing.
 */
final class TransactionHashHandler implements Handler
{
    public const PREFIX = 'txhash:';

    public function __construct(
        private readonly CoinTransfers $coins,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
    ) {}

    /** The state that awaits this payment's hash — and the callback that enters it. */
    public static function stateFor(Payment $payment): string
    {
        return CallbackData::build(self::PREFIX, $payment->id);
    }

    public function handle(Context $ctx): void
    {
        $update = $ctx->update;
        $args = ($update->isCallback() ? $update->callbackArgs(self::PREFIX) : CallbackData::args((string) $ctx->session->state(), self::PREFIX)) ?? [];
        $payment = count($args) === 1 ? Payment::query()->whereRelation('order', 'user_id', $ctx->user->id)->find((int) $args[0]) : null;
        if ($payment?->status->isSettled() === true) {
            $ctx->alert($this->texts->get(BotText::PayOnlineAlreadyPaid));

            return;
        }
        if ($payment !== null && OnlinePayments::awaitsDecision($payment)) {
            $ctx->alert($this->texts->get(OnlinePaymentHandler::held($payment)), ['reply_markup' => $this->buttons->supportOrBack(MainMenu::HOME)]);

            return;
        }
        if ($payment === null || !$this->coins->takesHash($payment)) {
            $ctx->session->clear();
            $ctx->reply($this->texts->get(BotText::OrderNotPending), ['reply_markup' => $this->buttons->backOnly(MainMenu::HOME)]);

            return;
        }
        if ($update->isCallback()) {
            $ctx->session->enter(self::stateFor($payment));
            $ctx->reply($this->texts->render(BotText::PayCoinHashAsk, ['order' => $payment->order_id]), ['reply_markup' => $this->buttons->backOnly(self::back($payment))]);

            return;
        }
        $this->take($ctx, $payment);
    }

    /** What the customer sent, as the hash of the transfer they made. */
    private function take(Context $ctx, Payment $payment): void
    {
        try {
            $state = $this->coins->name($payment, (string) $ctx->update->text());
        } catch (DomainRuleException $e) {
            $ctx->reply($this->texts->render(BotText::PayCoinHashRefused, ['reason' => $e->getMessage()]), ['reply_markup' => $this->buttons->backOnly(self::back($payment))]);

            return;
        } catch (GatewayUnavailableException $e) {
            $ctx->session->claim(self::stateFor($payment));
            if ($e->held) {
                $ctx->reply($this->texts->message(OnlinePaymentHandler::held($payment->refresh())), ['reply_markup' => $this->buttons->supportOrBack(MainMenu::HOME)]);
            } else {
                $this->tell($ctx, $payment, $this->texts->get(match (true) {
                    $e->lost => BotText::PayCoinHashUnkept,
                    OnlinePayments::sendsWhole($payment->refresh()) => BotText::PayCoinHashShortKept,
                    default => BotText::PayCoinHashKept,
                }), again: $e->lost, support: !$e->lost);
            }

            return;
        }
        if ($state === OnlineState::Paid) {
            // The notice of what it brought came on its own (CustomerNotifier), as from any ask that settles a payment.
            $words = $this->texts->render(BotText::PayOnlineDone, ['order' => $payment->order_id]);
            $ctx->done($words);
            $ctx->session->claim(self::stateFor($payment));
            $ctx->reply($words);

            return;
        }
        $ctx->session->claim(self::stateFor($payment));
        if (OnlinePayments::sendsWhole($payment)) {
            // The hash of the transfer of less, or of the whole sum not seen yet: which, its network does not say.
            $this->tell($ctx, $payment, $this->texts->get(BotText::PayCoinHashShort), again: true, support: true);
        } elseif (OnlinePayments::hasMoneyIn($payment)) {
            $this->tell($ctx, $payment, PlainWording::html(OnlinePaymentHandler::found($payment, $this->texts)), again: false, support: OnlinePayments::cameShort($payment));
        } elseif ($state === OnlineState::Waiting) {
            $this->tell($ctx, $payment, $this->texts->get(BotText::PayCoinHashNotFound), again: true, support: true);
        } else {
            $ctx->reply($this->texts->render(BotText::PayCoinHashClosed, ['order' => $payment->order_id]), ['reply_markup' => InlineKeyboard::make()
                ->row($this->button($payment))
                ->row(...$this->buttons->supportChat())
                ->row($this->buttons->back(self::back($payment)))
                ->build()]);
        }
    }

    /**
     * `$text` with «🔄 بررسی پرداخت» and — for another hash, `$again` — «🔎 ثبت هش تراکنش», over «بازگشت»; between them,
     * under words that send the customer to support (`$support`: should the shop find nothing in its day, or for a transfer
     * of less than was asked), their chat.
     */
    private function tell(Context $ctx, Payment $payment, string $text, bool $again, bool $support = false): void
    {
        $ctx->reply($text, ['reply_markup' => InlineKeyboard::make()
            ->row(InlineKeyboard::callback($this->texts->get(BotText::PayOnlineCheck), OnlinePaymentHandler::checkCallback($payment)))
            ->row(...$again ? [$this->button($payment)] : [])
            ->row(...$support ? $this->buttons->supportChat() : [])
            ->row($this->buttons->back(self::back($payment)))
            ->build()]);
    }

    /** @return array<string, mixed> «🔎 ثبت هش تراکنش» */
    private function button(Payment $payment): array
    {
        return InlineKeyboard::callback($this->texts->get(BotText::PayCoinHash), self::stateFor($payment));
    }

    /** Where «بازگشت» leads: the order's checkout while it is open, else the menu. */
    private static function back(Payment $payment): string
    {
        return $payment->order->refresh()->status === OrderStatus::Pending ? PurchaseHandler::reopenCallback($payment->order_id) : MainMenu::HOME;
    }
}
