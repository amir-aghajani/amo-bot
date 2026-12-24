<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Modules\Providers\Drivers\Custom\Recipe\Request;
use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Exceptions\ProviderException;

/**
 * A «پنل سفارشی» panel answered and refused the call — a status not 2xx, or a 2xx its request's `ok` test fails —:
 * `panelMessage` is its own words (the recipe's `errors.message`, else the start of a body that is no JSON), the message
 * names the call for the log, and the hint which request of the recipe to look at. A name taken (the recipe's
 * `errors.taken`) is the 409 the shop takes for one (taken()); a 403 is never another admin's user. An error of its own
 * (a 5xx) on a write may have come after the write was done (mayHaveBeenDone()) — but never a refusal the recipe reads
 * as the shop's credit on the panel too low (noCreditFor(): nothing bought). Also an answer about one call the shop cannot
 * take — two users by one name —, which marks no server down.
 */
final class CustomApiException extends PanelApiException
{
    /** HTTP 409: what the shop takes for a name taken (ProvisioningService). */
    public const CONFLICT = 409;

    /** What a create or a renewal refused for the shop's credit on the panel says to the owner. */
    public const NO_CREDIT = 'اعتبار حساب فروشگاه در پنل برای این کار کافی نیست.';

    /** The recipe's requests that change a user: what a write is, whatever method the panel takes it by. */
    public const WRITES = ['create', 'create_on_hold', 'update', 'update_on_hold', 'delete', 'enable', 'disable', 'reset', 'rotate', 'renew', 'add_days'];

    public function __construct(
        string $method,
        string $path,
        int $httpStatus,
        string $panelMessage,
        string $hint = '',
        /** Whether the call was a write (WRITES). */
        bool $write = false,
        /** Whether the recipe reads it as the shop's credit on the panel too low (`errors.no_credit`). */
        private readonly bool $credit = false,
    ) {
        parent::__construct(self::callFailed('Custom panel', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint, $write);
    }

    /** `$request` refused for the shop's credit on the panel (the recipe's `errors.no_credit`): nothing was bought. */
    public static function noCreditFor(Request $request, int $httpStatus, string $panelMessage): self
    {
        return new self($request->method, $request->path, $httpStatus, $panelMessage, self::NO_CREDIT, write: true, credit: true);
    }

    /** The create request's refusal the recipe reads as the name taken: the shop tries its next name. */
    public static function taken(Request $request, string $panelMessage): self
    {
        return new self($request->method, $request->path, self::CONFLICT, $panelMessage !== '' ? $panelMessage : 'the name is taken', write: true);
    }

    /** `$request` refused, with the recipe's request to look at (its label, in the owner's words). */
    public static function refused(Request $request, int $httpStatus, string $panelMessage): self
    {
        return new self(
            $request->method,
            $request->path,
            $httpStatus,
            $panelMessage,
            sprintf('دستور «%s» را در پنل وب، تنظیمات اتصال سرور بررسی کنید؛ «آزمایش کامل» درخواست و جواب پنل را نشان می‌دهد.', $request->label()),
            self::writes($request),
        );
    }

    /** Whether `$request` changes a user (WRITES). */
    public static function writes(Request $request): bool
    {
        return in_array($request->key, self::WRITES, true);
    }

    /**
     * Whether `$e` — whatever failure of this panel's it is — came before the call it was for was sent (beforeWrite()):
     * a request a value would break, or a sign-in that failed — before the call was sent, or before it was sent again
     * once the panel refused it for its session (a refusal: nothing done).
     */
    public static function unsent(ProviderException $e): bool
    {
        return $e->sentNoWrite();
    }

    /** A 403 is a refusal of the panel's, never another admin's user hidden. */
    public function hidesAnothersClient(): bool
    {
        return false;
    }

    /** A 5xx on a write is the panel's own error, which may have come after it took the write — not one read as no credit. */
    protected function leavesWriteOpen(): bool
    {
        return !$this->credit && parent::leavesWriteOpen();
    }
}
