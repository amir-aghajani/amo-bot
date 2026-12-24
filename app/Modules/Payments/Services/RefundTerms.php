<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Models\Payment;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Rewards\DTO\GiftBack;
use App\Modules\Rewards\DTO\GiftsBack;
use App\Modules\Rewards\Models\Cashback;
use App\Modules\Rewards\Services\GiftRefunds;
use App\Support\Fingerprint;

/**
 * What a payment's refund would do now, named in ten characters (the row's `refund_fingerprint`): whether its order is
 * delivered — what it gave goes then —, the money that goes back and what is kept of it, its gifts, the commission taken
 * back. A confirmation sends back the one it showed, and PaymentActions::refund() refuses another: an order delivered
 * while «nothing is taken back» was being read never loses its service by that yes.
 */
final class RefundTerms
{
    /**
     * Of a payment whose order's cashback, gifts and commission are read already (a page of them: PaymentDirectory).
     */
    public static function of(Payment $payment, ?string $cashback, ?GiftsBack $gifts, ?string $commission): string
    {
        $order = $payment->order;
        $gifts ??= new GiftsBack();
        $fates = array_map(static fn(GiftBack $item): string => $item->gift->id . ':' . implode('', array_map(intval(...), [$item->given(), $item->stands === null, $item->replaced, $item->gone])), $gifts->items);

        return Fingerprint::of(implode('|', [
            $order->status->value,
            (string) $order->replaced_by,
            $payment->worth(),
            PaymentService::givesBack($payment, $cashback ?? '0', $gifts->wallet),
            $commission ?? '',
            implode(',', $fates),
        ]));
    }

    /** of(), all of it read now. */
    public static function now(Payment $payment): string
    {
        $order = $payment->order;
        $cashback = Cashback::query()->where('order_id', $order->id)->whereNull('reversed_at')->value('amount');
        $commission = ReferralService::refundTakesBack($order) ? ReferralCommission::query()->where('payment_id', $payment->id)->value('commission') : null;

        return self::of(
            $payment,
            $cashback === null ? null : (string) $cashback,
            GiftRefunds::quotes([$order->id])[$order->id] ?? null,
            $commission === null ? null : (string) $commission,
        );
    }
}
