<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentMethods;

/**
 * The way to pay picked cannot take this amount now: it is outside the method's bounds, or none of a card method's cards
 * has room for it today (their daily caps) — or it cannot take this customer at all: its gateway's payer is a Telegram
 * account, which they do not have; it is switched off, or asks an older account, and they are not on its allow list; or
 * support put them on its block list (blocked(): the bot says so in a popup of its own). Nothing was paid; the customer
 * picks another way.
 */
final class MethodUnavailableException extends DomainRuleException
{
    /** Whether support put the customer on the method's block list (Services\MethodAccess). */
    private bool $blocked = false;

    /** The customer is on the method's block list: never offered it (Services\MethodAccess). */
    public static function blocked(PaymentMethod $method): self
    {
        $refusal = new self(sprintf('«%s» برای حساب شما فعال نیست؛ روش دیگری انتخاب کنید یا به پشتیبانی پیام دهید.', $method->label));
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

    /** The amount is outside what the method is offered for. */
    public static function outOfBounds(PaymentMethod $method): self
    {
        return new self(sprintf('«%s» %s؛ روش دیگری انتخاب کنید.', $method->label, PaymentMethods::boundsInWords($method)));
    }

    /** Every card of the method took what it may today (or none is switched on). */
    public static function noCard(PaymentMethod $method): self
    {
        return new self(sprintf('«%s» امروز برای این مبلغ در دسترس نیست؛ روش دیگری انتخاب کنید.', $method->label));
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
}
