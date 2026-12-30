<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

use App\Modules\Bots\CurrentBot;
use App\Modules\Payments\Contracts\FindsLateMoney;
use App\Modules\Payments\Contracts\NamingByPayer;
use App\Modules\Payments\Drivers\Chain\Models\ChainWallet;
use App\Modules\Payments\Drivers\OnlinePage;
use App\Modules\Payments\DTO\CoinTransfer;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\PayLink;
use App\Modules\Payments\DTO\PaymentInitiation;
use App\Modules\Payments\DTO\SeenTransfer;
use App\Modules\Payments\Enums\GatewayRefusal;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Rates\Enums\Currency;
use App\Support\Money;

/**
 * The gateway of a method paid straight on a blockchain, the same for every Network: the customer sends a coin to the
 * shop owner's own address, and the shop finds the transfer by itself. What is polled is the wallet, for all its payments
 * at once (WalletReader), never a payment.
 *
 * open() gives the payment an amount no other payment of the wallet asks (ChainBook::reserve()), kept its own two days
 * past its page's end. A transfer pays a payment by itself only when it is of exactly that amount and carries no other
 * payment's memo — or carries this one's, on a network that has them, and is no less than the ask —, was made after the
 * payment was opened, and the network's authoritative source bears it out as it is about to pay (Network::find()); it is
 * then taken for the payment in one conditional update, so it pays one alone.
 *
 * What the coin was worth at the opening is the payment's for its own time alone (Ask::$ends). One sent later, by the
 * network's clock, pays only while it is worth the payment's sum still, at a rate the shop trusts now: or whoever opened
 * payments and waited two days would send the coin only once it had fallen. Else — a lower rate held back for the owner's
 * word among it — it holds the payment for support (UnverifiedHold::CameLate). One sent in time pays whenever it is found.
 *
 * A transaction's id is public: it proves a transfer, never who made it. So one the payer or support gives (typed())
 * pays by the same rule. A transfer it names that is another payment's is ignored; one that is nobody's by its amount —
 * an exchange took its fee off it, say — holds the payment for support, unverified (UnverifiedHold::Unclaimed), and a
 * second payment it is named on is told which one it held first (ChainBook::tell()): the money is given once. A named
 * transaction the network does not know is waited for, asked about now and then (UNKNOWN_REST); one not final yet is
 * money in.
 *
 * Money of the payment's own on its way is money in, whatever else is named: a held payment is never asked again. That is
 * a transfer of its amount not final yet, or one the wallet's list has and its record does not bear out just now; and one
 * with its memo that is short, since a small trial is often sent first — held only when the shop's asks end with nothing
 * else come. Parts are not added up. Nor is a payment held for another's money by an ask that could not read the wallet, or
 * not all of it yet; and what comes of its own once it is held pays nothing, but is told (cameFor()).
 *
 * A payment is closed as unpaid only when its wallet was read past its own end, on the network's clock (Reading::$upTo). A
 * wallet that could not be read so far, or whose list has a gap in the payment's time, is "could not ask". Money that
 * comes later, for as long as the amount is kept, is found by arrived().
 *
 * What a payment keeps (`payments.invoice`) is Ask's. The transaction's id is its reference once it is paid; until then
 * it has none.
 */
final class ChainGateway implements FindsLateMoney, NamingByPayer
{
    use OnlinePage;

    /** Minutes the shop's page of a payment is shown. */
    public const PAGE_MINUTES = 60;

    /** Minutes past it a transfer is waited for as if it were open: an exchange sends some time after it is asked to. */
    public const LATE_MINUTES = 30;

    /** Hours past the page's end the amount stays the payment's own. */
    public const RESERVED_HOURS = 48;

    /**
     * Seconds before the network's time at the opening a transfer may be dated, a block's clock and a list's differing. No
     * more: nobody sends an amount the shop has not made yet, and somebody who sees a deposit come could open payments
     * until one asks its sum.
     */
    private const GRACE = 15;

    /** Seconds past a payment's end its wallet is to be read before it is closed: a list takes some rows in late. */
    private const MARGIN = 120;

    /**
     * The most unpaid amounts a customer may have at a wallet, and the most amounts a shop may, over the two days each is
     * kept: 9,999 there are in all. An honest customer has a few, and 3,000 are 1,500 payments a day; past them one could
     * take them all from everybody else, a customer by opening top-ups, or an agent's shop at the main shop's address.
     */
    public const CUSTOMER_MOST = 20;
    public const SHOP_MOST = 3_000;

    /** What the customer reads when no amount is left for them, and when none is for anybody. */
    public const TOO_MANY = 'در دو روز گذشته پرداخت‌های زیادی با این روش باز کرده‌اید که هنوز پولی برای آن‌ها نرسیده است. یکی از همان پرداخت‌ها را انجام دهید یا روش دیگری را انتخاب کنید.';
    public const FULL = 'این روش الان پرداخت تازه‌ای نمی‌پذیرد؛ روش دیگری را انتخاب کنید.';

    /** Percent less than the payment's sum that what was sent after its time may be worth now and still pay: rates move a little. */
    public const FELL_MOST_PERCENT = 3;

    /** Percent of its sum that what paid a payment may bring over it untold: a customer rounds the amount up. */
    private const MORE_UNTOLD_PERCENT = 1;

    /** The most of the wallet's own list one ask bears out for a payment, and names in one report. */
    private const LISTED_MOST = 10;

    /**
     * Seconds after which one ask begins to ask about no more of the transactions named: each may take several calls, a
     * second apart without a key, while a customer waits, or the scheduler's one run for every payment.
     */
    private const NAMED_SECONDS = 10;

    /**
     * Seconds a transaction named that the network did not know is not asked about again, longer than the scheduler lets
     * pass between two asks of a closed page: made-up ones would cost it calls at every one. The one named last rests
     * JUST_NAMED_REST alone in the first seconds after anything is named (JUST_NAMED): its customer waits for the answer,
     * and it may be on its way into a block. An older one given again is not told apart from it, and rests on.
     */
    private const UNKNOWN_REST = 1200;
    private const JUST_NAMED = 300;
    private const JUST_NAMED_REST = 60;

    /** Seconds a wallet read stands for arrived(), and those it takes to begin reading others in. */
    private const LATE_FRESH = 600;
    private const LATE_SECONDS = 20;

    /** The word a typed transaction is kept under (`invoice.heard`), and what it may be: transaction() reads it again. */
    private const TRANSACTION = 'transaction';
    private const TYPED = '/\A[\x21-\x7e]{1,128}\z/';

    private readonly WalletReader $reader;

    /**
     * @param \Closure(Currency): (numeric-string|null) $rate Toman per unit what came is worth now (Rates\Services\
     *                                                        ExchangeRates::trustedRate()); null: none to go by
     */
    public function __construct(
        private readonly Network $network,
        private readonly Currency $coin,
        private readonly string $address,
        private readonly ChainBook $book,
        private readonly \Closure $rate,
        private readonly int $namedSeconds = self::NAMED_SECONDS,
    ) {
        $this->reader = new WalletReader($book);
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        $title = $this->network->title($this->coin);
        $decimals = $this->network->decimals($this->coin);
        if ($this->address === '' || $decimals === null) {
            throw new GatewayUnavailableException("The {$title} method has no wallet address: enter it in the payment method");
        }
        if ($request->currency !== $this->coin || $request->currencyAmount === null) {
            throw new GatewayUnavailableException("The {$title} payment has no {$this->coin->unit()} amount to ask: switch «{$this->coin->title()}» on in «نرخ ارز»");
        }

        if ($decimals <= $this->coin->scale()) {
            throw new \LogicException("The {$title} network tells no two payments of {$this->coin->unit()} apart: the shop asks it at every decimal it has.");
        }

        $row = $this->book->wallet($this->network->key(), $this->coin, $this->address);
        $wallet = $row?->wallet() ?? new Wallet($this->coin, $this->address, $this->network->account($this->coin, $this->address));
        $start = $this->network->start($wallet);
        $row ??= $this->book->watch($this->network->key(), $wallet, $start->cursor);

        $customer = $payment->order->user_id;
        if ($this->book->unpaidOf($row, $customer, $payment->id) >= self::CUSTOMER_MOST) {
            throw new GatewayUnavailableException(sprintf('Customer #%d has %d unpaid payments of the last two days at the %s wallet %s already: each keeps an amount no other may ask', $customer, self::CUSTOMER_MOST, $title, $this->address), words: self::TOO_MANY);
        }
        if ($this->book->takenBy($row, $payment->bot_id, $payment->id) >= self::SHOP_MOST) {
            throw new GatewayUnavailableException(sprintf('The shop has %d payments of the last two days at the %s wallet %s, the most one shop may: amounts are free again as they end, or set another wallet address in the payment method', self::SHOP_MOST, $title, $this->address), words: self::FULL);
        }
        $asked = Units::of($request->currencyAmount, $decimals);
        $ends = $start->at + (self::PAGE_MINUTES + self::LATE_MINUTES) * 60;
        $until = $start->at + self::PAGE_MINUTES * 60 + self::RESERVED_HOURS * 3600;
        $own = $this->book->reserve($row, $payment->id, $payment->bot_id, $customer, $asked, self::unit($this->coin, $decimals), $start->at - self::GRACE, $until, $this->network->hasMemo());
        if ($own === null) {
            throw new GatewayUnavailableException("Every amount the shop can tell apart at the {$title} wallet {$this->address} is asked by a payment of the last days: one is free again as they end, or set another wallet address in the payment method", words: self::FULL);
        }
        $now = now();
        $ask = new Ask($this->network->key(), $this->coin, $this->address, $asked, $own['units'], $own['memo'], $own['opened'], $ends, $until, $now->getTimestamp(), $now->getTimestamp() + (self::PAGE_MINUTES + self::LATE_MINUTES) * 60);

        return new OnlineInvoice($request->viaShop(), $now->copy()->addMinutes(self::PAGE_MINUTES)->toDateTimeImmutable(), null, $ask->details());
    }

    /** The shop's page, with where the coin is sent and the exact amount of it. */
    public function initiate(Payment $payment): PaymentInitiation
    {
        $ask = Ask::of($payment);
        $decimals = $ask === null ? null : $this->network->decimals($ask->coin);
        if ($payment->link === null || $ask === null || $decimals === null) {
            return $this->page($payment);
        }

        return PaymentInitiation::link(new PayLink($payment->link, $payment->link_expires_at?->toDateTimeImmutable(), $payment->amount, coin: new CoinTransfer(
            $ask->coin,
            $this->network->title($ask->coin),
            $ask->address,
            Units::written($ask->units, $decimals),
            $ask->memo,
            $this->network->link(new Wallet($ask->coin, $ask->address, $ask->address), $ask->units, $ask->memo),
        )));
    }

    /** A return names nothing: the shop's own page sends nobody back, and anyone may write its address. */
    public function named(Payment $payment, array $params): ?array
    {
        return null;
    }

    /** The transaction in what the payer or support gave — its id, or an explorer's link. */
    public function typed(Payment $payment, string $id): ?array
    {
        $transaction = $this->network->transaction($id);
        if ($transaction !== null && (preg_match(self::TYPED, $transaction) !== 1 || $this->network->transaction($transaction) !== $transaction)) {
            throw new \LogicException("The {$this->network->key()} network does not read its own transaction's id again: {$transaction}");
        }

        return $transaction === null ? null : [self::TRANSACTION => $transaction];
    }

    public function check(Payment $payment): OnlineVerdict
    {
        [$ask, $row] = $this->kept($payment);
        $over = now()->getTimestamp() >= $ask->askUntil;
        $settled = $payment->status->isSettled();
        $title = $this->network->title($ask->coin);
        $named = array_values(array_unique(array_filter(array_map($this->network->transaction(...), self::returned($payment, self::TRANSACTION, self::TYPED)), is_string(...))));

        // Paid already, it is asked about what its payer or support named since (Services\OnlinePayments::heardReturn()),
        // or, with nothing named, about more money of its own that came by itself (arrived()): its wallet was read then.
        $unread = $unproven = $doubt = $fell = $short = $stray = null;
        $asked = [];
        $read = true;
        if (!$settled) {
            try {
                $read = $this->reader->read($this->network, $row, $ask->askedAt);
            } catch (GatewayUnavailableException $e) {
                // What is kept already, and what was named, may still say it was paid.
                [$unread, $read] = [$e, false];
            }
        }
        $own = $settled && $named !== [] ? [] : $this->book->matching($row, $ask, $payment->id, taken: !$settled, told: !$settled);
        // What may pay it before what is short: anybody who sees its memo on the chain may send any number of those.
        usort($own, static fn(array $a, array $b): int => $ask->isPaidBy($b[0]) <=> $ask->isPaidBy($a[0]));
        foreach ($own as [$listed]) {
            $id = $listed->transaction;
            if (isset($asked[$id])) {
                continue;
            }
            if (count($asked) >= self::LISTED_MOST) {
                break;
            }
            $asked[$id] = true;
            try {
                $look = $this->network->find($row->wallet(), $id);
                $judged = $this->judge($payment, $ask, $row, $look);
            } catch (GatewayUnavailableException $e) {
                $unproven ??= $e;
                continue;
            }
            if ($judged->paid !== null) {
                return $judged->paid;
            }
            $fell ??= $judged->fell;
            $short ??= $judged->short;
            if ($look->state === LookState::Unknown || $look->state === LookState::Pending) {
                $unproven ??= new GatewayUnavailableException("The wallet's list has transaction {$id}, payment #{$payment->id}'s own, and {$title} does not bear it out as final by its id yet");
            } elseif ($judged->fell === null && $judged->short === null) {
                $doubt ??= new GatewayUnavailableException("The wallet's list names transaction {$id} as what payment #{$payment->id} asks, and {$title} does not bear it out as asked by its id");
            }
        }

        // One ask may not reach every transaction named — its time is over, or a network asked without a key takes no more —:
        // the longest unasked goes first. One that came to nothing once the payment's time was over stays answered; one that
        // is final and moved nothing to the wallet is not asked about again, and one the network did not know rests a while —
        // but is asked about once the payment's time is over, which only an answer after it closes.
        $followed = $payment->invoice[OnlinePayments::NAMED_UNTIL] ?? null;
        $justNamed = $named !== [] && is_int($followed) && now()->getTimestamp() < $followed - OnlinePayments::NAMED_HOURS * 3600 + self::JUST_NAMED ? $named[count($named) - 1] : null;
        $looked = $named === [] ? [] : array_intersect_key($this->book->looked($row, $payment->id), array_flip($named));
        $before = $looked;
        usort($named, static fn(string $a, string $b): int => ($before[$a]['at'] ?? 0) <=> ($before[$b]['at'] ?? 0));
        $coming = $unsettled = $unknown = false;
        $paid = $time = null;
        foreach ($named as $id) {
            $nothing = $looked[$id]['nothing'] ?? 0;
            if (isset($asked[$id]) || $nothing === ChainBook::FOR_GOOD) {
                continue;
            }
            $rest = $id === $justNamed ? self::JUST_NAMED_REST : self::UNKNOWN_REST;
            if (!$settled && ($looked[$id]['unknown'] ?? 0) > now()->getTimestamp() - $rest && (!$over || $nothing >= $ask->askUntil)) {
                $unknown = true;
                continue;
            }
            try {
                if ($time?->isOver() === true) {
                    throw new GatewayUnavailableException("Transaction {$id}, named on payment #{$payment->id}, was not asked about: those before it took the time one ask has for them, and the next ask goes on", refusal: GatewayRefusal::Limited);
                }
                $time ??= ReadTime::of($this->namedSeconds);
                $look = $this->network->find($row->wallet(), $id);
                $judged = $this->judge($payment, $ask, $row, $look);
            } catch (GatewayUnavailableException $e) {
                // One that cannot be answered about now keeps none of the others from counting, nor from its turn: it goes
                // behind them, unless it was not asked about at all.
                if ($e->refusal !== GatewayRefusal::Limited) {
                    $looked[$id] = ['at' => now()->getTimestamp(), 'nothing' => $nothing, 'unknown' => 0];
                }
                if ($nothing >= $ask->askUntil) {
                    $unknown = true;
                } else {
                    $doubt ??= $e;
                }
                continue;
            }
            if ($judged->paid !== null) {
                $paid = $judged->paid;
                break;
            }
            $fell ??= $judged->fell;
            $short ??= $judged->short;
            $stray ??= $judged->stray;
            $coming = $coming || $judged->coming;
            $unsettled = $unsettled || $judged->unsettled;
            $unknown = $unknown || $look->state === LookState::Unknown;
            $looked[$id] = ['at' => now()->getTimestamp(), 'nothing' => match (true) {
                !$judged->isNothing() => 0,
                $look->state === LookState::Final && $look->transfers === [] => ChainBook::FOR_GOOD,
                default => now()->getTimestamp(),
            }, 'unknown' => $look->state === LookState::Unknown ? now()->getTimestamp() : 0];
        }
        if ($looked !== $before) {
            $this->book->keepLooked($row, $payment->id, $looked);
        }
        if ($paid !== null) {
            return $paid;
        }

        // Money of its own on its way before any hold: a held payment is never asked again.
        if ($unproven !== null) {
            throw new GatewayUnavailableException($unproven->detail, $unproven, refusal: $unproven->refusal, moneyIn: !$settled);
        }
        if ($coming) {
            return OnlineVerdict::waiting(moneyIn: true);
        }
        $gap = $row->gap_until !== null && $row->gap_until->getTimestamp() >= $ask->opened;
        $whole = $row->read_to !== null && $row->read_to->getTimestamp() >= $ask->ends + self::MARGIN;
        $unreadYet = sprintf('The %s wallet %s is not read to payment #%d\'s end yet, but up to %s UTC: what the shop reads it from stands still, its list is long, or another ask is reading it', $title, $ask->address, $payment->id, $row->read_to?->utc()->toDateTimeString() ?? '-');
        if ($fell !== null) {
            // One sent in time pays whatever the coin fell since, and may lie in what was not read yet.
            throw $whole ? $this->hold($payment, $ask, $row, ...$fell) : new GatewayUnavailableException($unread->detail ?? $unreadYet, $unread, refusal: $unread?->refusal, moneyIn: true);
        }
        if ($short !== null) {
            if (!$settled && !$over) {
                // Said to be short only when the whole sum is in nothing the shop could not read just now: told so, its
                // customer may send that again. One seen on its way is news — not short, until it is final —; what could
                // not be read is none: no answer, so what was said before stands (Services\OnlinePayments).
                if ($unsettled || ($read && !$gap && $doubt === null)) {
                    return OnlineVerdict::waiting(moneyIn: true, short: !$unsettled);
                }

                throw new GatewayUnavailableException($doubt->detail ?? $unread->detail ?? $unreadYet, $doubt ?? $unread, refusal: ($doubt ?? $unread)?->refusal, moneyIn: true);
            }
            throw $settled || $whole ? $this->hold($payment, $ask, $row, ...$short) : new GatewayUnavailableException($unread->detail ?? $unreadYet, $unread, moneyIn: true);
        }
        if ($stray !== null) {
            // Its own money may be in what was not read, and a hold is for good: the next ask goes on.
            throw $read ? $this->hold($payment, $ask, $row, ...$stray) : new GatewayUnavailableException($unread->detail ?? $unreadYet, $unread, refusal: $unread?->refusal, moneyIn: true);
        }
        if ($unsettled) {
            return OnlineVerdict::waiting(moneyIn: true);
        }
        if ($doubt !== null || $unread !== null) {
            throw $doubt ?? $unread;
        }
        if ($settled) {
            return OnlineVerdict::waiting();
        }
        if ($gap) {
            throw new GatewayUnavailableException(sprintf('Transfers to the %s wallet %s before %s UTC may be missing: the shop could not read all of the network\'s list, so it cannot say payment #%d was not paid. The transaction\'s id, given on the payment, still settles it', $title, $ask->address, $row->gap_until->utc()->toDateTimeString(), $payment->id));
        }
        if (!$over) {
            return OnlineVerdict::waiting();
        }
        if (!$whole) {
            throw new GatewayUnavailableException($unreadYet);
        }

        return $unknown ? OnlineVerdict::waiting() : OnlineVerdict::closed();
    }

    /**
     * The payments of the shop a transfer came for that nobody was told of (ChainBook::owed()): each wallet its payments
     * still have an amount at is read first, unless it was within LATE_FRESH. One that cannot be read keeps nothing that
     * is known already from being said.
     */
    public function arrived(): array
    {
        $unread = null;
        $time = ReadTime::of(self::LATE_SECONDS);
        foreach ($this->book->awaited($this->network->key(), CurrentBot::id(), now()->getTimestamp() - self::LATE_FRESH) as $row) {
            if ($time->isOver()) {
                break;
            }
            try {
                $this->reader->read($this->network, $row, 0, self::LATE_FRESH);
            } catch (GatewayUnavailableException $e) {
                $unread ??= $e;
            }
        }
        $owed = $this->book->owed($this->network->key(), CurrentBot::id());
        if ($owed === [] && $unread !== null) {
            throw $unread;
        }

        return $owed;
    }

    /**
     * From the book alone: the wallet was read by what had the shop look here (arrived(), or another payment's ask).
     * LISTED_MOST an answer, what would have paid it before what is short; the rest at the next.
     */
    public function cameFor(Payment $payment): array
    {
        [$ask, $row] = $this->kept($payment);
        $came = [];
        foreach ($this->book->matching($row, $ask, $payment->id, told: false) as [$transfer, $position]) {
            $came[] = [$transfer, $position, $ask->isPaidBy($transfer)];
        }
        usort($came, static fn(array $a, array $b): int => $b[2] <=> $a[2]);
        $seen = [];
        foreach (array_slice($came, 0, self::LISTED_MOST) as [$transfer, $position]) {
            $first = $this->book->heldFirst($row, $transfer, $position);
            if ($this->book->tellOnce($row, $transfer, $position, $payment->id, $first)) {
                $seen[] = $this->seen($ask, $transfer, $first);
            }
        }

        return $seen;
    }

    /**
     * What the payment keeps, and its wallet.
     *
     * @return array{Ask, ChainWallet}
     */
    private function kept(Payment $payment): array
    {
        $ask = Ask::of($payment);
        $row = $ask === null || $ask->network !== $this->network->key() ? null : $this->book->wallet($ask->network, $ask->coin, $ask->address);

        return $ask !== null && $row !== null ? [$ask, $row] : throw new GatewayUnavailableException("Payment #{$payment->id} keeps no {$this->network->key()} wallet and amount the shop watches.");
    }

    /** @param numeric-string|null $worthThen */
    private function seen(Ask $ask, Transfer $transfer, ?int $first, ?string $worthThen = null): SeenTransfer
    {
        return new SeenTransfer($ask->coin, Units::written($transfer->units, (int) $this->network->decimals($ask->coin)), new \DateTimeImmutable('@' . $transfer->at), $transfer->transaction, $first, $worthThen, $this->worthNow($ask, $transfer));
    }

    /**
     * What a transfer is worth now, in whole Toman; null while the shop has no rate to go by.
     *
     * @return numeric-string|null
     */
    private function worthNow(Ask $ask, Transfer $transfer): ?string
    {
        $rate = ($this->rate)($ask->coin);

        return $rate === null ? null : Money::normalize(bcmul(Units::written($transfer->units, (int) $this->network->decimals($ask->coin)), $rate, 0));
    }

    /** One of the last decimal the shop asks the coin in, in base units: what tells two payments apart is below it. */
    private static function unit(Currency $coin, int $decimals): string
    {
        return '1' . str_repeat('0', $decimals - $coin->scale());
    }

    /**
     * What a transaction comes to for the payment, the transfer that pays it taken for it now. On a payment paid already,
     * what paid it is left out.
     */
    private function judge(Payment $payment, Ask $ask, ChainWallet $row, Look $look): Judged
    {
        $fell = $short = $stray = null;
        $coming = $unsettled = false;
        $settled = $payment->status->isSettled();
        if ($look->state === LookState::Final) {
            $this->book->keep($row, $look->transfers);
        }
        foreach (ChainBook::numbered($look->transfers) as [$transfer, $position]) {
            $its = $ask->isNamedBy($transfer);
            if ($transfer->at < $ask->opened
                || (!$its && $this->book->isAnothers($row, $transfer, $position, $payment->id))
                || ($settled && $this->book->hasPaid($row, $transfer, $position, $payment->id))) {
                continue;
            }
            // One taken for it before, its settling cut short, was worth its sum then: that stands.
            $late = !$settled && $ask->isLate($transfer) && !$this->book->hasPaid($row, $transfer, $position, $payment->id);
            $worth = $late ? $this->worthNow($ask, $transfer) : null;
            if ($look->state !== LookState::Final) {
                $its || $ask->isPaidBy($transfer) ? $coming = true : $unsettled = true;
            } elseif (!$ask->isPaidBy($transfer)) {
                $its ? $short ??= [$transfer, $position] : $stray ??= [$transfer, $position];
            } elseif ($late && ($worth === null || bccomp(bcmul($worth, '100', 0), bcmul($payment->worth(), (string) (100 - self::FELL_MOST_PERCENT), 0), 0) < 0)) {
                $fell ??= [$transfer, $position];
            } elseif ($this->book->claim($row, $transfer, $position, $payment->id)) {
                return new Judged(OnlineVerdict::paid($transfer->transaction, $settled ? null : $this->besides($payment, $ask, $row, $transfer, $position)));
            }
        }

        return new Judged(null, $coming, $fell, $short, $stray, $unsettled);
    }

    /**
     * What came for the payment beside what it asked, as `$paid` pays it: more in that transfer — but for a surplus worth
     * nothing (MORE_UNTOLD_PERCENT) —, and other transfers of its own: support is told of those now, so arrived() names
     * none of them again.
     */
    private function besides(Payment $payment, Ask $ask, ChainWallet $row, Transfer $paid, int $position): ?string
    {
        $said = [];
        if (!Units::atLeast(Units::more($ask->units, self::MORE_UNTOLD_PERCENT), $paid->units)) {
            $said[] = sprintf('payment #%d asked %s and transaction %s brought more: %s', $payment->id, $this->written($ask, $ask->units), $paid->transaction, $this->written($ask, $paid->units));
        }
        $more = [];
        foreach ($this->book->matching($row, $ask, $payment->id) as [$transfer, $place]) {
            if ($transfer->transaction !== $paid->transaction || $transfer->units !== $paid->units || $place !== $position) {
                $this->book->tell($row, $transfer, $place, $payment->id);
                $more[] = "{$transfer->transaction} ({$this->written($ask, $transfer->units)})";
            }
        }
        if ($more !== []) {
            $said[] = sprintf('more transfers of payment #%d\'s came to the wallet: %s', $payment->id, implode(', ', array_slice($more, 0, self::LISTED_MOST)))
                . (count($more) > self::LISTED_MOST ? sprintf(' and %d more', count($more) - self::LISTED_MOST) : '');
        }

        return $said === [] ? null : implode('; ', $said);
    }

    /**
     * The hold of a payment for a transfer that does not pay it: come late when it is one that would have paid it in its
     * time, else confirmed when its memo says whose it is, and unclaimed otherwise. Written down before it is thrown, so one
     * transfer named on several payments says so on each after the first.
     */
    private function hold(Payment $payment, Ask $ask, ChainWallet $row, Transfer $transfer, int $position): GatewayUnavailableException
    {
        $first = $this->book->tell($row, $transfer, $position, $payment->id);
        $its = $ask->memo !== null && $transfer->memo === $ask->memo;
        $worthThen = $ask->isPaidBy($transfer) ? $payment->worth() : null;
        $worthNow = $this->worthNow($ask, $transfer);

        return new GatewayUnavailableException(
            sprintf(
                'payment #%d asked exactly %s on %s; transaction %s brought %s to the shop\'s wallet at %s UTC, %s%s. A transaction is public and does not say who paid it: support decides',
                $payment->id,
                $this->written($ask, $ask->units),
                $this->network->title($ask->coin),
                $transfer->transaction,
                $this->written($ask, $transfer->units),
                gmdate('Y-m-d H:i:s', $transfer->at),
                match (true) {
                    $worthThen !== null => sprintf('after its time was over at %s UTC, ', gmdate('Y-m-d H:i:s', $ask->ends)) . ($worthNow === null
                        ? sprintf('and the shop has no %s rate to go by now (none it may use, or a lower one held back for the owner\'s word), to say whether it is still worth the %s Toman of its sum', $ask->coin->unit(), Money::digits($worthThen))
                        : sprintf('and worth %s Toman by now, not the %s Toman of its sum', Money::digits($worthNow), Money::digits($worthThen))),
                    $transfer->at > $ask->until => 'after its amount was no longer kept for it' . ($its ? ', with this payment\'s memo' : ''),
                    $its => 'less than it asked, with this payment\'s memo',
                    $transfer->memo !== null => 'with another comment than this payment\'s',
                    default => 'which is no payment\'s own amount',
                },
                $first === null ? '' : ". It held payment #{$first} first: this money is to be given once",
            ),
            held: true,
            unverified: $worthThen !== null ? UnverifiedHold::CameLate : ($its ? null : UnverifiedHold::Unclaimed),
            seen: $this->seen($ask, $transfer, $first, $worthThen),
        );
    }

    /** Base units as people read them: «10.0023 USDT». */
    private function written(Ask $ask, string $units): string
    {
        return Units::written($units, (int) $this->network->decimals($ask->coin)) . ' ' . $ask->coin->unit();
    }
}
