<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\Zibal\ZibalGateway;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for Zibal's IPG API, as its documentation describes it (help.zibal.ir/ipg): v1/request makes a payment in
 * Rial — a track id of digits — (a callback off the gateway's registered website, DOMAIN, is result 106 for the gateway's
 * own merchant; an amount under 1,000 Rial 105, over 4,000,000,000 Rial 113); v1/inquiry says status -1 until the
 * customer pays (pay(): 2, paid and not verified) or not (fail(): 3, or a bank's status), with the amount and the bank
 * reference (none with `$namesNoAmount`); v1/verify says 100 the first time a paid one is verified (status 1 after), 201
 * after, 202 for one not paid — or what `$verifySays` makes it say. A track id it never made, or another merchant's, is
 * 203. Every answer is HTTP 200 with its `result`, as Zibal answers. A merchant but MERCHANT, OTHER_MERCHANT or the test
 * account's (`zibal`) is 102; ipLocked() makes every call of the gateway's own merchant 115. down() takes it out of reach.
 * Records each call. A Guzzle handler: TestCase::zibal() makes it the outgoing client's transport.
 */
final class FakeZibal
{
    /** The gateway's own merchant code it knows. */
    public const MERCHANT = '5f9a1c2b3d4e5f60718293a4';

    /** Another gateway's merchant code it knows: the same owner's second gateway at Zibal. */
    public const OTHER_MERCHANT = 'a1b2c3d4e5f60718293a4b5c';

    /** What verify says of a known track id, whatever its state, when set (as its `result`). */
    public ?int $verifySays = null;

    /** Whether inquiry and verify leave the amount out of their answers. */
    public bool $namesNoAmount = false;

    /** The website registered for the gateway. */
    public const DOMAIN = 'shop.example';

    /** The bank reference of a verified payment. */
    public const REF_NUMBER = 7712345;

    /** @var list<array{path: string, body: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<int, array{merchant: string, amount: int, status: int, body: array<string, mixed>}> By track id */
    public array $payments = [];

    private bool $down = false;

    private bool $ipLocked = false;

    private int $next = 3714061650;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];
        $this->calls[] = ['path' => $path, 'body' => $body];
        if ($this->down) {
            return new RejectedPromise(new ConnectException('gateway.zibal.ir is out of reach in this test.', $request));
        }
        $merchant = $body['merchant'] ?? null;
        if (!in_array($merchant, [self::MERCHANT, self::OTHER_MERCHANT, ZibalGateway::TEST_MERCHANT], true)) {
            return self::result(102, 'merchant یافت نشد.');
        }
        if ($this->ipLocked && $merchant === self::MERCHANT) {
            return self::result(115, 'ip شما در پنل کاربری ثبت نشده است.');
        }

        return match ($path) {
            ZibalGateway::REQUEST => $this->request($merchant, $body),
            ZibalGateway::INQUIRY => $this->inquiry($merchant, $body),
            ZibalGateway::VERIFY => $this->verify($merchant, $body),
            default => throw new \LogicException("FakeZibal has no {$request->getMethod()} {$path}."),
        };
    }

    /** The customer paid on Zibal's page: paid, not verified yet. */
    public function pay(int $track): void
    {
        $this->payment($track)['status'] = 2;
    }

    /** The customer gave up (3), or the bank refused (`$status`: 4 to 12). */
    public function fail(int $track, int $status = 3): void
    {
        $this->payment($track)['status'] = $status;
    }

    public function down(): void
    {
        $this->down = true;
    }

    /** The gateway is held to other server IPs at Zibal. */
    public function ipLocked(): void
    {
        $this->ipLocked = true;
    }

    /** The only payment made so far — its track id. */
    public function onlyPayment(): int
    {
        if (count($this->payments) !== 1) {
            throw new \LogicException(count($this->payments) . ' payments were made, not one.');
        }

        return (int) array_key_first($this->payments);
    }

    /** @return list<array{path: string, body: array<string, mixed>}> The calls to that path */
    public function callsTo(string $path): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => $call['path'] === $path));
    }

    /** @param array<string, mixed> $body */
    private function request(string $merchant, array $body): PromiseInterface
    {
        $amount = $body['amount'] ?? null;
        $callback = $body['callbackUrl'] ?? null;
        if (!is_string($callback) || $callback === '') {
            return self::result(140, 'callbackUrl ارسال نشده است.');
        }
        if (!is_int($amount) || $amount < 1000) {
            return self::result(105, 'amount باید حداقل 1,000 ریال باشد.');
        }
        if ($amount > 4_000_000_000) {
            return self::result(113, 'amount مبلغ تراکنش از سقف مجاز بیشتر است.');
        }
        if ($merchant !== ZibalGateway::TEST_MERCHANT && parse_url($callback, PHP_URL_HOST) !== self::DOMAIN) {
            return self::result(106, 'callbackUrl نامعتبر می‌باشد.');
        }
        $track = $this->next++;
        $this->payments[$track] = ['merchant' => $merchant, 'amount' => $amount, 'status' => -1, 'body' => $body];

        return self::answer(['trackId' => $track, 'result' => 100, 'message' => 'success']);
    }

    /** @param array<string, mixed> $body */
    private function inquiry(string $merchant, array $body): PromiseInterface
    {
        $track = $body['trackId'] ?? null;
        $payment = is_int($track) ? ($this->payments[$track] ?? null) : null;
        if ($payment === null || $payment['merchant'] !== $merchant) {
            return self::result(203, 'trackId نامعتبر می‌باشد.');
        }
        $paid = in_array($payment['status'], [1, 2], true);

        return self::answer(array_diff_key([
            'message' => 'success',
            'result' => 100,
            'refNumber' => $paid ? self::REF_NUMBER : null,
            'status' => $payment['status'],
            'amount' => $payment['amount'],
            'orderId' => $payment['body']['orderId'] ?? null,
            'description' => $payment['body']['description'] ?? null,
            'wage' => 0,
        ], $this->namesNoAmount ? ['amount' => true] : []));
    }

    /** @param array<string, mixed> $body */
    private function verify(string $merchant, array $body): PromiseInterface
    {
        $track = $body['trackId'] ?? null;
        $payment = is_int($track) ? ($this->payments[$track] ?? null) : null;
        if ($payment === null || $payment['merchant'] !== $merchant) {
            return self::result(203, 'trackId نامعتبر می‌باشد.');
        }
        if ($this->verifySays !== null) {
            return self::result($this->verifySays, match ($this->verifySays) {
                201 => 'قبلا تایید شده',
                202 => 'سفارش پرداخت نشده یا ناموفق بوده است.',
                default => 'خطا',
            });
        }

        return match ($payment['status']) {
            2 => $this->verified($track),
            1 => self::result(201, 'قبلا تایید شده'),
            default => self::result(202, 'سفارش پرداخت نشده یا ناموفق بوده است.'),
        };
    }

    private function verified(int $track): PromiseInterface
    {
        $this->payments[$track]['status'] = 1;
        $payment = $this->payments[$track];

        return self::answer(array_diff_key([
            'paidAt' => '2026-12-06T10:00:00.000000',
            'amount' => $payment['amount'],
            'result' => 100,
            'status' => 1,
            'refNumber' => self::REF_NUMBER,
            'description' => $payment['body']['description'] ?? null,
            'cardNumber' => '62741****44',
            'orderId' => $payment['body']['orderId'] ?? null,
            'message' => 'success',
        ], $this->namesNoAmount ? ['amount' => true] : []));
    }

    /** @return array{merchant: string, amount: int, status: int, body: array<string, mixed>} */
    private function &payment(int $track): array
    {
        if (!isset($this->payments[$track])) {
            throw new \LogicException("FakeZibal has made no payment {$track}.");
        }

        return $this->payments[$track];
    }

    private static function result(int $result, string $message): PromiseInterface
    {
        return self::answer(['result' => $result, 'message' => $message]);
    }

    /** @param array<string, mixed> $body */
    private static function answer(array $body): PromiseInterface
    {
        return new FulfilledPromise(new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
    }
}
