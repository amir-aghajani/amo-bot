<?php

declare(strict_types=1);

namespace App\Modules\Backups;

use App\Modules\Backups\Contracts\AgentTraffic;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;

/**
 * A shop's «پرداخت به ازای مصرف» services (Metering\Services\Meter) over its restore. The restore takes the wallets, the
 * charges and the services' rows back to the file's; the agent's traffic (the owner's: BackupTables::OWNER) and the
 * panels stay as they are now. A client of such a service has no quota and no end: only its row keeps it from running for
 * nobody, and one count of its panel is drawn from the agent's traffic once. So:
 * - a service the file does not bring back (sold since) goes with the money paid for it: its client is written down to be
 *   removed (`migration_leftovers`, Subscriptions\Services\ServerMigrations), what it used and the agent's traffic had
 *   not given drawn;
 * - one it brings back that the shop has now stays on the client it has now, moved since or not, and goes on from what the
 *   agent's traffic gave for it by now: what it used since the backup is neither drawn nor charged again, but the last of
 *   it, not drawn yet (under Meter::DRAW_EVERY_BYTES), which is metered again;
 * - one it brings back that the shop has no more was drawn for to the end as it went (deleted, or left out by an earlier
 *   restore): what the file has open of it is given. It comes back removed when its client waits to be — the file does not
 *   say what was drawn for it since, the state kept from just before that restore neither, a minute's reading later —, or
 *   another service has it now; and so does a service sold for a term whose name one of these took. Else it finds its
 *   client gone from its panel.
 * What was open at the backup and drawn since is written on a charge of no money (`pool_bytes`), as the meter's own draws are.
 *
 * Read before the shop's rows go (read()), each service's row put right as it goes in (incoming()), the rest once the
 * file's rows are in (carryOver()): sets of rows, never a statement a service.
 *
 * A service as it is now — its PLACE, its panel's count last metered, and `open`, the bytes metered that the agent's
 * traffic has not given yet:
 *
 * @phpstan-type Service array{place: array<string, mixed>, status: string, state: array<string, mixed>, counter: int, open: int}
 */
final readonly class ShopMeters
{
    /** How many services one statement names. */
    private const BATCH = 100;

    /** Subscriptions\Enums\SubscriptionStatus's deleted, as the column keeps it: its client is not on its panel. */
    private const GONE = 'deleted';

    /**
     * Where a service is and what its panel last said of it, and what its customer is handed of it there: together every
     * column a move writes (ProvisioningService::move()) but its counter's (carryOver()) — a move of it cut short among
     * them: one of the file's, finished since, would be finished again and its meter put back.
     */
    private const PLACE = ['server_id', 'remote_name', 'prior_used_bytes', 'upload_bytes', 'download_bytes', 'last_synced_at', 'meter_panel_off', 'moving'];
    private const HANDED = ['subscription_url', 'configs', 'credentials'];

    /** What says a service is on its panel, or gone from it since when. */
    private const STATE = ['status', 'disabled_at', 'ended_at'];

    /**
     * @param array<int, Service> $services The metered services as they are now, by id
     * @param array<int, array<string, mixed>> $moved Those on another client in the file: what they are HANDED now, by id
     * @param array<string, bool> $taken The clients (client()) another service has now than the file, one of the two metered: true when it stays by it
     * @param array<string, int|null> $waiting The clients waiting to be removed: the service each was, while it lasts
     * @param array<int, string> $file The metered services of the file: their clients, by id
     */
    private function __construct(
        private Connection $db,
        private int $shop,
        private array $services,
        private array $moved,
        private array $taken,
        private array $waiting,
        private array $file,
    ) {}

    /**
     * The metered services of the shop of bot `$shop` as they are now, beside those of the file (`$file`: their clients,
     * by id). In the restore's transaction their rows are locked, so none is sold, moved or charged before the restore is
     * through.
     *
     * @param array<int, string> $file
     */
    public static function read(Connection $db, int $shop, array $file): self
    {
        $rows = $db->table('subscriptions')->where('bot_id', $shop)->where('metered', true)->orderBy('id')->lockForUpdate()
            ->get(['id', ...self::PLACE, ...self::STATE, 'meter_counter_bytes', 'meter_billed_bytes', 'meter_unbilled_bytes']);
        $given = self::given($db, $shop);
        $services = $taken = $elsewhere = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $services[$id] = [
                'place' => array_intersect_key((array) $row, array_flip(self::PLACE)),
                'status' => (string) $row->status,
                'state' => array_intersect_key((array) $row, array_flip(self::STATE)),
                'counter' => (int) $row->meter_counter_bytes,
                'open' => max(0, (int) $row->meter_billed_bytes + (int) $row->meter_unbilled_bytes - ($given[$id] ?? 0)),
            ];
            $client = self::client($row->server_id, $row->remote_name);
            $taken[$client] = isset($file[$id]);
            if (isset($file[$id]) && $file[$id] !== $client) {
                $elsewhere[] = $id;
            }
        }

        $moved = [];
        foreach (array_chunk($elsewhere, self::BATCH) as $ids) {
            foreach ($db->table('subscriptions')->whereIn('id', $ids)->get(['id', ...self::HANDED]) as $row) {
                $moved[(int) $row->id] = array_diff_key((array) $row, ['id' => true]);
            }
        }

        // The clients of the metered services the shop has no more: one sold for a term may have the name now.
        $gone = array_fill_keys(array_diff_key($file, $services), true);
        foreach (array_chunk(array_keys($gone), self::BATCH) as $clients) {
            $names = array_map(static fn(string $client): string => explode('/', $client, 2)[1], $clients);
            foreach ($db->table('subscriptions')->where('bot_id', $shop)->where('metered', false)->whereIn('remote_name', $names)->get(['server_id', 'remote_name']) as $row) {
                $client = self::client($row->server_id, $row->remote_name);
                if (isset($gone[$client])) {
                    $taken[$client] = false;
                }
            }
        }

        $waiting = [];
        foreach ($db->table('migration_leftovers')->whereNull('removed_at')->orderBy('id')->get(['server_id', 'remote_name', 'subscription_id']) as $row) {
            $waiting[self::client($row->server_id, $row->remote_name)] = $row->subscription_id === null ? null : (int) $row->subscription_id;
        }

        return new self($db, $shop, $services, $moved, $taken, $waiting, $file);
    }

    /** A client on its panel, as one word: its server's id and its name there. */
    public static function client(mixed $server, mixed $name): string
    {
        return $server . '/' . $name;
    }

    /**
     * The services the file does not bring back whose clients are on their panels: the names, by id.
     *
     * @return array<int, string>
     */
    public function removed(): array
    {
        return array_map(static fn(array $service): string => (string) $service['place']['remote_name'], array_filter($this->leftOut(), static fn(array $service): bool => $service['status'] !== self::GONE));
    }

    /**
     * A row of the file's `subscriptions` as it goes in: a metered service the shop has now on the client it has now, as its
     * panel last said of it, on it or gone from it as it is now; one whose client is its own no more (lost()) removed, its
     * name marked where another service stays by it.
     *
     * @param list<string> $columns
     * @param list<mixed> $row
     * @return list<mixed>
     */
    public function incoming(array $columns, array $row): array
    {
        $at = array_flip($columns);
        $id = (int) $row[$at['id']];
        $now = $this->services[$id] ?? null;
        $client = self::client($row[$at['server_id']], $row[$at['remote_name']]);
        $values = [];
        if ($now !== null) {
            $values = $now['place'] + ($this->moved[$id] ?? []) + (($row[$at['status']] === self::GONE) !== ($now['status'] === self::GONE) ? $now['state'] : []);
        } elseif ($this->lost($id, $client)) {
            // Without a last reading it is never taken back with the other's client (ProvisioningService::comesBack()).
            $values = ['status' => self::GONE, 'ended_at' => Carbon::now()->toDateTimeString(), 'last_synced_at' => null]
                + ($this->taken[$client] ?? false ? ['remote_name' => mb_substr((string) $row[$at['remote_name']], 0, 160) . '~' . $id] : []);
        }
        foreach (array_intersect_key($values, $at) as $column => $value) {
            $row[$at[$column]] = $value;
        }

        return array_values($row);
    }

    /**
     * Whether `$client`, the file's of a service `$id` the shop has no more as a metered one, is that service's no more:
     * another has it now (`taken`), or it waits to be removed — not as what a move left of this very service, sold for a
     * term, which goes back to it.
     */
    private function lost(int $id, string $client): bool
    {
        return isset($this->taken[$client]) || (array_key_exists($client, $this->waiting) && $this->waiting[$client] !== $id);
    }

    /**
     * Once the file's rows are in: the counters of the services the shop had, what the agent's traffic gave written, and
     * the services left out settled. Of a service the shop had, `open` bytes not given now and its panel's count
     * `counter`, as many are left to meter and give: its counter goes to where the traffic gave up to — never back of the
     * file's on the same client, unless its count started afresh since —, and what it cannot go back over (metered on the
     * client before a move) is unbilled again.
     */
    public function carryOver(AgentTraffic $traffic): void
    {
        $given = self::given($this->db, $this->shop);
        $counters = $unbilled = $charges = [];
        $rows = $this->db->table('subscriptions')->where('bot_id', $this->shop)->where('metered', true)
            ->get(['id', 'user_id', 'server_id', 'meter_counter_bytes', 'meter_billed_bytes', 'meter_unbilled_bytes', 'meter_gb_price']);
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $open = max(0, (int) $row->meter_billed_bytes + (int) $row->meter_unbilled_bytes - ($given[$id] ?? 0));
            $gave = $open;
            $now = $this->services[$id] ?? null;
            if ($now !== null) {
                $drawn = $now['counter'] - $now['open'];
                $least = isset($this->moved[$id]) || $now['counter'] < (int) $row->meter_counter_bytes ? 0 : (int) $row->meter_counter_bytes;
                $counter = max($least, $drawn);
                if ($counter !== (int) $row->meter_counter_bytes) {
                    $counters[$id] = $counter;
                }
                $left = $counter - $drawn;
                $gave = max(0, $open - $left);
                if ($left > $open) {
                    $unbilled[$id] = (int) $row->meter_unbilled_bytes + $left - $open;
                }
            }
            if ($gave > 0) {
                $charges[] = ['bot_id' => $this->shop, 'user_id' => $row->user_id, 'subscription_id' => $id, 'server_id' => $row->server_id, 'bytes' => 0, 'amount' => '0', 'gb_price' => $row->meter_gb_price ?? '0', 'pool_bytes' => $gave, 'created_at' => Carbon::now()];
            }
        }

        $this->set('meter_counter_bytes', $counters);
        $this->set('meter_unbilled_bytes', $unbilled);
        foreach (array_chunk($charges, self::BATCH) as $chunk) {
            $this->db->table('usage_charges')->insert($chunk);
        }
        $this->leave($traffic);
    }

    /** The services the file does not bring back: their clients written down to be removed, and what they used drawn. */
    private function leave(AgentTraffic $traffic): void
    {
        $leftOut = $this->leftOut();
        $clients = array_map(static fn(array $service): array => ['server_id' => $service['place']['server_id'], 'remote_name' => $service['place']['remote_name'], 'created_at' => Carbon::now()], $leftOut);
        foreach (array_chunk($clients, self::BATCH) as $chunk) {
            $this->db->table('migration_leftovers')->insert($chunk);
        }
        $open = array_filter(array_column($leftOut, 'open'));
        if ($open !== []) {
            $traffic->drawRemoved($this->shop, array_sum($open), count($open));
        }
    }

    /** @return array<int, Service> The services the file does not bring back. */
    private function leftOut(): array
    {
        return array_diff_key($this->services, $this->file);
    }

    /**
     * A column of services set to a value each, by id: a statement for as many as BATCH.
     *
     * @param array<int, int> $values
     */
    private function set(string $column, array $values): void
    {
        foreach (array_chunk($values, self::BATCH, true) as $chunk) {
            $cases = implode(' ', array_map(static fn(int $id, int $value): string => "WHEN {$id} THEN {$value}", array_keys($chunk), $chunk));
            $this->db->table('subscriptions')->whereIn('id', array_keys($chunk))->update([$column => $this->db->raw("CASE id {$cases} END")]);
        }
    }

    /** @return array<int, int> What the agent's traffic gave for each service in all, by its charges */
    private static function given(Connection $db, int $shop): array
    {
        $given = [];
        foreach ($db->table('usage_charges')->where('bot_id', $shop)->whereNotNull('subscription_id')->groupBy('subscription_id')->selectRaw('subscription_id, SUM(pool_bytes) AS given')->get() as $row) {
            $given[(int) $row->subscription_id] = (int) $row->given;
        }

        return $given;
    }
}
