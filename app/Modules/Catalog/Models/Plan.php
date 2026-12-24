<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Database\StampsEachSave;
use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Enums\PlanBadge;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Support\Amounts;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Rates\Enums\Currency;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A sellable package — term, traffic, price — offered on one or more servers (PlanServer); the customer picks the server
 * when buying.
 *
 * @property int $id
 * @property int|null $category_id
 * @property string $name
 * @property string|null $emoji_id The premium emoji the bot draws for the name's leading emoji (Telegram\Texts\PremiumText);
 *                                 null for none
 * @property string|null $description
 * @property string|null $checkout_note What the bot's checkout of it says under it («یادداشت پیش‌فاکتور»): its purchase's
 *                                      and its renewal's; null — none
 * @property string $price Toman — for a plan priced in another currency (`price_currency`), what its `base_prices` come to
 *                         at that currency's pricing rate, rounded up to the owner's step (Services\PlanRepricer keeps it so)
 * @property string|null $first_purchase_price What a customer pays for it as their first purchase in the shop («قیمت خرید
 *                                             اول»), below the price; null — none (firstPurchasePrice()). Toman, as `price`
 * @property string|null $agent_price What an agent, or a customer of a group with agent prices, pays for it («قیمت
 *                                    نماینده»), below the price; null — none (agentPrice()). Toman, as `price`
 * @property Currency|null $price_currency «ارز قیمت»: what its prices are written in — Toman (IRT) by default (currency())
 * @property array<string, string|null>|null $base_prices Its prices as written in `price_currency` ({price,
 *                                                        first_purchase_price, agent_price, gb_price}, decimal text at its
 *                                                        scale); null for a Toman plan (basePrices())
 * @property array<string, string>|null $fixed_prices «قیمت ثابت ارزی»: its regular price in other currencies, by code,
 *                                                    charged as it is by a payment method in that currency; null or
 *                                                    empty for none (fixedPrices())
 * @property string|null $priced_rate The pricing rate (Toman per unit of `price_currency`) its Toman were last worked out at
 * @property int|null $priced_step The owner's rounding step they were worked out with
 * @property PlanBilling $billing How it is paid for: by the term, or by usage («پرداخت به ازای مصرف», isUsage()) — its
 *                                price then a one-time creation fee; never changed once an order or a service points at it
 * @property string|null $gb_price A usage plan's price per GB («قیمت هر گیگابایت»), in Toman — for a plan priced in
 *                                 another currency what `base_prices` `gb_price` comes to at its pricing rate, rounded up
 *                                 to whole Toman (never the owner's step: a customer's GB multiply it), kept so as `price`
 *                                 is; null for a plan by the term (gbPrice())
 * @property int $duration_hours the term in hours, counted from the first connection — an hourly plan's, or a daily
 *                               one's days × 24; 0 = no time limit
 * @property float $traffic_gb 0 = unlimited
 * @property int $ip_limit 0 = unlimited
 * @property array<string, mixed>|null $extras Its own prices of the extra traffic, time and devices its services buy, in
 *                                             `price_currency` (Subscriptions\Services\ExtrasSettings::planPrices());
 *                                             null — the shop's
 * @property string|null $button_style Its button's colour in the bot's plan list, one of Telegram's
 *                                     (KeyboardLayout::STYLES); null — the client's own
 * @property int $button_row How many buttons share its button's row there: 1 — a row of its own, 2 or 3
 * @property PlanBadge|null $badge The label its card wears in the mini app and on the website; null for none
 * @property bool $is_active
 * @property bool $for_purchase Sold in the purchase lists («در خرید»); off for a plan only renewed
 * @property bool $for_renewal Offered in renewals («در تمدید»); off for a plan only bought
 * @property bool $hidden_by_owner An agent's plan the owner keeps from sale («پنهان‌شده توسط پشتیبانی»): never offered,
 *                                 whatever its own switch says; only the owner's agents screen changes it
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, PlanServer> $servers
 * @property-read PlanCategory|null $category
 */
class Plan extends Model
{
    use BelongsToBot;
    use StampsEachSave;

    protected $table = 'plans';

    protected $fillable = [
        'category_id',
        'name',
        'emoji_id',
        'description',
        'checkout_note',
        'price',
        'first_purchase_price',
        'agent_price',
        'duration_hours',
        'traffic_gb',
        'ip_limit',
        'extras',
        'button_style',
        'button_row',
        'badge',
        'is_active',
        'for_purchase',
        'for_renewal',
        'sort',
        'price_currency',
        'base_prices',
        'fixed_prices',
        'priced_rate',
        'priced_step',
        'billing',
        'gb_price',
    ];

    /** A plan made in memory reads as its row will: sold in both, in Toman, by the term (the columns' defaults). */
    protected $attributes = [
        'for_purchase' => true,
        'for_renewal' => true,
        'price_currency' => 'IRT',
        'billing' => 'term',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'category_id' => 'integer',
        'price' => 'decimal:2',
        'first_purchase_price' => 'decimal:2',
        'agent_price' => 'decimal:2',
        'duration_hours' => 'integer',
        'traffic_gb' => 'float',
        'ip_limit' => 'integer',
        'extras' => 'array',
        'button_row' => 'integer',
        'badge' => PlanBadge::class,
        'is_active' => 'boolean',
        'for_purchase' => 'boolean',
        'for_renewal' => 'boolean',
        'hidden_by_owner' => 'boolean',
        'sort' => 'integer',
        'price_currency' => Currency::class,
        'base_prices' => 'array',
        'fixed_prices' => 'array',
        'priced_step' => 'integer',
        'billing' => PlanBilling::class,
        'gb_price' => 'decimal:2',
    ];

    /** Which price a tier of OrderPricing is, in `base_prices` and the Toman columns alike. */
    public const TIER_FIELDS = [
        OrderPricing::Regular->value => 'price',
        OrderPricing::FirstPurchase->value => 'first_purchase_price',
        OrderPricing::Agent->value => 'agent_price',
    ];

    /** @return BelongsTo<PlanCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(PlanCategory::class, 'category_id');
    }

    /** Its first-purchase price («قیمت خرید اول») while below its price; null otherwise (Orders\Services\Pricing). */
    public function firstPurchasePrice(): ?string
    {
        return self::below($this->first_purchase_price, $this->price);
    }

    /** Its agent price («قیمت نماینده») while below its price; null otherwise. */
    public function agentPrice(): ?string
    {
        return self::below($this->agent_price, $this->price);
    }

    /** `$amount` while it is below `$price` (a discount); null for none. */
    private static function below(?string $amount, string $price): ?string
    {
        return $amount !== null && Money::compare($amount, $price) < 0 ? Money::normalize($amount) : null;
    }

    /**
     * Whether it is paid for by usage («پرداخت به ازای مصرف»): its service has no quota and no end, the wallet pays each
     * GB it uses at gbPrice().
     */
    public function isUsage(): bool
    {
        return $this->billing === PlanBilling::Usage;
    }

    /**
     * A usage plan's price per GB in Toman as last worked out (`gb_price`: stamped as its prices are — while its currency's
     * rate is not usable the last one stands); null for a plan by the term, or one without a price per GB to charge.
     */
    public function gbPrice(): ?string
    {
        return $this->isUsage() && $this->gb_price !== null && Money::compare($this->gb_price, 0) > 0 ? Money::normalize($this->gb_price) : null;
    }

    /** «ارز قیمت»: what its prices are written in; Toman for a row of before 0.13.0. */
    public function currency(): Currency
    {
        return $this->price_currency ?? Currency::IRT;
    }

    /** Whether its prices are written in a currency other than Toman: its Toman follow that currency's pricing rate. */
    public function foreignPriced(): bool
    {
        return !$this->currency()->isBase();
    }

    /**
     * Its prices as written in its currency — `price` always, the special prices and a usage plan's price per GB
     * (`gb_price`) or null —; null for a Toman plan (or a foreign one whose row lacks them, or keeps a price that reads as
     * none — a usage plan's price per GB too, which is above zero —: no price to work from). A special price that reads as
     * none is none.
     *
     * @return array{price: string, first_purchase_price: string|null, agent_price: string|null, gb_price: string|null}|null
     */
    public function basePrices(): ?array
    {
        $kept = $this->base_prices;
        // Each a price as kept (Amounts::kept()), or nothing (a free one): anything else is no price to work from.
        $read = static fn(mixed $amount): ?string => is_string($amount) && Amounts::isNothing($amount) ? $amount : Amounts::kept($amount);
        $price = $this->foreignPriced() && is_array($kept) ? $read($kept['price'] ?? null) : null;
        $gbPrice = is_array($kept) ? Amounts::kept($kept['gb_price'] ?? null) : null;
        if ($price === null || !is_array($kept) || ($this->isUsage() && $gbPrice === null)) {
            return null;
        }
        $other = static fn(mixed $amount): ?string => $amount === null ? null : $read($amount);

        return [
            'price' => $price,
            'first_purchase_price' => $other($kept['first_purchase_price'] ?? null),
            'agent_price' => $other($kept['agent_price'] ?? null),
            'gb_price' => $gbPrice,
        ];
    }

    /**
     * Its regular price in other currencies (never Toman nor its own), by currency, in the catalog's order.
     *
     * @return array<string, string>
     */
    public function fixedPrices(): array
    {
        $kept = is_array($this->fixed_prices) ? $this->fixed_prices : [];
        $fixed = [];
        foreach (Currency::foreign() as $currency) {
            $amount = $kept[$currency->value] ?? null;
            if (is_string($amount) && $currency !== $this->currency()) {
                $fixed[$currency->value] = $amount;
            }
        }

        return $fixed;
    }

    /** The quota as the panel takes it: binary gigabytes, 0 = unlimited. */
    public function trafficBytes(): int
    {
        return Traffic::bytesOfGb($this->traffic_gb);
    }

    /** What the plan gives a service: its term, traffic and devices. */
    public function package(): Package
    {
        return new Package($this->duration_hours, $this->trafficBytes(), $this->ip_limit);
    }

    /**
     * Plans on sale, in display order: switched on, and not kept from sale by the owner — bought (purchasable()) or
     * renewed onto (`for_renewal`) as each says; the owner's own pickers (gifts, prizes, a service made by hand) offer
     * them all.
     *
     * @return Builder<static>
     */
    public static function active(): Builder
    {
        return static::query()->where('is_active', true)->where('hidden_by_owner', false)->oldest('sort')->oldest('id');
    }

    /**
     * Plans customers can currently buy, in display order: active(), and sold in the purchase lists («در خرید») — not a
     * plan only renewed.
     *
     * @return Builder<static>
     */
    public static function purchasable(): Builder
    {
        return static::active()->where('for_purchase', true);
    }

    /** Whether customers may buy it as far as the plan itself goes: purchasable()'s rule for one plan. */
    public function onSale(): bool
    {
        return $this->is_active && !$this->hidden_by_owner && $this->for_purchase;
    }

    /**
     * Where the plan is sold, in the order the customer sees the servers.
     *
     * @return HasMany<PlanServer, $this>
     */
    public function servers(): HasMany
    {
        return $this->hasMany(PlanServer::class)->orderBy('sort')->orderBy('id');
    }
}
