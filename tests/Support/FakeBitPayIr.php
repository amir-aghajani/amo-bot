<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\BitPayIr\BitPayIrGateway;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for BitPay.ir's API v2.2, as its guide (gateway-help-v2.2.pdf) and its test guide (api-test-V2.pdf)
 * describe it — form fields in, a bare number or a JSON object out, always HTTP 200 (unless `status` says another): a
 * key that is not 52 characters is -1 on either call, and a well-formed one that is not API (or, on the test service,
 * /payment-test/, its published one) is -4, as the guide says of both. gateway-send opens a payment in Rial and answers
 * its id (from 1200), or -2 for an amount below 5,000 Rial, -3 for no return address, -4 for a wrong key or a live one
 * off the site the gateway is registered for (DOMAIN); gateway-result-second answers {status: 1, amount, cardNum,
 * factorId} the first time a paid transaction (pay()) of that payment is asked about, 11 with the same after, -4 for a
 * transaction it never made, one of another payment, one not paid (fail()) — or under a wrong key —, -2 or -3 for a
 * non-numeric id. down() takes it out of reach, up() back. Records each call. A Guzzle handler: TestCase::bitPayIr()
 * makes it the outgoing client's transport.
 */
final class FakeBitPayIr
{
    /** The live gateway's key it knows: 52 characters, as BitPay's are. */
    public const API = 'bp1x7-k2m9q-a8c3e5g7-h2j4k6m8n-0p2r4t6v8x0z1b3d5f7h9';

    /** The site the live gateway is registered for. */
    public const DOMAIN = 'shop.example';

    /** The masked card it says a paid transaction was paid with. */
    public const CARD = '603799******1234';

    /** @var list<array{path: string, form: array<string, string>}> */
    public array $calls = [];

    /** @var array<string, array{test: bool, amount: int, factorId: string, form: array<string, string>}> By id_get */
    public array $payments = [];

    /**
     * The transactions by trans_id: each one's payment, its state — paid, verified or failed — and what its answer says
     * beside the payment's own (`amount` or `factorId` written over, or left out as null).
     *
     * @var array<string, array{id_get: string, state: string, answer: array<string, mixed>}>
     */
    public array $transactions = [];

    /** The HTTP status its answers come in: BitPay's own are 200, a proxy's page in front of it may be anything. */
    public int $status = 200;

    private int $next = 1200;
    private int $nextTransaction = 25000;
    private bool $down = false;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        parse_str((string) $request->getBody(), $form);
        /** @var array<string, string> $form */
        $this->calls[] = ['path' => $path, 'form' => $form];
        if ($this->down) {
            return new RejectedPromise(new ConnectException('bitpay.ir is out of reach in this test.', $request));
        }
        $live = (string) parse_url(BitPayIrGateway::LIVE, PHP_URL_PATH);
        $test = (string) parse_url(BitPayIrGateway::TEST, PHP_URL_PATH);

        return match ($path) {
            $live . BitPayIrGateway::SEND => $this->send(false, $form),
            $test . BitPayIrGateway::SEND => $this->send(true, $form),
            $live . BitPayIrGateway::VERIFY => $this->verify(false, $form),
            $test . BitPayIrGateway::VERIFY => $this->verify(true, $form),
            default => throw new \LogicException("FakeBitPayIr has no {$request->getMethod()} {$path}."),
        };
    }

    /** The customer paid on its page: the transaction's id, as the return to the shop carries it. */
    public function pay(string $idGet): string
    {
        return $this->transaction($idGet, 'paid');
    }

    /** The customer gave up on its page, or the bank refused: the failed transaction's id, as the return carries it. */
    public function fail(string $idGet): string
    {
        return $this->transaction($idGet, 'failed');
    }

    public function down(): void
    {
        $this->down = true;
    }

    public function up(): void
    {
        $this->down = false;
    }

    /** The only payment opened so far — its id. */
    public function onlyPayment(): string
    {
        if (count($this->payments) !== 1) {
            throw new \LogicException(count($this->payments) . ' payments were opened, not one.');
        }

        return (string) array_key_first($this->payments);
    }

    /** @return list<array{path: string, form: array<string, string>}> The calls whose path ends so */
    public function callsTo(string $end): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => str_ends_with($call['path'], $end)));
    }

    /** @param array<string, string> $form */
    private function send(bool $test, array $form): PromiseInterface
    {
        $key = self::key($test, $form);
        if ($key !== null) {
            return $this->text((string) $key);
        }
        $amount = $form['amount'] ?? '';
        if (preg_match('/^\d+$/D', $amount) !== 1 || (int) $amount < 5000) {
            return $this->text('-2');
        }
        $redirect = $form['redirect'] ?? '';
        if ($redirect === '') {
            return $this->text('-3');
        }
        if (!$test && parse_url($redirect, PHP_URL_HOST) !== self::DOMAIN) {
            return $this->text('-4');
        }
        $id = (string) $this->next++;
        $factor = $form['factorId'] ?? '';
        $this->payments[$id] = ['test' => $test, 'amount' => (int) $amount, 'factorId' => preg_match('/^\d+$/D', $factor) === 1 ? $factor : '0', 'form' => $form];

        return $this->text($id);
    }

    /** @param array<string, string> $form */
    private function verify(bool $test, array $form): PromiseInterface
    {
        $key = self::key($test, $form);
        if ($key !== null) {
            return $this->json(['status' => $key]);
        }
        $trans = $form['trans_id'] ?? '';
        $id = $form['id_get'] ?? '';
        if (preg_match('/^\d+$/D', $trans) !== 1) {
            return $this->json(['status' => -2]);
        }
        if (preg_match('/^\d+$/D', $id) !== 1) {
            return $this->json(['status' => -3]);
        }
        $transaction = $this->transactions[$trans] ?? null;
        $payment = $this->payments[$id] ?? null;
        if ($transaction === null || $payment === null || $transaction['id_get'] !== $id || $payment['test'] !== $test || $transaction['state'] === 'failed') {
            return $this->json(['status' => -4]);
        }
        $status = $transaction['state'] === 'paid' ? 1 : 11;
        $this->transactions[$trans]['state'] = 'verified';

        return $this->json(array_filter(['status' => $status] + $transaction['answer'] + ['amount' => $payment['amount'], 'cardNum' => self::CARD, 'factorId' => $payment['factorId']], static fn(mixed $value): bool => $value !== null));
    }

    private function transaction(string $idGet, string $state): string
    {
        if (!isset($this->payments[$idGet])) {
            throw new \LogicException("FakeBitPayIr has opened no payment {$idGet}.");
        }
        $trans = (string) $this->nextTransaction++;
        $this->transactions[$trans] = ['id_get' => $idGet, 'state' => $state, 'answer' => []];

        return $trans;
    }

    /**
     * What the key in a call's form gets: null for the service's own; -1 for one that is not 52 characters, -4 for a
     * well-formed one that is not it.
     *
     * @param array<string, string> $form
     */
    private static function key(bool $test, array $form): ?int
    {
        $api = $form['api'] ?? '';

        return match (true) {
            $api === ($test ? BitPayIrGateway::TEST_API : self::API) => null,
            strlen($api) !== 52 => -1,
            default => -4,
        };
    }

    private function text(string $body): PromiseInterface
    {
        return new FulfilledPromise(new Response($this->status, ['Content-Type' => 'text/html; charset=UTF-8'], $body));
    }

    /** @param array<string, mixed> $body */
    private function json(array $body): PromiseInterface
    {
        return $this->text(json_encode($body, JSON_THROW_ON_ERROR));
    }
}
