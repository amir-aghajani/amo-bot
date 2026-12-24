<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Agency\Services\AgencySettings;
use App\Modules\Agency\Services\AgencyStanding;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Bots\Models\Bot;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\RequestKeyReusedException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Users\Services\WalletSettings;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * Opening an order: picking a way to pay again finds the same open order (same plan, server and price — which price it
 * is and a renewal's method too) and restarts its expiry; anything else, an order support made too, is a new order. Top-ups and agents' traffic outside the shop's
 * bounds are refused.
 */
final class OrderOpeningTest extends DatabaseTestCase
{
    public function testTheSamePlanOnTheSameServerAtTheSamePriceFindsTheOpenOrder(): void
    {
        $berlin = $this->fakeServer('Berlin');
        $paris = $this->fakeServer('Paris');
        $plan = $this->plan([], [$berlin, $paris]);
        $ali = $this->customer();
        $orders = $this->service(OrderService::class);

        Carbon::setTestNow('2026-09-18 10:00:00');
        $first = $orders->openPurchase($ali, $plan, $berlin);
        Carbon::setTestNow('2026-09-19 10:00:00');

        self::assertSame($first->id, $orders->openPurchase($ali, $plan, $berlin)->id, 'picked again');
        self::assertSame('2026-09-19 10:00:00', $first->refresh()->updated_at->format('Y-m-d H:i:s'), 'its expiry counts from now');
        self::assertNotSame($first->id, $orders->openPurchase($ali, $plan, $paris)->id, 'on another server, another order');
        self::assertNotSame($first->id, $orders->openPurchase($this->customer(['telegram_id' => 9999]), $plan, $berlin)->id, "someone else's");

        // The admin changed the plan's price since.
        $plan->forceFill(['price' => '150000.00'])->save();
        $repriced = $orders->openPurchase($ali, $plan, $berlin);
        self::assertNotSame($first->id, $repriced->id, 'at another price, another order');
        self::assertSame('150000.00', $repriced->amount);
    }

    public function testAnOpenOrderAtTheFirstPurchasePriceIsNotTheRegularCheckoutsOfTheSameAmount(): void
    {
        $this->withoutQr();
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '150000.00', 'first_purchase_price' => '50000.00'], $server);
        $ali = $this->customer();
        $orders = $this->service(OrderService::class);
        $first = $orders->openPurchase($ali, $plan, $server);
        self::assertSame(OrderPricing::FirstPurchase, $first->pricing);

        // They buy something else, and the owner lowers the plan's own price to what the first purchase cost.
        $this->buy($ali, $this->plan(['name' => 'other', 'price' => '300000.00'], $server), $server);
        $plan->forceFill(['price' => '50000.00'])->save();
        $regular = $orders->openPurchase($ali, $plan->refresh(), $server);
        self::assertNotSame($first->id, $regular->id, 'the same sum, another price');
        $this->paidByCard($regular);

        self::assertSame([OrderPricing::Regular, OrderStatus::Fulfilled], [$regular->refresh()->pricing, $regular->status], (string) $regular->notes);
    }

    /** What a code asked as an order was made is on the order: found again, it is what this checkout was shown. */
    public function testAnOpenOrderFoundTakesTheDiscountsItsLatestCheckoutShowed(): void
    {
        $this->withoutQr();
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '100000.00'], $server);
        $ali = $this->customer();
        $code = $this->discountCode('NOWRUZ', 20, ['first_purchase_only' => true]);
        $orders = $this->service(OrderService::class);
        $quote = fn(): Quote => $this->service(Pricing::class)->purchase($ali, $plan, $server, $code->code);
        $open = $orders->openPurchase($ali, $plan, $server, quote: $quote());
        self::assertTrue($open->codeLine()?->firstOnly);

        $this->buy($ali, $this->plan(['name' => 'other'], $server), $server);
        $code->forceFill(['first_purchase_only' => false])->save();
        $again = $orders->openPurchase($ali, $plan, $server, quote: $quote());
        self::assertSame([$open->id, false], [$again->id, $again->codeLine()?->firstOnly], 'the same order, the code\'s one use held once');
        $this->paidByCard($again);

        self::assertSame(OrderStatus::Fulfilled, $again->refresh()->status, (string) $again->notes);
    }

    public function testAnUnpaidOrderSupportMadeIsNeverTheCustomersCheckouts(): void
    {
        $server = $this->fakeServer('Berlin');
        $plan = $this->plan([], $server);
        $ali = $this->customer();
        // Left by a process that died before support's order was paid: its own request finds it again, by its key.
        $made = $this->purchaseOrder($ali, $plan, $server, ['created_by' => 'admin', 'support_note' => 'برای جبران قطعی']);

        self::assertNotSame($made->id, $this->service(OrderService::class)->openPurchase($ali, $plan, $server)->id);
    }

    public function testARenewalByAnotherMethodIsAnotherOrder(): void
    {
        $server = $this->fakeServer('Berlin');
        $plan = $this->plan([], $server);
        $ali = $this->customer();
        $service = $this->subscription($ali, $plan, $server, 'ali_1');
        $orders = $this->service(OrderService::class);

        $extend = $orders->openRenewal($ali, $service, $plan, RenewalMethod::Extend);
        self::assertSame(RenewalMethod::Extend, $extend->refresh()->renewal_method);
        self::assertSame($extend->id, $orders->openRenewal($ali, $service, $plan, RenewalMethod::Extend)->id, 'picked again');
        $reset = $orders->openRenewal($ali, $service, $plan, RenewalMethod::ResetTime);
        self::assertNotSame($extend->id, $reset->id, 'by another method, another order');
        self::assertSame(RenewalMethod::ResetTime, $reset->refresh()->renewal_method);

        $key = new OrderKey('renew-once', $this->walletMethod()->id);
        $keyed = $orders->openRenewal($ali, $service, $plan, RenewalMethod::ResetTraffic, $key);
        self::assertSame($keyed->id, $orders->openRenewal($ali, $service, $plan, RenewalMethod::ResetTraffic, $key)->id, 'its key, the same request');
        $this->expectException(RequestKeyReusedException::class);
        $orders->openRenewal($ali, $service, $plan, RenewalMethod::Extend, $key);
    }

    public function testAnAutomaticRenewalIsByTheMethodGiven(): void
    {
        $server = $this->fakeServer('Berlin');
        $plan = $this->plan([], $server);
        $ali = $this->customer();
        $service = $this->subscription($ali, $plan, $server, 'ali_1');
        $orders = $this->service(OrderService::class);

        self::assertSame(RenewalMethod::ResetTime, $orders->createRenewal($ali, $service, $plan, RenewalMethod::ResetTime)->refresh()->renewal_method);
        self::assertSame(RenewalMethod::Extend, $orders->createRenewal($ali, $service, $plan)->refresh()->renewal_method, 'an extension when none is given');
    }

    public function testAnAgentsShopSuspendedSinceItWasReadOrdersNothing(): void
    {
        $this->telegram();
        $server = $this->fakeServer('Berlin');
        $bot = $this->agentBot();
        // A request — a bot's polling process — holds its copy of the shop from before the owner suspended its selling.
        $copy = Bot::query()->findOrFail($bot->id);
        $this->service(AgencyStanding::class)->suspendByHand($bot, null);

        CurrentBot::run($copy, function () use ($server): void {
            $plan = $this->plan([], $server);
            $reza = $this->customer(['telegram_id' => 7001]);
            self::assertTrue(CurrentBot::get()->sells(), 'its copy still says it sells');

            try {
                $this->service(OrderService::class)->openPurchase($reza, $plan, $server);
                self::fail('ordered in a shop whose selling is suspended');
            } catch (SellingSuspendedException) {
                self::assertSame(0, Order::query()->count(), 'nothing ordered');
            }
        });
    }

    public function testATopUpOrTrafficOutsideTheShopsBoundsIsRefusedWhoeverAsks(): void
    {
        $orders = $this->service(OrderService::class);
        $ali = $this->customer();
        self::assertSame(['amount'], array_keys($this->refusedWith(static fn() => $orders->openTopUp($ali, 9_999))), 'below the bot settings\' least');
        self::assertSame(['amount'], array_keys($this->refusedWith(static fn() => $orders->openTopUp($ali, WalletSettings::TOPUP_MAX + 1))), 'past the most');
        $agent = $this->agent(overrides: ['telegram_id' => 7007]);
        self::assertSame(['gb'], array_keys($this->refusedWith(static fn() => $orders->openTraffic($agent, 9))), "below the agency program's least");
        // Both bounds named, as the bot's own refusal of a typed amount names them (AgencyTrafficInvalid).
        self::assertSame(['gb' => ['حجم باید بین ۱۰ و ۱۰۰٬۰۰۰ گیگابایت باشد.']], $this->refusedWith(static fn() => $orders->openTraffic($agent, AgencySettings::TRAFFIC_MAX_GB + 1)), 'past the most');

        self::assertSame(0, Order::query()->count());
    }
}
