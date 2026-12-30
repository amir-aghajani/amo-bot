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
use Tests\Support\FakeOxaPay;

/**
 * OxaPay, an online gateway for crypto: a checkout opens an invoice in US dollars at the shop's rate, saying itself what
 * the merchant's dashboard would else decide (no shortfall taken for paid); its notices and the customer's return come to
 * the payment's own address and only make the shop ask about the track id it was given: paid settles the order once;
 * new, waiting and paying wait, money in once a transaction is on it, and so does an expired invoice whose money is being
 * confirmed; underpaid, an acceptance by hand, a refund under way, or an expired invoice with other money on it is held
 * for support, its note saying the money was confirmed only where OxaPay says so; expired or refunded closes; a "paid" of
 * another track id, order, currency or price — or with a shortfall allowed on it — is held; a test invoice is closed
 * unasked once the method is live, and a payment opened under another key is not asked about, but held.
 */
final class OxaPayPaymentsTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $method;
    private FakeOxaPay $oxa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->oxa = $this->oxaPay();
        $this->customer = $this->customer();
        $this->method = $this->oxaPayMethod();
    }

    public function testACheckoutOpensAnInvoiceInDollarsThatLeavesNothingToTheDashboard(): void
    {
        $result = $this->topUp('123456');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $track = $this->oxa->onlyInvoice();
        self::assertSame("https://pay.oxapay.com/13355044/{$track}", $result->payLink()->url);
        self::assertSame(['123456.00', null, null], [$result->payLink()->amount, $result->payLink()->fee, $result->payLink()->card], 'the order\'s own sum');
        self::assertSame(now()->addMinutes(60)->getTimestamp(), $result->payLink()->expiresAt?->getTimestamp());

        $payment = $result->payment()->refresh();
        $invoices = $this->service(OnlineInvoices::class);
        self::assertSame([
            'amount' => 1.24,
            'currency' => 'USD',
            'lifetime' => 60,
            'under_paid_coverage' => 0,
            'mixed_payment' => false,
            'fee_paid_by_payer' => 0,
            'callback_url' => $invoices->callbackUrl($payment),
            'return_url' => $invoices->callbackUrl($payment),
            'order_id' => $invoices->orderId($payment),
            'description' => sprintf("سفارش \u{200E}#%d", $payment->order_id),
            'sandbox' => false,
        ], $this->oxa->invoices[$track]['body'], 'in dollars at the shop\'s rate, a cent rounded up');
        self::assertSame(FakeOxaPay::KEY, $this->oxa->calls[0]['key'], 'the key in merchant_api_key');
        self::assertSame([$track, PaymentStatus::Pending], [$payment->reference, $payment->status]);
        self::assertSame(['track_id' => $track, 'ref' => $invoices->orderId($payment), 'usd' => '1.24', 'sandbox' => false, 'credential_print' => $this->service(GatewayRegistry::class)->credentialPrint($this->method)], $payment->invoice);
        self::assertSame([Currency::USD, '1.24', '100000'], [$payment->currency, $payment->currency_amount, $payment->currency_rate]);

        // Tapped again: the same page.
        self::assertSame($payment->id, $this->topUp('123456')->payment()->id);
        self::assertCount(1, $this->oxa->invoices);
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
        $track = $this->oxa->onlyInvoice();

        // Back before paying: OxaPay is asked, and says new.
        self::assertStringContainsString('هنوز تایید نشده است', (string) $this->browse($payment)->getBody());
        self::assertCount(1, $this->oxa->asks($track));

        // A notice saying paid, unsigned, while OxaPay says it waits: OxaPay's word, not the notice's.
        self::assertSame(['paid' => false], $this->decode($this->notify($payment, 'paid')));
        self::assertSame([PaymentStatus::Pending, '0.00'], [$payment->refresh()->status, $this->customer->balance()]);

        $this->oxa->send($track);
        self::assertSame(['paid' => false], $this->decode($this->notify($payment, 'paying')));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()), 'on its chain, being confirmed: money in');

        $this->oxa->pay($track);
        self::assertSame(['paid' => true], $this->decode($this->notify($payment, 'paid')));
        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, $track, OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status]);
        self::assertSame('50000.00', $this->customer->balance(), 'the order\'s own sum');

        // Sent again, as OxaPay does up to five times, and the customer back: nothing twice.
        $asks = count($this->oxa->asks($track));
        self::assertSame(['paid' => true], $this->decode($this->notify($payment, 'paid')));
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment)->getBody());
        self::assertSame('50000.00', $this->customer->balance());
        self::assertCount($asks, $this->oxa->asks($track), 'nothing left to ask');
    }

    /** The callback's address is signed for its payment: a notice to a guessed one neither asks nor settles. */
    public function testANoticeToAForgedAddressSettlesNothing(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = $this->oxa->onlyInvoice();
        $this->oxa->pay($track);

        $forged = "/payments/callback/{$payment->id}/" . str_repeat('0', 40);
        self::assertSame(404, $this->send('POST', $forged, $this->oxa->notice($track, 'paid'))->getStatusCode());
        self::assertSame([[], PaymentStatus::Pending], [$this->oxa->asks($track), $payment->refresh()->status]);
    }

    /** Two asks that both read the payment unpaid: the second reads it afresh in its turn, and it is settled once. */
    public function testTwoAsksOfOnePaymentSettleItOnce(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->oxa->pay((string) $payment->reference);
        [$one, $other] = [$payment, Payment::query()->with('method')->findOrFail($payment->id)];

        $online = $this->service(OnlinePayments::class);
        self::assertSame([OnlineState::Paid, OnlineState::Paid], [$online->check($one), $online->check($other)]);
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** In whatever case its answer writes the state: OxaPay writes «paid» in its answers and «Paid» in its notices. */
    public function testEachStateComesToWhatItMeansForTheShop(): void
    {
        $cases = [
            'waiting' => [fn(string $track) => $this->oxa->payments[$track]['status'] = 'waiting', PaymentStatus::Pending, null],
            'paying, nothing sent yet' => [fn(string $track) => $this->oxa->payments[$track]['status'] = 'paying', PaymentStatus::Pending, null],
            'paying' => [fn(string $track) => $this->oxa->send($track), PaymentStatus::Pending, null],
            'paid' => [fn(string $track) => $this->oxa->pay($track), PaymentStatus::Paid, null],
            'underpaid' => [fn(string $track) => $this->oxa->payShort($track), PaymentStatus::Pending, PaymentService::NOTE_HELD],
            'manual_accept' => [fn(string $track) => $this->oxa->accept($track), PaymentStatus::Pending, PaymentService::NOTE_HELD],
            'refunding' => [fn(string $track) => $this->oxa->refunding($track), PaymentStatus::Pending, PaymentService::NOTE_HELD_MONEY_BACK],
            'refunded' => [fn(string $track) => $this->oxa->refund($track), PaymentStatus::Failed, null],
            'expired' => [fn(string $track) => $this->oxa->expire($track), PaymentStatus::Failed, null],
            'expired with money' => [function (string $track): void {
                $this->oxa->payShort($track);
                $this->oxa->expire($track);
            }, PaymentStatus::Pending, PaymentService::NOTE_HELD_UNCONFIRMED],
            'expired, its money being confirmed' => [function (string $track): void {
                $this->oxa->send($track);
                $this->oxa->expire($track);
            }, PaymentStatus::Pending, null],
        ];
        $n = 0;
        $paid = 0;
        foreach (['strtolower', 'ucfirst', 'strtoupper'] as $written) {
            foreach ($cases as $case => [$move, $status, $note]) {
                $sum = 50_000 + 1_000 * ++$n;
                $payment = $this->topUp((string) $sum)->payment()->refresh();
                $track = (string) $payment->reference;
                $move($track);
                $said = $written((string) $this->oxa->payments[$track]['status']);
                $this->oxa->payments[$track]['status'] = $said;
                $held = false;
                try {
                    $this->service(OnlinePayments::class)->check($payment);
                } catch (GatewayUnavailableException $e) {
                    $held = $e->held;
                }
                if ($note !== null) {
                    $this->assertHeldUnder($note, $payment);
                }

                $payment->refresh();
                self::assertSame([$status, $note !== null, $note !== null], [$payment->status, OnlinePayments::isHeld($payment), $held], "{$case}, «{$said}»");
                self::assertSame(in_array($case, ['paying', 'expired, its money being confirmed'], true), OnlinePayments::hasMoneyIn($payment), "{$case}, «{$said}»: money in only once a transaction is on it, and not yet held or settled");
                $paid += $case === 'paid' ? $sum : 0;
            }
        }
        self::assertSame("{$paid}.00", $this->customer->balance(), 'the paid ones alone');
    }

    public function testAPaymentMadeShortIsHeldAndSaidToTheReportGroup(): void
    {
        $this->reportGroup();
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = (string) $payment->reference;
        $this->oxa->payShort($track);

        // OxaPay's notice of it is told nothing will come of calling again; the customer, that support has it.
        self::assertSame(['paid' => false], $this->decode($this->notify($payment, 'underpaid')));
        $payment->refresh();
        self::assertSame("OxaPay's payment {$track} was paid short (0.2 USDT): support decides on payment #{$payment->id}", $payment->invoice['held']);
        self::assertSame(1, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
        self::assertSame([PaymentStatus::Pending, '0.00'], [$payment->status, $this->customer->balance()]);

        // Accepted by hand in OxaPay's dashboard after: support's still, never delivered by itself.
        $this->oxa->accept($track);
        Carbon::setTestNow(now()->addMinutes(5));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame([PaymentStatus::Pending, '0.00'], [$payment->refresh()->status, $this->customer->balance()]);
    }

    /** Sent in time and confirmed after the page closed: still the customer's money, by the shop's own asking. */
    public function testMoneyConfirmedAfterItsPageClosedIsSettledByTheTask(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = (string) $payment->reference;
        $this->oxa->send($track);
        $task = $this->service(OnlinePaymentsTask::class);
        $task->run();
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));

        // Hours past what an unpaid page is asked for: money in keeps it asked.
        Carbon::setTestNow(now()->addMinutes(60)->addHours(ScheduleSettings::LATE_HOURS + 1));
        $task->run();
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->oxa->pay($track);
        Carbon::setTestNow(now()->addMinutes(ScheduleSettings::LATE_CHECK_MINUTES + 1));
        $task->run();
        self::assertSame([PaymentStatus::Paid, OrderStatus::Fulfilled], [$payment->refresh()->status, $payment->order->status]);
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** Sent in time, its page over before its chain confirmed it: OxaPay may yet say paid, so the shop goes on asking. */
    public function testAnExpiredInvoiceWithMoneyBeingConfirmedIsAskedOnUntilItIsPaidOrTheReviewHoursEnd(): void
    {
        $task = $this->service(OnlinePaymentsTask::class);
        [$confirmed, $never] = [$this->topUp('50000')->payment()->refresh(), $this->topUp('60000')->payment()->refresh()];
        foreach ([$confirmed, $never] as $payment) {
            $this->oxa->send((string) $payment->reference);
            $this->oxa->expire((string) $payment->reference);
        }

        // Hours past what a page with nothing on it is asked for.
        Carbon::setTestNow(now()->addMinutes(60)->addHours(ScheduleSettings::LATE_HOURS + 1));
        $task->run();
        foreach ([$confirmed, $never] as $payment) {
            self::assertSame([PaymentStatus::Pending, true, false], [$payment->refresh()->status, OnlinePayments::hasMoneyIn($payment), OnlinePayments::isHeld($payment)]);
        }

        $this->oxa->pay((string) $confirmed->reference);
        Carbon::setTestNow(now()->addMinutes(ScheduleSettings::LATE_CHECK_MINUTES + 1));
        $task->run();
        self::assertSame([PaymentStatus::Paid, '50000.00'], [$confirmed->refresh()->status, $this->customer->balance()]);

        Carbon::setTestNow(now()->addHours(ScheduleSettings::REVIEW_HOURS));
        $task->run();
        $this->assertHeldUnder(PaymentService::NOTE_UNSETTLED, $never);
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** Expired unpaid, then reopened in OxaPay's dashboard and paid while the shop still asks: settled all the same. */
    public function testAnExpiredInvoicePaidAfterAllIsSettled(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = (string) $payment->reference;
        $this->oxa->expire($track);
        $online = $this->service(OnlinePayments::class);
        self::assertSame(OnlineState::Closed, $online->check($payment));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);

        $this->oxa->pay($track);
        self::assertSame(OnlineState::Paid, $online->check($payment));
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** What OxaPay answers is held to the payment asked about: with money on it support's, without it no word of it. */
    public function testAnAnswerOfAnotherPaymentIsNeverTakenForThisOne(): void
    {
        $others = [
            'another track id' => ['track_id' => '999'],
            'another order' => ['order_id' => 'amo-999-abcdef'],
            'no order' => ['order_id' => null],
            'another currency' => ['currency' => 'TRX'],
            'fewer dollars' => ['amount' => 0.1],
            'a price it cannot be read from' => ['amount' => 'half'],
        ];
        $n = 0;
        foreach ($others as $case => $said) {
            $payment = $this->topUp((string) (50_000 + 1_000 * ++$n))->payment()->refresh();
            $track = (string) $payment->reference;
            $own = $this->oxa->payments[$track];

            foreach (['new', 'expired', 'refunded'] as $state) {
                $this->oxa->payments[$track] = $said + ['status' => $state] + $own;
                $this->assertAskedAgain($payment, 'OxaPay answered about track id', "{$case}, {$state}");
            }

            $this->oxa->pay($track);
            $this->oxa->payments[$track] = $said + $this->oxa->payments[$track];
            try {
                $this->service(OnlinePayments::class)->check($payment);
                self::fail("{$case}: paid");
            } catch (GatewayUnavailableException $e) {
                self::assertTrue($e->held, $case);
                self::assertStringContainsString("not payment #{$payment->id}'s track id {$track}, order {$own['order_id']}, " . $payment->currency_amount . ' USD', $e->detail, $case);
            }
            $this->assertHeldUnder(PaymentService::NOTE_HELD, $payment);
        }
        self::assertSame('0.00', $this->customer->balance());
    }

    /** A hold of an answer that does not fit says the money was confirmed only where the state says so. */
    public function testAnAnswerThatDoesNotFitIsHeldAsWhatItsStateSaysOfTheMoney(): void
    {
        $notes = [
            'paid' => PaymentService::NOTE_HELD,
            'underpaid' => PaymentService::NOTE_HELD,
            'manual_accept' => PaymentService::NOTE_HELD,
            'refunding' => PaymentService::NOTE_HELD_MONEY_BACK,
            'refunded' => PaymentService::NOTE_HELD_MONEY_BACK,
            'new' => PaymentService::NOTE_HELD_UNCONFIRMED,
            'waiting' => PaymentService::NOTE_HELD_UNCONFIRMED,
            'paying' => PaymentService::NOTE_HELD_UNCONFIRMED,
            'expired' => PaymentService::NOTE_HELD_UNCONFIRMED,
            'frozen' => PaymentService::NOTE_HELD_UNCONFIRMED,
        ];
        $n = 0;
        foreach ($notes as $state => $note) {
            $payment = $this->topUp((string) (50_000 + 1_000 * ++$n))->payment()->refresh();
            $track = (string) $payment->reference;
            $this->oxa->send($track);
            $this->oxa->payments[$track] = ['status' => $state, 'order_id' => 'amo-999-abcdef'] + $this->oxa->payments[$track];
            try {
                $this->service(OnlinePayments::class)->check($payment);
                self::fail("{$state}: taken for this payment's");
            } catch (GatewayUnavailableException $e) {
                self::assertTrue($e->held, $state);
            }
            $this->assertHeldUnder($note, $payment);
        }
    }

    /** Dollars OxaPay answers as a JSON number — or as text — are read as written: a price in full is never a cent short. */
    public function testTheDollarsAskedAreReadAsWritten(): void
    {
        foreach (['3333000' => 33.33, '803000' => 8.03, '123457000' => 1234.57, '200000' => 2, '199999900' => '1999.9990', '30000' => '0.30'] as $toman => $said) {
            $payment = $this->topUp((string) $toman)->payment()->refresh();
            $this->oxa->pay((string) $payment->reference);
            $this->oxa->payments[(string) $payment->reference]['amount'] = $said;
            if ($said === '1999.9990') {
                // $1,999.999 for $2,000.00: a tenth of a cent short is short.
                try {
                    $this->service(OnlinePayments::class)->check($payment);
                    self::fail('fewer dollars than asked');
                } catch (GatewayUnavailableException $e) {
                    self::assertTrue($e->held);
                }

                continue;
            }
            self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment), (string) $payment->currency_amount);
        }
    }

    /** The shop asks for no shortfall; an answer saying one was allowed all the same means "paid" may be less than asked. */
    public function testAPaidInvoiceWithAShortfallAllowedOnItIsHeld(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = (string) $payment->reference;
        $this->oxa->pay($track);
        $this->oxa->payments[$track]['under_paid_coverage'] = 20;

        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('paid, perhaps a fifth short');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString('with a shortfall of 20% allowed on it', $e->detail);
        }

        // A value of any length is cut in what is kept of the hold, as every other OxaPay writes.
        $payment = $this->topUp('55000')->payment()->refresh();
        $this->oxa->pay((string) $payment->reference);
        $this->oxa->payments[(string) $payment->reference]['under_paid_coverage'] = str_repeat('x', 5_000);
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('paid, with a shortfall nobody can read');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertLessThan(500, strlen($e->detail));
        }

        foreach ([0.0, '0', '0.00', null] as $n => $none) {
            $payment = $this->topUp((string) (60_000 + 1_000 * $n))->payment()->refresh();
            $this->oxa->pay((string) $payment->reference);
            $this->oxa->payments[(string) $payment->reference]['under_paid_coverage'] = $none;
            self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment), (string) json_encode($none));
        }
    }

    public function testAStateTheShopDoesNotKnowIsAskedAgainAndHeldWithMoneyOnIt(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = (string) $payment->reference;
        $this->oxa->payments[$track]['status'] = 'frozen';
        $this->assertAskedAgain($payment, "OxaPay said payment {$track} is in a state the shop does not know (frozen)");

        $this->oxa->pay($track);
        $this->oxa->payments[$track]['status'] = 'frozen';
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('money in a state nobody knows');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString('(frozen) (0.5 USDT)', $e->detail);
        }
        $this->assertHeldUnder(PaymentService::NOTE_HELD_UNCONFIRMED, $payment);
    }

    /**
     * A failed transaction is no money; one being confirmed is money still on its way, whatever is beside it; one that
     * cannot be read is never taken for nothing.
     */
    public function testWhatCountsAsMoneyOnAnExpiredInvoice(): void
    {
        $online = $this->service(OnlinePayments::class);
        foreach ([null, [], [['status' => 'Failed', 'amount' => 0.5, 'currency' => 'USDT']]] as $n => $nothing) {
            $payment = $this->topUp((string) (50_000 + 1_000 * $n))->payment()->refresh();
            $this->oxa->expire((string) $payment->reference);
            $this->oxa->payments[(string) $payment->reference]['txs'] = $nothing;
            self::assertSame(OnlineState::Closed, $online->check($payment), (string) json_encode($nothing));
        }

        $confirming = ['status' => 'Confirming', 'amount' => 0.5, 'currency' => 'USDT'];
        foreach ([[$confirming], [['status' => 'failed'], $confirming], [['status' => 'confirmed'] + $confirming, $confirming]] as $n => $coming) {
            $payment = $this->topUp((string) (70_000 + 1_000 * $n))->payment()->refresh();
            $this->oxa->expire((string) $payment->reference);
            $this->oxa->payments[(string) $payment->reference]['txs'] = $coming;
            self::assertSame(OnlineState::Waiting, $online->check($payment), (string) json_encode($coming));
            self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));
        }

        foreach (['7f3a9c1e', ['7f3a9c1e'], [['tx_hash' => '7f3a9c1e']], [['status' => 'failed'], ['status' => 'confirmed', 'amount' => 0.5, 'currency' => 'USDT']]] as $n => $something) {
            $payment = $this->topUp((string) (60_000 + 1_000 * $n))->payment()->refresh();
            $this->oxa->expire((string) $payment->reference);
            $this->oxa->payments[(string) $payment->reference]['txs'] = $something;
            try {
                $online->check($payment);
                self::fail('closed with something on it: ' . json_encode($something));
            } catch (GatewayUnavailableException $e) {
                self::assertTrue($e->held, (string) json_encode($something));
            }
        }
    }

    public function testATestInvoiceIsMarkedOnThePaymentAndClosedUnaskedOnceTheMethodIsLive(): void
    {
        $online = $this->service(OnlinePayments::class);
        $live = $this->topUp('50000')->payment()->refresh();
        $this->setConfig(sandbox: true);
        $tried = $this->topUp('30000')->payment()->refresh();
        self::assertSame([true, true], [$tried->invoice['sandbox'], $this->oxa->invoices[(string) $tried->reference]['body']['sandbox']]);
        self::assertSame(OnlineState::Waiting, $online->check($tried->load('method')), 'asked while the method is in test mode');

        // One opened live is asked while the owner tries the test mode out: the same key and address know it.
        $this->oxa->pay((string) $live->reference);
        self::assertSame(OnlineState::Paid, $online->check($live->load('method')));

        $this->oxa->pay((string) $tried->reference);
        $this->setConfig(sandbox: false);
        $asks = count($this->oxa->asks((string) $tried->reference));
        self::assertNotSame($tried->id, $this->topUp('30000')->payment()->id, 'nor is its page shown again');
        self::assertSame(OnlineState::Closed, $online->check($tried->refresh()->load('method')));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_OPENED_IN_TEST], [$tried->refresh()->status, $tried->note]);
        self::assertCount($asks, $this->oxa->asks((string) $tried->reference), 'not asked at all');
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testAWrongKeyOrAnOxaPayOutOfReachOpensNothing(): void
    {
        $logs = $this->logs();
        $wrong = $this->oxaPayMethod('OxaPay 2', key: 'AAAAAA-BBBBBB-CCCCCC-DDDDDD');
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000', $wrong)->outcome);
        self::assertTrue($logs->hasWarningThatContains('OxaPay would not open an invoice (HTTP 403, status 401): The provided merchant API key is invalid. Please verify and try again. — the merchant API key is wrong'));

        $payment = $this->topUp('40000')->payment()->refresh();
        $this->oxa->down();
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('60000')->outcome);
        $page = $this->browse($payment);
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('نتیجه پرداخت هنوز معلوم نیست', (string) $page->getBody());
        self::assertSame(503, $this->notify($payment, 'paid')->getStatusCode(), 'OxaPay sends it again');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->oxa->up();
        $this->oxa->pay((string) $payment->reference);
        self::assertSame(['paid' => true], $this->decode($this->notify($payment, 'paid')));
    }

    /** A payment its own key no longer finds: OxaPay's 404 is no word that it was not paid. */
    public function testAPaymentOxaPayDoesNotFindIsNeverClosedAsUnpaid(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = (string) $payment->reference;
        $kept = $this->oxa->invoices;
        $this->oxa->invoices = [];
        $this->assertAskedAgain($payment, "OxaPay did not say what came of payment {$track} (HTTP 404): The requested resource was not found. — OxaPay knows no such payment under this key");

        $this->oxa->invoices = $kept;
        $this->oxa->pay($track);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame('50000.00', $this->customer->balance());
    }

    /**
     * Opened under one key, its method now with another: never asked with it, its page never shown again, and held should
     * the shop give up on it; the old key put back before settles it.
     */
    public function testAPaymentOfAnotherKeyIsNotAskedAndIsHeldWhenGivenUpOn(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = (string) $payment->reference;
        self::assertStringNotContainsString(FakeOxaPay::KEY, (string) json_encode($payment->invoice), 'a fingerprint of the key, never the key');
        $this->oxa->pay($track);
        $this->setConfig(key: FakeOxaPay::OTHER_KEY);
        $this->assertAskedAgain($payment->load('method'), "Payment #{$payment->id} was opened with another OxaPay merchant API key than its method has now");
        self::assertSame([], $this->oxa->asks($track), 'nothing asked');
        self::assertTrue(OnlinePayments::foundMoved($payment));

        $this->setConfig();
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment->refresh()->load('method')));
        self::assertSame('50000.00', $this->customer->balance());

        $left = $this->topUp('60000')->payment()->refresh();
        $this->setConfig(key: FakeOxaPay::OTHER_KEY);
        self::assertNotSame($left->id, $this->topUp('60000')->payment()->id, 'its page is not shown under the other key');
        Carbon::setTestNow(now()->addMinutes(60)->addHours(ScheduleSettings::LATE_HOURS)->addMinute());
        $this->service(OnlinePaymentsTask::class)->run();
        $this->assertHeldUnder(PaymentService::NOTE_HELD_UNCONFIRMED, $left);
        self::assertSame(PaymentStatus::Pending, $left->status, 'not closed');
        self::assertSame([], $this->oxa->asks((string) $left->reference));
    }

    /** Paid on the old key's page, its order then paid on a page of the new key: the old payment never drops out unsaid. */
    /** A test payment is no money: its key changed while the method is still in test mode, it is given up on, never held as one that may have been paid. */
    public function testATestPaymentIsNeverHeldForAKeyChangedSince(): void
    {
        $this->setConfig(sandbox: true);
        $tried = $this->topUp('50000')->payment()->refresh();

        $this->setConfig(key: FakeOxaPay::OTHER_KEY, sandbox: true);
        Carbon::setTestNow(now()->addMinutes(60)->addHours(ScheduleSettings::LATE_HOURS)->addMinute());
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertFalse(OnlinePayments::isHeld($tried->refresh()));
        self::assertSame(PaymentStatus::Failed, $tried->status);

        // Live at last: its order is paid as any.
        $this->setConfig(key: FakeOxaPay::OTHER_KEY);
        $live = $this->topUp('50000')->payment();
        self::assertSame($tried->order_id, $live->order_id);
        self::assertNotSame($tried->id, $live->id);
    }

    public function testAPaymentOfAnotherKeyCancelledByItsOrdersOtherPageIsHeldAndReported(): void
    {
        $this->reportGroup();
        $first = $this->topUp('50000')->payment()->refresh();
        $this->oxa->pay((string) $first->reference);
        $this->setConfig(key: FakeOxaPay::OTHER_KEY);
        $task = $this->service(OnlinePaymentsTask::class);
        $order = $first->order;
        $fresh = $this->service(Checkout::class)->pay($this->customer, $this->method, OrderType::WalletTopUp, '50000', static fn(?OrderKey $key): Order => $order)->payment()->refresh();
        self::assertNotSame($first->id, $fresh->id);
        $this->oxa->pay((string) $fresh->reference);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($fresh->load('method')));
        self::assertSame(PaymentStatus::Cancelled, $first->refresh()->status);

        // An ask while its asks run finds the other key; once they end, it is support's.
        Carbon::setTestNow(now()->addMinutes(5));
        $task->run();
        self::assertSame([true, false], [OnlinePayments::foundMoved($first->refresh()), OnlinePayments::isHeld($first)]);
        Carbon::setTestNow(now()->addMinutes(60)->addHours(ScheduleSettings::LATE_HOURS));
        $task->run();
        $this->assertHeldUnder(PaymentService::NOTE_HELD_UNCONFIRMED, $first);
        self::assertSame(PaymentStatus::Cancelled, $first->status, 'nothing moved but the hold');
        self::assertSame([], $this->oxa->asks((string) $first->reference));
        $reports = ReportMessage::query()->where('topic', Topic::Errors->value)->pluck('text')->all();
        self::assertCount(1, $reports);
        self::assertStringContainsString('با کد یا کلید قبلی درگاه باز شده بود', $reports[0]);
        self::assertSame('50000.00', $this->customer->balance(), 'the new page\'s money only');
    }

    private function assertAskedAgain(Payment $payment, string $detail, string $case = ''): void
    {
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail("taken for OxaPay's word of it: {$case}");
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held, "{$case}: {$e->detail}");
            self::assertStringContainsString($detail, $e->detail, $case);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status, $case);
    }

    private function topUp(string $amount, ?PaymentMethod $method = null): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method ?? $this->method, OrderType::WalletTopUp, $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $amount, $key));
    }

    /** The owner saves the method with that key and test switch. */
    private function setConfig(string $key = FakeOxaPay::KEY, bool $sandbox = false): void
    {
        $driver = $this->service(GatewayRegistry::class)->find('oxapay') ?? throw new \LogicException('OxaPay is not registered.');
        $this->method->forceFill(['config' => $this->service(MethodSettings::class)->write($driver, ['api_key' => $key, 'sandbox' => $sandbox])])->save();
    }

    /** The customer's browser back at the payment's callback address («Return to Website»). */
    private function browse(Payment $payment): ResponseInterface
    {
        return $this->send('GET', $this->callbackPath($payment), null, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
    }

    /** OxaPay's notice of the payment, posted to its callback address. */
    private function notify(Payment $payment, string $state): ResponseInterface
    {
        return $this->send('POST', $this->callbackPath($payment), $this->oxa->notice((string) $payment->invoice['track_id'], $state));
    }

    private function callbackPath(Payment $payment): string
    {
        return (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH);
    }
}
