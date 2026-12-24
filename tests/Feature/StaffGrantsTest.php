<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Http\Urls;
use App\Modules\Auth\StaffGrant;
use App\Modules\Telegram\Admin\Sections\Panel\Website\StaffScreen;
use Tests\HttpTestCase;
use Tests\Support\ApiDescription;

/**
 * What the shop's admins may change from its website is decided for each route: it names a grant the owner gives
 * (StaffGrant), or it is daily work, listed here. And each grant is a switch wherever the owner gives them.
 */
final class StaffGrantsTest extends HttpTestCase
{
    /**
     * The changes that ask no grant: the daily work every admin the website lets in does. A new one is put here only once
     * it is decided that no owner would want it off; else its route names a grant.
     */
    private const DAILY_WORK = [
        'POST /broadcasts/{id}/pause',
        'POST /broadcasts/{id}/resume',
        'POST /broadcasts/{id}/cancel',
        'POST /broadcasts/{id}/unpin',
        'PATCH /users/{id}',
        'PUT /users/{id}/groups',
        'PUT /users/{id}/phone-exempt',
        'POST /users/{id}/message',
        'POST /orders/{id}/retry',
        'POST /orders/{id}/cancel',
        'POST /payments/{id}/approve',
        'POST /payments/{id}/rikhtam',
        'POST /payments/{id}/reject',
        'POST /payments/{id}/cancel',
        'POST /payments/{id}/remind',
        'POST /payments/{id}/check',
        'POST /payments/{id}/transaction',
        'POST /payments/{id}/retry',
        'POST /tickets/{id}/messages',
        'POST /tickets/{id}/close',
        'POST /tickets/{id}/reopen',
        'POST /reviews/{id}/approve',
        'POST /reviews/{id}/reject',
        'DELETE /reviews/{id}',
        'POST /subscriptions/{id}/sync',
        'POST /subscriptions/{id}/disable',
        'POST /subscriptions/{id}/enable',
        'POST /subscriptions/{id}/move',
        'POST /referrals/alerts/{id}/clear',
    ];

    public function testEveryChangeAnAdminMayMakeOnTheWebsiteNamesItsGrantOrIsDailyWork(): void
    {
        $admin = ApiDescription::STAFF;
        $ungranted = [];
        $asked = [];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            $path = (string) preg_replace(Urls::PLACEHOLDER, '{$1}', $route->getPattern());
            if (!str_starts_with($path, $admin . '/')) {
                continue;
            }
            $grant = $route->getArgument(StaffGrant::ARGUMENT);
            if ($grant !== null) {
                $asked[$grant] = true;
                continue;
            }
            foreach (array_diff($route->getMethods(), ['GET', 'HEAD', 'OPTIONS']) as $method) {
                $ungranted[] = "{$method} " . substr($path, strlen($admin));
            }
        }

        self::assertEqualsCanonicalizing(self::DAILY_WORK, $ungranted, 'a change with no grant: name one on its route, or decide that it is daily work');
        self::assertEqualsCanonicalizing(self::grants(), array_keys($asked), 'each grant opens something, and a route names none that is not one');
    }

    public function testEachGrantIsASwitchInThePanelAndInTheBot(): void
    {
        $panel = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/panel/src/components/website/staff-section.tsx');

        self::assertGreaterThan(0, preg_match_all("/^\\s*(?:\\{ )?value: '([a-z_]+)'/m", $panel, $switches));
        self::assertSame(self::grants(), $switches[1], 'the panel, in the grants\' order');
        self::assertSame(self::grants(), array_keys((array) (new \ReflectionClassConstant(StaffScreen::class, 'GRANTS'))->getValue()), 'the bot');
    }

    /** @return list<string> */
    private static function grants(): array
    {
        return array_map(static fn(StaffGrant $grant): string => $grant->value, StaffGrant::cases());
    }
}
