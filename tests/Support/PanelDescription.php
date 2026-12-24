<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A panel's own description of its API (tests/Fixtures/<panel>-openapi.json, OpenAPI 3.0 or 3.1), and what a connector's
 * contract test holds a call to: the operation it is, the parameters it carries, and a body or an answer to its schema.
 * Each check says why something does not fit, or null when it does.
 */
final class PanelDescription
{
    /** @var array<string, self> By the panel's name: a description is read once a process. */
    private static array $read = [];

    /** @param array<string, mixed> $spec */
    private function __construct(public readonly array $spec) {}

    public static function of(string $panel): self
    {
        return self::$read[$panel] ??= new self(json_decode((string) file_get_contents(dirname(__DIR__) . "/Fixtures/{$panel}-openapi.json"), true, 512, JSON_THROW_ON_ERROR));
    }

    /** @return list<string> Every operation described, "METHOD template" */
    public function operations(): array
    {
        $operations = [];
        foreach ($this->spec['paths'] as $template => $methods) {
            foreach (array_keys($methods) as $method) {
                $operations[] = strtoupper((string) $method) . " {$template}";
            }
        }

        return $operations;
    }

    /**
     * The described operation `$method $path` is, with the template that matched; the path itself and null for none.
     *
     * @return array{string, array<string, mixed>|null}
     */
    public function operation(string $method, string $path): array
    {
        foreach ($this->spec['paths'] as $template => $operations) {
            if (preg_match(self::pattern((string) $template), $path) === 1 && isset($operations[strtolower($method)])) {
                return [(string) $template, $operations[strtolower($method)]];
            }
        }

        return [$path, null];
    }

    /**
     * Why the path or the query of a request is not what `$operation`, at `$template`, takes: a path's value or a query's
     * out of its schema, a query parameter it does not describe.
     *
     * @param array<string, mixed> $operation
     */
    public function misaddressed(string $template, array $operation, string $path, string $query): ?string
    {
        preg_match(self::pattern($template), $path, $values);
        parse_str($query, $asked);
        $described = [];
        foreach ($operation['parameters'] ?? [] as $parameter) {
            $parameter = $this->resolved($parameter);
            $described[$parameter['in']][$parameter['name']] = $parameter['schema'] ?? [];
        }
        foreach ($described['path'] ?? [] as $name => $schema) {
            $misfit = $this->misfit(self::typed(rawurldecode($values[$name] ?? ''), $this->resolved($schema)), $schema, "the path's {$name}");
            if ($misfit !== null) {
                return $misfit;
            }
        }
        foreach ($asked as $name => $value) {
            $schema = $described['query'][$name] ?? null;
            $misfit = $schema === null ? "?{$name} is not described" : $this->misfit(is_string($value) ? self::typed($value, $this->resolved($schema)) : $value, $schema, "?{$name}");
            if ($misfit !== null) {
                return $misfit;
            }
        }

        return null;
    }

    /**
     * Why `$value` is not what `$schema` describes — the part of JSON Schema the panels' descriptions use: $ref, allOf,
     * oneOf, anyOf, type (one or several), nullable, enum, pattern, lengths, bounds, how many items or fields, required,
     * properties (none the schema does not name, unless it allows more; in a request, none it marks read-only), their
     * names (propertyNames), items —;
     * null when it is.
     *
     * @param array<string, mixed> $schema
     */
    public function misfit(mixed $value, array $schema, string $at, bool $request = false): ?string
    {
        $schema = $this->resolved($schema);
        foreach (['oneOf', 'anyOf'] as $choice) {
            if (isset($schema[$choice])) {
                $misfits = array_map(fn(array $branch): ?string => $this->misfit($value, $branch, $at, $request), $schema[$choice]);
                $fits = count(array_filter($misfits, is_null(...)));

                return $fits === 1 || ($fits > 1 && $choice === 'anyOf') ? null : "{$at} fits {$fits} of its {$choice}: " . implode(' / ', array_filter($misfits));
            }
        }

        $types = (array) ($schema['type'] ?? []);
        if ($value === null) {
            return ($schema['nullable'] ?? false) === true || in_array('null', $types, true) || ($types === [] && !isset($schema['allOf'])) ? null : "{$at} is null";
        }
        foreach ($schema['allOf'] ?? [] as $branch) {
            $misfit = $this->misfit($value, $branch, $at, $request);
            if ($misfit !== null) {
                return $misfit;
            }
        }
        if ($types !== [] && array_filter($types, static fn(string $type): bool => self::is($value, $type)) === []) {
            return "{$at} is no " . implode(' or ', $types) . ': ' . json_encode($value);
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            return "{$at} " . json_encode($value) . ' is none of ' . json_encode($schema['enum'], JSON_UNESCAPED_SLASHES);
        }

        return match (true) {
            is_string($value) => self::text($value, $schema, $at),
            is_int($value), is_float($value) => self::number($value, $schema, $at),
            is_array($value) && in_array('array', $types, true) => $this->items($value, $schema, $at, $request),
            is_array($value) && in_array('object', $types, true) => $this->fields($value, $schema, $at, $request),
            default => null,
        };
    }

    /** @param array<string, mixed> $schema */
    private static function text(string $value, array $schema, string $at): ?string
    {
        $length = mb_strlen($value);

        return match (true) {
            isset($schema['pattern']) && preg_match('~' . str_replace('~', '\~', (string) $schema['pattern']) . '~u', $value) !== 1 => "{$at} " . json_encode($value) . " does not match {$schema['pattern']}",
            $length < ($schema['minLength'] ?? 0), $length > ($schema['maxLength'] ?? PHP_INT_MAX) => "{$at} " . json_encode($value) . ' is not of the length described',
            default => null,
        };
    }

    /**
     * `exclusiveMinimum` and `exclusiveMaximum` are switches of the bound beside them in OpenAPI 3.0.
     *
     * @param array<string, mixed> $schema
     */
    private static function number(int|float $value, array $schema, string $at): ?string
    {
        $least = $schema['minimum'] ?? null;
        $most = $schema['maximum'] ?? null;
        $under = $least !== null && (($schema['exclusiveMinimum'] ?? false) === true ? $value <= $least : $value < $least);
        $over = $most !== null && (($schema['exclusiveMaximum'] ?? false) === true ? $value >= $most : $value > $most);

        return $under || $over ? "{$at} {$value} is out of its bounds" : null;
    }

    /**
     * @param array<mixed> $value
     * @param array<string, mixed> $schema
     */
    private function items(array $value, array $schema, string $at, bool $request): ?string
    {
        if (count($value) < ($schema['minItems'] ?? 0) || count($value) > ($schema['maxItems'] ?? PHP_INT_MAX)) {
            return "{$at} has " . count($value) . ' items, not as many as described';
        }
        foreach ($value as $i => $item) {
            $misfit = $this->misfit($item, $schema['items'] ?? [], "{$at}[{$i}]", $request);
            if ($misfit !== null) {
                return $misfit;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $value
     * @param array<string, mixed> $schema
     */
    private function fields(array $value, array $schema, string $at, bool $request): ?string
    {
        if (count($value) < ($schema['minProperties'] ?? 0)) {
            return "{$at} has fewer than {$schema['minProperties']} fields";
        }
        foreach ($schema['required'] ?? [] as $field) {
            if (!array_key_exists($field, $value)) {
                return "{$at}.{$field} is required";
            }
        }
        $others = $schema['additionalProperties'] ?? null;
        foreach ($value as $field => $item) {
            $property = $schema['properties'][$field] ?? (is_array($others) ? $others : ($others === true ? [] : null));
            $misnamed = isset($schema['propertyNames']) ? $this->misfit((string) $field, $schema['propertyNames'], "{$at}'s key") : null;
            $misfit = match (true) {
                $misnamed !== null => $misnamed,
                $property === null => "{$at}.{$field} is not described",
                $request && ($property['readOnly'] ?? false) === true => "{$at}.{$field} is read-only",
                default => $this->misfit($item, $property, "{$at}.{$field}", $request),
            };
            if ($misfit !== null) {
                return $misfit;
            }
        }

        return null;
    }

    /** Whether a decoded value is of a JSON type; an empty array is an object as much as a list. */
    private static function is(mixed $value, string $type): bool
    {
        return match ($type) {
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'number' => is_int($value) || is_float($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            default => false,
        };
    }

    /**
     * A path's or query's text as the value its schema types it: a number for a number, a switch for a switch, the text
     * otherwise.
     *
     * @param array<string, mixed> $schema
     */
    private static function typed(string $text, array $schema): mixed
    {
        return match ($schema['type'] ?? null) {
            'integer', 'number' => preg_match('/^-?\d+\z/', $text) === 1 ? (int) $text : (is_numeric($text) ? (float) $text : $text),
            'boolean' => in_array($text, ['true', 'false'], true) ? $text === 'true' : $text,
            default => $text,
        };
    }

    /**
     * A schema or a parameter with its reference followed.
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function resolved(array $node): array
    {
        while (isset($node['$ref'])) {
            $found = $this->spec;
            foreach (explode('/', substr((string) $node['$ref'], strlen('#/'))) as $key) {
                $found = $found[$key] ?? throw new \LogicException("The description has no {$node['$ref']}.");
            }
            $node = $found;
        }

        return $node;
    }

    /** The pattern a path template matches, its parameters named. */
    private static function pattern(string $template): string
    {
        return '#^' . preg_replace('/\\\{([^}]+)\\\}/', '(?<$1>[^/]+)', preg_quote($template, '#')) . '\z#';
    }
}
