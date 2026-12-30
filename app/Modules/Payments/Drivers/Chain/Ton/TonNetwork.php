<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Ton;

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
 * TON, read through toncenter's index (v3): GRAM, the network's own coin (Toncoin until June 2026: Currency::TON), and
 * USDT, a jetton. Either is read off one account's transactions: for GRAM the owner's wallet, for USDT the owner's own
 * jetton wallet — a contract whose address USDT's master gives (account()), so money that comes to it is USDT whatever
 * other tokens call themselves. Its own half of a transfer is what counts there, never the sender's nor the notice sent
 * on to the owner, which often fails.
 *
 * GRAM came when a plain message brought it — not a contract's change, a jetton's notice or money bounced back — and it
 * was not sent straight back. That the transaction was aborted says nothing: a wallet never used yet keeps the money of
 * one. USDT came only when its transaction ran to its end.
 *
 * The cursor is the logical time (`lt`) of the account's last transaction read. Each names the one before it, so a list
 * that passes one over is told, and never read past. What strangers send is: a transaction too large to be read, or one
 * the shop does not understand, is stepped past and told as a gap, since it may be the money somebody sent; many of those
 * in one read are said in the log as an error (Reading::ODD_MANY). An index that stands still goes on answering, with an
 * old list: a list is whole up to its last block's time (clock()), and no further.
 *
 * The hash a payer has is rarely the shop's transaction's: it is another of the same trace — the sender's wallet's, say —
 * or the message's the wallet signed. So find() goes from any of them to what the trace moved to the wallet. The key is
 * optional: without one toncenter takes one call a second from a server.
 */
final class TonNetwork implements Network
{
    use KeylessPace;

    public const API = 'https://toncenter.com/api/v3';

    /** USDT's master contract on TON (TON's own documentation and the exchanges name it), raw and as it is printed. */
    public const USDT = '0:B113A994B5024A16719F69139328EB759596C38A25F59028B146FECDC3621DFE';
    public const USDT_FRIENDLY = 'EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDs';

    private const GRAM_DECIMALS = 9;
    private const USDT_DECIMALS = 6;

    /** What a message of plain money begins with: nothing, a comment, or one only its reader can read. */
    private const PLAIN = [null, '0x00000000', '0x2167da4b'];

    /** What a jetton wallet is told by another, or by the master: this much has come. Then the message's number and the amount. */
    private const JETTONS_IN = '0x178d4519';
    private const JETTONS_BODY = '/\A178d4519[0-9a-f]{16}([0-9a-f])/';

    /** The transactions of a page, some KB each (fewer when they are too large: page()), and the pages one read takes. */
    private const ROWS = 100;
    private const PAGES = 5;

    /**
     * The transactions in a row, each too large to be read, that are looked past: far more than anybody would pay for. In a
     * reading the first TOO_LARGE_EACH places after one are looked at each, so a transfer between so many is not passed over.
     */
    private const TOO_LARGE_MOST = 512;
    private const TOO_LARGE_EACH = 16;

    /**
     * Seconds after which a question about one transaction asks for no more of the lists: a customer may be waiting for it.
     * A row of TOO_LARGE_MOST is looked past in some 40 calls, a second apart without a key.
     */
    private const FIND_SECONDS = 45;

    /** Seconds after a transaction what its trace brought is judged: it is done within a few. Before it, as far is looked. */
    public const TRACE_SECONDS = 300;

    /** Seconds after it the trace may still bring something, on a crowded network: only past them did it bring nothing. */
    public const SLOW_TRACE_SECONDS = 3600;

    /** Seconds behind the shop's clock the last block may be for a payment to be opened: a transfer made since would pay it. */
    private const LATE = 120;

    /** Whether a call refused as one too many was made again already: once, whatever this ask of a payment calls. */
    private bool $repeated = false;

    public function __construct(
        private readonly string $key,
        private readonly ClientInterface $http,
        private readonly Sleeper $sleeper,
        private readonly LoggerInterface $logger,
    ) {}

    public function key(): string
    {
        return 'ton';
    }

    public function title(Currency $coin): string
    {
        return 'TON (The Open Network)';
    }

    public function decimals(Currency $coin): ?int
    {
        return match ($coin) {
            Currency::TON => self::GRAM_DECIMALS,
            Currency::USDT => self::USDT_DECIMALS,
            default => null,
        };
    }

    /** The friendly form alone: the raw one has no checksum. USDT's own contract is refused too: money sent there is lost. */
    public function address(string $typed): ?string
    {
        $address = TonAddress::wallet(trim($typed));

        return TonAddress::raw($address) === self::USDT ? null : $address;
    }

    public function transaction(string $pasted): ?string
    {
        return TonHash::pasted($pasted);
    }

    public function hasMemo(): bool
    {
        return true;
    }

    /** The wallets' own scheme, the amount in base units; USDT is sent to the owner's address too, its contract named. */
    public function link(Wallet $wallet, string $units, ?string $memo): string
    {
        return "ton://transfer/{$wallet->address}?" . http_build_query(
            ($wallet->coin === Currency::USDT ? ['jetton' => self::USDT_FRIENDLY] : []) + ['amount' => $units] + ($memo === null ? [] : ['text' => $memo]),
            encoding_type: PHP_QUERY_RFC3986,
        );
    }

    /** For USDT, asked of the master contract itself, which answers for a wallet that never held any too. */
    public function account(Currency $coin, string $address): string
    {
        if ($coin !== Currency::USDT) {
            return $address;
        }
        [$status, $answer] = $this->call('POST', 'runGetMethod', ['json' => [
            'address' => self::USDT,
            'method' => 'get_wallet_address',
            'stack' => [['type' => 'slice', 'value' => TonCell::ofAddress((string) TonAddress::raw($address))]],
        ]]);
        $account = $status === 200 && ($answer['exit_code'] ?? null) === 0 ? TonCell::address($answer['stack'][0]['value'] ?? null) : null;

        return $account ?? throw self::refused("did not say where {$address} keeps its USDT", $status, $answer);
    }

    /**
     * The account's newest transaction, then the network's last block, for its clock. One that is not final is no place
     * to begin: another may take its place, and nothing would ever follow it. Where the newest are too large to be read it is
     * the newest before them: the reads step past those.
     */
    public function start(Wallet $wallet): Start
    {
        $rows = $this->past(['account' => $wallet->account, 'sort' => 'desc'], 0);
        $newest = $rows === [] ? null : self::own($wallet, $rows[0]);
        if ($newest !== null && !self::isFinal($newest)) {
            throw self::unread("{$wallet->address}'s transactions", 'the newest is not final yet');
        }
        $at = $this->clock();
        if (now()->getTimestamp() - $at > self::LATE) {
            throw new GatewayUnavailableException(sprintf('toncenter\'s last block is %d minutes old: its index, or the network, stands still, or this server\'s clock is ahead', intdiv(now()->getTimestamp() - $at, 60)));
        }

        return new Start($at, (string) ($newest === null ? 0 : self::time($newest, 'lt')));
    }

    /**
     * The clock before the list: what was made by that moment is in it, and nothing later is promised. Once some of the list
     * was read, whatever goes wrong further on only cuts the reading there; the next one begins with it, and throws it.
     */
    public function read(Wallet $wallet, string $cursor, ReadTime $time): Reading
    {
        $clock = $this->clock();
        $last = (int) $cursor;
        $transfers = [];
        $gap = $why = null;
        $whole = false;
        $odd = 0;
        $limit = self::ROWS;
        try {
            for ($page = 0; $page < self::PAGES && !($page > 0 && $time->isOver()); $page++) {
                $query = ['account' => $wallet->account, 'start_lt' => $last + 1, 'sort' => 'asc'];
                try {
                    [$rows, $limit] = $this->page($query, $limit, $time);
                } catch (GatewayUnavailableException $e) {
                    if (!$e->oversized) {
                        throw $e;
                    }
                    // None after it yet: it is the newest, and waits for another.
                    [$next, $before] = $this->beyond($wallet, $query, $last, $time) ?? [null, $last];
                    if ($next === null || !self::isFinal($next)) {
                        break;
                    }
                    $last = $before;
                    $gap = self::missed($next, $clock);
                    $this->passed($wallet, $last, $e->detail);
                    continue;
                }
                foreach ($rows as $row) {
                    $row = self::own($wallet, $row);
                    if (!self::isFinal($row)) {
                        break 2;
                    }
                    if (!self::follows($row, $last)) {
                        throw self::gap($wallet, $row, $last);
                    }
                    $last = self::time($row, 'lt');
                    try {
                        $transfer = self::received($wallet, $row);
                    } catch (GatewayUnavailableException $e) {
                        [$gap, $why] = [self::missed($row, $clock), $e->detail];
                        $odd++;
                        $this->passed($wallet, $last, $e->detail);
                        continue;
                    }
                    if ($transfer !== null) {
                        $transfers[] = $transfer;
                    }
                }
                if (count($rows) < $limit) {
                    $whole = true;
                    break;
                }
                // Past what was too large, longer pages again.
                $limit = min(self::ROWS, 2 * $limit);
            }
        } catch (GatewayUnavailableException $e) {
            if ($last === (int) $cursor) {
                throw $e;
            }
        }
        if ($odd >= Reading::ODD_MANY) {
            $this->logger->error('TON: {count} transactions of {address} in one read are not written as the shop knows them: toncenter\'s answers may have changed, and a newer version of the shop may be needed to read them: {why}', ['count' => $odd, 'address' => $wallet->account, 'why' => $why]);
        }

        return new Reading($transfers, (string) $last, $whole ? $clock : null, $gap);
    }

    /**
     * Past a list's first transaction, too large to be read: the next one found that is not (past()), and the logical time of
     * the one it names before it, up to which the list is stepped past; null when none is found before its end.
     *
     * @param array<string, string|int> $query
     * @param int $last The time of the last one read
     * @return array{array<array-key, mixed>, int}|null
     * @throws GatewayUnavailableException
     */
    private function beyond(Wallet $wallet, array $query, int $last, ReadTime $time): ?array
    {
        $rows = $this->past($query, 1, $time);
        if ($rows === []) {
            return null;
        }
        $next = self::own($wallet, $rows[0]);
        $before = self::time($next, 'prev_trans_lt');

        return [$next, match (true) {
            // The account was emptied and made anew: the next one begins it.
            $before === 0 => self::time($next, 'lt') - 1,
            $before > $last => $before,
            default => throw self::gap($wallet, $next, $last),
        }];
    }

    /**
     * A transaction of a list, after `$skipped`, that is not too large to be read, and comes right after one that is; none
     * when none is found before the list's end. In a reading (`$time`) it is the first there is while no more than
     * TOO_LARGE_EACH before it are too large. Past them, and at once at an opening, which only needs a place to begin at,
     * the places are tried at steps that double, then halve back, so that a few calls look past any number of them: one
     * that can be read may be stepped past then, which a reading tells as a gap once it has found another after it.
     *
     * @param array<string, string|int> $query
     * @return list<mixed>
     * @throws GatewayUnavailableException `$time` over among them
     */
    private function past(array $query, int $skipped, ?ReadTime $time = null): array
    {
        $large = $skipped - 1;
        for ($at = $skipped; ($rows = $this->at($query, $at, $time)) === null; $at = $time !== null && $at < self::TOO_LARGE_EACH ? $at + 1 : max(1, 2 * $at)) {
            $large = $at;
        }
        while ($at - $large > 1) {
            $middle = intdiv($large + $at, 2);
            $nearer = $this->at($query, $middle, $time);
            if ($nearer === null) {
                $large = $middle;
            } else {
                [$at, $rows] = [$middle, $nearer];
            }
        }

        return $rows;
    }

    /**
     * A list's transaction after so many, alone; none past its end, null for one too large to be read.
     *
     * @param array<string, string|int> $query
     * @return list<mixed>|null
     * @throws GatewayUnavailableException
     */
    private function at(array $query, int $offset, ?ReadTime $time): ?array
    {
        if ($time?->isOver() === true) {
            throw self::outOfTime($query);
        }
        try {
            return $this->transactions($query + ['limit' => 1] + ($offset === 0 ? [] : ['offset' => $offset]));
        } catch (GatewayUnavailableException $e) {
            return $e->oversized && $offset < self::TOO_LARGE_MOST ? null : throw $e;
        }
    }

    /**
     * The gap (Reading::$gapUntil) a transaction no later than `$row` leaves: `$row`'s time, or the network's now for one
     * without.
     *
     * @param array<array-key, mixed> $row
     */
    private static function missed(array $row, int $clock): int
    {
        return (is_int($row['now'] ?? null) ? $row['now'] : $clock) + 1;
    }

    private function passed(Wallet $wallet, int $last, string $why): void
    {
        $this->logger->warning('TON: transaction {lt} of {address} could not be read, and what came after it is read on: {why}. A payment opened before that the shop did not find is settled by its transfer\'s hash, given on the payment — unless its transfer is this very transaction, which no hash makes readable: that payment ends held for support', ['lt' => $last, 'address' => $wallet->account, 'why' => $why]);
    }

    /**
     * The transaction itself first: the shop's own is read alone — and says for good that it brought nothing only once it
     * is final. Another's leads to the wallet's rows of its trace, made before it or after, never to the trace, which has
     * everybody an exchange paid with one payout and may be too large to read; only a message's hash is looked for among
     * the traces. A trace still going on has nothing of the wallet's yet, or is not to be judged by it: more may come. How
     * long one goes on is told by the network's clock: what it brought is judged after TRACE_SECONDS, and that it brought
     * nothing only after SLOW_TRACE_SECONDS — and never where a row could not be read, which may be what it brought.
     */
    public function find(Wallet $wallet, string $id): Look
    {
        $named = $this->transactions(['hash' => $id, 'limit' => 1])[0] ?? null;
        if ($named === null) {
            return $this->signed($wallet, $id);
        }
        if (!is_array($named) || TonHash::hex($named['hash'] ?? null) !== $id) {
            throw self::unread("transaction {$id}", 'it is another one');
        }
        if (self::isOf($wallet, $named)) {
            // Not final yet, what it did may not be written: that it brought nothing is said only of a final one.
            return self::look($wallet, [$named], false, self::isFinal($named));
        }
        $at = $named['now'] ?? null;
        if (!is_int($at)) {
            throw self::unread("transaction {$id}", 'no time');
        }
        $trace = self::trace($named);
        // Before the lists, as read() asks it.
        $clock = $this->clock();
        $over = $clock > $at + self::TRACE_SECONDS;
        $its = static fn(array $rows): array => array_values(array_filter($rows, static fn(array $row): bool => self::trace($row) === $trace));
        $time = ReadTime::of(self::FIND_SECONDS);
        $soon = self::look($wallet, $its($this->between($wallet, $at - self::TRACE_SECONDS, $at + self::TRACE_SECONDS, $time)[0]), !$over, false);
        if (!$over || $soon->transfers !== []) {
            return $soon;
        }
        [$rows, $unread] = $this->between($wallet, $at - self::SLOW_TRACE_SECONDS, $at + self::SLOW_TRACE_SECONDS, $time);
        $look = self::look($wallet, $its($rows), false, $clock > $at + self::SLOW_TRACE_SECONDS);

        return $look->transfers === [] && $unread !== null ? throw $unread : $look;
    }

    /** What the trace of a message moved to the wallet; Unknown when no message has the hash. */
    private function signed(Wallet $wallet, string $id): Look
    {
        [$status, $answer] = $this->call('GET', 'traces', ['query' => ['msg_hash' => $id]]);
        $traces = $answer['traces'] ?? null;
        if ($status !== 200 || !is_array($traces) || !array_is_list($traces)) {
            throw self::refused("did not give the trace of {$id}", $status, $answer);
        }
        $rows = [];
        $goesOn = false;
        $whole = $traces !== [];
        foreach ($traces as $trace) {
            $state = $trace['trace_info']['trace_state'] ?? null;
            if (!is_array($trace) || !is_array($trace['transactions'] ?? null) || !is_string($state)) {
                throw self::unread("the trace of {$id}", 'it names no transactions, or not how far it is');
            }
            $rows = [...$rows, ...array_values($trace['transactions'])];
            $goesOn = $goesOn || $state === 'pending' || ($trace['is_incomplete'] ?? false) !== false;
            $whole = $whole && $state === 'complete';
        }

        return self::look($wallet, $rows, $goesOn, $whole && !$goesOn);
    }

    /**
     * The account's transactions between two moments, all but those too large to be read, and what one of these was refused
     * with: a list cut short, or that passes one over, does not say what came then.
     *
     * @return array{list<array<array-key, mixed>>, GatewayUnavailableException|null}
     * @throws GatewayUnavailableException
     */
    private function between(Wallet $wallet, int $from, int $to, ReadTime $time): array
    {
        $query = ['account' => $wallet->account, 'start_utime' => $from, 'end_utime' => $to, 'sort' => 'asc'];
        $found = [];
        $last = $unread = null;
        $limit = self::ROWS;
        while (count($found) < self::PAGES * self::ROWS) {
            if ($time->isOver()) {
                throw self::outOfTime($query);
            }
            $on = $query + ($last === null ? [] : ['start_lt' => $last + 1]);
            try {
                [$rows, $limit] = $this->page($on, $limit, $time);
            } catch (GatewayUnavailableException $e) {
                $unread = $e->oversized ? $e : throw $e;
                $next = $this->beyond($wallet, $on, $last ?? 0, $time);
                if ($next === null) {
                    return [$found, $unread];
                }
                $last = $next[1];
                continue;
            }
            foreach ($rows as $row) {
                $row = self::own($wallet, $row);
                if ($last !== null && !self::follows($row, $last)) {
                    throw self::gap($wallet, $row, $last);
                }
                $found[] = $row;
                $last = self::time($row, 'lt');
            }
            if (count($rows) < $limit) {
                return [$found, $unread];
            }
            $limit = min(self::ROWS, 2 * $limit);
        }

        throw self::unread("{$wallet->address}'s transactions", sprintf('%d or more in the %d minutes from %s UTC', count($found), intdiv($to - $from, 60), gmdate('Y-m-d H:i:s', $from)));
    }

    /**
     * What transactions — one, or a trace's — moved to the wallet. `$goesOn`: others may still come, so nothing final is
     * said of those there; `$whole`: there are no others, so none of the wallet's among them is an answer too.
     *
     * @param list<mixed> $rows
     */
    private static function look(Wallet $wallet, array $rows, bool $goesOn, bool $whole): Look
    {
        $transfers = [];
        $final = !$goesOn;
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['account'] ?? null)) {
                throw self::unread('a trace', 'a transaction of no account');
            }
            $transfer = self::isOf($wallet, $row) ? self::received($wallet, $row) : null;
            if ($transfer !== null) {
                $transfers[] = $transfer;
                $final = $final && self::isFinal($row);
            }
        }

        return $transfers === [] && !$whole ? new Look(LookState::Unknown) : new Look($final ? LookState::Final : LookState::Pending, $transfers);
    }

    /**
     * What a transaction of the wallet's account brought it; null when it brought none of the coin.
     *
     * @param array<array-key, mixed> $row
     */
    private static function received(Wallet $wallet, array $row): ?Transfer
    {
        $hash = TonHash::hex($row['hash'] ?? null);
        $at = $row['now'] ?? null;
        $in = $row['in_msg'] ?? null;
        $done = $row['description'] ?? null;
        if ($hash === null || !is_int($at) || !is_array($in) || !array_key_exists('source', $in) || !is_array($done)) {
            throw self::unread('a transaction', 'no hash, time, message or outcome');
        }
        // From nobody on the network: what the owner signed to send money out.
        if ($in['source'] === null) {
            return null;
        }
        if (!is_bool($in['bounced'] ?? null) || !is_bool($done['aborted'] ?? null)) {
            throw self::unread("transaction {$hash}", 'no word of whether it was done');
        }
        $came = $wallet->coin === Currency::USDT ? self::jettonsCame($wallet, $in, $done) : self::gramCame($wallet, $row, $in, $done);
        if (!$came) {
            return null;
        }
        $units = $wallet->coin === Currency::USDT ? self::jettons($in) : Units::read($in['value'] ?? null);
        if ($units === null) {
            throw self::unread("transaction {$hash}", 'no amount');
        }

        return $units === '0' ? null : new Transfer($hash, $units, $at, self::memo($wallet->coin, $in));
    }

    /**
     * Whether a transaction of the owner's wallet brought it plain money, and kept it.
     *
     * @param array<array-key, mixed> $row
     * @param array<array-key, mixed> $in
     * @param array<array-key, mixed> $done
     */
    private static function gramCame(Wallet $wallet, array $row, array $in, array $done): bool
    {
        $owner = TonAddress::raw($wallet->address);
        $sent = $row['out_msgs'] ?? null;
        $returned = isset($done['bounce']) || array_filter(is_array($sent) ? $sent : [], static fn(mixed $out): bool => is_array($out) && ($out['bounced'] ?? null) === true) !== [];

        return !$returned && $in['bounced'] === false && in_array($in['opcode'] ?? null, self::PLAIN, true)
            && TonAddress::raw($in['destination'] ?? null) === $owner && TonAddress::raw($in['source']) !== $owner;
    }

    /**
     * Whether a transaction of the owner's jetton wallet added to what it holds: what it sent itself does not.
     *
     * @param array<array-key, mixed> $in
     * @param array<array-key, mixed> $done
     */
    private static function jettonsCame(Wallet $wallet, array $in, array $done): bool
    {
        return ($in['opcode'] ?? null) === self::JETTONS_IN && $in['bounced'] === false
            && TonAddress::raw($in['source']) !== TonAddress::raw($wallet->account)
            && $done['aborted'] === false && ($done['compute_ph']['success'] ?? null) === true && ($done['action']['success'] ?? null) === true;
    }

    /**
     * The amount a jetton message carries, from the message itself: toncenter's reading of it is null for one whose
     * comment a stranger made unreadable. It is written as the count of its bytes, then the bytes.
     *
     * @param array<array-key, mixed> $in
     */
    private static function jettons(array $in): ?string
    {
        $body = bin2hex((string) TonCell::data($in['message_content']['body'] ?? null));
        if (preg_match(self::JETTONS_BODY, $body, $found) !== 1) {
            return null;
        }
        $digits = 2 * (int) hexdec($found[1]);
        $amount = substr($body, strlen($found[0]), $digits);

        return $digits === 0 ? '0' : (strlen($amount) === $digits ? Units::ofHex($amount) : null);
    }

    /**
     * The comment of a transfer as it was written: the message's own, or the one a jetton transfer hands on.
     *
     * @param array<array-key, mixed> $in
     */
    private static function memo(Currency $coin, array $in): ?string
    {
        $said = $in['message_content']['decoded'] ?? null;
        $said = $coin === Currency::USDT ? $said['forward_payload']['value'] ?? null : $said;
        $words = is_array($said) && ($said['@type'] ?? null) === 'text_comment' ? $said['text'] ?? $said['comment'] ?? null : null;

        return is_string($words) ? $words : null;
    }

    /** @param array<array-key, mixed> $row */
    private static function isFinal(array $row): bool
    {
        return ($row['finality'] ?? null) === 'finalized' && ($row['emulated'] ?? false) === false;
    }

    /** @param array<array-key, mixed> $row */
    private static function isOf(Wallet $wallet, array $row): bool
    {
        return TonAddress::raw($row['account'] ?? null) === TonAddress::raw($wallet->account);
    }

    /**
     * A row of the account's list, held to be the account's.
     *
     * @return array<array-key, mixed>
     */
    private static function own(Wallet $wallet, mixed $row): array
    {
        return is_array($row) && self::isOf($wallet, $row) ? $row : throw self::unread("{$wallet->address}'s transactions", 'one of another account');
    }

    /**
     * Whether the row is the account's next after the one of `$last`. An account emptied and made anew begins again after
     * none.
     *
     * @param array<array-key, mixed> $row
     */
    private static function follows(array $row, int $last): bool
    {
        return self::time($row, 'lt') > $last && in_array(self::time($row, 'prev_trans_lt'), [$last, 0], true);
    }

    /** @param array<array-key, mixed> $row */
    private static function gap(Wallet $wallet, array $row, int $last): GatewayUnavailableException
    {
        return self::unread("{$wallet->address}'s transactions", "the first after {$last} says it follows " . self::time($row, 'prev_trans_lt'));
    }

    /**
     * The trace a transaction is of.
     *
     * @param array<array-key, mixed> $row
     */
    private static function trace(array $row): string
    {
        return TonHash::hex($row['trace_id'] ?? null) ?? throw self::unread('a transaction', 'not which trace it is of');
    }

    /**
     * A logical time of a transaction: digits, within PHP's integers.
     *
     * @param array<array-key, mixed> $row
     */
    private static function time(array $row, string $field): int
    {
        $time = $row[$field] ?? null;

        return is_string($time) && preg_match('/\A\d{1,18}\z/', $time) === 1 ? (int) $time : throw self::unread('a transaction', "no {$field}");
    }

    /**
     * When the last block toncenter has was made (Unix time): what is made later is in none of its answers.
     *
     * @throws GatewayUnavailableException
     */
    private function clock(): int
    {
        [$status, $answer] = $this->call('GET', 'masterchainInfo');
        $at = $status === 200 ? GatewayHttp::whole($answer['last']['gen_utime'] ?? null) : null;

        return $at ?? throw self::refused('did not say when its last block was made', $status, $answer);
    }

    /**
     * A page of an account's transactions, `$limit` at most — half as many, down to one, as long as they are more than
     * the shop reads of an answer: anybody may send a wallet messages of hundreds of KB.
     *
     * @param array<string, string|int> $query
     * @return array{list<mixed>, int} The rows, and how many were asked for: fewer came at the list's end
     * @throws GatewayUnavailableException `oversized`: one alone is too large
     */
    private function page(array $query, int $limit, ReadTime $time): array
    {
        while (true) {
            try {
                return [$this->transactions($query + ['limit' => $limit]), $limit];
            } catch (GatewayUnavailableException $e) {
                if (!$e->oversized) {
                    throw $e;
                }
                if ($time->isOver()) {
                    throw self::outOfTime($query, $e);
                }
                if ($limit === 1) {
                    throw new GatewayUnavailableException("toncenter's list of {$query['account']} cannot be read on: one transaction alone is more than the shop reads of an answer. Another payment's own transaction, its hash given on the payment, still settles it", $e, oversized: true);
                }
                $limit = intdiv($limit, 2);
            }
        }
    }

    /** @param array<string, string|int> $query */
    private static function outOfTime(array $query, ?\Throwable $previous = null): GatewayUnavailableException
    {
        return new GatewayUnavailableException("toncenter's list of {$query['account']} was not read on: its transactions are large, and it answers too slowly for shorter pages in the time there is", $previous);
    }

    /**
     * @param array<string, string|int> $query
     * @return list<mixed>
     * @throws GatewayUnavailableException
     */
    private function transactions(array $query): array
    {
        [$status, $answer] = $this->call('GET', 'transactions', ['query' => $query]);
        $rows = $answer['transactions'] ?? null;
        if ($status !== 200 || !is_array($rows) || !array_is_list($rows)) {
            throw self::refused('did not list transactions', $status, $answer);
        }

        return $rows;
    }

    /**
     * Without a key, one refused as too many — another process, or another shop of the host, called in the same second — is
     * made again after the pace, once in all: it holds nobody's tap for longer than one call more.
     *
     * @param array<string, mixed> $options
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException
     */
    private function call(string $method, string $question, array $options = []): array
    {
        $this->pace();
        $answered = GatewayHttp::call($this->http, 'toncenter', $method, self::API . "/{$question}", $options + self::WAITS, $this->key === '' ? [] : ['X-API-Key' => $this->key]);
        if ($answered[0] !== 429 || $this->key !== '' || $this->repeated) {
            return $answered;
        }
        $this->repeated = true;

        return $this->call($method, $question, $options);
    }

    private static function unread(string $what, string $why): GatewayUnavailableException
    {
        return new GatewayUnavailableException("toncenter's answer about {$what} could not be read: {$why}");
    }

    /**
     * A refusal, in toncenter's own words cut short (`error`; `result` of too many calls), and what it means for the owner.
     *
     * @param array<string, mixed> $answer
     */
    private static function refused(string $what, int $status, array $answer): GatewayUnavailableException
    {
        $said = GatewayHttp::said($answer['error'] ?? $answer['result'] ?? null);
        [$refusal, $meaning] = match ($status) {
            401 => [GatewayRefusal::Key, ' — the toncenter API key is wrong: set the one the @toncenter bot gives for mainnet in the payment method, or empty it'],
            403 => [GatewayRefusal::Blocked, ' — toncenter does not let this server in'],
            429 => [GatewayRefusal::Limited, ' — too many requests just now: a free toncenter API key in the payment method raises the limit'],
            default => [GatewayRefusal::Trouble, ''],
        };

        return new GatewayUnavailableException("toncenter {$what} (HTTP {$status})" . ($said === '' ? '' : ": {$said}") . $meaning, refusal: $refusal);
    }
}
