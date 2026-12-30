<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\CoinPayments;

use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Contracts\TakesRest;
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
use Psr\Log\LoggerInterface;

/**
 * A CoinPayments method's gateway, on its new platform's API (v2), at the host of the account's instance: an invoice is
 * opened in the US dollars the shop asks (OnlineRequest's) and the customer pays it on CoinPayments' page in a coin
 * they pick there, giving their name and e-mail, since CoinPayments refunds by e-mail. Each call is signed with the
 * client secret, which is never sent (signed()). CoinPayments answers about an invoice by the id it gave, so its
 * notices and the customer's return come to the payment's own callback address and are only a reason to ask. Only
 * `completed` is paid, held to the payment: its invoice, currency and dollars, and real coins not refunded since
 * (doubt()); else it is held. `pending`, `paid` (confirmed, not credited yet) and scheduledForPayout are money in,
 * waited for; unpaid waits while the shop's page is open, money in once a part of it came. An invoice timed out,
 * cancelled or deleted with money on it is held as money on its way back, which CoinPayments refunds; without any, one
 * timed out waits as an unpaid one does, since its customer may open it again, and one cancelled or deleted is closed,
 * for its customer to pay on a new page. A state the shop does not know is asked about again, or held with money on it.
 *
 * CoinPayments' free test coin (LTCT) completes an invoice of a live account too: alone on an invoice it is nothing
 * paid — neither delivered nor held, the payment closed once it completes —; beside a real coin it is held. An invoice
 * is its own account's: one opened under another client id or instance is not asked about (Contracts\CredentialBound).
 * Its details kept on the payment (`payments.invoice`): the invoice's id, the dollars asked and the account's
 * fingerprint. The invoice's id is the payment's reference.
 */
final class CoinPaymentsGateway implements CredentialBound, TakesRest
{
    use OnlinePage;

    /** The API's host by the account's instance: the letter its dashboard's address starts with. */
    public const API = [
        'a' => 'https://a-api.coinpayments.net',
        'b' => 'https://b-api.coinpayments.net',
        'c' => 'https://c-api.coinpayments.net',
    ];
    public const INVOICES = '/api/v2/merchant/invoices';

    /** CoinPayments' id of the US dollar, on every instance. */
    public const USD = '5057';

    /** The symbol of CoinPayments' test coin, which is worth nothing. */
    private const TEST_SYMBOL = 'LTCT';

    /** The test coin's id, not known to be its own on every instance: without the symbol beside it, it names no coin. */
    private const TEST_COIN = '1002';

    /** Minutes the shop keeps an invoice's page: as long as CoinPayments takes money on one, from when it is opened. */
    public const PAGE_MINUTES = 60;

    /** The notices asked for: each move of the invoice, a reason to ask. */
    private const NOTICES = ['invoicePending', 'invoicePaid', 'invoiceCompleted', 'invoiceCancelled', 'invoiceTimedOut'];

    /** Its own host, which a page it sends a customer to is on (GatewayHttp::page()). */
    private const HOST = 'coinpayments.net';

    /** An invoice's id (a UUID, in CoinPayments' examples): it goes in an address. */
    private const ID = '/^[A-Za-z0-9-]{1,64}$/D';

    /** A coin's id: digits, or its chain's and its contract's (`9:TR7N…`). */
    private const COIN = '/^[A-Za-z0-9:._-]{1,128}$/D';

    /** The mark a signed message starts with: UTF-8's byte-order mark. */
    private const MARK = "\xEF\xBB\xBF";

    /** The invoice's states that say money came, whatever its payments say. */
    private const WITH_MONEY = ['pending', 'paid', 'scheduledforpayout', 'completed'];

    /** Those that leave it to its payments to say whether any came. */
    private const WITHOUT_MONEY = ['unpaid', 'timedout', 'cancelled', 'deleted'];

    /** The states of one of its payments that say coins came and have not gone back, whatever amount is beside them. */
    private const COINS_CAME = ['detected', 'pending', 'confirmed', 'scheduledforpayout', 'completed'];

    /** Those that say its coins wait to go back to the customer: a coin picked and never sent may end in one, of 0. */
    private const REFUND_WAITS = ['cancelledwaitingrefund', 'timedoutwaitingrefund'];

    /** The one that says it was refunded, but not whether whole or only what was paid over the sum. */
    private const REFUNDED = 'refunded';

    /** Those that say its coins went back to the customer, whatever amount is left beside them. */
    private const REFUND_DONE = ['cancelledrefundprocessed', 'timedoutrefundprocessed', self::REFUNDED];

    /** The most payments of an invoice a log line names. */
    private const NAMED_MOST = 5;

    public function __construct(
        private readonly string $instance,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly ClientInterface $http,
        private readonly Encrypter $encrypter,
        private readonly LoggerInterface $logger,
    ) {}

    /** The key a CoinPayments method's row is stored under (payment_methods.driver): its driver's. */
    public static function key(): string
    {
        return 'coinpayments';
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        $usd = $request->currency === Currency::USD ? $request->currencyAmount : null;
        if ($usd === null) {
            throw new GatewayUnavailableException('The CoinPayments payment has no dollar amount to ask: switch «دلار آمریکا» on in «نرخ ارز»');
        }
        if (!str_starts_with($request->callbackUrl, 'https://')) {
            throw new GatewayUnavailableException('CoinPayments sends its notices to an https address only: APP_URL must start with https://');
        }

        [$status, $answer] = $this->call('POST', self::INVOICES, [
            'currency' => self::USD,
            'items' => [['name' => $request->description, 'quantity' => ['value' => 1, 'type' => 'quantity'], 'amount' => $usd]],
            'amount' => ['breakdown' => ['subtotal' => $usd], 'total' => $usd],
            'invoiceId' => $request->orderId,
            // No coin and no e-mail of the shop's making: the customer gives both on CoinPayments' page.
            'requireBuyerNameAndEmail' => true,
            'webhooks' => [['notificationsUrl' => $request->callbackUrl, 'notifications' => self::NOTICES]],
            'successUrl' => $request->callbackUrl,
            'cancelUrl' => $request->callbackUrl,
        ]);
        if ($status !== 200 && $status !== 201) {
            throw new GatewayUnavailableException(self::refusal('would not open an invoice', $status, $answer));
        }
        $made = is_array($answer['invoices'] ?? null) ? ($answer['invoices'][0] ?? null) : null;
        $id = is_array($made) ? GatewayHttp::id($made['id'] ?? null, self::ID) : null;
        $url = is_array($made) ? GatewayHttp::page($made['checkoutLink'] ?? null, self::HOST) : null;
        if ($id === null || $url === null) {
            throw new GatewayUnavailableException(self::refusal('opened an invoice it did not describe', $status, $answer));
        }
        $print = $this->credentialPrint();

        return new OnlineInvoice($url, OnlineInvoice::until(null, self::PAGE_MINUTES), $id, [
            'invoice_id' => $id,
            'usd' => $usd,
        ] + ($print === null ? [] : [self::PRINT => $print]));
    }

    /** The fingerprint of the account the method has now (Contracts\CredentialBound): its instance and client id. */
    public function credentialPrint(): ?string
    {
        return $this->clientId === '' ? null : GatewayHttp::fingerprint($this->encrypter, "{$this->instance}:{$this->clientId}");
    }

    public function check(Payment $payment): OnlineVerdict
    {
        $id = $payment->invoice['invoice_id'] ?? null;
        if (!is_string($id) || preg_match(self::ID, $id) !== 1) {
            throw new GatewayUnavailableException("Payment #{$payment->id} keeps no CoinPayments invoice id.");
        }
        if (GatewayHttp::otherCredential($payment, $this->credentialPrint())) {
            throw new GatewayUnavailableException("Payment #{$payment->id} was opened under another CoinPayments account (client id or instance) than its method keeps now: it is not asked with this one, which knows no such invoice; put the old account back in the payment method to settle it, then ask the gateway again («استعلام از درگاه»)");
        }

        [$status, $answer] = $this->call('GET', self::INVOICES . '/' . $id);
        $state = $answer['status'] ?? null;
        if ($status !== 200 || !is_string($state) || GatewayHttp::id($answer['id'] ?? null, self::ID) === null) {
            throw new GatewayUnavailableException(self::refusal("did not say what came of invoice {$id}", $status, $answer));
        }
        // Its answers write «timedOut» where its notices write «TimedOut»: one case for both.
        $state = strtolower($state);
        $paid = self::paidOn($answer['payments'] ?? null);
        $other = self::mismatch($payment, $answer);
        if ($other !== null) {
            // Confirmed only when completed beyond doubt, though not for this payment as it was asked.
            throw new GatewayUnavailableException(
                $other,
                held: $paid !== [] || in_array($state, self::WITH_MONEY, true),
                unverified: $state === 'completed' ? (self::doubt($paid)[1] ?? null) : UnverifiedHold::Unknown,
            );
        }
        // Its payments left out, not said to be none: no word that nothing came.
        if (!array_key_exists('payments', $answer) && in_array($state, self::WITHOUT_MONEY, true)) {
            throw new GatewayUnavailableException(self::refusal("did not say what was paid on invoice {$id}, {$state}", $status, $answer));
        }
        $real = self::real($paid);
        if ($real === [] && $paid !== [] && in_array($state, self::WITH_MONEY, true)) {
            return $this->paidInTestCoin($payment, $id, $state);
        }

        return match ($state) {
            'completed' => self::completed($payment, $id, $paid),
            // Confirmed or not, CoinPayments may still give it back: never delivered yet.
            'pending', 'paid', 'scheduledforpayout' => OnlineVerdict::waiting(moneyIn: true),
            'unpaid' => $real === [] ? self::whilePageOpen($payment) : OnlineVerdict::waiting(moneyIn: true),
            'timedout', 'cancelled', 'deleted' => match (true) {
                $real !== [] => throw self::held($payment, "CoinPayments' invoice {$id} is {$state} with money on it, which CoinPayments refunds to the customer by e-mail", $paid, UnverifiedHold::MoneyBack),
                // Timed out, its customer may open it again; cancelled or deleted, its page is dead: a new one is theirs.
                $state === 'timedout' => self::whilePageOpen($payment),
                default => OnlineVerdict::closed(),
            },
            default => throw $real === []
                ? new GatewayUnavailableException(self::refusal("said invoice {$id} is in a state the shop does not know (" . GatewayHttp::said($state) . ')', $status, $answer))
                : self::held($payment, "CoinPayments said invoice {$id} is in a state the shop does not know (" . GatewayHttp::said($state) . ')', $paid, UnverifiedHold::Unknown),
        };
    }

    /**
     * Paid in CoinPayments' test coin and nothing else, which is no money: closed once it completed — the invoice takes
     * no more, and its customer may pay again —, the log telling the owner how to end it; until then as an unpaid one.
     */
    private function paidInTestCoin(Payment $payment, string $id, string $state): OnlineVerdict
    {
        if ($state !== 'completed') {
            return self::whilePageOpen($payment);
        }
        $this->logger->warning('CoinPayments\' invoice {invoice} of payment #{id} was paid in its test coin (LTCT) alone, which is worth nothing: not delivered, taken as unpaid — switch LTCT off in CoinPayments\' Payment Settings, or anyone can pay with it', ['invoice' => $id, 'id' => $payment->id]);

        return OnlineVerdict::closed();
    }

    /**
     * Credited to the merchant by CoinPayments' word: paid, unless what is on it leaves a doubt. How short of the sum an
     * invoice may complete is the merchant's own setting at CoinPayments.
     *
     * @param list<array{coin: string|null, test: bool, back: string|null, said: string}> $paid
     */
    private static function completed(Payment $payment, string $id, array $paid): OnlineVerdict
    {
        $doubt = self::doubt($paid);
        if ($doubt !== null) {
            throw self::held($payment, "CoinPayments completed invoice {$id} {$doubt[0]}", $paid, $doubt[1]);
        }

        return OnlineVerdict::paid($id);
    }

    /**
     * Why the money on a completed invoice is not surely the merchant's, and what a hold says of it: each payment on it
     * has a refund, a coin of it is not named, or the test coin is among it; null when it surely is. A payment timed out
     * or cancelled goes back whole; one plainly refunded may have lost only what was paid over the sum, its customer owed
     * the order all the same, so the hold never says the money is on its way back.
     *
     * @param list<array{coin: string|null, test: bool, back: string|null, said: string}> $paid
     * @return array{string, UnverifiedHold}|null
     */
    private static function doubt(array $paid): ?array
    {
        $real = self::real($paid);
        $back = array_column($real, 'back');

        return match (true) {
            $back !== [] && !in_array(null, $back, true) => in_array(self::REFUNDED, $back, true)
                ? ['but refunded the customer all of it, or only what was paid over the sum', UnverifiedHold::Unknown]
                : ['but gave the money on it back to the customer, or is about to', UnverifiedHold::MoneyBack],
            $real === [], in_array(null, array_column($real, 'coin'), true) => ['without saying in which coin, which may be its test coin (LTCT)', UnverifiedHold::Unknown],
            count($real) < count($paid) => ['in its test coin (LTCT), which is worth nothing, beside a real one', UnverifiedHold::Unknown],
            default => null,
        };
    }

    /**
     * What came on an invoice but in the test coin: what may be money.
     *
     * @param list<array{coin: string|null, test: bool, back: string|null, said: string}> $paid
     * @return list<array{coin: string|null, test: bool, back: string|null, said: string}>
     */
    private static function real(array $paid): array
    {
        return array_values(array_filter($paid, static fn(array $one): bool => !$one['test']));
    }

    /**
     * A hold for support: what CoinPayments said of the invoice, and the coins it saw on it.
     *
     * @param list<array{coin: string|null, test: bool, back: string|null, said: string}> $paid
     */
    private static function held(Payment $payment, string $what, array $paid, UnverifiedHold $unverified): GatewayUnavailableException
    {
        $seen = implode(', ', array_column(array_slice($paid, 0, self::NAMED_MOST), 'said')) . (count($paid) > self::NAMED_MOST ? ', …' : '');

        return new GatewayUnavailableException($what . ($seen === '' ? '' : " ({$seen})") . ": support decides on payment #{$payment->id}", held: true, unverified: $unverified);
    }

    /**
     * What is not the payment's in CoinPayments' answer about it: another invoice, currency or total than the shop asked
     * — or one of them not said —; null when all are its own. The total is the invoice's, not what was paid of it.
     *
     * @param array<string, mixed> $answer
     */
    private static function mismatch(Payment $payment, array $answer): ?string
    {
        $asked = $payment->invoice ?? [];
        $usd = is_string($asked['usd'] ?? null) ? $asked['usd'] : null;
        $currency = is_array($answer['currency'] ?? null) ? ($answer['currency']['id'] ?? null) : null;
        $total = is_array($answer['amount'] ?? null) ? ($answer['amount']['total'] ?? null) : null;
        if (GatewayHttp::id($answer['id'] ?? null, self::ID) === ($asked['invoice_id'] ?? null)
            && GatewayHttp::id($currency, self::COIN) === self::USD
            && $usd !== null && Decimal::of($total) === Decimal::canonical($usd)) {
            return null;
        }

        return sprintf(
            'CoinPayments answered about invoice %s, for %s of currency %s — not payment #%d\'s invoice %s, %s of currency %s (USD)',
            self::written($answer['id'] ?? null),
            self::written($total),
            self::written($currency),
            $payment->id,
            (string) ($asked['invoice_id'] ?? '?'),
            $usd ?? '?',
            self::USD,
        );
    }

    /**
     * The payments of an invoice (`payments`) coins came on: each one's coin by its id (null when not surely named),
     * whether that is the test coin, its state when that is one of a refund (`back`), and how a log line says it; none
     * for an attempt nothing was sent on. What cannot be read as a payment is never taken for nothing.
     *
     * @return list<array{coin: string|null, test: bool, back: string|null, said: string}>
     */
    private static function paidOn(mixed $payments): array
    {
        $paid = [];
        foreach (is_array($payments) ? $payments : ($payments === null ? [] : [$payments]) as $one) {
            if (!is_array($one)) {
                $paid[] = ['coin' => null, 'test' => false, 'back' => null, 'said' => 'a payment not described'];
            } elseif (self::came($one)) {
                $coin = GatewayHttp::id($one['paymentCurrencyId'] ?? null, self::COIN);
                $symbol = $one['paymentCurrencySymbol'] ?? null;
                // By its symbol alone, in any letter case: money in a real coin is never taken for none by its id.
                $test = is_string($symbol) && strcasecmp(trim($symbol), self::TEST_SYMBOL) === 0;
                $state = self::stateOf($one);
                $paid[] = [
                    'coin' => !$test && $coin === self::TEST_COIN ? null : $coin,
                    'test' => $test,
                    'back' => in_array($state, [...self::REFUND_WAITS, ...self::REFUND_DONE], true) ? $state : null,
                    'said' => self::written($one['actualAmount'] ?? null) . ' ' . self::written($one['paymentCurrencySymbol'] ?? $one['paymentCurrencyId'] ?? null) . ', ' . self::written($one['state'] ?? null),
                ];
            }
        }

        return $paid;
    }

    /** @param array<array-key, mixed> $payment One of an invoice's: its state in small letters, null for none */
    private static function stateOf(array $payment): ?string
    {
        return is_string($payment['state'] ?? null) ? strtolower($payment['state']) : null;
    }

    /**
     * Whether coins came on a payment of an invoice: its state says so, or its amount is anything but nothing. One that
     * says no amount came to nothing only while it is just made; one waiting for its refund only when it says exactly 0.
     *
     * @param array<array-key, mixed> $payment
     */
    private static function came(array $payment): bool
    {
        $state = self::stateOf($payment);
        if (in_array($state, [...self::COINS_CAME, ...self::REFUND_DONE], true)) {
            return true;
        }
        $amount = $payment['actualAmount'] ?? null;

        return $amount === null ? $state !== 'created' : !is_numeric($amount) || (float) $amount !== 0.0;
    }

    /** A value of CoinPayments' answer as a log line shows it: text as it is, anything else as JSON, cut short. */
    private static function written(mixed $value): string
    {
        return GatewayHttp::said(is_string($value) ? $value : (string) json_encode($value));
    }

    /**
     * One call to CoinPayments, signed (Drivers\GatewayHttp): its HTTP status and its JSON object. The body is written
     * once, so what is signed is byte for byte what is sent.
     *
     * @param array<string, mixed>|null $body
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or no account to call with
     */
    private function call(string $method, string $path, ?array $body = null): array
    {
        $api = self::API[$this->instance] ?? null;
        if ($api === null || $this->clientId === '' || $this->clientSecret === '') {
            throw new GatewayUnavailableException('The CoinPayments method has no client id, client secret or instance (or its secret no longer decrypts): enter them again in the payment method');
        }
        $sent = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return GatewayHttp::call(
            $this->http,
            'CoinPayments',
            $method,
            $api . $path,
            $body === null ? [] : ['body' => $sent],
            $this->signed($method, $api . $path, $sent) + ($body === null ? [] : ['Content-Type' => 'application/json']),
        );
    }

    /**
     * The headers that say who calls: the client id, the moment (UTC, to the second) and the call's signature —
     * HMAC-SHA256 with the client secret, in base64, of the mark, the method, the whole address, those two and the body.
     *
     * @return array<string, string>
     */
    private function signed(string $method, string $url, string $body): array
    {
        $at = now()->utc()->format('Y-m-d\TH:i:s');

        return [
            'X-CoinPayments-Client' => $this->clientId,
            'X-CoinPayments-Timestamp' => $at,
            'X-CoinPayments-Signature' => base64_encode(hash_hmac('sha256', self::MARK . $method . $url . $this->clientId . $at . $body, $this->clientSecret, true)),
        ];
    }

    /**
     * A log line of what CoinPayments said: the HTTP status, the first field at fault with its words, and what they mean
     * for the merchant. Its 401 has no body and one meaning for each of its causes, so all are named.
     *
     * @param array<string, mixed> $answer
     */
    private static function refusal(string $what, int $status, array $answer): string
    {
        $said = '';
        foreach (is_array($answer['errors'] ?? null) ? $answer['errors'] : [] as $field => $words) {
            if (is_string($field) && is_array($words)) {
                $said = GatewayHttp::said($field . ': ' . GatewayHttp::said($words[0] ?? null));
                break;
            }
        }
        $meaning = match ($status) {
            400 => ' — a field CoinPayments would not take, the amount perhaps below the least it takes',
            401 => ' — one of these, CoinPayments does not say which: the client id or client secret is wrong or its integration switched off; the instance is not the letter the dashboard\'s address starts with; this server\'s clock is more than a minute off; the business is not verified at CoinPayments; or the integration\'s Allowed IPs leave this server\'s IP out',
            403 => ' — the integration may not do this: allow it to create and find invoices in CoinPayments\' dashboard (Integrations)',
            404 => ' — CoinPayments knows no such invoice under this account',
            429 => ' — too many requests just now',
            default => '',
        };

        return "CoinPayments {$what} (HTTP {$status})" . ($said === '' ? '' : ": {$said}") . $meaning;
    }
}
