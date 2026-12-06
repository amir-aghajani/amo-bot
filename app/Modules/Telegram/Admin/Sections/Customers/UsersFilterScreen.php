<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Customers;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Marketing\Loyalty\LoyaltyTiersScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * The users list's three pickers beside its chips, the choice in force marked ✅: which of the admin's groups it shows (the
 * panel's «گروه» select, «همه گروه‌ها» first; a group deleted while picked still narrows it, under «گروه حذف‌شده»), which
 * loyalty tier (the panel's «سطح وفاداری» select: «همه سطح‌ها» first, the tiers lowest threshold first, then «بدون سطح»;
 * a tier deleted while picked still narrows it, under «سطح حذف‌شده») and the order its rows are in (the panel's sortable
 * headers, each order's two directions side by side). A pick goes back to the list, on its first page. Many groups or
 * tiers go by pages.
 *
 * Opened with GROUP or LOYALTY (and the page), or SORT. Actions: `g` (group id, 0: every group), `l` (tier id,
 * UsersScreen::NO_TIER, 0: every tier), `s` (sort, dir).
 */
final class UsersFilterScreen extends BaseScreen
{
    public const ID = 'usf';

    public const GROUP = 'g';
    public const LOYALTY = 'l';
    public const SORT = 's';

    public function show(Admin $admin, array $args): View
    {
        return match ($args[0] ?? '') {
            self::SORT => $this->sorts($admin),
            self::LOYALTY => $this->tiers($admin, self::page($args, 1)),
            default => $this->groups($admin, self::page($args, 1)),
        };
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        switch ($action) {
            case 'g':
                $id = self::id($args);
                $name = null;
                foreach (Customer::groups($admin) as $group) {
                    if (($group['id'] ?? null) === $id) {
                        $name = Customer::text($group, 'name');
                    }
                }
                $admin->remember(UsersScreen::ID, ['group' => $id > 0 ? $id : null, 'group_name' => $name, 'page' => 1]);

                return $admin->open(UsersScreen::ID);
            case 'l':
                // A tier by its id, or the customers on none; anything else (0) every tier.
                $tier = ($args[0] ?? '') === UsersScreen::NO_TIER ? UsersScreen::NO_TIER : (self::id($args) > 0 ? self::id($args) : null);
                $name = null;
                if (is_int($tier)) {
                    foreach (self::tierRows($admin) as $row) {
                        if (($row['id'] ?? null) === $tier) {
                            $name = Customer::text($row, 'name');
                        }
                    }
                }
                $admin->remember(UsersScreen::ID, ['loyalty' => $tier, 'loyalty_name' => $name, 'page' => 1]);

                return $admin->open(UsersScreen::ID);
            case 's':
                $sort = $args[0] ?? '';
                if (isset(UsersScreen::SORTS[$sort])) {
                    $admin->remember(UsersScreen::ID, ['sort' => $sort, 'dir' => ($args[1] ?? '') === 'asc' ? 'asc' : 'desc', 'page' => 1]);
                }

                return $admin->open(UsersScreen::ID);
        }

        return $this->show($admin, $args);
    }

    private function groups(Admin $admin, int $page): View
    {
        $state = $admin->state(UsersScreen::ID);
        $current = is_int($state['group'] ?? null) ? $state['group'] : 0;
        $groups = Customer::groups($admin);
        $view = View::make(Icons::GROUPS . ' کدام گروه؟', ...Customer::under())
            ->note('فقط مشتری‌های یک گروه دیده می‌شوند؛ گروه‌ها در «' . Fmt::e(GroupsScreen::TITLE) . '» ساخته می‌شوند.');
        $buttons = [Button::to(self::picked($current === 0) . 'همه گروه‌ها', self::ID, 'g', 0)];
        $found = false;
        foreach ($groups as $group) {
            $id = Customer::int($group, 'id');
            $found = $found || $id === $current;
            $buttons[] = Button::to(self::picked($id === $current) . Fmt::name(Customer::text($group, 'name')) . ' · ' . Fmt::plain(Fmt::number(Customer::members($group))) . ' نفر', self::ID, 'g', $id);
        }
        if ($current !== 0 && !$found) {
            $buttons[] = Button::to(Words::PICKED . UsersScreen::GONE_GROUP, self::ID, 'g', $current);
        }
        if ($groups === []) {
            $view->line('هنوز گروهی ساخته نشده است.');
        }

        return $view->paged(2, $buttons, $page, static fn(int $at): array => [self::ID, Nav::SHOW, [self::GROUP, $at]])->back(UsersScreen::ID);
    }

    /** The loyalty tiers to narrow the list to, lowest threshold first, each with how many customers are on it. */
    private function tiers(Admin $admin, int $page): View
    {
        $current = UsersScreen::tier($admin->state(UsersScreen::ID));
        $tiers = self::tierRows($admin);
        // With no tier everyone is on none: «بدون سطح» offered (and said) only while it narrows the list already.
        $none = $tiers !== [] || $current === UsersScreen::NO_TIER;
        // Who goes without the perks: an agent's shop has no agents.
        $withheld = $admin->seat->shop()->isMain() ? 'نماینده یا عضو گروه «همکار»' : 'عضو گروه «همکار»';
        $view = View::make(Icons::LOYALTY . ' کدام سطح وفاداری؟', ...Customer::under())
            ->note('فقط مشتری‌های یک سطح دیده می‌شوند' . ($none ? '؛ «' . UsersScreen::NO_TIER_LABEL . '» یعنی هنوز به هیچ سطحی نرسیده‌اند، یا ' . $withheld . ' هستند و «همکارها فقط با قیمت همکاری بخرند» روشن است' : '') . '. سطح‌ها در «' . Fmt::e(LoyaltyTiersScreen::TITLE) . '» ساخته می‌شوند.');
        $buttons = [Button::to(self::picked($current === null) . 'همه سطح‌ها', self::ID, 'l', 0)];
        $found = false;
        foreach ($tiers as $tier) {
            $id = Customer::int($tier, 'id');
            $found = $found || $id === $current;
            $buttons[] = Button::to(self::picked($id === $current) . Fmt::name(Customer::text($tier, 'name')) . ' · ' . Fmt::plain(Fmt::number(Customer::int($tier, 'customers'))) . ' نفر', self::ID, 'l', $id);
        }
        if (is_int($current) && !$found) {
            $buttons[] = Button::to(Words::PICKED . UsersScreen::GONE_TIER, self::ID, 'l', $current);
        }
        if ($none) {
            $buttons[] = Button::to(self::picked($current === UsersScreen::NO_TIER) . UsersScreen::NO_TIER_LABEL, self::ID, 'l', UsersScreen::NO_TIER);
        }
        if ($tiers === []) {
            $view->line('هنوز سطحی تعریف نشده است.');
        }

        return $view->paged(2, $buttons, $page, static fn(int $at): array => [self::ID, Nav::SHOW, [self::LOYALTY, $at]])->back(UsersScreen::ID);
    }

    /**
     * The shop's loyalty tiers, lowest threshold first (GET /loyalty/tiers: every one at once).
     *
     * @return list<array<string, mixed>>
     * @throws ApiRefusal
     */
    private static function tierRows(Admin $admin): array
    {
        return Json::rows($admin->api->get('/loyalty/tiers'), 'tiers');
    }

    private function sorts(Admin $admin): View
    {
        [$sort, $dir] = UsersScreen::order($admin->state(UsersScreen::ID));
        $view = View::make('↕️ ترتیب کاربران', ...Customer::under());
        foreach (UsersScreen::SORTS as $key => $labels) {
            $view->row(
                Button::to(self::picked($key === $sort && $dir === 'desc') . $labels['desc'], self::ID, 's', $key, 'desc'),
                Button::to(self::picked($key === $sort && $dir === 'asc') . $labels['asc'], self::ID, 's', $key, 'asc'),
            );
        }

        return $view->back(UsersScreen::ID);
    }

    /** The mark of the choice in force, or none. */
    private static function picked(bool $picked): string
    {
        return $picked ? Words::PICKED : '';
    }
}
