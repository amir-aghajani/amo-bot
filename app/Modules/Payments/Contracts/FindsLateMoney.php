<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\DTO\SeenTransfer;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;

/**
 * A gateway that may learn of money for a payment the shop no longer asks about. A payment made straight on a blockchain
 * (Drivers\Chain) keeps its amount its own for two days, far past the hours the shop goes on asking about it
 * (Tasks\OnlinePaymentsTask); a transfer of that amount read from the wallet meanwhile — as another payment is asked
 * about, or by arrived() itself — would lie there unseen. So the task asks each method of such a gateway now and then
 * which payments money came for, and asks about each as it asks about any other (Services\OnlinePayments::check()): the
 * gateway's check() decides what the money is, as always — arrived() only says where to look.
 */
interface FindsLateMoney extends OnlineGateway
{
    /**
     * The longest the task lets pass between two arrived() of a method, in minutes, whatever pace the owner set for
     * asking late (Settings\ScheduleSettings): a network lists only so far back — BNB Smart Chain's public nodes a
     * little over an hour —, and what came between two looks further apart than that is never seen.
     */
    public const PACE_MOST_MINUTES = 15;

    /**
     * The payments money may have come for since the shop stopped asking about them, by their ids — of any shop: the
     * caller keeps to its own —, those whose money was taken for them and never settled among them: what was to settle it
     * was cut short; none when nothing came. Each is named until its money was dealt with. It may read its network to find
     * out.
     *
     * @return list<int>
     * @throws GatewayUnavailableException its network could not be read: nothing is known, the task asks again
     */
    public function arrived(): array;

    /**
     * What came for a payment the shop settles nothing on by itself (one held for support): the transfers that are the
     * payment's own by its amount or its memo, one taken for it before its hold and never settled among them, each
     * answered once — marked told as it is answered, never taken for the payment —, none when nothing new came. arrived()
     * names the payment no more once all of it was told. It reads no network: what arrived() read is what it knows.
     *
     * @return list<SeenTransfer>
     * @throws GatewayUnavailableException the payment keeps nothing the gateway can tell its money by; or another process
     *                                     marked the same at this very moment, and the next call goes on
     */
    public function cameFor(Payment $payment): array;
}
