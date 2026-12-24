<?php

declare(strict_types=1);

namespace App\Modules\Agency\Services;

use App\Core\Database\OpenedRow;
use App\Core\Database\Sorting;
use App\Core\Database\UniqueName;
use App\Core\Exceptions\ValidationException;
use App\Modules\Agency\Exceptions\LevelInUseException;
use App\Modules\Agency\Models\AgencyLevel;
use App\Modules\Users\Models\User;
use App\Support\Input;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Text;
use App\Support\Validation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** The agency levels as the owner keeps them: a unique name and a price per GB, in the admin's order (also the bot's). */
final class AgencyLevels
{
    public const NAME_MAX = 32;
    public const PRICE_MAX = 100_000_000;

    private const TAKEN = 'سطحی با این نام وجود دارد.';
    private const DELETE_IN_USE = 'این سطح %s نماینده دارد (%s) و حذف نمی‌شود؛ اول سطح نماینده‌هایش را عوض کنید.';

    /** How many of a level's agents the refusal of its delete names. */
    private const NAMED = 3;

    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return list<array<string, mixed>> Every level in order, with its agent count. */
    public function all(): array
    {
        return AgencyLevel::query()->withCount('agents')->oldest('sort')->oldest('id')->get()->map($this->present(...))->values()->all();
    }

    /** @return Collection<int, AgencyLevel> Every level in order. */
    public function ordered(): Collection
    {
        return AgencyLevel::query()->oldest('sort')->oldest('id')->get();
    }

    /**
     * @param array<string, mixed> $input {name, price_per_gb}
     * @throws ValidationException
     */
    public function create(array $input): AgencyLevel
    {
        $level = new AgencyLevel(self::validate($input, new AgencyLevel()) + ['sort' => Sorting::next(AgencyLevel::class)]);
        UniqueName::save($level, self::TAKEN);

        return $level->loadCount('agents');
    }

    /**
     * @param array<string, mixed> $input {name, price_per_gb}, saved on the level as it was opened (OpenedRow)
     * @throws ValidationException
     */
    public function update(AgencyLevel $level, array $input): AgencyLevel
    {
        OpenedRow::save($level, $input, static fn() => UniqueName::save($level->fill(self::validate($input, $level)), self::TAKEN));

        return $level->loadCount('agents');
    }

    /**
     * Deletes a level no agent is on, in one statement that asks: an agent put on it meanwhile (another tab, the bot)
     * keeps it. The level is locked first, as a plan's is.
     *
     * @throws LevelInUseException while agents are on it, naming the first of them
     */
    public function delete(AgencyLevel $level): void
    {
        $this->db->transaction(static function () use ($level): void {
            AgencyLevel::query()->whereKey($level->id)->lockForUpdate()->value('id');
            $deleted = $level->newModelQuery()->whereKey($level->id)
                ->whereNotExists(static fn(QueryBuilder $agents) => $agents->from('users')->whereColumn('users.agency_level_id', 'agency_levels.id'))
                ->delete();
            $on = $deleted === 1 ? 0 : $level->agents()->count();
            if ($on === 0) {
                // Deleted, by this call or meanwhile (another tab).
                return;
            }

            $named = $level->agents()->oldest('id')->limit(self::NAMED)->get()->map(static fn(User $agent): string => Text::isolated($agent->name() ?? "#{$agent->id}"))->all();
            throw new LevelInUseException(sprintf(self::DELETE_IN_USE, Persian::number($on), implode('، ', $named) . ($on > self::NAMED ? ' و …' : '')));
        });
    }

    /** @param list<int> $ids The new order; levels left out keep their place after the listed ones. */
    public function reorder(array $ids): void
    {
        Sorting::reorder(AgencyLevel::class, $ids);
    }

    /** @return array<string, mixed> One row, its agents counted with it (withCount()/loadCount()). */
    public function present(AgencyLevel $level): array
    {
        return [
            'id' => $level->id,
            'name' => $level->name,
            'price_per_gb' => Money::normalize($level->price_per_gb),
            'sort' => $level->sort,
            'counts' => ['agents' => (int) $level->agents_count],
            'created_at' => $level->created_at?->toIso8601String(),
            'updated_at' => $level->updated_at?->toIso8601String(),
        ];
    }

    /** @return array{id: int, name: string, price_per_gb: string} A level as a row of another list carries it. */
    public static function presentRef(AgencyLevel $level): array
    {
        return ['id' => $level->id, 'name' => $level->name, 'price_per_gb' => Money::normalize($level->price_per_gb)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, price_per_gb: string}
     * @throws ValidationException
     */
    private static function validate(array $input, AgencyLevel $level): array
    {
        $errors = [];

        $name = Input::text($input, 'name');
        if (Text::blank($name)) {
            $errors['name'][] = 'نام سطح را وارد کنید؛ مثلا «برنزی» یا «طلایی».';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'][] = Validation::tooLong('نام سطح', self::NAME_MAX);
        } elseif (UniqueName::taken($level, $name)) {
            $errors['name'][] = self::TAKEN;
        }

        $price = Input::amount($input, 'price_per_gb');
        if ($price === null || $price <= 0) {
            $errors['price_per_gb'][] = 'قیمت هر گیگابایت را به تومان و بدون اعشار وارد کنید.';
        } elseif ($price > self::PRICE_MAX) {
            $errors['price_per_gb'][] = 'قیمت هر گیگابایت حداکثر ' . Money::format(self::PRICE_MAX) . ' است.';
        }

        ValidationException::ifAny($errors);

        return ['name' => $name, 'price_per_gb' => Money::normalize((int) $price)];
    }
}
