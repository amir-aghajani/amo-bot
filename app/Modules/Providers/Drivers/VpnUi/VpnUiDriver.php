<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\VpnUi;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientNameRule;
use App\Modules\Providers\Forms\TotpSecret;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelTokens;

/**
 * The VPN-UI connector (Sir-MmD's panel, VpnUiClient::FLOOR and later): a descendant of 3x-ui with other protocols
 * beside Xray's and accounts over its inbounds. A server's connection is the panel's address with its base path, a super
 * admin's username and password — the one way in: VPN-UI has no API tokens —, the TOTP secret when that admin's
 * two-factor login is on, and the shared options. Its client is VpnUiProvider; the sessions it signs in for outlive a
 * request (PanelTokens).
 */
final class VpnUiDriver implements PanelDriver
{
    private const KEY = 'vpn-ui';

    private const LOGIN_HINT = "نام کاربری و رمز یک سوپر ادمین (\u{2068}Super Admin\u{2069}) پنل؛ ادمین معمولی و نماینده وصل نمی‌شوند.";

    public function __construct(private readonly PanelTokens $tokens) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'VPN-UI',
            description: "پنل \u{2068}VPN-UI\u{2069}، ساخته‌شده از روی \u{2068}3x-ui\u{2069}: کنار پروتکل‌های \u{2068}Xray\u{2069}، \u{2068}WireGuard\u{2069}، \u{2068}AmneziaWG\u{2069}، \u{2068}OpenVPN\u{2069}، \u{2068}OpenConnect\u{2069}، \u{2068}L2TP\u{2069}، \u{2068}IKEv2\u{2069}، \u{2068}SSTP\u{2069}، \u{2068}SSH\u{2069} و \u{2068}MTProto\u{2069} هم دارد. هر اکانت با یک حجم، یک زمان و یک لینک اشتراک روی چند اینباند از پروتکل‌های مختلف با هم کار می‌کند.",
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/panel» reads «panel/».
                // Refused: the panel's pages after its base path, and its sign-in. A base path that is itself «/panel» is allowed.
                PanelConnection::address(
                    hint: "با مسیر پایه پنل؛ بدون \u{2068}/panel\u{2069} یا \u{2068}/login\u{2069} بعد از آن.",
                    placeholder: 'https://host:2083/aX9k2m',
                    pages: '#/panel/|/[^/]+/panel\z|/login\z#',
                    pagesRefusal: "فقط آدرس پایه پنل را وارد کنید؛ \u{2068}/panel\u{2069} یا \u{2068}/login\u{2069} بعد از مسیر پایه را حذف کنید.",
                ),
                ...PanelCredentials::loginAlone(self::LOGIN_HINT),
                new TotpSecret(
                    'totp_secret',
                    'totp_secret',
                    boundTo: PanelConnection::bound(),
                    moved: PanelConnection::MOVED . "کلید \u{2068}TOTP\u{2069} را دوباره وارد کنید یا پاکش کنید.",
                    spec: new FieldSpec(
                        "کلید \u{2068}TOTP\u{2069}",
                        hint: "فقط اگر ورود دومرحله‌ای همین ادمین روشن است: کلید \u{2068}Base32\u{2069} که هنگام روشن کردنش نشان داده شد.",
                        placeholder: 'JBSW Y3DP EHPK 3PXP',
                        when: PanelCredentials::WITH_PASSWORD,
                    ),
                ),
                ...PanelConnection::options(
                    subscriptionHint: "اگر لینک اشتراک باید از آدرس دیگری داده شود، پیشوند کامل تا پیش از شناسه اشتراک را بدهید؛ خالی = همان که در تنظیمات \u{2068}Subscription\u{2069} پنل است.",
                    subscriptionPlaceholder: 'https://sub.example.com/sub',
                ),
            ]),
            notes: [
                'نسخه ' . VpnUiClient::FLOOR . " و بالاتر پشتیبانی می‌شود. برای خود پنل \u{2068}3x-ui\u{2069} کانکتور \u{2068}3X-UI\u{2069} را انتخاب کنید.",
                "\u{2068}VPN-UI\u{2069} توکن \u{2068}API\u{2069} ندارد؛ با نام کاربری و رمز یک سوپر ادمین (\u{2068}Super Admin\u{2069}) وصل شوید. ادمین معمولی و نماینده (\u{2068}Reseller\u{2069}) پذیرفته نمی‌شوند: پنل اکانت‌های دیگران را بی هیچ پیامی از آن‌ها پنهان می‌کند و فروشگاه آن سرویس‌ها را حذف‌شده می‌دید. بهتر است برای فروشگاه یک سوپر ادمین جدا بسازید.",
                "آدرس پنل باید مسیر پایه آن را داشته باشد، مثل \u{2068}https://host:2083/aX9k2m\u{2069}؛ اگر در تنظیمات پنل دامنه (\u{2068}Listen Domain\u{2069}) تعیین شده، آدرس را با همان دامنه بدهید.",
                "سرور اشتراک پنل در ابتدا خاموش است: آن را در تنظیمات \u{2068}Subscription\u{2069} پنل روشن کنید و برایش دامنه بگذارید؛ بدون دامنه، لینک‌ها نام هاستی را می‌گیرند که فروشگاه با آن به پنل وصل می‌شود.",
                "این پنل راهی ندارد که فروشگاه کانفیگ‌های یک اکانت را جدا بگیرد؛ پس مشتری فقط لینک اشتراک می‌گیرد، نه کانفیگ جدا. مشتری فایل \u{2068}OpenVPN\u{2069} و \u{2068}WireGuard\u{2069} و نام کاربری و رمز بقیه پروتکل‌ها را با باز کردن همان لینک در مرورگر می‌بیند.",
                "تعداد کاربر پلن هم «\u{2068}IP limit\u{2069}» اکانت می‌شود (برای پروتکل‌های \u{2068}Xray\u{2069}) و هم سقف دستگاه آن (برای \u{2068}OpenVPN\u{2069}، \u{2068}L2TP\u{2069}، \u{2068}SSH\u{2069} و مانند آن‌ها). پنل این‌ها را جدا می‌شمارد: پلن دو کاربره با \u{2068}VLESS\u{2069} و \u{2068}OpenVPN\u{2069} روی هر کدام دو دستگاه می‌پذیرد. سقف دستگاه از «\u{2068}User Limit\u{2069}» خود اینباند بیشتر نمی‌شود، پس آن را در پنل به اندازه بزرگ‌ترین پلن بگذارید. پلن بدون محدودیت کاربر همان \u{2068}User Limit\u{2069} اینباند را می‌گیرد؛ \u{2068}User Limit\u{2069} صفر هم بی‌نهایت نیست: 16 دستگاه (روی \u{2068}WireGuard\u{2069} تا 64).",
                "روی \u{2068}WireGuard\u{2069}، \u{2068}AmneziaWG\u{2069}، \u{2068}GRE\u{2069} و \u{2068}IKEv2\u{2069} با کلید مشترک یا گواهی، پنل تعداد کاربر پلن را اعمال نمی‌کند و خرید «کاربر اضافه» روی آن‌ها چیزی به مشتری نمی‌دهد.",
                "اگر برای یک اینباند ضریب مصرف (\u{2068}Traffic Multiplier\u{2069}) گذاشته‌اید، پنل حجم را با همان ضریب از سرویس کم می‌کند؛ مصرفی که فروشگاه نشان می‌دهد هم همان است، نه حجم واقعی.",
                "اینباندهای \u{2068}WireGuard\u{2069} خود \u{2068}Xray\u{2069} اینجا نشان داده نمی‌شوند، چون لینک اشتراک پنل چیزی برای آن‌ها نمی‌دهد.",
                "فروش یا تغییر اکانتی که پروتکلی غیر از \u{2068}Xray\u{2069} هم دارد، خاموش کردن سرویسی که روی چند اینباند \u{2068}Xray\u{2069} است، و حذف سرویس خاموش، هسته \u{2068}Xray\u{2069} را دوباره راه می‌اندازد و اتصال همه مشتری‌های آن سرور یک لحظه قطع می‌شود. پلن «پرداخت به ازای مصرف» را فقط روی یک اینباند \u{2068}Xray\u{2069} بفروشید.",
            ],
            traits: [self::MARK => 'VU', self::VENDOR => 'Sir-MmD', self::DOCS => 'https://github.com/Sir-MmD/vpn-ui'] + $this->capabilities()->traits(),
        );
    }

    /**
     * An account sits on inbounds the owner picks (inbounds); new credentials and a new subscription id are the shop's to
     * give it (rotation); its limits hold it to its plan's devices (ipLimit); its links are served only while the panel's
     * subscription server is on, which a new panel's is not (noLinks); and no admin route gives its config links (configs).
     *
     * The panel takes nearly any name, but a client's is also the login of its VPN protocols — a file's name on OpenVPN
     * — and a part of the addresses it is asked about under: the rule is what fits all of them. Three characters at least,
     * so that a name is never `.` or `..`, which it refuses.
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(
            inbounds: true,
            linkRotation: true,
            ipLimit: true,
            names: new ClientNameRule(min: 3, characters: 'A-Za-z0-9_.@-'),
            noLinks: "سرور اشتراک (\u{2068}Subscription\u{2069}) پنل خاموش است: آن را در تنظیمات پنل روشن کنید و سرور را دوباره بررسی کنید.",
            switches: true,
        );
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);

        // A server being tried before it is saved keeps its session for the client's life alone.
        $saved = $server->exists ? $server->id : null;

        return new VpnUiProvider(new VpnUiClient($http, $connection, PanelCredentials::of($server), $server->totp_secret, $this->tokens, $saved), $connection);
    }
}
