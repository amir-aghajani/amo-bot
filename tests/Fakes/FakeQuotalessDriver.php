<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Form;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;

/**
 * A connector whose panels hold no client to a traffic limit (Capabilities::$quota false) as the shop's gates see one,
 * driver "fake-quotaless": its panels are FakeProviders (TestCase::fakePanel() first) — which would take a limit without
 * a word, so a gate is seen to refuse on its own. Sold whole; `$switches` plays a panel that switches no client off. A test
 * registers it; it goes with the test's registry.
 */
final class FakeQuotalessDriver implements PanelDriver
{
    public const KEY = 'fake-quotaless';

    public function __construct(public bool $switches = true) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(self::KEY, 'Fake quotaless', 'A panel without traffic limits for tests', new Form(self::KEY, []));
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(ipLimit: true, configs: true, switches: $this->switches, quota: false);
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        return new FakeProvider($server);
    }
}
