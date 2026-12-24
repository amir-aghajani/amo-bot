<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Exceptions;

use App\Modules\Providers\Exceptions\ProviderException;

/**
 * A new link, a switch or a delete was sent to a service's panel, its answer never came (`$why`), and a look on the panel
 * could not tell whether it was done — or another change took the service before it was recorded: whoever asked is told
 * that it may have been, never that it failed.
 */
final class ChangeUnsureException extends ProviderException
{
    public function __construct(public readonly ProviderException $why)
    {
        parent::__construct("Nobody can say whether the panel did it: {$why->getMessage()}", 0, $why);
    }

    public function unavailable(): bool
    {
        return $this->why->unavailable();
    }

    protected function leavesWriteOpen(): bool
    {
        return true;
    }
}
