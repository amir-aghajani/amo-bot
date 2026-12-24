<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Auth\Actor;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\Receipts;
use App\Modules\Payments\Tasks\AutoApproveReceiptsTask;
use App\Modules\Providers\Models\Server;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Reports\ReportSender;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\BotTestCase;

/**
 * One receipt picture sent for two payments of the shop — the same Telegram photo, whoever sends it —: the review window
 * approves neither unseen, no longest wait is promised, and whoever reviews one is told the other's number: in the bot's
 * payment screen, in the report group (where «تایید» asks again). A picture of its own is approved as ever. An upload's
 * is StoreReceiptsTest's.
 */
final class SameReceiptPictureTest extends BotTestCase
{
    private Server $server;
    private Plan $plan;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(on: $this->server);
        $this->card = $this->cardMethod(autoApproveAfter: 30);
    }

    public function testThePhotoOfAReceiptAlreadyApprovedIsNotApprovedUnseenAgain(): void
    {
        $this->customer();
        $first = $this->paidInTheBot('PHOTO-1');
        self::assertStringContainsString(self::text(BotText::ReceiptReceivedTimed, ['outcome' => self::text(BotText::ReceiptOutcomeSubscription), 'wait' => '۳۰ دقیقه']), $this->lastSaid());
        $this->windowPasses();
        self::assertSame(PaymentStatus::Paid, $first->refresh()->status, 'a picture of its own: approved as ever');

        $again = $this->paidInTheBot('PHOTO-1');
        self::assertSame(self::text(BotText::ReceiptReceived, ['outcome' => self::text(BotText::ReceiptOutcomeSubscription)]), $this->lastSaid(), 'no longest wait is promised');
        $this->windowPasses();
        self::assertSame(PaymentStatus::AwaitingReview, $again->refresh()->status, 'one transfer pays once');

        $this->service(PaymentActions::class)->reject($again, Actor::machine('@boss'), null);
        $own = $this->paidInTheBot('PHOTO-2');
        $this->windowPasses();
        self::assertSame(PaymentStatus::Paid, $own->refresh()->status, 'another picture');
    }

    public function testOfTwoCustomersReceiptsInReviewWithOnePictureNeitherIsApprovedUnseen(): void
    {
        [$ali, $sara] = [$this->receiptOf($this->customer(), 'PHOTO-1'), $this->receiptOf($this->customer(['telegram_id' => 502]), 'PHOTO-1')];

        $this->windowPasses();

        self::assertSame([PaymentStatus::AwaitingReview, PaymentStatus::AwaitingReview], [$ali->refresh()->status, $sara->refresh()->status]);
        self::assertSame([$sara->id, $ali->id], [$ali->samePicture(), $sara->samePicture()]);
        // One whose picture came for another payment after the window listed it: asked again as it is approved.
        self::assertFalse($this->service(PaymentActions::class)->autoApprove($ali));
        self::assertSame(PaymentStatus::AwaitingReview, $ali->refresh()->status);
    }

    public function testAnotherShopsPaymentWithThePictureHoldsNothing(): void
    {
        $theirs = $this->agentBot();
        CurrentBot::run($theirs, function (): void {
            $card = $this->cardMethod('کارت نماینده');
            $payment = $this->cardPayment($this->topUpOrder($this->customer(['telegram_id' => 601]), '10000.00'), $card);
            $this->service(PaymentService::class)->submitReceipt($payment, 'file', null, null, null, Receipts::ofTelegram('PHOTO-1'));
        });
        $payment = $this->receiptOf($this->customer(), 'PHOTO-1');

        $this->windowPasses();

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status, 'each shop has its own payments: nothing of another is told');
    }

    public function testThePaymentPaidWithThePictureIsTheOneNamed(): void
    {
        $refused = $this->receiptOf($this->customer(), 'PHOTO-1');
        $this->service(PaymentActions::class)->reject($refused, Actor::machine('@boss'), null);
        $paid = $this->receiptOf($this->customer(['telegram_id' => 502]), 'PHOTO-1');
        self::assertSame($refused->id, $paid->samePicture());
        $this->service(PaymentActions::class)->approve($paid, Actor::machine('@boss'));

        self::assertSame($paid->id, $this->receiptOf($this->customer(['telegram_id' => 503]), 'PHOTO-1')->samePicture());
    }

    public function testTheBotsPaymentScreenNamesTheOtherPayment(): void
    {
        $this->owner();
        $ali = $this->receiptOf($this->customer(), 'PHOTO-1');
        $this->tapAs(Nav::to('pyv', 'show', $ali->id));
        self::assertStringNotContainsString('همین تصویر رسید', $this->lastSaid());

        $sara = $this->receiptOf($this->customer(['telegram_id' => 502]), 'PHOTO-1');
        foreach ([[$ali, $sara], [$sara, $ali]] as [$opened, $other]) {
            $this->tapAs(Nav::to('pyv', 'show', $opened->id));
            self::assertStringContainsString(sprintf(Receipts::SAME_PICTURE, Fmt::id($other->id)), $this->lastSaid());
        }
    }

    /** The first receipt's report was sent before the second came, so it says nothing: «تایید» under either says it, and asks again. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testInTheGroupTheReportSaysItAndApprovingAsksAgain(bool $first): void
    {
        $threads = $this->reportGroup();
        $this->admin(['telegram_id' => self::GROUP_ADMIN, 'username' => 'boss']);
        $ali = $this->receiptOf($this->customer(), 'PHOTO-1');
        self::assertStringNotContainsString('همین تصویر رسید', $this->reported());
        $sara = $this->receiptOf($this->customer(['telegram_id' => 502]), 'PHOTO-1');
        $report = $this->reported();
        self::assertStringContainsString('⚠️ ' . sprintf(Receipts::SAME_PICTURE, "\u{200E}#{$ali->id}"), $report);
        self::assertStringNotContainsString('خودکار تایید می‌شود', $report);

        [$pressed, $other] = $first ? [$ali, $sara] : [$sara, $ali];
        $this->send($this->groupTap("rv:ok:{$pressed->id}", 3030, $threads['receipts']));
        self::assertSame(PaymentStatus::AwaitingReview, $pressed->refresh()->status, 'told first');
        self::assertSame(sprintf(Receipts::SAME_PICTURE, "\u{200E}#{$other->id}"), $this->popup());

        $this->send($this->groupTap("rv:os:{$pressed->id}", 3030, $threads['receipts']));
        self::assertSame([PaymentStatus::Paid, '@boss'], [$pressed->refresh()->status, $pressed->reviewer], 'pressed again, knowing');
        self::assertSame(PaymentStatus::AwaitingReview, $other->refresh()->status);
    }

    /** A plan bought in the bot by card, and the photo `$uniqueId` sent as its receipt. */
    private function paidInTheBot(string $uniqueId): Payment
    {
        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->card)));
        $payment = Payment::query()->latest('id')->firstOrFail();
        $this->send($this->message(null, ['photo' => [['file_id' => 'small', 'file_unique_id' => 'small'], ['file_id' => bin2hex(random_bytes(4)), 'file_unique_id' => $uniqueId]]]));
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status);

        return $payment;
    }

    /** A card payment of the customer's whose receipt is the photo `$uniqueId`. */
    private function receiptOf(User $customer, string $uniqueId): Payment
    {
        $payment = $this->cardPayment($this->topUpOrder($customer, '50000.00'), $this->card);
        self::assertTrue($this->service(PaymentService::class)->submitReceipt($payment, 'file', null, null, self::RECEIPT_MESSAGE, Receipts::ofTelegram($uniqueId)));

        return $payment;
    }

    /** What the report group was sent last: the text, or the picture's caption. */
    private function reported(): string
    {
        $this->telegram()->reset();
        $this->service(ReportSender::class)->flush();
        $sent = $this->telegram()->params(array_key_last($this->telegram()->calls()) ?? self::fail('nothing reported'));

        return (string) ($sent['caption'] ?? $sent['text'] ?? '');
    }

    /** The review window over, and its task run. */
    private function windowPasses(): void
    {
        Carbon::setTestNow(now()->addMinutes(31));
        $this->service(AutoApproveReceiptsTask::class)->run();
    }
}
