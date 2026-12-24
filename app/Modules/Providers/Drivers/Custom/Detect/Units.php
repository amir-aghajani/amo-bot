<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * One unit for each field name of a description, wherever the field is — a create's `data_limit` and the answer's go
 * together —: a place that states its own unit keeps it; a place that states none takes the one another place of that
 * name states, else one guess (a traffic guessed as the unit the panel states for its other traffic). Two places of one
 * name stating different units are a conflict the owner confirms. Each decision is a Guess; UnitGuess makes it.
 */
final class Units
{
    public const TRAFFIC = 'traffic';
    public const MOMENT = 'moment';

    /** @var array<string, Guess> By kind and field name */
    private array $decided = [];

    /** @var array<string, list<string>> The units each kind and field name is stated in, each once */
    private array $stated = [];

    /**
     * Decide the unit of each of `$fields` (a `$kind`): what any of a name states first, then a guess for the rest.
     *
     * @param list<Field> $fields
     */
    public function learn(array $fields, string $kind): void
    {
        $guesses = [];
        foreach ($fields as $field) {
            $guess = $this->guess($field, $kind, null);
            $key = "{$kind}:{$field->name}";
            if ($guess->stated) {
                $this->decided[$key] ??= $guess;
                $this->stated[$key] = array_values(array_unique([...($this->stated[$key] ?? []), $guess->value]));
            } else {
                $guesses[$key] = $field;
            }
        }
        $stated = array_values(array_filter($this->decided, static fn(Guess $guess, string $key): bool => $guess->stated && str_starts_with($key, "{$kind}:"), ARRAY_FILTER_USE_BOTH));
        foreach ($guesses as $key => $field) {
            $this->decided[$key] ??= $this->guess($field, $kind, $kind === self::TRAFFIC ? ($stated[0] ?? null) : null);
        }
    }

    /** The unit of `$field` (a `$kind`): its own where it states one, else as learned for its name, else decided now. */
    public function of(Field $field, string $kind): Guess
    {
        $own = $this->guess($field, $kind, null);

        return $own->stated ? $own : ($this->decided["{$kind}:{$field->name}"] ??= $own);
    }

    /**
     * The units the places named as `$field` (a `$kind`) state, when they state more than one; [] for none.
     *
     * @return list<string>
     */
    public function conflict(Field $field, string $kind): array
    {
        $stated = $this->stated["{$kind}:{$field->name}"] ?? [];

        return count($stated) > 1 ? $stated : [];
    }

    private function guess(Field $field, string $kind, ?Guess $like): Guess
    {
        return $kind === self::TRAFFIC ? UnitGuess::traffic($field, $like) : UnitGuess::moment($field);
    }
}
