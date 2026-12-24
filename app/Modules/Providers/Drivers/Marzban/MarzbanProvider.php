<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Marzban;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\CoreState;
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
 * ProviderInterface for Marzban panels (0.8 and later), on MarzbanClient — the client of one server's panel, built by
 * MarzbanDriver::connect().
 *
 * A client is a Marzban user, addressed by username (the contract's `name`) through /api/user/{username}. The shop's
 * inbounds are the inbounds of the panel's Xray config, keyed by their tag (unique across it): a user is made with a
 * proxy of each protocol its inbounds speak (`proxies`, settings left for the panel to mint) and those inbounds' tags by
 * protocol (`inbounds`) — which Marzban keeps as the inbounds of those protocols the user is left out of, so an inbound
 * added to the panel later, of a protocol the user has, reaches it too. A term from the first connection is Marzban's
 * "on hold" (`on_hold_expire_duration`); a deadline is its `expire` in unix seconds, 0 for none. Marzban has no
 * per-client IP limit, so ClientSpec::$ipLimit is not sent. A username is 3 to 32 letters, digits and `_`
 * (MarzbanDriver::capabilities()). An update that names no next plan drops the one a user had (Marzban's update_user),
 * so every update is sent the one the user has (nextPlan()).
 *
 * A non-sudo admin sees only the users it made: its panel is not listed at once (listClients()), and another admin's
 * user is refused with what to do about it (MarzbanApiException::refused()).
 *
 * The subscription link is the user's `subscription_url`, made absolute against the panel's address when it is a path
 * (the panel's XRAY_SUBSCRIPTION_URL_PREFIX unset). Marzban signs a fresh token into every answer, each valid until
 * the link is revoked, so the link a sync brings is a new one that works alongside the old. Its configs are the user's
 * `links` (configsOf()).
 */
final class MarzbanProvider implements ProviderInterface
{
    /** How recently Marzban must have seen a user's traffic to count it online — its dashboard's window. */
    private const ONLINE_WINDOW_SECONDS = 60;

    /** Users read per request when the whole panel is listed. */
    private const PAGE_SIZE = 500;

    /** The most pages one listing reads (50,000 users), so a misbehaving panel cannot keep a sync paging forever. */
    private const MAX_PAGES = 100;

    private const USER = '/api/user/';

    /** The shortest subscription token Marzban reads. */
    private const TOKEN_MIN = 15;

    /** What a next plan is, as Marzban takes it back (NextPlanModel). */
    private const NEXT_PLAN = ['data_limit', 'expire', 'add_remaining_traffic', 'fire_on_either'];

    /** The proxy settings that are credentials: a protocol's id or password. */
    private const CREDENTIALS = ['id', 'password'];

    /** A user's auto-delete days that keep the panel from ever deleting it (crud.autodelete_expired_users skips negatives). */
    private const NEVER_AUTODELETE = -1;

    /**
     * An on-hold duration Marzban reads as none: its API cannot clear one (0 means "no change"), and its share and review
     * code skip a negative duration — so a duration a replaced term left is overwritten with it.
     */
    private const NO_DURATION = -1;

    /** Whether the admin signed in with is a sudo admin, once asked (sudo()). */
    private ?bool $sudo = null;

    public function __construct(
        private readonly MarzbanClient $client,
        private readonly PanelConnection $connection,
    ) {}

    /** One user read: proves the credentials (any admin of the panel may manage users of its own). */
    public function testConnection(): void
    {
        PanelHttp::rows($this->client->get('/api/users', ['limit' => 1]), 'users');
    }

    /**
     * The panel host's vitals and its Xray core — run by the panel itself. Marzban reports no disk or uptime.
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
     * Every inbound of the panel's Xray config, keyed and titled by its tag, with its protocol, port, transport and
     * security. Marzban counts no users per inbound, and lists only the inbounds it serves (none is switched off).
     */
    public function listInbounds(): array
    {
        $inbounds = [];
        foreach ($this->protocols() as $tag => [$protocol, $inbound]) {
            // A tag written in digits alone is a number as an array's key.
            $tag = (string) $tag;
            $port = $inbound['port'] ?? null;
            $inbounds[] = new InboundInfo(
                key: $tag,
                tag: $tag,
                remark: $tag,
                enabled: true,
                protocol: $protocol,
                port: is_int($port) || (is_string($port) && ctype_digit($port)) ? (int) $port : null,
                network: Raw::string($inbound, 'network') !== '' ? Raw::string($inbound, 'network') : null,
                security: Raw::string($inbound, 'tls') !== '' ? Raw::string($inbound, 'tls') : null,
            );
        }

        return $inbounds;
    }

    /** Marzban has no switch for its subscription route: every user it answers about carries a link. */
    public function servesSubscriptions(): bool
    {
        return true;
    }

    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        if ($inboundKeys === []) {
            throw new \InvalidArgumentException('A Marzban user is made on inbounds: pass at least one inbound tag.');
        }

        $user = $this->client->post('/api/user', [
            'username' => $spec->name,
            ...ProviderException::readBefore(fn(): array => $this->access($inboundKeys)),
            'data_limit' => $spec->totalBytes,
            'data_limit_reset_strategy' => 'no_reset',
            // Never removed by the panel's own clean-up of ended users (USERS_AUTODELETE_DAYS): the shop removes an ended
            // service itself, after its renewal window — a user's days are set only as it is made.
            'auto_delete_in_days' => self::NEVER_AUTODELETE,
        ] + MarzbanFamily::term($spec->expiry) + MarzbanFamily::note($spec));
        if (!$spec->enabled) {
            // Its term is kept as it was made: a duration still waiting stays on it, for setClientEnabled().
            $path = self::path($spec->name);
            $user = MarzbanFamily::switchedOff(fn(): array => $this->client->put($path, ['status' => 'disabled']), fn() => $this->client->delete($path));
        }

        return $this->clientOf(self::written($user, $spec->name), online: null);
    }

    /**
     * The user read, then one PUT with its next plan sent back (nextPlan()): the panel keeps the user's proxies, inbounds
     * and link. The traffic is the term's alone — no reset on a schedule the panel kept (an adopted user's): the quota is
     * once a term —, and a term not waiting leaves no duration behind (NO_DURATION).
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $path = self::path($spec->name);
        $before = ProviderException::readBefore(fn(): array => $this->user($spec->name));
        $leftover = $spec->expiry->pendingSeconds() === null && Raw::int($before, 'on_hold_expire_duration') > 0;
        $user = $this->client->put($path, [
            'data_limit' => $spec->totalBytes,
            'data_limit_reset_strategy' => 'no_reset',
        ] + MarzbanFamily::term($spec->expiry, $spec->enabled) + ($leftover ? ['on_hold_expire_duration' => self::NO_DURATION] : []) + MarzbanFamily::note($spec) + self::nextPlan($before));

        return $this->clientOf(self::written($user, $spec->name), online: null);
    }

    /** revoke_sub: fresh proxy credentials and a new link; every link signed before stops working. */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        return $this->clientOf(self::written($this->client->post(self::path($name) . '/revoke_sub'), $name), online: null);
    }

    /**
     * The user read, then switched — once it is not as asked already —, its next plan sent back. Switched on, one whose
     * term never started goes back on hold with it (waitingTerm()), sent explicitly: plain "active" would leave it with no
     * end at all. Any other goes active with its own limit and deadline sent back, so the panel finds it limited or expired
     * at once (update_user judges them only when sent) — not ten seconds later, at its next review, connected meanwhile.
     */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $path = self::path($name);
        $user = ProviderException::readBefore(fn(): array => $this->user($name));
        $off = Raw::string($user, 'status') === 'disabled';
        if ($off === !$enabled) {
            return;
        }

        $this->client->put($path, ($enabled ? self::switchedOn($user) : ['status' => 'disabled']) + self::nextPlan($user));
    }

    /**
     * What switches `$user` on (setClientEnabled()): back on hold with its term when that never started (waitingTerm()),
     * else active with its own limit and deadline sent back.
     *
     * @param array<string, mixed> $user
     * @return array<string, int|string>
     */
    private static function switchedOn(array $user): array
    {
        $pending = self::waitingTerm($user);

        return $pending !== null
            ? ['status' => 'on_hold', 'on_hold_expire_duration' => $pending]
            : ['status' => 'active', 'data_limit' => Raw::int($user, 'data_limit'), 'expire' => self::deadline($user)?->getTimestamp() ?? 0];
    }

    /**
     * The user read (a missing one is the contract's NotFoundException), then deleted. Marzban 0.8.2–0.8.4 deletes a user
     * no admin owns — one made by the `.env` sudo admin, or whose admin was removed — from its database and then fails
     * the request (HTTP 500, its issue #1634) before taking it off Xray, where it would go on working until the core
     * restarts: such a user is switched off first, which takes it off Xray, and a 5xx after which the user is gone is the
     * delete done. A delete refused — not done — switches such a user back on, so the refusal changed nothing; one the
     * panel will not switch back on is left off, a failure after the write (ProviderException::afterWrite()). So does a
     * 5xx after which the user is still there, its failure going on as it came (it may have been done).
     */
    public function deleteClient(string $name): void
    {
        $path = self::path($name);
        $user = ProviderException::readBefore(fn(): array => $this->user($name));
        $switched = ($user['admin'] ?? null) === null && Raw::string($user, 'status') !== 'disabled';
        if ($switched) {
            $this->client->put($path, ['status' => 'disabled'] + self::nextPlan($user));
        }

        try {
            $this->client->delete($path);
        } catch (NotFoundException $e) {
            throw $e;
        } catch (ProviderException $e) {
            if (!$e->mayHaveBeenDone()) {
                if ($switched) {
                    try {
                        $this->client->put($path, self::switchedOn($user) + self::nextPlan($user));
                    } catch (ProviderException) {
                        throw $e->afterWrite();
                    }
                }

                throw $e;
            }
            // The delete's own failure is what goes on — it may have been done —, whatever the look after it says.
            if (($e instanceof UnexpectedResponseException || $e instanceof MarzbanApiException) && $e->httpStatus >= 500) {
                try {
                    $this->client->get($path);
                } catch (NotFoundException) {
                    return;
                } catch (ProviderException) {
                    throw $e;
                }
                // Still there: not deleted, so not left switched off either; one the panel will not switch back on stays off.
                if ($switched) {
                    try {
                        $this->client->put($path, self::switchedOn($user) + self::nextPlan($user));
                    } catch (ProviderException) {
                    }
                }
            }

            throw $e;
        }
    }

    /** Presence comes with the user: seen within Marzban's own window. */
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
            throw new UnsupportedOperationException('The Marzban admin signed in with is no sudo admin and lists only the users it made; its clients are read one by one.');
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
     * A subscription link's token is shown to the panel's own subscription route — `…/{token}/info`, under the path its
     * links use — which answers the user it was signed for: the shop cannot check Marzban's signature itself (it is made
     * with the panel's own secret), and a token's payload is no proof. The few parts that can be a token
     * (MarzbanFamily::tokens()) are asked about first: they are cheap. A config's credentials are then matched against
     * every user's proxy settings (users(): the one that matches is read on its own).
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        $name = SubscriptionPath::ownerOf(MarzbanFamily::tokens($link, self::TOKEN_MIN), $this->subscriptionPath(...), $this->owner(...));
        if ($name !== '') {
            return $this->findClient($name);
        }

        if ($link->credentials !== []) {
            foreach ($this->users() as $user) {
                if ($link->hasCredential(...self::credentialsOf($user))) {
                    return $this->findClient(Raw::string($user, 'username'));
                }
            }
        }

        return null;
    }

    /**
     * The user read, its usage reset, then its status put back when the reset changed it. Marzban's reset means to make a
     * limited user active again; in 0.8.x its test of the status misreads (crud.reset_user_data_usage: `not in (expired or
     * disabled)` is a test on the word "expired"), so it makes a switched-off user active, and in every version one on hold
     * becomes active with no end at all: the first goes back off, the second back on hold with its term. The reset drops
     * the user's next plan, as Marzban means it to. The status put back follows a reset the panel took: its failure is
     * one after the write (ProviderException::afterWrite()).
     */
    public function resetClientTraffic(string $name): void
    {
        $path = self::path($name);
        $before = ProviderException::readBefore(fn(): array => $this->user($name));
        $after = $this->client->post($path . '/reset');

        $pending = self::waitingTerm($before);
        $back = match (Raw::string($before, 'status')) {
            'disabled' => ['status' => 'disabled'],
            'on_hold' => $pending !== null ? ['status' => 'on_hold', 'on_hold_expire_duration' => $pending] : null,
            default => null,
        };
        if ($back !== null && Raw::string($after, 'status') !== $back['status']) {
            try {
                $this->client->put($path, $back + self::nextPlan($after));
            } catch (ProviderException $e) {
                throw $e->afterWrite();
            }
        }
    }

    /**
     * The user read: every answer about a user carries its `links`, one per inbound and host it reaches, as its
     * subscription would serve them — never the subscription route itself, which keeps the last app that read it
     * (`sub_last_user_agent`) and so would show the shop as the customer's app. Marzban gives a switched-off or ended
     * user its links all the same (the shop asks for running services only). The panel's EXTERNAL_CONFIG, appended to
     * every user's, is the admin's own extra config and is kept — unless it is a web address (a subscription, no config).
     * An answer without its `links` is a failure, never a user without configs.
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
     * The user's next plan as an update sends it back — Marzban drops a next plan an update does not name —; nothing
     * when it has none.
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
     * The panel's inbounds by tag, each with the protocol it is listed under and its row — GET /api/inbounds groups them
     * by protocol; an answer whose values are no lists is not Marzban's.
     *
     * @return array<string, array{string, array<string, mixed>}>
     * @throws ProviderException
     */
    private function protocols(): array
    {
        $inbounds = [];
        foreach ($this->client->get('/api/inbounds') as $protocol => $list) {
            foreach (is_array($list) ? Raw::objectsOf($list) : throw new UnexpectedResponseException(200, 'an answer without the inbounds', hint: MarzbanClient::HINT_NOT_API) as $inbound) {
                $tag = Raw::string($inbound, 'tag');
                if ($tag !== '') {
                    $inbounds[$tag] = [Raw::string($inbound, 'protocol', (string) $protocol), $inbound];
                }
            }
        }

        return $inbounds;
    }

    /**
     * What a new user reaches: a proxy of each protocol its inbounds speak — empty settings, the panel mints the id or
     * password — and the inbounds' tags by protocol. An inbound the panel no longer has is refused before anything is
     * sent; createClient() marks a failure of reading them as one before the write (ProviderException::readBefore()).
     *
     * @param list<string> $tags
     * @return array{proxies: array<string, object>, inbounds: array<string, list<string>>}
     * @throws ProviderException
     */
    private function access(array $tags): array
    {
        $protocols = $this->protocols();
        $inbounds = [];
        foreach (array_values(array_unique($tags)) as $tag) {
            $protocol = $protocols[$tag][0] ?? throw MarzbanApiException::missingInbound($tag);
            $inbounds[$protocol][] = $tag;
        }

        return ['proxies' => array_map(static fn(): object => new \stdClass(), $inbounds), 'inbounds' => $inbounds];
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
        return UserPages::each('Marzban', self::PAGE_SIZE, self::MAX_PAGES, fn(int $offset, int $size): array => $this->client->get('/api/users', ['offset' => $offset, 'limit' => $size, 'sort' => 'username']));
    }

    /**
     * The path the panel serves subscription links under (its XRAY_SUBSCRIPTION_PATH, "/sub" by default; the panel's
     * XRAY_SUBSCRIPTION_URL_PREFIX or a proxy's path in front of the links is not), read off one user's link
     * (SubscriptionPath::find()). Null with no user to read, or none answering.
     */
    private function subscriptionPath(): ?string
    {
        $user = PanelHttp::rows($this->client->get('/api/users', ['offset' => 0, 'limit' => 1]), 'users')[0] ?? [];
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
        return MarzbanFamily::held($this->client->get(self::path($name)), $name, MarzbanClient::HINT_NOT_API);
    }

    /**
     * The user `$name` a write answered with; an answer without it is a failure after the write.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     * @throws UnexpectedResponseException
     */
    private static function written(array $answer, string $name): array
    {
        return MarzbanFamily::written($answer, $name, MarzbanClient::HINT_NOT_API);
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
     * The term still waiting for the user's first connection, in seconds; null for none.
     *
     * @param array<string, mixed> $user
     */
    private static function waitingTerm(array $user): ?int
    {
        return MarzbanFamily::waitingTerm($user, self::deadline($user));
    }

    /**
     * The user's deadline: unix seconds as Marzban keeps it; 0, null or nothing is none.
     *
     * @param array<string, mixed> $user
     */
    private static function deadline(array $user): ?\DateTimeImmutable
    {
        return Raw::seconds(Raw::int($user, 'expire'));
    }

    private static function path(string $name): string
    {
        return self::USER . rawurlencode($name);
    }
}
