<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Tasks;

use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Referrals\Services\ReferralGifts;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Rewards\Services\GiftCodes;
use App\Modules\Rewards\Services\GiftGiving;
use App\Modules\Rewards\Services\HeldPrizes;

/**
 * Gives the gifts of delivered orders («هدیه همراه خرید») that were not given with the delivery — the process died, no
 * server could deliver a free service, an agent's shop was suspended —, within the run's time budget
 * (GiftGiving::resume()) —, then the service of a gift code or of a referral reward whose process died once it was taken
 * (GiftCodes::resume(), ReferralGifts::resume()) and what a payment still owes its customer's referrer
 * (ReferralService::settleOwed()), then looks for the wheel's and the draw's prizes nobody could say were given
 * (HeldPrizes::settle()). Five queries while nothing waits. Every minute, in every shop.
 */
final class GiveGiftsTask implements Task
{
    public function __construct(
        private readonly GiftGiving $gifts,
        private readonly GiftCodes $codes,
        private readonly ReferralGifts $referrals,
        private readonly ReferralService $commissions,
        private readonly HeldPrizes $prizes,
        private readonly CustomerNotifier $notifier,
        private readonly Budget $budget,
    ) {}

    public function run(): void
    {
        $until = $this->budget->deadline();
        $this->gifts->resume($until);
        $this->codes->resume($until);
        $this->referrals->resume($until);
        foreach ($this->commissions->settleOwed($until) as $payment) {
            $this->notifier->commissionSettled($payment);
        }
        $this->prizes->settle($until);
    }
}
