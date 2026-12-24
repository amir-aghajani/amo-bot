<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Kernel;
use App\Modules\Telegram\Gates\Gate;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Update\Dispatcher;
use App\Modules\Telegram\Update\GroupHandler;
use App\Modules\Telegram\Update\Route;
use Slim\Interfaces\RouteInterface;
use Symfony\Component\Console\Command\Command;
use Tests\DatabaseTestCase;

/**
 * Whatever the framework builds from the container on its own is buildable: the controller of every HTTP route (Slim
 * resolves it only when a request reaches it, after the guards — a route no test calls through would show a broken
 * constructor to its first customer), every class routes/bot.php wires (its handlers, gates and the report group's
 * handlers), and every console command (made only when it runs).
 */
final class ContainerWiringTest extends DatabaseTestCase
{
    public function testEveryRoutesControllerIsBuiltWithTheActionItNames(): void
    {
        $routes = $this->app()->http()->getRouteCollector()->getRoutes();
        self::assertNotEmpty($routes);

        $closures = [];
        foreach ($routes as $route) {
            /** @var RouteInterface $route */
            $callable = $route->getCallable();
            if ($callable instanceof \Closure) {
                $closures[] = $route->getPattern();
                continue; // nothing to build
            }
            [$class, $method] = is_array($callable) ? $callable : [$callable, '__invoke'];
            $where = implode('|', $route->getMethods()) . ' ' . $route->getPattern();
            self::assertIsString($class, $where);

            $controller = $this->built($class);
            self::assertIsObject($controller, $where);
            self::assertTrue(is_callable([$controller, $method]), "{$where}: {$class}::{$method}()");
        }
        self::assertSame(['/', '/api/bot-admin/{path:.*}'], $closures, 'the root\'s redirect and the management door\'s 404 alone build nothing');
    }

    public function testEveryClassTheBotsRoutesWireIsBuilt(): void
    {
        // What the Dispatcher was given, as it holds it: each is made only as an update reaches it.
        $dispatcher = $this->service(Dispatcher::class);
        $wired = [Gate::class => [], Handler::class => [], GroupHandler::class => []];
        foreach ((new \ReflectionClass($dispatcher))->getProperties() as $property) {
            $kind = match (true) {
                $property->getName() === 'gates' => Gate::class,
                str_starts_with($property->getName(), 'group') => GroupHandler::class,
                in_array($property->getName(), ['commands', 'labels', 'callbacks', 'states', 'patterns', 'contact', 'fallback'], true) => Handler::class,
                default => null,
            };
            if ($kind !== null) {
                $held = [$property->getValue($dispatcher)];
                array_walk_recursive($held, static function (mixed $one) use (&$wired, $kind): void {
                    if ($one instanceof Route || is_string($one) && class_exists($one)) {
                        $wired[$kind][] = $one instanceof Route ? $one->handler : $one;
                    }
                });
            }
        }

        foreach ($wired as $kind => $classes) {
            self::assertNotEmpty($classes, $kind);
            foreach (array_unique($classes) as $class) {
                self::assertInstanceOf($kind, $this->built($class), $class);
            }
        }
        // None missed by the names above: every handler routes/bot.php names is among them.
        preg_match_all('/, (\w+)::class/', (string) file_get_contents($this->app()->basePath('routes/bot.php')), $named);
        $names = array_map(static fn(string $class): string => substr((string) strrchr($class, '\\'), 1), array_merge(...array_values($wired)));
        self::assertSame([], array_values(array_diff($named[1], $names)));
    }

    public function testEveryConsoleCommandIsBuilt(): void
    {
        $commands = (new \ReflectionClassConstant(Kernel::class, 'COMMANDS'))->getValue();
        self::assertIsArray($commands);
        self::assertNotEmpty($commands);

        foreach ($commands as $class) {
            self::assertInstanceOf(Command::class, $this->built($class), $class);
        }
    }

    /** What the container builds under a name, as the framework asks it for one. */
    private function built(string $id): mixed
    {
        return $this->app()->container()->get($id);
    }
}
