<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Stars;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Ruled;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Contracts\OwnRate;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Support\Converter;
use App\Modules\Rates\Support\Decimal;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Services\BotLifecycle;
use App\Support\Input;
use App\Support\Persian;

/**
 * Telegram Stars, paid in the shop's own bot: no gateway company and no key — the bot asks for the Stars itself, and they
 * are its owner's (a reseller's bot earns for the reseller). An order is asked in whole Stars (currency()), rounded up, at
 * a rate no market gives: what Telegram pays a bot's owner for a Star in US dollars — the method's one setting, `star_usd` —
 * at the shop's dollar rate («نرخ ارز»). While that is not usable the method has no rate, and is not offered.
 */
final class StarsDriver implements GatewayDriver, OwnRate
{
    /** What Telegram pays a bot's owner for a Star, in dollars, and what the setting may be: outside it is a mistyped one. */
    public const STAR_USD = '0.013';
    public const STAR_USD_MIN = '0.001';
    public const STAR_USD_MAX = '0.1';

    /** Decimals the setting may have. */
    private const PLACES = 6;

    /** @param \Closure(): ExchangeRates $rates Asked for as a rate is: they are made of what the shop's gateways are part of */
    public function __construct(
        private readonly BotApi $api,
        private readonly BotLifecycle $bot,
        private readonly \Closure $rates,
        private readonly Encrypter $encrypter,
    ) {}

    public function key(): string
    {
        return StarsGateway::key();
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: $this->key(),
            label: 'ستاره‌های تلگرام (Telegram Stars)',
            description: 'پرداخت با ستاره تلگرام در ربات خود فروشگاه: مشتری لینک پرداخت را باز می‌کند، ستاره‌ها را در خود تلگرام می‌پردازد و سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. ستاره‌ها به موجودی همین ربات می‌رسد. درگاه، توکن یا کلید جدایی لازم نیست؛ فقط «دلار آمریکا» باید در «نرخ ارز» روشن باشد.',
            form: new Form($this->key(), [
                new Ruled(
                    new Text(
                        'star_usd',
                        'star_usd',
                        self::STAR_USD,
                        label: 'ارزش هر ستاره به دلار',
                        max: 10,
                        required: true,
                        pattern: '/^\d{1,2}(?:\.\d{1,' . self::PLACES . '})?$/D',
                        mismatch: 'ارزش هر ستاره را به دلار و با عدد بنویسید، مثل 0.013.',
                        normalize: static fn(string $typed): string => Input::numberOf($typed),
                        spec: new FieldSpec('ارزش هر ستاره به دلار', hint: 'پولی که تلگرام هنگام برداشت برای هر ستاره به صاحب ربات می‌دهد: الان 0.013 دلار (هر ۱۰۰۰ ستاره ۱۳ دلار). تومان هر سفارش با این عدد و نرخ «دلار آمریکا» در «نرخ ارز» به ستاره تبدیل و به بالا گرد می‌شود. عدد کمتر یعنی ستاره بیشتر از مشتری؛ فقط اگر تلگرام این ارزش را عوض کرد یا می‌خواهید کارمزد برداشت را هم حساب کنید تغییرش دهید.', placeholder: self::STAR_USD, ltr: true),
                    ),
                    static fn(array $values): ?string => self::value($values['star_usd'] ?? null) === null
                        ? sprintf('ارزش هر ستاره باید بین %s و %s دلار باشد.', self::STAR_USD_MIN, self::STAR_USD_MAX)
                        : null,
                ),
            ]),
            notes: [
                "در \u{2068}@BotFather\u{2069} یا جای دیگری چیزی تنظیم نمی‌شود؛ همین که ربات فروشگاه کار کند کافی است",
                'ستاره‌هایی که در ربات یک فروشگاه پرداخت می‌شود مال صاحب همان ربات است: ستاره‌های ربات هر نماینده به حساب تلگرام خود او می‌رسد، نه به فروشگاه اصلی',
                'تومان هر سفارش به نرخ «دلار آمریکا» در «نرخ ارز» و ارزشی که اینجا برای هر ستاره می‌نویسید به ستاره تبدیل و به بالا گرد می‌شود. اگر «دلار آمریکا» روشن نباشد یا نرخ تازه نداشته باشد، این روش به مشتری نشان داده نمی‌شود',
                "تلگرام پول ستاره‌ها را از راه \u{2068}Fragment\u{2069} و با رمزارز می‌دهد: از ۱۰۰۰ ستاره به بالا، و هر ستاره شاید تا ۲۱ روز پس از دریافتش قابل برداشت نباشد. گزارش شده که \u{2068}Fragment\u{2069} احراز هویت می‌خواهد و شماره ایران را نمی‌پذیرد؛ پیش از آنکه روی این روش حساب کنید، مطمئن شوید می‌توانید برداشت کنید",
                'پولی که فروشگاه بابت یک سفارش برمی‌گرداند به کیف پول مشتری در فروشگاه می‌رود، نه به صورت ستاره',
                'هر لینک پرداخت ۶۰ دقیقه باز است و تعداد ستاره‌اش در این مدت عوض نمی‌شود؛ بعد از آن، یا وقتی سفارش بسته شده باشد، ربات پرداخت را پیش از جابه‌جا شدن ستاره‌ها رد می‌کند',
                "تلگرام می‌خواهد خریدار پیش از پرداخت شرایط فروشگاه را بپذیرد؛ برای همین، صورتحساب و صفحه دکمه پرداخت (در ربات و اپلیکیشن فروشگاه) می‌گویند که پرداخت یعنی پذیرش این شرایط، و دستور \u{200E}/terms ربات آن را نشان می‌دهد. متن «شرایط فروشگاه» را در «متن‌های ربات» ببینید و با شرایط خودتان کامل کنید",
                'لینک پرداخت را هر کسی با حساب تلگرام می‌تواند بپردازد و سفارش برای مشتری خودش تحویل می‌شود',
                'اگر ربات فروشگاه را با ربات دیگری عوض کنید، نتیجه پرداخت‌های باز ربات قبلی دیگر پرسیده نمی‌شود؛ توکن تازه برای همان ربات اشکالی ندارد',
                "بخش \u{2068}Topics\u{2069} را در گفتگوی خصوصی ربات روشن نکنید: تلگرام از ستاره‌های چنین رباتی ۱۵ درصد کم می‌کند و پرداخت ممکن است برای بررسی شما نگه داشته شود",
                "برای ربات برنامه همکاری در فروش تلگرام (\u{2068}Affiliate Program\u{2069}) راه نیندازید: ممکن است پورسانت معرف از ستاره‌های هر پرداخت کم شود و پرداختی که کمتر از مبلغ سفارش ثبت شده باشد، تحویل نمی‌شود و برای بررسی شما می‌ماند",
                'اگر خریدار پول ستاره‌هایش را از اپل یا گوگل پس بگیرد، تلگرام همان ستاره‌ها را از موجودی ربات کم می‌کند؛ حتی پس از تحویل سرویس، و بدون اینکه فروشگاه خبردار شود. موجودی و تراکنش‌های ستاره ربات را در تلگرام مرتب ببینید و سرویس چنین سفارشی را غیرفعال کنید',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** What a Star is counted as: the owner's to look at when Telegram changes it. */
    public function summary(array $settings): string
    {
        return sprintf('هر ستاره %s دلار به نرخ «نرخ ارز»', Persian::decimal(self::starUsd($settings)));
    }

    /** Telegram Stars, the only unit a bot may sell in. */
    public function currency(array $settings): Currency
    {
        return Currency::XTR;
    }

    /** Toman a Star: its dollars at the shop's dollar rate; null while that is not usable. */
    public function ownRate(array $settings): ?string
    {
        $dollar = ($this->rates)()->paymentRate(Currency::USD);
        if ($dollar === null) {
            return null;
        }
        $star = self::starUsd($settings);

        return Decimal::round(bcmul($dollar, $star, Decimal::places($dollar) + Decimal::places($star)), Converter::RATE_SCALE);
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new StarsGateway($this->api, $this->bot, $this->encrypter);
    }

    /**
     * The dollars a Star is counted as; Telegram's own for a kept one its form would refuse.
     *
     * @param array<string, mixed> $settings
     * @return numeric-string
     */
    private static function starUsd(array $settings): string
    {
        return self::value($settings['star_usd'] ?? null) ?? self::STAR_USD;
    }

    /** @return numeric-string|null The value within its bounds, in one form; null for anything else */
    private static function value(mixed $dollars): ?string
    {
        $value = is_string($dollars) ? Decimal::of($dollars) : null;
        if ($value === null) {
            return null;
        }
        $value = Decimal::numeric($value);

        return bccomp($value, self::STAR_USD_MIN, self::PLACES) >= 0 && bccomp($value, self::STAR_USD_MAX, self::PLACES) <= 0 ? $value : null;
    }
}
