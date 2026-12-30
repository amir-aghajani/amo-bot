<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Http\Urls;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\Controllers\GatewayWebhookController;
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
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\HttpTestCase;
use Tests\Support\FakeCryptoPay;

/**
 * Crypto Pay (@CryptoBot), an online gateway for crypto: a checkout opens an invoice in US dollars at the shop's rate,
 * its address in the bot the customer's page, for as long as the shop shows it; what came of it is asked of getInvoices
 * by its id alone — paid, active, expired, and nothing else —, a paid one held to the shop's reference, currency and
 * amount; its signed webhook only makes the shop ask, and a shop with none set asks by itself. An invoice it does not
 * list is no verdict; the test network is a host of its own, and its payments close once the method is live.
 */
final class CryptoPayPaymentsTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $method;
    private FakeCryptoPay $crypto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->crypto = $this->outgoingFake(FakeCryptoPay::class);
        $this->customer = $this->customer();
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']]]);
        $this->method = $this->cryptoPayMethod();
    }

    public function testACheckoutOpensAnInvoiceInDollarsInTheBot(): void
    {
        $result = $this->topUp('123456');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $payment = $result->payment()->refresh();
        $id = (string) $payment->reference;
        $opened = $this->crypto->invoices[(int) $id];
        self::assertSame($opened['bot_invoice_url'], $result->payLink()->url, 'the address that opens it in the bot');
        self::assertSame('123456.00', $result->payLink()->amount);
        self::assertSame(now()->addMinutes(60)->getTimestamp(), $result->payLink()->expiresAt?->getTimestamp());

        $invoices = $this->service(OnlineInvoices::class);
        $call = $this->crypto->callsTo('/createInvoice')[0];
        self::assertSame(['pay.crypt.bot', FakeCryptoPay::TOKEN], [$call['host'], $call['token']]);
        self::assertSame([
            'currency_type' => 'fiat',
            'fiat' => 'USD',
            'amount' => '1.24',
            'description' => "سفارش \u{200E}#{$payment->order_id}",
            'payload' => $invoices->orderId($payment),
            'paid_btn_name' => 'callback',
            'paid_btn_url' => $invoices->callbackUrl($payment),
            'allow_comments' => false,
            'expires_in' => 3600,
        ], $call['body'], 'the dollars as text, a cent rounded up; ending with the shop\'s page');
        $print = $this->service(GatewayRegistry::class)->credentialPrint($this->method);
        self::assertNotNull($print);
        self::assertSame(['invoice_id' => $id, 'ref' => $invoices->orderId($payment), 'usd' => '1.24', 'rate' => '100000', 'test' => false, 'credential_print' => $print], $payment->invoice);
        self::assertSame([Currency::USD, '1.24', '100000'], [$payment->currency, $payment->currency_amount, $payment->currency_rate]);

        // Tapped again: the same page.
        self::assertSame($payment->id, $this->topUp('123456')->payment()->id);
        self::assertCount(1, $this->crypto->invoices);

        // The coins the owner chose.
        $this->topUp('50000', $this->cryptoPayMethod('Tether', assets: 'USDT,TON'));
        self::assertSame('USDT,TON', $this->crypto->callsTo('/createInvoice')[1]['body']['accepted_assets']);
    }

    public function testWithoutTheShopsDollarItIsNotOffered(): void
    {
        $offered = fn(): array => array_map(static fn(PaymentMethod $method): int => $method->id, $this->service(PaymentMethods::class)->forOrder(OrderType::WalletTopUp, '50000.00', $this->customer));
        self::assertContains($this->method->id, $offered());

        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => false]]]);

        self::assertNotContains($this->method->id, $offered());
    }

    public function testPaidWithNoWebhookSetTheShopFindsItByItself(): void
    {
        $payment = $this->opened();
        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame(['invoice_ids' => $payment->reference], $this->crypto->callsTo('/getInvoices')[0]['query'], 'by its id, no state asked for: «expired» would be left out');

        $this->crypto->pay((string) $payment->reference);
        Carbon::setTestNow(now()->addMinutes(5));
        $this->service(OnlinePaymentsTask::class)->run();

        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, OrderStatus::Fulfilled, '50000.00'], [$payment->status, $payment->order->status, $this->customer->balance()]);
        self::assertSame($payment->invoice['invoice_id'], $payment->reference, 'its reference stays the invoice\'s id');
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame('50000.00', $this->customer->balance(), 'once');
    }

    public function testTheCustomersReturnMakesTheShopAskAndIsNeverBelieved(): void
    {
        $payment = $this->opened();
        self::assertStringContainsString('هنوز تایید نشده است', (string) $this->browse($payment)->getBody());
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->crypto->pay((string) $payment->reference);
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment)->getBody());
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testASignedWebhookMakesTheShopAskAndPaysOnce(): void
    {
        $payment = $this->opened();
        $id = (string) $payment->reference;

        // Its word alone, Crypto Pay still saying it waits: not paid.
        self::assertSame(200, $this->webhook($this->crypto->webhook($id))->getStatusCode());
        self::assertSame([PaymentStatus::Pending, [['invoice_id' => $id]]], [$payment->refresh()->status, $payment->invoice['heard']]);
        self::assertCount(1, $this->crypto->callsTo('/getInvoices'));

        $this->crypto->pay($id);
        $answer = $this->webhook($this->crypto->webhook($id));
        self::assertSame([200, ['received' => true]], [$answer->getStatusCode(), $this->decode($answer)]);
        self::assertSame([PaymentStatus::Paid, $id, '50000.00'], [$payment->refresh()->status, $payment->reference, $this->customer->balance()]);
        self::assertSame([['invoice_id' => $id]], $payment->invoice['heard'], 'the same word, kept once');

        // Sent again (up to 17 times): nothing more, and nothing asked.
        $asked = count($this->crypto->calls);
        self::assertSame(200, $this->webhook($this->crypto->webhook($id))->getStatusCode());
        self::assertSame(['50000.00', $asked], [$this->customer->balance(), count($this->crypto->calls)]);
    }

    public function testAWebhookNotSignedWithTheTokenChangesNothing(): void
    {
        $payment = $this->opened();
        $id = (string) $payment->reference;
        $this->crypto->pay($id);
        $signed = $this->crypto->webhook($id);

        $forged = $this->webhook($this->crypto->webhook($id, token: FakeCryptoPay::TEST_TOKEN));
        self::assertSame([400, GatewayWebhookController::UNSIGNED], [$forged->getStatusCode(), $this->decode($forged)['message']]);
        self::assertSame(400, $this->webhook(['body' => $signed['body'] . ' '] + $signed)->getStatusCode(), 'changed on the way');
        self::assertSame(400, $this->webhook(['headers' => []] + $signed)->getStatusCode(), 'no signature');

        self::assertSame([PaymentStatus::Pending, false], [$payment->refresh()->status, isset($payment->invoice['heard'])]);
        self::assertSame([], $this->crypto->callsTo('/getInvoices'), 'nothing asked on a word nobody signed');
    }

    /** Anything it signs is a 200, or its refusals would switch the whole app's webhooks off. */
    public function testASignedWebhookAboutNothingOfTheShopsIsReceived(): void
    {
        $payment = $this->opened();
        $id = (string) $payment->reference;

        foreach ([['payload' => ['invoice_id' => 999, 'status' => 'paid']], ['update_type' => 'something_new'], ['payload' => null]] as $fields) {
            self::assertSame(200, $this->webhook($this->crypto->webhook($id, $fields))->getStatusCode(), (string) json_encode($fields));
        }
        self::assertFalse(isset($payment->refresh()->invoice['heard']));
        self::assertSame([], $this->crypto->callsTo('/getInvoices'));
    }

    public function testAPaidInvoiceThatDoesNotFitThePaymentIsHeld(): void
    {
        $cases = [
            'another order' => ['payload' => 'amo-1-0000000000'],
            'no order' => ['payload' => null],
            'fewer dollars' => ['amount' => '0.99'],
            'more dollars' => ['amount' => '99.00'],
            'no amount' => ['amount' => null],
            'another currency' => ['fiat' => 'RUB'],
            'a coin for a currency' => ['fiat' => null, 'currency_type' => 'crypto', 'asset' => 'USDT'],
        ];
        $n = 0;
        foreach ($cases as $case => $fields) {
            // Another sum each time: the last one's order waits for support.
            $payment = $this->topUp((string) (100_000 * ++$n))->payment()->refresh();
            $this->crypto->pay((string) $payment->reference);
            $this->crypto->edit((string) $payment->reference, $fields);

            try {
                $this->service(OnlinePayments::class)->check($payment);
                self::fail("{$case}: delivered");
            } catch (GatewayUnavailableException $e) {
                self::assertTrue($e->held, $case);
                self::assertStringContainsString("Crypto Pay said invoice {$payment->reference} was paid for order", $e->detail, $case);
            }
            self::assertSame([PaymentStatus::Pending, true, PaymentService::NOTE_HELD], [$payment->refresh()->status, OnlinePayments::awaitsSupport($payment), $payment->note], $case);
        }
        self::assertSame('0.00', $this->customer->balance());
    }

    /** The dollars come back as another writing of the same number, or a number: the same dollars. */
    public function testTheSameDollarsWrittenAnotherWayAreThePayments(): void
    {
        $n = 0;
        foreach (['0.5', '0.50000000', 0.5] as $written) {
            $payment = $this->opened($this->cryptoPayMethod('Crypto Pay ' . ++$n));
            $this->crypto->pay((string) $payment->reference);
            $this->crypto->edit((string) $payment->reference, ['amount' => $written]);

            self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment), (string) json_encode($written));
        }
    }

    public function testABareListOfInvoicesIsReadToo(): void
    {
        $this->crypto->bare = true;
        $payment = $this->opened();
        $this->crypto->pay((string) $payment->reference);

        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
    }

    public function testAnExpiredInvoiceClosesAndOnePaidLateGoesToTheWallet(): void
    {
        $payment = $this->opened();
        $id = (string) $payment->reference;
        Carbon::setTestNow(now()->addMinutes(61));
        $this->crypto->expire($id);
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);

        // Paid as it ended: its webhook, or support's ask, still settles it.
        $this->crypto->pay($id);
        self::assertSame(200, $this->webhook($this->crypto->webhook($id))->getStatusCode());
        self::assertSame([PaymentStatus::Paid, '50000.00'], [$payment->refresh()->status, $this->customer->balance()]);
    }

    public function testAnInvoiceNotListedOrInAnUnknownStateIsNoVerdict(): void
    {
        $payment = $this->opened();
        $id = (string) $payment->reference;

        $this->crypto->edit($id, ['status' => 'frozen']);
        self::assertStringContainsString("Crypto Pay said invoice {$id} is in a state the shop does not know (frozen)", $this->unanswered($payment));

        $this->crypto->forget($id);
        self::assertStringContainsString("Crypto Pay does not list invoice {$id} of payment #{$payment->id}", $this->unanswered($payment));

        // Past its page too: still nobody's word that nothing was paid.
        Carbon::setTestNow(now()->addMinutes(61));
        $this->unanswered($payment);
        self::assertSame([PaymentStatus::Pending, false], [$payment->refresh()->status, OnlinePayments::isHeld($payment)]);
    }

    public function testOutOfReachItOpensNothingAndSettlesOnceItIsBack(): void
    {
        $this->crypto->down();
        $refused = $this->topUp('50000');
        self::assertSame([CheckoutOutcome::Refused, PaymentStatus::Failed], [$refused->outcome, $refused->payment()->refresh()->status]);

        $this->crypto->up();
        $payment = $this->opened();
        $this->crypto->pay((string) $payment->reference);
        $this->crypto->down();
        self::assertStringContainsString('Crypto Pay is out of reach', $this->unanswered($payment));
        self::assertSame(200, $this->webhook($this->crypto->webhook((string) $payment->reference))->getStatusCode(), 'kept, though it could not be asked about');

        $this->crypto->up();
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** Signed as paid, and Crypto Pay never answering after: support's, never closed as unpaid. */
    public function testOneItSignedAsPaidAndNeverAnswersAboutIsHeld(): void
    {
        $this->reportGroup();
        $payment = $this->opened();
        $this->crypto->pay((string) $payment->reference);
        $this->crypto->down();
        $this->webhook($this->crypto->webhook((string) $payment->reference));

        Carbon::setTestNow($payment->link_expires_at->copy()->addHours(ScheduleSettings::REVIEW_HOURS + 1));
        $this->service(OnlinePaymentsTask::class)->run();

        self::assertSame([PaymentStatus::Pending, true, PaymentService::NOTE_UNFOLLOWED], [$payment->refresh()->status, OnlinePayments::isHeld($payment), $payment->note]);
        self::assertSame(1, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
    }

    public function testARefusalIsSaidInTheLogWithWhatItMeans(): void
    {
        $logs = $this->logs();
        $this->crypto->least = '1';
        $refused = $this->topUp('50000');
        self::assertSame(CheckoutOutcome::Refused, $refused->outcome);
        self::assertTrue($logs->hasWarningThatContains("Payment {$refused->payment()->id} could not be opened on cryptopay: Crypto Pay would not open an invoice (HTTP 400, AMOUNT_TOO_SMALL) — less than Crypto Pay takes"));

        $wrong = $this->topUp('60000', $this->cryptoPayMethod('Wrong', token: FakeCryptoPay::TEST_TOKEN));
        self::assertSame(CheckoutOutcome::Refused, $wrong->outcome, 'the other network\'s token');
    }

    public function testTheTestNetworkIsAHostOfItsOwnAndItsPaymentsCloseOnceTheMethodIsLive(): void
    {
        $method = $this->cryptoPayMethod('Test', token: FakeCryptoPay::TEST_TOKEN, testnet: true);
        $payment = $this->opened($method);
        self::assertSame('testnet-pay.crypt.bot', $this->crypto->calls[0]['host']);
        self::assertStringStartsWith('https://t.me/CryptoTestnetBot?start=', (string) $payment->link);
        self::assertTrue(GatewayRegistry::openedInTest($payment));
        self::assertArrayNotHasKey('credential_print', $payment->invoice ?? [], 'no money moves on it: never held for another token');

        $this->crypto->pay((string) $payment->reference);
        $asked = count($this->crypto->calls);
        $method->update(['config' => $this->cryptoPayMethod('Live')->config]);

        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment->load('method')));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_OPENED_IN_TEST, '0.00'], [$payment->refresh()->status, $payment->note, $this->customer->balance()]);
        self::assertCount($asked, $this->crypto->calls, 'never asked');
    }

    /**
     * The test network may have an invoice of the same number, and the live one refuses the test network's token: while
     * the method is in test mode a live payment is asked of neither, and the live token put back settles it.
     */
    public function testALivePaymentIsNotAskedAboutWhileItsMethodIsInTestMode(): void
    {
        $payment = $this->opened();
        $id = (string) $payment->reference;
        $live = $this->method->config;
        $this->crypto->pay($id);
        $this->crypto->edit($id, ['test' => true]);
        $this->method->update(['config' => $this->cryptoPayMethod('Test', token: FakeCryptoPay::TEST_TOKEN, testnet: true)->config]);

        self::assertStringContainsString("Payment #{$payment->id} was opened on Crypto Pay's main network, and its method is on the test network now", $this->unanswered($payment->load('method')));
        self::assertSame([], $this->crypto->callsTo('/getInvoices'), 'the test token is sent to neither network');
        self::assertSame([PaymentStatus::Pending, false], [$payment->refresh()->status, OnlinePayments::isHeld($payment)]);

        $this->crypto->edit($id, ['test' => false]);
        $this->method->update(['config' => $live]);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment->load('method')));
        self::assertSame('pay.crypt.bot', $this->crypto->callsTo('/getInvoices')[0]['host']);
    }

    /**
     * Another app's token is answered with a list without the invoice: no word that it was not paid. While the method has
     * one — or is in test mode — the payment is not asked about and its customer is told not to pay again; its own token
     * back within the late hours settles it.
     */
    public function testAPaymentOfAnotherAppIsNotAskedAboutAndItsOwnTokenBackSettlesIt(): void
    {
        $live = $this->method->config;
        foreach ($this->otherCredentials() as $case => $other) {
            $payment = $this->opened();
            $this->crypto->pay((string) $payment->reference);
            self::assertStringNotContainsString(FakeCryptoPay::TOKEN, (string) json_encode($payment->invoice), 'a fingerprint alone');
            $this->method->update(['config' => $other]);
            $asked = count($this->crypto->callsTo('/getInvoices'));

            $this->unanswered($payment->load('method'));
            self::assertTrue(OnlinePayments::foundMoved($payment->refresh()), "{$case}: marked, to be held should its asks end so");
            $html = (string) $this->browse($payment)->getBody();
            self::assertStringContainsString('دوباره پرداخت نکنید', $html, $case);
            self::assertStringNotContainsString('درگاه پرداخت الان پاسخ نمی‌دهد', $html, "{$case}: no outage to wait out");
            self::assertCount($asked, $this->crypto->callsTo('/getInvoices'), "{$case}: nothing asked");

            $before = $this->customer->balance();
            $this->method->update(['config' => $live]);
            Carbon::setTestNow($payment->link_expires_at->copy()->addHours(ScheduleSettings::LATE_HOURS)->subMinute());
            $this->service(OnlinePaymentsTask::class)->run();
            self::assertSame([PaymentStatus::Paid, '50000.00'], [$payment->refresh()->status, bcsub($this->customer->balance(), $before, 2)], $case);
        }
    }

    /** Given up on under the other token: each held and reported, however many — none closed as unanswered. */
    public function testPaymentsOfAnotherAppAreHeldWhenGivenUpOn(): void
    {
        $this->reportGroup();
        $live = $this->method->config;
        $sum = 50_000;
        foreach ($this->otherCredentials() as $case => $other) {
            $this->method->update(['config' => $live]);
            // More than the unanswered payments reported in a day for one method (another sum each: another order).
            $payments = [];
            for ($n = 0; $n < 7; $n++) {
                $payments[] = $this->topUp((string) ($sum += 1000))->payment()->refresh();
            }
            $this->method->update(['config' => $other]);
            $reports = ReportMessage::query()->where('topic', Topic::Errors->value)->count();

            Carbon::setTestNow($payments[0]->link_expires_at->copy()->addHours(ScheduleSettings::LATE_HOURS)->addMinute());
            $this->service(OnlinePaymentsTask::class)->run();

            foreach ($payments as $payment) {
                self::assertSame([PaymentStatus::Pending, true, PaymentService::NOTE_HELD_UNCONFIRMED], [$payment->refresh()->status, OnlinePayments::isHeld($payment), $payment->note], $case);
            }
            self::assertSame($reports + 7, ReportMessage::query()->where('topic', Topic::Errors->value)->count(), $case);
        }
    }

    /** Paid, its customer seeing no confirmation and paying the order another way: the first money is never lost unsaid. */
    public function testACancelledPaymentOfAnotherAppIsHeldAndReported(): void
    {
        $this->reportGroup();
        $live = $this->method->config;
        $second = $this->cryptoPayMethod('Second');
        foreach ($this->otherCredentials() as $case => $other) {
            $this->method->update(['config' => $live]);
            $payment = $this->opened();
            $this->crypto->pay((string) $payment->reference);
            $this->method->update(['config' => $other]);
            $this->unanswered($payment->load('method'));

            $order = $payment->order;
            $again = $this->service(Checkout::class)->pay($this->customer, $second, OrderType::WalletTopUp, '50000', static fn(?OrderKey $key): Order => $order)->payment()->refresh();
            $this->crypto->pay((string) $again->reference);
            self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($again));
            self::assertSame(PaymentStatus::Cancelled, $payment->refresh()->status, $case);
            $reports = ReportMessage::query()->where('topic', Topic::Errors->value)->count();

            Carbon::setTestNow($payment->link_expires_at->copy()->addHours(ScheduleSettings::LATE_HOURS)->addMinute());
            $this->service(OnlinePaymentsTask::class)->run();

            self::assertSame([PaymentStatus::Cancelled, true, PaymentService::NOTE_HELD_UNCONFIRMED], [$payment->refresh()->status, OnlinePayments::isHeld($payment), $payment->note], $case);
            self::assertSame($reports + 1, ReportMessage::query()->where('topic', Topic::Errors->value)->count(), $case);
            self::assertStringContainsString('با کد یا کلید قبلی درگاه باز شده بود', (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text'), $case);
        }
    }

    /** The same app's token made anew keeps what stands before its «:»: its open payments are asked with it. */
    public function testATokenMadeAnewForTheSameAppKeepsItsPaymentsAsked(): void
    {
        $payment = $this->opened();
        $this->crypto->pay((string) $payment->reference);
        $this->crypto->token = '123456:BBnEwZWQqQAbsfgPnOLr4FHC8Doa4L7nEw1';
        $this->method->update(['config' => $this->cryptoPayMethod('Anew', token: $this->crypto->token)->config]);

        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment->load('method')));
        self::assertSame($this->crypto->token, $this->crypto->callsTo('/getInvoices')[0]['token']);
    }

    /** Two asks at once: each read the payment before the other settled it. */
    public function testTwoAsksAtOnceSettleItOnce(): void
    {
        $payment = $this->opened();
        $this->crypto->pay((string) $payment->reference);
        $first = Payment::query()->with('method', 'order.user')->findOrFail($payment->id);
        $second = Payment::query()->with('method', 'order.user')->findOrFail($payment->id);

        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($first));
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($second), 'read before the first settled it');
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** Two openings at once: the first kept is the page both show, the other's invoice left to lapse. */
    public function testTwoOpeningsAtOnceKeepOnePage(): void
    {
        $order = $this->service(OrderService::class)->openTopUp($this->customer, 50_000);
        $payment = Payment::query()->create(['order_id' => $order->id, 'payment_method_id' => $this->method->id, 'status' => PaymentStatus::Pending, 'amount' => '50000.00', 'currency' => Currency::USD, 'currency_amount' => '0.50', 'currency_rate' => '100000', 'worth' => '50000.00']);
        $gateway = $this->service(GatewayRegistry::class)->forMethod($this->method);
        self::assertInstanceOf(OnlineGateway::class, $gateway);
        $one = Payment::query()->with('method', 'order.user')->findOrFail($payment->id);
        $two = Payment::query()->with('method', 'order.user')->findOrFail($payment->id);

        $kept = $this->service(OnlineInvoices::class)->open($one, $gateway);
        $other = $this->service(OnlineInvoices::class)->open($two, $gateway);

        self::assertCount(2, $this->crypto->invoices);
        self::assertSame([$kept->link, $kept->reference], [$other->link, $other->reference]);
    }

    /**
     * What the owner may set in place of the token a payment was opened with, neither of which knows its invoice.
     *
     * @return array<string, array<string, mixed>> The method's settings, as its form keeps them
     */
    private function otherCredentials(): array
    {
        return [
            'test mode' => $this->cryptoPayMethod('Test', token: FakeCryptoPay::TEST_TOKEN, testnet: true)->config,
            'another app' => $this->cryptoPayMethod('Other', token: '777777:CCoThErQqQAbsfgPnOLr4FHC8Doa4L7oThE')->config,
        ];
    }

    /** What an ask that comes to no verdict says. */
    private function unanswered(Payment $payment): string
    {
        try {
            $this->service(OnlinePayments::class)->check($payment);
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held, $e->detail);

            return $e->detail;
        }
        self::fail('taken for Crypto Pay\'s word');
    }

    private function opened(?PaymentMethod $method = null): Payment
    {
        return $this->topUp('50000', $method)->payment()->refresh();
    }

    private function topUp(string $amount, ?PaymentMethod $method = null): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method ?? $this->method, OrderType::WalletTopUp, $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $amount, $key));
    }

    /** The customer's browser back at the payment's callback address: the invoice's «Return» button. */
    private function browse(Payment $payment): ResponseInterface
    {
        return $this->send('GET', (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH), null, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
    }

    /**
     * Crypto Pay's update as it posts it, its raw body as signed, to the shop's address for its driver.
     *
     * @param array{body: string, headers: array<string, string>} $update
     */
    private function webhook(array $update): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost' . str_replace('{driver:[a-z0-9]+}', 'cryptopay', Urls::PAYMENT_WEBHOOK))
            ->withBody((new StreamFactory())->createStream($update['body']));
        foreach ($update['headers'] as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app()->http()->handle($request);
    }
}
