<?php

declare(strict_types=1);

namespace App\Modules\Providers\Contracts;

use App\Modules\Providers\Exceptions\ProviderException;

/**
 * A panel whose requests can be given one time all together — a client implements it beside ProviderInterface —, where
 * one question may take many requests (pages of a list, one read a client): ServerService's connection test ends in it.
 */
interface EndsInTime
{
    /** End every request within `$seconds` from now, or by the connection's own timeout alone (null). */
    public function within(?int $seconds): void;

    /** Whether `$e` is a request the time given (within()) cut short, or never sent for it: the panel's own timeout is no matter then. */
    public function ranOutOfTime(ProviderException $e): bool;
}
