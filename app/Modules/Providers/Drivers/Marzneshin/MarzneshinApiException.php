<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Marzneshin;

use App\Modules\Providers\Exceptions\PanelApiException;

/**
 * Marzneshin answered and refused the call: `panelMessage` is its `detail` (a name taken, a user it will not show, a
 * field it would not take); the message names the call, for the log. `hint`, when there is one, says what to change on
 * the panel, in its own terms (refused()). A 5xx is no refusal: a write it answers may have been done
 * (mayHaveBeenDone()), the panel's crash at one user too (crashed()). Some are of the shop's own making: a user the
 * panel kept otherwise than it was sent (notKept()), a name that is a word of the panel's own routes (reservedName()),
 * configs its address does not serve (noConfigs()), a list it fails at (brokenList()), a user it keeps off its nodes
 * (clockApart()), and a panel older than the shop works with, which leaves the server out of use (tooOld(),
 * unknownVersion()).
 */
final class MarzneshinApiException extends PanelApiException
{
    /** The statuses a refusal is told by, each with its words below: not this admin's to do, so already, a crash. */
    private const FORBIDDEN = 403;
    private const CONFLICT = 409;
    private const CRASHED = 500;

    /**
     * Its 403 to a non-sudo admin (app/dependencies.py): for a user it does not have and for another admin's alike
     * (get_user()), and for a change of any user by an admin without `modify_users_access` (user_modification_access()).
     */
    private const NOT_ALLOWED = "You're not allowed";

    /** The whole body of the 500 the framework answers when the panel crashed: plain text. */
    public const CRASH = 'Internal Server Error';

    /** The routes of one user, by its username: the only ones whose 403 may be about whose user it is. */
    private const USER_ROUTES = '/api/users/';

    /** Its 409s to a switch that is as asked already (app/routes/user.py: enable_user(), disable_user()). */
    private const ALREADY_SO = ['User is already enabled', 'User is not enabled'];

    private const HINT_HIDDEN = "پنل \u{2068}Marzneshin\u{2069} این کاربر را به این ادمین نشان نمی‌دهد: یا در پنل حذف شده، یا مال ادمین دیگری است. پنل به ادمین غیر \u{2068}sudo\u{2069} برای هر دو یک جواب می‌دهد؛ با نام کاربری و رمز یک ادمین \u{2068}sudo\u{2069} وصل شوید.";
    private const HINT_HIDDEN_OR_PERMISSION = "پنل \u{2068}Marzneshin\u{2069} این کار را به این ادمین نداد: یا کاربر در پنل حذف شده یا مال ادمین دیگری است، یا اجازه تغییر کاربران (\u{2068}modify_users_access\u{2069}) برای این ادمین در پنل خاموش است. با یک ادمین \u{2068}sudo\u{2069} وصل شوید یا دسترسی این ادمین را در پنل درست کنید.";
    public const HINT_PERMISSION = "اجازه تغییر کاربران (\u{2068}modify_users_access\u{2069}) را در پنل \u{2068}Marzneshin\u{2069} برای این ادمین روشن کنید، یا با یک ادمین \u{2068}sudo\u{2069} وصل شوید.";
    private const HINT_SERVICES_TAKEN_BACK = "پنل کاربر تازه را بدون بعضی از سرویس‌های این پلن ساخت؛ برای همین همان لحظه حذف شد. آن سرویس دیگر روی پنل \u{2068}Marzneshin\u{2069} نیست، یا این ادمین اجازه دادن آن را ندارد؛ اینباندهای این سرور را دوباره بخوانید و در پلن، سرویسی را انتخاب کنید که روی پنل هست.";
    private const HINT_SERVICES_LEFT = "پنل کاربر تازه را بدون بعضی از سرویس‌های این پلن ساخت و حذف آن هم انجام نشد؛ کاربر را در پنل \u{2068}Marzneshin\u{2069} بررسی کنید. آن سرویس دیگر روی پنل نیست، یا این ادمین اجازه دادن آن را ندارد.";
    private const HINT_LIMITS_TAKEN_BACK = 'پنل کاربر تازه را با حجم یا زمانی جز آنچه فرستاده شد ساخت؛ برای همین همان لحظه حذف شد. شاید فروشگاه هنوز این نسخه پنل را پشتیبانی نمی‌کند؛ نسخه پنل را بررسی کنید و دوباره امتحان کنید.';
    private const HINT_LIMITS_LEFT = 'پنل برای این کاربر حجم یا زمانی جز آنچه فرستاده شد نگه داشت؛ کاربر را در پنل بررسی کنید.';
    private const HINT_NO_CONFIGS = "کانفیگ‌ها از مسیر \u{2068}/sub\u{2069} روی همان آدرس پنل خوانده می‌شوند و این آدرس آن‌ها را نداد. اگر جلوی پنل پراکسی گذاشته‌اید، مسیر \u{2068}/sub\u{2069} را هم روی آدرس پنل باز بگذارید، یا «تحویل سرویس» این سرور را روی «لینک اشتراک» بگذارید و «کانفیگ‌های داخل لینک» را خاموش کنید.";

    private const HINT_CRASHED = "خطای داخلی پنل. دو علت شناخته‌شده دارد: نام این کاربر (مثلا کاربری که از \u{2068}Marzban\u{2069} آمده) کاراکتری دارد که \u{2068}Marzneshin\u{2069} نمی‌پذیرد، مثل \u{2068}-\u{2069} یا نقطه؛ یا نسخه پنل قدیمی‌تر از 0.6.5 است و ضریب مصرف یکی از نودها عدد اعشاری است، که با به‌روزرسانی پنل درست می‌شود.";
    private const HINT_BROKEN_LIST = "پنل \u{2068}Marzneshin\u{2069} هنگام دادن فهرست کاربرهایش خطای داخلی می‌دهد. معمولا نام یکی از کاربرها (مثلا کاربری که از \u{2068}Marzban\u{2069} آمده) کاراکتری دارد که پنل نمی‌پذیرد، مثل \u{2068}-\u{2069} یا نقطه. این برای فروش خطرناک است: وقتی زمان یا حجم چنین کاربری تمام شود، پنل دیگر سرویس هیچ کاربری را در پایان زمان یا حجمش قطع نمی‌کند و زمان سرویس‌های تازه هم شروع نمی‌شود. نام آن کاربر را در دیتابیس پنل درست کنید و دوباره تست کنید؛ حذف کردنش از داشبورد پنل هم با همین خطا انجام نمی‌شود. اگر نسخه پنل قدیمی‌تر از 0.6.5 است و ضریب مصرف یک نود عدد اعشاری است، علت همان است؛ پنل را به‌روز کنید.";
    private const HINT_CLOCK = "پنل این کاربر را فعال می‌داند ولی آن را به نودها نمی‌فرستد، پس سرویس وصل نمی‌شود. ساعت دیتابیس پنل \u{2068}Marzneshin\u{2069} روی \u{2068}UTC\u{2069} نیست: آن را روی \u{2068}UTC\u{2069} بگذارید، پنل را دوباره راه‌اندازی کنید و بعد سرویس را یک بار خاموش و روشن کنید.";

    /** What a refusal says is worked out before its words are masked: a panel's password may be a word of theirs. */
    private readonly bool $hidden;

    private readonly bool $alreadySo;

    private readonly bool $crash;

    public function __construct(string $method, string $path, int $httpStatus, string $panelMessage, string $hint = '', private readonly bool $outOfUse = false)
    {
        $this->crash = $httpStatus === self::CRASHED && $panelMessage === self::CRASH;
        $this->hidden = $method === 'GET' && self::aboutAUser($path, $httpStatus, $panelMessage);
        $this->alreadySo = $httpStatus === self::CONFLICT && in_array($panelMessage, self::ALREADY_SO, true);
        parent::__construct(self::callFailed('Marzneshin', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint, write: $method !== 'GET');
    }

    /**
     * Only the 403 to a read of a user by its name: nothing but whose user it is guards that route. For a non-sudo admin
     * the panel says it of a user that is gone too, and the shop cannot tell the two apart — so it is never "gone",
     * which would mark a live service deleted, and the name is passed by as taken. A 403 to a change may be the admin's
     * missing permission as well.
     */
    public function hidesAnothersClient(): bool
    {
        return $this->hidden;
    }

    /** Whether a switch was refused because the user is switched so already: there is nothing left to do. */
    public function alreadySo(): bool
    {
        return $this->alreadySo;
    }

    /** Whether the panel crashed at what was asked (crashed()). */
    public function isCrash(): bool
    {
        return $this->crash;
    }

    /** A panel too old refuses every call there is. */
    public function unavailable(): bool
    {
        return $this->outOfUse;
    }

    /** The panel's refusal of a call, with what to do about it when its words say. */
    public static function refused(string $method, string $path, int $httpStatus, string $panelMessage): self
    {
        return new self($method, $path, $httpStatus, $panelMessage, match (true) {
            !self::aboutAUser($path, $httpStatus, $panelMessage) => '',
            $method === 'GET' => self::HINT_HIDDEN,
            default => self::HINT_HIDDEN_OR_PERMISSION,
        });
    }

    /**
     * The panel crashed at this call and answers others (MarzneshinClient::answers()): most often at one user its own
     * answer does not take. The server stays in use.
     */
    public static function crashed(string $method, string $path): self
    {
        return new self($method, $path, self::CRASHED, self::CRASH, self::HINT_CRASHED);
    }

    /**
     * A new user by the name of one of the panel's own routes, refused before it is sent. A 409, as a name taken is: the
     * panel would make the user, but never delete it by that name, so the shop's next name is tried.
     */
    public static function reservedName(string $name): self
    {
        return new self('POST', '/api/users', self::CONFLICT, "\"{$name}\" is a route of the panel's own");
    }

    /**
     * A user the panel answered otherwise than a write sent it: without some of its services (`$services`) — Marzneshin
     * leaves out, saying nothing, a service it does not have or the admin may not give —, or with another quota or
     * term. `$deleted`: a new one, taken back for it.
     */
    public static function notKept(string $method, string $path, bool $services = false, bool $deleted = false): self
    {
        return new self($method, $path, 200, $services ? 'the user is not on every service that was sent' : 'the user has another quota or term than was sent', match (true) {
            $services => $deleted ? self::HINT_SERVICES_TAKEN_BACK : self::HINT_SERVICES_LEFT,
            default => $deleted ? self::HINT_LIMITS_TAKEN_BACK : self::HINT_LIMITS_LEFT,
        });
    }

    /**
     * The panel's address did not answer a user's configs with a list of them. No word on the panel itself, whose API may
     * answer all along — a proxy may keep the subscription route for another address —, so the server stays in use; and
     * nothing of the answer is quoted, as it may be a customer's configs.
     */
    public static function noConfigs(int $httpStatus): self
    {
        return new self('GET', '/sub/…/v2ray', $httpStatus, '', self::HINT_NO_CONFIGS);
    }

    /**
     * A panel that fails at its own list of users: one of them has a name it does not take, which may have stopped it from
     * ending anyone's service. The one thing asked failed, so what is sold there already goes on being read.
     */
    public static function brokenList(): self
    {
        return new self('GET', '/api/users', self::CRASHED, '', self::HINT_BROKEN_LIST);
    }

    /** A user the panel counts as active and keeps off its nodes, its database's clock being no UTC. */
    public static function clockApart(string $path): self
    {
        return new self('GET', $path, 200, 'the user is active but not on its nodes', self::HINT_CLOCK);
    }

    /** A panel older than `$floor`, by what its users lack. The shop does not work with it. */
    public static function tooOld(string $floor): self
    {
        return new self('GET', '/api/users', 200, "Marzneshin is older than {$floor}", "این پنل قدیمی‌تر از \u{2068}Marzneshin\u{2069} {$floor} است و فروشگاه با {$floor} و بالاتر کار می‌کند (در نسخه‌های قدیمی‌تر، تمدید زمان قبلی کاربر را کامل پاک نمی‌کرد)؛ پنل را به‌روز کنید.", outOfUse: true);
    }

    /** A panel without users, which does not serve the description of its API either: nothing says how old it is. */
    public static function unknownVersion(string $floor): self
    {
        return new self('GET', '/openapi.json', 200, "Marzneshin is not known to be {$floor} or later", "نسخه پنل شناخته نشد: پنل نسخه‌اش را نمی‌گوید، هنوز کاربری ندارد و مسیر \u{2068}/openapi.json\u{2069} آن هم باز نیست. اگر نسخه پنل {$floor} یا بالاتر است، یک کاربر در پنل بسازید و دوباره تست کنید.", outOfUse: true);
    }

    /** Whether a refusal is the panel's "You're not allowed" to a call about one user, by its name. */
    private static function aboutAUser(string $path, int $httpStatus, string $panelMessage): bool
    {
        return $httpStatus === self::FORBIDDEN && $panelMessage === self::NOT_ALLOWED && str_starts_with($path, self::USER_ROUTES);
    }
}
