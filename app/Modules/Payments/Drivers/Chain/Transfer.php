<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Support\Persian;
use App\Support\Text;

/**
 * One sum of a wallet's coin that a transaction moved to it: the transaction's id as the network's lists name it, the
 * base units (Units) — always more than none —, when it was made (its block's Unix time) and, on a network that has them,
 * the memo of the shop's it carries. A memo is brought to its one form here, however the payer wrote it — Persian digits,
 * a direction mark copied along —, and any other comment is none: strangers write them.
 */
final class Transfer
{
    /** The longest id kept (`chain_transfers.transaction`): MySQL would cut a longer one, and nothing find it again. */
    public const ID_MOST = 80;

    /** A memo as ChainBook::reserve() makes one. */
    private const MEMO = '/\A[1-9][0-9]{7}\z/';

    public readonly ?string $memo;

    /** @throws GatewayUnavailableException an id or a sum the shop cannot keep as it is: never "nothing came" */
    public function __construct(
        public readonly string $transaction,
        public readonly string $units,
        public readonly int $at,
        ?string $memo = null,
    ) {
        if ($transaction === '' || strlen($transaction) > self::ID_MOST || $units === '0' || Units::read($units) !== $units) {
            throw new GatewayUnavailableException(sprintf('A transfer the shop cannot keep: %d characters of id (%d at most), «%s» base units', strlen($transaction), self::ID_MOST, mb_substr(mb_scrub($units), 0, 80)));
        }
        $memo = trim(Persian::latinDigits(Text::undirected(mb_scrub($memo ?? ''))));
        $this->memo = preg_match(self::MEMO, $memo) === 1 ? $memo : null;
    }
}
