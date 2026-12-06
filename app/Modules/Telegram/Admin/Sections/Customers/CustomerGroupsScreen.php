<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Customers;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Persian;
use Illuminate\Database\Connection;

/**
 * Which of the admin's groups a customer is in (the panel's «گروه‌ها» card and dialog): a switch per group — ✅ they are
 * in it, ▫️ not, each labelled as on the groups list (GroupsScreen::label()) —, saved at a tap as the panel saves the
 * dialog (PUT /users/{id}/groups, every group they are in), read and saved under a lock on the customer's row; a group
 * deleted since the window was drawn is refused, said over the groups again. A
 * «همکار» group sets their prices as the plans do; a group that takes referrals in («با زیرمجموعه‌ها») takes theirs in
 * with them, how many said. Many groups go by pages, the page kept while switches are tapped; the
 * groups they are in are named over the switches then, as a page shows only some. On the seat's own account
 * (Customer::own()) a «همکار» group they are not in has no switch: their own prices are another admin's.
 *
 * Opened with the customer's id. Actions: `sw` (id, group, 1|0: in or out), `pg` (id, n: the groups' page n). State:
 * `page`, of `user`.
 */
final class CustomerGroupsScreen extends BaseScreen
{
    public const ID = 'usg';

    public const TITLE = Icons::GROUPS . ' گروه‌ها';

    public function __construct(private readonly Connection $db) {}

    public function show(Admin $admin, array $args): View
    {
        $id = Customer::current($admin, $args);
        if ($id === 0) {
            return $admin->open(UsersScreen::ID);
        }

        return $this->view($admin, Customer::read($admin, $id));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        if ($action === 'pg') {
            $admin->remember(self::ID, ['page' => self::page($args, 1), 'user' => $id]);

            return $this->show($admin, [(string) $id]);
        }
        if ($action !== 'sw' || $id === 0) {
            return $this->show($admin, $args);
        }

        try {
            $said = $this->db->transaction(function () use ($admin, $id, $args): string {
                // Two taps at once (the webhook takes updates side by side): the customer's row locked first, their groups
                // read after it, so the second reads what the first saved — never a group of the first's lost. The
                // panel's API is served in-process on this same connection (PanelBridge): its own transaction a savepoint.
                $this->db->table('users')->where('id', $id)->where('bot_id', $admin->seat->shop()->id)->lockForUpdate()->value('id');

                return $this->switched($admin, $id, self::id($args, 1), ($args[2] ?? '') === '1');
            });
        } catch (ApiRefusal $refusal) {
            if ($refusal->status !== 422 || $refusal->field('group_ids') === null) {
                throw $refusal;
            }

            // A group deleted since the window was drawn: the refusal said over the groups as they are now, its switch gone.
            return $this->show($admin, [(string) $id])->notices(['⚠️ ' . $refusal->lines()]);
        }
        $admin->notice($said);

        return $this->show($admin, [(string) $id]);
    }

    /**
     * The customer put in group `$group` or taken out of it, their other groups as they are now — what to say: how many
     * referrals a group that takes them in brought with them.
     *
     * @throws ApiRefusal
     */
    private function switched(Admin $admin, int $id, int $group, bool $in): string
    {
        $user = Customer::row(Customer::read($admin, $id));
        $ids = Customer::ids(Json::rows($user, 'groups'));
        $next = $in ? array_values(array_unique([...$ids, $group])) : array_values(array_diff($ids, [$group]));
        $before = self::group($admin, $group);
        $after = $before;
        if ($next !== $ids) {
            $admin->api->put("/users/{$id}/groups", ['group_ids' => $next]);
            $after = self::group($admin, $group);
        }
        $name = Fmt::name(Customer::text($before, 'name') ?? UsersScreen::GONE_GROUP);
        if (!$in) {
            return '▫️ از «' . $name . '» برداشته شد';
        }
        // A group that takes referrals in took theirs with them: how many, beside them.
        $brought = $next !== $ids ? Customer::members($after) - Customer::members($before) - 1 : 0;

        return '✅ به «' . $name . '» اضافه شد' . ($brought > 0 ? ' · ' . Persian::number($brought) . ' زیرمجموعه هم ' . ($brought === 1 ? 'آمد' : 'آمدند') : '');
    }

    /**
     * Group `$id` among the admin's as the panel answers it now (its members counted); empty for none.
     *
     * @return array<string, mixed>
     * @throws ApiRefusal
     */
    private static function group(Admin $admin, int $id): array
    {
        foreach (Customer::groups($admin) as $row) {
            if (Customer::int($row, 'id') === $id) {
                return $row;
            }
        }

        return [];
    }

    /**
     * The customer's groups as the panel answered them: how many groups and how many they are in, a switch per group.
     *
     * @param array<string, mixed> $detail
     */
    private function view(Admin $admin, array $detail): View
    {
        $user = Customer::row($detail);
        $id = Customer::int($user, 'id');
        $in = Customer::ids(Json::rows($user, 'groups'));
        $groups = Customer::groups($admin);

        $view = View::make(self::TITLE, ...Customer::under(Customer::name($user)));
        if ($groups === []) {
            $view->line('هنوز گروهی نساخته‌اید؛ اول در «' . Fmt::e(GroupsScreen::TITLE) . '» یک گروه بسازید، بعد مشتری را در آن بگذارید.')
                ->row(Button::to(GroupsScreen::TITLE, GroupsScreen::ID));

            return $view->back(CustomerScreen::ID, Nav::SHOW, $id);
        }

        // The page of switches shown — one a group, in order —: the groups they are in elsewhere are named over it, as
        // their switches do not show.
        // The page kept is this customer's: another's groups open on the first.
        if (($admin->state(self::ID)['user'] ?? null) !== $id) {
            $admin->remember(self::ID, ['user' => $id, 'page' => 1]);
        }
        $page = max(1, (int) ($admin->state(self::ID)['page'] ?? 1));
        // On the seat's own account a «همکار» group they are not in is not offered: it would set their own prices
        // (ActorRefusedException::ownPrices()). The switches offered are paged, the groups all counted.
        $own = Customer::own($admin, $id);
        $offered = $own ? array_values(array_filter($groups, static fn(array $group): bool => !Json::on($group, 'agent_pricing') || in_array(Customer::int($group, 'id'), $in, true))) : $groups;
        $shown = Customer::ids(View::slice($offered, $page, View::CHOICES_MOST)[0]);
        $elsewhere = [];
        $switches = [];
        foreach ($offered as $group) {
            $groupId = Customer::int($group, 'id');
            $member = in_array($groupId, $in, true);
            if ($member && !in_array($groupId, $shown, true)) {
                $elsewhere[] = Fmt::name(Customer::text($group, 'name'));
            }
            $switches[] = Button::to(GroupsScreen::label($group, $member ? Words::PICKED : '▫️ '), self::ID, 'sw', $id, $groupId, $member ? 0 : 1);
        }
        $view->total(count($groups), 'گروه', 'عضو ' . Fmt::plain(Fmt::number(count($in))), $elsewhere === [] ? '' : 'در صفحه‌های دیگر: ' . implode('، ', $elsewhere));
        if (count($offered) < count($groups)) {
            $view->note('این حساب خود شماست؛ گذاشتنش در گروه «همکار» با مدیر دیگری است.');
        }

        return $view->help('هر گروه را بزنید تا مشتری در آن گذاشته یا از آن برداشته شود.' . "\n" . Icons::AGENTS . ' گروه «همکار»: ' . Fmt::e(GroupsScreen::partner($admin)) . "\n" . Icons::REFERRALS . ' گروه «با زیرمجموعه‌ها»: زیرمجموعه‌های مشتری، تا آخر زنجیره، هم با او به گروه می‌آیند و برداشتن او آن‌ها را بیرون نمی‌آورد. مدیران ربات و نماینده‌ها این‌طور عضو نمی‌شوند و کسی هم از راه آن‌ها نمی‌آید، حتی وقتی خودتان آن‌ها را در گروه بگذارید.')
            ->paged(1, $switches, $page, static fn(int $at): array => [self::ID, 'pg', [$id, $at]])
            ->back(CustomerScreen::ID, Nav::SHOW, $id);
    }
}
