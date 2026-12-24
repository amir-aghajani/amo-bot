<?php

declare(strict_types=1);

namespace App\Modules\Rewards\DTO;

use Illuminate\Support\Carbon;

/** What renewing a service early («تمدید زودهنگام») brings, and until when (Services\EarlyRenewals). */
final readonly class EarlyGifts
{
    public function __construct(
        /** The gifts of its early offers alone, never empty: what a renewal brings whenever it is made is left out. */
        public GiftPromise $promise,
        /** By when a renewal still gets all of them. */
        public Carbon $until,
    ) {}
}
