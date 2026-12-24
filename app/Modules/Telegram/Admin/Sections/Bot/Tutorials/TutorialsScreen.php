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
 * asked first with what it adds, the shop's own left as it is. In an agent's shop — its own bot, or the owner working
 * it from the main bot — (fromMain(), the panel's `from_main`), «📥 کپی از فروشگاه اصلی» too, asked first the same way:
 * the main shop's switched-on devices and guides the shop lacks by name, with their links and files within its quota
 * (POST /tutorials/copy-main), then what it added and left out, over the devices drawn anew — its yes tapped twice runs
 * once (`copied` in the chat's state until it is asked anew). The panel's GET /tutorials answers all of it at once.
 *
 * Actions: `df` (asks), `dfd`, `cm` (asks), `cmd`.
 */
final class TutorialsScreen extends BaseScreen
{
    public const ID = 'tu';

    /** «بازگرداندن پیش‌فرض‌ها»'s button. */
    public const DEFAULTS = '↩️ بازگرداندن پیش‌فرض‌ها';

    /** «کپی از فروشگاه اصلی»'s button. */
    public const FROM_MAIN = '📥 کپی از فروشگاه اصلی';

    /** What both leave as it is, said before each. */
    private const KEPT = 'چیزی پاک یا عوض نمی‌شود: دستگاه و آموزشی که با همان نام دارید همان‌طور که هست می‌ماند.';

    public function show(Admin $admin, array $args): View
    {
        $tree = TutorialsFmt::tree($admin);
        $platforms = TutorialsFmt::platforms($tree);
        $on = array_filter($platforms, static fn(array $platform): bool => Json::on($platform, 'is_active'));
        $view = View::make(TutorialsFmt::TITLE, ...BotScreens::PATH)
            ->total(count($platforms), 'دستگاه', $platforms === [] ? '' : Fmt::number(count($on)) . ' فعال');
        $usage = TutorialsFmt::usage($tree);
        if ($usage !== null) {
            $view->line($usage);
        }
        if ($platforms === []) {
            $view->line()->line('<b>هنوز دستگاهی تعریف نشده است</b>')
                ->line('بدون دستگاه، مشتری در «📚 آموزش» فقط متن آموزش را می‌بیند. دستگاه‌ها و برنامه‌های پیش‌فرض را با «' . Fmt::e(self::DEFAULTS) . '» بگذارید، ' . (self::fromMain($admin) ? 'آموزش‌های فروشگاه اصلی را با «' . Fmt::e(self::FROM_MAIN) . '» بیاورید، ' : '') . 'یا خودتان بسازید.');
        }
        foreach ($platforms as $platform) {
            $view->row(TutorialsFmt::platformButton($platform));
        }
        $view->row(Button::to(Words::add('دستگاه'), PlatformScreen::ID, 'new')->success())
            ->row(Button::to(self::DEFAULTS, self::ID, 'df'))
            ->row(self::fromMain($admin) ? Button::to(self::FROM_MAIN, self::ID, 'cm') : null);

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
                    Fmt::e('از دستگاه‌های پیش‌فرض (' . implode('، ', $names) . ') و برنامه‌هایشان، هر چه این فروشگاه با همان نام ندارد اضافه و روشن می‌شود.') . "\n"
                        . self::KEPT,
                    danger: false,
                );
            case 'dfd':
                $added = Json::part($admin->api->post('/tutorials/defaults'), 'added');
                $platforms = (int) ($added['platforms'] ?? 0);
                $guides = (int) ($added['guides'] ?? 0);
                $admin->notice($platforms + $guides === 0
                    ? '✅ همه پیش‌فرض‌ها از قبل هستند؛ چیزی اضافه نشد'
                    : '✅ ' . Fmt::number($platforms) . ' دستگاه و ' . Fmt::number($guides) . ' آموزش اضافه شد');
                break;
            case 'cm':
                if (!self::fromMain($admin)) {
                    break;
                }
                // Asked anew: its yes runs again (`copied` kept the last run's words for a double tap).
                $admin->remember(self::ID, ['copied' => null]);

                return $admin->confirm(
                    'آموزش‌های فروشگاه اصلی اضافه شوند؟',
                    Button::to(Words::yes('اضافه شوند', '📥'), self::ID, 'cmd'),
                    Button::to(Words::CANCEL, self::ID),
                    'از دستگاه‌ها و آموزش‌های روشن فروشگاه اصلی، هر چه این فروشگاه با همان نام ندارد، با لینک‌ها و رسانه‌هایش اضافه و روشن می‌شود.' . "\n"
                        . 'فایل‌ها تا جایی کپی می‌شوند که در ' . Fmt::bytes(Limits::AGENT_QUOTA) . ' فضای فایل‌های این فروشگاه جا شوند؛ فایلی که فقط در ربات اصلی هست کپی نمی‌شود، چون هر فایل در تلگرام مال رباتی است که آن را گرفته است.' . "\n"
                        . self::KEPT,
                    danger: false,
                );
            case 'cmd':
                if (!self::fromMain($admin)) {
                    break;
                }
                // Kept from a run since it was asked: its yes tapped again (a double tap) — what it did, not done again.
                $words = $admin->state(self::ID)['copied'] ?? null;
                if (!is_string($words)) {
                    $copied = $admin->api->post('/tutorials/copy-main');
                    $words = self::copiedWords(Json::part($copied, 'added'), Json::part($copied, 'left_out'));
                    $admin->remember(self::ID, ['copied' => $words]);
                }
                // Over the devices too: the words stay to read once the tap's answer is gone.
                $admin->notice($words);

                return $this->show($admin, [])->notices([$words]);
        }

        return $this->show($admin, []);
    }

    /**
     * Whether the shop worked is an agent's — the agent's seat in its own bot, or the owner's working it from the main
     * bot —: where «کپی از فروشگاه اصلی» is offered, as the panel offers it (Tutorials::overview()'s `from_main`).
     */
    private static function fromMain(Admin $admin): bool
    {
        return !$admin->seat->shop()->isMain();
    }

    /**
     * What «کپی از فروشگاه اصلی» did, in a line: the devices, guides and media added, and the files left out — the main
     * bot's alone, or past the shop's quota —; «چیزی اضافه نشد» when it added nothing.
     *
     * @param array<string, mixed> $added
     * @param array<string, mixed> $leftOut
     */
    private static function copiedWords(array $added, array $leftOut): string
    {
        $count = static fn(array $part, string $key): string => Fmt::number((int) ($part[$key] ?? 0));
        if ((int) ($added['platforms'] ?? 0) + (int) ($added['guides'] ?? 0) === 0) {
            return '✅ چیزی اضافه نشد: این فروشگاه آموزش‌های روشن فروشگاه اصلی را با همان نام‌ها دارد، یا جایی برای بیشتر ندارد';
        }
        $words = '✅ ' . $count($added, 'platforms') . ' دستگاه، ' . $count($added, 'guides') . ' آموزش و ' . $count($added, 'media') . ' رسانه اضافه شد';
        if ((int) ($leftOut['bot_only'] ?? 0) > 0) {
            $words .= '؛ ' . $count($leftOut, 'bot_only') . ' فایل که فقط در ربات اصلی بود کپی نشد';
        }
        if ((int) ($leftOut['no_room'] ?? 0) > 0) {
            $words .= '؛ ' . $count($leftOut, 'no_room') . ' فایل در فضای فایل‌های این فروشگاه جا نشد';
        }

        return $words;
    }
}
