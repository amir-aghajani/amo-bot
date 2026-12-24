<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Wui;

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
 * The W-UI connector (WuiClient::FLOOR and later): AbolfazlTafakori's panel for selling access to WireGuard, AmneziaWG,
 * OpenVPN and other tunnels. A server's connection is the panel's address with its secret path, an API token — the
 * owner's or an operator's, the one way in — and the shared options. Its client is WuiProvider.
 */
final class WuiDriver implements PanelDriver
{
    private const KEY = 'w-ui';

    /**
     * A token as the panel makes one: `wui_` (the owner's) or `wuo_` (an operator's) and 32 random bytes in base64url.
     */
    private const TOKEN_PATTERN = '/^wu[io]_[A-Za-z0-9_-]{20,250}$/D';

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'W-UI',
            description: "پنل \u{2068}W-UI\u{2069} برای فروش دسترسی به تونل‌های \u{2068}WireGuard\u{2069}، \u{2068}AmneziaWG\u{2069}، \u{2068}OpenVPN\u{2069}، \u{2068}L2TP\u{2069}، \u{2068}IKEv2\u{2069}، \u{2068}OpenConnect\u{2069}، \u{2068}Xray\u{2069} و چند پروتکل دیگر. اینجا هر تونل پنل (\u{2068}Interface\u{2069}) یک اینباند قابل فروش است و هر پلن می‌تواند چند تونل را با یک حجم، یک زمان و یک لینک با هم بدهد.",
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/api» reads «api/».
                PanelConnection::address(
                    hint: "آدرسی که پنل با آن باز می‌شود، همراه مسیر مخفی آن و بدون نام صفحه‌ها (مثل \u{2068}https://vpn.example.com:2053/k3x9\u{2069}).",
                    placeholder: 'https://vpn.example.com:2053/k3x9',
                    pages: '#/(api|login|clients|interfaces|settings)(/|\z)#i',
                    pagesRefusal: "فقط آدرس پنل و مسیر مخفی آن را وارد کنید؛ مسیر صفحه‌ها مثل \u{2068}/login\u{2069}، \u{2068}/clients\u{2069}، \u{2068}/settings\u{2069} یا \u{2068}/api\u{2069} را حذف کنید.",
                ),
                ...PanelCredentials::fields(
                    token: "توکن \u{2068}API\u{2069}",
                    tokenHint: "توکن مالک پنل (\u{2068}wui_…\u{2069}) را در پنل از \u{2068}Settings\u{2069} › \u{2068}Authentication\u{2069} › \u{2068}API Token\u{2069} بسازید، یا توکن یک ادمین یا ریسلر (\u{2068}wuo_…\u{2069}) را که مالک یا ادمین پنل ساخته بدهید. پنل توکن را فقط یک بار نشان می‌دهد.",
                    tokenPattern: self::TOKEN_PATTERN,
                    tokenMismatch: "توکن \u{2068}API\u{2069} باید کامل باشد و با \u{2068}wui_\u{2069} یا \u{2068}wuo_\u{2069} شروع شود.",
                    loginHint: null,
                ),
                ...PanelConnection::options(
                    subscriptionHint: "اگر لینک اشتراک باید از آدرس دیگری داده شود، پیشوند کامل تا پیش از توکن را بدهید؛ خالی = همان که در \u{2068}Settings\u{2069} › \u{2068}Subscription\u{2069} پنل تنظیم شده.",
                    subscriptionPlaceholder: 'https://sub.example.com/subscribe',
                ),
            ]),
            notes: [
                "نسخه \u{2068}" . WuiClient::FLOOR . "\u{2069} و بالاتر پشتیبانی می‌شود.",
                "فقط با توکن \u{2068}API\u{2069} وصل می‌شود. توکن مالک (\u{2068}wui_…\u{2069}) همه پنل را می‌بیند؛ اگر مالک در پنل پورت جدا دارد، آدرس همان پورت را بدهید. توکن ادمین یا ریسلر (\u{2068}wuo_…\u{2069}) فقط مشتری‌ها و تونل‌های خودش را می‌بیند و اگر هنگام ساختن مدتی برایش ندهید بعد از 90 روز از کار می‌افتد؛ مدت \u{2068}0\u{2069} یعنی بدون پایان.",
                "هر حدی که مالک برای ادمین یا ریسلر گذاشته روی فروش‌های این سرور هم هست: ظرفیت کاربر، حجم، مدت حساب و قانون‌های فروش (\u{2068}Sales rules\u{2069}). اگر شمارش کاربرهایش روی \u{2068}Units spent\u{2069} است، تمدید و «تغییر لینک» هم از ظرفیتش کم می‌کنند و یک تمدید ممکن است دو بار حساب شود؛ \u{2068}Seats at once\u{2069} این هزینه را ندارد.",
                "در پنل، بخش \u{2068}Settings\u{2069} › \u{2068}Subscription\u{2069}، سرویس اشتراک را روشن کنید؛ روی پنل تازه خاموش است و بدون آن لینک اشتراکی در کار نیست.",
                "تعداد کاربر پلن همان \u{2068}Users\u{2069} مشتری در پنل است (حداکثر 50): برای هر کاربر روی هر تونل یک فایل جدا ساخته می‌شود و هر فایل همزمان روی یک دستگاه کار می‌کند. روی تونل‌های \u{2068}Xray\u{2069}، \u{2068}sing-box\u{2069} و \u{2068}MASQUE\u{2069} خود پنل، تعداد فایل‌ها همین است ولی پنل استفاده همزمان از یک فایل را قطع نمی‌کند.",
                'زمان از اولین اتصال پشتیبانی می‌شود، با روزهای کامل: مدت کمتر از یک روز یک روز کامل می‌شود. مشتری‌ای که یک بار وصل شده دیگر در انتظار اولین اتصال نمی‌ماند و زمان تمدیدش از همان لحظه تمدید شمرده می‌شود.',
                "«کانفیگ» جدا فقط برای تونل‌های \u{2068}WireGuard\u{2069} (به شکل لینک \u{2068}wireguard://\u{2069} برای اپ‌های پروکسی) و \u{2068}Xray\u{2069} هست. فایل و مشخصات \u{2068}AmneziaWG\u{2069}، \u{2068}OpenVPN\u{2069}، \u{2068}L2TP\u{2069}، \u{2068}PPTP\u{2069}، \u{2068}IKEv2\u{2069}، \u{2068}OpenConnect\u{2069} و پروتکل‌های \u{2068}sing-box\u{2069} فقط در صفحه لینک اشتراک است؛ سروری که این‌ها را می‌فروشد باید لینک اشتراک تحویل بدهد. تونلی که روی نود \u{2068}3x-ui\u{2069} یا \u{2068}Pasarguard\u{2069} است هم همین را می‌خواهد: لینک آن چند ثانیه بعد از فروش آماده می‌شود و لحظه خرید کانفیگی برای تحویل نیست.",
                "«تغییر لینک» لینک اشتراک و کلیدها و رمزهای همه فایل‌ها را عوض می‌کند؛ مشتری باید فایل‌های تازه را از لینک تازه بگیرد. روی سرویسی که فایل \u{2068}Xray\u{2069}، \u{2068}sing-box\u{2069}، \u{2068}MASQUE\u{2069} یا \u{2068}IKEv2\u{2069} دارد همه فایل‌ها از نو و فقط به تعداد کاربر پلن ساخته می‌شوند؛ فایل‌هایی که خودتان در پنل بیشتر از آن اضافه کرده‌اید حذف می‌شوند.",
                "مشتری‌ای که از نود \u{2068}3x-ui\u{2069} یا \u{2068}Pasarguard\u{2069} به \u{2068}W-UI\u{2069} آورده شده «تغییر لینک» ندارد و حذفش دو بار زدن می‌خواهد.",
                "نام تکراری در \u{2068}W-UI\u{2069} مجاز است؛ نام مشتری‌هایی را که فروشگاه ساخته عوض نکنید و مشتری دیگری با همان نام نسازید، وگرنه فروشگاه سرویس را پیدا نمی‌کند.",
                'توکن این سرور را با توکن ادمین یا ریسلر دیگری عوض نکنید و مشتری‌های فروشگاه را در پنل به ادمین یا ریسلر دیگری ندهید: هر کدام فقط مشتری‌های خودش را می‌بیند و فروشگاه بقیه سرویس‌ها را حذف‌شده حساب می‌کند.',
            ],
            traits: [self::MARK => 'WU', self::VENDOR => 'AbolfazlTafakori', self::DOCS => 'https://github.com/AbolfazlTafakori/w-ui'] + $this->capabilities()->traits(),
        );
    }

    /**
     * Its tunnels are what a plan picks from, several for one customer (inbounds); new keys and a new link are one call
     * (rotation); a customer's `deviceLimit` is its users, a file each, so extra ones are sold (ipLimit) — a file is
     * held to one device at a time but on the panel's own Xray, sing-box and MASQUE tunnels; its term from the first
     * connection is whole days, a deadline exact (wholeDayTerms); its links are served while the panel's subscription
     * service is on (noLinks); the links of its WireGuard and Xray files are given by the API (configs).
     *
     * W-UI takes any name of 128 characters without a control one, and lets two customers share it. The rule is
     * narrower: the 64 its own form takes, in Latin alone — its search, by which the shop finds a customer, folds the
     * case of no other script on SQLite.
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(
            inbounds: true,
            linkRotation: true,
            ipLimit: true,
            names: new ClientNameRule(max: 64, characters: 'A-Za-z0-9_.@-'),
            wholeDayTerms: true,
            noLinks: "سرویس اشتراک \u{2068}W-UI\u{2069} خاموش است: آن را در \u{2068}Settings\u{2069} › \u{2068}Subscription\u{2069} پنل روشن کنید و سرور را دوباره بررسی کنید.",
            configs: true,
            switches: true,
        );
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);

        return new WuiProvider(new WuiClient($http, $connection, PanelCredentials::of($server)), $connection);
    }
}
