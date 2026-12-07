<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Reports;

use App\Core\Forms\Fields\Clock;
use App\Core\Forms\Fields\Toggle;
use App\Core\Forms\Form;
use App\Core\Scheduling\Scheduler;
use App\Modules\Bots\CurrentBot;
use App\Modules\Settings\DeclaresSettings;
use App\Modules\Settings\Services\Settings;

/**
 * Which report topics the admin wants: the `reports` group of the bot settings, a switch per topic, all on by default —
 * and the time of the shop's day the daily report («گزارش روزانه», DailyReport) of the day before is due from. An agent's
 * bot has no agency topic: agency news goes to the main bot's group.
 */
final class ReportSettings implements DeclaresSettings
{
    private readonly Clock $dailyTime;

    public function __construct(private readonly Settings $settings)
    {
        // Kept under the key it had while it held the hour alone (0.11.5 and before): an hour kept then reads on the dot.
        $this->dailyTime = new Clock('daily_report_time', 'reports.daily_hour', '00:00', 'ساعت گزارش روزانه', 'ساعت گزارش روزانه را به شکل ۰۹:۳۰ بنویسید، از ۰۰:۰۰ تا ۲۳:۵۹.');
    }

    /** @return list<Topic> The topics the current bot's group has: every one for the main bot, all but the agency's for an agent's. */
    public static function topics(): array
    {
        return CurrentBot::isMain() ? Topic::cases() : array_values(array_filter(Topic::cases(), static fn(Topic $topic): bool => $topic !== Topic::Agency));
    }

    public function groups(): array
    {
        return [new Form('reports', [...array_map(self::topicSwitch(...), self::topics()), $this->dailyTime])];
    }

    /** The minute of the shop's day (its zone's) the daily report of the day before is due from; 0 just after midnight. */
    public function dailyMinute(): int
    {
        return Scheduler::minuteOf($this->settings->read($this->dailyTime)) ?? 0;
    }

    /** Whether the admin wants this topic's reports. */
    public function enabled(Topic $topic): bool
    {
        return $this->settings->read(self::topicSwitch($topic));
    }

    /** A topic's switch: `report_<topic>` on the screen, `reports.topic.<topic>` in the settings. */
    private static function topicSwitch(Topic $topic): Toggle
    {
        return new Toggle('report_' . $topic->value, 'reports.topic.' . $topic->value, default: true);
    }
}
