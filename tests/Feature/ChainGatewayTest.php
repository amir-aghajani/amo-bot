<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\Lease;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Drivers\Chain\ChainBook;
use App\Modules\Payments\Drivers\Chain\ChainGateway;
use App\Modules\Payments\Drivers\Chain\Models\ChainWallet;
use App\Modules\Payments\Drivers\Chain\Ton\TonChainDriver;
use App\Modules\Payments\Drivers\Chain\Transfer;
use App\Modules\Payments\Drivers\Chain\Units;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\SeenTransfer;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Rates\Enums\Currency;
use App\Support\Money;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DatabaseTestCase;
use Tests\Support\Deadlocks;
use Tests\Support\FakeNetwork;

/**
 * What the gateway of every blockchain does alike, on one of no particular kind: amounts past PHP's integers, a payment's
 * own memo, transfers alike in one transaction, a gap in what the network lists, the amounts of a wallet used up, what is
 * money in, what holds a payment and what closes it, and money that comes late. What the book holds to happen once is
 * ChainBookTest's; what a real network adds its own test's (TronChainPaymentsTest).
 */
final class ChainGatewayTest extends DatabaseTestCase
{
    use Deadlocks;

    /** Seconds from a payment's opening to its end. */
    private const END = (ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES) * 60;

    private FakeNetwork $network;
    private int $payments = 0;

    /** @var numeric-string|null Toman a coin the shop asks at now; null: no rate to use */
    private ?string $rate = '100000';

    protected function setUp(): void
    {
        parent::setUp();

        $this->network = new FakeNetwork();
    }

    public function testAnAmountPastPhpsIntegersIsAskedAndPaidToTheUnit(): void
    {
        $payment = $this->opened('1250.00');
        $units = $this->units($payment);
        self::assertSame(1, preg_match('/\A125000\d{2}0{14}\z/', $units), $units);
        $coin = $this->gateway()->initiate($payment)->link?->coin;
        self::assertSame([Units::written($units, 18), $payment->invoice['memo'], "fake:wallet?amount={$units}&memo={$payment->invoice['memo']}"], [$coin?->amount, $coin?->memo, $coin?->uri]);

        // One unit off, of 10^21.
        $this->sent('near', substr($units, 0, -1) . '1');
        self::assertSame(OnlineState::Waiting, $this->check($payment)->state);
        $this->sent('exact', $units);
        $paid = $this->check($payment, later: 11);
        self::assertSame([OnlineState::Paid, 'exact'], [$paid->state, $paid->reference]);
        self::assertSame('exact', $this->check($payment)->reference, 'asked again, its settling cut short: paid by the same');
        self::assertSame(1, $this->network->accounts, 'its account asked for once and kept');
    }

    public function testAMemoNamesItsPaymentWhateverTheAmount(): void
    {
        [$one, $two] = [$this->opened('10.00'), $this->opened('10.00')];
        self::assertMatchesRegularExpression('/\A[1-9]\d{7}\z/', $one->invoice['memo']);
        self::assertNotSame($one->invoice['memo'], $two->invoice['memo']);

        // The first's amount with the second's memo is the second's, and pays it: no less than its ask.
        $this->sent('mixed', $this->units($one), " {$two->invoice['memo']} ");
        self::assertSame(OnlineState::Waiting, $this->check($one)->state);
        self::assertSame([OnlineState::Paid, 'mixed'], [$this->check($two)->state, $this->check($two)->reference]);

        // The round ask, without the part added to it, pays with the memo; more than asked too.
        foreach (['10.00' => null, '10.01' => null, '10.1' => null, '12.5' => 'asked %s USDT and transaction of 12.5 brought more: 12.5 USDT'] as $amount => $besides) {
            $payment = $this->opened('10.00');
            $this->sent("of {$amount}", Units::of($amount, 18), $payment->invoice['memo']);
            $paid = $this->check($payment);
            self::assertSame([OnlineState::Paid, $besides === null ? null : "payment #{$payment->id} " . sprintf($besides, Units::written($this->units($payment), 18))], [$paid->state, $paid->besides], $amount);
        }
    }

    /** A memo is one however it is written, and any other comment is none: to the database as to the shop. */
    public function testAMemoIsReadInItsOneFormAndAnotherCommentIsNone(): void
    {
        foreach (['۱۲۳۴۵۶۷۸', "\u{200F}12345678\u{2069} \n", '١٢٣٤٥٦٧٨'] as $written) {
            self::assertSame('12345678', (new Transfer('a', '1', 1, $written))->memo, $written);
        }
        foreach (['１２３４５６７８', '02345678', '1234567', '123456789', '12345678a', 'سلام', '', "\xff"] as $other) {
            self::assertNull((new Transfer('a', '1', 1, $other))->memo, $other);
        }
    }

    /** A sum or an id the shop could not keep whole is refused, never cut: a claim would not find it. */
    public function testATransferTheShopCannotKeepIsNoAnswer(): void
    {
        self::assertSame(80, strlen((new Transfer(str_repeat('a', 80), str_repeat('9', 78), 1))->transaction));
        foreach ([[str_repeat('a', 81), '1'], ['', '1'], ['a', '0'], ['a', '01'], ['a', '1.5'], ['a', str_repeat('9', 79)]] as [$id, $units]) {
            try {
                new Transfer($id, $units, 1);
                self::fail("{$id} {$units}");
            } catch (GatewayUnavailableException $e) {
                self::assertStringContainsString('cannot keep', $e->detail);
            }
        }
    }

    /** A small trial first, a habit, is waited past: the whole sum after it pays, and the trial is told beside it. */
    public function testAShortTransferWithTheMemoIsWaitedPastUntilThePaymentsTimeIsOver(): void
    {
        $payment = $this->opened('10.00');
        $this->sent('trial', Units::of('0.1', 18), $payment->invoice['memo']);
        $this->assertWaiting(true, $payment);
        $this->assertWaiting(true, $this->naming($payment, 'trial'), 'named or not');
        $this->sent('whole', $this->units($payment), $payment->invoice['memo']);
        $paid = $this->check($payment, later: 11);
        self::assertSame([OnlineState::Paid, 'whole', "more transfers of payment #{$payment->id}'s came to the wallet: trial (0.1 USDT)"], [$paid->state, $paid->reference, $paid->besides]);

        // Nothing more came: held, as money confirmed — the memo says whose it is —, once the wallet is read to the end.
        $payment = $this->opened('10.00');
        $this->sent('less', Units::of('9.99', 18), $payment->invoice['memo']);
        $this->network->behind = 600;
        $thrown = $this->thrown($payment, later: self::END + 300);
        self::assertSame([false, true], [$thrown->held, $thrown->moneyIn], 'the rest may be in what was not read');
        $this->network->behind = 0;
        $held = $this->assertHeld($payment, 'less than it asked, with this payment\'s memo', later: 11);
        self::assertSame([null, '9.99', 'less'], [$held->unverified, $held->seen?->amount, $held->seen?->transaction]);
    }

    /** Told so, its customer may send the whole again: said only of a final sum of its own, with nothing left unread that may be more. */
    public function testAShortTransferIsSaidToBeShortOnlyWhenTheWholeMayNotBeThereUnread(): void
    {
        $payment = $this->opened('10.00');
        $said = function (Payment $payment, int $later = 11): array {
            $verdict = $this->check($payment, $later);

            return [$verdict->state, $verdict->moneyIn, $verdict->short];
        };
        self::assertSame([OnlineState::Waiting, false, false], $said($payment));
        $this->sent('less', Units::of('9.99', 18), $payment->invoice['memo']);
        $this->network->pending = ['less'];
        self::assertSame([OnlineState::Waiting, true, false], $said($this->naming($payment, 'less')), 'not final yet');
        $this->network->pending = [];
        self::assertSame([OnlineState::Waiting, true, true], $said($payment));
        self::assertSame([OnlineState::Waiting, true, true], $said($this->naming($payment, 'less')));

        // What more there is of it is not known: no answer at all, so what was said before stands — never «not short», which
        // would hide the address from one who has still to send the whole sum.
        $unknown = function (Payment $payment, int $later = 11): array {
            $thrown = $this->thrown($payment, $later);

            return [$thrown->held, $thrown->moneyIn];
        };
        $this->network->silent = ['whole'];
        self::assertSame([false, true], $unknown($this->naming($payment, 'whole')), 'a named transaction not asked about');
        $this->network->silent = [];
        // One seen on its way is news: not short any more, until it is final.
        $this->sent('nobodys', Units::of('3', 18));
        $this->network->pending = ['nobodys'];
        self::assertSame([OnlineState::Waiting, true, false], $said($this->naming($payment, 'nobodys')));
        $this->network->pending = [];
        $this->network->broken = new GatewayUnavailableException('out of reach');
        self::assertSame([false, true], $unknown($payment), 'the wallet not read');
        $this->network->broken = null;
        self::assertSame([OnlineState::Waiting, true, true], $said($payment, 40));
        $this->network->gapUntil = now()->getTimestamp();
        self::assertSame([false, true], $unknown($payment), 'a gap in its time');
    }

    /** Another process writing on the same transfer at once is no error: its money is in, and the next ask pays it. */
    public function testAnAskTheDatabaseMadeGiveWayIsMadeAgain(): void
    {
        $payment = $this->opened('10.00');
        $this->sent('own', $this->units($payment));
        $table = "\"{$this->db()->getTablePrefix()}chain_transfers\"";
        $met = $this->deadlockOn("update {$table}");
        $thrown = $this->thrown($payment);
        self::assertSame([1, false, true], [$met(), $thrown->held, $thrown->moneyIn]);
        self::assertSame(OnlineState::Paid, $this->check($payment)->state);

        $held = $this->opened('10.00');
        $this->sent('late', $this->units($held));
        Carbon::setTestNow(now()->addMinutes(20));
        self::assertSame([$held->id], $this->arrived());
        $this->deadlockOn("update {$table}");
        try {
            $this->gateway()->cameFor($held);
            self::fail('told');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
        }
        self::assertCount(1, $this->gateway()->cameFor($held));
    }

    /** Any number of small sums with its memo, which anybody may send, neither hides what pays it nor costs a call each. */
    public function testManySmallSumsWithTheMemoHideNothing(): void
    {
        $payment = $this->opened('10.00');
        foreach (range(1, 30) as $n) {
            $this->sent("dust {$n}", (string) $n, $payment->invoice['memo']);
        }
        $this->sent('whole', $this->units($payment));
        $paid = $this->check($payment);
        self::assertSame([OnlineState::Paid, 'whole', ['whole']], [$paid->state, $paid->reference, $this->network->asked]);
        self::assertStringEndsWith(' and 20 more', (string) $paid->besides);
        self::assertSame([], $this->arrived());

        $payment = $this->opened('10.00');
        foreach (range(1, 30) as $n) {
            $this->sent("more {$n}", (string) $n, $payment->invoice['memo']);
        }
        $this->network->asked = [];
        self::assertSame(OnlineState::Waiting, $this->check($payment, later: 11)->state);
        self::assertCount(10, $this->network->asked);
    }

    /** What pays was made after the opening: nobody sends an amount not made yet, and anybody sees a deposit come. */
    public function testATransferMadeBeforeThePaymentWasOpenedPaysNothing(): void
    {
        foreach ([10 => OnlineState::Paid, 60 => OnlineState::Waiting] as $before => $state) {
            $payment = $this->opened('10.00');
            $this->network->transfers[] = new Transfer("{$before} before", $this->units($payment), now()->getTimestamp() - $before);
            self::assertSame($state, $this->check($payment)->state, (string) $before);
            self::assertSame($state, $this->check($this->naming($payment, "{$before} before"))->state, (string) $before);
        }
    }

    /** The list has the very transfer and its record is not to be had now: money in, never "try another way to pay". */
    public function testItsOwnTransferThatCannotBeBorneOutNowIsMoneyIn(): void
    {
        $payment = $this->opened('10.00');
        $this->sent('own', $this->units($payment));
        $this->network->silent = ['own'];
        foreach ([0, 11] as $later) {
            $thrown = $this->thrown($payment, later: $later);
            self::assertSame([false, true], [$thrown->held, $thrown->moneyIn]);
        }
        $this->network->silent = [];
        $this->network->pending = ['own'];
        self::assertTrue($this->thrown($payment)->moneyIn, 'final to the list, and not yet by its id');
        $this->network->pending = [];

        // A record that is there and tells of another sum bears nothing out.
        $this->network->transfers = [new Transfer('own', '1', now()->getTimestamp())];
        $thrown = $this->thrown($payment);
        self::assertSame([false, false], [$thrown->held, $thrown->moneyIn]);
        self::assertStringContainsString('does not bear it out as asked', $thrown->detail);
    }

    /** Its own money on its way comes before a hold for another's: a held payment is never asked again. */
    public function testAStrayHoldsNoPaymentWhoseOwnMoneyIsOnItsWay(): void
    {
        $payment = $this->opened('10.00');
        $this->sent('stray', Units::of('5', 18));
        $this->sent('own', $this->units($payment));
        $this->network->pending = ['own'];
        $this->assertWaiting(true, $this->naming($payment, 'stray', 'own'));

        $this->network->pending = [];
        $this->network->silent = ['own'];
        $thrown = $this->thrown($this->naming($payment, 'stray'), later: 11);
        self::assertSame([false, true], [$thrown->held, $thrown->moneyIn]);
        self::assertSame(0, $this->db()->table('chain_transfers')->whereNotNull('held_payment_id')->count(), 'nothing is told of a hold that was not made');

        $this->network->silent = [];
        self::assertSame(OnlineState::Paid, $this->check($this->naming($payment, 'stray'))->state);
    }

    /** Not final yet, a transfer that is nobody's is money in; it holds the payment only then. */
    public function testAStrayNotFinalYetIsMoneyInAndHoldsOnceItIs(): void
    {
        $payment = $this->opened('10.00');
        $this->sent('stray', Units::of('3', 18));
        $this->network->pending = ['stray'];
        $this->assertWaiting(true, $this->naming($payment, 'stray'));
        $this->network->pending = [];
        $this->assertHeld($this->naming($payment, 'stray'), 'which is no payment\'s own amount');
    }

    /** One transfer named on several payments holds each — any may be the payer's —, and each after the first is told of it. */
    public function testAStrayNamedOnTwoPaymentsSaysOnTheSecondWhichItHeldFirst(): void
    {
        [$one, $two] = [$this->opened('10.00'), $this->opened('10.00')];
        $this->sent('stray', Units::of('4', 18));

        $first = $this->assertHeld($this->naming($one, 'stray'), 'brought 4 USDT');
        self::assertSame([UnverifiedHold::Unclaimed, Currency::USDT, '4', now()->getTimestamp(), 'stray'], [$first->unverified, $first->seen?->coin, $first->seen?->amount, $first->seen?->at->getTimestamp(), $first->seen?->transaction]);
        self::assertStringNotContainsString('first', $first->detail);
        $second = $this->assertHeld($this->naming($two, 'stray'), "It held payment #{$one->id} first: this money is to be given once");
        $again = $this->assertHeld($this->naming($one, 'stray'), 'brought 4 USDT');
        self::assertStringNotContainsString('first', $again->detail, 'its own hold again');
        self::assertSame([null, $one->id, null], [$first->seen->heldFirst, $second->seen?->heldFirst, $again->seen?->heldFirst]);
    }

    /** A hold is for good: another's money holds a payment only once the wallet was read for the payment's own. */
    public function testAStrayHoldsNothingWhileTheWalletCannotBeRead(): void
    {
        $unread = [
            'out of reach' => fn() => $this->network->broken = new GatewayUnavailableException('out of reach'),
            'a long list' => fn() => $this->network->most = 1,
            'read by another ask' => fn() => ChainWallet::query()->update([Lease::TOKEN => 'another', Lease::UNTIL => now()->addSeconds(5)]),
        ];
        foreach ($unread as $why => $make) {
            foreach ([OnlineState::Paid, null] as $n => $state) {
                $opened = $this->opened('10.00');
                $stray = "stray-{$opened->id}";
                $payment = $this->naming($opened, $stray);
                $this->sent($stray, Units::of('3', 18));
                $this->sent("filler-{$opened->id}", '1');
                if ($state !== null) {
                    $this->sent("own-{$opened->id}", $this->units($payment));
                }
                $make();
                $thrown = $this->thrown($payment);
                self::assertSame([false, true], [$thrown->held, $thrown->moneyIn], "{$why} {$n}");
                [$this->network->broken, $this->network->most] = [null, PHP_INT_MAX];
                if ($state === null) {
                    self::assertSame(UnverifiedHold::Unclaimed, $this->assertHeld($payment, 'brought 3 USDT', later: 40)->unverified, $why);
                } else {
                    self::assertSame($state, $this->check($payment, later: 40)->state, $why);
                }
                Carbon::setTestNow(now()->addSeconds(40));
            }
        }
    }

    /** A list that stops at once at what is not final yet was not read: only once it stands there again is there no more to wait for. */
    public function testAListThatStandsWhereItBeganIsReadOnlyOnceItStandsThereAgain(): void
    {
        $short = $this->opened('10.00');
        $this->sent('less', Units::of('9.99', 18), $short->invoice['memo']);
        $this->assertWaiting(true, $short);
        // The whole sum follows at once: in the list, and not final.
        $this->sent('whole', $this->units($short), $short->invoice['memo']);
        [$this->network->cut, $this->network->pending] = [true, ['whole']];
        $thrown = $this->thrown($short, later: 11);
        self::assertSame([false, true], [$thrown->held, $thrown->moneyIn], 'its customer is not told to send the whole again');
        [$this->network->cut, $this->network->pending] = [false, []];
        self::assertSame('whole', $this->check($short, later: 11)->reference);

        $payment = $this->opened('10.00');
        $this->sent('stray', Units::of('3', 18));
        $this->assertWaiting(false, $payment);
        $this->sent('own', $this->units($payment));
        [$this->network->cut, $this->network->pending] = [true, ['own']];
        $named = $this->naming($payment, 'stray');
        self::assertFalse($this->thrown($named, later: 11)->held);
        self::assertFalse($this->thrown($named, later: 2)->held, 'asked again at once: the list had no time to move');
        $this->assertHeld($named, 'brought 3 USDT', later: 11);
    }

    /** What comes of a held payment's own is told once, whoever asks, and taken by nobody: support may have settled it by hand. */
    public function testMoneyOfAHeldPaymentsOwnIsToldOnceAndNeverTaken(): void
    {
        [$payment, $quiet] = [$this->opened('10.00'), $this->opened('20.00')];
        $this->sent('stray', Units::of('3', 18));
        $this->assertHeld($this->naming($payment, 'stray'), 'brought 3 USDT');
        self::assertSame([], $this->gateway()->cameFor($payment), 'the stray is none of its own');

        Carbon::setTestNow(now()->addMinutes(20));
        $this->sent('less', Units::of('1', 18), $payment->invoice['memo']);
        $this->sent('exact', $this->units($payment));
        self::assertSame([$payment->id], $this->arrived());
        $reads = $this->network->reads;
        $came = $this->gateway()->cameFor($payment);
        self::assertSame([['exact', Units::written($this->units($payment), 18), null], ['less', '1', null]], array_map(static fn(SeenTransfer $seen): array => [$seen->transaction, $seen->amount, $seen->heldFirst], $came));
        self::assertSame([[], [], []], [$this->gateway()->cameFor($payment), $this->gateway()->cameFor($quiet), $this->arrived()]);
        self::assertSame([$reads, ['stray']], [$this->network->reads, $this->network->asked], 'the book alone');
        self::assertSame(0, $this->db()->table('chain_transfers')->whereNotNull('payment_id')->count());
    }

    /** Many small sums with its memo are told so many at a time, and what would have paid it before them. */
    public function testWhatCameForAHeldPaymentIsToldInPartsWhatPaysFirst(): void
    {
        $payment = $this->opened('10.00');
        foreach (range(1, 12) as $n) {
            $this->sent("dust {$n}", (string) $n, $payment->invoice['memo']);
        }
        $this->sent('exact', $this->units($payment));
        $this->arrived();

        $first = $this->gateway()->cameFor($payment);
        self::assertSame([10, 'exact'], [count($first), $first[0]->transaction]);
        self::assertSame([$payment->id], $this->arrived());
        self::assertCount(3, $this->gateway()->cameFor($payment));
        self::assertSame([], $this->arrived());
    }

    /** A customer who repeats last month's transfer pays none of the payments opened since: no other was given its amount. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnOldAmountSentAgainPaysNobodyElses(bool $memo): void
    {
        $this->network = new FakeNetwork($memo);
        [$paid, $unpaid] = [$this->opened('10.00'), $this->opened('10.00')];
        $this->sent('first', $this->units($paid));
        self::assertSame('first', $this->check($paid)->reference);
        // Sent too late for the payment it was meant for: come to the wallet all the same.
        Carbon::setTestNow(now()->addDays(3));
        $this->sent('late', $this->units($unpaid));
        $this->check($this->opened('20.00'));

        Carbon::setTestNow(now()->addDays(30));
        // As many as there are endings of two digits: every free one of them is given.
        $others = array_map(fn(): Payment => $this->opened('10.00'), range(1, 99));
        $asked = array_map($this->units(...), $others);
        self::assertSame([99, []], [count(array_unique($asked)), array_values(array_intersect([$this->units($paid), $this->units($unpaid)], $asked))]);

        $this->sent('again', $this->units($paid));
        foreach ($others as $other) {
            $this->assertWaiting(false, $other);
        }
        self::assertSame([], $this->arrived());
        self::assertSame(UnverifiedHold::Unclaimed, $this->assertHeld($this->naming($others[0], 'again'), 'which is no payment\'s own amount')->unverified);
    }

    /** An exact amount that carries a comment pays only whose comment it is: with an old payment's it is nobody's, held where it is named. */
    public function testAnExactAmountWithTheCommentOfNoOpenPaymentPaysNobody(): void
    {
        [$payment, $senders] = [$this->opened('10.00'), $this->opened('10.00')];
        $this->sent('again', $this->units($payment), '99999999');
        $this->assertWaiting(false, $payment);
        Carbon::setTestNow(now()->addMinutes(20));
        self::assertSame([[], []], [$this->arrived(), $this->gateway()->cameFor($payment)]);

        // Pending or final, it is what the one who names it says it is: a stray, on the payment whose amount it is too.
        $this->network->pending = ['again'];
        $this->assertWaiting(true, $this->naming($senders, 'again'));
        $this->network->pending = [];
        foreach ([[$senders, null], [$payment, $senders->id]] as [$named, $first]) {
            $held = $this->assertHeld($this->naming($named, 'again'), 'with another comment than this payment\'s');
            self::assertSame([UnverifiedHold::Unclaimed, $first], [$held->unverified, $held->seen?->heldFirst]);
        }

        // Whatever else it writes, no comment of a payment's: its exact amount says whose it is.
        $this->sent('plain', $this->units($payment), 'hello');
        self::assertSame('plain', $this->check($payment, later: 11)->reference);
    }

    /** Named with another payment's memo, it is that one's, whatever its sum. */
    public function testANamedTransferWithAnothersMemoIsIgnored(): void
    {
        [$one, $two] = [$this->opened('10.00'), $this->opened('10.00')];
        $this->sent('theirs', Units::of('9', 18), $two->invoice['memo']);
        $this->assertWaiting(false, $this->naming($one, 'theirs'));
    }

    /** Its amount, sent after the two days it was kept for: no longer its own, and held when it is named. */
    public function testItsAmountSentAfterItWasKeptForItIsHeldWhenNamed(): void
    {
        $payment = $this->opened('10.00');
        Carbon::setTestNow(now()->addSeconds(ChainGateway::PAGE_MINUTES * 60 + ChainGateway::RESERVED_HOURS * 3600 + 60));
        $this->sent('late', $this->units($payment));
        self::assertSame([], $this->arrived());
        $held = $this->assertHeld($this->naming($payment, 'late'), 'after its amount was no longer kept for it');
        self::assertSame(UnverifiedHold::Unclaimed, $held->unverified);
    }

    /** The price of its opening is kept for what is sent in the payment's time: sent after it, the coin pays by its worth now. */
    public function testMoneySentAfterThePaymentsTimePaysOnlyWhileItIsStillWorthItsSum(): void
    {
        // Within three percent below, or above; a payment of 10 USDT at 100,000 is worth 1,000,000 Toman.
        foreach (['150000', '100000', '97000'] as $rate) {
            [$this->rate, $payment] = ['100000', $this->opened('10.00')];
            Carbon::setTestNow(now()->addHours(40));
            $this->rate = $rate;
            $this->sent("at {$rate}", $this->units($payment));
            $paid = $this->check($payment, later: 300);
            self::assertSame([OnlineState::Paid, "at {$rate}"], [$paid->state, $paid->reference]);
        }

        foreach (['96900' => ['969', 'worth %s Toman by now, not the 1000000 Toman of its sum'], '' => [null, 'the shop has no USDT rate to go by now']] as $rate => [$thousands, $said]) {
            [$this->rate, $payment] = ['100000', $this->opened('10.00')];
            Carbon::setTestNow(now()->addHours(40));
            $this->rate = is_numeric($rate) ? (string) $rate : null;
            $this->sent("fell {$rate}", $this->units($payment), $payment->invoice['memo']);
            $at = now()->getTimestamp();
            self::assertSame([$payment->id], $this->arrived());
            Carbon::setTestNow(now()->addMinutes(5));
            $held = $this->thrown($payment);
            self::assertSame([true, UnverifiedHold::CameLate], [$held->held, $held->unverified], $held->detail);
            $seen = $held->seen ?? self::fail('no word of what came');
            self::assertSame(["fell {$rate}", $at, '1000000.00', $thousands], [$seen->transaction, $seen->at->getTimestamp(), $seen->worthThen, $seen->worthNow === null ? null : substr($seen->worthNow, 0, 3)]);
            self::assertStringContainsString(sprintf($said, Money::digits($seen->worthNow ?? '0')), $held->detail);
            self::assertSame([0, []], [$this->db()->table('chain_transfers')->where('transaction', "fell {$rate}")->whereNotNull('payment_id')->count(), $this->arrived()], 'taken by nobody, told');
        }
    }

    /** The time a transfer was made in counts, never when it was found; its end is the network's clock's. */
    public function testMoneySentInThePaymentsTimePaysWhateverTheCoinIsWorthAsItIsFound(): void
    {
        [$last, $late] = [$this->opened('10.00'), $this->opened('10.00')];
        foreach ([[$last, 'in time', 0], [$late, 'a second late', 1]] as [$payment, $id, $after]) {
            $this->network->transfers[] = new Transfer($id, $this->units($payment), (int) $payment->invoice['ends'] + $after);
        }
        Carbon::setTestNow(now()->addHours(40));
        $this->rate = '1000';

        self::assertSame('in time', $this->check($last)->reference);
        self::assertSame(UnverifiedHold::CameLate, $this->thrown($late)->unverified);
    }

    /** What is worth its sum pays, though something sent late and fallen came too; and a hold waits until its own money cannot lie unread. */
    public function testWhatFellHoldsNothingWhileMoneyThatPaysMayBeThere(): void
    {
        $payment = $this->opened('10.00');
        $this->network->transfers[] = new Transfer('fell', $this->units($payment), (int) $payment->invoice['ends'] + 60);
        Carbon::setTestNow(now()->addSeconds(self::END + 90));
        $this->rate = '50000';
        $thrown = $this->thrown($payment);
        self::assertSame([false, true], [$thrown->held, $thrown->moneyIn], 'its wallet is not read past its end yet');
        self::assertSame(0, $this->db()->table('chain_transfers')->whereNotNull('held_payment_id')->count());

        // Twice the sum with its comment, late as well: worth it at half the price.
        $this->sent('double', Units::of('20', 18), $payment->invoice['memo']);
        $paid = $this->check($payment, later: 60);
        self::assertSame([OnlineState::Paid, 'double'], [$paid->state, $paid->reference]);
        self::assertStringContainsString('fell', (string) $paid->besides);
    }

    /** Whatever way support is told of a transfer, what it is worth today is said: what is due of money sent late is that. */
    public function testEveryTransferSupportIsToldOfSaysWhatItIsWorthNow(): void
    {
        foreach (['60000' => '570000.00', '' => null] as $rate => $worth) {
            [$this->rate, $named, $short, $held] = ['100000', $this->opened('10.00'), $this->opened('10.00'), $this->opened('9.50')];
            Carbon::setTestNow(now()->addSeconds(self::END + 300));
            $this->rate = is_numeric($rate) ? (string) $rate : null;
            $this->sent("stray {$rate}", Units::of('9.5', 18));
            $this->sent("less {$rate}", Units::of('9.5', 18), $short->invoice['memo']);
            $this->sent("its {$rate}", Units::of('9.5', 18), $held->invoice['memo']);
            $told = [$this->assertHeld($short, 'less than it asked', later: 11)->seen];
            $this->network->transfers[] = new Transfer('named' . $rate, Units::of('9.5', 18), now()->getTimestamp());
            $told[] = $this->assertHeld($this->naming($named, 'named' . $rate), 'which is no payment\'s own amount')->seen;
            array_push($told, ...$this->gateway()->cameFor($held));

            self::assertSame(array_fill(0, 3, [null, $worth]), array_map(static fn(?SeenTransfer $seen): array => [$seen?->worthThen, $seen?->worthNow], $told));
        }
    }

    /** Taken while it was worth its sum, its settling cut short: the coin's fall after that changes nothing. */
    public function testWhatWasTakenWhileItWasWorthItsSumStaysTaken(): void
    {
        $payment = $this->opened('10.00');
        Carbon::setTestNow(now()->addHours(40));
        $this->sent('late', $this->units($payment));
        self::assertSame('late', $this->check($payment, later: 300)->reference);
        $this->rate = '50000';
        self::assertSame('late', $this->check($this->naming($payment, 'late'), later: 300)->reference);
    }

    /** Closed as unpaid only once the wallet was read past the payment's end, on the network's clock. */
    public function testAPaymentIsClosedOnlyOnceItsWalletIsReadPastItsEnd(): void
    {
        $payment = $this->opened('10.00');
        $this->network->behind = 600;
        self::assertStringContainsString('is not read to payment', $this->thrown($payment, later: self::END + 600)->detail, 'a source that stands still says nothing of since');

        $this->network->behind = 0;
        $this->network->cut = true;
        self::assertStringContainsString('is not read to payment', $this->thrown($payment, later: 11)->detail, 'a list cut short');
        $this->network->cut = false;
        self::assertSame(OnlineState::Closed, $this->check($payment)->state);
    }

    /** A second gap, earlier than the first, takes nothing of it back. */
    public function testAGapOnceToldIsNeverTakenBack(): void
    {
        $payment = $this->opened('10.00');
        $this->network->gapUntil = now()->getTimestamp() + 1800;
        $this->thrown($payment, later: 2400);
        $this->network->gapUntil = now()->getTimestamp() - 5000;
        self::assertStringContainsString('may be missing', $this->thrown($payment, later: self::END)->detail);
    }

    /** Money for an amount still kept, come after the shop's asks ended, or after another paid: named, and dealt with once. */
    public function testMoneyThatComesLateIsFoundByItself(): void
    {
        [$late, $paid, $short, $quiet] = [$this->opened('10.00'), $this->opened('20.00'), $this->opened('30.00'), $this->opened('40.00')];
        $this->sent('first', $this->units($paid));
        self::assertSame('first', $this->check($paid)->reference);
        self::assertSame([], $this->arrived(), 'what paid is not owed');
        $paid->forceFill(['status' => PaymentStatus::Paid, 'reference' => 'first']);

        Carbon::setTestNow(now()->addHours(30));
        $reads = $this->network->reads;
        $this->sent('late', $this->units($late));
        $this->sent('second', $this->units($paid));
        $this->sent('less', Units::of('29', 18), $short->invoice['memo']);
        // The amount of one, with the memo of another: the memo's.
        $this->sent('mixed', $this->units($quiet), $late->invoice['memo']);
        $this->sent('nobody\'s', Units::of('7', 18));

        self::assertEqualsCanonicalizing([$late->id, $paid->id, $short->id], $this->arrived());
        self::assertEqualsCanonicalizing([$late->id, $paid->id, $short->id], $this->arrived());
        self::assertSame($reads + 1, $this->network->reads, 'read once in a while, for all');

        $verdict = $this->check($late);
        self::assertSame([OnlineState::Paid, 'late'], [$verdict->state, $verdict->reference]);
        self::assertStringContainsString('mixed', (string) $verdict->besides);
        $second = $this->check($paid);
        self::assertSame([OnlineState::Paid, 'second', null], [$second->state, $second->reference, $second->besides]);
        $this->assertHeld($short, 'less than it asked');

        self::assertSame([], $this->arrived(), 'each told once');
        $this->assertWaiting(false, $paid);
    }

    /** One paid already hears of more with its memo and short once; one whose record is silent is asked again. */
    public function testMoreMoneyOfAPaidPaymentThatIsShortIsToldOnce(): void
    {
        $payment = $this->opened('10.00')->forceFill(['status' => PaymentStatus::Paid, 'reference' => 'before']);
        $this->sent('less', Units::of('2', 18), $payment->invoice['memo']);
        self::assertSame([$payment->id], $this->arrived());
        $this->network->silent = ['less'];
        $thrown = $this->thrown($payment);
        self::assertSame([false, false], [$thrown->held, $thrown->moneyIn]);
        $this->network->silent = [];
        $this->assertHeld($payment, 'brought 2 USDT');
        self::assertSame([], $this->arrived());
        $this->assertWaiting(false, $payment);
    }

    /** A wallet out of reach: what is known already is said all the same, and nothing known is "could not ask". */
    public function testLateMoneyKnownAlreadyIsSaidThoughTheWalletCannotBeRead(): void
    {
        $payment = $this->opened('10.00');
        $this->sent('kept', $this->units($payment));
        $this->network->silent = ['kept'];
        $this->thrown($payment);
        Carbon::setTestNow(now()->addHours(5));
        $this->network->down = new GatewayUnavailableException('out of reach');
        self::assertSame([$payment->id], $this->arrived());

        $this->db()->table('chain_transfers')->delete();
        $this->expectException(GatewayUnavailableException::class);
        $this->arrived();
    }

    /** Another shop's payments at the same wallet are its own to find. */
    public function testLateMoneyIsFoundForTheShopsOwnPaymentsAlone(): void
    {
        $payment = $this->opened('10.00', bot: 77);
        $this->sent('theirs', $this->units($payment));
        self::assertSame([], $this->arrived());
        self::assertSame(0, $this->network->reads);

        $own = $this->opened('10.00');
        $this->sent('own', $this->units($own));
        self::assertSame([$own->id], $this->arrived());
    }

    /** Where one ask may not reach every hash given, each gets its turn, and one answered once the time was over stays so. */
    public function testEveryTransactionNamedGetsItsTurn(): void
    {
        $payment = $this->naming($this->opened('10.00'), 'a', 'b', 'c', 'd', 'e');
        $asked = [];
        foreach ([false, false, true] as $all) {
            [$this->network->looks, $this->network->asked] = [2, []];
            Carbon::setTestNow(now()->addSeconds(30));
            $all ? $this->assertWaiting(false, $payment) : self::assertFalse($this->thrown($payment)->held);
            $asked[] = $this->network->asked;
        }
        self::assertSame([['a', 'b'], ['c', 'd'], ['e']], $asked);

        Carbon::setTestNow(now()->addSeconds(self::END + 300));
        foreach ([false, false, true] as $n => $answered) {
            $this->network->looks = 2;
            Carbon::setTestNow(now()->addSeconds(30));
            $answered ? $this->assertWaiting(false, $payment) : self::assertFalse($this->thrown($payment)->held, "ask {$n}");
        }
        $this->sent('c', Units::of('3', 18));
        $this->network->looks = 2;
        $this->assertHeld($this->naming($payment, 'c'), 'brought 3 USDT', later: 60);
    }

    /** Made-up hashes cost the scheduler a call now and then, not one at every ask; the one just named is asked about each minute. */
    public function testATransactionTheNetworkDoesNotKnowRestsBeforeItIsAskedAboutAgain(): void
    {
        $payment = $this->naming($this->opened('10.00'), 'madeup', 'another');
        $asked = function (Payment $payment, int $seconds): array {
            $this->network->asked = [];
            Carbon::setTestNow(now()->addSeconds($seconds));
            $this->assertWaiting(false, $payment);

            return $this->network->asked;
        };
        self::assertSame(['madeup', 'another'], $asked($payment, 0));
        self::assertSame([[], ['another'], [], ['another']], [$asked($payment, 40), $asked($payment, 20), $asked($payment, 30), $asked($payment, 150)], 'the last one named may be on its way into a block');
        self::assertSame([[], ['madeup'], ['another'], []], [$asked($payment, 180), $asked($payment, 780), $asked($payment, 240), $asked($payment, 60)]);
        self::assertSame(['another'], $asked($this->naming($payment, 'madeup', 'another'), 60), 'given again');
        self::assertSame(['new'], $asked($this->naming($payment, 'madeup', 'another', 'new'), 0), 'one never asked about at once, and no other for it');

        // Its payment's time over, a rest is no word on it: asked about then, and answered.
        Carbon::setTestNow(Carbon::createFromTimestamp((int) $payment->invoice['ask_until'] - 60));
        $asked($payment, 0);
        $this->network->asked = [];
        $this->network->silent = ['madeup'];
        self::assertFalse($this->thrown($payment, later: 300)->held);
        $this->network->silent = [];
        self::assertSame([['madeup'], []], [$asked($payment, 60), $asked($payment, 60)]);

        // What the network comes to know is dealt with once it has rested.
        $this->sent('madeup', Units::of('3', 18));
        $this->assertWaiting(false, $payment);
        $this->assertHeld($payment, 'brought 3 USDT', later: 1200);
    }

    /** One final that moved nothing to the wallet never will: it is asked about once, and keeps no payment from being closed. */
    public function testATransactionThatIsFinalAndMovedNothingHereIsAskedAboutOnce(): void
    {
        $payment = $this->naming($this->opened('10.00'), 'elsewhere', 'unknown');
        $this->network->nothing = ['elsewhere'];
        $this->assertWaiting(false, $payment);
        Carbon::setTestNow(now()->addMinute());
        $this->assertWaiting(false, $payment);
        self::assertSame(['elsewhere', 'unknown', 'unknown'], $this->network->asked);

        self::assertSame(OnlineState::Closed, $this->check($this->naming($payment, 'elsewhere'), later: self::END + 300)->state);
        self::assertCount(3, $this->network->asked);
    }

    /**
     * An ask has so much time for what is named, and always asks about one: the rest are "could not ask", each in its turn —
     * one nothing is said of goes behind the others too —, and the payment is not closed before all were.
     */
    public function testAnAskEndsWhenTheTimeForWhatIsNamedIsOver(): void
    {
        $payment = $this->naming($this->opened('10.00'), 'silent', 'b', 'own');
        $this->network->silent = ['silent'];
        $gateway = new ChainGateway($this->network, Currency::USDT, 'wallet', $this->service(ChainBook::class), $this->rate(...), 0);
        Carbon::setTestNow(now()->addSeconds(self::END + 300));
        $ask = function () use ($gateway, $payment): string {
            Carbon::setTestNow(now()->addSeconds(30));
            try {
                return $gateway->check($payment)->state->name;
            } catch (GatewayUnavailableException $e) {
                self::assertFalse($e->held);

                return $e->detail;
            }
        };
        self::assertStringContainsString('nothing is said of silent', $ask());
        self::assertSame([], $this->network->asked);
        self::assertStringContainsString('was not asked about', $ask());
        self::assertSame(['b'], $this->network->asked);
        $this->network->transfers[] = new Transfer('own', $this->units($payment), (int) $payment->invoice['opened'] + 60);
        $this->db()->table('chain_wallets')->update(['cursor' => '1']);
        self::assertSame('Paid', $ask(), 'its own, the list having passed it over, in its turn');
    }

    /** A customer who opens one payment after another, paying none, is stopped before they take the wallet's amounts from all. */
    public function testACustomerAndAShopMayKeepSoManyAmountsAtOnce(): void
    {
        $first = $this->opened('1.00', user: 5);
        for ($i = 1; $i < ChainGateway::CUSTOMER_MOST; $i++) {
            $this->opened("{$i}.00", user: 5);
        }
        $refused = $this->refused(user: 5);
        self::assertSame(ChainGateway::TOO_MANY, $refused->getMessage());
        self::assertSame($first->invoice['units'], $this->opened('1.00', $first->id, user: 5)->invoice['units'], 'one opened already is opened again');
        $this->opened('1.00', user: 6);

        $this->sent('paid', $this->units($first));
        self::assertSame(OnlineState::Paid, $this->check($first)->state);
        $this->opened('1.00', user: 5);

        $rows = [];
        foreach (range(1, ChainGateway::SHOP_MOST) as $n) {
            $rows[] = ['wallet_id' => ChainWallet::query()->sole()->id, 'payment_id' => 100_000 + $n, 'bot_id' => 77, 'asked' => '1', 'units' => "x{$n}", 'tail' => 20_000 + $n, 'opened_at' => now(), 'until' => now()->addDay()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            $this->db()->table('chain_asks')->insert($chunk);
        }
        self::assertSame(ChainGateway::FULL, $this->refused(user: 7, bot: 77)->getMessage());
        $this->opened('1.00', user: 7);

        Carbon::setTestNow(now()->addDays(3));
        $this->opened('1.00', user: 5);
    }

    /** A payment's number used again — after a shop's restore — is another payment's: the old one's transfer pays it nothing. */
    public function testAPaymentsNumberUsedAgainIsNotPaidByTheOldOnesTransfer(): void
    {
        $old = $this->opened('10.00');
        $this->sent('old', $this->units($old));
        self::assertSame(OnlineState::Paid, $this->check($old)->state);

        Carbon::setTestNow(now()->addMinute());
        $new = $this->opened('10.00', $old->id);
        $this->assertWaiting(false, $new);
        self::assertSame(1, $this->db()->table('chain_asks')->count());
    }

    /** The old one unpaid, of another shop or customer: its row is not the new one's, whose money is found for its own shop. */
    public function testAPaymentsNumberUsedAgainByAnotherShopOrCustomerKeepsNothingOfTheOldOne(): void
    {
        foreach ([[77, 1], [1, 2]] as [$bot, $user]) {
            $old = $this->opened('10.00', user: $user, bot: $bot);
            Carbon::setTestNow(now()->addHours(3));
            $new = $this->opened('10.00', $old->id, user: 1);
            self::assertSame([1, 1], array_values((array) $this->db()->table('chain_asks')->where('payment_id', $new->id)->sole(['bot_id', 'user_id'])));

            // The old customer pays what they were shown, now.
            if ($this->units($old) !== $this->units($new)) {
                $this->sent("old {$old->id}", $this->units($old));
                self::assertSame(OnlineState::Waiting, $this->check($new)->state);
            }
            Carbon::setTestNow(now()->addHours(5));
            $this->sent("late {$new->id}", $this->units($new));
            self::assertSame([$new->id], $this->arrived());
            self::assertSame("late {$new->id}", $this->check($new)->reference);
        }
    }

    /** One the list has and no record ever bears out is asked about for as long as its amount is kept, and no longer. */
    public function testLateMoneyIsNamedOnlyWhileItsAmountIsKept(): void
    {
        [$payment, $other] = [$this->opened('10.00'), $this->opened('10.00', bot: 77)];
        Carbon::setTestNow(now()->addHours(10));
        $this->opened('30.00');
        $this->sent('listed', $this->units($payment));
        $this->sent('theirs', $this->units($payment), $other->invoice['memo']);
        self::assertSame([$payment->id], $this->arrived());
        Carbon::setTestNow(now()->addHours(ChainGateway::RESERVED_HOURS - 10));
        self::assertSame([$payment->id], $this->arrived());

        Carbon::setTestNow(now()->addHours(3));
        self::assertSame([], $this->arrived(), 'another payment\'s still is');
        Carbon::setTestNow(now()->addHours(10));
        [$reads, $asked] = [$this->network->reads, $this->network->asked];
        self::assertSame([], $this->arrived());
        self::assertSame([$reads, $asked], [$this->network->reads, $this->network->asked], 'with no amount kept, no network is asked');
    }

    /** What a network must keep to is held where it is used: an id it does not read again, a coin with no decimal to spare. */
    public function testANetworkThatDoesNotReadItsOwnIdAgainIsACodesFault(): void
    {
        self::assertSame(['transaction' => 'abc'], $this->gateway()->typed($this->opened('10.00'), 'abc'));
        $this->network->rewrites = true;
        $this->expectException(\LogicException::class);
        $this->gateway()->typed($this->opened('10.00'), 'abc');
    }

    /** One transaction may pay several payments, and one twice: each sum of it counts by itself, one payment each. */
    public function testEachSumOfABatchPaysOnePayment(): void
    {
        [$one, $two] = [$this->opened('10.00'), $this->opened('20.00')];
        foreach ([$one, $two, $one] as $payment) {
            $this->sent('batch', $this->units($payment));
        }

        self::assertSame(['batch', 'batch'], [$this->check($one)->reference, $this->check($two)->reference]);
        self::assertSame(3, $this->db()->table('chain_transfers')->count());
        self::assertSame([$one->id, $two->id], $this->db()->table('chain_transfers')->whereNotNull('payment_id')->orderBy('payment_id')->pluck('payment_id')->all());
    }

    /** A transfer that paid one payment pays no other, even one whose amount it is. */
    public function testATransferSpentIsNobodyElses(): void
    {
        $payment = $this->opened('10.00');
        $this->sent('spent', $this->units($payment));
        $this->db()->table('chain_transfers')->insert(['wallet_id' => ChainWallet::query()->sole()->id, 'transaction' => 'spent', 'units' => $this->units($payment), 'made_at' => now(), 'payment_id' => 999]);

        self::assertSame(OnlineState::Waiting, $this->check($payment)->state);
        self::assertSame(OnlineState::Waiting, $this->check($this->naming($payment, 'spent'))->state);
    }

    /** What the network no longer lists is not "nothing came" — for the payments of that time alone; a hash still settles one. */
    public function testAGapInTheListIsNoWordOfNoMoney(): void
    {
        $before = $this->opened('10.00');
        Carbon::setTestNow(now()->addHours(2));
        $this->network->gapUntil = now()->getTimestamp() - 1800;
        try {
            $this->check($before);
            self::fail('closed as unpaid');
        } catch (GatewayUnavailableException $e) {
            self::assertSame([false, true], [$e->held, str_contains($e->detail, 'may be missing')]);
        }

        $after = $this->opened('10.00');
        self::assertSame(OnlineState::Waiting, $this->check($after)->state);

        $this->sent('found', $this->units($before));
        self::assertSame(OnlineState::Paid, $this->check($this->naming($before, 'found'))->state);
    }

    /** A coin is written as people know it, not by the code it is stored under: TON's is GRAM since its renaming. */
    public function testACoinIsNamedToPeopleByWhatTheyKnowItAs(): void
    {
        self::assertStringContainsString('GRAM · UQ', (string) $this->service(TonChainDriver::class)->summary(['address' => 'UQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_p0p', 'coin' => 'TON']));

        $gateway = new ChainGateway($this->network, Currency::TON, 'wallet', $this->service(ChainBook::class), $this->rate(...));
        $payment = $this->payment(1);
        $request = static fn(Currency $currency): OnlineRequest => new OnlineRequest('amo-1-abc', 1_000_000, 'https://shop.example/cb', 'سفارش', currency: $currency, currencyAmount: '5.0000', currencyRate: '200000');
        try {
            $gateway->open($payment, $request(Currency::USDT));
            self::fail('asked in another coin');
        } catch (GatewayUnavailableException $e) {
            self::assertStringContainsString('has no GRAM amount to ask', $e->detail);
        }
        $payment->forceFill(['invoice' => $gateway->open($payment, $request(Currency::TON))->details]);
        $this->sent('short', Units::of('4', 18), $payment->invoice['memo']);
        Carbon::setTestNow(now()->addSeconds(self::END + 300));
        try {
            $gateway->check($payment);
            self::fail('paid short');
        } catch (GatewayUnavailableException $e) {
            self::assertStringContainsString('brought 4 GRAM to', $e->detail);
        }
    }

    public function testAWalletWithNoAmountLeftOpensNothing(): void
    {
        $first = $this->opened('10.00');
        $wallet = ChainWallet::query()->sole()->id;
        $taken = (int) $this->db()->table('chain_asks')->value('tail');
        self::assertSame(0, $taken % 100, 'two digits first');
        $rows = [];
        foreach (range(1, 9999) as $tail) {
            if ($tail !== $taken && $tail !== 1234) {
                $rows[] = ['wallet_id' => $wallet, 'payment_id' => 100_000 + $tail, 'asked' => '1', 'units' => "x{$tail}", 'tail' => $tail, 'opened_at' => now(), 'until' => now()->addDay()];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            $this->db()->table('chain_asks')->insert($chunk);
        }

        self::assertSame('10001234' . str_repeat('0', 12), $this->units($this->opened('10.00')), 'the last one free');
        try {
            $this->opened('10.00');
            self::fail('an amount asked twice');
        } catch (GatewayUnavailableException $e) {
            self::assertStringContainsString('set another wallet address in the payment method', $e->detail);
        }
        self::assertSame($first->invoice['units'], $this->opened('10.00', $first->id)->invoice['units'], 'its own stays its own');
    }

    private function gateway(): ChainGateway
    {
        return new ChainGateway($this->network, Currency::USDT, 'wallet', $this->service(ChainBook::class), $this->rate(...));
    }

    private function rate(): ?string
    {
        return $this->rate;
    }

    /**
     * @phpstan-impure the wallets are read, and time goes by
     * @return list<int>
     */
    private function arrived(): array
    {
        return $this->gateway()->arrived();
    }

    /** A payment by its id, its shop's and its customer's alone: nothing here reads its row. */
    private function payment(int $id, ?int $user = null, int $bot = 1): Payment
    {
        return (new Payment())->forceFill(['id' => $id, 'bot_id' => $bot, 'amount' => '1000000.00', 'status' => PaymentStatus::Pending])
            ->setRelation('order', (new Order())->forceFill(['user_id' => $user ?? 1000 + $id]));
    }

    /** A payment of `$amount`, opened, of a customer of its own. */
    private function opened(string $amount, ?int $id = null, ?int $user = null, int $bot = 1): Payment
    {
        self::assertTrue(is_numeric($amount));
        $payment = $this->payment($id ?? ++$this->payments, $user, $bot);
        $invoice = $this->gateway()->open($payment, new OnlineRequest('amo-1-abc', 1_000_000, 'https://shop.example/cb', 'سفارش', currency: Currency::USDT, currencyAmount: $amount, currencyRate: '100000'));

        return $payment->forceFill(['link' => $invoice->url, 'link_expires_at' => $invoice->expiresAt, 'invoice' => $invoice->details]);
    }

    private function units(Payment $payment): string
    {
        return (string) ($payment->invoice['units'] ?? '');
    }

    private function sent(string $transaction, string $units, ?string $memo = null): void
    {
        $this->network->transfers[] = new Transfer($transaction, $units, now()->getTimestamp(), $memo);
    }

    private function naming(Payment $payment, string ...$transactions): Payment
    {
        $named = [
            'heard' => array_map(static fn(string $id): array => ['transaction' => $id], array_values($transactions)),
            OnlinePayments::NAMED_UNTIL => now()->addHours(OnlinePayments::NAMED_HOURS)->getTimestamp(),
        ];

        return (clone $payment)->forceFill(['invoice' => $named + ($payment->invoice ?? [])]);
    }

    private function check(Payment $payment, int $later = 0): OnlineVerdict
    {
        Carbon::setTestNow(now()->addSeconds($later));

        return $this->gateway()->check($payment);
    }

    private function assertWaiting(bool $moneyIn, Payment $payment, string $message = ''): void
    {
        $verdict = $this->check($payment);
        self::assertSame([OnlineState::Waiting, $moneyIn], [$verdict->state, $verdict->moneyIn], $message);
    }

    /** What is thrown when it cannot be said, or is held. */
    private function thrown(Payment $payment, int $later = 0): GatewayUnavailableException
    {
        try {
            $state = $this->check($payment, $later)->state;
        } catch (GatewayUnavailableException $e) {
            return $e;
        }
        self::fail("answered: {$state->name}");
    }

    private function assertHeld(Payment $payment, string $said, int $later = 0): GatewayUnavailableException
    {
        $held = $this->thrown($payment, $later);
        self::assertTrue($held->held, $held->detail);
        self::assertStringContainsString($said, $held->detail);

        return $held;
    }

    /** An opening that is refused. */
    private function refused(int $user, int $bot = 1): GatewayUnavailableException
    {
        try {
            $this->opened('1.00', user: $user, bot: $bot);
        } catch (GatewayUnavailableException $e) {
            return $e;
        }
        self::fail('opened');
    }
}
