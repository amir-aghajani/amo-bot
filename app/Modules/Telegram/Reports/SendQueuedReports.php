<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Reports;

use App\Core\Http\AfterResponseJob;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Services\Bots;
use Psr\Log\LoggerInterface;

/**
 * After a web request's answer (AfterResponse), what it queued for the report groups goes out at once instead of at the
 * scheduler's next run (SendReportsTask): a receipt sent from the mini app or the website, a verdict or a reply in the
 * panel, a purchase a gateway confirmed. Each shop's queue in its own shop, only in the shops the scheduler works
 * through (Bots::shops(): the main one, an agent's while it serves) — an agent's whose agency ended keeps its rows
 * waiting, as the scheduler leaves them; one that fails is logged, the rest still go.
 */
final class SendQueuedReports implements AfterResponseJob
{
    public function __construct(
        private readonly ShopReports $reports,
        private readonly ReportSender $sender,
        private readonly Bots $bots,
        private readonly LoggerInterface $logger,
    ) {}

    public function afterResponse(): void
    {
        foreach ($this->reports->takeQueued() as $id) {
            try {
                $bot = $this->bots->find($id);
                if ($bot === null || !$bot->isServing()) {
                    continue;
                }
                CurrentBot::run($bot, fn(): int => $this->sender->flush());
            } catch (\Throwable $e) {
                // Still queued: the scheduler's round sends it.
                $this->logger->error('The report group\'s queue of bot #{bot} failed after the answer: {message}', ['bot' => $id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }
}
