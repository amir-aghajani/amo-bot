<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\MeteredGates;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Enums\RenewalRefusal;
use App\Modules\Subscriptions\Exceptions\AutoRenewUnavailableException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;

/**
 * A service the wallet pays as it is used is never renewed: not on its plan, not onto another plan of its server (while
 * plans may change on renewal, a fixed plan sold on the same inbounds would otherwise be offered), not with a package
 * built — not even once its plan is gone — and it is not in the bot's «♻️ تمدید سرویس» list; the website says so in its
 * own words. Nor is it renewed by «تمدید خودکار», whose switch is refused in its words. A service by the term is renewed as
 * before, and never onto a plan the wallet pays as used.
 */
final class GatesRenewalTest extends HttpTestCase
{
    use MeteredServices;

    private Website $website;
    private User $ali;
    private Server $server;
    private Plan $usage;
    private Plan $monthly;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->website = $this->website();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->usage = $this->usagePlan($this->server);
        $this->monthly = $this->plan([], $this->server);
        $this->bearer($this->customerSession($this->ali));
    }

    public function testAMeteredServiceIsRenewedOnNothingItsCustomerMightPick(): void
    {
        $this->customServicesOn([$this->server]);
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        // Its plan gone: a service without a plan picks one, or builds a package — but not this one.
        $planless = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_p', ['plan_id' => null]);
        $term = $this->subscription($this->ali, $this->monthly, $this->server, 'ali_t');
        // A fixed plan of the same server, sold on the same inbounds: what plans changing on renewal would offer.
        $quarterly = $this->plan(['name' => 'سه‌ماهه', 'duration_hours' => 3 * 720, 'traffic_gb' => 90], $this->server);
        $renewals = $this->service(CustomerRenewal::class);

        foreach ([$metered, $planless] as $service) {
            $service->refresh();
            self::assertNull($renewals->planFor($service), $service->remote_name);
            self::assertSame([], $renewals->choices($service)->all(), "{$service->remote_name}: the plans on sale on its server are not offered");
            self::assertFalse($renewals->planChange($service));
            self::assertFalse(CustomerRenewal::picksPlan($service));
            self::assertFalse($renewals->buildable($service), 'the builder is on, but not for it');
            self::assertSame(['plans' => [], 'builds' => false], $renewals->picks($service));
            self::assertSame(RenewalRefusal::NotRenewable, $renewals->refusal($service));
            self::assertSame(RenewalRefusal::NotRenewable, $renewals->refusal($service, $this->monthly->id), 'nor onto a plan named');
            self::assertNull($renewals->preview($service));
        }
        self::assertSame([$metered->id => false, $planless->id => false, $term->id => true], $renewals->planChanges([$metered, $planless, $term]));
        self::assertSame([$metered->id => false, $planless->id => false], $renewals->pickable([$metered, $planless]));
        self::assertSame([$metered->id => null, $planless->id => null], $renewals->plansFor([$metered, $planless]));
        self::assertSame([$term->id], CustomerRenewal::candidates($this->ali->id)->pluck('id')->all(), 'the bot lists the one by the term alone');

        self::assertSame($this->monthly->id, $renewals->planFor($term)?->id, 'the term service renews on its plan');
        self::assertSame([$this->monthly->id, $quarterly->id], $renewals->choices($term)->modelKeys(), 'or onto the other fixed plan — never onto the plan the wallet pays as used');
    }

    public function testTheWebsiteOffersItNoRenewalAndSaysWhy(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $path = $this->storeApi($this->website, "/subscriptions/{$metered->id}");

        $row = $this->decode($this->get($path))['subscription'];
        self::assertSame([false, false, false, false], [$row['renewable'], $row['picks_plan'], $row['plan_change'], $row['auto_renew']['offered']]);
        $this->assertRefusedUnder('status', MeteredGates::RENEWAL, $this->get("{$path}/renewal"));
        $this->assertRefusedUnder('status', MeteredGates::RENEWAL, $this->get("{$path}/renewal?plan_id={$this->monthly->id}"), message: 'onto another plan');
        self::assertSame(['plans' => [], 'custom_services' => false], $this->decode($this->get("{$path}/renewal-plans")));
    }

    public function testAutoRenewalPassesItByAndItsSwitchIsRefusedInItsWords(): void
    {
        $this->walletMethod()->forceFill(['enabled' => true])->save();
        // A switch left on (a row brought or written so) renews nothing, even within the days of a deadline.
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m', ['auto_renew' => true, 'expires_at' => now()->addDay()]);
        $autoRenewal = $this->service(AutoRenewal::class);

        self::assertFalse($autoRenewal->offeredFor($metered->refresh()));
        self::assertNotContains($metered->id, array_map(static fn(Subscription $due): int => $due->id, $autoRenewal->due()));
        try {
            $autoRenewal->set($metered, true);
            self::fail('switched on');
        } catch (AutoRenewUnavailableException $e) {
            self::assertSame(MeteredGates::AUTO_RENEW, $e->getMessage());
        }
        $autoRenewal->set($metered, false);
        self::assertFalse($metered->refresh()->auto_renew, 'off always');

        $this->assertRefusedUnder('auto_renew', MeteredGates::AUTO_RENEW, $this->patchJson($this->storeApi($this->website, "/subscriptions/{$metered->id}"), ['auto_renew' => true]));
    }
}
