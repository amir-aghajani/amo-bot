<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Core\Database\Transitions;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Support\ShownLocks;

/**
 * The compare-and-swap behind every order and payment transition: one conditional UPDATE, and the
 * loser learns it lost.
 */
final class TransitionsTest extends DatabaseTestCase
{
    use ShownLocks;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->order = $this->topUpOrder($this->customer(), '5.00');
    }

    public function testAMoveFromAnAllowedStateWritesTheRowAndTheAttributesTogether(): void
    {
        $fulfilledAt = now();

        self::assertTrue(Transitions::move($this->order, 'status', [OrderStatus::Pending], OrderStatus::Paid, ['fulfilled_at' => $fulfilledAt, 'notes' => 'x']));

        self::assertSame(OrderStatus::Paid, $this->order->status);
        self::assertFalse($this->order->isDirty(), 'the model matches the row');
        $row = Order::query()->findOrFail($this->order->id);
        self::assertSame(OrderStatus::Paid, $row->status);
        self::assertSame('x', $row->notes);
        self::assertSame($fulfilledAt->toDateTimeString(), $row->fulfilled_at?->toDateTimeString());
    }

    /**
     * A transaction tried again after a deadlock (Ledger::ATTEMPTS) moves the row again: the model still holds the first
     * try's move, which the rollback took back, and every attribute given is written whatever the model holds.
     */
    public function testAMoveARollbackTookBackIsWrittenAgainThoughTheModelStillHoldsIt(): void
    {
        $db = $this->order->getConnection();
        $db->beginTransaction();
        self::assertTrue(Transitions::move($this->order, 'status', [OrderStatus::Pending], OrderStatus::Paid, ['notes' => 'x']));
        $db->rollBack();
        self::assertSame([OrderStatus::Paid, OrderStatus::Pending], [$this->order->status, Order::query()->findOrFail($this->order->id)->status], 'the model holds what the row lost');

        self::assertTrue(Transitions::move($this->order, 'status', [OrderStatus::Pending], OrderStatus::Paid, ['notes' => 'x']));

        $row = Order::query()->findOrFail($this->order->id);
        self::assertSame([OrderStatus::Paid, 'x'], [$row->status, $row->notes]);
    }

    /** The same, in the same second: updated_at is written again too, or the claim would look long idle at once. */
    public function testAClaimWrittenAgainAfterARollbackIsFresh(): void
    {
        Carbon::setTestNow(now()->addHour());
        $db = $this->order->getConnection();
        $db->beginTransaction();
        self::assertTrue(Transitions::move($this->order, 'status', [OrderStatus::Pending], OrderStatus::Processing));
        $db->rollBack();

        self::assertTrue(Transitions::move($this->order, 'status', [OrderStatus::Pending], OrderStatus::Processing));

        $other = Order::query()->findOrFail($this->order->id);
        self::assertSame(now()->toDateTimeString(), $other->updated_at->toDateTimeString());
        self::assertFalse(Transitions::reclaim($other, 'status', OrderStatus::Processing, 600), 'nobody takes over a claim just made');
    }

    /**
     * The row's updated_at is the token its holder shows again (ProvisioningService::touch()): the clock passing into the
     * next second while it is written must not leave the row with one moment and the model with another.
     */
    public function testARowAndItsModelHoldOneMomentThoughTheSecondTurnsAsItIsWritten(): void
    {
        $writes = [
            'a move' => fn(): bool => Transitions::move($this->order, 'status', [OrderStatus::Pending], OrderStatus::Paid),
            'the next move' => fn(): bool => Transitions::move($this->order, 'status', [OrderStatus::Paid], OrderStatus::Processing),
            'a claim taken over' => fn(): bool => Transitions::reclaim($this->order, 'status', OrderStatus::Processing, 0),
            'a save' => fn(): bool => $this->order->forceFill(['notes' => 'x'])->save(),
        ];
        foreach ($writes as $case => $write) {
            $second = Carbon::parse($this->order->updated_at);
            $reads = 0;
            // Still the second the row was last written in as the model is stamped, the next one at any later look.
            Carbon::setTestNow(static function () use ($second, &$reads, $case): Carbon {
                return $second->copy()->addSeconds($reads++ < ($case === 'a claim taken over' ? 2 : 1) ? 0 : 1);
            });
            $written = $write();
            Carbon::setTestNow($second);

            self::assertTrue($written, $case);
            self::assertSame(Order::query()->findOrFail($this->order->id)->getRawOriginal('updated_at'), $this->order->getRawOriginal('updated_at'), $case);
        }
    }

    public function testAMoveFromTheWrongStateChangesNothingAndReReadsTheRow(): void
    {
        // Another process got there first.
        Order::query()->whereKey($this->order->id)->update(['status' => OrderStatus::Cancelled->value, 'notes' => 'theirs']);

        self::assertFalse(Transitions::move($this->order, 'status', [OrderStatus::Pending], OrderStatus::Paid, ['notes' => 'mine']));

        self::assertSame(OrderStatus::Cancelled, $this->order->status, 'the caller sees the state that won');
        self::assertSame('theirs', $this->order->notes);
        self::assertSame('theirs', Order::query()->findOrFail($this->order->id)->notes, 'nothing of ours was written');
    }

    /**
     * In a transaction MySQL answers a plain read from the snapshot its first read fixed, maybe from before the winner's
     * move: there the loser reads the row last by a locking read, which sees what is committed.
     */
    public function testALoserInATransactionReadsTheStateThatWonByALockingRead(): void
    {
        Order::query()->whereKey($this->order->id)->update(['status' => OrderStatus::Cancelled->value]);
        $moved = null;
        $reads = $this->selectsOf(function () use (&$moved): void {
            $moved = $this->db()->transaction(fn(): bool => Transitions::move($this->order, 'status', [OrderStatus::Pending], OrderStatus::Paid));
        });

        self::assertFalse($moved);
        self::assertSame(OrderStatus::Cancelled, $this->order->status);
        self::assertFalse($this->order->isDirty(), 'the model matches the row');
        self::assertStringContainsString('/* update lock */', (string) end($reads));
    }

    public function testOnlyOneOfTwoRacingMovesWins(): void
    {
        $mine = $this->order;
        $theirs = Order::query()->findOrFail($this->order->id);

        self::assertTrue(Transitions::move($mine, 'status', [OrderStatus::Pending], OrderStatus::Paid));
        self::assertFalse(Transitions::move($theirs, 'status', [OrderStatus::Pending], OrderStatus::Paid));
        self::assertSame(OrderStatus::Paid, $theirs->status);
    }

    public function testAMoveTouchesItsRowAloneFromAnyOfTheStatesGiven(): void
    {
        $other = $this->topUpOrder($this->customer(['telegram_id' => 900_001]), '7.00');

        self::assertTrue(Transitions::move($this->order, 'status', [OrderStatus::Paid, OrderStatus::Pending], OrderStatus::Processing));
        self::assertTrue(Transitions::claim($this->order, 'fulfilled_at'));

        $row = Order::query()->findOrFail($other->id);
        self::assertSame([OrderStatus::Pending, null], [$row->status, $row->fulfilled_at], 'another order in the same state is as it was');
    }

    public function testAOneTimeMarkIsSetByOneOfTwoAndAgainOnceItsWindowPassed(): void
    {
        $theirs = Order::query()->findOrFail($this->order->id);

        self::assertTrue(Transitions::claim($this->order, 'fulfilled_at'));
        self::assertSame(now()->toDateTimeString(), $this->order->fulfilled_at?->toDateTimeString(), 'the model holds the moment');
        self::assertFalse($this->order->isDirty());
        self::assertFalse(Transitions::claim($theirs, 'fulfilled_at'), 'the other process does not do it again');

        Carbon::setTestNow(now()->addDays(3));
        self::assertFalse(Transitions::claim($theirs, 'fulfilled_at', before: now()->subDays(5)), 'still inside its window');
        self::assertFalse(Transitions::claim($theirs, 'fulfilled_at', before: now()->subDays(3)), 'at the moment the window begins: inside it');
        self::assertTrue(Transitions::claim($theirs, 'fulfilled_at', before: now()->subDay()), 'a mark from a window that has passed');
        self::assertSame(now()->toDateTimeString(), Order::query()->findOrFail($this->order->id)->fulfilled_at?->toDateTimeString());
    }

    public function testAClaimIsReclaimedOnlyOnceItHasGoneIdle(): void
    {
        Transitions::move($this->order, 'status', [OrderStatus::Pending], OrderStatus::Processing);

        self::assertFalse(Transitions::reclaim($this->order, 'status', OrderStatus::Processing, 600), 'a live claim is left alone');
        Carbon::setTestNow(now()->addSeconds(599));
        self::assertFalse(Transitions::reclaim($this->order, 'status', OrderStatus::Processing, 600), 'to its last second');
        self::assertSame(now()->subSeconds(599)->toDateTimeString(), Order::query()->findOrFail($this->order->id)->updated_at->toDateTimeString(), 'a try that lost makes it no fresher');

        Carbon::setTestNow(now()->addSecond());
        $other = Order::query()->findOrFail($this->order->id);
        self::assertFalse(Transitions::reclaim($other, 'status', OrderStatus::Paid, 600), 'nor is a row in another state one');
        self::assertTrue(Transitions::reclaim($this->order, 'status', OrderStatus::Processing, 600, ['notes' => 'taken over']));
        self::assertSame('taken over', Order::query()->findOrFail($this->order->id)->notes);
        self::assertFalse(Transitions::reclaim($other, 'status', OrderStatus::Processing, 600), 'the fresh timestamp fences a second taker out');
        self::assertSame(now()->toDateTimeString(), $other->updated_at->toDateTimeString());
    }
}
