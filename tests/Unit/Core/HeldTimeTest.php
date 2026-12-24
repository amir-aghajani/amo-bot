<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Scheduling\HeldTime;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** How long an update held the shop, added for a while to what its payments are waited for. */
final class HeldTimeTest extends TestCase
{
    private HeldTime $held;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-24 10:00:00');
        $this->held = new HeldTime($this->scratchDir() . '/held-time.json');
    }

    public function testAHoldIsAddedInWholeHoursForAsLongAsTheWaitAfterItEnded(): void
    {
        $this->held->end();
        self::assertSame(0, $this->held->addedTo(2), 'never held');

        $this->held->begin();
        Carbon::setTestNow(now()->addMinutes(90));
        $this->held->begin();
        self::assertSame(2, $this->held->addedTo(2), 'held still: from its first moment');
        $this->held->end();

        Carbon::setTestNow(now()->addMinutes(119));
        self::assertSame([2, 0], [$this->held->addedTo(2), $this->held->addedTo(0)], 'an hour at the least, over for a wait of none');
        Carbon::setTestNow(now()->addMinute());
        self::assertSame([0, 2], [$this->held->addedTo(2), $this->held->addedTo(48)]);
    }

    public function testAHoldSoonAfterAnotherGoesOnFromIt(): void
    {
        $this->held->begin();
        Carbon::setTestNow(now()->addHours(5));
        $this->held->end();
        Carbon::setTestNow(now()->addMinutes(10));
        $this->held->begin();
        Carbon::setTestNow(now()->addHour());
        $this->held->end();

        self::assertSame(6, $this->held->addedTo(2), 'both, and not the minutes between');
    }

    public function testAFolderThatTakesNoFileChangesNothing(): void
    {
        $file = $this->scratchDir() . '/file';
        file_put_contents($file, '');
        $held = new HeldTime("{$file}/held-time.json");

        $held->begin();
        $held->end();

        self::assertSame(0, $held->addedTo(2));
    }
}
