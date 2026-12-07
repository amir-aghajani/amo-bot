<?php

declare(strict_types=1);

namespace Tests\Feature\Imports\Core;

use App\Modules\Imports\Choices;
use App\Modules\Imports\Records\ImportedCustomer;
use App\Modules\Imports\Records\ImportedPanel;
use App\Modules\Imports\Records\ImportedService;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Support\Carbon;
use Tests\Support\FakeCustomPanel;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * The services stage onto a «پنل سفارشی» server whose list comes back short and says no total: a client the listing
 * does not show is read on its own, so it comes all the same — and one the panel has not is not on the panel.
 */
final class ServicesStageCustomTest extends ImportTestCase
{
    private Server $server;

    private FakeCustomPanel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 12:00:00');
        $this->panel = $this->outgoingFake(FakeCustomPanel::class);
        $raw = RecipeTest::marzban();
        // One user a page, and no total to say there are more.
        $raw['requests']['list']['query'] = [['offset', '0'], ['limit', '1']];
        unset($raw['list']['total']);
        $recipe = Recipe::parse($raw);
        $this->server = $this->panelServer('CP', [
            'driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => null, 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD, 'serves_subscriptions' => true, 'is_active' => true,
            'meta' => ['recipe' => $recipe->toArray(), CustomPass::META => CustomPass::fingerprint($recipe, 'https://panel.example', Delivery::Subscription)],
        ]);
        foreach (['other_1', 'amir_1'] as $id => $name) {
            $this->panel->users[$name] = ['id' => $id + 1, 'username' => $name, 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 1024 ** 3, 'expire' => Carbon::now()->getTimestamp() + 86400 * 10, 'subscription_url' => '/sub/' . $name, 'links' => []];
        }
        // A panel the shop speaks to with «پنل سفارشی» (an import maps a panel onto a server of its own connector).
        $this->migrator->panels = [new ImportedPanel('p1', 'CP', 'custom', 'https://panel.example', CustomDriver::KEY, null, [], 2)];
        $this->migrator->customers = [new ImportedCustomer('c1', 1001)];
        $this->migrator->services = [new ImportedService('s1', 'c1', 'p1', 'amir_1'), new ImportedService('s2', 'c1', 'p1', 'gone_1')];
    }

    public function testAClientTheShortListDoesNotShowIsReadOnItsOwn(): void
    {
        $import = $this->importAll(['panels' => ['p1' => ['action' => Choices::SERVER, 'server_id' => $this->server->id]]]);

        $service = Subscription::query()->sole();
        self::assertSame(['amir_1', 'https://panel.example/sub/amir_1'], [$service->remote_name, $service->subscription_url]);
        self::assertContains('GET /api/user/amir_1', $this->panel->calls, 'not in the list\'s one user: read on its own');
        self::assertSame([['s2', 'not_on_panel']], array_map(static fn(array $row): array => [$row['key'], $row['reason']], self::problemRows($import)), 'one the panel has not');
    }
}
