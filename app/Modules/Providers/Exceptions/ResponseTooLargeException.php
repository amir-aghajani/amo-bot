<?php

declare(strict_types=1);

namespace App\Modules\Providers\Exceptions;

/**
 * The panel's answer is larger than the shop reads (`most` bytes: PanelHttp::most(), by the memory PHP has left) — a list
 * too long for this host, a wrong address serving a file, a panel answering without end —: refused before it is read, and
 * the transfer stopped where the transport can.
 */
final class ResponseTooLargeException extends ProviderException
{
    /** Set by findsClients(). */
    private bool $findsClients = false;

    public function __construct(public readonly int $most)
    {
        parent::__construct(sprintf('The panel\'s answer is larger than %d MiB; it was not read.', intdiv($most, 1024 * 1024)));
    }

    /**
     * It was the whole list a panel's clients are found in, one or all (S-UI, Hiddify): no call about a client works, so
     * the server is unavailable() and says so, whichever call met it. Elsewhere a list too large is that list's alone.
     */
    public function findsClients(): static
    {
        $this->findsClients = true;

        return $this;
    }

    public function unavailable(): bool
    {
        return $this->findsClients;
    }

    /** An answer came, past the request: a write it followed may have been done. */
    protected function leavesWriteOpen(): bool
    {
        return true;
    }
}
