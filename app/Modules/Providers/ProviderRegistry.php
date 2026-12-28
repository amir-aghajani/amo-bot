<?php

declare(strict_types=1);

namespace App\Modules\Providers;

use App\Core\Drivers\Registry;
use App\Core\Drivers\UnknownDriverException;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Contracts\ShapedPerServer;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\PanelBalances;
use App\Modules\Providers\Support\PanelHttp;

/**
 * The panel connectors by key (`servers.driver`; registered from `panel.drivers` in bootstrap/container.php), and the
 * client of each server's panel. A server's client is reused for KEEP_SECONDS while its connection stays the same, so
 * the session or token it signed in for, and the panel settings it read, serve the calls that follow — one sign-in per
 * process, not per call. A changed connection gets a fresh client at once, and a long-running process (bot:poll)
 * re-reads a panel's settings at least that often.
 */
final class ProviderRegistry
{
    /** How long a server's client is reused. */
    private const KEEP_SECONDS = 300;

    /** @var Registry<PanelDriver> */
    private Registry $drivers;

    /** @var array<int, array{connection: string, until: int, provider: ProviderInterface}> By server id */
    private array $connected = [];

    /**
     * What a server read from the database can do, by that very model and the attributes it was worked out from: a list
     * asks it of one server many times, and a «پنل سفارشی»'s is its whole recipe parsed. A model changed is asked again,
     * and one read anew — after its settings were saved, or by the next request — is another model.
     *
     * @var \WeakMap<Server, array{attributes: array<string, mixed>, capabilities: Capabilities}>
     */
    private \WeakMap $shaped;

    public function __construct(private readonly PanelHttp $http)
    {
        $this->drivers = new Registry([]);
        $this->shaped = new \WeakMap();
    }

    /**
     * Add a connector: each of the installation's as the registry is built, or a test's fake panel.
     *
     * @throws \LogicException for a key another connector has
     */
    public function register(PanelDriver $driver): void
    {
        $this->drivers = new Registry([...$this->drivers->all(), $driver]);
        $this->shaped = new \WeakMap();
    }

    /** Forget a connector and the clients made — a test's fake panel, removed before the next test. */
    public function unregister(string $driver): void
    {
        $this->drivers = new Registry(array_filter($this->drivers->all(), static fn(PanelDriver $registered): bool => $registered->key() !== $driver));
        $this->flush();
    }

    /** Forget every client kept, so the next call for a server builds one afresh (between tests), and what each can do. */
    public function flush(): void
    {
        $this->connected = [];
        $this->shaped = new \WeakMap();
    }

    public function has(string $driver): bool
    {
        return $this->drivers->has($driver);
    }

    /** @return list<PanelDriver> Every connector, in the order they were registered: the add-server picker's. */
    public function all(): array
    {
        return $this->drivers->all();
    }

    /** The connector of this key; null for one this installation does not have (a server left from another). */
    public function find(string $driver): ?PanelDriver
    {
        return $this->drivers->find($driver);
    }

    /** @throws UnknownDriverException for a key no connector has */
    public function label(string $driver): string
    {
        return $this->drivers->get($driver)->describe()->label;
    }

    /**
     * What a server's panel can do — its connector's, or for a connector shaped per server (ShapedPerServer) what that
     * server's settings say —, or what a connector's panels can do at most, given its key; nothing for a key no connector
     * is registered under (such a server is sold nowhere and offers nothing).
     */
    public function capabilities(Server|string $of): Capabilities
    {
        $driver = $this->drivers->find($of instanceof Server ? $of->driver : $of);
        if ($driver === null) {
            return new Capabilities();
        }

        if (!$of instanceof Server || !$driver instanceof ShapedPerServer) {
            return $driver->capabilities();
        }
        $attributes = $of->getAttributes();
        $kept = $this->shaped[$of] ?? null;
        if ($kept === null || $kept['attributes'] !== $attributes) {
            $kept = $this->shaped[$of] = ['attributes' => $attributes, 'capabilities' => $driver->capabilitiesOf($of)];
        }

        return $kept['capabilities'];
    }

    /**
     * Whether the server's panel sells fixed packages (Capabilities::$packages): plans pair with its packages, renewals
     * buy them again, and nothing that sets a service's traffic or end directly is offered on it.
     */
    public function sellsPackages(Server $server): bool
    {
        return $this->capabilities($server)->packages;
    }

    /**
     * Whether the server's panel holds a client to a traffic limit (Capabilities::$quota): where it does not, nothing that
     * would give a service a limit is sold, renewed, moved or added.
     */
    public function holdsQuota(Server $server): bool
    {
        return $this->capabilities($server)->quota;
    }

    /**
     * The client of the server's panel, reused while its connection is unchanged. A server not stored yet (a probe of the
     * form) gets one of its own.
     *
     * @throws UnknownDriverException for a key no connector has
     */
    public function forServer(Server $server): ProviderInterface
    {
        $driver = $this->drivers->get($server->driver);
        if (!$server->exists) {
            return $driver->connect($server, $this->http);
        }

        $connection = self::fingerprint($server);
        $now = now()->getTimestamp();
        $kept = $this->connected[$server->id] ?? null;
        if ($kept !== null && $kept['connection'] === $connection && $kept['until'] > $now) {
            return $kept['provider'];
        }

        $provider = $driver->connect($server, $this->http);
        $this->connected[$server->id] = ['connection' => $connection, 'until' => $now + self::KEEP_SECONDS, 'provider' => $provider];

        return $provider;
    }

    /**
     * Everything a client is built from: a change to any of it is another connection. The panel balance a sync keeps in
     * `meta` (PanelBalances) is what the panel said, not how to reach it: its every write would sign in again.
     */
    private static function fingerprint(Server $server): string
    {
        return hash('sha256', serialize([
            $server->driver,
            $server->base_url,
            $server->api_token,
            $server->username,
            $server->password,
            $server->totp_secret,
            array_diff_key($server->meta ?? [], [PanelBalances::META => true]),
            $server->proxy_enabled,
            $server->proxy_host,
            $server->proxy_port,
            $server->proxy_username,
            $server->proxy_password,
        ]));
    }
}
