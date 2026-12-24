<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Outcomes;
use App\Core\Scheduling\Scheduler;
use App\Core\Scheduling\Shops;
use App\Core\Scheduling\Task;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Rates\Tasks\UpdateRatesTask;
use App\Modules\Rewards\Tasks\NightlyDrawTask;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\TaskOutcomes;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Updates\Tasks\HearHeldRequestsTask;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;
use Tests\DatabaseTestCase;

/**
 * A scheduled task that breaks is told to the main bot's «خطاها» once however many runs it fails, by the name
 * «زمان‌بندی کارها» gives it and never with what broke it, and once more when it runs clean again.
 */
final class BrokenTasksToldTest extends DatabaseTestCase
{
    private const BROKE = "🔴 <b>کار زمان‌بندی‌شده «به‌روزرسانی نرخ ارز» با خطا روبه‌رو شد</b>\nجزئیات خطا در لاگ فروشگاه است. وقتی دوباره درست اجرا شود، همین‌جا خبر می‌دهیم.";
    private const MENDED = '🟢 <b>کار زمان‌بندی‌شده «به‌روزرسانی نرخ ارز» دوباره درست اجرا شد</b>';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 09:00:00');
        $this->telegram();
        $this->reportGroup();
    }

    public function testATaskThatKeepsFailingIsToldOnceAndOnceMoreWhenItRunsCleanAgain(): void
    {
        $scheduler = $this->scheduling(UpdateRatesTask::class, eachBot: false, breaks: static fn(): bool => Carbon::now()->minute < 10);

        $this->tick($scheduler, 2);
        self::assertSame([self::BROKE], $this->told(), 'two runs failed, told once — and nothing of what broke it');

        $this->tick($scheduler, 10);
        self::assertSame([self::BROKE, self::MENDED], $this->told(), 'eight more failed, then two went clean: told once');

        Carbon::setTestNow('2026-12-12 10:01:00');
        $scheduler->run();
        self::assertSame([self::BROKE, self::MENDED, self::BROKE], $this->told(), 'broken anew is news again');
    }

    public function testATaskThatAlwaysRanCleanIsNeverSpokenOf(): void
    {
        $this->tick($this->scheduling(UpdateRatesTask::class, eachBot: false, breaks: static fn(): bool => false), 2);

        self::assertSame([], $this->told());
    }

    /** It ran in the others, yet it is not mended before it runs clean in every shop. */
    public function testAShopsTaskThatFailsInOneShopIsToldToTheMainBotsGroup(): void
    {
        $agents = $this->agentBot()->id;
        $scheduler = $this->scheduling(NightlyDrawTask::class, eachBot: true, breaks: static fn(): bool => CurrentBot::id() === $agents && Carbon::now()->minute < 2);

        $this->tick($scheduler, 2);
        self::assertCount(1, $this->told());
        self::assertStringContainsString('«قرعه‌کشی شبانه» با خطا روبه‌رو شد', $this->told()[0]);

        $this->tick($scheduler, 1);
        self::assertCount(2, $this->told());
        self::assertSame([Bot::MAIN], ReportMessage::query()->withoutGlobalScope(CurrentBot::SCOPE)->distinct()->pluck('bot_id')->all());
    }

    /** The mark is written with its report, or neither. */
    public function testAReportTheDatabaseRefusesIsToldAtTheNextFailure(): void
    {
        $refusing = new \ArrayObject(['on' => true]);
        $this->db()->beforeExecuting(static function (string $query) use ($refusing): void {
            if ($refusing['on'] && str_starts_with($query, 'insert into ' . self::sqlTable('report_messages'))) {
                throw new QueryException('sqlite', $query, [], new \PDOException('SQLSTATE[HY000]: General error: 10 disk I/O error'));
            }
        });
        $scheduler = $this->scheduling(UpdateRatesTask::class, eachBot: false, breaks: static fn(): bool => true);

        $this->tick($scheduler, 1);
        self::assertSame([], $this->told());

        $refusing['on'] = false;
        $this->tick($scheduler, 1);
        self::assertSame([self::BROKE], $this->told());
    }

    /** What every run begins with is on no screen: it has its name here. */
    public function testWhatEveryRunBeginsWithIsToldByAName(): void
    {
        $this->service(Outcomes::class)->ran(Scheduler::key(HearHeldRequestsTask::class), false);

        self::assertStringContainsString('«ثبت خبرهایی که درگاه‌ها هنگام به‌روزرسانی فرستاده‌اند»', $this->told()[0] ?? '');
    }

    public function testTheSchedulersOwnIsTold(): void
    {
        self::assertInstanceOf(TaskOutcomes::class, $this->service(Outcomes::class));
        self::assertSame($this->service(Outcomes::class), (new \ReflectionProperty(Scheduler::class, 'outcomes'))->getValue($this->service(Scheduler::class)));
    }

    /**
     * A scheduler of that one task, every minute, which throws while `$breaks` says so.
     *
     * @param class-string<Task> $task
     * @param \Closure(): bool $breaks
     */
    private function scheduling(string $task, bool $eachBot, \Closure $breaks): Scheduler
    {
        $this->swap($task, new class ($breaks) implements Task {
            /** @param \Closure(): bool $breaks */
            public function __construct(private readonly \Closure $breaks) {}

            public function run(): void
            {
                if (($this->breaks)()) {
                    throw new \RuntimeException('refused with token 123456:SECRET');
                }
            }
        });

        return (new Scheduler($this->app()->container(), $this->service(Shops::class), new Budget(), $this->service(LoggerInterface::class), $this->scratchDir() . '/schedule.json', outcomes: $this->service(Outcomes::class)))
            ->everyMinutes(1, $task, $eachBot);
    }

    private function tick(Scheduler $scheduler, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $scheduler->run();
            Carbon::setTestNow(now()->addMinute());
        }
    }

    /** @return list<string> */
    private function told(): array
    {
        return array_values(ReportMessage::query()->where('topic', Topic::Errors->value)->oldest('id')->pluck('text')->all());
    }
}
