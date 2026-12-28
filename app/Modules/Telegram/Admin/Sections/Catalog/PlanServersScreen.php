<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Catalog;

use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Messages;
use App\Support\Persian;
use App\Support\Traffic;

/**
 * The servers a plan in the form is sold on (the panel's «سرورها» tab, the draft PlanEditScreen keeps): each entry the
 * whole server — every inbound marked sellable, now and later — or chosen inbounds; a server that cannot sell now stays
 * listed with why. Add one (pick the server, then the whole of it or its inbounds), or take one off; nothing is saved
 * before the form is. A server whose panel has no inbounds (`sold_whole`) is only ever the whole server. On one whose
 * panel sells fixed packages (`sells_packages`) the entry is exactly one package, for sale: picking it sets the plan's
 * traffic, term (its days in hours) and devices to the package's, as the API's check requires, and says so — the API
 * still refuses a plan whose other package servers' packages differ, in its own words on the summary.
 *
 * A usage plan's («پرداخت به ازای مصرف») servers are those that switch a client off and on and sell no packages: the
 * others are not offered to add (how many, said), an older button for one refused in the API's words, and one on the
 * draft already marked with why (unfit()) — the save refuses it too. A plan with a traffic limit is told so of a server
 * whose panel holds no client to one (`no_quota`).
 *
 * Every list of choices — the plan's servers, the servers to add, a server's inbounds — goes by pages (View::paged).
 *
 * Actions: `show` (page of the plan's servers), `add` (page), `pick` (server id), `all` (server id), `in` (server id:
 * its inbounds), `ip` (page of them), `t` (inbound id: ticked or not), `ok` (the ticked ones added), `del` (server id),
 * `pk` (package id: the one package, on a package server). An older whole-server or ticked button on a package server
 * shows its packages instead.
 */
final class PlanServersScreen extends BaseScreen
{
    public const ID = 'pls';

    public const TITLE = Icons::SERVERS . ' سرورهای پلن';

    /** The servers section (the owner's), where a shop without a server adds one. */
    private const SERVERS = 'sv';

    /** Who sets a server up for an agent's seat, which has no servers' pages: the main shop's support. */
    private const SETS_UP = 'پشتیبانی';

    /** What a server sold whole (its panel without inbounds, Hiddify's) gives a sale. */
    private const SOLD_WHOLE = 'این پنل اینباند ندارد و هر سرویس همه پروتکل‌های روشن پنل را می‌گیرد.';

    public function show(Admin $admin, array $args): View
    {
        $draft = PlanEditScreen::draft($admin);
        if ($draft === null) {
            return $admin->open(PlansScreen::ID);
        }
        $servers = PlanEditScreen::options($admin)['servers'];
        $entries = self::entries($draft);
        $view = View::make(self::TITLE, ...PlanEditScreen::under())
            ->lines(...self::lines($admin, $draft, $servers));
        $taken = array_column($entries, 'server_id');
        $remaining = array_filter($servers, static fn(array $server): bool => !in_array((int) $server['id'], $taken, true) && self::unfit($server, $draft) === null);
        $unfit = count(array_filter($servers, static fn(array $server): bool => !in_array((int) $server['id'], $taken, true) && self::unfit($server, $draft) !== null));
        if ($unfit > 0) {
            $view->note(Fmt::number($unfit) . (PlanDraft::usage($draft)
                ? ' سرور که پکیج می‌فروشد یا سرویس را خاموش و روشن نمی‌کند برای پلن «پرداخت به ازای مصرف» نیست.'
                : ' سرور برای این پلن نیست، چون پنلش حجم را محدود نمی‌کند.'));
        }
        if ($servers === []) {
            $view->line()->line($admin->seat->isOwner()
                ? 'هنوز سروری ندارید؛ اول یک سرور اضافه کنید، بعد اینجا انتخابش کنید.'
                : 'فروشگاه هنوز سروری ندارد که پلن روی آن فروخته شود؛ از ' . self::SETS_UP . ' بخواهید سروری اضافه کند.');
        } elseif ($remaining === [] && $unfit === 0) {
            $view->note('همه سرورها به این پلن اضافه شده‌اند.');
        }

        if (PlanEditScreen::asking($admin)) {
            $view->row(Button::to('✔️ ادامه', PlanEditScreen::ID, 'next', 'servers')->primary());
        }
        if ($remaining !== []) {
            $view->row(Button::to(Words::add('سرور'), self::ID, 'add')->success());
        }
        if ($servers === [] && $admin->seat->isOwner()) {
            $view->row(Button::to(Icons::SERVERS . ' افزودن سرور در «سرورها»', self::SERVERS));
        }
        $view->paged(1, array_map(static fn(array $entry): Button => Button::to('➖ برداشتن ' . self::name((int) $entry['server_id'], $servers, 36), self::ID, 'del', (int) $entry['server_id'])->danger(), $entries), self::page($args), static fn(int $page): array => [self::ID, Nav::SHOW, [$page]]);

        return $view->help('مشتری هنگام خرید یکی از این سرورها را انتخاب می‌کند و یک اشتراک روی همه اینباندهای آن ردیف می‌گیرد. «کل سرور» یعنی هر اینباندی که روی سرور قابل فروش باشد، حالا و در آینده. '
            . (PlanDraft::usage($draft)
                ? 'پلن «پرداخت به ازای مصرف» فقط روی سروری فروخته می‌شود که پنلش سرویس را خاموش و روشن کند و پکیج نفروشد: وقتی موجودی کیف پول مشتری تمام شود، سرویس روی پنل خاموش می‌شود.'
                : 'روی سروری که پکیج می‌فروشد، پلن یکی از پکیج‌های آن را می‌فروشد و حجم، مدت و تعداد کاربرش همان پکیج است.')
            . ' تا پلن ذخیره نشود، چیزی ذخیره نمی‌شود.')
            ->back(PlanEditScreen::ID, 'sum', 'servers');
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $draft = PlanEditScreen::draft($admin);
        if ($draft === null) {
            return $admin->open(PlansScreen::ID);
        }
        $id = self::id($args);
        $servers = PlanEditScreen::options($admin)['servers'];
        $server = CatalogFmt::find($servers, $id);
        $entries = self::entries($draft);
        // An older button for a server the plan is not sold on: refused in the API's words.
        $unfit = $server === null || !in_array($action, ['pick', 'all', 'in'], true) ? null : self::unfit($server, $draft);
        if ($unfit !== null) {
            $admin->alert($unfit);

            return $this->show($admin, []);
        }
        switch ($action) {
            case 'add':
                return $this->choices($draft, $entries, $servers, self::page($args));
            case 'pick':
                return $server === null ? $this->show($admin, []) : $this->mode($admin, $server, self::page($args, 1));
            case 'pk':
                return $this->package($admin, $servers, $entries, $id);
            case 'all':
                if ($server !== null && self::sellsPackages($server)) {
                    // An older button: a package server is one package, never the whole of it.
                    return $this->mode($admin, $server);
                }
                if ($server !== null && !in_array($id, array_column($entries, 'server_id'), true)) {
                    PlanEditScreen::put($admin, ['servers' => [...$entries, ['server_id' => $id, 'all_inbounds' => true, 'inbound_ids' => []]]], 'servers');
                    $admin->notice('✅ «' . Fmt::name((string) $server['name']) . '» به پلن اضافه شد');
                }
                break;
            case 'in':
                if ($server === null) {
                    break;
                }
                if (self::soldWhole($server) || self::sellsPackages($server)) {
                    return $this->mode($admin, $server);
                }
                $admin->remember(self::ID, ['server' => $id, 'ids' => [], 'page' => 1]);

                return $this->inbounds($admin, $server);
            case 'ip':
                $server = CatalogFmt::find($servers, (int) ($admin->state(self::ID)['server'] ?? 0));
                if ($server === null) {
                    break;
                }
                $admin->remember(self::ID, ['page' => self::page($args)]);

                return $this->inbounds($admin, $server);
            case 't':
                $pick = $admin->state(self::ID);
                $server = CatalogFmt::find($servers, (int) ($pick['server'] ?? 0));
                if ($server === null) {
                    break;
                }
                if (self::sellsPackages($server)) {
                    return $this->mode($admin, $server);
                }
                foreach ((array) ($server['inbounds'] ?? []) as $inbound) {
                    if (is_array($inbound) && (int) ($inbound['id'] ?? 0) === $id) {
                        if (!(bool) ($inbound['enabled'] ?? false)) {
                            $admin->alert('این اینباند روی پنل غیرفعال است و قابل فروش نیست.');
                            break;
                        }
                        $ids = array_map(intval(...), (array) ($pick['ids'] ?? []));
                        $admin->remember(self::ID, ['ids' => in_array($id, $ids, true) ? array_values(array_diff($ids, [$id])) : [...$ids, $id]]);
                    }
                }

                return $this->inbounds($admin, $server);
            case 'ok':
                $pick = $admin->state(self::ID);
                $server = CatalogFmt::find($servers, (int) ($pick['server'] ?? 0));
                $ids = array_map(intval(...), (array) ($pick['ids'] ?? []));
                if ($server === null) {
                    break;
                }
                $unfit = self::unfit($server, $draft);
                if ($unfit !== null) {
                    $admin->alert($unfit);
                    $admin->forget(self::ID);
                    break;
                }
                if (self::sellsPackages($server)) {
                    return $this->mode($admin, $server);
                }
                if ($ids === []) {
                    $admin->alert('یا کل سرور را انتخاب کنید یا دست‌کم یک اینباند.');

                    return $this->inbounds($admin, $server);
                }
                if (!in_array((int) $server['id'], array_column($entries, 'server_id'), true)) {
                    PlanEditScreen::put($admin, ['servers' => [...$entries, ['server_id' => (int) $server['id'], 'all_inbounds' => false, 'inbound_ids' => $ids]]], 'servers');
                    $admin->notice('✅ «' . Fmt::name((string) $server['name']) . '» با ' . Persian::number(count($ids)) . ' اینباند به پلن اضافه شد');
                }
                $admin->forget(self::ID);
                break;
            case 'del':
                PlanEditScreen::put($admin, ['servers' => array_values(array_filter($entries, static fn(array $entry): bool => (int) $entry['server_id'] !== $id))], 'servers');
                $admin->notice('✖️ از پلن برداشته شد');
                break;
        }

        return $this->show($admin, []);
    }

    /**
     * The draft's entries as lines: each server with what a purchase gets on it, and why one cannot sell now.
     *
     * @param array<string, mixed> $draft
     * @param list<array<string, mixed>> $servers The form's choices (PlanEditScreen::options())
     * @return list<string>
     */
    public static function lines(Admin $admin, array $draft, array $servers): array
    {
        $entries = self::entries($draft);
        if ($entries === []) {
            return ['هنوز سروری انتخاب نشده است.'];
        }
        $lines = [];
        foreach ($entries as $entry) {
            $server = CatalogFmt::find($servers, (int) $entry['server_id']);
            if ($server === null) {
                // Not among the choices: kept from an agent's shop by the main shop — or, in the main shop, which keeps
                // nothing from itself, deleted since the form opened.
                $lines[] = '• ' . Fmt::e(self::name((int) $entry['server_id'], $servers));
                $lines[] = $admin->seat->shop()->isMain()
                    ? '⚠️ این سرور دیگر نیست؛ آن را از پلن بردارید تا پلن ذخیره شود.'
                    : '⚠️ پشتیبانی فروشگاه اصلی این سرور را برای این فروشگاه پنهان کرده است؛ پلن روی آن فروخته نمی‌شود.';
                continue;
            }
            $unfit = self::unfit($server, $draft);
            if ($unfit !== null) {
                $lines[] = '• ' . Fmt::e(Fmt::name((string) $server['name']));
                $lines[] = '⚠️ ' . Fmt::e($unfit . (PlanDraft::usage($draft) ? ' آن را از پلن بردارید.' : ''));
                continue;
            }
            if (self::sellsPackages($server)) {
                $lines = [...$lines, ...self::packageLines($draft, $server, $entry['inbound_ids'])];
                continue;
            }
            if (self::soldWhole($server)) {
                $lines[] = '• ' . Fmt::e(Fmt::name((string) $server['name'])) . ' · کل سرور';
                if (is_string($server['unsellable_reason'] ?? null)) {
                    $lines[] = '⚠️ ' . Fmt::e($server['unsellable_reason'] . ' تا درست نشود، مشتری این سرور را نمی‌بیند.');
                }
                $lines[] = self::SOLD_WHOLE;
                continue;
            }
            $all = (bool) $entry['all_inbounds'];
            $inbounds = array_filter((array) ($server['inbounds'] ?? []), static fn(mixed $inbound): bool => is_array($inbound) && ($all ? self::sellable($inbound) : in_array((int) ($inbound['id'] ?? 0), $entry['inbound_ids'], true)));
            $lines[] = '• ' . Fmt::e(Fmt::name((string) $server['name'])) . ' · ' . ($all ? 'کل سرور · ' . Persian::number(count($inbounds)) . ' اینباند قابل فروش' : Persian::number(count($inbounds)) . ' اینباند انتخاب‌شده');
            if (is_string($server['unsellable_reason'] ?? null)) {
                $lines[] = '⚠️ ' . Fmt::e($server['unsellable_reason'] . ' تا درست نشود، مشتری این سرور را نمی‌بیند.');
            } elseif ($inbounds === []) {
                $lines[] = '⚠️ فعلا اینباند قابل فروشی روی این سرور نیست؛ ' . ($admin->seat->isOwner() ? 'در صفحه سرور اینباندها را برای فروش علامت بزنید.' : 'از ' . self::SETS_UP . ' بخواهید اینباندهایش را برای فروش علامت بزند.');
            }
        }

        return $lines;
    }

    /**
     * The servers not on the plan yet, to add one: page `$page` of them, each with what it sells now — only
     * those the plan may be sold on (unfit()).
     *
     * @param array<string, mixed> $draft
     * @param list<array{server_id: int, all_inbounds: bool, inbound_ids: list<int>}> $entries
     * @param list<array<string, mixed>> $servers
     */
    private function choices(array $draft, array $entries, array $servers, int $page): View
    {
        $view = View::make(Words::add('سرور'), ...PlanEditScreen::under(Fmt::bare(self::TITLE)))->line('کدام سرور؟');
        $remaining = array_values(array_filter($servers, static fn(array $server): bool => !in_array((int) $server['id'], array_column($entries, 'server_id'), true) && self::unfit($server, $draft) === null));
        // Why a server of the page cannot sell now: its button says only that it cannot (paged() lays CHOICES_MOST a page the same way).
        [$shown, $page] = View::slice($remaining, $page, View::CHOICES_MOST);
        foreach ($shown as $server) {
            if (is_string($server['unsellable_reason'] ?? null)) {
                $view->line('⚠️ ' . Fmt::e(Fmt::name((string) $server['name'])) . ': ' . Fmt::e($server['unsellable_reason'] . ' تا درست نشود، مشتری این پلن را روی آن نمی‌بیند.'));
            }
        }
        $view->paged(1, array_map(static fn(array $server): Button => Button::to(
            (is_string($server['unsellable_reason'] ?? null) ? '⚠️ ' : CatalogFmt::emoji(Words::ACTIVE) . ' ') . Fmt::name((string) $server['name'], 24) . ' · ' . match (true) {
                self::soldWhole($server) => 'کل سرور',
                self::sellsPackages($server) => Persian::number(self::sellableCount($server)) . ' پکیج',
                default => Persian::number(self::sellableCount($server)) . ' اینباند',
            },
            self::ID,
            'pick',
            (int) $server['id'],
        ), $remaining), $page, static fn(int $at): array => [self::ID, 'add', [$at]]);

        return $view->back(self::ID);
    }

    /**
     * How the server is added: whole, or chosen inbounds — one sold whole (soldWhole()) only whole, one that sells fixed
     * packages (sellsPackages()) by its one package (packages()).
     *
     * @param array<string, mixed> $server
     */
    private function mode(Admin $admin, array $server, int $page = 1): View
    {
        $view = View::make(Icons::SERVERS . ' ' . Fmt::name((string) $server['name']), ...PlanEditScreen::under(Fmt::bare(self::TITLE)));
        if (is_string($server['unsellable_reason'] ?? null)) {
            $view->line('⚠️ ' . Fmt::e($server['unsellable_reason'] . ' تا درست نشود، مشتری این پلن را روی آن نمی‌بیند.'));
        }
        if (self::sellsPackages($server)) {
            return $this->packages($admin, $server, $view, $page);
        }
        if (self::soldWhole($server)) {
            return $view->line('کل سرور؛ ' . self::SOLD_WHOLE)
                ->row(Button::to(Icons::SERVERS . ' کل سرور', self::ID, 'all', (int) $server['id'])->primary())
                ->back(self::ID, 'add');
        }
        $view->line('• کل سرور: هر اینباندی که ' . ($admin->seat->isOwner() ? 'در صفحه سرور «قابل فروش» باشد' : self::SETS_UP . ' روی این سرور برای فروش گذاشته باشد') . '، حالا و در آینده، جزو این پلن است (الان ' . Persian::number(self::sellableCount($server)) . ' مورد).')
            ->line('• انتخاب اینباندها: فقط همان اینباندهایی که علامت می‌زنید.');

        return $view->row(Button::to(Icons::SERVERS . ' کل سرور', self::ID, 'all', (int) $server['id'])->primary(), Button::to('☑️ انتخاب اینباندها', self::ID, 'in', (int) $server['id']))
            ->back(self::ID, 'add');
    }

    /**
     * The server's inbounds to tick, by pages (the page the chat keeps); one switched off on its panel cannot be.
     *
     * @param array<string, mixed> $server
     */
    private function inbounds(Admin $admin, array $server): View
    {
        $pick = $admin->state(self::ID);
        $ticked = array_map(intval(...), (array) ($pick['ids'] ?? []));
        $view = View::make('☑️ اینباندهای «' . Fmt::name((string) $server['name']) . '»', ...PlanEditScreen::under(Fmt::bare(self::TITLE)))
            ->line('اینباندهایی را که این پلن روی آن‌ها فروخته می‌شود علامت بزنید؛ 🚫 روی پنل غیرفعال است.');
        $buttons = [];
        foreach ((array) ($server['inbounds'] ?? []) as $inbound) {
            if (!is_array($inbound)) {
                continue;
            }
            $id = (int) ($inbound['id'] ?? 0);
            $mark = !(bool) ($inbound['enabled'] ?? false) ? '🚫 ' : Words::tick(in_array($id, $ticked, true));
            $address = implode(':', array_filter([is_string($inbound['protocol'] ?? null) ? $inbound['protocol'] : null, is_int($inbound['port'] ?? null) ? (string) $inbound['port'] : null]));
            $buttons[] = Button::to($mark . self::inboundName($inbound) . ($address !== '' ? " \u{2068}{$address}\u{2069}" : ''), self::ID, 't', $id);
        }
        if ($buttons === []) {
            $view->line('این سرور هنوز اینباندی ندارد؛ ' . ($admin->seat->isOwner() ? 'از صفحه سرور به‌روزرسانی کنید.' : 'از ' . self::SETS_UP . ' بخواهید آن را به‌روزرسانی کند.'));
        }
        $view->paged(1, $buttons, (int) ($pick['page'] ?? 1), static fn(int $page): array => [self::ID, 'ip', [$page]]);
        if ($buttons !== []) {
            $view->row(Button::to('➕ افزودن به پلن (' . Persian::number(count($ticked)) . ')', self::ID, 'ok')->success());
        }

        return $view->back(self::ID, 'pick', (int) $server['id']);
    }

    /**
     * A package server's packages to pick the plan's one from (`pk`): each for sale a button with its terms — picking it
     * sets the plan's traffic, term and devices to its own —; one not for sale, or no longer sold by its panel, said
     * without one.
     *
     * @param array<string, mixed> $server
     */
    private function packages(Admin $admin, array $server, View $view, int $page): View
    {
        $view->line('یکی از پکیج‌های این سرور را انتخاب کنید؛ حجم، مدت و تعداد کاربر پلن همان پکیج می‌شود و تمدید سرویس همان پکیج را دوباره از پنل می‌خرد.');
        $buttons = [];
        foreach ((array) ($server['inbounds'] ?? []) as $inbound) {
            if (!is_array($inbound) || !is_array($inbound['package'] ?? null)) {
                continue;
            }
            $name = self::inboundName($inbound);
            if (!self::sellable($inbound)) {
                $view->line('⏸ ' . Fmt::e($name) . ' · ' . Fmt::e(self::packageWords($inbound)) . ' — ' . match (true) {
                    !(bool) ($inbound['enabled'] ?? false) => 'دیگر روی پنل فروخته نمی‌شود.',
                    $admin->seat->isOwner() => 'در صفحه سرور برای فروش علامت نخورده است.',
                    default => self::SETS_UP . ' آن را برای فروش نگذاشته است.',
                });

                continue;
            }
            $buttons[] = Button::to('📦 ' . $name . ' · ' . self::packageWords($inbound), self::ID, 'pk', (int) ($inbound['id'] ?? 0));
        }
        if ($buttons === []) {
            $view->line('⚠️ فعلا پکیجی از این سرور برای فروش نیست؛ ' . ($admin->seat->isOwner() ? 'در صفحه سرور پکیج‌ها را برای فروش علامت بزنید.' : 'از ' . self::SETS_UP . ' بخواهید پکیج‌هایش را برای فروش علامت بزند.'));
        }
        $id = (int) $server['id'];

        return $view->paged(1, $buttons, $page, static fn(int $at): array => [self::ID, 'pick', [$id, $at]])->back(self::ID, 'add');
    }

    /**
     * `pk`: package `$id` the plan is sold by on its server — on sale —, its terms the plan's from now: its traffic in GB
     * to two decimals, as a plan keeps it (500 MB: 0.49 GB; unlimited refused in an agent's shop, which sells none), its
     * days in hours, its devices; said, and the refusals of those fields gone with them. The server's entry is that
     * package alone.
     *
     * @param list<array<string, mixed>> $servers
     * @param list<array{server_id: int, all_inbounds: bool, inbound_ids: list<int>}> $entries
     */
    private function package(Admin $admin, array $servers, array $entries, int $id): View
    {
        if (PlanDraft::usage(PlanEditScreen::draft($admin) ?? [])) {
            // An older button: a usage plan is sold on no package.
            $admin->alert(PlanService::USAGE_NO_PACKAGES);

            return $this->show($admin, []);
        }
        foreach ($servers as $server) {
            foreach (self::sellsPackages($server) ? (array) ($server['inbounds'] ?? []) : [] as $inbound) {
                if (!is_array($inbound) || (int) ($inbound['id'] ?? 0) !== $id || !is_array($inbound['package'] ?? null)) {
                    continue;
                }
                $name = self::inboundName($inbound);
                $bytes = (int) ($inbound['package']['total_bytes'] ?? 0);
                $gb = round($bytes / Traffic::GIGABYTE, 2);
                $refusal = match (true) {
                    !self::sellable($inbound) => 'پکیج «' . $name . '» الان برای فروش نیست.',
                    $bytes === 0 && !$admin->seat->shop()->isMain() => 'پکیج «' . $name . '» حجم نامحدود دارد و فروشگاه نمایندگی پلن حجم نامحدود نمی‌فروشد.',
                    default => null,
                };
                if ($refusal !== null) {
                    $admin->alert($refusal);

                    return $this->mode($admin, $server);
                }
                $serverId = (int) $server['id'];
                PlanEditScreen::put($admin, [
                    'servers' => [...array_values(array_filter($entries, static fn(array $entry): bool => $entry['server_id'] !== $serverId)), ['server_id' => $serverId, 'all_inbounds' => false, 'inbound_ids' => [$id]]],
                    'traffic_gb' => rtrim(rtrim(number_format($gb, 2, '.', ''), '0'), '.'),
                    'duration_hours' => (int) ($inbound['package']['days'] ?? 0) * Package::HOURS_A_DAY,
                    'ip_limit' => (int) ($inbound['package']['ip_limit'] ?? 0),
                ], 'servers');
                foreach (['traffic_gb', 'duration_hours', 'ip_limit'] as $field) {
                    PlanEditScreen::put($admin, [], $field);
                }
                $admin->notice('✅ پکیج «' . $name . '» انتخاب شد؛ حجم، مدت و تعداد کاربر پلن همان پکیج شد: ' . self::packageWords($inbound));

                return $this->show($admin, []);
            }
        }

        return $this->show($admin, []);
    }

    /**
     * A package server's entry as lines: the server and its one package with its terms, and what keeps it from selling
     * — the server's reason, a package gone from its panel or not on sale, terms other than the plan's (the API's own
     * words, as the save refuses them) —; or that no one package is picked.
     *
     * @param array<string, mixed> $draft
     * @param array<string, mixed> $server
     * @param list<int> $ids
     * @return list<string>
     */
    private static function packageLines(array $draft, array $server, array $ids): array
    {
        $name = (string) $server['name'];
        $package = null;
        foreach ((array) ($server['inbounds'] ?? []) as $inbound) {
            if (is_array($inbound) && is_array($inbound['package'] ?? null) && $ids === [(int) ($inbound['id'] ?? 0)]) {
                $package = $inbound;
            }
        }
        if ($package === null) {
            return ['• ' . Fmt::e(Fmt::name($name)), '⚠️ ' . Fmt::e(ServerSelector::PACKAGE_ONE)];
        }
        $title = self::inboundName($package);
        $problem = match (true) {
            is_string($server['unsellable_reason'] ?? null) => $server['unsellable_reason'] . ' تا درست نشود، مشتری این سرور را نمی‌بیند.',
            !(bool) ($package['enabled'] ?? false) => sprintf(ServerSelector::PACKAGE_GONE, $title, $name),
            !(bool) ($package['is_selectable'] ?? false) => sprintf(ServerSelector::PACKAGE_UNSELECTED, $title, $name),
            !self::sameTerms($draft, $package) => sprintf(ServerSelector::PACKAGE_MISMATCH, $title, $name),
            default => null,
        };

        return ['• ' . Fmt::e(Fmt::name($name)) . ' · پکیج «' . Fmt::e($title) . '» · ' . Fmt::e(self::packageWords($package)), ...$problem === null ? [] : ['⚠️ ' . Fmt::e($problem)]];
    }

    /**
     * Whether the draft's traffic, term and devices are the package's, as the API compares them (ServerSelector::
     * matches()): the traffic in hundredths of a GB, as a plan keeps it.
     *
     * @param array<string, mixed> $draft
     * @param array<string, mixed> $package
     */
    private static function sameTerms(array $draft, array $package): bool
    {
        $terms = Json::part($package, 'package');
        $gb = is_numeric($draft['traffic_gb'] ?? null) ? round((float) $draft['traffic_gb'], 2) : null;

        return $gb !== null
            && $gb === round((int) ($terms['total_bytes'] ?? -1) / Traffic::GIGABYTE, 2)
            && (int) ($draft['duration_hours'] ?? 0) === (int) ($terms['days'] ?? 0) * Package::HOURS_A_DAY
            && (int) ($draft['ip_limit'] ?? -1) === (int) ($terms['ip_limit'] ?? 0);
    }

    /**
     * A package's terms in words: «۳۰ گیگابایت · ۳۰ روز · ۲ کاربر».
     *
     * @param array<string, mixed> $inbound
     */
    private static function packageWords(array $inbound): string
    {
        $terms = Json::part($inbound, 'package');
        $devices = (int) ($terms['ip_limit'] ?? 0);

        return implode(' · ', [Messages::traffic((int) ($terms['total_bytes'] ?? 0)), Persian::number((int) ($terms['days'] ?? 0)) . ' روز', $devices > 0 ? Messages::devices($devices) : 'کاربر نامحدود']);
    }

    /**
     * Why the plan as `$draft` has it is not sold on the server, in the API's words: a usage plan («پرداخت به ازای مصرف»)
     * on one that sells packages, or whose panel does not switch a client off and on (`switches`, where the form's choices
     * say it); a plan by the term with a traffic limit on one whose panel holds no client to it (`no_quota`); null for one
     * it may be.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $draft
     */
    private static function unfit(array $server, array $draft): ?string
    {
        return match (true) {
            !PlanDraft::usage($draft) => Json::on($server, 'no_quota') && is_numeric($draft['traffic_gb'] ?? null) && round((float) $draft['traffic_gb'], 2) > 0 ? ServerSelector::NO_QUOTA : null,
            self::sellsPackages($server) => PlanService::USAGE_NO_PACKAGES,
            ($server['switches'] ?? true) === false => ServerSelector::USAGE_NO_SWITCH,
            default => null,
        };
    }

    /**
     * A server whose panel sells fixed packages (`sells_packages`): an entry on it is exactly one of them.
     *
     * @param array<string, mixed> $server
     */
    private static function sellsPackages(array $server): bool
    {
        return ($server['sells_packages'] ?? false) === true;
    }

    /**
     * @param array<string, mixed> $draft
     * @return list<array{server_id: int, all_inbounds: bool, inbound_ids: list<int>}>
     */
    private static function entries(array $draft): array
    {
        $entries = [];
        foreach (Json::part($draft, 'servers') as $entry) {
            if (is_array($entry)) {
                $entries[] = [
                    'server_id' => (int) ($entry['server_id'] ?? 0),
                    'all_inbounds' => (bool) ($entry['all_inbounds'] ?? false),
                    'inbound_ids' => array_values(array_map(intval(...), Json::part($entry, 'inbound_ids'))),
                ];
            }
        }

        return $entries;
    }

    /**
     * A server of the plan by its name, set apart for a Persian line and cut to `$most` (Fmt::name()); one the
     * form's choices lack by its number.
     *
     * @param list<array<string, mixed>> $servers
     */
    private static function name(int $id, array $servers, int $most = PHP_INT_MAX): string
    {
        $server = CatalogFmt::find($servers, $id);

        return $server !== null ? Fmt::name((string) $server['name'], $most) : 'سرور ' . Persian::digits((string) $id);
    }

    /**
     * An inbound sold whole-server: enabled on the panel and marked for sale on the server's page.
     *
     * @param array<string, mixed> $inbound
     */
    private static function sellable(array $inbound): bool
    {
        return (bool) ($inbound['enabled'] ?? false) && (bool) ($inbound['is_selectable'] ?? false);
    }

    /**
     * A server whose panel has no inbounds (`sold_whole`, Hiddify's): a sale gets everything it serves, so an entry on it
     * is always the whole server.
     *
     * @param array<string, mixed> $server
     */
    private static function soldWhole(array $server): bool
    {
        return ($server['sold_whole'] ?? false) === true;
    }

    /**
     * How many of the server's inbounds are sold whole-server now (sellable()).
     *
     * @param array<string, mixed> $server
     */
    private static function sellableCount(array $server): int
    {
        return count(array_filter((array) ($server['inbounds'] ?? []), static fn(mixed $inbound): bool => is_array($inbound) && self::sellable($inbound)));
    }

    /**
     * An inbound as the admin knows it: its remark, else its protocol.
     *
     * @param array<string, mixed> $inbound
     */
    private static function inboundName(array $inbound): string
    {
        foreach (['remark', 'protocol'] as $key) {
            if (is_string($inbound[$key] ?? null) && $inbound[$key] !== '') {
                return $inbound[$key];
            }
        }

        return '#' . (int) ($inbound['id'] ?? 0);
    }
}
