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
 * «🚦 فروش و توقف» on a server (the panel's «فروش و توقف سرویس‌ها» card): its new purchases and its renewals, each
 * closed or opened at a tap, and its services frozen (ServerFreezeFormScreen) and let run again, asked first — with how
 * many its panel has switched off, or on again, so far, what the work waits for and the last service its panel refused.
 * The panel works it while its page is open; here «⏩ پیشبرد» works a batch (the scheduler carries on anyway).
 *
 * Actions, each after the server's id: `sale` and `renew` (1 closes, 0 opens), `run`, `thaw` (asks), `thawed`.
 */
final class ServerStatesScreen extends BaseScreen
{
    public const ID = 'svc';

    public const TITLE = '🚦 فروش و توقف';

    private const OPEN = '🟢 باز';
    private const CLOSED = '⛔️ بسته';
    private const CLOSED_MEANWHILE = self::CLOSED . ' تا راه افتادن سرویس‌ها';

    private const HELP = '<b>⛔️ بستن خرید</b>: هیچ‌کس در هیچ فروشگاهی سرویس تازه‌ای روی این سرور نمی‌خرد و اکانت تست نمی‌گیرد؛ روی سرویس‌های موجود و تحویل سفارش‌های پرداخت‌شده اثری ندارد.' . "\n\n"
        . '<b>⛔️ بستن تمدید</b>: هیچ‌کس سرویسی را روی این سرور تمدید نمی‌کند و زمان اضافه نمی‌خرد؛ تمدید خودکار هم انجام نمی‌شود. تا باز شدن دوباره، سرویس‌های تمام‌شده خودکار حذف نمی‌شوند.' . "\n\n"
        . '<b>❄️ توقف سرویس‌ها</b>: زمان و حجم همه سرویس‌های فعال همین حالا می‌ایستد و سرویس‌ها روی پنل خاموش می‌شوند؛ خرید و تمدید هم تا راه افتادن دوباره بسته است. با <b>▶️ راه انداختن</b> هر سرویس با همان زمان و حجمی که داشت ادامه می‌دهد.';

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

        return $this->view((array) ($admin->api->get("/servers/{$id}")['server'] ?? []), (array) ($admin->api->get("/servers/{$id}/freeze")['freeze'] ?? []));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = self::id($args);
        $close = self::id($args, 1) === 1;
        if ($id === 0) {
            return $this->show($admin, $args);
        }
        switch ($action) {
            case 'sale':
                $admin->api->patch("/servers/{$id}/closed", ['sales_closed' => $close]);
                $admin->notice($close ? '⛔️ خرید تازه روی این سرور بسته شد' : '🟢 خرید تازه روی این سرور باز شد');
                break;
            case 'renew':
                $admin->api->patch("/servers/{$id}/closed", ['renewals_closed' => $close]);
                $admin->notice($close ? '⛔️ تمدید سرویس‌های این سرور بسته شد' : '🟢 تمدید سرویس‌های این سرور باز شد');
                break;
            case 'run':
                $admin->notice(self::progress((array) ($admin->api->post("/servers/{$id}/freeze/run")['freeze'] ?? [])) ?? '✅ کاری نمانده است');
                break;
            case 'thaw':
                $frozen = self::frozenAt($admin, $id);
                if ($frozen === null) {
                    break;
                }

                return $admin->confirm(
                    'سرویس‌های این سرور دوباره راه بیفتند؟',
                    Button::to(Words::yes('راه بیفتند', '▶️'), self::ID, 'thawed', $id)->about($frozen),
                    Button::to(Words::CANCEL, self::ID, 'show', $id),
                    'هر سرویس روی پنل روشن می‌شود و با همان زمان و حجمی که پیش از توقف داشت ادامه می‌دهد. مشتری‌هایی که خبر توقف را گرفته‌اند، خبر راه افتادن را هم می‌گیرند.',
                );
            case 'thawed':
                if (!$admin->stillAbout($args, self::frozenAt($admin, $id) ?? '')) {
                    break;
                }
                $admin->api->post("/servers/{$id}/unfreeze");
                $admin->api->post("/servers/{$id}/freeze/run");
                $admin->notice('▶️ سرویس‌های این سرور دوباره راه می‌افتند');
                break;
        }

        return $this->show($admin, $args);
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $freeze
     */
    private function view(array $server, array $freeze): View
    {
        $id = (int) ($server['id'] ?? 0);
        $sales = Json::text($server, 'sales_closed_at');
        $renewals = Json::text($server, 'renewals_closed_at');
        $frozen = Json::text($server, 'frozen_at');
        $refusal = Json::text($freeze, 'refusal');
        $progress = self::progress($freeze);
        $view = View::make(self::TITLE, Words::ROOT, Fmt::bare(ServersScreen::TITLE), Fmt::name((string) ($server['name'] ?? '')))
            ->card([
                'خرید تازه' => self::gate($sales, $frozen !== null),
                'تمدید' => self::gate($renewals, $frozen !== null),
                'سرویس‌ها' => $frozen === null ? '🟢 در حال کار' : '❄️ متوقف · از ' . Fmt::date($frozen, true),
                'دلیل' => $frozen === null ? null : Fmt::e(Json::text($freeze, 'reason') ?? 'نوشته نشده'),
                'خبر به مشتری‌ها' => $frozen === null ? null : Fmt::yesNo(Json::on($freeze, 'notify')),
            ]);
        if ($progress !== null) {
            $view->line()->line(Fmt::e($progress));
        }
        $waiting = Json::text($freeze, 'waiting_reason');
        if ($waiting !== null) {
            $view->line('⚠️ تا این مشکل پنل رفع نشود، کار روی این سرور منتظر می‌ماند؛ خودکار دوباره امتحان می‌شود.')->line(Fmt::e($waiting));
        }
        $failure = Json::text($freeze, 'last_failure');
        if ($failure !== null) {
            $view->line('❌ آخرین خطا: ' . Fmt::e($failure));
        }
        if ($frozen === null && $refusal !== null) {
            $view->note('⛔️ ' . Fmt::e($refusal));
        }

        return $view
            ->row(self::toggle('خرید', 'sale', $id, $sales !== null), self::toggle('تمدید', 'renew', $id, $renewals !== null))
            ->row(
                $frozen !== null ? Button::to('▶️ راه انداختن سرویس‌ها', self::ID, 'thaw', $id)->success() : null,
                $frozen === null && $refusal === null ? Button::to('❄️ توقف سرویس‌ها', ServerFreezeFormScreen::ID, 'new', $id)->danger() : null,
            )
            ->row(
                $frozen !== null ? Button::to(Words::edit('دلیل و خبر به مشتری‌ها'), ServerFreezeFormScreen::ID, 'edit', $id) : null,
                Json::on($freeze, 'working') ? Button::to('⏩ پیشبرد', self::ID, 'run', $id)->primary() : null,
            )
            ->help(self::HELP)
            ->back(ServerScreen::ID, 'show', $id)
            ->refresh(self::ID, 'show', $id);
    }

    /** Since when the server's services are frozen: what «راه انداختن» is asked of (Button::about()); null while they run. */
    private static function frozenAt(Admin $admin, int $id): ?string
    {
        return Json::text((array) ($admin->api->get("/servers/{$id}/freeze")['freeze'] ?? []), 'frozen_at');
    }

    /** New purchases, or renewals: open, closed and since when, or closed only while the services are frozen. */
    private static function gate(?string $closedAt, bool $frozen): string
    {
        return match (true) {
            $closedAt !== null => self::CLOSED . ' · از ' . Fmt::date($closedAt, true),
            $frozen => self::CLOSED_MEANWHILE,
            default => self::OPEN,
        };
    }

    private static function toggle(string $what, string $action, int $id, bool $closed): Button
    {
        return $closed
            ? Button::to("🟢 باز کردن {$what}", self::ID, $action, $id, 0)
            : Button::to("⛔️ بستن {$what}", self::ID, $action, $id, 1);
    }

    /**
     * How far the panel is with the freeze, or with the way back from it (plain text); null once no service waits for it.
     *
     * @param array<string, mixed> $freeze
     */
    private static function progress(array $freeze): ?string
    {
        $services = (int) ($freeze['services'] ?? 0);
        $off = (int) ($freeze['off'] ?? 0);

        return match (true) {
            Json::text($freeze, 'frozen_at') === null => $services === 0 ? null : '⏳ ' . Fmt::number($services) . ' سرویس هنوز روی پنل روشن نشده است؛ تا روشن شدن، زمانش می‌ایستد.',
            $services === 0 => 'الان سرویس متوقفی روی این سرور نیست.',
            $off < $services => '⏳ ' . Fmt::number($off) . ' از ' . Fmt::number($services) . ' سرویس روی پنل خاموش شده است؛ مصرف هر سرویس تا خاموش شدنش حساب می‌شود.',
            default => '✅ هر ' . Fmt::number($services) . ' سرویس متوقف و روی پنل خاموش است.',
        };
    }
}
