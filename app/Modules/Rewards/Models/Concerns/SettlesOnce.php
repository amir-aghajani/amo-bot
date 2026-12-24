<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models\Concerns;

use App\Modules\Rewards\Enums\PrizeState;

/** A prize's row made before its prize is given, its `outcome` PrizeState::Unsure until it is known what became of it. */
trait SettlesOnce
{
    /**
     * What became of the prize, and where it went: written by one conditional update, only while it is unsure, so of two
     * who settle it one does. False when it was settled already.
     */
    public function settle(?string $outcome, ?int $service = null, ?int $order = null): bool
    {
        $values = ['outcome' => $outcome] + array_filter(['subscription_id' => $service, 'order_id' => $order], static fn(?int $id): bool => $id !== null);
        if (static::query()->whereKey($this->getKey())->where('outcome', PrizeState::Unsure->value)->update($values) !== 1) {
            return false;
        }
        $this->forceFill($values)->syncOriginal();

        return true;
    }
}
