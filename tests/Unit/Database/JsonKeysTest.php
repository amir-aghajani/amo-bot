<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Core\Database\JsonKeys;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlinePayments;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;

/**
 * Keys written into a JSON column, each alone: kept as they were given beside what the column holds, or in one that holds
 * nothing — and, as no server is there to say it, compiled for MySQL and MariaDB with nothing only one of them knows.
 */
final class JsonKeysTest extends DatabaseTestCase
{
    /** @return iterable<string, array{string|null, array<string, mixed>}> What the column holds, and what of it stays */
    public static function columns(): iterable
    {
        yield 'keys of its own' => ['{"kept":{"a":[1,"۲"]},"list":["old"]}', ['kept' => ['a' => [1, '۲']]]];
        yield 'nothing' => [null, []];
        yield 'an empty list, as PHP writes an empty array' => ['[]', []];
    }

    /** @param array<string, mixed> $stays */
    #[DataProvider('columns')]
    public function testEachKeyIsWrittenAsItIsAndTheOthersStay(?string $holds, array $stays): void
    {
        $order = $this->topUpOrder($this->customer(), '50000.00');
        $id = $this->cardPayment($order, $this->cardMethod())->id;
        $row = fn() => $this->db()->table('payments')->where('id', $id);
        $row()->update(['invoice' => $holds]);
        $values = ['list' => ['a"b', 'ج'], 'map' => ['x' => ['y' => 1]], 'empty' => [], 'yes' => true, 'no' => false, 'number' => 1799000001, 'text' => 'it\'s', 'none' => null];

        self::assertSame(1, JsonKeys::write($row(), 'invoice', $values));

        $now = json_decode((string) $row()->value('invoice'), true);
        self::assertEquals($stays + $values, $now);
        self::assertSame([true, false, 1799000001, []], [$now['yes'], $now['no'], $now['number'], $now['empty']]);
    }

    public function testAKeyThatIsNoNameIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        JsonKeys::write($this->db()->table('payments'), 'invoice', ['a"b' => 1]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> Marks, and how they are set */
    public static function marks(): iterable
    {
        yield 'a list' => [['told' => ['tx1', 'tx2']], "'$.\"told\"', json_extract('[\"tx1\",\"tx2\"]', '$')"];
        yield 'a map' => [['told' => ['tx1' => 4]], "'$.\"told\"', json_extract('{\"tx1\":4}', '$')"];
        yield 'a list of maps' => [['came' => [['tx' => 'a', 'at' => 5, 'first' => null]]], "'$.\"came\"', json_extract('[{\"tx\":\"a\",\"at\":5,\"first\":null}]', '$')"];
        yield 'plain ones beside a list' => [['a' => true, 'told' => ['tx1'], 'b' => 5, 'c' => null], "'$.\"a\"', true, '$.\"told\"', json_extract('[\"tx1\"]', '$'), '$.\"b\"', 5, '$.\"c\"', null"];
    }

    /**
     * What a payment's marks send (OnlinePayments::write()): MariaDB has no `cast(… as json)`, which SQLite lets pass.
     *
     * @param array<string, mixed> $marks
     */
    #[DataProvider('marks')]
    public function testAPaymentsMarksAreCompiledForMariaDbAsForMySql(array $marks, string $set): void
    {
        $payment = (new Payment())->forceFill(['id' => 7, 'invoice' => []]);
        // Nothing is run on it: SQLite only quotes the values shown in the statements.
        $mysql = new MySqlConnection(new \PDO('sqlite::memory:'), 'shop', 'pre_', ['driver' => 'mysql']);
        $write = new \ReflectionMethod(OnlinePayments::class, 'write');
        $was = Model::getConnectionResolver();
        $resolver = new ConnectionResolver(['mysql' => $mysql]);
        $resolver->setDefaultConnection('mysql');
        Model::setConnectionResolver($resolver);
        try {
            $sent = $mysql->pretend(static fn() => $write->invoke(null, $payment, $marks));
        } finally {
            Model::setConnectionResolver($was);
        }

        self::assertCount(1, $sent, 'one statement: another process\'s key written at that moment stays');
        self::assertStringNotContainsStringIgnoringCase('as json', $sent[0]['query']);
        self::assertStringStartsWith("update `pre_payments` set `invoice` = json_set(case when upper(json_type(`invoice`)) = 'OBJECT' then `invoice` else '{}' end, {$set}) where ", $sent[0]['query']);
    }
}
