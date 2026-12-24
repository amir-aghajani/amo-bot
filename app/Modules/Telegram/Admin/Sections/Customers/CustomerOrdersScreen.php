<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Customers;

use App\Modules\Telegram\Admin\Sections\Sales\OrderScreen;
use App\Modules\Telegram\Admin\Sections\Sales\Sales;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;

/**
 * «🛒 سفارش‌ها» of a customer's page: their orders, newest first, each a button — its state, number, what it was for, the
 * plan and the amount — opening the order's screen.
 */
final class CustomerOrdersScreen extends CustomerRowsScreen
{
    public const ID = 'uslo';

    public const TITLE = Icons::ORDERS . ' سفارش‌ها';

    protected function screen(): string
    {
        return self::ID;
    }

    protected function title(): string
    {
        return self::TITLE;
    }

    protected function endpoint(): string
    {
        return '/orders';
    }

    protected function key(): string
    {
        return 'orders';
    }

    protected function noun(): string
    {
        return 'سفارش';
    }

    protected function empty(): string
    {
        return 'هنوز سفارشی ثبت نکرده است. خریدها، تمدیدها و شارژهای این مشتری اینجا می‌آیند.';
    }

    protected function legend(): string
    {
        return implode(' · ', Sales::orderStatuses());
    }

    protected function item(array $row): Button
    {
        return $this->open(
            Sales::mark(Sales::orderStatuses(), $row['status'] ?? '') . ' ' . implode(' · ', array_filter([
                Fmt::id(Customer::int($row, 'id')),
                Sales::orderType($row['type'] ?? ''),
                // The plan cut, so the amount stays whole on the button.
                Json::text($row, 'package_name') === null ? null : Fmt::name(Json::text($row, 'package_name'), 16),
                Fmt::money(Customer::money($row['amount'] ?? null)),
            ])),
            OrderScreen::ID,
            Customer::int($row, 'id'),
        );
    }
}
