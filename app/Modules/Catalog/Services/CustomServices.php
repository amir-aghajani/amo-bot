<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\DTO\CustomPrice;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\DTO\PriceTiers;
use App\Modules\Catalog\Enums\CustomQuantity;
use App\Modules\Catalog\Support\Amounts;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rates\Enums\Currency;
use App\Support\Money;
use App\Support\Persian;

/**
 * «سرویس دلخواه»: a customer builds a service of the gigabytes and the days they choose, on one of the builder's servers,
 * with the builder's devices — bought as any purchase, without a plan (OrderService::openCustomPurchase(), delivered on
 * the server whole: ServerSelector::builtOn()). Each quantity is priced whole at its tier's rate and the two prices are
 * added (quote()); the customer's discounts come off that (Orders\Services\Pricing::custom()).
 *
 * The main shop's alone, off by default (CustomServiceSettings). It is offered while it is switched on, both price lists
 * sell, and a server of the builder's can take a client now. A quantity may be built from its least to its most — the
 * least never below its first tier, where its prices start —, and the buttons offer the amounts set within those bounds:
 * each quantity (Enums\CustomQuantity) by the same methods (tiers(), bounds(), options(), allowed(), exact()).
 *
 * Tiers written in a currency other than Toman (CustomServiceSettings::currency()) sell in Toman at its pricing rate,
 * to whole Toman — never the owner's step, a plan's —: a built service's price in the currency (exact(): each quantity
 * at its tier's rate, the two added) comes to Toman once, rounded up (quote()); the tiers shown are each unit's Toman
 * (tiers()). The builder is not offered while that rate is not usable, and a price asked then is refused in the
 * customer's words; one past the most a price may be (a unit past Package::PRICE_MAX Toman at the rate now, a total
 * past what an order keeps) is refused, never ordered.
 */
final class CustomServices
{
    /** The builder not offered now: the website's refusal, and the bot's default words (BotText::CustomUnavailable). */
    public const OFF = 'ساخت سرویس دلخواه الان در دسترس نیست.';

    /** A price past the most a price may be at the rate now: never ordered. */
    public const TOO_MUCH = 'قیمت این سرویس به نرخ الان بیشتر از حد مجاز می‌شود و فروخته نمی‌شود؛ به پشتیبانی پیام بدهید.';

    /** An amount outside its bounds: the quantity's noun, its least, its most, its unit (outside()). */
    public const OUTSIDE = '%s را عددی بین %s تا %s %s بنویسید.';

    public const PICK_A_SERVER = 'سرور را انتخاب کنید.';
    public const SERVER_UNAVAILABLE = 'این سرور برای سرویس دلخواه در دسترس نیست.';
    /** A server that sells fixed packages (Capabilities::$packages): a built service's terms are the customer's, never its panel's. */
    public const PACKAGE = 'این سرور پکیجی است؛ سرویس دلخواه روی آن ساخته نمی‌شود.';
    /**
     * A server whose panel holds no client to a traffic limit (Capabilities::$quota): a built service always has one. The
     * owner's words (never()); the panels' copy (lib/quota.ts) is held to it.
     */
    public const NO_QUOTA = 'پنل این سرور حجم را محدود نمی‌کند؛ سرویس دلخواه روی آن ساخته نمی‌شود.';

    public function __construct(
        private readonly CustomServiceSettings $settings,
        private readonly ServerSelector $selector,
        private readonly ProviderRegistry $providers,
        private readonly SellingCurrencies $currencies,
    ) {}

    /** Why no service is ever built on the server, whatever its state: PACKAGE or NO_QUOTA; null when one may be. */
    public static function never(Server $server, ProviderRegistry $providers): ?string
    {
        return match (true) {
            $providers->sellsPackages($server) => self::PACKAGE,
            !$providers->holdsQuota($server) => self::NO_QUOTA,
            default => null,
        };
    }

    /** What the tiers are written in (CustomServiceSettings::currency()). */
    public function currency(): Currency
    {
        return $this->settings->currency();
    }

    /** Whether customers may build a service now: switched on in the main shop, both lists priced, a server able to take it. */
    public function offered(): bool
    {
        return $this->servers() !== [];
    }

    /**
     * Whether a package the customer builds may renew a service now: switched on in the main shop, both lists priced, and
     * servers set for it — whether or not one of them can take a new service now (full, its purchases closed), as a
     * renewal makes none. What its own server says to one is asked apart (never(), Server::renews()).
     */
    public function renews(): bool
    {
        return $this->open() && $this->settings->serverIds() !== [];
    }

    /**
     * The servers a customer may build on now, in the servers' order: the builder's that can take a client
     * (ServerSelector::wholeServer()) and on which one may be built at all (never()). None while the builder is not
     * switched on and priced.
     *
     * @return list<Server>
     */
    public function servers(): array
    {
        $ids = $this->open() ? $this->settings->serverIds() : [];
        if ($ids === []) {
            return [];
        }
        $servers = Server::query()->whereKey($ids)->withCount(Server::activeServicesCount())->with('inbounds')->orderBy('sort')->orderBy('id')->get();

        return array_values(array_filter($servers->all(), fn(Server $server): bool => self::never($server, $this->providers) === null && $this->selector->wholeServer($server) !== null));
    }

    /**
     * The server the customer picked among servers(); with none named, the only one there is.
     *
     * @throws ValidationException 422 on `status` while nothing is offered; on `server_id` for none picked among several,
     *                             or a server not on offer now — PACKAGE for one that sells packages, SERVER_UNAVAILABLE
     *                             for any other: NO_QUOTA is the owner's to read, its panel nothing to a customer
     */
    public function server(?int $serverId): Server
    {
        $servers = $this->servers();
        if ($servers === []) {
            throw ValidationException::on('status', self::OFF);
        }
        if ($serverId === null) {
            return count($servers) === 1 ? $servers[0] : throw ValidationException::on('server_id', self::PICK_A_SERVER);
        }
        foreach ($servers as $server) {
            if ($server->id === $serverId) {
                return $server;
            }
        }
        $picked = Server::query()->find($serverId);

        throw ValidationException::on('server_id', $picked !== null && $this->providers->sellsPackages($picked) ? self::PACKAGE : self::SERVER_UNAVAILABLE);
    }

    /**
     * The quantity's tiers as a customer meets them (tiersWithin()): within bounds(), each from where it starts there —
     * each unit price in whole Toman. None while the tiers' currency is not usable.
     */
    public function tiers(CustomQuantity $quantity): PriceTiers
    {
        $currency = $this->currency();
        if (!$this->currencies->usable($currency)) {
            return new PriceTiers([]);
        }
        $within = self::tiersWithin($this->settings->tiers($quantity), $this->bounds($quantity));

        return $currency->isBase() ? $within : new PriceTiers(array_map(fn(array $tier): array => ['from' => $tier['from'], 'price' => $this->currencies->wholeToman($tier['price'], $currency)], $within->tiers));
    }

    /** @return array{int, int} The least and the most of the quantity a customer may build: the bounds set, from the first tier on. */
    public function bounds(CustomQuantity $quantity): array
    {
        [$least, $most] = $this->settings->bounds($quantity);

        return [max($least, $this->settings->tiers($quantity)->tiers[0]['from'] ?? $least), $most];
    }

    /** @return list<int> The amounts of the quantity offered as buttons: those set, within bounds(). */
    public function options(CustomQuantity $quantity): array
    {
        return array_values(array_filter($this->settings->options($quantity), fn(int $amount): bool => $this->allowed($quantity, $amount)));
    }

    /** Whether `$amount` of the quantity may be built: within bounds(), where a tier prices it. */
    public function allowed(CustomQuantity $quantity, int $amount): bool
    {
        [$least, $most] = $this->bounds($quantity);

        return $amount >= $least && $amount <= $most;
    }

    /**
     * What `$amount` of the quantity costs in the tiers' currency, whole at its tier's rate, while it is allowed().
     *
     * @throws ValidationException as quote()
     */
    public function exact(CustomQuantity $quantity, int $amount): string
    {
        return Amounts::times($this->unit($quantity, $amount), $amount, $this->currency());
    }

    /**
     * What `$gb` GB for `$days` days cost in Toman before any discount: each within its bounds, priced whole at its
     * tier's rate. Tiers in another currency: the two added there (exact()) and come to whole Toman once, the days' line
     * what is left of it after the gigabytes' — so the lines add up to what is charged.
     *
     * @throws ValidationException 422 on `status` while the tiers' currency is not usable (the customer's words) or the
     *                             price passes the most a price may be (TOO_MUCH); on `gb` or `days`, saying the bounds
     */
    public function quote(int $gb, int $days): CustomPrice
    {
        $currency = $this->currency();
        $units = [$this->unit(CustomQuantity::Traffic, $gb), $this->unit(CustomQuantity::Days, $days)];
        if (!$currency->isBase()) {
            foreach ($units as $unit) {
                if (Money::compare($this->currencies->wholeToman($unit, $currency), (string) Package::PRICE_MAX) > 0) {
                    throw ValidationException::on('status', self::TOO_MUCH);
                }
            }
        }
        [$traffic, $time] = [Amounts::times($units[0], $gb, $currency), Amounts::times($units[1], $days, $currency)];
        if (!$currency->isBase()) {
            $total = $this->currencies->wholeToman(Amounts::add($traffic, $time, $currency), $currency);
            $traffic = $this->currencies->wholeToman($traffic, $currency);
            $time = Money::subtract($total, $traffic);
        }
        if (Money::compare(Money::add($traffic, $time), PlanRepricer::PRICE_MAX) > 0) {
            throw ValidationException::on('status', self::TOO_MUCH);
        }

        return new CustomPrice($gb, $days, $traffic, $time);
    }

    /** Devices at once on a built service; 0 = unlimited. */
    public function devices(): int
    {
        return $this->settings->devices();
    }

    /** What a service built of `$gb` GB for `$days` days gives: its term, its traffic and the builder's devices. */
    public function package(int $gb, int $days): Package
    {
        return Package::built($gb, $days, $this->settings->devices());
    }

    /**
     * The unit price, in the tiers' currency, `$amount` of the quantity is priced at, while it is allowed().
     *
     * @throws ValidationException as quote()
     */
    private function unit(CustomQuantity $quantity, int $amount): string
    {
        $paused = $this->currencies->refusal($this->currency());
        if ($paused !== null) {
            throw ValidationException::on('status', $paused->getMessage());
        }
        $unit = $this->allowed($quantity, $amount) ? $this->settings->tiers($quantity)->unitPrice($amount) : null;

        return $unit ?? throw ValidationException::on($quantity->field(), $this->outside($quantity));
    }

    /**
     * Switched on in the main shop, with both lists priced and something to build in each, in a currency usable now —
     * servers not yet asked.
     */
    private function open(): bool
    {
        if (!CurrentBot::isMain() || !$this->settings->enabled() || !$this->currencies->usable($this->currency())) {
            return false;
        }
        foreach (CustomQuantity::cases() as $quantity) {
            [$least, $most] = $this->bounds($quantity);
            if (!$this->settings->tiers($quantity)->sells() || $least > $most) {
                return false;
            }
        }

        return true;
    }

    /** The refusal of an amount of the quantity outside its bounds, in words: «حجم را عددی بین ۱ تا ۵۰۰ گیگابایت بنویسید.». */
    private function outside(CustomQuantity $quantity): string
    {
        [$least, $most] = $this->bounds($quantity);

        return sprintf(self::OUTSIDE, $quantity->noun(), Persian::number($least), Persian::number($most), $quantity->unit());
    }

    /**
     * The tiers that price something within `$bounds`, each from where it starts there — the same price for every
     * quantity within them, without a tier the bounds leave out or one starting below the least.
     *
     * @param array{int, int} $bounds
     */
    private static function tiersWithin(PriceTiers $tiers, array $bounds): PriceTiers
    {
        $within = [];
        foreach ($tiers->tiers as $i => $tier) {
            $from = max($tier['from'], $bounds[0]);
            $until = min(($tiers->tiers[$i + 1]['from'] ?? PHP_INT_MAX) - 1, $bounds[1]);
            if ($from <= $until) {
                $within[] = ['from' => $from, 'price' => $tier['price']];
            }
        }

        return new PriceTiers($within);
    }
}
