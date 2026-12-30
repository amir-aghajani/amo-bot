<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Drivers\Vandar\VandarDriver;
use App\Modules\Payments\Drivers\Vandar\VandarGateway;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\DTO\OnlineRequest;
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
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use App\Support\Persian;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Tests\HttpTestCase;
use Tests\Support\FakePanel;
use Tests\Support\FakeVandar;

/**
 * Vandar, a Shaparak gateway: a checkout sends the payment in Rial for a token, its browser's way back the callback
 * address, and asks often until Vandar's verify window has passed on either reading of it (`ask_until`); the customer
 * is led on to the bank's page from a page on the shop's own address (Vandar opens it only for a referrer on the
 * gateway's domain), which asks nothing and marks the payment led on — the bank's address used once, the order's next
 * payment is a new one —; their return only makes the shop ask transaction — 1 verified once, its amount held to the
 * payment's first, 2 paid without verifying again, 3 and 4 closed at once (one paid and never verified held:
 * PaidThenUnconfirmedTest), 0 not yet while its page takes money and closed after, another refusal of the token not yet
 * while its page takes money and never its end after —; a sum short of the asked or past the fee on top is held
 * unverified, another factor number only logged.
 */
final class VandarPaymentsTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $method;
    private FakeVandar $vandar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->vandar = $this->vandar();
        $this->customer = $this->customer();
        $this->method = $this->vandarMethod();
    }

    public function testItIsAnOnlineGatewayOfAnApiKey(): void
    {
        $driver = new VandarDriver(new Client(), new NullLogger());
        $described = $driver->describe()->toArray();
        self::assertSame(['vandar', 'وندار'], [$described['key'], $described['label']]);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['api_key' => 'secret'], array_column($described['fields'], 'type', 'name'));
        self::assertNull($driver->summary(['api_key' => FakeVandar::KEY]), 'a test key is not told from a live one');
        // The owner's note names the window the shop asks Vandar at the open pace in: its page, Vandar's verify window, a margin.
        $asked = Persian::digits(VandarGateway::PAGE_MINUTES + VandarGateway::VERIFY_MINUTES + VandarGateway::ASK_SPARE_MINUTES);
        self::assertNotEmpty(array_filter($described['notes'], static fn(string $note): bool => str_contains($note, "تا {$asked} دقیقه پس از ساخته شدن پرداخت")));
    }

    public function testACheckoutSendsThePaymentInRialAndLeadsOnFromTheShopsOwnPage(): void
    {
        $result = $this->topUp('50000');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $token = $this->vandar->onlyToken();
        $payment = $result->payment()->refresh();
        $invoices = $this->service(OnlineInvoices::class);
        self::assertSame($invoices->callbackUrl($payment) . '?go=1', $result->payLink()->url, 'the shop\'s own page, leading on to the bank\'s');
        self::assertSame(['50000.00', null], [$result->payLink()->amount, $result->payLink()->fee]);
        self::assertEquals(now()->addMinutes(20), $result->payLink()->expiresAt);
        self::assertSame([
            'api_key' => FakeVandar::KEY,
            'amount' => 500000,
            'callback_url' => $invoices->callbackUrl($payment),
            'factorNumber' => $invoices->orderId($payment),
            'description' => sprintf("سفارش \u{200E}#%d", $payment->order_id),
        ], $this->vandar->payments[$token]['body'], 'in Rial, the order\'s id at the gateway its factor number');
        self::assertSame([$token, $token, 500000, $invoices->orderId($payment), VandarGateway::START . $token], [$payment->reference, $payment->invoice['token'], $payment->invoice['amount'], $payment->invoice['order'], $payment->invoice['page']]);
        self::assertArrayNotHasKey('sandbox', $payment->invoice, 'no test mode the shop can tell');
        self::assertSame(now()->addMinutes(42)->getTimestamp(), $payment->invoice['ask_until'], 'asked often until 20 minutes past its page, and a margin: Vandar\'s window may start at the bank\'s page');
        self::assertArrayNotHasKey('led', $payment->invoice);

        // The shop's page: its sum, and one button to the bank's page that tells Vandar the shop's origin — no asking.
        $page = $this->browse($payment, '?go=1');
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        self::assertStringContainsString('۵۰٬۰۰۰ تومان', $html);
        self::assertStringContainsString('<a href="' . VandarGateway::START . $token . '" referrerpolicy="origin"', $html);
        self::assertCount(0, $this->vandar->callsTo(VandarGateway::TRANSACTION), 'leading on asks nothing');
        $payment->refresh();
        self::assertTrue($payment->invoice['led'] ?? null, 'led on to the bank\'s page, its address used once');
        self::assertSame([$token, 500000], [$payment->invoice['token'], $payment->invoice['amount']], 'nothing else of its invoice written over');
    }

    public function testABankPageTheCustomerWasLedOnToIsNeverShownAgain(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $order = $payment->order;
        $used = $this->vandar->onlyToken();

        // Not led on yet: tapped again, the same page.
        self::assertSame($payment->id, $this->payAgain($order)->payment()->id);
        self::assertCount(1, $this->vandar->payments);

        // Led on to the bank's page, and back out of it: tapped again, the used token is asked about first, then closed —
        // a new token for the new attempt.
        $this->browse($payment, '?go=1');
        $fresh = $this->payAgain($order);
        self::assertNotSame($payment->id, $fresh->payment()->id);
        self::assertCount(2, $this->vandar->payments);
        self::assertSame([['path' => '/api/v4/transaction', 'body' => ['api_key' => FakeVandar::KEY, 'token' => $used]]], $this->vandar->callsTo(VandarGateway::TRANSACTION));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_REPLACED], [$payment->refresh()->status, $payment->note], 'in its own words');
        self::assertStringContainsString('اگر تایید نشود، درگاه مبلغ را برمی‌گرداند', (string) $payment->note, 'true after its asking ends, as the note stays');
        self::assertNotSame($used, $fresh->payment()->refresh()->reference);
        self::assertSame($fresh->payment()->id, $this->payAgain($order)->payment()->id, 'the new page, not led on yet, is shown again');

        // Its old «💳 پرداخت» no longer leads on to the used address: it says a new page was opened, asking nothing.
        $asked = count($this->vandar->callsTo(VandarGateway::TRANSACTION));
        $old = (string) $this->browse($payment, '?go=1')->getBody();
        self::assertStringNotContainsString(VandarGateway::START . $used, $old);
        self::assertStringContainsString('صفحه تازه‌ای برای این سفارش باز شد', $old);
        self::assertStringContainsString(sprintf("سفارش \u{200E}#%d از پیام تازه آن در ربات", $payment->order_id), $old);
        self::assertStringContainsString('اگر با این صفحه پرداخت کرده‌اید، با تایید درگاه ثبت می‌شود و اگر تایید نشود، درگاه مبلغ را به حساب شما برمی‌گرداند', $old, 'true after its asking ends');
        self::assertCount($asked, $this->vandar->callsTo(VandarGateway::TRANSACTION), 'nothing asked');
        // The bank's own return to it (no `go`) still asks: nothing paid on it yet, its page still open.
        self::assertStringContainsString('هنوز تایید نشده است', (string) $this->browse($payment, "?token={$used}&payment_status=FAILED")->getBody());
        self::assertCount($asked + 1, $this->vandar->callsTo(VandarGateway::TRANSACTION));

        // Money paid on the used token after all is still verified, and pays the order.
        $this->vandar->pay($used);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame([PaymentStatus::Paid, OrderStatus::Fulfilled], [$payment->refresh()->status, $payment->order->status]);
        self::assertSame('50000.00', $this->customer->balance());
    }

    /**
     * The customer led on to the bank's page (another request) while an ask about the payment is out at the gateway: what
     * the ask then marks on its invoice never writes the `led` away, which would show the used page again.
     */
    public function testBeingLedOnWhileItsGatewayIsAskedIsKeptBesideWhatTheAnswerMarks(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $token = $this->vandar->onlyToken();
        $this->vandar->pay($token);
        $this->vandar->payments[$token]['paid'] = 499000;
        $vandar = $this->vandar;
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler(function (RequestInterface $request, array $options) use ($vandar, $payment): PromiseInterface {
            $this->browse($payment, '?go=1');

            return $vandar($request, $options);
        });

        $this->assertHeld($payment, 'was paid 499000 Rial', PaymentService::NOTE_HELD_MONEY_BACK);
        self::assertTrue($payment->refresh()->invoice['led'] ?? null, 'written while the ask was out, and still there');
        self::assertSame([$token, 500000], [$payment->invoice['token'], $payment->invoice['amount']]);
    }

    /** A replaced page Vandar then says expired is kept as closed unpaid, and that is no news of it: its order's idle time runs on. */
    public function testAReplacedPagesClosedAnswerIsKeptWithoutNewsOfIt(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $used = $this->vandar->onlyToken();
        $this->browse($payment, '?go=1');
        $this->payAgain($payment->order);
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_REPLACED], [$payment->refresh()->status, $payment->note]);
        $before = $payment->updated_at;

        Carbon::setTestNow(now()->addMinutes(20));
        $this->vandar->expire($used);
        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment));
        $payment->refresh();
        self::assertTrue(OnlinePayments::closedKnownUnpaid($payment), 'its gateway\'s word kept: never held for a key changed after');
        self::assertSame(PaymentService::NOTE_REPLACED, $payment->note, 'its own note stays');
        self::assertEquals($before, $payment->updated_at, 'a failed payment is open: its order\'s idle time runs from it');
    }

    public function testAPaymentMadeOnAPageLedOnToIsSettledBeforeAnotherIsOpened(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->browse($payment, '?go=1');
        $this->vandar->pay($this->vandar->onlyToken());

        // Paid on the bank's page, then «پرداخت» tapped again before the shop heard: verified, no new token.
        $this->payAgain($payment->order);
        self::assertCount(1, $this->vandar->payments, 'no new token');
        self::assertSame([PaymentStatus::Paid, OrderStatus::Fulfilled], [$payment->refresh()->status, $payment->order->status]);
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testTheCustomersReturnOnlyMakesTheShopAskAndItIsVerifiedOnce(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $token = $this->vandar->onlyToken();

        // Back before paying, with a forged "OK": transaction refuses the token — not yet, its page still open.
        $html = (string) $this->browse($payment, "?token={$token}&payment_status=OK")->getBody();
        self::assertStringContainsString('هنوز تایید نشده است', $html);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        self::assertCount(0, $this->vandar->callsTo(VandarGateway::VERIFY), 'never verified before transaction says it awaits it');

        $this->vandar->pay($token);
        $html = (string) $this->browse($payment, "?token={$token}&payment_status=OK")->getBody();
        self::assertStringContainsString('پرداخت شما تایید شد', $html);
        $payment->refresh();
        $transId = (string) $this->vandar->payments[$token]['trans_id'];
        self::assertSame([PaymentStatus::Paid, $transId, OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status]);
        self::assertSame('50000.00', $this->customer->balance());
        self::assertSame([['path' => '/api/v4/verify', 'body' => ['api_key' => FakeVandar::KEY, 'token' => $token]]], $this->vandar->callsTo(VandarGateway::VERIFY));

        // Its old «💳 پرداخت» tapped again, and the return again: the page of what came of it, nothing asked.
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment, '?go=1')->getBody());
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment, "?token={$token}&payment_status=OK")->getBody());
        self::assertCount(1, $this->vandar->callsTo(VandarGateway::VERIFY));
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testVerifiedBeforeIsPaidWithoutVerifyingAgain(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $token = $this->vandar->onlyToken();
        // Verified once already — an answer that never came back: transaction says 2, and verify would only refuse.
        $this->vandar->payments[$token]['state'] = 'verified';

        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame([PaymentStatus::Paid, (string) $this->vandar->payments[$token]['trans_id']], [$payment->refresh()->status, $payment->reference]);
        self::assertCount(0, $this->vandar->callsTo(VandarGateway::VERIFY));
    }

    public function testAVerifyThatSaysTheResultWasGivenBeforeIsAskedAgainLater(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $token = $this->vandar->onlyToken();
        $this->vandar->pay($token);
        // Transaction said it awaited the shop's verify, and verify says the result was given before — of a payment
        // verified, or failed: it does not say which.
        $this->vandar->verifySays = 0;
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('a refusal is no word on the payment');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held, 'asked again later, never left to support for it');
            self::assertStringContainsString("Vandar would not verify token {$token} it said awaited the shop's verify (HTTP 422): نتیجه تراکنش قبلا از طرف وندار اعلام گردیده.", $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        // The next ask: transaction says 2, so it is paid.
        $this->vandar->verifySays = null;
        $this->vandar->payments[$token]['state'] = 'verified';
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
    }

    public function testAVerifyThatSaysVerifiedBeforeIsPaidAndOnePastItsMinutesIsHeldAsGoingBack(): void
    {
        $online = $this->service(OnlinePayments::class);
        $before = $this->topUp('50000')->payment()->refresh();
        $token = $this->vandar->onlyToken();
        $this->vandar->pay($token);
        $this->vandar->verifySays = 2;
        self::assertSame(OnlineState::Paid, $online->check($before), 'paid on what transaction said of it');
        self::assertSame([PaymentStatus::Paid, (string) $this->vandar->payments[$token]['trans_id']], [$before->refresh()->status, $before->reference]);

        $late = $this->topUp('30000', $this->vandarMethod('وندار ۲'))->payment()->refresh();
        $this->vandar->pay((string) $late->reference);
        $this->vandar->verifySays = 3;
        $this->assertHeld($late, "Vandar would not verify token {$late->reference}, its time to be verified over: it was paid, and its money goes back to the payer (HTTP 422): تراکنش منقضی شده است", PaymentService::NOTE_HELD_MONEY_BACK);
    }

    public function testAFeeTheCustomerPaysOnTopIsPaid(): void
    {
        $this->vandar->customerPaysFee = true;
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->vandar->pay($this->vandar->onlyToken());

        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment), '502,000 Rial for 500,000 and a 2,000 fee');
        self::assertSame('50000.00', $this->customer->balance(), 'the order\'s sum, not what the customer paid with the fee');
    }

    public function testAShortSumOrAnExcessPastTheFeeIsHeldUnverified(): void
    {
        $short = $this->topUp('50000')->payment()->refresh();
        $token = $this->vandar->onlyToken();
        $this->vandar->pay($token);
        $this->vandar->payments[$token]['paid'] = 499000;
        $this->assertHeld($short, "Vandar says token {$token} was paid 499000 Rial, not payment #{$short->id}'s 500000: it was not verified, so Vandar gives the money back", PaymentService::NOTE_HELD_MONEY_BACK);

        $more = $this->topUp('30000', $this->vandarMethod('وندار ۲'))->payment()->refresh();
        $this->vandar->pay((string) $more->reference);
        $this->vandar->payments[(string) $more->reference]['paid'] = 300000 + FakeVandar::FEE + FakeVandar::SHAPARAK_FEE + 1;
        $this->vandar->payments[(string) $more->reference]['body']['factorNumber'] = 'amo-1-another00';
        $this->assertHeld($more, "was paid 303201 Rial, not payment #{$more->id}'s 300000, under factor number amo-1-another00, not its amo-{$more->id}-", PaymentService::NOTE_HELD_MONEY_BACK);

        // An amount it cannot read is no amount the shop asked.
        $unread = $this->topUp('20000', $this->vandarMethod('وندار ۳'))->payment()->refresh();
        $this->vandar->pay((string) $unread->reference);
        $this->vandar->payments[(string) $unread->reference]['written'] = '200,000';
        $this->assertHeld($unread, "was paid \"200,000\" Rial, not payment #{$unread->id}'s 200000: it was not verified", PaymentService::NOTE_HELD_MONEY_BACK);
        self::assertCount(0, $this->vandar->callsTo(VandarGateway::VERIFY), 'verify, answered once, never spent on another sum');
        self::assertSame(['paid', 'paid', 'paid'], array_column($this->vandar->payments, 'state'));
    }

    /** The newer page's «پرداخت», still in the chat, while the one it replaced is held: the order is paid no other way. */
    public function testNobodyIsLedOnToANewerPageWhileTheOneItReplacedIsHeld(): void
    {
        $replaced = $this->topUp('50000')->payment()->refresh();
        $used = $this->vandar->onlyToken();
        $this->browse($replaced, '?go=1');
        $fresh = $this->payAgain($replaced->order)->payment()->refresh();
        $this->vandar->pay($used);
        $this->vandar->payments[$used]['paid'] = 499000;
        try {
            $this->service(OnlinePayments::class)->check($replaced);
            self::fail('not held');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }

        $html = (string) $this->browse($fresh, '?go=1')->getBody();

        self::assertStringNotContainsString(VandarGateway::START, $html);
        self::assertStringContainsString(sprintf(PaymentHeldException::MONEY_BACK, $replaced->order_id), $html);
    }

    /**
     * A short sum paid on a page whose order was dropped meanwhile (nobody's word on the payment) is held unverified as
     * any is: its money goes back, so its customer is never told it reached the shop, and the report asks support to
     * cancel it — never to give the customer anything by hand.
     */
    public function testAShortSumHeldAfterItsOrderClosedTellsTheCustomerNothing(): void
    {
        $this->reportGroup();
        $payment = $this->topUp('50000')->payment()->refresh();
        $token = $this->vandar->onlyToken();
        Order::query()->whereKey($payment->order_id)->update(['status' => OrderStatus::Cancelled->value, 'notes' => OrderService::NOTE_EXPIRED]);
        Payment::query()->whereKey($payment->id)->update(['status' => PaymentStatus::Cancelled->value]);
        $this->vandar->pay($token);
        $this->vandar->payments[$token]['paid'] = 499000;

        try {
            $this->service(OnlinePayments::class)->check($payment->refresh());
            self::fail('held');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
        self::assertTrue(OnlinePayments::awaitsDecision($payment->refresh()), 'support\'s queue lists it');
        $this->assertHeldUnder(PaymentService::NOTE_HELD_MONEY_BACK, $payment);
        self::assertSame(0, Notification::query()->where('type', NoticeType::PaymentHeld->value)->count(), 'its money goes back: never "it reached the shop"');
        self::assertSame([], $this->telegram()->sentTo((int) $this->customer->telegram_id));
        $report = (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text');
        self::assertStringContainsString(PaymentService::NOTE_HELD_MONEY_BACK, $report);
        self::assertStringContainsString('درگاه پول این پرداخت را به مشتری برمی‌گرداند', $report);
        self::assertStringNotContainsString('حق مشتری را دستی بدهید', $report);
    }

    public function testASumVerifyNamesShortAfterTransactionsIsHeldAllTheSame(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $token = $this->vandar->onlyToken();
        $this->vandar->pay($token);
        // Transaction names the sum asked; verify, what was paid.
        $this->vandar->payments[$token]['written'] = '500000';
        $this->vandar->payments[$token]['paid'] = 499000;

        $this->assertHeld($payment, "Vandar verified token {$token} for 499000 Rial, not payment #{$payment->id}'s 500000", PaymentService::NOTE_HELD);
        self::assertCount(1, $this->vandar->callsTo(VandarGateway::VERIFY));
    }

    public function testAnotherFactorNumberAloneIsPaidAndLogged(): void
    {
        $logs = $this->logs();
        $payment = $this->topUp('50000')->payment()->refresh();
        $token = $this->vandar->onlyToken();
        $this->vandar->pay($token);
        $this->vandar->payments[$token]['body']['factorNumber'] = 'AMO-1-ANOTHER00';

        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment), 'the token, the payment\'s own, binds it');
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertTrue($logs->hasWarningThatContains("Vandar verified token {$token} of payment #{$payment->id} for its amount under factor number AMO-1-ANOTHER00, not its amo-{$payment->id}-"));
    }

    public function testAFailedOrExpiredPaymentClosesAtOnce(): void
    {
        $online = $this->service(OnlinePayments::class);
        $failed = $this->topUp('50000')->payment()->refresh();
        $token = $this->vandar->onlyToken();
        $this->vandar->fail($token);

        // The customer gave up on the bank's page: Vandar sends them back with FAILED, and transaction says 4.
        $html = (string) $this->browse($failed, "?token={$token}&payment_status=FAILED")->getBody();
        self::assertStringContainsString('پرداخت انجام نشد', $html, 'its page still open, but Vandar\'s opens once: the customer pays again on a new token');
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$failed->refresh()->status, $failed->note]);

        $expired = $this->topUp('30000', $this->vandarMethod('وندار ۲'))->payment()->refresh();
        $this->vandar->expire((string) $expired->reference);
        self::assertSame(OnlineState::Closed, $online->check($expired));
        self::assertSame(PaymentStatus::Failed, $expired->refresh()->status);
        self::assertCount(0, $this->vandar->callsTo(VandarGateway::VERIFY));
    }

    public function testCodeZeroWaitsWhileItsPageIsOpenThenCloses(): void
    {
        $this->vandar->unpaidAsWrong = true;
        $payment = $this->topUp('50000')->payment()->refresh();

        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment), 'the customer may still be on the bank\'s page');

        Carbon::setTestNow(now()->addMinutes(VandarGateway::PAGE_MINUTES + 1));
        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);
    }

    public function testAnotherRefusalWaitsWhileItsPageIsOpenAndIsNeverItsEndAfter(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $token = $this->vandar->onlyToken();

        // Not paid yet, as Vandar may say it: a refusal of the token.
        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment), 'the customer may still be on the bank\'s page');

        // Its page closed: what the refusal means is not written down, so it is asked again — never closed for it.
        Carbon::setTestNow(now()->addMinutes(VandarGateway::PAGE_MINUTES + 1));
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('a refusal is no word on the payment');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held, 'asked again later, never left to support for it');
            self::assertStringContainsString("Vandar did not say what came of token {$token} (HTTP 422): تراکنش با خطا مواجه شده است", $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        // Paid late, within Vandar's window: verified.
        $this->vandar->pay($token);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
    }

    public function testARefusalLeftPastTheLateHoursIsClosedByTheTask(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();

        // Its late hours counted from the end of Vandar's window, the last moment it could still be verified.
        Carbon::setTestNow(now()->addMinutes(VandarGateway::PAGE_MINUTES + VandarGateway::VERIFY_MINUTES + VandarGateway::ASK_SPARE_MINUTES)->addHours(ScheduleSettings::LATE_HOURS)->addMinute());
        $this->service(OnlinePaymentsTask::class)->run();

        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_UNANSWERED], [$payment->refresh()->status, $payment->note], 'the task\'s late hours decide, and a refusal is no word that it was not paid');
    }

    public function testAKeyOrAnIpRefusedAfterOpeningIsNeverThePaymentsEnd(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->vandar->pay($this->vandar->onlyToken());
        $this->setKey('a0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e6f7a8b9');

        Carbon::setTestNow(now()->addMinutes(VandarGateway::PAGE_MINUTES + 1));
        try {
            $this->service(OnlinePayments::class)->check($payment->refresh()->load('method'));
            self::fail('a wrong key says nothing of the payment');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
            self::assertStringContainsString('api_key معتبر نیست — the API key is wrong', $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status, 'not closed, though its page has');

        // Nor is a refusal of this server's IP.
        $this->setKey(FakeVandar::KEY);
        $this->vandar->otherIp = true;
        try {
            $this->service(OnlinePayments::class)->check($payment->refresh()->load('method'));
            self::fail('another IP says nothing of the payment');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
            self::assertStringContainsString('IP پذیرنده معتبر نیست — this server\'s outgoing IP is not the one registered for the gateway at Vandar', $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->vandar->otherIp = false;
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment->refresh()->load('method')));
    }

    /** Only Vandar's own words for its least amount are logged as that: another refusal naming the amount is said as it is. */
    public function testOnlyTheLeastAmountsWordsAreReadAsTheLeastAmount(): void
    {
        foreach (['amount نباید کوچکتر از 1000 باشد.' => true, 'The amount must be at least 1000.' => true, 'amount باید عدد یا رشته‌ای از اعداد باشد' => false, 'وارد کردن amount الزامی است' => false] as $words => $least) {
            $vandar = new FakePanel();
            $vandar->raw(new Response(422, ['Content-Type' => 'application/json'], (string) json_encode(['status' => 0, 'errors' => [$words]])));
            try {
                (new VandarGateway(FakeVandar::KEY, $vandar->client(), new NullLogger()))->open(new Payment(), new OnlineRequest('amo-1-ab', 50000, 'https://shop.example/payments/callback/1/s', 'سفارش'));
                self::fail("{$words}: opened");
            } catch (GatewayUnavailableException $e) {
                self::assertStringContainsString($words, $e->detail);
                self::assertSame($least, str_contains($e->detail, 'less than Vandar takes in one payment (1,000 Rial: 100 Toman)'), $words);
            }
        }
    }

    public function testAWrongKeyAnotherDomainOrTheBusinesssLimitOpensNothing(): void
    {
        $logs = $this->logs();

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000', $this->vandarMethod('وندار', key: 'a0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e6f7a8b9'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('Vandar would not open a payment (HTTP 422): api_key معتبر نیست — the API key is wrong'));

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('250000000', $this->vandarMethod('وندار ۲'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('(HTTP 422, code IPG_TRANSACTION_AMOUNT_LIMIT_EXCEEDED)'));

        $this->config(['app.url' => 'https://other.example']);
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('40000', $this->vandarMethod('وندار ۳'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('آدرس بازگشتی معتبر نیست — the shop\'s address (APP_URL) is not on the domain'));

        $this->config(['app.url' => 'https://shop.example/' . str_repeat('a', 200)]);
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('40000', $this->vandarMethod('وندار ۴'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('more than the 254 Vandar takes'));
        self::assertSame([], $this->vandar->payments, 'nothing sent');

        // Out of reach: nothing changes, and the gateway is asked again later.
        $this->config(['app.url' => 'https://shop.example']);
        $payment = $this->topUp('30000', $this->vandarMethod('وندار ۵'))->payment()->refresh();
        $this->vandar->down();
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

    /** The customer taps «پرداخت» again for the order, with the method. */
    private function payAgain(Order $order): CheckoutResult
    {
        return $this->service(Checkout::class)->pay($this->customer, $this->method, OrderType::WalletTopUp, (string) (int) $order->amount, static fn(?OrderKey $key): Order => $order);
    }

    /** The owner sets the method's API key. */
    private function setKey(string $key): void
    {
        $driver = $this->service(GatewayRegistry::class)->find(VandarGateway::key()) ?? throw new \LogicException('Vandar is not registered.');
        $this->method->forceFill(['config' => $this->service(MethodSettings::class)->write($driver, ['api_key' => $key])])->save();
    }

    /** Asked about, the payment is held for support — `$detail` saying why, its note `$note` — and stays unpaid. */
    private function assertHeld(Payment $payment, string $detail, string $note): void
    {
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('held: never the shop\'s to take as this payment');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString($detail, $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertHeldUnder($note, $payment);
    }

    /** The customer's browser at the payment's callback address, with `$query`. */
    private function browse(Payment $payment, string $query): ResponseInterface
    {
        return $this->send('GET', (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH) . $query, null, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
    }
}
