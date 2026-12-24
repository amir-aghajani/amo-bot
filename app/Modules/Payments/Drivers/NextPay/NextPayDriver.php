<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\NextPay;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Drivers\InToman;
use App\Modules\Payments\Enums\GatewayKind;
use GuzzleHttp\ClientInterface;

/**
 * NextPay (nextpay.org): online payment with any Shetab bank card through Shaparak — the customer pays on the bank's
 * page and is sent back to the shop. Its one setting: the gateway's 36-character key (`api_key`), kept encrypted. It has
 * no test service.
 */
final class NextPayDriver implements GatewayDriver
{
    use InToman;

    public function __construct(private readonly ClientInterface $http) {}

    public function key(): string
    {
        return NextPayGateway::key();
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: $this->key(),
            label: 'نکست‌پی',
            description: 'پرداخت آنلاین با هر کارت بانکی عضو شتاب از درگاه نکست‌پی: مشتری در صفحه بانک پرداخت می‌کند، به فروشگاه برمی‌گردد و سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. کلید مجوزدهی درگاه را از پنل نکست‌پی بردارید؛ درگاه باید از نوع «وب سرویس مستقیم» باشد.',
            form: new Form($this->key(), [
                new Secret(
                    'api_key',
                    'api_key',
                    '',
                    pattern: '/^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$/D',
                    mismatch: "کلید مجوزدهی ۳۶ کاراکتر است، مثل \u{2068}xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx\u{2069}؛ آن را همان‌طور که پنل نکست‌پی نشان می‌دهد کپی کنید.",
                    missing: 'کلید مجوزدهی درگاه نکست‌پی را وارد کنید.',
                    spec: new FieldSpec('کلید مجوزدهی', hint: "کلید ۳۶ کاراکتری درگاه (\u{2068}api_key\u{2069}) در پنل نکست‌پی. فقط فروشگاه آن را دارد و رمزنگاری‌شده نگه داشته می‌شود.", placeholder: 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx', ltr: true),
                ),
            ]),
            notes: [
                'درگاه را در پنل نکست‌پی برای دامنه آدرس سایت فروشگاه بسازید: مشتری پس از پرداخت به همین آدرس برمی‌گردد',
                'نکست‌پی پولی را که فروشگاه تا ۱۰ دقیقه پس از پرداخت تایید نکند به پرداخت‌کننده برمی‌گرداند. فروشگاه پرداخت را همان لحظه بازگشت مشتری تایید می‌کند؛ اگر مشتری برنگردد، کار «بررسی پرداخت‌های آنلاین» در «زمان‌بندی کارها» نتیجه را از نکست‌پی می‌پرسد: تا کمی بیش از ۱۰ دقیقه پس از بسته شدن صفحه پرداخت با «فاصله پرسیدن، صفحه پرداخت باز» و بعد از آن با «فاصله پرسیدن، صفحه بسته». برای این‌که پرداخت پیش از برگشت پول تایید شود، اولی و فاصله اجرای همین کار را چند دقیقه یا کمتر نگه دارید',
                'کارمزد هر پرداخت را نکست‌پی برمی‌دارد؛ اگر در پنل نکست‌پی کارمزد را بر عهده پرداخت‌کننده گذاشته باشید، مشتری آن را جدا از مبلغ سفارش می‌پردازد و سفارش با همان قیمت خودش تحویل می‌شود',
                'هر صفحه پرداخت ۲۰ دقیقه نگه داشته می‌شود؛ بعد از آن مشتری پرداخت را دوباره شروع می‌کند',
                'نکست‌پی از هر پرداخت‌کننده در هر روز تا ۱۰۰ میلیون تومان می‌پذیرد',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** None: its only setting is the key, which no screen shows, and it has no test service. */
    public function summary(array $settings): ?string
    {
        return null;
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new NextPayGateway(is_string($settings['api_key'] ?? null) ? $settings['api_key'] : '', $this->http);
    }
}
