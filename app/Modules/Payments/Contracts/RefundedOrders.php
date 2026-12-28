<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Auth\Actor;
use App\Modules\Orders\Models\Order;

/**
 * What a refund takes back of what its delivered order gave a service, before the money goes back: a purchase's service,
 * a renewal's or an extra's term and traffic, and the free services it came with (Rewards\Services\GiftRefunds). Payments
 * owns this interface and Subscriptions' RefundedDeliveries implements it, so the dependency runs one way — Payments names
 * no service (LayersTest holds it). A refusal, worded for whoever refunds, leaves the refund undone. An order never
 * delivered gave nothing, unless its panel took it without the shop knowing (undelivered()).
 */
interface RefundedOrders
{
    /**
     * Take back what the delivered order gave — the free services its gifts gave first —, as `$actor`; returns the panel
     * name of the service it was taken from (the purchase's, removed), or null when there was nothing to take back.
     *
     * @throws DomainRuleException worded for the reader: nothing taken back, nothing to refund yet
     */
    public function takeBack(Order $order, Actor $actor): ?string;

    /**
     * Why a refund of the delivered order is refused whatever happens — what it gave cannot be taken back at all —, worded
     * for whoever refunds; null when one may be tried (takeBack() may refuse it still). Every screen's refund button
     * follows it (PaymentActions::allowed()).
     */
    public function refusal(Order $order): ?string;

    /**
     * Why a refund of an order whose delivery failed is refused for now — its service has on its panel, asked now, what
     * the order was to give: it is to be delivered first, and then refunded —, worded for whoever refunds; null when there
     * is nothing of it, or the panel cannot be asked, which is logged.
     *
     * @throws DomainRuleException the service is changing at this moment: nothing to refund yet
     */
    public function undelivered(Order $order): ?string;
}
