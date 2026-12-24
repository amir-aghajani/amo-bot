<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Core\Application;
use App\Core\Database\DatabaseVersion;
use App\Core\Database\Drivers\SqliteDriver;
use App\Core\Database\Schema;
use App\Core\Database\Upgrades;
use App\Core\Installation;
use App\Core\Support\Files;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The version a database is at read off its tables: the first release's brought up to each release in turn is read as that
 * release — never as a later one, whose upgrades would then be skipped. A new upgrade is listed in DatabaseVersion::SIGNS.
 */
final class DatabaseVersionTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    /** @return iterable<string, array{string}> Every version with an upgrade */
    public static function upgrades(): iterable
    {
        foreach (Files::in(self::ROOT . '/database/upgrades', '.php') as $file) {
            yield basename($file, '.php') => [basename($file, '.php')];
        }
    }

    public function testEveryUpgradeIsListedInOrder(): void
    {
        $versions = array_keys(iterator_to_array(self::upgrades()));
        usort($versions, version_compare(...));

        self::assertSame($versions, array_keys(DatabaseVersion::SIGNS), 'a new upgrade says what it leaves in the tables');
    }

    #[DataProvider('upgrades')]
    public function testADatabaseIsReadAsTheVersionItWasBroughtTo(string $version): void
    {
        $db = $this->firstRelease();
        $tables = new DatabaseVersion($db);
        self::assertSame([true, Installation::FIRST_RELEASE], [$tables->isShop(), $tables->read()]);

        $before = Installation::FIRST_RELEASE;
        foreach (DatabaseVersion::SIGNS as $upgrade => $signs) {
            if (version_compare($upgrade, $version, '<') && $signs !== []) {
                $before = $upgrade;
            }
        }
        $upgrades = new Upgrades($db);
        $folder = self::ROOT . '/database/upgrades';
        $upgrades->run($folder, Installation::FIRST_RELEASE, $before, static function (): void {});
        self::assertSame($before, $tables->shortOf($version) ?? $before, 'before its upgrade');
        if (DatabaseVersion::SIGNS[$version] !== []) {
            self::assertSame($before, $tables->shortOf($version), 'its upgrade is missed');
        }

        $upgrades->run($folder, $before, $version, static function (): void {});
        self::assertNull($tables->shortOf($version));
        $last = array_key_last(DatabaseVersion::SIGNS);
        self::assertSame(match (true) {
            $version === $last => Application::VERSION,
            DatabaseVersion::SIGNS[$version] === [] => $before,
            default => $version,
        }, $tables->read());
    }

    /** A sign another upgrade leaves too would hide one not run; one a later upgrade takes away would make every shop since look old. */
    public function testEachSignComesWithItsOwnUpgradeAndStays(): void
    {
        $db = $this->firstRelease();
        $upgrades = new Upgrades($db);
        $schema = $db->getSchemaBuilder();
        $has = static function (string $sign) use ($schema): bool {
            [$table, $column] = explode('.', ltrim($sign, '!')) + [1 => null];
            $there = $column === null ? $schema->hasTable($table) : $schema->hasColumn($table, $column);

            // A column dropped is a sign only where it was there before.
            return $there !== str_starts_with($sign, '!');
        };
        $at = Installation::FIRST_RELEASE;
        $seen = [];
        foreach (DatabaseVersion::SIGNS as $version => $signs) {
            foreach ($signs as $sign) {
                self::assertFalse($has($sign), "{$sign} is there before {$version}");
            }
            $upgrades->run(self::ROOT . '/database/upgrades', $at, $version, static function (): void {});
            $at = $version;
            $seen = [...$seen, ...$signs];
            self::assertSame($seen, array_values(array_filter($seen, $has)), "every sign so far, at {$version}");
        }
    }

    public function testAFreshInstallationIsAtTheCodesVersionAndOneCutShortIsNoShop(): void
    {
        $db = self::connection();
        $definition = require self::ROOT . '/database/schema.php';
        $tables = new DatabaseVersion($db);
        self::assertFalse($tables->isShop(), 'an empty database');

        $names = array_keys($definition['tables']);
        $first = array_keys((require self::ROOT . '/tests/Fixtures/schema-0.1.0.php')['tables']);
        $last = max(array_map(static fn(string $table): int => (int) array_search($table, $names, true), $first));
        self::assertContains($names[$last], DatabaseVersion::SHOPS, 'the last made of the first release\'s tables: with it, they are all there');

        $cut = $definition;
        $cut['tables'] = array_slice($definition['tables'], 0, $last, true);
        (new Schema($db, new SqliteDriver(self::ROOT), $cut))->create();
        self::assertFalse($tables->isShop(), 'an installation cut short: the rest of its tables are made, no upgrade run');

        (new Schema($db, new SqliteDriver(self::ROOT), $definition))->create();
        self::assertSame([true, Application::VERSION, null], [$tables->isShop(), $tables->read(), $tables->shortOf(Application::VERSION)]);
    }

    private function firstRelease(): Connection
    {
        $db = self::connection();
        (new Schema($db, new SqliteDriver(self::ROOT), require self::ROOT . '/tests/Fixtures/schema-0.1.0.php'))->create();

        return $db;
    }

    /** A database of its own, its tables prefixed as a shop's may be. */
    private static function connection(): Connection
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'shop7_', 'foreign_key_constraints' => true]);

        return $capsule->getConnection();
    }
}
