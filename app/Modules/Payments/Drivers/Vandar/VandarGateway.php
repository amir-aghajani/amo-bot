<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Vandar;

use App\Modules\Payments\Contracts\SingleUsePage;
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
use Psr\Log\LoggerInterface;

/**
 * A Vandar method's gateway, on its IPG API v4 (the gateway's API key in each call's body): a payment is sent in Rial
 * (send) for a token and the customer led to the bank's page (v4/<token>) — through a page on the shop's own address,
 * since Vandar opens it only for a referrer on the gateway's domain (OnlineRequest::viaShop()); the bank's address may
 * be used once, as its v3 docs say and v4's do not deny (Contracts\SingleUsePage) —, then back to the shop's callback
 * address in their browser (`token` and `payment_status` in the query: only a reason to ask). What came of it is
 * transaction's word, asked as often as needed: 1 paid and awaiting the shop's verify — its amount held to the
 * payment's first, then confirmed by verify, which Vandar answers once —, 2 verified before (paid), 3 expired and 4
 * failed (closed: the customer pays again on a new token — or, after a 1 whose verify failed, held as money going back,
 * as is one verify itself calls expired), 0 not paid — yet, while its page takes money; closed after. Any other refusal
 * of the token (the way it may say one is not paid yet, which it does not write down) waits while its page takes money
 * and is never the payment's end after: the poll task's late hours decide. Vandar keeps a paid one for the shop's
 * verify VERIFY_MINUTES — counted from its send or from the customer reaching the bank's page, its docs say both —,
 * then gives the money back: the shop asks at the open page's pace until both have passed, and a margin (`ask_until`,
 * Tasks\OnlinePaymentsTask::ASK_UNTIL). Paid, its amount — the fee on top when the gateway has the customer pay it — is
 * held to the payment's (held for support otherwise, never verified for another); another factor number is only logged,
 * the token binding the payment. Its details kept on the payment (`payments.invoice`): the token, the Rial it was sent
 * for, the payment's id at Vandar (its factor number), the bank's page and `ask_until`. The token is the payment's
 * reference until it is paid, then Vandar's transId; its page — the shop's, leading on to the bank's — is shown at the
 * order's sum.
 */
final class VandarGateway implements SingleUsePage
{
    use OnlinePage;

    public const API = 'https://ipg.vandar.io/api/v4';
    public const SEND = '/send';
    public const TRANSACTION = '/transaction';
    public const VERIFY = '/verify';
    public const START = 'https://ipg.vandar.io/v4/';

    /** Minutes the shop keeps a page. */
    public const PAGE_MINUTES = 20;

    /**
     * Minutes Vandar keeps a paid payment for the shop's verify before giving the money back: from its send, or from the
     * customer reaching the bank's page — its docs say both, so the shop asks often until PAGE_MINUTES and these past the
     * send (`ask_until`): the last moment either reading allows.
     */
    public const VERIFY_MINUTES = 20;

    /** Minutes past those the shop still asks at the open pace: the bank's word may reach Vandar a little late. */
    public const ASK_SPARE_MINUTES = 2;

    /** The longest callback address Vandar takes: "less than 255 characters", a server error past it. */
    public const CALLBACK_MOST = 254;

    /** A payment's token at Vandar: letters and digits, of a length it does not fix. */
    private const TOKEN = '/^[A-Za-z0-9]{4,128}$/D';

    /** The most of the order's line a send carries. */
    private const DESCRIPTION_MAX = 255;

    /** Its answers' `status`: done. */
    private const DONE = 1;

    /** transaction's codes: not a payment it can say anything of, awaiting the shop's verify, verified before, expired, failed. */
    private const WRONG = 0;
    private const AWAITING = 1;
    private const VERIFIED_BEFORE = 2;
    private const EXPIRED = 3;
    private const FAILED = 4;

    public function __construct(
        private readonly string $apiKey,
        private readonly ClientInterface $http,
        private readonly LoggerInterface $logger,
    ) {}

    /** The key a Vandar method's row is stored under (payment_methods.driver): its driver's. */
    public static function key(): string
    {
        return 'vandar';
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        if (strlen($request->callbackUrl) > self::CALLBACK_MOST) {
            throw new GatewayUnavailableException(sprintf('The shop\'s callback address is %d characters, more than the %d Vandar takes: the shop\'s address (APP_URL) is too long for it', strlen($request->callbackUrl), self::CALLBACK_MOST));
        }
        $rial = $request->amount * 10;
        [$status, $answer] = $this->call(self::SEND, [
            'amount' => $rial,
            'callback_url' => $request->callbackUrl,
            'factorNumber' => $request->orderId,
            'description' => mb_substr($request->description, 0, self::DESCRIPTION_MAX),
        ]);
        $token = GatewayHttp::id($answer['token'] ?? null, self::TOKEN);
        if ($status < 200 || $status >= 300 || GatewayHttp::code($answer['status'] ?? null) !== self::DONE || $token === null) {
            throw new GatewayUnavailableException(self::refusal('would not open a payment', $status, $answer));
        }

        return new OnlineInvoice($request->viaShop(), OnlineInvoice::until(null, self::PAGE_MINUTES), $token, [
            'token' => $token,
            'amount' => $rial,
            'order' => $request->orderId,
            // The bank's own page, which the shop's page leads on to.
            'page' => self::START . $token,
            // Asked at the open page's pace until Vandar's verify window has passed on either reading of it.
            OnlinePaymentsTask::ASK_UNTIL => now()->addMinutes(self::PAGE_MINUTES + self::VERIFY_MINUTES + self::ASK_SPARE_MINUTES)->getTimestamp(),
        ]);
    }

    public function check(Payment $payment): OnlineVerdict
    {
        $invoice = $payment->invoice ?? [];
        $token = GatewayHttp::id($invoice['token'] ?? null, self::TOKEN);
        $rial = $invoice['amount'] ?? null;
        if ($token === null || !is_int($rial)) {
            throw new GatewayUnavailableException("Payment #{$payment->id} keeps no Vandar token and amount.");
        }

        [$status, $answer] = $this->call(self::TRANSACTION, ['token' => $token]);
        // A server's error is no word of the payment, whatever its body says.
        if ($status < 500 && GatewayHttp::code($answer['status'] ?? null) === self::DONE) {
            return match (GatewayHttp::code($answer['code'] ?? null)) {
                self::AWAITING => self::confirming(fn(): OnlineVerdict => $this->verify($payment, $token, $rial, $status, $answer)),
                self::VERIFIED_BEFORE => $this->paid($payment, $token, $rial, $status, $answer),
                // The customer pays again on a new token: Vandar's page opens once.
                self::EXPIRED, self::FAILED => self::wentBack($payment, self::refusal("said token {$token} was paid, and never verified it: its money goes back to the payer", $status, $answer)),
                self::WRONG => self::whilePageOpen($payment),
                default => throw new GatewayUnavailableException(self::refusal("did not say what came of token {$token}", $status, $answer)),
            };
        }
        // A refusal of the token, in Vandar's own form (a number its `status`) — the way it may say one is not paid yet,
        // which it does not write down —, unless it is of the key or this server's IP (the merchant's to put right): not
        // yet while its page takes money; after, never the payment's end — it is asked again, and the task's late hours decide.
        if (in_array($status, [200, 400, 422], true) && GatewayHttp::code($answer['status'] ?? null) !== null && !self::aboutAccess($answer) && $payment->link_expires_at?->isFuture() === true) {
            return OnlineVerdict::waiting();
        }

        throw new GatewayUnavailableException(self::refusal("did not say what came of token {$token}", $status, $answer));
    }

    /**
     * Paid and awaiting the shop's word: its amount held to the payment's first (short(): held unverified — verify is
     * answered once, and money it confirms Vandar never gives back), then confirmed by verify — so one verified before (2)
     * is paid on what transaction said, and one past Vandar's window (3) is held: its money came in, by transaction's own
     * word, and goes back to the customer. Anything else (it said the result was given before — of a payment verified, or
     * failed) is asked again later: transaction says which.
     *
     * @param array<string, mixed> $transaction transaction's answer
     */
    private function verify(Payment $payment, string $token, int $rial, int $status, array $transaction): OnlineVerdict
    {
        $this->short($payment, $token, $rial, $status, $transaction, verified: false);

        [$status, $answer] = $this->call(self::VERIFY, ['token' => $token]);

        return match ($status >= 500 ? null : GatewayHttp::code($answer['status'] ?? null)) {
            // What verify leaves out, transaction said.
            self::DONE => $this->paid($payment, $token, $rial, $status, $answer + $transaction),
            self::VERIFIED_BEFORE => $this->paid($payment, $token, $rial, $status, $transaction),
            self::EXPIRED => throw new GatewayUnavailableException(self::refusal("would not verify token {$token}, its time to be verified over: it was paid, and its money goes back to the payer", $status, $answer), held: true, unverified: UnverifiedHold::MoneyBack),
            default => throw new GatewayUnavailableException(self::refusal("would not verify token {$token} it said awaited the shop's verify", $status, $answer)),
        };
    }

    /**
     * Money in, verified, as `$answer` describes it: paid with Vandar's transId as its reference — held for support when
     * it was for less than asked or for more than the fee Vandar names on top (short()). Another factor number than the
     * payment's is only logged: the token, the payment's own, binds it, and Vandar may write the number its own way.
     *
     * @param array<string, mixed> $answer
     */
    private function paid(Payment $payment, string $token, int $rial, int $status, array $answer): OnlineVerdict
    {
        $this->short($payment, $token, $rial, $status, $answer, verified: true);
        $other = self::otherFactor($payment, $answer);
        if ($other !== null) {
            $this->logger->warning('Vandar verified token {token} of payment #{id} for its amount under {other}: paid all the same, the token being the payment\'s own', ['token' => $token, 'id' => $payment->id, 'other' => $other]);
        }

        return OnlineVerdict::paid(GatewayHttp::id($answer['transId'] ?? null, GatewayHttp::REFERENCE) ?? $token);
    }

    /**
     * Holds the payment for support when `$answer` says it was paid less than `$rial`, more than the fee Vandar names on
     * top, or names no amount it can read (covers()): never the shop's to take as this payment. `$verified`: whether
     * Vandar has verified it — if not, it never will be by the shop, and Vandar gives the money back after its window
     * (UnverifiedHold::MoneyBack: support's note says so). Another factor number is said beside it, never a hold by itself.
     *
     * @param array<string, mixed> $answer
     * @throws GatewayUnavailableException held
     */
    private function short(Payment $payment, string $token, int $rial, int $status, array $answer, bool $verified): void
    {
        $paid = self::rial($answer['amount'] ?? null);
        if (self::covers($paid, $rial, $answer)) {
            return;
        }
        $what = sprintf(
            $verified ? 'verified token %s for %s Rial, not payment #%d\'s %d%s%s' : 'says token %s was paid %s Rial, not payment #%d\'s %d%s%s',
            $token,
            $paid === null ? (string) json_encode($answer['amount'] ?? null) : (string) $paid,
            $payment->id,
            $rial,
            ($other = self::otherFactor($payment, $answer)) === null ? '' : ", under {$other}",
            $verified ? '' : ': it was not verified, so Vandar gives the money back to the customer once its verify window has passed',
        );

        // Never verified, its money goes back: support's note says so, never that Vandar confirmed it.
        throw new GatewayUnavailableException(self::refusal($what, $status, $answer), held: true, unverified: $verified ? null : UnverifiedHold::MoneyBack);
    }

    /**
     * Another factor number than the payment's, as `$answer` names it ("factor number amo-…, not its amo-…"); null for
     * the payment's own or none.
     *
     * @param array<string, mixed> $answer
     */
    private static function otherFactor(Payment $payment, array $answer): ?string
    {
        $factor = $answer['factorNumber'] ?? null;
        $order = $payment->invoice['order'] ?? null;
        if (!(is_string($factor) || is_int($factor)) || (string) $factor === '' || !is_string($order) || (string) $factor === $order) {
            return null;
        }

        return sprintf('factor number %s, not its %s', GatewayHttp::said((string) $factor), $order);
    }

    /**
     * Whether `$paid` Rial pays `$rial`: the sum itself, or more by no more than the fees Vandar names (`wage`,
     * `shaparakWage`) — the customer paying them on top, as its gateway may be set — or by any when it names none.
     *
     * @param array<string, mixed> $answer
     */
    private static function covers(?int $paid, int $rial, array $answer): bool
    {
        if ($paid === null || $paid < $rial) {
            return false;
        }
        $wage = self::rial($answer['wage'] ?? null);
        $shaparak = self::rial($answer['shaparakWage'] ?? null);

        return $paid === $rial || ($wage === null && $shaparak === null) || $paid - $rial <= ($wage ?? 0) + ($shaparak ?? 0);
    }

    /**
     * One call to Vandar's IPG with the gateway's key in its body: its HTTP status and its JSON object (empty for anything
     * else).
     *
     * @param array<string, mixed> $body
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or no key to call with
     */
    private function call(string $path, array $body): array
    {
        if ($this->apiKey === '') {
            throw new GatewayUnavailableException('The Vandar method has no API key (or it no longer decrypts): enter it again in the payment method');
        }

        return GatewayHttp::call($this->http, 'Vandar', 'POST', self::API . $path, ['json' => ['api_key' => $this->apiKey] + $body]);
    }

    /** A sum in Rial as Vandar writes one — 10000, "10000" or "1000.00" —; null for anything else. */
    private static function rial(mixed $value): ?int
    {
        return GatewayHttp::whole($value) ?? (is_string($value) && preg_match('/^(\d{1,15})\.0+$/D', $value, $match) === 1 ? (int) $match[1] : null);
    }

    /**
     * Its refusal's words: its `message` and its `errors` (a list of sentences), as one line.
     *
     * @param array<string, mixed> $answer
     */
    private static function words(array $answer): string
    {
        $errors = is_array($answer['errors'] ?? null) ? $answer['errors'] : [];
        $words = array_values(array_unique(array_filter([$answer['message'] ?? null, ...array_values($errors)], static fn(mixed $words): bool => is_string($words) && $words !== '')));

        return implode('; ', $words);
    }

    /**
     * Whether a refusal is of the key or of this server's IP (its words name `api_key` or `IP`, as Vandar's do): the
     * merchant's to put right.
     *
     * @param array<string, mixed> $answer
     */
    private static function aboutAccess(array $answer): bool
    {
        return preg_match('/api[ _-]?key|\bIP\b/i', self::words($answer)) === 1;
    }

    /**
     * A log line of what Vandar said: the HTTP status, its code, its words cut short, and what they mean for the merchant.
     *
     * @param array<string, mixed> $answer
     */
    private static function refusal(string $what, int $status, array $answer): string
    {
        $code = $answer['code'] ?? null;
        $code = is_string($code) || is_int($code) ? (string) $code : null;
        $words = self::words($answer);
        $meaning = match (true) {
            $code === 'IPG_TRANSACTION_AMOUNT_LIMIT_EXCEEDED' => ' — more than one payment may be at the business\'s level at Vandar: raise the level there, or lower the method\'s most',
            $code === 'IPG_DAILY_TRANSACTION_COUNT_LIMIT_EXCEEDED' => ' — the business\'s daily count of payments at Vandar is reached',
            $code === 'IPG_DAILY_TRANSACTION_AMOUNT_LIMIT_EXCEEDED' => ' — the business\'s daily total at Vandar is reached',
            preg_match('/api[ _-]?key/i', $words) === 1, $status === 401 => ' — the API key is wrong: set the one Vandar\'s dashboard shows in the payment method',
            preg_match('/\bIP\b/', $words) === 1, $status === 403 => ' — this server\'s outgoing IP is not the one registered for the gateway at Vandar',
            preg_match('/callback|آدرس بازگشتی/iu', $words) === 1 => ' — the shop\'s address (APP_URL) is not on the domain registered for the gateway at Vandar',
            // Its least amount's own words ("amount نباید کوچکتر از 1000 باشد"), never any refusal naming the amount.
            preg_match('/amount\S*\s+نباید\s+(کوچکتر|کمتر)|amount\b[^;]*\b(at least|minimum)\b/iu', $words) === 1 => ' — less than Vandar takes in one payment (1,000 Rial: 100 Toman)',
            $status === 429 => ' — too many requests just now',
            default => '',
        };

        return "Vandar {$what} (HTTP {$status}" . ($code === null ? '' : ", code {$code}") . ')' . ($words === '' ? '' : ': ' . GatewayHttp::said($words)) . $meaning;
    }
}
