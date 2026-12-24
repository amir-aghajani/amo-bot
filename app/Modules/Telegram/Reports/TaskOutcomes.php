<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Reports;

use App\Core\Scheduling\Outcomes;
use App\Modules\Bots\Models\Bot;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Settings\Services\Settings;

/**
 * A scheduled task that breaks told to the main bot's «خطاها» once, however many runs it fails, and once more when it
 * runs clean again. Which fail now is kept with the main shop's settings, each change written in one transaction with its
 * report, as a server's is (ServerHealth): a report the database refuses takes the change back, to be told next time.
 */
final class TaskOutcomes implements Outcomes
{
    /** The main shop's setting of the tasks that fail now: when each was first seen to (a unix time), by its key. */
    public const FAILING = 'schedule.failing';

    /** The names of what every run begins with (Scheduler::first()), which «زمان‌بندی کارها» does not list, by key. */
    private const FIRST = ['hear_held_requests' => 'ثبت خبرهایی که درگاه‌ها هنگام به‌روزرسانی فرستاده‌اند'];

    public function __construct(
        private readonly Settings $settings,
        private readonly ShopReports $reports,
    ) {}

    public function ran(string $key, bool $clean): void
    {
        if (isset($this->failing()[$key]) !== $clean) {
            return;
        }
        $this->settings->inTurn(function () use ($key, $clean): void {
            // As the table has it now: another process may have told it since.
            $failing = $this->failing();
            if (isset($failing[$key]) !== $clean) {
                return;
            }
            if ($clean) {
                unset($failing[$key]);
                $this->reports->taskMended(self::title($key));
            } else {
                $failing[$key] = now()->getTimestamp();
                $this->reports->taskBroke(self::title($key));
            }
            $this->settings->set(self::FAILING, $failing, Bot::MAIN);
        }, Bot::MAIN);
    }

    /** @return array<string, int> */
    private function failing(): array
    {
        $kept = $this->settings->get(self::FAILING, [], Bot::MAIN);

        return is_array($kept) ? $kept : [];
    }

    private static function title(string $key): string
    {
        return ScheduleSettings::TASKS[$key][0] ?? self::FIRST[$key] ?? $key;
    }
}
