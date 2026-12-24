<?php

declare(strict_types=1);

namespace Tests\Unit\Metering;

use App\Modules\Agency\Enums\TrafficTransactionType;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\PlanRepricer;
use App\Modules\Catalog\Support\Amounts;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Rates\Enums\Currency;
use PHPUnit\Framework\TestCase;

/**
 * «پرداخت به ازای مصرف» as the catalogue and the orders know it, without a database: a plan by usage and its price per GB
 * (stamped Toman, and as written in its currency), the price per GB worked out to whole Toman where the other prices go
 * to the owner's step, a month's usage order that is no purchase of the customer's, and a panel that switches only where
 * its connector says so.
 */
final class UsagePlanTermsTest extends TestCase
{
    public function testAPlanIsByTheTermUnlessMadeByUsageAndOnlyAUsagePlanHasAPricePerGb(): void
    {
        $term = new Plan();
        self::assertSame(PlanBilling::Term, $term->billing, 'a plan made in memory reads as its row will');
        self::assertFalse($term->isUsage());
        self::assertNull($term->forceFill(['gb_price' => '2500'])->gbPrice(), 'a plan by the term charges nothing per GB, whatever its row keeps');

        $usage = (new Plan())->forceFill(['billing' => PlanBilling::Usage, 'gb_price' => '2500']);
        self::assertTrue($usage->isUsage());
        self::assertSame('2500.00', $usage->gbPrice(), 'stamped Toman, as Money keeps it');
        self::assertNull($usage->forceFill(['gb_price' => '0'])->gbPrice(), 'nothing a GB is no price to charge');
        self::assertNull($usage->forceFill(['gb_price' => null])->gbPrice());

        $fromRow = (new Plan())->setRawAttributes(['billing' => 'usage', 'gb_price' => '1800.00'], true);
        self::assertTrue($fromRow->isUsage(), 'the column as the database keeps it');
    }

    public function testAForeignPlansPricesAsWrittenCarryItsPricePerGb(): void
    {
        $plan = (new Plan())->forceFill([
            'billing' => PlanBilling::Usage,
            'price_currency' => Currency::USDT,
            'base_prices' => ['price' => '1.50', 'first_purchase_price' => null, 'agent_price' => null, 'gb_price' => '0.05'],
        ]);
        self::assertSame(['price' => '1.50', 'first_purchase_price' => null, 'agent_price' => null, 'gb_price' => '0.05'], $plan->basePrices());

        foreach ([[], ['gb_price' => '0'], ['gb_price' => '5e-2'], ['gb_price' => 'x']] as $unreadable) {
            $plan->forceFill(['billing' => PlanBilling::Usage, 'base_prices' => ['price' => '1.50'] + $unreadable]);
            self::assertNull($plan->basePrices(), 'a usage plan without a price per GB that reads has no prices to work from');

            $plan->forceFill(['billing' => PlanBilling::Term]);
            self::assertSame(['price' => '1.50', 'first_purchase_price' => null, 'agent_price' => null, 'gb_price' => null], $plan->basePrices(), 'one by the term needs none');
        }
    }

    public function testThePricePerGbComesToWholeTomanWhereThePricesGoToTheOwnersStep(): void
    {
        $toman = PlanRepricer::inToman(['price' => '1.50', 'first_purchase_price' => '1.20', 'agent_price' => null, 'gb_price' => '0.0501'], Currency::USDT, '100400', 1000);

        self::assertSame(['price' => '151000.00', 'first_purchase_price' => '121000.00', 'agent_price' => null, 'gb_price' => '5031.00'], $toman, '150,600 and 120,480 up to the thousand; 5,030.04 up to the Toman');
        self::assertNull(PlanRepricer::inToman(['price' => '1.50', 'first_purchase_price' => null, 'agent_price' => null, 'gb_price' => null], Currency::USDT, '100400', 1000)['gb_price'], 'a plan by the term');
        self::assertFalse(PlanRepricer::fits(['price' => '1000.00', 'gb_price' => '100000001.00']), 'a price per GB past a hundred million Toman');
        self::assertTrue(PlanRepricer::fits(['price' => '100000001.00', 'gb_price' => '100000000.00']), 'a hundred million is the most a GB, not a price\'s most');
    }

    public function testAPricePerGbTakesFourPlacesInACurrencyWhereThePricesTakeItsOwn(): void
    {
        self::assertSame(4, Amounts::perGbScale(Currency::USD));
        self::assertSame(8, Amounts::perGbScale(Currency::BTC), 'a currency of more places keeps them');
        self::assertSame(0, Amounts::perGbScale(Currency::IRT), 'Toman whole');
        self::assertSame(['0.025', '0.05', '1.00', '0.0001'], [Amounts::typedPerGb('0.0250', Currency::USD), Amounts::typedPerGb('0.05', Currency::USD), Amounts::typedPerGb('1', Currency::USD), Amounts::typedPerGb('۰٫۰۰۰۱', Currency::USD)], 'the currency\'s places at least, no zero past them');
        self::assertNull(Amounts::typedPerGb('0.00001', Currency::USD), 'five places');
        self::assertNull(Amounts::typedPerGb('0', Currency::USD), 'nothing a GB');
        self::assertNull(Amounts::typed('0.025', Currency::USD), 'a price keeps the currency\'s two');
        self::assertSame(['2500.00', null], [Amounts::typedPerGb('2,500', Currency::IRT), Amounts::typedPerGb('2500.5', Currency::IRT)]);
        self::assertSame(['0.0535', '0.06'], [Amounts::nearestPerGb('0.05350000', Currency::USDT), Amounts::nearestPerGb('0.05999', Currency::USDT)]);
    }

    public function testAMonthsUsageOrderIsNoPurchaseOfTheCustomersNorForAService(): void
    {
        self::assertSame('usage', OrderType::Usage->value);
        self::assertSame('پرداخت به ازای مصرف', OrderType::Usage->label());
        self::assertFalse(OrderType::Usage->forThemselves(), 'no discount, code or `for=` sees it');
        self::assertNotContains('usage', OrderType::FOR_THEMSELVES);
        self::assertFalse(OrderType::Usage->forService(), 'it buys nothing for a service: written fulfilled, never delivered');
        self::assertSame('usage', TrafficTransactionType::Usage->value);
    }

    public function testAPanelSwitchesOnlyWhereItsConnectorSaysSo(): void
    {
        self::assertFalse((new Capabilities())->switches, 'what a driver does not claim, the shop does not offer');
        self::assertTrue((new Capabilities(switches: true))->switches);
        self::assertArrayNotHasKey('switches', (new Capabilities(switches: true))->traits(), 'not one of the connector card\'s traits');
    }
}
