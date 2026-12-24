<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Zagros;

use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Support\PanelSecrets;
use App\Support\Text;

/**
 * Zagros answered and refused the call: `panelMessage` is its `detail` (a name taken, an inbound or a core it does not
 * have, a user of another admin, a limit set on the admin, a field it would not take); the message names the call, for
 * the log. `hint`, when there is one, says what to change on the panel, in its own terms (refused()). A 5xx in JSON is
 * no refusal: a write it answers may have been done (mayHaveBeenDone()) — Zagros answers a core that would not take a
 * user's account with a 502 after its own row was written, and takes that row back only when it can. A panel older
 * than the shop works with leaves the server out of use (tooOld()), and a user the panel kept with another end than was
 * sent is a failure of the shop's own making (notKept()).
 */
final class ZagrosApiException extends PanelApiException
{
    /** Zagros's 403 for a user another admin made, and for a section of the panel the admin's permissions keep from it. */
    private const NOT_ALLOWED = "You're not allowed";

    /** The routes of one user, by its username: the only ones whose 403 may be about whose user it is. */
    private const USER_ROUTES = '/api/user/';

    /** Zagros's own words for an Xray inbound its config does not have (its user models' validator). */
    private const NO_INBOUND = "Inbound %s doesn't exist";

    /** Its words for an inbound of another core it does not have (its provisioning's GrantError). */
    private const NO_CORE_INBOUND = "core '%s' has no inbound '%s'";

    /**
     * Zagros's refusals of an inbound, a protocol or a core it no longer has: the user models' validator (a 422 by its
     * field), the user router's own 400, and its provisioning of the other cores.
     */
    private const INBOUND_GONE = "/Inbound .+ doesn't exist|Protocol \\S+ is disabled on your server|core '[^']*' has no inbound|core '[^']*' is not available/";

    /** An inbound outside the list an admin may grant (its permissions' `inbounds`). */
    private const NOT_PERMITTED = 'Selected inbounds are not permitted for your account';

    /** The limits set on an admin, as its governance words them: its users' count, their traffic together, their longest term. */
    private const LIMITED = "/^admin '.*' (reached the user cap|has an allocation budget|allocation budget exceeded|allows user durations)/";

    /** An admin that makes users from its assigned templates only. */
    private const TEMPLATES_ONLY = '/may only create users from the assigned templates|^template \d+ (is not assigned to admin|no longer exists)/';

    /** A core that would not take, change or drop a user's account, or the panel's other cores not running at all. */
    private const CORE_FAILED = "/^core '[^']*' failed to |Zagros platform runtime is not initialized|bandwidth limiter could not apply/";

    /** A core that is off, or would not take, change or drop an account of a user being written; its name the first group. */
    private const CORE_REFUSED = "/^core '([^']*)' (?:is not available|failed to )/";

    /** The panel's other cores not running at all: a write that names grants on them is refused. */
    private const NO_CORES = 'Zagros platform runtime is not initialized';

    /**
     * Anything else that failed as a user's accounts were written — its speed limiter, as its words say, or the catalog or
     * the accounts themselves: the one answer it gives them all.
     */
    private const UNFINISHED = 'bandwidth limiter could not apply user state';

    /** The most of a panel's version that is quoted. */
    private const VERSION_MAX = 40;

    private const HINT_NOT_YOURS = "این کاربر را ادمین دیگری در \u{2068}Zagros\u{2069} ساخته است و ادمین غیر \u{2068}sudo\u{2069} فقط کاربرهای خودش را می‌بیند؛ با نام کاربری و رمز یک ادمین \u{2068}sudo\u{2069} پنل وصل شوید.";
    private const HINT_NOT_YOURS_OR_PERMISSION = "پنل \u{2068}Zagros\u{2069} این کار را روی این کاربر به این ادمین نداد: یا کاربر را ادمین دیگری ساخته (ادمین غیر \u{2068}sudo\u{2069} فقط کاربرهای خودش را می‌بیند)، یا در دسترسی‌های این ادمین بخش «کاربران» (\u{2068}users\u{2069}) روی «مشاهده + ویرایش» (\u{2068}edit\u{2069}) نیست. با یک ادمین \u{2068}sudo\u{2069} وصل شوید یا دسترسی او را در بخش «مدیران» (\u{2068}Admins\u{2069}) پنل درست کنید.";
    public const HINT_PERMISSION = "در بخش «مدیران» (\u{2068}Admins\u{2069}) پنل \u{2068}Zagros\u{2069}، در دسترسی‌های این ادمین بخش «کاربران» (\u{2068}users\u{2069}) را روی «مشاهده + ویرایش» (\u{2068}edit\u{2069}) بگذارید، یا با یک ادمین \u{2068}sudo\u{2069} وصل شوید.";
    private const HINT_INBOUND = "این اینباند دیگر روی پنل \u{2068}Zagros\u{2069} نیست یا هسته‌اش خاموش است؛ اینباندهای این سرور را دوباره بخوانید و در پلن، اینباندی را انتخاب کنید که روی پنل هست.";
    private const HINT_NOT_PERMITTED = "این ادمین در \u{2068}Zagros\u{2069} اجازه دادن این اینباند را ندارد (فهرست «اینباندهای مجاز» او در بخش «مدیران» (\u{2068}Admins\u{2069}) پنل)؛ اینباندهای این سرور را دوباره بخوانید، یا آن اینباند را به فهرست مجاز ادمین اضافه کنید.";
    private const HINT_LIMITED = "حدی که در \u{2068}Zagros\u{2069} برای این ادمین گذاشته شده (تعداد کاربر، مجموع حجم کاربرها یا بیشترین مدت هر کاربر) اجازه این کار را نمی‌دهد؛ حد را در بخش «مدیران» (\u{2068}Admins\u{2069}) پنل بیشتر کنید یا حجم و مدت پلن را در آن حد بگذارید. ادمینی که سقف مجموع حجم دارد کاربر با حجم نامحدود نمی‌سازد.";
    public const HINT_TEMPLATES_ONLY = "این ادمین در \u{2068}Zagros\u{2069} فقط از روی قالب‌هایی که به او داده شده کاربر می‌سازد و فروشگاه قالب نمی‌فرستد؛ این محدودیت را در بخش «مدیران» (\u{2068}Admins\u{2069}) پنل از او بردارید یا با ادمین دیگری وصل شوید.";
    private const HINT_CORE = "یکی از هسته‌های پنل \u{2068}Zagros\u{2069} حساب این کاربر را نپذیرفت یا هسته‌های پنل هنوز بالا نیامده‌اند؛ وضعیت آن‌ها را در بخش «هسته‌ها» (\u{2068}Cores\u{2069}) پنل ببینید.";
    private const HINT_NOT_KEPT = "پنل برای این کاربر پایانی جز آنچه فرستاده شد نگه داشت. اگر خود این ادمین در \u{2068}Zagros\u{2069} تاریخ انقضا دارد، پنل می‌تواند پایان کاربرهایش را تا همان تاریخ کوتاه کند؛ سرویس را در پنل بررسی کنید و در بخش «مدیران» (\u{2068}Admins\u{2069}) تاریخ انقضای این ادمین و گزینه «تاریخ انقضای کاربران به انقضای خود این ادمین محدود شود» را ببینید.";
    private const HINT_CUT_SHORT = "پنل کاربر تازه را با پایانی جز آنچه فرستاده شد ساخت؛ برای همین همان لحظه حذف شد. اگر خود این ادمین در \u{2068}Zagros\u{2069} تاریخ انقضا دارد، پنل پایان کاربرهایش را تا همان تاریخ کوتاه می‌کند؛ در بخش «مدیران» (\u{2068}Admins\u{2069}) پنل تاریخ انقضای این ادمین را بیشتر کنید یا گزینه «تاریخ انقضای کاربران به انقضای خود این ادمین محدود شود» را برایش خاموش کنید، و دوباره امتحان کنید.";

    /** What a 403 says, read before its words are masked, as every rule on them is. */
    private readonly bool $notYours;

    /** What failedCore() answers, read before the panel's words are masked too. */
    private readonly ?string $failedCore;

    public function __construct(string $method, string $path, int $httpStatus, string $panelMessage, string $hint = '', private readonly bool $outOfUse = false)
    {
        $this->notYours = $method === 'GET' && self::aboutAUser($path, $httpStatus, $panelMessage);
        $this->failedCore = $httpStatus < 500 ? null : match (true) {
            preg_match(self::CORE_REFUSED, $panelMessage, $core) === 1 => PanelSecrets::hide($core[1]),
            str_starts_with($panelMessage, self::NO_CORES), str_starts_with($panelMessage, self::UNFINISHED) => '*',
            default => null,
        };
        parent::__construct(self::callFailed('Zagros', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint, write: $method !== 'GET');
    }

    /**
     * Only the 403 to a read of a user by its name is another admin's user, its name taken all the same: nothing else
     * guards that route. A 403 to a new user is a limit set on the admin or a permission it lacks (a name taken is a
     * 409, whoever holds it), and one to a change may be either a permission or another's user — neither is a name to
     * pass by.
     */
    public function hidesAnothersClient(): bool
    {
        return $this->notYours;
    }

    /**
     * The core a change of a user stopped at — off, or failing —, `*` when the panel names none (its other cores not
     * running at all, its speed limiter); null for any other refusal. The user's own row is written by then, and Xray is
     * not told of it: Zagros provisions the other cores in between (its modify_user()).
     */
    public function failedCore(): ?string
    {
        return $this->failedCore;
    }

    /** A panel too old refuses every call there is. */
    public function unavailable(): bool
    {
        return $this->outOfUse;
    }

    /**
     * The panel's refusal of a call, with what to do about it when Zagros's words say: another admin's user, a
     * permission the admin lacks, a limit set on it, an inbound gone or not its to give, a core that failed.
     */
    public static function refused(string $method, string $path, int $httpStatus, string $panelMessage): self
    {
        return new self($method, $path, $httpStatus, $panelMessage, match (true) {
            self::aboutAUser($path, $httpStatus, $panelMessage) => $method === 'GET' ? self::HINT_NOT_YOURS : self::HINT_NOT_YOURS_OR_PERMISSION,
            $httpStatus === 403 && $panelMessage === self::NOT_ALLOWED => self::HINT_PERMISSION,
            $httpStatus === 403 && preg_match(self::LIMITED, $panelMessage) === 1 => self::HINT_LIMITED,
            $httpStatus === 403 && preg_match(self::TEMPLATES_ONLY, $panelMessage) === 1 => self::HINT_TEMPLATES_ONLY,
            $panelMessage === self::NOT_PERMITTED => self::HINT_NOT_PERMITTED,
            preg_match(self::INBOUND_GONE, $panelMessage) === 1 => self::HINT_INBOUND,
            preg_match(self::CORE_FAILED, $panelMessage) === 1 => self::HINT_CORE,
            default => '',
        });
    }

    /**
     * A user asked for on an inbound the panel does not have — `$core` null for one of its Xray config, else the core it
     * was of —, refused in Zagros's own words for it and said before anything is sent: a user is made on its Xray
     * inbounds' protocols, which only the panel's list of them gives, and the panel makes a user without a tag its core
     * no longer has, saying nothing.
     */
    public static function missingInbound(string $tag, ?string $core = null): self
    {
        return new self('POST', '/api/user', 422, $core === null ? sprintf(self::NO_INBOUND, $tag) : sprintf(self::NO_CORE_INBOUND, $core, $tag), self::HINT_INBOUND);
    }

    /**
     * A user the panel answered with another end than a write sent it — an admin whose own account ends may have its
     * users' ends cut to that day —: `$deleted`, a new one taken back for it.
     */
    public static function notKept(string $method, string $path, bool $deleted = false): self
    {
        return new self($method, $path, 200, 'the user has another end than was sent', $deleted ? self::HINT_CUT_SHORT : self::HINT_NOT_KEPT);
    }

    /**
     * A panel that is not known to be `$floor` or later — by what /api/system says its version is: an older one, one in
     * words the shop does not read, or none. The shop does not work with it. What it says goes to the owner in the hint too,
     * so it is masked as the panel's words are (PanelSecrets), and cut.
     */
    public static function tooOld(string $version, string $floor): self
    {
        $numbered = preg_match('/^v?\d+\.\d+\.\d+/', $version) === 1;
        $version = Text::fit(PanelSecrets::hide($version), self::VERSION_MAX);
        [$said, $is] = match (true) {
            $version === '' => ['Zagros did not say its version', 'این پنل نسخه‌اش را نگفت'],
            $numbered => ["Zagros {$version} is older than {$floor}", 'نسخه این پنل ' . Text::isolated($version) . ' است'],
            default => ["Zagros {$version} is not known to be {$floor} or later", 'نسخه این پنل (' . Text::isolated($version) . ') شناخته نشد'],
        };
        $hint = "{$is} و فروشگاه با \u{2068}Zagros\u{2069} {$floor} و بالاتر کار می‌کند (در نسخه‌های قدیمی‌تر «تغییر لینک» کانفیگ‌های قبلی را از کار نمی‌اندازد)؛ پنل را به‌روز کنید.";

        return new self('GET', '/api/system', 200, $said, $hint, outOfUse: true);
    }

    /** Whether a refusal is Zagros's "You're not allowed" to a call about one user, by its name. */
    private static function aboutAUser(string $path, int $httpStatus, string $panelMessage): bool
    {
        return $httpStatus === 403 && $panelMessage === self::NOT_ALLOWED && str_starts_with($path, self::USER_ROUTES);
    }
}
