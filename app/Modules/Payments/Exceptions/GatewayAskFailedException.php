<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * Support asked a payment's gateway something from a panel and it could not be asked, or its answer never came
 * (GatewayUnavailableException, whose reason is the log's): a 503 in the admin's words, for them to try again.
 */
final class GatewayAskFailedException extends DomainRuleException
{
    public function status(): int
    {
        return 503;
    }
}
