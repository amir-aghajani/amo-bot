<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\OxaPay;

use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Drivers\OnlinePage;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Support\Decimal;
use GuzzleHttp\ClientInterface;

/**
 * An OxaPay method's gateway, on its API (v1, the merchant's key in `merchant_api_key`): an invoice is opened in the US
 * dollars the shop asks (OnlineRequest's) and the customer pays it on OxaPay's page in a coin they pick there. OxaPay
 * answers about it by the track id it gave (payment/<track id>), so its notices and the customer's return come to the
 * payment's own callback address and are only a reason to ask. What decides whether a payment is in full is sent with
 * every invoice, since OxaPay takes what is left out from the merchant's dashboard: no shortfall taken for paid, no
 * rest paid in another coin, its fee the merchant's. A "paid" is held to the payment — its track id, order, currency
 * and dollars, and no shortfall allowed on it. Its states: paid; new, waiting and paying wait, money in once a
 * transaction is on it; underpaid is held for support, and so is manual_accept — the merchant's own yes in OxaPay's
 * dashboard, which may follow a payment that came short —; refunding is held as money on its way back, refunded is
 * closed; expired is closed with nothing on it, waits while a transaction on it is being confirmed (OxaPay may yet say
 * paid), and is held with any other money on it; a state the shop does not know is asked about again, or held with
 * money on it. A hold says OxaPay confirmed the money only where its state does (paid, underpaid, manual_accept).
 * OxaPay's answers do not mark a test invoice: the payment itself does (`sandbox`), and is closed unasked once the
 * method is live (Services\OnlinePayments). A payment is known to its own merchant's key alone, and a key has no part
 * that names its merchant: one opened under any other key, a new one of the same merchant's too, is not asked about
 * (Contracts\CredentialBound). Its details kept on the payment (`payments.invoice`): the track id, the shop's reference
 * for it, the dollars asked, that mark and, unless it is a test one, the key's fingerprint. The track id is the
 * payment's reference.
 */
final class OxaPayGateway implements CredentialBound
{
    use OnlinePage;

    public const API = 'https://api.oxapay.com/v1';
    public const INVOICE = '/payment/invoice';
    public const PAYMENT = '/payment/';

    /** Minutes an invoice's page takes money, as OxaPay is asked (it takes 15 to LONGEST_MINUTES). */
    public const PAGE_MINUTES = 60;

    /** The longest a page of OxaPay's takes money: an end past it is no end of one. */
    private const LONGEST_MINUTES = 2_880;

    /** Its own host, which a page it sends a customer to is on (GatewayHttp::page()). */
    private const HOST = 'oxapay.com';

    /** An invoice's track id (digits, in OxaPay's examples): it goes in an address. */
    private const TRACK = '/^[A-Za-z0-9]{1,64}$/D';

    /** An answer's own `status`: done. OxaPay's HTTP status alone may differ from it. */
    private const DONE = 200;

    /** The states that say money came, whatever else the answer names. */
    private const WITH_MONEY = ['paid', 'manual_accept', 'underpaid', 'refunding'];

    /** The most transactions of an invoice a log line names. */
    private const NAMED_MOST = 5;

    public function __construct(
        private readonly string $apiKey,
        private readonly bool $sandbox,
        private readonly ClientInterface $http,
        private readonly Encrypter $encrypter,
    ) {}

    /** The key an OxaPay method's row is stored under (payment_methods.driver): its driver's. */
    public static function key(): string
    {
        return 'oxapay';
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        $usd = $request->currency === Currency::USD ? $request->currencyAmount : null;
        if ($usd === null) {
            throw new GatewayUnavailableException('The OxaPay payment has no dollar amount to ask: switch «دلار آمریکا» on in «نرخ ارز»');
        }

        [$status, $answer] = $this->call('POST', self::INVOICE, ['json' => [
            'amount' => (float) $usd,
            'currency' => Currency::USD->value,
            'lifetime' => self::PAGE_MINUTES,
            // Left out, each of these is the merchant's dashboard setting: a shortfall allowed there would end as paid.
            'under_paid_coverage' => 0,
            'mixed_payment' => false,
            'fee_paid_by_payer' => 0,
            'callback_url' => $request->callbackUrl,
            'return_url' => $request->callbackUrl,
            'order_id' => $request->orderId,
            'description' => $request->description,
            'sandbox' => $this->sandbox,
        ]]);
        $data = self::data($status, $answer);
        if ($data === null) {
            throw new GatewayUnavailableException(self::refusal('would not open an invoice', $status, $answer));
        }
        $track = GatewayHttp::id($data['track_id'] ?? null, self::TRACK);
        $url = GatewayHttp::page($data['payment_url'] ?? null, self::HOST);
        if ($track === null || $url === null) {
            throw new GatewayUnavailableException(self::refusal('opened an invoice it did not describe', $status, $answer));
        }
        // Its end is a Unix time, which until() reads written with an "@"; one already past, or further than a page of
        // OxaPay's lasts, says nothing of a page just made.
        $end = GatewayHttp::whole($data['expired_at'] ?? null);
        $now = now()->getTimestamp();
        $believed = $end !== null && $end > $now && $end <= $now + self::LONGEST_MINUTES * 60;
        $until = OnlineInvoice::until($believed ? "@{$end}" : null, self::PAGE_MINUTES);
        // No money moves on a test invoice: it is never held for another key.
        $print = $this->sandbox ? null : $this->credentialPrint();

        return new OnlineInvoice($url, $until, $track, [
            'track_id' => $track,
            'ref' => $request->orderId,
            'usd' => $usd,
            'sandbox' => $this->sandbox,
        ] + ($print === null ? [] : [self::PRINT => $print]));
    }

    /** The fingerprint of the merchant API key the method has now (Contracts\CredentialBound). */
    public function credentialPrint(): ?string
    {
        return GatewayHttp::fingerprint($this->encrypter, $this->apiKey);
    }

    public function check(Payment $payment): OnlineVerdict
    {
        $track = $payment->invoice['track_id'] ?? null;
        if (!is_string($track) || preg_match(self::TRACK, $track) !== 1) {
            throw new GatewayUnavailableException("Payment #{$payment->id} keeps no OxaPay track id.");
        }
        if (GatewayHttp::otherCredential($payment, $this->credentialPrint())) {
            throw new GatewayUnavailableException("Payment #{$payment->id} was opened with another OxaPay merchant API key than its method has now: it is not asked with this one, which may know no such payment; put the old key back in the payment method to settle it, then ask the gateway again («استعلام از درگاه»)");
        }

        [$status, $answer] = $this->call('GET', self::PAYMENT . $track);
        $data = self::data($status, $answer);
        $state = $data['status'] ?? null;
        if ($data === null || !is_string($state) || GatewayHttp::id($data['track_id'] ?? null, self::TRACK) === null) {
            throw new GatewayUnavailableException(self::refusal("did not say what came of payment {$track}", $status, $answer));
        }
        // Its notices write «Paid» where its answers write «paid»: one case for both.
        $state = strtolower($state);
        $money = self::money($data['txs'] ?? null);
        $other = self::mismatch($payment, $data);
        if ($other !== null) {
            throw new GatewayUnavailableException($other, held: $money !== null || in_array($state, self::WITH_MONEY, true), unverified: match ($state) {
                'paid', 'underpaid', 'manual_accept' => null,
                'refunding', 'refunded' => UnverifiedHold::MoneyBack,
                default => UnverifiedHold::Unknown,
            });
        }

        return match ($state) {
            'paid' => self::paid($payment, $track, $data['under_paid_coverage'] ?? null),
            'new', 'waiting', 'paying' => OnlineVerdict::waiting(moneyIn: $money !== null),
            'underpaid' => throw self::held($payment, "OxaPay's payment {$track} was paid short", $money),
            // The merchant's own yes, which may follow a payment that came short: never taken for the sum asked.
            'manual_accept' => throw self::held($payment, "OxaPay's payment {$track} was accepted by hand in its dashboard, which does not say it was paid in full", $money),
            'refunding' => throw self::held($payment, "OxaPay is giving payment {$track} back", $money, UnverifiedHold::MoneyBack),
            'refunded' => OnlineVerdict::closed(),
            'expired' => match (true) {
                $money === null => OnlineVerdict::closed(),
                // Sent in time, not final yet: held by the shop itself once its review hours end (Tasks\OnlinePaymentsTask).
                self::isConfirming($data['txs'] ?? null) => OnlineVerdict::waiting(moneyIn: true),
                default => throw self::held($payment, "OxaPay's payment {$track} expired with money on it", $money, UnverifiedHold::Unknown),
            },
            default => throw $money === null
                ? new GatewayUnavailableException(self::refusal("said payment {$track} is in a state the shop does not know (" . GatewayHttp::said($state) . ')', $status, $answer))
                : self::held($payment, "OxaPay said payment {$track} is in a state the shop does not know (" . GatewayHttp::said($state) . ')', $money, UnverifiedHold::Unknown),
        };
    }

    /**
     * Paid in full by OxaPay's word — unless its answer says a shortfall was allowed on it, which the shop never asks
     * for: then "paid" may be less than asked, and support decides.
     */
    private static function paid(Payment $payment, string $track, mixed $coverage): OnlineVerdict
    {
        if ($coverage !== null && (!is_numeric($coverage) || (float) $coverage !== 0.0)) {
            throw self::held($payment, sprintf('OxaPay said payment %s is paid with a shortfall of %s%% allowed on it, which the shop did not ask', $track, self::written($coverage)), null);
        }

        return OnlineVerdict::paid($track);
    }

    /** A hold for support: what OxaPay said of the payment, and the coins it saw. */
    private static function held(Payment $payment, string $what, ?string $money, ?UnverifiedHold $unverified = null): GatewayUnavailableException
    {
        return new GatewayUnavailableException($what . ($money === null ? '' : " ({$money})") . ": support decides on payment #{$payment->id}", held: true, unverified: $unverified);
    }

    /**
     * What is not the payment's in OxaPay's answer about it: another track id, order, currency or price than the shop
     * asked — or one of them not said —; null when all are its own. The price is the invoice's, not what was paid of it.
     *
     * @param array<string, mixed> $data
     */
    private static function mismatch(Payment $payment, array $data): ?string
    {
        $asked = $payment->invoice ?? [];
        $usd = is_string($asked['usd'] ?? null) ? $asked['usd'] : null;
        $currency = $data['currency'] ?? null;
        $amount = Decimal::of($data['amount'] ?? null);
        if (GatewayHttp::id($data['track_id'] ?? null, self::TRACK) === ($asked['track_id'] ?? null)
            && ($data['order_id'] ?? null) === ($asked['ref'] ?? '')
            && is_string($currency) && strtoupper($currency) === Currency::USD->value
            && $usd !== null && $amount === Decimal::canonical($usd)) {
            return null;
        }

        return sprintf(
            'OxaPay answered about track id %s, order %s, for %s %s — not payment #%d\'s track id %s, order %s, %s USD',
            self::written($data['track_id'] ?? null),
            self::written($data['order_id'] ?? null),
            self::written($data['amount'] ?? null),
            self::written($currency),
            $payment->id,
            (string) ($asked['track_id'] ?? '?'),
            (string) ($asked['ref'] ?? '?'),
            $usd ?? '?',
        );
    }

    /**
     * The money OxaPay saw on an invoice (`txs`), each transaction's amount in its own coin, for the log; null for none —
     * no transaction, or failed ones alone. What cannot be read as a transaction is never taken for nothing.
     */
    private static function money(mixed $transactions): ?string
    {
        if ($transactions === null || $transactions === []) {
            return null;
        }
        $seen = [];
        foreach (is_array($transactions) ? $transactions : [$transactions] as $transaction) {
            if (!is_array($transaction)) {
                $seen[] = 'a transaction not described';
            } elseif (!is_string($transaction['status'] ?? null) || strtolower($transaction['status']) !== 'failed') {
                $seen[] = self::written($transaction['amount'] ?? null) . ' ' . self::written($transaction['currency'] ?? null);
            }
        }

        return $seen === [] ? null : implode(', ', array_slice($seen, 0, self::NAMED_MOST)) . (count($seen) > self::NAMED_MOST ? ', …' : '');
    }

    /** Whether any transaction of an invoice (`txs`) is still being confirmed on its chain. */
    private static function isConfirming(mixed $transactions): bool
    {
        foreach (is_array($transactions) ? $transactions : [] as $transaction) {
            $status = is_array($transaction) ? $transaction['status'] ?? null : null;
            if (is_string($status) && strtolower($status) === 'confirming') {
                return true;
            }
        }

        return false;
    }

    /** A value of OxaPay's answer as a log line shows it: text as it is, anything else as JSON, cut short. */
    private static function written(mixed $value): string
    {
        return GatewayHttp::said(is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE));
    }

    /**
     * What OxaPay's answer carries (`data`), when the answer says it was done: HTTP 200 and its own `status` 200, which
     * may differ; null for anything else.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>|null
     */
    private static function data(int $status, array $answer): ?array
    {
        $data = $answer['data'] ?? null;

        return $status === self::DONE && GatewayHttp::code($answer['status'] ?? null) === self::DONE && is_array($data) ? $data : null;
    }

    /**
     * One call to OxaPay with the merchant's key (Drivers\GatewayHttp): its HTTP status and its JSON object.
     *
     * @param array<string, mixed> $options
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or no key to call with
     */
    private function call(string $method, string $path, array $options = []): array
    {
        if ($this->apiKey === '') {
            throw new GatewayUnavailableException('The OxaPay method has no merchant API key (or it no longer decrypts): enter it again in the payment method');
        }

        return GatewayHttp::call($this->http, 'OxaPay', $method, self::API . $path, $options, ['merchant_api_key' => $this->apiKey]);
    }

    /**
     * A log line of what OxaPay said: the HTTP status and its own when it differs, the field at fault, its message cut
     * short, and what they mean for the merchant.
     *
     * @param array<string, mixed> $answer
     */
    private static function refusal(string $what, int $status, array $answer): string
    {
        $code = GatewayHttp::code($answer['status'] ?? null);
        $error = is_array($answer['error'] ?? null) ? $answer['error'] : [];
        $field = GatewayHttp::said($error['key'] ?? null);
        $said = GatewayHttp::said($error['message'] ?? null);
        $said = $said === '' ? GatewayHttp::said($answer['message'] ?? null) : $said;
        $meaning = match (true) {
            in_array(401, [$status, $code], true), $status === 403 => ' — the merchant API key is wrong or switched off, or held to server IPs that are not this one: set the one OxaPay\'s dashboard shows (Merchant Service) in the payment method',
            in_array(404, [$status, $code], true) => ' — OxaPay knows no such payment under this key',
            in_array(429, [$status, $code], true) => ' — too many requests just now',
            in_array(400, [$status, $code], true) => ' — a field OxaPay would not take, the amount perhaps out of its bounds',
            default => '',
        };

        return "OxaPay {$what} (HTTP {$status}" . ($code === null || $code === $status ? '' : ", status {$code}") . ($field === '' ? '' : ", {$field}") . ')' . ($said === '' ? '' : ": {$said}") . $meaning;
    }
}
