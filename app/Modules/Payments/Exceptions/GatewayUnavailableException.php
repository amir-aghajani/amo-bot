<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Enums\GatewayRefusal;
use App\Modules\Payments\Enums\UnverifiedHold;

/**
 * An online gateway could not be asked, or would not open a payment: its message is the customer's word; `detail` — what
 * the gateway said, the credential it was sent masked should it repeat it (Drivers\GatewayHttp::hide()) — is the log's. `held`: the gateway's answer did not fit the payment (another order,
 * a smaller amount — AtlasPay's underpayment its customer accepted among them), or the payment is held already, so it is
 * left for support and never settled by the shop's own asking (Services\OnlinePayments). `unverified`: a hold the shop
 * never verified — its note saying so, and whether the gateway gives the money back —; none for an answer the gateway
 * confirmed (Services\PaymentService::NOTE_HELD). `refusal`: why the gateway refused, when the owner can act on it (a
 * wrong key, an IP not allowed…) — none for one out of reach. `lost`: what a return named (or support typed) was not
 * kept on the payment and could not be asked about either — nothing will ask about it again (Services\OnlinePayments::
 * heardReturn()).
 */
final class GatewayUnavailableException extends \RuntimeException
{
    /** What the customer reads: none of the gateway's own reasons, which are the owner's. */
    public const UNAVAILABLE = 'درگاه پرداخت الان در دسترس نیست؛ کمی بعد دوباره امتحان کنید یا روش دیگری را انتخاب کنید.';

    public readonly string $detail;

    public function __construct(
        string $detail,
        ?\Throwable $previous = null,
        public readonly bool $held = false,
        public readonly ?GatewayRefusal $refusal = null,
        public readonly ?UnverifiedHold $unverified = null,
        public readonly bool $lost = false,
    ) {
        parent::__construct(self::UNAVAILABLE, 0, $previous);
        $this->detail = GatewayHttp::hide($detail);
    }
}
