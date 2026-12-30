<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Bsc;

use App\Modules\Payments\Drivers\Chain\Look;
use App\Modules\Payments\Drivers\Chain\LookState;
use App\Modules\Payments\Drivers\Chain\Network;
use App\Modules\Payments\Drivers\Chain\Reading;
use App\Modules\Payments\Drivers\Chain\ReadTime;
use App\Modules\Payments\Drivers\Chain\Start;
use App\Modules\Payments\Drivers\Chain\Transfer;
use App\Modules\Payments\Drivers\Chain\Units;
use App\Modules\Payments\Drivers\Chain\Wallet;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Rates\Enums\Currency;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * BNB Smart Chain (BEP20), read from its nodes over JSON-RPC, with no key: USDT alone, held to its contract, since anyone
 * may make a token of that name. A wallet's transfers are the contract's Transfer logs to it, up to the newest finalized
 * block, which is never undone. Few public nodes list logs (LISTING), and those of the last hour alone; one transaction is
 * read by its receipt, however old, from BNB Chain's own nodes (DECIDING). They are another operator than the one that
 * listed it, so no public node's list is believed alone; a transaction named by its hash alone, which nobody listed, rests
 * on the receipt of BNB Chain's. Each list of nodes is tried in its order until one answers, and a node whose clock is not
 * the shop's (head()) has not answered; one out of reach is not tried again by the same ask (BscNode).
 *
 * With a node of the owner's own, that one alone is asked as a payment is opened: a wrong address or a used-up plan is said
 * there and then, not hidden behind the public ones. The wallet is read by it first, and by them while it fails. It bears
 * a transfer out only when none of the first two of BNB Chain's answers, which is logged: it may be the one that listed it.
 *
 * The cursor is the number of the block the next read begins at: OVERLAP before the finalized one the last read came to,
 * for a node whose logs lag behind its blocks, or the first block a read cut short did not come to. A cursor older than
 * WINDOW is moved up to it, the time between told as a gap. So is one the chain has not come to yet, which a false word at
 * an opening leaves. Either leap is made only on the word of a node that says which chain it is of.
 *
 * A node may be wrong once, and what is kept of it stays. So the wallet is read far on only to a finalized block that one
 * of BNB Chain's nodes bears out (borneOut()), and no block or log is taken to be of a time the chain cannot have given it
 * (isTimely()). That a list has nothing in it is the word of the one node that gave it.
 *
 * Anybody may write a transfer of nothing, or of next to nothing, to any address, thousands in a block, for little money. So
 * a range whose logs are past what the shop reads is halved and asked again, down to one block; a block that is too much by
 * itself is passed over and told as a gap, for it would stop the reading of all that comes after it; and a read stops after
 * CALLS, or when its time is over, at the last whole block it came to. A log no node writes as the chain does is thrown,
 * not passed over: nobody but the token's contract can write one, and it is out of WINDOW within the hour.
 */
final class BscNetwork implements Network
{
    /** The public nodes that list logs without a key. */
    public const LISTING = ['https://bsc-rpc.publicnode.com', 'https://rpc-bnb.blockmachine.io'];

    /** BNB Chain's own, which list none and answer for any transaction. */
    public const DECIDING = ['https://bsc-dataseed.bnbchain.org', 'https://bsc-dataseed.nariox.org', 'https://bsc-dataseed.defibit.io', 'https://bsc-dataseed.ninicoin.io'];

    /** USDT's contract there, and its decimals: 18, where most networks' USDT has 6. */
    public const USDT = '0x55d398326f99059ff775485246999027b3197955';
    private const DECIMALS = 18;

    /** The log of a token's transfer: keccak256 of `Transfer(address,address,uint256)`. */
    private const TRANSFER = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    private const NOBODY = '0x0000000000000000000000000000000000000000';

    /** Blocks of one call, some half hour: less than every node used allows. */
    private const SPAN = 4_000;

    /** The newest blocks of a read, a minute and a half of them, which the next one reads again. */
    private const OVERLAP = 200;

    /**
     * Blocks before the finalized one a wallet watched from now on is read from, some ten minutes: were the node to name one
     * the chain has not come to, and the chain to pass it before the first read, what was made until then would be missed.
     */
    private const BEFORE = 1_300;

    /** Blocks back from the finalized one a wallet is read, some 70 minutes: the public nodes keep the logs of 10,000. */
    private const WINDOW = 9_500;

    /**
     * Calls one read of a wallet may make for its logs and for the times of those that carry none. A crowded block takes
     * some 25 of them to be read round (a span is halved 12 times), and a public node may take 60 a minute in all.
     */
    private const CALLS = 30;

    /** Seconds behind the shop's clock a node's finalized block may be: past it the node, or the chain, stands still. */
    private const STALE = 900;

    /** Seconds behind it with which a payment is still opened: a transfer made since that block would pay it. */
    private const LATE = 120;

    /** Seconds ahead of it: no more than OVERLAP reads again, were the node to name a block the chain has not come to. */
    private const AHEAD = 90;

    /**
     * What a block's time is held to by a later one's (isTimely()), wide of the chain's 0.45 seconds a block, which it has
     * changed before: so many blocks a second at the most, a second each and LEEWAY more at the least.
     */
    private const FASTEST = 10;
    private const LEEWAY = 60;

    /** How many of DECIDING are asked before a node of the owner's own: a host that reaches none waits for each. */
    private const DECIDING_BEFORE_OWN = 2;

    private readonly ?BscNode $own;

    /** @var array<string, BscNode> The public ones asked so far, by their address */
    private array $nodes = [];

    public function __construct(string $own, private readonly ClientInterface $http, private readonly LoggerInterface $logger)
    {
        $this->own = $own === '' ? null : new BscNode($http, $own, true);
    }

    public function key(): string
    {
        return 'bsc';
    }

    public function title(Currency $coin): string
    {
        return 'BNB Smart Chain (BEP20)';
    }

    public function decimals(Currency $coin): ?int
    {
        return $coin === Currency::USDT ? self::DECIMALS : null;
    }

    /** USDT's own contract and the zero address are refused too: money sent there is lost. */
    public function address(string $typed): ?string
    {
        $address = BscAddress::read(trim($typed));

        return in_array($address, [self::USDT, self::NOBODY], true) ? null : $address;
    }

    public function transaction(string $pasted): ?string
    {
        preg_match_all('/(?<![0-9a-f])[0-9a-f]{64}(?![0-9a-f])/i', $pasted, $found);
        $ids = array_unique(array_map(strtolower(...), $found[0]));

        return count($ids) === 1 ? '0x' . reset($ids) : null;
    }

    public function hasMemo(): bool
    {
        return false;
    }

    /** None: a wallet that does not know a token's link may take the token's contract for whom to pay, and that is lost. */
    public function link(Wallet $wallet, string $units, ?string $memo): ?string
    {
        return null;
    }

    public function account(Currency $coin, string $address): string
    {
        return $address;
    }

    /**
     * By a call of the very kind the wallet's reads make: a node that gives blocks and no logs is refused here. One whose
     * answer is past what the shop reads does list them; the reads ask it for less at a time.
     */
    public function start(Wallet $wallet): Start
    {
        return self::first($this->own === null ? $this->nodes(self::LISTING) : [$this->own], static function (BscNode $node) use ($wallet): Start {
            $head = self::head($node, self::LATE);
            try {
                self::logs($node, $wallet, max(0, $head['number'] - self::SPAN + 1), $head['number']);
            } catch (GatewayUnavailableException $e) {
                if (!$e->oversized) {
                    throw $e;
                }
            }

            return new Start($head['at'], (string) max(0, $head['number'] - self::BEFORE));
        });
    }

    public function read(Wallet $wallet, string $cursor, ReadTime $time): Reading
    {
        return self::first([...($this->own === null ? [] : [$this->own]), ...$this->nodes(self::LISTING)], fn(BscNode $node): Reading => $this->listed($node, $wallet, (int) $cursor, $time));
    }

    /** A node that knows no such transaction may lag: Unknown is the word of two, or of the only one that answered. */
    public function find(Wallet $wallet, string $id): Look
    {
        $unknown = null;
        $failed = [];
        foreach ($this->deciding() as $node) {
            try {
                $look = self::look($node, $wallet, $id);
            } catch (GatewayUnavailableException $e) {
                $failed[] = $e;
                continue;
            }
            if ($unknown !== null || $look->state !== LookState::Unknown) {
                return $look;
            }
            $unknown = $look;
        }
        if ($unknown !== null || $this->own === null) {
            return $unknown ?? throw self::unanswered($failed);
        }
        try {
            $look = self::look($this->own, $wallet, $id);
        } catch (GatewayUnavailableException $e) {
            throw self::unanswered([$e, ...$failed]);
        }
        if ($look->state === LookState::Final && $look->transfers !== []) {
            $this->logger->warning('None of BNB Chain\'s own nodes answered, so transaction {id} is taken as done on the word of the payment method\'s own BNB Smart Chain node alone: {why}', ['id' => $id, 'why' => self::unanswered($failed)->detail]);
        }

        return $look;
    }

    /**
     * The nodes at `$urls`, the same ones each time: a network is made anew for each ask of a payment.
     *
     * @param list<string> $urls
     * @return list<BscNode>
     */
    private function nodes(array $urls): array
    {
        return array_map(fn(string $url): BscNode => $this->nodes[$url] ??= new BscNode($this->http, $url), $urls);
    }

    /**
     * BNB Chain's own nodes, as many as one ask of a payment may wait for.
     *
     * @return list<BscNode>
     */
    private function deciding(): array
    {
        return $this->nodes($this->own === null ? self::DECIDING : array_slice(self::DECIDING, 0, self::DECIDING_BEFORE_OWN));
    }

    /**
     * What the first of the nodes to answer it whole answers.
     *
     * @template T
     * @param list<BscNode> $nodes
     * @param \Closure(BscNode): T $question
     * @return T
     * @throws GatewayUnavailableException
     */
    private static function first(array $nodes, \Closure $question): mixed
    {
        $failed = [];
        foreach ($nodes as $node) {
            try {
                return $question($node);
            } catch (GatewayUnavailableException $e) {
                $failed[] = $e;
            }
        }

        throw self::unanswered($failed);
    }

    /**
     * What each node asked failed with, in one. The client's own exceptions are left behind: they quote a node's address.
     * The refusal is the last one's: the owner's own node, asked before the public ones, is not why those did not answer
     * either, and a wallet neither can read is to rest (WalletReader).
     *
     * @param list<GatewayUnavailableException> $failed
     */
    private static function unanswered(array $failed): GatewayUnavailableException
    {
        return new GatewayUnavailableException(implode('; ', array_map(static fn(GatewayUnavailableException $e): string => $e->detail, $failed)), refusal: ($failed[count($failed) - 1] ?? null)?->refusal);
    }

    /**
     * The newest finalized block of a node that keeps up with the chain, `$most` seconds old at most. One dated ahead of the
     * shop's clock is a lie, or a clock that is wrong: believed, it would move the wallet's cursor past blocks still to come.
     *
     * @return array{number: int, hash: string, at: int}
     * @throws GatewayUnavailableException
     */
    private static function head(BscNode $node, int $most = self::STALE): array
    {
        $head = $node->block('finalized');
        $behind = now()->getTimestamp() - $head['at'];
        if ($behind > $most) {
            throw $node->unread('eth_getBlockByNumber', sprintf('its newest finalized block is %d minutes old: the node stands still, or this server\'s clock is ahead', intdiv($behind, 60)));
        }
        if ($behind < -self::AHEAD) {
            throw $node->unread('eth_getBlockByNumber', sprintf('its newest finalized block is dated %d seconds from now: the node\'s word is wrong, or this server\'s clock is behind', -$behind));
        }

        return $head;
    }

    /**
     * The finalized block the wallet may be read to by a node that names `$head`, and the number of the newest one known.
     * One of BNB Chain's nodes is asked for its own, and the older of the two is read to. One that is more than OVERLAP
     * behind may only lag, which would keep a payment waiting for as long: the next is asked too, and the furthest any of
     * them bears out is read to. A node they contradict is not read by. While none of them can be asked, the owner's own
     * node is believed alone, as it is about a transaction (find()).
     *
     * @param array{number: int, hash: string, at: int} $head
     * @return array{array{number: int, hash: string, at: int}, int}
     * @throws GatewayUnavailableException
     */
    private function borneOut(BscNode $node, array $head, ReadTime $time): array
    {
        $failed = [];
        $denied = false;
        $furthest = null;
        foreach ($this->deciding() as $other) {
            if ($time->isOver()) {
                $failed[] = self::notAsked($other, 'eth_getBlockByNumber');
                break;
            }
            try {
                $its = self::head($other);
            } catch (GatewayUnavailableException $e) {
                $failed[] = $e;
                continue;
            }
            [$older, $newer] = $its['number'] < $head['number'] ? [$its, $head] : [$head, $its];
            if (self::isTimely($older['number'], $older['at'], $newer)) {
                if ($furthest === null || $older['number'] > $furthest[0]['number']) {
                    $furthest = [$older, $newer['number']];
                }
                if ($furthest[0]['number'] >= $head['number'] - self::OVERLAP) {
                    break;
                }
                continue;
            }
            $denied = true;
            $failed[] = $node->unread('eth_getBlockByNumber', sprintf('its newest finalized block is %d, of %s UTC, and one of BNB Chain\'s own names %d, of %s', $head['number'], gmdate('H:i:s', $head['at']), $its['number'], gmdate('H:i:s', $its['at'])));
        }

        return $furthest ?? ($node === $this->own && !$denied ? [$head, $head['number']] : throw self::unanswered($failed));
    }

    /**
     * Whether a block may be of that time, by a newer one: no later than it, and as much earlier as blocks take.
     *
     * @param array{number: int, hash: string, at: int} $newer
     */
    private static function isTimely(int $block, int $at, array $newer): bool
    {
        $blocks = $newer['number'] - $block;
        $seconds = $newer['at'] - $at;

        return $seconds >= intdiv($blocks, self::FASTEST) && $seconds <= $blocks + self::LEEWAY;
    }

    /**
     * The time of a block no newer than `$head`, as the node dates the block itself.
     *
     * @param array{number: int, hash: string, at: int} $head
     * @throws GatewayUnavailableException none it can be of among them
     */
    private static function dated(BscNode $node, int $block, array $head): int
    {
        $at = $node->block($block)['at'];

        return self::isTimely($block, $at, $head) ? $at : throw $node->unread('eth_getBlockByNumber', sprintf('block %d is dated %s UTC, and block %d %s', $block, gmdate('Y-m-d H:i:s', $at), $head['number'], gmdate('Y-m-d H:i:s', $head['at'])));
    }

    private static function notAsked(BscNode $node, string $method): GatewayUnavailableException
    {
        return $node->unread($method, 'it was not asked, those before it having taken all the time a read has');
    }

    /**
     * The wallet read by one node, from the cursor to its finalized block, or as far as CALLS and `$time` take it — or a
     * failure, once the node has given some of it: that is kept, not asked of another node again.
     */
    private function listed(BscNode $node, Wallet $wallet, int $cursor, ReadTime $time): Reading
    {
        if ($time->isOver()) {
            throw self::notAsked($node, 'eth_getLogs');
        }
        $head = self::head($node);
        $newest = $head['number'];
        // So near the cursor the next read begins no further on than the last one came, whatever the node says: its word will do.
        if ($newest < $cursor || $newest >= $cursor + 2 * self::OVERLAP) {
            [$head, $newest] = $this->borneOut($node, $head, $time);
        }
        $oldest = max(0, $newest - self::WINDOW + 1);
        $gap = null;
        if ($cursor < $oldest || $cursor > $newest) {
            $node->prove();
            $gap = self::dated($node, $oldest, $head);
            $cursor = $oldest;
        }
        // The first block not read yet, and the ranges from it on, the oldest last.
        $next = $cursor;
        $transfers = $ranges = [];
        for ($from = $next; $from <= $head['number']; $from += self::SPAN) {
            array_unshift($ranges, [$from, min($from + self::SPAN - 1, $head['number'])]);
        }
        $left = self::CALLS;
        try {
            while ($ranges !== [] && $left > 0 && !$time->isOver()) {
                [$from, $to] = array_pop($ranges);
                $left--;
                try {
                    $blocks = self::blocks($node, $wallet, $from, $to, $head);
                } catch (GatewayUnavailableException $e) {
                    if (!$e->oversized) {
                        throw $e;
                    }
                    if ($from < $to) {
                        $half = intdiv($from + $to, 2);
                        array_push($ranges, [$half + 1, $to], [$from, $half]);
                        continue;
                    }
                    if ($left-- <= 0) {
                        break;
                    }
                    $blocks = [];
                    $gap = self::dated($node, $from, $head) + 1;
                    $this->logger->warning('Block {block} of BNB Smart Chain holds more transfers to the wallet {wallet} than the shop reads at once — anybody may write worthless ones to it — and was passed over: a payment made in it is found by its transaction\'s id alone', ['block' => $from, 'wallet' => $wallet->address]);
                }
                foreach ($blocks as $block => ['at' => $at, 'moved' => $moved]) {
                    $next = $block;
                    if ($at === null && ($left-- <= 0 || $time->isOver())) {
                        break 2;
                    }
                    $at ??= self::dated($node, $block, $head);
                    array_push($transfers, ...array_map(static fn(array $one): Transfer => new Transfer($one[0], $one[1], $at), $moved));
                }
                $next = $to + 1;
            }
        } catch (GatewayUnavailableException $e) {
            // The next read begins with it, and goes on to the next node then.
            if ($next === $cursor) {
                throw $e;
            }
        }

        $whole = $next > $head['number'];
        $begin = $whole ? max(0, $head['number'] + 1 - self::OVERLAP) : $next;

        // A node behind the one read last has not said what came since: not the list's end yet.
        return new Reading($transfers, (string) max($cursor, $begin), $whole && $begin >= $cursor ? $head['at'] : null, $gap);
    }

    /**
     * What the logs of blocks `$from` to `$to` moved to the wallet, by the block, the oldest first: each transfer's
     * transaction and base units, in the logs' order, and the block's time — null from a node that does not date its logs,
     * or dates them as no block before `$head` can be.
     *
     * @param array{number: int, hash: string, at: int} $head
     * @return array<int, array{at: int|null, moved: list<array{string, string}>}>
     * @throws GatewayUnavailableException
     */
    private static function blocks(BscNode $node, Wallet $wallet, int $from, int $to, array $head): array
    {
        $blocks = [];
        foreach (self::logs($node, $wallet, $from, $to) as $log) {
            $units = self::moved($node, 'eth_getLogs', $wallet, $log);
            if ($units === null) {
                continue;
            }
            $id = is_string($log['transactionHash'] ?? null) ? strtolower($log['transactionHash']) : '';
            $block = BscNode::number($log['blockNumber'] ?? null);
            if (preg_match('/\A0x[0-9a-f]{64}\z/', $id) !== 1 || $block === null || $block < $from || $block > $to) {
                throw $node->unread('eth_getLogs', 'a transfer without its transaction, or of a block not asked for');
            }
            $at = BscNode::number($log['blockTimestamp'] ?? null);
            $blocks[$block] ??= ['at' => $at !== null && self::isTimely($block, $at, $head) ? $at : null, 'moved' => []];
            $blocks[$block]['moved'][] = [$id, $units];
        }
        ksort($blocks);

        return $blocks;
    }

    /**
     * The Transfer logs of USDT to the wallet, of blocks `$from` to `$to`.
     *
     * @return list<array<array-key, mixed>>
     * @throws GatewayUnavailableException
     */
    private static function logs(BscNode $node, Wallet $wallet, int $from, int $to): array
    {
        return self::rows($node, 'eth_getLogs', $node->ask('eth_getLogs', [[
            'address' => self::USDT,
            'fromBlock' => BscNode::hex($from),
            'toBlock' => BscNode::hex($to),
            'topics' => [self::TRANSFER, null, self::topic($wallet)],
        ]]));
    }

    /**
     * Logs as a node answers them, each once: a node that has one twice would make two transfers of it. A log is told by its
     * transaction and its place.
     *
     * @return list<array<array-key, mixed>>
     * @throws GatewayUnavailableException
     */
    private static function rows(BscNode $node, string $method, mixed $logs): array
    {
        if (!is_array($logs) || !array_is_list($logs)) {
            throw $node->unread($method, 'no list of logs');
        }
        $rows = [];
        foreach ($logs as $i => $log) {
            if (!is_array($log)) {
                throw $node->unread($method, 'a log that is none');
            }
            [$id, $place] = [$log['transactionHash'] ?? null, $log['logIndex'] ?? null];
            $rows[is_string($id) && is_string($place) ? strtolower("{$id} {$place}") : $i] ??= $log;
        }

        return array_values($rows);
    }

    /**
     * The base units a log moved to the wallet; null for one that is not the real USDT's transfer to it from another, and
     * for a transfer of nothing, which anybody may write to any address.
     *
     * @param array<array-key, mixed> $log
     * @throws GatewayUnavailableException
     */
    private static function moved(BscNode $node, string $method, Wallet $wallet, array $log): ?string
    {
        $topics = $log['topics'] ?? null;
        $address = $log['address'] ?? null;
        if (!is_string($address) || strtolower($address) !== self::USDT || !is_array($topics) || count($topics) !== 3
            || !is_string($topics[0] ?? null) || strtolower($topics[0]) !== self::TRANSFER
            || !is_string($topics[2] ?? null) || strtolower($topics[2]) !== self::topic($wallet)
            || ($log['removed'] ?? false) !== false) {
            return null;
        }
        $data = $log['data'] ?? null;
        $units = is_string($data) && preg_match('/\A0x([0-9a-f]{64})\z/i', $data, $word) === 1 ? Units::ofHex($word[1]) : null;
        if ($units === null || !is_string($topics[1] ?? null)) {
            throw $node->unread($method, 'a transfer ' . ($units === null ? 'without its amount' : 'without its sender'));
        }

        return $units === '0' || strtolower($topics[1]) === self::topic($wallet) ? null : $units;
    }

    /** The wallet's address as a log's topic: 32 bytes. */
    private static function topic(Wallet $wallet): string
    {
        return '0x' . str_pad(substr($wallet->address, 2), 64, '0', STR_PAD_LEFT);
    }

    /**
     * What a transaction moved to the wallet, by one node. The finalized block is asked for first: a receipt read after it,
     * of a block no newer, is of the chain that stays.
     *
     * @throws GatewayUnavailableException
     */
    private static function look(BscNode $node, Wallet $wallet, string $id): Look
    {
        $head = self::head($node);
        $method = 'eth_getTransactionReceipt';
        $receipt = $node->ask($method, [$id]);
        if ($receipt === null) {
            return new Look(LookState::Unknown);
        }
        $named = is_array($receipt) ? $receipt['transactionHash'] ?? null : null;
        $number = is_array($receipt) ? BscNode::number($receipt['blockNumber'] ?? null) : null;
        $hash = is_array($receipt) ? $receipt['blockHash'] ?? null : null;
        if (!is_array($receipt) || !is_string($named) || strtolower($named) !== $id || $number === null || !is_string($hash)) {
            throw $node->unread($method, "no receipt of transaction {$id} with its block");
        }
        $status = BscNode::number($receipt['status'] ?? null);
        if ($status === 0) {
            return new Look(LookState::Failed);
        }
        if ($status !== 1) {
            throw $node->unread($method, "no word of whether transaction {$id} was done");
        }
        $state = $number <= $head['number'] ? LookState::Final : LookState::Pending;
        $moved = array_values(array_filter(array_map(static fn(array $log): ?string => self::moved($node, $method, $wallet, $log), self::rows($node, $method, $receipt['logs'] ?? null))));
        if ($moved === []) {
            return new Look($state);
        }
        $block = $node->block($number);
        if ($block['hash'] !== strtolower($hash)) {
            throw $node->unread($method, "transaction {$id} is of another block {$number} than the chain's");
        }
        if ($state === LookState::Final && $block['at'] > $head['at']) {
            throw $node->unread($method, "transaction {$id} is of a block dated after the newest finalized one");
        }

        return new Look($state, array_map(static fn(string $units): Transfer => new Transfer($id, $units, $block['at']), $moved));
    }
}
