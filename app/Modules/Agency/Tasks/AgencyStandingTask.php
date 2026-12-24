<?php

declare(strict_types=1);

namespace App\Modules\Agency\Tasks;

use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Agency\Services\AgencyStanding;
use App\Modules\Bots\Models\Bot;
use App\Modules\Settings\Services\Settings;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * The agents' terms of selling, every hour (AgencyStanding::judge()): an agency's end warned of ahead and written down
 * once passed, a Jalali month below the minimum warned of near its end and judged once it is over, and a shop suspended
 * for it let sell again once this month reaches it. Every agent's shop is gone through — one whose bot does not run (no
 * token, a problem) too, since its website still sells —, not shop by shop: the agents are the main shop's customers. One
 * that breaks is logged and stops no other. A run its time cut short is gone on from by the next: the last shop it
 * judged is kept meanwhile, so on a host with little time for a run the later shops have their turn too.
 */
final class AgencyStandingTask implements Task
{
    /** Where the last shop a run cut short judged is kept (its bot's id): the main shop's settings. */
    private const JUDGED = 'agency.standing_judged';

    public function __construct(
        private readonly AgencyStanding $standing,
        private readonly Budget $budget,
        private readonly LoggerInterface $logger,
        private readonly Settings $store,
    ) {}

    public function run(): void
    {
        $now = Carbon::now();
        $until = $this->budget->deadline();
        $kept = $this->store->get(self::JUDGED, 0, Bot::MAIN);
        $from = is_int($kept) ? $kept : 0;
        [$before, $after] = Bot::activeAgents()->with('agent')->oldest('id')->get()->partition(static fn(Bot $bot): bool => $bot->id <= $from);
        $judged = $from;
        foreach ([...$after, ...$before] as $bot) {
            if (microtime(true) >= $until) {
                if ($judged !== $from) {
                    $this->store->set(self::JUDGED, $judged, Bot::MAIN);
                }

                return;
            }
            $judged = $bot->id;

            try {
                $this->standing->judge($bot, $now);
            } catch (\Throwable $e) {
                $this->logger->error('The terms of selling of bot {bot} were not judged: {message}', ['bot' => $bot->id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
        if ($from !== 0) {
            $this->store->forget(self::JUDGED, Bot::MAIN);
        }
    }
}
