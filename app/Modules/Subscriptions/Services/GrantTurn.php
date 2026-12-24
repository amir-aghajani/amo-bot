<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

/**
 * What one turn on a grant's part (Grants::process()) leaves for a later turn: the services on panels out of reach, and
 * those another change holds. The others are given theirs meanwhile.
 */
final class GrantTurn
{
    /** @var list<int> Servers whose panels are out of reach: none of their services is asked for again in this turn */
    public array $servers = [];

    /** @var list<int> Services left on their own */
    public array $services = [];

    /** Why the part waits, for the owner: null while nothing but services another change holds is left. */
    public ?string $reason = null;

    public function leftNothing(): bool
    {
        return $this->servers === [] && $this->services === [];
    }
}
