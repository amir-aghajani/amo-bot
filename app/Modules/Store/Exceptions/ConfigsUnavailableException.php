<?php

declare(strict_types=1);

namespace App\Modules\Store\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A service's configs offered but none to be had now (ServiceConfigs::opened() gave none: its panel failed, or gave
 * none, before any were ever kept): a 503 in the bot's words (ConfigsUnavailable), for the customer to ask again later.
 */
final class ConfigsUnavailableException extends DomainRuleException
{
    public const MESSAGE = 'کانفیگ‌های این سرویس الان در دسترس نیست؛ کمی بعد دوباره امتحان کنید.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function status(): int
    {
        return 503;
    }
}
