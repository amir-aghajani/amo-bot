<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Services\Meter;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\TopUpHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;

/**
 * Buying a «پرداخت به ازای مصرف» plan in the bot: its button and its details say its price per GB and its creation fee
 * (or none), and how it is paid as it is used; its checkout says the same — one without a fee is made at «✅ ساخت سرویس».
 * The service it makes says its traffic is paid as it is used; made switched off for an empty wallet (at the fee's
 * payment, or without one), its buyer is told so with the way to top up, whichever way the fee was paid.
 */
final class BotUsageBuyTest extends BotTestCase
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

    public function testAUsagePlanReadsAsPayAsYouGoFromTheListToItsDetails(): void
    {
        $free = $this->usagePlan($this->server);
        $fee = $this->usagePlan($this->server, ['name' => 'مصرفی ویژه', 'price' => '15000.00']);
        $this->customer();

        $this->send($this->tap(MainMenu::PLANS));
        $labels = $this->buttonLabels(0);
        self::assertContains(self::text(BotText::PlanUsageButton, ['plan' => 'مصرفی', 'unit_price' => Money::format('5000'), 'price' => Money::format('0')]), $labels);
        self::assertContains(self::text(BotText::PlanUsageButton, ['plan' => 'مصرفی ویژه', 'unit_price' => Money::format('5000'), 'price' => Money::format('15000')]), $labels);

        $this->send($this->tap(PurchaseHandler::planCallback($free->id)));
        self::assertStringStartsWith($this->details($free, self::text(BotText::PlanUsageNoFee)), $this->said()[0], 'no creation fee, said so');
        self::assertContains(PurchaseHandler::serverCallback($free->id, $this->server->id), $this->callbacks(0), 'its locations to pick');

        $this->send($this->tap(PurchaseHandler::planCallback($fee->id)));
        self::assertStringStartsWith($this->details($fee, Money::format('15000')), $this->said()[0]);
    }

    public function testItsCheckoutSaysTheFeeAndThePricePerGbAndOneWithoutAFeeIsMadeAtOnce(): void
    {
        $plan = $this->usagePlan($this->server);
        $this->wallet($this->customer(), '50000');

        $this->send($this->tap($this->checkoutOf($plan, $this->server)));
        self::assertStringStartsWith($this->checkout(self::text(BotText::PlanUsageNoFee)), $this->said()[0]);
        self::assertSame(self::text(BotText::CheckoutUsageFree), $this->buttonLabels(0)[0], 'no «دریافت رایگان»: only its creation is free');

        $this->send($this->tap($this->callbacks(0)[0]));

        $service = Subscription::query()->sole();
        self::assertTrue($service->isMetered());
        self::assertNull($service->meter_off_at, 'the wallet pays for it: made switched on');
        $card = $this->service(ServiceCard::class);
        self::assertSame([self::text(BotText::PaySuccess, $card->values($service))], $this->said(), 'delivered, nothing more said');
        self::assertStringContainsString(self::text(BotText::ServiceUsageTraffic), $this->said()[0], 'its traffic paid as it is used');
        self::assertStringContainsString(self::text(BotText::ServiceUsageTerm), $this->said()[0], 'and no end');
        self::assertStringNotContainsString(Messages::UNLIMITED, $this->said()[0], 'never «نامحدود»');

        $fee = $this->usagePlan($this->server, ['name' => 'مصرفی ویژه', 'price' => '15000.00']);
        $this->send($this->tap($this->checkoutOf($fee, $this->server)));
        self::assertStringStartsWith($this->checkout(Money::format('15000'), 'مصرفی ویژه'), $this->said()[0]);
        self::assertContains($this->payButton($fee, $this->server, $this->walletMethod()), $this->callbacks(0), 'its fee paid as any purchase');
    }

    public function testAnEmptyWalletMakesItSwitchedOffAndItsBuyerIsToldToTopUp(): void
    {
        $plan = $this->usagePlan($this->server);
        $this->customer();

        $this->send($this->tap($this->checkoutOf($plan, $this->server)));
        $this->send($this->tap($this->callbacks(0)[0]));

        $service = Subscription::query()->sole();
        self::assertNotNull($service->meter_off_at, 'made switched off');
        self::assertFalse(FakeProvider::$clients[$this->server->id][$service->remote_name]->enabled, 'its client made off on its panel');
        $this->assertToldOff($service, '0');
    }

    public function testAFeeTheWalletPaysWithMoneyLeftMakesItSwitchedOn(): void
    {
        $plan = $this->usagePlan($this->server, ['price' => '15000.00']);
        $ali = $this->wallet($this->customer(), '50000');

        $this->send($this->tap($this->checkoutOf($plan, $this->server)));
        $this->send($this->tap($this->payButton($plan, $this->server, $this->walletMethod())));

        self::assertSame('35000.00', $ali->balance(), 'the fee paid from the wallet');
        $service = Subscription::query()->sole();
        self::assertNull($service->meter_off_at);
        self::assertSame([self::text(BotText::PaySuccess, $this->service(ServiceCard::class)->values($service))], $this->said(), 'its delivery alone');
    }

    public function testAFeeThatEmptiesTheWalletMakesItSwitchedOff(): void
    {
        $plan = $this->usagePlan($this->server, ['price' => '15000.00']);
        $ali = $this->wallet($this->customer(), '15000');

        $this->send($this->tap($this->checkoutOf($plan, $this->server)));
        $this->send($this->tap($this->payButton($plan, $this->server, $this->walletMethod())));

        self::assertSame('0.00', $ali->balance(), 'the fee paid from the wallet');
        $service = Subscription::query()->sole();
        self::assertNotNull($service->meter_off_at, 'nothing left to pay its usage with');
        $this->assertToldOff($service, '0');
    }

    public function testAFeePaidByCardAndApprovedLaterSaysItToo(): void
    {
        $plan = $this->usagePlan($this->server, ['price' => '15000.00']);
        $this->customer();
        $card = $this->cardMethod();

        $this->send($this->tap($this->checkoutOf($plan, $this->server)));
        $this->send($this->tap($this->payButton($plan, $this->server, $card)));
        $this->telegram()->reset();

        // Support approves it, and its customer is told as the panels' approval tells them.
        $payment = Payment::query()->sole();
        self::assertTrue($this->service(PaymentService::class)->approve($payment, 'boss'));
        $this->service(CustomerNotifier::class)->paymentSettled($payment->refresh());

        $service = Subscription::query()->sole();
        self::assertNotNull($service->meter_off_at);
        $sent = $this->telegram()->sentTo(self::CHAT);
        self::assertSame(self::text(BotText::UsageStartedOff, ['client' => $service->remote_name, 'balance' => Money::format('0'), 'need' => Money::format($this->service(Meter::class)->resumeNeed($service))]), end($sent), 'after its delivery, through the notice as well');
    }

    public function testASpecialPriceOrADiscountIsSaidToBeTheCreationFeesAlone(): void
    {
        $plan = $this->usagePlan($this->server, ['price' => '15000.00', 'first_purchase_price' => '10000.00']);
        $this->customer();
        $feeOnly = self::text(BotText::PlanUsageFeeOnly);

        $this->send($this->tap(PurchaseHandler::planCallback($plan->id)));
        self::assertStringContainsString(BotTexts::paragraphs(self::text(BotText::PlanFirstPurchase, ['regular' => Money::format('15000')]), $feeOnly), $this->said()[0], 'under the first-purchase line');

        $this->sale(percent: 10, overrides: ['plan_ids' => [$plan->id]]);
        $this->send($this->tap($this->checkoutOf($plan, $this->server)));
        self::assertStringContainsString($feeOnly, $this->said()[0], 'under the discount lines of its checkout');

        // No special price, no discount: nothing to say.
        $plain = $this->usagePlan($this->server, ['name' => 'مصرفی ساده', 'price' => '15000.00']);
        $this->send($this->tap(PurchaseHandler::planCallback($plain->id)));
        self::assertStringNotContainsString($feeOnly, $this->said()[0]);
        $this->send($this->tap($this->checkoutOf($plain, $this->server)));
        self::assertStringNotContainsString($feeOnly, $this->said()[0]);
    }

    public function testAServiceMadeOffForAnAgentsTrafficIsSaidToBeOffForAWhile(): void
    {
        $bot = $this->agentBot();
        $this->telegram()->reset();
        CurrentBot::run($bot, function () use ($bot): void {
            $this->botSettings('payg', ['payg_enabled' => true]);
            $ali = $this->wallet($this->customer(), '50000');
            $plan = $this->usagePlan($this->server);
            // Made off as the agent's traffic ran out: the wallet pays for it.
            $service = $this->meteredService($ali, $plan, $this->server, 'ali_m');
            $service->forceFill(['meter_off_at' => now(), 'meter_off_reason' => 'pool', 'meter_panel_off' => true])->save();
            $this->traffic($bot, 0);
            $order = $this->purchaseOrder($ali, $plan, $this->server, ['status' => OrderStatus::Fulfilled, 'subscription_id' => $service->id]);

            $this->service(ServiceCard::class)->sendSettled(self::CHAT, $order->refresh());
        });

        $said = $this->said();
        self::assertSame(self::text(BotText::UsageStartedPaused, ['client' => 'ali_m']), end($said), 'nothing to top up');
        self::assertSame([], $this->callbacks(count($this->calls()) - 1));
    }

    /** The plan's details as the bot words a usage plan, its creation fee as `$fee` says it. */
    private function details(Plan $plan, string $fee): string
    {
        return self::text(BotText::PlanUsageDetails, [
            'plan' => $plan->name,
            'description' => '',
            'unit_price' => Money::format('5000'),
            'price' => $fee,
            'devices' => Messages::devices($plan->ip_limit),
        ]);
    }

    /** A usage plan's checkout on the server, its creation fee as `$fee` says it. */
    private function checkout(string $fee, string $plan = 'مصرفی'): string
    {
        return self::text(BotText::CheckoutUsage, ['plan' => $plan, 'server' => $this->server->name, 'unit_price' => Money::format('5000'), 'amount' => $fee]);
    }

    /** The service's delivery was followed by the word that it is off until a top-up — with the top-up button. */
    private function assertToldOff(Subscription $service, string $balance): void
    {
        $said = $this->said();
        self::assertCount(2, $said, 'its delivery, then the word');
        self::assertSame(self::text(BotText::UsageStartedOff, ['client' => $service->remote_name, 'balance' => Money::format($balance), 'need' => Money::format($this->service(Meter::class)->resumeNeed($service))]), $said[1]);
        self::assertSame([TopUpHandler::START], $this->callbacks($this->buttonsCall()), 'with the way to top up');
    }
}
