<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Rates;

use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Catalog\CatalogFmt;
use App\Modules\Telegram\Admin\Sections\Panel\Access;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;

/**
 * «📈 نرخ ارز» (the panel's page of it; the owner's, in the main shop — one set of rates for the whole installation):
 * what waits for the owner first — a new rate held back past the spike bound, a first rate waiting, a rate too old —,
 * the global numbers every rate is judged by, then each currency of the catalog a button — its chip by where its rate
 * stands, its name and the rate its prices come to Toman at, or its state — to its own screen (RateCurrencyScreen: its
 * rates, «پذیرفتن», how its rate is made), the global numbers' card (RateNumbersScreen), the sources (RateSourcesScreen),
 * and «دریافت دوباره»: every currency read from its sources now, as the task does (a reading at it already is said).
 *
 * Actions: `rf` (read the rates again now).
 */
final class RatesScreen extends BaseScreen
{
    public const ID = 'fx';

    public function allows(AdminSeat $seat): bool
    {
        return Access::main($seat);
    }

    public function show(Admin $admin, array $args): View
    {
        return $this->view($admin, Rates::read($admin));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        if ($action !== 'rf') {
            return $this->show($admin, $args);
        }
        // Each source asked in turn may take a while: the tap is answered first — and so a refusal (a reading at it
        // already) is said over the screen, not in a popup of its own.
        $admin->notice('⏳ نرخ‌ها از منبع‌ها خوانده می‌شوند…');
        try {
            $rates = Json::part($admin->api->post('/rates/refresh'), 'rates');
        } catch (ApiRefusal $refusal) {
            $admin->alert($refusal->lines());

            return $this->show($admin, $args);
        }
        $admin->notice('✅ نرخ‌ها دوباره خوانده شد');

        return $this->view($admin, $rates);
    }

    /** @param array<string, mixed> $rates */
    private function view(Admin $admin, array $rates): View
    {
        $currencies = Json::rows($rates, 'currencies');
        $numbers = Json::part($rates, 'settings');
        $view = View::make(Rates::TITLE, ...CatalogFmt::under());
        foreach ($currencies as $currency) {
            $name = Fmt::e((string) ($currency['name'] ?? ''));
            $line = match ((string) ($currency['status'] ?? '')) {
                'held' => '🟠 نرخ تازه «' . $name . '» از حد جهش گذشته و نگه داشته شده است؛ آن را ببینید و اگر درست است بپذیرید.',
                'waiting' => '🆕 اولین نرخ «' . $name . '» منتظر تایید شماست؛ تا آن را نپذیرید، هر چه به این ارز قیمت دارد فروخته نمی‌شود.',
                'stale' => '🔴 نرخ «' . $name . '» به‌روز نیست؛ تا نرخ تازه نرسد، هر چه به این ارز قیمت دارد فروخته نمی‌شود و روش پرداختی که مبلغش را با این نرخ حساب می‌کند پیشنهاد نمی‌شود.',
                default => null,
            };
            if ($line !== null) {
                $view->line($line);
            }
        }
        $step = (int) ($numbers['rounding_step'] ?? 1);
        $view->card([
            'گرد کردن قیمت تومانی' => $step <= 1 ? 'بدون گرد کردن' : 'رو به بالا تا ' . Fmt::money($step),
            'آستانه تغییر قیمت' => Rates::percent($numbers['threshold'] ?? null),
            'حداکثر عمر نرخ' => Fmt::number((int) ($numbers['max_age_hours'] ?? 0)) . ' ساعت',
            'حد جهش نرخ' => Rates::percent($numbers['spike'] ?? null),
            'توافق منبع‌ها برای اولین نرخ' => Rates::percent($numbers['agreement'] ?? null),
        ]);

        $buttons = [];
        foreach ($currencies as $currency) {
            $status = (string) ($currency['status'] ?? '');
            $rate = Json::text($currency, 'pricing_rate');
            $buttons[] = Button::to(
                Rates::chip($status) . ' ' . (string) ($currency['name'] ?? '') . ' · ' . (($currency['usable'] ?? false) === true && $rate !== null ? Fmt::plain(Currencies::rate($rate)) : (string) ($currency['status_label'] ?? '')),
                RateCurrencyScreen::ID,
                'show',
                (string) ($currency['code'] ?? ''),
            );
        }

        return $view->grid(1, ...$buttons)
            ->row(Button::to('🔄 دریافت دوباره', self::ID, 'rf')->primary())
            ->row(Button::to(RateNumbersScreen::TITLE, RateNumbersScreen::ID), Button::to(RateSourcesScreen::TITLE, RateSourcesScreen::ID))
            ->help('نرخ هر ارز یعنی قیمت یک واحد آن به تومان. هر قیمتی که به آن ارز نوشته شده (پلن‌ها، خرید اضافه، سرویس دلخواه) با «نرخ قیمت‌ها»ی آن به تومان حساب می‌شود؛ روش پرداختی که به آن ارز پول می‌گیرد هم مبلغ را با نرخ آن حساب می‌کند.'
                . "\n\n" . 'نرخ‌ها هر چند دقیقه با کار زمان‌بندی‌شده «به‌روزرسانی نرخ ارز» از منبع‌ها خوانده می‌شوند؛ با «دریافت دوباره» همین حالا خوانده می‌شوند. تا وقتی نرخ ارزی قدیمی یا منتظر تایید باشد، یا خود ارز خاموش باشد، هر چه به آن قیمت دارد فروخته نمی‌شود.'
                . "\n\n" . '🟢 به‌روز · 🟠 نرخ تازه نگه داشته شده (نرخ قبلی هنوز به کار می‌رود) · 🆕 اولین نرخ منتظر تایید · 🔴 قدیمی · ⚪️ بدون نرخ · ⏸ خاموش')
            ->back(CatalogFmt::HUB)
            ->refresh(self::ID);
    }
}
