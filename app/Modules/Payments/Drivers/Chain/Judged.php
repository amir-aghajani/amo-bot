<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

use App\Modules\Payments\DTO\OnlineVerdict;

/**
 * What one transaction comes to for a payment (ChainGateway::judge()): `paid`, one of its transfers taken for it; `coming`,
 * money of the payment's own not final yet; `fell`, a final transfer that would pay it, but was sent after its time and
 * is worth less than its sum by now, or nobody can say; `short`, a final one with its memo and less than its ask; `stray`,
 * a final one that is nobody's; `unsettled`, one not final yet that is nobody's so far. Each of the three transfers with
 * its place (ChainBook::numbered()). None of them: nothing in it is the payment's.
 */
final class Judged
{
    /**
     * @param array{Transfer, int}|null $fell
     * @param array{Transfer, int}|null $short
     * @param array{Transfer, int}|null $stray
     */
    public function __construct(
        public readonly ?OnlineVerdict $paid = null,
        public readonly bool $coming = false,
        public readonly ?array $fell = null,
        public readonly ?array $short = null,
        public readonly ?array $stray = null,
        public readonly bool $unsettled = false,
    ) {}

    public function isNothing(): bool
    {
        return $this->paid === null && !$this->coming && $this->fell === null && $this->short === null && $this->stray === null && !$this->unsettled;
    }
}
