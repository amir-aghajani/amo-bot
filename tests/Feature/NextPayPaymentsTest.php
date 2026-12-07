<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Forms\Fields\Number;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Drivers\NextPay\NextPayDriver;
use App\Modules\Payments\Drivers\NextPay\NextPayGateway;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\MethodSettings;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Users\Models\User;
use GuzzleHttp\Client;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\FakeNextPay;

/**
 * NextPay, a Shaparak gateway: a checkout asks a token in Toman for the payment's order id, its browser's way back the
 * callback address, and sends the customer to NextPay's page; their return only makes the shop verify — 0 paid (for its
 * order and at least its amount, held otherwise), -1 not yet while its page takes money and closed after, -3 still at
 * the bank, -2 or -4 closed, -24 held, and a code its documentation leaves unexplained on a verify (-25) held too. A key
 * NextPay refuses opens nothing, and an error code on a verify is asked again later, never taken as paid or closed.
 */
final class NextPayPaymentsTest extends HttpTestCase
{
    /** A key of NextPay's shape that it does not know: another gateway's. */
    private const OTHER_KEY = '9e8d7c6b-5a49-4382-a716-0f1e2d3c4b5a';

    private User $customer;
    private PaymentMethod $method;
    private FakeNextPay $nextPay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->nextPay = $this->nextPay();
        $this->customer = $this->customer();
        $this->method = $this->nextPayMethod();
    }

    public function testItIsAnOnlineGatewayOfAKey(): void
    {
        $driver = new NextPayDriver(new Client());
        $described = $driver->describe()->toArray();
        self::assertSame(['nextpay', 'نکست‌پی'], [$described['key'], $described['label']]);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['api_key' => 'secret'], array_column($described['fields'], 'type', 'name'));
        self::assertNull($driver->summary(['api_key' => FakeNextPay::KEY]), 'no test service to say');

        // A note says NextPay's 10 minutes and names both intervals of «بررسی پرداخت‌های آنلاین» as the panel does.
        $labels = array_column(array_map(static fn(Number $field): array => ['name' => $field->name, 'label' => $field->label], array_filter($this->service(ScheduleSettings::class)->timingFields('online_payments'), static fn(object $field): bool => $field instanceof Number)), 'label', 'name');
        $note = implode("\n", array_filter($described['notes'], static fn(string $note): bool => str_contains($note, '۱۰ دقیقه')));
        self::assertStringContainsString('«' . $labels['online_payments_check_minutes'] . '»', $note);
        self::assertStringContainsString('«' . $labels['online_payments_late_check_minutes'] . '»', $note);
    }

    public function testACheckoutAsksATokenInTomanAndSendsTheCustomerToItsPage(): void
    {
        $result = $this->topUp('50000');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $id = $this->nextPay->onlyTransaction();
        $payment = $result->payment()->refresh();
        $invoices = $this->service(OnlineInvoices::class);
        self::assertSame('https://nextpay.org/nx/gateway/payment/' . $id, $result->payLink()->url);
        self::assertSame(['50000.00', null], [$result->payLink()->amount, $result->payLink()->fee]);
        self::assertEqualsWithDelta(time() + 20 * 60, $result->payLink()->expiresAt?->getTimestamp(), 5);
        self::assertSame([
            'api_key' => FakeNextPay::KEY,
            'order_id' => $invoices->orderId($payment),
            'amount' => '50000',
            'currency' => 'IRT',
            'callback_uri' => $invoices->callbackUrl($payment),
            'payer_desc' => sprintf("سفارش \u{200E}#%d", $payment->order_id),
        ], $this->nextPay->transactions[$id]['body'], 'a form body, in Toman, said so');
        self::assertSame($id, $payment->reference);
        $invoice = $payment->invoice ?? [];
        self::assertEqualsWithDelta(time() + (20 + 10 + 2) * 60, $invoice[OnlinePaymentsTask::ASK_UNTIL] ?? null, 5, 'asked at the open pace until NextPay\'s 10 minutes are over for a payment made as its page closes');
        unset($invoice[OnlinePaymentsTask::ASK_UNTIL]);
        self::assertSame(['trans_id' => $id, 'order_id' => $invoices->orderId($payment), 'amount' => 50000], $invoice);
        self::assertCount(0, $this->nextPay->callsTo(NextPayGateway::VERIFY), 'opening verifies nothing');
    }

    public function testAPaymentMadeAsItsPageClosesIsVerifiedByTheTaskWithinNextPaysTenMinutes(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->nextPay->onlyTransaction();
        $task = $this->service(OnlinePaymentsTask::class);
        $start = now()->copy();

        Carbon::setTestNow($start->copy()->addMinutes(18));
        $task->run();
        self::assertCount(1, $this->nextPay->callsTo(NextPayGateway::VERIFY), 'not paid yet');

        // Paid half a minute before its page closes, the tab closed before NextPay sends the customer back.
        Carbon::setTestNow($start->copy()->addSeconds(19 * 60 + 30));
        $this->nextPay->pay($id);
        Carbon::setTestNow($start->copy()->addMinutes(18 + ScheduleSettings::CHECK_MINUTES));
        $task->run();

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status, 'its page closed a minute ago: asked at the open pace, verified before NextPay hands the money back');
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testTheCustomersReturnOnlyMakesTheShopVerifyAndItIsPaidOnce(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->nextPay->onlyTransaction();

        // Back before paying, its query as NextPay sends it: verify says -1 — not yet, its page still open.
        $html = (string) $this->browse($payment, "?trans_id={$id}&order_id=x&amount=50000")->getBody();
        self::assertStringContainsString('هنوز تایید نشده است', $html);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->nextPay->pay($id);
        $html = (string) $this->browse($payment, "?trans_id={$id}&order_id=x&amount=50000")->getBody();
        self::assertStringContainsString('پرداخت شما تایید شد', $html);
        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, '141196584609', OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status], 'Shaparak\'s reference once paid');
        self::assertSame('50000.00', $this->customer->balance());
        self::assertSame(['api_key' => FakeNextPay::KEY, 'trans_id' => $id, 'amount' => '50000', 'currency' => 'IRT'], $this->nextPay->callsTo(NextPayGateway::VERIFY)[1]['body']);

        // Back again: what came of it, nothing asked of NextPay — and paid once.
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment, "?trans_id={$id}")->getBody());
        self::assertCount(2, $this->nextPay->callsTo(NextPayGateway::VERIFY));
        self::assertSame('50000.00', $this->customer->balance());
    }

    /**
     * An assumption, NextPay's documentation silent: verify being its inquiry too, a transaction verified before answers 0
     * again when verified again (FakeNextPay::$verifiedAgain).
     */
    public function testATransactionVerifiedBeforeIsPaidWhenVerifiedAgainAsAssumed(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->nextPay->onlyTransaction();
        // Verified once already: an answer that never came back.
        $this->nextPay->transactions[$id]['state'] = 'verified';

        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame([PaymentStatus::Paid, '141196584609'], [$payment->refresh()->status, $payment->reference]);
    }

    /**
     * Should that assumption fail — a verify again answering what its documentation leaves unexplained on a verify (-25,
     * -49), or no code it knows —, the payment is held for support or asked again, never paid nor closed for it.
     */
    public function testAVerifyAgainNotAnsweringPaidAsAssumedIsHeldOrAskedAgainNeverClosed(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->nextPay->onlyTransaction();
        $this->nextPay->transactions[$id]['state'] = 'verified';

        $this->nextPay->verifiedAgain = -99;
        Carbon::setTestNow(now()->addMinutes(NextPayGateway::PAGE_MINUTES + 1));
        $this->assertAskedAgain($payment, 'NextPay did not say what came of transaction');

        $this->nextPay->verifiedAgain = -49;
        $this->assertHeld($payment, 'code -49) — NextPay says the transaction is a repeated one', PaymentService::NOTE_HELD_UNCONFIRMED);

        $repeated = $this->topUp('30000', $this->nextPayMethod('نکست‌پی ۲'))->payment()->refresh();
        $this->nextPay->transactions[(string) $repeated->reference]['state'] = 'verified';
        $this->nextPay->verifiedAgain = -25;
        $this->assertHeld($repeated, 'code -25) — NextPay says the transaction was done before', PaymentService::NOTE_HELD_UNCONFIRMED);
    }

    public function testOnlyAnAnswerOf2xxIsAWordOnATransaction(): void
    {
        $online = $this->service(OnlinePayments::class);
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->nextPay->onlyTransaction();
        Carbon::setTestNow(now()->addMinutes(NextPayGateway::PAGE_MINUTES + 1));
        $this->nextPay->status = 500;

        // Refused, cancelled, not yet past its page, another amount, paid: none of them in an error's body.
        $this->nextPay->fail($id);
        $this->assertAskedAgain($payment, '(HTTP 500, code -2)');
        $this->nextPay->cancel($id);
        $this->assertAskedAgain($payment, '(HTTP 500, code -4)');
        $this->nextPay->transactions[$id]['state'] = 'new';
        $this->assertAskedAgain($payment, '(HTTP 500, code -1)');
        $this->nextPay->transactions[$id]['amount'] = 40000;
        $this->assertAskedAgain($payment, '(HTTP 500, code -24)');
        $this->nextPay->transactions[$id]['amount'] = 50000;
        $this->nextPay->pay($id);
        $this->nextPay->status = 403;
        $this->assertAskedAgain($payment, '(HTTP 403, code 0)');

        $this->nextPay->status = 200;
        self::assertSame(OnlineState::Paid, $online->check($payment->refresh()));
    }

    public function testMoreThanNextPaysHighestFeeAboveTheAmountIsHeld(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->nextPay->onlyTransaction();
        $this->nextPay->pay($id);
        $this->nextPay->transactions[$id]['answer'] = ['amount' => 50000 + NextPayGateway::FEE_MOST + 1];

        $this->assertHeld($payment, 'and 50801 Toman, not payment #' . $payment->id, PaymentService::NOTE_HELD);
        self::assertSame('0.00', $this->customer->balance());
    }

    public function testAnotherAmountOrAnotherOrderIsHeld(): void
    {
        // -24: NextPay would not verify it for the shop's amount.
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->nextPay->onlyTransaction();
        $this->nextPay->pay($id);
        $this->nextPay->transactions[$id]['amount'] = 40000;
        $this->assertHeld($payment, 'so its money goes back to the payer (HTTP 200, code -24)', PaymentService::NOTE_HELD_MONEY_BACK);

        // Paid, its answer naming less than was asked.
        $less = $this->topUp('30000', $this->nextPayMethod('نکست‌پی ۲'))->payment()->refresh();
        $this->nextPay->pay((string) $less->reference);
        $this->nextPay->transactions[(string) $less->reference]['answer'] = ['amount' => 29000];
        $this->assertHeld($less, 'and 29000 Toman, not payment #' . $less->id, PaymentService::NOTE_HELD);
        // Its return page: with support, not to be paid again — never that the money is on its way back.
        $html = (string) $this->browse($less, "?trans_id={$less->reference}")->getBody();
        self::assertStringContainsString('پرداخت شما به بررسی پشتیبانی رسید', $html);
        self::assertStringNotContainsString('برمی‌گرداند', $html);

        // Paid for another order.
        $other = $this->topUp('20000', $this->nextPayMethod('نکست‌پی ۳'))->payment()->refresh();
        $this->nextPay->pay((string) $other->reference);
        $this->nextPay->transactions[(string) $other->reference]['answer'] = ['order_id' => 'amo-1-0123456789'];
        $this->assertHeld($other, 'was paid for order "amo-1-0123456789"', PaymentService::NOTE_HELD);
        self::assertSame('0.00', $this->customer->balance());
    }

    /**
     * A payer-paid fee NextPay would add to the transaction's own amount (untried live: the setup notes say so): every
     * verify of the shop's amount is then -24, so the payment is held as one whose money goes back — never settled for
     * another amount —, and its customer reads that the money is on its way back, on its return page too.
     */
    public function testAPayerFeeAddedToTheTransactionIsHeldAsMoneyGoingBack(): void
    {
        $this->nextPay->payerFee = 800;
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->nextPay->pay($this->nextPay->onlyTransaction());
        $this->assertHeld($payment, 'so its money goes back to the payer (HTTP 200, code -24)', PaymentService::NOTE_HELD_MONEY_BACK);

        $html = (string) $this->browse($payment, "?trans_id={$payment->reference}")->getBody();
        self::assertStringContainsString('مبلغ پرداخت به حساب شما برمی‌گردد', $html);
        self::assertStringContainsString(sprintf("درگاه پرداخت سفارش \u{200E}#%d را تایید نکرد و مبلغ آن را به حساب شما برمی‌گرداند", $payment->order_id), $html);
        self::assertSame('0.00', $this->customer->balance());

        // Its order paid again: refused as held, in the same words.
        $order = $payment->order;
        try {
            $this->service(Checkout::class)->pay($this->customer, $this->method, OrderType::WalletTopUp, '50000', static fn(?OrderKey $key): Order => $order);
            self::fail('paid again');
        } catch (PaymentHeldException $e) {
            self::assertTrue($e->moneyBack);
            self::assertSame(sprintf(PaymentHeldException::MONEY_BACK, $payment->order_id), $e->getMessage());
        }
    }

    public function testMoreThanAskedIsNextPaysFeeOnThePayerAndPaysTheOrderAtItsOwnAmount(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->nextPay->onlyTransaction();
        $this->nextPay->pay($id);
        $this->nextPay->transactions[$id]['answer'] = ['amount' => '50800'];

        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testNotPaidWaitsWhileItsPageIsOpenThenCloses(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();

        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment), 'the customer may still be on its page');

        Carbon::setTestNow(now()->addMinutes(NextPayGateway::PAGE_MINUTES + 1));
        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);
    }

    public function testStillAtTheBankWaitsAndRefusedOrCancelledIsClosed(): void
    {
        $online = $this->service(OnlinePayments::class);
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->nextPay->onlyTransaction();

        $this->nextPay->atBank($id);
        Carbon::setTestNow(now()->addMinutes(NextPayGateway::PAGE_MINUTES + 1));
        self::assertSame(OnlineState::Waiting, $online->check($payment), 'the bank has yet to answer, page or no page');

        $this->nextPay->cancel($id);
        self::assertStringContainsString('پرداخت انجام نشد', (string) $this->browse($payment, "?trans_id={$id}")->getBody());
        self::assertSame(PaymentStatus::Failed, $payment->refresh()->status);

        Carbon::setTestNow();
        $refused = $this->topUp('30000', $this->nextPayMethod('نکست‌پی ۲'))->payment()->refresh();
        $this->nextPay->fail((string) $refused->reference);
        self::assertSame(OnlineState::Closed, $online->check($refused));
        self::assertSame(PaymentStatus::Failed, $refused->refresh()->status);
    }

    public function testAKeyNextPayRefusesOpensNothingAndAnErrorOnAVerifyIsAskedAgainLater(): void
    {
        $logs = $this->logs();

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000', $this->nextPayMethod('نکست‌پی ۲', key: self::OTHER_KEY))->outcome);
        self::assertTrue($logs->hasWarningThatContains('NextPay would not issue a token (HTTP 200, code -33) — the API key is wrong'));

        // The key changed since the payment was opened, to another gateway's: never closed for it, asked again later.
        $payment = $this->topUp('30000')->payment()->refresh();
        $id = $this->nextPay->onlyTransaction();
        $this->nextPay->pay($id);
        $this->setKey(self::OTHER_KEY);
        $this->assertAskedAgain($payment, 'code -33) — the API key is wrong');

        // A transaction NextPay does not know under the key: the same.
        $this->setKey(FakeNextPay::KEY);
        $kept = $this->nextPay->transactions[$id];
        unset($this->nextPay->transactions[$id]);
        $this->assertAskedAgain($payment, 'code -37) — NextPay knows no such transaction under this API key');

        // Out of reach: the same.
        $this->nextPay->transactions[$id] = $kept;
        $this->nextPay->down();
        $this->assertAskedAgain($payment, 'NextPay is out of reach');
    }

    private function topUp(string $amount, ?PaymentMethod $method = null): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method ?? $this->method, OrderType::WalletTopUp, $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $amount, $key));
    }

    /** The owner sets the method's key. */
    private function setKey(string $key): void
    {
        $driver = $this->service(GatewayRegistry::class)->find(NextPayGateway::key()) ?? throw new \LogicException('NextPay is not registered.');
        $this->method->forceFill(['config' => $this->service(MethodSettings::class)->write($driver, ['api_key' => $key])])->save();
    }

    /** Asked about, the payment is held for support — never paid nor closed by the shop —: `$detail` says why, `$note` is its note. */
    private function assertHeld(Payment $payment, string $detail, string $note): void
    {
        try {
            $this->service(OnlinePayments::class)->check($payment->refresh()->load('method'));
            self::fail('held for support');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString($detail, $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertHeldUnder($note, $payment);
    }

    /** Asked about, the payment stays as it is, to be asked again later: `$detail` says why. */
    private function assertAskedAgain(Payment $payment, string $detail): void
    {
        try {
            $this->service(OnlinePayments::class)->check($payment->refresh()->load('method'));
            self::fail('NextPay\'s answer is no word on it');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held, 'asked again later, never left to support for it');
            self::assertStringContainsString($detail, $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        self::assertFalse(OnlinePayments::isHeld($payment));
    }

    /** The customer's browser at the payment's callback address, with `$query`. */
    private function browse(Payment $payment, string $query): ResponseInterface
    {
        return $this->send('GET', (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH) . $query, null, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
    }
}
