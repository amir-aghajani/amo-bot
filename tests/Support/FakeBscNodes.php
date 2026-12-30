<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\Chain\Bsc\BscNetwork;
use App\Modules\Payments\Models\Payment;
use Brick\Math\BigInteger;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for the nodes of BNB Smart Chain over one small chain of the test's own, a block each 0.45 seconds of the
 * test's clock, the newest FINALITY of them not final. Its answers have the shapes read off the live nodes (2026-12-29):
 * the public ones that list logs (LISTING) do so for the last 10,000 blocks and no more than 10,000 a call; BNB Chain's
 * own refuse every list and answer for any receipt; the owner's own (NODE) does both, and with another key than KEY
 * answers a 401. People send: transfer() (USDT, or a token of that name with another contract), failed or not final yet
 * where asked, and batch(), several sums in one transaction; pay() sends what a payment asks. Of one node, by its host:
 * `$down` is out of reach (ownAlone(): every one but the owner's), `$refuses` answers every question with that HTTP
 * status, `$chains` is of another chain, `$late` is that many blocks behind — ahead, below none —, `$forgot` the
 * transactions named, `$invents` a transfer that never was, and `$lies` has it answer something else than the chain's.
 *
 * Not read off a live node: that a keyed one answers as the public ones do and a wrong key gets a 401 — none was tried —,
 * and which nodes date their logs. Some do and some do not; here the second public one stands for those that do not.
 */
final class FakeBscNodes
{
    public const KEY = '9f3c1e7a5b2d4860a1c7e9f30b5d2846';

    /** The owner's own node, its key in its address. */
    public const NODE = 'https://bsc-mainnet.node.example/v1/' . self::KEY;
    public const OWN = 'bsc-mainnet.node.example';

    /** The public nodes that list logs, and the first two of BNB Chain's own. */
    public const LISTING = 'bsc-rpc.publicnode.com';
    public const LISTING_NEXT = 'rpc-bnb.blockmachine.io';
    public const DECIDING = 'bsc-dataseed.bnbchain.org';
    public const DECIDING_NEXT = 'bsc-dataseed.nariox.org';

    /** The shop's wallet as its app shows it and as it is kept, and another's. */
    public const TYPED = '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed';
    public const WALLET = '0x5aaeb6053f3e94c9b9a09f33669435e7ef1beaed';
    public const OTHER_WALLET = '0x44a7d6df037d995d968b1e5ac96961507fb18b4b';

    /** Blocks behind the newest that the finalized one is. */
    public const FINALITY = 2;

    private const SENDER = '0x64b41435a4bde88fed91bec121b9b4568774e542';
    private const TRANSFER = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    /** The chain's first block here, and its time. */
    private const FIRST = 50_000_000;
    private const BEGAN = 1_760_000_000;

    /** Blocks of a public node's logs, and the most of one call. */
    private const KEPT = 10_000;

    /** @var list<array{host: string, method: string, params: list<mixed>}> */
    public array $calls = [];

    /** @var list<string> */
    public array $down = [];

    /** @var array<string, int> */
    public array $refuses = [];

    /** @var array<string, int> */
    public array $chains = [];

    /** @var array<string, int> */
    public array $late = [];

    /** @var array<string, list<string>> */
    public array $forgot = [];

    /** @var array<string, string> By the host, the units of a transfer to the shop it alone tells of */
    public array $invents = [];

    /** @var array<string, \Closure(string, list<mixed>, mixed): mixed> By the host, what it says for the chain's own result — null where it refused —, by the method and its parameters */
    public array $lies = [];

    /** @var array{method: string, answer: Response|null}|null The next question of that method is answered so, once; null: nothing in time */
    public ?array $instead = null;

    /** @var array<string, array{block: int, failed: bool, logs: list<array{from: string, to: string, units: string, contract: string}>}> By transaction hash */
    private array $chain = [];

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $host = $request->getUri()->getHost();
        $asked = json_decode((string) $request->getBody(), true);
        if ($request->getMethod() !== 'POST' || !is_array($asked) || ($asked['jsonrpc'] ?? null) !== '2.0' || !is_int($asked['id'] ?? null) || !is_string($asked['method'] ?? null) || !is_array($asked['params'] ?? null)) {
            throw new \LogicException("No JSON-RPC question was sent to {$host}.");
        }
        ['id' => $id, 'method' => $method] = $asked;
        $params = array_values($asked['params']);
        $this->calls[] = ['host' => $host, 'method' => $method, 'params' => $params];
        $lost = $this->instead !== null && $this->instead['method'] === $method ? $this->instead : null;
        if ($lost !== null) {
            $this->instead = null;
        }
        if (in_array($host, $this->down, true) || ($lost !== null && $lost['answer'] === null)) {
            return new RejectedPromise(new NetworkTimeoutException('cURL error 28: Operation timed out for ' . $request->getUri(), $request));
        }
        if ($lost !== null) {
            return new FulfilledPromise($lost['answer']);
        }
        if (isset($this->refuses[$host])) {
            return self::error($id, $this->refuses[$host], -32005, 'limit exceeded');
        }
        if ($host === self::OWN && !str_ends_with($request->getUri()->getPath(), '/' . self::KEY)) {
            return self::answer(401, ['message' => 'no such key: ' . $request->getUri()->getPath()]);
        }
        $head = self::blockAt(now()->getTimestamp()) - ($this->late[$host] ?? 0);

        $answer = match ($method) {
            'eth_chainId' => self::result($id, self::hex($this->chains[$host] ?? 56)),
            'eth_getBlockByNumber' => self::result($id, $this->block($params, $head)),
            'eth_getLogs' => $this->list($id, $host, $params, $head),
            'eth_getTransactionReceipt' => self::result($id, $this->receipt($host, $params[0] ?? null, $head)),
            default => throw new \LogicException("FakeBscNodes has no {$method}."),
        };
        if (!isset($this->lies[$host])) {
            return $answer;
        }
        $true = json_decode((string) $answer->wait()->getBody(), true)['result'] ?? null;
        $said = ($this->lies[$host])($method, $params, $true);

        return $said === $true ? $answer : self::result($id, $said);
    }

    /** Somebody sent `$units` of USDT — or of another token calling itself that —, `$ago` seconds ago; the transaction's hash. */
    public function transfer(string $units, string $to = self::WALLET, bool $final = true, bool $failed = false, string $contract = BscNetwork::USDT, int $ago = 0, string $from = self::SENDER): string
    {
        return $this->mine([['from' => $from, 'to' => $to, 'units' => $units, 'contract' => $contract]], $final, $failed, $ago);
    }

    /** @param list<string> $sums Units of USDT sent to the shop's wallet in one transaction */
    public function batch(array $sums): string
    {
        return $this->mine(array_map(static fn(string $units): array => ['from' => self::SENDER, 'to' => self::WALLET, 'units' => $units, 'contract' => BscNetwork::USDT], $sums));
    }

    /** The payment's customer sends exactly what it asks. */
    public function pay(Payment $payment): string
    {
        $invoice = $payment->invoice ?? [];

        return $this->transfer($invoice['units'], $invoice['address']);
    }

    /** Every public node goes out of reach: the owner's own is the only one there. */
    public function ownAlone(): void
    {
        $this->down = array_map(static fn(string $url): string => (string) parse_url($url, PHP_URL_HOST), [...BscNetwork::LISTING, ...BscNetwork::DECIDING]);
    }

    /** The newest block of a moment. */
    public static function blockAt(int $at): int
    {
        return self::FIRST + intdiv(($at - self::BEGAN) * 20, 9);
    }

    /** @return list<list<mixed>> The parameters of each question of that method, to that node */
    public function asked(string $method, ?string $host = null): array
    {
        return array_column(array_filter($this->calls, static fn(array $call): bool => $call['method'] === $method && ($host === null || $call['host'] === $host)), 'params');
    }

    /** @return list<string> The nodes asked, each once, in their order */
    public function hosts(): array
    {
        return array_values(array_unique(array_column($this->calls, 'host')));
    }

    /** @param list<array{from: string, to: string, units: string, contract: string}> $logs */
    private function mine(array $logs, bool $final = true, bool $failed = false, int $ago = 0): string
    {
        $hash = '0x' . hash('sha256', 'bsc ' . count($this->chain));
        $this->chain[$hash] = ['block' => self::blockAt(now()->getTimestamp() - $ago) - ($final ? self::FINALITY : 0), 'failed' => $failed, 'logs' => $logs];

        return $hash;
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function block(array $params, int $head): ?array
    {
        $number = $params[0] === 'finalized' ? $head - self::FINALITY : self::number($params[0]);

        return $number > $head ? null : ['number' => self::hex($number), 'hash' => self::hashOf($number), 'parentHash' => self::hashOf($number - 1), 'timestamp' => self::hex(self::timeOf($number)), 'transactions' => []];
    }

    /** @param list<mixed> $params */
    private function list(int $id, string $host, array $params, int $head): PromiseInterface
    {
        if (!in_array($host, [self::OWN, self::LISTING, self::LISTING_NEXT], true)) {
            return self::error($id, 200, -32005, 'limit exceeded');
        }
        $filter = $params[0] ?? null;
        if (!is_array($filter) || ($filter['address'] ?? null) !== BscNetwork::USDT || ($filter['topics'][0] ?? null) !== self::TRANSFER || !is_string($filter['topics'][2] ?? null)) {
            throw new \LogicException('The logs asked for are not one token\'s transfers to one wallet.');
        }
        [$from, $to] = [self::number($filter['fromBlock']), self::number($filter['toBlock'])];
        if ($to > $head) {
            return self::error($id, 200, -32602, 'block range extends beyond current head block');
        }
        if ($to - $from >= self::KEPT) {
            return self::error($id, 200, -32602, 'query exceeds max block range 10000');
        }
        if ($host !== self::OWN && $from <= $head - self::KEPT) {
            return self::error($id, 403, -32602, 'Archive requests require a personal token');
        }
        $rows = [];
        foreach ($this->chain as $hash => $made) {
            foreach ($made['block'] >= $from && $made['block'] <= $to ? self::logs($hash, $made, $host !== self::LISTING_NEXT) : [] as $log) {
                if ($log['address'] === $filter['address'] && $log['topics'][2] === $filter['topics'][2]) {
                    $rows[] = $log;
                }
            }
        }
        if (isset($this->invents[$host])) {
            array_push($rows, ...self::logs('0x' . str_repeat('ee', 32), ['block' => $to, 'failed' => false, 'logs' => [['from' => self::SENDER, 'to' => self::WALLET, 'units' => $this->invents[$host], 'contract' => BscNetwork::USDT]]], true));
        }

        return self::result($id, $rows);
    }

    /** @return array<string, mixed>|null */
    private function receipt(string $host, mixed $hash, int $head): ?array
    {
        $made = is_string($hash) ? $this->chain[$hash] ?? null : null;
        if (!is_string($hash) || $made === null || $made['block'] > $head || in_array($hash, $this->forgot[$host] ?? [], true)) {
            return null;
        }

        return [
            'transactionHash' => $hash,
            'blockNumber' => self::hex($made['block']),
            'blockHash' => self::hashOf($made['block']),
            'from' => self::SENDER,
            'to' => '0x' . str_repeat('ab', 20),
            'status' => $made['failed'] ? '0x0' : '0x1',
            'logs' => self::logs($hash, $made, false),
        ];
    }

    /**
     * A transaction's logs, none of a failed one; first a transfer of the same transaction to somebody else.
     *
     * @param array{block: int, failed: bool, logs: list<array{from: string, to: string, units: string, contract: string}>} $made
     * @return list<array{address: string, topics: list<string>, ...<string, mixed>}>
     */
    private static function logs(string $hash, array $made, bool $dated): array
    {
        $rows = [];
        foreach ($made['failed'] ? [] : [['from' => self::SENDER, 'to' => self::OTHER_WALLET, 'units' => '1000000000000000000', 'contract' => BscNetwork::USDT], ...$made['logs']] as $i => $log) {
            $rows[] = [
                'address' => $log['contract'],
                'topics' => [self::TRANSFER, self::word(substr($log['from'], 2)), self::word(substr($log['to'], 2))],
                'data' => self::word(BigInteger::of($log['units'])->toBase(16)),
                'blockNumber' => self::hex($made['block']),
                'blockHash' => self::hashOf($made['block']),
                'transactionHash' => $hash,
                'transactionIndex' => '0x5',
                'logIndex' => self::hex($i),
                'removed' => false,
            ] + ($dated ? ['blockTimestamp' => self::hex(self::timeOf($made['block']))] : []);
        }

        return $rows;
    }

    /** A block's time, in whole seconds, as the chain writes it. */
    private static function timeOf(int $block): int
    {
        return self::BEGAN + intdiv(($block - self::FIRST) * 9 + 19, 20);
    }

    private static function hashOf(int $block): string
    {
        return '0x' . hash('sha256', "block {$block}");
    }

    private static function word(string $hex): string
    {
        return '0x' . str_pad($hex, 64, '0', STR_PAD_LEFT);
    }

    private static function hex(int $number): string
    {
        return '0x' . dechex($number);
    }

    /** A number as a node takes one: hex, with no zero before it. */
    private static function number(mixed $hex): int
    {
        if (!is_string($hex) || preg_match('/\A0x(0|[1-9a-f][0-9a-f]*)\z/', $hex) !== 1) {
            throw new \LogicException('A node takes no such number: ' . json_encode($hex));
        }

        return (int) hexdec(substr($hex, 2));
    }

    private static function result(int $id, mixed $result): PromiseInterface
    {
        return self::answer(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private static function error(int $id, int $status, int $code, string $message): PromiseInterface
    {
        return self::answer($status, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }

    /** @param array<string, mixed> $answer */
    private static function answer(int $status, array $answer): PromiseInterface
    {
        return new FulfilledPromise(new Response($status, ['Content-Type' => 'application/json'], json_encode($answer, JSON_THROW_ON_ERROR)));
    }
}
