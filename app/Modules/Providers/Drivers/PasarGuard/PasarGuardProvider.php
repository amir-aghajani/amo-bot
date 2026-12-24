<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\PasarGuard;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\AuthenticationFailure;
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
use App\Modules\Providers\Support\SubscriptionPath;
use App\Modules\Providers\Support\UserPages;

/**
 * ProviderInterface for PasarGuard panels (3.1 and later), on PasarGuardClient — the client of one server's panel,
 * built by PasarGuardDriver::connect().
 *
 * A client is a PasarGuard user, addressed by username (the contract's `name`) through /api/user/by-username (5.6
 * marks every route by username for removal in 6.0; /api/user/by-id is the one that stays). The shop's "inbounds" are
 * PasarGuard's groups: a user reaches inbounds only through its groups (`group_ids`), so a group's id is the inbound key
 * and a plan entry sells groups. A term from the first connection is PasarGuard's "on hold" (`on_hold_expire_duration`);
 * a deadline is its `expire`. PasarGuard has no per-client IP limit (its HWID device limit counts only the devices that
 * fetch the subscription link with a device id), so ClientSpec::$ipLimit is not sent. A username is 3 to 128 letters,
 * digits and `_ - . @`, never two of those side by side (PasarGuardDriver::capabilities()).
 *
 * An admin may see only the users it made: before 5.0 a non-sudo admin, refused the rest (HTTP 403, with what to do:
 * PasarGuardApiException::refused()); from 5.0 an admin whose role reads only its own users ("own" scope, the built-in
 * operator), told "User not found" for the rest — the panel hides them, so such a user reads as gone.
 *
 * The subscription link is the user's `subscription_url`, made absolute against the panel's address when it is a path.
 * PasarGuard signs a fresh token into every answer, each valid until the link is revoked, so the link a sync brings is
 * a new one that works alongside the old. Its configs are the user's subscription as lines, from the admin API
 * (configsOf()).
 */
final class PasarGuardProvider implements ProviderInterface
{
    /** How recently PasarGuard must have seen a user's traffic to count it online — its dashboard's window. */
    private const ONLINE_WINDOW_SECONDS = 120;

    /** Users read per request when the whole panel is listed. */
    private const PAGE_SIZE = 500;

    /** The most pages one listing reads (50,000 users), so a misbehaving panel cannot keep a sync paging forever. */
    private const MAX_PAGES = 100;

    private const USERS = '/api/user/by-username/';

    /** The shortest subscription token PasarGuard signs. */
    private const TOKEN_MIN = 16;

    /** The proxy settings that are credentials: a protocol's id or password. */
    private const CREDENTIALS = ['id', 'password', 'auth'];

    /** The statuses a user's configs are given for (configsOf()). */
    private const SERVED = ['active', 'on_hold'];

    /**
     * A user's auto-delete days that keep the panel from ever deleting it: its clean-up of ended users (the panel's
     * cleanup setting, USERS_AUTODELETE_DAYS before 5.6) skips a user whose own days are negative.
     */
    private const NEVER_AUTODELETE = -1;

    public function __construct(
        private readonly PasarGuardClient $client,
        private readonly PanelConnection $connection,
    ) {}

    /** One user read: proves the credentials and the users permission every sale needs. An answer without the list is no PasarGuard's. */
    public function testConnection(): void
    {
        PanelHttp::rows($this->client->get('/api/users', ['limit' => 1]), 'users');
    }

    /**
     * The panel host's vitals. The proxy cores run on PasarGuard's nodes, which are not read (their rows carry each
     * node's own key), so the core's state is unknown.
     */
    public function status(): PanelStatus
    {
        $system = $this->client->get('/api/system');

        return new PanelStatus(
            cpuPercent: Raw::float($system, 'cpu_usage'),
            memoryUsedBytes: Raw::int($system, 'mem_used'),
            memoryTotalBytes: Raw::int($system, 'mem_total'),
            diskUsedBytes: Raw::int($system, 'disk_used'),
            diskTotalBytes: Raw::int($system, 'disk_total'),
            coreState: CoreState::Unknown,
            uptimeSeconds: Raw::int($system, 'uptime_seconds'),
        );
    }

    /**
     * Every group the admin may use, as an inbound: its name as the title, its inbound tags as the tag; no protocol or
     * port. An admin whose role may see only the groups' simple list — the built-in operator role (5.0 and later) has
     * "View simple list" of groups, not "View" — gets that list: each group's id and name, nothing about its inbounds,
     * users or switch, so each reads as on.
     */
    public function listInbounds(): array
    {
        try {
            $groups = PanelHttp::rows($this->client->get('/api/groups'), 'groups');
        } catch (PasarGuardApiException|AuthenticationException $e) {
            // An admin's refusal, or its key's.
            $denied = $e instanceof AuthenticationException ? $e->failure === AuthenticationFailure::Scope : $e->lacksPermission();
            if (!$denied) {
                throw $e;
            }

            return array_map(static fn(array $group): InboundInfo => new InboundInfo(
                key: (string) Raw::int($group, 'id'),
                tag: '',
                remark: Raw::string($group, 'name'),
                enabled: true,
            ), PanelHttp::rows($this->client->get('/api/groups/simple'), 'groups'));
        }

        return array_map(static fn(array $group): InboundInfo => new InboundInfo(
            key: (string) Raw::int($group, 'id'),
            tag: implode(', ', Raw::stringsOf($group['inbound_tags'] ?? null)),
            remark: Raw::string($group, 'name'),
            enabled: !Raw::bool($group, 'is_disabled'),
            clientCount: Raw::int($group, 'total_users'),
        ), $groups);
    }

    /** PasarGuard has no switch for its subscription server: every user it answers about carries a link. */
    public function servesSubscriptions(): bool
    {
        return true;
    }

    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        if ($inboundKeys === []) {
            throw new \InvalidArgumentException('A PasarGuard user reaches inbounds through groups: pass at least one group key.');
        }

        $user = $this->client->post('/api/user', [
            'username' => $spec->name,
            'group_ids' => array_values(array_unique(array_map(intval(...), $inboundKeys))),
            'data_limit' => $spec->totalBytes,
            'data_limit_reset_strategy' => 'no_reset',
            // Never removed by the panel's own clean-up of ended users: the shop removes an ended service itself, after
            // its renewal window — a user's days are set only as it is made (an update does not touch them).
            'auto_delete_in_days' => self::NEVER_AUTODELETE,
        ] + MarzbanFamily::term($spec->expiry) + MarzbanFamily::note($spec));
        if (!$spec->enabled) {
            // Its term is kept as it was made: a duration still waiting stays on it, for setClientEnabled().
            $path = self::USERS . rawurlencode($spec->name);
            $user = MarzbanFamily::switchedOff(fn(): array => $this->client->put($path, ['status' => 'disabled']), fn() => $this->client->delete($path));
        }

        return $this->written($user, $spec->name);
    }

    /**
     * One PUT: the panel keeps the user's groups, credentials and link. The traffic is the term's alone — no reset on a
     * schedule the panel kept (an adopted user's): the quota is once a term (`no_reset` is allowed even to a role that
     * may not pick a reset strategy). A term not waiting for the first connection that the panel put on hold all the same
     * is put active (activated()).
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $path = self::USERS . rawurlencode($spec->name);
        $user = $this->client->put($path, [
            'data_limit' => $spec->totalBytes,
            'data_limit_reset_strategy' => 'no_reset',
        ] + MarzbanFamily::term($spec->expiry, $spec->enabled) + MarzbanFamily::note($spec));
        if ($spec->enabled && $spec->expiry->pendingSeconds() === null) {
            $user = $this->activated($path, $user);
        }

        return $this->written($user, $spec->name);
    }

    /**
     * The user a PUT of `active` answered, active. PasarGuard (5.1 and later) reads a switched-off user switched back on
     * as on hold whenever it keeps a duration — and its API cannot clear one (its validator reads 0 as "no change" and
     * refuses a negative one), so a duration stays on a user whose waiting term was replaced by a deadline or by none. Put
     * on hold so, the user would start that old term at its next connection, over its deadline or its unlimited time: one
     * the shop knows is not waiting is put active from there, which the panel takes as asked. That PUT follows one the
     * panel took: its failure is one after the write (ProviderException::afterWrite()).
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function activated(string $path, array $user): array
    {
        if (Raw::string($user, 'status') !== 'on_hold') {
            return $user;
        }

        try {
            return $this->client->put($path, ['status' => 'active']);
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /** revoke_sub: fresh proxy credentials and a new link; every link signed before stops working. */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        return $this->written($this->client->post(self::USERS . rawurlencode($name) . '/revoke_sub'), $name);
    }

    /**
     * Switching off is one PUT. Switching on reads the user first: one whose term never started goes back on hold with
     * it, sent explicitly — a panel before 5.1 would otherwise make it active with no end at all —; any other goes back
     * active, even beside a leftover duration (activated()). From 5.1 the panel itself finds one switched back on
     * expired or limited when it is; before, its next review of users does (every 30 seconds by default).
     */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $path = self::USERS . rawurlencode($name);
        if (!$enabled) {
            $this->client->put($path, ['status' => 'disabled']);

            return;
        }

        $user = ProviderException::readBefore(fn(): array => $this->user($name));
        if (Raw::string($user, 'status') !== 'disabled') {
            return;
        }

        $pending = MarzbanFamily::waitingTerm($user, self::deadline($user));
        if ($pending !== null) {
            $this->client->put($path, ['status' => 'on_hold', 'on_hold_expire_duration' => $pending]);

            return;
        }

        $this->activated($path, $this->client->put($path, ['status' => 'active']));
    }

    /**
     * One DELETE. PasarGuard reads the user before it deletes it, and takes it off its nodes after, in the background: a
     * user no admin owns is deleted like any other, with no failure after the delete is done (Marzban 0.8.2–0.8.4's 500).
     */
    public function deleteClient(string $name): void
    {
        $this->client->delete(self::USERS . rawurlencode($name));
    }

    /** Presence comes with the user: seen within PasarGuard's own window. */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        try {
            $user = $this->user($name);
        } catch (NotFoundException) {
            return null;
        }

        $seen = Raw::moment($user['online_at'] ?? null)?->getTimestamp() ?? 0;

        return $this->clientOf($user, online: $presence ? $seen >= now()->getTimestamp() - self::ONLINE_WINDOW_SECONDS : null);
    }

    /**
     * Every user (users()), a client each — every user the admin may see: one that sees only its own lists those, and the
     * sync asks for each service the list leaves out (another admin's then refused before 5.0, "not found" from 5.0).
     */
    public function listClients(): array
    {
        $clients = [];
        foreach ($this->users() as $user) {
            $client = $this->clientOf($user, online: null);
            $clients[$client->name] = $client;
        }

        return array_values($clients);
    }

    /**
     * A subscription link's token is shown to the panel's own subscription route — `…/{token}/info`, under the path its
     * links use — which answers the user it was signed for: the shop cannot check PasarGuard's signature itself, and a
     * token's payload is no proof. The few parts that can be a token (MarzbanFamily::tokens()) are asked about first: they
     * are cheap. A config's credentials are then matched against every user's proxy settings (users(), without their
     * links: the one that matches is read on its own).
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        $name = SubscriptionPath::ownerOf(MarzbanFamily::tokens($link, self::TOKEN_MIN), $this->subscriptionPath(...), $this->owner(...));
        if ($name !== '') {
            return $this->findClient($name);
        }

        if ($link->credentials !== []) {
            foreach ($this->users(links: false) as $user) {
                if ($link->hasCredential(...self::credentialsOf($user))) {
                    return $this->findClient(Raw::string($user, 'username'));
                }
            }
        }

        return null;
    }

    /**
     * One POST. Before 5.1 PasarGuard's reset makes every user but an expired or switched-off one active
     * (crud.reset_user_data_usage) — an on-hold one too, with no end —; the shop resets only to send the term right after
     * (ProvisioningService::applyTerms()), whose updateClient() puts a waiting term back on hold. It drops the user's
     * next plan, as PasarGuard means it to.
     */
    public function resetClientTraffic(string $name): void
    {
        $this->client->post(self::USERS . rawurlencode($name) . '/reset');
    }

    /**
     * The user read by username — its numeric id, its status and its credentials —, then its subscription as lines from
     * the admin API (GET /api/user/{id}/subscription/links): PasarGuard puts no links on a user, and its public route
     * would count a device and record the read. A panel of 5.5 or later may put its subscription headers in the body as
     * `#name: value` lines, which ConfigLinks::clean() drops.
     *
     * Only an active or on-hold user's are given (SERVED): an admin can show a host to users of some statuses only — a
     * "service ended" notice config for the expired or limited —, so another status's answer is no service; it gives
     * none, without asking.
     *
     * From 5.4 the panel keeps a rendered subscription 15 seconds under a key without the credentials, so right after a
     * new link (revoke_sub) it may answer the old credentials' configs: only those that carry the user's credentials as
     * it has them now are kept (carrying()). That leaves out the panel's EXTERNAL_CONFIG too — appended to every user's,
     * it carries none of theirs —, and leaves the user none for those seconds.
     */
    public function configsOf(string $name): array
    {
        $user = $this->user($name);
        if (!in_array(Raw::string($user, 'status'), self::SERVED, true)) {
            return [];
        }
        $id = Raw::int($user, 'id');
        if ($id <= 0) {
            throw new UnexpectedResponseException(200, 'The user PasarGuard answered carries no id.');
        }

        $lines = preg_split('/\r\n|\r|\n/', $this->client->text('/api/user/' . $id . '/subscription/links')) ?: [];

        return self::carrying(ConfigLinks::clean($lines), $user);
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
        return MarzbanFamily::held($this->client->get(self::USERS . rawurlencode($name)), $name);
    }

    /**
     * The client a write answered with; an answer without it is a failure after the write (ProviderException::afterWrite()).
     *
     * @param array<string, mixed> $answer
     * @throws ProviderException
     */
    private function written(array $answer, string $name): ClientInfo
    {
        return $this->clientOf(MarzbanFamily::written($answer, $name), online: null);
    }

    /**
     * Every user, page by page (UserPages), ordered by the unique username so a page boundary never shifts on a stable
     * panel. `$links`: with each user's subscription link (which PasarGuard signs for each answer), or without.
     *
     * @return \Generator<int, array<string, mixed>>
     * @throws UnsupportedOperationException past MAX_PAGES
     */
    private function users(bool $links = true): \Generator
    {
        return UserPages::each('PasarGuard', self::PAGE_SIZE, self::MAX_PAGES, fn(int $offset, int $size): array => $this->client->get('/api/users', [
            'offset' => $offset,
            'limit' => $size,
            'sort' => 'username',
            'load_sub' => $links ? 'true' : 'false',
        ]));
    }

    /**
     * The path the panel serves subscription links under (its XRAY_SUBSCRIPTION_PATH or SUBSCRIPTION_PATH, "/sub" by
     * default; the panel's subscription URL prefix, an admin's subdomain or a proxy's path in front of the links is not),
     * read off one user's link (SubscriptionPath::find()). Null with no user to read, or none answering.
     */
    private function subscriptionPath(): ?string
    {
        $user = PanelHttp::rows($this->client->get('/api/users', ['offset' => 0, 'limit' => 1, 'load_sub' => 'true']), 'users')[0] ?? [];
        $name = Raw::string($user, 'username');

        return SubscriptionPath::find(Raw::string($user, 'subscription_url'), fn(string $path, string $token): bool => $this->owner($path, $token) === $name);
    }

    /** The username the panel's subscription route under `$path` answers `$token` with; empty for none. */
    private function owner(string $path, string $token): string
    {
        return Raw::string($this->client->anonymous($path . '/' . $token . '/info') ?? [], 'username');
    }

    /**
     * The user's proxy credentials: each protocol's id or password.
     *
     * @param array<string, mixed> $user
     * @return list<string>
     */
    private static function credentialsOf(array $user): array
    {
        return MarzbanFamily::credentials(Raw::nullableArray($user, 'proxy_settings'), self::CREDENTIALS);
    }

    /**
     * The configs among `$links` that carry the user's credentials as it has them now (ConfigLinks::carrying()): its ids
     * and passwords (credentialsOf()); a Shadowsocks 2022 user key, which the panel makes of the password (a SHA-256 of
     * it, in base64, 16 or 32 bytes by the method) unless that is one already; a VLESS id whose third group a host's route
     * replaced (PasarGuard's vless_route); a WireGuard private key, before the host. A secret shorter than ClientLink
     * reads (a Trojan or Hysteria password an admin set by hand to a few characters) carries nothing: its config is left
     * out.
     *
     * @param list<string> $links
     * @param array<string, mixed> $user
     * @return list<string>
     */
    private static function carrying(array $links, array $user): array
    {
        $settings = Raw::nullableArray($user, 'proxy_settings') ?? [];
        $credentials = self::credentialsOf($user);
        $password = Raw::string(Raw::array($settings, 'shadowsocks'), 'password');
        if ($password !== '') {
            $hash = hash('sha256', $password, true);
            array_push($credentials, base64_encode(substr($hash, 0, 16)), base64_encode($hash));
        }
        $vless = ClientLink::routeless(Raw::string(Raw::array($settings, 'vless'), 'id'));
        $wireguard = Raw::string(Raw::array($settings, 'wireguard'), 'private_key');

        return array_values(array_filter($links, static fn(string $link): bool => ConfigLinks::carrying([$link], $credentials) !== []
            || ($vless !== '' && stripos($link, 'vless://') === 0 && in_array($vless, array_map(ClientLink::routeless(...), ClientLink::find($link)->credentials ?? []), true))
            || ($wireguard !== '' && stripos($link, 'wireguard://') === 0 && self::wireguardKey($link) === $wireguard)));
    }

    /** A WireGuard config's private key: what stands before its host, URL-encoded. */
    private static function wireguardKey(string $link): string
    {
        $rest = substr($link, strlen('wireguard://'));
        $at = strpos($rest, '@');

        return $at === false ? '' : rawurldecode(substr($rest, 0, $at));
    }

    /**
     * A user as the contract's client.
     *
     * @param array<string, mixed> $user
     */
    private function clientOf(array $user, ?bool $online): ClientInfo
    {
        return MarzbanFamily::client($this->connection, $user, self::deadline($user), $online);
    }

    /**
     * The user's deadline: a moment as PasarGuard writes it (ISO 8601), or unix seconds as the panel takes it; 0, null or
     * nothing is none — `expire: 0`, what the shop sends for "none", reads back as none too.
     *
     * @param array<string, mixed> $user
     */
    private static function deadline(array $user): ?\DateTimeImmutable
    {
        $expire = $user['expire'] ?? null;

        return is_numeric($expire) ? Raw::seconds((int) $expire) : Raw::moment($expire);
    }
}
