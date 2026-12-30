<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\Chain\Tron\TronAddress;
use App\Modules\Payments\Drivers\Chain\Tron\TronNetwork;
use App\Modules\Payments\Models\Payment;
use Brick\Math\BigInteger;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for TronGrid over a small chain of the test's own, its answers in the shapes read off the live API
 * (2026-12-29): an account's lists of token transfers, transactions and inner transactions — newest first unless asked
 * otherwise, a page at a time, 200 rows at most, a fingerprint held to the query it was given for, what the account sent
 * too unless `only_to` asks, solidified rows alone when `only_confirmed` does —, the newest event of USDT's contract, a
 * minute old, and one transaction's info and call at the solidified state and at the head, `{}` for one not there and an
 * `Error` under HTTP 200 for what is no id. With no key, or KEY; any other is the 401 a wrong one gets. A block comes every
 * three seconds, and its rows have one time.
 *
 * People send: transfer() (USDT, or a token of that name with another contract), approval() (a sum allowed, none moved),
 * trx() (a plain transfer, with a comment of any length), trxFromContract() (in the inner list alone), trc10() (a
 * worthless token's row, which names an amount as TRX's does), each failed or not final yet where asked; pay() sends what
 * a payment asks. solidify() makes every block final; stall() stops the index the lists are made of, the nodes going on,
 * and resume() starts it; busy() refuses the next calls as too many; down() takes it all out of reach. Assumed, the live
 * answers being silent: a list of no rows has the same `meta`.
 *
 * @phpstan-type Made array{kind: string, from: string, to: string, value: string, at: int, final: bool, failed: bool, contract: string, comment: int}
 */
final class FakeTronGrid
{
    public const KEY = '3f1c9a52-7b0d-4c1e-9a34-5d2b8e6f7a10';

    /** The shop's wallet, another shop's, and who sends. */
    public const WALLET = 'TNXoiAJ3dct8Fjg4M9fkLFh9S2v9TXc32G';
    public const OTHER_WALLET = 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf';
    public const SENDER = 'TDqSquXBgUCLYvYC4XZgrprLK589dkhSCf';

    /** The logs of a token's transfer and of an approval. */
    public const TRANSFER = 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
    public const APPROVAL = '8c5be1e5ebec7d5bd14f71427d1e84f3dd0314c0f7b2291e5b200ac8c7c3b925';

    /** Milliseconds between two blocks, and those the newest confirmed one is behind. */
    private const BLOCK = 3_000;
    private const LAG = 60_000;

    /** @var list<array{method: string, path: string, query: array<string, string>, id: string|null, key: string}> */
    public array $calls = [];

    /** The most rows a page holds, whatever a call asks: small, for a test of paging. */
    public int $pageRows = 200;

    /** @var array<string, Made> By transaction id */
    private array $chain = [];

    private bool $down = false;

    /** Calls still to be refused as too many. */
    private int $busy = 0;

    /** The time of the last block the index took in, once it stands still. */
    private ?int $stalled = null;

    private int $next = 0;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        parse_str($request->getUri()->getQuery(), $query);
        $body = json_decode((string) $request->getBody(), true);
        $id = is_array($body) && is_string($body['value'] ?? null) ? $body['value'] : null;
        $key = $request->getHeaderLine('TRON-PRO-API-KEY');
        $path = $request->getUri()->getPath();
        $this->calls[] = ['method' => $request->getMethod(), 'path' => $path, 'query' => array_map(strval(...), $query), 'id' => $id, 'key' => $key];
        if ($this->down) {
            return new RejectedPromise(new NetworkTimeoutException('cURL error 28: Operation timed out for ' . $request->getUri(), $request));
        }
        if ($key !== '' && $key !== self::KEY) {
            return self::answer(401, ['Error' => 'ApiKey not exists']);
        }
        if ($this->busy > 0) {
            $this->busy--;

            return self::answer(429, $key === ''
                ? ['Error' => 'request credit rate exceeded the allowed_credit(300 credits/s), and the query server is suspended for 5 s.']
                : ['success' => false, 'error' => 'The key exceeds the frequency limit', 'statusCode' => 429]);
        }

        return match (true) {
            $path === '/v1/contracts/' . TronNetwork::USDT . '/events' => $this->events($query),
            preg_match('~\A/v1/accounts/(T\w{33})/(transactions/trc20|transactions|internal-transactions)\z~', $path, $list) === 1 => $this->list($list[1], $list[2], $query),
            preg_match('~\A/(walletsolidity|wallet)/(gettransactioninfobyid|gettransactionbyid)\z~', $path, $ask) === 1 && $id !== null => $this->transaction($id, $ask[1] === 'wallet', $ask[2] === 'gettransactioninfobyid'),
            default => throw new \LogicException("FakeTronGrid has no {$request->getMethod()} {$path}."),
        };
    }

    /** Somebody sent `$units` millionths of USDT — or of another token calling itself that —; the transaction's id. */
    public function transfer(string $units, string $to = self::WALLET, bool $final = true, bool $failed = false, string $contract = TronNetwork::USDT, ?int $at = null, string $from = self::SENDER): string
    {
        return $this->mine('token', $units, $to, $final, $failed, $contract, $at, $from);
    }

    /** Somebody let the wallet take `$units` millionths of their USDT: an amount and an address, and nothing moved. */
    public function approval(string $units): string
    {
        return $this->mine('approval', $units, self::WALLET, contract: TronNetwork::USDT);
    }

    /** Somebody sent `$units` sun of TRX, with a comment of `$comment` bytes. */
    public function trx(string $units, string $to = self::WALLET, bool $final = true, bool $failed = false, int $comment = 0): string
    {
        return $this->mine('trx', $units, $to, $final, $failed, comment: $comment);
    }

    /** A contract sent `$units` sun of TRX, as some exchanges do. */
    public function trxFromContract(string $units, string $to = self::WALLET, bool $final = true): string
    {
        return $this->mine('inner', $units, $to, $final);
    }

    /** Somebody sent `$units` of a TRC10 token. */
    public function trc10(string $units, string $to = self::WALLET): string
    {
        return $this->mine('trc10', $units, $to);
    }

    /** The payment's customer sends exactly what it asks. */
    public function pay(Payment $payment): string
    {
        $invoice = $payment->invoice ?? [];

        return $invoice['coin'] === 'TRX' ? $this->trx($invoice['units'], $invoice['address']) : $this->transfer($invoice['units'], $invoice['address']);
    }

    /** Every block so far is final. */
    public function solidify(): void
    {
        foreach ($this->chain as $id => $made) {
            $this->chain[$id] = ['final' => true] + $made;
        }
    }

    /** The index takes in no block from this moment on; it goes on answering. */
    public function stall(): void
    {
        $this->stalled = now()->getTimestamp() * 1000;
    }

    public function resume(): void
    {
        $this->stalled = null;
    }

    public function busy(int $calls): void
    {
        $this->busy = $calls;
    }

    public function down(): void
    {
        $this->down = true;
    }

    public function up(): void
    {
        $this->down = false;
    }

    /** @return list<array{method: string, path: string, query: array<string, string>, id: string|null, key: string}> The calls to an address holding `$path` */
    public function asked(string $path): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => str_contains($call['path'], $path)));
    }

    /** The transaction, in the block after the moment it was sent. */
    private function mine(string $kind, string $units, string $to, bool $final = true, bool $failed = false, string $contract = '', ?int $at = null, string $from = self::SENDER, int $comment = 0): string
    {
        $id = hash('sha256', 'tron ' . ++$this->next);
        $block = (int) ceil(($at ?? now()->getTimestamp()) * 1000 / self::BLOCK) * self::BLOCK;
        $this->chain[$id] = ['kind' => $kind, 'from' => $from, 'to' => $to, 'value' => $units, 'at' => $block, 'final' => $final, 'failed' => $failed, 'contract' => $contract, 'comment' => $comment];

        return $id;
    }

    /**
     * The newest event of USDT's contract: anybody's transfer, of a block just confirmed.
     *
     * @param array<array-key, mixed> $query
     */
    private function events(array $query): PromiseInterface
    {
        if (($query['only_confirmed'] ?? '') !== 'true' || ($query['limit'] ?? '') !== '1' || str_contains((string) ($query['order_by'] ?? ''), 'asc')) {
            throw new \LogicException('FakeTronGrid knows the newest confirmed event alone.');
        }
        $now = now()->getTimestamp() * 1000;
        $at = min($now - self::LAG, $this->stalled ?? $now);

        return self::answer(200, [
            'data' => [['block_number' => 89279600, 'block_timestamp' => $at - $at % self::BLOCK, 'contract_address' => TronNetwork::USDT, 'event_name' => 'Transfer', 'transaction_id' => str_repeat('e', 64)]],
            'success' => true,
            'meta' => ['at' => $now, 'fingerprint' => 'Cndjyb3v', 'page_size' => 1],
        ]);
    }

    /** @param array<array-key, mixed> $query */
    private function list(string $account, string $list, array $query): PromiseInterface
    {
        if (TronAddress::hex($account) === null) {
            return self::answer(400, ['error' => 'A valid account address is required.', 'statusCode' => 400, 'success' => false]);
        }
        if ((int) ($query['limit'] ?? 20) > 200) {
            return new FulfilledPromise(new Response(400, ['Content-Type' => 'text/plain'], 'Bad Request'));
        }
        $kinds = ['transactions/trc20' => ['token', 'approval'],'transactions' => ['trx', 'trc10'], 'internal-transactions' => ['inner']][$list];
        $held = md5($list . json_encode(array_diff_key($query, ['fingerprint' => true])));
        [$of, $from] = explode('.', (string) ($query['fingerprint'] ?? "{$held}.0"));
        if ($of !== $held) {
            return self::answer(400, ['error' => 'Invalid query filter(s)!: [fingerprint does not match current set of params]', 'statusCode' => 400, 'success' => false]);
        }
        $rows = array_filter($this->chain, fn(array $made): bool => in_array($made['kind'], $kinds, true)
            && ($made['to'] === $account || ($made['from'] === $account && ($query['only_to'] ?? '') !== 'true'))
            && $made['at'] >= (int) ($query['min_timestamp'] ?? 0) && $made['at'] <= (int) ($query['max_timestamp'] ?? PHP_INT_MAX)
            && ($this->stalled === null || $made['at'] <= $this->stalled)
            && ($made['final'] || ($query['only_confirmed'] ?? '') !== 'true')
            // A failed token call makes no transfer.
            && !($made['kind'] === 'token' && $made['failed'])
            && ($made['contract'] === '' || !isset($query['contract_address']) || $made['contract'] === $query['contract_address']));
        $newestFirst = ($query['order_by'] ?? 'block_timestamp,desc') === 'block_timestamp,desc';
        uasort($rows, static fn(array $a, array $b): int => $newestFirst ? $b['at'] <=> $a['at'] : $a['at'] <=> $b['at']);
        $size = min($this->pageRows, (int) ($query['limit'] ?? 20));
        $page = array_slice($rows, (int) $from, $size, true);
        $end = (int) $from + $size;

        return self::answer(200, [
            'data' => array_map($this->row(...), array_keys($page), array_values($page)),
            'success' => true,
            'meta' => ['at' => now()->getTimestamp() * 1000, 'page_size' => count($page)] + ($end < count($rows) ? ['fingerprint' => "{$held}.{$end}", 'links' => ['next' => 'https://evil.example/next']] : []),
        ]);
    }

    /**
     * @param Made $made
     * @return array<string, mixed>
     */
    private function row(string $id, array $made): array
    {
        return match ($made['kind']) {
            'token', 'approval' => ['transaction_id' => $id, 'token_info' => ['symbol' => 'USDT', 'address' => $made['contract'], 'decimals' => 6, 'name' => 'Tether USD'], 'block_timestamp' => $made['at'], 'from' => $made['from'], 'to' => $made['to'], 'type' => $made['kind'] === 'token' ? 'Transfer' : 'Approval', 'value' => $made['value']],
            'inner' => ['internal_tx_id' => hash('sha256', $id), 'data' => ['note' => 'call', 'rejected' => false, 'call_value' => ['_' => (int) $made['value']]], 'block_timestamp' => $made['at'], 'to_address' => TronAddress::hex($made['to']), 'tx_id' => $id, 'from_address' => TronAddress::hex(TronNetwork::USDT)],
            default => ['blockNumber' => 89279600, 'block_timestamp' => $made['at'], 'net_fee' => 267000, 'internal_transactions' => []] + $this->call($id, $made),
        };
    }

    private function transaction(string $id, bool $head, bool $info): PromiseInterface
    {
        if (!ctype_xdigit($id)) {
            return self::answer(200, ['Error' => 'class org.tron.core.services.http.JsonFormat$ParseException : 1:10: INVALID hex String']);
        }
        $made = $this->chain[$id] ?? null;
        if ($made === null || (!$head && !$made['final'])) {
            return self::answer(200, new \stdClass());
        }

        return self::answer(200, $info ? $this->info($id, $made) : $this->call($id, $made));
    }

    /**
     * @param Made $made
     * @return array<string, mixed>
     */
    private function call(string $id, array $made): array
    {
        $type = ['trx' => 'TransferContract', 'trc10' => 'TransferAssetContract'][$made['kind']] ?? 'TriggerSmartContract';

        $comment = str_repeat('61', $made['comment']);

        return [
            'txID' => $id,
            'raw_data' => ($comment === '' ? [] : ['data' => $comment]) + ['contract' => [['type' => $type, 'parameter' => ['type_url' => "type.googleapis.com/protocol.{$type}", 'value' => ['amount' => (int) $made['value'], 'owner_address' => TronAddress::hex($made['from']), 'to_address' => TronAddress::hex($made['to'])]]]], 'timestamp' => $made['at'] - 2500],
            // The whole transaction once more, its comment too.
            'raw_data_hex' => "0a02a1b2{$comment}",
            'ret' => [['contractRet' => $made['failed'] ? 'OUT_OF_ENERGY' : 'SUCCESS', 'fee' => 267000]],
        ];
    }

    /**
     * @param Made $made
     * @return array<string, mixed>
     */
    private function info(string $id, array $made): array
    {
        $plain = in_array($made['kind'], ['trx', 'trc10'], true);
        $info = ['id' => $id, 'fee' => 345000, 'blockNumber' => 78457663, 'blockTimeStamp' => $made['at'], 'contractResult' => [''], 'receipt' => ['net_fee' => 345000] + ($plain ? [] : ['result' => $made['failed'] ? 'OUT_OF_ENERGY' : 'SUCCESS'])];
        if ($made['failed']) {
            return $info + ['result' => 'FAILED', 'resMessage' => '4e6f7420656e6f75676820656e65726779'];
        }

        return $info + match ($made['kind']) {
            'token' => ['log' => [
                // A transfer of the same transaction to somebody else, before it: a batch.
                self::log(self::TRANSFER, $made['contract'], $made['from'], self::OTHER_WALLET, '1000000'),
                self::log(self::TRANSFER, $made['contract'], $made['from'], $made['to'], $made['value']),
            ]],
            'approval' => ['log' => [self::log(self::APPROVAL, $made['contract'], $made['from'], $made['to'], $made['value'])]],
            'inner' => ['internal_transactions' => [['hash' => hash('sha256', $id), 'caller_address' => TronAddress::hex(TronNetwork::USDT), 'transferTo_address' => TronAddress::hex($made['to']), 'callValueInfo' => [['callValue' => (int) $made['value']]], 'note' => '63616c6c']]],
            default => [],
        };
    }

    /** @return array<string, mixed> */
    private static function log(string $kind, string $contract, string $from, string $to, string $units): array
    {
        $word = static fn(string $hex): string => str_pad($hex, 64, '0', STR_PAD_LEFT);
        $bare = static fn(string $address): string => substr((string) TronAddress::hex($address), 2);

        return ['address' => $bare($contract), 'topics' => [$kind, $word($bare($from)), $word($bare($to))], 'data' => $word(BigInteger::of($units)->toBase(16))];
    }

    /** @param array<string, mixed>|\stdClass $answer */
    private static function answer(int $status, array|\stdClass $answer): PromiseInterface
    {
        return new FulfilledPromise(new Response($status, ['Content-Type' => 'application/json'], json_encode($answer, JSON_THROW_ON_ERROR)));
    }
}
