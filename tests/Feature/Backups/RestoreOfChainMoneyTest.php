<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Modules\Backups\BackupScope;
use App\Modules\Payments\Drivers\Chain\ChainBook;
use App\Modules\Payments\Drivers\Chain\Transfer;
use App\Modules\Payments\Drivers\Chain\Wallet;
use App\Modules\Rates\Enums\Currency;
use Tests\DatabaseTestCase;
use Tests\Support\BackupFiles;

/**
 * What the shops keep of the blockchains — the wallets read, the transfers that came and what they paid, the amounts asked
 * — is the whole installation's: its backup holds every bit of it, its restore puts it back as it was, and a shop's own
 * touches none of it. A transfer spent stays spent, and an amount kept for a payment stays its own.
 */
final class RestoreOfChainMoneyTest extends DatabaseTestCase
{
    use BackupFiles;

    private const TABLES = ['chain_wallets', 'chain_transfers', 'chain_asks'];

    public function testTheWholeInstallationsRestorePutsItAllBackAndAShopsTouchesNoneOfIt(): void
    {
        $agent = $this->agentBot()->id;
        $book = $this->service(ChainBook::class);
        $at = now()->getTimestamp();
        // Letters whose case tells two apart, sums past PHP's integers, and a time never to be asked about again.
        $wallet = $book->watch('ton', new Wallet(Currency::USDT, 'UQAbCd_-1', '0:AB'), '18446744073709551615');
        $wallet->forceFill(['read_at' => now(), 'read_to' => now(), 'gap_until' => now()->subHour(), 'failures' => 2, 'failing_from' => now()->subHour(), 'failed_at' => now()])->save();
        $reserve = static fn(int $payment): array => $book->reserve($wallet, $payment, $agent, 5, '1' . str_repeat('0', 21), '1' . str_repeat('0', 16), $at, $at + 180_000, true) ?? self::fail('no amount left');
        [$asked, $open] = [$reserve(77), $reserve(78)];
        $book->keepLooked($wallet, 77, ['aB' => ['at' => $at, 'nothing' => ChainBook::FOR_GOOD, 'unknown' => 0]]);
        [$spent, $other, $told] = [new Transfer('aB', $asked['units'], $at), new Transfer('Ab', $asked['units'], $at), new Transfer('told', '5', $at, '12345678')];
        $book->keep($wallet, [$spent, $other, $told]);
        self::assertTrue($book->claim($wallet, $spent, 0, 77));
        self::assertNull($book->tell($wallet, $told, 0, 77));

        $kept = $this->rows();
        $whole = $this->backup(BackupScope::installation());
        $shops = $this->backup(BackupScope::shop($agent));
        $before = $this->olderFile($this->backup(BackupScope::installation()), '0.14.0', self::TABLES);
        $shopsBefore = $this->olderFile($this->backup(BackupScope::shop($agent)), '0.14.0');

        // Since the backup: another wallet, the transfer taken for nobody, the amount free.
        $book->watch('bsc', new Wallet(Currency::USDT, '0x1', '0x1'), '5');
        $this->db()->table('chain_transfers')->update(['payment_id' => null, 'held_payment_id' => null]);
        $this->db()->table('chain_asks')->delete();
        $since = $this->rows();
        foreach ([$shops, $shopsBefore] as $file) {
            $this->restore($file);
            self::assertSame($since, $this->rows(), 'a shop\'s restore leaves them as they are');
        }

        $this->restore($whole);
        self::assertSame($kept, $this->rows());
        self::assertSame([true, false], [$book->hasPaid($wallet, $spent, 0, 77), $book->hasPaid($wallet, $other, 0, 77)], 'told apart by the case of a letter');
        self::assertFalse($book->claim($wallet, $spent, 0, 78), 'spent once');
        self::assertSame($open, $reserve(78), 'the amount, comment and opening it was shown');
        self::assertSame(ChainBook::FOR_GOOD, $book->looked($wallet, 77)['aB']['nothing'] ?? null);

        // A file of before there were any brings back a shop that never watched a wallet.
        $this->restore($before);
        self::assertSame(array_fill_keys(self::TABLES, []), $this->rows());
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = array_values($this->db()->table($table)->orderBy('id')->get()->map(static fn(\stdClass $row): array => (array) $row)->all());
        }

        return $rows;
    }
}
