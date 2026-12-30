<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Security\Encrypter;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Payments\Controllers\CallbackController;
use App\Modules\Payments\Controllers\ReturnPage;
use App\Modules\Payments\Drivers\Zibal\ZibalDriver;
use App\Modules\Payments\Drivers\Zibal\ZibalGateway;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\Enums\CancelOutcome;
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
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Store\Presenters\OrderPresenter;
use App\Modules\Store\Services\CustomerOnlinePayments;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use GuzzleHttp\Client;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\FakeZibal;

/**
 * Zibal, an online gateway that sends the customer's browser back: a checkout requests the payment in Rial and leads the
 * customer on to Zibal's page from a page on the shop's own address (Zibal opens it only for a referrer of the gateway's
 * registered website), which asks nothing; their return only makes the shop ask — inquiry, then verify for a paid one —
 * and answers it a page of what came of it: status -1 waits while its page takes money and closes after, a cancel, a
 * bank's refusal, a refund or a reversal closes, -2 or a status Zibal's table lacks is asked again, 201 is paid as 100 is,
 * 202 after "paid" asked again, another amount is held for support unverified and one verified for an amount named
 * nowhere held, a track id Zibal does not know closes, a merchant or IP refusal is asked again later. The test account
 * (the switch, or the merchant `zibal`) moves no money; a payment opened on it is asked of it while the method is on it
 * and closed unasked once it is live, one opened with the gateway's own code only with that code (its fingerprint kept).
 */
final class ZibalPaymentsTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $method;
    private FakeZibal $zibal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->zibal = $this->zibal();
        $this->customer = $this->customer();
        $this->method = $this->zibalMethod();
    }

    public function testItIsAnOnlineGatewayOfATestSwitchAndAMerchantCode(): void
    {
        $driver = new ZibalDriver(new Client(), $this->service(Encrypter::class));
        $described = $driver->describe()->toArray();
        self::assertSame(['zibal', 'زیبال'], [$described['key'], $described['label']]);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['test_mode' => 'toggle', 'merchant' => 'secret'], array_column($described['fields'], 'type', 'name'));
        self::assertEquals((object) ['test_mode' => ['false']], $described['fields'][1]['when'], 'the merchant code asked only while the switch is off');
        self::assertNull($driver->summary(['test_mode' => false, 'merchant' => FakeZibal::MERCHANT]));
        self::assertSame('حالت آزمایشی: پولی جابه‌جا نمی‌شود', $driver->summary(['test_mode' => true, 'merchant' => FakeZibal::MERCHANT]));
        self::assertSame('حالت آزمایشی: پولی جابه‌جا نمی‌شود', $driver->summary(['test_mode' => false, 'merchant' => 'zibal']), 'the test account\'s merchant is the test mode too');
        // The owner is told what a code changed does to the old code's payments: not shown again, held for support at last.
        $changed = array_values(array_filter($described['notes'], static fn(string $note): bool => str_starts_with($note, 'اگر کد مرچنت را عوض کنید')));
        self::assertCount(1, $changed);
        self::assertStringContainsString('صفحه آن‌ها دوباره به مشتری نشان داده نمی‌شود', $changed[0]);
        self::assertStringContainsString('برای بررسی پشتیبانی نگه داشته', $changed[0]);
    }

    public function testACheckoutRequestsThePaymentInRialAndLeadsOnFromTheShopsOwnPage(): void
    {
        $result = $this->topUp('50000');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $track = $this->zibal->onlyPayment();
        $payment = $result->payment()->refresh();
        $invoices = $this->service(OnlineInvoices::class);
        self::assertSame($invoices->callbackUrl($payment) . '?go=1', $result->payLink()->url, 'the shop\'s own page, leading on to Zibal\'s');
        self::assertSame(['50000.00', null], [$result->payLink()->amount, $result->payLink()->fee]);
        self::assertEquals(now()->addMinutes(15), $result->payLink()->expiresAt);
        self::assertSame([
            'merchant' => FakeZibal::MERCHANT,
            'amount' => 500000,
            'callbackUrl' => $invoices->callbackUrl($payment),
            'description' => sprintf("سفارش \u{200E}#%d", $payment->order_id),
            'orderId' => $invoices->orderId($payment),
        ], $this->zibal->payments[$track]['body'], 'in Rial');
        self::assertSame([(string) $track, PaymentStatus::Pending], [$payment->reference, $payment->status]);
        $print = $payment->invoice['credential_print'] ?? null;
        self::assertSame(['track_id' => $track, 'amount' => 500000, 'page' => ZibalGateway::START . $track, 'sandbox' => false, 'credential_print' => $print], $payment->invoice);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}\z/', (string) $print, 'a fingerprint of the code it was opened with');
        self::assertStringNotContainsString(FakeZibal::MERCHANT, (string) json_encode($payment->invoice), 'never the code itself');

        // The shop's page: its sum, and one button to Zibal's page that tells Zibal the shop's origin — no asking.
        $page = $this->browse($payment, '?go=1');
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        self::assertStringContainsString(sprintf("پرداخت سفارش \u{200E}#%d", $payment->order_id), $html);
        self::assertStringContainsString('۵۰٬۰۰۰ تومان', $html);
        self::assertStringContainsString('<a href="https://gateway.zibal.ir/start/' . $track . '" referrerpolicy="origin"', $html);
        self::assertCount(0, $this->zibal->callsTo(ZibalGateway::INQUIRY), 'leading on asks nothing');
    }

    public function testTheCustomersReturnOnlyMakesTheShopAskAndItIsPaidOnce(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = $this->zibal->onlyPayment();

        // Back before paying, with a forged "success=1&status=2": Zibal says -1 — not yet, its page still open.
        $page = $this->browse($payment, "?trackId={$track}&success=1&status=2&orderId=x");
        self::assertSame(ReturnPage::POLICY, $page->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString('هنوز تایید نشده است', (string) $page->getBody());
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        self::assertCount(0, $this->zibal->callsTo(ZibalGateway::VERIFY), 'nothing paid to verify');

        $this->zibal->pay($track);
        $html = (string) $this->browse($payment, "?trackId={$track}&success=1&status=2")->getBody();
        self::assertStringContainsString('پرداخت شما تایید شد', $html);
        self::assertStringContainsString('href="https://t.me/amo_shop_bot"', $html, 'the way back to the bot');
        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, (string) FakeZibal::REF_NUMBER, OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status], 'its bank reference');
        self::assertSame('50000.00', $this->customer->balance());
        self::assertSame([['path' => ZibalGateway::VERIFY, 'body' => ['merchant' => FakeZibal::MERCHANT, 'trackId' => $track]]], $this->zibal->callsTo(ZibalGateway::VERIFY));
        self::assertSame(1, $this->zibal->payments[$track]['status'], 'verified at Zibal');

        // Back again (a refresh), and its old «💳 پرداخت» tapped: paid already, nothing twice.
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment, "?trackId={$track}&success=1&status=2")->getBody());
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment, '?go=1')->getBody());
        self::assertSame('50000.00', $this->customer->balance());
        self::assertCount(1, $this->zibal->callsTo(ZibalGateway::VERIFY), 'verified once');
    }

    public function testAPageLedOnToIsShownAgain(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->browse($payment, '?go=1');

        // Zibal's page is no address used once: tapped again, the same page.
        self::assertArrayNotHasKey('led', $payment->refresh()->invoice);
        self::assertSame($payment->id, $this->service(Checkout::class)->pay($this->customer, $this->method, OrderType::WalletTopUp, '50000', static fn(?OrderKey $key): Order => $payment->order)->payment()->id);
        self::assertCount(1, $this->zibal->payments);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    public function testACancelOrABanksRefusalClosesItsPageAndSaysSo(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->zibal->fail($this->zibal->onlyPayment());

        self::assertStringContainsString('پرداخت انجام نشد', (string) $this->browse($payment, '?success=0&status=3')->getBody());
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);

        // A wrong card password (6): no money either.
        $other = $this->topUp('30000', $this->zibalMethod('زیبال ۲'))->payment()->refresh();
        $this->zibal->fail((int) $other->reference, 6);
        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($other));
        self::assertCount(0, $this->zibal->callsTo(ZibalGateway::VERIFY), 'nothing to verify');
    }

    public function testARefundAReversalOrARefusedMerchantClosesIt(): void
    {
        foreach ([15, 16, 18, 21] as $state) {
            $payment = $this->topUp('50000')->payment()->refresh();
            $this->zibal->fail((int) $payment->reference, $state);
            self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment), "status {$state}: no money with the shop");
            self::assertSame(PaymentStatus::Failed, $payment->refresh()->status);
        }
        self::assertCount(0, $this->zibal->callsTo(ZibalGateway::VERIFY), 'nothing to verify');
    }

    public function testAnErrorInsideZibalOrAStatusItsTableLacksIsAskedAgain(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = (int) $payment->reference;

        $this->zibal->payments[$track]['status'] = -2;
        $this->assertAskedAgain($payment, "Zibal did not say what came of track id {$track} (HTTP 200, result 100, status -2): success — an error inside Zibal: it is asked again");

        $this->zibal->payments[$track]['status'] = 99;
        $this->assertAskedAgain($payment, "(HTTP 200, result 100, status 99): success — a status Zibal's table does not have");
        self::assertCount(0, $this->zibal->callsTo(ZibalGateway::VERIFY));
    }

    public function testAVerifyThatSaysNotPaidAfterTheInquirySaidPaidIsAskedAgain(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = (int) $payment->reference;
        $this->zibal->pay($track);
        $this->zibal->verifySays = 202;

        $this->assertAskedAgain($payment, "Zibal would not verify track id {$track} it said was paid (HTTP 200, result 202)");

        $this->zibal->verifySays = null;
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testAPaymentVerifiedForAnAmountNamedNowhereIsHeld(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = (int) $payment->reference;
        $this->zibal->pay($track);
        $this->zibal->namesNoAmount = true;

        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('verified for an amount nobody named');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held, 'Zibal has the money: support\'s, never closed as unpaid');
            self::assertStringContainsString("Zibal verified track id {$track} without saying for how much", $e->detail);
        }
        self::assertTrue(OnlinePayments::isHeld($payment->refresh()));
        self::assertSame(PaymentStatus::Pending, $payment->status);
        self::assertSame('0.00', $this->customer->balance());
        $this->assertHeldUnder(PaymentService::NOTE_HELD, $payment);
    }

    public function testAPaymentOpenedWithAnotherMerchantCodeIsNeverAskedWithThisOne(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->zibal->pay((int) $payment->reference);

        // The owner enters their other gateway's code: Zibal would answer it knows no such track id.
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);
        $calls = count($this->zibal->calls);
        $this->assertAskedAgain($payment, "Payment #{$payment->id} was opened with another Zibal merchant code than its method keeps now: it is not asked with this one");
        self::assertCount($calls, $this->zibal->calls, 'nothing asked');
        self::assertTrue(OnlinePayments::foundMoved($payment->refresh()), 'marked, to be held should its asks end so');
        // Its customer back from its page: support checks it — never that the gateway is out of reach, to wait for.
        $html = (string) $this->browse($payment, "?trackId={$payment->reference}&success=1&status=2")->getBody();
        self::assertStringContainsString(sprintf("اگر پرداخت سفارش \u{200E}#%d را کامل کرده‌اید، دوباره پرداخت نکنید؛ پشتیبانی آن را در درگاه بررسی می‌کند", $payment->order_id), $html);
        self::assertStringNotContainsString('درگاه پرداخت الان پاسخ نمی‌دهد', $html);
        // Back again and again, its asks throttled: answered as it stands — the same words.
        foreach (range(1, CallbackController::CALLBACK_ASKS) as $n) {
            $html = (string) $this->browse($payment, "?trackId={$payment->reference}&success=1&status=2")->getBody();
        }
        self::assertStringContainsString('فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد', $html);
        self::assertCount($calls, $this->zibal->calls, 'nothing asked');

        // The old code put back: settled.
        $this->setConfig(false, FakeZibal::MERCHANT);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment->refresh()->load('method')));
        self::assertSame('50000.00', $this->customer->balance());
    }

    /**
     * A page opened under the old code is never shown again under the new one — the checkout opens a new page —, and,
     * the shop giving up on it while the other code is on, it is held for support as never confirmed: its money may be at
     * the old code's gateway, so it is never closed as unpaid. The test account's merchant typed in place of the code
     * counts as another code.
     */
    public function testAPaymentOfAnOldMerchantCodeIsNeverOfferedAgainAndIsHeldWhenGivenUpOn(): void
    {
        $this->reportGroup();
        $first = $this->topUp('50000')->payment()->refresh();
        $order = $first->order;
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);

        $fresh = $this->payAgain($order)->payment()->refresh();
        self::assertNotSame($first->id, $fresh->id, 'its page is not shown under the other code');
        self::assertNotSame($first->invoice['credential_print'], $fresh->invoice['credential_print']);
        self::assertSame(FakeZibal::OTHER_MERCHANT, $this->zibal->payments[(int) $fresh->reference]['body']['merchant']);
        self::assertSame($fresh->id, $this->payAgain($order)->payment()->id, 'the new page, shown again');
        // Nor does the website's order show the old page to pay on.
        $presented = $this->service(OrderPresenter::class)->payment($first->refresh()->load('method'));
        self::assertNull($presented['link']);
        // Its customer's «بررسی پرداخت» on the website: told support checks it, as the bot tells them — never «try later».
        try {
            $this->service(CustomerOnlinePayments::class)->check($this->customer, $first->id);
            self::fail('a check of the old code\'s payment answered');
        } catch (CheckoutRefusedException $e) {
            self::assertSame([CheckoutRefusedException::MOVED, 503], [$e->getMessage(), $e->status()]);
        }

        // Given up on by the task while the other code is on: held, as never confirmed — not closed as unpaid, nor its order
        // dropped by the idle checkout's expiry at that moment (a pending page keeps it until its review hours).
        $logs = $this->logs();
        Carbon::setTestNow(now()->addMinutes(ZibalGateway::PAGE_MINUTES)->addHours(ScheduleSettings::LATE_HOURS)->addMinute());
        $this->service(ExpireOrdersTask::class)->run();
        self::assertSame([PaymentStatus::Pending, OrderStatus::Pending], [$first->refresh()->status, $order->refresh()->status]);
        $this->service(OnlinePaymentsTask::class)->run();
        $this->assertHeldUnder(PaymentService::NOTE_HELD_UNCONFIRMED, $first);
        self::assertSame(PaymentStatus::Pending, $first->status);
        self::assertStringContainsString('opened under another credential than its method has now', (string) $first->invoice['held']);
        // Its report says what support looks for: the old code's payment, in that code's panel — its order still open.
        self::assertTrue(OnlinePayments::foundMoved($first));
        $report = (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text');
        self::assertStringContainsString('با کد یا کلید قبلی درگاه باز شده بود که فروشگاه با آن از درگاه نمی‌پرسد', $report);
        self::assertStringContainsString('سفارشش پرداخت دیگری نمی‌گیرد', $report);
        self::assertTrue($logs->hasErrorThatContains("Online payment {$first->id} is held for support"));
        // The new code's own page, not paid: closed as ever.
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$fresh->refresh()->status, $fresh->note]);

        // The test account's merchant typed in place of the code: a live payment given up on is held alike.
        $this->setConfig(false, FakeZibal::MERCHANT);
        $live = $this->topUp('20000')->payment()->refresh();
        $this->setConfig(false, ZibalGateway::TEST_MERCHANT);
        Carbon::setTestNow(now()->addMinutes(ZibalGateway::PAGE_MINUTES)->addHours(ScheduleSettings::LATE_HOURS)->addMinute());
        $this->service(OnlinePaymentsTask::class)->run();
        $this->assertHeldUnder(PaymentService::NOTE_HELD_UNCONFIRMED, $live);
    }

    /**
     * The old code's page paid — the shop not asking it under the new code —, then the order paid on the new page: the
     * old payment, cancelled with the order's other open payments, is never dropped unsaid. Once its asks end it is held
     * for support as never confirmed and reported — the money stays where it is; its customer, who most likely never paid
     * the old page, is told nothing unprompted —; the old code put back after that settles nothing by itself: support
     * decides it.
     */
    public function testAnOldCodePaymentCancelledByTheNewPageIsHeldWhenItsAsksEnd(): void
    {
        $this->reportGroup();
        $first = $this->topUp('50000')->payment()->refresh();
        $order = $first->order;
        $this->zibal->pay((int) $first->reference);
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);

        $fresh = $this->payAgain($order)->payment()->refresh();
        self::assertNotSame($first->id, $fresh->id);
        $this->zibal->pay((int) $fresh->reference);
        $online = $this->service(OnlinePayments::class);
        self::assertSame(OnlineState::Paid, $online->check($fresh->refresh()->load('method')));
        self::assertSame([PaymentStatus::Cancelled, OrderStatus::Fulfilled], [$first->refresh()->status, $order->refresh()->status]);

        // Its late hours: asked (and not asked with the new code) — the old code may still be put back.
        foreach ([5, ZibalGateway::PAGE_MINUTES + 1, 60 * ScheduleSettings::LATE_HOURS] as $minutes) {
            Carbon::setTestNow(Carbon::parse($first->created_at)->addMinutes($minutes));
            $this->service(OnlinePaymentsTask::class)->run();
        }
        self::assertFalse(OnlinePayments::isHeld($first->refresh()), 'not while its late hours run');

        // Its asks over: held, whatever its status, and told.
        foreach ([60 * ScheduleSettings::LATE_HOURS + ZibalGateway::PAGE_MINUTES + 1, 60 * 48 + 1, 60 * 72] as $minutes) {
            Carbon::setTestNow(Carbon::parse($first->created_at)->addMinutes($minutes));
            $this->service(OnlinePaymentsTask::class)->run();
        }
        $this->assertHeldUnder(PaymentService::NOTE_HELD_UNCONFIRMED, $first);
        self::assertSame(PaymentStatus::Cancelled, $first->status, 'nothing moved but the hold');
        self::assertStringContainsString('opened under another credential than its method has now', (string) $first->invoice['held']);
        self::assertSame('50000.00', $this->customer->balance(), 'the new page\'s money only');
        $reports = ReportMessage::query()->where('topic', Topic::Errors->value)->pluck('text')->all();
        self::assertCount(1, $reports, 'reported once');
        self::assertStringContainsString(sprintf("پرداخت \u{200E}#%d", $first->id), $reports[0]);
        self::assertStringContainsString('با کد یا کلید قبلی درگاه باز شده بود', $reports[0], 'what support must check: the old code\'s payment');
        self::assertStringNotContainsString('از پولی خبر داده است', $reports[0], 'no gateway said a word of money: it was never asked');
        // Its customer is told nothing unprompted: most never paid the old page — the report has support write to them.
        self::assertNotContains(self::text(BotText::PaymentHeld, ['order' => $order->id]), $this->telegram()->sentTo((int) $this->customer->telegram_id));

        // The old code put back: support's now — asking settles nothing.
        $this->setConfig(false, FakeZibal::MERCHANT);
        try {
            $online->check($first->refresh()->load('method'));
            self::fail('asked after it was held');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
        self::assertSame([PaymentStatus::Cancelled, '50000.00'], [$first->refresh()->status, $this->customer->balance()]);
        self::assertNotContains((int) $first->reference, array_column(array_column($this->zibal->callsTo(ZibalGateway::VERIFY), 'body'), 'trackId'), 'never verified');
    }

    /**
     * Only a payment an ask found its own code could not be asked with is held as its asks end: one asked under its own
     * code through them is left as it closed — the code changed after changes nothing —, one whose old code came back
     * before they ended is asked with it and given up on as any other, and one support cancelled is theirs. None of them
     * is asked on after.
     */
    public function testOnlyAPaymentItsOwnCodeCouldNotBeAskedWithIsHeld(): void
    {
        $second = $this->zibalMethod('زیبال ۲');
        $online = $this->service(OnlinePayments::class);
        $at = static fn(Payment $payment, int $minutes) => Carbon::setTestNow(Carbon::parse($payment->created_at)->addMinutes($minutes));
        $over = 60 * ScheduleSettings::LATE_HOURS + ZibalGateway::PAGE_MINUTES + 1;

        // Asked under its own code through its asks: one cancelled as its order was paid on another page, one never paid.
        $before = $this->topUp('50000')->payment()->refresh();
        $other = $this->payOn($before->order, $second);
        $this->zibal->pay((int) $other->reference);
        self::assertSame(OnlineState::Paid, $online->check($other->load('method')));
        $abandoned = $this->topUp('40000')->payment()->refresh();
        foreach ([5, ZibalGateway::PAGE_MINUTES + 1, $over] as $minutes) {
            $at($before, $minutes);
            $this->service(OnlinePaymentsTask::class)->run();
        }
        self::assertSame([PaymentStatus::Cancelled, PaymentStatus::Failed], [$before->refresh()->status, $abandoned->refresh()->status]);
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);
        // Asked after that all the same — its customer's old «بررسی پرداخت», support's «استعلام»: not asked under the other
        // code, and nothing more.
        $at($before, 60 * 12);
        foreach ([$before, $abandoned] as $old) {
            try {
                $online->check($old->refresh()->load('method'));
                self::fail('asked under the other code');
            } catch (GatewayUnavailableException $e) {
                self::assertFalse($e->held);
            }
        }
        $looked = [$before->refresh()->checked_at, $abandoned->refresh()->checked_at];
        foreach ([60 * 12 + 16, 60 * 24, 60 * 48] as $minutes) {
            $at($before, $minutes);
            $this->service(OnlinePaymentsTask::class)->run();
        }
        self::assertFalse(OnlinePayments::foundMoved($before->refresh()) || OnlinePayments::foundMoved($abandoned->refresh()), 'their asks ended before the code changed');
        self::assertFalse(OnlinePayments::isHeld($before) || OnlinePayments::isHeld($abandoned));
        self::assertEquals($looked, [$before->checked_at, $abandoned->checked_at], 'nor asked again');

        // Its own code not asked with, and support cancelled it: their word stands.
        $this->setConfig(false, FakeZibal::MERCHANT);
        $dropped = $this->topUp('20000')->payment()->refresh();
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);
        $at($dropped, 5);
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertTrue(OnlinePayments::foundMoved($dropped->refresh()), 'not asked with the other code: marked');
        self::assertSame(CancelOutcome::WithOrder, $this->service(PaymentService::class)->cancel($dropped, 'admin', null));
        $looked = $dropped->refresh()->checked_at;
        foreach ([$over, 60 * 24] as $minutes) {
            $at($dropped, $minutes);
            $this->service(OnlinePaymentsTask::class)->run();
        }
        self::assertFalse(OnlinePayments::isHeld($dropped->refresh()), 'support\'s word stands');
        self::assertEquals($looked, $dropped->checked_at, 'nor asked on after its asks');

        // Its own code not asked with, then put back before its asks ended: asked with it, given up on as any other.
        $this->setConfig(false, FakeZibal::MERCHANT);
        $back = $this->topUp('30000')->payment()->refresh();
        $paid = $this->payOn($back->order, $second);
        $this->zibal->pay((int) $paid->reference);
        self::assertSame(OnlineState::Paid, $online->check($paid->load('method')));
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);
        $at($back, 5);
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertTrue(OnlinePayments::foundMoved($back->refresh()));
        $this->setConfig(false, FakeZibal::MERCHANT);
        $at($back, 60 * ScheduleSettings::LATE_HOURS);
        $inquiries = count($this->zibal->callsTo(ZibalGateway::INQUIRY));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertCount($inquiries + 1, $this->zibal->callsTo(ZibalGateway::INQUIRY), 'asked with its own code');
        $looked = $back->refresh()->checked_at;
        foreach ([$over, 60 * 24] as $minutes) {
            $at($back, $minutes);
            $this->service(OnlinePaymentsTask::class)->run();
        }
        self::assertSame(PaymentStatus::Cancelled, $back->refresh()->status);
        self::assertFalse(OnlinePayments::isHeld($back), 'its own code back by the time its asks ended');
        self::assertEquals($looked, $back->checked_at, 'nor asked on after them');
    }

    /**
     * Pages abandoned under the shop's own code, closed on Zibal's word that nothing was paid, then the code changed
     * within their late hours: never marked nor held — nothing reported, their orders not frozen (dropped unpaid in time
     * as any) and paid again on a new page meanwhile.
     */
    public function testPagesZibalClosedUnpaidAreNeverHeldForACodeChangedAfter(): void
    {
        $this->reportGroup();
        $online = $this->service(OnlinePayments::class);
        $payments = array_map(fn(string $amount): Payment => $this->topUp($amount)->payment()->refresh(), ['10000', '20000', '30000']);
        $start = Carbon::parse($payments[0]->created_at);
        Carbon::setTestNow($start->copy()->addMinutes(ZibalGateway::PAGE_MINUTES + 2));
        $this->service(OnlinePaymentsTask::class)->run();
        foreach ($payments as $payment) {
            self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);
        }

        // The code changed within their late hours; a customer's «بررسی پرداخت» meanwhile is not asked under it.
        Carbon::setTestNow($start->copy()->addMinutes(60));
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);
        try {
            $online->check($payments[0]->refresh()->load('method'));
            self::fail('asked under the other code');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
        }
        $over = 60 * ScheduleSettings::LATE_HOURS + ZibalGateway::PAGE_MINUTES + 1;
        foreach ([80, 100, $over, 150] as $minutes) {
            Carbon::setTestNow($start->copy()->addMinutes($minutes));
            $this->service(ExpireOrdersTask::class)->run();
            $this->service(OnlinePaymentsTask::class)->run();
        }
        // Paid again: a new page, never «with support».
        $again = $this->payAgain($payments[0]->order->refresh());
        self::assertSame(CheckoutOutcome::Link, $again->outcome);
        foreach ([60 * 30, 60 * 49] as $minutes) {
            Carbon::setTestNow($start->copy()->addMinutes($minutes));
            $this->service(ExpireOrdersTask::class)->run();
            $this->service(OnlinePaymentsTask::class)->run();
        }

        foreach ($payments as $payment) {
            $payment->refresh();
            self::assertFalse(OnlinePayments::foundMoved($payment) || OnlinePayments::isHeld($payment), "payment #{$payment->id}: Zibal said nothing was paid on it");
            self::assertSame(PaymentService::NOTE_LINK_CLOSED, $payment->note);
        }
        self::assertSame(0, ReportMessage::query()->where('topic', Topic::Errors->value)->count(), 'nothing reported');
        self::assertSame([OrderStatus::Cancelled, OrderStatus::Cancelled], [$payments[1]->order->refresh()->status, $payments[2]->order->refresh()->status], 'dropped unpaid in time, as any');
    }

    /**
     * A payment found under another code, its own put back and asked with it to the end of its asks: the mark goes once
     * Zibal answers under its own code, so a code changed weeks later holds nothing. And one still marked whose asks
     * ended more than a day before the task comes to it is left as it was given up on.
     */
    public function testAMarkGoesOnceItsOwnCodeAnswersAndOnlyRecentAsksAreHeld(): void
    {
        $second = $this->zibalMethod('زیبال ۲');
        $online = $this->service(OnlinePayments::class);
        $at = static fn(Payment $payment, int $minutes) => Carbon::setTestNow(Carbon::parse($payment->created_at)->addMinutes($minutes));
        $over = 60 * ScheduleSettings::LATE_HOURS + ZibalGateway::PAGE_MINUTES + 1;

        $back = $this->topUp('30000')->payment()->refresh();
        $paid = $this->payOn($back->order, $second);
        $this->zibal->pay((int) $paid->reference);
        self::assertSame(OnlineState::Paid, $online->check($paid->load('method')));
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);
        $at($back, 5);
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertTrue(OnlinePayments::foundMoved($back->refresh()));
        $this->setConfig(false, FakeZibal::MERCHANT);
        $at($back, 60 * ScheduleSettings::LATE_HOURS);
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertFalse(OnlinePayments::foundMoved($back->refresh()), 'answered under its own code: the mark goes');
        foreach ([$over, 60 * 24] as $minutes) {
            $at($back, $minutes);
            $this->service(OnlinePaymentsTask::class)->run();
        }
        // Weeks later the code is changed again.
        $at($back, 60 * 24 * 21);
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertFalse(OnlinePayments::isHeld($back->refresh()), 'asked under its own code to the end of its asks');

        // Marked, the task not run again until two days past its late hours: left as it was.
        $this->setConfig(false, FakeZibal::MERCHANT);
        $late = $this->topUp('20000')->payment()->refresh();
        $paid = $this->payOn($late->order, $second);
        $this->zibal->pay((int) $paid->reference);
        $online->check($paid->load('method'));
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);
        $at($late, 5);
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertTrue(OnlinePayments::foundMoved($late->refresh()));
        $at($late, $over + 60 * 25);
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertFalse(OnlinePayments::isHeld($late->refresh()), 'its asks ended more than a day ago');
    }

    /**
     * Its order paid on another page (cancelled), then Zibal asked under the payment's own code after its page closed says
     * nothing was paid: that word is kept, so a code changed within its late hours neither marks nor holds it.
     */
    public function testACancelledPaymentZibalClosedUnderItsOwnCodeIsNeverHeldForACodeChangedAfter(): void
    {
        $this->reportGroup();
        $online = $this->service(OnlinePayments::class);
        $payment = $this->topUp('50000')->payment()->refresh();
        $other = $this->payOn($payment->order, $this->zibalMethod('زیبال ۲'));
        $this->zibal->pay((int) $other->reference);
        self::assertSame(OnlineState::Paid, $online->check($other->load('method')));
        self::assertSame([PaymentStatus::Cancelled, PaymentService::NOTE_PAID_OTHERWISE], [$payment->refresh()->status, $payment->note]);

        Carbon::setTestNow(Carbon::parse($payment->created_at)->addMinutes(ZibalGateway::PAGE_MINUTES + 2));
        self::assertSame(OnlineState::Closed, $online->check($payment->load('method')), 'Zibal\'s word under its own code');
        self::assertSame(PaymentService::NOTE_PAID_OTHERWISE, $payment->refresh()->note, 'its note kept');
        self::assertTrue(OnlinePayments::closedKnownUnpaid($payment));

        Carbon::setTestNow(Carbon::parse($payment->created_at)->addMinutes(60));
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);
        $over = 60 * ScheduleSettings::LATE_HOURS + ZibalGateway::PAGE_MINUTES + 1;
        foreach ([80, 100, $over, $over + 30] as $minutes) {
            Carbon::setTestNow(Carbon::parse($payment->created_at)->addMinutes($minutes));
            $this->service(OnlinePaymentsTask::class)->run();
        }
        self::assertFalse(OnlinePayments::foundMoved($payment->refresh()) || OnlinePayments::isHeld($payment), 'Zibal said nothing was paid on it');
        self::assertSame(0, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
    }

    /**
     * A payment marked under another code, its own put back, then Zibal under its own code answers paid for another amount:
     * held as never verified, but no old code's hold — the mark goes, and the report never says the shop could not ask;
     * its order waits for support.
     */
    public function testAHeldAnswerUnderItsOwnCodeIsNoOldCodesHold(): void
    {
        $this->reportGroup();
        $pending = $this->markedThenPaidAnotherAmount(cancelled: false);
        try {
            $this->service(OnlinePayments::class)->check($pending->load('method'));
            self::fail('Zibal answered another amount');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
        $this->assertHeldUnder(PaymentService::NOTE_HELD_UNCONFIRMED, $pending);
        self::assertFalse(OnlinePayments::foundMoved($pending), 'answered under its own code: the mark goes');
        $report = (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text');
        self::assertStringNotContainsString('با کد یا کلید قبلی درگاه باز شده بود', $report);
        self::assertStringContainsString('سفارشش پرداخت دیگری نمی‌گیرد', $report);
    }

    /**
     * The same of one cancelled as its order was paid on another page meanwhile, held by the task's ask: the report says
     * to give nothing until its money, never confirmed, is seen at the gateway — and by hand once it is —, never the old
     * code's words, and its customer is told.
     */
    public function testAHeldAnswerUnderItsOwnCodeOnACancelledPaymentIsNoOldCodesHold(): void
    {
        $this->reportGroup();
        $cancelled = $this->markedThenPaidAnotherAmount(cancelled: true);
        Carbon::setTestNow(Carbon::parse($cancelled->created_at)->addMinutes(40));
        $this->service(OnlinePaymentsTask::class)->run();
        $this->assertHeldUnder(PaymentService::NOTE_HELD_UNCONFIRMED, $cancelled);
        self::assertFalse(OnlinePayments::foundMoved($cancelled), 'answered under its own code: the mark goes');
        $report = (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text');
        self::assertStringContainsString(sprintf("پرداخت \u{200E}#%d", $cancelled->id), $report);
        self::assertStringNotContainsString('با کد یا کلید قبلی درگاه باز شده بود', $report);
        self::assertStringContainsString('تا پولش را در پنل درگاه ندیده‌اید چیزی به مشتری ندهید؛ اگر رسیده بود، حقش را دستی بدهید', $report, 'Zibal confirmed nothing');
        self::assertStringNotContainsString('از پولی خبر داده است', $report);
        self::assertContains(self::text(BotText::PaymentHeld, ['order' => $cancelled->order_id]), $this->telegram()->sentTo((int) $this->customer->telegram_id), 'its customer told');
    }

    public function testNoCallbackAddressIsToldApartFromAnotherWebsite(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $gateway = $this->service(GatewayRegistry::class)->forMethod($this->method);
        self::assertInstanceOf(ZibalGateway::class, $gateway);

        try {
            $gateway->open($payment, new OnlineRequest('amo-1-x', 50000, '', 'سفارش'));
            self::fail('no callback address');
        } catch (GatewayUnavailableException $e) {
            self::assertStringContainsString('(HTTP 200, result 140): callbackUrl ارسال نشده است. — no callback address reached Zibal', $e->detail);
        }
    }

    public function testNotPaidYetWaitsWhileItsPageIsOpenThenCloses(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();

        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment), 'the customer may still be on Zibal\'s page');

        Carbon::setTestNow(now()->addMinutes(ZibalGateway::PAGE_MINUTES + 1));
        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);
    }

    public function testVerifiedBeforeIsPaidAndAnotherAmountIsHeldUnverified(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $track = $this->zibal->onlyPayment();
        // Verified once already (an answer that never came back): 201, which names no amount — the inquiry's stands.
        $this->zibal->payments[$track]['status'] = 1;
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame([PaymentStatus::Paid, (string) FakeZibal::REF_NUMBER], [$payment->refresh()->status, $payment->reference]);
        self::assertSame('50000.00', $this->customer->balance());

        $other = $this->topUp('30000', $this->zibalMethod('زیبال ۲'))->payment()->refresh();
        $this->zibal->pay((int) $other->reference);
        $this->zibal->payments[(int) $other->reference]['amount'] = 200000;
        $verifies = count($this->zibal->callsTo(ZibalGateway::VERIFY));
        try {
            $this->service(OnlinePayments::class)->check($other);
            self::fail('another amount is never this payment');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString("Zibal says track id {$other->reference} was paid 200000 Rial, not payment #{$other->id}'s 300000", $e->detail);
        }
        self::assertCount($verifies, $this->zibal->callsTo(ZibalGateway::VERIFY), 'never verified as this payment');
        self::assertSame(2, $this->zibal->payments[(int) $other->reference]['status']);
        $this->assertHeldUnder(PaymentService::NOTE_HELD_UNCONFIRMED, $other);
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testATrackIdZibalDoesNotKnowIsClosed(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        unset($this->zibal->payments[$this->zibal->onlyPayment()]);

        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame(PaymentStatus::Failed, $payment->refresh()->status);
    }

    public function testARefusedMerchantOrDomainOpensNothingAndAnIpRefusalIsAskedAgain(): void
    {
        $logs = $this->logs();

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000', $this->zibalMethod('زیبال', merchant: 'not-a-merchant'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('Zibal would not request a payment (HTTP 200, result 102): merchant یافت نشد. — Zibal knows no such merchant'));

        $this->config(['app.url' => 'https://other.example']);
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('40000', $this->zibalMethod('زیبال ۲'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('result 106): callbackUrl نامعتبر می‌باشد. — the shop\'s address (APP_URL) is not on the website registered'));

        // Held to other IPs at Zibal, or out of reach: nothing changes, and it is asked again later.
        $this->config(['app.url' => 'https://shop.example']);
        $payment = $this->topUp('30000', $this->zibalMethod('زیبال ۳'))->payment()->refresh();
        $this->zibal->ipLocked();
        $this->assertAskedAgain($payment, 'Zibal did not say what came of track id ' . $payment->reference . ' (HTTP 200, result 115)');
        $this->zibal->down();
        $this->assertAskedAgain($payment, 'Zibal is out of reach');
    }

    public function testTheTestAccountMovesNoMoneyAndAPaymentIsAskedOfTheAccountItWasOpenedOn(): void
    {
        $online = $this->service(OnlinePayments::class);
        $live = $this->topUp('50000')->payment()->refresh();
        $this->zibal->pay((int) $live->reference);

        // The owner switches the test account on — the live code kept: a live payment is still asked with that code.
        $this->setConfig(true, FakeZibal::MERCHANT);
        $tried = $this->topUp('30000')->payment()->refresh();
        self::assertSame([ZibalGateway::TEST_MERCHANT, true], [$this->zibal->payments[(int) $tried->reference]['body']['merchant'] ?? null, $tried->invoice['sandbox']]);
        self::assertSame(OnlineState::Paid, $online->check($live->refresh()->load('method')));
        self::assertSame(FakeZibal::MERCHANT, $this->zibal->callsTo(ZibalGateway::VERIFY)[0]['body']['merchant']);

        // Live again: the test payment is closed, never asked — its old link "paid" on the test account would deliver for
        // nothing, its return included.
        $this->setConfig(false, FakeZibal::MERCHANT);
        $this->zibal->pay((int) $tried->reference);
        $calls = count($this->zibal->calls);
        self::assertStringContainsString('پرداخت انجام نشد', (string) $this->browse($tried, "?trackId={$tried->reference}&success=1&status=2")->getBody());
        self::assertSame(OnlineState::Closed, $online->check($tried->refresh()->load('method')));
        self::assertSame([PaymentStatus::Failed, OrderStatus::Pending, PaymentService::NOTE_OPENED_IN_TEST], [$tried->refresh()->status, $tried->order->status, $tried->note]);
        self::assertCount($calls, $this->zibal->calls, 'nothing asked of the test account');
        self::assertSame('50000.00', $this->customer->balance(), 'the live payment only');

        // The test account's merchant typed in place of the live code: its payments are the test account's, and a live
        // one is not asked with it — it would answer it knows nothing of it.
        $open = $this->topUp('20000')->payment()->refresh();
        $this->setConfig(false, ZibalGateway::TEST_MERCHANT);
        $test = $this->topUp('10000')->payment()->refresh();
        self::assertTrue($test->invoice['sandbox']);
        $calls = count($this->zibal->calls);
        $this->assertAskedAgain($open, "Payment #{$open->id} was opened with the Zibal gateway's own merchant code, and its method now keeps the test account's (zibal): it is not asked with that");
        self::assertCount($calls, $this->zibal->calls, 'nothing asked');
    }

    private function topUp(string $amount, ?PaymentMethod $method = null): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method ?? $this->method, OrderType::WalletTopUp, $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $amount, $key));
    }

    /** The customer taps «پرداخت» again on the same order. */
    private function payAgain(Order $order): CheckoutResult
    {
        return $this->service(Checkout::class)->pay($this->customer, $this->method->refresh(), OrderType::WalletTopUp, (string) (int) $order->amount, static fn(?OrderKey $key): Order => $order);
    }

    /**
     * A payment marked under another code (the task's ask refused) — its order paid on another page first, when
     * `$cancelled` —, then paid on Zibal for another amount than asked, and the method's own code put back.
     */
    private function markedThenPaidAnotherAmount(bool $cancelled): Payment
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->setConfig(false, FakeZibal::OTHER_MERCHANT);
        Carbon::setTestNow(Carbon::parse($payment->created_at)->addMinutes(5));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertTrue(OnlinePayments::foundMoved($payment->refresh()), 'marked under the other code');
        if ($cancelled) {
            $other = $this->payOn($payment->order, $this->zibalMethod('زیبال ۲'));
            $this->zibal->pay((int) $other->reference);
            self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($other->load('method')));
            self::assertSame(PaymentStatus::Cancelled, $payment->refresh()->status);
        }
        $this->zibal->pay((int) $payment->reference);
        $this->zibal->payments[(int) $payment->reference]['amount'] = 900000;
        $this->setConfig(false, FakeZibal::MERCHANT);

        return $payment->refresh();
    }

    /** The customer pays the same order on `$method`'s page instead: the payment opened there. */
    private function payOn(Order $order, PaymentMethod $method): Payment
    {
        return $this->service(Checkout::class)->pay($this->customer, $method, OrderType::WalletTopUp, (string) (int) $order->amount, static fn(?OrderKey $key): Order => $order)->payment()->refresh();
    }

    /** The owner sets the method's test switch and merchant code. */
    private function setConfig(bool $testMode, string $merchant): void
    {
        $driver = $this->service(GatewayRegistry::class)->find(ZibalGateway::key()) ?? throw new \LogicException('Zibal is not registered.');
        $this->method->forceFill(['config' => $this->service(MethodSettings::class)->write($driver, ['test_mode' => $testMode, 'merchant' => $merchant])])->save();
    }

    /** Asked about, the payment stays pending and is asked again later — never left to support for it: `$detail` says why. */
    private function assertAskedAgain(Payment $payment, string $detail): void
    {
        try {
            $this->service(OnlinePayments::class)->check($payment->refresh()->load('method'));
            self::fail('Zibal answered');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held, 'asked again later');
            self::assertStringContainsString($detail, $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    /** The customer's browser at the payment's callback address, with `$query`. */
    private function browse(Payment $payment, string $query): ResponseInterface
    {
        return $this->send('GET', (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH) . $query, null, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
    }
}
