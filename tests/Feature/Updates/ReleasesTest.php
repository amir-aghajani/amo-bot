<?php

declare(strict_types=1);

namespace Tests\Feature\Updates;

use App\Core\Scheduling\Scheduler;
use App\Modules\Updates\GitHub;
use App\Modules\Updates\Release;
use App\Modules\Updates\Releases;
use App\Modules\Updates\Tasks\CheckReleasesTask;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * AmoBot's newest release as the shop knows it: read from GitHub's API, kept as the installation's state and read again
 * once a few hours old — GitHub takes 60 calls an hour from an address, a shared host's every site's —, at once on the
 * owner's «بررسی دوباره», and every day by the scheduler, so the dashboard says when one is out however seldom the
 * update screen is opened. GitHub out of reach, or limiting the host, is said; what was read last stands.
 */
final class ReleasesTest extends UpdateTestCase
{
    public function testTheNewestReleaseIsKeptAndReadAgainOnceItIsAFewHoursOld(): void
    {
        $this->gitHub->publish($this->next);
        $releases = $this->service(Releases::class);

        $first = $releases->latest()['release'];
        $again = $releases->latest()['release'];
        self::assertSame([$this->next, $this->next], [$first?->version, $again?->version]);
        self::assertCount(1, $this->gitHub->calls(), 'kept');
        self::assertSame('application/vnd.github+json', $this->gitHub->request(0)->getHeaderLine('Accept'));

        Carbon::setTestNow(now()->addSeconds(Releases::KEEP_SECONDS + 1));
        $this->gitHub->publish($this->later);
        self::assertSame($this->later, $releases->latest()['release']?->version, 'a few hours on, read again');
        self::assertCount(2, $this->gitHub->calls());

        self::assertSame($this->later, $releases->check()['release']?->version);
        self::assertCount(3, $this->gitHub->calls(), 'the owner\'s «بررسی دوباره» reads it at once');
    }

    /** @return iterable<string, array{int, bool}> How many items the notes have, a hundred characters each with its line break, and whether they are cut */
    public static function lengths(): iterable
    {
        $most = intdiv(Release::NOTES_MAX, 100);
        yield 'as long as this release\'s' => [600, false];
        yield 'at the bound' => [$most, false];
        yield 'just over it' => [$most + 1, true];
        yield 'far over it' => [2 * $most, true];
    }

    #[DataProvider('lengths')]
    public function testNotesLongerThanTheScreenShowsEndWithAnItemAndSaySo(int $items, bool $cut): void
    {
        $item = '- See [the page](https://example.com/page) and `php bin/console x`';
        $item .= str_repeat('.', 99 - strlen($item));
        $this->gitHub->publish($this->next, notes: implode("\n", array_fill(0, $items, $item)));

        $this->service(Releases::class)->check();
        $latest = $this->screen($this->get('/api/admin/system/update'))['latest'];

        self::assertSame($cut, $latest['notes_cut'], 'said from what was kept too');
        self::assertSame(implode("\n", array_fill(0, min($items, intdiv(Release::NOTES_MAX, 100)), $item)), $latest['notes']);
    }

    public function testGitHubOutOfReachIsNotAskedAgainOnEveryScreen(): void
    {
        $this->gitHub->publish($this->next);
        $releases = $this->service(Releases::class);
        $releases->latest();
        Carbon::setTestNow(now()->addSeconds(Releases::KEEP_SECONDS + 1));
        $this->gitHub->down();

        $first = $releases->latest()['release'];
        $again = $releases->latest()['release'];
        self::assertSame([$this->next, $this->next], [$first?->version, $again?->version], 'what was read last stands');
        self::assertCount(2, $this->gitHub->calls(), 'the try is kept: the next screen does not wait on GitHub again');
    }

    public function testGitHubLimitingTheHostIsSaidAsSuch(): void
    {
        $this->gitHub->answer(new Response(403, ['X-RateLimit-Remaining' => '0'], '{"message":"API rate limit exceeded"}'));

        $response = $this->postJson('/api/admin/system/update/check');

        self::assertSame([502, GitHub::LIMITED], [$response->getStatusCode(), $this->decode($response)['message']]);
    }

    public function testNoReleasePublishedYetIsNoneAndNoFailure(): void
    {
        $update = $this->screen($this->get('/api/admin/system/update'));

        self::assertSame([null, false], [$update['latest'], $update['available']]);
        self::assertNotNull($update['checked_at'], 'GitHub answered: there is none');
    }

    public function testADraftAPreReleaseOrATagThatNamesNoVersionIsNoRelease(): void
    {
        foreach ([['draft' => true], ['prerelease' => true], ['tag_name' => 'nightly']] as $answer) {
            $this->gitHub->publish($this->next, [], '', $answer);

            self::assertNull($this->service(Releases::class)->check()['release'], (string) json_encode($answer));
        }
    }

    public function testTheDailyCheckTellsTheDashboardANewVersionIsOut(): void
    {
        $this->gitHub->publish($this->next);
        self::assertSame(24 * 60 * 60, $this->service(Scheduler::class)->tasks()[CheckReleasesTask::class]['interval']);

        $this->service(CheckReleasesTask::class)->run();
        $update = $this->screen($this->get('/api/admin/system/update'));

        self::assertSame([$this->next, true], [$update['latest']['version'], $update['available']]);
        self::assertCount(1, $this->gitHub->calls(), 'the screen read what the check kept');
    }

    public function testADailyCheckGitHubDoesNotAnswerFailsNothing(): void
    {
        $this->gitHub->down();
        $logs = $this->logs();

        $this->service(CheckReleasesTask::class)->run();

        self::assertTrue($logs->hasWarningThatContains('GitHub is out of reach'));
        self::assertFalse($logs->hasErrorRecords(), 'tomorrow\'s run asks again');
    }
}
