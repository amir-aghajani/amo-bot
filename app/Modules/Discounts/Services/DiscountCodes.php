<?php

declare(strict_types=1);

namespace App\Modules\Discounts\Services;

use App\Core\Database\OpenedRow;
use App\Core\Database\Page;
use App\Core\Database\PageRequest;
use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Core\Security\ReadableCode;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Discounts\DTO\CodeTarget;
use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Discounts\Enums\CodeState;
use App\Modules\Discounts\Enums\DiscountSource;
use App\Modules\Discounts\Enums\DiscountType;
use App\Modules\Discounts\Exceptions\DiscountCodeRefusedException;
use App\Modules\Discounts\Exceptions\DiscountInUseException;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserDirectory;
use App\Support\Input;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Prices\PriceStyle;
use App\Support\Validation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Discount codes («کدهای تخفیف»): kept by the panels, made as an order's gift (gift()), and judged at every checkout by
 * apply(). A use is an order made with the code that is neither cancelled nor refunded. A quote counts uses without the
 * customer's own unpaid orders (their checkout may be reopening one); the order that takes a use counts again under the
 * code's row lock (lock(), reserve()), so the last use goes to one customer only.
 */
final class DiscountCodes
{
    /** A customer's codes that did not hold, in WRONG_WINDOW seconds — then a 429 until the window has room. */
    public const WRONG_CODES = 20;
    public const WRONG_WINDOW = 3600;

    public const CODE_MIN = 3;
    public const CODE_MAX = 32;
    public const NOTE_MAX = 191;
    public const USES_MAX = 1_000_000;

    public const NOT_FOUND = 'این کد تخفیف پیدا نشد.';
    public const OFF = 'این کد تخفیف فعال نیست.';
    public const NOT_YET = 'این کد تخفیف از %s فعال می‌شود.';
    public const ENDED = 'مهلت استفاده از این کد تخفیف تمام شده است.';
    public const WRONG_KIND = 'این کد تخفیف برای %s نیست.';
    public const WRONG_PLAN = 'این کد تخفیف برای این پلن نیست.';
    public const WRONG_SERVER = 'این کد تخفیف برای این سرور نیست.';
    public const FIRST_ONLY = 'این کد تخفیف فقط برای اولین خرید است.';
    public const TOO_LITTLE = 'این کد تخفیف برای سفارش‌های دست‌کم %s است.';
    public const NOTHING_TO_TAKE = 'مبلغ این سفارش صفر است و کد تخفیف لازم ندارد.';
    public const USED_UP = 'ظرفیت استفاده از این کد تخفیف تمام شده است.';
    public const USED_BY_YOU = 'سهم شما از این کد تخفیف تمام شده است.';

    /**
     * The use a new order would take is held by the customer's own other unpaid order, by its number (reserve()) — a
     * left-to-right mark before it, or in the bot's Persian line «#12» reads «12#».
     */
    public const HELD_BY_YOU = "این کد تخفیف روی سفارش پرداخت‌نشده دیگری از شما ثبت است (سفارش \u{200E}#%d)؛ آن سفارش را پرداخت کنید، یا صبر کنید تا مهلت پرداختش تمام شود و کد آزاد شود.";

    /** Typed by the one it was given to for a friend. */
    public const FOR_A_FRIEND = 'این کد را برای دوستتان گرفته‌اید؛ خودتان نمی‌توانید از آن استفاده کنید.';

    /** What a gifted code begins with, before its six letters: «GIFT-7K3M9Q». */
    public const GIFT_PREFIX = 'GIFT-';
    private const GIFT_LENGTH = 6;

    /** The note of a gifted code: the order it came with. */
    private const GIFT_NOTE = 'هدیه سفارش #%d';

    /** Weeks a gifted code no order used is kept after its last day. */
    public const GIFTED_KEEP_WEEKS = 8;

    private const CODE_PATTERN = '/^[\p{L}\p{N}_-]+\z/u';
    private const TAKEN = 'این کد در فروشگاه هست؛ کد دیگری بنویسید.';

    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * A code as typed, as it is kept and matched: without the invisible characters pasted with it (direction marks, a
     * half-space) and the spaces around, Latin digits, Persian «ی» and «ک», upper case.
     */
    public static function normalize(string $typed): string
    {
        $seen = preg_replace(['/\p{Cf}+/u', '/^\s+|\s+\z/u'], '', $typed) ?? $typed;

        return mb_strtoupper(Persian::letters(Persian::latinDigits($seen)));
    }

    /**
     * What the code `$typed` takes off `$amount` (the order's price after its automatic discount) for `$target`.
     *
     * @throws DiscountCodeRefusedException the code does not hold, worded for the customer
     */
    public function apply(User $user, string $typed, CodeTarget $target, string $amount): DiscountLine
    {
        $text = self::normalize($typed);
        $code = $text === '' || mb_strlen($text) > self::CODE_MAX ? null : DiscountCode::query()->where('code', $text)->first();
        // MySQL's collation finds a code whatever the accents typed («GÖÖD» finds «GOOD»): only the code itself holds, as
        // normalize() reads it (a row an older version kept otherwise holds too).
        if ($code === null || self::normalize($code->code) !== $text) {
            throw new DiscountCodeRefusedException(self::NOT_FOUND);
        }
        self::judge($code, $user, $target, $amount);
        $refusal = self::usesRefusal($code, ...self::uses($code, $user, sparingPending: true));
        if ($refusal !== null) {
            throw new DiscountCodeRefusedException($refusal);
        }

        return self::line($code, $amount);
    }

    /**
     * Whether the shop has a code `$user` might type now — switched on, not ended, no gift bound to someone else (or,
     * given for a friend, to themselves) nor used already —: checkouts offer one only then.
     */
    public function offered(User $user): bool
    {
        $now = now()->utc();

        return DiscountCode::query()
            ->where('enabled', true)
            ->where(static fn(Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->where(static fn(Builder $query) => $query->whereNull('user_id')->orWhere('user_id', $user->id))
            ->where(static fn(Builder $query) => $query->whereNull('not_user_id')->orWhere('not_user_id', '!=', $user->id))
            ->where(static fn(Builder $query) => $query->where('gifted', false)->orWhereDoesntHave('orders', self::used(...)))
            ->exists();
    }

    /**
     * The codes the customer's orders were given that are still good for something, soonest to end first, their own
     * before those for a friend (`not_user_id`): begun, not ended, switched on, and used by no order — but their own
     * unpaid one, which may be paid otherwise. present() them with own().
     *
     * @return list<DiscountCode>
     */
    public function ownOf(User $user): array
    {
        return array_values(DiscountCode::running()
            ->where('gifted', true)
            ->where(static fn(Builder $query) => $query->where('user_id', $user->id)->orWhere('not_user_id', $user->id))
            ->whereDoesntHave('orders', self::takenFrom($user))
            ->orderByRaw('CASE WHEN user_id IS NULL THEN 1 ELSE 0 END')
            ->orderBy('ends_at')
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * One of ownOf()'s as a customer's screen reads it: the code, what it takes off (`words`: «۲۰٪ تا سقف ۵۰٬۰۰۰ تومان»,
     * Toman in `$style`), until when, and whether it is for a friend's first purchase rather than their own next order.
     *
     * @return array{code: string, words: string, type: string, value: string|null, max_discount: string|null, for_friend: bool, ends_at: string|null}
     */
    public static function own(DiscountCode $code, PriceStyle $style): array
    {
        return [
            'code' => $code->code,
            'words' => self::off($code, $style),
            'type' => $code->type->value,
            'value' => $code->type === DiscountType::Free ? null : $code->value,
            'max_discount' => $code->max_discount,
            'for_friend' => $code->user_id === null,
            'ends_at' => DiscountForm::moment($code->ends_at),
        ];
    }

    /** What a code takes off, in words: «۲۰٪», «۲۰٪ تا سقف ۵۰٬۰۰۰ تومان», «۱۰٬۰۰۰ تومان», or «همه مبلغ». */
    public static function off(DiscountCode $code, PriceStyle $style): string
    {
        return match ($code->type) {
            DiscountType::Percent => Persian::percent((int) $code->value) . ($code->max_discount === null ? '' : ' تا سقف ' . $style->format($code->max_discount)),
            DiscountType::Fixed => $style->format($code->value),
            DiscountType::Free => 'همه مبلغ',
        };
    }

    /**
     * Makes the code an order gives its customer: «GIFT-» and six letters the shop has on no other code, good once, from
     * now for `$days` days. Theirs alone, on any order they buy for themselves — or, `$forFriend`, anyone's but theirs, on
     * a first purchase. Called inside the gift's own transaction.
     */
    public function gift(User $user, int $orderId, bool $percent, string $value, ?string $maxDiscount, int $days, bool $forFriend): DiscountCode
    {
        do {
            $text = self::GIFT_PREFIX . ReadableCode::make(self::GIFT_LENGTH);
        } while (DiscountCode::query()->where('code', $text)->exists());

        return DiscountCode::query()->create([
            'code' => $text,
            'note' => sprintf(self::GIFT_NOTE, $orderId),
            'type' => $percent ? DiscountType::Percent : DiscountType::Fixed,
            'value' => Money::normalize($value),
            'max_discount' => $percent ? $maxDiscount : null,
            'order_types' => $forFriend ? [OrderType::Purchase->value] : null,
            'first_purchase_only' => $forFriend,
            'starts_at' => now(),
            'ends_at' => now()->addDays(max(1, $days)),
            'max_uses' => 1,
            'per_user' => 1,
            'enabled' => true,
            'user_id' => $forFriend ? null : $user->id,
            'not_user_id' => $forFriend ? $user->id : null,
            'gifted' => true,
        ]);
    }

    /**
     * Whether a code was used: an order made with it was paid, whatever its delivery does, and not refunded since — an
     * unpaid one only holds its use. `$locking`: read under the code's row lock by a locking read, inside a transaction.
     */
    public static function wasUsed(int $codeId, bool $locking = false): bool
    {
        return Order::query()->where('discount_code_id', $codeId)->where(self::used(...))->when($locking, static fn(Builder $query) => $query->sharedLock())->toBase()->value('id') !== null;
    }

    /**
     * wasUsed() of many codes at once: those of them that were.
     *
     * @param list<int> $codeIds
     * @return list<int>
     */
    public static function usedAmong(array $codeIds): array
    {
        return $codeIds === [] ? [] : array_values(array_unique(array_map(intval(...), Order::query()->whereIn('discount_code_id', $codeIds)->where(self::used(...))->pluck('discount_code_id')->all())));
    }

    /**
     * Takes a gifted code back for its order's refund: switched off, used or not — the order that used it refunded later
     * gives its use back, to nobody. An order made with it, paid or not, keeps the price it was made at. False when it was
     * used: what it took off stands. Inside the refund's transaction, the code's row locked as reserve() locks it.
     */
    public function takeBack(int $codeId): bool
    {
        $code = DiscountCode::query()->whereKey($codeId)->lockForUpdate()->first();
        if ($code === null) {
            return true;
        }
        $used = self::wasUsed($codeId, locking: true);
        $code->update(['enabled' => false]);

        return !$used;
    }

    /**
     * Forgets the shop's gifted codes that ended GIFTED_KEEP_WEEKS ago and that no order but a cancelled one was made
     * with: nobody types them again, and a shop that gives one with every order would keep them for ever. Found plainly
     * and deleted one by one: one delete of them all would lock the codes and orders it reads until its end.
     */
    public function pruneGifted(): int
    {
        $ended = DiscountCode::query()
            ->where('gifted', true)
            ->where('ends_at', '<', now()->subWeeks(self::GIFTED_KEEP_WEEKS))
            ->whereDoesntHave('orders', self::keeping(...));
        $gone = 0;
        foreach ((clone $ended)->pluck('id') as $id) {
            $gone += (clone $ended)->whereKey($id)->delete();
        }

        return $gone;
    }

    /**
     * Runs `$judge` — something judging a code the customer typed — against their budget of wrong codes: the try is
     * counted first, and given back unless the code was refused. A spent budget is a 429 whatever is typed.
     *
     * @template T
     * @param \Closure(): T $judge
     * @param-immediately-invoked-callable $judge
     * @return T
     * @throws TooManyAttemptsException
     * @throws DiscountCodeRefusedException `$judge`'s: the code does not hold (the try kept)
     */
    public function tried(User $user, \Closure $judge): mixed
    {
        $key = 'discount-code|' . $user->id;
        $this->limiter->enforce([[$key, self::WRONG_CODES, self::WRONG_WINDOW]], 'کدهای تخفیف اشتباه زیادی فرستاده‌اید');

        try {
            $result = $judge();
        } catch (\Throwable $e) {
            if (!$e instanceof DiscountCodeRefusedException) {
                $this->limiter->release($key);
            }
            throw $e;
        }
        $this->limiter->release($key);

        return $result;
    }

    /**
     * Locks the code's row for the transaction that takes a use of it (reserve()) or deletes it: before that transaction
     * reads anything plainly, or it could miss the order another customer just made with the code.
     */
    public static function lock(int $codeId): void
    {
        DiscountCode::query()->whereKey($codeId)->lockForUpdate()->value('id');
    }

    /**
     * Takes one use of the code for the order the customer's checkout is creating. Called inside OrderService::open()'s
     * transaction, which locked the code's row before it read anything (lock()): the uses are counted again as they are
     * now, by a plain read that holds up no other code's order, so two customers cannot both take its last use. A use
     * held by the customer's own other unpaid order (the quote spared it) is said so, with that order's number: paying
     * it uses the code there, and its payment time running out frees it (ExpireOrdersTask).
     *
     * @throws DiscountCodeRefusedException switched off, gone, or no use left
     */
    public function reserve(int $codeId, User $user): void
    {
        $code = DiscountCode::query()->whereKey($codeId)->lockForUpdate()->first();
        if ($code === null || !$code->enabled) {
            throw new DiscountCodeRefusedException($code === null ? self::NOT_FOUND : self::OFF);
        }
        $bound = self::boundRefusal($code, $user);
        if ($bound !== null) {
            throw new DiscountCodeRefusedException($bound);
        }
        $refusal = self::usesRefusal($code, ...self::uses($code, $user, sparingPending: false));
        if ($refusal === null) {
            return;
        }

        $held = $code->orders()->where('user_id', $user->id)->where('status', OrderStatus::Pending->value)->latest('id')->value('id');
        if ($held !== null && self::usesRefusal($code, ...self::uses($code, $user, sparingPending: true)) === null) {
            throw new DiscountCodeRefusedException(sprintf(self::HELD_BY_YOU, $held));
        }

        throw new DiscountCodeRefusedException($refusal);
    }

    /**
     * The panels' list: the codes the shop made — with `gifted` = 1 those its orders' gifts made, and whose each is,
     * instead —, newest first, with its uses and whether it is kept. Searched by its text or its note, the gifted codes are
     * looked in too, as a row named by its number (`#12`) is found whichever it is: each row says which it is (`gifted`).
     */
    public function page(PageRequest $list): Page
    {
        $gifted = $list->text('gifted') === '1';
        $query = DiscountCode::query()
            ->withCount(['orders as uses' => self::counted(...)])
            ->withExists(['orders as kept' => self::keeping(...)])
            ->when($gifted ? $list->row() === null : $list->term === '', static fn(Builder $query) => $query->where('gifted', $gifted))
            ->orderByDesc('id');
        $list->search($query, static function (Builder $query, string $term): void {
            $query->where(static function (Builder $match) use ($term): void {
                Page::whereContains($match, 'code', self::normalize($term));
                Page::orWhereContains($match, 'note', $term);
            });
        });

        return Page::fetchTogether($query, $list, $this->presentAll(...));
    }

    /**
     * @param array<string, mixed> $input
     * @throws ValidationException every refusal at once
     */
    public function create(array $input): DiscountCode
    {
        $code = new DiscountCode();
        $this->save($code, $input);

        return $code;
    }

    /**
     * @param array<string, mixed> $input The whole form, saved on the code as it was opened (OpenedRow)
     * @throws ValidationException every refusal at once
     */
    public function update(DiscountCode $code, array $input): DiscountCode
    {
        OpenedRow::save($code, $input, fn() => $this->save($code, $input));

        return $code;
    }

    public function setEnabled(DiscountCode $code, bool $enabled): DiscountCode
    {
        $code->update(['enabled' => $enabled]);

        return $code;
    }

    /**
     * Deletes a code no order but a cancelled one was made with; one with others — open, paid, refunded since — is kept
     * for their history (switch it off instead), refunded ones said apart: they count no use. Asked under the code's row
     * lock, or an order made with it at that moment would lose the code it names.
     *
     * @throws DiscountInUseException
     */
    public function delete(DiscountCode $code): void
    {
        $this->db->transaction(static function () use ($code): void {
            self::lock($code->id);
            if ($code->orders()->where(self::counted(...))->exists()) {
                throw new DiscountInUseException();
            }
            if ($code->orders()->where('status', OrderStatus::Refunded->value)->exists()) {
                throw DiscountInUseException::refunded();
            }
            $code->delete();
        });
    }

    /** @return array<string, mixed> One code as the panels show it, its uses and whether it is kept read with it. */
    public function present(DiscountCode $code): array
    {
        $code->loadCount(['orders as uses' => self::counted(...)])->loadExists(['orders as kept' => self::keeping(...)]);

        return $this->presentAll(new Collection([$code]))[0];
    }

    /**
     * Codes as the panels show them, with their uses (withCount `uses`) and whether an order keeps them (withExists
     * `kept`: `deletable` says up front what delete() would answer); the plans, categories and servers they name are
     * read once for the whole list.
     *
     * @param Collection<int, DiscountCode> $codes
     * @return list<array<string, mixed>>
     */
    private function presentAll(Collection $codes): array
    {
        $plans = DiscountForm::names($codes->pluck('plan_ids'), Plan::query());
        $categories = DiscountForm::names($codes->pluck('category_ids'), PlanCategory::query());
        $servers = DiscountForm::names($codes->pluck('server_ids'), Server::query());
        // Whose a gifted code is; the shop's own codes, bound to nobody, read nothing.
        $codes->loadMissing(['user', 'giver']);

        return array_values($codes->map(static fn(DiscountCode $code): array => [
            'id' => $code->id,
            'code' => $code->code,
            'note' => $code->note,
            'type' => $code->type->value,
            'value' => $code->type === DiscountType::Free ? null : $code->value,
            'max_discount' => $code->max_discount,
            'min_amount' => $code->min_amount,
            'order_types' => $code->order_types,
            'plans' => DiscountForm::named($code->plan_ids, $plans),
            'categories' => DiscountForm::named($code->category_ids, $categories),
            'servers' => DiscountForm::named($code->server_ids, $servers),
            'first_purchase_only' => $code->first_purchase_only,
            'starts_at' => DiscountForm::moment($code->starts_at),
            'ends_at' => DiscountForm::moment($code->ends_at),
            'max_uses' => $code->max_uses,
            'per_user' => $code->per_user,
            'enabled' => $code->enabled,
            'uses' => (int) $code->uses,
            'deletable' => $code->kept !== true,
            'state' => self::state($code)->value,
            'gifted' => $code->gifted,
            'user' => $code->user === null ? null : UserDirectory::presentRef($code->user),
            'giver' => $code->giver === null ? null : UserDirectory::presentRef($code->giver),
            'created_at' => $code->created_at?->toIso8601String(),
            'updated_at' => $code->updated_at?->toIso8601String(),
        ])->all());
    }

    /** The panels' badge: its window's state, or used up while that is active. */
    private static function state(DiscountCode $code): CodeState
    {
        $state = $code->windowState();

        return $state === CodeState::Active && $code->max_uses !== null && (int) $code->uses >= $code->max_uses ? CodeState::UsedUp : $state;
    }

    /**
     * Whether the code holds for the order — everything but its uses. Its least order's amount in the style of the customer
     * the work answers (CustomerPriceStyle): a refusal is theirs alone.
     *
     * @throws DiscountCodeRefusedException
     */
    private static function judge(DiscountCode $code, User $user, CodeTarget $target, string $amount): void
    {
        $state = $code->windowState();
        $refusal = self::boundRefusal($code, $user) ?? match (true) {
            $state === CodeState::Off => self::OFF,
            $state === CodeState::Scheduled => sprintf(self::NOT_YET, Persian::date($code->starts_at, withTime: true)),
            $state === CodeState::Ended => self::ENDED,
            !$code->takesKind($target->kind) => sprintf(self::WRONG_KIND, $target->kind->label()),
            !$code->takesPlan($target->planId, $target->categoryId) => self::WRONG_PLAN,
            !$code->takesServer($target->serverId) => self::WRONG_SERVER,
            !Money::isPositive($amount) => self::NOTHING_TO_TAKE,
            $code->min_amount !== null && Money::compare($amount, $code->min_amount) < 0 => sprintf(self::TOO_LITTLE, CustomerPriceStyle::orCanonical()->format($code->min_amount)),
            $code->first_purchase_only && ($user->boughtElsewhere() || Order::boughtBy($user->id)->exists()) => self::FIRST_ONLY,
            default => null,
        };
        if ($refusal !== null) {
            throw new DiscountCodeRefusedException($refusal);
        }
    }

    /** Why a code bound to one customer is not `$user`'s to use: another's is no code of theirs; null for any other. */
    private static function boundRefusal(DiscountCode $code, User $user): ?string
    {
        return match (true) {
            $code->user_id !== null && $code->user_id !== $user->id => self::NOT_FOUND,
            $code->not_user_id === $user->id => self::FOR_A_FRIEND,
            default => null,
        };
    }

    /**
     * The code's uses in all and the customer's own. With `$sparingPending`, the customer's own unpaid orders are left
     * out: a checkout opened again finds its open order and takes no new use.
     *
     * @return array{int, int}
     */
    private static function uses(DiscountCode $code, User $user, bool $sparingPending): array
    {
        $row = Order::query()
            ->where('discount_code_id', $code->id)
            ->where(self::counted(...))
            ->when($sparingPending, static fn(Builder $query) => $query->where(static fn(Builder $spared) => $spared
                ->where('user_id', '!=', $user->id)
                ->orWhere('status', '!=', OrderStatus::Pending->value)))
            ->toBase()
            ->selectRaw('COUNT(*) AS uses_all, COALESCE(SUM(CASE WHEN user_id = ? THEN 1 ELSE 0 END), 0) AS uses_theirs', [$user->id])
            ->first();

        return [(int) ($row->uses_all ?? 0), (int) ($row->uses_theirs ?? 0)];
    }

    /** Why the code has no use left for the customer, by its uses in all and theirs; null while it has. */
    private static function usesRefusal(DiscountCode $code, int $all, int $theirs): ?string
    {
        return match (true) {
            $code->max_uses !== null && $all >= $code->max_uses => self::USED_UP,
            $code->per_user !== null && $theirs >= $code->per_user => self::USED_BY_YOU,
            default => null,
        };
    }

    /** What the code takes off `$amount`: its percent (up to its cap), its Toman, or all of it — never more than `$amount`. */
    private static function line(DiscountCode $code, string $amount): DiscountLine
    {
        $off = match ($code->type) {
            DiscountType::Percent => Money::percentOf($amount, (int) $code->value),
            DiscountType::Fixed => Money::normalize($code->value),
            DiscountType::Free => Money::normalize($amount),
        };
        if ($code->type === DiscountType::Percent && $code->max_discount !== null && Money::compare($off, $code->max_discount) > 0) {
            $off = Money::normalize($code->max_discount);
        }
        if (Money::compare($off, $amount) > 0) {
            $off = Money::normalize($amount);
        }

        return new DiscountLine(
            DiscountSource::Code,
            'کد ' . $code->code,
            $off,
            $code->type === DiscountType::Percent ? (int) $code->value : null,
            $code->id,
            code: $code->code,
            firstOnly: $code->first_purchase_only,
        );
    }

    /**
     * An order that counts as a use of its code: anything but cancelled unpaid or refunded, which give the use back.
     *
     * @param Builder<Order> $query
     */
    private static function counted(Builder $query): void
    {
        $query->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::Refunded->value]);
    }

    /**
     * An order that took a code from the customer: any that counts as its use, but their own not paid yet.
     *
     * @return \Closure(Builder<Order>): void
     */
    private static function takenFrom(User $user): \Closure
    {
        return static function (Builder $query) use ($user): void {
            self::counted($query);
            $query->whereNot(static fn(Builder $own) => $own->where('user_id', $user->id)->where('status', OrderStatus::Pending->value));
        };
    }

    /**
     * An order that used its code for good: paid, and not refunded since.
     *
     * @param Builder<Order> $query
     */
    private static function used(Builder $query): void
    {
        $query->whereNotIn('status', [OrderStatus::Pending->value, OrderStatus::Cancelled->value, OrderStatus::Refunded->value]);
    }

    /**
     * An order that keeps its code from being deleted (delete()): anything but cancelled unpaid — a refunded one too, for
     * its history.
     *
     * @param Builder<Order> $query
     */
    private static function keeping(Builder $query): void
    {
        $query->where('status', '!=', OrderStatus::Cancelled->value);
    }

    /**
     * The form checked whole, every refusal at once, then kept. A code taken by another save at the same moment is
     * refused by the table's unique index the same way.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    private function save(DiscountCode $code, array $input): void
    {
        $errors = [];

        $text = self::normalize(Input::text($input, 'code'));
        if ($text === '') {
            $errors['code'][] = 'کد را بنویسید.';
        } elseif (mb_strlen($text) < self::CODE_MIN || mb_strlen($text) > self::CODE_MAX || preg_match(self::CODE_PATTERN, $text) !== 1) {
            $errors['code'][] = sprintf('کد باید %d تا %d حرف، رقم، خط تیره یا زیرخط باشد، بدون فاصله.', self::CODE_MIN, self::CODE_MAX);
        } elseif (DiscountCode::query()->where('code', $text)->when($code->exists, static fn(Builder $query) => $query->whereKeyNot($code->id))->exists()) {
            $errors['code'][] = self::TAKEN;
        }

        $type = DiscountType::tryFrom(Input::text($input, 'type'));
        if ($type === null) {
            $errors['type'][] = 'نوع تخفیف باید درصدی، مبلغ ثابت یا رایگان باشد.';
        }
        $value = '0.00';
        $maxDiscount = null;
        if ($type === DiscountType::Percent) {
            $percent = Input::wholeOf($input['value'] ?? null);
            if ($percent === null || $percent < Validation::PERCENT_MIN || $percent > Validation::PERCENT_MAX) {
                $errors['value'][] = Validation::percentRange('درصد تخفیف');
            } else {
                $value = Money::normalize($percent);
            }
            $maxDiscount = self::amountOrNull($input, 'max_discount', 'سقف تخفیف', $errors, least: 1);
        } elseif ($type === DiscountType::Fixed) {
            $amount = self::amountOrNull($input, 'value', 'مبلغ تخفیف', $errors, least: 1);
            if ($amount !== null) {
                $value = $amount;
            } elseif (!isset($errors['value'])) {
                $errors['value'][] = 'مبلغ تخفیف را به تومان بنویسید.';
            }
        }
        $minAmount = self::amountOrNull($input, 'min_amount', 'حداقل مبلغ سفارش', $errors, least: 0);

        $orderTypes = DiscountForm::kinds($input['order_types'] ?? null, $errors);
        [$planIds, $categoryIds] = DiscountForm::plans($input, $errors);
        // A server the owner keeps from an agent's shop is none of its choices.
        $serverIds = DiscountForm::ids($input['server_ids'] ?? null, 'server_ids', Server::shown(), 'سرور', $errors);
        if (!Input::isBoolean($input['first_purchase_only'] ?? null)) {
            $errors['first_purchase_only'][] = Validation::NOT_A_SWITCH;
        }
        if (!Input::isBoolean($input['enabled'] ?? null)) {
            $errors['enabled'][] = Validation::NOT_A_SWITCH;
        }
        $window = DiscountForm::window($input, $errors, $code->ends_at);
        $maxUses = self::countOrNull($input, 'max_uses', 'سقف کل استفاده', $errors);
        $perUser = self::countOrNull($input, 'per_user', 'سقف استفاده هر مشتری', $errors);
        $note = Input::text($input, 'note');
        if (mb_strlen($note) > self::NOTE_MAX) {
            $errors['note'][] = Validation::tooLong('یادداشت', self::NOTE_MAX);
        }
        if ($errors !== [] || $type === null) {
            throw new ValidationException($errors);
        }

        $code->fill([
            'code' => $text,
            'note' => $note === '' ? null : $note,
            'type' => $type,
            'value' => $value,
            'max_discount' => $maxDiscount,
            'min_amount' => $minAmount,
            'order_types' => $orderTypes,
            'plan_ids' => $planIds,
            'category_ids' => $categoryIds,
            'server_ids' => $serverIds,
            'first_purchase_only' => Input::truthy($input['first_purchase_only']),
            'starts_at' => $window['starts_at'],
            'ends_at' => $window['ends_at'],
            'max_uses' => $maxUses,
            'per_user' => $perUser,
            'enabled' => Input::truthy($input['enabled']),
        ]);
        try {
            $code->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::on('code', self::TAKEN);
        }
    }

    /**
     * Whole Toman from `$least` up, or null when blank or left out (Input::optionalAmountOf()); refused under `$field` in
     * `$label`'s words.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function amountOrNull(array $input, string $field, string $label, array &$errors, int $least): ?string
    {
        $amount = Input::optionalAmountOf($input[$field] ?? null, $least, Money::AMOUNT_MAX);
        if ($amount === false) {
            $errors[$field][] = Validation::notWholeToman($label);

            return null;
        }

        return $amount;
    }

    /**
     * A count of uses from 1 up, or null (no limit) when blank or left out.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function countOrNull(array $input, string $field, string $label, array &$errors): ?int
    {
        $value = $input[$field] ?? null;
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        $count = Input::wholeOf($value);
        if ($count === null || $count < 1 || $count > self::USES_MAX) {
            $errors[$field][] = "{$label} باید عددی از 1 به بالا باشد؛ خالی یعنی بدون سقف.";

            return null;
        }

        return $count;
    }
}
