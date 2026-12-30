<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Payments\Drivers\Aban\AbanGateway;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Handlers\OnlinePaymentHandler;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Support\Persian;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\BotTestCase;

/**
 * An order AbanGateway takes in parts (a sum above a card's ceiling), walked in the bot: a part paid, the invoice given
 * more time for the rest, the customer led back to the same page after its first end — whether the shop had heard of the
 * part before that end or hears of it as they tap —, the rest paid there, and the scheduler, asking to the later end,
 * delivering the order.
 */
final class AbanPaidInPartsTest extends BotTestCase
{
    #[TestWith([true], 'the part known before the first end')]
    #[TestWith([false], 'the part found as the customer taps')]
    public function testTheRestIsPaidOnTheSamePageAfterItsFirstEnd(bool $known): void
    {
        $this->config(['app.url' => 'https://shop.example']);
        $aban = $this->aban();
        $server = $this->sellingServer();
        $plan = $this->plan(on: $server);
        $this->customer();
        $method = $this->abanMethod();
        $task = $this->service(OnlinePaymentsTask::class);

        $this->send($this->tap($this->payButton($plan, $server, $method)));
        $payment = Payment::query()->sole();
        $id = $aban->onlyInvoice();
        $until = now()->addHours(5);

        Carbon::setTestNow(now()->addMinutes(20));
        $aban->payPart($id, $until->getTimestamp());
        if ($known) {
            $task->run();
            self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));
        }

        // Past the end the page was opened with: «پرداخت» leads to it still, for the rest, and says its later end.
        Carbon::setTestNow(now()->addMinutes(AbanGateway::PAGE_MINUTES));
        $this->send($this->tap(PurchaseHandler::reopenCallback($payment->order_id)));
        $this->send($this->tap($this->payButton($plan, $server, $method)));
        self::assertSame([BotTexts::paragraphs(
            htmlspecialchars(self::text(BotText::PayOnlineReviewing)),
            self::text(BotText::PayOnlineRest, ['deadline' => self::text(BotText::PayOnlineDeadline, ['until' => Persian::date($until, withTime: true)])]),
        )], $this->said());
        self::assertSame((string) $payment->link, $this->inlineKeyboard(0)[0][0]['url'] ?? null);
        self::assertSame(OnlinePaymentHandler::checkCallback($payment), $this->inlineKeyboard(0)[1][0]['callback_data'] ?? null);
        self::assertSame(1, Payment::query()->count(), 'never a second page, for the whole sum again');

        // Hours on, a little before the later end: asked at the open page's pace still, and settled by it.
        Carbon::setTestNow($until->copy()->subMinutes(30));
        $task->run();
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $aban->pay($id);
        Carbon::setTestNow(now()->addMinutes(ScheduleSettings::CHECK_MINUTES));
        $task->run();
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertSame(1, Subscription::query()->count());
    }
}
