<?php

declare(strict_types=1);

namespace App\Modules\Providers\Services;

use App\Modules\Providers\Contracts\ShapedPerServer;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Enums\Unsellable;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Support\Persian;

/**
 * Whether a server can take a new client right now, and if not, why (worded for the owner): its connector is installed
 * and has nothing against it (a connector shaped per server, ShapedPerServer::problemOf()), it is switched on, it can
 * hand over what it delivers («تحویل سرویس», Server::delivery()) — the subscription link: its panel serves them (a server
 * never checked is not known to); configs, a username and password: its connector gives them —, the shop's account on
 * its panel is not blocked (PanelBalances), and it has room. The servers screen shows the reason; a sale and a move are
 * refused with it. A plan entry's own rule (something sellable on it) is Catalog\Services\ServerSelector's.
 */
final class ServerReadiness
{
    /** A server whose connector this installation does not have: nothing here can talk to its panel. */
    public const NO_CONNECTOR = 'کانکتور این سرور در این نصب وجود ندارد.';

    /** A server delivering configs on a connector that gives none. */
    public const NO_CONFIGS = 'این اتصال کانفیگ نمی‌دهد؛ «تحویل سرویس» سرور را «لینک اشتراک» کنید.';

    /** The panel last said an unpaid invoice blocks the shop's account there (PanelBalances::blocked()). */
    public const BLOCKED = 'حساب فروشگاه در پنل مسدود است (صورتحساب پرداخت‌نشده).';

    public function __construct(private readonly ProviderRegistry $providers) {}

    /** Why the server cannot take a new client now, in words; null when it can. */
    public function problem(Server $server): ?string
    {
        return $this->verdict($server)[1] ?? null;
    }

    /**
     * What keeps the server from taking a new client now, and its words for the owner; null when it can.
     *
     * @return array{Unsellable, string}|null
     */
    public function verdict(Server $server): ?array
    {
        $driver = $this->providers->find($server->driver);
        if ($driver === null) {
            return [Unsellable::NoConnector, self::NO_CONNECTOR];
        }
        $own = $driver instanceof ShapedPerServer ? $driver->problemOf($server) : null;
        $delivery = $server->delivery();
        $panel = $this->providers->capabilities($server);

        return match (true) {
            $own !== null => [Unsellable::Connector, $own],
            !$server->is_active => [Unsellable::SwitchedOff, 'سرور غیرفعال است.'],
            $delivery->link() && $server->serves_subscriptions === null => [Unsellable::Unchecked, 'سرور هنوز بررسی نشده است؛ تا معلوم نشود لینک اشتراک می‌دهد، به مشتری نشان داده نمی‌شود.'],
            $delivery->link() && !$server->servesSubscriptions() => [Unsellable::NoLinks, 'سرور لینک اشتراک نمی‌دهد؛ ' . self::noLinks($panel)],
            $delivery->configs() && !$panel->configs => [Unsellable::NoConfigs, self::NO_CONFIGS],
            // The server form's own refusal (Capabilities::$credentials), for a server saved before its connector lost them.
            $delivery->credentials() && !$panel->credentials => [Unsellable::NoCredentials, ServerService::NO_CREDENTIALS],
            PanelBalances::blocked($server) => [Unsellable::Blocked, self::BLOCKED],
            !$server->hasCapacity() => [Unsellable::Full, 'ظرفیت سرور پر است.'],
            default => null,
        };
    }

    /**
     * What to do about a panel that serves no subscription links, in its connector's words (Capabilities::$noLinks) — a
     * connector whose panels always serve them says nothing but to check the server again —, and that a server may
     * deliver configs, or the username and password, instead when its connector gives them.
     */
    public static function noLinks(Capabilities $panel): string
    {
        $what = $panel->noLinks ?? 'سرور را دوباره بررسی کنید.';
        $instead = array_keys(array_filter(['«کانفیگ»' => $panel->configs, '«نام کاربری و رمز»' => $panel->credentials]));

        return $instead === [] ? $what : $what . ' به جای آن می‌توانید «تحویل سرویس» سرور را ' . Persian::either($instead) . ' کنید.';
    }
}
