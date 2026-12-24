<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/** An operation's request body: the first media type of JSON, form, multipart, any other; its normalized schema. */
final readonly class Body
{
    /** @param array<string, mixed> $schema */
    public function __construct(
        public string $mediaType,
        public array $schema,
        public bool $required,
    ) {}
}
