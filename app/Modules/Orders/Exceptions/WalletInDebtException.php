<?php

declare(strict_types=1);

namespace App\Modules\Orders\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A purchase of a «پرداخت به ازای مصرف» plan by a customer whose wallet is below zero — usage charged after it was
 * used, not paid yet —: refused until a top-up pays the debt (OrderService::openPurchase()). A 422.
 */
final class WalletInDebtException extends DomainRuleException
{
    public const MESSAGE = 'کیف پول شما بدهی دارد؛ اول کیف پول را شارژ کنید تا بدهی صاف شود، بعد سرویس «پرداخت به ازای مصرف» تازه بخرید.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
