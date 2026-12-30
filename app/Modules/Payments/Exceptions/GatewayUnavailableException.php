<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\DTO\SeenTransfer;
use App\Modules\Payments\Enums\GatewayRefusal;
use App\Modules\Payments\Enums\UnverifiedHold;
use Psr\Http\Client\NetworkExceptionInterface;

/**
 * An online gateway could not be asked, or would not open a payment: its message is the customer's word; `detail` — what
 * the gateway said, the credential it was sent masked should it repeat it (Drivers\GatewayHttp::hide()) — is the log's.
 * `held`: the gateway's answer did not fit the payment (another order, a smaller amount — AtlasPay's underpayment its
 * customer accepted among them), or the payment is held already, so it is left for support and never settled by the
 * shop's own asking (Services\OnlinePayments). `unverified`: a hold the shop never verified — its note saying so, and
 * whether the gateway gives the money back —; none for an answer the gateway confirmed (Services\PaymentService::
 * NOTE_HELD). `refusal`: why the gateway refused, when the owner can act on it (a wrong key, an IP not allowed…) — none
 * for one out of reach. `lost`: what a return named (or support typed) was not kept on the payment and could not be
 * asked about either — nothing will ask about it again (Services\OnlinePayments::heardReturn()). `moneyIn`: the gateway
 * said in this same ask that money came in on the payment, and only then could not say the rest (its verify refused or
 * unanswered): marked on it as a waiting verdict's is (DTO\OnlineVerdict::$moneyIn), and asked again — what is known of
 * a transfer that came short stays as it was (Services\OnlinePayments::cameShort()). `oversized`: its answer was past
 * what the shop reads (Drivers\GatewayHttp::ANSWER_MOST) and was not read — a caller that can ask for less at a time (a
 * list's shorter page, a narrower range) does, where any other failure is asked the same way again. `seen`: the transfer
 * a payment made straight on a blockchain is held for, so its report says in its own words what came and when. `$words`:
 * the customer's word instead of UNAVAILABLE, for a refusal to open they can do something about.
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
        public readonly bool $moneyIn = false,
        public readonly bool $oversized = false,
        public readonly ?SeenTransfer $seen = null,
        ?string $words = null,
    ) {
        parent::__construct($words ?? self::UNAVAILABLE, 0, $previous);
        $this->detail = GatewayHttp::hide($detail);
    }

    /** Whether the gateway's service gave no answer at all (Drivers\GatewayHttp): any other question to it now would wait as long for none. */
    public function outOfReach(): bool
    {
        for ($cause = $this->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof NetworkExceptionInterface) {
                return true;
            }
        }

        return false;
    }
}
