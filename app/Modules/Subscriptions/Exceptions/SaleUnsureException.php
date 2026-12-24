<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A sale on a panel that sells packages was sent by a process that died before it recorded the answer: it may have been
 * bought, so this try stops for support to look there. `$diagnosis` is the owner's: the message, and which client to look for.
 */
final class SaleUnsureException extends DomainRuleException
{
    public readonly string $diagnosis;

    public function __construct(string $message, string $client)
    {
        parent::__construct($message);
        $this->diagnosis = "{$message} {$client}";
    }
}
