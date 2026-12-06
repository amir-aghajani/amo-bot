<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Support\FileLock;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Enums\OnlineSettlement;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Telegram\Reports\ShopReports;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * What came of the payments made on online gateways, as each gateway says it (Contracts\OnlineGateway::check()) — never
 * as a call to the callback address says: that only makes the shop ask. Asked when the gateway calls back, when the
 * customer taps «بررسی پرداخت» (or the website asks), when support asks, and now and then until a page has been closed a
 * while (Tasks\OnlinePaymentsTask). Paid: settled — its order delivered, or its money to the wallet once the order had
 * closed (PaymentService::settleOnline()) — and the customer told, by whichever call settled it; closed: failed, for the
 * customer to pay again — and settled all the same, should the gateway take money on it later. Waiting with money in at
 * the gateway: marked so (hasMoneyIn()), never given up on by the shop alone, its order kept — closed by the gateway
 * after that, it is held for support at once. The asks about one payment take turns (one of TURNS lock files under
 * `$turns`, picked by the payment's id — shared hosting having no lock server): the gateway's answer and what the shop
 * does with it are one step, read afresh — two at once could otherwise settle what the other holds.
 */
final class OnlinePayments
{
    /** The lock files asks share, by payment id: few files, a rare wait between two payments. */
    private const TURNS = 32;

    /** The most different things of its own a gateway's webhooks may name on one payment (hear() with `$each`). */
    private const HEARD_MOST = 10;

    /** Writes tried of one word heard (hear() with `$each`), or of one mark (mark()), while other calls write theirs. */
    private const TRIES = 4;

    /** @var array<string, int> The turns this process holds, by lock file: one taken again inside itself is not waited for. */
    private static array $mine = [];

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly PaymentService $payments,
        private readonly OnlineInvoices $invoices,
        private readonly CustomerNotifier $notifier,
        private readonly ShopReports $reports,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
        private readonly string $turns,
    ) {}

    /** Whether the payment is held for support (hold()): the shop no longer asks its gateway about it. */
    public static function isHeld(Payment $payment): bool
    {
        return is_string($payment->invoice['held'] ?? null);
    }

    /**
     * Whether the payment's order waits for support: held, and still waiting — pending, or failed with its page (a late
     * answer can hold one) —: it does not expire and is paid no other way. One support then cancelled («لغو پرداخت») holds
     * nothing.
     */
    public static function awaitsSupport(Payment $payment): bool
    {
        return self::isHeld($payment) && in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Failed], true);
    }

    /**
     * Whether the payment is held and support has not decided it yet (Payment::whereHeld(), the held queue): still waiting
     * (awaitsSupport()), or held after its order closed with nobody's word on it — dropped unpaid in time, or paid another
     * way —, the money perhaps the customer's. One support cancelled («لغو پرداخت») is decided.
     */
    public static function awaitsDecision(Payment $payment): bool
    {
        return self::awaitsSupport($payment)
            || (self::isHeld($payment) && $payment->status === PaymentStatus::Cancelled && $payment->link !== null && $payment->reviewer === null);
    }

    /**
     * Whether its gateway said money came in on it that it has not settled yet — a part of the sum, a receipt in the
     * gateway's own review (OnlineVerdict::$moneyIn): asked on long after its page closed (Tasks\OnlinePaymentsTask), its
     * order kept from expiring meanwhile (PaymentService::expire()), and held for support should the gateway close it.
     */
    public static function hasMoneyIn(Payment $payment): bool
    {
        return ($payment->invoice['money_in'] ?? false) === true;
    }

    /**
     * Asks `$payment`'s gateway what came of it and acts on the answer, the customer told what a settlement came to; what
     * it came to. A paid or refunded one is paid without asking; one never opened on the gateway (it would not open it)
     * is closed; one held for support is not asked. `$by`: who of support asked (the report of a hold it causes names them).
     *
     * @throws GatewayUnavailableException the gateway could not say, nothing changed — or `held`: the payment is support's
     */
    public function check(Payment $payment, ?string $by = null): OnlineState
    {
        [$state, $settlement] = $this->ask($payment, $by);
        match ($settlement) {
            OnlineSettlement::Settled => $this->notifier->paymentSettled($payment),
            OnlineSettlement::Credited => $this->notifier->paymentCredited($payment),
            OnlineSettlement::Decided, null => null,
        };

        return $state;
    }

    /**
     * A signed webhook's word on the payment (Contracts\SignedWebhook): kept on it as its invoice's `heard`, once and while
     * it is unpaid, then acted on as any ask is (check()) — its gateway's check() reads it. A word about one of several
     * things of the gateway's own (`$each`, DTO\WebhookWord::$each — told apart by the word's first field, the thing's id
     * at the gateway) is kept beside the others heard (keep()); on a payment settled already it is asked about by itself
     * (heardAfter()). What it came to; null when the word could not be kept now — other calls kept theirs each time —, so
     * the gateway is to send it again (Controllers\GatewayWebhookController answers it 503).
     *
     * @param array<string, mixed> $word
     * @throws GatewayUnavailableException `held`: the payment is support's
     */
    public function hear(Payment $payment, array $word, bool $each = false): ?OnlineState
    {
        $settled = false;
        $kept = $this->inTurn($payment, function () use ($payment, $word, $each, &$settled): bool {
            if (!$each) {
                // Sent again (a gateway retries until it hears a 200): the first word stays.
                if (!isset($payment->invoice['heard'])) {
                    self::mark($payment, ['heard' => $word]);
                }

                return true;
            }
            if ($payment->status->isSettled()) {
                $settled = true;

                return $this->heardAfter($payment, $word);
            }

            return $this->keep($payment, $word);
        });
        if (!$kept) {
            return null;
        }

        return $settled ? OnlineState::Paid : $this->check($payment);
    }

    /**
     * Gives up on an unpaid payment whose page closed long ago (Tasks\OnlinePaymentsTask): failed, the customer free to
     * pay again. Should the gateway take money on it after all, its callback still settles it (check()). One its gateway's
     * signed webhooks named things of its own on (hear() with `$each`) is asked about once more (check(): settled, the
     * customer is told): one the gateway cannot say what came of stays as it is, to be asked again — a moment's outage
     * is no hold —, and is held for support once its page closed `$reviewHours` ago — never closed as if nothing came.
     * Whether this call closed it.
     */
    public function close(Payment $payment, int $reviewHours): bool
    {
        if (self::heardEach($payment) !== []) {
            try {
                $this->check($payment);
            } catch (GatewayUnavailableException $e) {
                $closed = $payment->link_expires_at;
                if (!$e->held && ($closed === null || $closed->copy()->addHours($reviewHours)->isPast())) {
                    $this->inTurn($payment, function () use ($payment, $e): void {
                        if (!$payment->status->isSettled() && !self::isHeld($payment)) {
                            $this->hold($payment, sprintf('the gateway could not say what came of what its signed webhooks named on payment #%d by the time the shop gives up on it: %s', $payment->id, $e->detail), null, PaymentService::NOTE_UNFOLLOWED);
                        }
                    });
                }

                return false;
            }
            $payment->refresh();
            if ($payment->status !== PaymentStatus::Pending || self::isHeld($payment) || self::hasMoneyIn($payment)) {
                return false;
            }
        }

        return $this->payments->closeOnline($payment);
    }

    /**
     * Leaves to support a payment its gateway kept money on, unsettled, `$hours` after its page closed (Tasks\
     * OnlinePaymentsTask): the shop's own asking stops there.
     */
    public function holdUnsettled(Payment $payment, int $hours): void
    {
        $this->inTurn($payment, function () use ($payment, $hours): void {
            if (!$payment->status->isSettled()) {
                $this->hold($payment, sprintf('the gateway kept money on payment #%d unsettled for %d hours after its page closed', $payment->id, $hours), null, PaymentService::NOTE_UNSETTLED);
            }
        });
    }

    /**
     * Whether the order was paid on one of its pages of `$method` the checkout would not show again — its page closing
     * within PaymentService::LINK_SPARE_MINUTES, or closed —: each is asked about before another is opened (a bank's text
     * may reach the gateway minutes after the transfer); what settling the one the gateway says was paid came to, null
     * for none. Settled: the checkout answers with the order as it stands — the customer's word on it —, so no notice is
     * sent; credited — its order closed in that same moment —: the customer is told the money went to the wallet; decided
     * by another call a moment earlier: that call told them. A gateway that cannot say is asked again later (Tasks\
     * OnlinePaymentsTask); the checkout goes on meanwhile. One whose answer holds it for support stops the checkout.
     *
     * @throws PaymentHeldException a page's answer held it: its order waits for support
     */
    public function paidBefore(Order $order, PaymentMethod $method): ?OnlineSettlement
    {
        if ($this->gateways->kind($method->driver) !== GatewayKind::Online) {
            return null;
        }
        $closing = $order->payments()
            ->where('payment_method_id', $method->id)
            ->where('status', PaymentStatus::Pending->value)
            ->whereNotNull('link')
            ->where('link_expires_at', '<=', now()->addMinutes(PaymentService::LINK_SPARE_MINUTES))
            ->with('method')
            ->get();
        foreach ($closing as $payment) {
            try {
                [, $settlement] = $this->ask($payment, null);
            } catch (GatewayUnavailableException $e) {
                if ($e->held) {
                    throw new PaymentHeldException($payment);
                }
                $this->logger->warning('Online payment {id} could not be asked about before another page was opened: {detail}', ['id' => $payment->id, 'detail' => $e->detail]);

                continue;
            }
            match ($settlement) {
                // The checkout shows the customer the order; the referrer of a commission it earned hears it here.
                OnlineSettlement::Settled => $this->notifier->commissionSettled($payment),
                OnlineSettlement::Credited => $this->notifier->paymentCredited($payment),
                OnlineSettlement::Decided, null => null,
            };
            if ($settlement !== null) {
                return $settlement;
            }
        }

        return null;
    }

    /**
     * check() but telling nobody: the gateway's word, and what settling it came to when it was paid (Decided for one paid
     * before it was asked).
     *
     * @return array{OnlineState, OnlineSettlement|null}
     * @throws GatewayUnavailableException
     */
    private function ask(Payment $payment, ?string $by): array
    {
        return $this->inTurn($payment, fn(): array => $this->askNow($payment, $by));
    }

    /**
     * ask(), its turn taken and the payment read afresh: paid or refunded is paid without asking; never opened on its
     * gateway, or held and since cancelled by support, is closed; held and not decided by support (awaitsDecision()) is
     * support's — the customer who asks is told so. One the gateway closes after saying money came in on it is closed,
     * then held (hold()). One whose driver is no longer installed cannot be asked: pending, it is held; else closed.
     *
     * @return array{OnlineState, OnlineSettlement|null}
     * @throws GatewayUnavailableException `held` when this answer held it, or it is held and support has not decided it
     */
    private function askNow(Payment $payment, ?string $by): array
    {
        if ($payment->status->isSettled()) {
            return [OnlineState::Paid, OnlineSettlement::Decided];
        }
        if ($payment->link === null || (self::isHeld($payment) && !self::awaitsDecision($payment))) {
            return [OnlineState::Closed, null];
        }
        if (self::isHeld($payment)) {
            throw new GatewayUnavailableException('Held for support: ' . $payment->invoice['held'], held: true);
        }
        if ($this->gateways->find($payment->method->driver) === null) {
            // Its gateway's driver taken out of the shop since (a gateway gone): nothing can ask it now. A closed one
            // stays closed; a pending one is support's, who look at the gateway itself — no word of money to the customer.
            if ($payment->status !== PaymentStatus::Pending) {
                return [OnlineState::Closed, null];
            }
            $detail = sprintf('payment #%d\'s gateway (%s) is no longer installed in this shop, so it cannot be asked what came of it', $payment->id, $payment->method->driver);
            $this->hold($payment, $detail, $by, PaymentService::NOTE_GATEWAY_GONE, money: false);

            throw new GatewayUnavailableException($detail, held: true);
        }
        $gateway = $this->gateways->forPayment($payment);
        if (!$gateway instanceof OnlineGateway) {
            throw new \LogicException("Payment #{$payment->id} was not made on an online gateway.");
        }

        try {
            $verdict = $gateway->check($payment);
        } catch (GatewayUnavailableException $e) {
            if ($e->held) {
                $this->hold($payment, $e->detail, $by);
            }

            throw $e;
        } finally {
            // Without its updated_at: asking is no news of the payment, and an idle order's expiry reads that.
            $payment->newQuery()->whereKey($payment->id)->toBase()->update(['checked_at' => $payment->freshTimestamp()]);
        }

        if ($verdict->state === OnlineState::Paid) {
            $settlement = $this->payments->settleOnline($payment, $verdict->reference);
            // More money on it than what paid it, told by the call that settled it.
            if ($verdict->besides !== null && $settlement !== OnlineSettlement::Decided) {
                $this->paidBesides($payment, $verdict->besides);
            }

            return [OnlineState::Paid, $settlement];
        }
        if ($verdict->state === OnlineState::Closed) {
            $this->payments->closeOnline($payment);
            // Money it once said came in on it, closed with nothing settled: support looks at the gateway at once.
            if (self::hasMoneyIn($payment)) {
                $detail = sprintf('the gateway closed payment #%d after saying money had come in on it', $payment->id);
                $this->hold($payment, $detail, $by, PaymentService::NOTE_CLOSED_WITH_MONEY);

                throw new GatewayUnavailableException($detail, held: true);
            }
        } elseif ($verdict->moneyIn && !self::hasMoneyIn($payment) && self::mark($payment, ['money_in' => true])) {
            $this->logger->info('Online payment {id} has money in at its gateway, not settled yet', ['id' => $payment->id]);
        }

        return [$verdict->state, null];
    }

    /**
     * Leaves a payment to support — its gateway answered what does not fit it (another order, a smaller amount, an
     * underpayment its customer accepted), kept money on it unsettled too long, or closed it after saying money had come
     * in on it; what its signed webhooks named on it could not be followed up; or its gateway's driver is no longer
     * installed: never settled by the shop's own asking from then on — the gateway would only say "verified before" —, its
     * note (`$note`) saying so on the payments screen, the log what the gateway said, and the report group told once
     * (ShopReports::heldPayment()), in one transaction. One whose order had closed already (dropped unpaid, or paid
     * another way: awaitsDecision() but not awaitsSupport()) has its customer told unprompted that it reached the shop
     * and support is checking it — nothing else would tell them their money arrived —, unless it is held for no money the
     * gateway said came (`$money` false: too many things named on it, its driver gone).
     */
    private function hold(Payment $payment, string $detail, ?string $by, string $note = PaymentService::NOTE_HELD, bool $money = true): void
    {
        $held = $this->db->transaction(function () use ($payment, $detail, $by, $note): bool {
            if (!self::mark($payment, ['held' => $detail], ['note' => $note])) {
                return false;
            }
            $this->reports->heldPayment($payment, $payment->reference ?? $this->invoices->orderId($payment), $detail, $by);

            return true;
        });
        if ($held) {
            $this->logger->error('Online payment {id} is held for support: {detail}', ['id' => $payment->id, 'detail' => $detail]);
            if ($money && self::awaitsDecision($payment) && !self::awaitsSupport($payment)) {
                $this->notifier->paymentHeld($payment);
            }
        }
    }

    /**
     * Keeps a word about one of several things of the gateway's own (hear() with `$each`) beside those heard, as their
     * list, in its turn: not again when one heard of the same thing (its first field) says all it says — sent again —,
     * beside it when it says more (a mark a later webhook added), so the list only grows and a write over it is known
     * to be over the list read (mark()'s `$grown`). A new thing past HEARD_MOST holds the payment for support, since it
     * may be the one paid. Nothing is kept on a payment held for support; one paid meanwhile hears it after (heardAfter()).
     * A word another call kept meanwhile — the turn not had, its lock's folder not writable — is read afresh and this one
     * kept beside it, TRIES times at most: false when it still was not kept, said in the log.
     *
     * @param array<string, mixed> $word
     */
    private function keep(Payment $payment, array $word): bool
    {
        $field = (string) array_key_first($word);
        for ($try = 0; $try < self::TRIES; $try++) {
            // As read now (mark() read it again when it refused): held, it is support's — nothing more kept on it —; paid
            // meanwhile, the word is one after it was paid.
            if (self::isHeld($payment)) {
                return true;
            }
            if ($payment->status->isSettled()) {
                return $this->heardAfter($payment, $word);
            }
            $heard = $payment->invoice['heard'] ?? null;
            $heard = is_array($heard) && array_is_list($heard) ? $heard : [];
            $things = [];
            foreach ($heard as $kept) {
                $thing = is_array($kept) ? ($kept[$field] ?? null) : null;
                if ($thing === $word[$field] && array_diff_key($word, $kept) === [] && array_filter($word, static fn(mixed $value, int|string $key): bool => $kept[$key] !== $value, ARRAY_FILTER_USE_BOTH) === []) {
                    return true;
                }
                $things[(string) json_encode($thing)] = true;
            }
            if (!isset($things[(string) json_encode($word[$field])]) && count($things) >= self::HEARD_MOST) {
                $this->hold($payment, sprintf('the gateway\'s signed webhooks named more than %d of its own payments for payment #%d (its reference there %s): one past them may be the one paid — support decides', self::HEARD_MOST, $payment->id, $payment->reference ?? '-'), null, PaymentService::NOTE_UNFOLLOWED, money: false);

                return true;
            }
            if (self::mark($payment, ['heard' => [...$heard, $word]], grown: ['heard' => count($heard)])) {
                return true;
            }
        }
        $this->logger->error('Online payment {id}\'s signed webhook was not kept: other calls kept theirs each of {tries} times; the gateway is answered 503, to send it again', ['id' => $payment->id, 'tries' => self::TRIES]);

        return false;
    }

    /**
     * A signed webhook's word about one of several things of the gateway's own on a payment settled already (hear() with
     * `$each`), in its turn: the thing that settled it (its reference) heard again is nothing; another is asked about at
     * the gateway by itself — paid, or held, it is told to the report group and the log (paidBesides()); money in on it
     * is said in the log, its last word (paid, held) to come —, never settled nor held, the customer told nothing. False
     * when the gateway could not be asked: the webhook is to be sent again, nothing else asking about it.
     *
     * @param array<string, mixed> $word
     */
    private function heardAfter(Payment $payment, array $word): bool
    {
        $thing = reset($word);
        $gateway = $this->gateways->forPayment($payment);
        if (((is_string($thing) || is_int($thing)) && (string) $thing === $payment->reference) || !$gateway instanceof OnlineGateway) {
            return true;
        }
        $alone = clone $payment;
        $alone->setAttribute('invoice', ['heard' => [$word]] + ($payment->invoice ?? []));
        try {
            $verdict = $gateway->check($alone);
        } catch (GatewayUnavailableException $e) {
            if (!$e->held) {
                $this->logger->warning('Online payment {id} was paid; what a signed webhook named after could not be asked about: {detail}', ['id' => $payment->id, 'detail' => $e->detail]);

                return false;
            }
            $this->paidBesides($payment, $e->detail);

            return true;
        }
        if ($verdict->state === OnlineState::Paid) {
            $this->paidBesides($payment, sprintf('the gateway says %s, which its signed webhook named after payment #%d was paid by %s, was paid in full too', $verdict->reference ?? json_encode($thing), $payment->id, $payment->reference ?? '-'));
        } elseif ($verdict->moneyIn) {
            $this->logger->warning('Online payment {id} was paid; its gateway has money in on {thing} as well, not settled yet', ['id' => $payment->id, 'thing' => json_encode($thing)]);
        }

        return true;
    }

    /**
     * Tells the report group and the log of money the gateway has on a payment settled already, besides what paid it
     * (`$detail`, its word): never settled by the shop, the customer told nothing — support's to give, if theirs.
     */
    private function paidBesides(Payment $payment, string $detail): void
    {
        $this->logger->error('Online payment {id} was paid, and its gateway has more money on it: {detail}', ['id' => $payment->id, 'detail' => $detail]);
        $this->reports->paidBesides($payment, $payment->reference ?? $this->invoices->orderId($payment), $detail);
    }

    /**
     * The words heard on the payment about things of its gateway's own (hear() with `$each`): its invoice's `heard` when
     * that is their list; none otherwise.
     *
     * @return list<mixed>
     */
    private static function heardEach(Payment $payment): array
    {
        $heard = $payment->invoice['heard'] ?? null;

        return is_array($heard) && array_is_list($heard) && $heard !== [] && is_array($heard[0]) ? $heard : [];
    }

    /**
     * Runs `$step` in the payment's turn — the lock asks about it share, waited for; already this process's, taken again
     * at once —, the payment read afresh first: what an ask that held the turn did (settled, held, closed) is what this one
     * sees.
     *
     * @template T
     * @param \Closure(): T $step
     * @return T
     */
    private function inTurn(Payment $payment, \Closure $step): mixed
    {
        $path = $this->turns . '/' . ($payment->id % self::TURNS) . '.lock';
        $turn = isset(self::$mine[$path]) ? null : FileLock::wait($path);
        self::$mine[$path] = (self::$mine[$path] ?? 0) + 1;
        try {
            $fresh = $payment->newQuery()->whereKey($payment->id)->first();
            if ($fresh !== null) {
                // Its attributes only: the relations the caller loaded stay.
                $payment->setRawAttributes($fresh->getAttributes(), true);
            }

            return $step();
        } finally {
            if (--self::$mine[$path] === 0) {
                unset(self::$mine[$path]);
            }
            $turn?->release();
        }
    }

    /**
     * Writes the shop's `$marks` into the payment's invoice (and `$more` beside it) in one conditional update, while it
     * holds none of them nor a hold and is still unpaid — of two at once one writes, a hold is never written over, a
     * settled payment never marked. `$grown`: marks that are lists written longer, by how many items each held as read —
     * written over only while it still holds that many (none: absent), so an item another call added meanwhile is never
     * lost. Any other mark writes the words heard (`heard`) back as read, so only while they are as read — absent, or a
     * list as long (a single word, once kept, is never written again) —: one refused only for a word heard meanwhile is
     * written again over the payment as it is now, TRIES times at most. True when this call did; the payment is read
     * afresh otherwise. Marking is news of it: its updated_at moves.
     *
     * @param array<string, mixed> $marks
     * @param array<string, mixed> $more
     * @param array<string, int> $grown
     */
    private static function mark(Payment $payment, array $marks, array $more = [], array $grown = []): bool
    {
        $absent = array_unique(['held', ...array_keys(array_diff_key($marks, $grown))]);
        for ($try = 1; ; $try++) {
            $heard = $payment->invoice['heard'] ?? null;
            $payment->forceFill(['invoice' => $marks + ($payment->invoice ?? [])] + $more);
            $payment->updateTimestamps();
            $query = $payment->newQuery()->whereKey($payment->id)
                ->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::Failed->value, PaymentStatus::Cancelled->value]);
            foreach ($absent as $mark) {
                $query->whereNull('invoice->' . $mark);
            }
            foreach ($grown as $list => $items) {
                $items === 0 ? $query->whereNull('invoice->' . $list) : $query->whereJsonLength('invoice->' . $list, $items);
            }
            $guarded = !array_key_exists('heard', $marks) && ($heard === null || (is_array($heard) && array_is_list($heard)));
            if ($guarded) {
                $heard === null ? $query->whereNull('invoice->heard') : $query->whereJsonLength('invoice->heard', count($heard));
            }
            if ($query->toBase()->update($payment->getDirty()) === 1) {
                $payment->syncOriginal();

                return true;
            }
            $payment->refresh();
            $fresh = $payment->invoice ?? [];
            $markedMeanwhile = array_filter($absent, static fn(string $mark): bool => isset($fresh[$mark])) !== [];
            if (!$guarded || $try >= self::TRIES || ($fresh['heard'] ?? null) === $heard || $markedMeanwhile
                || !in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Failed, PaymentStatus::Cancelled], true)) {
                return false;
            }
        }
    }
}
