<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * The «تمدید خودکار» switch turned on while the service is not offered it (AutoRenewal::offeredFor()): it does not run,
 * never ends, has lost its plan, its server's renewals are closed or its plan's currency stops it (`$why`: what the
 * customer is told of those), or the wallet is off or does not take its renewal price — or set at all for a service
 * handed to another customer since it was read. A 422 on `auto_renew`; nothing changed.
 */
final class AutoRenewUnavailableException extends DomainRuleException
{
    public function __construct(public readonly ?string $why = null)
    {
        parent::__construct($why ?? 'تمدید خودکار برای این سرویس در دسترس نیست.');
    }

    protected function field(): string
    {
        return 'auto_renew';
    }
}
