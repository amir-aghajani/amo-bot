<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Core\Http\Urls;
use App\Modules\Accounts\Enums\CaptchaAction;
use App\Modules\Auth\NamedShop;
use App\Modules\Auth\StaffGrant;
use App\Modules\Reviews\Services\Reviews;
use App\Modules\Store\Http\MiniAppOnlyMiddleware;
use App\Modules\Store\Http\StaffMiddleware;
use App\Modules\Store\Http\WebsiteOnlyMiddleware;
use App\Modules\Telegram\Admin\Door\BotAdminDoor;
use cebe\openapi\spec\MediaType;
use cebe\openapi\spec\OpenApi;
use cebe\openapi\spec\Parameter;
use cebe\openapi\spec\PathItem;
use cebe\openapi\spec\RequestBody;
use cebe\openapi\spec\Schema;
use League\OpenAPIValidation\PSR7\PathFinder;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Slim\Routing\Route;
use Slim\Routing\RouteGroup;
use Symfony\Component\Yaml\Parser;
use Tests\HttpTestCase;
use Tests\Support\ApiDescription;
use Tests\TestCase;

/**
 * resources/api/openapi.yaml is the API's contract: the panels' types are generated from it and every request the HTTP
 * tests send, and every response they get back, is checked against it. It must be a valid description, describe every
 * route the app has — and none it does not — and what each change takes. A screen both panels have is described once,
 * under `/api/{panel}/…`: it stands for one route per panel its `panel` parameter names — and, marked `x-staff`, for its
 * route on the shops' websites' admin API too (Support\ApiDescription adds it), exactly the operations routes/api.php
 * mounts there, each asking the grant its marker names. What only one door of the Store API has — a website, or the
 * mini app — is marked `x-door`, exactly the routes behind that door's guard.
 */
final class ApiDescriptionTest extends TestCase
{
    /** The Store API's base address, as the description names its paths. */
    private const STORE = '/api/store/v1/{store}';

    /**
     * What a website or the mini app answers its visitor before they sign in, under its base address: the shop, what it
     * sells and on sale now, its guide and the guide's files, its reviews, the ways in — and the mini app's logo.
     */
    private const STORE_PUBLIC = [
        '',
        '/plans',
        '/plans/{id}',
        '/status',
        '/sales',
        '/tutorial',
        '/tutorial/media/{id}',
        '/custom-services',
        '/reviews',
        '/auth/mini-app',
        '/app/logo',
        '/auth/nonce',
        '/auth/telegram/authorize',
        '/auth/telegram',
        '/auth/google',
        '/auth/register',
        '/auth/register/verify',
        '/auth/login',
        '/auth/login/2fa',
        '/auth/password/forgot',
        '/auth/password/reset',
        '/auth/phone',
        '/auth/phone/verify',
        '/captcha/challenge',
        '/captcha/verify',
    ];

    /**
     * What anyone does on a website, a signed-in customer as themselves: what the shop sells, read as offered to them —
     * a plan for first purchases left out once they bought, no sale for one the perks do not reach —, and a review,
     * theirs when their token comes with it.
     */
    private const STORE_EITHER = ['get /plans', 'get /plans/{id}', 'get /sales', 'post /reviews'];

    /**
     * The fields of the answers that come only sometimes: an error's field errors, the facts one refusal alone has, and its trace
     * while debugging; a custom panel's recipe as its owner wrote it; the areas the reader may see; what only some
     * connectors do; what only the main shop has; what a restore could not bring back whole; an account to merge with,
     * after a sign-in by SMS that found one.
     */
    private const SOMETIMES = '/^(ErrorResponse\.(errors|now|kept|debug)'
        . '|CustomPanel(Auth|Request|Login|Recipe|Requests|User|List|Packages|Balance|Match|Errors)\..+'
        . '|ChangesResponse\.versions\..+'
        . '|(ServerRow|Probe)\.capabilities\.(no_links|packages|add_days|credentials|no_quota)|Probe\.capabilities|PlanOptionServer\.no_quota'
        . '|BotSettingsData\.(claim_enabled|report_agency|custom_(enabled|traffic_(tiers|min|max|options)|days_(tiers|min|max|options)|devices|servers|currency))'
        . '|BscChainGatewayConfig\.node_url'
        . '|BackupRestoreResponse\.restore\.(left_out|unlinked)'
        . '|StoreSignInResponse\.merge)\z/';

    public function testTheDescriptionIsValidOpenApi(): void
    {
        $description = self::description();

        self::assertTrue($description->validate(), implode("\n", $description->getErrors()));
    }

    /**
     * A website's developer reads the file with the tools of their own: league/openapi-psr7-validator straight from the
     * YAML takes it with the YAML parser's guard as it comes (at most 128 aliases of a shared mapping or list), so a
     * field repeated elsewhere shares its wording by an anchor on its text, never on the whole field.
     */
    public function testAWebsitesOwnValidatorReadsTheFileAsItIs(): void
    {
        $validator = (new ValidatorBuilder())->fromYamlFile(ApiDescription::FILE)->getResponseValidator();

        self::assertArrayHasKey('/api/store/v1/{store}/me', $validator->getSchema()->paths->getPaths());
    }

    /**
     * One alias past the YAML parser's 128 and nobody reads the file: every HTTP test fails at once, and so do the
     * websites' tools. This fails first, while there is room to share by `$ref` instead.
     */
    public function testTheFileStaysWellUnderTheYamlParsersLimit(): void
    {
        $most = 96;
        $beyond = ApiDescription::aliasesBeyond($most);

        self::assertSame(0, $beyond, sprintf(
            'resources/api/openapi.yaml has %d aliases of %d: share a schema by $ref, or a field\'s wording by an anchor on its text (docs/API-Contract.md, "YAML pitfalls").',
            $most + $beyond,
            Parser::DEFAULT_MAX_ALIASES_FOR_COLLECTIONS,
        ));
    }

    public function testEveryRouteIsDescribedAndNothingElse(): void
    {
        $routes = [];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            $pattern = $route->getPattern();
            // The bot's own door (BotAdminDoor) is reached in-process alone — a 404 from outside —: the panels' routes again.
            if ((!str_starts_with($pattern, '/api/') && $pattern !== '/health') || str_starts_with($pattern, BotAdminDoor::PATH . '/')) {
                continue;
            }
            // Slim's placeholders carry their pattern ({id:[0-9]+}); OpenAPI's are bare ({id}).
            $path = (string) preg_replace(Urls::PLACEHOLDER, '{$1}', $pattern);
            foreach ($route->getMethods() as $method) {
                $routes[] = strtolower($method) . ' ' . $path;
            }
        }

        $described = [];
        foreach (self::operations() as [$method, $path]) {
            $described[] = $method . ' ' . $path;
        }

        sort($routes);
        sort($described);
        self::assertSame($routes, $described, 'routes/api.php and resources/api/openapi.yaml name the same operations');
    }

    /**
     * What the HTTP tests check an answer against is the operation league/openapi-psr7-validator finds for the request:
     * under each panel, every operation of the description must be found as itself — `/api/agent/plans` as
     * `/api/{panel}/plans`, an owner's `/api/admin/servers/1` as its own — never as another that happens to match.
     */
    public function testTheValidatorFindsEveryOperationUnderEachPanel(): void
    {
        $description = self::description();

        foreach (self::operations() as [$method, $path, $described]) {
            // Any value matches a placeholder ({id}, {group}, {key}…): the validator reads the template, not the schema.
            $request = (string) preg_replace('/\{\w+\}/', '1', $path);
            $found = array_map(static fn($address): string => $address->path(), (new PathFinder($description, $request, $method))->search());

            self::assertSame($described, $found[0] ?? null, "{$method} {$request}");
        }
    }

    /** Every `{panel}` path names its panels in its path-level `panel` parameter, which the tests above read. */
    public function testEverySharedPathDeclaresItsPanels(): void
    {
        foreach (self::description()->paths->getPaths() as $path => $item) {
            if (str_contains($path, '{panel}')) {
                self::assertSame(['admin', 'agent'], self::panels($item), $path);
            }
        }
    }

    /**
     * Every request of a panel names the shop its tab shows (`X-Shop`, Auth\NamedShop): every path under /api/admin,
     * /api/agent and the shared /api/{panel} takes it, at the path's level — not an agent's sign-in, which opens the shop
     * its link names, and no website's.
     * What the panel draws or downloads by its address — an answer that is no JSON: a receipt, a picture, an animation
     * — carries no header, so it takes the shop in its query too.
     */
    public function testEveryPathOfThePanelsTakesTheShopItsRequestNames(): void
    {
        $media = 0;
        foreach (self::description()->paths->getPaths() as $path => $item) {
            $panels = preg_match('#^/api/(admin|agent|\{panel\})/#', $path) === 1 && $path !== '/api/agent/auth/link';
            $shop = array_filter($item->parameters, static fn($parameter): bool => $parameter instanceof Parameter && $parameter->in === 'header' && $parameter->name === NamedShop::HEADER);
            self::assertCount($panels ? 1 : 0, $shop, $path);

            $read = $item->get;
            $answer = $read?->responses?->getResponse('200');
            if (!$panels || $read === null || $answer === null || isset($answer->content['application/json'])) {
                continue;
            }
            $media++;
            $query = array_filter($read->parameters, static fn($parameter): bool => $parameter instanceof Parameter && $parameter->in === 'query' && $parameter->name === NamedShop::QUERY);
            self::assertCount(1, $query, "GET {$path}: what the panel draws by its address names its shop in the query");
        }
        self::assertGreaterThanOrEqual(5, $media);
    }

    /**
     * Every path of the Store API is under a store key its path-level `store` parameter describes (24 lower-case hex
     * characters), and what a customer reads or does for themselves — anything but the shop, what it sells, its reviews
     * and the ways in (STORE_PUBLIC) — says it takes their bearer token; what anyone does, a customer as themselves
     * (STORE_EITHER), says it takes none or theirs.
     */
    public function testEveryStorePathDeclaresItsKeyAndACustomersOwnTheirToken(): void
    {
        $paths = 0;
        foreach (self::description()->paths->getPaths() as $path => $item) {
            if (!str_starts_with($path, '/api/store/')) {
                continue;
            }
            $paths++;
            self::assertStringStartsWith('/api/store/v1/{store}', $path);
            $store = array_values(array_filter($item->parameters, static fn($parameter): bool => $parameter instanceof Parameter && $parameter->name === 'store'));
            self::assertCount(1, $store, $path);
            self::assertSame(['path', '^[0-9a-f]{24}\z'], [$store[0]->in, $store[0]->schema instanceof Schema ? $store[0]->schema->pattern : null], $path);

            foreach ($item->getOperations() as $method => $operation) {
                $route = substr($path, strlen('/api/store/v1/{store}'));
                $customers = !in_array($route, self::STORE_PUBLIC, true);
                $either = in_array("{$method} {$route}", self::STORE_EITHER, true);
                $security = array_map(static fn($requirement): array => (array) $requirement->getSerializableData(), $operation->security ?? []);
                self::assertSame($customers ? [['customer' => []]] : ($either ? [[], ['customer' => []]] : []), $security, "{$method} {$path}");
            }
        }
        self::assertGreaterThan(5, $paths);
    }

    /**
     * What a change takes is part of the contract: every POST, PUT and PATCH either describes its body — a named schema,
     * one type the panels' are generated as, which every HTTP test's request is held to — or says it takes none
     * (`x-no-body: true`), and never both, so a new operation cannot leave what it reads undescribed.
     */
    public function testEveryChangeDescribesItsBodyOrSaysItTakesNone(): void
    {
        foreach (self::description()->paths->getPaths() as $path => $item) {
            foreach ($item->getOperations() as $method => $operation) {
                if (!in_array($method, ['post', 'put', 'patch'], true)) {
                    continue;
                }
                $body = $operation->requestBody;
                $bodyless = ($operation->getExtensions()['x-no-body'] ?? null) === true;
                self::assertNotSame($bodyless, $body !== null, "{$method} {$path}: a requestBody, or x-no-body: true — one of them");
                foreach ($body instanceof RequestBody ? $body->content : [] as $type => $media) {
                    // A $ref, once read, is the schema it names — where it sits says which.
                    $schema = $media instanceof MediaType ? $media->schema : null;
                    self::assertMatchesRegularExpression('~^/components/schemas/\w+\z~', (string) $schema?->getDocumentPosition()?->getPointer(), "{$method} {$path}: its {$type} body is a named schema");
                }
            }
        }
    }

    /**
     * Objects are closed: every object the file describes with fields says it takes no other
     * (`additionalProperties: false`), so a field the server sends, or a request carries, that the file lacks fails the
     * validators — never a silent extra. One without fields is a map of what it says (`additionalProperties`), or empty.
     */
    public function testEveryObjectIsClosed(): void
    {
        $open = [];
        $walk = static function (mixed $schema, string $where) use (&$walk, &$open): void {
            if (!is_array($schema)) {
                return;
            }
            $object = ($schema['type'] ?? null) === 'object' || isset($schema['properties']);
            if ($object && !array_key_exists('additionalProperties', $schema)) {
                $open[] = $where;
            } elseif ($object && ($schema['properties'] ?? []) !== [] && $schema['additionalProperties'] !== false) {
                $open[] = $where;
            }
            foreach ($schema['properties'] ?? [] as $name => $property) {
                $walk($property, "{$where}.{$name}");
            }
            foreach (['items', 'additionalProperties', 'not'] as $keyword) {
                $walk($schema[$keyword] ?? null, "{$where}/{$keyword}");
            }
            foreach (['allOf', 'oneOf', 'anyOf'] as $keyword) {
                foreach ($schema[$keyword] ?? [] as $i => $part) {
                    $walk($part, "{$where}/{$keyword}/{$i}");
                }
            }
        };
        foreach (ApiDescription::read()['components']['schemas'] as $name => $schema) {
            $walk($schema, (string) $name);
        }

        self::assertSame([], $open, 'every object of resources/api/openapi.yaml is closed, or a map');
    }

    /**
     * The HTTP tests refuse an answer with a field the description lacks (its objects are closed) or without one it
     * requires; a field that is neither always sent nor said here to come sometimes could be described and never sent.
     */
    public function testEveryFieldOfAnAnswerIsAlwaysSentOrOneOfThoseThatComeSometimes(): void
    {
        $description = ApiDescription::read();
        $schemas = $description['components']['schemas'];
        $optional = $read = [];
        $walk = static function (array $schema, string $where) use (&$walk, &$optional, &$read, $schemas): void {
            if (isset($schema['$ref'])) {
                $name = basename($schema['$ref']);
                if (!isset($read[$name])) {
                    $read[$name] = true;
                    $walk($schemas[$name], $name);
                }

                return;
            }
            foreach ($schema['properties'] ?? [] as $name => $property) {
                if (!in_array($name, $schema['required'] ?? [], true)) {
                    $optional[] = "{$where}.{$name}";
                }
                $walk($property, "{$where}.{$name}");
            }
            foreach ([$schema['items'] ?? null, $schema['additionalProperties'] ?? null, ...$schema['allOf'] ?? [], ...$schema['oneOf'] ?? [], ...$schema['anyOf'] ?? []] as $part) {
                if (is_array($part)) {
                    $walk($part, $where);
                }
            }
        };
        foreach ($description['paths'] as $path => $item) {
            foreach (array_diff_key($item, ['parameters' => true]) as $method => $operation) {
                foreach ($operation['responses'] as $status => $response) {
                    $response = isset($response['$ref']) ? $description['components']['responses'][basename($response['$ref'])] : $response;
                    foreach ($response['content'] ?? [] as $media) {
                        $walk($media['schema'], "{$method} {$path} {$status}");
                    }
                }
            }
        }

        $unsaid = array_filter($optional, static fn(string $field): bool => preg_match(self::SOMETIMES, $field) !== 1);
        self::assertSame([], array_values($unsaid), 'require each of these in its answer, or say in SOMETIMES when it comes');
    }

    /**
     * A body that carries a captcha's token (`captcha`, the widget's string) says the action its widget must name
     * (`x-captcha`: a sign-in form's CaptchaAction, or a review's — Reviews::CAPTCHA_ACTION), and only such a body does —
     * each form the captcha guards once: a website's developer reads there which action each form's widget names.
     */
    public function testEveryBodyThatCarriesACaptchaSaysItsAction(): void
    {
        $actions = [...array_map(static fn(CaptchaAction $action): string => $action->value, CaptchaAction::cases()), Reviews::CAPTCHA_ACTION];
        $marked = [];
        foreach (self::description()->paths->getPaths() as $path => $item) {
            foreach ($item->getOperations() as $method => $operation) {
                $carries = false;
                foreach ($operation->requestBody instanceof RequestBody ? $operation->requestBody->content : [] as $media) {
                    $schema = $media instanceof MediaType ? $media->schema : null;
                    $token = $schema instanceof Schema ? $schema->properties['captcha'] ?? null : null;
                    $carries = $carries || ($token instanceof Schema && $token->type === 'string');
                }
                $action = $operation->getExtensions()['x-captcha'] ?? null;
                self::assertSame($carries, $action !== null, "{$method} {$path}: a body with a `captcha` says its x-captcha, and only such a body");
                if ($action !== null) {
                    self::assertContains($action, $actions, "{$method} {$path}");
                    $marked[] = $action;
                }
            }
        }
        self::assertEqualsCanonicalizing($actions, $marked, 'every form a captcha guards, once');
    }

    /**
     * The shops' websites' admin API (`/api/store/v1/{store}/admin/…`, Store\Http\StaffMiddleware) is the operations the
     * file marks `x-staff` and nothing else, each route asking the grant its marker names (StaffGrant::ARGUMENT; `true`
     * for none) and a recent sign-in without one where it is marked `x-staff-recent` (StaffMiddleware::RECENT_SIGN_IN) —
     * so an operation mounted for the shop's admins is described as theirs, and neither a grant nor a recent sign-in is
     * ever the route's alone.
     */
    public function testTheWebsitesAdminsHaveExactlyTheMarkedOperationsWithTheirGrants(): void
    {
        $routes = [];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            $path = (string) preg_replace(Urls::PLACEHOLDER, '{$1}', $route->getPattern());
            if (str_starts_with($path, ApiDescription::STAFF . '/')) {
                foreach ($route->getMethods() as $method) {
                    $routes[] = strtolower($method) . ' ' . $path . ' ' . ($route->getArgument(StaffGrant::ARGUMENT) ?? 'true') . ($route->getArgument(StaffMiddleware::RECENT_SIGN_IN) !== null ? ' recent' : '');
                }
            }
        }

        $marked = [];
        foreach (ApiDescription::read()['paths'] as $path => $item) {
            foreach ($item as $method => $operation) {
                $marker = is_array($operation) ? $operation[ApiDescription::MARKER] ?? null : null;
                if ($marker !== null) {
                    $marked[] = $method . ' ' . ApiDescription::STAFF . substr($path, strlen(ApiDescription::PANELS)) . ' ' . ($marker === true ? 'true' : $marker) . (($operation[ApiDescription::RECENT] ?? false) === true ? ' recent' : '');
                }
            }
        }

        sort($routes);
        sort($marked);
        self::assertGreaterThan(50, count($routes));
        self::assertContains('post ' . ApiDescription::STAFF . '/payments/{id}/approve true recent', $routes, 'approving a payment asks a recent sign-in');
        self::assertSame($routes, $marked, 'routes/api.php mounts for the shops\' admins exactly what resources/api/openapi.yaml marks x-staff, with its grant and its recent sign-in');
    }

    /**
     * Only an operation both panels have is marked `x-staff` — what one panel alone has (the owner's servers, the agent's
     * account) is never a shop admin's —, its marker is `true` or a grant there is, and `x-staff-recent` marks one of
     * them that names no grant (a granted one asks a recent sign-in anyway).
     */
    public function testOnlyThePanelsSharedOperationsAreMarkedAndWithAGrantThereIs(): void
    {
        $grants = array_map(static fn(StaffGrant $grant): string => $grant->value, StaffGrant::cases());
        foreach (ApiDescription::read()['paths'] as $path => $item) {
            foreach ($item as $method => $operation) {
                $marker = is_array($operation) ? $operation[ApiDescription::MARKER] ?? null : null;
                $recent = is_array($operation) ? $operation[ApiDescription::RECENT] ?? null : null;
                self::assertTrue($recent === null || ($recent === true && $marker === true), "{$method} {$path}: x-staff-recent is true, on an operation x-staff marks without a grant");
                if ($marker === null) {
                    continue;
                }
                self::assertStringStartsWith(ApiDescription::PANELS . '/', $path, "{$method} {$path}");
                self::assertTrue($marker === true || in_array($marker, $grants, true), "{$method} {$path}: x-staff is true or a StaffGrant");
            }
        }
    }

    /**
     * The Store API's two doors (Store\Http\StoreMiddleware): what only a website has (WebsiteOnlyMiddleware) or only the
     * mini app (MiniAppOnlyMiddleware) is exactly what the file marks `x-door` — `website` or `mini_app` —, the website's
     * admin API aside (its `/admin`, the operations marked `x-staff`, all of it the website's). The door is each such
     * route's first guard — the outermost of the group right under the Store API's own —, so under the other door's key
     * the route is the router's 404 before a token or a recent sign-in is asked (MiniAppDoorTest walks it).
     */
    public function testWhatOnlyOneDoorHasIsWhatTheFileMarksForItAndItsFirstGuard(): void
    {
        $doors = [WebsiteOnlyMiddleware::class => 'website', MiniAppOnlyMiddleware::class => 'mini_app'];
        $middleware = new \ReflectionProperty(RouteGroup::class, 'middleware');
        $routes = [];
        $staff = 0;
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            $path = (string) preg_replace(Urls::PLACEHOLDER, '{$1}', $route->getPattern());
            if (!$route instanceof Route || ($path !== self::STORE && !str_starts_with($path, self::STORE . '/'))) {
                continue;
            }
            $guards = array_map(static fn(RouteGroup $group): array => $middleware->getValue($group), array_values(array_filter($route->getGroups(), static fn($group): bool => $group instanceof RouteGroup)));
            $door = null;
            foreach ($guards as $depth => $group) {
                foreach ($group as $position => $guard) {
                    if (is_string($guard) && isset($doors[$guard])) {
                        self::assertNull($door, "{$path}: one door");
                        self::assertSame([1, count($group) - 1], [$depth, $position], "{$path}: the door is the first guard under the Store API's own");
                        $door = $doors[$guard];
                    }
                }
            }
            if (str_starts_with($path, ApiDescription::STAFF . '/')) {
                $staff++;
                self::assertSame('website', $door, "{$path}: the admin API is the website's");

                continue;
            }
            foreach ($door === null ? [] : $route->getMethods() as $method) {
                $routes[] = strtolower($method) . ' ' . $path . ' ' . $door;
            }
        }

        $marked = [];
        foreach (ApiDescription::read()['paths'] as $path => $item) {
            foreach ($item as $method => $operation) {
                $door = is_array($operation) ? $operation['x-door'] ?? null : null;
                if ($door !== null) {
                    self::assertStringStartsWith(self::STORE, $path, "{$method} {$path}: a door is the Store API's");
                    self::assertContains($door, $doors, "{$method} {$path}: x-door is website or mini_app");
                    $marked[] = $method . ' ' . $path . ' ' . $door;
                }
            }
        }

        sort($routes);
        sort($marked);
        self::assertGreaterThan(50, $staff);
        self::assertContains('post ' . self::STORE . '/auth/mini-app mini_app', $routes);
        self::assertContains('post ' . self::STORE . '/me/identities/google website', $routes);
        self::assertSame($routes, $marked, 'routes/api.php puts behind one door exactly what resources/api/openapi.yaml marks x-door for it');
    }

    /**
     * Every operation of the description as the app routes it: [method, path, the description's own path] — a
     * `{panel}` path once per panel.
     *
     * @return list<array{string, string, string}>
     */
    private static function operations(): array
    {
        $operations = [];
        foreach (self::description()->paths->getPaths() as $described => $item) {
            $paths = str_contains($described, '{panel}')
                ? array_map(static fn(string $panel): string => str_replace('{panel}', $panel, $described), self::panels($item))
                : [$described];
            foreach ($paths as $path) {
                foreach (array_keys($item->getOperations()) as $method) {
                    $operations[] = [$method, $path, $described];
                }
            }
        }

        return $operations;
    }

    /** @return list<string> The panels a path's `panel` parameter names (none: an empty list). */
    private static function panels(PathItem $item): array
    {
        foreach ($item->parameters as $parameter) {
            if ($parameter instanceof Parameter && $parameter->name === 'panel' && $parameter->in === 'path' && $parameter->schema instanceof Schema) {
                return array_values(array_map(strval(...), $parameter->schema->enum));
            }
        }

        return [];
    }

    /** The description the HTTP tests check every answer against: read once a run. */
    private static function description(): OpenApi
    {
        return HttpTestCase::apiDescription();
    }
}
