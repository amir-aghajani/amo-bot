<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\CryptoPay\CryptoPayGateway;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for the Crypto Pay API (1.6), as its documentation describes it, on both its networks — each a host of its
 * own that knows its own app's token in `Crypto-Pay-API-Token` and its own invoices —: createInvoice opens an invoice in
 * a fiat currency (its id a number, its address in the bot), getInvoices lists those asked for by id, in `items` as the
 * API's clients read them (the documentation says only "array of Invoice") — a bare list with `$bare`. Another token is a 401
 * `UNAUTHORIZED`, as the API itself answers; an amount under `$least` a 400 `AMOUNT_TOO_SMALL`, as its clients report
 * it. pay() is the customer paying an invoice in the bot, expire() its time over, forget() an invoice no longer listed;
 * edit() writes over what it says of one. webhook() writes the update it sends of an invoice paid, signed as its
 * documentation says. down() takes it out of reach, up() brings it back. Records each call. A Guzzle handler:
 * TestCase::outgoingFake() makes it the outgoing client's transport.
 */
final class FakeCryptoPay
{
    /** The token of the app on the main network, and of the one on the test network. */
    public const TOKEN = '123456:AAzQcZWQqQAbsfgPnOLr4FHC8Doa4L7KryC';
    public const TEST_TOKEN = '654321:AAtEsTWQqQAbsfgPnOLr4FHC8Doa4L7TeSt';

    /** The token the main network's app has: another once its owner had it made anew, its invoices the same. */
    public string $token = self::TOKEN;

    /** The fewest dollars an invoice may be for, as its 400 says. */
    public string $least = '0.01';

    /** Whether getInvoices answers a bare list. */
    public bool $bare = false;

    /** @var list<array{method: string, host: string, path: string, token: string, body: array<string, mixed>, query: array<array-key, mixed>}> */
    public array $calls = [];

    /** @var array<int, array<string, mixed>> By id: each invoice as the API writes it */
    public array $invoices = [];

    private int $next = 4_200_000;

    private bool $down = false;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $uri = $request->getUri();
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];
        parse_str($uri->getQuery(), $query);
        $token = $request->getHeaderLine('Crypto-Pay-API-Token');
        $this->calls[] = ['method' => $request->getMethod(), 'host' => $uri->getHost(), 'path' => $uri->getPath(), 'token' => $token, 'body' => $body, 'query' => $query];
        if ($this->down) {
            return new RejectedPromise(new NetworkTimeoutException("cURL error 28: Operation timed out for {$uri}", $request));
        }
        $test = match ($uri->getHost()) {
            parse_url(CryptoPayGateway::LIVE, PHP_URL_HOST) => false,
            parse_url(CryptoPayGateway::TESTNET, PHP_URL_HOST) => true,
            default => throw new \LogicException("FakeCryptoPay is not at {$uri}."),
        };
        if ($token !== ($test ? self::TEST_TOKEN : $this->token)) {
            return self::error(401, 'UNAUTHORIZED');
        }

        return match ("{$request->getMethod()} {$uri->getPath()}") {
            'POST /api/createInvoice' => $this->create($body, $test),
            'GET /api/getInvoices' => $this->list($query, $test),
            default => throw new \LogicException("FakeCryptoPay has no {$request->getMethod()} {$uri->getPath()}."),
        };
    }

    /** The customer paid the invoice in the bot: its dollars in Tether, the fee taken from what the owner gets. */
    public function pay(string $id): void
    {
        $amount = (string) $this->invoice($id)['amount'];
        $this->edit($id, [
            'status' => 'paid',
            'paid_asset' => 'USDT',
            'paid_amount' => bcmul($amount, '1.0012', 6),
            'paid_fiat_rate' => '0.9988',
            'paid_usd_rate' => '0.9988',
            'fee_asset' => 'USDT',
            'fee_amount' => 0.03,
            'paid_at' => self::moment(now()->getTimestamp()),
            'paid_anonymously' => false,
        ]);
    }

    /** Its time over, unpaid. */
    public function expire(string $id): void
    {
        $this->edit($id, ['status' => 'expired']);
    }

    /**
     * What it says of the invoice, `$fields` over it — null for a field it leaves out.
     *
     * @param array<string, mixed> $fields
     */
    public function edit(string $id, array $fields): void
    {
        $this->invoices[(int) $id] = array_filter($fields + $this->invoice($id), static fn(mixed $value): bool => $value !== null);
    }

    /** An invoice it no longer lists. */
    public function forget(string $id): void
    {
        unset($this->invoices[(int) $id]);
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

    /** @return list<array{method: string, host: string, path: string, token: string, body: array<string, mixed>, query: array<array-key, mixed>}> The calls whose path ends so */
    public function callsTo(string $end): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => str_ends_with($call['path'], $end)));
    }

    /**
     * The update it posts of the invoice (`$fields` over the update), signed with `$token`: HMAC-SHA256 of the body as it is
     * sent, keyed with the token's SHA-256.
     *
     * @param array<string, mixed> $fields
     * @return array{body: string, headers: array<string, string>}
     */
    public function webhook(string $id, array $fields = [], string $token = self::TOKEN): array
    {
        $body = json_encode($fields + ['update_id' => 1, 'update_type' => 'invoice_paid', 'request_date' => self::moment(now()->getTimestamp()), 'payload' => self::shown($this->invoice($id))], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return ['body' => $body, 'headers' => ['Content-Type' => 'application/json', 'crypto-pay-api-signature' => hash_hmac('sha256', $body, hash('sha256', $token, true))]];
    }

    /** @return array<string, mixed> */
    private function invoice(string $id): array
    {
        return $this->invoices[(int) $id] ?? throw new \LogicException("FakeCryptoPay has no invoice {$id}.");
    }

    /** @param array<string, mixed> $body */
    private function create(array $body, bool $test): PromiseInterface
    {
        $amount = $body['amount'] ?? null;
        if (($body['currency_type'] ?? null) !== 'fiat' || !is_string($body['fiat'] ?? null) || !is_string($amount) || preg_match('/^\d+(?:\.\d+)?\z/', $amount) !== 1) {
            return self::error(400, 'AMOUNT_INVALID');
        }
        if (bccomp($amount, $this->least, 8) < 0) {
            return self::error(400, 'AMOUNT_TOO_SMALL');
        }
        $id = ++$this->next;
        $hash = 'IV' . bin2hex(random_bytes(5));
        $bot = $test ? 'CryptoTestnetBot' : 'CryptoBot';
        $sent = array_intersect_key($body, array_flip(['currency_type', 'fiat', 'amount', 'accepted_assets', 'description', 'payload', 'paid_btn_name', 'paid_btn_url', 'allow_comments']));
        $this->invoices[$id] = ['invoice_id' => $id, 'hash' => $hash, 'test' => $test] + $sent + [
            'pay_url' => "https://t.me/{$bot}?start={$hash}",
            'bot_invoice_url' => "https://t.me/{$bot}?start={$hash}",
            // Their real hosts are not documented.
            'mini_app_invoice_url' => "https://mini.example/{$hash}",
            'web_app_invoice_url' => "https://web.example/{$hash}",
            'allow_anonymous' => true,
            'status' => 'active',
            'created_at' => self::moment(now()->getTimestamp()),
        ] + (is_int($body['expires_in'] ?? null) ? ['expiration_date' => self::moment(now()->getTimestamp() + $body['expires_in'])] : []);

        return self::answer(200, ['ok' => true, 'result' => self::shown($this->invoices[$id])]);
    }

    /** @param array<array-key, mixed> $query */
    private function list(array $query, bool $test): PromiseInterface
    {
        if (isset($query['status']) && !in_array($query['status'], ['active', 'paid'], true)) {
            return self::error(400, 'STATUS_INVALID');
        }
        $ids = is_string($query['invoice_ids'] ?? null) ? explode(',', $query['invoice_ids']) : [];
        $items = array_values(array_filter(
            $this->invoices,
            static fn(array $invoice): bool => $invoice['test'] === $test && in_array((string) $invoice['invoice_id'], $ids, true) && ($query['status'] ?? $invoice['status']) === $invoice['status'],
        ));
        $items = array_map(self::shown(...), $items);

        return self::answer(200, ['ok' => true, 'result' => $this->bare ? $items : ['items' => $items]]);
    }

    /**
     * @param array<string, mixed> $invoice
     * @return array<string, mixed>
     */
    private static function shown(array $invoice): array
    {
        return array_diff_key($invoice, ['test' => true]);
    }

    private static function moment(int $at): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $at);
    }

    private static function error(int $status, string $name): PromiseInterface
    {
        return self::answer($status, ['ok' => false, 'error' => ['code' => $status, 'name' => $name]]);
    }

    /** @param array<string, mixed> $body */
    private static function answer(int $status, array $body): PromiseInterface
    {
        return new FulfilledPromise(new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
    }
}
