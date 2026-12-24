<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Panel\Website;

use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Settings\FieldDef;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * «ورود با تلگرام» of the website: the switch, the Client ID @BotFather shows for the site (the bot's own id said in the
 * steps) and the Client Secret only the redirect flow needs — typed, never shown back —, with the steps in BotFather
 * folded under it.
 */
final class TelegramLoginScreen extends WebsiteCard
{
    public const ID = 'wst';

    protected function screen(): string
    {
        return self::ID;
    }

    protected function title(): string
    {
        return '✈️ ورود مشتری با تلگرام';
    }

    protected function intro(): string
    {
        $values = $this->drawn();
        $url = is_string($values['url'] ?? null) ? $values['url'] : '';
        $bot = self::part($values, 'telegram')['bot_id'] ?? null;

        return implode("\n", [
            'مشتری با حساب تلگرامش وارد وب‌سایت می‌شود و همان حسابی را می‌بیند که در ربات دارد؛ با همان سرویس‌ها و کیف پول.',
            '',
            "<b>راه‌اندازی در \u{2068}BotFather\u{2069}</b>",
            "۱. در تلگرام \u{2068}@BotFather\u{2069} را باز کنید، ربات فروشگاه را انتخاب کنید و به \u{2068}Bot Settings › Login Widget\u{2069} بروید.",
            ($url === ''
                ? "۲. اول آدرس وب‌سایت را در بخش «🔌 اتصال» ذخیره کنید، بعد همان را در \u{2068}Allowed URLs\u{2069} اضافه کنید"
                : '۲. آدرس وب‌سایت، ' . Fmt::ltr($url) . "، را در \u{2068}Allowed URLs\u{2069} اضافه کنید")
                . '؛ اگر وب‌سایت از روش redirect استفاده می‌کند، آدرس صفحه بازگشت را هم.',
            "۳. \u{2068}Client ID\u{2069} را اینجا وارد کنید؛ برای روش redirect، \u{2068}Client Secret\u{2069} را هم.",
            ...(is_int($bot) ? ['', 'شناسه ربات این فروشگاه: ' . Fmt::code((string) $bot) . " — \u{2068}Client ID\u{2069} معمولا همین است، ولی عددی را بنویسید که \u{2068}BotFather\u{2069} نشان می‌دهد."] : []),
        ]);
    }

    protected function fields(): array
    {
        return [
            FieldDef::toggle('telegram_login', 'ورود با تلگرام', "خاموش که باشد، وب‌سایت ورود با تلگرام را نمی‌پذیرد. برای روشن کردنش \u{2068}Client ID\u{2069} لازم است."),
            FieldDef::text('telegram_client_id', "\u{2068}Client ID\u{2069}", "عددی که \u{2068}@BotFather\u{2069} در \u{2068}Bot Settings › Login Widget\u{2069} نشان می‌دهد.")->nullable()->example('1234567890'),
            FieldDef::secret(WebsiteSource::SECRET, "\u{2068}Client Secret\u{2069}", 'فقط روش redirect به آن نیاز دارد؛ روش popup بدون آن کار می‌کند. ' . Words::SECRET_READ)->nullable(),
        ];
    }

    protected function shows(FieldDef $field, mixed $value): ?string
    {
        return $field->name === 'telegram_client_id' ? (is_string($value) && $value !== '' ? Fmt::code($value) : '') : null;
    }
}
