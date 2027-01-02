<?php

declare(strict_types=1);

namespace App\Modules\Users\Services;

use App\Core\Database\Page;
use App\Core\Database\PageRequest;
use App\Modules\Auth\Services\Reviewers;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Gates\PhoneRequirement;
use App\Modules\Users\Contracts\CustomerTiers;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Models\WalletTransfer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The customers screen («کاربران»): a filterable, searchable page with each customer's counts, groups and loyalty tier
 * (CustomerTiers), and a customer's wallet ledger. Decisions about a customer are UserActions'.
 */
final class UserDirectory
{
    /** The latest lines a customer's ledger shows. */
    private const LEDGER_LINES = 50;

    /** Digits below this length search ids only, not phone numbers. */
    private const PHONE_MIN = 4;

    public function __construct(
        private readonly WalletService $wallet,
        private readonly Reviewers $reviewers,
        private readonly CustomerTiers $tiers,
        private readonly PhoneRequirement $phoneRule,
    ) {}

    /** A page of customers by status, role, group and loyalty tier, searched, newest first or by a column. */
    public function search(PageRequest $list): Page
    {
        $query = User::query()->withCount(self::counts())->addSelect(User::balanceColumn())->with('groups');

        $status = $list->enum('status', UserStatus::class);
        if ($status !== null) {
            $query->where('status', $status->value);
        }
        $role = $list->enum('role', UserRole::class);
        if ($role !== null) {
            $query->where('role', $role->value);
        }
        $group = $list->id('group');
        if ($group !== null) {
            $query->whereHas('groups', static fn(Builder $groups) => $groups->whereKey($group));
        }
        $this->tiers->narrow($query, $list->text('loyalty'));
        $list->search($query, self::applySearch(...));

        return Page::fetchTogether($query, $list, $this->presentAll(...), $list->sort([
            'joined' => 'id',
            'last_seen' => 'last_seen_at',
            'balance' => User::balanceOrder(),
            'orders' => 'orders_count',
            'services' => 'active_subscriptions_count',
        ], 'joined'));
    }

    /**
     * @return list<array<string, mixed>> The customer's latest ledger lines, newest first — a wallet transfer's with the
     *                                    other customer (WalletTransfers), and the names of the shop's admins who
     *                                    wrote lines by hand (Reviewers::names()), read for the page at once
     */
    public function ledger(User $user): array
    {
        $lines = $this->wallet->lines($user, self::LEDGER_LINES);
        $others = [];
        if ($lines->isNotEmpty()) {
            $ids = $lines->modelKeys();
            $transfers = WalletTransfer::query()->with(['sender', 'recipient'])->where(static fn(Builder $made) => $made->whereIn('debit_id', $ids)->orWhereIn('credit_id', $ids))->get();
            foreach ($transfers as $transfer) {
                $others[$transfer->debit_id] = $transfer->recipient;
                $others[$transfer->credit_id] = $transfer->sender;
            }
        }
        $names = $this->reviewers->names($lines->pluck('reviewer'));

        return $lines->map(fn(WalletTransaction $line): array => $this->line($line, $others[$line->id] ?? null, $names[$line->reviewer ?? ''] ?? null))->values()->all();
    }

    /** @return array<string, mixed> A line written now, with the name of the admin who wrote it. */
    public function presentTransaction(WalletTransaction $transaction): array
    {
        return $this->line($transaction, null, $this->reviewers->names([$transaction->reviewer])[$transaction->reviewer ?? ''] ?? null);
    }

    /**
     * @param User|null $counterpart A wallet transfer's line: whom the money went to, or came from
     * @param string|null $reviewerName The name of the admin who wrote it by hand (Reviewers::names())
     * @return array<string, mixed>
     */
    private function line(WalletTransaction $transaction, ?User $counterpart, ?string $reviewerName): array
    {
        return [
            'id' => $transaction->id,
            'type' => $transaction->type->value,
            'amount' => $transaction->amount,
            'balance_after' => $transaction->balance_after,
            'description' => $transaction->description,
            'reviewer' => $this->reviewers->present($transaction->reviewer),
            'reviewer_name' => $reviewerName,
            'counterpart' => $counterpart === null ? null : self::presentRef($counterpart),
            'created_at' => $transaction->created_at?->toIso8601String(),
        ];
    }

    /**
     * One row with its counts and loyalty tier, all read now (after an edit of a single user).
     *
     * @return array<string, mixed>
     * @throws ModelNotFoundException the account was merged into another meanwhile
     */
    public function presentWithCounts(User $user): array
    {
        return $this->presentAll(new Collection([$user->newQueryWithoutScopes()->withCount(self::counts())->with('groups')->findOrFail($user->id)]))[0];
    }

    /**
     * The rows, their loyalty tiers looked up together (CustomerTiers::tiersOf()): a page asks one query for them all.
     *
     * @param Collection<int, User> $users Their counts read with them (withCount()/loadCount()) and their groups loaded
     * @return list<array<string, mixed>>
     */
    private function presentAll(Collection $users): array
    {
        $tiers = $this->tiers->tiersOf(array_values($users->all()));

        return array_values($users->map(fn(User $user): array => $this->present($user, $tiers[$user->id] ?? null))->all());
    }

    /**
     * The customer as other screens refer to them: name, handle, Telegram id and email kept apart, plus our id.
     *
     * @return array{id: int, name: string|null, username: string|null, telegram_id: int|null, email: string|null}
     */
    public static function presentRef(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name(),
            'username' => $user->username,
            'telegram_id' => $user->telegram_id,
            'email' => $user->email,
        ];
    }

    /**
     * One table row, its counts read with it (withCount()/loadCount()).
     *
     * @param array{id: int, name: string}|null $loyalty Their loyalty tier now (CustomerTiers::tiersOf())
     * @return array<string, mixed>
     */
    private function present(User $user, ?array $loyalty): array
    {
        return self::presentRef($user) + [
            'phone' => $user->phone,
            // The shop's phone rule does not take that number now — another country's —: they are asked for another.
            'phone_refused' => $this->phoneRule->refuses($user),
            // Excused from the shop's phone rule: never asked for their number.
            'phone_exempt' => $user->phone_exempt,
            'status' => $user->status->value,
            'role' => $user->role->value,
            'balance' => $user->balance(),
            // Their own discount («تخفیف اختصاصی»), a percent off what they buy; 0 none.
            'discount_percent' => $user->discount_percent,
            'counts' => [
                'orders' => (int) $user->getAttribute('orders_count'),
                'subscriptions' => (int) $user->getAttribute('subscriptions_count'),
                'active_subscriptions' => (int) $user->getAttribute('active_subscriptions_count'),
            ],
            'groups' => $user->groups->map(static fn(CustomerGroup $group): array => CustomerGroups::presentRef($group))->values()->all(),
            // Their loyalty tier («سطح وفاداری»); null for none, and for one who goes without the perks.
            'loyalty' => $loyalty,
            'created_at' => $user->created_at?->toIso8601String(),
            'last_seen_at' => $user->last_seen_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int|string, string|\Closure> withCount()/loadCount() argument: plain counts plus that of the services
     *                                            in force.
     */
    private static function counts(): array
    {
        return [
            'orders',
            'subscriptions',
            'subscriptions as active_subscriptions_count' => static fn(Builder $q) => Subscription::inForce($q),
        ];
    }

    /**
     * A search as every list finds customers (User::matching()), plus the phone (phonePieces()) and our own id.
     *
     * @param Builder<User> $builder
     */
    private static function applySearch(Builder $builder, string $term, ?int $number): void
    {
        $phone = self::phonePieces($term);

        $builder->where(static function (Builder $q) use ($term, $phone, $number): void {
            User::matching($q, $term);
            foreach ($phone as $piece) {
                Page::orWhereContains($q, 'phone', $piece);
            }
            if ($number !== null) {
                $q->orWhere('id', $number);
            }
        });
    }

    /**
     * The pieces of a phone number a term may be — PHONE_MIN digits or more, a «+» before them and spaces or dashes
     * between allowed —: as typed, and — a local «0912…», or a «0098…» dialled from abroad — without the zeros it starts
     * with, as the «+98912…» a number is kept as holds it (PHONE_MIN digits or more again). None for anything else: a
     * couple of digits are an id, not a piece of every number.
     *
     * @return list<string>
     */
    private static function phonePieces(string $term): array
    {
        $digits = (string) preg_replace('/[\s-]+/u', '', ltrim($term, '+'));
        if (strlen($digits) < self::PHONE_MIN || !ctype_digit($digits)) {
            return [];
        }
        $dialled = preg_match('/^00?([1-9][0-9]*)\z/', $digits, $match) === 1 ? $match[1] : '';

        return strlen($dialled) >= self::PHONE_MIN ? [$digits, $dialled] : [$digits];
    }
}
