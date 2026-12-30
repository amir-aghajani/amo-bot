<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\PayStar;

use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Contracts\NamingReturn;
use App\Modules\Payments\Contracts\SingleUsePage;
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
 * A PayStar method's gateway, on its `pardakht` API (the gateway id as a Bearer, create and verify signed with the sign
 * key): a payment is created in Rial for a `ref_num` and a token, and the customer led to its page through one on the
 * shop's own address (OnlineRequest::viaShop()), since its token is taken once (Contracts\SingleUsePage); then back to
 * the shop's callback address in their browser — `ref_num`, `card_number` and `tracking_code` in the query, the last two
 * on a paid one only. verify's signature is made of those two, which nothing else tells before the payment is verified:
 * the callback keeps them (Contracts\NamingReturn), never believing them. What came of a payment is always inquiry's
 * word, by its `ref_num`, which confirms nothing: SUCCEED paid, VERIFY_PENDING money in and waiting for the shop, INIT
 * not paid yet, CANCELED, FAILED, REVERSED or UNVERIFIED not the shop's. Money in is verified with what a return named —
 * for the sum and order asked only —, and inquiry asked again: verify's own yes delivers nothing. With no return kept it
 * waits, marked as money in; so is one whose verify was refused or not answered (GatewayUnavailableException::$moneyIn).
 * PayStar gives back by itself what is not verified within VERIFY_MINUTES, so the shop asks at the open pace until those
 * are over for a payment made as its page closes (`ask_until`), and money it saw come in and go back is held for support
 * as that (UnverifiedHold::MoneyBack). A payment is asked about only under the gateway id it was opened with (Contracts\
 * CredentialBound). Its details kept on the payment (`payments.invoice`): PayStar's `ref_num`, the order id, the Rial
 * asked (`amount`), the Rial its page asks (`payment_amount`: the payer's share of the fee on top), PayStar's own page
 * (`page`), `ask_until`, the gateway id's fingerprint, and what returns named (`heard`). The `ref_num` is the payment's
 * reference until it is paid; then the bank's tracking code is.
 */
final class PayStarGateway implements NamingReturn, CredentialBound, SingleUsePage
{
    use OnlinePage;

    public const API = 'https://core.paystar.ir/api/pardakht';
    public const CREATE = '/create';
    public const PAYMENT = '/payment';
    public const VERIFY = '/verify';
    public const INQUIRY = '/inquiry';

    /** Minutes the shop keeps a page: PayStar says nothing of its own limit. */
    public const PAGE_MINUTES = 20;

    /** Minutes PayStar gives the shop to verify a payment before it hands the money back to the payer. */
    public const VERIFY_MINUTES = 10;

    /** Minutes past those the shop still asks at the open pace: the bank's word may reach PayStar a little late. */
    public const ASK_SPARE_MINUTES = 2;

    /** PayStar's id of a payment (`ref_num`), its shape not documented: held to what `payments.reference` takes. */
    private const REF = '/^[A-Za-z0-9_-]{1,64}$/D';

    /** The token its page opens with, its shape not documented. */
    private const TOKEN = '/^[\x21-\x7e]{1,512}$/D';

    /** The payer's card as a return names it, masked, signed as it came: any text but the signature's own `#`. */
    private const CARD_NUMBER = '/^[\x20-\x22\x24-\x7e]{4,64}$/D';

    /** create's `callback_method`: the customer comes back by a link, not by a posted form. */
    private const BY_GET = 1;

    /** An answer's `status`: done. */
    private const DONE = 1;

    /** verify's: verified before. */
    private const VERIFIED_BEFORE = -6;

    /** verify's refusals of what it was sent — a wrong signature, a payment it will not verify —: another return's word may do. */
    private const REFUSED = [-1, -7, -8, -9, -98];

    /** inquiry's word on a payment: money in, waiting for the shop's verify. */
    private const PENDING = 'VERIFY_PENDING';

    /** inquiry's word: paid and verified. */
    private const SUCCEED = 'SUCCEED';

    public function __construct(
        private readonly string $gatewayId,
        private readonly string $signKey,
        private readonly ClientInterface $http,
        private readonly Encrypter $encrypter,
    ) {}

    /** The key a PayStar method's row is stored under (payment_methods.driver): its driver's. */
    public static function key(): string
    {
        return 'paystar';
    }

    /** Its page, and the sum it asks: the payment's, and the payer's share of PayStar's fee, a part of a Toman rounded up. */
    public function initiate(Payment $payment): PaymentInitiation
    {
        $asked = $payment->invoice['payment_amount'] ?? null;
        $rial = $payment->invoice['amount'] ?? null;
        $fee = is_int($asked) && is_int($rial) ? self::sum(intdiv($asked - $rial + 9, 10)) : null;

        return $this->page($payment, $fee === null ? null : Money::add($payment->amount, $fee), fee: $fee);
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        $rial = $request->amount * 10;
        [$status, $answer] = $this->call(self::CREATE, [
            'amount' => $rial,
            'order_id' => $request->orderId,
            'callback' => $request->callbackUrl,
            'sign' => $this->sign((string) $rial, $request->orderId, $request->callbackUrl),
            'callback_method' => self::BY_GET,
            'description' => $request->description,
        ]);
        $data = self::data($answer);
        $ref = GatewayHttp::id($data['ref_num'] ?? null, self::REF);
        $token = GatewayHttp::id($data['token'] ?? null, self::TOKEN);
        $asked = GatewayHttp::whole($data['payment_amount'] ?? null);
        if (!self::done($status, $answer) || $ref === null || $token === null || $asked === null || $asked < $rial) {
            throw new GatewayUnavailableException(self::refusal('would not create a payment', $status, $answer));
        }

        $until = OnlineInvoice::until(null, self::PAGE_MINUTES);
        $print = $this->credentialPrint();

        return new OnlineInvoice($request->viaShop(), $until, $ref, [
            'ref_num' => $ref,
            'order_id' => $request->orderId,
            'amount' => $rial,
            // What its page asks: the payer's share of the fee on top, when the gateway is set so.
            'payment_amount' => $asked,
            // PayStar's own page, which the shop's page leads on to.
            'page' => self::API . self::PAYMENT . '?token=' . rawurlencode($token),
            // Asked at the open pace until PayStar's minutes to verify a payment made as its page closes are over.
            OnlinePaymentsTask::ASK_UNTIL => $until->getTimestamp() + (self::VERIFY_MINUTES + self::ASK_SPARE_MINUTES) * 60,
        ] + ($print === null ? [] : [self::PRINT => $print]));
    }

    /** The fingerprint of the gateway id the method has now (Contracts\CredentialBound). */
    public function credentialPrint(): ?string
    {
        return GatewayHttp::fingerprint($this->encrypter, $this->gatewayId);
    }

    /**
     * The tracking code and the card a return to the payment names, as they came — verify's signature is made of them —,
     * for its own `ref_num`; nothing for another payment's, for one not paid (neither is sent), or for a payment settled
     * already. How many are kept is the shop's (OnlinePayments::RETURNS_MOST).
     */
    public function named(Payment $payment, array $params): ?array
    {
        $ref = $payment->invoice['ref_num'] ?? null;

        return $payment->status->isSettled() || !is_string($ref) || ($params['ref_num'] ?? null) !== $ref ? null : self::word($params);
    }

    public function check(Payment $payment): OnlineVerdict
    {
        $invoice = $payment->invoice ?? [];
        $ref = GatewayHttp::id($invoice['ref_num'] ?? null, self::REF);
        $rial = $invoice['amount'] ?? null;
        if ($ref === null || !is_int($rial) || !is_int($invoice['payment_amount'] ?? null) || !is_string($invoice['order_id'] ?? null)) {
            throw new GatewayUnavailableException("Payment #{$payment->id} keeps no PayStar ref_num, order id and amounts.");
        }
        if (GatewayHttp::otherCredential($payment, $this->credentialPrint())) {
            throw new GatewayUnavailableException("Payment #{$payment->id} was opened with another PayStar gateway id than its method keeps now: it is not asked with this one, whose ref_num it is not; put the old id back in the payment method to settle it, then ask the gateway again («استعلام از درگاه»)");
        }

        $data = $this->inquire($payment, $ref);
        $words = self::words($payment);
        $moneyIn = $data['status'] === self::PENDING || OnlinePayments::hasMoneyIn($payment);
        if ($data['status'] === self::PENDING && $words !== []) {
            $data = self::confirming(function () use ($payment, $ref, $rial, $words): array {
                $this->verify($ref, $rial, $words);

                return $this->inquire($payment, $ref);
            });
        }

        return match ($data['status']) {
            self::SUCCEED => OnlineVerdict::paid(GatewayHttp::id($data['tracking_code'] ?? null, GatewayHttp::REFERENCE) ?? $ref),
            // No return kept to verify it with, or PayStar has not taken the verify in yet: a return may still come.
            self::PENDING => OnlineVerdict::waiting(moneyIn: true),
            'INIT' => self::whilePageOpen($payment),
            // Money the shop did not verify in time: PayStar's own word that it came in, and is going back.
            'UNVERIFIED' => throw self::moneyBack($ref, 'UNVERIFIED'),
            'REVERSED', 'FAILED' => $moneyIn ? throw self::moneyBack($ref, $data['status']) : OnlineVerdict::closed(),
            'CANCELED', 'CANCELLED' => OnlineVerdict::closed(),
            default => throw new GatewayUnavailableException(sprintf('PayStar says payment %s is in a state the shop does not know: %s', $ref, GatewayHttp::said($data['status']))),
        };
    }

    /**
     * inquiry's `data` on the payment, its `status` text: what came of it, asked without confirming anything. One that
     * says money is on it is held to the payment's sum and its order id (fits()).
     *
     * @return array<array-key, mixed>&array{status: string}
     * @throws GatewayUnavailableException no word of this payment, or `held`
     */
    private function inquire(Payment $payment, string $ref): array
    {
        [$status, $answer] = $this->call(self::INQUIRY, ['ref_num' => $ref]);
        $data = self::data($answer);
        $state = $data['status'] ?? null;
        $named = GatewayHttp::id($data['ref_num'] ?? null, self::REF);
        if (!self::done($status, $answer) || !is_string($state) || $named === null) {
            throw new GatewayUnavailableException(self::refusal("did not say what came of payment {$ref}", $status, $answer));
        }
        if ($named !== $ref) {
            throw new GatewayUnavailableException("PayStar, asked about payment {$ref}, answered about {$named} ({$state})", held: $state === self::SUCCEED);
        }
        if ($state === self::SUCCEED || $state === self::PENDING) {
            self::fits($payment, $ref, $state, $data);
        }

        return ['status' => $state] + $data;
    }

    /**
     * Holds the payment for support when inquiry names another sum than the payment's, or another order. Its sum is what
     * its page asked or what the order did — the same but for the payer's share of the fee, and PayStar does not write
     * down which of the two it names —, exactly: a bank payment is for its page's whole sum, so more is no more this
     * payment's than less. One only waiting for the shop's verify is then never verified, and its money goes back
     * (UnverifiedHold::MoneyBack); one that leaves either out is asked again while it waits, marked as money in, and held
     * once PayStar calls it paid.
     *
     * @param array<array-key, mixed> $data
     * @throws GatewayUnavailableException
     */
    private static function fits(Payment $payment, string $ref, string $state, array $data): void
    {
        $paid = GatewayHttp::whole($data['payment_amount'] ?? null);
        $order = $data['order_id'] ?? null;
        $order = is_int($order) || is_string($order) ? (string) $order : '';
        $asked = $payment->invoice['payment_amount'] ?? null;
        $own = $payment->invoice['order_id'] ?? null;
        if ($paid !== null && in_array($paid, [$asked, $payment->invoice['amount'] ?? null], true) && $order === $own) {
            return;
        }
        $settled = $state === self::SUCCEED;
        $unsaid = $paid === null || $order === '';

        throw new GatewayUnavailableException(sprintf(
            'PayStar says payment %s (%s) is of %s Rial for order %s, not payment #%d\'s %d Rial and %s%s',
            $ref,
            $state,
            $paid ?? 'an amount it did not say',
            $order === '' ? 'none it said' : GatewayHttp::said($order),
            $payment->id,
            $asked,
            $own,
            $settled || $unsaid ? '' : ': it was not verified, so PayStar gives the money back to the payer',
        ), held: $settled || !$unsaid, unverified: $settled || $unsaid ? null : UnverifiedHold::MoneyBack, moneyIn: !$settled && $unsaid);
    }

    /**
     * Confirms the money in for the Rial asked — never the sum with the fee —, with what each return named, the latest
     * first, one refused giving way to the next: until PayStar says it is verified, now or before (an earlier verify whose
     * answer was lost). That word is only a reason to ask inquiry again.
     *
     * @param non-empty-list<array{tracking_code: string, card_number: string}> $words
     * @throws GatewayUnavailableException none verified it: asked again
     */
    private function verify(string $ref, int $rial, array $words): void
    {
        foreach ($words as $word) {
            [$status, $answer] = $this->call(self::VERIFY, [
                'ref_num' => $ref,
                'amount' => $rial,
                'sign' => $this->sign((string) $rial, $ref, $word['card_number'], $word['tracking_code']),
            ]);
            $code = $status >= 500 ? null : GatewayHttp::code($answer['status'] ?? null);
            if ($code === self::DONE || $code === self::VERIFIED_BEFORE) {
                return;
            }
            $refusal = new GatewayUnavailableException(self::refusal("would not verify payment {$ref} with what the customer's return named", $status, $answer));
            if (!in_array($code, self::REFUSED, true)) {
                throw $refusal;
            }
        }

        throw $refusal;
    }

    /** Money that came in and that PayStar gives back to the payer: support's, its note saying so. */
    private static function moneyBack(string $ref, string $state): GatewayUnavailableException
    {
        return new GatewayUnavailableException(sprintf('PayStar took money on payment %s and gives it back to the payer (%s): it was not verified within its %d minutes — the customer did not come back to the shop from its page, or their return could not be verified', $ref, $state, self::VERIFY_MINUTES), held: true, unverified: UnverifiedHold::MoneyBack);
    }

    /**
     * What verify's signature takes from a return, as it came; null when either part is missing or no such text.
     *
     * @param array<array-key, mixed> $params
     * @return array{tracking_code: string, card_number: string}|null
     */
    private static function word(array $params): ?array
    {
        $tracking = $params['tracking_code'] ?? null;
        $card = $params['card_number'] ?? null;

        return is_string($tracking) && preg_match(GatewayHttp::REFERENCE, $tracking) === 1 && is_string($card) && preg_match(self::CARD_NUMBER, $card) === 1
            ? ['tracking_code' => $tracking, 'card_number' => $card]
            : null;
    }

    /**
     * What the payment's returns named, as the shop kept it (`invoice.heard`), the latest first.
     *
     * @return list<array{tracking_code: string, card_number: string}>
     */
    private static function words(Payment $payment): array
    {
        $heard = $payment->invoice['heard'] ?? null;
        $words = array_map(static fn(mixed $kept): ?array => is_array($kept) ? self::word($kept) : null, is_array($heard) ? array_values($heard) : []);

        return array_reverse(array_values(array_filter($words)));
    }

    /** PayStar's signature of a call: its fields joined by `#`, HMAC-SHA512 with the sign key. */
    private function sign(string ...$fields): string
    {
        return hash_hmac('sha512', implode('#', $fields), $this->signKey);
    }

    /**
     * One call to PayStar with the gateway id as its Bearer (Drivers\GatewayHttp): its HTTP status and its JSON object.
     *
     * @param array<string, int|string> $body
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or a credential missing
     */
    private function call(string $path, array $body): array
    {
        if ($this->gatewayId === '' || $this->signKey === '') {
            throw new GatewayUnavailableException('The PayStar method has no gateway id or no sign key (or it no longer decrypts): enter it again in the payment method');
        }

        return GatewayHttp::call($this->http, 'PayStar', 'POST', self::API . $path, ['json' => $body], ['Authorization' => 'Bearer ' . $this->gatewayId]);
    }

    /**
     * Whether an answer is PayStar's yes: its `status` 1, in an HTTP 2xx.
     *
     * @param array<string, mixed> $answer
     */
    private static function done(int $status, array $answer): bool
    {
        return $status >= 200 && $status < 300 && GatewayHttp::code($answer['status'] ?? null) === self::DONE;
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<array-key, mixed>
     */
    private static function data(array $answer): array
    {
        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }

    /**
     * A log line of what PayStar said: the HTTP status, its code — a number, or its word for a gateway it does not let in —,
     * its message and the fields a -1 names cut short, and what the code means for the merchant.
     *
     * @param array<string, mixed> $answer
     */
    private static function refusal(string $what, int $status, array $answer): string
    {
        $code = GatewayHttp::code($answer['status'] ?? null);
        $word = GatewayHttp::said($answer['status'] ?? null);
        $said = GatewayHttp::said($answer['message'] ?? null);
        $fields = $code === -1 && self::data($answer) !== [] ? GatewayHttp::said(json_encode($answer['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : '';
        $meaning = match (true) {
            $word === 'unauthenticated', $status === 401 => ' — the gateway id is wrong, or the gateway is not allowed in: set the one PayStar\'s panel shows in the payment method',
            $code === -1, $code === -7 => ' — PayStar would not take what it was sent: is the sign key the gateway\'s own, and the shop\'s address (APP_URL) on the domain registered for the gateway at PayStar?',
            $code === -2 => ' — the gateway is not active at PayStar: see its panel or its support',
            $code === -4 => ' — more than the gateway may take in one payment at PayStar',
            $code === -5 => ' — PayStar knows no such payment under this gateway id',
            $code === -8, $code === -9 => ' — PayStar would not confirm it: the return may be forged, the sign key changed, or its 10 minutes over',
            $code === -16 => ' — the wallet PayStar takes the gateway\'s fee from has too little in it',
            $code === -98 => ' — PayStar says the payment failed',
            $code === -99, $status >= 500 => ' — PayStar is in trouble just now: it is asked again later',
            default => '',
        };

        return "PayStar {$what} (HTTP {$status}" . ($word === '' && $code === null ? '' : ', status ' . ($code ?? $word)) . ')' . ($said === '' ? '' : ": {$said}") . ($fields === '' ? '' : " {$fields}") . $meaning;
    }
}
