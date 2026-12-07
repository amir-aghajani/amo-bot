<?php

declare(strict_types=1);

namespace App\Core\Forms\Fields;

use App\Core\Forms\FieldSpec;
use App\Core\Forms\FieldType;
use App\Core\Scheduling\Scheduler;
use App\Support\Input;

/**
 * A time of the day, "HH:MM" (Scheduler::CLOCK_PATTERN), always set. What is typed is read first
 * (Scheduler::typedClock(): Persian digits, a bare hour, one digit for the hour or the minute), then anything that is no
 * time of day is refused in `mismatch`'s words. A whole hour kept (0 to 23) reads as that hour on the dot: a setting that
 * held only the hour before keeps its key.
 *
 * @extends Field<string>
 */
final class Clock extends Field
{
    public function __construct(
        string $name,
        string $key,
        string $default,
        /** What the messages call it */
        public readonly string $label,
        private readonly string $mismatch,
        ?FieldSpec $spec = null,
    ) {
        if (Scheduler::minuteOf($default) === null) {
            throw new \LogicException("The clock \"{$name}\" defaults to \"{$default}\", which is no time of day.");
        }
        parent::__construct($name, $key, $default, $spec);
    }

    public function type(): FieldType
    {
        return FieldType::Text;
    }

    public function required(): bool
    {
        return true;
    }

    /** Text, or a bare number as an hour; anything else (true, 21.30, a list) is no clock typed: refused in `mismatch`'s words. */
    public function read(array $input, mixed $kept): string
    {
        $raw = $input[$this->name] ?? null;
        if ($raw !== null && !is_string($raw) && !is_int($raw)) {
            throw new FieldRefused($this->mismatch);
        }
        $value = Scheduler::typedClock(Input::text($input, $this->name));
        if ($value === '') {
            throw new FieldRefused("{$this->label} را وارد کنید.");
        }
        if (Scheduler::minuteOf($value) === null) {
            throw new FieldRefused($this->mismatch);
        }

        return $value;
    }

    public function cast(mixed $kept): string
    {
        if (is_int($kept)) {
            return $kept >= 0 && $kept <= 23 ? sprintf('%02d:00', $kept) : $this->default;
        }

        return is_string($kept) && Scheduler::minuteOf($kept) !== null ? $kept : $this->default;
    }
}
