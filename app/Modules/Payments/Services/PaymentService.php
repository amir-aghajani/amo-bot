<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Database\Ledger;
use App\Core\Database\Transitions;
use App\Core\Exceptions\ValidationException;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\OrderNotPayableException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\DTO\CardSum;
use App\Modules\Payments\DTO\PaymentInitiation;
use App\Modules\Payments\DTO\PaymentResult;
use App\Modules\Payments\Enums\CancelOutcome;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Enums\MoneyPlace;
use App\Modules\Payments\Enums\OnlineSettlement;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Exceptions\PaymentConfirmingException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\Exceptions\PaymentSettledException;
use App\Modules\Payments\Exceptions\ReceiptBlockedException;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Exceptions\CurrencyUnavailableException;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Rewards\Services\Cashback;
use App\Modules\Rewards\Services\GiftRefunds;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Users\Exceptions\InsufficientBalanceException;
use App\Modules\Users\Exceptions\WalletFullException;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\CustomerPictures;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;

/**
 * Payments and their settlement. Every move of a payment is a compare-and-swap on `payments.status` (Transitions) that
 * says whether this call made it, so of two decisions at once (support and the auto-approve timer, two refund clicks)
 * exactly one takes effect — and only that one tells anyone (PaymentActions). Settling a payment and claiming its order
 * (pending → paid) are one transaction; the delivery runs after the commit, since it talks to a panel. Receipts and
 * their verdicts are reported to the report group in the same transaction as the move. A settlement and a refund move
 * money, and are tried again on a deadlock (Core\Database\Ledger::ATTEMPTS): nothing in them but database work — the
 * gateway's part included (GatewayInterface::settle()) —, the customer told after the commit.
 */
final class PaymentService
{
    /** A refund asked while the delivery it would undo is under way. */
    public const DELIVERY_RUNNING = 'تحویل این سفارش همین حالا در جریان است؛ کمی بعد دوباره امتحان کنید.';

    /** The note on the order's other open payments once it was paid another way (a refused receipt keeps its own reason). */
    public const NOTE_PAID_OTHERWISE = 'سفارش با روش دیگری پرداخت شد';

    /** The note on an online payment whose page closed with nothing paid (OnlinePayments). */
    public const NOTE_LINK_CLOSED = 'مهلت پرداخت در درگاه تمام شد';

    /**
     * The note on an online payment whose page closed without its gateway ever asked: one only the customer's return names
     * what to ask about (Contracts\NamingReturn), and none came (OnlineVerdict::$unasked) — never its word of no money.
     * The customer reads it too.
     */
    public const NOTE_UNASKED = 'مهلت پرداخت در درگاه تمام شد و بازگشتی از صفحه درگاه به فروشگاه نرسید؛ این درگاه بدون شماره تراکنشی که در بازگشت می‌دهد استعلام نمی‌شود. اگر پرداخت انجام شده است، پشتیبانی آن را در پنل درگاه بررسی و ثبت می‌کند';

    /**
     * The note on an online payment the shop gave up on while its gateway could not say what came of it — out of reach, or
     * an answer the shop could not read (OnlinePayments::close()) —: never its word of no money, and support is told. The
     * customer reads it too.
     */
    public const NOTE_UNANSWERED = 'مهلت پرداخت در درگاه تمام شد و درگاه جواب نداد؛ معلوم نیست پرداخت انجام شده است یا نه. اگر انجام شده است، پشتیبانی آن را در پنل درگاه بررسی و ثبت می‌کند';

    /**
     * The note on an online payment opened in its gateway's test mode, closed unasked once its method is live (Services\
     * OnlinePayments): no money moved on it.
     */
    public const NOTE_OPENED_IN_TEST = 'در حالت آزمایشی باز شده بود';

    /**
     * The note on an online payment whose page opens once (Contracts\SingleUsePage), its customer led on to it, closed as
     * the order's next checkout opened a new one (openOnline()): its gateway is still asked about it a while — settled, if
     * it confirms money paid on it; a gateway of such pages (Vandar and PayStar among them) gives money it never confirmed
     * back. Worded to hold after the asking ends, as the note stays.
     */
    public const NOTE_REPLACED = 'صفحه تازه‌ای برای این سفارش باز شد؛ اگر با این صفحه پرداخت شده باشد، با تایید درگاه ثبت می‌شود و اگر تایید نشود، درگاه مبلغ را برمی‌گرداند';

    /** The note on an online payment the gateway took after its order had closed: its money went to the wallet. */
    public const NOTE_TO_WALLET = 'سفارش پیش از رسیدن این پرداخت بسته شده بود؛ مبلغ به کیف پول مشتری رفت';

    /**
     * The note on an online payment held for support: its gateway confirmed it, for what does not fit it (OnlinePayments).
     * One the shop never verified has its own (NOTE_HELD_MONEY_BACK, NOTE_HELD_UNCONFIRMED).
     */
    public const NOTE_HELD = 'درگاه این پرداخت را با سفارش یا مبلغ دیگری تایید کرد؛ پشتیبانی باید آن را در درگاه بررسی کند';

    /**
     * The note on one held for support since its gateway kept money on it unsettled past the owner's hours after its page
     * closed (ScheduleSettings::reviewHours(), «زمان‌بندی کارها»): no number in it, since the hours are the owner's.
     */
    public const NOTE_UNSETTLED = 'درگاه پولی را که برای این پرداخت رسیده بود تا پایان مهلت تسویه پس از بسته شدن صفحه هم تسویه نکرد؛ پشتیبانی باید آن را در درگاه بررسی کند';

    /** NOTE_UNSETTLED as it read while the hours were a fixed two days: a payment held then still carries it. */
    private const NOTE_UNSETTLED_TWO_DAYS = 'درگاه پولی را که برای این پرداخت رسیده بود دو روز پس از بسته شدن صفحه هم تسویه نکرد؛ پشتیبانی باید آن را در درگاه بررسی کند';

    /** The note on one held for support at once: its gateway closed it after saying money had come in on it (OnlinePayments). */
    public const NOTE_CLOSED_WITH_MONEY = 'درگاه این پرداخت را بست، با اینکه پیش‌تر گفته بود پولی برای آن رسیده است؛ پشتیبانی باید آن را در درگاه بررسی کند';

    /**
     * The note on one held for support when asked about after its gateway's driver was taken out of the shop: nothing can
     * ask that gateway now (OnlinePayments).
     */
    public const NOTE_GATEWAY_GONE = 'درایور درگاه این پرداخت دیگر در فروشگاه نصب نیست و از درگاه پرسیده نمی‌شود؛ پشتیبانی باید آن را در خود درگاه بررسی کند';

    /**
     * The note on one held for support when what its gateway's signed webhooks named on it cannot be followed up: more of
     * the gateway's own payments than the shop follows, or ones the gateway could not say what came of by the time the
     * shop gives up (OnlinePayments).
     */
    public const NOTE_UNFOLLOWED = 'درگاه برای این پرداخت از پرداخت‌هایی خبر داد که فروشگاه نتوانست نتیجه‌شان را از آن بگیرد؛ پشتیبانی باید آن را در درگاه بررسی کند';

    /**
     * NOTE_UNFOLLOWED of a gateway whose customer's returns name what to ask about (Contracts\NamingReturn): what they
     * named, the gateway could not say what came of by the time the shop gives up (OnlinePayments).
     */
    public const NOTE_UNFOLLOWED_RETURNS = 'مشتری با شماره تراکنشی از درگاه به فروشگاه برگشت که فروشگاه نتوانست نتیجه‌اش را از درگاه بگیرد؛ پشتیبانی باید آن را در درگاه بررسی کند';

    /**
     * NOTE_HELD of a payment the shop never verified, whose gateway gives the money back to the payer (Enums\
     * UnverifiedHold::MoneyBack: an amount refused before or at verify, money given back after verify said it was being
     * confirmed): none of it is the shop's to approve by hand.
     */
    public const NOTE_HELD_MONEY_BACK = 'درگاه این پرداخت را تایید نکرد و پولش را به مشتری برمی‌گرداند؛ پشتیبانی نباید آن را دستی تایید کند';

    /**
     * NOTE_HELD of a payment the shop never verified, or whose gateway would not say whether it was (Enums\UnverifiedHold::
     * Unknown): what came of its money only the gateway's panel shows.
     */
    public const NOTE_HELD_UNCONFIRMED = 'درگاه این پرداخت را تایید نکرد یا روشن نگفت که تایید کرده است؛ پشتیبانی تا پولش را در پنل درگاه نبیند نباید آن را دستی تایید کند';

    /**
     * NOTE_HELD of a payment a transfer was named on that is in the shop's wallet, final, and no payment's by its amount or
     * its time (Enums\UnverifiedHold::Unclaimed): the money is real, and nothing says it is this customer's. In its
     * network's words already: only a payment made straight on a blockchain is held so.
     */
    public const NOTE_HELD_UNCLAIMED = 'واریزی با هشی که برای این پرداخت ثبت شده به کیف پول فروشگاه رسیده است، ولی مبلغ یا زمانش با هیچ پرداختی جور نیست و معلوم نیست واریز چه کسی است؛ پشتیبانی باید پیش از دادن هر چیزی، مبلغ و مشتری را بررسی کند';

    /**
     * NOTE_HELD of a payment made straight on a blockchain whose money was sent after its time was over and is worth less by
     * now than its sum, or the shop has no rate to say it by (Enums\UnverifiedHold::CameLate).
     */
    public const NOTE_HELD_CAME_LATE = 'واریز این پرداخت پس از پایان مهلت آن فرستاده شده و ارزش امروز آن از مبلغ پرداخت کمتر است یا فروشگاه نرخی برای آن ندارد؛ پشتیبانی باید حق مشتری را به ارزش امروز بدهد (مقداری که رسیده است ضرب در «نرخ خوانده‌شده» همان ارز در «نرخ ارز»، یا نرخ نگه‌داشته پایین‌تر آنجا)، نه به اندازه مبلغ پرداخت';

    /**
     * The notes of an online payment closed knowing nothing was paid on it: its gateway said so under the credential it
     * was opened with (NOTE_LINK_CLOSED, askedAfterAll()'s included), or it was opened in test mode (NOTE_OPENED_IN_TEST)
     * — kept when it is cancelled after (expire(), settle()): Services\OnlinePayments never holds one for a credential
     * changed since.
     */
    public const CLOSED_KNOWN_UNPAID = [self::NOTE_LINK_CLOSED, self::NOTE_OPENED_IN_TEST];

    /** The notes a hold for support writes — support's words, never the customer's to read; an earlier version's too. */
    public const HELD_NOTES = [self::NOTE_HELD, self::NOTE_HELD_MONEY_BACK, self::NOTE_HELD_UNCONFIRMED, self::NOTE_HELD_UNCLAIMED, self::NOTE_HELD_CAME_LATE, self::NOTE_UNSETTLED, self::NOTE_UNSETTLED_TWO_DAYS, self::NOTE_CLOSED_WITH_MONEY, self::NOTE_GATEWAY_GONE, self::NOTE_UNFOLLOWED, self::NOTE_UNFOLLOWED_RETURNS];

    /** The note on a payment that could not be opened (GatewayUnavailableException::UNAVAILABLE) by a method with no gateway of its own. */
    private const METHOD_UNAVAILABLE = 'این روش پرداخت الان در دسترس نیست؛ کمی بعد دوباره امتحان کنید یا روش دیگری را انتخاب کنید.';

    /**
     * What these notes say of a payment made straight on a blockchain (noteWords()): it has no gateway that answers and no
     * panel to look in, only its network and the shop's wallet.
     */
    private const COIN_NOTES = [
        GatewayUnavailableException::UNAVAILABLE => self::METHOD_UNAVAILABLE,
        self::NOTE_LINK_CLOSED => 'مهلت پرداخت تمام شد و واریزی برای آن پیدا نشد',
        self::NOTE_UNANSWERED => 'مهلت پرداخت تمام شد و فروشگاه نتوانست نتیجه‌اش را از شبکه بگیرد؛ معلوم نیست پرداخت انجام شده است یا نه. اگر انجام شده است، پشتیبانی آن را با هش تراکنش بررسی و ثبت می‌کند',
        self::NOTE_HELD => 'واریزی که برای این پرداخت پیدا شد با مبلغ یا زمان آن جور نیست؛ پشتیبانی باید آن را با هش تراکنش در شبکه بررسی کند',
        self::NOTE_HELD_UNCONFIRMED => 'فروشگاه نتوانست واریز این پرداخت را در شبکه تایید کند؛ پشتیبانی تا پولش را در کیف پول فروشگاه نبیند نباید آن را دستی تایید کند',
        self::NOTE_UNSETTLED => 'واریزی که برای این پرداخت در شبکه دیده شد تا پایان مهلت بررسی هم نهایی نشد؛ پشتیبانی باید آن را با هش تراکنش در شبکه بررسی کند',
        self::NOTE_CLOSED_WITH_MONEY => 'واریزی که پیش‌تر برای این پرداخت در شبکه دیده شده بود نهایی نشد؛ پشتیبانی باید آن را با هش تراکنش در شبکه بررسی کند',
        self::NOTE_UNFOLLOWED_RETURNS => 'فروشگاه نتوانست نتیجه هشی را که برای این پرداخت ثبت شده است از شبکه بگیرد؛ پشتیبانی باید آن را در شبکه بررسی کند',
    ];

    /** What these notes say of a payment in Telegram Stars (noteWords()): its money is in the bot's own balance, in Telegram. */
    private const STARS_NOTES = [
        GatewayUnavailableException::UNAVAILABLE => self::METHOD_UNAVAILABLE,
        self::NOTE_LINK_CLOSED => 'مهلت پرداخت تمام شد و ستاره‌ای برای آن پرداخت نشد',
        self::NOTE_UNANSWERED => 'مهلت پرداخت تمام شد و تلگرام جواب نداد؛ معلوم نیست پرداخت انجام شده است یا نه. اگر انجام شده است، پشتیبانی آن را در تراکنش‌های ستاره ربات در تلگرام بررسی و ثبت می‌کند',
        self::NOTE_HELD => 'ستاره‌هایی که برای این پرداخت به ربات رسید با تعداد خواسته‌شده یکی نیست؛ پشتیبانی باید آن را در تراکنش‌های ستاره ربات در تلگرام بررسی کند',
        self::NOTE_HELD_UNCONFIRMED => 'تلگرام این پرداخت را تایید نکرد یا فروشگاه نتوانست درباره آن بپرسد؛ پشتیبانی تا ستاره‌هایش را در تراکنش‌های ربات در تلگرام نبیند نباید آن را دستی تایید کند',
        self::NOTE_UNSETTLED => 'تلگرام از پرداخت ستاره برای این سفارش خبر داد، ولی تا پایان مهلت بررسی هم در تراکنش‌های ربات دیده نشد؛ پشتیبانی باید آن را در تراکنش‌های ستاره ربات در تلگرام بررسی کند',
        self::NOTE_CLOSED_WITH_MONEY => 'تلگرام پیش‌تر از پرداخت ستاره برای این سفارش خبر داده بود، ولی پرداخت بی‌نتیجه بسته شد؛ پشتیبانی باید آن را در تراکنش‌های ستاره ربات در تلگرام بررسی کند',
        self::NOTE_UNFOLLOWED => 'تلگرام برای این پرداخت از تراکنش‌هایی خبر داد که فروشگاه نتوانست نتیجه‌شان را بگیرد؛ پشتیبانی باید آن را در تراکنش‌های ستاره ربات در تلگرام بررسی کند',
    ];

    /**
     * Minutes an online payment's page must still take money for a checkout to show it again; one closing sooner is left
     * to the gateway's word and a new payment is opened.
     */
    public const LINK_SPARE_MINUTES = 3;

    /** The longest words a receipt keeps (`receipt_note`): a caption in the bot is cut to it, a website's note held to it. */
    public const RECEIPT_NOTE_MAX = 1024;

    /** The longest refund note: it is written into the refund's wallet line, so a ledger line's limit. */
    public const REFUND_NOTE_MAX = Ledger::NOTE_MAX;

    /**
     * A receipt sent after its order was dropped unpaid (expiredUnpaid()), in the website's words — the bot's are the
     * owner's («رسید پس از پایان مهلت پرداخت»).
     */
    public const RECEIPT_ORDER_EXPIRED = 'مهلت پرداخت این فاکتور تمام شده بود؛ اگر واریز کرده‌اید، رسید را در «پشتیبانی» بفرستید تا بررسی شود.';

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly PaymentCards $cards,
        private readonly OrderService $orders,
        private readonly WalletService $wallet,
        private readonly TrafficPool $pool,
        private readonly ReferralService $referrals,
        private readonly ShopReports $reports,
        private readonly Cashback $cashback,
        private readonly GiftRefunds $gifts,
        private readonly OnlineInvoices $invoices,
        private readonly MethodAccess $access,
        private readonly ReceiptsInReview $inReview,
        private readonly ScheduleSettings $schedule,
        private readonly PaymentMethods $methods,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * A payment's note as it is read: where it speaks of a gateway, in the words of where its money is seen (`$place`) —
     * its network's (COIN_NOTES), or Telegram's (STARS_NOTES). The note kept is the same for every gateway — code tells
     * payments apart by it —, so its words are chosen where it is shown.
     */
    public static function noteWords(?string $note, MoneyPlace $place): ?string
    {
        return $note === null ? null : match ($place) {
            MoneyPlace::Panel => $note,
            MoneyPlace::Network => self::COIN_NOTES[$note] ?? $note,
            MoneyPlace::Telegram => self::STARS_NOTES[$note] ?? $note,
        };
    }

    /**
     * The order's online payment held for support and still waiting — pending, or failed with its page
     * (OnlinePayments::awaitsSupport()) —, whatever its method: one support cancelled holds nothing. Null for none.
     */
    public static function heldOf(Order $order): ?Payment
    {
        return $order->payments()->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::Failed->value])->whereNotNull('invoice->held')->first();
    }

    /**
     * A payment of the order held for support (heldOf()) may be money its gateway took: the order is paid no other way
     * meanwhile.
     *
     * @throws PaymentHeldException
     */
    public static function refuseHeld(Order $order): void
    {
        $held = self::heldOf($order);
        if ($held !== null) {
            throw new PaymentHeldException($held);
        }
    }

    /**
     * The order's payments with that method its gateway has money on, not settled yet (OnlinePayments::hasMoneyIn()), the
     * newest first: unpaid, replaced ones among them, and not held. Neither one support cancelled, nor one opened in the
     * gateway's test mode while the method is live, on which no money moved.
     *
     * @return Collection<int, Payment>
     */
    public function moneyIn(Order $order, PaymentMethod $method): Collection
    {
        return $order->payments()
            ->where('payment_method_id', $method->id)
            ->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::Failed->value])
            ->whereNotNull('invoice->money_in')
            ->whereNull('invoice->held')
            ->latest('id')
            ->with('method')
            ->get()
            ->reject(fn(Payment $payment): bool => GatewayRegistry::openedInTest($payment) === true && !$this->gateways->inTestMode($payment->method));
    }

    /**
     * Starts paying an open order, at an amount within the method's bounds. The wallet settles at once: the payment is
     * made, charged and the order paid in one transaction, then delivered — losing the order to another payment at that
     * moment leaves nothing behind; the order's row is locked first, as a cancel takes it (dropping()), before the new
     * payment's foreign key would share it. A card transfer waits for its receipt: the order's open payment with that
     * method is reused — with the card it was shown —, else a new one is made with a card picked for it
     * (PaymentCards::pick()), or none while the shop takes card payments in support's private chat (openPayment()). An
     * online gateway's payment is opened on the gateway and waits for its word (payOnline()); one it would not open
     * fails, the order left open.
     *
     * Only with a method the order's customer may use (MethodAccess: switched on and their account old enough, or on its
     * allow list — never on its block list) — but for a free order the wallet row settles, switched on or not.
     *
     * @return array{payment: Payment, initiation: PaymentInitiation}
     * @throws OrderNotPayableException the order is not open any more, or is for a service handed to another customer
     *                                  since (Order::serviceChangedHands()); nothing was written
     * @throws MethodUnavailableException 422 on `method_id`: the customer may not use the method (its block list, it off
     *                                    or asking an older account), the amount is outside its bounds, or no card of
     *                                    it has room for it today; nothing was written
     * @throws PaymentConfirmingException 422 on `status`: an online payment of the order with the method has money in at
     *                                    its gateway, and its page cannot be shown again; nothing was written
     * @throws PaymentHeldException 422 on `status`: an online payment of the order is held for support; nothing was written
     */
    public function createForOrder(Order $order, PaymentMethod $method): array
    {
        if ($order->serviceChangedHands()) {
            throw new OrderNotPayableException($order);
        }
        if (!PaymentMethods::pays($method, $order->type)) {
            throw new \InvalidArgumentException("Payment method #{$method->id} cannot pay order #{$order->id}.");
        }
        // A free order is settled by the wallet row even when it is switched off: it takes nothing.
        $free = $method->isWallet() && !Money::isPositive($order->amount);
        // A built-in method asks nothing of the customer (its switch alone): their row is not read for it.
        $refused = $free ? null : $this->access->refusal($method, MethodAccess::builtin($method) ? null : $order->user);
        if ($refused !== null) {
            throw $refused;
        }
        if (!PaymentMethods::within($method, $order->amount)) {
            throw MethodUnavailableException::outOfBounds($method);
        }
        $gateway = $this->gateways->forMethod($method);
        $kind = $this->gateways->kind($method->driver);

        // An online gateway's page: the payment opened on the gateway once, outside any transaction.
        if ($kind === GatewayKind::Online && $gateway instanceof OnlineGateway) {
            return $this->payOnline($order, $method, $gateway);
        }
        // Anything else but an instant gateway waits for the customer: a card transfer for its receipt.
        if ($kind !== GatewayKind::Instant) {
            $payment = $this->openPayment($order, $method);

            return ['payment' => $payment, 'initiation' => $gateway->initiate($payment)];
        }

        try {
            [$payment, $result] = $this->db->transaction(function () use ($order, $method, $gateway): array {
                Order::query()->whereKey($order->id)->lockForUpdate()->value('id');
                $payment = $this->newPayment($order, $method);

                return [$payment, $this->settle($payment, $gateway, null, PaymentStatus::open())];
            }, Ledger::ATTEMPTS);
        } catch (OrderNotPayableException $e) {
            $this->logger->info('Order {order} closed before its {gateway} payment settled: rolled back', ['order' => $order->id, 'gateway' => $method->driver]);

            throw $e;
        }
        if ($result->success) {
            $this->settled($payment);
        }

        return ['payment' => $payment->refresh(), 'initiation' => $gateway->initiate($payment)];
    }

    /**
     * Settles a payment its online gateway said was paid (OnlinePayments asked it), in one transaction under a lock on
     * the order: an open order is paid by it as a receipt's approval pays it (settle()), and delivered after the commit;
     * an order closed meanwhile — paid another way, cancelled, expired — leaves the money the customer's: the payment is
     * paid with NOTE_TO_WALLET and its amount goes to their wallet, the report group told. A payment the shop had given
     * up on (its page closed, failed; cancelled with its order) is settled all the same: the gateway took the money.
     * `$reference` is the gateway's latest id of it, if it gave one; `$reviewer`, who of support gave the word it was paid
     * by (Services\OnlinePayments::heardReturn()) — none when the gateway's word came any other way.
     */
    public function settleOnline(Payment $payment, ?string $reference, ?string $reviewer = null): OnlineSettlement
    {
        $gateway = $this->gateways->forPayment($payment);
        $from = PaymentStatus::awaitingGateway();
        if ($reference !== null) {
            // What the gateway's settle() writes as the payment's reference (Contracts\OnlineGateway).
            $payment->reference = $reference;
        }

        try {
            $outcome = $this->db->transaction(function () use ($payment, $gateway, $from, $reviewer): OnlineSettlement {
                $orderStatus = self::lockOrder($payment);
                // Held for support in the meantime: what any gateway says of it from then on is support's to weigh. Read
                // under the payment's lock — a hold written at this moment (OnlinePayments' marks) waits for this
                // settlement and finds it paid, or this waits for the hold and finds it held —, and its invoice as it is now.
                $row = Payment::query()->whereKey($payment->id)->lockForUpdate()->first(['id', 'invoice']);
                if ($row === null || OnlinePayments::isHeld($row)) {
                    throw new PaymentSettledException($payment);
                }
                if ($orderStatus === OrderStatus::Pending) {
                    $this->settle($payment, $gateway, $reviewer, $from);

                    return OnlineSettlement::Settled;
                }
                // Marked in its invoice — not by its note's words — as having paid nothing of the order (Payment::wentToWallet()).
                $marked = ['to_wallet' => true] + ($row->invoice ?? []);
                if (!Transitions::move($payment, 'status', $from, PaymentStatus::Paid, ['reference' => $payment->reference, 'reviewer' => $reviewer, 'note' => self::NOTE_TO_WALLET, 'invoice' => $marked, 'paid_at' => now()])) {
                    throw new PaymentSettledException($payment);
                }
                // What it was worth: an exact dollar price paid late is its dollars, never the order's Toman (Payment::worth()).
                $this->wallet->credit($payment->order->user, $payment->worth(), WalletService::describeLatePayment($payment));
                $this->reports->latePayment($payment);

                return OnlineSettlement::Credited;
            }, Ledger::ATTEMPTS);
        } catch (PaymentSettledException) {
            $payment->refresh();

            return OnlineSettlement::Decided;
        }
        if ($outcome === OnlineSettlement::Settled) {
            $this->settled($payment);
        }

        return $outcome;
    }

    /**
     * An online payment closed with nothing paid: pending → failed, `$note` saying why — its page closed (NOTE_LINK_CLOSED,
     * NOTE_UNASKED when its gateway was never asked, or NOTE_UNANSWERED when it could not say), opened in its gateway's test mode while its method is live now
     * (NOTE_OPENED_IN_TEST), or a page that opens once replaced by the order's next checkout (NOTE_REPLACED). True when
     * this call moved it.
     */
    public function closeOnline(Payment $payment, string $note = self::NOTE_LINK_CLOSED): bool
    {
        return Transitions::move($payment, 'status', [PaymentStatus::Pending], PaymentStatus::Failed, ['note' => $note]);
    }

    /**
     * A payment closed as never asked (NOTE_UNASKED), or with its gateway not answering (NOTE_UNANSWERED), whose gateway was
     * asked since and said it was not paid: noted closed as asked (NOTE_LINK_CLOSED), so neither its customer nor support
     * reads that nobody knows. Only while it is still failed with that note — or cancelled with it since, its order paid another way or dropped (expire(), settle()
     * keep a payment's note) —: no news of it, its updated_at as it was. True when this call wrote it.
     */
    public function askedAfterAll(Payment $payment): bool
    {
        $written = Payment::query()->whereKey($payment->id)
            ->whereIn('status', [PaymentStatus::Failed->value, PaymentStatus::Cancelled->value])
            ->whereIn('note', [self::NOTE_UNASKED, self::NOTE_UNANSWERED])
            ->toBase()
            ->update(['note' => self::NOTE_LINK_CLOSED]) === 1;
        if ($written) {
            $payment->setAttribute('note', self::NOTE_LINK_CLOSED)->syncOriginalAttribute('note');
        }

        return $written;
    }

    /**
     * Pays an order support made by hand for its customer (Orders\Services\ManualOrders) at once, under `$reviewer`'s
     * name: from the customer's wallet (the caller asks whether it is switched on), by the outside row (money support took
     * outside the shop), or for a free one by the wallet row taking nothing — whatever the method's least and most amount
     * (PaymentMethods::within()), which hold a customer's own checkout, not support's deliberate order. Settled as the
     * wallet's checkout is (createForOrder()): the payment, its charge and the order's claim in one transaction — the
     * order's row locked first —, then the referrer's commission and the delivery. A wallet spent meanwhile fails the
     * payment with the gateway's words, the order left pending.
     *
     * @throws OrderNotPayableException the order is not open any more; nothing was written
     */
    public function payBySupport(Order $order, PaymentMethod $method, string $reviewer): Payment
    {
        $gateway = $this->gateways->forMethod($method);
        [$payment, $result] = $this->db->transaction(function () use ($order, $method, $gateway, $reviewer): array {
            // The order's row first, as a cancel takes it (dropping()): the payment's foreign key would only share it. Asked
            // under it: the same request sent again may have paid it a moment before.
            if (Order::query()->whereKey($order->id)->lockForUpdate()->value('status') !== OrderStatus::Pending) {
                throw new OrderNotPayableException($order);
            }
            $payment = $this->newPayment($order, $method);

            return [$payment, $this->settle($payment, $gateway, $reviewer, PaymentStatus::open())];
        }, Ledger::ATTEMPTS);
        if ($result->success) {
            $this->settled($payment);
        }

        return $payment->refresh();
    }

    /**
     * The payment of a month of «پرداخت به ازای مصرف» charges (a `usage` order, made fulfilled by Metering's rollup): the
     * wallet paid it already, line by line as each charge was taken, so it is written paid on the shop's wallet row as it
     * is — no gateway, no second debit, no claim of the order and no referral commission (a purchase paid from the wallet
     * earns none) —, at the moment the order was fulfilled. Inside the caller's transaction, in the order's shop; a shop
     * whose selling is suspended is no matter: the money was taken.
     */
    public function recordUsage(Order $order): Payment
    {
        if ($order->type !== OrderType::Usage || $order->status !== OrderStatus::Fulfilled) {
            throw new \InvalidArgumentException("Order #{$order->id} is no fulfilled month of usage.");
        }

        return Payment::query()->create([
            'order_id' => $order->id,
            'payment_method_id' => $this->methods->wallet()->id,
            'status' => PaymentStatus::Paid,
            'amount' => Money::normalize($order->amount),
            'paid_at' => $order->fulfilled_at ?? now(),
        ]);
    }

    /**
     * Accepts a card payment — its receipt, or money support saw some other way — by `$reviewer`, or by the review window
     * (null reviewer). With `$receiptOnly` it moves only from awaiting review, so a receipt rejected or cancelled at the
     * same moment is not approved after all. The review window's approval asks again, under a lock on the payment inside
     * this transaction, that nothing made it support's meanwhile (ReceiptsInReview::stillSelfApproving(), the one guard:
     * one blocked since is marked «by hand only» there) — support's own, a bank SMS's and Rikhtam's never do: a person or
     * the bank saw the money. Its order's row is locked before the payment's, as a cancel takes them (dropping()). True
     * when this call settled it; false when it was decided otherwise first, or left for support.
     *
     * @throws OrderNotPayableException the order was paid another way or cancelled in the same moment; nothing was written
     * @throws WalletFullException a top-up the customer's wallet has no room for; nothing was written
     */
    public function approve(Payment $payment, ?string $reviewer, bool $receiptOnly = false): bool
    {
        $from = $receiptOnly ? [PaymentStatus::AwaitingReview] : PaymentStatus::open();
        if (!in_array($payment->status, $from, true)) {
            return false;
        }

        try {
            $result = $this->db->transaction(function () use ($payment, $reviewer, $from): ?PaymentResult {
                // The order's row first, then the payment's, as a cancel or an expiry of the same order takes them.
                self::lockOrder($payment);
                // A top-up its wallet has no room for is refused here, not once it is paid.
                if ($payment->order->type === OrderType::WalletTopUp && !WalletService::hasRoom($payment->order->user, $payment->worth())) {
                    throw new WalletFullException();
                }

                return $reviewer === null && !$this->inReview->stillSelfApproving($payment)
                    ? null
                    : $this->settle($payment, $this->gateways->forPayment($payment), $reviewer, $from);
            }, Ledger::ATTEMPTS);
            if ($result === null) {
                $this->logger->info('Payment {id} was not approved by its review window: decided, made support\'s, or its customer blocked on its method since the window read it', ['id' => $payment->id]);

                return false;
            }
        } catch (PaymentSettledException) {
            $this->logger->info('Payment {id} was decided by another process while being approved', ['id' => $payment->id]);

            return false;
        } catch (OrderNotPayableException $e) {
            // The rollback took the payment's move back; the model must not go on believing it is paid.
            $payment->refresh();

            throw $e;
        }
        if ($result->success) {
            $this->settled($payment);
        }

        return $result->success;
    }

    /**
     * Whether the payment waits for its receipt: a pending card transfer whose order is open. Both the bot and the
     * website take a receipt by this rule; of two receipts at once, submit()'s compare-and-swap decides.
     */
    public function awaitsReceipt(Payment $payment): bool
    {
        return $payment->status === PaymentStatus::Pending
            && $this->gateways->isManual($payment->method)
            && $payment->order->status === OrderStatus::Pending;
    }

    /**
     * Refuse a receipt for `$payment` while its customer is on its method's block list (MethodAccess) — fake receipts are
     * the usual reason: they are sent to support. Asked before the receipt is looked at (the bot, the website), and again
     * as it is taken (submit()).
     *
     * @throws ReceiptBlockedException 422 on `status`
     */
    public function allowReceipt(Payment $payment): void
    {
        if ($this->access->blocksPayment($payment)) {
            throw new ReceiptBlockedException($payment);
        }
    }

    /**
     * Whether the payment's order was dropped unpaid in time (ExpireOrdersTask: the shop's «مهلت سفارش پرداخت‌نشده», or a
     * discount code's or a limited gift's hold): a receipt sent for it now is a late one, which support checks by hand
     * (RECEIPT_ORDER_EXPIRED).
     */
    public static function expiredUnpaid(Payment $payment): bool
    {
        $order = $payment->order;

        return $order->status === OrderStatus::Cancelled && in_array($order->notes, ExpireOrdersTask::EXPIRED, true);
    }

    /**
     * Takes a receipt sent in the bot: its Telegram file id, file name, caption, the message every verdict replies to, and
     * the picture's fingerprint (Receipts::ofTelegram()). True when this call took it (submit()).
     *
     * @throws ReceiptBlockedException 422 on `status`: its customer is on its method's block list; nothing taken
     */
    public function submitReceipt(Payment $payment, string $fileId, ?string $note, ?string $name, ?int $messageId, ?string $fingerprint = null): bool
    {
        return $this->submit($payment, ['receipt_file_id' => $fileId, 'receipt_message_id' => $messageId, 'receipt_digest' => $fingerprint], $note, $name);
    }

    /**
     * Takes a receipt uploaded from the website (`$path`: Receipts::keep()'s name; `$fingerprint`: Receipts::
     * fingerprint()). True when this call took it; otherwise the caller discards the picture.
     *
     * @throws ReceiptBlockedException 422 on `status`: its customer is on its method's block list; nothing taken
     */
    public function submitUpload(Payment $payment, string $path, ?string $note, ?string $name, ?string $fingerprint = null): bool
    {
        return $this->submit($payment, ['receipt_path' => $path, 'receipt_digest' => $fingerprint], $note, $name);
    }

    /**
     * Refuses a receipt (awaiting review → failed) with the reviewer's reason as its note. The order stays open for the
     * customer to pay again. True when this call decided it.
     */
    public function reject(Payment $payment, string $reviewer, ?string $note): bool
    {
        return $this->db->transaction(function () use ($payment, $reviewer, $note): bool {
            $rejected = Transitions::move($payment, 'status', [PaymentStatus::AwaitingReview], PaymentStatus::Failed, ['reviewer' => $reviewer, 'note' => $note]);
            if ($rejected) {
                $this->reports->receiptRejected($payment, $note);
            }

            return $rejected;
        });
    }

    /**
     * The payments screen's cancel: drops an unpaid payment and, with it, its open order and the order's other open
     * payments — unless another payment of the order may be the money, a receipt in review or a card transfer taken in
     * support's private chat (Payment::isWithSupport()): then this payment goes alone and the rest is left for support.
     * An online payment held after its order closed, nobody's word on it yet (OnlinePayments::awaitsDecision(): one support
     * cancelled before it was held among them), is support's word that they settled it with the customer: their name and
     * note go on it, off the held queue — nothing else moves.
     */
    public function cancel(Payment $payment, string $reviewer, ?string $note): CancelOutcome
    {
        if ($payment->status === PaymentStatus::Cancelled && OnlinePayments::awaitsDecision($payment)) {
            return $this->settledHeld($payment, $reviewer, $note) ? CancelOutcome::Alone : CancelOutcome::Lost;
        }

        return $this->dropping($payment, $reviewer, $note, sparingReceipts: true);
    }

    /**
     * The orders screen's cancel (OrderActions::cancel()): drops the payment, its order and every other open payment of
     * it, receipts in review included.
     */
    public function cancelWithOrder(Payment $payment, string $reviewer, ?string $note): CancelOutcome
    {
        return $this->dropping($payment, $reviewer, $note, sparingReceipts: false);
    }

    /**
     * Cancels, quietly, an order the customer walked away from — it and its payments untouched since `$idleSince` — with
     * its unpaid payments (ExpireOrdersTask; a service's previous owner at once, ServiceTransfers); never while one of its
     * payments may still settle (Payment::keepsOrder(): its money with support, money in at its gateway, an online page
     * the shop still asks its gateway about — open, closed within the owner's late hours, or still pending with its last
     * ask due) — each counted from where the shop's late asks start (Tasks\OnlinePaymentsTask::askedUntil(): its page's
     * end, or its gateway's verify window after it): settled, it pays this order. An order for a service that changed
     * hands can never be paid (Order::serviceChangedHands()): only its open page — and that window — keeps it, as
     * before; money that comes after goes to the wallet (settleOnline()) rather than to an order that cannot be delivered.
     * Under locks on the order and its payments, so a receipt arriving at the same moment either comes first or finds it
     * cancelled. A refused receipt's uploaded picture stays — what support refused, and maybe why they blocked its
     * customer — until ExpireOrdersTask prunes it. `$note` says why (an expired code hold, unpaid in time, the service
     * handed on). True when this call cancelled it.
     */
    public function expire(Order $order, \DateTimeInterface $idleSince, string $note = OrderService::NOTE_EXPIRED): bool
    {
        return $this->db->transaction(function () use ($order, $idleSince, $note): bool {
            $row = Order::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($row === null || $row->status !== OrderStatus::Pending || $row->updated_at > $idleSince) {
                return false;
            }
            [$late, $review] = $row->serviceChangedHands() ? [0, 0] : [$this->schedule->lateHours(), $this->schedule->reviewHours()];
            $payments = $row->payments()->with('method')->lockForUpdate()->get();
            $kept = $payments->contains(static fn(Payment $payment): bool => $payment->keepsOrder($late, $review)
                || ($payment->status->isOpen() && $payment->updated_at > $idleSince));
            if ($kept) {
                return false;
            }

            foreach ($payments as $payment) {
                // A refused receipt keeps its reason — the word its customer was told —; any other gets why it went.
                Transitions::move($payment, 'status', [PaymentStatus::Pending, PaymentStatus::Failed], PaymentStatus::Cancelled, ['note' => $payment->note ?? $note]);
            }

            return Transitions::move($order, 'status', [OrderStatus::Pending], OrderStatus::Cancelled, ['notes' => $note]);
        }, Ledger::ATTEMPTS);
    }

    /**
     * Gives a paid payment back, in one transaction, by what its order bought:
     * - a service, a renewal or an extra: the amount (less the cashback it earned and the wallet credit its gifts gave)
     *   goes to the customer's wallet. What it gave was taken back already (PaymentActions::refund(), RefundedOrders) — a
     *   purchase's service removed, a renewal's or an extra's term and traffic, a free service it came with —, its
     *   gift codes are switched off here (GiftRefunds), and in an agent's shop the traffic it drew goes back to the pool;
     * - an agent's traffic: the amount goes to their wallet and the traffic comes back out of their pool (refused once sold);
     * - a top-up: support returns the money outside the shop, so the top-up comes back out of the wallet (refused once spent),
     *   and so does the commission it earned the customer's referrer, out of the referrer's (refused once spent:
     *   ReferralService::takeBack()). Every other refund's money stays in the shop, and its commission stands.
     * Refused while the order's delivery is under way, and — given `$seen`, the state what it gave was taken back by — when
     * the order is no longer in that state (delivered since). True when this call refunded it.
     *
     * @throws RefundRefusedException what the order put in the shop is no longer there
     * @throws ValidationException 422 on `status`: the order's delivery is under way, or ended since it was seen
     */
    public function refund(Payment $payment, string $reviewer, ?string $note, ?OrderStatus $seen = null): bool
    {
        try {
            return $this->refundWithin($payment, $reviewer, $note, $seen);
        } catch (RefundRefusedException|ValidationException $e) {
            // The rollback took the moves back; the models must not go on believing them.
            $payment->refresh();
            $payment->order->refresh();

            throw $e;
        }
    }

    /**
     * What a refund of `$payment` puts in its customer's wallet: what it was worth, less the cashback its order earned
     * and the wallet credit its gifts gave, never below zero — nothing for a top-up, whose money support returns outside
     * the shop. The refund gives it, and the payments screen says it before (PaymentDirectory's `refund_amount`).
     *
     * @return numeric-string
     */
    public static function givesBack(Payment $payment, string $cashback, string $gifts): string
    {
        return $payment->order->type === OrderType::WalletTopUp
            ? Money::normalize(0)
            : Money::atLeastZero(Money::subtract(Money::subtract($payment->worth(), $cashback), $gifts));
    }

    private function refundWithin(Payment $payment, string $reviewer, ?string $note, ?OrderStatus $seen): bool
    {
        return $this->db->transaction(function () use ($payment, $reviewer, $note, $seen): bool {
            // The order first, under a lock, before anything else is read: a delivery claiming it now waits for this
            // transaction, then finds it refunded — and the plain reads below (the order, its cashback, the pool) see what
            // committed before the lock was had, not a snapshot an earlier read would have fixed (MySQL's repeatable read).
            $state = self::lockOrder($payment);
            $order = $payment->order;
            // Then its customer's row, before the order's status moves: the move only shares it, and two refunds of theirs at
            // once would each wait for the other to credit them.
            User::lockAll($order->user_id);
            if (!Transitions::move($payment, 'status', [PaymentStatus::Paid], PaymentStatus::Refunded, ['reviewer' => $reviewer, 'note' => $note])) {
                return false;
            }
            $delivered = $state === OrderStatus::Fulfilled;
            $refundable = in_array($state, [OrderStatus::Paid, OrderStatus::Failed, OrderStatus::Fulfilled], true) && ($seen === null || $state === $seen);
            if (!$refundable || !Transitions::move($order, 'status', [$state], OrderStatus::Refunded)) {
                throw ValidationException::on('status', self::DELIVERY_RUNNING);
            }
            // A top-up's money leaves the shop: the commission it earned the referrer goes back out with it. Any other
            // refund's stays in the shop, as the customer's wallet credit, and its commission stands.
            if (ReferralService::refundTakesBack($order)) {
                try {
                    $this->referrals->takeBack($payment);
                } catch (InsufficientBalanceException $e) {
                    throw RefundRefusedException::commissionSpent($e->balance);
                }
            }

            $customer = $order->user;
            if ($order->type === OrderType::WalletTopUp) {
                if ($delivered) {
                    try {
                        $this->wallet->debit($customer, $payment->worth(), WalletService::describeTopUpRefund($payment, $note), $customer->credit());
                    } catch (InsufficientBalanceException $e) {
                        throw RefundRefusedException::topUpSpent($e->balance);
                    }
                }

                return true;
            }

            if ($order->type === OrderType::Traffic && $delivered) {
                $bot = $customer->ownBot ?? throw new \LogicException("The agent of traffic order #{$order->id} has no bot.");
                if (!$this->pool->takeBack($order, $bot)) {
                    throw RefundRefusedException::trafficSold($bot->trafficBalance());
                }
            }
            // An agent's sale undone: the traffic it drew (a purchase, a renewal, extra traffic) goes back to the agent, once.
            // (Traffic an agent bought is the main shop's sale, taken back above.)
            if (!$order->shop()->isMain() && $order->type !== OrderType::Traffic) {
                $this->pool->giveBack($order, $order->shop(), refunded: true);
            }
            // The cashback the order earned and the wallet credit its gifts gave come back out of what the refund gives —
            // never more than it gives: together at most what was paid (Cashback::earn(), GiftGiving). A free order (a plan
            // at no price) was paid nothing, and nothing goes back. What it gives is what the payment was worth: a payment
            // in another currency never more than its sum there at its rate (Payment::worth()).
            $cashback = $this->cashback->takeBack($order);
            $gifts = $this->gifts->takeBack($order);
            $back = self::givesBack($payment, $cashback, $gifts);
            if (Money::isPositive($back)) {
                $this->wallet->credit($customer, $back, WalletService::describeRefund($payment, $note, lessCashback: Money::isPositive($cashback), lessGifts: Money::isPositive($gifts)));
            }

            return true;
        }, Ledger::ATTEMPTS);
    }

    /**
     * The order's open card payment with that method (touched, so its expiry restarts) or a new one, under a lock on the
     * order: two taps make one payment. A new one is shown a card picked for it among those its customer may be shown
     * (PaymentCards::pick(): their groups' first) — none while the shop takes card payments in support's private chat
     * (PaymentCards::toSupport()) —, and a top-up's (while the shop listens to its bank SMS, any order's) asks a few Toman
     * more at random (PaymentCards::amountFor()). An open one keeps what it was shown; one shown
     * no card gets a card once the shop shows cards again (as one made before cards does), at the sum it asks — or, when
     * another payment asks the same sum, a fresh one. Tried again on a deadlock (Core\Database\Ledger::ATTEMPTS) — the
     * cards and their groups locked as they are picked may cross a method's form or a group's delete locking them too —:
     * nothing in it but database work, every row read again inside it.
     *
     * @throws MethodUnavailableException no card of the method has room for the amount today
     */
    private function openPayment(Order $order, PaymentMethod $method): Payment
    {
        return $this->db->transaction(function () use ($order, $method): Payment {
            if (Order::query()->whereKey($order->id)->lockForUpdate()->value('status') !== OrderStatus::Pending) {
                throw new OrderNotPayableException($order);
            }

            $open = $order->payments()->where('payment_method_id', $method->id)->where('status', PaymentStatus::Pending->value)->first();
            $toSupport = $this->cards->toSupport();
            if ($open !== null && ($open->card_id !== null || $toSupport)) {
                $open->touch();

                return $open;
            }
            if ($toSupport) {
                return $this->newPayment($order, $method, null, $this->cards->amountFor($method, null, $order->type, $order->amount));
            }
            $card = $this->cards->pick($method, $order->type, $order->amount, $order->user) ?? throw MethodUnavailableException::noCard($method);
            if ($open !== null) {
                $sum = $this->cards->amountFor($method, $card, $order->type, $order->amount, keeping: $open);
                $open->forceFill(['card_id' => $card->id] + self::asking($open, $sum))->save();

                return $open;
            }

            return $this->newPayment($order, $method, $card, $this->cards->amountFor($method, $card, $order->type, $order->amount));
        }, Ledger::ATTEMPTS);
    }

    /**
     * A card payment's columns for asking `$sum`: its amount, and its invoice marked as sharing that sum (Payment::
     * sharesSum()) — or the mark taken off, the rest of its invoice kept.
     *
     * @return array{amount: string, invoice: array<string, mixed>|null}
     */
    private static function asking(?Payment $payment, CardSum $sum): array
    {
        $invoice = $payment->invoice ?? [];
        unset($invoice[Payment::SHARED_SUM]);
        if ($sum->shared) {
            $invoice[Payment::SHARED_SUM] = true;
        }

        return ['amount' => $sum->amount, 'invoice' => $invoice === [] ? null : $invoice];
    }

    /**
     * An online payment of the order (openOnline()), opened on the gateway unless it was already (OnlineInvoices::open()),
     * and its page. A gateway that would not open it fails the payment with the customer's word for it — unless another
     * tap opened it in the same moment —, the order left open: the checkout says it was refused.
     *
     * @return array{payment: Payment, initiation: PaymentInitiation}
     * @throws OrderNotPayableException the order is not open any more; nothing was written
     * @throws PaymentConfirmingException money in on a payment of it whose page cannot be shown again; nothing was written
     * @throws PaymentHeldException one of its payments is held for support; nothing was written
     */
    private function payOnline(Order $order, PaymentMethod $method, OnlineGateway $gateway): array
    {
        $payment = $this->openOnline($order, $method);
        if ($payment->link === null) {
            try {
                $this->invoices->open($payment, $gateway);
            } catch (GatewayUnavailableException $e) {
                $payment->refresh();
                if ($payment->link === null) {
                    Transitions::move($payment, 'status', [PaymentStatus::Pending], PaymentStatus::Failed, ['note' => $e->getMessage()]);

                    return ['payment' => $payment, 'initiation' => PaymentInitiation::instant()];
                }
            }
        }

        return ['payment' => $payment, 'initiation' => $gateway->initiate($payment)];
    }

    /**
     * The order's online payment with that method whose page takes money a while yet (LINK_SPARE_MINUTES) — or is being
     * opened right now —, touched; else a new one. Under a lock on the order: two taps make one payment (and its page one,
     * OnlineInvoices::open()). One whose page closes sooner stays as it is, for the gateway to say what came of it
     * (OnlinePayments), and the customer gets a new one; so does one its method would not show again — opened in the
     * gateway's test mode while the method is live now, or the other way round, or under another credential than the
     * method has now (GatewayRegistry::offersAgain()); one held for support is never shown again. One whose gateway's page
     * opens once (Contracts\SingleUsePage) and whose customer was led on to it (`led`, CallbackController::gatewayPage())
     * is closed (closeOnline(), NOTE_REPLACED) — still asked of its gateway, which settles money paid on it
     * (OnlinePayments, which asked it just now: paidBefore()) — and a new one opened. One never opened on its gateway
     * yet asks what its method asks now in its currency (inCurrency()), as a new one would. Before any of this: never a
     * new page beside a payment with money in at its gateway (withMoneyIn()).
     *
     * @throws OrderNotPayableException
     * @throws MethodUnavailableException a never-opened one's currency has no usable rate now
     * @throws PaymentConfirmingException money in on one whose page cannot be shown again
     * @throws PaymentHeldException one held for support since the checkout asked (Checkout::pay())
     */
    private function openOnline(Order $order, PaymentMethod $method): Payment
    {
        return $this->db->transaction(function () use ($order, $method): Payment {
            if (Order::query()->whereKey($order->id)->lockForUpdate()->value('status') !== OrderStatus::Pending) {
                throw new OrderNotPayableException($order);
            }
            self::refuseHeld($order);
            $moneyIn = $this->withMoneyIn($order, $method);
            if ($moneyIn !== null) {
                return $moneyIn;
            }

            $pending = static fn() => $order->payments()
                ->where('payment_method_id', $method->id)
                ->where('status', PaymentStatus::Pending->value)
                ->whereNull('invoice->held');
            // A page that opens once, its customer led on to it already: closed — so never shown again below.
            foreach ($pending()->whereNotNull('invoice->led')->get() as $used) {
                $this->closeOnline($used, self::NOTE_REPLACED);
            }
            $open = $pending()
                ->where(static fn(Builder $page) => $page
                    ->whereNull('link')
                    ->orWhere('link_expires_at', '>', now()->addMinutes(self::LINK_SPARE_MINUTES)))
                ->latest('id')
                ->with('method')
                ->get()
                ->first(fn(Payment $page): bool => $this->gateways->offersAgain($page));
            if ($open !== null) {
                // Never opened on its gateway yet (a tap at the same moment, or one whose process stopped short): it asks
                // what its method asks now, as a new one would — a page already opened keeps what it asked.
                if ($open->link === null) {
                    $open->forceFill($this->inCurrency($order, $method));
                }
                $open->touch();

                return $open;
            }

            return $this->newPayment($order, $method);
        });
    }

    /**
     * The order's payment with that method its gateway has money on, not settled yet (moneyIn()), to be shown again as it
     * is, however little time its page has left, or none — closed meanwhile, its money found late, too: a new page beside
     * it would have the customer pay twice. (One paid in part is paid the rest on that same page, where its gateway takes
     * it: OnlinePayments::takesRest().) Null for none.
     *
     * @throws PaymentConfirmingException its page cannot be shown again: it opens once and its customer was led on to it
     *                                    (`led`) — replaced already or not —, or its method would not (GatewayRegistry::
     *                                    offersAgain()), or it was made straight on a blockchain and its transfer found:
     *                                    the address is not shown to be sent to twice — but for a transfer of less,
     *                                    while the whole sum may still be sent (OnlinePayments::sendsWhole())
     */
    private function withMoneyIn(Order $order, PaymentMethod $method): ?Payment
    {
        $payments = $this->moneyIn($order, $method);
        $latest = $payments->first();
        if ($latest === null) {
            return null;
        }
        if ($this->gateways->namedByPayer($method->driver)) {
            // Shown again only while each of them waits for the whole sum anew: one on its way may be that.
            $coming = $payments->first(static fn(Payment $payment): bool => !OnlinePayments::sendsWhole($payment));

            return $coming === null ? $latest : throw PaymentConfirmingException::onNetwork($coming);
        }

        return $payments->first(fn(Payment $payment): bool => !isset($payment->invoice['led']) && $this->gateways->offersAgain($payment))
            ?? throw ($this->gateways->credentialMoved($latest) ? PaymentConfirmingException::moved($latest) : PaymentConfirmingException::atGateway($latest));
    }

    /**
     * Takes a receipt (pending → awaiting review) with where its picture is, its cleaned file name and the customer's
     * words. One compare-and-swap: a cancel or another receipt that came first wins. Reported in the same transaction,
     * tried again on a deadlock (Ledger::ATTEMPTS). Never one of a customer support put on the payment's method's block
     * list (MethodAccess): the payment stays for support to decide.
     *
     * @param array<string, mixed> $receipt
     * @throws ReceiptBlockedException 422 on `status`: nothing taken
     */
    private function submit(Payment $payment, array $receipt, ?string $note, ?string $name): bool
    {
        $this->allowReceipt($payment);
        $note = trim((string) $note);

        return $this->db->transaction(function () use ($payment, $receipt, $note, $name): bool {
            $submitted = Transitions::move($payment, 'status', [PaymentStatus::Pending], PaymentStatus::AwaitingReview, $receipt + [
                'receipt_name' => CustomerPictures::cleanName($name),
                'receipt_note' => $note !== '' ? mb_substr($note, 0, self::RECEIPT_NOTE_MAX) : null,
                'receipt_at' => now(),
            ]);
            if ($submitted) {
                $this->reports->receiptSubmitted($payment);
            }

            return $submitted;
        }, Ledger::ATTEMPTS);
    }

    /**
     * Drops the payment and, unless `$sparingReceipts` finds another payment of the order whose money may be with support
     * (Payment::isWithSupport()), its order and other open payments. The order's row is locked first, then its payments —
     * as expire(), settleOnline(), approve(), refundWithin() and the wallet's payments (createForOrder(), payBySupport())
     * take them —, so a settlement or an expiry of the same order at the same moment waits rather than deadlocks. Tried
     * again on a deadlock, as expire() is: the lock on the payments, which may be none, is one on a gap (Core\Database\Ledger::ATTEMPTS).
     */
    private function dropping(Payment $payment, string $reviewer, ?string $note, bool $sparingReceipts): CancelOutcome
    {
        return $this->db->transaction(function () use ($payment, $reviewer, $note, $sparingReceipts): CancelOutcome {
            Order::query()->whereKey($payment->order_id)->lockForUpdate()->value('id');
            if (!$this->drop($payment, $reviewer, $note)) {
                return CancelOutcome::Lost;
            }
            // Locked as they are read: a receipt sent for one of them in the same moment came first, or finds it cancelled.
            $open = array_map(static fn(PaymentStatus $status): string => $status->value, PaymentStatus::open());
            $others = $payment->order->payments()->whereKeyNot($payment->id)->whereIn('status', $open)->with('method')->lockForUpdate()->get();
            if ($sparingReceipts && $others->contains(static fn(Payment $other): bool => $other->isWithSupport())) {
                return CancelOutcome::Alone;
            }
            if (!$this->orders->cancel($payment->order, $note ?? OrderService::NOTE_CANCELLED_BY_SUPPORT)) {
                return CancelOutcome::Alone;
            }
            foreach ($others as $other) {
                $this->drop($other, $reviewer, $note);
            }

            return CancelOutcome::WithOrder;
        }, Ledger::ATTEMPTS);
    }

    /**
     * Support's word on an online payment held after its order closed (cancel()): their name, and their note — the hold's
     * own kept when they leave none —, written while nobody's word is on it yet. True when this call wrote it.
     */
    private function settledHeld(Payment $payment, string $reviewer, ?string $note): bool
    {
        $anew = 'invoice->' . OnlinePayments::HELD_ANEW;
        $values = ['reviewer' => $reviewer, 'note' => $note ?? $payment->note, $anew => null, 'updated_at' => $payment->freshTimestamp()];
        $written = Payment::query()->whereKey($payment->id)
            ->where('status', PaymentStatus::Cancelled->value)
            ->where(static fn(Builder $undecided) => $undecided->whereNull('reviewer')->orWhereNotNull($anew))
            ->whereNotNull('invoice->held')
            ->toBase()
            ->update($values) === 1;
        $payment->refresh();

        return $written;
    }

    /** Drops an open payment with support's note (reported when it had a receipt). True when this call dropped it. */
    private function drop(Payment $payment, string $reviewer, ?string $note): bool
    {
        $dropped = Transitions::move($payment, 'status', PaymentStatus::open(), PaymentStatus::Cancelled, ['reviewer' => $reviewer, 'note' => $note]);
        if ($dropped) {
            $this->reports->receiptCancelled($payment, $note);
        }

        return $dropped;
    }

    /**
     * A pending payment of the order: shown `$card` (a card transfer's), asking `$sum` — the order's own amount by
     * default, in Toman whatever the method — and, a method asked in another currency, what it asks in it (PaymentMethods::
     * asks(): the order's exact price in it, or its Toman converted at the rate kept beside it).
     *
     * @throws MethodUnavailableException the method's currency has no usable rate now; nothing was written
     */
    private function newPayment(Order $order, PaymentMethod $method, ?PaymentCard $card = null, ?CardSum $sum = null): Payment
    {
        return Payment::query()->create([
            'order_id' => $order->id,
            'payment_method_id' => $method->id,
            'card_id' => $card?->id,
            'status' => PaymentStatus::Pending,
        ] + self::asking(null, $sum ?? new CardSum($order->amount)) + $this->inCurrency($order, $method));
    }

    /**
     * A payment's columns for what `$method` asks for `$order` in its gateway's currency now (PaymentMethods::asks()):
     * the currency, the sum in it, the rate beside it and what it is worth of the order's Toman — nulls for a method
     * asked in Toman.
     *
     * @return array{currency: Currency|null, currency_amount: string|null, currency_rate: string|null, worth: string|null}
     * @throws MethodUnavailableException the method's currency has no usable rate now
     */
    private function inCurrency(Order $order, PaymentMethod $method): array
    {
        try {
            $asked = $this->methods->asks($method, $order);
        } catch (CurrencyUnavailableException $e) {
            $this->logger->info('Payment method {method} was refused for order {order}: {reason}', ['method' => $method->id, 'order' => $order->id, 'reason' => $e->state->reason]);

            throw MethodUnavailableException::currency($method, $e->state->currency);
        }

        return $asked?->columns($order->amount) ?? ['currency' => null, 'currency_amount' => null, 'currency_rate' => null, 'worth' => null];
    }

    /**
     * Inside the caller's transaction: the gateway's part (the wallet's debit), the payment's move (to paid, or failed
     * with the gateway's reason), and once paid, the order's claim, the cancelling of its other open payments without a
     * receipt in review, and the receipt's report. Losing either compare-and-swap throws, rolling it all back.
     *
     * @param list<PaymentStatus> $from
     * @throws PaymentSettledException the payment was decided otherwise first
     * @throws OrderNotPayableException the order is not pending any more
     */
    private function settle(Payment $payment, GatewayInterface $gateway, ?string $reviewer, array $from): PaymentResult
    {
        $result = $gateway->settle($payment);
        if (!($result->success ? $this->markPaid($payment, $result, $reviewer, $from) : $this->markFailed($payment, $result, $reviewer))) {
            throw new PaymentSettledException($payment);
        }
        if (!$result->success) {
            return $result;
        }
        if (!$this->orders->markPaid($payment->order)) {
            throw new OrderNotPayableException($payment->order);
        }
        // Found plainly, then each locked by its id and read as it is now: a payment refused meanwhile keeps the reason its
        // customer was told, never this word. A locking search takes its neighbours too — another settlement's payment,
        // which waits for the customer's row this one holds.
        foreach ($payment->order->payments()->whereKeyNot($payment->id)->oldest('id')->pluck('id') as $id) {
            $left = Payment::query()->whereKey($id)->lockForUpdate()->first();
            if ($left !== null && in_array($left->status, [PaymentStatus::Pending, PaymentStatus::Failed], true)) {
                Transitions::move($left, 'status', [PaymentStatus::Pending, PaymentStatus::Failed], PaymentStatus::Cancelled, ['note' => $left->note ?? self::NOTE_PAID_OTHERWISE]);
            }
        }
        $this->reports->receiptApproved($payment);

        return $result;
    }

    /**
     * Inside the caller's transaction, before anything else it reads: locks the payment's order, whose customer is then
     * whoever it belongs to now (Order::belongsNow()) — the payment may have been read, with them, before their account was
     * merged into another. The order's status as it is now; null for none.
     */
    private static function lockOrder(Payment $payment): ?OrderStatus
    {
        $status = Order::query()->whereKey($payment->order_id)->lockForUpdate()->value('status');
        $payment->order->belongsNow();

        return $status;
    }

    /**
     * After the settlement's commit: the delivery, with what the payment earns the customer's referrer (OrderService::
     * deliver()).
     */
    private function settled(Payment $payment): void
    {
        $this->logger->info('Payment {id} settled via {gateway} ({reference})', ['id' => $payment->id, 'gateway' => $payment->method->driver, 'reference' => $payment->reference]);
        $this->orders->deliver($payment->order);
    }

    /**
     * The gateway said yes: one of `$from` → paid, with who decided; an earlier verdict's note is cleared.
     *
     * @param list<PaymentStatus> $from
     */
    private function markPaid(Payment $payment, PaymentResult $result, ?string $reviewer, array $from): bool
    {
        return Transitions::move($payment, 'status', $from, PaymentStatus::Paid, [
            'reference' => $result->reference,
            'reviewer' => $reviewer,
            'note' => null,
            'paid_at' => now(),
        ]);
    }

    /** The gateway said no (e.g. the wallet was spent meanwhile): the payment fails with its reason. */
    private function markFailed(Payment $payment, PaymentResult $result, ?string $reviewer): bool
    {
        return Transitions::move($payment, 'status', [PaymentStatus::Pending, PaymentStatus::AwaitingReview], PaymentStatus::Failed, [
            'reviewer' => $reviewer,
            'note' => $result->message,
        ]);
    }
}
