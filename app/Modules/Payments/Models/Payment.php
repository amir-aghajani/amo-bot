<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Drivers\Manual\ManualGateway;
use App\Modules\Payments\Drivers\Outside\OutsideGateway;
use App\Modules\Payments\Drivers\Wallet\WalletGateway;
use App\Modules\Payments\DTO\MethodAmount;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Rates\Enums\Currency;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Support\Carbon;

/**
 * One attempt to pay an order with a payment method. A card transfer's receipt is a Telegram file sent in the bot or a
 * picture uploaded from the website (`receipt_*`); `note` is the word on its latest verdict.
 *
 * @property int $id
 * @property int $order_id
 * @property int $payment_method_id
 * @property int|null $card_id The card a card transfer was shown (PaymentCard) — the same one every time it is shown; null for one taken in support's private chat (TO_SUPPORT)
 * @property PaymentStatus $status
 * @property string $amount Toman: the order's — a card transfer's may ask a few more —, whatever currency its gateway was asked in
 * @property Currency|null $currency The currency its gateway was asked in when not Toman (NOWPayments' dollars); null for Toman
 * @property string|null $currency_amount What it was asked in that currency (decimal text at its scale): the order's exact price in it, or its Toman at `currency_rate`
 * @property string|null $worth What it was worth in Toman when asked in another currency (worth()); null for Toman
 * @property string|null $currency_rate The Toman per unit, without the owner's markup, it was converted at — or the order's exact price in it was worth at (worth()); null for Toman
 * @property string|null $reference The gateway's id of it: an online gateway's invoice, once opened; what settled it
 * @property string|null $link An online gateway's page the customer pays it on (GatewayKind::Online), once opened
 * @property Carbon|null $link_expires_at Until when that page takes money: set with `link` — the gateway's end, or the time the shop keeps its page when the gateway gives none (Services\OnlineInvoices)
 * @property array<string, mixed>|null $invoice The online gateway's own details of its invoice, as its open() keeps them (each driver's class comment names its own; the shop reads `page`, `sandbox` or `test`, `ask_until` and `credential_print` of them), and the shop's marks: `heard`, `heard_dropped`, `held`, `held_transfers`, `money_in`, `money_short`, `credential_moved`, `closed_unpaid`, `named_until`, `named_answered`, `held_anew`, `told_besides`, `told_small` (Services\OnlinePayments), `led` (Contracts\SingleUsePage), `to_wallet`, `not_renewed`, and a card payment's `shared_sum`, `by_hand`, `deposit_held`
 * @property Carbon|null $checked_at When the shop last asked the online gateway about it — or looked, and had nothing to ask it with (Services\OnlinePayments)
 * @property string|null $receipt_file_id The receipt's Telegram file id — Telegram keeps the picture (Services\Receipts)
 * @property string|null $receipt_path The receipt uploaded from the website: its name in the uploads folder (Services\Receipts)
 * @property string|null $receipt_digest The receipt picture's fingerprint (Services\Receipts::fingerprint()): the same one on two payments is one picture sent for both (samePictures()); null for none, or a receipt from before it was kept
 * @property string|null $receipt_name Its file name, when the picture was sent as a file
 * @property string|null $receipt_note What the customer wrote under it
 * @property int|null $receipt_message_id The customer's message that carried it: every word about a verdict replies to it
 * @property Carbon|null $receipt_at When the customer sent the receipt
 * @property string|null $note The word on its latest verdict: the reason of a rejection, a cancellation's or a refund's note, the gateway's refusal
 * @property Carbon|null $paid_at
 * @property string|null $reviewer Who decided it last: the panel login, or a bot admin's @username / tg:<id>; null when nobody did by hand (an instant gateway, the review window)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 * @property-read PaymentMethod $method
 * @property-read PaymentCard|null $card
 */
class Payment extends Model
{
    use BelongsToBot;

    /**
     * Where a card transfer shown no card went, in the panels and the report group: the shop took it in support's private
     * chat, where support gave the customer a card (Services\PaymentCards::toSupport()).
     */
    public const TO_SUPPORT = 'کارت در پیوی پشتیبانی داده شد';

    /** The mark (`invoice`) of a card payment that shares its sum with another (sharesSum()). */
    public const SHARED_SUM = 'shared_sum';

    /** The mark (`invoice`) of a receipt only support approves (byHandOnly()). */
    public const BY_HAND = 'by_hand';

    /**
     * The mark (`invoice`) of a card payment a bank deposit of its sum was held for, its customer on the method's block
     * list (Deposits\Services\Deposits): the deposit's id. Support decides it (isWithSupport()).
     */
    public const DEPOSIT_HELD = 'deposit_held';

    protected $table = 'payments';

    protected $fillable = [
        'order_id',
        'payment_method_id',
        'card_id',
        'status',
        'amount',
        'currency',
        'currency_amount',
        'currency_rate',
        'worth',
        'reference',
        'link',
        'link_expires_at',
        'invoice',
        'checked_at',
        'receipt_file_id',
        'receipt_path',
        'receipt_digest',
        'receipt_name',
        'receipt_note',
        'receipt_message_id',
        'receipt_at',
        'note',
        'paid_at',
        'reviewer',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'status' => PaymentStatus::class,
        'amount' => 'decimal:2',
        'currency' => Currency::class,
        'worth' => 'decimal:2',
        'receipt_message_id' => 'integer',
        'receipt_at' => 'datetime',
        'paid_at' => 'datetime',
        'link_expires_at' => 'datetime',
        'invoice' => 'array',
        'checked_at' => 'datetime',
    ];

    /**
     * What a payment brought in, as SQL in `$grammar`'s words: what it was worth (`worth`: one asked in another currency)
     * or its amount (worth()) — what the shop's takings add up (the dashboard's revenue, the payments screen's total, the
     * daily report). `$table`: the payments' table as a query joining others names it (its prefix added).
     */
    public static function takings(Grammar $grammar, ?string $table = null): string
    {
        $column = static fn(string $name): string => $grammar->wrap($table !== null ? "{$table}.{$name}" : $name);

        return "COALESCE({$column('worth')}, {$column('amount')})";
    }

    /**
     * Money that came in and stayed: the shop's takings (the dashboard's revenue, referral commissions). Paid payments not
     * made from the wallet, and refunded ones too — a refund goes to the customer's wallet and stays in the shop — except
     * a top-up's, whose money went back to the customer. A wallet payment spends money counted when it was charged.
     *
     * The non-wallet method ids are passed as a list (a subquery would make the database read every payment of each
     * method), and the order's type is looked up only for refunded rows.
     *
     * @return Builder<static>
     */
    public static function moneyIn(): Builder
    {
        // The type of the order a payment paid: a subquery a refunded row is checked with on its own (an EXISTS here,
        // the database turns into a list of every order's id first).
        $type = Order::query()->withoutGlobalScope(CurrentBot::SCOPE)->select('type')->whereColumn('orders.id', 'payments.order_id')->toBase();

        return static::query()
            ->whereIn('status', [PaymentStatus::Paid->value, PaymentStatus::Refunded->value])
            ->whereIn('payment_method_id', PaymentMethod::query()->where('driver', '!=', WalletGateway::key())->pluck('id')->all())
            ->where(static fn(Builder $query) => $query
                ->where('status', PaymentStatus::Paid->value)
                ->orWhere(new Expression('(' . $type->toSql() . ')'), '!=', OrderType::WalletTopUp->value));
    }

    /**
     * Payments whose money may be with support (isWithSupport()), as a condition on `$payments`.
     *
     * @param Builder<self> $payments
     * @return Builder<self>
     */
    public static function whereWithSupport(Builder $payments): Builder
    {
        $waiting = [PaymentStatus::Pending->value, PaymentStatus::Failed->value];

        return $payments->where(static fn(Builder $query) => $query
            ->where('status', PaymentStatus::AwaitingReview->value)
            ->orWhere(static fn(Builder $chat) => $chat
                ->where('status', PaymentStatus::Pending->value)
                ->whereNull('card_id')
                ->whereRelation('method', 'driver', ManualGateway::key()))
            // Held for support and still waiting (Services\OnlinePayments::awaitsSupport()).
            ->orWhere(static fn(Builder $held) => $held->whereIn('status', $waiting)->whereNotNull('invoice->held'))
            ->orWhere(static fn(Builder $deposit) => $deposit->whereIn('status', $waiting)->whereNotNull('invoice->' . self::DEPOSIT_HELD)));
    }

    /**
     * Online payments held for support that support has not decided yet (Services\OnlinePayments::awaitsDecision()), as a
     * condition on `$payments`: the queue the dashboard counts and the payments screen's `held` tab lists. The methods with
     * no page of a gateway's are named out first: their unpaid and expired payments, most of a shop's, are then passed over
     * in the index, not read for their invoice.
     *
     * @param Builder<self> $payments
     * @return Builder<self>
     */
    public static function whereHeld(Builder $payments): Builder
    {
        $offline = PaymentMethod::query()->whereIn('driver', [ManualGateway::key(), WalletGateway::key(), OutsideGateway::key()])->pluck('id')->all();

        return $payments->whereNotIn('payment_method_id', $offline)->whereNotNull('invoice->held')->where(static fn(Builder $query) => $query
            ->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::Failed->value])
            // Its page column first: an expired card payment (most cancelled ones) is passed over before its invoice is read.
            ->orWhere(static fn(Builder $closed) => $closed->where('status', PaymentStatus::Cancelled->value)->whereNotNull('link')
                ->where(static fn(Builder $undecided) => $undecided->whereNull('reviewer')->orWhereNotNull('invoice->' . OnlinePayments::HELD_ANEW))));
    }

    /**
     * Payments that keep their order from the idle checkout's expiry (keepsOrder()), as a condition on `$payments` — its
     * SQL twin, asked with the same hours.
     *
     * @param Builder<self> $payments
     * @return Builder<self>
     */
    public static function whereKeepsOrder(Builder $payments, int $lateHours, int $reviewHours): Builder
    {
        $now = now();
        $waiting = [PaymentStatus::Pending->value, PaymentStatus::Failed->value];
        // Its page's end, or its gateway's ASK_UNTIL when later (OnlinePaymentsTask::askedUntil()), after a moment: a Unix
        // time bound as an int, as the task binds it.
        $until = 'invoice->' . OnlinePaymentsTask::ASK_UNTIL;
        $endsAfter = static fn(\DateTimeInterface $moment): \Closure => static fn(Builder $ends) => $ends
            ->where('link_expires_at', '>', $moment)
            ->orWhere($until, '>', $moment->getTimestamp());

        return $payments->where(static fn(Builder $query) => $query
            ->where(static fn(Builder $support) => self::whereWithSupport($support))
            ->orWhere(static fn(Builder $online) => $online->whereIn('status', $waiting)->where(static fn(Builder $settles) => $settles
                ->whereNotNull('invoice->money_in')
                ->orWhere(static fn(Builder $page) => $page->whereNotNull('link')->where(static fn(Builder $asked) => $asked
                    ->where($endsAfter($now->copy()->subHours($lateHours)))
                    ->orWhere(static fn(Builder $due) => $due
                        ->where('status', PaymentStatus::Pending->value)
                        ->where($endsAfter($now->copy()->subHours($reviewHours)))))))));
    }

    /**
     * Receipts their method's review window may accept on its own (selfApproving()), as a condition on `$payments` (no alias).
     *
     * @param Builder<self> $payments
     * @return Builder<self>
     */
    public static function whereSelfApproving(Builder $payments): Builder
    {
        return $payments->whereNull('invoice->' . self::BY_HAND)
            ->where(static fn(Builder $query) => $query
                ->whereNotNull('receipt_file_id')
                ->orWhereHas('order.user', static fn(Builder $user) => $user->whereNotNull('telegram_id')))
            ->whereNotExists(static fn(QueryBuilder $same) => $same
                ->from('payments as same_picture')
                ->whereColumn('same_picture.bot_id', 'payments.bot_id')
                ->whereColumn('same_picture.receipt_digest', 'payments.receipt_digest')
                ->whereColumn('same_picture.id', '!=', 'payments.id'));
    }

    /**
     * The other payment of the shop the picture of each of `$payments`' receipts was sent for too, by the payment's id: a
     * paid one first — its transfer is spent —, else the first it was sent for. Not in it: a payment whose picture is its
     * own alone.
     *
     * @param iterable<self> $payments
     * @return array<int, int>
     */
    public static function samePictures(iterable $payments): array
    {
        $digests = [];
        foreach ($payments as $payment) {
            if ($payment->receipt_digest !== null) {
                $digests[$payment->id] = $payment->receipt_digest;
            }
        }
        if ($digests === []) {
            return [];
        }
        $sent = [];
        foreach (self::query()->whereIn('receipt_digest', array_values(array_unique($digests)))->orderBy('id')->toBase()->get(['id', 'receipt_digest', 'status']) as $row) {
            $sent[$row->receipt_digest][$row->status === PaymentStatus::Paid->value ? 'paid' : 'other'][] = (int) $row->id;
        }

        $same = [];
        foreach ($digests as $id => $digest) {
            $with = $sent[$digest] ?? [];
            $others = array_diff([...$with['paid'] ?? [], ...$with['other'] ?? []], [$id]);
            if ($others !== []) {
                $same[$id] = reset($others);
            }
        }

        return $same;
    }

    /** The other payment this one's receipt picture was sent for too (samePictures()); null for none. */
    public function samePicture(): ?int
    {
        return self::samePictures([$this])[$this->id] ?? null;
    }

    public function isPaid(): bool
    {
        return $this->status === PaymentStatus::Paid;
    }

    /**
     * Whether its method's review window may accept its receipt on its own (AutoApproveReceiptsTask): one sent in the bot,
     * or uploaded by a customer whose account is a Telegram account — the mini app's always is, the website's when they
     * signed in with Telegram. Never one only an email or a phone number vouches for: that account may be a minute old;
     * nor one support is to approve by hand (byHandOnly()), nor one whose picture was sent for another payment too
     * (samePicture()): one transfer pays once. Reads its order's customer.
     */
    public function selfApproving(): bool
    {
        return !$this->byHandOnly()
            && ($this->receipt_file_id !== null || $this->order->user->telegram_id !== null)
            && $this->samePicture() === null;
    }

    /**
     * A receipt only support approves: in review while its customer was on its method's block list (Services\
     * ReceiptsInReview::byHand()) — nothing approves it by itself any more, the block lifted since or not.
     */
    public function byHandOnly(): bool
    {
        return ($this->invoice[self::BY_HAND] ?? false) === true;
    }

    /**
     * Whether its money may be with support: a receipt waiting for review; a card transfer the shop took in support's
     * private chat — shown no card (Services\PaymentCards::toSupport()), still pending — whose receipt went there, whether
     * or not the shop still sends card payments there; an online payment held for support and still waiting
     * (Services\OnlinePayments::awaitsSupport()); or a card payment, still waiting, a bank deposit of its sum was held
     * for (DEPOSIT_HELD). Support decides it: its order never expires (keepsOrder()). Reads its method.
     */
    public function isWithSupport(): bool
    {
        return $this->status === PaymentStatus::AwaitingReview
            || ($this->status === PaymentStatus::Pending && $this->card_id === null && $this->method->driver === ManualGateway::key())
            || OnlinePayments::awaitsSupport($this)
            || (in_array($this->status, [PaymentStatus::Pending, PaymentStatus::Failed], true) && isset($this->invoice[self::DEPOSIT_HELD]));
    }

    /** An online gateway's payment, unpaid, whose page still takes money: the customer may be paying it right now. */
    public function hasOpenPage(): bool
    {
        return $this->status === PaymentStatus::Pending && $this->link !== null && $this->link_expires_at->isFuture();
    }

    /**
     * Whether it may still settle, so it keeps its order from the idle checkout's expiry (Services\PaymentService::
     * expire(), Orders\Models\Order::expirable(), Services\PayDeadline; whereKeepsOrder() its SQL twin): its money may be
     * with support (isWithSupport()); or, still pending or failed, its gateway holds money of it not settled yet
     * (Services\OnlinePayments::hasMoneyIn()), or the shop still asks its gateway about its page (Tasks\
     * OnlinePaymentsTask) — open, or closed within the last `$lateHours` («پرسیدن پس از بسته شدن صفحه»), or still
     * pending: the task closes each at its first ask after the late hours, so one still pending has that last ask due —
     * kept no longer than `$reviewHours` after its page closed (one no task asks about, its gateway gone). Its page closes
     * for this where the task's late pace starts: at its gateway's ASK_UNTIL when that is later (OnlinePaymentsTask::
     * askedUntil()), so no order expires while its gateway may still verify a payment made on its page.
     */
    public function keepsOrder(int $lateHours, int $reviewHours): bool
    {
        if ($this->isWithSupport()) {
            return true;
        }
        if (!in_array($this->status, [PaymentStatus::Pending, PaymentStatus::Failed], true)) {
            return false;
        }
        if (OnlinePayments::hasMoneyIn($this)) {
            return true;
        }
        $closes = $this->link === null ? null : OnlinePaymentsTask::askedUntil($this);
        if ($closes === null) {
            return false;
        }

        return $closes->gt(now()->subHours($lateHours))
            || ($this->status === PaymentStatus::Pending && $closes->gt(now()->subHours($reviewHours)));
    }

    /** Paid from the customer's wallet: money spent, not money that came in. */
    public function isFromWallet(): bool
    {
        return $this->method->isWallet();
    }

    /** Accepted by the review window's timer (AutoApproveReceiptsTask): a paid receipt with no reviewer's name on it. */
    public function wasAutoApproved(): bool
    {
        return $this->isPaid() && $this->receipt_at !== null && $this->reviewer === null;
    }

    /**
     * A card payment asking a sum another payment may still be paid at — none of its own was left while the shop listens
     * to its bank SMS (Services\PaymentCards::amountFor()) —: an SMS of that sum may be the other's, so none approves it by
     * itself (Deposits\Services\Deposits), and its customer sends the receipt.
     */
    public function sharesSum(): bool
    {
        return ($this->invoice[self::SHARED_SUM] ?? false) === true;
    }

    /**
     * What it brought in, Toman: its amount — or, asked in another currency, never more than what it was asked in it at
     * the rate kept beside (`currency_amount` × `currency_rate`, rounded down to whole Toman): an order's exact dollar
     * price paid in dollars is worth those dollars, whatever Toman the order came to. What money it gives back counts —
     * a late payment or a renewal not delivered credited to the wallet, a refund, a top-up's credit — and what it earns
     * (cashback, a referrer's commission), and the shop's takings (COALESCE(`worth`, `amount`)). Kept in `worth` as the
     * currency is asked (null for Toman); one asked in a currency before that column, worked out the same way
     * (DTO\MethodAmount::worthAt()); one kept without a rate, its amount.
     *
     * @return numeric-string
     */
    public function worth(): string
    {
        $amount = Money::normalize($this->amount);
        $kept = $this->getAttribute('worth');
        if (is_string($kept) && Money::isDecimal($kept)) {
            return Money::compare($kept, $amount) < 0 ? Money::normalize($kept) : $amount;
        }
        $asked = $this->currency_amount;
        $rate = $this->currency_rate;
        if ($this->currency === null || $this->currency->isBase() || $asked === null || $rate === null
            || !Money::isDecimal($asked) || !Money::isDecimal($rate)) {
            return $amount;
        }

        return MethodAmount::worthAt($amount, $asked, $rate);
    }

    /**
     * Paid on its online gateway after its order had closed: its money went to the customer's wallet, and it paid nothing
     * of the order (Services\PaymentService::settleOnline() marks its invoice `to_wallet`).
     */
    public function wentToWallet(): bool
    {
        return $this->isPaid() && ($this->invoice['to_wallet'] ?? false) === true;
    }

    /**
     * Gone to the wallet as a renewal not delivered: another renewal of its service came after its checkout, which its
     * customer was not shown (Orders\Services\OrderService::notRenewed() marks its invoice `not_renewed` too).
     */
    public function notRenewed(): bool
    {
        return $this->wentToWallet() && ($this->invoice['not_renewed'] ?? false) === true;
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function method(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }

    /** @return BelongsTo<PaymentCard, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(PaymentCard::class, 'card_id');
    }
}
