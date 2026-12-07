<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\PayPing\PayPingGateway;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for PayPing's v3 payment API, at home and abroad alike, as its OpenAPI description (statics.payping.ir/
 * openapi.json) describes it: `POST /v3/pay` makes a payment in Toman (a code like its ULIDs, its page, and what the page
 * asks — its fee, the payer's when `payerFee`) — a return address off the business's domain (DOMAIN) is code 105, an
 * amount under 1,000 Toman 101 —; its report says 0 until the customer pays (pay(): a paid try, 5) or not (cancel(): 10),
 * 25 once verified, 20 or 30 once given back (reverse()), and names its amount in Rial as its description has it — a
 * 403 for a token without the read permission (`readable` false); verify confirms a paid one with its paid try's
 * reference (`paymentRefId`, what the customer's return carries: paidTry()) for the amount asked — 200 the first time, a
 * 409 of code 110 after (its payment named the way its example writes it, PascalCase), 137 for another amount, 121 for
 * one not paid, 133 for another reference (121 for a failed try's with `failedTriesUnpaid`); `verifying` answers 202
 * (still being confirmed). Assumed, its description
 * silent: a try's `id` in the report is that same reference — `triesAreRefs` false names other ids there. Every refusal
 * is its problem details (`metaData.code`, `paypingTraceId`). Any token but TOKEN is a 401. down() takes it out of reach.
 * Records each call. A Guzzle handler: TestCase::outgoingFake() makes it the outgoing client's transport.
 */
final class FakePayPing
{
    /** The merchant's token it knows. */
    public const TOKEN = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';

    /** The domain its business is registered for. */
    public const DOMAIN = 'shop.example';

    /** PayPing's fee and its tax on every payment, Toman: in what the page asks when its merchant has the payer pay it. */
    public const FEE = 560;

    /** Whether its merchant has the payer pay PayPing's fee. */
    public bool $payerFee = false;

    /** Whether verify answers that it is still confirming the payment (202). */
    public bool $verifying = false;

    /** Whether the token may read payments (`pay:read`): its report is a 403 otherwise. */
    public bool $readable = true;

    /** Whether the report's tries name their `paymentRefId` as their `id`: assumed, its description silent. */
    public bool $triesAreRefs = true;

    /**
     * Whether verify answers a failed try's reference, on a payment paid by another try, 121 (no successful payment)
     * rather than 133 (another reference): its description silent, either may be so.
     */
    public bool $failedTriesUnpaid = false;

    /** @var list<array{method: string, url: string, authorization: string, body: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<string, array{amount: int, fee: int, state: int, verified: bool, tries: list<array{id: int, status: int}>, request: array<string, mixed>}> By payment code */
    public array $payments = [];

    private bool $down = false;

    private int $nextTry = 1111004003;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $url = (string) $request->getUri();
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];
        $this->calls[] = ['method' => $request->getMethod(), 'url' => $url, 'authorization' => $request->getHeaderLine('Authorization'), 'body' => $body];
        if ($this->down) {
            return new RejectedPromise(new ConnectException('api.payping.ir is out of reach in this test.', $request));
        }
        $host = str_starts_with($url, PayPingGateway::ABROAD) ? PayPingGateway::ABROAD : PayPingGateway::LIVE;
        if (!str_starts_with($url, $host)) {
            throw new \LogicException("FakePayPing has no host for {$url}.");
        }
        if ($request->getHeaderLine('Authorization') !== 'Bearer ' . self::TOKEN) {
            return self::answer(401, ['type' => 'https://tools.ietf.org/html/rfc7235#section-3.1', 'title' => 'Unauthorized', 'status' => 401]);
        }
        $path = substr($url, strlen($host));

        return match (true) {
            $request->getMethod() === 'POST' && $path === PayPingGateway::PAY => $this->create($host, $body),
            $request->getMethod() === 'POST' && $path === PayPingGateway::VERIFY => $this->verify($body),
            $request->getMethod() === 'GET' && str_starts_with($path, PayPingGateway::REPORT) => $this->report(substr($path, strlen(PayPingGateway::REPORT))),
            default => throw new \LogicException("FakePayPing has no {$request->getMethod()} {$url}."),
        };
    }

    /** The customer paid on the page: a paid try, waiting for the merchant's verify. */
    public function pay(string $code): void
    {
        $this->payment($code)['tries'][] = ['id' => $this->nextTry++, 'status' => 3];
        $this->payment($code)['state'] = 5;
    }

    /** PayPing gave the payment's money back to the payer: being reversed (20), or reversed (30). */
    public function reverse(string $code, int $state = 30): void
    {
        $this->payment($code)['state'] = $state;
    }

    /** The customer cancelled on the bank's page. */
    public function cancel(string $code): void
    {
        $this->payment($code)['tries'][] = ['id' => $this->nextTry++, 'status' => 1];
        $this->payment($code)['state'] = 10;
    }

    public function down(): void
    {
        $this->down = true;
    }

    /** The only payment made so far — its code. */
    public function onlyPayment(): string
    {
        if (count($this->payments) !== 1) {
            throw new \LogicException(count($this->payments) . ' payments were made, not one.');
        }

        return (string) array_key_first($this->payments);
    }

    /** The reference of a payment's paid try (`paymentRefId`): what the customer's return carries and verify takes. */
    public function paidTry(string $code): int
    {
        foreach (array_reverse($this->payment($code)['tries']) as $try) {
            if (in_array($try['status'], [3, 5], true)) {
                return $try['id'];
            }
        }

        throw new \LogicException("Payment {$code} has no paid try.");
    }

    /** @return list<array{method: string, url: string, authorization: string, body: array<string, mixed>}> The calls to one path */
    public function callsTo(string $path): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => str_ends_with((string) parse_url($call['url'], PHP_URL_PATH), $path)));
    }

    /** @param array<string, mixed> $body */
    private function create(string $host, array $body): PromiseInterface
    {
        $amount = $body['amount'] ?? null;
        $return = $body['returnUrl'] ?? null;
        if (!is_int($amount) || $amount < 1000) {
            return self::problem(400, 101, PayPingGateway::PAY, "مقدار فیلد 'مبلغ' نامعتبر است");
        }
        if (!is_string($return) || parse_url($return, PHP_URL_HOST) !== self::DOMAIN) {
            return self::problem(400, 105, PayPingGateway::PAY, 'آدرس بازگشت پذیرنده معتبر نمی‌باشد');
        }
        if (!is_string($body['clientRefId'] ?? null) || $body['clientRefId'] === '') {
            return self::problem(400, 101, PayPingGateway::PAY, "مقدار فیلد 'شناسه ارجاع پذیرنده' اجباری است");
        }
        $code = '01' . strtoupper(substr(bin2hex(random_bytes(12)), 0, 24));
        $fee = $this->payerFee ? self::FEE : 0;
        $this->payments[$code] = ['amount' => $amount, 'fee' => $fee, 'state' => 0, 'verified' => false, 'tries' => [], 'request' => $body];

        return self::answer(200, ['paymentCode' => $code, 'url' => $host . PayPingGateway::START . $code, 'amount' => $amount, 'payerWage' => $fee, 'businessWage' => $this->payerFee ? 0 : self::FEE, 'gatewayAmount' => $amount + $fee, 'paypingVat' => 0]);
    }

    private function report(string $code): PromiseInterface
    {
        if (!$this->readable) {
            return self::answer(403, ['type' => 'https://tools.ietf.org/html/rfc7231#section-6.5.3', 'title' => 'Forbidden', 'status' => 403]);
        }
        $payment = $this->payments[$code] ?? null;
        if ($payment === null) {
            return self::problem(404, 122, PayPingGateway::REPORT . $code, 'داده‌های ارسالی نامعتبر است. پرداخت یافت نشد');
        }
        // Each try by its `id`: its paymentRefId as assumed, or another number should that assumption fail.
        $tries = array_map(fn(array $try): array => ['id' => $this->triesAreRefs ? $try['id'] : $try['id'] + 7000000000] + $try, $payment['tries']);
        $last = $tries === [] ? null : $tries[array_key_last($tries)];

        return self::answer(200, [
            'code' => $code,
            // In Rial, as its description says of the report alone.
            'amount' => $payment['amount'] * 10,
            'paymentStatus' => $payment['state'],
            'clientRefId' => $payment['request']['clientRefId'],
            'refId' => $last === null ? '' : (string) $last['id'],
            'tries' => array_map(static fn(array $try): array => $try + ['ipgType' => 6, 'rrn' => '', 'cardNumber' => '603799******1234'], $tries),
        ]);
    }

    /** @param array<string, mixed> $body */
    private function verify(array $body): PromiseInterface
    {
        $code = (string) ($body['paymentCode'] ?? '');
        $payment = $this->payments[$code] ?? null;
        if ($payment === null) {
            return self::problem(400, 122, PayPingGateway::VERIFY, 'داده‌های ارسالی نامعتبر است. پرداخت یافت نشد');
        }
        if (!in_array($payment['state'], [5, 15, 25], true)) {
            return self::problem(400, 121, PayPingGateway::VERIFY, 'تایید تراکنش نیازمند پرداخت موفق می‌باشد');
        }
        $reference = $this->paidTry($code);
        if (($body['paymentRefId'] ?? null) !== $reference) {
            $failed = array_column(array_filter($payment['tries'], static fn(array $try): bool => $try['status'] === 1), 'id');

            return $this->failedTriesUnpaid && in_array($body['paymentRefId'] ?? null, $failed, true)
                ? self::problem(400, 121, PayPingGateway::VERIFY, 'تایید تراکنش نیازمند پرداخت موفق می‌باشد')
                : self::problem(400, 133, PayPingGateway::VERIFY, 'اطلاعات پرداخت نامعتبر می‌باشد');
        }
        if (($body['amount'] ?? null) !== $payment['amount']) {
            return self::problem(400, 137, PayPingGateway::VERIFY, 'مبلغ تراکنش اشتباه می‌باشد');
        }
        if ($this->verifying) {
            return new FulfilledPromise(new Response(202));
        }
        $paid = [
            'amount' => $payment['amount'],
            'cardNumber' => '603799******1234',
            'cardHashPan' => 'be7eec45143dea50c39f1559640c1273',
            'clientRefId' => $payment['request']['clientRefId'],
            'paymentRefId' => $reference,
            'code' => $code,
            'payedDate' => '2026-12-06 10:30:00Z',
            'payerWage' => $payment['fee'],
            'businessWage' => $payment['fee'] === 0 ? self::FEE : 0,
            'gatewayAmount' => $payment['amount'] + $payment['fee'],
        ];
        if ($payment['verified']) {
            $named = [];
            foreach ($paid as $key => $value) {
                $named[ucfirst($key)] = $value;
            }

            return self::answer(409, ['type' => 'https://datatracker.ietf.org/doc/html/rfc7231#section-6.5.8', 'title' => 'ConflictException', 'status' => 409, 'instance' => PayPingGateway::VERIFY, 'paypingTraceId' => '0HN50NTIAS004:00000002', 'metaData' => ['code' => 110, 'message' => $named]]);
        }
        $this->payments[$code]['verified'] = true;
        $this->payments[$code]['state'] = 25;

        return self::answer(200, $paid + ['paypingVat' => 0]);
    }

    /** @return array{amount: int, fee: int, state: int, verified: bool, tries: list<array{id: int, status: int}>, request: array<string, mixed>} */
    private function &payment(string $code): array
    {
        if (!isset($this->payments[$code])) {
            throw new \LogicException("FakePayPing has made no payment {$code}.");
        }

        return $this->payments[$code];
    }

    private static function problem(int $status, int $code, string $instance, string $message): PromiseInterface
    {
        return self::answer($status, ['type' => 'https://datatracker.ietf.org/doc/html/rfc7231#section-6.5.1', 'title' => 'ValidationException', 'status' => $status, 'instance' => $instance, 'paypingTraceId' => '0HN50ATIAS006:00000002', 'metaData' => ['code' => $code, 'errors' => [['message' => $message]]]]);
    }

    /** @param array<string, mixed> $body */
    private static function answer(int $status, array $body): PromiseInterface
    {
        return new FulfilledPromise(new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
    }
}
