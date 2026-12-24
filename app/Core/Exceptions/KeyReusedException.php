<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * An Idempotency-Key sent again with another request: what the key did — a wallet's line, a ticket's answer, a service's
 * extension — was something else. What the key did stands; another change takes a key of its own. (A customer's
 * order has its own refusal, in their words: Orders\Exceptions\RequestKeyReusedException.) Worded for whoever pressed the button, an admin in
 * the panel among them: a website's developer has the field's name, `idempotency_key`.
 */
final class KeyReusedException extends DomainRuleException
{
    public const MESSAGE = 'این درخواست پیش‌تر با اطلاعات دیگری فرستاده شده بود و این بار انجام نشد. اول نتیجه بار قبل را بررسی کنید؛ اگر این تغییر هم لازم است، فرم را ببندید و از نو بفرستید.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    protected function field(): string
    {
        return 'idempotency_key';
    }
}
