<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\NxPanel;

use App\Modules\Providers\Exceptions\PanelApiException;

/**
 * NX-Panel answered and refused the call: `panelMessage` is its `error` (a name taken, a field it refused, a licence or
 * reseller cap, a role that may not), the message names the call, for the log. A name taken is a 409 whichever version
 * said it (refused()): 0.2 and later answer 409, 0.1 a 400 with its database's unique-constraint words. A token past its
 * requests per minute (rateLimited()) and a panel older than the shop works with (tooOld()) leave the server out of use
 * for a while — a claim's lookups aside (NxPanelProvider::findClientByLink()). An error of its own (a 5xx) on a write
 * may have come after the write was done (mayHaveBeenDone()).
 */
final class NxPanelApiException extends PanelApiException
{
    /** HTTP 409: what the shop takes for a name taken (ProvisioningService). */
    public const CONFLICT = 409;

    /** How 0.1's database words a name taken: SQLite's and PostgreSQL's unique-constraint failures. */
    private const UNIQUE = '/unique constraint|duplicate key/i';

    private const HINT_RATE = "\u{2068}NX-Panel\u{2069} هر توکن \u{2068}API\u{2069} را به تعدادی درخواست در دقیقه محدود می‌کند (پیش‌فرض 120)؛ فروشگاه کمی بعد دوباره امتحان می‌کند. برای فروشگاه پرکار، در «\u{2068}Access ← API tokens\u{2069}» پنل توکنی با «\u{2068}Requests per minute\u{2069}» بالاتر بسازید.";
    private const HINT_LICENCE = "سقف کاربرهای پنل پر است: نسخه رایگان \u{2068}NX-Panel\u{2069} فقط تعداد محدودی کاربر (50) را سرویس می‌دهد، و نقش نماینده‌ای که توکن به نام اوست هم ممکن است سقف کاربر داشته باشد؛ لایسنس پنل را فعال کنید یا کاربرهای قدیمی را از پنل حذف کنید.";
    private const HINT_ROLE = "پنل این کار را به این توکن نمی‌دهد: نقش توکن یا ادمینی که توکن به نام اوست اجازه آن را ندارد (مثلا نماینده‌ای فقط‌خواندنی، فقط با پلن، با سقف کاربر پر یا تاریخ گذشته)؛ در «\u{2068}Access ← API tokens\u{2069}» توکنی با نقش و دسترسی کافی بسازید.";

    /** Whether the call was a write: anything but a GET. */
    private readonly bool $write;

    public function __construct(string $method, string $path, int $httpStatus, string $panelMessage, string $hint = '', private readonly bool $outOfUse = false)
    {
        parent::__construct(self::callFailed('NX-Panel', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint);
        $this->write = $method !== 'GET';
    }

    /**
     * The panel's refusal of a call, with what to do about it where its status says: a licence or reseller cap (402), a
     * role or reseller rule (403). 0.1's unique-constraint 400 is the 409 later versions say for a name taken.
     */
    public static function refused(string $method, string $path, int $httpStatus, string $panelMessage): self
    {
        $status = $httpStatus === 400 && preg_match(self::UNIQUE, $panelMessage) === 1 ? self::CONFLICT : $httpStatus;

        return new self($method, $path, $status, $panelMessage, match ($status) {
            402 => self::HINT_LICENCE,
            403 => self::HINT_ROLE,
            default => '',
        });
    }

    /**
     * A 409 for an Idempotency-Key whose first request is still running (`inProgress`): no name taken — that request may
     * be making the client right now, so it counts as maybe done, never as a reason to try the next name.
     */
    public static function inProgress(string $method, string $path, string $panelMessage): self
    {
        return (new self($method, $path, self::CONFLICT, $panelMessage))->afterWrite();
    }

    /** The token's requests per minute used up (HTTP 429), with what to do about it. */
    public static function rateLimited(string $method, string $path, string $panelMessage): self
    {
        return new self($method, $path, 429, $panelMessage, self::HINT_RATE);
    }

    /** A panel older than `$floor` — what /panel/info says it is: the shop does not work with it. */
    public static function tooOld(string $version, string $floor): self
    {
        $hint = "نسخه این پنل {$version} است و فروشگاه با \u{2068}NX-Panel\u{2069} {$floor} و بالاتر کار می‌کند؛ پنل را به‌روز کنید.";

        return new self('GET', '/panel/info', 200, "NX-Panel {$version} is older than {$floor}", $hint, outOfUse: true);
    }

    /** A rate limit refuses every call until its minute is over, and a panel too old every call there is. */
    public function unavailable(): bool
    {
        return $this->outOfUse || $this->httpStatus === 429;
    }

    /**
     * NX-Panel answers a reseller's token 404 for another's user, never 403: a 403 is a role or scope the token lacks, no
     * name taken.
     */
    public function hidesAnothersClient(): bool
    {
        return false;
    }

    /** A 5xx on a write is NX-Panel's own error, which may have come after its database took the write. */
    public function mayHaveBeenDone(): bool
    {
        return !$this->sentNoWrite() && (parent::mayHaveBeenDone() || ($this->write && $this->httpStatus >= 500));
    }
}
