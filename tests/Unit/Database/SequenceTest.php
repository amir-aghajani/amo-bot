<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Core\Database\Sequence;
use Tests\DatabaseTestCase;
use Tests\Support\ShownLocks;

/** Named counters that only go up: each name from 1, on its own. */
final class SequenceTest extends DatabaseTestCase
{
    use ShownLocks;

    public function testEachNameCountsFromOneOnItsOwn(): void
    {
        $sequences = $this->service(Sequence::class);

        self::assertSame([1, 2, 3], [$sequences->next('a'), $sequences->next('a'), $sequences->next('a')]);
        self::assertSame(1, $sequences->next('b'), 'another name is another counter');
        self::assertSame(4, $sequences->next('a'), 'and the counter survives the other name being used');
    }

    /** Two processes drawing one name at once: the second reads after the first wrote, never the same value. */
    public function testAValueIsReadUnderTheCountersLock(): void
    {
        $reads = $this->selectsOf(fn(): int => $this->service(Sequence::class)->next('a'));

        self::assertCount(1, $reads);
        self::assertStringEndsWith('/* update lock */', $reads[0]);
    }
}
