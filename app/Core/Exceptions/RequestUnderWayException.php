<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * A request sent again under its Idempotency-Key while the first is still at work: nothing is known of it yet, and the
 * second does nothing. The same request a little later is answered by what the first came to. A 409.
 */
final class RequestUnderWayException extends DomainRuleException
{
    public const MESSAGE = 'همین درخواست یک بار فرستاده شده و هنوز در حال انجام است؛ چند ثانیه دیگر دوباره امتحان کنید.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function status(): int
    {
        return 409;
    }
}
