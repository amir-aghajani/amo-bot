<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

use App\Core\Database\Lease;
use App\Core\Database\Ledger;
use App\Core\Database\Refused;
use App\Modules\Payments\Drivers\Chain\Models\ChainWallet;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Rates\Enums\Currency;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * What the shops keep of the chains, for the whole installation — a wallet may serve several methods and shops, and a
 * transfer is nobody's twice: the wallets watched (`chain_wallets`), what each payment asks of one (`chain_asks`) and the
 * transfers that came to it (`chain_transfers`). What must happen once is the database's to decide: an amount is one
 * payment's by unique indexes, a transfer pays one payment by one conditional update. A payment is named by its number
 * alone, with no foreign key: an amount shown and a transfer spent stay so when the payment's row is deleted.
 *
 * Whose a transfer is, by its memo or, with none, its amount, is said here alone, in PHP: a query only finds the rows it
 * may be, since each database compares text in its own way.
 */
final class ChainBook
{
    /** The most digits of the part added to an ask: 9,999 payments at once ask different amounts, for under a unit of its scale. */
    private const TAIL_DIGITS = 4;

    /** The digits it begins with: 99 amounts, the easiest to copy. */
    private const TAIL_DIGITS_FIRST = 2;

    /** Tries at an amount another opening takes at the same moment. */
    private const TRIES = 20;

    /** Seconds an amount stays taken past its end: the shop's clock may run ahead of the network's. */
    private const SPARE = 3600;

    /** Days a transfer that paid nothing is kept. */
    private const KEPT_DAYS = 180;

    /** Rows written or deleted by one statement. */
    private const CHUNK = 200;

    /** The most wallets awaited() answers: each is read by its caller. */
    private const WALLETS_MOST = 5;

    /** When a transaction came to nothing (looked()) that is final and moved nothing to the wallet: it never will. */
    public const FOR_GOOD = PHP_INT_MAX;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    public function wallet(string $network, Currency $coin, string $address): ?ChainWallet
    {
        return ChainWallet::query()->where(['network' => $network, 'coin' => $coin->value, 'address' => $address])->first();
    }

    /** The wallet, watched from `$cursor` on — or as it is watched already, by an opening of the same moment. */
    public function watch(string $network, Wallet $wallet, string $cursor): ChainWallet
    {
        return ChainWallet::query()->createOrFirst(
            ['network' => $network, 'coin' => $wallet->coin->value, 'address' => $wallet->address],
            ['account' => $wallet->account, 'cursor' => $cursor],
        );
    }

    /**
     * Watches a wallet stuck at something nobody can read past (WalletReader) from `$start` on: what was made before may be
     * missing. That is the place it stands at when nothing later is there that can be read (Ton\TonNetwork::start()): it
     * stands there until something comes. Only while the reader's `$lease` holds, which is let go.
     */
    public function watchAnew(ChainWallet $wallet, string $lease, Start $start): void
    {
        $done = ChainWallet::query()->whereKey($wallet->id)->where(Lease::TOKEN, $lease)->update([
            'cursor' => $start->cursor,
            'gap_until' => self::later($wallet->gap_until, $start->at),
            'failures' => 0,
            'failing_from' => null,
            'failed_at' => null,
        ] + Lease::FREE) === 1;
        if ($done) {
            $next = $start->cursor === $wallet->cursor
                ? 'what is newest there cannot be read, and it is read on from the same place once something later comes'
                : 'it is read from {at} UTC on';
            $this->logger->error("The {network} wallet {address} could not be read past one place since {from} UTC, though the network answers: {$next}. A payment opened before is settled by its transfer's id, given on the payment, if the shop did not find it", [
                'network' => $wallet->network,
                'address' => $wallet->address,
                'from' => $wallet->failing_from?->utc()->toDateTimeString(),
                'at' => self::moment($start->at)->toDateTimeString(),
            ]);
        }
    }

    /**
     * The amounts of the wallet kept for payments of a shop's now, paid or not: each is one of the few there are.
     * `$besides`: a payment not counted, the one being opened.
     */
    public function takenBy(ChainWallet $wallet, int $bot, int $besides): int
    {
        return $this->live($wallet)->where('bot_id', $bot)->where('payment_id', '!=', $besides)->count();
    }

    /** Those of a customer's payments no transfer paid: opening one after another costs them nothing. */
    public function unpaidOf(ChainWallet $wallet, int $user, int $besides): int
    {
        return $this->live($wallet)->where('user_id', $user)->where('payment_id', '!=', $besides)
            ->whereNotExists(static fn(Builder $paid) => $paid->from('chain_transfers')
                ->whereColumn('chain_transfers.wallet_id', 'chain_asks.wallet_id')->whereColumn('chain_transfers.payment_id', 'chain_asks.payment_id'))
            ->count();
    }

    private function live(ChainWallet $wallet): Builder
    {
        return $this->db->table('chain_asks')->where('chain_asks.wallet_id', $wallet->id)->where('until', '>', now());
    }

    /**
     * Gives payment `$payment` an amount of its own at the wallet: the shop's ask (`$asked`, whole in `$unit` base units —
     * one of the last decimal the shop asks in) and a part below that unit, never none, that no other payment's amount
     * there ends in — so an amount an exchange took a round fee off is no other payment's either. Two digits of it first,
     * more once those are taken. Never one that came to the wallet already, while another is free: a customer who sends last
     * month's amount again would pay whoever is asked it now. Asked again for the same payment and ask, the same amount (two
     * openings at once), kept to the later end. With `$memo`, a number of its own for the transfer's comment. Kept with the
     * payment's shop and customer (takenBy(), unpaidOf()). Null when every amount is taken.
     *
     * @return array{units: string, memo: string|null, opened: int}|null
     */
    public function reserve(ChainWallet $wallet, int $payment, int $bot, int $user, string $asked, string $unit, int $opened, int $until, bool $memo): ?array
    {
        $this->release($wallet);
        $this->releaseReused($wallet, $payment, $bot, $user);
        $digits = min(self::TAIL_DIGITS, strlen($unit) - 1);
        $least = substr($unit, 0, strlen($unit) - $digits);
        $asks = fn(): Builder => $this->db->table('chain_asks')->where('wallet_id', $wallet->id);
        $came = null;
        for ($try = 0; $try < self::TRIES; $try++) {
            $kept = $asks()->where('payment_id', $payment)->where('asked', $asked)->first();
            if ($kept !== null) {
                // By its id alone, as mark() writes: led to the row by the index this moves it in, two would wait for each other.
                $this->db->table('chain_asks')->where('id', $kept->id)->where('until', '<', self::moment($until))->update(['until' => self::moment($until)]);

                return ['units' => $kept->units, 'memo' => $kept->memo, 'opened' => Carbon::parse($kept->opened_at, 'UTC')->getTimestamp()];
            }
            $came ??= $this->cameAt($wallet, $asked, $unit, $digits);
            $tail = self::freeTail($asks()->pluck('tail')->all(), $came, $digits);
            if ($tail === null) {
                return null;
            }
            // Refused by a unique index when another opening took the tail or the memo, or opened this payment, meanwhile.
            $this->db->transaction(fn(): int => $this->db->table('chain_asks')->insertOrIgnore([
                'wallet_id' => $wallet->id,
                'payment_id' => $payment,
                'bot_id' => $bot,
                'user_id' => $user,
                'asked' => $asked,
                'units' => Units::add($asked, $tail . substr($least, 1)),
                'tail' => $tail,
                'memo' => $memo ? (string) random_int(10_000_000, 99_999_999) : null,
                'opened_at' => self::moment($opened),
                'until' => self::moment($until),
            ]), Ledger::ATTEMPTS);
        }

        return null;
    }

    /**
     * The endings of the ask `$asked` whose amount came to the wallet, whatever became of the transfer, each with when it
     * last did: for as long as a transfer is kept (KEPT_DAYS, or for good once it paid).
     *
     * @return array<int, string>
     */
    private function cameAt(ChainWallet $wallet, string $asked, string $unit, int $digits): array
    {
        $whole = strlen($asked) - (strlen($unit) - 1);
        // As text, from the ask to all it may end in: another number of digits may lie between.
        $rows = $this->db->table('chain_transfers')->where('wallet_id', $wallet->id)
            ->whereBetween('units', [$asked, substr($asked, 0, $whole) . str_repeat('9', strlen($unit) - 1)])
            ->groupBy('units')
            ->get(['units', $this->db->raw('max(made_at) as last_at')]);
        $came = [];
        foreach ($rows as $row) {
            if (strlen($row->units) === strlen($asked) && rtrim(substr($row->units, $whole + $digits), '0') === '') {
                $came[(int) substr($row->units, $whole, $digits)] = (string) $row->last_at;
            }
        }

        return $came;
    }

    /**
     * Writes down what a read of the wallet found, how far it came and what it may have missed, in one transaction: a
     * cursor never moves past transfers not kept, nor past a gap not told. Neither the moment the list is whole up to nor a
     * gap ever goes back: a list of several, or a source behind the last one, may tell of an earlier one after. Only while
     * the reader's `$lease` holds: false when it does not — nothing was written, and the reading is none. One that a list
     * failed in (Reading::$failed) ends no run of reads that came no further.
     */
    public function keepReading(ChainWallet $wallet, string $lease, Reading $reading): bool
    {
        $further = $reading->failed === null && ($reading->upTo !== null || $reading->cursor !== $wallet->cursor);
        $kept = $this->db->transaction(function () use ($wallet, $lease, $reading, $further): bool {
            // The wallet's row first: keeping its transfers locks it too, and two would wait for each other.
            $held = ChainWallet::query()->whereKey($wallet->id)->where(Lease::TOKEN, $lease)->update(
                ['cursor' => $reading->cursor]
                + ($further ? ['failures' => 0, 'failing_from' => null, 'failed_at' => null] : [])
                + ($reading->gapUntil === null ? [] : ['gap_until' => self::later($wallet->gap_until, $reading->gapUntil)])
                + ($reading->upTo === null ? [] : ['read_at' => now(), 'read_to' => self::later($wallet->read_to, $reading->upTo)]),
            ) === 1;
            if ($held) {
                $this->keep($wallet, $reading->transfers);
            }

            return $held;
        }, Ledger::ATTEMPTS);
        if ($kept) {
            $this->forgetOld($wallet);
        }

        return $kept;
    }

    /**
     * Keeps transfers to the wallet, each once; tried again on a deadlock, with a reader of the same ones.
     *
     * @param list<Transfer> $transfers Every one of each of their transactions
     */
    public function keep(ChainWallet $wallet, array $transfers): void
    {
        $rows = [];
        foreach (self::numbered($transfers) as [$transfer, $position]) {
            $rows[] = [
                'wallet_id' => $wallet->id,
                'transaction' => $transfer->transaction,
                'units' => $transfer->units,
                'position' => $position,
                'made_at' => self::moment($transfer->at),
                'memo' => $transfer->memo,
            ];
        }
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $this->db->transaction(fn(): int => $this->db->table('chain_transfers')->insertOrIgnore($chunk), Ledger::ATTEMPTS);
        }
    }

    /**
     * Each transfer with its place among those of its transaction of the same amount: what tells it apart, whatever source
     * named it and in whatever order — a wallet's list says nothing of a transfer's place in its transaction. Two with no
     * memo are alike; two with different ones take their places by them.
     *
     * @param list<Transfer> $transfers
     * @return list<array{Transfer, int}>
     */
    public static function numbered(array $transfers): array
    {
        $alike = [];
        foreach ($transfers as $i => $transfer) {
            $alike["{$transfer->transaction} {$transfer->units}"][$i] = (string) $transfer->memo;
        }
        $places = [];
        foreach ($alike as $memos) {
            asort($memos, SORT_STRING);
            $places += array_flip(array_keys($memos));
        }

        return array_map(static fn(Transfer $transfer, int $i): array => [$transfer, $places[$i]], $transfers, array_keys($transfers));
    }

    /**
     * The transfers kept that are the payment's by its amount or its memo and paid no other, the one that paid it first,
     * then the oldest, each with its place (numbered()): those taken for it among them (`$taken`), and those support was
     * told came for it (tell(); `$told`).
     *
     * @return list<array{Transfer, int}>
     */
    public function matching(ChainWallet $wallet, Ask $ask, int $payment, bool $taken = true, bool $told = true): array
    {
        $rows = $this->db->table('chain_transfers')->where('wallet_id', $wallet->id)
            ->where(static fn(Builder $free) => $free->whereNull('payment_id')->when($taken, static fn(Builder $free) => $free->orWhere('payment_id', $payment)))
            ->when(!$told, static fn(Builder $untold) => $untold->where(static fn(Builder $untold) => $untold->whereNull('held_payment_id')->orWhere('held_payment_id', '!=', $payment)))
            ->whereBetween('made_at', [self::moment($ask->opened), self::moment($ask->until)])
            ->where(static fn(Builder $its) => $its->where('units', $ask->units)->when($ask->memo !== null, static fn(Builder $its) => $its->orWhere('memo', $ask->memo)))
            // Null, none paid yet, is the least to every database the shop runs on: last.
            ->orderByDesc('payment_id')->orderBy('made_at')->orderBy('id')
            ->get();
        $found = [];
        foreach ($rows as $row) {
            $transfer = new Transfer($row->transaction, $row->units, Carbon::parse($row->made_at, 'UTC')->getTimestamp(), $row->memo);
            $position = (int) $row->position;
            if ($ask->isNamedBy($transfer) || ($ask->isPaidBy($transfer) && !$this->isAnothers($wallet, $transfer, $position, $payment))) {
                $found[] = [$transfer, $position];
            }
        }

        return $found;
    }

    /**
     * Whether the transfer paid another payment than `$payment`, or is what another asks: with its memo, or with none and
     * of its amount.
     */
    public function isAnothers(ChainWallet $wallet, Transfer $transfer, int $position, int $payment): bool
    {
        if ($this->transfer($wallet, $transfer, $position)->where('payment_id', '!=', $payment)->exists()) {
            return true;
        }
        $at = self::moment($transfer->at);
        [$by, $its] = $transfer->memo === null ? ['units', $transfer->units] : ['memo', $transfer->memo];

        return $this->db->table('chain_asks')->where('wallet_id', $wallet->id)->where('payment_id', '!=', $payment)
            ->where('opened_at', '<=', $at)->where('until', '>=', $at)
            ->where($by, $its)
            ->pluck($by)->containsStrict($its);
    }

    /**
     * The payments of shop `$bot` on the network that a transfer came for and nobody was told of: one with their memo, or
     * with none and of their amount, made while it was theirs, that paid no payment and that support was not told of for
     * this one (tell()) — for a payment nobody asks about any more, or one paid already. And those whose transfer was begun
     * with and never finished (unfinished()). Only while the payment's wallet is read for it (awaited()): one the network's
     * record never bears out would be asked about for ever.
     *
     * @return list<int>
     */
    public function owed(string $network, int $bot): array
    {
        $over = now()->subSeconds(self::SPARE);
        $wallets = ChainWallet::query()->where('network', $network)->pluck('id')->all();
        $from = $this->db->table('chain_asks')->whereIn('wallet_id', $wallets)->where('bot_id', $bot)->where('until', '>', $over)->min('opened_at');
        if ($from === null) {
            return [];
        }
        $untold = $told = [];
        foreach (['memo', 'units'] as $by) {
            // One query each: either has a unique index of its own. By its amount only what carries no memo.
            $rows = $this->db->table('chain_transfers')
                ->join('chain_asks', static fn(JoinClause $its) => $its->on('chain_asks.wallet_id', '=', 'chain_transfers.wallet_id')
                    ->on("chain_asks.{$by}", '=', "chain_transfers.{$by}")
                    ->on('chain_asks.opened_at', '<=', 'chain_transfers.made_at')
                    ->on('chain_asks.until', '>=', 'chain_transfers.made_at'))
                ->whereIn('chain_transfers.wallet_id', $wallets)->whereNull('chain_transfers.payment_id')->where('chain_transfers.made_at', '>=', $from)
                ->when($by === 'units', static fn(Builder $plain) => $plain->whereNull('chain_transfers.memo'))
                ->where('chain_asks.bot_id', $bot)->where('chain_asks.until', '>', $over)
                ->orderBy('chain_transfers.id')
                ->get(["chain_transfers.{$by} as came", "chain_asks.{$by} as asked", 'chain_asks.payment_id', 'chain_transfers.held_payment_id']);
            foreach ($rows as $row) {
                if ($row->came === $row->asked) {
                    (int) $row->held_payment_id === (int) $row->payment_id ? $told[] = (int) $row->payment_id : $untold[] = (int) $row->payment_id;
                }
            }
        }

        return array_values(array_unique([...$untold, ...$this->unfinished($wallets, $bot, $over, $told)]));
    }

    /**
     * The payments of shop `$bot` still unpaid that a transfer was marked for before what was to follow was cut short — the
     * process died, the database went —: taken for one (claim()) that was not settled, nor held with support told of it;
     * or, of those in `$told`, written down as told to support (tell()) for one that is not held. No look for what is free
     * and untold finds either again.
     *
     * @param list<int> $wallets
     * @param list<int> $told
     * @return list<int>
     */
    private function unfinished(array $wallets, int $bot, Carbon $over, array $told): array
    {
        $unpaid = fn(): Builder => $this->db->table('payments')->whereIn('payments.status', array_column(PaymentStatus::awaitingGateway(), 'value'));
        $taken = $unpaid()
            ->join('chain_asks', 'chain_asks.payment_id', '=', 'payments.id')
            ->join('chain_transfers', static fn(JoinClause $its) => $its->on('chain_transfers.wallet_id', '=', 'chain_asks.wallet_id')->on('chain_transfers.payment_id', '=', 'chain_asks.payment_id'))
            ->whereIn('chain_asks.wallet_id', $wallets)->where('chain_asks.bot_id', $bot)->where('chain_asks.until', '>', $over)
            ->where(static fn(Builder $untold) => $untold->whereNull('chain_transfers.held_payment_id')->orWhereColumn('chain_transfers.held_payment_id', '!=', 'chain_asks.payment_id'))
            ->pluck('payments.id')->all();
        $unheld = $told === [] ? [] : $unpaid()->whereIn('payments.id', $told)->whereNull('payments.invoice->held')->pluck('payments.id')->all();

        return array_map(intval(...), [...$taken, ...$unheld]);
    }

    /**
     * Wallets of the network that shop `$bot`'s payments still have an amount at and that were not read since `$before` (a
     * Unix time), WALLETS_MOST at most, in no order: one nobody can read keeps none of the others waiting. The method's
     * address of today among them or not: money comes to the one a payment was shown.
     *
     * @return list<ChainWallet>
     */
    public function awaited(string $network, int $bot, int $before): array
    {
        return array_values(ChainWallet::query()->where('network', $network)
            ->whereIn('id', $this->db->table('chain_asks')->select('wallet_id')->where('bot_id', $bot)->where('until', '>', now()->subSeconds(self::SPARE)))
            ->where(static fn($unread) => $unread->whereNull('read_at')->orWhere('read_at', '<=', self::moment($before))->orWhere('read_at', '>', now()))
            ->get()->shuffle()->take(self::WALLETS_MOST)->all());
    }

    /**
     * Writes down that support is told of a transfer kept, for `$payment`: once, in one conditional update, never over
     * another payment's. That other, which support was told of it for before and may have given the same money; null for
     * none.
     */
    public function tell(ChainWallet $wallet, Transfer $transfer, int $position, int $payment): ?int
    {
        $told = $this->mark($wallet, $transfer, $position, static fn(Builder $first) => $first->whereNull('held_payment_id')->orWhere('held_payment_id', $payment), ['held_payment_id' => $payment]);

        return $told ? null : $this->heldFirst($wallet, $transfer, $position);
    }

    /**
     * tell(), for one call alone: true for the one that writes it down — of two at once, and of all after —, over the
     * payment support was told of it for before (`$first`, read by heldFirst(); null for none), which its caller says. Only
     * for the payment whose own the transfer is: it stands in the other's place from then on, or arrived() would name it
     * for as long as its amount is kept.
     */
    public function tellOnce(ChainWallet $wallet, Transfer $transfer, int $position, int $payment, ?int $first): bool
    {
        return $first !== $payment
            && $this->mark($wallet, $transfer, $position, static fn(Builder $as) => $as->where('held_payment_id', $first), ['held_payment_id' => $payment]);
    }

    /** The payment support was told of the transfer for, before any told of it now; null for none. */
    public function heldFirst(ChainWallet $wallet, Transfer $transfer, int $position): ?int
    {
        $held = $this->transfer($wallet, $transfer, $position)->value('held_payment_id');

        return $held === null ? null : (int) $held;
    }

    /**
     * When each transaction named on the payment was last asked about (`at`), and when it last came to nothing for it
     * (`nothing`: 0 for never, FOR_GOOD for one not asked about again) — the network not knowing it at all, as it was asked
     * last (`unknown`: 0 for any other answer, or none) —, by its id, in Unix times: they are asked about in turn, the
     * longest unasked first, where one ask may not ask of all. None once its amount is free again.
     *
     * @return array<string, array{at: int, nothing: int, unknown: int}>
     */
    public function looked(ChainWallet $wallet, int $payment): array
    {
        $kept = $this->db->table('chain_asks')->where('wallet_id', $wallet->id)->where('payment_id', $payment)->orderBy('id')->value('looked');
        $looked = [];
        foreach (is_string($kept) ? (array) json_decode($kept, true) : [] as $id => $times) {
            if (is_int($times['at'] ?? null) && is_int($times['nothing'] ?? null)) {
                $looked[(string) $id] = ['at' => $times['at'], 'nothing' => $times['nothing'], 'unknown' => is_int($times['unknown'] ?? null) ? $times['unknown'] : 0];
            }
        }

        return $looked;
    }

    /** @param array<string, array{at: int, nothing: int, unknown: int}> $looked Those named on the payment now alone */
    public function keepLooked(ChainWallet $wallet, int $payment, array $looked): void
    {
        $this->db->table('chain_asks')->where('wallet_id', $wallet->id)->where('payment_id', $payment)->update(['looked' => json_encode((object) $looked, JSON_THROW_ON_ERROR)]);
    }

    /** Whether the transfer paid `$payment` already. */
    public function hasPaid(ChainWallet $wallet, Transfer $transfer, int $position, int $payment): bool
    {
        return $this->transfer($wallet, $transfer, $position)->where('payment_id', $payment)->exists();
    }

    /**
     * Takes a transfer kept for `$payment`, in one conditional update: true for the payment that took it, now or before —
     * its settling may be tried again —, false for every other.
     */
    public function claim(ChainWallet $wallet, Transfer $transfer, int $position, int $payment): bool
    {
        return $this->mark($wallet, $transfer, $position, static fn(Builder $free) => $free->whereNull('payment_id')->orWhere('payment_id', $payment), ['payment_id' => $payment]);
    }

    /**
     * Writes `$values` on a transfer kept, if it is still as `$as` asks, in one update: whether it did. Found by a plain
     * read and written by its id alone, so every such write locks the row before any index of it: an update that finds the
     * row by itself may be led there by the index claim() moves the row in, and the two wait for each other. Not tried
     * again here: it may be a part of its caller's transaction, which a deadlock undoes whole.
     *
     * @param \Closure(Builder): mixed $as
     * @param array<string, int> $values
     * @throws GatewayUnavailableException the database gave way to another write all the same: nothing was written
     */
    private function mark(ChainWallet $wallet, Transfer $transfer, int $position, \Closure $as, array $values): bool
    {
        $id = $this->transfer($wallet, $transfer, $position)->value('id');
        if ($id === null) {
            return false;
        }
        try {
            return $this->db->table('chain_transfers')->where('id', $id)->where($as)->update($values) === 1;
        } catch (\PDOException $e) {
            throw Refused::crossed($e) ? new GatewayUnavailableException("Transaction {$transfer->transaction} was being written down by another ask at the same moment: the next ask goes on", $e) : $e;
        }
    }

    private function transfer(ChainWallet $wallet, Transfer $transfer, int $position): Builder
    {
        return $this->db->table('chain_transfers')->where([
            'wallet_id' => $wallet->id,
            'transaction' => $transfer->transaction,
            'units' => $transfer->units,
            'position' => $position,
        ]);
    }

    /** Frees the wallet's amounts whose time is over. Read plainly, then deleted by their ids: a delete that finds nothing locks. */
    private function release(ChainWallet $wallet): void
    {
        $over = $this->db->table('chain_asks')->where('wallet_id', $wallet->id)->where('until', '<', now()->subSeconds(self::SPARE))->limit(self::CHUNK)->pluck('id')->all();
        if ($over !== []) {
            $this->db->table('chain_asks')->whereIn('id', $over)->delete();
        }
    }

    /**
     * Frees what is kept for another payment of `$payment`'s number, used again (after a shop's restore, on a database that
     * counts on from its last row): one a transfer paid already, as a payment being opened never was, or of another shop or
     * customer. That one's transfer would pay this one, and its own late money be found for nobody.
     */
    private function releaseReused(ChainWallet $wallet, int $payment, int $bot, int $user): void
    {
        $spent = $this->db->table('chain_transfers')->where('wallet_id', $wallet->id)->where('payment_id', $payment)->exists();
        $anothers = $this->db->table('chain_asks')->where('wallet_id', $wallet->id)->where('payment_id', $payment)
            ->when(!$spent, static fn(Builder $asks) => $asks->where(static fn(Builder $asks) => $asks->where('bot_id', '!=', $bot)->orWhere('user_id', '!=', $user)))
            ->pluck('id')->all();
        if ($anothers !== []) {
            $this->db->table('chain_asks')->whereIn('id', $anothers)->delete();
        }
    }

    /** Drops the wallet's oldest transfers that paid nothing: spam comes to every address. */
    private function forgetOld(ChainWallet $wallet): void
    {
        $old = $this->db->table('chain_transfers')->where('wallet_id', $wallet->id)->where('made_at', '<', now()->subDays(self::KEPT_DAYS))->whereNull('payment_id')->limit(self::CHUNK)->pluck('id')->all();
        if ($old !== []) {
            $this->db->table('chain_transfers')->whereIn('id', $old)->delete();
        }
    }

    /**
     * A part of `$digits` digits not among those taken, nor of an amount that came (`$came`: cameAt()'s), one of the first
     * digits alone while there is one; when all that are free came, the one that did longest ago. Null for none free.
     *
     * @param array<array-key, mixed> $taken
     * @param array<int, string> $came
     */
    private static function freeTail(array $taken, array $came, int $digits): ?int
    {
        $taken = array_flip(array_map(intval(...), $taken));
        $free = [];
        for ($shown = min(self::TAIL_DIGITS_FIRST, $digits); $shown <= $digits; $shown++) {
            $step = 10 ** ($digits - $shown);
            $free = array_values(array_filter(range($step, 10 ** $digits - $step, $step), static fn(int $tail): bool => !isset($taken[$tail])));
            $new = array_values(array_filter($free, static fn(int $tail): bool => !isset($came[$tail])));
            if ($new !== []) {
                return $new[random_int(0, count($new) - 1)];
            }
        }
        usort($free, static fn(int $a, int $b): int => $came[$a] <=> $came[$b]);

        return $free[0] ?? null;
    }

    private static function moment(int $at): Carbon
    {
        return Carbon::createFromTimestamp($at, 'UTC');
    }

    /** The later of what is kept and `$at`. */
    private static function later(?Carbon $kept, int $at): Carbon
    {
        return $kept !== null && $kept->getTimestamp() > $at ? $kept : self::moment($at);
    }
}
