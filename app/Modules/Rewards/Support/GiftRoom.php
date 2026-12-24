<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Support;

use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\Enums\GiftKind;
use App\Support\Money;

/**
 * What one order can still be given beside what it buys: the room its plan, its server, what is paid for it and — in an
 * agent's shop — the agent's traffic leave its gifts, taken up gift by gift (take()), so all it is promised together fits.
 * Judged as the order is promised its gifts (Services\GiftPromises) and again as its delivery begins (Services\OrderGifts).
 */
final class GiftRoom
{
    /** The days its gifts take up already. */
    private int $days = 0;

    /** @var numeric-string What wallet credit may still come to, Toman: all of it together is never more than what is paid. */
    private string $toman;

    /** @var array<int, int> The traffic of the free services' plans judged, by plan id. */
    private array $services = [];

    /** @param \Closure(Plan): bool $delivers Whether a free service of the plan can be given now */
    public function __construct(
        /** What the order buys: nothing is added to what it leaves without a limit. */
        private readonly Package $package,
        /** Its panel lets the shop set a service's term and traffic: it sells no fixed packages. */
        private readonly bool $setsTerms,
        /** Its panel holds a service to a number of devices. */
        private readonly bool $limitsDevices,
        /** The most days its term takes before it would end past the last day the shop keeps. */
        private readonly int $daysMost,
        /** What the agent's pool has left once the order drew its own traffic, bytes; null in the main shop. */
        private ?int $pool,
        /** What is paid for it, Toman: an order that costs nothing earns no money, code or free service. */
        private readonly string $amount,
        private readonly \Closure $delivers,
    ) {
        $this->toman = Money::normalize($amount);
    }

    /** Whether the agent's pool covers the order itself, nothing of its gifts counted; always in the main shop. */
    public function covered(): bool
    {
        return $this->pool === null || ($this->pool >= 0 && $this->package->bytes > 0);
    }

    /**
     * The gift as the order can be given it — a wallet's credit no more than what is left of what was paid —; null when it
     * cannot. `$plan`: a free service's, null once it was deleted.
     */
    public function fit(GiftLine $line, ?Plan $plan = null): ?GiftLine
    {
        $paid = Money::isPositive($this->amount);

        return match ($line->kind) {
            GiftKind::Days => $this->setsTerms && $this->package->hours > 0 && $line->count() > 0 && $this->days + $line->count() <= $this->daysMost ? $line : null,
            GiftKind::Traffic => $this->setsTerms && $this->package->bytes > 0 && $this->draws((int) $line->bytes) ? $line : null,
            GiftKind::Devices => $this->setsTerms && $this->limitsDevices && $this->package->ipLimit > 0 && $line->count() > 0 ? $line : null,
            GiftKind::Wallet => $this->credit($line),
            GiftKind::Service => $paid && $plan !== null && $this->serves($plan) ? $line : null,
            GiftKind::Code => $paid ? $line : null,
        };
    }

    /**
     * Take up the room of a gift that fits (fit()) — of several of which one is given (a lucky box, a customer's pick), the
     * most any of them takes.
     */
    public function take(GiftLine ...$lines): void
    {
        $days = $bytes = 0;
        $toman = Money::normalize(0);
        foreach ($lines as $line) {
            match ($line->kind) {
                GiftKind::Days => $days = max($days, $line->count()),
                GiftKind::Traffic => $bytes = max($bytes, (int) $line->bytes),
                GiftKind::Service => $bytes = max($bytes, $this->services[(int) $line->planId] ?? 0),
                GiftKind::Wallet => $toman = Money::compare((string) $line->amount, $toman) > 0 ? (string) $line->amount : $toman,
                GiftKind::Devices, GiftKind::Code => null,
            };
        }
        $this->days += $days;
        $this->setAside($bytes);
        $this->toman = Money::subtract($this->toman, $toman);
    }

    /** Take so much traffic out of an agent's pool for a gift that is the order's whether or not it fits now. */
    public function setAside(int $bytes): void
    {
        $this->pool = $this->pool === null ? null : $this->pool - $bytes;
    }

    /** Whether what the order buys has no limit of what the gift adds to: nothing to add it to. */
    public function needless(GiftLine $line): bool
    {
        return match ($line->kind) {
            GiftKind::Days => $this->package->hours === 0,
            GiftKind::Traffic => $this->package->bytes === 0,
            GiftKind::Devices => $this->package->ipLimit === 0,
            GiftKind::Wallet, GiftKind::Service, GiftKind::Code => false,
        };
    }

    /** Whether so much traffic can be given: any at all — and out of an agent's pool, no more than it has left. */
    private function draws(int $bytes): bool
    {
        return $bytes > 0 && ($this->pool === null || $this->pool >= $bytes);
    }

    /** Whether a free service of the plan can be given: delivered now, its traffic the agent's to give. */
    private function serves(Plan $plan): bool
    {
        $this->services[$plan->id] = $plan->trafficBytes();

        return ($this->pool === null || $this->draws($this->services[$plan->id])) && ($this->delivers)($plan);
    }

    /** Wallet credit in whole Toman, no more than what is left of what was paid; null for nothing. */
    private function credit(GiftLine $line): ?GiftLine
    {
        $amount = Money::normalize($line->amount ?? '0');
        $credit = Money::normalize(bcadd(Money::compare($amount, $this->toman) > 0 ? $this->toman : $amount, '0', 0));
        if (!Money::isPositive($credit)) {
            return null;
        }

        return $credit === $line->amount ? $line : new GiftLine(GiftKind::Wallet, $line->itemId, $credit, weight: $line->weight, worth: $credit);
    }
}
