<?php

declare(strict_types=1);

namespace App\Core\Scheduling;

/**
 * Told how each task of a run went, to say so once where its owner reads it. Implemented by the Telegram module
 * (TaskOutcomes), so Core names no module.
 */
interface Outcomes
{
    /**
     * The task `$key` (Scheduler::key()) ran — in every shop, when it is a shop's —: `$clean`, or it threw in one of them
     * or could not be made.
     */
    public function ran(string $key, bool $clean): void;
}
