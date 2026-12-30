<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\CoinPayments\CoinPaymentsGateway;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for the API of CoinPayments' new platform (v2), as its documentation describes it (docs.coinpayments.net),
 * for the integrations of ACCOUNTS, each on its instance's host alone: a call is answered only when its signature is made
 * as the documentation says, over the bytes that came, within a minute of its clock — else a 401 with no body, whatever
 * the cause. merchant/invoices opens an invoice (`invoices`, a list of the one made) and merchant/invoices/<id> says its
 * state in camelCase, what it asks and the payments made on it, each in its coin. The documentation shows no whole answer
 * of an invoice, so its shape is put together from its table of fields; assumed besides: an invoice nothing was sent on
 * has an empty `payments`, one of another account is a 404. The customer and CoinPayments move an invoice: see()
 * (pending, on its chain), confirm() (paid, not credited yet), pay() (completed), payShort() (unpaid, a part of it in),
 * timeOut() and cancel() (with what is on it). notice() is the body CoinPayments posts of an invoice. down() takes it
 * out of reach, clockAhead() sets its clock off the shop's. Records each call. A Guzzle handler:
 * TestCase::coinPayments() makes it the outgoing client's transport.
 */
final class FakeCoinPayments
{
    /** The merchant's integration it knows, on instance A. */
    public const CLIENT = '4f8b9d2e-1234-5678-9abc-def012345678';
    public const SECRET = 'Zk3Qm8Tq5Rw2Yp9Lx7Vb4Nc6Hs1Jd0Fg';

    /** Another account's, on instance B. */
    public const OTHER_CLIENT = '9c1d7e3a-8765-4321-bcde-0f1e2d3c4b5a';
    public const OTHER_SECRET = 'Wp6Lk2Xv9Bn4Mz7Qr1Ty5Uh8Gd3Sf0Ja';

    /** A client id with its instance and its secret. */
    private const ACCOUNTS = [
        self::CLIENT => ['a', self::SECRET],
        self::OTHER_CLIENT => ['b', self::OTHER_SECRET],
    ];

    /** Tether on TRON: the coin's id and its symbol. */
    public const USDT = ['9:TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 'USDT.TRC20'];

    /** CoinPayments' test coin. */
    public const LTCT = ['1002', 'LTCT'];

    /** @var list<array{method: string, path: string, client: string, body: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<string, array{client: string, body: array<string, mixed>}> By id: what each was opened with */
    public array $invoices = [];

    /** @var array<string, array<string, mixed>> By id: each as merchant/invoices/<id> answers it */
    public array $answers = [];

    private bool $down = false;

    /** Seconds its clock is ahead of the shop's (behind it, when negative). */
    private int $ahead = 0;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        $client = $request->getHeaderLine('X-CoinPayments-Client');
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];
        $this->calls[] = ['method' => $request->getMethod(), 'path' => $path, 'client' => $client, 'body' => $body];
        if ($this->down) {
            return new RejectedPromise(new NetworkTimeoutException('cURL error 28: Operation timed out for ' . $request->getUri(), $request));
        }
        if (!$this->signs($request, $client)) {
            return new FulfilledPromise(new Response(401));
        }

        return match (true) {
            $request->getMethod() === 'POST' && $path === CoinPaymentsGateway::INVOICES => $this->open($request, $client, $body),
            $request->getMethod() === 'GET' && preg_match('~^' . preg_quote(CoinPaymentsGateway::INVOICES, '~') . '/([0-9a-f-]+)\z~', $path, $id) === 1 => $this->invoice($client, $id[1]),
            default => throw new \LogicException("FakeCoinPayments has no {$request->getMethod()} {$path}."),
        };
    }

    /** The customer's coins seen on their chain: pending. */
    public function see(string $id): void
    {
        $this->move($id, 'pending', [self::payment('detected', '0.5')]);
    }

    /** Confirmed, not credited to the merchant yet: `paid`. */
    public function confirm(string $id): void
    {
        $this->move($id, 'paid', [self::payment('confirmed', '0.5')]);
    }

    /**
     * Credited to the merchant: completed, in `$coin`.
     *
     * @param array{string, string} $coin
     */
    public function pay(string $id, array $coin = self::USDT): void
    {
        $this->move($id, 'completed', [self::payment('completed', '0.5', $coin)]);
    }

    /** A part of the sum came, the invoice still open for the rest. */
    public function payShort(string $id): void
    {
        $this->move($id, 'unpaid', [self::payment('confirmed', '0.2')]);
    }

    /** Its hour over: what came on it waits to be refunded. */
    public function timeOut(string $id): void
    {
        $this->close($id, 'timedOut', 'timedOutWaitingRefund');
    }

    /** Cancelled by the merchant: what came on it waits to be refunded. */
    public function cancel(string $id): void
    {
        $this->close($id, 'cancelled', 'cancelledWaitingRefund');
    }

    public function down(): void
    {
        $this->down = true;
    }

    /** Back in reach. */
    public function up(): void
    {
        $this->down = false;
    }

    /** Its clock and the shop's differ from now on: CoinPayments' is `$seconds` ahead (behind, when negative). */
    public function clockAhead(int $seconds): void
    {
        $this->ahead = $seconds;
    }

    /** The only invoice opened so far — its id. */
    public function onlyInvoice(): string
    {
        if (count($this->invoices) !== 1) {
            throw new \LogicException(count($this->invoices) . ' invoices were opened, not one.');
        }

        return (string) array_key_first($this->invoices);
    }

    /** @return list<array{method: string, path: string, client: string, body: array<string, mixed>}> The asks about invoice `$id` */
    public function asks(string $id): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => $call['path'] === CoinPaymentsGateway::INVOICES . '/' . $id));
    }

    /** @return array<string, mixed> The body CoinPayments posts to an invoice's address, its type and state in PascalCase */
    public function notice(string $id, string $type): array
    {
        return [
            'id' => '7d0f6c1e-0000-4000-8000-000000000001',
            'type' => $type,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z', now()->getTimestamp()),
            'invoice' => ['id' => $id, 'invoiceId' => $this->answers[$id]['invoiceId'] ?? null, 'state' => substr($type, strlen('Invoice'))],
        ];
    }

    /**
     * One payment of an invoice.
     *
     * @param array{string, string} $coin
     * @return array<string, mixed>
     */
    public static function payment(string $state, ?string $amount, array $coin = self::USDT): array
    {
        return ['paymentCurrencyId' => $coin[0], 'paymentCurrencySymbol' => $coin[1], 'expectedAmount' => '0.5', 'actualAmount' => $amount, 'isActive' => true, 'confirmations' => 1, 'requiredConfirmations' => 19, 'state' => $state];
    }

    /** Whether the call is signed by the account of `$client`, on its instance's host, within a minute of CoinPayments' clock. */
    private function signs(RequestInterface $request, string $client): bool
    {
        [$instance, $secret] = self::ACCOUNTS[$client] ?? [null, ''];
        $at = $request->getHeaderLine('X-CoinPayments-Timestamp');
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $at, new \DateTimeZone('UTC'));
        $message = "\xEF\xBB\xBF" . $request->getMethod() . $request->getUri() . $client . $at . $request->getBody();

        return $request->getUri()->getHost() === "{$instance}-api.coinpayments.net"
            && $moment !== false && abs($moment->getTimestamp() - now()->getTimestamp() - $this->ahead) <= 60
            && hash_equals(base64_encode(hash_hmac('sha256', $message, $secret, true)), $request->getHeaderLine('X-CoinPayments-Signature'));
    }

    /** @param array<string, mixed> $body */
    private function open(RequestInterface $request, string $client, array $body): PromiseInterface
    {
        $total = $body['amount']['total'] ?? null;
        $errors = array_filter([
            'currency' => ($body['currency'] ?? null) === CoinPaymentsGateway::USD ? null : ['The currency is not known.'],
            'amount.total' => is_string($total) && $total === ($body['amount']['breakdown']['subtotal'] ?? null) && $total === ($body['items'][0]['amount'] ?? null) ? null : ['The total must be the sum of the items.'],
            'contentType' => $request->getHeaderLine('Content-Type') === 'application/json' ? null : ['The body must be JSON.'],
        ]);
        if ($errors !== []) {
            return self::answer(400, ['type' => 'https://tools.ietf.org/html/rfc7231#section-6.5.1', 'title' => 'One or more validation errors occurred.', 'status' => 400, 'errors' => $errors]);
        }
        $id = sprintf('0a1b2c3d-0000-4000-8000-%012d', count($this->invoices) + 1);
        $instance = self::ACCOUNTS[$client][0] ?? '';
        $this->invoices[$id] = ['client' => $client, 'body' => $body];
        $this->answers[$id] = [
            'id' => $id,
            'invoiceId' => $body['invoiceId'] ?? null,
            'status' => 'unpaid',
            'currency' => ['id' => CoinPaymentsGateway::USD, 'symbol' => 'USD', 'type' => 'fiat', 'decimalPlaces' => 2],
            'amount' => $body['amount'],
            'created' => gmdate('Y-m-d\TH:i:s\Z', now()->getTimestamp()),
            'payments' => [],
        ];

        return self::answer(200, ['invoices' => [[
            'id' => $id,
            'link' => "https://{$instance}-checkout.coinpayments.net/invoice/?invoice-id={$id}",
            'checkoutLink' => "https://{$instance}-checkout.coinpayments.net/checkout/?invoice-id={$id}",
            'payment' => null,
            'hotWallet' => null,
        ]]]);
    }

    private function invoice(string $client, string $id): PromiseInterface
    {
        return ($this->invoices[$id]['client'] ?? null) === $client
            ? self::answer(200, $this->answers[$id])
            : self::answer(404, ['type' => 'https://tools.ietf.org/html/rfc7231#section-6.5.4', 'title' => 'Not Found', 'status' => 404]);
    }

    /** @param list<array<string, mixed>> $payments */
    private function move(string $id, string $state, array $payments): void
    {
        if (!isset($this->answers[$id])) {
            throw new \LogicException("FakeCoinPayments has opened no invoice {$id}.");
        }
        $this->answers[$id] = ['status' => $state, 'payments' => $payments] + $this->answers[$id];
    }

    private function close(string $id, string $state, string $refund): void
    {
        $payments = $this->answers[$id]['payments'] ?? [];
        $this->move($id, $state, array_map(static fn(array $payment): array => ['state' => $refund, 'isActive' => false] + $payment, is_array($payments) ? array_values($payments) : []));
    }

    /** @param array<string, mixed> $body */
    private static function answer(int $status, array $body): PromiseInterface
    {
        return new FulfilledPromise(new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR)));
    }
}
