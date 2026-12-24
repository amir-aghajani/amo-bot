<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\GiftCodes;

use App\Modules\Rewards\Enums\GiftCodeKind;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerRowsScreen;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerScreen;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Sections\Sales\OrderScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\ListScreen;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Text;

/**
 * One gift code (from the list's kept page, GiftCodeListScreen): its summary card — the code to copy, its state and the
 * day an unused one stops working, what it is worth, its batch, who took it, when and by which order —, the code copied
 * at a tap, links to the customer and the order (whose «⬅️ بازگشت» comes back here), and «🗑 حذف» for one nobody took —
 * asked first, with the panel's words.
 *
 * Actions: `del` (id: asks), `gone` (id: deletes).
 */
final class GiftCodeScreen extends BaseScreen
{
    public const ID = 'gcv';

    public function show(Admin $admin, array $args): View
    {
        $row = ListScreen::keptRow($admin, GiftCodeListScreen::ID, self::id($args));

        return $row === null ? $admin->open(GiftCodeListScreen::ID) : $this->view($admin, $row);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        $row = ListScreen::keptRow($admin, GiftCodeListScreen::ID, $id);
        if ($row === null) {
            return $admin->open(GiftCodeListScreen::ID);
        }
        if ($action === 'del' && ($row['status'] ?? null) !== 'redeemed') {
            return Marketing::deletion($admin, self::ID, $id, 'کد ' . Text::isolated((string) ($row['code'] ?? '')) . ' حذف شود؟', 'این کد دیگر پذیرفته نمی‌شود؛ اگر آن را به کسی داده‌اید، دیگر کار نمی‌کند.');
        }
        if ($action === 'gone') {
            $admin->api->delete("/gift-codes/{$id}");
            $admin->notice('🗑 کد هدیه حذف شد');

            return $admin->open(GiftCodeListScreen::ID);
        }

        return $this->view($admin, $row);
    }

    /** @param array<string, mixed> $row */
    private function view(Admin $admin, array $row): View
    {
        $id = (int) ($row['id'] ?? 0);
        $code = is_string($row['code'] ?? null) ? $row['code'] : '';
        $status = (string) ($row['status'] ?? '');
        $taken = is_string($row['redeemed_at'] ?? null);
        $order = is_array($row['order'] ?? null) ? (int) ($row['order']['id'] ?? 0) : 0;
        $customer = is_array($row['redeemed_by'] ?? null) ? (int) ($row['redeemed_by']['id'] ?? 0) : 0;

        return View::make(Icons::GIFT_CODES . ' کد هدیه ' . Text::isolated($code), ...Marketing::in(Marketing::GIFT_CODES))
            ->card([
                'کد' => Fmt::code($code),
                'وضعیت' => Fmt::e(GiftCodeListScreen::statuses()[$status] ?? $status),
                'معتبر تا' => $status === 'unused' && is_string($row['expires_at'] ?? null) ? Fmt::date($row['expires_at']) : null,
                'ارزش' => Fmt::e(GiftCodeListScreen::worth($row)) . ' · ' . Fmt::e((($row['kind'] ?? null) === 'wallet' ? GiftCodeKind::Wallet : GiftCodeKind::Plan)->label()),
                'سری' => is_string($row['batch'] ?? null) ? Fmt::e($row['batch']) : '',
                'استفاده‌کننده' => $taken ? Fmt::e(Marketing::customer($row['redeemed_by'] ?? null)) : null,
                'زمان استفاده' => $taken ? Fmt::date((string) $row['redeemed_at'], true) : null,
                'سفارش' => $order > 0 ? Fmt::id($order) : null,
            ])
            ->row(Button::copy(Words::copy('کد'), $code))
            ->row(
                $customer > 0 ? $admin->link(Icons::CUSTOMERS . ' مشتری', CustomerScreen::ID, 'show', $customer) : null,
                // The order's «⬅️ بازگشت» comes back here (CustomerRowsScreen::origin()).
                $order > 0 ? $admin->link(Icons::ORDERS . ' سفارش ' . Fmt::id($order), OrderScreen::ID, 'show', $order, ...CustomerRowsScreen::origin($admin, self::ID, $id, OrderScreen::ID, $order)) : null,
            )
            ->row($status !== 'redeemed' ? Button::to(Words::DELETE, self::ID, 'del', $id)->danger() : null)
            ->back(GiftCodeListScreen::ID);
    }
}
