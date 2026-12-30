<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\CryptoPay;

use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Contracts\SignedWebhook;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Drivers\OnlinePage;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\WebhookWord;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Support\Decimal;
use GuzzleHttp\ClientInterface;

/**
 * A Crypto Pay method's gateway, on its API (the app's token in `Crypto-Pay-API-Token`): an invoice is opened in US
 * dollars (createInvoice) — the dollars the shop asks of it (OnlineRequest) — for as long as the shop shows its page,
 * the shop's reference its `payload`, and the customer pays it in @CryptoBot in a coin they pick there. What came of it
 * is asked of getInvoices by the invoice's id, the one thing it finds an invoice by: paid, still active, or expired —
 * it has no other state, none for a part paid. A paid one is held to the payment: its payload, its currency and its
 * amount what was asked, else it is held for support (its `paid_amount` is in the coin, so never compared). An answer
 * that does not list the invoice — a token of another app — is no word that it was not paid. Its webhook, whose address
 * the owner sets once in the bot, is signed with the token (hear()) and only makes the shop ask: with none set, the
 * scheduler and the customer's «بررسی پرداخت» do. The test network is a host of its own with tokens of its own. A
 * payment is asked about only with the network and the app it was opened with — told by a keyed fingerprint of them
 * (Contracts\CredentialBound, credentialPrint()) —, and held for support should the shop give up on it first; one
 * opened on the test network, where no money moves, is closed unasked once the method is live (Services\OnlinePayments).
 * Its details kept on the payment (`payments.invoice`): the invoice's id, the shop's reference for it, the dollars asked,
 * the rate they were converted at, whether it was opened on the test network and, if not, that fingerprint
 * (`credential_print`, never the token). The invoice's id is the payment's reference, before it is paid and after.
 */
final class CryptoPayGateway implements SignedWebhook, CredentialBound
{
    use OnlinePage;

    public const LIVE = 'https://pay.crypt.bot/api';
    public const TESTNET = 'https://testnet-pay.crypt.bot/api';
    public const CREATE = '/createInvoice';
    public const INVOICES = '/getInvoices';

    /** The header a request carries the token in, and the one a webhook its signature. */
    public const TOKEN_HEADER = 'Crypto-Pay-API-Token';
    public const SIGNATURE_HEADER = 'crypto-pay-api-signature';

    /** Minutes an invoice takes money: the shop's page and, by `expires_in`, the invoice itself. */
    public const PAGE_MINUTES = 60;

    /** The host of an invoice's address in the bot, on either network (GatewayHttp::page()). */
    private const HOST = 't.me';

    /** An invoice's id: a number, kept as its digits. */
    private const ID = '/^[1-9][0-9]{0,18}$/D';

    /** The one event its webhook tells. */
    private const PAID_EVENT = 'invoice_paid';

    /** @param string $assets The coins an invoice takes, a comma between; '' for all Crypto Pay takes */
    public function __construct(
        private readonly string $token,
        private readonly bool $testnet,
        private readonly string $assets,
        private readonly ClientInterface $http,
        private readonly Encrypter $encrypter,
    ) {}

    /** The key a Crypto Pay method's row is stored under (payment_methods.driver): its driver's. */
    public static function key(): string
    {
        return 'cryptopay';
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        if ($request->currency !== Currency::USD || $request->currencyAmount === null) {
            throw new GatewayUnavailableException('The Crypto Pay payment has no dollar amount to ask: switch «دلار آمریکا» on in «نرخ ارز»');
        }
        $invoice = [
            'currency_type' => 'fiat',
            'fiat' => Currency::USD->value,
            'amount' => $request->currencyAmount,
            'description' => $request->description,
            'payload' => $request->orderId,
            // The button the bot shows once it is paid: back to the shop, which then asks.
            'paid_btn_name' => 'callback',
            'paid_btn_url' => $request->callbackUrl,
            'allow_comments' => false,
            'expires_in' => self::PAGE_MINUTES * 60,
        ];
        if ($this->assets !== '') {
            $invoice['accepted_assets'] = $this->assets;
        }

        [$status, $answer] = $this->call('POST', self::CREATE, ['json' => $invoice]);
        $made = self::result($status, $answer) ?? throw new GatewayUnavailableException(self::refusal('would not open an invoice', $status, $answer));
        $id = GatewayHttp::id($made['invoice_id'] ?? null, self::ID);
        $url = GatewayHttp::page($made['bot_invoice_url'] ?? null, self::HOST);
        if ($id === null || $url === null) {
            throw new GatewayUnavailableException(self::refusal('opened an invoice it did not describe', $status, $answer));
        }

        // No money moves on the test network: its payments are never held for another token.
        $print = $this->testnet ? null : $this->credentialPrint();

        return new OnlineInvoice($url, OnlineInvoice::until($made['expiration_date'] ?? null, self::PAGE_MINUTES), $id, [
            'invoice_id' => $id,
            'ref' => $request->orderId,
            'usd' => $request->currencyAmount,
            'rate' => $request->currencyRate,
            'test' => $this->testnet,
        ] + ($print === null ? [] : [self::PRINT => $print]));
    }

    /**
     * The fingerprint of the network and the app the method has now (Contracts\CredentialBound): the app told by what
     * stands before its token's «:», so a token made anew for the same app still asks about the old one's payments.
     * Should that part change with it, they are held for support, as another app's are.
     */
    public function credentialPrint(): ?string
    {
        $app = strstr($this->token, ':', true);

        return $app === false || $app === '' ? null : GatewayHttp::fingerprint($this->encrypter, ($this->testnet ? 'test' : 'main') . ":{$app}");
    }

    public function check(Payment $payment): OnlineVerdict
    {
        $kept = $payment->invoice ?? [];
        $id = GatewayHttp::id($kept['invoice_id'] ?? null, self::ID)
            ?? throw new GatewayUnavailableException("Payment #{$payment->id} keeps no Crypto Pay invoice id.");
        // The network it was opened on refuses the other's token; the other may have another invoice under its number.
        if (($kept['test'] ?? $this->testnet) !== $this->testnet) {
            throw new GatewayUnavailableException(sprintf(
                'Payment #%d was opened on Crypto Pay\'s %s network, and its method is on the %s network now, with that one\'s token: it is not asked with that; set the method back to the network and token it was opened with, then ask the gateway again («استعلام از درگاه»)',
                $payment->id,
                $this->testnet ? 'main' : 'test',
                $this->testnet ? 'test' : 'main',
            ));
        }
        // Never held by an ask: the old token back settles it; given up on first, it is held (OnlinePayments::close()).
        if (GatewayHttp::otherCredential($payment, $this->credentialPrint())) {
            throw new GatewayUnavailableException("Payment #{$payment->id} was opened with the token of another Crypto Pay app than its method has now: it is not asked with this one, which does not list its invoice; put the old app's token back in the payment method to settle it, then ask the gateway again («استعلام از درگاه»)");
        }

        // No `status` asked for: it takes no «expired», which it would then leave out.
        [$status, $answer] = $this->call('GET', self::INVOICES, ['query' => ['invoice_ids' => $id]]);
        $result = self::result($status, $answer) ?? throw new GatewayUnavailableException(self::refusal("did not say what came of invoice {$id}", $status, $answer));
        $invoice = self::listed($result, $id)
            ?? throw new GatewayUnavailableException("Crypto Pay does not list invoice {$id} of payment #{$payment->id} (HTTP {$status}): was the method's token changed to another app's?");

        $state = $invoice['status'] ?? null;

        return match ($state) {
            'paid' => $this->paid($payment, $id, $invoice),
            'active' => OnlineVerdict::waiting(),
            'expired' => OnlineVerdict::closed(),
            default => throw new GatewayUnavailableException(sprintf('Crypto Pay said invoice %s is in a state the shop does not know (%s)', $id, self::word($state) ?? 'none it could read')),
        };
    }

    /**
     * The webhook Crypto Pay sent, when signed with this method's token — HMAC-SHA256 of the body as it came, keyed with
     * the token's own SHA-256 —: the paid invoice it names, only for the shop to ask about (check()); none for another
     * event. Kept as one of the gateway's own things (`each`), so a payment it says was paid, and Crypto Pay then never
     * answers about, is held for support rather than given up on as unpaid. No token believes nothing.
     */
    public function hear(string $body, array $headers): ?WebhookWord
    {
        $signature = hash_hmac('sha256', $body, hash('sha256', $this->token, true));
        if ($this->token === '' || !hash_equals($signature, strtolower(trim($headers[self::SIGNATURE_HEADER] ?? '')))) {
            return null;
        }
        $update = json_decode($body, true);
        $invoice = is_array($update) && ($update['update_type'] ?? null) === self::PAID_EVENT ? ($update['payload'] ?? null) : null;
        $id = is_array($invoice) ? GatewayHttp::id($invoice['invoice_id'] ?? null, self::ID) : null;

        return $id === null ? new WebhookWord(null, []) : new WebhookWord($id, ['invoice_id' => $id], each: true);
    }

    /**
     * Paid, as Crypto Pay says: this payment's only with the shop's reference, in dollars and for the dollars asked —
     * another, or one that does not say them, is held for support.
     *
     * @param array<array-key, mixed> $invoice
     */
    private function paid(Payment $payment, string $id, array $invoice): OnlineVerdict
    {
        $kept = $payment->invoice ?? [];
        $reference = $invoice['payload'] ?? null;
        $fiat = $invoice['fiat'] ?? null;
        $amount = Decimal::of($invoice['amount'] ?? null);
        $asked = Decimal::of($kept['usd'] ?? null);
        if (!is_string($reference) || $reference !== ($kept['ref'] ?? null) || $fiat !== Currency::USD->value || $amount === null || $amount !== $asked) {
            throw new GatewayUnavailableException(sprintf(
                'Crypto Pay said invoice %s was paid for order %s, %s %s — not payment #%d\'s order %s, %s USD',
                $id,
                json_encode(is_string($reference) ? GatewayHttp::said($reference) : null, JSON_UNESCAPED_UNICODE),
                $amount ?? '?',
                self::word($fiat) ?? '?',
                $payment->id,
                json_encode($kept['ref'] ?? null),
                $asked ?? '?',
            ), held: true);
        }

        return OnlineVerdict::paid($id);
    }

    /**
     * The invoice of that id among those getInvoices answered — in `items`, as its clients read them, or in the bare list
     * its documentation speaks of —; null when it is not listed.
     *
     * @param array<array-key, mixed> $result
     * @return array<array-key, mixed>|null
     */
    private static function listed(array $result, string $id): ?array
    {
        $items = array_is_list($result) ? $result : ($result['items'] ?? null);
        foreach (is_array($items) ? $items : [] as $invoice) {
            if (is_array($invoice) && GatewayHttp::id($invoice['invoice_id'] ?? null, self::ID) === $id) {
                return $invoice;
            }
        }

        return null;
    }

    /**
     * What a call Crypto Pay did answers (`{"ok": true, "result": …}`); null for a refusal, or no answer of its own.
     *
     * @param array<string, mixed> $answer
     * @return array<array-key, mixed>|null
     */
    private static function result(int $status, array $answer): ?array
    {
        $result = $answer['result'] ?? null;

        return $status === 200 && ($answer['ok'] ?? null) === true && is_array($result) ? $result : null;
    }

    /**
     * One call to the method's network with the app's token (Drivers\GatewayHttp): its HTTP status and its JSON object.
     *
     * @param array<string, mixed> $options
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or no token to call with
     */
    private function call(string $method, string $path, array $options): array
    {
        if ($this->token === '') {
            throw new GatewayUnavailableException('The Crypto Pay method has no token (or it no longer decrypts): enter it again in the payment method');
        }

        return GatewayHttp::call($this->http, 'Crypto Pay', $method, ($this->testnet ? self::TESTNET : self::LIVE) . $path, $options, [self::TOKEN_HEADER => $this->token]);
    }

    /** A name of Crypto Pay's own — an error's, a state, a currency —, for a log line; null for anything else, never quoted. */
    private static function word(mixed $name): ?string
    {
        return GatewayHttp::id($name, '/^[A-Za-z0-9_]{1,64}$/D');
    }

    /**
     * A log line of what Crypto Pay said: the HTTP status, its error's name, and what they mean for the owner.
     *
     * @param array<string, mixed> $answer
     */
    private static function refusal(string $what, int $status, array $answer): string
    {
        $error = $answer['error'] ?? null;
        $name = is_array($error) ? self::word($error['name'] ?? null) : null;
        $meaning = match (true) {
            $status === 401 => ' — the token is wrong, revoked, or the other network\'s: set the one @CryptoBot shows for the app (@CryptoTestnetBot\'s in test mode) in the payment method',
            $status === 423 => ' — the app or its owner\'s account is suspended at Crypto Bot: see the bot',
            $status === 429 => ' — too many requests just now',
            $name === 'AMOUNT_TOO_SMALL' => ' — less than Crypto Pay takes in one invoice: raise the method\'s least amount',
            default => '',
        };

        return "Crypto Pay {$what} (HTTP {$status}" . ($name === null ? '' : ", {$name}") . "){$meaning}";
    }
}
