<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Zagros;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Choice;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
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
 * The Zagros connector (ZagrosClient::FLOOR and later): Marzban's fork that runs other cores beside Xray. A server's
 * connection is the panel's address (the dashboard's, without /dashboard), an admin's username and password — the one
 * way in: Zagros's API has no keys —, which of the panel's two limits holds a service to its plan's devices
 * (DeviceLimit, `meta.limit_devices_by`), and the shared options. Its client is ZagrosProvider; the tokens it signs in
 * for outlive a request (PanelTokens).
 */
final class ZagrosDriver implements PanelDriver
{
    private const KEY = 'zagros';

    /** The field of the limit that holds a service to its plan's devices (DeviceLimit), kept in `meta`. */
    private const LIMIT = 'limit_devices_by';

    private const LOGIN_HINT = "نام کاربری و رمز یک ادمین پنل؛ همان که با آن وارد داشبورد می‌شوید. ادمین \u{2068}sudo\u{2069} همه کاربرهای پنل را می‌بیند، ادمین دیگر فقط کاربرهای خودش را.";

    public function __construct(private readonly PanelTokens $tokens) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'Zagros',
            description: "پنل چندهسته‌ای \u{2068}Zagros\u{2069}، ساخته‌شده از روی \u{2068}Marzban\u{2069}: هر کاربر با یک حجم، یک زمان و یک لینک روی چند هسته با هم سرویس می‌گیرد (\u{2068}Xray\u{2069}، \u{2068}sing-box\u{2069}، \u{2068}WireGuard\u{2069}، \u{2068}OpenVPN\u{2069}، \u{2068}SoftEther\u{2069}، \u{2068}SSH\u{2069} و …). اینجا اینباند هر هسته یک اینباند قابل فروش است و هر پلن می‌تواند اینباندهای چند هسته را با هم بدهد.",
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/dashboard» reads «dashboard/».
                PanelConnection::address(
                    hint: "همان آدرس داشبورد، بدون \u{2068}/dashboard\u{2069}.",
                    placeholder: 'https://panel.example.com:8000',
                    pages: '#/(dashboard|api|docs|redoc)(/|\z)#i',
                    pagesRefusal: "فقط آدرس پایه پنل را وارد کنید؛ \u{2068}/dashboard\u{2069} یا \u{2068}/api\u{2069} را حذف کنید.",
                ),
                ...PanelCredentials::loginAlone(self::LOGIN_HINT),
                new Choice(
                    self::LIMIT,
                    'meta.' . self::LIMIT,
                    DeviceLimit::Ip->value,
                    array_column(DeviceLimit::cases(), 'value'),
                    refusal: 'یکی از گزینه‌های «محدودیت تعداد کاربر» را انتخاب کنید.',
                    spec: new FieldSpec(
                        'محدودیت تعداد کاربر',
                        hint: "«محدودیت \u{2068}IP\u{2069}» آدرس‌های همزمان را می‌شمارد: مشتری که از وای‌فای به اینترنت موبایل می‌رود ممکن است چند دقیقه مسدود شود، و چند دستگاه پشت یک \u{2068}IP\u{2069} یکی حساب می‌شوند. «محدودیت دستگاه» دستگاه‌هایی را می‌شمارد که لینک اشتراک را می‌خوانند: برنامه‌ای که شناسه دستگاه نمی‌فرستد (و مرورگر) لینک را باز نمی‌کند، و کانفیگی که جدا به دست مشتری برسد محدود نمی‌شود؛ پس فقط وقتی اثر دارد که سرور لینک اشتراک تحویل بدهد. اگر این انتخاب را عوض کنید، هر سرویس موجود با اولین تغییرش از فروشگاه (مثل تمدید) به محدودیت تازه می‌رود.",
                        options: [
                            DeviceLimit::Ip->value => "محدودیت \u{2068}IP\u{2069}",
                            DeviceLimit::Hwid->value => "محدودیت دستگاه (\u{2068}HWID\u{2069})",
                            DeviceLimit::Both->value => 'هر دو',
                        ],
                    ),
                    required: false,
                ),
                ...PanelConnection::options(
                    subscriptionHint: "اگر لینک اشتراک باید از آدرس دیگری داده شود، پیشوند کامل تا پیش از توکن را بدهید؛ خالی = همان که در بخش «اشتراک‌ها» (\u{2068}Subscriptions\u{2069}) پنل تنظیم شده.",
                    subscriptionPlaceholder: 'https://sub.example.com/sub',
                ),
            ]),
            notes: [
                'نسخه ' . ZagrosClient::FLOOR . ' و بالاتر پشتیبانی می‌شود: در نسخه‌های قدیمی‌تر «تغییر لینک» فقط لینک اشتراک را عوض می‌کرد و کانفیگ‌های قبلی کار می‌کردند.',
                "\u{2068}Zagros\u{2069} کلید \u{2068}API\u{2069} ندارد؛ با نام کاربری و رمز یک ادمین پنل وصل شوید. ادمین \u{2068}sudo\u{2069} همه کاربرهای پنل را می‌بیند؛ ادمین دیگر فقط کاربرهای خودش را می‌بیند و در دسترسی‌هایش بخش «کاربران» (\u{2068}users\u{2069}) باید روی «مشاهده + ویرایش» (\u{2068}edit\u{2069}) باشد.",
                'هر حدی که پنل برای آن ادمین گذاشته (تعداد کاربر، مجموع حجم، مدت، تاریخ انقضا) روی فروش‌های این سرور هم هست و فروش بیرون از آن انجام نمی‌شود. ادمینی که فقط از روی قالب کاربر می‌سازد وصل نمی‌شود. وقتی مصرف کاربرهای ادمین به سقف مصرفش برسد، پنل همه آن‌ها را خاموش می‌کند.',
                'اینباندهای این سرور اینباندهای همه هسته‌های روشن پنل هستند، هر کدام با نام هسته‌اش. ادمینی که در پنل فقط اجازه بعضی اینباندها را دارد همان‌ها را می‌بیند.',
                "محدودیت دستگاه (\u{2068}HWID\u{2069}) فقط هنگام خواندن لینک اشتراک اعمال می‌شود: کانفیگی که مشتری جدا داشته باشد روی هر تعداد دستگاه کار می‌کند. پس برای آن «تحویل سرویس» را روی «لینک اشتراک» بگذارید و «کانفیگ‌های داخل لینک» را خاموش کنید. دستگاه ثبت‌شده با «تغییر لینک» یا تمدید پاک نمی‌شود؛ وقتی مشتری دستگاهش را عوض می‌کند، دستگاه قبلی را در پنل حذف کنید.",
                'زمان هر سرویس از لحظه ساخت یا تمدید شمرده می‌شود، نه از اولین اتصال.',
                "کانفیگ‌هایی که فروشگاه جدا تحویل می‌دهد («تحویل سرویس» روی «کانفیگ») فقط کانفیگ‌های \u{2068}Xray\u{2069} هستند؛ آنچه هسته‌های دیگر می‌دهند (لینک \u{2068}sing-box\u{2069}، فایل \u{2068}WireGuard\u{2069} و \u{2068}OpenVPN\u{2069}، نام کاربری و رمز \u{2068}SSH\u{2069}) فقط در لینک اشتراک است. پس سروری که اینباند هسته دیگری می‌فروشد باید لینک اشتراک هم تحویل بدهد.",
                "«تغییر لینک» لینک اشتراک و کلیدهای \u{2068}Xray\u{2069} و هسته‌های دیگر را عوض می‌کند؛ هسته‌ای که تعویض کلید ندارد، یا همان لحظه در آن ناموفق است، حسابش همان می‌ماند.",
                "«افزودن سرویس با لینک» روی این پنل فقط با یکی از کانفیگ‌های \u{2068}Xray\u{2069} سرویس کار می‌کند، نه با لینک اشتراک: \u{2068}Zagros\u{2069} راهی ندارد که فروشگاه بپرسد یک لینک اشتراک مال کدام کاربر است.",
                "\u{2068}Zagros\u{2069} هر ورود را به ادمین‌های پنل گزارش می‌دهد؛ برای نگرفتن گزارش ورودهای فروشگاه، \u{2068}IP\u{2069} هاست فروشگاه را در \u{2068}LOGIN_NOTIFY_WHITE_LIST\u{2069} فایل \u{2068}.env\u{2069} پنل بگذارید. ورود ناموفق همیشه گزارش می‌شود، همراه رمزی که فرستاده شده؛ \u{2068}NOTIFY_LOGIN=false\u{2069} همه این گزارش‌ها را خاموش می‌کند.",
            ],
            traits: [self::MARK => 'ZG', self::VENDOR => 'ZagrosGM', self::DOCS => 'https://github.com/ZagrosGM/Zagros'] + $this->capabilities()->traits(),
        );
    }

    /**
     * The inbounds of every core the panel runs are what a plan picks from (inbounds); revoking a subscription gives new
     * secrets and a new link (rotation); a user is held to its plan's devices, by the limit its server chose
     * (DeviceLimit), so extra ones are sold (ipLimit); every user it answers about carries its Xray config links
     * (configs). Zagros takes a username of 3 to 32 letters, digits and `_` — and `- . @` after three of those, which the
     * shop's names do without: the rule is that narrower one, so the panel never refuses a name the shop gives.
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(inbounds: true, linkRotation: true, ipLimit: true, names: new ClientNameRule(min: 3, max: 32, characters: 'A-Za-z0-9_'), configs: true, switches: true);
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);
        $limit = $server->meta[self::LIMIT] ?? null;

        // A server being tried before it is saved keeps its token for the client's life alone.
        $saved = $server->exists ? $server->id : null;

        return new ZagrosProvider(new ZagrosClient($http, $connection, PanelCredentials::of($server), $this->tokens, $saved), $connection, $http->logger, (is_string($limit) ? DeviceLimit::tryFrom($limit) : null) ?? DeviceLimit::Ip);
    }
}
