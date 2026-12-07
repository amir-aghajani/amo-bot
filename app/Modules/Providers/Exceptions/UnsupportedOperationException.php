<?php

declare(strict_types=1);

namespace App\Modules\Providers\Exceptions;

/**
 * The driver's panel has no such operation (host statistics, credential rotation, claims by link on «پنل سفارشی»): see
 * PanelDriver::capabilities() before asking. It says nothing of the panel's health (saysNothing()): ServerHealth records
 * the server neither down nor answering again for it.
 */
final class UnsupportedOperationException extends ProviderException
{
    public function saysNothing(): bool
    {
        return true;
    }
}
