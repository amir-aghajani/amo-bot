<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * The gifts an order would get are no longer those its checkout showed — an offer ended, changed or was used up in that
 * moment (Services\OrderGifts::keep()): nothing is ordered; the checkout is shown again as it is now.
 */
final class GiftsChangedException extends DomainRuleException
{
    public const CHANGED = 'هدیه‌های این سفارش عوض شده است؛ دوباره ببینید و ادامه دهید.';

    public function __construct()
    {
        parent::__construct(self::CHANGED);
    }

    public function status(): int
    {
        return 409;
    }

    protected function field(): string
    {
        return 'expected_gifts';
    }
}
