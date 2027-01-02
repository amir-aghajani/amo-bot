<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Servers;

use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Enums\Unsellable;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Messages;
use App\Support\Persian;

/**
 * How the servers' screens say a server and what its panel answered — the panel's words (servers.tsx, server-status.tsx,
 * probe-result.tsx, inbounds-card.tsx): its state in a dot and a word, a connection test's verdict with the host's
 * vitals, the inbounds on offer and the subscription server, an inbound's name and protocol; on a panel that sells fixed
 * packages, a package's terms and the shop's credit there.
 */
final class ServerWords
{
    /** Said of a server whose connector this installation lacks (driver(): null) — its form cannot be drawn. */
    public const NO_FORM = 'فرم تنظیمات این کانکتور در این نسخه در دسترس نیست.';

    /** Said of a server whose connector's panels have no inbounds (soldWhole()), as the panel's «اینباندها» card says it. */
    public const SOLD_WHOLE = 'پنل این سرور اینباند ندارد؛ کل سرور فروخته می‌شود و هر سرویس همه پروتکل‌های روشن پنل را می‌گیرد.';

    /** A server sold whole, in a word (a row of the list, a check's verdict). */
    public const WHOLE = 'کل سرور';

    /** What a server whose panel holds no client to a traffic limit (noQuota()) takes, on its page. */
    public const NO_QUOTA = 'پنل این سرور حجم را محدود نمی‌کند: فقط پلن با حجم نامحدود روی آن فروخته و تمدید می‌شود و فقط سرویس با حجم نامحدود به آن منتقل می‌شود. این سرور حجم اضافه، اکانت تست و سرویس دلخواه ندارد.';

    /** A server whose panel sells fixed packages (sellsPackages()), in a word: what its page lists for sale. */
    public const PACKAGES = '📦 پکیج‌ها';

    /** The inbounds a test lists at most; «و … اینباند دیگر» after them. */
    private const PROBE_INBOUNDS = 6;

    /**
     * The server whose pages are open: the one `$args` names, else the one last opened (ServerScreen).
     *
     * @param list<string> $args
     */
    public static function current(Admin $admin, array $args): int
    {
        $id = isset($args[0]) && ctype_digit($args[0]) ? (int) $args[0] : 0;

        return $id > 0 ? $id : (int) ($admin->state(ServerScreen::ID)['id'] ?? 0);
    }

    /**
     * Server `$id`'s pages are the open ones now (current()'s fallback): another server's connection test is not kept
     * for its card.
     */
    public static function opened(Admin $admin, int $id): void
    {
        if ((int) ($admin->state(ServerScreen::ID)['id'] ?? 0) !== $id) {
            $admin->remember(ServerScreen::ID, ['id' => $id, 'probe' => null]);
        }
    }

    /**
     * The connector `$key` as GET /servers/drivers describes it; null while this installation lacks it.
     *
     * @return array<string, mixed>|null
     */
    public static function driver(Admin $admin, string $key): ?array
    {
        return self::drivers($admin)[$key] ?? null;
    }

    /**
     * Every connector GET /servers/drivers describes, by key: a list's one read for all its rows.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function drivers(Admin $admin): array
    {
        $drivers = [];
        foreach (Json::rows($admin->api->get('/servers/drivers'), 'drivers') as $driver) {
            if (is_string($driver['key'] ?? null)) {
                $drivers[$driver['key']] = $driver;
            }
        }

        return $drivers;
    }

    /**
     * Whether a server on connector `$driver` (driver()) is sold whole: its description says its panels have no inbounds
     * (`inbounds` false) — said only once it says so; a connector not described is one with inbounds.
     *
     * @param array<string, mixed>|null $driver
     */
    public static function soldWhole(?array $driver): bool
    {
        return (Json::part($driver ?? [], 'traits')['inbounds'] ?? null) === false;
    }

    /**
     * Whether server `$server` (as GET /servers/{id} has it) sells its panel's fixed packages: its own capabilities'
     * `packages` — a custom panel's are its recipe's, never its connector's.
     *
     * @param array<string, mixed> $server
     */
    public static function sellsPackages(array $server): bool
    {
        return Json::on(Json::part($server, 'capabilities'), 'packages');
    }

    /**
     * Whether the server's panel holds no client to a traffic limit (its capabilities' `no_quota`): its services are of
     * unlimited traffic, and none is added to them.
     *
     * @param array<string, mixed> $server
     */
    public static function noQuota(array $server): bool
    {
        return Json::on(Json::part($server, 'capabilities'), 'no_quota');
    }

    /**
     * Whether the package server's panel adds days to a service (its capabilities' `add_days`): the one thing given to
     * its services on top.
     *
     * @param array<string, mixed> $server
     */
    public static function addsDays(array $server): bool
    {
        return Json::on(Json::part($server, 'capabilities'), 'add_days');
    }

    /**
     * Whether the server's panel gives the username and password its customers sign in with (its capabilities'
     * `credentials`), so it may deliver them («تحویل سرویس»).
     *
     * @param array<string, mixed> $server
     */
    public static function givesCredentials(array $server): bool
    {
        return Json::on(Json::part($server, 'capabilities'), 'credentials');
    }

    /**
     * The subscription links of a server delivering none («تحویل سرویس»: «کانفیگ» or «نام کاربری و رمز»): it sells
     * without them.
     */
    public static function linksUnneeded(Delivery $delivery): string
    {
        return 'لازم نیست؛ «تحویل سرویس» این سرور «' . $delivery->label() . '» است و مشتری ' . ($delivery->credentials() ? 'نام کاربری و رمز را' : 'کانفیگ‌ها را جدا') . ' می‌گیرد';
    }

    /**
     * A package's terms as the panel sells it (an inbound's `package`): its traffic, days and devices — «۳۰ گیگابایت ·
     * ۳۰ روز · ۲ کاربر» —, plain text; '' for an inbound that is no package.
     *
     * @param array<string, mixed> $inbound
     */
    public static function packageTerms(array $inbound): string
    {
        $package = Json::part($inbound, 'package');
        if ($package === []) {
            return '';
        }

        return implode(' · ', [
            Messages::traffic((int) ($package['total_bytes'] ?? 0)),
            Persian::number((int) ($package['days'] ?? 0)) . ' روز',
            ((int) ($package['ip_limit'] ?? 0)) > 0 ? Messages::devices((int) $package['ip_limit']) : 'کاربر نامحدود',
        ]);
    }

    /**
     * The shop's credit on a package panel as the sync last read it (the server's `panel_balance`), HTML: what is left in
     * the panel's own words — its own number and currency, never Toman —, blocked or not, and when it was read; null for
     * none read (a panel without the «اعتبار پنل» request, or not read yet). The blocked word is left out where
     * `$reason` (why the server sells nothing, said over the card) is that already (ServerReadiness::BLOCKED).
     *
     * @param array<string, mixed> $server
     */
    public static function balance(array $server, ?string $reason): ?string
    {
        $balance = Json::part($server, 'panel_balance');
        if ($balance === []) {
            return null;
        }
        $parts = [];
        if (is_string($balance['available'] ?? null) && $balance['available'] !== '') {
            $parts[] = Fmt::ltr($balance['available']);
        }
        if (Json::on($balance, 'blocked') && !str_contains((string) $reason, ServerReadiness::BLOCKED)) {
            $parts[] = '⛔️ حساب فروشگاه در پنل مسدود است';
        }
        $parts[] = 'خوانده‌شده ' . Fmt::date(Json::text($balance, 'read_at'), true);

        return implode(' · ', $parts);
    }

    /**
     * Why a panel on connector `$driver` serves no subscription links and what to do, in its connector's words (its
     * description's `no_links`: Capabilities::$noLinks); null for a connector that says nothing.
     *
     * @param array<string, mixed>|null $driver
     */
    public static function noLinks(?array $driver): ?string
    {
        return Json::text(Json::part($driver ?? [], 'traits'), 'no_links');
    }

    /**
     * What a new server on connector `$driver` delivers until its owner chooses (Capabilities::$delivery): what its
     * described form starts «تحویل سرویس» on; the link for a connector not described.
     *
     * @param array<string, mixed>|null $driver
     */
    private static function ownDelivery(?array $driver): Delivery
    {
        foreach (Json::rows($driver ?? [], 'fields') as $field) {
            if (($field['name'] ?? null) === 'delivery') {
                return Delivery::of($field['default'] ?? null);
            }
        }

        return Delivery::Subscription;
    }

    /**
     * A server's connection as it stands (serverStatus()): `inactive` (switched off), `failed` (its last contact failed),
     * `active` (it answered), `pending` (not checked yet).
     *
     * @param array<string, mixed> $server
     */
    public static function state(array $server): string
    {
        return match (true) {
            ($server['is_active'] ?? false) !== true => 'inactive',
            ($server['last_error'] ?? null) !== null => 'failed',
            ($server['last_checked_at'] ?? null) !== null => 'active',
            default => 'pending',
        };
    }

    /**
     * A server's connection as a chip: «🟢 متصل», «🔴 خطا در اتصال», «🟡 بررسی نشده», «⏸ غیرفعال».
     *
     * @param array<string, mixed> $server
     */
    public static function status(array $server): string
    {
        return match (self::state($server)) {
            'inactive' => Words::INACTIVE,
            'failed' => Words::FAILED . ' در اتصال',
            'active' => '🟢 متصل',
            default => '🟡 بررسی نشده',
        };
    }

    /**
     * Whether the server sells nothing now by the owner's own word alone: its new purchases closed, or its services
     * frozen.
     *
     * @param array<string, mixed> $server
     */
    public static function heldByOwner(array $server): bool
    {
        return in_array($server['unsellable_code'] ?? null, [Unsellable::Frozen->value, Unsellable::SalesClosed->value], true);
    }

    /**
     * What the owner holds on the server (ServerStatesScreen), in one line: «❄️ سرویس‌ها متوقف», or «⛔️ خرید و تمدید بسته»;
     * null while nothing is.
     *
     * @param array<string, mixed> $server
     */
    public static function held(array $server): ?string
    {
        $closed = array_filter([
            ($server['sales_closed_at'] ?? null) === null ? null : 'خرید',
            ($server['renewals_closed_at'] ?? null) === null ? null : 'تمدید',
        ]);

        return match (true) {
            ($server['frozen_at'] ?? null) !== null => '❄️ سرویس‌ها متوقف · از ' . Fmt::date(Json::text($server, 'frozen_at'), true),
            $closed !== [] => '⛔️ ' . implode(' و ', $closed) . ' بسته',
            default => null,
        };
    }

    /**
     * The mark alone, for a button: of what the owner holds on the server, else the chip's — a server that failed keeps
     * the chip's whatever is held.
     *
     * @param array<string, mixed> $server
     */
    public static function dot(array $server): string
    {
        $held = self::state($server) === 'failed' ? null : self::held($server);

        return explode(' ', $held ?? self::status($server))[0];
    }

    /**
     * What a connection test found (ProbeResult): a verdict line, the host's vitals, the inbounds on offer (a package
     * panel's packages with their terms) — or, on a server without them (the probe's word, else `$driver`'s: driver()),
     * that it is sold whole —, and whether subscription links are served — what the customer gets then —, with what to do
     * in the connector's words when they are not, and what it could deliver instead (ServerReadiness::instead()); or, for
     * a server delivering no link (`$delivery`, the form's draft or the server's; null: the link's), that it needs none.
     * Whether it gives configs, and the username and password, is the probe's own word on the server it tested (its
     * `capabilities`), else `$configs` and `$credentials` (the server's own), else its connector's (its traits; unknown
     * while it is not described): a server whose panel does not give what it delivers is said to be unsellable so. HTML
     * lines; the panel's ProbeResult says the same.
     *
     * @param array<string, mixed> $probe
     * @param array<string, mixed>|null $driver
     * @return list<string>
     */
    public static function probe(array $probe, ?array $driver = null, ?Delivery $delivery = null, ?bool $configs = null, ?bool $credentials = null): array
    {
        if (($probe['ok'] ?? false) !== true) {
            $lines = ['❌ <b>اتصال برقرار نشد</b>', Fmt::e(is_string($probe['error'] ?? null) ? $probe['error'] : '')];
            if (is_string($probe['error_detail'] ?? null) && $probe['error_detail'] !== '') {
                $lines[] = Fmt::code($probe['error_detail']);
            }

            return $lines;
        }

        $inbounds = is_array($probe['inbounds'] ?? null) ? array_values(array_filter($probe['inbounds'], is_array(...))) : null;
        $enabled = $inbounds === null ? 0 : count(array_filter($inbounds, static fn(array $inbound): bool => Json::on($inbound, 'enabled')));
        // The probe's own word on the server it tested first, then its connector's.
        $can = Json::part($probe, 'capabilities');
        $noun = self::sellsPackages($probe) ? 'پکیج' : 'اینباند';
        $lines = ['✅ <b>اتصال برقرار شد</b> · ' . match (true) {
            is_bool($can['inbounds'] ?? null) ? !$can['inbounds'] : self::soldWhole($driver) => self::WHOLE . ' فروخته می‌شود',
            $inbounds === null => "{$noun}‌ها خوانده نشدند",
            default => Fmt::number(count($inbounds)) . " {$noun} (" . Fmt::number($enabled) . ' فعال)',
        }];

        $status = Json::object($probe, 'status');
        if ($status !== null) {
            $core = is_string($status['core_name'] ?? null) && $status['core_name'] !== '' ? 'هسته ' . Fmt::ltr($status['core_name']) : 'هسته';
            $version = is_string($status['core_version'] ?? null) && $status['core_version'] !== '' ? ' ' . Fmt::ltr($status['core_version']) : '';
            $cpu = is_numeric($status['cpu_percent'] ?? null) ? Fmt::percent(round((float) $status['cpu_percent'])) : Fmt::NONE;
            $memory = Fmt::bytes((int) ($status['memory_used'] ?? 0)) . ((int) ($status['memory_total'] ?? 0) > 0 ? ' از ' . Fmt::bytes((int) $status['memory_total']) : '');
            $disk = (int) ($status['disk_total'] ?? 0) === 0 && (int) ($status['disk_used'] ?? 0) === 0 ? Fmt::NONE : Fmt::bytes((int) ($status['disk_used'] ?? 0)) . ((int) ($status['disk_total'] ?? 0) > 0 ? ' از ' . Fmt::bytes((int) $status['disk_total']) : '');
            $lines[] = $core . ': ' . Fmt::e((CoreState::tryFrom((string) ($status['core_state'] ?? '')) ?? CoreState::Unknown)->label()) . $version;
            $lines[] = Fmt::ltr('CPU') . ': ' . $cpu . ' · ' . Fmt::ltr('RAM') . ': ' . $memory . ' · دیسک: ' . $disk;
        }
        foreach (array_slice($inbounds ?? [], 0, self::PROBE_INBOUNDS) as $inbound) {
            // A package's terms in place of a protocol: what a plan sold on it must equal.
            $terms = self::packageTerms($inbound);
            $lines[] = (Json::on($inbound, 'enabled') ? '🟢 ' : '⏸ ') . Fmt::e(self::inboundName($inbound)) . ' · '
                . ($terms !== '' ? $terms : self::protocol($inbound) . ' · ' . Fmt::number((int) ($inbound['client_count'] ?? 0)) . ' کلاینت');
        }
        if ($inbounds !== null && count($inbounds) > self::PROBE_INBOUNDS) {
            $lines[] = 'و ' . Fmt::number(count($inbounds) - self::PROBE_INBOUNDS) . " {$noun} دیگر…";
        }
        $advice = self::noLinks($driver);
        $traits = $driver === null ? null : Json::part($driver, 'traits');
        $givesConfigs = is_bool($can['configs'] ?? null) ? $can['configs'] : $configs ?? ($traits === null ? null : Json::on($traits, 'configs'));
        $givesCredentials = $can !== [] ? self::givesCredentials($probe) : $credentials ?? ($traits === null ? null : Json::on($traits, 'credentials'));
        $instead = ServerReadiness::instead(self::ownDelivery($driver), $givesConfigs === true, $givesCredentials === true);
        $lines[] = match (true) {
            $delivery !== null && $delivery->configs() && $givesConfigs === false => '⚠️ پنل این سرور کانفیگ نمی‌دهد و با «تحویل سرویس» «' . Fmt::e($delivery->label()) . '» قابل فروش نیست.',
            $delivery !== null && $delivery->credentials() && $givesCredentials === false => '⚠️ پنل این سرور نام کاربری و رمز مشتری را نمی‌دهد و با «تحویل سرویس» «' . Fmt::e($delivery->label()) . '» قابل فروش نیست.',
            $delivery !== null && !$delivery->link() => ($delivery->credentials() ? '🔐 مشتری نام کاربری و رمز را می‌گیرد' : '📄 مشتری کانفیگ‌های کلاینت را جدا می‌گیرد') . '؛ لینک اشتراک لازم نیست.',
            ($probe['serves_subscriptions'] ?? null) === true => "سرور اشتراک (\u{2068}Subscription\u{2069}) پنل فعال است؛ مشتری " . match ($delivery) {
                Delivery::Both => 'لینک اشتراک و کانفیگ‌ها',
                Delivery::SubscriptionCredentials => 'لینک اشتراک و نام کاربری و رمز',
                default => 'لینک اشتراک',
            } . ' را می‌گیرد.',
            Json::on($probe, 'subscription_probed') => '⚠️ لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست.'
                . ($advice !== null ? ' ' . Fmt::e($advice) : '')
                // Another way to sell, with what the server gives besides: «تحویل سرویس».
                . ($instead !== null ? " به جای آن می‌توانید «تحویل سرویس» را {$instead} کنید." : ''),
            default => "⚠️ وضعیت سرور اشتراک (\u{2068}Subscription\u{2069}) مشخص نشد؛ سرور را دوباره بررسی کنید.",
        };

        return $lines;
    }

    /**
     * An inbound (or a package) as the admin knows it — its remark, else its tag —, a Latin name set apart so its line
     * keeps the Persian order (Fmt::name(); plain text).
     *
     * @param array<string, mixed> $inbound
     */
    public static function inboundName(array $inbound): string
    {
        return Fmt::name(Json::text($inbound, 'remark') ?? Json::text($inbound, 'tag'));
    }

    /**
     * An inbound's protocol, its transport, its security and port («vless/tcp+reality :443»), isolated left to right; «—»
     * for a group with none (PasarGuard).
     *
     * @param array<string, mixed> $inbound
     */
    public static function protocol(array $inbound): string
    {
        if (!is_string($inbound['protocol'] ?? null)) {
            return Fmt::NONE;
        }
        $text = $inbound['protocol']
            . (is_string($inbound['network'] ?? null) && $inbound['network'] !== '' ? '/' . $inbound['network'] : '')
            . (is_string($inbound['security'] ?? null) && !in_array($inbound['security'], ['', 'none'], true) ? '+' . $inbound['security'] : '')
            . (is_int($inbound['port'] ?? null) ? ' :' . $inbound['port'] : '');

        return Fmt::ltr($text);
    }
}
