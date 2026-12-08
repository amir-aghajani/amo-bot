<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

use App\Modules\Providers\Drivers\Custom\Templates;
use App\Modules\Providers\DTO\ClientNameRule;

/**
 * «پنل سفارشی»'s recipe (`version: 1`): how the shop signs in to a panel none of the connectors speaks, the names its
 * users take, how it is told "no limit", the request for each action, where a user's values are in its answers and how
 * it says what went wrong — the owner's description of an HTTP API, kept under the server's `meta.recipe` and described
 * in the API as CustomPanelRecipe. A terms panel's takes each user's traffic and term from the shop; a package panel's
 * (`packages`, sellsPackages()) sells the panel's own packages, renews by buying one again and may add days. parse()
 * reads one strictly into these typed parts, refusing in the owner's words every problem at once (RecipeRefused);
 * toArray() is the one form it is kept, compared and fingerprinted in — a part not used left out, so a recipe of an
 * older shop is kept as it was.
 */
final readonly class Recipe
{
    public const VERSION = 1;

    /** The requests a terms panel's recipe has. */
    public const REQUIRED = ['create', 'get', 'update', 'delete'];

    /**
     * The requests a recipe may have, and what the shop does without each (CustomProvider) — in the order they are kept,
     * after the required ones.
     */
    public const OPTIONAL = ['enable', 'disable', 'reset', 'list', 'rotate', 'configs', 'test', 'create_on_hold', 'update_on_hold', 'packages', 'renew', 'add_days', 'balance'];

    /** The requests a package panel's recipe has: its update («ویرایش مشخصات») optional, its switch a request of its own. */
    public const PACKAGE_REQUIRED = ['create', 'get', 'delete', 'enable', 'disable', 'packages', 'renew'];

    /** The requests only a package panel's recipe has. */
    public const PACKAGES_ONLY = ['packages', 'renew', 'add_days'];

    /** The requests a package panel's recipe never has: its package sets a user's traffic and term. */
    public const TERMS_ONLY = ['reset', 'create_on_hold', 'update_on_hold'];

    /** The characters a name may take, each as the inside of a regex character class. */
    public const NAME_CHARACTERS = ['a-z0-9_', 'a-zA-Z0-9_', 'a-zA-Z0-9_-', 'a-zA-Z0-9_.-'];

    /** The most of the recipe as it is kept, in bytes of its JSON. */
    public const MOST = 65536;

    /** The longest a name's shortest may be: what a buyer can type (ClientNaming's 32), or no typed name would fit. */
    public const NAME_MIN_MOST = 32;

    /** The longest a name's longest may be. */
    public const NAME_MAX_MOST = 128;

    private const NAMES = 'نام کاربرها';

    /** Where a user's values are read, in the editor's words. */
    private const ANSWER = 'خواندن جواب';

    /** @param array<string, Request> $requests By key, required first */
    public function __construct(
        public Auth $auth,
        public ClientNameRule $names,
        public Values $values,
        public array $requests,
        public UserMap $user,
        public Errors $errors,
        public ?ListMap $list = null,
        public ?ConfigsAnswer $configsAnswer = null,
        public ?PackagesMap $packages = null,
        public ?SecretRule $secret = null,
        public ?BalanceMap $balance = null,
    ) {}

    /** Whether it is a package panel's: its plans sell the panel's packages (`packages`). */
    public function sellsPackages(): bool
    {
        return $this->packages !== null;
    }

    /**
     * The recipe `$raw` (decoded JSON) holds.
     *
     * @throws RecipeRefused with every problem found
     */
    public static function parse(mixed $raw): self
    {
        $problems = new Problems();
        $raw = $problems->object($raw, 'دستورها', ['version', 'auth', 'names', 'values', 'secret', 'requests', 'user', 'list', 'configs_answer', 'packages', 'balance', 'errors']);
        if ($raw === null) {
            throw new RecipeRefused($problems->all());
        }
        if (($raw['version'] ?? null) !== self::VERSION) {
            $problems->add('دستورها', 'نسخه دستورها باید 1 باشد (version: 1).');
        }
        // A package panel's recipe is one with a «پکیج‌ها» part, whole or not: its requests are held to that kind.
        $packaged = isset($raw['packages']);

        $auth = Auth::read($raw['auth'] ?? null, $problems);
        $names = self::names($raw['names'] ?? null, $problems);
        $values = Values::read($raw['values'] ?? null, $problems);
        $secret = isset($raw['secret']) ? SecretRule::read($raw['secret'], $problems) : null;
        $requests = self::requests($raw['requests'] ?? null, $problems, $packaged);
        $user = UserMap::read($raw['user'] ?? null, $problems);
        $errors = Errors::read($raw['errors'] ?? null, $problems);
        $list = isset($requests['list']) ? (isset($raw['list']) ? ListMap::read($raw['list'], $problems) : null) : null;
        if (isset($requests['list']) && !isset($raw['list'])) {
            $problems->add(ListMap::WHERE, 'درخواست لیست کاربرها هست، اما جای کاربرها در جواب آن (list.items) داده نشده است.');
        }
        $configsAnswer = isset($requests['configs']) && isset($raw['configs_answer']) ? ConfigsAnswer::read($raw['configs_answer'], $problems) : null;
        if (isset($requests['configs']) && !isset($raw['configs_answer'])) {
            $problems->add(ConfigsAnswer::WHERE, 'درخواست خواندن کانفیگ‌ها هست، اما جای کانفیگ‌ها در جواب آن (configs_answer) داده نشده است.');
        }
        $packages = $packaged ? PackagesMap::read($raw['packages'], $problems) : null;
        $balance = isset($requests['balance']) && isset($raw['balance']) ? BalanceMap::read($raw['balance'], $problems) : null;
        if (isset($requests['balance']) && !isset($raw['balance'])) {
            $problems->add(BalanceMap::WHERE, 'درخواست اعتبار پنل هست، اما جای اعتبار در جواب آن (balance) داده نشده است.');
        }
        // A term waiting for the first connection is sent only to be read back: without where it is, a waiting user would
        // read as one that never ends.
        if ($user !== null && $user->onHold === null && (isset($requests['create_on_hold']) || isset($requests['update_on_hold']))) {
            $problems->add(self::ANSWER . ' › مدت در انتظار اولین اتصال', 'درخواست ساخت یا ویرایش با شروع از اولین اتصال هست، اما جای «مدت در انتظار اولین اتصال» در جواب (user.on_hold) داده نشده است.');
        }
        if ($user !== null) {
            self::readBack($requests, 'id', $user->id, 'شناسه کاربر', 'user.id', $problems);
            self::readBack($requests, 'second_id', $user->secondId, 'شناسه دوم', 'user.second_id', $problems);
        }
        if (!isset($raw['secret'])) {
            foreach ($requests as $request) {
                if ($request->uses('secret')) {
                    $problems->add('درخواست ' . $request->label(), sprintf('جای‌نمای %s به کار رفته، اما «%s» (secret) داده نشده است.', Problems::latin('{{secret}}'), SecretRule::WHERE));
                }
            }
        }
        if ($packaged) {
            self::sendsPackage($requests['create'] ?? null, 'پنل باید بداند کاربر روی کدام پکیج ساخته شود.', $problems);
            self::sendsPackage($requests['renew'] ?? null, 'پنل باید بداند کدام پکیج دوباره خریده شود.', $problems);
        }
        $list = $list === null ? null : (self::pages($requests['list'], $list->pageSize, ListMap::PAGE_SIZE, 'list.page_size', $problems) ? $list : $list->unpaged());
        $packages = $packages === null || !isset($requests['packages']) ? $packages : (self::pages($requests['packages'], $packages->pageSize, PackagesMap::PAGE_SIZE, 'packages.page_size', $problems) ? $packages : $packages->unpaged());

        if ($problems->any() || $names === null || $user === null || $errors === null || array_diff($packaged ? self::PACKAGE_REQUIRED : self::REQUIRED, array_keys($requests)) !== []) {
            throw new RecipeRefused($problems->any() ? $problems->all() : ['دستورها کامل نیست.']);
        }
        $recipe = new self($auth, $names, $values, $requests, $user, $errors, $list, $configsAnswer, $packages, $secret, $balance);
        if (strlen($recipe->canonical()) > self::MOST) {
            throw new RecipeRefused([sprintf('دستورها بزرگ‌تر از %d کیلوبایت است.', intdiv(self::MOST, 1024))]);
        }

        return $recipe;
    }

    /** The recipe `$raw` holds, or null for none it would take (missing, of another version, refused). */
    public static function tryParse(mixed $raw): ?self
    {
        try {
            return self::parse($raw);
        } catch (RecipeRefused) {
            return null;
        }
    }

    /** The request `$key`; null for an optional one the recipe has not. */
    public function request(string $key): ?Request
    {
        return $this->requests[$key] ?? null;
    }

    /**
     * The recipe as it is kept: each part in one order, the optional ones only when given, a body's other kinds and the
     * other sign-in modes' parts left out — the same recipe is always the same JSON.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'version' => self::VERSION,
            'auth' => $this->auth->toArray(),
            'names' => ['min' => $this->names->min, 'max' => (int) $this->names->max, 'chars' => (string) $this->names->characters, 'lowercase' => $this->names->lowercase],
            'values' => $this->values->toArray(),
            'secret' => $this->secret?->toArray(),
            'requests' => array_map(static fn(Request $request): array => $request->toArray(), $this->requests),
            'user' => $this->user->toArray(),
            'list' => $this->list?->toArray(),
            'configs_answer' => $this->configsAnswer?->toArray(),
            'packages' => $this->packages?->toArray(),
            'balance' => $this->balance?->toArray(),
            'errors' => $this->errors->toArray(),
        ], static fn(mixed $part): bool => $part !== null);
    }

    /**
     * The recipe as its JSON text, as toArray() has it — encoded as the server's `meta` keeps it (a whole number in a
     * float, 1.0, written 1), so a recipe read back from where it is kept has the same text.
     */
    public function canonical(): string
    {
        return (string) json_encode($this->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** The rule names on the panel follow (`names`): their length, characters and case. */
    private static function names(mixed $raw, Problems $problems): ?ClientNameRule
    {
        $raw = $problems->object($raw, self::NAMES, ['min', 'max', 'chars', 'lowercase']);
        if ($raw === null) {
            return null;
        }
        $min = $problems->whole($raw['min'] ?? null, self::NAMES . ' › کوتاه‌ترین نام (حرف)', 1, self::NAME_MIN_MOST);
        $max = $problems->whole($raw['max'] ?? null, self::NAMES . ' › بلندترین نام (حرف)', 1, self::NAME_MAX_MOST);
        $chars = $problems->choice($raw['chars'] ?? null, self::NAMES . ' › حرف‌های مجاز', self::NAME_CHARACTERS);
        $lowercase = $problems->bool($raw['lowercase'] ?? null, self::NAMES . ' › فقط حروف کوچک');
        if ($min !== null && $max !== null && $max < $min) {
            $problems->add(self::NAMES, '«بلندترین نام» نباید از «کوتاه‌ترین نام» کمتر باشد.');

            return null;
        }

        return $min === null || $max === null || $chars === null ? null : new ClientNameRule(min: $min, max: $max, characters: $chars, lowercase: $lowercase);
    }

    /**
     * The requests by key, in one order whatever the kind: those a recipe of its kind requires, then the optional ones
     * given, each checked; no other key, and none of the other kind's (`$packaged`: a package panel's).
     *
     * @return array<string, Request>
     */
    private static function requests(mixed $raw, Problems $problems, bool $packaged): array
    {
        $raw = $problems->object($raw, 'درخواست‌ها', [...self::REQUIRED, ...self::OPTIONAL]);
        if ($raw === null) {
            return [];
        }
        $required = $packaged ? self::PACKAGE_REQUIRED : self::REQUIRED;
        $requests = [];
        foreach ([...self::REQUIRED, ...self::OPTIONAL] as $key) {
            if (!isset($raw[$key])) {
                if (in_array($key, $required, true)) {
                    $problems->add('درخواست‌ها', sprintf(in_array($key, self::REQUIRED, true) ? 'درخواست «%s» داده نشده است.' : 'درخواست «%s» داده نشده است؛ دستورهای پنل پکیجی آن را لازم دارند.', Request::LABELS[$key]));
                }

                continue;
            }
            if ($packaged && in_array($key, self::TERMS_ONLY, true)) {
                $problems->add('درخواست ' . Request::LABELS[$key], 'در دستورهای پنل پکیجی به کار نمی‌رود: حجم و زمان کاربر را پکیج تعیین می‌کند.');

                continue;
            }
            if (!$packaged && in_array($key, self::PACKAGES_ONLY, true)) {
                $problems->add('درخواست ' . Request::LABELS[$key], 'فقط در دستورهای پنل پکیجی به کار می‌رود؛ جای پکیج‌ها در جواب (packages) داده نشده است.');

                continue;
            }
            $request = Request::read($raw[$key], $key, $problems, $packaged);
            if ($request !== null) {
                $requests[$key] = $request;
            }
        }

        return $requests;
    }

    /**
     * Note each request that uses `{{$placeholder}}` while the get's answer has no place for it (`$path` null): a request
     * that holds it could never be sent.
     *
     * @param array<string, Request> $requests
     */
    private static function readBack(array $requests, string $placeholder, ?string $path, string $label, string $key, Problems $problems): void
    {
        if ($path !== null) {
            return;
        }
        foreach ($requests as $request) {
            if ($request->uses($placeholder)) {
                $problems->add('درخواست ' . $request->label(), sprintf('جای‌نمای %s به کار رفته، اما جای «%s» در جواب (%s) داده نشده است.', Problems::latin("{{{$placeholder}}}"), $label, $key));
            }
        }
    }

    /** Note a package panel's create or renewal (`$request`) that does not say the package (`$why`). */
    private static function sendsPackage(?Request $request, string $why, Problems $problems): void
    {
        if ($request !== null && !$request->uses('package')) {
            $problems->add('درخواست ' . $request->label(), sprintf('جای‌نمای %s به کار نرفته؛ %s', Problems::latin('{{package}}'), $why));
        }
    }

    /**
     * Whether `$request` (the list's, the catalogue's) pages (Request::paged()) — noted when it does without the page size
     * (`$pageSize`, «`$label`», kept at `$key`) its values come from, or holds the page size alone, which is asked page
     * after page or not at all. A page size without paging is not kept.
     */
    private static function pages(Request $request, ?int $pageSize, string $label, string $key, Problems $problems): bool
    {
        $used = array_values(array_intersect(Templates::PAGING, $request->placeholders()));
        if ($used !== [] && !$request->paged()) {
            $problems->add('درخواست ' . $request->label(), sprintf('جای‌نمای %s فقط همراه %s یا %s به کار می‌رود.', Problems::latin('{{page_size}}'), Problems::latin('{{page}}'), Problems::latin('{{offset}}')));

            return false;
        }
        if ($used !== [] && $pageSize === null) {
            $problems->add('درخواست ' . $request->label(), sprintf(
                'جای‌نمای %s به کار رفته، اما «%s» (%s) داده نشده است.',
                implode('، ', array_map(static fn(string $name): string => Problems::latin("{{{$name}}}"), $used)),
                $label,
                $key,
            ));
        }

        return $used !== [];
    }
}
