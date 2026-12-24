<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Rates;

use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Sections\Panel\Access;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Settings\FieldDef;
use App\Modules\Telegram\Admin\Ui\Settings\SettingsScreen;
use App\Modules\Telegram\Admin\Ui\Settings\SettingsSource;
use App\Support\Text;

/**
 * The numbers every rate of «نرخ ارز» is judged by (the panel's page's global settings): the step Toman prices in a
 * currency are rounded up to, how far the rate moves before prices follow, how long a rate is used, how far a new rate
 * may jump before it is held for the owner, how close two sources must be for a first rate to stand alone. Each saved
 * alone (PATCH /rates/settings), the server's checks answering it — a threshold not below the spike bound, a rate's
 * life shorter than twice the task's interval.
 */
final class RateNumbersScreen extends SettingsScreen
{
    public const ID = 'fxn';

    public const TITLE = '⚙️ قاعده‌های نرخ';

    /** The percents, said as such on the card. */
    private const PERCENTS = ['threshold', 'spike', 'agreement'];

    public function allows(AdminSeat $seat): bool
    {
        return Access::main($seat);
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
        return Rates::under();
    }

    protected function parent(): string
    {
        return RatesScreen::ID;
    }

    protected function intro(): string
    {
        return 'این عددها برای همه ارزها یکی است.';
    }

    protected function fields(): array
    {
        return [
            FieldDef::choice('rounding_step', 'گرد کردن قیمت تومانی', [1 => 'بدون گرد کردن (۱ تومان)', 100 => '۱۰۰ تومان', 1000 => '۱٬۰۰۰ تومان', 10000 => '۱۰٬۰۰۰ تومان'], 'قیمت تومانی پلنی که به ارز دیگری قیمت دارد، رو به بالا تا مضربی از این عدد گرد می‌شود. قیمت خرید اضافه و سرویس دلخواه همیشه فقط به تومان کامل گرد می‌شود.'),
            FieldDef::text('threshold', 'آستانه تغییر قیمت', 'قیمت‌ها وقتی به نرخ تازه می‌روند که نرخ منبع دست‌کم این‌قدر درصد از «نرخ قیمت‌ها» فاصله بگیرد، تا با هر تغییر کوچک عوض نشوند؛ ۰ یعنی با هر تغییر.')->example('۱')->limits('از ۰ تا ۵۰ درصد، کمتر از حد جهش'),
            FieldDef::number('max_age_hours', 'حداکثر عمر نرخ', 'ساعت', 'نرخی که این مدت از خواندنش گذشته باشد قدیمی است: هر چه به آن ارز قیمت دارد فروخته نمی‌شود تا نرخ تازه برسد. دست‌کم دو برابر فاصله اجرای «به‌روزرسانی نرخ ارز» در «زمان‌بندی کارها». نرخ دستی هیچ‌وقت قدیمی نمی‌شود.')->example('۶')->limits('از ۱ تا ۷۲ ساعت'),
            FieldDef::text('spike', 'حد جهش نرخ', 'نرخ تازه‌ای که بیشتر از این درصد با نرخ پذیرفته‌شده فاصله دارد، به کار نمی‌رود و برای تایید شما نگه داشته می‌شود؛ تا آن را نپذیرید یا نرخ برگردد، نرخ قبلی به کار می‌رود.')->example('۲۰')->limits('از ۱ تا ۱۰۰ درصد'),
            FieldDef::text('agreement', 'توافق منبع‌ها برای اولین نرخ', 'اولین نرخ یک ارز وقتی خودش پذیرفته می‌شود که دو منبع آن را با کمتر از این درصد فاصله بگویند؛ وگرنه منتظر تایید شما می‌ماند.')->example('۳')->limits('از ۰٫۱ تا ۲۰ درصد'),
        ];
    }

    protected function shows(FieldDef $field, mixed $value): ?string
    {
        return in_array($field->name, self::PERCENTS, true) ? Rates::percent($value) : null;
    }

    protected function source(): SettingsSource
    {
        return new class implements SettingsSource {
            public function load(Admin $admin): array
            {
                return Json::part(Rates::read($admin), 'settings');
            }

            public function save(Admin $admin, array $values, string $field, mixed $value): array
            {
                // A percent typed with its sign («۱٫۵٪») is the number beside it («۱٪۵» is no 15).
                return Json::part(Rates::save($admin, [$field => is_string($value) ? trim(preg_replace('/^[٪%]|[٪%]\z/u', '', trim(Text::undirected($value))) ?? '') : $value]), 'settings');
            }
        };
    }
}
