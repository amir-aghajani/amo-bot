<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use App\Core\Scheduling\ShopWork;

/**
 * A long work on the whole shop (ShopWork) that may not start now: another one runs — `running` — or, `running` null, a
 * run of the scheduler that did not end in time. Its words say which. A 503: it goes once that ends.
 */
final class ShopBusyException extends DomainRuleException
{
    public const SCHEDULER = 'کارهای زمان‌بندی‌شده هنوز در حال اجرا هستند؛ یک دقیقه دیگر دوباره امتحان کنید.';

    public function __construct(public readonly ?ShopWork $running)
    {
        parent::__construct($running?->busy() ?? self::SCHEDULER);
    }

    public function status(): int
    {
        return 503;
    }
}
