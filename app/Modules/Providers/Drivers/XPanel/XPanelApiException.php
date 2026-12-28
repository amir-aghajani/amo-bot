<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\XPanel;

use App\Modules\Providers\Exceptions\PanelApiException;

/**
 * X-Panel answered and refused the call — `panelMessage` is its `message` (a field it would not take, an error of its
 * own) —, or the shop refused it in the panel's stead: a name no call may carry (badName()), a user the panel holds
 * twice, a user kept with other limits than were sent, a panel too old. The message names the call, for the log, with
 * the token left out of its path. A 5xx to a write is no refusal: Laravel's own error may come after the row was written.
 */
final class XPanelApiException extends PanelApiException
{
    /** The status given to a name taken, which the panel says with a 200. */
    private const CONFLICT = 409;

    /** The status given to what the shop refuses before anything is sent. */
    private const NOT_SENT = 422;

    private const HINT_NAME = "\u{2068}X-Panel\u{2069} نام سرویس را اکانت لینوکس می‌کند: نام باید با حرف کوچک انگلیسی شروع شود، فقط حروف کوچک، رقم، \u{2068}_\u{2069} و \u{2068}-\u{2069} داشته باشد، از 32 کاراکتر بیشتر نشود و نام اکانت‌های خود سرور (مثل \u{2068}root\u{2069}) نباشد.";
    private const HINT_PREFIX = "فروشگاه روی \u{2068}X-Panel\u{2069} فقط اکانتی می‌سازد که نامش با \u{2068}" . XPanelNames::PREFIX . "\u{2069} شروع شود و \u{2068}root\u{2069} در آن نباشد. پنل اگر اکانتی با همان نام از قبل روی سرور باشد رمزش را عوض و در پایان حذفش می‌کند؛ با این پیشوند، نام هیچ سرویسی با اکانت‌های خود سرور یکی نمی‌شود.";
    private const HINT_END = "تاریخ پایان این کاربر در پنل \u{2068}X-Panel\u{2069} تاریخ درستی نیست؛ کاربر را در پنل باز کنید و تاریخ پایانش را درست بنویسید، یا سرویس را تمدید کنید.";
    private const HINT_NUMBER = "یکی از عددهای این کاربر در پنل \u{2068}X-Panel\u{2069} درست نیست (حجم، مصرف، مدت یا تعداد کاربر)؛ کاربر را در پنل باز کنید و آن عدد را درست کنید.";
    private const HINT_CAPITALS = "کاربری با همین نام و با حروف بزرگ روی پنل \u{2068}X-Panel\u{2069} هست که فروشگاه نساخته است؛ این نام برای سرویس فروشگاه آزاد نیست.";
    private const HINT_TWO = "دو کاربر با همین نام روی پنل \u{2068}X-Panel\u{2069} هست و هر تغییری هر دو را عوض می‌کند؛ یکی را در پنل حذف کنید.";
    private const HINT_NOT_KEPT = "پنل \u{2068}X-Panel\u{2069} این کاربر را با رمز، حجم، زمان یا تعداد کاربری جز آنچه فرستاده شد نگه داشت؛ سرویس را در پنل بررسی کنید.";
    private const HINT_NOT_DELETED = "پنل \u{2068}X-Panel\u{2069} حذف را پذیرفت ولی کاربر هنوز آنجاست؛ دوباره امتحان کنید یا کاربر را در خود پنل حذف کنید.";
    private const HINT_ENDED = 'زمان این سرویس تمام شده است و پنل ویرایش کاربری را که تاریخش گذشته نمی‌پذیرد؛ اول سرویس را تمدید کنید.';
    private const HINT_TOO_OLD = "این پنل قدیمی‌تر از \u{2068}X-Panel\u{2069} \u{2068}" . XPanelClient::FLOOR . "\u{2069} است و فروشگاه با \u{2068}" . XPanelClient::FLOOR . "\u{2069} و بالاتر کار می‌کند؛ پنل را به‌روز کنید.";

    public function __construct(string $method, string $path, int $httpStatus, string $panelMessage, string $hint = '', bool $write = true, private readonly bool $heldName = false, private readonly bool $outOfUse = false)
    {
        parent::__construct(self::callFailed('X-Panel', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint, write: $write);
    }

    /**
     * A name no call may carry (badName()), or another's in capitals (anothers()), is not to be had: a sale takes the next.
     * The panel itself hides no one's user — a token sees them all —, so nothing it says is this.
     */
    public function hidesAnothersClient(): bool
    {
        return $this->heldName;
    }

    /** A panel too old refuses every call there is. */
    public function unavailable(): bool
    {
        return $this->outOfUse;
    }

    /** The panel's refusal of a call, in its own words. */
    public static function refused(string $method, string $path, int $httpStatus, string $panelMessage, bool $write): self
    {
        return new self($method, $path, $httpStatus, $panelMessage, write: $write);
    }

    /** A user the panel has already by that name, which it answers with a success. */
    public static function taken(string $panelMessage): self
    {
        return new self('POST', '/api/adduser', self::CONFLICT, $panelMessage);
    }

    /**
     * A name that would reach a shell on the panel's server, make no account, or touch the server's own (XPanelNames):
     * nothing was sent.
     */
    public static function badName(string $method, string $path): self
    {
        return new self($method, $path, self::NOT_SENT, 'not sent: the name is not one a Linux account of the shop\'s can have', self::HINT_NAME, heldName: true);
    }

    /** A user asked for without the shop's prefix, which may be an account the owner's server has: nothing was sent. */
    public static function notUnderThePrefix(): self
    {
        return new self('POST', '/api/adduser', self::NOT_SENT, 'not sent: the shop makes accounts under its own prefix alone', self::HINT_PREFIX, heldName: true);
    }

    /** A user whose end is no date: the panel's own form keeps whatever was typed there. Its fault alone, not the panel's. */
    public static function unreadableEnd(): self
    {
        return new self('GET', '/api/{token}/user/{name}', 200, 'the user has an end that is no date', self::HINT_END, write: false);
    }

    /** A user with a number in `$field` that is none, or past counting (XPanelNumber): its fault alone too. */
    public static function unreadableNumber(string $field): self
    {
        return new self('GET', '/api/{token}/user/{name}', 200, "the user has a {$field} that cannot be read", self::HINT_NUMBER, write: false);
    }

    /**
     * A user whose name is the one asked for in other letters' case ("Amir_1" for "amir_1"), as the panel's database
     * compares them: one the owner made, and another Linux account, though the panel refuses a second beside it.
     */
    public static function anothers(): self
    {
        return new self('GET', '/api/{token}/user/{name}', 200, 'the panel has this name in capitals', self::HINT_CAPITALS, write: false, heldName: true);
    }

    /** Two rows by one name, which two adds at the same moment can leave: each call would change both. */
    public static function twoByName(): self
    {
        return new self('GET', '/api/{token}/user/{name}', 200, 'the panel has two users by this name', self::HINT_TWO, write: false);
    }

    /** A user the panel answers with other limits, or another password, than a write left it with. */
    public static function notKept(string $path): self
    {
        return new self('POST', $path, 200, 'the user is not as it was sent', self::HINT_NOT_KEPT);
    }

    /** A delete the panel took without a word, the user there still. */
    public static function notDeleted(): self
    {
        return new self('POST', '/api/delete', 200, 'the user is still there', self::HINT_NOT_DELETED);
    }

    /** A new password for a user whose end has come: the panel's edit takes no end but one to come. */
    public static function ended(): self
    {
        return new self('POST', '/api/edituser', self::NOT_SENT, 'not sent: the user\'s end has come, and the panel edits none with a past end', self::HINT_ENDED);
    }

    /** A panel without a route every release since the floor has. */
    public static function tooOld(string $path): self
    {
        return new self('GET', $path, 404, 'the panel is older than ' . XPanelClient::FLOOR, self::HINT_TOO_OLD, write: false, outOfUse: true);
    }
}
