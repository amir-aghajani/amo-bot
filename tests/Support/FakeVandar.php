<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\Vandar\VandarGateway;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for Vandar's IPG API v4, as its documentation describes it: send takes a payment in Rial (at least 1,000;
 * past MOST the business's level refuses it, code IPG_TRANSACTION_AMOUNT_LIMIT_EXCEEDED; a callback off the gateway's
 * domain, DOMAIN, refused) for a token; transaction says code 1 once the customer paid (pay()) — its amount the sum
 * sent, plus the fee when the customer pays it (`$customerPaysFee`) —, 2 once verified, 3 expired (expire()), 4 failed
 * (fail()); before the customer paid it refuses the token, HTTP 422 with status 0 — how it says that is not written down
 * — or, with `$unpaidAsWrong`, says code 0 (its information wrong); verify answers a paid one once (status 1, its amount
 * as "1000.00"), then that the result was given before (or what `$verifySays` makes it say). A key but KEY, or a server's IP not the gateway's (`$otherIp`), is refused in the words its
 * documentation lists. Every refusal is HTTP 422 with status 0 and its words in `errors`. down() takes it out of reach.
 * Records each call. A Guzzle handler: TestCase::vandar() makes it the outgoing client's transport.
 */
final class FakeVandar
{
    /** The gateway's API key it knows. */
    public const KEY = 'f3a9c2e1b7d4a6f8e0c1b2a3d4e5f6a7b8c9d0e1';

    /** The domain the gateway is registered for. */
    public const DOMAIN = 'shop.example';

    /** The most one payment may be at the business's level, Rial. */
    public const MOST = 2_000_000_000;

    /** Vandar's fee on each payment, Rial. */
    public const FEE = 2_000;

    /** Shaparak's fee it names beside it, Rial. */
    public const SHAPARAK_FEE = 1_200;

    /** Whether the gateway is set to have the customer pay the fee on top. */
    public bool $customerPaysFee = false;

    /**
     * What verify says, whatever the payment's state, when set: 0 that the result was given before (another call verified
     * it a moment ago), 2 that it was verified before, 3 that its 20 minutes passed — each HTTP 422 with that status.
     */
    public ?int $verifySays = null;

    /** Whether transaction answers a token not paid yet with code 0 (status 1), rather than refusing it. */
    public bool $unpaidAsWrong = false;

    /** Whether every call is refused for this server's IP, as one not registered for the gateway is. */
    public bool $otherIp = false;

    /** @var list<array{path: string, body: array<string, mixed>}> */
    public array $calls = [];

    /**
     * By token. `paid`: what the customer paid, when the test set it; `written`: what transaction writes as its amount,
     * when the test set it.
     *
     * @var array<string, array{amount: int, state: string, body: array<string, mixed>, paid?: int, written?: mixed, trans_id: int}>
     */
    public array $payments = [];

    private bool $down = false;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];
        $this->calls[] = ['path' => $path, 'body' => $body];
        if ($this->down) {
            return new RejectedPromise(new ConnectException('ipg.vandar.io is out of reach in this test.', $request));
        }
        $key = $body['api_key'] ?? null;
        if (!is_string($key) || $key === '') {
            return self::refuse('وارد کردن api key الزامی است');
        }
        if ($key !== self::KEY) {
            return self::refuse('api_key معتبر نیست');
        }
        if ($this->otherIp) {
            return self::refuse('IP پذیرنده معتبر نیست');
        }
        $base = (string) parse_url(VandarGateway::API, PHP_URL_PATH);

        return match ($path) {
            $base . VandarGateway::SEND => $this->send($body),
            $base . VandarGateway::TRANSACTION => $this->transaction($body),
            $base . VandarGateway::VERIFY => $this->verify($body),
            default => throw new \LogicException("FakeVandar has no {$request->getMethod()} {$path}."),
        };
    }

    /** The customer paid on the bank's page. */
    public function pay(string $token): void
    {
        $this->payment($token)['state'] = 'paid';
    }

    /** The customer gave up, or the bank refused: Vandar told the shop's address FAILED. */
    public function fail(string $token): void
    {
        $this->payment($token)['state'] = 'failed';
    }

    /** Its 20 minutes passed before a verify. */
    public function expire(string $token): void
    {
        $this->payment($token)['state'] = 'expired';
    }

    public function down(): void
    {
        $this->down = true;
    }

    /** The only payment sent so far — its token. */
    public function onlyToken(): string
    {
        if (count($this->payments) !== 1) {
            throw new \LogicException(count($this->payments) . ' payments were sent, not one.');
        }

        return (string) array_key_first($this->payments);
    }

    /** @return list<array{path: string, body: array<string, mixed>}> The calls whose path ends so */
    public function callsTo(string $end): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => str_ends_with($call['path'], $end)));
    }

    /** @param array<string, mixed> $body */
    private function send(array $body): PromiseInterface
    {
        $amount = $body['amount'] ?? null;
        $callback = $body['callback_url'] ?? null;
        if ($amount === null) {
            return self::refuse('وارد کردن amount الزامی است');
        }
        if (!is_int($amount)) {
            return self::refuse('amount باید عدد یا رشته‌ای از اعداد باشد');
        }
        if ($amount < 1000) {
            return self::refuse('amount نباید کوچکتر از 1000 باشد.');
        }
        if ($amount > self::MOST) {
            return self::answer(422, ['status' => 0, 'code' => 'IPG_TRANSACTION_AMOUNT_LIMIT_EXCEEDED', 'message' => 'مبلغ تراکنش از سطح شما بیشتر‌است.', 'errors' => ['مبلغ تراکنش از سطح شما بیشتر‌است.']]);
        }
        if (!is_string($callback) || $callback === '') {
            return self::refuse('وارد کردن callback_url الزامی است');
        }
        if (strlen($callback) >= 255) {
            return self::answer(500, ['message' => 'Server Error']);
        }
        if (parse_url($callback, PHP_URL_HOST) !== self::DOMAIN) {
            return self::refuse('آدرس بازگشتی معتبر نیست');
        }
        $token = strtoupper(bin2hex(random_bytes(8)));
        $this->payments[$token] = ['amount' => $amount, 'state' => 'new', 'body' => $body, 'trans_id' => random_int(100_000_000_000, 199_999_999_999)];

        return self::answer(200, ['status' => 1, 'token' => $token]);
    }

    /** @param array<string, mixed> $body */
    private function transaction(array $body): PromiseInterface
    {
        $payment = $this->payments[(string) ($body['token'] ?? '')] ?? null;
        if ($payment === null) {
            return self::refuse(($body['token'] ?? '') === '' ? 'وارد کردن token الزامی است' : 'token معتبر نیست');
        }
        $code = match ($payment['state']) {
            'paid' => 1,
            'verified' => 2,
            'expired' => 3,
            'failed' => 4,
            default => null,
        };
        if ($code === null && !$this->unpaidAsWrong) {
            return self::refuse('تراکنش با خطا مواجه شده است');
        }
        if ($code === null) {
            return self::answer(200, ['status' => 1, 'code' => 0, 'message' => 'اطلاعات تراکنش اشتباه است']);
        }

        return self::answer(200, [
            'status' => 1,
            'amount' => array_key_exists('written', $payment) ? $payment['written'] : (string) $this->paidAmount($payment),
            'wage' => (string) self::FEE,
            'shaparakWage' => (string) self::SHAPARAK_FEE,
            'transId' => $payment['trans_id'],
            'refnumber' => 'GmshtyjwKSuZXT81+6o9nKIkOcW00000PY05opjBoF',
            'trackingCode' => '230006',
            'factorNumber' => $payment['body']['factorNumber'] ?? null,
            'mobile' => null,
            'description' => $payment['body']['description'] ?? null,
            'cardNumber' => '603799******6299',
            'cid' => 'ECC1F6931DDC1B8A0892293774836F3FFAC4A3C9D34997405F340FCC1BDDED82',
            'createdAt' => '2026-12-06 18:19:55',
            'paymentDate' => '2026-12-06 18:21:50',
            'code' => $code,
            'message' => $code === 1 ? 'Confirm requierd' : 'Not confirmable',
            'wage_transaction' => null,
        ]);
    }

    /** @param array<string, mixed> $body */
    private function verify(array $body): PromiseInterface
    {
        $token = (string) ($body['token'] ?? '');
        $payment = $this->payments[$token] ?? null;
        if ($payment === null) {
            return self::refuse($token === '' ? 'وارد کردن token الزامی است' : 'token معتبر نیست');
        }
        if ($this->verifySays !== null) {
            return self::answer(422, ['status' => $this->verifySays, 'errors' => [match ($this->verifySays) {
                2 => 'تراکنش از قبل تایید شده است',
                3 => 'تراکنش منقضی شده است',
                default => 'نتیجه تراکنش قبلا از طرف وندار اعلام گردیده.',
            }]]);
        }

        return match ($payment['state']) {
            'paid' => $this->verified($token),
            'verified', 'failed' => self::refuse('نتیجه تراکنش قبلا از طرف وندار اعلام گردیده.'),
            'expired' => self::answer(422, ['status' => 3, 'errors' => ['تراکنش منقضی شده است']]),
            default => self::refuse('تراکنش با خطا مواجه شده است'),
        };
    }

    private function verified(string $token): PromiseInterface
    {
        $this->payments[$token]['state'] = 'verified';
        $payment = $this->payments[$token];
        $paid = $this->paidAmount($payment);

        return self::answer(200, [
            'status' => 1,
            'amount' => $paid . '.00',
            'realAmount' => $this->customerPaysFee ? $payment['amount'] : $payment['amount'] - self::FEE,
            'wage' => (string) self::FEE,
            'shaparakWage' => (string) self::SHAPARAK_FEE,
            'transId' => $payment['trans_id'],
            'factorNumber' => $payment['body']['factorNumber'] ?? null,
            'mobile' => null,
            'description' => $payment['body']['description'] ?? null,
            'cardNumber' => '603799******7999',
            'paymentDate' => '2026-12-06 14:36:30',
            'cid' => null,
            'message' => 'ok',
            'wage_transaction' => null,
        ]);
    }

    /**
     * What the customer paid, Rial: the sum sent — the fee on top when they pay it —, or what the test set (`paid`).
     *
     * @param array{amount: int, paid?: int} $payment
     */
    private function paidAmount(array $payment): int
    {
        return $payment['paid'] ?? $payment['amount'] + ($this->customerPaysFee ? self::FEE : 0);
    }

    /** @return array{amount: int, state: string, body: array<string, mixed>, paid?: int, written?: mixed, trans_id: int} */
    private function &payment(string $token): array
    {
        if (!isset($this->payments[$token])) {
            throw new \LogicException("FakeVandar has sent no payment {$token}.");
        }

        return $this->payments[$token];
    }

    private static function refuse(string $words): PromiseInterface
    {
        return self::answer(422, ['status' => 0, 'errors' => [$words]]);
    }

    /** @param array<string, mixed> $body */
    private static function answer(int $status, array $body): PromiseInterface
    {
        return new FulfilledPromise(new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
    }
}
