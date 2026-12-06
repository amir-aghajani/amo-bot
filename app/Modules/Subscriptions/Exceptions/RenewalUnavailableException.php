<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A renewal paid for a service support switched off since (ProvisioningService::renew()): renewing it would switch it
 * back on. The order fails with the reason, as an extra paid for one does (ExtraUnavailableException), for support to
 * refund or retry once it is on again.
 */
final class RenewalUnavailableException extends DomainRuleException
{
    protected function field(): string
    {
        return 'status';
    }
}
