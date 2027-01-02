<?php

declare(strict_types=1);

namespace App\Modules\Backups;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * «توقف سرویس‌ها» (Subscriptions\Services\ServerFreezes) over a restore. No restore touches a panel, and which clients are
 * off there for their server's freeze is what the rows say now, not the file's. So each server is frozen after it, or not,
 * as it is now, and its services with it:
 * - one frozen now stays so, unless the file has it switched off by support, or deleted;
 * - another the file has in force on a server frozen now is frozen since that server is (ServerFreezes::mark() would freeze
 *   it from its next run on, the time until then lost), unless it had ended by then;
 * - one the file has frozen on a server that runs now runs, as it does there.
 * The term of one on a frozen server is that of now, as long as its client is the one the file has: an end is read from a
 * panel only of a service that runs, so the file's would take back what was added since the backup, a freeze's days too.
 * Each that is frozen is asked for on its panel again. Who was told of a freeze stays as it is now: nobody is told twice,
 * and who was told is told that it runs again. A server that is not there now comes back as the file has it, its services
 * too.
 *
 * Read before the rows go (read()), each service's row put right as it goes in (incoming()), the servers once the file's
 * rows are in (keepServers()).
 */
final readonly class KeptFreezes
{
    /** A server's freeze, and when its renewals last opened: the removal of its ended services counts from it (ServiceCleanup). */
    private const SERVER = ['frozen_at', 'freeze_reason', 'freeze_notify', 'renewals_opened_at'];

    /** What the owner closed on it, which is as the file has it: as it is now after one made before 0.15.1, which has none. */
    private const CLOSED = ['sales_closed_at', 'renewals_closed_at'];

    /** A service's term, and the period queued in it. */
    private const TERM = ['starts_at', 'expires_at', 'duration_hours', 'period_ends_at', 'next_period_bytes', 'next_period_ip_limit'];

    /** What a frozen service keeps of now: that it is, its term, its freezes, a move under way. */
    private const SERVICE = ['status', 'disabled_at', 'ended_at', ...self::TERM, 'moving', 'frozen_at', 'freezes'];

    /** Subscriptions\Enums\SubscriptionStatus's, as the column keeps them. */
    private const ACTIVE = 'active';
    private const FROZEN = 'frozen';
    private const EXPIRED = 'expired';

    /**
     * @param array<int, array<string, mixed>> $servers Every server as it is now: SERVER and CLOSED, by id
     * @param array<string, array<string, mixed>> $services SERVICE of those frozen now, or on a server that is, by key()
     * @param array<string, string> $freezes The `freezes` of those that were frozen before, by key()
     * @param array<int, string> $told When those told of a freeze were (`freeze_told_at`), by id
     */
    private function __construct(
        private Connection $db,
        private array $servers,
        private array $services,
        private array $freezes,
        private array $told,
    ) {}

    /**
     * The freezes as they are now, of the servers and of the scope's services. In the restore's transaction the rows it
     * replaces are locked: none is frozen or let run again before the restore is through.
     */
    public static function read(Connection $db, BackupScope $scope): self
    {
        $servers = $services = $freezes = [];
        foreach ($db->table('servers')->when(!$scope->isShop(), static fn(Builder $replaced) => $replaced->lockForUpdate())->get(['id', ...self::SERVER, ...self::CLOSED]) as $row) {
            $servers[(int) $row->id] = array_diff_key((array) $row, ['id' => true]);
        }
        $frozen = array_keys(array_filter($servers, static fn(array $server): bool => $server['frozen_at'] !== null));
        $rows = static fn(): Builder => BackupTables::rows($db, 'subscriptions', $scope);
        $standing = $rows()->where(static fn(Builder $kept) => $kept->where('status', self::FROZEN)->orWhereIn('server_id', $frozen));
        foreach ($standing->lockForUpdate()->get(['id', 'server_id', 'remote_name', ...self::SERVICE]) as $row) {
            $services[self::key((array) $row)] = array_intersect_key((array) $row, array_flip(self::SERVICE));
        }
        foreach ($rows()->whereNotNull('freezes')->get(['id', 'server_id', 'remote_name', 'freezes']) as $row) {
            $freezes[self::key((array) $row)] = (string) $row->freezes;
        }
        $told = $rows()->whereNotNull('freeze_told_at')->pluck('freeze_told_at', 'id')->all();

        return new self($db, $servers, $services, $freezes, $told);
    }

    /**
     * A service on its client, as one word: one the file has on another client is not looked up by it.
     *
     * @param array<string, mixed> $service
     */
    private static function key(array $service): string
    {
        return $service['id'] . '@' . ShopMeters::client($service['server_id'], $service['remote_name']);
    }

    /**
     * The columns a file's `subscriptions` go in with: the file's, and those of a freeze that one made before 0.15.1 lacks.
     *
     * @param list<string> $columns
     * @return list<string>
     */
    public static function columns(array $columns): array
    {
        return [...$columns, ...array_values(array_diff([...self::SERVICE, 'freeze_told_at'], $columns))];
    }

    /**
     * A row of the file's `subscriptions` as it goes in, in columns()' order.
     *
     * @param list<string> $columns columns() of the file's
     * @param list<mixed> $row
     * @return list<mixed>
     */
    public function incoming(array $columns, array $row): array
    {
        $at = array_flip($columns);
        $row = array_pad($row, count($columns), null);
        $server = $this->servers[(int) $row[$at['server_id']]] ?? null;
        $values = ['frozen_off' => false, 'freeze_tried_at' => null] + ($server === null ? [] : $this->standing(array_combine($columns, $row), $server['frozen_at']));
        foreach (array_intersect_key($values, $at) as $column => $value) {
            $row[$at[$column]] = $value;
        }

        return array_values($row);
    }

    /**
     * How a service of the file stands on a server that is there now, frozen since `$since` or not at all (null).
     *
     * @param array<string, mixed> $service
     * @return array<string, mixed>
     */
    private function standing(array $service, ?string $since): array
    {
        $key = self::key($service);
        $now = $this->services[$key] ?? null;
        $was = $service['status'];
        $told = ['freeze_told_at' => $this->told[(int) $service['id']] ?? null];
        if ($now !== null && $now['status'] === self::FROZEN && in_array($was, [self::ACTIVE, self::FROZEN, self::EXPIRED], true)) {
            return $told + $now;
        }

        $row = $told + ['frozen_at' => null, 'freezes' => $this->freezes[$key] ?? $service['freezes']] + array_intersect_key($now ?? [], array_flip(self::TERM));
        if (!in_array($was, [self::ACTIVE, self::FROZEN], true)) {
            return $row;
        }
        if ($since === null) {
            return ['status' => self::ACTIVE] + $row;
        }

        // Frozen in this same freeze, it was from its own moment on, never before its server.
        $from = $was === self::FROZEN ? max($since, $service['frozen_at']) : $since;
        $ends = ($row + $service)['expires_at'];
        // As ServerFreezes::mark() takes them: not one whose move is under way, nor one that had ended by then.
        $frozen = ($was === self::FROZEN || $service['moving'] === null) && ($ends === null || $ends > $from);

        return ($frozen ? ['status' => self::FROZEN, 'frozen_at' => $from] : ['status' => self::ACTIVE]) + $row;
    }

    /**
     * Once the file's rows of the whole installation are in: each server that is there now frozen, or not, as it is now.
     * Renewals closed now that the file has open open with the restore.
     *
     * @param list<string> $columns The columns the file holds of `servers`
     */
    public function keepServers(array $columns): void
    {
        $kept = array_flip([...self::SERVER, ...array_diff(self::CLOSED, $columns)]);
        foreach ($this->servers as $id => $server) {
            $this->db->table('servers')->where('id', $id)->update(['freeze_failure' => null] + array_intersect_key($server, $kept));
        }
        $closed = array_filter($this->servers, static fn(array $server): bool => $server['renewals_closed_at'] !== null);
        $this->db->table('servers')->whereIn('id', array_keys($closed))->whereNull('renewals_closed_at')->update(['renewals_opened_at' => Carbon::now()]);
    }
}
