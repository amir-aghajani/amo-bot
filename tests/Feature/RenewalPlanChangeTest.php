<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\RenewalRefusal;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\RenewalSettings;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * «تغییر پلن در تمدید»: a service with a plan renews on its own plan or — while the switch is on, as it is by default —
 * on another plan on sale on its server that is sold on the same inbounds (its client stays where it is), at that plan's
 * price; delivered, the renewal moves it onto that plan (`plan_was` keeps the one it replaced, which its refund puts
 * back), and «تمدید خودکار» renews it on the new one. A service without a plan picks among them all, as before.
 */
final class RenewalPlanChangeTest extends BotTestCase
{
    private User $ali;
    private Server $server;
    /** Its own plan: 120,000 Toman for 30 days and 30 GB, on the first inbound. */
    private Plan $own;
    /** On the first inbound too: 90,000 Toman for 30 days and 50 GB. */
    private Plan $same;
    /** On the second inbound: another product. */
    private Plan $other;
    /** On the whole server. */
    private Plan $whole;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 12:00:00');
        $this->withoutQr();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $first = $this->server->inbounds()->sole()->id;
        $second = $this->inbound($this->server, '2')->id;
        $this->own = $this->plan(['name' => 'برنز']);
        $this->planEntry($this->own, $this->server, [$first]);
        $this->same = $this->plan(['name' => 'نقره', 'price' => '90000.00', 'traffic_gb' => 50]);
        $this->planEntry($this->same, $this->server, [$first]);
        $this->other = $this->plan(['name' => 'طلا']);
        $this->planEntry($this->other, $this->server, [$second]);
        $this->whole = $this->plan(['name' => 'الماس'], $this->server);
        // Off sale: never offered.
        $hidden = $this->plan(['name' => 'قدیمی', 'is_active' => false]);
        $this->planEntry($hidden, $this->server, [$first]);
    }

    public function testAServiceMayRenewOntoThePlansSoldOnItsInboundsAtTheirPrice(): void
    {
        $service = $this->newService();
        $renewals = $this->service(CustomerRenewal::class);

        self::assertSame([$this->own->id, $this->same->id], $renewals->choices($service)->modelKeys(), 'its own first, then the one on the same inbound');
        self::assertTrue($renewals->planChange($service));
        self::assertSame([$this->own->id, $this->same->id], array_map(static fn(Plan $plan): int => $plan->id, $renewals->picks($service)['plans']));
        self::assertSame('120000.00', $renewals->preview($service)?->quote->amount(), 'its own plan by default');
        $preview = $renewals->preview($service, $this->same->id) ?? self::fail('No preview.');
        self::assertSame(['90000.00', 80 * Traffic::GIGABYTE], [$preview->quote->amount(), $preview->after->traffic_limit_bytes], 'the plan picked: its price, its traffic on top');
        foreach ([$this->other, $this->whole] as $plan) {
            self::assertSame(RenewalRefusal::PlanNotOffered, $renewals->refusal($service, $plan->id), "{$plan->name}: another inbound, another product");
        }

        // Its own plan with no entry on the server any more: which inbounds its client is on is not known.
        $this->own->servers()->delete();
        self::assertSame([$this->own->id], $renewals->choices($service->refresh())->modelKeys());
    }

    public function testTheSwitchOffLeavesItsOwnPlanAlone(): void
    {
        $this->botSettings('renewal', ['renewal_plan_change' => false]);
        $service = $this->newService();
        $renewals = $this->service(CustomerRenewal::class);

        self::assertFalse($this->service(RenewalSettings::class)->planChange());
        self::assertSame([$this->own->id], $renewals->choices($service)->modelKeys());
        self::assertFalse($renewals->planChange($service));
        self::assertSame(RenewalRefusal::PlanNotOffered, $renewals->refusal($service, $this->same->id));
    }

    public function testAServiceWhoseOwnPlanNoLongerRenewsItPicksAmongTheOthers(): void
    {
        $service = $this->newService();
        // Its plan gives nothing now.
        $this->own->forceFill(['duration_hours' => 0, 'traffic_gb' => 0])->save();
        $renewals = $this->service(CustomerRenewal::class);

        self::assertSame(RenewalRefusal::PickAPlan, $renewals->refusal($service->refresh()));
        self::assertSame([$this->same->id], array_map(static fn(Plan $plan): int => $plan->id, $renewals->picks($service)['plans']));
        self::assertNotNull($renewals->preview($service, $this->same->id));
    }

    public function testDeliveredItMovesTheServiceOntoThePlanAndItsRefundMovesItBack(): void
    {
        $service = $this->newService();

        $renewal = $this->renewOn($service, $this->same);

        self::assertSame([$this->same->id, $this->own->id, false], [$service->plan_id, $renewal->plan_was, $renewal->gave_plan], 'on the new plan; the one it replaced kept');
        self::assertSame(80 * Traffic::GIGABYTE, $service->traffic_limit_bytes);

        $this->service(PaymentActions::class)->refund($renewal->payments()->firstOrFail(), $this->panelActor(), null);

        self::assertSame([$this->own->id, 30 * Traffic::GIGABYTE], [$service->refresh()->plan_id, $service->traffic_limit_bytes], 'back on its own plan, as it was');
    }

    public function testThePlanBeforeIsHandedOnToTheNextRenewalAndPutBackWhileItExists(): void
    {
        $service = $this->newService();
        $switched = $this->renewOn($service, $this->same);
        // Its period begun, renewed again on the plan it moved to.
        Carbon::setTestNow('2026-11-10 12:00:00');
        $again = $this->renewOn($service, $this->same);
        self::assertNull($again->plan_was, 'no plan changed');
        $refund = fn(Order $order) => $this->service(PaymentActions::class)->refund($order->payments()->firstOrFail(), $this->panelActor(), null);

        $refund($switched);
        self::assertSame([$this->same->id, $this->own->id], [$service->refresh()->plan_id, $again->refresh()->plan_was], 'the switch refunded while the next stands: the plan before handed on to it');
        $refund($again);
        self::assertSame($this->own->id, $service->refresh()->plan_id, 'both refunded: back on its own plan');

        // A plan before that is gone stays gone: the service keeps the one it has.
        $other = $this->mirrored($this->subscription($this->ali, $this->own, $this->server, 'ali_2'));
        $moved = $this->renewOn($other, $this->same);
        $this->own->delete();
        $refund($moved);
        self::assertSame($this->same->id, $other->refresh()->plan_id);
    }

    public function testARenewalReplacingOneOntoAnotherPlanGoesOnFromThePlanBefore(): void
    {
        $service = $this->newService();
        $switched = $this->renewOn($service, $this->same);

        $back = $this->renewOn($service, $this->own);

        self::assertSame([$back->id, $this->own->id, null], [$switched->refresh()->replaced_by, $service->plan_id, $back->refresh()->plan_was], 'the switch replaced: on its own plan, which it never left');
    }

    public function testAutomaticRenewalFollowsTheNewPlan(): void
    {
        $service = $this->newService(['auto_renew' => true]);
        $this->renewOn($service, $this->same);
        // The period in use over (its renewed period begun), the deadline two days off.
        Carbon::setTestNow('2026-12-07 12:00:00');
        $this->wallet($this->ali, '300000');

        $this->service(AutoRenewal::class)->renew($service->refresh());

        $order = Order::query()->latest('id')->firstOrFail();
        self::assertSame([OrderStatus::Fulfilled, $this->same->id, '90000.00'], [$order->status, $order->plan_id, $order->amount], 'on the plan it moved to, at its price');
    }

    public function testAServiceWithoutAPlanPicksAmongAllAsBefore(): void
    {
        $service = $this->claimedSubscription($this->ali, $this->server, 'ali_link');

        self::assertSame([$this->own->id, $this->same->id, $this->other->id, $this->whole->id], $this->service(CustomerRenewal::class)->choices($service)->modelKeys());
        self::assertFalse($this->service(CustomerRenewal::class)->planChange($service));
    }

    private function renewOn(Subscription $service, Plan $plan): Order
    {
        $this->service(WalletService::class)->credit($service->user, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openRenewal($service->user, $service, $plan, RenewalMethod::Extend, replacesSeen: CustomerRenewal::ahead($service)->modelKeys());
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        $service->refresh();

        return $order;
    }

    /** @param array<string, mixed> $state */
    private function newService(array $state = []): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $this->own, $this->server, 'ali_1', $state));
    }
}
