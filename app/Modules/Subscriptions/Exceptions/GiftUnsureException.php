<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Exceptions;

use App\Modules\Subscriptions\Models\Subscription;

/**
 * A gift of days or traffic was sent to the service's panel and nobody can say whether it took it: it must be neither
 * given again nor taken for not given. It is kept (Services\KeptGifts) for a later look on the panel. On a panel that
 * sells packages (`$looks` false) there is nothing to look for: support sees to it.
 */
final class GiftUnsureException extends \RuntimeException
{
    public function __construct(
        public readonly Subscription $subscription,
        public readonly bool $looks,
        \Throwable $why,
    ) {
        parent::__construct("Nobody can say whether subscription #{$subscription->id} was given its gift: {$why->getMessage()}", 0, $why);
    }
}
