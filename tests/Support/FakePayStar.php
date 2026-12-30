<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\PayStar\PayStarGateway;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for PayStar's `pardakht` API, as its documentation is reported to describe it: create opens a payment in
 * Rial for a `ref_num`, a token and what its page asks (its fee on top when `payerFee`) — a wrong signature is a -1, as is
 * a callback off the gateway's domain (DOMAIN) or less than 100,000 Rial —; inquiry names its state (INIT, VERIFY_PENDING
 * once pay()ed, SUCCEED once verified, or what end() gave it), its tracking code and card empty until SUCCEED; verify
 * takes the Rial it was created for, signed with that card and tracking code — a -9 for another signature, a -6 once
 * verified, a -8 for one not paid. Assumed, its documentation silent: which code a wrong signature gets, and that errors
 * come in an HTTP 200. Any gateway id but GATEWAY is "unauthenticated". down() takes it out of reach. Records each call.
 * A Guzzle handler: TestCase::outgoingFake() makes it the outgoing client's transport.
 */
final class FakePayStar
{
    /** The gateway id it knows, and the key its calls are signed with. */
    public const GATEWAY = 'k5r8w2x9q4m7n1p3';
    public const SIGN_KEY = 'ZmFrZS1wYXlzdGFyLXNpZ24ta2V5';

    /** The domain its gateway is registered for. */
    public const DOMAIN = 'shop.example';

    /** Its fee on every payment, Rial: in what the page asks when its merchant has the payer pay it. */
    public const FEE = 5005;

    /** The payer's card, masked as a return carries it. */
    public const CARD = '603799******1234';

    /** Whether its merchant has the payer pay PayStar's fee. */
    public bool $payerFee = false;

    /** @var list<array{path: string, authorization: string, body: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<string, array{state: string, asked: int, tracking: string, request: array<string, mixed>}> By `ref_num` */
    public array $payments = [];

    private bool $down = false;

    private int $nextTracking = 40012001;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $url = (string) $request->getUri();
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];
        if ($request->getMethod() !== 'POST' || !str_starts_with($url, PayStarGateway::API)) {
            throw new \LogicException("FakePayStar has no {$request->getMethod()} {$url}.");
        }
        $path = substr($url, strlen(PayStarGateway::API));
        $this->calls[] = ['path' => $path, 'authorization' => $request->getHeaderLine('Authorization'), 'body' => $body];
        if ($this->down) {
            return new RejectedPromise(new ConnectException('core.paystar.ir is out of reach in this test.', $request));
        }
        if ($request->getHeaderLine('Authorization') !== 'Bearer ' . self::GATEWAY) {
            return self::answer(['status' => 'unauthenticated', 'action' => 'Pardakht' . ucfirst(ltrim($path, '/')), 'message' => 'شما مجاز نیستید']);
        }

        return match ($path) {
            PayStarGateway::CREATE => $this->create($body),
            PayStarGateway::INQUIRY => $this->inquiry($body),
            PayStarGateway::VERIFY => $this->verify($body),
            default => throw new \LogicException("FakePayStar has no {$path}."),
        };
    }

    /**
     * The customer paid on the page: money in, waiting for the merchant's verify — and what their return names for it.
     *
     * @return array{tracking_code: string, card_number: string}
     */
    public function pay(string $ref): array
    {
        $tracking = (string) $this->nextTracking++;
        $this->payment($ref)['state'] = 'VERIFY_PENDING';
        $this->payment($ref)['tracking'] = $tracking;

        return ['tracking_code' => $tracking, 'card_number' => self::CARD];
    }

    /** What became of the payment instead: CANCELED, FAILED, or given back (UNVERIFIED, REVERSED). */
    public function end(string $ref, string $state): void
    {
        $this->payment($ref)['state'] = $state;
    }

    public function down(): void
    {
        $this->down = true;
    }

    /** The only payment created so far — its `ref_num`. */
    public function onlyPayment(): string
    {
        if (count($this->payments) !== 1) {
            throw new \LogicException(count($this->payments) . ' payments were created, not one.');
        }

        return (string) array_key_first($this->payments);
    }

    /** @return list<array{path: string, authorization: string, body: array<string, mixed>}> The calls to one path */
    public function callsTo(string $path): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => $call['path'] === $path));
    }

    /** @param array<string, mixed> $body */
    private function create(array $body): PromiseInterface
    {
        $amount = $body['amount'] ?? null;
        $callback = $body['callback'] ?? null;
        $order = $body['order_id'] ?? null;
        $wrong = match (true) {
            !is_int($amount) || $amount < 100_000 => 'amount',
            !is_string($order) || $order === '' => 'order_id',
            !is_string($callback) || parse_url($callback, PHP_URL_HOST) !== self::DOMAIN => 'callback',
            ($body['sign'] ?? null) !== self::sign("{$amount}#{$order}#{$callback}") => 'sign',
            default => null,
        };
        if ($wrong !== null) {
            return self::answer(['status' => -1, 'message' => 'درخواست نامعتبر', 'data' => [$wrong => ['نامعتبر است']]]);
        }
        $ref = 'ps' . bin2hex(random_bytes(6));
        $asked = $amount + ($this->payerFee ? self::FEE : 0);
        $this->payments[$ref] = ['state' => 'INIT', 'asked' => $asked, 'tracking' => '', 'request' => $body];

        return self::answer(['status' => 1, 'message' => 'موفق', 'data' => ['token' => "tok+{$ref}", 'ref_num' => $ref, 'order_id' => $order, 'payment_amount' => $asked]]);
    }

    /** @param array<string, mixed> $body */
    private function inquiry(array $body): PromiseInterface
    {
        $ref = (string) ($body['ref_num'] ?? '');
        $payment = $this->payments[$ref] ?? null;
        if ($payment === null) {
            return self::answer(['status' => -5, 'message' => 'شناسه ref_num معتبر نیست', 'data' => null]);
        }
        $paid = $payment['state'] === 'SUCCEED';

        return self::answer(['status' => 1, 'message' => 'موفق', 'data' => [
            'ref_num' => $ref,
            'status' => $payment['state'],
            'message' => '',
            'payment_date' => $paid ? '2026-12-29 12:00:00' : '',
            'payment_amount' => $payment['asked'],
            'order_id' => $payment['request']['order_id'],
            'ref_id' => '',
            'tracking_code' => $paid ? $payment['tracking'] : '',
            'card_number' => $paid ? self::CARD : '',
            'hashed_card_number' => '',
        ]]);
    }

    /** @param array<string, mixed> $body */
    private function verify(array $body): PromiseInterface
    {
        $ref = (string) ($body['ref_num'] ?? '');
        $payment = $this->payments[$ref] ?? null;

        return match (true) {
            $payment === null => self::answer(['status' => -5, 'message' => 'شناسه ref_num معتبر نیست', 'data' => null]),
            $payment['state'] === 'SUCCEED' => self::answer(['status' => -6, 'message' => 'تراکنش قبلا وریفای شده است', 'data' => null]),
            $payment['state'] !== 'VERIFY_PENDING' => self::answer(['status' => -8, 'message' => 'تراکنش را نمیتوان وریفای کرد', 'data' => null]),
            ($body['amount'] ?? null) !== $payment['request']['amount'],
            ($body['sign'] ?? null) !== self::sign("{$payment['request']['amount']}#{$ref}#" . self::CARD . "#{$payment['tracking']}") => self::answer(['status' => -9, 'message' => 'تراکنش وریفای نشد', 'data' => null]),
            default => $this->verified($ref),
        };
    }

    private function verified(string $ref): PromiseInterface
    {
        $this->payment($ref)['state'] = 'SUCCEED';

        return self::answer(['status' => 1, 'message' => 'موفق', 'data' => ['price' => $this->payments[$ref]['request']['amount'], 'ref_num' => $ref, 'card_number' => self::CARD]]);
    }

    private static function sign(string $signed): string
    {
        return hash_hmac('sha512', $signed, self::SIGN_KEY);
    }

    /** @return array{state: string, asked: int, tracking: string, request: array<string, mixed>} */
    private function &payment(string $ref): array
    {
        if (!isset($this->payments[$ref])) {
            throw new \LogicException("FakePayStar has created no payment {$ref}.");
        }

        return $this->payments[$ref];
    }

    /** @param array<string, mixed> $body */
    private static function answer(array $body): PromiseInterface
    {
        return new FulfilledPromise(new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
    }
}
