<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Drivers\Registry;
use App\Modules\Providers\Contracts\PanelDriver;

/**
 * For a test of a rule every connector keeps, whose cases are written by hand: the cases name every registered
 * connector, or say why not, so that a new connector cannot be left out unseen.
 */
trait CoversEveryConnector
{
    /**
     * @param list<string> $covered The keys the cases name; one may be there more than once
     * @param array<string, string> $excused Each connector without a case, and why
     * @param (\Closure(PanelDriver): bool)|null $which The connectors the rule is for; null for all
     */
    private function assertCoversEveryConnector(array $covered, array $excused, ?\Closure $which = null): void
    {
        $drivers = $this->app()->container()->get('panel.drivers');
        self::assertInstanceOf(Registry::class, $drivers);
        $registered = [];
        foreach ($drivers->all() as $driver) {
            self::assertInstanceOf(PanelDriver::class, $driver);
            if ($which === null || $which($driver)) {
                $registered[] = $driver->key();
            }
        }

        self::assertEqualsCanonicalizing($registered, [...array_values(array_unique($covered)), ...array_keys($excused)], 'a registered connector without a case: add one, or say why it has none');
    }
}
