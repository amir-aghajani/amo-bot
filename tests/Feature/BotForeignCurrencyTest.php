<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\CustomServices;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Telegram\Handlers\CustomServiceHandler;
use App\Modules\Telegram\Handlers\ExtrasHandler;
use App\Modules\Telegram\Handlers\RenewalHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Handlers\TopUpHandler;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\DailyReport;
use App\Modules\Telegram\Reports\ReportSender;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\ForeignAmount;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * The bot's customer doors with prices and payments in another currency («نرخ ارز»): a way to pay asked in dollars says
 * what it asks under the checkout — the price written in dollars as written, after the customer's discounts, else the
 * Toman converted — and its page says the sum it asks in them, as the payment keeps it; an extra written in a currency
 * asks its exact sum for the amount bought. What a currency refuses is said in its own words at every door, a way to
 * pay whose currency lost its rate too. A pay button charges what its screen showed: a wallet tap after the rate moved
 * draws the checkout again and charges nothing. The notices and the report group say what a payment asked in another
 * currency really moved: what it was worth, its sum there beside it; the daily report's takings count that worth.
 */
final class BotForeignCurrencyTest extends BotTestCase
{
    /** What a customer reads of anything priced in Tether while its rate is not usable. */
    private const PAUSED = 'قیمت این مورد به تتر است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.';

    private User $ali;
    private Server $server;
    private PaymentMethod $dollars;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-11 16:35:00');
        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->nowPayments();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->dollars = $this->nowPaymentsMethod('NOWPayments', rate: 0);
        $this->cardMethod();
        $this->rate(Currency::USD, '100000');
    }

    public function testAWayAskedInDollarsSaysWhatItAsksUnderTheCheckout(): void
    {
        $toman = $this->plan(['price' => '500000.00'], $this->server);
        $fixed = $this->plan(['name' => 'دلاری', 'price' => '500000.00', 'fixed_prices' => ['USD' => '3.00']], $this->server);

        $this->send($this->tap($this->checkoutOf($toman, $this->server)));
        $said = $this->said()[0];
        self::assertStringContainsString($this->line('5.00'), $said, 'its Toman at the shop\'s dollar rate');
        self::assertSame(1, substr_count($said, '💵'), 'a line for the way asked in dollars alone: a card asks Toman');

        $this->send($this->tap($this->checkoutOf($fixed, $this->server)));
        self::assertStringContainsString($this->line('3.00'), $this->said()[0], 'its price written in dollars, as written');

        $this->ali->forceFill(['discount_percent' => 10])->save();
        $this->send($this->tap($this->checkoutOf($fixed, $this->server)));
        self::assertStringContainsString($this->line('2.70'), $this->said()[0], 'less the share the customer\'s discount took off the Toman');
        self::assertStringContainsString("\u{2068}2.70 USD\u{2069}", $this->said()[0], 'set apart: its digits before its code on a Persian line');
    }

    /** The shop's «نمایش قیمت» is how its Toman reads; a sum in dollars is written as it is, to the cent. */
    public function testTheDollarsBesideAPriceAreNeverInTheShopsDisplay(): void
    {
        $this->botSettings('prices', ['price_custom_currency' => 'toman', 'price_custom_zeros' => 3, 'price_custom_unit' => 'ت', 'price_bot_messages' => 'custom']);

        // 999 Toman is less than a cent: a cent, never «0.00».
        foreach (['999.00' => ['۰٫۹۹۹ ت', '0.01'], '1234567.00' => ['۱٬۲۳۴٫۵۶۷ ت', '12.35'], '500000000.00' => ['۵۰۰٬۰۰۰ ت', '5000.00']] as $price => [$toman, $dollars]) {
            $plan = $this->plan(['price' => $price], $this->server);
            $this->send($this->tap($this->checkoutOf($plan, $this->server)));
            self::assertStringContainsString("<b>{$toman}</b>", $this->said()[0]);
            self::assertStringContainsString($this->line($dollars), $this->said()[0], (string) $price);
        }
    }

    public function testATopUpsCheckoutSaysItsDollarsConverted(): void
    {
        $this->send($this->tap(TopUpHandler::checkoutCallback(100000)));

        self::assertStringContainsString($this->line('1.00'), $this->said()[0], 'nothing written in dollars: its Toman at the shop\'s rate');
    }

    public function testAFreeCheckoutSaysNoSumInDollars(): void
    {
        $free = $this->plan(['price' => '0.00'], $this->server);

        $this->send($this->tap($this->checkoutOf($free, $this->server)));

        self::assertStringNotContainsString('💵', $this->said()[0]);
    }

    public function testThePageSaysTheSumItAsksInDollarsAsThePaymentKeepsIt(): void
    {
        $fixed = $this->plan(['name' => 'دلاری', 'price' => '500000.00', 'fixed_prices' => ['USD' => '3.00']], $this->server);

        $this->send($this->tap($this->payButton($fixed, $this->server, $this->dollars)));

        $payment = Payment::query()->sole();
        self::assertSame([Currency::USD, '3.00'], [$payment->currency, $payment->currency_amount]);
        $said = $this->said();
        self::assertCount(1, $said);
        self::assertStringContainsString(Money::format('500000'), $said[0], 'the Toman, as ever');
        self::assertStringEndsWith(self::text(BotText::PayOnlineCurrency, ['currency' => 'دلار آمریکا', 'currency_amount' => ForeignAmount::value(Currency::USD, '3.00')]), $said[0], 'and the dollars its page asks under it');
    }

    public function testAPageAskedInTomanSaysNoOtherSum(): void
    {
        $this->cubePay();
        $online = $this->cubePayMethod();
        $plan = $this->plan(on: $this->server);

        $this->send($this->tap($this->payButton($plan, $this->server, $online)));

        self::assertSame(1, Payment::query()->count());
        self::assertStringNotContainsString('💵', $this->said()[0]);
        self::assertStringNotContainsString('/terms', $this->said()[0], 'what paying accepts is said of Telegram Stars alone');
    }

    public function testAnExtraWrittenInDollarsAsksItsExactSumForTheAmountBought(): void
    {
        // A way with a dollar rate of its own: the Toman converted at it would ask 0.34 (30,000 ÷ 90,000, rounded up).
        $own = $this->nowPaymentsMethod('NOWPayments (90)', rate: 90_000);
        $this->extrasOnSale(['extras_currency' => 'USD', 'extra_traffic_price' => '0.03', 'extra_traffic_options' => [], 'extra_time_price' => '0.01', 'extra_time_options' => []]);
        $plan = $this->plan(on: $this->server);
        $service = $this->mirrored($this->subscription($this->ali, $plan, $this->server, 'ali_1'));
        $checkout = ExtrasHandler::checkoutCallback($service->id, ExtraKind::Traffic, 10);

        $this->send($this->tap($checkout));

        self::assertStringContainsString(Money::format('30000'), $this->said()[0], '10 GB at a dollar\'s 100,000: 3,000 Toman a GB');
        self::assertStringContainsString($this->line('0.30', 'NOWPayments (90)'), $this->said()[0], '10 × 0.03 dollars as written, never the Toman converted');

        $this->send($this->tap(CallbackData::build($checkout, $own->id)));

        $payment = Payment::query()->sole();
        self::assertSame([Currency::USD, '0.30'], [$payment->currency, $payment->currency_amount], 'what its checkout showed');
        self::assertSame(['USD' => '0.30'], $payment->order->pricedIn());
    }

    public function testEveryDoorACurrencyRefusesSaysItsWords(): void
    {
        $this->rate(Currency::USDT, '100000');
        $tether = $this->plan(['name' => 'تتری', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '1.20', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '120000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $this->server);
        $this->plan(['name' => 'تومانی'], $this->server);
        $this->extrasOnSale(['extras_currency' => 'USDT', 'extra_traffic_price' => '0.03', 'extra_traffic_options' => [], 'extra_time_price' => '0.01', 'extra_time_options' => []]);
        $this->customServicesOn([$this->server], ['custom_currency' => 'USDT', 'custom_traffic_tiers' => [['from' => 1, 'price' => '0.03']], 'custom_days_tiers' => [['from' => 1, 'price' => '0.02']]]);
        $own = $this->mirrored($this->subscription($this->ali, $tether, $this->server, 'ali_1'));
        $claimed = $this->claimedSubscription($this->ali, $this->server, 'ali_2');
        $this->wallet($this->ali, '1000000');
        $wallet = $this->walletMethod();
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false]]]);

        foreach ([
            'its renewal, the other plans to pick under the words' => RenewalHandler::checkoutCallback($own->id),
            'its renewal paid' => RenewalHandler::payCallback($own->id, 0, $wallet->id),
            'a built service' => CustomServiceHandler::checkoutCallback(10, 30, $this->server->id),
            'a built renewal' => CustomServiceHandler::renewalCheckoutCallback($claimed->id, 0, 10, 30),
        ] as $door => $data) {
            $this->send($this->tap($data));
            self::assertStringContainsString(self::PAUSED, $this->lastSaid(), $door);
        }
        foreach ([
            'its extras' => ExtrasHandler::screenCallback($own->id, ExtraKind::Traffic),
            'an extra\'s checkout' => ExtrasHandler::checkoutCallback($own->id, ExtraKind::Traffic, 10),
            'an extra paid' => CallbackData::build(ExtrasHandler::checkoutCallback($own->id, ExtraKind::Traffic, 10), $wallet->id),
        ] as $door => $data) {
            $this->send($this->tap($data));
            self::assertSame(self::PAUSED, $this->popup(), $door);
        }
        self::assertSame([0, '1000000.00'], [Order::query()->count(), $this->ali->balance()], 'nothing ordered, nothing charged');

        // Extras switched off: their own words, whatever their currency.
        $this->botSettings('extras', ['extras_enabled' => false]);
        $this->send($this->tap(ExtrasHandler::screenCallback($own->id, ExtraKind::Traffic)));
        self::assertSame(self::text(BotText::ExtraUnavailable), $this->popup());
    }

    public function testAPricePastTheMostAtTheRateNowIsSaidInItsOwnWords(): void
    {
        // 900 Tether a GB: 90,000,000 Toman at 100,000 — within the most an extra's or a tier's price may be —, past it at 200,000.
        $this->rate(Currency::USDT, '100000');
        $this->extrasOnSale(['extras_currency' => 'USDT', 'extra_traffic_price' => '900', 'extra_traffic_options' => [], 'extra_time_price' => '0.01', 'extra_time_options' => []]);
        $this->customServicesOn([$this->server], ['custom_currency' => 'USDT', 'custom_traffic_tiers' => [['from' => 1, 'price' => '900']], 'custom_days_tiers' => [['from' => 1, 'price' => '0.02']]]);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan(on: $this->server), $this->server, 'ali_1'));
        $this->wallet($this->ali, '1000000');
        $this->rate(Currency::USDT, '200000');

        $this->send($this->tap(ExtrasHandler::checkoutCallback($service->id, ExtraKind::Traffic, 1)));
        self::assertSame(CustomerExtras::TOO_MUCH, $this->popup(), 'an extra');
        $this->send($this->tap(CallbackData::build(ExtrasHandler::checkoutCallback($service->id, ExtraKind::Traffic, 1), $this->walletMethod()->id)));
        self::assertSame(CustomerExtras::TOO_MUCH, $this->popup(), 'an extra paid');
        $this->send($this->tap(CustomServiceHandler::checkoutCallback(1, 30, $this->server->id)));
        self::assertSame([CustomServices::TOO_MUCH], $this->said(), 'a built service: never a failure');
        self::assertSame([0, '1000000.00'], [Order::query()->count(), $this->ali->balance()]);
    }

    public function testAServiceOnAPlanWhoseCurrencyStoppedSaysSoWhereverItIsRenewed(): void
    {
        $this->rate(Currency::USDT, '100000');
        $tether = $this->plan(['name' => 'تتری', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '1.20', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '120000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $this->server);
        $own = $this->mirrored($this->subscription($this->ali, $tether, $this->server, 'ali_1', ['expires_at' => now()->addDay()]));
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false]]]);

        $this->send($this->tap(RenewalHandler::checkoutCallback($own->id)));
        self::assertSame(self::PAUSED, $this->popup(), 'no other plan to pick: its words alone');

        $this->send($this->tap(SubscriptionHandler::autoRenewCallback($own->id, true)));
        self::assertSame(self::PAUSED, $this->popup(), '«تمدید خودکار» tapped on a screen drawn before');
        self::assertFalse($own->refresh()->auto_renew);

        $this->send($this->tap(SubscriptionHandler::autoRenewCallback($own->id, false)));
        self::assertSame(self::text(BotText::AutoRenewDisabled), $this->popup(), 'switched off as ever');
    }

    public function testAWayRefusedForAnotherReasonSaysNothingOfItsCurrency(): void
    {
        $logs = $this->logs();
        $plan = $this->plan(['price' => '500000.00'], $this->server);
        $this->send($this->tap($this->checkoutOf($plan, $this->server)));
        $this->dollars->forceFill(['max_amount' => '100000.00'])->save();

        $this->send($this->tap($this->payButton($plan, $this->server, $this->dollars)));

        self::assertNull($this->popup(), 'its bounds: the checkout drawn again without it, as ever');
        self::assertNotContains($this->payButton($plan, $this->server, $this->dollars), $this->callbacks($this->buttonsCall()));
        self::assertFalse($logs->hasErrorThatContains('failed'));
    }

    public function testAWayWhoseCurrencyLostItsRateSaysSoAndTakesNothing(): void
    {
        $plan = $this->plan(['price' => '500000.00'], $this->server);
        $this->send($this->tap($this->checkoutOf($plan, $this->server)));
        self::assertContains($this->payButton($plan, $this->server, $this->dollars), $this->callbacks(0));

        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => false]]]);
        $this->send($this->tap($this->payButton($plan, $this->server, $this->dollars)));

        self::assertSame(MethodUnavailableException::currency($this->dollars, Currency::USD)->getMessage(), $this->popup());
        self::assertNotContains($this->payButton($plan, $this->server, $this->dollars), $this->callbacks($this->buttonsCall()), 'the checkout again, without it');
        self::assertSame([0, 0], [Order::query()->count(), Payment::query()->count()]);
    }

    public function testAWalletTapAfterTheRateMovedDrawsTheCheckoutAgainAndChargesNothing(): void
    {
        $this->rate(Currency::USDT, '100000');
        $tether = $this->plan(['name' => 'تتری', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '1.20', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '120000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $this->server);
        $this->wallet($this->ali, '500000');
        $wallet = $this->payButton($tether, $this->server, $this->walletMethod());
        $this->send($this->tap($this->checkoutOf($tether, $this->server)));
        self::assertStringContainsString(Money::format('120000'), $this->said()[0]);

        $this->rate(Currency::USDT, '110000');
        self::assertSame('132000.00', (string) Plan::query()->findOrFail($tether->id)->price, 'repriced at the new rate');
        $this->send($this->tap($wallet));

        self::assertStringContainsString(Money::format('132000'), $this->lastSaid(), 'the checkout at its price now');
        self::assertSame([0, '500000.00'], [Order::query()->count(), $this->ali->balance()], 'nothing the customer did not see is taken');

        $this->send($this->tap($wallet));

        self::assertSame([OrderStatus::Fulfilled, '368000.00'], [Order::query()->sole()->status, $this->ali->balance()], 'the price it showed, charged');
    }

    public function testACardTapAfterTheRateMovedShowsTheSumToPayFirst(): void
    {
        $this->rate(Currency::USDT, '100000');
        $tether = $this->plan(['name' => 'تتری', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '1.20', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '120000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $this->server);
        $card = PaymentMethod::query()->where('driver', 'manual')->firstOrFail();
        $this->send($this->tap($this->checkoutOf($tether, $this->server)));

        $this->rate(Currency::USDT, '110000');
        $this->send($this->tap($this->payButton($tether, $this->server, $card)));

        self::assertSame([$this->cardInstructions('132000')], $this->said(), 'its card and the sum it asks now, before anything is paid');
        self::assertSame('132000.00', Payment::query()->sole()->amount);
    }

    public function testTheNoticesSayWhatAPaymentInDollarsWasWorth(): void
    {
        $referrer = $this->customer(['telegram_id' => 7004, 'username' => 'nima']);
        [$order, $payment] = $this->paidInDollars(['invoice' => ['to_wallet' => true]]);
        $notifier = $this->service(CustomerNotifier::class);

        $notifier->paymentCredited($payment);
        self::assertSame([self::text(BotText::PaymentCredited, ['amount' => Money::format('300000'), 'order' => $order->id, 'balance' => Messages::balance('0')])], $this->telegram()->sentTo(self::TELEGRAM_ID), 'its 3.00 dollars at 100,000: never the order\'s 500,000');

        $this->telegram()->reset();
        $payment->forceFill(['status' => PaymentStatus::Refunded, 'invoice' => null])->save();
        $notifier->paymentRefunded($payment->refresh());
        self::assertStringStartsWith(self::text(BotText::PaymentRefunded, ['amount' => Money::format('300000'), 'order' => $order->id, 'note' => '', 'balance' => Messages::balance('0')]), $this->telegram()->sentTo(self::TELEGRAM_ID)[0]);

        $this->telegram()->reset();
        ReferralCommission::query()->create(['payment_id' => $payment->id, 'referrer_id' => $referrer->id, 'rate' => 10, 'commission' => '30000.00']);
        // The default wording leaves out what the referral paid: a shop that says it.
        $this->service(BotTexts::class)->save(BotText::ReferralCommission, '💰 %commission% از پرداخت %paid%');
        $notifier->commissionSettled($payment);
        self::assertSame(['💰 ' . Money::format('30000') . ' از پرداخت ' . Money::format('300000')], $this->telegram()->sentTo(7004), '10% of what the referral\'s dollars were worth, and that worth');
    }

    public function testTheReportGroupSaysWhatAPaymentInDollarsMovedAndItsSumThere(): void
    {
        $this->reportGroup();
        [, $payment] = $this->paidInDollars(['invoice' => ['to_wallet' => true]]);
        $dollars = " (\u{200F}\u{2068}3.00 USD\u{2069})";
        $method = " · \u{200F}\u{2068}NOWPayments\u{2069}";

        $this->service(ShopReports::class)->latePayment($payment);

        $late = (string) ReportMessage::query()->where('topic', Topic::Wallet->value)->latest('id')->value('text');
        self::assertStringContainsString('💰 ' . Money::format('300000') . $dollars . $method, $late, 'what went to the wallet: what its dollars were worth');

        // Where support may give the customer their due by hand: what came in is the figure, the order's Toman named apart.
        $due = '💳 مبلغ: ارزش ' . Money::format('300000') . $dollars . '؛ سفارش ' . Money::format('500000') . $method;
        $reports = $this->service(ShopReports::class);
        foreach ([
            'held' => static fn() => $reports->heldPayment($payment, 'np-1', 'underpaid', null),
            'paid besides' => static fn() => $reports->paidBesides($payment, 'np-1', 'paid again'),
            'a return not asked' => static fn() => $reports->unaskedReturn($payment, 'np-1', 'tx-9', 'dropped', true),
        ] as $report => $send) {
            $send();
            self::assertStringContainsString($due, (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text'), $report);
        }

        [$sold] = $this->paidInDollars();
        $this->service(ShopReports::class)->orderDelivered($sold);

        $sale = (string) ReportMessage::query()->where('topic', Topic::Purchases->value)->latest('id')->value('text');
        self::assertStringContainsString('💳 مبلغ: ' . Money::format('300000') . $dollars . $method, $sale, 'a sale: what its payment brought in, as the daily income counts it');

        // Sent as Telegram takes them: no run of direction marks it would change (the fake's check, at the test's end).
        $this->telegram()->reset();
        $this->service(ReportSender::class)->flush();
        self::assertCount(5, array_filter(array_column(array_column($this->telegram()->history, 'params'), 'text'), static fn(string $text): bool => str_contains($text, $dollars)));
    }

    public function testTheCustomersPaymentsInTheGroupSayTheirDollarsAndCountWhatTheyWereWorth(): void
    {
        $threads = $this->reportGroup();
        $this->admin(['telegram_id' => self::GROUP_ADMIN, 'username' => 'boss']);
        [, $payment] = $this->paidInDollars();

        $this->send($this->groupTap("uh:p:{$this->ali->id}", 5252, $threads['users']));

        $text = (string) $this->params(0)['text'];
        self::assertStringContainsString("پرداخت \u{200E}#{$payment->id} · ارزش " . Money::format('300000') . " (\u{200F}\u{2068}3.00 USD\u{2069})؛ سفارش " . Money::format('500000') . ' · NOWPayments', $text, 'what it was worth — as «واریزها» counts it —, the order\'s Toman apart');
        self::assertStringContainsString('💳 واریزها: ' . Money::format('300000') . ' در ۱ پرداخت موفق، جدا از کیف پول', $text, 'what came in: what its dollars were worth');
    }

    public function testTheDailyReportsTakingsCountWhatPaymentsInDollarsWereWorth(): void
    {
        $this->paidInDollars();
        $card = PaymentMethod::query()->where('driver', 'manual')->firstOrFail();
        $this->cardPayment($this->topUpOrder($this->ali, '100000', ['status' => OrderStatus::Fulfilled]), $card, ['status' => PaymentStatus::Paid, 'paid_at' => now(), 'amount' => '100000.00']);

        $figures = $this->service(DailyReport::class)->figures(Carbon::now());

        self::assertSame('400000.00', $figures->income, 'the dollars at what they were worth, the card\'s Toman');
        self::assertEqualsCanonicalizing(['300000.00', '100000.00'], array_column($figures->methods, 'total'), 'by method too');
        self::assertSame('500000.00', $figures->sales['purchase']['amount'] ?? null, 'the sale stays the order\'s Toman');
    }

    /** «NOWPayments: 5.00 USD» under a checkout, as the bot fills its line in. */
    private function line(string $dollars, string $method = 'NOWPayments'): string
    {
        return self::text(BotText::CheckoutMethodCurrency, ['payment_method' => PremiumText::name($method, null), 'currency_amount' => ForeignAmount::value(Currency::USD, $dollars)]);
    }

    /** `$currency` priced by hand at `$rate` Toman, a plan's Toman rounded up to the thousand. */
    private function rate(Currency $currency, string $rate): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => [$currency->value => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate]], 'rounding_step' => 1000]);
    }

    /**
     * A purchase of 500,000 Toman paid with NOWPayments at its fixed price of 3.00 dollars, a dollar worth 100,000.
     *
     * @param array<string, mixed> $overrides The payment's
     * @return array{Order, Payment}
     */
    private function paidInDollars(array $overrides = []): array
    {
        $plan = $this->plan(['price' => '500000.00', 'fixed_prices' => ['USD' => '3.00']], $this->server);
        $order = $this->purchaseOrder($this->ali, $plan, $this->server, ['status' => OrderStatus::Fulfilled, 'amount' => '500000.00', 'paid_at' => now()]);
        $payment = Payment::query()->create($overrides + [
            'order_id' => $order->id,
            'payment_method_id' => $this->dollars->id,
            'status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'amount' => '500000.00',
            'currency' => Currency::USD,
            'currency_amount' => '3.00',
            'currency_rate' => '100000',
            'worth' => '300000.00',
        ]);

        return [$order, $payment];
    }
}
