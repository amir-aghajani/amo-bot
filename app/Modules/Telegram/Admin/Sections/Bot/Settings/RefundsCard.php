<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Settings;

use App\Modules\Subscriptions\Enums\RefundBasis;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Settings\FieldDef;
use App\Support\Money;

/**
 * «بازگشت وجه» (`refunds`, under «کیف پول», as the panel's second card there): what support's delete of a service offers
 * to give back to the customer's wallet — the share of what was paid for its current period that is left by the shop's
 * rule (the less of the traffic and the time left, or one of them alone), less a fee of so many percent. Support sees
 * the amount with its breakdown before the delete and may give back less, more up to what was paid, or nothing.
 */
final class RefundsCard extends BotCard
{
    public const ID = 'bsb';

    public const TITLE = '🔙 بازگشت وجه';

    private const BASIS = 'refund_basis';
    private const FEE = 'refund_fee_percent';

    protected function group(): string
    {
        return 'refunds';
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
        return [...parent::path(), Fmt::bare(WalletCard::TITLE)];
    }

    protected function parent(): string
    {
        return WalletCard::ID;
    }

    protected function intro(): string
    {
        return 'وقتی پشتیبانی سرویسی را حذف می‌کند (در پنل، در «⚙️ مدیریت» ربات یا روی کارت مشتری در گروه گزارش‌ها)، می‌تواند بخشی از آنچه مشتری برای دوره فعلی آن پرداخته به کیف پولش برگرداند. مبلغ پیشنهادی با این قاعده حساب می‌شود و پشتیبانی پیش از حذف آن را با جزئیاتش می‌بیند و می‌تواند تغییرش دهد یا چیزی برنگرداند.';
    }

    protected function fields(): array
    {
        $rules = [];
        foreach (RefundBasis::cases() as $basis) {
            $rules[$basis->value] = $basis->label();
        }

        return $this->described([
            FieldDef::choice(self::BASIS, 'مبنای محاسبه', $rules, 'سهمی از مبلغ پرداخت‌شده که برمی‌گردد. «کمتر حجم و زمان باقی‌مانده»: اگر مشتری از یکی بیشتر مصرف کرده باشد، همان حساب می‌شود؛ سرویس با حجم نامحدود یا بدون پایان فقط با آن دیگری حساب می‌شود. «فقط زمان باقی‌مانده»: هر چقدر هم حجم مصرف شده باشد. «فقط حجم باقی‌مانده»: هر چقدر هم زمان گذشته باشد. با «فقط زمان» یا «فقط حجم»، سرویسی که آن را ندارد (بدون پایان، یا با حجم نامحدود) چیزی پس نمی‌گیرد.'),
            FieldDef::number(self::FEE, 'کسر کارمزد', 'درصد', 'این درصد از مبلغ محاسبه‌شده کم می‌شود؛ ۰ یعنی بدون کارمزد.'),
        ]);
    }

    protected function notes(): array
    {
        return [
            'پرداخت دوره فعلی: مبلغ سفارش‌های خرید، تمدید و حجم، زمان و کاربر اضافه همین سرویس از شروع دوره فعلی‌اش که صاحب فعلی‌اش (از آخرین انتقال سرویس به او) پرداخته، منهای کش‌بک و شارژ کیف پولی که با هدیه همان سفارش‌ها گرفته. هر سفارش به اندازه باقی‌مانده آنچه خودش آورده حساب می‌شود؛ زمان و حجمی که بدون پرداخت اضافه شده (هدیه پشتیبانی، جایزه) آخر از همه مصرف‌شده حساب می‌شود و پولی برنمی‌گرداند.',
            'سرویس هدیه یا رایگان، سرویسی که با لینک اضافه شده یا از ربات دیگر منتقل شده، و سرویس تمام‌شده (زمانش گذشته یا حجمش تمام شده) چیزی برنمی‌گرداند.',
            'سرویس رایگان و کد تخفیفی که همراه خرید هدیه داده شده، با حذف سرویس پس گرفته نمی‌شود و برای مشتری می‌ماند.',
            'مبلغ به تومان کامل به پایین گرد می‌شود، همان لحظه حذف به کیف پول مشتری می‌رود، در تاریخچه کیف پولش ثبت می‌شود و در خبر حذف به او گفته می‌شود. سفارشی که بخشی از آن این‌طور برگشته، دیگر کامل بازپرداخت نمی‌شود.',
        ];
    }

    protected function shows(FieldDef $field, mixed $value): ?string
    {
        return $field->name === self::FEE && (int) $value === 0 ? 'بدون کارمزد' : null;
    }

    protected function explain(FieldDef $field, array $values): ?string
    {
        if ($field->name === self::BASIS) {
            return match (RefundBasis::tryFrom((string) ($values[self::BASIS] ?? ''))) {
                RefundBasis::Both => 'مثلا با نصف حجم و دو سوم زمان باقی‌مانده، نصف پرداخت دوره فعلی برمی‌گردد.',
                RefundBasis::Time => 'مثلا با یک سوم زمان باقی‌مانده، یک سوم پرداخت دوره فعلی برمی‌گردد، هر چقدر هم حجم مانده باشد.',
                RefundBasis::Traffic => 'مثلا با یک چهارم حجم باقی‌مانده، یک چهارم پرداخت دوره فعلی برمی‌گردد، هر چقدر هم زمان مانده باشد.',
                null => null,
            };
        }
        if ($field->name !== self::FEE) {
            return null;
        }
        $fee = (int) ($values[self::FEE] ?? 0);

        return $fee === 0
            ? 'بدون کارمزد؛ همه مبلغ محاسبه‌شده برمی‌گردد.'
            : Fmt::percent($fee) . ' از مبلغ محاسبه‌شده کم می‌شود؛ مثلا از ' . Money::format(100_000) . '، ' . Money::format(1_000 * (100 - $fee)) . ' برمی‌گردد.';
    }
}
