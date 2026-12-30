<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Bsc;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Modules\Bots\CurrentBot;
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
 * USDT (BEP20) sent straight to the owner's wallet on BNB Smart Chain, with no gateway between: the shop finds each
 * transfer on the network by its exact amount (ChainGateway, BscNetwork). Its settings: the wallet's address and,
 * optionally, the address of a node of the owner's own — a secret, since a provider writes its key in it.
 *
 * That node is the main shop's alone: an address the server then calls, and one whose word moves the reading of a wallet
 * every shop of the installation may share. An agent's shop's form has no such field, as it has no other of the owner's
 * settings: a save that sends one is refused (WithoutNode), and one kept on an agent's method is not read into its
 * settings, so its payments are read from the public nodes.
 */
final class BscChainDriver implements GatewayDriver
{
    use ChainDriver;

    /** The key a method's row is stored under (payment_methods.driver). */
    public const KEY = 'bscchain';

    private const COINS = [Currency::USDT];

    private const NODE = 'node_url';

    /** A node's address: https, a host, a port up to 65535, and what a provider writes after it; no login in it and no fragment. */
    private const NODE_URL = '~^https://[a-z0-9.-]+(:(?!0)(?:\d{1,4}|[1-5]\d{4}|6[0-4]\d{3}|65[0-4]\d{2}|655[0-2]\d|6553[0-5]))?([/?][!-"$-?A-\~]*)?$~Di';

    public function __construct(
        private readonly ClientInterface $http,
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
            label: "واریز مستقیم روی شبکه \u{2068}BNB Smart Chain\u{2069}",
            description: "پرداخت با تتر (\u{2068}USDT-BEP20\u{2069}) بدون درگاه واسط: مشتری تتر را مستقیم به کیف پول خود شما می‌فرستد، فروشگاه واریز را در شبکه پیدا می‌کند و سفارش بدون رسید و بدون بررسی شما تحویل می‌شود. مبلغ هر پرداخت چند رقم اعشار مخصوص خودش دارد تا فروشگاه آن را از بقیه بشناسد.",
            form: $this->form(),
            notes: [
                self::TRY_FIRST,
                'کیف پول باید مال خودتان باشد، نه آدرس واریز یک صرافی: صرافی ممکن است آدرس را عوض کند، واریز کوچک را نپذیرد یا انتقال داخلی خودش را اصلا در شبکه ثبت نکند',
                self::ONE_SHOP,
                "کمی \u{2068}BNB\u{2069} در کیف پول نگه دارید: بدون آن نمی‌توانید تتری را که جمع می‌شود جابه‌جا کنید",
                'کار زمان‌بندی‌شده فروشگاه باید هر دقیقه اجرا شود تا واریزها خودکار پیدا شوند. اگر بیش از یک ساعت اجرا نشود، فروشگاه واریزهای آن مدت را خودش پیدا نمی‌کند و مشتری باید هش تراکنش را در فروشگاه وارد کند',
                'مشتری باید دقیقا همان مبلغی را بفرستد که نشان داده می‌شود، با همه رقم‌های اعشار. بعضی صرافی‌ها کارمزد را از خود مبلغ کم می‌کنند و مبلغ دیگری می‌رسد: چنین واریزی خودکار تایید نمی‌شود؛ مشتری هش تراکنش را در فروشگاه وارد می‌کند و پرداخت برای بررسی شما نگه داشته می‌شود',
                'هش تراکنش فقط نشان می‌دهد واریزی انجام شده، نه اینکه چه کسی آن را فرستاده: همه واریزهای یک آدرس را هر کسی می‌تواند ببیند. پیش از پذیرفتن پرداختی که با هش نگه داشته شده، مطمئن شوید واریز کار همان مشتری است',
                'هر صرافی کمترین مبلغ برداشتی دارد (برای تتر روی این شبکه معمولا ۵ تتر). اگر سفارش‌های کوچک دارید، کمترین مبلغ این روش را بالاتر از آن بگذارید',
                "همین آدرس روی شبکه‌های دیگر (مثل \u{2068}Ethereum\u{2069} یا \u{2068}Polygon\u{2069}) هم مال شماست، ولی فروشگاه فقط \u{2068}BNB Smart Chain\u{2069} را می‌بیند: تتری که روی شبکه دیگری بیاید پیدا نمی‌شود و باید خودتان به آن رسیدگی کنید",
                'مبلغ هر سفارش به تتر خواسته می‌شود — قیمت خود پلن به تتر، یا تومان سفارش به نرخ آن در «نرخ ارز» —؛ «تتر» باید آنجا روشن باشد، وگرنه این روش به مشتری نشان داده نمی‌شود',
                self::timesNote('مبلغ'),
                self::lateNote(),
                'با عوض کردن آدرس، پرداخت‌های باز قبلی همچنان روی آدرس قبلی پیگیری می‌شوند',
            ],
            traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false],
        );
    }

    /** The form of the shop the work is in (CurrentBot): the main one's with the owner's node, an agent's without. */
    private function form(): Form
    {
        $address = $this->addressField(
            "این آدرس کیف پول این شبکه نیست. آدرس با \u{2068}0x\u{2069} شروع می‌شود و بعد از آن ۴۰ حرف و رقم دارد. اگر آدرس شما همین شکل را دارد، احتمالا یکی از حرف‌ها یا رقم‌هایش اشتباه است؛ آن را دوباره از بخش دریافت کیف پول خود کپی کنید، نه از صفحه خود تتر.",
            new FieldSpec('آدرس کیف پول', hint: "آدرس دریافت روی شبکه \u{2068}BNB Smart Chain (BEP20)\u{2069}، از بخش دریافت (\u{2068}Receive\u{2069}) کیف پول شخصی خودتان. آن را از فهرست تراکنش‌ها کپی نکنید. فروشگاه هیچ‌وقت کلید خصوصی یا کلمات بازیابی کیف پول را نمی‌خواهد؛ آن‌ها را هیچ جا وارد نکنید.", placeholder: '0x…', ltr: true),
        );
        if (!CurrentBot::isMain()) {
            return new Form(self::KEY, [new WithoutNode($address, self::NODE)]);
        }

        return new Form(self::KEY, [$address, new Secret(
            self::NODE,
            self::NODE,
            '',
            pattern: self::NODE_URL,
            mismatch: "آدرس کامل نود را همان‌طور که سرویس‌دهنده نشان می‌دهد کپی کنید؛ باید با \u{2068}https://\u{2069} شروع شود، فاصله و حروف فارسی ندارد و اگر پورت دارد، پورت آن بین \u{2068}1\u{2069} تا \u{2068}65535\u{2069} است.",
            spec: new FieldSpec('آدرس نود اختصاصی (اختیاری)', hint: "فروشگاه واریزها را از نودهای عمومی شبکه می‌خواند و بدون این آدرس هم کار می‌کند. اگر هاست شما به آن‌ها وصل نمی‌شود یا فروشگاه شلوغ است، از سرویسی مثل \u{2068}NodeReal\u{2069} یک آدرس برای \u{2068}BSC Mainnet\u{2069} بگیرید و اینجا وارد کنید؛ باید \u{2068}eth_getLogs\u{2069} را تا \u{2068}4000\u{2069} بلاک در هر درخواست جواب بدهد. فقط آدرس سرویسی را بگذارید که به آن اعتماد دارید: واریزها اول از همین نود خوانده می‌شود و هر وقت نودهای خود \u{2068}BNB Chain\u{2069} جواب ندهند، فروشگاه فقط با حرف همین نود پرداخت را تایید می‌کند. این آدرس هنگام ذخیره امتحان نمی‌شود و اگر اشتباه باشد، تا وقتی آن را درست نکنید هیچ مشتری‌ای نمی‌تواند با این روش پرداخت کند؛ پس بعد از ذخیره، اول خودتان یک واریز کوچک را امتحان کنید. چون کلید شما داخل آدرس است، رمزنگاری‌شده نگه داشته می‌شود.", ltr: true),
        )]);
    }

    /** @param array<string, mixed> $settings */
    private function network(array $settings): Network
    {
        return new BscNetwork(self::text($settings, self::NODE), $this->http, $this->logger);
    }
}
