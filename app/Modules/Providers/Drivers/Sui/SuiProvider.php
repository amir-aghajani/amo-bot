<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Sui;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\ThreeXui\DTO\PanelSettings;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;
use Psr\Log\LoggerInterface;

/**
 * ProviderInterface for S-UI (1.6.8 and later), on SuiClient — the client of one server's panel, built by
 * SuiDriver::connect().
 *
 * A client is an S-UI client. S-UI's `name` is also its subscription id and its user name in sing-box, so the client
 * the shop calls `amir_1` (the contract's name) is `amir_1~<secret tail>` there (SuiName): its link is not guessed from
 * the shop's name, and a new tail is a new link. The shop's name is what every answer reports. Calls take S-UI's numeric
 * id, which the client list gives — the client whose name is the shop's with a tail, else the shop's name as it is (an
 * older or claimed client); of several, the tailed one, then the newest —, and this client keeps while it lives
 * (ProviderRegistry); a kept id is held to the name at every read, so a client deleted and made again by hand is looked
 * up afresh. Inbound keys are S-UI's inbound ids, as strings: those S-UI lists users on. The panel makes no credentials:
 * a new client is sent all 15 protocol sets (SuiConfig). A save writes the whole row — a column left out is zeroed —, so
 * a change reads the client's full row first and sends it back with only what it changes; S-UI keeps its own counters
 * then, unless both come as 0, which is its reset of the client's usage. A save S-UI's database failed to commit is still
 * answered as done, so the client is read back after every write and held to what was sent (SuiApiException::notKept()).
 * apiv2/resetTraffic is never called: it resets and switches on every client of the panel.
 *
 * A deadline is `expiry` in unix seconds; a term from the first connection is `delayStart` with `resetDays` — whole days,
 * S-UI's unit: a term of hours is rounded up, never shorter than paid — which S-UI's minute job turns into a deadline
 * at the first traffic. The client list leaves `delayStart` and `resetDays` out (zeros), so a client without a deadline
 * is read in full to tell "never" from a term waiting. S-UI keeps no device limit. The comment (which carries the
 * Telegram id) is the client's `desc`; its `remark` stays the admin's (S-UI puts it before every config's name in the
 * subscription), and so does its group.
 *
 * It speaks to a panel built on S-UI too, by what that one does otherwise (SuiVariant: F-UI's).
 */
final class SuiProvider implements ProviderInterface
{
    /** Full rows read per request (`clients?id=1,2,…`): each carries the client's credentials and links, a few KB. */
    private const CHUNK = 100;

    /** The most clients whose credentials a config's are matched against (findClientByLink()): CHUNK a request. */
    private const SCAN_MAX = 2000;

    /** What the servers screen shows: CPU, memory, disk, the panel's own figures and sing-box's (no swap: no place for it). */
    private const STATUS = 'cpu,mem,dsk,sys,sbd';

    private const DAY = 86400;

    /** The longest term read, in days: some 8,000 years. A longer one is no term anyone set, and its seconds may be no integer. */
    private const DAYS_MOST = 2_932_896;

    /** The most a counter is read as: up and down together stay an integer (counter()). */
    private const BYTES_MOST = PHP_INT_MAX >> 1;

    /** As S-UI writes JSON itself: a base64 key's slashes and a Persian comment as they are. */
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** @var array<string, int> S-UI's id of each client read or made, by the shop's name. */
    private array $ids = [];

    /** What a client's S-UI name is appended to in its subscription link, read once (subscriptionBase()). */
    private ?string $subscriptionBase = null;

    /** @var array<string, mixed>|null The panel's settings, read once (settings()). */
    private ?array $settings = null;

    public function __construct(
        private readonly SuiClient $client,
        private readonly PanelConnection $connection,
        private readonly LoggerInterface $logger,
        private readonly SuiVariant $variant = new SuiVariant(),
    ) {}

    /**
     * The credentials tried, and the panel held to what its variant asks (SuiVariant::check()): another panel or an older
     * one is refused now, not at a sale.
     */
    public function testConnection(): void
    {
        $this->settings = null; // asked afresh: the panel may have changed since
        $this->variant->check(
            fn(): string => Raw::string(Raw::array(Raw::objectOf($this->client->get('status', ['r' => 'sys'])), 'sys'), 'appVersion'),
            $this->settings(...),
        );
    }

    /** The host's CPU, memory and disk, its uptime since boot, and whether sing-box runs. */
    public function status(): PanelStatus
    {
        $status = Raw::objectOf($this->client->get('status', ['r' => self::STATUS]));
        $memory = Raw::array($status, 'mem');
        $disk = Raw::array($status, 'dsk');
        $system = Raw::array($status, 'sys');
        $core = Raw::nullableArray($status, 'sbd');
        $boot = Raw::int($system, 'bootTime');

        return new PanelStatus(
            cpuPercent: Raw::float($status, 'cpu'),
            memoryUsedBytes: Raw::int($memory, 'current'),
            memoryTotalBytes: Raw::int($memory, 'total'),
            diskUsedBytes: Raw::int($disk, 'current'),
            diskTotalBytes: Raw::int($disk, 'total'),
            coreState: match (true) {
                $core === null => CoreState::Unknown,
                Raw::bool($core, 'running') => CoreState::Running,
                default => CoreState::Stopped,
            },
            coreName: 'sing-box',
            coreVersion: Raw::string($system, 'coreVersion'),
            uptimeSeconds: $boot > 0 ? max(0, time() - $boot) : 0,
        );
    }

    /**
     * The panel's inbounds that take clients (SuiVariant::takesClients()) — those S-UI lists `users` on, an empty list
     * too: not a tun, direct or cloudflared one, a shadowtls before version 3 nor a managed Shadowsocks —, each by its
     * tag (S-UI's inbounds have no other name), its clients counted from those names. Its transport is in its options,
     * which the list leaves out.
     */
    public function listInbounds(): array
    {
        $inbounds = array_filter(
            PanelHttp::rows(Raw::objectOf($this->client->get('inbounds')), 'inbounds'),
            $this->variant->takesClients(...),
        );

        return array_values(array_map(static function (array $inbound): InboundInfo {
            $port = Raw::int($inbound, 'listen_port');

            return new InboundInfo(
                key: Raw::string($inbound, 'id'),
                tag: Raw::string($inbound, 'tag'),
                remark: Raw::string($inbound, 'tag'),
                enabled: Raw::bool($inbound, 'enable', true),
                protocol: Raw::string($inbound, 'type') !== '' ? Raw::string($inbound, 'type') : null,
                port: $port > 0 ? $port : null,
                security: Raw::int($inbound, 'tls_id') > 0 ? 'tls' : 'none',
                clientCount: count(Raw::stringsOf($inbound['users'] ?? null)),
            );
        }, $inbounds));
    }

    /** S-UI's subscription server always runs (it has no switch): nothing to ask. */
    public function servesSubscriptions(): bool
    {
        return true;
    }

    /**
     * One save of the whole new client under a fresh tailed name, its credentials made here — on inbounds the panel lists
     * users on, asked first (a failure of that read sent nothing: ProviderException::readBefore()): S-UI would save a
     * client on an inbound it does not have all the same, with an empty subscription. S-UI answers with every client, not
     * the new id: it is found there by that name, and the client read back by it. A save answered without the client is
     * one its database may not have taken (S-UI only logs a failed commit): a failure after the write, so the caller asks
     * the panel.
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        if ($inboundKeys === []) {
            throw new \InvalidArgumentException("A client of {$this->variant->name()} lives on inbounds: pass at least one inbound key.");
        }
        $inbounds = ProviderException::readBefore(fn(): array => $this->listInbounds());
        $offered = array_map(static fn(InboundInfo $inbound): string => $inbound->key, $inbounds);
        foreach ($inboundKeys as $key) {
            if (!in_array((string) $key, $offered, true)) {
                throw SuiApiException::missingInbound((string) $key, $this->variant->name());
            }
        }

        $suiName = SuiName::fresh($spec->name);
        $sent = array_replace([
            'enable' => $spec->enabled,
            'name' => $suiName,
            'config' => $this->variant->credentials($suiName),
            'inbounds' => array_values(array_unique(array_map(intval(...), $inboundKeys))),
            'links' => [],
            'volume' => $spec->totalBytes,
            'up' => 0,
            'down' => 0,
            'desc' => '',
            'group' => '',
            'remark' => '',
            'autoReset' => false,
            'resetDays' => 0,
            'nextReset' => 0,
            'totalUp' => 0,
            'totalDown' => 0,
        ], self::term($spec->expiry), self::desc($spec));
        $made = self::named($this->save('new', $sent), $suiName);
        if ($made === null) {
            throw SuiApiException::notKept('new', $this->variant->name())->afterWrite();
        }
        $this->ids[$spec->name] = Raw::int($made, 'id');

        return $this->written($this->readBack(Raw::int($made, 'id'), $sent, 'new'), $spec->name);
    }

    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $row = $this->edit($spec->name, static fn(array $row): array => array_replace($row, [
            'enable' => $spec->enabled,
            'volume' => $spec->totalBytes,
        ], self::term($spec->expiry), self::desc($spec)));

        return $this->written($row, $spec->name);
    }

    /**
     * A new tail — a new S-UI name, so a new subscription link — and new secrets in every protocol's set (SuiConfig::
     * renewed()), in one save of the client's row, read back under its new name; then the old name's open connections
     * closed. The save already makes S-UI drop the old name from its inbounds and close its connections, so a close that
     * fails (S-UI refuses it while sing-box is down) is only noted: the client has its new link either way. A client made
     * before the tail, or claimed, gets one now.
     */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        $row = $this->rowBefore($name);
        $old = Raw::string($row, 'name');
        $new = SuiName::fresh($name);
        $sent = array_replace(self::counted($row), ['name' => $new, 'config' => SuiConfig::renewed(Raw::array($row, 'config'), $this->variant->credentials($new))]);
        $this->save('edit', $sent);
        $rotated = $this->readBack(Raw::int($row, 'id'), $sent, 'edit', $row);

        try {
            $this->client->post('closeSessions', ['u' => $old]);
        } catch (ProviderException $e) {
            $this->logger->warning('{panel} at {host} gave client {name} a new link but did not close its old connections: {reason}', [
                'panel' => $this->variant->name(),
                'host' => parse_url($this->connection->baseUrl, PHP_URL_HOST),
                'name' => $name,
                'reason' => $e instanceof PanelApiException ? $e->panelMessage : (new \ReflectionClass($e))->getShortName(),
            ]);
        }

        return $this->written($rotated, $name);
    }

    public function setClientEnabled(string $name, bool $enabled): void
    {
        $this->edit($name, static fn(array $row): array => array_replace($row, ['enable' => $enabled]));
    }

    /** One save deleting the client by its id (S-UI takes the bare id), then the id asked for: gone. */
    public function deleteClient(string $name): void
    {
        $id = Raw::int($this->rowBefore($name), 'id');
        $this->save('del', $id);
        unset($this->ids[$name]);

        try {
            $left = $this->rows([$id]);
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
        if ($left !== []) {
            throw SuiApiException::notKept('del', $this->variant->name());
        }
    }

    /**
     * The client's full row; whether it is connected from S-UI's list of user names (its own, tailed) with traffic in
     * its last ten seconds.
     */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        $row = $this->row($name);
        if ($row === null) {
            return null;
        }
        $online = $presence ? in_array(Raw::string($row, 'name'), Raw::stringsOf(Raw::objectOf($this->client->get('onlines'))['user'] ?? null), true) : null;

        return $this->clientOf($row, $online, $name);
    }

    /**
     * The client list (S-UI has no pages) — one client a shop's name, as findClient() picks it —, and the full rows of
     * those without a deadline, CHUNK at a time: only they may have a term waiting for the first connection, which the
     * list does not show.
     */
    public function listClients(): array
    {
        $rows = self::chosen($this->list());
        $full = [];
        $endless = array_map(static fn(array $row): int => Raw::int($row, 'id'), array_filter($rows, static fn(array $row): bool => Raw::int($row, 'expiry') <= 0));
        foreach (array_chunk(array_values($endless), self::CHUNK) as $ids) {
            foreach ($this->rows($ids) as $row) {
                $full[Raw::int($row, 'id')] = $row;
            }
        }

        return array_values(array_map(fn(array $row): ClientInfo => $this->clientOf($full[Raw::int($row, 'id')] ?? $row, null), $rows));
    }

    /**
     * A subscription link's last part is the client's S-UI name: a tailed one among the link's parts finds its client —
     * the tail is the link's secret —, when the panel's subscription folder is among them too where ClientLink keeps it
     * (a folder of ClientLink::MIN_LENGTH characters or more; the default `/sub/` is shorter). An untailed name (a client
     * made by hand) is no secret — any address ending in it would claim it —, so such a client is found by a config
     * alone: its credentials are matched against the clients' own, SCAN_MAX clients at most. The client found counts only
     * when it is the one its shop's name stands for (of()) — another of the same name would be the client every later
     * call by that name reached —, else the link claims nothing. It is reported by the shop's name: its S-UI name without
     * the tail.
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        $rows = $this->list();
        $folder = $this->subscriptionFolder();
        if ($link->tokens !== [] && ($folder === null || $link->hasToken($folder))) {
            foreach ($rows as $slim) {
                $suiName = Raw::string($slim, 'name');
                if (SuiName::shop($suiName) !== $suiName && $link->hasToken($suiName)) {
                    return self::standsFor($rows, $slim) ? $this->clientOf(self::named($this->rows([Raw::int($slim, 'id')]), $suiName) ?? $slim, null) : null;
                }
            }
        }
        if ($link->credentials === []) {
            return null;
        }

        $ids = array_map(static fn(array $row): int => Raw::int($row, 'id'), array_slice($rows, 0, self::SCAN_MAX));
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach ($this->rows($chunk) as $row) {
                if ($link->hasCredential(...SuiConfig::secrets(Raw::array($row, 'config'), Raw::string($row, 'name')))) {
                    return self::standsFor($rows, $row) ? $this->clientOf($row, null) : null;
                }
            }
        }

        return null;
    }

    /** The client's row sent back with both counters 0: S-UI's reset of one client (1.6.3 and later), its totals kept. */
    public function resetClientTraffic(string $name): void
    {
        $this->edit($name, static fn(array $row): array => array_replace($row, ['up' => 0, 'down' => 0]));
    }

    /**
     * The `links` of the client's full row (the list has none), as its subscription gives them: S-UI's own (`local`, one
     * per address of each of its inbounds, its `remark` the inbound's tag) but those of an inbound switched off — S-UI
     * keeps them on the row and leaves them out of the subscription; the inbounds are asked only when there are some —,
     * then the links an admin added (`external`). An outside subscription's address (`sub`) is none of the client's
     * configs. S-UI writes its local links at every save, on the host the shop reaches the panel by where an inbound has
     * no address of its own (SuiDriver's notes); each is named by the inbound's tag, after the client's remark when the
     * panel's remark prefix is on (the shop leaves the remark the admin's).
     */
    public function configsOf(string $name): array
    {
        $links = Raw::objectsOf(Raw::json($this->row($name) ?? throw $this->missing($name), 'links'));
        $local = array_filter($links, static fn(array $link): bool => Raw::string($link, 'type') === 'local');
        $off = $local === [] ? [] : $this->disabledTags();

        return ConfigLinks::clean([
            ...array_map(fn(array $link): string => $this->variant->config(Raw::string($link, 'uri')), array_filter($local, static fn(array $link): bool => !in_array(Raw::string($link, 'remark'), $off, true))),
            ...array_map(fn(array $link): string => $this->variant->config(Raw::string($link, 'uri')), array_filter($links, static fn(array $link): bool => Raw::string($link, 'type') === 'external')),
        ]);
    }

    /**
     * The tags of the panel's inbounds that are switched off — every inbound, those S-UI lists no users on too: S-UI leaves
     * their links out of every subscription.
     *
     * @return list<string>
     * @throws ProviderException
     */
    private function disabledTags(): array
    {
        $inbounds = PanelHttp::rows(Raw::objectOf($this->client->get('inbounds')), 'inbounds');

        return array_values(array_map(static fn(array $inbound): string => Raw::string($inbound, 'tag'), array_filter($inbounds, static fn(array $inbound): bool => !Raw::bool($inbound, 'enable', true))));
    }

    /**
     * Read-modify-write of the client by this name: its full row (its counters as counted(), its credentials with those
     * the panel's protocols need: SuiVariant::completed()), changed by `$change`, saved whole, then read back and held to
     * what was sent.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     * @return array<string, mixed> The client as the panel has it afterwards
     * @throws NotFoundException when the panel has no client by that name
     * @throws ProviderException
     */
    private function edit(string $name, \Closure $change): array
    {
        $row = $this->rowBefore($name);
        $sent = $change(self::counted($row));
        $sent['config'] = $this->variant->completed(Raw::array($row, 'config'), Raw::string($row, 'name'));
        $this->save('edit', $sent);

        return $this->readBack(Raw::int($row, 'id'), $sent, 'edit', $row);
    }

    /**
     * A row's counters as an edit sends them back: as read — S-UI keeps its own on an edit —, but never both 0, which is
     * its reset: a client without traffic yet is sent an upload of 1, which S-UI ignores like any other value.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function counted(array $row): array
    {
        if (Raw::int($row, 'up') === 0 && Raw::int($row, 'down') === 0) {
            $row['up'] = 1;
        }

        return $row;
    }

    /**
     * POST save of a client: `$data` the row (or a bare id) as JSON text, the config's sets as objects — an empty one is
     * no list to S-UI —, and the inbounds and links always there (S-UI reads both on every save). The clients S-UI answers
     * with, each of them remembered by the shop's name. S-UI words a refusal before its commit `save: …` (rolled back:
     * nothing done); one under the object's name (`clients: …`) is its read of the clients to answer with, after the
     * commit: a failure after the write. A change that missed a row is the client gone only once the panel shows none.
     *
     * @return list<array<string, mixed>>
     * @throws ProviderException
     */
    private function save(string $action, mixed $data): array
    {
        if (is_array($data)) {
            $data['config'] = (object) array_map(static fn(mixed $set): mixed => is_array($set) ? (object) $set : $set, Raw::array($data, 'config'));
            $data += ['inbounds' => [], 'links' => []];
        }

        try {
            $answer = $this->client->post('save', ['object' => 'clients', 'action' => $action, 'data' => (string) json_encode($data, self::JSON)]);
        } catch (SuiApiException $e) {
            throw match (true) {
                !$e->rolledBack => $e->afterWrite(),
                $e->rowMissing && $action !== 'new' && $this->isGone(is_array($data) ? Raw::int($data, 'id') : (int) $data) => new NotFoundException("{$this->variant->name()} save ({$action}): {$e->panelMessage}", 0, $e),
                default => $e,
            };
        }
        $echo = Raw::objectsOf(Raw::objectOf($answer)['clients'] ?? null);
        $this->remember($echo);

        return $echo;
    }

    /**
     * Whether the panel answers that it has no client by this id: a save that missed a row — "record not found" — may have
     * missed another than the client's.
     */
    private function isGone(int $id): bool
    {
        try {
            return $this->rows([$id]) === [];
        } catch (ProviderException) {
            return false;
        }
    }

    /**
     * The client a write left, by its id and the S-UI name sent: the panel took the write, so a read that fails is a
     * failure after it; an edited client not as `$sent` is one S-UI's database did not take. A new client not as sent is
     * a failure after the write all the same — the save's answer had it, so it is there —: the caller asks the panel how
     * it stands, and never makes it again under the next name.
     *
     * @param array<string, mixed> $sent
     * @param array<string, mixed>|null $before An edited client's full row as read before the save; null for a new one
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function readBack(int $id, array $sent, string $action, ?array $before = null): array
    {
        try {
            $row = self::named($this->rows([$id]), Raw::string($sent, 'name'));
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
        if ($row === null || !self::holds($row, $sent, $before)) {
            $failure = SuiApiException::notKept($action, $this->variant->name());

            throw $action === 'new' ? $failure->afterWrite() : $failure;
        }

        return $row;
    }

    /**
     * Whether a client read back has what `$sent` gave it: its quota, its switch, its term and a reset of its usage —
     * allowing for S-UI's minute job, which may meanwhile have switched off a client out of quota or time, started a
     * term waiting at the first traffic (a deadline set, which the client had not had; an admin's periodic reset from
     * the first traffic only loses its `delayStart`, its deadline as it was), or reset an admin's periodic usage. A reset
     * is S-UI folding the counters into the totals (its edit's preserveServerOwnedFields()), so the totals have grown by
     * at least the counters read before it; S-UI's traffic count adds to the counters alone.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $sent
     * @param array<string, mixed>|null $before An edited client's full row as read before the save; null for a new one
     */
    private static function holds(array $row, array $sent, ?array $before): bool
    {
        $waiting = Raw::bool($sent, 'delayStart');
        $asSent = Raw::bool($row, 'delayStart') === $waiting && Raw::int($row, 'expiry') === Raw::int($sent, 'expiry');
        $started = !Raw::bool($row, 'delayStart') && (
            (Raw::int($row, 'expiry') > 0 && ($before === null || Raw::bool($before, 'delayStart') || Raw::int($row, 'expiry') !== Raw::int($before, 'expiry')))
            || (Raw::bool($sent, 'autoReset') && Raw::int($row, 'expiry') === Raw::int($sent, 'expiry'))
        );
        // Its days as sent, started or not: S-UI keeps them as it starts a term (an old term started meanwhile has its own).
        $term = $waiting ? ($started || $asSent) && Raw::int($row, 'resetDays') === Raw::int($sent, 'resetDays') : $asSent;

        $switch = Raw::bool($sent, 'enable') ? Raw::bool($row, 'enable') || self::depleted($row) : !Raw::bool($row, 'enable');

        $reset = $before === null || Raw::int($sent, 'up') !== 0 || Raw::int($sent, 'down') !== 0
            || Raw::int($row, 'totalUp') + Raw::int($row, 'totalDown') >= Raw::int($before, 'totalUp') + Raw::int($before, 'totalDown') + Raw::int($before, 'up') + Raw::int($before, 'down');

        return $term && $switch && $reset && Raw::int($row, 'volume') === Raw::int($sent, 'volume');
    }

    /**
     * Whether S-UI's minute job switches the client off (DepleteClients()): over its quota, or past its deadline.
     *
     * @param array<string, mixed> $row
     */
    private static function depleted(array $row): bool
    {
        $volume = Raw::int($row, 'volume');
        $expiry = Raw::int($row, 'expiry');

        return ($volume > 0 && Raw::int($row, 'up') + Raw::int($row, 'down') > $volume) || ($expiry > 0 && $expiry < time());
    }

    /**
     * The client a write left as the contract's, by the shop's name: its link takes the panel's settings, maybe read only
     * now — a failure then is one after the write.
     *
     * @param array<string, mixed> $row
     * @throws ProviderException
     */
    private function written(array $row, string $name): ClientInfo
    {
        try {
            return $this->clientOf($row, null, $name);
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /**
     * The full row of the client by the shop's name: by the id kept for it — while that id still stands for the name —,
     * else the one the client list picks (of()). Null when the panel has no client by that name.
     *
     * @return array<string, mixed>|null
     * @throws ProviderException
     */
    private function row(string $name): ?array
    {
        $kept = $this->ids[$name] ?? null;
        if ($kept !== null) {
            $row = self::of($this->rows([$kept]), $name);
            if ($row !== null) {
                return $row;
            }
            unset($this->ids[$name]);
        }

        $slim = self::of($this->list(), $name);
        if ($slim === null) {
            return null;
        }
        $this->ids[$name] = Raw::int($slim, 'id');

        return self::named($this->rows([Raw::int($slim, 'id')]), Raw::string($slim, 'name'));
    }

    /**
     * The full row of the client by the shop's name, read before a write on it: a failure of the read sent no write
     * (ProviderException::readBefore()).
     *
     * @return array<string, mixed>
     * @throws NotFoundException when the panel has no client by that name
     * @throws ProviderException
     */
    private function rowBefore(string $name): array
    {
        return ProviderException::readBefore(fn(): ?array => $this->row($name)) ?? throw $this->missing($name);
    }

    /**
     * The client list: every client's row without its config and links, and without `delayStart`/`resetDays` (zeros).
     *
     * @return list<array<string, mixed>>
     * @throws ProviderException
     */
    private function list(): array
    {
        try {
            $answer = $this->client->get('clients');
        } catch (ResponseTooLargeException $e) {
            throw $e->findsClients();
        }
        $rows = PanelHttp::rows(Raw::objectOf($answer), 'clients');
        $this->remember($rows);

        return $rows;
    }

    /**
     * The full rows of the clients with these ids (those the panel has).
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     * @throws ProviderException
     */
    private function rows(array $ids): array
    {
        return $ids === [] ? [] : PanelHttp::rows(Raw::objectOf($this->client->get('clients', ['id' => implode(',', $ids)])), 'clients');
    }

    /** @param list<array<string, mixed>> $rows */
    private function remember(array $rows): void
    {
        foreach (self::chosen($rows) as $name => $row) {
            $this->ids[$name] = Raw::int($row, 'id');
        }
    }

    /**
     * The client each shop's name stands for among `$rows`, by that name: its S-UI name without the tail, the tailed one
     * first, then the newest (SuiName::rank()).
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private static function chosen(array $rows): array
    {
        $chosen = [];
        foreach ($rows as $row) {
            $name = SuiName::shop(Raw::string($row, 'name'));
            if ($name !== '' && Raw::int($row, 'id') > 0 && (!isset($chosen[$name]) || self::before($row, $chosen[$name], $name))) {
                $chosen[$name] = $row;
            }
        }

        return $chosen;
    }

    /**
     * The client of `$rows` the shop's `$name` stands for: its name with a tail, or as it is; the tailed one first, then
     * the newest.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    private static function of(array $rows, string $name): ?array
    {
        $found = null;
        foreach ($rows as $row) {
            if (SuiName::rank(Raw::string($row, 'name'), $name) > 0 && ($found === null || self::before($row, $found, $name))) {
                $found = $row;
            }
        }

        return $found;
    }

    /**
     * Whether `$row` is the client of `$rows` its shop's name stands for (of()): the one every call by that name reaches.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $row
     */
    private static function standsFor(array $rows, array $row): bool
    {
        $chosen = self::of($rows, SuiName::shop(Raw::string($row, 'name')));

        return $chosen !== null && Raw::int($chosen, 'id') === Raw::int($row, 'id');
    }

    /**
     * Whether `$row` stands for the shop's `$name` before `$other`: by its rank, then by the newer id.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $other
     */
    private static function before(array $row, array $other, string $name): bool
    {
        return [SuiName::rank(Raw::string($row, 'name'), $name), Raw::int($row, 'id')] > [SuiName::rank(Raw::string($other, 'name'), $name), Raw::int($other, 'id')];
    }

    /**
     * The row of `$rows` with this S-UI name, exactly.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    private static function named(array $rows, string $suiName): ?array
    {
        foreach ($rows as $row) {
            if (Raw::string($row, 'name') === $suiName) {
                return $row;
            }
        }

        return null;
    }

    private function missing(string $name): NotFoundException
    {
        return new NotFoundException("{$this->variant->name()} has no client \"{$name}\".");
    }

    /**
     * The contract's Expiry as S-UI's columns: a deadline as `expiry`; a term from the first connection as `delayStart`
     * with `resetDays` (rounded up to whole days) and no periodic reset; never as neither. A deadline or never leaves an
     * admin's periodic reset (`autoReset`) as it was.
     *
     * @return array{expiry: int, delayStart: bool, autoReset?: bool, resetDays?: int}
     */
    private static function term(Expiry $expiry): array
    {
        $pending = $expiry->pendingSeconds();
        if ($pending !== null) {
            return ['expiry' => 0, 'delayStart' => true, 'autoReset' => false, 'resetDays' => intdiv($pending + self::DAY - 1, self::DAY)];
        }

        return ['expiry' => $expiry->deadline()?->getTimestamp() ?? 0, 'delayStart' => false];
    }

    /**
     * S-UI's columns as the contract's Expiry: a deadline once `expiry` is set (S-UI's own, or the one its minute job set
     * at the first traffic); a term waiting while `delayStart` holds `resetDays` (DAYS_MOST at most) and no periodic
     * reset; else never.
     *
     * @param array<string, mixed> $row
     */
    private static function expiryOf(array $row): Expiry
    {
        $expiry = Raw::int($row, 'expiry');
        $days = min(Raw::int($row, 'resetDays'), self::DAYS_MOST);

        return match (true) {
            $expiry > 0 => Expiry::at(new \DateTimeImmutable('@' . $expiry)),
            Raw::bool($row, 'delayStart') && !Raw::bool($row, 'autoReset') && $days > 0 => Expiry::afterFirstUse($days * self::DAY),
            default => Expiry::never(),
        };
    }

    /**
     * The comment (which carries the Telegram id) as the client's description; nothing to say leaves the panel's alone.
     *
     * @return array{desc?: string}
     */
    private static function desc(ClientSpec $spec): array
    {
        $desc = $spec->comment ?? ($spec->telegramId !== null ? (string) $spec->telegramId : null);

        return $desc !== null ? ['desc' => $desc] : [];
    }

    /**
     * A row as the contract's client: the shop's `$name` for it (by default its S-UI name without the tail), its counters
     * of the current period, quota, term, and its link — its S-UI name under the subscription address.
     *
     * @param array<string, mixed> $row
     * @throws ProviderException
     */
    private function clientOf(array $row, ?bool $online, ?string $name = null): ClientInfo
    {
        $suiName = Raw::string($row, 'name');

        return new ClientInfo(
            name: $name ?? SuiName::shop($suiName),
            enabled: Raw::bool($row, 'enable'),
            uploadBytes: self::counter($row, 'up'),
            downloadBytes: self::counter($row, 'down'),
            totalBytes: Raw::int($row, 'volume'),
            expiry: self::expiryOf($row),
            subscriptionUrl: $this->subscriptionBase() . rawurlencode($suiName),
            online: $online,
            lastOnlineAt: Raw::seconds(Raw::int($row, 'onlineAt')),
        );
    }

    /**
     * A counter of the client's traffic, BYTES_MOST at most either way.
     *
     * @param array<string, mixed> $row
     */
    private static function counter(array $row, string $key): int
    {
        return max(-self::BYTES_MOST, min(Raw::int($row, $key), self::BYTES_MOST));
    }

    /**
     * What a client's S-UI name is appended to: the server's own prefix when it has one, else the address S-UI builds its
     * links on, from settings it names and reads as 3x-ui does (PanelSettings::subscriptionBase()).
     *
     * @throws ProviderException
     */
    private function subscriptionBase(): string
    {
        if ($this->connection->subscriptionUrl !== null) {
            return $this->connection->subscriptionUrl . '/';
        }
        if ($this->subscriptionBase === null) {
            $this->subscriptionBase = (new PanelSettings($this->settings()))->subscriptionBase((string) parse_url($this->connection->baseUrl, PHP_URL_HOST));
        }

        return $this->subscriptionBase;
    }

    /**
     * The panel's settings, read once. An answer without the subscription server's port is none of S-UI's: read all the
     * same, it would make a link that opens nothing.
     *
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function settings(): array
    {
        if ($this->settings === null) {
            $settings = Raw::objectOf($this->client->get('settings'));
            if (!array_key_exists('subPort', $settings)) {
                throw new UnexpectedResponseException(200, 'an answer without the settings asked for');
            }
            $this->settings = $settings;
        }

        return $this->settings;
    }

    /**
     * The folder a subscription link puts the name in — the last of the subscription address's path —, when ClientLink
     * keeps one so long; null otherwise (nothing to hold a link to).
     *
     * @throws ProviderException
     */
    private function subscriptionFolder(): ?string
    {
        $folders = array_values(array_filter(explode('/', (string) parse_url($this->subscriptionBase(), PHP_URL_PATH)), static fn(string $part): bool => $part !== ''));
        $folder = $folders === [] ? '' : rawurldecode($folders[count($folders) - 1]);

        return strlen($folder) >= ClientLink::MIN_LENGTH ? $folder : null;
    }
}
