<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Database\ChangeFeed;
use App\Core\Database\Schema;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Files;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Tests\Support\Fixtures;

/**
 * Makes the tables once per process and wraps every test in a transaction that is rolled back; what the services had
 * read of its rows goes with them (TestCase). The rows a scenario needs come from the Fixtures. The one connection serves
 * the whole process, so what a test hung on it goes too: its beforeExecuting() callbacks and its query log. A test fails
 * that leaves a transaction open or closes the one around it, or that leaves the app's event listeners — the change
 * feed's, every model's own hooks (booted once, up front) — changed; the next one starts with them as they were.
 */
abstract class DatabaseTestCase extends TestCase
{
    use Fixtures;

    private static bool $tablesMade = false;

    /** @var array<string, array<int, mixed>> The event listeners as this test found them */
    private array $listeners = [];

    /** @var array<int, \Closure> The connection's beforeExecuting() callbacks as this test found them */
    private array $callbacks = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!self::$tablesMade) {
            // Never a real database: a copy of the project without its config/ reads none of CONFIG and falls back to MySQL's defaults.
            if ($this->db()->getDriverName() !== 'sqlite') {
                throw new \LogicException('The tests run on in-memory SQLite only; this run was given ' . $this->db()->getDriverName() . '.');
            }
            $this->service(Schema::class)->create();
            self::bootModels();
            self::$tablesMade = true;
        }

        $this->listeners = $this->events()->getRawListeners();
        $this->callbacks = self::beforeExecuting()->getValue($this->db());
        $this->db()->beginTransaction();
        // For the panel's change feed, the test's transaction is the database: a write in it is a committed one.
        $this->service(ChangeFeed::class)->countAsCommitted($this->db()->transactionLevel());
    }

    protected function tearDown(): void
    {
        $changed = $this->putListenersBack();
        self::beforeExecuting()->setValue($this->db(), $this->callbacks);
        $this->db()->disableQueryLog();
        $this->db()->flushQueryLog();
        $level = $this->db()->transactionLevel();
        $this->db()->rollBack(0);
        $this->service(ChangeFeed::class)->countAsCommitted(0);

        parent::tearDown();

        if ($level !== 1) {
            self::fail("The test ended at transaction level {$level}, not in the one around it alone (1): " . ($level > 1 ? 'one begun was never ended.' : 'what it wrote stays for the tests after it.'));
        }
        if ($changed !== []) {
            self::fail('The test left the listeners of ' . implode(', ', $changed) . ' changed (put back for the next test): hear an event through whileListening().');
        }
    }

    protected function db(): Connection
    {
        return $this->service(Connection::class);
    }

    /**
     * `$work` done while `$listener` hears `$event` as well — a model's (`'eloquent.creating: ' . CustomerGroup::class`)
     * or the connection's (`QueryExecuted::class`): another process's move arranged at the moment it matters. The event's
     * own listeners are as they were afterwards: never `forget()` one by hand — that drops the app's too, which a model
     * registers once a process (BelongsToBot's creating hook), and every later test would run without it.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    protected function whileListening(string $event, \Closure $listener, \Closure $work): mixed
    {
        $events = $this->events();
        $before = $events->getRawListeners()[$event] ?? [];
        $events->listen($event, $listener);

        try {
            return $work();
        } finally {
            $events->forget($event);
            foreach ($before as $kept) {
                $events->listen($event, $kept);
            }
        }
    }

    /**
     * `$work` done while support cancels the order — on the orders screen, in another process — the moment `$work` first
     * reads one: what it read says open, the row is cancelled. The race a payment's settlement must lose cleanly.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    protected function whileTheOrderClosesOnceRead(\Closure $work): mixed
    {
        $closed = false;

        return $this->whileListening('eloquent.retrieved: ' . Order::class, static function (Order $read) use (&$closed): void {
            if (!$closed) {
                $closed = true;
                Order::query()->whereKey($read->id)->update(['status' => OrderStatus::Cancelled->value]);
            }
        }, $work);
    }

    /**
     * What `$work` was refused with, under each field — the words of its ValidationException; the test stops here when
     * it was not refused.
     *
     * @return array<string, list<string>>
     */
    protected function refusedWith(\Closure $work): array
    {
        try {
            $work();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        self::fail('Nothing was refused.');
    }

    /** The events the app's models and its connection go through (one dispatcher for both). */
    private function events(): Dispatcher
    {
        $events = $this->db()->getEventDispatcher();
        assert($events instanceof Dispatcher);

        return $events;
    }

    /**
     * The connection's beforeExecuting() callbacks. Laravel can add one and take none off, hence the reflection: a version
     * that renames the property fails here, loudly.
     */
    private static function beforeExecuting(): \ReflectionProperty
    {
        return new \ReflectionProperty(Connection::class, 'beforeExecutingCallbacks');
    }

    /** @return list<string> The events whose listeners the test left changed — each put back as the test found it. */
    private function putListenersBack(): array
    {
        $events = $this->events();
        $now = $events->getRawListeners();
        $changed = [];
        foreach (array_unique([...array_keys($now), ...array_keys($this->listeners)]) as $event) {
            if (($now[$event] ?? []) === ($this->listeners[$event] ?? [])) {
                continue;
            }
            $changed[] = $event;
            $events->forget($event);
            foreach ($this->listeners[$event] ?? [] as $listener) {
                $events->listen($event, $listener);
            }
        }

        return $changed;
    }

    /**
     * Every model of the app booted once a process — its own hooks registered (BelongsToBot's) — so the first test to use a
     * model changes no listener.
     */
    private static function bootModels(): void
    {
        foreach (Files::in(dirname(__DIR__) . '/app/Modules', folders: true) as $module) {
            foreach (Files::in("{$module}/Models", '.php') as $file) {
                $class = 'App\\Modules\\' . basename($module) . '\\Models\\' . basename($file, '.php');
                if (is_subclass_of($class, Model::class) && !(new \ReflectionClass($class))->isAbstract()) {
                    new $class();
                }
            }
        }
    }
}
