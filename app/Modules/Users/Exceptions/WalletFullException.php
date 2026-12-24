<?php

declare(strict_types=1);

namespace App\Modules\Users\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A credit that would take a wallet past the most it can hold (WalletService::BALANCE_MAX): nothing is written. Read by
 * support who credits it or approves its top-up, and by the customer who sends it money or redeems a code.
 */
final class WalletFullException extends DomainRuleException
{
    public const MESSAGE = 'با این مبلغ، موجودی کیف پول از سقف ممکن آن بیشتر می‌شود؛ چیزی اضافه نشد.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
