<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\Wheel;

use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerRowsScreen;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerScreen;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Sections\Sales\OrderScreen;
use App\Modules\Telegram\Admin\Sections\Sales\SubscriptionScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\ListScreen;
use App\Modules\Telegram\Admin\Ui\View;

/**
 * One spin (from the list's kept page, WheelSpinsScreen): its summary card — who spun, the slice it landed on, whether
 * the prize was given — and where it went, or why not — and when (the panel's row) —, with links to the customer, the
 * order or the service — whose «⬅️ بازگشت» comes back here.
 */
final class WheelSpinScreen extends BaseScreen
{
    public const ID = 'whx';

    public function show(Admin $admin, array $args): View
    {
        $row = ListScreen::keptRow($admin, WheelSpinsScreen::ID, self::id($args));
        if ($row === null) {
            return $admin->open(WheelSpinsScreen::ID);
        }
        $customer = is_array($row['customer'] ?? null) ? (int) ($row['customer']['id'] ?? 0) : 0;
        $order = is_array($row['order'] ?? null) ? (int) ($row['order']['id'] ?? 0) : 0;
        $service = Json::object($row, 'subscription');
        $state = WheelSpinsScreen::state($row);
        $id = (int) ($row['id'] ?? 0);
        $serviceId = (int) ($service['id'] ?? 0);

        return View::make(Icons::WHEEL . ' چرخش ' . Fmt::id($id), ...[...Marketing::in(Marketing::WHEEL), 'چرخش‌ها'])
            ->card([
                'مشتری' => Fmt::e(Marketing::customer($row['customer'] ?? null)),
                'جایزه' => Fmt::e((string) ($row['label'] ?? '')) . ' · ' . Fmt::e(RewardKind::tryFrom((string) ($row['kind'] ?? ''))?->label() ?? (string) ($row['kind'] ?? '')),
                'نتیجه' => $state['mark'] . ' ' . $state['label'] . (is_string($row['outcome'] ?? null) && $row['outcome'] !== '' ? ' · ' . Fmt::e($row['outcome']) : ''),
                'سفارش' => $order > 0 ? Fmt::id($order) : null,
                'سرویس' => $service !== null ? Fmt::ltr((string) ($service['name'] ?? '')) : null,
                'زمان' => Fmt::date(is_string($row['created_at'] ?? null) ? $row['created_at'] : null, true),
            ])
            ->row(
                $customer > 0 ? $admin->link(Icons::CUSTOMERS . ' مشتری', CustomerScreen::ID, 'show', $customer) : null,
                // The order's and the service's «⬅️ بازگشت» come back here (CustomerRowsScreen::origin()).
                $order > 0 ? $admin->link(Icons::ORDERS . ' سفارش ' . Fmt::id($order), OrderScreen::ID, 'show', $order, ...CustomerRowsScreen::origin($admin, self::ID, $id, OrderScreen::ID, $order)) : null,
                $service !== null ? $admin->link(Icons::SERVICES . ' سرویس', SubscriptionScreen::ID, 'show', $serviceId, ...CustomerRowsScreen::origin($admin, self::ID, $id, SubscriptionScreen::ID, $serviceId)) : null,
            )
            ->row($customer > 0 ? $admin->link(Icons::WHEEL . ' چرخش‌های همین مشتری', WheelSpinsScreen::ID, 'u', $customer) : null)
            ->back(WheelSpinsScreen::ID);
    }
}
