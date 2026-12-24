<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Sui;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Form;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientNameRule;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;

/**
 * The S-UI connector (alireza0's sing-box panel, 1.6.8 and later). A server's connection is the panel's address with its
 * web base path (`/app` unless the panel was set otherwise), an API token made on the panel's Admins page or an admin's
 * username and password (the same actions through the panel's own session API), and the shared options. Its client is
 * SuiProvider.
 */
final class SuiDriver implements PanelDriver
{
    private const KEY = 's-ui';

    /** A token as S-UI makes it: 32 letters and digits (common.Random(32)), shown once. */
    private const TOKEN_PATTERN = '/^[A-Za-z0-9]{32}\z/';

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'S-UI',
            description: 'پنل مدیریت sing-box با پروتکل‌هایی مثل VLESS، VMess، Trojan، Shadowsocks، Hysteria2 و TUIC. اتصال از طریق API پنل انجام می‌شود.',
            form: self::form(self::KEY, 'S-UI'),
            notes: [
                "نسخه 1.6.8 و بالاتر پشتیبانی می‌شود. پنل \u{2068}F-UI\u{2069} را با نوع «\u{2068}F-UI\u{2069}» اضافه کنید، نه «\u{2068}S-UI\u{2069}»: نوع سرور بعد از ذخیره عوض نمی‌شود.",
                'توکن API را در صفحه «ادمین‌ها» (Admins) پنل، بخش «توکن‌های API»، با انقضای 0 (بدون انقضا) بسازید (پیشنهادی)؛ یا با نام کاربری و رمز یک ادمین وصل شوید.',
                "آدرس پنل باید شامل مسیر پایه وب باشد (پیش‌فرض \u{2068}/app\u{2069})، مثل https://panel.example.com:2095/app",
                'S-UI در کانفیگ اینباندی که آدرس ندارد، نام هاستی را می‌گذارد که فروشگاه با آن به پنل وصل می‌شود؛ آدرس پنل را با دامنه‌ای بدهید که کاربرها هم به آن وصل می‌شوند، یا در پنل برای اینباندها آدرس تعیین کنید.',
                "اینباندهای \u{2068}mixed\u{2069}، \u{2068}socks\u{2069} و \u{2068}http\u{2069} را تنها نفروشید: وقتی سرویس آخرین کاربر یکی از آن‌ها تمام شود، شاید اینباند بدون رمز برای همه باز بماند. روی هر کدام یک کاربر از خودتان، بدون پایان، نگه دارید.",
                'رمزها و UUID هر کاربر را فروشگاه برای همه پروتکل‌های پنل می‌سازد.',
                'در S-UI لینک اشتراک هر کاربر نام اوست؛ فروشگاه به نام هر کاربر روی پنل یک بخش تصادفی اضافه می‌کند تا لینک قابل حدس نباشد. «تغییر لینک» آن بخش و رمزها را عوض می‌کند و اتصال‌های باز را می‌بندد.',
                'S-UI محدودیت دستگاه (IP) ندارد؛ تعداد کاربر پلن روی این سرور اعمال نمی‌شود و کاربر اضافه فروخته نمی‌شود.',
                'S-UI مدتی را که از اولین اتصال شروع می‌شود روزشمار حساب می‌کند؛ هر کسری از روز، یک روز کامل حساب می‌شود.',
            ],
            traits: [self::MARK => 'SU', self::VENDOR => 'alireza0', self::DOCS => 'https://github.com/alireza0/s-ui'] + $this->capabilities()->traits(),
        );
    }

    /** The connection's form, for the connector `$key` of the panel `$panel`: S-UI, or one built on it (FuiDriver). */
    public static function form(string $key, string $panel): Form
    {
        return new Form($key, [
            // Paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/app» reads «app/».
            // Refused: the API's own paths and the panel's pages after the web base path.
            PanelConnection::address(
                hint: "با مسیر پایه وب پنل (پیش‌فرض \u{2068}/app\u{2069})؛ بدون \u{2068}/apiv2\u{2069}، \u{2068}/api\u{2069} یا مسیر یکی از صفحه‌ها بعد از آن.",
                placeholder: 'https://panel.example.com:2095/app',
                pages: '#/(apiv2|api|login|inbounds|clients|outbounds|endpoints|services|rules|tls|basics|dns|admins|settings)(/|\z)#i',
                pagesRefusal: "فقط آدرس پایه پنل را وارد کنید؛ \u{2068}/apiv2\u{2069}، \u{2068}/api\u{2069} یا مسیر صفحه را از بعد مسیر پایه وب حذف کنید.",
            ),
            ...PanelCredentials::fields(
                token: 'توکن API',
                tokenHint: 'در صفحه «ادمین‌ها» (Admins) پنل، بخش «توکن‌های API»، توکنی با انقضای 0 (بدون انقضا) بسازید؛ توکن با انقضا فروشگاه را بعد از تمام شدن مدتش متوقف می‌کند. پنل توکن را فقط یک بار نشان می‌دهد. پیشنهاد می‌شود.',
                tokenPattern: self::TOKEN_PATTERN,
                tokenMismatch: "توکن API در {$panel} دقیقا 32 حرف و رقم انگلیسی است؛ آن را کامل و بدون فاصله کپی کنید.",
                loginHint: 'همان نام کاربری و رمزی که با آن وارد پنل می‌شوید.',
            ),
            ...PanelConnection::options(
                subscriptionHint: 'اگر لینک اشتراک باید از آدرس دیگری داده شود، پیشوند کامل تا پیش از نام کاربر را بدهید؛ خالی = از تنظیمات پنل.',
                subscriptionPlaceholder: 'https://sub.example.com/sub',
            ),
        ]);
    }

    /**
     * Inbounds are what a plan picks from. No IP limit: S-UI keeps none. Rotation: a new secret tail on the client's S-UI
     * name is a new subscription link (SuiName). A name is 1 to 51 letters, digits and `. _ -`: with its `~`-tail (13
     * more) it is S-UI's name — the subscription link's last part, sing-box's user name and the socks family's username —
     * of at most 64, the longest name the shop makes, and never a path's own `.` or `..`; and with no `~` of its own, its
     * tail is never mistaken. Its term from the first connection is whole days (wholeDayTerms), but its deadlines are
     * exact: no wholeDays, so a timed-out write is held to them. Configs: the links on the client's own row
     * (SuiProvider::configsOf()).
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(inbounds: true, linkRotation: true, names: new ClientNameRule(min: 1, max: 64 - SuiName::TAIL_LENGTH - 1, characters: 'A-Za-z0-9._-'), wholeDayTerms: true, configs: true, switches: true);
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);

        return new SuiProvider(new SuiClient($http, $connection, PanelCredentials::of($server)), $connection, $http->logger);
    }
}
