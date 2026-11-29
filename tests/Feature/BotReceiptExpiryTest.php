<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\Models\Bot;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Handlers\OnlinePaymentHandler;
use App\Modules\Telegram\Handlers\TopUpHandler;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Users\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * The bot's customer after the unpaid order's expiry: a receipt that loses to it in the same moment — found awaited, then
 * the order dropped before the picture is taken — is told the deadline passed, as a late receipt is; an online payment
 * held for support once its order had closed is said to be with support. Never that the order is no longer open.
 */
final class BotReceiptExpiryTest extends BotTestCase
{
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-14 10:00:00');
        $this->customer();
        $this->card = $this->cardMethod();
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 30, Bot::MAIN);
    }

    public function testAReceiptThatLosesToTheExpiryInTheSameMomentIsToldTheDeadlinePassed(): void
    {
        $this->send($this->tap(CallbackData::build(TopUpHandler::checkoutCallback(50000), $this->card->id)));
        $payment = Payment::query()->sole();
        Carbon::setTestNow(now()->addMinutes(31));

        $dropped = false;
        $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use (&$dropped, $payment): void {
            if (!$dropped && str_contains($query->sql, 'payment_method_users')) {
                $dropped = true;
                self::assertTrue($this->service(PaymentService::class)->expire(Order::query()->findOrFail($payment->order_id), now()->subMinutes(30)));
            }
        }, fn() => $this->send($this->message(null, ['photo' => [['file_id' => 'late']]])));

        self::assertTrue($dropped);
        self::assertContains(self::text(BotText::ReceiptOrderExpired, ['order' => $payment->order_id]), $this->said());
        self::assertNotContains(self::text(BotText::OrderNotPending), $this->said());
        self::assertSame([PaymentStatus::Cancelled, null], [$payment->refresh()->status, $payment->receipt_file_id]);
    }

    /**
     * An online payment held for support after its order was dropped unpaid, nobody's word on it yet: «🔄 بررسی پرداخت»
     * tells the customer it is with support — never that the order is no longer open.
     */
    public function testAPaymentHeldAfterItsOrderClosedIsSaidToBeWithSupport(): void
    {
        $order = $this->topUpOrder(User::query()->sole(), '50000.00', ['status' => OrderStatus::Cancelled]);
        $payment = $this->cardPayment($order, $this->cubePayMethod(), ['status' => PaymentStatus::Cancelled, 'link' => 'https://pay.example/x', 'link_expires_at' => now()->subHour(), 'invoice' => ['held' => 'paid short']]);

        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));

        self::assertSame(self::text(BotText::PayOnlineHeld), $this->popup());
        self::assertSame([], $this->said());
    }
}
