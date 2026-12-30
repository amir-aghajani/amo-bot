<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Drivers\Chain\Bsc\BscNetwork;
use App\Modules\Payments\Drivers\Chain\ChainGateway;
use App\Modules\Payments\Drivers\Chain\Models\ChainWallet;
use App\Modules\Payments\Drivers\Chain\Reading;
use App\Modules\Payments\Drivers\Chain\ReadTime;
use App\Modules\Payments\Drivers\Chain\Units;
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
use Brick\Math\BigInteger;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Tests\DatabaseTestCase;
use Tests\Support\FakeBscNodes;

/**
 * USDT sent straight to the owner's wallet on BNB Smart Chain: a wallet's transfers are listed by one operator's node and
 * each is borne out by another's before it pays, by a node of the owner's own only when no other answers; only what the
 * chain will not undo counts. A node that refuses, lags, stands still, runs ahead or answers of another chain is never
 * "nothing was paid", worthless transfers written to the wallet by the thousand stop nothing, and a time the nodes no
 * longer list is told as one. What every chain's payments do alike is ChainGatewayTest's and TronChainPaymentsTest's; whose
 * a node of one's own is, BscOwnNodeTest's.
 */
final class BscChainPaymentsTest extends DatabaseTestCase
{
    /** A cent of USDT, in base units. */
    private const CENT = '10000000000000000';

    private User $customer;
    private PaymentMethod $method;
    private FakeBscNodes $bsc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->bsc = $this->outgoingFake(FakeBscNodes::class);
        $this->customer = $this->customer();
        $this->method = $this->bscChainMethod(node: '');
    }

    public function testACheckoutShowsTheWalletAndAnAmountOfItsOwn(): void
    {
        $result = $this->topUp('1000000');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $coin = $result->payLink()->coin;
        self::assertInstanceOf(CoinTransfer::class, $coin);
        self::assertSame([Currency::USDT, 'BNB Smart Chain (BEP20)', FakeBscNodes::WALLET, null, null], [$coin->coin, $coin->network, $coin->address, $coin->memo, $coin->uri]);
        self::assertMatchesRegularExpression('/\A10\.00(?!00)\d{1,2}\z/', $coin->amount);
        self::assertSame(Units::of($coin->amount, 18), $result->payment()->refresh()->invoice['units'] ?? null, 'past PHP\'s integers, to the unit');

        // The logs its reads will ask for were asked for: a node that lists none shows no address.
        self::assertSame([FakeBscNodes::LISTING], $this->bsc->hosts());
        self::assertSame(['eth_getBlockByNumber', 'eth_getLogs'], array_column($this->bsc->calls, 'method'));
        $final = FakeBscNodes::blockAt(now()->getTimestamp()) - FakeBscNodes::FINALITY;
        self::assertSame([[[
            'address' => BscNetwork::USDT,
            'fromBlock' => '0x' . dechex($final - 3999),
            'toBlock' => '0x' . dechex($final),
            'topics' => ['0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef', null, '0x000000000000000000000000' . substr(FakeBscNodes::WALLET, 2)],
        ]]], $this->bsc->asked('eth_getLogs'));
        self::assertSame((string) ($final - 1300), ChainWallet::query()->sole()->cursor, 'read from ten minutes before');
    }

    public function testATransferOfTheExactAmountSettlesItsPaymentOnceAnotherOperatorBearsItOut(): void
    {
        $payment = $this->opened('1000000');
        $other = $this->opened('2000000');
        self::assertSame(OnlineState::Waiting, $this->check($payment));
        self::assertSame([], $this->bsc->asked('eth_getTransactionReceipt'));

        $this->later(30);
        $hash = $this->bsc->pay($payment);
        self::assertSame([OnlineState::Waiting, OnlineState::Paid], [$this->check($other), $this->check($payment)]);
        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, $hash, OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status]);
        self::assertSame([[$hash]], $this->bsc->asked('eth_getTransactionReceipt', FakeBscNodes::DECIDING));
        self::assertSame([], $this->bsc->asked('eth_getTransactionReceipt', FakeBscNodes::LISTING), 'not by the one that listed it');

        [$one, $two] = [$payment, Payment::query()->with('method')->findOrFail($payment->id)];
        self::assertSame([OnlineState::Paid, OnlineState::Paid], [$this->check($one), $this->check($two)]);
        self::assertSame('1000000.00', $this->customer->balance());
    }

    /** A token of the same name, a failed transfer, one of nothing, one to another wallet or made before, one unit off. */
    public function testNothingElseSettlesAPayment(): void
    {
        $payment = $this->opened('1000000');
        $units = $this->units($payment);
        $nothing = [
            'a token of the same name' => $this->bsc->transfer($units, contract: '0x' . str_repeat('c', 40)),
            'a failed one' => $this->bsc->transfer($units, failed: true),
            'to another wallet' => $this->bsc->transfer($units, FakeBscNodes::OTHER_WALLET),
            'made before' => $this->bsc->transfer($units, ago: 180),
            'of nothing' => $this->bsc->transfer('0'),
        ];
        $this->bsc->transfer(substr($units, 0, -1) . '1');

        self::assertSame(OnlineState::Waiting, $this->check($payment));
        self::assertSame([PaymentStatus::Pending, '0.00'], [$payment->refresh()->status, $this->customer->balance()]);
        self::assertSame([substr($units, 0, -1) . '1'], $this->db()->table('chain_transfers')->where('units', '!=', $units)->pluck('units')->all(), 'nothing is no transfer');

        // Nor by its hash, which reads the receipt alone.
        foreach ($nothing as $what => $hash) {
            self::assertSame(OnlineState::Waiting, $this->give($payment, $hash), $what);
        }
        self::assertSame([false, '0.00'], [OnlinePayments::isHeld($payment->refresh()), $this->customer->balance()]);
    }

    public function testATransferCountsOnceItsBlockIsFinal(): void
    {
        $payment = $this->opened('1000000');
        $hash = $this->bsc->transfer($this->units($payment), final: false);
        self::assertSame(OnlineState::Waiting, $this->check($payment));
        self::assertFalse(OnlinePayments::hasMoneyIn($payment->refresh()), 'not listed yet');

        self::assertSame(OnlineState::Waiting, $this->give($payment, $hash));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()), 'named, and seen in a block that may be undone');
        $this->later(2);
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /** A public node may make a transfer up: one the next operator knows nothing of pays nothing. */
    public function testATransferOneNodeAloneTellsOfPaysNothing(): void
    {
        $payment = $this->opened('1000000');
        $this->bsc->invents[FakeBscNodes::LISTING] = $this->units($payment);

        $this->assertAskedAgain($payment, 'does not bear it out');
        self::assertCount(2, $this->bsc->asked('eth_getTransactionReceipt'), 'two nodes asked: one alone may lag');
        self::assertSame('0.00', $this->customer->balance());
    }

    public function testEachNodeOutOfReachIsPassedForTheNext(): void
    {
        $this->bsc->down = [FakeBscNodes::LISTING, FakeBscNodes::DECIDING];
        $payment = $this->opened('1000000');
        $this->bsc->pay($payment);
        $this->bsc->calls = [];
        self::assertSame(OnlineState::Paid, $this->check($payment), 'listed by a node that dates no log');
        self::assertSame([FakeBscNodes::LISTING, FakeBscNodes::LISTING_NEXT, FakeBscNodes::DECIDING, FakeBscNodes::DECIDING_NEXT], $this->bsc->hosts());

        // One of BNB Chain's own that lags: the next one is believed.
        $payment = $this->opened('2000000');
        $this->bsc->forgot[FakeBscNodes::DECIDING_NEXT] = [$this->bsc->pay($payment)];
        self::assertSame(OnlineState::Paid, $this->check($payment));

        // None that lists: not "nothing was paid", and a hash still settles.
        $payment = $this->opened('3000000');
        $this->bsc->down = [FakeBscNodes::LISTING, FakeBscNodes::LISTING_NEXT];
        $hash = $this->bsc->pay($payment);
        $this->assertAskedAgain($payment, 'bsc-rpc.publicnode.com is out of reach');
        self::assertSame(OnlineState::Paid, $this->give($payment, "https://bscscan.com/tx/{$hash}"));
    }

    /** Whatever comes in place of an answer, at each question of an ask, is no word: asked again, the payment settles once. */
    #[DataProvider('questions')]
    public function testAnAnswerThatIsNoneIsNoWord(string $method): void
    {
        $own = $this->bscChainMethod('نود خودم');
        $toman = 1_000_000;
        foreach (self::answers() as $how => $answer) {
            $payment = $this->opened((string) $toman, $own);
            $toman += 1_000_000;
            $this->bsc->pay($payment);
            // No other node takes the place of the one asked.
            $this->bsc->ownAlone();
            $this->bsc->instead = ['method' => $method, 'answer' => $answer];
            $this->assertAskedAgain($payment, message: $how);
            self::assertNull($this->bsc->instead, "{$how}: it was asked");
            self::assertSame(OnlineState::Paid, $this->check($payment), $how);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function questions(): iterable
    {
        yield 'the chain\'s id' => ['eth_chainId'];
        yield 'a block' => ['eth_getBlockByNumber'];
        yield 'the logs' => ['eth_getLogs'];
        yield 'a receipt' => ['eth_getTransactionReceipt'];
    }

    /** @return array<string, Response|null> */
    private static function answers(): array
    {
        $json = static fn(mixed $answer, int $status = 200): Response => new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($answer));
        $result = static fn(mixed $result): Response => $json(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);

        return [
            'nothing in time' => null,
            'a page' => new Response(200, ['Content-Type' => 'text/html'], '<html>403</html>'),
            'a refusal' => $json(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32005, 'message' => 'limit exceeded']]),
            'a refusal beside a result' => $json(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32000], 'result' => []]),
            'no result' => $json(['jsonrpc' => '2.0', 'id' => 1]),
            'another question\'s answer' => $json(['jsonrpc' => '2.0', 'id' => 2, 'result' => []]),
            'a server\'s error' => $json(['jsonrpc' => '2.0', 'id' => 1, 'result' => []], 502),
            'an object that is none' => $result(['ok' => true]),
            'a list that is none' => $result(['0x38']),
            'a word' => $result('ok'),
        ];
    }

    /** A receipt, or a log, that says too little is not read as "it paid nothing". */
    public function testWhatSaysTooLittleIsNotRead(): void
    {
        $payment = $this->opened('1000000');
        $hash = $this->bsc->pay($payment);
        $block = '0x' . dechex(FakeBscNodes::blockAt(now()->getTimestamp()) - FakeBscNodes::FINALITY);
        $log = [
            'address' => BscNetwork::USDT,
            'topics' => ['0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef', '0x' . str_repeat('0', 64), '0x000000000000000000000000' . substr(FakeBscNodes::WALLET, 2)],
            'data' => '0x' . str_repeat('1', 64),
            'blockNumber' => $block,
            'transactionHash' => $hash,
        ];
        $this->bsc->down = [FakeBscNodes::LISTING_NEXT, FakeBscNodes::DECIDING_NEXT, 'bsc-dataseed.defibit.io', 'bsc-dataseed.ninicoin.io'];
        $receipt = ['transactionHash' => $hash, 'blockNumber' => $block, 'blockHash' => '0x' . str_repeat('a', 64), 'status' => '0x1', 'logs' => [$log]];
        foreach ([
            ['eth_getLogs', [['data' => '0x'] + $log], 'without its amount'],
            ['eth_getLogs', [['topics' => [$log['topics'][0], null, $log['topics'][2]]] + $log], 'without its sender'],
            ['eth_getLogs', [['transactionHash' => null] + $log], 'without its transaction'],
            ['eth_getLogs', [['blockNumber' => '0x1'] + $log], 'of a block not asked for'],
            ['eth_getLogs', ['log'], 'a log that is none'],
            ['eth_getTransactionReceipt', ['transactionHash' => '0x' . str_repeat('b', 64)] + $receipt, 'no receipt of transaction'],
            ['eth_getTransactionReceipt', ['blockNumber' => null] + $receipt, 'no receipt of transaction'],
            ['eth_getTransactionReceipt', ['status' => null] + $receipt, 'no word of whether'],
            ['eth_getTransactionReceipt', ['logs' => null] + $receipt, 'no list of logs'],
            ['eth_getTransactionReceipt', $receipt, 'is of another block'],
        ] as [$method, $result, $said]) {
            $this->bsc->instead = ['method' => $method, 'answer' => new Response(200, [], (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]))];
            $this->assertAskedAgain($payment, $said);
            // Past the rest a wallet that failed twice is given.
            $this->later(31);
        }
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /** The nodes keep the last hour or so: read in parts to its start, and what came before is told as a gap, for a hash to fill. */
    public function testAStopIsReadBackAnHourAndWhatIsOlderIsNotNothing(): void
    {
        $payment = $this->opened('1000000');
        $this->bsc->pay($payment);
        $this->later(3000);
        $this->bsc->calls = [];
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertCount(2, $this->bsc->asked('eth_getLogs'), '6,667 blocks and the overlap, 4,000 a call');

        $payment = $this->opened('2000000');
        $hash = $this->bsc->pay($payment);
        $this->later(4 * 3600);
        $this->bsc->calls = [];
        $this->assertAskedAgain($payment, 'may be missing');
        self::assertCount(3, $this->bsc->asked('eth_getLogs'));
        $wallet = ChainWallet::query()->sole();
        $final = FakeBscNodes::blockAt(now()->getTimestamp()) - FakeBscNodes::FINALITY;
        self::assertSame([(string) ($final + 1 - 200), true], [$wallet->cursor, $wallet->gap_until !== null && abs(now()->getTimestamp() - 4275 - $wallet->gap_until->getTimestamp()) < 5]);

        $after = $this->opened('3000000');
        self::assertSame(OnlineState::Waiting, $this->check($after), 'one opened since is not touched');
        self::assertSame(OnlineState::Paid, $this->give($payment, $hash), 'a receipt is there however old');
    }

    public function testAReadBeginsALittleBeforeTheLastOnesEndAndNeverGoesBack(): void
    {
        $payment = $this->opened('1000000');
        $cursor = (int) ChainWallet::query()->sole()->cursor;
        $this->later(60);
        $this->bsc->calls = [];
        $this->check($payment);
        self::assertSame('0x' . dechex($cursor), $this->bsc->asked('eth_getLogs')[0][0]['fromBlock'] ?? null);

        // Another node, some blocks behind: what it lists counts, and the cursor stays.
        $kept = ChainWallet::query()->sole();
        $this->bsc->late[FakeBscNodes::LISTING] = 100;
        $this->later(11);
        self::assertSame(OnlineState::Waiting, $this->check($payment));
        $wallet = ChainWallet::query()->sole();
        self::assertSame([$kept->cursor, $kept->read_at?->getTimestamp(), $kept->read_to?->getTimestamp()], [$wallet->cursor, $wallet->read_at?->getTimestamp(), $wallet->read_to?->getTimestamp()], 'no reading to the end: the next ask reads anew');
    }

    /** A node that stands still lists nothing new for ever: it is passed, and alone it is not "nothing was paid". */
    public function testANodeThatStandsStillIsNotBelieved(): void
    {
        $payment = $this->opened('1000000');
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES + 1) * 60);
        $this->bsc->late = [FakeBscNodes::LISTING => 3000, FakeBscNodes::LISTING_NEXT => 3000];
        $this->assertAskedAgain($payment, 'its newest finalized block is 22 minutes old');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->bsc->late = [FakeBscNodes::LISTING => 3000];
        $this->later(11);
        $this->assertAskedAgain($payment, 'may be missing');
    }

    public function testAPaymentNobodyPaidIsClosedOnceTheWalletIsReadPastItsEnd(): void
    {
        $payment = $this->opened('1000000');
        for ($minutes = 0; $minutes < ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES; $minutes += 30) {
            self::assertSame(OnlineState::Waiting, $this->check($payment));
            $this->later(1800);
        }
        // Another payment's ask read further than a node some blocks behind can say.
        $this->check($this->opened('2000000'));
        $this->bsc->late[FakeBscNodes::LISTING] = 100;
        $this->later(130);
        $this->assertAskedAgain($payment, 'is not read to payment');
        $this->bsc->late = [];
        $this->later(11);
        self::assertSame(OnlineState::Closed, $this->check($payment));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);

        // Money that comes later still is the customer's.
        $this->bsc->pay($payment);
        $this->later(20);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame('1000000.00', $this->customer->balance());
    }

    /** An exchange took its fee off the amount: the hash holds the payment for support, saying both sums whole. */
    public function testAHashOfAnotherAmountHoldsThePaymentForSupport(): void
    {
        $payment = $this->opened('1000000');
        $less = (string) BigInteger::of($this->units($payment))->minus(self::CENT);
        $hash = $this->bsc->transfer($less);
        self::assertSame(OnlineState::Waiting, $this->check($payment), 'found, and no payment\'s: said nowhere until somebody names it');
        try {
            $this->give($payment, $hash);
            self::fail('settled for less');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString("transaction {$hash} brought " . Units::written($less, 18) . ' USDT', $e->detail);
        }
        self::assertSame([true, '0.00'], [OnlinePayments::isHeld($payment->refresh()), $this->customer->balance()]);
    }

    /** Several sums of one transaction are several credits, two alike among them. */
    public function testEachSumOfABatchPaysItsOwnPayment(): void
    {
        [$one, $two] = [$this->opened('1000000'), $this->opened('2000000')];
        $hash = $this->bsc->batch([$this->units($one), $this->units($two), $this->units($one)]);

        self::assertSame([OnlineState::Paid, OnlineState::Paid], [$this->check($one), $this->check($two)]);
        self::assertSame([$hash, $hash], [$one->refresh()->reference, $two->refresh()->reference]);
        self::assertSame(3, $this->db()->table('chain_transfers')->where('transaction', $hash)->count());
        self::assertSame('3000000.00', $this->customer->balance());
    }

    /** The owner's own node opens a payment alone, once its chain is known to be this one, and lists the wallet first. */
    public function testTheOwnersNodeListsAndBnbChainsBearsItOut(): void
    {
        $payment = $this->opened('1000000', $this->bscChainMethod('نود خودم'));
        self::assertSame(['eth_chainId', 'eth_getBlockByNumber', 'eth_getLogs'], array_column($this->bsc->calls, 'method'));
        $this->bsc->pay($payment);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame([FakeBscNodes::OWN, FakeBscNodes::DECIDING], $this->bsc->hosts());
        self::assertSame([], $this->bsc->asked('eth_getTransactionReceipt', FakeBscNodes::OWN));
    }

    public function testAPaidPaymentIsFoundByThePublicNodesWhileTheOwnersIsDown(): void
    {
        $payment = $this->opened('1000000', $this->bscChainMethod('نود خودم'));
        $this->bsc->down = [FakeBscNodes::OWN];
        $this->later(60);
        $this->bsc->pay($payment);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('2000000', $payment->method)->outcome, 'not hidden: the next opening says so');
    }

    /** What the owner's node alone tells of is borne out by it only while nobody else answers, and never unsaid. */
    public function testTheOwnersNodeBearsItsOwnListOutOnlyWhenNoOtherAnswers(): void
    {
        $logs = $this->logs();
        $alone = 'on the word of the payment method\'s own BNB Smart Chain node alone';
        $payment = $this->opened('1000000', $this->bscChainMethod('نود خودم'));
        $hash = $this->bsc->pay($payment);
        $this->bsc->ownAlone();
        $this->bsc->down = array_values(array_diff($this->bsc->down, [FakeBscNodes::DECIDING_NEXT]));
        $this->bsc->forgot[FakeBscNodes::DECIDING_NEXT] = [$hash];
        $this->assertAskedAgain($payment, 'does not bear it out');
        self::assertSame([], $this->bsc->asked('eth_getTransactionReceipt', FakeBscNodes::OWN), 'another answered: it knows of none');
        self::assertFalse($logs->hasWarningThatContains($alone));

        $this->bsc->ownAlone();
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertTrue($logs->hasWarningThatContains($alone));
        self::assertStringNotContainsString(FakeBscNodes::KEY, (string) json_encode($logs->getRecords()));
    }

    /** A node that refuses — too many requests, or a list it wants a key for — is passed for the next, listing or deciding. */
    #[DataProvider('refusals')]
    public function testANodeThatRefusesIsPassedForTheNext(int $status): void
    {
        $this->bsc->refuses = [FakeBscNodes::LISTING => $status, FakeBscNodes::DECIDING => $status];
        $payment = $this->opened('1000000');
        $this->bsc->pay($payment);
        self::assertSame(OnlineState::Paid, $this->check($payment));

        $payment = $this->opened('2000000');
        $this->bsc->refuses[FakeBscNodes::LISTING_NEXT] = $status;
        $this->assertAskedAgain($payment, "did not answer eth_getBlockByNumber (HTTP {$status})");
    }

    /** @return iterable<string, array{int}> */
    public static function refusals(): iterable
    {
        yield 'forbidden' => [403];
        yield 'too many requests' => [429];
    }

    /** A head the chain has not come to yet would carry the cursor past transfers still to be made. */
    public function testANodeAheadOfTheClockIsNotBelieved(): void
    {
        $payment = $this->opened('1000000');
        $cursor = ChainWallet::query()->sole()->cursor;
        $this->bsc->late = [FakeBscNodes::LISTING => -1_000_000, FakeBscNodes::LISTING_NEXT => -1000];
        $this->assertAskedAgain($payment, 'seconds from now');
        self::assertSame($cursor, ChainWallet::query()->sole()->cursor);
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('2000000')->outcome);

        // Nor is it one that says a transfer is final.
        $this->bsc->late = [FakeBscNodes::DECIDING => -1000];
        $this->later(31);
        $this->bsc->pay($payment);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame([], $this->bsc->asked('eth_getTransactionReceipt', FakeBscNodes::DECIDING));
        self::assertCount(1, $this->bsc->asked('eth_getTransactionReceipt', FakeBscNodes::DECIDING_NEXT));
    }

    /** A node some minutes behind still lists, but not to the end: a payment made since is not closed for want of it. */
    public function testANodeMinutesBehindClosesNothing(): void
    {
        $payment = $this->opened('1000000');
        $this->later(1800);
        $this->check($payment);
        $this->later(3000);
        $this->bsc->pay($payment);
        $this->later(660);
        $this->bsc->late = [FakeBscNodes::LISTING => 1800, FakeBscNodes::LISTING_NEXT => 1800];
        $this->assertAskedAgain($payment, 'is not read to payment');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->bsc->late = [];
        $this->later(11);
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /**
     * A node that serves another chain for one answer says a block far ahead, dated now, and lists nothing: a leap that long
     * is made on no word but of a node that says which chain it is of, and a cursor carried off all the same is brought back.
     */
    public function testACursorIsNotCarriedOffByAnotherChainsAnswerAndOneThatWasIsBroughtBack(): void
    {
        $payment = $this->opened('1000000');
        $wallet = ChainWallet::query()->sole();
        $cursor = $wallet->cursor;
        $this->bsc->chains[FakeBscNodes::LISTING] = 1;
        $this->later(3 * 3600);
        $this->assertAskedAgain($payment, 'may be missing');
        self::assertSame([1, 1], [count($this->bsc->asked('eth_chainId', FakeBscNodes::LISTING)), count($this->bsc->asked('eth_chainId', FakeBscNodes::LISTING_NEXT))]);
        self::assertCount(1, $this->bsc->asked('eth_getLogs', FakeBscNodes::LISTING), 'at the opening alone');
        self::assertNotSame([], $this->bsc->asked('eth_getLogs', FakeBscNodes::LISTING_NEXT), 'the next node is asked in its place');
        self::assertGreaterThan((int) $cursor, (int) $wallet->refresh()->cursor);

        $this->bsc->chains = [];
        $wallet->forceFill(['cursor' => '399999801'])->save();
        $next = $this->opened('2000000');
        $this->bsc->pay($next);
        $this->later(20);
        self::assertSame(OnlineState::Paid, $this->check($next));
        self::assertLessThan(399_999_801, (int) $wallet->refresh()->cursor);
        self::assertNotNull($wallet->gap_until);
    }

    /**
     * A node dates its logs as it likes: a date the chain cannot have given the block is not kept — for good, and the payment
     * closed with its money in —, but the block itself asked, and where that is dated wrong too the next node.
     */
    #[DataProvider('wrongTimes')]
    public function testATransferIsNotDatedByAFalseWord(int $ahead, int $times): void
    {
        $wrong = static fn(string $at): string => '0x' . dechex(max(0, (int) hexdec(substr($at, 2)) * $times + $ahead));
        foreach (['the logs' => false, 'the logs and their blocks' => true] as $n => $blocksToo) {
            $payment = $this->opened($blocksToo ? '2000000' : '1000000');
            $this->later(30);
            $this->bsc->lies[FakeBscNodes::LISTING] = static function (string $method, array $params, mixed $said) use ($wrong, $blocksToo): mixed {
                if ($method === 'eth_getLogs') {
                    return array_map(static fn(array $log): array => ['blockTimestamp' => $wrong($log['blockTimestamp'])] + $log, $said ?? []);
                }

                return $blocksToo && $method === 'eth_getBlockByNumber' && $params[0] !== 'finalized' ? ['timestamp' => $wrong($said['timestamp'])] + $said : $said;
            };
            $hash = $this->bsc->pay($payment);
            if ($blocksToo) {
                self::assertSame(OnlineState::Waiting, $this->check($payment), 'cut at the first such block, where the next node goes on');
            }
            self::assertSame(OnlineState::Paid, $this->check($payment), $n);
            $made = Carbon::parse($this->db()->table('chain_transfers')->where('transaction', $hash)->value('made_at'), 'UTC')->getTimestamp();
            self::assertLessThanOrEqual(2, abs(now()->getTimestamp() - $made), $n);
        }
    }

    /** @return iterable<string, array{int, int}> What is added to the true time, times what */
    public static function wrongTimes(): iterable
    {
        yield 'zero' => [0, 0];
        yield 'an hour before' => [-3600, 1];
        yield 'an hour after' => [3600, 1];
        yield 'milliseconds' => [0, 1000];
    }

    /**
     * One finalized block too far ahead, dated now and nothing listed: believed, it would have the shop read on from blocks
     * still to come, and what is paid until then would be in none of its lists, with no gap told.
     */
    #[DataProvider('leaps')]
    public function testOneFalseWordOfTheNewestBlockPassesNoTransferOver(int $blocks): void
    {
        $lie = static fn(string $method, array $params, mixed $said): mixed => match (true) {
            $method === 'eth_getLogs' => [],
            $method === 'eth_getBlockByNumber' && $params[0] === 'finalized' => ['number' => '0x' . dechex(hexdec(substr($said['number'], 2)) + $blocks)] + $said,
            default => $said,
        };
        // As the wallet is first watched, then as it is read.
        $this->bsc->lies[FakeBscNodes::LISTING] = $lie;
        $first = $this->opened('1000000');
        $this->bsc->lies = [];
        $this->later(20);
        $this->bsc->pay($first);
        $this->later(400);
        self::assertSame(OnlineState::Paid, $this->check($first), 'though the chain may have passed that block since');

        foreach ([30, 300] as $seconds) {
            $payment = $this->opened((string) ($seconds * 100_000));
            $this->later($seconds);
            $this->bsc->lies[FakeBscNodes::LISTING] = $lie;
            self::assertSame(OnlineState::Waiting, $this->check($payment));
            $this->bsc->lies = [];
            $this->later(5);
            $this->bsc->pay($payment);
            $this->later(60);
            self::assertSame(OnlineState::Paid, $this->check($payment), "{$seconds} seconds after the last read");
        }
    }

    /** @return iterable<string, array{int}> */
    public static function leaps(): iterable
    {
        yield 'a minute ahead' => [150];
        yield 'some minutes' => [700];
        yield 'an hour' => [9_000];
        yield 'another chain\'s' => [300_000_000];
    }

    /** Blocks no longer listed are a gap up to their time, and that is no node's to put years on: nothing would close again. */
    #[DataProvider('wrongTimes')]
    public function testAGapIsNotDatedByAFalseWord(int $ahead, int $times): void
    {
        $payment = $this->opened('1000000');
        $this->later(3 * 3600);
        $this->bsc->lies[FakeBscNodes::LISTING] = static fn(string $method, array $params, mixed $said): mixed => $method === 'eth_getBlockByNumber' && $params[0] !== 'finalized'
            ? ['timestamp' => '0x' . dechex(max(0, (int) hexdec(substr($said['timestamp'], 2)) * $times + 2 * $ahead))] + $said
            : $said;
        $this->assertAskedAgain($payment, 'may be missing');
        self::assertLessThan(5, abs(now()->getTimestamp() - 4275 - (int) ChainWallet::query()->sole()->gap_until?->getTimestamp()));

        $next = $this->opened('2000000');
        foreach ([OnlineState::Waiting, OnlineState::Waiting, OnlineState::Waiting, OnlineState::Closed] as $state) {
            $this->later(1500);
            self::assertSame($state, $this->check($next));
        }
    }

    /**
     * Read a minute after the last read, a wallet costs what it did: the node that lists it alone. Longer after it one of
     * BNB Chain's own says how far the chain is, once; and with none of them there a node of the owner's own is believed, a
     * public one is not.
     */
    public function testANewestBlockFarFromTheLastReadTakesASecondWord(): void
    {
        $own = $this->bscChainMethod('نود خودم');
        $payment = $this->opened('1000000');
        $this->later(20);
        $this->check($payment);
        self::assertCount(1, $this->bsc->asked('eth_getBlockByNumber', FakeBscNodes::DECIDING), 'the first read of a wallet');
        foreach ([60 => 0, 600 => 1] as $seconds => $words) {
            $this->later($seconds);
            $this->bsc->calls = [];
            self::assertSame(OnlineState::Waiting, $this->check($payment));
            self::assertCount($words, $this->bsc->asked('eth_getBlockByNumber', FakeBscNodes::DECIDING), "{$seconds} seconds");
            self::assertCount(3 + $words - 1, $this->bsc->calls);
        }

        $cursor = ChainWallet::query()->sole()->cursor;
        $this->bsc->ownAlone();
        $this->bsc->down = array_values(array_diff($this->bsc->down, [FakeBscNodes::LISTING]));
        $this->later(600);
        $this->assertAskedAgain($payment, 'bsc-dataseed.ninicoin.io is out of reach');
        self::assertSame($cursor, ChainWallet::query()->sole()->cursor);

        $this->bsc->ownAlone();
        $this->later(60);
        $mine = $this->opened('2000000', $own);
        $this->bsc->pay($mine);
        self::assertSame(OnlineState::Paid, $this->check($mine));
    }

    /**
     * One of BNB Chain's nodes that is some minutes behind keeps nobody waiting for as long: the next one is asked too. With
     * all of them behind, the wallet is read as far as they bear it out, and nothing is said of what came since.
     */
    public function testOneOfBnbChainsNodesSomeMinutesBehindHoldsNoPaymentUp(): void
    {
        $deciding = array_map(static fn(string $url): string => (string) parse_url($url, PHP_URL_HOST), BscNetwork::DECIDING);
        $payment = $this->opened('1000000');
        $this->check($payment);
        foreach ([150 => 1, 700 => 2, 1500 => 2] as $late => $asked) {
            $this->bsc->late = [FakeBscNodes::DECIDING => $late];
            $this->later(600);
            $this->bsc->calls = [];
            $this->check($payment);
            self::assertCount($asked, array_intersect($this->bsc->hosts(), $deciding), "{$late} blocks");

            $payment = $this->opened('1000000');
            $this->later(600);
            $this->bsc->pay($payment);
            $this->later(90);
            self::assertSame(OnlineState::Paid, $this->check($payment), "{$late} blocks");
            $payment = $this->opened('1000000');
        }

        $this->bsc->late = array_fill_keys($deciding, 700);
        $this->later(600);
        $this->bsc->pay($payment);
        $this->later(20);
        self::assertSame(OnlineState::Waiting, $this->check($payment));
        self::assertEqualsWithDelta(now()->getTimestamp() - 315, ChainWallet::query()->sole()->read_to?->getTimestamp(), 5);
        $this->bsc->late = [];
        $this->later(20);
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /** One that BNB Chain's nodes contradict is passed for the next, the owner's own like any other. */
    public function testANodeBnbChainsOwnContradictIsPassedForTheNext(): void
    {
        $payment = $this->opened('1000000', $this->bscChainMethod('نود خودم'));
        foreach ([9_000, -9_000] as $blocks) {
            $this->later(600);
            $this->bsc->calls = [];
            $this->bsc->lies[FakeBscNodes::OWN] = static fn(string $method, array $params, mixed $said): mixed => $method === 'eth_getBlockByNumber' && $params[0] === 'finalized'
                ? ['number' => '0x' . dechex(hexdec(substr($said['number'], 2)) + $blocks)] + $said
                : $said;
            self::assertSame(OnlineState::Waiting, $this->check($payment));
            self::assertSame([[], 1], [$this->bsc->asked('eth_getLogs', FakeBscNodes::OWN), count($this->bsc->asked('eth_getLogs', FakeBscNodes::LISTING))], (string) $blocks);
        }
        $this->later(20);
        $this->bsc->pay($payment);
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /** What the wallet sends itself is no money that came, as on the other networks: neither listed nor by its hash. */
    public function testATransferOfTheWalletToItselfIsNone(): void
    {
        $payment = $this->opened('1000000');
        foreach ([$this->units($payment), '5000000000000000000'] as $units) {
            $hash = $this->bsc->transfer($units, from: FakeBscNodes::WALLET);
            $this->later(20);
            self::assertSame([OnlineState::Waiting, OnlineState::Waiting], [$this->check($payment), $this->give($payment, $hash)]);
        }
        self::assertSame(0, $this->db()->table('chain_transfers')->count());
    }

    /** A log told twice in one answer is one transfer: two would be told apart as two equal ones, and support asked to give one back. */
    public function testALogToldTwiceIsOneTransfer(): void
    {
        $logs = $this->logs();
        $twice = static fn(string $method, array $params, mixed $said): mixed => match ($method) {
            'eth_getLogs' => [...$said ?? [], ...$said ?? []],
            'eth_getTransactionReceipt' => $said === null ? null : ['logs' => [...$said['logs'], ...$said['logs']]] + $said,
            default => $said,
        };
        $this->bsc->lies = [FakeBscNodes::LISTING => $twice, FakeBscNodes::DECIDING => $twice];
        $payment = $this->opened('1000000');
        $this->bsc->pay($payment);
        $this->bsc->batch(['7', '7']);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame([3, 1], [$this->db()->table('chain_transfers')->count(), $this->db()->table('chain_transfers')->where('payment_id', $payment->id)->count()], 'two equal sums of one transaction are two');
        self::assertFalse($logs->hasWarningThatContains('more transfers of payment'));
    }

    /** A payment is dated by the newest block: one opened by an old one would be paid by a transfer made before it. */
    public function testANodeTwoMinutesBehindOpensNothing(): void
    {
        foreach ([200 => CheckoutOutcome::Link, 300 => CheckoutOutcome::Refused] as $blocks => $outcome) {
            $this->bsc->late = [FakeBscNodes::LISTING => $blocks, FakeBscNodes::LISTING_NEXT => $blocks];
            self::assertSame($outcome, $this->topUp((string) ($blocks * 10_000))->outcome, "{$blocks} blocks behind");
        }
    }

    /**
     * A host that reaches none of BNB Chain's nodes waits for each it calls: one out of reach is called once in an ask,
     * however many transactions it is about, and with a node of the owner's own only two are tried before it.
     */
    public function testANodeOutOfReachIsCalledOnceInAnAsk(): void
    {
        $payment = $this->opened('1000000', $this->bscChainMethod('نود خودم'));
        $this->bsc->ownAlone();
        foreach (range(1, 3) as $n) {
            $this->give($payment, '0x' . hash('sha256', "none {$n}"));
        }
        $this->bsc->calls = [];
        $this->later(1200);
        self::assertSame(OnlineState::Waiting, $this->check($payment));
        self::assertCount(3, $this->bsc->asked('eth_getTransactionReceipt', FakeBscNodes::OWN));
        self::assertSame([FakeBscNodes::DECIDING, FakeBscNodes::DECIDING_NEXT], array_values(array_diff(array_column($this->bsc->calls, 'host'), [FakeBscNodes::OWN])));

        $this->bsc->down = [];
        $public = $this->opened('2000000');
        $this->bsc->ownAlone();
        $this->bsc->calls = [];
        $this->later(11);
        $this->assertAskedAgain($public, 'is out of reach');
        self::assertCount(2, $this->bsc->calls, 'those that list');
    }

    /** Blocks whose transfers are too much for one answer together are asked for in parts, and nothing of them is missed. */
    public function testARangePastWhatTheShopReadsIsAskedForInParts(): void
    {
        $payment = $this->opened('1000000');
        for ($i = 0; $i < 3; $i++) {
            $this->bsc->batch(array_fill(0, 900, '0'));
            $this->later(20);
        }
        $this->bsc->pay($payment);
        self::assertSame(CheckoutOutcome::Link, $this->topUp('2000000')->outcome);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertNull(ChainWallet::query()->sole()->gap_until);
    }

    /**
     * Thousands of transfers of nothing in one block, which anybody may write for little money: no opening is refused for
     * it, what is paid before and after it is found, and only the block itself is told as not read.
     */
    public function testABlockPastWhatTheShopReadsStopsNeitherAnOpeningNorTheReading(): void
    {
        $logs = $this->logs();
        [$before, $within, $after] = [$this->opened('1000000'), $this->opened('2000000'), $this->opened('3000000')];
        $this->bsc->pay($before);
        $this->later(20);
        $this->bsc->batch(array_fill(0, 2500, '0'));
        $hash = $this->bsc->pay($within);
        $this->later(20);
        self::assertSame(CheckoutOutcome::Link, $this->topUp('4000000')->outcome);
        $this->bsc->pay($after);
        $this->bsc->calls = [];

        self::assertSame([OnlineState::Paid, OnlineState::Paid], [$this->check($before), $this->check($after)]);
        self::assertLessThanOrEqual(31, count(array_filter($this->bsc->calls, static fn(array $call): bool => $call['host'] === FakeBscNodes::LISTING)));
        self::assertTrue($logs->hasWarningThatContains('holds more transfers to the wallet'));
        $this->assertAskedAgain($within, 'may be missing');
        self::assertSame(OnlineState::Paid, $this->give($within, $hash));

        // One opened after it is closed as any other: no gap is its own.
        $this->later(200);
        $late = $this->opened('5000000');
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES) * 30);
        self::assertSame(OnlineState::Waiting, $this->check($late));
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES) * 30 + 180);
        self::assertSame(OnlineState::Closed, $this->check($late));
    }

    /** A node that dates no log is asked for the time of each block that has one: so many a read, and the next goes on. */
    public function testALongReadStopsAtAWholeBlockAndTheNextGoesOn(): void
    {
        $this->bsc->down = [FakeBscNodes::LISTING];
        $payment = $this->opened('1000000');
        for ($i = 0; $i < 100; $i++) {
            $this->later(3);
            $this->bsc->batch(['1', '1']);
        }
        $this->bsc->pay($payment);
        $kept = 0;
        for ($reads = 0; $reads < 5 && $payment->refresh()->status === PaymentStatus::Pending; $reads++) {
            $this->bsc->calls = [];
            $this->check($payment);
            self::assertLessThanOrEqual(31, count(array_filter($this->bsc->calls, static fn(array $call): bool => $call['host'] === FakeBscNodes::LISTING_NEXT)));
            $now = $this->db()->table('chain_transfers')->count();
            self::assertGreaterThan($kept, $now, 'each read comes further');
            $kept = $now;
        }
        self::assertSame([PaymentStatus::Paid, 201], [$payment->refresh()->status, $kept], 'both of every block, once');
    }

    /** The time of a read holds for the calls that date its logs too. */
    public function testNoLogIsDatedOnceTheTimeOfAReadIsOver(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->bsc->transfer('1', ago: 60 - $i * 2);
        }
        $time = ReadTime::of(1);
        $late = 0;
        $reading = $this->reading('1', $time, function (string $method) use ($time, &$late): void {
            $late += $time->isOver() ? 1 : 0;
            while ($method === 'eth_getLogs' && !$time->isOver()) {
                usleep(10_000);
            }
        });
        self::assertSame([0, [], null], [$late, $reading->transfers, $reading->upTo]);
        self::assertGreaterThan(FakeBscNodes::blockAt(now()->getTimestamp()) - 300, (int) $reading->cursor, 'up to the first of them');
    }

    /** What a node gave is kept when it fails after it, and the next read goes on from there. */
    public function testWhatWasReadIsKeptWhateverStopsTheReadingAfterIt(): void
    {
        $first = $this->bsc->transfer('1', ago: 60);
        $second = $this->bsc->transfer('2', ago: 30);
        $dated = 0;
        $reading = $this->reading('1', ReadTime::of(60), function (string $method) use (&$dated): void {
            if ($method === 'eth_getBlockByNumber' && ++$dated === 3) {
                $this->bsc->instead = ['method' => $method, 'answer' => null];
            }
        });
        self::assertSame([[$first], null], [array_column($reading->transfers, 'transaction'), $reading->upTo]);
        self::assertSame([$second], array_column($this->reading($reading->cursor, ReadTime::of(60))->transfers, 'transaction'));
    }

    /**
     * A public node's limit is on the server's address, whoever's method asks: the wallet rests, as when they are out of
     * reach — with a node of the owner's own that refuses its key before them too.
     */
    public function testAWalletRestsWhileThePublicNodesLimitTheServer(): void
    {
        foreach ([$this->method, $this->bscChainMethod('نود خودم')] as $n => $method) {
            $payments = [$this->opened('1000000', $method), $this->opened('2000000', $method), $this->opened('3000000', $method), $this->opened('4000000', $method)];
            $this->later(60);
            $this->bsc->refuses = [FakeBscNodes::LISTING => 429, FakeBscNodes::LISTING_NEXT => 429, FakeBscNodes::OWN => 401];
            $this->bsc->calls = [];
            foreach ($payments as $i => $payment) {
                $this->assertAskedAgain($payment, $i < 2 ? 'too many requests just now' : 'is left alone for 30 seconds');
            }
            // Two reads, then whether anything answers at all: with a node of the owner's own, that one alone is asked.
            self::assertCount(3 - $n, $this->bsc->asked('eth_getBlockByNumber', FakeBscNodes::LISTING));
            $this->bsc->refuses = [];
            $this->later(60);
            self::assertSame(OnlineState::Waiting, $this->check($payments[0]));
        }
    }

    /** A wrong address of a node is said as a payment is opened — in the log, without the key — and no public node hides it. */
    public function testANodeThatCannotServeOpensNothingAndSaysWhy(): void
    {
        $logs = $this->logs();
        $refused = function (string $node, string $said) use ($logs): void {
            $logs->clear();
            self::assertSame(CheckoutOutcome::Refused, $this->topUp('1000000', $this->bscChainMethod('نود', node: $node))->outcome, $said);
            self::assertTrue($logs->hasWarningThatContains($said), $said);
        };

        $this->bsc->chains[FakeBscNodes::OWN] = 1;
        $refused(FakeBscNodes::NODE, 'it is a node of chain 1, not of BNB Smart Chain (56)');
        $this->bsc->chains = [];
        // One of BNB Chain's own: everything but the logs.
        $refused('https://bsc-dataseed.bnbchain.org', 'did not answer eth_getLogs (HTTP 200): limit exceeded');
        $refused('https://bsc-mainnet.node.example/v1/another-key-of-it', 'did not answer eth_chainId (HTTP 401): no such key: /•••• — the key in its address is wrong');
        $this->bsc->down = [FakeBscNodes::OWN];
        $refused(FakeBscNodes::NODE, 'node is out of reach: cURL error 28: Operation timed out for ••••');
        self::assertStringNotContainsString(FakeBscNodes::KEY, (string) json_encode($logs->getRecords()));
        self::assertSame([], $this->bsc->asked('eth_getLogs', FakeBscNodes::LISTING));
        self::assertSame(0, $this->db()->table('chain_asks')->count());
    }

    /**
     * A read by the public node that dates no log, the other out of reach; `$before` runs at each question of its, by the
     * method asked. `$cursor` '1': from 300 blocks ago.
     *
     * @param (\Closure(string): void)|null $before
     */
    private function reading(string $cursor, ReadTime $time, ?\Closure $before = null): Reading
    {
        $this->bsc->down = [FakeBscNodes::LISTING];
        $http = new Client(['handler' => function (RequestInterface $request, array $options) use ($before): PromiseInterface {
            if ($before !== null && $request->getUri()->getHost() === FakeBscNodes::LISTING_NEXT) {
                $before(json_decode((string) $request->getBody(), true)['method']);
            }

            return ($this->bsc)($request, $options);
        }]);

        return (new BscNetwork('', $http, new NullLogger()))->read(new Wallet(Currency::USDT, FakeBscNodes::WALLET, FakeBscNodes::WALLET), $cursor === '1' ? (string) (FakeBscNodes::blockAt(now()->getTimestamp()) - 300) : $cursor, $time);
    }

    private function units(Payment $payment): string
    {
        return (string) ($payment->invoice['units'] ?? '');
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

    private function assertAskedAgain(Payment $payment, string $said = '', string $message = ''): void
    {
        try {
            $this->check($payment);
            self::fail("{$message}{$said}: taken for an answer");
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

        return $this->service(Checkout::class)->pay($this->customer, $method ?? $this->method, OrderType::WalletTopUp, $toman, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $toman, $key));
    }
}
