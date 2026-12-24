<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanServer;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Discounts\Enums\CodeState;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Subscriptions\Services\RenewalSettings;
use App\Support\Money;
use App\Support\Persian;
use Illuminate\Database\Eloquent\Collection;

/**
 * What of a gift offer reaches nobody, or costs more than it looks, in words for its owner: a renewal earlier than the
 * shop lets anyone renew, plans that are gone, not sold or not renewed, a gift no plan of the offer can take, a free
 * service no server delivers, wallet credit that gives a plan's whole price back again and again. Never a refusal: an
 * order is promised only what can be given (GiftPromises).
 */
final readonly class GiftWarnings
{
    private const TOO_EARLY = 'تمدید فقط در %1$s روز پایانی سرویس باز می‌شود («آستانه مجاز تمدید» در تنظیمات)؛ تمدید با دست‌کم %2$s روز مانده ممکن نیست و این هدیه به هیچ تمدیدی نمی‌رسد.';
    private const PLANS_GONE = 'هیچ پلنی از پلن‌ها و دسته‌های این هدیه در فروشگاه نیست؛ تا پلن دیگری انتخاب نشود، به هیچ سفارشی نمی‌رسد.';
    private const ONLY_USAGE = 'همه پلن‌های این هدیه «پرداخت به ازای مصرف» هستند و با این پلن‌ها هدیه‌ای نمی‌آید؛ تا پلن دیگری انتخاب نشود، به هیچ سفارشی نمی‌رسد.';
    private const NOT_BOUGHT = 'هیچ‌کدام از پلن‌های این هدیه الان خریده نمی‌شود: پلن غیرفعال است یا «در خرید» آن خاموش است؛ این هدیه به هیچ خریدی نمی‌رسد.';
    private const NOT_RENEWED = 'هیچ‌کدام از پلن‌های این هدیه تمدید نمی‌شود: «در تمدید» آن‌ها خاموش است؛ این هدیه به هیچ تمدیدی نمی‌رسد.';
    private const GIFT_PLAN_GONE = '«%s» به کسی داده نمی‌شود: پلن آن حذف یا از فروش پنهان شده است.';
    private const GIFT_PLAN_NOWHERE = '«%s» به کسی داده نمی‌شود: پلن آن الان روی هیچ سروری قابل فروش نیست؛ سرورهای آن پلن را ببینید.';
    private const NO_PLAN_TAKES = '«%s» به کسی داده نمی‌شود: هیچ‌کدام از پلن‌های این هدیه %s.';
    private const WHOLE_PRICE = 'شارژ کیف پول این هدیه همه پول پلن «%s» را برمی‌گرداند و سقفی برای هر مشتری ندارد؛ مشتری می‌تواند با همان پول بارها بخرد. «حداکثر چند بار برای هر مشتری» یا «فقط خرید اول» جلوی آن را می‌گیرد.';

    public function __construct(
        private RenewalSettings $renewals,
        private ProviderRegistry $providers,
        private ServerSelector $selector,
    ) {}

    /**
     * The warnings of each offer, by its id; one with none is left out, and so is one switched off or ended: nobody waits
     * for it. The offers are one shop's, their gifts and those gifts' plans loaded; the shop's plans and settings are read
     * once for them all.
     *
     * @param Collection<int, GiftOffer> $offers
     * @return array<int, non-empty-list<string>>
     */
    public function of(Collection $offers): array
    {
        $offers = $offers->reject(static fn(GiftOffer $offer): bool => in_array($offer->windowState(), [CodeState::Off, CodeState::Ended], true));
        if ($offers->isEmpty()) {
            return [];
        }
        // An agent's plan its owner keeps from sale is offered nowhere, so no gift comes with it.
        $plans = Plan::query()->where('hidden_by_owner', false)->with('servers.server')->oldest('sort')->oldest('id')->get();
        $opens = $this->opensWithin();
        $free = [];
        foreach ($offers as $offer) {
            foreach ($offer->items as $item) {
                if ($item->kind === GiftKind::Service && $item->plan !== null) {
                    $free[$item->plan->id] = $item->plan;
                }
            }
        }
        $delivered = $this->selector->delivered(new Collection(array_values($free)));

        $all = [];
        foreach ($offers as $offer) {
            $warnings = $this->ofOffer($offer, $plans, $opens, $delivered);
            if ($warnings !== []) {
                $all[$offer->id] = $warnings;
            }
        }

        return $all;
    }

    /**
     * @param Collection<int, Plan> $plans The shop's
     * @param array<int, true> $delivered The gifts' plans a server delivers now, by id (ServerSelector::delivered())
     * @return list<string>
     */
    private function ofOffer(GiftOffer $offer, Collection $plans, ?int $opens, array $delivered): array
    {
        $warnings = [];
        // A renewal opens with that many days left: an offer that wants as many left reaches as few as one that wants more.
        if ($offer->on_renewal && $opens !== null && $offer->early_days !== null && $offer->early_days >= $opens) {
            $warnings[] = sprintf(self::TOO_EARLY, Persian::number($opens), Persian::number($offer->early_days));
        }

        $reached = $plans->filter(static fn(Plan $plan): bool => $offer->takesPlan($plan->id, $plan->category_id));
        if ($reached->isEmpty() && ($offer->plan_ids !== null || $offer->category_ids !== null)) {
            return [...$warnings, self::PLANS_GONE];
        }
        $given = $reached->reject(static fn(Plan $plan): bool => $plan->isUsage());
        if ($reached->isNotEmpty() && $given->isEmpty()) {
            return [...$warnings, self::ONLY_USAGE];
        }
        if ($given->isNotEmpty()) {
            // A plan switched off still renews what was sold on it (CustomerRenewal); one out of renewals does not.
            $bought = $offer->on_purchase && $given->contains(static fn(Plan $plan): bool => $plan->onSale());
            $renewed = $offer->on_renewal && $given->contains(static fn(Plan $plan): bool => $plan->for_renewal);
            if ($offer->on_purchase && !$bought) {
                $warnings[] = self::NOT_BOUGHT;
            }
            if ($offer->on_renewal && !$renewed) {
                $warnings[] = self::NOT_RENEWED;
            }
            if (!$bought && !$renewed) {
                return $warnings;
            }
        }
        foreach ($offer->items as $item) {
            $warning = $this->ofItem($item, $reached, $delivered);
            if ($warning !== null) {
                $warnings[] = $warning;
            }
        }
        $free = $offer->per_user === null && !$offer->first_purchase_only ? $reached->first(static fn(Plan $plan): bool => self::givesPriceBack($offer, $plan)) : null;
        if ($free !== null) {
            $warnings[] = sprintf(self::WHOLE_PRICE, $free->name);
        }

        return array_values(array_unique($warnings));
    }

    /**
     * Within how many days of its end a service can be renewed; null when at any time — also where little traffic left
     * opens a renewal earlier (RenewalSettings::windowPercent()).
     */
    private function opensWithin(): ?int
    {
        $days = $this->renewals->windowDays();

        return $days > 0 && $this->renewals->windowPercent() === 0 ? $days : null;
    }

    /**
     * Why nobody is given the gift; null when some plan of the offer takes it — or the offer reaches no plan yet, a shop
     * that has none.
     *
     * @param Collection<int, Plan> $reached
     * @param array<int, true> $delivered
     */
    private function ofItem(GiftItem $item, Collection $reached, array $delivered): ?string
    {
        if ($item->kind === GiftKind::Service) {
            if ($item->plan === null || $item->plan->hidden_by_owner) {
                return sprintf(self::GIFT_PLAN_GONE, self::named($item));
            }
            // On sale or not, a free service is made while a server takes it (GiftPromises).
            if (!isset($delivered[$item->plan->id])) {
                return sprintf(self::GIFT_PLAN_NOWHERE, self::named($item));
            }
        }
        if ($reached->isEmpty() || $reached->contains(fn(Plan $plan): bool => $this->takes($plan, $item->kind))) {
            return null;
        }

        return sprintf(self::NO_PLAN_TAKES, self::named($item), match ($item->kind) {
            GiftKind::Days => 'زمان محدودی ندارد که بیشتر شود، یا پنل سرورش بسته آماده می‌فروشد',
            GiftKind::Traffic => 'حجم محدودی ندارد که بیشتر شود، یا پنل سرورش بسته آماده می‌فروشد',
            GiftKind::Devices => 'محدودیت کاربر ندارد که بیشتر شود، یا پنل سرورش تعداد کاربر را محدود نمی‌کند',
            GiftKind::Wallet, GiftKind::Service, GiftKind::Code => 'قیمتی ندارد، و سفارش رایگان این هدیه را نمی‌گیرد',
        });
    }

    /**
     * Whether an order of the plan can be given a gift of the kind on some server it is sold on: days, traffic and devices
     * where the plan has a limit to add to and the server's panel takes it, the rest where something is paid. None comes
     * with a plan the wallet pays as it is used.
     */
    private function takes(Plan $plan, GiftKind $kind): bool
    {
        if ($plan->isUsage()) {
            return false;
        }

        return match ($kind) {
            GiftKind::Days => $plan->duration_hours > 0 && $this->someServer($plan),
            GiftKind::Traffic => $plan->traffic_gb > 0 && $this->someServer($plan),
            GiftKind::Devices => $plan->ip_limit > 0 && $this->someServer($plan, devices: true),
            GiftKind::Wallet, GiftKind::Service, GiftKind::Code => Money::isPositive($plan->price),
        };
    }

    /**
     * Whether some server of the plan is on a panel that sets a service's terms itself — no seller of fixed packages —,
     * and with `$devices` one that keeps a device limit.
     */
    private function someServer(Plan $plan, bool $devices = false): bool
    {
        return $plan->servers->contains(function (PlanServer $entry) use ($devices): bool {
            $can = $this->panelOf($entry->server);

            return $can !== null && !$can->packages && (!$devices || $can->ipLimit);
        });
    }

    /** What the server's panel can do; null for a connector this installation does not have. */
    private function panelOf(Server $server): ?Capabilities
    {
        return $this->providers->has($server->driver) ? $this->providers->capabilities($server) : null;
    }

    /** Whether the offer's wallet credit comes to everything an order of the plan pays: together, or the most one of them is. */
    private static function givesPriceBack(GiftOffer $offer, Plan $plan): bool
    {
        if ($plan->isUsage() || !Money::isPositive($plan->price)) {
            return false;
        }
        $credit = '0';
        foreach ($offer->items as $item) {
            if ($item->kind !== GiftKind::Wallet) {
                continue;
            }
            $comes = GiftPromises::credit($item, $plan->price);
            $credit = $offer->mode === GiftMode::All ? Money::add($credit, $comes) : (Money::compare($comes, $credit) > 0 ? $comes : $credit);
        }

        return Money::compare($credit, $plan->price) >= 0;
    }

    /** The gift by its own words, their inner quotes left out: «سرویس رایگان یک‌ماهه». */
    private static function named(GiftItem $item): string
    {
        return str_replace(['«', '»'], '', GiftOffers::words($item));
    }
}
