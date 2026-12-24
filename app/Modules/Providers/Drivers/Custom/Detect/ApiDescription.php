<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * A panel's API description (OpenAPI 3.0 / 3.1, Swagger 2.0; JSON or YAML) read into one OpenAPI 3.0 shape: local refs
 * inlined, schemas normalized, operations listed. The text is untrusted: everything is capped and refused in Persian.
 */
final readonly class ApiDescription
{
    /** The most bytes of text read. */
    public const MOST_BYTES = 2_097_152;

    /** The most nodes walked while normalizing (YAML aliases can multiply a small file). */
    public const MOST_NODES = 500_000;

    /** The deepest nesting of schemas and chains of refs followed. */
    public const MOST_DEPTH = 64;

    /** The most operations a description may have. */
    public const MOST_OPERATIONS = 2000;

    /**
     * @param list<string> $servers urls as written (relative ones too)
     * @param list<Operation> $operations
     * @param array<string, array<string, mixed>> $securitySchemes in the OpenAPI 3 shape
     * @param list<array<string, list<string>>> $security the global requirements
     * @param list<string> $notes what was left out, in the owner's words
     */
    public function __construct(
        public string $title,
        public string $version,
        public string $standard,
        public array $servers,
        public array $operations,
        public array $securitySchemes,
        public array $security,
        public array $notes,
    ) {}

    /**
     * The description in `$text` (JSON or YAML; see DescriptionText, DescriptionReader and SchemaNormalizer for every
     * rule). Anything it throws but a DescriptionRefused is a bug of the reader's, for the caller to log.
     *
     * @throws DescriptionRefused one Persian line, when it is no OpenAPI 3.0/3.1 or Swagger 2.0 description or breaks a cap
     */
    public static function read(string $text): self
    {
        return DescriptionReader::read(DescriptionText::decode($text));
    }
}
