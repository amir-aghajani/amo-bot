<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\BitPayIr;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Drivers\InToman;
use App\Modules\Payments\Enums\GatewayKind;
use GuzzleHttp\ClientInterface;

/**
 * BitPay.ir (bitpay.ir, «بیت‌پی» — an Iranian payment facilitator, not bitpay.com): online payment with any Iranian bank
 * card — the customer pays on BitPay's and the bank's pages and is sent back to the shop. Its one setting: the gateway's
 * 52-character API key (`api`), kept encrypted — BitPay's published test key its test service, which moves no money.
 */
final class BitPayIrDriver implements GatewayDriver
{
    use InToman;

    public function __construct(
        private readonly ClientInterface $http,
        private readonly Encrypter $encrypter,
    ) {}

    public function key(): string
    {
        return BitPayIrGateway::key();
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: $this->key(),
            label: 'بیت‌پی',
            description: "پرداخت آنلاین با هر کارت بانکی از درگاه بیت‌پی (\u{2068}bitpay.ir\u{2069}): مشتری در صفحه بیت‌پی و بانک پرداخت می‌کند، به فروشگاه برمی‌گردد و سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. کلید \u{2068}API\u{2069} درگاه را از پنل بیت‌پی (پایین صفحه «مدیریت درگاه») بردارید؛ سایتی که درگاه برای آن ثبت شده باید همان آدرس سایت فروشگاه باشد.",
            form: new Form($this->key(), [
                new Secret(
                    'api',
                    'api',
                    '',
                    pattern: '/^[\x21-\x7e]{52}$/D',
                    mismatch: "کلید \u{2068}API\u{2069} بیت‌پی ۵۲ کاراکتر است؛ آن را همان‌طور که پنل بیت‌پی نشان می‌دهد کپی کنید.",
                    missing: "کلید \u{2068}API\u{2069} درگاه بیت‌پی را وارد کنید.",
                    spec: new FieldSpec('کلید API', hint: "کلید ۵۲ کاراکتری درگاه، پایین صفحه «مدیریت درگاه» در پنل بیت‌پی. برای آزمودن، کلید آزمایشی بیت‌پی را بگذارید: \u{2068}" . BitPayIrGateway::TEST_API . "\u{2069} (پولی جابه‌جا نمی‌شود ولی پرداخت آزمایشی سفارش را واقعا تحویل می‌دهد). فقط فروشگاه آن را دارد و رمزنگاری‌شده نگه داشته می‌شود.", ltr: true),
                ),
            ]),
            notes: [
                'آدرس سایت فروشگاه باید همان سایتی باشد که درگاه در بیت‌پی برای آن ثبت شده است، با همان زیردامنه: مشتری به آن برمی‌گردد و بیت‌پی پرداختی با آدرس بازگشت دیگری باز نمی‌کند',
                'بیت‌پی فقط با شماره تراکنشی که هنگام برگرداندن مشتری می‌دهد به استعلام جواب می‌دهد: اگر مشتری پس از پرداخت صفحه را ببندد و به فروشگاه برنگردد، فروشگاه نمی‌تواند از بیت‌پی بپرسد و پرداخت را پس از پایان مهلت صفحه ناموفق می‌بندد، با توضیحی که همین را می‌گوید. آن را در پنل بیت‌پی پیدا کنید (شماره فاکتور آن در بیت‌پی همان شماره پرداخت در فروشگاه است) و شماره تراکنشش را در صفحه همان پرداخت با «ثبت شماره تراکنش» وارد کنید: فروشگاه با آن از بیت‌پی می‌پرسد و اگر پرداخت شده باشد، آن را تایید می‌کند',
                'کارمزد هر پرداخت را بیت‌پی برمی‌دارد؛ اگر در پنل بیت‌پی کارمزد را بر عهده خریدار گذاشته باشید، مشتری آن را در صفحه بیت‌پی روی مبلغ سفارش می‌پردازد',
                'هر صفحه پرداخت ۲۰ دقیقه نگه داشته می‌شود؛ بعد از آن مشتری پرداخت را دوباره شروع می‌کند',
                'کمترین مبلغ هر پرداخت ۵۰۰ تومان است',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** «حالت آزمایشی» for BitPay's test key: no real money moves; none otherwise (the key no screen shows). */
    public function summary(array $settings): ?string
    {
        return ($settings['api'] ?? null) === BitPayIrGateway::TEST_API ? self::TEST_MODE : null;
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new BitPayIrGateway(is_string($settings['api'] ?? null) ? $settings['api'] : '', $this->http, $this->encrypter);
    }
}
