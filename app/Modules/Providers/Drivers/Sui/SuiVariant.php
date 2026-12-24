<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Sui;

use App\Modules\Providers\Exceptions\ProviderException;

/**
 * Which panel SuiClient and SuiProvider speak to, by the few things a panel built on S-UI does otherwise: its name in
 * messages, its version floor, what tells it from S-UI, the protocols it adds and the links it writes. As it stands it
 * is S-UI itself; a panel built on it extends this (F-UI: FuiVariant).
 */
class SuiVariant
{
    /** What the panel calls itself: in messages, the log and hints. */
    public function name(): string
    {
        return 'S-UI';
    }

    /** The oldest release the shop works with: before S-UI's 1.6.8, a client saved on several inbounds failed (#1326). */
    public function floor(): string
    {
        return '1.6.8';
    }

    /**
     * What the connection test holds the panel to: S-UI, its version alone, and its settings are not asked. A panel built on
     * it may ask them, to tell itself from S-UI (FuiVariant).
     *
     * @param \Closure(): string $version Asks the panel's version
     * @param \Closure(): array<string, mixed> $settings Asks the panel's settings
     * @throws ProviderException
     */
    public function check(\Closure $version, \Closure $settings): void
    {
        $this->holdToFloor($version());
    }

    /**
     * A version as the panel reports it held to the floor; one it does not say, or that is no version, is refused too.
     *
     * @throws SuiApiException
     */
    protected function holdToFloor(string $version): void
    {
        if (preg_match('/^v?(\d+(?:\.\d+){2,3})/', $version, $number) !== 1 || version_compare($number[1], $this->floor(), '<')) {
            throw $this->tooOld($version);
        }
    }

    /** The refusal of a panel below the floor (`$version` as it reports it; '' when it does not say). */
    protected function tooOld(string $version): SuiApiException
    {
        return SuiApiException::tooOld($version);
    }

    /**
     * Fresh credentials for every protocol of the panel, for the client `$name`.
     *
     * @return array<string, array<string, string|int>>
     */
    public function credentials(string $name): array
    {
        return SuiConfig::fresh($name);
    }

    /**
     * The credentials a change of the client `$name` sends back: as the panel has them, unless its protocols need more.
     *
     * @param array<mixed> $config
     * @return array<mixed>
     */
    public function completed(array $config, string $name): array
    {
        return $config;
    }

    /**
     * Whether an inbound of the panel's list takes clients: those it lists `users` on, an empty list too.
     *
     * @param array<string, mixed> $inbound
     */
    public function takesClients(array $inbound): bool
    {
        return array_key_exists('users', $inbound);
    }

    /** A link on a client's row as the customer is given it. */
    public function config(string $uri): string
    {
        return $uri;
    }
}
