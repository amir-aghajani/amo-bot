<?php

declare(strict_types=1);

namespace App\Modules\Updates\Tasks;

use App\Core\Scheduling\Task;
use App\Modules\Updates\MissingKeys;

/** Tells the owner once which keys an upgrade left out (MissingKeys): at the first run after it, whichever version's updater ran it. */
final class TellMissingKeysTask implements Task
{
    public function __construct(private readonly MissingKeys $keys) {}

    public function run(): void
    {
        $this->keys->tell();
    }
}
