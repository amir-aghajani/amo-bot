<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\CoinTransfers;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Rates\Enums\RateStatus;
use App\Modules\Rates\Models\ExchangeRate;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Users\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\FakeToncenter;

/**
 * Money sent straight on a blockchain after its payment's time, as the scheduler deals with it by itself on a real
 * network's driver (TON's): settled while the coin is worth its sum, held once it is not — by the shop's own rate —, and
 * never forgotten between the moment the transfer is taken for its payment and what follows it. What the gateway of every
 * chain decides is ChainGatewayTest's; what the shop does with its answers, LateCoinPaymentTest's.
 */
final class LateChainMoneyTest extends HttpTestCase
{
    private User $customer;
    private FakeToncenter $ton;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->reportGroup();
        $this->ton = $this->outgoingFake(FakeToncenter::class);
        $this->customer = $this->customer();
    }

    /** A price is no free option: opened at 200,000 Toman a coin and paid once it is 120,000, it is support's to weigh. */
    public function testACoinSentLateOnceItFellIsHeldAndNothingIsCredited(): void
    {
        $payment = $this->opened($this->gram());
        self::assertSame('5.0000', (string) $payment->currency_amount);
        $this->pass(hours: 47);
        $this->gramAt('120000');
        $this->ton->pay($payment);
        $this->pass(hours: 1);

        self::assertSame([true, PaymentService::NOTE_HELD_CAME_LATE, '0.00'], [OnlinePayments::isHeld($payment->refresh()), $payment->note, $this->customer->refresh()->balance()]);
        self::assertSame(1, Notification::query()->where('type', NoticeType::PaymentHeld)->count());
        $reports = ReportMessage::query()->count();
        $this->pass(hours: 3);
        self::assertSame($reports, ReportMessage::query()->count(), 'said once');
    }

    /** Still worth it within three percent, or worth more: the customer's exchange was slow, and the shop loses nothing. */
    public function testACoinSentLateThatIsStillWorthItsSumSettles(): void
    {
        foreach (['195000', '260000'] as $rate) {
            $before = $this->customer->refresh()->balance();
            $payment = $this->opened($this->gram());
            $this->pass(hours: 5);
            $this->gramAt($rate);
            $this->ton->pay($payment);
            $this->pass(hours: 1);
            self::assertSame([PaymentStatus::Paid, '1000000.00'], [$payment->refresh()->status, bcsub($this->customer->refresh()->balance(), $before, 2)], $rate);
        }
    }

    /** Sent in the payment's time, and found long after — the scheduler stood still —, it pays whatever the coin fell since. */
    public function testACoinSentInTimeSettlesHoweverLateItIsFound(): void
    {
        $payment = $this->opened($this->gram());
        Carbon::setTestNow(now()->addMinutes(80));
        $this->ton->pay($payment);
        Carbon::setTestNow(now()->addHours(30));
        $this->gramAt('90000');
        $this->pass(hours: 1);

        self::assertSame([PaymentStatus::Paid, '1000000.00'], [$payment->refresh()->status, $this->customer->refresh()->balance()]);
    }

    /** With no rate the shop would sell the coin at, nobody can say it is worth its sum. */
    public function testACoinSentLateWithNoRateOfItIsHeld(): void
    {
        $payment = $this->opened($this->gram());
        $this->pass(hours: 5);
        $this->ton->pay($payment);
        $this->service(RateUpdater::class)->configure(['currencies' => ['TON' => ['enabled' => false]]]);
        $this->pass(hours: 1);

        self::assertSame([true, PaymentService::NOTE_HELD_CAME_LATE], [OnlinePayments::isHeld($payment->refresh()), $payment->note]);
    }

    /** A fall past «حد جهش نرخ» is held back for the owner's word, the old rate standing: that one is no worth of what is sent now. A rise takes nothing from it. */
    public function testACoinSentLateWhileALowerRateOfItIsHeldBackIsHeld(): void
    {
        foreach (['260000' => [false, null, '1000000.00'], '120000' => [true, PaymentService::NOTE_HELD_CAME_LATE, '1000000.00']] as $newer => $expected) {
            $payment = $this->opened($this->gram());
            $this->pass(hours: 5);
            $this->gramHeldBackAt((string) $newer);
            $this->ton->pay($payment);
            $this->pass(hours: 1);

            self::assertSame($expected, [OnlinePayments::isHeld($payment->refresh()), $payment->note, $this->customer->refresh()->balance()], (string) $newer);
        }
    }

    /** The process died, or the database went, after the transfer was taken for its payment: the next look settles it, once. */
    public function testLateMoneyTakenAndNotSettledIsSettledByTheNextLook(): void
    {
        $payment = $this->opened($this->tonChainMethod());
        $this->pass(hours: 6);
        self::assertSame(PaymentStatus::Failed, $payment->refresh()->status, 'given up on');
        $hash = $this->ton->pay($payment);
        $cut = $this->cutOnce('~^update "\w*payments" set .*"paid_at"~');
        $this->pass(hours: 1);

        self::assertSame(1, $cut());
        self::assertSame([PaymentStatus::Paid, $hash, '1000000.00'], [$payment->refresh()->status, $payment->reference, $this->customer->refresh()->balance()]);
        $this->pass(hours: 3);
        self::assertSame('1000000.00', $this->customer->refresh()->balance());
    }

    /** Held, but for the writing of the hold: support is told by the next look, once. */
    public function testLateMoneyWhoseHoldWasCutShortIsHeldByTheNextLook(): void
    {
        $payment = $this->opened($this->gram());
        $this->pass(hours: 6);
        $this->gramAt('120000');
        $this->ton->pay($payment);
        $reports = ReportMessage::query()->count();
        $cut = $this->cutOnce('~^insert into "\w*report_messages"~');
        $this->pass(hours: 1);

        self::assertSame([1, true, $reports + 1], [$cut(), OnlinePayments::isHeld($payment->refresh()), ReportMessage::query()->count()]);
    }

    /** Taken for a payment that was then held before it settled, for another reason: support is told of the money, once. */
    public function testLateMoneyTakenForAPaymentHeldMeanwhileIsToldToSupport(): void
    {
        $payment = $this->opened($this->tonChainMethod());
        $this->pass(hours: 6);
        $this->ton->pay($payment);
        $cut = $this->cutOnce('~^update "\w*payments" set .*"paid_at"~');
        for ($looks = 0; $looks < 12 && $cut() === 0; $looks++) {
            $this->pass(minutes: 10);
        }
        self::assertSame([1, 1], [$cut(), $this->db()->table('chain_transfers')->where('payment_id', $payment->id)->count()]);
        $this->service(OnlinePayments::class)->holdUnsettled($payment, 48);
        $reports = ReportMessage::query()->count();
        $this->pass(hours: 3);

        self::assertSame([true, $reports + 1, '0.00'], [OnlinePayments::isHeld($payment->refresh()), ReportMessage::query()->count(), $this->customer->refresh()->balance()]);
    }

    /** Five made-up hashes are asked about as they are given, and then now and then: not at every ask of the scheduler. */
    public function testMadeUpHashesCostTheSchedulerFewCalls(): void
    {
        $payment = $this->opened($this->tonChainMethod());
        foreach (range(1, 5) as $n) {
            $this->service(CoinTransfers::class)->name($payment->refresh(), hash('sha256', (string) $n));
        }
        $this->pass(minutes: 10);
        $asked = fn(): int => count(array_filter($this->ton->calls, static fn(array $call): bool => str_contains($call['path'], 'traces')));
        $before = $asked();
        self::assertGreaterThan(0, $before);
        $this->pass(hours: 1);

        self::assertLessThanOrEqual(4 * 5, $asked() - $before, 'some twenty asks in that hour, five hashes each');
    }

    /** The scheduler's runs, one a few minutes. */
    private function pass(int $hours = 0, int $minutes = 0): void
    {
        for ($left = $hours * 60 + $minutes; $left > 0; $left -= 10) {
            Carbon::setTestNow(now()->addMinutes(10));
            $this->service(OnlinePaymentsTask::class)->run();
        }
    }

    /**
     * The first statement like `$sql` from here on fails, its connection gone.
     *
     * @return \Closure(): int How many did
     */
    private function cutOnce(string $sql): \Closure
    {
        $met = 0;
        $this->db()->beforeExecuting(static function (string $query) use (&$met, $sql): void {
            if ($met === 0 && preg_match($sql, $query) === 1) {
                $met++;
                throw new QueryException('mysql', $query, [], new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'));
            }
        });

        return static function () use (&$met): int {
            return $met;
        };
    }

    private function gram(): PaymentMethod
    {
        return $this->tonChainMethod('گرام', coin: 'TON', rate: '200000');
    }

    private function gramAt(string $rate): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['TON' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate]]]);
    }

    /** The coin read from an exchange, whose newer rate is held back: the accepted one, 200,000, stands (Tests\Feature\Rates has the runs). */
    private function gramHeldBackAt(string $newer): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['TON' => ['enabled' => true, 'sources' => ['wallex']]]]);
        ExchangeRate::query()->whereKey('TON')->update(['source' => 'wallex', 'fetched_at' => now(), 'status' => RateStatus::Held->value, 'held_rate' => $newer, 'held_source' => 'wallex', 'held_at' => now()]);
        $this->service(ExchangeRates::class)->forget();
    }

    /** A top-up of 1,000,000 Toman, its page opened. */
    private function opened(PaymentMethod $method): Payment
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method, OrderType::WalletTopUp, '1000000', fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, 1_000_000, $key))->payment()->refresh();
    }
}
