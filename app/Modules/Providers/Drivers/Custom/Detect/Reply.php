<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/** One described answer of an operation: its words and, when it has content, the first media type (JSON first) and schema. */
final readonly class Reply
{
    /** @param array<string, mixed>|null $schema */
    public function __construct(
        public string $description,
        public ?string $mediaType,
        public ?array $schema,
    ) {}
}
