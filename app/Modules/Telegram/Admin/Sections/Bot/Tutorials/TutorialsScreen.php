<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Tutorials;

use App\Modules\Telegram\Admin\Sections\Bot\BotScreens;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Tutorials\Support\Defaults;
use App\Modules\Tutorials\Support\Limits;

/**
 * «📚 آموزش‌ها» (the panels' page of it): the devices customers pick under «📚 آموزش», in their order — each a button that
 * is its row (its chip, ⚠️ for one switched on that customers do not see; its name; how many guides) to its page
 * (PlatformScreen) —, what an agent's shop's files take of its quota, «➕ افزودن دستگاه» and «↩️ بازگرداندن پیش‌فرض‌ها»,
 * asked first with what it adds, the shop's own left as it is. The panel's GET /tutorials answers all of it at once.
 *
 * Actions: `df` (asks), `dfd`.
 */
final class TutorialsScreen extends BaseScreen
{
    public const ID = 'tu';

    /** «بازگرداندن پیش‌فرض‌ها»'s button. */
    public const DEFAULTS = '↩️ بازگرداندن پیش‌فرض‌ها';

    public function show(Admin $admin, array $args): View
    {
        $tree = TutorialsFmt::tree($admin);
        $platforms = TutorialsFmt::platforms($tree);
        $on = array_filter($platforms, static fn(array $platform): bool => Json::on($platform, 'is_active'));
        $view = View::make(TutorialsFmt::TITLE, ...BotScreens::PATH)
            ->total(count($platforms), 'دستگاه', $platforms === [] ? '' : Fmt::plain(Fmt::number(count($on))) . ' فعال');
        $usage = TutorialsFmt::usage($tree);
        if ($usage !== null) {
            $view->line($usage);
        }
        if ($platforms === []) {
            $view->line()->line('<b>هنوز دستگاهی تعریف نشده است</b>')
                ->line('بدون دستگاه، مشتری در «📚 آموزش» فقط متن آموزش را می‌بیند. دستگاه‌ها و برنامه‌های پیش‌فرض را با «' . Fmt::e(self::DEFAULTS) . '» بگذارید، یا خودتان بسازید.');
        }
        foreach ($platforms as $platform) {
            $view->row(TutorialsFmt::platformButton($platform));
        }
        $view->row(Button::to(Words::add('دستگاه'), PlatformScreen::ID, 'new')->success())
            ->row(Button::to(self::DEFAULTS, self::ID, 'df'));

        return $view->help('دستگاه‌ها همان دکمه‌هایی هستند که مشتری زیر «📚 آموزش» می‌بیند؛ هر کدام آموزش برنامه‌هایش را دارد و هر آموزش متن مراحل، لینک‌های نصب، آدرس «اتصال سریع» مینی‌اپ و عکس، ویدیو و فایل. ترتیب همین لیست ترتیب نمایش است و هر دستگاه در صفحه خودش با 🔼 و 🔽 جابه‌جا می‌شود. ⚠️ یعنی دستگاه روشن است ولی آموزش فعالی ندارد و مشتری آن را نمی‌بیند. هر فروشگاه حداکثر ' . Fmt::number(Limits::PLATFORMS) . ' دستگاه دارد.')
            ->back(BotScreens::MENU)
            ->refresh(self::ID);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        switch ($action) {
            case 'df':
                $names = array_map(static fn(array $platform): string => Fmt::bare($platform['name']), Defaults::platforms());

                return $admin->confirm(
                    'پیش‌فرض‌ها برگردند؟',
                    Button::to(Words::yes('اضافه شوند', '↩️'), self::ID, 'dfd'),
                    Button::to(Words::CANCEL, self::ID),
                    Fmt::e('دستگاه‌های پیش‌فرض (' . implode('، ', $names) . ') و برنامه‌های هر کدام، هر کدام که این فروشگاه با همان نام ندارد، روشن اضافه می‌شوند.') . "\n"
                        . Fmt::e('چیزی پاک یا عوض نمی‌شود: دستگاه و آموزشی که با همان نام دارید همان‌طور که هست می‌ماند.'),
                    danger: false,
                );
            case 'dfd':
                $added = Json::part($admin->api->post('/tutorials/defaults'), 'added');
                $platforms = (int) ($added['platforms'] ?? 0);
                $guides = (int) ($added['guides'] ?? 0);
                $admin->notice($platforms + $guides === 0
                    ? '✅ همه پیش‌فرض‌ها از قبل هستند؛ چیزی اضافه نشد'
                    : '✅ ' . Fmt::plain(Fmt::number($platforms)) . ' دستگاه و ' . Fmt::plain(Fmt::number($guides)) . ' آموزش اضافه شد');
                break;
        }

        return $this->show($admin, []);
    }
}
