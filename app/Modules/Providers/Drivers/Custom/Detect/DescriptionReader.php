<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Support\Persian;

/**
 * A decoded OpenAPI 3.0 / 3.1 or Swagger 2.0 document read into one ApiDescription in the OpenAPI 3.0 shape: Swagger's
 * host, basePath and schemes become servers, its body and form parameters a request body, its securityDefinitions
 * security schemes; path-level parameters are merged into each operation; HEAD, OPTIONS and TRACE are left out.
 */
final class DescriptionReader
{
    /** The methods read, the others left out with a note. */
    private const METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    private const LEFT_OUT_METHODS = ['head', 'options', 'trace'];

    /** Where a parameter may go, by standard. */
    private const PLACES = ['path', 'query', 'header', 'cookie'];

    /** A Swagger 2.0 parameter's own keywords that make its schema. */
    private const SWAGGER_SCHEMA = [
        'type', 'format', 'items', 'default', 'enum', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'minLength',
        'maxLength', 'pattern', 'minItems', 'maxItems', 'uniqueItems', 'multipleOf', 'x-nullable', 'x-example',
    ];

    /** The longest server url, or default of a variable in one, read. */
    private const LONGEST_URL = 2000;

    private const FORM = 'application/x-www-form-urlencoded';

    private const MULTIPART = 'multipart/form-data';

    private const JSON = 'application/json';

    public const NOT_A_DESCRIPTION = "این فایل توضیح \u{2068}API\u{2069} (\u{2068}OpenAPI\u{2069} یا \u{2068}Swagger\u{2069}) نیست.";

    public const VERSION = "نسخه %s خوانده نمی‌شود؛ فقط \u{2068}OpenAPI 3.0\u{2069} و \u{2068}OpenAPI 3.1\u{2069} و \u{2068}Swagger 2.0\u{2069} خوانده می‌شوند.";

    public const NO_PATHS = "در فایل توضیح \u{2068}API\u{2069} هیچ درخواستی (\u{2068}paths\u{2069}) نیست.";

    public const TOO_MANY_OPERATIONS = "فایل توضیح \u{2068}API\u{2069} بیش از %s درخواست دارد و خوانده نشد.";

    private readonly SchemaNormalizer $schemas;

    private readonly bool $swagger;

    /** @var list<string> Swagger's media types the operations take and give, unless one says its own */
    private readonly array $consumes;

    /** @var list<string> */
    private readonly array $produces;

    /** @param array<mixed> $root */
    private function __construct(private readonly DescriptionDocument $document, array $root)
    {
        $this->schemas = new SchemaNormalizer($document);
        $this->swagger = !array_key_exists('openapi', $root);
        $this->consumes = $this->strings($root['consumes'] ?? null);
        $this->produces = $this->strings($root['produces'] ?? null);
    }

    /**
     * The description a decoded document holds; DescriptionRefused when it is no OpenAPI 3.0/3.1 or Swagger 2.0, has no
     * operations, or breaks a cap.
     *
     * @param array<mixed> $root
     */
    public static function read(array $root): ApiDescription
    {
        $standard = self::standard($root);
        $document = new DescriptionDocument($root);
        $reader = new self($document, $root);

        $operations = $reader->operations($root['paths'] ?? null);
        $info = is_array($root['info'] ?? null) ? $root['info'] : [];

        return new ApiDescription(
            title: DescriptionDocument::text($info['title'] ?? ''),
            version: DescriptionDocument::text($info['version'] ?? ''),
            standard: $standard,
            servers: $reader->servers($root),
            operations: $operations,
            securitySchemes: $reader->securitySchemes($root),
            security: $reader->security($root['security'] ?? null),
            notes: $document->notes(),
        );
    }

    /**
     * 'OpenAPI 3.0.3', 'OpenAPI 3.1.0' or 'Swagger 2.0'; anything else refused.
     *
     * @param array<mixed> $root
     */
    private static function standard(array $root): string
    {
        if (array_key_exists('openapi', $root)) {
            $version = trim(DescriptionDocument::text($root['openapi']));
            if (preg_match('/^3\.[01](\.\d+)?([-+][0-9A-Za-z.-]+)?\z/', $version) !== 1) {
                throw new DescriptionRefused(sprintf(self::VERSION, Problems::latin('OpenAPI ' . $version)));
            }

            return 'OpenAPI ' . $version;
        }
        if (array_key_exists('swagger', $root)) {
            $version = trim(DescriptionDocument::text($root['swagger']));
            if ($version !== '2.0') {
                throw new DescriptionRefused(sprintf(self::VERSION, Problems::latin('Swagger ' . $version)));
            }

            return 'Swagger 2.0';
        }

        throw new DescriptionRefused(self::NOT_A_DESCRIPTION);
    }

    /**
     * Every operation of `paths`, counted before any is read (refused past MOST_OPERATIONS, or when there is none).
     *
     * @return list<Operation>
     */
    private function operations(mixed $paths): array
    {
        if (!is_array($paths) || $paths === [] || array_is_list($paths)) {
            throw new DescriptionRefused(self::NO_PATHS);
        }

        $items = [];
        $count = 0;
        $leftOut = 0;
        foreach ($paths as $path => $item) {
            $path = (string) $path;
            if (str_starts_with($path, 'x-')) {
                continue;
            }
            $this->document->walk();
            $resolved = $this->document->deref($item);
            if ($resolved === null) {
                if (!is_array($item) || !isset($item['$ref'])) {
                    $this->document->note(sprintf('مسیر %s خوانده نشد.', Problems::latin($path)));
                }

                continue;
            }
            foreach ($resolved as $method => $operation) {
                $method = strtolower((string) $method);
                if (in_array($method, self::METHODS, true) && is_array($operation)) {
                    $count++;
                } elseif (in_array($method, self::LEFT_OUT_METHODS, true)) {
                    $leftOut++;
                }
            }
            if ($count > ApiDescription::MOST_OPERATIONS) {
                throw new DescriptionRefused(sprintf(self::TOO_MANY_OPERATIONS, Persian::digits(ApiDescription::MOST_OPERATIONS)));
            }
            $this->document->walk(count($resolved));
            $items[] = [$path, $resolved];
        }
        if ($count === 0) {
            throw new DescriptionRefused(self::NO_PATHS);
        }
        if ($leftOut > 0) {
            $this->document->note(sprintf(
                '%s درخواست از نوع %s، %s یا %s کنار گذاشته شد؛ به کار ساختن دستورها نمی‌آیند.',
                Persian::digits($leftOut),
                Problems::latin('HEAD'),
                Problems::latin('OPTIONS'),
                Problems::latin('TRACE'),
            ));
        }

        $operations = [];
        foreach ($items as [$path, $item]) {
            $shared = $this->rawParameters($item['parameters'] ?? null, $path);
            foreach ($item as $method => $operation) {
                $method = strtolower((string) $method);
                if (in_array($method, self::METHODS, true) && is_array($operation)) {
                    $operations[] = $this->operation(strtoupper($method), $path, $operation, $shared);
                }
            }
        }

        return $operations;
    }

    /**
     * One operation, the path's parameters under its own (its own win by name and place).
     *
     * @param array<mixed> $operation
     * @param array<string, array<mixed>> $shared
     */
    private function operation(string $method, string $path, array $operation, array $shared): Operation
    {
        $this->document->walk(1 + count($shared));
        $raw = $shared;
        foreach ($this->rawParameters($operation['parameters'] ?? null, $path) as $key => $parameter) {
            $raw[$key] = $parameter;
        }

        $parameters = [];
        $swaggerBody = null;
        $form = [];
        foreach ($raw as $parameter) {
            $in = strtolower((string) $parameter['in']);
            if ($this->swagger && $in === 'body') {
                $swaggerBody = $parameter;
            } elseif ($this->swagger && $in === 'formdata') {
                $form[] = $parameter;
            } elseif (in_array($in, self::PLACES, true)) {
                $parameters[] = $this->parameter($parameter, $in);
            }
        }

        $body = $this->swagger
            ? $this->swaggerBody($swaggerBody, $form, $this->strings($operation['consumes'] ?? null) ?: $this->consumes)
            : $this->body($operation['requestBody'] ?? null);
        $operationId = $operation['operationId'] ?? null;

        return new Operation(
            method: $method,
            path: $path,
            operationId: is_string($operationId) && $operationId !== '' ? $operationId : null,
            summary: DescriptionDocument::text($operation['summary'] ?? ''),
            description: DescriptionDocument::text($operation['description'] ?? ''),
            tags: $this->strings($operation['tags'] ?? null),
            parameters: $parameters,
            body: $body,
            responses: $this->responses($operation['responses'] ?? null, $this->strings($operation['produces'] ?? null) ?: $this->produces),
            security: array_key_exists('security', $operation) && is_array($operation['security']) ? $this->security($operation['security']) : null,
            deprecated: ($operation['deprecated'] ?? false) === true,
        );
    }

    /**
     * Parameters with their refs followed, keyed by place and name (a header's name in any case); one with no name or
     * place left out with a note.
     *
     * @return array<string, array<mixed>>
     */
    private function rawParameters(mixed $list, string $path): array
    {
        $parameters = [];
        foreach (is_array($list) ? $list : [] as $parameter) {
            $resolved = $this->document->deref($parameter);
            if ($resolved === null) {
                continue;
            }
            $name = $resolved['name'] ?? null;
            $in = $resolved['in'] ?? null;
            if (!is_string($name) || $name === '' || !is_string($in) || $in === '') {
                $this->document->note(sprintf('پارامتری در %s که نام یا جایش معلوم نبود کنار گذاشته شد.', Problems::latin($path)));

                continue;
            }
            $this->document->walk(count($resolved));
            $in = strtolower($in);
            $parameters[$in . ':' . ($in === 'header' ? strtolower($name) : $name)] = $resolved;
        }

        return $parameters;
    }

    /** @param array<mixed> $parameter */
    private function parameter(array $parameter, string $in): Parameter
    {
        if ($this->swagger) {
            $schema = $this->schemas->schema(array_intersect_key($parameter, array_flip(self::SWAGGER_SCHEMA)));
        } elseif (array_key_exists('schema', $parameter)) {
            $schema = $this->schemas->schema($parameter['schema']);
        } else {
            $content = is_array($parameter['content'] ?? null) ? $parameter['content'] : [];
            $first = $content === [] ? null : $content[array_key_first($content)];
            $schema = $this->schemas->schema(is_array($first) ? ($first['schema'] ?? null) : null);
        }

        return new Parameter(
            name: (string) $parameter['name'],
            in: $in,
            required: $in === 'path' || ($parameter['required'] ?? false) === true,
            schema: $schema,
            description: DescriptionDocument::text($parameter['description'] ?? ''),
        );
    }

    /** An OpenAPI 3 request body: its first JSON, form, multipart or other content; null when it has none. */
    private function body(mixed $requestBody): ?Body
    {
        $requestBody = $this->document->deref($requestBody);
        $content = is_array($requestBody['content'] ?? null) ? $requestBody['content'] : [];
        $mediaType = $this->pick($this->keys($content), true);
        if ($requestBody === null || $mediaType === null) {
            return null;
        }
        $media = $content[$mediaType];

        return new Body(
            mediaType: $mediaType,
            schema: $this->schemas->schema(is_array($media) ? ($media['schema'] ?? null) : null),
            required: ($requestBody['required'] ?? false) === true,
        );
    }

    /**
     * A Swagger 2.0 body: its `in: body` parameter as JSON (or what `consumes` says), else its `in: formData` ones as a
     * form — multipart when one is a file or `consumes` says only multipart.
     *
     * @param array<mixed>|null $body
     * @param list<array<mixed>> $form
     * @param list<string> $consumes
     */
    private function swaggerBody(?array $body, array $form, array $consumes): ?Body
    {
        if ($body !== null) {
            return new Body(
                mediaType: $this->pick($consumes, false, true) ?? self::JSON,
                schema: $this->schemas->schema($body['schema'] ?? null),
                required: ($body['required'] ?? false) === true,
            );
        }
        if ($form === []) {
            return null;
        }

        $properties = [];
        $required = [];
        $file = false;
        foreach ($form as $parameter) {
            $name = (string) $parameter['name'];
            $file = $file || ($parameter['type'] ?? null) === 'file';
            $property = $this->schemas->schema(array_intersect_key($parameter, array_flip(self::SWAGGER_SCHEMA)));
            $description = DescriptionDocument::text($parameter['description'] ?? '');
            $properties[$name] = $description === '' ? $property : ['description' => $description] + $property;
            if (($parameter['required'] ?? false) === true) {
                $required[] = $name;
            }
        }
        $this->document->walk(count($consumes));
        $says = static fn(string $start): bool => array_filter($consumes, static fn(string $type): bool => str_starts_with(strtolower($type), $start)) !== [];
        $multipart = $file || ($says('multipart/') && !$says(self::FORM));
        $schema = ['type' => 'object', 'properties' => $properties];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return new Body($multipart ? self::MULTIPART : self::FORM, $schema, $required !== []);
    }

    /**
     * The described answers by status: OpenAPI 3's first JSON content (else its first), Swagger's schema with the first
     * JSON (else first) type it produces — each with the example its content gives (OpenAPI 3's `example`, else its first
     * `examples` entry's value; Swagger's `examples` of that type) as its schema's `example`, where the schema has none of
     * its own.
     *
     * @param list<string> $produces
     * @return array<int|string, Reply>
     */
    private function responses(mixed $responses, array $produces): array
    {
        $replies = [];
        foreach (is_array($responses) ? $responses : [] as $status => $response) {
            if (str_starts_with((string) $status, 'x-')) {
                continue;
            }
            $response = $this->document->deref($response);
            if ($response === null) {
                continue;
            }
            $this->document->walk();
            $description = DescriptionDocument::text($response['description'] ?? '');
            if ($this->swagger) {
                $hasSchema = array_key_exists('schema', $response);
                $examples = is_array($response['examples'] ?? null) ? $response['examples'] : [];
                $exampleType = $this->pick($this->keys($examples), false);
                $replies[$status] = new Reply(
                    description: $description,
                    mediaType: $hasSchema ? ($this->pick($produces, false) ?? self::JSON) : null,
                    schema: $hasSchema ? $this->exemplified($this->schemas->schema($response['schema']), $exampleType === null ? [] : ['example' => $examples[$exampleType]]) : null,
                );

                continue;
            }
            $content = is_array($response['content'] ?? null) ? $response['content'] : [];
            $mediaType = $this->pick($this->keys($content), false);
            $media = $mediaType === null ? null : $content[$mediaType];
            $replies[$status] = new Reply(
                description: $description,
                mediaType: $mediaType,
                schema: is_array($media) && array_key_exists('schema', $media) ? $this->exemplified($this->schemas->schema($media['schema']), $media) : null,
            );
        }

        return $replies;
    }

    /**
     * `$schema` with the example a content `$media` gives — its `example`, else the value of its first `examples` entry
     * (a ref to one followed) —, walked as any plain value is; the schema's own example, when it has one, kept.
     *
     * @param array<string, mixed> $schema
     * @param array<mixed> $media
     * @return array<string, mixed>
     */
    private function exemplified(array $schema, array $media): array
    {
        if (array_key_exists('example', $schema)) {
            return $schema;
        }
        $example = null;
        if (array_key_exists('example', $media)) {
            $example = $this->document->plain($media['example']);
        } else {
            foreach (is_array($media['examples'] ?? null) ? $media['examples'] : [] as $entry) {
                $entry = $this->document->deref($entry);
                if ($entry !== null && array_key_exists('value', $entry)) {
                    $example = $this->document->plain($entry['value']);

                    break;
                }
            }
        }

        return $example === null ? $schema : $schema + ['example' => $example];
    }

    /**
     * The servers' urls as written, each variable's default filled in — in one pass, so a default that names variables is
     * never filled in again and doubles nothing —, one past LONGEST_URL left out; Swagger's host and basePath under each
     * scheme it lists (https first), protocol-relative when it lists none, the basePath alone when there is no host.
     *
     * @param array<mixed> $root
     * @return list<string>
     */
    private function servers(array $root): array
    {
        if ($this->swagger) {
            $host = is_string($root['host'] ?? null) ? trim($root['host']) : '';
            $basePath = is_string($root['basePath'] ?? null) ? trim($root['basePath']) : '';
            if ($host === '') {
                return $basePath === '' ? [] : [$basePath];
            }
            $base = rtrim($basePath, '/');
            if ($base !== '' && !str_starts_with($base, '/')) {
                $base = '/' . $base;
            }
            $schemes = array_values(array_intersect(['https', 'http'], array_map('strtolower', $this->strings($root['schemes'] ?? null))));

            return $schemes === [] ? ['//' . $host . $base] : array_map(static fn(string $scheme): string => $scheme . '://' . $host . $base, $schemes);
        }

        $servers = [];
        foreach (is_array($root['servers'] ?? null) ? $root['servers'] : [] as $server) {
            $this->document->walk();
            $url = is_array($server) ? ($server['url'] ?? null) : null;
            if (!is_string($url) || trim($url) === '' || strlen($url) > self::LONGEST_URL) {
                continue;
            }
            $defaults = [];
            foreach (is_array($server['variables'] ?? null) ? $server['variables'] : [] as $name => $variable) {
                $this->document->walk();
                $default = is_array($variable) ? DescriptionDocument::text($variable['default'] ?? null) : '';
                if ($default !== '' && strlen($default) <= self::LONGEST_URL) {
                    $defaults['{' . $name . '}'] = $default;
                }
            }
            $url = strtr($url, $defaults);
            if (strlen($url) <= self::LONGEST_URL) {
                $servers[] = trim($url);
            }
        }

        return $servers;
    }

    /**
     * The security schemes in the OpenAPI 3 shape (an http scheme's name in lower case): Swagger's basic is http basic,
     * its apiKey the same, its oauth2 flow the matching OpenAPI 3 flow.
     *
     * @param array<mixed> $root
     * @return array<string, array<string, mixed>>
     */
    private function securitySchemes(array $root): array
    {
        $given = $this->swagger
            ? ($root['securityDefinitions'] ?? null)
            : (is_array($root['components'] ?? null) ? ($root['components']['securitySchemes'] ?? null) : null);
        $schemes = [];
        foreach (is_array($given) ? $given : [] as $name => $scheme) {
            $scheme = $this->document->deref($scheme);
            if ($scheme === null) {
                continue;
            }
            $scheme = $this->swagger ? $this->swaggerScheme($scheme) : $this->document->plain($scheme);
            if (!is_array($scheme)) {
                continue;
            }
            if (($scheme['type'] ?? null) === 'http' && is_string($scheme['scheme'] ?? null)) {
                $scheme['scheme'] = strtolower($scheme['scheme']);
            }
            $schemes[(string) $name] = $scheme;
        }

        return $schemes;
    }

    /**
     * A Swagger 2.0 security definition in the OpenAPI 3 shape; null for a type Swagger does not have.
     *
     * @param array<mixed> $definition
     * @return array<string, mixed>|null
     */
    private function swaggerScheme(array $definition): ?array
    {
        $this->document->walk();
        $type = $definition['type'] ?? null;
        $scopes = is_array($definition['scopes'] ?? null) ? $this->document->plain($definition['scopes']) : [];
        $scheme = match ($type) {
            'basic' => ['type' => 'http', 'scheme' => 'basic'],
            'apiKey' => ['type' => 'apiKey', 'name' => DescriptionDocument::text($definition['name'] ?? ''), 'in' => DescriptionDocument::text($definition['in'] ?? '')],
            'oauth2' => ['type' => 'oauth2', 'flows' => match ($definition['flow'] ?? null) {
                'password' => ['password' => ['tokenUrl' => DescriptionDocument::text($definition['tokenUrl'] ?? ''), 'scopes' => $scopes]],
                'application' => ['clientCredentials' => ['tokenUrl' => DescriptionDocument::text($definition['tokenUrl'] ?? ''), 'scopes' => $scopes]],
                'implicit' => ['implicit' => ['authorizationUrl' => DescriptionDocument::text($definition['authorizationUrl'] ?? ''), 'scopes' => $scopes]],
                'accessCode' => ['authorizationCode' => [
                    'authorizationUrl' => DescriptionDocument::text($definition['authorizationUrl'] ?? ''),
                    'tokenUrl' => DescriptionDocument::text($definition['tokenUrl'] ?? ''),
                    'scopes' => $scopes,
                ]],
                default => [],
            }],
            default => null,
        };
        $description = DescriptionDocument::text($definition['description'] ?? '');
        if ($scheme !== null && $description !== '') {
            $scheme['description'] = $description;
        }

        return $scheme;
    }

    /**
     * Security requirements: each a map of scheme name to its scopes; `[]` stays `[]` (no sign-in needed).
     *
     * @return list<array<string, list<string>>>
     */
    private function security(mixed $requirements): array
    {
        $security = [];
        foreach (is_array($requirements) ? $requirements : [] as $requirement) {
            $this->document->walk();
            if (!is_array($requirement)) {
                continue;
            }
            $one = [];
            foreach ($requirement as $name => $scopes) {
                $this->document->walk();
                $one[(string) $name] = $this->strings($scopes);
            }
            $security[] = $one;
        }

        return $security;
    }

    /**
     * The media type to read among `$types`: the first JSON one, then (`$body`) a form, then multipart; else the first —
     * or, `$jsonOnly`, none. Each look over the list is walked: a list can be an alias of a huge one.
     *
     * @param list<string> $types
     */
    private function pick(array $types, bool $body, bool $jsonOnly = false): ?string
    {
        $this->document->walk(count($types));
        foreach ($types as $type) {
            if (str_contains(strtolower($type), 'json')) {
                return $type;
            }
        }
        if ($jsonOnly) {
            return null;
        }
        if ($body) {
            foreach ([self::FORM, 'multipart/'] as $wanted) {
                foreach ($types as $type) {
                    if (str_starts_with(strtolower($type), $wanted)) {
                        return $type;
                    }
                }
            }
        }

        return $types[0] ?? null;
    }

    /**
     * The keys of a map as text, walked (a map can be an alias of a huge one).
     *
     * @param array<mixed> $map
     * @return list<string>
     */
    private function keys(array $map): array
    {
        $this->document->walk(count($map));

        return array_map('strval', array_keys($map));
    }

    /**
     * The strings of a list (anything else dropped), each walked: a list of tags or media types can be an alias of a huge
     * one, copied for every operation that uses it.
     *
     * @return list<string>
     */
    private function strings(mixed $value): array
    {
        $strings = [];
        foreach (is_array($value) ? $value : [] as $item) {
            $this->document->walk();
            if (is_string($item) && $item !== '') {
                $strings[] = $item;
            }
        }

        return $strings;
    }
}
