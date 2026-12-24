<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Core\Application;
use App\Core\Config\Repository as Config;
use App\Core\Database\DatabaseManager;
use App\Core\Database\NoDatabaseException;
use App\Core\Http\Controllers\HealthController;
use App\Core\Installation;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * An installation that has no database chosen connects to nothing: what the installer's form suggests — root on this
 * machine's «amobot», which may be another shop's — is never tried. Each test in a process of its own (it boots the
 * database anew), where opening a MySQL connection is counted and always fails.
 */
final class NoDatabaseChosenTest extends TestCase
{
    /** Connections the shop tried to open. */
    private int $tried = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Connection::resolverFor('mysql', fn(mixed $pdo, string $database, string $prefix, array $config): Connection => new MySqlConnection(function (): never {
            $this->tried++;

            throw new \PDOException('SQLSTATE[HY000] [2002] tried');
        }, $database, $prefix, $config));
    }

    #[RunInSeparateProcess]
    public function testABootWithoutConfigPhpAsksForNoConnection(): void
    {
        $app = Application::boot(dirname(__DIR__, 3), $this->scratchDir() . '/config.php');
        $app->container()->set('installation.lock', $this->scratchDir() . '/installed.lock');

        $health = $app->container()->get(HealthController::class)((new ServerRequestFactory())->createServerRequest('GET', '/health'), (new ResponseFactory())->createResponse());

        self::assertSame([503, ['status' => 'degraded', 'version' => Application::VERSION, 'installed' => false, 'database' => 'not_set']], [$health->getStatusCode(), json_decode((string) $health->getBody(), true)]);
        $this->assertRefused($app->container()->get(Connection::class));
        self::assertSame(0, $this->tried);
    }

    #[RunInSeparateProcess]
    public function testAConfigPhpThatNamesAServerButNoDatabaseAsksForNone(): void
    {
        foreach ([['DB_CONNECTION' => 'mysql', 'DB_HOST' => 'localhost', 'DB_USERNAME' => 'root'], ['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => ' ']] as $settings) {
            [$manager, $db] = $this->booted($settings, installed: false);

            self::assertFalse($manager->isChosen());
            self::assertFalse($manager->answers());
            $this->assertRefused($db);
        }
        self::assertSame(0, $this->tried);
    }

    #[RunInSeparateProcess]
    public function testAShopWhoseDatabaseIsNamedOrRanOnTheDefaultOneConnects(): void
    {
        foreach ([[['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'shop_db'], false, 'shop_db'], [['DB_CONNECTION' => 'mysql', 'DB_PASSWORD' => 'x'], true, 'amobot']] as $i => [$settings, $installed, $database]) {
            [$manager, $db] = $this->booted($settings, $installed);

            self::assertSame([true, $database], [$manager->isChosen(), $db->getDatabaseName()]);
            self::assertFalse($manager->answers(), 'it was asked, and is down');
            self::assertSame($i + 1, $this->tried);
        }
    }

    /**
     * @param array<string, string> $settings config.php's DB_* settings
     * @return array{DatabaseManager, Connection}
     */
    private function booted(array $settings, bool $installed): array
    {
        $lock = $this->scratchDir() . '/' . bin2hex(random_bytes(4)) . '.lock';
        if ($installed) {
            (new Installation($lock))->markInstalled();
        }
        $capsule = new Capsule();
        $manager = new DatabaseManager(new Config(['database' => ['driver' => 'mysql', 'connection' => $settings]]), $capsule, $this->app()->container()->get('database.drivers'), new NullLogger(), $lock);
        $manager->boot();

        return [$manager, $capsule->getConnection()];
    }

    private function assertRefused(Connection $db): void
    {
        try {
            $db->select('select 1');
            self::fail('a query was answered');
        } catch (QueryException $e) {
            self::assertInstanceOf(NoDatabaseException::class, $e->getPrevious());
        }
    }
}
