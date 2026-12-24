<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Core;

use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Screens;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * «👑 حساب تلگرام مالک» (the owner's): the Telegram accounts that are the owner in the main bot (OwnerLinks, through the
 * panel's «مدیریت از ربات» routes) as a summary card, a one-time link for one more — opened from that account, copied at
 * a tap —, and an account let go, asked first by its name (red: it loses the shop's management from the bot). Every one
 * may be let go, the last too: the panel's login stays the owner's, and links one again.
 *
 * Actions: `link` (a new link), `drop` (telegram id: asks), `dropped` (telegram id: lets it go).
 */
final class OwnerAccountsScreen extends BaseScreen
{
    public const ID = 'ol';

    public const TITLE = Icons::OWNER . ' حساب تلگرام مالک';

    public function allows(AdminSeat $seat): bool
    {
        return $seat->principal->isTheOwner();
    }

    public function show(Admin $admin, array $args): View
    {
        return $this->view($admin, $admin->api->get('/settings/owner-telegram'));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        switch ($action) {
            case 'link':
                $answer = $admin->api->post('/settings/owner-telegram/link');
                $link = Json::part($answer, 'link');
                $url = is_string($link['url'] ?? null) ? $link['url'] : null;
                $admin->notice('✅ لینک تازه ساخته شد.');

                return $this->view($admin, $answer, $url, is_string($link['expires_at'] ?? null) ? $link['expires_at'] : null);
            case 'drop':
            case 'dropped':
                $name = self::names($admin, $admin->api->get('/settings/owner-telegram'))[$id] ?? null;
                if ($name === null) {
                    // Let go already (a second tap, an older window, the panel meanwhile).
                    $admin->notice('این حساب دیگر مالک نیست.');
                    break;
                }
                if ($action === 'dropped') {
                    return $this->letGo($admin, $id);
                }

                return $admin->confirm(
                    'این حساب دیگر مالک نباشد؟',
                    Button::to(Words::yes('برداشته شود'), self::ID, 'dropped', $id),
                    Button::to(Words::CANCEL, self::ID),
                    '<b>' . Fmt::e($name) . '</b> · ' . Fmt::code((string) $id) . "\n" . ($id === $admin->seat->user->telegram_id
                        ? 'این حساب خود شماست. اگر با لینک مدیر ربات شده‌اید، دیگر از ربات به مدیریت فروشگاه دسترسی ندارید، تا وقتی از پنل دوباره وصلش کنید. اگر پیش از آن هم مدیر ربات بوده‌اید، مدیر ربات می‌مانید و «⚙️ مدیریت» را دارید.'
                        : 'اگر با لینک مدیر ربات شده، دیگر از ربات به مدیریت فروشگاه دسترسی ندارد. اگر پیش از آن هم مدیر ربات بوده، مدیر ربات می‌ماند و «⚙️ مدیریت» را دارد، تا وقتی نقشش را در «کاربران» بردارید. هر وقت بخواهید، با یک لینک تازه دوباره وصل می‌شود.'),
                    danger: true,
                );
        }

        return $this->show($admin, $args);
    }

    /** The account `$id` owner no more: the list again — or, its own, what it still opens. */
    private function letGo(Admin $admin, int $id): View
    {
        $admin->api->delete('/settings/owner-telegram/' . $id);
        $admin->notice('✅ برداشته شد.');
        if ($id !== $admin->seat->user->telegram_id) {
            return $this->show($admin, []);
        }

        // An admin before its link stays one (OwnerLinks): the management stays theirs, as an admin.
        $view = View::make(self::TITLE);

        return $admin->seat->user->refresh()->isAdmin()
            ? $view->line('این حساب دیگر مالک نیست؛ مدیر ربات می‌ماند، چون پیش از وصل شدن هم مدیر ربات بود، و مدیریت فروشگاه را از «⚙️ مدیریت» دارد.')->back(Screens::HOME)
            : $view->line('این حساب دیگر مالک نیست؛ مدیریت از ربات برایش بسته شد.');
    }

    /**
     * The accounts — each a line of the summary, each let go from its own button (red, last) — and, just made, the new
     * link to open from the other account, to copy.
     *
     * @param array<string, mixed> $answer
     */
    private function view(Admin $admin, array $answer, ?string $url = null, ?string $until = null): View
    {
        $view = View::make(self::TITLE, Words::ROOT, Fmt::bare(Words::SETTINGS))
            ->line('حساب‌های تلگرامی که در ربات اصلی مالک‌اند: همه بخش‌های فروشگاه، مثل ورود به پنل.');
        $facts = [];
        $buttons = [];
        $handles = array_column(Json::rows($answer, 'accounts'), 'username', 'telegram_id');
        foreach (self::names($admin, $answer) as $id => $name) {
            $facts[$name] = Fmt::code((string) $id) . (is_string($handles[$id] ?? null) ? ' · ' . Fmt::ltr('@' . $handles[$id]) : '');
            $buttons[] = Button::to('🗑 برداشتن ' . $name, self::ID, 'drop', $id)->danger();
        }
        $view->card($facts);
        if ($url !== null) {
            $view->section('🔗 لینک تازه')
                ->card(['لینک' => Fmt::code($url), 'کار می‌کند تا' => Fmt::date($until, true)])
                ->note('این لینک را با همان حساب تلگرامی باز کنید که باید مالک شود؛ فقط یک بار کار می‌کند.');
        } elseif (is_string($answer['link_open_until'] ?? null)) {
            $view->line('⏳ لینکی که قبلا ساخته شده تا ' . Fmt::date($answer['link_open_until'], true) . ' کار می‌کند.');
        }

        // The way to add first, the ways to let go last (before the way back).
        return $view->row($url === null ? null : Button::copy(Words::copy('لینک'), $url))
            ->row(Button::to(Words::add('حساب دیگر'), self::ID, 'link')->success())
            ->grid(1, ...$buttons)
            ->back(Screens::SETTINGS);
    }

    /**
     * The linked accounts' names by Telegram id (plain text), the one looking marked «(شما)» — two of one name (two
     * «بی‌نام») told apart by their number.
     *
     * @param array<string, mixed> $answer
     * @return array<int, string>
     */
    private static function names(Admin $admin, array $answer): array
    {
        $names = [];
        foreach (Json::rows($answer, 'accounts') as $account) {
            if (is_int($account['telegram_id'] ?? null)) {
                $names[$account['telegram_id']] = is_string($account['name'] ?? null) ? $account['name'] : 'بی‌نام';
            }
        }
        $shared = array_count_values($names);
        $said = [];
        foreach ($names as $id => $name) {
            $said[$id] = $name . ($shared[$name] > 1 ? ' (' . Fmt::digits($id) . ')' : '') . ($id === $admin->seat->user->telegram_id ? ' (شما)' : '');
        }

        return $said;
    }
}
