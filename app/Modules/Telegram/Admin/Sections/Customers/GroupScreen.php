<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Customers;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Persian;

/**
 * One customer group (a row of the panel's «گروه‌ها»; it has no route for one: read from the list): a card of its members,
 * its «همکار» and «زیرمجموعه‌ها هم عضو شوند» switches and its place in the admin's order; its customers on the users list
 * (the screen's main way on); and the group renamed (typed), switched, moved up or down, deleted — asked first, red, in
 * the panel's words (its customers only leave it; a card shown to it and to other groups is shown to those alone after;
 * the cashback rules for its members go with it, the cashback earned staying); a delete the panel refuses (a card-to-card
 * card shown to this group alone) said over the group, whole, as it names the cards. A group the seat's own account is in
 * (one of the shop's admins') is not switched to «همکار» from here: their own prices are another admin's. «زیرمجموعه‌ها هم
 * عضو شوند» switched on for a group with members is asked first: it brings their referrals in at once, and switched off
 * takes none out.
 *
 * Opened with the group's id. Actions: `users` (id: the users list narrowed to it), `name` (id: asks), `ap` (id, 1|0:
 * «همکار» on or off), `rf` (id, 1|0: «زیرمجموعه‌ها هم عضو شوند» on — asked first with members — or off), `rfy` (id: on,
 * as asked), `up` / `down` (id, its place from 1 as drawn: moved only from there), `del` (id: asks), `gone` (id:
 * deleted). Answers: `name` (id).
 */
final class GroupScreen extends BaseScreen
{
    public const ID = 'ugv';

    /** What the cashback earned so far keeps, whatever a delete takes of the rules (the panel's CASHBACK_KEPT). */
    private const CASHBACK_KEPT = 'کش‌بکی که سفارش‌ها تا امروز گرفته‌اند سر جایش می‌ماند.';

    /** A delete's line on the cards shown to the group (the panel's CARDS_ON_DELETE, groups-list.tsx). */
    public const CARDS_ON_DELETE = 'کارتی از روش‌های کارت به کارت که برای این گروه و گروه‌های دیگر است، بعد از حذف فقط به مشتری‌های آن گروه‌های دیگر نشان داده می‌شود؛ گروهی که تنها گروه یک کارت است حذف نمی‌شود.';

    public function show(Admin $admin, array $args): View
    {
        [$group, $groups] = $this->read($admin, self::id($args));
        if ($group === null) {
            $admin->alert('این گروه دیگر وجود ندارد.');

            return $admin->open(GroupsScreen::ID);
        }

        return $this->view($admin, $group, $groups);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        [$group, $groups] = $this->read($admin, $id);
        if ($group === null) {
            return $this->show($admin, $args);
        }
        $name = Json::text($group, 'name') ?? '';
        switch ($action) {
            case 'users':
                // The list as the card counts it: a search, a pill or a loyalty tier left on it would hide some (its
                // order stays).
                $admin->remember(UsersScreen::ID, ['group' => $id, 'group_name' => $name, 'loyalty' => null, 'loyalty_name' => null, 'page' => 1, 'search' => '', 'f' => []]);

                return $admin->open(UsersScreen::ID);
            case 'name':
                return $admin->ask(GroupsScreen::nameQuestion(self::ID, 'name', [$id], $name));
            case 'ap':
                $on = ($args[1] ?? '') === '1';
                // A second tap of a stale button: as it stands already, nothing sent.
                if ($on === Json::on($group, 'agent_pricing')) {
                    return $this->show($admin, [(string) $id]);
                }
                $this->save($admin, $group, ['agent_pricing' => $on]);
                $admin->notice($on ? '▶️ «همکار» روشن شد' : '⏸ «همکار» خاموش شد');

                return $this->show($admin, [(string) $id]);
            case 'rf':
                $on = ($args[1] ?? '') === '1';
                // A second tap of a stale button: as it stands already, nothing asked or sent.
                if ($on === Json::on($group, 'with_referrals')) {
                    return $this->show($admin, [(string) $id]);
                }
                $members = Customer::members($group);
                if ($on && $members > 0) {
                    // Switched on, it brings the members' referrals in at once, and switched off it takes none out: asked.
                    return $admin->confirm(
                        '«' . GroupsScreen::REFERRALS . '» روشن شود؟',
                        Button::to(Words::yes('روشن شود', '▶️'), self::ID, 'rfy', $id)->about($members, (int) Json::on($group, 'agent_pricing')),
                        Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id),
                        Fmt::e('زیرمجموعه‌های ' . Persian::number($members) . ' عضو فعلی «' . Fmt::name($name) . '»، و زیرمجموعه‌های آن‌ها تا آخر زنجیره، همین حالا عضو گروه می‌شوند؛ خاموش کردنش بعدا کسی را بیرون نمی‌آورد. مدیران ربات و نماینده‌ها این‌طور عضو نمی‌شوند و کسی هم از راه آن‌ها نمی‌آید، حتی اگر خودشان عضو گروه باشند.')
                            . (Json::on($group, 'agent_pricing') ? "\n" . Fmt::e('این گروه «همکار» است؛ آن‌ها هم قیمت نماینده می‌پردازند.') : ''),
                    );
                }

                return $this->referrals($admin, $group, $on);
            case 'rfy':
                if (Json::on($group, 'with_referrals')) {
                    return $this->show($admin, [(string) $id]);
                }
                // More members now bring more in than it said, and none leaves by switching it off: asked again.
                if (!$admin->stillAbout($args, Customer::members($group), (int) Json::on($group, 'agent_pricing'))) {
                    return $this->act($admin, 'rf', [(string) $id, '1']);
                }

                return $this->referrals($admin, $group, true);
            case 'up':
            case 'down':
                $ids = Customer::ids($groups);
                $at = (int) array_search($id, $ids, true);
                $to = $action === 'up' ? $at - 1 : $at + 1;
                // Only from the place its button was drawn at: a second tap (a double tap, an older window) moves nothing
                // again, the group shown where it now is.
                if (self::stillAt($args, 1, $at + 1) && isset($ids[$to])) {
                    [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
                    $admin->api->post('/customer-groups/reorder', ['ids' => $ids]);
                    $admin->notice('✅ ترتیب ذخیره شد');
                }

                return $this->show($admin, [(string) $id]);
            case 'del':
                $count = Customer::members($group);
                $details = match (true) {
                    $count === 0 => 'هیچ مشتری‌ای در این گروه نیست.',
                    $count === 1 => 'یک مشتری در این گروه است؛ فقط از گروه بیرون می‌آید و حسابش دست نمی‌خورد.',
                    default => Fmt::number($count) . ' مشتری در این گروه هستند؛ فقط از گروه بیرون می‌آیند و حسابشان دست نمی‌خورد.',
                };

                $cashback = self::cashbackOnDelete($admin, $id);

                return $admin->confirm(
                    'این گروه حذف شود؟',
                    Button::to(Words::yes('حذف شود'), self::ID, 'gone', $id)->about($count, (string) $cashback),
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id),
                    Fmt::e('«' . Fmt::name($name) . '» حذف می‌شود.') . "\n" . $details . "\n" . Fmt::e(self::CARDS_ON_DELETE) . ($cashback === null ? '' : "\n" . Fmt::e($cashback)),
                    danger: true,
                );
            case 'gone':
                // The members and the cashback rules that go with it, as the question counted them.
                if (!$admin->stillAbout($args, Customer::members($group), (string) self::cashbackOnDelete($admin, $id))) {
                    return $this->act($admin, 'del', [(string) $id]);
                }
                try {
                    $admin->api->delete("/customer-groups/{$id}");
                } catch (ApiRefusal $refusal) {
                    if ($refusal->status !== 422 || $refusal->field('cards') === null) {
                        throw $refusal;
                    }

                    // A card shown to this group alone: the refusal names the cards, longer than a popup shows — said
                    // over the group's screen, whole.
                    return $this->show($admin, [(string) $id])->notices(['⚠️ ' . $refusal->lines()]);
                }
                $admin->notice('🗑 گروه حذف شد');

                return $admin->open(GroupsScreen::ID);
        }

        return $this->show($admin, [(string) $id]);
    }

    /**
     * What a delete does to the cashback rules for the group's members alone — the database deletes them with it — in the
     * panel's words (groups-list.tsx's cashbackOnDelete()): how many go, or, the rules unread (a seat the route refuses),
     * that its rules go whatever they are; null for a group no rule names.
     */
    private static function cashbackOnDelete(Admin $admin, int $id): ?string
    {
        try {
            $rules = array_filter(Json::rows($admin->api->get('/cashback/rules'), 'rules'), static fn(array $rule): bool => Customer::int(Json::part($rule, 'customer_group'), 'id') === $id);
        } catch (ApiRefusal) {
            return 'قانون‌های کش‌بک این گروه هم حذف می‌شوند؛ ' . self::CASHBACK_KEPT;
        }

        return match (count($rules)) {
            0 => null,
            1 => 'قانون کش‌بک این گروه هم حذف می‌شود؛ ' . self::CASHBACK_KEPT,
            default => Persian::number(count($rules)) . ' قانون کش‌بک این گروه هم حذف می‌شوند؛ ' . self::CASHBACK_KEPT,
        };
    }

    /**
     * Save `$changes` to the group through the panel's PUT, which takes its name each time (a switch left out keeps its
     * value); refused when anyone saved it since `$group` was read (OpenedRow), so the name sent back undoes no one's.
     *
     * @param array<string, mixed> $group
     * @param array<string, mixed> $changes
     * @return array<string, mixed> The API's answer
     * @throws ApiRefusal
     */
    private function save(Admin $admin, array $group, array $changes): array
    {
        return $admin->api->put('/customer-groups/' . Customer::int($group, 'id'), $changes + ['name' => Json::text($group, 'name') ?? '', 'updated_at' => $group['updated_at'] ?? null]);
    }

    /**
     * «زیرمجموعه‌ها هم عضو شوند» switched on or off, the group again — how many came in with it said (the save's
     * `brought`).
     *
     * @param array<string, mixed> $group
     * @throws ApiRefusal
     */
    private function referrals(Admin $admin, array $group, bool $on): View
    {
        $joined = Customer::int($this->save($admin, $group, ['with_referrals' => $on]), 'brought');
        $admin->notice($on
            ? '▶️ «' . GroupsScreen::REFERRALS . '» روشن شد' . ($joined > 0 ? ' · ' . Persian::number($joined) . ' نفر به گروه ' . ($joined === 1 ? 'آمد' : 'آمدند') : '')
            : '⏸ «' . GroupsScreen::REFERRALS . '» خاموش شد');

        return $this->show($admin, [(string) Customer::int($group, 'id')]);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $id = self::id($args);
        [$group] = $this->read($admin, $id);
        if ($action !== 'name' || $group === null) {
            return $this->show($admin, $args);
        }
        $this->save($admin, $group, ['name' => $answer->text()]);
        $admin->notice('✅ گروه ذخیره شد');

        return $this->show($admin, [(string) $id]);
    }

    /**
     * The group of `$id` and every group in order, as the panel lists them; the group null when it is gone.
     *
     * @return array{0: array<string, mixed>|null, 1: list<array<string, mixed>>}
     */
    private function read(Admin $admin, int $id): array
    {
        $groups = Customer::groups($admin);
        foreach ($groups as $group) {
            if (Customer::int($group, 'id') === $id) {
                return [$group, $groups];
            }
        }

        return [null, $groups];
    }

    /**
     * Whether group `$id` holds the seat's own account, one of the shop's admins' (AdminSeat::isAdmin()) — read from
     * their customer page (GET /users/{id}), not remembered as the customer the screens are on; false when it cannot be
     * read.
     */
    private static function holdsOwn(Admin $admin, int $id): bool
    {
        $own = $admin->seat->principal->customer?->id;
        if ($own === null) {
            return false;
        }
        try {
            $groups = Json::rows(Customer::row($admin->api->get('/users/' . $own)), 'groups');
        } catch (ApiRefusal) {
            return false;
        }

        return in_array($id, Customer::ids($groups), true);
    }

    /**
     * @param array<string, mixed> $group
     * @param list<array<string, mixed>> $groups
     */
    private function view(Admin $admin, array $group, array $groups): View
    {
        $id = Customer::int($group, 'id');
        $partner = Json::on($group, 'agent_pricing');
        $referrals = Json::on($group, 'with_referrals');
        $ids = Customer::ids($groups);
        $at = (int) array_search($id, $ids, true);

        $view = View::make(Icons::GROUPS . ' ' . Fmt::name(Json::text($group, 'name')), ...GroupsScreen::under(Fmt::bare(GroupsScreen::TITLE)))
            ->card([
                'مشتری‌ها' => Fmt::number(Customer::members($group)) . ' نفر',
                'همکار' => Fmt::onOff($partner),
                GroupsScreen::REFERRALS => Fmt::onOff($referrals),
                'جایگاه' => Fmt::number($at + 1) . ' از ' . Fmt::number(count($ids)),
                'ساخته شده' => Fmt::date(Json::text($group, 'created_at')),
            ])
            ->row(Button::to(Icons::CUSTOMERS . ' مشتری‌های این گروه', self::ID, 'users', $id)->primary());
        // «همکار» switched on for a group the seat's own account is in would set their own prices
        // (ActorRefusedException::ownPrices()): another admin switches it.
        $mine = !$partner && self::holdsOwn($admin, $id);
        if ($mine) {
            $view->note('حساب خود شما در این گروه است؛ روشن کردن «همکار» آن با مدیر دیگری است.');
        }
        $view->tiles(
            Button::to(Words::edit('نام'), self::ID, 'name', $id),
            $mine ? null : Button::to(Words::turn(!$partner, 'همکار'), self::ID, 'ap', $id, $partner ? 0 : 1),
            Button::to(Words::turn(!$referrals, GroupsScreen::REFERRALS), self::ID, 'rf', $id, $referrals ? 0 : 1),
        )
            ->row(...self::movers($at + 1, count($ids), self::ID, $id))
            ->row(Button::to(Words::DELETE . ' گروه', self::ID, 'del', $id)->danger());

        return $view->help('همکار: ' . GroupsScreen::partner($admin) . "\n" . GroupsScreen::REFERRALS . ': ' . GroupsScreen::REFERRALS_HINT)->back(GroupsScreen::ID);
    }
}
