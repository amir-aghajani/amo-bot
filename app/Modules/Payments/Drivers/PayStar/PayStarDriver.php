<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\PayStar;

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
 * PayStar (paystar.ir): Iran's online card payment — the customer pays with any bank card on the page PayStar opens and is
 * sent back to the shop. Its settings: the gateway's id (`gateway_id`), which every call carries, and its sign key
 * (`sign_key`), which signs them; both kept encrypted. PayStar documents no test service to switch to.
 */
final class PayStarDriver implements GatewayDriver
{
    use InToman;

    /** Neither credential's shape is documented: printable Latin text with no space, of a sane length. */
    private const CREDENTIAL = '/^[\x21-\x7e]{4,512}$/D';

    public function __construct(
        private readonly ClientInterface $http,
        private readonly Encrypter $encrypter,
    ) {}

    public function key(): string
    {
        return PayStarGateway::key();
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: $this->key(),
            label: 'پی‌استار',
            description: 'پرداخت آنلاین با هر کارت بانکی در درگاه پی‌استار: مشتری در صفحه پرداخت می‌پردازد، به فروشگاه برمی‌گردد و سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. شناسه درگاه و کلید امضا را از بخش درگاه پرداخت پنل پی‌استار بردارید؛ دامنه‌ای که درگاه برای آن ثبت شده باید همان دامنه آدرس سایت فروشگاه باشد.',
            form: new Form($this->key(), [
                new Secret(
                    'gateway_id',
                    'gateway_id',
                    '',
                    pattern: self::CREDENTIAL,
                    mismatch: 'شناسه درگاه را همان‌طور که پنل پی‌استار نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.',
                    missing: 'شناسه درگاه پی‌استار را وارد کنید.',
                    spec: new FieldSpec('شناسه درگاه', hint: 'شناسه درگاه پرداخت در پنل پی‌استار. فقط فروشگاه آن را دارد و رمزنگاری‌شده نگه داشته می‌شود.', ltr: true),
                ),
                new Secret(
                    'sign_key',
                    'sign_key',
                    '',
                    pattern: self::CREDENTIAL,
                    mismatch: 'کلید امضا را همان‌طور که پنل پی‌استار نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.',
                    missing: 'کلید امضای درگاه پی‌استار را وارد کنید.',
                    spec: new FieldSpec('کلید امضا', hint: 'کلیدی که پی‌استار هنگام ساخت درگاه می‌دهد؛ در بعضی راهنماهای پی‌استار نام آن «کلید رمزنگاری» است. فقط فروشگاه آن را دارد و رمزنگاری‌شده نگه داشته می‌شود.', ltr: true),
                ),
            ]),
            notes: [
                'آدرس سایت فروشگاه باید روی همان دامنه‌ای باشد که برای درگاه در پی‌استار ثبت شده است: پی‌استار مشتری را به آن برمی‌گرداند و آدرس بازگشت دیگری را نمی‌پذیرد',
                'پی‌استار پرداخت را فقط با مشخصاتی تایید می‌کند که همراه بازگشت مشتری می‌آید. اگر مشتری پس از پرداخت تا ۱۰ دقیقه به فروشگاه برنگردد، پی‌استار پول را به کارتش برمی‌گرداند (تا ۷۲ ساعت) و سفارش تحویل نمی‌شود. فروشگاه چنین پرداختی را برای بررسی پشتیبانی نگه می‌دارد و به گروه گزارش‌ها خبر می‌دهد؛ پیش از دادن سرویس یا پول به مشتری، آن را در پنل پی‌استار ببینید',
                'فروشگاه پرداخت را همان لحظه بازگشت مشتری تایید می‌کند. اگر آن لحظه پی‌استار پاسخ ندهد، کار «بررسی پرداخت‌های آنلاین» در «زمان‌بندی کارها» دوباره امتحان می‌کند: تا کمی بیش از ۱۰ دقیقه پس از بسته شدن صفحه پرداخت با «فاصله پرسیدن، صفحه پرداخت باز» و بعد از آن با «فاصله پرسیدن، صفحه بسته». اولی و فاصله اجرای همین کار را چند دقیقه یا کمتر نگه دارید',
                'کارمزد هر پرداخت را پی‌استار برمی‌دارد؛ اگر در پی‌استار کارمزد را بر عهده پرداخت‌کننده گذاشته باشید، مبلغی که مشتری می‌پردازد کمی بیشتر از مبلغ سفارش است و فروشگاه همان مبلغ را نشان می‌دهد',
                'مشتری از صفحه کوتاهی روی آدرس فروشگاه با دکمه «ورود به درگاه پرداخت» به پی‌استار می‌رود. هر صفحه پرداخت ۲۰ دقیقه نگه داشته می‌شود؛ مشتری‌ای که از آن برگشته یا دیر رسیده، پرداخت را دوباره شروع می‌کند و صفحه تازه‌ای می‌گیرد، چون صفحه پرداخت پی‌استار ممکن است فقط یک بار باز شود',
                'اگر شناسه درگاه را عوض کنید، پرداخت‌هایی که با شناسه قبلی باز شده‌اند از پی‌استار پرسیده نمی‌شوند تا شناسه قبلی را برگردانید. اگر تا پایان «پرسیدن پس از بسته شدن صفحه» در «زمان‌بندی کارها» برنگردد، این پرداخت‌ها برای بررسی پشتیبانی نگه داشته می‌شوند و گروه گزارش‌ها خبردار می‌شود. بهتر است پیش از عوض کردن شناسه یا کلید امضا بگذارید پرداخت‌های باز تمام شوند',
                'کمترین مبلغ هر پرداخت در مستندات پی‌استار ۱۰٬۰۰۰ تومان و بیشترین ۵۰ میلیون تومان است؛ پی‌استار ممکن است برای درگاه شما سقف کمتری گذاشته باشد',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** None: both its settings are secrets, which no screen shows, and it has no test service. */
    public function summary(array $settings): ?string
    {
        return null;
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new PayStarGateway(self::text($settings, 'gateway_id'), self::text($settings, 'sign_key'), $this->http, $this->encrypter);
    }

    /** @param array<string, mixed> $settings */
    private static function text(array $settings, string $field): string
    {
        return is_string($settings[$field] ?? null) ? $settings[$field] : '';
    }
}
