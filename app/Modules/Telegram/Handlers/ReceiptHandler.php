<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Deposits\Services\DepositSettings;
use App\Modules\Payments\Drivers\Manual\ManualGateway;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\ReceiptBlockedException;
use App\Modules\Payments\Exceptions\ReceiptInReviewException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\Receipts;
use App\Modules\Payments\Services\ReceiptsInReview;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Telegram\Update\Dispatcher;
use App\Modules\Users\Services\CustomerPictures;
use App\Support\Persian;

/**
 * State `receipt:{payment}`: after a card's details, the chat waits for the receipt — a picture only (a photo, or a
 * picture sent as a file, judged by its bytes) — while the payment still awaits one (PaymentService::awaitsReceipt(),
 * the website's rule too). The picture is kept by its Telegram file id for support to review; the customer is told the
 * longest they may wait when the method approves on a timer. While the shop listens to its bank SMS (DepositSettings),
 * a plain message is told the exact sum approves itself, the receipt only should it not (ReceiptWaitingAuto). A
 * reminder's «ارسال رسید» is the same callback, entering the state again. While the shop takes one receipt at a time
 * (ReceiptsInReview), a customer whose other receipt is in review is told so and the flow ends. A receipt sent as an
 * album is its first picture: the chat waits on the album (ALBUM) so its other pictures pass unanswered, and anything
 * else sent then is served as at no step. A customer support put on the payment's method's block list is sent to
 * support, the receipt not taken (ReceiptBlocked); one whose order was dropped unpaid in time is told the deadline
 * passed, and to send the receipt to support should they have paid (ReceiptOrderExpired).
 */
final class ReceiptHandler implements Handler
{
    public const PREFIX = 'receipt:';

    /** The scratch's album whose first picture was the receipt. */
    private const ALBUM = 'album';

    public function __construct(
        private readonly PaymentService $payments,
        private readonly ReceiptsInReview $inReview,
        private readonly CustomerPictures $pictures,
        private readonly MainMenu $menu,
        private readonly BotTexts $texts,
        private readonly Dispatcher $dispatcher,
        private readonly DepositSettings $deposits,
    ) {}

    /** The state that waits for this payment's receipt — and the callback that enters it again. */
    public static function stateFor(Payment $payment): string
    {
        return CallbackData::build(self::PREFIX, $payment->id);
    }

    /** What a paid order of this type brings, as a part said before it arrives («اشتراک شما فعال می‌شود و همین‌جا برایتان می‌فرستیم»). */
    public static function outcome(OrderType $type): BotText
    {
        return match ($type) {
            OrderType::WalletTopUp => BotText::ReceiptOutcomeTopup,
            OrderType::Traffic => BotText::ReceiptOutcomeTraffic,
            OrderType::Renewal => BotText::ReceiptOutcomeRenewal,
            OrderType::ExtraTraffic => BotText::ReceiptOutcomeExtraTraffic,
            OrderType::ExtraTime => BotText::ReceiptOutcomeExtraTime,
            OrderType::ExtraDevices => BotText::ReceiptOutcomeExtraDevices,
            OrderType::Purchase => BotText::ReceiptOutcomeSubscription,
            OrderType::Usage => throw OrderType::usageNotDelivered(),
        };
    }

    public function handle(Context $ctx): void
    {
        $update = $ctx->update;
        $album = $ctx->session->get(self::ALBUM);
        if (!$update->isCallback() && is_string($album)) {
            // The receipt was taken: another picture of its album says nothing more, anything else is no answer to it.
            if ($ctx->album() !== $album) {
                $this->dispatcher->atNoStep($ctx);
            }

            return;
        }
        $args = $update->isCallback() ? $update->callbackArgs(self::PREFIX) : CallbackData::args((string) $ctx->session->state(), self::PREFIX);
        $payment = Payment::query()->whereRelation('order', 'user_id', $ctx->user->id)->find((int) ($args[0] ?? 0));

        if ($payment === null || !$this->payments->awaitsReceipt($payment)) {
            $this->closed($ctx, $payment);

            return;
        }
        try {
            $this->payments->allowReceipt($payment);
            $this->inReview->allowReceipt($ctx->user, $payment);
            if ($update->isCallback()) {
                $ctx->session->enter(self::stateFor($payment));
                $ctx->reply($this->texts->get(BotText::ReceiptWaiting));
            } else {
                $this->take($ctx, $payment);
            }
        } catch (ReceiptBlockedException $e) {
            $this->end($ctx, $this->texts->render(BotText::ReceiptBlocked, ['order' => $e->payment->order_id]));
        } catch (ReceiptInReviewException $e) {
            $this->end($ctx, $this->texts->render(BotText::ReceiptInReview, ['order' => $e->inReview->order_id]));
        }
    }

    /**
     * What the customer sent, as the payment's receipt: a picture is kept for support and the customer told; anything
     * else is reminded what is awaited.
     *
     * @throws ReceiptBlockedException|ReceiptInReviewException refused as it is taken (ReceiptsInReview::submit())
     */
    private function take(Context $ctx, Payment $payment): void
    {
        $update = $ctx->update;
        $picture = $update->picture($this->pictures->isPicture(...));
        if ($picture === null) {
            // A plain message is a reminder that a receipt is awaited — or, while the bank's SMS confirms this payment's
            // own sum, that the exact sum needs none; anything else is the wrong kind of file.
            $waiting = $this->deposits->approvesItself($payment) ? BotText::ReceiptWaitingAuto : BotText::ReceiptWaiting;
            $ctx->reply($this->texts->get(in_array($update->contentKind(), ['text', null], true) ? $waiting : BotText::ReceiptNotImage));

            return;
        }

        // Every word about the verdict later replies to this message. One receipt at a time is asked again as it is taken:
        // another of theirs may have come from the website meanwhile.
        $taken = $this->inReview->submit($ctx->user, $payment, fn(): bool => $this->payments->submitReceipt($payment, $picture['file_id'], $update->caption(), $picture['name'], $update->messageId(), Receipts::ofTelegram($picture['unique_id'])));
        if (!$taken) {
            // An earlier picture (an album's) was taken first and answered, or the payment closed meanwhile — its order
            // dropped unpaid in that same moment, said as for a late receipt.
            if ($payment->refresh()->status !== PaymentStatus::AwaitingReview) {
                $this->closed($ctx, $payment);
            }

            return;
        }

        $album = $ctx->album();
        $album === null ? $ctx->session->clear() : $ctx->session->enter(self::stateFor($payment), [self::ALBUM => $album]);
        $window = ManualGateway::reviewWindow($payment->method);
        $outcome = $this->texts->part(self::outcome($payment->order->type));
        // No longest wait is promised for one the timer never approves (a picture sent for another payment too).
        $ctx->reply($window > 0 && $payment->selfApproving()
            ? $this->texts->render(BotText::ReceiptReceivedTimed, ['outcome' => $outcome, 'wait' => Persian::minutes($window)])
            : $this->texts->render(BotText::ReceiptReceived, ['outcome' => $outcome]));
    }

    /**
     * The payment no longer waits for a receipt: paid, cancelled, or not theirs (null) — or its order dropped unpaid in
     * time (PaymentService::expiredUnpaid()): the deadline passed, and a transfer made goes to support with its receipt.
     */
    private function closed(Context $ctx, ?Payment $payment): void
    {
        $this->end($ctx, $payment !== null && PaymentService::expiredUnpaid($payment)
            ? $this->texts->render(BotText::ReceiptOrderExpired, ['order' => $payment->order_id])
            : $this->texts->get(BotText::OrderNotPending));
    }

    /** The flow over: `$text` with the menu. */
    private function end(Context $ctx, string $text): void
    {
        $ctx->session->clear();
        $this->menu->show($ctx, $text);
    }
}
