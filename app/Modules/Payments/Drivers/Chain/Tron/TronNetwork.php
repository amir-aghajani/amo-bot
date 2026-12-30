<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Tron;

use App\Core\Support\Sleeper;
use App\Modules\Payments\Drivers\Chain\KeylessPace;
use App\Modules\Payments\Drivers\Chain\Look;
use App\Modules\Payments\Drivers\Chain\LookState;
use App\Modules\Payments\Drivers\Chain\Network;
use App\Modules\Payments\Drivers\Chain\Reading;
use App\Modules\Payments\Drivers\Chain\ReadTime;
use App\Modules\Payments\Drivers\Chain\Start;
use App\Modules\Payments\Drivers\Chain\Transfer;
use App\Modules\Payments\Drivers\Chain\Units;
use App\Modules\Payments\Drivers\Chain\Wallet;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Enums\GatewayRefusal;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Rates\Enums\Currency;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * TRON, read through TronGrid: USDT (TRC20) and the network's own coin, TRX. What came to a wallet is listed by its
 * indexed API (v1), solidified blocks alone (`only_confirmed`: a block some minute old, never undone) — a row does not
 * say so itself —: USDT in one list, held to its contract, since anyone may make a token of that name; TRX in two, since
 * TRX sent from inside a contract, as some exchanges send it, is in a list of its own. One transaction is read from the
 * node's solidified state (`/walletsolidity`), by what it did — USDT's Transfer log, a plain TRX transfer, TRX moved
 * inside a contract — and only once it succeeded: a failed one still names whom it was to pay. One there not yet and in
 * the node's head (`/wallet`) is pending.
 *
 * The cursor is the block time, in milliseconds, each list is asked from (TRX's two, a comma between). A list read to
 * its end is asked again from OVERLAP before its newest row, for rows the index takes in late; one cut short, from its
 * last row. What strangers send may make a list that cannot be read on: more rows in one block than a read takes, one row
 * larger than the shop reads, or one it does not understand. Then its block alone is stepped over, and the reading says so
 * (Reading::$gapUntil), since it may be the money somebody sent; many rows not understood in one list are said in the log
 * as an error (Reading::ODD_MANY). A row of another kind — a token's, a failed one — is passed over.
 *
 * An index that stands still goes on answering, with an old list, so each read asks first how far it has come (clock()):
 * a list read to its end is whole up to then, and no further.
 *
 * The key is optional: without one TronGrid takes about one USDT list a second from a server (200 of the 300 credits it
 * gives; what its other answers cost is not known), so an ask then makes few calls (PAGES_KEYLESS, LOOKS_KEYLESS).
 */
final class TronNetwork implements Network
{
    use KeylessPace;

    public const API = 'https://api.trongrid.io';

    /** USDT's contract (Tether's own page names it), as the lists write it and as the logs do. */
    public const USDT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
    private const USDT_HEX = 'a614f803b6fd780986a42c78ec9c7f77e6ded13c';

    /** The log of a token's transfer: keccak256 of `Transfer(address,address,uint256)`. */
    private const TRANSFER = 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    /** USDT there and TRX both count in millionths. */
    private const DECIMALS = 6;

    /** Each coin's lists, by their path under the account, and the rows of a page: TRX's are whole transactions, larger. */
    private const TOKENS = 'transactions/trc20';
    private const PLAIN = 'transactions';
    private const INNER = 'internal-transactions';
    private const ROWS = [self::TOKENS => 200, self::PLAIN => 100, self::INNER => 200];

    /**
     * Calls one read makes for a list, and the most while they have not come past the block it began at: the cursor is a
     * block's time, so a read that ends within that block would begin there again for ever.
     */
    private const PAGES = [5, 25];
    private const PAGES_KEYLESS = [2, 8];

    /** Calls about single transactions one ask makes without a key: a payer may name several. The next ask goes on. */
    private const LOOKS_KEYLESS = 6;

    /**
     * The least calls worth looking for the block of a row too large to read with (tooLarge()): as many as a read without a
     * key has left once the longest pages were shortened to one row, or it would never look.
     */
    private const NARROWING = 4;

    /** Milliseconds between two blocks. */
    private const BLOCK = 3_000;

    /** Milliseconds read again before a list's newest row. */
    private const OVERLAP = 600_000;

    /**
     * Milliseconds behind TronGrid's clock its index may be for a payment to be opened: a confirmed block is a minute old.
     * Past it the index stands still. A payment's opening is dated by that clock, never by the index.
     */
    private const STALE = 900_000;

    /** A contract's inner transfer of TRX, by its note: «call», as the lists write it and, in hex, as the node does. */
    private const CALL = 'call';
    private const CALL_HEX = '63616c6c';

    /** Calls about single transactions made so far, without a key. */
    private int $looks = 0;

    public function __construct(
        private readonly string $key,
        private readonly ClientInterface $http,
        private readonly Sleeper $sleeper,
        private readonly LoggerInterface $logger,
    ) {}

    public function key(): string
    {
        return 'tron';
    }

    public function title(Currency $coin): string
    {
        return $coin === Currency::USDT ? 'TRON (TRC20)' : 'TRON';
    }

    public function decimals(Currency $coin): ?int
    {
        return in_array($coin, [Currency::USDT, Currency::TRX], true) ? self::DECIMALS : null;
    }

    /** USDT's own contract is refused too: an address copied from a token's page, and money sent there is lost. */
    public function address(string $typed): ?string
    {
        $typed = trim($typed);

        return TronAddress::hex($typed) === null || $typed === self::USDT ? null : $typed;
    }

    public function transaction(string $pasted): ?string
    {
        preg_match_all('/(?<![0-9a-f])[0-9a-f]{64}(?![0-9a-f])/i', $pasted, $found);
        $ids = array_unique(array_map(strtolower(...), $found[0]));

        return count($ids) === 1 ? reset($ids) : null;
    }

    public function hasMemo(): bool
    {
        return false;
    }

    public function link(Wallet $wallet, string $units, ?string $memo): ?string
    {
        return null;
    }

    public function account(Currency $coin, string $address): string
    {
        return $address;
    }

    /**
     * TronGrid's clock (clock()), then one row of the list the wallet's reads ask, for whether it may be asked at all. That
     * list says nothing of the time: it is empty at nearly every opening, and may name none then.
     */
    public function start(Wallet $wallet): Start
    {
        [$now, $reached] = $this->clock();
        if ($now - $reached > self::STALE) {
            throw new GatewayUnavailableException(sprintf('TronGrid\'s newest confirmed USDT transfer is %d minutes old: its index stands still, so a payment made now would not be found', intdiv($now - $reached, 60_000)));
        }
        $lists = self::lists($wallet->coin);
        $this->page($wallet, $lists[0], $now, 1);

        return new Start(intdiv($now, 1000), implode(',', array_fill(0, count($lists), (string) ($now - self::OVERLAP))));
    }

    /**
     * The clock before the lists: what the index had by then is in them, and nothing later is promised. One of TRX's lists
     * that cannot be read takes nothing of the other's away: that is kept, and the failure told with it (Reading::$failed).
     */
    public function read(Wallet $wallet, string $cursor, ReadTime $time): Reading
    {
        [$now, $reached] = $this->clock();
        $from = explode(',', $cursor);
        $transfers = $next = [];
        $complete = true;
        $further = false;
        $gap = $failed = null;
        foreach (self::lists($wallet->coin) as $i => $list) {
            [$found, $next[$i], $whole, $over, $why] = $this->list($wallet, $list, (int) $from[$i], $now, $time);
            $transfers = [...$transfers, ...$found];
            $complete = $complete && $whole;
            $further = $further || $next[$i] > (int) $from[$i];
            $gap = $over === null ? $gap : max((int) $gap, intdiv($over, 1000) + 1);
            $failed ??= $why;
        }
        if ($failed !== null && $transfers === [] && !$further) {
            throw $failed;
        }

        return new Reading($transfers, implode(',', $next), $complete ? intdiv(min($reached, $now), 1000) : null, $gap, $failed);
    }

    public function find(Wallet $wallet, string $id): Look
    {
        foreach (['walletsolidity' => LookState::Final, 'wallet' => LookState::Pending] as $node => $state) {
            $done = $this->ask($node, 'gettransactioninfobyid', 'id', $id);
            if ($done !== null) {
                return $this->look($wallet, $node, $id, $done, $state);
            }
        }

        return new Look(LookState::Unknown);
    }

    /** @return non-empty-list<string> */
    private static function lists(Currency $coin): array
    {
        return $coin === Currency::USDT ? [self::TOKENS] : [self::PLAIN, self::INNER];
    }

    /**
     * TronGrid's clock and how far its index of confirmed blocks has come, both in milliseconds: the time of the newest
     * event of USDT's own contract, which has one in nearly every block. That index is the one the tokens' list is made
     * of; that TRX's two lists keep pace with it is assumed — TronGrid documents no sign of their own —, so a stall of
     * theirs alone is not seen, and a payment made during it may be closed as unpaid until they go on (arrived() finds it).
     *
     * @return array{int, int}
     * @throws GatewayUnavailableException
     */
    private function clock(): array
    {
        $this->pace();
        [$status, $answer] = GatewayHttp::call($this->http, 'TronGrid', 'GET', self::API . '/v1/contracts/' . self::USDT . '/events', ['query' => [
            'only_confirmed' => 'true',
            'order_by' => 'block_timestamp,desc',
            'limit' => 1,
        ]] + self::WAITS, $this->headers());
        if ($status !== 200 || ($answer['success'] ?? null) !== true) {
            throw self::refused('did not say how far its index has come', $status, $answer);
        }
        $now = $answer['meta']['at'] ?? null;
        $reached = $answer['data'][0]['block_timestamp'] ?? null;
        if (!is_int($now) || !is_int($reached)) {
            throw self::unread('how far its index has come', is_int($now) ? 'no event of USDT\'s contract, or one without its time' : 'no time of its own (meta.at)');
        }

        return [$now, $reached];
    }

    /**
     * One list from `$start` on, PAGES at most and while there is `$time`: its transfers, where the next read of it begins,
     * whether it was read to its end, the time of the last block stepped over, if one was, and what it could not be read
     * for. Rows too large to be read together are asked for in shorter pages; a row the shop does not understand has its
     * block stepped over. A failure past the block it began at only cuts it there: the next read begins with it, and tells
     * it. `$now`: TronGrid's clock. Times are in milliseconds.
     *
     * @return array{list<Transfer>, int, bool, int|null, GatewayUnavailableException|null}
     */
    private function list(Wallet $wallet, string $list, int $start, int $now, ReadTime $time): array
    {
        [$pages, $most] = $this->key === '' ? self::PAGES_KEYLESS : self::PAGES;
        $found = [];
        $from = $newest = $start;
        $rows = self::ROWS[$list];
        $answer = $fingerprint = $odd = $why = $failed = null;
        $strangers = 0;
        try {
            for ($calls = 1; $calls <= $most && ($calls <= $pages || $newest === $start) && ($calls === 1 || !$time->isOver()); $calls++) {
                $answer = $this->page($wallet, $list, $from, $rows, $fingerprint);
                if ($answer === null && $rows > 1 && !$time->isOver()) {
                    // A fingerprint holds for its own `limit` alone: a new walk, from the last block read, whose rows come again.
                    $found = array_values(array_filter($found, static fn(array $one): bool => $one[0] < $newest));
                    [$from, $fingerprint, $rows] = [$newest, null, max(1, intdiv($rows, 10))];
                    continue;
                }
                if ($answer === null) {
                    // The next read begins with this row, and looks for it with all its calls.
                    if ($newest > $start || ($most - $calls < self::NARROWING && !$time->isOver())) {
                        break;
                    }

                    return $this->past($wallet, $list, $this->tooLarge($wallet, $list, $start, $now, $most - $calls, $time), $found, 'a transaction in it is more than the shop reads of an answer');
                }
                if ($answer['at'] === null) {
                    throw self::unread($list, 'no time of its own (meta.at)');
                }
                foreach ($answer['rows'] as $row) {
                    $at = is_array($row) ? $row['block_timestamp'] ?? null : null;
                    if (!is_int($at)) {
                        throw self::unread($list, 'a row without its time');
                    }
                    $newest = max($newest, $at);
                    try {
                        $transfer = match ($list) {
                            self::TOKENS => self::token($wallet, $row, $at),
                            self::PLAIN => self::plain($wallet, $row, $at),
                            default => self::inner($wallet, $row, $at),
                        };
                    } catch (GatewayUnavailableException $e) {
                        [$odd, $why] = [max((int) $odd, $at), $e->detail];
                        $strangers++;
                        continue;
                    }
                    if ($transfer !== null) {
                        $found[] = [$at, $transfer];
                    }
                }
                $fingerprint = $answer['fingerprint'];
                if ($fingerprint === null) {
                    break;
                }
            }
        } catch (GatewayUnavailableException $e) {
            $failed = $e;
        }
        if ($odd !== null) {
            $this->missed($wallet, $list, $odd, (string) $why);
        }
        if ($strangers >= Reading::ODD_MANY) {
            $this->logger->error('TRON: {count} rows of the {list} of {address} in one read are not written as the shop knows them: TronGrid\'s answers may have changed, and a newer version of the shop may be needed to read them: {why}', ['count' => $strangers, 'list' => $list, 'address' => $wallet->address, 'why' => $why]);
        }

        return match (true) {
            $failed !== null => [array_column($found, 1), $newest, false, $odd, $newest > $start ? null : $failed],
            // Past the row not understood too: read again, it would be told of again at every read.
            $answer !== null && $fingerprint === null => [array_column($found, 1), max($start, $newest - self::OVERLAP, (int) $odd + 1), true, $odd, null],
            $newest > $start => [array_column($found, 1), $newest, false, $odd, null],
            default => $this->past($wallet, $list, $start, $found, 'it holds more of them than one read takes'),
        };
    }

    /**
     * The block of the row after those of `$after`'s, which is too large to be read alone, found with `$calls` calls at
     * most and while there is `$time`: a list cut before that block is empty, one cut after it is too large still. With too
     * few calls, a time past it.
     *
     * @throws GatewayUnavailableException
     */
    private function tooLarge(Wallet $wallet, string $list, int $after, int $now, int $calls, ReadTime $time): int
    {
        $low = $after + 1;
        if (!$time->isOver() && $this->page($wallet, $list, $low, 1) !== null) {
            return $after;
        }
        $high = max($low, $now);
        while (--$calls > 0 && $high - $low >= self::BLOCK && !$time->isOver()) {
            $middle = $low + intdiv($high - $low, 2);
            if ($this->page($wallet, $list, $low, 1, until: $middle) === null) {
                $high = $middle;
            } else {
                $low = $middle + 1;
            }
        }

        return $high;
    }

    /**
     * What list() answers when it cannot be read on through the block of `$block`: the next read begins just past it, and
     * what may be missing is said — to the payments (Reading::$gapUntil), and in the log (missed()).
     *
     * @param list<array{int, Transfer}> $found
     * @return array{list<Transfer>, int, false, int, null}
     */
    private function past(Wallet $wallet, string $list, int $block, array $found, string $why): array
    {
        $this->missed($wallet, $list, $block, $why);

        return [array_column($found, 1), $block + 1, false, $block, null];
    }

    private function missed(Wallet $wallet, string $list, int $block, string $why): void
    {
        $this->logger->warning('TRON: the {list} of {address} could not be read whole at {time} UTC and are read on after it: {why}. A payment opened before is settled by its transfer\'s hash, given on the payment, if the shop did not find it', [
            'list' => $list,
            'address' => $wallet->address,
            'time' => gmdate('Y-m-d H:i:s', intdiv($block, 1000)),
            'why' => $why,
        ]);
    }

    /**
     * One page of a list, to `$until` at most: its rows, where the next begins (null: none) and TronGrid's clock, in
     * milliseconds, if it named it; null when the page is larger than the shop reads of an answer. The next page's address
     * is made here, never followed from the answer: it would choose where the key is sent.
     *
     * @return array{rows: list<mixed>, fingerprint: string|null, at: int|null}|null
     * @throws GatewayUnavailableException
     */
    private function page(Wallet $wallet, string $list, int $from, int $rows, ?string $fingerprint = null, ?int $until = null): ?array
    {
        $this->pace();
        try {
            [$status, $answer] = GatewayHttp::call($this->http, 'TronGrid', 'GET', self::API . "/v1/accounts/{$wallet->account}/{$list}", ['query' => [
                'only_to' => 'true',
                'only_confirmed' => 'true',
                'order_by' => 'block_timestamp,asc',
                'limit' => $rows,
                'min_timestamp' => $from,
            ] + ($until === null ? [] : ['max_timestamp' => $until])
              + ($list === self::TOKENS ? ['contract_address' => self::USDT] : [])
              + ($fingerprint === null ? [] : ['fingerprint' => $fingerprint])] + self::WAITS, $this->headers());
        } catch (GatewayUnavailableException $e) {
            return $e->oversized ? null : throw $e;
        }
        $data = $answer['data'] ?? null;
        if ($status !== 200 || ($answer['success'] ?? null) !== true || !is_array($data) || !array_is_list($data)) {
            throw self::refused("did not list the wallet's {$list}", $status, $answer);
        }
        $next = $answer['meta']['fingerprint'] ?? null;
        $at = $answer['meta']['at'] ?? null;

        return ['rows' => $data, 'fingerprint' => is_string($next) && $next !== '' ? $next : null, 'at' => is_int($at) ? $at : null];
    }

    /**
     * A USDT transfer of the tokens' list; null for an approval, another token's, one to another address, and one the
     * wallet sent itself.
     *
     * @param array<array-key, mixed> $row
     */
    private static function token(Wallet $wallet, array $row, int $at): ?Transfer
    {
        $type = $row['type'] ?? null;
        if ($type === 'Approval') {
            return null;
        }
        $token = $row['token_info']['address'] ?? null;
        [$from, $to] = [$row['from'] ?? null, $row['to'] ?? null];
        foreach ([$token, $from, $to] as $address) {
            if ($type !== 'Transfer' || !is_string($address) || TronAddress::hex($address) === null) {
                throw self::unread(self::TOKENS, 'a row that is no transfer or approval, or without its token, sender or receiver');
            }
        }

        return $token !== self::USDT || $to !== $wallet->address || $from === $to ? null : self::transfer($row['transaction_id'] ?? null, $row['value'] ?? null, $at, self::TOKENS);
    }

    /**
     * A plain TRX transfer, as the transactions' list and the node write it; null for a failed one, one to another address,
     * one the wallet sent itself, and every other kind of transaction — a TRC10 token's names an amount and an address
     * alike.
     *
     * @param array<array-key, mixed> $row
     */
    private static function plain(Wallet $wallet, array $row, int $at): ?Transfer
    {
        $contract = $row['raw_data']['contract'][0] ?? null;
        $type = $contract['type'] ?? null;
        if (!is_string($type)) {
            throw self::unread(self::PLAIN, 'a transaction without its kind');
        }
        if ($type !== 'TransferContract') {
            return null;
        }
        $value = $contract['parameter']['value'] ?? null;
        $done = $row['ret'][0]['contractRet'] ?? null;
        $from = self::address41($value['owner_address'] ?? null);
        $to = self::address41($value['to_address'] ?? null);
        if (!is_string($done) || $from === null || $to === null) {
            throw self::unread(self::PLAIN, 'a transfer without its outcome, sender or receiver');
        }

        return $done !== 'SUCCESS' || $to !== TronAddress::hex($wallet->address) || $from === $to ? null : self::transfer($row['txID'] ?? null, $value['amount'] ?? null, $at, self::PLAIN);
    }

    /**
     * TRX a contract sent, of the inner transactions' list; null for any other: undone, a token's, to another address, from
     * the wallet itself.
     *
     * @param array<array-key, mixed> $row
     */
    private static function inner(Wallet $wallet, array $row, int $at): ?Transfer
    {
        $note = $row['data']['note'] ?? null;
        if (!is_string($note)) {
            throw self::unread(self::INNER, 'a row without its note');
        }
        if ($note !== self::CALL) {
            return null;
        }
        $undone = $row['data']['rejected'] ?? null;
        $sums = $row['data']['call_value'] ?? null;
        $from = self::address41($row['from_address'] ?? null);
        $to = self::address41($row['to_address'] ?? null);
        if (!is_bool($undone) || !is_array($sums) || $from === null || $to === null) {
            throw self::unread(self::INNER, 'a call without its outcome, amounts, sender or receiver');
        }

        // TRX is the sum named `_`; the others are tokens'.
        return $undone || !array_key_exists('_', $sums) || $to !== TronAddress::hex($wallet->address) || $from === $to ? null : self::transfer($row['tx_id'] ?? null, $sums['_'], $at, self::INNER);
    }

    /** A transfer a source names; null for one of nothing, which anybody may write to any address. */
    private static function transfer(mixed $id, mixed $value, int $at, string $source): ?Transfer
    {
        $id = self::digits($id, 64);
        $units = Units::read($value);
        if ($id === null || $units === null) {
            throw self::unread($source, 'a transfer without its id or amount');
        }

        return $units === '0' ? null : new Transfer($id, $units, intdiv($at, 1000));
    }

    /** `$count` hex digits as an answer writes them, in small letters; null for anything else. */
    private static function digits(mixed $value, int $count): ?string
    {
        return is_string($value) && strlen($value) === $count && ctype_xdigit($value) ? strtolower($value) : null;
    }

    /** An address in hex as TronAddress::hex() writes one; null for anything else. */
    private static function address41(mixed $value): ?string
    {
        $hex = self::digits($value, 42);

        return $hex !== null && str_starts_with($hex, '41') ? $hex : null;
    }

    /**
     * What a transaction in a block moved to the wallet, by its outcome (`$done`, the node's transaction info).
     *
     * @param array<string, mixed> $done
     * @throws GatewayUnavailableException
     */
    private function look(Wallet $wallet, string $node, string $id, array $done, LookState $state): Look
    {
        $receipt = $done['receipt'] ?? null;
        $at = $done['blockTimeStamp'] ?? null;
        if (!is_array($receipt) || !is_int($at)) {
            throw self::unread("transaction {$id}", 'no receipt or time');
        }
        // A plain transfer runs no contract, so its receipt has no result — and it leaves no log.
        $result = $receipt['result'] ?? null;
        if (($result !== null && !is_string($result)) || ($result === null && ($done['log'] ?? []) !== [])) {
            throw self::unread("transaction {$id}", 'no word of whether it was done');
        }
        if (($result !== null && $result !== 'SUCCESS') || ($done['result'] ?? null) === 'FAILED') {
            return new Look(LookState::Failed);
        }
        if ($wallet->coin === Currency::USDT) {
            return new Look($state, self::logged($wallet, $id, $done['log'] ?? [], $at));
        }
        if ($result !== null) {
            return new Look($state, self::moved($wallet, $id, $done['internal_transactions'] ?? [], $at));
        }
        $made = $this->ask($node, 'gettransactionbyid', 'txID', $id) ?? throw self::unread("transaction {$id}", 'its outcome alone');
        if (!is_string($made['ret'][0]['contractRet'] ?? null)) {
            throw self::unread("transaction {$id}", 'no word of whether it was done');
        }
        if ($made['ret'][0]['contractRet'] !== 'SUCCESS') {
            return new Look(LookState::Failed);
        }
        $transfer = self::plain($wallet, $made, $at);

        return new Look($state, $transfer === null ? [] : [$transfer]);
    }

    /**
     * The USDT a transaction's logs say came to the wallet: the real contract's Transfer, to it from another. An approval's
     * log names an amount and an address alike, and anybody may write one for any amount.
     *
     * @return list<Transfer>
     */
    private static function logged(Wallet $wallet, string $id, mixed $logs, int $at): array
    {
        $wanted = substr((string) TronAddress::hex($wallet->address), 2);
        $transfers = [];
        foreach (is_array($logs) ? $logs : throw self::unread("transaction {$id}", 'logs that are no list') as $log) {
            $contract = self::digits($log['address'] ?? null, 40);
            $topics = $log['topics'] ?? [];
            if ($contract === null || !is_array($topics)) {
                throw self::unread("transaction {$id}", 'a log without its contract or topics');
            }
            if ($contract !== self::USDT_HEX) {
                continue;
            }
            $kind = self::digits($topics[0] ?? null, 64) ?? throw self::unread("transaction {$id}", 'a log of USDT without its kind');
            if ($kind !== self::TRANSFER) {
                continue;
            }
            $from = self::digits($topics[1] ?? null, 64);
            $to = self::digits($topics[2] ?? null, 64);
            if ($from === null || $to === null || count($topics) !== 3) {
                throw self::unread("transaction {$id}", 'a transfer of USDT without its sender or receiver');
            }
            if (substr($to, -40) === $wanted && $from !== $to) {
                $transfers[] = self::transfer($id, Units::ofHex($log['data'] ?? null), $at, "transaction {$id}");
            }
        }

        return array_values(array_filter($transfers));
    }

    /**
     * The TRX a contract sent to the wallet in a transaction. The node leaves out what is false or none: an inner call not
     * undone has no `rejected`, one of nothing no `callValue`.
     *
     * @return list<Transfer>
     */
    private static function moved(Wallet $wallet, string $id, mixed $inner, int $at): array
    {
        $transfers = [];
        foreach (is_array($inner) ? $inner : throw self::unread("transaction {$id}", 'inner transactions that are no list') as $call) {
            $note = $call['note'] ?? null;
            if (!is_string($note)) {
                throw self::unread("transaction {$id}", 'an inner transaction without its note');
            }
            if (strtolower($note) !== self::CALL_HEX) {
                continue;
            }
            $undone = $call['rejected'] ?? false;
            $sums = $call['callValueInfo'] ?? [];
            $from = self::address41($call['caller_address'] ?? null);
            $to = self::address41($call['transferTo_address'] ?? null);
            if (!is_bool($undone) || !is_array($sums) || $from === null || $to === null) {
                throw self::unread("transaction {$id}", 'an inner call without its outcome, amounts, sender or receiver');
            }
            if ($undone || $to !== TronAddress::hex($wallet->address) || $from === $to) {
                continue;
            }
            foreach ($sums as $sum) {
                if (!is_array($sum)) {
                    throw self::unread("transaction {$id}", 'an inner amount that is none');
                }
                if (isset($sum['callValue']) && !isset($sum['tokenId'])) {
                    $transfers[] = self::transfer($id, $sum['callValue'], $at, "transaction {$id}");
                }
            }
        }

        return array_values(array_filter($transfers));
    }

    /**
     * What a node says of a transaction; null when it knows none of that id: it answers `{}`, and nothing else is read as
     * that. Without a key no more than LOOKS_KEYLESS a network of its own — made anew for each ask of a payment —: past
     * them it is not asked, which is never "not known".
     *
     * @return array<string, mixed>|null
     * @throws GatewayUnavailableException
     */
    private function ask(string $node, string $question, string $named, string $id): ?array
    {
        if ($this->key === '' && ++$this->looks > self::LOOKS_KEYLESS) {
            throw new GatewayUnavailableException(sprintf('TronGrid was not asked about transaction %s: without an API key the shop asks it about transactions %d times at once, and the next ask goes on. A free TronGrid API key in the payment method lifts this', $id, self::LOOKS_KEYLESS), refusal: GatewayRefusal::Limited);
        }
        $this->pace();
        [$status, $said] = GatewayHttp::text($this->http, 'TronGrid', 'POST', self::API . "/{$node}/{$question}", ['json' => ['value' => $id]] + self::WAITS, $this->headers());
        if ($status === 200 && preg_match('/\A\{\s*\}\z/', $said) === 1) {
            return null;
        }
        $answer = json_decode($said, true);
        $answer = is_array($answer) && !array_is_list($answer) ? $answer : [];
        if ($status !== 200 || self::digits($answer[$named] ?? null, 64) !== $id) {
            throw self::refused("did not say what transaction {$id} did", $status, $answer);
        }

        return $answer;
    }

    /** @return array<string, string> None without a key: a wrong one is refused where none is taken */
    private function headers(): array
    {
        return $this->key === '' ? [] : ['TRON-PRO-API-KEY' => $this->key];
    }

    private static function unread(string $what, string $why): GatewayUnavailableException
    {
        return new GatewayUnavailableException("TronGrid's answer about {$what} could not be read: {$why}");
    }

    /**
     * A refusal, in TronGrid's own words cut short (`error`, or `Error`), and what it means for the owner.
     *
     * @param array<string, mixed> $answer
     */
    private static function refused(string $what, int $status, array $answer): GatewayUnavailableException
    {
        $said = GatewayHttp::said($answer['error'] ?? $answer['Error'] ?? null);
        [$refusal, $meaning] = match (true) {
            $status === 401 => [GatewayRefusal::Key, ' — the TronGrid API key is wrong: set the one trongrid.io shows in the payment method, or empty it'],
            $status === 403 => [GatewayRefusal::Blocked, ' — the key\'s security settings at trongrid.io do not let the shop in, or TronGrid blocks this server for a while'],
            $status === 429 => [GatewayRefusal::Limited, ' — too many requests just now: a free TronGrid API key in the payment method raises the limit'],
            default => [GatewayRefusal::Trouble, ''],
        };

        return new GatewayUnavailableException("TronGrid {$what} (HTTP {$status})" . ($said === '' ? '' : ": {$said}") . $meaning, refusal: $refusal);
    }
}
