<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Drivers\Chain\Look;
use App\Modules\Payments\Drivers\Chain\LookState;
use App\Modules\Payments\Drivers\Chain\Network;
use App\Modules\Payments\Drivers\Chain\Reading;
use App\Modules\Payments\Drivers\Chain\ReadTime;
use App\Modules\Payments\Drivers\Chain\Start;
use App\Modules\Payments\Drivers\Chain\Transfer;
use App\Modules\Payments\Drivers\Chain\Wallet;
use App\Modules\Payments\Enums\GatewayRefusal;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Rates\Enums\Currency;

/**
 * A blockchain of no particular kind, for what every network's gateway does alike (Drivers\Chain\ChainGateway): its coin
 * is USDT of 18 decimals — past PHP's integers —, its transfers carry a memo when `$memo`, its wallet's transfers are the
 * test's own (`$transfers`, all final but the `$pending`), its cursor how many of them were read, and it may tell of a gap
 * before `$gapUntil`. Its lists are whole up to `$behind` seconds ago; `$cut` ends each read where it began, `$most` after that many. `$silent` names the
 * transactions nothing is said of when asked by their id, and `$looks` is how many it still answers for, as a network
 * asked without a key does in one ask; `$nothing` names those that are final and moved nothing to the wallet. `$broken` is
 * thrown by its reads, `$down` by all, and `$stands` told beside what a read gives (Reading::$failed); `$during` runs in the
 * middle of a read.
 */
final class FakeNetwork implements Network
{
    /** @var list<Transfer> */
    public array $transfers = [];

    public ?int $gapUntil = null;
    public int $behind = 0;
    public bool $cut = false;
    public int $most = PHP_INT_MAX;

    /** @var list<string> */
    public array $pending = [];

    /** @var list<string> */
    public array $silent = [];

    /** @var list<string> */
    public array $nothing = [];

    public ?GatewayUnavailableException $stands = null;

    /** Whether it writes an id anew each time it reads one, as no network may. */
    public bool $rewrites = false;

    public int $looks = PHP_INT_MAX;
    public ?GatewayUnavailableException $broken = null;
    public ?GatewayUnavailableException $down = null;

    /** @var (\Closure(): void)|null */
    public ?\Closure $during = null;

    /** How many times each account was asked for, and the wallets read. */
    public int $accounts = 0;
    public int $reads = 0;

    /** @var list<string> The transactions asked about */
    public array $asked = [];

    public function __construct(private readonly bool $memo = true) {}

    public function key(): string
    {
        return 'fake';
    }

    public function title(Currency $coin): string
    {
        return 'FAKE';
    }

    public function decimals(Currency $coin): int
    {
        return 18;
    }

    public function address(string $typed): string
    {
        return $typed;
    }

    public function transaction(string $pasted): ?string
    {
        return $pasted === '' ? null : $pasted . ($this->rewrites ? '0' : '');
    }

    public function hasMemo(): bool
    {
        return $this->memo;
    }

    public function link(Wallet $wallet, string $units, ?string $memo): string
    {
        return "fake:{$wallet->address}?amount={$units}&memo={$memo}";
    }

    public function account(Currency $coin, string $address): string
    {
        $this->accounts++;

        return "account-of-{$address}";
    }

    public function start(Wallet $wallet): Start
    {
        if ($this->down !== null) {
            throw $this->down;
        }

        return new Start(now()->getTimestamp(), (string) count($this->transfers));
    }

    public function read(Wallet $wallet, string $cursor, ReadTime $time): Reading
    {
        if ($wallet->account !== "account-of-{$wallet->address}") {
            throw new \LogicException('The account kept was not the one read.');
        }
        $this->reads++;
        $broken = $this->down ?? $this->broken;
        if ($broken !== null) {
            throw $broken;
        }
        $upTo = now()->getTimestamp() - $this->behind;
        if ($this->during !== null) {
            ($this->during)();
        }
        $final = 0;
        while (isset($this->transfers[$final]) && !in_array($this->transfers[$final]->transaction, $this->pending, true)) {
            $final++;
        }
        $long = $final - (int) $cursor > $this->most;
        $final = $long ? (int) $cursor + $this->most : $final;
        $listed = array_slice($this->transfers, (int) $cursor, max(0, $final - (int) $cursor));

        return new Reading($listed, $this->cut ? $cursor : (string) $final, $this->cut || $long || $this->stands !== null ? null : $upTo, $this->gapUntil, $this->stands);
    }

    public function find(Wallet $wallet, string $id): Look
    {
        if ($this->down !== null || in_array($id, $this->silent, true)) {
            throw $this->down ?? new GatewayUnavailableException("nothing is said of {$id} now");
        }
        if ($this->looks-- <= 0) {
            throw new GatewayUnavailableException("{$id} is not asked about now", refusal: GatewayRefusal::Limited);
        }
        $this->asked[] = $id;
        $moved = array_values(array_filter($this->transfers, static fn(Transfer $transfer): bool => $transfer->transaction === $id));

        return $moved === [] ? new Look(in_array($id, $this->nothing, true) ? LookState::Final : LookState::Unknown) : new Look(in_array($id, $this->pending, true) ? LookState::Pending : LookState::Final, $moved);
    }
}
