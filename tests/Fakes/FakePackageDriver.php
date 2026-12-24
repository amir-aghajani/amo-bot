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
 * A connector whose panels sell fixed packages (Capabilities::$packages) as the shop's gates see one, driver
 * "fake-packages": its panels are FakeProviders (TestCase::fakePanel() first), so a server on it is made and read as on
 * the fake panel, beside the fake panel's terms servers. It claims a device limit, so a gate is seen to refuse on the
 * packages alone; `$addDays` plays a panel that adds days. A test registers it; it goes with the test's registry.
 */
final class FakePackageDriver implements PanelDriver
{
    public const KEY = 'fake-packages';

    public function __construct(public bool $addDays = false) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(self::KEY, 'Fake packages', 'A package panel for tests', new Form(self::KEY, []));
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(inbounds: true, ipLimit: true, packages: true, addDays: $this->addDays);
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        return new FakeProvider($server);
    }
}
