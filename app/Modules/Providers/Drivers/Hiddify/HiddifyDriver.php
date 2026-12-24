<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Hiddify;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Choice;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Security\Encrypter;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Contracts\ShapedPerServer;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientNameRule;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;

/**
 * The Hiddify Manager connector (10.50 and later): a multi-protocol panel that gives each user, by its UUID, every
 * protocol its server has on. A server's connection is the panel's admin link up to the admin's UUID — its address and
 * admin path (`base_url`) —, that admin's UUID as the API key — the one way in: Hiddify's API takes an admin's UUID, no
 * password —, the zone of the panel server's clock (`meta.panel_timezone`: Hiddify's days and times are its), and the
 * shared options. Its client is HiddifyProvider; the user path a panel tells for the links outlives a request
 * (HiddifyPaths, its file named with the shop's Encrypter). Its servers give configs only where the shop knows that
 * path (ShapedPerServer: capabilitiesOf()).
 */
final class HiddifyDriver implements ShapedPerServer
{
    private const KEY = 'hiddify';

    /** The field of the panel server's clock's zone, kept in `meta`. */
    private const ZONE = 'panel_timezone';

    /** A usual install's zone (Hiddify's installer sets it unless the panel is for Russia or China). */
    private const DEFAULT_ZONE = 'Asia/Tehran';

    /** The zones Hiddify's installs set, with how the owner knows theirs. */
    private const ZONES = [
        'Asia/Tehran' => 'تهران (نصب معمولی)',
        'UTC' => "\u{2068}UTC\u{2069} (نصب \u{2068}Docker\u{2069})",
        'Europe/Moscow' => 'مسکو (نصب برای روسیه)',
        'Asia/Shanghai' => 'شانگهای (نصب برای چین)',
    ];

    /** Why a server serves no link the shop knows, and what the owner does then (Capabilities::$noLinks). */
    private const NO_LINKS = 'پنل مسیر لینک کاربران را نگفت (به ادمین غیر سوپر ادمین در نسخه‌های پیش از 14 نمی‌گوید، و پنلی با کاربران خیلی زیاد ممکن است به‌موقع جواب ندهد): «آدرس اشتراک» را در تنظیمات پیشرفته سرور پر کنید و سرور را دوباره بررسی کنید.';

    /** An admin's UUID, in either case (sent in lower case). */
    private const UUID_PATTERN = '/^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$/D';

    /**
     * What the address must not be: the bare host (the admin path is needed: anything else reaches Hiddify's decoy site),
     * nor reach past the admin path — the admin's UUID, the panel's pages, its API.
     */
    private const PAGES = '#^/*\z|/(api|admin|static)(/|\z)|/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(/|\z)#i';

    public function __construct(
        private readonly Encrypter $encrypter,
        /** The folder the user paths panels told the shop are kept in (HiddifyPaths): the container's `panel.tokens`; '' keeps none. */
        private readonly string $pathsFolder = '',
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'Hiddify Manager',
            description: "پنل چندپروتکلی که هر کاربر را با یک UUID روی همه پروتکل‌های روشن سرور می‌سازد. فروشگاه با UUID یک ادمین به \u{2068}API\u{2069} آن وصل می‌شود و کل سرور را می‌فروشد.",
            form: new Form(self::KEY, [
                // Latin words and paths are wrapped in Unicode isolates (U+2068…U+2069): in a right-to-left line «/api» reads «api/».
                PanelConnection::address(
                    hint: "لینک پنل ادمین \u{2068}Hiddify\u{2069} تا پیش از UUID ادمین: دامنه و مسیر ادمین (مثل \u{2068}https://panel.example.com/AdminPath\u{2069})؛ UUID آخر لینک را در «کلید API» بدهید.",
                    placeholder: 'https://panel.example.com/AdminPath',
                    pages: self::PAGES,
                    pagesRefusal: "آدرس پنل لینک پنل ادمین است تا پیش از UUID ادمین، مثل \u{2068}https://panel.example.com/AdminPath\u{2069}: مسیر ادمین لازم است، ولی UUID و بخش‌هایی مثل \u{2068}/admin\u{2069} یا \u{2068}/api\u{2069} نه؛ UUID را در «کلید API» بدهید.",
                ),
                ...PanelCredentials::fields(
                    token: 'کلید API',
                    tokenHint: "UUID آخر لینک پنل ادمین (\u{2068}…/AdminPath/UUID\u{2069}): مال یک سوپر ادمین، یا ادمینی که کاربران فروشگاه زیرمجموعه او ساخته می‌شوند.",
                    tokenPattern: self::UUID_PATTERN,
                    tokenMismatch: "کلید API همان UUID آخر لینک پنل ادمین است، به شکل \u{2068}xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx\u{2069}.",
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
                        hint: "\u{2068}Hiddify\u{2069} پایان سرویس و آخرین اتصال را با ساعت سرور پنل می‌نویسد. نصب معمولی آن را روی تهران می‌گذارد (برای روسیه مسکو و برای چین شانگهای)، نصب \u{2068}Docker\u{2069} روی \u{2068}UTC\u{2069}.",
                        advanced: true,
                        options: self::ZONES,
                    ),
                    required: false,
                ),
                ...PanelConnection::options(
                    subscriptionHint: "لینک کاربران تا پیش از UUID کاربر: دامنه و مسیر کاربران (مثل \u{2068}https://sub.example.com/UserPath\u{2069}). خالی = مسیر را فروشگاه از پنل می‌خواند؛ اگر پنل نگوید، تا این را پر نکنید این سرور فروخته نمی‌شود.",
                    subscriptionPlaceholder: 'https://sub.example.com/UserPath',
                ),
            ]),
            notes: [
                "نسخه 10.50 و بالاتر \u{2068}Hiddify Manager\u{2069} پشتیبانی می‌شود.",
                'آدرس پنل لینک پنل ادمین است تا پیش از UUID ادمین، و «کلید API» همان UUID: مال یک سوپر ادمین، یا ادمینی که کاربران فروشگاه زیرمجموعه او هستند.',
                "\u{2068}Hiddify\u{2069} اینباند جدا ندارد: هر کاربر همه پروتکل‌های روشن سرور را می‌گیرد، پس پلن کل سرور را می‌فروشد. محدودیت دستگاه هم ندارد.",
                'زمان سرویس روزی است: پایان آن به آخر روز گرد می‌شود (هیچ‌وقت کمتر از زمان خریده‌شده نیست). زمانی که از اولین اتصال شروع می‌شود روزهای کامل است به‌علاوه باقی روز اولین اتصال: تست 3 ساعته یا 24 ساعته بین 24 تا 48 ساعت کار می‌کند. «ساعت سرور پنل» را درست انتخاب کنید.',
                'اگر پنل مسیر لینک کاربران را نگوید (ادمین غیر سوپر ادمین در نسخه‌های پیش از 14)، «آدرس اشتراک» را پر کنید؛ تا آن وقت این سرور فروخته نمی‌شود. برای دامنه‌ای که فقط برای لینک اشتراک است هم آن را پر کنید، و برای پنلی با کاربران خیلی زیاد: پنل این مسیر را در صفحه‌ای می‌گوید که همه کاربران را دارد و ممکن است به‌موقع جواب ندهد.',
                'فروشگاه مسیر لینک کاربران را یک روز نگه می‌دارد، و وقتی پنل به‌موقع جواب ندهد مسیر قبلی را تا یک هفته به کار می‌برد؛ اگر آن را در پنل عوض کردید، «بررسی اتصال» را بزنید تا مسیر تازه خوانده شود.',
                ...(HiddifyKeys::available() ? [] : ["«تغییر لینک» روی این سرور نیست: افزونه \u{2068}sodium\u{2069} در \u{2068}PHP\u{2069} هاست فعال نیست."]),
            ],
            traits: [self::MARK => 'HD', self::VENDOR => 'hiddify', self::DOCS => 'https://github.com/hiddify/Hiddify-Manager'] + $this->capabilities()->traits(),
        );
    }

    /**
     * A user gets every protocol on (no inbounds) and has no device limit. A new UUID with new WireGuard and SSH keys
     * renews its link and every config (rotation) — where PHP can mint the keys (sodium). Hiddify takes any name; the shop's
     * are held to Latin letters, digits and `_ . @ -`, at most 64: the name is the client's only label in the panel and in
     * its configs' titles, and so it reads alike in every app. Its terms are whole days, rounded up (wholeDays). Its links
     * are served once the shop knows where they start (noLinks): there is no subscription service to switch on. Its user
     * API there gives a user's configs (configs) — at most: a server's own are capabilitiesOf()'s.
     */
    public function capabilities(): Capabilities
    {
        return self::capabilitiesWith(configs: true);
    }

    /**
     * What a Hiddify server can do: its configs come from the user API under where its links start, so only while the
     * shop knows where — the server's «آدرس اشتراک», or the user path its panel told at its last check
     * (servers.serves_subscriptions) —; else it gives none, and is not offered as a way round its missing links.
     */
    public function capabilitiesOf(Server $server): Capabilities
    {
        return self::capabilitiesWith(configs: self::linksStartKnown($server));
    }

    /**
     * A server delivering configs alone whose links' start the shop does not know: never checked, or a panel that told
     * none — in Hiddify's own words. A delivery with the link has the link's own reasons (ServerReadiness).
     */
    public function problemOf(Server $server): ?string
    {
        $delivery = $server->delivery();
        if (!$delivery->configs() || $delivery->link() || self::linksStartKnown($server)) {
            return null;
        }

        return $server->serves_subscriptions === null
            ? 'سرور هنوز بررسی نشده است؛ کانفیگ‌ها از مسیر لینک کاربران پنل گرفته می‌شوند و تا آن مسیر معلوم نشود، سرور فروخته نمی‌شود.'
            : 'کانفیگ‌ها از مسیر لینک کاربران پنل گرفته می‌شوند؛ ' . self::NO_LINKS;
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $connection = PanelConnection::of($server);
        $credentials = PanelCredentials::of($server);
        $zone = $server->meta[self::ZONE] ?? null;
        $id = (int) ($server->id ?? 0);

        return new HiddifyProvider(
            new HiddifyClient($http, $connection, $credentials),
            $connection,
            new \DateTimeZone(is_string($zone) && isset(self::ZONES[$zone]) ? $zone : self::DEFAULT_ZONE),
            // One tried before it is saved keeps the path for its client's life alone.
            $id > 0 ? new HiddifyPaths($this->encrypter, $this->pathsFolder, $id . "\0" . $connection->baseUrl . "\0" . strtolower(trim((string) $credentials->token))) : null,
        );
    }

    private static function capabilitiesWith(bool $configs): Capabilities
    {
        return new Capabilities(
            linkRotation: HiddifyKeys::available(),
            names: new ClientNameRule(min: 1, max: 64, characters: 'A-Za-z0-9_.@-'),
            wholeDays: true,
            configs: $configs,
            noLinks: self::NO_LINKS,
            switches: true,
        );
    }

    /**
     * Whether the shop knows where the server's links start, from its row alone (no call to the panel): its «آدرس
     * اشتراک», or the user path its panel told at its last check.
     */
    private static function linksStartKnown(Server $server): bool
    {
        return PanelConnection::addresses($server)[1] !== '' || $server->serves_subscriptions === true;
    }
}
