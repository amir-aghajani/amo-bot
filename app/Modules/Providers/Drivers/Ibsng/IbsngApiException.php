<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Ibsng;

use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Support\PanelSecrets;
use App\Support\Text;

/**
 * IBSng understood the call and refused it: `panelMessage` is its fault's words. IBSng answers every refusal with HTTP
 * 200 and one fault code, so its rules are read by the key its own errors begin with (`KEY|words`, core/errors.py):
 * `httpStatus` is the shop's reading of it — 409 for a username another user has, 403 for another admin's user, 404 for a
 * method it does not have, 422 for the rest.
 *
 * A fault without a key is Python's own error, or the database's. It may have come after the change was kept — IBSng
 * tells its running sessions of a change once that is written — and so it is a 500: to a write, no word on whether it
 * was done.
 */
final class IbsngApiException extends PanelApiException
{
    /** The statuses a refusal is read as. */
    private const CONFLICT = 409;
    private const FORBIDDEN = 403;
    private const NOT_FOUND = 404;
    private const REFUSED = 422;
    private const BROKEN = 500;

    private const NAME_TAKEN = 'NORMAL_USERNAME_EXISTS';
    private const NOT_YOURS = 'ACCESS_TO_USER_DENIED';
    private const NO_GROUP = 'GROUP_NAME_INVALID';
    private const ONLINE = 'DELETE_USER_IS_ONLINE';
    private const NOT_ONLINE = 'NOT_ONLINE';
    private const NO_DEPOSIT = 'NEGATIVE_DEPOSIT_NOT_ALLOWED';
    private const INTERNAL = 'INTERNAL_ERROR';

    /** The one fault without a key that says nothing was done: IBSng looks a method up before anything else. */
    private const NO_METHOD = '/^Handler --[^-]*-- (?:has not method --.*--|not found)$/sD';

    /** The most of a panel's version that is quoted. */
    private const VERSION_MAX = 40;

    private const HINT_GROUP = "این گروه دیگر در \u{2068}IBSng\u{2069} نیست یا نامش عوض شده است؛ گروه‌های این سرور را دوباره بخوانید و در پلن گروهی را انتخاب کنید که روی پنل هست.";
    private const HINT_UNUSABLE = "این گروه را در \u{2068}IBSng\u{2069} درست کنید و گروه‌های این سرور را دوباره بخوانید، یا در پلن گروه دیگری را انتخاب کنید. گروه قابل فروش یک شارژ اینترنت (\u{2068}Normal Charge\u{2069}) دارد که همه قانون‌هایش قیمت صفر و \u{2068}Max BW\u{2069} دست‌کم \u{2068}12800 KBytes/Sec\u{2069} دارند، و خودش قفل، تاریخ انقضا و سقف دوره‌ای ندارد.";
    private const HINT_ONLINE = "\u{2068}IBSng\u{2069} کاربری را که وصل است حذف نمی‌کند. این کاربر قفل شد و قطع اتصالش خواسته شد؛ چند دقیقه دیگر دوباره حذف کنید. اگر باز هم وصل ماند، در صفحه \u{2068}Online Users\u{2069} پنل قطعش کنید.";
    private const HINT_DEPOSIT = "موجودی (\u{2068}Deposit\u{2069}) این ادمین در \u{2068}IBSng\u{2069} تمام شده است؛ آن را در پنل بیشتر کنید یا با ادمینی وصل شوید که دسترسی \u{2068}GOD\u{2069} دارد.";
    private const HINT_NOT_KEPT = "\u{2068}IBSng\u{2069} برای این کاربر حجم، پایان، تعداد کاربر یا رمزی جز آنچه فرستاده شد نگه داشت؛ شاید همان لحظه کس دیگری آن را در پنل عوض کرده باشد. سرویس را در پنل بررسی کنید.";
    private const HINT_UNREADABLE = "\u{2068}IBSng\u{2069} برای این کاربر عدد یا تاریخی داد که فروشگاه نمی‌تواند بخواند؛ حجم، تعداد کاربر و تاریخ انقضایش را در پنل دوباره وارد و ذخیره کنید.";
    private const HINT_NOT_MADE = "\u{2068}IBSng\u{2069} کاربر تازه را با حجم، پایان یا تعداد کاربری جز آنچه فرستاده شد نگه داشت؛ برای همین همان لحظه حذف شد. ساعت سرور پنل و گروه پلن را بررسی کنید و دوباره امتحان کنید.";
    private const HINT_BROKE_DOWN = "\u{2068}IBSng\u{2069} در ساختن جواب این درخواست به خطا خورد. اگر فقط برای یک کاربر است، احتمالا پایان او بعد از ژانویه ۲۰۳۸ است؛ تاریخ انقضایش را در پنل کوتاه‌تر کنید.";
    private const HINT_TOO_FAR = "\u{2068}IBSng\u{2069} پایانی بعد از ژانویه ۲۰۳۸ را درست نگه نمی‌دارد؛ برای این سرور پلنی با مدت کوتاه‌تر یا بدون پایان بفروشید.";

    /** The key of the fault, read before its words are masked. */
    private readonly string $key;

    private function __construct(Method $method, int $httpStatus, string $said, string $hint = '', private readonly bool $outOfUse = false)
    {
        $this->key = self::keyOf($said);
        parent::__construct(self::callFailed('IBSng', 'POST', $method->value, $httpStatus, $said), $httpStatus, $said, $hint, write: $method->writes());
    }

    /** The key IBSng's own errors begin with; '' for a fault without one. */
    public static function keyOf(string $said): string
    {
        return preg_match('/^([A-Z][A-Z0-9_]*)\|/', $said, $key) === 1 ? $key[1] : '';
    }

    /** Whether IBSng said it has no such method: nothing was done, whatever the call. */
    private static function saysNoMethod(string $said): bool
    {
        return preg_match(self::NO_METHOD, $said) === 1;
    }

    /** The panel's refusal of a call, by its fault's words. */
    public static function refused(Method $method, string $said): self
    {
        $key = self::keyOf($said);

        return new self($method, match (true) {
            $key === self::NAME_TAKEN => self::CONFLICT,
            $key === self::NOT_YOURS => self::FORBIDDEN,
            self::saysNoMethod($said) => self::NOT_FOUND,
            $key === '', $key === self::INTERNAL => self::BROKEN,
            default => self::REFUSED,
        }, $said, match ($key) {
            self::NO_GROUP => self::HINT_GROUP,
            self::NO_DEPOSIT => self::HINT_DEPOSIT,
            default => '',
        });
    }

    /**
     * HTTP 500 without a word: IBSng's own answer to an error past its handlers (core/server/xmlrpcserver.py, do_POST()) —
     * for one, an end after January 2038, which Python's XML-RPC has no number for.
     */
    public static function brokeDown(Method $method): self
    {
        return new self($method, self::BROKEN, '', self::HINT_BROKE_DOWN);
    }

    /** A username another user has, seen before anything was sent. */
    public static function nameTaken(string $name): self
    {
        return new self(Method::AddUsers, self::CONFLICT, self::NAME_TAKEN . "|Internet username(s) {$name} already exist");
    }

    /** A group no service can run on (`$why`), seen before anything was sent. */
    public static function unusableGroup(string $group, string $why): self
    {
        return new self(Method::AddUsers, self::REFUSED, "group {$group} cannot be sold on: {$why}", self::HINT_UNUSABLE);
    }

    /** An end past what IBSng's clock holds, seen before anything was sent. */
    public static function endsTooFar(): self
    {
        return new self(Method::UpdateUser, self::REFUSED, 'the end is past what IBSng keeps', self::HINT_TOO_FAR);
    }

    /** A user the panel has otherwise than a write sent it (`$what`). */
    public static function notKept(Method $method, string $what): self
    {
        return new self($method, 200, "the user has another {$what} than was sent", self::HINT_NOT_KEPT);
    }

    /**
     * A user the panel tells with a number or a date no IBSng keeps (`$what`, the attribute): nothing is known of its
     * limits then, and it is that user's alone, not the server's.
     */
    public static function unreadable(string $what): self
    {
        return new self(Method::UserInfo, 200, "the user's {$what} is nothing IBSng could keep", self::HINT_UNREADABLE);
    }

    /** One of these two of a new user, which was taken back for it: there is nothing on the panel to look at. */
    public function ofNewUser(): self
    {
        return in_array($this->hint, [self::HINT_NOT_KEPT, self::HINT_UNREADABLE], true) ? new self(Method::UpdateUser, $this->httpStatus, $this->panelMessage, self::HINT_NOT_MADE) : $this;
    }

    /** A user the panel would not delete, still connected after it was locked and its sessions were cut. */
    public static function stillOnline(self $refusal): self
    {
        return new self(Method::DeleteUser, self::REFUSED, $refusal->panelMessage, self::HINT_ONLINE);
    }

    /** One of the commercial IBSng's, by the version it says it is: another API, which the shop does not speak. */
    public static function commercial(string $version): self
    {
        $version = Text::fit(PanelSecrets::hide($version), self::VERSION_MAX);
        $is = $version === '' ? 'است' : '(' . Text::isolated($version) . ') است';

        return new self(Method::Version, 200, trim("the commercial IBSng {$version}"), "این پنل نسخه تجاری \u{2068}IBSng\u{2069} {$is}. فروشگاه فعلا فقط با نسخه رایگان \u{2068}A1.24\u{2069} کار می‌کند.", outOfUse: true);
    }

    /** Whether the panel has no such method: refused() alone gives this status. */
    public function noMethod(): bool
    {
        return $this->httpStatus === self::NOT_FOUND;
    }

    /** Whether the panel refused a delete because the user is connected. */
    public function online(): bool
    {
        return $this->key === self::ONLINE;
    }

    /** Whether the panel refused to cut a session because there is none: it ended by itself. */
    public function notOnline(): bool
    {
        return $this->key === self::NOT_ONLINE;
    }

    public function hidesAnothersClient(): bool
    {
        return $this->key === self::NOT_YOURS;
    }

    public function unavailable(): bool
    {
        return $this->outOfUse;
    }
}
