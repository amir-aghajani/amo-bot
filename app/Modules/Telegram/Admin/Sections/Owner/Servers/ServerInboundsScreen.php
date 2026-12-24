<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Servers;

use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * A server's inbounds (the panel's «اینباندها» card): what it sells — its inbounds as its panel last listed them, a
 * button each, the row: its «فروش» as a chip (🟢 for sale, ⏸ not), its name, protocol, port and clients; one the panel
 * has disabled is said without a button (it cannot be chosen, as the panel's switch is held) —, and «🔄 خواندن دوباره از
 * پنل». Each switch answers the whole list as the API then has it; a panel that builds a user in one inbound only
 * (Rebecca) takes one for sale at a time, and the API's refusal of a second says so. Each button names the server it
 * shows — an older window's acts on its own server, whichever server's page was opened since —; one without it (an
 * older version's) acts on the server last opened. A server whose panel has no inbounds (ServerWords::soldWhole(),
 * reached by an older button: its page offers none) is said to be sold whole, with nothing to read or switch. One whose
 * panel sells fixed packages (ServerWords::sellsPackages()) lists those packages in the same way — each with its traffic,
 * days and devices, and the panel's price for the owner alone —: many may be for sale at once, a plan picking one.
 *
 * Actions: `sell` (inbound id, 0/1, server id), `sync` (server id), `page` (server id, n — an older one n alone).
 */
final class ServerInboundsScreen extends BaseScreen
{
    public const ID = 'svi';

    /** Its buttons name an inbound first, not the server. */
    protected const NAMED = 0;

    public const TITLE = '📡 اینباندها';

    private const PER_PAGE = 10;

    private const SYNC = '🔄 خواندن دوباره از پنل';

    public function allows(AdminSeat $seat): bool
    {
        return $seat->isOwner();
    }

    public function show(Admin $admin, array $args): View
    {
        $id = ServerWords::current($admin, $args);
        if ($id === 0) {
            return $admin->open(ServersScreen::ID);
        }
        ServerWords::opened($admin, $id);
        if ((int) ($admin->state(self::ID)['server'] ?? 0) !== $id) {
            // Another server's list starts at its first page.
            $admin->remember(self::ID, ['server' => $id, 'page' => 1]);
        }
        $answer = $admin->api->get("/servers/{$id}");

        return $this->view($admin, Json::part($answer, 'server'), Json::rows($answer, 'inbounds'));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        // The server the button names, else the one last opened.
        $id = ServerWords::current($admin, [match ($action) {
            'sell' => $args[2] ?? '',
            'page' => count($args) > 1 ? $args[0] : '',
            default => $args[0] ?? '',
        }]);
        if ($id === 0) {
            return $admin->open(ServersScreen::ID);
        }
        ServerWords::opened($admin, $id);
        if (in_array($action, ['sell', 'sync'], true) && ServerWords::soldWhole(ServerWords::driver($admin, (string) (Json::part($admin->api->get("/servers/{$id}"), 'server')['driver'] ?? '')))) {
            // An older window's button on a panel without inbounds: nothing to read or switch — the page says so.
            return $this->show($admin, [(string) $id]);
        }
        switch ($action) {
            case 'sell':
                $on = self::id($args, 1) === 1;
                $inbounds = Json::rows($admin->api->patch("/servers/{$id}/inbounds/" . self::id($args), ['is_selectable' => $on]), 'inbounds');
                $admin->notice($on ? '✅ برای فروش انتخاب شد' : '⏸ از فروش برداشته شد');

                return $this->view($admin, Json::part($admin->api->get("/servers/{$id}"), 'server'), $inbounds);
            case 'sync':
                $answer = $admin->api->post("/servers/{$id}/inbounds/sync");
                $server = Json::part($answer, 'server');
                $admin->notice(ServerWords::sellsPackages($server) ? '✅ پکیج‌ها به‌روز شدند' : '✅ اینباندها به‌روز شدند');

                return $this->view($admin, $server, Json::rows($answer, 'inbounds'));
            case 'page':
                $admin->remember(self::ID, ['server' => $id, 'page' => self::page($args, max(0, count($args) - 1))]);
                break;
        }

        return $this->show($admin, [(string) $id]);
    }

    /**
     * The server's list, a page of it: its inbounds, or its packages — each of these a line too, its terms and the panel's
     * price in the panel's own words, which a button has no room for.
     *
     * @param array<string, mixed> $server
     * @param list<array<string, mixed>> $inbounds
     */
    private function view(Admin $admin, array $server, array $inbounds): View
    {
        $id = (int) ($server['id'] ?? 0);
        $packages = ServerWords::sellsPackages($server);
        $view = View::make($packages ? ServerWords::PACKAGES : self::TITLE, Words::ROOT, Fmt::bare(ServersScreen::TITLE), Fmt::name((string) ($server['name'] ?? '')))
            ->back(ServerScreen::ID, 'show', $id)
            ->refresh(self::ID, 'show', $id);
        if (!$packages && ServerWords::soldWhole(ServerWords::driver($admin, (string) ($server['driver'] ?? '')))) {
            return $view->line(ServerWords::SOLD_WHOLE);
        }
        $noun = $packages ? 'پکیج' : 'اینباند';
        if ($inbounds === []) {
            $view->line("<b>{$noun}ی ثبت نشده است.</b> با «" . self::SYNC . '» فهرست ' . ($packages ? 'پکیج‌هایی را که پنل می‌فروشد' : 'اینباندها را') . ' بگیرید و آن‌هایی را که می‌خواهید بفروشید روشن کنید.');
        } else {
            $selling = count(array_filter($inbounds, static fn(array $row): bool => Json::on($row, 'is_selectable') && Json::on($row, 'enabled')));
            $view->total(count($inbounds), $noun, Fmt::number($selling) . ' برای فروش');
        }

        [$shown, $page, $pages] = View::slice($inbounds, (int) ($admin->state(self::ID)['page'] ?? 1), self::PER_PAGE);
        $buttons = [];
        foreach ($shown as $inbound) {
            $chosen = Json::on($inbound, 'is_selectable');
            $name = ServerWords::inboundName($inbound);
            $about = $packages ? Fmt::e(ServerWords::packageTerms($inbound)) : ServerWords::protocol($inbound);
            // A disabled one cannot be chosen: the panel's switch is held for it — said, with no button.
            if (!Json::on($inbound, 'enabled')) {
                $view->line(Words::INACTIVE . ' <b>' . Fmt::e($name) . "</b> · {$about} — " . ($packages ? 'دیگر روی پنل فروخته نمی‌شود.' : 'در پنل خاموش است؛ برای فروش، اول در پنل روشنش کنید.'));

                continue;
            }
            $mark = $chosen ? '🟢 ' : '⏸ ';
            if ($packages) {
                $price = Json::text(Json::part($inbound, 'package'), 'price');
                $view->line($mark . '<b>' . Fmt::e($name) . "</b> · {$about}" . ($price === null ? '' : ' · قیمت در پنل: ' . Fmt::ltr($price)));
            }
            $clients = $packages ? '' : ' · ' . Fmt::number((int) ($inbound['client_count'] ?? 0)) . ' کلاینت';
            $buttons[] = Button::to($mark . $name . ' · ' . Fmt::plain($about) . $clients, self::ID, 'sell', (int) ($inbound['id'] ?? 0), $chosen ? 0 : 1, $id);
        }
        $view->grid(1, ...$buttons)
            ->row(Button::to(self::SYNC, self::ID, 'sync', $id))
            ->pager($page, $pages, self::ID, 'page', $id);
        if ($inbounds !== []) {
            $view->note("🟢 برای فروش · ⏸ فروخته نمی‌شود؛ با زدن دکمه هر {$noun} عوضش کنید.");
        }

        return $view->help($packages
            ? 'هر پلن روی این سرور یکی از پکیج‌های «برای فروش» را می‌فروشد و حجم، مدت و تعداد کاربرش باید همان پکیج باشد؛ تمدید، همان پکیج را دوباره از پنل می‌خرد. قیمت هر پکیج همان است که پنل می‌گوید (با واحد خود پنل) و فقط شما آن را می‌بینید.'
            : 'مشتری فقط روی اینباندهای «برای فروش» سرویس می‌گیرد؛ کلاینت‌های فعلی اینباندی که از فروش برداشته شود دست نمی‌خورند. بعضی پنل‌ها (مثل ' . Fmt::ltr('Rebecca') . ') هر کاربر را فقط در یک سرویس می‌سازند؛ آنجا هر بار فقط یک اینباند برای فروش است و برای فروش اینباند دیگر، اول علامت فروش اینباند فعلی را بردارید.');
    }
}
