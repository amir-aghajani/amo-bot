<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Core\Application;
use App\Core\Installation;
use App\Modules\Backups\BackupScope;
use Illuminate\Database\Events\QueryExecuted;
use Tests\HttpTestCase;
use Tests\Support\BackupFiles;

/**
 * The whole installation's backup of an older version restored: the rows are in before the upgrades that bring them along
 * run, and the shop is held from the one to the other's end — whatever becomes of the process between —, as after any
 * update cut short. One shop's file holds nobody.
 */
final class RestoreOfAnOlderFileHoldsTheShopTest extends HttpTestCase
{
    use BackupFiles;

    private int $order;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->db()->table('users')->insertGetId(['bot_id' => 1, 'telegram_id' => 77]);
        $method = $this->db()->table('payment_methods')->insertGetId(['bot_id' => 1, 'driver' => 'card', 'label' => 'c', 'config' => '']);
        $this->order = $this->db()->table('orders')->insertGetId(['bot_id' => 1, 'user_id' => $user, 'type' => 'purchase', 'status' => 'fulfilled', 'amount' => '1000']);
        $this->db()->table('payments')->insert(['bot_id' => 1, 'order_id' => $this->order, 'payment_method_id' => $method, 'status' => 'paid', 'amount' => '1000', 'paid_at' => '2026-10-02 12:00:00']);
    }

    public function testTheShopIsHeldUntilTheUpgradesAreThroughThenOpen(): void
    {
        $health = null;
        $this->during(function () use (&$health): void {
            $health = $this->get('/health')->getStatusCode();
        }, BackupScope::installation());

        self::assertSame(503, $health);
        self::assertSame([200, Application::VERSION], [$this->get('/health')->getStatusCode(), $this->service(Installation::class)->version()]);
        self::assertNotNull($this->turn());
    }

    public function testOneCutBetweenTheRowsAndTheirUpgradesLeavesTheShopHeld(): void
    {
        try {
            $this->during(static fn() => throw new \RuntimeException('cut here'), BackupScope::installation());
            self::fail('not cut');
        } catch (\RuntimeException) {
            // The process gone, as far as the shop knows.
        }

        self::assertNull($this->turn(), 'the rows are in, their upgrade is not');
        self::assertSame([503, '0.12.1'], [$this->get('/health')->getStatusCode(), $this->service(Installation::class)->version()], '«ادامه به‌روزرسانی» goes on from there');
    }

    /** One whose rows did not go in changes nothing, the shop open as before. */
    public function testARestoreThatFailsBeforeItsCommitHoldsNothing(): void
    {
        $file = $this->olderFile($this->backup(BackupScope::installation()), '0.12.1', [], ['paid_turn', 'last_paid_turn']);
        try {
            $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query): void {
                if (str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'payments')) {
                    throw new \RuntimeException('the disk is full');
                }
            }, fn() => $this->restore($file));
            self::fail('not stopped');
        } catch (\Throwable $e) {
            self::assertStringContainsString('the disk is full', $e->getMessage());
        }

        self::assertSame([200, Application::VERSION], [$this->get('/health')->getStatusCode(), $this->service(Installation::class)->version()]);
    }

    public function testOneShopsRestoreHoldsNobody(): void
    {
        $health = null;
        $this->during(function () use (&$health): void {
            $health = $this->get('/health')->getStatusCode();
        }, BackupScope::shop($this->agentBot()->id));

        self::assertSame(200, $health);
    }

    /**
     * What a panel said may hold its token in a file from before 0.13.0: a whole installation's brings none back, in the
     * restore itself. One shop's file holds no server, and its upgrades leave what the owner's servers last said.
     */
    public function testWhatAPanelSaidComesBackFromNoOlderFileAndOneShopsRestoreLeavesIt(): void
    {
        $server = $this->db()->table('servers')->insertGetId(['name' => 'berlin', 'driver' => 'fake', 'base_url' => 'https://berlin.test', 'last_error' => 'bad token tok-1', 'last_checked_at' => '2026-10-02 12:00:00']);
        $this->db()->table('migration_leftovers')->insert(['server_id' => $server, 'remote_name' => 'ali_1', 'last_error' => 'bad token tok-1']);
        $said = fn(): array => [...array_values((array) $this->db()->table('servers')->where('id', $server)->first(['last_error', 'last_checked_at'])), $this->db()->table('migration_leftovers')->value('last_error')];

        $shop = $this->agentBot()->id;
        $this->during(static function (): void {}, BackupScope::shop($shop));
        self::assertSame(['bad token tok-1', '2026-10-02 12:00:00', 'bad token tok-1'], $said());

        $before = null;
        $this->during(static function () use (&$before, $said): void {
            $before = $said();
        }, BackupScope::installation());
        self::assertSame([[null, null, null], [null, null, null]], [$before, $said()]);
    }

    /** Restore the scope's backup as 0.12.1 made it, `$work` done in the middle of the upgrades that follow. */
    private function during(\Closure $work, BackupScope $scope): void
    {
        $file = $this->olderFile($this->backup($scope), '0.12.1', [], ['paid_turn', 'last_paid_turn']);
        $done = false;
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use ($work, &$done): void {
            if (!$done && str_contains($query->sql, 'MIN(paid_at)')) {
                $done = true;
                $work();
            }
        }, fn() => $this->restore($file));
        self::assertTrue($done, 'the upgrades ran');
    }

    private function turn(): mixed
    {
        return $this->db()->table('orders')->where('id', $this->order)->value('paid_turn');
    }
}
