<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Application;
use App\Core\Database\ChangeFeed;
use App\Core\Installation;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\FakeGitHub;

/**
 * What the owner's panel asks of the installation itself: «بررسی دوباره» for a newer AmoBot, answered with what GitHub
 * has now, and the numbers every open screen follows, each area's once something of it was written.
 */
final class AdminSystemApiTest extends HttpTestCase
{
    public function testLookingForANewerVersionNowAnswersWhatIsOutAndTheScreenKeepsIt(): void
    {
        Carbon::setTestNow('2026-10-08 12:00:00');
        // The shop at the code's version: a lock that names none reads as the first release's.
        $this->service(Installation::class)->markInstalled();
        $this->loginAsAdmin();
        $gitHub = $this->outgoingFake(FakeGitHub::class);
        $gitHub->publish('99.1.0', notes: 'Faster.');
        $this->get('/api/admin/system/update');
        $gitHub->publish('99.2.0', notes: 'Faster still.');
        Carbon::setTestNow('2026-10-08 12:05:00');

        $checked = $this->postJson('/api/admin/system/update/check');

        self::assertSame(200, $checked->getStatusCode(), (string) $checked->getBody());
        $update = $this->decode($checked)['update'];
        self::assertSame([Application::VERSION, '99.2.0', true, '2026-10-08T12:05:00+00:00'], [$update['current'], $update['latest']['version'], $update['available'], $update['checked_at']], 'asked again at once, not left to the few hours it is kept');
        self::assertSame($update, $this->decode($this->get('/api/admin/system/update'))['update']);
        self::assertCount(2, $gitHub->calls(), 'the screen reads what the check kept');
    }

    public function testEveryAreaTheScreensFollowIsAnsweredOnceItIsWrittenTo(): void
    {
        $this->loginAsAdmin();
        $versions = fn(): array => $this->decode($this->get('/api/admin/changes'))['versions'];
        $before = $versions();
        foreach (array_keys(ChangeFeed::AREAS) as $table) {
            $this->db()->table($table)->whereRaw('1 = 0')->delete();
        }

        $now = $versions();
        self::assertEqualsCanonicalizing(array_values(array_unique(ChangeFeed::AREAS)), array_keys($now), 'an area that is never answered, or one the API names and nothing moves');
        foreach ($now as $area => $version) {
            self::assertGreaterThan($before[$area] ?? 0, $version, $area);
        }
    }
}
