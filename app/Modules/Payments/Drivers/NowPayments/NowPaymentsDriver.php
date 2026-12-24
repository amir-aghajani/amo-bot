<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\NowPayments;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Number;
use App\Core\Forms\Fields\Ruled;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Http\Urls;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Contracts\OwnRate;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Rates\Enums\Currency;
use App\Support\Money;
use App\Support\Persian;
use GuzzleHttp\ClientInterface;

/**
 * NOWPayments (nowpayments.io): crypto payments — the customer picks a coin on NOWPayments' invoice page and sends it,
 * NOWPayments confirms it on its chain and tells the shop by a notice it signs (IPN). It prices an invoice in a fiat
 * currency; the shop's are Toman, which it does not price, so its payments are asked in US dollars (currency()): an
 * order's exact dollar price where its plan has one, else its Toman at the shop's dollar rate («نرخ ارز») — or at the
 * rate the owner set on the method (`usd_rate`, ownRate(); 0 for none), as every method did before the shop had rates.
 * Its settings: that rate, the merchant's API key and IPN secret (both kept encrypted) and, optionally, the one coin its
 * page asks for.
 */
final class NowPaymentsDriver implements GatewayDriver, OwnRate
{
    /** The fewest and most Toman a dollar may be set to: a rate outside them is a mistyped one (0 is none). */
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
            description: "پرداخت با رمزارز در درگاه \u{2068}NOWPayments\u{2069}: مشتری در صفحه \u{2068}NOWPayments\u{2069} رمزارز دلخواهش (مثل تتر، ترون یا بیت‌کوین) را انتخاب و واریز می‌کند و پس از تایید در شبکه، سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. مبلغ هر سفارش به دلار خواسته می‌شود: قیمت دلاری خود پلن اگر دارد، وگرنه تومان سفارش به نرخ «دلار آمریکا» در «نرخ ارز» یا نرخی که اینجا برای همین روش می‌نویسید. کلید \u{2068}API\u{2069} و کلید \u{2068}IPN\u{2069} را از داشبورد \u{2068}NOWPayments\u{2069} (بخش \u{2068}Settings › Payments\u{2069}) بردارید.",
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
                // 0 for none — the shop's dollar rate —, or a rate of the method's own: never one below RATE_MIN.
                new Ruled(
                    new Number(
                        'usd_rate',
                        'usd_rate',
                        0,
                        label: 'نرخ هر دلار',
                        min: 0,
                        max: self::RATE_MAX,
                        unit: 'تومان',
                        spec: new FieldSpec('نرخ هر دلار', hint: "۰ یعنی تومان هر سفارش به نرخ «دلار آمریکا» در «نرخ ارز» فروشگاه به دلار تبدیل شود (پیشنهادی؛ «دلار آمریکا» باید آنجا روشن باشد، وگرنه این روش به مشتری نشان داده نمی‌شود). عددی دیگر نرخ ثابت همین روش است: هر دلار چند تومان حساب شود؛ با تغییر بازار باید خودتان به‌روزش کنید. قیمت دلاری خود پلن، اگر دارد، همیشه همان‌طور خواسته می‌شود. \u{2068}NOWPayments\u{2069} دلار را به رمزارزی که مشتری انتخاب می‌کند تبدیل می‌کند.", placeholder: '0'),
                    ),
                    static fn(array $values): ?string => is_int($values['usd_rate'] ?? null) && $values['usd_rate'] > 0 && $values['usd_rate'] < self::RATE_MIN
                        ? sprintf('نرخ هر دلار یا ۰ است (نرخ «دلار آمریکا» در «نرخ ارز») یا دست‌کم %s تومان.', Persian::number(self::RATE_MIN))
                        : null,
                ),
                new Text(
                    'coin',
                    'coin',
                    '',
                    label: 'رمزارز',
                    max: 20,
                    pattern: '/^[a-z0-9]{2,20}$/D',
                    mismatch: "شناسه رمزارز را همان‌طور که \u{2068}NOWPayments\u{2069} می‌نویسد بنویسید، مثل \u{2068}usdttrc20\u{2069}.",
                    // Lower case, as NOWPayments writes its tickers: «USDTTRC20 » is usdttrc20.
                    normalize: static fn(string $typed): string => strtolower(trim($typed)),
                    spec: new FieldSpec('رمزارز', hint: "شناسه یک رمزارز، تا صفحه پرداخت فقط همان را بخواهد (مثل \u{2068}usdttrc20\u{2069} برای تتر روی ترون، یا \u{2068}btc\u{2069})؛ خالی یعنی مشتری از میان رمزارزهایی که در داشبورد \u{2068}NOWPayments\u{2069} روشن کرده‌اید انتخاب کند.", placeholder: 'usdttrc20', ltr: true),
                ),
            ]),
            notes: [
                "مبلغ هر سفارش به دلار خواسته می‌شود — قیمت دلاری خود پلن، یا تومان سفارش به نرخ «دلار آمریکا» در «نرخ ارز» (یا نرخی که برای همین روش می‌نویسید) —؛ مشتری در صفحه \u{2068}NOWPayments\u{2069} رمزارز را انتخاب و همان مبلغ را واریز می‌کند",
                "آدرس سایت فروشگاه باید با \u{2068}https\u{2069} شروع شود: \u{2068}NOWPayments\u{2069} هر پرداخت را با اعلان امضاشده (\u{2068}IPN\u{2069}) به آدرس " . $this->urls->paymentWebhook($this->key()) . " خبر می‌دهد و فروشگاه پرداخت را فقط از همین اعلان پیدا می‌کند. این آدرس با هر پرداخت خودکار به \u{2068}NOWPayments\u{2069} داده می‌شود و لازم نیست جایی واردش کنید؛ اگر فایروال یا \u{2068}Cloudflare\u{2069} جلوی سایت است، درخواست‌های \u{2068}NOWPayments\u{2069} به این آدرس را باز بگذارید",
                "هر رمزارز کمترین مبلغی دارد که \u{2068}NOWPayments\u{2069} می‌پذیرد؛ «کمترین مبلغ» این روش را کمتر از آن نگذارید",
                'پرداخت کمتر از مبلغ سفارش، واریز دوباره به همان آدرس و واریز با رمزارز یا شبکه اشتباه هیچ‌وقت خودکار تحویل نمی‌شود و برای بررسی شما نگه داشته می‌شود',
                'فروشگاه صفحه پرداخت را ۶۰ دقیقه باز نگه می‌دارد؛ پرداختی که در شبکه دیده شده و منتظر تایید است تا تایید شدن صبر می‌کند، و اعلانی که دیرتر برسد هم سفارش را تحویل می‌دهد',
                "کارمزد \u{2068}NOWPayments\u{2069} از مبلغی که به حساب شما می‌رسد کم می‌شود",
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /**
     * The dollar's rate it prices orders at — its own, the owner's to keep up with the market, or the shop's («نرخ ارز»)
     * —, and the one coin it asks, if set.
     */
    public function summary(array $settings): string
    {
        $rate = self::rate($settings);
        $coin = is_string($settings['coin'] ?? null) ? $settings['coin'] : '';

        return ($rate === 0 ? 'هر دلار به نرخ «نرخ ارز»' : 'هر دلار ' . Money::format($rate)) . ($coin === '' ? '' : " · \u{2068}{$coin}\u{2069}");
    }

    /** US dollars: what NOWPayments prices an invoice in. */
    public function currency(array $settings): Currency
    {
        return Currency::USD;
    }

    /** The rate the owner set on the method (`usd_rate`); null for none — the shop's dollar rate. */
    public function ownRate(array $settings): ?string
    {
        $rate = self::rate($settings);

        return $rate === 0 ? null : (string) $rate;
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new NowPaymentsGateway(
            is_string($settings['api_key'] ?? null) ? $settings['api_key'] : '',
            is_string($settings['ipn_secret'] ?? null) ? $settings['ipn_secret'] : '',
            self::rate($settings),
            is_string($settings['coin'] ?? null) ? $settings['coin'] : '',
            $this->urls->paymentWebhook($this->key()),
            $this->http,
        );
    }

    /**
     * The method's own rate, Toman a dollar; 0 for none — or one outside RATE_MIN and RATE_MAX, which its form never keeps.
     *
     * @param array<string, mixed> $settings
     */
    private static function rate(array $settings): int
    {
        $rate = $settings['usd_rate'] ?? null;

        return is_int($rate) && $rate >= self::RATE_MIN && $rate <= self::RATE_MAX ? $rate : 0;
    }
}
