<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Exceptions\ProviderException;

/**
 * The client of a «پنل سفارشی» server whose recipe is none the check would take (missing, or kept by an older shop):
 * nothing can be asked of its panel, and every call says so in the owner's words — but a claim by link, which finds no
 * client on any custom server. Such a server does not sell either (CustomDriver::problemOf()).
 */
final class UnreadyProvider implements ProviderInterface
{
    public function testConnection(): void
    {
        throw self::unready();
    }

    public function status(): PanelStatus
    {
        throw self::unready();
    }

    public function listInbounds(): array
    {
        return [];
    }

    public function servesSubscriptions(): bool
    {
        throw self::unready();
    }

    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        throw self::unready();
    }

    public function updateClient(ClientSpec $spec): ClientInfo
    {
        throw self::unready();
    }

    public function rotateClientCredentials(string $name): ClientInfo
    {
        throw self::unready();
    }

    public function setClientEnabled(string $name, bool $enabled): void
    {
        throw self::unready();
    }

    public function deleteClient(string $name): void
    {
        throw self::unready();
    }

    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        throw self::unready();
    }

    public function listClients(): array
    {
        throw self::unready();
    }

    /** No client: a custom panel finds none by a link, ready or not (CustomProvider::findClientByLink()). */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        return null;
    }

    public function resetClientTraffic(string $name): void
    {
        throw self::unready();
    }

    public function configsOf(string $name): array
    {
        throw self::unready();
    }

    private static function unready(): ProviderException
    {
        return (new ProviderException(CustomDriver::INCOMPLETE))->beforeWrite();
    }
}
