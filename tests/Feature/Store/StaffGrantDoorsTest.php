<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Core\Http\Urls;
use App\Modules\Auth\StaffGrant;
use App\Modules\Store\Http\StaffMiddleware;
use App\Modules\Store\Models\Website;
use Tests\HttpTestCase;

/**
 * Each grant of the website's admin API opens the operations that name it and none of another's: an admin given every
 * grant but one is refused all of that one's, and given it alone passes its door. That none is open to an admin granted
 * nothing is RouteGuardsTest's.
 */
final class StaffGrantDoorsTest extends HttpTestCase
{
    private Website $website;

    protected function setUp(): void
    {
        parent::setUp();

        $this->telegram();
        $this->website = $this->website();
        $this->loginAsStaff($this->website, $this->customer(['telegram_id' => 7001, 'username' => 'sara']));
    }

    public function testEachGrantOpensItsOwnOperationsAndNoOther(): void
    {
        $granted = $this->grantedOperations();
        self::assertEqualsCanonicalizing(array_column(StaffGrant::cases(), 'value'), array_keys($granted), 'every grant names an operation');

        foreach (StaffGrant::cases() as $grant) {
            $others = array_filter(StaffGrant::cases(), static fn(StaffGrant $other): bool => $other !== $grant);
            foreach ($granted[$grant->value] as [$method, $path]) {
                $this->grant(...$others);
                self::assertTrue($this->refused($method, $path), "{$method} {$path} with every grant but «{$grant->value}»");
                $this->grant($grant);
                self::assertFalse($this->refused($method, $path), "{$method} {$path} with «{$grant->value}» alone");
            }
        }
    }

    /**
     * The operations a grant opens, each naming a row that is not there: what is asked of them is the door alone.
     *
     * @return array<string, list<array{string, string}>> By grant: [method, path under the admin API]
     */
    private function grantedOperations(): array
    {
        $granted = [];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            $grant = $route->getArgument(StaffGrant::ARGUMENT);
            if ($grant === null || !str_starts_with($route->getPattern(), Urls::STORE . '/admin/')) {
                continue;
            }
            $path = (string) preg_replace(Urls::PLACEHOLDER, '999999', substr($route->getPattern(), strlen(Urls::STORE . '/admin')));
            foreach ($route->getMethods() as $method) {
                $granted[$grant][] = [$method, $path];
            }
        }

        return $granted;
    }

    /** Whether the door refuses the operation for want of its grant (a field no operation has keeps it from doing anything). */
    private function refused(string $method, string $path): bool
    {
        $response = $this->unchecked()->json($method, $this->storeApi($this->website, '/admin' . $path), ['no_such_field' => 1]);

        return $response->getStatusCode() === 403 && $this->decode($response)['message'] === StaffMiddleware::NOT_GRANTED;
    }

    /** What the website lets its admins do beyond the daily work, from now on. */
    private function grant(StaffGrant ...$grants): void
    {
        $this->website->forceFill(['staff_grants' => array_column($grants, 'value')])->save();
    }
}
