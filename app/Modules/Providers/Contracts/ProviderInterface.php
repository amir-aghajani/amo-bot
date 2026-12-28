<?php

declare(strict_types=1);

namespace App\Modules\Providers\Contracts;

use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;

/**
 * What every panel connector's client offers the rest of the shop — panel-agnostic on purpose. One instance talks to one
 * server's panel: its connector builds it (PanelDriver::connect()) and ProviderRegistry::forServer() reuses it a while,
 * so a session or token it signed in for serves the calls that follow.
 *
 * Clients are addressed by their panel-wide name (ClientSpec::$name; what the panel takes as one is
 * Capabilities::$names), inbounds by the opaque key the connector reports (InboundInfo::$key). The customer gets what
 * the server delivers (Server::delivery()): the subscription link the panel serves for the client
 * (ClientInfo::$subscriptionUrl), its config links as the panel gives them (configsOf()), or both — the shop makes
 * up no config of its own: X-Panel's `ssh://` links, whose parts alone its API gives, are written as its own page does.
 *
 * Every method throws a ProviderException (or a subclass) on failure; a missing client is a NotFoundException where a
 * return value cannot say so. Whatever a panel cannot answer is a null on the DTO, or UnsupportedOperationException. A
 * write that answers with the client as the panel has it afterwards (createClient(), updateClient(),
 * rotateClientCredentials()) and fails once the panel took it — the read of the client after it — throws a failure
 * marked so (ProviderException::afterWrite()): the caller asks the panel how it stands.
 */
interface ProviderInterface
{
    /**
     * Verify credentials and reachability.
     *
     * @throws ProviderException
     */
    public function testConnection(): void;

    /**
     * Host health for the servers screen.
     *
     * @throws UnsupportedOperationException when the panel reports no host statistics
     * @throws ProviderException
     */
    public function status(): PanelStatus;

    /**
     * Empty for a driver without inbounds (PanelDriver::capabilities()).
     *
     * @return list<InboundInfo>
     * @throws ProviderException
     */
    public function listInbounds(): array;

    /**
     * Whether the panel hands out subscription links right now; a server delivering the link cannot be sold without them.
     *
     * @throws ProviderException
     */
    public function servesSubscriptions(): bool;

    /**
     * Create a client attached to the given inbounds — every key at once, so the customer's one link carries them all —,
     * switched on or off as `$spec->enabled` says. Empty only for a driver without inbounds. Returns the client as the
     * panel has it.
     *
     * @param list<string> $inboundKeys
     * @throws ProviderException
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo;

    /**
     * Replace the limits and expiry of the client `$spec->name`, switched on or off as `$spec->enabled` says; the panel
     * keeps its credentials. Returns the client as the panel has it afterwards, its counters included.
     *
     * @throws NotFoundException
     * @throws ProviderException
     */
    public function updateClient(ClientSpec $spec): ClientInfo;

    /**
     * Give the client fresh credentials and a fresh subscription link, so every link and config handed out so far stops
     * working; limits, expiry, counters and attachments stay. Returns the client as the panel has it afterwards.
     *
     * @throws UnsupportedOperationException when the panel cannot (PanelDriver::capabilities())
     * @throws NotFoundException
     * @throws ProviderException
     */
    public function rotateClientCredentials(string $name): ClientInfo;

    /**
     * Switch the client off or back on (a client is made and updated as its spec says).
     *
     * @throws NotFoundException
     * @throws ProviderException
     */
    public function setClientEnabled(string $name, bool $enabled): void;

    /**
     * Take the client off the panel.
     *
     * @throws NotFoundException when the panel has no such client (gone already — callers treat it as done)
     * @throws ProviderException
     */
    public function deleteClient(string $name): void;

    /**
     * The client with its live counters, or null when the panel no longer has it. Whether it is connected right now
     * (ClientInfo::$online) is answered only when asked for (`$presence`: the customer's own screen) — a panel may need
     * another call for it.
     *
     * @throws ProviderException
     */
    public function findClient(string $name, bool $presence = false): ?ClientInfo;

    /**
     * Every client on the panel as findClient() answers it, without presence: the sync's one read per server instead of
     * one per service.
     *
     * @return list<ClientInfo>
     * @throws UnsupportedOperationException when the panel cannot list its clients at once (the sync then asks for each)
     * @throws ProviderException
     */
    public function listClients(): array;

    /**
     * The client a link the panel gave out is for — its subscription link, or one of its configs — as findClient()
     * answers it; null when none of the panel's clients has it. What a customer claims a service by (ServiceClaims).
     *
     * @throws ProviderException
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo;

    /**
     * Set the client's counters to zero.
     *
     * @throws ProviderException
     */
    public function resetClientTraffic(string $name): void;

    /**
     * The client's config links as its panel gives them now — one per inbound or host it has —, cleaned
     * (Support\ConfigLinks::clean()), or the line of a config that is a file (Support\ConfigFile: wg-easy's,
     * WGDashboard's): what a server delivering configs hands the customer. They are read through the panel's admin API,
     * or where that has none by a route of the user's beside it (Hiddify's, Marzneshin's; a custom panel's is its
     * recipe's) — never the address the customer's own app reads. A panel draws random parts (Reality's server name and
     * short id, host pools, the order) on every read, so two reads need not match: never compare whole links. Empty when
     * the panel gives none.
     *
     * @return list<string>
     * @throws UnsupportedOperationException when the connector cannot (Capabilities::$configs false)
     * @throws NotFoundException when the panel has no such client
     * @throws ProviderException
     */
    public function configsOf(string $name): array;
}
