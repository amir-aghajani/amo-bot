<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Forms\Fields\Number;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Contracts\NamingReturn;
use App\Modules\Payments\Controllers\ReturnPage;
use App\Modules\Payments\Drivers\PayPing\PayPingDriver;
use App\Modules\Payments\Drivers\PayPing\PayPingGateway;
use App\Modules\Payments\DTO\CheckoutResult;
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
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Users\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\HttpTestCase;
use Tests\Support\FakePayPing;

/**
 * PayPing, an online gateway that sends the customer's browser back with a form: a checkout makes the payment in Toman
 * (the order id its clientRefId) and shows its page; the browser's return — `status`, `errorCode` and `data`, posted —
 * only makes the shop ask its report, then verify the paid try it names for the amount asked: a forged "paid" changes
 * nothing, a paid one is settled with or without the return, a cancelled one closes, verified before (409, code 110) is
 * paid, another amount is held, one still being confirmed waits with money in, one PayPing cannot find stays to be asked
 * again; the server abroad is PayPing's other address; PayPing's fee, when the customer pays it, is in the sum the page
 * asks.
 */
final class PayPingPaymentsTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $method;
    private FakePayPing $payping;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->payping = $this->outgoingFake(FakePayPing::class);
        $this->customer = $this->customer();
        $this->method = $this->payPingMethod();
    }

    public function testItIsAnOnlineGatewayOfATokenAndAServerSwitch(): void
    {
        $driver = new PayPingDriver(new Client());
        $described = $driver->describe()->toArray();
        self::assertSame(['payping', 'پی‌پینگ'], [$described['key'], $described['label']]);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['token' => 'secret', 'foreign_server' => 'toggle'], array_column($described['fields'], 'type', 'name'));
        self::assertNull($driver->summary(['token' => FakePayPing::TOKEN, 'foreign_server' => false]), 'no test mode: PayPing has no test service to switch to');
        self::assertNull($driver->summary(['token' => FakePayPing::TOKEN, 'foreign_server' => true]));

        // A note says PayPing's 10 minutes and names both intervals of «بررسی پرداخت‌های آنلاین» as the panel does.
        $labels = array_column(array_map(static fn(Number $field): array => ['name' => $field->name, 'label' => $field->label], array_filter($this->service(ScheduleSettings::class)->timingFields('online_payments'), static fn(object $field): bool => $field instanceof Number)), 'label', 'name');
        $note = implode("\n", array_filter($described['notes'], static fn(string $note): bool => str_contains($note, '۱۰ دقیقه')));
        self::assertStringContainsString('«' . $labels['online_payments_check_minutes'] . '»', $note);
        self::assertStringContainsString('«' . $labels['online_payments_late_check_minutes'] . '»', $note);
    }

    public function testACheckoutMakesThePaymentInTomanAndShowsItsPage(): void
    {
        $result = $this->topUp('50000');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $code = $this->payping->onlyPayment();
        self::assertSame(PayPingGateway::LIVE . PayPingGateway::START . $code, $result->payLink()->url);
        self::assertSame(['50000.00', null], [$result->payLink()->amount, $result->payLink()->fee]);
        self::assertSame(now()->addMinutes(PayPingGateway::PAGE_MINUTES)->getTimestamp(), $result->payLink()->expiresAt?->getTimestamp());

        $payment = $result->payment()->refresh();
        $invoices = $this->service(OnlineInvoices::class);
        self::assertSame([
            'amount' => 50000,
            'returnUrl' => $invoices->callbackUrl($payment),
            'clientRefId' => $invoices->orderId($payment),
            'description' => sprintf("سفارش \u{200E}#%d", $payment->order_id),
        ], $this->payping->payments[$code]['request'], 'in Toman, the shop\'s order id its clientRefId');
        self::assertSame('Bearer ' . FakePayPing::TOKEN, $this->payping->calls[0]['authorization']);
        self::assertSame([$code, PaymentStatus::Pending], [$payment->reference, $payment->status]);
        $invoice = $payment->invoice ?? [];
        self::assertSame(now()->addMinutes(20 + 10 + 2)->getTimestamp(), $invoice[OnlinePaymentsTask::ASK_UNTIL] ?? null, 'asked at the open pace until PayPing\'s 10 minutes are over for a payment made as its page closes');
        unset($invoice[OnlinePaymentsTask::ASK_UNTIL]);
        self::assertSame(['code' => $code, 'amount' => 50000, 'fee' => null, 'order' => $invoices->orderId($payment)], $invoice, 'no test mode kept: PayPing has none');
    }

    public function testAPaymentMadeAsItsPageClosesIsVerifiedByTheTaskWithinPayPingsTenMinutes(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();
        $task = $this->service(OnlinePaymentsTask::class);
        $start = now()->copy();

        Carbon::setTestNow($start->copy()->addMinutes(18));
        $task->run();
        self::assertCount(0, $this->payping->callsTo(PayPingGateway::VERIFY), 'not paid yet');

        // Paid half a minute before its page closes, the tab closed before PayPing sends the customer back.
        Carbon::setTestNow($start->copy()->addSeconds(19 * 60 + 30));
        $this->payping->pay($code);
        Carbon::setTestNow($start->copy()->addMinutes(18 + ScheduleSettings::CHECK_MINUTES));
        $task->run();

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status, 'its page closed a minute ago: asked at the open pace, verified before PayPing hands the money back');
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testTheCustomersReturnOnlyMakesTheShopAskAndItIsPaidOnce(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();

        // Back before paying, with a forged "paid": the report says 0 — not yet, its page still open — and nothing is verified.
        $html = (string) $this->returns($payment, 1, ['paymentCode' => $code, 'paymentRefId' => 123, 'amount' => 50000])->getBody();
        self::assertStringContainsString('هنوز تایید نشده است', $html);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        self::assertCount(0, $this->payping->callsTo(PayPingGateway::VERIFY), 'never verified on the return\'s word');

        $this->payping->pay($code);
        $reference = $this->payping->paidTry($code);
        $page = $this->returns($payment, 1, ['clientRefId' => $payment->invoice['order'], 'paymentCode' => $code, 'paymentRefId' => $reference, 'amount' => 50000, 'gatewayAmount' => 50000, 'cardNumber' => '603799******1234', 'cardHashPan' => 'be7e']);
        self::assertSame(200, $page->getStatusCode());
        self::assertSame(ReturnPage::POLICY, $page->getHeaderLine('Content-Security-Policy'));
        $html = (string) $page->getBody();
        self::assertStringContainsString('پرداخت شما تایید شد', $html);
        self::assertStringContainsString('href="https://t.me/amo_shop_bot"', $html, 'the way back to the bot');
        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, (string) $reference, OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status], 'its paid try\'s reference');
        self::assertSame('50000.00', $this->customer->balance());
        self::assertSame(['paymentRefId' => $reference, 'paymentCode' => $code, 'amount' => 50000], $this->payping->callsTo(PayPingGateway::VERIFY)[0]['body'], 'the paid try the report named, for the Toman asked — never the report\'s Rial');

        // Back again (a refresh): paid already, nothing twice.
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->returns($payment, 1, ['paymentCode' => $code, 'paymentRefId' => $reference, 'amount' => 50000])->getBody());
        self::assertSame('50000.00', $this->customer->balance());
        self::assertCount(1, $this->payping->callsTo(PayPingGateway::VERIFY));
    }

    public function testACancelledPaymentClosesItsPageAndSaysSo(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();
        $this->payping->cancel($code);

        self::assertStringContainsString('پرداخت انجام نشد', (string) $this->returns($payment, 0, ['paymentCode' => $code, 'amount' => 50000], errorCode: '127')->getBody());
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);
        self::assertCount(0, $this->payping->callsTo(PayPingGateway::VERIFY), 'nothing to verify');
    }

    /**
     * The browser never came back (a closed tab): the shop's own asking finds it paid in the report, and verifies it with
     * the paid try the report names — its `id` assumed to be verify's paymentRefId, PayPing's description silent
     * (FakePayPing::$triesAreRefs).
     */
    public function testAPaidPaymentIsSettledWithoutTheCustomersReturnByTheReportsTryAsAssumed(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->payping->pay($this->payping->onlyPayment());

        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertSame('50000.00', $this->customer->balance());
    }

    /**
     * Should that assumption fail — the report's tries named by ids verify does not take —, a payment no return named a
     * reference on is asked again while it only waits for verify, held once the report calls it verified (the merchant
     * has its money), never paid blind; the customer's return, naming verify's reference, settles it.
     */
    public function testShouldTheReportsTryNotBeVerifysReferenceAPaymentIsAskedAgainOrHeldUntilAReturnNamesIt(): void
    {
        $online = $this->service(OnlinePayments::class);
        $this->payping->triesAreRefs = false;
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();
        $this->payping->pay($code);

        try {
            $online->check($payment);
            self::fail('not verified');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held, 'only waiting for verify: asked again');
            self::assertStringContainsString('code 133', $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $html = (string) $this->returns($payment, 1, ['clientRefId' => $payment->invoice['order'], 'paymentCode' => $code, 'paymentRefId' => $this->payping->paidTry($code), 'amount' => 50000])->getBody();
        self::assertStringContainsString('پرداخت شما تایید شد', $html);
        self::assertSame([PaymentStatus::Paid, (string) $this->payping->paidTry($code)], [$payment->refresh()->status, $payment->reference]);

        // Verified at PayPing, the report's try not verify's reference, no return: support's.
        $verified = $this->topUp('30000', $this->payPingMethod('پی‌پینگ ۲'))->payment()->refresh();
        $this->payping->pay((string) $verified->reference);
        $this->payping->payments[(string) $verified->reference]['state'] = 25;
        try {
            $online->check($verified);
            self::fail('held');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
        self::assertSame(PaymentStatus::Pending, $verified->refresh()->status);
    }

    /**
     * No report to read, five failed tries' references kept: the paid try's return takes the oldest one's place and is
     * verified first — the oldest, asked once more as it goes, last —, so PayPing's "no successful payment" on that old
     * one never keeps the paid one waiting.
     */
    public function testTheNewestReturnIsVerifiedBeforeTheOldestItTookThePlaceOf(): void
    {
        $this->payping->readable = false;
        $this->payping->failedTriesUnpaid = true;
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();
        $online = $this->service(OnlinePayments::class);
        foreach (range(1, OnlinePayments::RETURNS_MOST) as $n) {
            $this->payping->cancel($code);
            $tries = $this->payping->payments[$code]['tries'];
            $online->keepReturn($payment, ['paymentRefId' => (string) end($tries)['id']]);
        }
        $this->payping->pay($code);
        $paid = $this->payping->paidTry($code);

        self::assertSame(OnlineState::Paid, $online->heardReturn($payment, ['paymentRefId' => (string) $paid]));
        self::assertSame([PaymentStatus::Paid, (string) $paid], [$payment->refresh()->status, $payment->reference]);
        self::assertSame($paid, $this->payping->callsTo(PayPingGateway::VERIFY)[0]['body']['paymentRefId'] ?? null, 'the newest first');
    }

    /** The other way round: a failed try's return came after the paid one's, and "no successful payment" of it is not the paid one's word. */
    public function testAFailedTrysReferenceNeverHidesThePaidOneKeptBeforeIt(): void
    {
        $this->payping->readable = false;
        $this->payping->failedTriesUnpaid = true;
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();
        $online = $this->service(OnlinePayments::class);
        $this->payping->cancel($code);
        $failed = $this->payping->payments[$code]['tries'][0]['id'];

        $online->keepReturn($payment, ['paymentRefId' => (string) $failed]);
        self::assertSame(OnlineState::Waiting, $online->check($payment), 'none paid yet');

        $this->payping->pay($code);
        $paid = $this->payping->paidTry($code);
        $payment->forceFill(['invoice' => ['heard' => [['paymentRefId' => (string) $paid], ['paymentRefId' => (string) $failed]]] + ($payment->invoice ?? [])])->save();
        self::assertSame(OnlineState::Paid, $online->check($payment));
        self::assertSame([PaymentStatus::Paid, (string) $paid], [$payment->refresh()->status, $payment->reference]);
    }

    public function testAReturnsReferenceIsVerifiedWhenTheTokenCannotReadTheReport(): void
    {
        $online = $this->service(OnlinePayments::class);
        $this->payping->readable = false;
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();
        $this->payping->pay($code);

        // Nothing to verify with but the report: the log says the token lacks the read permission.
        try {
            $online->check($payment);
            self::fail('no word on it');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
            self::assertStringContainsString('would not show its report of payment code ' . $code . ' (HTTP 403)', $e->detail);
            self::assertStringContainsString('the token lacks the read permission (pay:read)', $e->detail);
        }
        self::assertCount(0, $this->payping->callsTo(PayPingGateway::VERIFY));

        // Back from PayPing: the reference its return names is verified, and only verify's answer — naming the payment — pays it.
        $reference = $this->payping->paidTry($code);
        $html = (string) $this->returns($payment, 1, ['clientRefId' => $payment->invoice['order'], 'paymentCode' => $code, 'paymentRefId' => $reference, 'amount' => 50000])->getBody();
        self::assertStringContainsString('پرداخت شما تایید شد', $html);
        self::assertSame([PaymentStatus::Paid, (string) $reference], [$payment->refresh()->status, $payment->reference]);
        self::assertSame(['paymentRefId' => $reference, 'paymentCode' => $code, 'amount' => 50000], $this->payping->callsTo(PayPingGateway::VERIFY)[0]['body']);

        // A forged reference with no report to read: asked again, never paid; verify's "no successful payment" is not paid yet.
        $forged = $this->topUp('30000', $this->payPingMethod('پی‌پینگ ۲'))->payment()->refresh();
        $this->payping->pay((string) $forged->reference);
        $this->returns($forged, 1, ['paymentCode' => $forged->reference, 'paymentRefId' => 999, 'amount' => 30000]);
        self::assertSame(PaymentStatus::Pending, $forged->refresh()->status);
        try {
            $online->check($forged);
            self::fail('no word on it');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
            self::assertStringContainsString('with the reference the customer\'s return named (HTTP 400, code 133', $e->detail);
            self::assertStringContainsString('lacks the read permission', $e->detail);
        }
        $unpaid = $this->topUp('20000', $this->payPingMethod('پی‌پینگ ۳'))->payment()->refresh();
        self::assertStringContainsString('هنوز تایید نشده است', (string) $this->returns($unpaid, 1, ['paymentCode' => $unpaid->reference, 'paymentRefId' => 999, 'amount' => 20000])->getBody());
        self::assertSame(PaymentStatus::Pending, $unpaid->refresh()->status);
    }

    public function testTheReturnsReferenceIsVerifiedFirstAndAForgedOneGivesWayToTheReportsPaidTry(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();
        $this->payping->pay($code);

        $html = (string) $this->returns($payment, 1, ['paymentCode' => $code, 'paymentRefId' => 999, 'amount' => 50000])->getBody();

        self::assertStringContainsString('پرداخت شما تایید شد', $html);
        $verifies = $this->payping->callsTo(PayPingGateway::VERIFY);
        self::assertSame([999, $this->payping->paidTry($code)], array_map(static fn(array $call): mixed => $call['body']['paymentRefId'], $verifies), 'the return\'s first, refused; then the report\'s');
        self::assertSame([PaymentStatus::Paid, (string) $this->payping->paidTry($code)], [$payment->refresh()->status, $payment->reference]);
    }

    public function testAReturnBeforePayingNamesNothingAndSaysNotYetWhileItsPageIsOpen(): void
    {
        // Back from PayPing's page unpaid (the browser's back, the bank's cancel before the report says so): its report says 0.
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();

        $html = (string) $this->returns($payment, 0, ['clientRefId' => $payment->invoice['order'], 'paymentCode' => $code, 'amount' => 50000, 'gatewayAmount' => 50000], errorCode: '127')->getBody();

        self::assertStringContainsString('هنوز تایید نشده است', $html);
        self::assertStringNotContainsString('پشتیبانی پیام بدهید', $html, 'PayPing is asked by its report: nothing for support to check');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    public function testOneNoReturnNamedAnythingOnIsGivenUpOnAsAnyPageThatClosedNeverAsUnasked(): void
    {
        // PayPing out of reach to the end: the shop gives up on it long after its page — it was asked, by its report.
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->payping->down();
        Carbon::setTestNow(now()->addMinutes(PayPingGateway::PAGE_MINUTES + PayPingGateway::VERIFY_MINUTES + PayPingGateway::ASK_SPARE_MINUTES)->addHours(ScheduleSettings::LATE_HOURS)->addMinute());

        $this->service(OnlinePaymentsTask::class)->run();

        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_UNANSWERED], [$payment->refresh()->status, $payment->note]);
    }

    /**
     * What a return named that PayPing cannot say what came of is held for support once the review hours have passed —
     * counted, as the late hours are, from where its verify window ends (`ask_until`), never from its page's end alone.
     */
    public function testWhatAReturnNamedIsHeldOnlyTheReviewHoursAfterItsVerifyWindow(): void
    {
        $online = $this->service(OnlinePayments::class);
        $payment = $this->topUp('50000')->payment()->refresh();
        $payment->forceFill(['invoice' => ['heard' => [['paymentRefId' => '1111004001']]] + (array) $payment->invoice])->save();
        $this->payping->down();
        $closes = $payment->link_expires_at?->copy() ?? throw new \LogicException('No page.');

        Carbon::setTestNow($closes->copy()->addHour()->addMinute());
        self::assertFalse($online->close($payment->refresh(), 1));
        self::assertFalse(OnlinePayments::isHeld($payment->refresh()), 'an hour past its page, but not past its verify window');

        Carbon::setTestNow($closes->copy()->addMinutes(PayPingGateway::VERIFY_MINUTES + PayPingGateway::ASK_SPARE_MINUTES)->addHour()->addMinute());
        self::assertFalse($online->close($payment->refresh(), 1));
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertHeldUnder(PaymentService::NOTE_UNFOLLOWED_RETURNS, $payment);
    }

    public function testAReturnKeepsAReferenceOnlyForThePaymentsOwnCodeAndNoneOnceItIsPaid(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();
        $gateway = $this->service(GatewayRegistry::class)->forPayment($payment);
        self::assertInstanceOf(NamingReturn::class, $gateway);
        $data = static fn(array $fields): array => ['status' => '1', 'data' => (string) json_encode($fields)];

        self::assertSame(['paymentRefId' => '1111004003'], $gateway->named($payment, $data(['paymentCode' => $code, 'paymentRefId' => 1111004003])));
        self::assertSame(['paymentRefId' => '1111004003'], $gateway->named($payment, $data(['paymentCode' => $code, 'paymentRefId' => '1111004003'])), 'its digits as text too');
        foreach ([
            'another payment\'s code' => $data(['paymentCode' => '01ZZZZZZ0123456789ABCDEF', 'paymentRefId' => 1111004003]),
            'no reference: not paid' => $data(['paymentCode' => $code]),
            'no reference above 0' => $data(['paymentCode' => $code, 'paymentRefId' => 0]),
            'its fields bare, not in data' => ['paymentCode' => $code, 'paymentRefId' => 1111004003],
            'data not JSON' => ['data' => 'paymentRefId=1111004003'],
        ] as $case => $params) {
            self::assertNull($gateway->named($payment, $params), $case);
        }

        $payment->forceFill(['status' => PaymentStatus::Paid]);
        self::assertNull($gateway->named($payment, $data(['paymentCode' => $code, 'paymentRefId' => 1111004001])), 'a payment code is paid once: nothing more to learn');
    }

    public function testMoneyPayPingGaveBackAfterVerifySaidItWasBeingConfirmedIsHeldSayingSo(): void
    {
        $online = $this->service(OnlinePayments::class);
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();
        $this->payping->pay($code);
        $this->payping->verifying = true;
        self::assertSame(OnlineState::Waiting, $online->check($payment));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));

        $this->payping->reverse($code);
        try {
            $online->check($payment);
            self::fail('held');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString("PayPing gave payment code {$code}'s money back to the payer (state 30)", $e->detail);
        }
        self::assertNotSame(PaymentService::NOTE_CLOSED_WITH_MONEY, $payment->refresh()->note, 'never as money the gateway kept');
        $this->assertHeldUnder(PaymentService::NOTE_HELD_MONEY_BACK, $payment);

        // Given back with no money in ever said: only closed.
        $other = $this->topUp('30000', $this->payPingMethod('پی‌پینگ ۲'))->payment()->refresh();
        $this->payping->pay((string) $other->reference);
        $this->payping->reverse((string) $other->reference, 20);
        self::assertSame(OnlineState::Closed, $online->check($other));
        self::assertSame(PaymentStatus::Failed, $other->refresh()->status);
    }

    public function testAVerifiedBeforeIsPaidOnlyForItsAmountOrTheReportsAndCode123OnlyOnA4xx(): void
    {
        $report = static fn(int $rial): Response => new Response(200, [], (string) json_encode(['paymentStatus' => 25, 'amount' => $rial, 'refId' => '1111004003', 'tries' => []]));
        $before123 = static fn(int $status): Response => new Response($status, [], (string) json_encode(['status' => $status, 'metaData' => ['code' => 123, 'errors' => [['message' => 'تراکنش قبلا تایید شده است']]]]));
        $before110 = static fn(): Response => new Response(409, [], (string) json_encode(['status' => 409, 'metaData' => ['code' => 110, 'message' => ['Code' => '01ABCDEF0123456789ABCDEF', 'PaymentRefId' => 1111004003]]]));

        // Naming no amount (123 names nothing): the report's, in Rial, is the payment's — paid.
        self::assertSame('1111004003', self::gateway($report(500000), $before123(400))->check(self::opened())->reference);
        self::assertSame('1111004003', self::gateway($report(500000), $before110())->check(self::opened())->reference);

        $unread = new Response(403, [], (string) json_encode(['status' => 403, 'title' => 'Forbidden']));
        foreach ([
            'the report naming another sum' => [$report(400000), $before123(400), self::opened(), true],
            'no report to read: never paid blind' => [$unread, $before123(400), self::opened(returned: '1111004003'), true],
            'no report, a 110 naming no amount' => [$unread, $before110(), self::opened(returned: '1111004003'), true],
            '123 on no 4xx: no word it was verified' => [$report(500000), $before123(500), self::opened(), false],
            'a 502 with no report read: PayPing in trouble as likely, no money in on a return\'s word' => [$unread, new Response(502), self::opened(returned: '1111004003'), false],
            'no report read, a verify naming no payment code: nothing ties it to this payment' => [$unread, new Response(200, [], (string) json_encode(['amount' => 50000, 'paymentRefId' => 1111004003])), self::opened(returned: '1111004003'), true],
        ] as $case => [$first, $second, $opened, $held]) {
            try {
                self::gateway($first, $second)->check($opened);
                self::fail("{$case}: never paid");
            } catch (GatewayUnavailableException $e) {
                self::assertSame($held, $e->held, $case);
            }
        }
    }

    public function testVerifiedBeforeIsPaidAndAnotherAmountIsHeld(): void
    {
        $online = $this->service(OnlinePayments::class);
        $payment = $this->topUp('50000')->payment()->refresh();
        $code = $this->payping->onlyPayment();
        $this->payping->pay($code);
        // Verified once already (an answer that never came back): a 409 of code 110, its payment named.
        $this->payping->payments[$code]['verified'] = true;
        self::assertSame(OnlineState::Paid, $online->check($payment));
        self::assertSame([PaymentStatus::Paid, (string) $this->payping->paidTry($code)], [$payment->refresh()->status, $payment->reference]);

        $other = $this->topUp('30000', $this->payPingMethod('پی‌پینگ ۲'))->payment()->refresh();
        $this->payping->pay((string) $other->reference);
        $this->payping->payments[(string) $other->reference]['amount'] = 20000;
        try {
            $online->check($other);
            self::fail('another amount is never this payment');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString('code 137', $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $other->refresh()->status);
        // Never verified: PayPing hands its money back — support's note says so, never that PayPing confirmed it.
        $this->assertHeldUnder(PaymentService::NOTE_HELD_MONEY_BACK, $other);

        // One its report calls verified: the merchant has that money.
        $verified = $this->topUp('20000', $this->payPingMethod('پی‌پینگ ۳'))->payment()->refresh();
        $this->payping->pay((string) $verified->reference);
        $this->payping->payments[(string) $verified->reference]['state'] = 25;
        $this->payping->payments[(string) $verified->reference]['amount'] = 10000;
        try {
            $online->check($verified);
            self::fail('another amount is never this payment');
        } catch (GatewayUnavailableException $e) {
            self::assertStringContainsString('code 137', $e->detail);
        }
        $this->assertHeldUnder(PaymentService::NOTE_HELD, $verified);
    }

    public function testAVerifyStillBeingConfirmedWaitsWithMoneyIn(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->payping->pay($this->payping->onlyPayment());
        $this->payping->verifying = true;

        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()), 'never given up on by the shop alone');

        $this->payping->verifying = false;
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
    }

    public function testAPaymentPayPingCannotFindIsAskedAgainNotClosed(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        unset($this->payping->payments[$this->payping->onlyPayment()]);

        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('no word on it');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
            self::assertStringContainsString('HTTP 404, code 122', $e->detail);
            self::assertStringContainsString('was the method\'s token changed', $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    public function testAPaidPaymentVerifyRefusesIsHeldButOneOnlyWaitingIsAskedAgain(): void
    {
        // The paid try between two that were not: the latest paid one, neither the one before it nor the last.
        $report = static fn(int $state): Response => new Response(200, [], (string) json_encode(['code' => '01ABCDEF0123456789ABCDEF', 'amount' => 500000, 'paymentStatus' => $state, 'refId' => '', 'tries' => [['id' => 77, 'status' => 1], ['id' => 1111004003, 'status' => 3], ['id' => 88, 'status' => 1]]]));
        $refused = new Response(400, [], (string) json_encode(['title' => 'ValidationException', 'status' => 400, 'paypingTraceId' => '0HN5:1', 'metaData' => ['code' => 133, 'errors' => [['message' => 'اطلاعات پرداخت نامعتبر می‌باشد']]]]));

        // Verified at PayPing (25), yet verify will not say so: the merchant has its money — support's.
        try {
            self::gateway($report(25), $refused)->check(self::opened());
            self::fail('held');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString('code 133, trace 0HN5:1', $e->detail);
        }

        // Only waiting for the shop's verify (5): PayPing gives the money back itself unless verified — asked again.
        $mock = new MockHandler([$report(5), $refused]);
        try {
            (new PayPingGateway(FakePayPing::TOKEN, false, new Client(['handler' => HandlerStack::create($mock)])))->check(self::opened());
            self::fail('not verified');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
        }
        self::assertSame(1111004003, json_decode((string) $mock->getLastRequest()?->getBody(), true)['paymentRefId'], 'the paid try, not the one before or after it');
    }

    public function testAVerifyThatNamesAnotherAmountOrOrderIsHeld(): void
    {
        $report = static fn(): Response => new Response(200, [], (string) json_encode(['paymentStatus' => 5, 'refId' => '1111004003', 'tries' => []]));
        $verified = static fn(array $said): Response => new Response(200, [], (string) json_encode($said + ['amount' => 50000, 'clientRefId' => 'amo-1-abcdef0123', 'paymentRefId' => 1111004003, 'code' => '01ABCDEF0123456789ABCDEF']));

        self::assertSame('1111004003', self::gateway($report(), $verified([]))->check(self::opened())->reference, 'the payment\'s own: paid');
        foreach (['another amount' => ['amount' => 40000], 'another order' => ['clientRefId' => 'amo-2-abcdef0123'], 'another code' => ['code' => '01ZZZZZZ0123456789ABCDEF'], 'no amount' => ['amount' => null]] as $case => $said) {
            try {
                self::gateway($report(), $verified($said))->check(self::opened());
                self::fail("{$case}: never this payment");
            } catch (GatewayUnavailableException $e) {
                self::assertTrue($e->held, $case);
                self::assertStringContainsString('payment #', $e->detail);
            }
        }
    }

    public function testAVerifyBeforeMayNameTheSumWithThePayersFee(): void
    {
        // Its description calls a verify before's amount the final one: the order's sum with the payer's fee is the same payment.
        $before = static fn(int $amount): Response => new Response(409, [], (string) json_encode(['status' => 409, 'metaData' => ['code' => 110, 'message' => ['amount' => $amount, 'code' => '01ABCDEF0123456789ABCDEF', 'paymentRefId' => 1111004003]]]));
        $report = new Response(200, [], (string) json_encode(['paymentStatus' => 25, 'refId' => '1111004003', 'tries' => []]));
        $opened = self::opened(fee: 560);

        self::assertSame('1111004003', self::gateway($report, $before(50560))->check($opened)->reference);
        try {
            self::gateway($report, $before(40000))->check($opened);
            self::fail('another amount');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
    }

    public function testAFeeTheCustomerPaysIsInTheSumThePageAsks(): void
    {
        $this->payping->payerFee = true;

        $result = $this->topUp('50000');

        self::assertSame(['50560.00', '560.00'], [$result->payLink()->amount, $result->payLink()->fee]);
        self::assertSame('50000.00', $result->payment()->amount, 'the order is paid at its price');
        $this->payping->pay($this->payping->onlyPayment());
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($result->payment()->refresh()));
        self::assertSame(50000, $this->payping->callsTo(PayPingGateway::VERIFY)[0]['body']['amount'], 'verified for the order\'s Toman');
    }

    public function testItsServerAbroadIsPayPingsOtherAddress(): void
    {
        $result = $this->topUp('50000', $this->payPingMethod('پی‌پینگ (سرور خارج)', abroad: true));

        $code = $this->payping->onlyPayment();
        self::assertSame(PayPingGateway::ABROAD . PayPingGateway::START . $code, $result->payLink()->url);
        $this->payping->pay($code);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($result->payment()->refresh()));
        self::assertSame([PayPingGateway::ABROAD], array_values(array_unique(array_map(static fn(array $call): string => substr($call['url'], 0, strlen(PayPingGateway::ABROAD)), $this->payping->calls))));
    }

    public function testAWrongTokenAnotherDomainOrAPayPingOutOfReachOpensNothing(): void
    {
        $logs = $this->logs();

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000', $this->payPingMethod('پی‌پینگ', token: str_repeat('a', 64)))->outcome);
        self::assertTrue($logs->hasWarningThatContains('PayPing would not make a payment (HTTP 401): Unauthorized — the token is wrong'));

        $this->config(['app.url' => 'https://other.example']);
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('40000', $this->payPingMethod('پی‌پینگ ۲'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('(HTTP 400, code 105, trace 0HN50ATIAS006:00000002): آدرس بازگشت پذیرنده معتبر نمی‌باشد — PayPing would not take the shop\'s return address'));

        // Out of reach: nothing changes, and the gateway is asked again later.
        $this->config(['app.url' => 'https://shop.example']);
        $payment = $this->topUp('30000', $this->payPingMethod('پی‌پینگ ۳'))->payment()->refresh();
        $this->payping->down();
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('out of reach');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    private function topUp(string $amount, ?PaymentMethod $method = null): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method ?? $this->method, OrderType::WalletTopUp, $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $amount, $key));
    }

    /**
     * The customer's browser sent back by PayPing, as it sends it: a form posted to the return address — `status` (1 paid,
     * 0 not), `errorCode` and `data` as a JSON string.
     *
     * @param array<string, mixed> $data
     */
    private function returns(Payment $payment, int $status, array $data, string $errorCode = ''): ResponseInterface
    {
        $path = (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH);
        $form = ['status' => (string) $status, 'errorCode' => $errorCode, 'data' => json_encode($data, JSON_THROW_ON_ERROR)];
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://shop.example' . $path)
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withHeader('Accept', 'text/html,application/xhtml+xml,*/*;q=0.8')
            ->withHeader('Origin', 'https://api.payping.ir')
            ->withBody((new StreamFactory())->createStream(http_build_query($form)))
            ->withParsedBody($form);

        return $this->app()->http()->handle($request);
    }

    /** A payment opened on PayPing, as its invoice keeps it — with the reference a customer's return named (`$returned`). */
    private static function opened(?int $fee = null, ?string $returned = null): Payment
    {
        $code = '01ABCDEF0123456789ABCDEF';
        $heard = $returned === null ? [] : ['heard' => [['paymentRefId' => $returned]]];

        return (new Payment())->forceFill(['amount' => '50000.00', 'link' => PayPingGateway::LIVE . PayPingGateway::START . $code, 'invoice' => ['code' => $code, 'amount' => 50000, 'fee' => $fee, 'order' => 'amo-1-abcdef0123'] + $heard]);
    }

    /** A gateway whose PayPing answers these, in turn. */
    private static function gateway(Response ...$answers): PayPingGateway
    {
        return new PayPingGateway(FakePayPing::TOKEN, false, new Client(['handler' => HandlerStack::create(new MockHandler($answers)), 'http_errors' => false]));
    }
}
