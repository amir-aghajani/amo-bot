<?php

declare(strict_types=1);

namespace App\Modules\Payments\Tasks;

use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Settings\Services\ScheduleSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * The online gateways' payments asked about now and then (OnlinePayments::check()), should a gateway's callback never
 * come — the shop was out of reach, the call was lost:
 * - one whose page takes money: every few minutes (ScheduleSettings::checkMinutes()) — and as often after, until the
 *   moment its gateway's open() asked to be asked until (ASK_UNTIL): a gateway that hands back money not verified within
 *   minutes of its payment (NextPay, PayPing, Vandar) is asked at that pace through its window, not at the late one;
 * - once its page closed (and that window with it: askedUntil()), for a while yet (lateHours()) and less often
 *   (lateCheckMinutes()) — a gateway may still take money late (CubePay's late receipts);
 * - each whether it is still unpaid, failed with its page, or cancelled with its order: money taken on it is settled, or
 *   goes to the wallet, all the same;
 * - an unpaid one past that: once more, then closed for good — unless its gateway holds money on it it has not settled
 *   (OnlinePayments::hasMoneyIn(): a part paid, a receipt in the gateway's review), asked on as often until the review hours
 *   (reviewHours()) after its page closed, then held for support — at once, should the gateway close it meanwhile (OnlinePayments);
 *   and one, whatever its status, its gateway would not be asked about for another credential its method has now than the
 *   one it was opened under (Contracts\CredentialBound): held for support then, a day after at most (MOVED_HOURS), never
 *   dropped unsaid — not once its gateway answered under its own credential (the mark gone), nor one it closed knowing
 *   nothing was paid (OnlinePayments::closedKnownUnpaid()).
 * Never one held for support (OnlinePayments::isHeld()): that is theirs. A few per run (BATCH) — those asked at the open
 * pace first, so late ones never crowd out a payment its gateway is about to hand back, a few kept for late ones all the
 * same (LATE_SHARE), asked right after the first few of those so a run its time cuts short still reaches them —, the
 * longest unasked first, within the run's share of time (Budget). Every minute by default, in every shop. Each time is
 * the owner's («زمان‌بندی کارها», ScheduleSettings).
 */
final class OnlinePaymentsTask implements Task
{
    /**
     * The invoice key (`payments.invoice`) a gateway's open() may keep a Unix time under, in seconds: the payment is asked
     * at the open pace until then, its page closed or not — its page's minutes, the gateway's window for verifying a
     * payment before it hands the money back, and a margin.
     */
    public const ASK_UNTIL = 'ask_until';

    /** Payments asked about per run: each is a call to its gateway. */
    private const BATCH = 10;

    /** Of a run's BATCH, kept for late ones however many the open pace asks: a busy shop's are still found, closed or held. */
    private const LATE_SHARE = 2;

    /**
     * Hours past its late hours a payment found under another credential than its method's (OnlinePayments::MOVED) is
     * still taken to hold: the task's runs reach it well within them; one whose asks ended longer ago stays as it was left.
     */
    private const MOVED_HOURS = 24;

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly OnlinePayments $payments,
        private readonly Budget $budget,
        private readonly LoggerInterface $logger,
        private readonly ScheduleSettings $schedule,
    ) {}

    public function run(): void
    {
        $methods = PaymentMethod::query()->get()
            ->filter(fn(PaymentMethod $method): bool => $this->gateways->kind($method->driver) === GatewayKind::Online);
        if ($methods->isEmpty()) {
            return;
        }
        // Each credential-bound method's fingerprint now (Contracts\CredentialBound), by id: what a payment of it opened
        // under another is told by.
        $prints = array_filter($methods->mapWithKeys(fn(PaymentMethod $method): array => [$method->id => $this->gateways->credentialPrint($method)])->all(), is_string(...));

        $until = $this->budget->deadline();
        foreach ($this->due($methods->map(static fn(PaymentMethod $method): int => $method->id)->values()->all(), $prints) as $payment) {
            if (microtime(true) >= $until) {
                return;
            }
            $this->ask($payment);
        }
    }

    /**
     * The payments of those methods to ask about now — those asked at the open pace (their page open, or within their
     * gateway's ASK_UNTIL) first, then the late ones in what is left of BATCH, LATE_SHARE of it at least: the first
     * LATE_SHARE of them asked right after the first LATE_SHARE at the open pace, the rest after all of those —, each lot
     * the never asked first, then the longest unasked; none held for support, which would fill every run. Where a page
     * ends is the later of its own end and its ASK_UNTIL (askedUntil()), its late hours counted from there. Past them, a
     * pending one (to close it), one with money in at its gateway (until it is held), and one an ask found its gateway
     * would not be asked about for its method's other credential, still so, its asks ended within MOVED_HOURS (moved():
     * to hold it).
     *
     * @param list<int> $methods
     * @param array<int, string> $prints Each credential-bound method's fingerprint now, by id
     * @return iterable<Payment>
     */
    private function due(array $methods, array $prints): iterable
    {
        $now = now();
        // A Unix time bound as an int: SQLite holds any number less than any text, so a string here would match nothing.
        $at = $now->getTimestamp();
        $lateFrom = $now->copy()->subHours($this->schedule->lateHours());
        $askedBefore = static fn(int $minutes): \Closure => static fn(Builder $asked) => $asked
            ->whereNull('checked_at')
            ->orWhere('checked_at', '<=', $now->copy()->subMinutes($minutes));
        $until = 'invoice->' . self::ASK_UNTIL;

        $open = $this->unpaid($methods)
            ->where(static fn(Builder $open) => $open
                ->where('link_expires_at', '>', $now)
                ->orWhere($until, '>', $at))
            ->where($askedBefore($this->schedule->checkMinutes()))
            ->limit(self::BATCH)
            ->get();

        $late = $this->unpaid($methods)
            ->where('link_expires_at', '<=', $now)
            ->where(static fn(Builder $closed) => $closed->whereNull($until)->orWhere($until, '<=', $at))
            ->where(static fn(Builder $due) => $due
                ->where(static fn(Builder $late) => $late
                    ->where('link_expires_at', '>', $lateFrom)
                    ->orWhere($until, '>', $lateFrom->getTimestamp()))
                // Past its late hours: a pending one, to close it — or any with money in at its gateway, or opened under
                // a credential its method no longer has, until it is held.
                ->orWhere(static fn(Builder $over) => $over
                    ->where('link_expires_at', '<=', $lateFrom)
                    ->where(static fn(Builder $over) => $over->whereNull($until)->orWhere($until, '<=', $lateFrom->getTimestamp()))
                    ->where(static fn(Builder $left) => $left
                        ->where('status', PaymentStatus::Pending->value)
                        ->orWhereNotNull('invoice->money_in')
                        ->when($prints !== [], static fn(Builder $left) => $left->orWhere(static fn(Builder $moved) => self::moved($moved, $prints, $lateFrom->copy()->subHours(self::MOVED_HOURS)))))))
            ->where($askedBefore($this->schedule->lateCheckMinutes()))
            ->limit(self::BATCH - min($open->count(), self::BATCH - self::LATE_SHARE))
            ->get();

        // The late ones' share early: a run its time cuts short (Budget) still closes or holds a few.
        $open = $open->take(self::BATCH - $late->count());

        return $open->take(self::LATE_SHARE)->concat($late->take(self::LATE_SHARE))
            ->concat($open->slice(self::LATE_SHARE))->concat($late->slice(self::LATE_SHARE));
    }

    /**
     * The online payments of those methods the task may ask about: opened on their gateway, unpaid — pending, failed with
     * its page, or cancelled with its order — and not held for support; with what a settlement reads (the method, and
     * the order with what its delivery reads), the longest unasked first — the oldest of those asked together.
     *
     * @param list<int> $methods
     * @return Builder<Payment>
     */
    private function unpaid(array $methods): Builder
    {
        return Payment::query()
            ->whereIn('payment_method_id', $methods)
            ->whereNotNull('link')
            ->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::Failed->value, PaymentStatus::Cancelled->value])
            ->whereNull('invoice->held')
            ->with(['method', 'order' => static fn(Relation $order) => $order->with(OrderService::DELIVERY_RELATIONS)])
            ->oldest('checked_at')
            ->orderBy('id');
    }

    /**
     * Of `$query`, the payments an ask found its gateway would not be asked about for another credential than the one
     * they were opened under (OnlinePayments::MOVED) whose method still has another (`$prints`: each credential-bound
     * method's fingerprint now, by id) — one whose old credential came back is asked as any other, and given up on as any —,
     * that support did not cancel (their word stands), and whose asks ended after `$since` (MOVED_HOURS past their late
     * hours at most: one given up on longer ago stays so, whatever its credential is now).
     *
     * @param Builder<Payment> $query
     * @param array<int, string> $prints
     * @return Builder<Payment>
     */
    private static function moved(Builder $query, array $prints, CarbonInterface $since): Builder
    {
        return $query->whereNotNull('invoice->' . OnlinePayments::MOVED)
            ->whereNull('reviewer')
            ->where(static fn(Builder $recent) => $recent
                ->where('link_expires_at', '>', $since)
                ->orWhere('invoice->' . self::ASK_UNTIL, '>', $since->getTimestamp()))
            ->where(static function (Builder $now) use ($prints): void {
                foreach ($prints as $method => $print) {
                    $now->orWhere(static fn(Builder $other) => $other->where('payment_method_id', $method)->where('invoice->' . CredentialBound::PRINT, '!=', $print));
                }
            });
    }

    /**
     * Until when the payment is asked at the open pace: its page's end, or the later moment its gateway asked to be asked
     * until (ASK_UNTIL); null for a payment with neither.
     */
    public static function askedUntil(Payment $payment): ?CarbonInterface
    {
        $page = $payment->link_expires_at;
        $until = $payment->invoice[self::ASK_UNTIL] ?? null;
        if (!is_int($until)) {
            return $page;
        }
        $asked = Carbon::createFromTimestamp($until, 'UTC');

        return $page === null || $asked->greaterThan($page) ? $asked : $page;
    }

    /**
     * Asks about one payment. One still pending long after its page closed is closed, whatever the gateway says — unless
     * its gateway holds money on it unsettled: that one (whatever its status) is held for support once the shop's review
     * hours have passed (ScheduleSettings::reviewHours(), «زمان‌بندی کارها») — as is one with things its gateway's webhooks
     * or its customer's returns named on it the gateway cannot say what came of, and one opened under another credential
     * than its method has now — pending, failed, or cancelled with its order —, held as it is given up on (OnlinePayments::
     * close()). Its page's end is read after the ask: a gateway may have moved it later (Rikhtam's coin picked late, Drivers\
     * Rikhtam\RikhtamGateway) — and it is never before its gateway's ASK_UNTIL (askedUntil()), so no payment is given up on
     * within the window its gateway still verifies it in.
     */
    private function ask(Payment $payment): void
    {
        try {
            $this->payments->check($payment);
        } catch (GatewayUnavailableException $e) {
            $this->logger->warning('Online payment {id} could not be asked about: {detail}', ['id' => $payment->id, 'detail' => $e->detail]);
        } catch (\Throwable $e) {
            $this->logger->error('Asking about online payment {id} failed: {message}', ['id' => $payment->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
        $payment->refresh();
        $closed = self::askedUntil($payment);
        if ($closed === null || !$closed->copy()->addHours($this->schedule->lateHours())->isPast()
            || OnlinePayments::isHeld($payment) || !in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Failed, PaymentStatus::Cancelled], true)) {
            return;
        }
        if (OnlinePayments::hasMoneyIn($payment)) {
            $review = $this->schedule->reviewHours();
            if ($closed->copy()->addHours($review)->isPast()) {
                $this->payments->holdUnsettled($payment, $review);
            }

            return;
        }
        $this->payments->close($payment, $this->schedule->reviewHours());
    }
}
