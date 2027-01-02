<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Tasks\GiveGiftsTask;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServerFreezes;
use App\Modules\Subscriptions\Services\ServiceCleanup;
use App\Modules\Subscriptions\Tasks\AutoRenewTask;
use App\Modules\Subscriptions\Tasks\CleanupServicesTask;
use App\Modules\Subscriptions\Tasks\ServerFreezesTask;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;
use Tests\Support\GiftRows;

/**
 * A server whose new purchases, or whose renewals, the owner closed, and one whose services are frozen, as a customer
 * meets them on the website (the bot and the mini app ask the same rules): what is closed is offered nowhere and refused
 * when asked for all the same, while the rest goes on, and what was paid for before is delivered.
 */
final class StoreClosedServersTest extends HttpTestCase
{
    use GiftRows;

    private Website $website;
    private User $ali;
    private Server $berlin;
    private Server $paris;
    private Plan $plan;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->fakePanel();
        $this->telegram();
        $this->website = $this->website();
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '1000000');
        [$this->berlin, $this->paris] = [$this->sellingServer('Berlin'), $this->sellingServer('Paris')];
        $this->plan = $this->plan([], [$this->berlin, $this->paris]);
        $this->service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->berlin, 'ali_1', ['expires_at' => now()->addDays(10)]));
        $this->bearer($this->customerSession($this->ali));
    }

    public function testNoNewServiceIsSoldOnAServerWhosePurchasesAreClosed(): void
    {
        $paid = $this->cardPayment($this->purchaseOrder($this->ali, $this->plan, $this->berlin), $this->cardMethod());
        $this->closed(['sales_closed_at' => now()]);

        self::assertSame([$this->paris->id], $this->soldOn());
        self::assertSame(422, $this->placeOrder($this->website, $this->plan, $this->berlin, $this->walletMethod())->getStatusCode());
        self::assertSame(1, Order::query()->count(), 'nothing ordered');
        self::assertSame(200, $this->placeOrder($this->website, $this->plan, $this->paris, $this->walletMethod(), key: 'key-2')->getStatusCode(), 'the other server sells on');

        $this->service(PaymentService::class)->approve($this->receipt($paid), 'admin');
        $order = $paid->order()->firstOrFail();
        self::assertSame(OrderStatus::Fulfilled, $order->status, 'what was paid for before is delivered: ' . $order->notes);

        self::assertTrue($this->shown()['renewable']);
        self::assertSame(200, $this->renewing()->getStatusCode(), 'its services are renewed as ever');

        $this->closed(['sales_closed_at' => now()], $this->paris);
        self::assertSame([], $this->soldOn(), 'no server left: the plan is sold nowhere');
    }

    public function testABuiltServiceIsRenewedThoughNoServerTakesANewOne(): void
    {
        $this->customServicesOn([$this->berlin]);
        $this->service->forceFill(['plan_id' => null, 'traffic_limit_bytes' => Traffic::bytesOfGb(50), 'ip_limit' => 2])->save();
        $this->service->refresh();
        FakeProvider::mirror($this->service);
        $this->plan->servers()->delete();
        $this->closed(['sales_closed_at' => now()]);

        $builder = $this->decode($this->get($this->storeApi($this->website, '/custom-services')))['custom_services'];
        self::assertSame([false, []], [$builder['offered'], $builder['servers']], 'nothing new is built');
        self::assertNotSame([], $builder['traffic']['tiers'], 'but what a renewal costs is told');
        self::assertSame([10, 50, 100], $builder['traffic']['options']);
        self::assertSame([true, false], [$this->shown()['picks_plan'], $this->shown()['renewals_closed']]);
        self::assertSame(['plans' => [], 'custom_services' => true], $this->decode($this->get($this->url('/renewal-plans'))));
        self::assertSame(200, $this->get($this->url('/renewal?gb=50&days=30'))->getStatusCode());

        // Frozen: said so, and not that the builder is off.
        $this->closed(['frozen_at' => now()]);
        $this->assertRefusedUnder('status', 'سرویس‌های این سرور فعلا متوقف‌اند؛ وقتی دوباره راه افتادند می‌توانید تمدید کنید.', $this->renewing(['gb' => 50, 'days' => 30]));
        $this->closed(['frozen_at' => null]);

        // And the builder's only server frozen stops no renewal on another.
        $this->customServicesOn([$this->paris]);
        $this->closed(['frozen_at' => now()], $this->paris);
        self::assertSame(200, $this->renewing(['gb' => 50, 'days' => 30])->getStatusCode());
        self::assertSame('2027-01-10 12:00:00', $this->service->refresh()->expires_at?->toDateTimeString());

        $this->botSettings('custom_services', ['custom_enabled' => false]);
        self::assertSame([], $this->decode($this->get($this->storeApi($this->website, '/custom-services')))['custom_services']['traffic']['tiers']);
        $this->assertRefusedUnder('status', 'ساخت سرویس دلخواه الان در دسترس نیست.', $this->renewing(['gb' => 50, 'days' => 30], 'renew-2'));
    }

    public function testTheFreeServiceOfAnOrderPaidBeforeIsGivenOnTheClosedServer(): void
    {
        $week = $this->plan(['name' => 'هفتگی', 'price' => '40000.00', 'duration_hours' => 168, 'traffic_gb' => 5], $this->berlin);
        $this->giftOfferRow('نوروز', [['kind' => GiftKind::Service, 'plan_id' => $week->id]]);
        $orders = $this->service(OrderService::class);
        $payments = array_map(fn(): Payment => $this->receipt($this->cardPayment($orders->openPurchase($this->ali, $this->plan, $this->berlin), $this->cardMethod())), [1, 2]);
        $this->closed(['sales_closed_at' => now()]);

        $this->service(PaymentService::class)->approve($payments[0], 'admin');
        $gift = OrderGift::query()->where('order_id', $payments[0]->order_id)->sole();
        self::assertSame(OrderGiftStatus::Given, $gift->status);
        self::assertSame([$this->berlin->id, OrderStatus::Fulfilled], [$gift->giftOrder?->server_id, $gift->giftOrder?->status]);

        // On a frozen server nothing new is made: both wait for it, and come once it runs.
        $this->closed(['frozen_at' => now()]);
        $this->service(PaymentService::class)->approve($payments[1], 'admin');
        self::assertSame(0, OrderGift::query()->where('order_id', $payments[1]->order_id)->where('status', OrderGiftStatus::Given)->count());
        $this->closed(['frozen_at' => null]);
        $order = $payments[1]->order()->firstOrFail();
        $orders->deliver($order);
        $this->service(GiveGiftsTask::class)->run();
        self::assertSame(1, OrderGift::query()->where('order_id', $order->id)->where('status', OrderGiftStatus::Given)->count());

        self::assertNull($orders->openPurchase($this->ali, $this->plan(['name' => 'دیگر'], $this->paris), $this->paris)->gifts()->first(), 'and none is promised meanwhile');
    }

    public function testRenewalsClosedWhileARunIsUnderWayAreNotMadeByIt(): void
    {
        $this->service->forceFill(['auto_renew' => true, 'expires_at' => now()->addHours(10)])->save();
        FakeProvider::mirror($this->service);
        $renewal = $this->service(AutoRenewal::class);
        [$read] = $renewal->due();
        Server::query()->whereKey($this->berlin->id)->update(['renewals_closed_at' => now()]);

        $renewal->renew($read);
        self::assertSame([0, 1_000_000], [Order::query()->count(), (int) $this->ali->refresh()->balance()], 'nothing is charged');

        // Nor is a wallet that cannot pay told to top up for it.
        $this->wallet($this->ali, '0');
        $renewal->renew($read);
        self::assertSame([], $this->telegram()->sentTo(self::TELEGRAM_ID));
    }

    public function testNoServiceIsRenewedOnAServerWhoseRenewalsAreClosed(): void
    {
        $this->extrasOnSale();
        $this->service->forceFill(['auto_renew' => true, 'expires_at' => now()->addHours(10)])->save();
        FakeProvider::mirror($this->service);
        $this->closed(['renewals_closed_at' => now()]);

        $shown = $this->shown();
        self::assertSame([true, false, false, false], [$shown['renewals_closed'], $shown['renewable'], $shown['picks_plan'], $shown['plan_change']]);
        self::assertSame([true, false], [$shown['auto_renew']['on'], $shown['auto_renew']['offered']]);
        $this->assertRefusedUnder('auto_renew', AutoRenewal::CLOSED, $this->patchJson($this->url(), ['auto_renew' => true]));
        foreach ([$this->get($this->url('/renewal')), $this->renewing()] as $response) {
            $this->assertRefusedUnder('status', 'تمدید سرویس‌های این سرور فعلا بسته است؛ بعدا دوباره امتحان کنید یا به پشتیبانی پیام بدهید.', $response);
        }
        self::assertSame(['plans' => [], 'custom_services' => false], $this->decode($this->get($this->url('/renewal-plans'))));

        $extras = $this->service(CustomerExtras::class);
        self::assertSame([null, CustomerExtras::TIME_CLOSED], [$extras->refusal($this->service, ExtraKind::Traffic), $extras->refusal($this->service, ExtraKind::Time)], 'time is a renewal by another name; traffic is not');

        $this->service(AutoRenewTask::class)->run();
        self::assertSame(0, Order::query()->count(), 'nor by itself');
        self::assertSame([], $this->telegram()->sentTo(self::TELEGRAM_ID), 'and nobody is told their wallet failed it');
        self::assertSame(200, $this->placeOrder($this->website, $this->plan, $this->berlin, $this->walletMethod())->getStatusCode(), 'new ones are sold on');

        $this->closed(['renewals_closed_at' => null]);
        $this->service(AutoRenewTask::class)->run();
        self::assertSame('2026-12-31 22:00:00', $this->service->refresh()->expires_at?->toDateTimeString(), 'renewed once they are open again');
    }

    public function testARenewalPaidBeforeTheyClosedIsGiven(): void
    {
        $order = $this->service(OrderService::class)->createRenewal($this->ali, $this->service, $this->plan);
        $payment = $this->receipt($this->cardPayment($order, $this->cardMethod()));
        $this->closed(['renewals_closed_at' => now()]);

        $this->service(PaymentService::class)->approve($payment, 'admin');
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame('2027-01-10 12:00:00', $this->service->refresh()->expires_at?->toDateTimeString());
    }

    public function testAnEndedServiceWaitsForTheRenewalsToOpenBeforeItIsRemoved(): void
    {
        $this->botSettings('expired_services', ['expired_cleanup' => true, 'expired_cleanup_hours' => 24]);
        $this->service->forceFill(['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subHours(20)])->save();
        FakeProvider::mirror($this->service);
        $cleanup = $this->service(ServiceCleanup::class);
        self::assertSame('2026-12-01 16:00:00', $cleanup->removesAt($this->service)?->toDateTimeString());

        $this->closed(['renewals_closed_at' => now()]);
        self::assertNull($cleanup->removesAt($this->service->refresh()));
        Carbon::setTestNow(now()->addDays(3));
        $this->service(CleanupServicesTask::class)->run();
        self::assertTrue(Subscription::query()->whereKey($this->service->id)->exists(), 'nobody loses what they could not renew');

        // Opened again: a day from then.
        $this->closed(['renewals_closed_at' => null, 'renewals_opened_at' => now()]);
        self::assertSame('2026-12-05 12:00:00', $cleanup->removesAt($this->service->refresh())?->toDateTimeString());
        Carbon::setTestNow(now()->addHours(23));
        $this->service(CleanupServicesTask::class)->run();
        self::assertTrue(Subscription::query()->whereKey($this->service->id)->exists());
        Carbon::setTestNow(now()->addHours(2));
        $this->service(CleanupServicesTask::class)->run();
        self::assertFalse(Subscription::query()->whereKey($this->service->id)->exists());
    }

    public function testAFrozenServiceIsShownWithWhatIsLeftOfItAndWhy(): void
    {
        $this->extrasOnSale();
        $this->service(ServerFreezes::class)->freeze($this->berlin, ['reason' => 'قطعی دیتاسنتر'], $this->panelActor());
        $this->service(ServerFreezesTask::class)->run();
        Carbon::setTestNow(now()->addHours(5));

        $shown = $this->shown();
        self::assertSame(['frozen', ['at' => '2026-12-01T12:00:00+00:00', 'reason' => 'قطعی دیتاسنتر'], true], [$shown['status'], $shown['frozen'], $shown['renewals_closed']]);
        self::assertSame('2026-12-11T17:00:00+00:00', $shown['term']['expires_at'], 'ten days left, still');
        self::assertSame([false, false, false, false], [$shown['renewable'], $shown['auto_renew']['offered'], $shown['link_rotation'], $shown['extras']['traffic']]);
        $this->assertRefusedUnder('status', 'سرویس‌های این سرور فعلا متوقف‌اند؛ وقتی دوباره راه افتادند می‌توانید تمدید کنید.', $this->renewing());
        self::assertSame(422, $this->postJson($this->url('/rotate-link'), [])->getStatusCode());
        self::assertSame([$this->paris->id], $this->soldOn(), 'nothing new is sold there');
        self::assertSame(422, $this->placeOrder($this->website, $this->plan, $this->berlin, $this->walletMethod())->getStatusCode());

        $ended = $this->subscription($this->ali, $this->plan, $this->berlin, 'ali_2', ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay()]);
        $paris = $this->subscription($this->ali, $this->plan, $this->paris, 'ali_3');
        $listed = fn(string $status): array => array_column($this->decode($this->get($this->storeApi($this->website, "/subscriptions?status={$status}")))['subscriptions'], 'id');
        self::assertSame([[$paris->id, $this->service->id], [$this->service->id], [$paris->id], [$ended->id]], array_map($listed, ['current', 'frozen', 'active', 'expired']));
    }

    public function testWhatIsStillStoppedSellsNothingThoughItsServerWasLetRun(): void
    {
        $this->extrasOnSale();
        $freezes = $this->service(ServerFreezes::class);
        $freezes->freeze($this->berlin, [], $this->panelActor());
        $this->service(ServerFreezesTask::class)->run();
        FakeProvider::$down = [$this->berlin->id];
        $freezes->unfreeze($this->berlin->refresh(), $this->panelActor());
        $this->service(ServerFreezesTask::class)->run();

        $shown = $this->shown();
        self::assertSame(['frozen', true, false], [$shown['status'], $shown['renewals_closed'], $shown['renewable']], 'its panel has not switched it on yet');
        self::assertSame([false, false, false], [$shown['extras']['traffic'], $shown['extras']['time'], $shown['extras']['devices']]);

        FakeProvider::$down = [];
        Carbon::setTestNow(now()->addMinutes(10));
        $this->service(ServerFreezesTask::class)->run();
        $shown = $this->shown();
        self::assertSame(['active', false, true, true], [$shown['status'], $shown['renewals_closed'], $shown['renewable'], $shown['extras']['traffic']]);
    }

    public function testAPurchasePaidBeforeTheFreezeWaitsForTheServerAndIsNotLost(): void
    {
        $payment = $this->receipt($this->cardPayment($this->purchaseOrder($this->ali, $this->plan, $this->berlin), $this->cardMethod()));
        $this->service(ServerFreezes::class)->freeze($this->berlin, [], $this->panelActor());
        $this->service(PaymentService::class)->approve($payment, 'admin');

        $order = $payment->order()->firstOrFail();
        self::assertSame([OrderStatus::Failed, []], [$order->status, FakeProvider::$created], 'no new client on a frozen server: kept for support\'s retry');

        $this->service(ServerFreezes::class)->unfreeze($this->berlin->refresh(), $this->panelActor());
        $this->service(OrderActions::class)->retry($order);
        self::assertSame([OrderStatus::Fulfilled, 1], [$order->refresh()->status, count(FakeProvider::$created)]);
    }

    public function testAFrozenServiceKeepsItsRenewalWindow(): void
    {
        $this->botSettings('renewal', ['renew_window_days' => 5]);
        $shown = $this->shown()['renewal_window'];
        self::assertSame([false, '2026-12-06T12:00:00+00:00'], [$shown['open'], $shown['opens_at']]);

        $this->service(ServerFreezes::class)->freeze($this->berlin, [], $this->panelActor());
        Carbon::setTestNow(now()->addDay());
        $shown = $this->shown()['renewal_window'];
        self::assertSame([false, '2026-12-07T12:00:00+00:00'], [$shown['open'], $shown['opens_at']], 'a day later, as its end is');
    }

    public function testWhatIsStillStoppedIsRefusedARenewalForThat(): void
    {
        $freezes = $this->service(ServerFreezes::class);
        $freezes->freeze($this->berlin, [], $this->panelActor());
        $freezes->unfreeze($this->berlin->refresh(), $this->panelActor());
        $this->assertRefusedUnder('status', 'سرویس‌های این سرور فعلا متوقف‌اند؛ وقتی دوباره راه افتادند می‌توانید تمدید کنید.', $this->renewing());
    }

    public function testAServiceWithoutAPlanIsBuiltNoRenewalWhereTheyAreClosed(): void
    {
        $this->customServicesOn([$this->berlin]);
        $this->service->forceFill(['plan_id' => null, 'traffic_limit_bytes' => Traffic::bytesOfGb(50), 'ip_limit' => 2])->save();
        $this->service->refresh();
        FakeProvider::mirror($this->service);
        $this->plan->servers()->delete();
        self::assertTrue($this->shown()['picks_plan']);

        $this->closed(['renewals_closed_at' => now()]);
        self::assertFalse($this->shown()['picks_plan']);
        self::assertSame(['plans' => [], 'custom_services' => false], $this->decode($this->get($this->url('/renewal-plans'))));
        self::assertFalse($this->service(CustomerRenewal::class)->buildable($this->service->refresh()));
    }

    public function testAnEndedServiceOfAFrozenServerIsSoldNoExtra(): void
    {
        $this->extrasOnSale();
        $this->service->forceFill(['status' => SubscriptionStatus::Expired, 'download_bytes' => $this->service->traffic_limit_bytes])->save();
        $extras = $this->service(CustomerExtras::class);
        self::assertNull($extras->refusal($this->service->refresh(), ExtraKind::Traffic));
        $this->closed(['frozen_at' => now()]);
        self::assertSame(CustomerExtras::FROZEN, $extras->refusal($this->service->refresh(), ExtraKind::Traffic));
    }

    public function testARenewalBoughtSinceItsClockStartedIsNoneAheadForItsFreeze(): void
    {
        $this->service->forceFill(['starts_at' => now()->subDays(2), 'expires_at' => now()->addDays(58), 'period_ends_at' => now()->addDays(28), 'next_period_bytes' => 30 * Traffic::GIGABYTE, 'duration_hours' => 60 * 24])->save();
        [$before] = array_map(fn(int $hours): Order => Order::query()->forceCreate([
            'user_id' => $this->ali->id, 'type' => OrderType::Renewal, 'status' => OrderStatus::Fulfilled, 'plan_id' => $this->plan->id, 'server_id' => $this->berlin->id,
            'subscription_id' => $this->service->id, 'amount' => '120000', 'given_hours' => 30 * 24, 'fulfilled_at' => now()->subHours($hours),
        ]), [72, 24]);
        $ahead = fn(): array => CustomerRenewal::ahead($this->service->refresh())->modelKeys();
        $running = $ahead();

        $this->service(ServerFreezes::class)->freeze($this->berlin, [], $this->panelActor());
        Carbon::setTestNow(now()->addDays(3));
        self::assertSame([[$before->id], [$before->id]], [$running, $ahead()]);
    }

    public function testABuiltServiceIsSoldOnNoClosedServerAndDeliveredWherePaidBefore(): void
    {
        $this->customServicesOn([$this->berlin, $this->paris]);
        $orders = $this->service(OrderService::class);
        $payment = $this->receipt($this->cardPayment($orders->openCustomPurchase($this->ali, 50, 30, $this->berlin), $this->cardMethod()));
        $this->closed(['sales_closed_at' => now()]);
        $this->service(PaymentService::class)->approve($payment, 'admin');
        self::assertSame(OrderStatus::Fulfilled, $payment->order()->firstOrFail()->status, 'paid before it closed');

        $selector = $this->service(ServerSelector::class);
        self::assertSame($this->paris->id, $selector->builtOn($this->paris, 0)['server']->id);
        $this->expectException(NoServerAvailableException::class);
        $selector->builtOn($this->berlin->refresh(), 0);
    }

    public function testAFreeServiceGoesWhereItIsSoldBeforeAClosedServer(): void
    {
        $this->closed(['sales_closed_at' => now()]);
        self::assertSame([$this->paris->id], array_map(static fn(array $choice): int => $choice['server']->id, $this->service(ServerSelector::class)->promised($this->plan->refresh())));
    }

    public function testAClosedServerIsSaidToSellNothing(): void
    {
        $available = fn(): array => array_column($this->decode($this->get($this->storeApi($this->website, '/status')))['servers'], 'available', 'id');
        self::assertSame([$this->berlin->id => true, $this->paris->id => true], $available());
        $this->closed(['sales_closed_at' => now()]);
        self::assertSame([$this->berlin->id => false, $this->paris->id => true], $available());
    }

    public function testAFrozenServiceSaysSinceWhenItsServerStoppedWhateverItIsGiven(): void
    {
        $this->service(ServerFreezes::class)->freeze($this->berlin, [], $this->panelActor());
        $this->service(ServerFreezesTask::class)->run();
        Carbon::setTestNow(now()->addHours(5));
        $this->service(ProvisioningService::class)->grant($this->service->refresh(), 5, 0);
        self::assertSame('2026-12-01T12:00:00+00:00', $this->shown()['frozen']['at']);
    }

    /** @param array<string, mixed> $values */
    private function closed(array $values, ?Server $server = null): void
    {
        ($server ?? $this->berlin)->forceFill($values)->save();
        $this->service->unsetRelation('server');
    }

    /** @return list<int> The servers the plan is sold on, as the catalogue says. */
    private function soldOn(): array
    {
        $groups = $this->decode($this->get($this->storeApi($this->website, '/plans')))['groups'];

        return $groups === [] ? [] : array_column($groups[0]['plans'][0]['locations'], 'id');
    }

    /** @return array<string, mixed> The service as its page reads it. */
    private function shown(): array
    {
        return $this->decode($this->get($this->url()))['subscription'];
    }

    /** @param array<string, mixed> $with */
    private function renewing(array $with = [], string $key = 'renew-1'): ResponseInterface
    {
        return $this->send('POST', $this->url('/renewal'), $with + ['method_id' => $this->walletMethod()->id], ['Idempotency-Key' => $key]);
    }

    private function url(string $path = ''): string
    {
        return $this->storeApi($this->website, "/subscriptions/{$this->service->id}{$path}");
    }
}
