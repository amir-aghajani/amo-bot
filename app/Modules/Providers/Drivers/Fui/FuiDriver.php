<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Fui;

use App\Core\Drivers\Descriptor;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Sui\SuiClient;
use App\Modules\Providers\Drivers\Sui\SuiDriver;
use App\Modules\Providers\Drivers\Sui\SuiProvider;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;

/**
 * The F-UI connector (FuiVariant::FLOOR and later): S-UI with more protocols (mieru, TrustTunnel, a Telegram proxy,
 * Sudoku and two DNS tunnels), Iran routing and a page for every client. Its API is S-UI's, so a server's connection is
 * S-UI's too — the address with the web base path, an API token or an admin's username and password — and its client is
 * SuiProvider on SuiClient, told what F-UI does otherwise (FuiVariant).
 */
final class FuiDriver implements PanelDriver
{
    private const KEY = 'f-ui';

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: FuiVariant::NAME,
            // Latin words are wrapped in Unicode isolates (U+2068…U+2069), or a list of them reads in the wrong order.
            description: "پنل \u{2068}S-UI\u{2069} با پروتکل‌های بیشتر: \u{2068}mieru\u{2069}، \u{2068}TrustTunnel\u{2069} و پراکسی تلگرام در کنار \u{2068}VLESS\u{2069}، \u{2068}VMess\u{2069}، \u{2068}Trojan\u{2069}، \u{2068}Shadowsocks\u{2069}، \u{2068}Hysteria2\u{2069} و \u{2068}TUIC\u{2069}. اتصال از طریق \u{2068}API\u{2069} پنل انجام می‌شود.",
            form: SuiDriver::form(self::KEY, FuiVariant::NAME),
            notes: [
                "نسخه 1.6.10.5 و بالاتر پشتیبانی می‌شود؛ آخرین نسخه \u{2068}F-UI\u{2069} را نصب کنید. پنل \u{2068}S-UI\u{2069} را با نوع «\u{2068}S-UI\u{2069}» اضافه کنید.",
                "توکن \u{2068}API\u{2069} را در صفحه «ادمین‌ها» (\u{2068}Admins\u{2069}) پنل، بخش «توکن‌های \u{2068}API\u{2069}»، با انقضای 0 (بدون انقضا) بسازید (پیشنهادی)؛ یا با نام کاربری و رمز یک ادمین وصل شوید.",
                "آدرس پنل باید شامل مسیر پایه وب باشد (پیش‌فرض \u{2068}/app\u{2069})، مثل \u{2068}https://panel.example.com:2095/app\u{2069}",
                'پنل در کانفیگ اینباندی که آدرس ندارد، نام هاستی را می‌گذارد که فروشگاه با آن به پنل وصل می‌شود؛ آدرس پنل را با دامنه‌ای بدهید که کاربرها هم به آن وصل می‌شوند، یا در پنل برای اینباندها آدرس تعیین کنید.',
                "اینباندهای \u{2068}Sudoku\u{2069}، \u{2068}CottenDNS\u{2069} و \u{2068}Soar\u{2069} برای فروش نشان داده نمی‌شوند: کلید آن‌ها بین همه کاربرها مشترک است و پنل نه مصرف کسی را در آن‌ها می‌شمارد و نه می‌تواند کاربری را بعد از پایان سرویس قطع کند.",
                "اینباندهای \u{2068}mixed\u{2069}، \u{2068}socks\u{2069} و \u{2068}http\u{2069} را تنها نفروشید: وقتی سرویس آخرین کاربر یکی از آن‌ها تمام شود، شاید اینباند بدون رمز برای همه باز بماند. روی هر کدام یک کاربر از خودتان، بدون پایان، نگه دارید.",
                "لینک پراکسی تلگرام (\u{2068}MTProto\u{2069}) در لینک اشتراک برنامه‌ها نیست؛ کاربر آن را در صفحه‌ای می‌بیند که با باز کردن لینک اشتراک در مرورگر می‌آید. اگر تحویل سرور کانفیگ باشد، فروشگاه آن را به شکل \u{2068}tg://proxy\u{2069} می‌دهد که مستقیم در تلگرام باز می‌شود.",
                "اینباندهای \u{2068}mieru\u{2069} و \u{2068}TrustTunnel\u{2069} را \u{2068}Hiddify\u{2069} و برنامه‌های خودشان باز می‌کنند. برنامه‌های \u{2068}Clash\u{2069} آن‌ها را نمی‌گیرند و برنامه رسمی \u{2068}sing-box\u{2069} شاید به خاطرشان کل لینک را نپذیرد؛ برای مشتری‌های این برنامه‌ها، آن‌ها را با بقیه در یک پلن نگذارید.",
                "با هر فروش، روشن و خاموش کردن، تغییر لینک، حذف یا پایان سرویس، پنل اینباندهای \u{2068}mieru\u{2069}، \u{2068}TrustTunnel\u{2069}، \u{2068}MTProto\u{2069}، \u{2068}mixed\u{2069}، \u{2068}socks\u{2069}، \u{2068}http\u{2069}، \u{2068}naive\u{2069} و \u{2068}shadowtls\u{2069} آن کاربر را از نو اجرا می‌کند و اتصال بقیه کاربرهای همان اینباند قطع می‌شود؛ در \u{2068}TrustTunnel\u{2069} این کار تا چند ثانیه طول می‌کشد. «تایم‌اوت اتصال» سرور را کمتر از 30 ثانیه نگذارید.",
                'لینک اشتراک هر کاربر نام او در پنل است؛ فروشگاه به نام هر کاربر روی پنل یک بخش تصادفی اضافه می‌کند تا لینک قابل حدس نباشد. «تغییر لینک» آن بخش و رمزها را عوض می‌کند و اتصال‌های باز را می‌بندد.',
                "\u{2068}F-UI\u{2069} محدودیت دستگاه (\u{2068}IP\u{2069}) ندارد؛ تعداد کاربر پلن روی این سرور اعمال نمی‌شود و کاربر اضافه فروخته نمی‌شود.",
                "\u{2068}F-UI\u{2069} مدتی را که از اولین اتصال شروع می‌شود روزشمار حساب می‌کند؛ هر کسری از روز، یک روز کامل حساب می‌شود.",
            ],
            traits: [self::MARK => 'FU', self::VENDOR => 'rahaanet2025', self::DOCS => 'https://github.com/rahaanet2025/f-ui'] + $this->capabilities()->traits(),
        );
    }

    /**
     * S-UI's: the same client row, link and save. Its name with the tail stays within the 64 characters mieru takes for a
     * user's name too.
     */
    public function capabilities(): Capabilities
    {
        return (new SuiDriver())->capabilities();
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);
        $variant = new FuiVariant();

        return new SuiProvider(new SuiClient($http, $connection, PanelCredentials::of($server), $variant), $connection, $http->logger, $variant);
    }
}
