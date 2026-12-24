<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Models\Website;
use App\Modules\Store\Services\CustomerCheckout;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;

/**
 * Where a plan is sold, on the website: a plan only renewed is in no list of what it sells — the plans, one plan — and is
 * refused at a purchase, yet is one to renew onto — so a sale's plans keep it (a sale takes renewals too), and the
 * servers' status lists its servers (its customers use them); a plan only bought renews nothing, its services picking
 * another. Support's own «افزودن سفارش» offers every plan.
 */
final class StorePlansSoldInTest extends HttpTestCase
{
    private Website $website;
    private User $ali;
    private Server $berlin;
    /** Sold in both, on Berlin's first inbound. */
    private Plan $plan;
    /** Only renewed, on the same inbound — and the only plan of Paris. */
    private Plan $renewalOnly;
    private Server $paris;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->website = $this->website();
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '500000.00');
        $this->berlin = $this->sellingServer('Berlin');
        $this->paris = $this->sellingServer('Paris');
        $first = $this->berlin->inbounds()->sole()->id;
        $this->plan = $this->plan(['name' => 'یک‌ماهه']);
        $this->planEntry($this->plan, $this->berlin, [$first]);
        $this->renewalOnly = $this->plan(['name' => 'قدیمی', 'price' => '90000.00', 'for_purchase' => false]);
        $this->planEntry($this->renewalOnly, $this->berlin, [$first]);
        $this->planEntry($this->renewalOnly, $this->paris);
        $this->bearer($this->customerSession($this->ali));
    }

    public function testAPlanOnlyRenewedIsNotSoldYetIsOnSaleAndItsServersOnTheStatusPage(): void
    {
        $this->sale('فروش', 10, ['plan_ids' => [$this->plan->id, $this->renewalOnly->id]]);

        $groups = $this->decode($this->get($this->storeApi($this->website, '/plans')))['groups'];
        self::assertSame([$this->plan->id], array_column(array_merge(...array_column($groups, 'plans')), 'id'), 'only renewed: not sold');
        $one = $this->get($this->storeApi($this->website, "/plans/{$this->renewalOnly->id}"));
        self::assertSame(404, $one->getStatusCode());
        self::assertSame([$this->plan->id, $this->renewalOnly->id], $this->decode($this->get($this->storeApi($this->website, '/sales')))['sales'][0]['plan_ids'], 'among the plans a sale holds for: its renewals are on sale');
        self::assertSame([$this->berlin->id, $this->paris->id], array_column($this->decode($this->get($this->storeApi($this->website, '/status')))['servers'], 'id'), "Paris sells nothing new, yet its plan's customers use it");

        $response = $this->send('POST', $this->storeApi($this->website, '/orders'), ['plan_id' => $this->renewalOnly->id, 'server_id' => $this->berlin->id, 'method_id' => $this->walletMethod()->id], ['Idempotency-Key' => 'buy-1']);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([CustomerCheckout::NOT_ON_SALE], $this->decode($response)['errors']['plan_id'] ?? null);
        self::assertSame([0, '500000.00'], [Order::query()->count(), $this->ali->balance()]);
    }

    public function testAPlanOnlyRenewedIsOneToRenewOntoAndAPlanOnlyBoughtRenewsNothing(): void
    {
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->berlin, 'ali_1'));

        $plans = $this->renewalPlans($service);
        self::assertSame([[$this->plan->id, true], [$this->renewalOnly->id, false]], array_map(static fn(array $plan): array => [$plan['id'], $plan['current']], $plans), 'its own first, then the plan only renewed');

        $this->plan->forceFill(['for_renewal' => false])->save();
        $row = $this->decode($this->get($this->storeApi($this->website, '/subscriptions')))['subscriptions'][0];
        self::assertSame([false, true], [$row['renewable'], $row['plan_change']], 'its own plan renews nothing: another is picked');
        self::assertSame([[$this->renewalOnly->id, false]], array_map(static fn(array $plan): array => [$plan['id'], $plan['current']], $this->renewalPlans($service)));
        $preview = $this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal"));
        $this->assertRefusedUnder('plan_id', CustomerCheckout::PICK_A_PLAN, $preview);
    }

    public function testSupportsOwnOrderOffersEveryPlan(): void
    {
        $this->loginAsAdmin();

        $response = $this->send('POST', "/api/admin/users/{$this->ali->id}/orders", ['plan_id' => $this->renewalOnly->id, 'server_id' => $this->paris->id, 'payment' => 'free'], ['X-Requested-With' => 'XMLHttpRequest', 'Idempotency-Key' => 'manual-1']);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('fulfilled', $this->decode($response)['order']['status'], 'a plan only renewed, made by hand all the same');
    }

    /** @return list<array<string, mixed>> What `GET …/renewal-plans` lists for the service. */
    private function renewalPlans(Subscription $service): array
    {
        $response = $this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal-plans"));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['plans'];
    }
}
