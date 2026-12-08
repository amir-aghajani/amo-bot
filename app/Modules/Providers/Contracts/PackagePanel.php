<?php

declare(strict_types=1);

namespace App\Modules\Providers\Contracts;

use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Exceptions\ProviderException;

/**
 * A panel that sells fixed packages (Capabilities::$packages: a reseller's plans) — its client is made on a package
 * (ProviderInterface::createClient() with that package's key), renewed by buying one again, and given days only as the
 * panel adds them; the shop never sets its traffic or its end. Each of these costs the owner's credit on the panel: a
 * lost answer is ProviderException::mayHaveBeenDone() and is never sent again.
 */
interface PackagePanel
{
    /**
     * Buy package `$packageKey` again for client `$name` — the panel adds it at once or queues it behind the one in use —
     * and answer the client as the panel has it after.
     *
     * @throws ProviderException
     */
    public function renewClient(string $name, string $packageKey): ClientInfo;

    /**
     * Add `$days` whole days to client `$name`'s term and answer the client after; UnsupportedOperationException on a
     * panel that cannot (Capabilities::$addDays false).
     *
     * @throws ProviderException
     */
    public function addDays(string $name, int $days): ClientInfo;
}
