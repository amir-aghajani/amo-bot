<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Sales;

use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\View;

/**
 * «🧾 همه برداشت‌ها» of a service the wallet pays as it is used (the panel's service dialog's whole charges history,
 * GET /subscriptions/{id}/usage-charges): every wallet charge, newest first, a page of the API's at a time — each its
 * moment, the traffic it charged for, the Toman, the price per GB it was charged at, the agent's traffic it drew in an
 * agent's shop and the month's usage order that gathered it —, and there, among them, what was drawn from the agent's
 * traffic alone, said as that (poolOnly()). Read only; its way back is the service.
 *
 * Actions: `show` (service id, page).
 */
final class UsageChargesScreen extends BaseScreen
{
    public const ID = 'sbc';

    public const TITLE = '🧾 همه برداشت‌ها';

    /** What a charge of the agent's traffic alone is called: nothing of it is the customer's. */
    public const POOL = 'برداشت از حجم نمایندگی';

    public function show(Admin $admin, array $args): View
    {
        $id = self::id($args);
        $page = self::page($args, 1);
        $answer = $admin->api->get("/subscriptions/{$id}/usage-charges", ['page' => $page]);
        $charges = Json::rows($answer, 'charges');
        $meta = Json::part($answer, 'meta');
        $pages = max(1, (int) ($meta['last_page'] ?? 1));
        $service = SubscriptionScreen::service($admin, $id);

        $view = View::make(self::TITLE, ...Sales::under(Sales::SERVICES, SubscriptionScreen::name($service)))
            ->total((int) ($meta['total'] ?? count($charges)), 'برداشت');
        if ($charges === []) {
            $view->line()->line('هنوز هزینه‌ای از کیف پول مشتری برای این سرویس برداشته نشده است.');
        }
        foreach ($charges as $charge) {
            $view->line(self::line($charge));
        }

        return $view->pager(min($page, $pages), $pages, self::ID, Nav::SHOW, $id)
            ->help('هر برداشت: زمانش، حجمی که هزینه‌اش برداشته شد، مبلغ و قیمت هر گیگابایت در آن لحظه' . ($admin->seat->shop()->isMain() ? '' : '، و حجمی که از حجم نمایندگی کم شد. «' . self::POOL . '» یعنی فقط از حجم نمایندگی کم شده و از کیف پول مشتری چیزی برداشته نشده') . '. برداشت‌های هر ماه مشتری بعد از تمام شدن ماه یک سفارش «پرداخت به ازای مصرف» می‌شوند؛ شماره آن سفارش کنار برداشت می‌آید.')
            ->back(SubscriptionScreen::ID, Nav::SHOW, $id);
    }

    /**
     * One charge as a line (HTML): «▫️ ۲۱ آذر، ۱۱:۵۵ · ۳ گیگابایت · ۱۵٬۰۰۰ تومان (۵٬۰۰۰ تومان هر گیگابایت)», the agent's
     * traffic it drew and its usage order beside the price; one of the agent's traffic alone (poolOnly()) says what it
     * drew, and that the wallet paid nothing.
     *
     * @param array<string, mixed> $charge
     */
    public static function line(array $charge): string
    {
        $pool = (int) ($charge['pool_bytes'] ?? 0);
        if (self::poolOnly($charge)) {
            return '▫️ ' . Fmt::date(Json::text($charge, 'created_at'), true) . ' · ' . self::POOL . ': ' . Fmt::bytes($pool) . ' <i>(از کیف پول مشتری چیزی برداشته نشد)</i>';
        }
        $order = is_int($charge['order_id'] ?? null) ? $charge['order_id'] : null;

        return '▫️ ' . Fmt::date(Json::text($charge, 'created_at'), true) . ' · ' . Fmt::bytes((int) ($charge['bytes'] ?? 0)) . ' · ' . Fmt::money(Json::text($charge, 'amount'))
            . ' <i>(' . Fmt::money(Json::text($charge, 'gb_price')) . ' هر گیگابایت' . ($pool > 0 ? '؛ ' . Fmt::bytes($pool) . ' از حجم نمایندگی' : '') . ($order === null ? '' : '؛ سفارش ' . Fmt::id($order)) . ')</i>';
    }

    /**
     * Whether a charge took from the agent's traffic alone (`bytes` 0, `pool_bytes` above it): what its service used that
     * came to no Toman yet, given as the agent's traffic ran out — no charge to the customer.
     *
     * @param array<string, mixed> $charge
     */
    private static function poolOnly(array $charge): bool
    {
        return (int) ($charge['bytes'] ?? 0) === 0 && (int) ($charge['pool_bytes'] ?? 0) > 0;
    }
}
