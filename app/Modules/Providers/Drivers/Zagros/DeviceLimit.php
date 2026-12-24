<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Zagros;

use App\Modules\Providers\Support\Raw;

/**
 * Which of a Zagros user's two limits holds it to its plan's devices — the server's choice, for all its services:
 * - `ip_limit`, the source addresses it may connect from at once, across every core. The newest one past it is blocked
 *   for a while (15 minutes unless the panel says otherwise): it holds whatever the customer connects with, but a
 *   customer who moves from Wi-Fi to mobile data is a new address, and devices behind one address are one.
 * - `device_limit`, the devices (X-Device-ID or X-HWID) enrolled to read its subscription. It counts real devices, but
 *   is asked at the subscription route alone: an app that sends no id, and a browser, are refused there, while a config
 *   the customer holds connects from any number of devices.
 */
enum DeviceLimit: string
{
    case Ip = 'ip';
    case Hwid = 'hwid';
    case Both = 'both';

    /**
     * The two limits as every create and update writes them: the chosen with the plan's devices (0 for any number), the
     * other with 0 — never left out, which would keep the one a server's earlier choice wrote.
     *
     * @return array{ip_limit: int, device_limit: int}
     */
    public function fields(int $devices): array
    {
        $devices = max(0, $devices);

        return [
            'ip_limit' => $this === self::Hwid ? 0 : $devices,
            'device_limit' => $this === self::Ip ? 0 : $devices,
        ];
    }

    /**
     * The devices `$user` is held to: the chosen limit where it is set, else the other one, 0 for any number (Zagros
     * answers null); where both are chosen and set, the smaller, which is the one that holds. A limit that is there is
     * never hidden: a user the choice has not written yet — sold before the owner changed it, or made on the panel and
     * claimed or imported — has its devices in the other limit, and read as "any number" it would lose them at the shop's
     * next update, which writes what was read here. Null, the panel does not say, only for an answer that names neither.
     *
     * @param array<string, mixed> $user
     */
    public function of(array $user): ?int
    {
        $addresses = self::limit($user, 'ip_limit');
        $enrolled = self::limit($user, 'device_limit');

        if ($addresses === null && $enrolled === null) {
            return null;
        }
        $addresses ??= 0;
        $enrolled ??= 0;

        return match (true) {
            $addresses === 0 => $enrolled,
            $enrolled === 0, $this === self::Ip => $addresses,
            $this === self::Hwid => $enrolled,
            default => min($addresses, $enrolled),
        };
    }

    /** @param array<string, mixed> $user */
    private static function limit(array $user, string $field): ?int
    {
        return array_key_exists($field, $user) ? max(0, Raw::int($user, $field)) : null;
    }
}
