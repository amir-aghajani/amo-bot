<?php

declare(strict_types=1);

namespace App\Modules\Discounts\Services;

use App\Modules\Users\Models\User;

/**
 * Who goes without the shop's customer perks, whatever they buy: one who pays agent prices (User::paysAgentPrices())
 * while «همکارها فقط با قیمت همکاری بخرند» is on (DiscountSettings). Withheld: sales, loyalty tiers, discount codes,
 * first-purchase prices, gifts, cashback, the lucky wheel and the nightly draw — never their own discount, which is the
 * owner's choice for them. Asked in the current shop.
 */
final class Perks
{
    /** A code typed by one who goes without the perks. */
    public const NO_CODES = 'کد تخفیف برای حساب همکارها فعال نیست.';

    public function __construct(private readonly DiscountSettings $settings) {}

    /** Whether `$user` goes without the customers' perks; never a visitor, who has not signed in (null). */
    public function withheld(?User $user): bool
    {
        return $user !== null && $this->settings->agentsWithoutPerks() && $user->paysAgentPrices();
    }
}
