<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Marzneshin;

use App\Core\Support\Sleeper;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\MarzbanFamily;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;
use App\Modules\Providers\Support\UserPages;
use Psr\Log\LoggerInterface;

/**
 * ProviderInterface for Marzneshin panels (MarzneshinClient::FLOOR and later), on MarzneshinClient — the client of one
 * server's panel, built by MarzneshinDriver::connect().
 *
 * A client is a Marzneshin user, addressed by username (the contract's `name`) through /api/users/{username}. The panel
 * keeps names in lower case and looks them up as written, so every path is lowered. The shop's inbounds are its
 * **services**, keyed by id: a service is a set of inbounds on any of the panel's nodes, and a user may be in several.
 *
 * **A term from the first connection is the panel's own** (`start_on_first_use`, its length in `usage_duration`), and
 * the customer can connect while it waits. A user is active while it is switched on, within its quota and not past a
 * fixed end — a term still waiting is none (app/db/models.py, User.is_active and User.expired) —, so a new one is sent
 * to its nodes as it is made (app/routes/user.py, add_user()). The panel's review, every 30 seconds, gives it its end
 * once traffic was seen on it since it was made or last changed (app/tasks/review_users.py). A deadline is
 * `fixed_date` with `expire_date`, a moment without a zone, in UTC (compared with datetime.utcnow()); no end is `never`.
 *
 * There is no `status` in a user's answer, unlike Marzban's: whether it is switched on is `enabled`, apart from whether
 * it is used up or ended. A change of a user (PUT) never touches the switch, its services or its link, and always sends
 * the whole term: a release that has not come out yet (master, d3b25e23) breaks on a PUT that leaves the term out, and
 * 0.6.0 to 0.6.2 refuse it.
 *
 * A non-sudo admin sees only the users it made, and is told the same of a user that is gone as of another admin's
 * (MarzneshinApiException::hidesAnothersClient()); its panel is not listed at once (listClients()).
 *
 * The subscription link is /sub/{username}/{key} (linkOf()); the user's key makes its configs' ids and passwords too, so
 * a new key — the panel's revoke — ends both. Its configs come from the panel's subscription route (configsOf()).
 */
final class MarzneshinProvider implements ProviderInterface
{
    private const USERS = '/api/users';
    private const SERVICES = '/api/services';

    /** The most rows the panel gives a page (fastapi-pagination's Page: past it, a 422). */
    private const PAGE_SIZE = 100;

    /**
     * What a name brought from Marzban may have and Marzneshin's own answers do not take (its `^\w{3,32}$`): the panel fails
     * at any list with such a user in it.
     */
    private const FOREIGN = ['-', '.', '@'];

    /** The most pages one listing reads (50,000 users), so a misbehaving panel cannot keep a sync paging forever. */
    private const MAX_PAGES = 500;

    /** The field of a user that came with MarzneshinClient::FLOOR: how the panel's age is told. */
    private const SINCE_FLOOR = 'sub_revoked_at';

    /**
     * How recently Marzneshin must have seen a user's traffic to count it online: two of its records of traffic, 30
     * seconds apart by default (TASKS_RECORD_USER_USAGES_INTERVAL).
     */
    private const ONLINE_WINDOW_SECONDS = 60;

    /** Seconds waited before each try at switching a user back on (switchedOn()): a panel starting anew is up within them. */
    private const TRIES_AFTER = [0, 1, 2];

    private const NEVER = 'never';
    private const FIXED = 'fixed_date';
    private const FIRST_USE = 'start_on_first_use';

    /** A moment as Marzneshin takes one: no zone, in UTC. */
    private const MOMENT = 'Y-m-d\TH:i:s';

    /**
     * An activation deadline that never comes: a day by which a waiting term starts whether or not its customer connected
     * cannot be cleared by the API (null is "no change"), only moved.
     */
    private const NO_ACTIVATION = '9999-12-31T00:00:00';

    /** Names that are a route of the panel's own: DELETE /api/users/expired is its clean-up of ended users. */
    private const RESERVED = ['expired'];

    /** A user's key as the panel mints one (secrets.token_hex(16)), and what a username is in a link. */
    private const KEY = '/^[0-9a-f]{32}\z/';
    private const NAME = '/^\w{3,32}\z/u';

    /** Whether the admin signed in with is a sudo admin, once asked (sudo()). */
    private ?bool $sudo = null;

    /** @var array<string, true> The names of the users this client made and deleted again itself (withdraw()), until it makes one by the name anew. */
    private array $withdrawn = [];

    public function __construct(
        private readonly MarzneshinClient $client,
        private readonly PanelConnection $connection,
        private readonly LoggerInterface $logger,
        private readonly Sleeper $sleeper,
    ) {}

    /**
     * Held to what only Marzneshin answers — its page of users, which neither Marzban nor Guard has at that address in
     * that shape —, to a list the panel can answer (listable()), to the version the shop works with (known()), and to an
     * admin that can sell: one that may change users. Such a panel or admin is refused now, not at a sale.
     */
    public function testConnection(): void
    {
        $users = $this->listable();
        if ($users !== [] && (Raw::string($users[0], 'username') === '' || Raw::string($users[0], 'key') === '')) {
            throw self::notTheApi('an answer whose users are none of its');
        }
        $this->known($users[0] ?? null);

        $admin = $this->client->get(MarzneshinClient::ADMIN);
        if (!is_bool($admin['is_sudo'] ?? null)) {
            throw self::notTheApi('an answer that is no admin');
        }
        if (!$admin['is_sudo'] && !Raw::bool($admin, 'modify_users_access')) {
            throw AuthenticationException::insufficientScope('modify_users_access', MarzneshinApiException::HINT_PERMISSION);
        }
    }

    /** Marzneshin reports no host statistics: counts of its users and nodes alone. */
    public function status(): PanelStatus
    {
        throw new UnsupportedOperationException('Marzneshin reports no host statistics.');
    }

    /**
     * Every service the admin may give (a non-sudo one's: those given to it), keyed by its id and titled by its name,
     * with its users. One without an inbound puts its users on no node: switched off.
     */
    public function listInbounds(): array
    {
        $inbounds = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $services = PanelHttp::rows($this->client->get(self::SERVICES, ['page' => $page, 'size' => self::PAGE_SIZE]), 'items');
            foreach ($services as $service) {
                $id = Raw::int($service, 'id');
                if ($id <= 0) {
                    continue;
                }
                // A service may have no name (its column takes null).
                $name = Raw::string($service, 'name') !== '' ? Raw::string($service, 'name') : "#{$id}";
                $inbounds[$id] = new InboundInfo(
                    key: (string) $id,
                    tag: $name,
                    remark: $name,
                    enabled: Raw::array($service, 'inbound_ids') !== [],
                    clientCount: count(Raw::array($service, 'user_ids')),
                );
            }
            if (count($services) < self::PAGE_SIZE) {
                break;
            }
        }

        return array_values($inbounds);
    }

    /** Marzneshin has no switch for its subscription route: every user it answers about carries a link. */
    public function servesSubscriptions(): bool
    {
        return true;
    }

    /**
     * One POST: the user on its services, with its limits and term. The user answered is held to what was sent: the panel
     * drops a service it does not have, or the admin may not give, without a word (app/db/crud.py, create_user()) — less
     * than its customer paid for, so such a user is taken back. Marzneshin makes a user switched on only, so one wanted
     * off is made, then switched off, and taken back when that is refused.
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        if ($inboundKeys === []) {
            throw new \InvalidArgumentException('A Marzneshin user is made in services: pass at least one id.');
        }
        if (in_array(mb_strtolower($spec->name), self::RESERVED, true)) {
            throw MarzneshinApiException::reservedName($spec->name);
        }

        $services = array_values(array_unique(array_map(intval(...), $inboundKeys)));
        $sent = self::limits($spec);
        unset($this->withdrawn[mb_strtolower($spec->name)]);
        $user = self::written($this->client->post(self::USERS, ['service_ids' => $services] + $sent + MarzbanFamily::note($spec)), $spec->name);
        $reaches = self::reaches($user, $services);
        if (!$reaches || !self::keeps($user, $sent)) {
            throw $this->takenBack($spec->name, services: !$reaches);
        }
        if (!$spec->enabled) {
            return $this->clientOf(MarzbanFamily::switchedOff(fn(): array => $this->switched($spec->name, false) ?? ['enabled' => false] + $user, fn() => $this->withdraw($spec->name)));
        }

        return $this->clientOf(ProviderException::afterwards(fn(): array => $this->served($user)));
    }

    /**
     * One PUT with the user's limits and its whole term, its services left out, which keeps them; the answer held to what
     * was sent. The traffic is the term's alone — no reset on a schedule the panel kept (an adopted user's): the quota
     * is once a term. A term that waits, on a user with an activation deadline, is sent once more with that deadline
     * moved out of the way: the panel keeps one from an earlier term, unseen until the user waits again, and would start
     * the new term by it at once.
     *
     * The PUT leaves the switch alone, so a user that is to run is made to first (running()): what fails there left the
     * terms unsent, and a caller that tries again sends them once. After the PUT there is then nothing left to do but in
     * the moment the panel's review came between (served()). One wanted off is switched off after it.
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $path = self::path($spec->name);
        $sent = self::limits($spec);
        if ($spec->enabled) {
            ProviderException::readBefore(fn(): array => $this->running($spec->name));
        }
        $user = self::written($this->client->put($path, $sent + MarzbanFamily::note($spec)), $spec->name);

        return ProviderException::afterwards(function () use ($path, $sent, $spec, $user): ClientInfo {
            if (self::activates($user, $sent)) {
                $user = self::written($this->client->put($path, ['activation_deadline' => self::NO_ACTIVATION] + $sent), $spec->name);
            }
            if (!self::keeps($user, $sent)) {
                throw MarzneshinApiException::notKept('PUT', $path);
            }

            if (Raw::bool($user, 'enabled') !== $spec->enabled) {
                $user = $spec->enabled ? $this->switchedOn($spec->name) : $this->switched($spec->name, false) ?? ['enabled' => false] + $user;
            }

            // One wanted off is never put back on its nodes: that would switch it on.
            return $this->clientOf($spec->enabled ? $this->served($user) : $user);
        });
    }

    /** revoke_sub: a new key, so a new link and new ids and passwords; every link and config handed out before stops working. */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        $user = self::written($this->client->post(self::path($name) . '/revoke_sub'), $name);

        return ProviderException::afterwards(fn(): ClientInfo => $this->clientOf($user));
    }

    /**
     * One POST, the panel's own switch, which keeps the user's term, waiting or not. One switched so already is done — but
     * one on already is read, as it may be off its nodes all the same (served()).
     */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $user = $this->switched($name, $enabled);
        if ($enabled) {
            ProviderException::afterwards(fn(): array => $this->served($user ?? $this->user($name)));
        }
    }

    /** One DELETE: off its nodes, gone for the API, its name free again. */
    public function deleteClient(string $name): void
    {
        $this->client->delete(self::path($name));
    }

    /**
     * Presence comes with the user: when its traffic was last seen. A user hidden from a non-sudo admin is a refusal, never
     * "gone" — but for one this client made and deleted again itself (withdraw()): that it knows without the panel's
     * word, and saying so keeps a refused sale from being tried under one name after another, each made and deleted.
     */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        try {
            $user = $this->user($name);
        } catch (NotFoundException) {
            return null;
        } catch (MarzneshinApiException $e) {
            return $e->hidesAnothersClient() && isset($this->withdrawn[mb_strtolower($name)]) ? null : throw $e;
        }

        $seen = Raw::moment($user['online_at'] ?? null);

        return $this->clientOf($user, online: $presence ? $seen !== null && $seen->getTimestamp() >= now()->getTimestamp() - self::ONLINE_WINDOW_SECONDS : null);
    }

    /**
     * Every user (users()), a client each — for a sudo admin: any other sees only the users it made, so its panel is not
     * listed at once and the caller asks for each client.
     */
    public function listClients(): array
    {
        if (!$this->sudo()) {
            throw new UnsupportedOperationException('The Marzneshin admin signed in with is no sudo admin and lists only the users it made; its clients are read one by one.');
        }

        $clients = [];
        foreach ($this->users() as $user) {
            $client = $this->clientOf($user);
            if ($client->name !== '') {
                $clients[$client->name] = $client;
            }
        }

        return array_values($clients);
    }

    /**
     * A subscription link names its user before the key (ClientLink::$pairs): that user is read, and is the one only when
     * its key is the link's — another key means the link was revoked. A key whose link names nobody the panel shows (one
     * with a format after the key, say) is looked for among every user, and so is a config, by the id or password the
     * panel makes of each user's key (credentialsOf()). A config of a host that carries fixed credentials is everyone's:
     * matched by no one.
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        $settled = [];
        foreach ($link->pairs as [$name, $token]) {
            $user = preg_match(self::KEY, $token) === 1 ? $this->named($name) : null;
            if ($user === null) {
                continue;
            }
            if (Raw::string($user, 'key') === $token) {
                return $this->clientOf($user);
            }
            $settled[] = $token;
        }
        $keys = array_diff(preg_grep(self::KEY, $link->tokens) ?: [], $settled);
        if ($keys === [] && $link->credentials === []) {
            return null;
        }

        foreach ($this->users() as $user) {
            $key = Raw::string($user, 'key');
            if (in_array($key, $keys, true) || $link->hasCredential(...self::credentialsOf($key))) {
                return $this->clientOf($user);
            }
        }

        return null;
    }

    /** The panel's own reset: the usage to zero, a user out of traffic back on its nodes (served()), one switched off left so. */
    public function resetClientTraffic(string $name): void
    {
        $user = self::written($this->client->post(self::path($name) . '/reset'), $name);
        ProviderException::afterwards(fn(): array => $this->served($user));
    }

    /**
     * The user read for its key, then its links as the panel's subscription route gives them (MarzneshinClient::configs()),
     * which leaves no mark on the user. One that is used up, ended or switched off has none: the panel gives a
     * placeholder in their place. A host reached through others (a chain) has no link of its own there.
     */
    public function configsOf(string $name): array
    {
        $user = $this->user($name);

        return Raw::bool($user, 'is_active', true) ? $this->client->configs(Raw::string($user, 'username'), Raw::string($user, 'key')) : [];
    }

    /**
     * The first page of the panel's users, once it is known that the panel can list them all. One user whose name its own
     * answer does not take fails every list it is in with a 500 — and, worse for a seller, the panel's review too: it
     * stops at that user when it ends (app/tasks/review_users.py), so users after it are neither cut nor their terms
     * started. Users past the first page are asked for by what only such a name has.
     *
     * @return list<array<string, mixed>>
     * @throws ProviderException
     */
    private function listable(): array
    {
        try {
            $page = $this->client->get(self::USERS, ['page' => 1, 'size' => self::PAGE_SIZE]);
            $users = PanelHttp::rows($page, 'items');
            if (count($users) < Raw::int($page, 'total')) {
                foreach (self::FOREIGN as $character) {
                    $this->client->get(self::USERS, ['page' => 1, 'size' => 1, 'username' => $character]);
                }
            }
        } catch (MarzneshinApiException $e) {
            throw $e->isCrash() ? MarzneshinApiException::brokenList() : $e;
        }

        return $users;
    }

    /**
     * The user `$name` as it stands before a change that is to leave it running: switched on, and on its nodes.
     *
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function running(string $name): array
    {
        $user = $this->user($name);

        return Raw::bool($user, 'enabled') ? $this->served($user) : $this->switchedOn($name);
    }

    /**
     * `$user` once it is on its nodes. The panel may count one as active (`is_active`) and yet have taken it off them
     * (`activated` false): its review looks for ended users by the database's clock (User.expired's SQL form,
     * `func.now()`), everything else by UTC, so on a database set to Tehran's time a user is cut 3.5 hours early, and a
     * change of its term then sees it active before and after and sends it nowhere (app/routes/user.py, modify_user()) —
     * nor does a node that connects again (crud.get_node_users()). Switched off and on, it is sent (enable_user()).
     *
     * That a user has to be is proof enough of such a clock, and logged each time: the panel's review cuts it again, not
     * now but within its half minute, when its end is that near still. The switch on is asked for whatever became of the
     * switch off, whose answer may be the only thing lost; a user left off all the same is logged as an error by name.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function served(array $user): array
    {
        if (!self::unserved($user)) {
            return $user;
        }
        $name = Raw::string($user, 'username');
        $this->logger->warning('Marzneshin at {host} had user {name} off its nodes though it is active; it is switched off and on. The clock of the panel\'s database is not on UTC: services end early until it is', ['host' => $this->host(), 'name' => $name]);

        $failed = null;
        try {
            $this->switched($name, false);
        } catch (NotFoundException $e) {
            throw $e;
        } catch (ProviderException $failed) {
            // Its answer lost, it may be off: the switch on tells.
        }
        try {
            $user = $this->switchedOn($name);
        } catch (NotFoundException $e) {
            throw $e;
        } catch (ProviderException $e) {
            $this->logger->error('Marzneshin at {host} may have user {name} switched off, and did not switch it back on: switch the service off and on once the panel answers ({reason})', ['host' => $this->host(), 'name' => $name, 'reason' => $e->getMessage()]);

            throw $e;
        }

        return self::unserved($user) ? throw $failed ?? MarzneshinApiException::clockApart(self::path($name)) : $user;
    }

    /**
     * The user `$name` switched on, asked for as often as TRIES_AFTER says, whatever failed: a service paid for is off
     * until it is done, and asked twice it is done once.
     *
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function switchedOn(string $name): array
    {
        $failed = null;
        foreach (self::TRIES_AFTER as $seconds) {
            if ($seconds > 0) {
                $this->sleeper->sleep($seconds);
            }
            try {
                return $this->switched($name, true) ?? $this->user($name);
            } catch (NotFoundException $e) {
                throw $e;
            } catch (ProviderException $failed) {
                // Tried again.
            }
        }

        throw $failed;
    }

    /**
     * Whether the panel counts the user as active but has it off its nodes.
     *
     * @param array<string, mixed> $user
     */
    private static function unserved(array $user): bool
    {
        return Raw::bool($user, 'is_active') && !Raw::bool($user, 'activated', true);
    }

    /** The panel's host, for the log. */
    private function host(): string
    {
        return (string) parse_url($this->connection->baseUrl, PHP_URL_HOST);
    }

    /**
     * Refuses a panel that is not known to be MarzneshinClient::FLOOR or later. Marzneshin does not say its version, so
     * it is told by a field of its users: of `$user`, one of them, or — on a panel without any — of the description of
     * its API it serves.
     *
     * @param array<string, mixed>|null $user
     * @throws ProviderException
     */
    private function known(?array $user): void
    {
        $fields = $user;
        if ($fields === null) {
            $schemas = Raw::array(Raw::array($this->client->description() ?? [], 'components'), 'schemas');
            $fields = Raw::array(Raw::array($schemas, 'UserResponse'), 'properties');
        }
        if ($fields === []) {
            throw MarzneshinApiException::unknownVersion(MarzneshinClient::FLOOR);
        }
        if (!array_key_exists(self::SINCE_FLOOR, $fields)) {
            throw MarzneshinApiException::tooOld(MarzneshinClient::FLOOR);
        }
    }

    /** Whether the admin signed in with is a sudo admin, asked once for the client's life. */
    private function sudo(): bool
    {
        return $this->sudo ??= Raw::bool($this->client->get(MarzneshinClient::ADMIN), 'is_sudo');
    }

    /**
     * What a write sends of a client but its services and note: its name, which a change must name too, its quota — 0 for
     * none — and its whole term, the parts it does not use as null.
     *
     * @return array{username: string, data_limit: int, data_limit_reset_strategy: string, expire_strategy: string, expire_date: string|null, usage_duration: int|null}
     */
    private static function limits(ClientSpec $spec): array
    {
        $deadline = $spec->expiry->deadline();
        $pending = $spec->expiry->pendingSeconds();

        return [
            'username' => $spec->name,
            'data_limit' => $spec->totalBytes,
            'data_limit_reset_strategy' => 'no_reset',
            'expire_strategy' => match (true) {
                $pending !== null => self::FIRST_USE,
                $deadline !== null => self::FIXED,
                default => self::NEVER,
            },
            'expire_date' => $deadline?->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT),
            'usage_duration' => $pending,
        ];
    }

    /**
     * Whether the panel kept the quota and term a write sent (limits()).
     *
     * @param array<string, mixed> $user
     * @param array{data_limit: int, expire_strategy: string, expire_date: string|null, usage_duration: int|null, ...} $sent
     */
    private static function keeps(array $user, array $sent): bool
    {
        return Raw::int($user, 'data_limit') === $sent['data_limit']
            && Raw::string($user, 'expire_strategy') === $sent['expire_strategy']
            && ($sent['expire_date'] === null || Raw::moment($user['expire_date'] ?? null)?->getTimestamp() === Raw::moment($sent['expire_date'])?->getTimestamp())
            && ($sent['usage_duration'] === null || Raw::int($user, 'usage_duration') === $sent['usage_duration']);
    }

    /**
     * Whether the user is in each of `$services` and in no other.
     *
     * @param array<string, mixed> $user
     * @param list<int> $services
     */
    private static function reaches(array $user, array $services): bool
    {
        $kept = array_map(intval(...), Raw::stringsOf($user['service_ids'] ?? null));

        return count($kept) === count($services) && array_diff($services, $kept) === [];
    }

    /**
     * Whether a waiting term just sent would start at an activation deadline the user has.
     *
     * @param array<string, mixed> $user
     * @param array{expire_strategy: string, ...} $sent
     */
    private static function activates(array $user, array $sent): bool
    {
        $deadline = $sent['expire_strategy'] === self::FIRST_USE ? Raw::moment($user['activation_deadline'] ?? null) : null;

        return $deadline !== null && $deadline < Raw::moment(self::NO_ACTIVATION);
    }

    /**
     * The refusal of a user just made otherwise than it was sent, once it is deleted again: nothing of it is left
     * (ProviderException::beforeWrite()). One the panel will not delete is there still, a failure after the write.
     */
    private function takenBack(string $name, bool $services): MarzneshinApiException
    {
        try {
            $this->withdraw($name);
        } catch (ProviderException) {
            return MarzneshinApiException::notKept('POST', self::USERS, $services)->afterWrite();
        }

        return MarzneshinApiException::notKept('POST', self::USERS, $services, deleted: true)->beforeWrite();
    }

    /**
     * Deletes the user `$name` this client just made, and remembers that it did, for its own life and until it makes one by
     * that name again: findClient() then knows it for gone. A user of that name that is hidden after it can only be
     * another admin's, never a service of the shop's — which the admin that made it is shown —, and the panel refuses its
     * name to a new user itself (a 409).
     *
     * @throws ProviderException
     */
    private function withdraw(string $name): void
    {
        $this->client->delete(self::path($name));
        $this->withdrawn[mb_strtolower($name)] = true;
    }

    /**
     * The user `$name` switched on or off by the panel, as it answers it; null when it says that it is so already (a 409).
     *
     * @return array<string, mixed>|null
     * @throws ProviderException
     */
    private function switched(string $name, bool $on): ?array
    {
        try {
            return self::written($this->client->post(self::path($name) . ($on ? '/enable' : '/disable')), $name);
        } catch (MarzneshinApiException $e) {
            return $e->alreadySo() ? null : throw $e;
        }
    }

    /**
     * Every user, page by page (UserPages), ordered by the unique username so a page boundary never shifts on a stable
     * panel; those the admin made, for a non-sudo one. The panel fails a whole page (a 500) for one user its own answer
     * does not take (listable()): it is then not listed at once, the caller asks for each client, and the log says what
     * else it may mean.
     *
     * @return \Generator<int, array<string, mixed>>
     * @throws UnsupportedOperationException past MAX_PAGES, or for a page the panel fails at
     */
    private function users(): \Generator
    {
        return UserPages::each('Marzneshin', self::PAGE_SIZE, self::MAX_PAGES, function (int $offset, int $size): array {
            try {
                $page = $this->client->get(self::USERS, ['page' => intdiv($offset, $size) + 1, 'size' => $size, 'order_by' => 'username']);
            } catch (MarzneshinApiException $e) {
                if (!$e->isCrash()) {
                    throw $e;
                }
                $this->logger->warning('Marzneshin at {host} fails at listing its users: it may have stopped ending services too, as one user with a name it does not take stops its review; the connection test says what to do', ['host' => $this->host()]);

                throw new UnsupportedOperationException('The Marzneshin panel fails at listing its users; its clients are read one by one.', 0, $e);
            }

            return ['users' => PanelHttp::rows($page, 'items')] + (isset($page['total']) ? ['total' => $page['total']] : []);
        });
    }

    /**
     * The user a link names `$name`; null for no name a user can have, and for one the panel does not have or does not
     * show.
     *
     * @return array<string, mixed>|null
     * @throws ProviderException
     */
    private function named(string $name): ?array
    {
        if (preg_match(self::NAME, $name) !== 1 || preg_match(self::KEY, $name) === 1) {
            return null;
        }
        try {
            return $this->user($name);
        } catch (NotFoundException) {
            return null;
        } catch (MarzneshinApiException $e) {
            return $e->hidesAnothersClient() ? null : throw $e;
        }
    }

    /**
     * What the configs of a user with `$key` carry, as the panel makes them (app/utils/keygen.py): the xxh128 hash of the
     * key — as a UUID, and as a password in hex —, or the key itself where the panel's AUTH_GENERATION_ALGORITHM is
     * `plain`.
     *
     * @return list<string>
     */
    private static function credentialsOf(#[\SensitiveParameter] string $key): array
    {
        if ($key === '') {
            return [];
        }
        $credentials = [];
        foreach ([hash('xxh128', $key), $key] as $made) {
            array_push($credentials, $made, (string) preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})\z/', '$1-$2-$3-$4-$5', $made));
        }

        return $credentials;
    }

    /**
     * The user `$name`, read by its username.
     *
     * @return array<string, mixed>
     * @throws NotFoundException when the panel has none, and says so (to a sudo admin)
     * @throws ProviderException
     */
    private function user(string $name): array
    {
        return MarzbanFamily::held($this->client->get(self::path($name)), $name, MarzneshinClient::HINT_NOT_API);
    }

    /**
     * The user `$name` a write answered with; an answer without it is a failure after the write.
     *
     * @param array<mixed> $answer
     * @return array<string, mixed>
     * @throws UnexpectedResponseException
     */
    private static function written(array $answer, string $name): array
    {
        return MarzbanFamily::written($answer, $name, MarzneshinClient::HINT_NOT_API);
    }

    /**
     * A user as the contract's client. Marzneshin counts one total, reported as download (the shop adds the two), and
     * keeps no limit of devices or addresses.
     *
     * @param array<string, mixed> $user
     * @throws UnexpectedResponseException for a term that is not understood
     */
    private function clientOf(array $user, ?bool $online = null): ClientInfo
    {
        return new ClientInfo(
            name: Raw::string($user, 'username'),
            enabled: Raw::bool($user, 'enabled'),
            downloadBytes: Raw::int($user, 'used_traffic'),
            totalBytes: Raw::int($user, 'data_limit'),
            expiry: self::expiry($user),
            subscriptionUrl: $this->linkOf($user),
            online: $online,
            lastOnlineAt: Raw::moment($user['online_at'] ?? null),
        );
    }

    /**
     * The user's term by its strategy. One in other words, or without its moment or length, is not understood: read as
     * no end, it would be a service that never ends.
     *
     * @param array<string, mixed> $user
     * @throws UnexpectedResponseException
     */
    private static function expiry(array $user): Expiry
    {
        $strategy = Raw::string($user, 'expire_strategy');
        $deadline = $strategy === self::FIXED ? Raw::moment($user['expire_date'] ?? null) : null;
        $pending = $strategy === self::FIRST_USE ? Raw::int($user, 'usage_duration') : 0;

        return match (true) {
            $deadline !== null => Expiry::at($deadline),
            $pending > 0 => Expiry::afterFirstUse($pending),
            $strategy === self::NEVER => Expiry::never(),
            default => throw self::notTheApi('a user whose term is not understood'),
        };
    }

    /**
     * The link the customer gets: /sub/{username}/{key} after what the panel puts before it — its own setting, or the
     * user's admin's —, or, with an address of the server's own for links, the user's name and key after that. Both are
     * needed: PanelConnection::subscriptionLink() would keep the last part alone. A link of the panel's that is a path,
     * or an address without http(s), is made on the panel's own address, which always serves it.
     *
     * @param array<string, mixed> $user
     */
    private function linkOf(array $user): ?string
    {
        $name = Raw::string($user, 'username');
        $key = Raw::string($user, 'key');
        if ($name === '' || $key === '') {
            return null;
        }
        $own = rawurlencode($name) . '/' . rawurlencode($key);
        if ($this->connection->subscriptionUrl !== null) {
            return "{$this->connection->subscriptionUrl}/{$own}";
        }
        $link = Raw::string($user, 'subscription_url');

        return preg_match('#^https?://#i', $link) === 1 ? $link : "{$this->connection->baseUrl}/sub/{$own}";
    }

    private static function notTheApi(string $what): UnexpectedResponseException
    {
        return new UnexpectedResponseException(200, $what, hint: MarzneshinClient::HINT_NOT_API);
    }

    /** A user's route, its name in lower case: the panel keeps names so, and looks them up as written. */
    private static function path(string $name): string
    {
        return self::USERS . '/' . rawurlencode(mb_strtolower($name));
    }
}
