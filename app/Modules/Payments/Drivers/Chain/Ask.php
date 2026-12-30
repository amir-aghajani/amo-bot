<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;

/**
 * What a payment asks of the shop's wallet, as open() kept it on the payment (`payments.invoice`): the network, coin and
 * address of the day it was opened — the method's may have changed since —, the shop's ask and the exact amount reserved
 * for the payment, in base units (`asked`, `units`), its memo where the network has one, and the times. On the network's
 * clock: from when and until when a transfer may be its own (`opened`, `until`), and the payment's end (`ends`), which its
 * wallet must be read past before it is closed as unpaid, and after which a transfer pays only while it is worth the
 * payment's sum (isLate()). On the shop's: when it was opened (`asked_at`) and until when it is waited for (`ask_until`).
 */
final class Ask
{
    public function __construct(
        public readonly string $network,
        public readonly Currency $coin,
        public readonly string $address,
        public readonly string $asked,
        public readonly string $units,
        public readonly ?string $memo,
        public readonly int $opened,
        public readonly int $ends,
        public readonly int $until,
        public readonly int $askedAt,
        public readonly int $askUntil,
    ) {}

    /** The ask the payment keeps; null when it keeps none that can be read. */
    public static function of(Payment $payment): ?self
    {
        $kept = $payment->invoice ?? [];
        $text = static fn(string $key): string => is_string($kept[$key] ?? null) ? $kept[$key] : '';
        $time = static fn(string $key): int => is_int($kept[$key] ?? null) ? $kept[$key] : 0;
        $coin = Currency::tryFrom($text('coin'));
        $asked = Units::read($text('asked'));
        $units = Units::read($text('units'));
        if ($coin === null || $asked === null || $units === null || $text('address') === '' || $time('opened') === 0 || $time('ends') === 0 || $time('until') === 0) {
            return null;
        }

        return new self($text('network'), $coin, $text('address'), $asked, $units, $text('memo') === '' ? null : $text('memo'), $time('opened'), $time('ends'), $time('until'), $time('asked_at'), $time('ask_until'));
    }

    /** @return array<string, string|int|null> What of() reads back */
    public function details(): array
    {
        return [
            'network' => $this->network,
            'coin' => $this->coin->value,
            'address' => $this->address,
            'asked' => $this->asked,
            'units' => $this->units,
            'memo' => $this->memo,
            'opened' => $this->opened,
            'ends' => $this->ends,
            'until' => $this->until,
            'asked_at' => $this->askedAt,
            'ask_until' => $this->askUntil,
        ];
    }

    /**
     * Whether the transfer carries this payment's memo, made while the memo was its own: then it is this payment's,
     * whatever its amount.
     */
    public function isNamedBy(Transfer $transfer): bool
    {
        return $this->memo !== null && $transfer->memo === $this->memo && $this->isWithin($transfer);
    }

    /**
     * Whether the transfer pays it, while the amount and the memo were this payment's: carrying its memo and no less than
     * the shop's ask, or of exactly its amount and with no memo at all — one with another memo is whose that is, be it a
     * payment's of last month whose customer sends the same again.
     */
    public function isPaidBy(Transfer $transfer): bool
    {
        return $transfer->memo === null
            ? $this->isWithin($transfer) && $transfer->units === $this->units
            : $this->isNamedBy($transfer) && Units::atLeast($transfer->units, $this->asked);
    }

    /** Whether the transfer was made after the payment's own time, while its amount was kept for it still. */
    public function isLate(Transfer $transfer): bool
    {
        return $transfer->at > $this->ends;
    }

    private function isWithin(Transfer $transfer): bool
    {
        return $transfer->at >= $this->opened && $transfer->at <= $this->until;
    }
}
