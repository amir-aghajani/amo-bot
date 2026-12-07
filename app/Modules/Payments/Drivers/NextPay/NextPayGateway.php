<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\NextPay;

use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Drivers\OnlinePage;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use GuzzleHttp\ClientInterface;

/**
 * A NextPay method's gateway, on its direct web service (nextpay.org/nx/docs; the gateway's api_key in each call's form
 * body, as its samples send it): a token is asked in Toman — `currency` IRT, its default, said all the same — for the
 * shop's order id (token: -1 issued, with its `trans_id`), and the customer sent to its page (payment/<trans_id>) and on
 * to the bank's, then back to the shop's callback address in their browser (GET, with trans_id, order_id and amount —
 * only a reason to ask). What came of it is verify's word — its one call about a transaction, which confirms and
 * inquires at once —, only in an answer of HTTP 2xx (any other is no word, asked again): 0 paid (for the shop's order and
 * the amount asked, or up to NextPay's highest fee above it — held otherwise), -1 not paid yet while its page takes money
 * and closed after, -3 still at the bank, -2 or -4 refused or cancelled; -24 another amount (never verified: its money
 * goes back, UnverifiedHold::MoneyBack), and -25 or -49 (done before, repeated — what either means on a verify is not
 * documented: UnverifiedHold::Unknown) held for support, their notes saying so. A payment not verified within 10
 * minutes is handed back to the payer by NextPay, so no `auto_verify`: the shop verifies at the customer's return and on
 * its own asks (Tasks\OnlinePaymentsTask) — at the open pace until those 10 minutes are over for a payment made in its
 * page's last moment (`ask_until`). No test service. Its details kept on the payment (`payments.invoice`): the
 * transaction's id, the order id, the Toman it was asked for and `ask_until`. The transaction's id is its reference until
 * it is paid, then Shaparak's (`Shaparak_Ref_Id`).
 */
final class NextPayGateway implements OnlineGateway
{
    use OnlinePage;

    public const API = 'https://nextpay.org/nx/gateway';
    public const TOKEN = '/token';
    public const VERIFY = '/verify';
    public const PAYMENT = '/payment/';

    /**
     * Minutes the shop keeps a page: NextPay says nothing of a token's life — only that money not verified within 10
     * minutes goes back to the payer —, and the shop asks every few minutes while a page is open.
     */
    public const PAGE_MINUTES = 20;

    /** Minutes NextPay gives the shop to verify a payment before it hands the money back to the payer. */
    public const VERIFY_MINUTES = 10;

    /** Minutes past those the shop still asks at the open pace: the bank's word may reach NextPay a little late. */
    public const ASK_SPARE_MINUTES = 2;

    /** NextPay's highest fee, Toman (1% under 80,000 Toman, 800 above): the most a paid amount may be over the one asked. */
    public const FEE_MOST = 800;

    /** The currency every amount is sent in: Toman. */
    private const CURRENCY = 'IRT';

    /** The most of a description NextPay takes (-64 past it). */
    private const DESCRIPTION_MAX = 150;

    /** A transaction's id at NextPay: a UUID in its documentation, held to what an address's path takes. */
    private const TRANSACTION = '/^[A-Za-z0-9-]{8,64}$/D';

    /** token: issued. */
    private const ISSUED = -1;

    /** verify's words: paid (now, or before: it is NextPay's inquiry too), not paid yet, still at the bank, refused or cancelled. */
    private const PAID = 0;
    private const NOT_YET = -1;
    private const AT_BANK = -3;
    private const NOT_PAID = [-2, -4];

    /** verify: the amount is not the transaction's. */
    private const OTHER_AMOUNT = -24;

    /** verify: done before and not to be sent again (-25), a repeated transaction (-49) — on a verify, undocumented. */
    private const DONE_BEFORE = [-25, -49];

    public function __construct(
        private readonly string $apiKey,
        private readonly ClientInterface $http,
    ) {}

    /** The key a NextPay method's row is stored under (payment_methods.driver): its driver's. */
    public static function key(): string
    {
        return 'nextpay';
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        [$status, $answer] = $this->call(self::TOKEN, [
            'order_id' => $request->orderId,
            'amount' => $request->amount,
            'currency' => self::CURRENCY,
            'callback_uri' => $request->callbackUrl,
            'payer_desc' => mb_substr($request->description, 0, self::DESCRIPTION_MAX),
        ]);
        $id = $answer['trans_id'] ?? null;
        if (self::code($answer) !== self::ISSUED || !is_string($id) || preg_match(self::TRANSACTION, $id) !== 1) {
            throw new GatewayUnavailableException(self::refusal('would not issue a token', $status, $answer));
        }

        $until = OnlineInvoice::until(null, self::PAGE_MINUTES);

        return new OnlineInvoice(self::API . self::PAYMENT . $id, $until, $id, [
            'trans_id' => $id,
            'order_id' => $request->orderId,
            'amount' => $request->amount,
            // Asked at the open pace until NextPay's minutes to verify a payment made as its page closes are over.
            OnlinePaymentsTask::ASK_UNTIL => $until->getTimestamp() + (self::VERIFY_MINUTES + self::ASK_SPARE_MINUTES) * 60,
        ]);
    }

    public function check(Payment $payment): OnlineVerdict
    {
        $invoice = $payment->invoice ?? [];
        $id = $invoice['trans_id'] ?? null;
        $orderId = $invoice['order_id'] ?? null;
        $amount = $invoice['amount'] ?? null;
        if (!is_string($id) || preg_match(self::TRANSACTION, $id) !== 1 || !is_string($orderId) || !is_int($amount)) {
            throw new GatewayUnavailableException("Payment #{$payment->id} keeps no NextPay transaction, order id and amount.");
        }

        [$status, $answer] = $this->call(self::VERIFY, ['trans_id' => $id, 'amount' => $amount, 'currency' => self::CURRENCY]);
        $code = self::code($answer);
        // Only an answer that is one says anything: a failed call's body is never paid, closed nor held.
        if ($status < 200 || $status >= 300) {
            throw new GatewayUnavailableException(self::refusal("did not say what came of transaction {$id}", $status, $answer));
        }

        return match (true) {
            $code === self::PAID => self::paid($payment, $id, $orderId, $amount, $status, $answer),
            // Not paid: maybe not yet — the customer may still be on its page or the bank's.
            $code === self::NOT_YET => self::whilePageOpen($payment),
            $code === self::AT_BANK => OnlineVerdict::waiting(),
            in_array($code, self::NOT_PAID, true) => OnlineVerdict::closed(),
            // Not verified: NextPay hands its money back to the payer once its 10 minutes are over.
            $code === self::OTHER_AMOUNT => throw new GatewayUnavailableException(self::refusal("would not verify transaction {$id} for payment #{$payment->id}'s amount, so its money goes back to the payer", $status, $answer), held: true, unverified: UnverifiedHold::MoneyBack),
            // Perhaps verified by an earlier call whose answer never came back, perhaps not: support looks at NextPay's panel.
            in_array($code, self::DONE_BEFORE, true) => throw new GatewayUnavailableException(self::refusal("would not verify transaction {$id} of payment #{$payment->id}, with a code its documentation does not explain on a verify; check the transaction in NextPay's panel", $status, $answer), held: true, unverified: UnverifiedHold::Unknown),
            default => throw new GatewayUnavailableException(self::refusal("did not say what came of transaction {$id}", $status, $answer)),
        };
    }

    /**
     * Money in: paid for the shop's own order and its amount, or up to FEE_MOST more — NextPay's fee its merchant has the
     * payer pay —, with Shaparak's reference (the transaction's id when it gives none). Another order, less, or more than
     * that fee could be, is held.
     *
     * @param array<string, mixed> $answer
     */
    private static function paid(Payment $payment, string $id, string $orderId, int $amount, int $status, array $answer): OnlineVerdict
    {
        $order = $answer['order_id'] ?? null;
        $paid = GatewayHttp::whole($answer['amount'] ?? null);
        $otherOrder = array_key_exists('order_id', $answer) && (!(is_string($order) || is_int($order)) || (string) $order !== $orderId);
        $otherAmount = array_key_exists('amount', $answer) && ($paid === null || $paid < $amount || $paid > $amount + self::FEE_MOST);
        if ($otherOrder || $otherAmount) {
            throw new GatewayUnavailableException(self::refusal(sprintf('said transaction %s was paid for order %s and %s Toman, not payment #%d\'s %s and %d (%d at most with NextPay\'s fee)', $id, json_encode($order), json_encode($answer['amount'] ?? null), $payment->id, $orderId, $amount, $amount + self::FEE_MOST), $status, $answer), held: true);
        }
        $reference = $answer['Shaparak_Ref_Id'] ?? null;

        return OnlineVerdict::paid((is_string($reference) && $reference !== '') || is_int($reference) ? (string) $reference : $id);
    }

    /**
     * One call to NextPay with the gateway's api_key in its form body: its HTTP status and its JSON object (empty for
     * anything else).
     *
     * @param array<string, int|string> $body
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or no key to call with
     */
    private function call(string $path, array $body): array
    {
        if ($this->apiKey === '') {
            throw new GatewayUnavailableException('The NextPay method has no API key (or it no longer decrypts): enter it again in the payment method');
        }

        return GatewayHttp::call($this->http, 'NextPay', 'POST', self::API . $path, ['form_params' => ['api_key' => $this->apiKey] + $body]);
    }

    /**
     * Its answer's code (-1, 0, -33…) — a number, or its digits as a string —; null for none.
     *
     * @param array<string, mixed> $answer
     */
    private static function code(array $answer): ?int
    {
        $code = $answer['code'] ?? null;

        return match (true) {
            is_int($code) => $code,
            is_string($code) && preg_match('/^-?\d{1,4}$/D', $code) === 1 => (int) $code,
            default => null,
        };
    }

    /**
     * A log line of what NextPay said: the HTTP status, its code, and what the code means for the merchant.
     *
     * @param array<string, mixed> $answer
     */
    private static function refusal(string $what, int $status, array $answer): string
    {
        $code = self::code($answer);
        $meaning = match ($code) {
            -20, -33, -35, -39, -47 => ' — the API key is wrong: set the one NextPay\'s panel shows for this gateway in the payment method',
            -40 => ' — the API key is blocked at NextPay: see its panel or its support',
            -24 => ' — an amount NextPay would not take for it',
            -30 => ' — less than NextPay takes in one payment',
            -27, -36 => ' — NextPay would not take the order id',
            -32, -73 => ' — NextPay would not take the shop\'s callback address: is the shop\'s address (APP_URL) the site the gateway was made for at NextPay, and not too long?',
            -37, -38 => ' — NextPay knows no such transaction under this API key: was the key changed to another gateway\'s?',
            -25 => ' — NextPay says the transaction was done before and cannot be sent again',
            -49 => ' — NextPay says the transaction is a repeated one',
            -31, -48, -50, -51, -52 => ' — the merchant\'s account or gateway at NextPay is not set up or approved yet: see its panel or its support',
            -42, -43, -44, -45, -72 => ' — NextPay\'s payment system is in trouble or switched off just now',
            -64 => ' — NextPay would not take the description',
            default => '',
        };

        return "NextPay {$what} (HTTP {$status}" . ($code === null ? '' : ", code {$code}") . ')' . $meaning;
    }
}
