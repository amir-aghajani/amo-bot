<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Config\Repository as Config;
use App\Core\Security\Encrypter;
use App\Core\Security\RateLimiter;
use App\Modules\Admin\Api\PaymentsController;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Contracts\NamingByHand;
use App\Modules\Payments\Controllers\CallbackController;
use App\Modules\Payments\Drivers\BitPayIr\BitPayIrDriver;
use App\Modules\Payments\Drivers\BitPayIr\BitPayIrGateway;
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
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Store\Presenters\OrderPresenter;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Persian;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\FakeBitPayIr;

/**
 * BitPay.ir, a payment facilitator: a checkout opens a payment in Rial — its invoice number the payment's own id — and
 * sends the customer to BitPay's page, their browser's way back the callback address. BitPay answers about a payment
 * only with the transaction's id that return carries, so the return keeps it on the payment — for this payment's BitPay
 * id only, a few at most, one past them asked about beside them — and the shop verifies with it: 1 or 11 paid, for the
 * Rial asked and this payment's invoice number only (held otherwise), -4 not paid — waiting while its page takes money
 * and closed after. With nothing kept BitPay is never asked: its page closes as never asked, and support gives the
 * transaction id its panel shows («ثبت شماره تراکنش»). Its published test key is its test service; a payment is
 * verified only with a key of the service it was opened on, and only with the key it was opened with.
 */
final class BitPayIrPaymentsTest extends HttpTestCase
{
    /** Another well-formed key: BitPay answers "no such transaction" (-4) under it. */
    private const OTHER_API = 'zz9y8-x7w6v-u5t4s3r2-q1p0o9n8m-7l6k5j4h3g2f1e0d9c8b7';

    private User $customer;
    private PaymentMethod $method;
    private FakeBitPayIr $bitpay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->bitpay = $this->bitPayIr();
        $this->customer = $this->customer();
        $this->method = $this->bitPayIrMethod();
    }

    public function testItIsAnOnlineGatewayOfAKey(): void
    {
        $driver = new BitPayIrDriver(new Client(), $this->service(Encrypter::class));
        $described = $driver->describe()->toArray();
        self::assertSame(['bitpayir', 'بیت‌پی'], [$described['key'], $described['label']]);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['api' => 'secret'], array_column($described['fields'], 'type', 'name'));
        self::assertSame([52, 52, 52], [strlen(FakeBitPayIr::API), strlen(BitPayIrGateway::TEST_API), strlen(self::OTHER_API)], 'BitPay\'s keys are 52 characters, its test one too');
        self::assertNull($driver->summary(['api' => FakeBitPayIr::API]));
        self::assertSame('حالت آزمایشی: پولی جابه‌جا نمی‌شود', $driver->summary(['api' => BitPayIrGateway::TEST_API]));
        self::assertInstanceOf(NamingByHand::class, $driver->gateway([]), 'support may give it a transaction id');
        $keyless = (new BitPayIrDriver(new Client(), new Encrypter('')))->gateway(['api' => FakeBitPayIr::API]);
        self::assertInstanceOf(CredentialBound::class, $keyless);
        self::assertNull($keyless->credentialPrint(), 'no shop key: no fingerprint kept, the payment asked as before — never refused for ever');
    }

    /**
     * Nothing to ask BitPay with — no return kept on the payment —: its return page sends the customer to support, never
     * «not paid» once its page closed (closed as never asked), and never «confirmed by itself in a few minutes» while the
     * callback's asks are throttled.
     */
    public function testAReturnBitPayCannotBeAskedAboutSendsTheCustomerToSupport(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        foreach (range(1, CallbackController::CALLBACK_ASKS) as $n) {
            $this->browse($payment, '');
        }
        $html = (string) $this->browse($payment, '')->getBody();
        self::assertStringContainsString('این درگاه نتیجه پرداخت را خودکار به فروشگاه خبر نمی‌دهد', $html, 'throttled, answered as it stands');
        self::assertStringNotContainsString('تا چند دقیقه دیگر خودکار تایید می‌شود', $html);

        Carbon::setTestNow(now()->addMinutes(BitPayIrGateway::PAGE_MINUTES + 1));
        $html = (string) $this->browse($payment, '')->getBody();
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_UNASKED], [$payment->refresh()->status, $payment->note]);
        self::assertStringContainsString('با شماره سفارش به پشتیبانی پیام بدهید', $html);
        self::assertStringNotContainsString('پرداخت انجام نشد', $html);
    }

    public function testACheckoutOpensAPaymentInRialAndSendsTheCustomerToBitPaysPage(): void
    {
        $result = $this->topUp('50000');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $id = $this->bitpay->onlyPayment();
        $payment = $result->payment()->refresh();
        $invoices = $this->service(OnlineInvoices::class);
        self::assertSame(BitPayIrGateway::LIVE . "/gateway-{$id}-get", $result->payLink()->url, 'BitPay\'s own page');
        self::assertSame(['50000.00', null], [$result->payLink()->amount, $result->payLink()->fee]);
        self::assertSame(now()->addMinutes(20)->getTimestamp(), $result->payLink()->expiresAt?->getTimestamp());
        self::assertSame([
            'api' => FakeBitPayIr::API,
            'amount' => '500000',
            'redirect' => $invoices->callbackUrl($payment),
            'factorId' => (string) $payment->id,
            'description' => sprintf("سفارش \u{200E}#%d", $payment->order_id),
        ], $this->bitpay->payments[$id]['form'], 'in Rial, the payment\'s own id its invoice number, the address as it is');
        self::assertSame([$id, $id, 500000, false], [$payment->reference, $payment->invoice['id_get'], $payment->invoice['amount'], $payment->invoice['sandbox']]);
        // The key it was opened with, as a fingerprint that gives nothing of it away.
        $print = $payment->invoice['credential_print'] ?? null;
        self::assertIsString($print);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $print);
        self::assertStringNotContainsString($print, FakeBitPayIr::API);
        self::assertStringNotContainsString(FakeBitPayIr::API, (string) json_encode($payment->invoice));
    }

    public function testTheReturnKeepsItsTransactionAndTheShopVerifiesWithItOnce(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->bitpay->onlyPayment();

        // Back with nothing of BitPay's: nothing to ask it with — and nothing will tell the shop, so support checks.
        $html = (string) $this->browse($payment, '')->getBody();
        self::assertStringContainsString('هنوز تایید نشده است', $html);
        self::assertStringContainsString('این درگاه نتیجه پرداخت را خودکار به فروشگاه خبر نمی‌دهد', $html, 'never «automatically within minutes»');
        self::assertCount(0, $this->bitpay->callsTo(BitPayIrGateway::VERIFY));

        $trans = $this->bitpay->pay($id);
        $html = (string) $this->browse($payment, "?trans_id={$trans}&id_get={$id}&factorId={$payment->id}")->getBody();
        self::assertStringContainsString('پرداخت شما تایید شد', $html);
        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, $trans, OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status]);
        self::assertSame('50000.00', $this->customer->balance());
        self::assertSame([['trans_id' => $trans]], $payment->invoice['heard']);
        self::assertSame([['path' => '/payment' . BitPayIrGateway::VERIFY, 'form' => ['api' => FakeBitPayIr::API, 'trans_id' => $trans, 'id_get' => $id, 'json' => '1']]], $this->bitpay->callsTo(BitPayIrGateway::VERIFY));

        // The page opened again: what came of it, BitPay not asked again — never paid twice.
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment, "?trans_id={$trans}&id_get={$id}")->getBody());
        self::assertCount(1, $this->bitpay->callsTo(BitPayIrGateway::VERIFY));
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testACancelledReturnWaitsWhileItsPageIsOpenThenCloses(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->bitpay->onlyPayment();
        $failed = $this->bitpay->fail($id);

        self::assertStringContainsString('هنوز تایید نشده است', (string) $this->browse($payment, "?trans_id={$failed}&id_get={$id}")->getBody(), 'the customer may still pay on its page');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        Carbon::setTestNow(now()->addMinutes(BitPayIrGateway::PAGE_MINUTES + 1));
        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note], 'BitPay was asked: its word, not "never asked"');
        self::assertCount(2, $this->bitpay->callsTo(BitPayIrGateway::VERIFY), 'asked again with the transaction its return kept');

        // One no ask reached while its page was open, a failed return kept on it: given up on long after, asked once
        // more with what was kept — not paid — and closed by that, never held.
        $late = $this->topUp('30000', $this->bitPayIrMethod('بیت‌پی ۲'))->payment()->refresh();
        $this->service(OnlinePayments::class)->heardReturn($late, ['trans_id' => $this->bitpay->fail((string) $late->reference)]);
        $verifies = count($this->bitpay->callsTo(BitPayIrGateway::VERIFY));
        Carbon::setTestNow(now()->addHours(48));
        $this->service(OnlinePayments::class)->close($late->refresh()->load('method'), 24);
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$late->refresh()->status, $late->note]);
        self::assertFalse(OnlinePayments::isHeld($late));
        self::assertCount($verifies + 1, $this->bitpay->callsTo(BitPayIrGateway::VERIFY), 'asked once more before it was given up on');

        // Paid on its page after all, the customer back later: settled still.
        $paid = $this->bitpay->pay($id);
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment, "?trans_id={$paid}&id_get={$id}")->getBody());
        self::assertSame([PaymentStatus::Paid, $paid], [$payment->refresh()->status, $payment->reference]);
        self::assertSame('50000.00', $this->customer->balance());
    }

    /**
     * BitPay names a transaction on a refused card's return as well, and its answer of it is all there will be: asked about
     * for the shop's usual hours, not a day, which would keep the asks of payments that may have been paid waiting. While
     * BitPay cannot be asked it goes on.
     */
    public function testARefusedCardIsAskedAboutNoLongerThanAnyOther(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $trans = $this->bitpay->fail((string) $payment->reference);
        $this->service(OnlinePayments::class)->heardReturn($payment, ['trans_id' => $trans]);
        $this->travel(ScheduleSettings::LATE_HOURS + 1);
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);
        $asked = $this->verifiesOf($trans);

        $this->travel(4);
        self::assertSame($asked, $this->verifiesOf($trans));

        // Named again long after, BitPay out of reach: asked until it answers, then no more.
        $this->bitpay->down();
        try {
            $this->service(OnlinePayments::class)->heardReturn($payment, ['trans_id' => $trans]);
            self::fail('answered');
        } catch (GatewayUnavailableException) {
        }
        $this->travel(4);
        $asked = $this->verifiesOf($trans);
        $this->bitpay->up();
        $this->travel(4);
        self::assertSame($asked + 1, $this->verifiesOf($trans));
        self::assertSame([PaymentStatus::Failed, false], [$payment->refresh()->status, OnlinePayments::isHeld($payment)]);
    }

    public function testVerifiedBeforeIsPaidAndAnAnswerNotShownToBeThisPaymentsIsHeld(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $trans = $this->bitpay->pay((string) $payment->reference);
        // Verified once already (an answer that never came back): 11.
        $this->bitpay->transactions[$trans]['state'] = 'verified';
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->heardReturn($payment, ['trans_id' => $trans]));
        self::assertSame([PaymentStatus::Paid, $trans], [$payment->refresh()->status, $payment->reference]);

        foreach ([
            'another amount' => ['amount' => 200000],
            'another invoice number' => ['factorId' => '999'],
            'no amount said' => ['amount' => null],
            'no invoice number said' => ['factorId' => null],
        ] as $case => $answer) {
            // An order of its own each: one held waits for support, and is paid no other way meanwhile.
            $other = $this->topUp((string) (30000 + 1000 * count($this->bitpay->payments)), $this->bitPayIrMethod("بیت‌پی {$case}"))->payment()->refresh();
            $paid = $this->bitpay->pay((string) $other->reference);
            $this->bitpay->transactions[$paid]['answer'] = $answer;
            self::assertStringContainsString('به بررسی پشتیبانی رسید', (string) $this->browse($other, "?trans_id={$paid}&id_get={$other->reference}")->getBody(), $case);
            $other->refresh();
            self::assertSame(PaymentStatus::Pending, $other->status, $case);
            self::assertTrue(OnlinePayments::isHeld($other), $case);
            self::assertSame(OrderStatus::Pending, $other->order->status, $case);
        }
        self::assertSame('50000.00', $this->customer->balance(), 'the first one alone: nothing held is credited');
    }

    public function testAReturnIsKeptOnlyForItsOwnPaymentsBitPayId(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $other = $this->topUp('30000', $this->bitPayIrMethod('بیت‌پی ۲'))->payment()->refresh();
        $elsewhere = $this->bitpay->pay((string) $other->reference);

        // Under another payment's BitPay id, or not a transaction id: nothing kept, BitPay asked nothing.
        $this->browse($payment, "?trans_id={$elsewhere}&id_get={$other->reference}");
        $this->browse($payment, "?trans_id=12ab&id_get={$id}");
        self::assertArrayNotHasKey('heard', $payment->refresh()->invoice ?? []);
        self::assertCount(0, $this->bitpay->callsTo(BitPayIrGateway::VERIFY));

        // Another payment's transaction under this one's id is kept and asked about: BitPay binds a transaction to the
        // payment it was made on (its guide's -4, "no such transaction", which the fake follows) — the shop's own check is
        // only the invoice number and amount BitPay answers with a paid one.
        self::assertStringContainsString('هنوز تایید نشده است', (string) $this->browse($payment, "?trans_id={$elsewhere}&id_get={$id}")->getBody());
        self::assertSame([['trans_id' => $elsewhere]], $payment->refresh()->invoice['heard']);
        self::assertSame(PaymentStatus::Pending, $payment->status);
        self::assertSame(PaymentStatus::Pending, $other->refresh()->status);
    }

    /**
     * A return's address may be written over and over: a payment keeps the newest few of what its returns name — a newer
     * one taking the oldest one's place, which is asked about once more beside them as it goes —, so a customer's last
     * try, likeliest the paid one, is never the one left out. The few are counted on the payment as it is in its turn,
     * never on a copy read before.
     */
    public function testPastTheFewAPaymentKeepsTheNewestAndAsksAboutTheOldestOnceMoreAsItGoes(): void
    {
        $this->reportGroup();
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $failed = [];
        foreach (range(1, OnlinePayments::RETURNS_MOST) as $n) {
            $failed[] = $trans = $this->bitpay->fail($id);
            $this->browse($payment, "?trans_id={$trans}&id_get={$id}");
        }
        self::assertCount(OnlinePayments::RETURNS_MOST, $payment->refresh()->invoice['heard']);
        Carbon::setTestNow(now()->addSeconds(61));

        // One more, not paid: kept in place of the oldest, which is asked about once more beside them — waiting, its page
        // still open.
        $sixth = $this->bitpay->fail($id);
        $oldest = $this->verifiesOf($failed[0]);
        self::assertStringContainsString('هنوز تایید نشده است', (string) $this->browse($payment, "?trans_id={$sixth}&id_get={$id}")->getBody());
        $heard = $payment->refresh()->invoice['heard'];
        self::assertSame([...array_map(static fn(string $trans): array => ['trans_id' => $trans], array_slice($failed, 1)), ['trans_id' => $sixth]], $heard);
        self::assertSame(1, $payment->invoice['heard_dropped']);
        self::assertSame($oldest + 1, $this->verifiesOf($failed[0]), 'the oldest asked once more as it went');
        self::assertSame(1, $this->verifiesOf($sixth));
        self::assertSame(PaymentStatus::Pending, $payment->status);

        // One more while BitPay is out of reach: kept all the same — a 503 that says it is checked by itself —, and the
        // oldest it took the place of, which could not be asked about, named in the log for support.
        $logs = $this->logs();
        $seventh = $this->bitpay->fail($id);
        $this->bitpay->down();
        $page = $this->browse($payment, "?trans_id={$seventh}&id_get={$id}");
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('نتیجه پرداخت هنوز معلوم نیست', (string) $page->getBody());
        self::assertTrue($logs->hasWarningThatContains("\"{$failed[1]}\"}, which was dropped for a newer one, and its gateway could not be asked about it"));
        $reports = ReportMessage::query()->where('topic', Topic::Errors->value)->pluck('text')->all();
        self::assertCount(1, $reports, 'and to the report group');
        self::assertStringContainsString("<code>{$failed[1]}</code>", $reports[0]);
        self::assertContains(['trans_id' => $seventh], $payment->refresh()->invoice['heard']);
        self::assertCount(OnlinePayments::RETURNS_MOST, $payment->invoice['heard']);
        $this->bitpay->up();

        // One more, paid: kept, asked about — it settles the payment, the customer told, as by any.
        $paid = $this->bitpay->pay($id);
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment, "?trans_id={$paid}&id_get={$id}")->getBody());
        self::assertSame([PaymentStatus::Paid, $paid], [$payment->refresh()->status, $payment->reference]);
        self::assertContains(['trans_id' => $paid], $payment->invoice['heard']);
        self::assertCount(OnlinePayments::RETURNS_MOST, $payment->invoice['heard']);
        self::assertSame('50000.00', $this->customer->balance());
        self::assertNotSame([], $this->telegram()->sentTo(self::TELEGRAM_ID), 'told');

        // The few counted in the payment's turn: a copy read before the others were kept keeps no more than the few.
        $other = $this->topUp('30000', $this->bitPayIrMethod('بیت‌پی ۲'))->payment()->refresh();
        $stale = clone $other;
        $online = $this->service(OnlinePayments::class);
        foreach (range(1, OnlinePayments::RETURNS_MOST) as $n) {
            $online->heardReturn(Payment::query()->with('method')->findOrFail($other->id), ['trans_id' => $this->bitpay->fail((string) $other->reference)]);
        }
        $last = $this->bitpay->fail((string) $other->reference);
        $online->heardReturn($stale, ['trans_id' => $last]);
        self::assertCount(OnlinePayments::RETURNS_MOST, $other->refresh()->invoice['heard']);
        self::assertContains(['trans_id' => $last], $other->invoice['heard']);
    }

    /**
     * Five failed returns kept, the paid one comes back while the callback's asks are throttled: kept in place of the
     * oldest — never left out — and the oldest named in the log, so the shop's next ask settles the payment instead of
     * closing it as unpaid.
     */
    public function testAPaidReturnPastTheFewWhileThrottledIsKeptAndSettlesAtTheNextAsk(): void
    {
        $this->reportGroup();
        $logs = $this->logs();
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $failed = [];
        foreach (range(1, OnlinePayments::RETURNS_MOST) as $n) {
            $failed[] = $trans = $this->bitpay->fail($id);
            $this->browse($payment, "?trans_id={$trans}&id_get={$id}");
        }
        $this->browse($payment, '');
        $paid = $this->bitpay->pay($id);

        $page = $this->browse($payment, "?trans_id={$paid}&id_get={$id}");
        self::assertStringContainsString('هنوز تایید نشده است', (string) $page->getBody(), 'answered as it stands: throttled');
        self::assertSame(0, $this->verifiesOf($paid), 'not asked while throttled');
        self::assertContains(['trans_id' => $paid], $payment->refresh()->invoice['heard'], 'kept');
        self::assertNotContains(['trans_id' => $failed[0]], $payment->invoice['heard']);
        self::assertTrue($logs->hasWarningThatContains("kept in place of the oldest of the 5 its returns keep, {\"trans_id\":\"{$failed[0]}\"}"));
        // The oldest, which nothing will ask about now, told to the report group for support to look for and give by hand.
        $reports = ReportMessage::query()->where('topic', Topic::Errors->value)->pluck('text')->all();
        self::assertCount(1, $reports);
        self::assertStringContainsString("<code>{$failed[0]}</code>", $reports[0]);
        self::assertStringContainsString('«ثبت شماره تراکنش»', $reports[0]);

        // Its page closed meanwhile: the task's ask settles it.
        Carbon::setTestNow(now()->addMinutes(BitPayIrGateway::PAGE_MINUTES + 1));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame([PaymentStatus::Paid, $paid], [$payment->refresh()->status, $payment->reference]);
        self::assertSame('50000.00', $this->customer->balance());
    }

    /**
     * A payment closed as never asked, then cancelled as its order was paid on another page (its note kept): once a return
     * names something on it — kept unasked, or asked —, the website no longer reads it as never asked, as the bot does
     * not; asked and not paid, its note says it was asked.
     */
    public function testAPaymentClosedUnaskedThenCancelledIsNoLongerNeverAskedOnceAReturnNamesSomething(): void
    {
        $online = $this->service(OnlinePayments::class);
        $presenter = $this->service(OrderPresenter::class);
        $first = $this->topUp('50000')->payment()->refresh();
        $id = (string) $first->reference;
        Carbon::setTestNow(now()->addMinutes(BitPayIrGateway::PAGE_MINUTES + 1));
        self::assertSame(OnlineState::Closed, $online->check($first->load('method')));
        $fresh = $this->service(Checkout::class)->pay($this->customer, $this->bitPayIrMethod('بیت‌پی ۲'), OrderType::WalletTopUp, '50000', static fn(?OrderKey $key): Order => $first->order)->payment()->refresh();
        $trans = $this->bitpay->pay((string) $fresh->reference);
        $this->browse($fresh, "?trans_id={$trans}&id_get={$fresh->reference}");
        self::assertSame([PaymentStatus::Cancelled, PaymentService::NOTE_UNASKED], [$first->refresh()->status, $first->note]);
        self::assertTrue($presenter->payment($first->load('method'))['unasked']);

        // A late return kept while the asks were throttled: BitPay has something to be asked with now.
        self::assertTrue($online->keepReturn($first, ['trans_id' => $this->bitpay->fail($id)]));
        self::assertFalse($presenter->payment($first->refresh()->load('method'))['unasked'], 'not «never asked» once a return named something');
        self::assertFalse($online->unaskedNow($first));

        // Another, asked: not paid — closed as asked.
        $online->heardReturn($first, ['trans_id' => $this->bitpay->fail($id)]);
        self::assertSame([PaymentStatus::Cancelled, PaymentService::NOTE_LINK_CLOSED], [$first->refresh()->status, $first->note]);
        self::assertFalse($presenter->payment($first->load('method'))['unasked']);
    }

    /**
     * Words a payment's returns name that nothing will ask about — anyone with the return's address may send them over and
     * over — are told to the report group a few times a payment at most; the log has every one.
     */
    public function testReturnsNoAskWillReachAreReportedAFewTimesAPaymentAtMost(): void
    {
        $this->reportGroup();
        $logs = $this->logs();
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        foreach (range(1, OnlinePayments::RETURNS_MOST) as $n) {
            $this->browse($payment, '?trans_id=' . $this->bitpay->fail($id) . "&id_get={$id}");
        }
        $this->browse($payment, '');

        $dropped = [];
        foreach (range(1, OnlinePayments::RETURNS_MOST) as $n) {
            $dropped[] = $payment->refresh()->invoice['heard'][0]['trans_id'];
            $this->browse($payment, '?trans_id=' . $this->bitpay->fail($id) . "&id_get={$id}");
        }
        $reports = ReportMessage::query()->where('topic', Topic::Errors->value)->pluck('text')->all();
        self::assertCount(3, $reports, 'a few at most');
        foreach (array_slice($dropped, 0, 3) as $n => $trans) {
            self::assertStringContainsString("<code>{$trans}</code>", $reports[$n]);
        }
        self::assertTrue($logs->hasWarningThatContains("{\"trans_id\":\"{$dropped[4]}\"}, which is not asked about again"), 'the log has every one');
    }

    /**
     * A return — or support's transaction id — that could not be kept on the payment (other calls kept theirs each time),
     * BitPay out of reach: nothing will ask about it again, so neither the customer nor support is told it is checked by
     * itself — the customer is sent to support, support told to give it again.
     */
    public function testAWordNeitherKeptNorAskedIsNeverSaidToBeCheckedByItself(): void
    {
        $this->loginAsAdmin();
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $paid = $this->bitpay->pay($id);
        $db = $this->service(ConnectionInterface::class);
        self::assertInstanceOf(Connection::class, $db);
        $payments = $db->getTablePrefix() . 'payments';
        // Every write that would keep it refused, as by other calls at that moment.
        $db->unprepared("CREATE TRIGGER keep_refused BEFORE UPDATE ON {$payments} WHEN NEW.invoice LIKE '%{$paid}%' AND OLD.invoice NOT LIKE '%{$paid}%' BEGIN SELECT RAISE(IGNORE); END;");
        $this->bitpay->down();
        try {
            $page = $this->browse($payment, "?trans_id={$paid}&id_get={$id}");
            self::assertSame(503, $page->getStatusCode());
            self::assertStringContainsString('با شماره سفارش به پشتیبانی پیام بدهید', (string) $page->getBody(), 'never «checked by itself»');

            $down = $this->postJson("/api/admin/payments/{$payment->id}/transaction", ['transaction' => $paid]);
            self::assertSame([503, PaymentsController::GATEWAY_DOWN_UNKEPT], [$down->getStatusCode(), $this->decode($down)['message'] ?? null]);
        } finally {
            $db->unprepared('DROP TRIGGER keep_refused');
        }
        self::assertArrayNotHasKey('heard', $payment->refresh()->invoice ?? []);
        self::assertSame(PaymentStatus::Pending, $payment->status);
    }

    /**
     * Two at once over a payment's kept returns — its turn not had: a hold an ask writes, while a throttled return took
     * the oldest one's place (five written over by another five, as long), never writes the list it read back over it:
     * the newer return stays kept.
     */
    public function testAHoldNeverWritesBackAListOfReturnsWrittenOverMeanwhile(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $online = $this->service(OnlinePayments::class);
        // The oldest paid, for another amount: asking holds it.
        $first = $this->bitpay->pay($id);
        $this->bitpay->transactions[$first]['answer'] = ['amount' => 200000];
        $online->keepReturn($payment, ['trans_id' => $first]);
        foreach (range(2, OnlinePayments::RETURNS_MOST) as $n) {
            $online->keepReturn($payment, ['trans_id' => $this->bitpay->fail($id)]);
        }
        $newer = $this->bitpay->fail($id);

        // As BitPay is asked about the oldest, a throttled return comes and takes its place.
        $bitpay = $this->bitpay;
        $done = false;
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler(static function (RequestInterface $request, array $options) use ($bitpay, $online, $payment, $newer, &$done): PromiseInterface {
            if (!$done && str_ends_with($request->getUri()->getPath(), BitPayIrGateway::VERIFY)) {
                $done = true;
                $online->keepReturn(Payment::query()->with('method')->findOrFail($payment->id), ['trans_id' => $newer]);
            }

            return $bitpay($request, $options);
        });

        try {
            $online->check($payment->refresh()->load('method'));
            self::fail('not held');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
        $payment->refresh();
        self::assertTrue(OnlinePayments::isHeld($payment));
        self::assertContains(['trans_id' => $newer], $payment->invoice['heard'], 'the newer return still kept');
        self::assertNotContains(['trans_id' => $first], $payment->invoice['heard']);
        self::assertSame(1, $payment->invoice['heard_dropped']);
    }

    /**
     * A key the owner changed (or mistyped) is never read as "not paid": BitPay answers -4 under any well-formed key it was
     * not made under, so a payment is asked only with the key it was opened with — not asked meanwhile, and never closed
     * as unpaid for it: settled once that key is back, held for support should the shop give up on it first.
     */
    public function testAPaymentOpenedWithAnotherKeyIsNeverReadAsUnpaid(): void
    {
        $logs = $this->logs();
        $payment = $this->topUp('50000')->payment()->refresh();
        $paid = $this->bitpay->pay((string) $payment->reference);
        $this->setKey(self::OTHER_API);

        $page = $this->browse($payment, "?trans_id={$paid}&id_get={$payment->reference}");
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد', (string) $page->getBody(), 'support checks it — no wait for an answer that will not come');
        self::assertSame([PaymentStatus::Pending, [['trans_id' => $paid]]], [$payment->refresh()->status, $payment->invoice['heard'] ?? null], 'its transaction kept');
        self::assertCount(0, $this->bitpay->callsTo(BitPayIrGateway::VERIFY), 'not asked under the other key');
        self::assertTrue($logs->hasWarningThatContains('was opened with another BitPay.ir API key'));

        // Its page closed meanwhile: still not asked, never closed as unpaid.
        Carbon::setTestNow(now()->addMinutes(BitPayIrGateway::PAGE_MINUTES + 1));
        $online = $this->service(OnlinePayments::class);
        try {
            $online->check($payment->refresh()->load('method'));
            self::fail('asked under the other key');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        // The key it was opened with back: settled.
        $this->setKey(FakeBitPayIr::API);
        self::assertSame(OnlineState::Paid, $online->check($payment->refresh()->load('method')));
        self::assertSame([PaymentStatus::Paid, $paid], [$payment->refresh()->status, $payment->reference]);

        // Another, given up on while the other key is still on: held for support, in the words of a return's.
        $second = $this->topUp('30000', $this->bitPayIrMethod('بیت‌پی ۲'))->payment()->refresh();
        $trans = $this->bitpay->pay((string) $second->reference);
        $this->setKey(self::OTHER_API, $second->method);
        self::assertSame(503, $this->browse($second, "?trans_id={$trans}&id_get={$second->reference}")->getStatusCode());
        Carbon::setTestNow(now()->addHours(48));
        self::assertFalse($online->close($second->refresh()->load('method'), 24));
        $second->refresh();
        self::assertSame([PaymentStatus::Pending, PaymentService::NOTE_UNFOLLOWED_RETURNS], [$second->status, $second->note]);
        self::assertTrue(OnlinePayments::isHeld($second));
        self::assertStringContainsString('what the customer\'s returns named', (string) $second->invoice['held']);
        self::assertStringContainsString('another BitPay.ir API key', (string) $second->invoice['held']);
    }

    /**
     * A customer who paid and closed BitPay's page never named the transaction to the shop: BitPay is never asked, its
     * page closes as never asked — in its own words, as «استعلام از درگاه» says too —, and support gives the transaction
     * id BitPay's panel shows («ثبت شماره تراکنش»), asked as the return would have been: paid, it settles, late as it is.
     */
    public function testAPaymentNoReturnNamedClosesAsNeverAskedAndSupportSettlesItWithTheTransaction(): void
    {
        $this->loginAsAdmin();
        $admin = (string) $this->service(Config::class)->get('admin.username');
        $logs = $this->logs();
        $payment = $this->topUp('50000')->payment()->refresh();
        $paid = $this->bitpay->pay((string) $payment->reference);

        $row = $this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment'];
        self::assertSame([true, true], [$row['actions']['check'], $row['actions']['transaction']]);
        $asked = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/check"));
        self::assertSame(['waiting', false], [$asked['state'], $asked['asked']], 'not BitPay\'s word: it was not asked');

        Carbon::setTestNow(now()->addMinutes(BitPayIrGateway::PAGE_MINUTES + 1));
        $asked = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/check"));
        self::assertSame(['closed', false, 'failed', PaymentService::NOTE_UNASKED], [$asked['state'], $asked['asked'], $asked['payment']['status'], $asked['payment']['description']]);
        self::assertCount(0, $this->bitpay->callsTo(BitPayIrGateway::VERIFY));
        self::assertTrue($asked['payment']['actions']['transaction'], 'support may still give it');

        // What is not a transaction id of BitPay's: refused before anything is asked.
        foreach (['', '12ab', '0'] as $typed) {
            $refused = $this->postJson("/api/admin/payments/{$payment->id}/transaction", ['transaction' => $typed]);
            self::assertSame(422, $refused->getStatusCode(), $typed);
            self::assertArrayHasKey('transaction', $this->decode($refused)['errors'], $typed);
        }
        self::assertCount(0, $this->bitpay->callsTo(BitPayIrGateway::VERIFY));

        // Given while BitPay is out of reach: kept on the payment all the same, for the shop's own asks — and said so.
        $this->bitpay->down();
        $down = $this->postJson("/api/admin/payments/{$payment->id}/transaction", ['transaction' => $paid]);
        self::assertSame([503, PaymentsController::GATEWAY_DOWN_KEPT], [$down->getStatusCode(), $this->decode($down)['message'] ?? null]);
        self::assertSame([PaymentStatus::Failed, [['trans_id' => $paid]]], [$payment->refresh()->status, $payment->invoice['heard'] ?? null]);
        $this->bitpay->up();

        // The one BitPay's panel shows, typed in Persian digits: asked of BitPay, paid — settled, the customer told.
        $answer = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/transaction", ['transaction' => Persian::digits($paid)]));
        self::assertSame(['paid', true, 'paid', $paid, false], [$answer['state'], $answer['asked'], $answer['payment']['status'], $answer['payment']['reference'], $answer['payment']['actions']['transaction']]);
        self::assertSame([['trans_id' => $paid]], $payment->refresh()->invoice['heard']);
        self::assertSame($admin, $payment->reviewer, 'the settlement names who gave the transaction');
        self::assertTrue($logs->hasInfoThatContains("Online payment {$payment->id}: {$admin} of support gave {\"trans_id\":\"{$paid}\"} to ask its gateway with"));
        self::assertSame('50000.00', $this->customer->balance());
        self::assertSame(PaymentStatus::Paid, $payment->status);
        $refused = $this->postJson("/api/admin/payments/{$payment->id}/transaction", ['transaction' => $paid]);
        self::assertSame([422, 'این پرداخت انجام شده است.'], [$refused->getStatusCode(), $this->decode($refused)['errors']['status'][0] ?? null]);

        // Five failed returns kept already: the one support gives takes the oldest one's place, and settles it all the same.
        $tried = $this->topUp('30000', $this->bitPayIrMethod('بیت‌پی ۲'))->payment()->refresh();
        $online = $this->service(OnlinePayments::class);
        foreach (range(1, OnlinePayments::RETURNS_MOST) as $n) {
            $online->heardReturn(Payment::query()->with('method')->findOrFail($tried->id), ['trans_id' => $this->bitpay->fail((string) $tried->reference)]);
        }
        $late = $this->bitpay->pay((string) $tried->reference);
        $answer = $this->decode($this->postJson("/api/admin/payments/{$tried->id}/transaction", ['transaction' => $late]));
        self::assertSame(['paid', 'paid', $late], [$answer['state'], $answer['payment']['status'], $answer['payment']['reference']]);
        self::assertCount(OnlinePayments::RETURNS_MOST, $tried->refresh()->invoice['heard']);
        self::assertContains(['trans_id' => $late], $tried->invoice['heard']);
        self::assertSame($admin, $tried->reviewer);

        // A return kept unasked (throttled) was the paid one, support gives another: settled by the return's, so nobody of
        // support is named on it — nor on a settlement support's «استعلام از درگاه» brings.
        $unasked = $this->topUp('25000', $this->bitPayIrMethod('بیت‌پی ۴'))->payment()->refresh();
        $returned = $this->bitpay->pay((string) $unasked->reference);
        $online->keepReturn($unasked, ['trans_id' => $returned]);
        $answer = $this->decode($this->postJson("/api/admin/payments/{$unasked->id}/transaction", ['transaction' => $this->bitpay->fail((string) $unasked->reference)]));
        self::assertSame(['paid', $returned], [$answer['payment']['status'], $answer['payment']['reference']]);
        self::assertNull($unasked->refresh()->reviewer);
        $checked = $this->topUp('24000', $this->bitPayIrMethod('بیت‌پی ۵'))->payment()->refresh();
        $online->keepReturn($checked, ['trans_id' => $this->bitpay->pay((string) $checked->reference)]);
        self::assertSame('paid', $this->decode($this->postJson("/api/admin/payments/{$checked->id}/check"))['payment']['status']);
        self::assertNull($checked->refresh()->reviewer);

        // Its order closed meanwhile (left unpaid): the late money goes to the customer's wallet, as any late answer's.
        $dropped = $this->topUp('20000', $this->bitPayIrMethod('بیت‌پی ۳'))->payment()->refresh();
        $kept = $this->bitpay->pay((string) $dropped->reference);
        Order::query()->whereKey($dropped->order_id)->update(['status' => OrderStatus::Cancelled->value, 'notes' => OrderService::NOTE_EXPIRED]);
        $answer = $this->decode($this->postJson("/api/admin/payments/{$dropped->id}/transaction", ['transaction' => $kept]));
        self::assertSame(['paid', 'paid', true], [$answer['state'], $answer['payment']['status'], $answer['payment']['to_wallet']]);
        self::assertSame('149000.00', $this->customer->balance(), 'the four top-ups, and the dropped one\'s money');
    }

    /** A gateway that takes no transaction id by hand is not offered «ثبت شماره تراکنش»; asked for it, it says so. */
    public function testOnlyAGatewayThatTakesATransactionIdIsOfferedIt(): void
    {
        $this->loginAsAdmin();
        $cube = $this->cardPayment($this->topUpOrder($this->customer, '50000.00'), $this->cubePayMethod(), ['link' => 'https://pay.example/x', 'link_expires_at' => now()->addMinutes(20), 'reference' => 'ab12']);

        $row = $this->decode($this->get("/api/admin/payments/{$cube->id}"))['payment'];
        self::assertSame([true, false], [$row['actions']['check'], $row['actions']['transaction']]);
        $refused = $this->postJson("/api/admin/payments/{$cube->id}/transaction", ['transaction' => '25000']);
        self::assertSame([422, 'این درگاه شماره تراکنش نمی‌گیرد؛ نتیجه را با «استعلام از درگاه» بپرسید.'], [$refused->getStatusCode(), $this->decode($refused)['errors']['status'][0] ?? null]);
    }

    /** The return is the transaction's only copy: past CALLBACK_ASKS, the asking is throttled — never its keeping. */
    public function testAThrottledReturnIsKeptAllTheSame(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        foreach (range(1, CallbackController::CALLBACK_ASKS) as $n) {
            $this->browse($payment, '');
        }
        $paid = $this->bitpay->pay($id);

        $page = $this->browse($payment, "?trans_id={$paid}&id_get={$id}");
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('هنوز تایید نشده است', (string) $page->getBody(), 'answered as it stands');
        self::assertSame([['trans_id' => $paid]], $payment->refresh()->invoice['heard'] ?? null, 'kept');
        self::assertCount(0, $this->bitpay->callsTo(BitPayIrGateway::VERIFY), 'not asked: throttled');

        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame([PaymentStatus::Paid, $paid], [$payment->refresh()->status, $payment->reference]);
    }

    /** A throttle that cannot count asks nothing, but never costs a return its transaction: it is kept, and asked with later. */
    public function testAReturnIsKeptWhileTheThrottleCannotCount(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $paid = $this->bitpay->pay($id);
        $logs = $this->logs();
        // Its folder cannot be made: a file stands where it would be.
        $blocked = $this->scratchDir() . '/not-a-folder';
        file_put_contents($blocked, '');
        $this->swap(RateLimiter::class, new RateLimiter($blocked . '/throttle'), CallbackController::class);

        $page = $this->browse($payment, "?trans_id={$paid}&id_get={$id}");

        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('هنوز تایید نشده است', (string) $page->getBody());
        self::assertSame([['trans_id' => $paid]], $payment->refresh()->invoice['heard'] ?? null, 'kept');
        self::assertCount(0, $this->bitpay->callsTo(BitPayIrGateway::VERIFY), 'not asked');
        self::assertTrue($logs->hasErrorThatContains("Payment {$payment->id}'s callback came, but its gateway was not asked"));
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
    }

    /** A payment paid already answers paid to a return, whatever BitPay can say now of the transaction it names. */
    public function testAReturnToAPaidPaymentAnswersPaidWhileBitPayIsOutOfReach(): void
    {
        $logs = $this->logs();
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = (string) $payment->reference;
        $paid = $this->bitpay->pay($id);
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment, "?trans_id={$paid}&id_get={$id}")->getBody());

        $other = $this->bitpay->fail($id);
        $this->bitpay->down();
        $page = $this->browse($payment, "?trans_id={$other}&id_get={$id}");
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $page->getBody());
        self::assertTrue($logs->hasWarningThatContains($other), 'what it named, for support');
        self::assertSame([PaymentStatus::Paid, $paid], [$payment->refresh()->status, $payment->reference]);
    }

    /** BitPay answers in a 200: a "no such transaction" in any other is nobody's word — never read as unpaid. */
    public function testAnAnswerNotInA200SaysNothing(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $failed = $this->bitpay->fail((string) $payment->reference);
        $this->bitpay->status = 502;

        self::assertSame(503, $this->browse($payment, "?trans_id={$failed}&id_get={$payment->reference}")->getStatusCode());
        Carbon::setTestNow(now()->addMinutes(BitPayIrGateway::PAGE_MINUTES + 1));
        $online = $this->service(OnlinePayments::class);
        try {
            $online->check($payment->refresh());
            self::fail('a 502 read');
        } catch (GatewayUnavailableException $e) {
            self::assertStringContainsString('(HTTP 502, code -4)', $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->bitpay->status = 200;
        self::assertSame(OnlineState::Closed, $online->check($payment));
        self::assertSame(PaymentStatus::Failed, $payment->refresh()->status);
    }

    public function testTheTestKeyIsItsTestServiceAndAPaymentIsVerifiedOnlyWithAKeyOfItsService(): void
    {
        $tried = $this->topUp('20000', $this->bitPayIrMethod('بیت‌پی آزمایشی', BitPayIrGateway::TEST_API))->payment()->refresh();
        self::assertSame([BitPayIrGateway::TEST . "/gateway-{$tried->reference}-get", true], [$tried->link, $tried->invoice['sandbox']]);
        self::assertCount(1, $this->bitpay->callsTo('/payment-test' . BitPayIrGateway::SEND));
        $trans = $this->bitpay->pay((string) $tried->reference);
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($tried, "?trans_id={$trans}&id_get={$tried->reference}")->getBody());
        self::assertCount(1, $this->bitpay->callsTo('/payment-test' . BitPayIrGateway::VERIFY));

        // A live payment's customer back while the owner tries the test key out: kept, never asked of the test service —
        // it could say "paid" for nothing.
        $live = $this->topUp('50000')->payment()->refresh();
        $paid = $this->bitpay->pay((string) $live->reference);
        $this->setKey(BitPayIrGateway::TEST_API);
        $page = $this->browse($live, "?trans_id={$paid}&id_get={$live->reference}");
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد', (string) $page->getBody(), 'its key not the method\'s now: support checks it');
        self::assertSame([['trans_id' => $paid]], $live->refresh()->invoice['heard'] ?? null);
        self::assertCount(0, $this->bitpay->callsTo('/payment' . BitPayIrGateway::VERIFY));
        // Meanwhile one opened on the test service, its customer back without paying.
        $test = $this->topUp('25000')->payment()->refresh();
        self::assertTrue($test->invoice['sandbox']);
        $failed = $this->bitpay->fail((string) $test->reference);
        self::assertStringContainsString('هنوز تایید نشده است', (string) $this->browse($test, "?trans_id={$failed}&id_get={$test->reference}")->getBody());

        // The live key back: what the live one's return kept settles it, the customer long gone.
        $online = $this->service(OnlinePayments::class);
        $this->setKey(FakeBitPayIr::API);
        self::assertSame(OnlineState::Paid, $online->check($live->refresh()->load('method')));
        self::assertSame([PaymentStatus::Paid, $paid], [$live->refresh()->status, $live->reference]);
        // The test one is never paid now — were the test service to say so —, nor asked: closed at once, its page still
        // open, in its own words — never held.
        $this->bitpay->transactions[$failed]['state'] = 'paid';
        $verifies = count($this->bitpay->callsTo(BitPayIrGateway::VERIFY));
        self::assertSame(OnlineState::Closed, $online->check($test->refresh()->load('method')));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_OPENED_IN_TEST], [$test->refresh()->status, $test->note]);
        self::assertFalse(OnlinePayments::isHeld($test));
        self::assertCount($verifies, $this->bitpay->callsTo(BitPayIrGateway::VERIFY), 'nothing asked of it');
        // One no return named closes so too — never as "never asked" (its money did not move, it is no case for support).
        $this->setKey(BitPayIrGateway::TEST_API);
        $silent = $this->topUp('15000')->payment()->refresh();
        $this->setKey(FakeBitPayIr::API);
        self::assertSame(OnlineState::Closed, $online->check($silent->refresh()->load('method')));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_OPENED_IN_TEST], [$silent->refresh()->status, $silent->note]);
    }

    public function testAWrongKeyOrAnotherSiteOpensNothingAndAnOutageIsAskedAgain(): void
    {
        $logs = $this->logs();

        // As BitPay's guide has it: -1 for a key that is not 52 characters, -4 for a well-formed one it does not know.
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000', $this->bitPayIrMethod('بیت‌پی', str_repeat('x', 51)))->outcome);
        self::assertTrue($logs->hasWarningThatContains('BitPay.ir would not open a payment (HTTP 200, code -1) — the API key is not one of BitPay\'s 52 characters'));
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('45000', $this->bitPayIrMethod('بیت‌پی ۱', self::OTHER_API))->outcome);
        self::assertTrue($logs->hasWarningThatContains('(HTTP 200, code -4) — the API key is not a gateway\'s BitPay knows'));

        $this->config(['app.url' => 'https://other.example']);
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('40000', $this->bitPayIrMethod('بیت‌پی ۲'))->outcome);
        self::assertCount(2, array_filter($logs->getRecords(), static fn($record): bool => str_contains($record->message, '(HTTP 200, code -4)')));

        // Out of reach as the customer comes back: their transaction kept, nothing else changed — and asked again later.
        $this->config(['app.url' => 'https://shop.example']);
        $payment = $this->topUp('30000', $this->bitPayIrMethod('بیت‌پی ۳'))->payment()->refresh();
        $trans = $this->bitpay->pay((string) $payment->reference);
        $this->bitpay->down();
        self::assertSame(503, $this->browse($payment, "?trans_id={$trans}&id_get={$payment->reference}")->getStatusCode());
        self::assertSame([PaymentStatus::Pending, [['trans_id' => $trans]]], [$payment->refresh()->status, $payment->invoice['heard'] ?? null]);
        $this->bitpay->up();
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
    }

    /**
     * Support's «ثبت شماره تراکنش» and «استعلام از درگاه» on a payment of a key changed since say so — put the old key
     * back to ask, or look in its panel —, never that the gateway does not answer and the shop asks again by itself. The
     * old key back, asked: settled.
     */
    public function testSupportsAsksOfAnOldKeysPaymentSaySo(): void
    {
        $this->loginAsAdmin();
        $payment = $this->topUp('50000')->payment()->refresh();
        $paid = $this->bitpay->pay((string) $payment->reference);
        $this->setKey(self::OTHER_API);

        $typed = $this->postJson("/api/admin/payments/{$payment->id}/transaction", ['transaction' => $paid]);
        self::assertSame([503, PaymentsController::GATEWAY_MOVED_KEPT], [$typed->getStatusCode(), $this->decode($typed)['message'] ?? null]);
        self::assertSame([['trans_id' => $paid]], $payment->refresh()->invoice['heard'] ?? null, 'kept on it');
        $asked = $this->postJson("/api/admin/payments/{$payment->id}/check");
        self::assertSame([503, PaymentsController::GATEWAY_MOVED], [$asked->getStatusCode(), $this->decode($asked)['message'] ?? null]);
        self::assertSame(0, $this->verifiesOf($paid), 'never asked under the other key');

        $this->setKey(FakeBitPayIr::API);
        $asked = $this->postJson("/api/admin/payments/{$payment->id}/check");
        self::assertSame([200, 'paid'], [$asked->getStatusCode(), $this->decode($asked)['state'] ?? null]);
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    /**
     * Its transaction kept from its return under a key changed since, then the order paid on another method's page: the
     * old payment, cancelled with the order's other open payments, is held for support as never confirmed once its asks
     * end — never dropped unsaid, nothing settled —, and reported; its customer is told nothing unprompted.
     */
    public function testACancelledPaymentOfAnOldKeyWithItsTransactionKeptIsHeldWhenItsAsksEnd(): void
    {
        $this->reportGroup();
        $first = $this->topUp('50000')->payment()->refresh();
        $order = $first->order;
        $paid = $this->bitpay->pay((string) $first->reference);
        $this->setKey(self::OTHER_API);
        $this->browse($first, "?trans_id={$paid}&id_get={$first->reference}");
        self::assertSame([['trans_id' => $paid]], $first->refresh()->invoice['heard'] ?? null, 'its transaction kept');

        $fresh = $this->service(Checkout::class)->pay($this->customer, $this->bitPayIrMethod('بیت‌پی ۲'), OrderType::WalletTopUp, '50000', static fn(?OrderKey $key): Order => $order)->payment()->refresh();
        $trans = $this->bitpay->pay((string) $fresh->reference);
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($fresh, "?trans_id={$trans}&id_get={$fresh->reference}")->getBody());
        self::assertSame(PaymentStatus::Cancelled, $first->refresh()->status);

        foreach ([5, BitPayIrGateway::PAGE_MINUTES + 1, 60 * ScheduleSettings::LATE_HOURS] as $minutes) {
            Carbon::setTestNow(Carbon::parse($first->created_at)->addMinutes($minutes));
            $this->service(OnlinePaymentsTask::class)->run();
        }
        self::assertFalse(OnlinePayments::isHeld($first->refresh()), 'not while its late hours run: the old key may be put back');
        foreach ([60 * ScheduleSettings::LATE_HOURS + BitPayIrGateway::PAGE_MINUTES + 1, 60 * 48] as $minutes) {
            Carbon::setTestNow(Carbon::parse($first->created_at)->addMinutes($minutes));
            $this->service(OnlinePaymentsTask::class)->run();
        }
        $this->assertHeldUnder(PaymentService::NOTE_HELD_UNCONFIRMED, $first);
        self::assertSame(PaymentStatus::Cancelled, $first->status);
        self::assertSame('50000.00', $this->customer->balance(), 'the new page\'s money only');
        self::assertSame(0, $this->verifiesOf($paid), 'never asked under the other key');
        self::assertNotContains(self::text(BotText::PaymentHeld, ['order' => $order->id]), $this->telegram()->sentTo((int) $this->customer->telegram_id), 'told nothing unprompted');
        $report = (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text');
        self::assertStringContainsString('با کد یا کلید قبلی درگاه باز شده بود', $report, 'support told to look in the old key\'s panel');
    }

    private function topUp(string $amount, ?PaymentMethod $method = null): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method ?? $this->method, OrderType::WalletTopUp, $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $amount, $key));
    }

    /** The owner sets the method's key (the setUp's method's, or `$method`'s). */
    private function setKey(string $api, ?PaymentMethod $method = null): void
    {
        $driver = $this->service(GatewayRegistry::class)->find(BitPayIrGateway::key()) ?? throw new \LogicException('BitPay.ir is not registered.');
        ($method ?? $this->method)->forceFill(['config' => $this->service(MethodSettings::class)->write($driver, ['api' => $api])])->save();
    }

    /** The task run every ten minutes for `$hours`, as the scheduler does by itself. */
    private function travel(int $hours): void
    {
        for ($run = 0; $run < $hours * 6; $run++) {
            Carbon::setTestNow(now()->addMinutes(10));
            $this->service(OnlinePaymentsTask::class)->run();
        }
    }

    /** How many times BitPay was asked about transaction `$trans`. */
    private function verifiesOf(string $trans): int
    {
        return count(array_filter($this->bitpay->callsTo(BitPayIrGateway::VERIFY), static fn(array $call): bool => ($call['form']['trans_id'] ?? null) === $trans));
    }

    /** The customer's browser at the payment's callback address, with `$query`. */
    private function browse(Payment $payment, string $query): ResponseInterface
    {
        return $this->send('GET', (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH) . $query, null, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
    }
}
