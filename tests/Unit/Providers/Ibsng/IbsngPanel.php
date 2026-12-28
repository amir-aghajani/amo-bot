<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Ibsng;

use App\Modules\Providers\Drivers\Ibsng\IbsngClient;
use App\Modules\Providers\Drivers\Ibsng\IbsngProvider;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * An IBSng A1.24 that keeps what it is told, by its own code's rules (core/user/user_handler.py, user_actions.py and
 * plugins/{periodic_accounting,rel_exp,abs_exp,nearest_exp,lock,multilogin,normal_user}.py): users and their raw
 * attributes, a clock and a time zone of its own. A connected user is kept twice, as IBSng keeps it: its rows, and what
 * was loaded of them as it signed in, which a session's end does not bring up to date and any change of the user reads
 * anew. So a change of the shop's is judged by who may sign in, until when and for how much, not by the calls it made. A
 * call can be made to fail before the panel did it or after.
 */
final class IbsngPanel
{
    public const ADMIN = 'shop';
    public const PASSWORD = 'S3cret-pass';

    private const QUOTA = 'traffic_periodic_accounting_daily';

    private const UNITS = ['Minutes' => 60, 'Hours' => 3600, 'Days' => 86_400, 'Months' => 2_592_000, 'Years' => 31_536_000];

    /**
     * Each user's rows, by its number (`attrs`: its own attributes, raw).
     *
     * @var array<int, array{name: string|null, password: string, group: string, credit: float, attrs: array<string, string>}>
     */
    public array $users = [];

    /**
     * What IBSng holds in memory of each connected user: its attributes as loaded; its sessions, in their order (since when,
     * bytes, those not counted, the port); of the quota's plugin its period (null: none as it signed in), what ended
     * sessions used, what was stored before, and whether it inserts its rows or updates them; and whether the first login
     * is still to be written.
     *
     * @var array<int, array{attrs: array<string, string>, sessions: list<array{since: int, bytes: int, from: int, port: int}>, period: string|null, ended: int, stored: int, inserts: bool, marks: bool}>
     */
    private array $online = [];

    /** @var array<string, array<string, string>> Each group's raw attributes */
    public array $groups = [
        '30d' => ['normal_charge' => 'Free'],
        'VIP' => ['normal_charge' => 'Free', 'multi_login' => '1'],
    ];

    /** @var array<string, list<array{cpm: float, cpk: float, assumed_kps?: int}>> Each charge's rules */
    public array $charges = ['Free' => [['cpm' => 0.0, 'cpk' => 0.0, 'assumed_kps' => 12800]], 'Paid' => [['cpm' => 0.0, 'cpk' => 0.0, 'assumed_kps' => 12800], ['cpm' => 0.0, 'cpk' => 1.5, 'assumed_kps' => 12800]], 'Empty' => []];

    public bool $god = true;

    public string $zone = 'Asia/Tehran';

    /** Which of the two moments of an hour gone through twice a local time is: the system's choice, not IBSng's. */
    public bool $laterPass = false;

    /** How far the panel's clock is ahead of the shop's. */
    public int $ahead = 0;

    /** Whether a kill reaches the VPN server, which then ends the session. */
    public bool $kills = true;

    /**
     * Run before a call of the method is answered: what happens on the panel between two calls of the shop's.
     *
     * @var array<string, \Closure(self): void>
     */
    public array $meanwhile = [];

    /** @var list<array{string, array<string, mixed>}> Every call: its method and its arguments, the sign-in left out */
    public array $calls = [];

    /** @var array<string, array{Response|\Throwable, bool}> The next failure of a method, and whether the panel did it first */
    private array $failures = [];

    /**
     * What answers every call in the panel's place, once set: an answer IBSng itself would not give.
     *
     * @var (\Closure(string $method, array<string, mixed> $asked): Response)|null
     */
    public ?\Closure $instead = null;

    private int $lastId = 100;

    private int $lastPort = 7000;

    public function provider(?LoggerInterface $logger = null): IbsngProvider
    {
        $http = new PanelHttp(new Client(['handler' => HandlerStack::create($this)]), $logger ?? new NullLogger());
        $connection = new PanelConnection('https://ibs.example/shop-rpc');

        return new IbsngProvider(new IbsngClient($http, $connection, new PanelCredentials(AuthMode::Password, username: self::ADMIN, password: self::PASSWORD)), $http->logger);
    }

    /** The next call of `$method` fails so, the panel having done it (`$done`) or not. */
    public function fail(string $method, Response|\Throwable $failure, bool $done = false): void
    {
        $this->failures[$method] = [$failure, $done];
    }

    /**
     * A user as an admin makes one by hand.
     *
     * @param array<string, string> $attrs
     */
    public function has(string $name, array $attrs = [], string $password = 'old-pass'): int
    {
        $this->users[++$this->lastId] = ['name' => $name, 'password' => $password, 'group' => '30d', 'credit' => 1.0, 'attrs' => $attrs];

        return $this->lastId;
    }

    /**
     * The user's own attributes, raw as the panel's table holds them.
     *
     * @return array<string, string>
     */
    public function attrs(string $name): array
    {
        return $this->users[$this->idOf($name)]['attrs'];
    }

    /** The customer signs in, one more session: null when let in, else why not. */
    public function signIn(string $name, string $password): ?string
    {
        $id = $this->idOf($name);
        $user = $this->users[$id];
        if (!isset($this->online[$id])) {
            $attrs = $user['attrs'];
            $kept = isset($attrs[self::QUOTA . '_reset']);
            $this->online[$id] = ['attrs' => $attrs, 'sessions' => [], 'period' => $attrs[self::QUOTA] ?? null, 'ended' => 0, 'stored' => $kept ? (int) $attrs[self::QUOTA . '_usage'] : 0, 'inserts' => !$kept, 'marks' => false];
        }
        // Each login takes the mark back, and only one that finds no first login in memory puts it there again.
        $this->online[$id]['marks'] = !isset($this->online[$id]['attrs']['first_login']);
        $this->online[$id]['attrs'] += ['first_login' => (string) $this->clock()];
        $why = $this->refuses($id, $password);
        if ($why !== null) {
            if ($this->online[$id]['sessions'] === []) {
                unset($this->online[$id]);
            }

            return $why;
        }
        $this->online[$id]['sessions'][] = ['since' => $this->clock(), 'bytes' => 0, 'from' => 0, 'port' => ++$this->lastPort];

        return null;
    }

    private function refuses(int $id, string $password): ?string
    {
        $user = $this->users[$id];
        $charge = $this->own($id, 'normal_charge');
        $abs = $this->own($id, 'abs_exp_date');
        $rel = $this->own($id, 'rel_exp_date');
        $limit = $this->own($id, self::QUOTA . '_limit');

        return match (true) {
            $this->own($id, 'lock') !== null => 'USER_LOCKED',
            $password !== $user['password'] => 'WRONG_PASSWORD',
            $charge === null => 'NO_CHARGE_DEFINED',
            $user['credit'] <= 0 => 'CREDIT_FINISHED',
            $abs !== null && (int) $abs < $this->clock() => 'ABS_EXP_DATE_REACHED',
            $rel !== null && (int) $this->own($id, 'first_login') + (int) $rel <= $this->clock() => 'REL_EXP_DATE_REACHED',
            $limit !== null && $this->counted($id) >= (int) $limit => 'TRAFFIC_QUOTA_EXCEEDED',
            count($this->online[$id]['sessions'] ?? []) >= (int) ($this->own($id, 'multi_login') ?? 1) => 'MAX_CONCURRENT',
            default => null,
        };
    }

    /** Traffic of one of the user's sessions, the first unless said. */
    public function transfers(string $name, int $bytes, int $session = 0): void
    {
        $this->online[$this->idOf($name)]['sessions'][$session]['bytes'] += $bytes;
    }

    /** One of the user's sessions ends, the first unless said. */
    public function signOut(string $name, int $session = 0): void
    {
        $this->ends($this->idOf($name), $session);
    }

    /** What the panel counts the user to have used. */
    public function used(string $name): int
    {
        return $this->counted($this->idOf($name));
    }

    /** How many sessions the panel holds the user to have. */
    public function sessions(string $name): int
    {
        return count($this->online[$this->idOf($name)]['sessions'] ?? []);
    }

    /** @return list<string> The methods called, in order */
    public function methods(): array
    {
        return array_column($this->calls, 0);
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        [$method, $asked] = IbsngAnswers::called($request);
        if ([$asked['auth_name'] ?? null, $asked['auth_pass'] ?? null, $asked['auth_type'] ?? null] !== [self::ADMIN, self::PASSWORD, 'ADMIN']) {
            return new FulfilledPromise(IbsngAnswers::fault('INCORRECT_PASSWORD|Incorrect password'));
        }
        unset($asked['auth_name'], $asked['auth_pass'], $asked['auth_type']);
        ksort($asked);
        $this->calls[] = [$method, $asked];
        if ($this->instead !== null) {
            return new FulfilledPromise(($this->instead)($method, $asked));
        }
        $between = $this->meanwhile[$method] ?? null;
        unset($this->meanwhile[$method]);
        $between?->__invoke($this);

        [$failure, $done] = $this->failures[$method] ?? [null, true];
        unset($this->failures[$method]);
        $answer = $done ? $this->answer($method, $asked) : null;

        return match (true) {
            $failure instanceof \Throwable => new RejectedPromise($failure),
            default => new FulfilledPromise($failure ?? $answer),
        };
    }

    /** @param array<string, mixed> $asked */
    private function answer(string $method, array $asked): Response
    {
        try {
            $value = match ($method) {
                'perm.hasPerm' => $asked['perm_name'] === 'GOD' && $asked['admin_username'] === self::ADMIN && $this->god,
                'group.listGroups' => array_map(strval(...), array_keys($this->groups)),
                'group.getGroupInfo' => $this->group($asked['group_name']),
                'charge.listChargeRules' => array_map(static fn(array $rule): array => $rule + ['type' => 'Internet'], $this->charges[$asked['charge_name']]),
                'user.getUserInfo' => $this->infos($asked),
                'user.searchUser' => [count($this->users), array_slice(array_keys($this->users), $asked['from'], $asked['to'] - $asked['from'])],
                'report.getOnlineUsers' => [$this->listed($asked['conds']['username_starts_with']), []],
                'user.addNewUsers' => $this->add($asked),
                'user.updateUserAttrs' => $this->update((int) $asked['user_id'], $asked['attrs'], $asked['to_del_attrs']),
                'normal_user.changePassword' => $this->rename($asked),
                'user.killUser' => $this->kill((int) $asked['user_id'], (int) $asked['unique_id_val'], $asked['kill']),
                'user.delUser' => $this->delete((int) $asked['user_id']),
                default => throw new \RuntimeException(sprintf('Handler --%s-- has not method --%s--', ...explode('.', $method))),
            };

            // A whole number past 32 bits is more than Python's writer takes: the answer breaks down, whoever is in it.
            return self::fits($value) ? IbsngAnswers::ok($value) : new Response(500);
        } catch (\RuntimeException $e) {
            return IbsngAnswers::fault($e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function group(string $name): array
    {
        $attrs = $this->groups[$name] ?? throw new \RuntimeException("GROUP_NAME_INVALID|Group name {$name} is invalid");

        return ['group_id' => 1, 'group_name' => $name, 'comment' => '', 'owner_id' => 0, 'owner_name' => 'system', 'raw_attrs' => (object) $attrs, 'attrs' => (object) $attrs];
    }

    /**
     * @param array<string, mixed> $asked
     * @return object Each user by its number
     */
    private function infos(array $asked): object
    {
        $ids = isset($asked['normal_username']) ? [$this->idOf($asked['normal_username'])] : array_map(intval(...), explode(',', $asked['user_id']));

        return (object) array_combine($ids, array_map($this->info(...), $ids));
    }

    /** @return array<string, mixed> */
    private function info(int $id): array
    {
        $user = $this->users[$id] ?? throw new \RuntimeException("USERID_DOESNT_EXISTS|User with user id {$id} does not exists");
        $online = $this->online[$id] ?? null;
        $raw = $online['attrs'] ?? $user['attrs'];
        $attrs = $raw;
        unset($attrs[self::QUOTA . '_reset']);
        if ($user['name'] !== null) {
            $attrs += ['normal_username' => $user['name'], 'normal_password' => $user['password']];
        }
        if (isset($attrs['rel_exp_date'])) {
            [$attrs['rel_exp_date'], $attrs['rel_exp_date_unit']] = self::formatted((int) $attrs['rel_exp_date']);
        }
        if (isset($attrs['first_login'])) {
            $attrs['first_login'] = $this->local((int) $attrs['first_login']);
        }
        if (isset($attrs['abs_exp_date'])) {
            $attrs = ['abs_exp_date' => $this->local((int) $attrs['abs_exp_date']), 'abs_exp_date_unit' => 'gregorian'] + $attrs;
        }
        $rel = $this->own($id, 'rel_exp_date');
        $abs = $this->own($id, 'abs_exp_date');
        // The end counted from the first login is taken as it is, past what the clock holds too (nearest_exp.py).
        $end = $rel !== null && isset($raw['first_login']) ? (int) $raw['first_login'] + (int) $rel : 0x7FFFFFFF;
        $end = $abs !== null ? min($end, (int) $abs) : $end;
        if ($end !== 0x7FFFFFFF) {
            $attrs += ['nearest_exp_date' => $this->local($end), 'nearest_exp_date_epoch' => $end, 'time_to_nearest_exp_date' => $end - $this->clock() + 0.25];
        }
        if ($online !== null ? $online['period'] !== null : isset($raw[self::QUOTA . '_reset'])) {
            $attrs[self::QUOTA . '_usage'] = (string) $this->counted($id);
        }

        return [
            'basic_info' => ['user_id' => $id, 'owner_id' => 5, 'owner_name' => self::ADMIN, 'credit' => $user['credit'], 'group_id' => 1, 'group_name' => $user['group'], 'creation_date' => '2026-12-01 10:00'],
            'attrs' => $attrs,
            'online_status' => $online !== null,
        ];
    }

    /**
     * @param array<string, mixed> $asked
     * @return list<int>
     */
    private function add(array $asked): array
    {
        $this->group($asked['group_name']);
        if ($asked['owner_name'] !== self::ADMIN) {
            throw new \RuntimeException("ADMIN_USERNAME_INVALID|Admin Username {$asked['owner_name']} is invalid");
        }
        $this->users[++$this->lastId] = ['name' => null, 'password' => '', 'group' => $asked['group_name'], 'credit' => (float) $asked['credit'], 'attrs' => []];

        return [$this->lastId];
    }

    /**
     * Whole or not at all, as its transaction is; attributes changed first, then those taken away.
     *
     * @param array<string, mixed> $attrs
     * @param list<string> $dropped
     */
    private function update(int $id, array $attrs, array $dropped): string
    {
        $user = $this->users[$id] ?? throw new \RuntimeException("USERID_DOESNT_EXISTS|User with user id {$id} does not exists");
        // What a change goes by is what is loaded of the user, not its rows.
        $has = $this->online[$id]['attrs'] ?? $user['attrs'];
        if (!$this->god && array_key_exists(self::QUOTA, $attrs)) {
            throw new \RuntimeException("DONT_HAVE_PERMISSION|Admin doesn't have permission");
        }
        if (isset($attrs['normal_username'])) {
            foreach (['normal_password', 'normal_generate_password', 'normal_generate_password_len', 'normal_save_usernames'] as $key) {
                array_key_exists($key, $attrs) || throw new \RuntimeException("'{$key}'");
            }
            if (in_array($attrs['normal_username'], array_column($this->users, 'name'), true)) {
                throw new \RuntimeException("NORMAL_USERNAME_EXISTS|Internet username(s) {$attrs['normal_username']} already exist");
            }
            [$user['name'], $user['password']] = [$attrs['normal_username'], $attrs['normal_password']];
        }
        if (isset($attrs[self::QUOTA])) {
            is_string($attrs[self::QUOTA . '_limit'] ?? null) || throw new \RuntimeException("'" . self::QUOTA . "_limit'");
            if (isset($has[self::QUOTA]) && $has[self::QUOTA] !== (string) $attrs[self::QUOTA]) {
                array_push($dropped, self::QUOTA . '_usage', self::QUOTA . '_reset');
            }
        }
        if (isset($attrs['abs_exp_date'])) {
            $attrs['abs_exp_date'] = match ($attrs['abs_exp_date_unit']) {
                'gregorian' => $this->moment($attrs['abs_exp_date']),
                // Written as a local time first, and read back from that (AbsDateWithUnit).
                'minutes' => $this->moment((new \DateTimeImmutable('@' . (int) floor($this->clock() + (float) $attrs['abs_exp_date'] * 60)))->setTimezone(new \DateTimeZone($this->zone))->format('Y-m-d H:i:s')),
                default => throw new \RuntimeException("INVALID_ABS_EXP_DATE|Absolute Expiration Date is Invalid: {$attrs['abs_exp_date_unit']}"),
            };
        }
        if (isset($attrs['rel_exp_date'])) {
            $attrs['rel_exp_date'] *= self::UNITS[$attrs['rel_exp_date_unit']];
            if ($attrs['rel_exp_date'] > 20 * self::UNITS['Years']) {
                throw new \RuntimeException('INVALID_REL_EXP_DATE|Relative Expiration Date is Invalid');
            }
        }
        $kept = array_diff_key($attrs, array_flip(['normal_username', 'normal_password', 'normal_generate_password', 'normal_generate_password_len', 'normal_save_usernames', 'abs_exp_date_unit', 'rel_exp_date_unit']));
        $user['attrs'] = array_diff_key(array_map(self::text(...), $kept) + $user['attrs'], array_flip(array_filter($dropped, static fn(string $name): bool => array_key_exists($name, $has))));
        $this->users[$id] = $user;
        $this->reload($id);

        return '';
    }

    /** A connected user read from its rows again (LoadedUser._reload(), then each plugin's). */
    private function reload(int $id): void
    {
        if (!isset($this->online[$id])) {
            return;
        }
        $online = $this->online[$id];
        $online['attrs'] = $this->users[$id]['attrs'];
        $online['marks'] = !isset($online['attrs']['first_login']);
        $online['attrs'] += ['first_login' => (string) ($online['sessions'][count($online['sessions']) - 1]['since'] ?? $this->clock())];
        $period = $online['attrs'][self::QUOTA] ?? null;
        if ($online['period'] !== null && $period !== null) {
            if ($period !== $online['period']) {
                [$online['ended'], $online['stored'], $online['inserts']] = [0, 0, true];
                foreach (array_keys($online['sessions']) as $nth) {
                    $online['sessions'][$nth]['from'] = $online['sessions'][$nth]['bytes'];
                }
            } elseif (isset($online['attrs'][self::QUOTA . '_usage'])) {
                $online['stored'] = (int) $online['attrs'][self::QUOTA . '_usage'];
            }
            $online['period'] = $period;
        }
        $this->online[$id] = $online;
    }

    /** @param array<string, mixed> $asked */
    private function rename(array $asked): string
    {
        $id = $this->idOf($asked['normal_username']);
        $this->users[$id]['password'] = $asked['password'];
        $this->reload($id);

        return '';
    }

    private function kill(int $id, int $port, bool $kill): string
    {
        $nth = array_search($port, array_column($this->online[$id]['sessions'] ?? [], 'port'), true);
        if (!is_int($nth)) {
            throw new \RuntimeException("NOT_ONLINE|User {$id} is not online on 1 , {$port}");
        }
        if (!$kill) {
            // Struck off the list, nothing of it is written.
            $this->left($id, $nth);
        } elseif ($this->kills) {
            $this->ends($id, $nth);
        }

        return '';
    }

    private function delete(int $id): string
    {
        $this->users[$id] ?? throw new \RuntimeException("USERID_DOESNT_EXISTS|User with user id {$id} does not exists");
        if (isset($this->online[$id])) {
            throw new \RuntimeException("DELETE_USER_IS_ONLINE|Can't delete user with id {$id}, because he is online");
        }
        unset($this->users[$id]);

        return '';
    }

    /**
     * @param list<string> $prefixes
     * @return list<array<string, mixed>>
     */
    private function listed(array $prefixes): array
    {
        $sessions = [];
        foreach ($this->users as $id => $user) {
            foreach ($this->online[$id]['sessions'] ?? [] as $session) {
                if ($user['name'] !== null && array_filter($prefixes, static fn(string $prefix): bool => str_starts_with($user['name'], $prefix)) !== []) {
                    $sessions[] = ['user_id' => $id, 'normal_username' => $user['name'], 'ras_ip' => '10.0.0.1', 'unique_id' => 'port', 'unique_id_val' => (string) $session['port'], 'in_bytes' => 1.0, 'attrs' => (object) []];
                }
            }
        }

        return $sessions;
    }

    /**
     * A session's end, as User.logout() makes it: what each plugin has to write in one transaction. The quota's rows are
     * inserted the first time; where they are there already the key refuses them, nothing is written, and the session is
     * not taken off either.
     */
    private function ends(int $id, int $nth): void
    {
        $online = $this->online[$id] ?? throw new \LogicException("User {$id} is not connected.");
        $session = $online['sessions'][$nth];
        $online['ended'] += $session['bytes'] - $session['from'];
        $online['sessions'][$nth]['from'] = $session['bytes'];
        $rows = $this->users[$id]['attrs'];
        if ($online['period'] !== null) {
            $usage = [self::QUOTA . '_usage' => (string) ($online['ended'] + $online['stored']), self::QUOTA . '_reset' => 'at a time'];
            if ($online['inserts'] && array_intersect_key($usage, $rows) !== []) {
                $this->online[$id] = ['inserts' => false] + $online;

                return;
            }
            $rows = $online['inserts'] ? $rows + $usage : array_replace($rows, array_intersect_key($usage, $rows));
            $online['inserts'] = false;
        }
        if ($online['marks']) {
            $rows += ['first_login' => $online['attrs']['first_login']];
            $online['marks'] = false;
        }
        $this->users[$id]['attrs'] = $rows;
        $this->online[$id] = $online;
        $this->left($id, $nth);
    }

    /** A session off the list of those open; with the last one, the user out of memory. */
    private function left(int $id, int $nth): void
    {
        array_splice($this->online[$id]['sessions'], $nth, 1);
        if ($this->online[$id]['sessions'] === []) {
            unset($this->online[$id]);
        }
    }

    private function counted(int $id): int
    {
        $online = $this->online[$id] ?? null;
        if ($online === null) {
            return (int) ($this->users[$id]['attrs'][self::QUOTA . '_usage'] ?? 0);
        }

        return $online['ended'] + $online['stored'] + array_sum(array_map(static fn(array $session): int => $session['bytes'] - $session['from'], $online['sessions']));
    }

    /** An attribute of the user's, or of its group's where it has none. */
    private function own(int $id, string $attr): ?string
    {
        return ($this->online[$id]['attrs'] ?? $this->users[$id]['attrs'])[$attr] ?? $this->groups[$this->users[$id]['group']][$attr] ?? null;
    }

    private function idOf(string $name): int
    {
        foreach ($this->users as $id => $user) {
            if ($user['name'] === $name) {
                return $id;
            }
        }

        throw new \RuntimeException("NORMAL_USERNAME_DOESNT_EXISTS|User with Internet username {$name} does not exists");
    }

    private function clock(): int
    {
        return now()->getTimestamp() + $this->ahead;
    }

    /** A local time as the panel's system reads it (time.mktime()): of the two moments one may be, always the same one. */
    private function moment(string $local): int
    {
        $zone = new \DateTimeZone($this->zone);
        $moment = (new \DateTimeImmutable($local, $zone))->getTimestamp();
        $other = $moment + ($this->laterPass ? 3600 : -3600);

        return (new \DateTimeImmutable("@{$other}"))->setTimezone($zone)->format('Y-m-d H:i:s') === $local ? $other : $moment;
    }

    /** A value as the panel's table takes it: text, whose tags lose their brackets (dbText(), escapeTags()). */
    private static function text(mixed $value): string
    {
        return (string) preg_replace('/<(?!br( \/)?>)(.*?)>/', ' - $2 - ', (string) $value);
    }

    private static function fits(mixed $value): bool
    {
        return is_int($value) ? abs($value) <= 0x7FFFFFFF : !(is_array($value) || is_object($value)) || array_filter((array) $value, static fn(mixed $of): bool => !self::fits($of)) === [];
    }

    /** A moment by the panel's clock, to the minute (AbsDate.getGregorianDate()). */
    private function local(int $moment): string
    {
        return (new \DateTimeImmutable("@{$moment}"))->setTimezone(new \DateTimeZone($this->zone))->format('Y-m-d H:i');
    }

    /**
     * RelativeDate.getFormattedDate().
     *
     * @return array{int, string}
     */
    private static function formatted(int $seconds): array
    {
        $unit = match (true) {
            $seconds % 3600 !== 0 || $seconds < 3600 => 'Minutes',
            $seconds % 86_400 !== 0 || $seconds < 86_400 => 'Hours',
            $seconds % 2_592_000 !== 0 || $seconds < 2_592_000 => 'Days',
            $seconds % 31_536_000 !== 0 || $seconds < 86_400 * 30 * 365 => 'Months',
            default => 'Years',
        };

        return [intdiv($seconds, self::UNITS[$unit]), $unit];
    }
}
