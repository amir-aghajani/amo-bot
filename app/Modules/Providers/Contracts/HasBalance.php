<?php

declare(strict_types=1);

namespace App\Modules\Providers\Contracts;

use App\Modules\Providers\Exceptions\ProviderException;

/**
 * A panel that may say how the shop's own account on it stands — a client implements it beside ProviderInterface —: the
 * sync reads it and keeps it on the server (Services\PanelBalances), and a blocked account sells nothing.
 */
interface HasBalance
{
    /**
     * What is left to spend (the panel's own number, as it writes it; null when it says none) and whether the account is
     * blocked from selling; null for a server whose panel says nothing of it.
     *
     * @return array{available: string|null, blocked: bool}|null
     * @throws ProviderException
     */
    public function balance(): ?array;
}
