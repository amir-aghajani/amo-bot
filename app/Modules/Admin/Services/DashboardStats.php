<?php

declare(strict_types=1);

namespace App\Modules\Admin\Services;

use App\Core\Database\DatabaseManager;
use App\Modules\Agency\Services\AgencyStanding;
use App\Modules\Auth\CurrentPrincipal;
use App\Modules\Auth\PrincipalKind;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\SubscriptionDirectory;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserDirectory;
use App\Support\LocalTime;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Carbon;

/**
 * The numbers behind the dashboard (both panels, and the website's admin API): the period's figures against the one
 * before (one query each), a point per day for the chart, what needs a human (Queues, plus online payments held for
 * support, failing servers and, in an agent's shop, traffic too short to sell anything and its terms of selling) and
 * what waits on customers (unpaid orders, services ending within SubscriptionDirectory::EXPIRING_DAYS), and the latest
 * orders and customers. Revenue is money that came in (Payment::moneyIn()), never wallet spending; the orders counted
 * and listed leave the months of usage charges out (orders()). Days are the shop's (LocalTime); the database is asked
 * in UTC.
 */
final class DashboardStats
{
    /** The ranges the screen offers, in days, and the one any other becomes. */
    private const RANGES = [7, 30, 90];
    private const DEFAULT_RANGE = 30;
    private const RECENT_LIMIT = 8;

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly ServerSelector $selector,
        private readonly AgencyStanding $standing,
    ) {}

    /**
     * Everything the screen shows for a range of `$days`; anything but one of RANGES is DEFAULT_RANGE.
     *
     * @return array<string, mixed>
     */
    public function summary(?int $days): array
    {
        $days = in_array($days, self::RANGES, true) ? $days : self::DEFAULT_RANGE;
        // The days are the shop's (its zone's midnights); the moments asked of the database are UTC, as it keeps them.
        $now = now()->utc();
        $from = LocalTime::midnight($now, 1 - $days);
        $previous = [LocalTime::midnight($now, 1 - 2 * $days), $from->copy()->subSecond()];

        return [
            'range' => ['days' => $days, 'from' => LocalTime::of($from)->format('Y-m-d'), 'to' => LocalTime::of($now)->format('Y-m-d')],
            'generated_at' => LocalTime::of($now)->format(DATE_ATOM),
            'kpis' => $this->kpis([$from, $now], $previous, $days),
            'series' => $this->series($from, $now),
            'attention' => $this->attention(),
            'traffic_shortage' => $this->selector->shortage(),
            'agency_standing' => $this->standing(),
            'expiring_days' => SubscriptionDirectory::EXPIRING_DAYS,
            'recent_orders' => $this->recentOrders(),
            'recent_users' => $this->recentUsers(),
        ];
    }

    /**
     * Each figure of the period, of the one before, and its average a day over the period's `$days`: money to a whole
     * Toman, what is counted to a tenth.
     *
     * @param array{Carbon, Carbon} $period
     * @param array{Carbon, Carbon} $previous
     * @return array<string, mixed>
     */
    private function kpis(array $period, array $previous, int $days): array
    {
        $counted = static fn(array $figure): array => ['value' => (int) $figure['value'], 'previous' => (int) $figure['previous'], 'average' => round((int) $figure['value'] / $days, 1)];
        // What came in: a payment asked in another currency counts what it was worth (Payment::takings()).
        $revenue = self::compared(Payment::moneyIn(), 'paid_at', new Expression(Payment::takings(Payment::query()->getQuery()->getGrammar(), 'payments')), $period, $previous);
        $orders = self::compared(self::orders(), 'created_at', null, $period, $previous);
        $users = self::compared(User::query(), 'created_at', null, $period, $previous);

        return [
            'revenue' => ['value' => self::money($revenue['value']), 'previous' => self::money($revenue['previous']), 'average' => Money::normalize(Money::digits(bcdiv(self::money($revenue['value']), (string) $days, 2)))],
            'orders' => $counted($orders),
            'new_users' => $counted($users),
            // The services sold: a free test is no service of the shop's.
            'active_subscriptions' => Subscription::inForce(Subscription::query())->where('is_test', false)->count(),
            'users_total' => User::query()->count(),
        ];
    }

    /**
     * A figure for the period and for the one before, in one query: rows counted (or `$sum` added up) by when `$column`
     * says they happened.
     *
     * @template TModel of Model
     * @param Builder<TModel> $query
     * @param Expression<string>|null $sum What each row adds (Payment::takings())
     * @param array{Carbon, Carbon} $period
     * @param array{Carbon, Carbon} $previous
     * @return array{value: mixed, previous: mixed}
     */
    private static function compared(Builder $query, string $column, ?Expression $sum, array $period, array $previous): array
    {
        $grammar = $query->getQuery()->getGrammar();
        $at = $grammar->wrap($query->qualifyColumn($column));
        $measure = $sum === null ? '1' : (string) $sum->getValue($grammar);
        $within = "COALESCE(SUM(CASE WHEN {$at} BETWEEN ? AND ? THEN {$measure} ELSE 0 END), 0)";

        $row = $query->toBase()
            ->whereBetween($query->qualifyColumn($column), [$previous[0], $period[1]])
            ->selectRaw("{$within} AS this_period, {$within} AS last_period", [...$period, ...$previous])
            ->first();

        return ['value' => $row->this_period ?? 0, 'previous' => $row->last_period ?? 0];
    }

    /**
     * One point per day of the range, days without rows at zero.
     *
     * @return list<array{date: string, revenue: string, orders: int, users: int}>
     */
    private function series(Carbon $from, Carbon $to): array
    {
        $between = [$from, $to];
        $payments = Payment::moneyIn()->whereBetween('paid_at', $between);
        $offsets = LocalTime::offsets($from, $to);
        $revenue = $this->perDay($payments, 'paid_at', 'SUM(' . Payment::takings($payments->getQuery()->getGrammar(), 'payments') . ')', $offsets);
        $orders = $this->perDay(self::orders()->whereBetween('created_at', $between), 'created_at', 'COUNT(*)', $offsets);
        $users = $this->perDay(User::query()->whereBetween('created_at', $between), 'created_at', 'COUNT(*)', $offsets);

        $rows = [];
        // By the calendar, not the clock: a day whose midnight daylight saving skips begins an hour late.
        $last = LocalTime::of($to)->format('Y-m-d');
        for ($day = Carbon::parse(LocalTime::of($from)->format('Y-m-d')); ($key = $day->toDateString()) <= $last; $day->addDay()) {
            $rows[] = [
                'date' => $key,
                'revenue' => self::money($revenue[$key] ?? 0),
                'orders' => (int) ($orders[$key] ?? 0),
                'users' => (int) ($users[$key] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * `$aggregate` by the shop's day (Y-m-d) of `$column`, a UTC moment shifted by the offset the zone had at it: with
     * daylight saving, the rows before each change of the clock by the offset before it.
     *
     * @template TModel of Model
     * @param Builder<TModel> $query
     * @param non-empty-list<array{from: int, offset: int}> $offsets LocalTime::offsets() of the range
     * @return array<string, mixed>
     */
    private function perDay(Builder $query, string $column, string $aggregate, array $offsets): array
    {
        $at = $query->getQuery()->getGrammar()->wrap($query->qualifyColumn($column));
        $driver = $this->database->driver();
        $day = $driver->localDate($at, array_shift($offsets)['offset']);
        $changes = [];
        foreach ($offsets as $change) {
            $day = "CASE WHEN {$at} < ? THEN {$day} ELSE {$driver->localDate($at, $change['offset'])} END";
            // The latest change is the outermost test: its moment is bound first.
            array_unshift($changes, Carbon::createFromTimestampUTC($change['from']));
        }

        $result = [];
        foreach ($query->toBase()->selectRaw("{$day} AS day, {$aggregate} AS total", $changes)->groupBy('day')->get() as $row) {
            $result[(string) $row->day] = $row->total;
        }

        return $result;
    }

    /**
     * An agent's terms of selling with the main shop (its end, its monthly minimum and what it bought this month, a
     * suspension): what the card warns the owner and the agent of. Null in the main shop, and for the shop's admins on its
     * website, who are no party to those terms.
     *
     * @return array<string, mixed>|null
     */
    private function standing(): ?array
    {
        if (CurrentBot::isMain() || CurrentPrincipal::get()?->kind === PrincipalKind::Staff) {
            return null;
        }

        return $this->standing->present(CurrentBot::get());
    }

    /**
     * What waits on support — the shop's queues (Queues), online payments held for support, failing servers —, then what
     * waits on customers: unpaid orders and services ending soon.
     *
     * @return array<string, int>
     */
    private function attention(): array
    {
        return Queues::counts() + [
            'held_payments' => Payment::whereHeld(Payment::query())->count(),
            // Servers are the installation's: an agent's shop is not told about them. A server switched off is no one's to
            // see to — its last error goes stale, and the servers list calls it «غیرفعال», not failing.
            'servers_with_errors' => CurrentBot::isMain() ? Server::query()->where('is_active', true)->whereNotNull('last_error')->count() : 0,
            'pending_orders' => Order::query()->where('status', OrderStatus::Pending->value)->count(),
            'expiring_soon' => Subscription::expiringWithin(SubscriptionDirectory::EXPIRING_DAYS)->count(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function recentOrders(): array
    {
        return self::orders()
            ->with(['user', 'plan'])
            ->latest('id')
            ->limit(self::RECENT_LIMIT)
            ->get()
            ->map(static fn(Order $order): array => [
                'id' => $order->id,
                'type' => $order->type->value,
                'status' => $order->status->value,
                'amount' => $order->amount,
                // Its plan's name — or a service the customer built, in words (Order::packageName()).
                'plan' => $order->packageName(),
                'user' => UserDirectory::presentRef($order->user),
                'created_at' => $order->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function recentUsers(): array
    {
        return User::query()
            ->addSelect(User::balanceColumn())
            ->latest('id')
            ->limit(self::RECENT_LIMIT)
            ->get()
            ->map(static fn(User $user): array => UserDirectory::presentRef($user) + [
                'balance' => $user->balance(),
                'created_at' => $user->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * The orders the screen counts and lists: every one but a month of «پرداخت به ازای مصرف» charges (`usage`), which the
     * rollup makes for each metered customer once a month — no order anyone placed.
     *
     * @return Builder<Order>
     */
    private static function orders(): Builder
    {
        return Order::query()->where('type', '!=', OrderType::Usage->value);
    }

    /** A database aggregate of amounts (a string, a number or null) as Money's decimal string. */
    private static function money(mixed $value): string
    {
        return Money::normalize(is_numeric($value) ? (string) $value : '0');
    }
}
