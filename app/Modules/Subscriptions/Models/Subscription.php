<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Models;

use App\Core\Database\Casts\Encrypted;
use App\Core\Database\Casts\EncryptedArray;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\DTO\Deliverable;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Users\Models\User;
use App\Support\LocalTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A customer's service: one client on a panel. `remote_name` is the client's name on the panel; `subscription_url` its
 * subscription link, `configs` its config links as last read (Services\ServiceConfigs) and `credentials` the username and
 * password its customer signs in with (Services\ServiceCredentials) — what the customer is handed of them follows the
 * server's delivery (deliverable()). The counters, quota and term mirror the panel
 * (Services\ProvisioningService writes them, stamped `last_synced_at`); `status` is the shop's.
 *
 * The term (`duration_hours`) starts at the customer's first connection: `expires_at` and `starts_at` stay null until
 * the panel starts the clock (awaitsFirstUse()). A change made on the panel holds the row with a lease (`lease_token`,
 * `leased_until` — Core\Database\Lease), so two changes never interleave.
 *
 * A service frozen with its server (`status` frozen, Services\ServerFreezes) loses no time: `starts_at`, `expires_at` and
 * `period_ends_at` are kept as they were at `frozen_at` and read moved on by the time since (movedOn()), so what is left
 * of it is the same whenever it is asked. A change that writes them sets `frozen_at` with them, to the moment they are of.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $plan_id
 * @property bool $is_test a free test account (Services\TestAccounts): no plan, never renewed, removed once it ends while
 *                         its shop cleans up
 * @property Carbon|null $claimed_at when the customer added it to their account by sending its link (Services\ServiceClaims):
 *                                   a client the shop did not sell, with no plan until a renewal gives it one
 * @property int $server_id
 * @property string $remote_name
 * @property string|null $label the customer's own name for it («نام دلخواه»), shown beside its client name; null for none
 * @property string|null $subscription_url its subscription link; null when its panel serves none (a server delivering
 *                                         configs)
 * @property list<string>|null $configs its config links as last read from its panel; null until read
 * @property Credentials|null $credentials its username and password as last read (kept encrypted: credentials()); null
 *                                         until read
 * @property SubscriptionStatus $status
 * @property int $traffic_limit_bytes 0 = unlimited
 * @property int $upload_bytes
 * @property int $download_bytes
 * @property int $ip_limit
 * @property int $duration_hours the term in hours (an hourly plan's, or days × 24), counted from the first connection;
 *                               0 = never expires
 * @property Carbon|null $starts_at when the clock started (the first connection); null until then
 * @property Carbon|null $expires_at null = never, or not started yet (awaitsFirstUse())
 * @property Carbon|null $last_synced_at when the panel was last read for it: the moment the numbers above are from
 * @property Carbon|null $disabled_at when support switched it off (status disabled)
 * @property Carbon|null $ended_at when it ended — the deadline it passed, or when the panel said its traffic was used up
 *                                 or its client gone; null while it runs. The automatic removal counts from it.
 * @property bool $auto_renew the customer's «تمدید خودکار»: renewed from the wallet before the deadline (AutoRenewal)
 * @property Carbon|null $renewal_notified_at when the customer was last told the wallet could not pay an automatic renewal
 * @property Carbon|null $expiry_reminded_at when the customer was reminded that it ends soon (ServiceReminders); null = not while it is near
 * @property Carbon|null $traffic_reminded_at when the customer was reminded that its traffic runs low; null = not while it is low
 * @property Carbon|null $period_ends_at when the paid period a renewal was queued behind ends (what is left is capped then,
 *                                       and the device limit becomes the renewal's)
 * @property int|null $next_period_bytes the most traffic left from period_ends_at on: the renewed traffic; null = no cap
 * @property int|null $next_period_ip_limit the device limit from period_ends_at on: the renewal's package's; null = as now
 * @property Carbon|null $ip_limit_reset_at when the device limit last went back to a package's: extra devices bought before
 *                                          then are no longer in it
 * @property int $prior_used_bytes the traffic of its current count used (or lost when a renewed period began) before the
 *                                 panel's counters last started afresh: the count's whole is the quota plus this
 * @property Carbon|null $owner_since when it last changed hands (Services\ServiceTransfers, a client added by its link); null
 *                                    for one that never did
 * @property Carbon|null $counted_from when an order last brought it back after it ended (its time passed or its traffic used
 *                                     up): only orders delivered since count towards a prorated refund; null for one that
 *                                     never ended
 * @property int $counted_used_bytes what its traffic count had used by `counted_from`, left out of the counted orders' share
 * @property bool $metered «پرداخت به ازای مصرف»: the wallet pays the traffic it uses (Metering\Services\Meter) — the row's own
 *                         mark, stamped from its plan when it was made, never read off its plan later
 * @property int $meter_counter_bytes the panel's used bytes (upload + download) last metered: the cursor a reading is
 *                                    measured from
 * @property int $meter_unbilled_bytes the bytes metered and not yet charged to the wallet
 * @property string|null $meter_gb_price the Toman per GB it was last charged at
 * @property int $meter_billed_bytes the bytes charged to the wallet in all
 * @property string $meter_spent the Toman charged to the wallet in all
 * @property Carbon|null $meter_charged_at when the wallet was last charged for it
 * @property Carbon|null $meter_off_at since when the shop keeps it switched off for its balance, for the reason it is off
 *                                     for now (`meter_off_reason`; a new reason, or support switching it on, starts it again);
 *                                     null while the balance pays for it
 * @property string|null $meter_off_reason why it is switched off for its balance (Metering\Services\Meter): its customer's
 *                                         wallet (`wallet`), or its shop's agent's traffic used up (`pool`); null while it runs
 * @property bool $meter_panel_off whether its client is switched off on its panel, as the panel last took it
 * @property Carbon|null $meter_warned_at when its customer was told the balance runs low; null while it does not
 * @property array<string, mixed>|null $moving a move to another server past undoing, not recorded yet (DTO\KeptMove, kept
 *                                             encrypted); null but while one is under way or was cut short
 * @property Carbon|null $frozen_at since when it is frozen: the moment its dates in the database are of; null while it is not
 * @property bool $frozen_off whether its panel has the client of the frozen service off, as last read
 * @property string|null $freezes its freezes until `frozen_at`, as kept: "from-to" in unix time, by commas, with "+seconds"
 *                                for what its panel rounded its end up by after one (freezesBy(), roundedUp(); read:
 *                                frozenSeconds()); null for none
 * @property Carbon|null $freeze_tried_at when its panel was last asked to switch it off, or on again: one it refused is asked
 *                                        for again only some minutes later
 * @property Carbon|null $freeze_told_at when its customer was told that it is frozen; null when they were not
 * @property string|null $lease_token
 * @property Carbon|null $leased_until
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Plan|null $plan
 * @property-read Server $server
 */
class Subscription extends Model
{
    use BelongsToBot;

    /** An active row in use (runningCount()): its clock runs (the panel set its deadline), or it never ends. */
    private const RUNS = 'expires_at IS NOT NULL OR duration_hours = 0';

    protected $table = 'subscriptions';

    /** A row made in this request reads as the table's default says before it is read back. */
    protected $attributes = [
        'is_test' => false,
        'metered' => false,
        'meter_counter_bytes' => 0,
        'meter_unbilled_bytes' => 0,
        'meter_billed_bytes' => 0,
        'meter_spent' => '0.00',
        'meter_panel_off' => false,
        'moving' => null,
        'frozen_off' => false,
    ];

    /** Its customer's password is never in a row turned into an array (a log's context, a payload). */
    protected $hidden = ['credentials', 'moving'];

    protected $fillable = [
        'user_id',
        'plan_id',
        'is_test',
        'claimed_at',
        'server_id',
        'remote_name',
        'label',
        'subscription_url',
        'configs',
        'status',
        'traffic_limit_bytes',
        'upload_bytes',
        'download_bytes',
        'ip_limit',
        'duration_hours',
        'starts_at',
        'expires_at',
        'last_synced_at',
        'disabled_at',
        'ended_at',
        'auto_renew',
        'renewal_notified_at',
        'expiry_reminded_at',
        'traffic_reminded_at',
        'period_ends_at',
        'next_period_bytes',
        'next_period_ip_limit',
        'ip_limit_reset_at',
        'owner_since',
        // Made metered (ProvisioningService::provision()): the meter's start; the rest is the meter's own to write.
        'metered',
        'meter_counter_bytes',
        'meter_gb_price',
        'meter_off_at',
        'meter_off_reason',
        'meter_panel_off',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'status' => SubscriptionStatus::class,
        'configs' => 'array',
        'is_test' => 'boolean',
        'claimed_at' => 'datetime',
        'traffic_limit_bytes' => 'integer',
        'upload_bytes' => 'integer',
        'download_bytes' => 'integer',
        'ip_limit' => 'integer',
        'duration_hours' => 'integer',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'last_synced_at' => 'datetime',
        'disabled_at' => 'datetime',
        'ended_at' => 'datetime',
        'auto_renew' => 'boolean',
        'renewal_notified_at' => 'datetime',
        'expiry_reminded_at' => 'datetime',
        'traffic_reminded_at' => 'datetime',
        'period_ends_at' => 'datetime',
        'next_period_bytes' => 'integer',
        'next_period_ip_limit' => 'integer',
        'ip_limit_reset_at' => 'datetime',
        'prior_used_bytes' => 'integer',
        'owner_since' => 'datetime',
        'counted_from' => 'datetime',
        'counted_used_bytes' => 'integer',
        'leased_until' => 'datetime',
        'metered' => 'boolean',
        'meter_counter_bytes' => 'integer',
        'meter_unbilled_bytes' => 'integer',
        'meter_gb_price' => 'decimal:2',
        'meter_billed_bytes' => 'integer',
        'meter_spent' => 'decimal:2',
        'meter_charged_at' => 'datetime',
        'meter_off_at' => 'datetime',
        'meter_panel_off' => 'boolean',
        'meter_warned_at' => 'datetime',
        'moving' => EncryptedArray::class,
        'frozen_at' => 'datetime',
        'frozen_off' => 'boolean',
        'freeze_tried_at' => 'datetime',
        'freeze_told_at' => 'datetime',
    ];

    /**
     * The service as its customer knows it in the screens they open: their own name for it beside its client name,
     * «گوشی من (amir_1)», or the client name alone. Marks keep it in order inside a Persian line whatever its letters: a
     * right-to-left mark (U+200F) after the name and after the bracket — a Latin name («iPhone») would take the bracket
     * with it —, and a left-to-right one (U+200E) before the client name, which may start with digits («1234_a»). The
     * panels, the report group and a card's line to copy name a service by its client.
     */
    public function shownAs(): string
    {
        return ($this->label ?? '') === '' ? $this->remote_name : "{$this->label}\u{200F} (\u{200E}{$this->remote_name})\u{200F}";
    }

    public function usedBytes(): int
    {
        return $this->upload_bytes + $this->download_bytes;
    }

    /** What is left of the quota; null for an unlimited one. */
    public function remainingBytes(): ?int
    {
        return $this->traffic_limit_bytes > 0 ? max(0, $this->traffic_limit_bytes - $this->usedBytes()) : null;
    }

    /**
     * The part of the traffic left that belongs to the paid period a renewal was queued behind: usable until
     * `period_ends_at`, lost then. 0 when no period is queued.
     */
    public function expiringBytes(): int
    {
        if ($this->period_ends_at === null || $this->next_period_bytes === null) {
            return 0;
        }

        return max(0, ($this->remainingBytes() ?? 0) - $this->next_period_bytes);
    }

    public function isActive(): bool
    {
        return $this->status === SubscriptionStatus::Active;
    }

    /** Frozen with its server: switched off on its panel, what is left of it kept (Services\ServerFreezes). */
    public function isFrozen(): bool
    {
        return $this->status === SubscriptionStatus::Frozen;
    }

    /** «پرداخت به ازای مصرف»: the wallet pays the traffic it uses (Metering\Services\Meter). */
    public function isMetered(): bool
    {
        return (bool) $this->metered;
    }

    /** The traffic a metered service used since it was made: charged to the wallet, and not yet. */
    public function meteredBytes(): int
    {
        return $this->meter_billed_bytes + $this->meter_unbilled_bytes;
    }

    /**
     * Whether its client is to be switched on on its panel: support did not switch it off, it is not frozen, nor did its
     * balance switch it off (`meter_off_at`, a metered service's). What every change that sends a client's switch to its
     * panel sends.
     */
    public function runs(): bool
    {
        return !$this->isFrozen() && $this->runsElsewhere();
    }

    /**
     * Since when it is frozen, for its customer and the shop: its server's freeze, whatever was changed of the service
     * meanwhile (`frozen_at` moves with that); null for one that is not.
     */
    public function frozenSince(): ?Carbon
    {
        return $this->isFrozen() ? $this->server->frozen_at ?? $this->frozen_at : null;
    }

    /** Whether its customer has it now, as inForce() asks the database: it is active, or frozen with its server. */
    public function isInForce(): bool
    {
        return $this->isActive() || $this->isFrozen();
    }

    /** runs() once it is on another server: it is its own server's freeze that keeps it off, and no other's. */
    public function runsElsewhere(): bool
    {
        return $this->status !== SubscriptionStatus::Disabled && $this->meter_off_at === null;
    }

    /** `starts_at` as it stands now. */
    protected function startsAt(): Attribute
    {
        return $this->movedOn();
    }

    /** `expires_at` as it stands now. */
    protected function expiresAt(): Attribute
    {
        return $this->movedOn();
    }

    /** `period_ends_at` as it stands now. */
    protected function periodEndsAt(): Attribute
    {
        return $this->movedOn();
    }

    /**
     * A date of the service's term as it stands now (at()). Read afresh each time: a frozen service's moves on with the
     * clock.
     */
    private function movedOn(): Attribute
    {
        return Attribute::get(fn(mixed $value): ?Carbon => $value === null ? null : $this->at($value, Carbon::now()))->withoutObjectCaching();
    }

    /**
     * How long, in seconds, it has stood frozen since `$moment`: what its dates moved on by since then, which a moment kept
     * beside them — of its orders, of its device limit — did not.
     */
    public function frozenSeconds(Carbon $moment): int
    {
        $since = $moment->getTimestamp();

        return array_sum(array_map(static fn(array $freeze): int => $since < $freeze[1] ? $freeze[1] - max($freeze[0], $since) + $freeze[2] : 0, $this->freezesBy(Carbon::now())));
    }

    /**
     * When a date of its term, as it stands now, came: the freezes since moved it on, and a moment kept beside the term was
     * not (frozenSeconds(), the other way round). What such a moment is compared with, or kept as; null for no date. One
     * that a panel's rounding brought back after a freeze (roundedUp()) came before it.
     *
     * @return ($date is null ? null : Carbon)
     */
    public function momentOf(?Carbon $date): ?Carbon
    {
        if ($date === null) {
            return null;
        }
        $at = $date->getTimestamp();
        foreach (array_reverse($this->freezesBy(Carbon::now())) as [$from, $to, $rounded]) {
            if ($at > $to + $rounded) {
                break;
            }
            $at -= $to - $from + $rounded;
        }

        return $date->copy()->setTimestamp($at);
    }

    /**
     * Its freezes, in order, each from and to (unix time) and what its panel rounded its end up by after it (seconds), with
     * the one it is in as it stands at `$moment`. One whose dates were written meanwhile (termAt()) is one freeze still.
     *
     * @return list<array{int, int, int}>
     */
    private function freezesBy(Carbon $moment): array
    {
        preg_match_all('/(\d+)-(\d+)((?:\+\d+)*)/', (string) $this->freezes, $kept, PREG_SET_ORDER);
        $freezes = array_map(static fn(array $freeze): array => [(int) $freeze[1], (int) $freeze[2], array_sum(array_map(intval(...), explode('+', $freeze[3])))], $kept);
        $still = $this->stillSince()?->getTimestamp();
        $to = $moment->getTimestamp();
        if ($still === null || $to <= $still) {
            return $freezes;
        }
        $last = $freezes === [] ? null : array_pop($freezes);

        return match (true) {
            $last === null => [[$still, $to, 0]],
            $last[1] === $still => [...$freezes, [$last[0], $to, $last[2]]],
            default => [...$freezes, $last, [$still, $to, 0]],
        };
    }

    /**
     * Since when the clock of a frozen service stands still, as its dates in the database are: `frozen_at` — or when it
     * started, for one whose customer first connected before its panel had it off. Null for one that is not frozen.
     */
    private function stillSince(): ?Carbon
    {
        if (!$this->isFrozen() || $this->frozen_at === null) {
            return null;
        }
        $started = $this->attributes['starts_at'] ?? null;

        return $started === null ? $this->frozen_at : $this->frozen_at->max($this->asDateTime($started));
    }

    /**
     * A date of the term, as the database has it, as it stands at `$moment`: a frozen service's later by the time its clock
     * has stood still by then, up to the last moment the shop can keep.
     */
    private function at(mixed $date, Carbon $moment): Carbon
    {
        $stands = Carbon::instance($this->asDateTime($date));
        $still = $this->stillSince();

        return $still === null ? $stands : $stands->addSeconds(max(0, $moment->getTimestamp() - $still->getTimestamp()))->min(LocalTime::last());
    }

    /**
     * The dates of the service's term as they stand at `$moment`, and its freezes by then: what a change of a frozen
     * service writes with `frozen_at` set to that moment, or with none once it runs again.
     *
     * @return array{starts_at: Carbon|null, expires_at: Carbon|null, period_ends_at: Carbon|null, freezes: string|null}
     */
    public function termAt(Carbon $moment): array
    {
        $at = fn(string $column): ?Carbon => ($this->attributes[$column] ?? null) === null ? null : $this->at($this->attributes[$column], $moment);

        $freezes = implode(',', array_map(static fn(array $freeze): string => "{$freeze[0]}-{$freeze[1]}" . ($freeze[2] > 0 ? "+{$freeze[2]}" : ''), $this->freezesBy($moment)));

        return ['starts_at' => $at('starts_at'), 'expires_at' => $at('expires_at'), 'period_ends_at' => $at('period_ends_at'), 'freezes' => $freezes === '' ? null : $freezes];
    }

    /**
     * termAt() of a service that runs again, whose panel has `$ends` for its end: one that keeps an end as a day rounded it
     * up, and the dates moved on by that much more than the service stood still.
     *
     * @param array{starts_at: Carbon|null, expires_at: Carbon|null, period_ends_at: Carbon|null, freezes: string|null} $term
     * @return array{starts_at: Carbon|null, expires_at: Carbon|null, period_ends_at: Carbon|null, freezes: string|null}
     */
    public static function roundedUp(array $term, ?Carbon $ends): array
    {
        $by = $ends === null || $term['expires_at'] === null ? 0 : $ends->getTimestamp() - $term['expires_at']->getTimestamp();

        return $by > 0 && $term['freezes'] !== null ? ['freezes' => "{$term['freezes']}+{$by}"] + $term : $term;
    }

    /**
     * A copy of it, nothing saved, whose dates are written as they stand now: what is worked out of a frozen service goes
     * on from it.
     */
    public function asOfNow(): self
    {
        $now = Carbon::now();

        return (clone $this)->forceFill($this->isFrozen() ? ['frozen_at' => $now] + $this->termAt($now) : []);
    }

    /** The term has not started: the panel starts counting at the customer's first connection. */
    public function awaitsFirstUse(): bool
    {
        return $this->expires_at === null && $this->duration_hours > 0;
    }

    /** The service ends at some point: it has a deadline, or a term waiting for the first connection. */
    public function hasTerm(): bool
    {
        return $this->expires_at !== null || $this->duration_hours > 0;
    }

    /**
     * What the customer is handed for it, as its server delivers now: the link while the delivery has one, the configs
     * kept while it has configs (null until read), the username and password kept while it has them (null until read);
     * nothing once it is gone from its panel.
     */
    public function deliverable(): Deliverable
    {
        $delivery = $this->server->delivery();
        if ($this->status === SubscriptionStatus::Deleted) {
            return Deliverable::none($delivery);
        }
        $configs = $this->configs;

        return new Deliverable(
            $delivery,
            $delivery->link() && $this->subscription_url !== null && $this->subscription_url !== '' ? $this->subscription_url : null,
            $delivery->configs() && is_array($configs) ? array_values(array_filter($configs, is_string(...))) : null,
            $delivery->credentials() ? $this->credentials : null,
        );
    }

    /**
     * `credentials` as a Credentials: kept as JSON encrypted at rest (Encrypted, as a panel's password is); null when none
     * are kept, or what is kept no longer decrypts (APP_KEY changed: the cast logs which row, never the value) or holds
     * none. Read afresh each time: a cached one would be encrypted again by every save, a new ciphertext each time.
     */
    protected function credentials(): Attribute
    {
        return Attribute::make(
            get: fn(mixed $value): ?Credentials => self::credentialsOf((new Encrypted())->get($this, 'credentials', $value, $this->attributes)),
            set: fn(?Credentials $value): ?string => $value === null || $value->isEmpty() ? null : (new Encrypted())->set(
                $this,
                'credentials',
                json_encode(['username' => $value->username, 'password' => $value->password], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $this->attributes,
            ),
        )->withoutObjectCaching();
    }

    /** The credentials a decrypted `credentials` holds: null for none, or for what is no such JSON. */
    private static function credentialsOf(?string $json): ?Credentials
    {
        $kept = $json === null ? null : json_decode($json, true);
        if (!is_array($kept)) {
            return null;
        }
        $credentials = new Credentials(
            is_string($kept['username'] ?? null) ? $kept['username'] : null,
            is_string($kept['password'] ?? null) ? $kept['password'] : null,
        );

        return $credentials->isEmpty() ? null : $credentials;
    }

    public function isExpiredByTime(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lte(Carbon::now());
    }

    public function isExpiredByTraffic(): bool
    {
        return $this->traffic_limit_bytes > 0 && $this->usedBytes() >= $this->traffic_limit_bytes;
    }

    /** Whether it ended by the row's numbers: its status says so, its time passed, or its traffic is used up. */
    public function hasEnded(): bool
    {
        return $this->status === SubscriptionStatus::Expired || $this->isExpiredByTime() || $this->isExpiredByTraffic();
    }

    /** Whether it is among expiringWithin($days): active, no free test, its deadline in the window. */
    public function isExpiringWithin(int $days): bool
    {
        $now = Carbon::now();

        return $this->isActive() && !$this->is_test && $this->expires_at !== null && $this->expires_at->between($now, $now->copy()->addDays($days));
    }

    /**
     * Every bot's subscriptions, whatever shop the code works in: for work on the servers as a whole (a panel's names,
     * the grants, the sync).
     *
     * @return Builder<static>
     */
    public static function acrossShops(): Builder
    {
        return static::query()->withoutGlobalScope(CurrentBot::SCOPE);
    }

    /**
     * Active subscriptions — the current shop's, or narrowing `$query` (acrossShops(), a server's).
     *
     * @param Builder<static>|null $query
     * @return Builder<static>
     */
    public static function active(?Builder $query = null): Builder
    {
        return ($query ?? static::query())->where('status', SubscriptionStatus::Active->value);
    }

    /**
     * Subscriptions their customers have now: active, or frozen with their server — one that runs again by itself. What
     * counts services and customers, and never what works on a service that runs (active()).
     *
     * @template T of Model
     * @param Builder<T> $query Subscriptions, or a relation's query of them
     * @return Builder<T>
     */
    public static function inForce(Builder $query): Builder
    {
        return $query->whereIn($query->qualifyColumn('status'), SubscriptionStatus::IN_FORCE);
    }

    /**
     * SQL counting, in a grouped read of active rows, those in use (their clock runs, or they never end) rather than
     * waiting for their first connection.
     */
    public static function runningCount(): string
    {
        return 'SUM(CASE WHEN ' . self::RUNS . ' THEN 1 ELSE 0 END)';
    }

    /**
     * Active subscriptions whose deadline falls within the next `$days` days; one still waiting for its first connection
     * has no deadline and is not among them, and a free test — which nothing renews — never is.
     *
     * @return Builder<static>
     */
    public static function expiringWithin(int $days): Builder
    {
        $now = Carbon::now();

        return static::active()->where('is_test', false)->whereBetween('expires_at', [$now, $now->copy()->addDays($days)]);
    }

    /** Whether it is over at `$now`, as over() asks the database: ended, gone from its panel, or past its deadline. */
    public function isOver(Carbon $now): bool
    {
        return in_array($this->status, [SubscriptionStatus::Expired, SubscriptionStatus::Deleted], true)
            || ($this->isActive() && $this->expires_at !== null && $this->expires_at->lte($now));
    }

    /**
     * Narrow to the subscriptions that are over at `$now`: ended by time or traffic, gone from their panel, or past their
     * deadline before a sync said so — what the clean-up removes (ended services and free tests, ServiceCleanup), the
     * shops it visits (Tasks\CleanupServicesTask), and the tests list's «ended».
     *
     * @template T of Model
     * @param Builder<T> $query Subscriptions, or a relation's query of them
     * @return Builder<T>
     */
    public static function over(Builder $query, Carbon $now): Builder
    {
        return $query->where(static fn(Builder $over) => $over
            ->whereIn('status', [SubscriptionStatus::Expired->value, SubscriptionStatus::Deleted->value])
            ->orWhere(static fn(Builder $late) => $late->where('status', SubscriptionStatus::Active->value)->where('expires_at', '<=', $now)));
    }

    /**
     * Makes the service, read before its panel was asked, its customer's of now, read with it: an account merged into
     * another meanwhile takes its services along, whoever holds them (Order::belongsNow() is the same of an order). The
     * row is locked, for the caller's transaction. False when it is gone.
     */
    public function belongsNow(): bool
    {
        $owner = $this->newModelQuery()->whereKey($this->id)->lockForUpdate()->value('user_id');
        if ($owner === null) {
            return false;
        }
        if ((int) $owner !== (int) $this->user_id) {
            $this->setAttribute('user_id', (int) $owner)->syncOriginalAttribute('user_id')->unsetRelation('user');
        }
        $this->loadMissing('user');

        return true;
    }

    /** @return BelongsTo<User, $this> The customer, in the subscription's own shop whatever shop the code works in. */
    public function user(): BelongsTo
    {
        $user = $this->belongsTo(User::class);
        $user->withoutGlobalScope(CurrentBot::SCOPE);

        return $user;
    }

    /** @return BelongsTo<Plan, $this> The plan it was sold or last renewed on, in its own shop whatever shop the code works in. */
    public function plan(): BelongsTo
    {
        $plan = $this->belongsTo(Plan::class);
        $plan->withoutGlobalScope(CurrentBot::SCOPE);

        return $plan;
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
