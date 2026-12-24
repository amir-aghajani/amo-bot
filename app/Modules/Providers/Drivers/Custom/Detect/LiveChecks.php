<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomProvider;
use App\Modules\Providers\Drivers\Custom\Paths;
use App\Modules\Providers\Drivers\Custom\Reader;
use App\Modules\Providers\Drivers\Custom\Recipe\Auth;
use App\Modules\Providers\Drivers\Custom\Recipe\BalanceMap;
use App\Modules\Providers\Drivers\Custom\Recipe\Errors;
use App\Modules\Providers\Drivers\Custom\Recipe\ListMap;
use App\Modules\Providers\Drivers\Custom\Recipe\PackagesMap;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\Recipe\Request;
use App\Modules\Providers\Drivers\Custom\RecipeField;
use App\Modules\Providers\Drivers\Custom\Trial\StepFailed;
use App\Modules\Providers\Drivers\Custom\Vars;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Support\Persian;

/**
 * A built recipe tried on its panel, reads alone: the sign-in (when the recipe signs in), the connection test (the
 * recipe's own test request, else the get of a name no user has — CustomProvider::testConnection()), the list's first
 * page, the packages and the shop's credit there — one entry each, its request and the start of its answer as a test
 * run shows them, every note too (secrets masked). No write is ever sent: only the sign-in and the recipe's test, get,
 * list, packages and balance requests are, each a GET — a read sent as a POST is not tried (the builder only guessed
 * what it does) —, and never one that shares its method and path with one of the recipe's writes, or whose path, query
 * values or described operation name a write (mayTry()).
 * A part the recipe does not yet have whole is passed over, said in a note. A real answer may correct where a guessed
 * list is in it (the users, the packages, the list's total): the recipe is corrected and a `guessed` finding says so.
 * Every request together ends within SECONDS.
 */
final class LiveChecks
{
    /** The longest the checks take, every request together. */
    public const SECONDS = 30;

    /** Each check's name in the owner's words, by its step. */
    public const LABELS = [
        'sign_in' => 'ورود به پنل',
        'test' => 'تست اتصال',
        'list' => 'لیست کاربرها',
        'packages' => 'خواندن پکیج‌ها',
        'balance' => 'اعتبار پنل',
    ];

    public function __construct(
        private readonly CustomDriver $driver,
        private readonly PanelHttp $http,
    ) {}

    /**
     * Try the reads of `$recipe` (a built recipe, whole or not) on `$server`'s panel (a draft: its address, credentials
     * and options). Its `checks` (null when none could run: its sign-in is not whole, a credential it needs is missing),
     * the recipe as a real answer corrected it, the findings those corrections are, and notes on what was passed over.
     *
     * @param array<string, mixed> $recipe
     * @param list<Operation> $operations The description's operations: a read it describes as a write is never sent
     * @return array{checks: list<array{step: string, label: string, ok: bool, note: string, request: string|null, status: int|null, excerpt: string|null}>|null, recipe: array<string, mixed>, findings: list<array{part: string, label: string, state: string, note: string, source: string|null}>, notes: list<string>}
     */
    public function run(Server $server, array $recipe, array $operations = []): array
    {
        $problems = new Problems();
        $auth = Auth::read($recipe['auth'] ?? null, $problems);
        if ($problems->any()) {
            return self::none($recipe, 'ورود به پنل در دستورهای ساخته شده کامل نیست؛ بررسی‌های پنل اجرا نشد.');
        }
        $unsigned = RecipeField::unsigned($auth, $server->api_token, $server->username, $server->password);
        if ($unsigned !== null) {
            return self::none($recipe, 'بررسی‌های پنل اجرا نشد: ' . $unsigned);
        }
        if ($auth->login !== null && !self::mayTry($auth->login, $recipe, $operations, signIn: true)) {
            return self::none($recipe, 'بررسی‌های پنل اجرا نشد: «ورود به پنل» (مسیرش یا آنچه توضیح API درباره‌اش گفته) به کاری جز ورود می‌ماند و نام کاربری و رمز به آن فرستاده نشد؛ آن را در ویرایشگر بررسی کنید.');
        }
        $errors = self::whole(static fn(Problems $own): ?Errors => Errors::read($recipe['errors'] ?? null, $own));
        $client = $this->driver->client($server, $this->http, $auth, $errors?->message);
        $run = new LiveRun($client, PanelConnection::of($server)->baseUrl, $recipe, $operations);
        $client->until(self::SECONDS);

        if ($auth->mode === Auth::LOGIN && !$run->check('sign_in', static fn(): array => ['session' => $client->signIn()['kind']], static fn(): string => 'نام کاربری و رمز پذیرفته شد.')) {
            $run->note('ورود به پنل ناموفق ماند؛ بقیه بررسی‌ها اجرا نشد.');

            return $run->result();
        }
        self::test($run, $server);
        self::listed($run);
        self::catalogue($run);
        self::credit($run);

        return $run->result();
    }

    /**
     * The connection test, as the shop makes it (CustomProvider::testConnection()): the recipe's test request when the
     * checks may send it; else the get of a name no user has, which must answer the recipe's "not found" — tried as soon
     * as the parts it needs are whole (the sign-in, names, values, the user's place and the errors), whatever else the
     * draft still lacks.
     */
    private static function test(LiveRun $run, Server $server): void
    {
        $test = $run->read('test');
        if ($test !== null) {
            $run->check('test', static function () use ($run, $test): ?array {
                $answer = $run->send($test, Vars::panel());
                if ($test->ok !== null && !$test->ok->holds($answer->isJson ? $answer->json : null)) {
                    throw new StepFailed('جواب «تست اتصال» آنچه دستورها از جواب موفق می‌خواهند نبود.');
                }

                return null;
            }, static fn(): string => 'درخواست «تست اتصال» جواب موفق گرفت: آدرس پنل و ورود درست است.');

            return;
        }
        if (isset($run->recipe['requests']['test'])) {
            $run->note(sprintf('«تست اتصال» با درخواست خودش انجام نشد: %s', $run->reason('test')));
        }
        if ($run->wanted('get', 'test') === null) {
            return;
        }
        $reading = self::reading($run->recipe);
        if ($reading === null) {
            $run->note('«تست اتصال» بررسی نشد: «خواندن جواب»، «خطاها › کاربر پیدا نشد» یا «نام کاربرها» در دستورها هنوز کامل نیست.');

            return;
        }
        $provider = new CustomProvider($run->client, $reading, PanelConnection::of($server));
        $run->check('test', static function () use ($provider): ?array {
            $provider->testConnection();

            return null;
        }, static fn(): string => $reading->user->many
            ? 'جواب «خواندن کاربر» برای نامی که وجود ندارد کاربری با آن نام نداشت: آدرس پنل، ورود و «خواندن کاربر» درست است.'
            : 'پنل برای نامی که وجود ندارد «کاربر پیدا نشد» گفت: آدرس پنل، ورود و «خواندن کاربر» درست است.');
    }

    /**
     * What the get of a made-up name needs of `$recipe`, as a recipe: its sign-in, names, values, user's place and errors,
     * and its get — standing in for the other requests a recipe must have, which the connection test never sends —; null
     * while one of them is not whole.
     *
     * @param array<string, mixed> $recipe
     */
    private static function reading(array $recipe): ?Recipe
    {
        $get = $recipe['requests']['get'] ?? null;
        $reading = array_intersect_key($recipe, array_flip(['version', 'auth', 'names', 'values', 'user', 'errors']));
        $reading['requests'] = array_fill_keys(Recipe::REQUIRED, $get);

        return Recipe::tryParse($reading);
    }

    /** The list's first page: how many users it holds, and the total it says — where they are corrected by the answer. */
    private static function listed(LiveRun $run): void
    {
        $request = $run->wanted('list', 'list');
        $vars = $request === null ? null : $run->firstPage($request, 'list', ListMap::PAGE_SIZE);
        if ($request === null || $vars === null) {
            return;
        }
        $run->check('list', static function () use ($run, $request, $vars): array {
            $json = $run->json($request, $vars);

            return ['count' => count($run->items($json, 'list', $request)), 'total' => $run->total($json, $request)];
        }, static fn(?array $read): string => sprintf('%s کاربر در صفحه اول', Persian::digits($read['count'] ?? 0))
            . (isset($read['total']) ? sprintf('؛ تعداد کل: %s', Persian::digits($read['total'])) : '') . '.');
    }

    /** The catalogue's first page: its packages as the recipe reads them — where they are corrected by the answer. */
    private static function catalogue(LiveRun $run): void
    {
        if (!isset($run->recipe['packages']) && !isset($run->recipe['requests']['packages'])) {
            return;
        }
        $request = $run->wanted('packages', 'packages');
        $vars = $request === null ? null : $run->firstPage($request, 'packages', PackagesMap::PAGE_SIZE);
        if ($request === null || $vars === null) {
            return;
        }
        $run->check('packages', static function () use ($run, $request, $vars): array {
            $items = $run->items($run->json($request, $vars), 'packages', $request);
            $map = self::whole(static fn(Problems $own): ?PackagesMap => PackagesMap::read($run->recipe['packages'] ?? null, $own));
            if ($map === null) {
                return ['count' => count($items), 'titles' => []];
            }
            $titles = [];
            foreach ($items as $item) {
                $package = Reader::package($map, $item);
                if ($package !== null) {
                    $titles[$package->key] = $package->remark;
                }
            }

            return ['count' => count($titles), 'titles' => array_values($titles)];
        }, static fn(?array $read): string => sprintf('%s پکیج خوانده شد', Persian::digits($read['count'] ?? 0))
            . (($read['titles'] ?? []) !== [] ? ': ' . implode('، ', array_map(Problems::latin(...), array_slice($read['titles'], 0, 5))) : '') . '.');
    }

    /** The shop's credit on the panel, as the recipe reads it. */
    private static function credit(LiveRun $run): void
    {
        if (!isset($run->recipe['balance']) && !isset($run->recipe['requests']['balance'])) {
            return;
        }
        $request = $run->wanted('balance', 'balance');
        if ($request === null) {
            return;
        }
        $run->check('balance', static function () use ($run, $request): array {
            $json = $run->json($request, Vars::panel());
            $map = self::whole(static fn(Problems $own): ?BalanceMap => BalanceMap::read($run->recipe['balance'] ?? null, $own));
            if ($map === null) {
                throw new StepFailed('پنل جواب داد، اما «خواندن جواب › اعتبار پنل» در دستورها کامل نیست و چیزی از آن خوانده نشد.');
            }
            // A credit read is what the check is for: an answer it reads nothing of — no credit, no block at its path — is no
            // pass.
            $read = Reader::balance($map, $json);
            if ($read['available'] === null && ($map->blocked === null || !Paths::get($json, $map->blocked->path)[0])) {
                throw new StepFailed('پنل جواب داد، اما نه اعتبار مانده و نه مسدود بودن در آن خوانده شد؛ «خواندن جواب › اعتبار پنل» را بررسی کنید.');
            }

            return $read;
        }, static fn(?array $read): string => sprintf('اعتبار مانده: %s', isset($read['available']) ? Problems::latin($read['available']) : 'خوانده نشد') . (($read['blocked'] ?? false) === true ? '؛ حساب فروشنده مسدود است.' : '.'));
    }

    /**
     * A part of the recipe read on its own: what it reads when it is whole, else null.
     *
     * @template T
     * @param \Closure(Problems): (T|null) $read
     * @return T|null
     */
    public static function whole(\Closure $read): mixed
    {
        $problems = new Problems();
        $part = $read($problems);

        return $problems->any() ? null : $part;
    }

    /**
     * Whether `$request` (a read of the recipe; its sign-in, `$signIn`) may be sent by the checks — by the builder's own
     * words, one predicate for both (Lexicon): a GET, sharing its method and path with none of the recipe's writes, with
     * no write's word in its path or a query value, and — where the description describes it
     * (`$operations`) — named as a read (Lexicon::notRead()). A sign-in: a path (and operationId) that name one and
     * nothing else (Lexicon::signsIn()).
     *
     * @param array<string, mixed> $recipe
     * @param list<Operation> $operations
     */
    public static function mayTry(Request $request, array $recipe, array $operations = [], bool $signIn = false): bool
    {
        if (($request->method !== 'GET' && !$signIn) || trim($request->path) === '') {
            return false;
        }
        $shape = Operation::shape($request->path);
        foreach (is_array($recipe['requests'] ?? null) ? $recipe['requests'] : [] as $key => $raw) {
            if (!in_array($key, Request::READS, true) && is_array($raw) && strtoupper((string) ($raw['method'] ?? '')) === $request->method && Operation::shape((string) ($raw['path'] ?? '')) === $shape) {
                return false;
            }
        }
        $described = null;
        foreach ($operations as $operation) {
            if ($operation->method === $request->method && Operation::shape($operation->path) === $shape) {
                $described = $operation;
            }
        }
        if ($signIn) {
            return Lexicon::signsIn($request->path, $described);
        }
        if (Lexicon::pathWritten($request->path) !== null || Lexicon::foreignIn([$request->path]) !== null || Lexicon::written(Lexicon::words(implode(' ', array_column($request->query, 1)))) !== null) {
            return false;
        }

        return $described === null || Lexicon::notRead($described) === null;
    }

    /**
     * No checks, and why.
     *
     * @param array<string, mixed> $recipe
     * @return array{checks: null, recipe: array<string, mixed>, findings: list<never>, notes: list<string>}
     */
    private static function none(array $recipe, string $why): array
    {
        return ['checks' => null, 'recipe' => $recipe, 'findings' => [], 'notes' => [$why]];
    }
}
