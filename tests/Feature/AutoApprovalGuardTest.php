<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Auth\Actor;
use App\Modules\Payments\Deposits\Services\Deposits;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * The review window's own approval asks again, under the payment's lock, that nothing made the receipt support's in the
 * moment since the task read it — its customer blocked on the method, or the receipt marked «by hand only» —, and leaves
 * it waiting for support then; support's approval and a bank SMS's are never stopped by it: someone saw the money.
 */
final class AutoApprovalGuardTest extends DatabaseTestCase
{
    private User $ali;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-14 10:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->ali = $this->customer(['telegram_id' => 7500]);
        $this->card = $this->cardMethod(autoApproveAfter: 30);
    }

    public function testABlockThatLandedSinceTheTaskReadTheReceiptLeavesItForSupport(): void
    {
        $payment = $this->inReview();
        $this->block();

        self::assertFalse($this->service(PaymentActions::class)->autoApprove($payment));
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status, 'support decides it');
        self::assertTrue($payment->byHandOnly(), 'for good: lifting the block lets no later run approve it unseen');
    }

    public function testAReceiptMadeSupportsForGoodIsNeverApprovedOnItsOwn(): void
    {
        $payment = $this->inReview();
        $payment->forceFill(['invoice' => [Payment::BY_HAND => true]])->save();

        self::assertFalse($this->service(PaymentActions::class)->autoApprove($payment->refresh()));
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status);
    }

    public function testSupportAndABankSmsStillApproveOneBlocked(): void
    {
        $byHand = $this->inReview();
        $bySms = $this->inReview();
        $this->block();

        self::assertTrue($this->service(PaymentService::class)->approve($byHand, 'admin', receiptOnly: true), 'a person saw the money');
        $this->service(PaymentActions::class)->approve($bySms, Actor::machine(Deposits::REVIEWER));
        self::assertSame([PaymentStatus::Paid, PaymentStatus::Paid], [$byHand->refresh()->status, $bySms->refresh()->status], 'and so did the bank');
    }

    private function inReview(): Payment
    {
        return $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));
    }

    private function block(): void
    {
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $this->ali->id, 'rule' => MethodRule::Block, 'note' => 'رسید جعلی', 'created_by' => 'admin']);
    }
}
