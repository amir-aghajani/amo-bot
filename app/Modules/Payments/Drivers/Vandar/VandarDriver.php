<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Vandar;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Drivers\InToman;
use App\Modules\Payments\Enums\GatewayKind;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Vandar (vandar.io): online payment with any Iranian bank card through Shaparak — the customer pays on the bank's page
 * and is sent back to the shop. Its one setting: the gateway's API key (`api_key`), kept encrypted. Its test key — of a
 * business named «سند باکس» Vandar's support gives — is a key like any other: the shop cannot tell it, so no summary says it.
 */
final class VandarDriver implements GatewayDriver
{
    use InToman;

    public function __construct(
        private readonly ClientInterface $http,
        private readonly LoggerInterface $logger,
    ) {}

    public function key(): string
    {
        return VandarGateway::key();
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: $this->key(),
            label: 'وندار',
            description: "پرداخت آنلاین با هر کارت بانکی از درگاه شاپرکی وندار: مشتری در صفحه بانک پرداخت می‌کند، به فروشگاه برمی‌گردد و سفارش پس از تایید وندار، بدون رسید و بدون بررسی شما تحویل می‌شود. کلید \u{2068}API\u{2069} درگاه را از داشبورد وندار (بخش درگاه پرداخت، جزییات درگاه) بردارید؛ دامنه‌ای که درگاه برای آن ثبت شده باید همان دامنه آدرس سایت فروشگاه باشد.",
            form: new Form($this->key(), [
                new Secret(
                    'api_key',
                    'api_key',
                    '',
                    pattern: '/^[\x21-\x7e]{8,255}$/D',
                    mismatch: "کلید \u{2068}API\u{2069} را همان‌طور که داشبورد وندار نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.",
                    missing: "کلید \u{2068}API\u{2069} درگاه وندار را وارد کنید.",
                    spec: new FieldSpec('کلید API', hint: 'کلید درگاه در داشبورد وندار، بخش درگاه پرداخت. فقط فروشگاه آن را دارد و رمزنگاری‌شده نگه داشته می‌شود.', ltr: true),
                ),
            ]),
            notes: [
                "آدرس سایت فروشگاه باید روی دامنه‌ای باشد که در تنظیمات درگاه وندار ثبت کرده‌اید (با همان \u{2068}https\u{2069} یا \u{2068}http\u{2069}): مشتری به آن برمی‌گردد و صفحه بانک فقط از آن باز می‌شود",
                'مشتری از صفحه کوتاهی روی آدرس فروشگاه با دکمه «ورود به درگاه پرداخت» به بانک می‌رود؛ وندار صفحه پرداخت را فقط برای کسی باز می‌کند که از دامنه درگاه آمده باشد',
                "اگر تنظیمات درگاه وندار \u{2068}IP\u{2069} سرور را می‌خواهد، \u{2068}IP\u{2069} خروجی سرور فروشگاه را آنجا ثبت کنید؛ آن را از پشتیبانی هاست بپرسید",
                'وندار پولی را که فروشگاه تا حدود ۲۰ دقیقه تایید نکند به مشتری برمی‌گرداند. فروشگاه پرداخت را همان لحظه بازگشت مشتری تایید می‌کند؛ اگر مشتری برنگردد، کار «بررسی پرداخت‌های آنلاین» در «زمان‌بندی کارها» نتیجه را از وندار می‌پرسد: تا ۴۲ دقیقه پس از ساخته شدن پرداخت با «فاصله پرسیدن، صفحه پرداخت باز» و بعد از آن با «فاصله پرسیدن، صفحه بسته». برای این‌که پرداخت پیش از برگشت پول تایید شود، اولی و فاصله اجرای همین کار را چند دقیقه یا کمتر نگه دارید',
                'هر صفحه پرداخت ۲۰ دقیقه نگه داشته می‌شود؛ مشتری‌ای که از صفحه بانک برگشته یا دیر رسیده، پرداخت را دوباره شروع می‌کند و صفحه تازه‌ای می‌گیرد، چون صفحه بانک وندار ممکن است فقط یک بار باز شود',
                'کارمزد هر پرداخت را وندار برمی‌دارد؛ اگر در تنظیمات درگاه وندار کارمزد را بر عهده مشتری گذاشته باشید، مبلغی که مشتری در صفحه بانک می‌پردازد کمی بیشتر از مبلغ سفارش است',
                'کمترین مبلغ هر پرداخت ۱۰۰ تومان است؛ بیشترین مبلغ هر پرداخت و سقف روزانه را سطح کسب‌وکار شما در وندار تعیین می‌کند',
                'برای آزمودن پیش از تایید درگاه، از پشتیبانی وندار کلید آزمایشی (کسب‌وکار «سند باکس») بخواهید و بعد کلید اصلی را جای آن بگذارید؛ پرداخت آزمایشی سفارش را واقعا تحویل می‌دهد',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** None: the key no screen shows, and a test key is not told from a live one. */
    public function summary(array $settings): ?string
    {
        return null;
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new VandarGateway(is_string($settings['api_key'] ?? null) ? $settings['api_key'] : '', $this->http, $this->logger);
    }
}
