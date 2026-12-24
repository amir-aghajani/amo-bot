<?php

declare(strict_types=1);

namespace App\Modules\Orders\Models;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Discounts\Enums\DiscountSource;
use App\Modules\Orders\Enums\ManualPayment;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Traffic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Support\Carbon;

/**
 * What a customer buys. It is paid by one of its Payment attempts and then delivered (Services\OrderService): a service
 * made, renewed or given extra traffic, time or devices, the wallet credited, or an agent's traffic added. Its price
 * and the discounts taken are kept on it (Services\Pricing, DTO\Quote).
 *
 * @property int $id
 * @property int $user_id
 * @property OrderType $type
 * @property OrderStatus $status
 * @property int|null $plan_id
 * @property int|null $server_id The server the customer chose (purchase orders); a renewal's is its service's
 * @property int|null $subscription_id
 * @property int|null $traffic_bytes The traffic an order brings: an agent's (traffic orders), a service's extra (extra traffic)
 * @property int|null $days The days an extra time order brings its service, or a built service's term
 * @property int|null $devices The devices an extra devices order adds to its service, or a built service's limit
 * @property string|null $client_name The client name a purchase's buyer asked for (typed, or drawn at random); null for the shop's pattern
 * @property RenewalMethod|null $renewal_method How a renewal adds its package; null for any other order
 * @property list<int>|null $replaces_seen The renewals ahead a renewal's checkout showed its customer as replaced
 *                                         (Subscriptions\DTO\RenewalReplaces): its delivery replaces those alone, and
 *                                         lands in the wallet when another one is ahead; null for none shown
 * @property array<string, mixed>|null $sending The change a renewal, an extra or its refund's take-back is about to send
 *                                              to the panel (Subscriptions\Services\ProvisioningService::sendKept()):
 *                                              tried again after the panel took it, it is recorded as kept; null once
 *                                              recorded. On a package panel the mark of a purchase sent (bought()).
 *                                              A purchase's: the `client` about to be made for it (KeptClients)
 * @property int|null $given_hours The hours a renewal added to its service's term, as delivered — a reset's, what it
 *                                 gave beyond what it replaced, less than nothing when it replaced more (its refund
 *                                 takes them back, or gives them back) —, with the hours of earlier orders handed on to
 *                                 it; extra days that started a new term keep theirs here too
 * @property int|null $given_bytes The traffic a renewal added to its service, as delivered — a reset's, beyond what was
 *                                 left, less than nothing when more was left (its refund takes it back, or gives it
 *                                 back) —, with the traffic of earlier orders handed on to it
 * @property bool $gave_plan The renewal gave its service its plan — one without (added by its link) —, which its refund takes back
 * @property int|null $plan_was The plan a renewal onto another plan replaced, which its refund puts back; null when it
 *                              changed none
 * @property bool $gave_term The renewal gave a term to a service that never ended: refunded, it never ends again
 * @property bool $gave_quota The renewal gave a quota to an unlimited service: refunded, it is unlimited again
 * @property int|null $term_was The term, in hours, a renewal onto a package without one replaced (null: it ended none):
 *                              refunded, the service has it again, with its deadline (`expires_was`)
 * @property Carbon|null $expires_was That term's deadline; null while it waited for the first connection
 * @property int|null $quota_was The traffic left a renewal onto an unlimited package replaced (null: it ended no quota):
 *                               refunded, the service has that much left again
 * @property bool $reset_term The renewal started its service's term afresh (nothing of the time left carried, or a
 *                            term ended), or extra days started a new one for a service whose time ran out: an earlier
 *                            order's refund takes none of it, and hands its hours on to this one's
 * @property bool $reset_traffic The renewal counted its service's traffic afresh (nothing of what was left carried): the same
 *                               for an earlier order's traffic
 * @property bool $reset_ip_limit The renewal put its service's device limit back to its package's at once: an earlier order's
 *                                devices went with it, handed on as gone from `ip_limit_was`
 * @property int|null $given_ip_limit The device limit a renewal gave its service, as delivered: set at once, or queued behind
 *                                    the period in use (`ip_limit_queued`); null for one delivered before it was kept
 * @property int|null $ip_limit_was What that replaced — the service's limit, or the limit queued before (null: none) —,
 *                                  which its refund puts back
 * @property bool $ip_limit_queued The renewal's device limit was queued behind the period in use
 * @property Carbon|null $ip_limit_reset_was For a limit set at once: when the service's limit had last gone back to a
 *                                           package's before it (null: never), which its refund puts back with the limit
 * @property string $amount
 * @property OrderPricing $pricing Which of the plan's prices it was made at
 * @property string|null $gift_picks The gifts its buyer picked where an offer lets them choose, as sent (Rewards\DTO\GiftAsk)
 * @property string|null $gifts_key What its checkout promised, by its key (Rewards\DTO\GiftPromise::key()); null for nothing
 * @property string $discount_amount The Toman all its discounts took off
 * @property list<array<string, mixed>>|null $discounts Its discount lines as kept (discountLines())
 * @property string|null $priced What it came to in currencies other than Toman where its price was written exactly in
 *                               them, as kept (pricedText(); read: pricedIn()); null for none
 * @property int|null $discount_code_id The code it was made with: one of the code's uses while it is neither cancelled nor refunded
 * @property string|null $notes Why the delivery failed (safe for any reader of the shop) or why it was cancelled
 * @property string|null $diagnosis The owner-only detail of a panel that failed the delivery, or of what a delivered
 *                                  order was handed over without — configs a panel did not give beside the link
 *                                  (OrderDirectory::notes())
 * @property string|null $created_by Who made it by hand for its customer (Services\ManualOrders): the name a decision
 *                                   keeps; null for an order the customer made
 * @property string|null $support_note The note support wrote on an order it made
 * @property int|null $paid_turn A purchase's (or a month of usage's) place in the order its customer paid theirs in, taken
 *                               as it was paid (User::takePaidTurn()): which one is the first (OrderService::boughtBefore())
 * @property Carbon|null $fulfilled_at
 * @property Carbon|null $taken_back_at When a refund took back what the renewal or extra gave its service — once —, or a
 *                                      newer renewal replaced a renewal whose period had not begun
 * @property int|null $replaced_by The renewal that replaced this one before its period began (its money kept by the shop);
 *                                 null for one not replaced
 * @property string|null $refunded_amount The share of it a prorated refund gave back when support deleted its service;
 *                                        null while none did (a full refund of its payment is refused once it is set)
 * @property int|null $delivered_bytes What a purchase or a renewal delivered of traffic — its package's then, whatever its
 *                                     plan says since —, which a prorated refund counts what is left of; null for one
 *                                     delivered before it was kept, and for every other order
 * @property int|null $delivered_hours The term it delivered likewise, in hours (extra devices: the hours of the period they
 *                                     were charged for)
 * @property int|null $used_before_bytes What the traffic count a reset-traffic renewal ended had used, which its refund puts
 *                                       back on the service's `prior_used_bytes`; null for any other order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Plan|null $plan
 * @property-read Plan|null $planWas The plan before this renewal changed it (`plan_was`)
 * @property-read Server|null $server
 * @property-read Subscription|null $subscription
 * @property-read Collection<int, Payment> $payments
 * @property-read Collection<int, OrderGift> $gifts What its gift offers promised it, and what became of each
 */
class Order extends Model
{
    use BelongsToBot;

    protected $table = 'orders';

    /** @var array<string, mixed> A new order is at its own price, nothing taken off, unless it says otherwise. */
    protected $attributes = ['pricing' => 'regular', 'discount_amount' => '0.00'];

    protected $fillable = [
        'user_id',
        'type',
        'status',
        'plan_id',
        'server_id',
        'subscription_id',
        'traffic_bytes',
        'days',
        'devices',
        'client_name',
        'renewal_method',
        'replaces_seen',
        'sending',
        'given_hours',
        'given_bytes',
        'gave_plan',
        'plan_was',
        'gave_term',
        'gave_quota',
        'term_was',
        'expires_was',
        'quota_was',
        'reset_term',
        'reset_traffic',
        'reset_ip_limit',
        'given_ip_limit',
        'ip_limit_was',
        'ip_limit_queued',
        'ip_limit_reset_was',
        'amount',
        'pricing',
        'gift_picks',
        'gifts_key',
        'discount_amount',
        'discounts',
        'priced',
        'discount_code_id',
        'notes',
        'diagnosis',
        'created_by',
        'support_note',
        'paid_turn',
        'fulfilled_at',
        'taken_back_at',
        'replaced_by',
        'refunded_amount',
        'delivered_bytes',
        'delivered_hours',
        'used_before_bytes',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'type' => OrderType::class,
        'status' => OrderStatus::class,
        'amount' => 'decimal:2',
        'pricing' => OrderPricing::class,
        'discount_amount' => 'decimal:2',
        'discounts' => 'array',
        'discount_code_id' => 'integer',
        'traffic_bytes' => 'integer',
        'days' => 'integer',
        'devices' => 'integer',
        'renewal_method' => RenewalMethod::class,
        'replaces_seen' => 'array',
        'sending' => 'array',
        'given_hours' => 'integer',
        'given_bytes' => 'integer',
        'gave_plan' => 'boolean',
        'plan_was' => 'integer',
        'gave_term' => 'boolean',
        'gave_quota' => 'boolean',
        'term_was' => 'integer',
        'expires_was' => 'datetime',
        'quota_was' => 'integer',
        'reset_term' => 'boolean',
        'reset_traffic' => 'boolean',
        'reset_ip_limit' => 'boolean',
        'given_ip_limit' => 'integer',
        'ip_limit_was' => 'integer',
        'ip_limit_queued' => 'boolean',
        'ip_limit_reset_was' => 'datetime',
        'paid_turn' => 'integer',
        'fulfilled_at' => 'datetime',
        'taken_back_at' => 'datetime',
        'replaced_by' => 'integer',
        'refunded_amount' => 'decimal:2',
        'delivered_bytes' => 'integer',
        'delivered_hours' => 'integer',
        'used_before_bytes' => 'integer',
    ];

    /** A sale: paid, and delivered or being delivered. */
    public const SOLD = [OrderStatus::Paid->value, OrderStatus::Processing->value, OrderStatus::Fulfilled->value];

    /** Paid and not given back: a sale, or a failed delivery waiting for support's retry. */
    public const KEPT = [...self::SOLD, OrderStatus::Failed->value];

    /**
     * Not finished with: waiting for a payment, being delivered, or failed and waiting for support's retry. A service
     * such an order is about is neither renewed again by the timer nor removed by it.
     */
    public const OPEN = [OrderStatus::Pending->value, OrderStatus::Paid->value, OrderStatus::Processing->value, OrderStatus::Failed->value];

    /** Paid at some point, whatever happened since: KEPT, or refunded. */
    private const EVER_PAID = [...self::KEPT, OrderStatus::Refunded->value];

    /**
     * What a customer spends on themselves, as rewards count it (loyalty, cashback, the nightly draw): what they buy for
     * themselves, and a month of «پرداخت به ازای مصرف» charges as a purchase paid from the wallet. Never what discounts
     * apply to (OrderType::FOR_THEMSELVES): a usage order is never discounted.
     */
    public const SPENDING = [...OrderType::FOR_THEMSELVES, OrderType::Usage->value];

    /**
     * The traffic a month of usage counts as a purchase from (keptPurchases(), the draw's entries): a GB. A month of a few
     * Toman — closed at once by deleting the service — would make a buyer, a referral or a draw entry for next to nothing.
     */
    public const USAGE_BUYS_FROM = Traffic::GIGABYTE;

    /** A built service in words (builtName()): its GB, then its days. */
    private const BUILT = 'سرویس دلخواه · %s · %s';

    /**
     * Orders that count as a sale (SOLD).
     *
     * @return Builder<static>
     */
    public static function sold(): Builder
    {
        return static::query()->whereIn('status', self::SOLD);
    }

    /**
     * The customer's purchases paid and not given back: "has bought a service in the shop" for first-purchase prices and
     * codes — a free plan counts, a service given free or made of a usage plan with no fee does not (purchases()), and a
     * refund undoes the purchase (its money back in the wallet, its service gone), so a newcomer whose first purchase was
     * refunded is one still. Rewards read keptPurchases() instead.
     *
     * @return Builder<static>
     */
    public static function boughtBy(int $userId): Builder
    {
        return static::bought()->where('user_id', $userId);
    }

    /**
     * Every customer's purchases that boughtBy() counts, for questions about many customers at once.
     *
     * @return Builder<static>
     */
    public static function bought(): Builder
    {
        return self::purchases(self::KEPT);
    }

    /**
     * Purchases with a price, paid and not given back — and months of usage charges of a GB or more (USAGE_BUYS_FROM) —:
     * what money-like rewards count as "bought" (referral gifts, the fake-referral alert, the wheel's buyers-only rule),
     * since neither a free plan, a purchase refunded since nor a few MB of usage may unlock them.
     *
     * @return Builder<static>
     */
    public static function keptPurchases(): Builder
    {
        return self::paidFor(self::KEPT);
    }

    /**
     * keptPurchases(), and those refunded since: what makes a customer no newcomer for free test accounts (their
     * newcomers-only rule, the tests list's «خرید کرد») — they have had a paid service. A month of usage not gathered yet
     * is no order: both read its charges themselves.
     *
     * @return Builder<static>
     */
    public static function paidPurchases(): Builder
    {
        return self::paidFor(self::EVER_PAID);
    }

    /**
     * What customers spent in the shop: orders bought for themselves and their months of usage (SPENDING), paid without
     * being given back (KEPT). Loyalty tiers and the nightly draw count these, each at what it kept (keptAmount()).
     *
     * @return Builder<static>
     */
    public static function spending(): Builder
    {
        return static::query()->whereIn('status', self::KEPT)->whereIn('type', self::SPENDING);
    }

    /** Whether the order is of a kind rewards count as spent (SPENDING): bought for themselves, or a month of usage. */
    public function spends(): bool
    {
        return in_array($this->type->value, self::SPENDING, true);
    }

    /**
     * What an order kept of its amount, as SQL in `$grammar`'s words: its amount less the share a prorated refund gave
     * back when support deleted its service (`refunded_amount`) — what customers' spending, the nightly draw and the
     * daily report count. `$table`: the orders' table as a query joining others names it (its prefix added).
     */
    public static function keptAmount(Grammar $grammar, ?string $table = null): string
    {
        $column = static fn(string $name): string => $grammar->wrap($table !== null ? "{$table}.{$name}" : $name);

        return "({$column('amount')} - COALESCE({$column('refunded_amount')}, 0))";
    }

    /** keptAmount() of this order: its amount less what a prorated refund gave back of it. */
    public function kept(): string
    {
        return Money::subtract($this->amount, $this->refunded_amount ?? '0');
    }

    /**
     * Paid, and nobody is delivering them: untouched for OrderService::STALE_PAID_MINUTES while paid, or for
     * OrderService::STALE_PROCESSING_MINUTES while processing (OrderService::isStale() is the same rule for one order).
     *
     * @return Builder<static>
     */
    public static function stale(): Builder
    {
        return static::query()->where(static fn(Builder $query) => self::whereStale($query));
    }

    /**
     * Paid but not delivered — support's queue: the delivery failed or went stale while the paying payment still stands
     * (a refunded one owes nothing). OrderActions::stuck() is the same rule for one order.
     *
     * @return Builder<static>
     */
    public static function stuck(): Builder
    {
        return static::query()
            ->where(static function (Builder $query): void {
                $query->where('status', OrderStatus::Failed->value)->orWhere(static fn(Builder $stale) => self::whereStale($stale));
            })
            ->whereHas('payments', static fn(Builder $payment) => $payment->where('status', PaymentStatus::Paid->value));
    }

    /**
     * Orders the customer may still pay: pending with no receipt waiting for support (paying again would pay twice).
     *
     * @return Builder<static>
     */
    public static function payable(): Builder
    {
        return static::query()
            ->where('status', OrderStatus::Pending->value)
            ->whereDoesntHave('payments', static fn(Builder $payment) => $payment->where('status', PaymentStatus::AwaitingReview->value));
    }

    /**
     * Unpaid orders an idle checkout's expiry may drop (Tasks\ExpireOrdersTask): pending, and none of their payments may
     * still settle (Payments\Models\Payment::whereKeepsOrder(), asked with the owner's late and review hours — its money
     * with support, money in at its gateway, an online page the shop still asks about). The expiry itself asks the same
     * rule again under its locks (Payments\Services\PaymentService::expire()).
     *
     * @return Builder<static>
     */
    public static function expirable(int $lateHours, int $reviewHours): Builder
    {
        /** @param Builder<Payment> $payments */
        $settling = static fn(Builder $payments): Builder => Payment::whereKeepsOrder($payments, $lateHours, $reviewHours);

        return static::query()
            ->where('status', OrderStatus::Pending->value)
            ->whereDoesntHave('payments', $settling);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * The plan the service had before this renewal put it on its own (`plan_was`), for «پلن: A ← B»; null when unchanged,
     * none, or the plan is gone.
     *
     * @return BelongsTo<Plan, $this>
     */
    public function planWas(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_was');
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * The attempts to pay it, newest first, each given this very order (chaperone()) rather than a fresh copy.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderByDesc('id')->chaperone('order');
    }

    /** When it was delivered — when it was made, for one delivered before that was kept. */
    public function deliveredAt(): ?Carbon
    {
        return $this->fulfilled_at ?? $this->created_at;
    }

    /**
     * The hours a renewal added to its service's term, as delivered (`given_hours`: less than nothing for a reset that
     * replaced more); its plan's, for one delivered before they were kept.
     */
    public function renewedHours(): int
    {
        return $this->given_hours ?? $this->plan->duration_hours ?? 0;
    }

    /** The traffic a renewal added to its service, in bytes, as renewedHours() says its hours. */
    public function renewedBytes(): int
    {
        return $this->given_bytes ?? $this->plan?->trafficBytes() ?? 0;
    }

    /**
     * What a purchase or a renewal gives its service: its plan's package, or — one the customer built, without a plan —
     * the gigabytes, days and devices it carries itself. Null for an order that gives no package.
     */
    public function package(): ?Package
    {
        return $this->isBuilt() ? new Package((int) $this->days * Package::HOURS_A_DAY, (int) $this->traffic_bytes, (int) $this->devices) : $this->plan?->package();
    }

    /**
     * What it was promised beside what it buys (Rewards\Services\OrderGifts), in the order it was promised — whichever
     * shop the work is done in: a service delivered without them would not be what was paid for.
     *
     * @return HasMany<OrderGift, $this>
     */
    public function gifts(): HasMany
    {
        $gifts = $this->hasMany(OrderGift::class)->orderBy('id')->chaperone('order');
        $gifts->withoutGlobalScope(CurrentBot::SCOPE);

        return $gifts;
    }

    /**
     * What a purchase or a renewal puts on its service: the package it sells (package()) with the days, traffic and
     * devices its gifts add — one refunded since included, one not given (void) and a lucky box not drawn yet left out —;
     * null for an order that gives no package. What was paid for, which a prorated refund counts, is package() alone.
     */
    public function givenPackage(): ?Package
    {
        $package = $this->package();
        if ($package === null || $this->plan_id === null || !$this->exists) {
            return $package;
        }
        $lines = [];
        foreach ($this->loadMissing('gifts')->gifts as $gift) {
            $line = $gift->status === OrderGiftStatus::Void ? null : $gift->line();
            if ($line !== null) {
                $lines[] = $line;
            }
        }

        return $package->plus(...array_values(GiftPromise::terms($lines)));
    }

    /** A service the customer built («سرویس دلخواه», Catalog\Services\CustomServices): no plan, its own GB and days. */
    public function isBuilt(): bool
    {
        return $this->plan_id === null && in_array($this->type, [OrderType::Purchase, OrderType::Renewal], true) && ($this->traffic_bytes !== null || $this->days !== null);
    }

    /**
     * A renewal or an extra whose service is no longer its customer's: handed to another since it was ordered (support's
     * transfer cancels the giver's unpaid orders, and leaves those paid or with a receipt in review). It is neither paid
     * nor delivered (Services\OrderService::carryOut()).
     */
    public function serviceChangedHands(): bool
    {
        return $this->type->forService() && $this->subscription !== null && (int) $this->subscription->user_id !== (int) $this->user_id;
    }

    /**
     * A save writes the order's own `updated_at` even in the second it was last written in: Eloquent leaves an unchanged
     * one out and adds another it reads a moment later, and the row's is what a delivery knows its claim by (Transitions).
     *
     * @return array<string, mixed>
     */
    protected function getDirtyForUpdate(): array
    {
        $dirty = parent::getDirtyForUpdate();
        $stamped = (string) $this->getUpdatedAtColumn();

        return $dirty === [] || !$this->usesTimestamps() ? $dirty : $dirty + [$stamped => $this->getAttributes()[$stamped]];
    }

    /**
     * Makes the order read before its row was locked its customer's of now: an account merged into another since takes its
     * orders, services and wallet along (Accounts\Services\AccountMerger), and what the order buys, or gives back, is the
     * account's that stays. Asked in the transaction that has the order's row locked.
     */
    public function belongsNow(): void
    {
        $owner = static::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($this->id)->lockForUpdate()->value('user_id');
        if ($owner !== null && (int) $owner !== (int) $this->user_id) {
            $this->setAttribute('user_id', (int) $owner)->syncOriginalAttribute('user_id');
            $this->unsetRelation('user')->unsetRelation('subscription');
        }
    }

    /**
     * What a purchase or a renewal buys, in words — the one wording wherever an order's plan is named (the report group,
     * the panels' lists): its plan's name, or one the customer built as «سرویس دلخواه · ۵۰ گیگ · ۳۰ روز». An extra's is
     * its service's plan's name (the plan it carries, OrderService::openExtra()) — what the panels' «پلن» column shows —,
     * null for a service without one. Null for any other order.
     */
    public function packageName(): ?string
    {
        if ($this->plan !== null) {
            return $this->plan->name;
        }

        return $this->isBuilt() ? self::builtName(intdiv((int) $this->traffic_bytes, Traffic::GIGABYTE), (int) $this->days) : null;
    }

    /**
     * A package the customer built, in words: «سرویس دلخواه · ۵۰ گیگ · ۳۰ روز» — an order's, or a checkout's before one.
     * One support built may have no quota or no end (Services\ManualOrders): «حجم نامحدود», «بدون پایان» in their place.
     */
    public static function builtName(int $gb, int $days): string
    {
        return sprintf(self::BUILT, $gb > 0 ? Persian::number($gb) . ' گیگ' : 'حجم نامحدود', $days > 0 ? Persian::number($days) . ' روز' : 'بدون پایان');
    }

    /**
     * The discounts it took: the automatic one, then the code's.
     *
     * @return list<DiscountLine>
     */
    public function discountLines(): array
    {
        return DiscountLine::listOf($this->discounts);
    }

    /**
     * What it came to in currencies other than Toman where its price was written exactly in them (DTO\Quote::priced()):
     * decimal text at each currency's scale, by code; empty for none (a price in Toman, any order made before them).
     * What is kept but no such amount is left out.
     *
     * @return array<string, numeric-string>
     */
    public function pricedIn(): array
    {
        $kept = $this->priced === null ? null : json_decode($this->priced, true);
        $amounts = [];
        foreach (is_array($kept) ? $kept : [] as $code => $amount) {
            if (is_string($code) && Currency::tryFrom($code)?->isBase() === false && is_string($amount) && Money::isDecimal($amount)) {
                $amounts[$code] = $amount;
            }
        }

        return $amounts;
    }

    /**
     * `priced` as an order keeps it — the amounts by code in the codes' order, as JSON text; null for none —: one text
     * for one set of amounts, so an open order of the same price is found by it (Services\OrderService).
     *
     * @param array<string, string> $amounts
     */
    public static function pricedText(array $amounts): ?string
    {
        if ($amounts === []) {
            return null;
        }
        ksort($amounts, SORT_STRING);

        return json_encode($amounts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** The line of the code it was made with; null for none. */
    public function codeLine(): ?DiscountLine
    {
        foreach ($this->discountLines() as $line) {
            if ($line->source === DiscountSource::Code) {
                return $line;
            }
        }

        return null;
    }

    /**
     * When it was paid (refunded since or not); null while unpaid. Its payments must be loaded. One that came after it
     * closed went to the wallet (Payment::wentToWallet()) and paid nothing of it.
     */
    public function paidAt(): ?Carbon
    {
        return $this->payments->first(static fn(Payment $payment): bool => $payment->paid_at !== null && !$payment->wentToWallet())?->paid_at;
    }

    /**
     * The payment that paid it, unless refunded since — never one that went to the wallet; null otherwise. Its payments
     * must be loaded.
     */
    public function paidBy(): ?Payment
    {
        return $this->payments->first(static fn(Payment $payment): bool => $payment->isPaid() && !$payment->wentToWallet());
    }

    /**
     * How an order support made by hand for its customer (Services\ManualOrders) was paid: free when it has no price, else
     * by its payment's method — the wallet, or the outside row. Null for an order the customer made. Its payments (and
     * their methods) must be loaded.
     */
    public function manualPayment(): ?ManualPayment
    {
        if ($this->created_by === null) {
            return null;
        }
        if (!Money::isPositive($this->amount)) {
            return ManualPayment::Free;
        }

        return $this->payments->contains(static fn(Payment $payment): bool => $payment->method->isWallet()) ? ManualPayment::Wallet : ManualPayment::Outside;
    }

    /**
     * Purchases in one of `$statuses`, but a service given free (`pricing` gift: a prize, a reward, support's free one)
     * and one of a usage plan with no fee: it bought nothing yet (what it uses is bought by the month). A fee its
     * first-purchase price or a discount took down to nothing is a purchase all the same, or what is for the first one
     * only would be had again and again.
     *
     * @param list<string> $statuses
     * @return Builder<static>
     */
    private static function purchases(array $statuses): Builder
    {
        return static::query()
            ->where('type', OrderType::Purchase->value)
            ->whereIn('status', $statuses)
            ->where('pricing', '!=', OrderPricing::Gift->value)
            ->where(static fn(Builder $paid) => $paid
                ->where('amount', '>', 0)
                ->orWhere('discount_amount', '>', 0)
                ->orWhere('pricing', OrderPricing::FirstPurchase->value)
                ->orWhereNull('plan_id')
                ->orWhereNotIn('plan_id', Plan::query()->withoutGlobalScope(CurrentBot::SCOPE)->select('id')->where('billing', PlanBilling::Usage->value)));
    }

    /**
     * Purchases with a price in one of `$statuses`, and months of usage charges of a GB or more (USAGE_BUYS_FROM).
     *
     * @param list<string> $statuses
     * @return Builder<static>
     */
    private static function paidFor(array $statuses): Builder
    {
        return static::query()
            ->where(static fn(Builder $kind) => $kind
                ->where('type', OrderType::Purchase->value)
                ->orWhere(static fn(Builder $usage) => $usage->where('type', OrderType::Usage->value)->where('traffic_bytes', '>=', self::USAGE_BUYS_FROM)))
            ->whereIn('status', $statuses)
            ->where('pricing', '!=', OrderPricing::Gift->value)
            ->where('amount', '>', 0);
    }

    /**
     * @template TModel of Model
     * @param Builder<TModel> $query
     */
    private static function whereStale(Builder $query): void
    {
        $query->where(static fn(Builder $paid) => $paid->where('status', OrderStatus::Paid->value)->where('updated_at', '<=', now()->subMinutes(OrderService::STALE_PAID_MINUTES)))
            ->orWhere(static fn(Builder $processing) => $processing->where('status', OrderStatus::Processing->value)->where('updated_at', '<=', now()->subMinutes(OrderService::STALE_PROCESSING_MINUTES)));
    }
}
