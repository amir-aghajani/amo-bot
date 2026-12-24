<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Rates\Enums\Currency;
use App\Support\Prices\PriceStyle;

/**
 * The way to pay picked cannot take this amount now — outside its bounds, no card with room for it today, its currency's
 * rate not usable — or cannot take this customer: no Telegram account, an account too new, a method switched off, or
 * support's block list (blocked(): the bot says so in a popup of its own). Nothing was paid; the customer picks another
 * way.
 */
final class MethodUnavailableException extends DomainRuleException
{
    /** Whether support put the customer on the method's block list (Services\MethodAccess). */
    private bool $blocked = false;

    /** The method whose bounds the amount was outside (outOfBounds()), to word them in full Toman again (kept()). */
    private ?PaymentMethod $bounded = null;

    /** The customer is on the method's block list: never offered it (Services\MethodAccess). */
    public static function blocked(PaymentMethod $method): self
    {
        $refusal = new self(sprintf('«%s» برای حساب شما فعال نیست؛ روش دیگری انتخاب کنید یا به پشتیبانی پیام بدهید.', $method->label));
        $refusal->blocked = true;

        return $refusal;
    }

    /** The method is switched off, and the customer is not on its allow list. */
    public static function off(PaymentMethod $method): self
    {
        return new self(sprintf('«%s» فعلا در دسترس نیست؛ روش دیگری انتخاب کنید.', $method->label));
    }

    /** The method asks an older account than the customer's, and they are not on its allow list. */
    public static function young(PaymentMethod $method): self
    {
        return new self(sprintf('«%s» برای حساب‌های تازه فعال نیست؛ روش دیگری انتخاب کنید.', $method->label));
    }

    /** Whether it is the block list's refusal (blocked()). */
    public function isBlocked(): bool
    {
        return $this->blocked;
    }

    /**
     * The amount is outside what the method is offered for: its bounds in `$style`, else in the style of the customer
     * the work answers (PaymentMethods::boundsInWords()).
     */
    public static function outOfBounds(PaymentMethod $method, ?PriceStyle $style = null): self
    {
        $refusal = new self(self::outOfBoundsWords($method, $style));
        $refusal->bounded = $method;

        return $refusal;
    }

    /**
     * The refusal in full Toman, for what keeps it (the order it cancels: Services\Checkout) — getMessage() is worded for
     * the customer, in their price style.
     */
    public function kept(): string
    {
        return $this->bounded === null ? $this->getMessage() : self::outOfBoundsWords($this->bounded, PriceStyle::canonical());
    }

    /** Every card of the method took what it may today (or none is switched on). */
    public static function noCard(PaymentMethod $method): self
    {
        return new self(sprintf('«%s» امروز برای این مبلغ در دسترس نیست؛ روش دیگری انتخاب کنید.', $method->label));
    }

    /**
     * The method's gateway is asked in `$currency` (NOWPayments' dollars), whose rate is not usable now and which it has
     * no rate of its own for (Services\PaymentMethods::asks()).
     */
    public static function currency(PaymentMethod $method, Currency $currency): self
    {
        return new self(sprintf('«%s» به %s پرداخت می‌شود و نرخ آن فعلا در دسترس نیست؛ روش دیگری انتخاب کنید.', $method->label, $currency->title()));
    }

    /** The method's gateway takes only a payer with a Telegram account (Rialit), and the customer has none. */
    public static function noTelegram(PaymentMethod $method): self
    {
        return new self(sprintf('«%s» فقط با حساب تلگرام پرداخت می‌شود و حساب شما به تلگرام وصل نیست؛ روش دیگری انتخاب کنید.', $method->label));
    }

    protected function field(): string
    {
        return 'method_id';
    }

    private static function outOfBoundsWords(PaymentMethod $method, ?PriceStyle $style): string
    {
        return sprintf('«%s» %s؛ روش دیگری انتخاب کنید.', $method->label, PaymentMethods::boundsInWords($method, $style));
    }
}
