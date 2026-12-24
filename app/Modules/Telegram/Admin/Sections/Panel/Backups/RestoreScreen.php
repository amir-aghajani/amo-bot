<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Panel\Backups;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Panel\PanelSettingsScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * «بازگردانی»: a backup file sent here, checked by the API and described — when it was made, by which version, of what,
 * its rows table by table and what a restore leaves out —, then restored only on a yes that what changed since is lost
 * (the panel's tick, as the confirmation's button); or dropped. What a restore did stays on the screen with the state
 * kept from just before, sent as a file at a tap.
 *
 * Actions: `up` (asks for the file), `rows`, `ask`, `go` (the file's mark: restores — a yes asked of another file, or
 * answered already, restores nothing), `drop`, `before` (the kept state's mark: it, as a file), `again`.
 */
final class RestoreScreen extends BaseScreen
{
    public const ID = 'ppbr';

    public const TITLE = '♻️ بازگردانی';

    /** What a restore left out, and what it brought back with a reference emptied: a table and its rows a line after each. */
    private const LEFT_OUT = 'این ردیف‌ها برنگشتند، چون به چیزی وابسته بودند که در پشتیبان نبود:';
    private const UNLINKED = 'این ردیف‌ها برگشتند، ولی به چیزی اشاره می‌کردند که در پشتیبان نبود و جایش خالی ماند:';

    public function show(Admin $admin, array $args): View
    {
        $status = BackupsScreen::status($admin);
        $state = $admin->state(self::ID);
        if (is_array($state['restored'] ?? null)) {
            return self::restored($status, $state['restored']);
        }

        $view = self::blank();
        $inspection = Json::object($state, 'inspection');
        if ($inspection === null) {
            return $view->line(Tables::subject($status) . ' را به حالت یک فایل پشتیبان برگردانید. اول فایل بررسی و محتوایش نشان داده می‌شود؛ تا تایید نکنید، چیزی تغییر نمی‌کند.')
                ->note("فایل پشتیبانی (\u{2068}.json.gz\u{2069}) که از همین‌جا یا از پنل گرفته شده است. تلگرام فایل بزرگ‌تر از ۲۰ مگابایت را به ربات نمی‌دهد؛ فایل بزرگ‌تر را از پنل بازگردانی کنید.")
                ->row(Button::to('📤 فرستادن فایل پشتیبان', self::ID, 'up')->primary())
                ->back(BackupsScreen::ID);
        }

        $made = self::madeAt($inspection);
        $tables = Json::rows($inspection, 'tables');
        $view->card([
            'فایل انتخاب‌شده' => Fmt::ltr((string) ($inspection['name'] ?? '')),
            'زمان پشتیبان' => $made,
            "نسخه \u{2068}AmoBot\u{2069}" => Fmt::ltr((string) ($inspection['app_version'] ?? '')),
            'محتوا' => Tables::holds($inspection),
            'ردیف‌ها' => Fmt::number((int) ($inspection['rows'] ?? 0)) . ' ردیف در ' . Fmt::number(count($tables)) . ' جدول',
            'آماده بازگردانی تا' => Fmt::date(is_string($inspection['expires_at'] ?? null) ? $inspection['expires_at'] : null, true),
        ]);
        $warnings = array_filter(Json::part($inspection, 'warnings'), is_string(...));
        if ($warnings !== []) {
            $view->section('⚠️ پیش از بازگردانی بدانید');
            foreach ($warnings as $warning) {
                $view->line('• ' . Fmt::e($warning));
            }
        }
        $view->line()->line('🛑 ' . self::loss($status, $made));

        return $view->row(Button::to(self::TITLE, self::ID, 'ask')->danger(), $tables !== [] ? Button::to('📋 ردیف‌های هر جدول', self::ID, 'rows') : null)
            ->row(Button::to('📤 فایل دیگر', self::ID, 'up'), Button::to('🗑 کنار گذاشتن فایل', self::ID, 'drop'))
            ->back(BackupsScreen::ID);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $inspection = $admin->state(self::ID)['inspection'] ?? null;
        $inspection = is_array($inspection) ? $inspection : null;
        switch ($action) {
            case 'up':
                return $admin->ask((new Prompt('فایل پشتیبان', self::ID, 'up', [], "فایل پشتیبان (\u{2068}.json.gz\u{2069}) را به صورت فایل همین‌جا بفرستید.", file: true))->limits('تا ۲۰ مگابایت'));
            case 'rows':
                if ($inspection === null) {
                    break;
                }
                $view = View::make('📋 ردیف‌های هر جدول', ...PanelSettingsScreen::under(Fmt::bare(BackupsScreen::TITLE), Fmt::bare(self::TITLE)));
                foreach (Json::rows($inspection, 'tables') as $table) {
                    $view->line('• ' . Tables::name((string) ($table['table'] ?? '')) . ': ' . Fmt::number((int) ($table['rows'] ?? 0)));
                }

                return $view->back(self::ID);
            case 'ask':
                if ($inspection === null) {
                    break;
                }
                $status = BackupsScreen::status($admin);

                return $admin->confirm(
                    Fmt::plain(Tables::subject($status)) . ' به حالت این پشتیبان برگردد؟',
                    Button::to(Words::yes('می‌دانم؛ بازگردانی شود'), self::ID, 'go')->about((string) Json::text($inspection, 'token')),
                    Button::to(Words::CANCEL, self::ID),
                    self::loss($status, self::madeAt($inspection)),
                    danger: true,
                );
            case 'go':
                if (!$admin->stillAbout($args, (string) Json::text($inspection ?? [], 'token')) || $inspection === null) {
                    break;
                }
                $restore = Json::part($admin->api->post('/backups/restore', ['token' => (string) ($inspection['token'] ?? ''), 'confirm' => true]), 'restore');
                $counts = static fn(string $of): array => array_map(intval(...), array_filter(Json::part($restore, $of), is_numeric(...)));
                $rows = $counts('rows');
                $restored = ['rows' => array_sum($rows), 'tables' => count($rows), 'kept' => (string) ($restore['kept'] ?? ''), 'left_out' => $counts('left_out'), 'unlinked' => $counts('unlinked')];
                $admin->startOver();
                $admin->remember(self::ID, ['inspection' => null, 'restored' => $restored]);
                $admin->notice('✅ به حالت پشتیبان برگشت.');

                return self::restored(BackupsScreen::status($admin), $restored);
            case 'drop':
                $admin->remember(self::ID, ['inspection' => null]);
                break;
            case 'before':
                BackupsScreen::sendKept($admin, $args);
                break;
            case 'again':
                $admin->remember(self::ID, ['restored' => null, 'inspection' => null]);
                break;
        }

        return $this->show($admin, []);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        if ($action === 'up') {
            $file = $answer->document() ?? throw new ApiRefusal(422, 'فایلی نرسید؛ فایل پشتیبان را به صورت فایل (نه عکس) بفرستید. تلگرام فایل بزرگ‌تر از ۲۰ مگابایت را به ربات نمی‌دهد.');
            $inspection = Json::part($admin->api->upload('/backups/inspect', 'file', $file['name'], $file['bytes'], $file['mime']), 'inspection');
            $admin->remember(self::ID, ['inspection' => ['name' => $file['name']] + $inspection, 'restored' => null]);
        }

        return $this->show($admin, []);
    }

    /** The screen with nothing on it yet: its title and where it is. */
    private static function blank(): View
    {
        return View::make(self::TITLE, ...PanelSettingsScreen::under(Fmt::bare(BackupsScreen::TITLE)));
    }

    /** @param array<string, mixed> $inspection */
    private static function madeAt(array $inspection): string
    {
        return Fmt::date(Json::text($inspection, 'made_at'), true);
    }

    /**
     * What a restore did: the rows put back — and those it could not, or not whole, in the panel's words
     * (restore-card.tsx) —, and the state from just before, kept, to send.
     *
     * @param array<string, mixed> $status GET /backups's `backups`
     * @param array<string, mixed> $restored
     */
    private static function restored(array $status, array $restored): View
    {
        $view = self::blank()->line('✅ ' . Tables::subject($status) . ' به حالت پشتیبان برگشت: ' . Fmt::number((int) ($restored['rows'] ?? 0)) . ' ردیف در ' . Fmt::number((int) ($restored['tables'] ?? 0)) . ' جدول.');
        foreach (['left_out' => self::LEFT_OUT, 'unlinked' => self::UNLINKED] as $of => $words) {
            $tables = Json::part($restored, $of);
            if ($tables !== []) {
                $view->line('ℹ️ ' . $words);
                foreach ($tables as $table => $count) {
                    $view->line('• ' . Tables::name((string) $table) . ': ' . Fmt::number((int) $count) . ' ردیف');
                }
            }
        }

        return $view->line('حالت پیش از بازگردانی نگه داشته شد: ' . Fmt::ltr((string) ($restored['kept'] ?? '')))
            ->line(Tables::whole($status) ? 'کاربران وب‌سایت‌ها و مینی‌اپ‌ها باید دوباره وارد شوند.' : 'مشتری‌های این فروشگاه باید دوباره وارد وب‌سایت و مینی‌اپ شوند.')
            ->row(Button::to('📥 دریافت حالت قبل', self::ID, 'before')->about((string) Json::text($restored, 'kept')))
            ->row(Button::to('♻️ بازگردانی فایل دیگر', self::ID, 'again'))
            ->back(BackupsScreen::ID);
    }

    /**
     * What a restore loses, in the panel's words: everything changed since the backup, and the sign-ins and half-way
     * chats it ends — every shop's for the whole installation, the shop's alone for a shop (HTML).
     *
     * @param array<string, mixed> $status
     */
    private static function loss(array $status, string $made): string
    {
        $words = Tables::whole($status)
            ? '<b>همه داده‌های نصب، یعنی همه فروشگاه‌ها، سرورها و نماینده‌ها، به حالت ' . $made . ' برمی‌گردد</b> و هرچه از آن زمان تغییر کرده، از سفارش‌ها و پرداخت‌ها تا کاربران تازه، از دست می‌رود. پس از بازگردانی، کاربرانی که در وب‌سایت‌ها و مینی‌اپ‌ها وارد شده‌اند باید دوباره وارد شوند، گفت‌وگوهای نیمه‌کاره با ربات‌ها از اول شروع می‌شود و گزارش‌های در صف فرستاده نمی‌شوند.'
            : '<b>داده‌های ' . Tables::subject($status) . ' به حالت ' . $made . ' برمی‌گردد</b> و هرچه از آن زمان در این فروشگاه تغییر کرده، از سفارش‌ها و پرداخت‌ها تا کاربران تازه، از دست می‌رود. مشتری‌هایی که در وب‌سایت و مینی‌اپ این فروشگاه وارد شده‌اند باید دوباره وارد شوند، گفت‌وگوهای نیمه‌کاره با ربات این فروشگاه از اول شروع می‌شود و گزارش‌های در صفش فرستاده نمی‌شوند. فروشگاه‌های دیگر و سرورها دست نمی‌خورند.';

        return $words . ' حالت فعلی پیش از بازگردانی نگه داشته می‌شود تا اگر لازم شد، فایلش را دریافت کنید.';
    }
}
