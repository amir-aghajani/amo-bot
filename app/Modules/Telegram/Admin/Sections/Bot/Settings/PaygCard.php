<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Settings;

use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Telegram\Admin\Sections\Owner\Payments\Methods;
use App\Modules\Telegram\Admin\Sections\Owner\Payments\PaymentMethodsScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Settings\FieldDef;
use App\Modules\Telegram\Admin\Ui\View;

/**
 * «پرداخت به ازای مصرف» (`payg`): whether the shop sells its usage plans — off, none is offered, the services sold going
 * on being charged, as while the wallet that pays for them is off (said over the card) —; the balance at or below which
 * such a service is switched off on its panel; the least the wallet is charged at a time; the low-balance reminder (in
 * GB its balance still pays for, 0 none); and the days a service switched off for the balance is kept before it is
 * deleted (0 kept) — all shown while it is off too, as the panel's card shows them: the services sold go on being charged
 * by them.
 */
final class PaygCard extends BotCard
{
    public const ID = 'bsu';

    public const TITLE = '📊 پرداخت به ازای مصرف';

    protected function group(): string
    {
        return 'payg';
    }

    protected function screen(): string
    {
        return self::ID;
    }

    protected function title(): string
    {
        return self::TITLE;
    }

    protected function intro(): string
    {
        return 'پلن «پرداخت به ازای مصرف» سقف حجم و تاریخ پایان ندارد: مصرف سرویس (به‌طور پیش‌فرض هر دقیقه) از پنل خوانده و هزینه‌اش با «قیمت هر گیگابایت» پلن از کیف پول مشتری برداشته می‌شود. وقتی موجودی کیف پول به حد خاموش شدن برسد، سرویس روی پنل خاموش می‌شود (حذف نمی‌شود) و بعد از شارژ کیف پول خودکار روشن می‌شود. قیمت پلن یک بار، به عنوان «هزینه ساخت»، پرداخت می‌شود.';
    }

    protected function fields(): array
    {
        return $this->described([
            FieldDef::toggle('payg_enabled', 'فروش پلن‌های پرداخت به ازای مصرف', 'روشن: این پلن‌ها در ربات، مینی‌اپ و وب‌سایت فروخته می‌شوند. خاموش: به مشتری تازه پیشنهاد نمی‌شوند، ولی سرویس‌هایی که قبلا ساخته شده‌اند مثل قبل کار می‌کنند و هزینه مصرفشان برداشته می‌شود.'),
            FieldDef::money('payg_stop_balance', 'موجودی خاموش شدن سرویس', 'وقتی موجودی کیف پول مشتری (با اعتبار نماینده) به این مبلغ یا کمتر برسد، سرویس روی پنل خاموش می‌شود؛ حذف نمی‌شود و بعد از شارژ دوباره روشن می‌شود. ۰ یعنی وقتی موجودی تمام شود.')
                ->example('۰'),
            FieldDef::money('payg_least_charge', 'کمترین مبلغ هر برداشت', 'هزینه مصرف جمع می‌شود تا به این مبلغ برسد و یک‌جا از کیف پول برداشته شود (یا یک روز از برداشت قبلی بگذرد)؛ سرویس خاموش‌شده هم بعد از شارژی روشن می‌شود که موجودی را دست‌کم این‌قدر بالاتر از موجودی خاموش شدن ببرد.')
                ->example('۱۰۰۰'),
            FieldDef::number('payg_warn_gb', 'یادآوری کم شدن موجودی', 'گیگابایت', 'وقتی موجودی کیف پول فقط هزینه همین تعداد گیگابایت دیگر را بدهد، یک بار به مشتری یادآوری می‌شود (دوباره بعد از شارژ)؛ ۰ یعنی بدون یادآوری.')
                ->example('۱'),
            FieldDef::number('payg_delete_after_days', 'حذف سرویس خاموش‌شده', 'روز', 'سرویسی که این تعداد روز به‌خاطر موجودی خاموش بماند، از پنل و فروشگاه حذف می‌شود و مشتری خبردار می‌شود؛ ۰ یعنی هیچ‌وقت، تا شارژ کیف پول می‌ماند.')
                ->example('۳۰'),
        ]);
    }

    protected function warnings(Admin $admin, array $values): array
    {
        return self::walletMissing($admin, $values) ? [ServerSelector::USAGE_WALLET_OFF] : [];
    }

    /** While the plans are on sale and the wallet that pays for them is off: the way to switch it on. */
    protected function extra(View $view, Admin $admin, array $values): void
    {
        if (self::walletMissing($admin, $values)) {
            $view->row(Button::to(PaymentMethodsScreen::TITLE, PaymentMethodsScreen::ID)->primary());
        }
    }

    /** @param array<string, mixed> $values */
    private static function walletMissing(Admin $admin, array $values): bool
    {
        return Json::on($values, 'payg_enabled') && Methods::walletOff($admin);
    }

    protected function notes(): array
    {
        return [
            'پلن این نوع را در «فروشگاه › پلن‌ها» با «نوع پلن: پرداخت به ازای مصرف» بسازید؛ فقط روی سروری فروخته می‌شود که پنلش سرویس را خاموش و روشن کند و پکیج نفروشد.',
            'هزینه مصرف بین دو بار خواندن از پنل بعدا برداشته می‌شود و ممکن است موجودی کیف پول را کمی منفی کند؛ این بدهی از شارژ بعدی کم می‌شود. مشتری بدهکار تا بدهی‌اش را نپردازد سرویس «پرداخت به ازای مصرف» تازه نمی‌خرد.',
            'در فروشگاه نماینده، مصرف این سرویس‌ها از حجم نمایندگی هم کم می‌شود؛ وقتی حجم نمایندگی تمام شود، سرویس‌ها تا خرید حجم نمایندگی خاموش می‌مانند.',
            'هزینه‌های مصرف هر مشتری در پایان هر ماه یک سفارش «پرداخت به ازای مصرف» می‌شود و مثل خرید با کیف پول در کش‌بک، سطح وفاداری و قرعه‌کشی حساب می‌شود. این سفارش بازپرداخت نمی‌شود.',
            'تمدید، خرید اضافه و انتقال سرویس برای این سرویس‌ها نیست؛ مشتری هر وقت بخواهد خودش سرویس را حذف می‌کند. فاصله خواندن مصرف را مالک فروشگاه در «تنظیمات پنل › زمان‌بندی کارها» تعیین می‌کند.',
        ];
    }
}
