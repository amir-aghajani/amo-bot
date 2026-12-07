<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Hiddify;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\Raw;

/**
 * ProviderInterface for Hiddify Manager (10.50 and later), on HiddifyClient — the client of one server's panel, built by
 * HiddifyDriver::connect().
 *
 * A client is a Hiddify user. Hiddify knows a user by its UUID — every proxy's credential and its link's path —; its
 * name is free text, and two users may share one. So a client the shop makes gets a fresh random UUID every time — a
 * name freed and made again never brings back an earlier client's link, and no link is worked out from a name — and is
 * made only while no user of the key's admin has its name. The client by a name is the user at the UUID kept for it
 * while it has that name, else the one by that name in the admin's list, the oldest (lowest id) of several: the one
 * made first, before any made by that name since. The UUID is kept while this client lives (ProviderRegistry), and
 * looked for again once the panel no longer knows it.
 *
 * There are no inbounds: every user gets every protocol the server has on, so a server is sold whole, and no device
 * limit. The quota is GiB as a float (Hiddify keeps bytes; its cap, 1,000,000 GiB, stands for none: Hiddify has no
 * unlimited quota), its usage one total (reported as download), never reset on a schedule (`no_reset`). The term is
 * whole days on the panel's calendar (HiddifyTerm). Presence is the user's last traffic within two minutes (Hiddify
 * counts usage every minute).
 *
 * The subscription link is `<domain>/<user path>/<UUID>/`: the server's prefix in front of the UUID when one is set,
 * else the panel's address with its user path — which 14.x tells any admin (its users page) and earlier ones only a super
 * admin (all-configs): answers that carry every user, so the path is kept across requests a day (HiddifyPaths), and one
 * that did not come in time is not asked for again a few minutes. A panel that tells neither serves no link the shop
 * knows: it cannot be sold until the server's «آدرس اشتراک» is set. A link claims its user only when that user is the
 * client its name finds. Its configs are what the user API under that same start gives the user (configsOf()).
 */
final class HiddifyProvider implements ProviderInterface
{
    private const USERS = HiddifyClient::ADMIN . '/user/';

    private const GIB = 1_073_741_824;

    /** Hiddify's cap on a quota (GiB), which stands for none: a user past its quota stops, so 0 would stop at once. */
    private const UNLIMITED_GB = 1_000_000;

    /** How recently Hiddify must have counted a user's traffic to call it online: it counts every minute. */
    private const ONLINE_WINDOW = 120;

    /** A last traffic further ahead than this is on a clock or in a zone set otherwise than the server says. */
    private const CLOCK_SLACK = 60;

    /** The most UUIDs of a link looked up at one try: each is a call. */
    private const LOOKUPS_MAX = 4;

    /** The first version the shop drives (PATCH of a user's UUID came with it). */
    private const FLOOR = [10, 50];

    /** The first version whose users page tells any admin the user path. */
    private const USERS_PAGE = 14;

    private const SUPER_ADMIN = 'super_admin';

    /** The category of a row of all-configs that is one config (the others are subscriptions). */
    private const CONFIG = 'config';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** One of Hiddify's paths (an admin's, the users'). */
    private const SEGMENT = '/^[A-Za-z0-9_-]+$/';

    private const HINT_SHAPE = "پاسخ پنل شکل \u{2068}API\u{2069} \u{2068}Hiddify\u{2069} را نداشت؛ آدرس پنل لینک پنل ادمین است تا پیش از UUID ادمین.";

    /** @var array<string, string> The UUID of each client read or made (or being made), by name. */
    private array $uuids = [];

    /** @var array<string, string> The UUID of a create that got no answer, by name: none there, none was made. */
    private array $unanswered = [];

    /** The panel's version and the key's admin's role, read once. */
    private ?string $version = null;
    private ?string $role = null;

    /** Where links start (…/<user path>/); false once looked for and not found. */
    private string|false|null $base = null;

    public function __construct(
        private readonly HiddifyClient $client,
        private readonly PanelConnection $connection,
        /** The zone of the panel server's clock, which its dates and times are in. */
        private readonly \DateTimeZone $zone,
        /** The user path the panel told, kept across requests; null keeps it in this client alone. */
        private readonly ?HiddifyPaths $paths = null,
    ) {}

    /**
     * The key's admin (/me/, any role) and the panel's version, held to the floor. The user path kept is dropped: a
     * server checked again asks the panel afresh (its admin may have changed it).
     */
    public function testConnection(): void
    {
        $this->paths?->forget();
        $this->base = null;
        $me = Raw::objectOf($this->client->get(HiddifyClient::ADMIN . '/me/'));
        if (Raw::string($me, 'uuid') === '' && Raw::string($me, 'mode') === '') {
            throw new UnexpectedResponseException(200, 'an answer without the admin', hint: self::HINT_SHAPE);
        }
        $this->role = Raw::string($me, 'mode');

        $version = self::release($this->version());
        if ($version !== null && $version < self::FLOOR) {
            throw HiddifyApiException::tooOld(HiddifyClient::PANEL . '/info/', $this->version());
        }
    }

    /**
     * The host's CPU, memory, disk and connections (/server_status/, which samples the CPU a second). Hiddify divides
     * the CPU's share, already the whole machine's, by the number of cores once more: multiplied back. It says nothing
     * of its cores' state.
     */
    public function status(): PanelStatus
    {
        $system = Raw::array(Raw::array(Raw::objectOf($this->client->get(HiddifyClient::ADMIN . '/server_status/')), 'stats'), 'system');
        if ($system === []) {
            throw new UnexpectedResponseException(200, 'an answer without the host statistics', hint: self::HINT_SHAPE);
        }

        return new PanelStatus(
            cpuPercent: round(min(100.0, Raw::float($system, 'cpu_percent') * max(1, Raw::int($system, 'num_cpus', 1))), 1),
            memoryUsedBytes: self::bytes(Raw::float($system, 'ram_used')),
            memoryTotalBytes: self::bytes(Raw::float($system, 'ram_total')),
            diskUsedBytes: self::bytes(Raw::float($system, 'disk_used')),
            diskTotalBytes: self::bytes(Raw::float($system, 'disk_total')),
            coreState: CoreState::Unknown,
            connections: Raw::int($system, 'total_connections'),
        );
    }

    /** No inbounds: a user gets every protocol on, so the server is sold whole. */
    public function listInbounds(): array
    {
        return [];
    }

    /** Whether the shop knows where its links start: the server's prefix, or the user path the panel tells. */
    public function servesSubscriptions(): bool
    {
        return $this->linkBase() !== null;
    }

    /**
     * One POST of the user under a fresh random UUID: never one an earlier client had, so a name freed and made again
     * gets a link of its own. A name a user of the key's admin has already (named()) is refused before anything is sent,
     * as a name taken (HiddifyApiException::nameTaken(): the shop tries its next) — Hiddify would take it, and the shop
     * finds its client by its name. The UUID is kept from before the POST, so a create that got no answer is found at
     * it, and only at it (ProvisioningService::makeOn()); a refusal drops it. A failure of the reads before the POST
     * sent nothing (ProviderException::beforeWrite()): no user of that name is looked for as this one. Hiddify answers
     * the user it stored.
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        try {
            $base = $this->linkBase();
            $taken = $this->named($spec->name) !== null;
        } catch (ProviderException $e) {
            throw $e->beforeWrite();
        }
        if ($taken) {
            throw HiddifyApiException::nameTaken(self::USERS);
        }
        $uuid = HiddifyKeys::uuid4();
        $this->uuids[$spec->name] = $uuid;
        unset($this->unanswered[$spec->name]);
        try {
            $user = $this->client->post(self::USERS, ['name' => $spec->name, 'uuid' => $uuid] + $this->terms($spec) + self::contact($spec));
        } catch (ProviderException $e) {
            if ($e->mayHaveBeenDone()) {
                $this->unanswered[$spec->name] = $uuid;
            } else {
                unset($this->uuids[$spec->name]);
            }

            throw $e;
        }

        return $this->written($user, $uuid, $base);
    }

    /**
     * One PATCH of the quota, the term (both of its fields always) and the switch; its UUID and keys stay. A failure of
     * the reads before it (the links' start, the client's UUID) sent no write (ProviderException::readBefore()).
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $base = ProviderException::readBefore(fn(): ?string => $this->linkBase());

        return $this->byName($spec->name, fn(string $uuid): ClientInfo => $this->written($this->client->patch(self::path($uuid), $this->terms($spec) + self::contact($spec)), $uuid, $base));
    }

    /**
     * A fresh random UUID — a new link, and new credentials for every protocol that takes it — with fresh WireGuard and
     * SSH keys, which Hiddify makes only as a user is first stored. Hiddify checks no UUID for a clash: a random one. Not
     * while the shop knows no link of the panel's: the old link would stop, and no new one could be given.
     */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        if (!HiddifyKeys::available()) {
            throw new UnsupportedOperationException('Renewing a Hiddify user\'s WireGuard and SSH keys needs PHP\'s sodium extension.');
        }
        $base = ProviderException::readBefore(fn(): ?string => $this->linkBase()) ?? throw new ProviderException("Hiddify serves no subscription link the shop knows, so the link of {$name} is not renewed.");

        return $this->byName($name, function (string $uuid) use ($name, $base): ClientInfo {
            $fresh = HiddifyKeys::uuid4();
            $user = $this->client->patch(self::path($uuid), ['uuid' => $fresh] + HiddifyKeys::wireGuard() + HiddifyKeys::ssh());
            $this->uuids[$name] = $fresh;

            return $this->written($user, $fresh, $base);
        });
    }

    /** Switched back on, a user may meet its admin's limit of active users: Hiddify's refusal says so. */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $this->byName($name, fn(string $uuid): array => $this->client->patch(self::path($uuid), ['enable' => $enabled]));
    }

    /** Hiddify 13 and later keep a deleted user aside (its UUID taken still); earlier ones delete it for good. */
    public function deleteClient(string $name): void
    {
        $this->byName($name, function (string $uuid): void {
            $this->client->delete(self::path($uuid));
        });
        unset($this->uuids[$name], $this->unanswered[$name]);
    }

    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        $user = $this->named($name);

        return $user === null ? null : $this->clientOf($user, $this->linkBase(), $presence);
    }

    /** Every user of the key's admin's branch (one GET: Hiddify does not page), one client a name (chosen()). */
    public function listClients(): array
    {
        $base = $this->linkBase();
        $clients = [];
        foreach ($this->chosen($this->users()) as $name => $user) {
            $this->uuids[$name] = self::uuidOf($user);
            $clients[] = $this->clientOf($user, $base, false);
        }

        return $clients;
    }

    /**
     * The UUIDs a link carries — a subscription link's path, a config's id or password (Hiddify's are the UUID), a
     * Shadowsocks 2022 user key (the UUID in base64) — read as users, at most LOOKUPS_MAX of them. A UUID is a user's
     * credential, so the one that has it is its client; never a name. The shop keeps a client by its name alone, and
     * Hiddify lets two users share one: the user counts only when it is the one that name finds (named(): the oldest)
     * — else another of the same name would be the client every later call by that name reached. So the link claims
     * nothing then, and the UUID kept for the name stays as it was.
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        $uuids = array_values(array_unique(array_filter(array_map(self::uuidIn(...), [...$link->tokens, ...$link->credentials]))));
        foreach (array_slice($uuids, 0, self::LOOKUPS_MAX) as $uuid) {
            try {
                $user = $this->user($uuid);
            } catch (NotFoundException) {
                continue;
            } catch (HiddifyApiException $e) {
                if (!$e->hidesAnothersClient()) {
                    throw $e;
                }

                continue; // Another admin's user: not the key's to sell.
            }

            $named = $this->named(Raw::string($user, 'name'));

            return $named !== null && self::uuidOf($named) === $uuid ? $this->clientOf($named, $this->linkBase(), false) : null;
        }

        return null;
    }

    public function resetClientTraffic(string $name): void
    {
        $this->byName($name, fn(string $uuid): array => $this->client->patch(self::path($uuid), ['current_usage_GB' => 0]));
    }

    /**
     * The user read (named()), then its configs as the user API gives them to the user itself — GET all-configs under
     * where its links start (linkBase()), its UUID as the key, never the admin's: its config rows, one link each
     * (isConfig()) — never its subscription rows ("Auto", "Full Xray", "Clash" …: web addresses, or an app's installer
     * link such as clash://install-config) —, and of those no error a row carries (ConfigLinks::clean()). Hiddify gives a
     * switched-off or used-up user its real configs all the same: only an active one's are given (`enable`, and
     * `is_active` where the panel says it), none for another. A panel whose links' start the shop does not know has no
     * user API to ask.
     */
    public function configsOf(string $name): array
    {
        $user = $this->named($name) ?? throw new NotFoundException("Hiddify has no client \"{$name}\".");
        if (!Raw::bool($user, 'enable', true) || !Raw::bool($user, 'is_active', true)) {
            return [];
        }
        $base = $this->linkBase() ?? throw new ProviderException("Hiddify serves no subscription link the shop knows, so the configs of {$name}, served beside it, are not read.");

        $rows = $this->client->asUser($base, self::uuidOf($user))->get(HiddifyClient::USER . '/all-configs/');
        if ($rows !== [] && !array_is_list($rows)) {
            throw new UnexpectedResponseException(200, 'an answer that is not the list of configs', hint: self::HINT_SHAPE);
        }

        return ConfigLinks::clean(array_map(
            static fn(array $row): string => Raw::string($row, 'link'),
            array_filter(Raw::objectsOf($rows), self::isConfig(...)),
        ));
    }

    /**
     * Whether a row of all-configs is one config: of the category "config"; on an older panel, whose rows have none, one
     * that names its protocol — its subscription rows name none.
     *
     * @param array<string, mixed> $row
     */
    private static function isConfig(array $row): bool
    {
        $category = Raw::string($row, 'category');

        return $category !== '' ? $category === self::CONFIG : Raw::string($row, 'protocol') !== '';
    }

    /**
     * The client a write left, from its answer — Hiddify answers the user as it stored it —, or read after it when the
     * answer is not that user: a read that fails then is a failure after the write.
     *
     * @param array<mixed> $answer
     * @throws ProviderException
     */
    private function written(array $answer, string $uuid, ?string $base): ClientInfo
    {
        if (self::uuidOf(Raw::objectOf($answer)) === $uuid) {
            return $this->clientOf(Raw::objectOf($answer), $base, false);
        }

        try {
            return $this->clientOf($this->user($uuid), $base, false);
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /**
     * `$call` with the UUID of the client by this name: the one kept, else looked for (named(): a failure of it sent no
     * write). A kept UUID the panel no longer knows is looked for afresh once — unless the call failed after a write.
     *
     * @template T
     * @param \Closure(string): T $call
     * @return T
     * @throws NotFoundException when the panel has no client by that name
     * @throws ProviderException
     */
    private function byName(string $name, \Closure $call): mixed
    {
        $kept = $this->uuids[$name] ?? null;
        if ($kept !== null) {
            try {
                return $call($kept);
            } catch (NotFoundException $e) {
                unset($this->uuids[$name]);
                // A create that got no answer made none but at its UUID: one of its name elsewhere is not it.
                if ($e->mayHaveBeenDone() || ($this->unanswered[$name] ?? null) === $kept) {
                    unset($this->unanswered[$name]);

                    throw $e;
                }
            }
        }

        $user = ProviderException::readBefore(fn(): ?array => $this->named($name)) ?? throw new NotFoundException("Hiddify has no client \"{$name}\".");

        return $call(self::uuidOf($user));
    }

    /**
     * The user of this name: the one at the UUID kept for it while it has that name, else the list's (chosen()); null
     * when the key's admin has none. Another admin's user at the UUID kept is not this one. A create that got no answer
     * made its user at its UUID or none: one of its name elsewhere is not it (it was free before the POST). The list
     * keeps the UUID of every name it has, so the next names cost one GET each.
     *
     * @return array<string, mixed>|null
     * @throws ProviderException
     */
    private function named(string $name): ?array
    {
        $kept = $this->uuids[$name] ?? null;
        if ($kept !== null) {
            try {
                $user = $this->user($kept);
                if (Raw::string($user, 'name') === $name) {
                    unset($this->unanswered[$name]);

                    return $user;
                }
            } catch (NotFoundException) {
                // Gone (or deleted, kept aside): looked for by its name — unless it was a create that got no answer.
                if (($this->unanswered[$name] ?? null) === $kept) {
                    unset($this->uuids[$name], $this->unanswered[$name]);

                    return null;
                }
            } catch (HiddifyApiException $e) {
                if (!$e->hidesAnothersClient()) {
                    throw $e;
                }
            }
        }

        $chosen = $this->chosen($this->users());
        foreach ($chosen as $listed => $user) {
            $this->uuids[$listed] = self::uuidOf($user);
        }
        unset($this->unanswered[$name]);
        if (!isset($chosen[$name])) {
            unset($this->uuids[$name]);

            return null;
        }

        return $chosen[$name];
    }

    /**
     * The user at `$uuid`.
     *
     * @return array<string, mixed>
     * @throws NotFoundException when the panel has none there (or one deleted, kept aside)
     * @throws ProviderException
     */
    private function user(string $uuid): array
    {
        $user = Raw::objectOf($this->client->get(self::path($uuid)));
        if (self::uuidOf($user) !== $uuid) {
            // Something answering with another shape is no user: read as one, it would be a client with no name or term.
            throw new UnexpectedResponseException(200, 'an answer without the user asked for', hint: self::HINT_SHAPE);
        }
        if (Raw::bool($user, 'deleted')) {
            throw new NotFoundException('Hiddify GET ' . HiddifyClient::mask(self::path($uuid)) . ': the user is deleted');
        }

        return $user;
    }

    /**
     * Every user of the key's admin's branch; Hiddify answers none with a 404.
     *
     * @return list<array<string, mixed>>
     * @throws ProviderException
     */
    private function users(): array
    {
        try {
            $answer = $this->client->get(self::USERS);
        } catch (NotFoundException) {
            return [];
        }
        if ($answer !== [] && !array_is_list($answer)) {
            throw new UnexpectedResponseException(200, 'an answer that is not the list of users', hint: self::HINT_SHAPE);
        }

        return Raw::objectsOf($answer);
    }

    /**
     * One user a name, of those not deleted and with a UUID of a UUID's shape (it goes into the path of every call by
     * that name): the oldest — the lowest id; the first listed when the panel gives none —, made before any other by
     * that name (the shop makes a client only while none has its name: createClient()). What the shop counts as the
     * client by that name, findClient() or listClients() alike.
     *
     * @param list<array<string, mixed>> $users
     * @return array<string, array<string, mixed>> By name
     */
    private function chosen(array $users): array
    {
        $chosen = [];
        foreach ($users as $user) {
            $name = Raw::string($user, 'name');
            if ($name === '' || preg_match(self::UUID, self::uuidOf($user)) !== 1 || Raw::bool($user, 'deleted')) {
                continue;
            }
            $held = $chosen[$name] ?? null;
            if ($held === null || Raw::int($user, 'id') < Raw::int($held, 'id')) {
                $chosen[$name] = $user;
            }
        }

        return $chosen;
    }

    /**
     * What a client's limits are written as: the quota in GiB (its exact float; none as Hiddify's cap), the term's two
     * fields (HiddifyTerm), no reset on a schedule, the switch. Only fields Hiddify describes: before 13 it refuses any
     * other.
     *
     * @return array{usage_limit_GB: int|float, package_days: int, start_date: string|null, mode: string, enable: bool}
     */
    private function terms(ClientSpec $spec): array
    {
        $term = HiddifyTerm::toPanel($spec->expiry, now()->toDateTimeImmutable(), $this->zone);

        return [
            'usage_limit_GB' => $spec->totalBytes > 0 && $spec->totalBytes < self::UNLIMITED_GB * self::GIB ? $spec->totalBytes / self::GIB : self::UNLIMITED_GB,
            'package_days' => $term['package_days'],
            'start_date' => $term['start_date'],
            'mode' => 'no_reset',
            'enable' => $spec->enabled,
        ];
    }

    /**
     * The comment (which carries the Telegram id) and the Telegram id, each when there is one: Hiddify keeps what is
     * left out (it cannot be emptied either).
     *
     * @return array{comment?: string, telegram_id?: int}
     */
    private static function contact(ClientSpec $spec): array
    {
        $comment = $spec->comment ?? ($spec->telegramId !== null ? (string) $spec->telegramId : null);

        return ($comment !== null ? ['comment' => $comment] : []) + ($spec->telegramId !== null ? ['telegram_id' => $spec->telegramId] : []);
    }

    /**
     * A user as the contract's client: its usage as one total, its quota (Hiddify's cap as none; none at all — a user
     * made by hand with 0 — as a byte, used up at once), its term, its link, and its last traffic — a moment ahead of
     * now says the server's zone is set otherwise: unknown.
     *
     * @param array<string, mixed> $user
     */
    private function clientOf(array $user, ?string $base, bool $presence): ClientInfo
    {
        $now = now()->toDateTimeImmutable();
        $seen = HiddifyTerm::moment($user['last_online'] ?? null, $this->zone);
        if ($seen !== null && $seen->getTimestamp() > $now->getTimestamp() + self::CLOCK_SLACK) {
            $seen = null;
            $presence = false;
        }
        $limit = Raw::float($user, 'usage_limit_GB');

        return new ClientInfo(
            name: Raw::string($user, 'name'),
            enabled: Raw::bool($user, 'enable', true),
            downloadBytes: self::bytes(Raw::float($user, 'current_usage_GB')),
            totalBytes: $limit >= self::UNLIMITED_GB ? 0 : max(1, self::bytes($limit)),
            expiry: HiddifyTerm::fromPanel($user, $now, $this->zone),
            subscriptionUrl: $base !== null ? $base . self::uuidOf($user) . '/' : null,
            online: $presence ? $seen !== null && $seen->getTimestamp() >= $now->getTimestamp() - self::ONLINE_WINDOW : null,
            lastOnlineAt: $seen,
        );
    }

    /**
     * Where the customer's links start: the server's prefix, else the panel's address with the user path it tells
     * (clientPath()) — kept across requests (HiddifyPaths), read once in this client; a panel that tells none is not
     * asked again while this client lives, nor, while its answer is kept as late (keepNone()), in any.
     *
     * @throws ProviderException
     */
    private function linkBase(): ?string
    {
        if ($this->connection->subscriptionUrl !== null) {
            return $this->connection->subscriptionUrl . '/';
        }
        if ($this->base === null) {
            $kept = $this->paths?->find();
            $path = $kept === false ? null : self::segment((string) $kept);
            if ($kept !== false && $path === null) {
                $path = $this->toldPath();
            }
            $this->base = $path !== null ? self::origin($this->connection->baseUrl) . '/' . $path . '/' : false;
        }

        return $this->base === false ? null : $this->base;
    }

    /**
     * The user path the panel tells now, kept a day (HiddifyPaths::keep()); when its answer did not come in time, the one
     * it told before, served a few minutes more (late(), HiddifyPaths::keepNone()), if there is one.
     *
     * @throws ProviderException
     */
    private function toldPath(): ?string
    {
        try {
            $path = $this->clientPath();
        } catch (ProviderException $e) {
            $kept = $this->paths?->find();

            return (is_string($kept) ? self::segment($kept) : null) ?? throw $e;
        }
        if ($path !== null) {
            $this->paths?->keep($path);
        }

        return $path;
    }

    /**
     * The user path: 14.x tells any admin on its users page (the first of its link domains: the address asked), earlier
     * ones a super admin in all-configs — answers that carry every user, read once. Null when the panel tells none.
     *
     * @throws ProviderException
     */
    private function clientPath(): ?string
    {
        if ((self::release($this->version())[0] ?? 0) >= self::USERS_PAGE) {
            try {
                $domains = Raw::objectsOf(Raw::objectOf($this->client->get(HiddifyClient::ADMIN . '/users/'))['link_domains'] ?? null);
                $path = self::segment((string) parse_url(Raw::string($domains[0] ?? [], 'base'), PHP_URL_PATH));
                if ($path !== null) {
                    return $path;
                }
            } catch (UnexpectedResponseException $e) {
                if ($e->httpStatus !== 404) {
                    throw $this->late($e);
                }
            } catch (ProviderException $e) {
                throw $this->late($e);
            }
        }
        if ($this->role() !== self::SUPER_ADMIN) {
            return null;
        }

        try {
            // A list of each child's settings (keyed by child), the panel's own first.
            $children = Raw::objectOf($this->client->get(HiddifyClient::ADMIN . '/all-configs/'))['chconfigs'] ?? null;
        } catch (ProviderException $e) {
            throw $this->late($e);
        }
        $own = is_array($children) ? ($children[0] ?? reset($children)) : null;

        return self::segment(Raw::string(Raw::objectOf($own), 'proxy_path_client'));
    }

    /**
     * `$e`, a failure of a page of every user (clientPath()); one that says it did not come in time — a timeout, a
     * connection cut, a 5xx: a big panel's — is kept a few minutes (HiddifyPaths::keepNone()), so the sales meanwhile do
     * not each wait for it again: the server serves the path told before till then, or no link the shop knows, as one
     * that tells none.
     */
    private function late(ProviderException $e): ProviderException
    {
        $late = $e instanceof ConnectionException
            ? $e->mayHaveBeenDone()
            : ($e instanceof UnexpectedResponseException || $e instanceof PanelApiException) && $e->httpStatus >= 500;
        if ($late) {
            $this->paths?->keepNone();
        }

        return $e;
    }

    /** The panel's version (/panel/info/), read once. */
    private function version(): string
    {
        if ($this->version === null) {
            $version = Raw::string(Raw::objectOf($this->client->get(HiddifyClient::PANEL . '/info/')), 'version');
            if ($version === '') {
                throw new UnexpectedResponseException(200, 'an answer without the panel\'s version', hint: self::HINT_SHAPE);
            }
            $this->version = $version;
        }

        return $this->version;
    }

    /**
     * A version's major and minor ("14.2.0", "v14.2.0.dev4"); null for one unreadable.
     *
     * @return array{int, int}|null
     */
    private static function release(string $version): ?array
    {
        return preg_match('/(\d+)\.(\d+)/', $version, $parts) === 1 ? [(int) $parts[1], (int) $parts[2]] : null;
    }

    /** The key's admin's role (/me/), read once. */
    private function role(): string
    {
        return $this->role ??= Raw::string(Raw::objectOf($this->client->get(HiddifyClient::ADMIN . '/me/')), 'mode');
    }

    /** A path of Hiddify's, without its slashes; null for none or one of more than one folder. */
    private static function segment(string $path): ?string
    {
        $path = trim($path, '/');

        return preg_match(self::SEGMENT, $path) === 1 ? $path : null;
    }

    /** The scheme, host and port of an address. */
    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . $port;
    }

    /**
     * The UUID a value of a link is, or carries: itself, or base64 of its 16 bytes or its 32 hex digits (a Shadowsocks
     * 2022 user key); null for any other.
     */
    private static function uuidIn(string $value): ?string
    {
        $lower = strtolower(trim($value));
        if (preg_match(self::UUID, $lower) === 1) {
            return $lower;
        }
        $text = strtr(trim($value), '-_', '+/');
        $decoded = base64_decode($text . str_repeat('=', (4 - strlen($text) % 4) % 4), true);

        return match (true) {
            $decoded === false => null,
            strlen($decoded) === 16 => HiddifyKeys::format(bin2hex($decoded)),
            preg_match('/^[0-9a-f]{32}$/i', $decoded) === 1 => HiddifyKeys::format($decoded),
            default => null,
        };
    }

    /**
     * A user's UUID, in lower case.
     *
     * @param array<string, mixed> $user
     */
    private static function uuidOf(array $user): string
    {
        return strtolower(Raw::string($user, 'uuid'));
    }

    /** GiB (a float, as Hiddify writes sizes) in bytes. */
    private static function bytes(float $gigabytes): int
    {
        return (int) round(max(0.0, $gigabytes) * self::GIB);
    }

    private static function path(string $uuid): string
    {
        return self::USERS . $uuid . '/';
    }
}
