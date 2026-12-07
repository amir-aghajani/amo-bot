<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Custom\Recipe\AnswerMatch;
use App\Modules\Providers\Drivers\Custom\Recipe\Auth;
use App\Modules\Providers\Drivers\Custom\Recipe\ConfigsAnswer;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\Recipe\Request;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\PanelConnection;

/**
 * ProviderInterface for «پنل سفارشی»: what the owner's recipe describes, on CustomClient. A client is a user by its
 * name; every write on one reads it first with the get request (a missing one is the contract's NotFoundException, and
 * `{{id}}` its id as get read it — a failure of that read sent no write: readBefore(); a request that needs an id get
 * did not read is never sent), and a create, update or rotation is read back with get, its own answer not read (a
 * failure of that read comes after the write: afterWrite()) — a create or update the panel left switched otherwise than
 * asked switched then. A write whose answer never came may have been done (ConnectionException), as may one the panel
 * failed with a 5xx. A web page where an answer should be — a web server's or a proxy's, for a route it does not know —
 * is never the panel's word (not even its "not found"): an unexpected answer, the panel out of reach.
 *
 * What the recipe lacks the shop does without: no enable/disable request — the update sent with the client's values
 * as get read them and the switch changed; no list — the sync asks client by client; no reset, rotate or configs — not
 * possible (UnsupportedOperationException); no test — the connection test reads a name that cannot exist and expects
 * the recipe's "not found". A term waiting for the first connection goes by `create_on_hold`/`update_on_hold`, else as
 * a deadline that far from now. There are no inbounds (a server is sold whole), no host status, and a link finds no
 * client (claims do not reach a custom server). The building blocks a test run steps through one request at a time
 * (CustomTrial) are public beside the contract. The panel's words a failure quotes are masked (CustomClient::masked()).
 */
final class CustomProvider implements ProviderInterface
{
    private const HINT_NOT_JSON = 'جواب پنل JSON نبود؛ آدرس پنل و مسیر این درخواست را بررسی کنید.';
    private const HINT_PAGE = 'به‌جای جواب API پنل یک صفحه وب برگشت؛ آدرس پنل و مسیر این درخواست را بررسی کنید.';
    private const HINT_NO_USER = 'جواب در «جای کاربر در جواب» کاربری نداشت؛ مسیرهای «خواندن جواب» را با «آزمایش کامل» بررسی کنید.';
    private const HINT_TWO = 'پنل برای یک نام کاربری دو کاربر نشان داد؛ کاربرهای این نام را در پنل بررسی کنید.';
    private const HINT_TEST = 'پنل برای نامی که وجود ندارد «کاربر پیدا نشد» نگفت؛ «خطاها › کاربر پیدا نشد» را در دستورها بررسی کنید.';
    private const HINT_TOKEN = 'پنل توکن را نپذیرفت؛ توکن API و دستور «ورود به پنل» را بررسی کنید.';
    private const HINT_SIGN_IN = 'پنل بدون ورود جواب نمی‌دهد؛ «ورود به پنل» را در دستورها تنظیم کنید.';

    /** A request that needs `{{id}}` while get read none: never sent (the request's label). */
    private const NO_ID = 'شناسه کاربر از جواب پنل خوانده نشد، اما درخواست «%s» به آن نیاز دارد؛ «خواندن جواب › شناسه کاربر» را بررسی کنید.';

    public function __construct(
        private readonly CustomClient $client,
        private readonly Recipe $recipe,
        private readonly PanelConnection $connection,
    ) {}

    /** The transport: a test run watches it, and signs in through it. */
    public function client(): CustomClient
    {
        return $this->client;
    }

    public function recipe(): Recipe
    {
        return $this->recipe;
    }

    // ---------------------------------------------------------------- the contract

    /**
     * The recipe's `test` request — a 2xx that passes its `ok` test —, else the get of a name that cannot exist, which
     * must come back as the recipe's "not found" — or, for a get that lists users (`many`), a list with none of that
     * name: proves the address, the sign-in and the get request.
     */
    public function testConnection(): void
    {
        $test = $this->recipe->request('test');
        if ($test !== null) {
            $this->passed($test, $this->send($test, Vars::panel()));

            return;
        }
        $get = $this->recipe->requests['get'];
        $nobody = $this->nobody();
        $answer = $this->send($get, Vars::named($nobody));
        if ($this->recipe->errors->notFound->matches($answer)) {
            return;
        }
        $this->passed($get, $answer);
        if ($this->recipe->user->many && $this->userOf($answer, $nobody) === null) {
            return;
        }

        throw new CustomApiException($get->method, $get->path, $answer->status, $this->words($answer), self::HINT_TEST);
    }

    public function status(): PanelStatus
    {
        throw new UnsupportedOperationException('A custom panel reports no host statistics.');
    }

    /** A custom server is sold whole. */
    public function listInbounds(): array
    {
        return [];
    }

    /** Whether the recipe says where a user's subscription link is. */
    public function servesSubscriptions(): bool
    {
        return $this->recipe->user->linkPath !== null;
    }

    /**
     * The create request, then the user read with get; one the panel left switched otherwise than wanted is switched
     * then (its failure, too, one after the write).
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        $this->create($spec);

        return $this->after($spec->name, $spec->enabled);
    }

    /**
     * The update request, then the user read with get; one the panel left switched otherwise than wanted — an update
     * that sends no switch, on a user switched off — is switched then (its failure, too, one after the write).
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $before = $this->before($spec->name);
        $this->update($spec, $before->id);

        return $this->after($spec->name, $spec->enabled);
    }

    public function rotateClientCredentials(string $name): ClientInfo
    {
        if ($this->recipe->request('rotate') === null) {
            throw new UnsupportedOperationException('This custom panel\'s recipe has no rotate request.');
        }
        $before = $this->before($name);
        $this->rotate($name, $before->id);

        return $this->after($name);
    }

    public function setClientEnabled(string $name, bool $enabled): void
    {
        $before = $this->before($name);
        if ($before->client->enabled !== $enabled) {
            $this->switched($before, $enabled);
        }
    }

    public function deleteClient(string $name): void
    {
        $before = $this->before($name);
        $this->remove($name, $before->id);
    }

    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        return $this->read($name)?->client;
    }

    /**
     * The list request's users. A total above the users given is a list not read at once: the sync then asks client by
     * client.
     *
     * @throws UnsupportedOperationException without a list request, or past the total
     */
    public function listClients(): array
    {
        if ($this->recipe->request('list') === null || $this->recipe->list === null) {
            throw new UnsupportedOperationException('This custom panel\'s recipe has no list request.');
        }
        ['users' => $users, 'total' => $total] = $this->listed();
        if ($total !== null && $total > count($users)) {
            throw new UnsupportedOperationException(sprintf('The custom panel lists %d of its %d users at once; they are asked for one by one.', count($users), $total));
        }

        $clients = [];
        foreach ($users as $user) {
            if ($user->client->name !== '' && !isset($clients[$user->client->name])) {
                $clients[$user->client->name] = $user->client;
            }
        }

        return array_values($clients);
    }

    /** No client: a recipe has no request finding a user by its link, so claims do not reach a custom server. */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        return null;
    }

    public function resetClientTraffic(string $name): void
    {
        if ($this->recipe->request('reset') === null) {
            throw new UnsupportedOperationException('This custom panel\'s recipe has no reset request.');
        }
        $before = $this->before($name);
        $this->reset($name, $before->id);
    }

    /** The configs get reads (`user.configs`), else the configs request's (`configs_answer`). */
    public function configsOf(string $name): array
    {
        if ($this->recipe->user->configsPath !== null) {
            return ($this->read($name) ?? throw new NotFoundException("The custom panel has no user \"{$name}\"."))->configs ?? [];
        }
        $request = $this->recipe->request('configs');
        if ($request === null) {
            throw new UnsupportedOperationException('This custom panel\'s recipe says nowhere where a user\'s configs are.');
        }

        return $this->configs($name, $request->uses('id') ? $this->before($name)->id : null);
    }

    // ---------------------------------------------------------------- one request each (a test run's steps)

    /**
     * The create request for `$spec` — its on-hold form for a term waiting for the first connection, when the recipe
     * has one. A refusal the recipe reads as the name taken is the 409 the shop takes for one.
     *
     * @throws ProviderException
     */
    public function create(ClientSpec $spec): void
    {
        [$request, $onHold] = $this->termed('create', $spec);
        $answer = $this->send($request, Vars::client($spec, $this->recipe->values, null, $onHold));
        if ($this->recipe->errors->taken?->matches($answer) === true) {
            throw CustomApiException::taken($request, $this->words($answer));
        }
        $this->passed($request, $answer);
    }

    /**
     * The user `$name` as get reads it; null when the recipe's "not found" says so, or a list (`many`) has none of its
     * name. Two by its name are a failure about this answer alone (no server down).
     *
     * @throws ProviderException
     */
    public function read(string $name): ?UserReading
    {
        $get = $this->recipe->requests['get'];
        $answer = $this->send($get, Vars::named($name));
        if ($this->recipe->errors->notFound->matches($answer)) {
            return null;
        }
        $this->passed($get, $answer);

        return $this->userOf($answer, $name);
    }

    /**
     * The update request for `$spec` (its on-hold form when there is one), `{{id}}` being `$id`.
     *
     * @throws ProviderException
     */
    public function update(ClientSpec $spec, mixed $id, string ...$unknown): void
    {
        [$request, $onHold] = $this->termed('update', $spec);
        $this->passed($request, $this->send($request, Vars::client($spec, $this->recipe->values, $id, $onHold)->unknown(...$unknown)));
    }

    /**
     * The user switched: the enable or disable request, else the update with the user's values as `$before` has them
     * and the switch changed — what the shop did not read (the comment, the Telegram id, a device limit the recipe does
     * not read) left out of its body, never sent blank.
     *
     * @throws ProviderException
     */
    public function switched(UserReading $before, bool $enabled): void
    {
        $name = $before->client->name;
        $request = $this->recipe->request($enabled ? 'enable' : 'disable');
        if ($request !== null) {
            $this->passed($request, $this->send($request, Vars::named($name, $before->id)));

            return;
        }
        $client = $before->client;
        $unknown = $client->ipLimit === null ? ['comment', 'telegram_id', 'ip_limit'] : ['comment', 'telegram_id'];
        $this->update(new ClientSpec(name: $name, totalBytes: $client->totalBytes, expiry: $client->expiry, ipLimit: $client->ipLimit ?? 0, enabled: $enabled), $before->id, ...$unknown);
    }

    /** @throws ProviderException */
    public function reset(string $name, mixed $id): void
    {
        $request = $this->recipe->request('reset') ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no reset request.');
        $this->passed($request, $this->send($request, Vars::named($name, $id)));
    }

    /** @throws ProviderException */
    public function rotate(string $name, mixed $id): void
    {
        $request = $this->recipe->request('rotate') ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no rotate request.');
        $this->passed($request, $this->send($request, Vars::named($name, $id)));
    }

    /**
     * The delete request; one answered as the recipe's "not found" is a user gone already.
     *
     * @throws NotFoundException|ProviderException
     */
    public function remove(string $name, mixed $id): void
    {
        $request = $this->recipe->requests['delete'];
        $answer = $this->send($request, Vars::named($name, $id));
        if (!$answer->succeeded() && $this->recipe->errors->notFound->matches($answer)) {
            throw new NotFoundException("The custom panel has no user \"{$name}\".");
        }
        $this->passed($request, $answer);
    }

    /**
     * The list request's users, and the total the panel says it has when the recipe maps one.
     *
     * @return array{users: list<UserReading>, total: int|null}
     * @throws ProviderException
     */
    public function listed(): array
    {
        $request = $this->recipe->request('list') ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no list request.');
        $map = $this->recipe->list ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no list request.');
        $answer = $this->send($request, Vars::panel());
        $this->passed($request, $answer);
        $json = $this->json($request, $answer);
        [$found, $items] = Paths::get($json, $map->items);
        if (!$found || !is_array($items) || !array_is_list($items)) {
            throw CustomApiException::refused($request, $answer->status, 'the answer has no list of users where the recipe says');
        }
        $users = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $users[] = Reader::user($this->recipe->user, $item, $this->connection);
            }
        }
        $total = null;
        if ($map->total !== null) {
            [$counted, $value] = Paths::get($json, $map->total);
            $total = $counted ? Reader::count($value) : null;
        }

        return ['users' => $users, 'total' => $total];
    }

    /**
     * The configs request's links for `$name` (`{{id}}` being `$id`), read as `configs_answer` says.
     *
     * @return list<string>
     * @throws NotFoundException|ProviderException
     */
    public function configs(string $name, mixed $id): array
    {
        $request = $this->recipe->request('configs') ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no configs request.');
        $answer = $this->send($request, Vars::named($name, $id));
        if (!$answer->succeeded() && $this->recipe->errors->notFound->matches($answer)) {
            throw new NotFoundException("The custom panel has no user \"{$name}\".");
        }
        $this->passed($request, $answer);
        $format = $this->recipe->configsAnswer;
        if ($format === null || $format->format === ConfigsAnswer::TEXT) {
            return ConfigLinks::fromBody($answer->body);
        }

        return Reader::configs(Paths::get($this->json($request, $answer), $format->path)[1]);
    }

    /** A name no user has: what the connection test reads, the panel's rule followed. */
    public function nobody(): string
    {
        return $this->fresh('amonone', 6);
    }

    /**
     * A name of `$prefix` and `$bytes` random bytes in hex, as the panel's rule takes it — the prefix cut first where
     * its length is short, so the random part stays and two runs never share a name.
     */
    public function fresh(string $prefix, int $bytes): string
    {
        $random = bin2hex(random_bytes($bytes));
        $room = $this->recipe->names->max === null ? null : max(0, $this->recipe->names->max - strlen($random));

        return $this->recipe->names->fit(($room === null ? $prefix : substr($prefix, 0, $room)) . $random);
    }

    // ---------------------------------------------------------------- internals

    /**
     * The user `$name` read before a write on it: missing is the contract's NotFoundException, and a failure of the read
     * sent no write.
     *
     * @throws NotFoundException|ProviderException
     */
    private function before(string $name): UserReading
    {
        return ProviderException::readBefore(fn(): UserReading => $this->read($name) ?? throw new NotFoundException("The custom panel has no user \"{$name}\"."));
    }

    /**
     * The user `$name` read back after a write — switched as `$enabled` says when it is given and the panel left it
     * otherwise, and read again —: any failure of it — none there among them — comes after the write.
     *
     * @throws ProviderException
     */
    private function after(string $name, ?bool $enabled = null): ClientInfo
    {
        $get = $this->recipe->requests['get'];
        try {
            $user = $this->read($name) ?? throw new CustomApiException($get->method, $get->path, 200, 'the user is not there after it was written', self::HINT_NO_USER);
            if ($enabled !== null && $user->client->enabled !== $enabled) {
                $this->switched($user, $enabled);
                $user = $this->read($name) ?? $user;
            }
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }

        return $user->client;
    }

    /**
     * The request for `$spec`'s term: `$key`'s on-hold form for a term waiting for the first connection, when the recipe
     * has it; else `$key` itself.
     *
     * @return array{Request, bool}
     */
    private function termed(string $key, ClientSpec $spec): array
    {
        $onHold = $spec->expiry->pendingSeconds() !== null ? $this->recipe->request("{$key}_on_hold") : null;

        return $onHold !== null ? [$onHold, true] : [$this->recipe->requests[$key], false];
    }

    /**
     * `$request` sent written with `$vars` — never one that needs `{{id}}` while get read none: a failure before any
     * write, in the owner's words (NO_ID), rather than a request to the wrong address (`/api/users/`).
     *
     * @throws ProviderException
     */
    private function send(Request $request, Vars $vars): Answer
    {
        if ($request->uses('id') && trim($vars->text('id')) === '') {
            throw (new ProviderException(sprintf(self::NO_ID, $request->label())))->beforeWrite();
        }

        return $this->client->send($request, $vars);
    }

    /**
     * Hold `$answer` to what `$request` must answer: no redirect, a status the sign-in passed, a 2xx, and its `ok` test.
     * A failure that is a web page is no word of the panel's (an unexpected answer: the panel out of reach), never a
     * refusal; a 2xx one passes unless its `ok` test needs JSON, as a read does — a panel of pages may answer a write
     * with one.
     *
     * @throws ProviderException
     */
    private function passed(Request $request, Answer $answer): void
    {
        if ($answer->redirects()) {
            throw new UnexpectedResponseException($answer->status, location: $this->client->masked($answer->location), hint: 'معمولا https به‌جای http، یا آدرس دیگری برای پنل.');
        }
        if ($answer->status === 401) {
            throw match ($this->recipe->auth->mode) {
                Auth::TOKEN => AuthenticationException::rejectedToken(401, self::HINT_TOKEN),
                Auth::LOGIN => AuthenticationException::sessionRejected(401),
                default => new AuthenticationException('The panel asks for a sign-in (HTTP 401).', AuthenticationFailure::Missing, $this->words($answer), self::HINT_SIGN_IN, httpStatus: 401),
            };
        }
        if (!$answer->succeeded() && AnswerMatch::isPage($answer)) {
            throw new UnexpectedResponseException($answer->status, $this->client->masked($answer->excerpt()), hint: self::HINT_PAGE . ' (' . $request->label() . ')');
        }
        if (!$answer->succeeded() || ($request->ok !== null && !$request->ok->holds($this->json($request, $answer)))) {
            throw CustomApiException::refused($request, $answer->status, $this->words($answer));
        }
    }

    /**
     * The answer's JSON; an answer that is no JSON is no data.
     *
     * @throws UnexpectedResponseException
     */
    private function json(Request $request, Answer $answer): mixed
    {
        if (!$answer->isJson) {
            throw new UnexpectedResponseException($answer->status, $this->client->masked($answer->excerpt()), hint: self::HINT_NOT_JSON . ' (' . $request->label() . ')');
        }

        return $answer->json;
    }

    /** The panel's own words in `$answer` (the recipe's `errors.message`), every secret masked: what a failure quotes. */
    private function words(Answer $answer): string
    {
        return $this->client->masked(Words::of($answer, $this->recipe->errors->message));
    }

    /**
     * The user `$name` in get's answer: at the recipe's `root` — with `many`, the item of its name among a list (none:
     * null) — and held to its name.
     *
     * @throws ProviderException
     */
    private function userOf(Answer $answer, string $name): ?UserReading
    {
        $get = $this->recipe->requests['get'];
        $map = $this->recipe->user;
        [$found, $root] = Paths::get($this->json($get, $answer), $map->root);
        if (!$found || !is_array($root)) {
            throw new CustomApiException($get->method, $get->path, $answer->status, 'the answer has no user where the recipe says', self::HINT_NO_USER);
        }
        if (!$map->many) {
            $user = Reader::user($map, $root, $this->connection);
            if (strcasecmp($user->client->name, $name) !== 0) {
                throw new CustomApiException($get->method, $get->path, $answer->status, 'the answer is of another user than the one asked for', self::HINT_NO_USER);
            }

            return $user;
        }
        if (!array_is_list($root)) {
            throw new CustomApiException($get->method, $get->path, $answer->status, 'the answer has no list of users where the recipe says', self::HINT_NO_USER);
        }
        $named = self::named($root, $map->name, $name, exact: true) ?: self::named($root, $map->name, $name, exact: false);
        if (count($named) > 1) {
            throw new CustomApiException($get->method, $get->path, $answer->status, 'two users by the one name asked for', self::HINT_TWO);
        }

        return $named === [] ? null : Reader::user($map, $named[0], $this->connection);
    }

    /**
     * The items of `$list` whose name (at `$path`) is `$name` — as written, or any case.
     *
     * @param list<mixed> $list
     * @return list<array<mixed>>
     */
    private static function named(array $list, string $path, string $name, bool $exact): array
    {
        $named = [];
        foreach ($list as $item) {
            [, $value] = is_array($item) ? Paths::get($item, $path) : [false, null];
            if (is_array($item) && is_scalar($value) && ($exact ? (string) $value === $name : strcasecmp((string) $value, $name) === 0)) {
                $named[] = $item;
            }
        }

        return $named;
    }
}
