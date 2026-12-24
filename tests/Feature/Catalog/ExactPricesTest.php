<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\ExactPrices;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Subscriptions\Enums\ExtraKind;
use Tests\DatabaseTestCase;

/**
 * What a price comes to exactly in currencies other than Toman (the seam Orders reads): a plan's own currency for each
 * tier as written, its fixed prices as written for the regular price and taking a special price's share of it; an
 * extra by the list it is bought from, a built service by the builder's tiers; never Toman, never a plan's own currency
 * or a list's while it is not usable (a fixed price is, whatever its rate), never devices (prorated: converted instead),
 * never a gift.
 */
final class ExactPricesTest extends DatabaseTestCase
{
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = $this->sellingServer();
        $this->service(RateUpdater::class)->configure(['currencies' => [
            'USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000'],
            'USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '98000'],
        ], 'rounding_step' => 1000]);
    }

    public function testAPlansOwnCurrencyAndItsFixedPricesForEachTier(): void
    {
        $tether = $this->plan(['price_currency' => Currency::USDT, 'base_prices' => ['price' => '5.00', 'first_purchase_price' => '4.50', 'agent_price' => '4.00'], 'price' => '500000.00', 'first_purchase_price' => '450000.00', 'agent_price' => '400000.00', 'fixed_prices' => ['USD' => '5.10', 'BTC' => '0.00005000']], $this->server);
        $exact = $this->service(ExactPrices::class);

        self::assertSame(['USD' => '5.10', 'USDT' => '5.00', 'BTC' => '0.00005000'], $exact->plan($tether, OrderPricing::Regular), 'as written — a fixed price whatever its rate: BTC is not switched on, and whether a method in it is offered is the methods\' business');
        self::assertSame(['USD' => '4.59', 'USDT' => '4.50', 'BTC' => '0.00004500'], $exact->plan($tether, OrderPricing::FirstPurchase), "the fixed price takes the share the first-purchase price's Toman is of the price's");
        self::assertSame(['USD' => '4.08', 'USDT' => '4.00', 'BTC' => '0.00004000'], $exact->plan($tether, OrderPricing::Agent));
        self::assertSame([], $exact->plan($tether, OrderPricing::Gift), 'a gift is paid by nobody');

        $toman = $this->plan(['fixed_prices' => ['USD' => '1.30']], $this->server);
        self::assertSame(['USD' => '1.30'], $exact->plan($toman, OrderPricing::Regular), 'a Toman plan with a fixed dollar price');
        self::assertSame([], $exact->plan($toman, OrderPricing::Agent), 'no agent price: no such tier');
        self::assertSame([], $exact->plan($this->plan([], $this->server), OrderPricing::Regular), 'a Toman plan without fixed prices: none');

        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false]]]);
        self::assertSame(['USD' => '5.10', 'BTC' => '0.00005000'], $exact->plan(Plan::query()->findOrFail($tether->id), OrderPricing::Regular), 'its own currency not usable: left out — its Toman come from it');
    }

    public function testAnExtraByItsListAndABuiltServiceByTheTiersAndNoneForDevicesOrToman(): void
    {
        $this->extrasOnSale(['extras_currency' => 'USDT', 'extra_traffic_price' => '0.03', 'extra_traffic_options' => [['quantity' => 10, 'price' => '0.24']], 'extra_time_price' => '0.01', 'extra_time_options' => []]);
        $this->botSettings('extras', ['extra_devices_price' => '0.30']);
        $own = $this->plan(['price_currency' => Currency::USD, 'base_prices' => ['price' => '5.00', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '490000.00', 'extras' => [
            'traffic_price' => '0.05', 'traffic_options' => [], 'traffic_min' => 1, 'traffic_max' => 50, 'time_price' => null, 'time_options' => [], 'time_min' => 1, 'time_max' => 30,
        ]], $this->server);
        $exact = $this->service(ExactPrices::class);

        self::assertSame(['USDT' => '0.24'], $exact->extra(ExtraKind::Traffic, 10, null), "an amount's own price, the shop's list");
        self::assertSame(['USDT' => '0.21'], $exact->extra(ExtraKind::Traffic, 7, $this->plan([], $this->server)), 'the unit price times it: a plan selling at the shop\'s');
        self::assertSame(['USD' => '0.35'], $exact->extra(ExtraKind::Traffic, 7, $own), "the plan's own list, in its currency");
        self::assertSame([], $exact->extra(ExtraKind::Traffic, 500, null), 'an amount not sold');
        self::assertSame([], $exact->extra(ExtraKind::Devices, 2, null), 'devices are prorated to a service: converted');

        $this->customServicesOn([$this->server], ['custom_currency' => 'USDT', 'custom_traffic_tiers' => [['from' => 1, 'price' => '0.03'], ['from' => 50, 'price' => '0.02']], 'custom_days_tiers' => [['from' => 1, 'price' => '0.02']]]);
        self::assertSame(['USDT' => '1.80'], $exact->build(60, 30), '60 × 0.02 + 30 × 0.02');
        self::assertSame([], $exact->build(1000, 30), 'outside the bounds');

        $this->botSettings('extras', ['extras_currency' => 'IRT', 'extra_traffic_price' => '3000', 'extra_traffic_options' => [], 'extra_time_price' => '1000', 'extra_devices_price' => '30000']);
        $this->botSettings('custom_services', ['custom_currency' => 'IRT', 'custom_traffic_tiers' => [['from' => 1, 'price' => '3000']], 'custom_days_tiers' => [['from' => 1, 'price' => '2000']]]);
        self::assertSame([[], []], [$exact->extra(ExtraKind::Traffic, 7, null), $exact->build(60, 30)], 'in Toman: none');
    }
}
