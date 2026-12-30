<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Exceptions\ValidationException;
use App\Core\Http\ApiController;
use App\Core\Http\IdempotencyKey;
use App\Modules\Auth\Principal;
use App\Modules\Payments\Enums\MoneyPlace;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayAskFailedException;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentDirectory;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\ReceiptDismissals;
use App\Modules\Payments\Services\Receipts;
use App\Support\Input;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * The payments screen: the list, a receipt's picture, and the modal's operations — approve, reject, cancel, remind, retry
 * the delivery, refund, ask an online payment's gateway, and give it a transaction id its panel shows — each
 * PaymentActions', which tells the customer. An operation answers the payment's row as it stands after it. The list's
 * selection dismisses receipts waiting for review in bulk (ReceiptDismissals).
 */
final class PaymentsController extends ApiController
{
    /** What the admin reads while an online payment's gateway cannot be asked (its reason is the log's). */
    public const GATEWAY_DOWN = 'درگاه پرداخت الان جواب نمی‌دهد و چیزی تغییر نکرد؛ کمی بعد دوباره استعلام کنید.';

    /** …while a transaction id support gave cannot be asked about: kept on the payment, the shop's own asks have it. */
    public const GATEWAY_DOWN_KEPT = 'درگاه پرداخت الان جواب نمی‌دهد؛ شماره تراکنش روی پرداخت ماند و فروشگاه خودش دوباره از درگاه می‌پرسد. اگر تا چند دقیقه دیگر تایید نشد، دوباره ثبتش کنید.';

    /** …and it could not be kept on the payment either (GatewayUnavailableException::$lost): nothing will ask about it. */
    public const GATEWAY_DOWN_UNKEPT = 'درگاه پرداخت الان جواب نمی‌دهد و شماره تراکنش روی پرداخت نماند؛ کمی بعد دوباره ثبتش کنید.';

    /**
     * GATEWAY_DOWN and its two of a payment made straight on a blockchain: no gateway, a network that did not say — out of
     * reach, or the wallet not read whole —, and the transfer's hash in the transaction id's place.
     */
    public const NETWORK_DOWN = 'نتیجه این پرداخت الان از شبکه گرفته نشد و چیزی تغییر نکرد؛ کمی بعد دوباره استعلام کنید یا هش تراکنش را ثبت کنید.';
    public const NETWORK_DOWN_KEPT = 'نتیجه این هش الان از شبکه گرفته نشد، ولی هش روی پرداخت ماند و فروشگاه تا ۲۴ ساعت خودش دوباره با آن از شبکه می‌پرسد. اگر شبکه در این مدت هیچ جوابی ندهد، پرداخت برای بررسی شما نگه داشته می‌شود؛ زودتر هم می‌توانید «استعلام از شبکه» را بزنید.';
    public const NETWORK_DOWN_UNKEPT = 'نتیجه این هش الان از شبکه گرفته نشد و هش روی پرداخت هم نماند؛ کمی بعد دوباره ثبتش کنید.';

    /**
     * What the admin reads when the payment was opened under a merchant code or key its method no longer has (Payments\
     * GatewayRegistry::credentialMoved()): its gateway is not asked with the one it has now — no outage to wait out.
     */
    public const GATEWAY_MOVED = 'این پرداخت با کد مرچنت یا کلید قبلی درگاه باز شده است و با کد یا کلیدی که روش پرداخت الان دارد از درگاه پرسیده نمی‌شود؛ برای استعلام، همان کد یا کلید قبلی را در روش پرداخت برگردانید، یا پرداخت را در پنل درگاه با همان کد یا کلید بررسی کنید.';

    /** GATEWAY_DOWN of a payment in Telegram Stars: Telegram is what was asked. */
    public const TELEGRAM_DOWN = 'نتیجه این پرداخت الان از تلگرام گرفته نشد و چیزی تغییر نکرد؛ کمی بعد دوباره استعلام کنید.';

    /** GATEWAY_MOVED of a payment in Telegram Stars, whose only credential is the bot itself: another is the shop's now. */
    public const BOT_MOVED = 'این پرداخت را ربات قبلی فروشگاه باز کرده است و با رباتی که فروشگاه الان دارد از تلگرام پرسیده نمی‌شود؛ برای استعلام، توکن همان ربات قبلی را برگردانید، یا پرداخت را در تراکنش‌های ستاره همان ربات در تلگرام بررسی کنید.';

    /** …of a transaction id support gave: kept on the payment, asked once the old code or key is back. */
    public const GATEWAY_MOVED_KEPT = self::GATEWAY_MOVED . ' شماره تراکنش روی پرداخت ماند.';

    /** …and not kept on the payment either (GatewayUnavailableException::$lost). */
    public const GATEWAY_MOVED_UNKEPT = self::GATEWAY_MOVED . ' شماره تراکنش روی پرداخت نماند.';

    public function __construct(
        private readonly PaymentDirectory $payments,
        private readonly PaymentActions $actions,
        private readonly Receipts $receipts,
        private readonly ReceiptDismissals $dismissals,
        private readonly GatewayRegistry $gateways,
        private readonly LoggerInterface $logger,
    ) {}

    /** GET /payments?search=&status=&user=&from=&to=&sort=&dir=&page= */
    public function index(Request $request, Response $response): Response
    {
        return $this->json($response, $this->payments->search($this->pageRequest($request))->toArray('payments'));
    }

    /**
     * GET /payments/{id} — one payment as the list shows it: the modal keeps it fresh while it is open
     *
     * @param array<string, string> $args
     */
    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->json($response, ['payment' => $this->payments->present($this->find($args))]);
    }

    /**
     * GET /payments/{id}/receipt — the receipt: a picture to show, anything else a file to save; a 404 when there is none
     * (none sent, or Telegram no longer has it), a 502 while Telegram is out of reach.
     *
     * @param array<string, string> $args
     */
    public function receipt(Request $request, Response $response, array $args): Response
    {
        $file = $this->receipts->fetch($this->find($args));

        return $this->bytes($response, $file['body'], $file['mime'], 'private, max-age=300', $file['name']);
    }

    /**
     * POST /payments/{id}/approve — {expected_status?}: a receipt, or by hand
     *
     * @param array<string, string> $args
     */
    public function approve(Request $request, Response $response, array $args): Response
    {
        $payment = $this->find($args);

        return $this->row($response, $this->actions->approve($payment, Principal::of($request)->actor(), $this->seenStatus($request)));
    }

    /**
     * POST /payments/{id}/reject — {note?}
     *
     * @param array<string, string> $args
     */
    public function reject(Request $request, Response $response, array $args): Response
    {
        $payment = $this->find($args);

        return $this->row($response, $this->actions->reject($payment, Principal::of($request)->actor(), $this->note($request)));
    }

    /**
     * POST /payments/dismiss — {ids? | all? (until?), note?}: the receipts waiting for review that `ids` names, or (`all`)
     * the shop's oldest ReceiptDismissals::MOST that had come by `until`, each refused as reject() refuses one and its
     * uploaded picture deleted
     */
    public function dismiss(Request $request, Response $response): Response
    {
        $input = $this->input($request);
        $which = $this->dismissals->selection($input);
        $note = Input::note($input, 'note');

        return $this->json($response, $this->dismissals->dismiss($which, Principal::of($request)->actor(), $note));
    }

    /**
     * POST /payments/{id}/cancel — {note?, expected_status?}: the payment and its open order
     *
     * @param array<string, string> $args
     */
    public function cancel(Request $request, Response $response, array $args): Response
    {
        $payment = $this->find($args);

        return $this->row($response, $this->actions->cancel($payment, Principal::of($request)->actor(), $this->note($request), $this->seenStatus($request)));
    }

    /**
     * POST /payments/{id}/remind — remind the customer to pay; `delivery` says whether, and how, they were told. With an
     * Idempotency-Key if the caller sends one: the same reminder again is answered by what came of the first.
     *
     * @param array<string, string> $args
     */
    public function remind(Request $request, Response $response, array $args): Response
    {
        $payment = $this->find($args);
        $delivery = $this->actions->remind($payment, IdempotencyKey::optional($request));

        return $this->row($response, $payment, ['delivery' => $delivery->value]);
    }

    /**
     * POST /payments/{id}/check — ask an online payment's gateway what came of it, acting on its word (PaymentActions::
     * check()); `state` says what it said, `asked` false when the gateway could not be asked at all (nothing to ask it
     * with: no customer's return named anything on it). A 503 in the admin's words while the gateway cannot be asked: the
     * log says why. An answer that does not fit the payment, or one closing it after the gateway had said money came in
     * on it, holds it for support: a 422 on `status`, as every ask of it from then on.
     *
     * @param array<string, string> $args
     * @throws ValidationException 422 on `status`: not to be asked, or held for support by this ask
     */
    public function check(Request $request, Response $response, array $args): Response
    {
        $payment = $this->find($args);

        return $this->asked($response, $payment, 'check', fn(): array => $this->actions->check($payment, Principal::of($request)->actor()));
    }

    /**
     * POST /payments/{id}/transaction — {transaction}: a transaction id read from the gateway's own panel, for an online
     * payment whose customer paid and never came back (PaymentActions::transaction()), kept on it and asked of the gateway
     * as their return would have been — paid by it, the settlement names who gave it —; answered as check() is (`asked`
     * true). A 422 on `transaction` for none, or what is not such an id of its gateway's.
     *
     * @param array<string, string> $args
     * @throws ValidationException 422 on `status` or `transaction`
     */
    public function transaction(Request $request, Response $response, array $args): Response
    {
        $payment = $this->find($args);
        $typed = Input::text($this->input($request), 'transaction');

        return $this->asked($response, $payment, 'transaction', fn(): array => [$this->actions->transaction($payment, $typed, Principal::of($request)->actor()), true]);
    }

    /**
     * POST /payments/{id}/retry — deliver again what a paid payment bought (its order's retry)
     *
     * @param array<string, string> $args
     */
    public function retry(Request $request, Response $response, array $args): Response
    {
        return $this->row($response, $this->actions->retry($this->find($args)));
    }

    /**
     * POST /payments/{id}/refund — {note?, refund_fingerprint?}: the note becomes the refund's wallet line, so it is held
     * to that line's length (PaymentService::REFUND_NOTE_MAX); the fingerprint is the row's, as the question showed it
     *
     * @param array<string, string> $args
     */
    public function refund(Request $request, Response $response, array $args): Response
    {
        $payment = $this->find($args);
        $note = $this->note($request, PaymentService::REFUND_NOTE_MAX);
        $seen = Input::text($this->input($request), 'refund_fingerprint');

        return $this->row($response, $this->actions->refund($payment, Principal::of($request)->actor(), $note, $seen === '' ? null : $seen));
    }

    /**
     * An ask of the payment's gateway (`$ask`: what it said, and whether it was asked) answered with the payment as it
     * stands after: a 503 in the admin's words while the gateway cannot be asked (the log says why) — of a transaction id,
     * whether it was kept on the payment or not; of one opened under a merchant code or key its method no longer has,
     * that it is not asked until that is back (GATEWAY_MOVED, BOT_MOVED); in the words of who was asked (Enums\MoneyPlace):
     * a blockchain's network (NETWORK_DOWN), or Telegram (TELEGRAM_DOWN) —; held by this very ask — the gateway's answer did not fit it, or closed it with
     * money in —, a 422 on `status` in its note's words.
     *
     * @param 'check'|'transaction' $action
     * @param \Closure(): array{OnlineState, bool} $ask
     * @throws GatewayAskFailedException 503
     * @throws ValidationException
     */
    private function asked(Response $response, Payment $payment, string $action, \Closure $ask): Response
    {
        try {
            [$state, $asked] = $ask();
        } catch (GatewayUnavailableException $e) {
            if ($e->held) {
                // Held by this very ask, not "nothing changed" (OnlinePayments logs it).
                throw ValidationException::on('status', $this->actions->refusal($payment->refresh(), $action));
            }
            $this->logger->warning('Payment {id}\'s gateway could not be asked from a panel: {detail}', ['id' => $payment->id, 'detail' => $e->detail]);
            // Opened under a code or key its method no longer has: not asked until that is back — no outage to wait out.
            $moved = $this->gateways->credentialMoved($payment);
            $place = MoneyPlace::of($payment->method->driver, $this->gateways);

            throw new GatewayAskFailedException(match (true) {
                $place === MoneyPlace::Network => match (true) {
                    $action !== 'transaction' => self::NETWORK_DOWN,
                    $e->lost => self::NETWORK_DOWN_UNKEPT,
                    default => self::NETWORK_DOWN_KEPT,
                },
                $place === MoneyPlace::Telegram => $moved ? self::BOT_MOVED : self::TELEGRAM_DOWN,
                $action !== 'transaction' => $moved ? self::GATEWAY_MOVED : self::GATEWAY_DOWN,
                $e->lost => $moved ? self::GATEWAY_MOVED_UNKEPT : self::GATEWAY_DOWN_UNKEPT,
                default => $moved ? self::GATEWAY_MOVED_KEPT : self::GATEWAY_DOWN_KEPT,
            });
        }

        return $this->row($response, $payment, ['state' => $state->value, 'asked' => $asked]);
    }

    /** @param array<string, string> $args */
    private function find(array $args): Payment
    {
        return $this->load(Payment::class, $args, PaymentDirectory::RELATIONS);
    }

    /** Support's note to the customer with the decision, refused past `$max` before anything changes. */
    private function note(Request $request, int $max = Input::NOTE_MAX): ?string
    {
        return Input::note($this->input($request), 'note', $max);
    }

    /**
     * The status the screen showed (`expected_status`); null when it says none.
     *
     * @throws ValidationException 422 on `expected_status`: no status of a payment
     */
    private function seenStatus(Request $request): ?PaymentStatus
    {
        $seen = Input::text($this->input($request), 'expected_status');

        return $seen === '' ? null : PaymentStatus::tryFrom($seen) ?? throw ValidationException::on('expected_status', 'وضعیتی که صفحه نشان می‌داد شناخته نشد؛ صفحه را دوباره باز کنید.');
    }

    /**
     * The payment's row as it stands now: read again with its relations — an action may have written it through another
     * instance (a renewal its approval landed in the wallet: `invoice.to_wallet`, `note`) — and what came of it (`$said`).
     *
     * @param array<string, bool|string> $said
     */
    private function row(Response $response, Payment $payment, array $said = []): Response
    {
        return $this->json($response, ['payment' => $this->payments->present($payment->refresh()->load(PaymentDirectory::RELATIONS))] + $said);
    }
}
