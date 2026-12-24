<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\PlanCategoryService;
use App\Modules\Catalog\Services\SellingCurrencies;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Discounts\Enums\DiscountSource;
use App\Modules\Discounts\Exceptions\DiscountCodeRefusedException;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Services\GiftPromises;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Exceptions\RenewalAheadUnseenException;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\GiftLines;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Texts\PlainWording;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Telegram\Update\CallbackData;
use App\Support\Money;
use App\Support\Prices\PriceStyle;
use App\Support\Traffic;
use Illuminate\Database\Eloquent\Builder;

/**
 * From a plan to a subscription:
 *   plan:{plan}[:{page}]              → the plan's details and a button per location (its servers), paged
 *   plan:{plan}:srv:{server}          → the checkout of the plan on that server
 *   plan:{plan}:srv:{server}:{method}[:{gifts}] → pay: the order is made now, or the open one of the same is found;
 *                                       `{gifts}` is what the checkout showed it brings (CheckoutScreen::giftsArg())
 *   checkout:{order}                  → a payment reminder's «پرداخت دوباره» (and «بازگشت» from an online page whose time
 *                                       ran out): the checkout of whatever that order buys, with the discount code it was
 *                                       made with while that holds (a purchase's with the name it asked for too, and
 *                                       the gifts picked), so paying finds that order
 * The price shown and charged is the customer's own (Pricing: a first-purchase or agent price, less their automatic
 * discount and the code they typed).
 */
final class PurchaseHandler implements Handler, RedrawableCheckout
{
    public const PLAN = 'plan:';
    public const CHECKOUT = 'checkout:';

    private const SERVER = 'srv';

    public function __construct(
        private readonly ServerSelector $selector,
        private readonly PlanCategoryService $categories,
        private readonly OrderService $orders,
        private readonly Pricing $pricing,
        private readonly CheckoutScreen $screen,
        private readonly CustomerServices $services,
        private readonly TopUpHandler $topUps,
        private readonly AgencyHandler $agency,
        private readonly RenewalHandler $renewals,
        private readonly ExtrasHandler $extras,
        private readonly CustomServiceHandler $custom,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
        private readonly PriceDisplay $prices,
        private readonly SellingCurrencies $currencies,
        private readonly GiftPromises $promises,
        private readonly GiftLines $gifts,
    ) {}

    /** The plan's details and locations, at that page of them. */
    public static function planCallback(int $planId, int $page = 1): string
    {
        return CallbackData::build(self::PLAN, $planId, ...$page > 1 ? [$page] : []);
    }

    /** The checkout of the plan on that server. */
    public static function serverCallback(int $planId, int $serverId): string
    {
        return CallbackData::build(self::PLAN, $planId, self::SERVER, $serverId);
    }

    /** The checkout of what an order buys — the payment reminder's «پرداخت دوباره». */
    public static function reopenCallback(int $orderId): string
    {
        return CallbackData::build(self::CHECKOUT, $orderId);
    }

    public function handle(Context $ctx): void
    {
        $plan = $ctx->update->callbackArgs(self::PLAN);
        $reopen = $ctx->update->callbackArgs(self::CHECKOUT);

        match (true) {
            $plan !== null && in_array(count($plan), [1, 2], true) => $this->plan($ctx, (int) $plan[0], (int) ($plan[1] ?? 1)),
            $plan !== null && count($plan) === 3 && $plan[1] === self::SERVER => $this->checkout($ctx, (int) $plan[0], (int) $plan[2]),
            $plan !== null && in_array(count($plan), [4, 5], true) && $plan[1] === self::SERVER => $this->buy($ctx, (int) $plan[0], (int) $plan[2], (int) $plan[3], $plan[4] ?? null),
            $reopen !== null && count($reopen) === 1 => $this->reopen($ctx, (int) $reopen[0]),
            default => $ctx->notUnderstood($this->texts->get(BotText::Unknown)),
        };
    }

    /** The checkout `plan:{plan}:srv:{server}` drawn again, for Checkouts. */
    public function drawCheckout(Context $ctx, array $args, ?string $code = null, ?int $gift = null): void
    {
        $server = $this->serverOf($args);
        if ($server === null) {
            $ctx->notUnderstood($this->texts->get(BotText::Unknown));

            return;
        }
        $this->checkout($ctx, (int) $args[0], $server, $code, $gift);
    }

    /** The server of the checkout `plan:{plan}:srv:{server}`, for Checkouts. */
    public function serverOf(array $args): ?int
    {
        return count($args) === 3 && $args[1] === self::SERVER ? (int) $args[2] : null;
    }

    /**
     * The plan's details at the customer's price (details()), the gifts buying it brings (GiftLines::ofPlan(): on every
     * location, or on some of them), and a button per location in its server's colour and row, paged past one keyboard's
     * worth; or why no location sells it now (unsold()). A plan no longer bought (switched off, kept from sale, or only
     * renewed now: Plan::purchasable()) is gone. Whatever step the chat was at is left.
     */
    private function plan(Context $ctx, int $planId, int $page): void
    {
        $plan = Plan::purchasable()->find($planId);
        if ($plan === null) {
            $this->stop($ctx, $this->texts->get(BotText::PlanGone));

            return;
        }
        $price = $this->pricing->purchase($ctx->user, $plan);
        $style = $this->prices->messages();
        $text = $this->details($plan, $price, $style);

        // A plan priced in a currency that does not sell now offers no server.
        $paused = $this->currencies->planRefusal($plan);
        $choices = $paused === null && $this->selector->covers($plan) ? $this->selector->choices($plan) : [];
        if ($choices === []) {
            $this->stop($ctx, BotTexts::paragraphs($text, $this->unsold($paused)), $plan);

            return;
        }

        $promises = $this->promises->browse($ctx->user, [$plan], [$plan->id => $price], [$plan->id => $choices])[$plan->id];
        $text = BotTexts::paragraphs($text, $this->gifts->ofPlan($promises, $style, $text));

        [$shown, $page, $pages] = Buttons::slice($choices, $page);
        $servers = array_map(fn(array $choice): array => $this->buttons->server($choice['server'], self::serverCallback($plan->id, $choice['server']->id)), $shown);
        $keyboard = InlineKeyboard::make()->flow($servers);
        $text = $this->buttons->paged($keyboard, BotTexts::paragraphs($text, $this->texts->part(BotText::PlanPickServer)), $page, $pages, static fn(int $at): string => self::planCallback($plan->id, $at));

        $ctx->session->clear();
        $ctx->edit($text, ['reply_markup' => $keyboard->row($this->buttons->back($this->listOf($plan)))->build()]);
    }

    /**
     * What the plan gives and costs the customer, with a line for each reason their price is not the regular one (their
     * first purchase, the agent price, an automatic discount).
     */
    private function details(Plan $plan, Quote $price, PriceStyle $style): string
    {
        $description = trim((string) $plan->description);
        $text = $plan->isUsage() ? $this->texts->render(BotText::PlanUsageDetails, [
            'plan' => PremiumText::plan($plan),
            'description' => $description === '' ? '' : "\n" . $description,
            'unit_price' => $style->format($plan->gbPrice() ?? '0'),
            'price' => $this->fee($price->amount()),
            'devices' => Messages::devices($plan->ip_limit),
        ]) : $this->texts->render(BotText::PlanDetails, [
            'plan' => PremiumText::plan($plan),
            'description' => $description === '' ? '' : "\n" . $description,
            'traffic' => Messages::traffic($plan->trafficBytes()),
            'duration' => Messages::duration($plan->duration_hours),
            'devices' => Messages::devices($plan->ip_limit),
            'price' => $style->format($price->amount()),
        ]);
        $why = match ($price->pricing) {
            OrderPricing::FirstPurchase => BotText::PlanFirstPurchase,
            OrderPricing::Agent => BotText::PlanAgentPrice,
            OrderPricing::Regular, OrderPricing::Gift => null,
        };
        if ($why !== null) {
            $text = BotTexts::paragraphs($text, $this->texts->part($why, ['regular' => $style->format($plan->price)]));
        }
        $discount = $price->automatic;
        if ($discount !== null) {
            $text = BotTexts::paragraphs($text, $this->texts->part(match ($discount->source) {
                DiscountSource::Personal => BotText::PlanPersonalDiscount,
                DiscountSource::Tier => BotText::PlanTierDiscount,
                DiscountSource::Sale, DiscountSource::Code => BotText::PlanSale,
            }, ['discount' => $discount->label, 'regular' => $style->format($price->base)]));
        }
        // A usage plan's special price and discounts are its creation fee's: its price per GB is everyone's.
        if ($plan->isUsage() && ($why !== null || $discount !== null)) {
            $text = BotTexts::paragraphs($text, $this->texts->part(BotText::PlanUsageFeeOnly));
        }

        return $text;
    }

    /**
     * The checkout of the plan on the server picked, at the customer's price with its discount lines, the gifts it brings at
     * that price (with `$gift` just picked, when its offer lets them choose), the plan's note and the ways to pay — nothing
     * ordered yet. `$tapped`: what the pay button it answers carried of the gifts (CheckoutScreen::sayGiftsMoved()).
     *
     * @throws DiscountCodeRefusedException when `$typed` does not hold
     */
    private function checkout(Context $ctx, int $planId, int $serverId, ?string $typed = null, ?int $gift = null, ?string $tapped = null): void
    {
        $choice = $this->choice($ctx, $planId, $serverId);
        if ($choice === null) {
            return;
        }
        [$plan, $server] = $choice;
        $at = self::serverCallback($plan->id, $server->id);
        [$quote, $dropped] = $this->screen->quote($ctx, $at, $this->price($ctx, $plan, $server), $typed);
        $promise = $this->screen->picked($ctx, $at, $this->promises->purchase($ctx->user, $plan, $server, $quote), $gift);
        $this->screen->sayGiftsMoved($ctx, $at, $tapped, $promise);
        $shown = $this->screen->giftsArg($ctx, $at, $promise);

        $text = $plan->isUsage() ? $this->texts->render(BotText::CheckoutUsage, [
            'plan' => PremiumText::plan($plan),
            'server' => PremiumText::server($server),
            'unit_price' => $this->prices->messages()->format($plan->gbPrice() ?? '0'),
            'amount' => $this->fee($quote->amount()),
        ]) : $this->texts->render(BotText::Checkout, [
            'plan' => PremiumText::plan($plan),
            'server' => PremiumText::server($server),
            'amount' => $this->prices->messages()->format($quote->amount()),
        ]);
        $this->screen->show(
            $ctx,
            $this->screen->withNote($this->screen->withGifts($this->feeOnly($this->screen->priced($text, $quote, $dropped), $plan, $quote), $promise), $plan),
            OrderType::Purchase,
            $quote->amount(),
            static fn(PaymentMethod $method): string => CallbackData::build(self::PLAN, $plan->id, self::SERVER, $server->id, $method->id, ...$shown === null ? [] : [$shown]),
            self::planCallback($plan->id),
            free: !Money::isPositive($quote->amount()),
            quote: $quote,
            checkout: $at,
            freeButton: $plan->isUsage() ? BotText::CheckoutUsageFree : BotText::CheckoutFree,
            gifts: $promise,
        );
    }

    /**
     * A usage plan's checkout with PlanUsageFeeOnly under its discount lines, when it has any: they take off its creation
     * fee, never its price per GB.
     */
    private function feeOnly(string $text, Plan $plan, Quote $quote): string
    {
        return $plan->isUsage() && $quote->lines() !== [] ? BotTexts::paragraphs($text, $this->texts->part(BotText::PlanUsageFeeOnly)) : $text;
    }

    /**
     * A usage plan's creation fee («پرداخت به ازای مصرف») as its details and checkout say it: the amount in the bot's
     * message price style, or PlanUsageNoFee for none.
     */
    private function fee(string $amount): Html|string
    {
        return Money::isPositive($amount) ? $this->prices->messages()->format($amount) : $this->texts->part(BotText::PlanUsageNoFee);
    }

    /**
     * A way to pay picked: the purchase ordered at the customer's price, with the name kept for its service and the gifts
     * its checkout showed (`$gifts`), or the open one found, and paid.
     */
    private function buy(Context $ctx, int $planId, int $serverId, int $methodId, ?string $gifts): void
    {
        $choice = $this->choice($ctx, $planId, $serverId);
        if ($choice === null) {
            return;
        }
        [$plan, $server] = $choice;
        $at = self::serverCallback($plan->id, $server->id);
        $name = $this->screen->requestedName($ctx, $at);

        $this->screen->pay(
            $ctx,
            $methodId,
            OrderType::Purchase,
            $at,
            $this->price($ctx, $plan, $server),
            fn(?OrderKey $key, Quote $quote): Order => $this->orders->openPurchase($ctx->user, $plan, $server, $key, $quote, $name, $this->screen->giftsAsked($ctx, $at, $gifts)),
            fn() => $this->checkout($ctx, $planId, $serverId, tapped: $gifts ?? ''),
        );
    }

    /** @return \Closure(?string): Quote The plan's price for the customer with a given discount code. */
    private function price(Context $ctx, Plan $plan, Server $server): \Closure
    {
        return fn(?string $code): Quote => $this->pricing->purchase($ctx->user, $plan, $server, $code);
    }

    /**
     * «پرداخت دوباره»: the checkout of what the order buys, while the customer may still pay it — not once it was paid,
     * cancelled or its receipt is with support; a renewal paid that went to the wallet instead says so, by what paid it
     * (CheckoutScreen::toWallet()) —, with the discount code it was made with while the code still holds
     * (CheckoutScreen::keepOrderCode()), so paying finds that very order at its price — a renewal's on the order's plan,
     * whichever the service's is now (RenewalHandler::checkout()).
     */
    private function reopen(Context $ctx, int $orderId): void
    {
        $order = Order::payable()->where('user_id', $ctx->user->id)->find($orderId);
        $extra = $order === null ? null : ExtraKind::of($order->type);
        $landed = $order === null ? self::toWallet($ctx->user->id, $orderId) : null;

        match (true) {
            $landed !== null => $this->screen->toWallet($ctx, (int) $landed->subscription_id, $this->listOf(null), $landed),
            $order === null => $ctx->edit($this->texts->get(BotText::OrderNotPending), ['reply_markup' => $this->buttons->backOnly($this->listOf(null))]),
            $order->type === OrderType::WalletTopUp => $this->topUps->checkout($ctx, (int) $order->amount),
            $order->type === OrderType::Traffic => $this->agency->checkout($ctx, intdiv((int) $order->traffic_bytes, Traffic::GIGABYTE)),
            // A package the customer built has no plan: the builder's checkout of it (a purchase's or a renewal's), as it
            // is priced now.
            $order->isBuilt() => $this->custom->reopen($ctx, $order),
            $order->type === OrderType::Renewal => $this->renewal($ctx, $order),
            $extra !== null => $this->extra($ctx, $order, $extra),
            default => $this->purchase($ctx, $order),
        };
    }

    /**
     * A plan's purchase: its checkout with the name, the code and the gifts the order asked for, so paying it finds that
     * very order.
     */
    private function purchase(Context $ctx, Order $order): void
    {
        $at = self::serverCallback((int) $order->plan_id, (int) $order->server_id);
        $this->screen->keepOrderName($ctx, $at, $order->client_name);
        $this->screen->keepOrderCode($ctx, $at, $order);
        $this->screen->keepOrderGifts($ctx, $at, $order);
        $this->checkout($ctx, (int) $order->plan_id, (int) $order->server_id);
    }

    /**
     * The customer's renewal `$orderId` when it was paid and went to their wallet instead of renewing (cancelled at its
     * delivery: a renewal ahead its checkout did not show, Subscriptions\Exceptions\RenewalAheadUnseenException) — told
     * by its reason, or by its payment marked so (Payment::notRenewed()), whatever words its order keeps (a free one's);
     * null for any other order.
     */
    private static function toWallet(int $userId, int $orderId): ?Order
    {
        return Order::query()
            ->where('user_id', $userId)
            ->where('type', OrderType::Renewal->value)
            ->where('status', OrderStatus::Cancelled->value)
            ->where(static fn(Builder $landed) => $landed
                ->where('notes', RenewalAheadUnseenException::REASON)
                ->orWhereHas('payments', static fn(Builder $paid) => $paid->whereNotNull('invoice->not_renewed')))
            ->whereNotNull('subscription_id')
            ->find($orderId);
    }

    /**
     * A renewal's checkout by the order's method on the order's plan — another than the service's own for a renewal onto
     * another plan, the one picked for a service without a plan —, with its code, unless its service went meanwhile.
     */
    private function renewal(Context $ctx, Order $order): void
    {
        $subscription = $this->services->find($ctx, (int) $order->subscription_id);
        if ($subscription !== null) {
            $this->renewals->checkout($ctx, $subscription, planId: (int) $order->plan_id, method: $order->renewal_method, reopened: $order);
        }
    }

    /** An extra's checkout for as much as the order buys, with its code, unless its service went meanwhile. */
    private function extra(Context $ctx, Order $order, ExtraKind $kind): void
    {
        $subscription = $this->services->find($ctx, (int) $order->subscription_id);
        if ($subscription !== null) {
            $quantity = $kind->quantityOf($order);
            $this->screen->keepOrderCode($ctx, ExtrasHandler::checkoutCallback($subscription->id, $kind, $quantity), $order);
            $this->extras->checkout($ctx, $subscription, $kind, $quantity);
        }
    }

    /**
     * The plan and server picked, while the plan is still bought (Plan::purchasable(): a plan only renewed since is gone
     * from the purchase lists, an old button of it too) and sells there now; null once the customer was told otherwise
     * (unsold()).
     *
     * @return array{Plan, Server}|null
     */
    private function choice(Context $ctx, int $planId, int $serverId): ?array
    {
        $plan = Plan::purchasable()->find($planId);
        if ($plan === null) {
            $this->stop($ctx, $this->texts->get(BotText::PlanGone));

            return null;
        }
        $paused = $this->currencies->planRefusal($plan);
        try {
            $server = $paused === null && $this->selector->covers($plan) ? $this->selector->resolve($plan, $serverId)['server'] : null;
        } catch (NoServerAvailableException) {
            $server = null;
        }
        if ($server === null) {
            $this->stop($ctx, $this->unsold($paused), $plan);

            return null;
        }

        return [$plan, $server];
    }

    /**
     * Why a plan sells nowhere now, for a message: its currency does not (`$paused`, in its words), nothing is sold (an
     * agent's shop whose selling is suspended), or no server can.
     */
    private function unsold(?DomainRuleException $paused): string
    {
        return match (true) {
            $paused !== null => PlainWording::html($paused->getMessage()),
            !CurrentBot::get()->sells() => $this->texts->get(BotText::SellingPaused),
            default => $this->texts->get(BotText::PlanNoServer),
        };
    }

    /** `$text` in place of the screen with «بازگشت» to the list `$plan` came from (null: gone), whatever step the chat was at left. */
    private function stop(Context $ctx, string $text, ?Plan $plan = null): void
    {
        $ctx->session->clear();
        $ctx->edit($text, ['reply_markup' => $this->buttons->backOnly($this->listOf($plan))]);
    }

    /** The list the plan came from: its category (or «سایر پلن‌ها») when the shop has categories, else the plan list. */
    private function listOf(?Plan $plan): string
    {
        if ($plan === null || !$this->categories->isGrouped()) {
            return MainMenu::PLANS;
        }

        return MenuHandler::categoryCallback($plan->category !== null && $plan->category->is_active ? $plan->category->id : null);
    }
}
