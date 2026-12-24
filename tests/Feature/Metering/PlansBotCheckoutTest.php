<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\ManualPayment;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Handlers\TopUpHandler;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserActions;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;

/**
 * A «پرداخت به ازای مصرف» plan at the bot's checkout: a customer whose wallet is below zero, or who has a usage service off
 * for it, is told in the checkout's place why nothing was ordered — by whichever way they pay, a free creation too —, with
 * the top-up that comes first; an order support makes by hand asks neither.
 */
final class PlansBotCheckoutTest extends BotTestCase
{
    use MeteredServices;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->botSettings('payg', ['payg_enabled' => true]);
    }

    public function testACustomerInDebtIsToldToTopUpFirstWhicheverWayTheyPay(): void
    {
        $ali = $this->inDebt('3000');
        $told = self::text(BotText::PlanUsageInDebt, ['balance' => Messages::balance('-3000')]);
        [$free, $fee] = [$this->usagePlan($this->server), $this->usagePlan($this->server, ['name' => 'با هزینه ساخت', 'price' => '15000.00'])];

        $this->assertRefused($free, $this->walletMethod(), $told, 'nothing to pay: the debt is why');
        $this->assertRefused($free, $this->cardMethod(), $told, 'a free creation, by a card\'s button');
        $this->assertRefused($fee, $this->cardMethod('کارت دوم'), $told, 'a fee by card');
        $this->assertRefused($fee, $this->cubePayMethod(), $told, 'a fee online: no page is made');

        // A fee the wallet cannot pay is short first, by the debt too: the top-up it asks for clears the debt with the fee.
        $this->send($this->tap($this->checkoutOf($fee, $this->server)));
        $this->send($this->tap($this->payButton($fee, $this->server, $this->walletMethod())));
        self::assertStringContainsString(Money::format('18000'), $this->lastSaid(), 'short by the fee and the debt');
        self::assertSame([0, []], [Order::query()->count(), FakeProvider::$created]);

        // The debt paid, and a little more than the shop stops at: bought.
        $this->service(WalletService::class)->credit($ali, '3000', 'test');
        $this->send($this->tap($this->checkoutOf($free, $this->server)));
        $this->send($this->tap($this->payButton($free, $this->server, $this->walletMethod())));
        self::assertSame(OrderStatus::Fulfilled, Order::query()->sole()->status);
    }

    public function testACustomerWithAUsageServiceOffForTheWalletIsToldWhichAndHowMuchWhicheverWayTheyPay(): void
    {
        $free = $this->usagePlan($this->server);
        $fee = $this->usagePlan($this->server, ['name' => 'با هزینه ساخت', 'price' => '300.00']);
        // 500 Toman left: enough for the fee, under the least charge (1,000) the service comes on at.
        $ali = $this->wallet($this->customer(), '500');
        $off = $this->meteredService($ali, $free, $this->server, 'ali_1', ['meter_off_at' => now(), 'meter_panel_off' => true]);
        $told = self::text(BotText::PlanUsageServiceOff, ['client' => $off->shownAs(), 'need' => Money::format('500')]);

        $this->assertRefused($free, $this->walletMethod(), $told, 'a free creation');
        $this->assertRefused($fee, $this->walletMethod(), $told, 'a fee the wallet could pay');
        $this->assertRefused($fee, $this->cardMethod(), $told, 'by card');
        $this->assertRefused($fee, $this->cubePayMethod(), $told, 'online');
        self::assertSame('500.00', $ali->balance(), 'nothing taken');

        // Topped up by what was asked: on at the meter's next run, and a new one is bought at once.
        $this->service(WalletService::class)->credit($ali, '500', 'test');
        $this->send($this->tap($this->checkoutOf($free, $this->server)));
        $this->send($this->tap($this->payButton($free, $this->server, $this->walletMethod())));
        self::assertSame(OrderStatus::Fulfilled, Order::query()->sole()->status);
    }

    public function testSupportMakesOneByHandForACustomerInDebtOrWithOneOff(): void
    {
        $plan = $this->usagePlan($this->server);
        $ali = $this->inDebt('3000');
        $this->meteredService($ali, $plan, $this->server, 'ali_1', ['meter_off_at' => now(), 'meter_panel_off' => true]);

        $order = $this->service(ManualOrders::class)->make($ali, $this->panelActor(), ['plan_id' => $plan->id, 'server_id' => $this->server->id, 'payment' => ManualPayment::Free->value, 'expected_gb_price' => $plan->gbPrice()], 'manual-1');

        self::assertSame(OrderStatus::Fulfilled, $order->status, (string) $order->notes);
        $made = Subscription::query()->findOrFail($order->subscription_id);
        self::assertSame([true, true], [$made->isMetered(), $made->meter_off_at !== null], 'made switched off: their wallet pays for nothing until it is topped up');
    }

    /** The customer, `$amount` Toman in debt. */
    private function inDebt(string $amount): User
    {
        $ali = $this->customer();
        $this->service(WalletService::class)->debit($ali, $amount, 'test', UserActions::DEBT_MAX);

        return $ali;
    }

    /** `$plan` paid with `$method` at its checkout: `$told` in its place, the top-up and the way back, nothing ordered. */
    private function assertRefused(Plan $plan, PaymentMethod $method, string $told, string $how): void
    {
        $this->send($this->tap($this->checkoutOf($plan, $this->server)));
        $this->send($this->tap($this->payButton($plan, $this->server, $method)));

        self::assertSame([$told], $this->said(), $how);
        self::assertSame([TopUpHandler::START, $this->checkoutOf($plan, $this->server)], $this->offered(), "{$how}: the top-up, and the way back");
        self::assertSame([0, []], [Order::query()->count(), FakeProvider::$created], "{$how}: nothing ordered");
    }
}
