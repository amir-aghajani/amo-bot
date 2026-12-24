<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Modules\Providers\Contracts\EndsInTime;
use App\Modules\Providers\Contracts\HasBalance;
use App\Modules\Providers\Contracts\PackagePanel;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Custom\Recipe\AnswerMatch;
use App\Modules\Providers\Drivers\Custom\Recipe\Auth;
use App\Modules\Providers\Drivers\Custom\Recipe\ConfigsAnswer;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\Recipe\Request;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\PanelConnection;
use App\Support\Persian;

/**
 * ProviderInterface for «پنل سفارشی»: what the owner's recipe describes, on CustomClient. A client is a user by its
 * name; every write on one reads it first with the get request (a missing one is the contract's NotFoundException, and
 * `{{id}}` and `{{second_id}}` what get read — a failure of that read sent no write: readBefore(); a request that needs
 * one get did not read is never sent), and a create, update, rotation, renewal or days added is read back with get, its
 * own answer not read (a failure of that read comes after the write: afterWrite()) — a create or update the panel left
 * switched otherwise than asked switched then. A write whose answer never came may have been done (ConnectionException),
 * as may one the panel failed with a 5xx or answered with a redirect or a success the recipe cannot read; none is ever
 * sent again (only a refusal of a kept sign-in, which took nothing, is: CustomClient). A web page where an answer should be — a web server's or a proxy's, for a route it does
 * not know — is never the panel's word (not even its "not found"): an unexpected answer, the panel out of reach.
 *
 * What the recipe lacks the shop does without: no enable/disable request — the update sent with the client's values
 * as get read them and the switch changed; no list — the sync asks client by client; no reset, rotate or configs — not
 * possible (UnsupportedOperationException); no test — the connection test reads a name that cannot exist and expects
 * the recipe's "not found". A term waiting for the first connection goes by `create_on_hold`/`update_on_hold`, else as
 * a deadline that far from now. A list or a catalogue that pages is asked page after page (PAGES_MOST at most).
 *
 * A package panel's recipe (Recipe::sellsPackages(), PackagePanel) sells the panel's packages: they are its inbounds
 * (listInbounds()), a client is made on one, renewed by buying one again and given days by its own request; its update
 * changes details alone, and without one an update is a read (and a switch). A create's or renewal's refusal the recipe
 * reads as the shop's credit on the panel too low is said so (CustomApiException::noCreditFor()); days added buy
 * nothing. Where the recipe gives a user's username and password (`user.credentials`, or a secret the shop makes:
 * `{{secret}}`), the client carries them — the secret a create or rotation sent as its password when the panel shows
 * none (withSecret()).
 *
 * There is no host status, and a link finds no client (claims do not reach a custom server). The building blocks a test
 * run steps through one request at a time (CustomTrial) are public beside the contract. The panel's words a failure
 * quotes are masked (CustomClient::masked()).
 */
final class CustomProvider implements ProviderInterface, PackagePanel, HasBalance, EndsInTime
{
    /** The most pages of a list or a catalogue asked for: past them, a list is read client by client. */
    public const PAGES_MOST = 100;

    private const HINT_NOT_JSON = 'جواب پنل JSON نبود؛ آدرس پنل و مسیر این درخواست را بررسی کنید.';
    private const HINT_PAGE = 'به جای جواب API پنل یک صفحه وب برگشت؛ آدرس پنل و مسیر این درخواست را بررسی کنید.';
    private const HINT_NO_USER = 'جواب در «جای کاربر در جواب» کاربری نداشت؛ مسیرهای «خواندن جواب» را با «آزمایش کامل» بررسی کنید.';
    private const HINT_TWO = 'پنل برای یک نام کاربری دو کاربر نشان داد؛ کاربرهای این نام را در پنل بررسی کنید.';
    private const HINT_TEST = 'برای آزمایش اتصال، عمدا نامی ساختگی با «خواندن کاربر» خوانده شد و پنل به جای «کاربر پیدا نشد» جواب موفق داد؛ «خطاها › کاربر پیدا نشد» را مطابق جواب پنل برای نامی که وجود ندارد تنظیم کنید. «آزمایش کامل» درخواست و جواب پنل را نشان می‌دهد.';

    /** The connection test's get answered a list for its made-up name while the recipe reads one user there. */
    private const HINT_TEST_LIST = 'برای آزمایش اتصال، عمدا نامی ساختگی با «خواندن کاربر» خوانده شد و پنل یک لیست برگرداند؛ اگر این درخواست جستجوی کاربرهاست، در «خواندن جواب» گزینه «در این جا لیستی از کاربرهاست؛ کاربر با نامش پیدا می‌شود» را روشن کنید.';

    /** As HINT_TEST_LIST, the list deeper in the answer than where the recipe reads its user (the path, twice). */
    private const HINT_TEST_LIST_AT = 'برای آزمایش اتصال، عمدا نامی ساختگی با «خواندن کاربر» خوانده شد و پنل در %s یک لیست برگرداند؛ اگر این درخواست جستجوی کاربرهاست، در «خواندن جواب» «جای کاربر در جواب» را %s بگذارید و گزینه «در این جا لیستی از کاربرهاست؛ کاربر با نامش پیدا می‌شود» را روشن کنید.';

    /**
     * The connection test's get answered an empty list for its made-up name while the recipe reads one user there: a
     * search that found no one, or an error's empty list — both said.
     */
    private const HINT_TEST_EMPTY = 'برای آزمایش اتصال، عمدا نامی ساختگی با «خواندن کاربر» خوانده شد و پنل یک لیست خالی برگرداند؛ اگر این درخواست جستجوی کاربرهاست، در «خواندن جواب» گزینه «در این جا لیستی از کاربرهاست؛ کاربر با نامش پیدا می‌شود» را روشن کنید، وگرنه «خطاها › کاربر پیدا نشد» را مطابق همین جواب تنظیم کنید.';

    /** As HINT_TEST_EMPTY, the empty list deeper in the answer than where the recipe reads its user (the path, twice). */
    private const HINT_TEST_EMPTY_AT = 'برای آزمایش اتصال، عمدا نامی ساختگی با «خواندن کاربر» خوانده شد و پنل در %s یک لیست خالی برگرداند؛ اگر این درخواست جستجوی کاربرهاست، در «خواندن جواب» «جای کاربر در جواب» را %s بگذارید و گزینه «در این جا لیستی از کاربرهاست؛ کاربر با نامش پیدا می‌شود» را روشن کنید، وگرنه «خطاها › کاربر پیدا نشد» را مطابق همین جواب تنظیم کنید.';

    /** How deep in an answer the connection test looks for a list its recipe reads as one user. */
    private const LIST_DEPTH = 3;

    /** The most of an answer's keys the connection test's failure names. */
    private const SHAPE_KEYS = 6;
    private const HINT_TOKEN = 'پنل توکن را نپذیرفت؛ توکن API و دستور «ورود به پنل» را بررسی کنید.';
    private const HINT_SIGN_IN = 'پنل بدون ورود جواب نمی‌دهد؛ «ورود به پنل» را در دستورها تنظیم کنید.';
    private const HINT_BASIC = 'پنل نام کاربری و رمز را نپذیرفت؛ نام کاربری و رمز یک ادمین پنل را در فرم سرور بدهید.';
    private const HINT_PAGES = 'پنل بیش از %s صفحه پکیج نشان داد؛ «پکیج‌های هر صفحه» را در دستورها بزرگ‌تر کنید.';

    /** A request that needs `{{id}}` while get read none: never sent (the request's label). */
    private const NO_ID = 'شناسه کاربر از جواب پنل خوانده نشد، اما درخواست «%s» به آن نیاز دارد؛ «خواندن جواب › شناسه کاربر» را بررسی کنید.';

    /** A get that lists users, cut short, without the one asked for: no word that it is gone (no server down either). */
    private const CUT = 'پنل کاربرهای بیشتری از آنچه در جواب آمده با این نام دارد و کاربر در جواب نبود؛ نمی‌شود گفت کاربر حذف شده است.';

    /** A request that needs `{{second_id}}` while get read none: never sent (the request's label). */
    private const NO_SECOND_ID = 'شناسه دوم کاربر از جواب پنل خوانده نشد، اما درخواست «%s» به آن نیاز دارد؛ «خواندن جواب › شناسه دوم» را بررسی کنید.';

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

    public function within(?int $seconds): void
    {
        $this->client->until($seconds);
    }

    public function ranOutOfTime(ProviderException $e): bool
    {
        return $this->client->ranOut($e);
    }

    // ---------------------------------------------------------------- the contract

    /**
     * The recipe's `test` request — a 2xx that passes its `ok` test —, else the get of a name that cannot exist, which
     * must come back as the recipe's "not found" — or, for a get that lists users (`many`), a list with none of that
     * name: proves the address, the sign-in and the get request. Any other 2xx fails, saying the name was made up on
     * purpose and what came back by its shape (a list read as one user: the switch to turn on).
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
        $words = $this->words($answer);
        $map = $this->recipe->user;
        // The answer again with its objects kept apart from its lists (an empty `{}` is no list): only to word the failure.
        $tree = $answer->isJson ? json_decode(trim($answer->body)) : null;
        [$found, $root] = $answer->isJson ? self::treeAt($tree, $map->root) : [false, null];
        $list = !$map->many && $found ? self::listIn($root, $map->name) : null;
        $hint = self::HINT_TEST;
        if ($list !== null) {
            [$at, $filled] = $list;
            $path = Problems::latin($map->root === '' ? $at : rtrim($map->root . '.' . $at, '.'));
            $hint = match (true) {
                $at === '' => $filled ? self::HINT_TEST_LIST : self::HINT_TEST_EMPTY,
                default => $filled ? sprintf(self::HINT_TEST_LIST_AT, $path, $path) : sprintf(self::HINT_TEST_EMPTY_AT, $path, $path),
            };
        }

        throw new CustomApiException($get->method, $get->path, $answer->status, $words !== '' ? $words : self::shape($answer, $tree), $hint);
    }

    public function status(): PanelStatus
    {
        throw new UnsupportedOperationException('A custom panel reports no host statistics.');
    }

    /** A package panel's packages (packages()); none elsewhere — a custom server is sold whole. */
    public function listInbounds(): array
    {
        return $this->recipe->sellsPackages() ? $this->packages() : [];
    }

    /** Whether the recipe says where a user's subscription link is. */
    public function servesSubscriptions(): bool
    {
        return $this->recipe->user->linkPath !== null;
    }

    /**
     * The create request — on a package panel, on the one package `$inboundKeys` names, `$spec`'s terms left to it —,
     * then the user read with get; one the panel left switched otherwise than wanted is switched then (its failure, too,
     * one after the write).
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        $package = null;
        if ($this->recipe->sellsPackages()) {
            if (count($inboundKeys) !== 1) {
                throw (new ProviderException('A package panel\'s client is made on exactly one of its packages.'))->beforeWrite();
            }
            $package = $inboundKeys[0];
        }
        $secret = $this->create($spec, $package);

        return $this->after($spec->name, $spec->enabled, $secret);
    }

    /**
     * The update request, then the user read with get; one the panel left switched otherwise than wanted — an update
     * that sends no switch, on a user switched off — is switched then (its failure, too, one after the write). A package
     * panel's update sends its details alone; without one, the user is read, and switched when it is not as wanted.
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $before = $this->before($spec->name);
        // Only a package panel's recipe may lack it.
        if ($this->recipe->request('update') === null) {
            if ($before->client->enabled === $spec->enabled) {
                return $before->client;
            }
            $this->switched($before, $spec->enabled);

            return $this->after($spec->name);
        }
        $this->update($spec, $before->id, $before->secondId);

        return $this->after($spec->name, $spec->enabled);
    }

    public function rotateClientCredentials(string $name): ClientInfo
    {
        if ($this->recipe->request('rotate') === null) {
            throw new UnsupportedOperationException('This custom panel\'s recipe has no rotate request.');
        }
        $before = $this->before($name);
        $secret = $this->rotate($name, $before->id, $before->secondId);

        return $this->after($name, secret: $secret);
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
        $this->remove($name, $before->id, $before->secondId);
    }

    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        return $this->read($name)?->client;
    }

    /**
     * The list request's users. A total above the users given, or an answer too large for the host's memory, is a list not
     * read at once: the sync then asks client by client.
     *
     * @throws UnsupportedOperationException without a list request, past the total, or for an answer too large
     */
    public function listClients(): array
    {
        if ($this->recipe->request('list') === null || $this->recipe->list === null) {
            throw new UnsupportedOperationException('This custom panel\'s recipe has no list request.');
        }
        try {
            ['users' => $users, 'total' => $total] = $this->listed();
        } catch (ResponseTooLargeException $e) {
            throw new UnsupportedOperationException("{$e->getMessage()} The custom panel's users are asked for one by one.", 0, $e);
        }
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
        $this->reset($name, $before->id, $before->secondId);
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
        if (!$request->uses('id') && !$request->uses('second_id')) {
            return $this->configs($name, null);
        }
        $before = $this->before($name);

        return $this->configs($name, $before->id, $before->secondId);
    }

    /**
     * The renew request buying package `$packageKey` again for the user `$name` — read first —, then the user read with
     * get (the panel may have queued it: what it shows is what is answered). Never sent twice: a lost answer may have
     * bought it.
     */
    public function renewClient(string $name, string $packageKey): ClientInfo
    {
        if ($this->recipe->request('renew') === null) {
            throw new UnsupportedOperationException('This custom panel\'s recipe sells no packages.');
        }
        $before = $this->before($name);
        $this->renew($name, $before->id, $before->secondId, $packageKey);

        return $this->after($name);
    }

    /** The add-days request for the user `$name` — read first —, then the user read with get. Never sent twice. */
    public function addDays(string $name, int $days): ClientInfo
    {
        if ($this->recipe->request('add_days') === null) {
            throw new UnsupportedOperationException('This custom panel\'s recipe has no add-days request.');
        }
        $before = $this->before($name);
        $this->extend($name, $before->id, $before->secondId, $days);

        return $this->after($name);
    }

    /**
     * The shop's account on the panel as the «اعتبار پنل» request says it: what is left to spend (the panel's own
     * number, as it writes it; null when it says none) and whether it is blocked from selling. Null without the request.
     *
     * @return array{available: string|null, blocked: bool}|null
     * @throws ProviderException
     */
    public function balance(): ?array
    {
        $request = $this->recipe->request('balance');
        $map = $this->recipe->balance;
        if ($request === null || $map === null) {
            return null;
        }
        $answer = $this->send($request, Vars::panel());
        $this->passed($request, $answer);

        return Reader::balance($map, $this->json($request, $answer));
    }

    // ---------------------------------------------------------------- one request each (a test run's steps)

    /**
     * The create request for `$spec` — its on-hold form for a term waiting for the first connection, when the recipe
     * has one; on a package panel, on package `$package` —, with a new secret when it sends `{{secret}}`. A refusal the
     * recipe reads as the name taken is the 409 the shop takes for one; one it reads as no credit is said so.
     *
     * @return string|null The secret it sent: the user's password
     * @throws ProviderException
     */
    public function create(ClientSpec $spec, ?string $package = null): ?string
    {
        [$request, $onHold] = $this->termed('create', $spec);
        $secret = $this->secretFor($request);
        $vars = Vars::client($spec, $this->recipe->values, null, $onHold);
        $vars = $package !== null ? $vars->withPackage($package) : $vars;
        $answer = $this->send($request, $secret !== null ? $vars->withSecret($secret) : $vars);
        if ($this->recipe->errors->taken?->matches($answer) === true) {
            throw CustomApiException::taken($request, $this->words($answer));
        }
        $this->bought($request, $answer);

        return $secret;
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
     * The update request for `$spec` (its on-hold form when there is one), `{{id}}` being `$id` and `{{second_id}}`
     * `$secondId`; `$unknown` left out of its body.
     *
     * @throws ProviderException
     */
    public function update(ClientSpec $spec, mixed $id, mixed $secondId = null, string ...$unknown): void
    {
        [$request, $onHold] = $this->termed('update', $spec);
        $this->passed($request, $this->send($request, Vars::client($spec, $this->recipe->values, $id, $onHold)->withSecondId($secondId)->unknown(...$unknown)));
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
            $this->passed($request, $this->send($request, Vars::named($name, $before->id)->withSecondId($before->secondId)));

            return;
        }
        $client = $before->client;
        $unknown = $client->ipLimit === null ? ['comment', 'telegram_id', 'ip_limit'] : ['comment', 'telegram_id'];
        $this->update(new ClientSpec(name: $name, totalBytes: $client->totalBytes, expiry: $client->expiry, ipLimit: $client->ipLimit ?? 0, enabled: $enabled), $before->id, $before->secondId, ...$unknown);
    }

    /** @throws ProviderException */
    public function reset(string $name, mixed $id, mixed $secondId = null): void
    {
        $request = $this->recipe->request('reset') ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no reset request.');
        $this->passed($request, $this->send($request, Vars::named($name, $id)->withSecondId($secondId)));
    }

    /**
     * The rotate request, with a new secret when it sends `{{secret}}`.
     *
     * @return string|null The secret it sent: the user's new password
     * @throws ProviderException
     */
    public function rotate(string $name, mixed $id, mixed $secondId = null): ?string
    {
        $request = $this->recipe->request('rotate') ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no rotate request.');
        $secret = $this->secretFor($request);
        $vars = Vars::named($name, $id)->withSecondId($secondId);
        $this->passed($request, $this->send($request, $secret !== null ? $vars->withSecret($secret) : $vars));

        return $secret;
    }

    /**
     * The renew request: package `$package` bought again for the user. A refusal the recipe reads as no credit is said
     * so.
     *
     * @throws ProviderException
     */
    public function renew(string $name, mixed $id, mixed $secondId, string $package): void
    {
        $request = $this->recipe->request('renew') ?? throw new UnsupportedOperationException('This custom panel\'s recipe sells no packages.');
        $this->bought($request, $this->send($request, Vars::named($name, $id)->withSecondId($secondId)->withPackage($package)));
    }

    /**
     * The add-days request: `$days` whole days (one at least) added to the user's term. It buys nothing: a refusal is
     * the panel's own, in its words — never read as no credit.
     *
     * @throws ProviderException
     */
    public function extend(string $name, mixed $id, mixed $secondId, int $days): void
    {
        $request = $this->recipe->request('add_days') ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no add-days request.');
        if ($days < 1) {
            throw new \InvalidArgumentException('Days are added one at least.');
        }
        $this->passed($request, $this->send($request, Vars::named($name, $id)->withSecondId($secondId)->withAddDays($days)));
    }

    /**
     * The delete request; one answered as the recipe's "not found" is a user gone already.
     *
     * @throws NotFoundException|ProviderException
     */
    public function remove(string $name, mixed $id, mixed $secondId = null): void
    {
        $request = $this->recipe->requests['delete'];
        $answer = $this->send($request, Vars::named($name, $id)->withSecondId($secondId));
        if (!$answer->succeeded() && $this->recipe->errors->notFound->matches($answer)) {
            throw new NotFoundException("The custom panel has no user \"{$name}\".");
        }
        $this->passed($request, $answer);
    }

    /**
     * The list request's users — page after page while it pages —, and the total the panel says it has when the recipe
     * maps one; a list past PAGES_MOST pages without a total has one of PHP_INT_MAX: more than any list gives.
     *
     * @return array{users: list<UserReading>, total: int|null}
     * @throws ProviderException
     */
    public function listed(): array
    {
        $request = $this->recipe->request('list') ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no list request.');
        $map = $this->recipe->list ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no list request.');
        [$items, $total, $past] = $this->pages($request, $map->pageSize, function (Answer $answer) use ($request, $map): array {
            $this->passed($request, $answer);
            $json = $this->json($request, $answer);
            $items = self::items($request, $answer, $json, $map->items, 'users');
            $total = null;
            if ($map->total !== null) {
                [$counted, $value] = Paths::get($json, $map->total);
                $total = $counted ? Reader::count($value) : null;
            }

            return [$items, $total];
        });
        $users = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $users[] = $this->withSecret(Reader::user($this->recipe->user, $item, $this->connection), null);
            }
        }

        return ['users' => $users, 'total' => $past && $total === null ? PHP_INT_MAX : $total];
    }

    /**
     * The list request's first page alone, held to be a list of users where the recipe says: what proves the panel is at
     * the address given when nothing else does (CustomWaiver).
     *
     * @throws ProviderException
     */
    public function tryList(): void
    {
        $request = $this->recipe->request('list') ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no list request.');
        $map = $this->recipe->list ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no list request.');
        $answer = $this->send($request, $request->paged() && $map->pageSize !== null ? Vars::page(1, $map->pageSize) : Vars::panel());
        $this->passed($request, $answer);
        self::items($request, $answer, $this->json($request, $answer), $map->items, 'users');
    }

    /**
     * A package panel's packages, as the «خواندن پکیج‌ها» request answers them — page after page while it pages —, each
     * once (by its key). More than PAGES_MOST pages is a failure: the catalogue is never taken in part.
     *
     * @return list<InboundInfo>
     * @throws ProviderException
     */
    public function packages(): array
    {
        $request = $this->recipe->request('packages');
        $map = $this->recipe->packages;
        if ($request === null || $map === null) {
            throw new UnsupportedOperationException('This custom panel\'s recipe sells no packages.');
        }
        [$items, , $past] = $this->pages($request, $map->pageSize, function (Answer $answer) use ($request, $map): array {
            $this->passed($request, $answer);

            return [self::items($request, $answer, $this->json($request, $answer), $map->items, 'packages'), null];
        });
        if ($past) {
            throw new CustomApiException($request->method, $request->path, 200, 'more pages of packages than the shop reads', sprintf(self::HINT_PAGES, Persian::digits(self::PAGES_MOST)));
        }
        $packages = [];
        foreach ($items as $item) {
            $package = is_array($item) ? Reader::package($map, $item) : null;
            if ($package !== null && !isset($packages[$package->key])) {
                $packages[$package->key] = $package;
            }
        }

        return array_values($packages);
    }

    /**
     * The configs request's links for `$name` (`{{id}}` being `$id`, `{{second_id}}` `$secondId`), read as
     * `configs_answer` says.
     *
     * @return list<string>
     * @throws NotFoundException|ProviderException
     */
    public function configs(string $name, mixed $id, mixed $secondId = null): array
    {
        $request = $this->recipe->request('configs') ?? throw new UnsupportedOperationException('This custom panel\'s recipe has no configs request.');
        $answer = $this->send($request, Vars::named($name, $id)->withSecondId($secondId));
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

    /**
     * `$user` with the username and password its customer gets, on a recipe that gives them — it says where they are
     * (`user.credentials`), or makes the secret (`secret`): a username without a path the shop's name; a password
     * without one, or read blank, `$secret` — what the request just made sent —, else none (the shop keeps the one it
     * has). As it is elsewhere.
     */
    public function withSecret(UserReading $user, ?string $secret): UserReading
    {
        $map = $this->recipe->user->credentials;
        if ($map === null && $this->recipe->secret === null) {
            return $user;
        }
        $read = $user->client->credentials;
        $username = $map === null ? ($user->client->name !== '' ? $user->client->name : null) : $read?->username;
        $client = $user->client;

        return new UserReading(new ClientInfo(
            name: $client->name,
            enabled: $client->enabled,
            uploadBytes: $client->uploadBytes,
            downloadBytes: $client->downloadBytes,
            totalBytes: $client->totalBytes,
            expiry: $client->expiry,
            subscriptionUrl: $client->subscriptionUrl,
            online: $client->online,
            lastOnlineAt: $client->lastOnlineAt,
            ipLimit: $client->ipLimit,
            credentials: new Credentials($username, $read->password ?? $secret),
        ), $user->id, $user->configs, $user->read, $user->secondId);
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
     * otherwise, and read again; with the password `$secret` the write sent when the panel shows none —: any failure of
     * it — none there among them — comes after the write.
     *
     * @throws ProviderException
     */
    private function after(string $name, ?bool $enabled = null, ?string $secret = null): ClientInfo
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

        return $this->withSecret($user, $secret)->client;
    }

    /**
     * The request for `$spec`'s term: `$key`'s on-hold form for a term waiting for the first connection, when the recipe
     * has it; else `$key` itself — none for a package panel's recipe without an update.
     *
     * @return array{Request, bool}
     * @throws UnsupportedOperationException
     */
    private function termed(string $key, ClientSpec $spec): array
    {
        $onHold = $spec->expiry->pendingSeconds() !== null ? $this->recipe->request("{$key}_on_hold") : null;

        return $onHold !== null ? [$onHold, true] : [$this->recipe->request($key) ?? throw new UnsupportedOperationException("This custom panel's recipe has no {$key} request."), false];
    }

    /**
     * The list at `$path` in `$json`, `$request`'s answer: one with none there is refused, naming what it lacks (`$what`).
     *
     * @return list<mixed>
     * @throws CustomApiException
     */
    private static function items(Request $request, Answer $answer, mixed $json, string $path, string $what): array
    {
        [$found, $items] = Paths::get($json, $path);
        if (!$found || !is_array($items) || !array_is_list($items)) {
            throw CustomApiException::refused($request, $answer->status, "the answer has no list of {$what} where the recipe says");
        }

        return $items;
    }

    /** A new secret by the recipe's rule, for a request that sends `{{secret}}`; null for one that does not. */
    private function secretFor(Request $request): ?string
    {
        return $this->recipe->secret !== null && $request->uses('secret') ? $this->recipe->secret->generate() : null;
    }

    /**
     * `$request`'s items — page after page when it pages (`{{page}}` or `{{offset}}`, `$size` a page) until a page gives
     * fewer than `$size`, the total the panel says is reached, or PAGES_MOST pages were asked; else its one answer's.
     *
     * @param \Closure(Answer): array{list<mixed>, int|null} $read A page's items, and the total it says
     * @return array{list<mixed>, int|null, bool} The items, the total last said, and whether there were pages past the last asked
     * @throws ProviderException
     */
    private function pages(Request $request, ?int $size, \Closure $read): array
    {
        if (!$request->paged() || $size === null) {
            [$items, $total] = $read($this->send($request, Vars::panel()));

            return [$items, $total, false];
        }
        $all = [];
        $total = null;
        for ($page = 1; $page <= self::PAGES_MOST; $page++) {
            [$items, $total] = $read($this->send($request, Vars::page($page, $size)));
            array_push($all, ...$items);
            if (count($items) < $size || ($total !== null && count($all) >= $total)) {
                return [$all, $total, false];
            }
        }

        return [$all, $total, true];
    }

    /**
     * `$request`'s send written with `$vars` — never one that needs `{{id}}` or `{{second_id}}` while get read none: a
     * failure before any write, in the owner's words (NO_ID, NO_SECOND_ID), rather than a request to the wrong address
     * (`/api/users/`).
     *
     * @throws ProviderException
     */
    private function send(Request $request, Vars $vars): Answer
    {
        if ($request->uses('id') && trim($vars->text('id')) === '') {
            throw (new ProviderException(sprintf(self::NO_ID, $request->label())))->beforeWrite();
        }
        if ($request->uses('second_id') && trim($vars->text('second_id')) === '') {
            throw (new ProviderException(sprintf(self::NO_SECOND_ID, $request->label())))->beforeWrite();
        }

        return $this->client->send($request, $vars);
    }

    /**
     * Hold the answer to a request that buys (a create, a renewal) as passed() does — a refusal the recipe reads as the
     * shop's credit on the panel too low said so.
     *
     * @throws ProviderException
     */
    private function bought(Request $request, Answer $answer): void
    {
        try {
            $this->passed($request, $answer);
        } catch (CustomApiException $e) {
            throw $this->recipe->errors->noCredit?->matches($answer) === true ? CustomApiException::noCreditFor($request, $answer->status, $this->words($answer)) : $e;
        }
    }

    /**
     * Hold `$answer` to what `$request` must answer: no redirect, a status the sign-in passed, a 2xx, and its `ok` test.
     * A failure that is a web page is no word of the panel's (an unexpected answer: the panel out of reach), never a
     * refusal; a 2xx one passes unless its `ok` test needs JSON, as a read does — a panel of pages may answer a write
     * with one. A write answered with a redirect, or with a 2xx its `ok` test cannot be held to — no JSON, or JSON without
     * what it looks for nor a word of the panel's —, may have been done (unread()).
     *
     * @throws ProviderException
     */
    private function passed(Request $request, Answer $answer): void
    {
        if ($answer->redirects()) {
            throw self::unread($request, new UnexpectedResponseException($answer->status, location: $this->client->masked($answer->location), hint: 'معمولا https به جای http، یا آدرس دیگری برای پنل.'));
        }
        if ($answer->status === 401) {
            throw match ($this->recipe->auth->mode) {
                Auth::TOKEN => AuthenticationException::rejectedToken(401, self::HINT_TOKEN),
                Auth::LOGIN => AuthenticationException::sessionRejected(401),
                Auth::BASIC => AuthenticationException::loginFailed($this->words($answer), false, self::HINT_BASIC),
                default => new AuthenticationException('The panel asks for a sign-in (HTTP 401).', AuthenticationFailure::Missing, $this->words($answer), self::HINT_SIGN_IN, httpStatus: 401),
            };
        }
        if (!$answer->succeeded() && AnswerMatch::isPage($answer)) {
            throw new UnexpectedResponseException($answer->status, $answer->excerpt($this->client->masked(...)), hint: self::HINT_PAGE . ' (' . $request->label() . ')');
        }
        if (!$answer->succeeded()) {
            throw CustomApiException::refused($request, $answer->status, $this->words($answer));
        }
        if ($request->ok !== null && !$request->ok->holds($this->json($request, $answer))) {
            $words = $this->words($answer);
            $refusal = CustomApiException::refused($request, $answer->status, $words);

            throw $words !== '' || $request->ok->says($answer->json) ? $refusal : self::unread($request, $refusal);
        }
    }

    /**
     * `$failure`, of an answer to `$request` that says neither that it was done nor that it was refused: a write may have
     * been done, and is looked for before it is sent again (ProviderException::afterWrite()).
     */
    private static function unread(Request $request, ProviderException $failure): ProviderException
    {
        return CustomApiException::writes($request) ? $failure->afterWrite() : $failure;
    }

    /**
     * The answer's JSON; an answer that is no JSON is no data (unread()).
     *
     * @throws ProviderException
     */
    private function json(Request $request, Answer $answer): mixed
    {
        if (!$answer->isJson) {
            throw self::unread($request, new UnexpectedResponseException($answer->status, $answer->excerpt($this->client->masked(...)), hint: self::HINT_NOT_JSON . ' (' . $request->label() . ')'));
        }

        return $answer->json;
    }

    /** The panel's own words in `$answer` (the recipe's `errors.message`), every secret masked: what a failure quotes. */
    private function words(Answer $answer): string
    {
        return Words::of($answer, $this->recipe->errors->message, $this->client->masked(...));
    }

    /**
     * What an answer held, by its shape alone — a list and its length, an object and its keys when they read as field
     * names (else only how many: keys may be users' ids or UUIDs) —, never a value (it may carry users' secrets): the
     * connection test's failure detail where the panel said nothing. `$tree` is the answer decoded with objects kept.
     */
    private static function shape(Answer $answer, mixed $tree): string
    {
        $what = match (true) {
            !$answer->isJson => null,
            is_array($tree) => $tree === [] ? 'یک لیست خالی' : sprintf('یک لیست با %d مورد', count($tree)),
            $tree instanceof \stdClass => self::keys(array_map(strval(...), array_keys(get_object_vars($tree)))),
            default => 'یک مقدار تنها',
        };

        return $what === null ? "HTTP {$answer->status}" : sprintf('جواب پنل (%s): %s', Problems::latin("HTTP {$answer->status}"), $what);
    }

    /**
     * An object's keys in words: none, the first SHAPE_KEYS when every key reads as a field name, else only their count.
     *
     * @param list<string> $keys
     */
    private static function keys(array $keys): string
    {
        if ($keys === []) {
            return 'یک شیء خالی';
        }
        foreach ($keys as $key) {
            if (!self::fieldName($key)) {
                return sprintf('یک شیء با %d کلید', count($keys));
            }
        }
        $more = count($keys) > self::SHAPE_KEYS ? ', …' : '';

        return 'یک شیء با کلیدهای ' . Problems::latin(implode(', ', array_slice($keys, 0, self::SHAPE_KEYS)) . $more);
    }

    /** Whether an answer's key reads as a field's name — no id, UUID or long hex, no dot —: one a failure may name. */
    private static function fieldName(string $key): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,39}\z/', $key) === 1 && preg_match('/^[0-9a-f]{16,}\z/i', $key) !== 1;
    }

    /**
     * The value at the dotted `$path` in `$tree` (decoded with objects kept): [found, value] — as Paths::get() reads an
     * answer, a number a list's index.
     *
     * @return array{bool, mixed}
     */
    private static function treeAt(mixed $tree, string $path): array
    {
        if ($path === '') {
            return [true, $tree];
        }
        foreach (explode('.', $path) as $segment) {
            if ($tree instanceof \stdClass && property_exists($tree, $segment)) {
                $tree = $tree->{$segment};
            } elseif (is_array($tree) && ctype_digit($segment) && array_key_exists((int) $segment, $tree)) {
                $tree = $tree[(int) $segment];
            } else {
                return [false, null];
            }
        }

        return [true, $tree];
    }

    /**
     * Where a list is in `$value` — the answer where the recipe reads one user, decoded with objects kept — and whether
     * it holds anything: ['', filled] when it is a list; null when it reads as a user (its name where the recipe says)
     * or holds no list; else the dotted path to the nearest list of objects in it (filled), or with none the nearest
     * empty list (not filled: a search that found no one, or an error's empty list — the hint says both).
     *
     * @return array{string, bool}|null
     */
    private static function listIn(mixed $value, string $name): ?array
    {
        if (is_array($value)) {
            return ['', $value !== []];
        }
        if (!$value instanceof \stdClass || self::treeAt($value, $name)[0]) {
            return null;
        }
        $filled = self::nearestList($value, filled: true);
        if ($filled !== null) {
            return [$filled, true];
        }
        $empty = self::nearestList($value, filled: false);

        return $empty === null ? null : [$empty, false];
    }

    /**
     * The dotted path to the nearest list in `$object` — of objects (`$filled`), else an empty one —, at most LIST_DEPTH
     * keys deep, through keys that read as fields' names only (fieldName(): a dotted path reaches no key with a dot, and
     * a failure names no id).
     */
    private static function nearestList(\stdClass $object, bool $filled): ?string
    {
        $level = ['' => $object];
        for ($depth = 0; $depth < self::LIST_DEPTH && $level !== []; $depth++) {
            $next = [];
            foreach ($level as $path => $node) {
                foreach (get_object_vars($node) as $key => $child) {
                    if (!self::fieldName((string) $key)) {
                        continue;
                    }
                    $at = $path === '' ? (string) $key : $path . '.' . $key;
                    if ($child instanceof \stdClass) {
                        $next[$at] = $child;
                    } elseif (is_array($child) && ($filled ? $child !== [] && $child[0] instanceof \stdClass : $child === [])) {
                        return $at;
                    }
                }
            }
            $level = $next;
        }

        return null;
    }

    /**
     * The user `$name` in get's answer: at the recipe's `root` — with `many`, the item of its name among a list (none:
     * null, unless the total the answer says, `user.total`, is more than the list holds: a list cut short, which says
     * nothing of the user — CUT) — and held to its name.
     *
     * @throws ProviderException
     */
    private function userOf(Answer $answer, string $name): ?UserReading
    {
        $get = $this->recipe->requests['get'];
        $map = $this->recipe->user;
        $json = $this->json($get, $answer);
        [$found, $root] = Paths::get($json, $map->root);
        if (!$found || !is_array($root)) {
            throw new CustomApiException($get->method, $get->path, $answer->status, 'the answer has no user where the recipe says', self::HINT_NO_USER);
        }
        if (!$map->many) {
            $user = Reader::user($map, $root, $this->connection);
            if (strcasecmp($user->client->name, $name) !== 0) {
                throw new CustomApiException($get->method, $get->path, $answer->status, 'the answer is of another user than the one asked for', self::HINT_NO_USER);
            }

            return $this->withSecret($user, null);
        }
        if (!array_is_list($root)) {
            throw new CustomApiException($get->method, $get->path, $answer->status, 'the answer has no list of users where the recipe says', self::HINT_NO_USER);
        }
        $named = Reader::named($root, $map->name, $name);
        if (count($named) > 1) {
            throw new CustomApiException($get->method, $get->path, $answer->status, 'two users by the one name asked for', self::HINT_TWO);
        }
        if ($named === [] && $map->total !== null) {
            [$counted, $value] = Paths::get($json, $map->total);
            $total = $counted ? Reader::count($value) : null;
            if ($total !== null && $total > count($root)) {
                throw new ProviderException(self::CUT);
            }
        }

        return $named === [] ? null : $this->withSecret(Reader::user($map, $named[0], $this->connection), null);
    }
}
