<?php

declare(strict_types=1);

namespace App\Modules\Users\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A role given or taken on an account whose Telegram account is another than the one it had when it was read (taken off
 * on the website, or come with a merge, in that moment: Services\StaffAccounts::change()): a 409, nothing written — a
 * role goes to a Telegram account, and this is not the one the admin saw.
 */
final class AccountChangedException extends DomainRuleException
{
    public const MESSAGE = 'حساب تلگرام این کاربر همین حالا عوض شد؛ برای همین چیزی تغییر نکرد. صفحه را تازه کنید و اگر هنوز می‌خواهید، دوباره انجام دهید.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function status(): int
    {
        return 409;
    }
}
