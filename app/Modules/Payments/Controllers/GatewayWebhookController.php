<?php

declare(strict_types=1);

namespace App\Modules\Payments\Controllers;

use App\Core\Http\ApiController;
use App\Core\Http\Json;
use App\Core\Http\LongRunning;
use App\Core\Security\RateLimiter;
use App\Core\Security\ThrottleUnavailableException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Payments\Contracts\NamingWebhook;
use App\Modules\Payments\Contracts\SignedWebhook;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\OnlinePayments;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * POST /payments/webhooks/{driver} — a gateway's webhook, one address for its every payment in every shop. Either it signs
 * its word (Contracts\SignedWebhook: Variza, NOWPayments), which is kept on the payment it names, found among the methods
 * whose signature it is; or it only names a payment (Contracts\NamingWebhook: Rialit), which makes the shop ask the
 * gateway about it, NAMED_ASKS times a minute at most. What is not the gateway's is a 400 and changes nothing, a driver
 * that takes no webhook a 404; anything else is a 200, so it is not sent again — but a 503 when it could not be kept now.
 */
final class GatewayWebhookController extends ApiController
{
    /** What an address no method takes webhooks at gets. */
    public const UNKNOWN = 'هیچ روش پرداختی وب‌هوک این آدرس را نمی‌گیرد.';

    /** What a webhook no method signs gets. */
    public const UNSIGNED = 'امضای این درخواست با هیچ روش پرداختی جور نیست.';

    /** What a body that is not the gateway's webhook gets. */
    public const FOREIGN = 'این درخواست وب‌هوک این درگاه نیست.';

    /** What a signed webhook the shop could not keep now gets: the gateway sends it again. */
    public const BUSY = 'این وب‌هوک الان ثبت نشد؛ کمی بعد دوباره بفرستید.';

    /** Asks of a payment's gateway per NAMED_WINDOW seconds from webhooks that name it: one past that is heard, not asked on. */
    private const NAMED_ASKS = 6;
    private const NAMED_WINDOW = 60;

    /** Webhooks refused as not the gateway's that the log keeps, per driver in REFUSALS_WINDOW seconds: anyone may send them. */
    private const REFUSALS_LOGGED = 10;
    private const REFUSALS_WINDOW = 600;

    /** Seconds the work may take once the gateway hung up: a delivery talks to a panel. */
    private const TIME_LIMIT = 120;

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly OnlinePayments $payments,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
    ) {}

    /** @param array{driver: string} $args */
    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $listening = $this->listening($args['driver']);
        if ($listening === []) {
            return Json::error($response, self::UNKNOWN, 404);
        }
        $body = (string) $request->getBody();
        $headers = array_map(static fn(array $values): string => implode(', ', $values), array_change_key_case($request->getHeaders()));

        // A driver's gateways are alike: what one makes of a body that only names a payment, every one does.
        $naming = $listening[0][1];
        if ($naming instanceof NamingWebhook) {
            return $this->named($args['driver'], $naming, array_map(static fn(array $listener): int => $listener[0]->id, $listening), $body, $headers, $response);
        }

        $signed = false;
        $named = null;
        $heard = [];
        $each = false;
        foreach ($listening as [$method, $gateway]) {
            $word = $gateway instanceof SignedWebhook ? $gateway->hear($body, $headers) : null;
            if ($word === null) {
                continue;
            }
            $signed = true;
            // Two methods on one account at the gateway sign alike: the payment is the one of them that has it.
            if ($named === null && $word->reference !== null) {
                $named = self::payment($method, $word->reference, $word->each);
                $heard = $word->word;
                $each = $word->each;
            }
        }
        if (!$signed) {
            $this->refused($args['driver'], 'A {driver} webhook came whose signature no method checks: a secret mistyped, or not the gateway\'s');

            return Json::error($response, self::UNSIGNED, 400);
        }
        if ($named === null) {
            return $this->json($response, ['received' => true]);
        }

        // Held for support (what it says does not fit the payment), or not to be acted on now: kept, said in the log; not
        // kept now: sent again.
        return $this->inShop($named, fn(): bool => $this->payments->hear($named, $heard, $each) !== null, 'Payment {id}\'s signed webhook was kept, but not acted on: {detail}', $response);
    }

    /**
     * A webhook that only names a payment (NamingWebhook), by `$gateway`'s reading of it: the unpaid payment of one of
     * `$methods` it names is asked about at its gateway, in its shop, within NAMED_ASKS a minute; nothing else is.
     *
     * @param list<int> $methods
     * @param array<string, string> $headers By lower-case name
     */
    private function named(string $driver, NamingWebhook $gateway, array $methods, string $body, array $headers, Response $response): Response
    {
        try {
            $reference = $gateway->reference($body, $headers);
        } catch (\InvalidArgumentException) {
            $this->refused($driver, 'A {driver} webhook came that is not the gateway\'s: not its JSON, or headers that do not match its body');

            return Json::error($response, self::FOREIGN, 400);
        }
        $payment = $reference === null ? null : self::unpaid($methods, $reference);
        if ($payment === null || !$this->mayAsk($payment)) {
            return $this->json($response, ['received' => true]);
        }

        // Held for support, or the gateway out of reach: the shop asks on by itself (Tasks\OnlinePaymentsTask).
        return $this->inShop($payment, fn() => $this->payments->check($payment), 'Payment {id}\'s webhook came, but its gateway could not be asked: {detail}', $response);
    }

    /**
     * Whether a webhook that names the payment may ask its gateway now: NAMED_ASKS a minute, and not while they cannot be
     * counted (the throttle's folder not writable) — logged, and the shop asks by itself (Tasks\OnlinePaymentsTask), as
     * CallbackController::mayAsk() has it for the payment's own address.
     */
    private function mayAsk(Payment $payment): bool
    {
        try {
            return $this->limiter->attempt([['online-webhook|' . $payment->id, self::NAMED_ASKS, self::NAMED_WINDOW]]) === 0;
        } catch (ThrottleUnavailableException $e) {
            $this->logger->error('Payment {id}\'s webhook came, but its gateway was not asked: {message}', ['id' => $payment->id, 'message' => $e->getMessage()]);

            return false;
        }
    }

    /** Says in the log that a webhook of `$driver` was refused (`$why`, of the `{driver}`), REFUSALS_LOGGED times a while at most. */
    private function refused(string $driver, string $why): void
    {
        try {
            $room = $this->limiter->attempt([['online-webhook-refused|' . $driver, self::REFUSALS_LOGGED, self::REFUSALS_WINDOW]]) === 0;
        } catch (ThrottleUnavailableException) {
            // Uncounted they would fill the log; the throttle's folder problem shows where it matters (a sign-in's 500).
            return;
        }
        if ($room) {
            $this->logger->warning($why, ['driver' => $driver]);
        }
    }

    /**
     * What the webhook makes the shop do with `$payment` (`$act`), in its shop, the work going on once the gateway hung
     * up: a GatewayUnavailableException it throws said in the log (`$notActed`, of the payment's `{id}` and the
     * exception's `{detail}`). Received, whatever it came to — unless `$act` answers false: not kept now, a 503 (BUSY)
     * for the gateway to send it again.
     *
     * @param \Closure(): mixed $act
     */
    private function inShop(Payment $payment, \Closure $act, string $notActed, Response $response): Response
    {
        LongRunning::keepGoing(self::TIME_LIMIT);

        return CurrentBot::run($payment->shop(), function () use ($payment, $act, $notActed, $response): Response {
            try {
                if ($act() === false) {
                    return Json::error($response, self::BUSY, 503);
                }
            } catch (GatewayUnavailableException $e) {
                $this->logger->warning($notActed, ['id' => $payment->id, 'detail' => $e->detail]);
            }

            return $this->json($response, ['received' => true]);
        });
    }

    /**
     * The methods of `$driver`, in every shop, whose gateways take its webhooks — signed ones, or ones that name a
     * payment —, each with its gateway; none for a driver not installed.
     *
     * @return list<array{PaymentMethod, SignedWebhook|NamingWebhook}>
     */
    private function listening(string $driver): array
    {
        if ($this->gateways->find($driver) === null) {
            return [];
        }
        $listening = [];
        foreach (CurrentBot::everywhere(static fn() => PaymentMethod::query()->where('driver', $driver)->get()) as $method) {
            $gateway = $this->gateways->forMethod($method);
            if ($gateway instanceof SignedWebhook || $gateway instanceof NamingWebhook) {
                $listening[] = [$method, $gateway];
            }
        }

        return $listening;
    }

    /**
     * The payment of `$method` the gateway named by its reference for it — a page opened on it —; null for none. A word
     * about one of several payments of the gateway's own (`$each`: NOWPayments') names the invoice, the payment's
     * reference until one of its payments paid it: then it is found by that invoice's id, kept on it.
     */
    private static function payment(PaymentMethod $method, string $reference, bool $each): ?Payment
    {
        $opened = static fn() => Payment::query()->with('method')->where('payment_method_id', $method->id)->whereNotNull('link');

        return CurrentBot::everywhere(static fn(): ?Payment => $opened()->where('reference', $reference)->first()
            ?? ($each ? $opened()->where('invoice->invoice_id', $reference)->first() : null));
    }

    /**
     * The payment of one of `$methods` the gateway named by its reference for it — a page opened on it, still unpaid
     * (PaymentStatus::awaitingGateway()) and not held for support —; null for none.
     *
     * @param list<int> $methods
     */
    private static function unpaid(array $methods, string $reference): ?Payment
    {
        return CurrentBot::everywhere(static fn(): ?Payment => Payment::query()
            ->with('method')
            ->whereIn('payment_method_id', $methods)
            ->where('reference', $reference)
            ->whereNotNull('link')
            ->whereIn('status', array_column(PaymentStatus::awaitingGateway(), 'value'))
            ->whereNull('invoice->held')
            ->first());
    }
}
