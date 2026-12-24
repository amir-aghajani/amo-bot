<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handlers\CheckoutScreen;
use App\Modules\Telegram\Handlers\CustomServiceHandler;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\RenewalHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Session\SessionStore;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\TextCatalog;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * «♻️ تمدید سرویس» in the bot once a renewal of the service is ahead — delivered, its period not begun —, which a renewal
 * now replaces, its money kept: the checkout warns of it under whatever its wording says, the service's screen says the
 * service is renewed and from when, a pay button carries what its checkout showed — a change since redraws the checkout
 * with a popup, nothing paid —, a renewal paid replaces what it showed (its confirmation and the report group say which),
 * and one that went to the wallet instead says so in place of the checkout. And «🔁 تمدید با پلن دیگر»: the own plan's
 * checkout offers the plans of its server sold on its inbounds, the own plan marked among them, and a renewal onto one
 * says «پلن: A ← B» — its checkout, its confirmation, the report group, and its «پرداخت دوباره».
 */
final class BotRenewalReplaceTest extends BotTestCase
{
    /** The service's deadline as the fixture makes it — 30 days from the test's now: the period in use ends there. */
    private const DEADLINE = '2026-10-19 12:00:00';

    private User $ali;
    private Server $server;
    private Plan $plan;
    private Subscription $subscription;
    private PaymentMethod $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-19 12:00:00');
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(on: $this->server);
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '500000.00');
        $this->wallet = $this->walletMethod();
        // 18 GB of its 30 used, 12 left.
        $this->subscription = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1', ['download_bytes' => Traffic::bytesOfGb(18)]));
    }

    public function testTheCheckoutWarnsOfTheRenewalAheadItReplacesWhateverTheCheckoutSays(): void
    {
        $ahead = $this->renew($this->subscription);
        $this->service(BotTexts::class)->save(BotText::RenewCheckout, '🧾 تمدید <code>%client%</code> به مبلغ %amount%');

        $this->send($this->tap($this->renewButton()));

        [$text] = $this->said();
        self::assertStringStartsWith('🧾 تمدید <code>ali_1</code> به مبلغ', $text, "the owner's wording, without a word of what is replaced");
        self::assertStringEndsWith($this->warning(), $text, 'the warning under it all the same, by code — last, over the ways to pay');
        $seen = $this->service(CustomerRenewal::class)->fingerprint($this->subscription->refresh());
        self::assertSame(substr(sha1((string) $ahead->id), 0, 8), $seen);
        self::assertSame(RenewalHandler::payCallback($this->subscription->id, 0, $this->wallet->id, seen: $seen), $this->callbacks(0)[0], 'its pay button carries what it showed replaced');

        $fresh = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_2'));
        $this->send($this->tap(SubscriptionHandler::serviceCallback($fresh->id, 'renew')));
        self::assertStringNotContainsString($this->warning(), $this->said()[0], 'nothing ahead: nothing to warn of');
        self::assertSame(CallbackData::build(RenewalHandler::PREFIX, $fresh->id, 0, $this->wallet->id, 0, 0, '-'), $this->callbacks(0)[0], 'nor anything replaced: «-»');
    }

    public function testPaidItReplacesWhatItsCheckoutShowedWhichItsConfirmationAndTheReportSay(): void
    {
        $this->reportGroup();
        $ahead = $this->renew($this->subscription);
        $this->send($this->tap($this->renewButton()));
        $pay = $this->callbacks(0)[0];

        $this->send($this->tap($pay));

        $order = Order::query()->latest('id')->firstOrFail();
        self::assertSame([OrderStatus::Fulfilled, [$ahead->id]], [$order->status, $order->replaces_seen], 'ordered with what its checkout showed replaced');
        self::assertSame($order->id, $ahead->refresh()->replaced_by, 'and replaced it');
        // Each id closed with a right-to-left mark: the Persian words and digits after it stay right to left.
        self::assertStringEndsWith(self::text(BotText::RenewedReplaced, ['orders' => "\u{200E}#{$ahead->id}\u{200F}"]), $this->said()[0], 'its confirmation says which');
        self::assertStringContainsString(
            sprintf("↪️ جایگزین تمدید \u{200E}#%d\u{200F} · یک‌ماهه · %s — مبلغش برنگشت", $ahead->id, Messages::duration(30 * 24)),
            ReportMessage::query()->where('topic', Topic::Renewals->value)->latest('id')->firstOrFail()->text,
            'so does its report: its plan and term, its money kept',
        );
    }

    public function testTheReportSetsNamesApartAsTheBotsLinesDo(): void
    {
        $this->reportGroup();
        $this->wallet($this->ali, '900000.00');
        $this->plan->forceFill(['name' => '🇩🇪 آلمان'])->save();
        $gold = $this->plan(['name' => 'Gold', 'price' => '300000.00', 'duration_hours' => 90 * 24, 'traffic_gb' => 90], $this->server);
        $ahead = $this->renew($this->subscription);

        $this->send($this->tap(RenewalHandler::checkoutCallback($this->subscription->id, 0, $gold->id)));
        $this->send($this->tap($this->callbacks(0)[0]));

        $report = ReportMessage::query()->where('topic', Topic::Renewals->value)->latest('id')->firstOrFail()->text;
        // A flag led name behind a right-to-left mark, no isolate; a Latin one isolated behind one (PremiumText::inLine()).
        self::assertStringContainsString("🔀 پلن: \u{200F}🇩🇪 آلمان ← \u{200F}\u{2068}Gold\u{2069}", $report);
        self::assertStringContainsString(sprintf("↪️ جایگزین تمدید \u{200E}#%d\u{200F} · \u{200F}🇩🇪 آلمان · %s — مبلغش برنگشت", $ahead->id, Messages::duration(30 * 24)), $report);
    }

    public function testTheReportOfAReplacedPackageBuiltSaysItsTermOnce(): void
    {
        $this->reportGroup();
        $this->wallet($this->ali, '900000.00');
        $holland = $this->sellingServer('هلند');
        $this->customServicesOn([$holland], ['custom_devices' => 3]);
        $built = $this->mirrored($this->subscription($this->ali, $this->plan(), $holland, 'ali_b', [
            'plan_id' => null,
            'traffic_limit_bytes' => Traffic::bytesOfGb(50),
            'download_bytes' => Traffic::bytesOfGb(18),
        ]));
        $checkout = CustomServiceHandler::renewalCheckoutCallback($built->id, 0, 50, 30, null);
        $this->send($this->tap($checkout));
        $this->send($this->tap($this->callbacks(0)[0]));
        $ahead = Order::query()->latest('id')->firstOrFail();

        $this->send($this->tap($checkout));
        $this->send($this->tap($this->callbacks(0)[0]));

        self::assertSame($ahead->id + 1, $ahead->refresh()->replaced_by);
        $report = ReportMessage::query()->where('topic', Topic::Renewals->value)->latest('id')->firstOrFail()->text;
        self::assertStringContainsString(sprintf("↪️ جایگزین تمدید \u{200E}#%d\u{200F} · %s — مبلغش برنگشت", $ahead->id, Order::builtName(50, 30)), $report, 'its name says its days: not twice');
    }

    public function testTheReportOfAFreeRenewalReplacedSaysNothingOfItsMoney(): void
    {
        $this->reportGroup();
        $ahead = $this->renew($this->subscription);
        $ahead->forceFill(['amount' => '0.00'])->save();

        $this->send($this->tap($this->renewButton()));
        $this->send($this->tap($this->callbacks(0)[0]));

        self::assertNotNull($ahead->refresh()->replaced_by);
        $line = sprintf("↪️ جایگزین تمدید \u{200E}#%d\u{200F} · یک‌ماهه · %s", $ahead->id, Messages::duration(30 * 24));
        $report = ReportMessage::query()->where('topic', Topic::Renewals->value)->latest('id')->firstOrFail()->text;
        self::assertStringContainsString($line . "\n", $report . "\n", 'it had no money to keep');
        self::assertStringNotContainsString('مبلغش برنگشت', $report);
    }

    public function testAPayButtonWhoseCheckoutShowedOtherwiseRedrawsItWithAPopupAndOrdersNothing(): void
    {
        $this->send($this->tap($this->renewButton()));
        $nothing = $this->callbacks(0)[0];
        // Renewed meanwhile elsewhere (the website): ahead now, which that checkout never showed.
        $ahead = $this->renew($this->subscription);
        $balance = $this->ali->balance();

        $this->send($this->tap($nothing));
        self::assertSame(['answerCallbackQuery', 'editMessageText'], $this->calls());
        self::assertSame([self::text(BotText::RenewalChanged), 'true'], [$this->popup(), $this->params(0)['show_alert'] ?? null], 'it changed');
        self::assertStringEndsWith($this->warning(), $this->said()[0], 'the checkout as it is now: replacing the renewal delivered meanwhile');
        self::assertSame([1, $balance], [Order::query()->count(), $this->ali->balance()], 'nothing ordered, nothing paid');

        // Drawn while it was ahead, its period begun since — or taken back —: nothing replaced any more.
        $replacing = $this->callbacks(1)[0];
        $ahead->forceFill(['taken_back_at' => Carbon::now()])->save();
        $this->send($this->tap($replacing));
        self::assertSame(self::text(BotText::RenewalChanged), $this->popup());
        self::assertStringNotContainsString($this->warning(), $this->said()[0]);
        self::assertSame(1, Order::query()->count());

        // A button drawn before buttons carried what they replace showed nothing replaced.
        $ahead->forceFill(['taken_back_at' => null])->save();
        $this->send($this->tap($this->renewButton()));
        $this->send($this->tap(CallbackData::build(RenewalHandler::checkoutCallback($this->subscription->id), $this->wallet->id)));
        self::assertSame(self::text(BotText::RenewalChanged), $this->popup());
        self::assertSame([1, $balance], [Order::query()->count(), $this->ali->balance()]);
    }

    public function testARenewalPaidThatWentToTheWalletSaysSoInPlaceOfTheCheckout(): void
    {
        $this->renew($this->subscription);
        $this->send($this->tap($this->renewButton()));
        $preview = $this->service(CustomerRenewal::class)->preview($this->subscription->refresh()) ?? self::fail('No preview.');
        $balance = $this->ali->balance();
        $this->telegram()->reset();

        // A door that showed nothing replaced while a renewal is ahead: its delivery would replace what it never showed.
        $ctx = new Context($this->tap($this->renewButton()), $this->service(BotApi::class), $this->ali, $this->service(SessionStore::class)->load(self::CHAT));
        $this->service(CheckoutScreen::class)->buy(
            $ctx,
            $this->wallet,
            OrderType::Renewal,
            $preview->quote->amount(),
            fn(?OrderKey $key): Order => $this->service(OrderService::class)->openPreviewed($this->ali, $this->subscription, $preview, $key),
            RenewalHandler::checkoutCallback($this->subscription->id),
            static fn() => self::fail('Not drawn again.'),
            $this->subscription->id,
        );

        $order = Order::query()->latest('id')->firstOrFail();
        self::assertSame(OrderStatus::Cancelled, $order->status, 'not renewed: cancelled, its money in the wallet');
        self::assertSame($balance, $this->ali->balance());
        self::assertContains(self::text(BotText::RenewalToWallet), $this->said(), 'said so in place of the checkout');
        self::assertNotContains(self::text(BotText::OrderNotPending), $this->said(), 'never that it cannot be paid');
        self::assertContains(SubscriptionHandler::serviceCallback($this->subscription->id), $this->offered(), 'with the way to the service, to renew it again');

        // Its payment reminder's «پرداخت دوباره» says the same.
        $this->send($this->tap(PurchaseHandler::reopenCallback($order->id)));
        self::assertSame([self::text(BotText::RenewalToWallet)], $this->said());
        self::assertSame([SubscriptionHandler::serviceCallback($this->subscription->id)], $this->callbacks(0));
    }

    public function testTheServiceScreenSaysItIsRenewedAndFromWhenItsRenewedPeriodRuns(): void
    {
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->subscription->id)));
        self::assertStringNotContainsString('🔄', $this->said()[0], 'nothing ahead');

        $this->renew($this->subscription);
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->subscription->id)));
        self::assertStringContainsString(self::text(BotText::ServiceRenewedAhead, ['date' => Persian::date(Carbon::parse(self::DEADLINE))]), $this->said()[0], 'renewed: from the end of the period in use');

        $waiting = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_2', ['starts_at' => null, 'expires_at' => null]));
        $this->renew($waiting);
        $this->send($this->tap(SubscriptionHandler::serviceCallback($waiting->id)));
        self::assertStringContainsString(self::text(BotText::ServiceRenewedAheadWaiting), $this->said()[0], 'waiting for its first connection: after its first period');
    }

    public function testTheOwnPlansCheckoutOffersThePlansOfItsInboundsAndARenewalOntoOneSaysSo(): void
    {
        $this->reportGroup();
        $id = $this->subscription->id;
        $quarter = $this->quarterPlan();
        // Pinned to one inbound — its own plan takes the whole server: another product —, and another server's.
        $pinned = $this->plan(['name' => 'ویژه']);
        $this->planEntry($pinned, $this->server, [$this->server->inbounds()->firstOrFail()->id]);
        $this->plan(['name' => 'هلند'], $this->sellingServer('هلند'));
        $picker = RenewalHandler::pickerCallback($this->subscription, 0);

        $this->send($this->tap($this->renewButton()));
        self::assertStringNotContainsString('←', $this->said()[0], 'on its own plan: no plan change');
        self::assertSame([[RenewalHandler::payCallback($id, 0, $this->wallet->id)], [$picker], [SubscriptionHandler::serviceCallback($id)]], $this->rows());
        self::assertSame(self::text(BotText::RenewOtherPlan), $this->inlineKeyboard(0)[1][0]['text']);

        $this->send($this->tap($picker));
        self::assertSame([self::text(BotText::RenewPickPlan, ['client' => 'ali_1'])], $this->said());
        self::assertSame([RenewalHandler::checkoutCallback($id), RenewalHandler::checkoutCallback($id, 0, $quarter->id), RenewalHandler::checkoutCallback($id)], $this->callbacks(0), "its own plan first, then the quarter sold on its inbounds — neither the pinned one nor another server's —; back to its own plan's checkout");
        self::assertSame(self::text(BotText::RenewCurrentPlan, [
            'plan' => 'یک‌ماهه',
            'traffic' => Messages::traffic(Traffic::bytesOfGb(30)),
            'duration' => Messages::duration(30 * 24),
            'price' => Money::format('120000'),
        ]), $this->inlineKeyboard(0)[0][0]['text'], 'its own marked');

        $this->send($this->tap(RenewalHandler::checkoutCallback($id, 0, $quarter->id)));
        $change = self::text(BotText::RenewPlanChange, ['plan_was' => 'یک‌ماهه', 'plan' => 'سه‌ماهه']);
        self::assertStringContainsString($change, $this->said()[0], 'its checkout says it changes plans');
        self::assertStringContainsString('<b>' . Money::format('300000') . '</b>', $this->said()[0], "at the quarter's price");
        $pay = RenewalHandler::payCallback($id, 0, $this->wallet->id, $quarter->id);
        self::assertSame([$pay, $picker], $this->callbacks(0), 'paid on the quarter, or back to the plans');

        $this->send($this->tap($pay));
        $order = Order::query()->sole();
        self::assertSame([OrderStatus::Fulfilled, $quarter->id, $this->plan->id, '300000.00'], [$order->status, $order->plan_id, $order->plan_was, $order->amount]);
        self::assertSame($quarter->id, $this->subscription->refresh()->plan_id, 'the quarter is its plan now');
        self::assertStringContainsString($change, $this->said()[0], 'its confirmation says so');
        self::assertStringContainsString('🔀 پلن: یک‌ماهه ← سه‌ماهه', ReportMessage::query()->where('topic', Topic::Renewals->value)->sole()->text, 'and its report');
    }

    public function testTheOwnPlansCheckoutOfARenewalAheadOntoItSaysThePlanItsDeliveryChangesFrom(): void
    {
        $this->wallet($this->ali, '900000.00');
        $quarter = $this->quarterPlan();
        $ahead = $this->renewOntoTheQuarter($quarter);
        $change = self::text(BotText::RenewPlanChange, ['plan_was' => 'یک‌ماهه', 'plan' => 'سه‌ماهه']);

        // Its own plan reads the quarter's now; the renewal ahead it replaces takes it back to the month's.
        $this->send($this->tap($this->renewButton()));
        self::assertStringContainsString($change, $this->said()[0], 'from the plan the renewal ahead leaves it on');
        $this->send($this->tap($this->callbacks(0)[0]));

        $order = Order::query()->latest('id')->firstOrFail();
        self::assertSame([OrderStatus::Fulfilled, $quarter->id, $this->plan->id, $order->id], [$order->status, $order->plan_id, $order->plan_was, $ahead->refresh()->replaced_by], 'as its delivery records it');
        self::assertStringContainsString($change, $this->said()[0], 'its confirmation says the same');
    }

    public function testACheckoutBackOnThePlanTheRenewalAheadLeavesItOnSaysNoPlanChange(): void
    {
        $this->wallet($this->ali, '2000000.00');
        $quarter = $this->quarterPlan();
        $ahead = $this->renewOntoTheQuarter($quarter);

        $this->send($this->tap(RenewalHandler::checkoutCallback($this->subscription->id, 0, $this->plan->id)));
        self::assertStringNotContainsString('←', $this->said()[0], "the month's: the plan it is on once the renewal ahead is replaced");
        $this->send($this->tap($this->callbacks(0)[0]));

        $order = Order::query()->latest('id')->firstOrFail();
        self::assertSame([OrderStatus::Fulfilled, $this->plan->id, null, $order->id], [$order->status, $order->plan_id, $order->plan_was, $ahead->refresh()->replaced_by], 'as its delivery records it');
        self::assertSame($this->plan->id, $this->subscription->refresh()->plan_id);
        self::assertStringNotContainsString('←', $this->said()[0]);

        // Its plan before gone since: the renewal ahead leaves it on the quarter, which its own checkout renews.
        $old = $this->plan(['name' => 'قدیمی'], $this->server);
        $service = $this->mirrored($this->subscription($this->ali, $old, $this->server, 'ali_2'));
        $this->send($this->tap(RenewalHandler::checkoutCallback($service->id, 0, $quarter->id)));
        $this->send($this->tap($this->callbacks(0)[0]));
        $old->delete();
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'renew')));
        self::assertStringNotContainsString('←', $this->said()[0]);
        $this->send($this->tap($this->callbacks(0)[0]));
        $last = Order::query()->latest('id')->firstOrFail();
        self::assertSame([$service->id, OrderStatus::Fulfilled, null], [$last->subscription_id, $last->status, $last->plan_was], 'as its delivery records it');
    }

    public function testADoubleTapOnAPlanChangesPayButtonSaysItIsNoLongerPayable(): void
    {
        // Enough for two: a second tap is never short.
        $this->wallet($this->ali, '900000.00');
        $quarter = $this->quarterPlan();
        $this->send($this->tap(RenewalHandler::checkoutCallback($this->subscription->id, 0, $quarter->id)));
        $pay = $this->callbacks(0)[0];

        $this->send($this->tap($pay));
        self::assertSame([1, '600000.00', $quarter->id], [Order::query()->count(), $this->ali->balance(), $this->subscription->refresh()->plan_id], 'renewed onto the quarter, paid once');

        $this->send($this->tap($pay));
        self::assertSame([self::text(BotText::OrderNotPending)], $this->said(), 'the checkout was paid by the first tap — as its own plan\'s button says');
        self::assertSame([RenewalHandler::checkoutCallback($this->subscription->id)], $this->callbacks(0), 'with the way back to a fresh checkout');
        self::assertSame([1, '600000.00'], [Order::query()->count(), $this->ali->balance()], 'nothing charged again');
    }

    public function testABlankWordingOfTheWarningStoredAnyhowStillWarns(): void
    {
        $this->renew($this->subscription);
        // Never through «متن‌های ربات», which refuses it: straight into the settings.
        $this->service(Settings::class)->set('bot.text.' . BotText::RenewalReplaces->value, " \n ");

        $this->send($this->tap($this->renewButton()));

        self::assertStringEndsWith($this->warning(), $this->said()[0], "the shop's own wording of it");
    }

    public function testARenewalPaidByCardThatWentToTheWalletSaysItsMoneyWasPaidIntoIt(): void
    {
        $orders = $this->service(OrderService::class);
        $late = $orders->openRenewal($this->ali, $this->subscription, $this->plan, RenewalMethod::Extend);
        $this->renew($this->subscription);
        $this->telegram()->reset();
        $this->paidByCard($late);
        self::assertSame(OrderStatus::Cancelled, $late->refresh()->status);
        self::assertContains(self::text(BotText::RenewalNotDeliveredCredited, ['client' => $this->subscription->refresh()->shownAs(), 'order' => $late->id]), $this->said(), 'its notice says the same');

        self::assertSame([BotText::RenewalNotDeliveredCredited, BotText::RenewalToWalletCredited], ServiceCard::notRenewedTexts($late), 'never in the wallet before: paid into it');
        $this->send($this->tap(PurchaseHandler::reopenCallback($late->id)));
        self::assertSame([self::text(BotText::RenewalToWalletCredited)], $this->said());

        // One paid from the wallet: its money back there.
        $paid = $orders->openRenewal($this->ali, $this->subscription->refresh(), $this->plan, RenewalMethod::Extend);
        $this->renew($this->subscription, replacing: true);
        $this->service(PaymentService::class)->createForOrder($paid, $this->wallet);
        self::assertSame(OrderStatus::Cancelled, $paid->refresh()->status);
        self::assertSame([BotText::RenewalNotDelivered, BotText::RenewalToWallet], ServiceCard::notRenewedTexts($paid));
        $this->send($this->tap(PurchaseHandler::reopenCallback($paid->id)));
        self::assertSame([self::text(BotText::RenewalToWallet)], $this->said());
    }

    public function testAFreeRenewalThatWentToTheWalletSaysNothingOfMoney(): void
    {
        $this->reportGroup();
        $this->renew($this->subscription);
        // Free since: nothing to pay.
        $this->plan->forceFill(['price' => '0.00'])->save();
        $this->send($this->tap($this->renewButton()));
        $preview = $this->service(CustomerRenewal::class)->preview($this->subscription->refresh()) ?? self::fail('No preview.');
        self::assertSame('0.00', Money::normalize($preview->quote->amount()));
        $this->telegram()->reset();

        $ctx = new Context($this->tap($this->renewButton()), $this->service(BotApi::class), $this->ali, $this->service(SessionStore::class)->load(self::CHAT));
        $this->service(CheckoutScreen::class)->buy(
            $ctx,
            $this->wallet,
            OrderType::Renewal,
            $preview->quote->amount(),
            fn(?OrderKey $key): Order => $this->service(OrderService::class)->openPreviewed($this->ali, $this->subscription, $preview, $key),
            RenewalHandler::checkoutCallback($this->subscription->id),
            static fn() => self::fail('Not drawn again.'),
            $this->subscription->id,
        );

        $order = Order::query()->latest('id')->firstOrFail();
        self::assertSame([OrderStatus::Cancelled, '0.00'], [$order->status, $order->amount]);
        self::assertContains(self::text(BotText::RenewalToWalletFree), $this->said(), 'in place of the checkout: not a word of money');
        self::assertSame([BotText::RenewalNotDeliveredFree, BotText::RenewalToWalletFree], ServiceCard::notRenewedTexts($order), 'its notice too, once the notifier asks it');
        $report = (string) ReportMessage::query()->where('topic', Topic::Wallet->value)->latest('id')->value('text');
        self::assertStringContainsString('تمدید رایگان انجام نشد', $report);
        self::assertStringNotContainsString('مبلغ', $report);
        self::assertStringNotContainsString('💰', $report);

        $this->send($this->tap(PurchaseHandler::reopenCallback($order->id)));
        self::assertSame([self::text(BotText::RenewalToWalletFree)], $this->said());

        // Told by its payment marked so, whatever words its order keeps.
        $order->forceFill(['notes' => 'لغو شد'])->save();
        $this->send($this->tap(PurchaseHandler::reopenCallback($order->id)));
        self::assertSame([self::text(BotText::RenewalToWalletFree)], $this->said());
        self::assertSame([SubscriptionHandler::serviceCallback($this->subscription->id)], $this->callbacks(0));
    }

    public function testThePlansToPickForAServiceWithAPlanAreFiledUnderTheirCategories(): void
    {
        $monthly = $this->category(['name' => 'ماهانه']);
        $quarterly = $this->category(['name' => 'فصلی']);
        $this->plan->forceFill(['category_id' => $monthly->id])->save();
        $quarter = $this->quarterPlan();
        $quarter->forceFill(['category_id' => $quarterly->id])->save();
        $id = $this->subscription->id;
        $picker = RenewalHandler::pickerCallback($this->subscription, 0);
        self::assertSame(CallbackData::build(RenewalHandler::PREFIX, $id, 0, 'p', 1), $picker, 'its first page is no checkout: its own plan has one');

        $this->send($this->tap($picker));
        self::assertSame([self::text(BotText::RenewPickPlan, ['client' => 'ali_1'])], $this->said());
        self::assertSame([RenewalHandler::categoryCallback($id, 0, $monthly->id), RenewalHandler::categoryCallback($id, 0, $quarterly->id), RenewalHandler::checkoutCallback($id)], $this->callbacks(0), "a button per category, and back to its own plan's checkout");

        $this->send($this->tap(RenewalHandler::categoryCallback($id, 0, $quarterly->id)));
        self::assertSame([self::text(BotText::RenewCategoryPlans, ['client' => 'ali_1', 'category' => 'فصلی'])], $this->said());
        self::assertSame([RenewalHandler::checkoutCallback($id, 0, $quarter->id), $picker], $this->callbacks(0), "its plans, and back to the categories — not to its own plan's checkout");

        $this->send($this->tap(RenewalHandler::categoryCallback($id, 0, $monthly->id)));
        self::assertSame([RenewalHandler::checkoutCallback($id), $picker], $this->callbacks(0), 'its own plan in its category, opening its own checkout');
        self::assertStringStartsWith('یک‌ماهه (فعلی)', $this->inlineKeyboard(0)[0][0]['text']);

        $this->send($this->tap(RenewalHandler::checkoutCallback($id, 0, $quarter->id)));
        self::assertSame(RenewalHandler::categoryCallback($id, 0, $quarterly->id), $this->callbacks(0)[1], "back from the quarter's checkout: its category");
    }

    public function testAPickedPlansPayButtonForAServiceGivenAnotherPlanSinceRenewsOntoThePlanItShowed(): void
    {
        $claimed = $this->mirrored($this->claimedSubscription($this->ali, $this->server, 'manual_7', ['download_bytes' => Traffic::bytesOfGb(18)]));
        $quarter = $this->quarterPlan();
        $this->send($this->tap(RenewalHandler::checkoutCallback($claimed->id, 0, $quarter->id)));
        $pay = $this->callbacks(0)[0];
        // Given the month's plan by support meanwhile: nothing renewed, nothing ahead. (A renewal delivered meanwhile is
        // ahead, which its button never showed: the checkout drawn again with a popup.)
        $claimed->forceFill(['plan_id' => $this->plan->id])->save();

        $this->send($this->tap($pay));

        $order = Order::query()->sole();
        self::assertSame([OrderStatus::Fulfilled, $quarter->id, $this->plan->id, '300000.00'], [$order->status, $order->plan_id, $order->plan_was, $order->amount], 'the quarter its checkout showed, at its price: a renewal onto it now');
        self::assertSame($quarter->id, $claimed->refresh()->plan_id);
    }

    public function testAnAgentsBotSaysThePlansToPickToo(): void
    {
        $bot = $this->agentBot();

        self::assertSame([true, true, false], CurrentBot::run($bot, static fn(): array => [
            TextCatalog::says(BotText::RenewPickPlan),
            TextCatalog::says(BotText::RenewCategoryPlans),
            TextCatalog::says(BotText::RenewNoPlans),
        ]), 'a renewal onto another plan picks there; only the main shop has services without a plan, with none to pick');
    }

    public function testWithPlanChangesOffItsCheckoutIsOnItsOwnPlanAlone(): void
    {
        $quarter = $this->quarterPlan();
        $this->botSettings('renewal', ['renewal_plan_change' => false]);
        $own = $this->checkoutText();

        $this->send($this->tap($this->renewButton()));
        self::assertSame([$own], $this->said());
        self::assertNotContains(RenewalHandler::pickerCallback($this->subscription, 0), $this->callbacks(0), 'no other plan to offer');

        foreach (['the plans to pick' => RenewalHandler::pickerCallback($this->subscription, 0), 'another plan' => RenewalHandler::checkoutCallback($this->subscription->id, 0, $quarter->id), 'its pay button' => RenewalHandler::payCallback($this->subscription->id, 0, $this->wallet->id, $quarter->id)] as $case => $tap) {
            $this->send($this->tap($tap));
            self::assertSame([$own], $this->said(), "{$case}: its own plan's checkout");
        }
        self::assertSame(0, Order::query()->count());
    }

    public function testAServiceWhoseOwnPlanRenewsItNoMorePicksAmongTheOthersOfItsInbounds(): void
    {
        $quarter = $this->quarterPlan();
        // Its plan gives a renewal nothing any more.
        $this->plan->forceFill(['duration_hours' => 0, 'traffic_gb' => 0])->save();

        $this->send($this->tap($this->renewButton()));

        self::assertSame([self::text(BotText::RenewPickPlan, ['client' => 'ali_1'])], $this->said());
        self::assertSame([RenewalHandler::checkoutCallback($this->subscription->id, 0, $quarter->id), SubscriptionHandler::serviceCallback($this->subscription->id)], $this->callbacks(0), 'the quarter alone, and back to the service');
        self::assertSame(self::text(BotText::PlanButton, [
            'plan' => 'سه‌ماهه',
            'traffic' => Messages::traffic(Traffic::bytesOfGb(90)),
            'duration' => Messages::duration(90 * 24),
            'price' => Money::format('300000'),
        ]), $this->inlineKeyboard(0)[0][0]['text']);
    }

    public function testPayAgainOfARenewalOntoAnotherPlanDrawsThatPlansCheckout(): void
    {
        $quarter = $this->quarterPlan();
        $order = $this->service(OrderService::class)->openRenewal($this->ali, $this->subscription, $quarter, RenewalMethod::Extend);

        $this->send($this->tap(PurchaseHandler::reopenCallback($order->id)));
        self::assertStringContainsString(self::text(BotText::RenewPlanChange, ['plan_was' => 'یک‌ماهه', 'plan' => 'سه‌ماهه']), $this->said()[0], "the order's plan, not the service's");

        $this->send($this->tap(RenewalHandler::payCallback($this->subscription->id, 0, $this->wallet->id, $quarter->id)));
        self::assertSame([OrderStatus::Fulfilled, 1, $quarter->id], [$order->refresh()->status, Order::query()->count(), $this->subscription->refresh()->plan_id], 'paying it found that very order');
    }

    /** The warning that a renewal of ali_1 replaces the month's renewal ahead of it. */
    private function warning(): string
    {
        return self::text(BotText::RenewalReplaces, [
            'count' => '۱',
            'plans' => 'یک‌ماهه',
            'replaced' => Messages::duration(30 * 24) . ' و ' . Messages::bytes(Traffic::bytesOfGb(30)),
        ]);
    }

    /** ali_1's checkout on its own plan, nothing ahead: 30 days and 30 GB on top, its 12 GB left going on its deadline. */
    private function checkoutText(): string
    {
        return self::text(BotText::RenewCheckout, [
            'client' => 'ali_1',
            'plan' => 'یک‌ماهه',
            'duration' => Messages::duration(30 * 24),
            'traffic' => Messages::traffic(Traffic::bytesOfGb(30)),
            'devices' => Messages::devices(1),
            'devices_from' => '',
            'amount' => Money::format('120000'),
            'expires' => Messages::expiry(Carbon::parse('2026-11-18 12:00:00'), 60 * 24),
            'remaining' => Messages::bytes(Traffic::bytesOfGb(42)),
            'leftover' => self::text(BotText::RenewalLeftoverUntil, [
                'expiring' => Messages::bytes(Traffic::bytesOfGb(12)),
                'date' => Persian::date(Carbon::parse(self::DEADLINE)),
                'next' => Messages::bytes(Traffic::bytesOfGb(30)),
            ]),
        ]);
    }

    /** ali_1 renewed onto the quarter through its checkout: the renewal ahead, which made the quarter its plan. */
    private function renewOntoTheQuarter(Plan $quarter): Order
    {
        $this->send($this->tap(RenewalHandler::checkoutCallback($this->subscription->id, 0, $quarter->id)));
        $this->send($this->tap($this->callbacks(0)[0]));
        $ahead = Order::query()->latest('id')->firstOrFail();
        self::assertSame([OrderStatus::Fulfilled, $this->plan->id, $quarter->id], [$ahead->status, $ahead->plan_was, $this->subscription->refresh()->plan_id]);
        self::assertSame([$ahead->id], CustomerRenewal::ahead($this->subscription)->modelKeys());

        return $ahead;
    }

    /** A three-month plan (300,000 Toman, 90 days, 90 GB) on ali_1's server, on the whole of it as its own plan is. */
    private function quarterPlan(): Plan
    {
        return $this->plan(['name' => 'سه‌ماهه', 'price' => '300000.00', 'duration_hours' => 90 * 24, 'traffic_gb' => 90], $this->server);
    }

    /** The service screen's «تمدید سرویس». */
    private function renewButton(): string
    {
        return SubscriptionHandler::serviceCallback($this->subscription->id, 'renew');
    }

    /** @return list<list<string>> The callback data of the first call's buttons, row by row. */
    private function rows(): array
    {
        return array_map(static fn(array $row): array => array_column($row, 'callback_data'), $this->inlineKeyboard(0));
    }
}
