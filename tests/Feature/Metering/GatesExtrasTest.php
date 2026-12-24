<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\MeteredGates;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * A service the wallet pays as it is used takes no extra traffic, time or devices — devices would sell otherwise: it has a
 * device limit, on a panel that holds one — none offered, a quote refused in its words, on the website too; nor support's
 * days and traffic («افزایش زمان و حجم»), on the panels and wherever the services screen's rules serve.
 */
final class GatesExtrasTest extends HttpTestCase
{
    use MeteredServices;

    private Website $website;
    private User $ali;
    private Server $server;
    private Plan $usage;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->website = $this->website();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->usage = $this->usagePlan($this->server);
        $this->bearer($this->customerSession($this->ali));
    }

    public function testItTakesNoExtraTrafficTimeNorDevices(): void
    {
        $this->extraDevicesOnSale();
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $term = $this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_t');
        $extras = $this->service(CustomerExtras::class);

        foreach (ExtraKind::cases() as $kind) {
            self::assertSame(MeteredGates::EXTRAS, $extras->refusal($metered, $kind), $kind->value);
            self::assertNull($extras->refusal($term, $kind), "{$kind->value} for a service by the term");
            self::assertSame(['status' => [MeteredGates::EXTRAS]], $this->refusedWith(static fn() => $extras->quote($metered, $kind, 1)), $kind->value);
        }
        self::assertSame(['traffic' => null, 'time' => null, 'devices' => null], $extras->offersFor([$metered])[$metered->id], 'none offered');

        $path = $this->storeApi($this->website, "/subscriptions/{$metered->id}");
        self::assertSame(['traffic' => false, 'time' => false, 'devices' => false], $this->decode($this->get($path))['subscription']['extras']);
        $wallet = $this->walletMethod()->id;
        foreach (['extra-traffic' => ['gb' => 10], 'extra-time' => ['days' => 7], 'extra-devices' => ['devices' => 1]] as $route => $amount) {
            $this->assertRefusedUnder('status', MeteredGates::EXTRAS, $this->send('POST', "{$path}/{$route}", $amount + ['method_id' => $wallet], ['Idempotency-Key' => $route]), message: $route);
        }
    }

    public function testSupportGivesItNoDaysNorTraffic(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $actions = $this->service(SubscriptionActions::class);

        $allowed = $actions->allowed($metered);
        self::assertSame([false, true, true, true, true], [$allowed['extend'], $allowed['sync'], $allowed['disable'], $allowed['move'], $allowed['delete']], 'what else support does with it stands');
        self::assertSame(['status' => [MeteredGates::EXTEND]], $this->refusedWith(fn() => $actions->extend($metered, $this->panelActor(), ['days' => 5, 'traffic_gb' => 10, 'notify' => false])));

        $this->loginAsAdmin();
        $this->assertRefusedUnder('status', MeteredGates::EXTEND, $this->postJson("/api/admin/subscriptions/{$metered->id}/extend", ['days' => 3, 'traffic_gb' => 0]));
        self::assertSame([], FakeProvider::$updated, 'no panel asked');
    }
}
