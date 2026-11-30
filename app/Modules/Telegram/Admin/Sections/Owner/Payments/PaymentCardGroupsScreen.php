<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Payments;

use App\Core\Security\Encrypter;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Customers\Customer;
use App\Modules\Telegram\Admin\Sections\Customers\GroupsScreen;
use App\Modules\Telegram\Admin\Sections\Customers\UsersScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use Illuminate\Database\Connection;

/**
 * Which of the shop's customer groups a card of a card method is shown to (the panel's «نمایش به» on the card): «همه» —
 * no group: everyone —, then a switch per group, ✅ ticked or ◻️ not, saved at a tap with the method's other cards as they
 * are (Methods::saveCards(): this card's `group_ids` alone sent, the others keep theirs) — but the last group of a card
 * switched on, unticked, is asked first: it would be shown to everyone at once —; «همه» unticks them all. A
 * member of a card's groups is shown their groups' cards first, the cards for everyone only when those are full or off;
 * nobody else is shown it (PaymentWords::FOR_GROUPS). Many groups go by pages, the page kept while switches are tapped;
 * the groups ticked elsewhere are named over the switches. A tap reads and saves under the method's lock
 * (Methods::locked()); a group deleted since the window was drawn is refused, said over the groups again. A card off (a
 * new one while the shop has groups) says so, with «▶️ فعال کردن» under the switches; left with no group, it is said to
 * be for everyone, not shown to them. With no group in the shop, where groups are made instead (and a card off switched
 * on).
 *
 * Opened with the card's id (a card of PaymentCardsScreen's method). Actions: `tg` (card, group, 1|0: ticked or not —
 * the last group of a card on asks first), `tgy` (card, group: unticked, as asked), `all` (card: everyone), `pg` (card,
 * n: the groups' page n). State: `page`, of `card`.
 */
final class PaymentCardGroupsScreen extends BaseScreen
{
    public const ID = 'pmcg';

    public const TITLE = Icons::GROUPS . ' گروه‌ها';

    public function __construct(
        private readonly Encrypter $crypt,
        private readonly Connection $db,
    ) {}

    public function show(Admin $admin, array $args): View
    {
        [$method, $index] = Methods::located($admin, self::id($args));

        return $method === null || $index === null ? $admin->open(PaymentCardsScreen::ID) : $this->view($admin, $method, $index);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        if ($action === 'pg') {
            $admin->remember(self::ID, ['page' => self::page($args, 1), 'card' => $id]);

            return $this->show($admin, [(string) $id]);
        }
        if (!in_array($action, ['tg', 'tgy', 'all'], true)) {
            return $this->show($admin, $args);
        }
        try {
            // The card as it is now, not as the window drew it, read under the method's lock: another switch tapped
            // meanwhile — or at the same moment — stays.
            $tapped = Methods::locked($this->db, $admin, fn(): ?array => $this->tapped($admin, $action, $args));
        } catch (ApiRefusal $refusal) {
            if ($refusal->status !== 422 || $refusal->field('cards') === null) {
                throw $refusal;
            }

            // A group deleted since the window was drawn: the refusal said over the groups as they are now, its switch gone.
            return $this->show($admin, [(string) $id])->notices(['⚠️ ' . $refusal->lines()]);
        }
        if ($tapped === null) {
            return $admin->open(PaymentCardsScreen::ID);
        }
        if ($tapped['ask'] !== null) {
            // The last group of a card switched on: unticked, it is shown to everyone at once — asked, nothing saved yet.
            return $admin->confirm(
                'کارت برای همه شود؟',
                Button::to(Words::yes('برای همه شود', '✅'), self::ID, 'tgy', $id, self::id($args, 1)),
                Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id),
                Fmt::e('«' . $tapped['ask'] . '» تنها گروه این کارت است؛ با برداشتنش، این کارت فعال برای همه مشتری‌ها می‌شود. اگر کارت فقط برای گروه دیگری است، اول آن گروه را انتخاب کنید و بعد این یکی را بردارید.'),
            );
        }
        $admin->notice($tapped['said']);
        [$method, $index] = Methods::located($admin, $id, $tapped['method']);

        return $method === null || $index === null ? $admin->open(PaymentCardsScreen::ID) : $this->view($admin, $method, $index);
    }

    /**
     * A switch or «همه» tapped on the card as it is now, saved when it changes its groups: what to say and the method as
     * it stands — or, a switch (`tg`) that would untick the last group of a card switched on, the group's name to ask
     * about first, nothing saved (`tgy` unticks it as asked); null when the card is gone.
     *
     * @param list<string> $args
     * @return array{said: string, method: array<string, mixed>, ask: string|null}|null
     * @throws ApiRefusal
     */
    private function tapped(Admin $admin, string $action, array $args): ?array
    {
        [$method, $index] = Methods::located($admin, self::id($args));
        if ($method === null || $index === null) {
            return null;
        }
        $card = Json::rows($method, 'cards')[$index];
        $ids = self::ticked($card);
        $enabled = Json::on($card, 'enabled');
        // Off, it is shown to nobody yet: for everyone, not shown to them.
        $everyone = $enabled ? 'کارت به همه نشان داده می‌شود' : 'کارت برای همه است';
        if ($action === 'all') {
            $next = [];
            $said = '✅ ' . $everyone;
        } else {
            $group = self::id($args, 1);
            $on = $action === 'tg' && ($args[2] ?? '') === '1';
            $next = $on ? array_values(array_unique([...$ids, $group])) : array_values(array_diff($ids, [$group]));
            $name = self::name($admin, $group);
            if ($action === 'tg' && $enabled && $ids !== [] && $next === []) {
                return ['said' => '', 'method' => $method, 'ask' => $name];
            }
            $said = match (true) {
                $on => '✅ «' . $name . '» اضافه شد',
                $next === [] => '◻️ «' . $name . '» برداشته شد؛ ' . $everyone,
                default => '◻️ «' . $name . '» برداشته شد',
            };
        }
        if ($next !== $ids) {
            $cards = Methods::cards($method);
            $cards[$index]['group_ids'] = $next;
            $method = Methods::saveCards($admin, $this->crypt, $method, $cards);
        }

        return ['said' => $said, 'method' => $method, 'ask' => null];
    }

    /**
     * The card's groups and the shop's: who it is shown to now, the rule, «همه» and a switch per group.
     *
     * @param array<string, mixed> $method
     * @throws ApiRefusal
     */
    private function view(Admin $admin, array $method, int $index): View
    {
        $card = Json::rows($method, 'cards')[$index];
        $id = (int) ($card['id'] ?? 0);
        $ticked = self::ticked($card);
        $view = View::make(self::TITLE, ...PaymentWords::under((string) ($method['label'] ?? ''), Fmt::bare(PaymentCardsScreen::TITLE), 'کارت ' . Fmt::number($index + 1)))
            ->line(PaymentWords::summary((string) ($card['summary'] ?? '')));
        $groups = Customer::groups($admin);
        // A card off — a new one, made off while the shop has groups (PaymentCardFormScreen) —: switched on from here once
        // its groups are picked, for everyone with none.
        $off = !Json::on($card, 'enabled');
        if ($groups === [] && $ticked === []) {
            // Made off for groups deleted since: switched on from here too, for everyone.
            if ($off) {
                $view->line('⏸ این کارت غیرفعال است و به هیچ پرداختی نشان داده نمی‌شود.');
            }
            $view->line()->line('هنوز گروهی نساخته‌اید؛ اول در «' . Fmt::e(GroupsScreen::TITLE) . '» یک گروه بسازید و مشتری‌ها را در آن بگذارید، بعد این کارت را فقط به آن گروه نشان دهید.')
                ->row($admin->opens(GroupsScreen::ID) ? Button::to(GroupsScreen::TITLE, GroupsScreen::ID) : null)
                ->row($off ? Button::to(Words::ACTIVATE . ' برای همه', PaymentCardScreen::ID, 'on', $id, 1)->success() : null);

            return $view->back(PaymentCardScreen::ID, Nav::SHOW, $id);
        }

        // A group of the card's the shop's list no longer holds (deleted since it was read) stays, to be unticked.
        $known = Customer::ids($groups);
        foreach (Json::rows($card, 'groups') as $group) {
            if (!in_array((int) ($group['id'] ?? 0), $known, true)) {
                $groups[] = $group;
            }
        }
        // The page kept is this card's: another card's groups open on the first.
        if (($admin->state(self::ID)['card'] ?? null) !== $id) {
            $admin->remember(self::ID, ['card' => $id, 'page' => 1]);
        }
        $page = max(1, (int) ($admin->state(self::ID)['page'] ?? 1));
        $shown = Customer::ids(View::slice($groups, $page, View::CHOICES_MOST)[0]);
        $elsewhere = [];
        $switches = [];
        foreach ($groups as $group) {
            $groupId = (int) ($group['id'] ?? 0);
            $on = in_array($groupId, $ticked, true);
            $name = (string) ($group['name'] ?? '');
            if ($on && !in_array($groupId, $shown, true)) {
                $elsewhere[] = $name;
            }
            $switches[] = Button::to(Words::tick($on) . $name . ' · ' . Fmt::plain(Fmt::number(Customer::members($group))) . ' نفر', self::ID, 'tg', $id, $groupId, $on ? 0 : 1);
        }
        $view->total(count($groups), 'گروه', $elsewhere === [] ? '' : 'در صفحه‌های دیگر: ' . implode('، ', $elsewhere))
            ->line('نمایش به: <b>' . PaymentWords::shownTo($card) . '</b> — ' . Fmt::e(self::who($card, $off)));
        if ($off) {
            $view->line('⏸ این کارت غیرفعال است و به هیچ پرداختی نشان داده نمی‌شود. گروه‌هایش را انتخاب کنید و بعد فعالش کنید؛ اگر گروهی انتخاب نکنید، برای همه فعال می‌شود.');
        }
        if (Json::on($method, 'to_support')) {
            $view->line('ℹ️ پرداخت کارت به کارت الان به پیوی پشتیبانی می‌رود و کارت‌ها به مشتری نشان داده نمی‌شوند؛ گروه‌ها وقتی به کار می‌آیند که دوباره نشان داده شوند.');
        }

        return $view->note(Fmt::e(PaymentWords::FOR_GROUPS))
            ->row(Button::to(($ticked === [] ? Words::PICKED : '') . 'همه', self::ID, 'all', $id))
            ->paged(1, $switches, $page, static fn(int $at): array => [self::ID, 'pg', [$id, $at]])
            // Under groups picked, it says so: switched on for everyone meanwhile, it is shown again instead (PaymentCardScreen).
            ->row($off ? ($ticked === [] ? Button::to(Words::ACTIVATE . ' برای همه', PaymentCardScreen::ID, 'on', $id, 1) : Button::to(Words::ACTIVATE . ' کارت', PaymentCardScreen::ID, 'on', $id, 1, 1))->success() : null)
            ->back(PaymentCardScreen::ID, Nav::SHOW, $id);
    }

    /**
     * Who sees the card, in a sentence (the panel's line under its groups) — switched off, who will once it is on.
     *
     * @param array<string, mixed> $card
     */
    private static function who(array $card, bool $off): string
    {
        $groups = PaymentWords::groups($card);
        $who = match (count($groups)) {
            0 => 'همه مشتری‌ها این کارت را می‌بینند؛ با انتخاب گروه، فقط مشتری‌های آن گروه‌ها.',
            1 => 'فقط مشتری‌های گروه «' . $groups[0] . '» این کارت را می‌بینند.',
            default => 'فقط مشتری‌های این ' . Fmt::plain(Fmt::number(count($groups))) . ' گروه این کارت را می‌بینند.',
        };

        return $off ? 'فعال که شود، ' . $who : $who;
    }

    /**
     * The ids of the groups a card is shown to, in their order.
     *
     * @param array<string, mixed> $card
     * @return list<int>
     */
    private static function ticked(array $card): array
    {
        return array_map(static fn(array $group): int => (int) ($group['id'] ?? 0), Json::rows($card, 'groups'));
    }

    /** Group `$id`'s name among the shop's; a deleted group's words for one no longer there. */
    private static function name(Admin $admin, int $id): string
    {
        foreach (Customer::groups($admin) as $group) {
            if (Customer::int($group, 'id') === $id) {
                return Customer::text($group, 'name') ?? '';
            }
        }

        return UsersScreen::GONE_GROUP;
    }
}
