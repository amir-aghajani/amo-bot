<?php

declare(strict_types=1);

namespace Tests\Feature\Imports\Core;

use App\Modules\Imports\Budget;
use App\Modules\Imports\Choices;
use App\Modules\Imports\Records\ImportedCustomer;
use App\Modules\Imports\Records\ImportedPanel;
use App\Modules\Imports\Records\ImportedService;
use App\Modules\Imports\Writers\ServiceWriter;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Subscriptions\Models\Subscription;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;

/**
 * No service of the other bot is taken in onto a server that sells fixed packages: the review neither proposes one nor
 * takes the owner's choice of one, and one that took to selling packages after the import started takes none in — each
 * a problem saying why —, while the same panel mapped onto a terms server brings them.
 */
final class ServicesStagePackageTest extends ImportTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePanel();
        $this->service(ProviderRegistry::class)->register(new FakePackageDriver());
        $this->migrator->customers = [new ImportedCustomer('c1', 1001)];
        $this->migrator->services = [new ImportedService('s1', 'c1', 'p1', 'amir_1')];
    }

    protected function tearDown(): void
    {
        $this->service(ProviderRegistry::class)->unregister(FakePackageDriver::KEY);

        parent::tearDown();
    }

    public function testTheReviewNeitherProposesNorTakesAPackageServer(): void
    {
        $server = $this->onPanel(FakePackageDriver::KEY);
        $import = $this->reviewed();

        $state = $this->imports()->present($import);
        self::assertNull($state['survey']['panels'][0]['suggested_server_id'], 'the same address, but it sells packages');
        self::assertSame(['action' => Choices::SKIP, 'server_id' => null], ((array) $state['proposed']['panels'])['p1'], 'not one the shop can add either');
        self::assertSame(
            ['choices.panels.p1' => [ServiceWriter::PACKAGE]],
            $this->refusedWith(fn() => $this->imports()->choose($import, ['panels' => ['p1' => ['action' => Choices::SERVER, 'server_id' => $server->id]]])),
        );
    }

    public function testAServerThatTookToSellingPackagesSinceTheStartTakesNoServiceIn(): void
    {
        $server = $this->onPanel(FakeProvider::driver());
        $import = $this->started(['panels' => ['p1' => ['action' => Choices::SERVER, 'server_id' => $server->id]]]);
        $server->forceFill(['driver' => FakePackageDriver::KEY])->save();

        $this->step($import, Budget::unlimited());

        self::assertSame(0, Subscription::query()->count());
        self::assertSame([['s1', 'refused', 'amir_1 — کانکتیکس: ' . ServiceWriter::PACKAGE]], array_map(static fn(array $row): array => [$row['key'], $row['reason'], self::bare((string) $row['detail'])], self::problemRows($import)));
    }

    public function testATermsServerTakesThemIn(): void
    {
        $server = $this->onPanel(FakeProvider::driver());

        $this->importAll(['panels' => ['p1' => ['action' => Choices::SERVER, 'server_id' => $server->id]]]);

        self::assertSame('amir_1', Subscription::query()->sole()->remote_name);
    }

    /**
     * A server of the `$driver` connector at the address of the other bot's panel, which speaks to it, its client `amir_1`
     * on its fake panel.
     */
    private function onPanel(string $driver): Server
    {
        $server = $this->fakeServer('کانکتیکس', ['driver' => $driver, 'base_url' => 'https://p1.test']);
        $this->migrator->panels = [new ImportedPanel('p1', 'CX', 'x-ui_single', 'https://p1.test', $driver, null, [], 1)];
        FakeProvider::put($server, new ClientInfo(name: 'amir_1', enabled: true, subscriptionUrl: 'https://fake.test/sub/amir_1'));

        return $server;
    }

    /** The words without the direction marks a name is set apart with. */
    private static function bare(string $detail): string
    {
        return preg_replace('/[\x{200E}\x{200F}\x{2066}-\x{2069}]/u', '', $detail) ?? $detail;
    }
}
