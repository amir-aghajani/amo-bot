<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Ton;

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
 * USDT or GRAM (the coin named Toncoin before) sent straight to the owner's wallet on TON, with no gateway between: the
 * shop finds each transfer on the network by its memo or its exact amount (ChainGateway, TonNetwork). Its settings: the
 * wallet's address, the coin — one a method — and, optionally, a toncenter API key, kept encrypted.
 */
final class TonChainDriver implements GatewayDriver
{
    use ChainDriver;

    /** The key a method's row is stored under (payment_methods.driver). */
    public const KEY = 'tonchain';

    private const COINS = [Currency::USDT, Currency::TON];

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
            label: "واریز مستقیم روی شبکه \u{2068}TON\u{2069}",
            description: "پرداخت با تتر (\u{2068}USDT\u{2069}) یا گرام (\u{2068}GRAM\u{2069})، همان تون‌کوین سابق، روی شبکه \u{2068}TON\u{2069} بدون درگاه واسط: مشتری ارز را مستقیم به کیف پول خود شما می‌فرستد، فروشگاه واریز را در شبکه پیدا می‌کند و سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. هر پرداخت یک کامنت (\u{2068}Memo\u{2069}) و چند رقم اعشار مخصوص خودش دارد تا فروشگاه آن را از بقیه بشناسد.",
            form: new Form(self::KEY, [
                $this->addressField(
                    "این آدرس کیف پول \u{2068}TON\u{2069} نیست. آدرس ۴۸ حرف و رقم دارد و معمولا با \u{2068}UQ\u{2069} یا \u{2068}EQ\u{2069} شروع می‌شود؛ آن را از بخش دریافت کیف پول خود کپی کنید. آدرس شبکه آزمایشی و نام‌های \u{2068}.ton\u{2069} پذیرفته نمی‌شود.",
                    new FieldSpec('آدرس کیف پول', hint: "آدرس دریافت روی شبکه \u{2068}TON\u{2069}، از بخش دریافت (\u{2068}Receive\u{2069}) کیف پول شخصی خودتان، مثل \u{2068}Tonkeeper\u{2069} یا \u{2068}MyTonWallet\u{2069}. اگر با \u{2068}EQ\u{2069} شروع شود، فروشگاه همان آدرس را به شکل \u{2068}UQ\u{2069} نگه می‌دارد و نشان می‌دهد. فروشگاه هیچ‌وقت کلید خصوصی یا کلمات بازیابی کیف پول را نمی‌خواهد؛ آن‌ها را هیچ جا وارد نکنید.", placeholder: 'UQ…', ltr: true),
                ),
                self::coinField(
                    [Currency::USDT->value => "تتر (\u{2068}USDT\u{2069}) روی شبکه \u{2068}TON\u{2069}", Currency::TON->value => "گرام (\u{2068}GRAM\u{2069})، همان تون‌کوین سابق"],
                    'هر روش یک ارز می‌گیرد؛ برای گرفتن هر دو، دو روش پرداخت بسازید. آدرس هر دو می‌تواند یکی باشد.',
                ),
                new Secret(
                    'api_key',
                    'api_key',
                    '',
                    pattern: '/^[\x21-\x7e]{8,255}$/D',
                    mismatch: "کلید \u{2068}toncenter\u{2069} را همان‌طور که ربات آن نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.",
                    spec: new FieldSpec('کلید toncenter (اختیاری)', hint: "فروشگاه واریزها را از \u{2068}toncenter\u{2069} می‌خواند. بدون کلید هم کار می‌کند، ولی با یک درخواست در ثانیه که روی هاست اشتراکی با بقیه مشترک است. در تلگرام ربات \u{2068}@toncenter\u{2069} را باز کنید، از \u{2068}Manage API Keys\u{2069} یک کلید رایگان برای شبکه اصلی (\u{2068}Mainnet\u{2069}) بسازید و اینجا وارد کنید. رمزنگاری‌شده نگه داشته می‌شود.", ltr: true),
                ),
            ]),
            notes: [
                self::TRY_FIRST,
                "کیف پول باید مال خودتان باشد، نه آدرس واریز یک صرافی: آدرس صرافی روی \u{2068}TON\u{2069} بین همه کاربران آن مشترک است و صرافی واریز را فقط با کامنت خودش به حساب شما می‌نشاند؛ مشتری کامنت فروشگاه را می‌فرستد و پول از دست می‌رود",
                "گرام (\u{2068}GRAM\u{2069}) همان تون‌کوین سابق است: نام آن در ژوئن ۲۰۲۶ عوض شد و صرافی‌ها آن را با نماد \u{2068}GRAM\u{2069} نشان می‌دهند؛ نام شبکه همان \u{2068}TON\u{2069} مانده است",
                "کمی \u{2068}GRAM\u{2069} در کیف پول نگه دارید: بدون آن نمی‌توانید تتری را که جمع می‌شود جابه‌جا کنید",
                'کار زمان‌بندی‌شده فروشگاه باید هر دقیقه اجرا شود تا واریزها خودکار پیدا شوند؛ خود شبکه هر واریز را در چند ثانیه تایید می‌کند',
                self::ONE_SHOP,
                "مشتری باید کامنتی را که نشان داده می‌شود در انتقال بنویسد (در بعضی کیف پول‌ها نام آن «\u{2068}Memo\u{2069}» یا «\u{2068}Comment\u{2069}» است). واریزی که کامنت پرداخت را دارد و از مبلغ سفارش کمتر نیست خودکار تایید می‌شود",
                'مشتری باید همه مبلغ را یک‌جا بفرستد، بدون واریز آزمایشی: چند واریز با هم جمع زده نمی‌شود. اگر واریزی با کامنت پرداخت کمتر از مبلغ سفارش باشد، فروشگاه تا پایان مهلت منتظر واریز کامل می‌ماند و بعد پرداخت را برای بررسی شما نگه می‌دارد',
                'واریز بدون کامنت فقط وقتی خودکار تایید می‌شود که دقیقا همان مبلغ نشان‌داده‌شده برسد، با همه رقم‌های اعشار؛ واریزی که کامنت پرداخت دیگری را دارد این پرداخت را تایید نمی‌کند، حتی با همین مبلغ. بعضی صرافی‌ها کارمزد را از خود مبلغ کم می‌کنند: آن وقت مشتری هش تراکنش را در فروشگاه وارد می‌کند و پرداخت برای بررسی شما نگه داشته می‌شود',
                'هش تراکنش فقط نشان می‌دهد واریزی انجام شده، نه اینکه چه کسی آن را فرستاده: همه واریزهای یک آدرس را هر کسی می‌تواند ببیند. پیش از پذیرفتن پرداختی که با هش نگه داشته شده، مطمئن شوید واریز کار همان مشتری است',
                'هر صرافی کمترین مبلغ برداشتی دارد (برای تتر معمولا ۱ تا ۵ تتر) و بعضی صرافی‌ها تتر را روی این شبکه نمی‌فرستند. اگر سفارش‌های کوچک دارید، کمترین مبلغ این روش را بالاتر از آن بگذارید',
                'مبلغ هر سفارش به همین ارز خواسته می‌شود — قیمت خود پلن به این ارز، یا تومان سفارش به نرخ آن در «نرخ ارز» —؛ «تتر» یا «گرام» باید آنجا روشن باشد، وگرنه این روش به مشتری نشان داده نمی‌شود',
                self::timesNote('مبلغ و کامنت'),
                self::lateNote(),
                'با عوض کردن آدرس، پرداخت‌های باز قبلی همچنان روی آدرس قبلی پیگیری می‌شوند',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** @param array<string, mixed> $settings */
    private function network(array $settings): Network
    {
        return new TonNetwork(self::text($settings, 'api_key'), $this->http, $this->sleeper, $this->logger);
    }
}
