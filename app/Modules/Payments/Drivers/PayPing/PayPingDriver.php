<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\PayPing;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Toggle;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Drivers\InToman;
use App\Modules\Payments\Enums\GatewayKind;
use GuzzleHttp\ClientInterface;

/**
 * PayPing (payping.ir): Iran's online card payment — the customer pays with any bank card on PayPing's page and is sent
 * back to the shop. Its settings: the merchant's token (`token`), made in PayPing's panel and kept encrypted, and
 * whether the shop calls PayPing's server abroad (`foreign_server`, api.payping.io) — for a shop hosted outside Iran.
 * PayPing has no test service of its own to switch to: its test token is a token like any other.
 */
final class PayPingDriver implements GatewayDriver
{
    use InToman;

    public function __construct(private readonly ClientInterface $http) {}

    public function key(): string
    {
        return PayPingGateway::key();
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: $this->key(),
            label: 'پی‌پینگ',
            description: 'پرداخت آنلاین با هر کارت بانکی در درگاه پی‌پینگ: مشتری در صفحه پرداخت پی‌پینگ پرداخت می‌کند، به فروشگاه برمی‌گردد و سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. توکن را در پنل پی‌پینگ از منوی «اتصالات»، بخش «توسعه‌دهندگان» با «ایجاد توکن» بسازید و اینجا بگذارید.',
            form: new Form($this->key(), [
                new Secret(
                    'token',
                    'token',
                    '',
                    pattern: '/^[\x21-\x7e]{16,4096}$/D',
                    mismatch: "توکن را همان‌طور که پنل پی‌پینگ هنگام ساخت نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد و کلمه \u{2068}Bearer\u{2069} جلوی آن نمی‌آید.",
                    missing: 'توکن پی‌پینگ را وارد کنید.',
                    spec: new FieldSpec('توکن', hint: 'توکنی که پنل پی‌پینگ هنگام ساخت فقط یک بار نشان می‌دهد. فقط فروشگاه آن را دارد و رمزنگاری‌شده نگه داشته می‌شود.', ltr: true),
                ),
                new Toggle(
                    'foreign_server',
                    'foreign_server',
                    false,
                    spec: new FieldSpec('اتصال به سرور خارج', hint: "برای فروشگاهی که سرورش بیرون از ایران است: فروشگاه به سرور خارج پی‌پینگ (\u{2068}api.payping.io\u{2069}) وصل می‌شود. اگر سرور فروشگاه در ایران است خاموش بگذارید."),
                ),
            ]),
            notes: [
                'به توکن دسترسی ساخت و تایید پرداخت و دسترسی خواندن گزارش پرداخت‌ها را بدهید: فروشگاه نتیجه هر پرداخت را از گزارش پی‌پینگ می‌پرسد و بعد آن را تایید می‌کند. بدون دسترسی خواندن، فقط پرداختی تایید می‌شود که مشتری‌اش از صفحه پی‌پینگ به فروشگاه برگردد',
                'پی‌پینگ پولی را که فروشگاه تا ۱۰ دقیقه پس از پرداخت تایید نکند به پرداخت‌کننده برمی‌گرداند. فروشگاه پرداخت را همان لحظه بازگشت مشتری تایید می‌کند؛ اگر مشتری برنگردد، کار «بررسی پرداخت‌های آنلاین» در «زمان‌بندی کارها» نتیجه را از پی‌پینگ می‌پرسد: تا کمی بیش از ۱۰ دقیقه پس از بسته شدن صفحه پرداخت با «فاصله پرسیدن، صفحه پرداخت باز» و بعد از آن با «فاصله پرسیدن، صفحه بسته». برای این‌که پرداخت پیش از برگشت پول تایید شود، اولی و فاصله اجرای همین کار را چند دقیقه یا کمتر نگه دارید',
                'اگر برای توکن «آی‌پی مجاز» گذاشته‌اید، IP سرور فروشگاه باید در آن باشد؛ با رسیدن تاریخ انقضای توکن هم درگاه از کار می‌افتد و باید توکن تازه‌ای اینجا بگذارید',
                'مشتری به آدرس سایت فروشگاه برمی‌گردد؛ اگر پی‌پینگ آدرس بازگشت را نپذیرد، دامنه آدرس سایت فروشگاه را همان دامنه‌ای کنید که در پی‌پینگ برای کسب‌وکار ثبت کرده‌اید',
                'کارمزد هر پرداخت را پی‌پینگ طبق تعرفه حساب شما برمی‌دارد؛ اگر در پنل پی‌پینگ کارمزد را بر عهده پرداخت‌کننده گذاشته باشید، مشتری آن را جدا می‌بیند',
                'هر صفحه پرداخت ۲۰ دقیقه نگه داشته می‌شود؛ بعد از آن مشتری پرداخت را دوباره شروع می‌کند',
                'کمترین مبلغ هر پرداخت ۱٬۰۰۰ تومان و بیشترین ۴۰۰ میلیون تومان است؛ توکن تستی پی‌پینگ هر پرداخت را تا ۲٬۰۰۰ تومان و روی هم تا ۵۰٬۰۰۰ تومان می‌پذیرد',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** None: PayPing has no test service to switch to, and the token is no screen's. */
    public function summary(array $settings): ?string
    {
        return null;
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new PayPingGateway(is_string($settings['token'] ?? null) ? $settings['token'] : '', ($settings['foreign_server'] ?? false) === true, $this->http);
    }
}
