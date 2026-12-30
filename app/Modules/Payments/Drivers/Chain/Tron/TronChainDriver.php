<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Tron;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Support\Sleeper;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Drivers\Chain\ChainBook;
use App\Modules\Payments\Drivers\Chain\ChainDriver;
use App\Modules\Payments\Drivers\Chain\ChainGateway;
use App\Modules\Payments\Drivers\Chain\Network;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Rates\Enums\Currency;
use GuzzleHttp\ClientInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * USDT (TRC20) or TRX sent straight to the owner's wallet on TRON, with no gateway between: the shop finds each transfer
 * on the network by its exact amount (ChainGateway, TronNetwork). Its settings: the wallet's address, the coin — one a
 * method — and, optionally, a TronGrid API key, kept encrypted.
 */
final class TronChainDriver implements GatewayDriver
{
    use ChainDriver;

    /** The key a method's row is stored under (payment_methods.driver). */
    public const KEY = 'tronchain';

    private const COINS = [Currency::USDT, Currency::TRX];

    public function __construct(
        private readonly ClientInterface $http,
        private readonly Sleeper $sleeper,
        private readonly ChainBook $book,
        private readonly LoggerInterface $logger,
        private readonly ContainerInterface $container,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'واریز مستقیم روی شبکه ترون',
            description: "پرداخت با تتر (\u{2068}USDT-TRC20\u{2069}) یا ترون (\u{2068}TRX\u{2069}) بدون درگاه واسط: مشتری ارز را مستقیم به کیف پول خود شما می‌فرستد، فروشگاه واریز را در شبکه پیدا می‌کند و سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. مبلغ هر پرداخت چند رقم اعشار مخصوص خودش دارد تا فروشگاه آن را از بقیه بشناسد.",
            form: new Form(self::KEY, [
                $this->addressField(
                    "این آدرس کیف پول ترون نیست. آدرس با \u{2068}T\u{2069} شروع می‌شود و ۳۴ حرف و رقم دارد. اگر آدرس شما همین شکل را دارد، احتمالا یکی از حرف‌ها یا رقم‌هایش اشتباه است؛ آن را دوباره از بخش دریافت کیف پول خود کپی کنید، نه از صفحه خود تتر.",
                    new FieldSpec('آدرس کیف پول', hint: "آدرس دریافت روی شبکه ترون، از بخش دریافت (\u{2068}Receive\u{2069}) کیف پول شخصی خودتان. فروشگاه هیچ‌وقت کلید خصوصی یا کلمات بازیابی کیف پول را نمی‌خواهد؛ آن‌ها را هیچ جا وارد نکنید.", placeholder: 'T…', ltr: true),
                ),
                self::coinField(
                    [Currency::USDT->value => "تتر (\u{2068}USDT-TRC20\u{2069})", Currency::TRX->value => "ترون (\u{2068}TRX\u{2069})"],
                    'هر روش یک ارز می‌گیرد؛ برای گرفتن هر دو، دو روش پرداخت بسازید. آدرس هر دو می‌تواند یکی باشد.',
                ),
                new Secret(
                    'api_key',
                    'api_key',
                    '',
                    pattern: '/^[\x21-\x7e]{8,255}$/D',
                    mismatch: "کلید \u{2068}TronGrid\u{2069} را همان‌طور که سایت آن نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.",
                    spec: new FieldSpec('کلید TronGrid (اختیاری)', hint: "فروشگاه واریزها را از \u{2068}TronGrid\u{2069} می‌خواند. بدون کلید هم کار می‌کند، ولی آهسته: تقریبا یک درخواست در ثانیه، که روی هاست اشتراکی با بقیه مشترک است. اگر فروشگاه شما روزی بیش از چند پرداخت با این روش دارد، کلید لازم است؛ بدون آن تایید پرداخت‌ها عقب می‌افتد و ربات هم هنگام بررسی هر پرداخت چند ثانیه معطل می‌ماند. در \u{2068}trongrid.io\u{2069} وارد شوید، یک کلید رایگان بسازید، تنظیمات امنیتی آن را خالی بگذارید و اینجا وارد کنید. رمزنگاری‌شده نگه داشته می‌شود.", ltr: true),
                ),
            ]),
            notes: [
                self::TRY_FIRST,
                'کیف پول باید مال خودتان باشد، نه آدرس واریز یک صرافی: صرافی ممکن است آدرس را عوض کند، واریز کوچک را نپذیرد یا انتقال داخلی خودش را اصلا در شبکه ثبت نکند',
                self::ONE_SHOP,
                "کمی \u{2068}TRX\u{2069} در کیف پول نگه دارید: بدون آن نمی‌توانید تتری را که جمع می‌شود جابه‌جا کنید",
                'کار زمان‌بندی‌شده فروشگاه باید هر دقیقه اجرا شود تا واریزها خودکار پیدا شوند؛ تایید هر واریز معمولا ۲ تا ۳ دقیقه طول می‌کشد',
                'مشتری باید دقیقا همان مبلغی را بفرستد که نشان داده می‌شود، با همه رقم‌های اعشار. بعضی صرافی‌ها کارمزد را از خود مبلغ کم می‌کنند و مبلغ دیگری می‌رسد: چنین واریزی خودکار تایید نمی‌شود؛ مشتری هش تراکنش را در فروشگاه وارد می‌کند و پرداخت برای بررسی شما نگه داشته می‌شود',
                'هش تراکنش فقط نشان می‌دهد واریزی انجام شده، نه اینکه چه کسی آن را فرستاده: همه واریزهای یک آدرس را هر کسی می‌تواند ببیند. پیش از پذیرفتن پرداختی که با هش نگه داشته شده، مطمئن شوید واریز کار همان مشتری است',
                'هر صرافی کمترین مبلغ برداشتی دارد (برای تتر معمولا چند تتر). اگر سفارش‌های کوچک دارید، کمترین مبلغ این روش را بالاتر از آن بگذارید',
                'مبلغ هر سفارش به همین ارز خواسته می‌شود — قیمت خود پلن به این ارز، یا تومان سفارش به نرخ آن در «نرخ ارز» —؛ «تتر» یا «ترون» باید آنجا روشن باشد، وگرنه این روش به مشتری نشان داده نمی‌شود',
                self::timesNote('مبلغ'),
                self::lateNote(),
                'با عوض کردن آدرس، پرداخت‌های باز قبلی همچنان روی آدرس قبلی پیگیری می‌شوند',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** @param array<string, mixed> $settings */
    private function network(array $settings): Network
    {
        return new TronNetwork(self::text($settings, 'api_key'), $this->http, $this->sleeper, $this->logger);
    }
}
