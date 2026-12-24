<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Services\CustomerExtras;
use Tests\DatabaseTestCase;

/**
 * Pricing fills a quote's prices as written in other currencies (Catalog\Services\ExactPrices) wherever it prices what
 * a customer buys — a purchase at their tier, a renewal, an extra of a list in a currency — so the order made at it keeps
 * them after its discounts (`orders.priced`); a plan's own currency switched off is left out while its fixed prices stay,
 * devices (prorated) have none, and a browsing screen's static offer() leaves them out.
 */
final class PricingExactTest extends DatabaseTestCase
{
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rates(['USD' => '100000', 'USDT' => '101000']);
        $this->server = $this->sellingServer('Berlin');
        // 5.00 dollars at 100,000 — its first purchase 4.00 —, and 5.10 Tether fixed.
        $this->plan = $this->plan([
            'price' => '500000.00',
            'first_purchase_price' => '400000.00',
            'price_currency' => 'USD',
            'base_prices' => ['price' => '5.00', 'first_purchase_price' => '4.00', 'agent_price' => null],
            'fixed_prices' => ['USDT' => '5.10'],
            'priced_rate' => '100000',
            'priced_step' => 1000,
        ], $this->server);
    }

    public function testAPurchaseIsQuotedAtTheCustomersTierAsWrittenInEachCurrency(): void
    {
        $pricing = $this->service(Pricing::class);
        $ali = $this->customer();

        $first = $pricing->purchase($ali, $this->plan, $this->server);
        self::assertSame(OrderPricing::FirstPurchase, $first->pricing);
        self::assertSame(['USD' => '4.00', 'USDT' => '4.08'], $first->exact, 'its own first-purchase dollars; the fixed Tether taking the same share of it');

        $order = $this->service(OrderService::class)->openPurchase($ali, $this->plan, $this->server);
        self::assertSame(['400000.00', ['USD' => '4.00', 'USDT' => '4.08']], [$order->amount, $order->refresh()->pricedIn()]);

        $renewal = $pricing->renewalOffers($ali, $this->plan)[$this->plan->id];
        self::assertSame([OrderPricing::Regular, ['USD' => '5.00', 'USDT' => '5.10']], [$renewal->pricing, $renewal->exact], 'a renewal is never a first purchase');
        $service = $this->subscription($ali, $this->plan, $this->server, 'ali_1');
        self::assertSame(['USD' => '5.00', 'USDT' => '5.10'], $pricing->renewal($ali, $service, $this->plan)->priced());

        // A screen browsing the catalogue (Pricing::offer()) shows Toman alone.
        self::assertSame([], Pricing::offer($pricing->buyer($ali, $this->plan), $pricing->automatic($ali), $this->plan)->exact);
    }

    public function testThePlansOwnCurrencySwitchedOffIsLeftOutWhileAFixedPriceStaysAsWritten(): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => false]]]);
        $ali = $this->customer();
        self::assertSame(['USDT' => '4.08'], $this->service(Pricing::class)->purchase($ali, $this->plan, $this->server)->exact, 'its Toman no longer comes from the dollar');

        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true], 'USDT' => ['enabled' => false]]]);
        self::assertSame(['USD' => '4.00', 'USDT' => '4.08'], $this->service(Pricing::class)->purchase($ali, $this->plan, $this->server)->exact, 'a fixed price is as written whatever its rate: whether a method in Tether is offered is the methods\' business');
    }

    public function testAnExtraOfAListInDollarsIsKeptInDollarsAndDevicesAreNot(): void
    {
        $this->botSettings('extras', [
            'extras_enabled' => true,
            'extras_currency' => 'USD',
            'extra_traffic_price' => '0.30',
            'extra_traffic_options' => [],
            'extra_traffic_min' => 1,
            'extra_traffic_max' => 100,
            'extra_devices_price' => '1.00',
            'extra_devices_options' => [],
            'extra_devices_min' => 1,
            'extra_devices_max' => 3,
        ]);
        $plain = $this->plan(['price' => '100000.00'], $this->server);
        $ali = $this->customer();
        $service = $this->subscription($ali, $plain, $this->server, 'ali_1', ['expires_at' => now()->addDays(10)]);
        $extras = $this->service(CustomerExtras::class);
        $orders = $this->service(OrderService::class);

        $traffic = $orders->openExtra($ali, $service, ExtraKind::Traffic, 10, $extras->quote($service, ExtraKind::Traffic, 10));
        self::assertSame(['300000.00', ['USD' => '3.00']], [$traffic->amount, $traffic->refresh()->pricedIn()], '10 GB at 0.30 dollars: 3.00, the order taking its dollars whatever quote it was given');
        self::assertSame(['USD' => '3.00'], $this->service(Pricing::class)->extra($ali, $service, ExtraKind::Traffic, $traffic->amount, quantity: 10)->exact, 'told its quantity, the quote has them too');

        $devices = $orders->openExtra($ali, $service, ExtraKind::Devices, 1, $extras->quote($service, ExtraKind::Devices, 1));
        self::assertSame([], $devices->refresh()->pricedIn(), 'devices, prorated to the days left: converted when paid');
    }

    /** @param array<string, string> $manual Each currency switched on at the owner's manual rate */
    private function rates(array $manual): void
    {
        $currencies = [];
        foreach ($manual as $code => $rate) {
            $currencies[$code] = ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate];
        }
        $this->service(RateUpdater::class)->configure(['currencies' => $currencies]);
    }
}
