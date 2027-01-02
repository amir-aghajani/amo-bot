<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Servers;

use App\Modules\Auth\Services\SessionPresenter;
use App\Modules\Providers\Drivers\Custom\CustomWaiver;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Sections\Catalog\TestServerScreen;
use App\Modules\Telegram\Admin\Sections\Owner\Forms\DescribedForm;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * One server (the panel's server page), its summary card: its state as a chip and its last check, its connector and
 * address (to copy), its inbounds for sale and active services, its connection's facts in its connector's words (the
 * way in, what its customers get («تحویل سرویس»), the subscription links — no matter on a server delivering configs
 * alone —, the SOCKS5 proxy, TLS, the timeout) — why nothing is sold on it now over it (or, for a «پنل سفارشی» sold
 * without a full test run, that it is), what a check just found (or its last error) under it —; then its actions:
 * «🔌 بررسی اتصال» (the main one), the inbounds read again from its panel, its inbounds for sale, its connection's form,
 * its free test accounts, the days and traffic given to its services, its new purchases, renewals and services held
 * (ServerStatesScreen), moving its services, and «🗑 حذف سرور» (red, asked first). A server whose panel has no inbounds
 * (ServerWords::soldWhole(), Hiddify's) says it is sold whole instead, with nothing of inbounds to count, read or pick.
 * One whose panel sells fixed packages (ServerWords::sellsPackages()) counts, reads and lists its packages in their
 * place, says the shop's credit there as last read, and offers no test accounts nor moves — its grants only where its
 * panel adds days. The server opened is kept for its sections (ServerWords::current()).
 *
 * Actions: `check`, `sync` (the inbounds read again; an older button on a server sold whole only says so), `del` (asks),
 * `gone` (deletes).
 */
final class ServerScreen extends BaseScreen
{
    public const ID = 'svv';

    /** When a server may be deleted, last of the page's help. */
    private const DELETE_HELP = '<b>🗑 حذف</b> فقط برای سروری است که اشتراکی رویش نیست؛ وگرنه آن را در تنظیمات اتصال غیرفعال کنید.';

    public function __construct(private readonly SessionPresenter $shops) {}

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
        $answer = $admin->api->get("/servers/{$id}");

        return $this->view($admin, (array) ($answer['server'] ?? []), self::probe($admin, $id));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $id = ServerWords::current($admin, $args);
        switch ($action) {
            case 'check':
                $answer = $admin->api->post("/servers/{$id}/test");
                $probe = (array) ($answer['probe'] ?? []);
                $admin->remember(self::ID, ['id' => $id, 'probe' => $probe]);
                $admin->notice(Json::on($probe, 'ok') ? '✅ اتصال برقرار است' : '❌ اتصال برقرار نشد');

                return $this->view($admin, (array) ($answer['server'] ?? []), $probe);
            case 'sync':
                $server = (array) ($admin->api->get("/servers/{$id}")['server'] ?? []);
                if (ServerWords::soldWhole(ServerWords::driver($admin, (string) ($server['driver'] ?? '')))) {
                    // An older window's button: a panel without inbounds has none to read.
                    $admin->notice(ServerWords::SOLD_WHOLE);

                    return $this->view($admin, $server, self::probe($admin, $id));
                }
                $answer = $admin->api->post("/servers/{$id}/inbounds/sync");
                $inbounds = array_filter((array) ($answer['inbounds'] ?? []), is_array(...));
                $admin->notice(ServerWords::sellsPackages($server)
                    ? '✅ پکیج‌ها از پنل خوانده شدند: ' . Fmt::number(count($inbounds)) . ' پکیج'
                    : '✅ اینباندها از پنل خوانده شدند: ' . Fmt::number(count($inbounds)) . ' اینباند');

                return $this->view($admin, (array) ($answer['server'] ?? []), self::probe($admin, $id));
            case 'del':
                $server = (array) ($admin->api->get("/servers/{$id}")['server'] ?? []);

                return $admin->confirm(
                    '«' . Fmt::name((string) ($server['name'] ?? '')) . '» حذف شود؟',
                    Button::to(Words::yes('حذف شود', '🗑'), self::ID, 'gone', $id),
                    Button::to(Words::CANCEL, self::ID, 'show', $id),
                    '«' . Fmt::e(Fmt::name((string) ($server['name'] ?? ''))) . '» حذف می‌شود؛ این کار برگشت‌پذیر نیست.' . "\n"
                    . 'اینباندهایش، جایش در پلن‌ها، تاریخچه هدیه‌ها و انتقال‌هایش و فهرست کلاینت‌هایی که انتقال‌ها روی پنلش گذاشته‌اند هم پاک می‌شود، با اطلاعات اتصال و توکنش؛ سفارش‌ها سابقه‌شان را نگه می‌دارند. خود پنل دست نمی‌خورد.' . "\n\n"
                    . '<i>فقط وقتی ممکن است که هیچ اشتراکی روی این سرور ثبت نشده باشد؛ در غیر این صورت آن را غیرفعال کنید.</i>',
                    danger: true,
                );
            case 'gone':
                $admin->api->delete("/servers/{$id}");
                $admin->forget(self::ID);
                $admin->notice('🗑 سرور حذف شد');

                return $admin->open(ServersScreen::ID);
        }

        return $this->show($admin, $args);
    }

    /**
     * The connection test kept for server `$id`'s card (a check's, or what its panel answered as it was added); null for
     * none, or another server's.
     *
     * @return array<string, mixed>|null
     */
    private static function probe(Admin $admin, int $id): ?array
    {
        $kept = $admin->state(self::ID);

        return is_array($kept['probe'] ?? null) && (int) ($kept['id'] ?? 0) === $id ? $kept['probe'] : null;
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed>|null $probe
     */
    private function view(Admin $admin, array $server, ?array $probe): View
    {
        $id = (int) ($server['id'] ?? 0);
        $driver = ServerWords::driver($admin, (string) ($server['driver'] ?? ''));
        $whole = ServerWords::soldWhole($driver);
        $form = Json::object($server, 'form');
        $counts = Json::part($server, 'counts');
        $address = (string) ($server['base_url'] ?? '');
        $reason = is_string($server['unsellable_reason'] ?? null) ? $server['unsellable_reason'] : null;
        $delivery = Delivery::of($server['delivery'] ?? null);
        $packages = ServerWords::sellsPackages($server);
        $view = View::make(Icons::SERVERS . ' ' . Fmt::name((string) ($server['name'] ?? '')), Words::ROOT, Fmt::bare(ServersScreen::TITLE));
        // What the owner closed themselves is a fact of the card below, not a trouble over it.
        if ($reason !== null && !ServerWords::heldByOwner($server)) {
            $view->line('⚠️ فعلا چیزی روی این سرور فروخته یا به آن منتقل نمی‌شود: ' . Fmt::e($reason));
        } elseif (is_array($server['sold_untried'] ?? null)) {
            $view->line(self::untried($server['sold_untried']));
        }

        $view->card([
            'وضعیت' => ServerWords::status($server),
            'فروش و سرویس‌ها' => ServerWords::held($server),
            'آخرین بررسی' => is_string($server['last_checked_at'] ?? null) ? Fmt::date($server['last_checked_at'], true) : null,
            'کانکتور' => Fmt::ltr((string) ($server['driver_label'] ?? '')),
            'آدرس پنل' => Fmt::code($address),
            ($packages ? 'پکیج‌های فروش' : 'اینباندهای فروش') => $whole ? null : Fmt::number((int) ($counts['selectable_inbounds'] ?? 0)) . ' از ' . Fmt::number((int) ($counts['inbounds'] ?? 0)),
            // The shop's credit on a package panel, in the panel's own words: every sale and renewal there spends it.
            'اعتبار پنل' => ServerWords::balance($server, $reason),
            'اشتراک‌های فعال' => $this->active($admin, $server),
            'احراز هویت' => $form === null || (!array_key_exists('auth_mode', $form) && !array_key_exists('username', $form)) ? null : self::wayIn($form, $driver),
            'تحویل سرویس' => Fmt::e($delivery->label()),
            // A server delivering no link sells without them: whether its panel serves them is no matter.
            'لینک اشتراک' => match ($delivery->link() ? $server['serves_subscriptions'] ?? null : 'unneeded') {
                true => is_string($form['subscription_url'] ?? null) && $form['subscription_url'] !== '' ? Fmt::ltr($form['subscription_url']) : 'از تنظیمات پنل',
                false => self::noLinks($driver, $reason),
                'unneeded' => Fmt::e(ServerWords::linksUnneeded($delivery)),
                default => '⚠️ نامشخص — سرور را بررسی کنید',
            },
            "پراکسی \u{2068}SOCKS5\u{2069}" => $form === null ? null : self::proxy($form),
            "گواهی \u{2068}TLS\u{2069}" => $form === null || !array_key_exists('verify_tls', $form) ? null : (Json::on($form, 'verify_tls') ? 'بررسی می‌شود' : 'بررسی نمی‌شود'),
            'تایم‌اوت' => is_int($form['timeout'] ?? null) ? Fmt::number($form['timeout']) . ' ثانیه' : null,
            'یادداشت' => is_string($server['notes'] ?? null) && $server['notes'] !== '' ? Fmt::e(Fmt::cut($server['notes'], 120)) : null,
            'افزوده‌شده' => Fmt::date(is_string($server['created_at'] ?? null) ? $server['created_at'] : null),
        ]);
        if ($whole) {
            $view->note(ServerWords::SOLD_WHOLE);
        }
        if ($packages) {
            $view->note('پنل این سرور پکیج‌های ثابت می‌فروشد: هر پلن یکی از پکیج‌ها را می‌فروشد و تمدید همان پکیج را دوباره می‌خرد؛ هر خرید و تمدید از اعتبار فروشگاه در پنل کم می‌شود. این سرور حجم و کاربر اضافه، اکانت تست، سرویس دلخواه و انتقال سرویس ندارد' . (ServerWords::addsDays($server) ? '.' : '؛ زمان هم به سرویس‌هایش اضافه نمی‌شود.'));
        }
        if (ServerWords::noQuota($server)) {
            $view->note(ServerWords::NO_QUOTA);
        }
        if ($probe !== null) {
            // Whether it could deliver configs, or the username and password, is its own (a Hiddify server's need where
            // its links start; a custom panel's recipe).
            $configs = is_array($server['capabilities'] ?? null) ? ($server['capabilities']['configs'] ?? null) === true : null;
            $credentials = is_array($server['capabilities'] ?? null) ? ServerWords::givesCredentials($server) : null;
            $view->section('🔌 نتیجه بررسی اتصال')->lines(...ServerWords::probe($probe, $driver, $delivery, $configs, $credentials));
        } elseif (is_string($server['last_error'] ?? null)) {
            $view->section('🔴 آخرین خطا')->line(Fmt::e($server['last_error']));
            if (is_string($server['last_error_detail'] ?? null)) {
                $view->line(Fmt::code($server['last_error_detail']));
            }
        }
        if ($driver === null) {
            $view->note(ServerWords::NO_FORM);
        }

        return $view
            // A panel without inbounds has none to read or pick: the card says it is sold whole.
            ->row(Button::to('🔌 بررسی اتصال', self::ID, 'check', $id)->primary(), $whole ? null : Button::to($packages ? '🔄 خواندن پکیج‌ها از پنل' : '🔄 خواندن اینباندها از پنل', self::ID, 'sync', $id))
            ->row(
                // How many are for sale is the card's: the button says only where it goes.
                $whole ? null : Button::to($packages ? ServerWords::PACKAGES : ServerInboundsScreen::TITLE, ServerInboundsScreen::ID, 'show', $id),
                $driver !== null ? Button::to(Words::edit('تنظیمات اتصال'), ServerFormScreen::ID, 'edit', $id) : null,
            )
            // A package server gives no tests and takes no services moved onto or off it; its grants are days alone, where
            // its panel adds them (their history stays on their page). Nor does one whose panel holds no traffic limit give
            // tests: each has one.
            ->row(
                $packages || ServerWords::noQuota($server) ? null : Button::to(Icons::TESTS . ' اکانت تست', TestServerScreen::ID, 'srv', $id, TestServerScreen::FROM_SERVER),
                $packages && !ServerWords::addsDays($server) ? null : Button::to(ServerGrantsScreen::TITLE, ServerGrantsScreen::ID, 'show', $id),
            )
            ->row(Button::to(ServerStatesScreen::TITLE, ServerStatesScreen::ID, 'show', $id))
            ->row($packages ? null : Button::to(ServerMigrationsScreen::TITLE, ServerMigrationsScreen::ID, 'show', $id), $address !== '' ? Button::copy(Words::copy('آدرس پنل'), $address) : null)
            ->row(Button::to(Words::DELETE . ' سرور', self::ID, 'del', $id)->danger())
            ->help(match (true) {
                $whole => '<b>🔌 بررسی اتصال</b>: فروشگاه همین حالا به پنل وصل می‌شود و وضعیت هسته و منابع سرور را اینجا نشان می‌دهد. ',
                $packages => '<b>🔌 بررسی اتصال</b>: فروشگاه همین حالا به پنل وصل می‌شود. <b>🔄 خواندن پکیج‌ها</b>: فهرست پکیج‌هایی که پنل می‌فروشد دوباره خوانده می‌شود؛ علامت فروش هر کدام می‌ماند. اعتبار فروشگاه در پنل هر ۱۵ دقیقه خوانده می‌شود. ',
                default => '<b>🔌 بررسی اتصال</b>: فروشگاه همین حالا به پنل وصل می‌شود و وضعیت هسته، منابع سرور و اینباندهایش را اینجا نشان می‌دهد. <b>🔄 خواندن اینباندها</b>: فهرست اینباندها دوباره از پنل خوانده می‌شود؛ علامت فروش هر کدام می‌ماند. ',
            } . self::DELETE_HELP)
            ->back(ServersScreen::ID)
            ->refresh(self::ID, 'show', $id);
    }

    /**
     * Over the card of a «پنل سفارشی» sold without a full test run (`sold_untried`): that it is, what that means, and
     * since when — as the panel's status card says it.
     *
     * @param array<mixed> $untried
     */
    private static function untried(array $untried): string
    {
        $at = is_string($untried['at'] ?? null) && $untried['at'] !== '' ? Fmt::date($untried['at'], true) : null;

        return 'ℹ️ <b>' . CustomWaiver::SOLD . '</b>: ' . CustomWaiver::MEANS . ($at !== null ? ' <i>(از ' . $at . ')</i>' : '');
    }

    /**
     * The card's word for a panel that serves no subscription links, with what to do in its connector's words — said
     * once: not again when the reason over the card (ServerReadiness) carries it already.
     *
     * @param array<string, mixed>|null $driver
     */
    private static function noLinks(?array $driver, ?string $reason): string
    {
        $advice = ServerWords::noLinks($driver);

        return '<b>⛔️ ساخته نمی‌شود</b>' . ($advice !== null && !str_contains((string) $reason, $advice) ? ' — ' . Fmt::e($advice) : '');
    }

    /**
     * The way in, in the connector's words: its own label for a token («توکن API»), or the username (and TOTP) — for
     * «پنل سفارشی», as its recipe signs in, in the recipe editor's words (its form has a username whatever it uses).
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed>|null $driver
     */
    private static function wayIn(array $form, ?array $driver): ?string
    {
        $username = is_string($form['username'] ?? null) && $form['username'] !== '' ? ' (' . Fmt::ltr($form['username']) . ')' : '';
        if (array_key_exists('recipe', $form)) {
            $auth = is_array($form['recipe']) && is_array($form['recipe']['auth'] ?? null) ? $form['recipe']['auth'] : [];

            return match ($auth['mode'] ?? null) {
                'login' => 'نام کاربری و رمز' . $username,
                'token' => "توکن \u{2068}API\u{2069}",
                'none' => 'بدون ورود',
                default => null,
            };
        }
        if (($form['auth_mode'] ?? null) === 'token') {
            foreach (Json::rows($driver ?? [], 'fields') as $field) {
                if (DescribedForm::name($field) === 'auth_mode') {
                    return Fmt::e(DescribedForm::option($field, 'token'));
                }
            }

            return null;
        }
        $totp = is_array($form['totp_secret'] ?? null) && ($form['totp_secret']['set'] ?? false) === true ? ' + ' . Fmt::ltr('TOTP') : '';

        return 'نام کاربری' . $username . $totp;
    }

    /**
     * The SOCKS5 proxy the panel is reached through — its address and username, never its password —; null for none.
     *
     * @param array<string, mixed> $form
     */
    private static function proxy(array $form): ?string
    {
        $host = is_string($form['proxy_host'] ?? null) ? $form['proxy_host'] : '';
        if (($form['proxy_enabled'] ?? false) !== true || $host === '') {
            return null;
        }
        $address = (str_contains($host, ':') ? "[{$host}]" : $host) . ':' . (is_int($form['proxy_port'] ?? null) ? $form['proxy_port'] : '');
        $username = is_string($form['proxy_username'] ?? null) && $form['proxy_username'] !== '' ? ' · نام کاربری ' . Fmt::ltr($form['proxy_username']) : '';

        return Fmt::ltr($address) . $username;
    }

    /**
     * Its running services across all shops (what its capacity counts) and, of them, the open shop's.
     *
     * @param array<string, mixed> $server
     */
    private function active(Admin $admin, array $server): string
    {
        $counts = Json::part($server, 'counts');
        $all = (int) ($counts['active_subscriptions'] ?? 0);
        $here = (int) ($counts['shop_active_subscriptions'] ?? 0);
        $text = Fmt::number($all) . (is_int($server['capacity'] ?? null) ? ' از ' . Fmt::number($server['capacity']) : '');
        if ($all === $here) {
            return $text;
        }
        $shop = $admin->seat->shop();

        return $text . ' · ' . Fmt::number($here) . ' در «' . Fmt::e(Fmt::name((string) $this->shops->shop($shop)['name'])) . '» · ' . Fmt::number($all - $here) . ' در ' . ($shop->isMain() ? 'فروشگاه نماینده‌ها' : 'فروشگاه‌های دیگر');
    }
}
