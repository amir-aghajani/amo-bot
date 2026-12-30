<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\CoinPayments;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Choice;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Rates\Enums\Currency;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * CoinPayments (coinpayments.net), its new platform: crypto payments — the customer picks a coin on CoinPayments' page
 * and sends it, CoinPayments confirms it on its chain and credits the merchant's balance. It prices an invoice in no
 * Toman, so its payments are asked in US dollars (currency()): an order's exact dollar price where its plan has one, else
 * its Toman at the shop's dollar rate («نرخ ارز»). Its settings: the instance the account is on, and an API integration's
 * client id and client secret, the secret kept encrypted. Its test coin works on a live account, so it has no test mode.
 */
final class CoinPaymentsDriver implements GatewayDriver
{
    public function __construct(
        private readonly ClientInterface $http,
        private readonly Encrypter $encrypter,
        private readonly LoggerInterface $logger,
    ) {}

    public function key(): string
    {
        return CoinPaymentsGateway::key();
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: $this->key(),
            label: 'CoinPayments',
            description: "پرداخت با رمزارز در درگاه \u{2068}CoinPayments\u{2069} (کوین‌پیمنتز): مشتری در صفحه \u{2068}CoinPayments\u{2069} رمزارز دلخواهش را انتخاب و واریز می‌کند و پس از تایید نهایی، سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. مبلغ هر سفارش به دلار خواسته می‌شود: قیمت دلاری خود پلن اگر دارد، وگرنه تومان سفارش به نرخ «دلار آمریکا» در «نرخ ارز». حساب تجاری تاییدشده در نسخه جدید \u{2068}CoinPayments\u{2069} لازم است.",
            form: new Form($this->key(), [
                new Choice(
                    'instance',
                    'instance',
                    'a',
                    array_keys(CoinPaymentsGateway::API),
                    refusal: 'سرور حساب را از فهرست انتخاب کنید.',
                    spec: new FieldSpec('سرور حساب', hint: "حرف اول آدرس داشبورد شما پس از ورود به \u{2068}CoinPayments\u{2069}: اگر آدرس \u{2068}a-dashboard.coinpayments.net\u{2069} است، \u{2068}A\u{2069} را انتخاب کنید.", options: ['a' => 'A', 'b' => 'B', 'c' => 'C'], ltr: true),
                ),
                new Text(
                    'client_id',
                    'client_id',
                    '',
                    label: "شناسه \u{2068}Client ID\u{2069}",
                    max: 255,
                    required: true,
                    pattern: '/^[\x21-\x7e]+$/D',
                    mismatch: "\u{2068}Client ID\u{2069} را همان‌طور که داشبورد \u{2068}CoinPayments\u{2069} نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.",
                    spec: new FieldSpec("شناسه \u{2068}Client ID\u{2069}", hint: "در داشبورد \u{2068}CoinPayments\u{2069}، بخش \u{2068}Integrations › Add Integration › API Integrations\u{2069} یک اتصال بسازید و \u{2068}Client ID\u{2069} آن را اینجا بگذارید.", ltr: true),
                ),
                new Secret(
                    'client_secret',
                    'client_secret',
                    '',
                    pattern: '/^[\x21-\x7e]{8,255}$/D',
                    mismatch: "\u{2068}Client Secret\u{2069} را همان‌طور که داشبورد \u{2068}CoinPayments\u{2069} نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.",
                    missing: "\u{2068}Client Secret\u{2069} درگاه \u{2068}CoinPayments\u{2069} را وارد کنید.",
                    spec: new FieldSpec("کلید \u{2068}Client Secret\u{2069}", hint: "کلید همان اتصال؛ داشبورد \u{2068}CoinPayments\u{2069} آن را فقط یک بار، هنگام ساخت، نشان می‌دهد. فقط فروشگاه آن را دارد و رمزنگاری‌شده نگه داشته می‌شود.", ltr: true),
                ),
            ]),
            notes: [
                "طبق قوانین خود \u{2068}CoinPayments\u{2069}، ساکنان و شهروندان چند کشور، از جمله ایران، نمی‌توانند در آن حساب داشته باشند، و گرفتن پرداخت فقط با حساب تجاری (\u{2068}Business\u{2069}) تاییدشده ممکن است. اگر این شرایط را ندارید، این روش برای شما نیست",
                "در داشبورد \u{2068}CoinPayments\u{2069} (نسخه جدید، نه \u{2068}Legacy\u{2069}) به \u{2068}Integrations › Add Integration › API Integrations\u{2069} بروید، یک اتصال با اجازه ساختن و دیدن فاکتور بسازید و \u{2068}Client ID\u{2069} و \u{2068}Client Secret\u{2069} آن را اینجا وارد کنید. «سرور حساب» حرف اول آدرس همان داشبورد است",
                "در \u{2068}Payment Settings\u{2069} حساب، رمزارزهایی را که می‌پذیرید روشن کنید و روش تسویه را روی \u{2068}To Balance\u{2069} نگه دارید؛ با تسویه زمان‌بندی‌شده ممکن است تحویل سفارش تا زمان تسویه عقب بیفتد",
                "رمزارز آزمایشی \u{2068}LTCT\u{2069} را در \u{2068}Payment Settings\u{2069} خاموش کنید: ارزشی ندارد و تا روشن باشد، هر کسی می‌تواند فاکتور واقعی را با آن پرداخت کند. فروشگاه این رمزارز را پول حساب نمی‌کند: سفارش تحویل نمی‌شود و پرداخت‌نشده می‌ماند. اگر روی همان فاکتور رمزارز واقعی هم رسیده باشد، پرداخت برای بررسی شما نگه داشته می‌شود",
                "\u{2068}CoinPayments\u{2069} از باز شدن صفحه پرداخت ۶۰ دقیقه وقت می‌دهد و واریز باید در همین مدت در شبکه تایید هم بشود. واریزی که دیرتر تایید شود به فروشگاه نمی‌رسد: \u{2068}CoinPayments\u{2069} آن را به خود مشتری برمی‌گرداند و سفارش تحویل نمی‌شود",
                "پول برگشتی خودکار به مشتری نمی‌رسد: \u{2068}CoinPayments\u{2069} برایش ایمیلی می‌فرستد و مشتری باید از همان ایمیل پولش را پس بگیرد. کارمزد شبکه هم از آن کم می‌شود. برای همین \u{2068}CoinPayments\u{2069} هنگام پرداخت نام و ایمیل مشتری را می‌پرسد و اگر ایمیل اشتباه باشد، مشتری از برگشت پول باخبر نمی‌شود. اگر مشتری سراغ پولش را گرفت، بگویید ایمیلش را ببیند",
                "اگر مشتری کمتر از مبلغ واریز کند، درصد کسری مجازی که در \u{2068}Payment Settings\u{2069} گذاشته‌اید تعیین می‌کند پرداخت کامل حساب شود یا نه، و فروشگاه پرداختی را که \u{2068}CoinPayments\u{2069} کامل بداند تحویل می‌دهد. اگر کسری نمی‌پذیرید، آن را صفر بگذارید",
                "آدرس سایت فروشگاه باید با \u{2068}https\u{2069} شروع شود، وگرنه صفحه پرداخت باز نمی‌شود. لازم نیست آدرسی در داشبورد وارد کنید: فروشگاه آن را با هر پرداخت می‌فرستد",
                "اگر در اتصال \u{2068}Allowed IPs\u{2069} را پر کرده‌اید، \u{2068}IP\u{2069} سرور فروشگاه را هم اضافه کنید. ساعت سرور فروشگاه هم باید دقیق باشد: \u{2068}CoinPayments\u{2069} درخواستی را که بیش از یک دقیقه اختلاف ساعت داشته باشد نمی‌پذیرد",
                'مبلغ به دلار خواسته می‌شود، پس «دلار آمریکا» باید در «نرخ ارز» روشن باشد و نرخ داشته باشد، وگرنه این روش به مشتری نشان داده نمی‌شود',
                "اگر \u{2068}Client ID\u{2069} یا سرور حساب را عوض کنید، پرداخت‌هایی که با حساب قبلی باز شده‌اند پرسیده نمی‌شوند تا حساب قبلی را برگردانید، و اگر تا پایان «پرسیدن پس از بسته شدن صفحه» در «زمان‌بندی کارها» برنگردد برای بررسی پشتیبانی نگه داشته می‌شوند. بهتر است پیش از آن بگذارید پرداخت‌های باز تمام شوند",
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** None: its settings say which account it is, and it has no test mode. */
    public function summary(array $settings): ?string
    {
        return null;
    }

    /** US dollars: CoinPayments prices an invoice in no Toman. */
    public function currency(array $settings): Currency
    {
        return Currency::USD;
    }

    public function gateway(array $settings): GatewayInterface
    {
        $text = static fn(string $key): string => is_string($settings[$key] ?? null) ? $settings[$key] : '';

        return new CoinPaymentsGateway($text('instance'), $text('client_id'), $text('client_secret'), $this->http, $this->encrypter, $this->logger);
    }
}
