<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\WgDashboard;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A WGDashboard as its v4.3.5 source answers (src/dashboard.py, src/modules), as far as the connector asks it: peers in
 * one list and restricted ones in another that most routes do not look at, jobs dropped by the panel, a clock that is
 * not UTC, a 500 page where its code did not foresee the call. So a change of several writes is tried on what it
 * leaves, not on answers put in a row. Its answers go by its rows as they are, but for a list it built wrong, which it
 * keeps as the panel keeps every one of its lists (buildsWrong()).
 *
 * It records every request. failing() makes the next request to a route fail — before the panel did it, or after it did
 * and its answer was lost.
 */
final class FakeDashboard
{
    public const KEY = 'kZ8vQ2mT5xR1nB7yL4cW9dF3gH6jP0sA_uE-iOaVtXk';

    /** @var array<string, array{Protocol: string, Status: bool, Info: array<string, mixed>}> */
    public array $configurations = ['wg0' => ['Protocol' => 'wg', 'Status' => true, 'Info' => ['Description' => '', 'OverridePeerSettings' => ['PeerRemoteEndpoint' => '']]]];

    /** @var array<string, array<string, array<string, mixed>>> Each configuration's peers that are in, by key */
    public array $peers = [];

    /** @var array<string, array<string, array<string, mixed>>> … and those shut out */
    public array $restricted = [];

    /** @var array<string, array<string, string|null>> The jobs that are to run, by their id */
    public array $jobs = [];

    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<Response> Each request's answer as it was sent; one that was lost is not among them. */
    public array $answers = [];

    public string $version = 'v4.3.5';

    public bool $takesKeys = true;

    /** How far the host's clock is ahead of UTC, in seconds. */
    public int $offset = 0;

    public string $endpoint = 'vpn.example.com';

    /**
     * The panel's settings for new peers, as its settings page keeps them.
     *
     * @var array<string, string>
     */
    public array $defaults = ['peer_global_dns' => '1.1.1.1', 'peer_endpoint_allowed_ip' => '0.0.0.0/0', 'peer_mtu' => '1420', 'peer_keep_alive' => '21'];

    /** How far the host's clock is ahead of the true time, in seconds, its answers' `Date` with it. */
    public int $wrongBy = 0;

    /**
     * Rows whose making broke off: in the panel's database, and in no list before its thread reads that again.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $unlisted = [];

    /**
     * The lists of peers that are in as the panel built them wrong, by configuration (buildsWrong()).
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $built = [];

    /**
     * Every id a job ever had: the panel keeps the row of one that is over, and its table takes no other by it.
     *
     * @var array<string, true>
     */
    private array $jobIds = [];

    /** Microseconds since the panel's thread read its peers (peerInformationBackgroundThread()). */
    private int $since = 0;

    /** Run before each request is answered: what happens on the panel meanwhile. @var (\Closure(self, string): void)|null */
    public ?\Closure $meanwhile = null;

    /** @var list<array{string, Response|\Throwable, bool}> */
    private array $failures = [];

    private int $made = 0;

    /** The `$nth` key a peer gets: 32 bytes in base64, with the characters an address must encode. */
    public static function peerKey(int $nth): string
    {
        return substr(strtr(base64_encode(hash('sha256', "peer {$nth}", true)), ['A' => '+', 'B' => '/']), 0, 43) . '=';
    }

    public function client(): Client
    {
        return new Client(['handler' => HandlerStack::create($this)]);
    }

    /** The next request to `$call` ("POST addPeers") fails so; `$done`: once the panel did it. */
    public function failing(string $call, Response|\Throwable $failure, bool $done = false): void
    {
        $this->failures[] = [$call, $failure, $done];
    }

    /** @return list<string> Requests made, in order, as "METHOD route" without /api, the configuration and the query. */
    public function calls(): array
    {
        return array_map(self::callOf(...), $this->requests);
    }

    /** @return list<string> Those that change something */
    public function writes(): array
    {
        return array_values(array_filter($this->calls(), static fn(string $call): bool => !str_starts_with($call, 'GET ')));
    }

    /** @return array<string, mixed> The JSON body of the last request to `$call` */
    public function sent(string $call): array
    {
        foreach (array_reverse($this->requests) as $request) {
            if (self::callOf($request) === $call) {
                return (array) json_decode((string) $request->getBody(), true);
            }
        }

        throw new \OutOfRangeException("No {$call} was sent.");
    }

    public function forget(): void
    {
        $this->requests = $this->answers = [];
    }

    /**
     * A peer put there by hand; its key.
     *
     * @param array<string, mixed> $peer
     */
    public function put(string $name, array $peer = [], string $configuration = 'wg0', bool $restricted = false): string
    {
        $id = self::peerKey(++$this->made);
        $row = $peer + self::row($id, $name, '10.8.0.' . ($this->made + 1) . '/32');
        $restricted ? $this->restricted[$configuration][$id] = $row : $this->peers[$configuration][$id] = $row;

        return $id;
    }

    /** @param array<string, string|null> $job */
    public function putJob(string $peer, array $job, string $configuration = 'wg0'): void
    {
        $job += ['JobID' => 'by-hand-' . count($this->jobs), 'Configuration' => $configuration, 'Peer' => $peer, 'Operator' => 'lgt', 'CreationDate' => '2026-01-01 00:00:00', 'ExpireDate' => null, 'Action' => 'restrict'];
        $this->jobs[(string) $job['JobID']] = $job;
    }

    /**
     * The panel builds the tunnel's list of peers that are in, each with its jobs, and it comes out as `$wrong` makes it
     * (getPeers(): cut short by an error of its database, or without the jobs another thread was reading just then). It
     * answers every read, and finds its peers, by that list (self.Peers) until it builds it anew: at a write on the
     * tunnel, or by its thread ten seconds on (pass()). A write of a job reads the jobs of that one peer again.
     *
     * @param \Closure(array<string, array<string, mixed>>): array<string, array<string, mixed>> $wrong
     */
    public function buildsWrong(\Closure $wrong, string $configuration = 'wg0'): void
    {
        $this->built[$configuration] = $wrong(array_map($this->shown(...), $this->peers[$configuration] ?? []));
    }

    /** The panel's thread over its jobs (PeerJobs.runJob()): a job that ran is dropped, the peer restricted. */
    public function runJobs(): void
    {
        foreach ($this->jobs as $id => $job) {
            $peer = $this->peers[(string) $job['Configuration']][(string) $job['Peer']] ?? null;
            if ($peer === null) {
                continue;
            }
            $passed = $job['Field'] === 'date'
                ? gmdate('Y-m-d H:i:s', now()->getTimestamp() + $this->wrongBy + $this->offset) > $job['Value']
                : $peer['total_data'] + $peer['cumu_data'] > (float) $job['Value'];
            if ($passed) {
                $this->shutOut((string) $job['Configuration'], (string) $job['Peer']);
                unset($this->jobs[$id]);
            }
        }
    }

    /** Time passes on the panel: every ten seconds its thread reads the peers of each tunnel that is up from its database. */
    public function pass(int $microseconds): void
    {
        $this->since += $microseconds;
        if ($this->since < 10_000_000) {
            return;
        }
        $this->since = 0;
        $this->built = array_filter($this->built, fn(string $configuration): bool => !$this->configurations[$configuration]['Status'], ARRAY_FILTER_USE_KEY);
        foreach ($this->unlisted as $configuration => $rows) {
            if ($this->configurations[$configuration]['Status']) {
                $this->peers[$configuration] = ($this->peers[$configuration] ?? []) + $rows;
                unset($this->unlisted[$configuration]);
            }
        }
    }

    /** What becomes of the jobs of peers that are shut out, half an hour later (PeerJobs.cleanJob()). */
    public function dropStaleJobs(): void
    {
        $this->jobs = array_filter($this->jobs, fn(array $job): bool => isset($this->peers[(string) $job['Configuration']][(string) $job['Peer']]));
    }

    /** Traffic of the one peer by that name, in GiB: sent by its customer, and got. */
    public function use(string $name, float $up, float $down): void
    {
        foreach (['peers', 'restricted'] as $list) {
            foreach ($this->{$list} as $configuration => $peers) {
                foreach ($peers as $id => $peer) {
                    if ($peer['name'] === $name) {
                        $this->{$list}[$configuration][$id] = ['total_receive' => $up, 'total_sent' => $down, 'total_data' => $up + $down] + $peer;
                    }
                }
            }
        }
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $this->requests[] = $request;
        $call = self::callOf($request);
        if ($this->meanwhile !== null) {
            ($this->meanwhile)($this, $call);
        }
        foreach ($this->failures as $i => [$on, $failure, $done]) {
            if ($on === $call) {
                unset($this->failures[$i]);
                if ($done) {
                    $known = $this->peers;
                    $this->answer($request);
                    if ($call === 'POST addPeers' && $failure instanceof Response && str_contains((string) $failure->getBody(), 'Internal server error')) {
                        // addPeers() stopped at its tunnel: the row is written, and its peers are not read again.
                        foreach ($this->peers as $configuration => $peers) {
                            $this->unlisted[$configuration] = array_diff_key($peers, $known[$configuration] ?? []);
                        }
                        $this->peers = array_map(fn(array $peers): array => array_diff_key($peers, ...array_values($this->unlisted)), $this->peers);
                    }
                }

                return $failure instanceof Response ? new FulfilledPromise($failure) : new RejectedPromise($failure);
            }
        }

        $date = gmdate('D, d M Y H:i:s \\G\\M\\T', now()->getTimestamp() + $this->wrongBy);

        return new FulfilledPromise($this->answers[] = $this->answer($request)->withHeader('Date', $date));
    }

    public static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    public static function said(string $message, int $status = 200): Response
    {
        return self::json($status, ['status' => false, 'message' => $message, 'data' => null]);
    }

    /** Flask's page for a fault of the panel's code. */
    public static function fault(): Response
    {
        return new Response(500, ['Content-Type' => 'text/html; charset=utf-8'], "<!doctype html>\n<html lang=en>\n<title>500 Internal Server Error</title>\n<h1>Internal Server Error</h1>\n<p>The server encountered an internal error and was unable to complete your request. Either the server is overloaded or there is an error in the application.</p>\n");
    }

    private function answer(RequestInterface $request): Response
    {
        $given = $request->getHeaderLine('wg-dashboard-apikey');
        $path = $request->getUri()->getPath();
        if ($given !== '' && $this->takesKeys && $given !== self::KEY) {
            return self::said('API Key does not exist', 401);
        }
        if (!$this->takesKeys && $path !== '/api/getDashboardVersion') {
            return self::said('Unauthorized access.', 401);
        }
        parse_str($request->getUri()->getQuery(), $query);
        $body = (array) json_decode((string) $request->getBody(), true);
        $parts = explode('/', substr($path, strlen('/api/')), 2);
        $of = rawurldecode($parts[1] ?? '');

        return match ("{$request->getMethod()} {$parts[0]}") {
            'GET getDashboardVersion' => self::ok($this->version),
            'GET getWireguardConfigurations' => self::ok(array_map($this->tunnel(...), array_keys($this->configurations))),
            'GET getWireguardConfigurationInfo' => $this->info(is_string($query['configurationName'] ?? null) ? $query['configurationName'] : ''),
            'GET getWireguardConfigurationRawFile' => $this->raw(is_string($query['configurationName'] ?? null) ? $query['configurationName'] : ''),
            'GET clients' => self::ok(array_map(static fn(array $tunnel): array => $tunnel, $this->namesByConfiguration())),
            'GET systemStatus' => self::ok(['CPU' => ['cpu_percent' => 12.5, 'cpu_percent_per_cpu' => [12.5]], 'Memory' => ['VirtualMemory' => ['total' => 8, 'available' => 6, 'percent' => 25.0], 'SwapMemory' => ['total' => 0, 'available' => 0, 'percent' => 0]], 'Disks' => [['total' => 5, 'used' => 1, 'free' => 4, 'percent' => 20.0, 'mountPoint' => '/boot'], ['total' => 100, 'used' => 30, 'free' => 70, 'percent' => 30.0, 'mountPoint' => '/']], 'NetworkInterfaces' => new \stdClass(), 'NetworkInterfacesPriority' => new \stdClass(), 'Processes' => ['cpu_top_10' => [], 'memory_top_10' => []]]),
            'GET getDashboardConfiguration' => self::ok(['Server' => ['version' => $this->version, 'app_port' => '10086'], 'Peers' => ['remote_endpoint' => $this->endpoint] + $this->defaults]),
            'GET downloadPeer' => $this->file($of, is_string($query['id'] ?? null) ? $query['id'] : ''),
            'POST addPeers' => $this->add($of, $body),
            'POST updatePeerSettings' => $this->change($of, $body),
            'POST resetPeerData' => $this->reset($of, $body),
            'POST restrictPeers' => $this->restrict($of, $body),
            'POST allowAccessPeers' => $this->allow($of, $body),
            'POST deletePeers' => $this->remove($of, $body),
            'POST PeerScheduleJob', 'PUT PeerScheduleJob' => $this->saveJob($body, $request->getMethod() === 'PUT'),
            'DELETE PeerScheduleJob' => $this->endJob($body),
            default => new Response(404, ['Content-Type' => 'text/html; charset=utf-8'], '<!doctype html><title>404 Not Found</title>'),
        };
    }

    private function info(string $configuration): Response
    {
        if (!isset($this->configurations[$configuration])) {
            return self::said('Please provide configuration name');
        }

        return self::ok([
            'configurationInfo' => $this->tunnel($configuration),
            'configurationPeers' => array_values($this->built[$configuration] ?? array_map($this->shown(...), $this->peers[$configuration] ?? [])),
            'configurationRestrictedPeers' => array_values(array_map($this->shown(...), $this->restricted[$configuration] ?? [])),
        ]);
    }

    /** The tunnel's own file, read from the disk at each call: `wg-quick save` writes it at every change of its peers. */
    private function raw(string $configuration): Response
    {
        if (!isset($this->configurations[$configuration])) {
            return self::said('Please provide a valid configuration name', 404);
        }
        $file = "[Interface]\nAddress = 10.8.0.1/24\nSaveConfig = true\nListenPort = 51820\nPrivateKey = dHVubmVs\n";
        foreach ($this->peers[$configuration] ?? [] as $id => $peer) {
            $file .= "\n[Peer]\nPublicKey = {$id}\nAllowedIPs = " . (is_string($peer['allowed_ip']) ? $peer['allowed_ip'] : '') . "\n";
        }

        return self::ok(['path' => "/etc/wireguard/{$configuration}.conf", 'content' => $file]);
    }

    /** Whether the panel finds the peer among those that are in (searchPeer()): in the list it keeps. */
    private function has(string $configuration, string $id): bool
    {
        return isset($this->peers[$configuration][$id], ($this->built[$configuration] ?? $this->peers[$configuration])[$id]);
    }

    /** What the panel shows of a peer's jobs once one of them was written: the jobs of that peer, read again. */
    private function rebuildJobs(string $configuration, string $id): void
    {
        if (isset($this->built[$configuration][$id])) {
            $this->built[$configuration][$id]['jobs'] = $this->jobsOf($id);
        }
    }

    /** @return list<array<string, string|null>> */
    private function jobsOf(string $id): array
    {
        return array_values(array_filter($this->jobs, static fn(array $job): bool => $job['Peer'] === $id));
    }

    /** @param array<mixed> $body */
    private function add(string $configuration, array $body): Response
    {
        if (!isset($this->configurations[$configuration])) {
            return self::said('Configuration does not exist');
        }
        $id = self::peerKey(++$this->made);
        unset($this->built[$configuration]);
        $this->peers[$configuration][$id] = ['notes' => $body['notes'] ?? '', 'DNS' => $this->defaults['peer_global_dns'], 'endpoint_allowed_ip' => $this->defaults['peer_endpoint_allowed_ip'], 'mtu' => ctype_digit($this->defaults['peer_mtu']) ? (int) $this->defaults['peer_mtu'] : 0] + self::row($id, is_string($body['name'] ?? null) ? $body['name'] : '', '10.8.0.' . ($this->made + 1) . '/32');

        return self::ok([$this->shown($this->peers[$configuration][$id])], '');
    }

    /** @param array<mixed> $body */
    private function change(string $configuration, array $body): Response
    {
        $id = is_string($body['id'] ?? null) ? $body['id'] : '';
        if (!$this->has($configuration, $id)) {
            return self::said('Peer does not exist');
        }
        unset($this->built[$configuration]);
        foreach (['name', 'private_key', 'DNS', 'allowed_ip', 'endpoint_allowed_ip', 'preshared_key', 'mtu', 'keepalive', 'notes'] as $field) {
            if (!array_key_exists($field, $body)) {
                return self::fault();
            }
        }
        // Peer.updatePeer(): its check of the DNS is of a pair, which is never false, so none is refused.
        if ($body['endpoint_allowed_ip'] === '') {
            return self::said('Endpoint Allowed IPs format is incorrect');
        }
        if (is_int($body['mtu']) && ($body['mtu'] < 0 || $body['mtu'] > 1460)) {
            return self::said('MTU format is not correct');
        }
        $this->peers[$configuration][$id] = $body + $this->peers[$configuration][$id];

        return self::ok(null);
    }

    /** @param array<mixed> $body */
    private function reset(string $configuration, array $body): Response
    {
        $id = is_string($body['id'] ?? null) ? $body['id'] : '';
        if (!$this->has($configuration, $id)) {
            return self::said('Configuration/Peer does not exist');
        }
        unset($this->built[$configuration]);
        $this->peers[$configuration][$id] = array_fill_keys(['total_receive', 'total_sent', 'total_data', 'cumu_receive', 'cumu_sent', 'cumu_data'], 0) + $this->peers[$configuration][$id];

        return self::ok(null);
    }

    /** @param array<mixed> $body */
    private function restrict(string $configuration, array $body): Response
    {
        $id = self::one($body);
        if (!$this->has($configuration, $id)) {
            return self::said('Restricted 0 peer(s) successfully. Failed to restrict 0 peer(s)');
        }
        $this->shutOut($configuration, $id);

        return self::ok(null, 'Restricted 1 peer(s)');
    }

    /** @param array<mixed> $body */
    private function allow(string $configuration, array $body): Response
    {
        $id = self::one($body);
        if (!isset($this->restricted[$configuration][$id])) {
            return self::said("Failed to allow access of peer {$id}");
        }
        $this->peers[$configuration][$id] = $this->restricted[$configuration][$id];
        unset($this->restricted[$configuration][$id], $this->built[$configuration]);

        return self::ok(null, 'Allow access successfully');
    }

    /** @param array<mixed> $body */
    private function remove(string $configuration, array $body): Response
    {
        $id = self::one($body);
        if (!$this->has($configuration, $id)) {
            return self::fault(); // `pf.jobs` of None
        }
        unset($this->peers[$configuration][$id], $this->built[$configuration]);
        $this->jobs = array_filter($this->jobs, static fn(array $job): bool => $job['Peer'] !== $id);

        return self::ok(null, 'Deleted 1 peer(s)');
    }

    /** @param array<mixed> $body */
    private function saveJob(array $body, bool $change): Response
    {
        $given = [];
        foreach (['JobID', 'Configuration', 'Peer', 'Field', 'Operator', 'Value', 'Action'] as $field) {
            $given[$field] = is_string($body[$field] ?? null) ? $body[$field] : throw new \LogicException("The job is without its {$field}.");
        }
        if (!$this->has($given['Configuration'], $given['Peer'])) {
            return self::said('Peer does not exist', 404);
        }
        $job = $this->jobs[$given['JobID']] ?? null;
        if ($change ? $job === null : $job !== null) {
            return $change ? self::said('Job does not exist', 404) : self::said('Job already exists', 409);
        }
        self::parse($given['Field'], $given['Value']);
        if (!$change && isset($this->jobIds[$given['JobID']])) {
            return self::said('(sqlite3.IntegrityError) UNIQUE constraint failed: PeerJobs.JobID');
        }
        $this->jobIds[$given['JobID']] = true;
        $this->jobs[$given['JobID']] = $given + ['CreationDate' => $job['CreationDate'] ?? gmdate('Y-m-d H:i:s', now()->getTimestamp() + $this->wrongBy + $this->offset + 1), 'ExpireDate' => null];
        $this->rebuildJobs($given['Configuration'], $given['Peer']);

        return self::ok([$this->jobs[$given['JobID']]]);
    }

    /** @param array<mixed> $body */
    private function endJob(array $body): Response
    {
        $id = is_string($body['JobID'] ?? null) ? $body['JobID'] : '';
        if (!isset($this->jobs[$id])) {
            return self::said('Job does not exist');
        }
        [$configuration, $peer] = [(string) $this->jobs[$id]['Configuration'], (string) $this->jobs[$id]['Peer']];
        unset($this->jobs[$id]);
        $this->rebuildJobs($configuration, $peer);

        return self::ok(null, 'Job deleted successfully');
    }

    /** Python's float() and strptime('%Y-%m-%d %H:%M:%S'), which throw out of the loop over every job on any other value. */
    private static function parse(string $field, string $value): void
    {
        $reads = $field === 'date'
            ? preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2}) ([01]?\d|2[0-3]):[0-5]?\d:[0-5]?\d$/D', $value, $date) === 1 && checkdate((int) $date[2], (int) $date[3], (int) $date[1])
            : preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/D', $value) === 1;
        if (!$reads) {
            throw new \LogicException("The job's value «{$value}» would stop every job of the panel.");
        }
    }

    private function file(string $configuration, string $id): Response
    {
        $peer = $this->peers[$configuration][$id] ?? null;
        if ($peer === null) {
            return self::said('Peer does not exist');
        }
        $key = is_string($peer['private_key']) && $peer['private_key'] !== '' ? "PrivateKey = {$peer['private_key']}\n" : '';
        $address = is_string($peer['allowed_ip']) ? $peer['allowed_ip'] : '';
        $file = "[Interface]\n{$key}Address = {$address}\nDNS = 1.1.1.1\n\n[Peer]\nPublicKey = c2VydmVy\nAllowedIPs = 0.0.0.0/0\nEndpoint = {$this->endpoint}:51820\n";

        return self::ok(['fileName' => $peer['name'], 'file' => $file] + ($this->configurations[$configuration]['Protocol'] === 'awg' ? ['amneziaVPN' => '{}'] : []));
    }

    private function shutOut(string $configuration, string $id): void
    {
        $this->restricted[$configuration][$id] = ['status' => 'stopped'] + $this->peers[$configuration][$id];
        unset($this->peers[$configuration][$id], $this->built[$configuration]);
    }

    /** @return array<string, mixed> */
    private function tunnel(string $name): array
    {
        return ['Name' => $name, 'PrivateKey' => 'dHVubmVs', 'PublicKey' => 'c2VydmVy', 'Address' => '10.8.0.1/24', 'ListenPort' => '51820', 'TotalPeers' => count($this->peers[$name] ?? []), 'ConnectedPeers' => count(array_filter($this->peers[$name] ?? [], static fn(array $peer): bool => $peer['status'] === 'running'))] + $this->configurations[$name];
    }

    /**
     * A peer as an answer has it: with its jobs, and its tunnel whole.
     *
     * @param array<string, mixed> $peer
     * @return array<string, mixed>
     */
    private function shown(array $peer): array
    {
        return $peer + ['jobs' => $this->jobsOf(is_string($peer['id']) ? $peer['id'] : ''), 'ShareLink' => [], 'configuration' => $this->tunnel((string) array_key_first($this->configurations))];
    }

    /** @return array<string, list<array{id: mixed, name: mixed}>> */
    private function namesByConfiguration(): array
    {
        $names = [];
        foreach (array_keys($this->configurations) as $name) {
            $names[$name] = array_values(array_map(static fn(array $peer): array => ['id' => $peer['id'], 'name' => $peer['name']], $this->peers[$name] ?? []));
        }

        return $names;
    }

    /** @return array<string, mixed> */
    private static function row(string $id, string $name, string $address): array
    {
        return ['id' => $id, 'private_key' => base64_encode(hash('sha256', $id, true)), 'DNS' => '1.1.1.1', 'endpoint_allowed_ip' => '0.0.0.0/0', 'name' => $name, 'total_receive' => 0, 'total_sent' => 0, 'total_data' => 0, 'endpoint' => 'N/A', 'status' => 'stopped', 'latest_handshake' => 'N/A', 'allowed_ip' => $address, 'cumu_receive' => 0, 'cumu_sent' => 0, 'cumu_data' => 0, 'mtu' => 1420, 'keepalive' => 21, 'notes' => '', 'remote_endpoint' => 'vpn.example.com', 'preshared_key' => ''];
    }

    /** @param array<mixed> $body */
    private static function one(array $body): string
    {
        $peers = $body['peers'] ?? null;

        return is_array($peers) && count($peers) === 1 && is_string($peers[0] ?? null) ? $peers[0] : throw new \LogicException('One peer at a time.');
    }

    private static function ok(mixed $data, ?string $message = null): Response
    {
        return self::json(200, ['status' => true, 'message' => $message, 'data' => $data]);
    }

    private static function callOf(RequestInterface $request): string
    {
        $parts = explode('/', substr($request->getUri()->getPath(), strlen('/api/')));

        return "{$request->getMethod()} {$parts[0]}";
    }
}
