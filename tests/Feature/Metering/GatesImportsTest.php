<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Imports\Budget;
use App\Modules\Imports\Choices;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedCustomer;
use App\Modules\Imports\Records\ImportedService;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\Feature\Imports\Core\ImportTestCase;

/**
 * A service brought from another bot is never metered, and never put on a plan the wallet pays as used: one whose plan the
 * import links to such a plan comes without a plan (renewed on one its customer picks), as one by the term comes on its.
 */
final class GatesImportsTest extends ImportTestCase
{
    use MeteredServices;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->fakePanel();
        $this->server = $this->fakeServer('آلمان');
        $this->migrator->panels = [self::fakePanelOf('p1', 'آلمان', 2)];
        $this->migrator->customers = [new ImportedCustomer('c1', 1001)];
        $this->migrator->services = [new ImportedService('s1', 'c1', 'p1', 'amir_1', planKey: 'pl1'), new ImportedService('s2', 'c1', 'p1', 'amir_2', planKey: 'pl2')];
        foreach (['amir_1', 'amir_2'] as $name) {
            FakeProvider::put($this->server, new ClientInfo($name, true, subscriptionUrl: "https://fake.test/sub/{$name}"));
        }
    }

    public function testAServiceLinkedToAPlanTheWalletPaysAsUsedComesWithoutAPlan(): void
    {
        $usage = $this->usagePlan($this->server);
        $monthly = $this->plan([], $this->server);
        $import = $this->started(['panels' => ['p1' => ['action' => Choices::SERVER, 'server_id' => $this->server->id]]]);
        // The other bot's plans as the shop's, linked as the catalog stage links them.
        $links = $this->service(Links::class);
        $links->add($import, Links::PLAN, 'pl1', $usage->id);
        $links->add($import, Links::PLAN, 'pl2', $monthly->id);

        $this->step($import, Budget::unlimited());

        $brought = Subscription::query()->orderBy('remote_name')->get();
        self::assertSame(['amir_1', 'amir_2'], $brought->pluck('remote_name')->all());
        self::assertSame([null, $monthly->id], $brought->pluck('plan_id')->all(), 'the one linked to the plan the wallet pays as used comes without it');
        self::assertSame([false, false], $brought->map(static fn(Subscription $service): bool => $service->isMetered())->all(), 'none metered');
    }
}
