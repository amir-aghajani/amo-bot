<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Zibal;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Toggle;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Drivers\InToman;
use App\Modules\Payments\Enums\GatewayKind;
use GuzzleHttp\ClientInterface;

/**
 * Zibal (zibal.ir): online payment with any Iranian bank card — the customer pays on Zibal's page and is sent back to the
 * shop. Its settings: the test switch (`test_mode`: Zibal's public test account, the merchant `zibal`, where no money
 * moves) and, while it is off, the gateway's merchant code (`merchant`), kept encrypted — and kept while the switch is on.
 * A merchant code of `zibal` is the test account too.
 */
final class ZibalDriver implements GatewayDriver
{
    use InToman;

    public function __construct(
        private readonly ClientInterface $http,
        private readonly Encrypter $encrypter,
    ) {}

    public function key(): string
    {
        return ZibalGateway::key();
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: $this->key(),
            label: 'زیبال',
            description: 'پرداخت آنلاین با هر کارت بانکی در درگاه زیبال: مشتری در صفحه زیبال پرداخت می‌کند، به فروشگاه برمی‌گردد و سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. کد مرچنت درگاه را از پنل زیبال بردارید (پس از ساخت درگاه در همان پنل دیده می‌شود)؛ وب‌سایتی که برای درگاه در زیبال ثبت کرده‌اید باید همان دامنه آدرس سایت فروشگاه باشد.',
            form: new Form($this->key(), [
                new Toggle(
                    'test_mode',
                    'test_mode',
                    false,
                    spec: new FieldSpec('حالت آزمایشی', hint: "حساب تست زیبال (مرچنت \u{2068}zibal\u{2069}): پولی جابه‌جا نمی‌شود ولی پرداخت آزمایشی سفارش را واقعا تحویل می‌دهد. فقط برای آزمودن روشنش کنید؛ کد مرچنت درگاه شما، اگر وارد کرده باشید، نگه داشته می‌شود."),
                ),
                new Secret(
                    'merchant',
                    'merchant',
                    '',
                    pattern: '/^[A-Za-z0-9_-]{4,64}$/D',
                    mismatch: "کد مرچنت را همان‌طور که پنل زیبال نشان می‌دهد کپی کنید؛ فقط حروف لاتین، رقم و \u{2068}-\u{2069} یا \u{2068}_\u{2069} دارد، بدون فاصله.",
                    missing: 'کد مرچنت درگاه زیبال را وارد کنید، یا برای آزمودن حالت آزمایشی را روشن کنید.',
                    spec: new FieldSpec('کد مرچنت', hint: 'کد مرچنت درگاه در پنل زیبال، که پس از ساخت درگاه در همان پنل دیده می‌شود. فقط فروشگاه آن را دارد و رمزنگاری‌شده نگه داشته می‌شود.', when: ['test_mode' => ['false']], ltr: true),
                ),
            ]),
            notes: [
                'آدرس سایت فروشگاه باید روی همان دامنه‌ای باشد که برای درگاه در زیبال ثبت شده است: زیبال مشتری را به آن برمی‌گرداند و آدرس بازگشت دیگری را نمی‌پذیرد',
                'مشتری از صفحه کوتاهی روی آدرس فروشگاه با دکمه «ورود به درگاه پرداخت» به زیبال می‌رود؛ زیبال صفحه پرداخت را فقط برای کسی باز می‌کند که از دامنه ثبت‌شده درگاه آمده باشد',
                "اگر درگاه را در پنل زیبال به چند \u{2068}IP\u{2069} مشخص محدود کرده‌اید، \u{2068}IP\u{2069} سرور فروشگاه را هم آنجا اضافه کنید",
                'کارمزد هر پرداخت را زیبال برمی‌دارد؛ مقدار آن را در پنل زیبال ببینید',
                'هر صفحه پرداخت ۱۵ دقیقه نگه داشته می‌شود؛ بعد از آن مشتری پرداخت را دوباره شروع می‌کند',
                'پرداختی که در حالت آزمایشی باز شده، با خاموش شدن حالت آزمایشی بسته می‌شود و دیگر سفارشی را تحویل نمی‌دهد',
                'اگر کد مرچنت را عوض کنید، پرداخت‌هایی که با کد قبلی باز شده‌اند از زیبال پرسیده نمی‌شوند تا کد قبلی را برگردانید، و صفحه آن‌ها دوباره به مشتری نشان داده نمی‌شود (صفحه تازه‌ای باز می‌شود). اگر کد قبلی تا پایان «پرسیدن پس از بسته شدن صفحه» در «زمان‌بندی کارها» برنگردد، این پرداخت‌ها برای بررسی پشتیبانی نگه داشته می‌شوند و گروه گزارش‌ها خبردار می‌شود. بهتر است پیش از عوض کردن کد بگذارید پرداخت‌های باز تمام شوند',
                'کمترین مبلغ هر پرداخت ۱۰۰ تومان و بیشترین ۴۰۰ میلیون تومان است؛ زیبال ممکن است برای درگاه شما سقف کمتری گذاشته باشد',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** «حالت آزمایشی» on Zibal's test account: no real money moves; none otherwise (the code no screen shows). */
    public function summary(array $settings): ?string
    {
        return ZibalGateway::isTest(self::merchant($settings), ($settings['test_mode'] ?? false) === true) ? self::TEST_MODE : null;
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new ZibalGateway(self::merchant($settings), ($settings['test_mode'] ?? false) === true, $this->http, $this->encrypter);
    }

    /** @param array<string, mixed> $settings */
    private static function merchant(array $settings): string
    {
        return is_string($settings['merchant'] ?? null) ? $settings['merchant'] : '';
    }
}
