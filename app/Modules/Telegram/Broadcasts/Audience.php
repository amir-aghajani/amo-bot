<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Broadcasts;

use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Models\Broadcast;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Whom a broadcast goes to — always the current bot's active customers with a Telegram account: everyone, buyers,
 * non-buyers, the inactive (no service, running or frozen with its server), a customer group, the agents (main bot only),
 * or one server's customers. Only servers this bot's customers are on can be named, so an agent never learns the shop's
 * other servers. An audience whose group or server is gone reaches nobody — never everyone.
 */
final class Audience
{
    public const ALL = 'all';
    public const BUYERS = 'buyers';
    public const NON_BUYERS = 'non_buyers';
    public const INACTIVE = 'inactive';
    public const GROUP = 'group';
    public const AGENTS = 'agents';
    public const SERVER = 'server';

    /** Every audience, in the order the bot offers them, with its label. */
    public const LABELS = [
        self::ALL => 'همه کاربران',
        self::BUYERS => 'خریداران',
        self::NON_BUYERS => 'غیرخریداران',
        self::INACTIVE => 'غیرفعال‌ها (بدون سرویس فعال)',
        self::GROUP => 'یک گروه',
        self::AGENTS => 'نماینده‌ها',
        self::SERVER => 'مشتری‌های یک سرور',
    ];

    /** The audiences that name something (a group, a server) by `audience_id`. */
    public const WITH_ID = [self::GROUP, self::SERVER];

    private function __construct(
        public readonly string $key,
        public readonly ?int $id,
        private readonly ?string $name,
    ) {}

    /** The audience a key (and id) names now; null for an unknown key, or a group or server gone or not this bot's to name. */
    public static function of(string $key, ?int $id = null): ?self
    {
        return match ($key) {
            self::ALL, self::BUYERS, self::NON_BUYERS, self::INACTIVE, self::AGENTS => new self($key, null, null),
            self::GROUP => ($group = CustomerGroup::query()->find((int) $id)) !== null ? new self($key, $group->id, $group->name) : null,
            self::SERVER => ($server = self::serversQuery()->find((int) $id)) !== null ? new self($key, $server->id, $server->name) : null,
            default => null,
        };
    }

    /**
     * How many customers each of the groups (GROUP) or servers (SERVER) `$ids` reaches now, by its id: one count for a
     * whole page of a list to pick from.
     *
     * @param list<int> $ids
     * @return array<int, int>
     */
    public static function sizes(string $key, array $ids): array
    {
        $counts = $key === self::GROUP
            ? CustomerGroup::query()->whereKey($ids)->withCount(['users as reached' => static fn(Builder $users): Builder => self::reachable($users)])->pluck('reached', 'id')
            : Subscription::inForce(Subscription::query())->whereIn('server_id', $ids)->whereIn('user_id', self::reachable(User::query())->select('id'))
                ->groupBy('server_id')->selectRaw('server_id, COUNT(DISTINCT user_id) AS reached')->pluck('reached', 'server_id');
        $sizes = [];
        foreach ($ids as $id) {
            $sizes[$id] = (int) ($counts[$id] ?? 0);
        }

        return $sizes;
    }

    /**
     * The names of the groups and the servers these runs went to, by "key:id", for labelOf(): one read of each kind.
     *
     * @param iterable<Broadcast|null> $runs
     * @return array<string, string>
     */
    public static function namesOf(iterable $runs): array
    {
        $ids = [];
        foreach ($runs as $run) {
            if ($run?->audience_id !== null) {
                $ids[$run->audience][] = $run->audience_id;
            }
        }
        $names = [];
        foreach ([self::GROUP => CustomerGroup::query(), self::SERVER => Server::query()] as $key => $rows) {
            foreach (isset($ids[$key]) ? $rows->whereIn('id', array_unique($ids[$key]))->pluck('name', 'id') : [] as $id => $name) {
                $names["{$key}:{$id}"] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * The words for an audience as a run recorded it; one whose group or server is gone says so.
     *
     * @param array<string, string>|null $names The names of a list's (namesOf()), one not among them gone; null reads it
     */
    public static function labelOf(string $key, ?int $id, ?array $names = null): string
    {
        if (!in_array($key, self::WITH_ID, true)) {
            return self::LABELS[$key] ?? $key;
        }

        $name = $names !== null
            ? $names["{$key}:{$id}"] ?? ''
            : (string) ($key === self::GROUP ? CustomerGroup::query()->find((int) $id)?->name : Server::query()->find((int) $id)?->name);

        return match (true) {
            $name === '' && $key === self::GROUP => 'گروهی که حذف شده',
            $name === '' => 'مشتری‌های سروری که حذف شده',
            default => self::named($key, $name),
        };
    }

    /** @return Collection<int, Server> The servers this bot's customers have a service on, one frozen with it too. */
    public static function servers(): Collection
    {
        return self::serversQuery()->oldest('id')->get();
    }

    /** «خریداران», «گروه «VIP»», «مشتری‌های سرور «آلمان»». */
    public function label(): string
    {
        return $this->name === null ? self::LABELS[$this->key] : self::named($this->key, $this->name);
    }

    /** @return Builder<User> The customers it reaches now. */
    public function users(): Builder
    {
        $users = self::reachable(User::query());
        // A buyer has a purchase sold; a wallet top-up alone is no purchase.
        $buyers = Order::sold()->where('type', OrderType::Purchase->value)->select('user_id');

        return match ($this->key) {
            self::BUYERS => $users->whereIn('id', $buyers),
            self::NON_BUYERS => $users->whereNotIn('id', $buyers),
            self::INACTIVE => $users->whereNotIn('id', Subscription::inForce(Subscription::query())->select('user_id')),
            self::GROUP => $users->whereHas('groups', fn(Builder $groups) => $groups->whereKey($this->id)),
            self::AGENTS => $users->whereNotNull('agency_level_id'),
            self::SERVER => $users->whereIn('id', Subscription::inForce(Subscription::query())->where('server_id', $this->id)->select('user_id')),
            default => $users,
        };
    }

    /**
     * How many it reaches, and how many of them blocked the bot (counted, never sent to).
     *
     * @return array{total: int, blocked: int}
     */
    public function size(): array
    {
        return ['total' => $this->users()->count(), 'blocked' => $this->users()->where('bot_blocked', true)->count()];
    }

    /**
     * Those of `$users` any broadcast may reach: active, with a Telegram account.
     *
     * @param Builder<User> $users
     * @return Builder<User>
     */
    private static function reachable(Builder $users): Builder
    {
        return $users->where('status', UserStatus::Active->value)->whereNotNull('telegram_id');
    }

    /** @return Builder<Server> */
    private static function serversQuery(): Builder
    {
        return Server::query()->whereIn('id', Subscription::inForce(Subscription::query())->select('server_id'));
    }

    private static function named(string $key, string $name): string
    {
        return $key === self::GROUP ? "گروه «{$name}»" : "مشتری‌های سرور «{$name}»";
    }
}
