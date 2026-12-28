<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Catalog;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Settings\BotGroupSource;
use App\Modules\Telegram\Admin\Ui\Settings\FieldDef;
use App\Modules\Telegram\Admin\Ui\Settings\PricedInCurrency;
use App\Modules\Telegram\Admin\Ui\Settings\SettingsScreen;
use App\Modules\Telegram\Admin\Ui\Settings\SettingsSource;
use App\Modules\Telegram\Admin\Ui\View;

/**
 * «تنظیمات سرویس دلخواه» (the bot settings' `custom_services` group, the main shop's alone, reached from «🛠 سرویس
 * دلخواه» alone): the switch on the card, and the panel's three parts each a screen of its own — each quantity's bounds
 * and the amounts offered as buttons, the devices of a built service and the servers it is built on, ticked among the
 * shop's; the tiers (CustomTiersScreen) and the calculator (CustomCalculatorScreen) beside them. «ارز قیمت» (`custom_currency`): the tiers' currency, picked among the
 * catalog's — one whose rate is not usable said why, never picked —; a change empties both quantities' tiers in the same
 * save, asked first while there are any (the server refuses a price sent as it was written in the other currency).
 *
 * Actions besides SettingsScreen's: `c` on «ارز قیمت» (its choice n: asks first while tiers would be emptied), `cury`
 * (code).
 */
final class CustomSettingsScreen extends SettingsScreen
{
    use PricedInCurrency;

    public const ID = 'css';

    public const TITLE = Icons::SETTINGS . ' تنظیمات سرویس دلخواه';

    /**
     * @var array<string, string> The shop's servers by id, to tick: read with each request
     */
    private array $servers = [];

    /** «ارز قیمت»: the currency the tiers' prices are written in. */
    public const CURRENCY = 'custom_currency';

    public function __construct(private readonly BotSettingsScreen $settings) {}

    public function allows(AdminSeat $seat): bool
    {
        return CustomServicesScreen::opens($seat);
    }

    public function show(Admin $admin, array $args): View
    {
        $this->servers($admin);

        return parent::show($admin, $args);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $this->servers($admin);
        $field = $this->named($args);
        if ($field?->name === self::CURRENCY && in_array($action, ['e', 'c'], true)) {
            // Picked its own way: a change empties the tiers in the same save.
            $this->here = $admin;
            $values = $this->source()->load($admin);
            if ($action === 'c' && isset($args[1]) && ctype_digit($args[1])) {
                return $this->repriced($admin, $values, (string) (array_keys($field->options)[(int) $args[1]] ?? ''));
            }
            $this->focus($admin, $field);

            return $this->currencyPicker($admin, $field, CustomPricing::currency($values));
        }

        return parent::act($admin, $action, $args);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $this->servers($admin);

        return parent::input($admin, $action, $args, $answer);
    }

    protected function screen(): string
    {
        return self::ID;
    }

    protected function title(): string
    {
        return self::TITLE;
    }

    protected function path(): array
    {
        return CatalogFmt::under(Fmt::bare(CustomServicesScreen::TITLE));
    }

    /** The panel's parts of the card: the traffic, the days, the servers and devices. */
    protected function parts(): array
    {
        return [
            [CustomPricing::QUANTITIES['traffic']['title'], ['custom_traffic_min', 'custom_traffic_max', 'custom_traffic_options']],
            [CustomPricing::QUANTITIES['days']['title'], ['custom_days_min', 'custom_days_max', 'custom_days_options']],
            [Icons::SERVERS . ' سرور و کاربر', ['custom_devices', 'custom_servers']],
        ];
    }

    protected function parent(): string
    {
        return CustomServicesScreen::ID;
    }

    protected function intro(): string
    {
        return 'مشتری حجم و مدت سرویسش را خودش انتخاب می‌کند و قیمت هر کدام با پله‌های قیمت آن حساب می‌شود؛ قیمت حجم و قیمت مدت با هم جمع می‌شوند و تخفیف‌های مشتری از آن کم می‌شود.';
    }

    protected function fields(): array
    {
        $options = static fn(string $examples): string => "دکمه‌هایی که مشتری می‌بیند، مثل «{$examples}»؛ مشتری عدد دیگری بین کمترین و بیشترین را هم می‌نویسد. خالی یعنی مشتری عدد را خودش می‌نویسد.";

        return [
            FieldDef::toggle('custom_enabled', 'سرویس دلخواه فعال باشد', 'روشن که باشد، در ربات زیر پلن‌ها دکمه «ساخت سرویس دلخواه» می‌آید و وب‌سایت هم آن را می‌فروشد — تا وقتی هر دو قیمت پله دارند و یکی از سرورهای انتخاب‌شده مشتری تازه می‌گیرد.'),
            FieldDef::number('custom_traffic_min', 'کمترین حجم', 'گیگابایت', 'کمترین گیگابایتی که مشتری می‌سازد؛ هیچ‌وقت کمتر از شروع اولین پله نیست.')->limits('از ۱ تا ۱۰٬۰۰۰ گیگابایت')->example('۱'),
            FieldDef::number('custom_traffic_max', 'بیشترین حجم', 'گیگابایت', 'بیشترین گیگابایتی که مشتری می‌سازد.')->limits('تا ۱۰٬۰۰۰ گیگابایت، نه کمتر از کمترین')->example('۵۰۰'),
            FieldDef::list('custom_traffic_options', 'حجم‌های پیشنهادی', 'گیگابایت', $options('۱۰ ۵۰ ۱۰۰'))->nullable()->limits('حداکثر ۸ دکمه'),
            FieldDef::number('custom_days_min', 'کمترین زمان', 'روز', 'کمترین روزی که مشتری می‌سازد؛ هیچ‌وقت کمتر از شروع اولین پله نیست.')->limits('از ۱ تا ۳۶۵ روز')->example('۱'),
            FieldDef::number('custom_days_max', 'بیشترین زمان', 'روز', 'بیشترین روزی که مشتری می‌سازد.')->limits('تا ۳۶۵ روز، نه کمتر از کمترین')->example('۹۰'),
            FieldDef::list('custom_days_options', 'زمان‌های پیشنهادی', 'روز', $options('۳۰ ۶۰ ۹۰'))->nullable()->limits('حداکثر ۸ دکمه'),
            FieldDef::number('custom_devices', 'تعداد کاربر هم‌زمان', 'کاربر', '۰ یعنی نامحدود.')->limits('از ۰ تا ۱۰۰')->example('۲'),
            FieldDef::multi('custom_servers', 'سرورها', $this->servers, 'مشتری روی یکی از این سرورها سرویس می‌سازد؛ سروری که الان نمی‌فروشد (خاموش، پر، یا بدون لینک اشتراک یا کانفیگی که باید تحویل دهد) به مشتری نشان داده نمی‌شود. سرویس روی همه اینباندهای قابل فروش سرور ساخته می‌شود.'),
            FieldDef::choice(self::CURRENCY, 'ارز قیمت', Currencies::names(), 'قیمت پله‌ها به این ارز نوشته می‌شود و مشتری به تومان می‌پردازد: قیمت سرویس ساخته‌شده با «نرخ فعلی» ارز حساب و به تومان کامل گرد می‌شود. با تغییر ارز، پله‌های قیمت حجم و مدت پاک می‌شوند تا به ارز تازه بنویسید.'),
        ];
    }

    /** `cury` (code: picked, asked); the card's own else. */
    protected function action(Admin $admin, string $action, array $args, array $values): View
    {
        return $action === 'cury' ? $this->repriced($admin, $values, (string) ($args[0] ?? ''), $args) : parent::action($admin, $action, $args, $values);
    }

    /** Both quantities' tiers. */
    private function unpriced(array $values): array
    {
        return array_replace($values, ['custom_traffic_tiers' => [], 'custom_days_tiers' => []]);
    }

    private function isPriced(array $values): bool
    {
        return CustomPricing::tiers($values, 'traffic') !== [] || CustomPricing::tiers($values, 'days') !== [];
    }

    private function repricing(Currency $now, Currency $to): array
    {
        return ['سرویس دلخواه', 'پله‌های قیمت حجم و مدت به ' . $now->title() . ' نوشته شده‌اند و پاک می‌شوند تا آن‌ها را به ' . $to->title() . ' بنویسید؛ تا آن موقع سرویس دلخواه فروخته نمی‌شود.'];
    }

    protected function source(): SettingsSource
    {
        return new BotGroupSource('custom_services', $this->settings);
    }

    protected function extra(View $view, Admin $admin, array $values): void
    {
        $view->row(...CustomTiersScreen::buttons(self::ID))
            ->row(Button::to(CustomCalculatorScreen::TITLE, CustomCalculatorScreen::ID, Nav::SHOW, self::ID));
    }

    /**
     * The shop's servers to tick, each marked when it cannot sell now — but those whose panel sells fixed packages
     * (`sells_packages`) or holds no traffic limit (`no_quota`): nothing is built on one, and the settings refuse it.
     */
    private function servers(Admin $admin): void
    {
        $this->servers = [];
        foreach (PlanEditScreen::options($admin)['servers'] as $server) {
            if (($server['sells_packages'] ?? false) === true || ($server['no_quota'] ?? false) === true) {
                continue;
            }
            $this->servers[(string) $server['id']] = (string) $server['name'] . (is_string($server['unsellable_reason'] ?? null) ? ' (الان نمی‌فروشد)' : '');
        }
    }
}
