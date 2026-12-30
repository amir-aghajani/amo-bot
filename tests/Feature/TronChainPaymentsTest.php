<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\Drivers\Chain\ChainGateway;
use App\Modules\Payments\Drivers\Chain\Models\ChainWallet;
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
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\FakeTronGrid;

/**
 * USDT and TRX sent straight to the owner's wallet on TRON: a payment asks an amount no other of the wallet does, the
 * wallet's list is read once for all its payments, and a transfer of exactly that amount — final, of the real token, to
 * this wallet, made after the payment was opened, borne out by its own record — settles its payment, once. Every other
 * transfer settles nothing: a hash somebody gives for one holds the payment for support, unless it is another payment's.
 * TronGrid out of reach is never "nothing was paid".
 */
final class TronChainPaymentsTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $method;
    private FakeTronGrid $tron;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->tron = $this->outgoingFake(FakeTronGrid::class);
        $this->customer = $this->customer();
        $this->method = $this->tronChainMethod();
    }

    public function testACheckoutShowsTheWalletAndAnAmountOfItsOwn(): void
    {
        $result = $this->topUp('1000000');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $payment = $result->payment()->refresh();
        self::assertSame($this->service(OnlineInvoices::class)->callbackUrl($payment) . '?go=1', $result->payLink()->url);
        self::assertSame(['1000000.00', now()->addMinutes(60)->getTimestamp()], [$result->payLink()->amount, $result->payLink()->expiresAt?->getTimestamp()]);
        $coin = $result->payLink()->coin;
        self::assertInstanceOf(CoinTransfer::class, $coin);
        self::assertSame([Currency::USDT, 'TRON (TRC20)', FakeTronGrid::WALLET, null, null], [$coin->coin, $coin->network, $coin->address, $coin->memo, $coin->uri]);
        self::assertMatchesRegularExpression('/\A10\.00(?!00)\d{1,2}\z/', $coin->amount, 'ten dollars and a part under a cent, never none');
        self::assertSame([null, Currency::USDT, '10.00'], [$payment->reference, $payment->currency, $payment->currency_amount]);
        self::assertSame(FakeTronGrid::KEY, $this->tron->calls[0]['key']);

        // Tapped again: the same page and amount.
        $again = $this->topUp('1000000');
        self::assertSame([$payment->id, $coin->amount], [$again->payment()->id, $again->payLink()->coin?->amount]);
        self::assertCount(2, $this->tron->calls, 'the network\'s clock, and the wallet\'s list, once');
    }

    public function testATransferOfTheExactAmountSettlesItsPaymentOnce(): void
    {
        $payment = $this->opened('1000000');
        $other = $this->opened('2000000');
        self::assertSame(OnlineState::Waiting, $this->check($payment));

        $this->later(30);
        $id = $this->tron->pay($payment);
        self::assertSame(OnlineState::Waiting, $this->check($other), 'it is not this one\'s');
        self::assertSame(OnlineState::Paid, $this->check($payment));
        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, $id, OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status]);
        self::assertSame('1000000.00', $this->customer->balance());

        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame('1000000.00', $this->customer->balance());
        self::assertSame($payment->id, (int) $this->db()->table('chain_transfers')->where('transaction', $id)->value('payment_id'));
    }

    /** One list answers for every payment of a wallet: a run of the task asks for it once. */
    public function testTheWalletIsReadOnceForAllItsPayments(): void
    {
        foreach (['1000000', '2000000', '3000000'] as $toman) {
            $this->opened($toman);
        }
        $this->later(60);
        $asked = count($this->tron->asked('/transactions/trc20'));
        $this->service(OnlinePaymentsTask::class)->run();

        self::assertSame(3, Payment::query()->whereNotNull('checked_at')->count());
        self::assertCount($asked + 1, $this->tron->asked('/transactions/trc20'));
    }

    /** Two payments of one price ask two amounts, whichever method or shop of the installation they are of. */
    public function testNoTwoPaymentsOfAWalletAskOneAmountWhateverTheirMethod(): void
    {
        $second = $this->tronChainMethod('همان کیف پول', key: '');
        $one = $this->opened('1000000');
        $two = $this->opened('1000000', $second, $this->customer(['telegram_id' => 9002]));

        self::assertNotSame($one->invoice['units'], $two->invoice['units']);
        self::assertSame(1, ChainWallet::query()->count(), 'one wallet, read for both');
        $this->tron->pay($two);
        self::assertSame([OnlineState::Waiting, OnlineState::Paid], [$this->check($one), $this->check($two)]);
    }

    /** What an open list is full of, and pays nothing: a token of the same name, a failed or unconfirmed transfer, one a cent off, made before or sent by the wallet itself, an approval. */
    public function testNothingElseSettlesAPayment(): void
    {
        $early = $this->opened('5000000');
        $payment = $this->opened('1000000');
        $units = (string) $payment->invoice['units'];
        $this->tron->transfer($units, contract: 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf');
        $this->tron->transfer($units, failed: true);
        $this->tron->transfer($units, final: false);
        $this->tron->transfer($units, FakeTronGrid::OTHER_WALLET);
        $this->tron->transfer($units, at: now()->getTimestamp() - 180);
        $this->tron->transfer((string) ((int) $units - 1));
        $this->tron->transfer((string) ((int) $units + 10_000));
        $this->tron->transfer('0');
        $this->tron->trx($units);
        $this->tron->approval($units);
        $this->tron->transfer($units, from: FakeTronGrid::WALLET);

        self::assertSame([OnlineState::Waiting, OnlineState::Waiting], [$this->check($payment), $this->check($early)]);
        self::assertSame([PaymentStatus::Pending, false, '0.00'], [$payment->refresh()->status, OnlinePayments::hasMoneyIn($payment), $this->customer->balance()]);
        self::assertSame(0, $this->db()->table('chain_transfers')->where('units', '0')->count(), 'a transfer of nothing is none');

        // The unconfirmed one, once its block is final.
        $this->tron->solidify();
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /** The list is not believed alone: the transaction's own record decides, and one that says otherwise settles nothing. */
    public function testATransferTheListNamesAndItsRecordDoesNotIsAskedAgain(): void
    {
        $payment = $this->opened('1000000');
        $this->db()->table('chain_transfers')->insert(['wallet_id' => ChainWallet::query()->sole()->id, 'transaction' => str_repeat('a', 64), 'units' => $payment->invoice['units'], 'made_at' => now()]);

        $this->assertAskedAgain($payment, 'does not bear it out');
        $this->tron->pay($payment);
        self::assertSame(OnlineState::Paid, $this->check($payment), 'the real one is not kept from counting');
    }

    public function testAPageLongOverIsClosedOnceTheWalletIsReadPastItsEnd(): void
    {
        $payment = $this->opened('1000000');
        $this->later((ChainGateway::PAGE_MINUTES + 1) * 60);
        self::assertSame(OnlineState::Waiting, $this->check($payment), 'an exchange may send minutes after it is asked to');

        $this->later(ChainGateway::LATE_MINUTES * 60);
        $this->tron->down();
        $this->assertAskedAgain($payment, 'out of reach');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status, 'not read is not unpaid');

        $this->tron->up();
        $this->assertAskedAgain($payment, 'is not read to payment');
        $this->later(180);
        self::assertSame(OnlineState::Closed, $this->check($payment));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);

        // Money that comes later still is the customer's.
        $this->tron->pay($payment);
        $this->later(20);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame('1000000.00', $this->customer->balance());
    }

    /**
     * Sent ten hours late, nobody naming it and no other payment open: the scheduler finds it by itself, and it is the
     * customer's. A second transfer of a payment paid is found the same way, and told to support once.
     */
    public function testMoneyThatComesAfterTheAsksIsFoundByTheScheduler(): void
    {
        $this->reportGroup();
        $payment = $this->opened('1000000');
        $task = $this->service(OnlinePaymentsTask::class);
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES) * 60 + ScheduleSettings::LATE_HOURS * 3600 + 600);
        $task->run();
        self::assertSame(PaymentStatus::Failed, $payment->refresh()->status);

        foreach (['1000000.00', '1000000.00', '1000000.00'] as $balance) {
            $this->tron->pay($payment);
            $this->later(6 * 3600);
            $task->run();
            self::assertSame([PaymentStatus::Paid, $balance], [$payment->refresh()->status, $this->customer->balance()]);
        }
        self::assertSame(2, ReportMessage::query()->where('topic', Topic::Errors->value)->count(), 'each of the two more, once');
        $this->later(3600);
        $task->run();
        self::assertSame(2, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
    }

    /** An amount shown is nobody else's for two days: a transfer that late can only be its payment's. */
    public function testAnAmountIsAnothersOnlyAfterItsTimeAndALaterTransferIsNoLongerItsPayments(): void
    {
        $payment = $this->opened('1000000');
        $taken = (string) $payment->invoice['units'];
        self::assertSame(1, $this->db()->table('chain_asks')->count());

        $this->later((ChainGateway::PAGE_MINUTES * 60) + ChainGateway::RESERVED_HOURS * 3600 - 60);
        $this->opened('1000000', customer: $this->customer(['telegram_id' => 9003]));
        self::assertSame(2, $this->db()->table('chain_asks')->count(), 'kept to the last');

        $this->later(3 * 3600);
        $this->opened('1000000', customer: $this->customer(['telegram_id' => 9004]));
        self::assertFalse($this->db()->table('chain_asks')->where('payment_id', $payment->id)->exists(), 'free again');

        $this->tron->transfer($taken);
        self::assertSame(OnlineState::Closed, $this->check($payment), 'made after its time: another payment may have shown it');
        self::assertSame('0.00', $this->customer->balance());
    }

    public function testAHashOfTheExactTransferSettlesEvenWhileTheListCannotBeRead(): void
    {
        $payment = $this->opened('1000000');
        $id = $this->tron->pay($payment);
        $this->answerLost('/transactions/trc20');

        self::assertSame(OnlineState::Paid, $this->give($payment, "https://tronscan.org/#/transaction/{$id}"));
        self::assertSame($id, $payment->refresh()->reference);
        self::assertSame('1000000.00', $this->customer->balance());
    }

    public function testAHashOfAnotherAmountHoldsThePaymentForSupport(): void
    {
        $this->reportGroup();
        $payment = $this->opened('1000000');
        $asked = $payment->invoice['units'];
        $id = $this->tron->transfer((string) ((int) $asked - 1_000_000));
        self::assertSame(OnlineState::Waiting, $this->check($payment), 'found, and no payment\'s: said nowhere until somebody names it');

        try {
            $this->give($payment, $id);
            self::fail('settled for less');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString("transaction {$id} brought " . rtrim(sprintf('%.4f', ($asked - 1_000_000) / 1e6), '0') . ' USDT', $e->detail);
            self::assertStringContainsString('does not say who paid it', $e->detail);
        }
        self::assertSame([PaymentService::NOTE_HELD_UNCLAIMED, true, PaymentStatus::Pending], [$payment->refresh()->note, OnlinePayments::isHeld($payment), $payment->status]);
        self::assertSame(1, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
        self::assertSame('0.00', $this->customer->balance());
    }

    /** Every transfer to the shop is public: the hash of somebody else's neither settles nor holds. */
    public function testAHashOfAnotherPaymentsTransferIsIgnored(): void
    {
        $theirs = $this->opened('1000000', customer: $this->customer(['telegram_id' => 9005]));
        $payment = $this->opened('1000000');
        $id = $this->tron->pay($theirs);

        self::assertSame(OnlineState::Waiting, $this->give($payment, $id), 'theirs, though not settled yet');
        self::assertSame(OnlineState::Paid, $this->check($theirs));
        self::assertSame(OnlineState::Waiting, $this->give($payment, $id));
        self::assertFalse(OnlinePayments::isHeld($payment->refresh()));

        // Nor one from before the payment was opened, a failed one, another token's, an approval, the owner's to themselves.
        foreach ([$this->tron->transfer('77000000', at: now()->getTimestamp() - 600), $this->tron->transfer((string) $payment->invoice['units'], failed: true), $this->tron->transfer('77000000', FakeTronGrid::WALLET, contract: FakeTronGrid::OTHER_WALLET), $this->tron->approval('77000000'), $this->tron->transfer('77000000', from: FakeTronGrid::WALLET)] as $n => $nothing) {
            self::assertSame(OnlineState::Waiting, $this->give($payment, $nothing), (string) $n);
        }
        self::assertSame([false, '0.00'], [OnlinePayments::isHeld($payment->refresh()), $this->customer->balance()]);
    }

    public function testAHashNotFinalYetIsMoneyInAndAnUnknownOneIsWaitedForThenGivenUpOn(): void
    {
        $payment = $this->opened('1000000');
        $id = $this->tron->transfer((string) $payment->invoice['units'], final: false);
        self::assertSame(OnlineState::Waiting, $this->give($payment, $id));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));
        $this->tron->solidify();
        self::assertSame(OnlineState::Paid, $this->check($payment));

        $payment = $this->opened('2000000');
        self::assertSame(OnlineState::Waiting, $this->give($payment, str_repeat('b', 64)));
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES + 5) * 60);
        self::assertSame(OnlineState::Waiting, $this->check($payment), 'the shop still asks');
        $this->later((ScheduleSettings::LATE_HOURS + 1) * 3600);
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame([PaymentStatus::Failed, false], [$payment->refresh()->status, OnlinePayments::isHeld($payment)]);
    }

    /** What is no hash is refused before anything is asked; a return's query names nothing. */
    public function testOnlyAHashIsTakenForOne(): void
    {
        $payment = $this->opened('1000000');
        $gateway = $this->service(GatewayRegistry::class)->forPayment($payment);
        self::assertInstanceOf(ChainGateway::class, $gateway);

        $id = str_repeat('0123456789abcdef', 4);
        foreach ([$id, '0x' . strtoupper($id), " {$id}\n", "https://tronscan.io/transaction/{$id}/overview?lang=fa"] as $pasted) {
            self::assertSame(['transaction' => $id], $gateway->typed($payment, $pasted), $pasted);
        }
        foreach (['', FakeTronGrid::WALLET, 'سلام', substr($id, 1), "{$id}a", $id . ' ' . strrev($id)] as $pasted) {
            self::assertNull($gateway->typed($payment, $pasted), $pasted);
        }
        self::assertNull($gateway->named($payment, ['transaction' => $id, 'id' => $id]));
    }

    /** Sent twice: the second transfer is told to the report group, and never another payment's. */
    public function testASecondTransferOfAPaidPaymentIsToldToSupport(): void
    {
        $this->reportGroup();
        $payment = $this->opened('1000000');
        $first = $this->tron->pay($payment);
        $second = $this->tron->pay($payment);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame([$first, '1000000.00'], [$payment->refresh()->reference, $this->customer->balance()]);
        self::assertSame(1, ReportMessage::query()->where('topic', Topic::Errors->value)->count());

        // Its hash after: said once more, as money besides, and the first's hash is nothing new.
        self::assertSame([OnlineState::Paid, OnlineState::Paid], [$this->give($payment, $second), $this->give($payment, $first)]);
        self::assertSame(2, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
        self::assertSame('1000000.00', $this->customer->balance());
    }

    /** The method's address changed: a payment is looked for at the one it was shown. */
    public function testAPaymentIsFollowedAtTheAddressItShowed(): void
    {
        $payment = $this->opened('1000000');
        $this->method->forceFill(['config' => ['address' => FakeTronGrid::OTHER_WALLET, 'coin' => 'TRX'] + $this->method->config])->save();
        $this->tron->pay($payment);

        self::assertSame(OnlineState::Paid, $this->check($payment->load('method')));
    }

    public function testTrxIsFoundSentPlainlyOrByAContractAndATokensRowIsNoTrx(): void
    {
        $trx = $this->tronChainMethod('ترون', coin: 'TRX', rate: '30000');
        $plain = $this->opened('300000', $trx);
        $inner = $this->opened('600000', $trx);
        $wrong = $this->opened('900000', $trx);
        self::assertSame(['TRX', 'TRON'], [$plain->invoice['coin'], $this->service(GatewayRegistry::class)->forPayment($plain)->initiate($plain)->link?->coin?->network]);

        $this->tron->trx((string) $plain->invoice['units']);
        $this->tron->trxFromContract((string) $inner->invoice['units']);
        $this->tron->trc10((string) $wrong->invoice['units']);
        $this->tron->trx((string) $wrong->invoice['units'], failed: true);
        $this->tron->transfer((string) $wrong->invoice['units']);

        self::assertSame([OnlineState::Paid, OnlineState::Paid, OnlineState::Waiting], [$this->check($plain), $this->check($inner), $this->check($wrong)]);
    }

    /** A busy wallet's list is read page by page, and what one read leaves is the next one's: nothing is passed over. */
    public function testALongListIsReadOnFromWhereItWasLeft(): void
    {
        $this->tron->pageRows = 2;
        $payment = $this->opened('1000000');
        for ($i = 0; $i < 12; $i++) {
            $this->tron->transfer((string) (3_000_000 + $i), at: now()->getTimestamp() + $i);
        }
        $this->later(20);
        $id = $this->tron->pay($payment);

        self::assertSame(OnlineState::Waiting, $this->check($payment), 'ten of thirteen read');
        self::assertNull(ChainWallet::query()->sole()->read_at, 'not read to its end');
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame($id, $payment->refresh()->reference);
        self::assertSame([], array_filter($this->tron->calls, static fn(array $call): bool => str_contains($call['path'], 'next')), 'the answer\'s own link is not followed');
    }

    /** The rows of a block have one time, which is all a read can begin from: however many strangers put there, it is read past. */
    public function testABlockOfMoreTransfersThanAReadsPagesIsReadThrough(): void
    {
        $this->tron->pageRows = 2;
        $payment = $this->opened('1000000');
        $this->later(60);
        for ($i = 0; $i < 13; $i++) {
            $this->tron->transfer('0');
        }
        $this->later(30);
        $this->tron->pay($payment);

        self::assertSame(OnlineState::Waiting, $this->check($payment), 'as far as the block');
        self::assertSame(OnlineState::Paid, $this->check($payment), 'through it');
        self::assertNull(ChainWallet::query()->sole()->gap_until);
    }

    /** Past what a read may take at all, the block alone is given up: said to the payments opened before it, and in the log. */
    public function testABlockTooLongToReadIsSteppedOverAndSaidToBe(): void
    {
        $logs = $this->logs();
        $this->tron->pageRows = 2;
        $before = $this->opened('1000000');
        $this->later(60);
        for ($i = 0; $i < 51; $i++) {
            $this->tron->transfer('0');
        }
        $id = $this->tron->pay($before);
        $this->later(180);
        $after = $this->opened('2000000', customer: $this->customer(['telegram_id' => 9006]));
        $this->tron->pay($after);

        self::assertSame([OnlineState::Waiting, OnlineState::Waiting, OnlineState::Paid], [$this->check($after), $this->check($after), $this->check($after)], 'to the block, past it, to the end');
        self::assertTrue($logs->hasWarningThatContains('could not be read whole'));
        $this->assertAskedAgain($before, 'may be missing');
        self::assertSame(OnlineState::Paid, $this->give($before, $id));
    }

    /** A sender may write a comment of hundreds of KB: rows the shop cannot read together are asked for a few at a time. */
    public function testTransactionsTooLargeToReadTogetherAreReadApart(): void
    {
        $payment = $this->opened('300000', $this->tronChainMethod('ترون', coin: 'TRX', rate: '30000'));
        $this->later(5);
        for ($i = 0; $i < 3; $i++) {
            $this->tron->trx('1', comment: 90_000);
        }
        $this->later(5);
        $this->tron->pay($payment);
        $this->later(60);

        self::assertSame([OnlineState::Waiting, OnlineState::Paid], [$this->check($payment), $this->check($payment)], 'one at a time takes two asks');
        self::assertNull(ChainWallet::query()->sole()->gap_until);
        self::assertSame(4, $this->db()->table('chain_transfers')->count(), 'each kept once, though asked for twice');
    }

    /** One larger than all the shop reads is stepped over, its block alone: what came before and after it is found. */
    public function testATransactionTooLargeToReadIsSteppedOverAndSaidToBe(): void
    {
        $logs = $this->logs();
        $trx = $this->tronChainMethod('ترون', coin: 'TRX', rate: '30000');
        $payment = $this->opened('300000', $trx);
        $unpaid = $this->opened('600000', $trx, $this->customer(['telegram_id' => 9007]));
        $this->later(300);
        $this->tron->trx('1', comment: 300_000);
        $this->later(6);
        $this->tron->pay($payment);
        $this->later(180);
        $later = $this->opened('900000', $trx, $this->customer(['telegram_id' => 9008]));
        $this->later(1200);

        self::assertSame([OnlineState::Waiting, OnlineState::Paid], [$this->checkUntilRead($later), $this->check($payment)]);
        self::assertTrue($logs->hasWarningThatContains('could not be read whole'));
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES) * 60);
        $this->assertAskedAgain($unpaid, 'may be missing');
        self::assertSame(OnlineState::Closed, $this->check($later), 'opened after it');
    }

    /** An index that stands still answers with what it had: that nothing is in it says nothing of what came since. */
    public function testAListThatStandsStillClosesNothing(): void
    {
        $payment = $this->opened('1000000');
        $this->later(60);
        $this->tron->stall();
        $this->later(60);
        $this->tron->pay($payment);
        $this->later((ChainGateway::PAGE_MINUTES + ChainGateway::LATE_MINUTES) * 60);

        $this->assertAskedAgain($payment);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $logs = $this->logs();
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('2000000', customer: $this->customer(['telegram_id' => 9009]))->outcome, 'no address is shown while nothing would be found');
        self::assertTrue($logs->hasWarningThatContains('its index stands still'));

        $this->tron->resume();
        $this->later(20);
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    public function testTooManyCallsIsNoAnswer(): void
    {
        $payment = $this->opened('1000000');
        $this->tron->pay($payment);
        $this->tron->busy(1);
        $this->assertAskedAgain($payment, 'a free TronGrid API key');
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /** Without a key each call waits a second for the last: one ask makes few, and what it did not ask is not "unknown". */
    public function testAnAskWithoutAKeyMakesFewCallsAndLeavesTheRestToTheNext(): void
    {
        $trx = $this->tronChainMethod('ترون', coin: 'TRX', key: '', rate: '30000');
        $payment = $this->opened('300000', $trx);
        foreach (range(1, 5) as $n) {
            try {
                $this->give($payment, hash('sha256', "none {$n}"));
            } catch (GatewayUnavailableException $e) {
                self::assertStringContainsString('the next ask goes on', $e->detail);
            }
        }
        // Past the rest of one the network did not know (ChainGateway::UNKNOWN_REST), each of the five is due again.
        $this->later(1_260);
        $asked = count($this->tron->calls);
        $this->assertAskedAgain($payment, 'the next ask goes on');
        self::assertCount($asked + 9, $this->tron->calls, 'the clock, two lists, and six about transactions');

        $this->tron->pay($payment);
        $this->later(20);
        self::assertSame(OnlineState::Paid, $this->check($payment), 'its own transfer comes before the hashes');
    }

    /** Failing again and again, TronGrid is left alone a while: a run does not wait for each payment's timeout. */
    public function testANetworkThatKeepsFailingIsLeftAloneAWhile(): void
    {
        $payment = $this->opened('1000000');
        $this->tron->down();
        $asked = count($this->tron->calls);
        for ($i = 0; $i < 4; $i++) {
            $this->assertAskedAgain($payment);
        }
        self::assertCount($asked + 3, $this->tron->calls, 'two reads, and whether it answers anything at all');

        $this->tron->up();
        $this->later(31);
        $this->tron->pay($payment);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame(0, ChainWallet::query()->sole()->failures);
    }

    public function testAWrongKeyOpensNothingAndSaysSo(): void
    {
        $logs = $this->logs();
        $wrong = $this->tronChainMethod('کلید اشتباه', key: 'aaaaaaaa-bbbb');

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('1000000', $wrong)->outcome);
        self::assertTrue($logs->hasWarningThatContains('TronGrid did not say how far its index has come (HTTP 401): ApiKey not exists — the TronGrid API key is wrong'));
        self::assertSame(0, $this->db()->table('chain_asks')->count());
    }

    /** Two asks, or two openings, at one moment: one settlement, one amount. */
    public function testTwoAtOnceComeToOne(): void
    {
        $payment = $this->opened('1000000');
        $this->tron->pay($payment);
        [$one, $other] = [$payment, Payment::query()->with('method')->findOrFail($payment->id)];
        self::assertSame([OnlineState::Paid, OnlineState::Paid], [$this->service(OnlinePayments::class)->check($one), $this->service(OnlinePayments::class)->check($other)]);
        self::assertSame('1000000.00', $this->customer->balance());

        $fresh = $this->opened('2000000');
        $gateway = $this->service(GatewayRegistry::class)->forPayment($fresh);
        self::assertInstanceOf(OnlineGateway::class, $gateway);
        $kept = $fresh->invoice;
        $fresh->forceFill(['link' => null, 'invoice' => null])->save();
        self::assertSame($kept['units'], $this->service(OnlineInvoices::class)->open($fresh, $gateway)->invoice['units'] ?? null);
    }

    /** Its return address, opened by anyone with a hash in it, keeps nothing. */
    public function testAHashInTheCallbacksAddressIsNotKept(): void
    {
        $payment = $this->opened('1000000');
        $id = $this->tron->transfer('5000000');
        $path = (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH);
        $this->send('GET', "{$path}?transaction={$id}", null, ['Accept' => 'application/json']);

        self::assertSame([false, false], [isset($payment->refresh()->invoice['heard']), OnlinePayments::isHeld($payment)]);
    }

    private function later(int $seconds): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
    }

    private function check(Payment $payment): OnlineState
    {
        return $this->service(OnlinePayments::class)->check($payment);
    }

    /** Asked until the wallet is read to its list's end: a read that steps over a block ends there. */
    private function checkUntilRead(Payment $payment): OnlineState
    {
        for ($i = 0; $i < 5; $i++) {
            $this->check($payment);
        }

        return $this->check($payment);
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

    private function assertAskedAgain(Payment $payment, string $said = ''): void
    {
        try {
            $this->check($payment);
            self::fail('taken for an answer');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held, $e->detail);
            self::assertStringContainsString($said, $e->detail);
        }
    }

    private function opened(string $toman, ?PaymentMethod $method = null, ?User $customer = null): Payment
    {
        return $this->topUp($toman, $method, $customer)->payment()->refresh();
    }

    private function topUp(string $toman, ?PaymentMethod $method = null, ?User $customer = null): CheckoutResult
    {
        $customer ??= $this->customer;
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($customer, $method ?? $this->method, OrderType::WalletTopUp, $toman, fn(?OrderKey $key): Order => $orders->openTopUp($customer, (int) $toman, $key));
    }
}
