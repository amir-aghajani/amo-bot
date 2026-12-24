<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * Schemas of a description brought to one shape the recipe builder can read without knowing the standard:
 * - local refs inlined, each keeping `x-ref` (the ref as written); a remote or broken one becomes `{x-unresolved: ref}`,
 *   the inner occurrence of a cycle `{x-cycle: ref}` — only the reader writes these three keys;
 * - `allOf` merged into one schema (properties and `required` unioned, the first `type` wins, the first `x-ref` kept);
 * - `oneOf`/`anyOf` lists of normalized schemas, but one non-null branch beside `{type: null}` collapses to that branch
 *   with `nullable: true`, the outer title, description and default kept;
 * - `type` a string or absent (3.1's `[X, "null"]` is X + nullable, several types the first), Swagger's `file` a binary
 *   string, `x-nullable` nullable, `const` a one-value enum, 3.1's `examples` list its first as `example`;
 * - `required` a list of names; every other keyword kept as it is (walked, so it counts toward the caps).
 *
 * A ref's schema is worked out once and shared (PHP copies arrays only when they change) unless it holds a cycle back to a
 * schema outside it, and reused only where none of the schemas it inlines is being inlined around it — so a schema reads
 * the same whatever operation reached it first; every use still counts its full size toward the node cap.
 */
final class SchemaNormalizer
{
    /** Keywords holding a map of schemas. */
    private const SCHEMA_MAPS = ['properties', 'patternProperties', 'dependentSchemas'];

    /** Keywords holding one schema (or a boolean one). */
    private const SCHEMA_ONE = [
        'not', 'items', 'additionalProperties', 'propertyNames', 'contains', 'if', 'then', 'else', 'unevaluatedProperties',
        'unevaluatedItems', 'additionalItems', 'contentSchema',
    ];

    /** Keywords holding a list of schemas. */
    private const SCHEMA_LISTS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /**
     * Keywords left out: the reader's own markers when a document writes them, a ref that is no text, and definitions only
     * refs reach.
     */
    private const DROPPED = ['x-ref', 'x-cycle', 'x-unresolved', '$ref', '$defs', 'definitions', '$schema', '$id'];

    /** Keywords the null collapse keeps from the outer schema over the branch's. */
    private const OUTER_KEPT = ['title', 'description', 'default', 'example', 'readOnly', 'writeOnly', 'deprecated'];

    /** @var array<string, int> refs being inlined now, by their level on the stack */
    private array $stack = [];

    /** The lowest stack level a cycle marker made since it was last reset. */
    private int $lowestCycle = PHP_INT_MAX;

    /** The deepest nesting reached since it was last reset. */
    private int $deepest = 0;

    /** @var array<string, true> the refs inlined since it was last reset */
    private array $reach = [];

    /**
     * @var array<string, array{array<string, mixed>, int, int, array<string, true>}> a ref's schema worked out once: its
     *                                                                                nodes, its height, the refs it inlines
     */
    private array $done = [];

    public function __construct(private readonly DescriptionDocument $document) {}

    /**
     * A schema normalized, at nesting `$depth`; anything that is no schema object (3.1's `true`, a broken value) is `{}`.
     *
     * @return array<string, mixed>
     */
    public function schema(mixed $node, int $depth = 0): array
    {
        $this->document->walk();
        $this->document->deepen($depth);
        $this->deepest = max($this->deepest, $depth);
        if (!is_array($node)) {
            return [];
        }
        if (isset($node['$ref']) && is_string($node['$ref'])) {
            return $this->referred($node, $depth);
        }

        $schema = [];
        foreach ($node as $key => $value) {
            $key = (string) $key;
            if (in_array($key, self::DROPPED, true)) {
                continue;
            }
            $schema[$key] = match (true) {
                in_array($key, self::SCHEMA_MAPS, true) => $this->schemaMap($value, $depth),
                in_array($key, self::SCHEMA_LISTS, true) => $this->schemaList($value, $depth),
                $key === 'items' && is_array($value) && array_is_list($value) && $value !== [] => $this->schema($value[0], $depth + 1),
                in_array($key, self::SCHEMA_ONE, true) => is_bool($value) ? $value : $this->schema($value, $depth + 1),
                default => $this->document->plain($value),
            };
        }

        return $this->shaped($schema);
    }

    /**
     * A schema that is a ref: the schema it points at (worked out once when it can be) with `x-ref`, its sibling keywords
     * over it; a marker for a remote, broken or cyclic one.
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function referred(array $node, int $depth): array
    {
        $ref = (string) $node['$ref'];
        unset($node['$ref']);
        $siblings = $node === [] ? [] : $this->schema($node, $depth);

        if (isset($this->stack[$ref])) {
            $this->lowestCycle = min($this->lowestCycle, $this->stack[$ref]);

            return ['x-cycle' => $ref];
        }
        if (isset($this->done[$ref]) && array_intersect_key($this->done[$ref][3], $this->stack) === []) {
            [$schema, $nodes, $height, $reach] = $this->done[$ref];
            $this->document->walk($nodes);
            $this->document->deepen($depth + $height);
            $this->deepest = max($this->deepest, $depth + $height);
            $this->reach += $reach;

            return $siblings + $schema;
        }

        [$found, $target] = $this->document->lookup($ref);
        if (!$found) {
            return ['x-unresolved' => $ref];
        }

        $level = count($this->stack);
        $this->stack[$ref] = $level;
        [$lowestBefore, $deepestBefore, $reachBefore, $walkedBefore] = [$this->lowestCycle, $this->deepest, $this->reach, $this->document->walked()];
        $this->lowestCycle = PHP_INT_MAX;
        $this->deepest = $depth;
        $this->reach = [];
        try {
            $schema = ['x-ref' => $ref] + $this->schema($target, $depth + 1);
        } finally {
            unset($this->stack[$ref]);
        }
        $reach = [$ref => true] + $this->reach;
        $this->document->walk(count($reach));
        if ($this->lowestCycle >= $level) {
            $this->done[$ref] = [$schema, $this->document->walked() - $walkedBefore, $this->deepest - $depth, $reach];
        }
        $this->lowestCycle = min($lowestBefore, $this->lowestCycle);
        $this->deepest = max($deepestBefore, $this->deepest);
        $this->reach = $reachBefore + $reach;

        return $siblings + $schema;
    }

    /**
     * @return array<string, mixed>|array<int, mixed>
     */
    private function schemaMap(mixed $value, int $depth): array
    {
        if (!is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $name => $schema) {
            $map[$name] = $this->schema($schema, $depth + 1);
        }

        return $map;
    }

    /** @return list<array<string, mixed>> */
    private function schemaList(mixed $value, int $depth): array
    {
        if (!is_array($value)) {
            return [];
        }
        $list = [];
        foreach ($value as $schema) {
            $list[] = $this->schema($schema, $depth + 1);
        }

        return $list;
    }

    /**
     * The keywords of a schema whose parts are already normalized brought to the one shape: type, const, examples,
     * required, then allOf merged and a nullable oneOf/anyOf collapsed.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function shaped(array $schema): array
    {
        if (array_key_exists('type', $schema)) {
            $schema = self::typed($schema);
        }
        if (($schema['x-nullable'] ?? null) === true) {
            $schema['nullable'] = true;
        }
        if (array_key_exists('const', $schema)) {
            $schema['enum'] = [$schema['const']];
            unset($schema['const']);
        }
        if (array_key_exists('examples', $schema)) {
            if (!array_key_exists('example', $schema) && is_array($schema['examples']) && array_is_list($schema['examples']) && $schema['examples'] !== []) {
                $schema['example'] = $schema['examples'][0];
            }
            unset($schema['examples']);
        }
        if (array_key_exists('required', $schema)) {
            $required = is_array($schema['required']) ? array_values(array_unique(array_filter($schema['required'], is_string(...)))) : [];
            if ($required === []) {
                unset($schema['required']);
            } else {
                $schema['required'] = $required;
            }
        }
        if (array_key_exists('allOf', $schema)) {
            $branches = is_array($schema['allOf']) ? $schema['allOf'] : [];
            unset($schema['allOf']);
            foreach ($branches as $branch) {
                $schema = self::merged($schema, $branch);
            }
        }
        foreach (['anyOf', 'oneOf'] as $key) {
            if (array_key_exists($key, $schema)) {
                $schema = self::collapsed($schema, $key);
            }
        }

        return $schema;
    }

    /**
     * `type` as one string: 3.1's list loses "null" to `nullable`, several types keep the first; Swagger's `file` is a
     * binary string; anything else that is no string is dropped.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function typed(array $schema): array
    {
        $type = $schema['type'];
        if (is_array($type)) {
            $types = array_values(array_filter($type, is_string(...)));
            $real = array_values(array_filter($types, static fn(string $t): bool => $t !== 'null'));
            if ($real !== [] && count($real) < count($types)) {
                $schema['nullable'] = true;
            }
            $type = $real[0] ?? ($types === [] ? null : 'null');
        }
        if (!is_string($type)) {
            unset($schema['type']);

            return $schema;
        }
        if ($type === 'file') {
            $type = 'string';
            $schema['format'] = 'binary';
        }
        $schema['type'] = $type;

        return $schema;
    }

    /**
     * `$from` merged into `$into` for allOf: properties and required unioned (a property both hold merged, the first's
     * keywords winning), the first `type` and `x-ref` kept, any other keyword the first's; a cyclic branch adds nothing.
     *
     * @param array<string, mixed> $into
     * @param array<string, mixed> $from
     * @return array<string, mixed>
     */
    private static function merged(array $into, array $from): array
    {
        if (isset($from['x-cycle'])) {
            return $into;
        }
        foreach ($from as $key => $value) {
            if ($key === 'properties' && is_array($value)) {
                $properties = is_array($into['properties'] ?? null) ? $into['properties'] : [];
                foreach ($value as $name => $property) {
                    $properties[$name] = isset($properties[$name]) && is_array($properties[$name]) && is_array($property) ? $properties[$name] + $property : ($properties[$name] ?? $property);
                }
                $into['properties'] = $properties;
            } elseif ($key === 'required' && is_array($value)) {
                $into['required'] = array_values(array_unique([...(is_array($into['required'] ?? null) ? $into['required'] : []), ...$value]));
            } elseif (!array_key_exists($key, $into)) {
                $into[$key] = $value;
            }
        }

        return $into;
    }

    /**
     * A oneOf/anyOf kept as its list, unless it is one schema beside a null: then that schema, nullable, under the outer
     * schema's own keywords.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function collapsed(array $schema, string $key): array
    {
        $branches = is_array($schema[$key]) ? $schema[$key] : [];
        $nulls = array_filter($branches, static fn(mixed $b): bool => is_array($b) && ($b['type'] ?? null) === 'null');
        $real = array_values(array_filter($branches, static fn(mixed $b): bool => !is_array($b) || ($b['type'] ?? null) !== 'null'));
        if ($nulls === [] || count($real) !== 1 || !is_array($real[0])) {
            return $schema;
        }
        unset($schema[$key]);
        $kept = array_intersect_key($schema, array_flip(self::OUTER_KEPT));
        $rest = array_diff_key($schema, $kept);

        return ['nullable' => true] + $kept + $real[0] + $rest;
    }
}
