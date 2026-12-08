<?php

declare(strict_types=1);

namespace App\Modules\Providers\DTO;

/**
 * A package a panel sells as it is (Capabilities::$packages: a reseller's plan, its terms fixed by the panel) — what a
 * plan paired with it must equal, and what the owner picks it by.
 */
final readonly class PackageTerms
{
    public function __construct(
        /** What the panel calls it. */
        public string $title,
        /** Its traffic, 0 = unlimited. */
        public int $totalBytes,
        /** Its term in whole days, 0 = never ends. */
        public int $days,
        /** Its devices, 0 = none kept. */
        public int $ipLimit = 0,
        /** Its price as the panel writes it, in the panel's own currency: shown to the owner, never compared. */
        public ?string $price = null,
    ) {}
}
