<?php

declare(strict_types=1);

namespace App\Modules\Rewards\DTO;

use App\Modules\Catalog\DTO\Package;
use App\Modules\Rewards\Enums\GiftKind;

/**
 * The gifts an order gets if it is made now (Services\GiftPromises): what its checkout shows and, made, it keeps
 * (Services\OrderGifts::keep()). One value for every door — the bot, the mini app, the website, support's orders, an
 * automatic renewal.
 */
final readonly class GiftPromise
{
    /** @param list<GiftDeal> $deals Each offer that holds, in the shop's order */
    public function __construct(public array $deals = []) {}

    public static function none(): self
    {
        return new self();
    }

    public function isEmpty(): bool
    {
        return $this->deals === [];
    }

    /**
     * The offers of it with a cap, or those without one, by id.
     *
     * @return list<int>
     */
    public function offerIds(bool $capped): array
    {
        $ids = array_map(static fn(GiftDeal $deal): int => $deal->offerId, array_filter($this->deals, static fn(GiftDeal $deal): bool => $deal->capped === $capped));
        sort($ids);

        return $ids;
    }

    /**
     * What was shown, in eight letters: the offers — for a first purchase, until when — and every gift of each as it came
     * to. Not which was picked, which the customer says apart, nor what no checkout shows: what a gift costs the shop,
     * and its weight in a lucky box's draw. A checkout sends it back with the order (GiftAsk::$seen), so an offer that
     * changed, ended or was used up since is told before anything is paid (GiftsChangedException).
     */
    public function key(): string
    {
        $shown = array_map(static fn(GiftDeal $deal): array => [
            $deal->offerId,
            $deal->mode->value,
            $deal->firstOnly,
            $deal->endsAt?->getTimestamp(),
            array_map(static fn(GiftLine $line): array => array_diff_key($line->columns(), ['worth' => true]), $deal->lines),
        ], $this->deals);

        return substr(sha1(json_encode($shown, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 0, 8);
    }

    /**
     * Every gift known to be the order's (GiftDeal::certain()), a lucky box's left out.
     *
     * @return list<GiftLine>
     */
    public function certain(): array
    {
        return array_merge(...array_map(static fn(GiftDeal $deal): array => $deal->certain(), $this->deals));
    }

    /** The package with the days, traffic and devices surely the order's: what its service gets, as a preview says it. */
    public function added(Package $package): Package
    {
        return $package->plus(...array_values(self::terms($this->certain())));
    }

    /**
     * What the gifts add to a service's terms, together.
     *
     * @param iterable<GiftLine> $lines
     * @return array{days: int, bytes: int, devices: int}
     */
    public static function terms(iterable $lines): array
    {
        $terms = ['days' => 0, 'bytes' => 0, 'devices' => 0];
        foreach ($lines as $line) {
            match ($line->kind) {
                GiftKind::Days => $terms['days'] += $line->count(),
                GiftKind::Traffic => $terms['bytes'] += (int) $line->bytes,
                GiftKind::Devices => $terms['devices'] += $line->count(),
                default => null,
            };
        }

        return $terms;
    }
}
