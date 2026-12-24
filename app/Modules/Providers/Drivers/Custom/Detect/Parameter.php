<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/** One parameter of an operation: where it goes (`path`, `query`, `header`, `cookie`) and its normalized schema. */
final readonly class Parameter
{
    /** @param array<string, mixed> $schema */
    public function __construct(
        public string $name,
        public string $in,
        public bool $required,
        public array $schema,
        public string $description,
    ) {}
}
