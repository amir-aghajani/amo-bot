<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Servers;

use App\Modules\Providers\Enums\Delivery;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * How the servers' screens say a server and what its panel answered — the panel's words (servers.tsx, server-status.tsx,
 * probe-result.tsx, inbounds-card.tsx): its state in a dot and a word, a connection test's verdict with the host's
 * vitals, the inbounds on offer and the subscription server, an inbound's name and protocol.
 */
final class ServerWords
{
    /** Said of a server whose connector this installation lacks (driver(): null) — its form cannot be drawn. */
    public const NO_FORM = 'فرم تنظیمات این کانکتور در این نسخه در دسترس نیست.';

    /** Said of a server whose connector's panels have no inbounds (soldWhole()), as the panel's «اینباندها» card says it. */
    public const SOLD_WHOLE = 'پنل این سرور اینباند ندارد؛ کل سرور فروخته می‌شود و هر سرویس همه پروتکل‌های روشن پنل را می‌گیرد.';

    /** A server sold whole, in a word (a row of the list, a check's verdict). */
    public const WHOLE = 'کل سرور';

    /** The subscription links of a server delivering configs alone («تحویل سرویس»: «کانفیگ»): it sells without them. */
    public const LINKS_UNNEEDED = 'لازم نیست؛ «تحویل سرویس» این سرور «کانفیگ» است و مشتری کانفیگ‌ها را جدا می‌گیرد';

    /** The panel's core («هسته»), in a word. */
    private const CORE_STATES = ['running' => 'در حال اجرا', 'stopped' => 'متوقف', 'error' => 'خطا', 'unknown' => 'نامشخص'];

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
        foreach ((array) ($admin->api->get('/servers/drivers')['drivers'] ?? []) as $driver) {
            if (is_array($driver) && is_string($driver['key'] ?? null)) {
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
        return is_array($driver['traits'] ?? null) && ($driver['traits']['inbounds'] ?? null) === false;
    }

    /**
     * Whether connector `$driver` (driver()) reads a client's configs, so its servers may deliver them («تحویل سرویس»):
     * its description's `configs` (Capabilities::$configs).
     *
     * @param array<string, mixed>|null $driver
     */
    public static function givesConfigs(?array $driver): bool
    {
        return is_array($driver['traits'] ?? null) && ($driver['traits']['configs'] ?? null) === true;
    }

    /**
     * Why a panel on connector `$driver` serves no subscription links and what to do, in its connector's words (its
     * description's `no_links`: Capabilities::$noLinks); null for a connector that says nothing.
     *
     * @param array<string, mixed>|null $driver
     */
    public static function noLinks(?array $driver): ?string
    {
        $said = is_array($driver['traits'] ?? null) ? ($driver['traits']['no_links'] ?? null) : null;

        return is_string($said) && $said !== '' ? $said : null;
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
     * The chip's mark alone, for a button.
     *
     * @param array<string, mixed> $server
     */
    public static function dot(array $server): string
    {
        return explode(' ', self::status($server))[0];
    }

    /**
     * What a connection test found (ProbeResult): a verdict line, the host's vitals, the inbounds on offer — or, on a
     * connector without them (`$driver`, driver()), that the server is sold whole —, and whether subscription links are
     * served — what the customer gets then —, with what to do in the connector's words when they are not, and that a
     * server giving configs could deliver those instead; or, for a server delivering configs alone (`$delivery`, the
     * form's draft or the server's; null: the link's), that it needs none. Whether it gives configs is the probe's own
     * word on the server it tested (its `capabilities`), else `$configs` (the server's own), else its connector's
     * (givesConfigs(); unknown while it is not described): a server delivering configs that gives none is said to be
     * unsellable so. HTML lines; the panel's ProbeResult says the same.
     *
     * @param array<string, mixed> $probe
     * @param array<string, mixed>|null $driver
     * @return list<string>
     */
    public static function probe(array $probe, ?array $driver = null, ?Delivery $delivery = null, ?bool $configs = null): array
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
        $lines = ['✅ <b>اتصال برقرار شد</b> · ' . match (true) {
            self::soldWhole($driver) => self::WHOLE . ' فروخته می‌شود',
            $inbounds === null => 'اینباندها خوانده نشدند',
            default => Fmt::number(count($inbounds)) . ' اینباند (' . Fmt::number($enabled) . ' فعال)',
        }];

        $status = is_array($probe['status'] ?? null) ? $probe['status'] : null;
        if ($status !== null) {
            $core = is_string($status['core_name'] ?? null) && $status['core_name'] !== '' ? 'هسته ' . Fmt::ltr($status['core_name']) : 'هسته';
            $version = is_string($status['core_version'] ?? null) && $status['core_version'] !== '' ? ' ' . Fmt::ltr($status['core_version']) : '';
            $cpu = is_numeric($status['cpu_percent'] ?? null) ? Fmt::percent(round((float) $status['cpu_percent'])) : Fmt::NONE;
            $memory = Fmt::bytes((int) ($status['memory_used'] ?? 0)) . ((int) ($status['memory_total'] ?? 0) > 0 ? ' از ' . Fmt::bytes((int) $status['memory_total']) : '');
            $disk = (int) ($status['disk_total'] ?? 0) === 0 && (int) ($status['disk_used'] ?? 0) === 0 ? Fmt::NONE : Fmt::bytes((int) ($status['disk_used'] ?? 0)) . ((int) ($status['disk_total'] ?? 0) > 0 ? ' از ' . Fmt::bytes((int) $status['disk_total']) : '');
            $lines[] = $core . ': ' . Fmt::e(self::CORE_STATES[(string) ($status['core_state'] ?? 'unknown')] ?? 'نامشخص') . $version;
            $lines[] = Fmt::ltr('CPU') . ': ' . $cpu . ' · ' . Fmt::ltr('RAM') . ': ' . $memory . ' · دیسک: ' . $disk;
        }
        foreach (array_slice($inbounds ?? [], 0, self::PROBE_INBOUNDS) as $inbound) {
            $lines[] = (Json::on($inbound, 'enabled') ? '🟢 ' : '⏸ ') . Fmt::e(self::inboundName($inbound)) . ' · ' . self::protocol($inbound) . ' · ' . Fmt::number((int) ($inbound['client_count'] ?? 0)) . ' کلاینت';
        }
        if ($inbounds !== null && count($inbounds) > self::PROBE_INBOUNDS) {
            $lines[] = 'و ' . Fmt::number(count($inbounds) - self::PROBE_INBOUNDS) . ' اینباند دیگر…';
        }
        $advice = self::noLinks($driver);
        $probed = is_array($probe['capabilities'] ?? null) && is_bool($probe['capabilities']['configs'] ?? null) ? $probe['capabilities']['configs'] : null;
        $givesConfigs = $probed ?? $configs ?? ($driver === null ? null : self::givesConfigs($driver));
        $lines[] = match (true) {
            $delivery !== null && $delivery->configs() && $givesConfigs === false => '⚠️ پنل این سرور کانفیگ نمی‌دهد و با «تحویل سرویس» «' . Fmt::e($delivery->label()) . '» قابل فروش نیست.',
            $delivery !== null && !$delivery->link() => '📄 «تحویل سرویس» این سرور «کانفیگ» است: مشتری کانفیگ‌ها را جدا می‌گیرد و لینک اشتراک لازم نیست.',
            ($probe['serves_subscriptions'] ?? null) === true => "سرور اشتراک (\u{2068}Subscription\u{2069}) پنل فعال است؛ مشتری " . ($delivery === Delivery::Both ? 'لینک اشتراک و کانفیگ‌ها را' : 'لینک اشتراک') . ' می‌گیرد.',
            Json::on($probe, 'subscription_probed') => '⚠️ لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست.'
                . ($advice !== null ? ' ' . Fmt::e($advice) : '')
                // Another way to sell, where the server gives configs: «تحویل سرویس».
                . ($givesConfigs === true ? ' به جای آن می‌توانید «تحویل سرویس» را «کانفیگ» کنید.' : ''),
            default => "⚠️ وضعیت سرور اشتراک (\u{2068}Subscription\u{2069}) مشخص نشد؛ سرور را دوباره بررسی کنید.",
        };

        return $lines;
    }

    /**
     * An inbound as the admin knows it: its remark, else its tag.
     *
     * @param array<string, mixed> $inbound
     */
    public static function inboundName(array $inbound): string
    {
        $remark = is_string($inbound['remark'] ?? null) ? $inbound['remark'] : '';

        return $remark !== '' ? $remark : (string) ($inbound['tag'] ?? '');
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
