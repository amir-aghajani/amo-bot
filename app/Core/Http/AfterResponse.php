<?php

declare(strict_types=1);

namespace App\Core\Http;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Work a web request leaves for after its answer — the report group's queue, so a receipt sent from the mini app is in
 * the group at once; an email whose sending must not show in the answer's time (MailAfterResponse) —, run by
 * public/index.php once the answer is out and the request closed: the customer never waits on it. Only where PHP can
 * close a request early (PHP-FPM's fastcgi_finish_request(), LiteSpeed's litespeed_finish_request()); elsewhere
 * (Apache's PHP module, CGI, `php -S`) nothing runs and the work waits for the scheduler, as it did — never an answer
 * held back on Telegram —, or is done at once by a job that asks first (closesEarly()). Each job is deferred once
 * however often it is asked for, made from the container only when it runs; one that throws is logged and the rest
 * still run. The command line never runs them: the poller and the scheduler send for themselves.
 */
final class AfterResponse
{
    /** Seconds the jobs may take once the request is closed. */
    private const TIME_LIMIT = 60;

    /** @var array<class-string<AfterResponseJob>, true> */
    private array $jobs = [];

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly LoggerInterface $logger,
        /** Whether this PHP closes a request before its deferred work; null: asked of PHP (closesEarly()) — a test says it. */
        private readonly ?bool $closes = null,
    ) {}

    /** @param class-string<AfterResponseJob> $job */
    public function defer(string $job): void
    {
        $this->jobs[$job] = true;
    }

    /**
     * Whether work deferred now runs once the answer is out: a web request on a PHP that can close it early. Elsewhere it
     * never runs here — work that must happen anyway is done at once instead.
     */
    public function closesEarly(): bool
    {
        return $this->closes ?? (PHP_SAPI !== 'cli' && self::finisher() !== null);
    }

    /**
     * Close the request and run what was deferred, each once; nothing when nothing was, or the request cannot be closed.
     *
     * @param (\Closure(): bool)|null $detach What closes the request (detach() — a test's own stands in)
     */
    public function run(?\Closure $detach = null): void
    {
        $jobs = array_keys($this->jobs);
        $this->jobs = [];
        if ($jobs === [] || !($detach ?? self::detach(...))()) {
            return;
        }

        LongRunning::keepGoing(self::TIME_LIMIT);
        foreach ($jobs as $job) {
            try {
                $work = $this->container->get($job);
                if ($work instanceof AfterResponseJob) {
                    $work->afterResponse();
                }
            } catch (\Throwable $e) {
                $this->logger->error('Work left for after the answer ({job}) failed: {message}', ['job' => $job, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /** What ends a request early on this PHP — PHP-FPM's, LiteSpeed's —; null where nothing does. */
    private static function finisher(): ?string
    {
        return match (true) {
            function_exists('fastcgi_finish_request') => 'fastcgi_finish_request',
            function_exists('litespeed_finish_request') => 'litespeed_finish_request',
            default => null,
        };
    }

    /** Ends the request for its client — the session written first —, false where this PHP cannot. */
    private static function detach(): bool
    {
        $finish = self::finisher();
        if ($finish === null) {
            return false;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return $finish() === true;
    }
}
