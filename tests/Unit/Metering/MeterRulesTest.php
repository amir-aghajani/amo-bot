<?php

declare(strict_types=1);

namespace Tests\Unit\Metering;

use App\Modules\Metering\Services\Meter;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The meter's arithmetic (Meter): how a panel's reading moves the cursor and the bytes unbilled — growth, a count started
 * afresh (seen twice), a dip, nothing read, a GB-rounding panel reading a little less, a jump no client could use in the
 * time —, what bytes cost in whole Toman and what a charge takes off them, when one is due, when an agent's traffic gives,
 * and the on/off rule by its reason: the resume margin for the wallet's alone.
 */
final class MeterRulesTest extends TestCase
{
    private const GB = Traffic::GIGABYTE;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return iterable<string, array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6?: int}> cursor, unbilled, reading, previous → cursor, unbilled; seconds between the two readings */
    public static function readings(): iterable
    {
        yield 'first use from nothing' => [0, 0, 700, 0, 700, 700];
        yield 'growth is used' => [10 * self::GB, 5, 12 * self::GB, 10 * self::GB, 12 * self::GB, 5 + 2 * self::GB];
        yield 'the same reading uses nothing' => [3 * self::GB, 9, 3 * self::GB, 3 * self::GB, 3 * self::GB, 9];
        yield 'a drop seen once is no reset yet' => [10 * self::GB, 0, self::GB, 10 * self::GB, 10 * self::GB, 0];
        yield 'a drop seen twice is another count: what it grew by between the two is used' => [10 * self::GB, 0, (int) (1.5 * self::GB), self::GB, (int) (1.5 * self::GB), (int) (0.5 * self::GB)];
        yield 'a panel back at an older backup: what was billed is not billed again' => [100 * self::GB, 3, 41 * self::GB, 40 * self::GB, 41 * self::GB, 3 + self::GB];
        yield 'a drop that grew by more than a client uses is no count yet' => [500 * self::GB, 3, 200 * self::GB, self::GB, 500 * self::GB, 3];
        yield 'seen twice the same is no reset yet: a dip read again' => [10 * self::GB, 4, self::GB, self::GB, 10 * self::GB, 4];
        yield 'a second low reading below the first is no reset' => [10 * self::GB, 0, self::GB, 2 * self::GB, 10 * self::GB, 0];
        yield 'a reading of nothing changes nothing' => [10 * self::GB, 4, 0, 10 * self::GB, 10 * self::GB, 4];
        yield 'nothing read twice changes nothing' => [10 * self::GB, 4, 0, 0, 10 * self::GB, 4];
        yield 'a low reading after nothing is no reset yet' => [10 * self::GB, 0, self::GB, 0, 10 * self::GB, 0];
        yield 'a reading below zero changes nothing' => [8, 1, -5, 8, 8, 1];
        yield 'jitter: a little less leaves the cursor' => [10 * self::GB, 3, 9 * self::GB, 9 * self::GB, 10 * self::GB, 3];
        yield 'exactly half is jitter, not a reset' => [10, 0, 5, 5, 10, 0];
        yield 'just below half, twice and grown, is a reset' => [11, 0, 5, 4, 5, 1];
        // 10 Gbit/s for a minute is 75,000,000,000 bytes.
        yield 'as much as a line carries in the minute is used' => [5, 0, 75_000_000_005, 5, 75_000_000_005, 75_000_000_000];
        yield 'a byte more is held' => [5, 3, 75_000_000_006, 5, 5, 3];
        yield 'read again seconds later, a panel is still given a minute\'s' => [0, 0, 75_000_000_000, 0, 75_000_000_000, 75_000_000_000, 1];
        yield 'a held count read as high again is used' => [2 * self::GB, 7, 5000 * self::GB, 5000 * self::GB, 5000 * self::GB, 7 + 4998 * self::GB];
        yield 'and what it grew by since' => [2 * self::GB, 0, 5003 * self::GB, 5000 * self::GB, 5003 * self::GB, 5001 * self::GB];
        yield 'but not by a reading of the same moment' => [2 * self::GB, 0, 5000 * self::GB, 5000 * self::GB, 2 * self::GB, 0, 5];
        yield 'nor by one that jumps on' => [2 * self::GB, 0, 9000 * self::GB, 5000 * self::GB, 2 * self::GB, 0];
        yield 'a held count that was wrong: what grew since is used, no reset seen' => [2 * self::GB, 0, 3 * self::GB, 5000 * self::GB, 3 * self::GB, self::GB];
        yield 'a panel out of reach for a day: all it used at once' => [2 * self::GB, 0, 5000 * self::GB, 2 * self::GB, 5000 * self::GB, 4998 * self::GB, 86_400];
        yield 'after a time of a clock that was ahead: a minute\'s at most' => [0, 0, 100 * self::GB, 0, 0, 0, -86_400];
    }

    #[DataProvider('readings')]
    public function testAReadingMovesTheCursorAndTheBytesUnbilled(int $cursor, int $unbilled, int $reading, int $previous, int $cursorAfter, int $unbilledAfter, int $seconds = 60): void
    {
        self::assertSame(['meter_counter_bytes' => $cursorAfter, 'meter_unbilled_bytes' => $unbilledAfter], Meter::advance($cursor, $unbilled, $reading, $previous, $seconds));
    }

    public function testAWrongCountReadOnceCostsNothingAndHidesNothing(): void
    {
        // 2 GB, 5,000 GB for a minute, then its own count again, a MB more each time: 2 GB and the MBs are used.
        $meter = self::walk([2 * self::GB, 5000 * self::GB, 2 * self::GB + Traffic::MEGABYTE, 2 * self::GB + 2 * Traffic::MEGABYTE, 2 * self::GB + 3 * Traffic::MEGABYTE]);

        self::assertSame(array_fill_keys(['meter_counter_bytes', 'meter_unbilled_bytes'], 2 * self::GB + 3 * Traffic::MEGABYTE), $meter);
    }

    public function testADipAndItsRecoveryBillOnceAndARealResetBillsRight(): void
    {
        // 10 GB, then the panel read nothing (lost its count), then a dip to 1 GB, then 10 GB and 1 MB: one MB used.
        $meter = self::walk([10 * self::GB, 0, self::GB, 10 * self::GB + Traffic::MEGABYTE]);
        self::assertSame(10 * self::GB + Traffic::MEGABYTE, $meter['meter_unbilled_bytes']);

        // 10 GB, reset on the panel: read at 1 GB, then 1.5 GB — 10 GB, and the half since its first reading.
        $meter = self::walk([10 * self::GB, self::GB, (int) (1.5 * self::GB)]);
        self::assertSame((int) (10.5 * self::GB), $meter['meter_unbilled_bytes']);

        // Reset and read at nothing first: used from its first count on.
        $meter = self::walk([10 * self::GB, 0, self::GB, 2 * self::GB, 3 * self::GB]);
        self::assertSame(12 * self::GB, $meter['meter_unbilled_bytes']);

        // The panel put back from an older backup: nobody pays its 20 GB twice.
        $meter = self::walk([60 * self::GB, 20 * self::GB, 21 * self::GB, 23 * self::GB]);
        self::assertSame(63 * self::GB, $meter['meter_unbilled_bytes']);

        // A panel that answers the same dip twice: never taken for a reset; then idle after a real one: used once it grows.
        $meter = self::walk([10 * self::GB, self::GB, self::GB, 10 * self::GB + Traffic::MEGABYTE]);
        self::assertSame(10 * self::GB + Traffic::MEGABYTE, $meter['meter_unbilled_bytes']);
        $meter = self::walk([10 * self::GB, self::GB, self::GB, self::GB, (int) (1.2 * self::GB)]);
        self::assertSame(10 * self::GB + (int) (1.2 * self::GB) - self::GB, $meter['meter_unbilled_bytes']);
    }

    public function testJitterNeverBillsTwiceWhatItReadsAgain(): void
    {
        // 10 GB read, then 9.6 GB (rounded down by the panel), then 10.5 GB: only the half GB past the high water is used.
        $meter = self::walk([10 * self::GB, (int) (9.6 * self::GB), (int) (10.5 * self::GB)]);

        self::assertSame((int) (10.5 * self::GB), $meter['meter_unbilled_bytes']);
        self::assertSame((int) (10.5 * self::GB), $meter['meter_counter_bytes']);
    }

    public function testWhatBytesCostIsWholeTomanRoundedDown(): void
    {
        self::assertSame('5000', Meter::owed(self::GB, '5000.00'));
        self::assertSame('2500', Meter::owed(intdiv(self::GB, 2), '5000.00'));
        self::assertSame('0', Meter::owed(1, '5000.00'), 'a byte is worth less than a Toman');
        self::assertSame('0', Meter::owed(0, '5000.00'));
        self::assertSame('4999', Meter::owed(self::GB - 1, '5000.00'));
        self::assertSame('2500000000', Meter::owed(500_000 * self::GB, '5000.00'), 'past what a float keeps exact');
        self::assertSame('1', Meter::owed(self::GB, '1.50'), 'a price with Rials rounds down');
    }

    public function testAChargeTakesOffTheBytesItPaysForRoundedUpNeverMoreThanUnbilled(): void
    {
        self::assertSame(self::GB, Meter::paidBytes('5000', '5000.00', 2 * self::GB));
        self::assertSame(214_749, Meter::paidBytes('1', '5000.00', self::GB), 'a Toman pays for a fraction of a GB, rounded up');
        self::assertSame(100, Meter::paidBytes('1', '5000.00', 100), 'never more than is unbilled');
        // Every unbilled count at every price: a charge of what it owes takes off what that pays for — worth exactly the
        // amount by owed() — and what is left is worth less than a Toman.
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(20261212));
        for ($i = 0; $i < 3000; $i++) {
            $unbilled = $random->getInt(0, 50 * self::GB);
            $price = $random->getInt(1, 100_000_000) . '.' . str_pad((string) $random->getInt(0, 99), 2, '0', STR_PAD_LEFT);
            $owed = Meter::owed($unbilled, $price);
            $paid = Meter::paidBytes($owed, $price, $unbilled);
            self::assertLessThanOrEqual($unbilled, $paid, "unbilled {$unbilled} at {$price}");
            self::assertSame($owed, Meter::owed($paid, $price), "what {$unbilled} at {$price} pays for is worth what it costs");
            self::assertSame('0', Meter::owed($unbilled - $paid, $price), "the rest of {$unbilled} at {$price}");
            if ($owed !== '0') {
                self::assertGreaterThan(0, $paid, 'a charge always takes bytes off');
            }
        }
    }

    /**
     * @return iterable<string, array{string|null, string, int|null, string|null}> why off now (null: on), spendable, pool →
     *                                                                             why off after (stop 0, least 1000)
     */
    public static function levels(): iterable
    {
        yield 'a running service with money runs' => [null, '5000.00', null, null];
        yield 'at the stop line it goes off for the wallet' => [null, '0.00', null, Meter::WALLET];
        yield 'in debt it goes off for the wallet' => [null, '-30.00', null, Meter::WALLET];
        yield 'off for the wallet, a tiny credit keeps it off' => [Meter::WALLET, '500.00', null, Meter::WALLET];
        yield 'off for the wallet, just under the margin it stays off' => [Meter::WALLET, '999.99', null, Meter::WALLET];
        yield 'off for the wallet, at the margin it comes on' => [Meter::WALLET, '1000.00', null, null];
        yield 'a running one between the lines runs on' => [null, '500.00', null, null];
        yield 'an agent shop with its traffic used up goes off for the pool' => [null, '90000.00', 0, Meter::POOL];
        yield 'an agent shop below zero goes off for the pool' => [null, '90000.00', -5, Meter::POOL];
        yield 'both out: the wallet is the customer\'s to mend' => [null, '0.00', 0, Meter::WALLET];
        yield 'off for the pool, traffic again: on' => [Meter::POOL, '90000.00', 1, null];
        yield 'off for the pool, traffic again, the wallet between the lines: on, no margin' => [Meter::POOL, '500.00', 1, null];
        yield 'off for the pool, the wallet dropped to the line: the wallet\'s now' => [Meter::POOL, '0.00', 0, Meter::WALLET];
        yield 'off for the pool, traffic back but the wallet at the line: the wallet\'s' => [Meter::POOL, '0.00', 5, Meter::WALLET];
        yield 'off for the wallet, topped up past the margin, the pool out: the pool\'s now' => [Meter::WALLET, '90000.00', 0, Meter::POOL];
        yield 'off for the wallet, topped up but not to the margin, the pool out: the wallet\'s still' => [Meter::WALLET, '800.00', 0, Meter::WALLET];
    }

    #[DataProvider('levels')]
    public function testTheOnOffRuleHasAResumeMarginForTheWalletAlone(?string $reason, string $spendable, ?int $pool, ?string $after): void
    {
        self::assertSame($after, Meter::offFor($reason, $spendable, $pool, '0.00', '1000.00'));
    }

    public function testAChargeIsDueAtTheLeastChargeAfterADayOrAtTheStopLine(): void
    {
        Carbon::setTestNow('2026-12-12 12:00:00');
        $now = Carbon::now();
        self::assertTrue(Meter::due('1000', $now, '90000.00', '0', '1000.00'), 'the least charge');
        self::assertFalse(Meter::due('999', $now, '90000.00', '0', '1000.00'));
        self::assertFalse(Meter::due('999', $now->copy()->subDay()->addSecond(), '90000.00', '0', '1000.00'));
        self::assertTrue(Meter::due('1', $now->copy()->subDay(), '90000.00', '0', '1000.00'), 'a day since the last');
        self::assertFalse(Meter::due('0', $now->copy()->subYear(), '-5.00', '0', '1000.00'), 'nothing owed is never due');
        self::assertTrue(Meter::due('500', $now, '500.00', '0', '1000.00'), 'it takes the wallet to the line');
        self::assertFalse(Meter::due('499', $now, '500.00', '0', '1000.00'));
        self::assertTrue(Meter::due('500', $now, '2500.00', '2000.00', '1000.00'), 'a line above zero');
        self::assertFalse(Meter::due('1', $now->copy()->addSeconds(Meter::CLOCK_SLACK), '90000.00', '0', '1000.00'), 'two servers\' clocks apart');
        self::assertTrue(Meter::due('1', $now->copy()->addMonth(), '90000.00', '0', '1000.00'), 'charged while the clock was ahead: its day never waits for that time');
    }

    /** @return iterable<string, array{int, int, bool}> bytes used and not given, what is left → whether they are given now */
    public static function drawn(): iterable
    {
        yield 'nothing used' => [0, 0, false];
        yield 'little used, much left' => [1000, 50 * self::GB, false];
        yield 'what is left' => [1000, 1000, true];
        yield 'nothing left: every byte' => [1, 0, true];
        yield 'below zero: every byte' => [1, -self::GB, true];
        yield 'a GB, whatever is left' => [self::GB, 50 * self::GB, true];
        yield 'under a GB' => [self::GB - 1, 50 * self::GB, false];
    }

    #[DataProvider('drawn')]
    public function testAnAgentsTrafficGivesTheBytesOnceTheyComeToAGbOrToWhatIsLeft(int $bytes, int $left, bool $given): void
    {
        self::assertSame($given, Meter::draws($bytes, $left));
    }

    public function testAStopLineAboveZeroMovesBothLines(): void
    {
        self::assertSame(Meter::WALLET, Meter::offFor(null, '2000.00', null, '2000.00', '1000.00'));
        self::assertNull(Meter::offFor(null, '2000.01', null, '2000.00', '1000.00'));
        self::assertSame(Meter::WALLET, Meter::offFor(Meter::WALLET, '2999.99', null, '2000.00', '1000.00'));
        self::assertNull(Meter::offFor(Meter::WALLET, '3000.00', null, '2000.00', '1000.00'));
        self::assertNull(Meter::offFor(Meter::POOL, '2000.01', 1, '2000.00', '1000.00'));
    }

    public function testNoBalanceSwitchesAServiceBothOnAndOffWhateverTheLeastCharge(): void
    {
        foreach (['0.00', '1.00', '1000.00'] as $least) {
            foreach (['-1.00', '0.00', '0.01', '1.00', '999.99', '1000.00', '1000.01'] as $balance) {
                if (Meter::offFor(Meter::WALLET, $balance, null, '0.00', $least) === null) {
                    self::assertNull(Meter::offFor(null, $balance, null, '0.00', $least), "on at {$balance} with a least charge of {$least}, it stays on");
                }
            }
            self::assertSame(Meter::WALLET, Meter::offFor(Meter::WALLET, '0.00', null, '0.00', $least), 'at the stop line it is off, whatever the least charge');
        }
    }

    /**
     * The meter after `$readings` in turn, each read a minute after the one before it.
     *
     * @param list<int> $readings
     * @return array{meter_counter_bytes: int, meter_unbilled_bytes: int}
     */
    private static function walk(array $readings): array
    {
        $meter = ['meter_counter_bytes' => 0, 'meter_unbilled_bytes' => 0];
        $previous = 0;
        foreach ($readings as $reading) {
            $meter = Meter::advance($meter['meter_counter_bytes'], $meter['meter_unbilled_bytes'], $reading, $previous, 60);
            $previous = $reading;
        }

        return $meter;
    }
}
