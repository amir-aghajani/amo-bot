<?php

declare(strict_types=1);

namespace App\Core\Scheduling;

use App\Core\Support\FileLock;

/** The shop held for one long work (ShopWorks::take()), until it is let go or its process dies. */
final class ShopHold
{
    /** @param list<FileLock> $locks None on a disk that keeps no locks */
    public function __construct(private readonly array $locks) {}

    /** Let go; safe to call again. */
    public function release(): void
    {
        foreach (array_reverse($this->locks) as $lock) {
            $lock->release();
        }
    }
}
