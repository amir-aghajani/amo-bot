<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Modules\Auth\Actor;
use App\Modules\Metering\MeteredGates;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\RefundedOrders;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Exceptions\PanelFailedException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rewards\Services\GiftRefunds;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * A refund takes back what its delivered order gave a service, before the money goes back, without a message of its own
 * (the refund's says it):
 * - a purchase takes its service with it — the client off its panel and the service off the shop, through the services
 *   screen's own delete (SubscriptionActions: its rules for who deletes and how often) — refused while another order of
 *   the service is paid or still open (a renewal, an extra: removing the service would take what it paid for);
 * - a renewal or an extra takes back its term, traffic and devices (ProvisioningService::undo(), once), its client left
 *   switched on or off as it is — named in the refund's message only when something was taken: nothing is once it is no
 *   longer on the service (devices gone with their period, a part a later renewal started afresh).
 * Refused while the panel fails, for a service handed to another customer since (a transfer: nothing of theirs
 * goes for the buyer's refund; an account merged into another moves its orders with its services, so stays the
 * buyer's), and for a renewal or an extra on a server that sells fixed packages, whose panel takes nothing back. A
 * refusal leaves everything as it was, the money unrefunded; a service already gone has nothing to take back, and
 * neither has a renewal a newer one replaced (`replaced_by`: that one took it off the service, ProvisioningService::
 * renew()) — its refund is the money alone, whatever the service is now, nothing of it asked or held. A month's usage
 * order («پرداخت به ازای مصرف», OrderType::Usage) is never refunded: the wallet paid it as its services were used
 * (MeteredGates::USAGE_REFUND) — the purchase of a metered service is, taking it with it (its last usage charged first).
 * An order whose delivery failed gave nothing — unless its panel has it all the same: that one is delivered first
 * (undelivered()).
 *
 * The free services the order came with («هدیه همراه خرید») go with it, whatever became of its own service: each deleted
 * and its own order refunded, once every refusal the shop can see is behind — one paid for since, or handed to another
 * customer, stands (GiftRefunds). They go before the order's own service: a panel failing half way leaves the customer
 * what they paid for, and refunding again takes up where it stopped.
 */
final class RefundedDeliveries implements RefundedOrders
{
    /** Another order of the service that holds it: paid and not given back, or still open. */
    private const HOLDING = [OrderStatus::Pending->value, ...Order::KEPT];

    /**
     * A renewal or an extra on a server that sells fixed packages (Capabilities::$packages): what the panel sold stays
     * sold. Deleted, the service has nothing left to take back, so the refund goes through in full.
     */
    public const PACKAGE = 'این سرور پکیجی است؛ تمدید یا افزودنی روی آن پس گرفته نمی‌شود و چیزی بازپرداخت نشد. سرویس را در صفحه اشتراک‌ها حذف کنید و دوباره بازپرداخت کنید، یا مبلغ را دستی به کیف پول مشتری اضافه کنید.';

    /**
     * A renewal onto an unlimited plan whose refund would put the traffic limit it ended back on a service that lives now
     * where the panel holds no client to one (Capabilities::$quota): restoresLimit(), and ProvisioningService::undo() again
     * by the panel's word.
     */
    public const NO_QUOTA = 'این تمدید سرویس را از حجم‌دار به نامحدود برده است و پس گرفتنش حجم قبلی را برمی‌گرداند، ولی پنل این سرور حجم را محدود نمی‌کند؛ چیزی بازپرداخت نشد. سرویس را به سرور دیگری منتقل کنید و دوباره بازپرداخت کنید، یا مبلغ را دستی به کیف پول مشتری اضافه کنید.';

    /**
     * A renewal or an extra whose delivery failed though the panel has what it gives (undelivered()): refunded so, its
     * customer would keep it for nothing. Delivered first — nothing is given twice —, its refund takes it back.
     */
    public const HELD = 'تحویل این سفارش ناموفق مانده است، ولی زمان، حجم یا تعداد کاربر آن روی پنل به سرویس اضافه شده است؛ چیزی بازپرداخت نشد. اول «تلاش دوباره برای تحویل» را بزنید تا تحویل ثبت شود، بعد دوباره بازپرداخت کنید تا از سرویس پس گرفته شود.';

    /**
     * HELD for a renewal on a service support switched off, whose retry is refused while it is off (ProvisioningService::
     * renew()): switching it on delivers the order by itself.
     */
    public const HELD_OFF = 'تحویل این تمدید ناموفق مانده است، ولی زمان و حجم آن روی پنل به سرویس اضافه شده است؛ چیزی بازپرداخت نشد. سرویس خاموش است و تمدیدش تا روشن نشود تحویل نمی‌شود. اول سرویس را روشن کنید تا تحویل ثبت شود، بعد دوباره بازپرداخت کنید تا از سرویس پس گرفته شود. بعد از آن می‌توانید سرویس را دوباره خاموش کنید.';

    /** The note on a free service's own payment, refunded with the order it came with. */
    public const GIFT_NOTE = 'با بازپرداخت سفارش #%d که این سرویس هدیه‌اش بود';

    public function __construct(
        private readonly SubscriptionActions $actions,
        private readonly ProviderRegistry $providers,
        private readonly GiftRefunds $gifts,
        private readonly PaymentService $payments,
        private readonly ProvisioningService $provisioning,
        private readonly LoggerInterface $logger,
    ) {}

    public function takeBack(Order $order, Actor $actor): ?string
    {
        if ($order->type === OrderType::Usage) {
            throw new RefundRefusedException(MeteredGates::USAGE_REFUND);
        }
        $purchase = $order->type === OrderType::Purchase;
        $service = $order->replaced_by !== null ? null : self::serviceOf($order);
        if ($service !== null) {
            if ((int) $service->user_id !== (int) $order->user_id) {
                // Read before their account was merged into another, which took both along.
                $order->belongsNow();
            }
            if ((int) $service->user_id !== (int) $order->user_id) {
                throw RefundRefusedException::serviceChangedHands();
            }
            // Before the order's gifts go: a refund refused takes nothing.
            $untakable = $this->untakable($order, $service);
            if ($untakable !== null) {
                throw new RefundRefusedException($untakable);
            }
            if ($purchase) {
                self::unlessInUse($order, $service);
            }
        }
        $this->takeGifts($order, $actor);
        if ($service === null) {
            return null;
        }

        try {
            if ($purchase) {
                $this->actions->delete($service, $actor, null, leavePanel: false, refunded: $order);

                return $service->remote_name;
            }

            return $this->actions->takeBack($order, $service, $actor) ? $service->remote_name : null;
        } catch (PanelFailedException $e) {
            throw RefundRefusedException::servicePanel(self::panelWords($e), $purchase, self::maybeDone($e));
        } catch (ServiceChangedHandsException) {
            // Handed on while the refund waited for the service.
            throw RefundRefusedException::serviceChangedHands();
        } catch (ModelNotFoundException) {
            return null; // Deleted meanwhile.
        }
    }

    /**
     * PACKAGE for a renewal or an extra of a service on a server that sells fixed packages, NO_QUOTA for a renewal whose
     * take-back would put a traffic limit where none is held, MeteredGates::USAGE_REFUND for a month's usage; null for any
     * other order — a renewal replaced among them (takeBack()).
     */
    public function refusal(Order $order): ?string
    {
        if ($order->type === OrderType::Usage) {
            return MeteredGates::USAGE_REFUND;
        }
        $service = $order->type === OrderType::Purchase || $order->replaced_by !== null ? null : self::serviceOf($order);

        return $service === null ? null : $this->untakable($order, $service);
    }

    /**
     * HELD — HELD_OFF for a renewal on a service support switched off — for a failed renewal or extra whose service's
     * panel, asked now, has what it was to give (ProvisioningService::hasUndelivered()). A panel that cannot say never
     * keeps the money from its customer: null, and the log says that nobody could ask it — nor the one a rescue took the
     * service off, whose terms may have come along (ProvisioningService::maybeCameAlong()).
     */
    public function undelivered(Order $order): ?string
    {
        try {
            if ($this->provisioning->hasUndelivered($order)) {
                return $order->type === OrderType::Renewal && $order->subscription?->status === SubscriptionStatus::Disabled ? self::HELD_OFF : self::HELD;
            }
            if (ProvisioningService::maybeCameAlong($order)) {
                $this->logger->warning('The refund of failed order {order} goes on though subscription {id} was moved off its panel unasked; the service may have come along with what was paid for: compare its traffic, its end and its devices', ['order' => $order->id, 'id' => $order->subscription_id]);
            }

            return null;
        } catch (ProviderException $e) {
            $this->logger->warning('The refund of failed order {order} goes on though the panel of subscription {id} could not be asked; that panel may hold what was paid for: {message}', ['order' => $order->id, 'id' => $order->subscription_id, 'message' => $e->getMessage()]);

            return null;
        }
    }

    /** Whether the panel may have done what it failed all the same (ProviderException::mayHaveBeenDone()). */
    private static function maybeDone(PanelFailedException $e): bool
    {
        $why = $e->getPrevious();

        return $why instanceof ProviderException && $why->mayHaveBeenDone();
    }

    /** The panel's failure alone: that it may have been done, which a delete's says after it, is the refusal's to say. */
    private static function panelWords(PanelFailedException $e): string
    {
        return str_replace(' ' . SubscriptionActions::MAYBE_DONE, '', $e->getMessage());
    }

    /** The service a customer's order of their own gave something; null for another order, or one whose service is gone. */
    private static function serviceOf(Order $order): ?Subscription
    {
        return $order->subscription_id !== null && $order->type->forThemselves() ? Subscription::query()->find($order->subscription_id) : null;
    }

    /** Why what the order gave its service cannot be taken back where the service lives now: PACKAGE or NO_QUOTA; null when it can. */
    private function untakable(Order $order, Subscription $service): ?string
    {
        return match (true) {
            $order->type === OrderType::Purchase => null,
            $this->providers->sellsPackages($service->server) => self::PACKAGE,
            $this->restoresLimit($order, $service) => self::NO_QUOTA,
            default => null,
        };
    }

    /**
     * Whether taking the renewal back would put the traffic limit it ended (`quota_was`) back on an unlimited service whose
     * panel holds no client to one: as the take-back works it out (TakeBacks::undone()), by the service's row — nothing
     * written.
     */
    private function restoresLimit(Order $order, Subscription $service): bool
    {
        return $order->quota_was !== null && $order->taken_back_at === null && $service->traffic_limit_bytes === 0 && !$this->providers->holdsQuota($service->server)
            && TakeBacks::undone($order, $service, TakeBacks::later($order, $service))[0]->totalBytes > 0;
    }

    /** @throws RefundRefusedException another order of the purchase's service is paid or still open */
    private static function unlessInUse(Order $order, Subscription $service): void
    {
        $other = SubscriptionActions::orderHolding($service, self::HOLDING, except: $order);
        $holding = $other === null ? null : Order::query()->find($other);
        if ($holding !== null) {
            throw RefundRefusedException::serviceInUse($holding);
        }
    }

    /**
     * The free services the order's gifts gave that do not stand, each deleted with its own order refunded; one not paid
     * yet, or cancelled, is left to the refund's transaction (GiftRefunds::takeBack()). Every refusal the shop itself can
     * see comes before the first is touched.
     */
    private function takeGifts(Order $order, Actor $actor): void
    {
        $taken = [];
        foreach ($this->gifts->quote($order)->services() as $item) {
            $free = Order::query()->find($item->gift->gift_order_id);
            if ($item->stands !== null || $free === null || !in_array($free->status->value, Order::KEPT, true)) {
                continue;
            }
            if ($free->status === OrderStatus::Paid || $free->status === OrderStatus::Processing) {
                throw RefundRefusedException::giftRunning($free->id);
            }
            $open = $free->subscription === null ? null : SubscriptionActions::orderHolding($free->subscription, Order::OPEN, except: $free);
            $holding = $open === null ? null : Order::query()->find($open);
            if ($holding !== null) {
                throw RefundRefusedException::giftInUse($holding);
            }
            $taken[] = $free;
        }
        foreach ($taken as $free) {
            if ($free->subscription !== null) {
                try {
                    $this->actions->delete($free->subscription, $actor, null, leavePanel: false, refunded: $free);
                } catch (PanelFailedException $e) {
                    throw RefundRefusedException::giftPanel($free->subscription->remote_name, self::panelWords($e), self::maybeDone($e));
                } catch (ModelNotFoundException) {
                    // Deleted meanwhile: its order is refunded all the same.
                }
            }
            $payment = $free->paidBy();
            if ($payment !== null) {
                $this->payments->refund($payment, $actor->name(), sprintf(self::GIFT_NOTE, $order->id));
            }
        }
    }
}
