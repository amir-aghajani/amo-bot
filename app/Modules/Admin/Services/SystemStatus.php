<?php

declare(strict_types=1);

namespace App\Modules\Admin\Services;

use App\Core\Application;
use App\Core\Scheduling\Scheduler;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Bots\Services\Bots;
use App\Modules\Telegram\BotSettings;
use App\Modules\Telegram\BotState;
use App\Support\PhpVersion;

/**
 * Whether the machinery behind the shop is alive (the owner's dashboard card; agents are not told about the installation):
 * the versions, the open shop's bot and the main bot (token, master switch, how updates arrive, the last one), and the
 * scheduler. The main bot is shown too because its mode is every bot's (BotWebhooks switches them all together).
 */
final class SystemStatus
{
    /** A poller that has not written its heartbeat for this long is taken as gone. */
    private const HEARTBEAT_MINUTES = 2;

    /**
     * A scheduler whose last run ended this long ago is taken as stopped. Far more than the minute between two runs: some
     * shared hosts run a cron only every quarter of an hour or once an hour, and a run writes its time as it ends, which
     * a large upload puts off by minutes.
     */
    private const SCHEDULER_MINUTES = 90;

    public function __construct(
        private readonly Scheduler $scheduler,
        private readonly BotSettings $botSettings,
        private readonly BotState $botState,
        private readonly Bots $bots,
    ) {}

    /** @return array<string, mixed> */
    public function present(): array
    {
        $shop = CurrentBot::get();
        $php = PhpVersion::host();
        $ran = $this->scheduler->lastRunAt();

        return [
            'version' => Application::VERSION,
            'php' => $php,
            // A PHP release with its branch's known security holes open (PhpVersion): the panel says so over every page.
            'php_safe' => PhpVersion::isSafe($php),
            'php_required' => PhpVersion::required($php),
            'bot' => ['id' => $shop->id] + $this->bot(),
            'main_bot' => CurrentBot::run(Bot::MAIN, fn(): array => $this->bot()),
            'cron' => [
                'last_run_at' => $ran?->format(DATE_ATOM),
                'running' => $ran !== null && $ran > now()->subMinutes(self::SCHEDULER_MINUTES),
                'tasks' => count($this->scheduler->tasks()),
            ],
        ];
    }

    /**
     * How the current bot runs: `mode` is webhook, polling (a heartbeat within HEARTBEAT_MINUTES) or offline.
     *
     * @return array{configured: bool, enabled: bool, username: string|null, mode: string, last_update_at: string|null}
     */
    private function bot(): array
    {
        $bot = CurrentBot::get();
        $polling = $this->botState->heartbeatAt()?->gt(now()->subMinutes(self::HEARTBEAT_MINUTES)) ?? false;

        return [
            'configured' => $this->bots->hasToken($bot),
            'enabled' => $this->botSettings->enabled(),
            'username' => $this->bots->username($bot) ?: null,
            'mode' => $this->botState->webhookUrl() !== null ? 'webhook' : ($polling ? 'polling' : 'offline'),
            'last_update_at' => $this->botState->lastUpdateAt()?->toIso8601String(),
        ];
    }
}
