<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Zagros;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\MarzbanFamily;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;
use App\Modules\Providers\Support\UserPages;
use Psr\Log\LoggerInterface;

/**
 * ProviderInterface for Zagros panels (ZagrosClient::FLOOR and later), on ZagrosClient — the client of one server's
 * panel, built by ZagrosDriver::connect().
 *
 * Zagros is Marzban's fork that runs other cores beside Xray — sing-box, WireGuard, OpenVPN, SoftEther, SSH … —, one
 * user holding accounts on any of them under one quota, one term and one link. It keeps Marzban's routes: a client is a
 * user, addressed by username (the contract's `name`) through /api/user/{username}. The shop's inbounds are the
 * inbounds of every core the panel runs, as its own grant picker lists them (catalog()), each keyed `<core>:<tag>`. A
 * user is made on its Xray inbounds as Marzban makes one — a proxy of each protocol they speak, settings left for the
 * panel to mint, and their tags by protocol — and on the other cores' by `core_access`, core by core. That map is
 * always sent as a user is made, empty too: left out, the panel would add every inbound of every other core by its own
 * default.
 *
 * **No term waits for the first connection here.** Zagros has Marzban's "on hold", but a user on hold is given nothing
 * to connect with: its subscription lists no config to an app (the accounts of a user that is not `active` are left
 * out of it, Xray's too), and its accounts on the other cores are switched off. So a term from the first connection
 * starts as it is written — the deadline that far from now (term()), which the shop mirrors —, as Remnawave's does; one
 * a user made on the panel by hand still waits is read as waiting, and started by the shop's next write. A deadline is
 * `expire` in unix seconds, 0 for none. A new user and an update are held to the end they sent (keeps()): an admin whose
 * own account ends may have its users' ends cut to that day, without a word.
 *
 * ClientSpec::$ipLimit is the limit the server chose (DeviceLimit): the user's `ip_limit`, the source addresses it may
 * connect from at once across every core; its `device_limit`, the devices enrolled to read the subscription; or both.
 * Every create and update writes the two, the one not chosen 0, so a server's changed choice leaves no stale limit.
 * An update that names no next plan drops the one a user had (Zagros's update_user, as Marzban's), so every update is
 * sent the one the user has (nextPlan()). It sends the user's proxies and inbounds never — left out, they stay — and
 * its grants on the other cores only where it makes the user active again (resumed()): Zagros switches such an account
 * back on without its settings, which leaves a sing-box account that stops the whole core's next changes and a
 * WireGuard one with keys its customer does not have; sent its grants, it writes each account whole instead. Where a
 * core of them is off or fails, the panel stops halfway, the user active on its row and switched off on Xray: the change
 * is then sent once more without them (grants(), write()).
 *
 * A non-sudo admin sees only the users it made: its panel is not listed at once (listClients()), and another admin's
 * user is refused with what to do about it (ZagrosApiException::refused()).
 *
 * The subscription link is the user's `subscription_url`, as the panel's «Subscriptions» settings shape it, made
 * absolute against the panel's address when it is a path. Zagros signs a fresh token into every answer, each valid
 * until the link is revoked, so the link a sync brings is a new one that works alongside the old. Its configs are the
 * user's `links`, its Xray configs alone (configsOf()).
 */
final class ZagrosProvider implements ProviderInterface
{
    /** The core Zagros keeps from Marzban, whose inbounds a user reaches by its proxies rather than by a grant. */
    private const XRAY = 'xray';

    /** What a user of Xray speaks: the protocols a proxy can be of. */
    private const XRAY_PROTOCOLS = ['vmess', 'vless', 'trojan', 'shadowsocks'];

    /** The inbounds this admin may give a user, core by core — the panel's own picker for it. */
    private const CATALOG = '/api/zagros/access-catalog';

    /** How recently Zagros must have seen a user on any core to count it online — its dashboard's window. */
    private const ONLINE_WINDOW_SECONDS = 90;

    /** Users read per request when the whole panel is listed: Zagros reads each one's grants on its own. */
    private const PAGE_SIZE = 250;

    /** The most pages one listing reads (50,000 users), so a misbehaving panel cannot keep a sync paging forever. */
    private const MAX_PAGES = 200;

    private const USER = '/api/user/';

    /** What a next plan is, as Zagros takes it back (NextPlanModel). */
    private const NEXT_PLAN = ['data_limit', 'expire', 'add_remaining_traffic', 'fire_on_either'];

    /** The proxy settings that are credentials: a protocol's id or password. */
    private const CREDENTIALS = ['id', 'password'];

    /** A user's auto-delete days that keep the panel from ever deleting it (crud.autodelete_expired_users skips negatives). */
    private const NEVER_AUTODELETE = -1;

    /**
     * An on-hold duration Zagros reads as none: its API cannot clear one (0 means "no change"), and its share code skips
     * a negative duration — so a duration a user had, which no term the shop writes waits for, is overwritten with it.
     */
    private const NO_DURATION = -1;

    /** Why a core the catalog does not list is expected to refuse a user's grants, for the log. */
    private const MISSING = 'off or without inbounds';

    /** Whether the admin signed in with is a sudo admin, once asked (sudo()). */
    private ?bool $sudo = null;

    public function __construct(
        private readonly ZagrosClient $client,
        private readonly PanelConnection $connection,
        private readonly LoggerInterface $logger,
        /** Which of the panel's limits holds a user to its plan's devices. */
        private readonly DeviceLimit $limit = DeviceLimit::Ip,
    ) {}

    /**
     * Held to what only Zagros answers — its grant picker's catalog, which a Marzban panel does not have —, to the
     * version the shop works with, and to an admin that can sell: one that may change users, and is not held to the
     * panel's templates, which the shop never names. An older panel or such an admin is refused now, not at a sale.
     */
    public function testConnection(): void
    {
        $this->catalog();

        $version = Raw::string($this->client->get('/api/system'), 'version');
        if (preg_match('/^v?(\d+\.\d+\.\d+)/', $version, $number) !== 1 || version_compare($number[1], ZagrosClient::FLOOR, '<')) {
            throw ZagrosApiException::tooOld($version, ZagrosClient::FLOOR);
        }

        $admin = $this->client->get('/api/admin');
        $level = self::usersLevel($admin);
        if ($level !== 'edit') {
            throw AuthenticationException::insufficientScope("users: {$level}", ZagrosApiException::HINT_PERMISSION);
        }
        if (Raw::array($admin, 'allowed_template_ids') !== []) {
            throw AuthenticationException::insufficientScope('allowed_template_ids', ZagrosApiException::HINT_TEMPLATES_ONLY);
        }
    }

    /**
     * The panel host's vitals and its built-in Xray core. Zagros reports no disk or uptime there, and its other cores'
     * states only to an admin that may read its «Cores» section.
     */
    public function status(): PanelStatus
    {
        $system = $this->client->get('/api/system');
        $core = $this->client->get('/api/core');

        return new PanelStatus(
            cpuPercent: Raw::float($system, 'cpu_usage'),
            memoryUsedBytes: Raw::int($system, 'mem_used'),
            memoryTotalBytes: Raw::int($system, 'mem_total'),
            diskUsedBytes: 0,
            diskTotalBytes: 0,
            coreState: Raw::bool($core, 'started') ? CoreState::Running : CoreState::Stopped,
            coreName: 'Xray',
            coreVersion: Raw::string($core, 'version'),
        );
    }

    /**
     * Every inbound the admin may give a user, core by core (catalog()), keyed `<core>:<tag>` and tagged with its tag.
     * An Xray inbound is one of the panel's running config — Marzban's GET /api/inbounds, which says its port, transport
     * and security: one the catalog lists but that config does not (made in the studio and not applied, or of a protocol
     * no user speaks) carries no user and is left out. Another core's inbound is what the catalog says of it: its
     * protocol and, where it has one, its security; it is named with its core, so two cores' inbounds are told apart.
     * Zagros counts no users per inbound, and lists only the cores it runs.
     */
    public function listInbounds(): array
    {
        $catalog = $this->catalog();
        $running = isset($catalog[self::XRAY]) ? $this->xray() : [];

        $inbounds = [];
        foreach ($catalog as $core => $group) {
            // A core or a tag written in digits alone is a number as an array's key.
            $core = (string) $core;
            foreach ($group['inbounds'] as $tag => $inbound) {
                $tag = (string) $tag;
                if ($core !== self::XRAY) {
                    $inbounds[] = new InboundInfo(
                        key: self::key($core, $tag),
                        tag: $tag,
                        remark: strcasecmp($tag, $group['name']) === 0 ? $group['name'] : "{$tag} ({$group['name']})",
                        enabled: $group['enabled'],
                        protocol: $inbound['protocol'] !== '' ? $inbound['protocol'] : null,
                        security: $inbound['security'],
                    );

                    continue;
                }

                [$protocol, $row] = $running[$tag] ?? [null, []];
                if ($protocol === null) {
                    continue;
                }
                $port = $row['port'] ?? null;
                $inbounds[] = new InboundInfo(
                    key: self::key($core, $tag),
                    tag: $tag,
                    remark: $tag,
                    enabled: $group['enabled'],
                    protocol: $protocol,
                    port: is_int($port) || (is_string($port) && ctype_digit($port)) ? (int) $port : null,
                    network: Raw::string($row, 'network') !== '' ? Raw::string($row, 'network') : null,
                    security: Raw::string($row, 'tls') !== '' ? Raw::string($row, 'tls') : null,
                );
            }
        }

        return $inbounds;
    }

    /**
     * Zagros has no switch for its subscription route: every user it answers about carries a link. (A panel set to its
     * application's login serves a page with no configs there — the owner's choice on the panel, which no route an
     * admin without its «Subscriptions» section can read says.)
     */
    public function servesSubscriptions(): bool
    {
        return true;
    }

    /**
     * One POST: the user on its Xray inbounds and its grants on the other cores (access()), its limits and its term —
     * started now when it is one from the first connection (term()). The user answered is held to the end sent: one the
     * panel made with an earlier one is less than its customer paid for, and is taken back (cutShort()). Zagros makes a
     * user active only, so one wanted off is made, then switched off, and taken back when that is refused.
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        if ($inboundKeys === []) {
            throw new \InvalidArgumentException('A Zagros user is made on inbounds: pass at least one inbound key.');
        }

        $access = ProviderException::readBefore(fn(): array => $this->access($inboundKeys));
        $term = self::term($spec->expiry, true);
        $user = self::written($this->client->post('/api/user', [
            'username' => $spec->name,
            ...$access,
            'data_limit' => $spec->totalBytes,
            'data_limit_reset_strategy' => 'no_reset',
            ...$this->limit->fields($spec->ipLimit),
            // Never removed by the panel's own clean-up of ended users (USERS_AUTODELETE_DAYS): the shop removes an ended
            // service itself, after its renewal window — a user's days are set only as it is made.
            'auto_delete_in_days' => self::NEVER_AUTODELETE,
        ] + $term + MarzbanFamily::note($spec)), $spec->name);
        $path = self::path($spec->name);
        if (!self::keeps($user, $term)) {
            throw $this->cutShort($path);
        }
        if (!$spec->enabled) {
            $user = self::written(MarzbanFamily::switchedOff(fn(): array => $this->client->put($path, ['status' => 'disabled']), fn() => $this->client->delete($path)), $spec->name);
        }

        return $this->clientOf($user, online: null);
    }

    /**
     * The user read, then one PUT with its next plan sent back (nextPlan()): the panel keeps the user's proxies, inbounds
     * and link, and its grants — sent back only when the update makes active a user that was not (grants()). The
     * traffic is the term's alone — no reset on a schedule the panel kept (an adopted user's): the quota is once a term
     * —, a duration the user was waiting with is overwritten (NO_DURATION), and the answer is held to the end sent:
     * another is a failure after the write.
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $path = self::path($spec->name);
        $before = ProviderException::readBefore(fn(): array => $this->user($spec->name));
        [$grants, $missing] = $spec->enabled && Raw::string($before, 'status') !== 'active' ? $this->grants($before) : [[], null];
        $term = self::term($spec->expiry, $spec->enabled);
        $user = self::written($this->write($spec->name, [
            'data_limit' => $spec->totalBytes,
            'data_limit_reset_strategy' => 'no_reset',
            ...$this->limit->fields($spec->ipLimit),
        ] + $term + self::noDuration($before) + MarzbanFamily::note($spec) + self::nextPlan($before), $grants, $missing), $spec->name);
        if (!self::keeps($user, $term)) {
            throw ZagrosApiException::notKept('PUT', $path)->afterWrite();
        }

        return $this->clientOf($user, online: null);
    }

    /**
     * revoke_sub: a new link and fresh credentials on Xray and on every other core that renews its own — one that
     * cannot, or fails to just then, keeps its account as it was, which the panel says in its log alone —; every link
     * signed before stops working.
     */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        return $this->clientOf(self::written($this->client->post(self::path($name) . '/revoke_sub'), $name), online: null);
    }

    /**
     * The user read, then switched — once it is not as asked already —, its next plan sent back. Switched on, it goes
     * back to its term (switchedOn()) with its grants on the other cores (grants()).
     */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $user = ProviderException::readBefore(fn(): array => $this->user($name));
        $off = Raw::string($user, 'status') === 'disabled';
        if ($off === !$enabled) {
            return;
        }

        [$grants, $missing] = $enabled ? $this->grants($user) : [[], null];
        $this->write($name, ($enabled ? self::switchedOn($user) : ['status' => 'disabled']) + self::nextPlan($user), $grants, $missing);
    }

    /** One DELETE: the user and its account on every core. Zagros's own "User not found" is the contract's NotFoundException. */
    public function deleteClient(string $name): void
    {
        $this->client->delete(self::path($name));
    }

    /** Presence comes with the user: seen on any core within Zagros's own window. */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        try {
            $user = $this->user($name);
        } catch (NotFoundException) {
            return null;
        }

        $seen = Raw::moment($user['online_at'] ?? null);

        return $this->clientOf($user, online: $presence ? $seen !== null && $seen->getTimestamp() >= now()->getTimestamp() - self::ONLINE_WINDOW_SECONDS : null);
    }

    /**
     * Every user (users()), a client each — for a sudo admin: any other sees only the users it made, so its panel is not
     * listed at once and the caller asks for each client (another admin's then refused, in words that say what to do).
     */
    public function listClients(): array
    {
        if (!$this->sudo()) {
            throw new UnsupportedOperationException('The Zagros admin signed in with is no sudo admin and lists only the users it made; its clients are read one by one.');
        }

        $clients = [];
        foreach ($this->users() as $user) {
            $client = $this->clientOf($user, online: null);
            if ($client->name !== '') {
                $clients[$client->name] = $client;
            }
        }

        return array_values($clients);
    }

    /**
     * A config's credentials are matched against every user's Xray proxy settings (users(): the one that matches is read
     * on its own). A subscription link claims nothing here: its token names a user, but only the panel's own secret can
     * tell a token it signed from one written by hand, and Zagros has no route an admin can ask whose a token is —
     * nothing but the subscription itself, which counts the read as the customer's app and, on a user with a device
     * limit, enrols or refuses it. Nor does a config of another core: an admin reads those accounts' credentials user
     * by user alone.
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        if ($link->credentials === []) {
            return null;
        }

        foreach ($this->users() as $user) {
            if ($link->hasCredential(...self::credentialsOf($user))) {
                return $this->findClient(Raw::string($user, 'username'));
            }
        }

        return null;
    }

    /**
     * The user read, then Zagros's own reset: the usage to zero on every core, a user out of traffic back to active, one
     * switched off, ended or on hold left as it was (from ZagrosClient::FLOOR on). It drops the user's next plan, as the
     * panel means it to; an answer that is not the user is a failure after the write. A user it makes active again has
     * its accounts on the other cores switched on without their settings (resumed()): its grants are sent back right
     * after, which writes them whole. Nothing sends them later, the user being active from here on, so that write, the
     * same however often it is made, is tried twice; failed again it is logged, and is a failure after the write. Xray
     * needs no write without them here: the reset itself told it. So where a core of them is off or without inbounds
     * (grants()), its refusal is as good as an end — the accounts on the others are written by then —, and any other
     * failure of the second try is only logged: the reset is done, and those accounts are as it left them.
     */
    public function resetClientTraffic(string $name): void
    {
        $path = self::path($name);
        $before = ProviderException::readBefore(fn(): array => $this->user($name));
        [$grants, $missing] = Raw::string($before, 'status') === 'limited' ? $this->grants($before) : [[], null];
        self::written($this->client->post($path . '/reset'), $name);
        if ($grants === []) {
            return;
        }

        $failed = $this->refusedGrants($path, $grants);
        if ($failed !== null && !self::expected($failed, $missing)) {
            $failed = $this->refusedGrants($path, $grants);
        }
        if ($failed === null) {
            return;
        }

        $this->logger->warning('Zagros at {host} reset the traffic of user {name} but did not take all its grants on the other cores back: {reason}', ['host' => $this->host(), 'name' => $name, 'reason' => self::expected($failed, $missing) ? "core {$missing} is " . self::MISSING : $failed->getMessage()]);
        if ($missing === null) {
            throw $failed->afterWrite();
        }
    }

    /**
     * What a PUT of a user's `$grants` alone failed with; null when the panel took them.
     *
     * @param array{core_access?: array<string, list<string>>} $grants
     */
    private function refusedGrants(string $path, array $grants): ?ProviderException
    {
        try {
            $this->client->put($path, $grants);
        } catch (ProviderException $e) {
            return $e;
        }

        return null;
    }

    /** Whether `$failure` is the refusal to come from the core `$missing` in the catalog (grants()). */
    private static function expected(ProviderException $failure, ?string $missing): bool
    {
        return $missing !== null && self::stoppedAt($failure) === $missing;
    }

    /**
     * The user read: every answer about a user carries its `links`, one per Xray inbound and host it reaches, as its
     * subscription would serve them — never the subscription route itself, which keeps the last app that read it
     * (`sub_last_user_agent`), enrols a device on a user with a device limit, and so would show the shop as the
     * customer's app. They are the Xray configs alone: what the other cores give — a sing-box link, a WireGuard or
     * OpenVPN profile, an SSH login — comes from the subscription only, and a user on none of Xray's inbounds has no
     * config here. Zagros gives a switched-off or ended user its links all the same (the shop asks for running services
     * only). An answer without its `links` is a failure, never a user without configs.
     */
    public function configsOf(string $name): array
    {
        return ConfigLinks::clean(PanelHttp::strings($this->user($name), 'links'));
    }

    /** Whether the admin signed in with is a sudo admin (GET /api/admin), asked once for the client's life. */
    private function sudo(): bool
    {
        return $this->sudo ??= Raw::bool($this->client->get('/api/admin'), 'is_sudo');
    }

    /**
     * What the admin may do with users, by its permissions: `edit`, `view` or `hidden`. A sudo admin, one with no
     * permissions set, a section they do not name and a level the panel does not know are at `edit` — the panel's own
     * defaults.
     *
     * @param array<string, mixed> $admin
     */
    private static function usersLevel(array $admin): string
    {
        if (Raw::bool($admin, 'is_sudo')) {
            return 'edit';
        }
        $level = Raw::string(Raw::array(Raw::array($admin, 'permissions'), 'sections'), 'users', 'edit');

        return in_array($level, ['view', 'hidden'], true) ? $level : 'edit';
    }

    /**
     * The user's next plan as an update sends it back — Zagros drops a next plan an update does not name —; nothing when
     * it has none.
     *
     * @param array<string, mixed> $user
     * @return array{next_plan?: array<string, mixed>}
     */
    private static function nextPlan(array $user): array
    {
        $plan = Raw::nullableArray($user, 'next_plan');

        return $plan !== null ? ['next_plan' => array_intersect_key($plan, array_flip(self::NEXT_PLAN))] : [];
    }

    /**
     * The term a write sends: active or switched off, with its deadline — 0 for none (MarzbanFamily::term()) —, a term
     * from the first connection started now, that far away: Zagros gives a user on hold nothing to connect with.
     *
     * @return array{status: string, expire: int}
     */
    private static function term(Expiry $expiry, bool $enabled): array
    {
        $pending = $expiry->pendingSeconds();

        return [
            'status' => $enabled ? 'active' : 'disabled',
            'expire' => $pending !== null ? now()->getTimestamp() + $pending : ($expiry->deadline()?->getTimestamp() ?? 0),
        ];
    }

    /**
     * What overwrites the duration `$user` was waiting with, when it has one: no term the shop writes waits, and a
     * duration left on a user would put it back on hold at the panel's own "activate all".
     *
     * @param array<string, mixed> $user
     * @return array{on_hold_expire_duration?: int}
     */
    private static function noDuration(array $user): array
    {
        return Raw::int($user, 'on_hold_expire_duration') > 0 ? ['on_hold_expire_duration' => self::NO_DURATION] : [];
    }

    /**
     * What switches `$user` on (setClientEnabled()): active, and its own limit or deadline sent back only where it is
     * used up or gone by, for the panel to judge at once — plain "active" would leave it to the panel's next review to
     * find the user limited or expired, connected meanwhile. A term it was made on the panel to wait with is started
     * now, its duration overwritten.
     *
     * Any other is left out, which keeps it: Zagros holds an `expire` or a `data_limit` it is sent, an unchanged one too,
     * to the admin's own limits (crud.update_user) — a deadline is cut to the admin's end or refused past its longest
     * term, a quota refused by its traffic budget, an unlimited one always —, so a service switched off and on would come
     * back shorter, or not at all, for a limit set on the admin since.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function switchedOn(array $user): array
    {
        $now = now()->getTimestamp();
        $limit = Raw::int($user, 'data_limit');
        $pending = self::waitingTerm($user);
        $ends = $pending !== null ? $now + $pending : self::deadline($user)?->getTimestamp();

        return ['status' => 'active']
            + ($limit > 0 && Raw::int($user, 'used_traffic') >= $limit ? ['data_limit' => $limit] : [])
            + ($ends !== null && ($pending !== null || $ends <= $now) ? ['expire' => $ends] : [])
            + self::noDuration($user);
    }

    /**
     * The grants of `$user` a write that makes it active again sends back (resumed()), the cores the panel's catalog —
     * read before that write — lists first, and the first of the others, which is expected to refuse them; null for none.
     *
     * A core switched off keeps its accounts, so the panel still lists it among the user's grants — and refuses them back
     * ("core 'x' is not available") once the user's own row is written and before Xray is told: the service then shows
     * active and does not connect, until a write without the map (write()). Zagros takes the map's cores in the order
     * sent (its apply_grants()), and saves each account it wrote before it comes to the next core: with the core that is
     * off last, the accounts on the others are written whole and enabled, and the write without the map, which switches
     * on only the accounts not enabled yet (sync_grants_enabled()), leaves them so. Only the account on the core that is
     * off is switched on without its settings, as resumed() says. That core is never taken out of the map: the user's
     * account there would be deleted.
     *
     * The catalog leaves out a core that is off, and one without inbounds, which refuses nothing: the panel leaves its
     * accounts as they are. For an admin limited to some inbounds (its `restricted`) it also leaves out a core with none
     * of those: missing there says nothing, so nothing is expected of it, and the grants go in the order they were read.
     *
     * @param array<string, mixed> $user
     * @return array{array{core_access?: array<string, list<string>>}, string|null}
     * @throws ProviderException
     */
    private function grants(array $user): array
    {
        $grants = self::resumed($user)['core_access'] ?? [];
        if ($grants === []) {
            return [[], null];
        }

        $answer = ProviderException::readBefore(fn(): array => $this->client->get(self::CATALOG));
        $catalog = ProviderException::readBefore(static fn(): array => self::cataloged($answer));
        if (Raw::bool($answer, 'restricted')) {
            return [['core_access' => $grants], null];
        }
        $listed = array_filter($grants, static fn(string|int $core): bool => $catalog[$core]['enabled'] ?? false, ARRAY_FILTER_USE_KEY);
        $others = array_diff_key($grants, $listed);
        $missing = array_key_first($others);

        return [['core_access' => $listed + $others], $missing !== null ? (string) $missing : null];
    }

    /**
     * One PUT of the user `$name`: `$fields`, with its `$grants` on the other cores when it is made active again —
     * `$missing` the core of them the catalog does not list (grants()). Zagros writes the user's row first, then its
     * accounts on the other cores, and tells Xray last; so a PUT that stopped between is sent once more without the
     * grants, which tells Xray. The fields are the same absolute values, so another time changes nothing more. By what
     * the first one came to:
     *
     * - It is taken: done, a core without inbounds among them too.
     * - A core refuses the grants, or the panel fails at the accounts or its speed limiter (ZagrosApiException::
     *   failedCore()): sent again without them. The accounts written before that point stay written.
     * - A core is missing, so a refusal was to come, and the answer is lost — none came (a timeout, a connection cut), or
     *   it is unreadable, or another 5xx, a proxy's page say: the same PUT is sent again, the grants too, since the
     *   first may never have arrived, and without them the accounts on the cores that are on would be switched on
     *   without their settings (resumed()). The refusal that comes now, or anything else but the change taken, is
     *   followed by the PUT without the grants: three at most.
     * - The panel refuses it (a 4xx), or no connection was made: nothing is written, and it fails as it is.
     * - Any other failure, no core missing: as any write's, for the caller to ask the panel.
     *
     * A second answer lost goes on to the PUT without the grants rather than fail there: had either arrived, it stopped
     * at the missing core, the user active and Xray not told, and the shop would read that back as done. At worst neither
     * arrived, and this one does alone — what a PUT without the grants after the first would have done.
     *
     * The one without them failing is a failure after the write. The shop then reads the user back as asked and takes the
     * change for done, while Xray may not have been told: that is logged, with what to do.
     *
     * @param array<string, mixed> $fields
     * @param array{core_access?: array<string, list<string>>} $grants
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function write(string $name, array $fields, array $grants, ?string $missing): array
    {
        $path = self::path($name);
        try {
            return $this->client->put($path, $fields + $grants);
        } catch (ProviderException $e) {
            if (self::stoppedAt($e) === null) {
                $lost = $e->mayHaveBeenDone() || ($e instanceof UnexpectedResponseException && $e->httpStatus < 300);
                if ($missing === null || !$lost) {
                    throw $e;
                }
                $this->logger->info('Zagros at {host} gave no clear answer to the change of user {name}; it is sent again ({reason})', ['host' => $this->host(), 'name' => $name, 'reason' => $e->getMessage()]);
                try {
                    return $this->client->put($path, $fields + $grants);
                } catch (ProviderException $e) {
                    // Whatever it is, the change goes on without the grants.
                }
            }
        }

        $core = self::stoppedAt($e);
        $this->logger->warning('Zagros at {host} did not finish the change of user {name}, at core {core} ({why}); it is sent once more without its grants on the other cores', [
            'host' => $this->host(),
            'name' => $name,
            'core' => $core ?? $missing,
            'why' => $core !== null && $core === $missing ? self::MISSING : $e->getMessage(),
        ]);
        try {
            return $this->client->put($path, $fields);
        } catch (ProviderException $e) {
            $this->logger->warning('Zagros at {host} may show user {name} as changed without having told Xray: switch the service off and on once the panel answers ({reason})', ['host' => $this->host(), 'name' => $name, 'reason' => $e->getMessage()]);

            throw $e->afterWrite();
        }
    }

    /** The core a change of a user stopped at (ZagrosApiException::failedCore()), when `$failure` says so. */
    private static function stoppedAt(ProviderException $failure): ?string
    {
        return $failure instanceof ZagrosApiException ? $failure->failedCore() : null;
    }

    /** The panel's host, for the log. */
    private function host(): string
    {
        return (string) parse_url($this->connection->baseUrl, PHP_URL_HOST);
    }

    /**
     * The grants of `$user` on the other cores as a write that makes it active again sends them back, under
     * `core_access`; nothing for a user with none, or whose grants the panel could not read (`core_access_error`).
     *
     * Left out, Zagros switches each such account back on by itself, handing its core the account without its settings:
     * sing-box keeps it, and fails to render its users for want of its password — at every later change of any user,
     * until the account is written whole or the core starts anew —, and WireGuard mints the peer new keys its
     * customer's profile does not have. Sent, it writes each account with the settings it keeps, and switches none on
     * blind. The map is the whole of what the user reaches there (a core left out of it loses its accounts), so every
     * core of it is sent, its tags as they were read — what the panel's own dashboard sends as a user is saved —, and
     * only then.
     *
     * @param array<string, mixed> $user
     * @return array{core_access?: array<string, list<string>>}
     */
    private static function resumed(array $user): array
    {
        if (Raw::bool($user, 'core_access_error')) {
            return [];
        }
        $grants = [];
        foreach (Raw::array($user, 'core_access') as $core => $tags) {
            $tags = Raw::stringsOf($tags);
            if ($tags !== []) {
                $grants[(string) $core] = $tags;
            }
        }

        return $grants !== [] ? ['core_access' => $grants] : [];
    }

    /**
     * Whether the panel kept the end a write sent (`$term`): Zagros stores it as it comes — but cuts it to its admin's
     * own, silently, for an admin set so. (Nothing else of a user is its to change: a limit is refused, never cut.)
     *
     * @param array<string, mixed> $user
     * @param array{status: string, expire: int} $term
     */
    private static function keeps(array $user, array $term): bool
    {
        return Raw::int($user, 'expire') === $term['expire'];
    }

    /**
     * The refusal of a user just made with another end than was sent, once it is deleted again: nothing of it is left
     * (ProviderException::beforeWrite()). One the panel will not delete is there still, a failure after the write.
     */
    private function cutShort(string $path): ZagrosApiException
    {
        try {
            $this->client->delete($path);
        } catch (ProviderException) {
            return ZagrosApiException::notKept('POST', '/api/user')->afterWrite();
        }

        return ZagrosApiException::notKept('POST', '/api/user', deleted: true)->beforeWrite();
    }

    /**
     * The inbounds this admin may give a user, by core then by tag, in the panel's order: each core's name, and each
     * inbound's protocol and security (null where the panel says none). An answer without its `groups` is not Zagros's.
     *
     * @return array<array{name: string, enabled: bool, inbounds: array<array{protocol: string, security: string|null}>}>
     * @throws ProviderException
     */
    private function catalog(): array
    {
        return self::cataloged($this->client->get(self::CATALOG));
    }

    /**
     * The catalog in the panel's answer `$answer` (catalog()).
     *
     * @param array<string, mixed> $answer
     * @return array<array{name: string, enabled: bool, inbounds: array<array{protocol: string, security: string|null}>}>
     * @throws ProviderException
     */
    private static function cataloged(array $answer): array
    {
        $catalog = [];
        foreach (PanelHttp::rows($answer, 'groups') as $group) {
            $core = Raw::string($group, 'core_id');
            if ($core === '') {
                continue;
            }
            $catalog[$core] ??= ['name' => Raw::string($group, 'name', $core), 'enabled' => Raw::bool($group, 'enabled', true), 'inbounds' => []];
            foreach (Raw::objectsOf($group['inbounds'] ?? null) as $inbound) {
                $tag = Raw::string($inbound, 'tag');
                if ($tag !== '') {
                    $security = Raw::string($inbound, 'security_class');
                    $catalog[$core]['inbounds'][$tag] = ['protocol' => Raw::string($inbound, 'protocol'), 'security' => $security !== '' ? $security : null];
                }
            }
        }

        return $catalog;
    }

    /**
     * The inbounds of the panel's running Xray config by tag, each with the protocol it is listed under and its row —
     * GET /api/inbounds groups them by protocol; an answer whose values are no lists is not Zagros's.
     *
     * @return array<array{string, array<string, mixed>}>
     * @throws ProviderException
     */
    private function xray(): array
    {
        $inbounds = [];
        foreach ($this->client->get('/api/inbounds') as $protocol => $list) {
            foreach (is_array($list) ? Raw::objectsOf($list) : throw new UnexpectedResponseException(200, 'an answer without the inbounds', hint: ZagrosClient::HINT_NOT_API) as $inbound) {
                $tag = Raw::string($inbound, 'tag');
                if ($tag !== '') {
                    $inbounds[$tag] = [Raw::string($inbound, 'protocol', (string) $protocol), $inbound];
                }
            }
        }

        return $inbounds;
    }

    /**
     * What a new user reaches: on Xray, a proxy of each protocol its inbounds speak — empty settings, the panel mints the
     * id or password — and the inbounds' tags by protocol; on the other cores, their tags by core. Each map goes as an
     * object, empty too: `core_access` left out would give the user the panel's own default grants. An inbound the
     * catalog no longer has, or one of Xray's that no user speaks, is refused before anything is sent — the panel itself
     * would make the user without a tag it no longer has and say nothing —; createClient() marks a failure of reading
     * them as one before the write.
     *
     * @param list<string> $keys
     * @return array{proxies: array<string, object>|object, inbounds: array<string, list<string>>|object, core_access: array<string, list<string>>|object}
     * @throws ProviderException
     */
    private function access(array $keys): array
    {
        $catalog = $this->catalog();
        $inbounds = $grants = [];
        foreach (array_values(array_unique($keys)) as $key) {
            [$core, $tag] = array_pad(explode(':', $key, 2), 2, '');
            $xray = $core === self::XRAY;
            $protocol = $catalog[$core]['inbounds'][$tag]['protocol'] ?? throw ZagrosApiException::missingInbound($tag !== '' ? $tag : $key, $xray || $tag === '' ? null : $core);
            if (!$xray) {
                $grants[$core][] = $tag;
            } elseif (in_array($protocol, self::XRAY_PROTOCOLS, true)) {
                $inbounds[$protocol][] = $tag;
            } else {
                throw ZagrosApiException::missingInbound($tag);
            }
        }

        return [
            'proxies' => $inbounds === [] ? new \stdClass() : array_map(static fn(): object => new \stdClass(), $inbounds),
            'inbounds' => $inbounds === [] ? new \stdClass() : $inbounds,
            'core_access' => $grants === [] ? new \stdClass() : $grants,
        ];
    }

    /**
     * Every user, page by page (UserPages), ordered by the unique username so a page boundary never shifts on a stable
     * panel.
     *
     * @return \Generator<int, array<string, mixed>>
     * @throws UnsupportedOperationException past MAX_PAGES
     */
    private function users(): \Generator
    {
        return UserPages::each('Zagros', self::PAGE_SIZE, self::MAX_PAGES, fn(int $offset, int $size): array => $this->client->get('/api/users', ['offset' => $offset, 'limit' => $size, 'sort' => 'username']));
    }

    /**
     * The user's Xray proxy credentials: each protocol's id or password.
     *
     * @param array<string, mixed> $user
     * @return list<string>
     */
    private static function credentialsOf(array $user): array
    {
        return MarzbanFamily::credentials(Raw::nullableArray($user, 'proxies'), self::CREDENTIALS);
    }

    /**
     * The user `$name`, read by its username.
     *
     * @return array<string, mixed>
     * @throws NotFoundException when the panel has none
     * @throws ProviderException
     */
    private function user(string $name): array
    {
        return MarzbanFamily::held($this->client->get(self::path($name)), $name, ZagrosClient::HINT_NOT_API);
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
        return MarzbanFamily::written($answer, $name, ZagrosClient::HINT_NOT_API);
    }

    /**
     * A user as the contract's client, its devices as the server's chosen limit keeps them (DeviceLimit::of()).
     *
     * @param array<string, mixed> $user
     */
    private function clientOf(array $user, ?bool $online): ClientInfo
    {
        return MarzbanFamily::client($this->connection, $user, self::deadline($user), $online, $this->limit->of($user));
    }

    /**
     * The term still waiting for the user's first connection, in seconds; null for none.
     *
     * @param array<string, mixed> $user
     */
    private static function waitingTerm(array $user): ?int
    {
        return MarzbanFamily::waitingTerm($user, self::deadline($user));
    }

    /**
     * The user's deadline: unix seconds as Zagros keeps it; 0, null or nothing is none.
     *
     * @param array<string, mixed> $user
     */
    private static function deadline(array $user): ?\DateTimeImmutable
    {
        return Raw::seconds(Raw::int($user, 'expire'));
    }

    /** The shop's key of an inbound: its core, then its tag — a core's id has no colon, a tag may. */
    private static function key(string $core, string $tag): string
    {
        return "{$core}:{$tag}";
    }

    private static function path(string $name): string
    {
        return self::USER . rawurlencode($name);
    }
}
