<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Database\KeyedRequest;
use App\Core\Database\KeyedRequests;
use App\Core\Database\Ledger;
use App\Core\Exceptions\DomainRuleException;
use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\RequestUnderWayException;
use App\Core\Exceptions\RequestUnsureException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Notifications\Enums\Delivery;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\FirstPurchaseUsedException;
use App\Modules\Orders\Exceptions\OrderNotPayableException;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Payments\Contracts\NamingByHand;
use App\Modules\Payments\Contracts\RefundedOrders;
use App\Modules\Payments\Deposits\Services\DepositSettings;
use App\Modules\Payments\Enums\CancelOutcome;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Enums\MoneyPlace;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentChangedException;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Rewards\Services\GiftRefunds;
use App\Modules\Users\Contracts\UnpaidUsage;
use App\Support\Money;
use App\Support\Persian;
use Illuminate\Database\ConnectionInterface;

/**
 * Support's decisions about a payment, wherever they are made (the panels, the website's admins, the report group's
 * buttons, the auto-approve timer). Each checks its rule (allowed()) and who decides (never one's own payment), is one
 * compare-and-swap in PaymentService, and tells the customer only when this call decided; the loser of two decisions at
 * once is refused with DECIDED_MEANWHILE. An online payment is never approved nor rejected by hand: support asks its
 * gateway (check()).
 */
final class PaymentActions
{
    /** The rule allowed it when it was read, but it was decided otherwise before this took effect. */
    public const DECIDED_MEANWHILE = 'این پرداخت همین حالا به شکل دیگری تعیین تکلیف شد.';

    /**
     * Why a payment is not refunded whose order a prorated refund counted (`orders.refunded_amount`: part of it went back
     * to the wallet when support deleted its service, Subscriptions\Services\RefundQuotes): it would be paid back twice.
     */
    public const PRORATED = 'بخشی از این سفارش با حذف سرویسش برگردانده شده است.';

    /**
     * Why a payment is not refunded whose order a delete with a prorated refund closed at a share of nothing
     * (`orders.refunded_amount` 0: its service was settled, what was left of it counted towards other orders or nothing).
     */
    public const CLOSED_WITH_SERVICE = 'این سفارش با حذف سرویسش بسته شده است؛ بازپرداخت کامل آن ممکن نیست.';

    /** What a payment closed for good came to, when that is why an operation is refused. */
    private const CLOSED = [
        'cancelled' => 'این پرداخت لغو شده است.',
        'refunded' => 'این پرداخت بازپرداخت شده است.',
    ];

    public function __construct(
        private readonly PaymentService $payments,
        private readonly OrderActions $orders,
        private readonly GatewayRegistry $gateways,
        private readonly CustomerNotifier $notifier,
        private readonly RefundedOrders $refunded,
        private readonly OnlinePayments $online,
        private readonly ReferralService $referrals,
        private readonly DepositSettings $deposits,
        private readonly PayDeadline $deadline,
        private readonly UnpaidUsage $usage,
        private readonly KeyedRequests $requests,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * What may be done with the payment now:
     * - approve: an unpaid card payment (even a refused one — support may see the transfer after all) of an open order;
     * - reject: a receipt waiting for review;
     * - cancel: anything unpaid — and an online payment held after its order closed, nobody's word on it yet
     *   (OnlinePayments::awaitsDecision()): support's word that they settled it (PaymentService::cancel());
     * - remind: a card payment the customer never finished, of an open order;
     * - retry: the payment that paid an order whose delivery stalled (OrderActions::stalled());
     * - refund: a paid payment whose order's delivery is not under way — delivered, while what it gave can be taken back
     *   (RefundedOrders::refusal());
     * - check: an online payment opened on its gateway and not paid — waiting, its page closed, or cancelled —, whose
     *   gateway may have taken the money all the same (check()); never one held for support (OnlinePayments::isHeld());
     * - transaction: one check() is allowed for, of a gateway support may give a return's word by hand (Contracts\
     *   NamingByHand: BitPay.ir's transaction id) — a customer who paid and never came back (transaction());
     * - rikhtam: attach a deposit Rikhtam holds to it (Deposits\Services\RikhtamDeposits) — one it may approve, in a shop
     *   whose Rikhtam is connected.
     * One that went to the wallet once its order had closed (Payment::wentToWallet()) paid nothing of the order: its
     * money is the customer's, nothing to retry or refund.
     *
     * @return array{approve: bool, reject: bool, cancel: bool, remind: bool, retry: bool, refund: bool, check: bool, transaction: bool, rikhtam: bool}
     */
    public function allowed(Payment $payment): array
    {
        $order = $payment->order;
        $orderOpen = $order->status === OrderStatus::Pending;
        $card = $this->gateways->isManual($payment->method);
        $unpaid = $payment->status->isOpen();
        $paid = $payment->isPaid() && !$payment->wentToWallet();
        $approve = $card && $unpaid && $orderOpen;
        $check = $this->gateways->isOnline($payment) && $payment->link !== null && !OnlinePayments::isHeld($payment)
            && $payment->status->awaitsGateway();

        return [
            'approve' => $approve,
            'reject' => $payment->status === PaymentStatus::AwaitingReview,
            'cancel' => $unpaid || ($payment->status === PaymentStatus::Cancelled && OnlinePayments::awaitsDecision($payment)),
            'remind' => $card && in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Failed], true) && $orderOpen,
            'retry' => $paid && OrderActions::stalled($order),
            'refund' => $paid && in_array($order->status, [OrderStatus::Paid, OrderStatus::Failed, OrderStatus::Fulfilled], true) && $order->refunded_amount === null
                && ($order->status !== OrderStatus::Fulfilled || $this->refunded->refusal($order) === null),
            'check' => $check,
            'transaction' => $check && $this->gateways->namedByHand($payment->method->driver),
            'rikhtam' => $approve && $this->deposits->rikhtamConnected(),
        ];
    }

    /**
     * Accepts a card payment: the order is delivered and the customer told. An admin never approves their own payment,
     * and the website's admins only a receipt still in review (approving without one would give a service away). One
     * judged as a receipt in review — always so on the website and by the review window — is approved only while it
     * still is: a rejection or a cancel in the same moment stands, never approved over. A rejection is reversed by hand
     * alone, from a screen that shows the payment as rejected: a button drawn while its receipt was in review names that
     * (`$seen`), and approves nothing else.
     *
     * @param Actor $actor A panel's principal, one of the shop's admins on its website or in its report group, or the
     *                     review window's timer (autoApprove())
     * @param PaymentStatus|null $seen The status the screen showed (`expected_status`); null: it says none
     * @throws PaymentChangedException 409 on `status`: its status is no longer `$seen`
     * @throws ActorRefusedException 403 their own payment; on the website, no receipt in review
     * @throws ValidationException 422 on `status`: not allowed, or decided otherwise in the same moment
     * @throws OrderNotPayableException its order was paid another way or cancelled in the same moment
     */
    public function approve(Payment $payment, Actor $actor, ?PaymentStatus $seen = null): Payment
    {
        if ($seen === PaymentStatus::AwaitingReview && $payment->status !== $seen) {
            throw PaymentChangedException::decided($this->refusal($payment, 'reject'));
        }
        self::stillSeen($payment, $seen);
        $this->allow($payment, 'approve');
        if ($actor->is($payment->order->user_id)) {
            throw ActorRefusedException::ownPayment();
        }
        if ($actor->isStaff() && $payment->status !== PaymentStatus::AwaitingReview) {
            throw ActorRefusedException::receiptFirst();
        }
        if (!$this->payments->approve($payment, $actor->reviewer, receiptOnly: $payment->status === PaymentStatus::AwaitingReview)) {
            throw ValidationException::on('status', self::DECIDED_MEANWHILE);
        }
        $this->notifier->paymentSettled($payment);

        return $payment;
    }

    /** Accepts a receipt whose review window ran out, with no reviewer's name; false when it was decided otherwise first. */
    public function autoApprove(Payment $payment): bool
    {
        try {
            $this->approve($payment, Actor::system());
        } catch (ValidationException|OrderNotPayableException) {
            return false;
        }

        return true;
    }

    /**
     * Refuses a receipt with the reason the customer reads (or none); the order stays open for them to pay again.
     *
     * @throws ValidationException 422 on `status`
     */
    public function reject(Payment $payment, Actor $actor, ?string $note): Payment
    {
        $this->allow($payment, 'reject');
        if (!$this->payments->reject($payment, $actor->name(), $note)) {
            throw ValidationException::on('status', self::DECIDED_MEANWHILE);
        }
        $this->notifier->paymentRejected($payment);

        return $payment;
    }

    /**
     * Drops an unpaid payment and its open order (PaymentService::cancel()); the customer is notified only when the order
     * went too. On a payment held after its order closed it is support's word that they settled it: with `$seen`, never
     * said by a yes to cancelling the pending one it was.
     *
     * @param PaymentStatus|null $seen The status the screen showed (`expected_status`); null: it says none
     * @throws PaymentChangedException 409 on `status`: its status is no longer `$seen`
     * @throws ValidationException 422 on `status`
     */
    public function cancel(Payment $payment, Actor $actor, ?string $note, ?PaymentStatus $seen = null): Payment
    {
        self::stillSeen($payment, $seen);
        $this->allow($payment, 'cancel');
        $outcome = $this->payments->cancel($payment, $actor->name(), $note);
        if ($outcome === CancelOutcome::Lost) {
            throw ValidationException::on('status', self::DECIDED_MEANWHILE);
        }
        if ($outcome === CancelOutcome::WithOrder) {
            $this->notifier->orderCancelled($payment);
        }

        return $payment;
    }

    /**
     * Gives a paid payment back and tells the customer: what a delivered order gave a service goes first — a purchase's
     * service off its panel and the shop, a renewal's or an extra's term and traffic, the free services the order came
     * with (RefundedOrders) —, then the money, its other gifts with it (PaymentService::refund()), only while the order is
     * in the state it was judged by: one delivered meanwhile is refused, never refunded with what it gave. One whose
     * delivery failed gave nothing, unless its service's panel, asked now, has it all the same: that refund is refused
     * until the order is delivered (RefundedOrders::undelivered()); a panel that cannot be asked holds back no money.
     * A top-up's refund takes back the commission it earned the customer's referrer, and the referrer is told
     * (ReferralService::refundTakesBack(); one they spent refuses the refund, nothing taken); any other refund's money
     * stays in the shop, and its commission stands. What either's «پرداخت به ازای مصرف» services used is charged before
     * the money is taken back out of their wallet (UnpaidUsage): a top-up spent on traffic is spent. An admin never
     * refunds their own.
     * An order part of which a prorated refund gave back when support deleted its service is refused (PRORATED), and so is
     * every other order of a service deleted with one (CLOSED_WITH_SERVICE: settled at a share of nothing); one whose
     * service support deleted without one is refunded in full, as before. With `$seen`, a refund that would do otherwise
     * than its question said — its order delivered since, another amount, other gifts — is refused before anything moves.
     *
     * @param string|null $seen The row's `refund_fingerprint` the question showed (RefundTerms); null: it says none
     * @throws PaymentChangedException 409 on `status`: the refund is no longer the one `$seen` names
     * @throws ActorRefusedException 403 their own payment
     * @throws ValidationException 422 on `status`
     * @throws RefundRefusedException what the order put in the shop is no longer there, its service cannot go, its panel has
     *                                what its failed delivery was to give, or the referrer spent a top-up's commission
     * @throws DomainRuleException the service's change refused (busy, too many panel operations): nothing refunded
     */
    public function refund(Payment $payment, Actor $actor, ?string $note, ?string $seen = null): Payment
    {
        $this->allow($payment, 'refund');
        $order = $payment->order;
        if ($actor->is($order->user_id)) {
            throw ActorRefusedException::ownPayment();
        }
        if ($seen !== null && !hash_equals(RefundTerms::now($payment), $seen)) {
            throw PaymentChangedException::refundTerms();
        }
        $held = $order->status === OrderStatus::Failed ? $this->refunded->undelivered($order) : null;
        if ($held !== null) {
            throw new RefundRefusedException($held);
        }
        // Read before the refund deletes it, for the notice: a top-up has no service to take back first, so the refund's
        // own transaction is where a commission spent refuses it.
        $commission = ReferralService::refundTakesBack($order) ? $this->referrals->commissionOf($payment) : null;
        $state = $order->status;
        $removed = $state === OrderStatus::Fulfilled ? $this->refunded->takeBack($order, $actor) : null;
        // Before the refund's transaction, which locks their rows: each charge is one of its own.
        if ($order->type === OrderType::WalletTopUp && $state === OrderStatus::Fulfilled) {
            $this->usage->charge($order->user);
        }
        if ($commission !== null) {
            $this->usage->charge($commission->referrer);
        }
        // Under the order's lock, which a service's delete marks the orders it counted under (RefundQuotes::held()): a
        // prorated refund that landed first refuses this one; one after it no longer counts the order.
        $done = $this->db->transaction(function () use ($payment, $order, $actor, $note, $state): bool {
            $settled = Order::query()->whereKey($order->id)->lockForUpdate()->value('refunded_amount');
            if ($settled !== null) {
                throw ValidationException::on('status', self::settled((string) $settled));
            }

            return $this->payments->refund($payment, $actor->name(), $note, $state);
        }, Ledger::ATTEMPTS);
        if (!$done) {
            throw ValidationException::on('status', self::DECIDED_MEANWHILE);
        }
        $this->notifier->paymentRefunded($payment, $removed, $state === OrderStatus::Fulfilled && $order->type->forThemselves() ? GiftRefunds::taken($order) : null);
        if ($commission !== null) {
            $this->notifier->commissionTakenBack($commission);
        }

        return $payment;
    }

    /**
     * Reminds the customer of a card payment they never finished; returns whether the message reached them. A reminder is
     * news of it: the payment and its order are touched, so the idle checkout's expiry counts from now, and the message
     * says until when the order may be paid while that is within a day (PayDeadline::soon()). Under the request's
     * Idempotency-Key `$key`, when it sent one, the same reminder asked again is answered by what came of the first — but
     * one that reached nobody for now (Delivery::Unreachable) goes again; one that may have (Delivery::Unsure) does not.
     *
     * @throws ValidationException 422 on `status`
     * @throws KeyReusedException 422 on `idempotency_key`: the key was another request's
     * @throws RequestUnderWayException|RequestUnsureException 409: the first try is still at work, or was cut short
     */
    public function remind(Payment $payment, ?string $key = null): Delivery
    {
        $request = KeyedRequest::of($key, $payment->shop()->id, 'remind', ['payment' => $payment->id]);
        $earlier = $this->requests->answered($request);
        if ($earlier !== null) {
            return Delivery::from($earlier);
        }
        $this->allow($payment, 'remind');

        $delivery = Delivery::Unreachable;
        $earlier = $this->requests->once($request, function () use ($payment, &$delivery): ?string {
            $payment->touch();
            $payment->order->touch();
            $delivery = $this->notifier->paymentReminder($payment, $this->deadline->soon($payment->order));

            return $delivery === Delivery::Unreachable ? null : $delivery->value;
        }, unsure: static fn(): bool => true);

        return $earlier !== null ? Delivery::from($earlier) : $delivery;
    }

    /**
     * Retries the delivery of the order the payment paid (OrderActions::retry()).
     *
     * @throws ValidationException 422 on `status`
     */
    public function retry(Payment $payment): Payment
    {
        $this->allow($payment, 'retry');
        $this->orders->retry($payment->order);

        return $payment;
    }

    /**
     * Asks an online payment's gateway what came of it (OnlinePayments::check()): paid, it is settled and the customer
     * told; closed, it fails. The gateway's word alone moves it. `$by`: who of support asked — the report of a hold the
     * answer causes names them. What it said, and whether it was asked at all: false when it had nothing to ask with — no
     * customer's return named anything on the payment (OnlineVerdict::$unasked).
     *
     * @return array{OnlineState, bool}
     * @throws ValidationException 422 on `status`
     * @throws GatewayUnavailableException the gateway could not say — nothing changed —, or its answer held it (`held`)
     */
    public function check(Payment $payment, ?Actor $by = null): array
    {
        $this->allow($payment, 'check');

        return $this->online->checkAsked($payment, $by?->reviewer);
    }

    /**
     * Asks an online payment's gateway about `$typed`, what its own panel shows of the payment — what the customer's
     * return would have named, for one who paid and never came back (Contracts\NamingByHand: BitPay.ir's transaction
     * id; the transfer's hash, for a payment made straight on a blockchain) —, kept on it and asked as a return's word is
     * (OnlinePayments::heardReturn(), which says who gave it in the log): the gateway's own answer, and its checks of the
     * amount and the payment's number, decide — paid by it, it is settled under `$by`'s name (into its order, or the
     * wallet once the order closed) and the customer told, as a late answer of the gateway's would. Persian digits are
     * read as digits.
     *
     * @throws ValidationException 422 on `status`; on `transaction`: none given, or not such an id of its gateway's
     * @throws GatewayUnavailableException the gateway could not say — the word kept, asked again by the shop; `lost`
     *                                     when it could not be kept either —, or its answer held it (`held`)
     */
    public function transaction(Payment $payment, string $typed, ?Actor $by = null): OnlineState
    {
        $this->allow($payment, 'transaction');
        $typed = Persian::latinDigits(trim($typed));
        $coin = $this->gateways->namedByPayer($payment->method->driver);
        if ($typed === '') {
            throw ValidationException::on('transaction', $coin ? CoinTransfers::NOT_A_HASH : 'شماره تراکنش را همان‌طور که پنل درگاه برای این پرداخت نشان می‌دهد وارد کنید.');
        }
        $gateway = $this->gateways->forPayment($payment);
        $word = $gateway instanceof NamingByHand ? $gateway->typed($payment, $typed) : null;
        if ($word === null) {
            throw ValidationException::on('transaction', $coin ? CoinTransfers::NOT_A_HASH : 'این شماره تراکنشی از این درگاه نیست؛ آن را همان‌طور که پنل درگاه برای این پرداخت نشان می‌دهد وارد کنید.');
        }

        return $this->online->heardReturn($payment, $word, $by?->reviewer);
    }

    /** @throws PaymentChangedException its status is no longer `$seen`, the one the screen showed (null: it says none) */
    private static function stillSeen(Payment $payment, ?PaymentStatus $seen): void
    {
        if ($seen !== null && $payment->status !== $seen) {
            throw PaymentChangedException::to($payment->status);
        }
    }

    /**
     * @param 'approve'|'reject'|'cancel'|'remind'|'retry'|'refund'|'check'|'transaction' $action
     * @throws ValidationException 422 on `status`, worded by the state the payment and its order are in
     */
    private function allow(Payment $payment, string $action): void
    {
        if (!$this->allowed($payment)[$action]) {
            throw ValidationException::on('status', $this->refusal($payment, $action));
        }
    }

    /**
     * Why an action is not allowed, worded by the state the payment and its order are in now (the report group's buttons
     * say it too). `receipt` words why a receipt is not taken (PaymentService::awaitsReceipt()).
     *
     * @param 'approve'|'reject'|'cancel'|'remind'|'retry'|'refund'|'check'|'transaction'|'receipt' $action
     */
    public function refusal(Payment $payment, string $action): string
    {
        $status = $payment->status;
        $order = $payment->order;
        // Worded as an online payment: its gateway's an online one — or its driver is no longer installed, as only an online
        // gateway's ever is (the card's and the built-ins' are part of the shop), opened on it or not.
        $kind = $this->gateways->kind($payment->method->driver);
        $online = $kind === GatewayKind::Online || $kind === null;
        // Made straight on a blockchain, or in Telegram Stars: no gateway to speak of, only its network, or Telegram.
        $place = MoneyPlace::of($payment->method->driver, $this->gateways);
        $teller = $place->teller();

        // Held for support — what its gateway said does not fit it, it kept the money unsettled, closed it with money in,
        // or its driver is no longer installed —: its own note says which.
        $asks = in_array($action, ['check', 'transaction'], true);
        if ($asks && OnlinePayments::isHeld($payment)) {
            return PaymentService::noteWords(in_array($payment->note, PaymentService::HELD_NOTES, true) ? $payment->note : PaymentService::NOTE_HELD, $place) . '.';
        }
        // A gateway that takes no word by hand: asked as it is.
        if ($action === 'transaction' && !$status->isSettled() && $payment->link !== null && $kind === GatewayKind::Online && !$this->gateways->namedByHand($payment->method->driver)) {
            return ($place === MoneyPlace::Panel ? 'این درگاه' : 'این روش پرداخت') . " شماره تراکنش نمی‌گیرد؛ نتیجه را با «استعلام از {$teller}» بپرسید.";
        }
        // Opened on a gateway whose driver is no longer installed: nothing can ask it a transaction.
        if ($action === 'transaction' && !$status->isSettled() && $payment->link !== null && $kind === null) {
            return 'درایور درگاه این پرداخت دیگر در فروشگاه نصب نیست و شماره تراکنش نمی‌گیرد؛ پرداخت را در خود درگاه بررسی کنید.';
        }
        // Unpaid, and no online payment opened on its gateway: nothing to ask it.
        if ($asks && !$status->isSettled()) {
            return $online ? ($place === MoneyPlace::Panel ? 'این پرداخت در درگاه باز نشد' : 'این پرداخت باز نشد') . '؛ چیزی برای استعلام ندارد.' : 'استعلام از درگاه فقط برای پرداخت آنلاین است.';
        }
        if ($status === PaymentStatus::Paid) {
            $untakable = $action === 'refund' && $order->status === OrderStatus::Fulfilled ? $this->refunded->refusal($order) : null;

            return match (true) {
                // A renewal not delivered — another of the service came after its checkout (OrderService::notRenewed()) —,
                // or a payment that came after its order closed: either way its money is the customer's already, with no
                // refund to point a cancel to.
                in_array($action, ['cancel', 'retry', 'refund'], true) && $payment->wentToWallet() => match (true) {
                    $payment->notRenewed() => 'این تمدید تحویل نشد چون سرویس تمدید دیگری داشت که در پیش‌فاکتور آن نبود؛ مبلغش به کیف پول مشتری رفت؛ نه تحویلی دارد نه بازپرداختی.',
                    // An order the shop's own rule refused at its delivery: the note says which rule, and where the money went.
                    FirstPurchaseUsedException::says($payment->note), ServiceChangedHandsException::says($payment->note) => (string) $payment->note,
                    default => 'این پرداخت بعد از بسته شدن سفارشش رسید و مبلغش به کیف پول مشتری رفت؛ نه تحویلی دارد نه بازپرداختی.',
                },
                $action === 'cancel' => 'این پرداخت انجام شده است و لغو نمی‌شود؛ برای برگرداندن مبلغ، بازپرداختش کنید.',
                in_array($action, ['remind', 'check', 'transaction'], true) => 'این پرداخت انجام شده است.',
                $action === 'refund' && $order->refunded_amount !== null => self::settled($order->refunded_amount),
                $untakable !== null => $untakable,
                $action === 'retry' => $order->status === OrderStatus::Fulfilled
                    ? 'سفارش این پرداخت تحویل شده است.'
                    : 'تحویل سفارش این پرداخت در جریان است؛ اگر تا چند دقیقه دیگر تمام نشد، دوباره امتحان کنید.',
                $action === 'refund' => PaymentService::DELIVERY_RUNNING,
                default => 'این پرداخت تایید شده است.',
            };
        }
        if (!$status->isOpen()) {
            return self::CLOSED[$status->value];
        }

        // Open — pending, a receipt in review, refused —, which anyone may cancel: the money is not in.
        return match ($action) {
            'reject' => match (true) {
                $online => "پرداخت آنلاین رسیدی ندارد؛ نتیجه‌اش را {$teller} می‌گوید.",
                $status === PaymentStatus::Pending => 'رسید این پرداخت هنوز نرسیده است.',
                default => self::failed($payment),
            },
            'retry', 'refund' => 'این پرداخت انجام نشده است.',
            default => match (true) {
                !$this->gateways->isManual($payment->method) => match ($action) {
                    'remind' => 'یادآوری فقط برای پرداخت کارت به کارت است.',
                    'receipt' => 'رسید فقط برای پرداخت کارت به کارت فرستاده می‌شود.',
                    default => $online ? "پرداخت آنلاین تایید دستی ندارد؛ نتیجه‌اش را {$teller} می‌گوید." : 'پرداخت از کیف پول تایید دستی ندارد.',
                },
                in_array($action, ['remind', 'receipt'], true) && $status === PaymentStatus::AwaitingReview => 'رسید این پرداخت رسیده و در انتظار بررسی است.',
                $action === 'receipt' && $status === PaymentStatus::Failed => self::failed($payment),
                $order->status === OrderStatus::Cancelled => 'سفارش این پرداخت لغو شده است.',
                default => 'این سفارش با پرداخت دیگری تسویه شده است.',
            },
        };
    }

    /**
     * Why an order a service's delete with a prorated refund settled (`$refunded`, its `refunded_amount`) is not refunded
     * in full: part of it went back (PRORATED), or nothing of it did and it was closed with the service (CLOSED_WITH_SERVICE).
     */
    private static function settled(string $refunded): string
    {
        return Money::isPositive($refunded) ? self::PRORATED : self::CLOSED_WITH_SERVICE;
    }

    /** A payment that failed: its receipt refused, or — none sent — its gateway said no. */
    private static function failed(Payment $payment): string
    {
        return $payment->receipt_at !== null ? 'رسید این پرداخت رد شده است.' : 'این پرداخت ناموفق بوده است.';
    }
}
