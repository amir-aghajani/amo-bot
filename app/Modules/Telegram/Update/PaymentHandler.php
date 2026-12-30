<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Update;

/**
 * Handles what Telegram asks and says of a payment made in it (Update::isPayment()): no user, session or gates — the payer
 * may be nobody the shop knows.
 */
interface PaymentHandler
{
    public function handle(Update $update): void;
}
