<?php

declare(strict_types=1);

namespace App\Modules\Providers\DTO;

/**
 * A client as the panel reports it: its limits, its live counters, and what the panel hands its customer — the
 * subscription link, and a username and password where it gives them. Its configs are asked for apart
 * (ProviderInterface::configsOf()).
 */
final class ClientInfo
{
    public readonly Expiry $expiry;

    public function __construct(
        public readonly string $name,
        public readonly bool $enabled,
        public readonly int $uploadBytes = 0,
        public readonly int $downloadBytes = 0,
        /** 0 = unlimited. */
        public readonly int $totalBytes = 0,
        ?Expiry $expiry = null,
        /** The full link client apps subscribe to; null = the panel serves none for this client. */
        public readonly ?string $subscriptionUrl = null,
        /** Connected right now; null = the panel cannot tell, or was not asked (ProviderInterface::findClient()). */
        public readonly ?bool $online = null,
        public readonly ?\DateTimeImmutable $lastOnlineAt = null,
        /**
         * Its concurrent IPs — or its devices, where the panel's own device limit holds it (Remnawave; Zagros by its
         * server's choice) —, 0 = unlimited; null = the panel keeps no such limit, or its listing does not say it
         * (Rebecca's).
         */
        public readonly ?int $ipLimit = null,
        /** The username and password its customer signs in with, on a panel that gives them (Capabilities::$credentials). */
        public readonly ?Credentials $credentials = null,
    ) {
        $this->expiry = $expiry ?? Expiry::never();
    }

    /**
     * What it used in all, up and down. Counters a panel gave past what a whole number holds add up to the largest one:
     * an absurd answer is never a failure of the shop's arithmetic.
     */
    public function usedBytes(): int
    {
        $up = $this->uploadBytes;
        $down = $this->downloadBytes;
        if ($down > 0 && $up > PHP_INT_MAX - $down) {
            return PHP_INT_MAX;
        }
        if ($down < 0 && $up < PHP_INT_MIN - $down) {
            return PHP_INT_MIN;
        }

        return $up + $down;
    }
}
