<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Support;

use App\Modules\Telegram\Admin\Sections\Customers\Customer;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Support\Money;

/**
 * One invitee (a row of InviteesScreen's page): who, who brought them, what their payments earned that one and when
 * they came, in one card — and their pages, and the others the same referrer brought.
 */
final class InviteeScreen extends KeptRowScreen
{
    public const ID = 'rfiv';

    protected function list(): string
    {
        return InviteesScreen::ID;
    }

    protected function view(Admin $admin, array $row): View
    {
        $user = Json::object($row, 'user');
        $referrer = Json::object($row, 'referrer');
        $earned = Words::figure($row['earned'] ?? null);
        $joined = Json::text($row, 'joined_at');
        $referrerId = is_int($referrer['id'] ?? null) ? $referrer['id'] : 0;
        $view = View::make(ReferralsScreen::INVITEE . ' زیرمجموعه ' . Customer::name($user), ...ReferralsScreen::under(Fmt::bare(ReferralsScreen::INVITEES)))
            ->card([
                'زیرمجموعه' => Words::account($user) . Words::banned($row['status'] ?? null),
                'معرف' => Words::account($referrer),
                'پورسانت برای معرف' => Money::isPositive($earned) ? Fmt::money($earned) : Fmt::NONE,
                'عضویت' => Fmt::date($joined) . ' (' . Words::ago($joined) . ')',
            ]);

        return $view->grid(
            1,
            Links::customer($admin, $user, 'صفحه زیرمجموعه'),
            Links::customer($admin, $referrer, 'صفحه معرف'),
            $referrerId > 0 ? Button::to(ReferralsScreen::INVITEE . ' زیرمجموعه‌های همین معرف', InviteesScreen::ID, 'ref', $referrerId) : null,
        )->back(InviteesScreen::ID);
    }
}
