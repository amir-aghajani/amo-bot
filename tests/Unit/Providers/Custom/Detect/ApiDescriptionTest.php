<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\Detect\ApiDescription;
use App\Modules\Providers\Drivers\Custom\Detect\DescriptionDocument;
use App\Modules\Providers\Drivers\Custom\Detect\DescriptionReader;
use App\Modules\Providers\Drivers\Custom\Detect\DescriptionRefused;
use App\Modules\Providers\Drivers\Custom\Detect\DescriptionText;
use App\Modules\Providers\Drivers\Custom\Detect\Operation;
use App\Support\Persian;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * A panel's API description read into one OpenAPI 3.0 shape whatever it was written in — OpenAPI 3.0 or 3.1, Swagger 2.0,
 * JSON or YAML: local refs inlined and marked, schemas normalized as the recipe builder relies on, operations with their
 * path's parameters, bodies, answers and security; every cap holding against a hostile file, each refusal one Persian line;
 * and every real panel's description the tests keep read.
 */
final class ApiDescriptionTest extends TestCase
{
    public function testAnOpenApi30DescriptionIsReadIntoTheModel(): void
    {
        $d = ApiDescription::read(self::json(self::users()));

        self::assertSame('Users API', $d->title);
        self::assertSame('2.1.0', $d->version);
        self::assertSame('OpenAPI 3.0.3', $d->standard);
        self::assertSame(['https://panel.example/api/v1', '/relative'], $d->servers, 'a variable takes its default; a relative url stays as written');
        self::assertSame(['bearer' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT'], 'key' => ['type' => 'apiKey', 'name' => 'X-Api-Key', 'in' => 'header']], $d->securitySchemes, "an http scheme's name in lower case");
        self::assertSame([['bearer' => []], ['key' => []]], $d->security);
        self::assertSame(['GET /users/{username}', 'DELETE /users/{username}', 'POST /users', 'GET /status'], array_map(static fn(Operation $o): string => "{$o->method} {$o->path}", $d->operations), 'GET written in capitals is read; HEAD, OPTIONS and TRACE are left out');
        self::assertCount(1, $d->notes);
        self::assertStringContainsString('HEAD', $d->notes[0]);

        $get = $d->operations[0];
        self::assertSame('getUser', $get->operationId);
        self::assertSame('Read a user', $get->summary);
        self::assertSame('By name.', $get->description);
        self::assertSame(['users'], $get->tags);
        self::assertNull($get->body);
        self::assertNull($get->security, 'no security of its own: the global one');
        self::assertFalse($get->deprecated);
        self::assertCount(2, $get->parameters);
        self::assertSame(['username', 'path', true, ['type' => 'string', 'maxLength' => 32], 'The name'], [$get->parameters[0]->name, $get->parameters[0]->in, $get->parameters[0]->required, $get->parameters[0]->schema, $get->parameters[0]->description]);
        self::assertSame(['verbose', 'query', false, ['type' => 'boolean']], [$get->parameters[1]->name, $get->parameters[1]->in, $get->parameters[1]->required, $get->parameters[1]->schema]);
        self::assertSame([200, '4XX', 'default'], array_keys($get->responses), 'statuses as written: PHP keeps a numeric one as an int key');
        self::assertSame('application/json', $get->responses[200]->mediaType);
        self::assertSame('The user', $get->responses[200]->description);
        self::assertSame('#/components/schemas/User', $get->responses[200]->schema['x-ref'] ?? null);
        self::assertSame(['username', 'used_traffic'], array_keys($get->responses[200]->schema['properties'] ?? []));
        self::assertSame(['text/plain', ['type' => 'string']], [$get->responses['4XX']->mediaType, $get->responses['4XX']->schema]);
        self::assertSame([null, null], [$get->responses['default']->mediaType, $get->responses['default']->schema], 'an answer with no content');

        $delete = $d->operations[1];
        self::assertTrue($delete->deprecated);
        self::assertSame([['bearer' => ['admin']]], $delete->security);

        $create = $d->operations[2];
        self::assertNotNull($create->body);
        self::assertSame(['application/json', true], [$create->body->mediaType, $create->body->required], 'JSON before form and multipart');
        self::assertSame(['username'], $create->body->schema['required'] ?? null);

        self::assertSame([], $d->operations[3]->security, 'security: [] — no sign-in — stays apart from null');
    }

    public function testTheSameDescriptionInYamlGivesTheSameModel(): void
    {
        $yaml = <<<'YAML'
            openapi: 3.0.3
            info:
              title: Users API
              version: 2.1.0
            servers:
              - url: 'https://{host}/api/v1'
                variables:
                  host:
                    default: panel.example
              - url: /relative
            security:
              - bearer: []
              - key: []
            paths:
              '/users/{username}':
                parameters:
                  - name: username
                    in: path
                    required: true
                    description: The name
                    schema: {type: string, maxLength: 32}
                GET:
                  operationId: getUser
                  summary: Read a user
                  description: By name.
                  tags: [users]
                  parameters:
                    - {name: verbose, in: query, schema: {type: boolean}}
                  responses:
                    200:
                      description: The user
                      content:
                        application/json:
                          schema: {$ref: '#/components/schemas/User'}
                    4XX:
                      description: Refused
                      content:
                        text/plain:
                          schema: {type: string}
                    default:
                      description: Anything else
                head:
                  responses: {'200': {description: ok}}
                delete:
                  deprecated: true
                  security: [{bearer: [admin]}]
                  responses: {'204': {description: Gone}}
              /users:
                post:
                  requestBody:
                    required: true
                    content:
                      multipart/form-data:
                        schema: {type: object}
                      application/json:
                        schema:
                          type: object
                          required: [username]
                          properties:
                            username: {type: string}
                            expire: {type: string, example: 2026-12-20 00:00:00}
                  responses: {'201': {description: Made}}
              /status:
                options:
                  responses: {'200': {description: ok}}
                get:
                  security: []
                  responses: {'200': {description: ok}}
            components:
              securitySchemes:
                bearer: {type: http, scheme: Bearer, bearerFormat: JWT}
                key: {type: apiKey, name: X-Api-Key, in: header}
              schemas:
                User:
                  type: object
                  description: |
                    A user, made on
                    2026-12-20
                  properties:
                    username: {type: string}
                    used_traffic: {type: integer, format: int64}
            YAML;

        $fromJson = ApiDescription::read(self::json(self::users()));
        $fromYaml = ApiDescription::read($yaml);

        self::assertSame(self::model($fromJson), self::model($fromYaml));
        self::assertSame("A user, made on\n2026-12-20\n", $fromYaml->operations[0]->responses[200]->schema['description'] ?? null, 'a date inside a block of text is left as it is');
        self::assertSame(self::model($fromJson), self::model(ApiDescription::read(str_replace("\n", "\r\n", $yaml))), 'Windows line ends too');
    }

    public function testAYamlDateLeftUnquotedStaysTheTextItWas(): void
    {
        $d = ApiDescription::read(self::yamlOperation(<<<'YAML'
            type: object
            properties:
              a:
                type: string
                example: 2026-12-20
              b:
                type: string
                example: 2026-12-20 10:30:00.5 +03:30  # a comment
              c: {type: string, example: 2026-12-20 00:00:00}
              d: {type: string, enum: [2026-12-20, 2026-12-21T08:00:00+03:30], default: '2026-12-20 00:00:00'}
              e:
                type: string
                description: valid until
                  2026-12-20
                example: &time 2026-12-20 10:00:00
              f:
                type: array
                example:
                  - 2026-12-20 00:00:00
              2026-12-22 00:00:00: {type: string}
            YAML));
        $properties = self::answer($d)['properties'] ?? [];

        self::assertSame('2026-12-20', $properties['a']['example'] ?? null);
        self::assertSame('2026-12-20 10:30:00.5 +03:30', $properties['b']['example'] ?? null);
        self::assertSame('2026-12-20 00:00:00', $properties['c']['example'] ?? null, 'in a flow mapping too');
        self::assertSame(['2026-12-20', '2026-12-21T08:00:00+03:30'], $properties['d']['enum'] ?? null);
        self::assertSame('2026-12-20 00:00:00', $properties['d']['default'] ?? null);
        self::assertSame('valid until 2026-12-20', $properties['e']['description'] ?? null, 'a date going on a plain text of the line above is left alone');
        self::assertSame('2026-12-20T10:00:00Z', $properties['e']['example'] ?? null, 'a date the scan passes over is written back from the date');
        self::assertSame(['2026-12-20 00:00:00'], $properties['f']['example'] ?? null);
        self::assertSame(['type' => 'string'], $properties['2026-12-22 00:00:00'] ?? null, 'a date as a key');
    }

    public function testAnOpenApi31FastApiDescriptionIsNormalized(): void
    {
        $d = ApiDescription::read(self::json([
            'openapi' => '3.1.0',
            'info' => ['title' => 'FastAPI', 'version' => '0.1.0'],
            'paths' => ['/api/user/{username}' => ['get' => [
                'operationId' => 'get_user',
                'parameters' => [['name' => 'username', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'title' => 'Username']]],
                'responses' => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/UserResponse']]]]],
            ]]],
            'components' => ['schemas' => [
                'UserResponse' => ['type' => 'object', 'title' => 'UserResponse', 'properties' => [
                    'expire' => ['anyOf' => [['type' => 'integer'], ['type' => 'null']], 'title' => 'Expire', 'description' => 'Unix time', 'default' => null],
                    'status' => ['anyOf' => [['$ref' => '#/components/schemas/UserStatus'], ['type' => 'null']], 'default' => 'active'],
                    'note' => ['type' => ['string', 'null']],
                    'id' => ['type' => ['integer', 'string']],
                    'kind' => ['const' => 'user'],
                    'size' => ['type' => 'integer', 'examples' => [1024, 2048]],
                    'either' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
                    'maybe' => ['oneOf' => [['type' => 'null'], ['type' => 'boolean']]],
                    'nothing' => ['type' => ['null']],
                    'any' => true,
                ]],
                'UserStatus' => ['type' => 'string', 'enum' => ['active', 'disabled']],
            ]],
        ]));
        $properties = self::answer($d)['properties'] ?? [];

        self::assertSame('OpenAPI 3.1.0', $d->standard);
        self::assertSame(['nullable' => true, 'title' => 'Expire', 'description' => 'Unix time', 'default' => null, 'type' => 'integer'], $properties['expire']);
        self::assertSame(['nullable' => true, 'default' => 'active', 'x-ref' => '#/components/schemas/UserStatus', 'type' => 'string', 'enum' => ['active', 'disabled']], $properties['status']);
        self::assertSame(['type' => 'string', 'nullable' => true], $properties['note']);
        self::assertSame(['type' => 'integer'], $properties['id'], 'several types: the first');
        self::assertSame(['enum' => ['user']], $properties['kind']);
        self::assertSame(['type' => 'integer', 'example' => 1024], $properties['size']);
        self::assertSame(['oneOf' => [['type' => 'string'], ['type' => 'integer']]], $properties['either'], 'two real branches stay a list');
        self::assertSame(['nullable' => true, 'type' => 'boolean'], $properties['maybe']);
        self::assertSame(['type' => 'null'], $properties['nothing']);
        self::assertSame([], $properties['any'], 'a boolean schema is an empty one');
    }

    public function testAllOfIsMergedIntoOneSchema(): void
    {
        $d = ApiDescription::read(self::json(self::withSchemas(['$ref' => '#/components/schemas/Admin'], [
            'Base' => ['type' => 'object', 'description' => 'base', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'maxLength' => 10]]],
            'Admin' => ['description' => 'An admin', 'allOf' => [
                ['$ref' => '#/components/schemas/Base'],
                ['type' => 'string', 'required' => ['name', 'role'], 'properties' => ['role' => ['type' => 'string'], 'name' => ['type' => 'string', 'minLength' => 3]]],
                ['allOf' => [['properties' => ['extra' => ['type' => 'boolean']]]]],
            ]],
        ])));
        $admin = self::answer($d);

        self::assertArrayNotHasKey('allOf', $admin);
        self::assertSame('#/components/schemas/Admin', $admin['x-ref'] ?? null);
        self::assertSame('An admin', $admin['description'] ?? null, "the schema's own words over its branches'");
        self::assertSame('object', $admin['type'] ?? null, 'the first type wins');
        self::assertSame(['id', 'name', 'role'], $admin['required'] ?? null);
        self::assertSame(['id', 'name', 'role', 'extra'], array_keys($admin['properties'] ?? []));
        self::assertSame(['type' => 'string', 'maxLength' => 10, 'minLength' => 3], $admin['properties']['name'] ?? null, 'a property both hold merged, the first winning');

        $branch = ApiDescription::read(self::json(self::withSchemas(['allOf' => [['$ref' => '#/components/schemas/Base']], 'nullable' => true], [
            'Base' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
        ])));
        self::assertSame(['nullable' => true, 'x-ref' => '#/components/schemas/Base', 'type' => 'object', 'properties' => ['id' => ['type' => 'integer']]], self::answer($branch), "a lone branch's x-ref is kept");
    }

    public function testRefsAreInlinedLocallyAndMarked(): void
    {
        $d = ApiDescription::read(self::json(self::withSchemas([
            'type' => 'object',
            'properties' => [
                'slash' => ['$ref' => '#/components/schemas/a~1b~0c'],
                'encoded' => ['$ref' => '#/components/schemas/With%20Space'],
                'remote' => ['$ref' => 'https://elsewhere.example/schemas.json#/User'],
                'file' => ['$ref' => 'common.yaml#/Plan'],
                'broken' => ['$ref' => '#/components/schemas/Missing'],
                'broken_again' => ['$ref' => '#/components/schemas/Missing'],
                'chain' => ['$ref' => '#/components/schemas/Alias'],
                'described' => ['$ref' => '#/components/schemas/a~1b~0c', 'description' => 'Its own words'],
                'forged' => ['type' => 'string', 'x-ref' => 'forged', 'x-cycle' => 'forged', 'x-unresolved' => 'forged', 'required' => ['a', 5, 'a']],
                'not_a_ref' => ['$ref' => 5, 'type' => 'string'],
            ],
        ], [
            'a/b~c' => ['type' => 'string', 'format' => 'uuid'],
            'With Space' => ['type' => 'integer'],
            'Alias' => ['$ref' => '#/components/schemas/a~1b~0c'],
        ])));
        $properties = self::answer($d)['properties'] ?? [];

        self::assertSame(['x-ref' => '#/components/schemas/a~1b~0c', 'type' => 'string', 'format' => 'uuid'], $properties['slash']);
        self::assertSame(['x-ref' => '#/components/schemas/With%20Space', 'type' => 'integer'], $properties['encoded']);
        self::assertSame(['x-unresolved' => 'https://elsewhere.example/schemas.json#/User'], $properties['remote']);
        self::assertSame(['x-unresolved' => 'common.yaml#/Plan'], $properties['file']);
        self::assertSame(['x-unresolved' => '#/components/schemas/Missing'], $properties['broken']);
        self::assertSame(['x-ref' => '#/components/schemas/Alias', 'type' => 'string', 'format' => 'uuid'], $properties['chain'], 'a chain keeps the ref written where it is used');
        self::assertSame(['description' => 'Its own words', 'x-ref' => '#/components/schemas/a~1b~0c', 'type' => 'string', 'format' => 'uuid'], $properties['described']);
        self::assertSame(['type' => 'string', 'required' => ['a']], $properties['forged'], 'only the reader writes its markers; required holds names');
        self::assertSame(['type' => 'string'], $properties['not_a_ref']);

        self::assertCount(3, $d->notes, 'one note a ref, however often it is used');
        self::assertStringContainsString('https://elsewhere.example/schemas.json#/User', $d->notes[0]);
        self::assertStringContainsString('common.yaml#/Plan', $d->notes[1]);
        self::assertStringContainsString('#/components/schemas/Missing', $d->notes[2]);
    }

    public function testACycleIsCutAtItsInnerOccurrence(): void
    {
        $paths = [
            '/user' => ['get' => self::answering(['$ref' => '#/components/schemas/User'])],
            '/plan' => ['get' => self::answering(['$ref' => '#/components/schemas/Plan'])],
            '/again' => ['get' => self::answering(['$ref' => '#/components/schemas/User'])],
            '/tree' => ['get' => self::answering(['$ref' => '#/components/schemas/Node'])],
        ];
        $d = ApiDescription::read(self::json(['openapi' => '3.0.3', 'info' => ['title' => 't', 'version' => '1'], 'paths' => $paths, 'components' => ['schemas' => [
            'User' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'plan' => ['$ref' => '#/components/schemas/Plan']]],
            'Plan' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'owner' => ['$ref' => '#/components/schemas/User']]],
            'Node' => ['type' => 'object', 'properties' => ['children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Node']]]],
        ]]]));
        [$user, $plan, $again, $tree] = array_map(static fn(Operation $o): array => $o->responses[200]->schema ?? [], $d->operations);

        self::assertSame(['type' => 'integer'], $user['properties']['plan']['properties']['id'] ?? null, 'entered from the user, the plan is whole');
        self::assertSame(['x-cycle' => '#/components/schemas/User'], $user['properties']['plan']['properties']['owner'] ?? null);
        self::assertSame(['type' => 'string'], $plan['properties']['owner']['properties']['name'] ?? null, 'entered from the plan, the user is whole');
        self::assertSame(['x-cycle' => '#/components/schemas/Plan'], $plan['properties']['owner']['properties']['plan'] ?? null);
        self::assertSame($user, $again, 'the same ref reads the same wherever it is used');
        self::assertSame(['x-cycle' => '#/components/schemas/Node'], $tree['properties']['children']['items'] ?? null);
        self::assertSame([], $d->notes, 'a cycle is no fault');
    }

    public function testParametersResponsesBodiesAndPathItemsMayBeRefs(): void
    {
        $d = ApiDescription::read(self::json([
            'openapi' => '3.0.3',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => [
                '/clients/{id}' => ['$ref' => '#/x-items/client'],
                '/clients' => [
                    'parameters' => [
                        ['$ref' => '#/components/parameters/Page'],
                        ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']],
                        ['name' => 'id', 'in' => 'query', 'schema' => ['type' => 'string']],
                    ],
                    'get' => [
                        'parameters' => [
                            ['name' => 'page', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer', 'maximum' => 100]],
                            ['name' => 'x-trace', 'in' => 'header', 'description' => 'own', 'schema' => ['type' => 'string']],
                            ['name' => 'id', 'in' => 'path', 'schema' => ['type' => 'integer']],
                            ['name' => 'filter', 'in' => 'query', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                            ['in' => 'query'],
                        ],
                        'responses' => ['404' => ['$ref' => '#/components/responses/NotFound']],
                    ],
                    'post' => ['requestBody' => ['$ref' => '#/components/requestBodies/Client'], 'responses' => []],
                ],
            ],
            'x-items' => ['client' => ['get' => self::answering(['type' => 'object'])]],
            'components' => [
                'parameters' => ['Page' => ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
                'responses' => ['NotFound' => ['description' => 'No such client', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]]],
                'requestBodies' => ['Client' => ['required' => true, 'content' => ['application/x-www-form-urlencoded' => ['schema' => ['type' => 'object']], 'multipart/form-data' => ['schema' => ['type' => 'string']]]]],
                'schemas' => ['Error' => ['type' => 'object', 'properties' => ['message' => ['type' => 'string']]]],
            ],
        ]));
        [$item, $list, $create] = $d->operations;

        self::assertSame('GET /clients/{id}', "{$item->method} {$item->path}", 'a path item that is a ref');
        $parameters = array_map(static fn($p): array => [$p->in, $p->name, $p->required, $p->schema, $p->description], $list->parameters);
        self::assertSame([
            ['query', 'page', true, ['type' => 'integer', 'maximum' => 100], ''],
            ['header', 'x-trace', false, ['type' => 'string'], 'own'],
            ['query', 'id', false, ['type' => 'string'], ''],
            ['path', 'id', true, ['type' => 'integer'], ''],
            ['query', 'filter', false, ['type' => 'object'], ''],
        ], $parameters, "the path's parameters in their order, each replaced by the operation's own of its name and place (a header's name in any case)");
        self::assertSame('No such client', $list->responses[404]->description);
        self::assertSame('#/components/schemas/Error', $list->responses[404]->schema['x-ref'] ?? null);
        self::assertNotNull($create->body);
        self::assertSame(['application/x-www-form-urlencoded', true], [$create->body->mediaType, $create->body->required], 'a form before multipart');
        self::assertCount(1, $d->notes, 'the parameter with no name');
    }

    public function testAnAnswersExampleIsKeptInItsSchemaWhereTheSchemaHasNone(): void
    {
        $error = ['type' => 'object', 'properties' => ['detail' => ['type' => 'string']]];
        $reply = static fn(array $media): array => ['description' => 'Not found', 'content' => ['application/json' => ['schema' => $error] + $media]];
        $d = ApiDescription::read(self::json([
            'openapi' => '3.0.3',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/users/{name}' => [
                'get' => ['responses' => [
                    '404' => $reply(['example' => ['detail' => 'User not found']]),
                    '409' => $reply(['examples' => ['taken' => ['$ref' => '#/components/examples/Taken'], 'other' => ['value' => ['detail' => 'Other']]]]),
                    '410' => ['description' => 'Gone', 'content' => ['application/json' => ['schema' => $error + ['example' => ['detail' => 'Its own']], 'example' => ['detail' => 'The media type\'s']]]],
                    '422' => $reply(['examples' => ['none' => ['summary' => 'no value'], 'first' => ['value' => 'A text']]]),
                    '500' => $reply([]),
                ]],
            ]],
            'components' => ['examples' => ['Taken' => ['summary' => 'A taken name', 'value' => ['detail' => 'User already exists']]]],
        ]));
        $responses = $d->operations[0]->responses;

        self::assertSame(['detail' => 'User not found'], $responses[404]->schema['example'] ?? null, 'the media type\'s example');
        self::assertSame(['detail' => 'User already exists'], $responses[409]->schema['example'] ?? null, 'the first of its examples, a ref followed');
        self::assertSame(['detail' => 'Its own'], $responses[410]->schema['example'] ?? null, 'the schema\'s own example kept');
        self::assertSame('A text', $responses[422]->schema['example'] ?? null, 'the first entry that has a value');
        self::assertArrayNotHasKey('example', $responses[500]->schema ?? []);

        $swagger = ApiDescription::read(self::json([
            'swagger' => '2.0',
            'info' => ['title' => 't', 'version' => '1'],
            'produces' => ['application/json'],
            'paths' => ['/users/{name}' => ['get' => ['responses' => [
                '404' => ['description' => 'Not found', 'schema' => $error, 'examples' => ['text/plain' => 'not found', 'application/json' => ['detail' => 'User not found']]],
                '409' => ['description' => 'Taken', 'schema' => $error + ['example' => ['detail' => 'Its own']], 'examples' => ['application/json' => ['detail' => 'Ignored']]],
            ]]]],
        ]));
        $responses = $swagger->operations[0]->responses;
        self::assertSame(['detail' => 'User not found'], $responses[404]->schema['example'] ?? null, 'Swagger\'s example of the JSON type');
        self::assertSame(['detail' => 'Its own'], $responses[409]->schema['example'] ?? null);
    }

    public function testABodyTakesTheFirstJsonThenFormThenMultipartThenOther(): void
    {
        $pick = static function (array $types): ?string {
            $content = [];
            foreach ($types as $type) {
                $content[$type] = ['schema' => ['type' => 'object']];
            }
            $d = ApiDescription::read(self::json(['openapi' => '3.0.0', 'info' => [], 'paths' => ['/x' => ['post' => ['requestBody' => ['content' => $content], 'responses' => []]]]]));

            return $d->operations[0]->body?->mediaType;
        };

        self::assertSame('application/vnd.api+json', $pick(['multipart/form-data', 'application/x-www-form-urlencoded', 'application/vnd.api+json']));
        self::assertSame('application/x-www-form-urlencoded', $pick(['multipart/form-data', 'application/x-www-form-urlencoded']));
        self::assertSame('multipart/form-data', $pick(['text/plain', 'multipart/form-data']));
        self::assertSame('text/plain', $pick(['text/plain', 'application/xml']));
        self::assertNull($pick([]), 'a body with no content is none');
    }

    public function testASwagger20DescriptionIsBroughtToTheOpenApi3Shape(): void
    {
        $d = ApiDescription::read(self::json([
            'swagger' => '2.0',
            'info' => ['title' => 'Old panel', 'version' => '1.0'],
            'host' => 'panel.example:8443',
            'basePath' => '/api/',
            'schemes' => ['http', 'https', 'ws'],
            'consumes' => ['application/json'],
            'produces' => ['application/json'],
            'securityDefinitions' => [
                'basic' => ['type' => 'basic'],
                'token' => ['type' => 'apiKey', 'name' => 'Authorization', 'in' => 'header', 'description' => 'Bearer token'],
                'login' => ['type' => 'oauth2', 'flow' => 'password', 'tokenUrl' => '/api/admin/token', 'scopes' => ['admin' => 'All']],
                'odd' => ['type' => 'other'],
            ],
            'security' => [['token' => []]],
            'parameters' => ['Name' => ['name' => 'username', 'in' => 'path', 'required' => true, 'type' => 'string', 'maxLength' => 32]],
            'responses' => ['Gone' => ['description' => 'Not found', 'schema' => ['$ref' => '#/definitions/Error']]],
            'paths' => [
                '/user/{username}' => [
                    'parameters' => [['$ref' => '#/parameters/Name']],
                    'get' => ['responses' => ['200' => ['description' => 'The user', 'schema' => ['$ref' => '#/definitions/User']], '404' => ['$ref' => '#/responses/Gone']]],
                    'put' => ['parameters' => [['name' => 'body', 'in' => 'body', 'required' => true, 'schema' => ['$ref' => '#/definitions/User']]], 'responses' => ['200' => ['description' => 'ok']]],
                ],
                '/user' => ['post' => [
                    'consumes' => ['application/x-www-form-urlencoded'],
                    'produces' => ['text/plain', 'application/xml'],
                    'parameters' => [
                        ['name' => 'username', 'in' => 'formData', 'required' => true, 'type' => 'string', 'description' => 'The name'],
                        ['name' => 'days', 'in' => 'formData', 'type' => 'integer', 'x-nullable' => true],
                        ['name' => 'tags', 'in' => 'query', 'type' => 'array', 'items' => ['type' => 'string'], 'collectionFormat' => 'csv'],
                    ],
                    'responses' => ['200' => ['description' => 'ok', 'schema' => ['type' => 'string']]],
                ]],
                '/upload' => ['post' => [
                    'parameters' => [['name' => 'file', 'in' => 'formData', 'type' => 'file'], ['name' => 'note', 'in' => 'formData', 'type' => 'string']],
                    'responses' => [],
                ]],
                '/import' => ['post' => [
                    'consumes' => ['multipart/form-data'],
                    'parameters' => [['name' => 'note', 'in' => 'formData', 'type' => 'string']],
                    'responses' => [],
                ]],
            ],
            'definitions' => [
                'User' => ['type' => 'object', 'properties' => ['username' => ['type' => 'string'], 'avatar' => ['type' => 'file']]],
                'Error' => ['type' => 'object', 'properties' => ['detail' => ['type' => 'string']]],
            ],
        ]));
        [$get, $put, $form, $upload, $import] = $d->operations;

        self::assertSame('Swagger 2.0', $d->standard);
        self::assertSame(['https://panel.example:8443/api', 'http://panel.example:8443/api'], $d->servers, 'https first; ws is no server');
        self::assertSame([
            'basic' => ['type' => 'http', 'scheme' => 'basic'],
            'token' => ['type' => 'apiKey', 'name' => 'Authorization', 'in' => 'header', 'description' => 'Bearer token'],
            'login' => ['type' => 'oauth2', 'flows' => ['password' => ['tokenUrl' => '/api/admin/token', 'scopes' => ['admin' => 'All']]]],
        ], $d->securitySchemes);
        self::assertSame([['token' => []]], $d->security);

        self::assertSame(['username', 'path', true, ['type' => 'string', 'maxLength' => 32]], [$get->parameters[0]->name, $get->parameters[0]->in, $get->parameters[0]->required, $get->parameters[0]->schema]);
        self::assertSame('application/json', $get->responses[200]->mediaType);
        self::assertSame('#/definitions/User', $get->responses[200]->schema['x-ref'] ?? null);
        self::assertSame(['type' => 'string', 'format' => 'binary'], $get->responses[200]->schema['properties']['avatar'] ?? null, 'a file is a binary string');
        self::assertSame('#/definitions/Error', $get->responses[404]->schema['x-ref'] ?? null);

        self::assertNotNull($put->body);
        self::assertSame(['application/json', true, '#/definitions/User'], [$put->body->mediaType, $put->body->required, $put->body->schema['x-ref'] ?? null]);
        self::assertSame([null, null], [$put->responses[200]->mediaType, $put->responses[200]->schema]);

        self::assertNotNull($form->body);
        self::assertSame('application/x-www-form-urlencoded', $form->body->mediaType);
        self::assertSame(['type' => 'object', 'properties' => [
            'username' => ['description' => 'The name', 'type' => 'string'],
            'days' => ['type' => 'integer', 'x-nullable' => true, 'nullable' => true],
        ], 'required' => ['username']], $form->body->schema);
        self::assertTrue($form->body->required);
        self::assertSame([['tags', 'query', ['type' => 'array', 'items' => ['type' => 'string']]]], array_map(static fn($p): array => [$p->name, $p->in, $p->schema], $form->parameters));
        self::assertSame(['text/plain', ['type' => 'string']], [$form->responses[200]->mediaType, $form->responses[200]->schema], "the operation's own produces");

        self::assertSame('multipart/form-data', $upload->body?->mediaType, 'a file makes it multipart');
        self::assertSame(['type' => 'string', 'format' => 'binary'], $upload->body?->schema['properties']['file'] ?? null);
        self::assertSame('multipart/form-data', $import->body?->mediaType, 'consumes says multipart');
    }

    public function testSwaggerServersWithoutSchemesOrHost(): void
    {
        $servers = static fn(array $more): array => ApiDescription::read(self::json(['swagger' => '2.0', 'info' => [], 'paths' => ['/x' => ['get' => ['responses' => []]]]] + $more))->servers;

        self::assertSame(['//panel.example/v1'], $servers(['host' => 'panel.example', 'basePath' => '/v1']), 'no schemes: the scheme the description came by');
        self::assertSame(['https://panel.example'], $servers(['host' => 'panel.example', 'basePath' => '/', 'schemes' => ['https']]));
        self::assertSame(['/v1'], $servers(['basePath' => '/v1']), 'no host: the base path alone');
        self::assertSame([], $servers([]));
    }

    public function testAServersVariablesAreFilledInOnceAndNeverMultiply(): void
    {
        $servers = static fn(array $servers): array => ApiDescription::read(self::json(['openapi' => '3.0.3', 'paths' => ['/x' => ['get' => ['responses' => []]]], 'servers' => $servers]))->servers;
        $doubling = [];
        for ($i = 0; $i < 60; $i++) {
            $doubling["v{$i}"] = ['default' => sprintf('{v%1$d}{v%1$d}', $i + 1)];
        }

        self::assertSame(['{v1}{v1}'], $servers([['url' => '{v0}', 'variables' => $doubling]]), 'a default that names variables is not filled in again');
        self::assertSame(['/v1'], $servers([
            ['url' => str_repeat('{a}', 500), 'variables' => ['a' => ['default' => str_repeat('b', 1000)]]],
            ['url' => '/' . str_repeat('c', 5000)],
            ['url' => '/v1'],
        ]), 'one too long to be an address is left out');
    }

    public function testAnUnquotedYamlSwaggerVersionAndInfoVersionAreRead(): void
    {
        $d = ApiDescription::read("swagger: 2.0\ninfo:\n  title: t\n  version: 1.0\npaths:\n  /x:\n    get:\n      responses: {}\n");

        self::assertSame(['Swagger 2.0', '1.0'], [$d->standard, $d->version]);
        self::assertSame('OpenAPI 3.0', ApiDescription::read("openapi: 3.0\ninfo: {}\npaths: {/x: {get: {responses: {}}}}\n")->standard);
    }

    public function testAByteOrderMarkIsTakenOff(): void
    {
        $json = self::json(self::users());
        $yaml = "openapi: 3.0.3\ninfo: {title: Users API}\npaths: {/x: {get: {responses: {}}}}\n";

        self::assertSame('Users API', ApiDescription::read("\xEF\xBB\xBF" . $json)->title);
        self::assertSame('Users API', ApiDescription::read("\xEF\xBB\xBF" . $yaml)->title);
        self::assertSame('Users API', ApiDescription::read("\xFF\xFE" . mb_convert_encoding($json, 'UTF-16LE', 'UTF-8'))->title);
        self::assertSame('Users API', ApiDescription::read("\xFE\xFF" . mb_convert_encoding($yaml, 'UTF-16BE', 'UTF-8'))->title);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusals(): iterable
    {
        $paths = ['/x' => ['get' => ['responses' => []]]];

        yield 'empty' => [" \n\t", DescriptionText::EMPTY];
        yield 'not UTF-8' => ["openapi: 3.0.0\ninfo: {title: \xC3\x28}\n", DescriptionText::NOT_UTF8];
        yield 'broken JSON' => ['{"openapi": "3.0.0", "paths": {', DescriptionText::BAD_JSON];
        yield 'broken YAML' => ["openapi: 3.0.0\npaths:\n  /x:\n    get: [a\n  b: c\n", sprintf(DescriptionText::BAD_YAML_AT, Persian::digits(4))];
        yield 'a JSON list' => ['[{"openapi": "3.0.0"}]', DescriptionReader::NOT_A_DESCRIPTION];
        yield 'a YAML word' => ['hello', DescriptionReader::NOT_A_DESCRIPTION];
        yield 'neither openapi nor swagger' => [self::json(['info' => [], 'paths' => $paths]), DescriptionReader::NOT_A_DESCRIPTION];
        yield 'OpenAPI 3.2' => [self::json(['openapi' => '3.2.0', 'paths' => $paths]), sprintf(DescriptionReader::VERSION, "\u{2068}OpenAPI 3.2.0\u{2069}")];
        yield 'OpenAPI 2.0' => [self::json(['openapi' => '2.0', 'paths' => $paths]), sprintf(DescriptionReader::VERSION, "\u{2068}OpenAPI 2.0\u{2069}")];
        yield 'Swagger 1.2' => [self::json(['swagger' => '1.2', 'paths' => $paths]), sprintf(DescriptionReader::VERSION, "\u{2068}Swagger 1.2\u{2069}")];
        yield 'no paths' => [self::json(['openapi' => '3.0.3', 'info' => []]), DescriptionReader::NO_PATHS];
        yield 'empty paths' => [self::json(['openapi' => '3.1.0', 'paths' => (object) []]), DescriptionReader::NO_PATHS];
        yield 'only left-out methods' => [self::json(['openapi' => '3.0.3', 'paths' => ['/x' => ['head' => ['responses' => []], 'options' => ['responses' => []]]]]), DescriptionReader::NO_PATHS];
        yield 'a PHP object in YAML' => ["openapi: 3.0.0\ninfo: !php/object 'O:8:\"stdClass\":0:{}'\npaths: {/x: {get: {responses: {}}}}\n", sprintf(DescriptionText::BAD_YAML_AT, Persian::digits(2))];
        yield 'a PHP constant in YAML' => ["openapi: 3.0.0\ninfo: {title: !php/const PHP_VERSION}\npaths: {/x: {get: {responses: {}}}}\n", sprintf(DescriptionText::BAD_YAML_AT, Persian::digits(2))];
        yield 'a custom YAML tag' => ["openapi: 3.0.0\ninfo: !mine {title: x}\npaths: {/x: {get: {responses: {}}}}\n", sprintf(DescriptionText::BAD_YAML_AT, Persian::digits(2))];
    }

    #[DataProvider('refusals')]
    public function testWhatIsNoDescriptionIsRefusedInOneLine(string $text, string $message): void
    {
        try {
            ApiDescription::read($text);
            self::fail('read');
        } catch (DescriptionRefused $e) {
            self::assertSame($message, $e->getMessage());
            self::assertStringNotContainsString("\n", $e->getMessage());
        }
    }

    public function testATextPastTwoMegabytesIsRefusedBeforeParsing(): void
    {
        $tooBig = sprintf(DescriptionText::TOO_BIG, Persian::digits(2));
        $yaml = "openapi: 3.0.0\ninfo: {title: t}\npaths: {/x: {get: {responses: {}}}}\nx-pad: \"%s\"\n";

        self::assertRefused($tooBig, '{"openapi": "3.0.0", "x": "' . str_repeat('a', ApiDescription::MOST_BYTES) . '"}', 'as received');
        $utf16 = "\xFF\xFE" . mb_convert_encoding(sprintf($yaml, str_repeat('漢', 700_000)), 'UTF-16LE', 'UTF-8');
        self::assertLessThan(ApiDescription::MOST_BYTES, strlen($utf16));
        self::assertRefused($tooBig, $utf16, 'UTF-16 that makes more than 2 MiB of UTF-8');
        self::assertSame('t', ApiDescription::read("\xFF\xFE" . mb_convert_encoding(sprintf($yaml, str_repeat('a', 900_000)), 'UTF-16LE', 'UTF-8'))->title, 'UTF-16 past 1 MiB whose UTF-8 is within the cap');
    }

    public function testNanAndInfinityAreNoTextAndNoWarning(): void
    {
        $d = ApiDescription::read(self::yamlOperation(<<<'YAML'
            type: object
            properties:
              a: {type: number, example: .nan, enum: [.inf, -.inf, 1.5], default: .NaN}
            YAML));
        $yaml = str_replace("info: {title: t, version: '1'}", 'info: {title: .inf, version: .nan}', self::yamlOperation('type: string'));

        self::assertSame(['type' => 'number', 'example' => null, 'enum' => [null, null, 1.5], 'default' => null], self::answer($d)['properties']['a'] ?? null);
        self::assertSame(['', ''], [ApiDescription::read($yaml)->title, ApiDescription::read($yaml)->version]);
        self::assertNotFalse(json_encode(self::model($d)), 'what is read can be sent as JSON');
    }

    public function testAYamlAliasBombIsRefusedByTheNodesWalked(): void
    {
        $yaml = "openapi: 3.0.0\ninfo: {title: x, version: '1'}\nx-a: &a [x, x, x, x, x, x, x, x, x, x]\n";
        $previous = 'a';
        foreach (range('b', 'j') as $name) {
            $yaml .= "x-{$name}: &{$name} [" . implode(', ', array_fill(0, 10, '*' . $previous)) . "]\n";
            $previous = $name;
        }
        $yaml .= "paths:\n  /x:\n    get:\n      responses:\n        '200':\n          description: ok\n          content:\n            application/json:\n              schema:\n                type: object\n                example: *j\n";

        // Real time: a tenth of a second, against five for the slowest of machines.
        $started = microtime(true);
        try {
            ApiDescription::read($yaml);
            self::fail('read');
        } catch (DescriptionRefused $e) {
            self::assertSame(DescriptionDocument::TOO_MANY_NODES, $e->getMessage());
        }
        self::assertLessThan(5.0, microtime(true) - $started);

        $unused = str_replace('example: *j', 'example: *b', $yaml);
        self::assertCount(1, ApiDescription::read($unused)->operations, 'a bomb never walked costs nothing');
    }

    public function testRefsThatMultiplyAreRefusedByTheNodesWalkedAndWithinMemory(): void
    {
        $fanOut = [];
        $clique = [];
        for ($i = 0; $i < 14; $i++) {
            $out = [];
            $all = [];
            for ($p = 0; $p < 14; $p++) {
                $out['p' . $p] = $i === 13 ? ['type' => 'string'] : ['$ref' => '#/components/schemas/S' . ($i + 1)];
                $all['p' . $p] = ['$ref' => '#/components/schemas/S' . $p];
            }
            $fanOut['S' . $i] = ['type' => 'object', 'properties' => $out];
            $clique['S' . $i] = ['type' => 'object', 'properties' => $all];
        }

        foreach (['each ref worked out once, counted at every use' => $fanOut, 'cycles everywhere, nothing shared' => $clique] as $case => $schemas) {
            memory_reset_peak_usage();
            $before = memory_get_usage();
            try {
                ApiDescription::read(self::json(self::withSchemas(['$ref' => '#/components/schemas/S0'], $schemas)));
                self::fail($case);
            } catch (DescriptionRefused $e) {
                self::assertSame(DescriptionDocument::TOO_MANY_NODES, $e->getMessage(), $case);
            }
            self::assertLessThan(48 * 1_048_576, memory_get_peak_usage() - $before, $case);
        }
    }

    public function testSchemasDeeperThanTheCapAreRefused(): void
    {
        $nested = static function (int $levels): array {
            $schema = ['type' => 'string'];
            for ($i = 1; $i < $levels; $i++) {
                $schema = ['type' => 'object', 'properties' => ['a' => $schema]];
            }

            return $schema;
        };
        $deep = sprintf(DescriptionDocument::TOO_DEEP, Persian::digits(ApiDescription::MOST_DEPTH));

        self::assertCount(1, ApiDescription::read(self::json(self::withSchemas($nested(ApiDescription::MOST_DEPTH), [])))->operations);
        self::assertRefused($deep, self::json(self::withSchemas($nested(ApiDescription::MOST_DEPTH + 2), [])));

        $chain = [];
        for ($i = 0; $i < ApiDescription::MOST_DEPTH + 2; $i++) {
            $chain['S' . $i] = ['$ref' => '#/components/schemas/S' . ($i + 1)];
        }
        $chain['S' . (ApiDescription::MOST_DEPTH + 2)] = ['type' => 'string'];
        self::assertRefused($deep, self::json(self::withSchemas(['$ref' => '#/components/schemas/S0'], $chain)), 'a chain of refs');

        $example = ['a' => 1];
        for ($i = 0; $i < ApiDescription::MOST_DEPTH + 2; $i++) {
            $example = [$example];
        }
        self::assertRefused($deep, self::json(self::withSchemas(['type' => 'array', 'example' => $example], [])), 'a nested example');
    }

    public function testDeepOrManyPartedTextIsRefusedBeforeParsing(): void
    {
        $blocks = '';
        for ($i = 0; $i < 300; $i++) {
            $blocks .= str_repeat(' ', $i) . "a:\n";
        }
        self::assertRefused(DescriptionText::TOO_HEAVY_YAML, "openapi: 3.0.0\npaths:\n" . $blocks, 'YAML nested past the parser');

        $deep = "openapi: 3.0.0\npaths: {/x: {get: {responses: {}}}}\nx:\n";
        for ($d = 1; $d < 20; $d++) {
            $deep .= str_repeat(' ', $d) . "k{$d}:\n";
        }
        for ($i = 0; $i < 20_000; $i++) {
            $deep .= str_repeat(' ', 20) . "v{$i}: xxxxxxxxxxxx\n";
        }
        self::assertLessThan(ApiDescription::MOST_BYTES / 2, strlen($deep));
        self::assertRefused(DescriptionText::TOO_HEAVY_YAML, $deep, 'many lines 20 blocks deep: the parser copies them at every level (65 MB)');
        $dashes = "openapi: 3.0.0\npaths: {/x: {get: {responses: {}}}}\nx:\n" . str_repeat('- ', 60) . "a:\n" . str_repeat(str_repeat(' ', 122) . "b: xxxxxxxxxxxx\n", 5000);
        self::assertRefused(DescriptionText::TOO_HEAVY_YAML, $dashes, 'compact nested sequences open a block a dash (110 MB)');

        self::assertRefused(DescriptionText::TOO_HEAVY, "openapi: 3.0.0\npaths: {}\nx:\n" . str_repeat("- a: 1\n", 100_000), 'YAML of many small maps');
        self::assertRefused(DescriptionText::TOO_HEAVY, '{"openapi": "3.0.0", "x": [' . rtrim(str_repeat('{"a":1},', 200_000), ',') . ']}', 'JSON of many small objects');
        self::assertRefused(DescriptionText::BAD_JSON, str_repeat('[', 600) . str_repeat(']', 600), 'JSON nested past its parser');
    }

    public function testALineOfAMegabyteAndALongRefCostNoMoreThanTheirSize(): void
    {
        $head = "openapi: 3.0.0\ninfo: {title: t}\n";
        $paths = "paths: {/x: {get: {responses: {}}}}\n";

        memory_reset_peak_usage();
        $before = memory_get_usage();
        self::assertRefused(DescriptionText::TOO_HEAVY_YAML, $head . "x:\n" . str_repeat('- ', 900_000) . "a\n" . $paths, 'a line of dashes');
        self::assertLessThan(16 * 1_048_576, memory_get_peak_usage() - $before, 'refused as it is counted');

        // Real time: a second or two, against half a minute for the slowest of machines.
        $started = microtime(true);
        self::assertSame('t', ApiDescription::read($head . 'x: [' . str_repeat("'a',", 400_000) . "]\n" . $paths)->title, 'a line of quoted texts');
        self::assertRefused(DescriptionText::BAD_JSON, '{"openapi": "3.0.0", "x": {' . str_repeat('"abcdefgh":"ijklmnop",', 80_000) . '}', 'a broken JSON on one line');

        $ref = '#' . str_repeat('/', 1_500_000);
        $aliased = "x-r: &r {\$ref: '{$ref}'}\nx-l: &l [" . implode(', ', array_fill(0, 50, '*r')) . "]\npaths:\n";
        for ($p = 0; $p < 60; $p++) {
            $aliased .= "  /p{$p}: {get: {parameters: *l, responses: {}}}\n";
        }
        self::assertCount(1, ApiDescription::read($head . $aliased)->notes, 'a ref of a megabyte, aliased 3,000 times');
        self::assertLessThan(30.0, microtime(true) - $started);

        $tag = '!' . str_repeat('t', 300);
        self::assertRefused(DescriptionText::MERGE_KEYS, $head . "x-x: &x {m: 1}\na: {k: {$tag} 's, <<: *x}\n" . $paths, 'a quote after more than is looked back at hides no merge key');
    }

    public function testYamlMergeKeysAreRefusedButAnchorsRead(): void
    {
        $keys = implode(', ', array_map(static fn(int $i): string => "k{$i}: 0", range(1, 2000)));
        $flow = "openapi: 3.0.0\ninfo: {title: t}\nx-a: &a {{$keys}}\nx-u:\n" . str_repeat("  - {<<: *a}\n", 3) . "paths: {/x: {get: {responses: {}}}}\n";
        $block = "openapi: 3.0.0\ninfo: &i\n  title: t\nx-b:\n  <<: *i\n  version: '1'\npaths: {/x: {get: {responses: {}}}}\n";

        self::assertRefused(DescriptionText::MERGE_KEYS, $flow, 'a merge in a flow map');
        self::assertRefused(DescriptionText::MERGE_KEYS, $block, 'a merge in a block map');

        $d = ApiDescription::read(<<<'YAML'
            openapi: 3.0.0
            info:
              title: t
              description: |
                A heredoc in C reads: cat <<: EOF
            x-quoted: {"<<": 1}
            paths:
              /a:
                get:
                  responses:
                    '200': &ok
                      description: ok
                      content:
                        application/json:
                          schema: {type: object, properties: {id: {type: integer}}}
              /b:
                get:
                  responses:
                    '200': *ok
            YAML);
        self::assertSame($d->operations[0]->responses[200]->schema, $d->operations[1]->responses[200]->schema, 'an alias is read; a quoted "<<" and one in a block of text are no merge');

        $head = "openapi: 3.0.0\ninfo: {title: t}\npaths: {/x: {get: {responses: {}}}}\nx-x: &x {m: 1}\n";
        $noMerge = [
            'a comment after a value' => "a: 1 # {<<: *x}\n",
            'a comment line' => "# <<: *x\na: 1\n",
            'an indented comment line' => "a:\n  # - <<: *x\n  b: 1\n",
            'a comment after a list item' => "a:\n  - 1 # - <<: *x\n",
            'a quoted text' => "a: 'x, <<: y'\n",
            'a comment after a quoted text holding #' => "a: \"s # t\" # {<<: *x}\n",
        ];
        foreach ($noMerge as $case => $yaml) {
            self::assertSame('t', ApiDescription::read($head . $yaml)->title, $case);
        }
        $merges = [
            'in a list item' => "a:\n  - <<: *x\n    b: 1\n",
            'in a flow list' => "a: [{<<: *x}]\n",
            'of a list' => "a:\n  <<: [*x]\n",
            'indented by a tab' => "a:\n\t<<: *x\n",
            'after a quoted text holding #' => "a: {k: \"s # t\", <<: *x}\n",
            'after an anchored quoted text' => "a: {k: &q 's # t', <<: *x}\n",
            "after a plain it's" => "a: {k: it's, <<: *x}\n",
            'after a quoted text over two lines' => "a: {k: \"foo\n  # bar\", <<: *x}\n",
            'after a single-quoted text over two lines' => "a:\n  k: 'foo\n    # bar'\n  <<: *x\n",
            'after a block of text' => "a:\n  d: |\n    # text\n  <<: *x\n",
        ];
        foreach ($merges as $case => $yaml) {
            self::assertRefused(DescriptionText::MERGE_KEYS, $head . $yaml, $case);
        }
    }

    /** Within the 128 aliased collections the YAML parser takes a file, each one costing nothing until copied. */
    public function testAliasedListsAndMapsAreCountedAtEveryUse(): void
    {
        $tags = "openapi: 3.0.0\ninfo: {title: t}\nx-t: &t [" . implode(', ', array_fill(0, 5000, 'a')) . "]\npaths:\n";
        $items = "openapi: 3.0.0\ninfo: {title: t}\nx-x: &x {" . implode(', ', array_map(static fn(int $i): string => "k{$i}: 0", range(1, 5000))) . "}\npaths:\n";
        $media = "swagger: '2.0'\ninfo: {title: t}\nconsumes: &c [" . implode(', ', array_fill(0, 5000, 'text/plain')) . "]\npaths:\n";
        for ($p = 0; $p < 100; $p++) {
            $tags .= $p < 60 ? "  /p{$p}: {get: {tags: *t, responses: {}}, post: {tags: *t, responses: {}}}\n" : '';
            $items .= "  /p{$p}: *x\n";
            $media .= "  /p{$p}: {post: {consumes: *c, parameters: [{name: a, in: formData, type: string}], responses: {}}}\n";
        }

        self::assertRefused(DescriptionDocument::TOO_MANY_NODES, $tags, 'a list of tags aliased into every operation');
        self::assertRefused(DescriptionDocument::TOO_MANY_NODES, $items, 'a wide map aliased as every path item');
        self::assertRefused(DescriptionDocument::TOO_MANY_NODES, $media, "Swagger's media types aliased into every operation");
    }

    public function testANearlyTwoMegabyteYamlDescriptionReadsWithinMemory(): void
    {
        $real = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/3x-ui-openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($real);
        $copy = Yaml::dump($real, 40, 2);
        $paths = [];
        for ($i = 0; $i < 9; $i++) {
            foreach ($real['paths'] as $path => $item) {
                $paths[$path . '/' . $i] = $item;
            }
        }
        $real['paths'] = $paths;
        $text = Yaml::dump($real, 40, 2);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $d = ApiDescription::read($text);

        self::assertGreaterThan(ApiDescription::MOST_BYTES - 400_000, strlen($text));
        self::assertLessThanOrEqual(ApiDescription::MOST_BYTES, strlen($text));
        self::assertGreaterThan(1500, count($d->operations));
        self::assertLessThan(64 * 1_048_576, memory_get_peak_usage() - $before);
        self::assertSame(self::model(ApiDescription::read(self::json(json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/3x-ui-openapi.json'), true)))), self::model(ApiDescription::read($copy)), 'the YAML form reads as the JSON one');
    }

    public function testOperationsPastTheCapAreRefused(): void
    {
        $paths = static function (int $count): array {
            $paths = [];
            for ($i = 0; $i < $count; $i++) {
                $paths['/p' . $i] = ['get' => ['responses' => []]];
            }

            return $paths;
        };

        self::assertCount(ApiDescription::MOST_OPERATIONS, ApiDescription::read(self::json(['openapi' => '3.0.3', 'paths' => $paths(ApiDescription::MOST_OPERATIONS)]))->operations);
        self::assertRefused(
            sprintf(DescriptionReader::TOO_MANY_OPERATIONS, Persian::digits(ApiDescription::MOST_OPERATIONS)),
            self::json(['openapi' => '3.0.3', 'paths' => $paths(ApiDescription::MOST_OPERATIONS + 1)]),
        );
    }

    /** A stranger's file may write anything anywhere: a part of the wrong type is left out, the rest of the description read. */
    public function testPartsOfTheWrongTypeAreLeftOutAndTheRestRead(): void
    {
        $d = ApiDescription::read(self::json([
            'openapi' => '3.0.3',
            'info' => ['title' => ['a', 'list'], 'version' => ['a' => 'map']],
            'servers' => ['https://panel.example', ['url' => 7], ['url' => '/v1', 'variables' => 'none'], ['url' => '/{v}', 'variables' => ['v' => 'text']]],
            'security' => ['bearer', ['bearer' => 'admin']],
            'paths' => [
                '/words' => 'no path item',
                '/number' => 5,
                '/x' => [
                    'get' => 'no operation',
                    'put' => null,
                    'parameters' => 'none',
                    'post' => [
                        'operationId' => 12, 'summary' => ['x'], 'description' => false, 'tags' => 'users', 'deprecated' => 'yes', 'security' => 'none',
                        'parameters' => ['q', 5, ['name' => ['q'], 'in' => 'query'], ['name' => 'q', 'in' => 7], ['name' => 'page', 'in' => 'query', 'required' => 'true', 'schema' => 'integer'], ['name' => 'size', 'in' => 'query', 'content' => 'none']],
                        'requestBody' => ['required' => 1, 'content' => ['application/json' => 'none']],
                        'responses' => ['200' => 'ok', '201' => ['description' => 5, 'content' => 'none'], '202' => ['content' => ['application/json' => ['schema' => [
                            'type' => 7, 'required' => 'username', 'properties' => ['a' => 5, 'b' => ['type' => ['object', 5], 'properties' => 'none', 'items' => 'none', 'enum' => 'none'], 'c' => null], 'allOf' => 'none', 'anyOf' => 5,
                        ], 'examples' => ['one' => 'none']]]]],
                    ],
                ],
            ],
            'components' => ['securitySchemes' => ['bearer' => 'http', 'key' => ['type' => ['apiKey']]], 'schemas' => 'none'],
        ]));

        self::assertSame(['', ''], [$d->title, $d->version]);
        self::assertSame(['/v1', '/{v}'], $d->servers);
        self::assertSame([['bearer' => []]], $d->security);
        self::assertSame(['key' => ['type' => ['apiKey']]], $d->securitySchemes);
        self::assertCount(1, $d->operations);
        [$post] = $d->operations;
        self::assertSame(['POST', '/x', null, '', 'false', [], false, null], [$post->method, $post->path, $post->operationId, $post->summary, $post->description, $post->tags, $post->deprecated, $post->security]);
        self::assertSame([['page', false, []], ['size', false, []]], array_map(static fn($p): array => [$p->name, $p->required, $p->schema], $post->parameters));
        self::assertSame(['application/json', [], false], [$post->body?->mediaType, $post->body?->schema, $post->body?->required]);
        self::assertSame([201, 202], array_keys($post->responses));
        self::assertSame(['5', null], [$post->responses[201]->description, $post->responses[201]->schema]);
        self::assertSame(['properties' => ['a' => [], 'b' => ['type' => 'object', 'properties' => [], 'items' => [], 'enum' => 'none'], 'c' => []], 'anyOf' => []], $post->responses[202]->schema);
        self::assertCount(3, $d->notes, 'the two paths that are none, and once the parameters without a name or a place');
    }

    public function testTheRootMayBeNoPartOfTheWrongTypeEither(): void
    {
        foreach (['a list' => [['get' => []]], 'words' => 'none', 'a number' => 5, 'items that are none' => ['/x' => 'none', '/y' => ['get' => 'none']]] as $case => $paths) {
            self::assertRefused(DescriptionReader::NO_PATHS, self::json(['openapi' => '3.0.3', 'paths' => $paths]), "paths: {$case}");
        }
        foreach ([['3.0.3'], null, true, '3.0.3; DROP'] as $version) {
            try {
                ApiDescription::read(self::json(['openapi' => $version, 'paths' => ['/x' => ['get' => []]]]));
                self::fail('read: ' . json_encode($version));
            } catch (DescriptionRefused $e) {
                self::assertStringStartsWith('نسخه ', $e->getMessage());
            }
        }
    }

    /** Every place a ref may stand holds against one that names itself, the whole file, or what a ref cannot be. */
    public function testARefToItselfOrToTheWholeFileIsCut(): void
    {
        $d = ApiDescription::read(self::json([
            'openapi' => '3.0.3',
            'info' => ['title' => 't'],
            'paths' => [
                '/loop' => ['$ref' => '#/paths/~1loop'],
                '/x' => ['get' => [
                    'parameters' => [['$ref' => '#/components/parameters/A']],
                    'requestBody' => ['$ref' => '#/components/requestBodies/Self'],
                    'responses' => ['200' => ['$ref' => '#/components/responses/Self'], '201' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => '#']]]]],
                ]],
            ],
            'components' => [
                'parameters' => ['A' => ['$ref' => '#/components/parameters/B'], 'B' => ['$ref' => '#/components/parameters/A']],
                'requestBodies' => ['Self' => ['$ref' => '#/components/requestBodies/Self']],
                'responses' => ['Self' => ['$ref' => '#/components/responses/Self']],
                'securitySchemes' => ['self' => ['$ref' => '#/components/securitySchemes/self']],
            ],
        ]));

        self::assertCount(1, $d->operations);
        [$get] = $d->operations;
        self::assertSame([[], null, [201], []], [$get->parameters, $get->body, array_keys($get->responses), $d->securitySchemes]);
        self::assertSame('#', $get->responses[201]->schema['x-ref'] ?? null, 'the whole file, read as a schema once');
        self::assertCount(5, $d->notes, 'each loop named once');
    }

    public function testNotesAreCapped(): void
    {
        $properties = [];
        for ($i = 0; $i < 30; $i++) {
            $properties['p' . $i] = ['$ref' => "other.yaml#/S{$i}"];
        }
        $notes = ApiDescription::read(self::json(self::withSchemas(['type' => 'object', 'properties' => $properties], [])))->notes;

        self::assertCount(21, $notes);
        self::assertSame(sprintf('و %s مورد دیگر.', Persian::digits(10)), $notes[20]);
    }

    public function testANearlyTwoMegabyteDescriptionReadsWithinMemory(): void
    {
        $real = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/3x-ui-openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($real);
        $perCopy = (int) array_sum(array_map(static fn(array $item): int => count(array_intersect_key($item, array_flip(['get', 'post', 'put', 'patch', 'delete']))), $real['paths']));
        $paths = [];
        for ($copy = 0; ($copy + 1) * $perCopy <= ApiDescription::MOST_OPERATIONS && strlen(self::json(['paths' => $paths])) < ApiDescription::MOST_BYTES - 400_000; $copy++) {
            foreach ($real['paths'] as $path => $item) {
                $paths[$path . '/' . $copy] = $item;
            }
        }
        $real['paths'] = $paths;
        $text = self::json($real);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $d = ApiDescription::read($text);

        self::assertLessThanOrEqual(ApiDescription::MOST_BYTES, strlen($text));
        self::assertGreaterThan(1000, count($d->operations));
        self::assertLessThan(64 * 1_048_576, memory_get_peak_usage() - $before);
    }

    /** @return iterable<string, array{string}> */
    public static function realDescriptions(): iterable
    {
        foreach (glob(dirname(__DIR__, 4) . '/Fixtures/*-openapi.json') ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    #[DataProvider('realDescriptions')]
    public function testEveryRealPanelsDescriptionReads(string $file): void
    {
        $d = ApiDescription::read((string) file_get_contents($file));

        self::assertStringStartsWith('OpenAPI 3.', $d->standard);
        self::assertNotSame('', $d->title);
        self::assertNotSame([], $d->operations);
        self::assertSame([], $d->notes, 'no ref of a real description is lost');
        foreach ($d->operations as $operation) {
            self::assertContains($operation->method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);
            self::assertStringNotContainsString('"allOf"', (string) json_encode(self::model($operation)));
            self::assertStringNotContainsString('"$ref"', (string) json_encode(self::model($operation)));
        }
    }

    /**
     * A users API in OpenAPI 3.0 — its YAML twin is in testTheSameDescriptionInYamlGivesTheSameModel.
     *
     * @return array<string, mixed>
     */
    private static function users(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Users API', 'version' => '2.1.0'],
            'servers' => [['url' => 'https://{host}/api/v1', 'variables' => ['host' => ['default' => 'panel.example']]], ['url' => '/relative']],
            'security' => [['bearer' => []], ['key' => []]],
            'paths' => [
                '/users/{username}' => [
                    'parameters' => [['name' => 'username', 'in' => 'path', 'required' => true, 'description' => 'The name', 'schema' => ['type' => 'string', 'maxLength' => 32]]],
                    'GET' => [
                        'operationId' => 'getUser',
                        'summary' => 'Read a user',
                        'description' => 'By name.',
                        'tags' => ['users'],
                        'parameters' => [['name' => 'verbose', 'in' => 'query', 'schema' => ['type' => 'boolean']]],
                        'responses' => [
                            '200' => ['description' => 'The user', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/User']]]],
                            '4XX' => ['description' => 'Refused', 'content' => ['text/plain' => ['schema' => ['type' => 'string']]]],
                            'default' => ['description' => 'Anything else'],
                        ],
                    ],
                    'head' => ['responses' => ['200' => ['description' => 'ok']]],
                    'delete' => ['deprecated' => true, 'security' => [['bearer' => ['admin']]], 'responses' => ['204' => ['description' => 'Gone']]],
                ],
                '/users' => ['post' => [
                    'requestBody' => ['required' => true, 'content' => [
                        'multipart/form-data' => ['schema' => ['type' => 'object']],
                        'application/json' => ['schema' => ['type' => 'object', 'required' => ['username'], 'properties' => [
                            'username' => ['type' => 'string'],
                            'expire' => ['type' => 'string', 'example' => '2026-12-20 00:00:00'],
                        ]]],
                    ]],
                    'responses' => ['201' => ['description' => 'Made']],
                ]],
                '/status' => [
                    'options' => ['responses' => ['200' => ['description' => 'ok']]],
                    'get' => ['security' => [], 'responses' => ['200' => ['description' => 'ok']]],
                ],
            ],
            'components' => [
                'securitySchemes' => [
                    'bearer' => ['type' => 'http', 'scheme' => 'Bearer', 'bearerFormat' => 'JWT'],
                    'key' => ['type' => 'apiKey', 'name' => 'X-Api-Key', 'in' => 'header'],
                ],
                'schemas' => ['User' => ['type' => 'object', 'description' => "A user, made on\n2026-12-20\n", 'properties' => [
                    'username' => ['type' => 'string'],
                    'used_traffic' => ['type' => 'integer', 'format' => 'int64'],
                ]]],
            ],
        ];
    }

    /**
     * A description of one GET /x answering `$schema`, with `$schemas` as its components.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $schemas
     * @return array<string, mixed>
     */
    private static function withSchemas(array $schema, array $schemas): array
    {
        return ['openapi' => '3.0.3', 'info' => ['title' => 't', 'version' => '1'], 'paths' => ['/x' => ['get' => self::answering($schema)]], 'components' => ['schemas' => $schemas]];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function answering(array $schema): array
    {
        return ['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $schema]]]]];
    }

    /** A YAML description of one GET /x answering the schema written in `$schema`. */
    private static function yamlOperation(string $schema): string
    {
        $indented = preg_replace('/^/m', str_repeat(' ', 16), $schema);

        return "openapi: 3.0.3\ninfo: {title: t, version: '1'}\npaths:\n  /x:\n    get:\n      responses:\n        '200':\n          description: ok\n          content:\n            application/json:\n              schema:\n{$indented}\n";
    }

    /** @return array<mixed> the schema GET /x answers 200 with */
    private static function answer(ApiDescription $d): array
    {
        return $d->operations[0]->responses[200]->schema ?? [];
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** The model as plain arrays, to compare two readings whole. */
    private static function model(mixed $value): mixed
    {
        if (is_object($value)) {
            return array_map(self::model(...), get_object_vars($value));
        }

        return is_array($value) ? array_map(self::model(...), $value) : $value;
    }

    private static function assertRefused(string $message, string $text, string $case = ''): void
    {
        try {
            ApiDescription::read($text);
            self::fail('read: ' . $case);
        } catch (DescriptionRefused $e) {
            self::assertSame($message, $e->getMessage(), $case);
        }
    }
}
