<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Support\Sleeper;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Drivers\Chain\ChainGateway;
use App\Modules\Payments\Drivers\Chain\Look;
use App\Modules\Payments\Drivers\Chain\LookState;
use App\Modules\Payments\Drivers\Chain\Models\ChainWallet;
use App\Modules\Payments\Drivers\Chain\Reading;
use App\Modules\Payments\Drivers\Chain\ReadTime;
use App\Modules\Payments\Drivers\Chain\Ton\TonCell;
use App\Modules\Payments\Drivers\Chain\Ton\TonNetwork;
use App\Modules\Payments\Drivers\Chain\Wallet;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\DTO\CoinTransfer;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Users\Models\User;
use App\Support\Persian;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Monolog\Level;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tests\Fakes\RecordingSleeper;
use Tests\HttpTestCase;
use Tests\Support\FakeToncenter;

/**
 * USDT and GRAM sent straight to the owner's wallet on TON: a payment has a memo and an amount of its own; a transfer with
 * its memo and no less than its ask, or of exactly its amount, settles it, once. USDT is read at the owner's own jetton
 * wallet, GRAM at the wallet itself, where a contract's change and money bounced back pay nothing and a new wallet's
 * aborted transaction does. The hash a payer has, another of the trace, leads to the shop's, however many were paid in it.
 * A list that passes a transaction over is never read past, one too large is asked for in parts, and one of an index that
 * stands still is not all there was. What every network's gateway does alike is ChainGatewayTest's.
 */
final class TonChainPaymentsTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $usdt;
    private FakeToncenter $ton;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->ton = $this->outgoingFake(FakeToncenter::class);
        $this->customer = $this->customer();
        $this->usdt = $this->tonChainMethod();
    }

    public function testACheckoutShowsTheWalletAnAmountAndAMemoOfItsOwn(): void
    {
        $result = $this->topUp('1000000');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $payment = $result->payment()->refresh();
        $coin = $result->payLink()->coin;
        self::assertInstanceOf(CoinTransfer::class, $coin);
        self::assertSame([Currency::USDT, 'TON (The Open Network)', FakeToncenter::WALLET], [$coin->coin, $coin->network, $coin->address]);
        self::assertMatchesRegularExpression('/\A10\.00(?!00)\d{1,2}\z/', $coin->amount);
        self::assertMatchesRegularExpression('/\A\d{8}\z/', (string) $coin->memo);
        self::assertSame('ton://transfer/' . FakeToncenter::WALLET . '?jetton=' . TonNetwork::USDT_FRIENDLY . "&amount={$payment->invoice['units']}&text={$coin->memo}", $coin->uri);
        self::assertSame(FakeToncenter::jettonWallet(FakeToncenter::WALLET), ChainWallet::query()->sole()->account, 'asked of USDT\'s master, once');
        self::assertCount(1, $this->ton->asked('/runGetMethod'));
        self::assertSame([FakeToncenter::KEY], array_values(array_unique(array_column($this->ton->calls, 'key'))));

        $this->opened('2000000');
        self::assertCount(1, $this->ton->asked('/runGetMethod'));
    }

    public function testGramIsAskedAtTheWalletItself(): void
    {
        $payment = $this->opened('1000000', $this->gram());
        $coin = $this->service(GatewayRegistry::class)->forPayment($payment)?->initiate($payment)->link?->coin;

        self::assertInstanceOf(CoinTransfer::class, $coin);
        self::assertMatchesRegularExpression('/\A5\.0000(?!00)\d{1,2}\z/', $coin->amount, '1,000,000 Toman at 200,000');
        self::assertSame('ton://transfer/' . FakeToncenter::WALLET . "?amount={$payment->invoice['units']}&text={$coin->memo}", $coin->uri);
        self::assertSame([FakeToncenter::WALLET, 0], [ChainWallet::query()->sole()->account, count($this->ton->asked('/runGetMethod'))]);
    }

    public function testATransferWithItsMemoOrOfItsExactAmountSettlesItsPaymentOnce(): void
    {
        foreach ([$this->usdt, $this->gram()] as $n => $method) {
            $memo = $this->opened('1000000', $method);
            $amount = $this->opened('2000000', $method);
            $more = $this->opened('3000000', $method);
            self::assertSame(OnlineState::Waiting, $this->check($memo));

            $ids = [$this->ton->pay($memo), $this->ton->pay($amount, memo: false)];
            $send = $method === $this->usdt ? $this->ton->usdt(...) : $this->ton->gram(...);
            $ids[] = $send((string) ((int) $more->invoice['units'] + 77), $more->invoice['memo']);
            $this->later(20);
            self::assertSame([OnlineState::Paid, OnlineState::Paid, OnlineState::Paid], [$this->check($memo), $this->check($amount), $this->check($more)]);
            self::assertSame($ids, [$memo->refresh()->reference, $amount->refresh()->reference, $more->refresh()->reference]);
            self::assertSame([PaymentStatus::Paid, OrderStatus::Fulfilled], [$memo->status, $memo->order->status]);
            self::assertSame(($n + 1) * 6_000_000 . '.00', $this->customer->balance());
            self::assertSame(OnlineState::Paid, $this->check($memo));
            self::assertSame(($n + 1) * 6_000_000 . '.00', $this->customer->balance());
        }
    }

    /** A small trial first is waited past; only the shop's asks over, with no more come, is it held. */
    public function testATransferWithTheMemoAndLessThanTheAskIsHeldOnceThePaymentsTimeIsOver(): void
    {
        $payment = $this->opened('1000000');
        $id = $this->ton->usdt('9700000', $payment->invoice['memo']);
        self::assertSame([OnlineState::Waiting, true, true], [$this->check($payment), OnlinePayments::hasMoneyIn($payment->refresh()), OnlinePayments::cameShort($payment)]);
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES + 5) * 60);

        try {
            $this->check($payment);
            self::fail('settled for less');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString("transaction {$id} brought 9.7 USDT", $e->detail);
            self::assertStringContainsString('with this payment\'s memo', $e->detail);
        }
        self::assertSame([PaymentService::NOTE_HELD, PaymentStatus::Pending, '0.00'], [$payment->refresh()->note, $payment->status, $this->customer->balance()]);
    }

    /** All a wallet's list holds beside payments, each of a payment's exact amount. */
    public function testNothingElseSettlesAPayment(): void
    {
        $gram = $this->opened('1000000', $this->gram());
        $units = (string) $gram->invoice['units'];
        $this->ton->other('0xd53276db', $units);
        $this->ton->other('0x7362d09c', $units);
        $this->ton->bouncedBack($units);
        $this->ton->bouncedBack($units, own: true);
        $this->ton->out($units);
        $this->ton->usdt($units, $gram->invoice['memo']);
        $this->ton->gram($units, $gram->invoice['memo'], FakeToncenter::OTHER_WALLET);
        $this->ton->gram($units, at: now()->getTimestamp() - 300);
        $this->ton->gram((string) ((int) $units - 1));
        $this->ton->gram('0', $gram->invoice['memo']);

        $usdt = $this->opened('1000000');
        $units = (string) $usdt->invoice['units'];
        $this->ton->usdt($units, $usdt->invoice['memo'], failed: true);
        $this->ton->usdt($units, $usdt->invoice['memo'], own: true);
        $this->ton->usdt($units, $usdt->invoice['memo'], FakeToncenter::OTHER_WALLET);
        $this->ton->gram($units, $usdt->invoice['memo']);
        $this->later(20);

        self::assertSame([OnlineState::Waiting, OnlineState::Waiting], [$this->check($gram), $this->check($usdt)]);
        self::assertSame([false, false, '0.00'], [OnlinePayments::hasMoneyIn($gram->refresh()), OnlinePayments::hasMoneyIn($usdt->refresh()), $this->customer->balance()]);
    }

    /** A wallet never used keeps the money of a transaction that reads as aborted. */
    public function testGramThatCameToANewWalletCounts(): void
    {
        $payment = $this->opened('1000000', $this->gram());
        self::assertSame('0', ChainWallet::query()->sole()->cursor, 'no transaction yet');
        $this->ton->gram((string) $payment->invoice['units'], new: true);

        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /** A comment made to be unreadable stops no list, and its amount is read all the same. */
    public function testATransferWhoseMessageToncenterCannotReadIsReadByItsBody(): void
    {
        $payment = $this->opened('1000000');
        $this->ton->usdt('123', garbled: true);
        $id = $this->ton->usdt((string) $payment->invoice['units'], garbled: true);

        self::assertSame([OnlineState::Paid, $id], [$this->check($payment), $payment->refresh()->reference]);
    }

    /** The list is not believed alone: the transfer is read once more by its hash, and no other answer is taken for it. */
    public function testATransferTheListNamesSettlesOnlyOnceItsOwnRecordIsRead(): void
    {
        $first = $this->opened('1000000');
        $second = $this->opened('2000000');
        $this->later(20);
        $other = $this->ton->pay($first);
        $this->ton->pay($second);
        self::assertSame(OnlineState::Paid, $this->check($first));

        // The wallet was read just now: the one call left is about the second's own transfer.
        $another = ['transactions' => [['account' => ChainWallet::query()->sole()->account, 'hash' => base64_encode((string) hex2bin($other))]]];
        foreach ([null, $another, ['transactions' => null], ['traces' => []]] as $instead) {
            $asked = count($this->ton->asked('/transactions', 'account'));
            $this->answerLost('/transactions', $instead === null ? null : new Response(200, [], (string) json_encode($instead)));
            $this->assertAskedAgain($second, '');
            self::assertCount($asked, $this->ton->asked('/transactions', 'account'));
        }
        self::assertSame(OnlineState::Paid, $this->check($second));
    }

    public function testAnyHashOfTheTraceLeadsToTheShopsTransaction(): void
    {
        foreach (['senders', 'signed', null] as $n => $which) {
            $payment = $this->opened((string) (1_000_000 * ($n + 1)));
            self::assertSame(OnlineState::Waiting, $this->check($payment));
            $gap = $this->ton->usdt('7');
            $id = $this->ton->pay($payment);
            $pasted = $which === null ? $id : $this->ton->{$which}($id);
            // The wallet's list cannot be read: the hash alone settles it.
            $this->ton->lose($gap);
            $this->later(TonNetwork::TRACE_SECONDS + 1);
            $this->assertAskedAgain($payment, 'says it follows');

            self::assertSame(OnlineState::Paid, $this->give($payment, 'https://tonscan.org/tx/' . base64_encode((string) hex2bin($pasted))), (string) $which);
            self::assertSame($id, $payment->refresh()->reference);
            $this->ton->lose($gap, false);
            // A wallet that failed twice is left alone a while.
            $this->later(60);
        }
        self::assertSame('6000000.00', $this->customer->balance());
    }

    public function testAHashOfAnotherSumHoldsAndOneOfNothingOfTheWalletsDoesNot(): void
    {
        $payment = $this->opened('1000000');
        $elsewhere = $this->ton->usdt((string) $payment->invoice['units'], to: FakeToncenter::OTHER_WALLET);
        self::assertSame([OnlineState::Waiting, OnlineState::Waiting], [$this->give($payment, $this->ton->senders($elsewhere)), $this->give($payment, str_repeat('b', 64))]);
        self::assertFalse(OnlinePayments::isHeld($payment->refresh()));

        $less = $this->ton->usdt('9000000');
        $this->later(TonNetwork::TRACE_SECONDS + 1);
        try {
            $this->give($payment, $this->ton->senders($less));
            self::fail('settled for less');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString("transaction {$less} brought 9 USDT", $e->detail);
        }
    }

    /** A hash given at once: the money is on its way, or in and not final; neither settles, and neither is «nothing». */
    public function testATraceStillGoingOnIsWaitedFor(): void
    {
        $payment = $this->opened('1000000');
        $id = $this->ton->pay($payment);
        $this->ton->pend($id, there: false);
        self::assertSame(OnlineState::Waiting, $this->give($payment, $this->ton->senders($id)));
        self::assertFalse(OnlinePayments::hasMoneyIn($payment->refresh()));

        $this->ton->finish($id);
        $this->ton->pend($id);
        $this->later(60);
        self::assertSame(OnlineState::Waiting, $this->check($payment));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));

        $this->ton->finish($id);
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /**
     * The wallet's own transaction named in the second before it is final, while it still reads as undone: that is no
     * word that it brought nothing — the hash is asked about again, and what it brought then is judged.
     */
    public function testTheWalletsOwnTransactionNamedBeforeItIsFinalIsAskedAgain(): void
    {
        $payment = $this->opened('1000000');
        $less = $this->ton->usdt('9700000');
        $this->ton->pend($less, undone: true);
        self::assertSame(OnlineState::Waiting, $this->give($payment, $less));

        $this->ton->finish($less);
        $this->later(60);
        try {
            $this->check($payment);
            self::fail('the hash was never asked about again');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString("transaction {$less} brought 9.7 USDT", $e->detail);
        }
    }

    /** The wallet's transaction is written whole, and toncenter calls it `confirmed` only: it may still be undone. */
    public function testATransactionOnlyConfirmedIsNotJudgedYet(): void
    {
        $payment = $this->opened('1000000');
        $less = $this->ton->usdt('9700000');
        $this->ton->pend($less);

        self::assertSame(OnlineState::Waiting, $this->give($payment, $less));
    }

    /**
     * An exchange pays hundreds of people at once, in a trace past what the shop reads, takes its fee off the sum and shows
     * its own transaction's hash: the wallet's part of it is found all the same, and waits for support.
     */
    public function testTheHashOfAPayoutToManyLeadsToTheWalletsPartOfIt(): void
    {
        $payment = $this->opened('1000000');
        $this->ton->usdt('4000000');
        $id = $this->ton->usdt('9700000');
        $this->ton->crowd($id, 1000);
        $this->later(TonNetwork::TRACE_SECONDS + 1);

        try {
            $this->give($payment, $this->ton->senders($id));
            self::fail('settled for less');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held, $e->detail);
            self::assertStringContainsString("transaction {$id} brought 9.7 USDT", $e->detail);
        }

        // By its message's hash there is only the trace, too large to read: no word of it.
        try {
            $this->network()->find($this->jettons(), $this->ton->signed($id));
            self::fail('an answer that was not read is taken for one');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->oversized);
        }
    }

    /** What a known transaction of others led to is said only once its trace has had its time, by the network's own clock. */
    public function testNothingIsSaidOfAnothersTransactionBeforeItsTraceHadItsTime(): void
    {
        $elsewhere = $this->ton->senders($this->ton->usdt('5000000', to: FakeToncenter::OTHER_WALLET));
        $here = $this->ton->usdt('5000000');
        $find = function (string $hash): array {
            $look = $this->network()->find($this->jettons(), $hash);

            return [$look->state, array_column($look->transfers, 'transaction')];
        };
        self::assertSame([[LookState::Unknown, []], [LookState::Pending, [$here]]], [$find($elsewhere), $find($this->ton->senders($here))]);

        $this->ton->stall();
        $this->later(TonNetwork::TRACE_SECONDS + 1);
        self::assertSame([[LookState::Unknown, []], [LookState::Pending, [$here]]], [$find($elsewhere), $find($this->ton->senders($here))]);

        $this->ton->stall(false);
        self::assertSame([[LookState::Unknown, []], [LookState::Final, [$here]]], [$find($elsewhere), $find($this->ton->senders($here))], 'nothing yet: a slow trace may still bring it');
        $this->later(TonNetwork::SLOW_TRACE_SECONDS);
        self::assertSame([[LookState::Final, []], [LookState::Final, [$here]]], [$find($elsewhere), $find($this->ton->senders($here))]);

        // A list with a gap there does not say what the trace brought.
        $this->ton->usdt('1');
        $lost = $this->ton->usdt('6000000');
        $this->ton->usdt('1');
        $this->ton->lose($lost);
        $this->assertUnread(fn(): Look => $this->network()->find($this->jettons(), $this->ton->senders($lost)), 'says it follows');
    }

    /**
     * A stranger's transaction too large to read, made about when the transfer came, does not shut its sender's hash: what
     * can be read is, and only a hash that leads to nothing there is left unanswered — it may lead to the large one.
     */
    public function testATooLargeNeighbourDoesNotShutASendersHash(): void
    {
        $before = $this->ton->usdt('3');
        $id = $this->ton->usdt('9700000');
        $this->later(200);
        $large = $this->ton->usdt('1');
        $this->ton->swell($large, 1_100_000);
        $after = $this->ton->usdt('2');
        $this->ton->swell($this->ton->usdt('4'), 1_100_000);
        $elsewhere = $this->ton->usdt('5', to: FakeToncenter::OTHER_WALLET);
        $find = fn(string $of): Look => $this->network()->find($this->jettons(), $this->ton->senders($of));
        self::assertSame([LookState::Unknown, []], [$find($elsewhere)->state, $find($large)->transfers], 'their traces may still go on');

        foreach ([TonNetwork::TRACE_SECONDS + 1, TonNetwork::SLOW_TRACE_SECONDS] as $seconds) {
            $this->later($seconds);
            foreach ([$before, $id, $after] as $of) {
                self::assertSame([LookState::Final, [$of]], [$find($of)->state, array_column($find($of)->transfers, 'transaction')]);
            }
            foreach ([$large, $elsewhere] as $of) {
                $this->assertUnread(fn(): Look => $find($of), 'one transaction alone is more than the shop reads of an answer');
            }
        }

        // A transfer that was long on its way, behind such a one.
        $slow = $this->ton->usdt('6');
        $this->ton->delay($slow, 1000);
        self::assertSame([$slow], array_column($find($slow)->transfers, 'transaction'));
    }

    /** The hash may be of what the trace did after the wallet had its money, long after: that is looked back from as far. */
    public function testAHashOfWhatCameAfterTheTransferLeadsToItToo(): void
    {
        $id = $this->ton->usdt('9700000');
        $this->ton->delay($id, -1000);
        foreach ([1301, TonNetwork::SLOW_TRACE_SECONDS + 1] as $seconds) {
            $this->later($seconds);
            self::assertSame([$id], array_column($this->network()->find($this->jettons(), $this->ton->senders($id))->transfers, 'transaction'), 'never "it brought nothing", which is for good');
        }
    }

    /** On a crowded network a transfer may take long to come: its sender's hash is waited on, and finds it once it did. */
    public function testATransferLongOnItsWayIsFoundFromItsSendersHash(): void
    {
        $payment = $this->opened('1000000');
        $this->later(1000);
        $id = $this->ton->usdt('9700000');
        $this->ton->delay($id, 1000);
        $this->ton->lose($id);
        self::assertSame(OnlineState::Waiting, $this->give($payment, $this->ton->senders($id)));
        self::assertFalse(OnlinePayments::hasMoneyIn($payment->refresh()));

        $this->ton->lose($id, false);
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES + 1) * 60);
        try {
            $this->check($payment);
            self::fail('closed with its money in the wallet');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held, $e->detail);
            self::assertStringContainsString("transaction {$id} brought 9.7 USDT", $e->detail);
        }
    }

    /** The hour a slow trace is given is read like any list: in shorter pages when too large, and never cut in silence. */
    public function testTheHourOfASlowTraceIsReadWholeOrNotAtAll(): void
    {
        $id = $this->ton->usdt('9700000');
        $this->ton->delay($id, 1000);
        for ($i = 1; $i <= 6; $i++) {
            $this->ton->swell($this->ton->usdt((string) $i), 400_000);
        }
        $find = fn(): Look => $this->network()->find($this->jettons(), $this->ton->senders($id));
        self::assertSame([$id], array_column($find()->transfers, 'transaction'));

        for ($i = 1; $i <= 600; $i++) {
            $this->ton->usdt('1');
        }
        $this->assertUnread($find, 'or more in the 120 minutes');
    }

    /** Only a trace still going on is waited for: in any other the shop's own transaction, final, is all there is of it. */
    public function testATraceToncenterCouldNotFinishKeepsNoFinalTransferWaiting(): void
    {
        $here = $this->ton->usdt('5000000');
        $elsewhere = $this->ton->usdt('5000000', to: FakeToncenter::OTHER_WALLET);
        $states = [];
        foreach ([['complete', false], ['pending', false], ['complete', true], ['broken', false]] as [$state, $incomplete]) {
            foreach ([$here, $elsewhere] as $id) {
                $this->ton->judge($id, $state, $incomplete);
                $states[$state . ($incomplete ? ', incomplete' : '')][] = $this->network()->find($this->jettons(), $this->ton->signed($id))->state;
            }
        }

        self::assertSame([
            'complete' => [LookState::Final, LookState::Final],
            'pending' => [LookState::Pending, LookState::Unknown],
            'complete, incomplete' => [LookState::Pending, LookState::Unknown],
            'broken' => [LookState::Final, LookState::Unknown],
        ], $states);
    }

    /** toncenter's index may stand still and go on answering: its list then says nothing of what came since. */
    public function testAnIndexThatStandsStillIsNoWordThatNothingCame(): void
    {
        $payment = $this->opened('1000000');
        $this->ton->stall();
        $this->later(60);
        $this->ton->pay($payment);
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES + 1) * 60);

        $this->assertAskedAgain($payment, 'stands still');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('2000000')->outcome, 'no address is shown that cannot be read');

        $this->ton->stall(false);
        $this->later(11);
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /** What the index had taken in before it stood still is kept; it is not all there was. */
    public function testWhatAnIndexThatStandsStillListsIsReadAsFarAsItGoes(): void
    {
        $id = $this->ton->usdt('5');
        $this->ton->stall();
        $stood = now()->getTimestamp();
        $this->later(3600);
        $reading = $this->read($this->jettons(), '0');

        self::assertSame([[$id], $stood], [array_column($reading->transfers, 'transaction'), $reading->upTo]);
        self::assertSame([[], $stood], [$this->read($this->jettons(), $reading->cursor)->transfers, $this->read($this->jettons(), $reading->cursor)->upTo]);
    }

    /** A stranger's huge messages make a page too large to read: it is asked for in shorter ones, and stops nothing. */
    public function testAPageTooLargeToReadIsAskedForInShorterOnes(): void
    {
        $sent = [];
        for ($i = 1; $i <= 12; $i++) {
            $sent[] = $this->ton->usdt((string) $i);
        }
        foreach ([3, 4, 5, 9] as $n) {
            $this->ton->swell($sent[$n], 400_000);
        }
        [$transfers, $cursor, $complete, $reads] = [[], '0', false, 0];
        while (!$complete && $reads++ < 3) {
            $reading = $this->read($this->jettons(), $cursor);
            [$transfers, $cursor, $complete] = [[...$transfers, ...array_column($reading->transfers, 'transaction')], $reading->cursor, $reading->upTo !== null];
        }

        self::assertSame([$sent, true, null], [$transfers, $complete, $reading->gapUntil ?? null]);
    }

    /** One larger than all the shop reads stops neither an opening nor the reading of what comes after it, and is told as a gap. */
    public function testATransactionTooLargeByItselfIsReadPastAndToldAsAGap(): void
    {
        $logs = $this->logs();
        [$unpaid, $payment] = [$this->opened('2000000'), $this->opened('1000000')];
        $this->later(20);
        $this->ton->swell($this->ton->usdt('1'), 1_100_000);
        $this->ton->swell($this->ton->usdt('2'), 1_100_000);
        self::assertSame(CheckoutOutcome::Link, $this->topUp('3000000')->outcome, 'the newest of the wallet is too large');
        self::assertSame(OnlineState::Waiting, $this->check($payment), 'nothing after it yet');

        $this->ton->pay($payment);
        $this->later(20);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertTrue($logs->hasWarningThatContains('could not be read, and what came after it is read on'));
        $this->assertAskedAgain($unpaid, 'may be missing');

        $this->later(20);
        $after = $this->opened('4000000');
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES + 5) * 60);
        self::assertSame(OnlineState::Closed, $this->check($after));
    }

    /**
     * What came between them is read, for up to 16 of them in a row: it is somebody's transfer, whose customer is told that
     * nothing came, and whose hash leads nowhere, if it is stepped past with them.
     */
    public function testWhatCameBetweenTransactionsTooLargeIsReadWithTheRest(): void
    {
        $many = str_repeat('L', 16);
        foreach (['LS', 'LSL', 'LSLS', 'LLLSL', 'LLLSLS', 'LLLSLLLLS', 'LLLLLSLLS', 'LLLSSSLS', "{$many}SL", "S{$many}S{$many}S"] as $pattern) {
            $this->ton->usdt('5');
            $cursor = $this->network()->start($this->jettons())->cursor;
            [$small, $read] = [[], []];
            foreach (str_split($pattern) as $size) {
                $id = $this->ton->usdt('7');
                $size === 'L' ? $this->ton->swell($id, 1_100_000) : $small[] = $id;
                $this->later(5);
            }
            for ($reads = 0; $reads < 3; $reads++) {
                $reading = $this->read($this->jettons(), $cursor);
                [$cursor, $read] = [$reading->cursor, [...$read, ...array_column($reading->transfers, 'transaction')]];
            }
            self::assertSame($small, $read, $pattern);
            foreach ($small as $id) {
                self::assertSame([$id], array_column($this->network()->find($this->jettons(), $this->ton->senders($id))->transfers, 'transaction'), $pattern);
            }
            $this->later(TonNetwork::SLOW_TRACE_SECONDS);
        }

        $payment = $this->opened('1000000');
        for ($i = 0; $i < 3; $i++) {
            $this->ton->swell($this->ton->usdt('1'), 1_100_000);
        }
        $paid = $this->ton->pay($payment);
        $this->ton->swell($this->ton->usdt('1'), 1_100_000);
        $this->later(20);
        self::assertSame([OnlineState::Paid, $paid], [$this->check($payment), $payment->refresh()->reference]);
    }

    /** One between more of them than that may be stepped past: nothing is closed meanwhile, and it is told as a gap. */
    public function testWhatIsSteppedPastBetweenMoreOfThemIsToldAsAGap(): void
    {
        $cursor = $this->network()->start($this->jettons())->cursor;
        for ($i = 0; $i < 19; $i++) {
            $this->ton->swell($this->ton->usdt('7'), 1_100_000);
        }
        [$between, $at] = [$this->ton->usdt('9'), now()->getTimestamp()];
        for ($i = 0; $i < 2; $i++) {
            $this->ton->swell($this->ton->usdt('7'), 1_100_000);
        }
        $this->later(5);
        $reading = $this->read($this->jettons(), $cursor);
        self::assertSame([[], $cursor, null], [$reading->transfers, $reading->cursor, $reading->upTo]);

        $after = $this->ton->usdt('8');
        $reading = $this->read($this->jettons(), $cursor);
        self::assertSame([$after], array_column($reading->transfers, 'transaction'));
        self::assertNotNull($reading->upTo);
        self::assertGreaterThan($at, $reading->gapUntil);
        self::assertSame([$between], array_column($this->network()->find($this->jettons(), $between)->transfers, 'transaction'), 'its own hash still leads to it');
    }

    /**
     * Without a key, a call a second, a row of them costs less than the time there is: a read's minute, and the 45 seconds
     * a hash is looked for. Any number of them: a reading or a hash refused for want of time would be so at every ask.
     */
    public function testARowOfTransactionsTooLargeIsReadPastInTheTimeThereIsWithoutAKey(): void
    {
        foreach ([1, 16, 17, 300] as $many) {
            $this->ton->usdt('5');
            $cursor = $this->network()->start($this->jettons())->cursor;
            for ($i = 0; $i < $many; $i++) {
                $this->ton->swell($this->ton->usdt('7'), 1_100_000);
            }
            $id = $this->ton->usdt('8');
            $this->later(20);
            foreach (['read' => 60, 'find' => 45] as $what => $seconds) {
                $sleeper = new RecordingSleeper();
                $network = new TonNetwork('', new Client(['handler' => $this->ton]), $sleeper, new NullLogger());
                $transfers = $what === 'read'
                    ? $network->read($this->jettons(), $cursor, ReadTime::of($seconds))->transfers
                    : $network->find($this->jettons(), $this->ton->senders($id))->transfers;
                self::assertSame([$id], array_column($transfers, 'transaction'), "{$many}, {$what}");
                self::assertLessThan($seconds * 1_000_000, array_sum($sleeper->microseconds), "{$many}, {$what}");
            }
            $this->later(TonNetwork::SLOW_TRACE_SECONDS);
        }
    }

    /**
     * Nor do any number of them in a row, the newest of the wallet, stop an opening or the reading: an address is shown all
     * the same, and what comes after them is found as soon as it is there.
     */
    public function testAnyNumberOfTransactionsTooLargeInARowStopNeitherAnOpeningNorTheReading(): void
    {
        foreach (['USDT' => $this->usdt, 'TON' => $this->gram()] as $coin => $method) {
            $send = $coin === 'USDT' ? $this->ton->usdt(...) : $this->ton->gram(...);
            $send('5');
            foreach ([6, 40] as $many) {
                $before = $this->opened('1000000', $method);
                $id = $this->ton->pay($before);
                for ($i = 0; $i < $many; $i++) {
                    $this->ton->swell($send('7'), 1_100_000);
                }
                $this->later(20);
                self::assertSame(CheckoutOutcome::Link, $this->topUp('2000000', $method)->outcome, "{$many} of {$coin}");
                $this->ton->calls = [];
                $this->network()->start($coin === 'USDT' ? $this->jettons() : new Wallet(Currency::TON, FakeToncenter::WALLET, FakeToncenter::WALLET));
                self::assertLessThanOrEqual($many === 6 ? 8 : 14, count($this->ton->calls), 'looked past at steps that grow');
                self::assertSame([OnlineState::Paid, $id], [$this->check($before), $before->refresh()->reference]);

                $after = $this->opened('3000000', $method);
                $first = $send('8');
                $this->ton->pay($after);
                $this->later(20);
                self::assertSame(OnlineState::Paid, $this->check($after));
                self::assertSame(1, $this->db()->table('chain_transfers')->where('transaction', $first)->count(), 'the first that can be read after them');
                self::assertGreaterThanOrEqual(now()->getTimestamp() - 60, (int) ChainWallet::query()->where('coin', $coin)->sole()->gap_until?->getTimestamp());
                $this->later(TonNetwork::SLOW_TRACE_SECONDS);
            }
        }

        // A wallet watched for the first time while its newest are too large begins before them.
        $wallet = new Wallet(Currency::TON, FakeToncenter::OTHER_WALLET, FakeToncenter::OTHER_WALLET);
        $this->ton->gram('1', to: FakeToncenter::OTHER_WALLET);
        for ($i = 0; $i < 6; $i++) {
            $this->ton->swell($this->ton->gram('7', to: FakeToncenter::OTHER_WALLET), 1_100_000);
        }
        $cursor = $this->network()->start($wallet)->cursor;
        $later = $this->ton->gram('9', to: FakeToncenter::OTHER_WALLET);
        self::assertContains($later, array_column($this->read($wallet, $cursor)->transfers, 'transaction'));
    }

    /** What a read gave is kept when a page after it fails, and the next goes on from there. */
    public function testWhatWasReadIsKeptWhateverStopsTheReadingAfterIt(): void
    {
        $wallet = new Wallet(Currency::TON, FakeToncenter::WALLET, FakeToncenter::WALLET);
        $cursor = $this->network()->start($wallet)->cursor;
        for ($i = 1; $i <= 101; $i++) {
            $this->ton->gram((string) $i);
        }
        // The second page is refused, out of reach, or a list of nothing the shop knows.
        foreach ([new Response(500, [], '{"error":"busy"}'), null, new Response(200, [], '{"transactions":[{"account":"another"}]}')] as $n => $answer) {
            $reading = $this->network(second: $answer)->read($wallet, $cursor, ReadTime::of(60));
            self::assertSame([100, null, null], [count($reading->transfers), $reading->upTo, $reading->gapUntil], "answer {$n}");
            self::assertSame(1, count($this->read($wallet, $reading->cursor)->transfers));
        }
    }

    /** No call of a read begins once its time is over, those that look past transactions too large among them. */
    public function testAReadOutOfTimeLooksPastNoMore(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->ton->swell($this->ton->usdt('7'), 1_100_000);
        }
        $this->ton->usdt('8');
        $time = ReadTime::of(1);
        $late = 0;
        $network = $this->networkOver(function (RequestInterface $request, array $options) use ($time, &$late): PromiseInterface {
            $late += $time->isOver() ? 1 : 0;
            parse_str($request->getUri()->getQuery(), $query);
            if (isset($query['offset'])) {
                while (!$time->isOver()) {
                    usleep(10_000);
                }
            }

            return ($this->ton)($request, $options);
        });
        $this->assertUnread(fn(): Reading => $network->read($this->jettons(), '0', $time), 'was not read on');
        self::assertSame(0, $late);
    }

    /** Held for a stranger's transfer, a payment is settled by nobody but support: what comes of its own is told, once. */
    public function testMoneyThatComesForAHeldPaymentIsToldAndSettlesNothing(): void
    {
        $payment = $this->opened('1000000');
        $stray = $this->ton->usdt('9000000');
        $this->later(20);
        try {
            $this->give($payment, $stray);
            self::fail('settled by another sum');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
        $id = $this->ton->pay($payment);
        $this->later(900);
        $gateway = $this->service(GatewayRegistry::class)->forPayment($payment->refresh());
        self::assertInstanceOf(ChainGateway::class, $gateway);
        self::assertSame([$payment->id], $gateway->arrived());
        self::assertSame([$id], array_column($gateway->cameFor($payment), 'transaction'));
        self::assertSame([[], []], [$gateway->cameFor($payment), $gateway->arrived()]);

        try {
            $this->check($payment);
            self::fail('a held payment was asked about');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
        self::assertSame([PaymentStatus::Pending, '0.00', 0], [$payment->refresh()->status, $this->customer->balance(), $this->db()->table('chain_transfers')->whereNotNull('payment_id')->count()]);
    }

    /** Hashes of others' are answered for good once their traces had their time, and cost an ask nothing after. */
    public function testHashesOfOthersAreAskedAboutNoMoreOnceTheyAreAnswered(): void
    {
        $payment = $this->opened('1000000');
        foreach (range(1, 5) as $n) {
            $this->give($payment, $this->ton->senders($this->ton->usdt((string) $n, to: FakeToncenter::OTHER_WALLET)));
        }
        $this->later(TonNetwork::SLOW_TRACE_SECONDS + 60);
        self::assertSame(OnlineState::Waiting, $this->check($payment));
        self::assertNotSame([], $this->ton->asked('/transactions', 'hash'));

        $this->later(20);
        $this->ton->calls = [];
        self::assertSame(OnlineState::Waiting, $this->check($payment));
        self::assertSame([[], 2], [$this->ton->asked('/transactions', 'hash'), count($this->ton->calls)], 'the clock and the list alone');
    }

    /** One transaction the shop does not understand is stepped past alike, or many: those are said as an error. */
    public function testATransactionNotUnderstoodIsReadPastAndToldAsAGapHoweverManyAre(): void
    {
        [$first, $odd, $last] = [$this->ton->usdt('1'), $this->ton->usdt('2'), $this->ton->usdt('3')];
        $this->ton->garble($odd);
        $reading = $this->read($this->jettons(), '0');
        self::assertSame([[$first, $last], now()->getTimestamp(), now()->getTimestamp() + 1], [array_column($reading->transfers, 'transaction'), $reading->upTo, $reading->gapUntil]);

        $this->ton->garble($first);
        $this->ton->garble($last);
        $logs = $this->logs();
        self::assertSame(now()->getTimestamp() + 1, $this->read($this->jettons(), '0')->gapUntil, 'a few, and no other');
        for ($i = 0; $i < 7; $i++) {
            $this->ton->garble($this->ton->usdt('4'));
        }
        $network = new TonNetwork(FakeToncenter::KEY, $this->service(ClientInterface::class), $this->service(Sleeper::class), $this->service(LoggerInterface::class));
        $reading = $network->read($this->jettons(), '0', ReadTime::of(60));
        self::assertSame([[], now()->getTimestamp(), now()->getTimestamp() + 1], [$reading->transfers, $reading->upTo, $reading->gapUntil]);
        self::assertTrue($logs->hasErrorThatContains('toncenter\'s answers may have changed'));
        self::assertSame(1, count(array_filter($logs->getRecords(), static fn($record): bool => $record->level === Level::Error)));
        $logs->clear();
        $this->ton->usdt('5');
        self::assertCount(1, $network->read($this->jettons(), $reading->cursor, ReadTime::of(60))->transfers);
        self::assertSame([], $logs->getRecords(), 'read past, they are told of once');
    }

    /** One not final may be replaced by another: nothing would follow it, and the wallet could never be read on. */
    public function testAWalletIsNotWatchedFromATransactionThatIsNotFinal(): void
    {
        $newest = $this->ton->usdt('5');
        $this->ton->pend($newest);
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('1000000')->outcome);
        self::assertSame(0, ChainWallet::query()->count());

        $this->ton->finish($newest);
        self::assertSame(CheckoutOutcome::Link, $this->topUp('1000000')->outcome);
    }

    /** Written on a Persian keyboard, or copied with the marks of the text around it. */
    public function testAMemoIsReadAsTypedDigitsAre(): void
    {
        foreach ([$this->usdt, $this->gram()] as $method) {
            $send = $method === $this->usdt ? $this->ton->usdt(...) : $this->ton->gram(...);
            foreach ([Persian::digits(...), static fn(string $memo): string => " \u{200F}\u{2068}{$memo}\u{2069}\n"] as $typed) {
                $payment = $this->opened('1000000', $method);
                $send((string) ((int) $payment->invoice['units'] + 77), $typed((string) $payment->invoice['memo']));
                $this->later(20);
                self::assertSame(OnlineState::Paid, $this->check($payment));
            }
            $payment = $this->opened('1000000', $method);
            $send((string) ((int) $payment->invoice['units'] + 77), "سفارش {$payment->invoice['memo']}");
            $this->later(20);
            self::assertSame(OnlineState::Waiting, $this->check($payment), 'other words are another memo');
        }
    }

    /** An opening needs the network's clock, and USDT the account it is kept at: an answer that gives neither opens nothing. */
    public function testAnAnswerWithoutTheClockOrTheAccountOpensNothing(): void
    {
        $cell = static fn(string $bag): array => ['exit_code' => 0, 'stack' => [['type' => 'cell', 'value' => $bag]]];
        $kept = TonCell::ofAddress(FakeToncenter::jettonWallet(FakeToncenter::WALLET));
        $answers = [
            ['/masterchainInfo', 200, []],
            ['/masterchainInfo', 200, ['last' => ['seqno' => 115019703]]],
            ['/masterchainInfo', 200, ['last' => ['gen_utime' => 'now']]],
            ['/masterchainInfo', 500, ['last' => ['gen_utime' => (string) now()->getTimestamp()]]],
            ['/runGetMethod', 200, ['exit_code' => 11] + $cell($kept)],
            ['/runGetMethod', 200, ['stack' => $cell($kept)['stack']]],
            ['/runGetMethod', 500, $cell($kept)],
            ['/runGetMethod', 200, ['exit_code' => 0, 'stack' => []]],
            ['/runGetMethod', 200, $cell('te6cck')],
            // A cell of an address that is none: its two bits say so.
            ['/runGetMethod', 200, $cell(base64_encode("\xB5\xEE\x9C\x72\x01\x01\x01\x01\x00\x03\x00\x00\x01\x20"))],
        ];
        foreach ($answers as $n => [$path, $status, $answer]) {
            $this->answerLost($path, new Response($status, [], (string) json_encode($answer)));
            self::assertSame(CheckoutOutcome::Refused, $this->topUp('1000000')->outcome, "answer {$n}");
            self::assertSame(0, ChainWallet::query()->count(), "answer {$n}");
        }
        self::assertSame(CheckoutOutcome::Link, $this->topUp('1000000')->outcome);
    }

    /** Each transaction names the one before it: one the list passed over is told, and what is after it is not read as all there was. */
    public function testAListThatPassesATransactionOverIsNotReadPastIt(): void
    {
        $payment = $this->opened('1000000');
        $id = $this->ton->pay($payment);
        $this->ton->lose($id);
        $this->ton->usdt('5');
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES + 1) * 60);
        $this->assertAskedAgain($payment, 'says it follows');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->ton->lose($id, false);
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /** Cut in the middle, what came before the gap is kept and read on from. */
    public function testAGapFurtherOnCutsTheReadingThere(): void
    {
        $wallet = new Wallet(Currency::TON, FakeToncenter::WALLET, FakeToncenter::WALLET);
        $first = $this->ton->gram('1');
        $lost = $this->ton->gram('2');
        $this->ton->gram('3');
        $this->ton->lose($lost);

        $reading = $this->read($wallet, '0');
        self::assertSame([[$first], null], [array_column($reading->transfers, 'transaction'), $reading->upTo]);
        $this->ton->lose($lost, false);
        $reading = $this->read($wallet, $reading->cursor);
        self::assertSame([['2', '3'], now()->getTimestamp()], [array_column($reading->transfers, 'units'), $reading->upTo]);
        self::assertSame([], $this->read($wallet, $reading->cursor)->transfers);
    }

    public function testALongListIsReadPageByPage(): void
    {
        $wallet = new Wallet(Currency::TON, FakeToncenter::WALLET, FakeToncenter::WALLET);
        for ($i = 1; $i <= 101; $i++) {
            $this->ton->gram((string) $i);
        }
        $reading = $this->read($wallet, '0');

        self::assertSame([101, now()->getTimestamp(), 2], [count($reading->transfers), $reading->upTo, count($this->ton->asked('/transactions', 'start_lt'))]);

        // Out of time, it is cut where it stands, and the next goes on.
        $cut = $this->network()->read($wallet, '0', ReadTime::of(0));
        self::assertSame([100, null], [count($cut->transfers), $cut->upTo]);
        self::assertSame(1, count($this->read($wallet, $cut->cursor)->transfers));
    }

    public function testAPageLongOverIsClosedOnlyOnceTheWalletIsRead(): void
    {
        $payment = $this->opened('1000000');
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES + 2) * 60);
        $this->ton->down();
        $this->assertAskedAgain($payment, 'out of reach');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->ton->down(false);
        self::assertSame(OnlineState::Closed, $this->check($payment));

        // Money that comes later still is the customer's.
        $this->ton->pay($payment);
        $this->later(20);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame('1000000.00', $this->customer->balance());
    }

    public function testAWrongKeyOpensNothingAndSaysSo(): void
    {
        $logs = $this->logs();
        $wrong = $this->tonChainMethod('کلید اشتباه', key: 'aaaaaaaa-bbbb');

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('1000000', $wrong)->outcome);
        self::assertTrue($logs->hasWarningThatContains('(HTTP 401): API key does not exist — the toncenter API key is wrong'));
        self::assertSame([0, 0], [ChainWallet::query()->count(), $this->db()->table('chain_asks')->count()]);
    }

    /** Without a key toncenter takes a call a second: the shop waits between two of its own. */
    public function testWithoutAKeyTheCallsArePaced(): void
    {
        $sleeper = new class implements Sleeper {
            public int $waited = 0;

            public function sleep(int $seconds): void
            {
                throw new \LogicException('Waits in microseconds.');
            }

            public function usleep(int $microseconds): void
            {
                $this->waited++;
            }
        };
        $network = new TonNetwork('', $this->service(ClientInterface::class), $sleeper, new NullLogger());
        $wallet = new Wallet(Currency::TON, FakeToncenter::WALLET, FakeToncenter::WALLET);
        $network->start($wallet);

        self::assertGreaterThanOrEqual(1, $sleeper->waited);
        self::assertSame(['', ''], array_column($this->ton->calls, 'key'));

        // Another process called in the same second: refused as one too many, a call is made again — once in all.
        $this->answerLost('/masterchainInfo', new Response(429, [], '{"ok":false,"result":"Ratelimit exceed","code":429}'));
        [$asked, $waited] = [count($this->ton->calls), $sleeper->waited];
        self::assertSame(now()->getTimestamp(), $network->start($wallet)->at);
        self::assertSame([$waited + 3], [$sleeper->waited]);
        $this->answerLost('/masterchainInfo', new Response(429, [], '{"ok":false,"result":"Ratelimit exceed","code":429}'));
        $this->assertUnread(static fn(): Reading => $network->read($wallet, '0', ReadTime::of(60)), 'too many requests just now');
        self::assertGreaterThan($asked, count($this->ton->calls));
    }

    /** A network that answers nothing holds a customer's tap for some seconds, whatever the shop's own limit is set to. */
    public function testNoCallWaitsLong(): void
    {
        $limits = [];
        $network = $this->networkOver(function (RequestInterface $request, array $options) use (&$limits): PromiseInterface {
            $limits[$request->getUri()->getPath()] = [$options['timeout'] ?? null, $options['connect_timeout'] ?? null];

            return ($this->ton)($request, $options);
        });
        $network->account(Currency::USDT, FakeToncenter::WALLET);
        $network->read($this->jettons(), $network->start($this->jettons())->cursor, ReadTime::of(60));
        $network->find($this->jettons(), str_repeat('a', 64));

        self::assertSame(array_fill_keys(['/api/v3/runGetMethod', '/api/v3/transactions', '/api/v3/masterchainInfo', '/api/v3/traces'], [15, 5]), $limits);
    }

    private function gram(): PaymentMethod
    {
        return $this->tonChainMethod('گرام', coin: 'TON', rate: '200000');
    }

    /** toncenter, the second page of its list answered by `$second` instead: null for out of reach. */
    private function network(Response|null|false $second = false): TonNetwork
    {
        if ($second === false) {
            return $this->networkOver($this->ton);
        }
        $pages = 0;

        return $this->networkOver(function (RequestInterface $request, array $options) use ($second, &$pages): PromiseInterface {
            if (!str_contains($request->getUri()->getQuery(), 'start_lt') || ++$pages !== 2) {
                return ($this->ton)($request, $options);
            }

            return $second === null ? new RejectedPromise(new ConnectException('no answer', $request)) : new FulfilledPromise($second);
        });
    }

    private function networkOver(callable $answers): TonNetwork
    {
        return new TonNetwork(FakeToncenter::KEY, new Client(['handler' => $answers]), $this->service(Sleeper::class), new NullLogger());
    }

    private function read(Wallet $wallet, string $cursor): Reading
    {
        return $this->network()->read($wallet, $cursor, ReadTime::of(60));
    }

    /** The owner's wallet for USDT, read at its own jetton wallet. */
    private function jettons(): Wallet
    {
        return new Wallet(Currency::USDT, FakeToncenter::WALLET, FakeToncenter::jettonWallet(FakeToncenter::WALLET));
    }

    /** @param \Closure(): (Look|Reading) $question */
    private function assertUnread(\Closure $question, string $said): void
    {
        try {
            $question();
            self::fail('taken for an answer');
        } catch (GatewayUnavailableException $e) {
            self::assertStringContainsString($said, $e->detail);
        }
    }

    private function later(int $seconds): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
    }

    private function check(Payment $payment): OnlineState
    {
        return $this->service(OnlinePayments::class)->check($payment);
    }

    /** The payer gives `$pasted` as the hash of their transfer. */
    private function give(Payment $payment, string $pasted): OnlineState
    {
        $gateway = $this->service(GatewayRegistry::class)->forPayment($payment);
        self::assertInstanceOf(ChainGateway::class, $gateway);
        $word = $gateway->typed($payment, $pasted);
        self::assertNotNull($word);

        return $this->service(OnlinePayments::class)->heardReturn($payment, $word);
    }

    private function assertAskedAgain(Payment $payment, string $said): void
    {
        try {
            $this->check($payment);
            self::fail('taken for an answer');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held, $e->detail);
            self::assertStringContainsString($said, $e->detail);
        }
    }

    private function opened(string $toman, ?PaymentMethod $method = null): Payment
    {
        return $this->topUp($toman, $method)->payment()->refresh();
    }

    private function topUp(string $toman, ?PaymentMethod $method = null): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method ?? $this->usdt, OrderType::WalletTopUp, $toman, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $toman, $key));
    }
}
