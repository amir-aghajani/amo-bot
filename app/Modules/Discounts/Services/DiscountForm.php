<?php

declare(strict_types=1);

namespace App\Modules\Discounts\Services;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Orders\Enums\OrderType;
use App\Support\Input;
use App\Support\LocalTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The fields a discount code's and a sale's forms share: the window, the kinds of order and the plans and categories
 * named. Each reader adds its refusals to `$errors` under its field, so a form reports every mistake at once.
 */
final class DiscountForm
{
    /** The form's plans with nothing chosen (plans()): every plan is said by naming none, never by ticking nothing. */
    public const NO_PLAN_CHOSEN = 'دست‌کم یک دسته یا پلن انتخاب کنید؛ برای همه پلن‌ها، «همه پلن‌ها» را انتخاب کنید.';

    private const NOT_A_MOMENT = 'زمان را به شکل روز و ساعت بنویسید.';
    private const BACKWARDS = 'زمان پایان باید بعد از زمان شروع باشد.';
    public const PAST_END = 'زمان پایان گذشته است؛ زمان دیرتری بنویسید، یا برای بدون پایان، خالی بگذارید.';

    /**
     * `starts_at` and `ends_at` as the panels send them — "2026-03-20T18:00" on the shop's clock (LocalTime::moment()),
     * whatever the admin's browser says, no later than the shop keeps (LocalTime::LAST_DAY) —, returned in UTC; blank or
     * null is open on that side. An end already past is refused, but for the one the row had when it was opened (`$ended`,
     * to the minute): a code that ended is still renamed.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @return array{starts_at: Carbon|null, ends_at: Carbon|null}
     */
    public static function window(array $input, array &$errors, ?Carbon $ended = null): array
    {
        $window = ['starts_at' => null, 'ends_at' => null];
        foreach (array_keys($window) as $field) {
            $moment = LocalTime::moment($input[$field] ?? null);
            if ($moment === false) {
                $errors[$field][] = self::NOT_A_MOMENT;

                continue;
            }
            if ($moment !== null && LocalTime::tooLate($moment)) {
                $errors[$field][] = LocalTime::tooLateFor($field === 'starts_at' ? 'زمان شروع' : 'زمان پایان') . '؛ برای بدون محدودیت، خالی بگذارید.';

                continue;
            }
            if ($field === 'ends_at' && $moment !== null && $moment->lessThanOrEqualTo(now()) && ($ended === null || !$moment->equalTo($ended->copy()->startOfMinute()))) {
                $errors[$field][] = self::PAST_END;

                continue;
            }
            $window[$field] = $moment;
        }
        if ($window['starts_at'] !== null && $window['ends_at'] !== null && $window['ends_at']->lessThanOrEqualTo($window['starts_at'])) {
            $errors['ends_at'][] = self::BACKWARDS;
        }

        return $window;
    }

    /** A kept moment as the APIs answer it: ISO 8601; null for none. */
    public static function moment(?\DateTimeInterface $moment): ?string
    {
        return $moment === null ? null : Carbon::instance($moment)->toIso8601String();
    }

    /**
     * The kinds of order named: null (or left out) for every kind a customer buys for themselves — naming them all is kept
     * as null too; naming none is refused.
     *
     * @param array<string, list<string>> $errors
     * @return list<string>|null
     */
    public static function kinds(mixed $value, array &$errors): ?array
    {
        if ($value === null) {
            return null;
        }
        $allowed = OrderType::FOR_THEMSELVES;
        if (!is_array($value) || !array_is_list($value) || count(array_filter($value, 'is_string')) !== count($value) || array_diff($value, $allowed) !== []) {
            $errors['order_types'][] = 'نوع سفارش باید ' . OrderType::forThemselvesInWords() . ' باشد.';

            return null;
        }
        $named = array_values(array_intersect($allowed, $value));
        if ($named === []) {
            $errors['order_types'][] = 'دست‌کم یک نوع سفارش را انتخاب کنید.';

            return null;
        }

        return count($named) === count($allowed) ? null : $named;
    }

    /**
     * The plans named one by one (`plan_ids`) and the categories whose plans it holds for, now and later (`category_ids`):
     * each a list of the shop's rows (ids()), null for none; both null for every plan. Both sent as lists and both empty
     * is a choice of nothing — «همه پلن‌ها» unticked and nothing ticked, or a code or sale whose categories and plans
     * were all deleted since —, refused under `plan_ids` rather than taken as every plan; a plan list sent empty alone,
     * by a client that knows of no categories, is every plan.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @return array{0: list<int>|null, 1: list<int>|null} The plans' ids and the categories'
     */
    public static function plans(array $input, array &$errors): array
    {
        $planIds = self::ids($input['plan_ids'] ?? null, 'plan_ids', Plan::query(), 'پلن', $errors);
        $categoryIds = self::ids($input['category_ids'] ?? null, 'category_ids', PlanCategory::query(), 'دسته', $errors);
        if (is_array($input['plan_ids'] ?? null) && is_array($input['category_ids'] ?? null) && $planIds === null && $categoryIds === null && !isset($errors['plan_ids']) && !isset($errors['category_ids'])) {
            $errors['plan_ids'][] = self::NO_PLAN_CHOSEN;
        }

        return [$planIds, $categoryIds];
    }

    /**
     * Rows named by id — the shop's plans, its plan categories, the servers —, each once and sorted; null (an empty list,
     * or left out) for every one (the categories: for none, the plans saying the rest — plans()).
     *
     * @param Builder<covariant Model> $rows
     * @param array<string, list<string>> $errors
     * @return list<int>|null
     */
    public static function ids(mixed $value, string $field, Builder $rows, string $noun, array &$errors): ?array
    {
        if ($value === null || $value === []) {
            return null;
        }
        $ids = is_array($value) && array_is_list($value) ? array_map(Input::integerOf(...), $value) : [null];
        if (in_array(null, $ids, true)) {
            $errors[$field][] = "{$noun} را از لیست انتخاب کنید.";

            return null;
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($rows->whereIn('id', $ids)->count() !== count($ids)) {
            $errors[$field][] = "یکی از {$noun}‌های انتخاب‌شده دیگر وجود ندارد.";

            return null;
        }
        sort($ids);

        return $ids;
    }

    /**
     * The names of the rows a whole list of codes, sales or gift offers names (named()), by id: one query, none when they name none.
     *
     * @param Collection<int, mixed> $lists Each one's ids, or null
     * @param Builder<covariant Model> $rows
     * @return array<mixed>
     */
    public static function names(Collection $lists, Builder $rows): array
    {
        $ids = $lists->flatten()->filter()->unique()->values()->all();

        return $ids === [] ? [] : $rows->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /**
     * The rows a code or a sale names, as the panels show them — those deleted since left out; null for "every one".
     *
     * @param list<int>|null $ids
     * @param array<mixed> $names names()'s
     * @return list<array{id: int, name: string}>|null
     */
    public static function named(?array $ids, array $names): ?array
    {
        if ($ids === null) {
            return null;
        }

        return array_values(array_map(
            static fn(int $id): array => ['id' => $id, 'name' => (string) $names[$id]],
            array_filter($ids, static fn(int $id): bool => isset($names[$id])),
        ));
    }
}
