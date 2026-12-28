<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Eylandoo;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Choice;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Contracts\ShapedPerServer;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientNameRule;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;

/**
 * The Eylandoo connector (the panel its maker calls EylanPanel, and OVPN Manager before): OpenVPN, L2TP, Cisco, WireGuard
 * and sing-box on a main server and its nodes. A server's connection is the panel's address, an API key — the main
 * admin's or a reseller's, the one way in —, the zone of the panel server's clock (`meta.panel_timezone`: its ends are
 * dates of that clock) and the shared options. Its client is EylandooProvider. A server delivering configs renews no link
 * (ShapedPerServer: capabilitiesOf()).
 */
final class EylandooDriver implements ShapedPerServer
{
    private const KEY = 'eylandoo';

    /** The field of the panel server's clock's zone, kept in `meta`, as Hiddify's. */
    private const ZONE = 'panel_timezone';

    private const DEFAULT_ZONE = 'Asia/Tehran';

    /** The zones offered, Hiddify's. */
    private const ZONES = [
        'Asia/Tehran' => 'تهران',
        'UTC' => "\u{2068}UTC\u{2069}",
        'Europe/Moscow' => 'مسکو',
        'Asia/Shanghai' => 'شانگهای',
    ];

    /** An API key: the reference gives it no shape, so printable characters without a space. */
    private const KEY_PATTERN = '/^[!-~]{8,512}$/D';

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'Eylandoo',
            description: "پنل \u{2068}Eylandoo\u{2069} که با نام‌های \u{2068}EylanPanel\u{2069} و \u{2068}OVPN Manager\u{2069} هم شناخته می‌شود: \u{2068}OpenVPN\u{2069}، \u{2068}L2TP\u{2069}، \u{2068}Cisco\u{2069}، \u{2068}WireGuard\u{2069} و \u{2068}sing-box\u{2069} روی سرور اصلی و نودها، با یک لینک اشتراک برای هر کاربر.",
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/api» reads «api/».
                PanelConnection::address(
                    hint: "دامنه یا IP پنل با پورت آن (مثل \u{2068}https://panel.example.com:5000\u{2069})، بدون مسیر ورود پنل.",
                    placeholder: 'https://panel.example.com:5000',
                    pages: '#/[^/]#',
                    pagesRefusal: "فقط دامنه و پورت پنل را وارد کنید؛ مسیر ورود پنل، \u{2068}/api\u{2069} یا \u{2068}/sub\u{2069} را حذف کنید.",
                ),
                ...PanelCredentials::fields(
                    token: "کلید \u{2068}API\u{2069}",
                    tokenHint: "کلید را از بخش \u{2068}API Keys\u{2069} پنل بگیرید: کلید ادمین اصلی (پیشنهادی)، یا کلید یک نماینده پنل (\u{2068}Reseller\u{2069}).",
                    tokenPattern: self::KEY_PATTERN,
                    tokenMismatch: "کلید \u{2068}API\u{2069} باید کامل و بدون فاصله باشد (دست‌کم 8 کاراکتر)؛ آن را از بخش \u{2068}API Keys\u{2069} پنل کپی کنید.",
                    loginHint: null,
                ),
                new Choice(
                    self::ZONE,
                    'meta.' . self::ZONE,
                    self::DEFAULT_ZONE,
                    array_keys(self::ZONES),
                    refusal: 'یکی از گزینه‌های «ساعت سرور پنل» را انتخاب کنید.',
                    spec: new FieldSpec(
                        'ساعت سرور پنل',
                        hint: 'پنل پایان سرویس را فقط با تاریخ نگه می‌دارد و فروشگاه آن را با ساعت سرور پنل حساب می‌کند. اگر ساعت سرور پنل را عوض نکرده‌اید، روی بیشتر سرورهای خارج از ایران UTC است.',
                        advanced: true,
                        options: self::ZONES,
                    ),
                    required: false,
                ),
                ...PanelConnection::options(
                    subscriptionHint: 'اگر لینک اشتراک باید از آدرس دیگری داده شود، پیشوند کامل تا پیش از توکن و نام کاربر را بدهید؛ خالی = همان لینک پنل.',
                    subscriptionPlaceholder: 'https://sub.example.com/sub',
                ),
            ]),
            notes: [
                'آزمایشی: این اتصال روی پنل واقعی امتحان نشده است. پیش از فروش، با هر پروتکل یک سرویس آزمایشی وصل کنید و شروع زمان، مصرف، پایان و محدودیت تعداد کاربر را در پنل ببینید.',
                "خود پنل متن‌باز نیست؛ این اتصال از روی مستندات \u{2068}API\u{2069} پنل و ربات متن‌باز سازنده آن نوشته شده است.",
                'پنل باید به‌روز باشد (مستندات شهریور ۱۴۰۵ به بعد)؛ «تست اتصال» نسخه قدیمی را رد می‌کند.',
                "کلید \u{2068}API\u{2069} ادمین اصلی پیشنهاد می‌شود. با کلید یک نماینده پنل (\u{2068}Reseller\u{2069}) فقط کاربرهای خود او دیده می‌شوند و سقف‌هایش روی فروش اثر دارد؛ نماینده باید از نوع \u{2068}standard\u{2069} باشد. با نماینده اعتباری (\u{2068}credit\u{2069}) وقتی اعتبار تمام شود فروش رد می‌شود و فروشگاه از پیش خبردار نمی‌شود، چون پنل اعتبار باقی‌مانده را با این کلید نشان نمی‌دهد.",
                "تا وقتی این سرور سرویس دارد، کلید \u{2068}API\u{2069} آن را با کلید حساب دیگری از پنل عوض نکنید: پنل کاربرهای حساب قبلی را با کلید تازه نشان نمی‌دهد و فروشگاه سرویس‌هایشان را برای همیشه حذف‌شده می‌داند. کلید تازه همان حساب مشکلی ندارد.",
                "\u{2068}OpenVPN\u{2069}، \u{2068}L2TP\u{2069} و \u{2068}Cisco\u{2069} همیشه در فهرست اینباندها هستند، چون پنل نمی‌گوید کدام نصب است: فقط آن‌هایی را که روی پنل نصب و مجاز هستند برای فروش علامت بزنید. هر \u{2068}WireGuard\u{2069} و هر اینباند \u{2068}sing-box\u{2069} هم یک اینباند جداست.",
                'سرویس روی همه نودهایی که این کلید اجازه دارد ساخته می‌شود؛ نودی که بعدا اضافه شود به سرویس‌های قبلی اضافه نمی‌شود.',
                "«تحویل سرویس» را روی «لینک اشتراک» بگذارید: صفحه لینک همه پروتکل‌ها را دارد. کانفیگ فقط برای اینباندهای \u{2068}sing-box\u{2069} است؛ سروری که \u{2068}OpenVPN\u{2069}، \u{2068}L2TP\u{2069}، \u{2068}Cisco\u{2069} یا \u{2068}WireGuard\u{2069} می‌فروشد باید لینک اشتراک تحویل بدهد.",
                'زمان سرویس روزی است: پایان آن به نیمه‌شب بعد گرد می‌شود و هیچ‌وقت کمتر از زمان خریده‌شده نیست. «ساعت سرور پنل» را درست انتخاب کنید.',
                'زمان از اولین اتصال با روزهای کامل فروخته می‌شود، ولی مستندات نمی‌گوید اتصال با کدام پروتکل‌ها آن را شروع می‌کند: با هر پروتکلی که می‌فروشید یک بار وصل شوید و ببینید زمان در پنل شروع شده است؛ اگر نشود، آن سرویس هیچ‌وقت تمام نمی‌شود.',
                "محدودیت تعداد کاربر در این پنل برای هر پروتکل جداست: پلن یک‌کاربره با پنج پروتکل شاید پنج اتصال هم‌زمان بدهد، و مستندات نمی‌گوید \u{2068}WireGuard\u{2069} هم محدود می‌شود. به پلنی که محدودیت تعداد کاربر دارد پروتکل‌های کمی بدهید.",
                '«تعداد کاربر» بیشتر از 99 روی این پنل یعنی بدون محدودیت: پنل عددی برای نامحدود ندارد، پس پلن بدون محدودیت و پلن بیشتر از 99 کاربر هر دو با سقف 100 اتصال ساخته می‌شوند. کاربری که سقف اتصالش در پنل 100 یا بیشتر است، در فروشگاه بدون محدودیت دیده می‌شود.',
                "در \u{2068}sing-box\u{2069} هر دستگاهی که لینک را بخواند در پنل ثبت می‌شود و ثبت‌شده می‌ماند: مشتری که گوشی‌اش را عوض کند شاید دیگر وصل نشود تا دستگاه قبلی را در پنل، در فهرست دستگاه‌های (\u{2068}HWID\u{2069}) همان کاربر، حذف کنید (دکمه «حذف همه» همه را پاک می‌کند). فروشگاه این کار را نمی‌کند.",
                '«تغییر لینک» لینک اشتراک را عوض می‌کند و لینک قبلی از کار می‌افتد. مستندات نمی‌گوید رمزها و کلیدهای داخل کانفیگ‌ها هم عوض می‌شوند یا نه؛ برای همین روی سروری که کانفیگ تحویل می‌دهد نیست.',
            ],
            traits: [self::MARK => 'EY', self::VENDOR => 'eylandoo', self::DOCS => 'https://eylandoo.github.io/'] + $this->capabilities()->traits(),
        );
    }

    /**
     * Its protocols, WireGuard instances and sing-box inbounds are what a plan picks from (inbounds), any of them for one
     * user; `max_clients` holds a user to its devices (ipLimit); its ends are dates (wholeDays) and its quotas hundredths
     * of a MB (quotaStep); a user is switched off by hand and stays so (switches); a revoke gives a new subscription link
     * (rotation); its sing-box inbounds have share links (configs). At most: a server's own are capabilitiesOf()'s. The
     * L2TP and Cisco passwords the panel makes are on the link's page: no username and password is handed over.
     */
    public function capabilities(): Capabilities
    {
        return self::capabilitiesWith(linkRotation: true);
    }

    /**
     * What an Eylandoo server can do: a revoke renews the link; whether it renews what the configs carry is not
     * documented, so a server whose customers get configs offers no «تغییر لینک»: the old ones might go on working.
     */
    public function capabilitiesOf(Server $server): Capabilities
    {
        return self::capabilitiesWith(linkRotation: !$server->delivery()->configs());
    }

    /** Nothing of Eylandoo's own stands in a server's way. */
    public function problemOf(Server $server): ?string
    {
        return null;
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);
        $zone = $server->meta[self::ZONE] ?? null;

        return new EylandooProvider(
            new EylandooClient($http, $connection, PanelCredentials::of($server)),
            $connection,
            new \DateTimeZone(is_string($zone) && isset(self::ZONES[$zone]) ? $zone : self::DEFAULT_ZONE),
        );
    }

    /** What the panel takes as a username. */
    public static function names(): ClientNameRule
    {
        return new ClientNameRule(min: 1, max: 80, characters: 'A-Za-z0-9_-');
    }

    private static function capabilitiesWith(bool $linkRotation): Capabilities
    {
        return new Capabilities(
            inbounds: true,
            linkRotation: $linkRotation,
            ipLimit: true,
            names: self::names(),
            wholeDays: true,
            configs: true,
            switches: true,
            quotaStep: EylandooQuota::STEP,
            mostDevices: EylandooProvider::MOST_DEVICES,
        );
    }
}
