<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Config\Repository as Config;
use App\Core\Database\Drivers\DatabaseDriver;
use App\Core\Drivers\Registry;
use App\Core\Drivers\UnknownDriverException;
use App\Core\Installation;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher as EventDispatcher;
use Psr\Log\LoggerInterface;

/**
 * Boots Eloquent (outside Laravel) on the connection of the driver DB_CONNECTION names. The connection is lazy:
 * nothing talks to the database until the first query.
 */
final class DatabaseManager
{
    private ?DatabaseDriver $driver = null;
    private ?bool $chosen = null;

    /** @param Registry<DatabaseDriver> $drivers The databases the shop can run on, by what DB_CONNECTION holds */
    public function __construct(
        private readonly Config $config,
        private readonly Capsule $capsule,
        private readonly Registry $drivers,
        private readonly LoggerInterface $logger,
        /** storage/installed.lock (Core\Installation) */
        private readonly string $lockPath,
    ) {}

    /**
     * Whether config.php's DB_* settings name a database: what a new shop needs before anything is connected to.
     *
     * @param array<string, mixed> $settings
     */
    public static function names(array $settings): bool
    {
        return trim((string) ($settings[DatabaseDriver::DATABASE] ?? '')) !== '';
    }

    /**
     * Whether there is a database to connect to: config.php names one (names()). An installed shop whose config.php, typed
     * by hand, says its driver alone was running on that driver's default database, and still does. Settled at boot(), for
     * the process.
     */
    public function isChosen(): bool
    {
        $settings = (array) $this->config->get('database.connection', []);

        return $this->chosen ??= self::names($settings) || (isset($settings['DB_CONNECTION']) && (new Installation($this->lockPath))->isInstalled());
    }

    /**
     * Hand Eloquent the driver's connection, once, at boot — while no database is chosen, one that refuses every query
     * (NoDatabaseException) and never connects. A relation lazy-loaded off a list (a query per row) is logged
     * once per relation and process, and still loads; the test suite makes it throw instead.
     *
     * @throws UnknownDriverException when DB_CONNECTION names no driver: nothing runs without its database
     */
    public function boot(): void
    {
        $driver = $this->driver();
        $this->capsule->addConnection($driver->connection((array) $this->config->get('database.connection', [])), $driver->key());
        if (!$this->isChosen()) {
            $none = static fn(): never => throw new NoDatabaseException();
            $this->capsule->getDatabaseManager()->extend($driver->key(), static fn(array $connection, string $name): Connection => (new ConnectionFactory(new IlluminateContainer()))->make($connection, $name)->setPdo($none)->setReadPdo($none));
        }
        $this->capsule->getDatabaseManager()->setDefaultConnection($driver->key());
        $this->capsule->setEventDispatcher(new EventDispatcher(new IlluminateContainer()));
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        $logged = [];
        Model::preventLazyLoading();
        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation) use (&$logged): void {
            $key = $model::class . '::' . $relation;
            if (!isset($logged[$key])) {
                $logged[$key] = true;
                $this->logger->warning('{relation} is read row by row off a list: eager load it with the list.', ['relation' => $key]);
            }
        });
    }

    /**
     * The driver the shop runs on.
     *
     * @throws UnknownDriverException when DB_CONNECTION names no driver
     */
    public function driver(): DatabaseDriver
    {
        if ($this->driver === null) {
            $key = (string) $this->config->get('database.driver', 'mysql');
            $known = array_map(static fn(DatabaseDriver $driver): string => $driver->key(), $this->drivers->all());
            $this->driver = $this->drivers->find($key) ?? throw new UnknownDriverException(sprintf('DB_CONNECTION "%s" names no database driver (%s).', $key, implode(', ', $known)));
        }

        return $this->driver;
    }

    /** Whether the database answers a query now. Why not goes to the log only: the error names the host and the user. */
    public function answers(): bool
    {
        if (!$this->isChosen()) {
            return false;
        }
        try {
            $this->capsule->getConnection()->select('select 1');

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('The database does not answer: {message}', ['message' => $e->getMessage()]);

            return false;
        }
    }
}
