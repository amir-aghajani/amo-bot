<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\NxPanel;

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
 * The NX-Panel connector (0.1.0 and later — before it, the panel was Nexora): a panel of nodes that serve users through
 * templates. A server's connection is the panel's address with its secret path, an API token made in the panel — the
 * one way in: the panel's own sign-in wants a browser and its second factor — and the shared options. Its client is
 * NxPanelProvider.
 */
final class NxPanelDriver implements PanelDriver
{
    private const KEY = 'nxpanel';

    /**
     * An API token, shown once when it is made; NX-Panel documents no shape for it, so any printable characters without a
     * space, as long as a minted secret is.
     */
    private const TOKEN_PATTERN = '/^[!-~]{16,512}$/D';

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'NX-Panel',
            description: 'پنل مدیریت نودها با تمپلیت‌ها. دسترسی هر کاربر به نودها را تمپلیت‌هایش تعیین می‌کنند؛ اینجا هر تمپلیت یک اینباند قابل فروش است و هر پلن می‌تواند چند تمپلیت را با هم بدهد.',
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/api» reads «api/».
                PanelConnection::address(
                    hint: "آدرسی که پنل با آن باز می‌شود، با مسیر مخفی پنل و بدون مسیر صفحه‌ها (مثل \u{2068}https://panel.example.com:28431/secret-path\u{2069})؛ اگر \u{2068}API\u{2069} مسیر جداگانه‌ای در «\u{2068}Settings ← Addresses\u{2069}» دارد، آدرس همان مسیر.",
                    placeholder: 'https://panel.example.com:28431/secret-path',
                    pages: '#/(api|sub|login|dashboard|users|nodes|templates|inbounds|settings)(/|\z)#i',
                    pagesRefusal: "فقط آدرس پنل را با مسیر مخفی آن وارد کنید؛ مسیرهایی مثل \u{2068}/api\u{2069}، \u{2068}/sub\u{2069} یا \u{2068}/users\u{2069} را حذف کنید.",
                ),
                ...PanelCredentials::fields(
                    token: "توکن \u{2068}API\u{2069}",
                    tokenHint: "در «\u{2068}Access ← API tokens\u{2069}» پنل توکنی با دسترسی‌های \u{2068}users:read\u{2069}، \u{2068}users:write\u{2069} و \u{2068}templates:read\u{2069} بسازید (یا بدون محدودیت دسترسی)؛ پنل آن را فقط یک بار، همان لحظه ساخت نشان می‌دهد.",
                    tokenPattern: self::TOKEN_PATTERN,
                    tokenMismatch: "توکن \u{2068}API\u{2069} باید کامل و بدون فاصله باشد (دست‌کم 16 کاراکتر)؛ پنل آن را فقط یک بار، همان لحظه ساخت نشان می‌دهد.",
                    loginHint: null,
                ),
                ...PanelConnection::options(
                    subscriptionHint: 'اگر لینک اشتراک باید از آدرس دیگری داده شود، پیشوند کامل تا پیش از شناسه اشتراک کاربر را بدهید؛ خالی = همان لینک پنل.',
                    subscriptionPlaceholder: 'https://sub.example.com/sub',
                ),
            ]),
            notes: [
                "نسخه 0.1.0 و بالاتر پشتیبانی می‌شود (نسخه‌های پیش از آن با نام \u{2068}Nexora\u{2069} منتشر شده‌اند).",
                "توکن \u{2068}API\u{2069} را در «\u{2068}Access ← API tokens\u{2069}» پنل بسازید، با دسترسی‌های \u{2068}users:read\u{2069}، \u{2068}users:write\u{2069} و \u{2068}templates:read\u{2069} (یا بدون محدودیت دسترسی)؛ ورود با نام کاربری و رمز ندارد. وضعیت هاست و بررسی نسخه پنل فقط با توکنی دیده می‌شود که به اطلاعات خود پنل هم دسترسی دارد.",
                'اینباندهای این سرور تمپلیت‌های پنل هستند: کاربر روی همه نودهای تمپلیت‌هایی که پلن می‌دهد سرویس می‌گیرد. تمپلیتی که اینباند ندارد خاموش دیده می‌شود.',
                "نسخه رایگان \u{2068}NX-Panel\u{2069} فقط تعداد محدودی کاربر (50) را سرویس می‌دهد؛ پس از آن پنل کاربر تازه نمی‌سازد تا لایسنس فعال شود یا کاربرهای قدیمی حذف شوند.",
                "\u{2068}NX-Panel\u{2069} به هر توکن به‌طور پیش‌فرض 120 درخواست در دقیقه جواب می‌دهد؛ برای فروشگاه پرکار توکنی با «\u{2068}Requests per minute\u{2069}» بالاتر بسازید.",
                "تعداد کاربر پلن و «کاربر اضافه» محدودیت آی‌پی همزمان کاربر در \u{2068}NX-Panel\u{2069} است (صفر یعنی بدون محدودیت).",
            ],
            traits: [self::MARK => 'NX', self::VENDOR => 'nx-panel', self::DOCS => 'https://docs.nx-panel.org/reference/api'] + $this->capabilities()->traits(),
        );
    }

    /**
     * Its templates are what a plan picks from (inbounds), several for one user; a new subscription id and new
     * credentials give a user a new link and configs (rotation), checked against the link the panel answers after; its
     * IP limit holds a user to the plan's devices (ipLimit). A name is 3 to 64 letters, digits and `_ . - @`: NX-Panel
     * sets no rule of its own, and these are what its own migration keeps — but a search for a name of a digit or two
     * matches most users' notes and subscription ids, so the shop pads a shorter one with zeros ("7" → "007"). Its API
     * gives a user's share links (configs).
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(inbounds: true, linkRotation: true, ipLimit: true, names: new ClientNameRule(min: 3, max: 64, characters: 'A-Za-z0-9_.@-'), configs: true, switches: true);
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);

        return new NxPanelProvider(new NxPanelClient($http, $connection, PanelCredentials::of($server)), $connection);
    }
}
