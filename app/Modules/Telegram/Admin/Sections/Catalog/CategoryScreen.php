<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Catalog;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\NameEmoji;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Persian;

/**
 * One plan category (from the panel's list — it has no route for one): its name, plans and whether customers see it,
 * its plans in the plans list, and what the panel's form and row menu do — a new name (a
 * premium emoji at its start is kept as the name's), the name's premium emoji, the «فعال» switch (on or off as its
 * button says), a place up or down, and «🗑 حذف دسته», asked first with what becomes of its plans. «➕ افزودن دسته» asks
 * the name and adds it switched on. Each change starts from the category as the panel lists it now.
 *
 * Actions: `new` (asks), `name` (id: asks), `emo` (id: asks), `emx` (id), `tog` (id, 1|0: the switch set), `up` / `down`
 * (id, its place from 1 as drawn: moved only from there), `plans` (id), `del` (id: asks), `gone` (id).
 */
final class CategoryScreen extends BaseScreen
{
    public const ID = 'ctv';

    /** What the name's question says (the panel's hint). */
    private const NAME_HINT = 'همان‌طور که مشتری هنگام انتخاب دسته می‌بیند؛ مثلا «ماهانه» یا «اقتصادی». نامی که با ایموجی پرمیوم شروع شود، در ربات پرمیوم دیده می‌شود.';

    public function show(Admin $admin, array $args): View
    {
        $categories = CategoriesScreen::categories($admin);
        $category = CatalogFmt::find($categories, self::id($args));
        if ($category === null) {
            if (self::id($args) > 0) {
                $admin->notice('این دسته دیگر نیست.');
            }

            return $admin->open(CategoriesScreen::ID);
        }

        return $this->view($admin, $category, $categories);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        if ($action === 'new') {
            return $admin->ask((new Prompt('نام دسته', self::ID, 'new', [], Fmt::e(self::NAME_HINT), Button::to(Words::CANCEL, CategoriesScreen::ID)))->example('ماهانه'));
        }
        $categories = CategoriesScreen::categories($admin);
        $category = CatalogFmt::find($categories, $id);
        if ($category === null) {
            return $this->show($admin, [(string) $id]);
        }
        switch ($action) {
            case 'name':
                return $admin->ask((new Prompt('نام دسته', self::ID, 'name', [$id], Fmt::e(self::NAME_HINT), Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id)))->current((string) $category['name'])->example('ماهانه'));
            case 'emo':
                return $admin->ask(NameEmoji::prompt('نام', self::ID, $id, is_string($category['emoji_id'] ?? null)));
            case 'emx':
                $this->save($admin, $category, ['emoji_id' => null]);
                $admin->notice('✅ ایموجی پرمیوم برداشته شد');
                break;
            case 'tog':
                if (!in_array($args[1] ?? null, ['1', '0'], true)) {
                    break;
                }
                $on = $args[1] === '1';
                $admin->api->patch("/plans/categories/{$id}", ['is_active' => $on]);
                $admin->notice($on ? '✅ فعال شد' : Words::INACTIVE . ' شد');
                break;
            case 'up':
            case 'down':
                // Only from the place its button was drawn at: a second tap (a double tap, an older window) moves nothing
                // again, the category shown where it now is.
                $ids = self::stillAt($args, 1, CatalogFmt::placeOf($categories, $id)) ? CatalogFmt::moved($categories, $id, $action) : null;
                if ($ids !== null) {
                    $admin->api->post('/plans/categories/reorder', ['ids' => $ids]);
                    $admin->notice(self::movedWords($action));
                }
                break;
            case 'plans':
                $admin->remember(PlansScreen::ID, ['cat' => (string) $id, 'q' => '', 'page' => 1]);

                return $admin->open(PlansScreen::ID);
            case 'del':
                $plans = (int) (($category['counts'] ?? [])['plans'] ?? 0);

                return $admin->confirm(
                    'این دسته حذف شود؟',
                    Button::to(Words::yes('حذف شود', CatalogFmt::emoji(Words::DELETE)), self::ID, 'gone', $id),
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id),
                    Fmt::e('«' . $category['name'] . '» حذف می‌شود.') . "\n" . Fmt::e(match (true) {
                        $plans === 0 => 'این دسته پلنی ندارد.',
                        $plans === 1 => 'پلن این دسته حذف نمی‌شود؛ بدون دسته می‌ماند و زیر «سایر پلن‌ها» فروخته می‌شود.',
                        default => Persian::number($plans) . ' پلن این دسته حذف نمی‌شوند؛ بدون دسته می‌مانند و زیر «سایر پلن‌ها» فروخته می‌شوند.',
                    }),
                    danger: true,
                );
            case 'gone':
                $admin->api->delete("/plans/categories/{$id}");
                $admin->notice('🗑 دسته حذف شد');

                return $admin->open(CategoriesScreen::ID);
        }

        return $this->show($admin, [(string) $id]);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $id = self::id($args);
        if ($action === 'new') {
            $name = $answer->text();
            $category = (array) ($admin->api->post('/plans/categories', ['name' => $name, 'emoji_id' => NameEmoji::of($answer, $name), 'is_active' => true])['category'] ?? []);
            $admin->notice('✅ دسته اضافه شد');

            return $this->show($admin, [(string) ($category['id'] ?? 0)]);
        }
        $category = CatalogFmt::find(CategoriesScreen::categories($admin), $id);
        if ($category === null) {
            return $this->show($admin, [(string) $id]);
        }
        if ($action === 'name') {
            $this->save($admin, $category, ['name' => $answer->text()] + NameEmoji::change($answer));
            $admin->notice('✅ دسته ذخیره شد');
        } elseif ($action === 'emo') {
            [$name, $emoji] = NameEmoji::read($answer, (string) $category['name']);
            $this->save($admin, $category, ['name' => $name, 'emoji_id' => $emoji]);
            $admin->notice('✅ ایموجی پرمیوم گذاشته شد');
        }

        return $this->show($admin, [(string) $id]);
    }

    /**
     * Save `$changes` to the category through the panel's PUT, which takes its name each time (the rest left out stays as
     * it is); refused when anyone saved it since `$category` was read (OpenedRow), so the name sent back undoes no one's.
     *
     * @param array<string, mixed> $category
     * @param array<string, mixed> $changes
     * @throws ApiRefusal
     */
    private function save(Admin $admin, array $category, array $changes): void
    {
        $admin->api->put('/plans/categories/' . (int) $category['id'], $changes + ['name' => (string) $category['name'], 'updated_at' => $category['updated_at'] ?? null]);
    }

    /**
     * @param array<string, mixed> $category
     * @param list<array<string, mixed>> $categories
     */
    private function view(Admin $admin, array $category, array $categories): View
    {
        $id = (int) $category['id'];
        $place = CatalogFmt::placeOf($categories, $id);
        $active = (bool) ($category['is_active'] ?? false);
        $premium = is_string($category['emoji_id'] ?? null);
        $view = View::make(Icons::CATEGORIES . ' ' . Fmt::name((string) $category['name']), ...CatalogFmt::under(Fmt::bare(CategoriesScreen::TITLE)))
            ->card([
                'وضعیت' => Fmt::active($active),
                'پلن‌ها' => Fmt::number((int) (($category['counts'] ?? [])['plans'] ?? 0)) . ' پلن',
                'ایموجی پرمیوم نام' => NameEmoji::has($premium),
                'جایگاه' => $place === null ? null : CatalogFmt::place($place, count($categories)),
            ]);
        if (!$active) {
            $view->note('دسته غیرفعال از لیست خرید کنار می‌رود؛ پلن‌هایش زیر «سایر پلن‌ها» می‌مانند.');
        }
        $view->row(Button::to(Words::edit('نام دسته'), self::ID, 'name', $id)->primary(), $active ? Button::to(Words::DEACTIVATE, self::ID, 'tog', $id, 0)->danger() : Button::to(Words::ACTIVATE, self::ID, 'tog', $id, 1)->success());
        $view->row(Button::to(Icons::PLANS . ' پلن‌های این دسته', self::ID, 'plans', $id));
        $view->row(
            Button::to(Words::edit('ایموجی پرمیوم'), self::ID, 'emo', $id),
            $premium ? Button::to('🚫 برداشتن ایموجی پرمیوم', self::ID, 'emx', $id) : null,
        )
            ->row(...self::movers($place, count($categories), self::ID, $id))
            ->row(Button::to(Words::DELETE . ' دسته', self::ID, 'del', $id)->danger());

        return $view->back(CategoriesScreen::ID);
    }
}
