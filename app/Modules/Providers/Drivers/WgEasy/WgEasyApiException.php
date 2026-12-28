<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgEasy;

use App\Modules\Providers\Exceptions\PanelApiException;

/**
 * wg-easy answered and refused the call, or the shop refused it in its place: `panelMessage` is the panel's `message`;
 * the message names the call, for the log. What the panel cannot do is refused before anything is sent: a traffic limit
 * (noQuota()), a second client by one name (taken()) — it holds neither. A 5xx on a write may have come after the write
 * was done (mayHaveBeenDone()): the panel keeps the client in its database first and hands it to WireGuard next, and
 * keeps it there when that fails (HINT_NOT_APPLIED; WgEasyProvider tells the two apart). A panel older than the shop
 * works with (tooOld()), and one that takes no write from this address (wrongOrigin()), leave the server out of use.
 */
final class WgEasyApiException extends PanelApiException
{
    /** HTTP 409: what the shop takes for a name taken (ProvisioningService). */
    private const CONFLICT = 409;

    private const CLIENTS = '/api/client';

    /** How the panel's refusal of a client whose end has passed begins. */
    private const ENDED = 'Client is expired';

    private const HINT_QUOTA = "\u{2068}wg-easy\u{2069} حجم را محدود نمی‌کند؛ برای همین چیزی روی پنل عوض نشد. روی این سرور فقط سرویس با حجم نامحدود ساخته و تمدید می‌شود و حجم اضافه، هدیه حجم، اکانت تست و انتقال سرویس حجم‌دار ندارد.";
    private const HINT_TWO = "در \u{2068}wg-easy\u{2069} دو کلاینت با همین نام هست و فروشگاه نمی‌داند کدام مال این سرویس است؛ در صفحه \u{2068}Clients\u{2069} پنل نام یکی را عوض کنید.";
    private const HINT_FULL = "شبکه \u{2068}wg-easy\u{2069} پر است: برای %d کلاینت جا دارد و کلاینت خاموش و تمام‌شده هم یک آدرس نگه می‌دارد. سرویس‌ها و کلاینت‌های بی‌استفاده را حذف کنید و «ظرفیت» این سرور را در فروشگاه طوری بگذارید که پیش از پر شدن شبکه فروش بسته شود. بزرگ‌تر کردن شبکه (\u{2068}Change CIDR\u{2069}) کانفیگ همه مشتری‌ها را از کار می‌اندازد.";
    private const HINT_NOT_APPLIED = "\u{2068}wg-easy\u{2069} تغییر را در دیتابیسش می‌نویسد و بعد به \u{2068}WireGuard\u{2069} می‌دهد؛ این بار بخش دوم انجام نشد. معمولا مقدار اشتباهی در \u{2068}Server Allowed IPs\u{2069} یکی از کلاینت‌های پنل (نه لزوما همین کلاینت) جلوی همه تغییرها را می‌گیرد؛ این فیلد را در صفحه کلاینت‌ها درست کنید یا آن کلاینت را خاموش کنید. لاگ کانتینر پنل می‌گوید مشکل از کجاست.";
    private const HINT_CREATE_FIELD = "\u{2068}wg-easy\u{2069} نام یا تاریخ پایان کلاینت تازه را نپذیرفت و چیزی ساخته نشد؛ جواب پنل می‌گوید کدام. نسخه پنل را هم ببینید.";
    private const HINT_RESERVED = "\u{2068}wg-easy\u{2069} نام‌های \u{2068}constructor\u{2069}، \u{2068}prototype\u{2069} و \u{2068}__proto__\u{2069} را برای کلاینت نمی‌پذیرد؛ نام دیگری برای سرویس انتخاب کنید.";
    private const HINT_LONG_DEFAULTS = "با تنظیمات پیش‌فرض این پنل \u{2068}wg-easy\u{2069}، فایل کانفیگ هر مشتری حدود %d بایت می‌شود و فروشگاه بیشتر از %d بایت را نمی‌تواند تحویل بدهد (در \u{2068}QR\u{2069} هم جا نمی‌شود). در \u{2068}Admin Panel\u{2069} › \u{2068}Config\u{2069} مقدارهای \u{2068}I1\u{2069} تا \u{2068}I5\u{2069} در \u{2068}AmneziaWG\u{2069} یا فهرست \u{2068}Allowed IPs\u{2069} را کوتاه‌تر کنید؛ تغییر \u{2068}I1\u{2069} تا \u{2068}I5\u{2069} فقط روی کلاینت‌های بعدی اعمال می‌شود. اگر این فیلدها را در پنل نمی‌بینید، \u{2068}AmneziaWG\u{2069} خاموش است ولی پنل نتوانسته این را به فروشگاه بگوید (معمولا چون به \u{2068}GitHub\u{2069} دسترسی ندارد): متغیر \u{2068}DISABLE_VERSION_CHECK=true\u{2069} را در تنظیمات کانتینر پنل بگذارید و دوباره بررسی کنید.";
    private const HINT_FIELD = "\u{2068}wg-easy\u{2069} یکی از تنظیمات این کلاینت را نپذیرفت. فروشگاه بقیه تنظیمات را همان‌طور که در پنل هست پس می‌فرستد؛ کلاینت را در پنل باز کنید، فیلدی را که پنل می‌گوید درست کنید و ذخیره کنید.";
    private const HINT_ENDED = 'زمان این کلاینت در پنل تمام شده است و پنل کلاینت تمام‌شده را روشن نمی‌کند؛ اول سرویس را تمدید کنید.';
    private const HINT_ORIGIN = "پنل \u{2068}wg-easy\u{2069} تغییر را فقط از آدرس خودش می‌پذیرد و این آدرس را آدرس خودش نمی‌داند. آدرس پنل را در فروشگاه همان آدرسی بگذارید که پنل در مرورگر با آن باز می‌شود (\u{2068}https\u{2069} یا \u{2068}http\u{2069} و پورت هم مهم است)؛ اگر پنل پشت پراکسی است، تنظیم \u{2068}TRUSTED_PROXIES\u{2069} و هدر \u{2068}X-Forwarded-Host\u{2069} پراکسی را هم ببینید.";
    private const HINT_NOT_KEPT = 'پنل برای این کلاینت پایان یا وضعیتی جز آنچه فرستاده شد نگه داشت؛ شاید همان لحظه در پنل هم عوض شده باشد. کلاینت را در پنل ببینید و دوباره امتحان کنید.';
    private const HINT_CUT_SHORT = 'پنل کلاینت تازه را با پایان یا وضعیتی جز آنچه فرستاده شد ساخت؛ برای همین همان لحظه حذف شد. نسخه پنل را بررسی کنید و دوباره امتحان کنید.';
    private const HINT_NO_KEY = "کلید خصوصی این کلاینت در \u{2068}wg-easy\u{2069} نیست (کسی کلید عمومی دستگاه را به پنل داده است)، پس پنل فایل کامل آن را ندارد. کلاینت را در پنل حذف کنید و برای مشتری سرویس تازه‌ای بسازید.";
    private const HINT_TOO_LONG = "فایل کانفیگ این کلاینت بلندتر از آن است که فروشگاه تحویل بدهد یا در \u{2068}QR\u{2069} جا شود. معمولا مقدارهای \u{2068}I1\u{2069} تا \u{2068}I5\u{2069} در \u{2068}AmneziaWG\u{2069} یا فهرست \u{2068}Allowed IPs\u{2069} آن را بلند می‌کنند؛ آن‌ها را در پنل کوتاه‌تر کنید.";
    private const HINT_TOO_OLD = "این پنل قدیمی‌تر از \u{2068}wg-easy\u{2069} %1\$s است و فروشگاه با %1\$s و بالاتر کار می‌کند. تگ \u{2068}latest\u{2069} در \u{2068}Docker\u{2069} هنوز نسخه 14 را می‌دهد؛ پنل را با تگ \u{2068}15\u{2069} (\u{2068}ghcr.io/wg-easy/wg-easy:15\u{2069}) بالا بیاورید. انتقال از نسخه 14 راهنمای جدایی در سایت \u{2068}wg-easy\u{2069} دارد.";

    public function __construct(string $method, string $path, int $httpStatus, string $panelMessage, string $hint = '', private readonly bool $outOfUse = false)
    {
        parent::__construct(self::callFailed('wg-easy', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint, write: $method !== 'GET');
    }

    /**
     * The panel's refusal of a call, with what to do about it where its status, its words and the call say. A write's 422
     * is a refusal only in the words for a client that ended: master says 422 too of an interface that is down, once it
     * has kept the client (its lifecycle's apply()).
     */
    public static function refused(string $method, string $path, int $httpStatus, string $panelMessage): self
    {
        $ended = $httpStatus === 422 && str_starts_with($panelMessage, self::ENDED);
        $failure = new self($method, $path, $httpStatus, $panelMessage, match (true) {
            $method === 'GET' => '',
            $ended => self::HINT_ENDED,
            $httpStatus === 400 => $path === self::CLIENTS ? self::HINT_CREATE_FIELD : self::HINT_FIELD,
            $httpStatus >= 500, $httpStatus === 422 => self::HINT_NOT_APPLIED,
            default => '',
        });

        return $method !== 'GET' && $httpStatus === 422 && !$ended ? $failure->afterWrite() : $failure;
    }

    /** A write the panel refuses for the address it came from: every other write would be. */
    public static function wrongOrigin(string $method, string $path, string $panelMessage): self
    {
        return new self($method, $path, 403, $panelMessage, self::HINT_ORIGIN, outOfUse: true);
    }

    /** A client with a traffic limit, refused before anything is sent: the panel has none to hold it to. */
    public static function noQuota(): self
    {
        return new self('POST', self::CLIENTS, 422, 'wg-easy holds a client to no traffic limit', self::HINT_QUOTA);
    }

    /** A new client on a panel whose network has an address for `$room` clients and no more, refused before it is sent. */
    public static function full(int $room): self
    {
        return new self('POST', self::CLIENTS, 422, "every one of the network's {$room} addresses is taken", sprintf(self::HINT_FULL, $room));
    }

    /** A new client by a name the panel takes for none, refused before it is sent. */
    public static function reservedName(): self
    {
        return new self('POST', self::CLIENTS, 422, 'wg-easy takes no client by this name', self::HINT_RESERVED);
    }

    /** A panel whose defaults make every client's file longer (`$bytes`) than the shop carries (`$most`): none could be sold. */
    public static function filesTooLong(int $bytes, int $most): self
    {
        return new self('GET', '/api/admin/userconfig', 200, "a client's file would be about {$bytes} bytes, more than {$most}", sprintf(self::HINT_LONG_DEFAULTS, $bytes, $most), outOfUse: true);
    }

    /** A new client by a name one on the panel has already. */
    public static function taken(string $name): self
    {
        return new self('POST', self::CLIENTS, self::CONFLICT, "a client called \"{$name}\" already exists");
    }

    /** Two clients by the one name asked for: neither is guessed to be the shop's. */
    public static function twoByName(): self
    {
        return new self('GET', self::CLIENTS, 200, 'two clients by the one name asked for', self::HINT_TWO);
    }

    /** A write after which the client has another end or switch than was sent; `$deleted`: a new one, deleted again. */
    public static function notKept(string $path, bool $deleted = false): self
    {
        return new self('POST', $path, 200, 'the client has another end or switch than was sent', $deleted ? self::HINT_CUT_SHORT : self::HINT_NOT_KEPT);
    }

    /** A write the panel kept, and said yes to, that WireGuard does not have. */
    public static function notApplied(string $path): self
    {
        return new self('POST', $path, 200, 'the client was written, and WireGuard was not told', self::HINT_NOT_APPLIED);
    }

    /** A file without its private key: a client whose key was made on its device. */
    public static function noKey(string $path): self
    {
        return new self('GET', $path, 200, 'the client\'s file has no private key in it', self::HINT_NO_KEY);
    }

    /** A file the shop cannot carry whole (ConfigFile::line()). */
    public static function fileNotCarried(string $path): self
    {
        return new self('GET', $path, 200, 'the client\'s file is too long to hand over', self::HINT_TOO_LONG);
    }

    /** A panel older than `$floor`: 14 and before speak another API, 15.0 and 15.1 do not say which client they made. */
    public static function tooOld(string $floor): self
    {
        return new self('GET', '/api/admin/interface', 200, "this wg-easy is older than {$floor}", sprintf(self::HINT_TOO_OLD, $floor), outOfUse: true);
    }

    /** The panel hides no client from an admin: a 403 is never about a name. */
    public function hidesAnothersClient(): bool
    {
        return false;
    }

    public function unavailable(): bool
    {
        return $this->outOfUse;
    }
}
