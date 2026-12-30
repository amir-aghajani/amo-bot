<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

use App\Modules\Payments\Exceptions\GatewayUnavailableException;

/**
 * What one read of a wallet found (Network::read()): its final incoming transfers, and the cursor the next read goes on
 * from — past only what was read. `upTo`: the moment, a Unix time of the network's own clock, up to which the list is
 * whole, for one read to its end — how far the source had come by then (its newest final block, its index), asked before
 * the list, never "now": a source that stands still goes on answering, and its list merely stops growing. Null for a list
 * cut short, the rest being the next read's. Only a wallet read past a payment's own end says nothing came for it
 * (ChainGateway::check()). `gapUntil`: the Unix time before which transfers may have been made that this reading does not
 * have — the network lists them no more, or its list could not be read there —; null for none. `failed`: what one of the
 * wallet's lists stopped at in the very place it began, where another gave something: what was read is kept, and the read
 * counts and is thrown as one that failed (WalletReader), or that list would stand still with nobody told.
 */
final class Reading
{
    /** Rows of a read its network does not understand, all stepped past, from which on an error is logged: its answers may have changed. */
    public const ODD_MANY = 10;

    /** @param list<Transfer> $transfers */
    public function __construct(
        public readonly array $transfers,
        public readonly string $cursor,
        public readonly ?int $upTo,
        public readonly ?int $gapUntil = null,
        public readonly ?GatewayUnavailableException $failed = null,
    ) {}
}
