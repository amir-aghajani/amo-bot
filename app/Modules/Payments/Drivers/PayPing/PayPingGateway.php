<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\PayPing;

use App\Modules\Payments\Contracts\NamingReturn;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Drivers\OnlinePage;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\PaymentInitiation;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Support\Money;
use GuzzleHttp\ClientInterface;

/**
 * A PayPing method's gateway, on its v3 API with the merchant's token as a Bearer: a payment is made in Toman (`POST
 * /v3/pay`, the shop's order id its `clientRefId`) and the customer sent to its page, then back to the shop's callback
 * address — their browser posts `status`, `errorCode` and `data`, a JSON text whose `paymentRefId` (on a paid try) is
 * what verify takes: the callback keeps it on the payment when its `paymentCode` is the payment's (Contracts\
 * NamingReturn — asked without it too, by the report: never OnlineVerdict::$unasked), never believing it — only verify's
 * answer is. What came of it is asked of its report (`GET /v3/report/{code}`, which needs the token's read permission):
 * 0 not paid yet, 5 paid and waiting for the shop's verify, 15 or 25 paid and verified, 10 failed, 20 or 30 given back.
 * Money in is confirmed by verify (`POST /v3/pay/verify`) — PayPing hands the customer's money back unless it is
 * verified within 10 minutes, so the shop asks at the open pace until those are over for a payment made as its page
 * closes (`ask_until`, Tasks\OnlinePaymentsTask) — with a reference a return kept, the latest first, then the paid try's
 * the report names (`tries[].id`, assumed to be the same `paymentRefId`): one it refuses gives way to the next. 200
 * paid now, a 409 of code 110 or a 4xx of code 123 verified before (both paid, the amount and the order id held to the
 * shop's — of one before that names no amount, the report's), 202 or 502 or code 155 still being confirmed (money in),
 * 137 another amount (held). With no report to read (a 403: the token lacks the read permission), a reference a return
 * kept is verified all the same, verify's answer then naming the payment; its 121 (no successful payment) is not paid.
 * Its server abroad (api.payping.io) is the same service: a payment is asked of whichever the method calls now. Its
 * details kept on the payment (`payments.invoice`): the payment code, the Toman asked, PayPing's fee when its merchant
 * has the customer pay it (`fee`, Toman), the order id sent, `ask_until`, and the references returns named (`heard`).
 * The payment code is the payment's reference until it is paid; then the paid try's reference (`paymentRefId`) is.
 */
final class PayPingGateway implements NamingReturn
{
    use OnlinePage;

    public const LIVE = 'https://api.payping.ir';
    public const ABROAD = 'https://api.payping.io';
    public const PAY = '/v3/pay';
    public const VERIFY = '/v3/pay/verify';
    public const REPORT = '/v3/report/';
    public const START = '/v3/pay/start/';

    /** Minutes the shop keeps a page: PayPing says nothing of its own limit. */
    public const PAGE_MINUTES = 20;

    /** Minutes PayPing gives the shop to verify a payment before it hands the money back to the payer. */
    public const VERIFY_MINUTES = 10;

    /** Minutes past those the shop still asks at the open pace: the bank's word may reach PayPing a little late. */
    public const ASK_SPARE_MINUTES = 2;

    /** A payment code at PayPing: a ULID or hex in its examples, a uuid in its description. */
    private const CODE = '/^[A-Za-z0-9-]{8,64}$/D';

    /** A try's reference (`paymentRefId`, an int64): a whole number above 0, held to what PHP's int takes. */
    private const REFERENCE = '/^[1-9]\d{0,17}$/D';

    /** The most of a return's `data` read, bytes: its JSON is a few hundred. */
    private const DATA_MOST = 4096;

    /** The report's word on a payment (`paymentStatus`): ready to pay, paid and waiting for verify, failed. */
    private const READY = 0;
    private const UNVERIFIED = 5;
    private const FAILED = 10;

    /** Paid and verified: waiting to settle with the bank (15), done (25). */
    private const VERIFIED = [15, 25];

    /** Given back to the payer: being reversed (20), reversed (30). */
    private const REVERSED = [20, 30];

    /** A try at the bank's page that took money (`tries[].status`): paid, verified, verify unknown, settled, settling unknown. */
    private const PAID_TRY = [3, 5, 7, 8, 10];

    /** verify's: verified before (a 409), the same in its older words (a 4xx), being verified still, another amount, no successful payment. */
    private const VERIFIED_BEFORE = 110;
    private const CONFIRMED_BEFORE = 123;
    private const VERIFYING = 155;
    private const OTHER_AMOUNT = 137;
    private const NOT_PAID = 121;

    public function __construct(
        private readonly string $token,
        private readonly bool $abroad,
        private readonly ClientInterface $http,
    ) {}

    /** The key a PayPing method's row is stored under (payment_methods.driver): its driver's. */
    public static function key(): string
    {
        return 'payping';
    }

    /** Its page, and the sum it asks: the payment's, and PayPing's fee when the customer pays it. */
    public function initiate(Payment $payment): PaymentInitiation
    {
        $fee = self::sum($payment->invoice['fee'] ?? null);

        return $this->page($payment, $fee === null ? null : Money::add($payment->amount, $fee), fee: $fee);
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        [$status, $answer] = $this->call('POST', self::PAY, ['json' => [
            'amount' => $request->amount,
            'returnUrl' => $request->callbackUrl,
            'clientRefId' => $request->orderId,
            'description' => $request->description,
        ]]);
        $code = $answer['paymentCode'] ?? null;
        if ($status !== 200 || !is_string($code) || preg_match(self::CODE, $code) !== 1) {
            throw new GatewayUnavailableException(self::refusal('would not make a payment', $status, $answer));
        }
        // What its page asks, beside the order: the payer's fee and its tax, when the merchant has them pay it.
        $asked = GatewayHttp::whole($answer['gatewayAmount'] ?? null);
        $page = GatewayHttp::page($answer['url'] ?? null, 'payping.ir') ?? GatewayHttp::page($answer['url'] ?? null, 'payping.io') ?? $this->base() . self::START . $code;
        $until = OnlineInvoice::until(null, self::PAGE_MINUTES);

        return new OnlineInvoice($page, $until, $code, [
            'code' => $code,
            'amount' => $request->amount,
            'fee' => $asked !== null && $asked > $request->amount ? $asked - $request->amount : null,
            'order' => $request->orderId,
            // Asked at the open pace until PayPing's minutes to verify a payment made as its page closes are over.
            OnlinePaymentsTask::ASK_UNTIL => $until->getTimestamp() + (self::VERIFY_MINUTES + self::ASK_SPARE_MINUTES) * 60,
        ]);
    }

    /**
     * The paid try's reference a return to the payment names — its `data`, a JSON text in the posted form, as PayPing's
     * description and its own plugins read it: its `paymentRefId` when its `paymentCode` is the payment's —; nothing for
     * another payment's code, no reference (not paid), or a payment settled already (a payment code is paid once:
     * nothing more to learn of it). How many are kept is the shop's (OnlinePayments::RETURNS_MOST).
     */
    public function named(Payment $payment, array $params): ?array
    {
        $data = $params['data'] ?? null;
        $data = is_string($data) && strlen($data) <= self::DATA_MOST ? json_decode($data, true) : null;
        $code = $payment->invoice['code'] ?? null;
        $reference = is_array($data) ? GatewayHttp::whole($data['paymentRefId'] ?? null) : null;
        if ($payment->status->isSettled() || !is_string($code) || !is_array($data) || ($data['paymentCode'] ?? null) !== $code
            || $reference === null || preg_match(self::REFERENCE, (string) $reference) !== 1) {
            return null;
        }

        return ['paymentRefId' => (string) $reference];
    }

    public function check(Payment $payment): OnlineVerdict
    {
        $invoice = $payment->invoice ?? [];
        $code = $invoice['code'] ?? null;
        $amount = $invoice['amount'] ?? null;
        if (!is_string($code) || preg_match(self::CODE, $code) !== 1 || !is_int($amount)) {
            throw new GatewayUnavailableException("Payment #{$payment->id} keeps no PayPing payment code and amount.");
        }

        [$status, $report] = $this->call('GET', self::REPORT . $code);
        // Its `amount` is in Rial: the report alone names it so, every other answer in Toman.
        $state = $status === 200 ? GatewayHttp::whole($report['paymentStatus'] ?? null) : null;
        $returned = self::returned($payment, 'paymentRefId', self::REFERENCE);
        $unread = $state === null ? self::refusal($status === 200 ? "did not say what came of payment code {$code}" : "would not show its report of payment code {$code}", $status, $report, report: true) : null;

        return match (true) {
            $state === self::READY => self::whilePageOpen($payment),
            $state === self::FAILED => OnlineVerdict::closed(),
            in_array($state, self::REVERSED, true) => self::givenBack($payment, $code, (int) $state, $report),
            $state === self::UNVERIFIED, in_array($state, self::VERIFIED, true) => $this->verify($payment, $code, $amount, $state, $report, $returned, null),
            // No report to read — the token without the read permission, PayPing in trouble —: what a return named, verified all the same.
            $unread !== null && $returned !== [] => $this->verify($payment, $code, $amount, null, [], $returned, $unread),
            default => throw new GatewayUnavailableException($unread ?? self::refusal("did not say what came of payment code {$code}", $status, $report)),
        };
    }

    /**
     * Money in, as the report says (`$state`; null for no report read: `$unread` says why): confirmed by verify for the
     * amount asked, with each reference in turn — those returns kept (`$returned`), the latest first, then the report's
     * paid try —, one it refuses giving way to the next. Confirmed now (200) or before (409 of code 110, a 4xx of code
     * 123), the amount and the order id the shop's (confirmed()); being confirmed still (202, 502, code 155) waits with
     * money in; another amount (137) is held. With no report read, its 121 (no successful payment), once every
     * reference was refused, is not paid yet, its 502 no word (PayPing in trouble as likely); and a refusal of every reference is asked again, the log saying why the
     * report was not read too. One the report calls verified that verify plainly refuses is held — the merchant has its
     * money —; one only waiting for the shop's verify is asked again: PayPing gives its money back itself unless it is
     * verified.
     *
     * @param array<string, mixed> $report
     * @param list<string> $returned
     */
    private function verify(Payment $payment, string $code, int $amount, ?int $state, array $report, array $returned, ?string $unread): OnlineVerdict
    {
        $verified = $state !== null && $state !== self::UNVERIFIED;
        $references = array_map(intval(...), array_reverse($returned));
        $tried = self::paidTry($report);
        if ($tried !== null && !in_array($tried, $references, true)) {
            $references[] = $tried;
        }
        if ($references === []) {
            throw new GatewayUnavailableException(sprintf('PayPing said payment code %s was paid (state %d) but named no reference of a paid try to verify it with, and no return of the customer named one', $code, (int) $state), held: $verified);
        }

        $unpaid = false;
        foreach ($references as $i => $reference) {
            [$status, $answer] = $this->call('POST', self::VERIFY, ['json' => ['paymentRefId' => $reference, 'paymentCode' => $code, 'amount' => $amount]]);
            $error = self::errorCode($answer);
            // One without a word of PayPing's (nothing, a proxy's page, another site's JSON) is no answer: asked again,
            // never held for it.
            if ($status === 200 && self::names($answer)) {
                return $this->confirmed($payment, $code, $amount, $reference, $answer, $state, $report, now: true);
            }
            if (($status === 409 && $error === self::VERIFIED_BEFORE) || ($status >= 400 && $status < 500 && $error === self::CONFIRMED_BEFORE)) {
                $said = self::meta($answer)['message'] ?? null;

                return $this->confirmed($payment, $code, $amount, $reference, is_array($said) ? $said : [], $state, $report, now: false);
            }
            // A 502 with no report read is as likely PayPing's outage as its "being confirmed": no money in on a return's word.
            if ($status === 202 || ($status === 502 && $state !== null) || $error === self::VERIFYING) {
                return OnlineVerdict::waiting(moneyIn: true);
            }
            if ($error === self::OTHER_AMOUNT) {
                // Paid, but not what was asked: never the shop's to take as this payment — and, not verified before, PayPing
                // hands its money back.
                throw new GatewayUnavailableException(self::refusal("would not verify payment code {$code} for payment #{$payment->id}'s amount", $status, $answer), held: true, unverified: $verified ? null : UnverifiedHold::MoneyBack);
            }
            // A plain refusal (not PayPing in trouble, nor the token's access): this reference is not verify's — the next one.
            // «No successful payment» is one of them: a failed try's reference may stand before the paid try's.
            $plain = $error !== null && $status >= 400 && $status < 500 && !in_array($status, [401, 403, 429], true);
            $unpaid = $unpaid || ($plain && $state === null && $error === self::NOT_PAID);
            if ($plain && $i < count($references) - 1) {
                continue;
            }
            // Each one refused, and of one of them PayPing said there was no successful payment: not paid.
            if ($plain && $unpaid) {
                return self::whilePageOpen($payment);
            }
            $refusal = self::refusal("would not verify payment code {$code}" . ($state === null ? " with the reference the customer's return named" : ' it said was paid'), $status, $answer);

            // One the report calls verified, plainly refused: support's — its money is the merchant's.
            throw new GatewayUnavailableException($refusal . ($unread === null ? '' : "; {$unread}"), held: $verified && $plain);
        }

        throw new \LogicException('No reference was verified.');
    }

    /**
     * Whether a verify's answer names a payment as PayPing's does: its sum, its reference, its order id or its code.
     *
     * @param array<string, mixed> $answer
     */
    private static function names(array $answer): bool
    {
        $said = array_change_key_case($answer);
        $code = $said['code'] ?? null;

        return isset($said['amount']) || isset($said['paymentrefid']) || isset($said['clientrefid'])
            || (is_string($code) && preg_match(self::CODE, $code) === 1);
    }

    /**
     * Paid: what verify said holds to the payment — its code, its amount (the order's; or, of a verify before, the sum
     * with the payer's fee its description calls the amount), its order id —, each where verify said it. A verify before
     * that names no amount (code 123 names nothing) is held to the report's, in Rial; one with no report read to name
     * it, or none at all, is held. With no report read (`$state` null), verify's answer must name the payment's code.
     * Held otherwise.
     *
     * @param array<string, mixed> $said verify's answer, or the payment a verify before names
     * @param array<string, mixed> $report
     */
    private function confirmed(Payment $payment, string $code, int $amount, int $reference, array $said, ?int $state, array $report, bool $now): OnlineVerdict
    {
        $said = array_change_key_case($said);
        $paid = GatewayHttp::whole($said['amount'] ?? null);
        $fee = $payment->invoice['fee'] ?? null;
        $amounts = [$amount, ...($now || !is_int($fee) ? [] : [$amount + $fee])];
        $rial = $state === null ? null : GatewayHttp::whole($report['amount'] ?? null);
        $saidCode = $said['code'] ?? null;
        $order = $said['clientrefid'] ?? null;
        $mismatch = match (true) {
            $paid === null && !$now && $rial === null => 'naming no amount, nor a report the shop could read to check one',
            $paid === null && !$now && !in_array($rial, array_map(static fn(int $toman): int => $toman * 10, $amounts), true) => sprintf('naming no amount, and its report %s Rial, not %d Toman', json_encode($report['amount'] ?? null), $amount),
            ($now || $paid !== null) && !in_array($paid, $amounts, true) => sprintf('for %s Toman, not %d', json_encode($said['amount'] ?? null), $amount),
            is_string($saidCode) && strcasecmp($saidCode, $code) !== 0 => "for payment code {$saidCode}",
            $state === null && !is_string($saidCode) => 'naming no payment code, nor a report the shop could read to tie it to this payment',
            is_string($order) && $order !== '' && $order !== ($payment->invoice['order'] ?? null) => "for order {$order}",
            default => null,
        };
        if ($mismatch !== null) {
            throw new GatewayUnavailableException(sprintf('PayPing verified payment code %s %s — payment #%d\'s is not that', $code, $mismatch, $payment->id), held: true);
        }
        $ref = GatewayHttp::whole($said['paymentrefid'] ?? null) ?? $reference;

        return OnlineVerdict::paid((string) $ref);
    }

    /**
     * Given back to the payer (20 being reversed, 30 reversed): closed — but one verify once said was being confirmed
     * (money in, OnlinePayments::hasMoneyIn()) is held saying the money went back (UnverifiedHold::MoneyBack), never as
     * money the gateway kept: support looks at PayPing before giving the customer anything, the money most likely theirs
     * already.
     *
     * @param array<string, mixed> $report
     */
    private static function givenBack(Payment $payment, string $code, int $state, array $report): OnlineVerdict
    {
        if (!OnlinePayments::hasMoneyIn($payment)) {
            return OnlineVerdict::closed();
        }
        $reverse = is_array($report['reverse'] ?? null) ? $report['reverse'] : [];
        $rrn = GatewayHttp::said($reverse['rrn'] ?? null);

        throw new GatewayUnavailableException(sprintf('PayPing %s payment code %s\'s money back to the payer (state %d) after its verify said the payment was being confirmed: none of it is the shop\'s — check the payment in PayPing\'s panel before giving the customer anything%s', $state === 20 ? 'is giving' : 'gave', $code, $state, $rrn === '' ? '' : " (its reversal's RRN {$rrn})"), held: true, unverified: UnverifiedHold::MoneyBack);
    }

    /**
     * The reference of the try at the bank's page that took the money, as the report names it — assumed to be verify's
     * `paymentRefId`, PayPing's description silent —: the latest paid one of its tries (`tries[].id`), else its own
     * `refId`; null for none.
     *
     * @param array<string, mixed> $report
     */
    private static function paidTry(array $report): ?int
    {
        $tries = is_array($report['tries'] ?? null) ? array_reverse(array_values($report['tries'])) : [];
        foreach ($tries as $try) {
            $id = is_array($try) && in_array(GatewayHttp::whole($try['status'] ?? null), self::PAID_TRY, true) ? GatewayHttp::whole($try['id'] ?? null) : null;
            if ($id !== null && $id > 0) {
                return $id;
            }
        }
        $id = GatewayHttp::whole($report['refId'] ?? null);

        return $id !== null && $id > 0 ? $id : null;
    }

    /**
     * One call to PayPing — at home, or its server abroad — with the merchant's token (Drivers\GatewayHttp): its HTTP
     * status and its JSON object.
     *
     * @param array<string, mixed> $options
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or no token to call with
     */
    private function call(string $method, string $path, array $options = []): array
    {
        if ($this->token === '') {
            throw new GatewayUnavailableException('The PayPing method has no token (or it no longer decrypts): enter it again in the payment method');
        }

        return GatewayHttp::call($this->http, 'PayPing', $method, $this->base() . $path, $options, ['Authorization' => 'Bearer ' . $this->token]);
    }

    private function base(): string
    {
        return $this->abroad ? self::ABROAD : self::LIVE;
    }

    /**
     * What PayPing's problem details carry under `metaData`: its code, its words (`errors`), the payment a verify before
     * names (`message`); empty for none.
     *
     * @param array<string, mixed> $answer
     * @return array<array-key, mixed>
     */
    private static function meta(array $answer): array
    {
        $meta = $answer['metaData'] ?? null;

        return is_array($meta) ? $meta : [];
    }

    /**
     * PayPing's error code in an answer (`metaData.code`); null for none.
     *
     * @param array<string, mixed> $answer
     */
    private static function errorCode(array $answer): ?int
    {
        return GatewayHttp::whole(self::meta($answer)['code'] ?? null);
    }

    /**
     * A log line of what PayPing said: the HTTP status, its code and its first words cut short, its trace id (what its
     * support asks for), and what a code means for the merchant — a 403 on its report (`$report`) being the token's
     * missing read permission.
     *
     * @param array<string, mixed> $answer
     */
    private static function refusal(string $what, int $status, array $answer, bool $report = false): string
    {
        $code = self::errorCode($answer);
        $errors = self::meta($answer)['errors'] ?? null;
        $first = is_array($errors) && is_array($errors[0] ?? null) ? ($errors[0]['message'] ?? null) : null;
        $said = GatewayHttp::said(is_string($first) ? trim($first) : ($answer['detail'] ?? $answer['title'] ?? null));
        $trace = GatewayHttp::said($answer['paypingTraceId'] ?? null);
        $meaning = match (true) {
            $code === 102 => ' — the merchant has no active gateway at PayPing: see its panel',
            $code === 103, $status === 401 => ' — the token is wrong, expired or deleted: make a new one in PayPing\'s panel (اتصالات › توسعه‌دهندگان) and set it in the payment method',
            $code === 104 => ' — a test token: PayPing takes at most 2,000 Toman a payment with it',
            $code === 105 => ' — PayPing would not take the shop\'s return address: the shop\'s address (APP_URL) is not on the domain PayPing has for the business',
            $code === 111, $code === 168 => ' — the merchant account at PayPing is blocked, or its payments switched off',
            $code === 112 => ' — the test token\'s 50,000 Toman in all are used up: make a real token in PayPing\'s panel',
            $code === 166 => ' — the shop server\'s outgoing IP is not among the token\'s allowed IPs at PayPing: add it there, or empty the list',
            $code === 167 => ' — more than PayPing takes in one payment for this business (400,000,000 Toman at most)',
            $code === 137 => ' — another amount than the payment was made for',
            $code === 114 => ' — PayPing could not reach the bank\'s gateway just now',
            $status === 403 && $report => ' — the token lacks the read permission (pay:read) its report needs: give it that permission in PayPing\'s panel, or a payment whose customer does not come back to the shop is never verified',
            $status === 403 => ' — the token has no access to this: give it the payment permissions (make, verify and read payments) in PayPing\'s panel',
            $status === 404 => ' — PayPing knows no such payment: was the method\'s token changed to another business\'s?',
            $status >= 500 => ' — PayPing is in trouble just now: the shop asks again later',
            default => '',
        };

        return "PayPing {$what} (HTTP {$status}" . ($code === null ? '' : ", code {$code}") . ($trace === '' ? '' : ", trace {$trace}") . ')' . ($said === '' ? '' : ": {$said}") . $meaning;
    }
}
