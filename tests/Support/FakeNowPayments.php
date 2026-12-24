<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\NowPayments\NowPaymentsGateway;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for NOWPayments' API (v1), as its Postman collection describes it, for the merchant's key in `x-api-key`:
 * invoice opens an invoice in a fiat currency (201, its id as text and its page on nowpayments.io); payment/<id> says
 * one of its payments' state (its ids numbers, as its examples write them). Its refusals are shaped as the collection's
 * other errors are (`{statusCode, code, message}`), their codes assumed — the collection shows none for these calls: a
 * key it does not know is a 403 `INVALID_API_KEY`, an invoice under `least` dollars a 400 `AMOUNT_MINIMAL_ERROR`, a
 * payment it never made a 404 `NOT_FOUND`. A notice of an invoice's payment names the invoice (`invoice_id`), as its
 * list of payments does. pick() is the customer choosing a coin on an invoice's page — a payment of it, waiting; a coin
 * picked again another payment of it, assumed too —, and the others move a payment as NOWPayments does: confirming(),
 * confirmed(), sending(), finish() (in full, or `$paid` of it), payShort() (partially_paid), fail(), expire(),
 * refund(); repeat() is a deposit sent again to a payment's address (a payment of its own, its parent named).
 * ipn() writes the notice NOWPayments sends of a payment — its body that payment as payment/<id> answers it — signed as
 * its documentation's PHP example signs it (keys sorted, JSON with slashes as they are), or as its Node.js one does
 * (`node`: letters as they are, a list an object of its indexes). down() takes it out of reach, up() brings it back. Records each call. A
 * Guzzle handler: TestCase::nowPayments() makes it the outgoing client's transport.
 */
final class FakeNowPayments
{
    /** The merchant's API key it knows. */
    public const KEY = 'NP7Q2XW-9LM4RT8-VB3NC6Z-D1FG5JK';

    /** The secret it signs the merchant's notices with. */
    public const IPN_SECRET = 'ipn_7Hq2Xw9Lm4Rt8Vb3';

    /** The fewest dollars an invoice may be for (its coin's least), as its 400 says. */
    public string $least = '0.10';

    /** @var list<array{method: string, path: string, key: string, body: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<string, array<string, mixed>> By id: the body each was opened with */
    public array $invoices = [];

    /** @var array<int, array<string, mixed>> By id: each payment as payment/<id> answers it */
    public array $payments = [];

    private bool $down = false;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];
        $this->calls[] = ['method' => $request->getMethod(), 'path' => $path, 'key' => $request->getHeaderLine('x-api-key'), 'body' => $body];
        if ($this->down) {
            return new RejectedPromise(new NetworkTimeoutException('cURL error 28: Operation timed out for ' . $request->getUri(), $request));
        }
        if ($request->getHeaderLine('x-api-key') !== self::KEY) {
            return self::error(403, 'INVALID_API_KEY', 'Invalid api key');
        }
        $base = (string) parse_url(NowPaymentsGateway::API, PHP_URL_PATH);

        return match (true) {
            $request->getMethod() === 'POST' && $path === $base . '/invoice' => $this->open($body),
            $request->getMethod() === 'GET' && preg_match('~^' . preg_quote($base, '~') . '/payment/([0-9]+)\z~', $path, $id) === 1 => $this->payment((int) $id[1]),
            default => throw new \LogicException("FakeNowPayments has no {$request->getMethod()} {$path}."),
        };
    }

    /** The customer chose `$coin` on the invoice's page: a payment of it, waiting for the coin. Its id. */
    public function pick(string $invoice, string $coin = 'usdttrc20'): int
    {
        $opened = $this->invoices[$invoice] ?? throw new \LogicException("FakeNowPayments has opened no invoice {$invoice}.");
        $id = random_int(1_000_000_000, 9_999_999_999);
        $usd = (float) $opened['price_amount'];
        $this->payments[$id] = [
            'payment_id' => $id,
            'invoice_id' => (int) $invoice,
            'payment_status' => 'waiting',
            'pay_address' => 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE',
            'payin_extra_id' => null,
            'price_amount' => $usd,
            'price_currency' => $opened['price_currency'],
            // A dollar's worth of Tether, and a little for the network.
            'pay_amount' => round($usd * 1.01, 6),
            'actually_paid' => 0,
            'pay_currency' => $coin,
            'order_id' => $opened['order_id'] ?? null,
            'order_description' => $opened['order_description'] ?? null,
            'purchase_id' => random_int(1_000_000_000, 9_999_999_999),
            'outcome_amount' => round($usd * 0.99, 6),
            'outcome_currency' => $coin,
            'payout_hash' => null,
            'payin_hash' => null,
            'created_at' => gmdate('Y-m-d\TH:i:s.000\Z', now()->getTimestamp()),
            'updated_at' => gmdate('Y-m-d\TH:i:s.000\Z', now()->getTimestamp()),
            'type' => 'crypto2crypto',
            'payment_extra_ids' => null,
        ];

        return $id;
    }

    /** The coin seen on its chain, being confirmed. */
    public function confirming(int $id): void
    {
        $this->move($id, 'confirming', $this->payments[$id]['pay_amount']);
    }

    /** Confirmed on its chain. */
    public function confirmed(int $id): void
    {
        $this->move($id, 'confirmed', $this->payments[$id]['pay_amount']);
    }

    /** On its way to the merchant's wallet. */
    public function sending(int $id): void
    {
        $this->move($id, 'sending', $this->payments[$id]['pay_amount']);
    }

    /** Finished: paid in full — or `$paid` of the coin, as a merchant may mark finished one paid a little short. */
    public function finish(int $id, ?float $paid = null): void
    {
        $this->move($id, 'finished', $paid ?? $this->payments[$id]['pay_amount']);
    }

    /** Less than asked came: partially_paid. */
    public function payShort(int $id, float $paid): void
    {
        $this->move($id, 'partially_paid', $paid);
    }

    /** Failed — with money on it, or none. */
    public function fail(int $id, bool $withMoney = false): void
    {
        $this->move($id, 'failed', $withMoney ? $this->payments[$id]['pay_amount'] : 0);
    }

    /** Its time over — with money on it, or none. */
    public function expire(int $id, bool $withMoney = false): void
    {
        $this->move($id, 'expired', $withMoney ? $this->payments[$id]['pay_amount'] : 0);
    }

    /** The coin sent back to the customer. */
    public function refund(int $id): void
    {
        $this->move($id, 'refunded', $this->payments[$id]['actually_paid']);
    }

    /** A state of NOWPayments' own the shop does not know. */
    public function state(int $id, string $state): void
    {
        $this->payments[$id]['payment_status'] = $state;
    }

    /** A deposit sent again to the payment's address: a payment of its own, of the same invoice, its parent named. Its id. */
    public function repeat(int $parent, float $paid): int
    {
        $id = random_int(1_000_000_000, 9_999_999_999);
        $this->payments[$id] = ['payment_id' => $id, 'payment_status' => 'finished', 'actually_paid' => $paid, 'pay_amount' => $paid, 'parent_payment_id' => $parent, 'origin_type' => 'REPEATED'] + $this->payments[$parent];
        $this->payments[$parent]['payment_extra_ids'] = [$id];

        return $id;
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

    /** The only invoice opened so far — its id. */
    public function onlyInvoice(): string
    {
        if (count($this->invoices) !== 1) {
            throw new \LogicException(count($this->invoices) . ' invoices were opened, not one.');
        }

        return (string) array_key_first($this->invoices);
    }

    /** @return list<array{method: string, path: string, key: string, body: array<string, mixed>}> The calls whose path ends so */
    public function callsTo(string $end): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => str_ends_with($call['path'], $end)));
    }

    /**
     * NOWPayments' notice of payment `$id` as it posts it: the payment as payment/<id> answers it (with `$fields` over
     * it), signed with `$secret` the way its documentation's PHP example (`php`) or Node.js example (`node`) signs it.
     *
     * @param array<string, mixed> $fields
     * @return array{body: string, headers: array<string, string>}
     */
    public function ipn(int $id, array $fields = [], string $secret = self::IPN_SECRET, string $way = 'php'): array
    {
        $notice = $fields + ($this->payments[$id] ?? throw new \LogicException("FakeNowPayments has made no payment {$id}."))
            + ['fee' => ['currency' => 'usdttrc20', 'depositFee' => 0.09853637216235617, 'withdrawalFee' => 0, 'serviceFee' => 0]];
        $body = json_encode($notice, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return ['body' => $body, 'headers' => [
            'Content-Type' => 'application/json',
            'x-nowpayments-sig' => hash_hmac('sha512', $way === 'node' ? self::nodeWay($body) : self::phpWay($body), $secret),
        ]];
    }

    /** The string the documentation's PHP example signs: tksort() of the decoded body, json_encode() with slashes kept. */
    private static function phpWay(string $body): string
    {
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::tksort($data);

        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @param array<array-key, mixed> $array */
    private static function tksort(array &$array): void
    {
        ksort($array);
        foreach (array_keys($array) as $key) {
            if (is_array($array[$key])) {
                self::tksort($array[$key]);
            }
        }
    }

    /**
     * The string the documentation's Node.js example signs: JSON.stringify(sortObject(params)) — every letter as it is,
     * the line and paragraph separators (U+2028, U+2029) among them.
     */
    private static function nodeWay(string $body): string
    {
        return json_encode(self::stringified(self::sortObject(json_decode($body, true, 512, JSON_THROW_ON_ERROR))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Its sortObject(): every object's — and list's — keys sorted as text (Object.keys(obj).sort()), an object made of
     * each with its keys added in that order; anything else as it is.
     */
    private static function sortObject(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $keys = array_map('strval', array_keys($value));
        sort($keys, SORT_STRING);
        $sorted = new \stdClass();
        foreach ($keys as $key) {
            $sorted->{$key} = self::sortObject($value[$key]);
        }

        return $sorted;
    }

    /**
     * An object as JSON.stringify walks it: a JavaScript object lists its array-index keys ("0", "2", "10") first, by
     * their number, whatever order they were added in, then its other keys as they were added.
     */
    private static function stringified(mixed $value): mixed
    {
        if (!$value instanceof \stdClass) {
            return $value;
        }
        $indexes = [];
        $others = [];
        foreach (get_object_vars($value) as $key => $field) {
            $key = (string) $key;
            if (preg_match('/^(?:0|[1-9][0-9]*)$/D', $key) === 1 && (int) $key < 4_294_967_295) {
                $indexes[(int) $key] = $field;
            } else {
                $others[$key] = $field;
            }
        }
        ksort($indexes);
        $walked = new \stdClass();
        foreach ($indexes + $others as $key => $field) {
            $walked->{(string) $key} = self::stringified($field);
        }

        return $walked;
    }

    /** @param array<string, mixed> $body */
    private function open(array $body): PromiseInterface
    {
        $usd = $body['price_amount'] ?? null;
        if ((!is_float($usd) && !is_int($usd)) || !is_string($body['price_currency'] ?? null)) {
            return self::error(400, 'INVALID_REQUEST_PARAMS', 'price_amount and price_currency are required');
        }
        if (bccomp(sprintf('%.8F', $usd), $this->least, 8) < 0) {
            return self::error(400, 'AMOUNT_MINIMAL_ERROR', 'amountTo is too small');
        }
        $id = (string) random_int(1_000_000_000, 9_999_999_999);
        $this->invoices[$id] = $body;
        $now = gmdate('Y-m-d\TH:i:s.000\Z', now()->getTimestamp());

        return self::answer(201, [
            'id' => $id,
            'token_id' => (string) random_int(1_000_000_000, 9_999_999_999),
            'order_id' => $body['order_id'] ?? null,
            'order_description' => $body['order_description'] ?? null,
            'price_amount' => (string) $usd,
            'price_currency' => $body['price_currency'],
            'pay_currency' => $body['pay_currency'] ?? null,
            'ipn_callback_url' => $body['ipn_callback_url'] ?? null,
            'invoice_url' => "https://nowpayments.io/payment/?iid={$id}",
            'success_url' => $body['success_url'] ?? null,
            'cancel_url' => $body['cancel_url'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function payment(int $id): PromiseInterface
    {
        return isset($this->payments[$id]) ? self::answer(200, $this->payments[$id]) : self::error(404, 'NOT_FOUND', 'Payment not found');
    }

    private function move(int $id, string $state, float|int $paid): void
    {
        if (!isset($this->payments[$id])) {
            throw new \LogicException("FakeNowPayments has made no payment {$id}.");
        }
        $this->payments[$id]['payment_status'] = $state;
        $this->payments[$id]['actually_paid'] = $paid;
    }

    private static function error(int $status, string $code, string $message): PromiseInterface
    {
        return self::answer($status, ['status' => false, 'statusCode' => $status, 'code' => $code, 'message' => $message]);
    }

    /** @param array<string, mixed> $body */
    private static function answer(int $status, array $body): PromiseInterface
    {
        return new FulfilledPromise(new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
    }
}
