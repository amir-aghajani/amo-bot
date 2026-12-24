<?php

declare(strict_types=1);

namespace App\Modules\Discounts\Services;

use App\Core\Database\KeyedRequest;
use App\Core\Database\KeyedRequests;
use App\Core\Database\OpenedRow;
use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Discounts\Models\Sale;
use App\Support\Input;
use App\Support\Text;
use App\Support\Validation;
use Illuminate\Database\Eloquent\Collection;

/**
 * The shop's timed sales («فروش ویژه») as the panels keep them. Deleting a sale changes no order it discounted: each
 * order keeps its own discount lines.
 */
final class Sales
{
    public const NAME_MAX = 64;

    public function __construct(private readonly KeyedRequests $requests) {}

    /**
     * Every sale, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return $this->presentAll(Sale::query()->orderByDesc('id')->get());
    }

    /**
     * A new sale — under the request's Idempotency-Key `$key`, when it sent one, made once: the same request again answers
     * the sale the key made, as it is now.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException every refusal at once
     * @throws KeyReusedException 422 on `idempotency_key`: the key was another request's
     */
    public function create(array $input, ?string $key = null): Sale
    {
        $fields = self::read(new Sale(), $input);
        $request = KeyedRequest::of($key, CurrentBot::forNewRow(), 'sale', ['sale' => json_encode($fields, JSON_THROW_ON_ERROR)]);
        $sale = null;
        $earlier = $this->requests->record($request, static function () use ($fields, &$sale): int {
            $sale = Sale::query()->create($fields);

            return $sale->id;
        });

        return $sale ?? Sale::query()->findOrFail((int) $earlier);
    }

    /**
     * @param array<string, mixed> $input The whole form, saved on the sale as it was opened (OpenedRow)
     * @throws ValidationException every refusal at once
     */
    public function update(Sale $sale, array $input): Sale
    {
        OpenedRow::save($sale, $input, static fn() => $sale->fill(self::read($sale, $input))->save());

        return $sale;
    }

    public function setEnabled(Sale $sale, bool $enabled): Sale
    {
        $sale->update(['enabled' => $enabled]);

        return $sale;
    }

    public function delete(Sale $sale): void
    {
        $sale->delete();
    }

    /** @return array<string, mixed> One sale as the panels show it. */
    public function present(Sale $sale): array
    {
        return $this->presentAll(new Collection([$sale]))[0];
    }

    /**
     * Sales as the panels show them, the plans and categories they name read once for the whole list.
     *
     * @param Collection<int, Sale> $sales
     * @return list<array<string, mixed>>
     */
    private function presentAll(Collection $sales): array
    {
        $plans = DiscountForm::names($sales->pluck('plan_ids'), Plan::query());
        $categories = DiscountForm::names($sales->pluck('category_ids'), PlanCategory::query());

        return array_values($sales->map(static fn(Sale $sale): array => [
            'id' => $sale->id,
            'name' => $sale->name,
            'percent' => $sale->percent,
            'order_types' => $sale->order_types,
            'plans' => DiscountForm::named($sale->plan_ids, $plans),
            'categories' => DiscountForm::named($sale->category_ids, $categories),
            'starts_at' => DiscountForm::moment($sale->starts_at),
            'ends_at' => DiscountForm::moment($sale->ends_at),
            'enabled' => $sale->enabled,
            'state' => $sale->windowState()->value,
            'created_at' => $sale->created_at?->toIso8601String(),
            'updated_at' => $sale->updated_at?->toIso8601String(),
        ])->all());
    }

    /**
     * The form's fields as `$sale` keeps them, every refusal at once.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws ValidationException
     */
    private static function read(Sale $sale, array $input): array
    {
        $errors = [];
        $name = Input::text($input, 'name');
        if (Text::blank($name)) {
            $errors['name'][] = 'نام فروش ویژه را بنویسید.';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'][] = Validation::tooLong('نام', self::NAME_MAX);
        }
        $percent = Input::wholeOf($input['percent'] ?? null);
        if ($percent === null || $percent < Validation::PERCENT_MIN || $percent > Validation::PERCENT_MAX) {
            $errors['percent'][] = Validation::percentRange('درصد تخفیف');
        }
        $orderTypes = DiscountForm::kinds($input['order_types'] ?? null, $errors);
        [$planIds, $categoryIds] = DiscountForm::plans($input, $errors);
        if (!Input::isBoolean($input['enabled'] ?? null)) {
            $errors['enabled'][] = Validation::NOT_A_SWITCH;
        }
        $window = DiscountForm::window($input, $errors, $sale->ends_at);
        ValidationException::ifAny($errors);

        return [
            'name' => $name,
            'percent' => $percent,
            'order_types' => $orderTypes,
            'plan_ids' => $planIds,
            'category_ids' => $categoryIds,
            'starts_at' => $window['starts_at'],
            'ends_at' => $window['ends_at'],
            'enabled' => Input::truthy($input['enabled']),
        ];
    }
}
