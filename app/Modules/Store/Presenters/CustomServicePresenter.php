<?php

declare(strict_types=1);

namespace App\Modules\Store\Presenters;

use App\Modules\Catalog\Enums\CustomQuantity;
use App\Modules\Catalog\Services\CustomServices;
use App\Modules\Providers\Models\Server;

/**
 * «سرویس دلخواه» as a website shows it before a customer builds one: whether it is offered now, each quantity's tiers,
 * bounds and buttons, the devices a built service gets, and the servers it is built on (by name, never their address).
 * While it is not offered — switched off, in an agent's shop, or its tiers' currency without a usable rate (why, then:
 * `paused`) — no prices or buttons show; they do while only no server can take it now: a service is renewed by them.
 */
final class CustomServicePresenter
{
    /**
     * `$paused` is why the builder is not offered for its currency (Store\Services\CustomerCheckout::builderPaused()),
     * said only while it is not.
     *
     * @return array{offered: bool, traffic: array{tiers: list<array{from: int, price: string}>, min: int, max: int, options: list<int>}, days: array{tiers: list<array{from: int, price: string}>, min: int, max: int, options: list<int>}, devices: int, servers: list<array{id: int, name: string}>, paused: string|null}
     */
    public static function offer(CustomServices $custom, ?string $paused = null): array
    {
        $servers = $custom->servers();
        $offered = $servers !== [];
        $priced = $offered || $custom->renews();

        return [
            'offered' => $offered,
            'traffic' => self::quantity($custom, CustomQuantity::Traffic, $priced),
            'days' => self::quantity($custom, CustomQuantity::Days, $priced),
            'devices' => $custom->devices(),
            'servers' => array_map(static fn(Server $server): array => ['id' => $server->id, 'name' => $server->name], $servers),
            'paused' => $offered ? null : $paused,
        ];
    }

    /**
     * A quantity's tiers, bounds and buttons; no tiers or buttons unless it is `$priced` for anyone now.
     *
     * @return array{tiers: list<array{from: int, price: string}>, min: int, max: int, options: list<int>}
     */
    private static function quantity(CustomServices $custom, CustomQuantity $quantity, bool $priced): array
    {
        [$least, $most] = $custom->bounds($quantity);

        return ['tiers' => $priced ? $custom->tiers($quantity)->tiers : [], 'min' => $least, 'max' => $most, 'options' => $priced ? $custom->options($quantity) : []];
    }
}
