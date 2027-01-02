<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Database\Page;
use App\Core\Database\PageRequest;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserDirectory;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Carbon;

/**
 * The subscriptions screen («اشتراک‌ها»: both panels and the website's admin API): a searchable, filterable page of the
 * shop's services as last seen on their panels, each with what its modal may do now (SubscriptionActions::allowed(), its
 * open order read with the page: withOpenOrder()) and when the shop removes it by itself (ServiceCleanup::removesAt(), a
 * metered one's MeteringSettings::removesAt() too).
 */
final class SubscriptionDirectory
{
    /** The tab that is not a status: active services whose deadline is at most EXPIRING_DAYS away. */
    public const EXPIRING = 'expiring';

    /** The window of that tab, and of the dashboard's card that links to it. */
    public const EXPIRING_DAYS = 3;

    /**
     * Not a status either: the services their customers have now, running or frozen with their server
     * (Subscription::inForce()).
     */
    public const CURRENT = 'current';

    /**
     * Whether each agent's traffic is used up (Meter::poolOut()), by their bot, read once for a page (search()); null
     * outside a page: a single row reads its own.
     *
     * @var array<int, bool>|null
     */
    private ?array $poolsOut = null;

    public function __construct(
        private readonly SubscriptionActions $actions,
        private readonly ServiceCleanup $cleanup,
        private readonly MeteringSettings $metering,
    ) {}

    /**
     * The page asked for, filtered by `status` (a SubscriptionStatus, EXPIRING or CURRENT), `kind` (applyKind()), `server`,
     * `user` and the search box (applySearch()); newest first, or sorted by its end or the traffic used. With the expiring
     * tab's count and window.
     *
     * By its end: every service that has one first, those frozen with their server after those whose end comes nearer —
     * theirs stands still, and the column has it as it was when they stopped —, and those without any last.
     */
    public function search(PageRequest $list): Page
    {
        $query = $list->text('status') === self::EXPIRING ? Subscription::expiringWithin(self::EXPIRING_DAYS) : Subscription::query();
        $status = $list->enum('status', SubscriptionStatus::class);
        if ($status !== null) {
            $query->where('status', $status->value);
        } elseif ($list->text('status') === self::CURRENT) {
            Subscription::inForce($query);
        }
        self::applyKind($query, $list->text('kind'));
        $server = $list->id('server');
        if ($server !== null) {
            $query->where('server_id', $server);
        }
        $user = $list->id('user');
        if ($user !== null) {
            $query->where('user_id', $user);
        }
        $typed = $list->typed();
        $list->search($query, static fn(Builder $q, string $term, ?int $number) => self::applySearch($q, $term, $number, $typed));

        $sort = $list->sort([
            'created' => 'id',
            'expires' => [new Expression('expires_at IS NULL'), new Expression('frozen_at IS NOT NULL'), 'expires_at'],
            'used' => new Expression('upload_bytes + download_bytes'),
        ], 'created');

        // Each customer's balance read with them: a metered service's state is by what their wallet can pay (meter()).
        $customers = static fn(Relation $users) => $users->select('users.*')->addSelect(User::balanceColumn());

        $this->poolsOut = [];
        try {
            $page = Page::fetchTogether(SubscriptionActions::withOpenOrder($query->with(['user' => $customers, 'plan', 'server'])), $list, $this->presentAll(...), $sort);
        } finally {
            $this->poolsOut = null;
        }

        return $page->with(['expiring' => Subscription::expiringWithin(self::EXPIRING_DAYS)->count(), 'expiring_days' => self::EXPIRING_DAYS]);
    }

    /**
     * The page's rows. What is left of the wallets that switched a metered service off once all their services owe is taken
     * — what tells such a service about to come on again from one off still — is read for all of them at once.
     *
     * @param Collection<int, Subscription> $subscriptions Their customers read with their balances
     * @return list<array<string, mixed>>
     */
    private function presentAll(Collection $subscriptions): array
    {
        $off = $subscriptions->filter(static fn(Subscription $subscription): bool => $subscription->isMetered() && $subscription->meter_off_at !== null && $subscription->meter_off_reason === Meter::WALLET);
        $left = $off->isEmpty() ? [] : Meter::walletsLeft($off->map(static fn(Subscription $subscription): User => $subscription->user)->unique('id'));

        return array_values($subscriptions->map(fn(Subscription $subscription): array => $this->present($subscription, $off->contains($subscription) ? $left[$subscription->user_id] : null))->all());
    }

    /**
     * One row of the screen. Its link, configs and username and password are what the shop keeps of them — a gone
     * service's too, for support to recognise one a customer pastes or asks about —, beside what its server delivers now
     * (`delivery`). `$left`: its customer's wallet as presentAll() worked it out for a metered one, else read where it
     * matters.
     *
     * @param numeric-string|null $left
     * @return array<string, mixed>
     */
    public function present(Subscription $subscription, ?string $left = null): array
    {
        $link = $subscription->subscription_url;
        $configs = $subscription->configs;

        return [
            'id' => $subscription->id,
            'status' => $subscription->status->value,
            'name' => $subscription->remote_name,
            'link' => $link === null || $link === '' ? null : $link,
            'configs' => is_array($configs) ? array_values(array_filter($configs, is_string(...))) : null,
            'credentials' => self::credentials($subscription->credentials),
            'delivery' => $subscription->server->delivery()->value,
            'is_test' => $subscription->is_test,
            'claimed_at' => $subscription->claimed_at?->toIso8601String(),
            'user' => UserDirectory::presentRef($subscription->user),
            'plan' => $subscription->plan === null ? null : ['id' => $subscription->plan->id, 'name' => $subscription->plan->name],
            'server' => ['id' => $subscription->server->id, 'name' => $subscription->server->name],
            'traffic' => ['limit' => $subscription->traffic_limit_bytes, 'used' => $subscription->usedBytes()],
            'ip_limit' => $subscription->ip_limit,
            'duration_days' => ServiceTerms::daysOf($subscription->duration_hours),
            'duration_hours' => $subscription->duration_hours,
            'auto_renew' => $subscription->auto_renew,
            // A renewal queued behind the period in use that caps the traffic: when it begins, and the most it leaves then
            // (one queued for its devices alone caps nothing: next_devices says it).
            'next_period' => $subscription->period_ends_at === null || $subscription->next_period_bytes === null ? null : [
                'starts_at' => $subscription->period_ends_at->toIso8601String(),
                'traffic' => $subscription->next_period_bytes,
            ],
            'next_devices' => self::nextDevices($subscription),
            'starts_at' => $subscription->starts_at?->toIso8601String(),
            'expires_at' => $subscription->expires_at?->toIso8601String(),
            'expiring_soon' => $subscription->isExpiringWithin(self::EXPIRING_DAYS),
            'last_synced_at' => $subscription->last_synced_at?->toIso8601String(),
            'disabled_at' => $subscription->disabled_at?->toIso8601String(),
            // Frozen with its server: since when, and whether its panel has switched it off yet.
            'frozen' => $subscription->isFrozen() ? ['at' => $subscription->frozenSince()?->toIso8601String(), 'off' => $subscription->frozen_off] : null,
            'ended_at' => $subscription->ended_at?->toIso8601String(),
            'removes_at' => ServiceCleanup::sooner($this->cleanup->removesAt($subscription), $this->meteredRemoval($subscription, $left))?->toIso8601String(),
            'created_at' => $subscription->created_at?->toIso8601String(),
            'meter' => $this->meter($subscription, $left),
            'move_cut_short' => ProvisioningService::isCutShort($subscription),
            'actions' => $this->actions->allowed($subscription),
        ];
    }

    /**
     * A metered service's meter as the screen shows it — its state as its customer reads it too (Meter::stateOf()), with
     * what support alone tells apart: paused because the agent's traffic is used up (`pool_out`), and whether its panel
     * took the meter's switch (`panel_off`). Null for any other service.
     *
     * @param numeric-string|null $left As present()'s
     * @return array{state: string, pool_out: bool, used_bytes: int, unbilled_bytes: int, spent: string, gb_price: string|null, off_at: string|null, panel_off: bool, charged_at: string|null}|null
     */
    private function meter(Subscription $subscription, ?string $left): ?array
    {
        if (!$subscription->isMetered()) {
            return null;
        }
        $state = $left !== null
            ? Meter::stateOf($subscription, $left, $this->metering->stopBalance(), $this->metering->leastCharge())
            : $this->metering->stateOf($subscription, $subscription->user->spendable());

        return [
            'state' => $state->value,
            'pool_out' => $state === MeterState::Paused && $this->poolOut((int) $subscription->bot_id),
            'used_bytes' => $subscription->meteredBytes(),
            'unbilled_bytes' => $subscription->meter_unbilled_bytes,
            'spent' => Money::normalize($subscription->meter_spent),
            'gb_price' => Meter::priceOf($subscription),
            'off_at' => $subscription->meter_off_at?->toIso8601String(),
            'panel_off' => $subscription->meter_panel_off,
            'charged_at' => $subscription->meter_charged_at?->toIso8601String(),
        ];
    }

    /** Whether the traffic of the agent of bot `$bot` is used up (Meter::poolOut()), asked once a page. */
    private function poolOut(int $bot): bool
    {
        return $this->poolsOut === null ? Meter::poolOut($bot) : $this->poolsOut[$bot] ??= Meter::poolOut($bot);
    }

    /**
     * When the shop deletes a metered service its customer's wallet switched off (MeteringSettings::removesAt()); null for
     * any other.
     *
     * @param numeric-string|null $left As present()'s
     */
    private function meteredRemoval(Subscription $subscription, ?string $left): ?Carbon
    {
        return $subscription->isMetered() ? $this->metering->removesAt($subscription, $subscription->user, $left) : null;
    }

    /**
     * A service's username and password as every API presents them (the website's SubscriptionPresenter too); null for
     * none.
     *
     * @return array{username: string|null, password: string|null}|null
     */
    public static function credentials(?Credentials $credentials): ?array
    {
        return $credentials === null ? null : ['username' => $credentials->username, 'password' => $credentials->password];
    }

    /**
     * A renewal's device limit queued behind the period in use (ServiceTerms::renewal()), as every API presents it (the
     * website's SubscriptionPresenter too): from when, and how many devices then (0: no limit); null while the limit
     * stays as it is when that period ends.
     *
     * @return array{from: string, devices: int}|null
     */
    public static function nextDevices(Subscription $subscription): ?array
    {
        $next = $subscription->next_period_ip_limit;

        return $subscription->period_ends_at === null || $next === null || $next === $subscription->ip_limit ? null : [
            'from' => $subscription->period_ends_at->toIso8601String(),
            'devices' => $next,
        ];
    }

    /**
     * The `kind` filter: the free test accounts (`test`), the services customers added by their link (`claimed`,
     * ServiceClaims), or every other service — sold, renewed or given (`regular`); anything else leaves all of them.
     *
     * @param Builder<Subscription> $query
     */
    private static function applyKind(Builder $query, string $kind): void
    {
        match ($kind) {
            'test' => $query->where('is_test', true),
            'claimed' => $query->whereNotNull('claimed_at'),
            'regular' => $query->where('is_test', false)->whereNull('claimed_at'),
            default => null,
        };
    }

    /**
     * Search by a bare service number, the client's name on the panel, a piece of its link (a customer pastes theirs), a
     * config of its — read from the box whole (`$typed`, PageRequest::typed()), not the term, for a config pasted after a
     * sentence or longer before its host (configCredentials()) —, or the customer (User::idsMatching()). «#12» alone is
     * service 12: PageRequest::search().
     *
     * @param Builder<Subscription> $query
     */
    private static function applySearch(Builder $query, string $term, ?int $number, string $typed): void
    {
        $users = User::idsMatching($term);
        $credentials = self::configCredentials($typed);

        $query->where(static function (Builder $q) use ($term, $users, $number, $credentials): void {
            $q->whereIn('user_id', $users);
            Page::orWhereContains($q, 'remote_name', $term);
            Page::orWhereContains($q, 'subscription_url', $term);
            foreach ($credentials as $credential) {
                Page::orWhereContains($q, 'configs', $credential);
            }
            if ($number !== null) {
                $q->orWhere('id', $number);
            }
        });
    }

    /**
     * What a config a customer pasted (`$typed`) is found by among the configs the shop keeps: its credentials
     * (ClientLink::find(): a vless id, a trojan or hysteria password, a tuic id and password), as a config writes them —
     * plain, or percent-encoded — and only in characters JSON writes as they are, so they read the same in the column
     * whichever way its database keeps JSON. An id ClientLink reads in lower case is also looked for as the pasted text
     * writes it and in upper case: MySQL's and MariaDB's JSON compares case, and a panel keeps an id as it was given. A
     * credential is also looked for as the pasted config writes it (asPasted()). A vmess or Shadowsocks config's lie
     * inside its base64: those are not found by them.
     *
     * @return list<string>
     */
    private static function configCredentials(string $typed): array
    {
        $credentials = ClientLink::find($typed)->credentials ?? [];
        $found = self::asPasted($typed, $credentials);
        foreach ($credentials as $credential) {
            foreach (self::writings($credential, $typed) as $written) {
                array_push($found, $written, rawurlencode($written));
            }
        }

        return array_values(array_unique(array_filter(
            $found,
            static fn(string $value): bool => preg_match('~^[\x21-\x7E]+\z~', $value) === 1 && strpbrk($value, '"\\/') === false,
        )));
    }

    /**
     * The part before the host of each config pasted (the links ClientLink reads), as it is written there, when it
     * reads as one of their `$credentials`: a panel that percent-encodes a password only in part (`p%40ss!x`) writes it
     * so, and neither the password nor its full encoding is found in that config.
     *
     * @param list<string> $credentials
     * @return list<string>
     */
    private static function asPasted(string $typed, array $credentials): array
    {
        $pasted = [];
        foreach (array_slice(ClientLink::links($typed), 0, ClientLink::LINKS_MAX) as $link) {
            $rest = (string) preg_replace('/[?#].*\z/s', '', substr($link, (int) strpos($link, '://') + 3));
            $at = strrpos($rest, '@');
            if ($at !== false && in_array(rawurldecode(substr($rest, 0, $at)), $credentials, true)) {
                $pasted[] = substr($rest, 0, $at);
            }
        }

        return $pasted;
    }

    /**
     * A credential as ClientLink read it and, for an id (which it reads in lower case), as `$typed` writes it and in
     * upper case too; a password only as it is — another case is another password.
     *
     * @return list<string>
     */
    private static function writings(string $credential, string $typed): array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $credential) !== 1) {
            return [$credential];
        }
        preg_match_all('/' . preg_quote($credential, '/') . '/i', $typed, $pasted);

        return [$credential, strtoupper($credential), ...$pasted[0]];
    }
}
