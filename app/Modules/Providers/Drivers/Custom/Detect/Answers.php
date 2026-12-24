<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\Recipe\Problems;

/**
 * The reading half of a recipe RecipeBuilder makes, once its requests are made: where the user's values are in get's
 * answer and in which unit, the list's users, a package panel's catalogue and credit, and how the panel says what goes
 * wrong — each with its finding.
 */
final class Answers
{
    /** @var array<string, true> The units the answer's findings already showed, by Units' kind and field name */
    private array $shown = [];

    /**
     * @param array{string, string}|null $onOff The words `{{status}}` becomes, switched on and off
     * @param list<Facts> $sent The operations the recipe sends
     */
    public function __construct(
        private readonly Roles $roles,
        private readonly Findings $findings,
        private readonly Units $units,
        private readonly Requests $requests,
        private readonly bool $packages,
        /** The operation get was made of; null where the panel has no read of a user. */
        private readonly ?Facts $get,
        /** The user's name in its answer, from the user. */
        private readonly ?string $answerName,
        /** Where the username the panel made is in the user, when it makes one. */
        private readonly ?string $madeName,
        private readonly ?array $onOff,
        /** The name of the status field those words were read from; null for none. */
        private readonly ?string $statusField,
        /** The field a term waiting for the first connection is sent and read by, when the recipe has on-hold requests. */
        private readonly ?Field $hold,
        private readonly array $sent,
    ) {}

    /**
     * Where the user's values are in get's answer (`user`), each with a finding: its name, its id and second id where a
     * request sends them, its usage, limit and end in the units decided, its switch, and the rest the answer shows.
     *
     * @param list<Field> $fields
     * @return array<string, mixed>
     */
    public function user(string $root, bool $many, array $fields): array
    {
        $user = ['root' => $root, 'many' => $many];
        if ($root !== '' || $many) {
            $this->findings->add('user.root', Findings::answer('root'), Finding::FOUND, $many
                ? sprintf('کاربرها در %s فهرست شده‌اند و کاربر با نامش در آن پیدا می‌شود.', Findings::place($root))
                : sprintf('کاربر در %s جواب است.', Problems::latin($root)), $this->reads());
        }
        $total = $many ? self::countBeside((array) $this->get?->answer(), $root) : null;
        if ($total !== null) {
            $user['total'] = $total;
            $this->findings->add('user.total', Findings::answer('total'), Finding::FOUND, sprintf('تعداد کاربرهای پیدا شده در %s.', Problems::latin($total)), $this->reads());
        }

        return [...$user, ...$this->identity($fields), ...$this->usage($fields), ...$this->end($fields), ...$this->extras($fields), ...$this->credentials($fields)];
    }

    /**
     * What the user is known by: its name, and its id and second id where a request sends them.
     *
     * @param list<Field> $fields
     * @return array<string, string>
     */
    private function identity(array $fields): array
    {
        $places = ['name' => [$this->answerName === null ? null : self::fieldAt($fields, $this->answerName), 'نام کاربر', '']];
        if ($this->requests->sends('id')) {
            $places['id'] = [Mapping::find($fields, Mapping::ID), 'شناسه کاربر', 'درخواست‌هایی که کاربر را با شناسه‌اش می‌خواهند آن را می‌فرستند.'];
        }
        if ($this->requests->sends('second_id')) {
            $places['second_id'] = [self::secondId($fields), 'شناسه دوم', 'شناسه پکیج در حال استفاده کاربر، که درخواست‌ها آن را می‌فرستند.'];
        }
        $user = [];
        foreach ($places as $part => [$field, $what, $why]) {
            $user[$part] = $field->path ?? '';
            if ($field === null) {
                $this->unplaced($part, $what);
            } else {
                $this->placed($part, $field, $why);
            }
        }

        return ['name' => $this->answerName ?? ''] + $user;
    }

    /**
     * The user's usage — one field, else what it sent and what it received — and its limit.
     *
     * @param list<Field> $fields
     * @return array<string, array{path: string, unit: string}>
     */
    private function usage(array $fields): array
    {
        $user = [];
        $used = Mapping::all($fields, Mapping::USED);
        $upload = Mapping::find($fields, Mapping::UPLOAD);
        $download = Mapping::find($fields, Mapping::DOWNLOAD);
        if ($used !== []) {
            $user['used'] = $this->traffic('used', $used);
        } elseif ($upload !== null && $download !== null) {
            $user['upload'] = $this->traffic('upload', [$upload]);
            $user['download'] = $this->traffic('download', [$download]);
        } else {
            $this->unplaced('used', 'مصرف کاربر');
        }
        $limits = Mapping::all($fields, Mapping::TRAFFIC);
        if ($limits !== []) {
            $user['limit'] = $this->traffic('limit', $limits);
        } else {
            $this->unplaced('limit', 'حجم کاربر');
        }

        return $user;
    }

    /**
     * The user's end: its moment, else the days left to it; a length of time in another unit is no end, and said so.
     *
     * @param list<Field> $fields
     * @return array<string, array{path: string, unit: string}>
     */
    private function end(array $fields): array
    {
        $ends = Mapping::all($fields, Mapping::EXPIRE);
        if ($ends !== []) {
            $guess = $this->units->of($ends[0], Units::MOMENT);
            $this->unitFinding('expire', $ends[0], $guess, Units::MOMENT, array_slice($ends, 1));

            return ['expire' => ['path' => $ends[0]->path, 'unit' => $guess->value === 'date' ? 'iso' : $guess->value]];
        }
        $left = self::daysLeft($fields);
        if ($left !== null) {
            $this->unitFinding('expire', $left, new Guess('days_left', true, sprintf('جواب پایان کاربر را با روزهای باقی‌مانده می‌گوید (%s).', Problems::latin($left->name))));

            return ['expire' => ['path' => $left->path, 'unit' => 'days_left']];
        }
        $relative = self::relativeEnd($fields);
        if ($relative === null) {
            $this->unplaced('expire', 'انقضای کاربر');

            return [];
        }
        $remaining = preg_match('/from now|\bleft\b|remaining|until|باقی/iu', $relative->about()) === 1 || Lexicon::any($relative->words(), ['left', 'remaining', 'ttl']);
        $this->findings->add('user.expire', Findings::answer('expire'), Finding::MISSING, $remaining
            ? sprintf('%s زمان باقی‌مانده تا پایان است، نه لحظه پایان، و دستورها آن را فقط به روز باقی‌مانده می‌خوانند؛ جای انقضا را در ویرایشگر بدهید.', Problems::latin($relative->path))
            : sprintf(
                '%s به گفته %s مدت اعتبار است (%s)، نه لحظه پایان، و از آن معلوم نیست کاربر کی تمام می‌شود؛ جای انقضا را در ویرایشگر بدهید.',
                Problems::latin($relative->path),
                Findings::API,
                match (Mapping::duration($relative)) {
                    'days' => 'به روز',
                    'seconds' => 'به ثانیه',
                    default => 'واحدش گفته نشده',
                },
            ), $this->reads());

        return [];
    }

    /**
     * The user's switch, and what the answer shows of the rest: ended, its link and configs, when it was online, its term
     * waiting for the first connection, its devices.
     *
     * @param list<Field> $fields
     * @return array<string, array<string, mixed>>
     */
    private function extras(array $fields): array
    {
        $user = ['enabled' => $this->enabled($fields) ?? ['path' => '', 'on' => []]];
        $ended = Mapping::find($fields, Mapping::ENDED);
        if ($ended !== null) {
            $user['ended'] = ['path' => $ended->path, 'values' => [true]];
            $this->placed('ended', $ended, 'درست یعنی کاربر تمام شده است.');
        }
        foreach (['link' => Mapping::LINK, 'configs' => Mapping::CONFIGS] as $part => $kind) {
            $field = Mapping::find($fields, $kind);
            if ($field !== null) {
                $user[$part] = ['path' => $field->path];
                $this->placed($part, $field);
            }
        }
        $online = Mapping::find($fields, Mapping::ONLINE);
        if ($online !== null) {
            $guess = UnitGuess::presence($online);
            $user['online'] = ['path' => $online->path, 'unit' => $guess->value];
            $this->unitFinding('online', $online, $guess);
        }
        if ($this->hold !== null) {
            $field = self::fieldAt($fields, $this->hold->name) ?? Mapping::find($fields, Mapping::HOLD);
            if ($field === null) {
                $this->unplaced('on_hold', 'مدت در انتظار اولین اتصال');
            } else {
                $guess = UnitGuess::term($field);
                $user['on_hold'] = ['path' => $field->path, 'unit' => $guess->value];
                $this->unitFinding('on_hold', $field, $guess);
            }
        }
        $devices = $this->packages ? null : Mapping::find($fields, Mapping::IP_LIMIT);
        if ($devices !== null) {
            $user['ip_limit'] = ['path' => $devices->path];
            $this->placed('ip_limit', $devices, '0 یعنی بدون محدودیت.');
        }

        return $user;
    }

    /**
     * What a customer signs in by, where the panel makes the username or shows a password.
     *
     * @param list<Field> $fields
     * @return array<string, array{username: string, password: string}>
     */
    private function credentials(array $fields): array
    {
        $password = Mapping::find(array_values(array_filter($fields, static fn(Field $field): bool => $field->depth === 0)), Mapping::SECRET);
        if ($this->madeName === null && $password === null) {
            return [];
        }
        $this->findings->add('user.credentials', Findings::answer('credentials'), Finding::FOUND, sprintf(
            'نام کاربری مشتری %s و رمزش %s.',
            $this->madeName !== null ? Problems::latin($this->madeName) . ' در جواب' : 'نام فروشگاه برای کاربر',
            $password !== null ? Problems::latin($password->path) . ' در جواب' : ($this->requests->sends('secret') ? 'رمزی که فروشگاه می‌سازد' : 'خوانده نمی‌شود'),
        ), $this->reads());

        return ['credentials' => ['username' => $this->madeName ?? '', 'password' => $password->path ?? '']];
    }

    /**
     * Where the user's switch is, and the values that mean on: a boolean `true`, an inverted one `false`, a status's on
     * words; a status of no listed values guessed as the switch's on word, for the owner to confirm.
     *
     * @param list<Field> $fields
     * @return array{path: string, on: list<mixed>}|null
     */
    private function enabled(array $fields): ?array
    {
        $note = fn(string $state, string $note) => $this->findings->add('user.enabled', Findings::answer('enabled'), $state, $note, $this->reads());
        $boolean = Mapping::find($fields, Mapping::ENABLED);
        if ($boolean !== null) {
            $on = $boolean->is('boolean') ? true : 1;
            // A whole number named as a switch is read as 1 on, 0 off: so its name says, not its type.
            $note($boolean->is('boolean') ? Finding::FOUND : Finding::GUESSED, sprintf('%s: %s، %s یعنی روشن.', $this->seen(), Problems::latin($boolean->path), Problems::latin(json_encode($on) ?: '')));

            return ['path' => $boolean->path, 'on' => [$on]];
        }
        // A status of listed values: those of them that mean on — of one that has no off word, too.
        $status = Mapping::find($fields, Mapping::STATUS);
        foreach ($status === null ? $fields : [] as $field) {
            if ($field->is('string') && Lexicon::any($field->words(), ['status', 'state']) && Mapping::onValues($field->enum()) !== []) {
                $status = $field;

                break;
            }
        }
        // A number the request's status words give (1 on, 0 off), at the same name in the answer.
        if ($status === null && $this->onOff !== null && $this->statusField !== null) {
            foreach ($fields as $field) {
                if ($field->name === $this->statusField && $field->is('integer') && preg_match('/^-?\d+\z/', $this->onOff[0]) === 1) {
                    $note(Finding::GUESSED, sprintf('%s: %s؛ روشن یعنی %s، همان که درخواست‌ها برای روشن می‌فرستند.', $this->seen(), Problems::latin($field->path), Problems::latin($this->onOff[0])));

                    return ['path' => $field->path, 'on' => [(int) $this->onOff[0]]];
                }
            }
        }
        if ($status !== null) {
            $values = Mapping::switchValues($status);
            $on = $status->is('integer') && $values !== null ? [(int) $values[0]] : Mapping::onValues($status->enum());
            $note(Finding::GUESSED, sprintf('%s: %s؛ روشن یعنی %s.', $this->seen(), Problems::latin($status->path), implode('، ', array_map(static fn(mixed $value): string => Problems::latin((string) $value), $on))));

            return ['path' => $status->path, 'on' => $on];
        }
        $inverted = Mapping::find($fields, Mapping::DISABLED);
        if ($inverted !== null) {
            $note(Finding::FOUND, sprintf('%s: %s، نادرست یعنی روشن.', $this->seen(), Problems::latin($inverted->path)));

            return ['path' => $inverted->path, 'on' => [false]];
        }
        foreach ($fields as $field) {
            if ($field->is('string') && in_array($field->words(), [['status'], ['state']], true)) {
                $note(Finding::CONFIRM, sprintf('%s %s هست، اما %s مقدارهایش را نگفته؛ %s یعنی روشن حدس زده شد.', $this->seen(), Problems::latin($field->path), Findings::API, Problems::latin('active')));

                return ['path' => $field->path, 'on' => ['active']];
            }
        }
        $note(Finding::MISSING, 'جای روشن یا خاموش بودن کاربر در جواب «خواندن کاربر» پیدا نشد؛ آن را در ویرایشگر بدهید.');

        return null;
    }

    /**
     * A traffic place `$part` of the user (used, upload, download, limit) at the first of `$fields` (the others its
     * rivals), in its unit; its finding.
     *
     * @param non-empty-list<Field> $fields
     * @return array{path: string, unit: string}
     */
    private function traffic(string $part, array $fields): array
    {
        $guess = $this->units->of($fields[0], Units::TRAFFIC);
        $this->unitFinding($part, $fields[0], $guess, Units::TRAFFIC, array_slice($fields, 1));

        return ['path' => $fields[0]->path, 'unit' => $guess->value];
    }

    /**
     * Note the user's `$part` at `$field` and its unit: found where the description states the unit, else to confirm — and to
     * confirm where two places of its name state two units —; the place itself guessed where `$rivals` could be it too.
     * Of a traffic or an end (`$kind`) a request sends too, the note says the request goes in that unit.
     *
     * @param list<Field> $rivals
     */
    private function unitFinding(string $part, Field $field, Guess $guess, ?string $kind = null, array $rivals = []): void
    {
        [$label, $part, $source] = [Findings::answer($part), "user.{$part}", $this->reads()];
        // A rival is one as near the user's top: one inside a nested object is plainly another thing's.
        $rivals = array_values(array_filter($rivals, static fn(Field $rival): bool => $rival->depth === $field->depth));
        $sent = '';
        if ($kind !== null) {
            $this->shown["{$kind}:{$field->name}"] = true;
            $both = array_filter($this->requests->measured(), static fn(array $one): bool => $one[2] === $kind && $one[1]->name === $field->name) !== [];
            $sent = $both ? ' درخواست‌ها هم آن را به همین واحد می‌فرستند' : '';
        }
        $place = sprintf('%s: %s.', $this->seen(), Problems::latin($field->path));
        if ($rivals !== []) {
            $place .= sprintf(' %s هم شبیه آن است؛ اگر جای درست آن است، در ویرایشگر عوضش کنید.', implode('، ', array_map(static fn(Field $rival): string => Problems::latin($rival->path), $rivals)));
        }
        $this->findings->add($part, $label, $rivals === [] ? Finding::FOUND : Finding::GUESSED, $place, $source);
        $conflict = $kind !== null ? $this->units->conflict($field, $kind) : [];
        if ($conflict !== []) {
            $words = $kind === Units::TRAFFIC ? UnitGuess::TRAFFIC : UnitGuess::MOMENT;
            $this->findings->add("{$part}.unit", "{$label} › واحد", Finding::CONFIRM, sprintf(
                '%s واحد %s را در جاهای مختلف %s گفته است؛ اینجا %s گذاشته شد. واحد درست جواب و درخواست‌ها را در ویرایشگر بگذارید.',
                Findings::API,
                Problems::latin($field->name),
                implode(' و ', array_map(static fn(string $unit): string => $words[$unit] ?? $unit, $conflict)),
                $words[$guess->value] ?? $guess->value,
            ), $source);

            return;
        }
        $this->findings->add("{$part}.unit", "{$label} › واحد", $guess->stated ? Finding::FOUND : Finding::CONFIRM, $guess->why . match (true) {
            $guess->stated => $sent === '' ? '' : $sent . '.',
            default => ($sent === '' ? '' : $sent . '؛') . ' اگر درست نیست، واحد را در ویرایشگر عوض کنید.',
        }, $source);
    }

    /**
     * A field of the days left to a user's end (`days_left`, `remaining_days`): an end read as days left.
     *
     * @param list<Field> $fields
     */
    private static function daysLeft(array $fields): ?Field
    {
        foreach ($fields as $field) {
            $words = $field->words();
            if ($field->numeric() && in_array('day', $words, true) && Lexicon::any($words, ['left', 'remaining'])) {
                return $field;
            }
        }

        return null;
    }

    /**
     * A field of the time left to a user's end in other units (`expires_in`, `ttl`): what is not a moment of it.
     *
     * @param list<Field> $fields
     */
    private static function relativeEnd(array $fields): ?Field
    {
        foreach ($fields as $field) {
            $words = $field->words();
            if ($field->numeric() && (Lexicon::any($words, ['expire', 'expiry', 'end', 'ttl', 'validity', 'duration']) || preg_match('/from now|\bleft\b|remaining|until the/i', $field->about()) === 1)
                && !Mapping::is($field, Mapping::EXPIRE)) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Note each unit a request sends a traffic or an end in that the answer's findings did not show — a field the answer
     * names otherwise —: to confirm where the description does not state it.
     */
    public function requestUnits(): void
    {
        foreach ($this->requests->measured() as [$key, $field, $kind]) {
            $guess = $this->units->of($field, $kind);
            if ($guess->stated || isset($this->shown["{$kind}:{$field->name}"])) {
                continue;
            }
            $this->findings->add(
                "requests.{$key}.{$field->name}.unit",
                Findings::request($key) . ' › بدنه درخواست',
                Finding::CONFIRM,
                $guess->why . ' این درخواست آن را به همین واحد می‌فرستد؛ اگر درست نیست، جای‌نمای آن را در ویرایشگر عوض کنید.',
                $this->roles->best($key)?->label(),
            );
        }
    }

    /**
     * Whether the list `$list` shows of each user what `$user` (get's map) reads. One that does not (a slim list of names)
     * is not used, and said so: it would be read as users of no usage, no limit and no end, and the sync would write that
     * over every service. Without it, the shop asks user by user.
     *
     * @param array<string, mixed> $user
     */
    public function fullList(Facts $list, array $user): bool
    {
        $at = self::locate((array) $list->answer(), $this->answerName);
        $shown = $at !== null && $at[1] ? $at[2] : null;
        $lacks = [];
        foreach ([$user['name'], ...array_map(static fn(string $place): string => $user[$place]['path'] ?? '', ['used', 'upload', 'download', 'limit', 'expire', 'enabled'])] as $path) {
            if ($shown !== null && $path !== '' && SchemaFields::at($shown, $path) === null) {
                $lacks[$path] = Problems::latin($path);
            }
        }
        if ($shown !== null && $lacks === []) {
            return true;
        }
        $this->findings->drop('list');
        $this->findings->replace('requests.list', Findings::request('list'), Finding::GUESSED, $shown === null
            ? sprintf('%s نشان نمی‌دهد جواب %s کاربرها را با نام و مصرف و حجم و پایانشان دارد؛ پس به کار گرفته نشد و فروشگاه هر کاربر را تک‌تک می‌خواند. اگر چنین لیستی هست، آن را در ویرایشگر بنویسید.', Findings::API, Problems::latin($list->label()))
            : sprintf(
                'لیست کاربرهای %s %s را ندارد که «خواندن کاربر» می‌خواند؛ پس به کار گرفته نشد و فروشگاه هر کاربر را تک‌تک می‌خواند. اگر لیست کامل‌تری هست، آن را در ویرایشگر بنویسید.',
                Problems::latin($list->label()),
                implode('، ', $lacks),
            ), $list->label());

        return false;
    }

    /**
     * The list request's answer (`list`): where its users are, the count beside them, and its page's size when it pages.
     *
     * @return array<string, mixed>
     */
    public function listMap(Facts $list, ?int $pageSize): array
    {
        $answer = (array) $list->answer();
        $at = self::locate($answer, $this->answerName);
        $items = $at !== null && $at[1] ? $at[0] : (SchemaFields::lists($answer)[0][0] ?? '');
        $map = ['items' => $items];
        $total = self::countBeside($answer, $items);
        if ($total !== null) {
            $map['total'] = $total;
        }
        if ($pageSize !== null) {
            $map['page_size'] = $pageSize;
        }
        $this->findings->add('list', 'خواندن جواب › جای کاربرها', Finding::FOUND, sprintf('کاربرهای لیست در %s%s.', Findings::place($items), $total !== null ? '، تعدادشان در ' . Problems::latin($total) : ''), $list->label());

        return $map;
    }

    /**
     * The catalogue's answer (`packages`): its list, and each package's key, title, traffic in its unit (and the words
     * meaning unlimited it states), days, devices and price.
     *
     * @return array<string, mixed>
     */
    public function packagesMap(?Facts $catalogue): array
    {
        $label = 'خواندن جواب › پکیج‌ها';
        $found = $catalogue === null ? null : Mapping::packageList((array) $catalogue->answer());
        if ($found === null) {
            $this->findings->add('packages', $label, Finding::MISSING, 'جای پکیج‌ها در جواب «خواندن پکیج‌ها» پیدا نشد؛ آن را در ویرایشگر بدهید.', $catalogue?->label() ?? 'paths');

            return ['items' => '', 'key' => '', 'title' => '', 'traffic' => ['path' => '', 'unit' => 'gb'], 'days' => ''];
        }
        [$items, $fields] = $found;
        $source = $catalogue?->label();
        $key = Mapping::find($fields, Mapping::ID);
        $title = Mapping::find($fields, Mapping::TITLE);
        $traffic = Mapping::find($fields, Mapping::TRAFFIC);
        $days = Mapping::find($fields, Mapping::DAYS);
        $devices = Mapping::find($fields, Mapping::IP_LIMIT);
        $price = Mapping::find($fields, Mapping::PRICE);
        $map = ['items' => $items, 'key' => $key->path ?? '', 'title' => $title->path ?? ''];
        if ($traffic !== null) {
            $guess = UnitGuess::traffic($traffic);
            $map['traffic'] = ['path' => $traffic->path, 'unit' => $guess->value];
            $this->findings->add('packages.traffic.unit', "{$label} › حجم پکیج › واحد", $guess->stated ? Finding::FOUND : Finding::CONFIRM, $guess->why, $source);
            $unlimited = self::unlimitedWords($traffic);
            if ($unlimited !== []) {
                $map['unlimited'] = $unlimited;
                $this->findings->add('packages.unlimited', "{$label} › مقدارهای حجم نامحدود", Finding::FOUND, sprintf('%s گفته حجم نامحدود با %s نوشته می‌شود.', Findings::API, implode('، ', array_map(Problems::latin(...), $unlimited))), $source);
            }
        } else {
            $this->findings->add('packages.traffic', "{$label} › حجم پکیج", Finding::MISSING, 'جای حجم پکیج در جواب پکیج‌ها پیدا نشد؛ آن را در ویرایشگر بدهید.', $source);
            $map['traffic'] = ['path' => '', 'unit' => 'gb'];
        }
        $map['days'] = $days->path ?? '';
        if ($days === null) {
            $this->findings->add('packages.days', "{$label} › روزهای پکیج", Finding::MISSING, 'جای روزهای پکیج (به روز) در جواب پکیج‌ها پیدا نشد؛ آن را در ویرایشگر بدهید.', $source);
        }
        if ($devices !== null) {
            $map['devices'] = $devices->path;
        }
        if ($price !== null) {
            $map['price'] = $price->path;
        }
        // What was found, each by its place; what was not has its own finding.
        $parts = array_filter(['شناسه' => $key, 'نام' => $title, 'حجم' => $traffic, 'روزها' => $days, 'تعداد کاربر' => $devices, 'قیمت' => $price]);
        $this->findings->add('packages', $label, $key !== null && $title !== null && $traffic !== null && $days !== null ? Finding::FOUND : Finding::GUESSED, sprintf(
            'پکیج‌ها در %s%s.',
            Findings::place($items),
            $parts === [] ? '' : '؛ ' . implode('، ', array_map(static fn(string $what, Field $field): string => $what . ' ' . Problems::latin($field->path), array_keys($parts), $parts)),
        ), $source);

        return $map;
    }

    /**
     * The words a package's traffic says it is unlimited by: quoted in its description or listed in its enum, as words of
     * no limit — or, for a traffic that is a number or a text, the texts its description quotes: what it is when no number.
     *
     * @return list<string>
     */
    private static function unlimitedWords(Field $traffic): array
    {
        preg_match_all('/["\'“«]([^"\'”»]{1,30})["\'”»]/u', $traffic->about(), $quoted);
        $texts = array_values(array_unique(array_map(trim(...), [...$quoted[1], ...array_filter($traffic->enum(), is_string(...))])));
        $words = array_values(array_filter($texts, static fn(string $word): bool => preg_match('/unlimit|infinit|no limit|نامحدود/iu', $word) === 1));

        return $words !== [] || !$traffic->is('string') ? $words : array_values(array_filter($texts, static fn(string $word): bool => preg_match('/^[\p{L} _-]+\z/u', $word) === 1));
    }

    /**
     * The credit's answer (`balance`): what is left to spend, and whether the account is blocked.
     *
     * @return array<string, mixed>
     */
    public function balanceMap(Facts $balance): array
    {
        $fields = SchemaFields::fields((array) $balance->answer(), 2);
        $available = Mapping::find(array_values(array_filter($fields, static fn(Field $field): bool => in_array('available', $field->words(), true))), Mapping::AVAILABLE)
            ?? Mapping::find($fields, Mapping::AVAILABLE);
        $blocked = Mapping::find($fields, Mapping::BLOCKED);
        $map = [];
        if ($available !== null) {
            $map['available'] = $available->path;
        }
        if ($blocked !== null) {
            $map['blocked'] = ['path' => $blocked->path, 'values' => [true]];
        }
        $this->findings->add('balance', 'خواندن جواب › اعتبار پنل', $map === [] ? Finding::MISSING : Finding::FOUND, $map === []
            ? 'جای اعتبار مانده یا مسدود بودن در جواب اعتبار پیدا نشد؛ آن را در ویرایشگر بدهید.'
            : implode('، ', array_filter([$available !== null ? 'اعتبار مانده ' . Problems::latin($available->path) : '', $blocked !== null ? 'مسدود بودن ' . Problems::latin($blocked->path) : ''])) . '.', $balance->label());

        return $map;
    }

    /**
     * How the panel says what goes wrong (`errors`): no such user (notFound()), a name taken a create's 409, no credit
     * (noCredit()), and where a refusal's own words are.
     *
     * @return array<string, mixed>
     */
    public function errors(bool $many): array
    {
        $errors = ['not_found' => $this->notFound($many)];
        $create = $this->roles->best('create');
        if ($create !== null && isset($create->operation->responses['409'])) {
            $errors['taken'] = ['status' => [409]];
            $this->findings->add('errors.taken', 'خطاها › ' . Findings::ERRORS['taken'], Finding::FOUND, 'نام تکراری با 409 گفته می‌شود.', $create->label());
        }
        $codes = $this->packages ? $this->noCredit() : [];
        if ($codes !== []) {
            $errors['no_credit'] = ['status' => $codes];
        }
        [$message, $where] = $this->messagePath();
        if ($message !== null) {
            $errors['message'] = $message;
            $this->findings->add('errors.message', 'خطاها › ' . Findings::ERRORS['message'], Finding::FOUND, sprintf('متن خطای پنل در %s.', Problems::latin($message)), $where);
        }

        return $errors;
    }

    /**
     * How the panel says there is no such user: a 404 — of get, or of a read or delete by id where get is a list (a list
     * says it by leaving the user out) — with its words where an example gives them, else a 404 guessed for the owner to
     * confirm.
     *
     * @return array{status: list<int>, path?: string, contains?: string}
     */
    private function notFound(bool $many): array
    {
        $label = 'خطاها › ' . Findings::ERRORS['not_found'];
        $candidates = $many ? [...array_column($this->roles->candidates['get'] ?? [], 0), $this->roles->best('delete')] : [$this->get];
        foreach ($candidates as $fact) {
            $reply = $fact?->operation->responses['404'] ?? null;
            if ($fact === null || $reply === null) {
                continue;
            }
            if ($many) {
                $this->findings->add('errors.not_found', $label, Finding::FOUND, 'کاربری که نیست با 404 گفته می‌شود (در خواندن یا حذف با شناسه)؛ جستجوی بی‌نتیجه لیستی بدون آن نام است.', $fact->label());

                return ['status' => [404]];
            }
            $words = self::notFoundWords($reply);
            if ($words === null) {
                // A status alone also matches the 404 of a path the panel does not have: «تست اتصال» cannot tell them apart.
                $this->findings->add('errors.not_found', $label, Finding::CONFIRM, sprintf('کاربری که نیست با 404 گفته می‌شود، اما %s متن آن را نشان نمی‌دهد؛ 404 یک مسیر اشتباه هم همین است. اگر پنل متنی برای «کاربر پیدا نشد» دارد، آن را در «خطاها» بنویسید.', Findings::API), $fact->label());

                return ['status' => [404]];
            }
            $this->findings->add('errors.not_found', $label, Finding::FOUND, sprintf('کاربری که نیست با 404 گفته می‌شود و %s آن «%s» است، همان‌طور که نمونه جواب در %s نشان می‌دهد.', Problems::latin($words['path']), Problems::latin($words['contains']), Findings::API), $fact->label());

            return ['status' => [404]] + $words;
        }
        $this->findings->add('errors.not_found', $label, Finding::CONFIRM, sprintf('%s نگفته پنل برای کاربری که نیست چه جوابی می‌دهد؛ 404 حدس زده شد. با «تست اتصال» امتحانش کنید.', Findings::API), $this->reads());

        return ['status' => [404]];
    }

    /**
     * The statuses a purchase (a create, a renewal) is refused by for want of credit: a 402 or 403 whose words say so.
     *
     * @return list<int>
     */
    private function noCredit(): array
    {
        $codes = [];
        $buys = [];
        foreach ([$this->roles->best('create'), $this->roles->best('renew')] as $fact) {
            foreach ($fact === null ? [] : $fact->operation->responses as $status => $reply) {
                $said = $reply->description . ' ' . SchemaFields::about($reply->schema ?? []);
                if (in_array((string) $status, ['402', '403'], true) && preg_match('/credit|balance|billing|insufficient|wallet|fund|payment|invoice|اعتبار|موجودی|کیف پول/iu', $said) === 1) {
                    $codes[] = (int) $status;
                    $buys[] = $fact->label();
                }
            }
        }
        $codes = array_values(array_unique($codes));
        if ($codes !== []) {
            $this->findings->add('errors.no_credit', 'خطاها › ' . Findings::ERRORS['no_credit'], Finding::FOUND, sprintf('%s گفته خرید بدون اعتبار کافی با %s رد می‌شود.', Findings::API, implode('، ', $codes)), implode('، ', array_unique($buys)));
        }

        return $codes;
    }

    /**
     * The words a 404 answer says "no such user" by, where the description shows them: the text at its error path (the
     * answer's message field) in the answer's example, else the field's own — `{"detail": "User not found"}` gives
     * `detail` and `user not found`. Only a text about the user (it names one: user, client, account …) — never a route's
     * own "Not Found", which a path the panel does not have answers too —, and none naming one user (a quote, a digit);
     * null for none.
     *
     * @return array{path: string, contains: string}|null
     */
    private static function notFoundWords(Reply $reply): ?array
    {
        $schema = $reply->schema ?? [];
        $field = Mapping::find(SchemaFields::fields($schema, 2), Mapping::MESSAGE);
        if ($field === null) {
            return null;
        }
        $text = $schema['example'] ?? null;
        foreach (explode('.', $field->path) as $key) {
            $text = is_array($text) ? ($text[$key] ?? null) : null;
        }
        $text = is_string($text) ? $text : ($field->schema['example'] ?? null);
        if (!is_string($text) || trim($text) === '' || mb_strlen($text) > 200 || preg_match('/[\d"\'`«»“”]/u', $text) === 1) {
            return null;
        }

        return Lexicon::any(Lexicon::words($text), Lexicon::USERS) ? ['path' => $field->path, 'contains' => mb_strtolower(trim($text))] : null;
    }

    /**
     * Where the panel's own words of a refusal are — the message field its error answers have most —, and the first
     * operation that shows it; [null, null] for none.
     *
     * @return array{string|null, string|null}
     */
    private function messagePath(): array
    {
        $counts = [];
        $where = [];
        foreach ($this->sent as $fact) {
            foreach ($fact->operation->responses as $status => $reply) {
                if (preg_match('/^[45]/', (string) $status) !== 1 && (string) $status !== 'default') {
                    continue;
                }
                $field = $reply->schema === null ? null : Mapping::find(SchemaFields::fields($reply->schema, 1), Mapping::MESSAGE);
                if ($field !== null) {
                    $counts[$field->path] = ($counts[$field->path] ?? 0) + 1;
                    $where[$field->path] ??= $fact->label();
                }
            }
        }
        arsort($counts);
        $path = array_key_first($counts);

        return [$path, $path === null ? null : $where[$path]];
    }

    /**
     * Where the user is in an answer `$schema`: [root, whether it is a list's item, the user's schema] — the answer itself
     * when it has the user's name (`$name`, else a name or an id), else an object in it that has, else a list of such
     * objects; null for none.
     *
     * @param array<string, mixed> $schema
     * @return array{string, bool, array<string, mixed>}|null
     */
    public static function locate(array $schema, ?string $name): ?array
    {
        $holds = static function (array $object) use ($name): bool {
            $top = array_values(array_filter(SchemaFields::fields($object, 1), static fn(Field $field): bool => !$field->is('object')));

            return $name !== null ? self::fieldAt($top, $name) !== null : (Mapping::find($top, Mapping::USERNAME) ?? Mapping::find($top, Mapping::NAME) ?? Mapping::find($top, Mapping::ID)) !== null;
        };
        if ($schema === []) {
            return null;
        }
        if (SchemaFields::isObject($schema) && $holds($schema)) {
            return ['', false, $schema];
        }
        foreach (SchemaFields::fields($schema, 2) as $field) {
            if (SchemaFields::isObject($field->schema) && $holds($field->schema)) {
                return [$field->path, false, $field->schema];
            }
        }
        foreach (SchemaFields::lists($schema) as [$path, $items]) {
            if ($holds($items)) {
                return [$path, true, $items];
            }
        }

        return null;
    }

    /**
     * The field of `$fields` at path `$path`.
     *
     * @param list<Field> $fields
     */
    public static function fieldAt(array $fields, string $path): ?Field
    {
        foreach ($fields as $field) {
            if ($field->path === $path) {
                return $field;
            }
        }

        return null;
    }

    /**
     * The id of the plan a user has now, in the user: an `id` inside a nested object named as a plan or package, or as
     * the current or active one.
     *
     * @param list<Field> $fields
     */
    private static function secondId(array $fields): ?Field
    {
        $best = null;
        foreach ($fields as $field) {
            if ($field->depth !== 1 || !Mapping::is($field, Mapping::ID)) {
                continue;
            }
            $parent = Lexicon::words(substr($field->path, 0, (int) strrpos($field->path, '.')));
            if (Lexicon::any($parent, [...Lexicon::CATALOGUE, 'current', 'active'])) {
                if (Lexicon::any($parent, ['current', 'active'])) {
                    return $field;
                }
                $best ??= $field;
            }
        }

        return $best;
    }

    /**
     * Where an answer `$schema` counts the items of the list at `$items`: a count beside the list in the same object
     * (`total`, `count`) — never one of another object, which may count more than the list holds.
     *
     * @param array<string, mixed> $schema
     */
    public static function countBeside(array $schema, string $items): ?string
    {
        if ($items === '') {
            return null;
        }
        // Beside the list, or in an object beside it (`meta.total`), nearest first, up to the answer's top
        // (`_embedded.users` beside `page.totalElements`).
        $parent = $items;
        while ($parent !== '') {
            $parent = str_contains($parent, '.') ? substr($parent, 0, (int) strrpos($parent, '.')) : '';
            $object = SchemaFields::at($schema, $parent);
            foreach ($object === null ? [] : SchemaFields::fields($object, 2) as $field) {
                $words = $field->words();
                if ($field->numeric() && Lexicon::any($words, Lexicon::TOTAL) && !Lexicon::any($words, ['page', 'per', 'size', 'limit'])) {
                    return $parent === '' ? $field->path : "{$parent}.{$field->path}";
                }
            }
        }

        return null;
    }

    /** The operation a finding of the user's answer points to. */
    private function reads(): string
    {
        return $this->get?->label() ?? 'paths';
    }

    /** Where the user's fields were seen: without a read of the user, in the panel's other answers. */
    private function seen(): string
    {
        return $this->get !== null ? 'در جواب «خواندن کاربر»' : 'در جواب‌های پنل';
    }

    /** Note the user's `$part` at `$field`: guessed where there is no read of the user to have it. */
    private function placed(string $part, Field $field, string $why = ''): void
    {
        $this->findings->add(
            "user.{$part}",
            Findings::answer($part),
            $this->get === null ? Finding::GUESSED : Finding::FOUND,
            sprintf('%s: %s.', $this->seen(), Problems::latin($field->path)) . ($why !== '' ? " {$why}" : ''),
            $this->reads(),
        );
    }

    /** Note the user's `$part` (`$what`, in words) as not in its answer. */
    private function unplaced(string $part, string $what): void
    {
        $this->findings->add("user.{$part}", Findings::answer($part), Finding::MISSING, sprintf('جای %s در جواب «خواندن کاربر» پیدا نشد؛ آن را در ویرایشگر بدهید.', $what), $this->reads());
    }
}
