<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgDashboard;

use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Support\PanelSecrets;
use App\Support\Text;

/**
 * WGDashboard answered and refused the call: `panelMessage` is its `message`. It refuses most things with an HTTP 200
 * whose `status` is false, so the sentence, never the status, is what the hints go by (refused()). A write it calls an
 * «Internal server error» may have been done in part — it writes its database and the tunnel one after the other, and
 * undoes neither —, as may one it answered with a 5xx: mayHaveBeenDone(). The rest are the shop's own findings: a name
 * taken, which the panel does not mind, two peers by one name, a record in a peer's notes that is not to be read, a
 * peer that came out otherwise than sold.
 */
final class WgDashboardApiException extends PanelApiException
{
    /** HTTP 409: what the shop takes for a name taken (ProvisioningService). */
    private const CONFLICT = 409;

    /** The panel's word for a command of its own that failed, whatever it had done before. */
    private const BROKE_OFF = '/^Internal server error|^Add peers failed|^Failed to save configuration/i';

    /**
     * How a peer asked for without an address is refused when its tunnel has none left (API_addPeers() picks none,
     * addPeers() then finds the list empty).
     */
    private const NO_ADDRESS = '/^Allowed IPs entry format is incorrect|^No more available IP/i';

    /** What the panel refuses every change of a peer for, though it took it as the peer was made. */
    private const NO_MTU = '/^MTU format is not correct/i';
    private const NO_ROUTES = '/^Endpoint Allowed IPs format is incorrect/i';

    private const NO_CONFIGURATION = '/^Configuration does not exist|^Please provide configuration name/i';

    /** The panel's word to the deletion of a job it dropped by itself. */
    private const NO_JOB = 'Job does not exist';

    /** Its word to a change of a peer it has not, or has shut out: most of its routes know no difference. */
    private const NO_PEER = 'Peer does not exist';

    /** The most of a version shown: one is a few numbers, whatever a panel answers for it. */
    private const VERSION_MOST = 40;

    private const HINT_BROKE_OFF = "\u{2068}WGDashboard\u{2069} هنگام این کار خطای داخلی داد؛ معمولا خود تونل روی سرور بالا نمی‌آید یا تنظیمش ایراد دارد. در پنل ببینید آن \u{2068}Configuration\u{2069} روشن می‌شود یا نه و دوباره امتحان کنید.";
    private const HINT_NO_ADDRESS = "آدرس آزادی روی این تونل نمانده است؛ در \u{2068}WGDashboard\u{2069} محدوده \u{2068}Address\u{2069} آن \u{2068}Configuration\u{2069} را بزرگ‌تر کنید یا \u{2068}Peer\u{2069}های بی‌استفاده را حذف کنید.";
    private const HINT_NO_CONFIGURATION = "این تونل دیگر در \u{2068}WGDashboard\u{2069} نیست یا نامش عوض شده؛ اینباندهای این سرور را دوباره بخوانید و در پلن، تونلی را انتخاب کنید که در پنل هست.";
    private const HINT_NO_CONFIGURATIONS = "\u{2068}WGDashboard\u{2069} جواب داد ولی هنوز هیچ تونلی ندارد. در پنل یک \u{2068}Configuration\u{2069} بسازید و دوباره امتحان کنید؛ هر \u{2068}Configuration\u{2069} یک اینباند قابل فروش است.";
    private const HINT_NONE_LOADED = "\u{2068}WGDashboard\u{2069} جواب داد ولی هیچ تونلی در فهرستش نیست؛ معمولا یعنی پنل نتوانسته فایل تونل‌ها را بخواند. تا وقتی برگردند، فروشگاه سرویس‌هایشان را حذف‌شده حساب نمی‌کند. در پنل ببینید \u{2068}Configuration\u{2069}ها دیده می‌شوند یا نه.";
    private const HINT_MTU = "\u{2068}WGDashboard\u{2069} اجازه تغییر \u{2068}Peer\u{2069}ی را که \u{2068}MTU\u{2069} آن بیشتر از 1460 است نمی‌دهد. در \u{2068}Settings\u{2069} › \u{2068}Peers Settings\u{2069} پنل (یا تنظیم خود آن \u{2068}Configuration\u{2069}) \u{2068}MTU\u{2069} را 1420 بگذارید؛ برای سرویسی که از قبل هست، در تنظیم همان \u{2068}Peer\u{2069}.";
    private const HINT_ROUTES = "\u{2068}Endpoint Allowed IPs\u{2069} در \u{2068}WGDashboard\u{2069} خالی یا نادرست است و پنل برای همین اجازه تغییر \u{2068}Peer\u{2069} را نمی‌دهد. در \u{2068}Settings\u{2069} › \u{2068}Peers Settings\u{2069} پنل آن را \u{2068}0.0.0.0/0\u{2069} بگذارید.";
    private const HINT_AMNEZIA = "این تونل \u{2068}AmneziaWG\u{2069} است و فروشگاه روی \u{2068}WGDashboard\u{2069} فقط تونل \u{2068}WireGuard\u{2069} می‌فروشد: پنل محدودیت حجم و زمان را روی تونل \u{2068}AmneziaWG\u{2069} گم می‌کند. در پلن یک تونل \u{2068}WireGuard\u{2069} انتخاب کنید.";
    private const HINT_TWO = "در \u{2068}WGDashboard\u{2069} دو \u{2068}Peer\u{2069} با همین نام هست و فروشگاه نمی‌داند کدام مال این سرویس است؛ در پنل نام یکی را عوض کنید.";
    private const HINT_RECORD = "نوشته‌ای که فروشگاه در \u{2068}Notes\u{2069} این \u{2068}Peer\u{2069} گذاشته بود (داخل کروشه، با \u{2068}shop\u{2069} شروع می‌شود) عوض شده و خوانده نمی‌شود، و حجم و پایان سرویس فقط آنجا نوشته شده است. اگر متن قبلی را دارید آن را برگردانید؛ وگرنه سرویس را از فروشگاه تمدید کنید یا حجم و زمانش را عوض کنید تا فروشگاه آن را از نو بنویسد.";
    private const HINT_UNRECORDED = "فروشگاه این \u{2068}Peer\u{2069} را نساخته و \u{2068}WGDashboard\u{2069} حجم یا پایان آن را به شکلی که خوانده شود نمی‌گوید. سرویس را یک بار از فروشگاه تمدید کنید یا حجم و زمانش را عوض کنید تا فروشگاه آن‌ها را در \u{2068}Notes\u{2069} این \u{2068}Peer\u{2069} بنویسد.";
    private const HINT_NOT_KEPT = "مشخصات این \u{2068}Peer\u{2069} در \u{2068}WGDashboard\u{2069} با آنچه فرستاده شد یکی نیست؛ شاید همان لحظه کس دیگری آن را در پنل عوض کرده باشد. سرویس را در پنل بررسی کنید و دوباره امتحان کنید.";
    private const HINT_ADDRESS_CLASH = "دو \u{2068}Peer\u{2069} در یک لحظه روی این تونل ساخته شد و \u{2068}WGDashboard\u{2069} به هر دو یک آدرس داد؛ برای همین \u{2068}Peer\u{2069} تازه همان لحظه حذف شد. دوباره امتحان کنید.";
    private const HINT_NOT_WHOLE = "\u{2068}WGDashboard\u{2069} همان لحظه داشت فهرست \u{2068}Peer\u{2069}ها را از نو می‌خواند و جوابش کامل نبود؛ چند ثانیه بعد دوباره امتحان کنید.";
    private const HINT_LIMITS_LOST = "\u{2068}WGDashboard\u{2069} محدودیت حجم و زمان این \u{2068}Peer\u{2069} را گم کرده و فروشگاه هنوز نتوانسته آن را برگرداند؛ همگام‌سازی بعدی دوباره امتحان می‌کند. اگر باز هم نشد، در پنل ببینید تونل آن روشن است یا نه و لاگ فروشگاه را بررسی کنید.";
    private const HINT_TOO_SLOW = "\u{2068}WGDashboard\u{2069} کند جواب داد و این تغییر نیمه‌کاره ماند. وقتی پنل روان شد دوباره امتحان کنید؛ اگر تکرار شد «تایم‌اوت اتصال» سرور را بیشتر کنید.";
    private const HINT_FILE = "فایل کانفیگ این \u{2068}Peer\u{2069} در \u{2068}WGDashboard\u{2069} بزرگ‌تر از آن است که فروشگاه بتواند به مشتری بدهد (یا متن خوانایی نیست). معمولا فهرست \u{2068}Endpoint Allowed IPs\u{2069} یا تنظیم‌های \u{2068}AmneziaWG\u{2069} آن تونل خیلی بلند است؛ آن را در پنل کوتاه کنید.";

    /** Read before the sentence is masked, as every rule on it is. */
    private readonly bool $brokeOff;

    private readonly bool $noJob;

    private readonly bool $noPeer;

    public function __construct(string $method, string $path, int $httpStatus, string $panelMessage, string $hint = '', private readonly bool $outOfUse = false)
    {
        $this->brokeOff = $method !== 'GET' && preg_match(self::BROKE_OFF, $panelMessage) === 1;
        $this->noJob = $panelMessage === self::NO_JOB;
        $this->noPeer = $panelMessage === self::NO_PEER;
        parent::__construct(self::callFailed('WGDashboard', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint, write: $method !== 'GET');
    }

    /** The panel's refusal of a call, with what to do about it where its sentence says. */
    public static function refused(string $method, string $path, int $httpStatus, string $panelMessage): self
    {
        return new self($method, $path, $httpStatus, $panelMessage, match (true) {
            preg_match(self::NO_ADDRESS, $panelMessage) === 1 => self::HINT_NO_ADDRESS,
            preg_match(self::NO_CONFIGURATION, $panelMessage) === 1 => self::HINT_NO_CONFIGURATION,
            preg_match(self::NO_MTU, $panelMessage) === 1 => self::HINT_MTU,
            preg_match(self::NO_ROUTES, $panelMessage) === 1 => self::HINT_ROUTES,
            $httpStatus >= 500 || preg_match(self::BROKE_OFF, $panelMessage) === 1 => self::HINT_BROKE_OFF,
            default => '',
        });
    }

    /** A new peer by a name one on the panel has already. */
    public static function taken(string $name): self
    {
        return new self('POST', '/api/addPeers', self::CONFLICT, "a peer called \"{$name}\" already exists");
    }

    /** A new peer for a configuration the panel does not have: refused before anything is sent. */
    public static function missingConfiguration(string $configuration): self
    {
        return new self('POST', '/api/addPeers', 404, "no configuration \"{$configuration}\"", self::HINT_NO_CONFIGURATION);
    }

    /** A panel without a tunnel to sell. */
    public static function noConfigurations(): self
    {
        return new self('GET', '/api/getWireguardConfigurations', 200, 'the panel has no WireGuard configuration', self::HINT_NO_CONFIGURATIONS);
    }

    /** A new peer for a configuration nothing can be sold on just now (Unsellable): refused before anything is sent. */
    public static function unsellable(string $configuration, Unsellable $why): self
    {
        return new self('POST', '/api/addPeers', 422, "\"{$configuration}\" is not sold on: {$why->name}", $why === Unsellable::Amnezia ? self::HINT_AMNEZIA : $why->hint());
    }

    /** A panel none of whose configurations can be sold on, for the reason that is `$why` (Unsellable). */
    public static function nothingToSell(Unsellable $why): self
    {
        return new self('GET', '/api/getWireguardConfigurations', 200, "no configuration can be sold on: {$why->name}", $why->hint());
    }

    /** Peers by the one name asked for, none of them known to be the shop's alone: none is guessed to be. */
    public static function twoByName(): self
    {
        return new self('GET', '/api/getWireguardConfigurationInfo', 200, 'several peers by the one name asked for', self::HINT_TWO);
    }

    /** A record of the shop's in a peer's notes that is not as the shop wrote it. */
    public static function recordUnreadable(): self
    {
        return new self('GET', '/api/getWireguardConfigurationInfo', 200, 'the shop\'s record in the peer\'s notes was changed', self::HINT_RECORD);
    }

    /** A peer without the shop's record whose limits the panel does not tell: read as none, it would be sold as unlimited. */
    public static function unrecorded(): self
    {
        return new self('GET', '/api/getWireguardConfigurationInfo', 200, 'the peer has no record of the shop\'s, and the panel does not tell its limits', self::HINT_UNRECORDED);
    }

    /** A peer read back after a change otherwise than it was made. */
    public static function notKept(): self
    {
        return new self('POST', '/api/updatePeerSettings', 200, 'the peer is not as it was just made', self::HINT_NOT_KEPT);
    }

    /** A new peer whose address another has too, or that lost its own to one. */
    public static function addressClash(): self
    {
        return new self('POST', '/api/addPeers', 200, 'two peers made at once got one address', self::HINT_ADDRESS_CLASH);
    }

    /** A configuration that lists other peers each time it is asked: nobody is said to be gone from it. */
    public static function notWhole(): self
    {
        return new self('GET', '/api/getWireguardConfigurationInfo', 200, 'the peers were being read anew as they were listed', self::HINT_NOT_WHOLE);
    }

    /**
     * A panel that lists no tunnel as its clients are looked for: it may have loaded none, and nobody can be read from it
     * until it does.
     */
    public static function noneLoaded(): self
    {
        return new self('GET', '/api/getWireguardConfigurations', 200, 'the panel lists no configuration', self::HINT_NONE_LOADED, outOfUse: true);
    }

    /**
     * Tunnels the shop knows that the panel does not list, as it lists none it could not load: whoever is in them was not
     * seen, and nobody is said to be gone.
     *
     * @param non-empty-list<string> $configurations
     */
    public static function notLoaded(array $configurations): self
    {
        $names = implode('، ', array_map(Text::isolated(...), $configurations));
        $hint = count($configurations) === 1
            ? "تونل {$names} الان در فهرست \u{2068}WGDashboard\u{2069} نیست؛ معمولا یعنی پنل نتوانسته فایل آن را بخواند. تا وقتی برگردد، فروشگاه سرویس‌هایش را حذف‌شده حساب نمی‌کند. فایل آن \u{2068}Configuration\u{2069} را روی سرور پنل بررسی کنید. اگر خودتان آن را حذف کرده‌اید یا نامش را عوض کرده‌اید، در پنل یک \u{2068}Configuration\u{2069} خالی با همان نام قبلی بسازید و نگه دارید (لازم نیست روشن باشد)؛ در همگام‌سازی بعدی سرویس‌هایی که دیگر روی پنل نیستند حذف‌شده حساب می‌شوند. اگر نامش را عوض کرده‌اید، در اینباندهای این سرور یک بار هم «به‌روزرسانی از پنل» را بزنید تا فروشگاه نام تازه را بشناسد."
            : "این تونل‌ها در فهرست \u{2068}WGDashboard\u{2069} نیستند: {$names}. معمولا یعنی پنل نتوانسته فایل آن‌ها را بخواند. تا وقتی برگردند، فروشگاه سرویس‌هایشان را حذف‌شده حساب نمی‌کند. فایل آن \u{2068}Configuration\u{2069}ها را روی سرور پنل بررسی کنید. اگر خودتان آن‌ها را حذف کرده‌اید یا نامشان را عوض کرده‌اید، در پنل برای هر کدام یک \u{2068}Configuration\u{2069} خالی با همان نام قبلی بسازید و نگه دارید (لازم نیست روشن باشند)؛ در همگام‌سازی بعدی سرویس‌هایی که دیگر روی پنل نیستند حذف‌شده حساب می‌شوند. اگر نامشان را عوض کرده‌اید، در اینباندهای این سرور یک بار هم «به‌روزرسانی از پنل» را بزنید تا فروشگاه نام‌های تازه را بشناسد.";

        return new self('GET', '/api/getWireguardConfigurations', 200, 'the panel does not list a configuration the shop knows: ' . implode(', ', $configurations), $hint);
    }

    /** A peer in no list just read, where nobody can wait for a second look (findClient() for a person's screen). */
    public static function notSeen(): self
    {
        return new self('GET', '/api/getWireguardConfigurationInfo', 200, 'the peer is not in the list just read, and one look does not say that it is gone');
    }

    /**
     * A peer that is in without the jobs of its record, and they were not put back: nothing ends it, so nobody reads it
     * as used up or ended, and the shop keeps coming back to it.
     */
    public static function limitsLost(): self
    {
        return new self('GET', '/api/getWireguardConfigurationInfo', 200, 'the peer runs without the limits it was sold, and they are not back yet', self::HINT_LIMITS_LOST);
    }

    /** A change stopped between its steps, the time one call may take being up. */
    public static function tooSlow(): self
    {
        return new self('POST', '/api/updatePeerSettings', 200, 'the panel answered too slowly to finish the change', self::HINT_TOO_SLOW);
    }

    /** A peer's file that cannot be handed over whole. */
    public static function fileNotCarried(): self
    {
        return new self('GET', '/api/downloadPeer', 200, 'the peer\'s file is too long to hand over, or no text', self::HINT_FILE);
    }

    /**
     * A panel not known to be `$floor` or later, whose reason is the way in itself. What it answered is shown as a version
     * alone, in this order: the server's secrets masked, characters no version has dropped, the secrets masked again (one
     * a dropped character split is whole only now), then cut.
     */
    public static function tooOld(string $version, string $floor): self
    {
        $version = PanelSecrets::hide((string) preg_replace('/[^A-Za-z0-9.+_-]/', '', PanelSecrets::hide($version)));
        $version = mb_substr($version, 0, self::VERSION_MOST);
        $is = $version === '' ? 'این پنل نسخه‌اش را نگفت' : 'نسخه این پنل ' . Text::isolated($version) . ' است';
        $hint = "{$is} و فروشگاه با \u{2068}WGDashboard\u{2069} {$floor} و بالاتر کار می‌کند: نسخه‌های قبلی یک ایراد امنیتی دارند که وقتی کلید \u{2068}API\u{2069} روشن است راه ورود بدون رمز به پنل را باز می‌گذارد. پنل را به‌روز کنید.";

        return new self('GET', '/api/getDashboardVersion', 200, $version === '' ? 'WGDashboard did not say its version' : "WGDashboard {$version} is not known to be {$floor} or later", $hint, outOfUse: true);
    }

    /** Whether the panel's own command failed midway through a write. */
    public function brokeOff(): bool
    {
        return $this->brokeOff;
    }

    /** Whether the panel has no such job, or no more. */
    public function saysNoJob(): bool
    {
        return $this->noJob;
    }

    /** Whether the panel has no such peer, or has shut it out. */
    public function saysNoPeer(): bool
    {
        return $this->noPeer;
    }

    /** There is one admin, whose key sees every peer: nothing is hidden from it. */
    public function hidesAnothersClient(): bool
    {
        return false;
    }

    /** A panel too old refuses every call there is; one that lists no tunnel, every call about a client. */
    public function unavailable(): bool
    {
        return $this->outOfUse;
    }

    protected function leavesWriteOpen(): bool
    {
        return $this->brokeOff || parent::leavesWriteOpen();
    }
}
