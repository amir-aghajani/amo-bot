<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgDashboard;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Form;
use App\Core\Support\Sleeper;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientNameRule;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;

/**
 * The WGDashboard connector (WgDashboardClient::FLOOR and later): the dashboard of the WireGuard tunnels of one host. A
 * server's connection is the panel's address, an API key — the one way in — and the shared options. Its client is
 * WgDashboardProvider.
 */
final class WgDashboardDriver implements PanelDriver
{
    private const KEY = 'wgdashboard';

    /** A key as the panel makes one: 32 random bytes in base64url (DashboardConfig.createAPIKeys()). */
    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{43}$/D';

    /** `$sleeper`: a read that finds a peer without its jobs, or not at all, looks again a moment later. */
    public function __construct(private readonly Sleeper $sleeper) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'WGDashboard',
            description: "داشبورد مدیریت تونل‌های \u{2068}WireGuard\u{2069} روی یک سرور. اینجا هر تونل پنل (\u{2068}Configuration\u{2069}) یک اینباند قابل فروش است، هر سرویس یک \u{2068}Peer\u{2069} روی یکی از آن‌ها می‌شود و مشتری فایل کانفیگ و \u{2068}QR\u{2069} آن را می‌گیرد.",
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/api»
                // reads «api/».
                PanelConnection::address(
                    hint: "آدرسی که پنل با آن باز می‌شود، همراه پیشوندش اگر دارد و بدون نام صفحه‌ها و علامت \u{2068}#\u{2069} (مثل \u{2068}https://vpn.example.com:10086\u{2069}).",
                    placeholder: 'https://vpn.example.com:10086',
                    pages: '#/(api|client)(/|\z)#i',
                    pagesRefusal: "فقط آدرس پنل را وارد کنید؛ مسیرهای \u{2068}/api\u{2069} و \u{2068}/client\u{2069} را حذف کنید.",
                ),
                ...PanelCredentials::fields(
                    token: "کلید \u{2068}API\u{2069}",
                    tokenHint: "در پنل، پایین صفحه \u{2068}Settings\u{2069}، بخش \u{2068}API Keys\u{2069} را روشن کنید و یک کلید با گزینه \u{2068}Never Expire\u{2069} بسازید؛ پیش‌فرض پنل کلیدی است که بعد از 7 روز از کار می‌افتد.",
                    tokenPattern: self::KEY_PATTERN,
                    tokenMismatch: "کلید \u{2068}API\u{2069} باید کامل باشد: 43 کاراکتر از حروف و رقم‌های لاتین، \u{2068}_\u{2069} و \u{2068}-\u{2069}.",
                    loginHint: null,
                ),
                ...PanelConnection::options(null),
            ]),
            notes: [
                "نسخه \u{2068}" . WgDashboardClient::FLOOR . "\u{2069} و بالاتر پشتیبانی می‌شود. نسخه‌های قبلی یک ایراد امنیتی دارند که با روشن بودن کلید \u{2068}API\u{2069} راه ورود بدون رمز به پنل را باز می‌گذارد.",
                "فقط با کلید \u{2068}API\u{2069} وصل می‌شود و به رمز و کد ورود دومرحله‌ای پنل کاری ندارد. این کلید همه پنل را باز می‌کند و پنل هر بار آن را به شکل خوانا در لاگ خودش می‌نویسد؛ پنل را پشت \u{2068}HTTPS\u{2069} بگذارید و لاگش را به کسی ندهید.",
                'هر سرویس روی یک تونل است، پس روی این سرور فقط یک تونل را می‌توانید برای فروش علامت بزنید. برای فروش چند تونل، همین پنل را چند بار به‌عنوان سرور اضافه کنید.',
                "«تحویل سرویس» این سرور باید «کانفیگ» باشد: \u{2068}WGDashboard\u{2069} لینک اشتراک ندارد و مشتری فایل \u{2068}.conf\u{2069} و \u{2068}QR\u{2069} آن را می‌گیرد.",
                "روی این پنل فقط تونل \u{2068}WireGuard\u{2069} فروخته می‌شود. تونل \u{2068}AmneziaWG\u{2069} در فهرست اینباندها خاموش می‌آید، چون پنل محدودیت حجم و زمان مشتری‌های آن را گم می‌کند؛ برای فروش \u{2068}AmneziaWG\u{2069} از پنل دیگری که آن را دارد استفاده کنید.",
                "آدرسی که در فایل مشتری نوشته می‌شود \u{2068}Peer Remote Endpoint\u{2069} در \u{2068}Settings\u{2069} پنل است. پیش‌فرض آن آدرس کارت شبکه سرور است و پشت \u{2068}NAT\u{2069} یک آدرس داخلی می‌شود؛ آن را آدرس عمومی یا دامنه سرور بگذارید، بدون پورت. تونلی که آدرسش داخلی است در فهرست اینباندها خاموش می‌آید.",
                "فروشگاه حجم و پایان هر سرویس را در \u{2068}Notes\u{2069} همان \u{2068}Peer\u{2069}، داخل کروشه و با \u{2068}shop\u{2069} در ابتدایش، می‌نویسد؛ به این نوشته دست نزنید. خود پنل بعد از تمام شدن سرویس آن‌ها را فراموش می‌کند.",
                "محدودیت حجم و زمان را خود پنل با \u{2068}Schedule Jobs\u{2069} اعمال می‌کند که هر 3 دقیقه اجرا می‌شود؛ پس سرویس ممکن است چند دقیقه بیشتر کار کند. اگر ساعت سرور تابستانی و زمستانی می‌شود، سرویسی که از آن تغییر می‌گذرد تا یک ساعت دیرتر قطع می‌شود، نه زودتر.",
                'زمان هر سرویس از لحظه ساخت یا تمدید شمرده می‌شود، نه از اولین اتصال. این پنل محدودیت تعداد کاربر و «تغییر لینک» ندارد. هر فایل در هر لحظه فقط روی یک دستگاه درست کار می‌کند.',
                "سرویس خاموش یا تمام‌شده را در پنل با \u{2068}Allow Access\u{2069} باز نکنید: محدودیت حجم و زمانش دیگر آنجا نیست و تا فروشگاه در همگام‌سازی بعدی آن را برنگرداند بدون حد کار می‌کند. از فروشگاه روشن یا تمدیدش کنید.",
                'تغییر یا حذف یک سرویس خاموش برای چند ثانیه آن را روشن می‌کند، چون پنل راه دیگری ندارد. اگر تونلی را در پنل خاموش کرده باشید، هر تغییر فروشگاه روی سرویس‌های آن تونل را دوباره روشن می‌کند.',
                "تونلی را که سرویس دارد از پنل حذف نکنید. فروشگاه نمی‌تواند تونل حذف‌شده را از تونلی که پنل فایلش را نخوانده تشخیص دهد؛ برای همین سرویس‌های آن را حذف‌شده حساب نمی‌کند و فقط نمی‌تواند آن‌ها را بخواند. اگر تونلی را حذف کرده‌اید، یک \u{2068}Configuration\u{2069} خالی با همان نام در پنل بسازید تا در همگام‌سازی بعدی سرویس‌هایش حذف‌شده حساب شوند.",
                'نام تکراری در این پنل مجاز است؛ نام سرویس‌هایی را که فروشگاه ساخته عوض نکنید، وگرنه فروشگاه سرویس را پیدا نمی‌کند.',
            ],
            traits: [self::MARK => 'WD', self::VENDOR => 'WGDashboard', self::DOCS => 'https://docs.wgdashboard.dev'] + $this->capabilities()->traits(),
        );
    }

    /**
     * Its configurations are what a plan picks from, one for a service (inbounds, oneInbound); a peer is restricted and
     * let in again, and stays so (switches); its file goes where config links go (configs), which is what a new server
     * hands over (delivery). It has no subscription (noLinks), gives a peer no new key (no rotation) and holds it to no
     * number of devices.
     *
     * WGDashboard takes any name, and lets two peers share it. The rule is that of the WireGuard app on Android, which
     * calls a tunnel as its file is called and refuses the file of a longer name.
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(
            inbounds: true,
            names: new ClientNameRule(max: 15, characters: 'A-Za-z0-9_=+.-'),
            oneInbound: true,
            noLinks: "\u{2068}WGDashboard\u{2069} لینک اشتراک ندارد: «تحویل سرویس» این سرور را روی «کانفیگ» بگذارید تا مشتری فایل و \u{2068}QR\u{2069} بگیرد.",
            configs: true,
            switches: true,
            delivery: Delivery::Configs,
        );
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);

        return new WgDashboardProvider(new WgDashboardClient($http, $connection, PanelCredentials::of($server)), $connection, $http->logger, $this->sleeper, static fn(): array => $server->exists ? self::knownTunnels($server) : []);
    }

    /**
     * Every WireGuard tunnel the panel ever listed to the shop (`server_inbounds`), on or off. None is let go of: the
     * panel says the same of a tunnel it could not load as of one that was deleted, and how often the shop read it
     * meanwhile proves neither.
     *
     * @return list<string>
     */
    private static function knownTunnels(Server $server): array
    {
        return array_values($server->inbounds()->get()
            ->filter(static fn(ServerInbound $row): bool => $row->protocol !== WgDashboardProvider::AMNEZIA)
            ->map(static fn(ServerInbound $row): string => $row->remote_key)
            ->all());
    }
}
