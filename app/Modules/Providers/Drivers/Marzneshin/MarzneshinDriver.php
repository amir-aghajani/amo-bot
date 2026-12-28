<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Marzneshin;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Form;
use App\Core\Support\Sleeper;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientNameRule;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelTokens;

/**
 * The Marzneshin connector (MarzneshinClient::FLOOR and later): Marzban's fork whose users belong to services on
 * separate nodes. A server's connection is the panel's address (the dashboard's, without /dashboard), an admin's
 * username and password — the one way in: Marzneshin's API has no keys —, and the shared options. Its client is
 * MarzneshinProvider; the tokens it signs in for outlive a request (PanelTokens).
 */
final class MarzneshinDriver implements PanelDriver
{
    private const KEY = 'marzneshin';

    private const LOGIN_HINT = "نام کاربری و رمز یک ادمین \u{2068}sudo\u{2069} پنل؛ همان که با آن وارد داشبورد می‌شوید. ادمین غیر \u{2068}sudo\u{2069} فقط کاربرها و سرویس‌های خودش را می‌بیند و کاربری که در پنل حذف کنید در فروشگاه با خطا می‌ماند.";

    public function __construct(
        private readonly PanelTokens $tokens,
        /** What the client waits by between tries at switching a user back on. */
        private readonly Sleeper $sleeper,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'Marzneshin',
            description: "پنل \u{2068}Marzneshin\u{2069} (مرزنشین)، ساخته‌شده از روی \u{2068}Marzban\u{2069}: هر کاربر عضو یک یا چند «سرویس» پنل است و هر سرویس، اینباندهای چند نود را با هم می‌دهد. اینجا هر سرویس پنل یک اینباند قابل فروش است.",
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/dashboard» reads «dashboard/».
                PanelConnection::address(
                    hint: "همان آدرس داشبورد، بدون \u{2068}/dashboard\u{2069}.",
                    placeholder: 'https://panel.example.com:8000',
                    pages: '#/(dashboard|api|docs|redoc)(/|\z)#i',
                    pagesRefusal: "فقط آدرس پایه پنل را وارد کنید؛ \u{2068}/dashboard\u{2069} یا \u{2068}/api\u{2069} را حذف کنید.",
                ),
                ...PanelCredentials::loginAlone(self::LOGIN_HINT),
                ...PanelConnection::options(
                    subscriptionHint: "اگر لینک اشتراک باید از آدرس دیگری داده شود، پیشوند کامل تا پیش از نام کاربر را بدهید (آخر آن معمولا \u{2068}/sub\u{2069} است)؛ خالی = همان که پنل می‌دهد.",
                    subscriptionPlaceholder: 'https://sub.example.com/sub',
                ),
            ]),
            notes: [
                'نسخه ' . MarzneshinClient::FLOOR . ' و بالاتر پشتیبانی می‌شود، ولی بهتر است 0.6.5 یا بالاتر باشد: در نسخه‌های قبل از آن، اگر ضریب مصرف یک نود عدد اعشاری باشد، پنل دیگر اطلاعات کاربرها را نمی‌دهد.',
                "اگر دیتابیس پنل \u{2068}MySQL\u{2069} یا \u{2068}MariaDB\u{2069} است، ساعت آن باید روی \u{2068}UTC\u{2069} باشد؛ با ساعت تهران، پنل هر سرویس را 3.5 ساعت زودتر قطع می‌کند و سرویس‌های کوتاه‌تر از آن اصلا کار نمی‌کنند.",
                "\u{2068}Marzneshin\u{2069} کلید \u{2068}API\u{2069} ندارد؛ با نام کاربری و رمز یک ادمین \u{2068}sudo\u{2069} پنل وصل شوید.",
                "ادمین غیر \u{2068}sudo\u{2069} هم وصل می‌شود، اگر اجازه تغییر کاربران (\u{2068}modify_users_access\u{2069}) داشته باشد؛ ولی فقط کاربرهای خودش و سرویس‌هایی را می‌بیند که در پنل به او داده شده. پنل برای کاربر حذف‌شده و کاربر ادمین دیگر به او یک جواب می‌دهد، پس کاربری که در پنل حذف کنید در فروشگاه «حذف‌شده» نمی‌شود و با خطا می‌ماند.",
                'اینباندهای این سرور سرویس‌های پنل هستند و یک پلن می‌تواند چند سرویس را با هم بدهد. سرویسی که هیچ اینباندی ندارد خاموش نشان داده می‌شود.',
                "\u{2068}Marzneshin\u{2069} محدودیت تعداد دستگاه یا \u{2068}IP\u{2069} ندارد، پس روی این سرور «کاربر اضافه» فروخته نمی‌شود.",
                "کانفیگ‌های جدا («تحویل سرویس» روی «کانفیگ» و «کانفیگ‌های داخل لینک») از مسیر \u{2068}/sub\u{2069} روی همان آدرس پنل خوانده می‌شوند؛ اگر جلوی پنل پراکسی گذاشته‌اید، این مسیر را هم روی آن باز بگذارید.",
                "هاستی (\u{2068}Host\u{2069}) که در پنل به هیچ اینباندی وصل نیست، شناسه و رمز ثابت خودش را به همه می‌دهد: مصرفش شمرده نمی‌شود و مشتری که کانفیگش را ذخیره کرده، بعد از پایان سرویس هم با آن وصل می‌ماند. به سرویس‌هایی که می‌فروشید چنین هاستی وصل نکنید.",
                "\u{2068}Marzneshin\u{2069} مصرف پردازنده و حافظه سرور را گزارش نمی‌دهد، پس اینجا هم نشان داده نمی‌شود.",
            ],
            traits: [self::MARK => 'MN', self::VENDOR => 'marzneshin', self::DOCS => 'https://github.com/marzneshin/marzneshin'] + $this->capabilities()->traits(),
        );
    }

    /**
     * The panel's services are what a plan picks from, several to a user (inbounds); revoking a subscription gives a new
     * key, so a new link and new credentials (rotation); a user's config links are read from the panel (configs); it is
     * switched off and on by the panel's own switch, and stays so (switches). Marzneshin takes a username of 3 to 32
     * word characters and lowers it (app/models/user.py: `^\w{3,32}$`, to_lower) — no `-`, `.` or `@`. Its `\w` takes
     * letters of any script; the shop's names do without them.
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(inbounds: true, linkRotation: true, names: new ClientNameRule(min: 3, max: 32, characters: 'a-z0-9_', lowercase: true), configs: true, switches: true);
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);

        // A server being tried before it is saved keeps its token for the client's life alone.
        $saved = $server->exists ? $server->id : null;

        return new MarzneshinProvider(new MarzneshinClient($http, $connection, PanelCredentials::of($server), $this->tokens, $saved), $connection, $http->logger, $this->sleeper);
    }
}
