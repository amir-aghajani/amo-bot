<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Core\Database\OpenedRow;
use App\Core\Database\Sorting;
use App\Core\Database\UniqueName;
use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Telegram\Texts\PremiumText;
use App\Support\Input;
use App\Support\Text;
use App\Support\Validation;
use Illuminate\Database\Eloquent\Collection;

/**
 * Plan categories as the panels keep them (a name unique in the shop, and the premium emoji the bot draws for its leading
 * emoji — PremiumText), and the catalogue customers browse (catalogue()): the active categories with their sellable plans,
 * then a «سایر پلن‌ها» group for the rest; group() files any plans so.
 */
final class PlanCategoryService
{
    public const NAME_MAX = 64;
    private const TAKEN = 'دسته‌ای با این نام وجود دارد.';

    public function __construct(private readonly ServerSelector $selector) {}

    /** @return list<array<string, mixed>> Every category in display order with its plan count. */
    public function all(): array
    {
        return PlanCategory::query()->withCount('plans')->oldest('sort')->oldest('id')->get()->map($this->present(...))->values()->all();
    }

    /**
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    public function create(array $input): PlanCategory
    {
        $category = new PlanCategory(self::validate($input, new PlanCategory()) + ['sort' => Sorting::next(PlanCategory::class)]);
        UniqueName::save($category, self::TAKEN);

        return $category;
    }

    /**
     * @param array<string, mixed> $input The form, saved on the category as it was opened (OpenedRow)
     * @throws ValidationException
     */
    public function update(PlanCategory $category, array $input): PlanCategory
    {
        OpenedRow::save($category, $input, static fn() => UniqueName::save($category->fill(self::validate($input, $category)), self::TAKEN));

        return $category;
    }

    public function setActive(PlanCategory $category, bool $active): PlanCategory
    {
        $category->forceFill(['is_active' => $active])->save();

        return $category;
    }

    /** Its plans stay, uncategorised (their foreign key lets go of it): the shop lists them under "other". */
    public function delete(PlanCategory $category): void
    {
        $category->delete();
    }

    /**
     * New display order: the ids as they should appear; rows left out keep their place after the listed ones.
     *
     * @param list<int> $ids
     */
    public function reorder(array $ids): void
    {
        Sorting::reorder(PlanCategory::class, $ids);
    }

    /** Whether the shop asks for a category first: it does as soon as one active category exists. */
    public function isGrouped(): bool
    {
        return PlanCategory::active()->exists();
    }

    /**
     * What the customer browses: every active category in order (even an empty one), then the remaining sellable plans
     * as one group with a null category. Only plans that can be bought now are in: in the purchase lists
     * (Plan::purchasable(): not a plan only renewed) and sellable, each with its server choices (ServerSelector::offers(),
     * by plan id) — in a few queries however many plans.
     *
     * @return array{groups: list<array{category: PlanCategory|null, plans: Collection<int, Plan>}>, choices: array<int, list<array{server: Server, inbounds: Collection<int, ServerInbound>}>>}
     */
    public function catalogue(): array
    {
        $plans = Plan::purchasable()->get();
        $choices = $this->selector->offers($plans);
        $plans = $plans->filter(static fn(Plan $plan): bool => isset($choices[$plan->id]))->values();

        return ['groups' => $this->group($plans, everyCategory: true), 'choices' => $choices];
    }

    /**
     * `$plans` filed as customers browse them: under each active category in order, then — a null category, «سایر
     * پلن‌ها» — those of none or of one switched off. A category none of them is in is left out unless `$everyCategory`
     * (the catalogue lists an empty one too).
     *
     * @param Collection<int, Plan> $plans
     * @return list<array{category: PlanCategory|null, plans: Collection<int, Plan>}>
     */
    public function group(Collection $plans, bool $everyCategory = false): array
    {
        $categories = PlanCategory::active()->get()->keyBy('id');

        $groups = [];
        foreach ($categories as $category) {
            $listed = $plans->filter(static fn(Plan $plan): bool => $plan->category_id === $category->id)->values();
            if ($everyCategory || $listed->isNotEmpty()) {
                $groups[] = ['category' => $category, 'plans' => $listed];
            }
        }

        // Plans with no category, or whose category is switched off, are still for sale — as "other".
        $other = $plans->filter(static fn(Plan $plan): bool => $plan->category_id === null || !$categories->has($plan->category_id))->values();
        if ($other->isNotEmpty()) {
            $groups[] = ['category' => null, 'plans' => $other];
        }

        return $groups;
    }

    /** @return array<string, mixed> */
    public function present(PlanCategory $category): array
    {
        // A list counts every row's plans in its own query (all()); a row read on its own — an edit, a switch — has not.
        if (!array_key_exists('plans_count', $category->getAttributes())) {
            $category->loadCount('plans');
        }

        return [
            'id' => $category->id,
            'name' => $category->name,
            'emoji_id' => $category->emoji_id,
            'is_active' => $category->is_active,
            'sort' => $category->sort,
            'counts' => ['plans' => (int) $category->getAttribute('plans_count')],
            'created_at' => $category->created_at?->toIso8601String(),
            'updated_at' => $category->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, emoji_id: string|null, is_active: bool}
     * @throws ValidationException
     */
    private static function validate(array $input, PlanCategory $category): array
    {
        $name = Input::text($input, 'name');
        $refusal = match (true) {
            Text::blank($name) => 'نام دسته را وارد کنید؛ مثلا «ماهانه» یا «اقتصادی».',
            mb_strlen($name) > self::NAME_MAX => Validation::tooLong('نام دسته', self::NAME_MAX),
            UniqueName::taken($category, $name) => self::TAKEN,
            default => null,
        };
        $errors = $refusal === null ? [] : ['name' => [$refusal]];
        $emoji = PremiumText::nameEmoji($input, $name, $category->emoji_id, $errors);
        ValidationException::ifAny($errors);

        return ['name' => $name, 'emoji_id' => $emoji, 'is_active' => Input::active($input, $category->exists ? $category->is_active : null)];
    }
}
