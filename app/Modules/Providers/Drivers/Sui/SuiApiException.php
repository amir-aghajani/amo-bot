<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Sui;

use App\Modules\Providers\Exceptions\PanelApiException;

/**
 * S-UI answered and refused the call: {"success": false, "msg": "<context>: <error>"} — always with HTTP 200, so
 * `httpStatus` is the 200 it came with, but for a name already in use (refused()), said with the 409 of the Marzban
 * family's conflict so the shop takes the next name without asking. `panelMessage` is S-UI's own words; the message
 * names the call, for the log. A save S-UI refuses before its commit (`save: …`) is rolled back: nothing was done; one
 * refused under the object's name (`clients: …`) failed its read of the clients to answer with, after the commit, so
 * SuiProvider marks it a failure after the write (afterWrite()). Both are read before the words are masked. `$panel` is
 * the panel's name: S-UI's, or that of a panel built on it (SuiVariant).
 */
final class SuiApiException extends PanelApiException
{
    /** How S-UI says a client's name is another's: `save: client name "amir_1" is already in use`. */
    private const NAME_IN_USE = 'is already in use';

    /** The conflict's status, which the shop reads as a name taken (ProvisioningService::named()). */
    private const CONFLICT = 409;

    private const HINT_TOO_OLD = 'نسخه S-UI باید 1.6.8 یا بالاتر باشد (نسخه‌های قدیمی‌تر ذخیره کاربر روی چند اینباند و صفر کردن مصرف یک کاربر را درست انجام نمی‌دهند)؛ پنل را به‌روز کنید.';
    private const HINT_INBOUND = 'این اینباند در پنل %s نیست یا کاربر نمی‌گیرد؛ اینباندهای این سرور را دوباره بخوانید و در پلن، اینباندی را انتخاب کنید که روی پنل هست.';
    private const HINT_NOT_KEPT = '%s جواب موفق داد اما تغییر در پایگاه داده‌اش ذخیره نشد (مثلا دیسک سرور پر است)؛ لاگ پنل را بررسی کنید.';

    /** How S-UI starts a refusal of a save it rolled back. */
    private const ROLLED_BACK = 'save:';

    /** How S-UI words a row its database did not find (gorm's): the client's, or another the save needs. */
    private const RECORD_NOT_FOUND = 'record not found';

    /** Whether a save refused so was rolled back: nothing was done. */
    public readonly bool $rolledBack;

    /** Whether a save rolled back missed a row: the client to change, when the panel does not show it (SuiProvider). */
    public readonly bool $rowMissing;

    public function __construct(string $method, string $action, int $httpStatus, string $panelMessage, string $hint = '', string $panel = 'S-UI')
    {
        $this->rolledBack = str_starts_with($panelMessage, self::ROLLED_BACK);
        $this->rowMissing = $this->rolledBack && str_contains($panelMessage, self::RECORD_NOT_FOUND);
        parent::__construct(self::callFailed($panel, $method, $action, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint);
    }

    /** S-UI's refusal of a call, in its words: a name already in use is the conflict it is. */
    public static function refused(string $method, string $action, string $panelMessage, string $panel = 'S-UI'): self
    {
        return new self($method, $action, str_contains($panelMessage, self::NAME_IN_USE) ? self::CONFLICT : 200, $panelMessage, panel: $panel);
    }

    /** A panel older than the shop's floor (`$version` as it reports it; '' when it does not say). */
    public static function tooOld(string $version): self
    {
        return new self('GET', 'status', 200, $version !== '' ? "S-UI {$version} is older than 1.6.8" : 'S-UI did not say its version', self::HINT_TOO_OLD);
    }

    /**
     * A client asked for on an inbound the panel does not have, or one that takes no users — refused before anything is
     * sent: S-UI would save the client all the same, on no inbound, with an empty subscription.
     */
    public static function missingInbound(string $key, string $panel = 'S-UI'): self
    {
        return new self('POST', 'save (new)', 200, "inbound {$key} does not exist or takes no users", sprintf(self::HINT_INBOUND, $panel), $panel);
    }

    /**
     * A save S-UI answered as done whose client, read back, is not as it was sent: S-UI only logs a failed commit of its
     * database and answers success all the same — the write did not happen.
     */
    public static function notKept(string $action, string $panel = 'S-UI'): self
    {
        return new self('POST', "save ({$action})", 200, 'answered as done, but its database does not have it', sprintf(self::HINT_NOT_KEPT, $panel), $panel);
    }
}
