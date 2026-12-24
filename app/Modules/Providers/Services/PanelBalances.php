<?php

declare(strict_types=1);

namespace App\Modules\Providers\Services;

use App\Modules\Providers\Contracts\HasBalance;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use Illuminate\Database\ConnectionInterface;

/**
 * What a panel says of the shop's account on it (HasBalance; «پنل سفارشی»'s «اعتبار پنل» today): the credit left,
 * in the panel's own words and currency, and whether an unpaid invoice blocks it. The 15-minute sync reads it
 * (Subscriptions\Tasks\SyncSubscriptionsTask) and keeps it on the server — `meta.panel_balance`: {available, blocked,
 * read_at} — for the owner; a blocked account sells nothing (ServerReadiness). A read that fails keeps the last one; a
 * panel with no balance to read keeps none.
 */
final class PanelBalances
{
    /** Where a server keeps it, in `meta`. */
    public const META = 'panel_balance';

    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * Read the server's balance from its panel and keep it — or keep none, for a panel without one to read (another
     * connector, a recipe without the request).
     *
     * @throws ProviderException the panel did not say: the last one read is kept
     */
    public function read(Server $server): void
    {
        $panel = $this->providers->forServer($server);
        $this->keep($server, $panel instanceof HasBalance ? $panel->balance() : null);
    }

    /**
     * What the server keeps of its panel's balance, as the admin API shows it; null for none.
     *
     * @return array{available: string|null, blocked: bool, read_at: string}|null
     */
    public static function of(Server $server): ?array
    {
        $kept = $server->meta[self::META] ?? null;
        if (!is_array($kept) || !is_string($kept['read_at'] ?? null)) {
            return null;
        }

        return [
            'available' => is_string($kept['available'] ?? null) ? $kept['available'] : null,
            'blocked' => ($kept['blocked'] ?? null) === true,
            'read_at' => $kept['read_at'],
        ];
    }

    /** Whether the panel last said an unpaid invoice blocks the shop's account there. */
    public static function blocked(Server $server): bool
    {
        return self::of($server)['blocked'] ?? false;
    }

    /**
     * Keep `$balance` on the server, or drop the one kept for null — written to the `meta` read under the row's lock,
     * so a form saved meanwhile keeps all it wrote; no save of the server (its `updated_at` stays), so one open meanwhile
     * is not refused (OpenedRow).
     *
     * @param array{available: string|null, blocked: bool}|null $balance
     */
    private function keep(Server $server, ?array $balance): void
    {
        if ($balance === null && !isset($server->meta[self::META])) {
            return;
        }
        $meta = $this->db->transaction(function () use ($server, $balance): ?array {
            $fresh = Server::query()->whereKey($server->id)->lockForUpdate()->first();
            if ($fresh === null) {
                return null;
            }
            $meta = $fresh->meta ?? [];
            unset($meta[self::META]);
            if ($balance !== null) {
                $meta[self::META] = $balance + ['read_at' => now()->toIso8601String()];
            }
            Server::withoutTimestamps(static fn() => $fresh->forceFill(['meta' => $meta])->save());

            return $meta;
        });
        if ($meta !== null) {
            $server->forceFill(['meta' => $meta])->syncOriginalAttribute('meta');
        }
    }
}
