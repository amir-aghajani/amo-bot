<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/**
 * An online gateway that knows a payment only under the credential it was opened with (Zibal, Zarinpal: its merchant
 * code; BitPay.ir: its API key) — asked under another, it answers it knows no such payment, which is no word that it was not
 * paid. Its open() keeps a keyed fingerprint of that credential on the payment (PRINT, Drivers\GatewayHttp::
 * fingerprint()), and a payment whose fingerprint is not the method's now is never asked with the method's credential
 * (its check()), never shown again by a checkout (GatewayRegistry::offersAgain()) and, given up on, held for support
 * rather than closed as unpaid (Services\OnlinePayments::close()). One kept without a fingerprint is asked as before.
 */
interface CredentialBound extends OnlineGateway
{
    /** The invoice key (`payments.invoice`) its open() keeps the credential's fingerprint under. */
    public const PRINT = 'credential_print';

    /**
     * The fingerprint of the credential the method has now (Drivers\GatewayHttp::fingerprint()): what its open() would keep
     * on a payment; null for none to make (no credential, or no shop key to make it with).
     */
    public function credentialPrint(): ?string;
}
