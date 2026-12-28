<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgDashboard;

use App\Core\Scheduling\Budget;
use App\Core\Support\Sleeper;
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
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;
use Psr\Log\LoggerInterface;

/**
 * ProviderInterface for WGDashboard panels (WgDashboardClient::FLOOR and later), on WgDashboardClient — the client of one
 * server's panel, built by WgDashboardDriver::connect().
 *
 * The shop's inbounds are the panel's configurations, keyed by their name, and a client is one peer in one of them. The
 * panel makes its keys and picks its address. A configuration nothing can be sold on is listed as off, saying why
 * (Unsellable); an AmneziaWG one is never read for clients either.
 *
 * **A name is not unique there** and no route takes one, nor tells of one peer alone: each call reads the peers of a
 * whole configuration, and finds the client by its name (named()). Of several by one name it is the one that carries the
 * shop's record.
 *
 * **A peer has no quota and no end of its own**: the panel holds it to both by jobs (PeerJob), which are gone once they
 * ran. So what was sold is kept in the peer's notes too (PeerRecord), and a read goes by both (sold()). A term from the
 * first connection the panel cannot hold: it is written as the deadline that far from now.
 *
 * **A change takes several writes** (settle()): the new jobs, then the record, then the old jobs deleted. Until the
 * record the peer reads as it was before, and is held to it, so a change that broke off is made again whole.
 *
 * **This is the one connector whose reads write** (mend(), from listClients() and findClient(), but for a person's
 * screen). The panel drops a job for good once it failed to find its peer more than ten times in all, which a
 * configuration that does not load for half an hour comes to: its peers then run without a limit, nothing on the panel or
 * in the shop ends them, and only a read can notice. So a read that meets such a peer puts the jobs of its record back,
 * and takes away what a change that broke off left.
 *
 * **A peer that is switched off (restricted) can be changed by no route** but the one that lets it back in. So a change
 * of one lets it in, writes, and shuts it out again: for that moment its customer can connect.
 */
final class WgDashboardProvider implements ProviderInterface
{
    /** What an AmneziaWG tunnel's inbound speaks (InboundInfo::$protocol). */
    public const AMNEZIA = 'amneziawg';

    private const CONFIGURATIONS = '/api/getWireguardConfigurations';
    private const JOB = '/api/PeerScheduleJob';

    /** How many times a configuration whose list changes under the read is read before that is given up (gone()). */
    private const LOOKS = 4;

    /** The pause between two of them. */
    private const PAUSE_MICROSECONDS = 500_000;

    /**
     * The most of its timeouts one call to a panel may last: how long the shop holds a service for one
     * (ProvisioningService::holdSeconds()).
     */
    private const TIMEOUTS_A_CALL = 8;

    /** What a change may take past that before one of its jobs is called left behind, in seconds (isOld()). */
    private const BUSY_MARGIN = 120;

    /**
     * How long one read goes on mending, in seconds: less than the fifteen a server's turn of the scheduler begins with
     * (Scheduler::RUN_SECONDS), as the sync has the answer to write down after it. The rest is for the next read.
     */
    private const MEND_SECONDS = 10.0;

    /**
     * How old, in seconds, the panel's word on a peer may be as it is mended. Only the list of its whole configuration
     * says it, which takes a panel of thousands of peers seconds: read for each, few would be mended in a turn.
     */
    private const LOOK_SECONDS = 1.0;

    /** The pause before a peer that lacks its jobs is looked at once more: a change at work makes one just then. */
    private const MEND_PAUSE_MICROSECONDS = 2_000_000;

    /**
     * How often a peer whose making broke off within the panel is looked for, and the pause between: it lists its rows
     * anew every ten seconds.
     */
    private const SWEEPS = 4;
    private const SWEEP_PAUSE_MICROSECONDS = 4_000_000;

    /** @var array<string, array{string, string}> The configuration and the key of each peer found or made, by its name */
    private array $known = [];

    /**
     * The names listClients() left out last as their limits were not put back, each until it is asked for once.
     *
     * @var array<string, true>
     */
    private array $leftLost = [];

    /** The panel's clock as last measured, for this client's life; null before that. */
    private ?PanelClock $clock = null;

    /** How many writes this client had done (settle()). */
    private int $writes = 0;

    /**
     * The ids of the jobs this client sent to be made, whatever came of it (mend()).
     *
     * @var list<string>
     */
    private array $jobsSent = [];

    /** Whether it was logged that the panel's clock is wrong (addJob()). */
    private bool $toldOfClock = false;

    /** When the time of the call at work is up (write()). */
    private float $stops = PHP_FLOAT_MAX;

    /**
     * @param \Closure(): list<string> $tunnels The WireGuard tunnels the shop knows of this panel, by name: one of them the
     *                                          panel does not list was not loaded, and its clients are not gone (gone())
     */
    public function __construct(
        private readonly WgDashboardClient $client,
        private readonly PanelConnection $connection,
        private readonly LoggerInterface $logger,
        private readonly Sleeper $sleeper,
        private readonly \Closure $tunnels,
    ) {}

    /**
     * The panel's version, which it tells a stranger too — but none that comes with a wrong key; then its configurations,
     * which only a key it takes is told. There is one kind of key, which may do everything. A panel without a
     * configuration that can be sold on is refused, for the reason of the first.
     */
    public function testConnection(): void
    {
        $version = $this->client->get('/api/getDashboardVersion');
        if (!is_string($version)) {
            throw new UnexpectedResponseException(200, 'an answer without a version', hint: WgDashboardClient::HINT_NOT_API);
        }
        $configurations = $this->configurations();
        if (preg_match('/^v?(\d+\.\d+(?:\.\d+)*)/', $version, $number) !== 1 || version_compare($number[1], WgDashboardClient::FLOOR, '<')) {
            throw WgDashboardApiException::tooOld($version, WgDashboardClient::FLOOR);
        }
        if ($configurations === []) {
            throw WgDashboardApiException::noConfigurations();
        }
        $settings = $this->peerSettings();
        $reasons = array_map(static fn(array $tunnel): ?Unsellable => Unsellable::of($tunnel, $settings), $configurations);
        // One of its own settings is easier put right than a tunnel of another kind.
        $others = array_values(array_filter($reasons, static fn(?Unsellable $why): bool => $why !== Unsellable::Amnezia));
        if (!in_array(null, $reasons, true)) {
            throw WgDashboardApiException::nothingToSell($others[0] ?? Unsellable::Amnezia);
        }
    }

    /**
     * The host's readings, and as the core the panel itself: running while one of its tunnels is up.
     */
    public function status(): PanelStatus
    {
        $host = Raw::objectOf($this->client->get('/api/systemStatus'));
        $memory = Raw::nullableArray(Raw::array($host, 'Memory'), 'VirtualMemory');
        $cpu = Raw::nullableArray($host, 'CPU');
        if ($memory === null || $cpu === null) {
            throw new UnexpectedResponseException(200, 'an answer without the host\'s readings', hint: WgDashboardClient::HINT_NOT_API);
        }
        $configurations = $this->configurations();
        // The host may list one disk's parts, or a container's mounts of one disk: the largest is the one that fills.
        $disk = array_reduce(Raw::objectsOf($host['Disks'] ?? null), static fn(array $most, array $disk): array => Raw::int($disk, 'total') > Raw::int($most, 'total') ? $disk : $most, []);

        return new PanelStatus(
            cpuPercent: Raw::float($cpu, 'cpu_percent'),
            memoryUsedBytes: max(0, Raw::int($memory, 'total') - Raw::int($memory, 'available')),
            memoryTotalBytes: Raw::int($memory, 'total'),
            diskUsedBytes: Raw::int($disk, 'used'),
            diskTotalBytes: Raw::int($disk, 'total'),
            coreState: array_filter($configurations, static fn(array $tunnel): bool => Raw::bool($tunnel, 'Status')) !== [] ? CoreState::Running : CoreState::Stopped,
            coreName: 'WGDashboard',
            coreVersion: Raw::line($this->client->get('/api/getDashboardVersion')),
            connections: array_sum(array_map(static fn(array $tunnel): int => Raw::int($tunnel, 'ConnectedPeers'), $configurations)),
        );
    }

    /**
     * Every configuration, with what it speaks in its name: a customer needs another app for AmneziaWG. One nothing can
     * be sold on is off, with the reason after its name. A panel that lists none is a failure: it may have loaded none, and
     * the shop would switch off every inbound it knows.
     */
    public function listInbounds(): array
    {
        $configurations = $this->loaded();
        $settings = $this->peerSettings();

        return array_map(static function (array $tunnel) use ($settings): InboundInfo {
            $name = Raw::string($tunnel, 'Name');
            $amnezia = Raw::string($tunnel, 'Protocol') === 'awg';
            $speaks = $amnezia ? 'AmneziaWG' : 'WireGuard';
            $described = mb_substr(trim(Raw::string(Raw::array($tunnel, 'Info'), 'Description')), 0, 100);
            $called = $described !== '' ? "{$described} ({$name}, {$speaks})" : "{$name} ({$speaks})";
            $why = Unsellable::of($tunnel, $settings);
            $port = Raw::int($tunnel, 'ListenPort');

            return new InboundInfo(
                key: $name,
                tag: $name,
                remark: $why !== null ? "\u{2068}{$called}\u{2069} — {$why->label()}" : $called,
                enabled: $why === null && Raw::bool($tunnel, 'Status'),
                protocol: $amnezia ? self::AMNEZIA : 'wireguard',
                port: $port > 0 ? $port : null,
                clientCount: Raw::int($tunnel, 'TotalPeers'),
            );
        }, $configurations);
    }

    /** Its customers get a file: the panel has no subscription, and its share page is not one. */
    public function servesSubscriptions(): bool
    {
        return false;
    }

    /**
     * Every peer read, for the name (taken: refused here, as the panel lets two share one); then the peer made, with
     * notes that say it is not finished, and settled (settle()). Whatever fails once it is there takes it back.
     *
     * The panel picks the address before it writes the peer, two requests at a time: two sales at once may get one, and
     * the later leaves the earlier without any. So the peer is looked at among the others at last (alone()).
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        $keys = array_values(array_unique($inboundKeys));
        if (count($keys) !== 1) {
            throw new \InvalidArgumentException('A WGDashboard peer lives in one configuration: pass exactly one\'s name.');
        }
        [$quota, $end] = self::limits($spec);
        $this->begin();
        $tunnels = array_column(ProviderException::readBefore(fn(): array => $this->configurations()), null, 'Name');
        if (!isset($tunnels[$keys[0]])) {
            throw WgDashboardApiException::missingConfiguration($keys[0]);
        }
        // Asked as it is now: an address or a setting may have changed since the server's inbounds were read.
        $why = Unsellable::of($tunnels[$keys[0]], $tunnels[$keys[0]]['Protocol'] === 'awg' ? [] : ProviderException::readBefore(fn(): array => $this->peerSettings()));
        if ($why !== null) {
            throw WgDashboardApiException::unsellable($keys[0], $why);
        }
        $names = self::wireguard(array_values($tunnels));
        if (ProviderException::readBefore(fn(): array => self::byName($this->peersOf(...$names), $spec->name)) !== []) {
            throw WgDashboardApiException::taken($spec->name);
        }

        $notes = (new PeerRecord($quota, $end, $spec->enabled ? PeerRecord::NEW : PeerRecord::OFF))->in('', $spec->comment);
        $path = '/api/addPeers/' . rawurlencode($keys[0]);
        try {
            $answer = $this->client->post($path, ['name' => $spec->name, 'notes' => $notes]);
        } catch (WgDashboardApiException $e) {
            throw $e->brokeOff() ? $this->swept($keys[0], $spec->name, $notes, $e) : $e;
        }
        $made = Raw::objectsOf($answer)[0] ?? [];
        if (Raw::string($made, 'id') === '' || Raw::string($made, 'name') !== $spec->name) {
            throw (new UnexpectedResponseException(200, 'an answer without the peer made', hint: WgDashboardClient::HINT_NOT_API))->afterWrite();
        }

        $peer = Peer::of($keys[0], $made, restricted: false);
        try {
            [$peer, $others] = $this->settle($peer, $quota, $end, $spec->enabled ? PeerRecord::ON : PeerRecord::OFF, null, fresh: true);
            $this->alone($peer, $others, $names);
            $client = self::clientOf($peer, null);
        } catch (ProviderException $e) {
            throw $this->takeBack($peer) ? $e->beforeWrite() : $e->afterWrite();
        }
        $this->known[$spec->name] = [$peer->configuration, $peer->id];

        return $client;
    }

    /** The peer read, then settled to the limits (settle()): a record a person broke is written anew by it. */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        [$quota, $end] = self::limits($spec);
        $peer = $this->before($spec->name);

        [$peer] = $this->settle($peer, $quota, $end, $spec->enabled ? PeerRecord::ON : PeerRecord::OFF, $spec->comment);

        return ProviderException::afterwards(static fn(): ClientInfo => self::clientOf($peer, null));
    }

    public function rotateClientCredentials(string $name): ClientInfo
    {
        throw new UnsupportedOperationException('WGDashboard knows a peer by its public key, and gives it no other.');
    }

    /**
     * On: the peer read, then settled to what it was sold. One that is on already is left alone while the jobs its record
     * names are there; those the panel dropped are made again. One ended by its numbers stays shut out: it is on, and its
     * numbers say it ended.
     */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $peer = $this->before($name);
        if (!$enabled) {
            $this->switchOff($peer);

            return;
        }
        if (!$peer->restricted && !PeerRecord::isIn($peer->notes())) {
            return;
        }
        $sold = ProviderException::readBefore(static fn(): PeerRecord => self::sold($peer));
        $this->settle($peer, $sold->quota, $sold->end, PeerRecord::ON, null);
    }

    /**
     * Off, whatever the peer's record says: it is shut out though the record is broken or gone, and though the panel
     * refuses the notes that say who did it — support and the meter must be able to stop anyone. Its next switch on, or
     * its renewal, needs a record that can be read, or writes it anew.
     *
     * @throws ProviderException
     */
    private function switchOff(Peer $peer): void
    {
        try {
            $sold = self::sold($peer);
        } catch (WgDashboardApiException) {
            $sold = null;
        }
        if ($sold !== null) {
            try {
                $this->settle($peer, $sold->quota, $sold->end, PeerRecord::OFF, null);

                return;
            } catch (WgDashboardApiException $e) {
                $this->logger->warning('WGDashboard did not note that peer {name} of {configuration} is switched off; it is shut out all the same: {reason}', $this->about($peer) + ['reason' => $e->getMessage()]);
            }
            // Whatever that came to.
            [$peer] = $this->again($peer);
        }
        if (!$peer->restricted) {
            $this->restrict($peer);
        }
    }

    /**
     * The peer read, then deleted, its jobs with it. The panel's code fails on a peer that is restricted and deletes
     * nothing, so such a one is let in first — and shut out again when it is not deleted then.
     */
    public function deleteClient(string $name): void
    {
        $peer = $this->before($name);
        if ($peer->restricted) {
            $this->letIn($peer);
        }
        try {
            $this->remove($peer);
        } catch (ProviderException $e) {
            if ($peer->restricted) {
                $this->shutOutAgain($peer);
            }

            throw $e;
        }
        unset($this->known[$name]);
    }

    /**
     * Presence comes with the peer. One without the jobs of its record is given them back (mend()) — but not where the
     * read is for a person's screen (`$presence`): the bot answers one tap after another, so such a read neither writes
     * nor waits, and a peer it does not see is a failure, never "gone", which takes a second look.
     *
     * **One whose limits are lost and not put back is a failure too, to every reader** (limitsLost()): nothing ends it,
     * and told as used up or ended, its service would leave the sync's round, which alone would have ended it. A list
     * that left it so just now is not tried again here ($leftLost): the next turn does.
     */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        if (!$presence && isset($this->leftLost[$name])) {
            unset($this->leftLost[$name]);

            throw WgDashboardApiException::limitsLost();
        }
        $peer = $this->named($name, waits: !$presence);
        if ($peer === null) {
            return null;
        }
        $client = self::clientOf($peer, $presence ? $peer->isOnline() : null);
        if (!PeerRecord::isIn($peer->notes())) {
            // Not "sold without a limit": nothing holds it to one now, and nothing here says what it was sold.
            $this->logger->warning('Peer {name} of {configuration} on WGDashboard has no record of the shop\'s in its notes: it is read by the jobs it has, and one without jobs as unlimited; renew the service or change its limits to write one', $this->about($peer));
        }
        if ($presence ? self::hasLostLimits($peer) : $this->mend([$peer]) !== []) {
            throw WgDashboardApiException::limitsLost();
        }

        return $client;
    }

    /**
     * Every peer that has a name, the owner's own too; those without the jobs of their record are given them back
     * (mend()). One without a record is read by what holds it now — nothing, maybe, which is not "sold without a limit" —,
     * and how many there are is logged. One whose limits cannot be told, or are lost and not put back, and those of one
     * name of which none is known to be the shop's, are left out: the sync then asks for the name on its own, and is told
     * why.
     */
    public function listClients(): array
    {
        // The peers themselves are let go before mend() reads their list again: a small host has room for one.
        [$clients, $broken, $unrecorded] = $this->readAll();
        if ($unrecorded > 0) {
            $this->logger->warning('{count} peers on WGDashboard have no record of the shop\'s in their notes and are read by the jobs they have, one without jobs as unlimited; a service of the shop\'s among them gets its record back when it is renewed or its limits are changed', ['count' => $unrecorded]);
        }
        $this->leftLost = array_fill_keys(array_map(static fn(Peer $peer): string => $peer->name, $this->mend($broken)), true);

        return $this->leftLost === [] ? $clients : array_values(array_filter($clients, fn(ClientInfo $client): bool => !isset($this->leftLost[$client->name])));
    }

    /**
     * @return array{list<ClientInfo>, list<Peer>, int} Every client (listClients()), those of their peers mend() is for,
     *                                                  and how many have no record
     * @throws ProviderException
     */
    private function readAll(): array
    {
        $named = [];
        foreach ($this->peersOf(...self::wireguard($this->loaded())) as $peer) {
            if ($peer->name !== '') {
                // With its mark in front, a name in digits alone stays a string as an array's key.
                $named["@{$peer->name}"][] = $peer;
            }
        }
        $clients = $broken = [];
        $unrecorded = 0;
        foreach ($named as $peers) {
            try {
                $peer = self::shops($peers);
                $clients[] = self::clientOf($peer, null);
            } catch (WgDashboardApiException) {
                continue;
            }
            $unrecorded += PeerRecord::isIn($peer->notes()) ? 0 : 1;
            if ($this->isBroken($peer) || self::hasLostLimits($peer)) {
                $broken[] = $peer;
            }
        }

        return [$clients, $broken, $unrecorded];
    }

    /** A peer's file is no link, and the shop reads no key out of one a customer pastes: nobody is found by it. */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        return null;
    }

    /**
     * The peer read, then its counters set to zero — once it has used any. The panel shuts it out and lets it in again
     * for that and does not say whether it could, so it is read once more, and let in if it is not.
     *
     * One that was shut out is let in for it. Where its traffic was all that ended it, it stays in, held to the same
     * quota and end by new jobs; else it is shut out again.
     */
    public function resetClientTraffic(string $name): void
    {
        $peer = $this->before($name);
        if ($peer->used() === 0) {
            return;
        }
        $sold = ProviderException::readBefore(static fn(): PeerRecord => self::sold($peer));
        $runs = $peer->restricted && $sold->state === PeerRecord::ON && self::isUsedUp($peer, $sold->quota, null) && !self::hasEnded($sold->end);
        if ($peer->restricted) {
            $this->letIn($peer);
        }
        $done = false;
        try {
            $this->client->post('/api/resetPeerData/' . rawurlencode($peer->configuration), ['id' => $peer->id, 'type' => 'total']);
            $done = true;
            [$after] = $this->again($peer);
            if ($after->used() >= $peer->used()) {
                throw WgDashboardApiException::notKept();
            }
            if ($runs) {
                $this->settle($after, $sold->quota, $sold->end, PeerRecord::ON, null, fresh: true);
            } elseif ($peer->restricted !== $after->restricted) {
                $peer->restricted ? $this->restrict($peer) : $this->allow($peer);
            }
        } catch (ProviderException $e) {
            if ($peer->restricted) {
                $this->shutOutAgain($peer);
            }

            throw $done ? $e->afterWrite() : $e;
        }
    }

    /**
     * The peer read, then its file as the panel writes it, which its app takes as it is or as a QR code. None for a peer
     * that is shut out — the panel gives it none —, nor for one whose private key the panel does not have: a file
     * without it connects nobody.
     */
    public function configsOf(string $name): array
    {
        $peer = $this->named($name) ?? throw self::missing($name);
        if ($peer->restricted || !$peer->hasPrivateKey()) {
            return [];
        }
        $answer = Raw::objectOf($this->client->file('/api/downloadPeer/' . rawurlencode($peer->configuration), ['id' => $peer->id]));
        $file = Raw::string($answer, 'file');
        if (!str_contains($file, '[Interface]') || preg_match('/^PrivateKey\s*=\s*\S/m', $file) !== 1) {
            throw new UnexpectedResponseException(200, 'an answer without the peer\'s file', hint: WgDashboardClient::HINT_NOT_API);
        }

        return [ConfigFile::line("{$peer->name}.conf", $file) ?? throw WgDashboardApiException::fileNotCarried()];
    }

    /**
     * The peer brought to what is sold — its quota, its end, on or off — and its record with it. In this order, so that
     * a change that breaks off before its record reads as not made, and the old limits hold until then:
     *
     * 1. one that is shut out is let in, or no other route takes it;
     * 2. where it is to run: a job for the quota and one for the end. A job its record names that says the same already
     *    is kept — but for a peer that was shut out, whose jobs the panel may be about to drop (`$fresh`: nor any of a
     *    peer just made, or just counted afresh);
     * 3. the notes, with the record of all this;
     * 4. every other job that holds it to a quota or an end deleted — an old one would end a renewed service —, or,
     *    where it is not to run — switched off, or ended by its numbers —, the peer shut out;
     * 5. read back, and held to what was sent (keeps()): a job that is still there is deleted once more first, as the
     *    panel may say of a live one that it has none (PeerJobs.deleteJob() looks in a list another thread fills anew).
     *
     * One that is as asked already is written nothing. A peer let in for a change that then fails is shut out again.
     *
     * Until it is deleted an old job is in force beside the new ones, and one that is due may run just then: the peer is
     * shut out in the middle of its renewal, or right after it. So one that is to run and is found out is let in and
     * settled once more, with jobs of its own (`$again`).
     *
     * @param string $state PeerRecord::ON or OFF
     * @return array{Peer, list<Peer>} The peer afterwards, and every peer of its configuration as it was read back (none
     *                                 when nothing was written)
     * @throws ProviderException
     */
    private function settle(Peer $peer, int $quota, ?int $end, string $state, ?string $comment, bool $fresh = false, bool $again = false): array
    {
        $runs = $state === PeerRecord::ON && !self::isUsedUp($peer, $quota, $end);
        $record = self::recordOf($peer);
        if ($peer->restricted && !$runs && $record?->sellsAs(new PeerRecord($quota, $end, $state)) === true && $record->in($peer->notes(), $comment) === $peer->notes()) {
            return [$peer, []];
        }

        $before = $this->writes;
        try {
            if ($peer->restricted) {
                $this->write(fn() => $this->letIn($peer));
            }
            [$quotaJob, $endJob] = $runs ? $this->jobsFor($peer, $quota, $end, $fresh || $peer->restricted ? null : $record) : [null, null];
            $record = new PeerRecord($quota, $end, $state, $endJob->value ?? '', $quotaJob?->mark() ?? '', $endJob?->mark() ?? '');
            $notes = $record->in($peer->notes(), $comment);
            if ($notes !== $peer->notes()) {
                $this->write(fn() => $this->client->post('/api/updatePeerSettings/' . rawurlencode($peer->configuration), $peer->withNotes($notes)));
            }
            $right = array_values(array_filter([$quotaJob?->id, $endJob?->id]));
            if ($runs) {
                $this->dropOthers($peer, $right);
            } else {
                $this->write(fn() => $this->restrict($peer));
            }
            if ($this->writes === $before) {
                return [$peer, []];
            }

            return $this->readBack($peer, $record, $notes, $runs, $right);
        } catch (ProviderException $e) {
            $written = $this->writes !== $before;
            $out = $runs && !$again && $e instanceof WgDashboardApiException && ($written || $e->saysNoPeer()) ? $this->shutOutMeanwhile($peer) : null;
            if ($out === null) {
                throw $this->leftUnsettled($peer, $written, $e);
            }
            try {
                return $this->settle($out, $quota, $end, $state, $comment, fresh: true, again: true);
            } catch (ProviderException $e) {
                throw $written ? $e->afterWrite() : $e;
            }
        }
    }

    /**
     * The jobs a peer that is to run is held by (settle(), step 2), none for a limit it has not: those `$named` names that
     * say so already, else new ones.
     *
     * @param PeerRecord|null $named The peer's record, where its jobs may be kept
     * @return array{PeerJob|null, PeerJob|null} That of its quota, and that of its end
     * @throws ProviderException
     */
    private function jobsFor(Peer $peer, int $quota, ?int $end, ?PeerRecord $named): array
    {
        $jobs = PeerJob::of($peer->raw);
        $quotaJob = $endJob = null;
        if ($quota > 0) {
            $kept = $named !== null ? PeerJob::marked($jobs, PeerJob::QUOTA, $named->quotaJob) : null;
            $quotaJob = $kept?->bytes() === $quota ? $kept : $this->addJob($peer, PeerJob::quota($quota));
        }
        if ($end !== null) {
            $kept = $named?->end === $end ? PeerJob::marked($jobs, PeerJob::END, $named->endJob) : null;
            $endJob = $kept !== null && $kept->value === $named?->until ? $kept : $this->addEndJob($peer, $end);
        }

        return [$quotaJob, $endJob];
    }

    /**
     * The peer read back after its change, and held to what was sent (settle(), step 5).
     *
     * @param list<string> $right The ids of its own jobs
     * @return array{Peer, list<Peer>} It, and every peer of its configuration
     * @throws ProviderException
     */
    private function readBack(Peer $peer, PeerRecord $record, string $notes, bool $runs, array $right): array
    {
        [$after, $others] = $this->again($peer);
        if ($runs && $this->dropOthers($after, $right)) {
            $others = []; // Let go before the list is read again.
            [$after, $others] = $this->again($peer);
        }
        if (($runs && self::others($after, $right) !== []) || !self::keeps($after, $record, $notes, $runs)) {
            throw WgDashboardApiException::notKept();
        }

        return [$after, $others];
    }

    /** The failure of a change that stays broken off: a peer let in for it is shut out again once something was written. */
    private function leftUnsettled(Peer $peer, bool $written, ProviderException $e): ProviderException
    {
        if (!$written) {
            return $e;
        }
        if ($peer->restricted) {
            $this->shutOutAgain($peer);
        }

        return $e->afterWrite();
    }

    /** The peer as it is now if it was shut out in the middle of its change; null when it was not, or nobody can say. */
    private function shutOutMeanwhile(Peer $peer): ?Peer
    {
        if (Budget::now() > $this->stops) {
            return null;
        }
        try {
            [$now] = $this->again($peer);

            return $now->restricted ? $now : null;
        } catch (ProviderException) {
            return null;
        }
    }

    /**
     * A new job on the peer. The answer holds the job as the panel keeps it, with the moment it was made by the panel's
     * own clock, which is thereby measured.
     *
     * @throws ProviderException
     */
    private function addJob(Peer $peer, PeerJob $job): PeerJob
    {
        $this->jobsSent[] = $job->id;
        $answer = $this->write(fn() => $this->client->post(self::JOB, ['Configuration' => $peer->configuration, 'Peer' => $peer->id] + $job->fields()));
        foreach (Raw::objectsOf($answer) as $made) {
            if (Raw::string($made, 'JobID') === $job->id && Raw::string($made, 'Value') === $job->value) {
                $this->clock = PanelClock::measured(Raw::string($made, 'CreationDate'), $this->client->answeredAt(), now()->getTimestamp());
                $this->tellOfClock();

                return $job;
            }
        }

        throw new UnexpectedResponseException(200, 'an answer without the job made', hint: WgDashboardClient::HINT_NOT_API);
    }

    /** A warning, once, of a panel whose clock is wrong: its services end late, by whichever way it is. */
    private function tellOfClock(): void
    {
        $skew = $this->clock->skew ?? 0;
        if ($skew === 0 || $this->toldOfClock) {
            return;
        }
        $this->toldOfClock = true;
        $this->logger->warning($skew > 0
            ? 'The clock of WGDashboard\'s host is {seconds} seconds ahead of the shop\'s: ends are written later by as much, so nobody is cut off early; set that clock right'
            : 'The clock of WGDashboard\'s host is {seconds} seconds behind the shop\'s: its services end late by as much; set that clock right', ['seconds' => abs($skew)]);
    }

    /**
     * A new job that ends the peer at `$end`, by the panel's clock. The clock is measured by every job made; before that
     * the job is written by the one last measured — or, without one, by the clock furthest ahead there is —, and put
     * right at once when the panel's turns out to be another.
     *
     * @throws ProviderException
     */
    private function addEndJob(Peer $peer, int $end): PeerJob
    {
        $guess = $this->clock ?? PanelClock::furthest(now()->getTimestamp());
        $job = $this->addJob($peer, PeerJob::end($guess->local($end)));
        $right = $job->until($this->measured()->local($end));
        if ($right->value !== $job->value) {
            $this->write(fn() => $this->client->put(self::JOB, ['Configuration' => $peer->configuration, 'Peer' => $peer->id] + $right->fields()));
        }

        return $right;
    }

    /**
     * An end job in the place of the one the panel lost, which the record names by `$lost` ('' for a record that names
     * none). It says by its id which it stands for and what it was given, so it cannot be put right as addEndJob() does.
     *
     * With the clock not measured yet, a job under a name of its own measures it, and goes once the right one is there:
     * whatever breaks off, that first one — late by up to a day — stands for nothing, so the end still reads as lost, and
     * a later read tries again and deletes it (leftJobs()). A clock that changed since it was measured, minutes ago at
     * most, is met by a second job in that place, and the first deleted.
     *
     * @throws ProviderException
     */
    private function putEndBack(Peer $peer, int $end, string $lost): void
    {
        $guess = $this->clock;
        $first = PeerJob::end(($guess ?? PanelClock::furthest(now()->getTimestamp()))->local($end));
        $first = $this->addJob($peer, $guess !== null ? $first->inPlaceOf($lost) : $first);
        $right = $this->measured()->local($end);
        if ($guess === null || $right !== $first->value) {
            $this->addJob($peer, PeerJob::end($right)->inPlaceOf($lost));
            $this->write(fn() => $this->dropJob($peer, $first));
        }
    }

    /**
     * The panel's clock by the answer to the job just made.
     *
     * @throws UnexpectedResponseException when that did not say when it was
     */
    private function measured(): PanelClock
    {
        return $this->clock ?? throw new UnexpectedResponseException(200, 'a job without the moment it was made', hint: WgDashboardClient::HINT_NOT_API);
    }

    /**
     * Every job that holds the peer to a quota or an end but those with these ids, deleted; whether there was one.
     *
     * @param list<string> $ids
     * @throws ProviderException
     */
    private function dropOthers(Peer $peer, array $ids): bool
    {
        $others = self::others($peer, $ids);
        foreach ($others as $job) {
            $this->write(fn() => $this->dropJob($peer, $job));
        }

        return $others !== [];
    }

    /**
     * @param list<string> $ids
     * @return list<PeerJob> The peer's jobs on its quota and its end that are none of these
     */
    private static function others(Peer $peer, array $ids): array
    {
        return array_values(array_filter(PeerJob::of($peer->raw), static fn(PeerJob $job): bool => !in_array($job->id, $ids, true)));
    }

    /**
     * What a peer lacks of the jobs its record names put back, and the shop's jobs it does not name deleted, for each of
     * `$peers`: those that need it (isBroken()), let in — whoever did that —, their making finished, and no change of them
     * at work. The record stays as it is: a job put back says by its id which it stands for (PeerJob::inPlaceOf()).
     * Those past their end or their traffic come first, as they run unpaid; else in no order, so that one that keeps
     * failing holds up no other. It goes on for MEND_SECONDS, and ends with a call that found no panel. Whatever fails is
     * logged, and tried again by the next read. Answered are the peers whose limits are lost still, by the last look at
     * them: no reader is told of one as a client.
     *
     * **A renewal may run at the same time** — the sync that reads here holds no service —, and jobs of the old terms on
     * a peer just renewed would cut off a customer who paid. So:
     *
     * - A change at work shows by a job made within the time one call may last, and in its first moments by nothing: the
     *   peers are looked at once more after a pause, and one that has changed is left alone.
     * - The panel's word on a peer is at most LOOK_SECONDS old as it is mended: older, the peers are looked at again.
     * - Every look, and one at the very end, also holds each peer mended since the last to the record it was mended by
     *   (undo()). A renewal that wrote its record before that look is seen there; one that writes it later reads the
     *   peer back after that, and deletes every job that is not its own (settle()).
     *
     * **The pause is shorter than the panel keeps a list** (up to ten seconds, a write on the tunnel aside), and one it
     * built while another thread was reading its jobs shows peers without theirs, to every look. Such a peer is given its
     * jobs a second time: they say the same, so it is held to what it was sold, and the extra ones are deleted by a read
     * once they are old. Until then they end the peer at what it was sold, though the panel's owner had given it more.
     *
     * @param list<Peer> $peers
     * @return list<Peer>
     */
    private function mend(array $peers): array
    {
        $lost = array_column(array_filter($peers, self::hasLostLimits(...)), null, 'id');
        $broken = array_column(array_filter($peers, $this->isBroken(...)), null, 'id');
        if ($broken === []) {
            return array_values($lost);
        }
        $names = array_values(array_unique(array_map(static fn(Peer $peer): string => $peer->configuration, $broken)));
        $broken = $this->inTurn($broken);
        $this->sleeper->usleep(self::MEND_PAUSE_MICROSECONDS);
        $this->begin();
        $until = Budget::now() + self::MEND_SECONDS;

        $now = null;
        $lookedAt = 0.0;
        // The peers mended, each as it was then, with the ids of the jobs sent for it.
        $mended = [];
        foreach ($broken as $id => $was) {
            if (Budget::now() >= $until) {
                break;
            }
            if ($now === null || Budget::now() - $lookedAt > self::LOOK_SECONDS) {
                $lookedAt = Budget::now();
                $now = null; // Let go before the list is read again.
                $now = $this->look($names);
                if ($now === null) {
                    break;
                }
                $mended = $this->undo($mended, $now);
                // Those somebody else put right meanwhile: a change of theirs that ended, a peer shut out.
                $lost = array_filter($lost, static fn(Peer $peer): bool => self::hasLostLimits($now[$peer->id] ?? $peer));
            }
            $peer = $now[$id] ?? null;
            if ($peer === null || $peer->notes() !== $was->notes() || !$this->isBroken($peer)) {
                continue;
            }
            $sent = count($this->jobsSent);
            try {
                $this->mendOne($peer);
                unset($lost[$id]);
            } catch (ProviderException $e) {
                $this->logger->error('Peer {name} of {configuration} on WGDashboard runs without the limits it was sold, and they could not be put back; the next read tries again: {reason}', $this->about($peer) + ['reason' => $e->getMessage()]);
                if ($e->unavailable()) {
                    $until = 0.0;
                }
            }
            $ids = array_slice($this->jobsSent, $sent);
            if ($ids !== []) {
                $mended[$id] = [$peer, $ids];
            }
        }
        unset($now);
        $this->seeToMended($mended, $names);

        return array_values($lost);
    }

    /**
     * The last look after what was mended, and as many more as an undoing needs to be seen done.
     *
     * @param array<string, array{Peer, list<string>}> $mended
     * @param list<string> $names
     */
    private function seeToMended(array $mended, array $names): void
    {
        $missed = [];
        for ($look = 0; $mended !== [] && $look < self::LOOKS; $look++) {
            if ($look > 0) {
                $this->sleeper->usleep(self::PAUSE_MICROSECONDS);
            }
            $now = null; // Let go before the list is read again.
            $now = $this->look($names);
            if ($now === null) {
                continue;
            }
            $mended = $this->undo($mended, $now);
            foreach (array_diff_key($mended, $now) as $id => [$peer]) {
                // Missing once, it may be between the panel's two lists; missing twice, it is deleted.
                if (isset($missed[$id])) {
                    $this->logger->info('Peer {name} of {configuration} on WGDashboard was deleted while its limits were put back', $this->about($peer));
                    unset($mended[$id]);
                }
                $missed[$id] = true;
            }
        }
        foreach ($mended as [$peer]) {
            $this->logger->error('Peer {name} of {configuration} on WGDashboard was given back the limits of its record, and it could not be seen whether it was renewed meanwhile: look at it in the panel', $this->about($peer));
        }
    }

    /**
     * Peers mended, held to what the panel says of them after that. One whose record is still the one it was mended by is
     * done with. One whose record changed was changed at the same time: the jobs put back are of its old terms, and are
     * deleted by their ids, but for one the record names now — a renewal of the same quota keeps the job it finds —, and
     * where one of them ran already, the peer, which its record says is on and not used up, is let in first. Its record
     * and its new jobs are left as that change made them.
     *
     * @param array<string, array{Peer, list<string>}> $mended Each with the ids of the jobs sent for it
     * @param array<string, Peer> $now
     * @return array<string, array{Peer, list<string>}> Those still to be seen right by another look
     */
    private function undo(array $mended, array $now): array
    {
        $open = [];
        foreach ($mended as $id => [$was, $ids]) {
            $peer = $now[$id] ?? null;
            if ($peer === null) {
                $open[$id] = [$was, $ids]; // Deleted, or between the panel's two lists just now.

                continue;
            }
            $record = self::recordOf($peer);
            if ($record == self::recordOf($was)) {
                continue;
            }
            $listed = array_values(array_filter(PeerJob::of($peer->raw), static fn(PeerJob $job): bool => in_array($job->id, $ids, true)));
            $cut = $peer->restricted && count($listed) < count($ids) && $record?->state === PeerRecord::ON && !self::isUsedUp($peer, $record->quota, $record->end);
            if ($record !== null) {
                $named = self::namedIds($listed, $record);
                $listed = array_filter($listed, static fn(PeerJob $job): bool => !in_array($job->id, $named, true));
            }
            if ($listed === [] && !$cut) {
                continue;
            }
            if ($peer->restricted && !$cut) {
                continue; // Switched off by that change: its next one deletes every job but its own.
            }
            $open[$id] = [$was, $ids];
            try {
                if ($cut) {
                    $this->allow($peer);
                }
                foreach ($listed as $job) {
                    $this->dropJob($peer, $job);
                }
                $this->logger->warning('Peer {name} of {configuration} on WGDashboard was renewed or changed while its old limits were put back: they were taken off it again', $this->about($peer));
            } catch (ProviderException $e) {
                $this->logger->error('Peer {name} of {configuration} on WGDashboard was renewed or changed while its old limits were put back, and they could not be taken off it: {reason}', $this->about($peer) + ['reason' => $e->getMessage()]);
            }
        }

        return $open;
    }

    /**
     * Every peer of these configurations by its key; null, and an error in the log, when the panel cannot be asked.
     *
     * @param list<string> $names
     * @return array<string, Peer>|null
     */
    private function look(array $names): ?array
    {
        try {
            return array_column($this->peersOf(...$names), null, 'id');
        } catch (ProviderException $e) {
            $this->logger->error('WGDashboard could not be asked again about peers that run without their limits: {reason}', ['reason' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Those past their end or their traffic first; each kind in no order.
     *
     * @param array<string, Peer> $broken
     * @return array<string, Peer>
     */
    private function inTurn(array $broken): array
    {
        $keys = array_keys($broken);
        shuffle($keys);
        $unpaid = [];
        foreach ($keys as $id) {
            $record = self::recordOf($broken[$id]);
            $unpaid[$id] = $record !== null && self::isUsedUp($broken[$id], $record->quota, $record->end) ? 0 : 1;
        }
        asort($unpaid);

        return array_replace($unpaid, $broken);
    }

    /** @throws ProviderException */
    private function mendOne(Peer $peer): void
    {
        $record = PeerRecord::read($peer->notes());
        if ($record === null) {
            return;
        }
        [$quota, $end] = self::missingJobs($peer, $record);
        if ($quota) {
            $this->addJob($peer, PeerJob::quota($record->quota)->inPlaceOf($record->quotaJob));
        }
        if ($end && $record->end !== null) {
            $this->putEndBack($peer, $record->end, $record->endJob);
        }
        $left = $this->leftJobs($peer, $record);
        foreach ($left as $job) {
            $this->write(fn() => $this->dropJob($peer, $job));
        }
        $this->logger->warning('Peer {name} of {configuration} on WGDashboard was not held to what it was sold: {back} jobs of its limits were put back, {left} left by a change that broke off deleted', $this->about($peer) + ['back' => (int) $quota + (int) $end, 'left' => count($left)]);
    }

    /**
     * Whether a peer that is in lacks a job of its record, or has one of the shop's it does not name — and no change of
     * it is at work.
     */
    private function isBroken(Peer $peer): bool
    {
        $record = self::heldTo($peer);
        if ($record === null) {
            return false;
        }
        foreach (self::unnamedJobs($peer, $record) as $job) {
            if (!$this->isOld($job)) {
                return false;
            }
        }

        return in_array(true, self::missingJobs($peer, $record), true) || $this->leftJobs($peer, $record) !== [];
    }

    /** Whether a peer that is in lacks a job of its record, a change of it at work or not. */
    private static function hasLostLimits(Peer $peer): bool
    {
        $record = self::heldTo($peer);

        return $record !== null && in_array(true, self::missingJobs($peer, $record), true);
    }

    /** The record whose limits the panel is to hold the peer to; null for one that is out, not finished or not told. */
    private static function heldTo(Peer $peer): ?PeerRecord
    {
        $record = $peer->restricted ? null : self::recordOf($peer);

        return $record?->state === PeerRecord::NEW ? null : $record;
    }

    /** @return array{bool, bool} Whether the job of its quota, and that of its end, is gone though the record has the limit */
    private static function missingJobs(Peer $peer, PeerRecord $record): array
    {
        $jobs = PeerJob::of($peer->raw);

        return [
            $record->quota > 0 && PeerJob::marked($jobs, PeerJob::QUOTA, $record->quotaJob) === null,
            $record->end !== null && PeerJob::marked($jobs, PeerJob::END, $record->endJob) === null,
        ];
    }

    /** @return list<PeerJob> The shop's jobs the record does not name, left by a change that is long over */
    private function leftJobs(Peer $peer, PeerRecord $record): array
    {
        return array_values(array_filter(self::unnamedJobs($peer, $record), $this->isOld(...)));
    }

    /** @return list<PeerJob> The shop's jobs the record does not name */
    private static function unnamedJobs(Peer $peer, PeerRecord $record): array
    {
        $jobs = PeerJob::of($peer->raw);
        $named = self::namedIds($jobs, $record);

        return array_values(array_filter($jobs, static fn(PeerJob $job): bool => $job->madeAt() !== null && !in_array($job->id, $named, true)));
    }

    /**
     * @param list<PeerJob> $jobs
     * @return list<string|null> The ids among `$jobs` of the two the record names, null for one that is not there
     */
    private static function namedIds(array $jobs, PeerRecord $record): array
    {
        return [PeerJob::marked($jobs, PeerJob::QUOTA, $record->quotaJob)?->id, PeerJob::marked($jobs, PeerJob::END, $record->endJob)?->id];
    }

    /** Whether a job was made before any change still at work can have begun. */
    private function isOld(PeerJob $job): bool
    {
        return now()->getTimestamp() - (int) $job->madeAt() > $this->connection->timeout * self::TIMEOUTS_A_CALL + self::BUSY_MARGIN;
    }

    /** @return array{name: string, configuration: string} What a log line names a peer by */
    private function about(Peer $peer): array
    {
        return ['name' => $peer->name, 'configuration' => $peer->configuration];
    }

    /** A job off the peer; one the panel dropped by itself meanwhile is gone already. */
    private function dropJob(Peer $peer, PeerJob $job): void
    {
        try {
            $this->client->delete(self::JOB, ['JobID' => $job->id, 'Configuration' => $peer->configuration, 'Peer' => $peer->id]);
        } catch (WgDashboardApiException $e) {
            if (!$e->saysNoJob()) {
                throw $e;
            }
        }
    }

    /** Let the peer in: it leaves the panel's list of restricted ones, with its counters and notes. */
    private function allow(Peer $peer): void
    {
        $this->client->post('/api/allowAccessPeers/' . rawurlencode($peer->configuration), ['peers' => [$peer->id]]);
    }

    /**
     * allow() as the first step of a change. One whose answer was lost may be done, and the change stops there: the peer
     * is shut out again, or it would run with no job to hold it.
     */
    private function letIn(Peer $peer): void
    {
        try {
            $this->allow($peer);
        } catch (ProviderException $e) {
            if ($e->mayHaveBeenDone()) {
                $this->shutOutAgain($peer);
            }

            throw $e;
        }
    }

    /** Shut the peer out: its key opens the tunnel no more. */
    private function restrict(Peer $peer): void
    {
        $this->client->post('/api/restrictPeers/' . rawurlencode($peer->configuration), ['peers' => [$peer->id]]);
    }

    private function remove(Peer $peer): void
    {
        $this->client->post('/api/deletePeers/' . rawurlencode($peer->configuration), ['peers' => [$peer->id]]);
    }

    /**
     * A peer let in for a change that failed, shut out as it was. One try: the failure of the change is what is told. One
     * that stays in runs without its limits until a read puts its jobs back (mend()).
     */
    private function shutOutAgain(Peer $peer): void
    {
        try {
            $this->restrict($peer);
        } catch (ProviderException $e) {
            $this->logger->error('Peer {name} of {configuration} on WGDashboard was let in for a change that failed, and could not be shut out again: {reason}', $this->about($peer) + ['reason' => $e->getMessage()]);
        }
    }

    /** Whether a peer just made is deleted again. The panel's code fails on one that is shut out: it is let in then. */
    private function takeBack(Peer $peer): bool
    {
        try {
            $this->remove($peer);

            return true;
        } catch (WgDashboardApiException) {
            try {
                $this->allow($peer);
                $this->remove($peer);

                return true;
            } catch (ProviderException) {
                return false;
            }
        } catch (ProviderException) {
            return false;
        }
    }

    /**
     * The failure of a new peer whose making broke off within the panel, which writes its row first and undoes nothing.
     * The row is in no list yet: addPeers() stops before it reads its peers again, which its thread does within ten
     * seconds while the tunnel is up. So it is looked for a while, by the name and the notes it was sent with — another by
     * its name is somebody else's, made meanwhile —, and deleted. One that does not show — the tunnel is down, say — may
     * come up later, holding its name and address: the failure then says that it may be there, and the shop looks for it
     * again by itself.
     */
    private function swept(string $configuration, string $name, string $notes, WgDashboardApiException $e): WgDashboardApiException
    {
        try {
            for ($look = 0; $look < self::SWEEPS; $look++) {
                if ($look > 0) {
                    $this->sleeper->usleep(self::SWEEP_PAUSE_MICROSECONDS);
                }
                foreach (self::byName($this->peersOf($configuration), $name) as $peer) {
                    if ($peer->notes() === $notes) {
                        $this->remove($peer);

                        return $e->beforeWrite();
                    }
                }
            }
        } catch (ProviderException) {
            // Asked again by the shop.
        }

        return $e->afterWrite();
    }

    /**
     * Whether a peer just made has its name and its address to itself. Two sales at once may both have found the name
     * free, or been given one address — the one written later then takes it from the other, whose row says so. The panel
     * tells no order of the two, so each that sees it gives way, and is made again.
     *
     * @param list<Peer> $others The peers of its configuration, itself among them
     * @param list<string> $names The configurations clients are read from
     * @throws ProviderException
     */
    private function alone(Peer $peer, array $others, array $names): void
    {
        $addresses = $peer->addresses();
        $clashes = $addresses === [];
        foreach ($others as $other) {
            $clashes = $clashes || ($other->id !== $peer->id && array_intersect($addresses, $other->addresses()) !== []);
        }
        if ($clashes) {
            throw WgDashboardApiException::addressClash();
        }
        $named = count(self::byName($others, $peer->name));
        if (count($names) > 1) {
            // Every configuration's peers by name alone; those shut out are not in it.
            $all = Raw::objectOf($this->client->get('/api/clients/allConfigurationsPeers'));
            if (!array_key_exists($peer->configuration, $all)) {
                throw new UnexpectedResponseException(200, 'an answer without the peers of each configuration', hint: WgDashboardClient::HINT_NOT_API);
            }
            foreach ($all as $configuration => $peers) {
                $named += (string) $configuration === $peer->configuration || !in_array((string) $configuration, $names, true) ? 0 : count(array_filter(Raw::objectsOf($peers), static fn(array $other): bool => Raw::string($other, 'name') === $peer->name));
            }
        }
        if ($named > 1) {
            throw WgDashboardApiException::taken($peer->name);
        }
    }

    /**
     * The peer `$name`, or null when the panel has none: in the configuration it was last found in, then in all. That it
     * has none takes a second look a moment later (gone()): where nobody waits for one (`$waits`), it is a failure.
     *
     * @throws WgDashboardApiException when several have the name and the shop's is not known among them, or nobody can say
     * @throws ProviderException
     */
    private function named(string $name, bool $waits = true): ?Peer
    {
        if (isset($this->known[$name])) {
            [$configuration, $id] = $this->known[$name];
            try {
                foreach ($this->peersOf($configuration) as $peer) {
                    if ($peer->id === $id && $peer->name === $name) {
                        return $peer;
                    }
                }
            } catch (WgDashboardApiException) {
                // The configuration was renamed or deleted: the search says.
            }
            unset($this->known[$name]);
        }

        [$found, $ids] = $this->lookedFor($name, self::wireguard($this->loaded()));
        if ($found === []) {
            $found = $waits ? $this->gone($name, $ids) : throw WgDashboardApiException::notSeen();
        }
        if ($found === []) {
            return null;
        }
        $peer = self::shops($found);
        $this->known[$name] = [$peer->configuration, $peer->id];

        return $peer;
    }

    /**
     * The peers by that name after all, where a first read, of the peers with these keys, had none; empty once that is
     * certain, as "gone" is final to the shop. Three things may hide a peer that is there, without a word:
     *
     * - The panel lists a tunnel only once it loaded its file: none whose file it could not read, or whose folder was not
     *   mounted as it started. So every tunnel the shop knows must be listed (notLoaded()).
     * - It empties its list of restricted peers and fills it again while others read it (getRestrictedPeers()), and a peer
     *   being let in is for a moment in neither. So it is asked again until it lists the same peers twice running.
     * - It keeps its list of the others for up to ten seconds, one an error cut short too (getPeers()), so two looks may
     *   agree on what is wrong. So no peer of the tunnels' own files, which are read at each call, may be missing.
     *
     * @param list<string> $ids
     * @return list<Peer>
     * @throws WgDashboardApiException when that never comes to be certain
     * @throws ProviderException
     */
    private function gone(string $name, array $ids): array
    {
        for ($look = 1; $look < self::LOOKS; $look++) {
            $names = $this->everyTunnel();
            $this->sleeper->usleep(self::PAUSE_MICROSECONDS);
            [$found, $now] = $this->lookedFor($name, $names);
            if ($found !== [] || ($now === $ids && array_diff($this->idsInFiles($names), $now) === [])) {
                return $found;
            }
            $ids = $now;
        }

        throw WgDashboardApiException::notWhole();
    }

    /**
     * One look at these configurations for a peer by that name. The peers' keys alone are kept of it: a small host has
     * room for one list of thousands of them, not for two.
     *
     * @param list<string> $names
     * @return array{list<Peer>, list<string>} Those by the name, and the keys of all, in order
     * @throws ProviderException
     */
    private function lookedFor(string $name, array $names): array
    {
        $peers = $this->peersOf(...$names);
        $ids = array_map(static fn(Peer $peer): string => $peer->id, $peers);
        sort($ids);

        return [self::byName($peers, $name), $ids];
    }

    /**
     * The names of the configurations clients are read from, every one the shop knows among them.
     *
     * @return list<string>
     * @throws WgDashboardApiException when one is missing
     * @throws ProviderException
     */
    private function everyTunnel(): array
    {
        $configurations = $this->loaded();
        $missing = array_values(array_diff(($this->tunnels)(), array_column($configurations, 'Name')));

        return $missing === [] ? self::wireguard($configurations) : throw WgDashboardApiException::notLoaded($missing);
    }

    /**
     * The keys of the peers in the files of these configurations, as the panel itself reads them (getPeers(): no line
     * with a `#` or a `;` in it). Those shut out are in none.
     *
     * @param list<string> $names
     * @return list<string>
     * @throws ProviderException
     */
    private function idsInFiles(array $names): array
    {
        $ids = [];
        foreach ($names as $name) {
            $file = Raw::string(Raw::objectOf($this->client->file('/api/getWireguardConfigurationRawFile', ['configurationName' => $name])), 'content');
            if (!str_contains($file, '[Interface]')) {
                throw new UnexpectedResponseException(200, 'an answer without the configuration\'s file', hint: WgDashboardClient::HINT_NOT_API);
            }
            preg_match_all('/^PublicKey[ \t]*=[ \t]*([^\s#;]+)[ \t\r]*$/m', $file, $keys);
            array_push($ids, ...$keys[1]);
        }

        return $ids;
    }

    /**
     * The peer `$name`, read before a write on it: a failure of the read sent no write. The time of the call starts here,
     * and what the last list said of its limits holds no longer ($leftLost).
     *
     * @throws NotFoundException when the panel has none
     * @throws ProviderException
     */
    private function before(string $name): Peer
    {
        $this->begin();
        unset($this->leftLost[$name]);

        return ProviderException::readBefore(fn(): Peer => $this->named($name) ?? throw self::missing($name));
    }

    /**
     * The peer read again after a change, with every peer of its configuration; a list that is being filled anew is
     * asked for again (gone()).
     *
     * @return array{Peer, list<Peer>}
     * @throws ProviderException
     */
    private function again(Peer $peer): array
    {
        for ($look = 0; $look < self::LOOKS; $look++) {
            if ($look > 0) {
                $this->sleeper->usleep(self::PAUSE_MICROSECONDS);
            }
            $peers = []; // Let go before the list is read again.
            $peers = $this->peersOf($peer->configuration);
            foreach ($peers as $one) {
                if ($one->id === $peer->id) {
                    return [$one, $peers];
                }
            }
        }

        throw WgDashboardApiException::notWhole();
    }

    /**
     * Every peer of these configurations.
     *
     * @return list<Peer>
     * @throws ProviderException
     */
    private function peersOf(string ...$configurations): array
    {
        $peers = [];
        foreach ($configurations as $configuration) {
            array_push($peers, ...$this->peersIn($configuration));
        }

        return $peers;
    }

    /**
     * Every peer of one configuration. One in both lists is on its way out: it is restricted. A list too long for this
     * host is every client's failure: they are found in it alone.
     *
     * @return list<Peer>
     * @throws ProviderException
     */
    private function peersIn(string $configuration): array
    {
        try {
            $answer = Raw::objectOf($this->client->get('/api/getWireguardConfigurationInfo', ['configurationName' => $configuration]));
        } catch (ResponseTooLargeException $e) {
            throw $e->findsClients();
        }
        $peers = [];
        foreach (['configurationPeers' => false, 'configurationRestrictedPeers' => true] as $list => $restricted) {
            foreach (PanelHttp::rows($answer, $list) as $raw) {
                $peer = Peer::of($configuration, $raw, $restricted);
                $peers[$peer->id] = $peer;
            }
        }

        return array_values($peers);
    }

    /**
     * The panel's configurations; an answer that is no list of them is not the panel's.
     *
     * @return list<array<string, mixed>>
     * @throws ProviderException
     */
    private function configurations(): array
    {
        $answer = $this->client->get(self::CONFIGURATIONS);
        $configurations = Raw::objectsOf($answer);
        foreach ($configurations as $tunnel) {
            if (Raw::string($tunnel, 'Name') === '' || !in_array($tunnel['Protocol'] ?? null, ['wg', 'awg'], true)) {
                $answer = null;
            }
        }

        return is_array($answer) && array_is_list($answer) ? $configurations : throw new UnexpectedResponseException(200, 'an answer that is no list of configurations', hint: WgDashboardClient::HINT_NOT_API);
    }

    /**
     * The panel's configurations, at least one: a panel that lists none may have loaded none, and nobody is read as gone
     * from it.
     *
     * @return non-empty-list<array<string, mixed>>
     * @throws WgDashboardApiException when it lists none
     * @throws ProviderException
     */
    private function loaded(): array
    {
        return $this->configurations() ?: throw WgDashboardApiException::noneLoaded();
    }

    /**
     * The names of the configurations clients are read from: the WireGuard ones. Nothing is sold on an AmneziaWG one,
     * whose list may be half empty as it is read.
     *
     * @param list<array<string, mixed>> $configurations
     * @return list<string>
     */
    private static function wireguard(array $configurations): array
    {
        return array_map(strval(...), array_keys(array_column($configurations, 'Protocol', 'Name'), 'wg', true));
    }

    /**
     * The panel's settings for its peers. The answer holds all its settings, its database's password among them: only
     * these are kept.
     *
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function peerSettings(): array
    {
        return Raw::nullableArray(Raw::objectOf($this->client->get('/api/getDashboardConfiguration')), 'Peers')
            ?? throw new UnexpectedResponseException(200, 'an answer without the settings of its peers', hint: WgDashboardClient::HINT_NOT_API);
    }

    /** One call's time starts: as much of it as is left for its last request to run out (write()). */
    private function begin(): void
    {
        $this->stops = Budget::now() + $this->connection->timeout * (self::TIMEOUTS_A_CALL - 1);
    }

    /**
     * One write of a change (settle()), counted once it is done. None is begun that could outlast the shop's hold on the
     * service.
     *
     * @template T
     * @param \Closure(): T $write
     * @return T
     * @throws ProviderException
     */
    private function write(\Closure $write): mixed
    {
        if (Budget::now() > $this->stops) {
            throw WgDashboardApiException::tooSlow();
        }
        $answer = $write();
        $this->writes++;

        return $answer;
    }

    /**
     * The limits as the panel's jobs can hold them: a term from the first connection as the deadline that far from now.
     *
     * @return array{int, int|null} Bytes (0: none), and unix seconds (null: no end)
     */
    private static function limits(ClientSpec $spec): array
    {
        $end = $spec->expiry->endFrom(now()->getTimestamp());
        if ($end !== null && ($end < 0 || $end > PeerRecord::LAST_END)) {
            throw new \InvalidArgumentException('A WGDashboard job ends a peer between the years 1970 and 9999.');
        }

        return [max(0, $spec->totalBytes), $end];
    }

    /**
     * What was sold: the peer's record, and what its jobs say of it.
     *
     * **A job the record names wins where it says otherwise**: it is what the panel holds the peer to, and only the
     * panel's owner can have changed it — the shop makes a new job for a new limit, and records it last. A changed end
     * is off the panel's clock by as much as the one the shop wrote. **Where that job is gone the record stands**: it
     * ran, or the panel dropped it from a peer that was shut out, and a service used up would read as one without a
     * limit. A job the record does not name, of the owner's or of a change that broke off, says nothing here.
     *
     * A peer without a record is one the shop did not make. Its quota is what its jobs say; an end it cannot be told —
     * by a clock never measured — and one that is shut out, whose jobs may be gone, are failures.
     *
     * @throws WgDashboardApiException when that cannot be told
     */
    private static function sold(Peer $peer): PeerRecord
    {
        $record = PeerRecord::read($peer->notes());
        $jobs = PeerJob::of($peer->raw);
        if ($record === null) {
            $quotas = [];
            foreach ($jobs as $job) {
                $bytes = $job->field === PeerJob::QUOTA ? $job->bytes() : null;
                $quotas[] = $bytes ?? throw WgDashboardApiException::unrecorded();
            }
            if ($peer->restricted) {
                throw WgDashboardApiException::unrecorded();
            }

            return new PeerRecord($quotas === [] ? 0 : min($quotas), null, PeerRecord::ON);
        }

        $quota = PeerJob::marked($jobs, PeerJob::QUOTA, $record->quotaJob)?->bytes();
        $end = PeerJob::marked($jobs, PeerJob::END, $record->endJob);
        $written = PeerJob::momentOf($record->until);
        $ends = $end?->wasChanged($record->until) === true ? $end->moment() : null;

        return new PeerRecord(
            $quota ?? $record->quota,
            $ends !== null && $written !== null && $record->end !== null ? max(0, min($ends - ($written - $record->end), PeerRecord::LAST_END)) : $record->end,
            $record->state,
            $record->until,
            $record->quotaJob,
            $record->endJob,
        );
    }

    /** The peer's record, to write another from; null for none, and for one a person broke. */
    private static function recordOf(Peer $peer): ?PeerRecord
    {
        try {
            return PeerRecord::read($peer->notes());
        } catch (WgDashboardApiException) {
            return null;
        }
    }

    /** Whether a peer read back is as it was settled: its notes, in or out, and in with the jobs its record names. */
    private static function keeps(Peer $peer, PeerRecord $record, string $notes, bool $runs): bool
    {
        if ($peer->notes() !== $notes) {
            return false;
        }
        if (!$runs) {
            return $peer->restricted;
        }
        if ($peer->restricted) {
            // Its end came, or its traffic ran out, since: the panel was quick to see it.
            return self::isUsedUp($peer, $record->quota, $record->end);
        }
        $jobs = PeerJob::of($peer->raw);

        return ($record->quota === 0 || PeerJob::marked($jobs, PeerJob::QUOTA, $record->quotaJob)?->bytes() === $record->quota)
            && ($record->end === null || PeerJob::marked($jobs, PeerJob::END, $record->endJob)?->value === $record->until);
    }

    private static function isUsedUp(Peer $peer, int $quota, ?int $end): bool
    {
        return ($quota > 0 && $peer->used() >= $quota) || self::hasEnded($end);
    }

    private static function hasEnded(?int $end): bool
    {
        return $end !== null && $end <= now()->getTimestamp();
    }

    /**
     * The peer as the contract's client. One that is in is on, whoever let it in — but a peer whose making never came to
     * its end is off: nothing holds it to its limits, and it is no sale. One that is shut out is off too, unless its
     * numbers say why: ended by them it is on, as on every panel.
     *
     * @throws WgDashboardApiException when what was sold cannot be told (sold())
     */
    private static function clientOf(Peer $peer, ?bool $online): ClientInfo
    {
        $sold = self::sold($peer);

        return new ClientInfo(
            name: $peer->name,
            enabled: $peer->restricted ? $sold->state === PeerRecord::ON && self::isUsedUp($peer, $sold->quota, $sold->end) : $sold->state !== PeerRecord::NEW,
            uploadBytes: $peer->uploaded(),
            downloadBytes: $peer->downloaded(),
            totalBytes: $sold->quota,
            expiry: $sold->end !== null ? Expiry::at(new \DateTimeImmutable("@{$sold->end}")) : Expiry::never(),
            online: $online,
            lastOnlineAt: $peer->lastOnlineAt(),
        );
    }

    /**
     * @param list<Peer> $peers
     * @return list<Peer>
     */
    private static function byName(array $peers, string $name): array
    {
        return array_values(array_filter($peers, static fn(Peer $peer): bool => $peer->name === $name));
    }

    /**
     * The shop's among the peers of one name: the only one, or the only one with a record. One alone is taken without a
     * record too — a service brought in from another bot has none until its first change, and "gone" would be final.
     *
     * @param non-empty-list<Peer> $peers
     * @throws WgDashboardApiException when that is none, or several
     */
    private static function shops(array $peers): Peer
    {
        if (count($peers) === 1) {
            return $peers[0];
        }
        $recorded = array_values(array_filter($peers, static fn(Peer $peer): bool => PeerRecord::isIn($peer->notes())));

        return count($recorded) === 1 ? $recorded[0] : throw WgDashboardApiException::twoByName();
    }

    private static function missing(string $name): NotFoundException
    {
        return new NotFoundException("WGDashboard has no peer \"{$name}\".");
    }
}
