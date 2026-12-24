<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * One property of a described object (a body's, an answer's): where it is (`path`, dots down from the object read), its
 * own name and normalized schema, whether the object requires it, and how deep it is (0: the object's own).
 */
final readonly class Field
{
    /** @param array<string, mixed> $schema */
    public function __construct(
        public string $path,
        public string $name,
        public array $schema,
        public bool $required,
        public int $depth,
    ) {}

    /** A parameter as a field: its schema, its own description where the schema has none. */
    public static function ofParameter(Parameter $parameter): self
    {
        $schema = $parameter->schema;
        if (!isset($schema['description']) && $parameter->description !== '') {
            $schema['description'] = $parameter->description;
        }

        return new self($parameter->name, $parameter->name, $schema, $parameter->required, 0);
    }

    /** @return list<string> */
    public function words(): array
    {
        return Lexicon::words($this->name);
    }

    /** @return list<string> The types its schema allows (each branch's of a oneOf) */
    public function types(): array
    {
        return SchemaFields::types($this->schema);
    }

    public function is(string $type): bool
    {
        return in_array($type, $this->types(), true);
    }

    /** Whether it is a number: an integer or any number. */
    public function numeric(): bool
    {
        return $this->is('integer') || $this->is('number');
    }

    /** Its words: its title and description, and its branches' — what a description says of it. */
    public function about(): string
    {
        return SchemaFields::about($this->schema);
    }

    public function format(): string
    {
        $format = $this->schema['format'] ?? '';

        return is_string($format) ? strtolower($format) : '';
    }

    public function nullable(): bool
    {
        return ($this->schema['nullable'] ?? false) === true || ($this->schema['x-nullable'] ?? false) === true || $this->is('null');
    }

    /** @return list<mixed> The values its enum lists, a oneOf's branches' together */
    public function enum(): array
    {
        return SchemaFields::enum($this->schema);
    }

    /** A whole number its schema gives under `$key` (`minLength`, `maximum` …); null for none. */
    public function whole(string $key): ?int
    {
        $value = $this->schema[$key] ?? null;

        // A float is whole only where it is exact: below 2^53, never cast past PHP's integers.
        return is_int($value) || (is_float($value) && floor($value) === $value && abs($value) < 9007199254740992.0) ? (int) $value : null;
    }
}
