<?php

declare(strict_types=1);

namespace Tests\Unit\Catalog;

use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Providers\Models\ServerInbound;
use App\Support\Traffic;
use PHPUnit\Framework\TestCase;

/**
 * A plan pairs with a panel's package when its terms are the package's (ServerSelector::matches()): traffic as a plan
 * keeps it, in hundredths of a gigabyte; the term in the package's whole days; the devices.
 */
final class PackageMatchTest extends TestCase
{
    public function testAPlansTrafficIsThePackagesToThePlacesAPlanKeeps(): void
    {
        $halfGig = self::package(500 * 1024 ** 2, 30, 1);

        self::assertTrue(ServerSelector::matches(new Package(30 * 24, Traffic::bytesOfGb(0.49), 1), $halfGig), '500 MB is a plan of 0.49 GB');
        self::assertFalse(ServerSelector::matches(new Package(30 * 24, Traffic::bytesOfGb(0.5), 1), $halfGig), '0.5 GB is another traffic');
        self::assertTrue(ServerSelector::matches(new Package(30 * 24, 15 * Traffic::GIGABYTE, 1), self::package(15 * Traffic::GIGABYTE, 30, 1)));
        self::assertTrue(ServerSelector::matches(new Package(0, 0, 0), self::package(0, 0, 0)), 'unlimited and never ending');
    }

    public function testATermOrDevicesOtherThanThePackagesNeverPair(): void
    {
        $package = self::package(15 * Traffic::GIGABYTE, 30, 1);

        self::assertFalse(ServerSelector::matches(new Package(31 * 24, 15 * Traffic::GIGABYTE, 1), $package), 'another term');
        self::assertFalse(ServerSelector::matches(new Package(30 * 24 + 1, 15 * Traffic::GIGABYTE, 1), $package), 'hours that are no whole day');
        self::assertFalse(ServerSelector::matches(new Package(30 * 24, 15 * Traffic::GIGABYTE, 2), $package), 'other devices');
        self::assertFalse(ServerSelector::matches(new Package(30 * 24, 15 * Traffic::GIGABYTE, 1), new ServerInbound(['remark' => 'inbound'])), 'an inbound that is no package');
    }

    private static function package(int $bytes, int $days, int $devices): ServerInbound
    {
        return new ServerInbound(['remark' => 'پکیج', 'package_bytes' => $bytes, 'package_days' => $days, 'package_ip_limit' => $devices]);
    }
}
