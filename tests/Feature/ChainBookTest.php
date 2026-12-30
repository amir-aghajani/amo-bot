<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\Lease;
use App\Modules\Payments\Drivers\Chain\Ask;
use App\Modules\Payments\Drivers\Chain\ChainBook;
use App\Modules\Payments\Drivers\Chain\Models\ChainWallet;
use App\Modules\Payments\Drivers\Chain\Reading;
use App\Modules\Payments\Drivers\Chain\Transfer;
use App\Modules\Payments\Drivers\Chain\Wallet;
use App\Modules\Payments\Drivers\Chain\WalletReader;
use App\Modules\Payments\Enums\GatewayRefusal;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Rates\Enums\Currency;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Support\Deadlocks;
use Tests\Support\FakeNetwork;

/**
 * What must happen once with a chain's money is the database's to decide (ChainBook), and one ask reads a wallet at a time
 * (WalletReader): a transfer pays one payment, an amount is one payment's, a reading counts only while its reader holds
 * the wallet, and what one shop's key is refused, or a stranger's transaction nobody can read, stops nobody else.
 */
final class ChainBookTest extends DatabaseTestCase
{
    use Deadlocks;

    private const UNIT = '10000';

    private ChainBook $book;
    private FakeNetwork $network;
    private ChainWallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->book = $this->service(ChainBook::class);
        $this->network = new FakeNetwork();
        $this->wallet = $this->book->watch('fake', new Wallet(Currency::USDT, 'wallet', 'account-of-wallet'), '0');
    }

    public function testATransferIsTakenByOnePaymentAloneAndAgainByIt(): void
    {
        $transfer = new Transfer('a', '5', now()->getTimestamp());
        $this->book->keep($this->wallet, [$transfer, $transfer]);

        self::assertSame([true, false, true], [$this->book->claim($this->wallet, $transfer, 0, 1), $this->book->claim($this->wallet, $transfer, 0, 2), $this->book->claim($this->wallet, $transfer, 0, 1)]);
        self::assertTrue($this->book->claim($this->wallet, $transfer, 1, 2), 'an equal one of the same transaction is another credit');
        self::assertFalse($this->book->claim($this->wallet, new Transfer('b', '5', 1), 0, 1), 'nothing kept is nothing taken');
    }

    /** Whose it was stays said by the payment it paid, whoever has that amount after. */
    public function testATransferThatPaidIsItsPaymentsOnceItsAmountIsFreeToo(): void
    {
        $paid = new Transfer('paid', '10000001', now()->getTimestamp());
        $this->book->keep($this->wallet, [$paid]);
        self::assertTrue($this->book->claim($this->wallet, $paid, 0, 1));

        self::assertSame([false, true], [$this->book->isAnothers($this->wallet, $paid, 0, 1), $this->book->isAnothers($this->wallet, $paid, 0, 2)]);
    }

    /** A stranger who names the hash first hides nothing from the payment whose money it is. */
    public function testATransferToldOfForAnotherPaymentIsStillOwedToItsOwn(): void
    {
        $ask = $this->reserve(1);
        self::assertNotNull($ask);
        $transfer = new Transfer('a', $ask['units'], now()->getTimestamp());
        $this->book->keep($this->wallet, [$transfer]);
        self::assertNull($this->book->tell($this->wallet, $transfer, 0, 2));

        self::assertSame([1], $this->book->owed('fake', 1));
    }

    public function testSupportIsToldOfATransferForOnePaymentFirst(): void
    {
        $transfer = new Transfer('a', '5', now()->getTimestamp());
        $this->book->keep($this->wallet, [$transfer]);

        self::assertSame([null, 1, null, 1], [$this->book->tell($this->wallet, $transfer, 0, 1), $this->book->tell($this->wallet, $transfer, 0, 2), $this->book->tell($this->wallet, $transfer, 0, 1), $this->book->tell($this->wallet, $transfer, 0, 3)]);
    }

    /** Told by one call alone: of two that both saw nobody told, one writes it; over another payment's, once as well. */
    public function testOfTwoCallsThatTellOfATransferAtOnceOneDoes(): void
    {
        $transfer = new Transfer('a', '5', now()->getTimestamp());
        $this->book->keep($this->wallet, [$transfer]);
        // Both read who was told before either writes.
        $first = $this->book->heldFirst($this->wallet, $transfer, 0);
        self::assertSame([null, true, false], [$first, $this->book->tellOnce($this->wallet, $transfer, 0, 1, $first), $this->book->tellOnce($this->wallet, $transfer, 0, 1, $first)]);
        self::assertFalse($this->book->tellOnce($this->wallet, $transfer, 0, 1, 1), 'told already');

        $first = $this->book->heldFirst($this->wallet, $transfer, 0);
        self::assertSame([1, true, false], [$first, $this->book->tellOnce($this->wallet, $transfer, 0, 2, $first), $this->book->tellOnce($this->wallet, $transfer, 0, 2, $first)]);
    }

    /** A payment opened again moves its amount's end by the row's id alone: led there by the index of the ends, two openings would wait for each other. */
    public function testAnEndIsMovedByTheRowsIdAlone(): void
    {
        $first = $this->reserve(1);
        $written = [];
        $this->db()->beforeExecuting(static function (string $query) use (&$written): void {
            if (str_starts_with($query, 'update ')) {
                preg_match_all('/\W(\w+)\W (?:=|<|is)/', (string) strstr($query, ' where '), $named);
                $written[] = $named[1];
            }
        });

        self::assertSame($first, $this->reserve(1), 'its own amount again');
        self::assertSame([['id', 'until']], $written);
    }

    /**
     * Two that write on one transfer lock its row first, whichever they are: each writes by its id, never led to it by an
     * index that taking it moves it in. One the database makes give way all the same wrote nothing, and is asked again.
     */
    public function testWritesOnATransferLockItsRowFirstAndOneGivingWayIsAskedAgain(): void
    {
        $transfer = new Transfer('a', '5', now()->getTimestamp());
        $this->book->keep($this->wallet, [$transfer]);
        $table = "\"{$this->db()->getTablePrefix()}chain_transfers\"";
        $written = [];
        $this->db()->beforeExecuting(static function (string $query) use (&$written, $table): void {
            if (str_starts_with($query, "update {$table}")) {
                preg_match_all('/"(\w+)"(?= (?:=|is))/', (string) strstr($query, ' where '), $named);
                $written[] = implode(' ', array_unique($named[1]));
            }
        });
        $writes = [
            'payment_id' => fn(): bool => $this->book->claim($this->wallet, $transfer, 0, 1),
            'held_payment_id' => fn(): bool => $this->book->tell($this->wallet, $transfer, 0, 1) === null,
            'held_payment_id again' => fn(): bool => $this->book->tellOnce($this->wallet, $transfer, 0, 2, 1),
        ];
        foreach ($writes as $what => $write) {
            $before = $this->db()->table('chain_transfers')->first();
            $met = $this->deadlockOn("update {$table}");
            try {
                $write();
                self::fail("{$what}: written");
            } catch (GatewayUnavailableException $e) {
                self::assertStringContainsString('by another ask at the same moment', $e->detail);
            }
            self::assertSame(1, $met());
            self::assertEquals($before, $this->db()->table('chain_transfers')->first());
            self::assertTrue($write(), $what);
        }
        self::assertSame(['id payment_id', 'id payment_id', ...array_fill(0, 4, 'id held_payment_id')], $written, 'each tried twice');
    }

    /** Whatever order a source names them in, equal sums with different memos keep their places. */
    public function testEqualSumsOfATransactionAreToldApartInAnyOrder(): void
    {
        [$plain, $one, $two, $other] = [new Transfer('a', '5', 1), new Transfer('a', '5', 1, '11111111'), new Transfer('a', '5', 1, '22222222'), new Transfer('a', '6', 1)];
        $places = static fn(array $transfers): array => array_map(static fn(array $numbered): array => [$numbered[0]->memo, $numbered[0]->units, $numbered[1]], ChainBook::numbered($transfers));

        self::assertSame([[null, '5', 0], ['11111111', '5', 1], ['22222222', '5', 2], [null, '6', 0]], $places([$plain, $one, $two, $other]));
        self::assertSame([['22222222', '5', 2], [null, '6', 0], [null, '5', 0], ['11111111', '5', 1]], $places([$two, $other, $plain, $one]));
    }

    /** Another opening takes the very amount between the look and the write: the unique index says so, and another is given. */
    public function testAnAmountTakenAtTheSameMomentIsGivenToOneAlone(): void
    {
        // All but two endings of two digits: whichever is picked first, a rival takes it.
        $rows = [];
        foreach (range(100, 9900, 100) as $tail) {
            if ($tail > 200) {
                $rows[] = $this->ask(1000 + $tail, $tail);
            }
        }
        $this->db()->table('chain_asks')->insert($rows);
        $db = $this->db();
        self::assertInstanceOf(SQLiteConnection::class, $db);
        $rival = null;
        $db->beforeExecuting(function (string $sql, array $bindings) use (&$rival, $db): void {
            if ($rival === null && str_starts_with($sql, 'insert') && str_contains($sql, 'chain_asks')) {
                $rival = 0;
                $rival = (int) array_values(array_filter($bindings, static fn(mixed $bound): bool => in_array($bound, [100, 200], true)))[0];
                $db->table('chain_asks')->insert($this->ask(2, $rival));
            }
        });
        $own = $this->reserve(1);

        self::assertNotNull($own);
        self::assertSame($rival === 100 ? '10000200' : '10000100', $own['units']);
        self::assertSame(1, $db->table('chain_asks')->where('payment_id', 1)->count());
    }

    /** An amount that came to the wallet, whoever it paid, is given to no other payment while another is free; then the oldest is. */
    public function testAnAmountThatCameIsGivenAgainOnlyOnceNoOtherIsFree(): void
    {
        $came = function (int $tail, int $daysAgo): array {
            return ['wallet_id' => $this->wallet->id, 'transaction' => "t{$tail}", 'units' => (string) (10_000_000 + $tail), 'made_at' => now()->subDays($daysAgo), 'payment_id' => $tail % 200 === 0 ? 50_000 + $tail : null];
        };
        $keep = function (array $rows): void {
            foreach (array_chunk($rows, 500) as $chunk) {
                $this->db()->table('chain_transfers')->insert($chunk);
            }
        };
        // Sums of another number of digits, or of another ask, are no amount of this one.
        $keep([['transaction' => 'shorter', 'units' => '1000420'] + $came(1, 1), ['transaction' => 'longer', 'units' => '100004200'] + $came(1, 1), ['transaction' => 'another ask', 'units' => '10014200'] + $came(1, 1)]);
        $keep(array_map(static fn(int $tail): array => $came($tail, 30), array_values(array_diff(range(100, 9900, 100), [4200]))));
        self::assertSame('10004200', $this->reserve(1)['units'] ?? null, 'the last of two digits');

        $three = (int) substr($this->reserve(2)['units'] ?? '', 4);
        self::assertSame([true, false], [$three % 10 === 0, $three % 100 === 0], 'then three');

        // Every one came, some twice: the last time each did counts.
        $kept = $this->db()->table('chain_asks')->pluck('tail')->all();
        $keep(array_map(static fn(int $tail): array => $came($tail, $tail === 77 || $tail === 78 ? 90 : 20), array_values(array_diff(range(1, 9999), range(100, 9900, 100), $kept, [79]))));
        self::assertSame('10000079', $this->reserve(3)['units'] ?? null, 'the last of all that never came');
        $keep([['transaction' => 'again'] + $came(78, 2)]);
        self::assertSame('10000077', $this->reserve(4)['units'] ?? null, 'the one that came longest ago');
        self::assertNotContains($this->reserve(5)['units'] ?? null, ['10000078', null]);
    }

    /** A payment opened twice at once keeps one amount, to the later end. */
    public function testAPaymentOpenedTwiceKeepsOneAmount(): void
    {
        $first = $this->reserve(1);
        $until = now()->addDays(3)->getTimestamp();
        self::assertSame($first, $this->reserve(1, until: $until));
        self::assertSame([$until], $this->db()->table('chain_asks')->pluck('until')->map(static fn(string $at): int => Carbon::parse($at, 'UTC')->getTimestamp())->all());
    }

    /** The lease went to another ask while the network answered: nothing of the reading is written, and it says nothing. */
    public function testAReadingWhoseLeaseWasLostIsNone(): void
    {
        $this->network->transfers = [new Transfer('a', '5', now()->getTimestamp())];
        $this->network->gapUntil = now()->getTimestamp();
        $this->network->during = function (): void {
            $this->db()->table('chain_wallets')->update([Lease::TOKEN => 'another']);
        };
        $this->read();

        self::assertSame(['0', null, null, null, 'another'], [$this->wallet->cursor, $this->wallet->read_at, $this->wallet->read_to, $this->wallet->gap_until, $this->wallet->getAttribute(Lease::TOKEN)]);
        self::assertSame(0, $this->db()->table('chain_transfers')->count(), 'the ask that took it reads them again');
    }

    /** While one ask reads the wallet the others go by what is kept. */
    public function testAWalletBeingReadIsNotReadBesides(): void
    {
        self::assertNotNull(Lease::take(ChainWallet::query()->sole(), 60));
        $this->read();
        self::assertSame([0, null], [$this->network->reads, $this->wallet->read_at]);

        Carbon::setTestNow(now()->addSeconds(61));
        $this->read();
        self::assertSame(1, $this->network->reads, 'a reader that died frees it');
    }

    /** Neither the moment the list is whole up to nor a gap goes back, whatever a later reading says. */
    public function testWhatIsKeptOfAReadingOnlyGoesForward(): void
    {
        $now = now()->getTimestamp();
        foreach ([[$now - 100, $now - 300, $now - 100, $now - 300], [$now - 200, $now - 400, $now - 100, $now - 300], [null, null, $now - 100, $now - 300], [$now, $now - 200, $now, $now - 200]] as $n => [$upTo, $gap, $readTo, $gapUntil]) {
            $lease = Lease::take($this->wallet, 60);
            self::assertNotNull($lease);
            self::assertTrue($this->book->keepReading($this->wallet, $lease->token, new Reading([], "{$n}", $upTo, $gap)));
            $lease->release();
            $this->wallet->refresh();
            self::assertSame([$readTo, $gapUntil, "{$n}"], [$this->wallet->read_to?->getTimestamp(), $this->wallet->gap_until?->getTimestamp(), $this->wallet->cursor]);
        }
    }

    /** A read stands for the next ones for some seconds from its end; one dated after now — the clock put back — does not. */
    public function testAReadIsFreshFromItsEndAndNeverFromTheFuture(): void
    {
        $this->network->during = static fn() => Carbon::setTestNow(now()->addSeconds(20));
        $this->read();
        $this->network->during = null;
        $this->read();
        self::assertSame(1, $this->network->reads, 'a slow one too');
        Carbon::setTestNow(now()->addSeconds(10));
        $this->read();
        self::assertSame(2, $this->network->reads);

        Carbon::setTestNow(now()->subHours(3));
        $this->read();
        self::assertSame(3, $this->network->reads);
    }

    /** One method's key refused, blocked or used up is that method's: the others read the wallet at once. */
    public function testAMethodsOwnRefusalRestsNobodyElse(): void
    {
        foreach ([GatewayRefusal::Key, GatewayRefusal::Blocked, GatewayRefusal::Limited] as $refusal) {
            $this->network->broken = new GatewayUnavailableException('refused', refusal: $refusal);
            for ($i = 0; $i < 4; $i++) {
                $this->assertUnread('refused');
            }
            $this->network->broken = null;
            $this->read();
            self::assertSame([0, null], [$this->wallet->failures, $this->wallet->failing_from]);
            Carbon::setTestNow(now()->addSeconds(11));
        }
        $this->network->broken = new GatewayUnavailableException('no answer', refusal: GatewayRefusal::Trouble);
        $this->assertUnread('no answer');
        $this->assertUnread('no answer');
        $this->assertUnread('left alone for 30 seconds');
    }

    /** Hours are not enough: a few reads far apart may fail and the next find it all. */
    public function testAWalletWhoseFewReadsFailedForHoursIsNotSkippedAhead(): void
    {
        $this->network->transfers = [new Transfer('a', '5', now()->getTimestamp())];
        $this->network->broken = new GatewayUnavailableException('a row nobody can read');
        for ($i = 0; $i < 5; $i++) {
            $this->assertUnread('a row nobody can read');
            Carbon::setTestNow(now()->addMinutes(50));
        }

        self::assertSame(['0', null], [$this->wallet->refresh()->cursor, $this->wallet->gap_until]);
    }

    /** Something nobody can read past, for hours, though the network answers: watched from now on, the time between a gap. */
    public function testAWalletStuckForHoursIsWatchedAnewAndTheGapIsTold(): void
    {
        $logs = $this->logs();
        $this->network->transfers = [new Transfer('a', '5', now()->getTimestamp())];
        $this->network->broken = new GatewayUnavailableException('a row nobody can read');
        for ($i = 0; $i < 12; $i++) {
            $this->assertUnread('a row nobody can read');
            Carbon::setTestNow(now()->addSeconds(31));
        }
        self::assertSame([12, '0'], [$this->wallet->refresh()->failures, $this->wallet->cursor], 'many failures, and not for long');

        for ($i = 0; $i < 4; $i++) {
            Carbon::setTestNow(now()->addMinutes(45));
            self::assertSame('0', $this->wallet->refresh()->cursor);
            $this->assertUnread('a row nobody can read');
        }
        $this->wallet->refresh();
        self::assertSame(['1', now()->getTimestamp(), 0, null], [$this->wallet->cursor, $this->wallet->gap_until?->getTimestamp(), $this->wallet->failures, $this->wallet->failing_from]);
        self::assertTrue($logs->hasErrorThatContains('could not be read past one place'));
        self::assertTrue($logs->hasErrorThatContains('it is read from ' . now()->utc()->toDateTimeString() . ' UTC on'));

        $this->network->broken = null;
        $this->read();
        self::assertNotNull($this->wallet->read_at);
    }

    /** The newest there is what nobody can read: the network names the same place to begin at, and the log says no other. */
    public function testAWalletStuckAtItsNewestIsSaidToStandWhereItStood(): void
    {
        $logs = $this->logs();
        $this->network->broken = new GatewayUnavailableException('a row nobody can read');
        for ($i = 0; $i < 12; $i++) {
            $this->assertUnread('a row nobody can read');
            Carbon::setTestNow(now()->addMinutes(20));
        }
        self::assertSame('0', $this->wallet->refresh()->cursor);
        self::assertTrue($logs->hasErrorThatContains('read on from the same place'));
        self::assertFalse($logs->hasErrorThatContains('it is read from '));
    }

    /** Out of reach for hours, a network is no stuck wallet: what came meanwhile is read once it is back, one more failure or not. */
    public function testALongOutageSkipsNothing(): void
    {
        $this->network->transfers = [new Transfer('a', '5', now()->getTimestamp())];
        $this->network->down = new GatewayUnavailableException('out of reach');
        for ($i = 0; $i < 14; $i++) {
            $this->assertUnread('out of reach');
            Carbon::setTestNow(now()->addMinutes(15));
        }
        [$this->network->down, $this->network->broken] = [null, new GatewayUnavailableException('HTTP 502')];
        $this->assertUnread('HTTP 502');
        Carbon::setTestNow(now()->addMinute());
        $this->network->broken = null;
        $this->read();

        self::assertSame(['a'], $this->db()->table('chain_transfers')->pluck('transaction')->all());
        self::assertSame([null, 0, null, null], [$this->wallet->gap_until, $this->wallet->failures, $this->wallet->failing_from, $this->wallet->failed_at]);
    }

    /** One failure days ago, the wallet read by nobody since, begins no run that a few minutes' trouble ends. */
    public function testAnOldFailureIsNotInARowWithNewOnes(): void
    {
        $this->network->broken = new GatewayUnavailableException('no answer');
        $this->assertUnread('no answer');
        Carbon::setTestNow(now()->addDays(5));
        $this->network->transfers = [new Transfer('a', '5', now()->getTimestamp())];
        for ($i = 0; $i < 12; $i++) {
            $this->assertUnread('no answer');
            Carbon::setTestNow(now()->addSeconds(31));
        }
        $this->network->broken = null;
        $this->read();

        self::assertSame([['a'], null], [$this->db()->table('chain_transfers')->pluck('transaction')->all(), $this->wallet->gap_until]);
    }

    /** One of a wallet's lists stands still where another goes on: what came is kept, and the failure said, counted and ended alike. */
    public function testWhatOneListGaveIsKeptWhereAnotherFailed(): void
    {
        $this->network->stands = new GatewayUnavailableException('the other list');
        for ($i = 0; $i < 11; $i++) {
            $this->network->transfers[] = new Transfer("a{$i}", '5', now()->getTimestamp());
            $this->assertUnread('the other list');
            $this->wallet->refresh();
            self::assertSame([$i + 1, null], [$this->db()->table('chain_transfers')->count(), $this->wallet->read_to]);
            if ($i < 10) {
                self::assertSame($i + 1, $this->wallet->failures);
            }
            Carbon::setTestNow(now()->addMinutes(18)->addSecond());
        }
        self::assertSame(0, $this->wallet->failures, 'hours of it, and the wallet is watched anew');
        self::assertNotNull($this->wallet->gap_until);

        // The failure being the method's own, the run of the others' reads stays as it is.
        $this->assertUnread('the other list');
        $this->network->transfers[] = new Transfer('b', '5', now()->getTimestamp());
        $this->network->stands = new GatewayUnavailableException('too many', refusal: GatewayRefusal::Limited);
        $this->assertUnread('too many');
        self::assertSame(1, $this->wallet->refresh()->failures);
    }

    /** A reading cut short where it began, again and again, is as stuck as one that fails; one that comes further is not. */
    public function testAReadingThatNeverComesFurtherIsStuckToo(): void
    {
        $this->network->transfers = [new Transfer('a', '5', now()->getTimestamp())];
        $this->network->cut = true;
        for ($i = 0; $i < 10; $i++) {
            $this->read();
            Carbon::setTestNow(now()->addMinutes(21));
        }
        self::assertSame('1', $this->wallet->cursor);
        self::assertNotNull($this->wallet->gap_until);
    }

    /** What pays nothing is dropped after half a year, spam coming to every address; what paid is kept for good. */
    public function testOldTransfersThatPaidNothingAreDropped(): void
    {
        $old = now()->subDays(181)->getTimestamp();
        [$spam, $spent, $young] = [new Transfer('spam', '5', $old), new Transfer('spent', '5', $old), new Transfer('young', '5', now()->subDays(179)->getTimestamp())];
        $this->book->keep($this->wallet, [$spam, $spent, $young]);
        self::assertTrue($this->book->claim($this->wallet, $spent, 0, 1));
        $this->read();

        self::assertSame(['spent', 'young'], $this->db()->table('chain_transfers')->orderBy('id')->pluck('transaction')->all());
    }

    /** Two TON addresses may differ in a letter's case alone, and each is another wallet: compared by their bytes on MySQL too. */
    public function testAddressesAndIdsOfAnotherCaseAreOthers(): void
    {
        [$one, $two] = ['UQCxE6MUtQJKFNgfArotkOt1lZbDiiX1kCixRv7Nw2Id_p0p', 'UQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_p0p'];
        self::assertSame(strtolower($one), strtolower($two));
        $this->book->watch('fake', new Wallet(Currency::USDT, $one, $one), '0');
        self::assertNull($this->book->wallet('fake', Currency::USDT, $two));
        self::assertSame($two, $this->book->watch('fake', new Wallet(Currency::USDT, $two, $two), '0')->account);

        $types = [];
        foreach (['chain_wallets', 'chain_transfers'] as $table) {
            foreach ((new Blueprint($this->db(), $table, (require dirname(__DIR__, 2) . '/database/schema.php')['tables'][$table]))->getColumns() as $column) {
                $types[$column->get('name')] = [$column->get('type'), $column->get('length')];
            }
        }
        self::assertSame([['binary', 128], ['binary', 128], ['binary', Transfer::ID_MOST]], [$types['address'], $types['account'], $types['transaction']], 'text there is compared whatever its case');
    }

    /** A comment says whose a transfer is before its amount does: with another's, live or long over, an exact amount is not the payment's. */
    public function testATransferWithAnotherMemoIsNotThePaymentsByItsAmount(): void
    {
        $at = now()->getTimestamp();
        [$one, $two] = [$this->reserve(1, memo: true), $this->reserve(2, memo: true)];
        self::assertNotNull($one);
        self::assertNotNull($two);
        $ask = new Ask('fake', Currency::USDT, 'wallet', '10000000', $one['units'], $one['memo'], $at, $at + 60, $at + 60, $at, $at + 60);
        $twos = new Transfer('two\'s', $one['units'], $at, $two['memo']);
        $nobodys = new Transfer('nobody\'s', $one['units'], $at, '99999999');
        $plain = new Transfer('plain', $one['units'], $at);
        $this->book->keep($this->wallet, [$twos, $nobodys, $plain]);

        self::assertSame([$plain->transaction], array_map(static fn(array $found): string => $found[0]->transaction, $this->book->matching($this->wallet, $ask, 1)));
        self::assertSame([false, false, true], [$ask->isPaidBy($twos), $ask->isPaidBy($nobodys), $ask->isPaidBy($plain)]);
        // Another's than payment 3's: the second's by its comment, and the first's by its amount alone.
        self::assertSame([true, false, true], array_map(fn(Transfer $transfer): bool => $this->book->isAnothers($this->wallet, $transfer, 0, 3), [$twos, $nobodys, $plain]));
        self::assertEqualsCanonicalizing([1, 2], $this->book->owed('fake', 1));
    }

    /** What a query finds is only looked at: equal to the database is not equal to the shop. */
    public function testWhoseATransferIsIsSaidByItsVeryAmountAndMemo(): void
    {
        $at = now()->getTimestamp();
        $ask = new Ask('fake', Currency::USDT, 'wallet', '10000', '10000100', '12345678', $at, $at + 60, $at + 60, $at, $at + 60);
        $this->book->keep($this->wallet, [new Transfer('units', '10000100', $at), new Transfer('memo', '7', $at, '12345678'), new Transfer('neither', '8', $at, '87654321')]);

        self::assertSame(['units', 'memo'], array_map(static fn(array $found): string => $found[0]->transaction, $this->book->matching($this->wallet, $ask, 1)));
    }

    private function read(): void
    {
        (new WalletReader($this->book))->read($this->network, $this->wallet, 0);
    }

    private function assertUnread(string $said): void
    {
        try {
            $this->read();
            self::fail('read');
        } catch (GatewayUnavailableException $e) {
            self::assertStringContainsString($said, $e->detail);
        }
    }

    /** @return array{units: string, memo: string|null, opened: int}|null */
    private function reserve(int $payment, ?int $until = null, bool $memo = false): ?array
    {
        return $this->book->reserve($this->wallet, $payment, 1, 1, '10000000', self::UNIT, now()->getTimestamp(), $until ?? now()->addDays(2)->getTimestamp(), $memo);
    }

    /** @return array<string, mixed> A row that keeps the ending `$tail` */
    private function ask(int $payment, int $tail): array
    {
        return ['wallet_id' => $this->wallet->id, 'payment_id' => $payment, 'asked' => '1', 'units' => "x{$tail}", 'tail' => $tail, 'opened_at' => now(), 'until' => now()->addDay()];
    }
}
