<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\OxaPay\OxaPayGateway;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for OxaPay's API (v1), as its documentation describes it (docs.oxapay.com), for the merchant's key in
 * `merchant_api_key`: payment/invoice opens an invoice (its track id text of digits, its page on pay.oxapay.com, its end
 * the lifetime asked), payment/<track id> says its state in lower case, its price a JSON number, with the transactions on
 * it — each in the coin paid. Every answer is in OxaPay's envelope (`data`, `message`, `error`, `status`, `version`); a
 * key it does not know is an HTTP 403 whose own `status` is 401, as the live API answers one. Assumed, the documentation
 * being silent: a track id another key opened is a 404, and an invoice nothing was sent on has an empty `txs`. The
 * customer and the merchant move an invoice: send() (paying, its transaction being confirmed), pay(), payShort(),
 * accept() (the merchant's «accept» of one paid short), refunding(), refund(), expire() (with what is on it). notice()
 * is the body OxaPay posts of an invoice, its state capitalised as its webhook writes it. down() takes it out of reach.
 * Records each call. A Guzzle handler: TestCase::oxaPay() makes it the outgoing client's transport.
 */
final class FakeOxaPay
{
    /** The merchant's API key it knows. */
    public const KEY = 'K7Q2XW-9LM4RT-VB3NC6-D1FG5J';

    /** Another merchant's key it knows. */
    public const OTHER_KEY = 'P4HZ8S-2TYU6R-QW9ER3-MN5BV7';

    /** @var list<array{method: string, path: string, key: string, body: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<array-key, array{key: string, body: array<string, mixed>}> By track id: what each was opened with */
    public array $invoices = [];

    /** @var array<array-key, array<string, mixed>> By track id: each as payment/<track id> answers it */
    public array $payments = [];

    private bool $down = false;

    private int $next = 193139644;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        $key = $request->getHeaderLine('merchant_api_key');
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];
        $this->calls[] = ['method' => $request->getMethod(), 'path' => $path, 'key' => $key, 'body' => $body];
        if ($this->down) {
            return new RejectedPromise(new NetworkTimeoutException('cURL error 28: Operation timed out for ' . $request->getUri(), $request));
        }
        if (!in_array($key, [self::KEY, self::OTHER_KEY], true)) {
            return self::answer(403, [], 'The provided merchant API key is invalid. Please verify and try again.', 401);
        }
        $base = (string) parse_url(OxaPayGateway::API, PHP_URL_PATH);

        return match (true) {
            $request->getMethod() === 'POST' && $path === $base . OxaPayGateway::INVOICE => $this->open($key, $body),
            $request->getMethod() === 'GET' && preg_match('~^' . preg_quote($base . OxaPayGateway::PAYMENT, '~') . '([0-9]+)\z~', $path, $track) === 1 => $this->payment($key, $track[1]),
            default => throw new \LogicException("FakeOxaPay has no {$request->getMethod()} {$path}."),
        };
    }

    /** The customer sent `$amount` of a coin: seen on its chain, being confirmed. */
    public function send(string $track, float $amount = 0.5): void
    {
        $this->move($track, 'paying', [self::transaction($amount, 'confirming')]);
    }

    /** Paid in full, confirmed. */
    public function pay(string $track): void
    {
        $this->move($track, 'paid', [self::transaction(0.5, 'confirmed')]);
    }

    /** Paid less than asked, confirmed. */
    public function payShort(string $track): void
    {
        $this->move($track, 'underpaid', [self::transaction(0.2, 'confirmed')]);
    }

    /** The merchant accepted by hand, in the dashboard, what was paid short. */
    public function accept(string $track): void
    {
        $this->payShort($track);
        $this->move($track, 'manual_accept');
    }

    /** The merchant is giving back what was paid. */
    public function refunding(string $track): void
    {
        $this->pay($track);
        $this->move($track, 'refunding');
    }

    /** What was paid was given back. */
    public function refund(string $track): void
    {
        $this->pay($track);
        $this->move($track, 'refunded');
    }

    /** Its time ran out, with what is on it. */
    public function expire(string $track): void
    {
        $this->move($track, 'expired');
    }

    public function down(): void
    {
        $this->down = true;
    }

    public function up(): void
    {
        $this->down = false;
    }

    /** The only invoice opened so far — its track id. */
    public function onlyInvoice(): string
    {
        if (count($this->invoices) !== 1) {
            throw new \LogicException(count($this->invoices) . ' invoices were opened, not one.');
        }

        return (string) array_key_first($this->invoices);
    }

    /** @return list<array{method: string, path: string, key: string, body: array<string, mixed>}> The questions about that invoice */
    public function asks(string $track): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => $call['method'] === 'GET' && str_ends_with($call['path'], OxaPayGateway::PAYMENT . $track)));
    }

    /**
     * The body OxaPay posts to an invoice's callback address, saying `$state` whatever its state is.
     *
     * @return array<string, mixed>
     */
    public function notice(string $track, string $state): array
    {
        $payment = $this->payments[$track] ?? throw new \LogicException("FakeOxaPay has opened no invoice {$track}.");

        return ['track_id' => $track, 'status' => ucfirst($state), 'type' => 'invoice', 'module_name' => 'OxaPay', 'amount' => $payment['amount'], 'currency' => $payment['currency'], 'order_id' => $payment['order_id'], 'date' => $payment['date'], 'txs' => $payment['txs']];
    }

    /** @param array<string, mixed> $body */
    private function open(string $key, array $body): PromiseInterface
    {
        $amount = $body['amount'] ?? null;
        $lifetime = $body['lifetime'] ?? null;
        if ((!is_int($amount) && !is_float($amount)) || $amount <= 0) {
            return self::answer(400, [], 'Validation problem.', error: ['type' => 'validation_error', 'key' => 'amount', 'message' => 'The amount field must be greater than 0.']);
        }
        if (!is_int($lifetime) || $lifetime < 15 || $lifetime > 2880) {
            return self::answer(400, [], 'Validation problem.', error: ['type' => 'validation_error', 'key' => 'lifetime', 'message' => 'The lifetime field must be between 15 and 2880.']);
        }
        $track = (string) $this->next++;
        $now = now()->getTimestamp();
        $this->invoices[$track] = ['key' => $key, 'body' => $body];
        $this->payments[$track] = [
            'track_id' => $track,
            'type' => 'invoice',
            'status' => 'new',
            'txs' => [],
            'expired_at' => $now + $lifetime * 60,
            'date' => $now,
        ] + array_diff_key($body, ['sandbox' => true]);

        return self::answer(200, [
            'track_id' => $track,
            'payment_url' => "https://pay.oxapay.com/13355044/{$track}",
            'expired_at' => $now + $lifetime * 60,
            'date' => $now,
        ]);
    }

    private function payment(string $key, string $track): PromiseInterface
    {
        return ($this->invoices[$track]['key'] ?? null) === $key
            ? self::answer(200, $this->payments[$track])
            : self::answer(404, [], 'The requested resource was not found.');
    }

    /** @param list<array<string, mixed>>|null $transactions What is on it now; null for what was on it already */
    private function move(string $track, string $state, ?array $transactions = null): void
    {
        $payment = $this->payments[$track] ?? throw new \LogicException("FakeOxaPay has opened no invoice {$track}.");
        $this->payments[$track] = ['status' => $state, 'txs' => $transactions ?? $payment['txs']] + $payment;
    }

    /** @return array<string, mixed> A transaction as an invoice's answer lists one */
    private static function transaction(float $amount, string $status): array
    {
        return [
            'tx_hash' => '7f3a9c1e5b2d',
            'amount' => $amount,
            'currency' => 'USDT',
            'network' => 'Tron Network',
            'address' => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf',
            'status' => $status,
            'confirmations' => $status === 'confirmed' ? 20 : 1,
            'date' => now()->getTimestamp(),
        ];
    }

    /**
     * An answer in OxaPay's envelope, its own `status` the HTTP one unless `$own`.
     *
     * @param array<string, mixed> $data
     * @param array<string, string> $error
     */
    private static function answer(int $status, array $data, string $message = 'Operation completed successfully!', ?int $own = null, array $error = []): PromiseInterface
    {
        return new FulfilledPromise(new Response($status, ['Content-Type' => 'application/json'], json_encode(
            ['data' => (object) $data, 'message' => $message, 'error' => (object) $error, 'status' => $own ?? $status, 'version' => '1.0.0'],
            JSON_THROW_ON_ERROR,
        )));
    }
}
