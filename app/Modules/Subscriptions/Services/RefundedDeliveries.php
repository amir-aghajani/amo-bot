<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Modules\Auth\Actor;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\RefundedOrders;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Providers\Exceptions\PanelFailedException;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Database\Eloquent\ModelNotFoundException;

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
 * refusal leaves everything as it was, the money unrefunded; a service already gone has nothing to take back.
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

    public function __construct(
        private readonly SubscriptionActions $actions,
        private readonly ProviderRegistry $providers,
    ) {}

    public function takeBack(Order $order, Actor $actor): ?string
    {
        $service = self::serviceOf($order);
        if ($service === null) {
            return null;
        }
        if ((int) $service->user_id !== (int) $order->user_id) {
            throw RefundRefusedException::serviceChangedHands();
        }
        if ($this->packaged($order, $service)) {
            throw new RefundRefusedException(self::PACKAGE);
        }

        $purchase = $order->type === OrderType::Purchase;
        try {
            if ($purchase) {
                return $this->remove($order, $service, $actor);
            }

            return $this->actions->takeBack($order, $service, $actor) ? $service->remote_name : null;
        } catch (PanelFailedException $e) {
            throw RefundRefusedException::servicePanel($e->getMessage(), $purchase);
        } catch (ServiceChangedHandsException) {
            // Handed on while the refund waited for the service.
            throw RefundRefusedException::serviceChangedHands();
        } catch (ModelNotFoundException) {
            return null; // Deleted meanwhile.
        }
    }

    /** PACKAGE for a renewal or an extra of a service on a server that sells fixed packages; null for any other order. */
    public function refusal(Order $order): ?string
    {
        $service = $order->type === OrderType::Purchase ? null : self::serviceOf($order);

        return $service !== null && $this->packaged($order, $service) ? self::PACKAGE : null;
    }

    /** The service a customer's order of their own gave something; null for another order, or one whose service is gone. */
    private static function serviceOf(Order $order): ?Subscription
    {
        return $order->subscription_id !== null && $order->type->forThemselves() ? Subscription::query()->find($order->subscription_id) : null;
    }

    /** Whether the order is a renewal or an extra of a service on a server that sells fixed packages (PACKAGE). */
    private function packaged(Order $order, Subscription $service): bool
    {
        return $order->type !== OrderType::Purchase && $this->providers->sellsPackages($service->server);
    }

    /** The purchase's service removed; its panel name. */
    private function remove(Order $order, Subscription $service, Actor $actor): string
    {
        $other = SubscriptionActions::orderHolding($service, self::HOLDING, except: $order);
        $holding = $other === null ? null : Order::query()->find($other);
        if ($holding !== null) {
            throw RefundRefusedException::serviceInUse($holding);
        }
        $this->actions->delete($service, $actor, null, leavePanel: false, refunded: $order);

        return $service->remote_name;
    }
}
