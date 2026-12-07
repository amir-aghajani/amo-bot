<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\BitPayIr;

use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Contracts\NamingByHand;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Drivers\OnlinePage;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use GuzzleHttp\ClientInterface;

/**
 * A BitPay.ir method's gateway, on its API v2.2 (the merchant's 52-character key, `api`, in each call's form): a payment
 * is opened in Rial (gateway-send, which answers its id, `id_get`, as a bare number — or an error code below 0) with the
 * payment's own id as its invoice number (`factorId`, a whole number BitPay gives back), and the customer sent to its
 * page (gateway-<id_get>-get), then back to the shop's callback address in their browser with `trans_id` and `id_get` in
 * the query. BitPay answers about a payment only with its transaction's id, which only that return carries: the
 * callback keeps it on the payment (Contracts\NamingReturn — a return for another payment's id names nothing), support
 * may type one its panel shows (Contracts\NamingByHand), and what came of it is gateway-result-second's word on each one
 * kept: 1 paid now, 11 verified before (both paid — for the Rial asked and this payment's invoice number only, held
 * otherwise), -4 no such transaction, not a successful one — or a well-formed key that is not the one it was made
 * under. Nothing kept: BitPay is not asked, waiting while its page takes money and closed after as never asked
 * (OnlineVerdict::$unasked); none paid waits and closes alike; a return that comes later still settles it. Its test
 * service (/payment-test/) takes only the key BitPay publishes for it and moves no money; a payment is verified only
 * with a key of the service it was opened on — one opened on the test service is closed once the method's key is live
 * (Services\OnlinePayments closes it before asking) —, and only with the key it was opened with (a fingerprint of it
 * kept, Contracts\CredentialBound): under another, BitPay's -4 is no word of no money. Its details kept on the payment
 * (`payments.invoice`): BitPay's id of it, the Rial asked, whether it was opened on the test service and its key's
 * fingerprint (`credential_print`). Its id is the payment's reference, the transaction's once paid.
 */
final class BitPayIrGateway implements NamingByHand, CredentialBound
{
    use OnlinePage;

    public const LIVE = 'https://bitpay.ir/payment';
    public const TEST = 'https://bitpay.ir/payment-test';
    public const SEND = '/gateway-send';
    public const VERIFY = '/gateway-result-second';

    /** The API key of BitPay's test service, as its test guide (api-test-V2.pdf) publishes it: no money moves. */
    public const TEST_API = 'adxcv-zzadq-polkjsad-opp13opoz-1sdf455aadzmck1244567';

    /** Minutes the shop keeps a page: BitPay says nothing of its own limit. */
    public const PAGE_MINUTES = 20;

    /** BitPay's id of a payment (`id_get`) or of a transaction (`trans_id`): a whole number above 0. */
    private const ID = '/^[1-9]\d{0,18}$/D';

    /** gateway-result-second: paid now, verified before. */
    private const PAID = [1, 11];

    /** gateway-result-second: no such transaction, or not a successful one. */
    private const NOT_PAID = -4;

    /** Which call a refusal is of: their codes mean other things. */
    private const SENT = 'send';
    private const VERIFIED = 'verify';

    public function __construct(
        private readonly string $api,
        private readonly ClientInterface $http,
        private readonly Encrypter $encrypter,
    ) {}

    /** The key a BitPay.ir method's row is stored under (payment_methods.driver): its driver's. */
    public static function key(): string
    {
        return 'bitpayir';
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        $rial = $request->amount * 10;
        $test = $this->api === self::TEST_API;
        [$status, $said] = $this->call($test, self::SEND, [
            'amount' => $rial,
            // Form-encoded once, as its own samples send it: BitPay reads the address as written.
            'redirect' => $request->callbackUrl,
            'factorId' => $payment->id,
            'description' => mb_substr($request->description, 0, 255),
        ]);
        if ($status !== 200 || preg_match(self::ID, $said) !== 1) {
            throw new GatewayUnavailableException(self::refusal('would not open a payment', $status, $said, self::code($said), self::SENT));
        }

        $print = $this->credentialPrint();

        return new OnlineInvoice(self::base($test) . "/gateway-{$said}-get", OnlineInvoice::until(null, self::PAGE_MINUTES), $said, [
            'id_get' => $said,
            'amount' => $rial,
            'sandbox' => $test,
        ] + ($print === null ? [] : [self::PRINT => $print]));
    }

    /** The fingerprint of the API key the method has now (Contracts\CredentialBound). */
    public function credentialPrint(): ?string
    {
        return GatewayHttp::fingerprint($this->encrypter, $this->api);
    }

    /**
     * The transaction id a return to the payment names, for its own BitPay id (`id_get`): the word to keep; nothing for
     * another payment's id, or no id at all.
     */
    public function named(Payment $payment, array $params): ?array
    {
        $trans = $params['trans_id'] ?? null;
        $id = $payment->invoice['id_get'] ?? null;
        if (!is_string($trans) || preg_match(self::ID, $trans) !== 1 || !is_string($id) || ($params['id_get'] ?? null) !== $id) {
            return null;
        }

        return ['trans_id' => $trans];
    }

    /** A transaction id support read from BitPay's panel («شماره تراکنش»), as the payment's own return would name it. */
    public function typed(Payment $payment, string $id): ?array
    {
        return $this->named($payment, ['trans_id' => trim($id), 'id_get' => $payment->invoice['id_get'] ?? null]);
    }

    public function check(Payment $payment): OnlineVerdict
    {
        $invoice = $payment->invoice ?? [];
        $id = $invoice['id_get'] ?? null;
        $rial = $invoice['amount'] ?? null;
        if (!is_string($id) || preg_match(self::ID, $id) !== 1 || !is_int($rial)) {
            throw new GatewayUnavailableException("Payment #{$payment->id} keeps no BitPay.ir payment id and amount.");
        }
        // Opened on the test service, its method live now: no money can be on it, and the test service's "paid" would
        // deliver it for nothing once the shop sells for real — closed, never asked, whatever its returns named.
        $opened = ($invoice['sandbox'] ?? false) === true;
        $testKey = $this->api === self::TEST_API;
        if ($this->api !== '' && $opened && !$testKey) {
            return OnlineVerdict::closed();
        }
        $kept = self::kept($invoice);
        if ($kept === []) {
            // Nothing to ask BitPay with: no return reached the shop — BitPay not asked, never its word.
            return $payment->link_expires_at !== null && $payment->link_expires_at->isFuture() ? OnlineVerdict::waiting(unasked: true) : OnlineVerdict::closed(unasked: true);
        }
        // Opened live, the test key on now: not asked while it is (the test service knows nothing of a live payment). No
        // key: call() says so.
        if ($this->api !== '' && !$opened && $testKey) {
            throw new GatewayUnavailableException(sprintf('Payment #%d was opened on BitPay.ir\'s live gateway, and its method now has the test key: it is not verified while the method has that key; put the live key back, then ask the gateway again («استعلام از درگاه»)', $payment->id));
        }
        // Opened with another key than the method's now: BitPay answers "no such transaction" (-4) under a well-formed
        // wrong key, which would read as unpaid — not asked until the key it was opened with is back.
        if (GatewayHttp::otherCredential($payment, $this->credentialPrint())) {
            throw new GatewayUnavailableException(sprintf('Payment #%d was opened with another BitPay.ir API key than its method has now, and BitPay answers "no such transaction" under any other key: it is not asked; put back the key it was opened with in the payment method to settle it, then ask the gateway again («استعلام از درگاه»)', $payment->id));
        }

        $held = $unknown = null;
        foreach ($kept as $trans) {
            try {
                if ($this->verify($payment, $opened, $id, $trans, $rial)) {
                    return OnlineVerdict::paid($trans);
                }
            } catch (GatewayUnavailableException $e) {
                // One BitPay cannot answer about now keeps none of the others from counting.
                if ($e->held) {
                    $held ??= $e;
                } else {
                    $unknown ??= $e;
                }
            }
        }
        if ($held !== null || $unknown !== null) {
            throw $held ?? $unknown;
        }

        // Each one kept not paid: the customer may still pay on its page — and come back with another.
        return self::whilePageOpen($payment);
    }

    /**
     * BitPay's word on transaction `$trans` of payment `$id`, in an HTTP 200: true for paid — now (1) or before (11) —,
     * with the Rial asked and this payment's invoice number; false for none, or not a successful one (-4). Paid for
     * anything else, or without saying for what, is held.
     *
     * @throws GatewayUnavailableException out of reach, an answer it does not mean (any other status too), or `held`
     */
    private function verify(Payment $payment, bool $test, string $id, string $trans, int $rial): bool
    {
        [$status, $said] = $this->call($test, self::VERIFY, ['trans_id' => $trans, 'id_get' => $id, 'json' => 1]);
        $answer = json_decode($said, true);
        $answer = is_array($answer) && !array_is_list($answer) ? $answer : [];
        $code = self::code($answer['status'] ?? null);
        if ($status !== 200) {
            // BitPay answers in a 200, always: anything else (a proxy's page, an error) says nothing of the transaction.
            throw new GatewayUnavailableException(self::refusal("did not say what came of transaction {$trans} of payment {$id}", $status, $said, $code, self::VERIFIED));
        }
        if ($code === self::NOT_PAID) {
            return false;
        }
        if (!in_array($code, self::PAID, true)) {
            throw new GatewayUnavailableException(self::refusal("did not say what came of transaction {$trans} of payment {$id}", $status, $said, $code, self::VERIFIED));
        }
        $amount = GatewayHttp::whole($answer['amount'] ?? null);
        $factor = $answer['factorId'] ?? null;
        $factor = is_int($factor) || is_string($factor) ? (string) $factor : null;
        if ($amount !== $rial || $factor !== (string) $payment->id) {
            // Paid, but not shown to be this payment: never the shop's to take as it by itself.
            throw new GatewayUnavailableException(sprintf(
                'BitPay.ir says transaction %s of payment %s was paid (status %d) for %s Rial, invoice number %s — payment #%d asked %d Rial: not this payment\'s, as far as its answer says',
                $trans,
                $id,
                $code,
                $amount ?? 'an amount it did not say',
                $factor ?? 'none',
                $payment->id,
                $rial,
            ), held: true);
        }

        return true;
    }

    /**
     * One call to BitPay, live or its test service, with the merchant's key in its form (Drivers\GatewayHttp::text()):
     * its HTTP status and its body.
     *
     * @param array<string, int|string> $form
     * @return array{int, string}
     * @throws GatewayUnavailableException out of reach, or no key to call with
     */
    private function call(bool $test, string $path, array $form): array
    {
        if ($this->api === '') {
            throw new GatewayUnavailableException('The BitPay.ir method has no API key (or it no longer decrypts): enter it again in the payment method');
        }

        return GatewayHttp::text($this->http, 'BitPay.ir', 'POST', self::base($test) . $path, ['form_params' => ['api' => $this->api] + $form]);
    }

    private static function base(bool $test): string
    {
        return $test ? self::TEST : self::LIVE;
    }

    /**
     * The transaction ids the payment's returns kept (`invoice.heard`, OnlinePayments::heardReturn()), each once.
     *
     * @param array<string, mixed> $invoice
     * @return list<string>
     */
    private static function kept(array $invoice): array
    {
        $heard = $invoice['heard'] ?? null;
        $kept = [];
        foreach (is_array($heard) && array_is_list($heard) ? $heard : [] as $word) {
            $trans = is_array($word) ? ($word['trans_id'] ?? null) : null;
            if (is_string($trans) && preg_match(self::ID, $trans) === 1 && !in_array($trans, $kept, true)) {
                $kept[] = $trans;
            }
        }

        return $kept;
    }

    /** A code as BitPay writes one — a number, or its digits —; null for anything else. */
    private static function code(mixed $value): ?int
    {
        return match (true) {
            is_int($value) => $value,
            is_string($value) && preg_match('/^-?\d{1,9}$/D', $value) === 1 => (int) $value,
            default => null,
        };
    }

    /**
     * A log line of what BitPay said: the HTTP status, its code — or its words cut short —, and what the code means for
     * the merchant.
     */
    private static function refusal(string $what, int $status, string $said, ?int $code, string $call): string
    {
        $meaning = match (true) {
            $code === -1 => ' — the API key is not one of BitPay\'s 52 characters: set the one BitPay\'s panel shows in the payment method',
            $call === self::SENT && $code === -2 => ' — an amount BitPay does not take (at least 5,000 Rial: 500 Toman)',
            $call === self::SENT && $code === -3 => ' — no return address was sent',
            $call === self::SENT && $code === -4 => ' — the API key is not a gateway\'s BitPay knows, the gateway is not active or its request waits there still — or the shop\'s address (APP_URL) is not the site the gateway is registered for at BitPay (a subdomain counts)',
            $call === self::SENT && $code === -5 => ' — BitPay could not reach the bank\'s gateway just now',
            $call === self::VERIFIED && in_array($code, [-2, -3], true) => ' — a transaction or payment id BitPay did not read as a number',
            default => '',
        };

        return "BitPay.ir {$what} (HTTP {$status}" . ($code === null ? '' : ", code {$code}") . ')' . ($code === null && $said !== '' ? ': ' . GatewayHttp::said($said) : '') . $meaning;
    }
}
