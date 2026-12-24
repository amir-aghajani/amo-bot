<?php

declare(strict_types=1);

namespace App\Modules\Providers\Exceptions;

use App\Modules\Providers\Support\PanelSecrets;

/**
 * The panel understood the call and refused it: `panelMessage` is the reason it gave (a port in use, an unknown client,
 * an invalid setting) and `httpStatus` the status it used; `hint`, when the driver has one, is its remedy in Persian (a
 * setting on that panel), appended to the generic explanation the owner reads. Each connector has its own subclass, so
 * it can tell its own refusals apart — by the words it is made with: `panelMessage` is masked, for people, and a password
 * of a common word («admin») hides that word in it.
 */
class PanelApiException extends ProviderException
{
    public readonly string $panelMessage;

    public function __construct(
        string $message,
        public readonly int $httpStatus,
        string $panelMessage,
        public readonly string $hint = '',
        /**
         * Whether the call was a write whose 5xx is no verdict: an error of the panel's own (or JSON of something in front
         * of it), which may have come after its database took the write. Left false for a read, and for a refusal in the
         * own words of a panel known to roll a failed write back (Rebecca).
         */
        private readonly bool $write = false,
    ) {
        $this->panelMessage = PanelSecrets::hide($panelMessage);
        parent::__construct($message, $httpStatus);
    }

    /** A 5xx on a write: asked about before it is done again. */
    protected function leavesWriteOpen(): bool
    {
        return $this->write && $this->httpStatus >= 500;
    }

    /**
     * Whether the panel refused to show a client because another admin holds it — on a panel where the shop's admin sees
     * only its own users —, so its name is taken all the same (ProvisioningService::taken()). Any 403 by default; a
     * connector whose panel also says 403 for a permission its admin lacks tells its own words apart.
     */
    public function hidesAnothersClient(): bool
    {
        return $this->httpStatus === 403;
    }

    /** The log's message for a refused call: "<panel> <method> <path> failed: <reason>". */
    protected static function callFailed(string $panel, string $method, string $path, int $httpStatus, string $panelMessage): string
    {
        $reason = $panelMessage !== '' ? $panelMessage : "HTTP {$httpStatus}";

        return "{$panel} {$method} {$path} failed: {$reason}";
    }
}
