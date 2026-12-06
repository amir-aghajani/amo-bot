<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Core\Http\AfterResponse;
use App\Core\Http\AfterResponseJob;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;

/**
 * Work left for after a request's answer: run once the request is closed, each job once however often it was deferred;
 * nothing where the request cannot be closed (the scheduler sends then), and nothing closed when nothing was left; a job
 * that throws is logged and the rest still run.
 */
final class AfterResponseTest extends TestCase
{
    /** @var list<string> */
    private array $ran = [];

    /** @var list<string> */
    private array $logged = [];

    public function testDeferredJobsRunOnceEachOnceTheRequestIsClosed(): void
    {
        [$after, $first, $second] = $this->after();
        $after->defer($first);
        $after->defer($second);
        $after->defer($first);

        $closed = 0;
        $after->run(static function () use (&$closed): bool {
            $closed++;

            return true;
        });

        self::assertSame(1, $closed);
        self::assertSame(['first', 'second'], $this->ran);

        $after->run(static fn(): bool => true);
        self::assertSame(['first', 'second'], $this->ran, 'run: none left');
    }

    public function testNothingRunsWhereTheRequestCannotBeClosedAndNothingIsClosedForNothing(): void
    {
        [$after, $first] = $this->after();
        $after->defer($first);
        $after->run(static fn(): bool => false);
        self::assertSame([], $this->ran, 'left to the scheduler: no answer waits on it');
        $after->run(static fn(): bool => true);
        self::assertSame([], $this->ran, 'and not later in the same process either');

        $after->run(static fn(): bool => self::fail('nothing deferred: the request is left as it is'));
    }

    /** The command line never closes a request early: what must happen anyway is done at once there (MailAfterResponse). */
    public function testTheCommandLineNeverClosesARequestEarly(): void
    {
        [$after] = $this->after();

        self::assertFalse($after->closesEarly());
    }

    public function testAJobThatThrowsIsLoggedAndTheRestStillRun(): void
    {
        [$after, $first, $second, $broken] = $this->after();
        $after->defer($broken);
        $after->defer($second);

        $after->run(static fn(): bool => true);

        self::assertSame(['second'], $this->ran);
        self::assertCount(1, $this->logged);
        self::assertStringContainsString('Telegram is unreachable', $this->logged[0]);
    }

    /** @return array{AfterResponse, class-string<AfterResponseJob>, class-string<AfterResponseJob>, class-string<AfterResponseJob>} */
    private function after(): array
    {
        $record = function (string $name): void {
            $this->ran[] = $name;
        };
        $jobs = [
            new class (static fn() => $record('first')) implements AfterResponseJob {
                public function __construct(private readonly \Closure $work) {}

                public function afterResponse(): void
                {
                    ($this->work)();
                }
            },
        ];
        $jobs[] = new class (static fn() => $record('second')) implements AfterResponseJob {
            public function __construct(private readonly \Closure $work) {}

            public function afterResponse(): void
            {
                ($this->work)();
            }
        };
        $jobs[] = new class implements AfterResponseJob {
            public function afterResponse(): void
            {
                throw new \RuntimeException('Telegram is unreachable');
            }
        };
        $byClass = [];
        foreach ($jobs as $job) {
            $byClass[$job::class] = $job;
        }

        $container = new class ($byClass) implements ContainerInterface {
            /** @param array<string, object> $entries */
            public function __construct(private readonly array $entries) {}

            public function get(string $id): object
            {
                return $this->entries[$id] ?? throw new \LogicException("No {$id}.");
            }

            public function has(string $id): bool
            {
                return isset($this->entries[$id]);
            }
        };
        $logger = new class (function (string $line): void {
            $this->logged[] = $line;
        }) extends AbstractLogger {
            public function __construct(private readonly \Closure $write) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $replace = [];
                foreach ($context as $key => $value) {
                    $replace['{' . $key . '}'] = is_scalar($value) ? (string) $value : '';
                }
                ($this->write)(strtr((string) $message, $replace));
            }
        };

        return [new AfterResponse($container, $logger), $jobs[0]::class, $jobs[1]::class, $jobs[2]::class];
    }
}
