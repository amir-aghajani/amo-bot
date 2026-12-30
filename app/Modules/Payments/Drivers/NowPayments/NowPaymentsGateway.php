<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\NowPayments;

use App\Modules\Payments\Contracts\SignedWebhook;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Drivers\OnlinePage;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\WebhookWord;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use App\Support\Money;
use GuzzleHttp\ClientInterface;

/**
 * A NOWPayments method's gateway, on its API (v1, the merchant's key in `x-api-key`): an invoice is opened in US dollars
 * — the dollars the shop asks of it (OnlineRequest's: the order's exact dollar price, or its Toman at a rate, a cent
 * rounded up — Services\PaymentMethods::asks()) — and the customer pays it on NOWPayments' page in a coin
 * they pick there, which makes a payment of that invoice at NOWPayments; their browser comes back to the shop's callback
 * address after (only a reason to ask). The key alone asks about a payment by its id (payment/<id>) and nothing else of
 * use: the payments of an invoice are listed only for a token of the merchant's own e-mail and password, which the shop
 * never holds. So a payment's id comes from NOWPayments' notice (IPN), sent to the shop's one address for it (Controllers\
 * GatewayWebhookController, given with each invoice) and believed only signed with the merchant's IPN secret (hear()):
 * each payment of the invoice it names is kept on the shop's payment (`invoice.heard` — another coin picked, or a deposit
 * sent again to its address, makes another —, with the notice's mark of a deposit sent again), and check() asks
 * NOWPayments about each by itself, never taking the notice's word: one it cannot answer about keeps none of the others
 * from counting. An answer naming another invoice, another order, another currency or fewer dollars is held when money
 * came on it, and no answer when none did (its sums read as written: decimal()). Its states: finished — money in, the
 * coin's amount in full — is paid; confirming, confirmed and sending are money in, waited for; waiting waits;
 * partially_paid (less than asked), finished for less of its coin than asked or for nothing, and a deposit sent again or
 * in the wrong coin (`parent_payment_id`, or `origin_type` REPEATED, in the answer or the notice — once it is more than
 * waiting or being confirmed, and not over with nothing on it) are held for support, as NOWPayments itself advises;
 * expired and failed are over — held when money came on them —, refunded is over; a state the shop does not know is asked
 * about again — held when money came on it. Held in any state but finished and partially_paid, NOWPayments confirmed
 * nothing (UnverifiedHold::Unknown; MoneyBack for another's refunded one). Money on it is any amount paid but nothing —
 * one it cannot read included. Paid, the others with money on them are said beside it (OnlineVerdict::$besides), for the
 * report group. Nothing heard yet, or every payment heard over, waits while the page takes money and closes after (a
 * notice that comes later still settles it). Its details kept on the payment (`payments.invoice`): the invoice's id, the
 * shop's reference for it, the dollars asked, the rate they were converted at (for the order's exact dollar price, what
 * it was worth at), and the coin the owner set. The invoice's id is the payment's reference, the paid payment's id once
 * paid; its page is shown at the order's own sum, the coin's amount NOWPayments' page's to show.
 */
final class NowPaymentsGateway implements SignedWebhook
{
    use OnlinePage;

    public const API = 'https://api.nowpayments.io/v1';

    /** Minutes the shop keeps an invoice's page: NOWPayments gives an invoice no end of its own. */
    public const PAGE_MINUTES = 60;

    /** The fiat currency invoices are asked in, as NOWPayments writes it. */
    public const CURRENCY = 'usd';

    /** The header NOWPayments signs its notices in. */
    public const SIGNATURE_HEADER = 'x-nowpayments-sig';

    /** Its own host, which a page it sends a customer to is on (GatewayHttp::page()). */
    private const HOST = 'nowpayments.io';

    /** An invoice's or a payment's id at NOWPayments (digits, in its examples): it goes in an address. */
    private const ID = '/^[A-Za-z0-9]{1,32}$/D';

    /** A notice's signature: HMAC-SHA512, in hex. */
    private const SIGNATURE = '/^[0-9a-f]{128}$/D';

    /** The longest notice read, in bytes: NOWPayments' are a few hundred; one far past that is nobody's to sign over. */
    private const NOTICE_MOST = 65_536;

    /** The decimals a coin's amounts are compared at — as many as a sum written as text may have —, and the dollars: cents. */
    private const COIN_SCALE = 30;
    private const USD_SCALE = 2;

    /**
     * What a payment of the invoice comes to for the shop's (state()): UNCONFIRMED and SENT_BACK are held too, NOWPayments
     * confirming nothing, or having given the money back.
     */
    private const PAID = 'paid';
    private const HELD = 'held';
    private const UNCONFIRMED = 'unconfirmed';
    private const SENT_BACK = 'sent-back';
    private const MONEY_IN = 'money-in';
    private const WAITING = 'waiting';
    private const OVER = 'over';
    private const UNKNOWN = 'unknown';

    /**
     * @param int $usdRate The Toman a dollar the owner set on the method; 0 for none (the shop's): only a payment the
     *                     shop asks no dollars of (one kept before the shop had rates) is converted at it here
     * @param string $coin The one coin its page asks for, by NOWPayments' ticker; '' for the customer's pick
     * @param string $webhookUrl The shop's address for NOWPayments' notices (Urls::paymentWebhook())
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly string $ipnSecret,
        private readonly int $usdRate,
        private readonly string $coin,
        private readonly string $webhookUrl,
        private readonly ClientInterface $http,
    ) {}

    /** The key a NOWPayments method's row is stored under (payment_methods.driver): its driver's. */
    public static function key(): string
    {
        return 'nowpayments';
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        [$usd, $rate] = $this->dollars($request) ?? throw new GatewayUnavailableException('The NOWPayments payment has no dollar amount to ask: switch «دلار آمریکا» on in «نرخ ارز», or set how many Toman a dollar is in the payment method');
        if (trim($this->ipnSecret) === '') {
            throw new GatewayUnavailableException('The NOWPayments method has no IPN secret (or it no longer decrypts): enter it again in the payment method');
        }
        if (!str_starts_with($request->callbackUrl, 'https://') || !str_starts_with($this->webhookUrl, 'https://')) {
            throw new GatewayUnavailableException('NOWPayments tells the shop which payment was made only by its notice, to an https address: APP_URL must start with https://');
        }
        $invoice = [
            'price_amount' => (float) $usd,
            'price_currency' => self::CURRENCY,
            'order_id' => $request->orderId,
            'order_description' => self::described($request),
            // Its notices to the shop's one address for NOWPayments; the customer back to the payment's own.
            'ipn_callback_url' => $this->webhookUrl,
            'success_url' => $request->callbackUrl,
            'cancel_url' => $request->callbackUrl,
            'partially_paid_url' => $request->callbackUrl,
        ];
        if ($this->coin !== '') {
            $invoice['pay_currency'] = $this->coin;
        }

        [$status, $answer] = $this->call('POST', '/invoice', ['json' => $invoice]);
        if ($status !== 200 && $status !== 201) {
            throw new GatewayUnavailableException(self::refusal('would not open an invoice', $status, $answer));
        }
        $id = GatewayHttp::id($answer['id'] ?? null, self::ID);
        $url = GatewayHttp::page($answer['invoice_url'] ?? null, self::HOST);
        if ($id === null || $url === null) {
            throw new GatewayUnavailableException(self::refusal('opened an invoice it did not describe', $status, $answer));
        }

        return new OnlineInvoice($url, OnlineInvoice::until(null, self::PAGE_MINUTES), $id, [
            'invoice_id' => $id,
            'ref' => $request->orderId,
            // What NOWPayments was asked for, and at what rate (an exact dollar price: what it was worth at): the rate may
            // change before it is paid.
            'usd' => $usd,
            'rate' => $rate,
            'coin' => $this->coin === '' ? null : $this->coin,
        ]);
    }

    /**
     * The dollars to ask NOWPayments and the rate they were converted at (an exact dollar price: what it was worth
     * at): the shop's ask (OnlineRequest) — or, a payment it asks no dollars of (one kept before the shop had rates), its
     * Toman at the method's own rate, a cent rounded up; null when it has none either.
     *
     * @return array{numeric-string, string|null}|null
     */
    private function dollars(OnlineRequest $request): ?array
    {
        if ($request->currency === Currency::USD && $request->currencyAmount !== null) {
            return [$request->currencyAmount, $request->currencyRate];
        }

        return $this->usdRate < NowPaymentsDriver::RATE_MIN ? null : [Money::dollars($request->amount, $this->usdRate), (string) $this->usdRate];
    }

    /**
     * What NOWPayments says of the invoice's payments its signed notices named, each asked by its id by itself: one paid
     * pays it — the others with money on them said beside it (besides()) —, then one to hold holds it, then
     * money in on one waits for it, then one not answered about (or in a state the shop does not know) is asked about
     * again; none heard yet, or every one over, waits while the page takes money.
     */
    public function check(Payment $payment): OnlineVerdict
    {
        $invoice = $payment->invoice ?? [];
        $id = $invoice['invoice_id'] ?? null;
        if (!is_string($id) || preg_match(self::ID, $id) !== 1) {
            throw new GatewayUnavailableException("Payment #{$payment->id} keeps no NOWPayments invoice id.");
        }

        $states = [];
        foreach (self::heard($invoice) as [$heard, $marks]) {
            try {
                $states[] = [$heard, ...$this->state($payment, $heard, $marks)];
            } catch (GatewayUnavailableException $e) {
                // One NOWPayments cannot answer about now keeps none of the others from counting.
                $states[] = [$heard, self::UNKNOWN, $e->detail];
            }
        }
        foreach ([self::PAID, self::HELD, self::UNCONFIRMED, self::SENT_BACK, self::MONEY_IN, self::UNKNOWN, self::WAITING] as $first) {
            foreach ($states as [$heard, $state, $said]) {
                if ($state === $first) {
                    return match ($state) {
                        self::PAID => OnlineVerdict::paid($heard, self::besides($payment, $heard, $states)),
                        self::HELD => throw new GatewayUnavailableException($said, held: true),
                        self::UNCONFIRMED => throw new GatewayUnavailableException($said, held: true, unverified: UnverifiedHold::Unknown),
                        self::SENT_BACK => throw new GatewayUnavailableException($said, held: true, unverified: UnverifiedHold::MoneyBack),
                        self::MONEY_IN => OnlineVerdict::waiting(moneyIn: true),
                        self::UNKNOWN => throw new GatewayUnavailableException($said),
                        default => OnlineVerdict::waiting(),
                    };
                }
            }
        }

        // Nothing heard yet, or every payment heard over: the customer may still pay on the page, in another coin.
        return self::whilePageOpen($payment);
    }

    /**
     * What NOWPayments has on the invoice besides its payment `$paid` that pays it: each other payment paid as well, to
     * hold, or with money in — the report group's to look at —; null for none. One not answered about now is no money
     * known: should it take some, its own notice finds the payment settled (OnlinePayments::hear()).
     *
     * @param list<array{string, string, string}> $states Each payment heard: its id, what it comes to, what was said
     */
    private static function besides(Payment $payment, string $paid, array $states): ?string
    {
        $others = [];
        foreach ($states as [$heard, $state, $said]) {
            if ($heard === $paid) {
                continue;
            }
            $others[] = match ($state) {
                self::PAID => "payment {$heard} was paid in full as well",
                self::HELD, self::UNCONFIRMED, self::SENT_BACK => $said,
                self::MONEY_IN => "payment {$heard} has money in, being confirmed",
                default => null,
            };
        }
        $others = array_values(array_filter($others, static fn(?string $other): bool => $other !== null));

        return $others === [] ? null : sprintf('NOWPayments has more on invoice %s than payment %s, which paid payment #%d: %s', (string) ($payment->invoice['invoice_id'] ?? '?'), $paid, $payment->id, implode('; ', $others));
    }

    /**
     * The notice NOWPayments sent, when signed with this method's IPN secret: the invoice it names — the payment's
     * reference — and the one of its payments it is about, to ask NOWPayments about (check()), with what marks it a
     * deposit sent again, if the notice does (marks()); none for a notice about no invoice's payment (a payout's). No
     * secret — or one of spaces alone, which would sign with none — believes nothing, and a body far past any notice
     * (NOTICE_MOST) is not read.
     */
    public function hear(string $body, array $headers): ?WebhookWord
    {
        $signature = strtolower(trim($headers[self::SIGNATURE_HEADER] ?? ''));
        if (trim($this->ipnSecret) === '' || strlen($body) > self::NOTICE_MOST || preg_match(self::SIGNATURE, $signature) !== 1) {
            return null;
        }
        try {
            $notice = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
            // Its numbers as the notice writes them, for the signature: as text they pass json_encode() untouched.
            $signed = json_decode(self::numbersKept($body), false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!$notice instanceof \stdClass || !$signed instanceof \stdClass || !$this->signs($signed, $signature)) {
            return null;
        }
        $invoice = GatewayHttp::id($notice->invoice_id ?? null, self::ID);
        $id = GatewayHttp::id($notice->payment_id ?? null, self::ID);
        if ($invoice === null || $id === null) {
            // Signed, but about no payment of an invoice: nothing of the shop's.
            return new WebhookWord(null, []);
        }

        // A deposit sent again as the notice marks it: kept with the id, since NOWPayments' answer may not say so.
        return new WebhookWord($invoice, ['payment_id' => $id] + self::marks($notice->parent_payment_id ?? null, $notice->origin_type ?? null), each: true);
    }

    /**
     * What marks a payment of the invoice a deposit sent again to its address, or in another coin than asked, as NOWPayments
     * writes it — its parent payment named (`parent_payment_id`, its id; '?' for one not written as an id), or its origin
     * said (`origin_type` REPEATED) —; none for one that is neither.
     *
     * @return array{parent_payment_id?: string, origin_type?: string}
     */
    private static function marks(mixed $parent, mixed $origin): array
    {
        $marks = [];
        if (!in_array($parent, [null, '', 0, '0', false], true)) {
            $marks['parent_payment_id'] = GatewayHttp::id($parent, self::ID) ?? '?';
        }
        if (is_string($origin) && strtoupper(trim($origin)) === 'REPEATED') {
            $marks['origin_type'] = 'REPEATED';
        }

        return $marks;
    }

    /**
     * Whether `$signature` is the notice's HMAC-SHA512 with the IPN secret, made as NOWPayments' documentation says: its
     * keys sorted at every depth, written as compact JSON — its numbers as the notice wrote them (numbersKept()). Its
     * examples write that JSON two ways — PHP's and Python's escape non-Latin letters and keep a list a list, Node.js's
     * leaves the letters as they are (the line and paragraph separators, U+2028 and U+2029, among them) and turns a list
     * into an object of its indexes —, so each is tried, every one compared in constant time.
     */
    private function signs(\stdClass $notice, string $signature): bool
    {
        $secret = trim($this->ipnSecret);
        $signed = false;
        $ways = [JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS];
        foreach ([false, true] as $listsAsObjects) {
            $sorted = self::sorted($notice, $listsAsObjects);
            foreach ($ways as $flags) {
                $json = json_encode($sorted, $flags);
                $json = is_string($json) ? preg_replace('/"\\\\u0000#(-?[0-9][0-9.eE+-]*)"/', '$1', $json) : null;
                // Every way compared, none skipped: how long it takes says nothing of which matched.
                $signed = (is_string($json) && hash_equals(hash_hmac('sha512', $json, $secret), $signature)) || $signed;
            }
        }

        return $signed;
    }

    /**
     * The notice's JSON with each number outside its strings made a string — NUL, `#` and the number as the notice wrote
     * it —, which signs() writes back as it was: PHP would write a float of its own way (1.234e-5 where the notice, as
     * JSON.stringify writes it, says 0.00001234), and the signature is over the notice's own.
     */
    private static function numbersKept(string $body): string
    {
        $kept = '';
        $length = strlen($body);
        for ($at = 0; $at < $length; $at++) {
            $char = $body[$at];
            if ($char === '"') {
                // A string, its escapes and all, as it is.
                $end = $at + 1;
                while ($end < $length && $body[$end] !== '"') {
                    $end += $body[$end] === '\\' ? 2 : 1;
                }
                $kept .= substr($body, $at, $end - $at + 1);
                $at = $end;
            } elseif (($char === '-' || ctype_digit($char)) && preg_match('/\G-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/', $body, $number, 0, $at) === 1) {
                $kept .= '"\u0000#' . $number[0] . '"';
                $at += strlen($number[0]) - 1;
            } else {
                $kept .= $char;
            }
        }

        return $kept;
    }

    /**
     * `$value` with every object's keys sorted, at every depth — as text, a list kept a list; or as the documentation's
     * Node.js example ends up writing them (`$listsAsObjects`): a list made an object of its indexes, and every object's
     * keys in JavaScript's order (jsOrder()).
     */
    private static function sorted(mixed $value, bool $listsAsObjects): mixed
    {
        if ($value instanceof \stdClass) {
            $fields = get_object_vars($value);
            if ($listsAsObjects) {
                $fields = self::jsOrder($fields);
            } else {
                ksort($fields, SORT_STRING);
            }

            return (object) array_map(static fn(mixed $field): mixed => self::sorted($field, $listsAsObjects), $fields);
        }
        if (!is_array($value)) {
            return $value;
        }
        $items = array_map(static fn(mixed $item): mixed => self::sorted($item, $listsAsObjects), $value);

        return $listsAsObjects ? (object) self::jsOrder($items) : $items;
    }

    /**
     * An object's fields in the order JSON.stringify writes them once sortObject() put them in its sorted order: the keys
     * that are array indexes ("0", "7", "10") first, by their number — JavaScript keeps those so whatever order they were
     * added in —, then the others sorted as text.
     *
     * @param array<array-key, mixed> $fields
     * @return array<array-key, mixed>
     */
    private static function jsOrder(array $fields): array
    {
        $index = static fn(int|string $key): bool => preg_match('/^(?:0|[1-9]\d{0,9})$/D', (string) $key) === 1 && (int) $key <= 4_294_967_294;
        $indexes = array_filter($fields, $index, ARRAY_FILTER_USE_KEY);
        $others = array_diff_key($fields, $indexes);
        ksort($indexes, SORT_NUMERIC);
        ksort($others, SORT_STRING);

        return $indexes + $others;
    }

    /**
     * What NOWPayments says of one payment of the invoice, asked by its id: what it comes to for the shop's payment, and
     * what to say of it — why it is held, or what NOWPayments said of a state the shop does not know. `$noticed`: what
     * its notices marked it (marks()), since the answer may not say it is a deposit sent again.
     *
     * @param array<string, string> $noticed
     * @return array{string, string}
     * @throws GatewayUnavailableException out of reach, or no answer it means
     */
    private function state(Payment $payment, string $id, array $noticed): array
    {
        [$status, $answer] = $this->call('GET', '/payment/' . $id, []);
        $named = GatewayHttp::id($answer['payment_id'] ?? null, self::ID);
        if ($status !== 200 || $named === null || $named !== $id) {
            throw new GatewayUnavailableException(self::refusal("did not say what came of payment {$id}", $status, $answer));
        }

        $state = $answer['payment_status'] ?? null;
        $asked = self::decimal($answer['pay_amount'] ?? null);
        $written = $answer['actually_paid'] ?? null;
        $paid = self::decimal($written);
        // Money came when it says some came — or says what cannot be read, which is never taken for nothing.
        $came = $paid === null ? $written !== null : bccomp($paid, '0', self::COIN_SCALE) > 0;
        $said = $paid ?? mb_substr((string) json_encode($written, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 40);
        $coin = is_string($answer['pay_currency'] ?? null) ? mb_substr($answer['pay_currency'], 0, 20) : '?';
        $other = self::forAnother($payment, $answer, $id);
        if ($other !== null) {
            // Not the payment's as it was asked: held when money came on it, saying what NOWPayments confirmed of it; with
            // none, no word on the payment at all.
            return [match (true) {
                in_array($state, ['finished', 'partially_paid'], true) => self::HELD,
                !$came && !in_array($state, ['confirming', 'confirmed', 'sending'], true) => self::UNKNOWN,
                $state === 'refunded' => self::SENT_BACK,
                default => self::UNCONFIRMED,
            }, $other];
        }
        $marks = self::marks($answer['parent_payment_id'] ?? null, $answer['origin_type'] ?? null) + $noticed;
        // A deposit sent again is never paid by itself: held once it came to something — waiting, or being confirmed, it
        // is that; over with nothing on it, or sent back, it is over.
        $coming = in_array($state, ['waiting', 'confirming', 'confirmed', 'sending'], true);
        $over = $state === 'refunded' || (in_array($state, ['expired', 'failed'], true) && !$came);
        if ($marks !== [] && !$coming && !$over) {
            return [in_array($state, ['finished', 'partially_paid'], true) ? self::HELD : self::UNCONFIRMED, sprintf('NOWPayments\' payment %s of invoice %s is a deposit sent again, or in another coin (of payment %s), %s: support decides on payment #%d', $id, (string) ($payment->invoice['invoice_id'] ?? '?'), $marks['parent_payment_id'] ?? '?', json_encode($state), $payment->id)];
        }

        return match ($state) {
            // Paid only when money came, and all the coin it asked: a finished payment of nothing is no payment.
            'finished' => $paid !== null && $came && $asked !== null && bccomp($asked, '0', self::COIN_SCALE) > 0 && bccomp($paid, $asked, self::COIN_SCALE) >= 0
                ? [self::PAID, '']
                : [self::HELD, sprintf('NOWPayments finished payment %s for less than it asked (%s of %s %s): support decides on payment #%d', $id, $said, $asked ?? '?', $coin, $payment->id)],
            'partially_paid' => [self::HELD, sprintf('NOWPayments\' payment %s was paid short (%s of %s %s): support decides on payment #%d', $id, $said, $asked ?? '?', $coin, $payment->id)],
            'confirming', 'confirmed', 'sending' => [self::MONEY_IN, ''],
            'waiting' => [self::WAITING, ''],
            'expired', 'failed' => $came
                ? [self::UNCONFIRMED, sprintf('NOWPayments\' payment %s is %s with money on it (%s %s): paid short, or late — support decides on payment #%d', $id, $state, $said, $coin, $payment->id)]
                : [self::OVER, ''],
            'refunded' => [self::OVER, ''],
            // A state of NOWPayments' own the shop does not know: money on it — a coin or network it calls wrong, say — is
            // support's; without, it is asked about again.
            default => $came
                ? [self::UNCONFIRMED, sprintf('NOWPayments said payment %s is in a state the shop does not know (%s) with money on it (%s %s): support decides on payment #%d', $id, GatewayHttp::said($state), $said, $coin, $payment->id)]
                : [self::UNKNOWN, self::refusal("said payment {$id} is in a state the shop does not know", $status, $answer + ['message' => is_string($state) ? $state : null])],
        };
    }

    /**
     * What is not the payment's in what NOWPayments says of one of its payments: another invoice, another order, another
     * currency or fewer dollars than asked — or the dollars and their currency not said at all —; null when all are its own.
     *
     * @param array<string, mixed> $answer
     */
    private static function forAnother(Payment $payment, array $answer, string $id): ?string
    {
        $asked = $payment->invoice ?? [];
        $invoice = GatewayHttp::id($answer['invoice_id'] ?? null, self::ID);
        $order = $answer['order_id'] ?? null;
        $currency = $answer['price_currency'] ?? null;
        $amount = self::decimal($answer['price_amount'] ?? null);
        $usd = is_string($asked['usd'] ?? null) ? $asked['usd'] : null;
        if ($invoice === null || $invoice !== ($asked['invoice_id'] ?? null)
            || ($order !== null && $order !== ($asked['ref'] ?? null))
            || !is_string($currency) || strtolower($currency) !== self::CURRENCY
            || $amount === null || $usd === null || bccomp($amount, $usd, self::USD_SCALE) < 0) {
            return sprintf(
                'NOWPayments said payment %s is of invoice %s, order %s, for %s %s — not payment #%d\'s invoice %s, order %s, %s %s',
                $id,
                json_encode($answer['invoice_id'] ?? null),
                json_encode($order, JSON_UNESCAPED_UNICODE),
                $amount ?? json_encode($answer['price_amount'] ?? null, JSON_UNESCAPED_UNICODE),
                is_string($currency) ? GatewayHttp::said($currency) : json_encode($currency),
                $payment->id,
                (string) ($asked['invoice_id'] ?? '?'),
                (string) ($asked['ref'] ?? '?'),
                $usd ?? '?',
                self::CURRENCY,
            );
        }

        return null;
    }

    /**
     * One call to NOWPayments with the merchant's key (Drivers\GatewayHttp): its HTTP status and its JSON object.
     *
     * @param array<string, mixed> $options
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or no key to call with
     */
    private function call(string $method, string $path, array $options): array
    {
        if ($this->apiKey === '') {
            throw new GatewayUnavailableException('The NOWPayments method has no API key (or it no longer decrypts): enter it again in the payment method');
        }

        return GatewayHttp::call($this->http, 'NOWPayments', $method, self::API . $path, $options, ['x-api-key' => $this->apiKey]);
    }

    /**
     * The invoice's payments NOWPayments' signed notices named, in the order heard, as the shop kept them (OnlinePayments::
     * hear()): each one's id, and what any notice of it marked it (marks()).
     *
     * @param array<string, mixed> $invoice
     * @return list<array{string, array<string, string>}>
     */
    private static function heard(array $invoice): array
    {
        $heard = $invoice['heard'] ?? null;
        $payments = [];
        foreach (is_array($heard) && array_is_list($heard) ? $heard : [] as $word) {
            $id = is_array($word) ? GatewayHttp::id($word['payment_id'] ?? null, self::ID) : null;
            if ($id === null) {
                continue;
            }
            $marks = self::marks($word['parent_payment_id'] ?? null, $word['origin_type'] ?? null);
            $at = array_search($id, array_column($payments, 0), true);
            if ($at === false) {
                $payments[] = [$id, $marks];
            } else {
                $payments[$at][1] += $marks;
            }
        }

        return $payments;
    }

    /**
     * The invoice's description at NOWPayments, in Latin letters alone — «Order #12» for the shop's «سفارش #12» —: the
     * notice it sends back is signed over its JSON, which its documentation's examples write other letters in two ways.
     */
    private static function described(OnlineRequest $request): string
    {
        return preg_match('/#(\d+)/', $request->description, $number) === 1 ? 'Order #' . $number[1] : $request->orderId;
    }

    /**
     * A sum as NOWPayments writes one — a number, or its digits —, as bcmath reads it; null for anything else. A number
     * read as a float is its fewest decimals that read back as that float — 33.33 as its answer wrote it, never the
     * 33.329999999999998 the float holds, which would compare short of 33.33.
     */
    private static function decimal(mixed $value): ?string
    {
        if (is_float($value)) {
            if (!is_finite($value) || $value < 0) {
                return null;
            }
            for ($places = 0; $places < self::COIN_SCALE; $places++) {
                $text = sprintf('%.' . $places . 'F', $value);
                if ((float) $text === $value) {
                    return $text;
                }
            }

            return sprintf('%.' . self::COIN_SCALE . 'F', $value);
        }

        return match (true) {
            is_int($value) => $value >= 0 ? (string) $value : null,
            is_string($value) && preg_match('/^\d{1,20}(?:\.\d{1,30})?$/D', $value) === 1 => $value,
            default => null,
        };
    }

    /**
     * A log line of what NOWPayments said: the HTTP status, its code and message cut short, and what they mean for the
     * merchant.
     *
     * @param array<string, mixed> $answer
     */
    private static function refusal(string $what, int $status, array $answer): string
    {
        $code = is_string($answer['code'] ?? null) ? mb_substr($answer['code'], 0, 64) : null;
        $said = GatewayHttp::said($answer['message'] ?? null);
        $meaning = match (true) {
            $status === 401 || $status === 403 || $code === 'INVALID_API_KEY' => ' — the API key is wrong or switched off: set the one NOWPayments\' dashboard shows (Settings › Payments) in the payment method',
            $status === 404 => ' — NOWPayments knows no such payment under this key: was the key changed to another account\'s?',
            $status === 429 => ' — too many requests just now',
            $status === 400 && preg_match('/minim|too small|less than/i', $said) === 1 => ' — less than the least NOWPayments takes for the coin: raise the method\'s least amount',
            $status === 400 => ' — a field NOWPayments would not take: the method\'s coin unknown or not switched on in its dashboard, or an amount out of its bounds',
            default => '',
        };

        return "NOWPayments {$what} (HTTP {$status}" . ($code === null ? '' : ", {$code}") . ')' . ($said === '' ? '' : ": {$said}") . $meaning;
    }
}
