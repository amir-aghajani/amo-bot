<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\VpnUi;

use App\Core\Scheduling\Budget;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\Support\PanelDescription;
use Tests\Support\PanelFailures;

/**
 * A VPN-UI panel that keeps what it is told, as the panel's own code does (web/controller/inbound.go,
 * web/service/{inbound,accountproject,xray}.go): accounts, their entry on each inbound, their counters — and, apart from
 * them, the clients in Xray's running process ($xray), which a write puts there or takes out on the one inbound it names
 * alone, and a restart only when the config is not the one Xray started with. So a flow of the shop's is judged by
 * whether its customer's client works where it was sold and nowhere else, not by the calls it made. Each answer is held to
 * the panel's description (described()).
 */
final class VpnUiPanel
{
    private const BASE = '/aX9k2m';

    /** The inbounds, by id: protocol, name, port, flow. */
    private const INBOUNDS = [
        1 => ['vless', 'VLESS Reality', 443, 'xtls-rprx-vision'],
        2 => ['trojan', 'Trojan WS', 8443, ''],
        3 => ['l2tp', 'L2TP', 1701, ''],
    ];

    /** A panel of Xray's inbounds alone, its first Shadowsocks 2022: a key each client has there and nowhere else. */
    public const SHADOWSOCKS_FIRST = [
        1 => ['shadowsocks', 'SS 2022', 8388, ''],
        2 => ['vless', 'VLESS Reality', 443, 'xtls-rprx-vision'],
        3 => ['trojan', 'Trojan WS', 8443, ''],
    ];

    private const CIPHER = '2022-blake3-aes-128-gcm';

    private const XRAY = ['vless', 'trojan', 'shadowsocks'];

    /** What each protocol knows a client by, and the account's column it is. */
    private const IDENTITY = ['vless' => ['id', 'uuid'], 'trojan' => ['password', 'password'], 'l2tp' => ['password', 'password'], 'shadowsocks' => ['email', 'email']];

    public string $version = '1.9.4';

    public bool $superAdmin = true;

    public bool $subscriptions = true;

    /** Whether its admin's two-factor login is on. */
    public bool $twoFactor = false;

    /** Whether it fails to make the account of a client's entry, or to copy a change of it: said in its log alone. */
    public bool $losesAccounts = false;

    /** @var array<string, array<string, mixed>> Each account's columns, by its name: `enable` its own switch, `on` that of its counters' row, which its first delete takes away */
    public array $accounts = [];

    /** @var array<int, array<string, true>> The accounts an admin switched off on one inbound alone */
    public array $offOn = [];

    /** @var array<int, array<string, array<string, mixed>>> Each account's entry on each inbound */
    public array $entries;

    /** @var array<int, array<string, array{string, string}>> The clients in Xray's process: each one's credential and flow */
    public array $xray;

    /** @var array<int, array<string, array{string, string}>> The config Xray last started with */
    private array $startedWith;

    /** Whether Xray runs: a restart whose start failed left it stopped, until the panel starts it for a reason of its own. */
    private bool $running = true;

    /** How many forced restarts to come stop Xray and fail to start it. */
    public int $failsToStart = 0;

    /** Seconds each call takes, by the clock a change is timed by (Budget::now()). */
    public float $takes = 0.0;

    /** How many times Xray was restarted: each cuts every customer of the panel. */
    public int $restarts = 0;

    /** @var list<string> Every call, "METHOD /path" under the base path */
    public array $calls = [];

    /** @var list<RequestInterface> */
    public array $requests = [];

    private int $sessions = 0;

    private bool $session = false;

    /** @var list<array{string, Response|\Throwable, bool, int}> What a call to a path is answered instead, whether the panel did it all the same, and how many such calls go first */
    private array $instead = [];

    /** @param array<int, array{string, string, int, string}> $inbounds */
    public function __construct(private readonly array $inbounds = self::INBOUNDS)
    {
        $this->entries = array_map(static fn(): array => [], $inbounds);
        $this->xray = $this->startedWith = array_map(static fn(): array => [], array_filter($inbounds, static fn(array $inbound): bool => in_array($inbound[0], self::XRAY, true)));
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $path = substr(rawurldecode($request->getUri()->getPath()), strlen(self::BASE));
        $this->calls[] = "{$request->getMethod()} {$path}";
        $this->requests[] = $request;
        if ($this->takes > 0.0) {
            Budget::setTestNow(Budget::now() + $this->takes);
        }
        foreach ($this->instead as $i => [$part, $answer, $done, $first]) {
            if (str_contains($path, $part) && $first > 0) {
                $this->instead[$i][3]--;
            } elseif (str_contains($path, $part)) {
                unset($this->instead[$i]);
                if ($done) {
                    self::described($request, $path, $this->answer($request, $path));
                }

                return $answer instanceof \Throwable ? new RejectedPromise($answer) : new FulfilledPromise($answer);
            }
        }

        return new FulfilledPromise(self::described($request, $path, $this->answer($request, $path)));
    }

    /** The next call to a path with `$part` in it is done, and its answer never comes. */
    public function loseTheAnswerTo(string $part): void
    {
        $this->instead[] = [$part, PanelFailures::curl(PanelFailures::TIMEOUT), true, 0];
    }

    /** The next call to a path with `$part` in it never reaches the panel, for cURL's `$reason`. */
    public function breakOff(string $part, string $reason): void
    {
        $this->instead[] = [$part, PanelFailures::curl($reason), false, 0];
    }

    /** The next call to a path with `$part` in it, or the one `$after` as many, is refused, and not done. */
    public function refuse(string $part, string $reason, int $after = 0): void
    {
        $this->instead[] = [$part, VpnUiAnswers::refused($reason), false, $after];
    }

    /** The session it gave last is one it knows no more (its minutes are up, the panel started again). */
    public function forgetTheSession(): void
    {
        $this->session = false;
    }

    /** Forget the calls so far. */
    public function reset(): void
    {
        $this->calls = $this->requests = [];
    }

    /** What the panel does by itself, every ten seconds, with an account past its traffic or its end: off, and out of Xray's process everywhere. */
    public function sweep(): void
    {
        foreach ($this->accounts as $name => $account) {
            if (isset($account['on']) && (($account['totalGB'] > 0 && $account['up'] + $account['down'] >= $account['totalGB']) || ($account['expiryTime'] > 0 && $account['expiryTime'] <= now()->getTimestampMs()))) {
                $this->accounts[$name]['on'] = false;
                foreach (array_keys($this->xray) as $id) {
                    unset($this->xray[$id][$name]);
                }
            }
        }
    }

    /**
     * On which inbounds the account's customer connects now with the config its subscription gives: Xray's by what its
     * process has, a VPN's by what its daemon asks the panel at each sign-in.
     *
     * @return list<int>
     */
    public function worksOn(string $name): array
    {
        $opens = $this->opens($this->configs($name));

        return array_values(array_filter(array_keys($this->inbounds), fn(int $id): bool => in_array($id, $opens, true)
            || (!in_array($this->inbounds[$id][0], self::XRAY, true) && ($this->entries[$id][$name]['enable'] ?? false) && ($this->accounts[$name]['on'] ?? true))));
    }

    /**
     * What the account's customer is given for each Xray inbound: a credential and a flow.
     *
     * @return array<int, array{string, string}>
     */
    public function configs(string $name): array
    {
        $configs = [];
        foreach (array_keys($this->xray) as $id) {
            if (isset($this->entries[$id][$name])) {
                $configs[$id] = self::live($this->inbounds[$id][0], $this->entries[$id][$name]);
            }
        }

        return $configs;
    }

    /**
     * The inbounds on which Xray's process lets `$configs` in, whatever the panel's pages say: what a customer kept.
     *
     * @param array<int, array{string, string}> $configs
     * @return list<int>
     */
    public function opens(array $configs): array
    {
        return array_keys(array_filter($configs, fn(array $config, int $id): bool => in_array($config, $this->xray[$id], true), ARRAY_FILTER_USE_BOTH));
    }

    /** An admin's switch of an account on one inbound (setMembershipEnable()). */
    public function switchOffOn(int $id, string $name): void
    {
        $this->offOn[$id][$name] = true;
        foreach ($this->project($name) as $touched) {
            $this->sync($touched, $name);
        }
        $this->restart();
    }

    /** An admin's switch of the whole account on the panel's page, which names one inbound. */
    public function switchOff(string $name, int $id): void
    {
        $this->write($id, $name, ['enable' => false] + $this->entries[$id][$name]);
    }

    /** Xray started by the panel, or its host, for a reason of its own: its watch of one that is down, say. */
    public function startXray(): void
    {
        $this->running = true;
        $this->startedWith = $this->xray = $this->config();
    }

    /**
     * The entry a write sent, by the place of its call.
     *
     * @return array<string, mixed>
     */
    public function sent(int $call): array
    {
        return VpnUiAnswers::sentEntry($this->requests[$call]);
    }

    /**
     * `$answer` when it is one the panel's description gives that call; a bare 404 is a route or a session it does not know.
     */
    public static function described(RequestInterface $request, string $path, Response $answer): Response
    {
        if ($answer->getStatusCode() === 200) {
            $api = PanelDescription::of('vpn-ui');
            [, $operation] = $api->operation($request->getMethod(), $path);
            $schema = $operation['responses']['200']['content']['application/json']['schema'] ?? null;
            $misfit = is_array($schema) ? $api->misfit(json_decode((string) $answer->getBody(), true), $schema, 'the answer') : 'not described';
            if ($misfit !== null) {
                throw new \LogicException("The panel does not answer {$request->getMethod()} {$path} so: {$misfit}");
            }
        }

        return $answer;
    }

    private function answer(RequestInterface $request, string $path): Response
    {
        if ($path === '/login') {
            return $this->signIn($request);
        }
        if (!$this->session || $request->getHeaderLine('Cookie') !== "vpn-ui=session-{$this->sessions}") {
            return str_starts_with($path, '/panel/api/') ? VpnUiAnswers::bare404() : new Response(401, ['Content-Type' => 'application/json'], '{"success":false,"msg":"Your session has expired, please log in again","obj":null}');
        }
        $inbounds = '/panel/api/inbounds/';

        return match (true) {
            $path === '/panel/admins/permissions' => $this->superAdmin ? VpnUiAnswers::permissions() : VpnUiAnswers::forbidden(),
            $path === '/panel/setting/defaultSettings' => VpnUiAnswers::settings($this->subscriptions, 'https://sub.vu.example/sub/'),
            $path === '/panel/api/server/checkUpdate' => VpnUiAnswers::version($this->version),
            $path === '/panel/api/server/status' => VpnUiAnswers::ok(['cpu' => 3.5, 'mem' => ['current' => 1, 'total' => 4], 'disk' => ['current' => 1, 'total' => 8], 'xray' => ['state' => 'running', 'errorMsg' => '', 'version' => '25.10.31'], 'uptime' => 9, 'tcpCount' => 1, 'udpCount' => 1]),
            $path === '/panel/api/server/restartXrayService' => $this->started(),
            $path === '/panel/api/clients/assignable' => VpnUiAnswers::ok(array_map($this->seat(...), array_keys($this->inbounds))),
            $path === '/panel/api/clients/list' => $this->listed($request),
            preg_match("~^{$inbounds}get/(\d+)\z~", $path, $at) === 1 => $this->inbound((int) $at[1]),
            $path === "{$inbounds}addClient" => $this->add($request),
            preg_match("~^{$inbounds}updateClient/([^/]+)\z~", $path, $at) === 1 => $this->update($request, $at[1]),
            preg_match("~^{$inbounds}(\d+)/delClientByEmail/([^/]+)\z~", $path, $at) === 1 => $this->delete((int) $at[1], $at[2]),
            preg_match("~^{$inbounds}updateClientTraffic/([^/]+)\z~", $path, $at) === 1 => $this->count($request, $at[1]),
            $path === "{$inbounds}bulkUpdateClients" => $this->disable($request),
            default => VpnUiAnswers::bare404(),
        };
    }

    private function signIn(RequestInterface $request): Response
    {
        $fields = VpnUiAnswers::form($request);
        if ($fields['password'] !== ['S3cret pass']) {
            return new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"msg":"Invalid username or password or two-factor code.","obj":null}');
        }
        if ($this->twoFactor && !isset($fields['twoFactorCode'])) {
            return new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"msg":"Enter the code from your authenticator app to finish signing in.","obj":{"twoFactorRequired":true}}');
        }
        $this->session = true;

        return VpnUiAnswers::signedIn('session-' . ++$this->sessions);
    }

    private function listed(RequestInterface $request): Response
    {
        parse_str($request->getUri()->getQuery(), $query);
        $needle = strtolower(is_string($query['search'] ?? null) ? $query['search'] : '');
        $rows = [];
        foreach ($this->accounts as $name => $account) {
            if ($needle === '' || str_contains(strtolower($name), $needle) || str_contains($account['subId'], $needle)) {
                $rows[] = ['id' => count($rows) + 1, 'enable' => $account['on'] ?? $account['enable'], 'memberships' => array_values(array_map(fn(int $id): array => ['clientId' => $this->entries[$id][$name][self::IDENTITY[$this->inbounds[$id][0]][0]]] + $this->seat($id), array_keys(array_filter($this->entries, static fn(array $entries): bool => isset($entries[$name])))))]
                    + array_diff_key($account, array_flip(['on', 'enable', 'uuid', 'password', 'auth', 'secret'])) + ['up' => 0, 'down' => 0];
            }
        }

        return VpnUiAnswers::listed(...$rows);
    }

    private function inbound(int $id): Response
    {
        [$protocol, $remark, $port, $flow] = $this->inbounds[$id];

        return VpnUiAnswers::ok(['id' => $id, 'protocol' => $protocol, 'remark' => $remark, 'port' => $port, 'enable' => true, 'tag' => "inbound-{$port}", 'streamSettings' => '{"network":"tcp","security":"reality"}', 'settings' => (string) json_encode(['clients' => array_values($this->entries[$id])] + ($flow !== '' ? ['flow' => $flow] : []) + ($protocol === 'shadowsocks' ? ['method' => self::CIPHER] : []))]);
    }

    /** AddInboundClient(), then ApplyMembershipsFrom(): the process is told of the inbound named, or restarted for a VPN's. */
    private function add(RequestInterface $request): Response
    {
        $form = VpnUiAnswers::form($request);
        $entry = VpnUiAnswers::sentEntry($request);
        $name = $entry['email'];
        if (array_filter($this->entries, static fn(array $entries): bool => isset($entries[$name])) !== []) {
            return VpnUiAnswers::refused("Duplicate email: \"{$name}\" is already used by another client. Emails must be unique across all inbounds.");
        }
        $id = (int) $form['id'][0];
        $this->entries[$id][$name] = $entry;
        $this->put($id, $name);
        if (!$this->losesAccounts) {
            $this->accounts[$name] = ['up' => 0, 'down' => 0, 'on' => $entry['enable'], 'uuid' => '', 'password' => '', 'auth' => '', 'secret' => '', 'speedLimitDown' => null, 'speedLimitUp' => null, 'ownedByReseller' => 0];
            $this->apply($id, $name, array_map(intval(...), $form['inboundIds']));
        }

        return VpnUiAnswers::ok();
    }

    private function update(RequestInterface $request, string $identity): Response
    {
        $id = (int) VpnUiAnswers::form($request)['id'][0];
        $key = self::IDENTITY[$this->inbounds[$id][0]][0];
        foreach ($this->entries[$id] as $name => $stored) {
            if ($stored[$key] === $identity) {
                $this->write($id, $name, VpnUiAnswers::sentEntry($request));

                return VpnUiAnswers::ok();
            }
        }

        return VpnUiAnswers::refused("empty client ID\n");
    }

    /**
     * UpdateInboundClient(), then ApplyMembershipsFrom(): out of the process if its entry said it was on, into it if it
     * does now.
     *
     * @param array<string, mixed> $entry
     */
    private function write(int $id, string $name, array $entry): void
    {
        $was = $this->entries[$id][$name]['enable'];
        $this->entries[$id][$name] = $entry;
        $this->counted($name, ['on' => $entry['enable']]);
        if ($was) {
            unset($this->xray[$id][$name]);
        }
        $exists = $entry['enable'] && isset($this->xray[$id][$name]);
        if (!$exists) {
            $this->put($id, $name);
        }
        if (!$this->losesAccounts) {
            $this->apply($id, $name);
        }
        if ($exists || !$this->running) {
            $this->restart(); // Xray refuses a client it has, or does not answer: the panel asks for a restart
        }
    }

    /**
     * A write of the account's counters' row, which changes nothing once that is gone.
     *
     * @param array<string, mixed> $columns
     */
    private function counted(string $name, array $columns): void
    {
        if (isset($this->accounts[$name]['on'])) {
            $this->accounts[$name] = $columns + $this->accounts[$name];
        }
    }

    /** DelInboundClientByEmail(): the first takes the counters with it, and its limits are held no more. */
    private function delete(int $id, string $name): Response
    {
        if (!isset($this->entries[$id][$name])) {
            return VpnUiAnswers::refused("client with email {$name} not found\n");
        }
        if ($this->entries[$id][$name]['enable']) {
            unset($this->xray[$id][$name]);
        }
        unset($this->entries[$id][$name], $this->accounts[$name]['on'], $this->accounts[$name]['up'], $this->accounts[$name]['down']);
        if (array_filter($this->entries, static fn(array $entries): bool => isset($entries[$name])) === []) {
            unset($this->accounts[$name]);
        }
        if (!$this->running) {
            $this->restart();
        }

        return VpnUiAnswers::ok();
    }

    private function count(RequestInterface $request, string $name): Response
    {
        $counters = json_decode((string) $request->getBody(), true);
        $this->counted($name, ['up' => $counters['upload'], 'down' => $counters['download']]);

        return VpnUiAnswers::ok();
    }

    /**
     * BulkUpdateClients(): the entries named alone, and no one out of Xray's process. One that says off already is passed
     * over, and its account's counters' row with it (applyBulkClientOp()).
     */
    private function disable(RequestInterface $request): Response
    {
        $data = json_decode(VpnUiAnswers::form($request)['data'][0], true);
        if ($data['op'] !== 'disable') {
            throw new \LogicException("The shop sends no {$data['op']}.");
        }
        foreach ($data['targets'] as ['inboundId' => $id, 'email' => $name]) {
            if ($this->entries[$id][$name]['enable']) {
                $this->entries[$id][$name]['enable'] = false;
                $this->counted($name, ['on' => false]);
            }
            $this->sync($id, $name);
        }
        $this->restart();

        return VpnUiAnswers::ok(['applied' => count($data['targets']), 'skipped' => 0]);
    }

    /** RestartXray(true): Xray stopped, then started from what the database says, whatever its config was. */
    private function started(): Response
    {
        if ($this->failsToStart > 0) {
            $this->failsToStart--;
            $this->running = false;
            $this->xray = array_map(static fn(): array => [], $this->xray);

            return VpnUiAnswers::refused('xray did not start');
        }
        $this->restarts++;
        $this->startXray();

        return VpnUiAnswers::ok(msg: 'Xray service has been restarted');
    }

    /**
     * ApplyMembershipsFrom(): the entry just written lifted onto its account, that copied onto the account's inbounds, and
     * each it changed lifted again. A VPN's among them asks for a restart of Xray.
     *
     * @param list<int> $joins
     */
    private function apply(int $id, string $name, array $joins = []): void
    {
        $this->sync($id, $name);
        foreach ($joins as $other) {
            $this->entries[$other][$name] ??= [];
        }
        $touched = $this->project($name);
        foreach ($touched as $other) {
            $this->sync($other, $name);
        }
        if (array_filter([$id, ...$touched], fn(int $on): bool => !in_array($this->inbounds[$on][0], self::XRAY, true)) !== []) {
            $this->restart();
        }
    }

    /**
     * SyncInboundAccounts(): what is the account's in its entry on one inbound lifted onto it, the credentials it carries
     * for other protocols too — but not an "off" that is that inbound's alone.
     */
    private function sync(int $id, string $name): void
    {
        $entry = $this->entries[$id][$name];
        [$key, $column] = self::IDENTITY[$this->inbounds[$id][0]];
        $enable = isset($this->offOn[$id][$name]) ? $this->accounts[$name]['enable'] : $entry['enable'];
        $this->accounts[$name] = [$column => $entry[$key], 'enable' => $enable]
            + array_intersect_key($entry, array_flip(['email', 'subId', 'totalGB', 'expiryTime', 'reset', 'limitIp', 'tgId', 'comment', 'userLimitOverride']))
            + array_filter(array_intersect_key($entry, ['uuid' => 1, 'auth' => 1, 'secret' => 1] + ($this->inbounds[$id][0] !== 'shadowsocks' ? ['password' => 1] : []))) + $this->accounts[$name];
    }

    /**
     * ProjectAccount(): the account copied onto its entry on every inbound it is on.
     *
     * @return list<int> The inbounds whose entry that changed
     */
    private function project(string $name): array
    {
        $account = $this->accounts[$name];
        $own = array_intersect_key($account, array_flip(['email', 'subId', 'totalGB', 'expiryTime', 'reset', 'limitIp', 'tgId', 'comment', 'userLimitOverride']));
        $touched = [];
        foreach ($this->entries as $id => $entries) {
            if (isset($entries[$name])) {
                [$protocol, , , $flow] = $this->inbounds[$id];
                [$key, $column] = self::IDENTITY[$protocol];
                $entry = [$key => $account[$column], 'enable' => $account['enable'] && !isset($this->offOn[$id][$name])] + $own + ($flow !== '' ? ['flow' => $flow] : []) + ($protocol === 'l2tp' ? ['id' => $name] : []) + $entries[$name] + ($protocol === 'shadowsocks' ? ['password' => base64_encode(random_bytes(16))] : []);
                if ($entry['userLimitOverride'] === null) {
                    unset($entry['userLimitOverride']); // renderClientEntry(): none is no key
                }
                if ($entry != $entries[$name]) {
                    $this->entries[$id][$name] = $entry;
                    $touched[] = $id;
                }
            }
        }

        return $touched;
    }

    /** The client into Xray's process, on that inbound alone and as its entry was sent. */
    private function put(int $id, string $name): void
    {
        $entry = $this->entries[$id][$name];
        if ($this->running && isset($this->xray[$id]) && $entry['enable']) {
            $this->xray[$id][$name] = self::live($this->inbounds[$id][0], $entry);
        }
    }

    /** RestartXray(false), which a write asks for: passed over when the config is the one Xray started with. */
    private function restart(): void
    {
        if (!$this->running || $this->config() != $this->startedWith) {
            $this->restarts++;
            $this->startXray();
        }
    }

    /** @return array<int, array<string, array{string, string}>> The clients GetXrayConfig() gives Xray */
    private function config(): array
    {
        $config = [];
        foreach (array_keys($this->xray) as $id) {
            $config[$id] = [];
            foreach ($this->entries[$id] as $name => $entry) {
                if ($entry['enable'] && ($this->accounts[$name]['on'] ?? true)) {
                    $config[$id][$name] = self::live($this->inbounds[$id][0], $entry);
                }
            }
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{string, string}
     */
    private static function live(string $protocol, array $entry): array
    {
        return [(string) $entry[$protocol === 'shadowsocks' ? 'password' : self::IDENTITY[$protocol][0]], (string) ($entry['flow'] ?? '')];
    }

    /** @return array<string, mixed> */
    private function seat(int $id): array
    {
        [$protocol, $remark, $port] = $this->inbounds[$id];

        return ['inboundId' => $id, 'protocol' => $protocol, 'remark' => $remark, 'port' => $port, 'enable' => true, 'slot' => null, 'clientId' => ''] + ($protocol === 'shadowsocks' ? ['method' => self::CIPHER] : []);
    }
}
