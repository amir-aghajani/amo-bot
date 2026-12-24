<?php

declare(strict_types=1);

namespace App\Modules\Payments\Deposits\DTO;

use App\Support\LocalTime;
use Illuminate\Support\Carbon;

/** A bank deposit as its source sent it — a phone app's forwarded SMS, Rikhtam's word —, read by it (Contracts\DepositSource). */
final readonly class IncomingDeposit
{
    public function __construct(
        /** Its source's own id for it: the same deposit sent again carries the same one. */
        public string $externalId,
        /** The sum it said, in Rial; null when its source read none. */
        public ?int $amountRial,
        /** Whether it is money that came in: true a deposit, false a withdrawal, null when its source could not tell. */
        public ?bool $isDeposit,
        /** Its source's own test: the connection works, nothing else. */
        public bool $test,
        /** When the phone got the bank's SMS. */
        public Carbon $receivedAt,
        public ?string $bank,
        public ?string $sender,
        public string $body,
        /**
         * Why its source cannot vouch it is money a bank took in (support reads it, nothing is approved on it); null when
         * it can. ForApp doubts an SMS it did not read as a known bank's deposit; Rikhtam, which sends only money that
         * came in, never does.
         */
        public ?string $doubt = null,
    ) {}

    /**
     * The moment a source gave as Unix seconds, in UTC; null for one the database keeps no row of (before 1970, past
     * LocalTime::last()) — a phone's broken clock, which must not refuse the deposit.
     */
    public static function moment(int $seconds): ?Carbon
    {
        return $seconds > 0 && $seconds <= LocalTime::last()->getTimestamp() ? Carbon::createFromTimestamp($seconds)->utc() : null;
    }
}
