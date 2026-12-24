<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\ThreeXui;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\ThreeXui\DTO\ClientPayload;
use App\Modules\Providers\Drivers\ThreeXui\DTO\ClientRecord;
use App\Modules\Providers\Drivers\ThreeXui\DTO\Inbound;
use App\Modules\Providers\Drivers\ThreeXui\DTO\PanelSettings;
use App\Modules\Providers\Drivers\ThreeXui\DTO\Traffic;
use App\Modules\Providers\Drivers\ThreeXui\Support\ExpiryTime;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\Raw;
use Ramsey\Uuid\Uuid;

/**
 * ProviderInterface for 3x-ui v3 panels: the client of one server's panel, built by ThreeXuiDriver::connect().
 *
 * Clients are the panel's first-class client rows (/panel/api/clients): one identity on any number of inbounds,
 * addressed by email (the contract's `name`). Inbound keys are the panel's inbound ids, as strings. The subscription
 * link is built the way the panel builds it, from its settings and the client's subscription id — or, behind a reverse
 * proxy its settings do not describe, from the server's own prefix (`meta.subscription_url`). A term from the first
 * connection is a negative `expiryTime` (Support\ExpiryTime).
 */
final class ThreeXuiProvider implements ProviderInterface
{
    /** The panel's settings, read once for the links this client builds (servesSubscriptions() reads them anew). */
    private ?PanelSettings $settings = null;

    public function __construct(
        private readonly ThreeXuiApi $api,
        private readonly PanelConnection $connection,
    ) {}

    public function testConnection(): void
    {
        $this->api->inboundOptions();
    }

    public function status(): PanelStatus
    {
        $status = $this->api->status();

        return new PanelStatus(
            cpuPercent: $status->cpu,
            memoryUsedBytes: $status->memUsed,
            memoryTotalBytes: $status->memTotal,
            diskUsedBytes: $status->diskUsed,
            diskTotalBytes: $status->diskTotal,
            coreState: match ($status->xrayState) {
                'running' => CoreState::Running,
                'stop', 'stopped' => CoreState::Stopped,
                'error' => CoreState::Error,
                default => CoreState::Unknown,
            },
            coreName: 'Xray',
            coreVersion: $status->xrayVersion,
            coreError: $status->xrayError,
            uptimeSeconds: $status->uptime,
            connections: $status->connections,
        );
    }

    public function listInbounds(): array
    {
        return array_map(static fn(Inbound $inbound): InboundInfo => new InboundInfo(
            key: (string) $inbound->id,
            tag: $inbound->tag,
            remark: $inbound->remark,
            enabled: $inbound->enable,
            protocol: $inbound->protocol,
            port: $inbound->port,
            network: $inbound->network,
            security: $inbound->security,
            clientCount: $inbound->clientCount,
        ), $this->api->inbounds());
    }

    /** Asked anew every time — the question is "right now" — and kept for the links that follow. */
    public function servesSubscriptions(): bool
    {
        $this->settings = $this->api->settings();

        return $this->settings->subscriptionsEnabled();
    }

    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        if ($inboundKeys === []) {
            throw new \InvalidArgumentException('A 3x-ui client lives on inbounds: pass at least one inbound key.');
        }

        // The subscription id is left blank: the panel mints one, and the read-back learns it.
        $payload = new ClientPayload(
            email: $spec->name,
            enable: $spec->enabled,
            totalBytes: $spec->totalBytes,
            expiryTime: ExpiryTime::of($spec->expiry),
            limitIp: $spec->ipLimit,
            tgId: $spec->telegramId ?? 0,
            comment: $spec->comment ?? '',
        );
        $this->api->addClient($payload, array_values(array_unique(array_map(intval(...), $inboundKeys))));

        return $this->readBack($spec->name, $payload);
    }

    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $existing = ProviderException::readBefore(fn(): ClientRecord => $this->existing($spec->name));

        // /update replaces the row, so it starts from what the panel has: the credentials, the subscription id and the
        // protocol's own fields (keys, addresses, flow) stay. The Telegram id is the owner's, none (0) for an owner
        // without Telegram, so 3x-ui's own bot never keeps telling a previous owner about the client.
        $this->api->updateClient($spec->name, ClientPayload::fromRecord($existing)->with([
            'enable' => $spec->enabled,
            'totalBytes' => $spec->totalBytes,
            'expiryTime' => ExpiryTime::of($spec->expiry),
            'limitIp' => $spec->ipLimit,
            'tgId' => $spec->telegramId ?? 0,
            'comment' => $spec->comment ?? $existing->comment,
        ]));

        return $this->readBack($spec->name);
    }

    /**
     * /update replaces the row, so the new secrets ride on a copy of the existing one: a new UUID where the client has
     * one (vless/vmess), a new password where it has one (trojan/shadowsocks: 32 random bytes in base64, also a valid
     * 2022 key; a cipher wanting 16 bytes makes the panel mint its own, which the read-back learns), a new hysteria auth,
     * and always a new subscription id. mtproto secrets and WireGuard keys are derived or paired on the panel and stay.
     */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        $existing = ProviderException::readBefore(fn(): ClientRecord => $this->existing($name));

        $changes = ['subId' => Uuid::uuid4()->toString()];
        if ($existing->uuid !== '') {
            $changes['id'] = Uuid::uuid4()->toString();
        }
        if ($existing->password !== '') {
            $changes['password'] = base64_encode(random_bytes(32));
        }
        if ($existing->auth !== '') {
            $changes['auth'] = bin2hex(random_bytes(16));
        }

        $this->api->updateClient($name, ClientPayload::fromRecord($existing)->with($changes));

        return $this->readBack($name);
    }

    public function setClientEnabled(string $name, bool $enabled): void
    {
        $this->api->setClientEnabled($name, $enabled);
    }

    public function deleteClient(string $name): void
    {
        $this->api->deleteClient($name);
    }

    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        $record = $this->api->client($name);
        if ($record === null) {
            return null;
        }

        return $this->clientOf($record, $presence ? in_array($name, $this->api->onlines(), true) : null);
    }

    /**
     * /clients/list: every row with its counters, and one read of the settings for all the links. The list has no pages:
     * one too large for the host's memory is left to be asked for client by client.
     */
    public function listClients(): array
    {
        try {
            $records = $this->api->clients();
        } catch (ResponseTooLargeException $e) {
            throw new UnsupportedOperationException("{$e->getMessage()} The 3x-ui panel's clients are read one by one.", 0, $e);
        }

        return array_map(fn(ClientRecord $record): ClientInfo => $this->clientOf($record, null), $records);
    }

    /**
     * /clients/list read once: the row whose subscription id the link carries, or one of whose secrets the config does. A
     * subscription id or password set to the client's own name is no secret — anyone who knows the name could send it —,
     * so it finds nothing.
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        foreach ($this->api->clients() as $record) {
            $secret = static fn(string $value): string => strcasecmp($value, $record->email) === 0 ? '' : $value;
            if ($link->hasToken($secret($record->subId)) || $link->hasCredential($record->uuid, $secret($record->password), $secret($record->auth))) {
                return $this->clientOf($record, null);
            }
        }

        return null;
    }

    public function resetClientTraffic(string $name): void
    {
        $this->api->resetClientTraffic($name);
    }

    /**
     * The client's row (/clients/get), then the config links its subscription serves, by its subscription id
     * (/clients/subLinks): what its link would give — the inbounds switched on and not left out of subscriptions, the
     * outside links an admin added; a subscription id several clients share gives them all, as their link does. A client
     * without a subscription id has the links of every inbound it is attached to (/clients/links), switched off ones too.
     * Both are read with the subscription server off, and for a client switched off (the shop asks for running services
     * only). Kept as the panel gives them, a remark's `?serverDescription=…` tail too. An inbound without an address of
     * its own (no listen address, external proxy or host) gets the host the shop reaches the panel by — one that is not
     * routable becomes the panel's public host when one is set, else a loopback one `localhost`, which ConfigLinks::clean()
     * drops —, so the panel's address should be one customers reach too.
     */
    public function configsOf(string $name): array
    {
        $record = $this->existing($name);

        return ConfigLinks::clean($record->subId !== '' ? $this->api->subLinks($record->subId) : $this->api->clientLinks($name));
    }

    /**
     * The client a write left, as the panel stored it (its secrets, subscription id and counters). A new client the panel
     * took but cannot show is answered as `$added` was sent, without a link (only the panel knows the one it minted), so
     * the caller does not sell it and takes it back. The write was done: a failure of this read is one after it
     * (ProviderException::afterWrite()).
     */
    private function readBack(string $name, ?ClientPayload $added = null): ClientInfo
    {
        try {
            $record = $added === null ? $this->existing($name) : ($this->api->client($name) ?? ClientRecord::fromArray($added->toArray() + ['traffic' => ['up' => 0, 'down' => 0]]));

            return $this->clientOf($record, null);
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /** @throws NotFoundException */
    private function existing(string $name): ClientRecord
    {
        return $this->api->client($name) ?? throw new NotFoundException("3x-ui has no client \"{$name}\".");
    }

    /** The row as the contract's client; its counters are on the row (a list's) or asked for (a single row's). */
    private function clientOf(ClientRecord $record, ?bool $online): ClientInfo
    {
        $traffic = $record->traffic ?? $this->api->traffic($record->email) ?? new Traffic(0, 0);

        return new ClientInfo(
            name: $record->email,
            enabled: $record->enable,
            uploadBytes: $traffic->up,
            downloadBytes: $traffic->down,
            totalBytes: $record->totalBytes,
            expiry: ExpiryTime::toExpiry($record->expiryTime),
            subscriptionUrl: $this->linkOf($record),
            online: $online,
            lastOnlineAt: Raw::millis($traffic->lastOnline),
            ipLimit: $record->limitIp,
        );
    }

    /** The link the panel serves for the client; none without a subscription id, or with the subscription server off. */
    private function linkOf(ClientRecord $record): ?string
    {
        if ($record->subId === '') {
            return null;
        }

        $this->settings ??= $this->api->settings();
        if (!$this->settings->subscriptionsEnabled()) {
            return null;
        }
        $base = $this->connection->subscriptionUrl !== null
            ? $this->connection->subscriptionUrl . '/'
            : $this->settings->subscriptionBase((string) parse_url($this->connection->baseUrl, PHP_URL_HOST));

        return $base . rawurlencode($record->subId);
    }
}
