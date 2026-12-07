<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

use App\Modules\Providers\DTO\ClientNameRule;

/**
 * «پنل سفارشی»'s recipe (`version: 1`): how the shop signs in to a panel none of the connectors speaks, the names its
 * users take, how it is told "no limit", the request for each action, where a user's values are in its answers and how
 * it says what went wrong — the owner's description of an HTTP API, kept under the server's `meta.recipe` and described
 * in the API as CustomPanelRecipe. parse() reads one strictly into these typed parts, refusing in the owner's words
 * every problem at once (RecipeRefused); toArray() is the one form it is kept, compared and fingerprinted in.
 */
final readonly class Recipe
{
    public const VERSION = 1;

    /** The requests every recipe has. */
    public const REQUIRED = ['create', 'get', 'update', 'delete'];

    /** The requests a recipe may have, and what the shop does without each (CustomProvider). */
    public const OPTIONAL = ['enable', 'disable', 'reset', 'list', 'rotate', 'configs', 'test', 'create_on_hold', 'update_on_hold'];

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
    ) {}

    /**
     * The recipe `$raw` (decoded JSON) holds.
     *
     * @throws RecipeRefused with every problem found
     */
    public static function parse(mixed $raw): self
    {
        $problems = new Problems();
        $raw = $problems->object($raw, 'دستورها', ['version', 'auth', 'names', 'values', 'requests', 'user', 'list', 'configs_answer', 'errors']);
        if ($raw === null) {
            throw new RecipeRefused($problems->all());
        }
        if (($raw['version'] ?? null) !== self::VERSION) {
            $problems->add('دستورها', 'نسخه دستورها باید 1 باشد (version: 1).');
        }

        $auth = Auth::read($raw['auth'] ?? null, $problems);
        $names = self::names($raw['names'] ?? null, $problems);
        $values = Values::read($raw['values'] ?? null, $problems);
        $requests = self::requests($raw['requests'] ?? null, $problems);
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
        // A term waiting for the first connection is sent only to be read back: without where it is, a waiting user would
        // read as one that never ends.
        if ($user !== null && $user->onHold === null && (isset($requests['create_on_hold']) || isset($requests['update_on_hold']))) {
            $problems->add(self::ANSWER . ' › مدت در انتظار اولین اتصال', 'درخواست ساخت یا ویرایش با شروع از اولین اتصال هست، اما جای «مدت در انتظار اولین اتصال» در جواب (user.on_hold) داده نشده است.');
        }
        if ($user !== null && $user->id === null) {
            foreach ($requests as $request) {
                if ($request->uses('id')) {
                    $problems->add('درخواست ' . $request->label(), sprintf('جای‌نمای %s به کار رفته، اما جای «شناسه کاربر» در جواب (user.id) داده نشده است.', Problems::latin('{{id}}')));
                }
            }
        }

        if ($problems->any() || $names === null || $user === null || $errors === null || array_diff(self::REQUIRED, array_keys($requests)) !== []) {
            throw new RecipeRefused($problems->any() ? $problems->all() : ['دستورها کامل نیست.']);
        }
        $recipe = new self($auth, $names, $values, $requests, $user, $errors, $list, $configsAnswer);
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
            'requests' => array_map(static fn(Request $request): array => $request->toArray(), $this->requests),
            'user' => $this->user->toArray(),
            'list' => $this->list?->toArray(),
            'configs_answer' => $this->configsAnswer?->toArray(),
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
     * The requests by key: the required ones, then the optional ones given, each checked; no other key.
     *
     * @return array<string, Request>
     */
    private static function requests(mixed $raw, Problems $problems): array
    {
        $raw = $problems->object($raw, 'درخواست‌ها', [...self::REQUIRED, ...self::OPTIONAL]);
        if ($raw === null) {
            return [];
        }
        $requests = [];
        foreach ([...self::REQUIRED, ...self::OPTIONAL] as $key) {
            if (!isset($raw[$key])) {
                if (in_array($key, self::REQUIRED, true)) {
                    $problems->add('درخواست‌ها', sprintf('درخواست «%s» داده نشده است.', Request::LABELS[$key]));
                }

                continue;
            }
            $request = Request::read($raw[$key], $key, $problems);
            if ($request !== null) {
                $requests[$key] = $request;
            }
        }

        return $requests;
    }
}
