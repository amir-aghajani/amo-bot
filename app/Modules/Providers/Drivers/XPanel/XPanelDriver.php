<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\XPanel;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;

/**
 * The X-Panel connector (XPanelClient::FLOOR and later): the panel that sells SSH accounts, which its makers no longer
 * update. A server's connection is the panel's address (its scheme, host and port: the API is at the root, not under
 * /cp), an API token — the one way in —, the host its customers connect to when it is not the address's
 * (CustomerHost, `meta.customer_host`), and the shared options but for the subscription links' prefix: the panel has no
 * such links. Its client is XPanelProvider.
 */
final class XPanelDriver implements PanelDriver
{
    private const KEY = 'x-panel';

    /** The field of the host customers connect to, kept in `meta`. */
    private const CUSTOMER_HOST = 'customer_host';

    /** A token as the panel makes one: the unix time and 15 capitals and digits. */
    private const TOKEN_PATTERN = '/^[A-Za-z0-9]{20,64}$/D';

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'X-Panel',
            description: "پنل \u{2068}X-Panel\u{2069} برای فروش اکانت \u{2068}SSH\u{2069}: هر مشتری یک نام کاربری و رمز با حجم، زمان و تعداد کاربر خودش می‌گیرد. سازنده‌های این پنل به‌روزرسانی آن را تمام کرده‌اند و دیگر هیچ اصلاحی، حتی اصلاح امنیتی، برایش نمی‌آید.",
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/cp» reads «cp/».
                PanelConnection::address(
                    hint: "آدرس پنل با پورت آن و بدون \u{2068}/cp\u{2069} (مثل \u{2068}https://panel.example.com:8082\u{2069}). تا می‌شود \u{2068}https\u{2069} بدهید: روی \u{2068}http\u{2069} توکن و رمز مشتری‌ها رمزنگاری نمی‌شوند.",
                    placeholder: 'https://panel.example.com:8082',
                    pages: '#/(cp|api|login|dashboard|users|settings|documents)(/|\z)#i',
                    pagesRefusal: "فقط آدرس و پورت پنل را وارد کنید؛ \u{2068}/cp\u{2069}، \u{2068}/api\u{2069} و مسیر صفحه‌ها را حذف کنید.",
                ),
                ...PanelCredentials::fields(
                    token: "توکن \u{2068}API\u{2069}",
                    tokenHint: "در پنل از «تنظیمات» › \u{2068}API\u{2069} یک توکن بسازید و در خانه \u{2068}IP\u{2069} مجاز، \u{2068}IP\u{2069} هاست فروشگاه را بنویسید (پنل فقط یک \u{2068}IP\u{2069} می‌گیرد). \u{2068}0.0.0.0/0\u{2069} یعنی از همه جا.",
                    tokenPattern: self::TOKEN_PATTERN,
                    tokenMismatch: "توکن \u{2068}API\u{2069} باید کامل باشد: فقط حروف انگلیسی و رقم، همان که در صفحه \u{2068}API\u{2069} پنل دیده می‌شود.",
                    loginHint: null,
                ),
                new CustomerHost(self::CUSTOMER_HOST, 'meta.' . self::CUSTOMER_HOST, spec: new FieldSpec(
                    'آدرس اتصال مشتری',
                    hint: "هاستی که مشتری با آن وصل می‌شود، وقتی با هاست آدرس پنل فرق دارد: نام هاست یا \u{2068}IP\u{2069}، بدون \u{2068}http://\u{2069} و بدون پورت. خالی = هاست آدرس پنل.",
                    placeholder: 'ssh.example.com',
                    ltr: true,
                )),
                ...PanelConnection::options(null),
            ]),
            notes: [
                "سازنده‌های \u{2068}X-Panel\u{2069} این پنل را کنار گذاشته‌اند: دیگر هیچ اصلاحی، حتی اصلاح امنیتی، نمی‌گیرد. پنل تازه‌ای که معرفی می‌کنند (\u{2068}X-NET\u{2069}) محصول دیگری است و با این اتصال کار نمی‌کند.",
                "نسخه \u{2068}" . XPanelClient::FLOOR . "\u{2069} و بالاتر پشتیبانی می‌شود. فقط اکانت‌های \u{2068}SSH\u{2069} فروخته می‌شوند؛ \u{2068}API\u{2069} این پنل راهی برای کاربرهای \u{2068}sing-box\u{2069} ندارد.",
                "پنل را با \u{2068}https\u{2069} بدهید و در صفحه \u{2068}API\u{2069} پنل، \u{2068}IP\u{2069} مجاز توکن را \u{2068}IP\u{2069} هاست فروشگاه بگذارید: هر کس توکن را داشته باشد همه کاربرهای پنل را با رمزشان می‌بیند و می‌تواند حذف کند.",
                "لینک اشتراک ندارد: «تحویل سرویس» را روی «نام کاربری و رمز» یا «کانفیگ» بگذارید. «کانفیگ» همان لینک‌های \u{2068}ssh://\u{2069} صفحه کاربرهای پنل است (پورت مستقیم، \u{2068}TLS\u{2069} و \u{2068}Dropbear\u{2069})، با هاست و پورت. با «نام کاربری و رمز» تنها، هاست و پورت را خودتان به مشتری بگویید.",
                'پنل هر سه لینک را می‌نویسد، چه آن سرویس روی سرور روشن باشد چه نباشد: لینکی که پورتش بسته است وصل نمی‌شود.',
                "پایان سرویس در این پنل فقط تاریخ است: هر سرویس نیمه‌شب تمام می‌شود، تا یک روز دیرتر از زمان دقیقش و نه زودتر. اگر زبان پنل فارسی نباشد، ساعت پنل \u{2068}UTC\u{2069} است و پایان تا سه ساعت و نیم دیرتر هم می‌شود.",
                "زمان از اولین اتصال پشتیبانی می‌شود، به شرطی که پنل اتصال‌ها را ببیند؛ برای همین محدودیت چندکاربره را در پنل روشن نگه دارید. اگر هم آن و هم محاسبه ترافیک خاموش باشند، زمان چنین سرویسی هیچ‌وقت شروع نمی‌شود و سرویس هیچ‌وقت تمام نمی‌شود؛ اگر فقط محدودیت چندکاربره خاموش باشد، این برای مشتری‌ای پیش می‌آید که فقط با \u{2068}Dropbear\u{2069} وصل می‌شود. مدت سرویسی که هنوز منتظر اولین اتصال است در پنل عوض نمی‌شود: اگر تمدید یا تغییری مدت آن را عوض کند، زمانش از همان لحظه شمرده می‌شود.",
                "تعداد کاربر پلن همان \u{2068}multiuser\u{2069} پنل است و اتصال‌های هم‌زمان را می‌شمارد: با یک اتصال بیشتر، پنل همه اتصال‌های آن مشتری را قطع می‌کند. این کار فقط وقتی انجام می‌شود که محدودیت چندکاربره در تنظیمات پنل روشن باشد؛ مالک پنل می‌تواند خاموشش کند.",
                'مصرف در این پنل تخمینی است: پنل ترافیک را نمونه‌برداری می‌کند و با مصرف واقعی فرق دارد. پس پلن «پرداخت به ازای مصرف» روی این سرور با همین تخمین حساب می‌شود. اگر محاسبه ترافیک در پنل خاموش باشد، مصرف همیشه صفر می‌ماند و حجم تمام نمی‌شود.',
                "نام سرویس روی این پنل یک اکانت لینوکس است: حروف کوچک انگلیسی، رقم، \u{2068}_\u{2069} و \u{2068}-\u{2069}، تا 32 کاراکتر همراه پیشوند؛ نامی که مشتری می‌نویسد تا 29 کاراکتر است و \u{2068}root\u{2069} در آن نیست (پنل اتصال‌های چنین نامی را نمی‌شمارد). هر اکانتی که فروشگاه می‌سازد پیشوند \u{2068}" . XPanelNames::PREFIX . "\u{2069} دارد تا با اکانت‌های خود سرور یکی نشود، چون پنل رمز اکانت هم‌نام را عوض و در پایان حذفش می‌کند. خودتان روی سرور اکانتی با این پیشوند نسازید.",
                "«تغییر لینک» رمز تازه می‌دهد و اتصال‌های باز را قطع می‌کند، جز اتصال \u{2068}Dropbear\u{2069}؛ نام کاربری همان می‌ماند.",
                "اگر روی سرور \u{2068}Dropbear\u{2069} نصب است: پنل اتصال باز آن را قطع نمی‌کند. مشتری‌ای که با آن وصل است، بعد از تمام شدن حجم یا زمان، خاموش شدن، حذف یا «تغییر لینک» هم تا وقتی خودش قطع نشده وصل می‌ماند؛ فقط دوباره نمی‌تواند وارد شود.",
                'پنل نمی‌گوید اکانت لینوکس واقعا ساخته شده یا نه. پیش از فروش، یک سرویس بسازید و خودتان با آن وصل شوید.',
            ],
            traits: [self::MARK => 'XP', self::VENDOR => 'xpanel-cp', self::DOCS => 'https://github.com/xpanel-cp/XPanel-SSH-User-Management'] + $this->capabilities()->traits(),
        );
    }

    /**
     * A server is sold whole: the panel has nothing to pick from. A user gets a username and password (credentials),
     * which a new server hands over until its owner chooses (delivery), and the `ssh://` links the panel's own page
     * writes for it (configs), never a subscription link (noLinks). Its `multiuser` holds its simultaneous connections
     * (ipLimit), a new password is the rotation, and it is switched off and on (switches). Its end is a date alone
     * (wholeDays; XPanelTerm). A name is a Linux account's (XPanelNames).
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(
            linkRotation: true,
            ipLimit: true,
            names: XPanelNames::rule(),
            wholeDays: true,
            noLinks: "پنل \u{2068}X-Panel\u{2069} لینک اشتراک ندارد: «تحویل سرویس» این سرور را روی «نام کاربری و رمز» یا «کانفیگ» بگذارید.",
            configs: true,
            credentials: true,
            switches: true,
            delivery: Delivery::Credentials,
        );
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);
        $host = $server->meta[self::CUSTOMER_HOST] ?? null;

        return new XPanelProvider(
            new XPanelClient($http, $connection, PanelCredentials::of($server)),
            is_string($host) && $host !== '' ? $host : trim((string) parse_url($connection->baseUrl, PHP_URL_HOST), '[]'),
            $http->logger,
        );
    }
}
