<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

use App\Core\Database\Lease;
use App\Modules\Payments\Drivers\Chain\Models\ChainWallet;
use App\Modules\Payments\Enums\GatewayRefusal;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;

/**
 * Reads a watched wallet's new transfers into the book (ChainBook), for every payment of it at once: a network counts its
 * calls by the caller, so a wallet read a moment ago is not read again, and one ask reads it at a time — the others go by
 * what is kept, the moment the list is whole up to among it (ChainWallet::$read_to).
 *
 * The wallet may serve several shops, so only what is the network's own counts against it. A network failing again and
 * again is left alone a while; a refusal that is the method's own — its key refused, blocked or used up — is thrown to
 * that method and changes nothing for the others. And a wallet no read has come any further on for hours, while the
 * network answers all else, is stuck at something nobody can read past: it is watched from now on, and the time between
 * told as a gap. A list that stands where the last read left it, and says nothing of a moment, may only have come to a
 * transaction not final yet: it was read as far as it can be only once it stands there again.
 */
final class WalletReader
{
    /** Seconds a read stands for the next ones, from its end. */
    private const FRESH = 10;

    /** Seconds a read may hold the wallet; a reader that died frees it then. */
    private const LEASE = 120;

    /** Seconds after which a read begins no more calls (ReadTime): the last one ends within LEASE, at the client's own limit. */
    private const READ = 60;

    /** Failures in a row after which the wallet is left alone for REST seconds: the rest of a run waits for no timeout. */
    private const FAILURES = 2;
    private const REST = 30;

    /** Reads in a row that came no further, and the hours since the first of them, after which the wallet is stuck. */
    private const STUCK_READS = 10;
    private const STUCK_HOURS = 3;

    /** Minutes after one of them past which the next is in a row with none: nobody read the wallet meanwhile. */
    private const RUN_MINUTES = 60;

    /** The refusals that are the method's own: another method's key may still read the wallet. */
    private const OWN = [GatewayRefusal::Key, GatewayRefusal::Blocked, GatewayRefusal::Limited];

    public function __construct(private readonly ChainBook $book) {}

    /**
     * Has the wallet read, unless a read ended after `$since` (a Unix time) and within the last `$fresh` seconds, or another
     * ask is reading it now. `$wallet` is then as the last read left it. False when there is more to be read soon: another
     * ask is at it, or this read was cut short on its way — or where it began, for the first time (cameNoFurther()).
     *
     * @throws GatewayUnavailableException the network could not be read
     */
    public function read(Network $network, ChainWallet $wallet, int $since, int $fresh = self::FRESH): bool
    {
        if (self::isFresh($wallet, $since, $fresh)) {
            return true;
        }
        $lease = Lease::take($wallet, self::LEASE);
        if ($lease === null) {
            $wallet->refresh();
            if ($wallet->failures >= self::FAILURES) {
                throw new GatewayUnavailableException(sprintf('The %s wallet %s could not be read on %d times in a row, and is left alone for %d seconds', $network->title($wallet->coin), $wallet->address, $wallet->failures, self::REST));
            }

            return false;
        }

        $done = false;
        try {
            // Read by another ask while this one waited for the row.
            if (self::isFresh($wallet, $since, $fresh)) {
                return true;
            }
            $cursor = $wallet->cursor;
            $reading = $network->read($wallet->wallet(), $cursor, ReadTime::of(self::READ));
            // One whose lease ran out meanwhile was not kept: another ask reads the wallet, and this one goes by what it kept.
            if ($this->book->keepReading($wallet, $lease->token, $reading)) {
                if ($reading->failed !== null) {
                    throw $reading->failed;
                }
                $done = $reading->upTo !== null || ($reading->cursor === $cursor && $this->cameNoFurther($network, $wallet, $lease));
            }
        } catch (\Throwable $e) {
            if (!$e instanceof GatewayUnavailableException || !in_array($e->refusal, self::OWN, true)) {
                $this->cameNoFurther($network, $wallet, $lease, failed: true);
            }

            throw $e;
        } finally {
            // Nothing where cameNoFurther() let it go already.
            $lease->release();
        }
        $wallet->refresh();

        return $done;
    }

    /**
     * Counts a read that came no further, in a row with the last one unless RUN_MINUTES have gone by since: after FAILURES
     * that failed the wallet rests, and one stuck for long (STUCK_READS, STUCK_HOURS) is watched from now on. Only while the
     * network itself answers (Network::start(), asked from the second failure on; a reading cut short is an answer) is a
     * wallet stuck: an outage ends by itself, and what came during it is read then, so the run begins anew after it. Whether
     * the wallet stood there for the time a read stands for already (FRESH), as the first of the run left it.
     */
    private function cameNoFurther(Network $network, ChainWallet $wallet, Lease $lease, bool $failed = false): bool
    {
        $inRow = $wallet->failed_at !== null && $wallet->failed_at->copy()->addMinutes(self::RUN_MINUTES)->isFuture();
        $failures = $inRow ? $wallet->failures + 1 : 1;
        $from = ($inRow ? $wallet->failing_from : null) ?? now();
        $again = $from->copy()->addSeconds(self::FRESH)->lte(now());
        $stuck = $failures >= self::STUCK_READS && $from->copy()->addHours(self::STUCK_HOURS)->isPast();
        if ($stuck || ($failed && $failures >= self::FAILURES)) {
            // The read may have taken most of the lease. One lost meanwhile is another ask's, whose reads count.
            if (!$lease->renew()) {
                return $again;
            }
            try {
                $start = $network->start($wallet->wallet());
                if ($stuck) {
                    $this->book->watchAnew($wallet, $lease->token, $start);

                    return $again;
                }
            } catch (GatewayUnavailableException) {
                // Out of reach altogether: the read's own failure is the word on it, and is thrown.
                [$failures, $from] = [min($failures, self::FAILURES), null];
            }
        }
        $lease->finish(['failures' => $failures, 'failing_from' => $from, 'failed_at' => now()] + ($failed && $failures >= self::FAILURES ? [Lease::UNTIL => now()->addSeconds(self::REST)] : []));

        return $again;
    }

    /**
     * One dated after now — the server's clock put back since — is no read made just now.
     *
     * @phpstan-impure the lease reads the wallet again
     */
    private static function isFresh(ChainWallet $wallet, int $since, int $fresh): bool
    {
        $now = now()->getTimestamp();
        $read = $wallet->read_at?->getTimestamp();

        return $read !== null && $read > $since && $read > $now - $fresh && $read <= $now;
    }
}
