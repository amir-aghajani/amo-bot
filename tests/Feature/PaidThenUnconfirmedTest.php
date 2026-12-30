<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentConfirmingException;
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
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;
use Tests\Support\FakeAban;
use Tests\Support\FakePayPing;
use Tests\Support\FakeVandar;
use Tests\Support\FakeZarinpal;
use Tests\Support\FakeZibal;

/**
 * The gateways asked twice — what came of a payment, then to confirm the money they said is in (AbanGateway, PayPing,
 * Vandar, Zarinpal, Zibal) —, that money said and its confirming failed, whatever the failure: the payment is marked as
 * one with money in, so no second page opens beside it and it is settled once by a later ask; and whatever the gateway
 * says of it from then on — given back, expired, failed, unknown — leaves it to support, reported and told to its
 * customer, never closed as unpaid. One the gateway says so of with no money ever said is only closed, as ever.
 */
final class PaidThenUnconfirmedTest extends HttpTestCase
{
    private const FAKES = ['aban' => FakeAban::class, 'payPing' => FakePayPing::class, 'vandar' => FakeVandar::class, 'zarinpal' => FakeZarinpal::class, 'zibal' => FakeZibal::class];

    /** What of the address each confirms money at. */
    private const VERIFY = ['aban' => '/verify', 'payPing' => '/v3/pay/verify', 'vandar' => '/verify', 'zarinpal' => '/verify.json', 'zibal' => '/v1/verify'];

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->customer = $this->customer();
        $this->reportGroup();
    }

    #[DataProvider('failures')]
    public function testMoneySaidInAndNotConfirmedIsMarkedAndSettledOnceByALaterAsk(string $gateway, ?Response $instead): void
    {
        $fake = $this->outgoingFake(self::FAKES[$gateway]);
        $method = $this->method($gateway);
        $payment = $this->topUp($method)->payment()->refresh();
        $this->pay($fake, $payment);

        // The customer, back from the page, taps «پرداخت» again as it is about to close: the ask says the money is in.
        Payment::query()->whereKey($payment->id)->update(['link_expires_at' => now()->addMinute()]);
        $this->answerLost(self::VERIFY[$gateway], $instead);
        $again = $this->payAgain($payment, $method);

        self::assertSame($payment->id, $again->payment()->id, 'no second page beside the money');
        self::assertSame(1, Payment::query()->count());
        self::assertTrue(OnlinePayments::awaitsMoney($payment->refresh()));
        self::assertSame(PaymentStatus::Pending, $payment->status);
        self::assertSame(0, ReportMessage::query()->count(), 'nothing for support yet: it is asked again');

        // Past the hours a page nobody paid on is closed in: asked on, and settled as the gateway answers.
        Carbon::setTestNow($payment->created_at?->copy()->addHours(ScheduleSettings::LATE_HOURS + 2));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertSame('50000.00', $this->customer->balance());
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame('50000.00', $this->customer->balance(), 'once');
    }

    /** @return iterable<string, array{string, Response|null}> How the confirming failed; null: nothing in time */
    public static function failures(): iterable
    {
        foreach (array_keys(self::FAKES) as $gateway) {
            yield "{$gateway}: nothing in time" => [$gateway, null];
            yield "{$gateway}: an error after the work" => [$gateway, new Response(500, ['Content-Type' => 'application/json'], '{"message": "Server Error"}')];
        }
        yield 'aban: too many requests' => ['aban', new Response(429, ['Content-Type' => 'application/json'], '{"detail": "Too many requests"}')];
        yield 'aban: not paid yet, says the claim' => ['aban', self::says(402, ['error' => ['code' => 'not_yet_paid', 'message' => 'No payment has been recorded for this invoice yet']])];
        yield 'payPing: another reference, says the verify' => ['payPing', self::says(400, ['metaData' => ['code' => 133, 'errors' => [['message' => 'اطلاعات پرداخت نامعتبر می‌باشد']]]])];
        yield 'vandar: the result was given before' => ['vandar', self::says(422, ['status' => 0, 'errors' => ['نتیجه تراکنش قبلا از طرف وندار اعلام گردیده.']])];
        yield 'zarinpal: no active paid try' => ['zarinpal', self::says(400, ['data' => [], 'errors' => ['code' => -51, 'message' => 'Session is not valid, session is not active paid try.']])];
        yield 'zibal: not paid, or failed' => ['zibal', self::says(200, ['result' => 202, 'message' => 'سفارش پرداخت نشده یا ناموفق بوده است.'])];
    }

    /** Vandar's page opens once: its customer led on to it, no new one is opened beside the money — they are told it is being confirmed. */
    public function testNoNewPageReplacesOneThatOpensOnceWithMoneyIn(): void
    {
        $fake = $this->outgoingFake(FakeVandar::class);
        $method = $this->vandarMethod();
        $payment = $this->topUp($method)->payment()->refresh();
        $this->send('GET', parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH) . '?go=1', null, ['Accept' => 'text/html']);
        self::assertTrue($payment->refresh()->invoice['led'] ?? null);
        $this->pay($fake, $payment);
        $this->answerLost('/verify');

        try {
            $this->payAgain($payment, $method);
            self::fail('a second page beside the money');
        } catch (PaymentConfirmingException $e) {
            self::assertSame($payment->id, $e->payment->id);
        }
        self::assertSame(1, Payment::query()->count());
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status, 'not replaced either');
    }

    #[DataProvider('ends')]
    public function testWhatTheGatewaySaysOfMoneyItOnceSaidIsInIsSupports(string $gateway, string|int $end, string $note): void
    {
        $fake = $this->outgoingFake(self::FAKES[$gateway]);
        $payment = $this->topUp($this->method($gateway))->payment()->refresh();
        $this->pay($fake, $payment);
        $this->answerLost(self::VERIFY[$gateway]);
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('confirmed');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held, $e->detail);
        }

        $this->over($fake, $payment, $end);
        Carbon::setTestNow(now()->addMinutes(ScheduleSettings::LATE_CHECK_MINUTES));
        $this->service(OnlinePaymentsTask::class)->run();

        $this->assertHeldUnder($note, $payment);
        self::assertSame('0.00', $this->customer->balance());
        self::assertSame(1, ReportMessage::query()->where('topic', Topic::Errors->value)->count(), 'support is told');
        $told = $note === PaymentService::NOTE_HELD_MONEY_BACK ? BotText::PaymentMoneyBack : BotText::PaymentHeld;
        self::assertContains(self::text($told, ['order' => $payment->order_id]), $this->telegram()->sentTo((int) $this->customer->telegram_id), 'and its customer');
    }

    /** With no money ever said to be in, the same words of the gateway only close the payment: nothing for support. */
    #[DataProvider('ends')]
    public function testTheSameOfAPaymentNoMoneyWasEverSaidOfClosesIt(string $gateway, string|int $end): void
    {
        $fake = $this->outgoingFake(self::FAKES[$gateway]);
        $payment = $this->topUp($this->method($gateway))->payment()->refresh();
        $this->over($fake, $payment, $end);

        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED, false], [$payment->refresh()->status, $payment->note, OnlinePayments::isHeld($payment)]);
        self::assertSame(0, ReportMessage::query()->count());
    }

    /** @return iterable<string, array{string, string|int, string}> What the gateway says after, as its stand-in is made to say it, and the note of the hold */
    public static function ends(): iterable
    {
        // The money is the merchant's own card's: it does not go back by itself.
        yield 'aban: expired' => ['aban', 'expire', PaymentService::NOTE_CLOSED_WITH_MONEY];
        yield 'aban: cancelled' => ['aban', 'cancel', PaymentService::NOTE_CLOSED_WITH_MONEY];
        yield 'payPing: being given back' => ['payPing', 20, PaymentService::NOTE_HELD_MONEY_BACK];
        yield 'payPing: given back' => ['payPing', 30, PaymentService::NOTE_HELD_MONEY_BACK];
        yield 'payPing: failed' => ['payPing', 'cancel', PaymentService::NOTE_CLOSED_WITH_MONEY];
        yield 'vandar: expired' => ['vandar', 'expire', PaymentService::NOTE_HELD_MONEY_BACK];
        yield 'vandar: failed' => ['vandar', 'fail', PaymentService::NOTE_HELD_MONEY_BACK];
        yield 'zarinpal: reversed' => ['zarinpal', 'reverse', PaymentService::NOTE_HELD_MONEY_BACK];
        yield 'zarinpal: failed' => ['zarinpal', 'fail', PaymentService::NOTE_CLOSED_WITH_MONEY];
        yield 'zarinpal: an authority it does not know' => ['zarinpal', 'forget', PaymentService::NOTE_CLOSED_WITH_MONEY];
        yield 'zibal: refunded' => ['zibal', 15, PaymentService::NOTE_HELD_MONEY_BACK];
        yield 'zibal: being refunded' => ['zibal', 16, PaymentService::NOTE_HELD_MONEY_BACK];
        yield 'zibal: reversed' => ['zibal', 18, PaymentService::NOTE_HELD_MONEY_BACK];
        yield 'zibal: cancelled' => ['zibal', 3, PaymentService::NOTE_CLOSED_WITH_MONEY];
        yield 'zibal: a track id it does not know' => ['zibal', 'forget', PaymentService::NOTE_CLOSED_WITH_MONEY];
    }

    /** Paid, says the gateway, and as it is asked to confirm it: its time is over. Held at once, in the same ask. */
    #[DataProvider('refusedInOneAsk')]
    public function testMoneySaidInWhoseTimeIsOverAsItIsConfirmedIsHeldAtOnce(string $gateway, Response $verify, string $note): void
    {
        $fake = $this->outgoingFake(self::FAKES[$gateway]);
        $payment = $this->topUp($this->method($gateway))->payment()->refresh();
        $this->pay($fake, $payment);
        $this->answerLost(self::VERIFY[$gateway], $verify);

        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('closed as unpaid');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held, $e->detail);
        }
        $this->assertHeldUnder($note, $payment);
        self::assertSame(1, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
    }

    /** @return iterable<string, array{string, Response, string}> */
    public static function refusedInOneAsk(): iterable
    {
        // To the merchant's own card, and no word of its going back: the merchant's panel shows it.
        yield 'aban' => ['aban', self::says(410, ['error' => ['code' => 'invoice_expired', 'message' => 'Invoice expired before payment']]), PaymentService::NOTE_HELD_UNCONFIRMED];
        yield 'vandar' => ['vandar', self::says(422, ['status' => 3, 'errors' => ['تراکنش منقضی شده است']]), PaymentService::NOTE_HELD_MONEY_BACK];
    }

    /** A gateway that calls it paid and never confirms it, to the end: held for support, not closed as unpaid. */
    public function testMoneySaidInAndNeverConfirmedIsHeldOnceTheReviewHoursPass(): void
    {
        $zibal = $this->zibal();
        $payment = $this->topUp($this->zibalMethod())->payment()->refresh();
        $zibal->pay((int) $payment->reference);
        $zibal->verifySays = 202;

        foreach ([1, ScheduleSettings::LATE_HOURS + 1, ScheduleSettings::REVIEW_HOURS] as $hours) {
            Carbon::setTestNow($payment->created_at?->copy()->addHours($hours));
            $this->service(OnlinePaymentsTask::class)->run();
            self::assertFalse(OnlinePayments::isHeld($payment->refresh()), "{$hours} hours on");
            self::assertSame(PaymentStatus::Pending, $payment->status);
        }
        Carbon::setTestNow($payment->created_at?->copy()->addHours(ScheduleSettings::REVIEW_HOURS + 1));
        $this->service(OnlinePaymentsTask::class)->run();
        $this->assertHeldUnder(PaymentService::NOTE_UNSETTLED, $payment);
    }

    private function pay(object $fake, Payment $payment): void
    {
        $id = (string) $payment->reference;
        match (true) {
            $fake instanceof FakeZibal => $fake->pay((int) $id),
            $fake instanceof FakeAban, $fake instanceof FakePayPing, $fake instanceof FakeVandar, $fake instanceof FakeZarinpal => $fake->pay($id),
            default => throw new \LogicException($fake::class . ' has no payment to make here.'),
        };
    }

    /** What the gateway says of the payment from now on (ends()). */
    private function over(object $fake, Payment $payment, string|int $end): void
    {
        $id = (string) $payment->reference;
        match (true) {
            $fake instanceof FakeZibal && $end === 'forget' => $fake->payments = [],
            $fake instanceof FakeZibal => $fake->fail((int) $id, (int) $end),
            $fake instanceof FakeZarinpal && $end === 'forget' => $fake->payments = [],
            $fake instanceof FakePayPing && is_int($end) => $fake->reverse($id, $end),
            default => $fake->{$end}($id),
        };
    }

    private function method(string $gateway): PaymentMethod
    {
        $method = $this->{"{$gateway}Method"}();
        self::assertInstanceOf(PaymentMethod::class, $method);

        return $method;
    }

    private function topUp(PaymentMethod $method): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method, OrderType::WalletTopUp, '50000', fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, 50000, $key));
    }

    /** The customer taps «پرداخت» again on the same order. */
    private function payAgain(Payment $payment, PaymentMethod $method): CheckoutResult
    {
        return $this->service(Checkout::class)->pay($this->customer, $method, OrderType::WalletTopUp, '50000', static fn(?OrderKey $key): Order => $payment->order);
    }

    /** @param array<string, mixed> $body */
    private static function says(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body, JSON_UNESCAPED_UNICODE));
    }
}
