<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgDashboard;

use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\Raw;
use App\Support\Traffic;

/**
 * A peer as WGDashboard lists it (Peer.py), and the configuration it is in. The panel keeps the peers it restricted —
 * switched off — in a list of their own, and most of its routes know none of them.
 */
final class Peer
{
    /**
     * What is kept of the object the panel answers: all that is read here and by PeerJob::of(). The panel repeats the
     * whole tunnel in every peer, and a list has thousands of them.
     */
    private const KEPT = ['private_key' => true, 'preshared_key' => true, 'DNS' => true, 'allowed_ip' => true, 'endpoint_allowed_ip' => true, 'mtu' => true, 'keepalive' => true, 'notes' => true, 'status' => true, 'latest_handshake' => true, 'total_receive' => true, 'cumu_receive' => true, 'total_sent' => true, 'cumu_sent' => true, 'jobs' => true];

    /**
     * @param array<string, mixed> $raw Of the panel's answer (KEPT): its private key too, so never logged
     */
    private function __construct(
        public readonly string $configuration,
        /** Switched off on the panel. */
        public readonly bool $restricted,
        /** Its public key, by which every route takes it. */
        public readonly string $id,
        public readonly string $name,
        public readonly array $raw,
    ) {}

    /**
     * @param array<string, mixed> $raw
     * @throws UnexpectedResponseException for an object without a peer's key or name
     */
    public static function of(string $configuration, array $raw, bool $restricted): self
    {
        $id = Raw::string($raw, 'id');
        if ($id === '' || !array_key_exists('name', $raw)) {
            throw new UnexpectedResponseException(200, 'a peer without its key or name', hint: WgDashboardClient::HINT_NOT_API);
        }

        return new self($configuration, $restricted, $id, Raw::string($raw, 'name'), array_intersect_key($raw, self::KEPT));
    }

    public function notes(): string
    {
        return Raw::string($this->raw, 'notes');
    }

    /** What its customer sent, in bytes: what the server received. */
    public function uploaded(): int
    {
        return $this->bytes('receive');
    }

    /** What its customer got, in bytes. */
    public function downloaded(): int
    {
        return $this->bytes('sent');
    }

    public function used(): int
    {
        return $this->uploaded() + $this->downloaded();
    }

    /** Whether the panel has the private key its file needs; a peer brought in from outside may have none there. */
    public function hasPrivateKey(): bool
    {
        return Raw::string($this->raw, 'private_key') !== '';
    }

    /** Whether it shook hands within three minutes, as the panel itself tells (getPeersLatestHandshake()). */
    public function isOnline(): bool
    {
        return !$this->restricted && Raw::string($this->raw, 'status') === 'running';
    }

    /**
     * Its last handshake: the panel gives how long ago that was, as Python writes a span ("3 days, 4:05:06"). None for a
     * peer that is restricted: the panel stops counting then.
     */
    public function lastOnlineAt(): ?\DateTimeImmutable
    {
        if ($this->restricted || preg_match('/^(?:(\d{1,6}) days?, )?(\d{1,2}):(\d\d):(\d\d)\z/', Raw::string($this->raw, 'latest_handshake'), $ago) !== 1) {
            return null;
        }

        return new \DateTimeImmutable('@' . (now()->getTimestamp() - (int) $ago[1] * 86400 - (int) $ago[2] * 3600 - (int) $ago[3] * 60 - (int) $ago[4]));
    }

    /**
     * The addresses its tunnel sends to it, as networks; empty once another peer took them (the panel then says "N/A").
     *
     * @return list<string>
     */
    public function addresses(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', Raw::string($this->raw, 'allowed_ip'))), static fn(string $network): bool => filter_var(strtok($network, '/'), FILTER_VALIDATE_IP) !== false));
    }

    /**
     * What the panel's change of a peer takes, all of it as it is but the notes: a field left out is an error there.
     *
     * @return array<string, mixed>
     */
    public function withNotes(string $notes): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'private_key' => Raw::string($this->raw, 'private_key'),
            'preshared_key' => Raw::string($this->raw, 'preshared_key'),
            'DNS' => Raw::string($this->raw, 'DNS'),
            'allowed_ip' => Raw::string($this->raw, 'allowed_ip'),
            'endpoint_allowed_ip' => Raw::string($this->raw, 'endpoint_allowed_ip'),
            // Numbers there: a word becomes 0, and none at all (null) is refused or an error.
            'mtu' => Raw::int($this->raw, 'mtu'),
            'keepalive' => Raw::int($this->raw, 'keepalive'),
            'notes' => $notes,
        ];
    }

    /** The two counters of a direction — since the tunnel last started, and before that —, which the panel keeps in GiB. */
    private function bytes(string $direction): int
    {
        // Each held to a part of what an integer holds: the four of a peer still add up to one.
        $counted = fn(string $counter): float => max(0.0, min(Raw::float($this->raw, $counter) * Traffic::GIGABYTE, PHP_INT_MAX / 8));

        return (int) round($counted("total_{$direction}") + $counted("cumu_{$direction}"));
    }
}
