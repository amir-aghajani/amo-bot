<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\Models\Bot;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Settings\Services\Settings;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;

/**
 * The one rule "this payment may still settle, so it keeps its order" (Payment::keepsOrder()) and its SQL twin
 * (Payment::whereKeepsOrder(), what Order::expirable() reads) agree on every case: its money with support (a receipt in
 * review, support's private chat, an online payment held, a bank deposit held for a blocked customer), money in at its
 * gateway, and an online page the shop still asks about — open, closed within the late hours, or still pending (its last
 * ask due, until the review hours cap it), each counted from its gateway's verify window's end (ASK_UNTIL) when that is
 * later than its page's. So do the held queue (Payment::whereHeld()) and its PHP
 * twin (OnlinePayments::awaitsDecision()).
 */
final class PaymentKeepsOrderTest extends DatabaseTestCase
{
    private const NOW = '2026-11-20 12:00:00';
    private const LATE = 2;
    private const REVIEW = 48;

    private User $ali;
    private PaymentMethod $card;
    private PaymentMethod $online;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        $this->ali = $this->customer();
        $this->card = $this->cardMethod();
        $this->online = $this->zarinpalMethod();
    }

    /**
     * Each case: the payment's columns (times as minutes from now), the hours the rule is asked with, and whether it keeps
     * its order.
     *
     * @return iterable<string, array{string, array<string, mixed>, int, int, bool}>
     */
    public static function cases(): iterable
    {
        $page = static fn(PaymentStatus $status, ?int $closes, ?int $checked = null, array $more = []): array => $more + ['status' => $status, 'link' => 'https://pay.example/x', 'expires' => $closes, 'checked' => $checked];

        yield 'card waiting for its transfer' => ['card', ['status' => PaymentStatus::Pending], self::LATE, self::REVIEW, false];
        yield 'card taken in support\'s chat' => ['card', ['status' => PaymentStatus::Pending, 'card_id' => null], self::LATE, self::REVIEW, true];
        yield 'receipt in review' => ['card', ['status' => PaymentStatus::AwaitingReview], self::LATE, self::REVIEW, true];
        yield 'receipt refused' => ['card', ['status' => PaymentStatus::Failed], self::LATE, self::REVIEW, false];
        yield 'card with a deposit held' => ['card', ['status' => PaymentStatus::Pending, 'invoice' => [Payment::DEPOSIT_HELD => 7]], self::LATE, self::REVIEW, true];
        yield 'refused card with a deposit held' => ['card', ['status' => PaymentStatus::Failed, 'invoice' => [Payment::DEPOSIT_HELD => 7]], self::LATE, self::REVIEW, true];
        yield 'cancelled card with a deposit held' => ['card', ['status' => PaymentStatus::Cancelled, 'invoice' => [Payment::DEPOSIT_HELD => 7]], self::LATE, self::REVIEW, false];
        yield 'paid card' => ['card', ['status' => PaymentStatus::Paid], self::LATE, self::REVIEW, false];

        yield 'online, page open' => ['online', $page(PaymentStatus::Pending, 10, -1), self::LATE, self::REVIEW, true];
        yield 'online, never opened' => ['online', ['status' => PaymentStatus::Failed], self::LATE, self::REVIEW, false];
        yield 'online, failed, page still open' => ['online', $page(PaymentStatus::Failed, 10, -1), self::LATE, self::REVIEW, true];
        yield 'online, closed 30 min ago, asked since' => ['online', $page(PaymentStatus::Pending, -30, -5), self::LATE, self::REVIEW, true];
        yield 'online, failed, closed 30 min ago' => ['online', $page(PaymentStatus::Failed, -30, -5), self::LATE, self::REVIEW, true];
        yield 'online, failed, closed exactly the late hours ago' => ['online', $page(PaymentStatus::Failed, -120, -1), self::LATE, self::REVIEW, false];
        yield 'online, closed exactly the late hours ago, still pending' => ['online', $page(PaymentStatus::Pending, -120, -1), self::LATE, self::REVIEW, true];
        yield 'online, closed 3 h ago, never asked' => ['online', $page(PaymentStatus::Pending, -180), self::LATE, self::REVIEW, true];
        yield 'online, closed 3 h ago, last asked while open' => ['online', $page(PaymentStatus::Pending, -180, -200), self::LATE, self::REVIEW, true];
        yield 'online, closed 3 h ago, asked as it closed, still pending' => ['online', $page(PaymentStatus::Pending, -180, -180), self::LATE, self::REVIEW, true];
        yield 'online, closed 3 h ago, asked since, still pending: its last ask due' => ['online', $page(PaymentStatus::Pending, -180, -60), self::LATE, self::REVIEW, true];
        yield 'online, failed, closed 3 h ago, never asked since' => ['online', $page(PaymentStatus::Failed, -180, -200), self::LATE, self::REVIEW, false];
        yield 'online, closed past the review hours, never asked' => ['online', $page(PaymentStatus::Pending, -49 * 60), self::LATE, self::REVIEW, false];
        yield 'online, closed past the review hours, money in' => ['online', $page(PaymentStatus::Pending, -49 * 60, -1, ['invoice' => ['money_in' => true]]), self::LATE, self::REVIEW, true];
        yield 'online, failed, money in' => ['online', $page(PaymentStatus::Failed, -49 * 60, -1, ['invoice' => ['money_in' => true]]), self::LATE, self::REVIEW, true];
        yield 'online, cancelled, money in' => ['online', $page(PaymentStatus::Cancelled, -49 * 60, -1, ['invoice' => ['money_in' => true]]), self::LATE, self::REVIEW, false];
        yield 'online, cancelled, page open' => ['online', $page(PaymentStatus::Cancelled, 10, -1), self::LATE, self::REVIEW, false];
        yield 'online, held, pending' => ['online', $page(PaymentStatus::Pending, -49 * 60, -1, ['invoice' => ['held' => 'x']]), self::LATE, self::REVIEW, true];
        yield 'online, held, failed' => ['online', $page(PaymentStatus::Failed, -49 * 60, -1, ['invoice' => ['held' => 'x']]), self::LATE, self::REVIEW, true];
        yield 'online, held after its order closed' => ['online', $page(PaymentStatus::Cancelled, -49 * 60, -1, ['invoice' => ['held' => 'x']]), self::LATE, self::REVIEW, false];
        yield 'online, paid' => ['online', $page(PaymentStatus::Paid, -30, -5), self::LATE, self::REVIEW, false];
        // No late hours: an open page, or a pending one — the task's last ask comes and closes it.
        yield 'no late hours, closed a minute ago, asked while open' => ['online', $page(PaymentStatus::Pending, -1, -2), 0, self::REVIEW, true];
        yield 'no late hours, failed, closed a minute ago' => ['online', $page(PaymentStatus::Failed, -1, -2), 0, self::REVIEW, false];
        yield 'no late hours, closed a minute ago, asked since, still pending' => ['online', $page(PaymentStatus::Pending, -1, 0), 0, self::REVIEW, true];
        // Its gateway's verify window past its page (ASK_UNTIL): the late and review hours count from its end.
        $until = static fn(int $minutes): array => ['until' => $minutes];
        yield 'no late hours, failed, closed a minute ago, its gateway still verifying' => ['online', $page(PaymentStatus::Failed, -1, 0, $until(10)), 0, self::REVIEW, true];
        yield 'no late hours, failed, its gateway\'s window over a minute ago' => ['online', $page(PaymentStatus::Failed, -20, 0, $until(-1)), 0, self::REVIEW, false];
        yield 'failed, closed 3 h ago, its gateway\'s window over an hour ago' => ['online', $page(PaymentStatus::Failed, -180, -5, $until(-60)), self::LATE, self::REVIEW, true];
        yield 'failed, its gateway\'s window over the late hours ago' => ['online', $page(PaymentStatus::Failed, -180, -5, $until(-121)), self::LATE, self::REVIEW, false];
        yield 'pending, closed past the review hours, its gateway\'s window over within them' => ['online', $page(PaymentStatus::Pending, -49 * 60, -5, $until(-47 * 60)), self::LATE, self::REVIEW, true];
        yield 'a window ending before its page counts for nothing' => ['online', $page(PaymentStatus::Failed, -180, -5, $until(-200)), self::LATE, self::REVIEW, false];
        // A service handed on: its open page, and its gateway's window after it, alone keep it.
        yield 'no hours, failed, its gateway still verifying' => ['online', $page(PaymentStatus::Failed, -1, 0, $until(10)), 0, 0, true];
        yield 'no hours, pending, its gateway\'s window over' => ['online', $page(PaymentStatus::Pending, -20, 0, $until(-1)), 0, 0, false];
    }

    /** @param array<string, mixed> $columns */
    #[DataProvider('cases')]
    public function testThePhpRuleAndItsSqlTwinAgree(string $kind, array $columns, int $late, int $review, bool $keeps): void
    {
        $payment = $this->payment($kind, $columns);

        self::assertSame($keeps, $payment->keepsOrder($late, $review), 'the PHP rule');
        self::assertSame($keeps, Payment::whereKeepsOrder(Payment::query()->whereKey($payment->id), $late, $review)->exists(), 'its SQL twin');
        self::assertSame(!$keeps, Order::expirable($late, $review)->whereKey($payment->order_id)->exists(), 'the expiry\'s query');
        $this->service(Settings::class)->set('schedule.online_payments_late_hours', $late, Bot::MAIN);
        $this->service(Settings::class)->set('schedule.online_payments_review_hours', max($review, 1), Bot::MAIN);
        if ($review > 0) {
            self::assertSame(!$keeps, $this->service(PaymentService::class)->expire($payment->order, now()), 'the expiry itself');
        }
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function queue(): iterable
    {
        yield 'held, pending' => [['status' => PaymentStatus::Pending, 'invoice' => ['held' => 'x']], true];
        yield 'held, failed' => [['status' => PaymentStatus::Failed, 'invoice' => ['held' => 'x']], true];
        yield 'held after its order closed, nobody decided' => [['status' => PaymentStatus::Cancelled, 'invoice' => ['held' => 'x']], true];
        yield 'held, cancelled, never opened on its gateway' => [['status' => PaymentStatus::Cancelled, 'link' => null, 'invoice' => ['held' => 'x']], false];
        yield 'held, cancelled by support' => [['status' => PaymentStatus::Cancelled, 'reviewer' => 'root', 'invoice' => ['held' => 'x']], false];
        yield 'held, paid' => [['status' => PaymentStatus::Paid, 'invoice' => ['held' => 'x']], false];
        yield 'not held' => [['status' => PaymentStatus::Cancelled], false];
    }

    /** @param array<string, mixed> $columns */
    #[DataProvider('queue')]
    public function testTheHeldQueueAndItsPhpTwinAgree(array $columns, bool $listed): void
    {
        $payment = $this->payment('online', $columns + ['link' => 'https://pay.example/x', 'expires' => -30]);

        self::assertSame($listed, OnlinePayments::awaitsDecision($payment));
        self::assertSame($listed, Payment::whereHeld(Payment::query()->whereKey($payment->id))->exists());
    }

    /** @param array<string, mixed> $columns */
    private function payment(string $kind, array $columns): Payment
    {
        $order = $this->topUpOrder($this->ali, '50000.00');
        $method = $kind === 'card' ? $this->card : $this->online;
        $minutes = static fn(?int $from): ?Carbon => $from === null ? null : Carbon::parse(self::NOW)->addMinutes($from);
        $payment = Payment::query()->create([
            'order_id' => $order->id,
            'payment_method_id' => $method->id,
            'card_id' => array_key_exists('card_id', $columns) ? $columns['card_id'] : ($kind === 'card' ? $method->cards()->value('id') : null),
            'status' => $columns['status'],
            'amount' => $order->amount,
            'link' => $columns['link'] ?? null,
            'link_expires_at' => $minutes($columns['expires'] ?? null),
            'checked_at' => $minutes($columns['checked'] ?? null),
            // Its gateway's ASK_UNTIL, minutes from now as the other times are, a Unix time as open() keeps it.
            'invoice' => isset($columns['until']) ? [OnlinePaymentsTask::ASK_UNTIL => $minutes($columns['until'])?->getTimestamp()] + ($columns['invoice'] ?? []) : ($columns['invoice'] ?? null),
            'reviewer' => $columns['reviewer'] ?? null,
        ]);

        return Payment::query()->findOrFail($payment->id);
    }
}
