<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Application;
use App\Core\Installation;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The installation's lock: written as the installer ends, saying when and which version installed the shop — the
 * version its database is at, which every upgrade and update moves on, keeping when the shop was installed.
 */
final class InstallationTest extends TestCase
{
    public function testTheInstallerRecordsTheCodesVersion(): void
    {
        $installation = new Installation($lock = $this->scratchDir() . '/installed.lock');
        self::assertFalse($installation->isInstalled());

        $installation->markInstalled();

        self::assertTrue($installation->isInstalled());
        self::assertSame(Application::VERSION, $installation->version());
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\S+ ' . preg_quote(Application::VERSION, '/') . '\z/', trim((string) file_get_contents($lock)));
    }

    public function testAnUpgradeMovesTheVersionAndKeepsWhenTheShopWasInstalled(): void
    {
        file_put_contents($lock = $this->scratchDir() . '/installed.lock', "2026-09-17T14:26:14+00:00 0.1.0\n");
        $installation = new Installation($lock);

        $installation->moveTo('0.2.0');

        self::assertSame('0.2.0', $installation->version());
        self::assertSame('2026-09-17T14:26:14+00:00 0.2.0', trim((string) file_get_contents($lock)));
    }

    /** @return iterable<string, array{string, string|null}> What the lock holds, and the version it says */
    public static function locks(): iterable
    {
        yield 'a version alone' => ['0.12.1', '0.12.1'];
        yield 'as a Windows editor saves it' => ["\u{FEFF}0.12.1\r\n", '0.12.1'];
        yield 'as the releases are named' => ['v0.12.1', '0.12.1'];
        yield 'nothing' => ['', null];
        yield 'words' => ['installed', null];
        yield 'a time, and no version after it' => ['2026-09-17T14:26:14+00:00 0.12', null];
        yield 'bytes of a disk that failed' => ["\0\0\0\0", null];
    }

    #[DataProvider('locks')]
    public function testALockWrittenByHandSaysItsVersionAndOneThatSaysNoneIsNotGuessed(string $content, ?string $version): void
    {
        file_put_contents($lock = $this->scratchDir() . '/installed.lock', $content);
        $installation = new Installation($lock);

        self::assertSame($version, $installation->version());
        self::assertTrue($installation->isInstalled());
        self::assertTrue($installation->isBehind(), 'held: older, or not known');

        $installation->moveTo(Application::VERSION);
        self::assertSame([Application::VERSION, true], [$installation->version(), $installation->isOpen()]);
    }

    public function testALockThatNamesNoVersionIsTheFirstReleases(): void
    {
        // Written before the lock said the version — and by Windows, with its line ending.
        file_put_contents($lock = $this->scratchDir() . '/installed.lock', "2026-09-17T14:26:14+00:00\r\n");
        $installation = new Installation($lock);

        self::assertSame(Installation::FIRST_RELEASE, $installation->version());

        $installation->moveTo('0.2.0');
        self::assertSame('2026-09-17T14:26:14+00:00 0.2.0', trim((string) file_get_contents($lock)));
    }
}
