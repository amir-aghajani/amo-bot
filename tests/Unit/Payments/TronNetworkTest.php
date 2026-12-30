<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Modules\Payments\Drivers\Chain\LookState;
use App\Modules\Payments\Drivers\Chain\Reading;
use App\Modules\Payments\Drivers\Chain\ReadTime;
use App\Modules\Payments\Drivers\Chain\Tron\TronAddress;
use App\Modules\Payments\Drivers\Chain\Tron\TronNetwork;
use App\Modules\Payments\Drivers\Chain\Wallet;
use App\Modules\Payments\Enums\GatewayRefusal;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Rates\Enums\Currency;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Tests\Fakes\RecordingSleeper;
use Tests\Support\FakeTronGrid;

/**
 * What counts as money that came to a TRON wallet, one rule a case, over fixed answers in the shapes of TronGrid's own: a
 * row that holds every rule is a transfer, one of another kind is none, and one the shop cannot read is neither — in the
 * wallet's lists and in one transaction's record alike. And what a call asks, how a row not understood, a page too large
 * or a block too long is read past, and what is said of an index that stands still.
 */
final class TronNetworkTest extends TestCase
{
    private const ID = 'a75a695d1029b9ad3cd70ff7b23fcdd295e8ca67ab11ea92e102299d3409fa76';
    private const NOW = 1_798_570_066_683;
    private const AT = 1_798_570_002_000;

    /** What a row must be told apart from the transfer by: nothing came, or nobody can say. */
    private const NONE = 'none';
    private const UNREAD = 'unread';

    private const LISTS = ['USDT' => 'transactions/trc20', 'TRX' => 'transactions', 'inner' => 'internal-transactions'];

    /** @var list<RequestInterface> */
    private array $asked = [];

    private RecordingSleeper $sleeper;
    private TestHandler $logs;

    protected function setUp(): void
    {
        $this->sleeper = new RecordingSleeper();
        $this->logs = new TestHandler();
    }

    /** @param array<string, mixed> $change By the field's path in the row; null takes it out */
    #[DataProvider('rows')]
    public function testARowOfAListCountsOnlyAsATransferToTheWallet(string $list, array $change, string $expected): void
    {
        $row = self::changed(self::row($list), $change);
        $network = $this->network(static fn(string $path): array => str_ends_with($path, '/' . self::LISTS[$list]) ? self::page([$row]) : self::page([]));
        if ($expected === self::UNREAD && isset($row['block_timestamp'])) {
            // It may be the money somebody sent: stepped past, and told.
            $reading = self::read($network, $list);
            self::assertSame([[], intdiv(self::AT, 1000) + 1], [$reading->transfers, $reading->gapUntil]);

            return;
        }
        $read = fn(): array => array_map(static fn($transfer): array => [$transfer->transaction, $transfer->units, $transfer->at], self::read($network, $list)->transfers);

        $this->assertCameTo($expected, [[self::ID, '5000000', intdiv(self::AT, 1000)]], $read);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function rows(): iterable
    {
        yield 'USDT: a transfer' => ['USDT', [], 'came'];
        yield 'USDT: its id in capitals' => ['USDT', ['transaction_id' => strtoupper(self::ID)], 'came'];
        yield 'USDT: an approval' => ['USDT', ['type' => 'Approval'], self::NONE];
        yield 'USDT: no kind' => ['USDT', ['type' => null], self::UNREAD];
        yield 'USDT: a kind nobody knows' => ['USDT', ['type' => 'transfer'], self::UNREAD];
        yield 'USDT: another token of that name' => ['USDT', ['token_info.address' => FakeTronGrid::OTHER_WALLET], self::NONE];
        yield 'USDT: no token' => ['USDT', ['token_info' => null], self::UNREAD];
        yield 'USDT: its token in hex' => ['USDT', ['token_info.address' => TronAddress::hex(TronNetwork::USDT)], self::UNREAD];
        yield 'USDT: to another wallet' => ['USDT', ['to' => FakeTronGrid::OTHER_WALLET], self::NONE];
        yield 'USDT: to the wallet in hex' => ['USDT', ['to' => TronAddress::hex(FakeTronGrid::WALLET)], self::UNREAD];
        yield 'USDT: to nobody' => ['USDT', ['to' => null], self::UNREAD];
        yield 'USDT: from the wallet itself' => ['USDT', ['from' => FakeTronGrid::WALLET], self::NONE];
        yield 'USDT: from nobody' => ['USDT', ['from' => null], self::UNREAD];
        yield 'USDT: nothing' => ['USDT', ['value' => '0'], self::NONE];
        yield 'USDT: no amount' => ['USDT', ['value' => null], self::UNREAD];
        yield 'USDT: a broken amount' => ['USDT', ['value' => '5.5'], self::UNREAD];
        yield 'USDT: no id' => ['USDT', ['transaction_id' => null], self::UNREAD];
        yield 'USDT: no time' => ['USDT', ['block_timestamp' => null], self::UNREAD];

        $value = 'raw_data.contract.0.parameter.value';
        yield 'TRX: a transfer' => ['TRX', [], 'came'];
        yield 'TRX: a token\'s, which names an amount and an address alike' => ['TRX', ['raw_data.contract.0.type' => 'TransferAssetContract'], self::NONE];
        yield 'TRX: no kind' => ['TRX', ['raw_data.contract.0.type' => null], self::UNREAD];
        yield 'TRX: failed' => ['TRX', ['ret.0.contractRet' => 'OUT_OF_ENERGY'], self::NONE];
        yield 'TRX: no outcome' => ['TRX', ['ret' => null], self::UNREAD];
        yield 'TRX: to another wallet' => ['TRX', ["{$value}.to_address" => TronAddress::hex(FakeTronGrid::OTHER_WALLET)], self::NONE];
        yield 'TRX: to the wallet in capitals' => ['TRX', ["{$value}.to_address" => strtoupper((string) TronAddress::hex(FakeTronGrid::WALLET))], 'came'];
        yield 'TRX: to the wallet in base58' => ['TRX', ["{$value}.to_address" => FakeTronGrid::WALLET], self::UNREAD];
        yield 'TRX: from the wallet itself' => ['TRX', ["{$value}.owner_address" => TronAddress::hex(FakeTronGrid::WALLET)], self::NONE];
        yield 'TRX: from nobody' => ['TRX', ["{$value}.owner_address" => null], self::UNREAD];
        yield 'TRX: no amount' => ['TRX', ["{$value}.amount" => null], self::UNREAD];

        yield 'TRX a contract sent' => ['inner', [], 'came'];
        yield 'TRX a contract sent: undone' => ['inner', ['data.rejected' => true], self::NONE];
        yield 'TRX a contract sent: no word of whether it was undone' => ['inner', ['data.rejected' => null], self::UNREAD];
        yield 'TRX a contract sent: no call' => ['inner', ['data.note' => 'create'], self::NONE];
        yield 'TRX a contract sent: no note' => ['inner', ['data.note' => null], self::UNREAD];
        yield 'TRX a contract sent: a token\'s' => ['inner', ['data.call_value' => ['1002000' => 5000000]], self::NONE];
        yield 'TRX a contract sent: no amounts' => ['inner', ['data.call_value' => null], self::UNREAD];
        yield 'TRX a contract sent: to another wallet' => ['inner', ['to_address' => TronAddress::hex(FakeTronGrid::OTHER_WALLET)], self::NONE];
        yield 'TRX a contract sent: to the wallet in base58' => ['inner', ['to_address' => FakeTronGrid::WALLET], self::UNREAD];
        yield 'TRX a contract sent: from the wallet itself' => ['inner', ['from_address' => TronAddress::hex(FakeTronGrid::WALLET)], self::NONE];
        yield 'TRX a contract sent: from nobody' => ['inner', ['from_address' => null], self::UNREAD];
    }

    /** @param array<string, mixed> $change By the field's path in the transaction's info; null takes it out */
    #[DataProvider('records')]
    public function testATransactionsRecordCountsOnlyAsATransferToTheWallet(string $kind, array $change, string $expected): void
    {
        $info = self::changed(self::info($kind), $change);
        $network = $this->network(static fn(string $path): array => str_ends_with($path, 'infobyid') ? $info : throw new \LogicException($path));
        $find = static function () use ($network, $kind): array {
            $look = $network->find(self::wallet($kind), self::ID);

            return $look->state === LookState::Failed ? [] : array_column($look->transfers, 'units');
        };

        $this->assertCameTo($expected, ['5000000'], $find);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function records(): iterable
    {
        yield 'USDT: a transfer' => ['USDT', [], 'came'];
        yield 'USDT: its hex in capitals' => ['USDT', ['id' => strtoupper(self::ID), 'log.0.address' => 'A614F803B6FD780986A42C78EC9C7F77E6DED13C', 'log.0.topics.0' => strtoupper(FakeTronGrid::TRANSFER), 'log.0.topics.2' => strtoupper(self::word(FakeTronGrid::WALLET))], 'came'];
        yield 'USDT: an approval, which anybody may write for any amount' => ['USDT', ['log.0.topics.0' => FakeTronGrid::APPROVAL], self::NONE];
        yield 'USDT: another token\'s' => ['USDT', ['log.0.address' => str_repeat('1', 40)], self::NONE];
        yield 'USDT: a log of no contract' => ['USDT', ['log.0.address' => null], self::UNREAD];
        yield 'USDT: to another wallet' => ['USDT', ['log.0.topics.2' => self::word(FakeTronGrid::OTHER_WALLET)], self::NONE];
        yield 'USDT: from the wallet itself' => ['USDT', ['log.0.topics.1' => self::word(FakeTronGrid::WALLET)], self::NONE];
        yield 'USDT: to nobody' => ['USDT', ['log.0.topics' => [FakeTronGrid::TRANSFER, self::word(FakeTronGrid::SENDER)]], self::UNREAD];
        yield 'USDT: no topics' => ['USDT', ['log.0.topics' => null], self::UNREAD];
        yield 'USDT: no amount' => ['USDT', ['log.0.data' => ''], self::UNREAD];
        yield 'USDT: out of energy' => ['USDT', ['receipt.result' => 'OUT_OF_ENERGY'], self::NONE];
        yield 'USDT: failed as a whole' => ['USDT', ['result' => 'FAILED'], self::NONE];
        yield 'USDT: a log and no outcome' => ['USDT', ['receipt.result' => null], self::UNREAD];
        yield 'USDT: no receipt' => ['USDT', ['receipt' => null], self::UNREAD];
        yield 'USDT: no time' => ['USDT', ['blockTimeStamp' => null], self::UNREAD];
        yield 'USDT: no logs' => ['USDT', ['log' => null], self::NONE];

        yield 'TRX a contract sent' => ['inner', [], 'came'];
        yield 'TRX a contract sent: the note in capitals' => ['inner', ['internal_transactions.0.note' => '63616C6C'], 'came'];
        yield 'TRX a contract sent: undone' => ['inner', ['internal_transactions.0.rejected' => true], self::NONE];
        yield 'TRX a contract sent: a token\'s' => ['inner', ['internal_transactions.0.callValueInfo.0.tokenId' => '1002000'], self::NONE];
        yield 'TRX a contract sent: of nothing' => ['inner', ['internal_transactions.0.callValueInfo' => [[]]], self::NONE];
        yield 'TRX a contract sent: no call' => ['inner', ['internal_transactions.0.note' => '637265617465'], self::NONE];
        yield 'TRX a contract sent: no note' => ['inner', ['internal_transactions.0.note' => null], self::UNREAD];
        yield 'TRX a contract sent: to another wallet' => ['inner', ['internal_transactions.0.transferTo_address' => TronAddress::hex(FakeTronGrid::OTHER_WALLET)], self::NONE];
        yield 'TRX a contract sent: to nobody' => ['inner', ['internal_transactions.0.transferTo_address' => null], self::UNREAD];
        yield 'TRX a contract sent: from the wallet itself' => ['inner', ['internal_transactions.0.caller_address' => TronAddress::hex(FakeTronGrid::WALLET)], self::NONE];
        yield 'TRX a contract sent: the whole undone' => ['inner', ['receipt.result' => 'REVERT'], self::NONE];
    }

    /** A plain transfer's receipt has no outcome and names nobody: its call does, and says whether it was done. */
    public function testAPlainTransferIsReadFromItsCall(): void
    {
        foreach (['SUCCESS' => [LookState::Final, 1], 'OUT_OF_ENERGY' => [LookState::Failed, 0]] as $done => $expected) {
            $network = $this->network(static fn(string $path): array => str_ends_with($path, 'infobyid')
                ? ['id' => self::ID, 'blockTimeStamp' => self::AT, 'receipt' => ['net_fee' => 267000]]
                : self::changed(self::row('TRX'), ['ret.0.contractRet' => $done]));
            $look = $network->find(self::wallet('TRX'), self::ID);
            self::assertSame($expected, [$look->state, count($look->transfers)]);
        }
    }

    public function testATransactionUnknownToTheNetworkAndOneNotFinalAreToldApart(): void
    {
        $unknown = $this->network(static fn(): array => []);
        self::assertSame(LookState::Unknown, $unknown->find(self::wallet('USDT'), self::ID)->state);
        self::assertSame(['/walletsolidity/gettransactioninfobyid', '/wallet/gettransactioninfobyid'], array_map(static fn(RequestInterface $call): string => $call->getUri()->getPath(), $this->asked));

        $head = $this->network(static fn(string $path): array => str_starts_with($path, '/wallet/') ? self::info('USDT') : []);
        self::assertSame(LookState::Pending, $head->find(self::wallet('USDT'), self::ID)->state);
    }

    #[DataProvider('refusals')]
    public function testARefusalIsNoAnswer(int $status, string $body, ?GatewayRefusal $refusal): void
    {
        $key = 'secret-key-1234567890';
        $network = $this->network(static fn(): Response => new Response($status, [], $body), $key);
        $wallet = self::wallet('USDT');
        foreach (['start' => static fn() => $network->start($wallet), 'read' => static fn() => self::read($network, 'USDT'), 'find' => static fn() => $network->find($wallet, self::ID)] as $name => $ask) {
            try {
                $ask();
                self::fail("{$name}: taken for an answer");
            } catch (GatewayUnavailableException $e) {
                self::assertSame([$refusal, false], [$e->refusal, str_contains($e->detail, $key)], "{$name}: {$e->detail}");
            }
        }
    }

    /** @return iterable<string, array{int, string, GatewayRefusal|null}> */
    public static function refusals(): iterable
    {
        yield 'a wrong key, written back' => [401, '{"Error":"ApiKey secret-key-1234567890 not exists"}', GatewayRefusal::Key];
        yield 'blocked' => [403, '<html>blocked</html>', GatewayRefusal::Blocked];
        yield 'too many without a key' => [429, '{"Error":"request credit rate exceeded the allowed_credit(300 credits/s)"}', GatewayRefusal::Limited];
        yield 'too many with one' => [429, '{"success":false,"error":"The key exceeds the frequency limit","statusCode":429}', GatewayRefusal::Limited];
        yield 'bare text' => [400, 'Bad Request', GatewayRefusal::Trouble];
        yield 'an error under 200' => [200, '{"Error":"class org.tron.core.services.http.JsonFormat$ParseException"}', GatewayRefusal::Trouble];
        yield 'a list for an object' => [200, '[]', GatewayRefusal::Trouble];
        yield 'nothing' => [200, '', GatewayRefusal::Trouble];
    }

    /** Asked for confirmed rows to the wallet alone, oldest first, no more than a page holds, and USDT's own contract. */
    public function testEachListIsAskedForConfirmedRowsToTheWalletAlone(): void
    {
        foreach (['USDT' => ['transactions/trc20'], 'TRX' => ['transactions', 'internal-transactions']] as $coin => $lists) {
            self::read($this->network(static fn(): array => self::page([])), $coin);
            self::assertCount(count($lists) + 1, $this->asked);
            foreach ($lists as $i => $list) {
                $call = $this->asked[$i + 1];
                parse_str($call->getUri()->getQuery(), $query);
                self::assertSame('/v1/accounts/' . FakeTronGrid::WALLET . "/{$list}", $call->getUri()->getPath());
                self::assertSame(['true', 'true', 'block_timestamp,asc', (string) (self::AT - 1000), $coin === 'USDT' ? TronNetwork::USDT : null], [$query['only_to'], $query['only_confirmed'], $query['order_by'], $query['min_timestamp'], $query['contract_address'] ?? null]);
                self::assertLessThanOrEqual(200, (int) $query['limit'], 'more is refused');
            }
        }
    }

    /** The time of an opening is of an answer that always has one: a list may be empty, and say nothing of it. */
    public function testAnOpeningNeedsNoTimeOfAnEmptyList(): void
    {
        $network = $this->network(static fn(): array => ['data' => [], 'success' => true]);
        self::assertSame([intdiv(self::NOW, 1000), (string) (self::NOW - 600_000)], [$network->start(self::wallet('USDT'))->at, $network->start(self::wallet('USDT'))->cursor]);

        $this->assertUnread('no time of its own (meta.at)', static fn() => self::read($network, 'USDT'));
    }

    /** @param array<string, mixed> $events */
    #[DataProvider('silentIndexes')]
    public function testAnIndexThatDoesNotSayHowFarItHasComeIsNoAnswerAndTheReasonIsSaid(array $events, string $said): void
    {
        $network = $this->network(static fn(): array => self::page([]), events: $events);
        $this->assertUnread($said, static fn() => $network->start(self::wallet('USDT')));
        $this->assertUnread($said, static fn() => self::read($network, 'USDT'));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function silentIndexes(): iterable
    {
        yield 'no clock' => [['success' => true, 'data' => [['block_timestamp' => self::AT]]], 'no time of its own (meta.at)'];
        yield 'no event' => [['success' => true, 'data' => [], 'meta' => ['at' => self::NOW]], 'no event of USDT\'s contract'];
        yield 'an event without its time' => [['success' => true, 'data' => [['event_name' => 'Transfer']], 'meta' => ['at' => self::NOW]], 'without its time'];
    }

    /** Whole as far as the index came, never up to now; and judged by TronGrid's own clock, the shop's being any. */
    public function testAListIsWholeUpToWhereTheIndexCameAndOneThatStandsStillOpensNothing(): void
    {
        foreach ([60_000 => true, 900_000 => true, 900_001 => false] as $behind => $opens) {
            $network = $this->network(static fn(): array => self::page([self::row('USDT')]), events: self::events(self::NOW - $behind));
            $reading = self::read($network, 'USDT');
            self::assertSame([intdiv(self::NOW - $behind, 1000), 1], [$reading->upTo, count($reading->transfers)], (string) $behind);
            if ($opens) {
                self::assertSame(intdiv(self::NOW, 1000), $network->start(self::wallet('USDT'))->at);
            }
        }
        $this->assertUnread('its index stands still', static fn() => $network->start(self::wallet('USDT')));
    }

    /**
     * Rows the shop does not understand, among others or alone, have their block stepped past, and told: they may be the
     * money somebody sent. Many of them are said as an error, and stop the wallet no more than one.
     */
    public function testARowNotUnderstoodIsSteppedPastAndToldAsAGap(): void
    {
        $odd = self::changed(self::row('inner'), ['data.call_value' => null, 'tx_id' => str_repeat('d', 64), 'block_timestamp' => self::AT + 3000]);
        $network = $this->network(static fn(string $path): array => str_ends_with($path, '/internal-transactions') ? self::page([self::row('inner'), $odd]) : self::page([]));
        $reading = self::read($network, 'inner');

        self::assertSame([[self::ID], intdiv(self::AT, 1000) + 4, intdiv(self::NOW - 60_000, 1000)], [array_column($reading->transfers, 'transaction'), $reading->gapUntil, $reading->upTo]);
        self::assertSame((string) (self::AT + 3001), explode(',', $reading->cursor)[1], 'not read again');
        self::assertStringContainsString('a call without its outcome, amounts, sender or receiver', $this->logs->getRecords()[0]->context['why']);

        $network = $this->network(static fn(string $path): array => str_ends_with($path, '/internal-transactions') ? self::page([$odd]) : self::page([]));
        self::assertSame(intdiv(self::AT, 1000) + 4, self::read($network, 'inner')->gapUntil, 'alone in a quiet list, one transaction does not shut the method');
        self::assertFalse($this->logs->hasErrorRecords());

        $network = $this->network(static fn(string $path): array => str_ends_with($path, '/internal-transactions') ? self::page(array_fill(0, 10, $odd)) : self::page([self::row('TRX')]));
        $reading = self::read($network, 'TRX');
        self::assertSame([[self::ID], intdiv(self::AT, 1000) + 4, intdiv(self::NOW - 60_000, 1000)], [array_column($reading->transfers, 'transaction'), $reading->gapUntil, $reading->upTo]);
        self::assertTrue($this->logs->hasErrorThatContains('TronGrid\'s answers may have changed'));
    }

    /** Its gap is told by a list cut short as by a whole one: the next read begins after it. */
    public function testARowNotUnderstoodInAListCutShortIsToldAsAGapToo(): void
    {
        $odd = self::changed(self::row('USDT'), ['value' => null]);
        $later = self::changed(self::row('USDT'), ['block_timestamp' => self::AT + 9000]);
        $reading = self::read($this->network(static fn(): array => self::changed(self::page([$odd, $later]), ['meta.fingerprint' => 'more']), ''), 'USDT');

        self::assertSame([null, (string) (self::AT + 9000), intdiv(self::AT, 1000) + 1], [$reading->upTo, $reading->cursor, $reading->gapUntil]);
    }

    /** And by a list whose next page fails: what was read is kept, the row's gap with it. */
    public function testARowNotUnderstoodBeforeAListFailsIsToldAsAGapToo(): void
    {
        $odd = self::changed(self::row('USDT'), ['value' => null]);
        $later = self::changed(self::row('USDT'), ['block_timestamp' => self::AT + 9000]);
        $network = $this->network(static fn(string $path, array $query): array|Response => isset($query['fingerprint'])
            ? new Response(500, [], '{}')
            : self::changed(self::page([$odd, $later]), ['meta.fingerprint' => 'more']));
        $reading = self::read($network, 'USDT');

        self::assertSame([null, (string) (self::AT + 9000), intdiv(self::AT, 1000) + 1], [$reading->upTo, $reading->cursor, $reading->gapUntil]);
    }

    /** What a list gave is kept whatever its next page answers, the reading cut there; at the block it began at it is thrown. */
    public function testWhatWasReadIsKeptWhateverStopsTheReadingAfterIt(): void
    {
        $wrong = [new Response(500, [], '{}'), ['data' => [], 'success' => true], self::page([['type' => 'Transfer']])];
        foreach ([self::AT => [null, (string) self::AT], self::AT - 1000 => ['failed', (string) (self::AT - 1000)]] as $at => [$failed, $cursor]) {
            foreach ($wrong as $n => $answer) {
                $network = $this->network(static fn(string $path, array $query): array|Response => isset($query['fingerprint'])
                    ? $answer
                    : self::changed(self::page([self::changed(self::row('USDT'), ['block_timestamp' => $at])]), ['meta.fingerprint' => 'more']));
                $reading = self::read($network, 'USDT');
                self::assertSame([[self::ID], $cursor, null, null], [array_column($reading->transfers, 'transaction'), $reading->cursor, $reading->upTo, $reading->gapUntil], "answer {$n}");
                self::assertSame($failed !== null, $reading->failed !== null);
            }
        }
    }

    /** TRX is in two lists: one that cannot be read takes nothing of the other's away, and is told beside it. */
    public function testAListThatCannotBeReadTakesNothingOfTheOthersAway(): void
    {
        foreach (['inner' => 'transactions', 'TRX' => 'internal-transactions'] as $read => $broken) {
            $network = $this->network(static fn(string $path): array|Response => str_ends_with($path, "/{$broken}") ? new Response(500, [], '{}') : self::page([self::row($read)]));
            $reading = self::read($network, 'TRX');
            self::assertSame([[self::ID], null], [array_column($reading->transfers, 'transaction'), $reading->upTo]);
            self::assertStringContainsString("did not list the wallet's {$broken}", (string) $reading->failed?->detail);
        }
        $this->assertUnread('did not list the wallet\'s transactions', fn() => self::read($this->network(static fn(string $path): array|Response => str_ends_with($path, '/events') ? [] : new Response(500, [], '{}')), 'TRX'));
    }

    /** Out of time, a read of two crowded lists makes no more calls, and still comes past the blocks it began at. */
    public function testAReadOutOfTimeEndsAndComesFurther(): void
    {
        $crowded = fn(string $list): \Closure => static fn(string $path, array $query): array => self::changed(self::page([self::changed(self::row($list), ['block_timestamp' => (int) ($query['min_timestamp'] ?? 0)])]), ['meta.fingerprint' => 'more']);
        $network = $this->network(static fn(string $path, array $query): array => $crowded(str_ends_with($path, '/internal-transactions') ? 'inner' : 'TRX')($path, $query));
        $reading = $network->read(self::wallet('TRX'), self::cursor(), ReadTime::of(0));

        self::assertCount(3, $this->asked, 'the clock, and each list once');
        self::assertSame([self::AT - 999 . ',' . (self::AT - 999), null, intdiv(self::AT - 1000, 1000) + 1], [$reading->cursor, $reading->upTo, $reading->gapUntil]);
    }

    /**
     * Every ask of a row too large comes to an end, with few calls or many, a little further than it began: past the row's
     * block, or as near to it as the calls allow — in each of the lists, whose pages are not of one length.
     */
    #[DataProvider('listsOfRowsTooLarge')]
    public function testARowTooLargeIsSteppedOverWhereverItIsAndHoweverFewTheCalls(string $coin, string $list): void
    {
        $block = self::AT - 1000 + 7_201_000;
        $now = $block + 3_600_000;
        foreach (['' => [8, 1_500_000], 'a-key-of-the-owners' => [25, 3_000]] as $key => [$most, $near]) {
            $network = $this->network(static function (string $path, array $query) use ($block, $list): array|Response {
                [$from, $until] = [(int) ($query['min_timestamp'] ?? 0),(int) ($query['max_timestamp'] ?? PHP_INT_MAX)];

                return $path !== '/v1/accounts/' . FakeTronGrid::WALLET . "/{$list}" || $from > $block || $until < $block
                    ? self::page([])
                    : new Response(200, ['Content-Length' => '2000000'], '');
            }, $key, self::events($now - 60_000, $now));
            $reading = self::read($network, $coin);
            $next = explode(',', $reading->cursor)[$coin === 'inner' ? 1 : 0];

            self::assertNull($reading->upTo);
            self::assertGreaterThan($block, (int) $next);
            self::assertLessThan($block + $near, (int) $next);
            self::assertSame(intdiv((int) $next - 1, 1000) + 1, $reading->gapUntil);
            self::assertLessThanOrEqual($most + 2, count($this->asked), 'the clock, and the other list');
            self::assertTrue($this->logs->hasWarningThatContains('could not be read whole'));

            $on = self::read($network, $coin, $reading->cursor);
            self::assertSame([intdiv($now - 60_000, 1000), null], [$on->upTo, $on->gapUntil]);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function listsOfRowsTooLarge(): iterable
    {
        foreach (self::LISTS as $coin => $list) {
            yield $coin => [$coin, $list];
        }
    }

    /**
     * A page too large ends a walk, and the next begins at the last block read: its transfers come again, and are one each —
     * two would be told apart as two equal ones of a transaction.
     */
    public function testATransferReadAgainInAShorterPageIsOne(): void
    {
        $network = $this->network(static fn(string $path, array $query): array|Response => match (true) {
            !str_ends_with($path, '/transactions') => self::page([]),
            isset($query['fingerprint']) => new Response(200, ['Content-Length' => '2000000'], ''),
            $query['limit'] === '100' => self::changed(self::page([self::changed(self::row('TRX'), ['txID' => str_repeat('b', 64), 'block_timestamp' => self::AT - 1000]), self::row('TRX')]), ['meta.fingerprint' => 'more']),
            default => self::page([self::row('TRX'), self::changed(self::row('TRX'), ['txID' => str_repeat('c', 64)])]),
        });

        self::assertSame([str_repeat('b', 64), self::ID, str_repeat('c', 64)], array_column(self::read($network, 'TRX')->transfers, 'transaction'));
    }

    /** Without a key a read takes two pages, eight at the most while they are all of one block; each call waits for the last. */
    public function testAReadWithoutAKeyMakesFewCalls(): void
    {
        foreach ([self::AT => 2, self::AT - 1000 => 8] as $at => $pages) {
            $this->sleeper->microseconds = [];
            $network = $this->network(static fn(): array => self::changed(self::page([self::changed(self::row('USDT'), ['block_timestamp' => $at])]), ['meta.fingerprint' => 'more']), '');
            $reading = self::read($network, 'USDT');

            self::assertCount($pages + 1, $this->asked);
            self::assertGreaterThanOrEqual($pages, count($this->sleeper->microseconds));
            self::assertSame([null, $pages === 8], [$reading->upTo, $reading->gapUntil !== null]);
            self::assertSame((string) ($pages === 8 ? $at + 1 : $at), $reading->cursor);
        }
    }

    /** A network that answers nothing holds a customer's tap for some seconds, whatever the shop's own limit is set to. */
    public function testNoCallWaitsLong(): void
    {
        $trongrid = new FakeTronGrid();
        $id = $trongrid->trx('5');
        $limits = [];
        $client = new Client(['handler' => static function (RequestInterface $request, array $options) use ($trongrid, &$limits): PromiseInterface {
            $limits[$request->getUri()->getPath()] = [$options['timeout'] ?? null, $options['connect_timeout'] ?? null];

            return $trongrid($request, $options);
        }]);
        $network = new TronNetwork(FakeTronGrid::KEY, $client, $this->sleeper, new Logger('test', [$this->logs]));
        $network->read(self::wallet('TRX'), $network->start(self::wallet('TRX'))->cursor, ReadTime::of(60));
        $network->find(self::wallet('TRX'), $id);

        self::assertCount(5, $limits, 'the clock, both lists, and what a transaction did and was');
        self::assertSame([[15, 5]], array_values(array_unique($limits, SORT_REGULAR)));
    }

    /**
     * TronGrid as `$answer` has it answer everything but the clock, which `$events` does; asked nothing yet.
     *
     * @param \Closure(string, array<array-key, mixed>): (array<string, mixed>|Response) $answer By the path and the query
     * @param array<string, mixed>|null $events
     */
    private function network(\Closure $answer, string $key = 'a-key-of-the-owners', ?array $events = null): TronNetwork
    {
        $this->asked = [];
        $client = new Client(['handler' => HandlerStack::create(fn(RequestInterface $request): PromiseInterface => $this->answered($request, $answer, $events ?? self::events(self::NOW - 60_000)))]);

        return new TronNetwork($key, $client, $this->sleeper, new Logger('test', [$this->logs]));
    }

    /**
     * @param \Closure(string, array<array-key, mixed>): (array<string, mixed>|Response) $answer
     * @param array<string, mixed> $events
     */
    private function answered(RequestInterface $request, \Closure $answer, array $events): PromiseInterface
    {
        $this->asked[] = $request;
        parse_str($request->getUri()->getQuery(), $query);
        $path = $request->getUri()->getPath();
        $said = $answer($path, $query);

        return new FulfilledPromise($said instanceof Response ? $said : new Response(200, [], json_encode((object) (str_ends_with($path, '/events') ? $events : $said), JSON_THROW_ON_ERROR)));
    }

    /** @param \Closure(): list<mixed> $ask */
    private function assertCameTo(string $expected, mixed $transfer, \Closure $ask): void
    {
        if ($expected === self::UNREAD) {
            $this->assertUnread('could not be read', $ask);

            return;
        }
        self::assertSame($expected === self::NONE ? [] : $transfer, $ask());
    }

    private function assertUnread(string $said, \Closure $ask): void
    {
        try {
            $ask();
            self::fail('taken for an answer');
        } catch (GatewayUnavailableException $e) {
            self::assertStringContainsString($said, $e->detail);
        }
    }

    private static function wallet(string $kind): Wallet
    {
        return new Wallet($kind === 'USDT' ? Currency::USDT : Currency::TRX, FakeTronGrid::WALLET, FakeTronGrid::WALLET);
    }

    private static function read(TronNetwork $network, string $kind, ?string $cursor = null): Reading
    {
        return $network->read(self::wallet($kind), $cursor ?? self::cursor(), ReadTime::of(60));
    }

    private static function cursor(): string
    {
        return (self::AT - 1000) . ',' . (self::AT - 1000);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private static function page(array $rows): array
    {
        return ['data' => $rows, 'success' => true, 'meta' => ['at' => self::NOW, 'page_size' => count($rows)]];
    }

    /** @return array<string, mixed> */
    private static function events(int $newest, int $now = self::NOW): array
    {
        return ['data' => [['block_timestamp' => $newest]], 'success' => true, 'meta' => ['at' => $now]];
    }

    /** @return array<string, mixed> A row of the list that is a transfer of five to the wallet */
    private static function row(string $list): array
    {
        [$from, $to] = [TronAddress::hex(FakeTronGrid::SENDER), TronAddress::hex(FakeTronGrid::WALLET)];

        return match ($list) {
            'USDT' => ['transaction_id' => self::ID, 'token_info' => ['symbol' => 'USDT', 'address' => TronNetwork::USDT, 'decimals' => 6, 'name' => 'Tether USD'], 'block_timestamp' => self::AT, 'from' => FakeTronGrid::SENDER, 'to' => FakeTronGrid::WALLET, 'type' => 'Transfer', 'value' => '5000000'],
            'TRX' => ['txID' => self::ID, 'block_timestamp' => self::AT, 'raw_data' => ['contract' => [['type' => 'TransferContract', 'parameter' => ['value' => ['amount' => 5000000, 'owner_address' => $from, 'to_address' => $to]]]]], 'ret' => [['contractRet' => 'SUCCESS', 'fee' => 267000]]],
            default => ['internal_tx_id' => str_repeat('2', 64), 'data' => ['note' => 'call', 'rejected' => false, 'call_value' => ['_' => 5000000]], 'block_timestamp' => self::AT, 'to_address' => $to, 'tx_id' => self::ID, 'from_address' => $from],
        };
    }

    /** @return array<string, mixed> The record of a transaction that moved five to the wallet */
    private static function info(string $kind): array
    {
        return ['id' => self::ID, 'blockNumber' => 78457663, 'blockTimeStamp' => self::AT, 'receipt' => ['net_fee' => 345000, 'result' => 'SUCCESS']] + ($kind === 'USDT'
            ? ['log' => [['address' => 'a614f803b6fd780986a42c78ec9c7f77e6ded13c', 'topics' => [FakeTronGrid::TRANSFER, self::word(FakeTronGrid::SENDER), self::word(FakeTronGrid::WALLET)], 'data' => str_pad('4c4b40', 64, '0', STR_PAD_LEFT)]]]
            : ['internal_transactions' => [['hash' => str_repeat('2', 64), 'caller_address' => TronAddress::hex(FakeTronGrid::SENDER), 'transferTo_address' => TronAddress::hex(FakeTronGrid::WALLET), 'callValueInfo' => [['callValue' => 5000000]], 'note' => '63616c6c']]]);
    }

    /** An address as a log's topic writes it. */
    private static function word(string $address): string
    {
        return str_pad(substr((string) TronAddress::hex($address), 2), 64, '0', STR_PAD_LEFT);
    }

    /**
     * @param array<array-key, mixed> $answer
     * @param array<array-key, mixed> $change By a path of keys, a dot between; null takes the field out
     * @return array<array-key, mixed>
     */
    private static function changed(array $answer, array $change): array
    {
        foreach ($change as $path => $value) {
            [$key, $rest] = explode('.', (string) $path, 2) + [1 => null];
            if ($rest !== null) {
                $answer[$key] = self::changed((array) $answer[$key], [$rest => $value]);
            } elseif ($value === null) {
                unset($answer[$key]);
            } else {
                $answer[$key] = $value;
            }
        }

        return $answer;
    }
}
