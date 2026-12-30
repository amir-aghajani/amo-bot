<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentConfirmingException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\CoinTransfers;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\FakeToncenter;

/**
 * A payment on TON its customer sent less than the sum for, with its comment, as the task finds it over time: what to send
 * is shown again while its page is open, on the same payment at the same amount, and each way on from there — the whole
 * sum, the rest alone, or nothing.
 */
final class ShortCoinPaymentTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $method;
    private FakeToncenter $ton;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example']);
        $this->telegram();
        $this->reportGroup();
        $this->ton = $this->outgoingFake(FakeToncenter::class);
        $this->customer = $this->customer();
        $this->method = $this->tonChainMethod();
    }

    public function testTheWholeSumSentAfterItSettlesThePaymentAndSupportHearsOfTheOther(): void
    {
        [$payment, $trial] = $this->short('1000000');

        $again = $this->pay($payment->order);
        self::assertSame([CheckoutOutcome::Link, $payment->id], [$again->outcome, $again->payment()->id], 'the same page, never a second');
        self::assertSame([$payment->invoice['address'], $payment->invoice['memo']], [$again->payLink()->coin?->address, $again->payLink()->coin?->memo]);
        self::assertSame([1, 1], [Payment::query()->count(), $this->db()->table('chain_asks')->count()], 'nor a second amount kept for it');

        $whole = $this->ton->pay($payment);
        $this->travel(6);

        self::assertSame([PaymentStatus::Paid, $whole, '1000000.00'], [$payment->refresh()->status, $payment->reference, $this->customer->balance()]);
        self::assertCount(1, $this->reported(), 'told once, however long the task goes on');
        self::assertStringContainsString($trial, $this->reported()[0]);
        self::assertStringContainsString('پول بیشتری روی پرداخت آنلاین تسویه‌شده', $this->reported()[0]);
    }

    /** Support's own ask and row: short is no "not final yet", which waiting would end. */
    public function testSupportIsToldItCameShort(): void
    {
        [$payment] = $this->short('1000000');
        $this->loginAsAdmin();

        $answer = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/check"));
        self::assertSame(['waiting', true, true], [$answer['state'], $answer['payment']['money_in'], $answer['payment']['money_short']]);

        Carbon::setTestNow(now()->addMinute());
        $whole = $this->ton->pay($payment);
        $this->ton->pend($whole);
        $answer = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/transaction", ['transaction' => $whole]));
        self::assertSame(['waiting', true, false], [$answer['state'], $answer['payment']['money_in'], $answer['payment']['money_short']], 'the whole sum on its way');
    }

    /** Transfers are not added up: with both in, neither is the sum, so what is said and shown stays. */
    public function testTheRestSentAloneChangesNothing(): void
    {
        [$payment] = $this->short('6000000');

        $this->ton->usdt((string) ((int) $payment->invoice['units'] - 6_000_000), $payment->invoice['memo']);
        $this->travel(6);

        self::assertSame([PaymentStatus::Pending, true, '0.00'], [$payment->refresh()->status, OnlinePayments::sendsWhole($payment), $this->customer->balance()]);
        self::assertSame($payment->id, $this->pay($payment->order)->payment()->id);

        // The whole sum after both: paid once.
        $this->ton->pay($payment);
        $this->travel(6);
        self::assertSame([PaymentStatus::Paid, '1000000.00'], [$payment->refresh()->status, $this->customer->balance()]);
    }

    /** The hashes its customer may give on that page, by what the network says of each. */
    public function testAHashGivenOnItLeavesTheWholeSumToBeSentUntilThatIsSeen(): void
    {
        [$payment, $trial] = $this->short('1000000');
        $give = function (string $hash) use ($payment): array {
            $state = $this->service(CoinTransfers::class)->name($payment, $hash);

            return [$state, OnlinePayments::hasMoneyIn($payment), OnlinePayments::sendsWhole($payment)];
        };

        self::assertSame([OnlineState::Waiting, true, true], $give($trial), 'the short one\'s own: still short, never held for it');
        self::assertSame([OnlineState::Waiting, true, true], $give(hash('sha256', 'sent a moment ago')), 'one the network does not know yet');

        // The network silent: the hash is kept, and no news of what came.
        $this->ton->down();
        try {
            $give($trial);
            self::fail('answered');
        } catch (GatewayUnavailableException $e) {
            self::assertSame([false, false], [$e->held, $e->lost]);
        }
        self::assertSame([true, true], [OnlinePayments::hasMoneyIn($payment->refresh()), OnlinePayments::sendsWhole($payment)]);
        $this->ton->down(false);

        $whole = $this->ton->pay($payment);
        Carbon::setTestNow(now()->addMinute());
        self::assertSame(OnlineState::Paid, $give($whole)[0]);
        self::assertSame([$whole, '1000000.00'], [$payment->refresh()->reference, $this->customer->balance()]);
    }

    /** A quarter of an hour of silence takes the address nowhere, and the whole sum sent in it is found as it ends. */
    public function testASilentNetworkIsNoNewsOfIt(): void
    {
        [$payment, $trial] = $this->short('1000000');
        $website = $this->website();
        $this->bearer($this->customerSession($this->customer));
        $check = fn(): ResponseInterface => $this->postJson($this->storeApi($website, "/payments/{$payment->id}/check"));
        $shown = function () use ($website, $payment): array {
            $row = $this->decode($this->get($this->storeApi($website, "/orders/{$payment->order_id}")))['order']['payments'][0];

            return [$row['money_in'], $row['money_short'], $row['link']['coin']['address'] ?? null];
        };
        $address = $payment->invoice['address'] ?? null;
        self::assertNotNull($address);
        $this->travel(20);

        $this->ton->down();
        $answer = $check();
        self::assertSame([503, CheckoutRefusedException::SHORT_UNREAD], [$answer->getStatusCode(), $this->decode($answer)['message']]);
        $whole = null;
        for ($minutes = 0; $minutes < 16; $minutes += 2) {
            $this->travel(2);
            self::assertSame([true, true, $address], $shown(), "silent for {$minutes} minutes");
            $again = $this->pay($payment->order);
            self::assertSame([$payment->id, $address], [$again->payment()->id, $again->payLink()->coin?->address]);
            $whole ??= $minutes === 8 ? $this->ton->pay($payment) : null;
        }

        $this->ton->down(false);
        $this->travel(6);
        self::assertSame([PaymentStatus::Paid, $whole, '1000000.00'], [$payment->refresh()->status, $payment->reference, $this->customer->balance()]);
        self::assertCount(1, $this->reported());
        self::assertStringContainsString($trial, $this->reported()[0]);
        self::assertSame(1, Payment::query()->count());
    }

    /** The whole sum seen on its way is news: not asked for again, the network silent after it too, until it is final. */
    public function testTheWholeSumSeenAndNotFinalIsNotToBeSentAgain(): void
    {
        [$payment] = $this->short('1000000');
        Carbon::setTestNow(now()->addMinute());
        $whole = $this->ton->pay($payment);
        $this->ton->pend($whole);

        self::assertSame(OnlineState::Waiting, $this->service(CoinTransfers::class)->name($payment, $whole));
        foreach ([false, true] as $silent) {
            $this->ton->down($silent);
            $this->travel(4);
            self::assertSame([true, false], [OnlinePayments::hasMoneyIn($payment->refresh()), OnlinePayments::cameShort($payment)]);
            try {
                $this->pay($payment->order);
                self::fail('its address, to be sent to twice');
            } catch (PaymentConfirmingException $e) {
                self::assertSame(sprintf(PaymentConfirmingException::NETWORK, $payment->order_id), $e->getMessage());
            }
        }

        $this->ton->down(false);
        $this->ton->finish($whole);
        $this->travel(6);
        self::assertSame([PaymentStatus::Paid, $whole, '1000000.00'], [$payment->refresh()->status, $payment->reference, $this->customer->balance()]);
    }

    public function testASilenceToTheEndOfItsTimeTakesTheAddressWithItAndSupportHasIt(): void
    {
        [$payment] = $this->short('1000000');
        $this->ton->down();
        $this->travel(40);
        self::assertTrue(OnlinePayments::sendsWhole($payment->refresh()));

        Carbon::setTestNow($payment->link_expires_at?->copy()->addMinute());
        $this->travel(10);
        self::assertSame([true, false], [OnlinePayments::cameShort($payment->refresh()), OnlinePayments::sendsWhole($payment)]);
        try {
            $this->pay($payment->order);
            self::fail('an address past its time');
        } catch (PaymentConfirmingException $e) {
            self::assertSame(sprintf(PaymentConfirmingException::SHORT, $payment->order_id), $e->getMessage());
        }

        $this->ton->down(false);
        $this->travel(180);
        self::assertTrue(OnlinePayments::awaitsSupport($payment->refresh()));
        self::assertCount(1, $this->reported());
        self::assertSame('0.00', $this->customer->balance());
    }

    public function testNothingMoreSentIsSupportsOnceItsTimeIsOver(): void
    {
        [$payment] = $this->short('1000000');
        $this->travel(30);
        self::assertTrue(OnlinePayments::sendsWhole($payment->refresh()));

        // Its page over: no address any more, nor a new payment beside it.
        Carbon::setTestNow($payment->link_expires_at?->copy()->addMinute());
        self::assertFalse(OnlinePayments::sendsWhole($payment));
        try {
            $this->pay($payment->order);
            self::fail('an address past its time');
        } catch (PaymentConfirmingException $e) {
            self::assertSame(sprintf(PaymentConfirmingException::SHORT, $payment->order_id), $e->getMessage());
        }

        $this->travel(180);
        self::assertTrue(OnlinePayments::awaitsSupport($payment->refresh()));
        self::assertCount(1, $this->reported());
        $this->expectException(PaymentHeldException::class);
        $this->pay($payment->order);
    }

    /** @return array{Payment, string} A payment of 10 USDT the task found `$units` for, with its comment; and that transfer */
    private function short(string $units): array
    {
        $payment = $this->pay($this->topUpOrder($this->customer, '1000000.00'))->payment()->refresh();
        $transaction = $this->ton->usdt($units, $payment->invoice['memo']);
        $this->travel(6);
        self::assertSame([PaymentStatus::Pending, true], [$payment->refresh()->status, OnlinePayments::sendsWhole($payment)]);

        return [$payment, $transaction];
    }

    private function pay(Order $order): CheckoutResult
    {
        return $this->service(Checkout::class)->pay($this->customer, $this->method, OrderType::WalletTopUp, '1000000', static fn() => $order);
    }

    /** The task run every two minutes for `$minutes`, as the scheduler does by itself. */
    private function travel(int $minutes): void
    {
        for ($run = 0; $run < $minutes; $run += 2) {
            Carbon::setTestNow(now()->addMinutes(2));
            $this->service(OnlinePaymentsTask::class)->run();
        }
    }

    /** @return list<string> The «خطاها» reports, the oldest first */
    private function reported(): array
    {
        return array_values(ReportMessage::query()->where('topic', Topic::Errors->value)->oldest('id')->pluck('text')->all());
    }
}
