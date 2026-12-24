<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Core\Support\Files;
use PHPUnit\Framework\TestCase;
use Tests\Support\PanelDescription;

/** The judge of the connectors' contract tests (Tests\Support\PanelDescription) refuses what a description does not allow: a case for each rule it reads. */
final class PanelDescriptionTest extends TestCase
{
    public function testEachRuleOfASchemaRefusesWhatBreaksItAndTakesWhatKeepsIt(): void
    {
        $object = ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer'], 'id' => ['type' => 'integer', 'readOnly' => true]]];
        $rules = [
            'type' => [['type' => 'integer'], 1, '1'],
            'no null' => [['type' => 'string'], '', null],
            'nullable' => [['type' => 'string', 'nullable' => true], null, 1],
            'several types' => [['type' => ['string', 'null']], null, 1],
            'enum' => [['type' => 'string', 'enum' => ['a']], 'a', 'b'],
            'pattern' => [['type' => 'string', 'pattern' => '^[a-z]+$'], 'a', 'A'],
            'minLength' => [['type' => 'string', 'minLength' => 2], 'ab', 'a'],
            'maxLength' => [['type' => 'string', 'maxLength' => 1], 'ی', 'یی'],
            'minimum' => [['type' => 'integer', 'minimum' => 0], 0, -1],
            'exclusiveMinimum' => [['type' => 'integer', 'minimum' => 0, 'exclusiveMinimum' => true], 1, 0],
            'maximum' => [['type' => 'number', 'maximum' => 1], 1.0, 1.5],
            'exclusiveMaximum' => [['type' => 'integer', 'maximum' => 5, 'exclusiveMaximum' => true], 4, 5],
            'a switch' => [['type' => 'boolean'], false, 0],
            'a list, not a map' => [['type' => 'array', 'items' => []], [1], ['a' => 1]],
            'minItems' => [['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'integer']], [1], []],
            'maxItems' => [['type' => 'array', 'maxItems' => 1], [1], [1, 2]],
            'items' => [['type' => 'array', 'items' => ['type' => 'integer']], [1], [1, 'b']],
            'required' => [$object, ['a' => 1], []],
            'an undescribed field' => [$object, ['a' => 1], ['a' => 1, 'b' => 2]],
            'a field\'s own schema' => [$object, ['a' => 1], ['a' => 'x']],
            'other fields' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer']], ['x' => 1], ['x' => 'y']],
            'propertyNames' => [['type' => 'object', 'propertyNames' => ['enum' => ['vless']], 'additionalProperties' => true], ['vless' => 1], ['vles' => 1]],
            'minProperties' => [['type' => 'object', 'minProperties' => 1], ['x' => 1], []],
            'allOf' => [['allOf' => [['type' => 'integer'], ['minimum' => 2]]], 2, 1],
            'oneOf, two at once' => [['oneOf' => [['type' => 'integer'], ['type' => 'integer', 'minimum' => 5]]], 1, 7],
            'anyOf' => [['anyOf' => [['type' => 'integer'], ['type' => 'null']]], null, 'x'],
            'a reference' => [['$ref' => '#/components/schemas/Me'], ['id' => 1, 'username' => 'a'], ['id' => 'x']],
        ];
        $rules['minProperties'][0]['additionalProperties'] = true;

        $api = PanelDescription::of('nxpanel');
        foreach ($rules as $rule => [$schema, $kept, $broken]) {
            self::assertNull($api->misfit($kept, $schema, 'it'), $rule);
            self::assertNotNull($api->misfit($broken, $schema, 'it'), $rule);
        }
        self::assertNull($api->misfit(['a' => 1, 'id' => 7], $object, 'an answer'));
        self::assertSame('body.id is read-only', $api->misfit(['a' => 1, 'id' => 7], $object, 'body', request: true));
    }

    /** A description recorded anew may use a rule the judge does not know, and would then be held to less than it says. */
    public function testNoDescriptionHasARuleTheJudgePassesOver(): void
    {
        $judged = ['$ref', 'allOf', 'oneOf', 'anyOf', 'type', 'nullable', 'enum', 'pattern', 'minLength', 'maxLength', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'minItems', 'maxItems', 'minProperties', 'required', 'properties', 'readOnly', 'additionalProperties', 'propertyNames', 'items'];
        // Said for a reader, or of no value sent: `format` is a hint, a write-only field is one never answered.
        $words = ['description', 'title', 'example', 'examples', 'default', 'format', 'deprecated', 'writeOnly', 'x-enum-varnames'];

        $read = 0;
        foreach (Files::in(dirname(__DIR__, 2) . '/Fixtures', '-openapi.json') as $file) {
            $panel = basename($file, '-openapi.json');
            $passedOver = [];
            foreach (self::schemasIn(PanelDescription::of($panel)->spec) as $schema) {
                $read++;
                // A key without a value is no rule: the end of a sentence NX-Panel's own file breaks in two.
                $unknown = array_diff(array_map(strval(...), array_keys(array_filter($schema, static fn(mixed $rule): bool => $rule !== null))), $judged, $words);
                // The bound beside it, in OpenAPI 3.0; a number by itself is 3.1's.
                $numbered = array_filter(['exclusiveMinimum', 'exclusiveMaximum'], static fn(string $bound): bool => isset($schema[$bound]) && !is_bool($schema[$bound]));
                $untyped = !isset($schema['type']) && array_intersect_key($schema, ['properties' => 0, 'items' => 0, 'required' => 0]) !== [] ? ['fields or items of no type'] : [];
                $passedOver = [...$passedOver, ...$unknown, ...$numbered, ...$untyped];
            }
            self::assertSame([], array_values(array_unique($passedOver)), "{$panel}'s description: teach PanelDescription::misfit() the rule, with a case above");
        }
        self::assertGreaterThan(500, $read);
    }

    public function testARequestIsHeldToItsOperationsPathAndQuery(): void
    {
        $api = PanelDescription::of('nxpanel');
        [$template, $operation] = $api->operation('GET', '/api/users/7');
        self::assertSame('/api/users/{id}', $template);
        self::assertNotNull($operation);
        self::assertNull($api->misaddressed($template, $operation, '/api/users/7', ''));
        self::assertNotNull($api->misaddressed($template, $operation, '/api/users/amir', ''), 'an id is an integer');
        self::assertSame('?page is not described', $api->misaddressed($template, $operation, '/api/users/7', 'page=2'));

        self::assertNull($api->operation('PUT', '/api/me')[1], 'a method the description does not give');
        self::assertNull($api->operation('GET', "/api/me\n")[1]);
    }

    /**
     * Every schema of a description, those inside another too: its components', and each operation's parameters', body's
     * and answers'.
     *
     * @param array<string, mixed> $spec
     * @return list<array<string, mixed>>
     */
    private static function schemasIn(array $spec): array
    {
        $within = static function (mixed $schema) use (&$within): array {
            if (!is_array($schema)) {
                return [];
            }
            $parts = [...$schema['allOf'] ?? [], ...$schema['oneOf'] ?? [], ...$schema['anyOf'] ?? [], ...array_values($schema['properties'] ?? []), $schema['items'] ?? null, $schema['additionalProperties'] ?? null, $schema['propertyNames'] ?? null];

            return [$schema, ...array_merge(...array_map($within, $parts))];
        };
        $schemas = array_values($spec['components']['schemas'] ?? []);
        foreach ($spec['paths'] as $operations) {
            foreach ($operations as $operation) {
                $contents = array_merge([$operation['requestBody']['content'] ?? []], array_map(static fn(array $answer): array => $answer['content'] ?? [], array_values($operation['responses'] ?? [])));
                $schemas = [...$schemas, ...array_column($operation['parameters'] ?? [], 'schema'), ...array_merge(...array_map(static fn(array $content): array => array_column($content, 'schema'), $contents))];
            }
        }

        return array_merge(...array_map($within, $schemas));
    }
}
