<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\DTO;

use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Subscriptions\Models\ServerMigration;

/**
 * A move past the point of no return, as it is written down on its service (`subscriptions.moving`) before the old client
 * is deleted: the new client, and what the move writes that its panel cannot say again — enough for whoever comes after a
 * process that died there to point the service at it (ProvisioningService::settleMove()). Once it is, what is still kept is
 * that its customer is to be sent the new link (landed()), until they were.
 */
final readonly class KeptMove
{
    /**
     * @param int $server The server moved to
     * @param string $name The new client's name there
     * @param int $prior What the traffic count used on the clients before it (`prior_used_bytes`)
     * @param int $counter Its bytes as it was made, a metered service's cursor
     * @param string|null $link The link it was made with: a panel may show it only then, as it may the username and password
     * @param int $leftover Its row among the clients a move may leave behind (MigrationLeftover), gone once it is the service's
     * @param int|null $job The bulk move it is part of
     * @param bool $tell Whether the customer is sent the new link
     * @param int|null $landedAt When the service was pointed at it, its customer still to be told (a timestamp); null before
     * @param int|null $owedSince When a move before it landed, the customer not told of that one either; null for none
     * @param bool $lost Whether the owner was told that the service's client is on neither server
     */
    public function __construct(
        public int $server,
        public string $name,
        public int $prior,
        public int $counter,
        public ?string $link,
        public ?string $username,
        #[\SensitiveParameter]
        public ?string $password,
        public int $leftover,
        public ?int $job,
        public bool $tell,
        public ?int $landedAt = null,
        public ?int $owedSince = null,
        public bool $lost = false,
    ) {}

    public static function to(int $server, ClientInfo $client, int $prior, int $counter, int $leftover, ?ServerMigration $job, ?int $owedSince): self
    {
        return new self($server, $client->name, $prior, $counter, $client->subscriptionUrl, $client->credentials?->username, $client->credentials?->password, $leftover, $job?->id, $owedSince !== null || ($job->notify ?? true), owedSince: $owedSince);
    }

    /** @param array<string, mixed>|null $kept toArray()'s, as the service keeps it; null for none */
    public static function of(?array $kept): ?self
    {
        return $kept === null ? null : new self(
            (int) $kept['server'],
            (string) $kept['name'],
            (int) $kept['prior'],
            (int) $kept['counter'],
            $kept['link'],
            $kept['username'],
            $kept['password'],
            (int) $kept['leftover'],
            $kept['job'],
            (bool) $kept['tell'],
            $kept['landedAt'] ?? null,
            $kept['owedSince'] ?? null,
            $kept['lost'] ?? false,
        );
    }

    /** The service is at its new client, and its customer is still to be told: nothing the row has by now is kept twice. */
    public function landed(int $at): self
    {
        return new self($this->server, $this->name, $this->prior, $this->counter, null, null, null, $this->leftover, $this->job, true, $at);
    }

    /** Since when the customer is to be told of a move that landed, this one or one before it; null when they were. */
    public function owed(): ?int
    {
        return $this->landedAt ?? $this->owedSince;
    }

    /** What stays kept once this move is let go, the service where it was: a move before it to be told of; null for none. */
    public function letGo(): ?self
    {
        return $this->owedSince === null ? null : $this->landed($this->owedSince);
    }

    /** The service's client is on neither server, and the owner was told. */
    public function lost(): self
    {
        return new self($this->server, $this->name, $this->prior, $this->counter, $this->link, $this->username, $this->password, $this->leftover, $this->job, $this->tell, $this->landedAt, $this->owedSince, true);
    }

    /** The username and password it was made with, `$read` — as its panel shows them now — first. */
    public function credentials(?Credentials $read): Credentials
    {
        return new Credentials($read->username ?? $this->username, $read->password ?? $this->password);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
