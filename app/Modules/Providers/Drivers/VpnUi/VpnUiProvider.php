<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\VpnUi;

use App\Core\Scheduling\Budget;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\ThreeXui\Support\ExpiryTime;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;

/**
 * ProviderInterface for VPN-UI panels (VpnUiClient::FLOOR and later), on VpnUiClient — the client of one server's panel,
 * built by VpnUiDriver::connect().
 *
 * VPN-UI descends from 3x-ui v2 and adds other protocols and, above its inbounds, **accounts**: one identity on any
 * number of inbounds under one quota, one end, one subscription. A client is an account, addressed by its `email` (the
 * contract's `name`), which the panel compares without regard to case; its inbounds are the panel's, by id. Accounts are
 * read from the panel's own list of them (/panel/api/clients/list) and written through the inbounds: a write names one
 * inbound and carries the account's entry there — a whole entry, which replaces the one kept, so a change starts from it
 * (entryOn()) —, and the panel copies what is the account's onto its other inbounds.
 *
 * **What it leaves undone.** The copy is written to the panel's database alone. Xray, whose process keeps its clients, is
 * told of the inbound the write named and no other: the account would not work on its other Xray inbounds until Xray
 * next restarts. So where a client begins to work, or changes its credentials, each of its other Xray inbounds is
 * written too, with what is kept there already (push()); where one stops on several, no write takes it out of them all, and
 * Xray is restarted (stop()).
 *
 * **An inbound an admin switched off for one account** keeps an entry that says so while the account is on. A write of
 * that entry would switch the whole account off, or put it back on that inbound: a change goes by another (held()).
 *
 * **Only a super admin will do.** The panel leaves out of its answers, saying nothing, every account an ordinary admin
 * or a reseller has no claim to: one missing would read as one deleted. Each time a client is not found, and before all
 * are listed, the sign-in is held to it (superAdmin()).
 *
 * A term from the first connection is a negative `expiryTime` (ExpiryTime, as 3x-ui keeps it): such an account is
 * switched on and connects on every protocol, and its first connection starts the clock. ClientSpec::$ipLimit goes to
 * both of an account's limits: `limitIp`, the addresses Xray lets it connect from at once, and `userLimitOverride`, the
 * devices of the VPN protocols, which only lowers their inbound's own; each VPN inbound counts by itself.
 * ClientInfo::$ipLimit is read from `limitIp` alone.
 */
final class VpnUiProvider implements ProviderInterface
{
    private const LIST = '/panel/api/clients/list';

    /** The inbounds an account may be on, without their settings. */
    private const ASSIGNABLE = '/panel/api/clients/assignable';

    private const INBOUNDS = '/panel/api/inbounds/';

    /** What only a super admin is answered: the names of the panel's permissions. */
    private const SUPER = '/panel/admins/permissions';

    /** Xray started again whatever its config says: every customer of the panel is cut for a moment. */
    private const RESTART = '/panel/api/server/restartXrayService';

    /** The settings the panel gives its own pages, its subscription's address made out among them. */
    private const SETTINGS = '/panel/setting/defaultSettings';

    /** The most accounts the panel gives in one page. */
    private const PAGE_SIZE = 500;

    /** The most pages one listing reads (100,000 accounts), so a misbehaving panel cannot keep a sync paging forever. */
    private const MAX_PAGES = 200;

    /**
     * The most of its timeouts one call to a panel may last: how long the shop holds a service for one
     * (ProvisioningService::holdSeconds()).
     */
    private const TIMEOUTS_A_CALL = 8;

    /**
     * What may be a subscription id in a link: the panel makes them of 16 letters and digits, the shop of 32. Its search
     * looks in names, comments, and an inbound's name and protocol too, so a shorter word would find many accounts.
     */
    private const TOKEN = '/^[A-Za-z0-9._~-]{16,128}\z/';

    /** The most parts of a link searched for at one try: each is a call. */
    private const TOKENS_MAX = 3;

    /** The end of an account the panel froze that had none: a mark, not a term of a millisecond. */
    private const FROZEN_ENDLESS = -1;

    private const HINT_SUPER = "این ادمین در \u{2068}VPN-UI\u{2069} سوپر ادمین نیست؛ پنل اکانت‌هایی را که به ادمین معمولی یا نماینده نمی‌رسد بی هیچ پیامی پنهان می‌کند و فروشگاه آن‌ها را حذف‌شده می‌دید. با نام کاربری و رمز یک سوپر ادمین (\u{2068}Super Admin\u{2069}) وصل شوید.";

    /**
     * Whether the panel serves subscriptions, and where a link starts: read once for the links this client builds
     * (servesSubscriptions() reads it anew).
     *
     * @var array{on: bool, base: string}|null
     */
    private ?array $subscriptions = null;

    /** When the latest change began (Budget::now()), which its requests are timed by (inTime()); null before any, and in untimed(). */
    private ?float $began = null;

    public function __construct(
        private readonly VpnUiClient $client,
        private readonly PanelConnection $connection,
    ) {}

    /**
     * Held to what only VPN-UI answers — its inbounds for an account, which no 3x-ui has —, to a super admin, who may make
     * every write there is, and to the version the shop works with. The panel says its version only beside the release it
     * could be updated to, which it asks GitHub for: that answer may take it ten seconds, and it keeps it for five minutes.
     */
    public function testConnection(): void
    {
        $this->assignable();
        $this->superAdmin();

        $version = Raw::string(Raw::objectOf($this->client->get(VpnUiClient::VERSION)), 'current');
        if (preg_match('/^v?(\d+\.\d+\.\d+)/', $version, $number) !== 1 || version_compare($number[1], VpnUiClient::FLOOR, '<')) {
            throw VpnUiApiException::tooOld($version, VpnUiClient::FLOOR);
        }
    }

    /** The host as the panel sees it every two seconds, and its Xray; it has nothing yet in the first two after a start. */
    public function status(): PanelStatus
    {
        $status = Raw::objectOf($this->client->get('/panel/api/server/status'));
        $xray = Raw::nullableArray($status, 'xray') ?? throw self::without('status');
        $memory = Raw::array($status, 'mem');
        $disk = Raw::array($status, 'disk');

        return new PanelStatus(
            cpuPercent: Raw::float($status, 'cpu'),
            memoryUsedBytes: Raw::int($memory, 'current'),
            memoryTotalBytes: Raw::int($memory, 'total'),
            diskUsedBytes: Raw::int($disk, 'current'),
            diskTotalBytes: Raw::int($disk, 'total'),
            coreState: match (Raw::string($xray, 'state')) {
                'running' => CoreState::Running,
                'stop' => CoreState::Stopped,
                'error' => CoreState::Error,
                default => CoreState::Unknown,
            },
            coreName: 'Xray',
            coreVersion: Raw::string($xray, 'version'),
            coreError: Raw::string($xray, 'errorMsg'),
            uptimeSeconds: Raw::int($status, 'uptime'),
            connections: self::counter($status, 'tcpCount') + self::counter($status, 'udpCount'),
        );
    }

    /**
     * The inbounds of every protocol an account can be on (assignable()), but Xray's own WireGuard, which the panel's
     * subscription leaves out: its customer would be given nothing to connect with. The panel says of each its name,
     * protocol, port and switch; its transport and security are in its settings, among every client's secrets, and are
     * not read. One without a name is called as the panel's own pages call it.
     */
    public function listInbounds(): array
    {
        $inbounds = [];
        foreach ($this->assignable() as $id => $inbound) {
            $protocol = Raw::string($inbound, 'protocol');
            $remark = trim(Raw::string($inbound, 'remark'));
            $port = Raw::int($inbound, 'port');
            $inbounds[] = new InboundInfo(
                key: (string) $id,
                tag: '',
                remark: $remark !== '' ? $remark : "{$protocol}:{$port}",
                enabled: Raw::bool($inbound, 'enable'),
                protocol: $protocol,
                port: $port > 0 ? $port : null,
            );
        }

        return $inbounds;
    }

    /** Asked anew every time — the question is "right now" — and kept for the links that follow. */
    public function servesSubscriptions(): bool
    {
        $this->subscriptions = null;

        return $this->subscriptions()['on'];
    }

    /**
     * The account made on all its inbounds in one write, addressed to the one the panel holds to the most
     * (Protocol::precedence()), with credentials of the shop's making (Secrets) and a subscription id. The panel then makes
     * the account of that entry and puts it on the others, all or nothing, and answers a success when it could not: a
     * client the panel does not list after is on the first inbound alone, metered by no account, and is taken off it
     * (unlisted()). On Xray inbounds alone, each other one is then written on its own (push()); where another protocol is
     * among them the panel restarts Xray itself. A write that got no answer is gone on from when the panel has the account,
     * known for this one by its subscription id: the shop would otherwise keep one that works on one inbound.
     *
     * Those writes tell Xray alone: the panel's database has the account on every inbound by then, on and with all it
     * connects by. So when their time is up (isLate()), one restart of Xray (restartXray()) does for all that are left.
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        if ($inboundKeys === []) {
            throw new \InvalidArgumentException('A VPN-UI account is sold on inbounds: pass at least one inbound key.');
        }
        $this->began = Budget::now();

        $seats = ProviderException::readBefore(fn(): array => $this->seats($inboundKeys));
        $secrets = Secrets::mint();
        $terms = ['email' => $spec->name, 'subId' => self::subscriptionId()] + self::terms($spec) + ['comment' => ''];
        $entry = static fn(array $seat): array => $terms + Protocol::named($seat['protocol'], $spec->name) + $seat['flow'] + $secrets->on($seat['protocol'], $seat['method']);
        $first = $seats[0];
        $row = null;
        $this->inTime(still: 3);
        try {
            $this->client->post(VpnUiClient::ADD, [
                'id' => $first['id'],
                'inboundIds' => array_column($seats, 'id'),
                'settings' => self::settings($entry($first) + $secrets->carried() + ['vpnUsername' => $spec->name]),
            ]);
        } catch (ProviderException $e) {
            $row = count($seats) > 1 && $e->mayHaveBeenDone() ? $this->foundAs($spec->name, ['subId' => $terms['subId']]) : null;
            if ($row === null) {
                throw $e;
            }
        }

        try {
            $row ??= $this->account($spec->name);
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
        if ($row === null) {
            throw $this->unlisted($first['id'], $spec->name);
        }

        $late = false;
        try {
            if ($spec->enabled && array_filter($seats, static fn(array $seat): bool => !Protocol::inXray($seat['protocol'])) === []) {
                foreach (array_slice($seats, 1) as $seat) {
                    if ($late = $this->isLate()) {
                        break;
                    }
                    $this->push($seat, $entry($seat));
                }
            }
        } catch (ProviderException $e) {
            throw $this->takenBack($row) ? $e->beforeWrite() : $e->afterWrite();
        }
        if ($late) {
            try {
                $this->restartXray();
            } catch (ProviderException $e) {
                throw $e->afterWrite();
            }
        }

        return $this->answered($row);
    }

    /**
     * The account read, then its limits and end in one write on one of its inbounds (change()). The panel's own renewal
     * of it every so many days (`reset`) is dropped: it would give its customer the traffic anew, and more time, that no
     * one bought.
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $this->began = Budget::now();
        $this->change(ProviderException::readBefore(fn(): array => $this->existing($spec->name)), self::terms($spec));

        return $this->readBack($spec->name);
    }

    /**
     * New credentials of every kind (Secrets) and a new subscription id. The first write renews them on the account, which
     * the panel copies onto its inbounds; then each other inbound of Xray's is written, for its process to take the new
     * one — a Shadowsocks 2022 inbound's key, which is that inbound's own, too —, and each of WireGuard's and AmneziaWG's,
     * without the devices' keys, which the panel then makes anew. An entry that still carries credentials for other
     * protocols (Protocol::carriesOthers()) is written as well: the panel would lift the old ones back onto the account.
     *
     * Each write says of the whole account what its entry says, so those switched off for it alone go first and one that
     * is on goes last. A failure on the way leaves some of it done (ProviderException::inPart()) — the first write's lost
     * answer too, where others were to follow, and a panel that lists the old subscription id still. The login of a VPN
     * protocol keeps its name, and GRE has no credential to renew.
     */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        $this->began = Budget::now();
        [$row, $seats] = ProviderException::readBefore(function () use ($name): array {
            $row = $this->existing($name);
            $first = self::anchors($row, renewing: true)[0];
            $seats = [$first['id'] => ['on' => $first] + $this->entryOn($first, $row)];
            foreach (self::memberships($row) as $on) {
                $seats[$on['id']] ??= ['on' => $on] + $this->entryOn($on, $row);
            }

            return [$row, array_values($seats)];
        });

        $renewed = array_filter(array_slice($seats, 1), static fn(array $seat): bool => Protocol::inXray($seat['on']['protocol']) || in_array($seat['on']['protocol'], Protocol::KEYED, true) || Protocol::carriesOthers($seat['on']['protocol'], $seat['entry']));
        usort($renewed, static fn(array $a, array $b): int => [self::hasOwnKey($a), Raw::bool($a['entry'], 'enable')] <=> [self::hasOwnKey($b), Raw::bool($b['entry'], 'enable')]);
        $writes = [$seats[0], ...$renewed];
        if (Raw::bool($row, 'enable') && !Raw::bool($writes[count($writes) - 1]['entry'], 'enable')) {
            $writes = [...$writes, ...array_slice(array_filter($seats, static fn(array $seat): bool => Raw::bool($seat['entry'], 'enable')), 0, 1)];
        }

        $secrets = Secrets::mint();
        $subId = self::subscriptionId();
        $shared = false; // whether the account has the new password yet: a Shadowsocks 2022 inbound's write does not give it
        foreach ($writes as $i => $seat) {
            $own = $secrets->on($seat['on']['protocol'], $seat['method']);
            $key = Protocol::identityKey($seat['on']['protocol']);
            $entry = self::keyless($seat['on']['protocol'], $seat['entry']);
            if ($i > 0 && isset($own[$key]) && ($shared || $key !== 'password')) {
                $entry[$key] = $own[$key];
            }
            try {
                $this->push($seat['on'], $entry, ['subId' => $subId] + $own + $secrets->carried());
            } catch (ProviderException $e) {
                throw $i > 0 || (count($writes) > 1 && $e->mayHaveBeenDone()) ? $e->inPart() : $e;
            }
            $shared = $shared || !self::hasOwnKey($seat);
        }

        try {
            $row = $this->existing($name);
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }

        return Raw::string($row, 'subId') === $subId ? $this->answered($row) : throw VpnUiApiException::notRenewed()->inPart();
    }

    /**
     * The account read, then switched (change()) — once it is not as asked already. One that is off already where only a
     * restart takes it out of Xray (stopsByRestart()) may still run there: whether Xray was restarted since is not to be
     * known: one switched off on the panel's own pages, or by a call whose restart failed twice and could not be undone.
     * So asked again, it is restarted again.
     */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $this->began = Budget::now();
        $row = ProviderException::readBefore(fn(): array => $this->existing($name));
        if (Raw::bool($row, 'enable') !== $enabled) {
            $this->change($row, ['enable' => $enabled]);
        } elseif (!$enabled && self::stopsByRestart($row)) {
            $this->restartXray();
        }
    }

    /**
     * The account read, then taken off each of its inbounds: the panel has no one call for it, and forgets it with the
     * last. Each delete takes the client out of Xray's process where its entry there says it is on. Where it says off, the
     * client may run on all the same (stop()), and once its entry is gone nothing would say so: Xray is restarted first,
     * and a failure of that is one before the delete — the account is there as it was. One the panel ended itself, out of
     * traffic or time, still says on. One running on a VPN protocol is switched off there first, which ends its connection
     * — a deleted account's is left open until its customer disconnects —, and on those inbounds alone, for Xray's to keep
     * saying it is on.
     *
     * It is not begun without time for what comes up to the first delete, and once that is sent every other is, however
     * slow the panel (remove()).
     */
    public function deleteClient(string $name): void
    {
        $this->began = Budget::now();
        $row = ProviderException::readBefore(function () use ($name): array {
            $row = $this->existing($name);
            $mayRunOn = $this->saysOffInXray($row);
            $this->inTime(still: $mayRunOn ? 3 : 2);
            if ($mayRunOn) {
                $this->restartXray();
            }

            return $row;
        });
        $onVpn = array_filter(self::memberships($row), static fn(array $on): bool => !Protocol::inXray($on['protocol']));
        $begun = $onVpn !== [] && Raw::bool($row, 'enable');
        if ($begun) {
            $this->disable($row, $onVpn);
        }

        $this->remove($row, $begun);
    }

    /**
     * Presence is asked for apart: who had traffic in the panel's last ten seconds, and when each last had — of all, as
     * the panel's route for one account refuses one that was taken off the inbound it was made on. An account the panel
     * does not list is gone, once the sign-in is known to see every one (superAdmin()).
     */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        $row = $this->account($name);
        if ($row === null || !$presence) {
            return $row !== null ? $this->clientOf($row) : null;
        }

        $email = Raw::string($row, 'email');
        $online = in_array(self::folded($email), array_map(self::folded(...), Raw::stringsOf(self::listed($this->client->getByPost(self::INBOUNDS . 'onlines'), 'clients online'))), true);
        $last = 0;
        foreach (Raw::objectOf($this->client->getByPost(self::INBOUNDS . 'lastOnline')) as $who => $at) {
            if (self::same((string) $who, $email) && is_int($at)) {
                $last = $at;
            }
        }

        return $this->clientOf($row, $online, Raw::millis($last));
    }

    /** Every account, page by page (rows()), once the sign-in is known to see every one (superAdmin()). */
    public function listClients(): array
    {
        $this->superAdmin();

        $clients = [];
        foreach ($this->rows() as $row) {
            $client = $this->clientOf($row);
            if ($client->name !== '') {
                $clients[$client->name] = $client;
            }
        }

        return array_values($clients);
    }

    /**
     * A subscription link is looked for by its id, which the panel's search takes: what in it may be one (TOKEN), at
     * most TOKENS_MAX of them, each one page — a word more accounts than that have is no id —; a config by the
     * credential it carries, against every account's, which the list gives for each Xray inbound but Shadowsocks's.
     * Neither counts when it is the account's own name — anyone who knows the name could send it —, and what two
     * accounts share is no one's.
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        $found = [];
        $tokens = array_filter($link->tokens, static fn(string $token): bool => preg_match(self::TOKEN, $token) === 1);
        foreach (array_slice($tokens, 0, self::TOKENS_MAX) as $token) {
            try {
                $rows = iterator_to_array($this->rows($token, carried: $token, pages: 1), false);
            } catch (UnsupportedOperationException) {
                continue;
            }
            foreach ($rows as $row) {
                if ($link->hasToken(self::secretOf($row, Raw::string($row, 'subId')))) {
                    $found[Raw::string($row, 'email')] = $row;
                }
            }
        }
        if ($found === [] && $link->credentials !== []) {
            foreach ($this->rows() as $row) {
                $secrets = array_filter(self::memberships($row), static fn(array $on): bool => Protocol::identityIsSecret($on['protocol']));
                if ($link->hasCredential(...array_map(static fn(array $on): string => self::secretOf($row, $on['identity']), array_values($secrets)))) {
                    $found[Raw::string($row, 'email')] = $row;
                }
            }
        }

        return count($found) === 1 ? $this->clientOf(array_values($found)[0]) : null;
    }

    /**
     * The counters set to zero by the panel's route for just that, and not by its own reset, which switches on an account
     * someone switched off and restarts Xray and every VPN daemon under all of its customers. An account the panel had
     * switched off by itself — out of traffic, a moment ago too — is switched on again: its entry, which only an admin's
     * switch changes, says it is on. One past its end stays off.
     */
    public function resetClientTraffic(string $name): void
    {
        $this->began = Budget::now();
        $row = ProviderException::readBefore(fn(): array => $this->existing($name));
        $this->client->postJson(self::INBOUNDS . 'updateClientTraffic/' . rawurlencode(Raw::string($row, 'email')), ['upload' => 0, 'download' => 0]);

        try {
            $row = $this->existing($name);
            $ends = Raw::int($row, 'expiryTime');
            if (Raw::bool($row, 'enable') || self::memberships($row) === [] || ($ends > 0 && $ends <= now()->getTimestampMs())) {
                return;
            }
            if (Raw::bool($this->held($row)['entry'], 'enable')) {
                $this->change($row, ['enable' => true]);
            }
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /** VPN-UI has no route an admin reads an account's config links by: its pages build them, and its subscription. */
    public function configsOf(string $name): array
    {
        throw new UnsupportedOperationException('VPN-UI gives an account\'s configs in its subscription alone.');
    }

    /**
     * The fields of an account's entry a sale or a renewal sets. A quota is in bytes, whatever the panel calls it. The
     * devices go to both limits (the class's own words say what each holds); none takes the inbound's.
     *
     * @return array<string, mixed>
     */
    private static function terms(ClientSpec $spec): array
    {
        $devices = max(0, $spec->ipLimit);

        return ($spec->comment !== null ? ['comment' => $spec->comment] : []) + [
            'enable' => $spec->enabled,
            'totalGB' => $spec->totalBytes,
            'expiryTime' => ExpiryTime::of($spec->expiry),
            'limitIp' => $devices,
            'userLimitOverride' => $devices > 0 ? $devices : null,
            'tgId' => $spec->telegramId ?? 0,
            'reset' => 0,
        ];
    }

    /**
     * `$changes` written to the account `$row`, on one of its inbounds: an Xray one when it has any, which that write puts
     * into Xray's process. An account that begins to work is then put into it on each other Xray inbound that has it on;
     * one that stops goes by stop().
     *
     * An account that is off says so on every inbound, the ones an admin switched off for it alone too. When none has it
     * on after the write, that was one of those: the change is written again, on the next, and Xray, whose process that
     * write put it into, is restarted without it.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $changes
     * @throws ProviderException
     */
    private function change(array $row, array $changes): void
    {
        $was = Raw::bool($row, 'enable');
        $on = Raw::bool($changes, 'enable');
        if ($was && !$on) {
            $this->stop($row, $changes);

            return;
        }

        $begins = !$was && $on && count(self::memberships($row)) > 1;
        $held = ProviderException::readBefore(fn(): array => $this->held($row));
        try {
            $this->push($held['on'], $held['entry'], $changes);
        } catch (ProviderException $e) {
            // Its answer lost, the account on now: it was done, and its other Xray inbounds are still to be told.
            if (!$begins || !$e->mayHaveBeenDone() || $this->foundAs(Raw::string($row, 'email'), ['enable' => true]) === null) {
                throw $this->refusal($e, $row);
            }
        }
        if (!$begins) {
            return;
        }

        try {
            $works = $this->startOnOthers($held, $row);
            if (!$works && !Raw::bool($this->entryOn($held['on'], $row)['entry'], 'enable')) {
                $rest = array_filter(Raw::objectsOf($row['memberships'] ?? null), static fn(array $other): bool => Raw::int($other, 'inboundId') !== $held['on']['id']);
                $this->change(['memberships' => array_values($rest)] + $row, $changes);
                if (Protocol::inXray($held['on']['protocol'])) {
                    $this->restartXray();
                }
            }
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /**
     * An account just switched on by a write on `$held`, put into Xray's process on each other of its inbounds that has it
     * on. True when any has, that one included.
     *
     * These writes tell Xray alone: the first one switched the account on in the panel's database, on each inbound that is
     * to have it. So once their time is up (isLate()), one restart of Xray does for all that are left — if an entry is
     * known to say on: before that, the write may have been on an inbound an admin had switched off, which switched
     * nothing on (change()), and it stops there.
     *
     * @param array{on: array{id: int, ...}, entry: array<string, mixed>, ...} $held
     * @param array<string, mixed> $row
     * @throws ProviderException
     */
    private function startOnOthers(array $held, array $row): bool
    {
        $works = Raw::bool($held['entry'], 'enable');
        foreach (self::inXray($row) as $on) {
            // One whose credential no path can carry is left for Xray's next restart: the account has it all the same.
            if ($on['id'] === $held['on']['id'] || !self::addressable($on)) {
                continue;
            }
            $entry = $works && $this->isLate() ? null : $this->entryOn($on, $row)['entry'];
            if ($entry !== null && !Raw::bool($entry, 'enable')) {
                continue;
            }
            $works = true;
            if ($entry === null || $this->isLate()) {
                $this->restartXray();

                return true;
            }
            $this->push($on, $entry);
        }

        return $works;
    }

    /**
     * An account that is on switched off, with `$changes`. The write that says so takes it out of Xray's process on the
     * inbound it names, when its entry there said it was on, and ends its VPN connections. The panel copies "off" onto its
     * other inbounds, and from then on no write takes it out of those; the restart of Xray the panel then asks for itself
     * is passed over when the config is the one Xray started with, that of an account made since. So on any Xray inbound
     * but the one written, Xray is restarted (restartOrPutBack()): every customer of the panel reconnects.
     *
     * The first write's answer lost, and the account off now: it was done, and the restart is still to come.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $changes
     * @throws ProviderException
     */
    private function stop(array $row, array $changes): void
    {
        $inXray = self::inXray($row);
        $alone = self::stopsByRestart($row) && array_keys($changes) === ['enable'];
        // One no path can name anywhere is switched off all the same, by the bulk route; it cannot be put back.
        $held = $alone && array_filter(self::memberships($row), self::addressable(...)) === [] ? null : ProviderException::readBefore(fn(): array => $this->held($row));
        // The bulk route passes over an entry that says off already, and with it the account: where an admin switched off
        // every inbound one by one, only a write of an entry switches the account off.
        $byBulk = $alone && ($held === null || Raw::bool($held['entry'], 'enable'));

        $this->inTime(still: 3);
        try {
            if ($held === null || $byBulk) {
                $this->disable($row, self::memberships($row));
            } else {
                $this->push($held['on'], $held['entry'], $changes);
            }
        } catch (ProviderException $e) {
            if (!$e->mayHaveBeenDone() || !$this->isOffNow($row)) {
                throw $this->refusal($e, $row);
            }
        }
        if (!$byBulk && $held !== null && ($inXray === [] || (count($inXray) === 1 && $inXray[0]['id'] === $held['on']['id'] && Raw::bool($held['entry'], 'enable')))) {
            return;
        }

        $this->restartOrPutBack($row, $held, limits: array_keys($changes) !== ['enable']);
    }

    /**
     * The restart that finishes a switch-off (stop()). Refused, it left Xray running with the client in it, or down — the
     * panel stops it before it starts it — until the panel's own watch starts it again from the database; never reached,
     * the client is connected still. Whichever it was, the account is put back as it was (putBack()): the switch was not
     * made, the panel says on, and whoever reads the account next may ask again. The failure is thrown with its own class.
     * Where it cannot be put back, it is off on the panel and nobody would ask again, so the restart is tried once more;
     * failing again, a switch alone is said not to be made, as its customer may be connected still, and one that had
     * other limits besides (`$limits`) is there in part.
     *
     * One whose answer was lost may have been done, and most likely was: it is thrown as that, and nothing is undone.
     *
     * @param array<string, mixed> $row
     * @param array{on: array{id: int, protocol: string, identity: string}, entry: array<string, mixed>, method: string}|null $held
     * @throws ProviderException
     */
    private function restartOrPutBack(array $row, ?array $held, bool $limits): void
    {
        try {
            $this->restartXray();
        } catch (ProviderException $e) {
            if ($e->mayHaveBeenDone() || ($held !== null && $this->untimed(fn(): bool => $this->putBack($held, $row)))) {
                throw $e;
            }
            if ($this->isOffNow($row)) {
                try {
                    $this->restartXray();

                    return;
                } catch (ProviderException $again) {
                    $e = $again->mayHaveBeenDone() ? $again : $e;
                }
            }

            throw $limits ? $e->afterWrite() : $e;
        }
    }

    /**
     * An account whose switch-off could not be finished switched on again; false when it was not: its entry on one inbound,
     * `$held`, written as it was before — a device limit it did not have said as none, as the account keeps one that is
     * not mentioned. The panel lifts that onto the account and copies it onto its other inbounds, but one an admin had
     * switched off for it alone stays off (its bulk route would switch that on, too). It is one that said on; where none
     * did, there is nothing to put back. Xray may run the client still, on every inbound, on some, or on none: a write
     * takes one that runs for one there already, or finds Xray down, and the panel then asks itself for a restart, now with
     * the account in the config; one that does not run is added. So its other inbounds are written too, as at any switch-on
     * (startOnOthers()); a failure of those is let go, as the account is on.
     *
     * @param array<string, mixed> $row
     * @param array{on: array{id: int, protocol: string, identity: string}, entry: array<string, mixed>, method: string} $held
     */
    private function putBack(array $held, array $row): bool
    {
        if (!Raw::bool($held['entry'], 'enable')) {
            return false;
        }
        try {
            $this->push($held['on'], $held['entry'] + ['userLimitOverride' => null]);
        } catch (ProviderException) {
            return false;
        }
        try {
            $this->startOnOthers($held, $row);
        } catch (ProviderException) {
            // The restart's failure says what happened; the next switch-off, or Xray's next restart, puts the rest right.
        }

        return true;
    }

    /**
     * Whether the panel lists the account as off now.
     *
     * @param array<string, mixed> $row
     */
    private function isOffNow(array $row): bool
    {
        return $this->foundAs(Raw::string($row, 'email'), ['enable' => false]) !== null;
    }

    /**
     * Whether no single write takes the account out of Xray: it is on several of its inbounds, or on one where no path can
     * name it (addressable()).
     *
     * @param array<string, mixed> $row
     */
    private static function stopsByRestart(array $row): bool
    {
        $inXray = self::inXray($row);

        return count($inXray) > 1 || ($inXray !== [] && !self::addressable($inXray[0]));
    }

    /**
     * Xray started again from the panel's database, whatever its config was: every client an entry there says is off is out
     * of it.
     *
     * @throws ProviderException
     */
    private function restartXray(): void
    {
        $this->client->post(self::RESTART);
    }

    /**
     * Whether the account's entry on any of Xray's inbounds says it is off, or is missing where the panel lists it.
     *
     * @param array<string, mixed> $row
     * @throws ProviderException
     */
    private function saysOffInXray(array $row): bool
    {
        foreach (self::inXray($row) as $on) {
            if (!Raw::bool($this->foundOn($on, $row)['entry'] ?? [], 'enable')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why the first write of a change failed: the client gone, when the write found no one by the credential it was read
     * with and the panel's list has no one either. Otherwise another write came between, and the refusal stands.
     *
     * @param array<string, mixed> $row
     */
    private function refusal(ProviderException $e, array $row): ProviderException
    {
        if (!$e instanceof VpnUiApiException || !$e->identityStale) {
            return $e;
        }
        $email = Raw::string($row, 'email');
        try {
            return $this->account($email) === null ? self::missing($email) : $e;
        } catch (ProviderException) {
            return $e;
        }
    }

    /**
     * The account `$name` as the panel lists it once a write of it got no answer, when it has what that write alone gave it
     * (`$given`); null otherwise, or when the panel does not say: the failure then stands.
     *
     * @param array<string, bool|string> $given
     * @return array<string, mixed>|null
     */
    private function foundAs(string $name, array $given): ?array
    {
        try {
            $row = $this->account($name);
        } catch (ProviderException) {
            return null;
        }

        return $row !== null && array_intersect_key($row, $given) === $given ? $row : null;
    }

    /**
     * No request of a change is begun that could outlast the shop's hold on the service: an account on many inbounds takes
     * many, each quick on a panel that is well; on one that answers slowly the change stops, there in part. `$still`: how
     * many requests, this one too, the change must have time for to be left in order. It stops a change only where what is
     * there then can be told and asked for again: not an undo (untimed()), nor a delete that has begun (remove()).
     *
     * @throws VpnUiApiException
     */
    private function inTime(int $still = 1): void
    {
        if ($this->isLate($still)) {
            throw VpnUiApiException::tooSlow();
        }
    }

    /** Whether the time of the change is up for `$still` more requests (inTime()). */
    private function isLate(int $still = 1): bool
    {
        return $this->began !== null && Budget::now() > $this->began + $this->connection->timeout * (self::TIMEOUTS_A_CALL - $still);
    }

    /**
     * An undo, never refused for the time it takes: half undone is worse than late.
     *
     * @param \Closure(): bool $undo
     */
    private function untimed(\Closure $undo): bool
    {
        $began = $this->began;
        $this->began = null;
        try {
            return $undo();
        } finally {
            $this->began = $began;
        }
    }

    /**
     * One write of the account's entry on one inbound, with `$changes` in it: the panel finds it by the credential the
     * entry has there, keeps it, copies what is the account's onto its other inbounds, and renews the client in Xray's
     * process where the inbound is Xray's. What the entry carries for other protocols is left out (Protocol::own()) unless
     * `$changes` say it.
     *
     * @param array{id: int, protocol: string, ...} $on
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $changes
     * @throws ProviderException
     */
    private function push(array $on, array $entry, array $changes = []): void
    {
        $this->inTime();
        $this->client->post(VpnUiClient::UPDATE, [
            'id' => $on['id'],
            'settings' => self::settings(array_replace(Protocol::own($on['protocol'], $entry), $changes)),
        ], carried: Raw::string($entry, Protocol::identityKey($on['protocol'])));
    }

    /**
     * The account switched off by the panel's bulk route, its entry on `$inbounds` alone saying so: the panel ends its VPN
     * connections. Xray's process keeps it (stop()).
     *
     * @param array<string, mixed> $row
     * @param array<array{id: int, ...}> $inbounds
     * @throws ProviderException
     */
    private function disable(array $row, array $inbounds): void
    {
        $email = Raw::string($row, 'email');
        $targets = array_map(static fn(array $on): array => ['inboundId' => $on['id'], 'email' => $email], array_values($inbounds));
        $this->client->post(self::INBOUNDS . 'bulkUpdateClients', ['data' => self::json(['op' => 'disable', 'targets' => $targets])]);
    }

    /**
     * The account taken off each of its inbounds, or — on none — off the panel. One it is on no more is passed over. The
     * first takes its counters and limits with it, so one left on another would connect without a limit: every inbound is
     * tried, whichever failed and however long it takes, and then the first failure is thrown.
     *
     * @param array<string, mixed> $row
     * @param bool $begun Whether a write of the same change came before
     * @throws ProviderException
     */
    private function remove(array $row, bool $begun = false): void
    {
        $email = Raw::string($row, 'email');
        $memberships = self::memberships($row);
        if ($memberships === []) {
            $this->client->post(self::INBOUNDS . 'delAccount/' . rawurlencode($email));

            return;
        }
        $failure = null;
        foreach ($memberships as $on) {
            try {
                $this->takeOff($on['id'], $email);
                $begun = true;
            } catch (ProviderException $e) {
                $begun = $begun || $e->mayHaveBeenDone();
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $begun ? $failure->afterWrite() : $failure;
        }
    }

    /** @throws ProviderException */
    private function takeOff(int $inbound, string $email): void
    {
        try {
            $this->client->post(self::INBOUNDS . "{$inbound}/delClientByEmail/" . rawurlencode($email));
        } catch (VpnUiApiException $e) {
            if (!$e->clientMissing) {
                throw $e;
            }
        }
    }

    /**
     * Why a client the panel said it made is not among its accounts: it is taken off the inbound it was addressed to,
     * where it connects without one, and nothing was made then.
     */
    private function unlisted(int $inbound, string $email): ProviderException
    {
        try {
            $this->takeOff($inbound, $email);
        } catch (ProviderException) {
            return VpnUiApiException::unlisted(deleted: false)->afterWrite();
        }

        return VpnUiApiException::unlisted(deleted: true)->beforeWrite();
    }

    /**
     * Whether an account just made is off the panel again.
     *
     * @param array<string, mixed> $row
     */
    private function takenBack(array $row): bool
    {
        try {
            $this->remove($row);
        } catch (ProviderException) {
            return false;
        }

        return true;
    }

    /**
     * Where a new client goes, the inbound it is addressed to first: each inbound with its protocol, a Shadowsocks one's
     * cipher, and a VLESS one's flow — the panel gives it to the client it keeps, but not to the one it puts into Xray's
     * process, which would then refuse the config its customer is given. An inbound the panel no longer has is refused, and
     * so is one whose address pool is full: the panel looks at that of the inbound the client is addressed to alone.
     *
     * @param list<string> $keys
     * @return non-empty-list<array{id: int, protocol: string, method: string, flow: array<string, string>}>
     * @throws ProviderException
     */
    private function seats(array $keys): array
    {
        $inbounds = $this->assignable();
        $seats = [];
        foreach ($keys as $key) {
            $inbound = ctype_digit($key) ? $inbounds[(int) $key] ?? null : null;
            if ($inbound === null) {
                throw VpnUiApiException::missingInbound($key);
            }
            $seats[(int) $key] = ['id' => (int) $key, 'protocol' => Raw::string($inbound, 'protocol'), 'method' => Raw::string($inbound, 'method'), 'flow' => []];
        }
        usort($seats, static fn(array $a, array $b): int => Protocol::precedence($a['protocol']) <=> Protocol::precedence($b['protocol']));

        foreach ($seats as $i => $seat) {
            if ($seat['protocol'] === 'vless') {
                $seats[$i]['flow'] = self::flowOf($this->inbound($seat['id']));
            } elseif ($i > 0 && in_array($seat['protocol'], Protocol::POOLED, true)) {
                $this->inTime();
                $pool = Raw::objectOf($this->client->get(self::INBOUNDS . "{$seat['id']}/addressing"));
                $most = Raw::int($pool, 'maxAccounts');
                if ($most > 0 && Raw::int($pool, 'used') >= $most) {
                    throw VpnUiApiException::fullInbound(Raw::string($inbounds[$seat['id']], 'remark'), $most);
                }
            }
        }

        return $seats !== [] ? $seats : throw new \LogicException('A client without an inbound.');
    }

    /**
     * The flow a VLESS inbound gives its clients, as the panel reads it: over plain TCP with TLS or Reality alone, and
     * Vision by the one name Xray takes.
     *
     * @param array<string, mixed> $inbound
     * @return array<string, string>
     */
    private static function flowOf(array $inbound): array
    {
        $flow = Raw::string(Raw::json($inbound, 'settings'), 'flow');
        $stream = Raw::json($inbound, 'streamSettings');
        if ($flow === '' || Raw::string($stream, 'network') !== 'tcp' || !in_array(Raw::string($stream, 'security'), ['tls', 'reality'], true)) {
            return [];
        }

        return ['flow' => $flow === 'xtls-rprx-vision-udp443' ? 'xtls-rprx-vision' : $flow];
    }

    /**
     * The inbounds an account may be put on, by id, in the panel's order. Held to being them, each with its id and
     * protocol (none on a new panel): another product may answer in the same envelope.
     *
     * @return array<int, array<string, mixed>>
     * @throws ProviderException
     */
    private function assignable(): array
    {
        $inbounds = [];
        foreach (self::listed($this->client->get(self::ASSIGNABLE), 'inbounds') as $inbound) {
            if (!is_array($inbound) || Raw::int($inbound, 'inboundId') <= 0 || Raw::string($inbound, 'protocol') === '') {
                throw self::without('inbounds');
            }
            if (Raw::string($inbound, 'protocol') !== Protocol::XRAY_WIREGUARD) {
                $inbounds[Raw::int($inbound, 'inboundId')] = $inbound;
            }
        }

        return $inbounds;
    }

    /**
     * One inbound with its settings — every client's entry on it among them, so read only where one is needed.
     *
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function inbound(int $id): array
    {
        $this->inTime();
        $inbound = Raw::objectOf($this->client->get(self::INBOUNDS . "get/{$id}"));

        return Raw::int($inbound, 'id') === $id && Raw::json($inbound, 'settings') !== [] ? $inbound : throw self::without('inbound');
    }

    /**
     * The account's entry on one inbound as the panel keeps it, every field of it — a change sends it back whole, and what
     * it lacks is lost: a WireGuard device's keys, say —, and a Shadowsocks one's cipher.
     *
     * @param array{id: int, protocol: string, ...} $on
     * @param array<string, mixed> $row
     * @return array{entry: array<string, mixed>, method: string}
     * @throws ProviderException
     */
    private function entryOn(array $on, array $row): array
    {
        return $this->foundOn($on, $row) ?? throw new ProviderException('VPN-UI lists ' . Raw::string($row, 'email') . " on inbound {$on['id']}, whose settings do not have it.");
    }

    /**
     * entryOn(), null when the inbound's settings have none.
     *
     * @param array{id: int, protocol: string, ...} $on
     * @param array<string, mixed> $row
     * @return array{entry: array<string, mixed>, method: string}|null
     * @throws ProviderException
     */
    private function foundOn(array $on, array $row): ?array
    {
        $email = Raw::string($row, 'email');
        $settings = Raw::json($this->inbound($on['id']), 'settings');
        foreach (Raw::objectsOf($settings['clients'] ?? null) as $entry) {
            if (self::same(Raw::string($entry, 'email'), $email)) {
                $method = Raw::string($entry, 'method');

                return ['entry' => $entry, 'method' => $method !== '' ? $method : Raw::string($settings, 'method')];
            }
        }

        return null;
    }

    /**
     * An entry whose WireGuard keys are left out, for the panel to make new ones.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private static function keyless(string $protocol, array $entry): array
    {
        return in_array($protocol, Protocol::KEYED, true) ? array_diff_key($entry, array_flip(Protocol::KEYS)) : $entry;
    }

    /**
     * The inbounds an account is on: each one's id and protocol, and what the panel knows the account by there.
     *
     * @param array<string, mixed> $row
     * @return list<array{id: int, protocol: string, identity: string}>
     */
    private static function memberships(array $row): array
    {
        return array_map(static fn(array $on): array => ['id' => Raw::int($on, 'inboundId'), 'protocol' => Raw::string($on, 'protocol'), 'identity' => Raw::string($on, 'clientId')], Raw::objectsOf($row['memberships'] ?? null));
    }

    /**
     * The account's entry a change is written on: of the inbounds a write can name (anchors()), the first that has it on
     * — one switched off for it alone would say that of the whole account —, or the first when none does.
     *
     * @param array<string, mixed> $row
     * @return array{on: array{id: int, protocol: string, identity: string}, entry: array<string, mixed>, method: string}
     * @throws ProviderException
     */
    private function held(array $row): array
    {
        $seats = [];
        foreach (self::anchors($row) as $on) {
            $seats[] = $seat = ['on' => $on] + $this->entryOn($on, $row);
            if (Raw::bool($seat['entry'], 'enable')) {
                return $seat;
            }
        }

        return $seats[0];
    }

    /**
     * The inbounds a change of the account can be written on, the best first: one of Xray's before any other, as its
     * process learns of a client by that write alone; to renew credentials, Shadowsocks's last, whose key may be that
     * inbound's own.
     *
     * @param array<string, mixed> $row
     * @return non-empty-list<array{id: int, protocol: string, identity: string}>
     * @throws VpnUiApiException for an account on no inbound, or one no path can name
     */
    private static function anchors(array $row, bool $renewing = false): array
    {
        $memberships = self::memberships($row);
        if ($memberships === []) {
            throw VpnUiApiException::parked();
        }
        $place = static fn(array $on): int => match (true) {
            $on['protocol'] === Protocol::SHADOWSOCKS => $renewing ? 2 : 0,
            Protocol::inXray($on['protocol']) => 0,
            default => 1,
        };
        $addressable = array_values(array_filter($memberships, self::addressable(...)));
        usort($addressable, static fn(array $a, array $b): int => $place($a) <=> $place($b));

        return $addressable !== [] ? $addressable : throw VpnUiApiException::unaddressed();
    }

    /**
     * The inbounds of an account whose clients Xray's process keeps.
     *
     * @param array<string, mixed> $row
     * @return list<array{id: int, protocol: string, identity: string}>
     */
    private static function inXray(array $row): array
    {
        return array_values(array_filter(self::memberships($row), static fn(array $on): bool => Protocol::inXray($on['protocol'])));
    }

    /**
     * Whether an entry's password is a Shadowsocks 2022 key: its inbound's own, which the account neither gives nor takes.
     *
     * @param array{on: array{protocol: string, ...}, method: string, ...} $seat
     */
    private static function hasOwnKey(array $seat): bool
    {
        return $seat['on']['protocol'] === Protocol::SHADOWSOCKS && Secrets::isKeyed($seat['method']);
    }

    /**
     * Whether a path can name the account on that inbound: the panel takes the credential it knows it by as one part of
     * the address, and a slash in it, encoded too, makes that another route.
     *
     * @param array{identity: string, ...} $on
     */
    private static function addressable(array $on): bool
    {
        return $on['identity'] !== '' && !str_contains($on['identity'], '/');
    }

    /**
     * The accounts whose name, comment, subscription id or an inbound's name has `$search` in it — all of them without
     * one —, page by page, the oldest first: a new one goes last. A list that changed its length while it was read may have
     * passed one over, so it is not taken for whole: the caller then asks for each on its own.
     *
     * @return \Generator<int, array<string, mixed>>
     * @throws UnsupportedOperationException when it changed meanwhile, or past `$pages`
     * @throws ProviderException
     */
    private function rows(string $search = '', #[\SensitiveParameter] ?string $carried = null, int $pages = self::MAX_PAGES): \Generator
    {
        $total = null;
        $read = 0;
        for ($page = 1; $page <= $pages; $page++) {
            $answer = Raw::objectOf($this->client->get(self::LIST, ['page' => $page, 'size' => self::PAGE_SIZE, 'sort' => 'oldest'] + ($search !== '' ? ['search' => $search] : []), $carried));
            $rows = PanelHttp::rows($answer, 'rows');
            $now = $answer['total'] ?? null;
            if (!is_int($now)) {
                throw self::without('number of clients');
            }
            if ($now !== ($total ??= $now)) {
                throw new UnsupportedOperationException('VPN-UI\'s clients changed while they were listed; they are read one by one.');
            }
            foreach ($rows as $row) {
                yield $row;
            }
            $read += count($rows);
            if ($read >= $total) {
                return;
            }
            if ($rows === []) {
                throw self::without('rest of the clients');
            }
        }

        throw new UnsupportedOperationException(sprintf('The VPN-UI panel lists more than %d clients; they are read one by one.', $pages * self::PAGE_SIZE));
    }

    /**
     * The account `$name`, by the panel's search and then its whole name; null when there is none — for a super admin, the
     * one the panel hides none from.
     *
     * @return array<string, mixed>|null
     * @throws ProviderException
     */
    private function account(string $name): ?array
    {
        foreach ($this->rows($name) as $row) {
            if (self::same(Raw::string($row, 'email'), $name)) {
                return $row;
            }
        }
        $this->superAdmin();

        return null;
    }

    /**
     * @return array<string, mixed>
     * @throws NotFoundException when the panel has none
     * @throws ProviderException
     */
    private function existing(string $name): array
    {
        return $this->account($name) ?? throw self::missing($name);
    }

    /**
     * Held to a super admin, by a route no one else is answered.
     *
     * @throws AuthenticationException for any other admin
     * @throws ProviderException
     */
    private function superAdmin(): void
    {
        try {
            $permissions = $this->client->get(self::SUPER);
        } catch (VpnUiApiException $e) {
            throw AuthenticationException::insufficientScope($e->panelMessage, self::HINT_SUPER);
        }
        if (Raw::string(Raw::objectsOf($permissions)[0] ?? [], 'slug') === '') {
            throw self::without('permissions');
        }
    }

    /**
     * Whether the panel's subscription server is on, and what a subscription id is put after: its own answer to its pages,
     * made of its settings — its reverse proxy's address, or its domain (else the host the shop reaches the panel by), port
     * and path.
     *
     * @return array{on: bool, base: string}
     * @throws ProviderException
     */
    private function subscriptions(): array
    {
        if ($this->subscriptions === null) {
            $settings = Raw::objectOf($this->client->getByPost(self::SETTINGS));
            if (!array_key_exists('subEnable', $settings)) {
                throw self::without('settings');
            }
            $this->subscriptions = ['on' => Raw::bool($settings, 'subEnable'), 'base' => rtrim(Raw::string($settings, 'subURI'), '/') . '/'];
        }

        return $this->subscriptions;
    }

    /**
     * The account a write left, as the panel has it now: the write was done, so a failure of this read is one after it.
     *
     * @throws ProviderException
     */
    private function readBack(string $name): ClientInfo
    {
        try {
            return $this->clientOf($this->existing($name));
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /**
     * The account read after the write that made it, as the contract's client: its link may need the panel's settings, and
     * a failure of that read is one after the write.
     *
     * @param array<string, mixed> $row
     * @throws ProviderException
     */
    private function answered(array $row): ClientInfo
    {
        try {
            return $this->clientOf($row);
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /**
     * An account as the contract's client. A frozen one — the panel's own word for one switched off with its time kept —
     * reads as waiting with that time, and one that had no end as having none.
     *
     * @param array<string, mixed> $row
     */
    private function clientOf(array $row, ?bool $online = null, ?\DateTimeImmutable $lastOnlineAt = null): ClientInfo
    {
        $enabled = Raw::bool($row, 'enable');
        $ends = max(-PHP_INT_MAX, Raw::int($row, 'expiryTime'));

        return new ClientInfo(
            name: Raw::string($row, 'email'),
            enabled: $enabled,
            uploadBytes: self::counter($row, 'up'),
            downloadBytes: self::counter($row, 'down'),
            totalBytes: Raw::int($row, 'totalGB'),
            expiry: !$enabled && $ends === self::FROZEN_ENDLESS ? Expiry::never() : ExpiryTime::toExpiry($ends),
            subscriptionUrl: $this->linkOf(Raw::string($row, 'subId')),
            online: $online,
            lastOnlineAt: $lastOnlineAt,
            ipLimit: max(0, Raw::int($row, 'limitIp')),
        );
    }

    /** The link the panel serves for a subscription id; none without one, or with its subscription server off. */
    private function linkOf(string $subId): ?string
    {
        if ($subId === '') {
            return null;
        }
        ['on' => $on, 'base' => $base] = $this->subscriptions();

        return $on ? $this->connection->subscriptionLink($base . rawurlencode($subId)) : null;
    }

    /**
     * A counter of the panel's, held to where two of them add up to an integer still.
     *
     * @param array<string, mixed> $raw
     */
    private static function counter(array $raw, string $key): int
    {
        return max(0, min(Raw::int($raw, $key), PHP_INT_MAX >> 1));
    }

    /** A new subscription id: letters and digits, as it is a part of the link. */
    private static function subscriptionId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * `$value` unless it is the account's own name, which is no secret.
     *
     * @param array<string, mixed> $row
     */
    private static function secretOf(array $row, string $value): string
    {
        return self::same($value, Raw::string($row, 'email')) ? '' : $value;
    }

    /** Whether two names are one account's, as the panel compares them. */
    private static function same(string $one, string $other): bool
    {
        return self::folded($one) === self::folded($other);
    }

    private static function folded(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /**
     * The `settings` field a client's entry is sent in.
     *
     * @param array<string, mixed> $entry
     */
    private static function settings(array $entry): string
    {
        return self::json(['clients' => [$entry]]);
    }

    /** @param array<string, mixed> $value */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * A read's content as the list it should be, null Go's empty one. Another product's content in the same envelope is no
     * list: read as an empty one, it would say that every inbound is gone.
     *
     * @return list<mixed>
     * @throws UnexpectedResponseException
     */
    private static function listed(mixed $content, string $what): array
    {
        $list = $content ?? [];

        return is_array($list) && array_is_list($list) ? $list : throw self::without($what);
    }

    private static function without(string $what): UnexpectedResponseException
    {
        return new UnexpectedResponseException(200, "an answer without the {$what}", hint: VpnUiClient::HINT_NOT_API);
    }

    private static function missing(string $name): NotFoundException
    {
        return new NotFoundException("VPN-UI has no client \"{$name}\".");
    }
}
