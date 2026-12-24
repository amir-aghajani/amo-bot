<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\Models\Plan;
use App\Support\Input;
use App\Support\Money;
use App\Support\Unit;
use App\Support\Validation;

/**
 * `expected_gb_price`: the price per GB a client showed whoever orders a «پرداخت به ازای مصرف» plan. One written before
 * those plans reads such a plan as free, with no quota and no end — no price, no traffic, no term —, so it orders none
 * until it sends what the wallet will pay a GB; nor does one whose plan's price per GB changed since it was read.
 */
final class ShownGbPrice
{
    public const FIELD = 'expected_gb_price';

    /**
     * Refuses an order of a usage plan that did not show its price per GB, or showed another than it is now; a plan by the
     * term asks nothing of it.
     *
     * @param array<string, mixed> $input
     * @param string $unseen Why, in the words of who orders, when it sent none: the price per GB in its `%s`
     * @param string $changed … when it is another now: the price now in its `%s`
     * @param \Closure(string): string $words An amount as they read it
     * @throws ValidationException 422 on `expected_gb_price`
     */
    public static function hold(Plan $plan, array $input, string $unseen, string $changed, \Closure $words): void
    {
        if (!$plan->isUsage()) {
            return;
        }
        $now = $plan->gbPrice() ?? '0';
        $sent = $input[self::FIELD] ?? null;
        if ($sent === null || (is_string($sent) && trim($sent) === '')) {
            throw ValidationException::on(self::FIELD, sprintf($unseen, $words($now)));
        }
        $shown = Input::amountOf($sent, Unit::Toman) ?? throw ValidationException::on(self::FIELD, Validation::notWholeToman('قیمت نمایش‌داده‌شده هر گیگابایت (expected_gb_price)'));
        if (Money::compare($shown, $now) !== 0) {
            throw ValidationException::on(self::FIELD, sprintf($changed, $words($now)));
        }
    }
}
