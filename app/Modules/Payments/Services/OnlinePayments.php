<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Database\JsonKeys;
use App\Core\Security\RateLimiter;
use App\Core\Security\ThrottleUnavailableException;
use App\Core\Support\FileLock;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\FindsLateMoney;
use App\Modules\Payments\Contracts\NamingReturn;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\Contracts\SingleUsePage;
use App\Modules\Payments\Contracts\TakesRest;
use App\Modules\Payments\DTO\SeenTransfer;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Enums\OnlineSettlement;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Telegram\Reports\ShopReports;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * What came of the payments made on online gateways, as each gateway says it (Contracts\OnlineGateway::check()) — never
 * as a call to the callback address says: that only makes the shop ask. Asked when the gateway calls back, when the
 * customer taps «بررسی پرداخت» (or the website asks), when support asks, and now and then until a page has been closed a
 * while — for a day more once a transaction is named on it, and when its gateway finds money late (moneyCame()) —
 * (Tasks\OnlinePaymentsTask). Paid: settled — its order delivered, or its money to the wallet once the order had closed
 * (PaymentService::settleOnline()) — and the customer told, by whichever call settled it; closed: failed, for the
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

    /**
     * The most different words a payment's returns keep (heardReturn()): anyone with the return's address may write it
     * over and over, so a newer one takes the oldest one's place — the newest are kept, a customer's last try likeliest
     * the paid one.
     */
    public const RETURNS_MOST = 5;

    /**
     * The invoice key counting the words a payment's returns dropped for newer ones (keep()): a list of words is told
     * from another as long by it (mark()).
     */
    private const DROPPED = 'heard_dropped';

    /**
     * Hours a payment is asked about, at the most, because of a word named on it — by a return, its payer or support
     * (heardReturn(), keepReturn()), or a signed webhook (hear() with `$each`) —, whatever its status and however long ago
     * its page closed: until its gateway answers, or all of them when its payer named it (Contracts\NamingByPayer: a
     * network may list a transfer some time after its hash was given), who is told so.
     */
    public const NAMED_HOURS = 24;

    /**
     * The invoice key of the moment those hours end, a Unix time: moved on by every word named, one named before too
     * (stamp()). It is not the gateway's window (Tasks\OnlinePaymentsTask::ASK_UNTIL): it keeps no order from expiring,
     * and counts from the word alone. Tasks\OnlinePaymentsTask asks until it, then ends it (endNamed()).
     */
    public const NAMED_UNTIL = 'named_until';

    /** The invoice key saying the payment's gateway answered since the last word was named on it (NAMED_UNTIL): endNamed(). */
    private const NAMED_ANSWERED = 'named_answered';

    /**
     * The invoice key of a hold made after support had cancelled the payment («لغو پرداخت»): news they have not seen, so
     * it waits for their word again (awaitsDecision()); taken off as they give it (PaymentService::cancel()).
     */
    public const HELD_ANEW = 'held_anew';

    /**
     * The invoice key marking a payment its gateway would not be asked about, while the shop's asks of it ran (stillAsked()),
     * since its method has another credential than the one it was opened under (Contracts\CredentialBound; foundMoved()):
     * the shop's asks of it go on past their end while that holds, a day at most, to hold it for support (Tasks\
     * OnlinePaymentsTask, close()). One asked only after its asks ended was given up on already, and is left so, as is
     * one its gateway closed knowing nothing was paid (closedKnownUnpaid()); taken off once its gateway answers under the
     * credential it was opened with (unmarkMoved()).
     */
    public const MOVED = 'credential_moved';

    /**
     * The invoice key marking a payment failed or cancelled already, under a note of its own (its order paid another way,
     * dropped unpaid…), that its gateway then answered closed — not paid — under the credential it was opened with: closed
     * knowing nothing was paid, as the notes say it (closedKnownUnpaid()).
     */
    public const CLOSED_UNPAID = 'closed_unpaid';

    /** The invoice key saying the money in on a payment made straight on a blockchain is final and short of it (cameShort()). */
    private const SHORT = 'money_short';

    /**
     * The invoice keys of what support was told of besides what paid a payment (paidBesides()): each piece of news by its
     * mark, and how many small transfers of one made straight on a blockchain. Anybody who sees its memo on the chain may
     * send any number of small ones, so SMALL_MOST are reported in all, the last saying there will be no more; one of the
     * whole sum costs its sender the price, and is reported always.
     */
    private const TOLD_BESIDES = 'told_besides';
    private const TOLD_SMALL = 'told_small';
    private const SMALL_MOST = 4;

    /**
     * The invoice key of the transfers support weighs on a held payment made straight on a blockchain (heldTransfers()).
     * A shop with no report group reads them on the payment alone.
     */
    private const HELD_TRANSFERS = 'held_transfers';

    /** Decimals two amounts of a coin are compared by: the most any network counts one to. */
    private const COIN_SCALE = 18;

    /** Writes tried of one word heard (hear() with `$each`), or of one mark (mark()), while other calls write theirs. */
    private const TRIES = 4;

    /**
     * Reports of return words nothing will ask about (unaskedReturn()) per payment in REPORTS_WINDOW: anyone with a
     * return's address may send words over and over — past these, the log alone has them.
     */
    private const REPORTS_MOST = 3;
    private const REPORTS_WINDOW = 86400;

    /**
     * Reports of payments given up on with their gateway not answering (closeUnanswered()) per method in REPORTS_WINDOW: a
     * long outage, or a key that may not ask, says it of every page left open — past these, their note and the log have it.
     */
    private const UNANSWERED_MOST = 5;

    /** @var array<string, int> The turns this process holds, by lock file: one taken again inside itself is not waited for. */
    private static array $mine = [];

    /**
     * Whether what runs now answers the payment's own customer (answering()): a hold it makes is said in that answer, so
     * no notice of it is sent (hold()).
     */
    private bool $answering = false;

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly PaymentService $payments,
        private readonly OnlineInvoices $invoices,
        private readonly CustomerNotifier $notifier,
        private readonly ShopReports $reports,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
        private readonly RateLimiter $limiter,
        private readonly ScheduleSettings $schedule,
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
     * way —, the money perhaps the customer's. One support cancelled («لغو پرداخت») is decided — unless it was held after
     * that (HELD_ANEW): what it is held for is news to them.
     */
    public static function awaitsDecision(Payment $payment): bool
    {
        return self::awaitsSupport($payment)
            || (self::isHeld($payment) && $payment->status === PaymentStatus::Cancelled && $payment->link !== null
                && ($payment->reviewer === null || ($payment->invoice[self::HELD_ANEW] ?? false) === true));
    }

    /**
     * Whether its gateway said money came in on it that it has not settled yet — a part of the sum, a receipt in the
     * gateway's own review (OnlineVerdict::$moneyIn), or a sum its verify would not confirm just then
     * (GatewayUnavailableException::$moneyIn): asked on long after its page closed (Tasks\OnlinePaymentsTask), its order
     * kept from expiring meanwhile (PaymentService::expire()), and held for support should the gateway close it.
     */
    public static function hasMoneyIn(Payment $payment): bool
    {
        return ($payment->invoice['money_in'] ?? false) === true;
    }

    /**
     * Whether the payment waits for that money (hasMoneyIn()) to be settled: unpaid — whatever became of its order — and
     * not held; the `money_in` of the panels' row and of the website's order. The mark stays on a held one: its hold
     * speaks of it then.
     */
    public static function awaitsMoney(Payment $payment): bool
    {
        return $payment->status->awaitsGateway() && self::hasMoneyIn($payment) && !self::isHeld($payment);
    }

    /**
     * Whether the money in on a payment made straight on a blockchain (hasMoneyIn()) is final and less than it asked, as
     * its gateway said last (OnlineVerdict::$short): no waiting completes it, and nothing sent after is added to it. An
     * ask that failed says nothing of it: it stays so while the network is silent.
     */
    public static function cameShort(Payment $payment): bool
    {
        return self::hasMoneyIn($payment) && ($payment->invoice[self::SHORT] ?? false) === true;
    }

    /**
     * Whether its customer is to send the whole sum once more: a transfer of less came for it (cameShort()), unheld, and
     * its page is open. The one payment with money in whose address, amount and comment are shown again, by every surface
     * that asks this — the bot's checkout, the website's order, the shop's own page, a checkout repeated —: nothing else
     * settles it. Once its page's end is past, none shows them, and its customer writes to support.
     */
    public static function sendsWhole(Payment $payment): bool
    {
        return self::awaitsMoney($payment) && self::cameShort($payment) && $payment->hasOpenPage();
    }

    /**
     * Whether its customer, having paid a part of the sum, pays the rest on the same page: money in on it (awaitsMoney()),
     * its gateway's page open, and a gateway whose page takes a sum in parts (Contracts\TakesRest). The one rule of every
     * screen that shows such a payment its page again, or speaks of the rest: the bot, the website's order, the return
     * page.
     */
    public function takesRest(Payment $payment): bool
    {
        return self::awaitsMoney($payment) && $payment->hasOpenPage() && $this->gateways->find($payment->method->driver) !== null
            && $this->gateways->forPayment($payment) instanceof TakesRest;
    }

    /**
     * The transfers a payment made straight on a blockchain is held for, and those support was told came for it since
     * (hold(), heldMoneyCame()), the oldest first: each as SeenTransfer has it, `at` a Unix time. None for any other.
     *
     * @return list<array{transaction: string, amount: string, currency: string, at: int, held_first: int|null}>
     */
    public static function heldTransfers(Payment $payment): array
    {
        $kept = $payment->invoice[self::HELD_TRANSFERS] ?? [];
        usort($kept, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);

        return $kept;
    }

    /**
     * What is named on the payment, each once, as it is looked up: the id each word heard on it opens with (keep()) — a
     * transaction's number at its gateway or its hash, where returns, its payer or support name it (heardReturn()).
     *
     * @return list<string>
     */
    public static function named(Payment $payment): array
    {
        return array_values(array_unique(array_filter(array_map(static fn(mixed $word): mixed => is_array($word) ? reset($word) : null, self::heardEach($payment)), is_string(...))));
    }

    /**
     * Another payment the order waits for, when the payment's page opens once (Contracts\SingleUsePage) or it is made
     * straight on a blockchain (Contracts\NamingByPayer): one held for support, whatever its method — the order is paid no
     * other way (PaymentService::heldOf()) —, else one with the same method that has money in (PaymentService::moneyIn())
     * and did not come short (cameShort()): a page this one replaced, paid on after all, or a transfer found for an earlier
     * address. Nobody is led on to this one meanwhile, nor shown its address — its message may still be in the chat —, or
     * they would pay twice. Null for none.
     */
    public function awaitedBeside(Payment $payment): ?Payment
    {
        $driver = $payment->method->driver;
        if (!$this->gateways->namedByPayer($driver) && ($this->gateways->find($driver) === null || !$this->gateways->forPayment($payment) instanceof SingleUsePage)) {
            return null;
        }
        $held = PaymentService::heldOf($payment->order);

        return $held !== null && $held->id !== $payment->id
            ? $held
            : $this->payments->moneyIn($payment->order, $payment->method)->first(static fn(Payment $other): bool => $other->id !== $payment->id && !self::cameShort($other));
    }

    /**
     * Whether a word named on the payment after its asks at the open pace ended is still followed (NAMED_UNTIL): it is not
     * given up on, nor held as unsettled, meanwhile. One named before that leaves the shop's own hours as they are.
     */
    public static function stillFollowed(Payment $payment): bool
    {
        $until = self::namedUntil($payment);
        $closed = OnlinePaymentsTask::askedUntil($payment);

        return $until !== null && $until > now()->getTimestamp()
            && ($closed === null || $until - self::NAMED_HOURS * 3600 > $closed->getTimestamp());
    }

    /**
     * Whether an ask found its gateway would not be asked about it with the credential its method has now (MOVED): held
     * for support when the shop's asks of it end, should that still hold (close()).
     */
    public static function foundMoved(Payment $payment): bool
    {
        return ($payment->invoice[self::MOVED] ?? false) === true;
    }

    /**
     * Whether the payment stands closed with its gateway never asked (PaymentService::NOTE_UNASKED) — nothing a return
     * named, or support gave, kept on it since (heardReturn(): asked with that, it is no longer so) —: no word that nothing
     * was paid, the customer is told (the bot, the website's order).
     */
    public static function closedUnasked(Payment $payment): bool
    {
        return $payment->note === PaymentService::NOTE_UNASKED && self::heardEach($payment) === [];
    }

    /**
     * Whether asking the payment's gateway now would not ask it (OnlineVerdict::$unasked), told without asking: closed so
     * before (closedUnasked()), or nothing a return named kept on it and its gateway answers only with what its customer's
     * returns name (GatewayRegistry::asksOnlyNamed(): BitPay.ir; PayPing asks by its report without one, and a payment
     * made straight on a blockchain is looked for on its network).
     */
    public function unaskedNow(Payment $payment): bool
    {
        return self::closedUnasked($payment)
            || (self::heardEach($payment) === [] && $this->gateways->asksOnlyNamed($payment->method->driver));
    }

    /**
     * Asks `$payment`'s gateway what came of it and acts on the answer, the customer told what a settlement came to; what
     * it came to. A paid or refunded one is paid without asking; one never opened on the gateway (it would not open it)
     * is closed; one held for support is not asked. The shop's own ask, or a gateway's call for one: a hold it makes is
     * told to the customer (hold()), who is not there to read the answer.
     *
     * @throws GatewayUnavailableException the gateway could not say, nothing changed — or `held`: the payment is support's
     */
    public function check(Payment $payment): OnlineState
    {
        return $this->told($payment, $this->ask($payment, null))[0];
    }

    /**
     * check() for whoever asked — the payment's customer, who reads in the answer that it is held, or `$by` of support (the
     * report of a hold it causes names them) —, and whether its gateway was asked at all: false when the shop had nothing
     * to ask it with — a payment no customer's return named anything on (OnlineVerdict::$unasked) —, whatever it came to.
     *
     * @return array{OnlineState, bool}
     * @throws GatewayUnavailableException
     */
    public function checkAsked(Payment $payment, ?string $by = null): array
    {
        return $this->answering($by === null, fn(): array => $this->told($payment, $this->ask($payment, $by)));
    }

    /**
     * Money may have come for the payment since the shop stopped asking about it (Contracts\FindsLateMoney::arrived(),
     * which only says where to look): an unpaid one is asked about as any is (check()), a settled one as of a second word
     * after its settlement (heardAfter()), so what came is told to support and never settles it twice; of one held for
     * support, decided by them or not, they are told too, nothing settled and its hold as it was (heldMoneyCame()).
     *
     * @throws GatewayUnavailableException
     */
    public function moneyCame(Payment $payment): void
    {
        $told = $this->inTurn($payment, function () use ($payment): bool {
            if (!$payment->status->isSettled() && !self::isHeld($payment)) {
                return false;
            }
            self::looked($payment);
            $payment->status->isSettled() ? $this->heardAfter($payment, null) : $this->heldMoneyCame($payment);

            return true;
        });
        if (!$told) {
            $this->check($payment);
        }
    }

    /**
     * Tells the report group of money that came for a held payment and is its own by its amount or its comment (Contracts\
     * FindsLateMoney::cameFor(), which answers each transfer once, marked told in the same transaction as the report):
     * support may have given its customer their due by hand, so the shop settles nothing, lifts no hold and tells the
     * customer nothing — the hold told them. What is reported is kept on it as well (heldTransfers()). Small ones as
     * paidBesides() counts them. One support had cancelled waits for their word anew (HELD_ANEW), told by the row as locked
     * here, as hold() tells it.
     *
     * @throws GatewayUnavailableException
     */
    private function heldMoneyCame(Payment $payment): void
    {
        $gateway = $this->gateways->forPayment($payment);
        if (!$gateway instanceof FindsLateMoney) {
            return;
        }
        $this->db->transaction(function () use ($payment, $gateway): void {
            $told = [];
            $small = self::smallTold($payment);
            foreach ($gateway->cameFor($payment) as $seen) {
                $this->logger->error('Online payment {id} is held, and money of its own came: {amount} {coin}, transaction {transaction}', ['id' => $payment->id, 'amount' => $seen->amount, 'coin' => $seen->coin->value, 'transaction' => $seen->transaction]);
                $isSmall = self::isSmall($payment, $seen);
                if ($isSmall && ++$small > self::SMALL_MOST) {
                    continue;
                }
                $told[] = [$seen, $isSmall, $isSmall && $small === self::SMALL_MOST];
            }
            if ($told === []) {
                return;
            }
            self::lock($payment);
            $anew = $payment->status === PaymentStatus::Cancelled && $payment->reviewer !== null;
            self::write($payment, [
                self::HELD_TRANSFERS => [...self::heldTransfers($payment), ...array_map(static fn(array $one): array => self::transfer($one[0]), $told)],
                self::TOLD_SMALL => min($small, self::SMALL_MOST),
            ] + ($anew ? [self::HELD_ANEW => true] : []));
            foreach ($told as [$seen, $isSmall, $last]) {
                $this->reports->heldMoneyCame($payment, $payment->reference ?? $this->invoices->orderId($payment), $seen, $isSmall, $anew, $last);
            }
        });
    }

    /**
     * A signed webhook's word on the payment (Contracts\SignedWebhook): kept on it as its invoice's `heard`, once and while
     * it is unpaid, then acted on as any ask is (check()) — its gateway's check() reads it. A word about one of several
     * things of the gateway's own (`$each`, DTO\WebhookWord::$each — told apart by the word's first field, the thing's id
     * at the gateway) is kept beside the others heard (keep()) and followed as a return's is, whatever became of the
     * payment meanwhile (NAMED_HOURS); on a payment settled already, or one held that support has decided, it is asked
     * about by itself (heardAfter()). What it came to; null when the word could not be kept now — other calls kept theirs
     * each time, or one named after the payment was paid or decided could not be asked about —, so the gateway is to send
     * it again (Controllers\GatewayWebhookController answers it 503).
     *
     * @param array<string, mixed> $word
     * @throws GatewayUnavailableException `held`: the payment is support's
     */
    public function hear(Payment $payment, array $word, bool $each = false): ?OnlineState
    {
        $after = null;
        $kept = $this->inTurn($payment, function () use ($payment, $word, $each, &$after): bool {
            if (!$each) {
                // Sent again (a gateway retries until it hears a 200): the first word stays.
                if (!isset($payment->invoice['heard'])) {
                    self::mark($payment, ['heard' => $word]);
                }

                return true;
            }
            $after = match (true) {
                $payment->status->isSettled() => OnlineState::Paid,
                self::isHeld($payment) && $payment->reviewer !== null && !self::awaitsDecision($payment) => OnlineState::Closed,
                default => null,
            };

            return $after === null ? $this->keep($payment, $word) : $this->heardAfter($payment, $word);
        });

        return $kept ? $after ?? $this->check($payment) : null;
    }

    /**
     * What a customer's return named (Contracts\NamingReturn: their browser sent it back) — or what support gave of what
     * the gateway's panel shows (Contracts\NamingByHand; `$by`: who of support) —: kept on the payment beside the others
     * its returns named (keep()), RETURNS_MOST at most, then acted on as any ask is (checkAsked()) — its gateway's check()
     * reads them — and asked about for NAMED_HOURS from then at the most, whatever the payment's status (Tasks\
     * OnlinePaymentsTask, endNamed()). A newer one past RETURNS_MOST takes the oldest one's place, that one asked about
     * once more beside them as it goes (checkBeside()). It is its only copy, sent by nobody again: one not kept — other
     * calls kept theirs each time — is asked about once beside those kept. A payment paid already answers paid to it,
     * whatever its gateway can say now of what it named (heardAfter()). Support's word is said in the log, and names them
     * on the settlement it brings, when the gateway says it is what was paid. `$there`: whether the customer reads this
     * answer — not when the gateway's own server brought the word: a hold it makes is told to them then (hold()).
     *
     * @param array<string, mixed> $word
     * @throws GatewayUnavailableException `held`: the payment is support's — or the gateway could not be asked, `lost`
     *                                     when the word was not kept either
     */
    public function heardReturn(Payment $payment, array $word, ?string $by = null, bool $there = true): OnlineState
    {
        if ($by !== null) {
            $this->logger->info('Online payment {id}: {by} of support gave {word} to ask its gateway with', ['id' => $payment->id, 'by' => $by, 'word' => json_encode($word)]);
        }
        $settled = false;
        $dropped = null;
        $kept = $this->inTurn($payment, function () use ($payment, $word, &$settled, &$dropped): bool {
            if ($payment->status->isSettled()) {
                $settled = true;
                $this->heardAfter($payment, $word, returned: true);

                return true;
            }

            return $this->keep($payment, $word, returned: true, dropped: $dropped);
        });
        if ($settled) {
            return OnlineState::Paid;
        }
        $typed = $by === null ? null : $word;

        return $this->answering($there && $by === null, fn(): OnlineState => match (true) {
            !$kept => $this->checkBeside($payment, $word, $by, $typed, kept: false),
            $dropped !== null => $this->checkBeside($payment, $dropped, $by, $typed, kept: true),
            default => $this->told($payment, $this->ask($payment, $by, typed: $typed))[0],
        });
    }

    /**
     * What a customer's return named, kept on the payment without asking its gateway (heardReturn()'s keeping, while its
     * asks are throttled: Controllers\CallbackController): the shop's next ask has it, for NAMED_HOURS as heardReturn()'s.
     * Nothing on a payment settled or held. One past RETURNS_MOST takes the oldest one's place, which is not asked about
     * again — said in the log and to the report group with what it named, for support to look for (and give by hand, «ثبت
     * شماره تراکنش»: unaskedReturn()). Whether it was kept (or there was nothing to keep it on): false when other calls
     * kept theirs each time — said alike; nothing will ask about it.
     *
     * @param array<string, mixed> $word
     */
    public function keepReturn(Payment $payment, array $word): bool
    {
        return $this->inTurn($payment, function () use ($payment, $word): bool {
            if ($payment->status->isSettled()) {
                return true;
            }
            $dropped = null;
            if (!$this->keep($payment, $word, true, asking: false, dropped: $dropped)) {
                $this->logger->warning('Online payment {id}\'s return named {word} while its asks were throttled, and it was not kept (other calls kept theirs each time): it is not asked about', ['id' => $payment->id, 'word' => json_encode($word)]);
                $this->unaskedReturn($payment, $word, 'the customer\'s return named it while its asks were throttled, and it was not kept: other calls kept theirs each time');

                return false;
            }
            if ($dropped !== null) {
                $this->logger->warning('Online payment {id}\'s return named {word} while its asks were throttled: kept in place of the oldest of the {most} its returns keep, {dropped}, which is not asked about again', ['id' => $payment->id, 'word' => json_encode($word), 'most' => self::RETURNS_MOST, 'dropped' => json_encode($dropped)]);
                $this->unaskedReturn($payment, $dropped, sprintf('kept on it, then dropped for the customer\'s newer return while its asks were throttled: the newest %d are kept', self::RETURNS_MOST));
            }

            return true;
        });
    }

    /**
     * Gives up on an unpaid payment whose page closed long ago, as the shop's asks of it end (Tasks\OnlinePaymentsTask):
     * a pending one is failed, the customer free to pay again. Should the gateway take money on it after all, its callback
     * still settles it (check()). One its gateway's signed webhooks, or its customer's returns, named things of its own on
     * (hear() with `$each`, heardReturn()) is asked about once more (check(): settled, the customer is told): one the
     * gateway cannot say what came of stays as it is, to be asked again — a moment's outage is no hold —, and is held for
     * support once its page closed `$reviewHours` ago — not while a word named since is still followed (stillFollowed()) —,
     * never closed as if nothing came. (One whose gateway had nothing to ask with was closed by the task's ask before
     * this, as never asked: OnlineVerdict::$unasked.) One opened under another credential than its method has now (Contracts\CredentialBound: Zibal's merchant code, BitPay.ir's key, others')
     * was never asked with the one its gateway knows it by, whatever its status: held for support (holdMoved()) — pending
     * with nothing named on it, or failed or cancelled (its order paid on a new page meanwhile) once an ask found its
     * gateway would not be asked while its asks ran (foundMoved()) —, never closed nor left as unpaid; the old credential
     * put back before this settles it. A failed or cancelled one is left as it is otherwise — and one its gateway closed
     * knowing nothing was paid always (closedKnownUnpaid()). `$unanswered`: why its gateway could not say what came of it
     * as it was asked last, just now; null when it did — unanswered, it is closed as that (closeUnanswered()), never as
     * unpaid. Whether this call closed it.
     */
    public function close(Payment $payment, int $reviewHours, ?string $unanswered = null): bool
    {
        if ($payment->status !== PaymentStatus::Pending) {
            if (self::foundMoved($payment)) {
                $this->holdMoved($payment);
            }

            return false;
        }
        if (self::heardEach($payment) === [] && $this->gateways->credentialMoved($payment)) {
            $this->holdMoved($payment);

            return false;
        }
        if (self::heardEach($payment) !== []) {
            // What was heard on it came from its customer's returns, for a gateway that asks with those.
            $returns = $this->namedByReturns($payment);
            try {
                $this->check($payment);
            } catch (GatewayUnavailableException $e) {
                // Counted, as the late hours are, from where its gateway's verify window ends (ASK_UNTIL).
                $closed = OnlinePaymentsTask::askedUntil($payment);
                if (!$e->held && ($closed === null || $closed->copy()->addHours($reviewHours)->isPast()) && !self::stillFollowed($payment)) {
                    $this->inTurn($payment, function () use ($payment, $e, $returns): void {
                        if (!$payment->status->isSettled() && !self::isHeld($payment)) {
                            $this->hold($payment, sprintf('the gateway could not say what came of what %s named on payment #%d by the time the shop gives up on it: %s', $returns ? 'the customer\'s returns' : 'its signed webhooks', $payment->id, $e->detail), null, $returns ? PaymentService::NOTE_UNFOLLOWED_RETURNS : PaymentService::NOTE_UNFOLLOWED, money: false);
                        }
                    });
                }

                return false;
            }
            $payment->refresh();
            if ($payment->status !== PaymentStatus::Pending || self::isHeld($payment) || self::hasMoneyIn($payment)) {
                return false;
            }
            $unanswered = null;
        }

        return $unanswered === null ? $this->payments->closeOnline($payment) : $this->closeUnanswered($payment, $unanswered);
    }

    /**
     * Ends the asks a word named on the payment brought (NAMED_UNTIL), once the shop's other asks are over (Tasks\
     * OnlinePaymentsTask, which asked just now) and its gateway answered since the word was named — whatever it said: "no
     * such transaction" is an answer —, or their moment passed; one its payer named on a blockchain is asked about to that
     * moment all the same (NAMED_HOURS). Answered, nothing more happens, and a word mistyped blocks no order (one still
     * pending is close()'s to end). Never answered by then, the payment is held for support as named and never followed up,
     * no word that money came — pending too, but for what a signed webhook named, which close() holds at the end of the
     * review hours. One with money in is holdUnsettled()'s. `$unanswered`: why the last ask got no answer; null when it did.
     */
    public function endNamed(Payment $payment, ?string $unanswered): void
    {
        $this->inTurn($payment, function () use ($payment, $unanswered): void {
            $until = self::namedUntil($payment);
            if ($until === null || self::isHeld($payment) || self::hasMoneyIn($payment) || !$payment->status->awaitsGateway()) {
                return;
            }
            $answered = $unanswered === null || ($payment->invoice[self::NAMED_ANSWERED] ?? false) === true;
            if ($until > now()->getTimestamp() && (!$answered || $this->gateways->namedByPayer($payment->method->driver))) {
                return;
            }
            if ($answered) {
                self::write($payment, [self::NAMED_UNTIL => null, self::NAMED_ANSWERED => null]);

                return;
            }
            $returns = $this->namedByReturns($payment);
            if (!$returns && $payment->status === PaymentStatus::Pending) {
                return;
            }
            $this->hold(
                $payment,
                sprintf('the gateway never answered about what was named on payment #%d, in the %d hours since: %s', $payment->id, self::NAMED_HOURS, $unanswered),
                null,
                $returns ? PaymentService::NOTE_UNFOLLOWED_RETURNS : PaymentService::NOTE_UNFOLLOWED,
                money: false,
                // Named under a credential its method no longer has: the report says whose panel to look in.
                marks: !self::foundMoved($payment) && $this->gateways->credentialMoved($payment) ? [self::MOVED => true] : [],
            );
        });
    }

    /**
     * Closes a pending payment whose gateway could not say, to the end, what came of it: failed, the customer free to pay
     * again, with a note that says so (PaymentService::NOTE_UNANSWERED: no word that nothing was paid), and the report
     * group told once, in one transaction — its money may be at the gateway, and nothing asks about it by itself any more;
     * support's «استعلام از درگاه» still settles it. UNANSWERED_MOST a method in REPORTS_WINDOW are reported.
     */
    private function closeUnanswered(Payment $payment, string $detail): bool
    {
        $closed = $this->db->transaction(function () use ($payment, $detail): bool {
            $closed = $this->payments->closeOnline($payment, PaymentService::NOTE_UNANSWERED);
            if ($closed && $this->mayReport('online-unanswered|' . $payment->payment_method_id, self::UNANSWERED_MOST)) {
                $this->reports->unansweredPayment($payment, $payment->reference ?? $this->invoices->orderId($payment), $detail);
            }

            return $closed;
        });
        if ($closed) {
            $this->logger->error('Online payment {id} is given up on with its gateway not saying what came of it: {detail}', ['id' => $payment->id, 'detail' => $detail]);
        }

        return $closed;
    }

    /**
     * Leaves to support, in its turn, an unpaid payment opened under another credential than its method has now (close()):
     * as never confirmed (UnverifiedHold::Unknown), reported — marked MOVED, so the report says so —, with no word to its
     * customer for a failed or cancelled one: most never paid the old page, and the report lets support look in the old
     * credential's panel and write to them. Never one support cancelled («لغو پرداخت»: their word stands), one its gateway
     * closed knowing nothing was paid (closedKnownUnpaid()), nor one whose old credential is back.
     */
    private function holdMoved(Payment $payment): void
    {
        $this->inTurn($payment, function () use ($payment): void {
            if (!$payment->status->awaitsGateway() || $payment->reviewer !== null
                || self::isHeld($payment) || self::closedKnownUnpaid($payment) || !$this->gateways->credentialMoved($payment)) {
                return;
            }
            $this->hold(
                $payment,
                sprintf('payment #%d was opened under another credential than its method has now, and its gateway was never asked about it with the one it was opened under by the time the shop gives up on it', $payment->id),
                null,
                UnverifiedHold::Unknown->note(),
                money: false,
                marks: self::foundMoved($payment) ? [] : [self::MOVED => true],
            );
        });
    }

    /**
     * Leaves to support a payment its gateway kept money on, unsettled, `$hours` after its page closed — or after its
     * gateway's window to verify it (ask_until), when that ends later (Tasks\OnlinePaymentsTask::askedUntil()): the shop's
     * own asking stops there.
     */
    public function holdUnsettled(Payment $payment, int $hours): void
    {
        $this->inTurn($payment, function () use ($payment, $hours): void {
            if (!$payment->status->isSettled()) {
                $this->hold($payment, sprintf('the gateway kept money on payment #%d unsettled for %d hours after its page closed (or its gateway\'s window to verify it ended, when later)', $payment->id, $hours), null, PaymentService::NOTE_UNSETTLED);
            }
        });
    }

    /**
     * Whether the order was paid on one of its pages of `$method` the checkout would not show again — its page closing
     * within PaymentService::LINK_SPARE_MINUTES, or closed, or one that opens once its customer was led on to (`led`,
     * Contracts\SingleUsePage), replaced by a later one already (PaymentService::NOTE_REPLACED) while the shop still asks
     * about it (stillAsked()) —: each is asked about before another is opened (a bank's text may reach the gateway minutes
     * after the transfer; a customer may tap «پرداخت» again after paying); what settling the one the gateway says
     * was paid came to, null for none. Settled: the checkout answers with the order as it stands — the customer's word on
     * it —, so no notice is sent; credited — its order closed in that same moment —: the customer is told the money went
     * to the wallet; decided by another call a moment earlier: that call told them. A gateway that cannot say is asked
     * again later (Tasks\OnlinePaymentsTask); the checkout goes on meanwhile — asking about no other page once its gateway
     * is out of reach, since its customer waits. One whose answer holds it for support stops the checkout.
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
            ->whereNotNull('link')
            ->where(static fn(Builder $gone) => $gone
                ->where(static fn(Builder $open) => $open
                    ->where('status', PaymentStatus::Pending->value)
                    ->where(static fn(Builder $page) => $page
                        ->where('link_expires_at', '<=', now()->addMinutes(PaymentService::LINK_SPARE_MINUTES))
                        ->orWhereNotNull('invoice->led')))
                ->orWhere(static fn(Builder $replaced) => $replaced
                    ->where('status', PaymentStatus::Failed->value)
                    ->where('note', PaymentService::NOTE_REPLACED)))
            ->with('method')
            ->get()
            ->filter(fn(Payment $payment): bool => $payment->status === PaymentStatus::Pending || $this->stillAsked($payment));
        foreach ($closing as $payment) {
            try {
                [, $settlement] = $this->answering(true, fn(): array => $this->ask($payment, null));
            } catch (GatewayUnavailableException $e) {
                if ($e->held) {
                    throw new PaymentHeldException($payment);
                }
                $this->logger->warning('Online payment {id} could not be asked about before another page was opened: {detail}', ['id' => $payment->id, 'detail' => $e->detail]);
                if ($e->outOfReach()) {
                    break;
                }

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
     * check() with a return's word asked about beside those kept (heardReturn()) — its gateway's check() reading it as one
     * of them, this once —: the word just named, which could not be kept (`$kept` false), or the oldest kept, dropped for
     * it (`$kept` true). Paid by it, the payment is settled as by any; not paid, it is gone. One the gateway cannot be
     * asked about now is lost, said in the log and to the report group with what it named (unaskedReturn()) — `lost` on
     * the exception when it was the word just named (`$typed`: support's, as askNow() reads it).
     *
     * @param array<array-key, mixed> $word
     * @param array<string, mixed>|null $typed
     * @throws GatewayUnavailableException
     */
    private function checkBeside(Payment $payment, array $word, ?string $by, ?array $typed, bool $kept): OnlineState
    {
        try {
            return $this->told($payment, $this->ask($payment, $by, $word, $typed, oldest: $kept))[0];
        } catch (GatewayUnavailableException $e) {
            if ($e->held) {
                throw $e;
            }
            $what = $kept ? 'was dropped for a newer one' : 'was not kept';
            $this->logger->warning('Online payment {id}\'s return named {word}, which {what}, and its gateway could not be asked about it: it is not asked again — {detail}', ['id' => $payment->id, 'word' => json_encode($word), 'what' => $what, 'detail' => $e->detail]);
            $this->unaskedReturn($payment, $word, ($kept ? 'kept on it, then dropped for a newer one' : ($typed === null ? 'the customer\'s return named it, and it was not kept' : 'support gave it, and it was not kept')) . ", and its gateway could not be asked about it: {$e->detail}");

            throw $kept ? $e : new GatewayUnavailableException($e->detail, $e, refusal: $e->refusal, lost: true);
        }
    }

    /**
     * The customer told what settling an ask's payment came to (check()): what the gateway said, and whether it was asked.
     *
     * @param array{OnlineState, OnlineSettlement|null, bool} $asked ask()'s
     * @return array{OnlineState, bool}
     */
    private function told(Payment $payment, array $asked): array
    {
        [$state, $settlement, $unasked] = $asked;
        match ($settlement) {
            OnlineSettlement::Settled => $this->notifier->paymentSettled($payment),
            OnlineSettlement::Credited => $this->notifier->paymentCredited($payment),
            OnlineSettlement::Decided, null => null,
        };

        return [$state, !$unasked];
    }

    /**
     * check() but telling nobody: the gateway's word, what settling it came to when it was paid (Decided for one paid
     * before it was asked), and whether the gateway had nothing to ask with (OnlineVerdict::$unasked). `$besides`: a
     * return's word read by the gateway beside those kept (checkBeside()) — before them when it is the `$oldest` dropped
     * for a newer one, after them otherwise; `$typed`: the word support gave (askNow()).
     *
     * @param array<array-key, mixed>|null $besides
     * @param array<string, mixed>|null $typed
     * @return array{OnlineState, OnlineSettlement|null, bool}
     * @throws GatewayUnavailableException
     */
    private function ask(Payment $payment, ?string $by, ?array $besides = null, ?array $typed = null, bool $oldest = false): array
    {
        return $this->inTurn($payment, fn(): array => $this->askNow($payment, $by, $besides, $typed, $oldest));
    }

    /**
     * ask(), its turn taken and the payment read afresh: paid or refunded is paid without asking; never opened on its
     * gateway, or held and since cancelled by support, is closed; held and not decided by support (awaitsDecision()) is
     * support's — the customer who asks is told so. One the gateway closes after saying money came in on it is closed,
     * then held (hold()). One whose driver is no longer installed cannot be asked: pending, it is held; else closed. One
     * opened in its gateway's test mode while its method is live now is closed unasked, whatever its gateway — no money
     * moved on it, and a test service's "paid" would deliver it for nothing (PaymentService::NOTE_OPENED_IN_TEST). One
     * closed by a gateway that had nothing to ask with is noted so (PaymentService::NOTE_UNASKED) — and noted closed as
     * asked (NOTE_LINK_CLOSED) once its gateway is asked after all. Paid on the word support gave (`$typed`, its first
     * field the id its gateway names what was paid by), the settlement names them (`$by`). One its gateway would not be
     * asked about since its method has another credential than the one it was opened under is marked so (MOVED), while
     * the shop's asks of it run — never one closed knowing nothing was paid (closedKnownUnpaid()) —; the mark goes once
     * its gateway answers under the credential it was opened with, a hold included (unmarkMoved()). Failed or cancelled
     * already under a note of its own, closed by its gateway's answer: marked so (CLOSED_UNPAID).
     *
     * @param array<array-key, mixed>|null $besides
     * @param array<string, mixed>|null $typed
     * @return array{OnlineState, OnlineSettlement|null, bool}
     * @throws GatewayUnavailableException `held` when this answer held it, or it is held and support has not decided it
     */
    private function askNow(Payment $payment, ?string $by, ?array $besides = null, ?array $typed = null, bool $oldest = false): array
    {
        if ($payment->status->isSettled()) {
            return [OnlineState::Paid, OnlineSettlement::Decided, false];
        }
        if ($payment->link === null || (self::isHeld($payment) && !self::awaitsDecision($payment))) {
            return [OnlineState::Closed, null, false];
        }
        if (self::isHeld($payment)) {
            throw new GatewayUnavailableException('Held for support: ' . $payment->invoice['held'], held: true);
        }
        if ($this->gateways->find($payment->method->driver) === null) {
            // Its gateway's driver taken out of the shop since (a gateway gone): nothing can ask it now. A closed one
            // stays closed; a pending one is support's, who look at the gateway itself — no word of money to the customer.
            if ($payment->status !== PaymentStatus::Pending) {
                return [OnlineState::Closed, null, false];
            }
            $detail = sprintf('payment #%d\'s gateway (%s) is no longer installed in this shop, so it cannot be asked what came of it', $payment->id, $payment->method->driver);
            $this->hold($payment, $detail, $by, PaymentService::NOTE_GATEWAY_GONE, money: false);

            throw new GatewayUnavailableException($detail, held: true);
        }
        $gateway = $this->gateways->forPayment($payment);
        if (!$gateway instanceof OnlineGateway) {
            throw new \LogicException("Payment #{$payment->id} was not made on an online gateway.");
        }
        // Opened in its gateway's test mode, its method live now: closed, never asked.
        if (GatewayRegistry::openedInTest($payment) === true && !$this->gateways->inTestMode($payment->method)) {
            self::looked($payment);
            $this->payments->closeOnline($payment, PaymentService::NOTE_OPENED_IN_TEST);

            return [OnlineState::Closed, null, false];
        }

        try {
            $verdict = $gateway->check($besides === null ? $payment : self::beside($payment, $besides, $oldest));
        } catch (GatewayUnavailableException $e) {
            // Answered under the credential it was opened with: a hold of it is no old credential's.
            if (($e->held || $e->moneyIn) && self::foundMoved($payment)) {
                self::unmarkMoved($payment);
            }
            if ($e->held) {
                // One the shop never verified says so, never that the gateway confirmed it (NOTE_HELD).
                $this->hold($payment, $e->detail, $by, $e->unverified?->note() ?? PaymentService::NOTE_HELD, $e->unverified?->money() ?? true, seen: $e->seen);
            } elseif ($e->moneyIn) {
                $this->markMoneyIn($payment, short: null);
            } elseif (!self::foundMoved($payment) && !self::closedKnownUnpaid($payment) && $this->stillAsked($payment) && $this->gateways->credentialMoved($payment)) {
                // Not asked under its method's other credential while its asks run: marked, so the shop holds it when they end.
                self::mark($payment, [self::MOVED => true]);
            }

            throw $e;
        } finally {
            self::looked($payment);
        }
        // Answered under the credential it was opened with: nothing to hold it for.
        if (!$verdict->unasked && self::foundMoved($payment)) {
            self::unmarkMoved($payment);
        }
        // An answer about what was named on it, whatever it says (endNamed()).
        if (!$verdict->unasked && self::namedUntil($payment) !== null && !isset($payment->invoice[self::NAMED_ANSWERED])) {
            self::write($payment, [self::NAMED_ANSWERED => true]);
        }

        if ($verdict->state === OnlineState::Paid) {
            $named = $typed === null ? null : $typed[array_key_first($typed)] ?? null;
            $reviewer = (is_string($named) || is_int($named)) && $verdict->reference === (string) $named ? $by : null;
            if ($verdict->besides !== null) {
                // Before the settlement, which delivers the order too: cut short there, the log alone has it.
                $this->logger->warning('Online payment {id} is being settled, with more money on it than what pays it: {detail}', ['id' => $payment->id, 'detail' => $verdict->besides]);
            }
            $settlement = $this->payments->settleOnline($payment, $verdict->reference, $reviewer);
            // More money on it than what paid it, told by the call that settled it.
            if ($verdict->besides !== null && $settlement !== OnlineSettlement::Decided) {
                $this->paidBesides($payment, $verdict->besides);
            }

            return [OnlineState::Paid, $settlement, false];
        }
        if ($verdict->state === OnlineState::Closed) {
            if (!$this->payments->closeOnline($payment, $verdict->unasked ? PaymentService::NOTE_UNASKED : PaymentService::NOTE_LINK_CLOSED) && !$verdict->unasked) {
                $this->payments->askedAfterAll($payment);
                // Failed or cancelled already under another note (its order paid another way, say): its gateway's word kept.
                if (!self::closedKnownUnpaid($payment)) {
                    self::write($payment, [self::CLOSED_UNPAID => true]);
                }
            }
            // Money it once said came in on it, closed with nothing settled: support looks at the gateway at once.
            if (self::hasMoneyIn($payment)) {
                $detail = sprintf('the gateway closed payment #%d after saying money had come in on it', $payment->id);
                $this->hold($payment, $detail, $by, PaymentService::NOTE_CLOSED_WITH_MONEY);

                throw new GatewayUnavailableException($detail, held: true);
            }
        } elseif ($verdict->moneyIn) {
            $this->markMoneyIn($payment, $verdict->short);
        }

        return [$verdict->state, null, $verdict->unasked];
    }

    /**
     * Marks a payment its gateway said money came in on, not settled yet (hasMoneyIn()): once, said in the log — and
     * whether that is final and short of it (cameShort()), as this answer has it: the whole sum may be on its way since.
     * `$short` null: an ask that failed, which is no news of it — what the last answer said of it stays.
     */
    private function markMoneyIn(Payment $payment, ?bool $short): void
    {
        if (!self::hasMoneyIn($payment) && self::mark($payment, ['money_in' => true])) {
            $this->logger->info('Online payment {id} has money in at its gateway, not settled yet', ['id' => $payment->id]);
        }
        if ($short !== null && self::hasMoneyIn($payment) && self::cameShort($payment) !== $short) {
            self::write($payment, [self::SHORT => $short ? true : null]);
        }
    }

    /**
     * Leaves a payment to support — its gateway answered what does not fit it (another order, a smaller amount, an
     * underpayment its customer accepted — confirmed, or never verified: Enums\UnverifiedHold), kept money on it
     * unsettled too long, or closed it after saying money had come in on it; what its signed webhooks or its customer's
     * returns named on it could not be followed up; or its gateway's driver is no longer installed: never settled by the
     * shop's own asking from then on — the gateway would only say "verified before" —, its note (`$note`) saying so on
     * the payments screen, the log what the gateway said, and the report group told once (ShopReports::heldPayment(), with
     * the transfer it is held for, `$seen`, kept on it too: heldTransfers()), in one transaction; its customer is told once
     * too (tellHeld()). `$money`: whether the gateway said money came that may be the shop's — not of what was named and
     * never answered about, too many things named, a driver gone, an old credential's payment, UnverifiedHold::MoneyBack
     * and Unclaimed. `$marks`: more of the shop's marks written with the hold. One support had cancelled before it waits for their word anew
     * (HELD_ANEW): told by the row as this hold locked it, so a cancel at the same moment comes before it, or after and
     * is their word on it.
     *
     * @param array<string, mixed> $marks
     */
    private function hold(Payment $payment, string $detail, ?string $by, string $note = PaymentService::NOTE_HELD, bool $money = true, array $marks = [], ?SeenTransfer $seen = null): void
    {
        if ($seen !== null) {
            $marks[self::HELD_TRANSFERS] = [self::transfer($seen)];
        }
        $held = $this->db->transaction(function () use ($payment, $detail, $by, $note, $marks, $seen): bool {
            if (!self::mark($payment, ['held' => $detail] + $marks, ['note' => $note])) {
                return false;
            }
            self::lock($payment);
            if ($payment->status === PaymentStatus::Cancelled && $payment->reviewer !== null) {
                self::write($payment, [self::HELD_ANEW => true]);
            }
            $this->reports->heldPayment($payment, $payment->reference ?? $this->invoices->orderId($payment), $detail, $by, $seen);

            return true;
        });
        if ($held) {
            $this->logger->error('Online payment {id} is held for support: {detail}', ['id' => $payment->id, 'detail' => $detail]);
            $this->tellHeld($payment, $money);
        }
    }

    /** @return array{transaction: string, amount: string, currency: string, at: int, held_first: int|null} As heldTransfers() keeps it */
    private static function transfer(SeenTransfer $seen): array
    {
        return ['transaction' => $seen->transaction, 'amount' => $seen->amount, 'currency' => $seen->coin->value, 'at' => $seen->at->getTimestamp(), 'held_first' => $seen->heldFirst];
    }

    /**
     * Tells a held payment's customer that support has it (CustomerNotifier::paymentHeld(): that their money reached the
     * shop only when it did, `$money`), once, unless they read it in the answer they are waiting for (answering()): one
     * whose order still waits is paid no other way meanwhile, and one who gave a transaction was told the shop looks for
     * it. Of an order closed before that with nothing of theirs named on it, only when money came. Never of a failed or
     * cancelled payment held for its old credential alone (holdMoved()): most never paid that page.
     */
    private function tellHeld(Payment $payment, bool $money): void
    {
        $told = match (true) {
            $this->answering, !self::awaitsDecision($payment) => false,
            self::foundMoved($payment) && $payment->status !== PaymentStatus::Pending => false,
            self::awaitsSupport($payment) => true,
            default => $money || (self::namedUntil($payment) !== null && $this->namedByReturns($payment)),
        };
        if ($told) {
            $this->notifier->paymentHeld($payment, $money, $this->gateways->namedByPayer($payment->method->driver));
        }
    }

    /**
     * Runs `$step` as the answer to the payment's customer, who asked and reads what came of it (`$customer`) — or as
     * support's ask, which its customer hears nothing of: hold().
     *
     * @template T
     * @param \Closure(): T $step
     * @return T
     */
    private function answering(bool $customer, \Closure $step): mixed
    {
        $was = $this->answering;
        $this->answering = $customer;
        try {
            return $step();
        } finally {
            $this->answering = $was;
        }
    }

    /**
     * Keeps a word about one of several things of the gateway's own (hear() with `$each`) beside those heard, as their
     * list, in its turn: not again when one heard of the same thing (its first field) says all it says — sent again —,
     * beside it when it says more (a mark a later webhook added), so the list only grows and a write over it is known
     * to be over the list read (mark()'s `$grown`). A new thing past HEARD_MOST holds the payment for support, since it
     * may be the one paid; a return's (`$returned`) past RETURNS_MOST words — each counted, of the same thing or not:
     * anyone may write what it says beside the thing's id (PayStar's card) — takes the place of the oldest, given back in
     * `$dropped` for the caller to ask about once more (heardReturn()) — the count of those dropped (DROPPED) grown by
     * one, so a list another call wrote over at the same moment is never written over unseen —, its count read here, in
     * the payment's turn. A word starts NAMED_HOURS anew, one kept before too: its customer is told each time that the
     * shop looks for it, and a webhook sent again may have more to tell than the first. Nothing is kept on a payment held
     * for support; one paid meanwhile hears it after (heardAfter(); not while `$asking` is throttled — a return's word to
     * a paid payment is nothing to keep). A word another call kept meanwhile — the turn not had, its lock's folder not
     * writable — is read afresh and this one kept beside it, TRIES times at most: false when it still was not kept, said
     * in the log.
     *
     * @param array<string, mixed> $word
     * @param array<array-key, mixed>|null $dropped
     */
    private function keep(Payment $payment, array $word, bool $returned = false, bool $asking = true, ?array &$dropped = null): bool
    {
        $field = (string) array_key_first($word);
        for ($try = 0; $try < self::TRIES; $try++) {
            $dropped = null;
            // As read now (mark() read it again when it refused): held, it is support's — nothing more kept on it —; paid
            // meanwhile, the word is one after it was paid.
            if (self::isHeld($payment)) {
                return true;
            }
            if ($payment->status->isSettled()) {
                return !$asking || $this->heardAfter($payment, $word, $returned) || $returned;
            }
            $heard = $payment->invoice['heard'] ?? null;
            $heard = is_array($heard) && array_is_list($heard) ? $heard : [];
            $things = [];
            foreach ($heard as $kept) {
                $thing = is_array($kept) ? ($kept[$field] ?? null) : null;
                if ($thing === $word[$field] && array_diff_key($word, $kept) === [] && array_filter($word, static fn(mixed $value, int|string $key): bool => $kept[$key] !== $value, ARRAY_FILTER_USE_BOTH) === []) {
                    self::write($payment, self::stamp());

                    return true;
                }
                $things[(string) json_encode($thing)] = true;
            }
            $marks = ['heard' => [...$heard, $word]] + self::stamp();
            if (!$returned && !isset($things[(string) json_encode($word[$field])]) && count($things) >= self::HEARD_MOST) {
                $this->hold($payment, sprintf('the gateway\'s signed webhooks named more than %d of its own payments for payment #%d (its reference there %s): one past them may be the one paid — support decides', self::HEARD_MOST, $payment->id, $payment->reference ?? '-'), null, PaymentService::NOTE_UNFOLLOWED, money: false);

                return true;
            }
            if ($returned && count($heard) >= self::RETURNS_MOST) {
                $dropped = is_array($heard[0]) ? $heard[0] : null;
                $marks = ['heard' => [...array_slice($heard, 1), $word], self::DROPPED => self::droppedOf($payment) + 1] + $marks;
            }
            if (self::mark($payment, $marks, grown: ['heard' => count($heard)])) {
                return true;
            }
        }
        $dropped = null;
        $this->logger->error($returned
            ? 'Online payment {id}\'s return was not kept: other calls kept theirs each of {tries} times'
            : 'Online payment {id}\'s signed webhook was not kept: other calls kept theirs each of {tries} times; the gateway is answered 503, to send it again', ['id' => $payment->id, 'tries' => self::TRIES]);

        return false;
    }

    /**
     * A word about one of several things of the gateway's own on a payment settled already — a signed webhook's (hear()
     * with `$each`), or a return's (`$returned`, heardReturn()) —, in its turn: the thing that settled it (its reference)
     * heard again is nothing; another is asked about at the gateway by itself — paid, or held, it is told to the report
     * group and the log (paidBesides()), unless what the gateway says was paid is what settled it (PayStar and PayPing
     * answer for the payment, whatever the word named); money in on it is said in the log, its last word (paid, held) to
     * come —, never settled nor held, the customer told nothing. False when the gateway could not be asked, said in the
     * log with what was named: a webhook is to be sent again, nothing else asking about it. Null for no word at all: money
     * its gateway found by itself (moneyCame()), asked about as the payment stands, with nothing named on it.
     *
     * A signed webhook's on a held payment support has decided comes here too: nothing settled it, so its own reference
     * is no old news — what it was held for is, and money handed back is none to look for —, and what support decided
     * stays as they left it.
     *
     * @param array<string, mixed>|null $word
     */
    private function heardAfter(Payment $payment, ?array $word, bool $returned = false): bool
    {
        $thing = $word === null ? null : reset($word);
        $source = match (true) {
            $word === null => 'its network',
            $returned => 'a customer\'s return',
            default => 'its signed webhook',
        };
        $settled = $payment->status->isSettled();
        $gateway = $this->gateways->forPayment($payment);
        if (($settled && (is_string($thing) || is_int($thing)) && (string) $thing === $payment->reference) || !$gateway instanceof OnlineGateway) {
            return true;
        }
        $alone = clone $payment;
        $alone->setAttribute('invoice', ['heard' => $word === null ? [] : [$word]] + ($payment->invoice ?? []));
        try {
            $verdict = $gateway->check($alone);
        } catch (GatewayUnavailableException $e) {
            if (!$e->held) {
                $this->logger->warning('Online payment {id} was {ended}; what {source} named after could not be asked about ({thing}): {detail}', ['id' => $payment->id, 'ended' => self::ended($payment), 'source' => $source, 'thing' => json_encode($thing), 'detail' => $e->detail]);

                return false;
            }
            if ($settled || ($e->unverified !== UnverifiedHold::MoneyBack && $e->detail !== ($payment->invoice['held'] ?? null))) {
                $this->paidBesides($payment, $e->detail, $e->seen, $e->seen?->transaction);
            }

            return true;
        }
        if ($verdict->state === OnlineState::Paid) {
            if ($settled && $verdict->reference !== null && $verdict->reference === $payment->reference) {
                return true;
            }
            $this->paidBesides($payment, sprintf($settled
                ? 'the gateway says %1$s, which %2$s named after payment #%3$d was paid by %4$s, was paid in full too'
                : 'the gateway says %1$s, which %2$s named after support had cancelled payment #%3$d, was paid in full', $verdict->reference ?? json_encode($thing), $source, $payment->id, $payment->reference ?? '-'), transaction: $verdict->reference);
        } elseif ($verdict->moneyIn) {
            $this->logger->warning('Online payment {id} was {ended}; its gateway has money in on {thing} as well, not settled yet', ['id' => $payment->id, 'ended' => self::ended($payment), 'thing' => json_encode($thing)]);
        }

        return true;
    }

    /** How a payment ended that its gateway still speaks of (heardAfter()), in the log's words. */
    private static function ended(Payment $payment): string
    {
        return $payment->status->isSettled() ? 'paid' : 'held, then cancelled by support';
    }

    /**
     * Tells the report group and the log of money the gateway has on a payment settled already, besides what paid it, or
     * on a held one support has decided (`$detail`, its word; `$seen`, the transfer, of one held for it): never settled by
     * the shop, the customer told nothing — support's to give, if theirs. The same news once, however often its word is
     * sent again: a transfer made straight on a blockchain is itself (`$transaction`, its id; null for what came beside it
     * as it was settled), a gateway's own payment what is said of it, which may be another thing later. Transfers of less
     * than the sum (isSmall()) SMALL_MOST times in all, the log alone past them. What was told is kept on the payment with
     * the report, in one transaction, in its turn.
     */
    private function paidBesides(Payment $payment, string $detail, ?SeenTransfer $seen = null, ?string $transaction = null): void
    {
        $news = $transaction !== null && $this->gateways->namedByPayer($payment->method->driver) ? $transaction : hash('xxh128', $detail);
        $told = $payment->invoice[self::TOLD_BESIDES] ?? null;
        $told = is_array($told) ? array_values($told) : [];
        if (in_array($news, $told, true)) {
            return;
        }
        $this->logger->error('Online payment {id} was {ended}, and its gateway has more money on it: {detail}', ['id' => $payment->id, 'ended' => self::ended($payment), 'detail' => $detail]);
        $isSmall = $seen !== null && self::isSmall($payment, $seen);
        $small = self::smallTold($payment) + ($isSmall ? 1 : 0);
        if ($isSmall && $small > self::SMALL_MOST) {
            return;
        }
        $this->db->transaction(function () use ($payment, $detail, $seen, $news, $told, $isSmall, $small): void {
            self::write($payment, [self::TOLD_BESIDES => [...$told, $news]] + ($isSmall ? [self::TOLD_SMALL => $small] : []));
            $this->reports->paidBesides($payment, $payment->reference ?? $this->invoices->orderId($payment), $detail, $seen, last: $isSmall && $small === self::SMALL_MOST);
        });
    }

    /** Whether a transfer is less than the payment asked: what anybody may send any number of. */
    private static function isSmall(Payment $payment, SeenTransfer $seen): bool
    {
        $asked = (string) $payment->currency_amount;

        return !is_numeric($asked) || bccomp($seen->amount, $asked, self::COIN_SCALE) < 0;
    }

    /** How many small transfers support was told of on the payment (TOLD_SMALL). */
    private static function smallTold(Payment $payment): int
    {
        $small = $payment->invoice[self::TOLD_SMALL] ?? 0;

        return is_int($small) ? $small : 0;
    }

    /**
     * Tells the report group of what a return named (`$word`) that nothing will ask the payment's gateway about again —
     * `$detail` says why, in the log's words —, for support to look for in the gateway's panel and give by hand where its
     * gateway takes that (Contracts\NamingByHand, «ثبت شماره تراکنش»): REPORTS_MOST a payment in REPORTS_WINDOW — anyone
     * with the return's address may send words over and over —, the log alone past them.
     *
     * @param array<array-key, mixed> $word
     */
    private function unaskedReturn(Payment $payment, array $word, string $detail): void
    {
        if (!$this->mayReport('online-unasked-return|' . $payment->id, self::REPORTS_MOST)) {
            return;
        }
        $named = reset($word);
        $this->reports->unaskedReturn(
            $payment,
            $payment->reference ?? $this->invoices->orderId($payment),
            is_string($named) || is_int($named) ? (string) $named : (string) json_encode($word),
            $detail,
            $this->gateways->namedByHand($payment->method->driver),
        );
    }

    /** Whether the report group hears of one more of `$what`: `$most` in REPORTS_WINDOW — all of them, with nowhere to count. */
    private function mayReport(string $what, int $most): bool
    {
        try {
            return $this->limiter->attempt([[$what, $most, self::REPORTS_WINDOW]]) === 0;
        } catch (ThrottleUnavailableException) {
            return true;
        }
    }

    /**
     * The words heard on the payment about things of its gateway's own (hear() with `$each`, heardReturn()): its
     * invoice's `heard` when that is their list; none otherwise.
     *
     * @return list<mixed>
     */
    private static function heardEach(Payment $payment): array
    {
        $heard = $payment->invoice['heard'] ?? null;

        return is_array($heard) && array_is_list($heard) && $heard !== [] && is_array($heard[0]) ? $heard : [];
    }

    /** How many words its returns dropped for newer ones (DROPPED, keep()): none yet, 0. */
    private static function droppedOf(Payment $payment): int
    {
        $dropped = $payment->invoice[self::DROPPED] ?? null;

        return is_int($dropped) ? $dropped : 0;
    }

    /** Until when, a Unix time, the payment is asked about for what was named on it (NAMED_UNTIL); null for nothing named, or its end come. */
    private static function namedUntil(Payment $payment): ?int
    {
        $until = $payment->invoice[self::NAMED_UNTIL] ?? null;

        return is_int($until) ? $until : null;
    }

    /**
     * The marks a word just named writes: NAMED_HOURS from now, its gateway's answer about it still to come.
     *
     * @return array<string, int|null>
     */
    private static function stamp(): array
    {
        return [self::NAMED_UNTIL => now()->getTimestamp() + self::NAMED_HOURS * 3600, self::NAMED_ANSWERED => null];
    }

    /**
     * Notes that the shop looked at the payment now (`checked_at`: the task paces and orders its asks by it) — without its
     * updated_at: looking is no news of the payment, and an idle order's expiry reads that. The task notes it of one that
     * broke before its gateway was asked: never noted, it would come first in every run, and a few such fill them all.
     */
    public static function looked(Payment $payment): void
    {
        $payment->newQuery()->whereKey($payment->id)->toBase()->update(['checked_at' => $payment->freshTimestamp()]);
    }

    /**
     * The payment as its gateway's check() is to read it with `$word` heard beside the words kept (checkBeside()) — first,
     * when it is the `$oldest` dropped for a newer one (a gateway that tries the latest first, PayPing, tries it last), or
     * last: a copy, never saved.
     *
     * @param array<array-key, mixed> $word
     */
    private static function beside(Payment $payment, array $word, bool $oldest = false): Payment
    {
        $copy = clone $payment;
        $heard = self::heardEach($payment);
        $copy->setAttribute('invoice', ['heard' => $oldest ? [$word, ...$heard] : [...$heard, $word]] + ($payment->invoice ?? []));

        return $copy;
    }

    /**
     * Whether the payment stands closed knowing nothing was paid on it: its gateway said so under the credential it was
     * opened with, or it was opened in test mode (its note, PaymentService::CLOSED_KNOWN_UNPAID — or CLOSED_UNPAID for one
     * failed or cancelled under a note of its own before that answer) — whatever its status since. A credential changed
     * after that is no word on it: never marked MOVED nor held for it.
     */
    public static function closedKnownUnpaid(Payment $payment): bool
    {
        return in_array($payment->note, PaymentService::CLOSED_KNOWN_UNPAID, true) || ($payment->invoice[self::CLOSED_UNPAID] ?? false) === true;
    }

    /**
     * Takes the MOVED mark off a payment its gateway answered under the credential it was opened with: nothing to hold it
     * for.
     */
    private static function unmarkMoved(Payment $payment): void
    {
        self::write($payment, [self::MOVED => null]);
    }

    /**
     * Writes these of the shop's marks on the payment (null: taken off), in its turn — each key alone, the rest of its
     * invoice as another call left it —, and no news of the payment: its updated_at stays (a failed one is open, and its
     * order's idle time runs from it, PayDeadline). In one statement (JsonKeys), so another process writing another key at
     * that moment loses nothing. A mark that must not come beside a hold is mark()'s.
     *
     * @param array<string, bool|int|list<string>|list<array<string, int|string|null>>|null> $marks
     */
    private static function write(Payment $payment, array $marks): void
    {
        JsonKeys::write($payment->newQuery()->whereKey($payment->id)->toBase(), 'invoice', $marks);
        $invoice = array_filter($marks, static fn(bool|int|array|null $value): bool => $value !== null) + array_diff_key($payment->invoice ?? [], $marks);
        $payment->setAttribute('invoice', $invoice)->syncOriginalAttribute('invoice');
    }

    /** Inside a transaction: the payment's row locked, and the payment as it holds it now. */
    private static function lock(Payment $payment): void
    {
        $row = $payment->newQuery()->whereKey($payment->id)->lockForUpdate()->first();
        if ($row !== null) {
            $payment->setRawAttributes($row->getAttributes(), true);
        }
    }

    /**
     * Whether the shop's own asks of the payment still run (Tasks\OnlinePaymentsTask): the late hours after where its page
     * ends (OnlinePaymentsTask::askedUntil(); ScheduleSettings::lateHours()) have not passed. An ask after them — its
     * customer's old «بررسی پرداخت», support's «استعلام» — finds what the shop already gave up on.
     */
    private function stillAsked(Payment $payment): bool
    {
        $closed = OnlinePaymentsTask::askedUntil($payment);

        return $closed === null || !$closed->copy()->addHours($this->schedule->lateHours())->isPast();
    }

    /** Whether the payment's gateway asks only with what its customer's returns name (Contracts\NamingReturn). */
    private function namedByReturns(Payment $payment): bool
    {
        return $this->gateways->find($payment->method->driver) !== null && $this->gateways->forPayment($payment) instanceof NamingReturn;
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
     * settled payment never marked —; how many words were dropped (DROPPED) and until when they are followed (stamp())
     * are written over, going with the words. `$grown`: marks that are lists written longer, by how many items each held
     * as read — written over only while it still holds that many (none: absent), so an item another call added meanwhile
     * is never lost. Any other mark writes the words heard (`heard`) back as read, so only while they are as read —
     * absent, or a list as long (a single word, once kept, is never written again) —: one refused only for a word heard
     * meanwhile is written again over the payment as it is now, TRIES times at most. A list of words written over or back
     * is as read only while as many of its returns' words were dropped for newer ones (DROPPED, keep(): a list of five
     * written over by another five). The one mark written outside the payment's turn, its customer led on to a page that opens once
     * (`led`, CallbackController::gatewayPage()), is held to alike: written meanwhile, it is read and written back with
     * the rest, never lost. True when this call did; the payment is read afresh otherwise. Marking is news of it: its
     * updated_at moves.
     *
     * @param array<string, mixed> $marks
     * @param array<string, mixed> $more
     * @param array<string, int> $grown
     */
    private static function mark(Payment $payment, array $marks, array $more = [], array $grown = []): bool
    {
        $absent = array_unique(['held', ...array_keys(array_diff_key($marks, $grown, [self::DROPPED => true, self::NAMED_UNTIL => true, self::NAMED_ANSWERED => true]))]);
        for ($try = 1; ; $try++) {
            $heard = $payment->invoice['heard'] ?? null;
            $dropped = $payment->invoice[self::DROPPED] ?? null;
            $led = isset($payment->invoice['led']);
            $payment->forceFill(['invoice' => $marks + ($payment->invoice ?? [])] + $more);
            $payment->updateTimestamps();
            $query = $payment->newQuery()->whereKey($payment->id)
                ->whereIn('status', array_column(PaymentStatus::awaitingGateway(), 'value'));
            foreach ($led ? $absent : [...$absent, 'led'] as $mark) {
                $query->whereNull('invoice->' . $mark);
            }
            foreach ($grown as $list => $items) {
                $items === 0 ? $query->whereNull('invoice->' . $list) : $query->whereJsonLength('invoice->' . $list, $items);
            }
            $guarded = !array_key_exists('heard', $marks) && ($heard === null || (is_array($heard) && array_is_list($heard)));
            if ($guarded) {
                $heard === null ? $query->whereNull('invoice->heard') : $query->whereJsonLength('invoice->heard', count($heard));
            }
            if ($guarded || isset($grown['heard'])) {
                // An int bound: SQLite holds any number less than any text, so a string would match nothing.
                is_int($dropped) ? $query->where('invoice->' . self::DROPPED, $dropped) : $query->whereNull('invoice->' . self::DROPPED);
            }
            if ($query->toBase()->update($payment->getDirty()) === 1) {
                $payment->syncOriginal();

                return true;
            }
            $payment->refresh();
            $fresh = $payment->invoice ?? [];
            $markedMeanwhile = array_filter($absent, static fn(string $mark): bool => isset($fresh[$mark])) !== [];
            // Refused only for a word heard meanwhile (a list of words the caller read is the caller's to read again), or
            // for its customer led on meanwhile, the words as they were.
            $sameWords = ($fresh['heard'] ?? null) === $heard && ($fresh[self::DROPPED] ?? null) === $dropped;
            $again = $sameWords ? !$led && isset($fresh['led']) : $guarded;
            if (!$again || $try >= self::TRIES || $markedMeanwhile || !$payment->status->awaitsGateway()) {
                return false;
            }
        }
    }
}
