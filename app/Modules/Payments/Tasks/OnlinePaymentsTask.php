<?php

declare(strict_types=1);

namespace App\Modules\Payments\Tasks;

use App\Core\Database\Unreachable;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Core\Security\RateLimiter;
use App\Core\Security\ThrottleUnavailableException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Contracts\FindsLateMoney;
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
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;

/**
 * Asks the online gateways about unpaid payments by itself (OnlinePayments::check()), should a callback never come: every
 * few minutes while a page takes money — and until its gateway's ASK_UNTIL —, less often for the late hours after, since
 * a gateway may still take money late. Past those a payment is closed for good, or held for support when its gateway has
 * money on it or was never asked under the credential it knows it by; one held is never asked about. Two things bring a
 * closed one back: a transaction named on it — by its customer, support or the gateway's signed webhook —, asked with
 * until the gateway answers, a day at most (OnlinePayments::NAMED_HOURS), and money its gateway finds for it late
 * (Contracts\FindsLateMoney, findLate(): looked for first in a run). A BATCH a run, within the run's time (Budget), at
 * the owner's pace («زمان‌بندی کارها», ScheduleSettings). One that breaks is logged and stops no other, and waits its turn
 * again like one asked. Every minute, in every shop.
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

    /**
     * Minutes after a payment's end within which an ask that got no answer is not its last, whatever the owner's late
     * hours: a blockchain can say nothing came only once it was read a few minutes past that end (Drivers\Chain).
     */
    private const ONCE_MORE = 5;

    /**
     * The rate limiter's keys of when money that came late was last looked for on a method (by its id: LOOKED_KEPT seconds
     * less what is left of its window), and of a shop's last run having spent more than half its time before the round
     * (by the shop's id): the run after it looks for none, so a slow look costs the round every other run at the worst.
     */
    private const LATE_LOOKED = 'online-late-looked|';
    private const LATE_SPENT = 'online-late-spent|';
    private const LOOKED_KEPT = 86400;

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly OnlinePayments $payments,
        private readonly Budget $budget,
        private readonly LoggerInterface $logger,
        private readonly ScheduleSettings $schedule,
        private readonly RateLimiter $limiter,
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
        $ids = $methods->map(static fn(PaymentMethod $method): int => $method->id)->values()->all();
        $this->findLate($methods, $ids, $until);
        foreach ($this->due($ids, $prints) as $payment) {
            if (microtime(true) >= $until) {
                return;
            }
            try {
                $this->ask($payment);
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->logger->error('What came of online payment {id} could not be written down: {message}', ['id' => $payment->id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /**
     * Money that came for payments of the shop it no longer asks about, looked for before the round — in what a busy round
     * leaves of a run, often nothing, it would never be. One method after another (lateTurns()), no look begun once half of
     * the run's time is gone — the first always is, however little there is —: the round has the other half, and all of the
     * next run when a look ran past it (LATE_SPENT). The ids a gateway answers (Contracts\FindsLateMoney) are any shop's,
     * so they are looked up among this shop's payments, made on its online methods (`$online`), those held for support too,
     * whose money they are told of. BATCH of them a method at the most, the longest unasked first, one at least: the rest
     * are answered again at the method's next turn. A gateway that fails is logged, stopping neither the others nor the
     * round.
     *
     * @param Collection<int, PaymentMethod> $methods
     * @param list<int> $online
     */
    private function findLate(Collection $methods, array $online, float $until): void
    {
        $half = (microtime(true) + $until) / 2;
        $asked = [];
        foreach ($this->lateTurns($methods) as [$method, $gateway]) {
            // Two methods of one wallet name the same payments: each is asked about once a run.
            $asked = [...$asked, ...$this->lookLate($method, $gateway, $online, $asked, $until)];
            if (microtime(true) >= $half) {
                $this->keepLate(fn() => $this->limiter->renew(self::LATE_SPENT . CurrentBot::id(), self::LOOKED_KEPT));

                return;
            }
        }
    }

    /**
     * One look, on one method (findLate()).
     *
     * @param list<int> $online
     * @param list<int> $asked Asked about in this run already
     * @return list<int> Those asked about here
     */
    private function lookLate(PaymentMethod $method, FindsLateMoney $gateway, array $online, array $asked, float $until): array
    {
        try {
            $came = $gateway->arrived();
            $payments = $came === [] ? [] : Payment::query()
                ->whereKey($came)
                ->whereKeyNot($asked)
                ->whereIn('payment_method_id', $online)
                ->whereNotNull('link')
                ->with(self::relations())
                ->oldest('checked_at')
                ->orderBy('id')
                ->limit(self::BATCH)
                ->get();
        } catch (\Throwable $e) {
            Unreachable::rethrow($e);
            $this->lateFailed($method, $e);

            return [];
        }
        $now = [];
        foreach ($payments as $payment) {
            if ($now !== [] && microtime(true) >= $until) {
                break;
            }
            $now[] = $payment->id;
            try {
                $this->payments->moneyCame($payment);
            } catch (GatewayUnavailableException $e) {
                $this->logger->warning('Money came late for online payment {id}, which could not be asked about: {detail}', ['id' => $payment->id, 'detail' => $e->detail]);
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->logger->error('Asking about online payment {id}, which money came late for, failed: {message}', ['id' => $payment->id, 'message' => $e->getMessage(), 'exception' => $e]);
                OnlinePayments::looked($payment);
            }
        }

        return $now;
    }

    /**
     * The methods to look for late money on now, each with its gateway: those whose gateway finds it, not looked at for the
     * owner's late pace — never further apart than FindsLateMoney::PACE_MOST_MINUTES: a network lists only so far back, and
     * what it lists no more is found by nobody —, the longest unlooked first. Its look counts as it is given, whatever
     * comes of it: one that fails waits its next turn behind the others. None right after a run whose looks took most of
     * its time (LATE_SPENT). The rate limiter keeps when each was looked at; with nowhere to keep it, all of them, in no
     * order: the gateway paces its own reading.
     *
     * @param Collection<int, PaymentMethod> $methods
     * @return iterable<array{PaymentMethod, FindsLateMoney}>
     */
    private function lateTurns(Collection $methods): iterable
    {
        $pace = min($this->schedule->lateCheckMinutes(), FindsLateMoney::PACE_MOST_MINUTES) * 60;
        try {
            if ($this->limiter->availableIn(self::LATE_SPENT . CurrentBot::id(), 1) > 0) {
                $this->limiter->clear(self::LATE_SPENT . CurrentBot::id());

                return;
            }
            $unlooked = $methods->mapWithKeys(fn(PaymentMethod $method): array => [$method->id => self::LOOKED_KEPT - $this->limiter->availableIn(self::LATE_LOOKED . $method->id, 1)]);
            $methods = $methods->filter(static fn(PaymentMethod $method): bool => $unlooked[$method->id] >= $pace)
                ->sortByDesc(static fn(PaymentMethod $method): int => $unlooked[$method->id]);
        } catch (ThrottleUnavailableException) {
            $methods = $methods->shuffle();
        }
        foreach ($methods as $method) {
            try {
                $gateway = $this->gateways->forMethod($method);
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->lateFailed($method, $e);
                continue;
            }
            if ($gateway instanceof FindsLateMoney) {
                $this->keepLate(fn() => $this->limiter->renew(self::LATE_LOOKED . $method->id, self::LOOKED_KEPT));

                yield [$method, $gateway];
            }
        }
    }

    /** Runs `$write` of when late money was looked for; nowhere to keep it is no reason not to look. */
    private function keepLate(\Closure $write): void
    {
        try {
            $write();
        } catch (ThrottleUnavailableException $e) {
            $this->logger->warning('When money that came late was looked for could not be kept: {message}', ['message' => $e->getMessage()]);
        }
    }

    private function lateFailed(PaymentMethod $method, \Throwable $e): void
    {
        $this->logger->warning('Money that came late for payment method {id} could not be looked for: {detail}', ['id' => $method->id, 'detail' => $e instanceof GatewayUnavailableException ? $e->detail : $e->getMessage(), 'exception' => $e]);
    }

    /**
     * The payments of those methods to ask about now — those asked at the open pace (their page open, or within their
     * gateway's ASK_UNTIL) first, then the late ones in what is left of BATCH, LATE_SHARE of it at least: the first
     * LATE_SHARE of them asked right after the first LATE_SHARE at the open pace, the rest after all of those —, each lot
     * the never asked first, then the longest unasked; none held for support, which would fill every run. Where a page
     * ends is the later of its own end and its ASK_UNTIL (askedUntil()), its late hours counted from there. Past them, a
     * pending one (to close it), one with money in at its gateway (until it is held), and one an ask found its gateway
     * would not be asked about for its method's other credential, still so, its asks ended within MOVED_HOURS (moved():
     * to hold it) — and, whatever its status and the owner's late hours, one a transaction was named on, until that is
     * answered or its NAMED_HOURS are over (OnlinePayments::NAMED_UNTIL, endNamed()).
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
                // Past its late hours: a pending one, to close it — or any with money in at its gateway, opened under a
                // credential its method no longer has, or with a transaction named on it, until each is dealt with.
                ->orWhere(static fn(Builder $over) => $over
                    ->where('link_expires_at', '<=', $lateFrom)
                    ->where(static fn(Builder $over) => $over->whereNull($until)->orWhere($until, '<=', $lateFrom->getTimestamp()))
                    ->where(static fn(Builder $left) => $left
                        ->where('status', PaymentStatus::Pending->value)
                        ->orWhereNotNull('invoice->money_in')
                        ->orWhereNotNull('invoice->' . OnlinePayments::NAMED_UNTIL)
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
            ->whereIn('status', array_column(PaymentStatus::awaitingGateway(), 'value'))
            ->whereNull('invoice->held')
            ->with(self::relations())
            ->oldest('checked_at')
            ->orderBy('id');
    }

    /** @return array<int|string, string|\Closure> What a settlement reads of a payment: its method, and its order with what its delivery reads */
    private static function relations(): array
    {
        return ['method', 'order' => static fn(Relation $order) => $order->with(OrderService::DELIVERY_RELATIONS)];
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
     * Asks about one payment. One still pending long after its page closed is closed, whatever the gateway says — with a
     * note and a report of its own when it could not say anything (OnlinePayments::close()) —, unless
     * its gateway holds money on it unsettled: that one (whatever its status) is held for support once the shop's review
     * hours have passed (ScheduleSettings::reviewHours(), «زمان‌بندی کارها») — as is one with things its gateway's webhooks
     * or its customer's returns named on it the gateway cannot say what came of, and one opened under another credential
     * than its method has now — pending, failed, or cancelled with its order —, held as it is given up on (OnlinePayments::
     * close()). Its page's end is read after the ask: a gateway may have moved it later (Rikhtam's coin picked late, Drivers\
     * Rikhtam\RikhtamGateway) — and it is never before its gateway's ASK_UNTIL (askedUntil()), so no payment is given up on
     * within the window its gateway still verifies it in. One a transaction was named on late is neither held as unsettled
     * nor given up on while that is followed (OnlinePayments::stillFollowed()); its hours over with no answer at all, it is
     * held for support, pending or not (OnlinePayments::endNamed()).
     */
    private function ask(Payment $payment): void
    {
        $unanswered = null;
        try {
            $this->payments->check($payment);
        } catch (GatewayUnavailableException $e) {
            $unanswered = $e->detail;
            $this->logger->warning('Online payment {id} could not be asked about: {detail}', ['id' => $payment->id, 'detail' => $e->detail]);
        } catch (\Throwable $e) {
            $unanswered = 'asking about it failed on a fault of the shop\'s own: the log has it';
            $this->logger->error('Asking about online payment {id} failed: {message}', ['id' => $payment->id, 'message' => $e->getMessage(), 'exception' => $e]);
            // Maybe broken before its gateway was asked: its turn is over all the same.
            OnlinePayments::looked($payment);
        }
        $payment->refresh();
        $closed = self::askedUntil($payment);
        if ($closed === null || !$closed->copy()->addHours($this->schedule->lateHours())->isPast()
            || OnlinePayments::isHeld($payment) || !$payment->status->awaitsGateway()) {
            return;
        }
        if (OnlinePayments::hasMoneyIn($payment)) {
            $review = $this->schedule->reviewHours();
            if ($closed->copy()->addHours($review)->isPast() && !OnlinePayments::stillFollowed($payment)) {
                $this->payments->holdUnsettled($payment, $review);
            }

            return;
        }
        // Its asks just ended (no late hours, say) with this one unanswered: asked once more before it is given up on so.
        if ($unanswered !== null && $payment->status === PaymentStatus::Pending && !$closed->copy()->addMinutes(self::ONCE_MORE)->isPast()) {
            return;
        }
        $this->payments->close($payment, $this->schedule->reviewHours(), $unanswered);
        $this->payments->endNamed($payment, $unanswered);
    }
}
