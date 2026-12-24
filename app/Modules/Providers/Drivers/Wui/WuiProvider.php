<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Wui;

use App\Core\Scheduling\Budget;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;
use App\Modules\Providers\Support\UserPages;

/**
 * ProviderInterface for W-UI panels (WuiClient::FLOOR and later), on WuiClient — the client of one server's panel,
 * built by WuiDriver::connect().
 *
 * W-UI sells access to tunnels: WireGuard, AmneziaWG, OpenVPN, L2TP, PPTP, IKEv2, OpenConnect, and Xray's and
 * sing-box's protocols. The shop's inbounds are its tunnels («Interfaces»), each keyed by its id; a customer (the
 * contract's client) is put on several at once under one quota, one term and one link, with a file on each for every
 * one of its users.
 *
 * **A name is not unique there**, nor is a customer addressed by it: the panel's routes take its id. So each call looks
 * the name up in the panel's search (named()), matched whole here; a new customer is refused by the shop itself where
 * the name is there, and two by one name are a failure, never a guess.
 *
 * The term is a deadline, or the panel's «On hold»: whole days (WuiDriver's `wholeDayTerms`) counted from the first
 * connection, the customer able to connect meanwhile. The panel lets a plan wait once only: one whose clock has started
 * (`activatedAt`) takes its next term as a deadline (term()).
 *
 * ClientSpec::$ipLimit is the customer's `deviceLimit`: its users, each with a file of its own, 0 being one file
 * without a limit. The panel holds a file to one device at a time on every tunnel but its own Xray, sing-box and MASQUE
 * ones, where the number of files is all that is held to. It makes the files that are missing and drops the newest
 * beyond the number each time it is sent the limit, so an update sends it only where it changes.
 *
 * The subscription link is a prefix the panel's settings shape and the customer's `subId`, which every answer about it
 * carries: the prefix is read once, from one customer's link (link()).
 *
 * What a name was found to be is remembered for this client's life (named()): the calls of one change ask for the
 * customer by its id, and a customer just made is never looked for by its name again.
 */
final class WuiProvider implements ProviderInterface
{
    private const CLIENTS = '/api/clients';

    /** The most customers the panel answers at once; asked for more, it answers 25. */
    private const PAGE_SIZE = 200;

    /**
     * The most pages one listing reads (50,000 customers), so a misbehaving panel cannot keep a sync paging forever.
     */
    private const MAX_PAGES = 250;

    /** The longest note the panel takes. */
    private const NOTE_MAX = 512;

    private const DAY = 86400;

    /** The longest plan the panel takes, in days (its maxPlanDays): a longer wait than that is no number of its own. */
    private const MOST_DAYS = 36000;

    /** How recent a file's last handshake must be to count its customer online: the panel's own default. */
    private const ONLINE_WINDOW_SECONDS = 180;

    /** How far ahead a new customer's deadline is put when it has passed: the panel makes none already ended. */
    private const SOONEST_SECONDS = 120;

    /** How long the panel's word that it serves links is good for: the names one sale tries, no longer. */
    private const SERVED_SECONDS = 60;

    /**
     * How long after a customer brought in from a node is switched off its node may not have heard of it: a sync round
     * (20 seconds) and the most one takes (30).
     */
    private const NODE_HEARS_SECONDS = 50;

    /**
     * How far ahead of the shop's clock a panel's may be, where only the two can be compared: a moment that far to come
     * is one that is just past.
     */
    private const CLOCK_AHEAD_SECONDS = 3600;

    /**
     * The most of its timeouts one call to a panel may last: how long the shop holds a service for one
     * (ProvisioningService::holdSeconds()).
     */
    private const TIMEOUTS_A_CALL = 8;

    /** @var array{enabled: bool, prefix: string}|null Whether the panel serves its links, and what stands before a customer's token (link()). */
    private ?array $links = null;

    /** Until when the panel's last word that its links are served is good, in unix seconds. */
    private int $servedUntil = 0;

    /** @var array<int|string, int> The id of each customer found or made, by its name */
    private array $ids = [];

    public function __construct(
        private readonly WuiClient $client,
        private readonly PanelConnection $connection,
    ) {}

    /**
     * What the panel supports, which a stranger may read and only W-UI answers so; then a customer, which a token not
     * taken, an operator paused and an admin kept from the customers' page are refused; then the version, which only a
     * caller the panel let in is told. No token is read-only, so one that lists customers makes them.
     */
    public function testConnection(): void
    {
        $meta = $this->client->get('/api/meta');
        if (!is_array($meta['protocols'] ?? null) || !array_key_exists('enforcementActive', $meta) || !array_key_exists('defaultLocale', $meta)) {
            throw new UnexpectedResponseException(200, 'an answer that is not W-UI\'s', hint: WuiClient::HINT_NOT_API);
        }
        PanelHttp::rows($this->client->get(self::CLIENTS, ['page' => 1, 'perPage' => 1]), 'items');

        $version = Raw::string($meta, 'version');
        if (preg_match('/^v?(\d+\.\d+\.\d+)/', $version, $number) !== 1 || version_compare($number[1], WuiClient::FLOOR, '<')) {
            throw WuiApiException::tooOld($version, WuiClient::FLOOR);
        }
    }

    /**
     * The host's vitals, for the owner's token alone. W-UI has no one core: what stands for it is the panel itself, in
     * error when the kernel is not holding customers to their traffic (`enforcementActive`).
     */
    public function status(): PanelStatus
    {
        if ($this->client->isOperators()) {
            throw new UnsupportedOperationException('W-UI tells the host\'s statistics to its owner\'s token alone.');
        }
        $overview = $this->client->get('/api/overview/full');
        $system = Raw::nullableArray($overview, 'system');
        $panel = Raw::nullableArray($overview, 'panel');
        if ($system === null || $panel === null) {
            throw new UnexpectedResponseException(200, 'an answer without the host\'s readings', hint: WuiClient::HINT_NOT_API);
        }
        $memory = Raw::array($system, 'memory');
        $disk = Raw::array($system, 'disk');

        return new PanelStatus(
            cpuPercent: Raw::float(Raw::array($system, 'cpu'), 'percent'),
            memoryUsedBytes: Raw::int($memory, 'used'),
            memoryTotalBytes: Raw::int($memory, 'total'),
            diskUsedBytes: Raw::int($disk, 'used'),
            diskTotalBytes: Raw::int($disk, 'total'),
            coreState: Raw::bool($panel, 'enforcementActive') ? CoreState::Running : CoreState::Error,
            coreName: 'W-UI',
            coreVersion: Raw::string($panel, 'version'),
            coreError: Raw::string($panel, 'enforcementMessage'),
            uptimeSeconds: Raw::int(Raw::array($system, 'host'), 'uptimeSec'),
            connections: Raw::int(Raw::array($system, 'network'), 'tcpConns'),
        );
    }

    /**
     * Every tunnel a customer can be put on, its own and its nodes'. An operator's token is told less of each (no port
     * of a node, no load), and an admin who sees every customer is listed tunnels it may not sell: the list of what an
     * operator sells on (GET /api/operator/servers) narrows it, and counts its own customers. An inbound of a 3x-ui
     * node that takes no customers of W-UI's, or is gone from that node, is left out.
     */
    public function listInbounds(): array
    {
        $sold = $this->client->isOperators() ? array_column(self::listed($this->client->get('/api/operator/servers')), null, 'id') : null;

        $inbounds = [];
        foreach (self::listed($this->client->get('/api/interfaces')) as $tunnel) {
            $id = Raw::int($tunnel, 'id');
            $name = Raw::string($tunnel, 'name');
            $remote = Raw::nullableArray($tunnel, 'xui');
            $onRemote = Raw::string($tunnel, 'protocol') === 'xray' && $remote !== null;
            if ($id <= 0 || $name === '' || ($sold !== null && !isset($sold[$id])) || ($onRemote && (!Raw::bool($remote, 'customers') || Raw::bool($remote, 'gone')))) {
                continue;
            }
            $node = Raw::string($tunnel, 'nodeName');
            $stream = $onRemote ? $remote : Raw::array($tunnel, 'xray');
            $port = Raw::int($tunnel, 'listenPort');
            $inbounds[] = new InboundInfo(
                key: (string) $id,
                tag: $name,
                remark: $node !== '' && !Raw::bool($tunnel, 'nodeLocal') ? "{$name} ({$node})" : $name,
                enabled: Raw::bool($tunnel, 'enabled', true) && !Raw::bool($tunnel, 'overCapacity') && !Raw::bool($tunnel, 'expired') && (!$onRemote || Raw::bool($remote, 'enabled', true)),
                protocol: self::protocolOf($tunnel),
                port: $port > 0 ? $port : null,
                network: self::word($stream, $onRemote ? 'network' : 'transport'),
                security: self::word($stream, 'security'),
                clientCount: Raw::int($sold[$id] ?? $tunnel, 'clients'),
            );
        }

        return $inbounds;
    }

    /**
     * The panel's subscription service, off on a new panel. Its settings are the owner's to read; an operator is told
     * of it beside a customer's link, so one without a customer yet is taken to have it: its first sale says otherwise.
     * A yes is kept a moment (SERVED_SECONDS); a no never, so a service switched on is seen at once.
     */
    public function servesSubscriptions(): bool
    {
        if (now()->getTimestamp() < $this->servedUntil) {
            return true;
        }
        if ($this->client->isOperators()) {
            $first = PanelHttp::rows($this->client->get(self::CLIENTS, ['page' => 1, 'perPage' => 1]), 'items')[0] ?? null;
            $serves = $first === null || self::enabled($this->client->get(self::path($first) . '/subscription'));
        } else {
            $serves = self::enabled($this->client->get('/api/subscription'));
        }
        if ($serves) {
            $this->servedUntil = now()->getTimestamp() + self::SERVED_SECONDS;
            // Read while the service was off, the links are read again.
            $this->links = ($this->links['enabled'] ?? false) ? $this->links : null;
        }

        return $serves;
    }

    /**
     * The name looked up — one customer by it or several, it is taken —, then one POST. The panel makes it in one
     * transaction, on or off as asked, or not at all; it makes none already ended, so a deadline gone by is put just
     * ahead. The answer is held to the limits sent: one made with others is less than its buyer paid for, and is taken
     * back (cutShort()). The name is then looked up once more, as two sales of it at once both find it free: the
     * customer made first keeps it (alone()).
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        $tunnels = [];
        foreach (array_unique($inboundKeys) as $key) {
            $tunnels[] = filter_var($key, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: throw new \InvalidArgumentException("A W-UI tunnel's key is its id, not \"{$key}\".");
        }
        if ($tunnels === []) {
            throw new \InvalidArgumentException('A W-UI customer is put on tunnels: pass at least one tunnel\'s id.');
        }
        if (ProviderException::readBefore(fn(): array => $this->byName($spec->name)) !== []) {
            throw WuiApiException::taken($spec->name);
        }

        $limits = [
            'quotaBytes' => max(0, $spec->totalBytes),
            'deviceLimit' => max(0, $spec->ipLimit),
        ] + self::term($spec->expiry, soonest: now()->getTimestamp() + self::SOONEST_SECONDS);
        $customer = self::written($this->client->post(self::CLIENTS, [
            'name' => $spec->name,
            'interfaceIds' => $tunnels,
            'resetCycle' => 'none',
            'enabled' => $spec->enabled,
        ] + $limits + self::note($spec) + ($spec->telegramId !== null ? ['telegramId' => $spec->telegramId] : [])), $spec->name);
        if (!self::keeps($customer, $limits)) {
            throw $this->cutShort($customer);
        }
        $this->alone($customer, $spec->name);
        $this->ids[$spec->name] = self::idOf($customer);

        return $this->after($customer);
    }

    /**
     * The customer read, then one PATCH: its quota, term, switch, note and — where they change — its users and Telegram
     * id; never its name, tunnels, link or speed. The traffic is the term's alone, so a reset on a schedule is taken
     * off. The answer is held to the limits sent: other ones are a failure after the write.
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $before = $this->before($spec->name);
        $devices = max(0, $spec->ipLimit);
        $limits = ['quotaBytes' => max(0, $spec->totalBytes)]
            + ($devices !== Raw::int($before, 'deviceLimit') ? ['deviceLimit' => $devices] : [])
            + self::term($spec->expiry, $before);
        $path = self::path($before);
        $telegram = $spec->telegramId ?? 0;
        $customer = self::written($this->client->patch($path, $limits + ['resetCycle' => 'none'] + self::switched($spec, $before, $limits) + self::note($spec)
            + ($telegram !== Raw::int($before, 'telegramId') ? ['telegramId' => $telegram] : [])), $spec->name);
        if (!self::keeps($customer, $limits)) {
            throw WuiApiException::notKept('PATCH', $path)->afterWrite();
        }

        return $this->after($customer);
    }

    /**
     * New keys and a new link, in one change of the panel's («New keys and link»): a WireGuard file's keys, the
     * password of one that signs in. It leaves working the files of the protocols it has no new keys for — Xray's,
     * sing-box's and MASQUE's, it counts them out without a word —, the certificate of an IKEv2 file, which signs in
     * without the password, and each user's own link, which one user alone may have been given too. So those are seen
     * to next: where there is such a file (madeAnew()), every user's files are made anew (replaceFiles()), its own
     * link going with the old; else each user's link is renewed. Until that is done the change is there in part
     * (ProviderException::inPart()) — after a first step whose answer was lost too: the new link found on the panel is
     * no word on the rest.
     *
     * A customer with a file brought in from a node is refused before anything is sent: what it holds there W-UI
     * neither renews nor removes (WuiApiException::broughtIn()). What the link begins with, and what the tunnels speak,
     * is read first, so nothing is left to read once the change is made: but for its link and keys, the customer is as
     * it was read.
     */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        $stops = Budget::now() + $this->connection->timeout * (self::TIMEOUTS_A_CALL - 1);
        $before = $this->before($name);
        if (self::isBroughtIn($before)) {
            throw WuiApiException::broughtIn($name);
        }
        ProviderException::readBefore(fn(): ?string => $this->link($before));
        $path = self::path($before);
        $files = self::files($before);
        $anew = ProviderException::readBefore(fn(): bool => $this->madeAnew(array_merge(...array_values($files))));
        // A customer left without a file (its tunnel deleted) has a link alone, which the panel renews by another route.
        try {
            $answer = $files === [] ? $this->client->post("{$path}/subscription/rotate") : $this->client->post("{$path}/rotate-keys", ['subToken' => true]);
            $token = Raw::string($answer, 'token');
            if ($token === '') {
                throw (new UnexpectedResponseException(200, 'an answer without the new link', hint: WuiClient::HINT_NOT_API))->afterWrite();
            }
        } catch (ProviderException $e) {
            throw $files !== [] && ($e->mayHaveBeenDone() || ($e instanceof WuiApiException && $e->saysNoToken())) ? $e->inPart() : $e;
        }

        try {
            if ($anew) {
                $this->replaceFiles($path, $files, Raw::int($before, 'deviceLimit'), $stops);
            } else {
                foreach (array_keys(array_values($files)) as $user) {
                    self::inTime($stops);
                    $this->client->post(sprintf('%s/subscription/users/%d/rotate', $path, $user + 1));
                }
            }
        } catch (ProviderException $e) {
            throw $e->inPart();
        }

        return $this->after(['subId' => $token] + $before);
    }

    /**
     * The customer read, then switched — once it is not as asked already. One that ended is on: its numbers say it
     * ended.
     */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $before = $this->before($name);
        if (self::isOn($before) === $enabled) {
            return;
        }

        $this->client->patch(self::path($before), ['status' => $enabled ? 'active' : 'disabled']);
    }

    /**
     * The customer read, then deleted with its files; the addresses go back to their tunnels.
     *
     * One with a file brought in from a node is not deleted while it is served there: W-UI took its limits off on the
     * node and never removes it there, so deleted here it would work on for nothing, for good. It is switched off, and
     * the delete fails as not done yet — `afterWrite()`: the shop reads the customer, finds it there and off, and keeps
     * the service to delete later. Switched off, it is deleted once its node has had the time to hear of it
     * (nodesHeard()).
     */
    public function deleteClient(string $name): void
    {
        $before = $this->before($name);
        $path = self::path($before);
        if (self::isBroughtIn($before)) {
            if (Raw::string($before, 'status') === 'active') {
                $this->client->patch($path, ['status' => 'disabled']);

                throw WuiApiException::notYetDeleted($path)->afterWrite();
            }
            if (!ProviderException::readBefore(fn(): bool => $this->nodesHeard($before))) {
                throw WuiApiException::notYetDeleted($path);
            }
        }

        $this->client->delete($path);
        unset($this->ids[$name]);
    }

    /** Presence comes with the customer (online()). */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        $customer = $this->named($name);

        return $customer === null ? null : $this->clientOf($customer, $presence ? self::online($customer) : null);
    }

    /**
     * Every customer the token reaches (customers()); an operator's own are all it has any call to ask about, another's
     * being not found to it. Those that share a name are left out: the sync then asks for the name on its own, and is
     * told what is wrong (named()).
     */
    public function listClients(): array
    {
        $clients = $shared = [];
        foreach ($this->customers() as $customer) {
            $name = Raw::string($customer, 'name');
            if (isset($clients[$name])) {
                $shared[$name] = true;
            }
            $clients[$name] = $this->clientOf($customer, null);
        }

        return array_values(array_diff_key($clients, $shared));
    }

    /**
     * A subscription link by its token, the customer's `subId`, matched against every customer: the panel's search does
     * not look at it. An operator may type that id: one that is only the customer's name is no secret — anyone who
     * knows the name could send it —, and claims nothing. A config claims nothing: the panel lists no file's keys, only
     * a sign-in's name; nor does the link of one user of a plan for several, which no list shows.
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        if ($link->tokens === []) {
            return null;
        }
        foreach ($this->customers() as $customer) {
            $token = Raw::string($customer, 'subId');
            if ($link->hasToken($token) && strcasecmp($token, Raw::string($customer, 'name')) !== 0) {
                return $this->clientOf($customer, null);
            }
        }

        return null;
    }

    /**
     * The customer read, then its usage set to zero — once it has used any: to an operator whose users are counted by
     * the sale, a reset is a sale. The panel starts one out of traffic again by itself, and leaves one switched off so.
     */
    public function resetClientTraffic(string $name): void
    {
        $before = $this->before($name);
        if (Raw::int($before, 'usedBytes') === 0 && Raw::string($before, 'status') !== 'exhausted') {
            return;
        }

        self::written($this->client->post(self::path($before) . '/reset'), $name);
    }

    /**
     * The customer read, then the links the panel makes of its files, as a proxy app gets them — by the panel's own
     * route, never the customer's link. Only a WireGuard file (`wireguard://`) and Xray's have a link; AmneziaWG,
     * OpenVPN, L2TP, PPTP, IKEv2, OpenConnect and sing-box's protocols have none in it: the panel says so of a customer
     * with nothing else, and it has no config here.
     *
     * An inbound of a 3x-ui or Pasarguard node has its link from that node, at its next sync round: a customer just
     * made with nothing else has none to render, which the panel answers with a fault of its own — said here for what
     * it is.
     */
    public function configsOf(string $name): array
    {
        $customer = $this->named($name) ?? throw self::missing($name);
        try {
            return ConfigLinks::fromBody($this->client->links(self::path($customer) . '/configs', ['format' => 'links']));
        } catch (WuiApiException $e) {
            if ($e->saysNoLinks()) {
                return [];
            }

            throw $e->httpStatus === 500 ? WuiApiException::noConfigYet($e) : $e;
        }
    }

    /**
     * The customer `$name`, or null when the panel has none the token reaches: by its id once that is known, and by the
     * name again where the panel has no such customer any more, or has it by another name.
     *
     * @return array<string, mixed>|null
     * @throws WuiApiException when two have the name
     * @throws ProviderException
     */
    private function named(string $name): ?array
    {
        if (isset($this->ids[$name])) {
            try {
                $customer = $this->client->get(self::CLIENTS . '/' . $this->ids[$name]);
                self::idOf($customer);
                if (Raw::string($customer, 'name') === $name) {
                    return $customer;
                }
            } catch (NotFoundException) {
                // Deleted since, or handed to another operator: the search says.
            }
            unset($this->ids[$name]);
        }

        $found = $this->byName($name);
        if (count($found) > 1) {
            throw WuiApiException::twoByName();
        }
        if ($found !== []) {
            $this->ids[$name] = self::idOf($found[0]);
        }

        return $found[0] ?? null;
    }

    /**
     * Every customer by that name, the oldest first: the panel's search looks for the words anywhere in a name or a
     * note, whatever their case, so every match is read and held to the name asked.
     *
     * @return list<array<string, mixed>>
     * @throws ProviderException
     */
    private function byName(string $name): array
    {
        $found = [];
        foreach ($this->customers(['search' => $name]) as $customer) {
            if (Raw::string($customer, 'name') === $name) {
                $found[] = $customer;
            }
        }

        return $found;
    }

    /**
     * Whether the name of a customer just made is its alone, or was another's first: a sale of the same name at the
     * same moment found it free as this one did. The one with the lower id keeps it; the other takes its own back, by
     * its id, and its name is taken. One it cannot take back, or a look that fails, leaves it there: a failure after
     * the write.
     *
     * @param array<string, mixed> $customer
     * @throws ProviderException
     */
    private function alone(array $customer, string $name): void
    {
        $id = self::idOf($customer);
        try {
            $first = array_filter($this->byName($name), static fn(array $other): bool => self::idOf($other) < $id) === [];
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
        if ($first) {
            return;
        }

        try {
            $this->client->delete(self::path($customer));
        } catch (ProviderException) {
            throw WuiApiException::twoByName()->afterWrite();
        }

        throw WuiApiException::taken($name);
    }

    /**
     * The customer `$name`, read before a write on it: a failure of the read sent no write.
     *
     * @return array<string, mixed>
     * @throws NotFoundException when the panel has none
     * @throws ProviderException
     */
    private function before(string $name): array
    {
        return ProviderException::readBefore(fn(): array => $this->named($name) ?? throw self::missing($name));
    }

    private static function missing(string $name): NotFoundException
    {
        return new NotFoundException("W-UI has no customer \"{$name}\".");
    }

    /**
     * Every customer the panel lists for `$filter`, page by page (UserPages), oldest first, so one made meanwhile moves
     * no other across pages. UserPages counts them by a name, which here may be shared: each goes by its id.
     *
     * @param array<string, string> $filter
     * @return \Generator<int, array<string, mixed>>
     * @throws UnsupportedOperationException past MAX_PAGES
     * @throws ProviderException
     */
    private function customers(array $filter = []): \Generator
    {
        return UserPages::each('W-UI', self::PAGE_SIZE, self::MAX_PAGES, function (int $offset, int $size) use ($filter): array {
            $answer = $this->client->get(self::CLIENTS, $filter + ['page' => intdiv($offset, $size) + 1, 'perPage' => $size, 'sort' => 'oldest']);
            $users = array_map(static fn(array $customer): array => ['username' => '#' . self::idOf($customer)] + $customer, PanelHttp::rows($answer, 'items'));

            return ['users' => $users] + (array_key_exists('total', $answer) ? ['total' => $answer['total']] : []);
        });
    }

    /**
     * The customer a write answered with, held to its name; an answer without it is a failure after the write.
     *
     * @param array<mixed> $answer
     * @return array<string, mixed>
     * @throws UnexpectedResponseException
     */
    private static function written(array $answer, string $name): array
    {
        if (Raw::int($answer, 'id') > 0 && Raw::string($answer, 'name') === $name) {
            return $answer;
        }

        throw (new UnexpectedResponseException(200, 'an answer without the customer written', hint: WuiClient::HINT_NOT_API))->afterWrite();
    }

    /**
     * A customer's id, which every route about it takes; an object without one is no customer.
     *
     * @param array<string, mixed> $customer
     * @throws UnexpectedResponseException
     */
    private static function idOf(array $customer): int
    {
        $id = Raw::int($customer, 'id');

        return $id > 0 ? $id : throw new UnexpectedResponseException(200, 'a customer without its id', hint: WuiClient::HINT_NOT_API);
    }

    /**
     * @param array<string, mixed> $customer
     * @throws UnexpectedResponseException
     */
    private static function path(array $customer): string
    {
        return self::CLIENTS . '/' . self::idOf($customer);
    }

    /**
     * The term as the panel takes it. One from the first connection waits there in whole days, rounded up — but for a
     * customer whose clock has started once (`$before`'s `activatedAt`), which the panel makes wait no more, without a
     * word: it gets a deadline those days from now. `$soonest` is the earliest deadline sent, for a new customer.
     *
     * @param array<string, mixed>|null $before The customer to change; null for a new one
     * @return array{startOnFirstUse: bool, durationDays?: int, expiresAt?: string|null}
     */
    private static function term(Expiry $expiry, ?array $before = null, int $soonest = 0): array
    {
        $pending = $expiry->pendingSeconds();
        $days = $pending !== null ? intdiv($pending + self::DAY - 1, self::DAY) : 0;
        if ($days > 0 && Raw::moment($before['activatedAt'] ?? null) === null) {
            return ['startOnFirstUse' => true, 'durationDays' => $days];
        }
        $deadline = $days > 0 ? now()->getTimestamp() + $days * self::DAY : $expiry->deadline()?->getTimestamp();

        return ['startOnFirstUse' => false, 'expiresAt' => $deadline !== null ? gmdate('Y-m-d\TH:i:s\Z', max($deadline, $soonest)) : null];
    }

    /**
     * The switch an update sends: off as asked; on where the customer was off, or its new limits let it run again — the
     * panel itself does not start one out of traffic that is given no limit. One still ended by them is left for the
     * panel to say so: sent on, it would run until its next review.
     *
     * @param array<string, mixed> $before
     * @param array{quotaBytes: int, expiresAt?: string|null} $limits
     * @return array{status?: string}
     */
    private static function switched(ClientSpec $spec, array $before, array $limits): array
    {
        if (!$spec->enabled) {
            return ['status' => 'disabled'];
        }
        $quota = $limits['quotaBytes'];
        $ends = Raw::moment($limits['expiresAt'] ?? null);
        $runs = ($quota === 0 || $quota > Raw::int($before, 'usedBytes')) && ($ends === null || $ends->getTimestamp() > now()->getTimestamp());

        return $runs || !self::isOn($before) ? ['status' => 'active'] : [];
    }

    /**
     * Whether the customer a write answered with has the limits sent. The hours an owner may have added to a plan still
     * waiting stay on it, less than a day of them: the API sets a wait's days alone.
     *
     * @param array<string, mixed> $customer
     * @param array{quotaBytes: int, deviceLimit?: int, startOnFirstUse: bool, durationDays?: int, expiresAt?: string|null} $limits
     */
    private static function keeps(array $customer, array $limits): bool
    {
        $waits = isset($limits['durationDays'])
            ? self::isWaiting($customer) && Raw::int($customer, 'durationDays') === $limits['durationDays']
            : !self::isWaiting($customer) && Raw::moment($customer['expiresAt'] ?? null)?->getTimestamp() === Raw::moment($limits['expiresAt'] ?? null)?->getTimestamp();

        return $waits && Raw::int($customer, 'quotaBytes') === $limits['quotaBytes']
            && (!isset($limits['deviceLimit']) || Raw::int($customer, 'deviceLimit') === $limits['deviceLimit']);
    }

    /**
     * The refusal of a customer just made with other limits than were sent, once it is deleted again: nothing of it is
     * left. One the panel will not delete is there still, a failure after the write.
     *
     * @param array<string, mixed> $customer
     */
    private function cutShort(array $customer): WuiApiException
    {
        try {
            $this->client->delete(self::path($customer));
        } catch (ProviderException) {
            return WuiApiException::notKept('POST', self::CLIENTS)->afterWrite();
        }

        return WuiApiException::notKept('POST', self::CLIENTS, deleted: true)->beforeWrite();
    }

    /**
     * The shop's comment as the customer's note, cut to what the panel takes; without one, the panel's is left alone.
     *
     * @return array{note?: string}
     */
    private static function note(ClientSpec $spec): array
    {
        return $spec->comment !== null ? ['note' => mb_substr($spec->comment, 0, self::NOTE_MAX)] : [];
    }

    /**
     * The customer's files by user, the oldest user first: a user is a file name, with a file on each tunnel — how the
     * panel numbers them.
     *
     * @param array<string, mixed> $customer
     * @return array<string, list<array<string, mixed>>>
     */
    private static function files(array $customer): array
    {
        $accounts = Raw::objectsOf($customer['accounts'] ?? null);
        usort($accounts, static fn(array $a, array $b): int => Raw::int($a, 'id') <=> Raw::int($b, 'id'));
        $files = [];
        foreach ($accounts as $account) {
            // With its mark in front, a name in digits alone stays a string as an array's key.
            $files['@' . strtolower(trim(Raw::string($account, 'deviceName')))][] = $account;
        }

        return $files;
    }

    /**
     * Whether the files must be made anew, as the panel's new keys leave one of them working. They renew a WireGuard
     * file (one with a public key), and the password of one that signs in with a username — but on an IKEv2 tunnel,
     * whose device may sign in with a certificate and no password: W-UI makes that one anew for another username alone,
     * which new keys never give. A file does not say what it speaks, so the tunnels are read (GET /api/interfaces)
     * where one is no WireGuard file.
     *
     * A new file goes on every tunnel the customer is on, and the panel refuses it for one tunnel it cannot go on —
     * after the new keys and link are made. So that is refused here, before anything is sent: a tunnel this token is
     * not given (an admin who sees every customer is listed those too: soldOn()), and a node's inbound that is gone
     * from there or takes no customers. A reseller, or an admin narrowed to its own, is not told those last two: there
     * the panel's refusal still comes after its new link, the change there in part.
     *
     * @param list<array<string, mixed>> $files
     * @throws WuiApiException when they must be and cannot
     * @throws ProviderException
     */
    private function madeAnew(array $files): bool
    {
        $others = array_filter($files, static fn(array $file): bool => Raw::string($file, 'publicKey') === '');
        if ($others === []) {
            return false;
        }
        $tunnels = array_column(self::listed($this->client->get('/api/interfaces')), null, 'id');
        $anew = false;
        foreach ($others as $file) {
            $tunnel = $tunnels[Raw::int($file, 'interfaceId')] ?? throw WuiApiException::tunnelTakenBack();
            $anew = $anew || Raw::string($file, 'username') === '' || Raw::string($tunnel, 'protocol') === 'ikev2';
        }
        if (!$anew) {
            return false;
        }

        $sold = $this->soldOn($tunnels);
        foreach ($files as $file) {
            $tunnel = $sold[Raw::int($file, 'interfaceId')] ?? throw WuiApiException::tunnelTakenBack();
            $remote = Raw::string($tunnel, 'protocol') === 'xray' ? Raw::nullableArray($tunnel, 'xui') : null;
            if ($remote !== null && (Raw::bool($remote, 'gone') || !Raw::bool($remote, 'customers'))) {
                throw WuiApiException::inboundClosed();
            }
        }

        return true;
    }

    /**
     * Those of the listed tunnels the token may put a customer on. The panel lists the owner every one, and an operator
     * its own alone — but an admin who sees every customer all of them, told in full (their node's name too): what it
     * sells on is then asked for.
     *
     * @param array<array<string, mixed>> $tunnels By their id
     * @return array<array<string, mixed>>
     * @throws ProviderException
     */
    private function soldOn(array $tunnels): array
    {
        if (!$this->client->isOperators() || array_filter($tunnels, static fn(array $tunnel): bool => Raw::string($tunnel, 'nodeName') !== '') === []) {
            return $tunnels;
        }

        return array_intersect_key($tunnels, array_column(self::listed($this->client->get('/api/operator/servers')), null, 'id'));
    }

    /**
     * Each user's files made anew on every tunnel, under a name no other has — which is a new username, and so a new
     * certificate, on a tunnel that signs in with one —, then its old ones deleted, which ends their connections: one
     * user at a time, so the customer never holds many more than its own. A user's own link goes with its last file. No
     * more users are made than the plan has (`$most`; 0: no limit): a user beyond them, which an earlier try stopped
     * half way leaves, is deleted alone.
     *
     * @param array<string, list<array<string, mixed>>> $files
     * @param float $stops When the time of this call is up (inTime())
     * @throws ProviderException
     */
    private function replaceFiles(string $path, array $files, int $most, float $stops): void
    {
        $number = count($files);
        $left = $most > 0 ? min($most, $number) : $number;
        foreach ($files as $old) {
            if ($left-- > 0) {
                do {
                    $name = 'user-' . ++$number;
                } while (isset($files["@{$name}"]));
                self::inTime($stops);
                $this->client->post("{$path}/devices", ['name' => $name]);
            }
            foreach ($old as $file) {
                self::inTime($stops);
                $this->client->delete('/api/devices/' . Raw::int($file, 'id'));
            }
        }
    }

    /**
     * No request is begun that could outlast the shop's hold on the service: a plan of many users takes many, each
     * quick on a panel that is well; on one that answers slowly the change stops, there in part.
     *
     * @throws WuiApiException
     */
    private static function inTime(float $stops): void
    {
        if (Budget::now() > $stops) {
            throw WuiApiException::tooSlow();
        }
    }

    /**
     * Whether one of the customer's files is a user W-UI found on a 3x-ui or Pasarguard node and brought in (`adopted`,
     * its name there): switched on and off there, never made again nor removed.
     *
     * @param array<string, mixed> $customer
     */
    private static function isBroughtIn(array $customer): bool
    {
        return array_filter(Raw::objectsOf($customer['accounts'] ?? null), static fn(array $file): bool => Raw::string($file, 'adopted') !== '') !== [];
    }

    /**
     * Whether every node that holds a brought-in file of the customer's has had the time to hear that it is switched
     * off (NODE_HEARS_SECONDS after the customer last changed). By the owner's token it is read off the nodes: one
     * switched on in the panel, that answered it last (`reachable`; a tunnel's `nodeUp` is what a node switched off
     * since said last) and that long after the change (`lastSeenAt`) — both moments by the panel's own clock. The API
     * does not say when a node was last told, so one just back may not have been yet. An operator's token may not ask:
     * there the wait is by the shop's clock, a panel's up to CLOCK_AHEAD_SECONDS ahead of it.
     *
     * @param array<string, mixed> $customer
     * @throws ProviderException
     */
    private function nodesHeard(array $customer): bool
    {
        $changed = Raw::moment($customer['updatedAt'] ?? null)?->getTimestamp() ?? 0;
        if ($this->client->isOperators()) {
            $since = now()->getTimestamp() - $changed;

            return $since <= -self::CLOCK_AHEAD_SECONDS || $since >= self::NODE_HEARS_SECONDS;
        }
        $heard = [];
        foreach (self::listed($this->client->get('/api/nodes')) as $node) {
            $seen = Raw::moment($node['lastSeenAt'] ?? null)?->getTimestamp();
            $heard[Raw::int($node, 'id')] = Raw::bool($node, 'enabled') && Raw::bool($node, 'reachable') && $seen !== null && $seen >= $changed + self::NODE_HEARS_SECONDS;
        }
        foreach (Raw::objectsOf($customer['accounts'] ?? null) as $file) {
            if (Raw::string($file, 'adopted') !== '' && !($heard[Raw::int($file, 'nodeId')] ?? false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The customer a write answered with, as the contract's: its link's prefix, when not known yet, is read after the
     * write.
     *
     * @param array<string, mixed> $customer
     * @throws ProviderException
     */
    private function after(array $customer): ClientInfo
    {
        try {
            return $this->clientOf($customer, null);
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /**
     * @param array<string, mixed> $customer
     * @throws ProviderException
     */
    private function clientOf(array $customer, ?bool $online): ClientInfo
    {
        // What a node told without its direction is in the total alone; the panel shows it as received.
        $used = max(0, Raw::int($customer, 'usedBytes'));
        $up = min($used, max(0, Raw::int($customer, 'upBytes')));

        return new ClientInfo(
            name: Raw::string($customer, 'name'),
            enabled: self::isOn($customer),
            uploadBytes: $up,
            downloadBytes: $used - $up,
            totalBytes: max(0, Raw::int($customer, 'quotaBytes')),
            expiry: self::expiryOf($customer),
            subscriptionUrl: $this->link($customer),
            online: $online,
            lastOnlineAt: self::lastSeen($customer),
            ipLimit: array_key_exists('deviceLimit', $customer) ? max(0, Raw::int($customer, 'deviceLimit')) : null,
        );
    }

    /**
     * The customer's link, or null while the panel serves none: the prefix its settings shape and the customer's token.
     * The prefix, the same for every customer, is read off one's link once for this client's life; a customer from
     * before links, which has no token, is given one as its link is read.
     *
     * @param array<string, mixed> $customer
     * @throws ProviderException
     */
    private function link(array $customer): ?string
    {
        $token = Raw::string($customer, 'subId');
        if ($this->links === null || $token === '') {
            $answer = $this->client->get(self::path($customer) . '/subscription');
            $link = Raw::string($answer, 'link');
            $token = Raw::string($answer, 'token');
            if ($token === '' || !str_ends_with($link, $token)) {
                throw new UnexpectedResponseException(200, 'an answer without the customer\'s link', hint: WuiClient::HINT_NOT_API);
            }
            $this->links = ['enabled' => self::enabled($answer), 'prefix' => $this->reachable(substr($link, 0, -strlen($token)))];
        }

        return $this->links['enabled'] ? $this->connection->subscriptionLink($this->links['prefix'] . $token) : null;
    }

    /**
     * A link's prefix as it opens. W-UI writes `http://` before the panel's own address whenever its settings name no
     * domain or proxy, a panel on HTTPS too: the same host and port the shop reaches over HTTPS answers no plain HTTP.
     */
    private function reachable(string $prefix): string
    {
        $origin = $this->connection->origin();
        $plain = 'http://' . substr($origin, strlen('https://')) . '/';

        return str_starts_with($origin, 'https://') && stripos($prefix, $plain) === 0 ? $origin . '/' . substr($prefix, strlen($plain)) : $prefix;
    }

    /**
     * Whether an answer about the subscription service says it is on; one that does not say is not the panel's.
     *
     * @param array<mixed> $answer
     * @throws UnexpectedResponseException
     */
    private static function enabled(array $answer): bool
    {
        return is_bool($answer['enabled'] ?? null) ? $answer['enabled'] : throw new UnexpectedResponseException(200, 'an answer that does not say whether links are served', hint: WuiClient::HINT_NOT_API);
    }

    /**
     * Whether a person has the customer switched on; one ended by its traffic or time is on, its numbers saying the
     * rest.
     *
     * @param array<string, mixed> $customer
     */
    private static function isOn(array $customer): bool
    {
        return Raw::string($customer, 'status') !== 'disabled';
    }

    /**
     * Whether the plan waits for the first connection still, as the panel itself tells.
     *
     * @param array<string, mixed> $customer
     */
    private static function isWaiting(array $customer): bool
    {
        return Raw::bool($customer, 'startOnFirstUse') && self::waits($customer) > 0
            && Raw::moment($customer['expiresAt'] ?? null) === null && Raw::moment($customer['activatedAt'] ?? null) === null;
    }

    /**
     * How long a waiting plan runs once it starts, in seconds: at most the longest the panel takes, whatever number it
     * answers.
     *
     * @param array<string, mixed> $customer
     */
    private static function waits(array $customer): int
    {
        $days = min(self::MOST_DAYS, max(0, Raw::int($customer, 'durationDays')));
        $hours = min(24 * self::MOST_DAYS, max(0, Raw::int($customer, 'durationHours')));

        return $days * self::DAY + $hours * 3600;
    }

    /** @param array<string, mixed> $customer */
    private static function expiryOf(array $customer): Expiry
    {
        $deadline = Raw::moment($customer['expiresAt'] ?? null);

        return match (true) {
            // Go writes the fraction of a second a plan started at; the shop keeps whole ones.
            $deadline !== null => Expiry::at(new \DateTimeImmutable('@' . $deadline->getTimestamp())),
            self::isWaiting($customer) => Expiry::afterFirstUse(self::waits($customer)),
            default => Expiry::never(),
        };
    }

    /**
     * Whether the customer is connected now: a connection the panel counts, or a file seen within its window — it
     * counts none on its own Xray, sing-box and MASQUE tunnels. One switched off, ended or under a paused operator is
     * not.
     *
     * @param array<string, mixed> $customer
     */
    private static function online(array $customer): bool
    {
        if (Raw::string($customer, 'status') !== 'active' || Raw::string($customer, 'ownerPaused') !== '') {
            return false;
        }

        return Raw::int($customer, 'onlineNow') > 0 || self::lastSeen($customer)?->getTimestamp() >= now()->getTimestamp() - self::ONLINE_WINDOW_SECONDS;
    }

    /**
     * The newest handshake among the customer's files.
     *
     * @param array<string, mixed> $customer
     */
    private static function lastSeen(array $customer): ?\DateTimeImmutable
    {
        $seen = array_filter(array_map(static fn(array $file): ?\DateTimeImmutable => Raw::moment($file['lastHandshake'] ?? null), Raw::objectsOf($customer['accounts'] ?? null)));

        return $seen === [] ? null : max($seen);
    }

    /**
     * The rows of an answer that is a bare list; anything else is not the panel's, never an empty one.
     *
     * @param array<mixed> $answer
     * @return list<array<string, mixed>>
     * @throws UnexpectedResponseException
     */
    private static function listed(array $answer): array
    {
        return array_is_list($answer) ? Raw::objectsOf($answer) : throw new UnexpectedResponseException(200, 'an answer that is no list', hint: WuiClient::HINT_NOT_API);
    }

    /**
     * What a tunnel speaks, in the word customers know it by: the kind of an Xray inbound — the panel's own or a node's
     * —, AmneziaWG apart from WireGuard, the panel's own name for the rest.
     *
     * @param array<string, mixed> $tunnel
     */
    private static function protocolOf(array $tunnel): ?string
    {
        $protocol = Raw::string($tunnel, 'protocol');

        return match (true) {
            $protocol === 'xray' => self::word(Raw::array($tunnel, 'xui'), 'kind') ?? $protocol,
            $protocol === 'xray-native' => self::word(Raw::array($tunnel, 'xray'), 'variant') ?? 'xray',
            $protocol === 'wireguard' && Raw::string($tunnel, 'mode') === 'amnezia' => 'amneziawg',
            default => $protocol !== '' ? $protocol : null,
        };
    }

    /** @param array<string, mixed> $of */
    private static function word(array $of, string $key): ?string
    {
        $word = Raw::string($of, $key);

        return $word !== '' ? $word : null;
    }
}
