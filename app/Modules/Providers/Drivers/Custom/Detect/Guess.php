<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * One choice UnitGuess made of a field: its value (a unit, a time format, a "no limit" convention), whether the
 * description states it (`stated`) or it was guessed, and why — in the owner's words, said beside it.
 */
final readonly class Guess
{
    public function __construct(
        public string $value,
        public bool $stated,
        public string $why,
    ) {}
}
