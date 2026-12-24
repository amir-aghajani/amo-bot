<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * A request sent again under its Idempotency-Key whose first try was cut short where nobody can say whether it was done (a
 * panel that did not answer, a process that died): not done again, so a person looks first. Another go takes a key of its
 * own — the form opened anew. A 409.
 */
final class RequestUnsureException extends DomainRuleException
{
    public const MESSAGE = 'درخواست قبلی نیمه‌کاره ماند و معلوم نیست انجام شده یا نه؛ برای همین تکرار نشد. اول نتیجه را بررسی کنید؛ اگر انجام نشده بود، فرم را ببندید و از نو بفرستید.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function status(): int
    {
        return 409;
    }
}
