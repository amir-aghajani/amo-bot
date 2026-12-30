<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Rates\Enums\Currency;

/**
 * A blockchain as the Chain drivers read it: how it writes an address and a transaction's id, what it lists of a wallet's
 * incoming transfers, and what one transaction moved. It knows nothing of payments: what a transfer pays is ChainGateway's
 * to say. Only account(), start(), read() and find() call the network, through Drivers\GatewayHttp; an answer without the
 * network's own fields, a refusal or a network out of reach is a GatewayUnavailableException there, never an empty
 * answer. A Transfer it gives is always of the real coin (a token by its contract, never by its name), to the wallet, of
 * more than none.
 *
 * A wallet's row, its cursor and its transfers are the whole installation's, whichever shop's method reads them: a network
 * reads only from a source every shop trusts, and a refusal that is the method's own (its key's) says so (GatewayRefusal),
 * or it would hold up the others.
 *
 * What is kept has its limits (database/schema.php): key() 16 characters, address() and account() 128, a cursor 64, a
 * transaction's id Transfer::ID_MOST.
 */
interface Network
{
    /** What its wallets are kept under (`chain_wallets.network`): never changed. */
    public function key(): string;

    /** The network a coin is sent on, as wallets and exchanges name it to the customer: «TRON (TRC20)». */
    public function title(Currency $coin): string;

    /**
     * The decimals of a coin's base unit there, a constant of the code — more than the shop asks the coin in
     * (Currency::scale()): what tells two payments apart is below that —; null for a coin the driver does not take.
     */
    public function decimals(Currency $coin): ?int;

    /** An address as the owner typed it, in the one form it is kept, compared and shown in; null for what is none. */
    public function address(string $typed): ?string;

    /**
     * The transaction's id in what was pasted — the bare id, or an explorer's link, which is never opened —; null for none.
     * Its own answer given again is answered the same: what is kept is read by it once more.
     */
    public function transaction(string $pasted): ?string;

    /** Whether a transfer there may carry a comment: each payment is then given one of its own to be told by. */
    public function hasMemo(): bool;

    /** A link that opens a wallet with the transfer filled in; null when the network has none to count on. */
    public function link(Wallet $wallet, string $units, ?string $memo): ?string;

    /**
     * Where the network keeps the coin's transfers to `$address` (Wallet::$account), asked once and kept.
     *
     * @throws GatewayUnavailableException
     */
    public function account(Currency $coin, string $address): string;

    /**
     * Where the network is now: asked as each payment is opened, so none is shown an address the shop cannot read. Its
     * time is what a transfer must come after to pay, so where it is the newest block's, one more than two minutes old is
     * refused: a payment opened by it would be paid by somebody's transfer made before.
     *
     * @throws GatewayUnavailableException
     */
    public function start(Wallet $wallet): Start;

    /**
     * The wallet's incoming transfers past `$cursor` (Start's, or the last Reading's: the network's own text), final and
     * done ones alone, oldest first, and up to when they are all there were (Reading::$upTo). It may give again what it
     * gave before — a few minutes read twice, for what a list takes in late —: a transfer is kept once. Every transfer of
     * a transaction is in one Reading.
     *
     * No call is begun once `$time` is over: the reading is then cut short where it stands. What strangers send never
     * stops a wallet for good: a block or a row that cannot be read is stepped past, and told as a gap. Anything else
     * that cannot be read is thrown when nothing was read before it; what was read already is never lost to it, but the
     * reading cut short there — with a wallet of several lists, one of them that stands where it began is told beside what
     * the others gave (Reading::$failed).
     *
     * @throws GatewayUnavailableException
     */
    public function read(Wallet $wallet, string $cursor, ReadTime $time): Reading;

    /**
     * What transaction `$id` (transaction()'s) moved to the wallet, by the source that decides: asked about every transfer
     * before it pays, and about each id a payer or support gives. Its transfers are named and dated as read() names and
     * dates them.
     *
     * @throws GatewayUnavailableException
     */
    public function find(Wallet $wallet, string $id): Look;
}
