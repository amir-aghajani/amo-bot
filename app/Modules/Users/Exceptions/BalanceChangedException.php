<?php

declare(strict_types=1);

namespace App\Modules\Users\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A wallet changed by hand from a page that showed another balance than it has now (`expected_balance`,
 * Services\UserActions::adjustWallet()): a 409 on it naming the balance now, nothing written — what the change leaves, a
 * debt it may be, is not what the admin was shown.
 */
final class BalanceChangedException extends DomainRuleException
{
    /** %s: the balance now. */
    public const MESSAGE = 'موجودی این کاربر از وقتی صفحه را دیدید عوض شده و الان %s است؛ چیزی ثبت نشد. دوباره نگاه کنید و اگر هنوز می‌خواهید، ثبت کنید.';

    /** @param string $balance As the admin reads it (Messages::balance()) */
    public function __construct(string $balance)
    {
        parent::__construct(sprintf(self::MESSAGE, $balance));
    }

    public function status(): int
    {
        return 409;
    }

    protected function field(): string
    {
        return 'expected_balance';
    }
}
