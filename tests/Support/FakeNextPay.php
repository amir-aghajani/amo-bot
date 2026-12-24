<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\NextPay\NextPayGateway;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for NextPay's direct web service. As its documentation (nextpay.org/nx/docs) and samples describe it: both
 * calls are form bodies carrying the gateway's api_key (none -20, not a UUID -35, another -33); token issues a
 * transaction (code -1, a UUID `trans_id`) for an order id, a callback address (none -23) and an amount in Toman (none
 * -22); verify answers for a transaction (none -21, unknown -37) and its amount (another -24): -1 until the customer
 * pays (pay()), -3 while the bank has yet to answer (atBank()), -2 refused (fail()), -4 cancelled (cancel()), 0 paid —
 * with its amount, order id, masked card, Shaparak's reference and date. Assumed, its documentation silent: the least
 * amount it takes (MIN, -30), HTTP 200 for every answer (`$status` sends another), and a verified transaction verified
 * again answering 0 as before (verify is its inquiry too) — an assumption: `$verifiedAgain` makes it answer another code.
 * A payer-paid fee is not added to a transaction's amount unless `$payerFee` says so (untried live: a verify of the
 * shop's amount alone then answers -24). A paid answer's fields can be changed (`answer` on a transaction). down() takes
 * it out of reach. Records each call. A Guzzle handler: TestCase::nextPay() makes it the outgoing client's transport.
 */
final class FakeNextPay
{
    /** The gateway's api_key it knows. */
    public const KEY = '3f2a9c1e-7b4d-4e8a-9c21-5d6e7f8a9b0c';

    /** The least it takes, Toman. */
    private const MIN = 1000;

    /** What a verify of a transaction verified before answers: 0 as before, assumed — its documentation is silent. */
    public int $verifiedAgain = 0;

    /**
     * Toman NextPay adds to a transaction's amount for a fee its merchant has the payer pay — 0, assumed; set, verify takes
     * only the amount with the fee (another -24) and a paid one names it.
     */
    public int $payerFee = 0;

    /** The HTTP status every answer comes with: 200, assumed — its documentation names none. */
    public int $status = 200;

    /** @var list<array{path: string, body: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<string, array{amount: int, order_id: string, state: string, body: array<string, mixed>, answer: array<string, mixed>}> By trans_id */
    public array $transactions = [];

    private bool $down = false;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        parse_str((string) $request->getBody(), $body);
        /** @var array<string, mixed> $body */
        $this->calls[] = ['path' => $path, 'body' => $body];
        if ($this->down) {
            return new RejectedPromise(new ConnectException('nextpay.org is out of reach in this test.', $request));
        }
        if (!str_contains($request->getHeaderLine('Content-Type'), 'application/x-www-form-urlencoded')) {
            throw new \LogicException('FakeNextPay takes form bodies, as NextPay\'s samples send them.');
        }
        $key = $body['api_key'] ?? null;
        if (!is_string($key) || $key === '') {
            return $this->code(-20);
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $key) !== 1) {
            return $this->code(-35);
        }
        if ($key !== self::KEY) {
            return $this->code(-33);
        }
        $base = (string) parse_url(NextPayGateway::API, PHP_URL_PATH);

        return match ($path) {
            $base . NextPayGateway::TOKEN => $this->token($body),
            $base . NextPayGateway::VERIFY => $this->verify($body),
            default => throw new \LogicException("FakeNextPay has no {$request->getMethod()} {$path}."),
        };
    }

    /** The customer paid on the bank's page. */
    public function pay(string $id): void
    {
        $this->transaction($id)['state'] = 'paid';
    }

    /** The bank has yet to answer. */
    public function atBank(string $id): void
    {
        $this->transaction($id)['state'] = 'bank';
    }

    /** The bank or the customer refused. */
    public function fail(string $id): void
    {
        $this->transaction($id)['state'] = 'failed';
    }

    /** The customer cancelled. */
    public function cancel(string $id): void
    {
        $this->transaction($id)['state'] = 'cancelled';
    }

    public function down(): void
    {
        $this->down = true;
    }

    /** The only transaction issued so far — its id. */
    public function onlyTransaction(): string
    {
        if (count($this->transactions) !== 1) {
            throw new \LogicException(count($this->transactions) . ' transactions were issued, not one.');
        }

        return (string) array_key_first($this->transactions);
    }

    /** @return list<array{path: string, body: array<string, mixed>}> The calls whose path ends so */
    public function callsTo(string $end): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => str_ends_with($call['path'], $end)));
    }

    /** @param array<string, mixed> $body */
    private function token(array $body): PromiseInterface
    {
        $amount = $body['amount'] ?? null;
        if (!is_string($amount) || $amount === '') {
            return $this->code(-22);
        }
        if (preg_match('/^\d{1,12}$/D', $amount) !== 1 || ($body['currency'] ?? 'IRT') !== 'IRT') {
            return $this->code(-24);
        }
        if ((int) $amount < self::MIN) {
            return $this->code(-30);
        }
        if (!is_string($body['callback_uri'] ?? null) || $body['callback_uri'] === '') {
            return $this->code(-23);
        }
        if (!is_string($body['order_id'] ?? null) || $body['order_id'] === '') {
            return $this->code(-36);
        }
        $id = sprintf('%s-%s-4%s-a%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), substr(bin2hex(random_bytes(2)), 1), substr(bin2hex(random_bytes(2)), 1), bin2hex(random_bytes(6)));
        $this->transactions[$id] = ['amount' => (int) $amount, 'order_id' => $body['order_id'], 'state' => 'new', 'body' => $body, 'answer' => []];

        return $this->answer(['code' => -1, 'trans_id' => $id]);
    }

    /** @param array<string, mixed> $body */
    private function verify(array $body): PromiseInterface
    {
        $id = $body['trans_id'] ?? null;
        if (!is_string($id) || $id === '') {
            return $this->code(-21);
        }
        $transaction = $this->transactions[$id] ?? null;
        if ($transaction === null) {
            return $this->code(-37);
        }
        if (($body['amount'] ?? null) !== (string) ($transaction['amount'] + $this->payerFee) || ($body['currency'] ?? 'IRT') !== 'IRT') {
            return $this->code(-24);
        }

        return match ($transaction['state']) {
            'paid' => $this->verified($id),
            'verified' => $this->verifiedAgain === 0 ? $this->answer($this->paidAnswer($id)) : $this->code($this->verifiedAgain),
            'bank' => $this->code(-3),
            'failed' => $this->code(-2),
            'cancelled' => $this->code(-4),
            default => $this->code(-1),
        };
    }

    private function verified(string $id): PromiseInterface
    {
        $this->transactions[$id]['state'] = 'verified';

        return $this->answer($this->paidAnswer($id));
    }

    /** @return array<string, mixed> */
    private function paidAnswer(string $id): array
    {
        $transaction = $this->transactions[$id];

        return $transaction['answer'] + [
            'code' => 0,
            'amount' => $transaction['amount'] + $this->payerFee,
            'order_id' => $transaction['order_id'],
            'card_holder' => '6037-99**-****-1119',
            'customer_phone' => null,
            'Shaparak_Ref_Id' => '141196584609',
            'custom' => null,
            'created_at' => '1405-09-15 21:30:00',
        ];
    }

    /** @return array{amount: int, order_id: string, state: string, body: array<string, mixed>, answer: array<string, mixed>} */
    private function &transaction(string $id): array
    {
        if (!isset($this->transactions[$id])) {
            throw new \LogicException("FakeNextPay has issued no transaction {$id}.");
        }

        return $this->transactions[$id];
    }

    private function code(int $code): PromiseInterface
    {
        return $this->answer(['code' => $code]);
    }

    /** @param array<string, mixed> $body */
    private function answer(array $body): PromiseInterface
    {
        return new FulfilledPromise(new Response($this->status, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
    }
}
