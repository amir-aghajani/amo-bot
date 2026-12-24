<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts;

use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * «📊 گزارش هدیه‌ها» (the panel's tab of it): in a span of days, how many orders were given a gift, what they brought and
 * what the gifts cost, by where; the traffic, days and devices given; then each offer with how often each of its gifts went
 * and its share of the offer's orders, as many offers a page as it has room for. Gifts given up on, waiting for support,
 * are said first with the way to them. Nothing here is written: the panel's own report route, read.
 *
 * Actions: `r` (range), `page` (n).
 */
final class GiftReportScreen extends BaseScreen
{
    public const ID = 'gor';

    public const TITLE = Icons::DASHBOARD . ' گزارش هدیه‌ها';

    /** The spans, by the API's name for each. */
    private const RANGES = ['7' => '۷ روز', '30' => '۳۰ روز', '90' => '۹۰ روز', 'all' => 'همه زمان‌ها'];

    /** Offers a page at most: each is a paragraph of its own. */
    private const PER_PAGE = 5;

    /** The characters a page's offers may take, beside the figures over them and the help under them. */
    private const ROOM = 2600;

    /** The most gifts of an offer told one by one: as many as one holds, those it held before counted in a line. */
    private const GIFTS_MOST = 20;

    /** How a gift of each mode went to an order. */
    private const WENT = ['all' => 'داده شد', 'choice' => 'انتخاب شد', 'random' => 'در قرعه درآمد'];

    private const HELP = "• سفارش‌های هدیه‌دار: سفارش‌هایی که در این بازه دست‌کم یک هدیه گرفتند؛ هر سفارش یک بار شمرده می‌شود. هدیه پس‌گرفته‌شده یا داده‌نشده حساب نمی‌شود.\n"
        . "• فروش: مبلغ همین سفارش‌ها، منهای آنچه به مشتری برگشته است.\n"
        . '• هزینه: آنچه قیمتی دارد: شارژ کیف پول، سرویس رایگان به قیمت پلنش، و تخفیفی که با کدها واقعا گرفته شد. زمان، حجم و کاربر اضافه مبلغی ندارند.';

    public function show(Admin $admin, array $args): View
    {
        $state = $admin->state(self::ID);
        $range = isset(self::RANGES[(string) ($state['range'] ?? '')]) ? (string) $state['range'] : '30';
        $report = Json::part($admin->api->get(Gifts::ENDPOINT . '/report', ['range' => $range]), 'report');
        $offers = array_map(self::offer(...), Json::rows($report, 'offers'));
        $pages = Gifts::pages(array_map(mb_strlen(...), $offers), self::ROOM, self::PER_PAGE);
        $page = min(max(1, (int) ($state['page'] ?? 1)), count($pages));

        $view = View::make(self::TITLE, ...Marketing::in(Marketing::PURCHASE_GIFTS));
        $chips = [];
        foreach (self::RANGES as $value => $label) {
            $chips[] = Button::to(($range === (string) $value ? Words::CHIP : '') . $label, self::ID, 'r', (string) $value);
        }
        $failed = (int) ($report['failed'] ?? 0);
        if ($failed > 0) {
            $view->line('⚠️ ' . Fmt::number($failed) . ' هدیه داده نشد؛ برایشان «دوباره بده» را بزنید.')->line()
                ->row(Button::to('🆘 دیدن آن‌ها', GivenGiftsScreen::ID, 'st', 'failed')->primary());
        }
        $view->card(array_filter([
            'بازه' => Fmt::e(self::RANGES[$range]) . ($range === 'all' ? '' : ' گذشته'),
            'سفارش‌های هدیه‌دار' => Fmt::number((int) ($report['orders'] ?? 0)),
            'فروش این سفارش‌ها' => Fmt::money($report['sales'] ?? 0),
            'هزینه هدیه‌ها' => Fmt::money($report['cost'] ?? 0) . self::cost($report),
            'حجم، زمان و کاربر هدیه' => self::terms($report),
        ], is_string(...)));

        if ($offers === []) {
            $view->line()->line($range === 'all' ? 'هنوز هدیه‌ای داده نشده است.' : 'در این بازه هدیه‌ای داده نشد.');
        }
        foreach ($pages[$page - 1] ?? [] as $place) {
            $view->line()->line($offers[$place]);
        }

        return $view->grid(4, ...$chips)
            ->pager($page, count($pages), self::ID, 'page')
            ->row(Button::to(GivenGiftsScreen::TITLE, GivenGiftsScreen::ID, 'all'))
            ->help(Fmt::e(self::HELP))
            ->back(GiftOffersScreen::ID)->refresh(self::ID);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        if ($action === 'r' && isset(self::RANGES[$args[0] ?? ''])) {
            $admin->remember(self::ID, ['range' => $args[0], 'page' => 1]);
        }
        if ($action === 'page') {
            $admin->remember(self::ID, ['page' => self::page($args)]);
        }

        return $this->show($admin, []);
    }

    /**
     * An offer's paragraph (HTML): its name — «حذف‌شده» said of one gone —, how it gives, its orders, sales and cost, then a
     * line a gift with how often it went, and its share of the offer's orders beside others.
     *
     * @param array<string, mixed> $offer
     */
    private static function offer(array $offer): string
    {
        $mode = GiftMode::tryFrom((string) ($offer['mode'] ?? '')) ?? GiftMode::All;
        $cost = (string) ($offer['cost'] ?? '0');
        $gifts = Json::rows($offer, 'items');

        $lines = [
            '<b>' . Fmt::e(Fmt::name((string) ($offer['name'] ?? ''))) . (($offer['offer_id'] ?? null) === null ? ' (حذف‌شده)' : '') . '</b>',
            Fmt::e($mode->label()) . ' · ' . Fmt::number((int) ($offer['orders'] ?? 0)) . ' سفارش · فروش ' . Fmt::money($offer['sales'] ?? 0) . ((float) $cost > 0 ? ' · هزینه ' . Fmt::money($cost) : ''),
        ];
        foreach (array_slice($gifts, 0, self::GIFTS_MOST) as $gift) {
            $lines[] = '• ' . Fmt::e(Fmt::cut((string) ($gift['words'] ?? ''))) . (($gift['item_id'] ?? null) === null ? ' (برداشته‌شده)' : '') . ': '
                . Fmt::number((int) ($gift['given'] ?? 0)) . ' بار ' . self::WENT[$mode->value]
                . (count($gifts) > 1 ? ' (در ' . Fmt::percent((float) ($gift['share'] ?? 0)) . ' سفارش‌ها)' : '');
        }
        if (count($gifts) > self::GIFTS_MOST) {
            $lines[] = 'و ' . Fmt::number(count($gifts) - self::GIFTS_MOST) . ' مورد دیگر.';
        }

        return implode("\n", $lines);
    }

    /**
     * What the cost is made of, where it is of more than nothing: « (کیف پول … · سرویس …)».
     *
     * @param array<string, mixed> $report
     */
    private static function cost(array $report): string
    {
        $parts = [];
        foreach (['wallet_cost' => 'کیف پول', 'service_cost' => 'سرویس', 'code_cost' => 'کد تخفیف'] as $key => $label) {
            $amount = (string) ($report[$key] ?? '0');
            if ((float) $amount > 0) {
                $parts[] = $label . ' ' . Fmt::money($amount);
            }
        }

        return $parts === [] ? '' : ' (' . implode(' · ', $parts) . ')';
    }

    /**
     * The traffic, days and devices given: «۱۲ گیگابایت، ۹ روز، ۱ کاربر»; null for none.
     *
     * @param array<string, mixed> $report
     */
    private static function terms(array $report): ?string
    {
        $parts = [];
        foreach (['traffic_gb' => 'گیگابایت', 'days' => 'روز', 'devices' => 'کاربر'] as $key => $unit) {
            $amount = (float) ($report[$key] ?? 0);
            if ($amount > 0) {
                $parts[] = Fmt::digits(str_replace('.', '٫', Marketing::trim(number_format($amount, 2, '.', '')))) . ' ' . $unit;
            }
        }

        return $parts === [] ? null : implode('، ', $parts);
    }
}
