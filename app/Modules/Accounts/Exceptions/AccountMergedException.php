<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A customer's request that broke because their account was merged into another while it was at work (Http\
 * CustomerAuthMiddleware). What it did before that, if anything, went to the account that stays with the rest, and so did
 * its session: the customer looks there before they ask again. A 409.
 */
final class AccountMergedException extends DomainRuleException
{
    public const MESSAGE = 'حساب شما همین حالا با حساب دیگری یکی شد؛ صفحه را تازه کنید و پیش از تکرار این کار، ببینید انجام شده است یا نه.';

    public function __construct(\Throwable $broke)
    {
        parent::__construct(self::MESSAGE, previous: $broke);
    }

    public function status(): int
    {
        return 409;
    }
}
