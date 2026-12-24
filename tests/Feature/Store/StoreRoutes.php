<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Core\Http\Urls;
use Slim\Interfaces\RouteInterface;

/** The Store API's routes read off the router itself, for a test that walks every one: a route added later is walked too. */
trait StoreRoutes
{
    /**
     * The Store API's routes as requests under a door's base address: [method, the route's path as the description has
     * it, a path to ask], each placeholder filled with a value its pattern takes.
     *
     * @return list<array{string, string, string}>
     */
    private function storeRoutes(): array
    {
        $routes = [];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            /** @var RouteInterface $route */
            $pattern = $route->getPattern();
            if (!str_starts_with($pattern, Urls::STORE)) {
                continue;
            }
            $relative = substr($pattern, strlen(Urls::STORE));
            $template = (string) preg_replace(Urls::PLACEHOLDER, '{$1}', $relative);
            $path = (string) preg_replace_callback(Urls::PLACEHOLDER, static fn(array $placeholder): string => match (true) {
                str_contains($placeholder[2] ?? '', '|') => explode('|', $placeholder[2])[0],
                str_starts_with($placeholder[2] ?? '', '[0-9]') => '1',
                default => 'x',
            }, $relative);
            foreach ($route->getMethods() as $method) {
                $routes[] = [$method, $template, $path];
            }
        }
        self::assertGreaterThan(100, count($routes));

        return $routes;
    }
}
