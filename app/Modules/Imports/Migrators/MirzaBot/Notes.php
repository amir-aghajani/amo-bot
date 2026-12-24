<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

use App\Modules\Imports\Records\ImportedPanel;
use App\Modules\Imports\Staging\Staged;
use App\Support\Persian;
use App\Support\Text;

/**
 * What the owner is told alike of any bot of MirzaBot's line beside its customers (Census): its agents' prices, payments
 * still awaiting approval, its panels — links that went through the bot, 3x-ui on its old login, certificates the bot
 * never checked — and the refunds it left pending.
 */
final class Notes
{
    /** What stays behind of the panels' prices of the extras (Catalog::$extrasLeft): what the shop's one price list cannot keep. */
    public const EXTRAS_LEFT = 'قیمت‌های حجم و زمان اضافه پنل‌ها که قیمت فروشگاه نشد (پنل‌هایی با قیمت‌های متفاوت، یا قیمت جدای نماینده‌ها)';

    public const SENIOR_PRICES = 'قیمت‌های جدای «نماینده پیشرفته» منتقل نمی‌شود: هر پلن اینجا یک قیمت نمایندگی دارد، همان قیمت «نماینده عادی» و اگر نبود، پیشرفته.';
    private const AWAITING_PAYMENTS = '%s پرداخت در ربات قبلی هنوز منتظر تایید است؛ اول آن‌ها را آنجا تایید کنید و بعد پشتیبان تازه بگیرید، وگرنه این مبلغ‌ها به کیف پول آن مشتری‌ها نمی‌رسد.';
    private const LINKS_THROUGH_BOT = 'لینک اشتراک مشتری‌های پنل %s از دامنه ربات قبلی می‌گذشت؛ با خاموش شدن آن ربات این لینک‌ها کار نمی‌کنند و مشتری‌ها باید لینک تازه را از این ربات بگیرند.';
    private const OLD_THREE_XUI = "پنل %s با روش قدیمی (نام کاربری و رمز) به ربات قبلی وصل بود؛ کانکتور \u{2068}3X-UI\u{2069} این فروشگاه نسخه 3 به بعد را می‌خواهد و سرویس‌های پنل قدیمی‌تر منتقل نمی‌شوند.";
    private const UNCHECKED_TLS = 'ربات قبلی گواهی TLS پنل‌ها را بررسی نمی‌کرد، ولی این فروشگاه بررسی می‌کند: پنلی با گواهی خودامضا یا منقضی به‌عنوان سرور تازه اضافه نمی‌شود؛ آن را در «سرورها» با «بررسی گواهی TLS» خاموش اضافه کنید و همان را برایش انتخاب کنید.';
    private const HIDDIFY_CLOCK = "ربات قبلی ساعت سرور پنل %s را نگه نمی‌داشت؛ سرور تازه با «ساعت سرور پنل» تهران (نصب معمولی) اضافه می‌شود. اگر پنل با \u{2068}Docker\u{2069} یا برای روسیه یا چین نصب شده، بعد از انتقال آن را در تنظیمات پیشرفته سرور عوض کنید تا پایان سرویس‌ها درست خوانده شود.";
    private const NX_VERSION = "پنل %s با نوع «\u{2068}NX-Panel\u{2069}» اضافه می‌شود: نسخه 0.1.0 یا بالاتر لازم است (پیش از آن نامش \u{2068}Nexora\u{2069} بود) و توکن \u{2068}API\u{2069} آن باید دسترسی \u{2068}users:read\u{2069}، \u{2068}users:write\u{2069} و \u{2068}templates:read\u{2069} را داشته باشد؛ وگرنه اضافه نمی‌شود و دلیلش در گزارش می‌آید.";
    private const ADMIN_KEY_IN_LINKS = "لینک اشتراک مشتری‌های پنل %s در ربات قبلی کلید ادمین پنل (\u{2068}UUID\u{2069}) را در خود داشت: هر کسی که یکی از این لینک‌ها را دارد می‌تواند پنل را مدیریت کند. \u{2068}UUID\u{2069} ادمین را در خود پنل عوض کنید و تازه‌اش را برای سرور آن در «سرورها» بگذارید؛ لینک‌های این فروشگاه آن را در خود ندارند.";
    private const KEYLESS = "پنل %s در ربات قبلی آدرس یا کلید ورود (برای \u{2068}Hiddify\u{2069} کلید \u{2068}UUID\u{2069} ادمین، برای بقیه توکن یا نام کاربری و رمز) نداشت و به‌عنوان سرور تازه اضافه نمی‌شود؛ آن را در «سرورها» خودتان اضافه کنید و همان را برایش انتخاب کنید.";
    private const SUI_VERSION = "پنل %s با نوع «\u{2068}S-UI\u{2069}» اضافه می‌شود: نسخه 1.6.8 یا بالاتر لازم است؛ پنل قدیمی‌تر اضافه نمی‌شود و دلیلش در گزارش می‌آید.";
    private const REFUNDS = '%s درخواست حذف سرویس یا بازگشت وجه در ربات قبلی هنوز بررسی نشده؛ این درخواست‌ها منتقل نمی‌شوند: پیش از انتقال نهایی آن‌ها را آنجا بررسی کنید و بعد پشتیبان تازه بگیرید.';

    /** A request to delete a service (`cancel_service.status`) the bot's admin settled: every other still waits. */
    private const SETTLED = ['accept', 'reject'];

    /**
     * The bot's own payments not in their customers' wallets yet (`$states`, their `payment_Status` in lower case), told
     * when there are any: a reseller bot's (`bottype`) credit the wallets in its files.
     *
     * @param iterable<int, array<string, ?string>> $payments
     * @param list<string> $states
     */
    public static function awaiting(iterable $payments, People $people, array $states): ?string
    {
        $awaiting = 0;
        foreach ($payments as $row) {
            $awaiting += in_array(strtolower(trim((string) ($row['payment_Status'] ?? ''))), $states, true) && $people->reseller($row['bottype'] ?? null) === null ? 1 : 0;
        }

        return $awaiting > 0 ? sprintf(self::AWAITING_PAYMENTS, Persian::number($awaiting)) : null;
    }

    /**
     * The customers' requests the bot's admin had still to settle — to delete a service with its money back
     * (`cancel_service`), and any of the bot's own (`$others`) —, told when there are any: they stay there.
     */
    public static function refunds(Staged $staged, int $others = 0): ?string
    {
        $waiting = $others;
        foreach ($staged->rows('cancel_service') as $row) {
            $waiting += in_array(strtolower(trim((string) ($row['status'] ?? ''))), self::SETTLED, true) ? 0 : 1;
        }

        return $waiting > 0 ? sprintf(self::REFUNDS, Persian::number($waiting)) : null;
    }

    /**
     * The panels' notes: links through the old bot (of panels with services the import would bring), Hiddify links that
     * carried the admin's key (`$adminKey`: LinePanels::adminKeyInLinks()), 3x-ui panels on an admin's login, when a
     * panel would be added over https the certificate check the old bot never made, and of panels that would be added:
     * Hiddify's clock the old bot never kept, and the versions NX-Panel's and S-UI's connectors need; last, those its
     * connector would speak to that cannot be added, the old bot having kept no address or key of them.
     *
     * @param list<string> $throughBot
     * @param list<string> $oldThreeXui
     * @param list<ImportedPanel> $panels
     * @param list<string> $adminKey
     * @return list<string>
     */
    public static function panels(array $throughBot, array $oldThreeXui, array $panels, array $adminKey = []): array
    {
        $withServices = array_map(static fn(ImportedPanel $panel): string => $panel->key, array_filter($panels, static fn(ImportedPanel $panel): bool => $panel->services > 0));
        $throughBot = array_values(array_intersect($throughBot, $withServices));
        $overHttps = array_filter($panels, static fn(ImportedPanel $panel): bool => $panel->addable() && str_starts_with(strtolower((string) $panel->url), 'https://'));
        $added = static fn(string $driver): array => array_values(array_map(static fn(ImportedPanel $panel): string => $panel->key, array_filter($panels, static fn(ImportedPanel $panel): bool => $panel->driver === $driver && $panel->addable())));
        $keyless = array_values(array_map(static fn(ImportedPanel $panel): string => $panel->key, array_filter($panels, static fn(ImportedPanel $panel): bool => $panel->driver !== null && !$panel->addable())));

        return array_values(array_filter([
            $throughBot !== [] ? sprintf(self::LINKS_THROUGH_BOT, self::names($throughBot)) : null,
            $adminKey !== [] ? sprintf(self::ADMIN_KEY_IN_LINKS, self::names($adminKey)) : null,
            $oldThreeXui !== [] ? sprintf(self::OLD_THREE_XUI, self::names($oldThreeXui)) : null,
            $overHttps !== [] ? self::UNCHECKED_TLS : null,
            $added('hiddify') !== [] ? sprintf(self::HIDDIFY_CLOCK, self::names($added('hiddify'))) : null,
            $added('nxpanel') !== [] ? sprintf(self::NX_VERSION, self::names($added('nxpanel'))) : null,
            $added('s-ui') !== [] ? sprintf(self::SUI_VERSION, self::names($added('s-ui'))) : null,
            $keyless !== [] ? sprintf(self::KEYLESS, self::names($keyless)) : null,
        ]));
    }

    /**
     * Panel names in a note, each set apart: «آلمان»، «Rebecca».
     *
     * @param list<string> $names
     */
    public static function names(array $names): string
    {
        return implode('، ', array_map(static fn(string $name): string => '«' . Text::isolated($name) . '»', $names));
    }
}
