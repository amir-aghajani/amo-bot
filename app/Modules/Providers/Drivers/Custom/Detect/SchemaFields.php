<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * Reading ApiDescription's normalized schemas: an object's properties (a oneOf's or anyOf's object branches together),
 * its fields down through nested objects — never into a list's items, which are many —, the lists of objects in an
 * answer, and what a schema says of itself in words. Looking for a field by its words picks the shallowest, then the
 * closest name.
 */
final class SchemaFields
{
    /** The most levels of nested objects a field is looked for in. */
    private const DEPTH = 3;

    /**
     * The properties of an object schema, by name — a oneOf's or anyOf's object branches merged, the first one's kept.
     *
     * @param array<string, mixed> $schema
     * @return array<string, array<string, mixed>>
     */
    private static function properties(array $schema): array
    {
        $properties = [];
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $property) {
            if (is_string($name) && is_array($property)) {
                $properties[$name] = $property;
            }
        }
        foreach (self::branches($schema) as $branch) {
            $properties += self::properties($branch);
        }

        return $properties;
    }

    /**
     * The names an object schema requires (all its branches').
     *
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    public static function required(array $schema): array
    {
        $required = array_values(array_filter(is_array($schema['required'] ?? null) ? $schema['required'] : [], is_string(...)));
        foreach (self::branches($schema) as $branch) {
            $required = [...$required, ...self::required($branch)];
        }

        return array_values(array_unique($required));
    }

    /**
     * Every field of the object `$schema`, its nested objects' too down to `$depth` levels, shallowest first; never a
     * list's items. A name holding a dot is left out: no answer path could name it.
     *
     * @param array<string, mixed> $schema
     * @return list<Field>
     */
    public static function fields(array $schema, int $depth = self::DEPTH, string $prefix = '', int $level = 0): array
    {
        $required = self::required($schema);
        $fields = [];
        $deeper = [];
        foreach (self::addressed($schema, $prefix) as $path => [$name, $property]) {
            $fields[] = new Field($path, $name, $property, in_array($name, $required, true), $level);
            if ($level + 1 < $depth && self::isObject($property)) {
                $deeper = [...$deeper, ...self::fields($property, $depth, $path, $level + 1)];
            }
        }

        return [...$fields, ...$deeper];
    }

    /**
     * The types `$schema` allows: its `type`, its branches' — `object` for one with properties, `array` for one with
     * items, `string` for an enum of texts.
     *
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    public static function types(array $schema): array
    {
        $type = $schema['type'] ?? null;
        $types = match (true) {
            is_string($type) => [$type],
            is_array($type) => array_values(array_filter($type, is_string(...))),
            isset($schema['properties']) => ['object'],
            isset($schema['items']) => ['array'],
            is_array($schema['enum'] ?? null) && array_filter($schema['enum'], is_string(...)) !== [] => ['string'],
            default => [],
        };
        foreach (self::branches($schema) as $branch) {
            $types = [...$types, ...self::types($branch)];
        }

        return array_values(array_unique($types));
    }

    /**
     * The key a request body wraps its fields in — its one property, an object of fields (`{"subscriber": {…}}`) —; null
     * for a body of its own fields.
     *
     * @param array<string, mixed> $schema
     */
    public static function wrapper(array $schema): ?string
    {
        $properties = self::properties($schema);
        if (count($properties) !== 1) {
            return null;
        }
        $key = array_key_first($properties);

        return self::isObject($properties[$key]) ? $key : null;
    }

    /**
     * A request body's fields, those in its wrapper (wrapper()) where it has one.
     *
     * @param array<string, mixed> $schema
     * @return list<Field>
     */
    public static function body(array $schema): array
    {
        $wrapper = self::wrapper($schema);

        return self::fields($wrapper === null ? $schema : self::properties($schema)[$wrapper], 1);
    }

    /** @param array<string, mixed> $schema */
    public static function isObject(array $schema): bool
    {
        return in_array('object', self::types($schema), true) && self::properties($schema) !== [];
    }

    /**
     * The values `$schema`'s enum lists, its branches' too.
     *
     * @param array<string, mixed> $schema
     * @return list<mixed>
     */
    public static function enum(array $schema): array
    {
        $enum = is_array($schema['enum'] ?? null) ? array_values($schema['enum']) : [];
        foreach (self::branches($schema) as $branch) {
            $enum = [...$enum, ...self::enum($branch)];
        }

        // Each once, by value and type: compared loosely, `true` is any word.
        $once = [];
        foreach ($enum as $value) {
            $once[serialize($value)] ??= $value;
        }

        return array_values($once);
    }

    /**
     * What `$schema` says of itself in words: its title and description, and its branches'.
     *
     * @param array<string, mixed> $schema
     */
    public static function about(array $schema): string
    {
        $words = [];
        foreach (['title', 'description'] as $key) {
            if (is_string($schema[$key] ?? null)) {
                $words[] = $schema[$key];
            }
        }
        foreach (self::branches($schema) as $branch) {
            $words[] = self::about($branch);
        }

        return trim(implode(' ', array_filter($words, static fn(string $word): bool => $word !== '')));
    }

    /**
     * The lists of objects in an answer `$schema`, as [path, the items' schema] — the answer itself ('') when it is one —,
     * shallowest first, through nested objects down to DEPTH levels.
     *
     * @param array<string, mixed> $schema
     * @return list<array{string, array<string, mixed>}>
     */
    public static function lists(array $schema, string $prefix = '', int $level = 0): array
    {
        $items = self::items($schema);
        if ($items !== null) {
            return [[$prefix, $items]];
        }
        if ($level >= self::DEPTH) {
            return [];
        }
        $lists = [];
        $deeper = [];
        foreach (self::addressed($schema, $prefix) as $path => [, $property]) {
            $items = self::items($property);
            if ($items !== null) {
                $lists[] = [$path, $items];
            } elseif (self::isObject($property)) {
                $deeper = [...$deeper, ...self::lists($property, $path, $level + 1)];
            }
        }

        return [...$lists, ...$deeper];
    }

    /**
     * The schema at `$path` in an object `$schema` ('' itself); null when the path leads nowhere.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    public static function at(array $schema, string $path): ?array
    {
        if ($path === '') {
            return $schema;
        }
        foreach (explode('.', $path) as $key) {
            $schema = self::properties($schema)[$key] ?? null;
            if ($schema === null) {
                return null;
            }
        }

        return $schema;
    }

    /**
     * An object's properties an answer's path can name, as path below `$prefix` => [name, schema]: none with a dot in its
     * name, or no name.
     *
     * @param array<string, mixed> $schema
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    private static function addressed(array $schema, string $prefix): iterable
    {
        foreach (self::properties($schema) as $name => $property) {
            if ($name !== '' && !str_contains($name, '.')) {
                yield $prefix === '' ? $name : "{$prefix}.{$name}" => [$name, $property];
            }
        }
    }

    /**
     * The objects a list `$schema` holds, as one schema; null when it is no list of objects.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    private static function items(array $schema): ?array
    {
        if (!in_array('array', self::types($schema), true)) {
            return null;
        }
        foreach ([$schema, ...self::branches($schema)] as $one) {
            if (is_array($one['items'] ?? null)) {
                return self::isObject($one['items']) ? $one['items'] : null;
            }
        }

        return null;
    }

    /**
     * A oneOf's or anyOf's branches, each a schema (an allOf is merged by then: SchemaNormalizer).
     *
     * @param array<string, mixed> $schema
     * @return list<array<string, mixed>>
     */
    private static function branches(array $schema): array
    {
        $branches = [];
        foreach (['oneOf', 'anyOf'] as $key) {
            foreach (is_array($schema[$key] ?? null) ? $schema[$key] : [] as $branch) {
                if (is_array($branch)) {
                    $branches[] = $branch;
                }
            }
        }

        return $branches;
    }
}
