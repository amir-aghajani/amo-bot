<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/** One operation of a description: a method on a path, its path-level parameters merged in, refs inlined. */
final readonly class Operation
{
    /**
     * @param list<string> $tags
     * @param list<Parameter> $parameters
     * @param array<int|string, Reply> $responses by status as written: '4XX', 'default' — and 200, an int key: PHP turns
     *                                            a numeric string key into an int, so cast a status before string functions
     * @param list<array<string, list<string>>>|null $security null: the description's global requirements
     */
    public function __construct(
        public string $method,
        public string $path,
        public ?string $operationId,
        public string $summary,
        public string $description,
        public array $tags,
        public array $parameters,
        public ?Body $body,
        public array $responses,
        public ?array $security,
        public bool $deprecated,
    ) {}

    /** @return list<Reply> Its 2xx answers ('200', '2XX'), in the description's order */
    public function successes(): array
    {
        return array_values(array_filter($this->responses, static fn(int|string $status): bool => preg_match('/^2(\d\d|XX)\z/i', (string) $status) === 1, ARRAY_FILTER_USE_KEY));
    }

    /** A path as two are compared: lowercase, without a trailing slash, each parameter or placeholder in it `{}`. */
    public static function shape(string $path): string
    {
        return strtolower(rtrim((string) preg_replace('/\{\{[^{}]*\}\}|\{[^{}]*\}/', '{}', $path), '/'));
    }
}
