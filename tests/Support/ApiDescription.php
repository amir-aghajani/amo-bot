<?php

declare(strict_types=1);

namespace Tests\Support;

use cebe\openapi\json\JsonPointer;
use cebe\openapi\ReferenceContext;
use cebe\openapi\spec\OpenApi;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Parser;
use Symfony\Component\Yaml\Yaml;

/**
 * resources/api/openapi.yaml as the API is: the file describes a screen of the shop's daily work once, under
 * `/api/{panel}/…`, and marks each operation the shop's admins also have on its website (`x-staff: true`, or the grant
 * the shop must give for it — Auth\StaffGrant); this reads the file and adds, for every marked operation, its
 * path under the website's admin API (STAFF): the website's store key in place of the panel, no `X-Shop` (the key names
 * the shop), the `customer` bearer scheme, its 401 (`SignedOut`) and its 403 (`StaffRefused`) — the one place the
 * admins' paths are made, which the HTTP tests hold every request and answer to (HttpTestCase) and the documentation is
 * written from.
 */
final class ApiDescription
{
    public const FILE = __DIR__ . '/../../resources/api/openapi.yaml';

    /** Where the panels' shared operations are described. */
    public const PANELS = '/api/{panel}';

    /** Where the shop's admins have them on its website. */
    public const STAFF = '/api/store/v1/{store}/admin';

    /** The marker of an operation the shop's admins have: true, or the grant it asks. */
    public const MARKER = 'x-staff';

    /** The marker of one that asks them a recent sign-in without a grant (a granted one asks it anyway): approving a payment. */
    public const RECENT = 'x-staff-recent';

    /** The parameters a panel's path names that an admin's does not have (the panel, the shop the owner's tab names), and the one in their place. */
    private const PANEL = '#/components/parameters/Panel';
    private const SHOP = '#/components/parameters/Shop';
    private const SHOP_QUERY = '#/components/parameters/ShopQuery';
    private const STORE = '#/components/parameters/Store';

    /** Every type a value may be of but null. */
    private const ANY_BUT_NULL = ['object', 'array', 'string', 'number', 'boolean'];

    private static ?OpenApi $read = null;

    private static ?OpenApi $validated = null;

    /** The description, its admins' paths added, its patterns anchored, its references resolved: read once a run. */
    public static function openApi(): OpenApi
    {
        return self::$read ??= self::resolved(self::anchored(self::expanded()));
    }

    /** The same as the validator needs it, to refuse what the description does (refusingNulls()): for the validator alone. Made once a run. */
    public static function toValidate(): OpenApi
    {
        return self::$validated ??= self::resolved(self::refusingNulls(self::anchored(self::expanded())));
    }

    /** @param array<string, mixed> $description */
    private static function resolved(array $description): OpenApi
    {
        $spec = new OpenApi($description);
        $spec->setReferenceContext(new ReferenceContext($spec, (string) realpath(self::FILE)));
        $spec->setDocumentContext($spec, new JsonPointer(''));
        $spec->resolveReferences();

        return $spec;
    }

    /**
     * The file as an array, every marked operation's admins' path added.
     *
     * @return array<string, mixed>
     */
    public static function expanded(): array
    {
        $description = self::read();
        $staff = [];
        foreach ($description['paths'] as $path => $item) {
            if (!str_starts_with($path, self::PANELS . '/')) {
                continue;
            }
            $operations = array_filter($item, static fn(mixed $operation, string $key): bool => $key !== 'parameters' && is_array($operation) && isset($operation[self::MARKER]), ARRAY_FILTER_USE_BOTH);
            if ($operations === []) {
                continue;
            }
            $staff[self::STAFF . substr($path, strlen(self::PANELS))] = ['parameters' => self::parameters($item['parameters'] ?? [])] + array_map(self::operation(...), $operations);
        }
        $description['paths'] += $staff;

        return $description;
    }

    /**
     * How many aliases of a shared mapping or list (`*name`, `<<: *name`) the file has beyond `$most`, by the YAML parser's
     * own count; 0 for no more than that.
     */
    public static function aliasesBeyond(int $most): int
    {
        $beyond = 0;
        while (true) {
            try {
                Yaml::parseFile((string) realpath(self::FILE), 0, Parser::DEFAULT_MAX_NESTING_LEVEL, $most + $beyond);

                return $beyond;
            } catch (ParseException $e) {
                if (!str_contains($e->getMessage(), 'Maximum number of collection aliases')) {
                    throw $e;
                }
                $beyond++;
            }
        }
    }

    /**
     * The file as it is written, its anchors resolved: no admins' path added. Read as a website's own tools read it, with
     * the YAML parser's guard against an alias bomb as it comes (at most 128 aliases of a shared mapping or list,
     * ApiDescriptionTest::testTheFileStaysWellUnderTheYamlParsersLimit()): a repeated field shares its wording by an anchor
     * on the description's text, which that guard does not count.
     *
     * @return array<string, mixed>
     */
    public static function read(): array
    {
        $description = Yaml::parseFile((string) realpath(self::FILE));
        \assert(is_array($description));

        return $description;
    }

    /**
     * `$node` with the `$` that ends each `pattern` written `\z`: JSON Schema's patterns are ECMAScript's, where `$` is
     * the very end, and the validator runs them through PCRE, where it lets a final line break by.
     *
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private static function anchored(array $node): array
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = self::anchored($value);
            } elseif ($key === 'pattern' && is_string($value)) {
                $node[$key] = preg_replace('/(?<!\\\\)\$\z/', '\z', $value);
            }
        }

        return $node;
    }

    /**
     * `$node` with each schema made of others (`allOf`, `oneOf`, `anyOf`) that says neither its `type` nor `nullable` taking
     * any type but null (ANY_BUT_NULL), its parts saying the rest: without a type the validator takes a null, and asks no
     * part of it.
     *
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private static function refusingNulls(array $node): array
    {
        $node = array_map(static fn(mixed $value): mixed => is_array($value) ? self::refusingNulls($value) : $value, $node);
        $parts = $node['allOf'] ?? $node['oneOf'] ?? $node['anyOf'] ?? null;

        // A list: a field may be called so too, among an object's properties.
        return is_array($parts) && array_is_list($parts) && !isset($node['type']) && !isset($node['nullable']) ? $node + ['type' => self::ANY_BUT_NULL, 'nullable' => false] : $node;
    }

    /**
     * A panel's path's parameters as its admins' path has them: the store key in the panel's place, the shop the owner's
     * tab names left out.
     *
     * @param list<array<string, mixed>> $parameters
     * @return list<array<string, mixed>>
     */
    private static function parameters(array $parameters): array
    {
        $kept = [];
        foreach ($parameters as $parameter) {
            $ref = $parameter['$ref'] ?? null;
            if ($ref !== self::SHOP) {
                $kept[] = $ref === self::PANEL ? ['$ref' => self::STORE] : $parameter;
            }
        }

        return $kept;
    }

    /**
     * An operation as the shop's admins have it: their bearer token, its refusals, no shop named in its query.
     *
     * @param array<string, mixed> $operation
     * @return array<string, mixed>
     */
    private static function operation(array $operation): array
    {
        $parameters = array_values(array_filter($operation['parameters'] ?? [], static fn(array $parameter): bool => ($parameter['$ref'] ?? null) !== self::SHOP_QUERY));
        unset($operation['parameters']);
        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }
        $operation['security'] = [['customer' => []]];
        $operation['responses'] += [
            '401' => ['$ref' => '#/components/responses/SignedOut'],
            '403' => ['$ref' => '#/components/responses/StaffRefused'],
        ];

        return $operation;
    }
}
