<?php

declare(strict_types=1);

namespace App\Modules\Payments\DTO;

use App\Modules\Rates\Enums\Currency;
use App\Support\Money;

/**
 * What a payment method in a currency other than Toman asks for an order (Services\PaymentMethods::asks()): the amount
 * in its currency, at that currency's scale — the order's exact price in it, or its Toman converted at `rate`, rounded
 * up — and `rate`, Toman per unit without the owner's markup: what it was converted at, or what the exact price was
 * worth. A payment made with it keeps both (`payments.currency`, `currency_amount`, `currency_rate`) and what it is
 * worth (`worth`: the amount at the rate, never more than its Toman — worthAt()); its `amount` stays the order's Toman.
 */
final readonly class MethodAmount
{
    public function __construct(
        public Currency $currency,
        /** @var numeric-string */
        public string $amount,
        /** @var numeric-string The Toman per unit it was converted at, or the exact price was worth at */
        public string $rate,
    ) {}

    /**
     * The columns of a payment of `$toman` that keep it, what it is worth among them (worthAt()).
     *
     * @return array{currency: Currency, currency_amount: string, currency_rate: string, worth: numeric-string}
     */
    public function columns(string $toman): array
    {
        return ['currency' => $this->currency, 'currency_amount' => $this->amount, 'currency_rate' => $this->rate, 'worth' => self::worthAt($toman, $this->amount, $this->rate)];
    }

    /**
     * What a payment of `$toman` asked as `$amount` of a currency at `$rate` (Toman per unit) is worth: the amount at the
     * rate, rounded down to whole Toman, never more than the Toman — as Money keeps it ("300000.00").
     *
     * @return numeric-string
     */
    public static function worthAt(string $toman, string $amount, string $rate): string
    {
        $toman = Money::normalize($toman);
        $worth = Money::normalize(bcmul($amount, $rate, 0));

        return Money::compare($worth, $toman) < 0 ? $worth : $toman;
    }
}
