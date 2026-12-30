<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\Chain\Ton\TonAddress;
use App\Modules\Payments\Drivers\Chain\Ton\TonCell;
use App\Modules\Payments\Drivers\Chain\Ton\TonHash;
use App\Modules\Payments\Drivers\Chain\Ton\TonNetwork;
use App\Modules\Payments\Models\Payment;
use Brick\Math\BigInteger;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A stand-in for toncenter's index (v3) over a small chain of the test's own, its answers in the shapes read off the live
 * API (2026-12-29): an account's transactions by logical time, each naming the one before it, or one by its hash; the
 * trace of a transaction's or a message's hash; the last block; and USDT's master asked where an owner keeps theirs. With
 * no key, or KEY; any other is the 401 an unknown one gets. People send: gram(), usdt(), each a trace of the sender's own
 * transaction and the shop's, named as each knows it (senders(), signed()); pay() sends what a payment asks, with its memo
 * or without. What else a wallet's list holds: other() (a contract's change, a notice), bouncedBack(), out() (the owner's
 * own spending). pend() has a transfer not final yet and its trace going on until finish(), judge() gives its trace another
 * state, crowd() makes it one of a payout to many; lose() leaves one out of the list, swell() makes one large; stall()
 * stands the index still; down() takes it out of reach. Assumed, the live answers being silent: an account's first
 * transaction names "0" as the one before it, and a jetton message's body is the standard's (TEP-74).
 */
final class FakeToncenter
{
    public const KEY = '4e8d1c6b0f2a7395d8c1e4b7a6f30925c8d7e6b5a4938271605f4e3d2c1b0a99';

    /** The shop's wallet as customers are shown it, the same as its owner may type it, another shop's, and who sends. */
    public const WALLET = 'UQCZZcZoXzNTcvwf_iyrQkg5e1pegA5FYmruyC7NAkZ2bT-w';
    public const WALLET_BOUNCEABLE = 'EQCZZcZoXzNTcvwf_iyrQkg5e1pegA5FYmruyC7NAkZ2bWJ1';
    public const OTHER_WALLET = 'UQBWBKPxO2IUxOmYLAtQxilEI0aPN0hRj5R358zBD0bcn0mZ';
    public const SENDER = 'UQC-2swdf5N9RSK5vkEjQ3l3g7dB_HQXG-8ZeGFcFiiSrC_O';

    private const JETTONS_IN = '0x178d4519';

    /** @var list<array{method: string, path: string, query: array<string, string>, body: mixed, key: string}> */
    public array $calls = [];

    /** @var array<string, array<string, mixed>> Each transaction by its hash in hex, as it is answered */
    private array $chain = [];

    /** @var array<string, array{transactions: list<string>, message: string, state: string, incomplete: bool, others: int}> Each trace by the shop's transaction */
    private array $traces = [];

    /** @var array<string, true> The transactions left out of the lists */
    private array $lost = [];

    /** @var array<string, true> The transactions whose outcome is not written yet (pend()) */
    private array $undone = [];

    private bool $down = false;

    /** The moment the index stands still at. */
    private ?int $stalled = null;

    private int $time = 126_397_899_000_042;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        parse_str($request->getUri()->getQuery(), $query);
        $body = json_decode((string) $request->getBody(), true);
        $key = $request->getHeaderLine('X-API-Key');
        $path = $request->getUri()->getPath();
        $this->calls[] = ['method' => $request->getMethod(), 'path' => $path, 'query' => array_map(strval(...), $query), 'body' => $body, 'key' => $key];
        if ($this->down) {
            return new RejectedPromise(new NetworkTimeoutException('cURL error 28: Operation timed out for ' . $request->getUri(), $request));
        }
        if ($key !== '' && $key !== self::KEY) {
            return self::answer(401, ['ok' => false, 'error' => 'API key does not exist', 'code' => 401]);
        }

        return match ("{$request->getMethod()} {$path}") {
            'GET /api/v3/transactions' => $this->list($query),
            'GET /api/v3/traces' => $this->trace($query),
            'GET /api/v3/masterchainInfo' => self::answer(200, ['last' => ['workchain' => -1, 'seqno' => 115019703, 'gen_utime' => (string) ($this->stalled ?? now()->getTimestamp())], 'first' => ['workchain' => -1, 'seqno' => 3, 'gen_utime' => '1573822385']]),
            'POST /api/v3/runGetMethod' => self::master($body),
            default => throw new \LogicException("FakeToncenter has no {$request->getMethod()} {$path}."),
        };
    }

    /** Somebody sent `$units` nano of GRAM; the hash of the transaction it made at the wallet. A wallet `$new` has no contract yet: its transaction reads as aborted. */
    public function gram(string $units, ?string $memo = null, string $to = self::WALLET, bool $new = false, ?int $at = null): string
    {
        return $this->traced($this->put(self::raw($to), [
            'source' => self::raw(self::SENDER), 'value' => $units, 'opcode' => $memo === null ? null : '0x00000000',
            'message_content' => ['body' => 'te6cck', 'decoded' => $memo === null ? ['@type' => 'empty_cell'] : ['@type' => 'text_comment', 'comment' => $memo]],
        ], $new ? ['aborted' => true, 'compute_ph' => ['skipped' => true, 'reason' => 'no_state']] : [], at: $at));
    }

    /** Somebody sent `$units` millionths of USDT; the hash of the transaction it made at the owner's jetton wallet. A `$garbled` one carries a payload toncenter cannot read; `$own` has the owner send it to themselves. */
    public function usdt(string $units, ?string $memo = null, string $to = self::WALLET, bool $failed = false, bool $garbled = false, bool $own = false): string
    {
        $owner = self::raw($to);
        $hash = $this->put(self::jettonWallet($owner), [
            'source' => $own ? self::jettonWallet($owner) : '0:' . strtoupper(hash('sha256', 'the sender\'s jetton wallet')), 'value' => '49714798', 'opcode' => self::JETTONS_IN,
            'message_content' => ['body' => self::jettonBody($units), 'decoded' => $garbled ? null : [
                '@type' => 'jetton_internal_transfer', 'amount' => ['@type' => 'var_uint', 'len' => '3', 'value' => $units],
                'forward_payload' => ['@type' => 'second_from_either', 'value' => $memo === null ? ['@type' => 'empty_cell'] : ['@type' => 'text_comment', 'text' => $memo]],
            ]],
        ], $failed ? ['aborted' => true, 'compute_ph' => ['success' => false, 'exit_code' => 709], 'action' => null] : []);
        // The notice every transfer sends its owner, with a little gas.
        $this->other('0x7362d09c', '1', $to);

        return $this->traced($hash);
    }

    /** The payment's customer sends exactly what it asks, with its memo or `$memo` false without. */
    public function pay(Payment $payment, bool $memo = true): string
    {
        $invoice = $payment->invoice ?? [];
        $said = $memo ? $invoice['memo'] : null;

        return $invoice['coin'] === 'TON' ? $this->gram($invoice['units'], $said, $invoice['address']) : $this->usdt($invoice['units'], $said, $invoice['address']);
    }

    /** A contract's message to the wallet that brings GRAM and pays nothing: a swap's change (`0xd53276db`), a jetton's notice. */
    public function other(string $opcode, string $units, string $to = self::WALLET): string
    {
        return $this->put(self::raw($to), ['source' => self::raw(self::SENDER), 'value' => $units, 'opcode' => $opcode, 'message_content' => ['body' => 'te6cck', 'decoded' => null]], ['aborted' => true, 'compute_ph' => ['skipped' => true, 'reason' => 'no_gas']]);
    }

    /** GRAM the wallet sent straight back to who sent it, or money of its own come back to it (`$own`). */
    public function bouncedBack(string $units, bool $own = false): string
    {
        $in = ['source' => self::raw(self::SENDER), 'value' => $units, 'opcode' => null, 'bounced' => $own, 'message_content' => ['body' => 'te6cck', 'decoded' => null]];

        return $own ? $this->put(self::raw(self::WALLET), $in) : $this->put(self::raw(self::WALLET), $in, ['aborted' => true, 'bounce' => ['type' => 'ok']], [['bounced' => true, 'value' => $units]]);
    }

    /** The owner spends from the wallet. */
    public function out(string $units): string
    {
        return $this->put(self::raw(self::WALLET), ['source' => null, 'value' => null, 'bounced' => null, 'opcode' => '0x7369676e'], [], [['bounced' => false, 'value' => $units, 'destination' => self::raw(self::SENDER)]]);
    }

    /** The sender's own transaction of a transfer, in hex: what their wallet shows. */
    public function senders(string $hash): string
    {
        return $this->traces[$hash]['transactions'][0];
    }

    /** The hash of the message the sender's wallet signed for it. */
    public function signed(string $hash): string
    {
        return $this->traces[$hash]['message'];
    }

    /**
     * The transfer is not final yet, and its trace goes on; `$there` false: it has not come to the wallet; `$undone`: what
     * it did is not written yet, so it reads as aborted until finish().
     */
    public function pend(string $hash, bool $there = true, bool $undone = false): void
    {
        $this->chain[$hash]['finality'] = 'confirmed';
        if ($undone) {
            $this->chain[$hash]['description']['aborted'] = true;
            $this->undone[$hash] = true;
        }
        $this->judge($hash, 'pending');
        if (!$there) {
            $this->traces[$hash]['transactions'] = [$this->senders($hash)];
            $this->lost[$hash] = true;
        }
    }

    public function finish(string $hash): void
    {
        $this->chain[$hash]['finality'] = 'finalized';
        if (isset($this->undone[$hash])) {
            $this->chain[$hash]['description']['aborted'] = false;
            unset($this->undone[$hash]);
        }
        $this->traces[$hash]['transactions'] = [$this->senders($hash), $hash];
        $this->judge($hash, 'complete');
        unset($this->lost[$hash]);
    }

    /** What toncenter makes of the transfer's trace: `complete`, `pending`, or another word it may have; and whether it says it is incomplete. */
    public function judge(string $hash, string $state, bool $incomplete = false): void
    {
        $this->traces[$hash]['state'] = $state;
        $this->traces[$hash]['incomplete'] = $incomplete;
    }

    /** The sender's own transaction was made `$seconds` before the transfer came to the wallet: a crowded network. */
    public function delay(string $hash, int $seconds): void
    {
        $this->chain[$this->senders($hash)]['now'] = $this->chain[$hash]['now'] - $seconds;
    }

    /** The transfer is one of a payout to `$others` more people: as many transactions of some 4 KB beside it in its trace. */
    public function crowd(string $hash, int $others): void
    {
        $this->traces[$hash]['others'] = $others;
    }

    /** A transaction's message is of `$bytes`: anybody may write one of any size. */
    public function swell(string $hash, int $bytes): void
    {
        $this->chain[$hash]['in_msg']['init_state'] = ['body' => str_repeat('A', $bytes)];
    }

    /** A transaction is written as the shop does not know one. */
    public function garble(string $hash): void
    {
        unset($this->chain[$hash]['in_msg']['bounced']);
    }

    /** The lists pass a transaction over. */
    public function lose(string $hash, bool $lost = true): void
    {
        $this->lost = $lost ? $this->lost + [$hash => true] : array_diff_key($this->lost, [$hash => true]);
    }

    public function down(bool $down = true): void
    {
        $this->down = $down;
    }

    /** The index takes no block in any more, and answers with what it has: what is made after is not listed. */
    public function stall(bool $stalled = true): void
    {
        $this->stalled = $stalled ? now()->getTimestamp() : null;
    }

    /** @return list<array{method: string, path: string, query: array<string, string>, body: mixed, key: string}> The calls to `$path` whose query has `$named` */
    public function asked(string $path, string $named = ''): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => str_ends_with($call['path'], $path) && ($named === '' || isset($call['query'][$named]))));
    }

    /** Where an owner keeps USDT: a contract of its own. */
    public static function jettonWallet(string $owner): string
    {
        return '0:' . strtoupper(hash('sha256', 'USDT of ' . self::raw($owner)));
    }

    /**
     * A transaction of an account, after its last.
     *
     * @param array<string, mixed> $in
     * @param array<string, mixed> $done
     * @param list<array<string, mixed>> $out
     */
    private function put(string $account, array $in, array $done = [], array $out = [], ?int $at = null): string
    {
        $hash = hash('sha256', 'ton ' . count($this->chain));
        $before = array_filter($this->chain, static fn(array $row): bool => $row['account'] === $account);
        $last = end($before);
        $this->time += 3;
        $this->chain[$hash] = [
            'account' => $account, 'hash' => self::base64($hash), 'lt' => (string) $this->time, 'now' => $at ?? now()->getTimestamp(),
            'prev_trans_lt' => $last === false ? '0' : $last['lt'], 'orig_status' => 'active', 'end_status' => 'active',
            'description' => $done + ['type' => 'ord', 'aborted' => false, 'compute_ph' => ['skipped' => false, 'success' => true, 'exit_code' => 0], 'action' => ['success' => true]],
            'in_msg' => $in + ['destination' => $account, 'bounce' => true, 'bounced' => false, 'created_at' => (string) now()->getTimestamp()],
            'out_msgs' => $out, 'emulated' => false, 'finality' => 'finalized',
        ];

        return $hash;
    }

    /** The transfer's trace: the sender's own transaction, by a message they signed, then the shop's. */
    private function traced(string $hash): string
    {
        $sender = $this->put(self::raw(self::SENDER), ['source' => null, 'value' => null, 'bounced' => null, 'opcode' => null]);
        $this->traces[$hash] = ['transactions' => [$sender, $hash], 'message' => hash('sha256', "message {$hash}"), 'state' => 'complete', 'incomplete' => false, 'others' => 0];

        return $hash;
    }

    /**
     * What the index has taken in of the chain, each transaction with its trace.
     *
     * @return array<string, array<string, mixed>>
     */
    private function indexed(): array
    {
        $rows = array_filter($this->chain, fn(array $row): bool => $this->stalled === null || $row['now'] <= $this->stalled);
        foreach ($this->traces as $trace) {
            foreach ($trace['transactions'] as $hash) {
                if (isset($rows[$hash])) {
                    $rows[$hash]['trace_id'] = self::base64($trace['transactions'][0]);
                }
            }
        }

        return array_map(static fn(array $row): array => $row + ['trace_id' => $row['hash']], $rows);
    }

    /** @param array<array-key, mixed> $query */
    private function list(array $query): PromiseInterface
    {
        $rows = $this->indexed();
        if (isset($query['account'])) {
            $account = TonAddress::raw($query['account']);
            if ($account === null) {
                return self::answer(422, ['error' => 'failed to decode: schema: error converting value for index 0 of "account"']);
            }
            $rows = array_filter($rows, fn(array $row, string $hash): bool => $row['account'] === $account && !isset($this->lost[$hash]), ARRAY_FILTER_USE_BOTH);
        }
        $rows = array_filter($rows, static fn(array $row, string $hash): bool => (int) $row['lt'] >= (int) ($query['start_lt'] ?? 0) && (!isset($query['hash']) || $hash === $query['hash'])
            && $row['now'] >= (int) ($query['start_utime'] ?? 0) && $row['now'] <= (int) ($query['end_utime'] ?? PHP_INT_MAX), ARRAY_FILTER_USE_BOTH);
        uasort($rows, static fn(array $a, array $b): int => (int) $a['lt'] <=> (int) $b['lt']);

        return self::answer(200, ['transactions' => array_slice(array_values(($query['sort'] ?? 'desc') === 'asc' ? $rows : array_reverse($rows)), (int) ($query['offset'] ?? 0), (int) ($query['limit'] ?? 10)), 'address_book' => new \stdClass()]);
    }

    /** @param array<array-key, mixed> $query */
    private function trace(array $query): PromiseInterface
    {
        $found = array_filter($this->traces, static fn(array $trace): bool => in_array($query['tx_hash'] ?? '', $trace['transactions'], true) || $trace['message'] === ($query['msg_hash'] ?? ''));

        return self::answer(200, ['traces' => array_values(array_map(fn(array $trace): array => [
            'trace_id' => self::base64($trace['transactions'][0]),
            'trace_info' => ['trace_state' => $trace['state'], 'transactions' => count($trace['transactions']) + $trace['others']],
            'is_incomplete' => $trace['incomplete'],
            'transactions_order' => array_map(self::base64(...), $trace['transactions']),
            'transactions' => array_combine(array_map(self::base64(...), $trace['transactions']), array_map(fn(string $hash): array => $this->chain[$hash], $trace['transactions']))
                + ($trace['others'] === 0 ? [] : array_combine(
                    array_map(static fn(int $n): string => self::base64(hash('sha256', "another's {$n}")), range(1, $trace['others'])),
                    array_fill(0, $trace['others'], ['account' => self::raw(self::OTHER_WALLET), 'in_msg' => ['message_content' => ['body' => str_repeat('A', 4000)]]]),
                )),
        ], $found)), 'address_book' => new \stdClass()]);
    }

    /** USDT's master, asked where an owner keeps theirs. */
    private static function master(mixed $asked): PromiseInterface
    {
        $owner = is_array($asked) && $asked['address'] === TonNetwork::USDT && $asked['method'] === 'get_wallet_address' && $asked['stack'][0]['type'] === 'slice' ? TonCell::address($asked['stack'][0]['value']) : null;

        return $owner === null
            ? self::answer(500, ['error' => 'unsupported stack parameter type'])
            : self::answer(200, ['gas_used' => 3143, 'exit_code' => 0, 'stack' => [['type' => 'cell', 'value' => TonCell::ofAddress(self::jettonWallet($owner))]]]);
    }

    /** A jetton message as the standard writes it: its name, its number, the amount after the count of its bytes; then whom it is from, in a cell of its own here. */
    private static function jettonBody(string $units): string
    {
        $amount = BigInteger::of($units)->toBase(16);
        $amount = $units === '0' ? '' : (strlen($amount) % 2 === 0 ? $amount : "0{$amount}");
        $bits = substr(self::JETTONS_IN, 2) . '0000018f2ab34c5d' . dechex(intdiv(strlen($amount), 2)) . $amount;
        // A last half byte is ended by the cell's own mark.
        $whole = strlen($bits) % 2 === 0;
        $data = (string) hex2bin($whole ? $bits : "{$bits}8");
        $cells = "\x01" . chr(2 * strlen($data) - ($whole ? 0 : 1)) . $data . "\x01" . "\x00\x02\xAB";

        return base64_encode("\xB5\xEE\x9C\x72\x41\x01\x02\x01\x00" . chr(strlen($cells)) . "\x00" . $cells . 'crc!');
    }

    private static function raw(string $address): string
    {
        return (string) TonAddress::raw($address);
    }

    private static function base64(string $hash): string
    {
        assert(TonHash::hex($hash) === $hash);

        return base64_encode((string) hex2bin($hash));
    }

    /** @param array<string, mixed> $answer */
    private static function answer(int $status, array $answer): PromiseInterface
    {
        return new FulfilledPromise(new Response($status, ['Content-Type' => 'application/json'], json_encode($answer, JSON_THROW_ON_ERROR)));
    }
}
