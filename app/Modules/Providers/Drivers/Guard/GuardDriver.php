<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Guard;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Form;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Contracts\ShapedPerServer;
use App\Modules\Providers\Drivers\Marzban\MarzbanTokens;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientNameRule;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;

/**
 * The Guard connector: ErfJab's panel of subscriptions served through services — the Go rewrite, not the older
 * GuardCore, whose API it no longer has. A server's connection is the panel's address (where its dashboard opens), an
 * admin's API key from its profile or the admin's username and password, and the shared options. Its client is
 * GuardProvider; what an admin's sign-in gives outlives a request (MarzbanTokens, the panels' shared token store). A
 * server delivering configs renews no link (ShapedPerServer: capabilitiesOf()).
 */
final class GuardDriver implements ShapedPerServer
{
    private const KEY = 'guard';

    /** An admin's API key, as its profile shows it: Guard documents no shape for it, so printable characters without a space. */
    private const KEY_PATTERN = '/^[!-~]{16,512}$/';

    public function __construct(private readonly MarzbanTokens $tokens) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'Guard',
            description: "پنل \u{2068}Guard\u{2069} از \u{2068}ErfJab\u{2069}، نسخه تازه‌ای که جای \u{2068}GuardCore\u{2069} را گرفته. کاربرها (اشتراک‌ها) از راه سرویس‌های پنل سرویس می‌گیرند؛ اینجا هر سرویس پنل یک اینباند قابل فروش است و هر پلن می‌تواند چند سرویس را با هم بدهد.",
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/api» reads «api/».
                PanelConnection::address(
                    hint: "آدرسی که داشبورد \u{2068}Guard\u{2069} با آن باز می‌شود، بدون مسیر صفحه‌ها (مثل \u{2068}https://panel.example.com\u{2069}).",
                    placeholder: 'https://panel.example.com',
                    pages: '#/(api|docs|login|dashboard)(/|$)#i',
                    pagesRefusal: "فقط آدرس پایه پنل را وارد کنید؛ مسیرهایی مثل \u{2068}/api\u{2069}، \u{2068}/docs\u{2069}، \u{2068}/login\u{2069} یا \u{2068}/dashboard\u{2069} را حذف کنید.",
                ),
                ...PanelCredentials::fields(
                    token: "کلید \u{2068}API\u{2069}",
                    tokenHint: "کلید \u{2068}API\u{2069} ادمین را از پروفایل همان ادمین در پنل کپی کنید. پیشنهاد می‌شود.",
                    tokenPattern: self::KEY_PATTERN,
                    tokenMismatch: "کلید \u{2068}API\u{2069} باید کامل و بدون فاصله باشد (دست‌کم 16 کاراکتر)؛ آن را از پروفایل ادمین در پنل کپی کنید.",
                    loginHint: 'نام کاربری و رمز یک ادمین پنل؛ همان که با آن وارد داشبورد می‌شوید.',
                ),
                ...PanelConnection::options(
                    subscriptionHint: 'اگر لینک اشتراک باید از آدرس دیگری داده شود، پیشوند کامل تا پیش از کلید دسترسی کاربر را بدهید (با تگ لینک)؛ خالی = همان لینک پنل.',
                    subscriptionPlaceholder: 'https://sub.example.com/sub',
                ),
            ]),
            notes: [
                "فقط \u{2068}Guard\u{2069} تازه (بازنویسی \u{2068}Go\u{2069}) پشتیبانی می‌شود؛ \u{2068}GuardCore\u{2069} قدیمی پشتیبانی نمی‌شود.",
                "کلید \u{2068}API\u{2069} را از پروفایل ادمین در پنل کپی کنید (پیشنهادی)؛ یا با نام کاربری و رمز یک ادمین وصل شوید.",
                "حساب فروشنده (\u{2068}seller\u{2069}) هم کار می‌کند: فقط سرویس‌هایی که به آن فروشنده داده شده دیده می‌شوند، و فقط کاربرهای خودش.",
                'اینباندهای این سرور سرویس‌های پنل هستند: کاربر روی همه سرویس‌هایی که پلن می‌دهد سرویس می‌گیرد.',
                "زمان از اولین اتصال پشتیبانی می‌شود (حالت \u{2068}on hold\u{2069} پنل).",
                "\u{2068}Guard\u{2069} محدودیت دستگاه ندارد؛ تعداد کاربر پلن روی این سرور اعمال نمی‌شود و کاربر اضافه فروخته نمی‌شود.",
                'نام کاربری سرویس در این پنل فقط حروف کوچک انگلیسی، رقم و _ است، بین 3 تا 30 کاراکتر؛ نام‌های فروشگاه با حروف کوچک ساخته می‌شوند و حروف نامی که خریدار می‌نویسد هم کوچک می‌شود.',
                "روی سروری که «تحویل سرویس» آن کانفیگ دارد «تغییر لینک» نیست: \u{2068}Guard\u{2069} فقط کلید دسترسی (لینک اشتراک) را عوض می‌کند و کانفیگ‌ها همان می‌مانند.",
                "در بخش «اتوماسیون‌ها» (\u{2068}Automations\u{2069}) پنل، اگر «حذف خودکار منقضی‌ها» یا «حذف خودکار محدودشده‌ها» روشن است، آن را خاموش کنید یا روزهایش را بیشتر از زمانی بگذارید که فروشگاه سرویس تمام‌شده را برای تمدید نگه می‌دارد؛ وگرنه پنل سرویس را پیش از تمدید حذف می‌کند. «فعال‌سازی خودکار کاربران در انتظار» هم زمان سرویسی را که هنوز وصل نشده، بعد از روزهایی که در آن گذاشته شده شروع می‌کند.",
            ],
            traits: [self::MARK => 'GD', self::VENDOR => 'erfjab'] + $this->capabilities()->traits(),
        );
    }

    /**
     * Its services are what a plan picks from (inbounds), several for one subscription; revoking a subscription gives a
     * new access key and link (rotation). No device limit: no extra devices are sold on it. A username is 3 to 30
     * lower-case letters, digits and `_` — the panel's own rule —, so the shop's names are lowered to fit, and a name a
     * buyer types is lowered before it is checked (ClientNaming). Its admin API gives a subscription's config links
     * (configs). At most: a server's own are capabilitiesOf()'s.
     */
    public function capabilities(): Capabilities
    {
        return self::capabilitiesWith(linkRotation: true);
    }

    /**
     * What a Guard server can do: a revoke renews the access key alone — the link —, never the `server_key` its configs
     * carry, so a server whose customers get configs («تحویل سرویس» «کانفیگ», or both) offers no «تغییر لینک»: the old
     * configs would go on working.
     */
    public function capabilitiesOf(Server $server): Capabilities
    {
        return self::capabilitiesWith(linkRotation: !$server->delivery()->configs());
    }

    /** Nothing of Guard's own stands in a server's way: its settings are those of every connector. */
    public function problemOf(Server $server): ?string
    {
        return null;
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);

        // A server being tried before it is saved keeps what its sign-in gave for the client's life alone.
        $saved = $server->exists ? $server->id : null;

        return new GuardProvider(new GuardClient($http, $connection, PanelCredentials::of($server), $this->tokens, $saved), $connection);
    }

    private static function capabilitiesWith(bool $linkRotation): Capabilities
    {
        return new Capabilities(inbounds: true, linkRotation: $linkRotation, ipLimit: false, names: new ClientNameRule(min: 3, max: 30, characters: 'a-z0-9_', lowercase: true), configs: true);
    }
}
