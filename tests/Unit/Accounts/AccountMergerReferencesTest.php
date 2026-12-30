<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Services\AccountMerger;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;

/**
 * Every column of the schema that points at a customer is in AccountMerger::REFERENCES, and nothing else is — so no merge
 * leaves rows on an account that is gone.
 */
final class AccountMergerReferencesTest extends TestCase
{
    /** Columns that name a customer without a foreign key: the merger carries them as it does the rest. */
    private const WITHOUT_A_KEY = [
        // Users are made after bots.
        'bots.user_id',
        // 0 is support's or a guest's.
        'keyed_requests.user_id',
        // Kept past its payment, as the amount it reserves is.
        'chain_asks.user_id',
    ];

    /** Columns named as a customer's that no merge moves, each with why. */
    private const NO_REFERENCE = [
        'account_merges.merged_user_id' => 'the number of the account that is gone: the merge\'s own record',
        'broadcasts.last_user_id' => 'how far a run got, by number: no customer\'s row',
    ];

    /** How a column that names a customer is called. */
    private const NAMED_AS_A_CUSTOMER = '/(?:^|_)(?:user|customer|referrer|invitee|sender|recipient|buyer|owner|winner)_id\z|^(?:redeemed|referred)_by\z/';

    public function testTheMergerHandlesEveryColumnThatPointsAtACustomer(): void
    {
        self::assertSame(self::referencesInTheSchema(), self::handled());
    }

    public function testAColumnThatNamesACustomerWithoutAForeignKeyIsListedHere(): void
    {
        $unlisted = array_values(array_diff(self::keylessNames(), self::WITHOUT_A_KEY, array_keys(self::NO_REFERENCE)));

        self::assertSame([], $unlisted, 'These columns name a customer and have no foreign key, so nothing else would notice that a merge leaves their rows on an account that is gone. Give each a line in AccountMerger::REFERENCES and in WITHOUT_A_KEY here — or, when a merge must not move it, a line in NO_REFERENCE that says why.');
        self::assertSame([], array_values(array_diff([...self::WITHOUT_A_KEY, ...array_keys(self::NO_REFERENCE)], self::keylessNames())), 'Listed here, and no longer such a column of the schema: take the line out.');
    }

    public function testEveryReferenceSaysHowItIsCarriedOver(): void
    {
        foreach (AccountMerger::REFERENCES as $reference => $rule) {
            self::assertContains($rule['how'], ['move', 'union', 'unkey', 'drop', 'ledger', 'referrer'], $reference);
            self::assertSame(in_array($rule['how'], ['union', 'unkey'], true), isset($rule['key']), "{$reference}: a union or an unkey names the key it is unique by");
            self::assertSame($rule['how'] !== 'drop', isset($rule['as']), "{$reference}: what moves is counted on the merge's record");
        }
    }

    /** @return list<string> Every `table.column` of the shop's tables that points at a customer, in order. */
    private static function referencesInTheSchema(): array
    {
        $references = self::WITHOUT_A_KEY;
        foreach (self::tables() as $table => $blueprint) {
            array_push($references, ...self::keyed($table, $blueprint, 'users'));
        }
        sort($references);

        return $references;
    }

    /** @return list<string> Every `table.column` named as a customer's (NAMED_AS_A_CUSTOMER) that has no foreign key at all. */
    private static function keylessNames(): array
    {
        $found = [];
        foreach (self::tables() as $table => $blueprint) {
            foreach ($blueprint->getColumns() as $column) {
                if (preg_match(self::NAMED_AS_A_CUSTOMER, (string) $column->get('name')) === 1) {
                    $found[] = "{$table}.{$column->get('name')}";
                }
            }
            $found = array_diff($found, self::keyed($table, $blueprint));
        }

        return array_values($found);
    }

    /** @return list<string> The `table.column`s with a foreign key — on `$on` alone, when given */
    private static function keyed(string $table, Blueprint $blueprint, ?string $on = null): array
    {
        $keyed = [];
        foreach ($blueprint->getCommands() as $command) {
            if ($command->get('name') === 'foreign' && ($on === null || $command->get('on') === $on)) {
                array_push($keyed, ...array_map(static fn(string $column): string => "{$table}.{$column}", (array) $command->get('columns')));
            }
        }

        return $keyed;
    }

    /** @return iterable<string, Blueprint> The shop's tables as database/schema.php makes them */
    private static function tables(): iterable
    {
        $db = (new ConnectionFactory(new Container()))->make(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->useDefaultSchemaGrammar();
        foreach ((require dirname(__DIR__, 3) . '/database/schema.php')['tables'] as $table => $define) {
            yield $table => new Blueprint($db, $table, $define);
        }
    }

    /** @return list<string> */
    private static function handled(): array
    {
        $handled = array_keys(AccountMerger::REFERENCES);
        sort($handled);

        return $handled;
    }
}
