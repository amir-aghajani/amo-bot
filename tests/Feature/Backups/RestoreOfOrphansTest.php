<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Modules\Backups\BackupReader;
use App\Modules\Backups\BackupScope;
use App\Modules\Backups\Restorer;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Orders\Models\Order;
use App\Modules\Users\Models\User;
use Tests\HttpTestCase;
use Tests\Support\BackupFiles;

/**
 * A backup with rows naming ones that are not there restores all the same: each such row goes as its key says of a row
 * whose parent is gone — its column emptied, or the row left out with what depends on it —, no key is left broken, and the
 * answer says how many rows of each table it was.
 */
final class RestoreOfOrphansTest extends HttpTestCase
{
    use BackupFiles;

    /** The id of no row. */
    private const NOBODY = 987654;

    public function testARowWhoseKeyCascadesIsLeftOutWithWhatDependsOnItAndTheRestComesBack(): void
    {
        [$ali, $sara] = [$this->customer(['telegram_id' => 77]), $this->customer(['telegram_id' => 78])];
        [$lost, $kept] = [$this->topUpOrder($ali, '1000'), $this->topUpOrder($sara, '2000')];
        [$gone, $paid] = [$this->cardPayment($lost, $this->cardMethod()), $this->cardPayment($kept, $this->cardMethod())];
        $spin = $this->db()->table('wheel_spins')->insertGetId(['bot_id' => Bot::MAIN, 'user_id' => $sara->id, 'order_id' => $lost->id, 'kind' => 'none', 'label' => 'پوچ', 'created_at' => now()]);

        $done = $this->restored($this->naming('orders', $lost->id, 'user_id'));

        self::assertSame([['orders' => 1, 'payments' => 1], ['wheel_spins' => 1]], [$done['left_out'], $done['unlinked']]);
        self::assertSame([1, 1], [$done['rows']['orders'], $done['rows']['payments']], 'those put back, not those of the file');
        self::assertSame([[$kept->id], [$paid->id]], [$this->ids('orders'), $this->ids('payments')], "#{$gone->id} went with its order");
        self::assertSame([$ali->id, $sara->id], $this->ids('users'));
        self::assertNull($this->db()->table('wheel_spins')->where('id', $spin)->value('order_id'), 'kept, naming the order no more');
    }

    public function testARowWhoseKeySetsNullKeepsAllButThat(): void
    {
        $order = $this->purchaseOrder($this->customer(), $this->plan(), $this->fakeServer());

        $done = $this->restored($this->naming('orders', $order->id, 'plan_id'));

        self::assertSame([[], ['orders' => 1]], [$done['left_out'], $done['unlinked']]);
        self::assertSame([null, $order->amount], [$order->refresh()->plan_id, $order->amount]);
    }

    public function testARowWhoseKeyWouldHaveKeptItsParentIsLeftOutToo(): void
    {
        $server = $this->fakeServer();
        $service = $this->subscription($ali = $this->customer(), $this->plan([], $server), $server, 'ali_1');
        $order = $this->purchaseOrder($ali, $service->plan, $server, ['subscription_id' => $service->id]);

        $done = $this->restored($this->naming('subscriptions', $service->id, 'server_id'));

        self::assertSame([['subscriptions' => 1], ['orders' => 1]], [$done['left_out'], $done['unlinked']]);
        self::assertSame([[], [$order->id]], [$this->ids('subscriptions'), $this->ids('orders')], 'its order, and the money in it, stays');
    }

    /** An agent whose level is gone loses the level, as in a shop's restore, never the account. */
    public function testACustomerWhoseAgencyLevelIsNotThereStays(): void
    {
        $ali = $this->customer(['agency_level_id' => $this->agencyLevel()->id]);

        $done = $this->restored($this->naming('users', $ali->id, 'agency_level_id'));

        self::assertSame([[], ['users' => 1]], [$done['left_out'], $done['unlinked']]);
        self::assertNull($ali->refresh()->agency_level_id);
    }

    /** The record of money received matters more than its link to the card it came to. */
    public function testAPaymentWhoseCardIsNotThereStaysWithoutIt(): void
    {
        $payment = $this->paidByCard($this->topUpOrder($this->customer(), '1000'));
        self::assertNotNull($payment->card_id);

        $done = $this->restored($this->naming('payments', $payment->id, 'card_id'));

        self::assertSame([[], ['payments' => 1]], [$done['left_out'], $done['unlinked']]);
        $kept = $payment->fresh();
        self::assertSame([null, $payment->amount, $payment->status, $payment->order_id], [$kept?->card_id, $kept?->amount, $kept?->status, $kept?->order_id]);
    }

    public function testRowsHangingFromOneAnotherGoTogetherAndOneWithoutAnIdToo(): void
    {
        $broadcast = fn(?int $source): int => $this->db()->table('broadcasts')->insertGetId(['bot_id' => Bot::MAIN, 'source_id' => $source, 'status' => 'done', 'created_at' => now()]);
        $first = $broadcast(null);
        $second = $broadcast($first);
        $third = $broadcast($second);
        $alone = $broadcast(null);
        [$ali, $sara] = [$this->customer(['telegram_id' => 77]), $this->customer(['telegram_id' => 78])];
        foreach ([$third, $alone] as $id) {
            $this->db()->table('broadcast_pins')->insert(['broadcast_id' => $id, 'user_id' => $ali->id, 'message_id' => 1]);
        }
        $this->customerGroup('VIP', [$ali, $sara]);
        $file = $this->changed($this->naming('broadcasts', $first, 'source_id'), 'customer_group_user', 'user_id', $sara->id, 'user_id');

        $done = $this->restored($file);

        self::assertEqualsCanonicalizing(['broadcasts' => 3, 'broadcast_pins' => 1, 'customer_group_user' => 1], $done['left_out']);
        self::assertSame(3, $done['left_out']['broadcasts']);
        self::assertSame([$alone], $this->ids('broadcasts'));
        self::assertSame([$ali->id], $this->db()->table('customer_group_user')->pluck('user_id')->map(intval(...))->all());
    }

    /** One shop's: its own orphan alone, the owner's line that named the row left out naming none. */
    public function testAShopsRestoreSettlesItsOwnAndTheAnswerSaysIt(): void
    {
        $shop = $this->agentBot();
        [$lost, $kept] = CurrentBot::run($shop, function (): array {
            $reza = $this->customer(['telegram_id' => 601]);

            return [$this->topUpOrder($reza, '1000'), $this->topUpOrder($reza, '2000')];
        });
        $line = $this->db()->table('traffic_transactions')->insertGetId(['bot_id' => $shop->id, 'type' => 'debit', 'bytes' => 1, 'balance_after' => 0, 'description' => 'x', 'order_id' => $lost->id, 'created_at' => now()]);
        $main = $this->topUpOrder($this->customer(['telegram_id' => 77]), '3000');
        $file = (string) file_get_contents($this->naming('orders', $lost->id, 'user_id', BackupScope::shop($shop->id)));
        $this->loginAsAgent($shop);

        $token = $this->decode($this->upload('/api/agent/backups/inspect', 'file', 'backup.json.gz', $file))['inspection']['token'];
        $answer = $this->decode($this->postJson('/api/agent/backups/restore', ['token' => $token, 'confirm' => true]))['restore'];

        self::assertSame([['orders' => 1], false], [$answer['left_out'], isset($answer['unlinked'])]);
        self::assertSame([$kept->id, $main->id], $this->ids('orders'));
        self::assertNull($this->db()->table('traffic_transactions')->where('id', $line)->value('order_id'));
        self::assertSame([], $this->db()->select('PRAGMA foreign_key_check'));
    }

    public function testABackupWithoutAnySaysNothingOfIt(): void
    {
        $this->topUpOrder($this->customer(), '1000');

        $done = $this->restored($this->backup(BackupScope::installation()));

        self::assertSame([[], []], [$done['left_out'], $done['unlinked']]);
        self::assertSame([1, 1], [User::query()->count(), Order::query()->count()]);
    }

    /**
     * What a restore of the file did, every key holding after it.
     *
     * @return array{rows: array<string, int>, left_out: array<string, int>, unlinked: array<string, int>}
     */
    private function restored(string $file): array
    {
        $contents = $this->service(BackupReader::class)->read($file);
        $restorer = $this->service(Restorer::class);
        $done = $restorer->restore($file, $contents, $restorer->analyse($file, $contents));
        self::assertSame([], $this->db()->select('PRAGMA foreign_key_check'), 'no row names one that is not there');

        return $done;
    }

    /** A backup made now, `$column` of row `$id` of `$table` naming nobody. */
    private function naming(string $table, int $id, string $column, ?BackupScope $scope = null): string
    {
        return $this->changed($this->backup($scope ?? BackupScope::installation()), $table, 'id', $id, $column);
    }

    /** The file with NOBODY in `$column` of `$table`'s rows whose `$key` is `$value`. */
    private function changed(string $file, string $table, string $key, int $value, string $column): string
    {
        $at = null;

        return $this->rewritten($file, static function (string $line, int $i) use ($table, $key, $value, $column, &$at): string {
            $document = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($i > 0 && !array_is_list($document)) {
                $at = ($document['table'] ?? null) === $table ? array_flip($document['columns']) : null;
            } elseif ($at !== null && $document[$at[$key]] === $value) {
                $document[$at[$column]] = self::NOBODY;
            }

            return self::backupLine($document);
        });
    }

    /** @return list<int> */
    private function ids(string $table): array
    {
        return array_values($this->db()->table($table)->orderBy('id')->pluck('id')->map(intval(...))->all());
    }
}
