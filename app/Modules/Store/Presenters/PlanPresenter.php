<?php

declare(strict_types=1);

namespace App\Modules\Store\Presenters;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Discounts\Services\DiscountForm;
use App\Modules\Orders\DTO\Buyer;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Subscriptions\Services\ServiceTerms;
use Illuminate\Database\Eloquent\Collection;

/**
 * A plan as the website offers it: what it gives and costs, its category, and the servers it may be picked on today
 * («لوکیشن» in the bot) — nothing of the panels behind them; or as a service may be renewed on it. Each says the same
 * of the plan itself (terms()).
 */
final class PlanPresenter
{
    /**
     * `$category` is the one it is offered under (null for «سایر پلن‌ها»), `$choices` the servers it can be delivered on
     * now. `$buyer` decides which other prices are the reader's (each null otherwise); `price` is the same for everyone.
     * `$offer` is what the reader pays today: `offer_price` and the automatic `discount` it applies (null for none) — and,
     * where the plan's price is written exactly in other currencies (its own, its fixed prices), what that comes to in
     * them (`priced`: Quote::priced(), the offer's exact prices taking the discount's share; `{}` for none).
     *
     * `$promises` is what they would be promised with it on each of those servers («هدیه همراه خرید», by server id:
     * Rewards\Services\GiftPromises::browse()): the gifts of them all, and each server's own key (`gifts_key`).
     *
     * @param list<array{server: Server, inbounds: Collection<int, ServerInbound>}> $choices
     * @param array<int, GiftPromise> $promises
     * @return array<string, mixed>
     */
    public static function present(Plan $plan, ?PlanCategory $category, array $choices, Buyer $buyer, Quote $offer, array $promises): array
    {
        return self::terms($plan, [
            'first_purchase_price' => $buyer->firstPurchase ? $plan->firstPurchasePrice() : null,
            'agent_price' => $buyer->agent ? $plan->agentPrice() : null,
            'offer_price' => $offer->amount(),
            'discount' => self::discount($offer->automatic),
            'priced' => (object) $offer->priced(),
        ]) + [
            'category_id' => $category?->id,
            'locations' => array_map(static fn(array $choice): array => ['id' => $choice['server']->id, 'name' => $choice['server']->name, 'gifts_key' => $promises[$choice['server']->id]->key()], $choices),
            'badge' => $plan->badge?->value,
            'gifts' => GiftPresenter::gifts($promises),
        ];
    }

    /**
     * The automatic discount in a price offered to the reader (a plan's, an extra's), as the website shows it beside what
     * it leaves: its source, label and percent and, a sale's, when it ends; null for none.
     *
     * @return array{source: string, label: string, percent: int|null, ends_at: string|null}|null
     */
    public static function discount(?DiscountLine $discount): ?array
    {
        return $discount === null ? null : [
            'source' => $discount->source->value,
            'label' => $discount->label,
            'percent' => $discount->percent,
            'ends_at' => DiscountForm::moment($discount->endsAt),
        ];
    }

    /**
     * A plan a service may be renewed on: what a renewal on it gives, its price, and `$quote` — what the renewal costs the
     * customer today (Pricing::renewalOffers()), its automatic discount a line, and what it comes to where the plan's
     * price is written exactly in other currencies (`priced`: Quote::priced(); `{}` for none). `$category` is the one it
     * is listed under (null for «سایر پلن‌ها»), as present() says it; `$current` whether it is the service's own plan;
     * `$gifts` what the renewal is promised at that price («هدیه همراه خرید»: GiftPresenter::renewals()).
     *
     * @param array{gifts: list<array<string, mixed>>, gifts_key: string} $gifts
     * @return array<string, mixed>
     */
    public static function renewal(Plan $plan, Quote $quote, ?PlanCategory $category, bool $current, array $gifts): array
    {
        return self::terms($plan, ['renewal_price' => $quote->amount(), 'discounts' => DiscountLine::presentAll($quote->lines())]) + ['category_id' => $category?->id, 'current' => $current, 'priced' => (object) $quote->priced()] + $gifts;
    }

    /**
     * What every presentation says of the plan itself — what it is, its price, what it gives —, with `$priced` (what it
     * costs the reader) between its price and what it gives; how it is paid for (`billing`) and, a usage plan's, its price
     * per GB in Toman (`gb_price`, null otherwise): its price then is a one-time creation fee.
     *
     * @param array<string, mixed> $priced
     * @return array<string, mixed>
     */
    public static function terms(Plan $plan, array $priced = []): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'description' => $plan->description,
            'checkout_note' => $plan->checkout_note,
            'price' => $plan->price,
        ] + $priced + [
            'traffic_gb' => $plan->traffic_gb,
            'duration_days' => ServiceTerms::daysOf($plan->duration_hours),
            'duration_hours' => $plan->duration_hours,
            'devices' => $plan->ip_limit,
            'billing' => $plan->billing->value,
            'gb_price' => $plan->gbPrice(),
        ];
    }

    /**
     * A catalogue category; null for the group of the rest («سایر پلن‌ها»).
     *
     * @return array{id: int, name: string}|null
     */
    public static function category(?PlanCategory $category): ?array
    {
        return $category === null ? null : ['id' => $category->id, 'name' => $category->name];
    }
}
