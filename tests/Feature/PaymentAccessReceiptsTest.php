<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\PayDeadline;
use App\Modules\Payments\Tasks\AutoApproveReceiptsTask;
use App\Modules\Providers\Models\Server;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Handlers\ReceiptHandler;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Users\Models\User;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * A customer support put on a card method's block list (fake receipts, usually): their receipt for an open payment of it
 * is refused in the bot, they are sent to support, and a receipt of theirs already in review is never approved by the
 * review window — the mini app's uploads by a Telegram account included —, support decides. And the card invoice says
 * until when the order may be paid while that is ahead and within a day («⏳ مهلت پرداخت: تا ساعت ۱۰:۳۰»).
 */
final class PaymentAccessReceiptsTest extends BotTestCase
{
    private Server $server;
    private Plan $plan;
    private User $ali;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-14 10:00:00');
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(on: $this->server);
        $this->ali = $this->customer();
        $this->card = $this->cardMethod(autoApproveAfter: 30);
    }

    public function testABlockedCustomersReceiptIsRefusedAndTheySentToSupport(): void
    {
        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->card)));
        $payment = Payment::query()->sole();
        $this->block($this->ali);

        $this->send($this->message(null, ['photo' => [['file_id' => 'fake-receipt']]]));
        self::assertSame([self::text(BotText::ReceiptBlocked, ['order' => $payment->order_id])], $this->said());
        self::assertSame([PaymentStatus::Pending, null], [$payment->refresh()->status, $payment->receipt_file_id], 'the payment stays for support');

        // A reminder's «ارسال رسید» says the same, before anything is asked of them.
        $this->send($this->tap(ReceiptHandler::stateFor($payment)));
        self::assertSame([self::text(BotText::ReceiptBlocked, ['order' => $payment->order_id])], $this->said());
    }

    public function testTheReviewWindowNeverApprovesABlockedCustomersReceipt(): void
    {
        $blocked = $this->receipted($this->ali);
        $other = $this->receipted($this->customer(['telegram_id' => 5252]));
        $this->block($this->ali);

        Carbon::setTestNow(now()->addMinutes(31));
        $this->service(AutoApproveReceiptsTask::class)->run();

        self::assertSame(PaymentStatus::AwaitingReview, $blocked->refresh()->status, 'support decides it');
        self::assertSame(PaymentStatus::Paid, $other->refresh()->status, 'anyone else\'s as ever');
    }

    public function testTheMiniAppsReceiptOfABlockedTelegramAccountWaitsForSupportToo(): void
    {
        $payment = $this->cardPayment($this->purchaseOrder($this->ali, $this->plan, $this->server), $this->card);
        $payment->forceFill(['status' => PaymentStatus::AwaitingReview, 'receipt_path' => 'upload.png', 'receipt_at' => now()])->save();
        self::assertTrue($payment->selfApproving(), 'uploaded by a Telegram account: one the window would approve');
        $this->block($this->ali);

        Carbon::setTestNow(now()->addMinutes(31));
        $this->service(AutoApproveReceiptsTask::class)->run();

        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status);
    }

    public function testTheCardInvoiceSaysUntilWhenWhileItIsWithinADay(): void
    {
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 30, Bot::MAIN);
        $this->botSettings('payments', ['card_protect' => false]);

        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->card)));

        self::assertSame([BotTexts::paragraphs($this->cardInstructions('120000'), self::text(BotText::OrderDeadline, ['until' => 'ساعت ۱۴:۰۰']))], $this->said());
    }

    public function testADeadlineFurtherThanADayIsNotSaid(): void
    {
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 25 * 60, Bot::MAIN);

        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->card)));

        self::assertSame([$this->cardInstructions('120000')], $this->said());
    }

    /** A deadline already past — the expiry not run yet — is never said: the order goes at the expiry's next run. */
    public function testADeadlineAlreadyPastIsNotSaid(): void
    {
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 30, Bot::MAIN);
        $order = $this->cardPayment($this->purchaseOrder($this->ali, $this->plan, $this->server), $this->card)->order;
        $deadline = $this->service(PayDeadline::class);
        self::assertSame('2026-11-14T10:30:00+00:00', $deadline->soon($order->refresh())?->toIso8601String());

        Carbon::setTestNow(now()->addMinutes(31));
        $order->refresh();

        self::assertSame('2026-11-14T10:30:00+00:00', $deadline->of($order)?->toIso8601String(), 'still open: the expiry runs every few minutes');
        self::assertNull($deadline->soon($order));
    }

    public function testTheDeadlineIsWordedOnTheShopsClock(): void
    {
        LocalTime::use('Asia/Tehran');
        // 10:00 UTC is 13:30 in Tehran: its day has ten hours and a half left.
        self::assertSame('ساعت ۱۴:۰۰', PayDeadline::words(now()->addMinutes(30)));
        self::assertSame('ساعت ۲۳:۵۹', PayDeadline::words(now()->addMinutes(10 * 60 + 29)));
        self::assertSame('فردا ساعت ۰۰:۰۰', PayDeadline::words(now()->addMinutes(10 * 60 + 30)));
        self::assertSame('فردا ساعت ۰۹:۳۰', PayDeadline::words(now()->addHours(20)));
    }

    /** The deadline's last moments: said while it is ahead, to the second, and only from a day before it. */
    public function testTheDeadlineIsSaidFromADayBeforeItUntilItComes(): void
    {
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', PayDeadline::SOON_MINUTES + 1, Bot::MAIN);
        $order = $this->cardPayment($this->purchaseOrder($this->ali, $this->plan, $this->server), $this->card)->order;
        $deadline = $this->service(PayDeadline::class);

        self::assertNull($deadline->soon($order->refresh()), 'a day and a minute away');
        Carbon::setTestNow(now()->addMinute());
        self::assertNotNull($deadline->soon($order), 'a day away');
        Carbon::setTestNow(now()->addDay()->subSecond());
        self::assertNotNull($deadline->soon($order), 'a second away');
        Carbon::setTestNow(now()->addSecond());
        self::assertNull($deadline->soon($order), 'come');
    }

    /** A purchase of the customer's paid by card, its receipt in review. */
    private function receipted(User $customer): Payment
    {
        return $this->receipt($this->cardPayment($this->purchaseOrder($customer, $this->plan, $this->server), $this->card));
    }

    private function block(User $customer): void
    {
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $customer->id, 'rule' => MethodRule::Block, 'note' => 'رسید جعلی', 'created_by' => 'admin']);
    }
}
