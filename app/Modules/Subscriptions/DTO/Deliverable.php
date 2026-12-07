<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\DTO;

use App\Modules\Providers\Enums\Delivery;

/**
 * What a customer is handed for a service, as its server delivers it (Subscription::deliverable()): the subscription
 * link — null when the delivery has none, or the panel serves none —, and the config links — null when the delivery has
 * none or they were never read, empty when the panel gave none.
 */
final class Deliverable
{
    /**
     * @param list<string>|null $configs
     */
    public function __construct(
        public readonly Delivery $delivery,
        public readonly ?string $link,
        public readonly ?array $configs,
    ) {}

    /** Nothing to hand over: a service gone from its panel. */
    public static function none(Delivery $delivery): self
    {
        return new self($delivery, null, null);
    }
}
