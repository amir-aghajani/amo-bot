<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Eylandoo;

use App\Modules\Providers\Exceptions\PanelApiException;

/**
 * Eylandoo answered and refused the call: `panelMessage` is its `message`. Its reference gives neither the HTTP status of a
 * refusal nor the words of most, so a failure is classed by its status alone, and by the few sentences the reference
 * shows, matched whole (EylandooClient). A 5xx on a write may have come after the write was done (mayHaveBeenDone()).
 *
 * A name taken is a 409 only where the shop saw it itself (taken()): the panel's own words for one are not documented,
 * and a refused create is left to the shop, which looks for the name. What the connector itself refuses or finds amiss
 * (taken() to notKept()) comes marked beforeWrite() or afterWrite() already.
 */
final class EylandooApiException extends PanelApiException
{
    /** HTTP 409: what the shop takes for a name taken (ProvisioningService). */
    private const CONFLICT = 409;

    private const HINT_REFUSED = 'اگر کلید مال یک نماینده است، سقف کاربر، حجم، تاریخ پایان، پروتکل‌های مجاز و اعتبار آن نماینده را در پنل بررسی کنید.';
    private const HINT_CUT_SHORT = 'پنل کاربر تازه را با مشخصاتی جز آنچه فرستاده شد ساخت؛ برای همین همان لحظه حذف شد. پروتکل‌های مجاز و سقف‌های نماینده را در پنل بررسی کنید و دوباره امتحان کنید.';
    private const HINT_NOT_KEPT = 'حجم، زمان، تعداد کاربر، وضعیت، پروتکل‌ها یا نودهای این کاربر در پنل آن چیزی نیست که باید باشد؛ کاربر را در پنل بررسی کنید.';
    private const HINT_STRAY = "این نام گرفته شده بود و پنل به جایش کاربر دیگری ساخت که حذف نشد: \u{2068}%s\u{2069}. آن را در پنل حذف کنید.";
    private const HINT_NOT_RESET = 'پنل مصرف این کاربر را صفر نکرد؛ مصرفش را در پنل ببینید و دوباره امتحان کنید.';
    private const HINT_OLD = "این نسخه \u{2068}Eylandoo\u{2069} قدیمی است و چیزهایی را که فروشگاه لازم دارد نمی‌گوید؛ پنل را به‌روز کنید.";

    private bool $outOfUse = false;

    public function __construct(string $method, string $path, int $httpStatus, string $panelMessage, string $hint = '')
    {
        parent::__construct(self::callFailed('Eylandoo', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint, write: $method !== 'GET');
    }

    /** The panel's refusal of a call; to a write, with what may stand in a reseller's way. */
    public static function refused(string $method, string $path, int $httpStatus, string $panelMessage): self
    {
        return new self($method, $path, $httpStatus, $panelMessage, $method !== 'GET' && $httpStatus < 500 ? self::HINT_REFUSED : '');
    }

    /** A name the panel cannot give the shop: another user's, or a route's of its own. Nothing is left on the panel. */
    public static function taken(string $path, string $why): self
    {
        return (new self('POST', $path, self::CONFLICT, $why))->beforeWrite();
    }

    /** A traffic reset answered as done, after which the user has used no less than before. */
    public static function notReset(string $path): self
    {
        return (new self('POST', $path, 200, 'the user\'s traffic did not go down', self::HINT_NOT_RESET))->afterWrite();
    }

    /**
     * The user the panel made under another name (`$stray`) than the one taken is there still: it could not be deleted.
     * The hint names it, since what a sale adds to the failure is about the name it asked for.
     */
    public static function stray(string $path, string $stray): self
    {
        return (new self('POST', $path, 200, "the name was taken; the panel made \"{$stray}\" instead, which is there still", sprintf(self::HINT_STRAY, $stray)))->afterWrite();
    }

    /** A new user made otherwise than was sent (`$what`): deleted again, or — `$deleted` false — there still. */
    public static function cutShort(string $path, string $what, bool $deleted): self
    {
        $failure = new self('POST', $path, 200, "the new user has another {$what} than was sent", $deleted ? self::HINT_CUT_SHORT : self::HINT_NOT_KEPT);

        return $deleted ? $failure->beforeWrite() : $failure->afterWrite();
    }

    /** A write answered as done, whose user has another `$what` than was sent — or than before, where it was not sent. */
    public static function notKept(string $method, string $path, string $what): self
    {
        return (new self($method, $path, 200, "the user has another {$what} than it should", self::HINT_NOT_KEPT))->afterWrite();
    }

    /** A panel before the release the connector was written for: nothing works on its server until it is updated. */
    public static function tooOld(string $path, string $why): self
    {
        $failure = new self('GET', $path, 200, $why, self::HINT_OLD);
        $failure->outOfUse = true;

        return $failure;
    }

    public function unavailable(): bool
    {
        return $this->outOfUse;
    }

    /** Another reseller's user is "not found or permission denied" here, read as not found: a 403 is another refusal. */
    public function hidesAnothersClient(): bool
    {
        return false;
    }
}
