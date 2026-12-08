<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Trial;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Modules\Providers\Drivers\Custom\Answer;
use App\Modules\Providers\Drivers\Custom\CustomClient;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\Paths;
use App\Modules\Providers\Drivers\Custom\Reader;
use App\Modules\Providers\Drivers\Custom\Recipe\Auth;
use App\Modules\Providers\Drivers\Custom\Recipe\BalanceMap;
use App\Modules\Providers\Drivers\Custom\Recipe\ConfigsAnswer;
use App\Modules\Providers\Drivers\Custom\Recipe\Errors;
use App\Modules\Providers\Drivers\Custom\Recipe\ListMap;
use App\Modules\Providers\Drivers\Custom\Recipe\PackagesMap;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Drivers\Custom\Recipe\RecipeRefused;
use App\Modules\Providers\Drivers\Custom\Recipe\Request;
use App\Modules\Providers\Drivers\Custom\Recipe\UserMap;
use App\Modules\Providers\Drivers\Custom\RecipeField;
use App\Modules\Providers\Drivers\Custom\Templates;
use App\Modules\Providers\Drivers\Custom\UserReading;
use App\Modules\Providers\Drivers\Custom\Vars;
use App\Modules\Providers\Drivers\Custom\Words;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Support\Input;

/**
 * One read-only request of a «پنل سفارشی» draft tried on its panel — the sign-in, get or configs of a user, the list, the
 * connection test, a package panel's packages, the shop's credit there —, answered as a test run's step (Steps): what
 * the editor maps fields from. The draft need not be whole: its connection is checked, its sign-in and the request
 * tried; the user, list, configs, packages, balance and errors parts are read when they are whole (for the step's
 * `read`), else left. A list or a catalogue that pages is asked its first page. None of the requests it tries is one of
 * the recipe's writes, and get, list, configs, test, packages and balance are a GET or a POST (Request::READS), never a
 * PUT, a PATCH or a DELETE. TRIES a minute per admin; a try ends within SECONDS, its sign-in and a get for an id
 * included.
 */
final class CustomTry
{
    /** The requests that may be tried: none of them one of the recipe's writes. */
    public const REQUESTS = ['login', 'get', 'list', 'configs', 'test', 'packages', 'balance'];

    /** The most tries an admin makes in a minute. */
    public const TRIES = 30;

    /** The longest a try takes, its every request together. */
    public const SECONDS = 60;

    public function __construct(
        private readonly ServerService $servers,
        private readonly CustomDriver $driver,
        private readonly PanelHttp $http,
        private readonly RateLimiter $limiter,
    ) {}

    /**
     * Try `$input`'s request (`request`; `user` the user to read) on the draft `$input` describes, as `$admin`.
     *
     * @param array<string, mixed> $input
     * @return array{step: array<string, mixed>}
     * @throws ValidationException for a draft refused, a request not offered, no user to read
     * @throws TooManyAttemptsException past TRIES in a minute
     */
    public function run(array $input, string $admin): array
    {
        $this->limiter->enforce([['custom-panel-try|' . $admin, self::TRIES, 60]], 'درخواست‌های آزمایشی زیاد فرستاده شد');
        if (($input['driver'] ?? null) !== CustomDriver::KEY) {
            throw ValidationException::on('driver', 'این آزمایش فقط برای پنل سفارشی است.');
        }
        $tried = Input::text($input, 'request');
        if (!in_array($tried, self::REQUESTS, true)) {
            throw ValidationException::on('request', 'درخواست آزمایشی یکی از ورود، خواندن کاربر، لیست کاربرها، خواندن کانفیگ‌ها، تست اتصال، خواندن پکیج‌ها یا اعتبار پنل است.');
        }
        $name = Input::text($input, 'user');
        if ($name === '' && in_array($tried, ['get', 'configs'], true)) {
            throw ValidationException::on('user', 'نام کاربری را که باید خوانده شود بدهید.');
        }

        $server = $this->servers->draft($input, whole: false, skip: ['recipe']);
        $raw = $input['recipe'] ?? null;
        if (!is_array($raw)) {
            throw ValidationException::on('recipe', RecipeField::MISSING);
        }
        $problems = new Problems();
        $auth = Auth::read($raw['auth'] ?? null, $problems);
        $requests = is_array($raw['requests'] ?? null) ? $raw['requests'] : [];
        $request = $tried === 'login' ? $auth->login : self::request($requests, $tried, $problems);
        if ($tried === 'login' && $auth->mode !== Auth::LOGIN) {
            $problems->add('ورود به پنل', 'دستورها ورود با نام کاربری و رمز ندارند.');
        }
        $user = self::whole(static fn(Problems $own): ?UserMap => UserMap::read($raw['user'] ?? null, $own));
        $get = $tried === 'configs' && ($request?->uses('id') || $request?->uses('second_id')) ? self::request($requests, 'get', $problems) : null;
        if ($get !== null && $request?->uses('id') && $user?->id === null) {
            $problems->add('درخواست ' . Request::LABELS['configs'], sprintf('جای‌نمای %s به کار رفته، اما جای «شناسه کاربر» در جواب (user.id) کامل نیست.', Problems::latin('{{id}}')));
        }
        if ($get !== null && $request?->uses('second_id') && $user?->secondId === null) {
            $problems->add('درخواست ' . Request::LABELS['configs'], sprintf('جای‌نمای %s به کار رفته، اما جای «شناسه دوم» در جواب (user.second_id) کامل نیست.', Problems::latin('{{second_id}}')));
        }
        // A list or a catalogue that pages is asked its first page, of the size its answer part gives.
        $vars = Vars::panel();
        if ($request !== null && $request->paged()) {
            $size = self::pageSize($raw[$tried] ?? null);
            if ($size !== null) {
                $vars = Vars::page(1, $size);
            } else {
                $problems->add('درخواست ' . $request->label(), sprintf(
                    'جای‌نمای %s به کار رفته، اما «%s» (%s.page_size) داده نشده است.',
                    implode('، ', array_map(static fn(string $name): string => Problems::latin("{{{$name}}}"), array_values(array_intersect(Templates::PAGING, $request->placeholders())))),
                    $tried === 'packages' ? PackagesMap::PAGE_SIZE : ListMap::PAGE_SIZE,
                    $tried,
                ));
            }
        }
        if ($problems->any()) {
            throw ValidationException::on('recipe', (new RecipeRefused($problems->all()))->getMessage());
        }
        self::credentials($auth, $server);
        $errors = self::whole(static fn(Problems $own): ?Errors => Errors::read($raw['errors'] ?? null, $own));

        $client = $this->driver->client($server, $this->http, $auth, $errors?->message);
        $steps = new Steps();
        $steps->watch($client);
        $client->until(self::SECONDS);
        $connection = PanelConnection::of($server);
        $steps->run($tried, match ($tried) {
            'login' => static function () use ($client): array {
                return ['session' => $client->signIn()['kind']];
            },
            'get' => static function () use ($client, $request, $name, $user, $errors, $connection): ?array {
                \assert($request !== null);
                $answer = self::answered($client, $client->send($request, Vars::named($name)), $errors);
                if ($answer === null) {
                    return ['found' => false];
                }
                $found = self::userOf($answer, $user, $name, $connection);

                return $found === null ? null : Steps::user($found);
            },
            'list' => static function () use ($client, $request, $vars, $raw, $user, $connection): ?array {
                \assert($request !== null);
                $answer = self::answered($client, $client->send($request, $vars), null);
                $map = self::whole(static fn(Problems $own): ?ListMap => ListMap::read($raw['list'] ?? null, $own));

                return $answer === null || $map === null ? null : self::listed($answer, $map, $user, $connection);
            },
            'packages' => static function () use ($client, $request, $vars, $raw): ?array {
                \assert($request !== null);
                $answer = self::answered($client, $client->send($request, $vars), null);
                $map = self::whole(static fn(Problems $own): ?PackagesMap => PackagesMap::read($raw['packages'] ?? null, $own));

                return $answer === null || $map === null ? null : self::catalogue($answer, $map);
            },
            'balance' => static function () use ($client, $request, $raw): ?array {
                \assert($request !== null);
                $answer = self::answered($client, $client->send($request, Vars::panel()), null);
                $map = self::whole(static fn(Problems $own): ?BalanceMap => BalanceMap::read($raw['balance'] ?? null, $own));

                return $answer === null || $map === null || !$answer->isJson ? null : Reader::balance($map, $answer->json);
            },
            'configs' => static function () use ($client, $request, $get, $raw, $name, $user, $errors, $connection): ?array {
                \assert($request !== null);
                $id = $secondId = null;
                if ($get !== null) {
                    $answered = self::answered($client, $client->send($get, Vars::named($name)), $errors);
                    $found = $answered === null ? throw new StepFailed('کاربر برای خواندن شناسه‌اش پیدا نشد.') : self::userOf($answered, $user, $name, $connection);
                    [$id, $secondId] = [$found?->id, $found?->secondId];
                }
                $answer = self::answered($client, $client->send($request, Vars::named($name, $id)->withSecondId($secondId)), $errors);
                $format = self::whole(static fn(Problems $own): ?ConfigsAnswer => ConfigsAnswer::read($raw['configs_answer'] ?? null, $own));
                if ($answer === null) {
                    return ['found' => false];
                }

                return $format === null ? null : ['configs' => $format->format === ConfigsAnswer::TEXT ? ConfigLinks::fromBody($answer->body) : Reader::configs($answer->isJson ? Paths::get($answer->json, $format->path)[1] : null)];
            },
            default => static function () use ($client, $request): ?array {
                \assert($request !== null);
                self::answered($client, $client->send($request, Vars::panel()), null);

                return null;
            },
        });

        return ['step' => $steps->all()[0]];
    }

    /**
     * The request `$key` of the draft, checked as a save checks it; none is a problem noted.
     *
     * @param array<mixed> $requests
     */
    private static function request(array $requests, string $key, Problems $problems): ?Request
    {
        if (!isset($requests[$key])) {
            $problems->add('درخواست‌ها', sprintf('درخواست «%s» در دستورها نیست.', Request::LABELS[$key] ?? $key));

            return null;
        }

        return Request::read($requests[$key], $key, $problems);
    }

    /**
     * A part of the draft read on its own: what it reads when it is whole, else null.
     *
     * @template T
     * @param \Closure(Problems): (T|null) $read
     * @return T|null
     */
    private static function whole(\Closure $read): mixed
    {
        $problems = new Problems();
        $part = $read($problems);

        return $problems->any() ? null : $part;
    }

    /**
     * Refuse a draft whose sign-in needs credentials its form does not keep.
     *
     * @throws ValidationException
     */
    private static function credentials(Auth $auth, Server $server): void
    {
        $missing = RecipeField::unsigned($auth, $server->api_token, $server->username, $server->password);
        if ($missing !== null) {
            throw ValidationException::on('recipe', $missing);
        }
    }

    /**
     * The answer, when it is a success; null when it is the draft's "not found"; any other a failure of the step (its
     * answer is shown all the same), quoting where it points or the panel's words with every secret masked.
     *
     * @throws StepFailed
     */
    private static function answered(CustomClient $client, Answer $answer, ?Errors $errors): ?Answer
    {
        if ($errors !== null && $errors->notFound->matches($answer)) {
            return null;
        }
        if ($answer->redirects()) {
            throw new StepFailed(sprintf('پنل درخواست را به %s هدایت کرد (HTTP %d)؛ آدرس پنل را بررسی کنید.', $answer->location !== '' ? $client->masked($answer->location) : 'جای دیگری', $answer->status));
        }
        if (!$answer->succeeded()) {
            $words = $client->masked(Words::of($answer, $errors?->message));

            throw new StepFailed(sprintf('پنل با HTTP %d جواب داد.', $answer->status) . ($words !== '' ? " ({$words})" : ''));
        }

        return $answer;
    }

    /** The user `$name` in get's answer, when the draft's user part is whole and finds it there; null otherwise. */
    private static function userOf(Answer $answer, ?UserMap $map, string $name, PanelConnection $connection): ?UserReading
    {
        if ($map === null || !$answer->isJson) {
            return null;
        }
        [$found, $root] = Paths::get($answer->json, $map->root);
        if (!$found || !is_array($root)) {
            return null;
        }
        if (!$map->many) {
            return Reader::user($map, $root, $connection);
        }
        foreach ([true, false] as $exact) {
            foreach ($root as $item) {
                [, $value] = is_array($item) ? Paths::get($item, $map->name) : [false, null];
                if (is_array($item) && is_scalar($value) && ($exact ? (string) $value === $name : strcasecmp((string) $value, $name) === 0)) {
                    return Reader::user($map, $item, $connection);
                }
            }
        }

        return null;
    }

    /**
     * What the list's answer holds by the draft's list part: how many users, the total it says, and the first one read
     * when the user part is whole.
     *
     * @return array<string, mixed>|null
     */
    private static function listed(Answer $answer, ListMap $map, ?UserMap $user, PanelConnection $connection): ?array
    {
        if (!$answer->isJson) {
            return null;
        }
        [$found, $items] = Paths::get($answer->json, $map->items);
        if (!$found || !is_array($items) || !array_is_list($items)) {
            return null;
        }
        $total = $map->total !== null ? Paths::get($answer->json, $map->total)[1] : null;
        $first = $items[0] ?? null;

        return array_filter([
            'count' => count($items),
            'total' => Reader::count($total),
            'first' => $user !== null && is_array($first) ? Steps::user(Reader::user($user, $first, $connection)) : null,
        ], static fn(mixed $value): bool => $value !== null);
    }

    /**
     * What the catalogue's answer holds by the draft's packages part: how many packages, and each as read (once by its
     * key; one without a key left out).
     *
     * @return array{count: int, packages: list<array{key: string, title: string, total_bytes: int, days: int, ip_limit: int, price: string|null}>}|null
     */
    private static function catalogue(Answer $answer, PackagesMap $map): ?array
    {
        if (!$answer->isJson) {
            return null;
        }
        [$found, $items] = Paths::get($answer->json, $map->items);
        if (!$found || !is_array($items) || !array_is_list($items)) {
            return null;
        }
        $packages = [];
        foreach ($items as $item) {
            $package = is_array($item) ? Reader::package($map, $item) : null;
            if ($package !== null && !isset($packages[$package->key])) {
                $packages[$package->key] = Steps::package($package);
            }
        }

        return ['count' => count($packages), 'packages' => array_values($packages)];
    }

    /** The page size of a list's or a catalogue's answer part (`page_size`, 1 to ListMap::PAGE_MOST); null for none. */
    private static function pageSize(mixed $part): ?int
    {
        $size = is_array($part) ? $part['page_size'] ?? null : null;

        return is_int($size) && $size >= 1 && $size <= ListMap::PAGE_MOST ? $size : null;
    }
}
