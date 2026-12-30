<?php

declare(strict_types=1);

namespace Tests\Support;

use cebe\openapi\spec\Parameter;
use cebe\openapi\spec\Schema;

/**
 * Where a request of the API names a row of a shop's in its body or its query — read off the API description, for an
 * HttpTestCase that asks each of them with a row that is not the asker's: one added later is one more it must ask.
 */
trait NamedRows
{
    /**
     * The fields and query parameters called as a row is that name no row of a shop: what an outside service calls an
     * account or an emoji by, and the servers and their inbounds — the installation's, what the owner keeps from an
     * agent's shop being AgentHiddenOffersTest's.
     */
    private const NO_SHOPS_ROW = ['emoji_id', 'merchant_id', 'clear_merchant_id', 'gateway_id', 'clear_gateway_id', 'client_id', 'telegram_client_id', 'google_client_id', 'server_id', 'server_ids', 'inbound_ids', 'server'];

    /** What a number that names a row is called when it does not end in `id`: a row's kind, a role a customer has. */
    private const CALLED = '/^(?:plan|category|group|user|customer|method|payment_method|card|gift|offer|item|platform|guide|media|channel|prize|order|payment|ticket|subscription|server|referrer|referred_by|recipient)s?\z/';

    /**
     * Every field of a body and every query parameter that names a row, of the operations under `$base` but not under
     * `$but`: «METHOD path field», the path after the base, a field by its way there (`items[].plan_id`; `{}` for a field
     * of any name).
     *
     * @return array{fields: list<string>, queries: list<string>}
     */
    private static function namedRows(string $base, ?string $but = null): array
    {
        $fields = [];
        $queries = [];
        foreach (self::apiDescription()->paths as $path => $item) {
            $path = (string) $path;
            if (!str_starts_with($path, $base . '/') || ($but !== null && str_starts_with($path, $but . '/'))) {
                continue;
            }
            foreach ($item->getOperations() as $method => $operation) {
                $called = strtoupper((string) $method) . ' ' . substr($path, strlen($base));
                foreach ($operation->requestBody->content ?? [] as $content) {
                    foreach (self::namesIn($content->schema) as $field) {
                        $fields[] = "{$called} {$field}";
                    }
                }
                foreach ([...$item->parameters ?? [], ...$operation->parameters ?? []] as $parameter) {
                    self::assertInstanceOf(Parameter::class, $parameter);
                    if ($parameter->in === 'query' && self::namesARow($parameter->name, $parameter->schema)) {
                        $queries[] = "{$called} {$parameter->name}";
                    }
                }
            }
        }

        return ['fields' => array_values(array_unique($fields)), 'queries' => array_values(array_unique($queries))];
    }

    /** @return list<string> The fields of a request's schema, however deep, that name a row, each by its way there */
    private static function namesIn(mixed $schema, string $at = ''): array
    {
        self::assertInstanceOf(Schema::class, $schema, "{$at}: a schema the walk cannot read");
        $names = [];
        foreach ([...$schema->allOf ?? [], ...$schema->oneOf ?? [], ...$schema->anyOf ?? []] as $part) {
            $names = [...$names, ...self::namesIn($part, $at)];
        }
        if ($schema->items !== null) {
            $names = [...$names, ...self::namesIn($schema->items, "{$at}[]")];
        }
        if ($schema->additionalProperties instanceof Schema) {
            $names = [...$names, ...self::namesIn($schema->additionalProperties, "{$at}{}")];
        }
        foreach ($schema->properties as $name => $property) {
            // `opened` is a settings page's own request, sent back as it was opened: compared, never saved.
            if ($name === 'opened') {
                continue;
            }
            $field = ltrim("{$at}.{$name}", '.');
            $names = [...$names, ...(self::namesARow((string) $name, $property) ? [$field] : []), ...self::namesIn($property, $field)];
        }

        return $names;
    }

    /**
     * Whether a field or a query parameter called `$name` names a shop's row: called an id, or — where it takes a number —
     * what a row is called (CALLED); a list of numbers does whatever it is called, and so do the gifts picked, a list
     * written as text in a query.
     */
    private static function namesARow(string $name, mixed $schema): bool
    {
        if (in_array($name, self::NO_SHOPS_ROW, true)) {
            return false;
        }
        if (preg_match('/(?:^|_)ids?\z|^gift_picks\z/', $name) === 1) {
            return true;
        }
        self::assertInstanceOf(Schema::class, $schema, "{$name}: a schema the walk cannot read");

        return ($schema->items !== null && self::takesANumber($schema->items)) || (preg_match(self::CALLED, $name) === 1 && self::takesANumber($schema));
    }

    private static function takesANumber(mixed $schema): bool
    {
        self::assertInstanceOf(Schema::class, $schema);

        return array_intersect((array) $schema->type, ['integer', 'number']) !== []
            || array_filter([...$schema->allOf ?? [], ...$schema->oneOf ?? [], ...$schema->anyOf ?? []], self::takesANumber(...)) !== [];
    }
}
