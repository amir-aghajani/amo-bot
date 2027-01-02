<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\DTO\CustomPrice;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Catalog\Services\PlanCategoryService;
use App\Modules\Catalog\Services\SellingCurrencies;
use App\Modules\Discounts\Exceptions\DiscountCodeRefusedException;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\RenewalUnderWayException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Services\GiftPromises;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Subscriptions\DTO\RenewalPreview;
use App\Modules\Subscriptions\DTO\RenewalReplaces;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\RenewalRefusal;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Texts\PlainWording;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Telegram\Update\CallbackData;
use App\Support\Money;
use App\Support\Persian;
use Illuminate\Database\Eloquent\Collection;

/**
 * «♻️ تمدید سرویس»: one of the customer's services renewed through the shared checkout — on its own plan or, while the
 * shop lets plans change on renewal (CustomerRenewal::planChange()), «🔁 تمدید با پلن دیگر» under that checkout: another
 * plan of its server sold on its inbounds, picked as a service without a plan picks one; or, a service without one
 * (CustomerRenewal::picksPlan(): claimed by its link, or built) — or one whose own plan renews it no more while another
 * does —, on a plan the customer picks among those on sale on its server (CustomerRenewal::choices()), which the renewal
 * makes the service's plan — or, while the builder is offered (CustomerRenewal::buildable()), with a package they build:
 * «🛠 تمدید با سرویس دلخواه» beside the plans leads through the builder's steps (CustomServiceHandler, `custom:r:…`) to
 * this checkout of it (checkout()/pay() with `$built`):
 *   renew:{service}:{from}                            → the checkout, with the service as the renewal would leave it
 *                                                       (CustomerRenewal::preview(), the website's too); `from` is where
 *                                                       «بازگشت» goes: 0 the service's screen, n page n of the menu's
 *                                                       renewals list. A service without a plan gets the plans to pick
 *                                                       instead — their categories first, when they are in several
 *   renew:{service}:{from}:p:{page}                   → that page of the plans (or categories) to pick, past one
 *                                                       keyboard's worth — for a service with a plan, «🔁 تمدید با پلن
 *                                                       دیگر» (page 1 too: its checkout is renew:{service}:{from})
 *   renew:{service}:{from}:c:{category}[:{page}]      → the plans to pick of that category (0: «سایر پلن‌ها»), at that
 *                                                       page
 *   renew:{service}:{from}:0:{plan}[:{method}]       → the checkout on the plan picked (0: its own), by the method
 *   renew:{service}:{from}:{pay}:{plan}:{method}:{seen}[:{gifts}] → pay: the renewal ordered now, or the open one
 *                                                       found; `{gifts}` is what the checkout showed it brings
 *                                                       (CheckoutScreen::giftsArg())
 * `{method}` is a renewal method's place among RenewalMethod's cases (CallbackData::place()), left out for «تمدید پلن
 * فعلی». While the shop offers more than one, the checkout has a button per method, the one it is drawn by marked: a
 * checkout that names none starts on the first offered, a pay button that names none renews by extend (as every button
 * drawn before methods did). Carried in the buttons rather than the chat's session, the method a pay button renews by
 * is always the one its checkout showed — another checkout opened meanwhile cannot change it —, and a discount code
 * redraw keeps it; the code itself is kept for the checkout whatever its method, so switching the method keeps the
 * code. A pay button of a method the shop no longer offers shows the checkout as it is now instead.
 *
 * A renewal replaces the renewals of the service whose period has not begun (CustomerRenewal::replaces()): its checkout
 * says so under whatever its wording is (RenewalReplaces, a message the admin cannot empty — a blank one stored anyhow is
 * the shop's own wording: BotTexts), and a checkout on another plan than the one those leave it on says «پلن: A ← B»
 * (RenewPlanChange), as its delivery records it. `{seen}` is the fingerprint of what the checkout showed replaced (`-` for
 * nothing, as for a button drawn before buttons carried one): as the order is opened it must still be what a renewal now
 * replaces — the order keeps those as seen, so its delivery replaces nothing else —, else nothing is ordered, a popup says
 * it changed (RenewalChanged) and the checkout is drawn again as it is now.
 *
 * Opened from the service's screen, the menu's list and a payment reminder. A service that may not be renewed now — or
 * not yet, its renewal window closed (CustomerRenewal::window()): the popup says from when —, whose renewal is already
 * under way, or without a plan and neither a plan on sale to pick nor the builder, gets a popup saying so — a message, for
 * an amount typed at the builder's step — and nothing is ordered. An agent's shop whose selling is suspended says so in
 * place of the screen, as everywhere it sells.
 */
final class RenewalHandler implements Handler, RedrawableCheckout
{
    public const PREFIX = 'renew:';

    /** `renew:{service}:{from}:p:{page}`: that page of the plans (or categories) to pick. */
    private const PAGE = 'p';

    /** `renew:{service}:{from}:c:{category}[:{page}]`: the plans of one category to pick among. */
    private const CATEGORY = 'c';

    /** A pay button's `{seen}` for a checkout that replaces nothing. */
    private const NOTHING_AHEAD = '-';

    public function __construct(
        private readonly CustomerRenewal $renewals,
        private readonly PlanCategoryService $categories,
        private readonly OrderService $orders,
        private readonly Pricing $pricing,
        private readonly CheckoutScreen $screen,
        private readonly CustomerServices $services,
        private readonly ExtrasHandler $extras,
        private readonly ServiceCard $card,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
        private readonly PriceDisplay $prices,
        private readonly SellingCurrencies $currencies,
        private readonly GiftPromises $promises,
    ) {}

    /**
     * The renewal's checkout, opened from the service's screen (`$from` 0) or from that page of the menu's list — on the
     * plan `$planId` picked (0: its own plan, or the plans to pick), by `$method` (null: the first the shop offers).
     */
    public static function checkoutCallback(int $subscriptionId, int $from = 0, int $planId = 0, ?RenewalMethod $method = null): string
    {
        return self::callback($subscriptionId, $from, 0, $planId, $method);
    }

    /**
     * The button of the renewal's checkout on the plan `$planId` picked (0: its own) by `$method` paying with the way to
     * pay `$wayId`, its checkout having shown the renewals ahead of the fingerprint `$seen` replaced ('' for none) and the
     * gifts `$gifts` brought (CheckoutScreen::giftsArg(); null for none).
     */
    public static function payCallback(int $subscriptionId, int $from, int $wayId, int $planId = 0, ?RenewalMethod $method = null, string $seen = '', ?string $gifts = null): string
    {
        return self::callback($subscriptionId, $from, $wayId, $planId, $method, $seen, $gifts);
    }

    /** The plans of a category (0: «سایر پلن‌ها») a service picks among, at that page of them. */
    public static function categoryCallback(int $subscriptionId, int $from, int $categoryId, int $page = 1): string
    {
        return CallbackData::build(self::PREFIX, $subscriptionId, $from, self::CATEGORY, $categoryId, ...$page > 1 ? [$page] : []);
    }

    /**
     * The plans the service picks among (or their categories), at that page: a service without a plan's first page is its
     * checkout (renew:{service}:{from}, which shows them); one with a plan's is «🔁 تمدید با پلن دیگر».
     */
    public static function pickerCallback(Subscription $subscription, int $from, int $page = 1): string
    {
        return CustomerRenewal::picksPlan($subscription) && $page <= 1
            ? self::checkoutCallback($subscription->id, $from)
            : CallbackData::build(self::PREFIX, $subscription->id, $from, self::PAGE, max(1, $page));
    }

    /** The fingerprint of what a checkout replaces as its pay buttons carry it: `-` for nothing. */
    public static function fingerprintArg(string $fingerprint): string
    {
        return $fingerprint === '' ? self::NOTHING_AHEAD : $fingerprint;
    }

    /**
     * The fingerprint a pay button carries (fingerprintArg()): '' for nothing replaced — and for a button drawn before
     * buttons carried one (`$arg` null), which showed nothing replaced.
     */
    public static function fingerprintNamed(?string $arg): string
    {
        return $arg === null || $arg === self::NOTHING_AHEAD ? '' : $arg;
    }

    public function handle(Context $ctx): void
    {
        $args = $ctx->update->callbackArgs(self::PREFIX) ?? [];
        $from = max(0, (int) ($args[1] ?? 0));
        $subscription = $this->service($ctx, (int) ($args[0] ?? 0), $from);
        if ($subscription === null) {
            return;
        }
        if (($args[2] ?? null) === self::PAGE) {
            $this->pick($ctx, $subscription, $from, (int) ($args[3] ?? 1));

            return;
        }
        if (($args[2] ?? null) === self::CATEGORY) {
            $this->pick($ctx, $subscription, $from, (int) ($args[4] ?? 1), (int) ($args[3] ?? 0));

            return;
        }

        $pay = (int) ($args[2] ?? 0);
        $planId = (int) ($args[3] ?? 0);
        $method = self::methodNamed((int) ($args[4] ?? 0));
        // A pay button of a plan its checkout picked — or changed to — that is the service's own since (a tap of that very
        // button paid it a moment ago, or it was renewed on it elsewhere) pays as its own plan's button does: the wallet
        // pays only the checkout on screen at the price it showed (CheckoutScreen::buy()), so a second tap is told the
        // checkout was paid, and one priced otherwise now is drawn again first; a renewal ahead since redraws it (`{seen}`).
        $pay > 0
            ? $this->pay($ctx, $subscription, $from, $pay, $method ?? RenewalMethod::Extend, $planId, seen: self::fingerprintNamed($args[5] ?? null), gifts: $args[6] ?? null)
            : $this->checkout($ctx, $subscription, $from, planId: $planId, method: $method);
    }

    /** The checkout `renew:{service}:{from}[:0:{plan}[:{method}]]` drawn again, for Checkouts. */
    public function drawCheckout(Context $ctx, array $args, ?string $code = null, ?int $gift = null): void
    {
        $from = max(0, (int) ($args[1] ?? 0));
        $subscription = $this->service($ctx, (int) $args[0], $from);
        if ($subscription !== null) {
            $this->checkout($ctx, $subscription, $from, $code, (int) ($args[3] ?? 0), self::methodNamed((int) ($args[4] ?? 0)), gift: $gift);
        }
    }

    /** A renewal makes no new service: none, for Checkouts. */
    public function serverOf(array $args): ?int
    {
        return null;
    }

    /**
     * The customer's service, «بازگشت» leading where the renewal was opened from (`$from`: 0 the service's screen, n page
     * n of the menu's renewals list) when it is not there.
     */
    public function service(Context $ctx, int $id, int $from): ?Subscription
    {
        return $this->services->find($ctx, $id, $from > 0 ? MenuHandler::renewalsCallback($from) : null);
    }

    /** A renewal method as callbacks carry it (CallbackData::place()); 0 for none, and for extend. */
    public static function methodArg(?RenewalMethod $method): int
    {
        // Extend is 0: every button drawn before there were methods renews by it.
        return $method === RenewalMethod::Extend ? 0 : CallbackData::place($method);
    }

    /** The method a callback names by its place (methodArg()); null for none (0, or no such place). */
    public static function methodNamed(int $place): ?RenewalMethod
    {
        return CallbackData::caseAt(RenewalMethod::class, $place);
    }

    /**
     * The renewal's checkout: what it renews with — the plan, or the package `$built` — its term and traffic, the
     * customer's price, the service as the renewal would leave it by `$method` (and what of the current period's traffic
     * expires), the price's discount lines, the gifts it brings at that price — the days, traffic and devices of them
     * counted in the service it leaves —, when the shop removes the service unless it is renewed, the plan's note, the
     * ways to pay, and — while the shop offers more than one — a button per method. A method it does not offer (null
     * among them) is its first. Under whatever the checkout's wording says, by code: «پلن: A ← B» on a plan other than
     * the one the renewals it replaces leave the service on (RenewPlanChange, planChange()), and what the renewal replaces
     * (RenewalReplaces) — the warning never rests on a variable of the checkout's. On the service's own plan, while it may
     * change plans (CustomerRenewal::planChange()), «🔁 تمدید با پلن دیگر» leads to the plans to pick. From the menu's list
     * it also offers the service's extras: the way to a service whose traffic or time ran out, which «سرویس‌های من» does
     * not list. A service without a plan (or whose own plan renews it no more) gets the plans to pick — `$category`'s when
     * it names one, at `$page` of them (plans()) — until `$planId` is one of them or a package is built; one with a plan
     * is checked out on `$planId` (0: its own). «بازگشت» leads to the plans picked among (pickedAmong()), or to the
     * builder's days for a package built. Drawn for the unpaid order `$reopened` («پرداخت دوباره»), it keeps that order's
     * discount code and gifts picked first (CheckoutScreen::keepOrderCode(), keepOrderGifts()); `$gift` is one just picked
     * of an offer that lets them choose, and `$tapped` what the pay button it answers carried of the gifts
     * (CheckoutScreen::sayGiftsMoved()).
     *
     * @throws DiscountCodeRefusedException when `$typed` does not hold
     */
    public function checkout(Context $ctx, Subscription $subscription, int $from = 0, ?string $typed = null, int $planId = 0, ?RenewalMethod $method = null, ?CustomPrice $built = null, int $page = 1, ?int $category = null, ?Order $reopened = null, ?int $gift = null, ?string $tapped = null): void
    {
        $method = $this->renewals->resolveMethod($method) ?? $this->renewals->methods()[0];
        $preview = $this->preview($ctx, $subscription, $from, $built ?? $planId, $method, $page, $category);
        if ($preview === null) {
            return;
        }
        // What is kept for it is kept whatever its method.
        $at = self::checkoutOf($subscription, $from, $preview);
        if ($reopened !== null) {
            $this->screen->keepOrderCode($ctx, $at, $reopened);
            $this->screen->keepOrderGifts($ctx, $at, $reopened);
        }

        $with = $preview->with;
        [$quote, $dropped] = $this->screen->quote($ctx, $at, $this->price($subscription, $preview), $typed);
        $promise = $preview->gifts;
        if ($with instanceof Plan && $quote->code !== null && !$promise->isEmpty()) {
            // A percent of what is paid is of the price with the code.
            $promise = $this->promises->renewal($ctx->user, $subscription, $with, $quote, replaces: $preview->replaces);
        }
        $promise = $this->screen->picked($ctx, $at, $promise, $gift);
        if (GiftPromise::terms($promise->certain()) !== GiftPromise::terms($preview->gifts->certain())) {
            // Another gift than the first at the plan's own price — picked, or the first at the price with the code — leaves
            // the service otherwise.
            $preview = $this->preview($ctx, $subscription, $from, $built ?? $planId, $method, $page, $category, CheckoutScreen::asShown($promise));
            if ($preview === null) {
                return;
            }
        }
        $this->screen->sayGiftsMoved($ctx, $at, $tapped, $promise);
        $shown = $this->screen->giftsArg($ctx, $at, $promise);
        $values = $this->card->values($preview->after);
        $text = $this->texts->render(BotText::RenewCheckout, [
            'client' => $subscription->shownAs(),
            'plan' => $with instanceof Plan ? PremiumText::plan($with) : Order::builtName($with->gb, $with->days),
            'duration' => Messages::duration($preview->package->hours),
            'traffic' => Messages::traffic($preview->package->bytes),
            'devices' => ServiceCard::devicesAfter($preview->after),
            'devices_from' => $this->card->devicesFrom($preview->after),
            'amount' => $this->prices->messages()->format($quote->amount()),
            'expires' => $values['expires'],
            'remaining' => $values['remaining'],
            'leftover' => $this->card->periodNote($preview->after),
        ]);
        // The removal line goes under the discount and gift lines: they belong with the price. Then, whatever the wording
        // says, the plan it changes to and — last, over the ways to pay — what it replaces.
        $text = BotTexts::paragraphs($this->screen->withGifts($this->screen->priced($text, $quote, $dropped), $promise), $this->card->removal($subscription));
        $text = BotTexts::paragraphs(
            $with instanceof Plan ? $this->screen->withNote($text, $with) : $text,
            $this->planChange($preview),
            $this->replacing($preview->replaces),
        );

        $back = match (true) {
            $with instanceof CustomPrice => CustomServiceHandler::renewalDaysCallback($subscription->id, $from, $with->gb),
            self::picked($subscription, $with) > 0 => $this->pickedAmong($subscription, $from, $with),
            default => $this->backFrom($subscription, $from),
        };
        $own = $with instanceof Plan && !CustomerRenewal::picksPlan($subscription) && $with->id === (int) $subscription->plan_id;
        $this->screen->show(
            $ctx,
            $text,
            OrderType::Renewal,
            $quote->amount(),
            static fn(PaymentMethod $way): string => self::payOf($subscription, $from, $preview, $way, $shown),
            $back,
            self::checkoutOf($subscription, $from, $preview, $method),
            $from > 0 ? $this->extras->buttons($subscription) : [],
            free: !Money::isPositive($quote->amount()),
            quote: $quote,
            choices: $this->methodButtons($subscription, $from, $preview),
            also: $own && $this->renewals->planChange($subscription)
                ? [InlineKeyboard::callback($this->texts->get(BotText::RenewOtherPlan), self::pickerCallback($subscription, $from))]
                : [],
            gifts: $promise,
        );
    }

    /**
     * A way to pay picked: the renewal by `$method` — on the plan `$planId` picked (0: its own), or with the package
     * `$built` — ordered (or the open one found) and paid, unless one is under way already. Its checkout showed the
     * renewals ahead of the fingerprint `$seen` replaced: still what it replaces as the order is opened, the order keeps
     * them as seen (OrderService::openPreviewed()); else nothing is ordered — a popup says it changed (RenewalChanged:
     * a renewal of it delivered meanwhile, or one ahead begun) and the checkout is drawn as it is now. So are the gifts it
     * showed (`$gifts`, CheckoutScreen::giftsAsked()). A method the shop no longer offers, or a way to pay switched off
     * since, draws it again too, to be seen before anything is paid; a service given away or gone meanwhile is said so
     * (CustomerServices::movedOn()). A renewal paid that went to the wallet instead is said so in place of the checkout,
     * with the way to the service (CheckoutScreen::toWallet()).
     */
    public function pay(Context $ctx, Subscription $subscription, int $from, int $wayId, RenewalMethod $method, int $planId = 0, ?CustomPrice $built = null, string $seen = '', ?string $gifts = null): void
    {
        $redraw = fn() => $this->checkout($ctx, $subscription, $from, planId: $planId, method: $method, built: $built, tapped: $gifts ?? '');
        if ($this->renewals->resolveMethod($method) === null) {
            $redraw();

            return;
        }
        $preview = $this->preview($ctx, $subscription, $from, $built ?? $planId, $method);
        if ($preview === null) {
            return;
        }
        $replaces = $preview->replaces;
        $at = self::checkoutOf($subscription, $from, $preview);

        try {
            $this->screen->pay(
                $ctx,
                $wayId,
                OrderType::Renewal,
                self::checkoutOf($subscription, $from, $preview, $method),
                $this->price($subscription, $preview),
                // Asked as the order is opened — after the wallet's hold on the checkout, so a second tap of a checkout just
                // paid is told so, not that it changed —, of the preview and of the renewals ahead at that moment.
                fn(?OrderKey $key, Quote $quote): Order => $replaces->fingerprint === $seen && $this->renewals->fingerprint($subscription) === $seen
                    ? $this->orders->openPreviewed($ctx->user, $subscription, $preview, $key, $quote, $replaces->orders === [] ? null : $replaces->ids(), $this->screen->giftsAsked($ctx, $at, $gifts))
                    : throw new RenewalChangedException(),
                $redraw,
                codeFor: $at,
                service: $subscription->id,
            );
        } catch (RenewalChangedException) {
            $ctx->answer($this->texts->get(BotText::RenewalChanged), alert: true);
            $redraw();
        } catch (RenewalUnderWayException) {
            // Another tap, or the automatic renewal, started one in the same moment.
            $this->refuse($ctx, $subscription, $from, $this->texts->get(BotText::RenewUnderWay));
        } catch (ValidationException $e) {
            // Given away or gone since the checkout was drawn: nothing ordered.
            $this->services->movedOn($ctx, $e, $from > 0 ? MenuHandler::renewalsCallback($from) : null);
        }
    }

    /**
     * `renew:{service}:{from}:p:…` / `:c:…`: the plans to pick (plans()). A service without a plan is judged as its
     * checkout is (it picks there); one with a plan picks while it may be renewed now onto another plan as well as its
     * own — otherwise its checkout as it is now, which says why not (or picks, its own plan renewing it no more).
     */
    private function pick(Context $ctx, Subscription $subscription, int $from, int $page, ?int $category = null): void
    {
        if (!CustomerRenewal::picksPlan($subscription) && $this->renewals->refusal($subscription) === null && $this->renewals->planChange($subscription)) {
            $this->plans($ctx, $subscription, $from, $page, $category);

            return;
        }
        $this->checkout($ctx, $subscription, $from, page: $page, category: $category);
    }

    /**
     * The plans the service may be renewed on now (CustomerRenewal::choices()) — a service without a plan's, those on sale
     * on its server; one with a plan's, its own first, marked («پلن فعلی»: RenewCurrentPlan), then those of its server
     * sold on its inbounds —, filed under their categories as «خرید اشتراک» files them (PlanCategoryService::group()).
     * Plans in more than one category start with a button per category, and `$category` (0 «سایر پلن‌ها») is that one's
     * plans (category()) — or, none of them in it any more, the categories again; plans in one are listed at once
     * (planButtons()). Either list is at `$page` of it, paged past one keyboard's worth. Under it «🛠 تمدید با سرویس
     * دلخواه» while the builder is offered (CustomerRenewal::buildable(): a service without a plan) — alone when no plan
     * is on sale there —, the extras of a service opened from the menu's list, and «بازگشت»: to the checkout on its own
     * plan, for one whose own plan renews it, else where its checkout's would lead; with nothing to pick (gone since its
     * refusal was asked), RenewNoPlans (RenewUnavailable for a service with a plan). A plan's currency that stands in the
     * way (`$paused`: its words, refused()) is said under the list's text — or in place of those, with nothing to pick.
     * Showing it leaves whatever step the chat was at.
     */
    private function plans(Context $ctx, Subscription $subscription, int $from, int $page, ?int $category = null, ?string $paused = null): void
    {
        $choices = $this->renewals->choices($subscription);
        $builds = $this->renewals->buildable($subscription);
        $picks = CustomerRenewal::picksPlan($subscription);
        if ($choices->isEmpty() && !$builds) {
            $this->refuse($ctx, $subscription, $from, $paused ?? $this->texts->get($picks ? BotText::RenewNoPlans : BotText::RenewUnavailable));

            return;
        }

        $groups = $this->categories->group($choices);
        $grouped = count($groups) > 1;
        if ($grouped && $category !== null) {
            foreach ($groups as $group) {
                if (($group['category']->id ?? 0) === $category) {
                    $this->category($ctx, $subscription, $from, $group['category'], $group['plans'], $page);

                    return;
                }
            }
        }

        if ($grouped) {
            [$shown, $page, $pages] = Buttons::slice($groups, $page);
            $buttons = array_map(fn(array $group): array => InlineKeyboard::callback(
                $group['category'] === null ? $this->texts->get(BotText::CategoryOther) : PremiumText::category($group['category'])->text,
                self::categoryCallback($subscription->id, $from, $group['category']->id ?? 0),
            ), $shown);
            $keyboard = InlineKeyboard::make()->grid($buttons, 1);
        } else {
            [$shown, $page, $pages] = Buttons::slice($choices->values()->all(), $page);
            $keyboard = InlineKeyboard::make()->flow($this->planButtons($ctx, $subscription, $from, $shown));
        }
        $text = $this->buttons->paged(
            $keyboard,
            BotTexts::paragraphs($this->texts->render(BotText::RenewPickPlan, ['client' => $subscription->shownAs()]), PlainWording::html((string) $paused)),
            $page,
            $pages,
            static fn(int $at): string => self::pickerCallback($subscription, $from, $at),
        );
        // Its own plan first among them: it renews on it, whose checkout this list was opened from.
        $ownRenews = !$picks && $choices->first()?->id === (int) $subscription->plan_id;
        $keyboard
            ->row(...$builds ? [InlineKeyboard::callback($this->texts->get(BotText::CustomRenewButton), CustomServiceHandler::renewalCallback($subscription->id, $from), 'primary')] : [])
            ->row(...$from > 0 ? $this->extras->buttons($subscription) : [])
            ->row($this->buttons->back($ownRenews ? self::checkoutCallback($subscription->id, $from) : $this->backFrom($subscription, $from)));

        $ctx->session->clear();
        $ctx->edit($text, ['reply_markup' => $keyboard->build()]);
    }

    /**
     * One category's plans among those the service picks (plans()), at `$page` of them, with «بازگشت» to the
     * categories.
     *
     * @param Collection<int, Plan> $plans
     */
    private function category(Context $ctx, Subscription $subscription, int $from, ?PlanCategory $category, Collection $plans, int $page): void
    {
        [$shown, $page, $pages] = Buttons::slice($plans->all(), $page);
        $keyboard = InlineKeyboard::make()->flow($this->planButtons($ctx, $subscription, $from, $shown));
        $text = $this->buttons->paged(
            $keyboard,
            $this->texts->render(BotText::RenewCategoryPlans, [
                'client' => $subscription->shownAs(),
                'category' => $category === null ? $this->texts->inMessage(BotText::CategoryOther) : PremiumText::category($category),
            ]),
            $page,
            $pages,
            static fn(int $at): string => self::categoryCallback($subscription->id, $from, $category->id ?? 0, $at),
        );
        $keyboard->row($this->buttons->back(self::pickerCallback($subscription, $from)));

        $ctx->session->clear();
        $ctx->edit($text, ['reply_markup' => $keyboard->build()]);
    }

    /**
     * A button per plan of `$plans`, each at the customer's renewal price (asked once for them all) in the plan's own
     * colour and row (Buttons::plan()), marked when renewing on it brings a gift, opening the checkout on it — the service's
     * own plan worded as such (RenewCurrentPlan).
     *
     * @param list<Plan> $plans
     * @return list<array{array<string, mixed>, int}>
     */
    private function planButtons(Context $ctx, Subscription $subscription, int $from, array $plans): array
    {
        $quotes = $this->pricing->renewalOffers($ctx->user, ...$plans);
        $promises = $this->promises->renewals($ctx->user, $subscription, $plans, $quotes);
        $style = $this->prices->buttons();

        return array_map(fn(Plan $plan): array => $this->buttons->plan(
            $plan,
            $quotes[$plan->id]->amount(),
            self::checkoutCallback($subscription->id, $from, self::picked($subscription, $plan)),
            $style,
            self::picked($subscription, $plan) === 0 ? BotText::RenewCurrentPlan : BotText::PlanButton,
            !$promises[$plan->id]->isEmpty(),
        ), $plans);
    }

    /**
     * «بازگشت» from the checkout on a plan picked: the plans it was picked among — while the shop files plans under
     * categories, its category's (or «سایر پلن‌ها»'s), which plans() shows as the whole list when they are in one.
     */
    private function pickedAmong(Subscription $subscription, int $from, Plan $plan): string
    {
        if (!$this->categories->isGrouped()) {
            return self::pickerCallback($subscription, $from);
        }

        // Its category while switched on; «سایر پلن‌ها» otherwise.
        $listed = $plan->category_id === null ? null : PlanCategory::active()->find($plan->category_id);

        return self::categoryCallback($subscription->id, $from, $listed->id ?? 0);
    }

    /**
     * A button per method the shop offers, each redrawing the checkout by it, the one `$preview` is drawn by marked;
     * none while it offers one.
     *
     * @return list<array<string, mixed>>
     */
    private function methodButtons(Subscription $subscription, int $from, RenewalPreview $preview): array
    {
        if (count($preview->methods) < 2) {
            return [];
        }

        return array_map(fn(RenewalMethod $method): array => InlineKeyboard::callback(
            $this->texts->render($method === $preview->method ? BotText::RenewMethodChosen : BotText::RenewMethodButton, ['method' => $method->label()]),
            self::checkoutOf($subscription, $from, $preview, $method),
        ), $preview->methods);
    }

    /**
     * «پلن: A ← B» (RenewPlanChange) for a renewal onto a plan other than the one the renewals it replaces leave the
     * service on (`$preview->after`, as its delivery records `plan_was`) — the service's plan as it reads now, unless a
     * renewal ahead moved it; empty otherwise — that plan, a service without one, a package built, or a plan before gone.
     */
    private function planChange(RenewalPreview $preview): Html|string
    {
        $with = $preview->with;
        $was = $preview->after->plan_id === null ? null : (int) $preview->after->plan_id;
        if (!$with instanceof Plan || $was === null || $was === $with->id) {
            return '';
        }
        $before = Plan::query()->find($was);

        return $before === null ? '' : $this->texts->part(BotText::RenewPlanChange, ['plan_was' => PremiumText::plan($before), 'plan' => PremiumText::plan($with)]);
    }

    /**
     * The warning that the renewal replaces the renewals ahead `$replaces` — their plans and what they give, their money
     * not returned (RenewalReplaces) —; empty when it replaces none.
     */
    private function replacing(RenewalReplaces $replaces): string
    {
        if ($replaces->orders === []) {
            return '';
        }

        return $this->texts->render(BotText::RenewalReplaces, [
            'count' => Persian::number(count($replaces->orders)),
            'plans' => self::plansOf($replaces->orders),
            'replaced' => self::given($replaces->hours, $replaces->takenBytes()),
        ]);
    }

    /**
     * The plans of renewals, each once, as the bot writes a plan's name (PremiumText) — a package built by its GB and days
     * —, joined by «،».
     *
     * @param list<Order> $orders
     */
    public static function plansOf(array $orders): Html
    {
        $names = [];
        foreach ($orders as $order) {
            $name = $order->plan !== null ? PlainWording::html(PremiumText::plan($order->plan)->inLine()) : htmlspecialchars($order->packageName() ?? '—');
            $names[$name] = true;
        }

        return Html::of(implode('، ', array_keys($names)));
    }

    /** What renewals gave a service, in words — «۳۰ روز و ۳۰ گیگابایت» —, either left out when nothing; «—» for neither. */
    private static function given(int $hours, int $bytes): string
    {
        $words = array_filter([$hours > 0 ? Messages::duration($hours) : '', $bytes > 0 ? Messages::bytes($bytes) : '']);

        return $words === [] ? '—' : implode(' و ', $words);
    }

    /** @return \Closure(?string): Quote The renewal's price for the customer with a given discount code. */
    private function price(Subscription $subscription, RenewalPreview $preview): \Closure
    {
        return fn(?string $code): Quote => $this->renewals->priced($subscription, $preview, $code);
    }

    /** Where the renewal was opened from: that page of the menu's list, or the service's screen. */
    private function backFrom(Subscription $subscription, int $from): string
    {
        return $from > 0 ? MenuHandler::renewalsCallback($from) : SubscriptionHandler::serviceCallback($subscription->id);
    }

    /**
     * The renewal before it is paid by `$method`, on the service's own plan, on the plan `$with` picks among its choices
     * or with the package `$with` builds (CustomerRenewal::preview()); null once the customer was shown why not
     * (refused(): for one that picks, the plans to pick — `$category`'s, at `$page` —; a renewal that would end the
     * service past the last day the shop keeps, that refusal). `$gifts`: those picked at its checkout.
     */
    private function preview(Context $ctx, Subscription $subscription, int $from, int|CustomPrice $with, RenewalMethod $method, int $page = 1, ?int $category = null, ?GiftAsk $gifts = null): ?RenewalPreview
    {
        $with = $with === 0 ? null : $with;
        try {
            $preview = $this->renewals->preview($subscription, $with, $method, $gifts);
        } catch (TermTooLongException $e) {
            $this->refuse($ctx, $subscription, $from, $e->getMessage());

            return null;
        }
        if ($preview === null) {
            $this->refused($ctx, $subscription, $from, $this->renewals->refusal($subscription, $with, $method), $page, $category, $this->paused($subscription, $with));
        }

        return $preview;
    }

    /**
     * Why the service has no checkout (CustomerRenewal::refusal()), in the bot's words (refuse()): its server's services
     * frozen, or its renewals closed, its window closed — from when —, a renewal of it under way (its receipt with
     * support, or paid and being delivered), or nothing it may be renewed with now; an agent's shop whose selling is
     * suspended says so in place of the screen (CheckoutScreen::paused()). A service that names nothing it may pick gets
     * the plans (and the builder) to pick instead — `$category`'s, at `$page` (plans()); a plan named it may not be
     * renewed on, the plans as they are now — or, a service with a plan that may not change plans now, the checkout on
     * its own. Where the plan's currency is what stands in the way (`$paused`, paused()), its words say so: in place of
     * RenewUnavailable, and over the plans to pick. A service the wallet pays as it is used («پرداخت به ازای مصرف») is
     * never renewed: a button of it drawn before — the service's, the menu's list's, a payment reminder's — is told so in
     * MeteredGates' words (UsageRenewRefused).
     */
    private function refused(Context $ctx, Subscription $subscription, int $from, ?RenewalRefusal $why, int $page, ?int $category, ?string $paused = null): void
    {
        match (true) {
            $why !== RenewalRefusal::SellingSuspended && $subscription->isMetered() => $this->refuse($ctx, $subscription, $from, $this->texts->get(BotText::UsageRenewRefused)),
            $why === RenewalRefusal::NotYet => $this->refuse($ctx, $subscription, $from, $this->texts->render(BotText::RenewNotYet, ['opens' => $this->renewals->window($subscription)->when()])),
            $why === RenewalRefusal::UnderWay => $this->refuse($ctx, $subscription, $from, $this->texts->get(BotText::RenewUnderWay)),
            $why === RenewalRefusal::SellingSuspended => $this->screen->paused($ctx, $this->backFrom($subscription, $from)),
            $why === RenewalRefusal::Frozen => $this->refuse($ctx, $subscription, $from, $this->texts->get(BotText::RenewFrozen)),
            $why === RenewalRefusal::Closed => $this->refuse($ctx, $subscription, $from, $this->texts->get(BotText::RenewClosed)),
            $why?->picking() === true, $why === RenewalRefusal::BuilderOff => $this->plans($ctx, $subscription, $from, $page, $category, $paused),
            $why === RenewalRefusal::PlanNotOffered => CustomerRenewal::picksPlan($subscription) || $this->renewals->planChange($subscription)
                ? $this->plans($ctx, $subscription, $from, $page, $category, $paused)
                : $this->checkout($ctx, $subscription, $from),
            $why === RenewalRefusal::NotRenewable => $this->refuse($ctx, $subscription, $from, $paused ?? $this->texts->get(CustomerRenewal::picksPlan($subscription) ? BotText::RenewNoPlans : BotText::RenewUnavailable)),
            // A package named for a service on its own plan (its first renewal made it so): its checkout on that plan.
            $why === RenewalRefusal::RenewsOnItsPlan => $this->checkout($ctx, $subscription, $from),
            default => $this->refuse($ctx, $subscription, $from, $paused ?? $this->texts->get(BotText::RenewUnavailable)),
        };
    }

    /**
     * Why the plan the renewal would be on does not sell now as far as its currency goes — the plan named (`$with`, by id),
     * else the service's own while it would be renewed on it but for that (kept for renewal, no test, running or ended) —,
     * in the customer's words (SellingCurrencies::planRefusal()): what refused() says, with the plans to pick when there
     * are others. Null for any other reason, and for a package built (CustomServiceHandler says its own).
     */
    private function paused(Subscription $subscription, int|CustomPrice|null $with): ?string
    {
        $plan = match (true) {
            $with instanceof CustomPrice => null,
            is_int($with) && $with !== (int) $subscription->plan_id => Plan::query()->find($with),
            default => CustomerRenewal::picksPlan($subscription) ? null : $subscription->plan,
        };
        if ($plan === null || !$plan->for_renewal || $subscription->is_test || !in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Expired], true)) {
            return null;
        }

        return $this->currencies->planRefusal($plan)?->getMessage();
    }

    /**
     * Why nothing is renewed, in a popup on the button tapped — or, for an amount typed at the builder's step (no button
     * to answer), a message with «بازگشت» where the renewal was opened from, the step over (Context::alert()).
     */
    private function refuse(Context $ctx, Subscription $subscription, int $from, string $words): void
    {
        $ctx->alert($words, ['reply_markup' => $this->buttons->backOnly($this->backFrom($subscription, $from))]);
    }

    /**
     * The plan a renewal is on, as its callbacks carry it: 0 for the service's own (a service with a plan, on it), its id
     * for any other — one a service without a plan picked, or another a service with one changes to.
     */
    private static function picked(Subscription $subscription, Plan $plan): int
    {
        return !CustomerRenewal::picksPlan($subscription) && $plan->id === (int) $subscription->plan_id ? 0 : $plan->id;
    }

    /**
     * The checkout of the renewal `$preview` shows, by `$method` — on a plan (`renew:…`), or with a package built
     * (`custom:r:…`, CustomServiceHandler). Without a method, the one a discount code and a gift picked are kept for: the
     * renewal's whatever its method.
     */
    private static function checkoutOf(Subscription $subscription, int $from, RenewalPreview $preview, ?RenewalMethod $method = null): string
    {
        $with = $preview->with;

        return $with instanceof CustomPrice
            ? CustomServiceHandler::renewalCheckoutCallback($subscription->id, $from, $with->gb, $with->days, $method)
            : self::checkoutCallback($subscription->id, $from, self::picked($subscription, $with), $method);
    }

    /**
     * That checkout's button paying with `$way`, by the method `$preview` is drawn by, with what it replaces and the gifts
     * it brings (`$gifts`; a package built brings none).
     */
    private static function payOf(Subscription $subscription, int $from, RenewalPreview $preview, PaymentMethod $way, ?string $gifts): string
    {
        $with = $preview->with;
        $seen = $preview->replaces->fingerprint;

        return $with instanceof CustomPrice
            ? CustomServiceHandler::renewalPayCallback($subscription->id, $from, $with->gb, $with->days, $preview->method, $way->id, $seen)
            : self::payCallback($subscription->id, $from, $way->id, self::picked($subscription, $with), $preview->method, $seen, $gifts);
    }

    /**
     * `renew:{service}:{from}:{pay}:{plan}:{method}`, the arguments left off from the right while they are 0 — or, a pay
     * button's (`$seen` given), all of them, the fingerprint of what its checkout replaces (fingerprintArg()) and the gifts
     * it brings, when it does.
     */
    private static function callback(int $subscriptionId, int $from, int $pay, int $planId, ?RenewalMethod $method, ?string $seen = null, ?string $gifts = null): string
    {
        $args = [$subscriptionId, $from, $pay, $planId, self::methodArg($method)];
        if ($seen !== null) {
            return CallbackData::build(self::PREFIX, ...[...$args, self::fingerprintArg($seen), ...$gifts === null ? [] : [$gifts]]);
        }
        while (count($args) > 2 && end($args) === 0) {
            array_pop($args);
        }

        return CallbackData::build(self::PREFIX, ...$args);
    }
}
