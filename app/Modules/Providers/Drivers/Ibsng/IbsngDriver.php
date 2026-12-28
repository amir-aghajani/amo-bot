<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Ibsng;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\Ruled;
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
 * The IBSng connector (ParsPooyesh's accounting system, the free A1.24): users with a username and password, whom a VPN
 * server — MikroTik, a Linux one, Cisco — asks IBSng about by RADIUS. A server's connection is the address its API is
 * reached at, a GOD admin's username and password — the one way in — and the shared options without the subscription
 * links' address, for it has no links. Its client is IbsngProvider.
 */
final class IbsngDriver implements PanelDriver
{
    private const KEY = 'ibsng';

    private const LOGIN_HINT = "نام کاربری و رمز ادمینی که دسترسی \u{2068}GOD\u{2069} دارد. این رمز با هر درخواست فرستاده می‌شود، پس آدرس بالا بهتر است \u{2068}https\u{2069} باشد. رمز اولیه \u{2068}system / system\u{2069} پذیرفته نمی‌شود.";

    private const NO_LINKS = "\u{2068}IBSng\u{2069} لینک اشتراک ندارد و به هر مشتری نام کاربری و رمز می‌دهد: در فرم سرور، «تحویل سرویس» را روی «نام کاربری و رمز» بگذارید.";

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'IBSng',
            description: "سیستم حسابداری (اکانتینگ) \u{2068}IBSng\u{2069}: سرور \u{2068}VPN\u{2069} شما (\u{2068}MikroTik\u{2069}، لینوکس، \u{2068}Cisco\u{2069}) با \u{2068}RADIUS\u{2069} از آن می‌پرسد چه کسی وصل شود. مشتری نام کاربری و رمز می‌گیرد و گروه‌های پنل همان چیزی است که در پلن انتخاب می‌کنید.",
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/IBSng» reads «IBSng/».
                PanelConnection::address(
                    hint: "آدرس \u{2068}API\u{2069} پنل (\u{2068}XML-RPC\u{2069})، نه صفحه‌های \u{2068}/IBSng\u{2069}: بهتر است یک مسیر \u{2068}HTTPS\u{2069} باشد که \u{2068}Apache\u{2069} همان سرور به \u{2068}127.0.0.1:1235\u{2069} می‌رساند. اگر خود پورت را باز کرده‌اید: \u{2068}http://IP:1235\u{2069}.",
                    placeholder: 'https://ibs.example.com/shop-rpc',
                    pages: '#/IBSng(/|\z)#i',
                    pagesRefusal: "این آدرس صفحه‌های وب \u{2068}IBSng\u{2069} است؛ آدرس \u{2068}API\u{2069} آن (پورت \u{2068}1235\u{2069} یا مسیری که به آن داده‌اید) را وارد کنید.",
                ),
                ...array_map(self::noFactoryLogin(...), PanelCredentials::loginAlone(self::LOGIN_HINT)),
                ...PanelConnection::options(null),
            ]),
            notes: [
                "فقط نسخه رایگان \u{2068}A1.24\u{2069} پشتیبانی می‌شود. نسخه‌های تجاری (\u{2068}C\u{2069}، \u{2068}D\u{2069} و \u{2068}E\u{2069}) فعلا پشتیبانی نمی‌شوند.",
                "\u{2068}API\u{2069} پنل در ابتدا فقط از داخل خود سرور باز است و باید بازش کنید: یا در تنظیمات \u{2068}Apache\u{2069} همان سرور یک مسیر \u{2068}HTTPS\u{2069} به \u{2068}127.0.0.1:1235\u{2069} بدهید (پیشنهاد ما)، یا در تنظیمات پنل \u{2068}IBS_SERVER_IP\u{2069} را \u{2068}0.0.0.0\u{2069} بگذارید و پورت \u{2068}1235\u{2069} را باز کنید. در هر دو حالت فقط \u{2068}IP\u{2069} هاست فروشگاه را مجاز کنید.",
                "ادمین فروشگاه باید دسترسی \u{2068}GOD\u{2069} داشته باشد، چون این نسخه تعیین حجم را به ادمین دیگری اجازه نمی‌دهد. کسی که رمز ادمین \u{2068}GOD\u{2069} را داشته باشد و به این \u{2068}API\u{2069} برسد، می‌تواند هر فرمانی روی آن سرور اجرا کند؛ پس رمز اولیه (\u{2068}system / system\u{2069}) را عوض کنید و \u{2068}API\u{2069} را برای همه باز نگذارید.",
                "«تحویل سرویس» باید روی «نام کاربری و رمز» بماند؛ \u{2068}IBSng\u{2069} لینک و کانفیگ ندارد. آدرس سرور \u{2068}VPN\u{2069} و روش اتصال را پنل به فروشگاه نمی‌گوید: آن را در توضیح پلن یا بخش «آموزش» برای مشتری بنویسید.",
                'هر سرویس در یک گروه است، پس روی این سرور فقط یک گروه را می‌توانید برای فروش علامت بزنید. برای فروش چند گروه، همین پنل را چند بار به‌عنوان سرور اضافه کنید.',
                'گروهی که می‌فروشید باید یک شارژ اینترنت با قیمت صفر داشته باشد و خودش قفل، تاریخ انقضا یا سقف دوره‌ای نداشته باشد؛ گروهی که این‌طور نباشد در فهرست خاموش است و دلیلش کنار نامش نوشته می‌شود. حجم، مدت و تعداد کاربر را فروشگاه برای هر کاربر جدا می‌گذارد.',
                sprintf("«تعداد کاربر» بیشتر از \u{2068}%d\u{2069} روی این پنل یعنی بدون محدودیت.", IbsngProvider::MOST_DEVICES),
                'زمان هر سرویس از لحظه ساخت یا تمدید شمرده می‌شود، نه از اولین اتصال.',
                "در هر قانون شارژ گروه، \u{2068}Max BW KBytes/Sec\u{2069} را دست‌کم \u{2068}12800\u{2069} بگذارید (\u{2068}100 Mbps\u{2069}). مقدار اولیه‌اش فقط \u{2068}8\u{2069} است و در فهرست قانون‌ها با نام \u{2068}Assumed KPS\u{2069} می‌آید. \u{2068}IBSng\u{2069} از روی همین عدد تصمیم می‌گیرد کی دوباره حجم را نگاه کند: اگر از سرعت واقعی کمتر باشد، مشتری می‌تواند در یک اتصال تا چند ساعت بیشتر از حجمش مصرف کند؛ عدد بیشتر ضرری ندارد. این عدد کنار نام هر گروه نوشته می‌شود و گروهی که کمتر از \u{2068}12800\u{2069} دارد خاموش است. اگر خط سریع‌تری دارید یا چند دستگاه با هم وصل می‌شوند، عدد را بیشتر بگذارید تا کسی از حجمش رد نشود.",
                "روی \u{2068}MikroTik\u{2069}، در تنظیمات \u{2068}Ras\u{2069} پنل \u{2068}mikrotik_snmp_enabled\u{2069} را \u{2068}0\u{2069} کنید و در خود \u{2068}MikroTik\u{2069} گزارش هر یک دقیقه (\u{2068}Interim Update\u{2069}) را روشن کنید؛ وگرنه هر \u{2068}4 GB\u{2069} مصرف در یک اتصال می‌تواند از حساب بیفتد. روی سرورهای لینوکس (\u{2068}pppd\u{2069}) این مشکل راهی ندارد: \u{2068}IBSng\u{2069} در هر اتصال و هر جهت فقط تا \u{2068}4 GB\u{2069} را درست می‌شمارد.",
                "خاموش کردن سرویس و «تغییر لینک» (که اینجا رمز تازه می‌دهد) اتصال باز مشتری را هم قطع می‌کنند، ولی این کار را سرور \u{2068}VPN\u{2069} انجام می‌دهد و پنل نتیجه‌اش را نمی‌گوید: اگر انجام نشود، اتصال باز تا پایان خودش می‌ماند و اتصال بعدی پذیرفته نمی‌شود.",
            ],
            traits: [self::MARK => 'IB', self::VENDOR => 'ParsPooyesh', self::DOCS => 'https://github.com/ParspooyeshFanavar/ibsng-docs'] + $this->capabilities()->traits(),
        );
    }

    /**
     * A user is in one group, which gives it its charge, its addresses and its speed (inbounds, oneInbound); its password
     * is the shop's to change (linkRotation), read back in clear with its username (credentials); `multi_login` holds it
     * to its plan's devices (ipLimit), its largest number standing for "no limit" (mostDevices); its lock keeps it out
     * until taken away (switches). It has no links at all (noLinks), so a new server hands over the username and password
     * (delivery).
     *
     * A deadline is kept to the second (no whole days). A term from the first connection is sent as one that far from the
     * sale, which the shop takes for it without a claim of its own: IBSng's can wait for ever (IbsngProvider).
     *
     * IBSng takes letters, digits and `_ . -` of any length (check_username_pattern). The rule is narrower: IBSng cuts a
     * session on MikroTik with a command that names the user without quotes, in which `-` and `.` mean something else.
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(
            inbounds: true,
            linkRotation: true,
            ipLimit: true,
            names: new ClientNameRule(min: 3, max: 32, characters: 'A-Za-z0-9_'),
            oneInbound: true,
            noLinks: self::NO_LINKS,
            credentials: true,
            switches: true,
            delivery: Delivery::Credentials,
            mostDevices: IbsngProvider::MOST_DEVICES,
        );
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $credentials = PanelCredentials::of($server);

        return new IbsngProvider(new IbsngClient($http, PanelConnection::of($server), $credentials), $http->logger, IbsngClient::isFactory($credentials->username, $credentials->password));
    }

    /**
     * The password's field refusing the sign-in every new IBSng comes with; any other field as it is.
     *
     * @param Field<mixed> $field
     * @return Field<mixed>
     */
    private static function noFactoryLogin(Field $field): Field
    {
        return $field->name !== 'password' ? $field : new Ruled(
            $field,
            static fn(array $values): ?string => IbsngClient::isFactory(self::typed($values, 'username'), self::typed($values, 'password')) ? IbsngClient::HINT_FACTORY : null,
        );
    }

    /** @param array<string, mixed> $values */
    private static function typed(array $values, string $name): ?string
    {
        $value = $values[$name] ?? null;

        return is_string($value) ? $value : null;
    }
}
