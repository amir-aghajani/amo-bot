<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Panel;

use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Markdown;

/**
 * «به‌روزرسانی» (the owner's): the running version, the newest release and its notes, and the one-press update — a step
 * a tap (each one request, as the panel drives it; a shared host gives a request half a minute) until it is installed,
 * with how far it got. A failed step offers a retry (and a cancel before the install starts); a done update can be
 * rolled back while the server allows — by the owner themselves alone: an admin with the owner's seat sees it 🔒. The
 * start and the rollback are asked first, in the panel's words.
 *
 * Actions: `check`, `start` (asks), `go` (version: begins, and takes the first step — the version asked of, as the panel
 * sends the one on its screen: a newer one out meanwhile is refused, and a yes naming none asks again: nothing is
 * installed unasked), `step` and `rollback` (the mark of where the run stood: standing()), `cancel`, `back` (asks).
 */
final class UpdateScreen extends BaseScreen
{
    public const ID = 'ppu';

    public const TITLE = '⬆️ به‌روزرسانی';

    /** The update by hand — a host the shop cannot update itself on: the guide's page. */
    private const BY_HAND = 'https://github.com/amir-aghajani/amo-bot/wiki/Upgrading';

    /** An update's steps, in the order a run takes them, worded for the owner. */
    private const STEPS = [
        'download' => 'دانلود و بررسی امضا',
        'extract' => 'باز کردن بسته',
        'preflight' => 'بررسی هاست',
        'install' => 'نصب',
    ];

    /**
     * The most of a release's notes a window shows, in Telegram's units: what is left of a message (Limits::MESSAGE) beside
     * the screen's own lines and an update under way. The rest is on the release's page, and the window says so.
     */
    private const NOTES_MOST = 2500;

    /** A release's version as a button carries it (Release: a tag's three numbers). */
    private const VERSION = '/^\d+\.\d+\.\d+$/D';

    public function allows(AdminSeat $seat): bool
    {
        return Access::system($seat);
    }

    public function show(Admin $admin, array $args): View
    {
        return $this->view($admin, $this->update($admin));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        // The rollback is the owner's themselves alone: an older window's button, to anyone else, is refused at once.
        if (in_array($action, ['back', 'rollback'], true) && !$admin->seat->principal->isTheOwner()) {
            $admin->alert(ActorRefusedException::OWNERS_ROLLBACK);

            return $this->show($admin, $args);
        }
        switch ($action) {
            case 'check':
                $update = Json::part($admin->api->post('/system/update/check'), 'update');
                $admin->notice('✅ بررسی شد.');

                return $this->view($admin, $update);
            case 'start':
                $version = (string) ($this->update($admin)['latest']['version'] ?? '');
                if (preg_match(self::VERSION, $version) !== 1) {
                    return $this->show($admin, []);
                }

                return $admin->confirm(
                    'به‌روزرسانی به نسخه ' . $version . '؟',
                    Button::to(Words::yes('به‌روز شود'), self::ID, 'go', $version),
                    Button::to(Words::CANCEL, self::ID),
                    "پیش از به‌روزرسانی از دیتابیس نسخه پشتیبان بگیرید («💾 پشتیبان‌گیری»). فایل‌های نسخه تازه از \u{2068}GitHub\u{2069} دانلود و امضایشان بررسی می‌شود، بعد فایل‌های برنامه عوض می‌شوند؛ در این چند لحظه فروشگاه به همه درخواست‌ها جواب «در حال به‌روزرسانی» می‌دهد. تنظیمات (\u{2068}config.php\u{2069}) و فایل‌های پوشه \u{2068}storage\u{2069} دست نمی‌خورند.\n\n⚠️ اگر هاست نصب را وسط کار قطع کند، ربات هم تا پایان به‌روزرسانی جواب نمی‌دهد و فقط مالک می‌تواند آن را تمام کند: با ورود به پنل در مرورگر و زدن «ادامه به‌روزرسانی». پس وقتی به‌روزرسانی کنید که مالک بتواند وارد پنل شود.",
                );
            case 'go':
                if (preg_match(self::VERSION, $args[0] ?? '') !== 1) {
                    return $this->act($admin, 'start', []);
                }
                $admin->api->post('/system/update/start', ['version' => $args[0]]);

                return $this->step($admin);
            case 'step':
                // A tap is one step, the install among them: a second tap of the same button takes no other.
                $update = $this->update($admin);
                if (!Button::isAbout($args, ...self::standing(Json::part($update, 'run')))) {
                    $admin->notice('این مرحله انجام شده است؛ برای ادامه دوباره بزنید.');

                    return $this->view($admin, $update);
                }

                return $this->step($admin);
            case 'cancel':
                $update = Json::part($admin->api->post('/system/update/cancel'), 'update');
                $admin->notice('✅ به‌روزرسانی لغو شد.');

                return $this->view($admin, $update);
            case 'back':
                $run = Json::part($this->update($admin), 'run');
                if (!Json::on($run, 'rollback')) {
                    // An older window's button: rolled back already, or nothing kept to go back to.
                    return $this->show($admin, []);
                }

                return $admin->confirm(
                    'بازگرداندن نسخه ' . (string) ($run['from'] ?? '') . '؟',
                    Button::to(Words::yes('نسخه قبلی برگردد'), self::ID, 'rollback')->about(...self::standing($run)),
                    Button::to(Words::CANCEL, self::ID),
                    'نسخه ' . Fmt::ltr((string) ($run['version'] ?? '')) . ' برداشته می‌شود و نسخه ' . Fmt::ltr((string) ($run['from'] ?? '')) . ' که پیش از به‌روزرسانی روی فروشگاه بود برمی‌گردد؛ در این چند لحظه فروشگاه به همه درخواست‌ها جواب «در حال به‌روزرسانی» می‌دهد.',
                    danger: true,
                );
            case 'rollback':
                $update = $this->update($admin);
                if (!$admin->stillAbout($args, ...self::standing(Json::part($update, 'run')))) {
                    return $this->view($admin, $update);
                }
                $update = Json::part($admin->api->post('/system/update/rollback'), 'update');
                $admin->notice('✅ نسخه قبلی برگشت.');

                return $this->view($admin, $update);
        }

        return $this->show($admin, $args);
    }

    /**
     * GET /system/update's `update`.
     *
     * @return array<string, mixed>
     */
    private function update(Admin $admin): array
    {
        return Json::part($admin->api->get('/system/update'), 'update');
    }

    /**
     * Where a run stands, for the buttons that move it on or take it back to be about: its versions, its step, how far
     * that got and why it stopped.
     *
     * @param array<string, mixed> $run
     * @return list<string>
     */
    private static function standing(array $run): array
    {
        return array_map(static fn(string $key): string => (string) ($run[$key] ?? ''), ['version', 'from', 'step', 'progress', 'error']);
    }

    /** One step of the run under way; a refused one is said, and the screen shows where it stopped. */
    private function step(Admin $admin): View
    {
        try {
            $update = Json::part($admin->api->post('/system/update/step'), 'update');
        } catch (ApiRefusal $refusal) {
            $admin->alert($refusal->lines());

            return $this->show($admin, []);
        }
        if ((Json::part($update, 'run')['step'] ?? null) === 'done') {
            $admin->notice('✅ به‌روزرسانی تمام شد.');
        }

        return $this->view($admin, $update);
    }

    /** @param array<string, mixed> $update GET /system/update's `update` */
    private function view(Admin $admin, array $update): View
    {
        $current = (string) ($update['current'] ?? '');
        $latest = Json::object($update, 'latest');
        $run = Json::object($update, 'run');
        $view = View::make(self::TITLE, ...PanelSettingsScreen::under())
            ->card([
                'نسخه فعلی' => Fmt::ltr($current),
                'آخرین بررسی' => is_string($update['checked_at'] ?? null) ? Fmt::date($update['checked_at'], true) : 'هنوز بررسی نشده',
            ]);

        $buttons = [];
        if ($latest === null) {
            // Before the first check no release was read: that is not "none published".
            if (is_string($update['checked_at'] ?? null)) {
                $view->line('نسخه‌ای منتشر نشده است.');
            }
        } elseif (!version_compare((string) ($latest['version'] ?? '0'), $current, '>')) {
            $view->line('✅ این تازه‌ترین نسخه است.');
        } else {
            $view->line('🆕 نسخه ' . Fmt::ltr((string) ($latest['version'] ?? '')) . ' منتشر شده است' . (is_string($latest['published_at'] ?? null) ? ' · ' . Fmt::date($latest['published_at']) : '') . '.');
            if (is_string($latest['notes'] ?? null) && trim($latest['notes']) !== '') {
                $notes = Markdown::start($latest['notes'], self::NOTES_MOST);
                $view->line('<blockquote expandable>' . Fmt::e($notes) . '</blockquote>');
                if ($notes !== $latest['notes'] || Json::on($latest, 'notes_cut')) {
                    $view->line('📖 یادداشت‌های این نسخه ادامه دارد؛ <a href="' . Fmt::e((string) ($latest['url'] ?? '')) . "\">بقیه‌اش را در صفحه نسخه در \u{2068}GitHub\u{2069} بخوانید</a>.");
                }
            }
            if (is_string($latest['url'] ?? null)) {
                $buttons[] = Button::url("🔗 این نسخه در \u{2068}GitHub\u{2069}", $latest['url']);
            }
        }
        $blocker = is_string($update['blocker'] ?? null) ? $update['blocker'] : null;
        if ($blocker !== null) {
            $view->line()->line('⚠️ ' . Fmt::e($blocker));
            $buttons[] = Button::url('📖 راهنمای به‌روزرسانی دستی', self::BY_HAND);
        }
        if (is_string($update['mismatch'] ?? null)) {
            $view->line()->line('⚠️ ' . Fmt::e($update['mismatch']));
        }
        if (is_string($update['missing_keys'] ?? null)) {
            $view->line()->line('⚠️ <b>بعضی محافظ‌های دیتابیس ساخته نشد</b>')->line(Fmt::e($update['missing_keys']));
        }
        $view->grid(1, ...$buttons);
        if (Json::on($update, 'available') && $latest !== null && $blocker === null) {
            $view->row(Button::to('⬇️ به‌روزرسانی به نسخه ' . (string) ($latest['version'] ?? ''), self::ID, 'start')->primary());
        }
        if ($run !== null) {
            $this->run($view, $run, $admin->seat->principal->isTheOwner());
        }

        return $view->row(Button::to('🔍 بررسی نسخه تازه', self::ID, 'check'))
            ->help("نسخه تازه AmoBot از \u{2068}GitHub\u{2069}، با یک دکمه. فقط نسخه‌ای نصب می‌شود که امضای سازنده AmoBot را دارد؛ تنظیمات و فایل‌های فروشگاه دست نمی‌خورند. هر بار که «ادامه» را بزنید، یک مرحله انجام می‌شود و تا پیش از «نصب» می‌شود کار را نیمه رها کرد. ولی اگر خود «نصب» وسط کار قطع شود، ربات تا پایان به‌روزرسانی جواب نمی‌دهد و مالک باید آن را در پنل تمام کند.")
            ->back(PanelSettingsScreen::ID);
    }

    /**
     * The update under way — its steps, how far the one at hand is, a refusal and the ways on — or the last one, over: its
     * rollback offered to the owner themselves (`$owner`), said to be theirs to anyone else.
     *
     * @param array<string, mixed> $run
     */
    private function run(View $view, array $run, bool $owner): void
    {
        $version = Fmt::ltr((string) ($run['version'] ?? ''));
        $from = Fmt::ltr((string) ($run['from'] ?? ''));
        $finished = Fmt::date(is_string($run['finished_at'] ?? null) ? $run['finished_at'] : null, true);
        $step = (string) ($run['step'] ?? '');
        $view->line();
        if ($step === 'rolled_back') {
            $view->line('ℹ️ نسخه ' . $version . ' برداشته شد و نسخه ' . $from . ' برگشت (' . $finished . ').');

            return;
        }
        if ($step === 'done') {
            $view->line('✅ فروشگاه از نسخه ' . $from . ' به نسخه ' . $version . ' به‌روز شد (' . $finished . ').');
            if (Json::on($run, 'rollback') && $owner) {
                $view->row(Button::to('↩️ بازگرداندن نسخه قبلی', self::ID, 'back')->danger());
            } elseif (Json::on($run, 'rollback')) {
                $view->line('🔒 ' . ActorRefusedException::OWNERS_ROLLBACK);
            }

            return;
        }

        $error = is_string($run['error'] ?? null) && $run['error'] !== '' ? $run['error'] : null;
        $at = array_search($step, array_keys(self::STEPS), true);
        $view->line('<b>به‌روزرسانی به نسخه ' . $version . '</b>');
        $place = 0;
        foreach (self::STEPS as $key => $title) {
            $mark = match (true) {
                $at === false, $place > $at => '◻️',
                $place < $at => '✅',
                $error !== null => '⚠️',
                default => '⏳',
            };
            $percent = $key === 'extract' && $key === $step && (int) ($run['progress'] ?? 0) > 0 ? ' · ' . Fmt::percent((int) $run['progress']) : '';
            $view->line($mark . ' ' . ($key === $step ? '<b>' . $title . '</b>' : $title) . $percent);
            $place++;
        }
        if ($error !== null) {
            $view->line('⚠️ ' . Fmt::e($error));
        }
        $view->row(
            Button::to($error !== null ? '🔁 تلاش دوباره' : '▶️ ادامه به‌روزرسانی', self::ID, 'step')->about(...self::standing($run))->primary(),
            Json::on($run, 'cancel') ? Button::to('⏹ لغو به‌روزرسانی', self::ID, 'cancel')->danger() : null,
        );
    }
}
