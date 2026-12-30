<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\OxaPay;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Toggle;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Rates\Enums\Currency;
use GuzzleHttp\ClientInterface;

/**
 * OxaPay (oxapay.com): crypto payments — the customer picks a coin and its network on OxaPay's page and sends it, OxaPay
 * confirms it on its chain and keeps it in the merchant's balance. It prices an invoice in no Toman, so its payments are
 * asked in US dollars (currency()): an order's exact dollar price where its plan has one, else its Toman at the shop's
 * dollar rate («نرخ ارز»). Its settings: the merchant API key, kept encrypted, and the test switch (`sandbox`) — OxaPay's
 * test invoices, opened with the same key, where no money moves.
 */
final class OxaPayDriver implements GatewayDriver
{
    public function __construct(
        private readonly ClientInterface $http,
        private readonly Encrypter $encrypter,
    ) {}

    public function key(): string
    {
        return OxaPayGateway::key();
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: $this->key(),
            label: 'OxaPay',
            description: "پرداخت با رمزارز در درگاه \u{2068}OxaPay\u{2069} (اکساپی): مشتری در صفحه \u{2068}OxaPay\u{2069} رمزارز و شبکه دلخواهش را انتخاب و واریز می‌کند و پس از تایید در شبکه، سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. مبلغ هر سفارش به دلار خواسته می‌شود: قیمت دلاری خود پلن اگر دارد، وگرنه تومان سفارش به نرخ «دلار آمریکا» در «نرخ ارز». کلید \u{2068}Merchant API\u{2069} را در داشبورد \u{2068}OxaPay\u{2069} (بخش \u{2068}Merchant Service\u{2069}) بسازید.",
            form: new Form($this->key(), [
                new Secret(
                    'api_key',
                    'api_key',
                    '',
                    pattern: '/^[\x21-\x7e]{16,255}$/D',
                    mismatch: "کلید \u{2068}Merchant API\u{2069} را همان‌طور که داشبورد \u{2068}OxaPay\u{2069} نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.",
                    missing: "کلید \u{2068}Merchant API\u{2069} درگاه \u{2068}OxaPay\u{2069} را وارد کنید.",
                    spec: new FieldSpec('کلید Merchant API', hint: "در داشبورد \u{2068}OxaPay\u{2069} (\u{2068}app.oxapay.com\u{2069}) بخش \u{2068}Merchant Service\u{2069} را باز کنید، فرم آن را پر کنید و \u{2068}Generate Merchant API Key\u{2069} را بزنید. کلید \u{2068}Payout\u{2069} و کلید \u{2068}General\u{2069} کلیدهای دیگری هستند و اینجا کار نمی‌کنند. فقط فروشگاه آن را دارد و رمزنگاری‌شده نگه داشته می‌شود.", ltr: true),
                ),
                new Toggle(
                    'sandbox',
                    'sandbox',
                    false,
                    spec: new FieldSpec('حالت آزمایشی (sandbox)', hint: "صفحه‌های پرداخت آزمایشی \u{2068}OxaPay\u{2069} با همین کلید: پولی جابه‌جا نمی‌شود، ولی پرداخت آزمایشی سفارش را واقعا تحویل می‌دهد. فقط برای آزمودن روشنش کنید."),
                ),
            ]),
            notes: [
                "مبلغ هر سفارش به دلار خواسته می‌شود — قیمت دلاری خود پلن، یا تومان سفارش به نرخ «دلار آمریکا» در «نرخ ارز» —؛ «دلار آمریکا» باید آنجا روشن باشد، وگرنه این روش به مشتری نشان داده نمی‌شود. \u{2068}OxaPay\u{2069} دلار را به رمزارزی که مشتری انتخاب می‌کند تبدیل می‌کند",
                "پرداخت کمتر از مبلغ سفارش هیچ‌وقت خودکار تحویل نمی‌شود و برای بررسی شما نگه داشته می‌شود، حتی اگر در داشبورد \u{2068}OxaPay\u{2069} کسری را مجاز کرده باشید. اگر پرداختی را در داشبورد \u{2068}OxaPay\u{2069} دستی بپذیرید هم تحویل آن در فروشگاه با تایید خود شماست",
                'فروشگاه صفحه پرداخت را ۶۰ دقیقه باز نگه می‌دارد؛ پرداختی که در شبکه دیده شده و منتظر تایید است تا تایید شدن صبر می‌کند',
                "کارمزد \u{2068}OxaPay\u{2069} از مبلغی که به حساب شما می‌رسد کم می‌شود، نه از مشتری. پول در موجودی حساب \u{2068}OxaPay\u{2069} شما می‌ماند تا خودتان آن را برداشت کنید",
                "رمزارزهایی که مشتری می‌تواند انتخاب کند همان‌هایی هستند که در \u{2068}Merchant Service\u{2069} پذیرفته‌اید",
                "لازم نیست آدرسی در داشبورد \u{2068}OxaPay\u{2069} وارد کنید: آدرس فروشگاه با هر پرداخت خودکار فرستاده می‌شود. اگر آنجا کلید را به چند \u{2068}IP\u{2069} محدود کرده‌اید، \u{2068}IP\u{2069} سرور فروشگاه را هم اضافه کنید",
                "پیش از عوض کردن کلید بگذارید پرداخت‌های باز تمام شوند. پرداخت‌هایی که با کلید قبلی باز شده‌اند، حتی اگر کلید تازه برای همان حساب \u{2068}OxaPay\u{2069} باشد، پرسیده نمی‌شوند تا کلید قبلی را برگردانید. اگر تا پایان «پرسیدن پس از بسته شدن صفحه» در «زمان‌بندی کارها» برنگردد، این پرداخت‌ها برای بررسی پشتیبانی نگه داشته می‌شوند و گروه گزارش‌ها خبردار می‌شود؛ آن‌ها را در داشبورد \u{2068}OxaPay\u{2069} ببینید",
                'پرداختی که در حالت آزمایشی باز شده، با خاموش شدن حالت آزمایشی بسته می‌شود و دیگر سفارشی را تحویل نمی‌دهد',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** «حالت آزمایشی» while the test switch is on: no real money moves; none otherwise (the key no screen shows). */
    public function summary(array $settings): ?string
    {
        return ($settings['sandbox'] ?? false) === true ? self::TEST_MODE : null;
    }

    /** US dollars: OxaPay prices an invoice in no Toman. */
    public function currency(array $settings): Currency
    {
        return Currency::USD;
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new OxaPayGateway(is_string($settings['api_key'] ?? null) ? $settings['api_key'] : '', ($settings['sandbox'] ?? false) === true, $this->http, $this->encrypter);
    }
}
