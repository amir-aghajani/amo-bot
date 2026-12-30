<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlinePayments;

/**
 * An order whose online payment has money in, not settled yet (Services\OnlinePayments::hasMoneyIn()), and whose page
 * cannot be shown again: no new page is opened with that method (Services\PaymentService::openOnline()), or the customer
 * would pay twice. A 422 on `status` on the website and in the mini app; the bot says it in its own words. Unlike one held
 * for support (PaymentHeldException), it ends by itself — settled, given back, or held then —, but for one opened under
 * another credential than its method has now, which the shop does not ask about (moved()).
 */
final class PaymentConfirmingException extends DomainRuleException
{
    /**
     * At a gateway: its page opens once and its customer was led on to it (Contracts\SingleUsePage). %d: the order, a
     * left-to-right mark (U+200E) before it, as in PaymentHeldException::MESSAGE. The bot's BotText::PayOnlineConfirming.
     */
    public const MESSAGE = "پرداخت سفارش \u{200E}#%d به درگاه رسیده و در حال تایید است؛ دوباره پرداخت نکنید. اگر هنوز در صفحه درگاه هستید، از همان صفحه به فروشگاه برگردید؛ وگرنه کمی صبر کنید: یا پرداخت تایید می‌شود یا درگاه مبلغ را به حساب شما برمی‌گرداند. اگر طول کشید، با شماره سفارش به پشتیبانی پیام بدهید.";

    /**
     * Made straight on a blockchain, its transfer found and not final yet: the address is not shown again. %d as in
     * MESSAGE. The bot's BotText::PayCoinConfirming.
     */
    public const NETWORK = "تراکنش سفارش \u{200E}#%d پیدا شد و شبکه هنوز آن را تایید می‌کند؛ دوباره پرداخت نکنید. وقتی نهایی شود، پرداخت خودکار ثبت می‌شود. اگر طول کشید، با شماره سفارش به پشتیبانی پیام بدهید.";

    /**
     * NETWORK of one whose transfer is final and less than it asked (Services\OnlinePayments::cameShort()), its time over:
     * support's. Only a transfer that names its payment by a comment is known to be its own when it is less. In time, the
     * whole sum sent at once with that comment settles it, and its address is shown again (OnlinePayments::sendsWhole(),
     * Services\CoinTransfers::CAME_SHORT). %d as in MESSAGE. The bot's BotText::PayCoinShortOver.
     */
    public const SHORT = "برای پرداخت سفارش \u{200E}#%d واریزی رسید که به اندازه کل مبلغ نیست و مهلت این پرداخت تمام شده است. دیگر چیزی برای آن نفرستید و با شماره سفارش به پشتیبانی پیام بدهید.";

    /**
     * Opened under a merchant code or key its method no longer has (GatewayRegistry::credentialMoved()): the shop does not
     * ask its gateway, so no waiting brings its result. The words that case has everywhere: a check of it on the website
     * (Store\Exceptions\CheckoutRefusedException::MOVED), the bot's BotText::PayOnlineCredentialMoved.
     */
    public const MOVED = 'فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد؛ اگر پرداخت کرده‌اید دوباره پرداخت نکنید و به پشتیبانی پیام بدهید.';

    /** @param Payment $payment The order's payment its gateway has money on */
    private function __construct(
        string $message,
        public readonly Payment $payment,
        public readonly bool $onNetwork = false,
        public readonly bool $moved = false,
    ) {
        parent::__construct($message);
    }

    public static function atGateway(Payment $payment): self
    {
        return new self(sprintf(self::MESSAGE, $payment->order_id), $payment);
    }

    public static function onNetwork(Payment $payment): self
    {
        return new self(sprintf(OnlinePayments::cameShort($payment) ? self::SHORT : self::NETWORK, $payment->order_id), $payment, onNetwork: true);
    }

    public static function moved(Payment $payment): self
    {
        return new self(self::MOVED, $payment, moved: true);
    }

    protected function field(): string
    {
        return 'status';
    }
}
