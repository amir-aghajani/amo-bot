<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Orders\Models\Order;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;

/**
 * «هدیه همراه خرید» as rows: an offer with its gifts, and what an order was promised of it — written straight, for a test
 * of what is read of them rather than of who promises and gives them.
 */
trait GiftRows
{
    /**
     * An offer of every plan's purchase with these gifts in order (five days when none is said).
     *
     * @param list<array<string, mixed>> $items Each a GiftItem's columns
     * @param array<string, mixed> $overrides The offer's
     */
    protected function giftOfferRow(string $name = 'هدیه نوروز', array $items = [], array $overrides = []): GiftOffer
    {
        $offer = GiftOffer::query()->create($overrides + ['name' => $name]);
        foreach ($items === [] ? [['kind' => GiftKind::Days, 'amount' => '5']] : $items as $sort => $item) {
            GiftItem::query()->create($item + ['gift_offer_id' => $offer->id, 'sort' => $sort]);
        }

        return $offer->load('items');
    }

    /**
     * What the order was promised of a gift of the offer, in that status — given now, when given. `$columns` are the
     * row's own: what the gift came to (a wallet gift's Toman and worth are its item's unless said).
     *
     * @param array<string, mixed> $columns
     */
    protected function orderGiftRow(Order $order, ?GiftItem $item, OrderGiftStatus $status = OrderGiftStatus::Given, array $columns = [], ?GiftOffer $offer = null): OrderGift
    {
        $offer ??= $item?->offer()->first();

        return OrderGift::query()->create($columns + [
            'order_id' => $order->id,
            'gift_offer_id' => $offer?->id,
            'gift_item_id' => $item?->id,
            'offer_name' => $offer->name ?? 'هدیه نوروز',
            'mode' => $offer->mode ?? GiftMode::All,
            'kind' => $item?->kind,
            'amount' => $item?->kind === GiftKind::Traffic ? null : $item?->amount,
            'worth' => $item?->kind === GiftKind::Wallet ? $item->amount : null,
            'plan_id' => $item?->plan_id,
            'status' => $status,
            'given_at' => $status === OrderGiftStatus::Given || $status === OrderGiftStatus::TakenBack ? now() : null,
        ]);
    }
}
