<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\ThreeXui;

use App\Modules\Providers\Exceptions\PanelApiException;

/**
 * 3x-ui answered and refused the call: {"success": false, "msg": "…"}. `panelMessage` is its own wording (often why a
 * port or an email was refused); the message names the call, for the log. An envelope in 3x-ui's words is its verdict
 * whatever its status; one without them is said to be a `$write`'s (PanelApiException::$write): a gateway in front of the
 * panel may answer a 5xx with a `success` of its own.
 */
final class ThreeXuiApiException extends PanelApiException
{
    /**
     * What `$missing` is: the client, or the client's counters. A third word, `record`, is a row 3x-ui's database did not
     * find, not said which — the client or an inbound of its.
     */
    public const CLIENT = 'client';
    public const COUNTERS = 'client traffic';

    /**
     * How 3x-ui says that a row is not there: these words alone. A fault of its database reads much alike — "no such
     * table: …", "unable to open database file: no such file or directory" — and says nothing of the client; nor does one
     * not found in an inbound.
     */
    private const MISSING = '/\b(client traffic|client|record) not found\b(?! in\b)/i';

    /** What the panel says it does not have (CLIENT, COUNTERS or `record`), read before its words are masked; null for any other refusal. */
    public readonly ?string $missing;

    public function __construct(string $method, string $path, int $httpStatus, string $panelMessage, bool $write = false)
    {
        $this->missing = preg_match(self::MISSING, $panelMessage, $match) === 1 ? strtolower($match[1]) : null;
        parent::__construct(self::callFailed('3x-ui', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, write: $write);
    }
}
