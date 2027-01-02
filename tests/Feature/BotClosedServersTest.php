<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\ServerFreezes;
use App\Modules\Subscriptions\Tasks\SendRemindersTask;
use App\Modules\Telegram\Handlers\CustomServiceHandler;
use App\Modules\Telegram\Handlers\ExtrasHandler;
use App\Modules\Telegram\Handlers\MenuHandler;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\RenewalHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;

/**
 * A server whose purchases or renewals the owner closed, and one whose services are frozen, as the bot's customer meets
 * them: nothing new is offered where purchases are closed, a renewal that is closed says why when it is asked for, and
 * the reminders promise none.
 */
final class BotClosedServersTest extends BotTestCase
{
    private User $ali;
    private Server $server;
    private Plan $plan;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->fakePanel();
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '1000000');
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
        $this->service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1', ['expires_at' => now()->addDays(2)]));
    }

    public function testAFrozenServicesScreenSaysWhyAndNothingOfItIsRenewed(): void
    {
        $this->service(ServerFreezes::class)->freeze($this->server, ['reason' => 'قطعی دیتاسنتر', 'notify' => false], $this->panelActor());
        Carbon::setTestNow(now()->addDays(9));

        $this->send($this->tap(MenuHandler::subscriptionsCallback(1)));
        self::assertContains(SubscriptionHandler::serviceCallback($this->service->id), $this->offered(), 'on their list all the same');

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->service->id)));
        $screen = $this->lastSaid();
        self::assertStringContainsString(self::text(BotText::ServiceStatusFrozen), $screen);
        self::assertStringContainsString(self::text(BotText::ServiceFrozenHint, ['note' => self::text(BotText::AdminNote, ['comment' => 'قطعی دیتاسنتر'])]), $screen);
        self::assertStringContainsString(Messages::expiry(now()->addDays(2), 0), $screen, 'two days left, nine days on');
        $renew = SubscriptionHandler::serviceCallback($this->service->id, 'renew');
        self::assertContains($renew, $this->offered());

        $this->send($this->tap($renew));
        self::assertSame(self::text(BotText::RenewFrozen), $this->popup(), 'asked for, it says why');

        $this->send($this->tap(MenuHandler::renewalsCallback(1)));
        $listed = RenewalHandler::checkoutCallback($this->service->id, 1);
        self::assertContains($listed, $this->offered(), 'from «تمدید سرویس» too');
        $this->send($this->tap($listed));
        self::assertSame(self::text(BotText::RenewFrozen), $this->popup());
        self::assertSame(0, Order::query()->count());
    }

    public function testNothingOfAFrozenServiceIsChangedFromItsScreenNorByAButtonOfBefore(): void
    {
        $this->walletMethod();
        $this->extrasOnSale();
        $id = $this->service->id;
        $link = $this->service->subscription_url;
        $buttons = [
            'rotate' => SubscriptionHandler::serviceCallback($id, 'rotate'),
            'traffic' => ExtrasHandler::screenCallback($id, ExtraKind::Traffic),
            'time' => ExtrasHandler::screenCallback($id, ExtraKind::Time),
            'auto renewal' => SubscriptionHandler::autoRenewCallback($id, true),
        ];
        $this->send($this->tap(SubscriptionHandler::serviceCallback($id)));
        self::assertSame([], array_diff($buttons, $this->offered()), 'while it runs');
        $this->service(ServerFreezes::class)->freeze($this->server, ['notify' => false], $this->panelActor());

        $this->send($this->tap(SubscriptionHandler::serviceCallback($id)));
        self::assertSame([], array_intersect($buttons, $this->offered()));
        $this->send($this->tap($buttons['rotate']));
        self::assertSame([self::text(BotText::ServiceInactive)], $this->said());
        self::assertSame([[], $link], [FakeProvider::$rotated, $this->service->refresh()->subscription_url], 'its link is the one it had');
        foreach ([$buttons['traffic'], $buttons['time'], ExtrasHandler::checkoutCallback($id, ExtraKind::Traffic, 10)] as $extra) {
            $this->send($this->tap($extra));
            self::assertSame(CustomerExtras::FROZEN, $this->popup(), $extra);
        }
        $this->send($this->tap($buttons['auto renewal']));
        self::assertSame(AutoRenewal::FROZEN, $this->popup());
        self::assertFalse($this->service->refresh()->auto_renew);
        self::assertSame([0, '1000000.00'], [Order::query()->count(), $this->ali->balance()], 'and nothing is charged');
    }

    public function testAClosedRenewalIsToldSoWhereverItIsAskedFor(): void
    {
        $this->server->forceFill(['renewals_closed_at' => now()])->save();

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->service->id)));
        $renew = SubscriptionHandler::serviceCallback($this->service->id, 'renew');
        self::assertContains($renew, $this->offered());
        $this->send($this->tap($renew));
        self::assertSame(self::text(BotText::RenewClosed), $this->popup());
        $this->send($this->tap(RenewalHandler::payCallback($this->service->id, 0, $this->walletMethod()->id)));
        self::assertSame(self::text(BotText::RenewClosed), $this->popup());
        self::assertSame(0, Order::query()->count());

        $this->send($this->tap(MenuHandler::renewalsCallback(1)));
        $listed = RenewalHandler::checkoutCallback($this->service->id, 1);
        self::assertContains($listed, $this->offered(), 'from «تمدید سرویس» too');
        $this->send($this->tap($listed));
        self::assertSame(self::text(BotText::RenewClosed), $this->popup());
    }

    public function testClosedRenewalsCloseExtraTimeAndTheAutomaticRenewalButNotExtraTraffic(): void
    {
        $this->walletMethod();
        $this->extrasOnSale();
        $id = $this->service->id;
        $this->server->forceFill(['renewals_closed_at' => now()])->save();

        $this->send($this->tap(ExtrasHandler::screenCallback($id, ExtraKind::Time)));
        self::assertSame(CustomerExtras::TIME_CLOSED, $this->popup());
        $this->send($this->tap(ExtrasHandler::screenCallback($id, ExtraKind::Traffic)));
        self::assertContains(ExtrasHandler::checkoutCallback($id, ExtraKind::Traffic, 10), $this->offered());

        $this->send($this->tap(SubscriptionHandler::autoRenewCallback($id, true)));
        self::assertSame(AutoRenewal::CLOSED, $this->popup());
        self::assertFalse($this->service->refresh()->auto_renew);
        self::assertSame([0, '1000000.00'], [Order::query()->count(), $this->ali->balance()]);
    }

    public function testAServerClosedToPurchasesIsNotOfferedAndAnOldButtonSellsNothing(): void
    {
        $other = $this->sellingServer('فنلاند');
        $plan = $this->plan(['name' => 'دوماهه'], [$this->server, $other]);
        $pay = $this->payButton($plan, $this->server, $this->walletMethod());
        $this->send($this->tap($this->checkoutOf($plan, $this->server)));
        self::assertContains($pay, $this->offered(), 'a checkout drawn while it sells');
        $this->server->forceFill(['sales_closed_at' => now()])->save();

        $this->send($this->tap(MenuHandler::categoryCallback(null)));
        self::assertNotContains(PurchaseHandler::planCallback($this->plan->id), $this->offered(), 'the plan sold there alone');
        self::assertContains(PurchaseHandler::planCallback($plan->id), $this->offered());

        $this->send($this->tap($pay));
        self::assertSame([self::text(BotText::PlanNoServer)], $this->said());
        self::assertSame(0, Order::query()->count());
    }

    public function testABuiltServiceIsRenewedThoughItsServersPurchasesAreClosed(): void
    {
        $this->customServicesOn([$this->server]);
        $this->service->forceFill(['plan_id' => null])->save();
        $this->plan->servers()->delete();
        $this->server->forceFill(['sales_closed_at' => now()])->save();

        $this->send($this->tap(MenuHandler::categoryCallback(null)));
        self::assertNotContains(CustomServiceHandler::PREFIX, $this->offered(), 'nothing new is built');
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->service->id)));
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->service->id, 'renew')));
        self::assertContains(CustomServiceHandler::renewalCallback($this->service->id, 0), $this->offered());
        $wallet = $this->walletMethod();
        $this->send($this->tap(CustomServiceHandler::renewalCheckoutCallback($this->service->id, 0, 50, 30)));
        self::assertStringContainsString('سرویس دلخواه · ۵۰ گیگ · ۳۰ روز', $this->lastSaid());
        self::assertNotSame([], array_filter($this->offered(), static fn(string $callback): bool => str_contains($callback, ":{$wallet->id}:")), 'with the ways to pay for it');
    }

    public function testTheRemindersPromiseNoRenewalWhileItIsClosed(): void
    {
        $this->botSettings('reminders', ['expiry_reminder' => true, 'expiry_reminder_days' => 3, 'traffic_reminder' => true, 'traffic_reminder_percent' => 80]);
        $low = $this->subscription($this->ali, $this->plan, $this->server, 'ali_2', ['expires_at' => now()->addDays(20), 'download_bytes' => 29 * Traffic::GIGABYTE]);
        $this->server->forceFill(['renewals_closed_at' => now()])->save();

        $this->telegram()->reset();
        $this->service(SendRemindersTask::class)->run();
        $said = $this->said();
        self::assertCount(2, $said);
        self::assertContains(self::text(BotText::ExpiryReminderClosed, [
            'client' => 'ali_1',
            'expires' => Messages::expiry($this->service->expires_at, $this->service->duration_hours),
            'remaining' => Messages::bytes(30 * Traffic::GIGABYTE),
        ]), $said);
        self::assertContains(self::text(BotText::TrafficReminderClosed, [
            'percent' => Messages::percent($low->usedBytes(), $low->traffic_limit_bytes),
            'client' => 'ali_2',
            'remaining' => Messages::bytes(Traffic::GIGABYTE),
            'traffic' => Messages::traffic($low->traffic_limit_bytes),
            'expires' => Messages::expiry($low->expires_at, $low->duration_hours),
        ]), $said);
    }

    public function testAFrozenServiceIsNotReminded(): void
    {
        $this->botSettings('reminders', ['expiry_reminder' => true, 'expiry_reminder_days' => 3, 'traffic_reminder' => false, 'traffic_reminder_percent' => 80]);
        $this->service(ServerFreezes::class)->freeze($this->server, ['notify' => false], $this->panelActor());

        $this->telegram()->reset();
        $this->service(SendRemindersTask::class)->run();
        self::assertSame([], $this->said());
    }
}
