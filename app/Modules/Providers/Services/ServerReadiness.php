<?php

declare(strict_types=1);

namespace App\Modules\Providers\Services;

use App\Modules\Providers\Contracts\ShapedPerServer;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Enums\Delivery;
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

    /** Its services are frozen (Server::isFrozen()); its new purchases closed by the owner. Agents read both. */
    public const FROZEN = 'سرویس‌های این سرور متوقف شده‌اند؛ تا دوباره راه نیفتند، سرویس تازه‌ای روی آن ساخته نمی‌شود.';
    public const SALES_CLOSED = 'خرید تازه روی این سرور بسته است.';

    public function __construct(private readonly ProviderRegistry $providers) {}

    /** Why the server cannot take a new client now, in words; null when it can. */
    public function problem(Server $server): ?string
    {
        return $this->verdict($server)[1] ?? null;
    }

    /** Why nothing new is sold on the server now, in words (saleVerdict()); null while it is. */
    public function saleProblem(Server $server): ?string
    {
        return $this->saleVerdict($server)[1] ?? null;
    }

    /**
     * What keeps the server from being sold on now: that it can take no client (verdict()), else that the owner closed its
     * new purchases — no matter for what was paid before, nor for a service moved there, which ask problem() alone.
     *
     * @return array{Unsellable, string}|null
     */
    public function saleVerdict(Server $server): ?array
    {
        return $this->verdict($server) ?? ($server->sales_closed_at !== null ? [Unsellable::SalesClosed, self::SALES_CLOSED] : null);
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
            $server->isFrozen() => [Unsellable::Frozen, self::FROZEN],
            !$server->is_active => [Unsellable::SwitchedOff, 'سرور غیرفعال است.'],
            $delivery->link() && $server->serves_subscriptions === null => [Unsellable::Unchecked, 'سرور هنوز بررسی نشده است؛ تا معلوم نشود لینک اشتراک می‌دهد، به مشتری نشان داده نمی‌شود.'],
            $delivery->link() && !$server->servesSubscriptions() => [Unsellable::NoLinks, 'سرور لینک اشتراک نمی‌دهد؛ ' . self::noLinks($panel)],
            $delivery->configs() && !$panel->configs => [Unsellable::NoConfigs, self::noConfigs($panel)],
            // The server form's own refusal (Capabilities::$credentials), for a server saved before its connector lost them.
            $delivery->credentials() && !$panel->credentials => [Unsellable::NoCredentials, self::noCredentials($panel)],
            PanelBalances::blocked($server) => [Unsellable::Blocked, self::BLOCKED],
            !$server->hasCapacity() => [Unsellable::Full, 'ظرفیت سرور پر است.'],
            default => null,
        };
    }

    /**
     * What to do about a panel that serves no subscription links, in its connector's words (Capabilities::$noLinks) — a
     * connector whose panels always serve them says nothing but to check the server again —, and that a server may
     * deliver something else (instead()).
     */
    public static function noLinks(Capabilities $panel): string
    {
        $what = $panel->noLinks ?? 'سرور را دوباره بررسی کنید.';
        $instead = self::instead($panel->delivery, $panel->configs, $panel->credentials);

        return $instead === null ? $what : "{$what} به جای آن می‌توانید «تحویل سرویس» سرور را {$instead} کنید.";
    }

    /**
     * What a server whose panel serves no subscription links may hand over instead, in the form's words, of what it gives
     * (`$configs`, `$credentials`); null for nothing. Nothing either on a connector whose panels have no links at all
     * (linkless(), by `$own`: what its new servers deliver): its own sentence (Capabilities::$noLinks) says what to choose.
     */
    public static function instead(Delivery $own, bool $configs, bool $credentials): ?string
    {
        $others = self::linkless($own) ? [] : self::others($configs, $credentials);

        return $others === [] ? null : Persian::either($others);
    }

    /**
     * Why a server set to hand over configs cannot sell on a connector that gives none, and what to choose: the link —
     * or, on a panel without links, what it does give.
     */
    public static function noConfigs(Capabilities $panel): string
    {
        $instead = self::others($panel->configs, $panel->credentials);

        return !self::linkless($panel->delivery) || $instead === [] ? self::NO_CONFIGS : 'این اتصال کانفیگ نمی‌دهد؛ «تحویل سرویس» سرور را ' . Persian::either($instead) . ' کنید.';
    }

    /** The same for the username and password (ServerService::NO_CREDENTIALS), on a panel without links. */
    public static function noCredentials(Capabilities $panel): string
    {
        $instead = self::others($panel->configs, $panel->credentials);

        return !self::linkless($panel->delivery) || $instead === [] ? ServerService::NO_CREDENTIALS : 'این اتصال نام کاربری و رمز مشتری را نمی‌دهد؛ «تحویل سرویس» را ' . Persian::either($instead) . ' انتخاب کنید.';
    }

    /** Whether a connector's panels have no subscription links at all: its new servers start on another delivery (`$own`). */
    private static function linkless(Delivery $own): bool
    {
        return !$own->link();
    }

    /**
     * What a panel hands over besides the link, in the form's words.
     *
     * @return list<string>
     */
    private static function others(bool $configs, bool $credentials): array
    {
        return array_keys(array_filter(['«کانفیگ»' => $configs, '«نام کاربری و رمز»' => $credentials]));
    }
}
