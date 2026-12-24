<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * How an operation names the one user it is about: a path parameter, a required query parameter or body property
 * (`in`), its name, and whether it is the user's name or the panel's id for it (`kind`).
 */
final readonly class Address
{
    public const NAME = 'name';
    public const ID = 'id';

    public function __construct(
        public string $in,
        public string $name,
        public string $kind,
    ) {}
}
