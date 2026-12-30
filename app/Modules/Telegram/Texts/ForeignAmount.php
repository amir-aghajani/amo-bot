<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Texts;

use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use App\Support\Money;

/**
 * An amount in a currency other than Toman, as the bot and the report group write it: its Latin digits as it was kept
 * (at the currency's scale) and the currency's code (Currency::unit()) — «5.00 USD», «0.00012000 BTC», «250 Stars»: a sign such as «$» has no letter for
 * a line to know it by —, set apart for a Persian line as a Latin name is (PremiumText::inLine()), so its digits stay
 * before its code whatever words come around it.
 */
final class ForeignAmount
{
    /** «5.00 USD», plain. */
    public static function words(Currency $currency, string $amount): string
    {
        return $amount . ' ' . $currency->unit();
    }

    /** The amount as a bot text's value: set apart where BotTexts fills it in. */
    public static function value(Currency $currency, string $amount): PremiumText
    {
        return PremiumText::name(self::words($currency, $amount), null);
    }

    /**
     * What the payment asked in its gateway's currency (`currency`, `currency_amount`), to follow its Toman on a line of
     * Telegram HTML (a report's) — « (3.00 USD)», set apart and escaped —; '' for one asked in Toman.
     */
    public static function beside(Payment $payment): string
    {
        $currency = $payment->currency;
        $amount = $payment->currency_amount;

        return $currency === null || $currency->isBase() || $amount === null || $amount === ''
            ? ''
            : ' (' . htmlspecialchars(self::value($currency, $amount)->inLine(), ENT_NOQUOTES) . ')';
    }

    /**
     * What a payment is, on a line of Telegram HTML (a report's, the customer card's) where support may act on it: its
     * Toman — or, asked in another currency, what it was worth first, its sum there beside it, and the order's Toman
     * named apart («ارزش ۳۰۰٬۰۰۰ تومان (3.00 USD)؛ سفارش ۵۰۰٬۰۰۰ تومان»): what came in is the figure to give back by
     * hand, never the order's Toman (Payment::worth()).
     */
    public static function paymentSum(Payment $payment): string
    {
        $beside = self::beside($payment);

        return $beside === ''
            ? Money::format($payment->amount)
            : sprintf('ارزش %s%s؛ سفارش %s', Money::format($payment->worth()), $beside, Money::format($payment->amount));
    }
}
