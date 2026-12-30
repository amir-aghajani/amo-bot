<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Forms\Fields\Number;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Drivers\PayStar\PayStarDriver;
use App\Modules\Payments\Drivers\PayStar\PayStarGateway;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentConfirmingException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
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
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\HttpTestCase;
use Tests\Support\FakePayStar;

/**
 * PayStar, an online gateway verified with what only the customer's return names: a checkout creates the payment in Rial
 * and leads on to its page, which opens once, at the sum it asks; the return's tracking code and card are kept, and money
 * in is verified with them — inquiry alone saying what came of it, so a forged return changes nothing and an answer lost
 * is asked again. One whose customer never comes back, or whose return verifies nothing, waits as money in, then is held
 * as money on its way back to the payer.
 */
final class PayStarPaymentsTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $method;
    private FakePayStar $paystar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->paystar = $this->outgoingFake(FakePayStar::class);
        $this->customer = $this->customer();
        $this->method = $this->payStarMethod();
    }

    public function testACheckoutCreatesThePaymentInRialAndShowsItsPage(): void
    {
        $result = $this->topUp('50000');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $ref = $this->paystar->onlyPayment();
        $payment = $result->payment()->refresh();
        $invoices = $this->service(OnlineInvoices::class);
        self::assertSame($invoices->callbackUrl($payment) . '?go=1', $result->payLink()->url, 'the shop\'s own page, leading on to PayStar\'s');
        self::assertSame(['50000.00', null], [$result->payLink()->amount, $result->payLink()->fee]);
        self::assertSame(now()->addMinutes(PayStarGateway::PAGE_MINUTES)->getTimestamp(), $result->payLink()->expiresAt?->getTimestamp());
        self::assertStringContainsString('<a href="' . PayStarGateway::API . PayStarGateway::PAYMENT . "?token=tok%2B{$ref}\"", (string) $this->browse($payment, '?go=1')->getBody());
        self::assertCount(0, $this->paystar->callsTo(PayStarGateway::INQUIRY), 'leading on asks nothing');

        $request = $this->paystar->payments[$ref]['request'];
        self::assertSame([500000, $invoices->orderId($payment), $invoices->callbackUrl($payment), 1], [$request['amount'], $request['order_id'], $request['callback'], $request['callback_method']]);
        self::assertSame('Bearer ' . FakePayStar::GATEWAY, $this->paystar->calls[0]['authorization']);
        self::assertSame([$ref, PaymentStatus::Pending], [$payment->reference, $payment->status]);
        $invoice = $payment->invoice ?? [];
        self::assertSame(now()->addMinutes(20 + 10 + 2)->getTimestamp(), $invoice[OnlinePaymentsTask::ASK_UNTIL] ?? null, 'asked at the open pace until PayStar\'s 10 minutes are over for a payment made as its page closes');
        self::assertSame([$ref, 500000, 500000], [$invoice['ref_num'], $invoice['amount'], $invoice['payment_amount']]);
        self::assertStringNotContainsString(FakePayStar::GATEWAY, (string) json_encode($invoice), 'the gateway id only by its fingerprint');
    }

    public function testTheReturnBringsWhatVerifyNeedsAndThePaymentIsPaidOnce(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $ref = $this->paystar->onlyPayment();
        $word = $this->paystar->pay($ref);

        $html = (string) $this->returns($payment, $word)->getBody();

        self::assertStringContainsString('پرداخت شما تایید شد', $html);
        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, $word['tracking_code'], OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status], 'the bank\'s tracking code');
        self::assertSame('50000.00', $this->customer->balance());

        // Back again (a refresh), and asked again by support: nothing twice.
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->returns($payment, $word)->getBody());
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame('50000.00', $this->customer->balance());
        self::assertCount(1, $this->paystar->callsTo(PayStarGateway::VERIFY));
    }

    /** Two returns at once: both read the payment unpaid, the second has its turn once the first settled it. */
    public function testASecondReturnAtTheSameMomentSettlesNothingAndReportsNoMoreMoney(): void
    {
        $online = $this->service(OnlinePayments::class);
        $payment = $this->topUp('50000')->payment()->refresh();
        $word = $this->paystar->pay($this->paystar->onlyPayment());
        $second = Payment::query()->findOrFail($payment->id);
        $logs = $this->logs();

        self::assertSame(OnlineState::Paid, $online->heardReturn($payment, $word));
        self::assertSame(OnlineState::Paid, $online->heardReturn($second, $word));

        self::assertSame('50000.00', $this->customer->balance());
        self::assertFalse($logs->hasErrorRecords(), 'no «more money on it»');
    }

    /** The other one named something else: PayStar answers it with the payment already paid, which is no second one. */
    public function testAForgedReturnThatWaitedForTheSettlementReportsNoMoreMoney(): void
    {
        $online = $this->service(OnlinePayments::class);
        $payment = $this->topUp('50000')->payment()->refresh();
        $word = $this->paystar->pay($this->paystar->onlyPayment());
        $second = Payment::query()->findOrFail($payment->id);
        $logs = $this->logs();

        self::assertSame(OnlineState::Paid, $online->heardReturn($payment, $word));
        self::assertSame(OnlineState::Paid, $online->heardReturn($second, ['tracking_code' => '1', 'card_number' => '111111******1111']));

        self::assertSame('50000.00', $this->customer->balance());
        self::assertFalse($logs->hasErrorRecords(), 'no «more money on it»');
    }

    public function testReturnsOfOneTrackingCodeAndManyCardsKeepOnlyTheNewestFew(): void
    {
        $online = $this->service(OnlinePayments::class);
        $payment = $this->topUp('50000')->payment()->refresh();
        $ref = $this->paystar->onlyPayment();
        $this->paystar->pay($ref);

        $words = array_map(static fn(int $n): array => ['tracking_code' => '1', 'card_number' => sprintf('603799******%04d', $n)], range(1, OnlinePayments::RETURNS_MOST + 3));
        foreach ($words as $word) {
            self::assertTrue($online->keepReturn($payment, $word));
        }

        $payment->refresh();
        self::assertSame(array_slice($words, 3), $payment->invoice['heard'] ?? null);
        self::assertSame(3, $payment->invoice['heard_dropped'] ?? null);
        try {
            $online->check($payment);
            self::fail('verified with a forged card');
        } catch (GatewayUnavailableException) {
            self::assertCount(OnlinePayments::RETURNS_MOST, $this->paystar->callsTo(PayStarGateway::VERIFY), 'one ask verifies no more than are kept');
        }
    }

    public function testAForgedCardOfTheGenuineTrackingCodeNeverKeepsTheGenuineReturnOut(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $word = $this->paystar->pay($this->paystar->onlyPayment());

        $this->returns($payment, ['card_number' => '111111******1111'] + $word);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->returns($payment, $word)->getBody());
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    public function testAForgedReturnDeliversNothingAndTheGenuineOneStillSettlesIt(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $ref = $this->paystar->onlyPayment();

        // Before paying: inquiry says INIT, whatever the return says.
        self::assertStringContainsString('هنوز تایید نشده است', (string) $this->returns($payment, ['tracking_code' => '1', 'card_number' => '111111******1111'])->getBody());
        self::assertCount(0, $this->paystar->callsTo(PayStarGateway::VERIFY), 'never verified on the return\'s word');

        // Paid, but only the forged return kept: verify refuses its signature, and it is asked again.
        $word = $this->paystar->pay($ref);
        try {
            $this->service(OnlinePayments::class)->check($payment->refresh());
            self::fail('verified with a forged card');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
            self::assertStringContainsString("PayStar would not verify payment {$ref} with what the customer's return named (HTTP 200, status -9)", $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->returns($payment, $word)->getBody());
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    /** A genuine return kept, a forged one sent after it: the newest is tried first, and gives way. */
    public function testAForgedReturnAfterTheGenuineOneNeverHidesIt(): void
    {
        $online = $this->service(OnlinePayments::class);
        $payment = $this->topUp('50000')->payment()->refresh();
        $word = $this->paystar->pay($this->paystar->onlyPayment());
        $online->keepReturn($payment, $word);

        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->returns($payment, ['tracking_code' => '1', 'card_number' => '111111******1111'])->getBody());

        self::assertCount(2, $this->paystar->callsTo(PayStarGateway::VERIFY));
        self::assertSame([PaymentStatus::Paid, $word['tracking_code']], [$payment->refresh()->status, $payment->reference]);
    }

    /** Verified, the answer lost: the next ask finds it paid by inquiry, nothing to verify again. */
    public function testAVerifyWhoseAnswerIsLostIsSettledByTheTasksNextAsk(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $word = $this->paystar->pay($this->paystar->onlyPayment());
        $this->answerLost(PayStarGateway::VERIFY, null);

        $this->returns($payment, $word);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        Carbon::setTestNow(now()->addMinutes(ScheduleSettings::CHECK_MINUTES));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertSame('50000.00', $this->customer->balance());
        self::assertCount(1, $this->paystar->callsTo(PayStarGateway::VERIFY));
    }

    /** The customer paid as the page closed and came back minutes later, its order's page closed: paid all the same. */
    public function testAReturnAfterThePageClosedStillSettlesIt(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $ref = $this->paystar->onlyPayment();
        Carbon::setTestNow(now()->addMinutes(PayStarGateway::PAGE_MINUTES + 1));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);

        $word = $this->paystar->pay($ref);
        Carbon::setTestNow(now()->addMinutes(3));
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->returns($payment, $word)->getBody());
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testMoneyWhoseCustomerNeverCameBackWaitsThenIsHeldAsGoingBack(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $ref = $this->paystar->onlyPayment();
        $this->paystar->pay($ref);
        $task = $this->service(OnlinePaymentsTask::class);

        $task->run();
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        self::assertTrue(OnlinePayments::hasMoneyIn($payment));
        self::assertCount(0, $this->paystar->callsTo(PayStarGateway::VERIFY), 'nothing to sign a verify with');

        // PayStar's 10 minutes over: it calls the payment failed, and gives the money back.
        $this->paystar->end($ref, 'FAILED');
        Carbon::setTestNow(now()->addMinutes(PayStarGateway::VERIFY_MINUTES + 1));
        $task->run();
        $this->assertHeldUnder(PaymentService::NOTE_HELD_MONEY_BACK, $payment);
        self::assertSame('0.00', $this->customer->balance());
        // Told what the shop knows, not that nobody could confirm it.
        $told = $this->telegram()->sentTo((int) $this->customer->telegram_id);
        self::assertSame(self::text(BotText::PaymentMoneyBack, ['order' => $payment->order_id]), end($told));
        self::assertStringContainsString("سفارش \u{200E}#{$payment->order_id} ", (string) end($told), 'it comes by itself: which order is said');
    }

    /** The return came, and verify would not take it, or did not answer: money in all the same, never closed as unpaid. */
    #[DataProvider('verifiesThatConfirmNothing')]
    public function testMoneyAVerifyDidNotConfirmIsMarkedThenHeldAsGoingBack(?int $lost, string $end): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $ref = $this->paystar->onlyPayment();
        $word = $this->paystar->pay($ref);
        if ($lost === null) {
            // Its sign key changed at the gateway while the payment was open: PayStar refuses the signature.
            $this->method->forceFill(['config' => $this->service(MethodSettings::class)->write($this->service(PayStarDriver::class), ['gateway_id' => FakePayStar::GATEWAY, 'sign_key' => 'another-key'])])->save();
            $payment = Payment::query()->findOrFail($payment->id);
        } else {
            $this->answerLost(PayStarGateway::VERIFY, new Response($lost, [], ''));
        }

        $this->returns($payment, $word);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        self::assertTrue(OnlinePayments::hasMoneyIn($payment));

        $this->paystar->end($ref, $end);
        Carbon::setTestNow(now()->addMinutes(PayStarGateway::VERIFY_MINUTES + 1));
        $this->service(OnlinePaymentsTask::class)->run();
        $this->assertHeldUnder(PaymentService::NOTE_HELD_MONEY_BACK, $payment);
        self::assertSame('0.00', $this->customer->balance());
    }

    /** @return iterable<string, array{int|null, string}> The HTTP status that came in place of verify's answer (null: its own refusal), and what PayStar then calls the payment */
    public static function verifiesThatConfirmNothing(): iterable
    {
        yield 'refused, then failed' => [null, 'FAILED'];
        yield 'refused, then reversed' => [null, 'REVERSED'];
        yield 'not answered, then failed' => [503, 'FAILED'];
    }

    public function testACancelledPaymentClosesItsPageAndSaysSo(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->paystar->end($this->paystar->onlyPayment(), 'CANCELED');

        self::assertStringContainsString('پرداخت انجام نشد', (string) $this->returns($payment, [], status: '-98')->getBody());
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);
    }

    public function testAPaymentOfLessThanItsPageAskedIsHeldAndNotVerified(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $ref = $this->paystar->onlyPayment();
        $word = $this->paystar->pay($ref);
        $this->paystar->payments[$ref]['asked'] = 490000;

        $this->returns($payment, $word);

        $this->assertHeldUnder(PaymentService::NOTE_HELD_MONEY_BACK, $payment);
        self::assertCount(0, $this->paystar->callsTo(PayStarGateway::VERIFY));
        self::assertSame('0.00', $this->customer->balance());
    }

    /** The same word brought by a server is no answer to the customer: they are told of the hold it makes. */
    public function testAHoldMadeOnAServersCallIsToldToTheCustomer(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $ref = $this->paystar->onlyPayment();
        $word = $this->paystar->pay($ref);
        $this->paystar->payments[$ref]['asked'] = 490000;
        $this->telegram()->reset();

        $this->returns($payment, $word, accept: 'application/json');

        $this->assertHeldUnder(PaymentService::NOTE_HELD_MONEY_BACK, $payment);
        self::assertSame([self::text(BotText::PaymentMoneyBack, ['order' => $payment->order_id])], $this->telegram()->sentTo((int) $this->customer->telegram_id));
    }

    public function testAFeeTheCustomerPaysIsInTheSumThePageAsks(): void
    {
        $this->paystar->payerFee = true;

        $result = $this->topUp('50000');

        // 5,005 Rial: a part of a Toman is shown as one.
        self::assertSame(['50501.00', '501.00'], [$result->payLink()->amount, $result->payLink()->fee]);
        self::assertSame('50000.00', $result->payment()->amount, 'the order is paid at its price');
        $payment = $result->payment()->refresh();
        $this->returns($payment, $this->paystar->pay($this->paystar->onlyPayment()));
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertSame(500000, $this->paystar->callsTo(PayStarGateway::VERIFY)[0]['body']['amount'], 'verified for the order\'s Rial, not the page\'s');
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testAFeePaymentWhoseInquiryNamesTheOrdersOwnSumIsPaid(): void
    {
        $this->paystar->payerFee = true;
        $payment = $this->topUp('50000')->payment()->refresh();
        $ref = $this->paystar->onlyPayment();
        $word = $this->paystar->pay($ref);
        $this->paystar->payments[$ref]['asked'] = 500000;

        $this->returns($payment, $word);

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testAPageTheCustomerWasLedOnToIsNeverShownAgain(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $used = $this->paystar->onlyPayment();
        self::assertSame($payment->id, $this->payAgain($payment->order)->payment()->id, 'not led on yet: the same page');

        // Led on to PayStar's page, and back out of it: its token is used, so the next attempt gets a new one.
        $this->browse($payment, '?go=1');
        $fresh = $this->payAgain($payment->order)->payment()->refresh();
        self::assertNotSame($payment->id, $fresh->id);
        self::assertCount(2, $this->paystar->payments);
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_REPLACED], [$payment->refresh()->status, $payment->note]);
        self::assertStringNotContainsString("tok%2B{$used}", (string) $this->browse($payment, '?go=1')->getBody());

        // Money paid on the used page after all still pays the order.
        $word = $this->paystar->pay($used);
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->returns($payment, $word)->getBody());
        self::assertSame([PaymentStatus::Paid, OrderStatus::Fulfilled], [$payment->refresh()->status, $payment->order->status]);
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** Paid, and the browser closed on the bank's page: «پرداخت» again must not open a second page to pay on. */
    public function testMoneyInOnAPageTheCustomerWasLedOnToRefusesANewOne(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->browse($payment, '?go=1');
        $word = $this->paystar->pay($this->paystar->onlyPayment());

        // Found by the checkout's own ask, then known from before; with no return to verify it with, then one refused.
        $this->assertConfirming($payment);
        $this->assertConfirming($payment);
        $this->service(OnlinePayments::class)->keepReturn($payment->refresh(), ['card_number' => '111111******1111'] + $word);
        $this->assertConfirming($payment);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status, 'never closed as replaced');

        // The return it asks for settles it.
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->returns($payment, $word)->getBody());
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** The bot's old «پرداخت» button, once the money is in: nobody is led on, nor sent to a newer page; the shop asks and says so. */
    public function testNobodyIsLedOnToAPageWithMoneyIn(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $used = $this->paystar->onlyPayment();
        $this->browse($payment, '?go=1');
        $this->paystar->pay($used);
        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment));

        $html = (string) $this->browse($payment, '?go=1')->getBody();
        self::assertStringNotContainsString("tok%2B{$used}", $html);
        self::assertStringContainsString('پرداخت شما رسیده و در حال بررسی است', $html);

        // Replaced before its money was seen: its old words send the customer to pay on the new page.
        $payment->refresh()->forceFill(['status' => PaymentStatus::Failed, 'note' => PaymentService::NOTE_REPLACED])->save();
        self::assertStringContainsString('دوباره پرداخت نکنید', (string) $this->browse($payment, '?go=1')->getBody());
    }

    /** The newer page's own «پرداخت», still in the chat, while the page it replaced has the money: it would be paid twice. */
    public function testNobodyIsLedOnToANewerPageWhileTheOneItReplacedHasMoneyIn(): void
    {
        $replaced = $this->topUp('50000')->payment()->refresh();
        $used = $this->paystar->onlyPayment();
        $this->browse($replaced, '?go=1');
        $fresh = $this->payAgain($replaced->order)->payment()->refresh();
        $shown = fn(): mixed => $this->service(OrderPresenter::class)->payment($fresh->refresh())['link']['url'] ?? null;
        self::assertSame($fresh->link, $shown());
        $this->paystar->pay($used);
        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($replaced));

        $html = (string) $this->browse($fresh, '?go=1')->getBody();
        self::assertStringNotContainsString('core.paystar.ir', $html);
        self::assertStringContainsString('پرداخت شما رسیده و در حال بررسی است', $html);
        self::assertArrayNotHasKey('led', $fresh->refresh()->invoice ?? []);
        self::assertNull($shown(), 'nor does the website\'s order, or the mini app\'s, give its page');

        // Decided by support, the other money is theirs no more to wait for: the newer page is paid on.
        $replaced->refresh()->forceFill(['status' => PaymentStatus::Cancelled])->save();
        self::assertStringContainsString('core.paystar.ir', (string) $this->browse($fresh, '?go=1')->getBody());
    }

    /** The one it replaced held for support: its order is paid no other way, by the newer page's old button neither. */
    public function testNobodyIsLedOnToANewerPageWhileTheOneItReplacedIsHeld(): void
    {
        $replaced = $this->topUp('50000')->payment()->refresh();
        $used = $this->paystar->onlyPayment();
        $this->browse($replaced, '?go=1');
        $fresh = $this->payAgain($replaced->order)->payment()->refresh();
        $shown = fn(): mixed => $this->service(OrderPresenter::class)->payment($fresh->refresh())['link']['url'] ?? null;
        $this->paystar->pay($used);
        $this->service(OnlinePayments::class)->check($replaced);
        $this->paystar->end($used, 'FAILED');
        try {
            $this->service(OnlinePayments::class)->check($replaced);
            self::fail('not held');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
        self::assertTrue($fresh->refresh()->hasOpenPage());

        $html = (string) $this->browse($fresh, '?go=1')->getBody();
        self::assertStringNotContainsString('core.paystar.ir', $html);
        self::assertStringContainsString(sprintf(PaymentHeldException::MONEY_BACK, $replaced->order_id), $html, 'the held one\'s word');
        self::assertArrayNotHasKey('led', $fresh->refresh()->invoice ?? []);
        self::assertNull($shown(), 'nor does the website\'s order, or the mini app\'s, give its page');

        // Whatever the held one's method, as the checkout judges the whole order.
        $replaced->refresh()->forceFill(['payment_method_id' => $this->cubePayMethod()->id])->save();
        self::assertStringNotContainsString('core.paystar.ir', (string) $this->browse($fresh, '?go=1')->getBody());

        // Cancelled by support, it holds nothing.
        $replaced->forceFill(['status' => PaymentStatus::Cancelled])->save();
        self::assertSame($fresh->link, $shown());
        self::assertStringContainsString('core.paystar.ir', (string) $this->browse($fresh, '?go=1')->getBody());
    }

    public function testMoneyFoundOnAReplacedPageRefusesTheNextOneToo(): void
    {
        $replaced = $this->topUp('50000')->payment()->refresh();
        $used = $this->paystar->onlyPayment();
        $this->browse($replaced, '?go=1');
        $fresh = $this->payAgain($replaced->order)->payment()->refresh();
        self::assertSame(PaymentService::NOTE_REPLACED, $replaced->refresh()->note);

        // Paid on the old page after all, found by the shop's own ask: not even the newer page is shown again.
        $this->paystar->pay($used);
        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($replaced));
        $this->assertConfirming($replaced, pages: 2);
        self::assertSame(PaymentStatus::Pending, $fresh->refresh()->status);
    }

    /** Paid on the replaced page a moment ago, nobody having asked about it since: the next tap asks before it opens a third. */
    public function testAReplacedPageIsAskedAboutBeforeAThirdOpens(): void
    {
        $replaced = $this->topUp('50000')->payment()->refresh();
        $used = $this->paystar->onlyPayment();
        $this->browse($replaced, '?go=1');
        $fresh = $this->payAgain($replaced->order)->payment()->refresh();
        $this->browse($fresh, '?go=1');
        $this->paystar->pay($used);

        $this->assertConfirming($replaced, pages: 2);

        // Once the shop's asks of it ended, a checkout asks no more of it either.
        Carbon::setTestNow(now()->addHours(ScheduleSettings::LATE_HOURS + 1));
        $replaced->forceFill(['invoice' => array_diff_key($replaced->invoice ?? [], ['money_in' => true])])->save();
        $asked = count($this->paystar->callsTo(PayStarGateway::INQUIRY));
        self::assertSame(3, $this->payAgain($replaced->order)->payment()->id);
        self::assertCount($asked + 1, $this->paystar->callsTo(PayStarGateway::INQUIRY), 'of the one page still pending');
    }

    /** Held by the shop's own ask between the checkout's look and its page: found under the order's lock, no page is opened. */
    public function testAPaymentHeldMeanwhileOpensNoPageBesideIt(): void
    {
        $held = $this->topUp('50000')->payment()->refresh();
        $held->forceFill(['invoice' => ['held' => 'why', 'led' => true] + ($held->invoice ?? []), 'note' => PaymentService::NOTE_HELD])->save();

        try {
            $this->service(PaymentService::class)->createForOrder($held->order, $this->method);
            self::fail('a page beside it');
        } catch (PaymentHeldException $e) {
            self::assertSame(sprintf(PaymentHeldException::MESSAGE, $held->order_id), $e->getMessage());
        }
        self::assertCount(1, $this->paystar->payments);
    }

    /** Its money in, then the method's gateway id changed: PayStar is not asked with another, so no waiting is promised. */
    public function testMoneyInUnderAnOldGatewayIdPromisesNoConfirmation(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $this->paystar->pay($this->paystar->onlyPayment());
        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment));
        $this->method->forceFill(['config' => $this->service(MethodSettings::class)->write($this->service(PayStarDriver::class), ['gateway_id' => 'another-gateway', 'sign_key' => FakePayStar::SIGN_KEY])])->save();

        try {
            $this->payAgain(Order::query()->findOrFail($payment->order_id));
            self::fail('a second page to pay on');
        } catch (PaymentConfirmingException $e) {
            self::assertSame([true, CheckoutRefusedException::MOVED], [$e->moved, $e->getMessage()], 'the words a check of it says');
        }
    }

    /** The «پرداخت» link of the chat stays after the method's gateway id changed: money paid there would not be asked about. */
    public function testNobodyIsLedOnToThePageOfAnOldGatewayId(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $use = fn(string $id): bool => $this->method->forceFill(['config' => $this->service(MethodSettings::class)->write($this->service(PayStarDriver::class), ['gateway_id' => $id, 'sign_key' => FakePayStar::SIGN_KEY])])->save();
        $use('another-gateway');
        self::assertStringNotContainsString('core.paystar.ir', (string) $this->browse($payment, '?go=1')->getBody());

        $use(FakePayStar::GATEWAY);
        self::assertStringContainsString('core.paystar.ir', (string) $this->browse($payment, '?go=1')->getBody());
    }

    /** With a fee on the payer, the page leading on names what PayStar's page asks, as the checkout does. */
    public function testThePageLeadingOnNamesTheSumPayStarsPageAsks(): void
    {
        $this->paystar->payerFee = true;
        $payment = $this->topUp('50000')->payment()->refresh();

        $html = (string) $this->browse($payment, '?go=1')->getBody();

        self::assertStringContainsString('مبلغ ۵۰٬۵۰۱ تومان را', $html);
        self::assertStringNotContainsString('۵۰٬۰۰۰', $html);
    }

    public function testAPaymentOfAnOldGatewayIdIsAskedOnlyOnceTheIdIsBack(): void
    {
        $settings = $this->service(MethodSettings::class);
        $driver = $this->service(PayStarDriver::class);
        $use = fn(string $id): bool => $this->method->forceFill(['config' => $settings->write($driver, ['gateway_id' => $id, 'sign_key' => FakePayStar::SIGN_KEY])])->save();
        $payment = $this->topUp('50000')->payment()->refresh();
        $word = $this->paystar->pay($this->paystar->onlyPayment());
        $use('another-gateway');

        $this->returns($payment, $word);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        self::assertCount(0, $this->paystar->callsTo(PayStarGateway::INQUIRY));

        $use(FakePayStar::GATEWAY);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check(Payment::query()->findOrFail($payment->id)));
    }

    public function testAWrongCredentialAnotherDomainOrAPayStarOutOfReachOpensNothing(): void
    {
        $logs = $this->logs();

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000', $this->payStarMethod('پی‌استار ۲', gatewayId: 'another-gateway'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('PayStar would not create a payment (HTTP 200, status unauthenticated): شما مجاز نیستید — the gateway id is wrong'));

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('40000', $this->payStarMethod('پی‌استار ۳', signKey: 'another-key'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('status -1): درخواست نامعتبر {"sign":["نامعتبر است"]} — PayStar would not take what it was sent'));

        $this->config(['app.url' => 'https://other.example']);
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('30000', $this->payStarMethod('پی‌استار ۴'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('{"callback":["نامعتبر است"]}'));

        // Out of reach: nothing changes, and the gateway is asked again later.
        $this->config(['app.url' => 'https://shop.example']);
        $payment = $this->topUp('20000')->payment()->refresh();
        $this->paystar->down();
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('out of reach');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    /** The notes name both intervals of «بررسی پرداخت‌های آنلاین» as the panel does. */
    public function testItsNotesNameTheTasksIntervalsAsThePanelDoes(): void
    {
        $notes = implode("\n", $this->service(PayStarDriver::class)->describe()->toArray()['notes']);
        foreach ($this->service(ScheduleSettings::class)->timingFields('online_payments') as $field) {
            if ($field instanceof Number && in_array($field->name, ['online_payments_check_minutes', 'online_payments_late_check_minutes'], true)) {
                self::assertStringContainsString("«{$field->label}»", $notes);
            }
        }
        self::assertStringContainsString('تا ۱۰ دقیقه به فروشگاه برنگردد', $notes);
    }

    private function topUp(string $amount, ?PaymentMethod $method = null): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method ?? $this->method, OrderType::WalletTopUp, $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $amount, $key));
    }

    /** «پرداخت» tapped again is refused — the customer told not to pay again —, and no page is opened beside the `$pages` there are. */
    private function assertConfirming(Payment $payment, int $pages = 1): void
    {
        try {
            $this->payAgain($payment->order);
            self::fail('a second page to pay on');
        } catch (PaymentConfirmingException $e) {
            $words = sprintf(PaymentConfirmingException::MESSAGE, $payment->order_id);
            self::assertSame([422, ['status' => [$words]]], [$e->status(), $e->errors()]);
        }
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));
        self::assertCount($pages, $this->paystar->payments);
    }

    /** «پرداخت» tapped again for the same order. */
    private function payAgain(Order $order): CheckoutResult
    {
        return $this->service(Checkout::class)->pay($this->customer, $this->method, OrderType::WalletTopUp, (string) (int) $order->amount, static fn(?OrderKey $key): Order => $order);
    }

    /** The payment's address opened in the customer's browser. */
    private function browse(Payment $payment, string $query): ResponseInterface
    {
        return $this->send('GET', (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH) . $query, null, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
    }

    /**
     * The customer's browser sent back by PayStar, by a link: `status`, `order_id`, `ref_num` and, on a paid one, the
     * tracking code and the masked card.
     *
     * @param array<string, string> $word
     */
    private function returns(Payment $payment, array $word, string $status = '1', string $accept = 'text/html,application/xhtml+xml,*/*;q=0.8'): ResponseInterface
    {
        $query = ['status' => $status, 'order_id' => (string) ($payment->invoice['order_id'] ?? ''), 'ref_num' => (string) ($payment->invoice['ref_num'] ?? '')] + $word;
        $request = (new ServerRequestFactory())->createServerRequest('GET', $this->service(OnlineInvoices::class)->callbackUrl($payment) . '?' . http_build_query($query))
            ->withQueryParams($query)
            ->withHeader('Accept', $accept);

        return $this->app()->http()->handle($request);
    }
}
