<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Stars;

use App\Core\Logging\Redact;
use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Drivers\OnlinePage;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Services\BotLifecycle;

/**
 * A Telegram Stars method's gateway, on the Bot API of the current shop's bot: a payment is a link the bot makes
 * (createInvoiceLink) for the whole Stars the shop asks (OnlineRequest's), the shop's id of the payment its payload. The
 * link never ends and anyone may pay it, any number of times: the bot refuses what it should not take as Telegram asks
 * before the Stars move (StarsPayments). What came of it is read from the bot's own list of Star transactions, the one
 * thing believed — Telegram's word to the bot that a payment was made (`invoice.heard`: a reseller could post one to
 * their bot's webhook) is only a reason to look, and money in while the list has not got it or cannot be read. The list is
 * oldest first and takes no filter, so open() notes where it ends (`since`) and check() reads what came after. In it a
 * sale names the payload it was made with, a refund the sale's id again with a receiver. Paid is a sale of this payload
 * for the Stars asked, not given back; another of the same payload is said beside it, for support to give back; one of
 * other Stars than asked is held. A payment is known only to the bot that opened it, whatever its token (Contracts\
 * CredentialBound: the fingerprint is of the bot's id). Its details kept on the payment (`payments.invoice`): the payload,
 * the Stars asked, `since`, the fingerprint and, once a payer is let through, when (`approved_at`), and how many of the
 * sales told of were given back (`given_back`). The payload is the payment's reference, Telegram's id of the sale once
 * paid.
 */
final class StarsGateway implements CredentialBound
{
    use OnlinePage;

    /** Minutes the shop keeps a link: Telegram ends none, and the Stars asked are fixed meanwhile. */
    public const PAGE_MINUTES = 60;

    /**
     * Seconds a payer let through has the payment to themselves (StarsPayments): long enough for Telegram to move the
     * Stars, short enough for one whose payment failed to try again.
     */
    public const APPROVAL_SECONDS = 60;

    /**
     * The invoice key of the moment a payer was last let through, a Unix time: why check() does not close the page just
     * then. No more than that — a write over the payment may lose it —: whose turn it is, is StarsPayments' to keep.
     */
    public const APPROVED_AT = 'approved_at';

    /**
     * The invoice key of how many of the sales Telegram told of the list has shown given back: they are no money in when
     * the list cannot be read later. A count is enough — the words heard only grow, and a sale given back stays so.
     */
    private const GIVEN_BACK = 'given_back';

    /** The field of the word heard of a sale (OnlinePayments::hear()): Telegram's id of it. */
    public const CHARGE = 'charge_id';

    /**
     * What a payer reads before they pay: Telegram asks that a buyer agree to the shop's terms first. Said by the invoice,
     * which every payer passes, and beside the button that opens it — in the bot (Telegram\Handlers\CheckoutScreen) and in
     * the mini app (its lib/terms) —, since not every Telegram app may show what an invoice says of itself. The terms are
     * the shop's own to word (BotText::Terms); that paying accepts them is not.
     */
    public const TERMS = "پرداخت یعنی پذیرش شرایط فروشگاه؛ شرایط را در ربات با \u{200E}/terms ببینید.";

    /** What an invoice says of itself, `%s` what it pays: 255 characters at most. */
    private const DESCRIPTION = 'پرداخت %s. ' . self::TERMS;

    /** The forms Telegram writes an invoice's link in. */
    private const LINK = '~^https://t\.me/(?:\$|invoice/)[A-Za-z0-9_=-]+\z~';

    /** The longest id of a sale kept (`payments.reference`): Telegram says no length of its own. */
    public const CHARGE_MOST = 191;

    /** The pages of the list one check reads at the most: ten thousand transactions since a payment was opened. */
    private const PAGES_MOST = 100;

    public function __construct(
        private readonly BotApi $api,
        private readonly BotLifecycle $bot,
        private readonly Encrypter $encrypter,
    ) {}

    /** The key a Stars method's row is stored under (payment_methods.driver): its driver's. */
    public static function key(): string
    {
        return 'stars';
    }

    /** Telegram's id of a sale as the shop keeps it; null for what is none. */
    public static function charge(mixed $id): ?string
    {
        return is_string($id) && $id !== '' ? mb_substr($id, 0, self::CHARGE_MOST) : null;
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        $stars = GatewayHttp::whole($request->currencyAmount);
        if ($request->currency !== Currency::XTR || $stars === null || $stars < 1) {
            throw new GatewayUnavailableException("Payment #{$payment->id} has no Stars to ask");
        }

        try {
            // Deaf to the question before a payment, the bot would let every one of them fail.
            if (!$this->bot->hearEverything()) {
                throw new GatewayUnavailableException('Nothing brings the bot\'s updates to this shop (Telegram has no webhook of this shop\'s for it, and no poller serves it), so the shop would never hear of a payment in Stars: register the webhook again («ثبت Webhook»)');
            }
            $since = $this->end($this->endBefore($payment));
            $link = $this->api->createInvoiceLink($request->description, sprintf(self::DESCRIPTION, $request->description), $request->orderId, $stars);
        } catch (TelegramApiException $e) {
            throw self::unavailable('would not open a payment', $e);
        }
        if (preg_match(self::LINK, $link) !== 1) {
            throw new GatewayUnavailableException('Telegram made an invoice link of another form than it documents: ' . GatewayHttp::said($link));
        }
        $print = $this->credentialPrint();

        return new OnlineInvoice($link, OnlineInvoice::until(null, self::PAGE_MINUTES), $request->orderId, [
            'payload' => $request->orderId,
            'stars' => $stars,
            'since' => $since,
        ] + ($print === null ? [] : [self::PRINT => $print]));
    }

    /** The fingerprint of the bot the shop has now — of its Telegram id: a new token is the same bot's (Contracts\CredentialBound). */
    public function credentialPrint(): ?string
    {
        return GatewayHttp::fingerprint($this->encrypter, (string) $this->api->botId());
    }

    public function check(Payment $payment): OnlineVerdict
    {
        $invoice = $payment->invoice ?? [];
        $payload = $invoice['payload'] ?? null;
        $stars = $invoice['stars'] ?? null;
        $since = $invoice['since'] ?? null;
        if (!is_string($payload) || $payload === '' || !is_int($stars) || !is_int($since) || $since < 0) {
            throw new GatewayUnavailableException("Payment #{$payment->id} keeps no payload, Stars and place in the bot's transactions.");
        }
        if (GatewayHttp::otherCredential($payment, $this->credentialPrint())) {
            throw new GatewayUnavailableException("Payment #{$payment->id} was opened by another bot than the shop has now, whose transactions do not have it: put that bot's token back to settle it, then ask again («استعلام از درگاه»)");
        }

        $heard = self::returned($payment, self::CHARGE, '/./s');
        try {
            $sales = $this->sales($payload, $since);
        } catch (GatewayUnavailableException $e) {
            // Telegram told of a sale the list never showed given back: money in, as one the list lacks is.
            throw count($heard) > self::givenBack($payment) ? new GatewayUnavailableException($e->detail, $e, moneyIn: true) : $e;
        }
        // Told of a sale after another settled the payment (OnlinePayments::heardAfter()): asked about by itself.
        if ($payment->status->isSettled() && $heard !== []) {
            return self::soldAgain($payment, $heard[0], $sales[$heard[0]] ?? null);
        }

        $kept = array_filter($sales, static fn(array $sale): bool => !$sale['refunded']);
        $paid = array_filter($kept, static fn(array $sale): bool => $sale['stars'] === $stars);
        // Told of, and not in the list yet.
        $unlisted = array_values(array_diff($heard, array_map(strval(...), array_keys($sales))));
        if ($paid !== []) {
            // The one Telegram told of, when it told of one.
            $told = array_values(array_intersect($heard, array_map(strval(...), array_keys($paid))));
            $charge = $told[0] ?? (string) array_key_first($paid);
            unset($kept[$charge]);

            return OnlineVerdict::paid($charge, $kept === [] && $unlisted === [] ? null : self::paidAgain($payment, self::said($kept, $unlisted)));
        }
        if ($kept !== []) {
            throw new GatewayUnavailableException(sprintf('The bot was paid other than the %d Stars payment #%d (%s) asked: %s', $stars, $payment->id, $payload, self::said($kept, $unlisted)), held: true);
        }
        // Every sale listed was given back: so was each one told of that is listed.
        self::keepGivenBack($payment, count($heard) - count($unlisted));
        if ($unlisted !== []) {
            return OnlineVerdict::waiting(moneyIn: true);
        }

        return self::approvedLately($payment) ? OnlineVerdict::waiting() : self::whilePageOpen($payment);
    }

    /**
     * What came of the one sale `$charge` (sales()'s; null when the list has it not, or not yet) of a payment another sale
     * settled: closed when it was given back, else held with this one named, and who paid it — anyone may pay a link, so
     * not the order's customer for sure —, for support to give back.
     *
     * @param array{stars: int|null, payer: string, refunded: bool}|null $sale
     * @throws GatewayUnavailableException
     */
    private static function soldAgain(Payment $payment, string $charge, ?array $sale): OnlineVerdict
    {
        return $sale !== null && $sale['refunded']
            ? OnlineVerdict::closed()
            : throw new GatewayUnavailableException(self::paidAgain($payment, $sale === null ? self::said([], [$charge]) : self::said([$charge => $sale])), held: true);
    }

    /** Of a payment another sale paid, which the report names by itself: `$sales` (said()), one's payer and id within what a report quotes. */
    private static function paidAgain(Payment $payment, string $sales): string
    {
        return "the bot was paid again for payment #{$payment->id}: {$sales}";
    }

    /** How many of the sales Telegram told of the list has shown given back (GIVEN_BACK); 0 for none. */
    private static function givenBack(Payment $payment): int
    {
        $count = $payment->invoice[self::GIVEN_BACK] ?? null;

        return is_int($count) ? $count : 0;
    }

    /**
     * Keeps givenBack() when it grew: one write of that key alone, no news of the payment (its updated_at stays). A write
     * over the payment losing it costs no more than support looking at a sale given back.
     */
    private static function keepGivenBack(Payment $payment, int $count): void
    {
        if ($count <= self::givenBack($payment)) {
            return;
        }
        $payment->newQuery()->whereKey($payment->id)->toBase()->update(['invoice->' . self::GIVEN_BACK => $count]);
        $payment->setAttribute('invoice', [self::GIVEN_BACK => $count] + ($payment->invoice ?? []))->syncOriginalAttribute('invoice');
    }

    /** Whether a payer was let through a moment ago (APPROVAL_SECONDS): their Stars may be moving now. */
    private static function approvedLately(Payment $payment): bool
    {
        $at = $payment->invoice[self::APPROVED_AT] ?? null;

        return is_int($at) && $at > now()->getTimestamp() - self::APPROVAL_SECONDS;
    }

    /**
     * The sales of `$payload` in the bot's transactions after its first `$since`, by Telegram's id of each, the first
     * first: the Stars it moved (null when they are not whole Stars of a sale as Telegram documents one), who paid, and
     * whether it was given back since.
     *
     * @return array<array-key, array{stars: int|null, payer: string, refunded: bool}>
     * @throws GatewayUnavailableException
     */
    private function sales(string $payload, int $since): array
    {
        $sales = [];
        $refunded = [];
        for ($page = 0; ; $page++) {
            if ($page === self::PAGES_MOST) {
                throw new GatewayUnavailableException(sprintf('The bot has over %d Star transactions since the payment was opened: they were not read to their end', self::PAGES_MOST * BotApi::STAR_TRANSACTIONS));
            }
            // A page short of its most may still not be the last: Telegram leaves out what it cannot read. An empty one is.
            $transactions = $this->transactions($since + $page * BotApi::STAR_TRANSACTIONS);
            if ($transactions === []) {
                break;
            }
            foreach ($transactions as $transaction) {
                $id = self::charge($transaction['id'] ?? null);
                if ($id === null) {
                    continue;
                }
                if (isset($transaction['receiver'])) {
                    $refunded[$id] = true;

                    continue;
                }
                $source = is_array($transaction['source'] ?? null) ? $transaction['source'] : [];
                if (($source['invoice_payload'] ?? null) !== $payload) {
                    continue;
                }
                $whole = ($source['type'] ?? null) === 'user' && ($source['transaction_type'] ?? null) === 'invoice_payment' && ($transaction['nanostar_amount'] ?? 0) === 0;
                $sales[$id] = [
                    'stars' => $whole ? GatewayHttp::whole($transaction['amount'] ?? null) : null,
                    'payer' => GatewayHttp::id($source['user']['id'] ?? null, '/^\d{1,20}\z/') ?? '?',
                    'refunded' => false,
                ];
            }
        }
        foreach (array_keys(array_intersect_key($sales, $refunded)) as $id) {
            $sales[$id]['refunded'] = true;
        }

        return $sales;
    }

    /**
     * How many transactions the bot has, or a few less — never more, so nothing after it is missed —, looked for from
     * `$from`, where the list is known to reach: by strides that double until an empty page, then the last stride halved
     * down to a page. Only an empty page is the end, as in sales(): one short of its most may be one Telegram left
     * something out of. Two readings nearly always, one when nothing came since `$from`.
     *
     * @throws GatewayUnavailableException
     */
    private function end(int $from): int
    {
        $page = BotApi::STAR_TRANSACTIONS;
        // The last place read that has some, how many are there, and the first place known to have none.
        $at = $from;
        $count = count($this->transactions($at));
        $none = $count === 0 ? $at : null;
        for ($stride = $page; $none === null; $stride *= 2) {
            $there = count($this->transactions($at + $stride));
            if ($there === 0) {
                $none = $at + $stride;
            } else {
                $at += $stride;
                $count = $there;
            }
        }
        while ($none - $at > $page) {
            $middle = $at + intdiv($none - $at, 2);
            $there = count($this->transactions($middle));
            if ($there === 0) {
                $none = $middle;
            } else {
                $at = $middle;
                $count = $there;
            }
        }

        return $at + $count;
    }

    /** Where the bot's list ended as the method's last payment before this one was opened, by the same bot; 0 for none. */
    private function endBefore(Payment $payment): int
    {
        $last = Payment::query()
            ->where('payment_method_id', $payment->payment_method_id)
            ->whereKeyNot($payment->id)
            ->whereNotNull('link')
            ->latest('id')
            ->first();
        $since = $last->invoice['since'] ?? null;
        $print = $last->invoice[self::PRINT] ?? null;

        return is_int($since) && $since > 0 && $print !== null && $print === $this->credentialPrint() ? $since : 0;
    }

    /**
     * @return list<array<string, mixed>>
     * @throws GatewayUnavailableException
     */
    private function transactions(int $offset): array
    {
        try {
            return $this->api->getStarTransactions($offset);
        } catch (TelegramApiException $e) {
            throw self::unavailable('did not say what Stars the bot was paid', $e);
        }
    }

    /**
     * Sales of the list, and those Telegram told of that the list has not (`$unlisted`, their ids), for the log and support.
     *
     * @param array<array-key, array{stars: int|null, payer: string, refunded: bool}> $sales
     * @param list<string> $unlisted
     */
    private static function said(array $sales, array $unlisted = []): string
    {
        return implode('; ', [
            ...array_map(static fn(array $sale, int|string $id): string => sprintf('Telegram user %s paid %s Stars, transaction %s', $sale['payer'], $sale['stars'] ?? 'an unknown number of', $id), $sales, array_keys($sales)),
            ...array_map(static fn(string $id): string => "transaction {$id}, which Telegram told the bot of and its list of transactions does not have", $unlisted),
        ]);
    }

    private static function unavailable(string $what, TelegramApiException $e): GatewayUnavailableException
    {
        $meaning = match (true) {
            preg_match('/CURRENCY_TOTAL_AMOUNT_INVALID|STARS_INVOICE_INVALID/', $e->getMessage()) === 1 => ' — Telegram does not take a payment of so many Stars: lower the method\'s most amount',
            $e->errorCode === 401 => ' — Telegram refuses the bot\'s token',
            default => '',
        };

        return new GatewayUnavailableException("Telegram {$what} (code {$e->errorCode}): " . mb_substr(Redact::text($e->getMessage()), 0, 200) . $meaning, $e);
    }
}
