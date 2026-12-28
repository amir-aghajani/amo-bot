<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgEasy;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Form;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientNameRule;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;

/**
 * The wg-easy connector (WgEasyClient::FLOOR and later): the small panel of one WireGuard server. A server's connection
 * is the panel's address, its admin's username and password — the one way in: the panel has no API tokens — and the
 * shared options, without the subscription links' address: it has none. Its client is WgEasyProvider.
 */
final class WgEasyDriver implements PanelDriver
{
    private const KEY = 'wg-easy';

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'wg-easy',
            description: "پنل ساده \u{2068}wg-easy\u{2069} برای یک سرور \u{2068}WireGuard\u{2069}. هر سرویس یک کلاینت با کلید و آدرس خودش است و مشتری فایل کانفیگ \u{2068}WireGuard\u{2069} و کد \u{2068}QR\u{2069} آن را می‌گیرد. کل سرور فروخته می‌شود و اینباندی برای انتخاب ندارد.",
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/login» reads «login/».
                PanelConnection::address(
                    hint: "آدرسی که صفحه ورود پنل با آن باز می‌شود، بدون نام صفحه‌ها. پورت پیش‌فرض پنل \u{2068}51821\u{2069} است.",
                    placeholder: 'https://vpn.example.com',
                    pages: '#/(api|login|admin|me|setup|clients)(/|\z)#i',
                    pagesRefusal: "فقط آدرس پایه پنل را وارد کنید؛ مسیر صفحه‌ها مثل \u{2068}/login\u{2069}، \u{2068}/admin\u{2069} یا \u{2068}/api\u{2069} را حذف کنید.",
                ),
                ...PanelCredentials::loginAlone("نام کاربری و رمز ادمین پنل؛ همان کاربری که هنگام راه‌اندازی \u{2068}wg-easy\u{2069} ساخته شده. ورود دومرحله‌ای این کاربر باید خاموش باشد."),
                ...PanelConnection::options(null),
            ]),
            notes: [
                'نسخه ' . WgEasyClient::FLOOR . " و بالاتر پشتیبانی می‌شود. تگ \u{2068}latest\u{2069} در \u{2068}Docker\u{2069} هنوز نسخه 14 را می‌دهد که \u{2068}API\u{2069} دیگری دارد؛ پنل را با تگ \u{2068}15\u{2069} بالا بیاورید.",
                "\u{2068}wg-easy\u{2069} کلید \u{2068}API\u{2069} ندارد: فقط با نام کاربری و رمز ادمین وصل می‌شود، و ورود دومرحله‌ای آن کاربر باید خاموش باشد. رمز با هر درخواست فرستاده می‌شود؛ پنل را با \u{2068}https\u{2069} در دسترس بگذارید.",
                'این پنل محدودیت حجم ندارد: روی این سرور فقط پلن با حجم نامحدود بفروشید. پلن حجم‌دار و پلن «پرداخت به ازای مصرف» روی آن فروخته نمی‌شود.',
                'مصرفی که نشان داده می‌شود شمارش خود سرور است و با هر بار راه‌اندازی دوباره پنل یا سرور، و با خاموش شدن سرویس، از صفر شروع می‌شود؛ تمدید آن را صفر نمی‌کند. سرویس خاموش یا تمام‌شده مصرفی نشان نمی‌دهد.',
                "لینک اشتراک ندارد؛ «تحویل سرویس» را روی «کانفیگ» بگذارید تا مشتری فایل و کد \u{2068}QR\u{2069} بگیرد. اگر \u{2068}AmneziaWG\u{2069} روی پنل روشن است، فایل با برنامه \u{2068}AmneziaWG\u{2069} باز می‌شود، نه برنامه \u{2068}WireGuard\u{2069}.",
                'هر سرویس یک کانفیگ برای یک دستگاه است. پنل تعداد دستگاه را محدود نمی‌کند، ولی یک کانفیگ که هم‌زمان روی دو دستگاه روشن باشد روی هر دو قطع و وصل می‌شود.',
                "آدرس و پورتی که در فایل مشتری نوشته می‌شود همان \u{2068}Host\u{2069} و \u{2068}Port\u{2069} بخش \u{2068}Admin Panel\u{2069} › \u{2068}Config\u{2069} پنل است؛ پیش از فروش درستش کنید. با عوض کردن آن، فایل‌هایی که قبلا داده شده از کار می‌افتند و مشتری باید فایل تازه بگیرد.",
                "شبکه پیش‌فرض پنل برای 253 کلاینت جا دارد و هر کلاینت، خاموش و تمام‌شده هم، یک آدرس نگه می‌دارد. «ظرفیت» این سرور را در فروشگاه از همین عدد کمتر بگذارید تا پیش از پر شدن شبکه فروش بسته شود؛ وگرنه مشتری بعدی پول می‌دهد ولی سرویسی برایش ساخته نمی‌شود. اگر بیشتر می‌فروشید، \u{2068}CIDR\u{2069} را پیش از اولین فروش در \u{2068}Admin Panel\u{2069} › \u{2068}Interface\u{2069} بزرگ‌تر کنید؛ بعد از فروش، آدرس همه کلاینت‌ها عوض می‌شود و فایل‌هایشان از کار می‌افتد.",
                'زمان هر سرویس از لحظه ساخت یا تمدید شمرده می‌شود، نه از اولین اتصال. پنل سرویس تمام‌شده را تا یک دقیقه بعد خودش خاموش می‌کند؛ روشن کردن آن از فروشگاه تا پیش از تمدید اثری ندارد و تمدید دوباره روشنش می‌کند، با همان فایل.',
                '«تغییر لینک» روی این پنل نیست: نسخه‌های فعلی کلید کلاینت را عوض نمی‌کنند.',
                "نام تکراری در \u{2068}wg-easy\u{2069} مجاز است؛ نام کلاینت‌هایی را که فروشگاه ساخته عوض نکنید و کلاینت دیگری با همان نام نسازید، وگرنه فروشگاه سرویس را پیدا نمی‌کند.",
            ],
            traits: [self::MARK => 'WE', self::VENDOR => 'wg-easy', self::DOCS => 'https://github.com/wg-easy/wg-easy'] + $this->capabilities()->traits(),
        );
    }

    /**
     * One interface, sold whole (no inbounds), whose clients are held to no traffic limit (no quota); a client's file is
     * its config (configs), which a new server hands over from the start (delivery), since there is no subscription link
     * (noLinks). No released version renews a client's keys (no rotation), and none limits devices (no ipLimit). A client
     * is switched off and on, but its count starts from zero each time, and whenever the panel restarts: what it used
     * could not be billed, so pay as you go is not sold on it (no switches). A deadline is exact, and a term from the
     * first connection is written as one.
     *
     * wg-easy takes any name without a control character, however long, and lets two clients share it. The rule is
     * narrower: Latin alone — its filter, by which the shop finds a client, folds the case of no other script —, in the
     * characters a file may be called by, up to the 15 a WireGuard app takes: the client's name is its tunnel's there.
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(
            names: new ClientNameRule(max: 15, characters: 'A-Za-z0-9_.-'),
            noLinks: "\u{2068}wg-easy\u{2069} لینک اشتراک ندارد و برای هر مشتری یک فایل کانفیگ \u{2068}WireGuard\u{2069} می‌سازد: «تحویل سرویس» این سرور را روی «کانفیگ» بگذارید.",
            configs: true,
            delivery: Delivery::Configs,
            quota: false,
        );
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        return new WgEasyProvider(new WgEasyClient($http, PanelConnection::of($server), PanelCredentials::of($server)), $http->logger);
    }
}
