<?php

declare(strict_types=1);

namespace App\Modules\Providers\Exceptions;

/**
 * The panel's answer is larger than the shop reads (`most` bytes, PanelHttp::ANSWER_MOST) — a wrong address serving a
 * file, a panel answering without end —: refused before it is read, and the transfer stopped where the transport can.
 */
final class ResponseTooLargeException extends ProviderException
{
    public function __construct(public readonly int $most)
    {
        parent::__construct(sprintf('The panel\'s answer is larger than %d MiB; it was not read.', intdiv($most, 1024 * 1024)));
    }

    /**
     * An answer came, past the request: a write it followed may have been done — unless it answered a read before the
     * write was sent (beforeWrite()).
     */
    public function mayHaveBeenDone(): bool
    {
        return !$this->sentNoWrite();
    }
}
