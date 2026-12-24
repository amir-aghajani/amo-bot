<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\DTO;

/**
 * A client about to be made on a panel for a sale or a free test, as it is written down before the panel is asked
 * (Services\KeptClients): enough to know it there by its name, and to hand it over as it was sold.
 */
final readonly class KeptClient
{
    /**
     * @param array{total_bytes: int, deadline: int|null, pending: int|null, ip_limit: int} $terms What the panel is sent
     * @param bool $package Whether making it buys a package with the owner's credit there
     * @param array<string, mixed> $row What the sale decides itself on the service's row, as JSON keeps it
     * @param array<string, mixed> $given What it writes on its order
     * @param bool $said Whether the owner was told that it may be there
     */
    public function __construct(
        public int $server,
        public string $name,
        public int $sentAt,
        public array $terms,
        public bool $enabled,
        public bool $package,
        public array $row = [],
        public array $given = [],
        public bool $said = false,
    ) {}

    /** @param array<string, mixed> $kept toArray()'s */
    public static function of(array $kept): self
    {
        $terms = $kept['terms'];

        return new self(
            (int) $kept['server'],
            (string) $kept['name'],
            (int) $kept['sent_at'],
            ['total_bytes' => (int) $terms['total_bytes'], 'deadline' => $terms['deadline'], 'pending' => $terms['pending'], 'ip_limit' => (int) $terms['ip_limit']],
            (bool) $kept['enabled'],
            (bool) $kept['package'],
            $kept['row'],
            $kept['given'],
            (bool) $kept['said'],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(bool $said = false): array
    {
        return [
            'server' => $this->server,
            'name' => $this->name,
            'sent_at' => $this->sentAt,
            'terms' => $this->terms,
            'enabled' => $this->enabled,
            'package' => $this->package,
            'row' => $this->row,
            'given' => $this->given,
            'said' => $said || $this->said,
        ];
    }
}
