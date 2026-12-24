<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Panel\Schedule;

use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Sections\Panel\Access;
use App\Modules\Telegram\Admin\Sections\Panel\Config\AdvancedScreen;
use App\Modules\Telegram\Admin\Sections\Panel\PanelSettingsScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * «زمان‌بندی کارها» (the owner's, in the main shop): every scheduled task in the order a run takes them — how often it
 * runs and from what time, each opening its own screen with the times it decides by (ScheduleTaskScreen) —, when Cron
 * last ran (a warning while it never did), and every default put back at once, asked first. The schedule is saved whole
 * (PUT /schedule), every task's start with it, as the panel's one form is.
 *
 * Actions: `reset` (asks), `defaults` (every field back to its default).
 */
final class ScheduleScreen extends BaseScreen
{
    public const ID = 'ppj';

    public const TITLE = '⏱ زمان‌بندی کارها';

    public function allows(AdminSeat $seat): bool
    {
        return Access::main($seat);
    }

    public function show(Admin $admin, array $args): View
    {
        $schedule = self::read($admin);
        $tasks = self::tasks($schedule);
        $ran = is_string($schedule['last_run_at'] ?? null) ? $schedule['last_run_at'] : null;
        $view = View::make(self::TITLE, ...PanelSettingsScreen::under());
        if ($ran === null) {
            $view->line("⚠️ \u{2068}Cron\u{2069} هنوز اجرا نشده است؛ تا راه نیفتد، هیچ‌کدام از این کارها انجام نمی‌شود.");
        }
        $changed = count(array_filter($tasks, static fn(array $task): bool => !self::atDefault($task)));
        $view->card([
            "آخرین اجرای \u{2068}Cron\u{2069}" => $ran !== null ? Fmt::date($ran, true) : 'هنوز اجرا نشده',
            'کارها' => Fmt::number(count($tasks)) . ($changed > 0 ? ' · ' . Fmt::number($changed) . ' تغییرکرده ✏️' : ' · همه با پیش‌فرض'),
        ]);

        $buttons = [];
        foreach ($tasks as $index => $task) {
            $interval = self::fields($task)[0] ?? null;
            $minutes = (int) ($interval['value'] ?? 0);
            // From its start, unless it runs every minute: its start makes no difference then.
            $every = $interval === null ? '' : ' · هر ' . Fmt::number($minutes) . ' ' . (string) ($interval['unit'] ?? '') . ($minutes === 1 ? '' : ' از ' . Fmt::digits(self::start($task)['value']));
            $buttons[] = Button::to((Json::on($task, 'each_shop') ? '🏪 ' : '⚙️ ') . (string) ($task['title'] ?? '') . $every . (self::atDefault($task) ? '' : ' ✏️'), ScheduleTaskScreen::ID, 'show', $index);
        }

        return $view->grid(1, ...$buttons)
            ->row($ran === null ? Button::to(Icons::ADVANCED . " راه‌اندازی \u{2068}Cron\u{2069}", AdvancedScreen::ID)->primary() : null)
            ->row($changed > 0 ? Button::to('↩️ بازگشت به همه پیش‌فرض‌ها', self::ID, 'reset')->danger() : null)
            ->help('هر کار زمان‌بندی‌شده هر چند وقت یک بار اجرا شود، از چه ساعتی («ساعت شروع»: اجراها از این ساعت شمرده می‌شوند)، و زمان‌هایی که بر اساسشان تصمیم می‌گیرد. برای همه فروشگاه‌ها یکی است و در دیتابیس ذخیره می‌شود.'
                . "\n\nکارها به ترتیبی آمده‌اند که اجرا می‌شوند: \u{2068}Cron\u{2069} هر دقیقه اجرا می‌شود و هر کاری را که موعدش رسیده، به همین ترتیب انجام می‌دهد. کاری که نشان «🏪» دارد، در فروشگاه اصلی و فروشگاه هر نماینده یکی پس از دیگری اجرا می‌شود؛ بقیه («⚙️») یک بار برای همه. «✏️» یعنی زمانی از آن کار با پیش‌فرض فرق دارد.")
            ->back(PanelSettingsScreen::ID);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        switch ($action) {
            case 'reset':
                return $admin->confirm(
                    'همه زمان‌ها به پیش‌فرض برگردند؟',
                    Button::to(Words::yes('همه پیش‌فرض شوند'), self::ID, 'defaults')->about(self::kept(self::tasks(self::read($admin)))),
                    Button::to(Words::CANCEL, self::ID),
                    'هر فاصله، ساعت و مهلتی که برای کارها عوض کرده‌اید، به پیش‌فرض خودش برمی‌گردد.',
                    danger: true,
                );
            case 'defaults':
                // Timings saved since are not those asked to be put aside: they would not come back.
                $tasks = self::tasks(self::read($admin));
                if (!$admin->stillAbout($args, self::kept($tasks))) {
                    break;
                }
                $admin->api->put('/schedule', self::body($tasks, 'default'));
                $admin->notice('✅ زمان‌بندی ذخیره شد.');
                break;
        }

        return $this->show($admin, []);
    }

    /**
     * GET /schedule's `schedule`.
     *
     * @return array<string, mixed>
     */
    public static function read(Admin $admin): array
    {
        return Json::part($admin->api->get('/schedule'), 'schedule');
    }

    /**
     * The tasks, in the order a run takes them.
     *
     * @param array<string, mixed> $schedule
     * @return list<array<string, mixed>>
     */
    public static function tasks(array $schedule): array
    {
        return Json::rows($schedule, 'tasks');
    }

    /**
     * A task's fields, its interval first.
     *
     * @param array<string, mixed> $task
     * @return list<array<string, mixed>>
     */
    public static function fields(array $task): array
    {
        return Json::rows($task, 'fields');
    }

    /**
     * A task's start: its field's name, its words and "HH:MM" now and by default.
     *
     * @param array<string, mixed> $task
     * @return array{name: string, label: string, hint: string, value: string, default: string}
     */
    public static function start(array $task): array
    {
        $start = Json::part($task, 'start');

        return [
            'name' => (string) ($start['name'] ?? ''),
            'label' => (string) ($start['label'] ?? 'ساعت شروع'),
            'hint' => (string) ($start['hint'] ?? ''),
            'value' => (string) ($start['value'] ?? '00:00'),
            'default' => (string) ($start['default'] ?? '00:00'),
        ];
    }

    /**
     * Every field and start of every task, by its name — as it stands, or its default —: what PUT /schedule takes whole.
     *
     * @param list<array<string, mixed>> $tasks
     * @param 'value'|'default' $of
     * @return array<string, int|string>
     */
    public static function body(array $tasks, string $of = 'value'): array
    {
        $body = [];
        foreach ($tasks as $task) {
            foreach (self::fields($task) as $field) {
                $body[(string) ($field['name'] ?? '')] = (int) ($field[$of] ?? 0);
            }
            $start = self::start($task);
            $body[$start['name']] = $start[$of];
        }

        return $body;
    }

    /**
     * The timings as they stand, for the yes that puts them aside.
     *
     * @param list<array<string, mixed>> $tasks
     */
    private static function kept(array $tasks): string
    {
        return (string) json_encode(self::body($tasks));
    }

    /**
     * Whether every timing of `$task` is its default.
     *
     * @param array<string, mixed> $task
     */
    private static function atDefault(array $task): bool
    {
        $start = self::start($task);
        if ($start['value'] !== $start['default']) {
            return false;
        }
        foreach (self::fields($task) as $field) {
            if ((int) ($field['value'] ?? 0) !== (int) ($field['default'] ?? 0)) {
                return false;
            }
        }

        return true;
    }
}
