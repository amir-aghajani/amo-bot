<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\CryptoPay;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\Fields\Toggle;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Http\Urls;
use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Rates\Enums\Currency;
use App\Support\Text as Characters;
use GuzzleHttp\ClientInterface;

/**
 * Crypto Pay (Telegram's @CryptoBot): crypto payments inside Telegram — the customer pays an invoice in the bot from
 * their balance there, and it reaches the owner's balance there at once. Its invoices are asked in US dollars
 * (currency()): an order's exact dollar price where its plan has one, else its Toman at the shop's dollar rate («نرخ
 * ارز»). Its settings: the test switch (`testnet`: @CryptoTestnetBot, where no money moves), the token of the owner's
 * app there (`token`, kept encrypted; each network has its own) and, optionally, the coins an invoice takes (`assets`).
 */
final class CryptoPayDriver implements GatewayDriver
{
    /** The coins an invoice asked in dollars may take, as Crypto Pay writes them. */
    private const ASSETS = ['USDT', 'TON', 'BTC', 'ETH', 'LTC', 'BNB', 'TRX', 'USDC'];

    public function __construct(
        private readonly ClientInterface $http,
        private readonly Urls $urls,
        private readonly Encrypter $encrypter,
    ) {}

    public function key(): string
    {
        return CryptoPayGateway::key();
    }

    public function describe(): Descriptor
    {
        $asset = '(?:' . implode('|', self::ASSETS) . ')';

        return new Descriptor(
            key: $this->key(),
            label: 'کریپتوبات (Crypto Pay)',
            description: "پرداخت با رمزارز در ربات \u{2068}@CryptoBot\u{2069} تلگرام: مشتری فاکتور را در همان ربات از موجودی کریپتوبات خود می‌پردازد و سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. مبلغ هر سفارش به دلار خواسته می‌شود: قیمت دلاری خود پلن اگر دارد، وگرنه تومان سفارش به نرخ «دلار آمریکا» در «نرخ ارز». توکن را از ربات \u{2068}@CryptoBot\u{2069} (بخش \u{2068}Crypto Pay › Create App\u{2069}) بگیرید.",
            form: new Form($this->key(), [
                new Toggle(
                    'testnet',
                    'testnet',
                    false,
                    spec: new FieldSpec('حالت آزمایشی (testnet)', hint: "شبکه آزمایشی کریپتوبات در ربات \u{2068}@CryptoTestnetBot\u{2069}: پولی جابه‌جا نمی‌شود، ولی پرداخت آزمایشی سفارش را واقعا تحویل می‌دهد. فقط برای آزمودن روشنش کنید؛ توکن آن جداست و باید در همان ربات ساخته شود."),
                ),
                new Secret(
                    'token',
                    'token',
                    '',
                    pattern: '/^[0-9]{1,20}:[A-Za-z0-9_-]{30,100}$/D',
                    mismatch: "توکن را همان‌طور که کریپتوبات نشان می‌دهد کامل کپی کنید؛ چند رقم، علامت \u{2068}:\u{2069} و حدود ۳۵ حرف و رقم لاتین است، بدون فاصله.",
                    missing: 'توکن کریپتوبات را وارد کنید.',
                    // Each network has tokens of its own: a kept one is never sent to the other.
                    boundTo: ['testnet' => null],
                    moved: 'توکن شبکه اصلی و شبکه آزمایشی جداست؛ با عوض کردن حالت آزمایشی، توکن همان شبکه را وارد کنید.',
                    spec: new FieldSpec('توکن API', hint: "در ربات \u{2068}@CryptoBot\u{2069} به \u{2068}Crypto Pay\u{2069} بروید، \u{2068}Create App\u{2069} را بزنید و \u{2068}API Token\u{2069} را کپی کنید. این توکن ربات فروشگاه (که \u{2068}@BotFather\u{2069} می‌دهد) نیست. فقط فروشگاه آن را دارد و رمزنگاری‌شده نگه داشته می‌شود.", ltr: true),
                ),
                new Text(
                    'assets',
                    'assets',
                    '',
                    label: 'رمزارزها',
                    max: 60,
                    pattern: "/^{$asset}(?:,{$asset})*\$/D",
                    mismatch: 'فقط این رمزارزها پذیرفته می‌شود، با ویرگول بین آن‌ها: ' . implode('، ', array_map(static fn(string $coin): string => "\u{2068}{$coin}\u{2069}", self::ASSETS)) . '.',
                    normalize: self::tidied(...),
                    spec: new FieldSpec('رمزارزها', hint: "رمزارزهایی که فاکتور با آن‌ها پرداخت می‌شود، با ویرگول (مثل \u{2068}USDT,TON\u{2069})؛ خالی یعنی هر رمزارزی که کریپتوبات برای فاکتور می‌پذیرد.", placeholder: 'USDT,TON', ltr: true),
                ),
            ]),
            notes: [
                'کریپتوبات در راهنمای خود ایران را جزو مناطقی آورده که به آن‌ها خدمات نمی‌دهد: طبق این قاعده، کسی که ساکن یا شهروند این مناطق است فقط می‌تواند موجودی‌اش را برداشت کند، و ممکن است حساب شما یا مشتری محدود شود یا احراز هویت بخواهد. پیش از روشن کردن این روش، این خطر را برای پولی که در کریپتوبات جمع می‌شود بسنجید',
                'پول هر پرداخت به موجودی کریپتوبات خود شما می‌رسد، نه به کیف پول یا کارت دیگری؛ برداشت آن از همان ربات و با قاعده‌های کریپتوبات است و کارمزد را هم کریپتوبات تعیین می‌کند',
                'برای تایید فوری، این آدرس را یک بار در کریپتوبات ثبت کنید: ' . $this->urls->paymentWebhook($this->key()) . " (در ربات: \u{2068}Crypto Pay › My Apps\u{2069}، برنامه خودتان، \u{2068}Webhooks › Enable Webhooks\u{2069}). آدرس باید با \u{2068}https\u{2069} شروع شود",
                'بدون ثبت این آدرس هم پرداخت‌ها تایید می‌شود، کمی دیرتر: فروشگاه خودش مرتب از کریپتوبات می‌پرسد و مشتری هم می‌تواند «بررسی پرداخت» را بزند',
                'مبلغ به دلار خواسته می‌شود، پس «دلار آمریکا» باید در «نرخ ارز» روشن باشد و نرخ داشته باشد، وگرنه این روش به مشتری نشان داده نمی‌شود',
                'مشتری برای پرداخت به تلگرام و موجودی در کریپتوبات نیاز دارد',
                'کریپتوبات در راهنمای خود نوشته است که واریز از بعضی سرویس‌ها، از جمله صرافی‌های نوبیتکس، والکس، بیت‌پین و رمزینکس، را نمی‌پذیرد؛ به مشتری‌ها هم بگویید از این صرافی‌ها به حساب کریپتوبات خود واریز نکنند',
                'هر فاکتور ۶۰ دقیقه باز است و بعد از آن در کریپتوبات هم بسته می‌شود؛ مشتری پرداخت را دوباره شروع می‌کند',
                'پرداختی که در حالت آزمایشی باز شده، با خاموش شدن حالت آزمایشی بسته می‌شود و دیگر سفارشی را تحویل نمی‌دهد',
                'اگر حالت آزمایشی را روشن کنید یا توکن برنامه دیگری را وارد کنید، پرداخت‌های واقعی که پیش از آن باز شده‌اند از کریپتوبات پرسیده نمی‌شوند تا شبکه و توکن قبلی را برگردانید، و صفحه آن‌ها دوباره به مشتری نشان داده نمی‌شود (فاکتور تازه‌ای باز می‌شود). اگر شبکه و توکن قبلی تا پایان «پرسیدن پس از بسته شدن صفحه» در «زمان‌بندی کارها» برنگردد، این پرداخت‌ها برای بررسی پشتیبانی نگه داشته می‌شوند و گروه گزارش‌ها خبردار می‌شود. بهتر است پیش از آن بگذارید پرداخت‌های باز تمام شوند',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** «حالت آزمایشی» on the test network; else the coins its invoices take, when the owner chose them. */
    public function summary(array $settings): ?string
    {
        $assets = self::text($settings, 'assets');

        return match (true) {
            self::testnet($settings) => self::TEST_MODE,
            $assets === '' => null,
            default => "\u{2068}" . str_replace(',', ', ', $assets) . "\u{2069}",
        };
    }

    /** US dollars: what its invoices are asked in. */
    public function currency(array $settings): Currency
    {
        return Currency::USD;
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new CryptoPayGateway(self::text($settings, 'token'), self::testnet($settings), self::text($settings, 'assets'), $this->http, $this->encrypter);
    }

    /**
     * The coins typed, as Crypto Pay takes them: capitals, each once, a comma between — «usdt، ton» is USDT,TON —,
     * without the direction marks the form's own hint and refusal write around them, which a copy carries.
     */
    private static function tidied(string $typed): string
    {
        $coins = preg_split('/[\s,،]+/u', strtoupper(Characters::undirected($typed)), -1, PREG_SPLIT_NO_EMPTY);

        return implode(',', array_unique($coins === false ? [] : $coins));
    }

    /** @param array<string, mixed> $settings */
    private static function testnet(array $settings): bool
    {
        return ($settings['testnet'] ?? false) === true;
    }

    /** @param array<string, mixed> $settings */
    private static function text(array $settings, string $field): string
    {
        return is_string($settings[$field] ?? null) ? $settings[$field] : '';
    }
}
