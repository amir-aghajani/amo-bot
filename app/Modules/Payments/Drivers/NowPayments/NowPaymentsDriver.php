<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\NowPayments;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Number;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Http\Urls;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Enums\GatewayKind;
use App\Support\Money;
use GuzzleHttp\ClientInterface;

/**
 * NOWPayments (nowpayments.io): crypto payments — the customer picks a coin on NOWPayments' invoice page and sends it,
 * NOWPayments confirms it on its chain and tells the shop by a notice it signs (IPN). It prices an invoice in a fiat
 * currency; the shop's are Toman, which it does not price, so the owner sets how many Toman a dollar is (`usd_rate`) and
 * an order is asked of it in dollars. Its settings: that rate, the merchant's API key and IPN secret (both kept
 * encrypted) and, optionally, the one coin its page asks for.
 */
final class NowPaymentsDriver implements GatewayDriver
{
    /** The fewest and most Toman a dollar may be set to: a rate outside them is a mistyped one. */
    public const RATE_MIN = 1_000;
    public const RATE_MAX = 100_000_000;

    public function __construct(
        private readonly ClientInterface $http,
        private readonly Urls $urls,
    ) {}

    public function key(): string
    {
        return NowPaymentsGateway::key();
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: $this->key(),
            label: 'NOWPayments',
            description: "پرداخت با رمزارز در درگاه \u{2068}NOWPayments\u{2069}: مشتری در صفحه \u{2068}NOWPayments\u{2069} رمزارز دلخواهش (مثل تتر، ترون یا بیت‌کوین) را انتخاب و واریز می‌کند و پس از تایید در شبکه، سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. مبلغ هر سفارش با نرخ دلاری که اینجا می‌نویسید به دلار تبدیل می‌شود. کلید \u{2068}API\u{2069} و کلید \u{2068}IPN\u{2069} را از داشبورد \u{2068}NOWPayments\u{2069} (بخش \u{2068}Settings › Payments\u{2069}) بردارید.",
            form: new Form($this->key(), [
                new Secret(
                    'api_key',
                    'api_key',
                    '',
                    pattern: '/^[\x21-\x7e]{16,255}$/D',
                    mismatch: "کلید \u{2068}API\u{2069} را همان‌طور که داشبورد \u{2068}NOWPayments\u{2069} نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.",
                    missing: "کلید \u{2068}API\u{2069} درگاه \u{2068}NOWPayments\u{2069} را وارد کنید.",
                    spec: new FieldSpec('کلید API', hint: "از داشبورد \u{2068}NOWPayments\u{2069}، بخش \u{2068}Settings › Payments\u{2069}. فقط فروشگاه آن را دارد و رمزنگاری‌شده نگه داشته می‌شود.", ltr: true),
                ),
                new Secret(
                    'ipn_secret',
                    'ipn_secret',
                    '',
                    pattern: '/^[\x21-\x7e]{8,255}$/D',
                    mismatch: "کلید \u{2068}IPN\u{2069} را همان‌طور که داشبورد \u{2068}NOWPayments\u{2069} نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.",
                    missing: "کلید \u{2068}IPN\u{2069} درگاه \u{2068}NOWPayments\u{2069} را وارد کنید.",
                    spec: new FieldSpec('کلید IPN (IPN secret)', hint: "کلیدی که \u{2068}NOWPayments\u{2069} هر اعلان پرداخت را با آن امضا می‌کند، از بخش \u{2068}Settings › Payments › Instant payment notifications\u{2069}: فروشگاه فقط اعلانی را باور می‌کند که با آن امضا شده باشد. داشبورد آن را فقط همان لحظه ساخت کامل نشان می‌دهد. رمزنگاری‌شده نگه داشته می‌شود.", ltr: true),
                ),
                new Number(
                    'usd_rate',
                    'usd_rate',
                    0,
                    label: 'نرخ هر دلار',
                    min: self::RATE_MIN,
                    max: self::RATE_MAX,
                    unit: 'تومان',
                    spec: new FieldSpec('نرخ هر دلار', hint: "هر دلار آمریکا چند تومان حساب شود: مبلغ سفارش با این نرخ به دلار تبدیل و از \u{2068}NOWPayments\u{2069} خواسته می‌شود، و \u{2068}NOWPayments\u{2069} آن را به رمزارزی که مشتری انتخاب می‌کند تبدیل می‌کند. با تغییر بازار به‌روزش کنید.", placeholder: '100000'),
                ),
                new Text(
                    'coin',
                    'coin',
                    '',
                    label: 'رمزارز',
                    max: 20,
                    pattern: '/^[a-z0-9]{2,20}$/D',
                    mismatch: "شناسه رمزارز را همان‌طور که \u{2068}NOWPayments\u{2069} می‌نویسد بنویسید، مثل \u{2068}usdttrc20\u{2069}",
                    // Lower case, as NOWPayments writes its tickers: «USDTTRC20 » is usdttrc20.
                    normalize: static fn(string $typed): string => strtolower(trim($typed)),
                    spec: new FieldSpec('رمزارز', hint: "شناسه یک رمزارز، تا صفحه پرداخت فقط همان را بخواهد (مثل \u{2068}usdttrc20\u{2069} برای تتر روی ترون، یا \u{2068}btc\u{2069})؛ خالی یعنی مشتری از میان رمزارزهایی که در داشبورد \u{2068}NOWPayments\u{2069} روشن کرده‌اید انتخاب کند.", placeholder: 'usdttrc20', ltr: true),
                ),
            ]),
            notes: [
                "مبلغ هر سفارش با نرخ دلاری که می‌نویسید به دلار تبدیل می‌شود؛ مشتری در صفحه \u{2068}NOWPayments\u{2069} رمزارز را انتخاب و همان مبلغ را واریز می‌کند",
                "آدرس سایت فروشگاه باید با \u{2068}https\u{2069} شروع شود: \u{2068}NOWPayments\u{2069} هر پرداخت را با اعلان امضاشده (\u{2068}IPN\u{2069}) به آدرس " . $this->urls->paymentWebhook($this->key()) . " خبر می‌دهد و فروشگاه پرداخت را فقط از همین اعلان پیدا می‌کند. این آدرس با هر پرداخت خودکار به \u{2068}NOWPayments\u{2069} داده می‌شود و لازم نیست جایی واردش کنید؛ اگر فایروال یا \u{2068}Cloudflare\u{2069} جلوی سایت است، درخواست‌های \u{2068}NOWPayments\u{2069} به این آدرس را باز بگذارید",
                "هر رمزارز کمترین مبلغی دارد که \u{2068}NOWPayments\u{2069} می‌پذیرد؛ «کمترین مبلغ» این روش را کمتر از آن نگذارید",
                'پرداخت کمتر از مبلغ سفارش، واریز دوباره به همان آدرس و واریز با رمزارز یا شبکه اشتباه هیچ‌وقت خودکار تحویل نمی‌شود و برای بررسی شما نگه داشته می‌شود',
                'فروشگاه صفحه پرداخت را ۶۰ دقیقه باز نگه می‌دارد؛ پرداختی که در شبکه دیده شده و منتظر تایید است تا تایید شدن صبر می‌کند، و اعلانی که دیرتر برسد هم سفارش را تحویل می‌دهد',
                "کارمزد \u{2068}NOWPayments\u{2069} از مبلغی که به حساب شما می‌رسد کم می‌شود",
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** The dollar's rate it prices orders at — the owner's to keep up with the market —, and the one coin it asks, if set. */
    public function summary(array $settings): string
    {
        $rate = is_int($settings['usd_rate'] ?? null) ? $settings['usd_rate'] : 0;
        $coin = is_string($settings['coin'] ?? null) ? $settings['coin'] : '';

        return 'هر دلار ' . Money::format($rate) . ($coin === '' ? '' : " · \u{2068}{$coin}\u{2069}");
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new NowPaymentsGateway(
            is_string($settings['api_key'] ?? null) ? $settings['api_key'] : '',
            is_string($settings['ipn_secret'] ?? null) ? $settings['ipn_secret'] : '',
            is_int($settings['usd_rate'] ?? null) ? $settings['usd_rate'] : 0,
            is_string($settings['coin'] ?? null) ? $settings['coin'] : '',
            $this->urls->paymentWebhook($this->key()),
            $this->http,
        );
    }
}
