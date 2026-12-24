<?php

declare(strict_types=1);

namespace App\Core\Scheduling;

use App\Core\Exceptions\ShopBusyException;
use App\Core\Support\FileLock;
use App\Core\Support\Sleeper;
use Psr\Log\LoggerInterface;

/**
 * One long work on the whole shop at a time (ShopWork): an install never swaps the code under a restore or an import, nor
 * upgrades a database half restored. Each work holds a lock file of its own, so the one refused learns which one runs.
 * An install and a restore hold the scheduler off too, once the run under way has ended; an import's steps, a second apart
 * for as long as it takes, run beside it.
 */
final class ShopWorks
{
    /** How long an install or a restore waits for a scheduler run under way to end. */
    private const SCHEDULER_WAIT_SECONDS = 60;

    public function __construct(
        /** The folder of the works' lock files. */
        private readonly string $folder,
        /** The scheduler's lock (Scheduler): held, no scheduled run starts. */
        private readonly string $schedulerLock,
        private readonly Sleeper $sleeper,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Hold the shop for `$work`. Where the disk keeps no locks it goes ahead, said in the log: what a work must do once is
     * its own guard there (a restore's token), and an update and an import do not start on such a disk at all.
     *
     * @throws ShopBusyException while another one runs — the same kind of work too —, or when the scheduler's run does not end
     */
    public function take(ShopWork $work): ShopHold
    {
        try {
            $own = $this->lock($work);
        } catch (ShopBusyException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            $this->logger->warning('A long work ({work}) runs without its lock: {message}', ['work' => $work->value, 'message' => $e->getMessage()]);
            $own = null;
        }
        try {
            $scheduler = $work === ShopWork::Import ? null : $this->waitForScheduler();
        } catch (ShopBusyException $e) {
            $own?->release();

            throw $e;
        }

        return new ShopHold(array_values(array_filter([$own, $scheduler])));
    }

    /**
     * The work's own lock, once every work's was found free. Asked under a lock held for that moment alone: of two that ask
     * at once one gets it, and none takes the other's look at a lock for a work.
     *
     * @throws ShopBusyException
     * @throws \RuntimeException where nothing can be locked
     */
    private function lock(ShopWork $work): FileLock
    {
        $turn = FileLock::wait("{$this->folder}/turn.lock");
        try {
            foreach (ShopWork::cases() as $other) {
                if ($other !== $work) {
                    $this->free($other)->release();
                }
            }

            return $this->free($work);
        } finally {
            $turn?->release();
        }
    }

    /** @throws ShopBusyException when that work runs */
    private function free(ShopWork $work): FileLock
    {
        return FileLock::take("{$this->folder}/{$work->value}.lock") ?? throw new ShopBusyException($work);
    }

    /**
     * The scheduler's lock, waiting for a run to end, so none starts meanwhile; null when it keeps no lock.
     *
     * @throws ShopBusyException when a run of it does not end in time
     */
    private function waitForScheduler(): ?FileLock
    {
        for ($waited = 0; ; $waited++) {
            try {
                $lock = FileLock::take($this->schedulerLock);
            } catch (\RuntimeException) {
                return null;
            }
            if ($lock !== null) {
                return $lock;
            }
            if ($waited >= self::SCHEDULER_WAIT_SECONDS) {
                throw new ShopBusyException(null);
            }
            $this->sleeper->sleep(1);
        }
    }
}
