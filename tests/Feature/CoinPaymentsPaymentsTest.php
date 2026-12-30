<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\MethodSettings;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\FakeCoinPayments;

/**
 * CoinPayments, an online gateway for crypto: a checkout opens an invoice in US dollars at the shop's rate, the coin
 * and the refund's e-mail left to the customer; its notices and the customer's return come to the payment's own address
 * and only make the shop ask about the invoice it was given. completed settles the order once; pending and paid are
 * money in, not delivered; unpaid or timed out with nothing on it waits while the page is open and closes after,
 * cancelled or deleted closes at once; one closed with money on it is held as money on its way back; one of another
 * invoice, currency or total, or completed in a coin not surely real or with a refund on it, is held; the test coin
 * alone is no money; one opened under another account is not asked about.
 */
final class CoinPaymentsPaymentsTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $method;
    private FakeCoinPayments $coins;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->coins = $this->coinPayments();
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']]]);
        $this->customer = $this->customer();
        $this->method = $this->coinPaymentsMethod();
    }

    public function testACheckoutOpensAnInvoiceInDollarsWhoseCoinTheCustomerPicks(): void
    {
        $result = $this->topUp('123456');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $id = $this->coins->onlyInvoice();
        self::assertSame("https://a-checkout.coinpayments.net/checkout/?invoice-id={$id}", $result->payLink()->url);
        self::assertSame(['123456.00', null, null], [$result->payLink()->amount, $result->payLink()->fee, $result->payLink()->card], 'the order\'s own sum');
        self::assertSame(now()->addMinutes(60)->getTimestamp(), $result->payLink()->expiresAt?->getTimestamp());

        $payment = $result->payment()->refresh();
        $invoices = $this->service(OnlineInvoices::class);
        $callback = $invoices->callbackUrl($payment);
        self::assertSame([
            'currency' => '5057',
            'items' => [['name' => sprintf("سفارش \u{200E}#%d", $payment->order_id), 'quantity' => ['value' => 1, 'type' => 'quantity'], 'amount' => '1.24']],
            'amount' => ['breakdown' => ['subtotal' => '1.24'], 'total' => '1.24'],
            'invoiceId' => $invoices->orderId($payment),
            'requireBuyerNameAndEmail' => true,
            'webhooks' => [['notificationsUrl' => $callback, 'notifications' => ['invoicePending', 'invoicePaid', 'invoiceCompleted', 'invoiceCancelled', 'invoiceTimedOut']]],
            'successUrl' => $callback,
            'cancelUrl' => $callback,
        ], $this->coins->invoices[$id]['body'], 'in dollars at the shop\'s rate, a cent rounded up; no coin and no e-mail of the shop\'s making');
        self::assertSame([$id, PaymentStatus::Pending], [$payment->reference, $payment->status]);
        $print = $payment->invoice['credential_print'] ?? null;
        self::assertSame(['invoice_id' => $id, 'usd' => '1.24', 'credential_print' => $print], $payment->invoice);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}\z/', (string) $print, 'a fingerprint of the account it was opened under');
        self::assertSame([Currency::USD, '1.24', '100000'], [$payment->currency, $payment->currency_amount, $payment->currency_rate]);

        // Tapped again: the same page.
        self::assertSame($payment->id, $this->topUp('123456')->payment()->id);
        self::assertCount(1, $this->coins->invoices);
    }

    public function testItIsOfferedOnlyWhileTheShopsDollarIsUsable(): void
    {
        $offered = fn(): bool => in_array($this->method->id, array_map(static fn(PaymentMethod $method): int => $method->id, $this->service(PaymentMethods::class)->forOrder(OrderType::WalletTopUp, '50000.00', $this->customer)), true);

        self::assertTrue($offered());
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => false]]]);
        self::assertFalse($offered(), 'it has no rate of its own');
    }

    public function testANoticeOrAReturnOnlyMakesTheShopAskAndItIsPaidOnce(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->coins->onlyInvoice();

        // Back before paying: CoinPayments is asked, and says unpaid.
        self::assertStringContainsString('هنوز تایید نشده است', (string) $this->browse($payment)->getBody());
        self::assertCount(1, $this->coins->asks($id));

        // A notice saying completed, which nothing here signs, while CoinPayments says unpaid: its answer, not the notice.
        self::assertSame(['paid' => false], $this->decode($this->notify($payment, 'InvoiceCompleted')));
        self::assertSame([PaymentStatus::Pending, '0.00', false], [$payment->refresh()->status, $this->customer->balance(), OnlinePayments::hasMoneyIn($payment)]);

        $this->coins->see($id);
        self::assertSame(['paid' => false], $this->decode($this->notify($payment, 'InvoicePending')));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()), 'on its chain: money in');

        // «paid» is confirmed, not credited: CoinPayments may still give it back.
        $this->coins->confirm($id);
        self::assertSame(['paid' => false], $this->decode($this->notify($payment, 'InvoicePaid')));
        self::assertSame([PaymentStatus::Pending, '0.00'], [$payment->refresh()->status, $this->customer->balance()]);

        $this->coins->pay($id);
        self::assertSame(['paid' => true], $this->decode($this->notify($payment, 'InvoiceCompleted')));
        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, $id, OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status]);
        self::assertSame('50000.00', $this->customer->balance(), 'the order\'s own sum');

        // Sent again, and the customer back: nothing twice.
        $asks = count($this->coins->asks($id));
        self::assertSame(['paid' => true], $this->decode($this->notify($payment, 'InvoiceCompleted')));
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment)->getBody());
        self::assertSame('50000.00', $this->customer->balance());
        self::assertCount($asks, $this->coins->asks($id), 'nothing left to ask');
    }

    /** The callback's address is signed for its payment: a notice to a guessed one neither asks nor settles. */
    public function testANoticeToAForgedAddressSettlesNothing(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->coins->onlyInvoice();
        $this->coins->pay($id);

        $forged = "/payments/callback/{$payment->id}/" . str_repeat('0', 40);
        self::assertSame(404, $this->send('POST', $forged, $this->coins->notice($id, 'InvoiceCompleted'))->getStatusCode());
        self::assertSame([[], PaymentStatus::Pending], [$this->coins->asks($id), $payment->refresh()->status]);
    }

    /** Two asks that both read the payment unpaid: the second reads it afresh in its turn, and it is settled once. */
    public function testTwoAsksOfOnePaymentSettleItOnce(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->coins->pay((string) $payment->reference);
        [$one, $other] = [$payment, Payment::query()->with('method')->findOrFail($payment->id)];

        $online = $this->service(OnlinePayments::class);
        self::assertSame([OnlineState::Paid, OnlineState::Paid], [$online->check($one), $online->check($other)]);
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** Closed at CoinPayments with nothing on it, its customer may still open it again: it waits, as an unpaid one, for the shop's page to close. */
    public function testWithNothingOnItAnInvoiceWaitsForThePageToCloseAndSettlesIfPaidAfterAll(): void
    {
        $online = $this->service(OnlinePayments::class);
        $payments = [];
        foreach (['unpaid', 'timedOut'] as $n => $state) {
            $payment = $this->topUp((string) (50_000 + 1_000 * $n))->payment()->refresh();
            $this->coins->answers[(string) $payment->reference]['status'] = $state;
            // A coin picked and never sent is no money.
            $this->coins->answers[(string) $payment->reference]['payments'] = $n % 2 === 0 ? [] : [FakeCoinPayments::payment('created', '0')];
            self::assertSame(OnlineState::Waiting, $online->check($payment), $state);
            self::assertFalse(OnlinePayments::hasMoneyIn($payment->refresh()), $state);
            $payments[$state] = $payment;
        }

        Carbon::setTestNow(now()->addMinutes(61));
        foreach ($payments as $state => $payment) {
            self::assertSame(OnlineState::Closed, $online->check($payment), $state);
            self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note], $state);
        }

        // Its page opened late, its hour at CoinPayments runs past the shop's: paid, its notice settles it all the same.
        $this->coins->pay((string) $payments['unpaid']->reference);
        self::assertSame(['paid' => true], $this->decode($this->notify($payments['unpaid'], 'InvoiceCompleted')));
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** A part of the sum is money in while the customer may add the rest; its hour over, CoinPayments gives it back. */
    /** One cancelled or deleted takes no money any more: closed at once, so the customer pays on a new page, never led back to the dead one. */
    public function testAnInvoiceCancelledWithNothingOnItIsClosedAtOnceAndPaidOnANewPage(): void
    {
        $online = $this->service(OnlinePayments::class);
        foreach (['cancelled', 'deleted'] as $n => $state) {
            $sum = (string) (50_000 + 1_000 * $n);
            $payment = $this->topUp($sum)->payment()->refresh();
            $this->coins->answers[(string) $payment->reference]['status'] = $state;
            $this->coins->answers[(string) $payment->reference]['payments'] = $n === 0 ? [] : [FakeCoinPayments::payment('created', '0')];

            self::assertSame(OnlineState::Closed, $online->check($payment), $state);
            self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note], $state);
            $again = $this->topUp($sum)->payment();
            self::assertSame($payment->order_id, $again->order_id, 'the same order');
            self::assertNotSame($payment->id, $again->id, "{$state}: a new page");

            // Money that came on it after all is still seen, and is support's.
            $this->coins->answers[(string) $payment->reference]['payments'] = [FakeCoinPayments::payment('cancelledWaitingRefund', '0.5')];
            Carbon::setTestNow(now()->addMinutes(ScheduleSettings::LATE_CHECK_MINUTES));
            $this->service(OnlinePaymentsTask::class)->run();
            $this->assertHeldUnder(PaymentService::NOTE_HELD_MONEY_BACK, $payment);
        }
    }

    public function testAPaymentMadeShortWaitsThenIsHeldAsMoneyOnItsWayBack(): void
    {
        $this->reportGroup();
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $this->coins->payShort($id);

        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));

        $this->coins->timeOut($id);
        self::assertSame(['paid' => false], $this->decode($this->notify($payment, 'InvoiceTimedOut')));
        $this->assertHeldUnder(PaymentService::NOTE_HELD_MONEY_BACK, $payment);
        $payment->refresh();
        self::assertSame("CoinPayments' invoice {$id} is timedout with money on it, which CoinPayments refunds to the customer by e-mail (0.2 USDT.TRC20, timedOutWaitingRefund): support decides on payment #{$payment->id}", $payment->invoice['held']);
        self::assertSame(1, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
        self::assertSame([PaymentStatus::Pending, '0.00'], [$payment->status, $this->customer->balance()]);
    }

    /** Whatever says coins came keeps a closed invoice from closing the payment; what cannot be read is never taken for nothing. */
    public function testWhatCountsAsMoneyOnAClosedInvoice(): void
    {
        $online = $this->service(OnlinePayments::class);
        $came = [
            'waiting for its refund' => [FakeCoinPayments::payment('cancelledWaitingRefund', '0.5')],
            'waiting for its refund, no amount' => [FakeCoinPayments::payment('timedOutWaitingRefund', null)],
            'waiting for its refund, an amount not a number' => [FakeCoinPayments::payment('timedOutWaitingRefund', 'none')],
            'refunded already' => [FakeCoinPayments::payment('cancelledRefundProcessed', '0.5')],
            'refunded already, nothing left on it' => [FakeCoinPayments::payment('timedOutRefundProcessed', '0')],
            'a state that says so, no amount' => [FakeCoinPayments::payment('detected', null)],
            'an amount, a state that does not' => [FakeCoinPayments::payment('created', '0.00000001')],
            'one of two coins picked' => [FakeCoinPayments::payment('created', '0'), FakeCoinPayments::payment('confirmed', '0.1')],
            'an amount not a number' => [FakeCoinPayments::payment('created', 'half')],
            'a state it does not know, no amount' => [FakeCoinPayments::payment('frozen', null)],
            'a payment that is none' => ['abc'],
            'no list' => 'abc',
        ];
        $n = 0;
        foreach ($came as $case => $payments) {
            $payment = $this->topUp((string) (50_000 + 1_000 * ++$n))->payment()->refresh();
            $this->coins->cancel((string) $payment->reference);
            $this->coins->answers[(string) $payment->reference]['payments'] = $payments;
            try {
                $online->check($payment);
                self::fail("{$case}: closed");
            } catch (GatewayUnavailableException $e) {
                self::assertTrue($e->held, $case);
            }
            $this->assertHeldUnder(PaymentService::NOTE_HELD_MONEY_BACK, $payment);
        }
    }

    /** Seen in time and credited after the page closed: still settled, by the shop's own asking. */
    public function testMoneyCreditedAfterItsPageClosedIsSettledByTheTask(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $this->coins->confirm($id);
        $task = $this->service(OnlinePaymentsTask::class);
        $task->run();
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));

        // Hours past what an unpaid page is asked for: money in keeps it asked.
        Carbon::setTestNow(now()->addMinutes(60)->addHours(ScheduleSettings::LATE_HOURS + 1));
        $task->run();
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->coins->pay($id);
        Carbon::setTestNow(now()->addMinutes(ScheduleSettings::LATE_CHECK_MINUTES + 1));
        $task->run();
        self::assertSame([PaymentStatus::Paid, OrderStatus::Fulfilled], [$payment->refresh()->status, $payment->order->status]);
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** What CoinPayments answers is held to the payment asked about: with money on it support's, without it no word of it. */
    public function testAnAnswerOfAnotherPaymentIsNeverTakenForThisOne(): void
    {
        $others = [
            'another invoice' => ['id' => '99999999-0000-4000-8000-000000000000'],
            'another currency' => ['currency' => ['id' => '5195']],
            'no currency' => ['currency' => null],
            'fewer dollars' => ['amount' => ['total' => '0.10']],
            'more dollars' => ['amount' => ['total' => '5000.00']],
            'a total it cannot be read from' => ['amount' => ['total' => 'half']],
            'no total' => ['amount' => null],
        ];
        $n = 0;
        foreach ($others as $case => $said) {
            $payment = $this->topUp((string) (50_000 + 1_000 * ++$n))->payment()->refresh();
            $id = (string) $payment->reference;
            $own = $this->coins->answers[$id];

            foreach (['unpaid', 'timedOut', 'cancelled'] as $state) {
                $this->coins->answers[$id] = $said + ['status' => $state] + $own;
                $this->assertAskedAgain($payment, 'CoinPayments answered about invoice', "{$case}, {$state}");
            }

            $this->coins->pay($id);
            $this->coins->answers[$id] = $said + $this->coins->answers[$id];
            try {
                $this->service(OnlinePayments::class)->check($payment);
                self::fail("{$case}: paid");
            } catch (GatewayUnavailableException $e) {
                self::assertTrue($e->held, $case);
                self::assertStringContainsString("not payment #{$payment->id}'s invoice {$id}, {$payment->currency_amount} of currency 5057 (USD)", $e->detail, $case);
            }
            $this->assertHeldUnder(PaymentService::NOTE_HELD, $payment);
        }
        self::assertSame('0.00', $this->customer->balance());
    }

    /** Money on another payment's answer CoinPayments has not credited in a coin it names: the hold says nothing confirmed it. */
    public function testAnAnswerOfAnotherPaymentWithMoneyNotConfirmedIsHeldSayingSo(): void
    {
        $usdt = FakeCoinPayments::payment('confirmed', '0.5');
        $answers = [
            'seen' => ['pending', [$usdt], PaymentService::NOTE_HELD_UNCONFIRMED],
            'confirmed, not credited' => ['paid', [$usdt], PaymentService::NOTE_HELD_UNCONFIRMED],
            'a part of it' => ['unpaid', [$usdt], PaymentService::NOTE_HELD_UNCONFIRMED],
            'closed with it' => ['timedOut', [FakeCoinPayments::payment('timedOutWaitingRefund', '0.5')], PaymentService::NOTE_HELD_UNCONFIRMED],
            'credited in no coin named' => ['completed', [], PaymentService::NOTE_HELD_UNCONFIRMED],
            'credited in the test coin' => ['completed', [FakeCoinPayments::payment('completed', '0.5', FakeCoinPayments::LTCT)], PaymentService::NOTE_HELD_UNCONFIRMED],
            'credited, then refunded' => ['completed', [FakeCoinPayments::payment('refunded', '0.5')], PaymentService::NOTE_HELD_UNCONFIRMED],
            'credited, its money going back' => ['completed', [FakeCoinPayments::payment('timedOutWaitingRefund', '0.5')], PaymentService::NOTE_HELD_MONEY_BACK],
        ];
        $n = 0;
        foreach ($answers as [$state, $payments, $note]) {
            $payment = $this->topUp((string) (50_000 + 1_000 * ++$n))->payment()->refresh();
            $id = (string) $payment->reference;
            $this->coins->answers[$id] = ['status' => $state, 'payments' => $payments, 'amount' => ['total' => '5000.00']] + $this->coins->answers[$id];
            $this->assertHeldFor($payment, 'CoinPayments answered about invoice', $note);
        }
    }

    /** Dollars are compared by what they are worth, however CoinPayments writes their zeros. */
    public function testTheTotalIsReadAsWritten(): void
    {
        foreach (['50000' => '0.5', '200000' => '2.00000000', '3333000' => '33.33', '300000' => 3] as $toman => $said) {
            $payment = $this->topUp((string) $toman)->payment()->refresh();
            $this->coins->pay((string) $payment->reference);
            $this->coins->answers[(string) $payment->reference]['amount'] = ['total' => $said];
            self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment), (string) $payment->currency_amount);
        }
    }

    /** CoinPayments' test coin is free and completes a live account's invoice: no money, known by its symbol. */
    public function testAnInvoicePaidInTheTestCoinAloneIsNeitherDeliveredNorHeld(): void
    {
        $this->reportGroup();
        $logs = $this->logs();
        $online = $this->service(OnlinePayments::class);
        $coins = [
            'as CoinPayments names it' => FakeCoinPayments::payment('completed', '0.5', FakeCoinPayments::LTCT),
            'its id a number' => ['paymentCurrencyId' => 1002] + FakeCoinPayments::payment('completed', '0.5', FakeCoinPayments::LTCT),
            'another id, its symbol' => FakeCoinPayments::payment('completed', '0.5', ['2002', 'LTCT']),
            'its symbol in small letters' => FakeCoinPayments::payment('completed', '0.5', ['2002', 'ltct']),
            'no id, its symbol' => ['paymentCurrencyId' => null] + FakeCoinPayments::payment('completed', '0.5', FakeCoinPayments::LTCT),
        ];
        $n = 0;
        foreach ($coins as $case => $sent) {
            $toman = (string) (50_000 + 1_000 * ++$n);
            $payment = $this->topUp($toman)->payment()->refresh();
            $id = (string) $payment->reference;

            // On its chain, then confirmed: no money in.
            foreach (['pending', 'paid', 'unpaid'] as $state) {
                $this->coins->answers[$id] = ['status' => $state, 'payments' => [['state' => 'confirmed'] + $sent]] + $this->coins->answers[$id];
                self::assertSame(OnlineState::Waiting, $online->check($payment), "{$case}, {$state}");
                self::assertFalse(OnlinePayments::hasMoneyIn($payment->refresh()), "{$case}, {$state}");
            }

            $this->coins->answers[$id] = ['status' => 'completed', 'payments' => [$sent]] + $this->coins->answers[$id];
            self::assertSame(OnlineState::Closed, $online->check($payment), $case);
            self::assertSame([PaymentStatus::Failed, false], [$payment->refresh()->status, OnlinePayments::isHeld($payment)], $case);
            self::assertTrue($logs->hasWarningThatContains("CoinPayments' invoice {$id} of payment #{$payment->id} was paid in its test coin (LTCT) alone"), $case);
            self::assertNotSame($payment->id, $this->topUp($toman)->payment()->id, "{$case}: the customer may pay again");
        }
        self::assertTrue($logs->hasWarningThatContains('switch LTCT off in CoinPayments\' Payment Settings'));
        self::assertSame(['0.00', 0], [$this->customer->balance(), ReportMessage::query()->where('topic', Topic::Errors->value)->count()], 'nothing delivered, no word of money');
    }

    /** Timed out or cancelled, what CoinPayments sends back is the test coin: the payment closes as one nothing came on. */
    public function testAnInvoiceClosedWithTheTestCoinAloneOnItHoldsNothing(): void
    {
        foreach (['timedOut' => 'timedOutWaitingRefund', 'cancelled' => 'cancelledRefundProcessed'] as $state => $refund) {
            $payment = $this->topUp('50000')->payment()->refresh();
            $id = (string) $payment->reference;
            $this->coins->answers[$id] = ['status' => $state, 'payments' => [FakeCoinPayments::payment($refund, '0.5', FakeCoinPayments::LTCT)]] + $this->coins->answers[$id];
            Carbon::setTestNow(now()->addMinutes(61));
            self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment), $state);
            self::assertSame(PaymentService::NOTE_LINK_CLOSED, $payment->refresh()->note, $state);
        }
    }

    public function testTheTestCoinBesideARealOneIsHeldUnconfirmedUnlessItWasNeverSent(): void
    {
        $payment = $this->topUp('60000')->payment()->refresh();
        $this->coins->pay((string) $payment->reference);
        $this->coins->answers[(string) $payment->reference]['payments'] = [FakeCoinPayments::payment('completed', '0.5', FakeCoinPayments::LTCT), FakeCoinPayments::payment('completed', '0.1')];
        $this->assertHeldFor($payment, 'its test coin (LTCT), which is worth nothing, beside a real one (0.5 LTCT, completed, 0.1 USDT.TRC20, completed)');

        // Picked and never sent, then paid in a real coin: the real coin's.
        $real = $this->topUp('70000')->payment()->refresh();
        $this->coins->pay((string) $real->reference);
        $this->coins->answers[(string) $real->reference]['payments'] = [FakeCoinPayments::payment('created', '0', FakeCoinPayments::LTCT), FakeCoinPayments::payment('completed', '0.7')];
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($real));
        self::assertSame('70000.00', $this->customer->balance());
    }

    /** Without its coin named — or with the test coin's id and not its symbol —, «completed» may be the test coin's or not. */
    public function testAnInvoiceCompletedInACoinItDoesNotNameIsHeldUnconfirmed(): void
    {
        $unnamed = [
            'no payment' => [],
            'null' => null,
            'no coin' => [['paymentCurrencyId' => null] + FakeCoinPayments::payment('completed', '0.5')],
            'two coins at once' => [FakeCoinPayments::payment('completed', '0.5', ['1002', 'USDT.TRC20'])],
            'the test coin\'s id, a blank symbol' => [FakeCoinPayments::payment('completed', '0.5', ['1002', ''])],
            'the test coin\'s id alone' => [['paymentCurrencyId' => 1002, 'paymentCurrencySymbol' => null] + FakeCoinPayments::payment('completed', '0.5')],
        ];
        $n = 0;
        foreach ($unnamed as $payments) {
            $payment = $this->topUp((string) (50_000 + 1_000 * ++$n))->payment()->refresh();
            $this->coins->pay((string) $payment->reference);
            $this->coins->answers[(string) $payment->reference]['payments'] = $payments;
            $this->assertHeldFor($payment, 'without saying in which coin');
        }

        $left = $this->topUp('60000')->payment()->refresh();
        $this->coins->pay((string) $left->reference);
        unset($this->coins->answers[(string) $left->reference]['payments']);
        $this->assertHeldFor($left, 'without saying in which coin');
    }

    /** «refunded» may be all its money gone back or an overpayment's excess alone: not delivered, nor called money on its way back. */
    public function testACompletedInvoiceWithARefundedPaymentIsHeldUnconfirmed(): void
    {
        $sets = [
            [FakeCoinPayments::payment('refunded', '0.5')],
            [FakeCoinPayments::payment('refunded', '0.5'), FakeCoinPayments::payment('timedOutRefundProcessed', '0.1')],
        ];
        foreach ($sets as $n => $payments) {
            $payment = $this->topUp((string) (50_000 + 1_000 * $n))->payment()->refresh();
            $this->coins->pay((string) $payment->reference);
            $this->coins->answers[(string) $payment->reference]['payments'] = $payments;
            $this->assertHeldFor($payment, 'refunded the customer all of it, or only what was paid over the sum');
        }
        self::assertSame('0.00', $this->customer->balance());
    }

    /** Timed out or cancelled, a payment's money goes back whole: never delivered for, though its invoice says completed. */
    public function testACompletedInvoiceWhoseMoneyAllWentBackIsHeldAsMoneyOnItsWayBack(): void
    {
        $refunds = ['timedOutWaitingRefund', 'cancelledWaitingRefund', 'timedOutRefundProcessed', 'cancelledRefundProcessed'];
        foreach ($refunds as $n => $state) {
            $payment = $this->topUp((string) (50_000 + 1_000 * $n))->payment()->refresh();
            $this->coins->pay((string) $payment->reference);
            // The test coin beside it is no money that stayed.
            $this->coins->answers[(string) $payment->reference]['payments'] = [FakeCoinPayments::payment($state, '0.5'), ...($n === 3 ? [FakeCoinPayments::payment('completed', '0.5', FakeCoinPayments::LTCT)] : [])];
            $this->assertHeldFor($payment, 'gave the money on it back to the customer', PaymentService::NOTE_HELD_MONEY_BACK);
        }
        self::assertSame('0.00', $this->customer->balance());

        // One coin's payment given back, another's credited: paid by the other.
        $paid = $this->topUp('80000')->payment()->refresh();
        $this->coins->pay((string) $paid->reference);
        $this->coins->answers[(string) $paid->reference]['payments'] = [FakeCoinPayments::payment('refunded', '0.1'), FakeCoinPayments::payment('completed', '0.8')];
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($paid));
    }

    /** An answer that leaves its payments out has not said that nothing came. */
    public function testAnOpenOrClosedInvoiceWithoutItsPaymentsIsAskedAgain(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        unset($this->coins->answers[$id]['payments']);
        foreach ([0, 61] as $minutes) {
            Carbon::setTestNow(now()->addMinutes($minutes));
            foreach (['unpaid', 'timedOut', 'cancelled', 'deleted'] as $state) {
                $this->coins->answers[$id]['status'] = $state;
                $this->assertAskedAgain($payment, "CoinPayments did not say what was paid on invoice {$id}, " . strtolower($state), "{$state}, {$minutes}");
            }
        }

        // Null is said: none.
        $this->coins->answers[$id]['payments'] = null;
        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment));
    }

    /** A coin picked and never sent may be called waiting for its refund when the hour ends: of exactly nothing, nothing came. */
    public function testARefundOfNothingWaitedForIsNoMoney(): void
    {
        $online = $this->service(OnlinePayments::class);
        $n = 0;
        foreach (['timedOut' => OnlineState::Waiting, 'cancelled' => OnlineState::Closed] as $state => $verdict) {
            foreach (['0', '0.00000000', 0] as $nothing) {
                $payment = $this->topUp((string) (50_000 + 1_000 * ++$n))->payment()->refresh();
                $id = (string) $payment->reference;
                $this->coins->answers[$id] = ['status' => $state, 'payments' => [['actualAmount' => $nothing] + FakeCoinPayments::payment("{$state}WaitingRefund", null)]] + $this->coins->answers[$id];
                self::assertSame($verdict, $online->check($payment), $state);
                self::assertFalse(OnlinePayments::hasMoneyIn($payment->refresh()) || OnlinePayments::isHeld($payment), $state);
            }
        }
    }

    public function testAStateTheShopDoesNotKnowIsAskedAgainAndHeldWithMoneyOnIt(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $this->coins->answers[$id]['status'] = 'frozen';
        $this->assertAskedAgain($payment, "CoinPayments said invoice {$id} is in a state the shop does not know (frozen)");

        $this->coins->pay($id);
        $this->coins->answers[$id]['status'] = 'frozen';
        $this->assertHeldFor($payment, '(frozen) (0.5 USDT.TRC20, completed)');

        // With the test coin alone on it, there is no money to hold.
        $test = $this->topUp('60000')->payment()->refresh();
        $this->coins->pay((string) $test->reference, FakeCoinPayments::LTCT);
        $this->coins->answers[(string) $test->reference]['status'] = 'frozen';
        $this->assertAskedAgain($test, '(frozen)');
    }

    public function testAWrongSecretInstanceOrClockOpensNothingAndSaysWhatToLookAt(): void
    {
        $logs = $this->logs();
        $refused = 'CoinPayments would not open an invoice (HTTP 401) — one of these, CoinPayments does not say which';
        foreach ([$this->coinPaymentsMethod('secret', secret: 'not-the-secret'), $this->coinPaymentsMethod('instance', instance: 'b')] as $n => $wrong) {
            self::assertSame(CheckoutOutcome::Refused, $this->topUp((string) (50_000 + 1_000 * $n), $wrong)->outcome, $wrong->label);
        }
        foreach ([61, -61] as $n => $seconds) {
            $this->coins->clockAhead($seconds);
            self::assertSame(CheckoutOutcome::Refused, $this->topUp((string) (60_000 + 1_000 * $n))->outcome, "{$seconds} seconds");
        }
        self::assertCount(4, array_filter($logs->getRecords(), static fn($record): bool => str_contains((string) ($record->context['detail'] ?? ''), $refused)));
        self::assertSame([], $this->coins->invoices);

        $this->coins->clockAhead(60);
        self::assertSame(CheckoutOutcome::Link, $this->topUp('70000')->outcome, 'a minute apart is taken');
    }

    public function testAShopAddressWithoutHttpsOpensNothing(): void
    {
        $this->config(['app.url' => 'http://shop.example']);
        $logs = $this->logs();

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000')->outcome);
        self::assertTrue($logs->hasWarningThatContains('APP_URL must start with https://'));
        self::assertSame([], $this->coins->calls);
    }

    public function testCoinPaymentsOutOfReachChangesNothing(): void
    {
        $payment = $this->topUp('40000')->payment()->refresh();
        $this->coins->down();
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('60000')->outcome);
        $page = $this->browse($payment);
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('نتیجه پرداخت هنوز معلوم نیست', (string) $page->getBody());
        self::assertSame(503, $this->notify($payment, 'InvoiceCompleted')->getStatusCode(), 'CoinPayments sends it again');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->coins->up();
        $this->coins->pay((string) $payment->reference);
        self::assertSame(['paid' => true], $this->decode($this->notify($payment, 'InvoiceCompleted')));
    }

    /** An invoice its own account no longer finds: CoinPayments' 404 is no word that nothing was paid. */
    public function testAnInvoiceCoinPaymentsDoesNotFindIsNeverClosedAsUnpaid(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $kept = $this->coins->invoices;
        $this->coins->invoices = [];
        $this->assertAskedAgain($payment, "CoinPayments did not say what came of invoice {$id} (HTTP 404) — CoinPayments knows no such invoice under this account");

        $this->coins->invoices = $kept;
        $this->coins->pay($id);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
    }

    /** Opened under one account, its method now another's: never asked with it, its page never shown again, and held should the shop give up on it. */
    public function testAPaymentOfAnotherAccountIsNotAskedAndIsHeldWhenGivenUpOn(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $this->coins->pay($id);
        $this->setConfig('b', FakeCoinPayments::OTHER_CLIENT, FakeCoinPayments::OTHER_SECRET);
        $this->assertAskedAgain($payment->load('method'), "Payment #{$payment->id} was opened under another CoinPayments account (client id or instance)");
        self::assertSame([], $this->coins->asks($id), 'nothing asked');
        self::assertTrue(OnlinePayments::foundMoved($payment));

        // The old account put back: settled.
        $this->setConfig('a', FakeCoinPayments::CLIENT, FakeCoinPayments::SECRET);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment->refresh()->load('method')));
        self::assertSame('50000.00', $this->customer->balance());

        $left = $this->topUp('60000')->payment()->refresh();
        $this->setConfig('b', FakeCoinPayments::OTHER_CLIENT, FakeCoinPayments::OTHER_SECRET);
        self::assertNotSame($left->id, $this->topUp('60000')->payment()->id, 'its page is not shown under the other account');
        Carbon::setTestNow(now()->addMinutes(60)->addHours(ScheduleSettings::LATE_HOURS)->addMinute());
        $this->service(OnlinePaymentsTask::class)->run();
        $this->assertHeldUnder(PaymentService::NOTE_HELD_UNCONFIRMED, $left);
    }

    private function assertAskedAgain(Payment $payment, string $detail, string $case = ''): void
    {
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail("taken for CoinPayments' word of it: {$case}");
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held, "{$case}: {$e->detail}");
            self::assertStringContainsString($detail, $e->detail, $case);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status, $case);
    }

    /** Asked about, the payment is support's, for `$why`, under `$note`: not confirmed by CoinPayments, unless another is named. */
    private function assertHeldFor(Payment $payment, string $why, string $note = PaymentService::NOTE_HELD_UNCONFIRMED): void
    {
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail("delivered: {$why}");
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held, $e->detail);
            self::assertStringContainsString($why, $e->detail);
        }
        $this->assertHeldUnder($note, $payment);
    }

    private function topUp(string $amount, ?PaymentMethod $method = null): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method ?? $this->method, OrderType::WalletTopUp, $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $amount, $key));
    }

    /** The owner saves the method with that account. */
    private function setConfig(string $instance, string $clientId, string $secret): void
    {
        $driver = $this->service(GatewayRegistry::class)->find('coinpayments') ?? throw new \LogicException('CoinPayments is not registered.');
        $this->method->forceFill(['config' => $this->service(MethodSettings::class)->write($driver, ['instance' => $instance, 'client_id' => $clientId, 'client_secret' => $secret])])->save();
    }

    /** The customer's browser back at the payment's callback address. */
    private function browse(Payment $payment): ResponseInterface
    {
        return $this->send('GET', $this->callbackPath($payment), null, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
    }

    /** CoinPayments' notice of the invoice, posted to the payment's callback address. */
    private function notify(Payment $payment, string $type): ResponseInterface
    {
        return $this->send('POST', $this->callbackPath($payment), $this->coins->notice((string) $payment->invoice['invoice_id'], $type));
    }

    private function callbackPath(Payment $payment): string
    {
        return (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH);
    }
}
