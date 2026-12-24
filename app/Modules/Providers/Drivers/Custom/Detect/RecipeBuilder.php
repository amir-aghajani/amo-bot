<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\Recipe\ListMap;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\Recipe\RecipeRefused;
use App\Modules\Providers\Drivers\Custom\Recipe\SecretRule;

/**
 * «پنل سفارشی»'s recipe made of a panel's API description, so an owner gets one without typing endpoints: the
 * operations each request is (Roles), the sign-in (Access), the requests' templates (Requests), where a user's values are
 * in the answers and how it words its errors (Answers), names, "no limit" and switch words — each with a Finding that
 * says how sure it is. General rules alone, of words, shapes, formats and HTTP semantics; a unit or time format the
 * description does not state is guessed for the owner to confirm, a required value it gives nothing for is left for the
 * owner to fill. The recipe goes through Recipe::parse(): each problem it is refused for is a `missing` finding, and the
 * recipe is given all the same, for the editor to show.
 */
final class RecipeBuilder
{
    /** The safe rule of names where the description gives none: what a buyer types fits most panels. */
    private const NAMES = ['min' => 3, 'max' => 32, 'chars' => 'a-z0-9_', 'lowercase' => true];

    /** A secret's length where the description bounds none. */
    private const SECRET_LENGTH = 12;

    private readonly Findings $findings;

    private readonly Units $units;

    private bool $packages = false;

    /** The requests' maker, once what it fills them with is decided. */
    private Requests $requests;

    /** @var array<string, array<string, mixed>> The requests made, by their key */
    private array $built = [];

    /** The operation get was made of; null where the panel has no read of a user. */
    private ?Facts $get = null;

    /** The create's field the shop's name goes to. */
    private ?string $nameField = null;

    /**
     * The words `{{status}}` becomes, switched on and off (switchWords()); null for none.
     *
     * @var array{string, string}|null
     */
    private ?array $onOff = null;

    /** The name of the status field those words were read from; null for none. */
    private ?string $statusField = null;

    /** The user's name in its answer, from the user. */
    private ?string $answerName = null;

    /** Where the username the panel made is in the user, when it makes one. */
    private ?string $madeName = null;

    /** @var list<Facts> The operations the recipe sends, for the sign-in */
    private array $sent = [];

    /** @var array<string, string> The operation each request was made of, by its key: what a refusal of it points to */
    private array $sources = [];

    /** The field a term waiting for the first connection is sent and read by, when the recipe has on-hold requests. */
    private ?Field $hold = null;

    private function __construct(
        private readonly ApiDescription $description,
        private readonly Roles $roles,
    ) {
        $this->findings = new Findings();
        $this->units = new Units();
    }

    /** The recipe `$description` gives, and what was found, guessed, to be confirmed and missing. */
    public static function build(ApiDescription $description): Draft
    {
        $roles = Roles::of($description->operations);
        if ($roles->noun === null) {
            $findings = new Findings();
            $findings->add('requests', 'درخواست‌ها', Finding::MISSING, sprintf(
                'در این %s درخواستی برای ساختن، خواندن، ویرایش یا حذف کاربرها (%s و مانند آن) پیدا نشد؛ دستورهای این پنل را باید در ویرایشگر نوشت.',
                Findings::API,
                implode('، ', array_map(Problems::latin(...), ['user', 'client', 'account'])),
            ), 'paths');

            return new Draft(null, $findings->all());
        }

        return (new self($description, $roles))->draft();
    }

    private function draft(): Draft
    {
        $this->packages = Mapping::find($this->fieldsOf('create'), Mapping::PACKAGE)->required ?? false;
        [$this->get, $search, $userAt] = $this->getAndUser();
        [$root, $many, $userSchema] = $userAt ?? ['', false, []];
        $userFields = SchemaFields::fields($userSchema);
        $this->learnUnits($userFields);
        $this->onOff = $this->switchWords($userFields);
        $this->requests = new Requests($this->packages, $this->nameField, $this->units, $this->findings, $this->onOff, $this->statusField);

        $this->userRequests($search);
        [$list, $pageSize] = $this->listRequest();
        $configs = Mapping::find($userFields, Mapping::CONFIGS) === null ? $this->roles->best('configs') : null;
        $this->add('configs', $configs);
        $catalogue = $this->packages ? $this->packageRequests() : null;
        $balance = $this->roles->best('balance');
        $this->add('balance', $balance);
        foreach (['list' => 'list', 'configs' => 'configs', 'catalogue' => 'packages', 'balance' => 'balance'] as $role => $key) {
            if (!isset($this->built[$key]) && ($key !== 'packages' || $this->packages)) {
                $this->barred($role, $key);
            }
        }
        if (!$this->packages) {
            $this->termsSent();
        }

        $recipe = [
            'version' => Recipe::VERSION,
            'auth' => Access::of($this->description, $this->sent, $this->findings),
            'names' => $this->names(),
            'values' => $this->values(),
        ];
        if ($this->requests->sends('secret')) {
            $recipe['secret'] = $this->secret();
        }
        $recipe['requests'] = $this->built;
        $answers = new Answers($this->roles, $this->findings, $this->units, $this->requests, $this->packages, $this->get, $this->answerName, $this->madeName, $this->onOff, $this->statusField, $this->hold, $this->sent);
        $recipe['user'] = $answers->user($root, $many, $userFields);
        $answers->requestUnits();
        if ($list !== null && $answers->fullList($list, $recipe['user'])) {
            $recipe['list'] = $answers->listMap($list, $pageSize);
        } else {
            unset($recipe['requests']['list']);
        }
        if ($configs !== null) {
            [$path, $format] = Mapping::configsAnswer($configs) ?? ['', 'json'];
            $recipe['configs_answer'] = ['path' => $path, 'format' => $format];
        }
        if ($this->packages) {
            $recipe['packages'] = $answers->packagesMap($catalogue);
        }
        if ($balance !== null) {
            $recipe['balance'] = $answers->balanceMap($balance);
        }
        $recipe['errors'] = $answers->errors($many);

        try {
            Recipe::parse($recipe);
        } catch (RecipeRefused $e) {
            $this->findings->refused($e->problems, function (string $part): ?string {
                [$section, $key] = explode('.', $part) + [1 => ''];

                return $this->sources[$key] ?? $this->sources[in_array($section, ['user', 'errors'], true) ? 'get' : $section] ?? null;
            });
        }

        return new Draft($recipe, $this->findings->all());
    }

    /**
     * Make request `$key` of `$fact` (none: no request), `$given` set in it, and note it (foundRequest()) — and the test
     * of its answer, where the answer says whether it worked.
     *
     * @param array<string, mixed> $given
     */
    private function add(string $key, ?Facts $fact, array $given = [], ?string $why = null, ?string $state = null): void
    {
        if ($fact === null) {
            return;
        }
        $this->built[$key] = $this->requests->build($key, $fact, $given);
        $ok = self::okTest($fact);
        if ($ok !== null) {
            $this->built[$key]['ok'] = $ok;
            $this->findings->add('requests.ok', 'درخواست‌ها › آزمون موفقیت', Finding::FOUND, sprintf(
                'جواب درخواست‌های پنل %s دارد؛ هر درخواستی که آن را دارد فقط وقتی موفق است که %s باشد، حتی با وضعیت %s.',
                Problems::latin($ok['path']),
                Problems::latin($ok['path'] . ' = true'),
                Problems::latin('2xx'),
            ), $fact->label());
        }
        $this->sources[$key] = $fact->label();
        $this->sent[] = $fact;
        $this->foundRequest($key, $fact, $why, $state);
    }

    /**
     * The body's fields of the operation `$role` is; [] for none.
     *
     * @return list<Field>
     */
    private function fieldsOf(string $role): array
    {
        return $this->roles->best($role)?->bodyFields() ?? [];
    }

    /**
     * The requests on one user: made, read (get, searched by `$search` where it is the list), edited, deleted, switched,
     * its usage reset, its link made anew.
     *
     * @param array<string, string> $search
     */
    private function userRequests(array $search): void
    {
        $create = $this->roles->best('create');
        if ($this->roles->passed !== null && $create !== null) {
            $this->findings->add('requests', 'درخواست‌ها', Finding::GUESSED, sprintf(
                'کاربرهای فروشگاه %s گرفته شدند، چون بیشتر از همه مصرف، حجم و پایان کاربر را دارند؛ %s هم درخواست‌های کاربر دارد. اگر کاربرهای فروشگاه آنجا هستند، درخواست‌ها را در ویرایشگر عوض کنید.',
                Problems::latin($create->operation->path),
                Problems::latin($this->roles->passed),
            ), $create->label());
        }
        $this->required('create', $create);
        $this->add('create', $create);
        if ($this->get === null) {
            $this->barred('get', 'get') || $this->barred('list', 'get');
            $this->findings->add('requests.get', 'خواندن کاربر', Finding::MISSING, 'درخواستی که یک کاربر را با نامش بخواند پیدا نشد (نه مسیری با نام کاربر، نه لیستی که با نام جستجو کند)؛ آن را در ویرایشگر بنویسید.', 'paths');
        } elseif ($search === []) {
            $this->add('get', $this->get);
        } else {
            $this->add('get', $this->get, $search, sprintf(
                'پنل کاربر را فقط با شناسه‌اش نشان می‌دهد؛ برای همین «خواندن کاربر» لیست کاربرهاست که با %s جستجو می‌شود و کاربر با نامش در آن پیدا می‌شود.',
                Problems::latin((string) array_key_first($search)),
            ), Finding::GUESSED);
        }
        $update = $this->roles->best('update');
        if (!$this->packages) {
            $this->required('update', $update);
        }
        $this->add('update', $update);
        $this->required('delete', $this->roles->best('delete'));
        $this->add('delete', $this->roles->best('delete'));
        $this->switches($update);
        if (!$this->packages) {
            $this->add('reset', $this->roles->best('reset'));
            $this->onHold('create_on_hold', $create);
            $this->onHold('update_on_hold', $update);
        }
        $this->add('rotate', $this->roles->best('rotate'));
    }

    /** A package panel's requests: its catalogue read (given back), a user's package renewed, days added. */
    private function packageRequests(): ?Facts
    {
        $catalogue = $this->catalogue();
        // A catalogue named as something else is said so, else as not found.
        if ($catalogue !== null || !$this->barred('catalogue', 'packages')) {
            $this->required('packages', $catalogue);
        }
        $this->add('packages', $catalogue);
        $this->required('renew', $this->roles->best('renew'));
        $this->add('renew', $this->roles->best('renew'));
        $this->add('add_days', $this->roles->best('add_days'));

        return $catalogue;
    }

    /**
     * The get request and where the user is in its answer: a read by the user's name where there is one, else the list
     * searched by a filter that takes the name (the user one of the list's items). Decides first which create field the
     * shop's name goes to (decideName()).
     *
     * @return array{Facts|null, array<string, string>, array{string, bool, array<string, mixed>}|null}
     */
    private function getAndUser(): array
    {
        $byName = null;
        $byId = null;
        foreach ($this->roles->candidates['get'] ?? [] as [$fact]) {
            if ($fact->address?->kind === Address::NAME) {
                $byName ??= $fact;
            } else {
                $byId ??= $fact;
            }
        }
        $list = $this->roles->best('list');
        // The user's fields, as the first answer that has one shows them.
        $sample = null;
        foreach ([$byName, $byId, $list] as $fact) {
            // A user its path names by a field of its own (`/clients/{email}`) holds that field.
            $own = self::addressedBy($fact);
            $own = $own === null || Lexicon::namesUsername(Lexicon::words($own)) ? null : $own;
            $answer = (array) $fact?->answer();
            $sample ??= Answers::locate($answer, $own) ?? Answers::locate($answer, null);
        }
        $this->decideName($sample === null ? [] : SchemaFields::fields($sample[2]));

        if ($byName !== null) {
            return [$byName, [], Answers::locate((array) $byName->answer(), $this->answerName) ?? $sample];
        }
        if ($list !== null && $this->answerName !== null) {
            $filter = $this->nameFilter($list);
            if ($filter !== null) {
                $given = [$filter->name => '{{username}}'];
                foreach ($list->operation->parameters as $parameter) {
                    if (Paging::of($parameter) === Paging::SIZE) {
                        $given[$parameter->name] = (string) Paging::size($parameter);
                    }
                }
                $at = Answers::locate((array) $list->answer(), $this->answerName);
                // A search that matches in part, and says not how many it found, may leave the user out of its page.
                if ($at !== null && Answers::countBeside((array) $list->answer(), $at[0]) === null) {
                    $this->findings->add('user.total', Findings::answer('total'), Finding::GUESSED, sprintf(
                        'جواب جستجو نمی‌گوید چند کاربر پیدا شد؛ اگر جستجوی %s بخشی از نام را بگیرد و بیش از یک صفحه کاربر بیاورد، کاربر ممکن است در جواب نباشد و «پیدا نشد» خوانده شود.',
                        Problems::latin($filter->name),
                    ), $list->label());
                }

                return [$list, $given, $at === null ? null : [$at[0], true, $at[2]]];
            }
        }

        return [null, [], $sample];
    }

    /**
     * Which create field the shop's name for a user goes to, and where the user's name is in its answer: the create's
     * username where it takes one; else — the panel making the username itself, its answer showing one — the create's
     * label-like field (name, remark, note …), the panel's username then read as the customer's; else the create's name.
     *
     * @param list<Field> $userFields
     */
    private function decideName(array $userFields): void
    {
        $createFields = $this->fieldsOf('create');
        $top = array_values(array_filter($userFields, static fn(Field $field): bool => $field->depth === 0));
        $username = Mapping::find($createFields, Mapping::USERNAME);
        if ($username !== null) {
            $this->nameField = $username->name;
            $this->answerName = Answers::fieldAt($top, $username->name)->path ?? Mapping::find($top, Mapping::USERNAME)->path ?? Mapping::find($top, Mapping::NAME)?->path;

            return;
        }
        // The field a user's own path is addressed by (`/clients/{email}`), where the create sends it too: its name.
        $address = self::addressedBy($this->roles->best('get'));
        foreach ($createFields as $field) {
            if ($field->name === $address && $field->is('string')) {
                $this->nameField = $field->name;
                $this->answerName = Answers::fieldAt($top, $field->name)?->path;
                $this->findings->add('user.name', Findings::answer('name'), Finding::GUESSED, sprintf(
                    'پنل کاربر را با %s می‌شناسد (در مسیر «خواندن کاربر»)؛ نام فروشگاه برای کاربر در همان فرستاده می‌شود.',
                    Problems::latin($field->name),
                ), $this->roles->best('get')?->label());

                return;
            }
        }
        $made = Mapping::find($top, Mapping::USERNAME);
        if ($made !== null) {
            foreach (Lexicon::LABELS as $word) {
                foreach ($createFields as $field) {
                    if ($field->words() === [$word] && $field->is('string') && Answers::fieldAt($top, $field->name) !== null) {
                        $this->nameField = $field->name;
                        $this->answerName = $field->name;
                        $this->madeName = $made->path;
                        $this->findings->add('user.name', Findings::answer('name'), Finding::GUESSED, sprintf(
                            'پنل نام کاربری را خودش می‌سازد (%s)؛ نام فروشگاه برای کاربر در %s فرستاده و با همان پیدا می‌شود، و نام کاربری پنل نام کاربری مشتری است.',
                            Problems::latin($made->name),
                            Problems::latin($field->name),
                        ), $this->roles->best('create')?->label());

                        return;
                    }
                }
            }
        }
        $name = Mapping::find($createFields, Mapping::NAME);
        if ($name !== null) {
            $this->nameField = $name->name;
            $this->answerName = Answers::fieldAt($top, $name->name)->path ?? $made?->path;

            return;
        }
        // No create to say it (none, or one of many users at once): the user's name as its answer shows it.
        $this->answerName = $made->path ?? Mapping::find($top, Mapping::NAME)?->path;
    }

    /** The parameter of its path `$fact` names a user by, as the user's name (`/clients/{email}`); null for none. */
    private static function addressedBy(?Facts $fact): ?string
    {
        $address = $fact?->address;

        return $address !== null && $address->in === 'path' && $address->kind === Address::NAME ? $address->name : null;
    }

    /** The list's query parameter that searches by the user's name: one named as the name, else a search. */
    private function nameFilter(Facts $list): ?Parameter
    {
        $search = null;
        $name = Lexicon::words((string) ($this->nameField ?? $this->answerName));
        foreach ($list->operation->parameters as $parameter) {
            $types = SchemaFields::types($parameter->schema);
            if ($parameter->in !== 'query' || ($types !== [] && !in_array('string', $types, true))) {
                continue;
            }
            $words = Lexicon::words($parameter->name);
            // The name's own filter: `name`, or a filter of it (`filter[name]`, `search_name`).
            if ($parameter->name === $this->answerName || $parameter->name === $this->nameField
                || ($name !== [] && count($words) > 1 && in_array($words[0], ['filter', 'search', 'where', 'q'], true) && array_slice($words, 1) === $name)) {
                return $parameter;
            }
            if (in_array($words, [['search'], ['q'], ['query'], ['keyword'], ['filter'], ['term']], true)) {
                $search ??= $parameter;
            }
        }

        return $search;
    }

    /**
     * Decide the unit of every traffic and end the create, the update and the user's answer have, one a name.
     *
     * @param list<Field> $userFields
     */
    private function learnUnits(array $userFields): void
    {
        $all = [...$this->fieldsOf('create'), ...$this->fieldsOf('update'), ...$userFields];
        $this->units->learn(array_values(array_filter($all, static fn(Field $field): bool => Mapping::is($field, Mapping::TRAFFIC) || Mapping::is($field, Mapping::USED))), Units::TRAFFIC);
        $this->units->learn(array_values(array_filter($all, static fn(Field $field): bool => Mapping::is($field, Mapping::EXPIRE))), Units::MOMENT);
    }

    /**
     * The words `{{status}}` becomes, switched on and off, from a status enum of the create, the update, the switch
     * operation or the user's answer that has both; null for none.
     *
     * @param list<Field> $userFields
     * @return array{string, string}|null
     */
    private function switchWords(array $userFields): ?array
    {
        $sent = [...$this->fieldsOf('create'), ...$this->fieldsOf('update')];
        foreach ([...$sent, ...$this->fieldsOf('switch'), ...$userFields] as $field) {
            if (Mapping::is($field, Mapping::STATUS)) {
                $this->statusField = $field->name;

                return Mapping::switchValues($field);
            }
        }
        // A switch of 1 and 0 a request sends is the status words 1 and 0.
        foreach ($sent as $field) {
            if (Mapping::is($field, Mapping::ENABLED) && !$field->is('boolean')) {
                return ['1', '0'];
            }
        }

        return null;
    }

    /**
     * Switching on and off: by an operation of each, or one that switches by its body (`true` or `false`, the status's
     * on or off word); a terms panel without them switches by its update, which must then send the switch.
     */
    private function switches(?Facts $update): void
    {
        $enable = $this->roles->best('enable');
        $disable = $this->roles->best('disable');
        $switch = $this->roles->best('switch');
        if (($enable === null || $disable === null) && $switch !== null) {
            $field = Mapping::switchField($switch->bodyFields());
            if ($field !== null) {
                [$on, $off] = match (true) {
                    !Mapping::is($field, Mapping::ENABLED) => Mapping::switchValues($field) ?? ['', ''],
                    $field->is('boolean') => [true, false],
                    default => [1, 0],
                };
                // A number's on and off are sent as numbers.
                [$on, $off] = $field->numeric() && is_string($on) && is_string($off) ? [(int) $on, (int) $off] : [$on, $off];
                $why = sprintf('یک درخواست کاربر را روشن و خاموش می‌کند؛ %s برای روشن %s و برای خاموش %s فرستاده می‌شود.', Problems::latin($field->name), Problems::latin(json_encode($on) ?: ''), Problems::latin(json_encode($off) ?: ''));
                $this->add('enable', $enable ?? $switch, $enable === null ? [$field->name => $on] : [], $enable === null ? $why : null);
                $this->add('disable', $disable ?? $switch, $disable === null ? [$field->name => $off] : [], $disable === null ? $why : null);

                return;
            }
        }
        $this->add('enable', $enable);
        $this->add('disable', $disable);
        if ($this->packages) {
            $this->required('enable', $enable);
            $this->required('disable', $disable);
        } elseif (($enable === null || $disable === null) && $update !== null && array_intersect(['status', 'enabled'], $this->requests->placed('update')) === []) {
            // Judged by what the update sends: a switch of values the shop has no words for is left out of it. A request that
            // sets the user's status by values the description does not explain is said so, by name.
            [$unexplained, $field] = $this->unexplainedSwitch();
            if ($unexplained !== null && $field !== null) {
                $this->findings->add('requests.enable', Findings::request('enable'), Finding::MISSING, sprintf(
                    '%s وضعیت کاربر را با %s عوض می‌کند، اما %s نگفته کدام مقدار آن (%s) روشن است و کدام خاموش؛ «روشن کردن» و «خاموش کردن» را با آن در ویرایشگر بنویسید.',
                    Problems::latin($unexplained->label()),
                    Problems::latin($field->name),
                    Findings::API,
                    implode('، ', array_map(static fn(mixed $value): string => Problems::latin(is_scalar($value) ? (string) $value : ''), $field->enum())),
                ), $unexplained->label());
            } else {
                $this->findings->add('requests.update.switch', 'ویرایش کاربر › بدنه درخواست', Finding::MISSING, sprintf(
                    'پنل درخواست روشن و خاموش کردن ندارد و «ویرایش کاربر» هم وضعیت کاربر را نمی‌فرستد؛ بدون آن سرویس خاموش نمی‌شود. درخواست روشن و خاموش کردن، یا جای‌نمای %s یا %s در ویرایش را اضافه کنید.',
                    Problems::latin('{{status}}'),
                    Problems::latin('{{enabled}}'),
                ), $update->label());
            }
        }
    }

    /**
     * An operation on the user that sets its status (`PATCH /users/{name}/status`) by listed values none of which says
     * on or off, and that field; [null, null] for none.
     *
     * @return array{Facts|null, Field|null}
     */
    private function unexplainedSwitch(): array
    {
        foreach ($this->description->operations as $operation) {
            $fact = Facts::of($operation);
            if (!in_array($operation->method, ['POST', 'PUT', 'PATCH'], true) || $fact->address === null || $fact->noun !== $this->roles->noun || !Lexicon::any($fact->trailing, Lexicon::SWITCH)) {
                continue;
            }
            foreach ($fact->bodyFields() as $field) {
                if (Lexicon::any($field->words(), ['status', 'state', 'enabled', 'active']) && $field->enum() !== [] && Mapping::switchValues($field) === null) {
                    return [$fact, $field];
                }
            }
        }

        return [null, null];
    }

    /**
     * The list request made: its operation, and its page's size where it is read by pages.
     *
     * @return array{Facts|null, int|null}
     */
    private function listRequest(): array
    {
        $list = $this->roles->best('list');
        [$given, $pageSize] = $list === null ? [[], null] : $this->paging($list);
        $this->add('list', $list, $given);

        return [$list, $pageSize];
    }

    /**
     * How `$list` is paged — what its paging parameters are given, and the page's size —: the page or first item and the page's size where it takes both, the
     * size its maximum (at most Paging::MOST); else one page as the panel gives it.
     *
     * @return array{array<string, string>, int|null}
     */
    private function paging(Facts $list): array
    {
        $by = [];
        foreach ($list->operation->parameters as $parameter) {
            $paging = Paging::of($parameter);
            if ($paging !== null) {
                $by[$paging] ??= $parameter;
            }
        }
        $size = $by[Paging::SIZE] ?? null;
        $from = $by[Paging::PAGE] ?? $by[Paging::OFFSET] ?? null;
        $label = 'خواندن جواب › ' . ListMap::PAGE_SIZE;
        if (isset($by[Paging::CURSOR])) {
            $this->findings->add('list.page_size', $label, Finding::GUESSED, sprintf(
                'لیست با نشانگر صفحه بعد (%s) ورق می‌خورد که دستورها نمی‌توانند بگویند؛ فقط صفحه اول خوانده می‌شود و همگام‌سازی بقیه را تک‌تک می‌پرسد.',
                Problems::latin($by[Paging::CURSOR]->name),
            ), $list->label());

            return [[], null];
        }
        // A page counted from 0 is not the recipe's page, counted from 1: the first page alone, rather than one skipped.
        if (isset($by[Paging::PAGE]) && Paging::fromZero($by[Paging::PAGE])) {
            $this->findings->add('list.page_size', $label, Finding::GUESSED, sprintf(
                'صفحه‌های لیست از 0 شمرده می‌شوند (%s)، اما دستورها صفحه را از 1 می‌شمارند؛ فقط صفحه اول خوانده می‌شود و همگام‌سازی بقیه را تک‌تک می‌پرسد.',
                Problems::latin($by[Paging::PAGE]->name),
            ), $list->label());

            return [[], null];
        }
        if ($size === null || $from === null) {
            return [[], null];
        }
        $pageSize = Paging::size($size);
        $stated = Paging::maximum($size) !== null;
        $this->findings->add('list.page_size', $label, $stated ? Finding::FOUND : Finding::GUESSED, $stated
            ? sprintf('لیست صفحه‌به‌صفحه خوانده می‌شود، %d کاربر در هر صفحه (بیشترین مقدار %s).', $pageSize, Problems::latin($size->name))
            : sprintf('لیست صفحه‌به‌صفحه خوانده می‌شود؛ %s بیشترین %s را نگفته و %d گذاشته شد.', Findings::API, Problems::latin($size->name), $pageSize), $list->label());

        return [[$from->name => isset($by[Paging::PAGE]) ? '{{page}}' : '{{offset}}', $size->name => '{{page_size}}'], $pageSize];
    }

    /**
     * The package panel's catalogue: the operation the create's (or the renewal's) package field says it comes from,
     * else the best read of plans, packages or products.
     */
    private function catalogue(): ?Facts
    {
        $about = strtolower(Mapping::find($this->fieldsOf('create'), Mapping::PACKAGE)?->about() . ' ' . Mapping::find($this->fieldsOf('renew'), Mapping::PACKAGE)?->about());
        // The one whose name the field's words hold, the longest name first: "Plans" is in more than one's words.
        $named = null;
        $longest = 0;
        foreach ($this->roles->candidates['catalogue'] ?? [] as [$fact]) {
            foreach ([strtolower($fact->operation->summary), strtolower((string) $fact->operation->operationId)] as $name) {
                if (strlen($name) > max(3, $longest) && str_contains($about, $name)) {
                    [$named, $longest] = [$fact, strlen($name)];
                }
            }
        }
        if ($named !== null) {
            $this->findings->add('requests.packages', 'خواندن پکیج‌ها', Finding::FOUND, sprintf('توضیح شناسه پکیج در ساخت کاربر می‌گوید از کجا می‌آید: %s.', Problems::latin($named->label())), $named->label());
        }

        return $named ?? $this->roles->best('catalogue');
    }

    /**
     * Note the operation read role `$role` would have been but for a word that says it does something else (Roles'
     * barred), as request `$key`'s finding: missing, naming the word. Whether there was one.
     */
    private function barred(string $role, string $key): bool
    {
        [$fact, $word] = $this->roles->barred[$role] ?? [null, null];
        if ($fact === null || $word === null) {
            return false;
        }
        $label = Findings::request($key, $this->packages);
        $this->findings->add("requests.{$key}", $label, Finding::MISSING, sprintf(
            '%s شبیه «%s» است، اما %s آن را با «%s» نام برده که کار خواندن نیست؛ چنین درخواستی هیچ‌وقت فرستاده نمی‌شود. اگر واقعا فقط می‌خواند، آن را در ویرایشگر بنویسید.',
            Problems::latin($fact->label()),
            $label,
            Findings::API,
            Problems::latin($word),
        ), $fact->label());

        return true;
    }

    /**
     * The `ok` test of `$fact`'s answer: a top-level true-or-false that says whether it worked (`{"ok": true, "result":
     * …}`, `{"success": …}`); null for an answer of none.
     *
     * @return array{path: string, equals: true}|null
     */
    private static function okTest(Facts $fact): ?array
    {
        $answer = $fact->answer();
        foreach ($answer === null ? [] : SchemaFields::fields($answer, 1) as $field) {
            if ($field->is('boolean') && in_array(strtolower(str_replace(['_', '-'], '', $field->name)), ['ok', 'success', 'successful', 'succeeded', 'issuccess'], true)) {
                return ['path' => $field->path, 'equals' => true];
            }
        }

        return null;
    }

    /** Note a request a recipe of this kind must have, when no operation was found for it. */
    private function required(string $key, ?Facts $fact): void
    {
        if ($fact === null) {
            $label = Findings::request($key, $this->packages);
            $this->findings->add("requests.{$key}", $label, Finding::MISSING, sprintf('درخواستی برای «%s» در %s پیدا نشد؛ آن را در ویرایشگر بنویسید.', $label, Findings::API), 'paths');
        }
    }

    /**
     * Note the operation request `$key` was made of: found where it is plain — alone, or ahead of the others by its
     * words —, else guessed among them (`$state` deciding where given; `$why` said beside).
     */
    private function foundRequest(string $key, Facts $fact, ?string $why, ?string $state): void
    {
        $role = $key === 'packages' ? 'catalogue' : $key;
        $mine = $this->roles->best($role) === $fact;
        $rivals = $mine ? array_map(static fn(Facts $rival): string => Problems::latin($rival->label()), $this->roles->rivals($role)) : [];
        $state ??= !$mine || $this->roles->plain($role) ? Finding::FOUND : Finding::GUESSED;
        $label = Findings::request($key, $this->packages);
        // An operation the description says is going away is the panel's own still, but it may leave: said so.
        if ($fact->operation->deprecated) {
            $state = Finding::GUESSED;
        }
        $note = sprintf('«%s»: %s.', $label, Problems::latin($fact->label()))
            . ($why !== null ? ' ' . $why : '')
            . ($fact->operation->deprecated ? sprintf(' %s این درخواست را منسوخ اعلام کرده و ممکن است پنل در نسخه‌های بعدی آن را بردارد.', Findings::API) : '')
            . ($state === Finding::GUESSED && $rivals !== [] ? ' از میان چند درخواست شبیه انتخاب شد (' . implode('، ', $rivals) . ')؛ اگر درست نیست، درخواست درست را بنویسید.' : '');
        $this->findings->add("requests.{$key}", $label, $state, $note, $fact->label());
    }

    /**
     * Note a terms panel's create and update that do not send the user's traffic and end: the shop sets them with every
     * create and update.
     */
    private function termsSent(): void
    {
        foreach (['create', 'update'] as $key) {
            if (!isset($this->built[$key])) {
                continue;
            }
            $placed = $this->requests->placed($key);
            $lacks = [];
            if (array_filter($placed, static fn(string $name): bool => str_starts_with($name, 'traffic_')) === []) {
                $lacks[] = 'حجم';
            }
            if (array_filter($placed, static fn(string $name): bool => str_starts_with($name, 'expire_')) === []) {
                $lacks[] = 'تاریخ پایان';
            }
            if ($lacks !== []) {
                $label = Findings::request($key);
                $this->findings->add("requests.{$key}.terms", "{$label} › بدنه درخواست", Finding::MISSING, sprintf(
                    'فروشگاه در هر «%s» %s کاربر را می‌فرستد، اما در توضیح این درخواست جایی برای %s پیدا نشد؛ آن را در بدنه درخواست با جای‌نمای درست اضافه کنید.',
                    $label,
                    implode(' و ', $lacks),
                    implode(' و ', $lacks),
                ), $this->sources[$key] ?? null);
            }
        }
    }

    /**
     * A terms panel's request `$key` (create_on_hold, update_on_hold) for a term that starts at the first connection,
     * where `$fact` (the create, the update) takes one: a status with a waiting word (`on_hold`) and a field of that
     * term's length — the request as it is, the status that word, the length the on-hold placeholder in its unit, no end.
     */
    private function onHold(string $key, ?Facts $fact): void
    {
        $fields = $fact?->bodyFields() ?? [];
        $duration = Mapping::find($fields, Mapping::HOLD);
        $status = null;
        $word = null;
        foreach ($fields as $field) {
            $word = Lexicon::any($field->words(), ['status', 'state']) ? Mapping::holdWord($field->enum()) : null;
            if ($word !== null) {
                $status = $field;

                break;
            }
        }
        if ($fact === null || $duration === null || $status === null || $word === null) {
            return;
        }
        $this->hold ??= $duration;
        $unit = UnitGuess::term($duration);
        $given = [$status->name => $word, $duration->name => '{{on_hold_' . $unit->value . '}}'];
        foreach ($fields as $field) {
            if ($field !== $duration && (Mapping::is($field, Mapping::EXPIRE) || Mapping::is($field, Mapping::DAYS))) {
                $given[$field->name] = null;
            }
        }
        $this->add($key, $fact, $given, sprintf('همان درخواست با %s برابر %s و مدت در %s؛ بدون تاریخ پایان.', Problems::latin($status->name), Problems::latin($word), Problems::latin($duration->name)), Finding::GUESSED);
    }

    /**
     * The rule of names (`names`): the shop's name field's lengths and the characters its pattern allows; what the
     * description does not say, the safe rule, for the owner to confirm.
     *
     * @return array{min: int, max: int, chars: string, lowercase: bool}
     */
    private function names(): array
    {
        $field = $this->nameField === null ? null : Answers::fieldAt($this->fieldsOf('create'), $this->nameField);
        $pattern = TextPattern::of($field);
        $min = $field?->whole('minLength');
        $max = $field?->whole('maxLength');
        [$least, $most] = TextPattern::lengths($pattern);
        if ($most !== null) {
            $min ??= $least;
            $max ??= $most;
        }
        $chars = $pattern === '' ? null : TextPattern::characters($pattern);
        $rule = [
            'min' => max(1, min($min ?? self::NAMES['min'], Recipe::NAME_MIN_MOST)),
            'max' => min($max ?? self::NAMES['max'], Recipe::NAME_MAX_MOST),
            'chars' => $chars[0] ?? self::NAMES['chars'],
            'lowercase' => $chars[1] ?? self::NAMES['lowercase'],
        ];
        $rule['max'] = max($rule['max'], $rule['min']);
        $said = $min !== null && $max !== null && $chars !== null;
        $source = $this->roles->best('create')?->label() ?? 'paths';
        $whose = $this->nameField === null ? 'نام کاربرها' : 'نام ' . Problems::latin($this->nameField);
        $shown = sprintf('%d تا %d حرف از %s%s', $rule['min'], $rule['max'], Problems::latin($rule['chars']), $rule['lowercase'] ? '، فقط حروف کوچک' : '');
        if ($chars !== null && !$chars[2]) {
            // The shop's names are a buyer's name and a number joined by `_`: a panel that refuses `_` refuses them.
            $this->findings->add('names', 'نام کاربرها', Finding::CONFIRM, sprintf(
                'الگوی %s %s را نمی‌پذیرد، اما نام‌هایی که فروشگاه می‌سازد %s دارند (نام و شماره با %s جدا). %s گذاشته شد؛ پیش از فروش مطمئن شوید پنل این نام‌ها را می‌پذیرد.',
                $whose,
                Problems::latin('_'),
                Problems::latin('_'),
                Problems::latin('_'),
                $shown,
            ), $source);
        } else {
            $this->findings->add('names', 'نام کاربرها', $said ? Finding::FOUND : Finding::CONFIRM, $said
                ? sprintf('%s: %s، همان‌طور که %s گفته است.', $whose, $shown, Findings::API)
                : sprintf('%s همه قاعده %s را نگفته؛ %s گذاشته شد. اگر پنل نام دیگری می‌پذیرد، عوضش کنید.', Findings::API, $whose, $shown), $source);
        }

        return $rule;
    }

    /**
     * How "no limit" is sent and the switch's words (`values`): a terms panel's as its traffic and end fields say, else
     * guessed for the owner to confirm; a package panel sends no terms, its words kept as they start.
     *
     * @return array{unlimited_traffic: string, never_expires: string, on: string, off: string}
     */
    private function values(): array
    {
        $onOff = $this->onOff;
        $source = $this->roles->best('create')?->label() ?? $this->roles->best('update')?->label();
        $values = ['unlimited_traffic' => 'zero', 'never_expires' => 'zero', 'on' => $onOff[0] ?? 'active', 'off' => $onOff[1] ?? 'disabled'];
        if ($onOff !== null && $this->requests->sends('status')) {
            $this->findings->add('values.status', 'مقدارها › وضعیت روشن و وضعیت خاموش', Finding::FOUND, $onOff === ['1', '0']
                ? sprintf('وضعیت روشن %s و خاموش %s، همان‌طور که پنل روشن بودن را با 1 و 0 می‌گیرد.', Problems::latin('1'), Problems::latin('0'))
                : sprintf('وضعیت روشن %s و خاموش %s، از مقدارهایی که %s برای وضعیت گفته است.', Problems::latin($onOff[0]), Problems::latin($onOff[1]), Findings::API), $this->roles->best('update')?->label() ?? $this->roles->best('create')?->label());
        }
        if ($this->packages) {
            return $values;
        }
        $fields = [...$this->fieldsOf('create'), ...$this->fieldsOf('update')];
        foreach (['unlimited_traffic' => [Mapping::TRAFFIC, 'حجم نامحدود فرستاده شود به شکل'], 'never_expires' => [Mapping::EXPIRE, 'بدون تاریخ پایان فرستاده شود به شکل']] as $key => [$kind, $words]) {
            $field = Mapping::find($fields, $kind);
            if ($field === null) {
                continue;
            }
            $guess = UnitGuess::unlimited($field, $kind === Mapping::EXPIRE);
            $values[$key] = $guess->value;
            $this->findings->add("values.{$key}", "مقدارها › {$words}", $guess->stated ? Finding::FOUND : Finding::CONFIRM, $guess->why, $source);
        }
        // An end sent only as a count of days: "no end" is that count's 0, null or absence — never the absence of a
        // required one —, for the owner to confirm.
        $days = Mapping::find($fields, Mapping::EXPIRE) === null ? Mapping::find($fields, Mapping::DAYS) : null;
        if ($days !== null) {
            $guess = UnitGuess::unlimited($days, true);
            $value = $guess->value === 'omit' && $days->required ? ($days->nullable() ? 'null' : 'zero') : $guess->value;
            $values['never_expires'] = $value;
            $this->findings->add('values.never_expires', 'مقدارها › بدون تاریخ پایان فرستاده شود به شکل', $guess->stated ? Finding::FOUND : Finding::CONFIRM, $guess->stated ? $guess->why : sprintf(
                'پنل پایان کاربر را فقط با تعداد روز (%s) می‌گیرد و %s نگفته سرویس بدون تاریخ پایان را چطور بگیرد؛ %s گذاشته شد%s. پیش از فروش سرویس بدون تاریخ پایان ببینید پنل با آن چه می‌کند.',
                Problems::latin($days->name),
                Findings::API,
                UnitGuess::ABSENT[$value],
                $value !== $guess->value ? '، چون این کلید لازم است و نفرستادنش درخواست را خراب می‌کند' : '',
            ), $source);
        }

        return $values;
    }

    /**
     * The secret the shop makes (`secret`) within what the create's secret field takes: its longest up to 16, never below
     * its shortest; digits alone where its pattern is digits.
     *
     * @return array{length: int, chars: string}
     */
    private function secret(): array
    {
        $field = Mapping::find($this->fieldsOf('create'), Mapping::SECRET);
        $min = $field?->whole('minLength');
        $max = $field?->whole('maxLength');
        $length = min($max ?? self::SECRET_LENGTH, 16);
        $length = max($length, $min ?? SecretRule::SHORTEST, SecretRule::SHORTEST);
        $length = min($length, SecretRule::LONGEST);
        $pattern = TextPattern::of($field);
        $chars = match (true) {
            $pattern !== '' && preg_match('/^\^?(\[0-9\]|\\\\d)[+*{]/', $pattern) === 1 => '0-9',
            str_contains($pattern, 'A-Z') => 'a-zA-Z0-9',
            default => 'a-z0-9',
        };
        $bounds = match (true) {
            $min !== null && $max !== null => sprintf('، در اندازه‌ای که %s گفته (%d تا %d حرف)', Findings::API, $min, $max),
            $min !== null => sprintf('، دست‌کم %d حرف، همان‌طور که %s گفته', $min, Findings::API),
            $max !== null => sprintf('، حداکثر %d حرف، همان‌طور که %s گفته', $max, Findings::API),
            default => '',
        };
        $this->findings->add('secret', SecretRule::WHERE, $min !== null || $max !== null ? Finding::FOUND : Finding::GUESSED, sprintf(
            'فروشگاه رمز هر کاربر را می‌سازد (%s): %d حرف از %s%s.',
            Problems::latin($field->name ?? 'password'),
            $length,
            Problems::latin($chars),
            $bounds,
        ), $this->roles->best('create')?->label());

        return ['length' => $length, 'chars' => $chars];
    }
}
