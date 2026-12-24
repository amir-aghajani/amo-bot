<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * A request that met others on the same rows at the same moment and gave way to them every time it was tried (a deadlock
 * that outlived its tries is answered so too: Core\Http\ErrorHandler). The transaction it was turned away in wrote
 * nothing; the same request a moment later goes through. A 409.
 */
final class RequestCrossedException extends DomainRuleException
{
    public const MESSAGE = 'این درخواست با درخواست دیگری هم‌زمان شد و کامل نشد؛ چند لحظه دیگر دوباره امتحان کنید.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function status(): int
    {
        return 409;
    }
}
