<?php

declare(strict_types=1);

namespace App\Modules\Orders\DTO;

use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\ManualPayment;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Support\Traffic;

/**
 * A purchase support makes by hand for a customer (Services\ManualOrders), as it was asked: a plan, or a service of
 * support's own numbers (`built`: its GB — 0 for unlimited —, days — 0 for never ending — and devices — 0 for
 * unlimited), on the server picked, named as support typed (null: by the shop's pattern), paid as `payment` says at
 * `amount` Toman (0 when free), with support's note and the name of who made it.
 */
final readonly class ManualOrder
{
    /** @param array{gb: int, days: int, devices: int}|null $built Null on a plan */
    public function __construct(
        public ?Plan $plan,
        public ?array $built,
        public Server $server,
        public ?string $clientName,
        public ManualPayment $payment,
        public int $amount,
        public ?string $note,
        public string $by,
        /** What support's screen said of gifts: those picked for the customer where an offer lets them choose, and what it showed. */
        public GiftAsk $gifts = new GiftAsk(),
        /** False: support leaves the shop's gifts out. */
        public bool $withGifts = true,
    ) {}

    /** Whether it is promised the shop's gifts for a purchase of its plan: a paid order of one, unless support leaves them out. */
    public function takesGifts(): bool
    {
        return $this->withGifts && $this->plan !== null && $this->payment !== ManualPayment::Free;
    }

    /** What it gives its service: the plan's package, or support's numbers. */
    public function package(): Package
    {
        if ($this->plan !== null) {
            return $this->plan->package();
        }
        $built = $this->built ?? throw new \LogicException('A manual order of neither a plan nor numbers of its own.');

        return Package::built($built['gb'], $built['days'], $built['devices']);
    }

    /**
     * What tells the request apart, as an order made of it keeps it: what a request made again with its key must ask again
     * (OrderService::openManual()).
     *
     * @return array<string, int|string|null>
     */
    public function shape(): array
    {
        return [
            'plan_id' => $this->plan?->id,
            'server_id' => $this->server->id,
            'traffic_bytes' => $this->built === null ? null : Traffic::bytesOfGb($this->built['gb']),
            'days' => $this->built['days'] ?? null,
            'devices' => $this->built['devices'] ?? null,
            'client_name' => $this->clientName,
            'amount' => $this->amount,
        ];
    }
}
